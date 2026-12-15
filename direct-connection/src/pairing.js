// Becoming a linked device: the creds a fresh device starts with, the two ways
// of pairing (an 8-character code typed on the phone, or a QR), and the check
// of what the phone sends back at `pair-success`.
//
// Read from the reference (baileys@7.0.0-rc14): Utils/auth-utils.ts
// initAuthCreds, Socket/socket.ts requestPairingCode and the pair-device /
// pair-success handlers, Socket/messages-recv.ts link_code_companion_reg,
// Utils/validate-connection.ts configureSuccessfulPairing, and
// Utils/companion-reg-client-utils.ts.

import { createCipheriv, createDecipheriv, pbkdf2Sync } from 'node:crypto'
import { ADVDeviceIdentity, ADVSignedDeviceIdentity, ADVSignedDeviceIdentityHMAC, decode, encode } from './proto.js'
import { aesGcmEncrypt, curve, hkdf, hmacSha256, randomBytes, registrationId, signedPreKey } from './crypto.js'
import { child, childBytes } from './binary/codec.js'

const ADV_ACCOUNT_SIG_PREFIX = Buffer.from([6, 0])
const ADV_DEVICE_SIG_PREFIX = Buffer.from([6, 1])
const ADV_HOSTED_ACCOUNT_SIG_PREFIX = Buffer.from([6, 5])
const ADV_HOSTED = 1

/** What a device that has never paired holds. */
export function freshCreds() {
	const signedIdentityKey = curve.generateKeyPair()
	return {
		noiseKey: curve.generateKeyPair(),
		pairingEphemeralKeyPair: curve.generateKeyPair(),
		signedIdentityKey,
		signedPreKey: signedPreKey(signedIdentityKey, 1),
		registrationId: registrationId(),
		advSecretKey: randomBytes(32),
		nextPreKeyId: 1,
		firstUnuploadedPreKeyId: 1,
		account: null,
		me: null,
		platform: null,
		business: false,
		routingInfo: null,
		pairingCode: null,
		// The number a pairing code was asked for. Kept apart from `me`, which
		// is set only by pair-success: a `me` decides that the next handshake
		// logs in instead of registering.
		pairingJid: null,
	}
}

// ---------------------------------------------------------------------------
// The browser tuple: what the phone calls this device, and what history it gets
// ---------------------------------------------------------------------------

const WEB_CLIENT_TYPE = { Chrome: 1, Edge: 2, Firefox: 3, IE: 4, Opera: 5, Safari: 6 }

/** `companion_platform_id`: Electron for a desktop tuple, else the browser. */
export function companionPlatformId([os, browser]) {
	if (browser === 'Desktop') return String(os === 'Windows' ? 8 : 7)
	return String(WEB_CLIENT_TYPE[browser] ?? 9)
}

// ---------------------------------------------------------------------------
// Pairing by code
// ---------------------------------------------------------------------------

const CROCKFORD = '123456789ABCDEFGHJKLMNPQRSTVWXYZ'

/** Five random bytes as eight Crockford characters, as WhatsApp Web shows them. */
export function newPairingCode(bytes = randomBytes(5)) {
	let value = 0
	let bits = 0
	let out = ''
	for (const byte of bytes) {
		value = (value << 8) | byte
		bits += 8
		while (bits >= 5) {
			out += CROCKFORD[(value >>> (bits - 5)) & 31]
			bits -= 5
		}
	}

	if (bits > 0) out += CROCKFORD[(value << (5 - bits)) & 31]
	return out
}

/** PBKDF2-SHA256, 2 << 16 rounds: the key the code wraps the ephemeral keys under. */
const codeKey = (code, salt) => pbkdf2Sync(Buffer.from(code), salt, 2 << 16, 32, 'sha256')

const ctr = (key, iv, data, encrypt) => {
	const cipher = (encrypt ? createCipheriv : createDecipheriv)('aes-256-ctr', key, iv)
	return Buffer.concat([cipher.update(data), cipher.final()])
}

