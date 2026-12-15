// The Noise layer under the WebSocket: Noise_XX_25519_AESGCM_SHA256 with
// WhatsApp's prologue, then length-prefixed AES-GCM frames.
//
// Read from the reference's src/Utils/noise-handler.ts and the handshake in
// src/Socket/socket.ts:441-470 (baileys@7.0.0-rc14). The server proves who it
// is with a two-certificate chain rooted in a fixed WhatsApp key; we refuse the
// handshake unless both signatures verify and the leaf names the server's key.

import { CertChain, HandshakeMessage, NoiseCertificateDetails, decode, encode } from './proto.js'
import { aesGcmDecrypt, aesGcmEncrypt, curve, hkdf, sha256 } from './crypto.js'
import { decodeFrame } from './binary/codec.js'

const NOISE_MODE = 'Noise_XX_25519_AESGCM_SHA256\0\0\0\0'
const DICT_VERSION = 3

/** The prologue: "WA", protocol 6, dictionary version. */
export const NOISE_HEADER = Buffer.from([87, 65, 6, DICT_VERSION])

/** WhatsApp's long-term root; the intermediate certificate must be signed by it. */
const ROOT_CERT = {
	serial: 0,
	publicKey: Buffer.from('142375574d0a587166aae71ebe516437c4a28b73e3695c6ce1f7f9545da8ee6b', 'hex'),
}

const iv = counter => {
	const out = Buffer.alloc(12)
	out.writeUInt32BE(counter, 8)
	return out
}

export class Noise {
	/**
	 * @param ephemeral a fresh key pair for this connection
	 * @param routingInfo the edge-routing blob the server last handed us, if any
	 */
	constructor({ ephemeral, routingInfo }) {
		this.ephemeral = ephemeral
		const mode = Buffer.from(NOISE_MODE)
		this.hash = mode.length === 32 ? mode : sha256(mode)
		this.salt = this.hash
		this.key = this.hash
		this.counter = 0
		this.transport = null
		this.buffered = Buffer.alloc(0)
		this.intro = routingInfo ? introWithRouting(routingInfo) : NOISE_HEADER
		this.sentIntro = false

		this.authenticate(NOISE_HEADER)
		this.authenticate(ephemeral.public)
	}

	authenticate(data) {
		if (!this.transport) this.hash = sha256(Buffer.concat([this.hash, data]))
	}

	mixIntoKey(data) {
		const out = hkdf(data, 64, { salt: this.salt })
		this.salt = out.subarray(0, 32)
		this.key = out.subarray(32)
		this.counter = 0
	}

	encrypt(plaintext) {
		const result = aesGcmEncrypt(plaintext, this.key, iv(this.counter++), this.hash)
		this.authenticate(result)
		return result
	}

	decrypt(ciphertext) {
		const result = aesGcmDecrypt(ciphertext, this.key, iv(this.counter++), this.hash)
		this.authenticate(ciphertext)
		return result
	}

	/** The first message we send. */
	clientHello() {
		return encode(HandshakeMessage, { clientHello: { ephemeral: this.ephemeral.public } })
	}

	/**
	 * Reads the server's hello, checks its certificate chain, and returns our
	 * ClientFinish carrying `payload` (an encoded ClientPayload).
	 */
	serverHello(bytes, staticKey, payload) {
		const { serverHello } = decode(HandshakeMessage, bytes)
		if (!serverHello?.ephemeral || !serverHello.static || !serverHello.payload) {
			throw new Error('incomplete server hello')
		}

		this.authenticate(serverHello.ephemeral)
		this.mixIntoKey(curve.sharedKey(this.ephemeral.private, serverHello.ephemeral))

		const serverStatic = this.decrypt(serverHello.static)
		this.mixIntoKey(curve.sharedKey(this.ephemeral.private, serverStatic))

		verifyCertChain(this.decrypt(serverHello.payload), serverStatic)

		const encryptedStatic = this.encrypt(staticKey.public)
		this.mixIntoKey(curve.sharedKey(staticKey.private, serverHello.ephemeral))
		const encryptedPayload = this.encrypt(payload)

		return encode(HandshakeMessage, { clientFinish: { static: encryptedStatic, payload: encryptedPayload } })
	}

