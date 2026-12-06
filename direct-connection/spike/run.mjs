// Phase 0: our client, the owner's number only, nothing written anywhere but
// this machine's spike directory.
//
//   node spike/run.mjs --pair 5520987654321            # first run: pair by code
//   node spike/run.mjs                                  # later runs: log in
//   node spike/run.mjs --proxy 127.0.0.1:PORT             # behind an egress proxy
//   node spike/run.mjs --browser "Mac OS,Desktop,14.4.1" --full-history
//   node spike/run.mjs --unlink                         # remove this device from the phone, then wipe
//
// It answers the phase-0 questions by counting, never by keeping content: the
// kinds of message that arrive and from which scope, what a history sync
// offers, how many chats arrive by LID alone, and every stanza a reading
// session sends (`stanzas.jsonl`, shapes only: tags, protocol attributes,
// child tags, byte lengths — no JIDs, no ids, no bodies).

import { appendFileSync, mkdirSync } from 'node:fs'
import { homedir } from 'node:os'
import { join } from 'node:path'
import { parseArgs } from 'node:util'
import { LinkedDeviceClient, DisconnectReason, ORIGIN } from '../src/client.js'
import { Keys } from '../src/signal/keys.js'
import { Store, loadKey } from '../src/store.js'
import { freshCreds } from '../src/pairing.js'
import { captureUncaught, createLogger } from '../src/log.js'
import { httpsGet } from '../src/net/tunnel.js'
import { downloadMedia } from '../src/media.js'
import { HistorySync, decode } from '../src/proto.js'
import { inflateHistory, unwrap } from '../src/receive.js'
import { isLid, isUser } from '../src/binary/jid.js'
import { hmacSha256, randomBytes } from '../src/crypto.js'

const { values: args } = parseArgs({
	options: {
		dir: { type: 'string', default: join(homedir(), '.akop-linked-spike') },
		pair: { type: 'string' },
		proxy: { type: 'string' },
		browser: { type: 'string', default: 'Mac OS,Chrome,14.4.1' },
		'full-history': { type: 'boolean', default: false },
		debug: { type: 'boolean', default: false },
		unlink: { type: 'boolean', default: false },
	},
})

const logger = createLogger({ level: args.debug ? 'debug' : 'info' })
captureUncaught(logger)

mkdirSync(args.dir, { recursive: true, mode: 0o700 })
const store = new Store(join(args.dir, 'store'), loadKey(join(args.dir, 'store.key'), { create: true }))
const keys = new Keys(store)
if (args.unlink && !keys.creds()?.me) {
	process.stdout.write('\n  Nada pareado neste diretório.\n\n')
	process.exit(0)
}
if (!keys.creds()) keys.saveCreds(freshCreds())

const proxy = args.proxy ? { host: args.proxy.split(':')[0], port: Number(args.proxy.split(':')[1]) } : null
const config = {
	browser: args.browser.split(','),
	fullHistory: args['full-history'],
	proxy,
	version: await currentVersion(),
}
// The revision as a number: the logger masks any long run of digits in a string.
logger.info('starting', { version: config.version[2], platform: config.browser.join(' / ') })

// --- What phase 0 counts ------------------------------------------------------

const counts = { messages: {}, failures: {}, refused: 0, nacks: {}, retries: 0, history: [] }
const mappedLids = new Set()

// Is a message's stanza id the same live and inside a history chunk? Ids are
// compared as HMACs under a key that lives only in this process, so the file
// and the log never see one.
const idKey = randomBytes(32)
const idTag = id => hmacSha256(idKey, Buffer.from(String(id))).subarray(0, 12).toString('hex')
const liveIds = new Set()
const historyIds = new Set()

// Can a decision screen name the chats the way the seller knows them? Counted
// per 1:1 chat across every chunk, in memory; no name is logged or written.
// `name` and `displayName` are what the history offers for a chat; a push name
// is what the contact calls themselves. A `name` that differs from the push
// name is the closest the history comes to the seller's address book.
const chatNames = new Map() // chat id → { name, displayName }
const pushNames = new Map() // jid → push name
const bare = jid => (jid ?? '').split('@')[0].split(':')[0]
const lidChats = new Set()
const bump = (bucket, key) => (bucket[key] = (bucket[key] ?? 0) + 1)
const stanzas = join(args.dir, 'stanzas.jsonl')

