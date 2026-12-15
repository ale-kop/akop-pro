// What a session does after its connection closes: README.md's session
// lifecycle table, as one pure function so every row of it is a test.
//
// The rule underneath every row: reconnecting is traffic, and a client that
// reconnects into the same refusal is the anomaly the design promised not to
// produce. So anything we do not understand gets one retry and then a person.

import { DisconnectReason as R } from '../client.js'

const BACKOFF_FIRST_MS = 2_000
const BACKOFF_MAX_MS = 5 * 60_000
const MAX_RECONNECTS_PER_HOUR = 10
const MAX_BAD_SESSIONS_IN_A_ROW = 3

/**
 * @param close { code, reason, handshaken, answered } from the client
 * @param history { reconnectsLastHour, badSessionsInARow, unknownInARow, outdatedInARow, unlinking }
 * @returns { action: 'reconnect' | 'stop', delayMs?, status, wipe?, fleetStop?, endedBy?, refreshVersion? }
 */
export function afterClose(close, history = {}, random = Math.random) {
	const { code } = close
	const attempt = (history.reconnectsLastHour ?? 0) + 1
	const backoff = () => Math.round(Math.min(BACKOFF_MAX_MS, BACKOFF_FIRST_MS * 2 ** (attempt - 1)) * (0.8 + random() * 0.4))
	const reconnect = (extra = {}) =>
		attempt > MAX_RECONNECTS_PER_HOUR
			? { action: 'stop', status: 'degraded', reason: 'reconnect_storm' }
			: { action: 'reconnect', status: 'reconnecting', delayMs: backoff(), ...extra }

	switch (code) {
		case R.restartRequired:
			// Normal right after pairing.
			return { action: 'reconnect', status: 'reconnecting', delayMs: 0 }

		case R.loggedOut:
			// Our own unlink closes with a 401 that confirms nothing; the unlink
			// itself reports what confirmed it. Unrequested, the phone (or
			// WhatsApp) removed the device.
			return { action: 'stop', status: 'ended', wipe: true, endedBy: history.unlinking ? 'us' : 'phone' }

		case R.forbidden:
			// A possible ban: this session's creds go, and every other session
			// stops until a person looks.
			return { action: 'stop', status: 'ended', wipe: true, endedBy: 'whatsapp', fleetStop: true }

		case R.connectionReplaced:
			// Another socket holds these creds. Two clients fighting is the worst
			// traffic there is: never reconnect into it.
			return { action: 'stop', status: 'degraded', reason: 'replaced' }

		case R.multideviceMismatch:
			return { action: 'stop', status: 'ended', wipe: true, endedBy: 'system' }

		case R.pairingRefused:
			return { action: 'stop', status: 'ended', wipe: true, endedBy: 'system', reason: 'pairing_refused' }

		case R.outdated:
			// The client revision moved (it does, several times a day): refresh
			// once and try once; a second refusal is not a revision problem.
			return (history.outdatedInARow ?? 0) >= 1
				? { action: 'stop', status: 'degraded', reason: 'outdated_twice' }
				: reconnect({ refreshVersion: true, delayMs: 0 })
	}

	// The server took our hello and then closed without a word: it refused
	// what we sent (seen live with the desktop tuple). The same hello again is
	// the same refusal.
	if (close.handshaken && !close.answered) return { action: 'stop', status: 'degraded', reason: 'refused_silently' }

	if (code === R.badSession) {
		// The server's own internal error (a code or a <failure> of 500), or a
		// frame we could not read: WhatsApp Web reconnects and keeps the creds,
		// so it is transient, never a wipe — but three in a row is somebody's to read.
		return (history.badSessionsInARow ?? 0) + 1 >= MAX_BAD_SESSIONS_IN_A_ROW
			? { action: 'stop', status: 'degraded', reason: 'bad_session_repeated' }
			: reconnect()
	}

	if ([R.connectionClosed, R.connectionLost, R.unavailableService].includes(code)) return reconnect()

	// Anything else: once, then a person.
	return (history.unknownInARow ?? 0) >= 1 ? { action: 'stop', status: 'degraded', reason: `unknown_${code}` } : reconnect()
}
