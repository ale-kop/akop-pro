// The control port: how Laravel talks to the service. Loopback only, and
// every request signed with a key shared with Laravel and nobody else.
//
// Laravel calls; the service never calls Laravel (README.md, decision B).
// So this is the only listener the most exposed process on the box has, and
// the responses are signed too: a process squatting the port while the
// service is down cannot feed Laravel answers.
//
// Signed string, request:  `${timestamp}\n${nonce}\n${METHOD}\n${path?query}\n${sha256(body)}`
// Signed string, response: `${request nonce}\n${status}\n${sha256(body)}`
// HMAC-SHA256, hex, in `x-akop-signature`; `x-akop-timestamp` (unix seconds)
// and `x-akop-nonce` beside it.

import { createHash, createHmac, timingSafeEqual } from 'node:crypto'
import { createServer } from 'node:http'

const SKEW_SECONDS = 60
const NONCE_TTL_MS = 5 * 60_000
const MAX_BODY = 16 * 1024
const ID = /^\d{1,19}$/

const sha256 = data => createHash('sha256').update(data).digest('hex')
export const sign = (key, text) => createHmac('sha256', key).update(text).digest('hex')

export const requestString = ({ timestamp, nonce, method, path, body }) => `${timestamp}\n${nonce}\n${method}\n${path}\n${sha256(body)}`
export const responseString = ({ nonce, status, body }) => `${nonce}\n${status}\n${sha256(body)}`

export class ControlServer {
	constructor({ fleet, key, logger, now = () => Math.floor(Date.now() / 1000) }) {
		this.fleet = fleet
		this.key = key
		this.logger = logger
		this.now = now
		this.nonces = new Map()
		this.server = createServer((req, res) => this.handle(req, res))
	}

	listen(port, host = '127.0.0.1') {
		return new Promise(resolve => this.server.listen(port, host, resolve))
	}

	close() {
		// A pending pair holds its request open for minutes; a stop does not wait for it.
		const closed = new Promise(resolve => this.server.close(resolve))
		this.server.closeAllConnections()
		return closed
	}

	async handle(req, res) {
		let body = ''
		let size = 0
		req.on('data', chunk => {
			size += chunk.length
			if (size > MAX_BODY) req.destroy()
			else body += chunk
		})
		await new Promise(resolve => req.on('end', resolve))

		const nonce = String(req.headers['x-akop-nonce'] ?? '')
		const reply = (status, payload) => {
			const text = JSON.stringify(payload)
			res.writeHead(status, {
				'content-type': 'application/json',
				'cache-control': 'no-store',
				'x-akop-signature': sign(this.key, responseString({ nonce, status, body: text })),
			})
			res.end(text)
		}

		const refusal = this.authenticate(req, nonce, body)
		if (refusal) {
			this.logger.warn('control request refused', { reason: refusal })
			return reply(401, { error: refusal })
		}

		try {
			const [status, payload] = await this.route(req.method, new URL(req.url, 'http://control'), body ? JSON.parse(body) : {})
			reply(status, payload)
		} catch (error) {
			this.logger.error('control request failed', { err: error })
			reply(500, { error: 'internal' })
		}
	}

	authenticate(req, nonce, body) {
		const timestamp = Number(req.headers['x-akop-timestamp'])
		const signature = String(req.headers['x-akop-signature'] ?? '')
		if (!Number.isInteger(timestamp) || Math.abs(this.now() - timestamp) > SKEW_SECONDS) return 'stale'
		if (!/^[A-Za-z0-9_-]{16,64}$/.test(nonce)) return 'nonce'

		const expected = sign(this.key, requestString({ timestamp, nonce, method: req.method, path: req.url, body }))
		if (signature.length !== expected.length || !timingSafeEqual(Buffer.from(signature), Buffer.from(expected))) return 'signature'

		// Checked after the signature, so a forged request cannot spend a real nonce.
		const now = Date.now()
		for (const [seen, at] of this.nonces) if (now - at > NONCE_TTL_MS) this.nonces.delete(seen)
		if (this.nonces.has(nonce)) return 'replay'
		this.nonces.set(nonce, now)
		return null
	}