const hooks = {
	onMessage(envelope, message, kind) {
		if (envelope.scope === 'chat' && !envelope.peer) liveIds.add(idTag(envelope.id))
		bump(counts.messages, `${envelope.scope}:${envelope.peer ? 'peer' : envelope.fromMe ? 'out' : 'in'}:${kind}:${envelope.offline ? 'offline' : 'live'}`)
		const notification = unwrap(message)?.protocolMessage?.historySyncNotification
		// Runs inside the receive commit, which must not await: the download
		// happens after, and only its counts are kept.
		if (notification) setImmediate(() => countHistory(notification))
	},
	onFailure: (_, code) => bump(counts.failures, code),
	onRefused: () => counts.refused++,
	onNack: code => bump(counts.nacks, code),
	onSent: node => {
		if (node.tag === 'receipt' && node.attrs.type === 'retry') counts.retries++
		record('out', node)
	},
	onReceived: node => record('in', node),
}

// --- The connection loop ---------------------------------------------------------

let attempt = 0
let stopping = false
let client

async function run() {
	client = new LinkedDeviceClient({ keys, store, config, logger, pairWith: keys.creds().me ? null : args.pair, hooks })

	client.on('pairing-code', code => {
		logger.info('pairing code ready')
		process.stdout.write(`\n  No celular: Aparelhos conectados → Conectar com número de telefone → ${code}\n\n`)
	})
	client.on('pairing-refused', ({ reason, code }) => logger.error('pairing refused by the server', { reason, code }))
	client.on('qr', qr => process.stdout.write(`\n  QR (render it with any QR tool):\n  ${qr}\n\n`))
	client.on('paired', observed => logger.info('paired', { platform: observed.platform, business: observed.biz !== null }))
	client.on('open', state => {
		attempt = 0
		logger.info('connected', state)
		if (args.unlink) unlink()
	})
	client.on('caught-up', ({ count }) => logger.info('caught up', { count }))
	const current = client
	current.on('close', ({ code, reason }) => {
		logger.warn('closed', { code, reason })
		if (stopping) return
		// Closed before the server said a word: it refused what we sent (seen
		// live with the desktop tuple). Sending the same thing again is the
		// reconnect loop the design forbids.
		if (!current.answered) {
			logger.error('stopping: the server closed before answering', { code })
			return shutdown()
		}
		reconnect(code)
	})

	try {
		await current.connect()
	} catch (error) {
		logger.error('connect failed', { err: error })
		// The 'close' handler decides what happens next, exactly once; ending
		// an already-closed client does nothing.
		current.end(DisconnectReason.connectionClosed, 'connect failed')
	}
}

async function unlink() {
	stopping = true
	const outcome = await client.unlink()
	logger.info('unlink', { state: outcome ?? 'unconfirmed' })
	if (outcome) {
		// Confirmed: nothing of this session is kept.
		store.wipe()
		process.stdout.write('\n  Aparelho removido do celular. Store apagado.\n\n')
	} else {
		// Kept, so a later login refused with 401 can still confirm it.
		process.stdout.write('\n  Sem confirmação do servidor. Remova "Chrome (Mac OS)" em Aparelhos conectados.\n\n')
	}
	shutdown()
}

function reconnect(code) {
	if (code === DisconnectReason.restartRequired) return run()

	// Nobody asked: the seller (or WhatsApp) removed the device. The creds can
	// read and send as the seller and no longer link anything, so they go.
	if (code === DisconnectReason.loggedOut) {
		store.wipe()
		logger.warn('device removed from the phone; store wiped', { code })
		return shutdown()
	}

	// Terminal for the spike: a human looks before anything reconnects.
	if ([DisconnectReason.pairingRefused, DisconnectReason.forbidden, DisconnectReason.connectionReplaced, DisconnectReason.multideviceMismatch].includes(code)) {
		logger.error('stopping: this code needs a person', { code })
		return shutdown()
	}

	attempt++
	if (attempt > 5) {
		logger.error('stopping: too many reconnects', { attempt })
		return shutdown()
	}

	const delay = Math.min(300_000, 2_000 * 2 ** (attempt - 1)) * (0.8 + Math.random() * 0.4)
	logger.info('reconnecting', { attempt, ms: Math.round(delay) })
	setTimeout(run, delay)
}

function shutdown() {
	stopping = true
	counts.names = nameCounts()
	counts.ids = { live: liveIds.size, history: historyIds.size, both: [...liveIds].filter(id => historyIds.has(id)).length }
	client?.end(DisconnectReason.connectionClosed, 'shutdown')
	logger.info('summary', { counts })
	store.close()
	setTimeout(() => process.exit(0), 100)
}

process.on('SIGINT', shutdown)
process.on('SIGTERM', shutdown)
setInterval(() => logger.info('counts', { counts }), 5 * 60_000).unref()

await run()

// --- Helpers -------------------------------------------------------------------------

