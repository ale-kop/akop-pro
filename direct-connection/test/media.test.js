import { Duplex } from 'node:stream'
import { describe, expect, it } from 'vitest'
import { downloadMedia, mediaUrl } from '../src/media.js'
import { httpsGet } from '../src/net/tunnel.js'

describe('the address of a file', () => {
	it('keeps the path and the query WhatsApp sends', () => {
		expect(mediaUrl('/v/t62.7118-24/abc.enc?ccb=11-4&oh=01_x')).toBe('https://mmg.whatsapp.net/v/t62.7118-24/abc.enc?ccb=11-4&oh=01_x')
	})

	// The sender writes the path: none of these may choose the host.
	it.each(['@evil.example/x', '.evil.example/x', ':pw@evil.example/x', ':8443/x', 'x', '', null, undefined])('refuses %o', async path => {
		expect(mediaUrl(path)).toBeNull()
		await expect(downloadMedia({ directPath: path, mediaKey: Buffer.alloc(32) }, 'image')).rejects.toThrow('media path refused')
	})

	it.each(['//evil.example/x', '/\\evil.example/x', '/@evil.example/x', '/../../x'])('stays on the host for %o', path => {
		expect(new URL(mediaUrl(path)).host).toBe('mmg.whatsapp.net')
	})
})

describe('a download', () => {
	/** A connected socket whose other end says only what the test pushes. */
	const socket = () => new Duplex({ read() {}, write: (chunk, encoding, done) => done() })

	it('reads the answer', async () => {
		const s = socket()
		const answer = httpsGet('https://mmg.whatsapp.net/x', { open: async () => s })
		s.push('HTTP/1.1 200 OK\r\n\r\nbytes')
		s.push(null)
		expect((await answer).body.toString()).toBe('bytes')
	})

	it('gives up on a host that never finishes', async () => {
		const s = socket()
		const answer = httpsGet('https://mmg.whatsapp.net/x', { open: async () => s, timeoutMs: 20 })
		s.push('HTTP/1.1 200 OK\r\n\r\n')
		await expect(answer).rejects.toThrow('response timed out')
		expect(s.destroyed).toBe(true)
	})
})
