// The one transport exit. Every stanza this client emits is built elsewhere
// and handed to `send(node)`, which refuses anything not on the allowlist
// below — throwing, and reporting a `guard_refused` — before it is encoded.
//
// This is what "read-only by construction" rests on: there is no function
// that sends a chat message anywhere in src/, and this is the only caller of
// the WebSocket's `sendBinary` (the contract test holds both). The allowlist
// is README.md's "Read-only by construction" table, narrowed to what phase 0
// actually emits: a later phase that needs a peer message to the seller's own
// phone (history requests, placeholder resends) widens it here, on purpose,
// with its reason beside it.

import { encodeNode } from './binary/codec.js'

export class GuardRefused extends Error {
	constructor(reason) {
		super(`refused stanza: ${reason}`)
		this.reason = reason
	}
}

/** Receipt types a reading client sends. Never `read`, `read-self` or `played`. */
const RECEIPT_TYPES = new Set(['inactive', 'sender', 'peer_msg', 'hist_sync', 'retry', 'server-error'])

const tagsOf = node => (Array.isArray(node.content) ? node.content.map(c => c.tag) : [])
const only = (node, allowed) => {
	const tags = tagsOf(node)
	return tags.length > 0 && tags.every(tag => allowed.includes(tag))
}

/** `iq set` namespaces, inspected by content: the namespace alone says nothing. */
const IQ_SET = {
	// Prekey upload, and signed-prekey rotation.
	encrypt: node =>
		only(node, ['registration', 'type', 'identity', 'list', 'skey']) || only(node, ['rotate']),
	passive: node => only(node, ['active']) || only(node, ['passive']),
	// Pairing by code (companion_hello / companion_finish) and our own unlink.
	md: node =>
		only(node, ['link_code_companion_reg']) || only(node, ['remove-companion-device']),
}

/** Returns the reason a stanza is refused, or null when it may go. */
export function refusal(node) {
	switch (node?.tag) {
		case 'ack':
			return null
		case 'receipt':
			return RECEIPT_TYPES.has(node.attrs.type) ? null : `receipt type ${node.attrs.type ?? 'delivery'}`
		case 'presence':
			return node.attrs.type === 'unavailable' && tagsOf(node).length === 0 ? null : 'presence other than unavailable'
		case 'ib':
			return only(node, ['offline_batch']) || only(node, ['unified_session']) ? null : 'ib child'
		case 'iq': {
			const { type, xmlns } = node.attrs
			if (type === 'get' || type === 'result') return null
			if (type === 'set' && IQ_SET[xmlns]?.(node)) return null
			return `iq ${type} ${xmlns ?? ''}`.trim()
		}
		default:
			// `message` (no chat messages, not even to the seller's own phone,
			// until a phase needs one), `call` (rejecting is a send),
			// `chatstate`, and anything unknown.
			return node?.tag ?? 'no tag'
	}
}

export class Transport {
	/**
	 * @param ws a WebSocketConnection
	 * @param noise the connection's Noise state
	 * @param onRefused (reason, tag) => void — the alert; never silent
	 * @param onSent (node) => void — phase 0 records every stanza a reading session sends
	 * @param onNack (code) => void — outbound NACKs, which no inbound listener sees (the breaker counts 487s)
	 */
	constructor({ ws, noise, onRefused = () => {}, onSent = () => {}, onNack = () => {} }) {
		this.ws = ws
		this.noise = noise
		this.onRefused = onRefused
		this.onSent = onSent
		this.onNack = onNack
	}

	/** Raw handshake bytes; only before the Noise transport keys exist. */
	sendHandshake(bytes) {
		if (this.noise.transport) throw new GuardRefused('handshake after transport')
		this.ws.sendBinary(this.noise.frame(bytes))
	}

	send(node) {
		const reason = refusal(node)
		if (reason) {
			this.onRefused(reason, node?.tag)
			throw new GuardRefused(reason)
		}

		if (node.tag === 'ack' && node.attrs.error) this.onNack(Number(node.attrs.error))
		this.onSent(node)
		this.ws.sendBinary(this.noise.frame(encodeNode(node)))
	}
}
