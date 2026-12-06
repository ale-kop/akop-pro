// WhatsApp's binary XML: a node is { tag, attrs, content }, where content is a
// list of nodes, a byte array or a string.
//
// Written against the reference's reading of the format (baileys@7.0.0-rc14,
// src/WABinary/encode.ts and decode.ts). Strings on the token tables travel as
// an index; numeric-looking strings are packed two per byte; JIDs have their
// own shapes. Anything else is length-prefixed UTF-8.

import { inflateSync } from 'node:zlib'
import { DOUBLE_BYTE_TOKENS, SINGLE_BYTE_TOKENS } from './tokens.js'
import { decodeJid, encodeJid, JID_DOMAIN } from './jid.js'

const TAG = {
	LIST_EMPTY: 0,
	DICTIONARY_0: 236,
	DICTIONARY_3: 239,
	INTEROP_JID: 245,
	FB_JID: 246,
	AD_JID: 247,
	LIST_8: 248,
	LIST_16: 249,
	JID_PAIR: 250,
	HEX_8: 251,
	BINARY_8: 252,
	BINARY_20: 253,
	BINARY_32: 254,
	NIBBLE_8: 255,
}

const PACKED_MAX = 127

const TOKEN_INDEX = new Map()
SINGLE_BYTE_TOKENS.forEach((token, index) => TOKEN_INDEX.set(token, { index }))
DOUBLE_BYTE_TOKENS.forEach((dict, d) => dict.forEach((token, index) => TOKEN_INDEX.set(token, { dict: d, index })))

// ---------------------------------------------------------------------------
// Encoding
// ---------------------------------------------------------------------------

/** Encodes a node, prefixed with the 0x00 "not compressed" flag byte. */
export function encodeNode(node) {
	const out = [0]
	writeNode(node, out)
	return Buffer.from(out)
}

function writeNode({ tag, attrs = {}, content }, out) {
	if (!tag) throw new Error('node without a tag')

	const keys = Object.keys(attrs).filter(k => typeof attrs[k] === 'string')
	writeListStart(out, 1 + 2 * keys.length + (content === undefined ? 0 : 1))
	writeString(out, tag)
	for (const key of keys) {
		writeString(out, key)
		writeString(out, attrs[key])
	}

	if (content === undefined) return
	if (typeof content === 'string') {
		writeString(out, content)
	} else if (content instanceof Uint8Array) {
		writeByteLength(out, content.length)
		pushBytes(out, content)
	} else if (Array.isArray(content)) {
		const children = content.filter(child => child && child.tag)
		writeListStart(out, children.length)
		for (const child of children) writeNode(child, out)
	} else {
		throw new Error(`invalid content for <${tag}>`)
	}
}

function pushBytes(out, bytes) {
	for (const b of bytes) out.push(b)
}

function writeListStart(out, size) {
	if (size === 0) out.push(TAG.LIST_EMPTY)
	else if (size < 256) out.push(TAG.LIST_8, size)
	else out.push(TAG.LIST_16, (size >> 8) & 0xff, size & 0xff)
}

function writeByteLength(out, length) {
	if (length >= 2 ** 32) throw new Error('string too large to encode')
	if (length >= 1 << 20) {
		out.push(TAG.BINARY_32, (length >>> 24) & 0xff, (length >> 16) & 0xff, (length >> 8) & 0xff, length & 0xff)
	} else if (length >= 256) {
		out.push(TAG.BINARY_20, (length >> 16) & 0x0f, (length >> 8) & 0xff, length & 0xff)
	} else {
		out.push(TAG.BINARY_8, length)
	}
}

function writeRaw(out, str) {
	const bytes = Buffer.from(str, 'utf-8')
	writeByteLength(out, bytes.length)
	pushBytes(out, bytes)
}

function writeString(out, str) {
	if (str === '') return writeRaw(out, str)

	const token = TOKEN_INDEX.get(str)
	if (token) {
		if (token.dict !== undefined) out.push(TAG.DICTIONARY_0 + token.dict)
		out.push(token.index)
	} else if (isPackable(str, /^[0-9.-]+$/)) {
		writePacked(out, str, TAG.NIBBLE_8, packNibble)
	} else if (isPackable(str, /^[0-9A-F]+$/)) {
		writePacked(out, str, TAG.HEX_8, packHex)
	} else {
		const jid = decodeJid(str)
		if (jid) writeJid(out, jid)
		else writeRaw(out, str)
	}
}

function isPackable(str, pattern) {
	return str.length <= PACKED_MAX && pattern.test(str)
}

function packNibble(char) {
	if (char === '-') return 10
	if (char === '.') return 11
	if (char === '\0') return 15
	return char.charCodeAt(0) - 48
}

function packHex(char) {
	if (char === '\0') return 15
	const code = char.charCodeAt(0)
	return code <= 57 ? code - 48 : code - 55
}

function writePacked(out, str, tag, pack) {
	out.push(tag, Math.ceil(str.length / 2) | (str.length % 2 ? 0x80 : 0))
	for (let i = 0; i < str.length; i += 2) {
		out.push((pack(str[i]) << 4) | pack(str[i + 1] ?? '\0'))
	}
}

function writeJid(out, { user, server, device, domainType }) {
	if (device !== undefined) {
		out.push(TAG.AD_JID, domainType, device)
		writeString(out, user)
	} else {
		out.push(TAG.JID_PAIR)
		if (user.length) writeString(out, user)
		else out.push(TAG.LIST_EMPTY)
		writeString(out, server)
	}
}

// ---------------------------------------------------------------------------
// Decoding
// ---------------------------------------------------------------------------

/** Decodes a frame's plaintext: one flag byte (bit 1 = zlib), then the node. */
export function decodeFrame(buffer) {
	const body = buffer[0] & 2 ? inflateSync(buffer.subarray(1)) : buffer.subarray(1)
	return decodeNode(body)
}

