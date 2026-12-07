// What happens to a message once it is decrypted: the outbox Laravel drains,
// the hold the pairing triage waits behind, or nowhere.
//
// README.md, "Consent: triage at pairing, automatic after" (decision A): the history the
// phone sends at pairing is held, encrypted in the session's store, until
// the seller unticks the personal chats; then kept chats are written with
// their history and unticked ones are dropped from then on. Every chat that
// starts after pairing is written as it arrives. The hold lasts 24 hours.
//
// `accept()` runs inside the receive commit — the same store transaction that
// moves the ratchet — so a message is in the outbox (or the hold) before its
// receipt goes out. It must not await anything.

import { createHmac } from 'node:crypto'
import { isLid, isUser } from '../binary/jid.js'
import { randomBytes } from '../crypto.js'
import { mediaUrl } from '../media.js'
import { matches, variants } from '../phone.js'
import { kindOf, unwrap } from '../receive.js'

const NS = {
	meta: 'capture',
	outbox: 'outbox',
	summary: 'triage-chat',
	excluded: 'excluded',
	pushName: 'push-name',
	media: 'media',
	pending: 'pending-decrypt',
	revoked: 'revoked',
}
const held = chatKey => `held:${chatKey}`
const HOLD_MS = 24 * 60 * 60_000
// The pairing history goes back as far as the phone has chats — years, on an
// old phone. What is older than this is neither offered nor written: the same
// six months Meta's Coexistence import brings.
const HISTORY_MS = 180 * 24 * 60 * 60_000

// README.md, "Decryption failures": a 1:1 message that did not decrypt waits this
// long for a retry to succeed before Laravel is told it existed.
const DECRYPT_WINDOW_MS = 10 * 60_000
export const UNDECRYPTABLE_TEXT = '[mensagem não pôde ser lida pelo AKOP Pro — veja no celular]'
export const REVOKED_TEXT = '[mensagem apagada]'
// A revoke can arrive before its original (a history import); the original
// then lands already deleted, if the revoker is its sender.
const REVOKED_TTL_MS = 7 * 24 * 60 * 60_000

// The webhook's own cap on what an attachment may weigh.
export const MEDIA_MAX_BYTES = 16 * 1024 * 1024
// A descriptor nobody fetched or forgot in this long belongs to a job that
// gave up; the media keys in it go too.
const MEDIA_TTL_MS = 3 * 24 * 60 * 60_000
const MEDIA_FIELD = { image: 'imageMessage', audio: 'audioMessage', document: 'documentMessage' }
const seqId = seq => String(seq).padStart(12, '0')

/** What a non-text message reads as in the timeline: the webhook's own markers, and its captions. */
export function contentOf(message, kind) {
	const m = unwrap(message)
	const filled = value => (typeof value === 'string' && value.trim() !== '' ? value : null)

	switch (kind) {
		case 'text':
			return m.conversation || m.extendedTextMessage?.text || ''
		case 'image':
			return filled(m.imageMessage?.caption) ?? '[imagem]'
		case 'video':
			return filled(m.videoMessage?.caption ?? m.ptvMessage?.caption) ?? '[vídeo]'
		case 'audio':
			return '[áudio]'
		case 'document':
			return [filled(m.documentMessage?.fileName) ?? '[documento]', filled(m.documentMessage?.caption)].filter(Boolean).join(' — ')
		case 'sticker':
			return '[figurinha]'
		case 'location':
			return '[localização]'
		case 'contact':
			return '[contato]'
		case 'view_once':
			return '[visualização única]'
		default:
			return null
	}
}

const asNumber = value => (value && typeof value === 'object' && typeof value.toNumber === 'function' ? value.toNumber() : Number(value ?? 0))

/**
 * What fetching a live message's file needs, or null when it is not fetched:
 * a kind the webhook does not keep (video, sticker), a file over the cap, a
 * path that leads off WhatsApp's media host, or a message in a disappearing
 * chat — README.md's rule ("Media"), read from the `ephemeralMessage` wrapper
 * the phone puts around those.
 *
 * Split in two on purpose. `public` is what Laravel is told (a type, a name,
 * whether it is a voice note); `keys` never leave the sidecar — Laravel asks
 * for the bytes and gets the bytes.
 */
