// A TLS connection to a WhatsApp host, direct or through the egress proxy.
//
// On the server the sidecar's OS user can reach nothing but the proxy
// (a loopback port, allowing CONNECT to WhatsApp hosts on 443 only), so
// every byte this process sends to the internet leaves through here: the
// WebSocket, the version check and media downloads alike.

import { connect as netConnect } from 'node:net'
import { connect as tlsConnect } from 'node:tls'

const CONNECT_TIMEOUT_MS = 20_000
const RESPONSE_TIMEOUT_MS = 2 * 60_000

/**
 * @param host e.g. web.whatsapp.com
 * @param proxy { host, port } or null for a direct connection (development)
 * @returns a connected TLSSocket
 */
export async function openTunnel(host, { proxy = null, timeoutMs = CONNECT_TIMEOUT_MS } = {}) {
	const raw = proxy ? await connectThroughProxy(host, proxy, timeoutMs) : undefined

	return new Promise((resolve, reject) => {
		const socket = tlsConnect({ host, port: 443, servername: host, socket: raw, ALPNProtocols: ['http/1.1'] })
		const timer = setTimeout(() => socket.destroy(new Error('tls connect timed out')), timeoutMs)
		socket.once('secureConnect', () => {
			clearTimeout(timer)
			resolve(socket)
		})
		socket.once('error', error => {
			clearTimeout(timer)
			reject(error)
		})
	})
}

function connectThroughProxy(host, proxy, timeoutMs) {
	return new Promise((resolve, reject) => {
		const socket = netConnect({ host: proxy.host, port: proxy.port })
		const timer = setTimeout(() => socket.destroy(new Error('proxy connect timed out')), timeoutMs)
		let head = Buffer.alloc(0)

		const fail = error => {
			clearTimeout(timer)
			socket.destroy()
			reject(error)
		}

		socket.once('error', fail)
		socket.once('connect', () => socket.write(`CONNECT ${host}:443 HTTP/1.1\r\nHost: ${host}:443\r\n\r\n`))
		socket.on('data', function onData(chunk) {
			head = Buffer.concat([head, chunk])
			const end = head.indexOf('\r\n\r\n')
			if (end < 0) {
				if (head.length > 8192) fail(new Error('proxy answered with an oversized header'))
				return
			}

			socket.off('data', onData)
			clearTimeout(timer)
			const status = head.subarray(0, head.indexOf('\r\n')).toString()
			if (!/^HTTP\/1\.[01] 200/.test(status)) return fail(new Error(`proxy refused: ${status.slice(0, 40)}`))
			if (end + 4 !== head.length) return fail(new Error('proxy sent bytes before the tunnel opened'))
			socket.off('error', fail)
			resolve(socket)
		})
	})
}

/**
 * A GET over the tunnel, for the two things that are not the WebSocket: the
 * current WhatsApp Web revision and encrypted media. Body capped at `maxBytes`,
 * and the whole answer at `timeoutMs`: a host that trickles bytes holds nothing.
 */
export async function httpsGet(url, { proxy = null, headers = {}, maxBytes = 64 * 1024 * 1024, timeoutMs = RESPONSE_TIMEOUT_MS, open = openTunnel } = {}) {
	const { hostname, pathname, search } = new URL(url)
	const socket = await open(hostname, { proxy })

	return new Promise((resolve, reject) => {
		const lines = [`GET ${pathname}${search} HTTP/1.1`, `Host: ${hostname}`, 'Connection: close', 'Accept-Encoding: identity']
		for (const [name, value] of Object.entries(headers)) lines.push(`${name}: ${value}`)
		socket.write(`${lines.join('\r\n')}\r\n\r\n`)

		const timer = setTimeout(() => socket.destroy(new Error('response timed out')), timeoutMs)
		socket.once('close', () => {
			clearTimeout(timer)
			reject(new Error('connection closed before the response ended'))
		})

		const chunks = []
		let size = 0
		socket.on('data', chunk => {
			size += chunk.length
			if (size > maxBytes) socket.destroy(new Error('response too large'))
			else chunks.push(chunk)
		})
		socket.once('error', reject)
		socket.once('end', () => {
			clearTimeout(timer)
			try {
				resolve(parseResponse(Buffer.concat(chunks)))
			} catch (error) {
				reject(error)
			}
		})
	})
}

function parseResponse(bytes) {
	const end = bytes.indexOf('\r\n\r\n')
	if (end < 0) throw new Error('malformed http response')

	const [statusLine, ...headerLines] = bytes.subarray(0, end).toString().split('\r\n')
	const status = Number(statusLine.split(' ')[1])
	const headers = Object.fromEntries(
		headerLines.map(line => [line.slice(0, line.indexOf(':')).trim().toLowerCase(), line.slice(line.indexOf(':') + 1).trim()]),
	)

	let body = bytes.subarray(end + 4)
	if (headers['transfer-encoding']?.includes('chunked')) body = dechunk(body)
	return { status, headers, body }
}

function dechunk(bytes) {
	const out = []
	let offset = 0
	while (offset < bytes.length) {
		const lineEnd = bytes.indexOf('\r\n', offset)
		const size = Number.parseInt(bytes.subarray(offset, lineEnd).toString(), 16)
		if (!size) break
		out.push(bytes.subarray(lineEnd + 2, lineEnd + 2 + size))
		offset = lineEnd + 2 + size + 2
	}

	return Buffer.concat(out)
}
