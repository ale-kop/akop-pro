import { describe, expect, it } from 'vitest'
import { Breaker } from '../src/service/breaker.js'

const MINUTE = 60_000

function breaker() {
	let clock = 1_800_000_000_000
	const b = new Breaker({ now: () => clock })
	return { b, advance: ms => (clock += ms) }
}

describe('the decryption breaker', () => {
	it('opens at five failed messages in ten minutes', () => {
		const { b } = breaker()
		for (const id of ['a', 'b', 'c', 'd']) b.failed(id)
		expect(b.check()).toBeNull()
		b.failed('e')
		expect(b.check()).toBe('decrypt_failures_10min')
	})

	it('counts a message retried five times once', () => {
		const { b } = breaker()
		for (let i = 0; i < 5; i++) b.failed('same')
		expect(b.check()).toBeNull()
	})

	it('forgets a failure the retry decrypted', () => {
		const { b } = breaker()
		for (const id of ['a', 'b', 'c', 'd']) b.failed(id)
		b.decrypted('d')
		b.failed('e')
		expect(b.check()).toBeNull()
	})

	it('opens past a fifth of at least twenty messages in an hour', () => {
		const { b, advance } = breaker()
		for (let i = 0; i < 15; i++) b.decrypted(`ok${i}`)
		for (let i = 0; i < 4; i++) {
			b.failed(`bad${i}`)
			advance(11 * MINUTE) // never five within ten minutes
		}
		expect(b.check()).toBeNull() // 4 of 19: under the minimum
		b.decrypted('ok-last')
		b.failed('bad-last')
		expect(b.check()).toBe('decrypt_failure_rate') // 5 of 21
	})

	it('is not opened by one contact, however many unreadable messages it sends', () => {
		const { b } = breaker()
		for (let i = 0; i < 100; i++) b.failed(`bad${i}`, 'x@s.whatsapp.net')
		expect(b.check()).toBeNull()

		// Two other contacts failing as well is our state, not theirs.
		for (const sender of ['y@s.whatsapp.net', 'z@s.whatsapp.net']) for (const id of ['1', '2']) b.failed(id, sender)
		expect(b.check()).toBe('decrypt_failures_10min')
	})

	it('does not let one contact’s flood hide everybody else’s failures', () => {
		const { b, advance } = breaker()
		for (let i = 0; i < 16; i++) b.decrypted(`ok${i}`, 'ok@s.whatsapp.net')
		for (let i = 0; i < 4; i++) {
			b.failed('bad', `contact${i}@s.whatsapp.net`)
			advance(11 * MINUTE)
		}
		for (let i = 0; i < 100; i++) b.failed(`flood${i}`, 'x@s.whatsapp.net')
		expect(b.check()).toBe('decrypt_failure_rate') // 6 of 22; over the whole flood it would read 6 of 120
	})

	it('keeps two contacts’ messages apart when they carry the same id', () => {
		const { b } = breaker()
		for (const sender of ['a', 'b', 'c', 'd', 'e']) b.failed('SAME', sender)
		b.decrypted('SAME', 'x')
		expect(b.check()).toBe('decrypt_failures_10min')
	})

	it('goes quiet on a contact past five failures, and only for ten minutes', () => {
		const { b, advance } = breaker()
		for (let i = 0; i < 5; i++) b.failed(`bad${i}`, 'x')
		expect(b.quiet('x')).toBe(false)
		b.failed('bad5', 'x')
		expect([b.quiet('x'), b.quiet('y')]).toEqual([true, false])
		advance(11 * MINUTE)
		expect(b.quiet('x')).toBe(false)
	})

	it('lets an hour-old failure go', () => {
		const { b, advance } = breaker()
		for (const id of ['a', 'b', 'c', 'd']) b.failed(id)
		advance(61 * MINUTE)
		b.failed('e')
		expect(b.check()).toBeNull()
	})
})
