// Every primitive the client uses, in one place, and all of it node:crypto.
//
// Curve25519 is used two ways. Agreement is X25519, which node:crypto does
// natively. Signatures are XEdDSA, the Signal scheme WhatsApp signs with
// (certificates, the phone's account signature, our signed prekey), which has
// no built-in — so it is assembled from node:crypto's Ed25519 without any
// curve arithmetic of our own:
//
// - **Signing.** Every key pair is born as an Ed25519 seed. Its X25519 private
//   key is the first half of SHA-512(seed) — the same scalar Ed25519 signs
//   with, the conversion libsodium calls crypto_sign_ed25519_sk_to_curve25519
//   — so a plain Ed25519 signature is already an XEdDSA one over that key,
//   once the Edwards key's sign bit is put in the top bit of the signature's
//   last byte, where XEdDSA carries it (S < 2^253 leaves that bit free).
// - **Verifying.** A Montgomery public key u maps to the Edwards y =
//   (u − 1)/(u + 1) mod p; with the sign bit taken back out of the signature,
//   that is an ordinary Ed25519 public key for node:crypto to verify against.
//   The arithmetic is over public values only.
//
// Interop is pinned by vectors recorded from Signal's own libsignal-client
// 0.106.1 before it was removed (test/fixtures/xeddsa-vectors.json): its
// signatures verify here, and ours verified there. The library is gone because
// it is AGPL-3.0-only, pulled in an unattested types package with four advisories,
// and was used for nothing these few lines do not.

import {
	createCipheriv,
	createDecipheriv,
	createHash,
	createHmac,
	createPrivateKey,
	createPublicKey,
	diffieHellman,
	hkdfSync,
	randomBytes,
	sign as edSign,
	verify as edVerify,
} from 'node:crypto'

/** The 0x05 prefix that marks a Curve25519 key in Signal's serialization. */
export const KEY_TYPE = 0x05

/** A raw 32-byte public key, with the type byte Signal's serialization uses. */
export const prefixed = pub => (pub.length === 33 ? Buffer.from(pub) : Buffer.concat([Buffer.from([KEY_TYPE]), pub]))

/** A 33-byte serialized public key, as the raw 32 bytes WhatsApp puts on the wire. */
export const raw = pub => (pub.length === 33 ? Buffer.from(pub.subarray(1)) : Buffer.from(pub))

// DER wrappers that turn 32 raw bytes into a key node:crypto accepts.
const DER = {
	x25519Private: Buffer.from('302e020100300506032b656e04220420', 'hex'),
	x25519Public: Buffer.from('302a300506032b656e032100', 'hex'),
	ed25519Private: Buffer.from('302e020100300506032b657004220420', 'hex'),
	ed25519Public: Buffer.from('302a300506032b6570032100', 'hex'),
}

const privateKey = (prefix, bytes) => createPrivateKey({ key: Buffer.concat([prefix, bytes]), format: 'der', type: 'pkcs8' })
const publicKey = (prefix, bytes) => createPublicKey({ key: Buffer.concat([prefix, bytes]), format: 'der', type: 'spki' })
const rawPublic = key => Buffer.from(createPublicKey(key).export({ format: 'der', type: 'spki' }).subarray(-32))

const P = 2n ** 255n - 19n
const mod = n => ((n % P) + P) % P
const pow = (base, exp) => {
	let result = 1n
	for (let b = mod(base), e = exp; e > 0n; e >>= 1n, b = mod(b * b)) if (e & 1n) result = mod(result * b)
	return result
}
const fromLE = bytes => BigInt(`0x${Buffer.from(bytes).reverse().toString('hex') || '0'}`)
const toLE = n => Buffer.from(n.toString(16).padStart(64, '0'), 'hex').reverse()

/** The Edwards y of a Montgomery u, as 32 little-endian bytes; undefined for the one u with no image. */
function edwardsY(u32) {
	const u = fromLE(raw(u32)) & ((1n << 255n) - 1n)
	if (mod(u + 1n) === 0n) return undefined
	return toLE(mod((u - 1n) * pow(u + 1n, P - 2n)))
}

