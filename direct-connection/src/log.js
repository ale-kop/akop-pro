// The logger. An allowlist, not a filter: a line carries its level, its
// message, and only the fields named in FIELDS — never a node, a key, a JID
// or a message body. Whatever survives is masked once more, because an error
// message from a protocol layer can quote a stanza.
//
// JIDs turn up wherever a stanza or an error context is logged (the reference
// logs them freely at warn/error), and a Signal address is `user.device`, with
// no domain to match — so any run of ten or more digits is masked as well.

const FIELDS = new Set([
	'code',
	'reason',
	'state',
	'tag',
	'type',
	'stage',
	'count',
	'counts',
	'kind',
	'via',
	'ms',
	'attempt',
	'linked_device_id',
	'platform',
	'business',
	'version',
	'refused',
	'err',
])

const JID = /[^\s"'<>]*@(s\.whatsapp\.net|c\.us|lid|g\.us|broadcast|newsletter|hosted|hosted\.lid)\b/g
const DIGITS = /\d{10,}/g

export const mask = text => String(text).replace(JID, '[jid]').replace(DIGITS, '[digits]')

function clean(value, depth = 0) {
	if (value === null || value === undefined) return value
	if (typeof value === 'number' || typeof value === 'boolean') return value
	if (typeof value === 'string') return mask(value)
	if (value instanceof Error) return mask(value.message)
	// Deep enough for a summary of counts (counts → history → chunk → field), no deeper.
	if (depth < 4 && typeof value === 'object' && !Buffer.isBuffer(value) && !(value instanceof Uint8Array)) {
		return Object.fromEntries(Object.entries(value).map(([k, v]) => [mask(k), clean(v, depth + 1)]))
	}
	return '[dropped]'
}

export function createLogger({ write = line => process.stderr.write(`${line}\n`), level = 'info' } = {}) {
	const levels = { debug: 10, info: 20, warn: 30, error: 40 }
	const threshold = levels[level] ?? levels.info

	const log = (name, msg, fields = {}) => {
		if (levels[name] < threshold) return
		const line = { t: new Date().toISOString(), level: name, msg: mask(msg) }
		for (const [key, value] of Object.entries(fields)) {
			if (FIELDS.has(key)) line[key] = clean(value)
		}
		write(JSON.stringify(line))
	}

	return {
		debug: (msg, fields) => log('debug', msg, fields),
		info: (msg, fields) => log('info', msg, fields),
		warn: (msg, fields) => log('warn', msg, fields),
		error: (msg, fields) => log('error', msg, fields),
	}
}

/** Uncaught errors can carry a stanza in their data: they go through the same logger. */
export function captureUncaught(logger) {
	// After an uncaught exception the process state is unknown: log and exit,
	// and let supervisor start a clean one. No clean-shutdown marker is
	// written, so the next start treats the period as lossy, which it was.
	process.on('uncaughtException', error => {
		logger.error('uncaught exception', { err: error })
		process.exit(1)
	})
	process.on('unhandledRejection', error => logger.error('unhandled rejection', { err: error }))
}
