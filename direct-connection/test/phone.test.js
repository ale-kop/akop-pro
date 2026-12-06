import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'
import { matches, normalize, variants } from '../src/phone.js'

// The same file tests/Feature/PhoneNumberParityTest.php reads: both sides
// answer every case the same way, or one of the two suites is red.
const fixtures = JSON.parse(readFileSync(new URL('./fixtures/phone-numbers.json', import.meta.url), 'utf8'))

describe('phone numbers, as Laravel compares them', () => {
	it.each(fixtures.numbers)('$input', ({ input, normalize: normalized, variants: spelled }) => {
		expect(normalize(input)).toBe(normalized)
		expect(variants(input)).toEqual(spelled)
	})

	it.each(fixtures.pairs)('$a ~ $b', ({ a, b, matches: same }) => {
		expect(matches(a, b)).toBe(same)
	})
})
