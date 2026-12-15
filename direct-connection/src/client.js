// One seller's linked-device connection: the WebSocket, the Noise handshake,
// the stanzas the server sends and the few the protocol makes us answer.
//
// A client is one socket for its whole life. When it closes it says why
// ('close' with a code from DisconnectReason) and does nothing else: whether
// and when to connect again is the caller's decision, because reconnect loops
// are traffic we promised not to produce (README.md: Session lifecycle).
//
// Read from the reference's Socket/socket.ts (makeSocket: validateConnection,
// the CB: handlers, keep-alive, query) and Socket/messages-recv.ts
// (handleNotification and friends), baileys@7.0.0-rc14.

import { EventEmitter } from 'node:events'
import { randomBytes } from 'node:crypto'
import { Noise } from './noise.js'
import { Transport } from './transport.js'
import { WebSocketConnection } from './net/websocket.js'
import { child, children } from './binary/codec.js'
import { curve } from './crypto.js'
import { loginPayload, registrationPayload } from './payload.js'
import { acceptPairSuccess, companionFinish, companionHello, newPairingCode, qrData } from './pairing.js'
import { matches } from './phone.js'
import { INITIAL_PREKEY_COUNT, MIN_PREKEY_COUNT } from './signal/keys.js'
import { Receiver } from './receive.js'

export const WA_URL = 'wss://web.whatsapp.com/ws/chat'
export const ORIGIN = 'https://web.whatsapp.com'

/** The reference's DisconnectReason, the vocabulary the session lifecycle is written in. */
export const DisconnectReason = {
	connectionClosed: 428,
	connectionLost: 408,
	connectionReplaced: 440,
	timedOut: 408,
	loggedOut: 401,
	badSession: 500,
	restartRequired: 515,
	multideviceMismatch: 411,
	forbidden: 403,
	unavailableService: 503,
	// The reference's answer to an outdated client revision.
	outdated: 405,
	// Ours, not the server's: the server answered the pairing request with an
	// error. Asking again only mints another code for the same refusal.
	pairingRefused: 400,
}

/** A stream error code WhatsApp Web logs out on. */
const STREAM_LOGGED_OUT = 516

const KEEP_ALIVE_MS = 30_000
const QUERY_TIMEOUT_MS = 60_000
const QR_FIRST_MS = 60_000
const QR_NEXT_MS = 20_000
/** The offline backlog, one batch per request (reference Defaults: OFFLINE_BATCH_SIZE, OFFLINE_BATCH_DEBOUNCE_MS). */
const OFFLINE_BATCH_SIZE = 100
const OFFLINE_BATCH_QUIET_MS = 100

export class QueryError extends Error {
	constructor(message, code) {
		super(message)
		this.code = code
	}
}

export class LinkedDeviceClient extends EventEmitter {
	/**
	 * @param keys Keys over this seller's store
	 * @param config { browser, version, fullHistory, proxy }
	 * @param pairWith the seller's number (digits) to pair by code; omitted → QR
	 * @param expectedPhone the verified handset; enforced for both pairing methods
	 * @param hooks { onMessage, onFailure, onSent, onRefused, onNack, onHistory } — see Receiver/Transport
	 */
	constructor({ keys, store, config, logger, pairWith = null, expectedPhone = pairWith, showQr = !pairWith, hooks = {} }) {
		super()
		this.keys = keys
		this.store = store
		this.config = config
		this.logger = logger
		this.pairWith = pairWith
		this.showQr = showQr
		this.expectedPhone = expectedPhone
		this.hooks = hooks
		this.pending = new Map()
		this.tagPrefix = `${randomBytes(2).readUInt16BE()}.${randomBytes(2).readUInt16BE()}-`
		this.epoch = 1
		this.closed = false
		this.lastReceived = Date.now()
	}

	nextId() {
		return `${this.tagPrefix}${this.epoch++}`
	}

