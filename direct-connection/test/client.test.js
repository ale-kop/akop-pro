import { mkdtempSync, rmSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { LinkedDeviceClient } from '../src/client.js'
import { Keys } from '../src/signal/keys.js'
import { Store } from '../src/store.js'
import { freshCreds, wrapCompanionEphemeral } from '../src/pairing.js'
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
				tag: 'link_code_companion_reg', attrs: {}, content: [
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
