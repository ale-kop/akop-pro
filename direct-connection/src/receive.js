// A `message` stanza, from the wire to a recorded state.
//
// The ordering is the point of this file. Once a message is acknowledged the
// server never delivers it to this device again, and the reference
// acknowledges as it takes a message off the wire, before the app has it
// (messages-recv.ts:1758 vs :1775). Here, for every message:
//
//   1. decrypt every pairwise envelope it carries, on copies of the sessions;
//   2. commit — the moved ratchets, the spent prekey, and whatever `onMessage`
//      records — as one store transaction;
//   3. only then send the receipt.
//
// A crash before 3 means no receipt: the server re-delivers, and the dedup
// keys downstream turn that into a duplicate instead of a loss.
//
// Classification reads only memory and the local store; nothing on this path
// awaits the network before the commit.
//
// Read from the reference: Utils/decode-wa-message.ts (decodeMessageNode,
// decryptMessageNode), Socket/messages-recv.ts (handleMessage,
// sendRetryRequest), Socket/messages-send.ts (sendReceipt).

import { inflateSync } from 'node:zlib'
import { Message, decode } from './proto.js'
import { child } from './binary/codec.js'
import { bareJid, decodeJid, isBroadcast, isGroup, isLid, isNewsletter, isUser, sameUser } from './binary/jid.js'
import {
	BAD_MAC,
	MALFORMED,
	NO_SESSION,
	OLD_COUNTER,
	SignalError,
	TOO_FAR_AHEAD,
	decryptMessage,
	decryptPreKeyMessage,
	emptyRecord,
} from './signal/session.js'
import { address, signedPreKeyNode } from './signal/keys.js'
import { encodeDeviceIdentity } from './pairing.js'
import { bigEndian } from './crypto.js'

const NACK = { PARSING_ERROR: 487, MISSING_MESSAGE_SECRET: 495, UNHANDLED: 500 }
const MAX_RETRIES = 5
/** Message ids counted for retries. A spent count is kept, so the oldest go first past this. */
const RETRIES_KEPT = 1000

/**
 * The reason a retry receipt carries, as WhatsApp Web picks it
 * (WAWebSendRetryReceiptJob.getRetryReasonFromError, read in
 * packages/baileys/src/Utils/decode-wa-message.ts at 5224ba5). Any other
 * failure carries none, and the attribute is left out.
 */
const RETRY_REASON = { [NO_SESSION]: 1, [MALFORMED]: 4, [TOO_FAR_AHEAD]: 6, [BAD_MAC]: 7 }

// ---------------------------------------------------------------------------
// The envelope
// ---------------------------------------------------------------------------

/** Who sent it, which chat it belongs to, and whether it is ours. Throws on a shape we do not know. */
export function parseEnvelope(node, me) {
	const { id, from, participant, recipient } = node.attrs
	if (!id || !from) throw new Error('message without id or from')

	const isMe = jid => sameUser(jid, me.id) || (me.lid && sameUser(jid, me.lid))
	let scope
	let chat
	let author
	let fromMe = false

	if (isUser(from)) {
		scope = 'chat'
		author = from
		fromMe = isMe(from)
		if (recipient) {
			if (!fromMe) throw new Error('recipient on a message not from us')
			chat = recipient
		} else {
			chat = from
		}
	} else if (isGroup(from)) {
		if (!participant) throw new Error('group message without participant')
		scope = 'group'
		chat = from
		author = participant
		fromMe = isMe(participant)
	} else if (isBroadcast(from)) {
		if (!participant) throw new Error('broadcast without participant')
		scope = from === 'status@broadcast' ? 'status' : 'broadcast'
		chat = from
		author = participant
		fromMe = isMe(participant)
	} else if (isNewsletter(from)) {
		scope = 'newsletter'
		chat = from
		author = from
	} else {
		throw new Error('unknown message origin')
	}

	// The other half of the sender's identity, when the server sends it.
	const lidMode = (node.attrs.addressing_mode ?? (author.endsWith('@lid') ? 'lid' : 'pn')) === 'lid'
	const authorAlt = lidMode
		? node.attrs.participant_pn ?? node.attrs.sender_pn ?? node.attrs.peer_recipient_pn
		: node.attrs.participant_lid ?? node.attrs.sender_lid ?? node.attrs.peer_recipient_lid

	// The chat's other half: for a message from the contact the chat *is* the
	// author; for one of ours it is the recipient, with its own attributes.
	const chatAlt = fromMe && recipient
		? lidMode
			? node.attrs.recipient_pn
			: node.attrs.recipient_lid
		: authorAlt

	return {
		id,
		scope,
		chat,
		chatAlt,
		author,
		authorAlt,
		fromMe,
		peer: node.attrs.category === 'peer',
		offline: node.attrs.offline !== undefined,
		timestamp: Number(node.attrs.t ?? 0),
		// The name the sender chose for themselves (never the seller's address
		// book). On a message of ours it is our own name.
		pushName: node.attrs.notify || null,
	}
}