	async connect() {
		let creds = this.keys.creds()
		if (!creds) throw new Error('no creds: the store was never initialised')

		const url = creds.routingInfo ? `${WA_URL}?ED=${Buffer.from(creds.routingInfo).toString('base64url')}` : WA_URL
		this.ws = await WebSocketConnection.open(url, { origin: ORIGIN, proxy: this.config.proxy })
		this.noise = new Noise({ ephemeral: curve.generateKeyPair(), routingInfo: creds.routingInfo && Buffer.from(creds.routingInfo) })
		this.transport = new Transport({
			ws: this.ws,
			noise: this.noise,
			onRefused: (reason, tag) => {
				this.logger.error('guard refused a stanza', { reason, tag })
				this.hooks.onRefused?.(reason, tag)
			},
			onSent: node => this.hooks.onSent?.(node),
			onNack: code => this.hooks.onNack?.(code),
		})
		this.receiver = new Receiver({
			keys: this.keys,
			store: this.store,
			logger: this.logger,
			send: node => this.send(node),
			onMessage: (...args) => this.hooks.onMessage?.(...args),
			onFailure: (...args) => this.hooks.onFailure?.(...args),
		})

		this.ws.on('close', ({ code }) => this.end(DisconnectReason.connectionClosed, `websocket ${code}`))

		await this.handshake(creds)
		// The server took our hello: a close from here on is the server's
		// answer, not a line that never came up.
		this.handshaken = true

		this.ws.on('message', data => this.onData(data))
		this.keepAlive = setInterval(() => this.ping(), KEEP_ALIVE_MS)
		this.emit('connecting')
	}

	handshake(creds) {
		return new Promise((resolve, reject) => {
			// A close before the server's hello must fail the handshake now, not
			// 20 s later: a late rejection reaches the caller after the 'close'
			// already did, and a caller that reconnects on both runs two loops.
			const onClose = () => {
				clearTimeout(timer)
				reject(new Error('closed during handshake'))
			}
			const timer = setTimeout(() => {
				this.ws.off('close', onClose)
				reject(new Error('handshake timed out'))
			}, 20_000)
			this.ws.once('close', onClose)
			this.ws.once('message', data => {
				clearTimeout(timer)
				this.ws.off('close', onClose)
				try {
					const [hello] = this.noise.receive(data)
					const payload = creds.me ? loginPayload(creds, this.config) : registrationPayload(creds, this.config)
					this.transport.sendHandshake(this.noise.serverHello(hello, creds.noiseKey, payload))
					this.noise.finish()
					resolve()
				} catch (error) {
					reject(error)
				}
			})
			this.transport.sendHandshake(this.noise.clientHello())
		})
	}

	send(node) {
		if (this.closed) return
		this.transport.send(node)
	}

	/**
	 * Sends an iq and waits for its answer. A timeout or a close rejects; it
	 * never resolves to nothing, because "no answer" and "answered" are
	 * different facts (the unlink's confirmation depends on telling them apart).
	 */
	query(node, timeoutMs = QUERY_TIMEOUT_MS) {
		node.attrs.id ??= this.nextId()
		return new Promise((resolve, reject) => {
			const timer = setTimeout(() => {
				this.pending.delete(node.attrs.id)
				reject(new QueryError('query timed out', 'timeout'))
			}, timeoutMs)
			this.pending.set(node.attrs.id, { resolve, reject, timer })
			try {
				this.send(node)
			} catch (error) {
				clearTimeout(timer)
				this.pending.delete(node.attrs.id)
				reject(error)
			}
		})
	}

	onData(data) {
		let frames
		try {
			frames = this.noise.receive(data)
		} catch (error) {
			this.logger.error('undecodable frame', { err: error })
			return this.end(DisconnectReason.badSession, 'frame')
		}

		this.lastReceived = Date.now()
		// Whether the server ever answered after the handshake: a close
		// without that is a refusal of what we sent, not a dropped line.
		if (frames.length) this.answered = true
		for (const node of frames) {
			this.hooks.onReceived?.(node)
			this.noteOfflineStanza(node)
			const failed = error => this.logger.error('stanza handler failed', { tag: node.tag, err: error })
			try {
				const result = this.dispatch(node)
				if (result instanceof Promise) result.catch(failed)
			} catch (error) {
				failed(error)
			}
		}
	}

