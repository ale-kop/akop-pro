import { describe, expect, it } from 'vitest'
import { decodeFrame, decodeNode, encodeNode } from '../src/binary/codec.js'
import { deflateSync } from 'node:zlib'

const roundTrip = node => decodeNode(encodeNode(node).subarray(1))

describe('the binary node codec', () => {
	it('keeps tokens, packed numbers, hex, JIDs, raw strings and bytes', () => {
		const node = {
			tag: 'iq',
			attrs: {
				id: '1234.5678-9',
				type: 'get',
				xmlns: 'w:p',
				to: 's.whatsapp.net',
				from: '5520987654321@s.whatsapp.net',
				device: '5520987654321:12@s.whatsapp.net',
				lid: '123456789012345:3@lid',
				hex: '3EB0A1B2C3D4',
				raw: 'Olá, mundo',
				empty: '',
			},
			content: [
				{ tag: 'ping', attrs: {} },
				{ tag: 'value', attrs: {}, content: Buffer.from([0, 1, 2, 250, 255]) },
				{ tag: 'text', attrs: {}, content: 'conteúdo' },
			],
		}

		const decoded = roundTrip(node)
		expect(decoded.attrs).toEqual(node.attrs)
		expect(decoded.content[0]).toEqual({ tag: 'ping', attrs: {} })
		expect(Buffer.from(decoded.content[1].content)).toEqual(node.content[1].content)
		// Raw string content travels as bytes and comes back as bytes, as in the reference decoder.
		expect(Buffer.from(decoded.content[2].content).toString()).toBe('conteúdo')
	})

	it('drops attributes that are not strings, as the reference encoder does', () => {
		expect(roundTrip({ tag: 'receipt', attrs: { id: 'x', to: undefined } }).attrs).toEqual({ id: 'x' })
	})

	it('reads lengths past the one-byte form', () => {
		const big = Buffer.alloc(70_000, 7)
		expect(Buffer.from(roundTrip({ tag: 'media', attrs: {}, content: big }).content)).toEqual(big)
	})

	it('inflates a compressed frame', () => {
		const body = encodeNode({ tag: 'success', attrs: { t: '1700000000' } }).subarray(1)
		const frame = Buffer.concat([Buffer.from([2]), deflateSync(body)])
		expect(decodeFrame(frame)).toEqual({ tag: 'success', attrs: { t: '1700000000' } })
	})

	it('refuses trailing bytes', () => {
		const body = Buffer.concat([encodeNode({ tag: 'ack', attrs: {} }).subarray(1), Buffer.from([0])])
		expect(() => decodeNode(body)).toThrow()
	})
})