// ---------------------------------------------------------------------------
// The decrypted message: what kind, never what it says
// ---------------------------------------------------------------------------

const WRAPPERS = ['ephemeralMessage', 'viewOnceMessage', 'viewOnceMessageV2', 'documentWithCaptionMessage', 'editedMessage']

export function unwrap(message) {
	let current = message?.deviceSentMessage?.message ?? message
	for (let depth = 0; depth < 4; depth++) {
		const wrapper = WRAPPERS.find(name => current?.[name]?.message)
		if (!wrapper) break
		current = current[wrapper].message
	}
	return current
}

const PROTOCOL_KIND = { 0: 'revoke', 5: 'history_sync', 6: 'app_state_key_share', 14: 'edit' }

// protobufjs answers an absent field with its default, so presence is asked
// of the decoded object itself.
const has = (object, field) => Boolean(object) && Object.hasOwn(object, field)

export function kindOf(message) {
	const m = unwrap(message)
	if (!m) return 'empty'
	if (has(m, 'conversation') || has(m, 'extendedTextMessage')) return 'text'
	if (has(m, 'protocolMessage')) {
		const p = m.protocolMessage
		return has(p, 'type') ? (PROTOCOL_KIND[p.type] ?? 'protocol') : 'protocol'
	}
	for (const [field, kind] of [
		['imageMessage', 'image'],
		['audioMessage', 'audio'],
		['documentMessage', 'document'],
		['videoMessage', 'video'],
		['ptvMessage', 'video'],
		['stickerMessage', 'sticker'],
		['locationMessage', 'location'],
		['contactMessage', 'contact'],
		['reactionMessage', 'reaction'],
		['pollCreationMessage', 'poll'],
		['pollUpdateMessage', 'poll'],
		['templateMessage', 'template'],
		['interactiveMessage', 'template'],
		['buttonsMessage', 'template'],
		['highlyStructuredMessage', 'template'],
	]) {
		if (has(m, field)) return kind
	}
	if (has(m, 'senderKeyDistributionMessage')) return 'sender_key_only'
	return 'other'
}

/**
 * The history sync notification a message carries, when our own account sent
 * it. Only the seller's phone has their history; from anybody else it is a
 * forgery, and believing it would let a contact write conversations between
 * the seller and other people, in the seller's own voice.
 */
export function historyNotificationOf(envelope, message) {
	if (!envelope.fromMe || envelope.scope !== 'chat') return null
	return unwrap(message)?.protocolMessage?.historySyncNotification ?? null
}

/** Strips the random padding (1–16 bytes) WhatsApp adds before encrypting. */
export function unpad(bytes) {
	const pad = bytes[bytes.length - 1]
	if (!bytes.length || pad > bytes.length) throw new SignalError('malformed', 'bad padding')
	return bytes.subarray(0, bytes.length - pad)
}

// ---------------------------------------------------------------------------
// The receiver
// ---------------------------------------------------------------------------

export class Receiver {
	/**
	 * @param keys Keys over the store
	 * @param send (node) => void — the transport exit
	 * @param onMessage (envelope, message, kind) => void — runs inside the commit; it must not await
	 * @param onFailure (envelope, code) => boolean|void — a message that did not decrypt; `false` means do not ask for it again
	 */
	constructor({ keys, store, send, logger, onMessage = () => {}, onFailure = () => {} }) {
		this.keys = keys
		this.store = store
		this.send = send
		this.logger = logger
		this.onMessage = onMessage
		this.onFailure = onFailure
		this.retries = new Map()
	}

