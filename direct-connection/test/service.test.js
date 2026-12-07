import { EventEmitter } from 'node:events'
import { existsSync, mkdtempSync, rmSync } from 'node:fs'
import { request } from 'node:http'
import { tmpdir } from 'node:os'
import { deflateSync } from 'node:zlib'
import { join } from 'node:path'
import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { DisconnectReason as R } from '../src/client.js'
import { createLogger } from '../src/log.js'
import { MediaDownloadError } from '../src/media.js'
import { HistorySync, Message, encode } from '../src/proto.js'
import { parseEnvelope } from '../src/receive.js'
import { ControlServer, requestString, responseString, sign } from '../src/service/control.js'
import { Fleet } from '../src/service/fleet.js'
import { afterClose } from '../src/service/lifecycle.js'

const quiet = createLogger({ write: () => {} })

describe('the lifecycle table', () => {
	const close = (code, extra = {}) => afterClose({ code, handshaken: true, answered: true, ...extra }, {}, () => 0.5)

	it.each([
		[R.restartRequired, { action: 'reconnect', delayMs: 0 }],
		[R.connectionClosed, { action: 'reconnect', status: 'reconnecting' }],
		[R.connectionLost, { action: 'reconnect' }],
		[R.unavailableService, { action: 'reconnect' }],
		[R.badSession, { action: 'reconnect' }],
		[R.loggedOut, { action: 'stop', status: 'ended', wipe: true, endedBy: 'phone' }],
		[R.forbidden, { action: 'stop', status: 'ended', wipe: true, fleetStop: true }],
		[R.connectionReplaced, { action: 'stop', status: 'degraded' }],
		[R.multideviceMismatch, { action: 'stop', status: 'ended', wipe: true }],
		[R.pairingRefused, { action: 'stop', status: 'ended' }],
		[R.outdated, { action: 'reconnect', refreshVersion: true, delayMs: 0 }],
	])('%s → %o', (code, expected) => {
		expect(close(code)).toMatchObject(expected)
	})

	it('never wipes on a 500, and hands three in a row to a person', () => {
		expect(close(R.badSession).wipe).toBeUndefined()
		expect(afterClose({ code: R.badSession }, { badSessionsInARow: 2 })).toMatchObject({ action: 'stop', status: 'degraded' })
	})

	it('refreshes the revision once, and stops at the second refusal', () => {
		expect(afterClose({ code: R.outdated }, { outdatedInARow: 1 })).toMatchObject({ action: 'stop', status: 'degraded' })
	})

	it('stops when the server closed without having answered', () => {
		expect(close(R.connectionClosed, { answered: false })).toMatchObject({ action: 'stop', reason: 'refused_silently' })
		// A line that never came up is not a refusal.
		expect(close(R.connectionClosed, { handshaken: false, answered: false })).toMatchObject({ action: 'reconnect' })
	})

	it('backs off, and stops a storm', () => {
		expect(afterClose({ code: R.connectionClosed }, { reconnectsLastHour: 0 }, () => 0.5).delayMs).toBe(2_000)
		expect(afterClose({ code: R.connectionClosed }, { reconnectsLastHour: 3 }, () => 0.5).delayMs).toBe(16_000)
		expect(afterClose({ code: R.connectionClosed }, { reconnectsLastHour: 7 }, () => 0.5).delayMs).toBe(256_000)
		expect(afterClose({ code: R.connectionClosed }, { reconnectsLastHour: 10 })).toMatchObject({ action: 'stop', reason: 'reconnect_storm' })
	})

	it('gives an unknown code one retry', () => {
		expect(afterClose({ code: 999 }, {})).toMatchObject({ action: 'reconnect' })
		expect(afterClose({ code: 999 }, { unknownInARow: 1 })).toMatchObject({ action: 'stop', status: 'degraded' })
	})

	it('reads a 401 that follows our own unlink as ours', () => {
		expect(afterClose({ code: R.loggedOut }, { unlinking: true })).toMatchObject({ endedBy: 'us' })
	})
})

// --- Sessions over a fake client ---------------------------------------------------

/** A client the test drives: it says what the server would. */
class FakeClient extends EventEmitter {
	constructor(options, log) {
		super()
		this.options = options
		this.log = log
		log.push(this)
	}
	async connect() {
		// A real client that got this far has heard from the server.
		this.handshaken = true
		this.answered = true
	}
	end(code, reason) {
		if (this.closed) return
		this.closed = true
		this.emit('close', { code, reason })
	}
	async unlink() {
		return this.unlinkOutcome ?? 'result'
	}
}

