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

	it('lets an hour-old failure go', () => {
		const { b, advance } = breaker()
		for (const id of ['a', 'b', 'c', 'd']) b.failed(id)
		advance(61 * MINUTE)
		b.failed('e')
		expect(b.check()).toBeNull()
	})
})
