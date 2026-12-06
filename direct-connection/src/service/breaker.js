// The decryption breaker (README.md, "Decryption failures"): a session whose 1:1
// messages stop decrypting is most likely failing on our own key state, and
// every retry receipt it sends is traffic. Past a limit it stops, and a
// person reads the trail before it runs again.
//
// Counted per message, not per attempt: a message retried five times is one
// failure, and one that decrypts on a retry is none. Group and Status
// (sender-key) failures never reach here — they are routine on a new
// companion. The 487 NACK ("key used already or never filled") is counted
// too: our receiver reports that failure before it NACKs.

const TEN_MINUTES = 10 * 60_000
const HOUR = 60 * 60_000

export const LIMITS = { inTenMinutes: 5, hourlyRate: 0.2, hourlyMinimum: 20 }

export class Breaker {
	constructor({ now = Date.now } = {}) {
		this.now = now
		this.seen = new Map() // message id -> { at, failed }
	}

	decrypted(id) {
		this.seen.set(id, { at: this.now(), failed: false })
	}

	failed(id) {
		if (!this.seen.get(id)?.failed) this.seen.set(id, { at: this.now(), failed: true })
	}

	/** Null while the session may run; otherwise why it must stop. */
	check() {
		const now = this.now()
		for (const [id, { at }] of this.seen) if (now - at > HOUR) this.seen.delete(id)

		const hour = [...this.seen.values()]
		const failed = hour.filter(entry => entry.failed)
		if (failed.filter(({ at }) => now - at <= TEN_MINUTES).length >= LIMITS.inTenMinutes) return 'decrypt_failures_10min'
		if (hour.length >= LIMITS.hourlyMinimum && failed.length / hour.length > LIMITS.hourlyRate) return 'decrypt_failure_rate'
		return null
	}
}
