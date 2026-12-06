import { describe, expect, it } from 'vitest'
import { GuardRefused, Transport, refusal } from '../src/transport.js'

const iq = (type, xmlns, ...tags) => ({
	tag: 'iq',
	attrs: { type, xmlns, to: 's.whatsapp.net' },
	content: tags.map(tag => ({ tag, attrs: {} })),
})

describe('the send allowlist', () => {
	it.each([
		['a chat message to a contact', { tag: 'message', attrs: { to: '5520999999999@s.whatsapp.net', type: 'text' } }],
		['a chat message to the seller’s own number', { tag: 'message', attrs: { to: '5520888888888@s.whatsapp.net' } }],
		['a read receipt', { tag: 'receipt', attrs: { id: 'x', type: 'read' } }],
		['a read-self receipt', { tag: 'receipt', attrs: { id: 'x', type: 'read-self' } }],
		['a played receipt', { tag: 'receipt', attrs: { id: 'x', type: 'played' } }],
		['an active (typeless) delivery receipt', { tag: 'receipt', attrs: { id: 'x' } }],
		['presence available', { tag: 'presence', attrs: { name: 'x', type: 'available' } }],
		['presence with no type', { tag: 'presence', attrs: { name: 'x' } }],
		['a chatstate', { tag: 'chatstate', attrs: { to: 'x' }, content: [{ tag: 'composing', attrs: {} }] }],
		['rejecting a call', { tag: 'call', attrs: { to: 'x' }, content: [{ tag: 'reject', attrs: {} }] }],
		['an app-state patch', iq('set', 'w:sync:app:state', 'sync')],
		['a privacy setting', iq('set', 'privacy', 'privacy')],
		['a blocklist change', iq('set', 'blocklist', 'item')],
		['a profile change', iq('set', 'w:profile:picture', 'picture')],
		['a group write', iq('set', 'w:g2', 'create')],
		['an encrypt set carrying something else', iq('set', 'encrypt', 'list', 'patch')],
		['an md set carrying something else', iq('set', 'md', 'link_code_companion_reg', 'other')],
		['an empty iq set', iq('set', 'passive')],
		['an unknown ib', { tag: 'ib', attrs: {}, content: [{ tag: 'dirty', attrs: {} }] }],
		['a stanza with no tag', {}],
	])('refuses %s', (_, node) => {
		expect(refusal(node)).not.toBeNull()
	})

	it.each([
		['an ack', { tag: 'ack', attrs: { id: 'x', class: 'message' } }],
		['a NACK 487', { tag: 'ack', attrs: { id: 'x', class: 'message', error: '487' } }],
		['an inactive receipt', { tag: 'receipt', attrs: { id: 'x', type: 'inactive' } }],
		['a sender receipt', { tag: 'receipt', attrs: { id: 'x', type: 'sender' } }],
		['a peer receipt', { tag: 'receipt', attrs: { id: 'x', type: 'peer_msg' } }],
		['a history-sync receipt', { tag: 'receipt', attrs: { id: 'x', type: 'hist_sync' } }],
		['a retry receipt', { tag: 'receipt', attrs: { id: 'x', type: 'retry' } }],
		['presence unavailable', { tag: 'presence', attrs: { name: 'x', type: 'unavailable' } }],
		['the offline batch request', { tag: 'ib', attrs: {}, content: [{ tag: 'offline_batch', attrs: { count: '100' } }] }],
		['a keep-alive', iq('get', 'w:p', 'ping')],
		['a prekey count', iq('get', 'encrypt', 'count')],
		['an answer to a server iq', { tag: 'iq', attrs: { type: 'result', id: 'x' } }],
		['a prekey upload', iq('set', 'encrypt', 'registration', 'type', 'identity', 'list', 'skey')],
		['a signed-prekey rotation', iq('set', 'encrypt', 'rotate')],
		['going passive/active', iq('set', 'passive', 'active')],
		['pairing by code', iq('set', 'md', 'link_code_companion_reg')],
		['our own unlink', iq('set', 'md', 'remove-companion-device')],
	])('lets %s through', (_, node) => {
		expect(refusal(node)).toBeNull()
	})
})

describe('the transport exit', () => {
	const fakeWire = () => {
		const frames = []
		return {
			frames,
			ws: { sendBinary: frame => frames.push(frame) },
			noise: { transport: {}, frame: bytes => bytes },
		}
	}

	it('refuses before anything reaches the socket, and says so', () => {
		const wire = fakeWire()
		const refused = []
		const transport = new Transport({ ...wire, onRefused: reason => refused.push(reason) })

		expect(() => transport.send({ tag: 'message', attrs: { to: 'x' } })).toThrow(GuardRefused)
		expect(wire.frames).toHaveLength(0)
		expect(refused).toEqual(['message'])
	})

	it('counts the NACKs it sends, which nothing inbound sees', () => {
		const wire = fakeWire()
		const nacks = []
		const transport = new Transport({ ...wire, onNack: code => nacks.push(code) })

		transport.send({ tag: 'ack', attrs: { id: 'x', class: 'message', error: '487' } })
		transport.send({ tag: 'ack', attrs: { id: 'y', class: 'message' } })

		expect(nacks).toEqual([487])
		expect(wire.frames).toHaveLength(2)
	})

	it('refuses raw handshake bytes once the connection is encrypted', () => {
		const wire = fakeWire()
		expect(() => new Transport(wire).sendHandshake(Buffer.from([1]))).toThrow(GuardRefused)
	})
})
