// The smallest WebSocket client WhatsApp needs (RFC 6455), over a socket we
// opened ourselves, so the egress proxy and the one transport exit hold
// without a library in between. Binary frames only: WhatsApp sends nothing else.
//
// `sendBinary` is called from exactly one place, src/transport.js — the
// contract test holds that — so every byte of application data this process
// emits passes the send allowlist first. Control frames (pong, close) are
// answered here; they carry no application data.

import { createHash, randomBytes } from 'node:crypto'
import { EventEmitter } from 'node:events'
import { openTunnel } from './tunnel.js'

const GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11'
const OP = { CONTINUATION: 0x0, TEXT: 0x1, BINARY: 0x2, CLOSE: 0x8, PING: 0x9, PONG: 0xa }
const MAX_MESSAGE = 32 * 1024 * 1024

export class WebSocketConnection extends EventEmitter {
	/**
	 * Opens the socket and completes the upgrade. Emits 'message' (Buffer),
	 * 'close' ({ code, reason }), and nothing else.
	 */
	static async open(url, { origin, proxy = null, timeoutMs = 20_000 } = {}) {
		const { hostname, pathname, search } = new URL(url)
		const socket = await openTunnel(hostname, { proxy, timeoutMs })
		const connection = new WebSocketConnection(socket)
		await connection.upgrade(hostname, `${pathname}${search}`, origin, timeoutMs)
		return connection
	}

	constructor(socket) {
		super()
		this.socket = socket
		this.buffer = Buffer.alloc(0)
		this.fragments = []
		this.closed = false
	}

	upgrade(host, path, origin, timeoutMs) {
		const key = randomBytes(16).toString('base64')
		const accept = createHash('sha1').update(key + GUID).digest('base64')

		return new Promise((resolve, reject) => {
			const timer = setTimeout(() => fail(new Error('websocket upgrade timed out')), timeoutMs)
			let head = Buffer.alloc(0)

			const fail = error => {
				clearTimeout(timer)
				this.socket.destroy()
				reject(error)
			}

			const onData = chunk => {
				head = Buffer.concat([head, chunk])
				const end = head.indexOf('\r\n\r\n')
				if (end < 0) return

				this.socket.off('data', onData)
				clearTimeout(timer)
				const lines = head.subarray(0, end).toString().split('\r\n')
				const headers = Object.fromEntries(
					lines.slice(1).map(l => [l.slice(0, l.indexOf(':')).trim().toLowerCase(), l.slice(l.indexOf(':') + 1).trim()]),
				)
				if (!/^HTTP\/1\.1 101/.test(lines[0])) return fail(new Error(`upgrade refused: ${lines[0].slice(0, 40)}`))
				if (headers['sec-websocket-accept'] !== accept) return fail(new Error('upgrade accept key mismatch'))

				this.socket.off('error', fail)
				this.socket.on('data', data => this.receive(data))
				this.socket.on('error', error => this.terminate(1006, error.message))
				this.socket.on('close', () => this.terminate(1006, 'socket closed'))
				resolve()
				if (end + 4 < head.length) this.receive(head.subarray(end + 4))
			}

			this.socket.on('data', onData)
			this.socket.once('error', fail)
			this.socket.write(
				[
					`GET ${path} HTTP/1.1`,
					`Host: ${host}`,
					'Upgrade: websocket',
					'Connection: Upgrade',
					`Sec-WebSocket-Key: ${key}`,
					'Sec-WebSocket-Version: 13',
					`Origin: ${origin}`,
					'',
					'',
				].join('\r\n'),
			)
		})
	}

	/** One binary message. Only src/transport.js calls this. */
	sendBinary(data) {
		this.writeFrame(OP.BINARY, data)
	}

	writeFrame(opcode, payload) {
		if (this.closed) throw new Error('websocket closed')

		const mask = randomBytes(4)
		const length = payload.length
		const header =
			length < 126
				? Buffer.from([0x80 | opcode, 0x80 | length])
				: length < 65536
					? Buffer.from([0x80 | opcode, 0x80 | 126, length >> 8, length & 0xff])
					: Buffer.concat([Buffer.from([0x80 | opcode, 0x80 | 127]), bigUint64(length)])

		const masked = Buffer.alloc(length)
		for (let i = 0; i < length; i++) masked[i] = payload[i] ^ mask[i & 3]
		this.socket.write(Buffer.concat([header, mask, masked]))
	}

	receive(data) {
		this.buffer = Buffer.concat([this.buffer, data])

		while (this.buffer.length >= 2) {
			const [b0, b1] = this.buffer
			if (b1 & 0x80) return this.terminate(1002, 'server frames must not be masked')

			let length = b1 & 0x7f
			let offset = 2
			if (length === 126) {
				if (this.buffer.length < 4) return
				length = this.buffer.readUInt16BE(2)
				offset = 4
			} else if (length === 127) {
				if (this.buffer.length < 10) return
				length = Number(this.buffer.readBigUInt64BE(2))
				offset = 10
			}

			if (length > MAX_MESSAGE) return this.terminate(1009, 'frame too large')
			if (this.buffer.length < offset + length) return

			const payload = this.buffer.subarray(offset, offset + length)
			this.buffer = this.buffer.subarray(offset + length)
			this.frame(b0 & 0x80, b0 & 0x0f, Buffer.from(payload))
		}
	}

	frame(fin, opcode, payload) {
		switch (opcode) {
			case OP.PING:
				return this.writeFrame(OP.PONG, payload)
			case OP.PONG:
				return
			case OP.CLOSE: {
				const code = payload.length >= 2 ? payload.readUInt16BE(0) : 1005
				if (!this.closed) this.writeFrame(OP.CLOSE, payload.subarray(0, 2))
				return this.terminate(code, payload.subarray(2).toString())
			}
			case OP.BINARY:
			case OP.TEXT:
			case OP.CONTINUATION: {
				this.fragments.push(payload)
				if (!fin) return
				const message = Buffer.concat(this.fragments)
				this.fragments = []
				return this.emit('message', message)
			}
			default:
				return this.terminate(1002, 'unknown opcode')
		}
	}

	/** Closes politely; 'close' follows. */
	close(code = 1000) {
		if (this.closed) return
		const payload = Buffer.alloc(2)
		payload.writeUInt16BE(code)
		try {
			this.writeFrame(OP.CLOSE, payload)
		} catch {}
		this.terminate(code, 'closed by us')
	}

	terminate(code, reason) {
		if (this.closed) return
		this.closed = true
		this.socket.destroy()
		this.emit('close', { code, reason })
	}
}

function bigUint64(value) {
	const out = Buffer.alloc(8)
	out.writeBigUInt64BE(BigInt(value))
	return out
}
