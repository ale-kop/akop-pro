// Tests of the codebase rather than the client: the properties "read-only by
// construction" rests on are properties of the source, and nothing at runtime
// would notice them going.

import { readFileSync, readdirSync } from 'node:fs'
import { join, relative } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'
import { createLogger } from '../src/log.js'

const root = fileURLToPath(new URL('..', import.meta.url))
const files = dir =>
	readdirSync(join(root, dir), { withFileTypes: true }).flatMap(entry =>
		entry.isDirectory() ? files(join(dir, entry.name)) : entry.name.endsWith('.js') || entry.name.endsWith('.mjs') ? [join(dir, entry.name)] : [],
	)
const source = [...files('src'), ...files('spike')].map(path => ({ path, text: readFileSync(join(root, path), 'utf8') }))
const code = text => text.replace(/\/\/.*$/gm, '').replace(/\/\*[\s\S]*?\*\//g, '')

describe('read-only by construction', () => {
	it('has no way to send a chat message', () => {
		for (const { path, text } of source) {
			expect(code(text), path).not.toMatch(/\b(sendMessage|relayMessage|encryptMessage|encryptGroupMessage)\b/)
		}
	})

	it('has one transport exit', () => {
		const callers = source.filter(({ text }) => /\.sendBinary\(/.test(code(text))).map(({ path }) => path)
		expect(callers).toEqual(['src/transport.js'])

		const rawWrites = source.filter(({ path, text }) => path !== 'src/net/websocket.js' && path !== 'src/net/tunnel.js' && /\.socket\.write\(|\bsocket\.write\(/.test(code(text)))
		expect(rawWrites.map(f => f.path)).toEqual([])
	})

	it('can encrypt nothing: the test sender never reaches src/', () => {
		for (const { path, text } of source) {
			expect(text, path).not.toMatch(/test\/helpers/)
			expect(code(text), path).not.toMatch(/aesCbcEncrypt/)
		}
	})

	it('never logs out on its own: an end is not an unlink', () => {
		for (const { path, text } of source) {
			expect(code(text), path).not.toMatch(/\blogout\s*\(/)
		}
	})

	it('builds the unlink in one place', () => {
		const builders = source.filter(({ text }) => /tag:\s*'remove-companion-device'/.test(code(text))).map(({ path }) => path)
		expect(builders).toEqual(['src/client.js'])
	})

	it('is never shown online', () => {
		for (const { path, text } of source) {
			expect(code(text), path).not.toMatch(/type:\s*'available'/)
		}
	})
})

describe('the supply chain', () => {
	const lock = JSON.parse(readFileSync(join(root, 'package-lock.json'), 'utf8'))
	const pkg = JSON.parse(readFileSync(join(root, 'package.json'), 'utf8'))

	it('runs on one general-purpose library, pinned exactly; everything else is node:', () => {
		expect(pkg.dependencies).toEqual({ protobufjs: '8.8.1' })
	})

	it('has no WhatsApp client code anywhere in the tree', () => {
		const installed = Object.keys(lock.packages)
			.filter(path => path && !lock.packages[path].dev)
			.map(path => path.replace(/^.*node_modules\//, ''))
		for (const name of installed) {
			expect(name).not.toMatch(/whatsapp|baileys|libsignal|waha|wa-proto|wwebjs/i)
		}
	})
})

describe('the logger', () => {
	it('lets no JID, number or message body through', () => {
		const lines = []
		const logger = createLogger({ write: line => lines.push(line) })
		const stanzaError = new Error('failed for 5520987654321@s.whatsapp.net in 120363000000000000@g.us')

		logger.error('decrypt failed for 123456789012345.3', {
			err: stanzaError,
			code: 'bad_mac',
			node: { tag: 'message', attrs: { from: '5520987654321@s.whatsapp.net' } },
			body: 'o preço é R$ 500',
			counts: { '5520987654321@s.whatsapp.net': 1 },
		})

		const out = lines.join('\n')
		expect(out).not.toMatch(/5520987654321|120363000000000000|123456789012345|@s\.whatsapp\.net|@g\.us|R\$ 500/)
		expect(out).toContain('bad_mac')
	})
})

it('names every source file it scans relative to the package', () => {
	expect(source.every(({ path }) => !relative(root, path).startsWith('..'))).toBe(true)
})