export function mediaOf(message, kind) {
	const field = MEDIA_FIELD[kind]
	if (!field || message?.ephemeralMessage || message?.deviceSentMessage?.message?.ephemeralMessage) return null

	const m = unwrap(message)?.[field]
	if (!m?.mediaKey?.length || !mediaUrl(m.directPath)) return null

	const size = asNumber(m.fileLength)
	if (size > MEDIA_MAX_BYTES) return null

	return {
		public: {
			mime: m.mimetype || null,
			...(kind === 'document' ? { fileName: m.fileName || null } : {}),
			...(kind === 'audio' ? { voice: Boolean(m.ptt) } : {}),
			size,
		},
		keys: {
			kind,
			directPath: m.directPath,
			mediaKey: Buffer.from(m.mediaKey),
			fileEncSha256: m.fileEncSha256?.length ? Buffer.from(m.fileEncSha256) : null,
			mime: m.mimetype || null,
		},
	}
}

const bare = jid => String(jid ?? '').split('@')[0].split(':')[0]

export class Capture {
	/**
	 * @param receivedBy () => the session's own number, from the socket that read the message
	 */
	constructor({ store, keys, receivedBy, now = Date.now }) {
		this.store = store
		this.keys = keys
		this.receivedBy = receivedBy
		this.now = now
	}

	// --- State ------------------------------------------------------------------

	triageState() {
		return this.store.get(NS.meta, 'triage') ?? { state: 'none' }
	}

	/**
	 * At pairing: the history about to arrive is held for the seller to
	 * triage. With `history: false` (the organization chose not to import) it
	 * is still held — the list it makes is the one up-front way to keep a
	 * personal chat out — but `submitTriage()` writes none of it.
	 */
	startTriage({ history = true } = {}) {
		if (this.triageState().state === 'none') {
			this.store.set(NS.meta, 'triage', { state: 'pending', startedAt: this.now(), history: history !== false })
		}
	}

	/** Whether the kept chats' history is written; read from the state, never from a caller. */
	importsHistory() {
		return this.triageState().history !== false
	}

	exclusionKey() {
		let key = this.store.get(NS.meta, 'exclusion-key')
		if (!key) {
			key = randomBytes(32)
			this.store.set(NS.meta, 'exclusion-key', key)
		}
		return key
	}

	/** Every spelling of the number, under the session's key: enough to recognize it, not to read it back. */
	exclusionTags(number) {
		const key = this.exclusionKey()
		return variants(number).map(v => createHmac('sha256', key).update(v).digest('hex'))
	}

	isExcluded(number) {
		return number !== null && this.exclusionTags(number).some(tag => this.store.get(NS.excluded, tag))
	}

	// --- The chat a message belongs to ---------------------------------------------

	/** The other party's number (digits) and LID, from what the envelope and the store know. */
	resolve(chat, chatAlt) {
		const lid = isLid(chat) ? bare(chat) : isLid(chatAlt) ? bare(chatAlt) : null
		const pn = !isLid(chat) ? bare(chat) : chatAlt && !isLid(chatAlt) ? bare(chatAlt) : lid ? this.keys.pnFor(lid) : null
		if (pn && lid) this.keys.rememberLid(pn, lid)
		return { number: pn || null, lid }
	}

	chatKey({ number, lid }) {
		return number ?? `lid:${lid}`
	}

	// --- Receiving ----------------------------------------------------------------

	/**
	 * One decrypted message. Returns where it went: 'outbox', 'held' or
	 * 'dropped:<reason>'. Synchronous, inside the receive commit.
	 */
	accept(envelope, message, kind) {
		if (envelope.scope !== 'chat' || envelope.peer) return 'dropped:not_a_chat'

		if (kind === 'revoke' || kind === 'edit') return this.acceptChange(envelope, message, kind)

		// A template is a business's broadcast, never something a customer said:
		// it goes on with no text, only so Laravel can hear the assistant's
		// notice in it as the canary's answer and drop every other one. The
		// pairing history keeps dropping templates (contentOf has no case).
		const text = kind === 'template' ? '' : message ? contentOf(message, kind) : kind === 'view_once' ? contentOf(null, kind) : null
		if (text === null) return `dropped:kind_${kind}`

		this.expireIfDue()
		const chat = this.resolve(envelope.chat, envelope.chatAlt)
		if (this.isExcluded(chat.number)) return 'dropped:excluded'

		// It decrypted after all: nothing to mark. If the marker already went,
		// this row reaches Laravel under the same key and fills it in.
		this.store.set(NS.pending, `${this.chatKey(chat)}:${envelope.id}`, null)

		// The contact's own name, from their messages; ours carry the seller's.
		if (!envelope.fromMe && envelope.pushName && chat.number) this.store.set(NS.pushName, chat.number, envelope.pushName)
		const pushName = (chat.number && this.store.get(NS.pushName, chat.number)) ?? null

		const media = message ? mediaOf(message, kind) : null
		const row = {
			id: envelope.id,
			number: chat.number,
			lid: chat.lid,
			fromMe: envelope.fromMe,
			at: envelope.timestamp * 1000,
			kind,
			text,
			via: envelope.offline ? 'offline' : 'live',
			pushName,
			receivedBy: this.receivedBy(),
			receivedAt: this.now(),
			...(media ? { media: media.public, mediaKeys: media.keys } : {}),
		}

		return this.route(this.applyEarlierRevoke(row, chat), chat)
	}

