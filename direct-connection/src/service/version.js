// WhatsApp Web's client revision, which the server checks at login and which
// moves several times a day (phase 0 saw three values in one afternoon). The
// service asks for it before a connect when the one it holds is older than
// six hours, and again whenever the server calls it outdated.

import { httpsGet } from '../net/tunnel.js'

const SIX_HOURS_MS = 6 * 60 * 60_000
/** Used only when sw.js cannot be read; the connect then says whether it still works. */
export const PINNED = [2, 3000, 1052228158]

export class Revision {
	constructor({ proxy, logger, fetch = fetchRevision, now = Date.now }) {
		this.proxy = proxy
		this.logger = logger
		this.fetch = fetch
		this.now = now
		this.value = PINNED
		this.fetchedAt = 0
	}

	/** The revision to connect with; refreshed when stale, or when `force`. */
	async current({ force = false } = {}) {
		if (force || this.now() - this.fetchedAt > SIX_HOURS_MS) {
			try {
				this.value = await this.fetch(this.proxy)
				this.fetchedAt = this.now()
			} catch (error) {
				// Kept: an old revision may still be accepted, and a failed fetch
				// must not stop every session from connecting.
				this.logger.warn('client revision not refreshed', { err: error })
			}
		}
		return this.value
	}
}

export async function fetchRevision(proxy) {
	const { status, body } = await httpsGet('https://web.whatsapp.com/sw.js', {
		proxy,
		headers: {
			'User-Agent':
				'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/159.0.0.0 Safari/537.36',
			'Sec-Fetch-Site': 'none',
			Origin: 'https://web.whatsapp.com',
		},
	})
	const match = status === 200 && body.toString().match(/\\?"client_revision\\?":\s*(\d+)/)
	if (!match) throw new Error(`client revision not found (${status})`)
	return [2, 3000, Number(match[1])]
}
