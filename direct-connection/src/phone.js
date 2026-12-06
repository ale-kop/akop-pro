// The one shape a WhatsApp number is compared in — a port of
// app/Support/WhatsApp/PhoneNumber.php (normalize, matches, variants), because
// the sidecar decides which numbers are excluded and Laravel decides which
// customer a number is, and the two must agree on what "the same number" means.
//
// A Brazilian mobile arrives with and without its ninth digit; both are the
// same line. test/fixtures/phone-numbers.json is run by both test suites, so
// the two implementations cannot drift (the PHP file warns about exactly that).

export const normalize = number => String(number ?? '').replace(/\D/g, '').replace(/^0+/, '')

const comparable = digits => {
	const parts = digits.match(/^55(\d{2})9(\d{8})$/)
	return parts ? `55${parts[1]}${parts[2]}` : digits
}

export function matches(a, b) {
	const x = normalize(a)
	const y = normalize(b)
	return x !== '' && y !== '' && comparable(x) === comparable(y)
}

/** Every spelling the same line can be stored under. */
export function variants(number) {
	const digits = normalize(number)
	if (digits === '') return []

	const short = comparable(digits)
	const parts = short.match(/^55(\d{2})(\d{8})$/)
	return parts ? [short, `55${parts[1]}9${parts[2]}`] : [digits]
}
