// The auth store: creds, Signal keys and sessions, in one SQLite file.
//
// This is the most sensitive thing the product holds — whoever has it can
// read and send as the seller — so:
//
// - Every value is sealed with AES-256-GCM under a key that lives in its own
//   file, readable only by the sidecar's OS user. The slot (`ns:id`) is the
//   additional data, so a value cannot be moved to another slot and still open.
// - Writes are synchronous (`node:sqlite`, `synchronous = FULL`) and grouped:
//   `transaction(fn)` commits everything `fn` set as one unit, or nothing. A
//   prekey upload advances the creds' counters in the same commit that stores
//   the keys, and a decrypted message's ratchet is saved in the same commit
//   that records the message — which is what lets the receipt wait for it.
// - Nothing here is ever restored from a backup (see direct-connection/README.md,
//   "Storage and secrets").

import { chmodSync, existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'
import { DatabaseSync } from 'node:sqlite'
import { aesGcmDecrypt, aesGcmEncrypt, randomBytes } from './crypto.js'

const KEY_LENGTH = 32
const IV_LENGTH = 12

/** JSON that keeps Buffers: `{ "$b": base64 }`. */
const serialize = value =>
	JSON.stringify(value, (_, v) => (v?.type === 'Buffer' && Array.isArray(v.data) ? { $b: Buffer.from(v.data).toString('base64') } : v))

const deserialize = text => JSON.parse(text, (_, v) => (v && typeof v === 'object' && typeof v.$b === 'string' ? Buffer.from(v.$b, 'base64') : v))

/**
 * Reads the store key, or creates it when `create` is set and none exists.
 * The key never comes from Laravel's environment: an encrypted .env is
 * decrypted to plaintext readable by PHP, which would put the key beside the data.
 */
export function loadKey(path, { create = false } = {}) {
	if (!existsSync(path)) {
		if (!create) throw new Error('store key missing')
		writeFileSync(path, randomBytes(KEY_LENGTH), { mode: 0o600, flag: 'wx' })
	}

	const key = readFileSync(path)
	if (key.length !== KEY_LENGTH) throw new Error('store key has the wrong length')
	return key
}

export class Store {
	/**
	 * @param dir a directory only the sidecar's OS user can read (created 0700)
	 * @param key 32 bytes, from loadKey()
	 */
	constructor(dir, key) {
		mkdirSync(dir, { recursive: true, mode: 0o700 })
		chmodSync(dir, 0o700)

		this.key = key
		this.db = new DatabaseSync(join(dir, 'store.db'))
		this.db.exec(`
			PRAGMA journal_mode = WAL;
			PRAGMA synchronous = FULL;
			CREATE TABLE IF NOT EXISTS kv (ns TEXT NOT NULL, id TEXT NOT NULL, value BLOB NOT NULL, PRIMARY KEY (ns, id));
		`)
		this.selectOne = this.db.prepare('SELECT value FROM kv WHERE ns = ? AND id = ?')
		this.selectAll = this.db.prepare('SELECT id, value FROM kv WHERE ns = ?')
		this.upsert = this.db.prepare('INSERT INTO kv (ns, id, value) VALUES (?, ?, ?) ON CONFLICT (ns, id) DO UPDATE SET value = excluded.value')
		this.remove = this.db.prepare('DELETE FROM kv WHERE ns = ? AND id = ?')
		this.depth = 0
	}

	seal(ns, id, value) {
		const iv = randomBytes(IV_LENGTH)
		return Buffer.concat([iv, aesGcmEncrypt(Buffer.from(serialize(value)), this.key, iv, Buffer.from(`${ns}:${id}`))])
	}

	open(ns, id, sealed) {
		const bytes = Buffer.from(sealed)
		const plain = aesGcmDecrypt(bytes.subarray(IV_LENGTH), this.key, bytes.subarray(0, IV_LENGTH), Buffer.from(`${ns}:${id}`))
		return deserialize(plain.toString())
	}

	get(ns, id) {
		const row = this.selectOne.get(ns, String(id))
		return row ? this.open(ns, String(id), row.value) : undefined
	}

	all(ns) {
		return this.selectAll.all(ns).map(row => [row.id, this.open(ns, row.id, row.value)])
	}

	/** Sets, or deletes with `undefined`/`null`. Outside a transaction it commits at once. */
	set(ns, id, value) {
		const key = String(id)
		if (value === undefined || value === null) this.remove.run(ns, key)
		else this.upsert.run(ns, key, this.seal(ns, key, value))
	}

	/**
	 * Runs `fn` and commits what it wrote as one unit. Nested calls join the
	 * outer one. A failed commit throws: the caller stops rather than carrying
	 * on with memory the disk does not have.
	 */
	transaction(fn) {
		if (this.depth > 0) return fn()

		this.db.exec('BEGIN IMMEDIATE')
		this.depth++
		try {
			const result = fn()
			if (result instanceof Promise) throw new Error('store transactions are synchronous')
			this.db.exec('COMMIT')
			return result
		} catch (error) {
			this.db.exec('ROLLBACK')
			throw error
		} finally {
			this.depth--
		}
	}

	/** Forgets everything: the session ended. */
	wipe() {
		this.db.exec('DELETE FROM kv')
	}

	close() {
		this.db.close()
	}
}