/** salt(32) ‖ iv(16) ‖ AES-CTR(our pairing ephemeral public key) */
export function wrapCompanionEphemeral(creds, { salt = randomBytes(32), iv = randomBytes(16) } = {}) {
	return Buffer.concat([salt, iv, ctr(codeKey(creds.pairingCode, salt), iv, creds.pairingEphemeralKeyPair.public, true)])
}

export function unwrapPrimaryEphemeral(creds, wrapped) {
	const bytes = Buffer.from(wrapped)
	return ctr(codeKey(creds.pairingCode, bytes.subarray(0, 32)), bytes.subarray(32, 48), bytes.subarray(48, 80), false)
}

/** The `companion_hello` stage: asks the phone to show a prompt for the code. */
export function companionHello(creds, phone, browser) {
	return {
		tag: 'iq',
		attrs: { to: 's.whatsapp.net', type: 'set', xmlns: 'md' },
		content: [
			{
				tag: 'link_code_companion_reg',
				attrs: { jid: `${phone}@s.whatsapp.net`, stage: 'companion_hello', should_show_push_notification: 'true' },
				content: [
					{ tag: 'link_code_pairing_wrapped_companion_ephemeral_pub', attrs: {}, content: wrapCompanionEphemeral(creds) },
					{ tag: 'companion_server_auth_key_pub', attrs: {}, content: creds.noiseKey.public },
					{ tag: 'companion_platform_id', attrs: {}, content: companionPlatformId(browser) },
					{ tag: 'companion_platform_display', attrs: {}, content: `${browser[1]} (${browser[0]})` },
					// One zero byte, as WhatsApp Web sends it (read in packages/baileys/src/Socket/socket.ts at 5224ba5).
					{ tag: 'link_code_pairing_nonce', attrs: {}, content: Buffer.alloc(1) },
				],
			},
		],
	}
}

/**
 * The phone answered the code (`primary_hello`): derive the ADV secret and
 * send our identity, wrapped under the key both sides now share. Returns the
 * creds update and the `companion_finish` iq.
 */
export function companionFinish(creds, notification) {
	const reg = child(notification, 'link_code_companion_reg')
	const ref = childBytes(reg, 'link_code_pairing_ref')
	const primaryIdentity = childBytes(reg, 'primary_identity_pub')
	const wrapped = childBytes(reg, 'link_code_pairing_wrapped_primary_ephemeral_pub')
	if (!ref || !primaryIdentity || !wrapped) throw new Error('incomplete link code notification')

	const primaryEphemeral = unwrapPrimaryEphemeral(creds, wrapped)
	const companionShared = curve.sharedKey(creds.pairingEphemeralKeyPair.private, primaryEphemeral)
	const random = randomBytes(32)
	const salt = randomBytes(32)
	const iv = randomBytes(12)
	const bundleKey = hkdf(companionShared, 32, { salt, info: 'link_code_pairing_key_bundle_encryption_key' })
	const bundle = aesGcmEncrypt(
		Buffer.concat([creds.signedIdentityKey.public, primaryIdentity, random]),
		bundleKey,
		iv,
		Buffer.alloc(0),
	)

	const identityShared = curve.sharedKey(creds.signedIdentityKey.private, primaryIdentity)
	const advSecretKey = hkdf(Buffer.concat([companionShared, identityShared, random]), 32, { info: 'adv_secret' })

	return {
		update: { advSecretKey },
		node: {
			tag: 'iq',
			attrs: { to: 's.whatsapp.net', type: 'set', xmlns: 'md' },
			content: [
				{
					tag: 'link_code_companion_reg',
					attrs: { jid: creds.pairingJid, stage: 'companion_finish' },
					content: [
						{ tag: 'link_code_pairing_wrapped_key_bundle', attrs: {}, content: Buffer.concat([salt, iv, bundle]) },
						{ tag: 'companion_identity_public', attrs: {}, content: creds.signedIdentityKey.public },
						{ tag: 'link_code_pairing_ref', attrs: {}, content: ref },
					],
				},
			],
		},
	}
}

// ---------------------------------------------------------------------------
// Pairing by QR
// ---------------------------------------------------------------------------

