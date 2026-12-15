import { mkdtempSync, rmSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { deflateSync } from 'node:zlib'
import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { Message, encode } from '../src/proto.js'
import { Receiver, inflateHistory, kindOf } from '../src/receive.js'
import { Keys } from '../src/signal/keys.js'
import { Store } from '../src/store.js'
import { freshCreds } from '../src/pairing.js'
import { createLogger } from '../src/log.js'
import { randomBytes } from '../src/crypto.js'
import { Sender } from './helpers/sender.js'

const ME = '5520900000001:7@s.whatsapp.net'
const CUSTOMER = '5520900000002@s.whatsapp.net'

/** What WhatsApp encrypts: a Message, padded with 1–16 bytes of the pad length. */
const plaintext = message => {
	const bytes = encode(Message, message)
	const pad = 1 + (randomBytes(1)[0] % 16)
	return Buffer.concat([bytes, Buffer.alloc(pad, pad)])
}

const stanza = (envelope, attrs = {}) => ({
	tag: 'message',
	attrs: { id: randomBytes(8).toString('hex').toUpperCase(), from: CUSTOMER, t: '1700000000', type: 'text', ...attrs },
	content: [{ tag: 'enc', attrs: { v: '2', type: envelope.type }, content: envelope.body }],
})

let dir
let store
let keys
let sent
let events

function receiver(hooks = {}) {
	return new Receiver({
		keys,
		store,
		logger: createLogger({ write: () => {} }),
		send: node => {
			// What was durable at the moment each stanza left.
			sent.push({ node, committed: [...events] })
		},
		onMessage: (envelope, message, kind) => events.push(kind),
		...hooks,
	})
}

/** The bundle our uploaded keys would give a sender. */
function bundle() {
	const creds = keys.creds()
	const node = keys.preKeyUpload(1)
	const key = node.content.find(c => c.tag === 'list').content[0]
	const id = Buffer.from(key.content[0].content).readUIntBE(0, 3)
	return {
		identity: creds.signedIdentityKey.public,
		signedPreKey: { keyId: creds.signedPreKey.keyId, public: creds.signedPreKey.keyPair.public },
		preKey: { keyId: id, public: Buffer.from(key.content[1].content) },
	}
}

beforeEach(() => {
	dir = mkdtempSync(join(tmpdir(), 'linked-receive-'))
	store = new Store(join(dir, 'store'), randomBytes(32))
	keys = new Keys(store)
	keys.saveCreds({ ...freshCreds(), me: { id: ME, lid: null } })
	sent = []
	events = []
})

afterEach(() => {
	store.close()
	rmSync(dir, { recursive: true, force: true })
})

describe('receiving a message', () => {
	it('sends the receipt only after the message is recorded', () => {
		const sender = new Sender(bundle())
		receiver().handle(stanza(sender.encrypt(plaintext({ conversation: 'oi' }))))

		expect(events).toEqual(['text'])
		expect(sent).toHaveLength(1)
		expect(sent[0].node).toMatchObject({ tag: 'receipt', attrs: { type: 'inactive', to: CUSTOMER } })
		expect(sent[0].committed).toEqual(['text'])
	})

	it('sends no receipt when the record cannot be written, so the server delivers it again', () => {
		const sender = new Sender(bundle())
		const message = stanza(sender.encrypt(plaintext({ conversation: 'oi' })))
		const failing = receiver({
			onMessage: () => {
				throw new Error('disk full')
			},
		})

		expect(() => failing.handle(message)).toThrow('disk full')
		expect(sent).toHaveLength(0)

		// The ratchet did not move either: the re-delivery decrypts.
		receiver().handle(message)
		expect(events).toEqual(['text'])
	})

	it('keeps reading a sender that never hears back from us', () => {
		const sender = new Sender(bundle())
		const r = receiver()

		// We never reply, so every message stays wrapped in the prekey envelope.
		r.handle(stanza(sender.encrypt(plaintext({ conversation: 'um' }))))
		r.handle(stanza(sender.encrypt(plaintext({ conversation: 'dois' }))))
		r.handle(stanza(sender.encrypt(plaintext({ conversation: 'três' }))))

		expect(events).toEqual(['text', 'text', 'text'])
	})

	it('reads a sender who moved to a LID, from the session kept under the number', () => {
		const sender = new Sender(bundle())
		const r = receiver()
		r.handle(stanza(sender.encrypt(plaintext({ conversation: 'pelo número' }))))

		r.handle(
			stanza(sender.encrypt(plaintext({ conversation: 'agora com lid' })), { sender_lid: '123456789012345@lid' }),
		)

		expect(events).toEqual(['text', 'text'])
		expect(keys.session('123456789012345.0@lid')).toBeDefined()
		expect(keys.session('5520900000002.0@s.whatsapp.net')).toBeUndefined()
	})

	it('asks again for a message it could not read, and records nothing', () => {
		const sender = new Sender(bundle())
		const failures = []
		const r = receiver({ onFailure: (_, code) => failures.push(code) })
		r.handle(stanza(sender.encrypt(plaintext({ conversation: 'primeira' }))))
		sender.established()
		sent = []

		const envelope = sender.encrypt(plaintext({ conversation: 'x' }))
		envelope.body[envelope.body.length - 1] ^= 0xff
		r.handle(stanza(envelope))

		expect(events).toEqual(['text'])
		expect(failures).toEqual(['bad_mac'])
		// The receipt is the whole answer: no NACK after it, and the reason is a bad MAC.
		expect(sent.map(s => s.node.tag)).toEqual(['receipt'])
		expect(sent[0].node.attrs.type).toBe('retry')
		expect(sent[0].node.content[0].attrs).toMatchObject({ count: '1', error: '7' })
	})

	it('leaves the reason out when it is not one WhatsApp Web reports', () => {
		const r = receiver()
		r.retryReceipt(stanza({ type: 'msg', body: Buffer.alloc(1) }), keys.creds(), 1, undefined)

		expect(Object.hasOwn(sent[0].node.content[0].attrs, 'error')).toBe(false)
	})

	it('asks five times, then refuses every later delivery of the same message', () => {
		// From the second ask on, the receipt carries our signed device identity.
		const account = { details: Buffer.from([1]), accountSignature: Buffer.alloc(64), deviceSignature: Buffer.alloc(64) }
		keys.saveCreds({ ...keys.creds(), account })
		const sender = new Sender(bundle())
		const r = receiver()
		r.handle(stanza(sender.encrypt(plaintext({ conversation: 'primeira' }))))
		sender.established()
		sent = []

		const envelope = sender.encrypt(plaintext({ conversation: 'x' }))
		envelope.body[envelope.body.length - 1] ^= 0xff
		const message = stanza(envelope)
		for (let i = 0; i < 8; i++) r.handle(message)

		expect(sent.map(s => (s.node.tag === 'ack' ? `nack ${s.node.attrs.error}` : `retry ${s.node.content[0].attrs.count}`))).toEqual([
			'retry 1',
			'retry 2',
			'retry 3',
			'retry 4',
			'retry 5',
			'nack 500',
			'nack 500',
			'nack 500',
		])
	})

	it('does not ask again when told the sender has had enough', () => {
		const sender = new Sender(bundle())
		const envelope = sender.encrypt(plaintext({ conversation: 'x' }))
		envelope.body[envelope.body.length - 1] ^= 0xff
		receiver({ onFailure: () => false }).handle(stanza(envelope))

		expect(sent.map(s => s.node.tag)).toEqual(['ack'])
	})

	it('answers a history notification as one only when our own phone sent it', () => {
		const notification = { protocolMessage: { type: 5, historySyncNotification: { syncType: 3 } } }
		const types = () => sent.map(s => s.node.attrs.type)

		receiver().handle(stanza(new Sender(bundle()).encrypt(plaintext(notification))))
		expect(types()).toEqual(['inactive'])

		sent = []
		receiver().handle(stanza(new Sender(bundle()).encrypt(plaintext(notification)), { from: '5520900000001@s.whatsapp.net' }))
		expect(types()).toEqual(['sender', 'hist_sync'])
	})

	it('acknowledges a message from our own phone with a sender receipt', () => {
		const sender = new Sender(bundle())
		receiver().handle(
			stanza(sender.encrypt(plaintext({ deviceSentMessage: { destinationJid: CUSTOMER, message: { conversation: 'eu' } } })), {
				from: '5520900000001@s.whatsapp.net',
				recipient: CUSTOMER,
			}),
		)

		expect(events).toEqual(['text'])
		// To the phone that sent it, in a chat addressed by number as much as by LID.
		expect(sent[0].node.attrs).toMatchObject({ type: 'sender', recipient: CUSTOMER, to: '5520900000001@s.whatsapp.net' })
	})

	it('takes delivery of group content it does not read', () => {
		receiver().handle({
			tag: 'message',
			attrs: { id: 'G1', from: '120363000000000000@g.us', participant: CUSTOMER, t: '1700000000' },
			content: [{ tag: 'enc', attrs: { v: '2', type: 'skmsg' }, content: Buffer.from([1, 2, 3]) }],
		})

		expect(events).toEqual(['group_content'])
		expect(sent[0].node.attrs).toMatchObject({ type: 'inactive', to: '120363000000000000@g.us', participant: CUSTOMER })
	})
})

describe('a contact’s status', () => {
	const AUTHOR = '200000000000001@lid'
	const status = content => ({
		tag: 'status',
		attrs: { id: 'ST1', from: 'status@broadcast', participant: AUTHOR, type: 'media', t: '1700000000' },
		content,
	})

	it('takes delivery of an encrypted one, with a receipt marked as a status’s', () => {
		receiver().handle(status([{ tag: 'enc', attrs: { v: '2', type: 'skmsg' }, content: Buffer.from([1, 2, 3]) }]))

		expect(sent.map(s => s.node)).toEqual([
			{ tag: 'receipt', attrs: { id: 'ST1', type: 'inactive', to: 'status@broadcast', participant: AUTHOR, class: 'status' } },
		])
	})

	it('takes delivery of a plaintext one too', () => {
		receiver().handle(status([{ tag: 'plaintext', attrs: {}, content: encode(Message, { conversation: 'oi' }) }]))

		expect(sent.map(s => s.node.tag)).toEqual(['receipt'])
		expect(sent[0].node.attrs.class).toBe('status')
	})

	it('acknowledges one with nothing in it, as a status and not as a message', () => {
		receiver().handle(status([]))

		expect(sent.map(s => s.node)).toEqual([
			{ tag: 'ack', attrs: { id: 'ST1', to: 'status@broadcast', class: 'status', participant: AUTHOR, type: 'media' } },
		])
	})
})

describe('a history payload', () => {
	it('inflates, up to a limit', () => {
		const payload = deflateSync(Buffer.alloc(100_000))
		expect(inflateHistory(payload)).toHaveLength(100_000)
		expect(() => inflateHistory(payload, 50_000)).toThrow()
	})
})

describe('the kind of a message', () => {
	it.each([
		[{ conversation: 'oi' }, 'text'],
		[{ extendedTextMessage: { text: 'oi' } }, 'text'],
		[{ imageMessage: { caption: 'foto' } }, 'image'],
		[{ audioMessage: { seconds: 3 } }, 'audio'],
		[{ ephemeralMessage: { message: { documentMessage: { fileName: 'proposta.pdf' } } } }, 'document'],
		[{ protocolMessage: { type: 0 } }, 'revoke'],
		[{ protocolMessage: { type: 14 } }, 'edit'],
		[{ protocolMessage: {} }, 'protocol'],
		[{ reactionMessage: Buffer.from([1]) }, 'reaction'],
		// A business's template, in each shape one arrives in.
		[{ templateMessage: Buffer.from([1]) }, 'template'],
		[{ interactiveMessage: Buffer.from([1]) }, 'template'],
		[{ buttonsMessage: Buffer.from([1]) }, 'template'],
		[{ highlyStructuredMessage: Buffer.from([1]) }, 'template'],
		[{ messageContextInfo: Buffer.from([1]), templateMessage: Buffer.from([1]) }, 'template'],
	])('%o is %s', (message, kind) => {
		expect(kindOf(Message.decode(encode(Message, message)))).toBe(kind)
	})
})
