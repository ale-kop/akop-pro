// One seller's linked device inside the service: its store, its connection,
// and what happens when the connection closes (lifecycle.js decides; this
// carries it out).
//
// A session owns one socket at a time. A close is answered once, by the
// client that closed — a stale client's close after a new one exists is
// ignored, which is how "one socket per session" holds across reconnects.
//
// What is received goes through capture.js inside the receive commit: to the
// outbox Laravel drains, to the pairing triage's hold, or nowhere.

import { EventEmitter } from 'node:events'
import { mkdirSync, rmSync } from 'node:fs'
import { join } from 'node:path'
import { DisconnectReason as R, LinkedDeviceClient } from '../client.js'
import { Keys } from '../signal/keys.js'
import { Store, loadKey } from '../store.js'
import { freshCreds } from '../pairing.js'
import { afterClose } from './lifecycle.js'
import { Capture, MEDIA_MAX_BYTES } from './capture.js'
import { Breaker } from './breaker.js'
import { downloadMedia } from '../media.js'
import { HistorySync, decode } from '../proto.js'
import { historyNotificationOf, inflateHistory } from '../receive.js'
import { bareJid } from '../binary/jid.js'

const PAIRING_TIMEOUT_MS = 3 * 60_000
const RECONCILE_EVERY_MS = 60 * 60_000
const OPEN_TIMEOUT_MS = 30_000
const HOUR_MS = 60 * 60_000

/** What the control port reports: ids, states and counts; never a number or a name. */
export function describe(record, counts = null) {
	const { id, status, platform, business, pairedAt, lastConnectedAt, lastDisconnectCode, endedBy, reason, unlinkOutcome } = record
	return { id, status, platform, business, pairedAt, lastConnectedAt, lastDisconnectCode, endedBy, reason, unlinkOutcome, counts }
}

/** Who a failure counts against in the breaker; null for the seller's own devices. */
const senderOf = envelope => (envelope.fromMe ? null : bareJid(envelope.author))

/** Statuses a session reconnects from when the service starts. */
export const LIVE = new Set(['connected', 'reconnecting'])

export class Session extends EventEmitter {
	/**
	 * @param registry the fleet's record of every session (see fleet.js)
	 * @param fleet { stopped(): boolean, stopAll(reason) }
	 * @param createClient (options) => client — the real LinkedDeviceClient unless a test says otherwise
	 * @param download (descriptor, type, options) => bytes — media.js's unless a test says otherwise
	 */
	constructor({ id, home, registry, fleet, revision, config, logger, createClient, download = downloadMedia, timers = globalThis }) {
		super()
		this.id = String(id)
		this.dir = join(home, 'sessions', this.id)
		this.registry = registry
		this.fleet = fleet
		this.revision = revision
		this.config = config
		this.logger = logger
		this.createClient = createClient ?? (options => new LinkedDeviceClient(options))
		this.download = download
		this.timers = timers
		this.client = null
		this.stopping = false
		this.reconnects = []
		this.streak = { badSessionsInARow: 0, unknownInARow: 0, outdatedInARow: 0 }
		this.counts = { messages: {}, failures: {}, nacks: {}, refused: 0 }
		this.breaker = new Breaker()
		this.resetReconciliation()
	}

	// --- The hourly reconciliation -----------------------------------------------
	//
	// Every 1:1 `message` node is counted where it comes off the socket, before
	// any routing (`onReceived`), and every one the handlers gave a state to is
	// counted where they gave it (`onMessage`, `onFailure`). Both are keyed by
	// (sender, id), because a redelivery or a retry carries the same pair. A
	// node with no state at the end of the hour left the pipeline without one:
	// that is the alarm (README.md, "Traceability"). The handlers run synchronously
	// from the frame's dispatch, so nothing is in flight at the boundary.

	resetReconciliation() {
		this.reconciliation = { raw: new Set(), handled: new Set(), since: Date.now() }
	}

	countRaw(node) {
		if (node.tag !== 'message' || node.attrs.category === 'peer') return
		const from = node.attrs.from ?? ''
		if (!from.endsWith('@s.whatsapp.net') && !from.endsWith('@lid')) return
		this.reconciliation.raw.add(`${from}|${node.attrs.id}`)
	}

	countHandled(envelope) {
		if (envelope.scope === 'chat' && !envelope.peer) this.reconciliation.handled.add(`${envelope.author}|${envelope.id}`)
	}