export function decodeNode(buffer) {
	const reader = new Reader(buffer)
	const node = reader.node()
	if (reader.offset !== buffer.length) throw new Error('trailing bytes after node')
	return node
}

class Reader {
	constructor(buffer) {
		this.buffer = buffer
		this.offset = 0
	}

	need(n) {
		if (this.offset + n > this.buffer.length) throw new Error('end of stream')
	}

	byte() {
		this.need(1)
		return this.buffer[this.offset++]
	}

	bytes(n) {
		this.need(n)
		const value = this.buffer.subarray(this.offset, this.offset + n)
		this.offset += n
		return value
	}

	int(n) {
		let value = 0
		for (const b of this.bytes(n)) value = value * 256 + b
		return value
	}

	int20() {
		const [a, b, c] = this.bytes(3)
		return ((a & 0x0f) << 16) | (b << 8) | c
	}

	listSize(tag) {
		if (tag === TAG.LIST_EMPTY) return 0
		if (tag === TAG.LIST_8) return this.byte()
		if (tag === TAG.LIST_16) return this.int(2)
		throw new Error(`invalid list tag ${tag}`)
	}

	string(tag) {
		if (tag >= 1 && tag < SINGLE_BYTE_TOKENS.length) return SINGLE_BYTE_TOKENS[tag]
		if (tag >= TAG.DICTIONARY_0 && tag <= TAG.DICTIONARY_3) {
			const value = DOUBLE_BYTE_TOKENS[tag - TAG.DICTIONARY_0][this.byte()]
			if (value === undefined) throw new Error('invalid double-byte token')
			return value
		}

		switch (tag) {
			case TAG.LIST_EMPTY:
				return ''
			case TAG.BINARY_8:
				return this.bytes(this.byte()).toString('utf-8')
			case TAG.BINARY_20:
				return this.bytes(this.int20()).toString('utf-8')
			case TAG.BINARY_32:
				return this.bytes(this.int(4)).toString('utf-8')
			case TAG.JID_PAIR: {
				const user = this.string(this.byte())
				const server = this.string(this.byte())
				if (!server) throw new Error('invalid jid pair')
				return `${user}@${server}`
			}
			case TAG.AD_JID: {
				const domainType = this.byte()
				const device = this.byte()
				const user = this.string(this.byte())
				return encodeJid({ user, device, server: serverForDomain(domainType) })
			}
			case TAG.FB_JID: {
				const user = this.string(this.byte())
				const device = this.int(2)
				const server = this.string(this.byte())
				return `${user}:${device}@${server}`
			}
			case TAG.INTEROP_JID: {
				const user = this.string(this.byte())
				const device = this.int(2)
				const integrator = this.int(2)
				let server = 'interop'
				const before = this.offset
				try {
					server = this.string(this.byte())
				} catch {
					this.offset = before
				}

				return `${integrator}-${user}:${device}@${server}`
			}
			case TAG.NIBBLE_8:
			case TAG.HEX_8:
				return this.packed(tag)
			default:
				throw new Error(`invalid string tag ${tag}`)
		}
	}

	packed(tag) {
		const start = this.byte()
		let value = ''
		for (let i = 0; i < (start & 0x7f); i++) {
			const b = this.byte()
			value += unpack(tag, b >> 4) + unpack(tag, b & 0x0f)
		}

		return start & 0x80 ? value.slice(0, -1) : value
	}

	node() {
		const size = this.listSize(this.byte())
		const tag = this.string(this.byte())
		if (!size || !tag) throw new Error('invalid node')

		const attrs = {}
		for (let i = 0; i < (size - 1) >> 1; i++) {
			const key = this.string(this.byte())
			attrs[key] = this.string(this.byte())
		}

		if (size % 2 === 1) return { tag, attrs }

		const contentTag = this.byte()
		let content
		if (contentTag === TAG.LIST_EMPTY || contentTag === TAG.LIST_8 || contentTag === TAG.LIST_16) {
			content = []
			const count = this.listSize(contentTag)
			for (let i = 0; i < count; i++) content.push(this.node())
		} else if (contentTag === TAG.BINARY_8) {
			content = this.bytes(this.byte())
		} else if (contentTag === TAG.BINARY_20) {
			content = this.bytes(this.int20())
		} else if (contentTag === TAG.BINARY_32) {
			content = this.bytes(this.int(4))
		} else {
			content = this.string(contentTag)
		}

		return { tag, attrs, content }
	}
}

function unpack(tag, nibble) {
	if (tag === TAG.HEX_8) {
		if (nibble < 10) return String.fromCharCode(48 + nibble)
		return String.fromCharCode(55 + nibble)
	}

	if (nibble <= 9) return String.fromCharCode(48 + nibble)
	if (nibble === 10) return '-'
	if (nibble === 11) return '.'
	if (nibble === 15) return '\0'
	throw new Error(`invalid nibble ${nibble}`)
}

function serverForDomain(domainType) {
	switch (domainType) {
		case JID_DOMAIN.LID:
			return 'lid'
		case JID_DOMAIN.HOSTED:
			return 'hosted'
		case JID_DOMAIN.HOSTED_LID:
			return 'hosted.lid'
		default:
			return 's.whatsapp.net'
	}
}

// ---------------------------------------------------------------------------
// Reading nodes
// ---------------------------------------------------------------------------

export const children = (node, tag) =>
	Array.isArray(node?.content) ? node.content.filter(child => tag === undefined || child.tag === tag) : []

export const child = (node, tag) => children(node, tag)[0]

export const childBytes = (node, tag) => {
	const content = child(node, tag)?.content
	return content instanceof Uint8Array ? content : undefined
}