	/** Where a row goes: the triage's hold while it is open for that chat, the outbox otherwise. */
	route(row, chat) {
		if (this.triageState().state === 'pending' && this.store.get(NS.summary, this.chatKey(chat))) {
			this.store.set(held(this.chatKey(chat)), row.id, row)
			return 'held'
		}

		this.enqueue(row)
		// Laravel cannot make a customer of a chat it has no number for; counted
		// apart, so the hourly line says how often that happens.
		return chat.number ? 'outbox' : 'outbox:no_number'
	}

	/**
	 * A revoke or an edit: a protocol message naming another message by id.
	 * The sidecar passes it on with the target and the sender's `fromMe`;
	 * Laravel applies it only when that sender wrote the original (README.md,
	 * "Deleted for everyone"). A revoke is also remembered, for an original
	 * that arrives after it.
	 */
	acceptChange(envelope, message, kind) {
		const protocol = unwrap(message)?.protocolMessage
		const target = protocol?.key?.id
		if (!target) return `dropped:kind_${kind}`

		let text = ''
		if (kind === 'edit') {
			const edited = protocol.editedMessage
			const editedKind = edited ? kindOf(edited) : null
			text = editedKind ? contentOf(edited, editedKind) : null
			if (text === null) return 'dropped:kind_edit'
		}

		this.expireIfDue()
		const chat = this.resolve(envelope.chat, envelope.chatAlt)
		if (this.isExcluded(chat.number)) return 'dropped:excluded'

		if (kind === 'revoke') {
			this.store.set(NS.revoked, `${this.chatKey(chat)}:${target}`, { fromMe: envelope.fromMe, at: this.now() })
			// A stub of the deleted message has nothing left to say.
			this.store.set(NS.pending, `${this.chatKey(chat)}:${target}`, null)
		}

		const row = {
			id: envelope.id,
			target,
			number: chat.number,
			lid: chat.lid,
			fromMe: envelope.fromMe,
			at: envelope.timestamp * 1000,
			kind,
			text,
			via: envelope.offline ? 'offline' : 'live',
			pushName: null,
			receivedBy: this.receivedBy(),
			receivedAt: this.now(),
		}
		return this.route(row, chat)
	}

	/** An original whose revoke came first lands deleted — when its sender is the revoker. */
	applyEarlierRevoke(row, chat) {
		const revoke = this.store.get(NS.revoked, `${this.chatKey(chat)}:${row.id}`)
		if (!revoke || this.now() - revoke.at > REVOKED_TTL_MS || revoke.fromMe !== row.fromMe) return row

		const { media, mediaKeys, ...rest } = row
		return { ...rest, text: REVOKED_TEXT, revoked: true }
	}

	/**
	 * A 1:1 message that did not decrypt (outside the receive commit: nothing
	 * was committed). Waits as a stub for a retry to succeed; see promoteDue().
	 */
	failed(envelope) {
		if (envelope.scope !== 'chat' || envelope.peer) return 'ignored'

		const chat = this.resolve(envelope.chat, envelope.chatAlt)
		if (this.isExcluded(chat.number)) return 'dropped:excluded'

		const key = `${this.chatKey(chat)}:${envelope.id}`
		if (!this.store.get(NS.pending, key)) {
			this.store.set(NS.pending, key, {
				failedAt: this.now(),
				row: {
					id: envelope.id,
					number: chat.number,
					lid: chat.lid,
					fromMe: envelope.fromMe,
					at: envelope.timestamp * 1000,
					kind: 'undecryptable',
					text: UNDECRYPTABLE_TEXT,
					via: envelope.offline ? 'offline' : 'live',
					pushName: null,
					receivedBy: this.receivedBy(),
				},
			})
		}
		return 'pending'
	}