/** The text a QR carries: what the phone needs to vouch for this device. */
export function qrData(ref, creds) {
	// The in-app linked-device scanner consumes the registration fields, not
	// a wa.me deep link. Keep the four-field format supported by older phones.
	return [
		ref,
		Buffer.from(creds.noiseKey.public).toString('base64'),
		Buffer.from(creds.signedIdentityKey.public).toString('base64'),
		Buffer.from(creds.advSecretKey).toString('base64'),
	].join(',')
}

// ---------------------------------------------------------------------------
// pair-success: the phone signed our identity
// ---------------------------------------------------------------------------

export class PairingError extends Error {}

/**
 * Checks what the phone sent and countersigns it. Returns the creds update,
 * the raw facts phase 0 records (platform, the `biz` node), and the reply iq.
 *
 * The `biz` node's presence is read here, from the raw stanza: the reference
 * folds its name into the account name, where the push name later overwrites it.
 */
export function acceptPairSuccess(stanza, creds) {
	const success = child(stanza, 'pair-success')
	const identityNode = child(success, 'device-identity')
	const device = child(success, 'device')
	if (!identityNode?.content || !device?.attrs.jid) throw new PairingError('pair-success without device identity')

	const { details, hmac, accountType } = decode(ADVSignedDeviceIdentityHMAC, identityNode.content)
	const hmacPrefix = accountType === ADV_HOSTED ? ADV_HOSTED_ACCOUNT_SIG_PREFIX : Buffer.alloc(0)
	const expected = hmacSha256(Buffer.from(creds.advSecretKey), Buffer.concat([hmacPrefix, details]))
	if (!Buffer.from(hmac).equals(expected)) throw new PairingError('device identity hmac does not match')

	const account = decode(ADVSignedDeviceIdentity, details)
	const deviceIdentity = decode(ADVDeviceIdentity, account.details)
	const accountPrefix = deviceIdentity.deviceType === ADV_HOSTED ? ADV_HOSTED_ACCOUNT_SIG_PREFIX : ADV_ACCOUNT_SIG_PREFIX
	const signed = Buffer.concat([accountPrefix, account.details, creds.signedIdentityKey.public])
	if (!curve.verify(account.accountSignatureKey, signed, account.accountSignature)) {
		throw new PairingError('account signature does not verify')
	}

	const deviceSignature = curve.sign(
		creds.signedIdentityKey,
		Buffer.concat([ADV_DEVICE_SIG_PREFIX, account.details, creds.signedIdentityKey.public, account.accountSignatureKey]),
	)

	const stored = {
		details: Buffer.from(account.details),
		accountSignatureKey: Buffer.from(account.accountSignatureKey),
		accountSignature: Buffer.from(account.accountSignature),
		deviceSignature,
	}

	const biz = child(success, 'biz')
	const platform = child(success, 'platform')?.attrs.name ?? null

	return {
		update: {
			account: stored,
			me: { id: device.attrs.jid, lid: device.attrs.lid ?? null },
			platform,
			business: Boolean(biz),
		},
		observed: { platform, biz: biz ? Object.keys(biz.attrs) : null, keyIndex: deviceIdentity.keyIndex },
		reply: {
			tag: 'iq',
			attrs: { to: 's.whatsapp.net', type: 'result', id: stanza.attrs.id },
			content: [
				{
					tag: 'pair-device-sign',
					attrs: {},
					content: [
						{
							tag: 'device-identity',
							attrs: { 'key-index': String(deviceIdentity.keyIndex ?? 0) },
							content: encodeDeviceIdentity(stored, { withSignatureKey: false }),
						},
					],
				},
			],
		},
	}
}

/** The signed device identity, as a retry receipt (with key) or the pairing reply (without) carries it. */
export function encodeDeviceIdentity(account, { withSignatureKey }) {
	const fields = { details: account.details, accountSignature: account.accountSignature, deviceSignature: account.deviceSignature }
	if (withSignatureKey && account.accountSignatureKey?.length) fields.accountSignatureKey = account.accountSignatureKey
	return encode(ADVSignedDeviceIdentity, fields)
}