function nameCounts() {
	const out = { chats: 0, withName: 0, withDisplayName: 0, withPushName: 0, nameDiffersFromPush: 0, withNothing: 0 }
	for (const [id, { name, displayName, alt }] of chatNames) {
		out.chats++
		const push = [bare(id), ...alt].map(key => pushNames.get(key)).find(Boolean)
		if (name) out.withName++
		if (displayName) out.withDisplayName++
		if (push) out.withPushName++
		if (name && push && name !== push) out.nameDiffersFromPush++
		if (!name && !displayName && !push) out.withNothing++
	}
	return out
}

/** WhatsApp Web's current client revision; an outdated one is refused at login. */
async function currentVersion() {
	const fallback = [2, 3000, 1043857760]
	try {
		const { status, body } = await httpsGet('https://web.whatsapp.com/sw.js', {
			proxy: args.proxy ? { host: args.proxy.split(':')[0], port: Number(args.proxy.split(':')[1]) } : null,
			headers: { 'User-Agent': 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/159.0.0.0 Safari/537.36', 'Sec-Fetch-Site': 'none', Origin: ORIGIN },
		})
		const match = status === 200 && body.toString().match(/\\?"client_revision\\?":\s*(\d+)/)
		if (match) return [2, 3000, Number(match[1])]
		logger.warn('client revision not found, using the pinned one', { code: status })
	} catch (error) {
		logger.warn('version check failed, using the pinned one', { err: error })
	}
	return fallback
}

async function countHistory(notification) {
	const started = Date.now()
	try {
		const compressed = notification.initialHistBootstrapInlinePayload?.length
			? Buffer.from(notification.initialHistBootstrapInlinePayload)
			: await downloadMedia(notification, 'history', { proxy })
		const decodeStarted = Date.now()
		const history = decode(HistorySync, inflateHistory(compressed))
		const decodeMs = Date.now() - decodeStarted

		// A chat known only by its LID is offerable once some chunk maps it to a
		// number, so the mappings are collected across every chunk of the run.
		for (const { lidJid } of history.phoneNumberToLidMappings) if (lidJid) mappedLids.add(lidJid.split('@')[0])

		let messages = 0
		let lidOnly = 0
		let oldest = Infinity
		for (const { id, pushname } of history.pushnames) if (id && pushname) pushNames.set(bare(id), pushname)

		for (const conversation of history.conversations) {
			if (isUser(conversation.id)) {
				const known = chatNames.get(conversation.id) ?? {}
				chatNames.set(conversation.id, {
					name: known.name || conversation.name || '',
					displayName: known.displayName || conversation.displayName || '',
					alt: [conversation.pnJid, conversation.lidJid].filter(Boolean).map(bare),
				})
			}
			messages += conversation.messages.length
			if (isLid(conversation.id) && !conversation.pnJid) {
				lidOnly++
				lidChats.add(conversation.id.split('@')[0])
			}
			for (const { message } of conversation.messages) {
				if (message?.key?.id) historyIds.add(idTag(message.key.id))
				const t = Number(message?.messageTimestamp ?? 0)
				if (t && t < oldest) oldest = t
			}
		}

		const summary = {
			syncType: history.syncType,
			chunk: history.chunkOrder,
			progress: history.progress,
			chats: history.conversations.length,
			messages,
			lidOnly,
			mappings: history.phoneNumberToLidMappings.length,
			oldestDays: Number.isFinite(oldest) ? Math.round((Date.now() / 1000 - oldest) / 86400) : null,
			bytes: compressed.length,
			decodeMs,
			totalMs: Date.now() - started,
		}
		summary.lidUnmapped = [...lidChats].filter(lid => !mappedLids.has(lid)).length
		counts.history.push(summary)
		logger.info('history sync', { counts: summary })
	} catch (error) {
		logger.warn('history sync not readable', { err: error })
	}
}

/** The shape of a stanza, never its data. */
const PROTOCOL_ATTRS = new Set(['type', 'xmlns', 'class', 'category', 'stage', 'count', 'code', 'reason', 'v', 'addressing_mode', 'error', 'name'])
function shape(node, depth = 0) {
	const attrs = {}
	for (const [key, value] of Object.entries(node.attrs ?? {})) {
		attrs[key] = PROTOCOL_ATTRS.has(key) && key !== 'name' ? value : '·'
	}
	let content
	if (Array.isArray(node.content)) content = depth < 3 ? node.content.map(c => shape(c, depth + 1)) : `${node.content.length} children`
	else if (node.content instanceof Uint8Array) content = `${node.content.length} bytes`
	else if (typeof node.content === 'string') content = `${node.content.length} chars`
	return content === undefined ? { tag: node.tag, attrs } : { tag: node.tag, attrs, content }
}

function record(direction, node) {
	try {
		appendFileSync(stanzas, `${JSON.stringify({ t: Date.now(), direction, ...shape(node) })}\n`, { mode: 0o600 })
	} catch {}
}
