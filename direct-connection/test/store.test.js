import { mkdtempSync, rmSync, statSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { Store, loadKey } from '../src/store.js'
import { randomBytes } from '../src/crypto.js'

let dir
let store

beforeEach(() => {
	dir = mkdtempSync(join(tmpdir(), 'linked-store-'))
	store = new Store(join(dir, 'store'), randomBytes(32))
})

afterEach(() => {
	store.close()
	rmSync(dir, { recursive: true, force: true })
})

describe('the auth store', () => {
	it('keeps buffers as buffers', () => {
		store.set('creds', 'current', { key: Buffer.from([1, 2, 3]), n: 4 })
		expect(store.get('creds', 'current')).toEqual({ key: Buffer.from([1, 2, 3]), n: 4 })
	})

	it('stores nothing readable on disk', () => {
		store.set('session', 'a', { secret: 'olá mundo' })
		const raw = store.db.prepare('SELECT value FROM kv').get().value
		expect(Buffer.from(raw).includes(Buffer.from('olá'))).toBe(false)
	})

	it('will not open a value moved to another slot', () => {
		store.set('pre-key', '1', { private: 'a' })
		const raw = store.db.prepare("SELECT value FROM kv WHERE id = '1'").get().value
		store.db.prepare("INSERT INTO kv (ns, id, value) VALUES ('pre-key', '2', ?)").run(raw)
		expect(() => store.get('pre-key', '2')).toThrow()
	})

	it('commits a transaction whole, or not at all', () => {
		expect(() =>
			store.transaction(() => {
				store.set('pre-key', '1', { a: 1 })
				store.set('creds', 'current', { next: 2 })
				throw new Error('crash between the two')
			}),
		).toThrow()
		expect(store.get('pre-key', '1')).toBeUndefined()
		expect(store.get('creds', 'current')).toBeUndefined()

		store.transaction(() => {
			store.set('pre-key', '1', { a: 1 })
			store.set('creds', 'current', { next: 2 })
		})
		expect(store.get('creds', 'current')).toEqual({ next: 2 })
	})

	it('refuses an asynchronous transaction, which could not be atomic', () => {
		expect(() => store.transaction(async () => {})).toThrow('synchronous')
	})

	it('keeps its directory and key to the owner', () => {
		expect(statSync(join(dir, 'store')).mode & 0o777).toBe(0o700)
		loadKey(join(dir, 'k'), { create: true })
		expect(statSync(join(dir, 'k')).mode & 0o777).toBe(0o600)
		expect(() => loadKey(join(dir, 'missing'))).toThrow('missing')
	})
})