	dispatch(node) {
		const answered = this.pending.get(node.attrs.id)
		if (node.tag === 'iq' && answered && (node.attrs.type === 'result' || node.attrs.type === 'error')) {
			this.pending.delete(node.attrs.id)
			clearTimeout(answered.timer)
			if (node.attrs.type === 'error') {
				const error = child(node, 'error')
				return answered.reject(new QueryError(error?.attrs.text ?? 'iq error', Number(error?.attrs.code ?? 0)))
			}
			return answered.resolve(node)
		}

		switch (node.tag) {
			case 'iq':
				return this.onIq(node)
			case 'success':
				return this.onSuccess(node)
			case 'failure':
				return this.end(Number(node.attrs.reason ?? 500), 'failure')
			case 'stream:error':
				return this.onStreamError(node)
			case 'xmlstreamend':
				return this.end(DisconnectReason.connectionClosed, 'stream end')
			case 'message':
				return this.receiver.handle(node)
			case 'status':
				// A contact's status, shaped like a message to status@broadcast. It
				// must be acked: while one is not, the server holds the offline
				// backlog and every live message behind it, then ends the stream
				// with <ack class="status"/> (read in packages/baileys/src/Socket/
				// messages-recv.ts at 5224ba5). The writer drops it as not a chat.
				return this.receiver.handle(node)
			case 'notification':
				return this.onNotification(node)
			case 'receipt':
			case 'call':
				// A call is acknowledged and nothing more: rejecting one is a send.
				return this.receiver.ack(node, this.keys.creds())
			case 'ib':
				return this.onIb(node)
			case 'ack':
				return
			default:
				this.logger.debug('unhandled stanza', { tag: node.tag })
		}
	}

	onIq(node) {
		if (child(node, 'pair-device')) return this.onPairDevice(node)
		if (child(node, 'pair-success')) return this.onPairSuccess(node)
		if (node.attrs.type === 'get' && node.attrs.xmlns === 'urn:xmpp:ping') {
			return this.send({ tag: 'iq', attrs: { to: node.attrs.from, type: 'result', id: node.attrs.id } })
		}
		this.logger.debug('unhandled iq', { type: node.attrs.type })
	}

	// --- Pairing ------------------------------------------------------------

	async onPairDevice(node) {
		this.send({ tag: 'iq', attrs: { to: 's.whatsapp.net', type: 'result', id: node.attrs.id } })
		if (this.keys.creds().me) return
		if (this.showQr && !this.codePairingStarted) this.showPairingQr(node)

		if (this.pairWith) {
			// The server may send pair-device again while a hello is unanswered
			// (seen live: 35 s apart). A code the phone already shows is never
			// replaced; one never answered is, and only the code that is still
			// stored when its answer arrives is shown — so the code on screen is
			// always the one companion_finish will unwrap with.
			if (this.pairingCodeShown) return
			const creds = this.keys.creds()
			const code = newPairingCode()
			creds.pairingCode = code
			creds.pairingJid = `${this.pairWith}@s.whatsapp.net`
			this.keys.saveCreds(creds)
			try {
				await this.query(companionHello(creds, this.pairWith, this.config.browser))
			} catch (error) {
				// Seen live: a browser tuple the server does not accept is a
				// `bad-request` here, and without this the run waits for a code
				// that never comes.
				if (this.closed || this.keys.creds()?.me || error.code === 'closed' || this.keys.creds()?.pairingCode !== code) return
				if (this.showQr) {
					this.emit('pairing-code-unavailable')
					return
				}
				this.emit('pairing-refused', { reason: error.message, code: error.code })
				return this.end(DisconnectReason.pairingRefused, `pairing refused: ${error.message}`)
			}
			if (this.closed || this.keys.creds()?.me || this.pairingCodeShown || this.keys.creds()?.pairingCode !== code) return
			this.pairingCodeShown = true
			return this.emit('pairing-code', code)
		}
	}

