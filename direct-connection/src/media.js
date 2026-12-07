// Encrypted media: fetched from WhatsApp's media hosts through the tunnel,
// checked and decrypted. The history sync payload is one; the image, voice
// note or document a customer sent is the other (phase 1, step 3).
//
// Read from the reference's Utils/messages-media.ts (getMediaKeys,
// downloadContentFromMessage) and Utils/history.ts.

import { createHash, timingSafeEqual } from 'node:crypto'
import { aesCbcDecrypt, hkdf, hmacSha256 } from './crypto.js'
import { httpsGet } from './net/tunnel.js'

const MEDIA_HOST = 'mmg.whatsapp.net'

/**
 * The address of an encrypted file, or null when `directPath` would name
 * another host. The path is the sender's: pasted after the host,
 * `@evil.example/x` is a user name for evil.example and `.evil.example/x` a
 * longer host, and the sidecar would fetch from wherever the sender said.
 */
export function mediaUrl(directPath) {
	if (typeof directPath !== 'string' || !directPath.startsWith('/')) return null
	const url = URL.parse(`https://${MEDIA_HOST}${directPath}`)
	return url?.host === MEDIA_HOST ? url.href : null
}

const INFO = { history: 'WhatsApp History Keys', image: 'WhatsApp Image Keys', audio: 'WhatsApp Audio Keys', document: 'WhatsApp Document Keys' }

export function mediaKeys(mediaKey, type) {
	const expanded = hkdf(Buffer.from(mediaKey), 112, { info: INFO[type] })
	return { iv: expanded.subarray(0, 16), cipherKey: expanded.subarray(16, 48), macKey: expanded.subarray(48, 80) }
}

/** file = ciphertext ‖ mac(10); the mac is HMAC-SHA256(macKey, iv ‖ ciphertext), truncated. */
export function decryptMedia(file, mediaKey, type, { fileEncSha256 } = {}) {
	if (fileEncSha256?.length && !createHash('sha256').update(file).digest().equals(Buffer.from(fileEncSha256))) {
		throw new Error('media hash mismatch')
	}

	const { iv, cipherKey, macKey } = mediaKeys(mediaKey, type)
	const ciphertext = file.subarray(0, file.length - 10)
	const mac = hmacSha256(macKey, Buffer.concat([iv, ciphertext])).subarray(0, 10)
	if (!timingSafeEqual(mac, file.subarray(file.length - 10))) throw new Error('media mac mismatch')
	return aesCbcDecrypt(ciphertext, cipherKey, iv)
}

export class MediaDownloadError extends Error {
	constructor(status) {
		super(`media download answered ${status}`)
		this.status = status
	}

	/** The host no longer has the file: retrying will not bring it back (a reupload request would). */
	get gone() {
		return this.status === 404 || this.status === 410
	}
}

export async function downloadMedia({ directPath, mediaKey, fileEncSha256 }, type, { proxy, maxBytes } = {}) {
	const url = mediaUrl(directPath)
	if (!url) throw new Error('media path refused')

	const response = await httpsGet(url, {
		proxy,
		headers: { Origin: 'https://web.whatsapp.com' },
		...(maxBytes ? { maxBytes } : {}),
	})
	if (response.status !== 200) throw new MediaDownloadError(response.status)
	return decryptMedia(response.body, mediaKey, type, { fileEncSha256 })
}
