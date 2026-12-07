import { mkdtempSync, rmSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { randomBytes } from '../src/crypto.js'
import { Message, encode, decode } from '../src/proto.js'
import { kindOf } from '../src/receive.js'
import { Capture, MEDIA_MAX_BYTES, REVOKED_TEXT, UNDECRYPTABLE_TEXT, contentOf, mediaOf } from '../src/service/capture.js'
import { Keys } from '../src/signal/keys.js'
import { Store } from '../src/store.js'

const CUSTOMER = '5520987654321'
const FAMILY = '5520912345678'
const DAY = 24 * 60 * 60_000

let dir
let store
let capture
let clock

beforeEach(() => {
	dir = mkdtempSync(join(tmpdir(), 'linked-capture-'))
	store = new Store(join(dir, 'store'), randomBytes(32))
	clock = 1_800_000_000_000
	capture = new Capture({ store, keys: new Keys(store), receivedBy: () => '5520900000001', now: () => clock })
})

afterEach(() => {
	store.close()
	rmSync(dir, { recursive: true, force: true })
})

const msg = object => decode(Message, encode(Message, object))

/** A message as the receiver hands it over, from `number` unless `fromMe`. */
function live(number, text, { id = randomBytes(6).toString('hex'), fromMe = false, chat = `${number}@s.whatsapp.net`, chatAlt } = {}) {
	const message = msg({ conversation: text })
	return [{ id, scope: 'chat', chat, chatAlt, fromMe, peer: false, offline: false, timestamp: 1_799_999_000 }, message, kindOf(message)]
}

/** The shape of a decoded HistorySync chunk, for the numbers given. */
function history(chats, { pushnames = [], mappings = [] } = {}) {
	return {
		conversations: chats.map(([number, texts, extra = {}]) => ({
			id: `${number}@s.whatsapp.net`,
			...extra,
			messages: texts.map((text, i) => ({
				message: { key: { id: `${number}-${i}`, fromMe: false }, message: msg({ conversation: text }), messageTimestamp: 1_799_000_000 + i },
			})),
		})),
		pushnames,
		phoneNumberToLidMappings: mappings,
	}
}

describe('capturing messages', () => {
	it('writes a chat that starts after pairing to the outbox, stamped by the socket', () => {
		expect(capture.accept(...live(CUSTOMER, 'quanto custa?'))).toBe('outbox')

		const [row] = capture.outbox()
		expect(row).toMatchObject({ seq: 1, number: CUSTOMER, text: 'quanto custa?', kind: 'text', via: 'live', receivedBy: '5520900000001', fromMe: false })
	})

	it('drops what is not a 1:1 chat or has nothing to say', () => {
		const [envelope, message, kind] = live(CUSTOMER, 'oi')
		expect(capture.accept({ ...envelope, scope: 'group' }, message, kind)).toBe('dropped:not_a_chat')
		expect(capture.accept({ ...envelope, peer: true }, message, kind)).toBe('dropped:not_a_chat')
		const reaction = msg({ reactionMessage: Buffer.from([1]) })
		expect(capture.accept(envelope, reaction, kindOf(reaction))).toBe('dropped:kind_reaction')
		expect(capture.outbox()).toEqual([])
	})

	it('passes a live template on with no words, so Laravel can hear the canary in it', () => {
		const [envelope] = live(CUSTOMER, 'oi')
		const template = msg({ templateMessage: Buffer.from('Bom dia! Sua agenda de hoje') })
		expect(capture.accept(envelope, template, kindOf(template))).toBe('outbox')

		const [row] = capture.outbox()
		expect(row).toMatchObject({ number: CUSTOMER, kind: 'template', text: '', via: 'live' })
		expect(JSON.stringify(row)).not.toMatch(/agenda/)
	})

	it('keeps templates out of the pairing history', () => {
		const old = history([[CUSTOMER, ['oi']]])
		old.conversations[0].messages.push({
			message: { key: { id: 'T1', fromMe: false }, message: msg({ templateMessage: Buffer.from([1]) }), messageTimestamp: 1_799_000_009 },
		})
		capture.startTriage()
		capture.holdHistory(old)

		expect(capture.triage().chats.map(c => [c.number, c.count])).toEqual([[CUSTOMER, 1]])
	})

	it('reads non-text the way the webhook does: the caption, the file name, or a marker', () => {
		expect(contentOf(msg({ imageMessage: { caption: 'a planta' } }), 'image')).toBe('a planta')
		expect(contentOf(msg({ imageMessage: { mimetype: 'image/jpeg' } }), 'image')).toBe('[imagem]')
		expect(contentOf(msg({ documentMessage: { fileName: 'proposta.pdf', caption: 'segue' } }), 'document')).toBe('proposta.pdf — segue')
		expect(contentOf(msg({ audioMessage: { seconds: 4 } }), 'audio')).toBe('[áudio]')
	})

	it('resolves a LID chat to its number from what the envelope carried', () => {
		capture.accept(...live(null, 'oi', { chat: '123456789012345@lid', chatAlt: `${CUSTOMER}@s.whatsapp.net` }))
		capture.accept(...live(null, 'de novo', { chat: '123456789012345@lid' }))

		expect(capture.outbox().map(r => r.number)).toEqual([CUSTOMER, CUSTOMER])
	})

	it('sends a LID nobody resolved as such, rather than guessing', () => {
		capture.accept(...live(null, 'oi', { chat: '999999999999999@lid' }))
		expect(capture.outbox()[0]).toMatchObject({ number: null, lid: '999999999999999' })
	})

	it('forgets a row once Laravel has answered for it', () => {
		capture.accept(...live(CUSTOMER, 'um'))
		capture.accept(...live(CUSTOMER, 'dois'))
		capture.ack([{ seq: 1, state: 'created' }])
		expect(capture.outbox().map(r => r.text)).toEqual(['dois'])
	})
})

describe('the pairing triage', () => {
	beforeEach(() => {
		capture.startTriage()
		capture.holdHistory(
			history([
				[CUSTOMER, ['bom dia', 'tem orçamento?']],
				[FAMILY, ['mãe aqui']],
			], { pushnames: [{ id: `${FAMILY}@s.whatsapp.net`, pushname: 'Mãe' }] }),
		)
	})

	it('holds the history and lists it without a word of content', () => {
		const triage = capture.triage()

		expect(triage.state).toBe('pending')
		expect(triage.chats.map(c => [c.number, c.count])).toEqual(expect.arrayContaining([[CUSTOMER, 2], [FAMILY, 1]]))
		expect(triage.chats.find(c => c.number === FAMILY).pushName).toBe('Mãe')
		expect(JSON.stringify(triage)).not.toMatch(/bom dia|orçamento|mãe aqui/)
		expect(capture.outbox()).toEqual([])
	})

	it('keeps a triaged chat’s live messages with its history until the seller decides', () => {
		expect(capture.accept(...live(FAMILY, 'chegou?'))).toBe('held')
		// A chat the history did not bring is new, and is written at once.
		expect(capture.accept(...live('5520900000002', 'oi, vi o anúncio'))).toBe('outbox')
	})

	it('writes the kept chats in the order they were said, and never the personal one', () => {
		capture.accept(...live(FAMILY, 'chegou?'))
		capture.accept(...live(CUSTOMER, 'e aí?'))

		expect(capture.submitTriage([FAMILY])).toEqual({ kept: 1, excluded: 1 })

		const rows = capture.outbox()
		expect(rows.map(r => r.text)).toEqual(['bom dia', 'tem orçamento?', 'e aí?'])
		expect(rows.map(r => r.via)).toEqual(['history', 'history', 'live'])
		expect(capture.triage().chats).toEqual([])
	})

	it('drops an excluded number from then on, under either spelling', () => {
		capture.submitTriage([FAMILY])

		// The same line without the mobile ninth digit.
		expect(capture.accept(...live('552012345678', 'tá aí?'))).toBe('dropped:excluded')
		expect(capture.accept(...live(FAMILY, 'oi'))).toBe('dropped:excluded')
	})

	it('lets the hold go after a day, and writes every chat from then on', () => {
		clock += DAY + 1

		expect(capture.triage()).toMatchObject({ state: 'expired', chats: [] })
		expect(capture.accept(...live(FAMILY, 'oi'))).toBe('outbox')
		expect(capture.submitTriage([FAMILY])).toEqual({ kept: 0, excluded: 0 })
	})

	it('drops only the history when the hold lets go, and writes what arrived while it was open', () => {
		capture.accept(...live(CUSTOMER, 'e aí?'))
		const [envelope, message, kind] = live(FAMILY, 'chegou?')
		expect(capture.accept({ ...envelope, offline: true }, message, kind)).toBe('held')

		clock += DAY + 1

		expect(capture.triage()).toMatchObject({ state: 'expired', chats: [] })
		const rows = capture.outbox()
		// Each chat in its own order; across chats the order carries nothing.
		expect(rows.map(r => [r.text, r.via])).toEqual(expect.arrayContaining([['e aí?', 'live'], ['chegou?', 'offline']]))
		expect(rows).toHaveLength(2)
		expect(JSON.stringify(rows)).not.toMatch(/bom dia|orçamento|mãe aqui/)
	})

	it('excludes later too, when a customer turns out to be personal', () => {
		capture.submitTriage([])
		capture.exclude(CUSTOMER)
		expect(capture.accept(...live(CUSTOMER, 'oi'))).toBe('dropped:excluded')
	})
})

describe('the pairing triage, without history', () => {
	beforeEach(() => {
		// The organization chose not to import: the mode is fixed at pairing.
		capture.startTriage({ history: false })
		capture.holdHistory(history([
			[CUSTOMER, ['bom dia', 'tem orçamento?']],
			[FAMILY, ['mãe aqui']],
		]))
	})

	it('still lists the chats, so a personal one can be kept out up front', () => {
		const triage = capture.triage()

		expect(triage).toMatchObject({ state: 'pending', history: false })
		expect(triage.chats.map(c => c.number)).toEqual(expect.arrayContaining([CUSTOMER, FAMILY]))
	})

	it('writes what arrived while it was open and none of the history', () => {
		capture.accept(...live(CUSTOMER, 'e aí?'))
		capture.accept(...live(FAMILY, 'chegou?'))

		expect(capture.submitTriage([FAMILY])).toEqual({ kept: 1, excluded: 1 })

		const rows = capture.outbox()
		expect(rows.map(r => [r.text, r.via])).toEqual([['e aí?', 'live']])
		expect(capture.accept(...live(FAMILY, 'oi'))).toBe('dropped:excluded')
	})

	it('cannot be turned back on once paired', () => {
		capture.startTriage({ history: true })

		expect(capture.importsHistory()).toBe(false)
		capture.submitTriage([])
		expect(capture.outbox().filter(r => r.via === 'history')).toEqual([])
	})
})

describe('media', () => {
	const KEY = Buffer.alloc(32, 7)
	const photo = (extra = {}) => ({ imageMessage: { mimetype: 'image/jpeg', mediaKey: KEY, directPath: '/v/t62/abc', fileEncSha256: Buffer.alloc(32, 1), fileLength: 2048, ...extra } })

	function withMessage(object, { wrap } = {}) {
		const [envelope] = live(CUSTOMER, '')
		const message = msg(wrap ? { [wrap]: { message: object } } : object)
		return [envelope, message, kindOf(message)]
	}

	it('tells Laravel what the file is and keeps the keys to itself', () => {
		capture.accept(...withMessage(photo()))

		const [row] = capture.outbox()
		expect(row.media).toEqual({ mime: 'image/jpeg', size: 2048 })
		expect(JSON.stringify(row)).not.toContain(KEY.toString('base64'))
		expect(row).not.toHaveProperty('mediaKeys')
		expect(capture.mediaKeys(row.seq)).toMatchObject({ kind: 'image', directPath: '/v/t62/abc' })
		expect(capture.mediaKeys(row.seq).mediaKey.equals(KEY)).toBe(true)
	})

	it('says which audio is a voice note and which document is which', () => {
		expect(mediaOf(msg({ audioMessage: { mimetype: 'audio/ogg; codecs=opus', ptt: true, mediaKey: KEY, directPath: '/a' } }), 'audio').public).toMatchObject({ voice: true })
		expect(mediaOf(msg({ documentMessage: { fileName: 'proposta.pdf', mediaKey: KEY, directPath: '/d' } }), 'document').public).toMatchObject({ fileName: 'proposta.pdf' })
	})

	it('fetches nothing for a video, a file over the cap, a disappearing chat, or a message with no keys', () => {
		expect(mediaOf(msg({ videoMessage: { mediaKey: KEY, directPath: '/v' } }), 'video')).toBeNull()
		expect(mediaOf(msg(photo({ directPath: '@evil.example/x' })), 'image')).toBeNull()
		expect(mediaOf(msg(photo({ fileLength: MEDIA_MAX_BYTES + 1 })), 'image')).toBeNull()
		expect(mediaOf(msg({ ephemeralMessage: { message: photo() } }), 'image')).toBeNull()
		expect(mediaOf(msg({ imageMessage: { mimetype: 'image/jpeg' } }), 'image')).toBeNull()

		// The row is still written, as a marker.
		capture.accept(...withMessage(photo(), { wrap: 'ephemeralMessage' }))
		expect(capture.outbox()[0]).toMatchObject({ text: '[imagem]' })
		expect(capture.outbox()[0]).not.toHaveProperty('media')
	})

	it('keeps the keys only when Laravel says it will fetch the file', () => {
		capture.accept(...withMessage(photo()))
		capture.accept(...withMessage(photo()))
		const [kept, skipped] = capture.outbox()

		capture.ack([{ seq: kept.seq, state: 'created', media: true }, { seq: skipped.seq, state: 'skipped:reserved' }])

		expect(capture.outbox()).toEqual([])
		expect(capture.mediaKeys(kept.seq)).not.toBeNull()
		expect(capture.mediaKeys(skipped.seq)).toBeNull()

		capture.forgetMedia(kept.seq)
		expect(capture.mediaKeys(kept.seq)).toBeNull()
	})

	it('lets keys nobody came for go after three days', () => {
		capture.accept(...withMessage(photo()))
		const [row] = capture.outbox()
		capture.ack([{ seq: row.seq, state: 'created', media: true }])

		clock += 3 * DAY + 1
		expect(capture.mediaKeys(row.seq)).toBeNull()
		capture.ack([])
		expect(store.all('media')).toEqual([])
	})

	it('carries a live file through the triage hold, and none for the history', () => {
		capture.startTriage()
		capture.holdHistory(history([[CUSTOMER, ['oi']]]))
		capture.accept(...withMessage(photo()))
		capture.submitTriage([])

		const rows = capture.outbox()
		expect(rows.map(r => r.via)).toEqual(['history', 'live'])
		expect(rows[0]).not.toHaveProperty('media')
		expect(capture.mediaKeys(rows[1].seq)).not.toBeNull()
	})
})

describe('names and how far back', () => {
	it('names a chat by what the contact calls themselves, never by the seller’s own name', () => {
		const [envelope, message, kind] = live(CUSTOMER, 'oi')
		capture.accept({ ...envelope, pushName: 'Carlos Obra' }, message, kind)
		const [mine, m2, k2] = live(CUSTOMER, 'tudo bem?', { fromMe: true })
		capture.accept({ ...mine, pushName: 'Vendedor' }, m2, k2)

		expect(capture.outbox().map(r => r.pushName)).toEqual(['Carlos Obra', 'Carlos Obra'])
	})

	it('gives every kept history row the chat’s name', () => {
		capture.startTriage()
		capture.holdHistory(history([[CUSTOMER, ['oi', 'tem orçamento?']]], { pushnames: [{ id: `${CUSTOMER}@s.whatsapp.net`, pushname: 'Carlos Obra' }] }))
		capture.submitTriage([])

		expect(capture.outbox().map(r => r.pushName)).toEqual(['Carlos Obra', 'Carlos Obra'])
	})

	it('neither offers nor writes history older than six months', () => {
		const old = history([[FAMILY, ['feliz ano novo']]])
		old.conversations[0].messages[0].message.messageTimestamp = Math.floor(clock / 1000) - 181 * 24 * 60 * 60

		capture.startTriage()
		capture.holdHistory(old)
		capture.holdHistory(history([[CUSTOMER, ['oi']]]))

		expect(capture.triage().chats.map(c => c.number)).toEqual([CUSTOMER])
		capture.submitTriage([])
		expect(capture.outbox().map(r => r.number)).toEqual([CUSTOMER])
	})

	it('says when a chat reached the outbox with no number to make a customer of', () => {
		expect(capture.accept(...live('123456789012345', 'oi', { chat: '123456789012345@lid' }))).toBe('outbox:no_number')
	})
})

describe('messages that did not decrypt', () => {
	const MINUTE = 60_000

	it('marks one after ten minutes, so the seller knows it was there', () => {
		const [envelope] = live(CUSTOMER, '', { id: 'BAD1' })
		expect(capture.failed(envelope)).toBe('pending')
		capture.failed(envelope) // a retry that failed again: still one stub

		clock += 9 * MINUTE
		expect(capture.outbox()).toEqual([])

		clock += 2 * MINUTE
		const rows = capture.outbox()
		expect(rows).toHaveLength(1)
		expect(rows[0]).toMatchObject({ id: 'BAD1', kind: 'undecryptable', text: UNDECRYPTABLE_TEXT, number: CUSTOMER })
	})

	it('marks nothing when a retry decrypts it in time', () => {
		const [envelope] = live(CUSTOMER, '', { id: 'BAD2' })
		capture.failed(envelope)
		capture.accept(...live(CUSTOMER, 'agora foi', { id: 'BAD2' }))

		clock += 11 * MINUTE
		expect(capture.outbox().map(r => r.kind)).toEqual(['text'])
	})

	it('ignores group and peer failures', () => {
		const [envelope] = live(CUSTOMER, '')
		expect(capture.failed({ ...envelope, scope: 'group' })).toBe('ignored')
		expect(capture.failed({ ...envelope, peer: true })).toBe('ignored')
	})
})

describe('deletes and edits', () => {
	const protocol = (object) => msg({ protocolMessage: object })
	const change = (number, object, kind, { fromMe = false } = {}) => {
		const [envelope] = live(number, '', { fromMe })
		return [envelope, protocol(object), kind]
	}

	it('passes a delete on with its target and who sent it', () => {
		expect(capture.accept(...change(CUSTOMER, { type: 0, key: { id: 'ORIG1' } }, 'revoke'))).toBe('outbox')
		expect(capture.outbox()[0]).toMatchObject({ kind: 'revoke', target: 'ORIG1', fromMe: false, number: CUSTOMER })
	})

	it('passes an edit on with the new words', () => {
		capture.accept(...change(CUSTOMER, { type: 14, key: { id: 'ORIG2' }, editedMessage: { conversation: 'quinta, não sexta' } }, 'edit', { fromMe: true }))
		expect(capture.outbox()[0]).toMatchObject({ kind: 'edit', target: 'ORIG2', text: 'quinta, não sexta', fromMe: true })
	})

	it('lands an original already deleted when its sender deleted it first', () => {
		capture.accept(...change(CUSTOMER, { type: 0, key: { id: 'LATE1' } }, 'revoke'))
		capture.accept(...live(CUSTOMER, 'segredo', { id: 'LATE1' }))
		expect(capture.outbox().at(-1)).toMatchObject({ id: 'LATE1', text: REVOKED_TEXT, revoked: true })
	})

	it('does not let somebody else delete it first', () => {
		capture.accept(...change(CUSTOMER, { type: 0, key: { id: 'LATE2' } }, 'revoke', { fromMe: true }))
		capture.accept(...live(CUSTOMER, 'fica', { id: 'LATE2' }))
		expect(capture.outbox().at(-1)).toMatchObject({ id: 'LATE2', text: 'fica' })
	})
})
