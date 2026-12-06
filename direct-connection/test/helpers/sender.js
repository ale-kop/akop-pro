// A Signal *sender*, for tests only: X3DH as the initiator and the sending
// half of the Double Ratchet, written from Signal's published specifications
// (signal.org/docs: "The X3DH Key Agreement Protocol", "The Double Ratchet
// Algorithm") and the version 3 wire format in proto/wa.proto. No Signal
// library's source was used; it shares no code with src/signal/session.js, so
// the two agreeing is evidence that both follow the specification.
//
// It lives under test/ because the client must not be able to encrypt a chat
// message at all (src/signal/session.js says why); the contract test checks
// that nothing under src/ imports it.

import { createCipheriv } from 'node:crypto'
import { PreKeySignalMessage, SignalMessage, encode } from '../../src/proto.js'
import { curve, hkdf, hmacSha256, prefixed } from '../../src/crypto.js'

const VERSION_BYTE = (3 << 4) | 3
const ZEROS = Buffer.alloc(32)

function encryptCbc(plaintext, key, iv) {
	const cipher = createCipheriv('aes-256-cbc', key, iv)
	return Buffer.concat([cipher.update(plaintext), cipher.final()])
}

function rootKdf(rootKey, dhOutput) {
	const okm = hkdf(dhOutput, 64, { salt: rootKey, info: 'WhisperRatchet' })
	return [okm.subarray(0, 32), okm.subarray(32, 64)]
}

export class Sender {
	/**
	 * @param bundle what the recipient published: { identity, signedPreKey: { keyId, public }, preKey?: { keyId, public } }
	 */
	constructor(bundle, { registrationId = 4321, identity = curve.generateKeyPair() } = {}) {
		this.bundle = bundle
		this.registrationId = registrationId
		this.identity = identity
		this.base = curve.generateKeyPair()
		this.firstMessages = true

		const agreed = [
			curve.sharedKey(identity.private, bundle.signedPreKey.public),
			curve.sharedKey(this.base.private, bundle.identity),
			curve.sharedKey(this.base.private, bundle.signedPreKey.public),
		]
		if (bundle.preKey) agreed.push(curve.sharedKey(this.base.private, bundle.preKey.public))

		this.rootKey = hkdf(Buffer.concat([Buffer.alloc(32, 0xff), ...agreed]), 32, { salt: ZEROS, info: 'WhisperText' })
		this.theirRatchet = bundle.signedPreKey.public
		this.previousCounter = 0
		this.startSendingChain()
	}

	/** A fresh ratchet pair, and the sending chain it opens against their current ratchet key. */
	startSendingChain() {
		this.ratchet = curve.generateKeyPair()
		const [rootKey, chainKey] = rootKdf(this.rootKey, curve.sharedKey(this.ratchet.private, this.theirRatchet))
		this.rootKey = rootKey
		this.chainKey = chainKey
		this.counter = 0
	}

	/**
	 * What reading a reply carrying a new ratchet key does: the receiving step
	 * (whose chain this sender never needs), then a new sending chain.
	 */
	ratchetForward(theirNewRatchetKey) {
		this.theirRatchet = theirNewRatchetKey
		const [rootKey] = rootKdf(this.rootKey, curve.sharedKey(this.ratchet.private, theirNewRatchetKey))
		this.rootKey = rootKey
		this.previousCounter = this.counter
		this.startSendingChain()
	}

	/** One message: { type: 'pkmsg' | 'msg', body }. `skip` burns that many keys first, as lost messages would. */
	encrypt(plaintext, { skip = 0 } = {}) {
		for (let i = 0; i < skip; i++) this.nextMessageSeed()
		const counter = this.counter
		const seed = this.nextMessageSeed()

		const okm = hkdf(seed, 80, { salt: ZEROS, info: 'WhisperMessageKeys' })
		const ciphertext = encryptCbc(Buffer.from(plaintext), okm.subarray(0, 32), okm.subarray(64, 80))

		const authenticated = Buffer.concat([
			Buffer.from([VERSION_BYTE]),
			encode(SignalMessage, {
				ratchetKey: prefixed(this.ratchet.public),
				counter,
				previousCounter: this.previousCounter,
				ciphertext,
			}),
		])
		const mac = hmacSha256(
			okm.subarray(32, 64),
			Buffer.concat([prefixed(this.identity.public), prefixed(this.bundle.identity), authenticated]),
		).subarray(0, 8)
		const message = Buffer.concat([authenticated, mac])

		if (!this.firstMessages) return { type: 'msg', body: message }

		const first = {
			registrationId: this.registrationId,
			signedPreKeyId: this.bundle.signedPreKey.keyId,
			baseKey: prefixed(this.base.public),
			identityKey: prefixed(this.identity.public),
			message,
		}
		if (this.bundle.preKey) first.preKeyId = this.bundle.preKey.keyId
		return { type: 'pkmsg', body: Buffer.concat([Buffer.from([VERSION_BYTE]), encode(PreKeySignalMessage, first)]) }
	}

	/** Advances the sending chain one step and returns that step's message-key seed. */
	nextMessageSeed() {
		const seed = hmacSha256(this.chainKey, Buffer.from([0x01]))
		this.chainKey = hmacSha256(this.chainKey, Buffer.from([0x02]))
		this.counter += 1
		return seed
	}

	/** The recipient answered, so later messages go out as plain `msg`. */
	established() {
		this.firstMessages = false
	}
}