	/** Stubs past the window become marker rows: the seller sees a message was there. */
	promoteDue() {
		const now = this.now()
		const due = this.store.all(NS.pending).filter(([, stub]) => now - stub.failedAt >= DECRYPT_WINDOW_MS)
		if (!due.length) return 0

		this.store.transaction(() => {
			for (const [key, { row }] of due) {
				this.store.set(NS.pending, key, null)
				this.route({ ...row, receivedAt: now }, { number: row.number, lid: row.lid })
			}
		})
		return due.length
	}

	/**
	 * A row with a file keeps its keys apart, under the row's seq, from the
	 * moment it is queued: the job Laravel dispatches when it writes the row
	 * may ask for the bytes before the drain has acknowledged the row.
	 */
	enqueue({ mediaKeys, ...row }) {
		const seq = (this.store.get(NS.meta, 'outbox-seq') ?? 0) + 1
		this.store.set(NS.meta, 'outbox-seq', seq)
		this.store.set(NS.outbox, seqId(seq), { ...row, seq })
		if (mediaKeys) this.store.set(NS.media, seqId(seq), { ...mediaKeys, storedAt: this.now() })
	}

	// --- The pairing history --------------------------------------------------------

	/** One decoded HistorySync chunk, while the triage is open. Returns how many messages were held. */
	holdHistory(history) {
		if (this.triageState().state !== 'pending') return 0

		return this.store.transaction(() => {
			for (const { pnJid, lidJid } of history.phoneNumberToLidMappings ?? []) {
				if (pnJid && lidJid) this.keys.rememberLid(bare(pnJid), bare(lidJid))
			}
			for (const { id, pushname } of history.pushnames ?? []) {
				if (!id || !pushname) continue
				this.store.set(NS.pushName, bare(id), pushname)
				const summary = this.store.get(NS.summary, bare(id))
				if (summary) this.store.set(NS.summary, bare(id), { ...summary, pushName: pushname })
			}

			let count = 0
			for (const conversation of history.conversations ?? []) {
				if (!isUser(conversation.id)) continue
				const chat = this.resolve(conversation.id, conversation.pnJid || conversation.lidJid)
				if (!chat.number && !chat.lid) continue

				const key = this.chatKey(chat)
				const summary = this.store.get(NS.summary, key) ?? {
					number: chat.number,
					lid: chat.lid,
					pushName: (chat.number && this.store.get(NS.pushName, chat.number)) ?? null,
					lastAt: 0,
					count: 0,
				}

				for (const { message: info } of conversation.messages ?? []) {
					const kind = info?.message ? kindOf(info.message) : null
					const text = kind ? contentOf(info.message, kind) : null
					if (!info?.key?.id || text === null) continue

					const at = asNumber(info.messageTimestamp) * 1000
					if (this.now() - at > HISTORY_MS) continue

					this.store.set(held(key), info.key.id, this.applyEarlierRevoke({
						id: info.key.id,
						number: chat.number,
						lid: chat.lid,
						fromMe: Boolean(info.key.fromMe),
						at,
						kind,
						text,
						via: 'history',
						pushName: (!info.key.fromMe && info.pushName) || null,
						receivedBy: this.receivedBy(),
						receivedAt: this.now(),
					}, chat))
					summary.count++
					summary.lastAt = Math.max(summary.lastAt, at)
					if (!summary.pushName && info.pushName && !info.key.fromMe) summary.pushName = info.pushName
					count++
				}

				if (summary.count > 0) this.store.set(NS.summary, key, summary)
			}
			return count
		})
	}

	/** What the seller is asked about: numbers, push names, recency, counts — never content. */
	triage() {
		this.expireIfDue()
		const state = this.triageState()
		const chats = this.store
			.all(NS.summary)
			.map(([, summary]) => summary)
			.sort((a, b) => b.lastAt - a.lastAt)
			.map(({ number, pushName, lastAt, count }) => ({ number, pushName, lastAt, count }))
		return { ...state, expiresAt: state.startedAt ? state.startedAt + HOLD_MS : null, chats }
	}