	reconcile() {
		const { raw, handled, since } = this.reconciliation
		const missing = [...raw].filter(key => !handled.has(key)).length
		this.registry.event(this.id, 'hourly', { raw: raw.size, handled: handled.size, missing, since, counts: this.counts })
		if (missing > 0) {
			this.logger.error('reconciliation mismatch', { linked_device_id: this.id, count: missing })
			this.registry.event(this.id, 'reconciliation_mismatch', { missing })
		}
		this.resetReconciliation()
		this.armReconciliation()
	}

	armReconciliation() {
		this.timers.clearTimeout(this.reconcileTimer)
		this.reconcileTimer = this.timers.setTimeout(() => this.reconcile(), RECONCILE_EVERY_MS)
	}

	stopReconciliation() {
		this.timers.clearTimeout(this.reconcileTimer)
		this.reconcileTimer = null
	}

	get record() {
		return this.registry.device(this.id) ?? { id: this.id, status: 'new' }
	}

	get status() {
		return this.record.status
	}

	update(fields, event) {
		this.registry.saveDevice(this.id, { ...this.record, ...fields })
		if (event) this.registry.event(this.id, event.type, event.data)
		this.emit('status', this.record)
	}

	open() {
		if (this.store) return
		mkdirSync(this.dir, { recursive: true, mode: 0o700 })
		this.store = new Store(join(this.dir, 'store'), loadKey(join(this.dir, 'store.key'), { create: true }))
		this.keys = new Keys(this.store)
		if (!this.keys.creds()) this.keys.saveCreds(freshCreds())
		this.capture = new Capture({
			store: this.store,
			keys: this.keys,
			// Stamped from the socket's own creds at receive time, so Laravel can
			// check a row against the device it claims to come from.
			receivedBy: () => String(this.keys.creds()?.me?.id ?? '').split('@')[0].split(':')[0],
		})
		this.capture.expireIfDue()
	}

	wipe() {
		this.store?.close()
		this.store = null
		this.keys = null
		this.capture = null
		rmSync(this.dir, { recursive: true, force: true })
	}

	// --- Pairing --------------------------------------------------------------

	/**
	 * Resolves with a code or the first QR; later QR refs stay in memory only.
	 * `history: false` is the organization's "não importar", fixed here, at
	 * pairing, so nothing later can turn it on: the triage still lists the
	 * chats, and only what arrives live is written.
	 */
	pair(phone, method = 'code', { history = true } = {}) {
		if (!['code', 'qr', 'both'].includes(method)) return Promise.reject(new Error('pairing_method'))
		if (this.status !== 'new') return Promise.reject(new Error(`cannot pair a session that is ${this.status}`))
		if (this.fleet.stopped()) return Promise.reject(new Error('fleet stopped'))

		this.open()
		this.update({ status: 'pairing', phone, pairingMethod: method, history: history !== false, createdAt: Date.now() }, { type: 'pairing' })

		return new Promise((resolve, reject) => {
			const event = method === 'code' ? 'pairing-code' : 'qr'
			const ready = value => { this.off('pairing-failed', failed); resolve(value) }
			const failed = error => { this.off(event, ready); reject(error) }
			this.once(event, ready)
			this.once('pairing-failed', failed)
			this.pairingTimer = this.timers.setTimeout(() => this.failPairing('pairing_timed_out'), PAIRING_TIMEOUT_MS)
			this.connect({ pairWith: method === 'qr' ? null : phone }).catch(() => this.failPairing('pairing_failed'))
		})
	}

	/** Dedicated signed endpoint only: never include credentials in fleet/status/events. */
	pairingQr() {
		const qr = this.status === 'pairing' && this.qr?.expiresAt > Date.now() ? this.qr : { qr: null, expiresAt: null }
		if (this.record.pairingMethod !== 'both') return qr
		const codeExpiresAt = this.record.createdAt + PAIRING_TIMEOUT_MS
		const code = this.status === 'pairing' && codeExpiresAt > Date.now() ? this.code ?? null : null
		return { ...qr, code, codeExpiresAt: code ? codeExpiresAt : null }
	}

	failPairing(reason) {
		if (this.status === 'ended') return
		this.qr = null
		this.code = null
		this.timers.clearTimeout(this.pairingTimer)
		this.stopping = true
		this.client?.end(R.connectionClosed, reason)
		this.wipe()
		this.update({ status: 'ended', endedBy: 'system', reason, endedAt: Date.now() }, { type: 'pair_refused', data: { reason } })
		this.emit('pairing-failed', new Error(reason))
	}

