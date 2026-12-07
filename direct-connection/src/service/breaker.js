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
//
// A contact can send unreadable messages on purpose, and a session stopped
// here waits for a person, so one sender counts for at most `perSender`
// failures: our key state breaking shows across contacts, a hostile or broken
// contact shows in one. Past `inTenMinutes` of its own, that sender is `quiet`
// instead: it gets no more retry receipts, so the traffic stays bounded too.
// The seller's own devices pass no sender and are not capped: nobody else can
// produce those failures.

const TEN_MINUTES = 10 * 60_000
const HOUR = 60 * 60_000

export const LIMITS = { inTenMinutes: 5, hourlyRate: 0.2, hourlyMinimum: 20, perSender: 2 }

export class Breaker {
	constructor({ now = Date.now } = {}) {
		this.now = now
		this.seen = new Map() // sender and message id -> { at, failed, sender }
	}

	// The sender picks the id, so the id alone would let one contact's message
	// overwrite another's.
	key(id, sender) {
		return `${sender ?? ''}|${id}`
	}

	decrypted(id, sender = null) {
		this.seen.set(this.key(id, sender), { at: this.now(), failed: false, sender })
	}

	failed(id, sender = null) {
		const key = this.key(id, sender)
		if (!this.seen.get(key)?.failed) this.seen.set(key, { at: this.now(), failed: true, sender })
	}

	/** Whether this sender's failures are its own trouble: stop asking it to send again. */
	quiet(sender) {
		if (sender === null) return false
		const since = this.now() - TEN_MINUTES
		return [...this.seen.values()].filter(entry => entry.failed && entry.sender === sender && entry.at >= since).length > LIMITS.inTenMinutes
	}

	/** The failures that count: no more than `perSender` from any one contact. */
	capped(failures) {
		const bySender = new Map()
		return failures.filter(({ sender }) => {
			if (sender === null) return true
			bySender.set(sender, (bySender.get(sender) ?? 0) + 1)
			return bySender.get(sender) <= LIMITS.perSender
		})
	}

	/** Null while the session may run; otherwise why it must stop. */
	check() {
		const now = this.now()
		for (const [id, { at }] of this.seen) if (now - at > HOUR) this.seen.delete(id)

		const hour = [...this.seen.values()]
		const failures = hour.filter(entry => entry.failed)
		if (this.capped(failures.filter(({ at }) => now - at <= TEN_MINUTES)).length >= LIMITS.inTenMinutes) return 'decrypt_failures_10min'

		// What the cap leaves out leaves the total too, or a flood of failures
		// from one contact would hide everybody else's.
		const failed = this.capped(failures).length
		const total = hour.length - failures.length + failed
		if (total >= LIMITS.hourlyMinimum && failed / total > LIMITS.hourlyRate) return 'decrypt_failure_rate'
		return null
	}
}