	showPairingQr(node) {
		clearTimeout(this.qrTimer)
		const refs = children(child(node, 'pair-device'), 'ref').map(ref => Buffer.from(ref.content).toString())
		const next = (delay) => {
			if (this.closed) return
			const ref = refs.shift()
			if (!ref) {
				this.emit('qr', null, null)
				if (!this.pairWith) this.end(DisconnectReason.timedOut, 'qr refs ended')
				return
			}
			this.qrShown = { ref, expiresAt: Date.now() + delay }
			this.emit('qr', qrData(ref, this.keys.creds()), this.qrShown.expiresAt)
			this.qrTimer = setTimeout(() => next(QR_NEXT_MS), delay)
		}
		next(QR_FIRST_MS)
	}

	onPairSuccess(node) {
		clearTimeout(this.qrTimer)
		const creds = this.keys.creds()
		let accepted
		try {
			accepted = acceptPairSuccess(node, creds)
		} catch (error) {
			this.logger.error('pair-success refused', { err: error })
			return this.end(DisconnectReason.badSession, 'pairing')
		}

		// A QR can be scanned by any handset. Refuse before saving its identity
		// or countersigning it, so no messages from another line are accepted.
		const phone = accepted.update.me.id.split('@')[0].split(':')[0]
		if (this.expectedPhone && !matches(phone, this.expectedPhone)) {
			this.emit('pairing-refused', { reason: 'phone_mismatch' })
			return this.end(DisconnectReason.pairingRefused, 'phone_mismatch')
		}

		// Kept before the reply goes out: once the phone hears it, the link exists.
		this.keys.saveCreds({ ...creds, ...accepted.update, pairingCode: null })
		this.emit('paired', accepted.observed)
		this.send(accepted.reply)
		// The server now ends the stream with 515, and the next connection logs in.
	}

	// --- Logged in ------------------------------------------------------------

	async onSuccess(node) {
		const creds = this.keys.creds()
		if (node.attrs.lid && creds.me.lid !== node.attrs.lid) {
			creds.me.lid = node.attrs.lid
			this.keys.saveCreds(creds)
		}

		try {
			await this.uploadPreKeysIfNeeded()
			await this.query({ tag: 'iq', attrs: { to: 's.whatsapp.net', xmlns: 'passive', type: 'set' }, content: [{ tag: 'active', attrs: {} }] })
		} catch (error) {
			this.logger.warn('post-login setup failed', { err: error })
		}

		// Never "available": the seller is not shown online because of us.
		const name = this.keys.creds().me?.name
		if (name) this.send({ tag: 'presence', attrs: { name: name.replace(/@/g, ''), type: 'unavailable' } })

		this.emit('open', { platform: creds.platform, business: creds.business })
	}

	/** At login: a full batch when the server holds MIN_PREKEY_COUNT or fewer of ours. */
	async uploadPreKeysIfNeeded() {
		const answer = await this.query({ tag: 'iq', attrs: { xmlns: 'encrypt', type: 'get', to: 's.whatsapp.net' }, content: [{ tag: 'count', attrs: {} }] })
		const onServer = Number(child(answer, 'count')?.attrs.value ?? 0)
		if (onServer > MIN_PREKEY_COUNT) return
		await this.uploadPreKeys()
	}

	/**
	 * Always WhatsApp Web's batch (WAWebUploadPreKeysJob, read in
	 * packages/baileys/src/Socket/socket.ts at 5224ba5): keys generated and not
	 * yet uploaded are reused, so only the shortfall is new. One upload at a
	 * time; a second ask while one is in flight waits for it.
	 */
	uploadPreKeys() {
		this.preKeysInFlight ??= this.query(this.keys.preKeyUpload(INITIAL_PREKEY_COUNT))
			.then(() => this.logger.info('prekeys uploaded', { count: INITIAL_PREKEY_COUNT }))
			.finally(() => {
				this.preKeysInFlight = null
			})
		return this.preKeysInFlight
	}