	// --- The connection -------------------------------------------------------

	async connect({ pairWith = null } = {}) {
		if (this.fleet.stopped()) return
		this.open()
		this.stopping = false

		const version = await this.revision.current({ force: this.refreshVersion })
		if (this.stopping || this.fleet.stopped()) return
		this.refreshVersion = false

		const client = this.createClient({
			keys: this.keys,
			store: this.store,
			logger: this.logger,
			config: { browser: this.config.browser, version, fullHistory: false, proxy: this.config.proxy },
			pairWith,
			showQr: this.record.pairingMethod !== 'code',
			expectedPhone: this.record.phone,
			hooks: {
				// Inside the receive commit: nothing here may await.
				onReceived: node => this.countRaw(node),
				onMessage: (envelope, message, kind) => {
					this.countHandled(envelope)
					if (envelope.scope === 'chat' && !envelope.peer) this.breaker.decrypted(envelope.id, senderOf(envelope))
					const went = this.capture.accept(envelope, message, kind)
					this.bump('messages', `${envelope.scope}:${kind}:${went}`)
					const notification = historyNotificationOf(envelope, message)
					if (notification && this.capture.triageState().state === 'pending') {
						setImmediate(() => this.holdHistory(notification))
					}
				},
				onFailure: (envelope, code) => {
					this.countHandled(envelope)
					this.bump('failures', code)
					this.capture.failed(envelope)
					if (envelope.scope !== 'chat' || envelope.peer) return
					const sender = senderOf(envelope)
					this.breaker.failed(envelope.id, sender)
					const reason = this.breaker.check()
					// Outside the receive path: stopping closes the socket it runs on.
					if (reason) this.timers.setTimeout(() => this.trip(reason), 0)
					return !this.breaker.quiet(sender)
				},
				onNack: code => this.bump('nacks', code),
				onRefused: () => {
					this.counts.refused++
					this.registry.event(this.id, 'guard_refused')
				},
			},
		})
		this.client = client

		client.on('pairing-code', code => {
			if (client !== this.client || this.status !== 'pairing' || this.record.pairedAt) return
			this.code = code
			this.emit('pairing-code', code)
		})
		client.on('qr', (qr, expiresAt) => {
			if (client !== this.client || this.status !== 'pairing' || this.record.pairedAt || this.record.pairingMethod === 'code') return
			this.qr = qr ? { qr, expiresAt: Math.min(expiresAt, this.record.createdAt + PAIRING_TIMEOUT_MS) } : null
			this.emit('qr', qr)
		})
		client.on('pairing-refused', ({ reason }) => this.failPairing(`pairing_refused:${reason}`))
		client.on('paired', observed => {
			this.qr = null
			this.code = null
			this.timers.clearTimeout(this.pairingTimer)
			// The history arrives right after the restart; it waits for the triage.
			this.capture.startTriage({ history: this.record.history !== false })
			this.update(
				{ platform: observed.platform, business: observed.biz !== null, pairedAt: Date.now() },
				{ type: 'paired', data: { platform: observed.platform, business: observed.biz !== null } },
			)
		})
		client.on('open', () => {
			this.streak = { badSessionsInARow: 0, unknownInARow: 0, outdatedInARow: 0 }
			this.update({ status: 'connected', lastConnectedAt: Date.now() }, { type: 'connected' })
			if (!this.reconcileTimer) this.armReconciliation()
			this.emit('open')
		})
		client.on('caught-up', ({ count }) => this.registry.event(this.id, 'caught_up', { count }))
		client.on('close', close => this.onClose(client, close))

		try {
			await client.connect()
		} catch (error) {
			this.logger.warn('connect failed', { linked_device_id: this.id, err: error })
			client.end(R.connectionClosed, 'connect failed')
		}
	}