	/**
	 * The seller's answer: these numbers are personal. Every other held chat
	 * goes to the outbox with its history, in the order it was said; a chat
	 * with no number cannot become a customer and is dropped.
	 *
	 * In a session paired without history, a kept chat writes only what
	 * arrived while the triage was open; its history is dropped like an
	 * expired hold's. The mode is the one fixed at pairing: no argument here
	 * can turn the history on.
	 */
	submitTriage(excludedNumbers = []) {
		if (this.triageState().state !== 'pending') return { kept: 0, excluded: 0 }
		const withHistory = this.importsHistory()

		return this.store.transaction(() => {
			let kept = 0
			let excluded = 0
			for (const [key, summary] of this.store.all(NS.summary)) {
				const personal = summary.number === null || excludedNumbers.some(number => matches(number, summary.number))
				const entries = this.store.all(held(key))
				const rows = entries.map(([, row]) => row)

				if (personal) {
					if (summary.number) for (const tag of this.exclusionTags(summary.number)) this.store.set(NS.excluded, tag, true)
					excluded++
				} else {
					const written = withHistory ? rows : rows.filter(row => row.via !== 'history')
					for (const row of written.sort((a, b) => a.at - b.at)) this.enqueue({ ...row, pushName: row.pushName ?? summary.pushName ?? null })
					kept++
				}

				for (const [id] of entries) this.store.set(held(key), id, null)
				this.store.set(NS.summary, key, null)
			}

			this.store.set(NS.meta, 'triage', { ...this.triageState(), state: 'done', submittedAt: this.now() })
			return { kept, excluded }
		})
	}

	/** "Pessoal", later: the number is dropped from now on (Laravel deletes what it already wrote). */
	exclude(number) {
		this.store.transaction(() => {
			for (const tag of this.exclusionTags(number)) this.store.set(NS.excluded, tag, true)
		})
	}

	/**
	 * Unsubmitted after 24 hours: the held history goes, and from then on
	 * every chat is written as it arrives. The card says so before it happens.
	 *
	 * Only the history goes. A triaged chat's live and offline messages were
	 * held beside it so that nothing reached the CRM before the seller decided;
	 * with no decision coming, they are what "written as it arrives" means, so
	 * they go to the outbox in the order they were said rather than with the
	 * history they were waiting on.
	 */
	expireIfDue() {
		const state = this.triageState()
		if (state.state !== 'pending' || this.now() - state.startedAt < HOLD_MS) return false

		this.store.transaction(() => {
			for (const [key, summary] of this.store.all(NS.summary)) {
				const entries = this.store.all(held(key))
				const arrived = entries.map(([, row]) => row).filter(row => row.via !== 'history')
				for (const row of arrived.sort((a, b) => a.at - b.at)) this.enqueue({ ...row, pushName: row.pushName ?? summary.pushName ?? null })
				for (const [id] of entries) this.store.set(held(key), id, null)
				this.store.set(NS.summary, key, null)
			}
			this.store.set(NS.meta, 'triage', { ...state, state: 'expired' })
		})
		return true
	}

	// --- The outbox, as Laravel drains it ---------------------------------------------

	outbox(after = 0, limit = 50) {
		this.promoteDue()
		return this.store
			.all(NS.outbox)
			.map(([, row]) => row)
			.filter(row => row.seq > after)
			.sort((a, b) => a.seq - b.seq)
			.slice(0, limit)
	}

	/**
	 * Laravel's answers; a row with an answer is done, and its content goes.
	 * Its file's keys stay only when Laravel said it will fetch the file
	 * (`media: true`), until the fetch is forgotten or the keys expire.
	 */
	ack(results) {
		this.store.transaction(() => {
			for (const { seq, media } of results) {
				this.store.set(NS.outbox, seqId(seq), null)
				if (media !== true) this.store.set(NS.media, seqId(seq), null)
			}
			const now = this.now()
			for (const [ref, keys] of this.store.all(NS.media)) {
				if (now - keys.storedAt > MEDIA_TTL_MS) this.store.set(NS.media, ref, null)
			}
			for (const [key, revoke] of this.store.all(NS.revoked)) {
				if (now - revoke.at > REVOKED_TTL_MS) this.store.set(NS.revoked, key, null)
			}
		})
	}

	// --- Media, as Laravel's jobs fetch it ------------------------------------------

	mediaKeys(ref) {
		const keys = this.store.get(NS.media, seqId(ref))
		return keys && this.now() - keys.storedAt <= MEDIA_TTL_MS ? keys : null
	}

	forgetMedia(ref) {
		this.store.set(NS.media, seqId(ref), null)
	}
}