	onNotification(node) {
		const creds = this.keys.creds()
		try {
			if (node.attrs.type === 'encrypt' && child(node, 'count')) {
				// PreKeyLow: the server decides the pool is low, and WhatsApp Web
				// uploads without reading the number (WAWebHandlePreKeyLow).
				this.uploadPreKeys().catch(error => this.logger.warn('prekey top-up failed', { err: error }))
			} else if (node.attrs.type === 'companion_reg_refresh') {
				this.onCompanionRegRefresh(node)
			} else if (
				node.attrs.type === 'link_code_companion_reg' &&
				creds.pairingCode &&
				// Only the phone's answer to the code carries what companion_finish needs.
				child(node, 'link_code_companion_reg')?.attrs.stage === 'primary_hello'
			) {
				const { update, node: finish } = companionFinish(creds, node)
				// The phone chose code: its handshake replaces the ADV secret.
				// Stop advertising the QR that carried the previous secret.
				this.codePairingStarted = true
				clearTimeout(this.qrTimer)
				this.emit('qr', null, null)
				this.keys.saveCreds({ ...creds, ...update })
				this.query(finish).catch(error => this.logger.warn('companion_finish failed', { err: error }))
			}
		} finally {
			this.receiver.ack(node, creds)
		}
	}

	/**
	 * Before pairing, the server can retire the ADV secret the QR carries; a
	 * scan of the old QR would then fail to link. A new secret is drawn and the
	 * QR on screen is shown again with it, under the same ref, so no ref is
	 * spent (WAWebHandleCompanionReqRefreshNotification, read in
	 * packages/baileys/src/Socket/socket.ts at 5224ba5). Once the phone has
	 * started pairing by code, the secret is that handshake's and stays.
	 */
	onCompanionRegRefresh(node) {
		if (!child(node, 'companion_reg_refresh') && !child(node, 'pair-device-rotate-qr')) {
			return this.logger.warn('companion_reg_refresh without a known child')
		}

		const creds = this.keys.creds()
		if (creds.me || this.codePairingStarted) return

		this.keys.saveCreds({ ...creds, advSecretKey: randomBytes(32) })
		if (this.qrShown && !this.closed) this.emit('qr', qrData(this.qrShown.ref, this.keys.creds()), this.qrShown.expiresAt)
	}

	onIb(node) {
		if (child(node, 'offline_preview')) {
			this.stopOfflineCatchUp()
			this.catchingUp = true
			return this.requestOfflineBatch()
		}

		if (child(node, 'offline')) {
			this.stopOfflineCatchUp()
			return this.emit('caught-up', { count: Number(child(node, 'offline').attrs.count ?? 0) })
		}

		const routing = child(child(node, 'edge_routing'), 'routing_info')
		if (routing?.content) {
			const creds = this.keys.creds()
			this.keys.saveCreds({ ...creds, routingInfo: Buffer.from(routing.content) })
			return
		}

		if (child(node, 'downgrade_webclient')) return this.end(DisconnectReason.multideviceMismatch, 'downgrade')
		this.logger.debug('unhandled ib', { tag: node.content?.[0]?.tag })
	}

	// --- The offline backlog -------------------------------------------------------

	/**
	 * The server hands over what arrived while we were away one batch per
	 * request, and holds the rest, live messages included, until it is asked
	 * again. So the next batch is asked for once the current one stops
	 * arriving, until the end marker (<ib><offline/>), as WhatsApp Web does
	 * (WAWebOfflineHandler, read in packages/baileys/src/Socket/socket.ts at
	 * 5224ba5). Asked once, a device with more than one batch waiting would hear
	 * nothing more until its next connection.
	 */
	requestOfflineBatch() {
		try {
			this.send({ tag: 'ib', attrs: {}, content: [{ tag: 'offline_batch', attrs: { count: String(OFFLINE_BATCH_SIZE) } }] })
		} catch (error) {
			// Lost, the request would stall the backlog while the socket stays open.
			this.logger.warn('offline batch request failed', { err: error })
			this.scheduleOfflineBatch()
		}
	}

	noteOfflineStanza(node) {
		if (!this.catchingUp || node.attrs?.offline === undefined) return
		this.scheduleOfflineBatch()
	}

	scheduleOfflineBatch() {
		clearTimeout(this.offlineTimer)
		this.offlineTimer = setTimeout(() => {
			if (this.closed || !this.catchingUp) return
			this.requestOfflineBatch()
		}, OFFLINE_BATCH_QUIET_MS)
	}

	stopOfflineCatchUp() {
		this.catchingUp = false
		clearTimeout(this.offlineTimer)
	}