export const curve = {
	/**
	 * { private: 32 bytes (X25519), public: 32 bytes (no type byte), seed: 32 bytes }
	 * The seed is what signs; a pair without one (an older store) can agree but not sign.
	 */
	generateKeyPair() {
		const seed = randomBytes(32)
		const scalar = createHash('sha512').update(seed).digest().subarray(0, 32)
		return { private: Buffer.from(scalar), public: rawPublic(privateKey(DER.x25519Private, scalar)), seed }
	},

	sharedKey(ourPrivate, theirPublic) {
		return diffieHellman({
			privateKey: privateKey(DER.x25519Private, Buffer.from(ourPrivate)),
			publicKey: publicKey(DER.x25519Public, raw(Buffer.from(theirPublic))),
		})
	},

	/** XEdDSA over `pair`'s X25519 key, through its Ed25519 seed. */
	sign(pair, message) {
		if (!pair?.seed) throw new Error('this key pair cannot sign')
		const ed = privateKey(DER.ed25519Private, Buffer.from(pair.seed))
		const signature = edSign(null, Buffer.from(message), ed)
		signature[63] |= rawPublic(ed)[31] & 0x80
		return signature
	},

	verify(publicKeyBytes, message, signature) {
		try {
			if (signature?.length !== 64) return false
			const y = edwardsY(publicKeyBytes)
			if (!y) return false
			const sig = Buffer.from(signature)
			y[31] = (y[31] & 0x7f) | (sig[63] & 0x80)
			sig[63] &= 0x7f
			return edVerify(null, Buffer.from(message), publicKey(DER.ed25519Public, y), sig)
		} catch {
			return false
		}
	},
}

/** A key pair plus its id and the identity key's signature over the public half. */
export function signedPreKey(identity, keyId) {
	const keyPair = curve.generateKeyPair()
	return { keyId, keyPair, signature: curve.sign(identity, prefixed(keyPair.public)) }
}

export const sha256 = data => createHash('sha256').update(data).digest()

export const hmacSha256 = (key, data) => createHmac('sha256', key).update(data).digest()

export const hkdf = (ikm, length, { salt = Buffer.alloc(0), info = '' } = {}) =>
	Buffer.from(hkdfSync('sha256', ikm, salt, info, length))

const TAG_LENGTH = 16

/** AES-256-GCM, tag appended to the ciphertext. */
export function aesGcmEncrypt(plaintext, key, iv, aad) {
	const cipher = createCipheriv('aes-256-gcm', key, iv)
	cipher.setAAD(aad)
	return Buffer.concat([cipher.update(plaintext), cipher.final(), cipher.getAuthTag()])
}

export function aesGcmDecrypt(ciphertext, key, iv, aad) {
	const decipher = createDecipheriv('aes-256-gcm', key, iv)
	decipher.setAAD(aad)
	decipher.setAuthTag(ciphertext.subarray(ciphertext.length - TAG_LENGTH))
	return Buffer.concat([decipher.update(ciphertext.subarray(0, ciphertext.length - TAG_LENGTH)), decipher.final()])
}

/**
 * AES-256-CBC with PKCS#7 padding, as the Signal message layer and media use.
 * Decrypt only: nothing in this client encrypts a message or a file.
 */
export function aesCbcDecrypt(ciphertext, key, iv) {
	const decipher = createDecipheriv('aes-256-cbc', key, iv)
	return Buffer.concat([decipher.update(ciphertext), decipher.final()])
}

export { randomBytes }

/** A registration id: 14 random bits, as Signal's libraries generate them. */
export const registrationId = () => randomBytes(2).readUInt16BE() & 0x3fff

/** Big-endian bytes of an unsigned integer, `length` wide. */
export function bigEndian(value, length = 4) {
	const out = Buffer.alloc(length)
	for (let i = length - 1; i >= 0; i--) {
		out[i] = value & 0xff
		value = Math.floor(value / 256)
	}

	return out
}