/** Timers the test advances: nothing in a session waits on the clock for real. */
function manualTimers() {
	const pending = []
	return {
		pending,
		setTimeout: (fn, ms) => {
			const timer = { fn, ms }
			pending.push(timer)
			return timer
		},
		clearTimeout: timer => {
			const i = pending.indexOf(timer)
			if (i >= 0) pending.splice(i, 1)
		},
		run: async () => {
			const due = pending.splice(0)
			for (const { fn } of due) await fn()
		},
	}
}

let home
let clients
let timers
let fleet

const tick = () => new Promise(resolve => setImmediate(resolve))
const latest = () => clients.at(-1)

beforeEach(() => {
	home = mkdtempSync(join(tmpdir(), 'linked-service-'))
	clients = []
	timers = manualTimers()
	fleet = new Fleet({
		home,
		revision: { current: async () => [2, 3000, 1] },
		config: { browser: ['Mac OS', 'Chrome', '14.4.1'], proxy: null },
		logger: quiet,
		createClient: options => new FakeClient(options, clients),
		timers,
	})
})

afterEach(() => {
	fleet.shutdown()
	rmSync(home, { recursive: true, force: true })
})

async function paired(id = '7') {
	const session = fleet.session(id)
	const code = session.pair('5520900000001')
	await tick()
	latest().emit('pairing-code', 'ABCD2345')
	await code
	latest().emit('paired', { platform: 'iphone', biz: null })
	latest().end(R.restartRequired)
	await timers.run()
	latest().emit('open')
	return session
}