	/**
	 * In WhatsApp Web's order (WAWebHandleStreamError, read in
	 * packages/baileys/src/Utils/generics.ts at 5224ba5): a <conflict> child
	 * decides before any code — `replaced` is another socket on these creds
	 * (440), and every other type is the device removed (401), which is how a
	 * bare <conflict type="device_removed"/> arrives. Then the code, with 516
	 * read as logged out. A stream error with neither is a dropped line (408),
	 * which WhatsApp Web answers by reconnecting.
	 */
	onStreamError(node) {
		const children = Array.isArray(node.content) ? node.content : []
		const conflict = children.find(c => c.tag === 'conflict')
		if (conflict) {
			const type = conflict.attrs?.type
			return this.end(
				type === 'replaced' ? DisconnectReason.connectionReplaced : DisconnectReason.loggedOut,
				type ?? 'conflict',
			)
		}

		const reason = children[0]?.tag ?? 'unknown'
		if (node.attrs.code === undefined) return this.end(DisconnectReason.connectionLost, reason)

		const code = Number(node.attrs.code)
		this.end(code === STREAM_LOGGED_OUT ? DisconnectReason.loggedOut : code, reason)
	}

	// --- Keep-alive and the end -------------------------------------------------

	ping() {
		if (Date.now() - this.lastReceived > KEEP_ALIVE_MS + 5_000) {
			return this.end(DisconnectReason.connectionLost, 'keep-alive')
		}

		// Any answer, an error one included, proves the line; none within the
		// interval and five seconds more is a lost one (read in
		// packages/baileys/src/Socket/socket.ts at 5224ba5).
		this.query(
			{ tag: 'iq', attrs: { to: 's.whatsapp.net', type: 'get', xmlns: 'w:p' }, content: [{ tag: 'ping', attrs: {} }] },
			KEEP_ALIVE_MS + 5_000,
		).catch(error => {
			if (error.code === 'timeout') this.end(DisconnectReason.connectionLost, 'ping unanswered')
		})
	}

	// --- The unlink ---------------------------------------------------------------

	/**
	 * Asks the server to remove this device from the seller's phone, and says
	 * what confirmed it: 'result' (the iq answered), 'stream_401' (the server
	 * ended the stream as logged out after we asked), or null (neither within
	 * the timeout — unconfirmed, and the creds must be kept so a later login
	 * refused with 401 can still confirm it).
	 *
	 * The reference sends this fire-and-forget and closes with a 401 of its own
	 * (socket.ts:738-761), which confirms nothing; its request-reply also turns
	 * a timeout into a silent `undefined` (socket.ts:196-200). Here a non-answer
	 * is null, never a confirmation. This is the only place the stanza is built.
	 */
	unlink(timeoutMs = 20_000) {
		const creds = this.keys.creds()
		const node = {
			tag: 'iq',
			attrs: { to: 's.whatsapp.net', type: 'set', xmlns: 'md', id: this.nextId() },
			content: [{ tag: 'remove-companion-device', attrs: { jid: creds.me.id, reason: 'user_initiated' } }],
		}

		return new Promise(resolve => {
			let settled = false
			const finish = outcome => {
				if (settled) return
				settled = true
				this.off('close', onClose)
				resolve(outcome)
			}
			const onClose = ({ code }) => finish(code === DisconnectReason.loggedOut ? 'stream_401' : null)

			this.on('close', onClose)
			this.query(node, timeoutMs).then(
				() => finish('result'),
				// A close rejects the query first and emits 'close' right after;
				// that event decides, so a 401 is not lost to the rejection.
				error => error.code !== 'closed' && finish(null),
			)
		})
	}

	/** Closes the socket and reports why, once. Never logs out: an end is not an unlink. */
	end(code, reason) {
		if (this.closed) return
		this.closed = true
		clearInterval(this.keepAlive)
		clearTimeout(this.qrTimer)
		this.stopOfflineCatchUp()
		for (const { reject, timer } of this.pending.values()) {
			clearTimeout(timer)
			reject(new QueryError('connection closed', 'closed'))
		}
		this.pending.clear()
		this.ws?.close()
		this.emit('close', { code, reason })
	}
}
