// What the Signal layer reads and writes, over the store: our creds, one-time
// prekeys, one session record per remote device, and the LID ↔ number map.
//
// A remote device's address is `user.device@server`. The same person can
// reach us under their number (`@s.whatsapp.net`) or their LID (`@lid`);
// once we know both, sessions live under the LID, as the reference keeps them
// (Utils/decode-wa-message.ts getDecryptionJid, Signal/libsignal.ts
// migrateSession).

import { curve, bigEndian } from '../crypto.js'
import { decodeJid } from '../binary/jid.js'

const NS = { creds: 'creds', preKey: 'pre-key', session: 'session', lid: 'lid-for-pn', pn: 'pn-for-lid', signedPreKey: 'signed-pre-key' }

/** How many one-time prekeys go up at first login, and the floor below which we top up (reference: Defaults). */
export const INITIAL_PREKEY_COUNT = 812
export const MIN_PREKEY_COUNT = 5

export function address(jid) {
	const decoded = decodeJid(jid)
	if (!decoded?.user) return undefined
	const server = decoded.server === 'c.us' ? 's.whatsapp.net' : decoded.server
	return `${decoded.user}.${decoded.device ?? 0}@${server}`
}

export class Keys {
	constructor(store) {
		this.store = store
	}

	creds() {
		return this.store.get(NS.creds, 'current')
	}

	saveCreds(creds) {
		this.store.set(NS.creds, 'current', creds)
	}

	/** The key bundle the session layer decrypts a first message with. */
	signalKeys(creds) {
		return {
			identity: creds.signedIdentityKey,
			signedPreKey: id =>
				id === creds.signedPreKey.keyId ? creds.signedPreKey.keyPair : this.store.get(NS.signedPreKey, id)?.keyPair,
			preKey: id => this.store.get(NS.preKey, id),
		}
	}

	session(addr) {
		return this.store.get(NS.session, addr)
	}

	saveSession(addr, record) {
		this.store.set(NS.session, addr, record)
	}

	removePreKey(id) {
		this.store.set(NS.preKey, id, null)
	}

	/** The LID user a number user is known by, if the server ever told us. */
	lidFor(pnUser) {
		return this.store.get(NS.lid, pnUser)
	}

	rememberLid(pnUser, lidUser) {
		if (!pnUser || !lidUser) return
		if (this.lidFor(pnUser) !== lidUser) this.store.set(NS.lid, pnUser, lidUser)
		if (this.pnFor(lidUser) !== pnUser) this.store.set(NS.pn, lidUser, pnUser)
	}

	/** The number a LID user belongs to, if the server or the history ever said. */
	pnFor(lidUser) {
		return this.store.get(NS.pn, lidUser)
	}

	/**
	 * Generates the prekeys needed to have `count` not yet uploaded, advances
	 * the creds' counters, and returns the upload iq. Keys and counters commit
	 * together: a crash between them is how a client ends up re-using an id the
	 * server already handed to a sender.
	 */
	preKeyUpload(count) {
		return this.store.transaction(() => {
			const creds = this.creds()
			const available = creds.nextPreKeyId - creds.firstUnuploadedPreKeyId
			for (let id = creds.nextPreKeyId; id < creds.nextPreKeyId + Math.max(0, count - available); id++) {
				this.store.set(NS.preKey, id, curve.generateKeyPair())
			}

			const first = creds.firstUnuploadedPreKeyId
			const ids = Array.from({ length: count }, (_, i) => first + i)
			const keys = ids.map(id => ({
				tag: 'key',
				attrs: {},
				content: [
					{ tag: 'id', attrs: {}, content: bigEndian(id, 3) },
					{ tag: 'value', attrs: {}, content: this.store.get(NS.preKey, id).public },
				],
			}))

			creds.nextPreKeyId = Math.max(creds.nextPreKeyId, first + count)
			creds.firstUnuploadedPreKeyId = first + count
			this.saveCreds(creds)

			return {
				tag: 'iq',
				attrs: { xmlns: 'encrypt', type: 'set', to: 's.whatsapp.net' },
				content: [
					{ tag: 'registration', attrs: {}, content: bigEndian(creds.registrationId) },
					{ tag: 'type', attrs: {}, content: Buffer.from([5]) },
					{ tag: 'identity', attrs: {}, content: creds.signedIdentityKey.public },
					{ tag: 'list', attrs: {}, content: keys },
					signedPreKeyNode(creds.signedPreKey),
				],
			}
		})
	}

	/** One fresh prekey for a retry receipt's key bundle, committed before it is sent. */
	oneFreshPreKey() {
		return this.store.transaction(() => {
			const creds = this.creds()
			const id = creds.nextPreKeyId
			const pair = curve.generateKeyPair()
			this.store.set(NS.preKey, id, pair)
			creds.nextPreKeyId = id + 1
			creds.firstUnuploadedPreKeyId = Math.max(creds.firstUnuploadedPreKeyId, id + 1)
			this.saveCreds(creds)
			return { id, pair, creds }
		})
	}
}

export function signedPreKeyNode(signed) {
	return {
		tag: 'skey',
		attrs: {},
		content: [
			{ tag: 'id', attrs: {}, content: bigEndian(signed.keyId, 3) },
			{ tag: 'value', attrs: {}, content: signed.keyPair.public },
			{ tag: 'signature', attrs: {}, content: signed.signature },
		],
	}
}