	handle(node) {
		const creds = this.keys.creds()
		let envelope
		try {
			envelope = parseEnvelope(node, creds.me)
		} catch (error) {
			this.logger.warn('unreadable message envelope', { err: error })
			return this.ack(node, creds, NACK.UNHANDLED)
		}

		const encs = Array.isArray(node.content) ? node.content.filter(c => c.tag === 'enc') : []
		if (encs.some(e => e.attrs.type === 'msmsg')) return this.ack(node, creds, NACK.MISSING_MESSAGE_SECRET)

		const viewOnce = child(node, 'unavailable')?.attrs.type === 'view_once'
		// A status or a channel post can arrive unencrypted; it is delivered all the same.
		const plaintext = Boolean(child(node, 'plaintext'))
		const pairwise = encs.filter(e => e.attrs.type === 'pkmsg' || e.attrs.type === 'msg')

		// Decrypt on copies. Nothing is saved until every envelope has an answer.
		const decrypted = []
		for (const enc of pairwise) {
			try {
				decrypted.push(this.decrypt(envelope, enc, creds))
			} catch (error) {
				// A protobuf that does not decode is as unreadable as a bad MAC;
				// nothing was committed either way.
				const failure = error instanceof SignalError ? error : new SignalError('malformed', error.message)
				return this.failed(node, envelope, creds, failure)
			}
		}

		// Group and Status content (skmsg) is not read in phase 0: it is
		// delivered, as the official client would take it, and dropped here.
		const message = decrypted.map(d => d.message).find(Boolean)
		const kind = message ? kindOf(message) : viewOnce ? 'view_once' : encs.length ? 'group_content' : 'no_content'

		this.store.transaction(() => {
			for (const d of decrypted) {
				this.keys.saveSession(d.addr, d.record)
				if (d.usedPreKeyId !== undefined) this.keys.removePreKey(d.usedPreKeyId)
				if (d.staleAddr) this.keys.saveSession(d.staleAddr, null)
			}
			if (envelope.authorAlt && isLid(envelope.authorAlt) && !isLid(envelope.author)) {
				this.keys.rememberLid(decodeJid(envelope.author).user, decodeJid(envelope.authorAlt).user)
			}
			this.onMessage(envelope, message, kind)
		})

		this.retries.delete(envelope.id)
		if (!encs.length && !viewOnce && !plaintext) return this.ack(node, creds)
		this.receipt(node, envelope, creds, message)
	}

	/**
	 * One pairwise envelope. Returns what to commit; throws SignalError.
	 *
	 * The record is looked for under every address the sender may be known
	 * by, before a first message opens a new one. This matters more here than
	 * for an ordinary client: we never reply, so a sender never learns the
	 * session is established and keeps wrapping every message in the prekey
	 * envelope, naming a one-time prekey we spent on the first one. Opening a
	 * fresh record under a second address would ask for that prekey again.
	 */
	decrypt(envelope, enc, creds) {
		const bytes = Buffer.from(enc.content)
		const type = enc.attrs.type
		const candidates = this.addressesFor(envelope.author, envelope.authorAlt)
		const existing = candidates.map(addr => [addr, this.keys.session(addr)]).filter(([, record]) => record)
		const attempts = existing.length ? existing : type === 'pkmsg' ? [[candidates[0], emptyRecord()]] : []
		if (!attempts.length) throw new SignalError('no_session', 'no session')

		let lastError
		for (const [addr, record] of attempts) {
			try {
				const result =
					type === 'pkmsg'
						? decryptPreKeyMessage(record, bytes, this.keys.signalKeys(creds))
						: decryptMessage(record, bytes, this.keys.signalKeys(creds))
				// A session found under the number moves to the LID once we know it.
				return {
					addr: candidates[0],
					staleAddr: addr === candidates[0] ? undefined : addr,
					record: result.record,
					usedPreKeyId: result.usedPreKeyId,
					message: decode(Message, unpad(result.plaintext)),
				}
			} catch (error) {
				if (!(error instanceof SignalError)) throw error
				lastError = error
			}
		}

		throw lastError
	}

	/** The LID address first when known, then the number's. */
	addressesFor(author, authorAlt) {
		const decoded = decodeJid(author)
		if (isLid(author)) {
			const pn = authorAlt && !isLid(authorAlt) ? address(`${decodeJid(authorAlt).user}:${decoded.device ?? 0}@s.whatsapp.net`) : undefined
			return [address(author), pn].filter(Boolean)
		}

		const lidUser = (authorAlt && isLid(authorAlt) ? decodeJid(authorAlt).user : undefined) ?? this.keys.lidFor(decoded.user)
		const lid = lidUser ? address(`${lidUser}:${decoded.device ?? 0}@lid`) : undefined
		return [lid, address(author)].filter(Boolean)
	}

