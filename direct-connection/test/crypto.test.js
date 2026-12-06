import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'
import { curve, prefixed } from '../src/crypto.js'

// Recorded once from Signal's libsignal-client 0.106.1, before it was removed:
// `theirs` were signed by it, `ours` were signed here and verified by it, and
// `agreement` holds its X25519 results. See the header of src/crypto.js.
const vectors = JSON.parse(readFileSync(new URL('./fixtures/xeddsa-vectors.json', import.meta.url), 'utf8'))
const hex = s => Buffer.from(s, 'hex')

describe('XEdDSA over node:crypto', () => {
	it('verifies what libsignal signed', () => {
		for (const v of vectors.theirs) expect(curve.verify(hex(v.public), hex(v.message), hex(v.signature))).toBe(true)
	})

	it('still verifies the signatures libsignal accepted from us', () => {
		for (const v of vectors.ours) expect(curve.verify(hex(v.public), hex(v.message), hex(v.signature))).toBe(true)
	})

	it('accepts a public key in Signal’s 33-byte form too', () => {
		const v = vectors.theirs[0]
		expect(curve.verify(prefixed(hex(v.public)), hex(v.message), hex(v.signature))).toBe(true)
	})

	it('refuses a changed message, a changed signature, a wrong key and the sign bit flipped', () => {
		const v = vectors.theirs[3]
		const sig = hex(v.signature)

		expect(curve.verify(hex(v.public), Buffer.concat([hex(v.message), Buffer.from([0])]), sig)).toBe(false)
		expect(curve.verify(hex(vectors.theirs[4].public), hex(v.message), sig)).toBe(false)

		const flipped = Buffer.from(sig)
		flipped[10] ^= 1
		expect(curve.verify(hex(v.public), hex(v.message), flipped)).toBe(false)

		const sign = Buffer.from(sig)
		sign[63] ^= 0x80
		expect(curve.verify(hex(v.public), hex(v.message), sign)).toBe(false)

		expect(curve.verify(hex(v.public), hex(v.message), sig.subarray(0, 63))).toBe(false)
	})

	it('signs what it then verifies, and cannot sign without a seed', () => {
		const pair = curve.generateKeyPair()
		const message = Buffer.from('identidade')
		expect(curve.verify(pair.public, message, curve.sign(pair, message))).toBe(true)
		expect(() => curve.sign({ private: pair.private, public: pair.public }, message)).toThrow('cannot sign')
	})
})

describe('X25519 over node:crypto', () => {
	it('agrees with libsignal', () => {
		for (const v of vectors.agreement) {
			// Their private with our public; the reverse was checked when recording.
			expect(curve.sharedKey(hex(v.private), hex(v.public))).toEqual(hex(v.shared))
		}
	})

	it('agrees with itself from both sides', () => {
		const a = curve.generateKeyPair()
		const b = curve.generateKeyPair()
		expect(curve.sharedKey(a.private, b.public)).toEqual(curve.sharedKey(b.private, prefixed(a.public)))
	})
})
