import { mkdtempSync, rmSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { LinkedDeviceClient } from '../src/client.js'
import { Keys } from '../src/signal/keys.js'
import { Store } from '../src/store.js'
import { companionHello, freshCreds, wrapCompanionEphemeral } from '../src/pairing.js'
import { createLogger } from '../src/log.js'
import { curve, randomBytes } from '../src/crypto.js'
import { phoneVouchesFor } from './helpers/pairing.js'

let dir
let store
let keys

beforeEach(() => {
	dir = mkdtempSync(join(tmpdir(), 'linked-client-'))
	store = new Store(join(dir, 'store'), randomBytes(32))
	keys = new Keys(store)
	keys.saveCreds(freshCreds())
})

afterEach(() => {
	vi.useRealTimers()
	store.close()
	rmSync(dir, { recursive: true, force: true })
})

describe('pairing by QR', () => {
	it('rotates references at their expiry and ends when no reference is left', async () => {
		vi.useFakeTimers()
		const c = client()
		c.pairWith = null
		c.showQr = true
		const shown = []
		c.on('qr', (qr, expiresAt) => shown.push({ qr, expiresAt }))
		const node = pairDevice('qr')
		node.content[0].content = ['first-ref', 'second-ref'].map(ref => ({ tag: 'ref', attrs: {}, content: Buffer.from(ref) }))
		const now = Date.now()
		await c.onPairDevice(node)
		expect(shown[0].qr).toContain('first-ref,')
		expect(shown[0].expiresAt).toBe(now + 60_000)
		await vi.advanceTimersByTimeAsync(60_000)
		expect(shown[1].qr).toContain('second-ref,')
		expect(shown[1].expiresAt).toBe(now + 80_000)
		await vi.advanceTimersByTimeAsync(20_000)
		expect(c.closed).toBe(true)
	})

	describe('when the server retires the registration secret', () => {
		const refresh = child => ({ tag: 'notification', attrs: { id: 'r1', type: 'companion_reg_refresh', from: 's.whatsapp.net' }, content: [{ tag: child, attrs: {} }] })

		const showing = async () => {
			vi.useFakeTimers()
			const c = client()
			c.pairWith = null
			c.showQr = true
			c.receiver = { ack: () => {} }
			const shown = []
			c.on('qr', (qr, expiresAt) => shown.push({ qr, expiresAt }))
			const node = pairDevice('qr')
			node.content[0].content = ['first-ref', 'second-ref'].map(ref => ({ tag: 'ref', attrs: {}, content: Buffer.from(ref) }))
			await c.onPairDevice(node)
			return { c, shown }
		}

		it.each(['companion_reg_refresh', 'pair-device-rotate-qr'])('shows the same ref again under a new secret (%s)', async child => {
			const { c, shown } = await showing()
			const before = Buffer.from(keys.creds().advSecretKey)

			c.onNotification(refresh(child))

			const after = Buffer.from(keys.creds().advSecretKey)
			expect(after).not.toEqual(before)
			expect(shown).toHaveLength(2)
			expect(shown[1].qr).toBe(`first-ref,${shown[1].qr.split(',').slice(1, 3).join(',')},${after.toString('base64')}`)
			expect(shown[1].expiresAt).toBe(shown[0].expiresAt)

			// And the phone that scans it is accepted under the new secret.
			c.onPairSuccess(phoneVouchesFor(keys.creds(), { hmacKey: after }))
			expect(keys.creds().me).not.toBeNull()
		})

		it('leaves the secret alone for a child it does not know, or once the phone pairs by code', async () => {
			const { c, shown } = await showing()
			const before = Buffer.from(keys.creds().advSecretKey)

			c.onNotification(refresh('something_else'))
			c.codePairingStarted = true
			c.onNotification(refresh('companion_reg_refresh'))

			expect(Buffer.from(keys.creds().advSecretKey)).toEqual(before)
			expect(shown).toHaveLength(1)
		})
	})

	it.each(['5520900000001', '552000000001'])('accepts the verified handset %s, including its ninth-digit variant', expectedPhone => {
		const c = client()
		c.pairWith = null
		c.showQr = true
		c.expectedPhone = expectedPhone
		const events = []
		c.on('paired', value => events.push(value))
		c.onPairSuccess(phoneVouchesFor(keys.creds()))
		expect(keys.creds().me.id).toBe('5520900000001:7@s.whatsapp.net')
		expect(events).toHaveLength(1)
		expect(c.sent.at(-1).content[0].tag).toBe('pair-device-sign')
	})

	it('rejects another handset before storing credentials, emitting paired or countersigning', () => {
		const c = client()
		c.pairWith = null
		c.showQr = true
		c.expectedPhone = '5520900000002'
		const refused = []
		const paired = []
		c.on('pairing-refused', value => refused.push(value))
		c.on('paired', value => paired.push(value))
		c.onPairSuccess(phoneVouchesFor(keys.creds()))
		expect(refused).toEqual([{ reason: 'phone_mismatch' }])
		expect(paired).toEqual([])
		expect(keys.creds().me).toBeNull()
		expect(keys.creds().account).toBeNull()
		expect(c.sent).toEqual([])
		expect(c.closed).toBe(true)
	})
})

const pairDevice = id => ({ tag: 'iq', attrs: { id, type: 'set', xmlns: 'md' }, content: [{ tag: 'pair-device', attrs: {}, content: [] }] })

/** A client whose wire is a list, and whose hellos are answered when the test says. */
function client() {
	const c = new LinkedDeviceClient({
		keys,
		store,
		logger: createLogger({ write: () => {} }),
		config: { browser: ['Mac OS', 'Chrome', '14.4.1'], version: [2, 3000, 1] },
		pairWith: '5520900000001',
	})
	c.sent = []
	c.hellos = []
	c.send = node => c.sent.push(node)
	c.query = () => new Promise(resolve => c.hellos.push(resolve))
	return c
}

describe('pairing by code', () => {
	it('withdraws the QR when the phone starts the code handshake and accepts the new secret', async () => {
		vi.useFakeTimers()
		const c = client()
		c.showQr = true
		c.receiver = { ack: () => {} }
		const shown = []
		c.on('qr', qr => shown.push(qr))
		const node = pairDevice('both')
		node.content[0].content = ['first-ref', 'second-ref'].map(ref => ({ tag: 'ref', attrs: {}, content: Buffer.from(ref) }))
		const pending = c.onPairDevice(node)
		c.hellos[0]()
		await pending
		const originalSecret = Buffer.from(keys.creds().advSecretKey)
		const primary = curve.generateKeyPair()
		const notification = {
			tag: 'notification', attrs: { type: 'link_code_companion_reg' }, content: [{
				tag: 'link_code_companion_reg', attrs: { stage: 'primary_hello' }, content: [
					{ tag: 'link_code_pairing_ref', attrs: {}, content: Buffer.from('code-ref') },
					{ tag: 'primary_identity_pub', attrs: {}, content: curve.generateKeyPair().public },
					{ tag: 'link_code_pairing_wrapped_primary_ephemeral_pub', attrs: {}, content: wrapCompanionEphemeral({ ...keys.creds(), pairingEphemeralKeyPair: primary }) },
				],
			}],
		}
		c.onNotification(notification)
		expect(shown.at(-1)).toBeNull()
		expect(Buffer.from(keys.creds().advSecretKey)).not.toEqual(originalSecret)
		await vi.advanceTimersByTimeAsync(60_000)
		expect(shown).toHaveLength(2)
		c.onPairSuccess(phoneVouchesFor(keys.creds()))
		expect(keys.creds().me).not.toBeNull()
	})
	it('acts only on the phone’s answer to the code, not on another stage of the exchange', async () => {
		const c = client()
		c.receiver = { ack: () => {} }
		const pending = c.onPairDevice(pairDevice('code'))
		c.hellos[0]()
		await pending
		const secret = Buffer.from(keys.creds().advSecretKey)

		c.onNotification({ tag: 'notification', attrs: { type: 'link_code_companion_reg' }, content: [{ tag: 'link_code_companion_reg', attrs: { stage: 'refresh_code' } }] })

		expect(Buffer.from(keys.creds().advSecretKey)).toEqual(secret)
		expect(c.codePairingStarted).toBeFalsy()
	})

	it('sends the pairing nonce as one zero byte', () => {
		const hello = companionHello({ ...keys.creds(), pairingCode: 'ABCD2345' }, '5520900000001', ['Mac OS', 'Chrome', '14.4.1'])
		const nonce = hello.content[0].content.find(n => n.tag === 'link_code_pairing_nonce')
		expect(nonce.content).toEqual(Buffer.alloc(1))
	})

	it('offers both on one socket and allows QR success while the code request is still pending', async () => {
		vi.useFakeTimers()
		const c = client()
		c.showQr = true
		const shown = []
		const codes = []
		c.on('qr', qr => shown.push(qr))
		c.on('pairing-code', code => codes.push(code))
		const node = pairDevice('both')
		node.content[0].content = [{ tag: 'ref', attrs: {}, content: Buffer.from('both-ref') }]
		const pending = c.onPairDevice(node)
		expect(shown[0]).toMatch(/^both-ref,/)
		const qrSecret = Buffer.from(shown[0].split(',')[3], 'base64')
		c.onPairSuccess(phoneVouchesFor(keys.creds(), { hmacKey: qrSecret }))
		c.hellos[0]()
		await pending
		expect(keys.creds().me).not.toBeNull()
		expect(codes).toEqual([])
		await vi.advanceTimersByTimeAsync(60_000)
		expect(shown).toHaveLength(1)
	})

	it('keeps a shown code available after the QR references run out', async () => {
		vi.useFakeTimers()
		const c = client()
		c.showQr = true
		const shown = []
		const codes = []
		c.on('qr', qr => shown.push(qr))
		c.on('pairing-code', code => codes.push(code))
		const node = pairDevice('both')
		node.content[0].content = [{ tag: 'ref', attrs: {}, content: Buffer.from('both-ref') }]
		const pending = c.onPairDevice(node)
		c.hellos[0]()
		await pending
		expect(codes).toHaveLength(1)
		await vi.advanceTimersByTimeAsync(60_000)
		expect(shown.at(-1)).toBeNull()
		expect(c.closed).toBe(false)
		expect(keys.creds().pairingCode).toBe(codes[0])
	})

	it('keeps QR pairing available when the code request is refused', async () => {
		vi.useFakeTimers()
		const c = client()
		c.showQr = true
		c.query = async () => { throw new Error('bad-request') }
		const node = pairDevice('both')
		node.content[0].content = [{ tag: 'ref', attrs: {}, content: Buffer.from('both-ref') }]
		const shown = []
		c.on('qr', qr => shown.push(qr))
		await c.onPairDevice(node)
		expect(shown[0]).toMatch(/^both-ref,/)
		expect(c.closed).toBe(false)
		c.onPairSuccess(phoneVouchesFor(keys.creds()))
		expect(keys.creds().me).not.toBeNull()
	})
	it('shows the code that is stored, when the server asks twice and answers out of order', async () => {
		const c = client()
		const shown = []
		c.on('pairing-code', code => shown.push(code))

		const first = c.onPairDevice(pairDevice('a'))
		const firstCode = keys.creds().pairingCode
		const second = c.onPairDevice(pairDevice('b'))
		const secondCode = keys.creds().pairingCode
		expect(secondCode).not.toBe(firstCode)

		// The first hello is answered last-but-one: its code is no longer stored.
		c.hellos[0]()
		await first
		expect(shown).toEqual([])

		c.hellos[1]()
		await second
		expect(shown).toEqual([secondCode])
	})

	it('never replaces a code the phone already shows', async () => {
		const c = client()
		const shown = []
		c.on('pairing-code', code => shown.push(code))

		const first = c.onPairDevice(pairDevice('a'))
		c.hellos[0]()
		await first
		const code = keys.creds().pairingCode

		await c.onPairDevice(pairDevice('b'))

		expect(c.hellos).toHaveLength(1)
		expect(keys.creds().pairingCode).toBe(code)
		expect(shown).toEqual([code])
		expect(c.sent.filter(n => n.attrs.type === 'result')).toHaveLength(2)
	})
})

describe('the unlink', () => {
	/** A paired client whose wire is a list; iqs are answered by dispatching to it. */
	function paired() {
		keys.saveCreds({ ...keys.creds(), me: { id: '5520900000001:7@s.whatsapp.net', lid: null } })
		const c = new LinkedDeviceClient({
			keys,
			store,
			logger: createLogger({ write: () => {} }),
			config: { browser: ['Mac OS', 'Chrome', '14.4.1'], version: [2, 3000, 1] },
		})
		c.sent = []
		c.send = node => c.sent.push(node)
		return c
	}

	it('names this device and nothing else', () => {
		const c = paired()
		c.unlink()
		const iq = c.sent[0]
		expect(iq.attrs).toMatchObject({ type: 'set', xmlns: 'md' })
		expect(iq.content).toEqual([
			{ tag: 'remove-companion-device', attrs: { jid: '5520900000001:7@s.whatsapp.net', reason: 'user_initiated' } },
		])
	})

	it('is confirmed by the answer to the iq', async () => {
		const c = paired()
		const outcome = c.unlink()
		c.dispatch({ tag: 'iq', attrs: { id: c.sent[0].attrs.id, type: 'result' } })
		expect(await outcome).toBe('result')
	})

	it.each([
		['a 401 stream error', { tag: 'stream:error', attrs: { code: '401' } }],
		['a removed-device conflict', { tag: 'stream:error', attrs: {}, content: [{ tag: 'conflict', attrs: { type: 'device_removed' } }] }],
	])('is confirmed by %s after it was asked', async (_, node) => {
		const c = paired()
		const outcome = c.unlink()
		c.dispatch(node)
		expect(await outcome).toBe('stream_401')
	})

	it('is not confirmed by any other close, or by silence', async () => {
		const closed = paired()
		const first = closed.unlink()
		closed.dispatch({ tag: 'xmlstreamend', attrs: {} })
		expect(await first).toBeNull()

		expect(await paired().unlink(10)).toBeNull()
	})

	it('reads an unrequested removed-device conflict as logged out, not as a replaced connection', () => {
		const c = paired()
		const closes = []
		c.on('close', close => closes.push(close))
		c.dispatch({ tag: 'stream:error', attrs: {}, content: [{ tag: 'conflict', attrs: { type: 'device_removed' } }] })
		expect(closes).toEqual([{ code: 401, reason: 'device_removed' }])
	})

	it('hands a status stanza to the receiver, which acknowledges it', () => {
		const c = paired()
		const handled = []
		c.receiver = { handle: node => handled.push(node.tag) }
		c.dispatch({ tag: 'status', attrs: { id: 'ST1', from: 'status@broadcast', participant: '200000000000001@lid' } })
		expect(handled).toEqual(['status'])
	})

	describe('one-time prekeys', () => {
		const uploads = []
		const prekeyClient = onServer => {
			uploads.length = 0
			const c = paired()
			c.receiver = { ack: () => {} }
			c.query = node =>
				node.attrs.type === 'get'
					? Promise.resolve({ tag: 'iq', attrs: {}, content: [{ tag: 'count', attrs: { value: String(onServer) } }] })
					: (uploads.push(node.content.find(n => n.tag === 'list').content.length), Promise.resolve({ tag: 'iq', attrs: {} }))
			return c
		}
		const preKeyLow = { tag: 'notification', attrs: { id: 'n1', type: 'encrypt', from: 's.whatsapp.net' }, content: [{ tag: 'count', attrs: { value: '4' } }] }

		it('upload a full batch whenever the server says the pool is low, one upload at a time', async () => {
			const c = prekeyClient(4)
			c.onNotification(preKeyLow)
			c.onNotification({ ...preKeyLow, attrs: { ...preKeyLow.attrs, id: 'n2' } })
			await c.preKeysInFlight
			expect(uploads).toEqual([812])
		})

		it('ignore an encrypt notification that carries no count', async () => {
			const c = prekeyClient(4)
			c.onNotification({ ...preKeyLow, content: [{ tag: 'identity', attrs: {} }] })
			await c.preKeysInFlight
			expect(uploads).toEqual([])
		})

		it.each([
			[0, [812]],
			[5, [812]],
			[6, []],
		])('at login, with %i on the server, upload %j', async (onServer, expected) => {
			await prekeyClient(onServer).uploadPreKeysIfNeeded()
			expect(uploads).toEqual(expected)
		})
	})

	describe('the keep-alive', () => {
		it('ends a connection whose ping goes unanswered, even while other frames arrive', async () => {
			vi.useFakeTimers()
			const c = paired()
			const closes = []
			c.on('close', close => closes.push(close))
			c.ping()
			await vi.advanceTimersByTimeAsync(30_000)
			c.lastReceived = Date.now()
			await vi.advanceTimersByTimeAsync(5_000)
			expect(closes).toEqual([{ code: 408, reason: 'ping unanswered' }])
		})

		it('keeps a connection whose ping is answered, with an error or not', async () => {
			const c = paired()
			const closes = []
			c.on('close', close => closes.push(close))
			c.ping()
			c.ping()
			const [first, second] = c.sent.filter(node => node.attrs.xmlns === 'w:p')
			c.dispatch({ tag: 'iq', attrs: { id: first.attrs.id, type: 'result' } })
			c.dispatch({ tag: 'iq', attrs: { id: second.attrs.id, type: 'error' }, content: [{ tag: 'error', attrs: { code: '500' } }] })
			await Promise.resolve()
			expect(closes).toEqual([])
		})
	})

	describe('the offline backlog', () => {
		const ib = tag => ({ tag: 'ib', attrs: {}, content: [{ tag, attrs: { count: '3' } }] })
		const offline = id => ({ tag: 'message', attrs: { id, offline: '1', from: '5520900000002@s.whatsapp.net' } })
		const batches = c => c.sent.filter(node => node.tag === 'ib').length

		it('asks for the next batch each time one has arrived, until the end marker', async () => {
			vi.useFakeTimers()
			const c = paired()
			c.onIb(ib('offline_preview'))
			expect(batches(c)).toBe(1)

			for (const id of ['a', 'b', 'c']) c.noteOfflineStanza(offline(id))
			await vi.advanceTimersByTimeAsync(100)
			expect(batches(c)).toBe(2)

			c.noteOfflineStanza(offline('d'))
			c.onIb(ib('offline'))
			await vi.advanceTimersByTimeAsync(1_000)
			expect(batches(c)).toBe(2)
		})

		it('does not ask for a batch because of a live stanza', async () => {
			vi.useFakeTimers()
			const c = paired()
			c.onIb(ib('offline_preview'))
			c.noteOfflineStanza({ tag: 'message', attrs: { id: 'live', from: '5520900000002@s.whatsapp.net' } })
			await vi.advanceTimersByTimeAsync(1_000)
			expect(batches(c)).toBe(1)
		})

		it('asks again when a request could not be sent, and stops once the connection ends', async () => {
			vi.useFakeTimers()
			const c = paired()
			let failing = true
			c.send = node => {
				if (failing) throw new Error('socket gone')
				c.sent.push(node)
			}
			c.onIb(ib('offline_preview'))
			failing = false
			await vi.advanceTimersByTimeAsync(100)
			expect(batches(c)).toBe(1)

			c.noteOfflineStanza(offline('a'))
			c.end(428, 'test')
			await vi.advanceTimersByTimeAsync(1_000)
			expect(batches(c)).toBe(1)
		})
	})

	describe('a stream error, read in WhatsApp Web’s order', () => {
		const conflict = type => ({ tag: 'conflict', attrs: type ? { type } : {} })

		it.each([
			['a replaced conflict', {}, [conflict('replaced')], 440, 'replaced'],
			['a replaced conflict whatever its code', { code: '401' }, [conflict('replaced')], 440, 'replaced'],
			['a conflict of any other type', {}, [conflict('some_new_type')], 401, 'some_new_type'],
			['a conflict with no type', {}, [conflict()], 401, 'conflict'],
			['a conflict carrying a code', { code: '500' }, [conflict('device_removed')], 401, 'device_removed'],
			['a code, passed through', { code: '503' }, [], 503, 'unknown'],
			['code 516', { code: '516' }, [], 401, 'unknown'],
			['no code and an ack child', {}, [{ tag: 'ack', attrs: { class: 'status' } }], 408, 'ack'],
			['no code and no child', {}, [], 408, 'unknown'],
		])('%s', (_, attrs, content, code, reason) => {
			const c = paired()
			const closes = []
			c.on('close', close => closes.push(close))
			c.dispatch({ tag: 'stream:error', attrs, content })
			expect(closes).toEqual([{ code, reason }])
		})
	})
})

describe('a refused pairing request', () => {
	it('ends the connection with a reason instead of waiting for a code', async () => {
		const c = client()
		const closes = []
		c.on('close', close => closes.push(close))
		c.query = () => Promise.reject(Object.assign(new Error('bad-request'), { code: 400 }))

		await c.onPairDevice(pairDevice('a'))

		expect(closes).toEqual([{ code: 400, reason: 'pairing refused: bad-request' }])
	})
})

describe('the handshake', () => {
	it('fails at once when the socket closes before the server’s hello', async () => {
		const { EventEmitter } = await import('node:events')
		const c = client()
		c.ws = new EventEmitter()
		c.noise = { clientHello: () => Buffer.alloc(0) }
		c.transport = { sendHandshake: () => {} }

		const started = Date.now()
		const handshake = c.handshake(keys.creds())
		c.ws.emit('close', { code: 1006 })

		await expect(handshake).rejects.toThrow('closed during handshake')
		expect(Date.now() - started).toBeLessThan(1000)
	})
})