	failed(node, envelope, creds, error) {
		const askAgain = this.onFailure(envelope, error.code) !== false
		this.logger.warn('message did not decrypt', { code: error.code })

		// "Key used already or never filled": the reference NACKs with 487 and
		// does not ask again. The transport counts the NACK for the breaker.
		if (error.code === OLD_COUNTER) return this.ack(node, creds, NACK.PARSING_ERROR)

		// A spent count stays spent: cleared, the next delivery of the same
		// message would start another round of five.
		const spent = this.retries.get(envelope.id) ?? 0
		if (!askAgain || spent >= MAX_RETRIES) return this.ack(node, creds, NACK.UNHANDLED)

		this.countRetry(envelope.id, spent + 1)
		// The retry receipt is the answer to the stanza. WhatsApp Web sends no
		// NACK after it (WAWebHandleMsgSendReceipt).
		this.retryReceipt(node, creds, spent + 1, RETRY_REASON[error.code])
	}

	countRetry(id, count) {
		this.retries.delete(id)
		this.retries.set(id, count)
		if (this.retries.size > RETRIES_KEPT) this.retries.delete(this.retries.keys().next().value)
	}

	/** Asks the sender's device to encrypt again; from the second try on, with our keys. */
	retryReceipt(node, creds, count, reason) {
		const retry = { count: String(count), id: node.attrs.id, t: node.attrs.t, v: '1' }
		if (reason !== undefined) retry.error = String(reason)
		const content = [
			{ tag: 'retry', attrs: retry },
			{ tag: 'registration', attrs: {}, content: bigEndian(creds.registrationId) },
		]

		if (count > 1) {
			const { id, pair } = this.keys.oneFreshPreKey()
			content.push({
				tag: 'keys',
				attrs: {},
				content: [
					{ tag: 'type', attrs: {}, content: Buffer.from([5]) },
					{ tag: 'identity', attrs: {}, content: creds.signedIdentityKey.public },
					{
						tag: 'key',
						attrs: {},
						content: [
							{ tag: 'id', attrs: {}, content: bigEndian(id, 3) },
							{ tag: 'value', attrs: {}, content: pair.public },
						],
					},
					signedPreKeyNode(creds.signedPreKey),
					{ tag: 'device-identity', attrs: {}, content: encodeDeviceIdentity(creds.account, { withSignatureKey: true }) },
				],
			})
		}

		const attrs = { id: node.attrs.id, type: 'retry', to: node.attrs.from }
		if (node.attrs.recipient) attrs.recipient = node.attrs.recipient
		if (node.attrs.participant) attrs.participant = node.attrs.participant
		this.send({ tag: 'receipt', attrs, content })
	}

	/** The delivery receipt — never a read one. */
	receipt(node, envelope, creds, message) {
		if (envelope.scope === 'newsletter') return this.ack(node, creds)

		const attrs = { id: envelope.id }
		if (envelope.peer) {
			attrs.type = 'peer_msg'
			attrs.to = envelope.chat
		} else if (envelope.fromMe) {
			attrs.type = 'sender'
			if (envelope.scope === 'chat') {
				// To the device that sent it, with the chat as the recipient, for
				// every 1:1 chat (WAWebSendDeliveryReceiptJob, read in
				// packages/baileys/src/Socket/messages-recv.ts at 5224ba5).
				attrs.recipient = bareJid(envelope.chat)
				attrs.to = envelope.author
			} else {
				attrs.to = envelope.chat
				attrs.participant = node.attrs.participant
			}
		} else {
			attrs.type = 'inactive'
			attrs.to = envelope.chat
			if (node.attrs.participant) attrs.participant = node.attrs.participant
		}

		// WhatsApp Web marks a status's delivery receipt as one (WAWebDeliveryReceiptClassUtils).
		if (envelope.scope === 'status' && !envelope.peer) attrs.class = 'status'

		this.send({ tag: 'receipt', attrs })

		if (historyNotificationOf(envelope, message)) {
			this.send({ tag: 'receipt', attrs: { id: envelope.id, to: bareJid(envelope.chat), type: 'hist_sync' } })
		}
	}

	ack(node, creds, error) {
		const attrs = { id: node.attrs.id, to: node.attrs.from, class: node.tag }
		if (error) attrs.error = String(error)
		if (node.attrs.participant) attrs.participant = node.attrs.participant
		if (node.attrs.recipient) attrs.recipient = node.attrs.recipient
		if (node.attrs.type) attrs.type = node.attrs.type
		if (node.tag === 'message' && creds?.me?.id) attrs.from = creds.me.id
		this.send({ tag: 'ack', attrs })
	}
}

// Well past any chunk a phone sends. Every seller's session lives in this one
// process, so a payload that inflates without end would take all of them down.
const HISTORY_MAX_BYTES = 256 * 1024 * 1024

/** History sync payloads arrive zlib-compressed once decrypted. */
export const inflateHistory = (bytes, maxOutputLength = HISTORY_MAX_BYTES) => inflateSync(bytes, { maxOutputLength })