describe('a session', () => {
	it('does not open a connection after pairing is cancelled during the revision lookup', async () => {
		let answer
		fleet.revision.current = () => new Promise(resolve => { answer = resolve })
		const session = fleet.session('7')
		const pending = session.pair('5520900000001', 'qr')
		const refused = expect(pending).rejects.toThrow('unlinked')
		await session.unlink()
		answer([2, 3000, 1])
		await tick()
		await refused
		expect(clients).toHaveLength(0)
		expect(session.status).toBe('ended')
		expect(existsSync(session.dir)).toBe(false)
	})

	it('pairs, restarts as WhatsApp asks, and connects', async () => {
		const session = await paired()

		expect(session.status).toBe('connected')
		expect(session.record).toMatchObject({ platform: 'iphone', business: false })
		expect(clients[0].options.pairWith).toBe('5520900000001')
		expect(clients[1].options.pairWith).toBeNull()
		expect(fleet.registry.events('7').map(e => e.type)).toEqual(['pairing', 'paired', 'disconnected', 'connected'])
	})

	it('starts over when pairing closes, instead of reconnecting a half-registered device', async () => {
		const session = fleet.session('8')
		const code = session.pair('5520900000001')
		await tick()
		latest().end(R.connectionClosed)

		await expect(code).rejects.toThrow('pairing_closed')
		expect(session.status).toBe('ended')
		expect(existsSync(join(home, 'sessions', '8'))).toBe(false)
	})

	it('ends a refused pairing with the reason', async () => {
		const session = fleet.session('9')
		const code = session.pair('5520900000001')
		await tick()
		latest().emit('pairing-refused', { reason: 'bad-request' })

		await expect(code).rejects.toThrow('pairing_refused:bad-request')
	})

	it('wipes its store when the phone removes it', async () => {
		const session = await paired()
		latest().end(R.loggedOut)

		expect(session.record).toMatchObject({ status: 'ended', endedBy: 'phone' })
		expect(existsSync(join(home, 'sessions', '7'))).toBe(false)
		expect(timers.pending).toHaveLength(0)
	})

	it('never reconnects into a replaced connection', async () => {
		const session = await paired()
		latest().end(R.connectionReplaced)

		expect(session.status).toBe('degraded')
		expect(timers.pending).toHaveLength(0)
	})

	it('stops the whole fleet on a 403, and only a person resumes it, staggered', async () => {
		const banned = await paired('1')
		const other = await paired('2')

		clients.find(c => c === banned.client).end(R.forbidden)

		expect(banned.record).toMatchObject({ status: 'ended', endedBy: 'whatsapp' })
		expect(other.record).toMatchObject({ status: 'degraded', reason: 'fleet_stop' })
		expect(fleet.stopped()).toBe(true)

		fleet.resumeAll()
		expect(timers.pending.map(t => t.ms)).toEqual([0])
		await timers.run()
		expect(other.status).toBe('reconnecting')
	})

	it('reconnects after a dropped line, and answers only the current client’s close', async () => {
		const session = await paired()
		const dropped = latest()
		dropped.end(R.connectionLost)
		expect(session.status).toBe('reconnecting')

		await timers.run()
		const fresh = latest()
		expect(fresh).not.toBe(dropped)

		// A late close from the old socket changes nothing.
		dropped.closed = false
		dropped.end(R.loggedOut)
		expect(session.status).toBe('reconnecting')
	})

	it('unlinks, reports what confirmed it, and forgets everything', async () => {
		const session = await paired()
		latest().unlinkOutcome = 'result'

		expect(await session.unlink()).toBe('result')
		expect(session.record).toMatchObject({ status: 'ended', endedBy: 'us', unlinkOutcome: 'result' })
		expect(existsSync(join(home, 'sessions', '7'))).toBe(false)
	})

	it('does not reconnect a degraded session just to unlink it', async () => {
		const session = await paired()
		latest().end(R.connectionReplaced)
		const before = clients.length

		expect(await session.unlink()).toBe('not_attempted')
		expect(clients).toHaveLength(before)
		expect(session.status).toBe('ended')
	})

	it('reconnects what was live when the service starts again, and nothing else', async () => {
		await paired('1')
		const paused = await paired('2')
		paused.pause()
		fleet.shutdown()

		const restarted = new Fleet({
			home,
			revision: { current: async () => [2, 3000, 1] },
			config: { browser: ['Mac OS', 'Chrome', '14.4.1'], proxy: null },
			logger: quiet,
			createClient: options => new FakeClient(options, clients),
			timers,
		})
		timers.pending.length = 0
		restarted.start()
		expect(timers.pending).toHaveLength(1)
		restarted.shutdown()
		fleet = new Fleet({ home, revision: {}, config: {}, logger: quiet, timers })
	})

	it('pairs without history when asked, and keeps that for the triage', async () => {
		const session = fleet.session('12')
		const code = session.pair('5520900000001', 'code', { history: false })
		await tick()
		latest().emit('pairing-code', 'ABCD2345')
		await code
		latest().emit('paired', { platform: 'smbi', biz: {} })

		expect(session.record.history).toBe(false)
		expect(session.triage()).toMatchObject({ state: 'pending', history: false })
	})

	it('opens the triage at pairing, and captures inside the receive hook', async () => {
		const session = await paired()
		expect(session.triage().state).toBe('pending')

		const { onMessage } = latest().options.hooks
		onMessage(
			{ id: 'S1', scope: 'chat', chat: '5520900000002@s.whatsapp.net', fromMe: false, peer: false, offline: false, timestamp: 1_799_999_000 },
			{ conversation: 'oi' },
			'text',
		)

		expect(session.outbox(0, 10).map(r => r.text)).toEqual(['oi'])
		expect(session.describe().counts.messages).toEqual({ 'chat:text:outbox': 1 })
	})

	it('reconciles every hour: a 1:1 message that got no state is the alarm', async () => {
		const session = await paired()
		const { onReceived, onMessage, onFailure } = latest().options.hooks
		const node = (id, extra = {}) => ({ tag: 'message', attrs: { id, from: '5520900000002@s.whatsapp.net', ...extra } })
		const envelope = id => ({ id, scope: 'chat', author: '5520900000002@s.whatsapp.net', chat: '5520900000002@s.whatsapp.net', fromMe: false, peer: false, offline: false, timestamp: 1_799_999_000 })

		onReceived(node('A'))
		onMessage(envelope('A'), { conversation: 'oi' }, 'text')
		onReceived(node('B'))
		onFailure(envelope('B'), 'bad_mac')
		// Redelivered after the failure: the same pair, counted once.
		onReceived(node('B'))
		onMessage(envelope('B'), { conversation: 'de novo' }, 'text')
		// Peer traffic is not a chat message, and is not reconciled.
		onReceived(node('P', { category: 'peer' }))
		// This one left the pipeline with no state at all.
		onReceived(node('C'))

		session.reconcile()

		const events = fleet.registry.events('7').filter(e => e.type === 'hourly' || e.type === 'reconciliation_mismatch')
		expect(events.map(e => e.type)).toEqual(['hourly', 'reconciliation_mismatch'])
		expect(events[0].data).toMatchObject({ raw: 3, handled: 2, missing: 1 })

		// The next hour starts empty and is quiet.
		session.reconcile()
		expect(fleet.registry.events('7').filter(e => e.type === 'reconciliation_mismatch')).toHaveLength(1)
	})

	it('keeps the hour running across the reconnects WhatsApp asks for', async () => {
		const session = await paired()
		const HOUR = 60 * 60_000
		const hourTimers = () => timers.pending.filter(t => t.ms === HOUR)
		const [hour] = hourTimers()
		expect(hour).toBeDefined()

		// What production does to a healthy socket every ~50 minutes: a 500, a
		// reconnect a few seconds later. Each one used to restart the hour.
		for (let i = 0; i < 3; i++) {
			latest().end(R.badSession)
			expect(session.status).toBe('reconnecting')
			const reconnect = timers.pending.find(t => t.ms !== HOUR)
			timers.pending.splice(timers.pending.indexOf(reconnect), 1)
			await reconnect.fn()
			latest().emit('open')
			expect(hourTimers()).toEqual([hour])
		}

		await hour.fn()
		expect(fleet.registry.events('7').filter(e => e.type === 'hourly')).toHaveLength(1)
	})

	it('ends the hour with a close that ends the session', async () => {
		const session = await paired()
		latest().end(R.connectionReplaced)
		expect(session.status).toBe('degraded')
		expect(timers.pending.filter(t => t.ms === 60 * 60_000)).toEqual([])
	})

	it('stops on its own when 1:1 messages stop decrypting, and only a person resumes it', async () => {
		const session = await paired()
		const before = clients.length
		const { onFailure } = latest().options.hooks
		for (const n of [1, 2, 3, 4, 5]) {
			const author = `552090000000${n}@s.whatsapp.net`
			onFailure({ id: `F${n}`, scope: 'chat', author, chat: author, fromMe: false, peer: false, offline: false, timestamp: 1_799_999_000 }, 'bad_mac')
		}
		await timers.run()

		expect(session.record).toMatchObject({ status: 'degraded', reason: 'decrypt_failures_10min' })
		expect(fleet.registry.events('7').map(e => e.type)).toContain('breaker_open')
		expect(timers.pending).toHaveLength(0)
		expect(clients).toHaveLength(before)

		session.resume()
		expect(session.status).toBe('reconnecting')
	})

	it('stays connected when one contact sends unreadable messages, and stops asking for them again', async () => {
		const session = await paired()
		const { onFailure } = latest().options.hooks
		const author = '5520900000002@s.whatsapp.net'
		const asked = []
		for (let i = 0; i < 20; i++) {
			asked.push(onFailure({ id: `F${i}`, scope: 'chat', author, chat: author, fromMe: false, peer: false, offline: false, timestamp: 1_799_999_000 }, 'bad_mac'))
		}
		for (const timer of timers.pending.filter(t => t.ms === 0)) await timer.fn()

		expect(session.status).toBe('connected')
		expect(asked.filter(Boolean)).toHaveLength(5)
		expect(asked.at(-1)).toBe(false)
	})

	it('still stops when it is the seller’s own phone it cannot read', async () => {
		const session = await paired()
		const { onFailure } = latest().options.hooks
		const author = '5520900000001@s.whatsapp.net'
		for (let i = 0; i < 5; i++) {
			onFailure({ id: `F${i}`, scope: 'chat', author, chat: '5520900000002@s.whatsapp.net', fromMe: true, peer: false, offline: false, timestamp: 1_799_999_000 }, 'bad_mac')
		}
		await timers.run()
		expect(session.status).toBe('degraded')
	})

	it('holds a history only the seller’s own phone sent', async () => {
		const session = await paired()
		const { onMessage } = latest().options.hooks
		const history = encode(HistorySync, {
			syncType: 3,
			conversations: [{
				id: '5520900000003@s.whatsapp.net',
				messages: [{ message: { key: { id: 'H1', fromMe: true }, message: { conversation: 'fecho por R$ 10' }, messageTimestamp: Math.floor(Date.now() / 1000) - 60 } }],
			}],
		})
		const message = Message.decode(encode(Message, { protocolMessage: { type: 5, historySyncNotification: { initialHistBootstrapInlinePayload: deflateSync(history) } } }))
		const from = jid => parseEnvelope({ tag: 'message', attrs: { id: 'N1', from: jid, t: '1799999000' } }, { id: '5520900000001:7@s.whatsapp.net', lid: '111222333444555:7@lid' })

		onMessage(from('5520900000002@s.whatsapp.net'), message, 'history_sync')
		await tick()
		await tick()
		expect(session.triage().chats).toEqual([])

		// The phone, under its number or its LID.
		for (const own of ['5520900000001@s.whatsapp.net', '111222333444555@lid']) {
			onMessage(from(own), message, 'history_sync')
			await tick()
			await tick()
		}
		expect(session.triage().chats).toMatchObject([{ number: '5520900000003', count: 2 }])
		expect(fleet.registry.events('7').filter(e => e.type === 'history_held')).toHaveLength(2)
	})

	it('does not count group failures', async () => {
		const session = await paired()
		const { onFailure } = latest().options.hooks
		for (const id of ['G1', 'G2', 'G3', 'G4', 'G5', 'G6']) {
			onFailure({ id, scope: 'group', chat: '120363000000000000@g.us', fromMe: false, peer: false, offline: false, timestamp: 1_799_999_000 }, 'no_session')
		}
		await timers.run()
		expect(session.status).toBe('connected')
	})

	it('describes itself without the number it was paired with', async () => {
		await paired()
		expect(JSON.stringify(fleet.describe())).not.toContain('5520900000001')
	})
})