	onClose(client, { code, reason }) {
		if (client !== this.client) return
		this.client = null
		if (this.stopping) return this.stopReconciliation()

		const now = Date.now()
		this.reconnects = this.reconnects.filter(at => now - at < HOUR_MS)
		const decision = afterClose(
			{ code, reason, handshaken: client.handshaken, answered: client.answered },
			{ reconnectsLastHour: this.reconnects.length, ...this.streak, unlinking: this.unlinking },
		)

		this.streak.badSessionsInARow = code === R.badSession ? this.streak.badSessionsInARow + 1 : 0
		this.streak.outdatedInARow = code === R.outdated ? this.streak.outdatedInARow + 1 : 0
		this.streak.unknownInARow = decision.action === 'reconnect' && !Object.values(R).includes(code) ? this.streak.unknownInARow + 1 : 0
		this.registry.event(this.id, 'disconnected', { code })
		this.logger.info('session closed', { linked_device_id: this.id, code, reason, state: decision.status })

		// A close while pairing, other than the restart that follows success,
		// is a pairing that did not happen: start over rather than reconnect a
		// half-registered device.
		if (this.status === 'pairing' && code !== R.restartRequired) return this.failPairing(`pairing_closed:${code}`)

		if (decision.fleetStop) this.fleet.stopAll('forbidden')
		if (decision.wipe) this.wipe()

		this.update(
			{
				status: decision.status,
				lastDisconnectedAt: now,
				lastDisconnectCode: code,
				...(decision.reason ? { reason: decision.reason } : {}),
				...(decision.status === 'ended' ? { endedAt: now, endedBy: decision.endedBy } : {}),
			},
			decision.status === 'ended' ? { type: 'ended', data: { by: decision.endedBy, code } } : undefined,
		)

		// The hour belongs to the session, not to one connection: WhatsApp closes
		// a healthy socket every ~50 minutes, so a clock restarted on each `open`
		// never reached the hour and the reconciliation went silent for days.
		// Only a close that ends the session ends its hour.
		if (decision.action !== 'reconnect' || this.fleet.stopped()) this.stopReconciliation()

		if (decision.action === 'reconnect' && !this.fleet.stopped()) {
			if (decision.refreshVersion) this.refreshVersion = true
			if (decision.delayMs > 0) this.reconnects.push(now)
			this.reconnectTimer = this.timers.setTimeout(() => this.connect(), decision.delayMs)
		}
	}

	/** After the receive commit: fetch a history chunk and hold it for the triage. */
	async holdHistory(notification) {
		try {
			const compressed = notification.initialHistBootstrapInlinePayload?.length
				? Buffer.from(notification.initialHistBootstrapInlinePayload)
				: await this.download(notification, 'history', { proxy: this.config.proxy })
			const history = decode(HistorySync, inflateHistory(compressed))
			const count = this.capture?.holdHistory(history) ?? 0
			this.registry.event(this.id, 'history_held', { syncType: history.syncType, count })
		} catch (error) {
			this.logger.warn('history not held', { linked_device_id: this.id, err: error })
			this.registry.event(this.id, 'history_failed')
		}
	}

	// --- What Laravel reads and answers ------------------------------------------------

	withCapture(fn, fallback) {
		if (this.status === 'ended' || this.status === 'new') return fallback
		this.open()
		return fn(this.capture)
	}

	outbox(after, limit) {
		return this.withCapture(capture => capture.outbox(after, limit), [])
	}

	ack(results) {
		return this.withCapture(capture => capture.ack(results), undefined)
	}

	triage() {
		return this.withCapture(capture => capture.triage(), { state: 'none', chats: [] })
	}

	submitTriage(excluded) {
		const result = this.withCapture(capture => capture.submitTriage(excluded), { kept: 0, excluded: 0 })
		this.registry.event(this.id, 'triage_submitted', result)
		return result
	}

	exclude(number) {
		this.withCapture(capture => capture.exclude(number), undefined)
		this.registry.event(this.id, 'excluded')
	}

	/**
	 * The file a written row carried, downloaded and decrypted now, for the
	 * job that asked. `null` when there are no keys for it (never fetched, a
	 * forgotten ref, expired); a file the host no longer has throws with
	 * `gone`, and its keys are dropped, since asking again cannot help.
	 */
	async media(ref) {
		const keys = this.withCapture(capture => capture.mediaKeys(ref), null)
		if (!keys) return null

		try {
			// The padding and the mac add a few bytes over the plain file.
			const bytes = await this.download(keys, keys.kind, { proxy: this.config.proxy, maxBytes: MEDIA_MAX_BYTES + 64 * 1024 })
			return { mime: keys.mime, bytes }
		} catch (error) {
			if (error.gone) {
				this.capture.forgetMedia(ref)
				this.registry.event(this.id, 'media_unavailable', { status: error.status })
			}
			throw error
		}
	}