	/** After ClientFinish: split into the two transport keys. */
	finish() {
		const out = hkdf(Buffer.alloc(0), 64, { salt: this.salt })
		this.transport = { write: out.subarray(0, 32), read: out.subarray(32), writeCounter: 0, readCounter: 0 }
	}

	/** Frames bytes for the socket; in transport mode they are encrypted first. */
	frame(data) {
		if (this.transport) {
			data = aesGcmEncrypt(data, this.transport.write, iv(this.transport.writeCounter++), Buffer.alloc(0))
		}

		const intro = this.sentIntro ? Buffer.alloc(0) : this.intro
		this.sentIntro = true
		const length = Buffer.from([(data.length >> 16) & 0xff, (data.length >> 8) & 0xff, data.length & 0xff])
		return Buffer.concat([intro, length, data])
	}

	/**
	 * Feeds bytes from the socket; returns every complete frame. Before the
	 * transport keys exist a frame is raw handshake bytes, afterwards a node.
	 */
	receive(bytes) {
		this.buffered = Buffer.concat([this.buffered, bytes])
		const frames = []
		while (this.buffered.length >= 3) {
			const size = (this.buffered[0] << 16) | (this.buffered[1] << 8) | this.buffered[2]
			if (this.buffered.length < size + 3) break

			let frame = this.buffered.subarray(3, size + 3)
			this.buffered = this.buffered.subarray(size + 3)
			if (this.transport) {
				frame = decodeFrame(
					aesGcmDecrypt(frame, this.transport.read, iv(this.transport.readCounter++), Buffer.alloc(0)),
				)
			}

			frames.push(frame)
		}

		return frames
	}
}

/**
 * The chain as WhatsApp Web checks it (WAVerifyChainCertificateWA6, read in
 * packages/baileys/src/Utils/noise-handler.ts at 5224ba5): the intermediate is
 * issued and signed by WhatsApp's root, the leaf is issued and signed by the
 * intermediate, and the leaf's key is this handshake's server static key.
 * Without that last check a valid chain could be replayed beside any other
 * static key, so a leaf that names no key is refused rather than let through.
 */
export function verifyCertChain(bytes, serverStatic, root = ROOT_CERT) {
	let chain
	try {
		chain = decode(CertChain, bytes)
	} catch {
		throw new Error('undecodable noise certificate chain')
	}

	const intermediate = certificate(chain.intermediate, 'intermediate')
	if (intermediate.issuerSerial !== root.serial) throw new Error('noise intermediate certificate not issued by the root')
	if (!curve.verify(root.publicKey, intermediate.details, intermediate.signature)) {
		throw new Error('noise intermediate certificate signature invalid')
	}

	const leaf = certificate(chain.leaf, 'leaf')
	if (leaf.issuerSerial !== intermediate.serial) throw new Error('noise leaf certificate not issued by the intermediate')
	if (!curve.verify(intermediate.key, leaf.details, leaf.signature)) {
		throw new Error('noise leaf certificate signature invalid')
	}

	if (!Buffer.from(leaf.key).equals(Buffer.from(serverStatic))) {
		throw new Error('noise leaf certificate does not name the server key')
	}
}

/**
 * One certificate's details, refusing any that lacks its key. A serial is read
 * by value: the root's is 0, which an encoder may leave off the wire, so its
 * absence is not a fault; a wrong one still fails the issuer comparison, and
 * the signatures are what the trust rests on.
 */
function certificate(cert, name) {
	if (!cert?.details?.length || !cert.signature?.length) throw new Error(`incomplete noise ${name} certificate`)

	let details
	try {
		details = decode(NoiseCertificateDetails, cert.details)
	} catch {
		throw new Error(`undecodable noise ${name} certificate`)
	}

	if (!details.key?.length) throw new Error(`noise ${name} certificate without a key`)

	return { serial: details.serial, issuerSerial: details.issuerSerial, key: details.key, details: cert.details, signature: cert.signature }
}

/** "ED", version 0.1, a 24-bit length, the routing blob, then the usual header. */
function introWithRouting(routingInfo) {
	const header = Buffer.alloc(7)
	header.write('ED', 0, 'utf8')
	header[2] = 0
	header[3] = 1
	header[4] = routingInfo.length >> 16
	header.writeUInt16BE(routingInfo.length & 0xffff, 5)
	return Buffer.concat([header, routingInfo, NOISE_HEADER])
}
