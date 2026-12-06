import { describe, expect, it } from 'vitest'
import { curve } from '../src/crypto.js'
import {
	BAD_MAC,
	MISSING_PREKEY,
	MISSING_SIGNED_PREKEY,
	NO_SESSION,
	OLD_COUNTER,
	decryptMessage,
	decryptPreKeyMessage,
	emptyRecord,
	registrationIdOf,
} from '../src/signal/session.js'
import { Sender } from './helpers/sender.js'

function recipient({ withPreKey = true } = {}) {
	const identity = curve.generateKeyPair()
	const signedPreKey = { keyId: 7, ...curve.generateKeyPair() }
	const preKey = withPreKey ? { keyId: 42, ...curve.generateKeyPair() } : undefined
	const preKeys = new Map(preKey ? [[preKey.keyId, preKey]] : [])
	return {
		bundle: { identity: identity.public, signedPreKey, preKey },
		keys: {
			identity,
			signedPreKey: id => (id === signedPreKey.keyId ? signedPreKey : undefined),
			preKey: id => preKeys.get(id),
		},
		preKeys,
	}
}

/** Receives one envelope the way the client does, saving the record only on success. */
function receive(state, envelope) {
	const result =
		envelope.type === 'pkmsg'
			? decryptPreKeyMessage(state.record, envelope.body, state.keys)
			: decryptMessage(state.record, envelope.body, state.keys)
	state.record = result.record
	if (result.usedPreKeyId !== undefined) state.preKeys.delete(result.usedPreKeyId)
	return result.plaintext.toString()
}

describe('the signal session, receiving side', () => {
	it('opens a session from a first message and reads what follows', () => {
		const state = { ...recipient(), record: emptyRecord() }
		const sender = new Sender(state.bundle)

		expect(receive(state, sender.encrypt('olá'))).toBe('olá')
		expect(state.preKeys.has(42)).toBe(false)
		expect(registrationIdOf(state.record)).toBe(4321)

		expect(receive(state, sender.encrypt('tudo bem?'))).toBe('tudo bem?')

		sender.established()
		expect(receive(state, sender.encrypt('fechado'))).toBe('fechado')
	})

	it('works without a one-time prekey, as when the server ran out of them', () => {
		const state = { ...recipient({ withPreKey: false }), record: emptyRecord() }
		const sender = new Sender(state.bundle)

		expect(receive(state, sender.encrypt('sem prekey'))).toBe('sem prekey')
	})

	it('reads messages that arrive out of order, and each only once', () => {
		const state = { ...recipient(), record: emptyRecord() }
		const sender = new Sender(state.bundle)
		receive(state, sender.encrypt('primeira'))
		sender.established()

		const second = sender.encrypt('segunda')
		const third = sender.encrypt('terceira')

		expect(receive(state, third)).toBe('terceira')
		expect(receive(state, second)).toBe('segunda')
		expect(() => receive(state, second)).toThrow(expect.objectContaining({ code: OLD_COUNTER }))
	})

	it('follows the sender onto a new ratchet key', () => {
		const state = { ...recipient(), record: emptyRecord() }
		const sender = new Sender(state.bundle)
		receive(state, sender.encrypt('antes'))
		sender.established()

		// What the sender would ratchet against after reading one of our messages.
		const ourRatchet = Buffer.from(state.record.sessions[0].ourRatchet.public, 'base64')
		sender.ratchetForward(ourRatchet)

		expect(receive(state, sender.encrypt('depois'))).toBe('depois')
	})

	it('keeps the previous session for messages still in flight to it', () => {
		const state = { ...recipient(), record: emptyRecord() }
		const old = new Sender(state.bundle)
		receive(state, old.encrypt('sessão antiga'))
		old.established()
		const late = old.encrypt('atrasada')

		state.preKeys.set(43, { keyId: 43, ...curve.generateKeyPair() })
		const fresh = new Sender(
			{ ...state.bundle, preKey: state.preKeys.get(43) },
			{ registrationId: 99, identity: old.identity },
		)
		receive(state, fresh.encrypt('sessão nova'))

		expect(receive(state, late)).toBe('atrasada')
		expect(registrationIdOf(state.record)).toBe(99)
	})

	it('never moves the ratchet on a message that fails', () => {
		const state = { ...recipient(), record: emptyRecord() }
		const sender = new Sender(state.bundle)
		receive(state, sender.encrypt('ok'))
		sender.established()

		const before = JSON.stringify(state.record)
		const tampered = sender.encrypt('adulterada')
		tampered.body[tampered.body.length - 1] ^= 0xff

		expect(() => receive(state, tampered)).toThrow(expect.objectContaining({ code: BAD_MAC }))
		expect(JSON.stringify(state.record)).toBe(before)
	})

	it('names the missing key a first message needs', () => {
		const state = { ...recipient(), record: emptyRecord() }
		const sender = new Sender(state.bundle)
		state.preKeys.clear()
		expect(() => receive(state, sender.encrypt('x'))).toThrow(expect.objectContaining({ code: MISSING_PREKEY }))

		const other = { ...recipient(), record: emptyRecord() }
		const stranger = new Sender({ ...other.bundle, signedPreKey: { ...other.bundle.signedPreKey, keyId: 8 } })
		expect(() => receive(other, stranger.encrypt('x'))).toThrow(
			expect.objectContaining({ code: MISSING_SIGNED_PREKEY }),
		)
	})

	it('refuses a plain message with no session to read it', () => {
		const state = { ...recipient(), record: emptyRecord() }
		const sender = new Sender(state.bundle)
		sender.established()
		expect(() => receive(state, sender.encrypt('x'))).toThrow(expect.objectContaining({ code: NO_SESSION }))
	})
})
