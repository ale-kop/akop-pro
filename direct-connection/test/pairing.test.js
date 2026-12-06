import { describe, expect, it } from 'vitest'
import { ADVSignedDeviceIdentity, ADVSignedDeviceIdentityHMAC, decode, encode } from '../src/proto.js'
import { curve, hmacSha256, randomBytes } from '../src/crypto.js'
import {
	PairingError,
	acceptPairSuccess,
	freshCreds,
	qrData,
	newPairingCode,
	unwrapPrimaryEphemeral,
	wrapCompanionEphemeral,
} from '../src/pairing.js'

import { phoneVouchesFor } from './helpers/pairing.js'

describe('pairing', () => {
	it('encodes the four registration fields directly for the in-app scanner', () => {
		const creds = freshCreds()
		const fields = qrData('2@fixture-reference', creds).split(',')
		expect(fields).toHaveLength(4)
		expect(fields[0]).toBe('2@fixture-reference')
		expect(Buffer.from(fields[1], 'base64')).toEqual(Buffer.from(creds.noiseKey.public))
		expect(Buffer.from(fields[2], 'base64')).toEqual(Buffer.from(creds.signedIdentityKey.public))
		expect(Buffer.from(fields[3], 'base64')).toEqual(Buffer.from(creds.advSecretKey))
	})
	it('accepts what the phone signed, and countersigns it', () => {
		const creds = freshCreds()
		const accountKey = curve.generateKeyPair()
		const { update, observed, reply } = acceptPairSuccess(phoneVouchesFor(creds, { accountKey }), creds)

		expect(update.me).toEqual({ id: '5520900000001:7@s.whatsapp.net', lid: '123456789012345:7@lid' })
		expect(update.business).toBe(false)
		expect(observed.platform).toBe('android')

		expect(reply.attrs).toMatchObject({ type: 'result', id: 'P1' })
		const identity = reply.content[0].content[0]
		expect(identity.attrs['key-index']).toBe('3')

		// The reply leaves the account key out; our signature verifies under our identity.
		const sent = decode(ADVSignedDeviceIdentity, identity.content)
		expect(sent.accountSignatureKey?.length ?? 0).toBe(0)
		const signedByUs = Buffer.concat([Buffer.from([6, 1]), sent.details, creds.signedIdentityKey.public, accountKey.public])
		expect(curve.verify(creds.signedIdentityKey.public, signedByUs, sent.deviceSignature)).toBe(true)
	})

	it('reads a Business account from the raw stanza', () => {
		const creds = freshCreds()
		const { update, observed } = acceptPairSuccess(phoneVouchesFor(creds, { biz: true }), creds)
		expect(update.business).toBe(true)
		expect(observed.biz).toEqual(['name'])
	})

	it('refuses an identity not wrapped under our secret', () => {
		const creds = freshCreds()
		expect(() => acceptPairSuccess(phoneVouchesFor(creds, { hmacKey: randomBytes(32) }), creds)).toThrow(PairingError)
	})

	it('refuses an account signature over someone else’s identity', () => {
		const creds = freshCreds()
		const stanza = phoneVouchesFor(freshCreds())
		const inner = decode(ADVSignedDeviceIdentityHMAC, stanza.content[0].content[0].content)
		stanza.content[0].content[0].content = encode(ADVSignedDeviceIdentityHMAC, {
			details: inner.details,
			hmac: hmacSha256(creds.advSecretKey, inner.details),
		})
		expect(() => acceptPairSuccess(stanza, creds)).toThrow('account signature')
	})

	it('shows eight characters the phone can type', () => {
		expect(newPairingCode(Buffer.from([0, 0, 0, 0, 0]))).toBe('11111111')
		expect(newPairingCode()).toMatch(/^[1-9A-HJ-NP-TV-Z]{8}$/)
	})

	it('wraps the ephemeral key so only the code opens it', () => {
		const creds = { ...freshCreds(), pairingCode: 'ABCD2345' }
		const wrapped = wrapCompanionEphemeral(creds)
		expect(unwrapPrimaryEphemeral(creds, wrapped)).toEqual(Buffer.from(creds.pairingEphemeralKeyPair.public))
		expect(unwrapPrimaryEphemeral({ ...creds, pairingCode: 'ABCD2346' }, wrapped)).not.toEqual(
			Buffer.from(creds.pairingEphemeralKeyPair.public),
		)
	})
})