// --- The control port ----------------------------------------------------------------

describe('the control port', () => {
	const key = 'k'.repeat(48)
	let server
	let port

	beforeEach(async () => {
		server = new ControlServer({ fleet, key, logger: quiet })
		await server.listen(0)
		port = server.server.address().port
	})

	afterEach(() => server.close())

	function call(method, path, body = '', { timestamp = Math.floor(Date.now() / 1000), nonce = `n${Math.random().toString(36).slice(2)}xxxxxxxxxxxxxxxx`, signature } = {}) {
		const sig = signature ?? sign(key, requestString({ timestamp, nonce, method, path, body }))
		return new Promise((resolve, reject) => {
			const req = request(
				{ host: '127.0.0.1', port, method, path, headers: { 'x-akop-timestamp': timestamp, 'x-akop-nonce': nonce, 'x-akop-signature': sig } },
				res => {
					let text = ''
					res.on('data', c => (text += c))
					res.on('end', () => resolve({ status: res.statusCode, body: JSON.parse(text), signature: res.headers['x-akop-signature'], nonce, text }))
				},
			)
			req.on('error', reject)
			req.end(body)
		})
	}

	it('answers a signed request, and signs its answer', async () => {
		const res = await call('GET', '/fleet')
		expect(res.status).toBe(200)
		expect(res.signature).toBe(sign(key, responseString({ nonce: res.nonce, status: 200, body: res.text })))
	})

	it('refuses a bad signature, an old timestamp and a replayed nonce', async () => {
		expect((await call('GET', '/fleet', '', { signature: 'f'.repeat(64) })).body.error).toBe('signature')
		expect((await call('GET', '/fleet', '', { timestamp: Math.floor(Date.now() / 1000) - 120 })).body.error).toBe('stale')

		const nonce = 'replayed-nonce-0001'
		expect((await call('GET', '/fleet', '', { nonce })).status).toBe(200)
		expect((await call('GET', '/fleet', '', { nonce })).body.error).toBe('replay')
	})

	it('refuses a signature made over a different body', async () => {
		const timestamp = Math.floor(Date.now() / 1000)
		const nonce = 'body-swap-nonce-0001'
		const signature = sign(key, requestString({ timestamp, nonce, method: 'POST', path: '/fleet/stop', body: '{}' }))
		expect((await call('POST', '/fleet/stop', '{"reason":"x"}', { timestamp, nonce, signature })).body.error).toBe('signature')
		expect(fleet.stopped()).toBe(false)
	})

	it('pairs through the port', async () => {
		const pending = call('POST', '/sessions/12/pair', JSON.stringify({ phone: '5520900000001' }))
		await new Promise(resolve => setTimeout(resolve, 20))
		latest().emit('pairing-code', 'WXYZ6789')
		expect((await pending).body).toEqual({ code: 'WXYZ6789' })
		// A request that says nothing about history keeps it.
		expect(fleet.session('12').record.history).toBe(true)
	})

	it('pairs without history only when the request says false', async () => {
		const pending = call('POST', '/sessions/12/pair', JSON.stringify({ phone: '5520900000001', history: false }))
		await new Promise(resolve => setTimeout(resolve, 20))
		latest().emit('pairing-code', 'WXYZ6789')
		await pending
		expect(fleet.session('12').record.history).toBe(false)
	})

	it('returns the QR promptly, then exposes the code beside it without creating another client', async () => {
		const pending = call('POST', '/sessions/12/pair', JSON.stringify({ phone: '5520900000001', method: 'both' }))
		await new Promise(resolve => setTimeout(resolve, 20))
		expect(latest().options).toMatchObject({ pairWith: '5520900000001', showQr: true })
		latest().emit('qr', 'secret-qr', Date.now() + 60_000)
		expect((await pending).body).toMatchObject({ qr: 'secret-qr', code: null })
		latest().emit('pairing-code', 'WXYZ6789')
		expect((await call('GET', '/sessions/12/pair')).body).toMatchObject({ qr: 'secret-qr', code: 'WXYZ6789' })
		expect(clients).toHaveLength(1)
		for (const path of ['/fleet', '/sessions/12', '/sessions/12/events']) {
			const response = await call('GET', path)
			expect(response.text).not.toContain('WXYZ6789')
			expect(response.text).not.toContain('secret-qr')
		}
		latest().emit('paired', { platform: 'iphone', biz: null })
		latest().emit('pairing-code', 'STALE123')
		expect((await call('GET', '/sessions/12/pair')).body).toEqual({ qr: null, expiresAt: null, code: null, codeExpiresAt: null })
	})

	it('serves rotating QR refs only on the dedicated signed endpoint, then clears them', async () => {
		const pending = call('POST', '/sessions/12/pair', JSON.stringify({ phone: '5520900000001', method: 'qr' }))
		await new Promise(resolve => setTimeout(resolve, 20))
		expect(latest().options.pairWith).toBeNull()
		expect(latest().options.expectedPhone).toBe('5520900000001')
		const expiresAt = Date.now() + 60_000
		latest().emit('qr', 'secret-first-qr', expiresAt)
		const response = await pending
		expect(response.body).toEqual({ qr: 'secret-first-qr', expiresAt })
		expect(response.signature).toBe(sign(key, responseString({ nonce: response.nonce, status: 200, body: response.text })))
		latest().emit('qr', 'secret-next-qr', expiresAt)
		expect((await call('GET', '/sessions/12/pair')).body.qr).toBe('secret-next-qr')
		expect((await call('GET', '/sessions/12/pair', '', { signature: 'f'.repeat(64) })).status).toBe(401)
		for (const path of ['/fleet', '/sessions/12', '/sessions/12/events']) {
			expect((await call('GET', path)).text).not.toContain('secret-')
		}
		expect(JSON.stringify(fleet.registry.devices())).not.toContain('secret-')
		latest().emit('qr', 'expired-qr', Date.now() - 1)
		expect((await call('GET', '/sessions/12/pair')).body.qr).toBeNull()
		latest().emit('qr', 'secret-final-qr', expiresAt)
		latest().emit('paired', { platform: 'iphone', biz: null })
		expect((await call('GET', '/sessions/12/pair')).body.qr).toBeNull()
	})

	it.each(['timeout', 'cancel', 'refusal', 'fleet stop'])('removes the QR on %s', async action => {
		const session = fleet.session('12')
		const pending = session.pair('5520900000001', 'qr')
		await tick()
		latest().emit('qr', 'secret-qr', Date.now() + 60_000)
		await pending
		if (action === 'timeout') await timers.run()
		if (action === 'cancel') await session.unlink()
		if (action === 'refusal') latest().emit('pairing-refused', { reason: 'phone_mismatch' })
		if (action === 'fleet stop') fleet.stopAll('by_staff')
		expect(session.status).toBe('ended')
		expect(session.pairingQr().qr).toBeNull()
		expect(existsSync(session.dir)).toBe(false)
	})

	it('serves the outbox and takes Laravel’s answers', async () => {
		const pending = call('POST', '/sessions/12/pair', JSON.stringify({ phone: '5520900000001' }))
		await new Promise(resolve => setTimeout(resolve, 20))
		latest().emit('pairing-code', 'WXYZ6789')
		await pending
		latest().emit('paired', { platform: 'iphone', biz: null })
		latest().options.hooks.onMessage(
			{ id: 'S1', scope: 'chat', chat: '5520900000002@s.whatsapp.net', fromMe: false, peer: false, offline: false, timestamp: 1_799_999_000 },
			{ conversation: 'oi' },
			'text',
		)

		const { body } = await call('GET', '/sessions/12/outbox?after=0')
		expect(body.rows.map(r => r.text)).toEqual(['oi'])

		await call('POST', '/sessions/12/outbox/ack', JSON.stringify({ results: [{ seq: body.rows[0].seq, state: 'created' }] }))
		expect((await call('GET', '/sessions/12/outbox?after=0')).body.rows).toEqual([])
		expect((await call('GET', '/sessions/12/triage')).body.state).toBe('pending')
	})

	it('serves a written row’s file, decrypted, and forgets its keys when asked', async () => {
		const asked = []
		fleet.download = async (keys, type) => {
			asked.push([keys.directPath, type])
			return Buffer.from('%PDF-1.7 proposta')
		}
		const pending = call('POST', '/sessions/12/pair', JSON.stringify({ phone: '5520900000001' }))
		await new Promise(resolve => setTimeout(resolve, 20))
		latest().emit('pairing-code', 'WXYZ6789')
		await pending
		latest().emit('paired', { platform: 'iphone', biz: null })
		latest().options.hooks.onMessage(
			{ id: 'S2', scope: 'chat', chat: '5520900000002@s.whatsapp.net', fromMe: false, peer: false, offline: false, timestamp: 1_799_999_000 },
			{ documentMessage: { mimetype: 'application/pdf', fileName: 'proposta.pdf', mediaKey: Buffer.alloc(32, 3), directPath: '/v/doc' } },
			'document',
		)
		const [row] = (await call('GET', '/sessions/12/outbox?after=0')).body.rows
		expect(row.media).toMatchObject({ mime: 'application/pdf', fileName: 'proposta.pdf' })
		await call('POST', '/sessions/12/outbox/ack', JSON.stringify({ results: [{ seq: row.seq, state: 'created', media: true }] }))

		const file = await call('GET', `/sessions/12/media/${row.seq}`)
		expect(file.status).toBe(200)
		expect(file.body.mime).toBe('application/pdf')
		expect(Buffer.from(file.body.data, 'base64').toString()).toBe('%PDF-1.7 proposta')
		expect(asked).toEqual([['/v/doc', 'document']])

		expect((await call('POST', `/sessions/12/media/${row.seq}/forget`)).status).toBe(200)
		expect((await call('GET', `/sessions/12/media/${row.seq}`)).status).toBe(404)
	})

	it('answers 410 for a file the host no longer has, and drops its keys', async () => {
		fleet.download = async () => {
			throw new MediaDownloadError(404)
		}
		const pending = call('POST', '/sessions/12/pair', JSON.stringify({ phone: '5520900000001' }))
		await new Promise(resolve => setTimeout(resolve, 20))
		latest().emit('pairing-code', 'WXYZ6789')
		await pending
		latest().emit('paired', { platform: 'iphone', biz: null })
		latest().options.hooks.onMessage(
			{ id: 'S3', scope: 'chat', chat: '5520900000002@s.whatsapp.net', fromMe: false, peer: false, offline: false, timestamp: 1_799_999_000 },
			{ imageMessage: { mimetype: 'image/jpeg', mediaKey: Buffer.alloc(32, 3), directPath: '/v/img' } },
			'image',
		)
		const [row] = (await call('GET', '/sessions/12/outbox?after=0')).body.rows
		await call('POST', '/sessions/12/outbox/ack', JSON.stringify({ results: [{ seq: row.seq, state: 'created', media: true }] }))

		expect((await call('GET', `/sessions/12/media/${row.seq}`)).status).toBe(410)
		expect((await call('GET', `/sessions/12/media/${row.seq}`)).status).toBe(404)
		expect(fleet.registry.events('12').map(e => e.type)).toContain('media_unavailable')
	})

	it('refuses an id that is not a number, and a phone that is not digits', async () => {
		expect((await call('GET', '/sessions/abc')).status).toBe(404)
		expect((await call('GET', '/sessions/1;rm')).status).toBe(404)
		expect((await call('POST', '/sessions/12/pair', JSON.stringify({ phone: '+55 11' }))).status).toBe(422)
		expect((await call('POST', '/sessions/12/pair', JSON.stringify({ phone: '5520900000001', method: 'invalid' }))).status).toBe(422)
		expect(clients).toHaveLength(0)
	})
})