	forgetMedia(ref) {
		this.withCapture(capture => capture.forgetMedia(ref), undefined)
	}

	bump(bucket, key) {
		this.counts[bucket][key] = (this.counts[bucket][key] ?? 0) + 1
	}

	// --- Ending, pausing --------------------------------------------------------

	/**
	 * Removes the device from the seller's phone and forgets everything.
	 * Returns what confirmed it: 'result', 'stream_401', 'unconfirmed', or
	 * 'not_attempted' when reconnecting to ask would be the traffic a brake
	 * stopped (a degraded session, a fleet stop) — the seller is then told to
	 * remove it on the phone.
	 */
	async unlink() {
		if (this.status === 'ended') return 'already_ended'
		this.qr = null
		this.code = null
		this.timers.clearTimeout(this.pairingTimer)

		let outcome = 'not_attempted'
		const reachable = this.status === 'connected' || ((this.status === 'paused' || this.status === 'reconnecting') && !this.fleet.stopped())
		if (reachable) {
			this.unlinking = true
			if (!this.client || this.status !== 'connected') await this.connectAndWaitForOpen()
			if (this.client) {
				// From here the close is ours to answer, not the lifecycle's: the
				// 401 that follows an unlink confirms it, it does not end a session
				// the phone removed.
				this.stopping = true
				outcome = (await this.client.unlink()) ?? 'unconfirmed'
			}
		}

		this.stopping = true
		this.timers.clearTimeout(this.reconnectTimer)
		this.client?.end(R.connectionClosed, 'unlinked')
		this.wipe()
		this.update({ status: 'ended', endedBy: 'us', endedAt: Date.now(), unlinkOutcome: outcome }, { type: 'unlink', data: { outcome } })
		this.emit('pairing-failed', new Error('unlinked'))
		return outcome
	}

	connectAndWaitForOpen() {
		return new Promise(resolve => {
			const timer = this.timers.setTimeout(resolve, OPEN_TIMEOUT_MS)
			this.once('open', () => {
				this.timers.clearTimeout(timer)
				resolve()
			})
			this.connect()
		})
	}

	/** Stops the socket and keeps the creds: resuming needs no pairing. */
	pause(reason = 'paused') {
		if (this.status === 'ended') return
		if (this.status === 'pairing') return this.failPairing(reason)
		this.stopping = true
		this.stopReconciliation()
		this.timers.clearTimeout(this.reconnectTimer)
		this.client?.end(R.connectionClosed, reason)
		this.update({ status: reason === 'fleet_stop' ? 'degraded' : 'paused', reason }, { type: 'paused', data: { reason } })
	}

	/**
	 * The breaker opened: the socket ends — never an unlink — and the session
	 * stays `degraded` until a person resumes it. It does not reconnect on its
	 * own: a session failing in a loop is the traffic we promised not to make.
	 */
	trip(reason) {
		if (this.status !== 'connected' && this.status !== 'reconnecting') return
		this.stopping = true
		this.stopReconciliation()
		this.timers.clearTimeout(this.reconnectTimer)
		this.client?.end(R.connectionClosed, reason)
		this.update({ status: 'degraded', reason }, { type: 'breaker_open', data: { reason, counts: this.counts.failures } })
		this.logger.warn('breaker open', { linked_device_id: this.id, reason })
	}

	resume() {
		if (!['paused', 'degraded'].includes(this.status)) return
		// A person read the trail: the count starts over.
		this.breaker = new Breaker()
		this.update({ status: 'reconnecting' }, { type: 'resumed' })
		this.connect()
	}

	/** Process shutdown: the socket ends, the status stays, and the next start reconnects. */
	shutdown() {
		this.qr = null
		this.code = null
		this.emit('pairing-failed', new Error('shutdown'))
		this.stopping = true
		this.stopReconciliation()
		this.timers.clearTimeout(this.reconnectTimer)
		this.timers.clearTimeout(this.pairingTimer)
		this.client?.end(R.connectionClosed, 'shutdown')
		this.store?.close()
		this.store = null
	}

	describe() {
		const state = this.capture?.triageState()
		return {
			...describe(this.record, this.counts),
			triage: state ? { state: state.state, expiresAt: state.startedAt ? state.startedAt + 24 * 60 * 60_000 : null } : null,
		}
	}
}