	/**
	 * The bytes go back base64 inside the signed JSON, like every other
	 * answer, so the response signature covers the file too. 410 is a file
	 * the host no longer has; anything else that fails is a 500 the job retries.
	 */
	async media(session, ref) {
		try {
			const file = await session.media(ref)
			return file ? [200, { mime: file.mime, data: file.bytes.toString('base64') }] : [404, { error: 'not_found' }]
		} catch (error) {
			if (error.gone) return [410, { error: 'unavailable' }]
			throw error
		}
	}

	async route(method, url, input) {
		const parts = url.pathname.split('/').filter(Boolean)

		if (parts[0] === 'fleet' && parts.length === 1 && method === 'GET') return [200, this.fleet.describe()]
		if (parts[0] === 'fleet' && parts[1] === 'stop' && method === 'POST') {
			this.fleet.stopAll(String(input.reason ?? 'by_staff'))
			return [200, this.fleet.describe()]
		}
		if (parts[0] === 'fleet' && parts[1] === 'resume' && method === 'POST') {
			this.fleet.resumeAll()
			return [200, this.fleet.describe()]
		}

		if (parts[0] !== 'sessions' || !ID.test(parts[1] ?? '')) return [404, { error: 'not_found' }]
		const session = this.fleet.session(parts[1])
		const action = parts[2]

		if (!action && method === 'GET') return [200, session.describe()]
		if (action === 'pair' && !parts[3] && method === 'GET') return [200, session.pairingQr()]
		if (action === 'events' && method === 'GET') {
			return [200, { events: this.fleet.registry.events(session.id, Number(url.searchParams.get('after') ?? 0)) }]
		}
		if (action === 'outbox' && !parts[3] && method === 'GET') {
			const limit = Math.min(200, Math.max(1, Number(url.searchParams.get('limit') ?? 50)))
			return [200, { rows: session.outbox(Number(url.searchParams.get('after') ?? 0), limit) }]
		}
		if (action === 'triage' && method === 'GET') return [200, session.triage()]
		if (action === 'media' && ID.test(parts[3] ?? '') && !parts[4] && method === 'GET') return this.media(session, Number(parts[3]))
		if (method !== 'POST') return [404, { error: 'not_found' }]

		switch (action) {
			case 'pair': {
				const phone = String(input.phone ?? '')
				if (!/^\d{8,15}$/.test(phone)) return [422, { error: 'phone' }]
				const method = input.method ?? 'code'
				if (!['code', 'qr', 'both'].includes(method)) return [422, { error: 'method' }]
				// Only an explicit false turns the history off: a request that
				// says nothing keeps the triage as it always was.
				const history = input.history !== false
				try {
					const value = await session.pair(phone, method, { history })
					return [200, method === 'code' ? { code: value } : session.pairingQr()]
				} catch (error) {
					return [409, { error: error.message, status: session.status }]
				}
			}
			case 'media':
				if (!ID.test(parts[3] ?? '') || parts[4] !== 'forget') return [404, { error: 'not_found' }]
				session.forgetMedia(Number(parts[3]))
				return [200, { forgotten: true }]
			case 'outbox':
				if (parts[3] !== 'ack' || !Array.isArray(input.results)) return [422, { error: 'results' }]
				session.ack(input.results.filter(r => Number.isInteger(r?.seq)))
				return [200, { acked: input.results.length }]
			case 'triage': {
				const exclude = (Array.isArray(input.exclude) ? input.exclude : []).map(String).filter(n => /^\d{8,15}$/.test(n))
				return [200, session.submitTriage(exclude)]
			}
			case 'exclude': {
				const number = String(input.number ?? '')
				if (!/^\d{8,15}$/.test(number)) return [422, { error: 'number' }]
				session.exclude(number)
				return [200, { excluded: true }]
			}
			case 'unlink':
				return [200, { outcome: await session.unlink() }]
			case 'pause':
				session.pause()
				return [200, session.describe()]
			case 'resume':
				session.resume()
				return [200, session.describe()]
			default:
				return [404, { error: 'not_found' }]
		}
	}
}
