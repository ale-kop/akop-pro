// Every session in the process, and the fleet's own record: which sessions
// exist, their status, their event trail, and whether the fleet is stopped.
//
// The registry is a store of its own (`fleet/`), apart from the sessions':
// a session's store is wiped when it ends, and its record and events must
// outlive that so Laravel can still read how it ended.

import { join } from 'node:path'
import { Store, loadKey } from '../store.js'
import { LIVE, Session, describe } from './session.js'

const EVENTS_KEPT = 500
const STAGGER_MS = 3_000

export class Registry {
	constructor(home) {
		this.store = new Store(join(home, 'fleet'), loadKey(join(home, 'fleet.key'), { create: true }))
	}

	device(id) {
		return this.store.get('device', id)
	}

	devices() {
		return this.store.all('device').map(([, record]) => record)
	}

	saveDevice(id, record) {
		this.store.set('device', id, record)
	}

	/** Appends to a session's trail; `seq` is what Laravel resumes reading from. */
	event(id, type, data = {}) {
		this.store.transaction(() => {
			const seq = (this.store.get('event-seq', id) ?? 0) + 1
			this.store.set('event-seq', id, seq)
			this.store.set(`events:${id}`, String(seq).padStart(10, '0'), { seq, type, data, at: Date.now() })
			if (seq > EVENTS_KEPT) this.store.set(`events:${id}`, String(seq - EVENTS_KEPT).padStart(10, '0'), null)
		})
	}

	events(id, after = 0) {
		return this.store
			.all(`events:${id}`)
			.map(([, event]) => event)
			.filter(event => event.seq > after)
			.sort((a, b) => a.seq - b.seq)
	}

	fleetState() {
		return this.store.get('fleet', 'state') ?? { stopped: false }
	}

	setFleetState(state) {
		this.store.set('fleet', 'state', state)
	}

	close() {
		this.store.close()
	}
}

export class Fleet {
	constructor({ home, revision, config, logger, createClient, download, timers = globalThis }) {
		this.home = home
		this.revision = revision
		this.config = config
		this.logger = logger
		this.createClient = createClient
		this.download = download
		this.timers = timers
		this.registry = new Registry(home)
		this.sessions = new Map()
	}

	session(id) {
		const key = String(id)
		if (!this.sessions.has(key)) {
			this.sessions.set(
				key,
				new Session({
					id: key,
					home: this.home,
					registry: this.registry,
					fleet: { stopped: () => this.stopped(), stopAll: reason => this.stopAll(reason) },
					revision: this.revision,
					config: this.config,
					logger: this.logger,
					createClient: this.createClient,
					download: this.download,
					timers: this.timers,
				}),
			)
		}
		return this.sessions.get(key)
	}

	stopped() {
		return this.registry.fleetState().stopped
	}

	/**
	 * Reconnects every session that was live when the process last stopped,
	 * a few seconds apart: a fleet reconnecting all at once from one address is
	 * a fingerprint of its own.
	 */
	start() {
		if (this.stopped()) {
			this.logger.warn('fleet stopped; not reconnecting', { reason: this.registry.fleetState().reason })
			return
		}
		this.registry
			.devices()
			.filter(record => LIVE.has(record.status))
			.forEach((record, index) => this.timers.setTimeout(() => this.session(record.id).connect(), index * STAGGER_MS))
	}

	/** A 403 anywhere, or a person: every socket ends, creds kept, nothing reconnects until resumed. */
	stopAll(reason) {
		this.registry.setFleetState({ stopped: true, reason, at: Date.now() })
		this.logger.error('fleet stop', { reason })
		for (const session of this.sessions.values()) if (session.status !== 'ended') session.pause('fleet_stop')
	}

	/** Only a person clears a fleet stop; the sessions come back staggered. */
	resumeAll() {
		this.registry.setFleetState({ stopped: false, reason: null, at: Date.now() })
		this.registry
			.devices()
			.filter(record => record.status === 'degraded' && record.reason === 'fleet_stop')
			.forEach((record, index) => this.timers.setTimeout(() => this.session(record.id).resume(), index * STAGGER_MS))
	}

	describe() {
		return {
			stopped: this.registry.fleetState(),
			sessions: this.registry.devices().map(record => this.sessions.get(String(record.id))?.describe() ?? describe(record)),
		}
	}

	shutdown() {
		for (const session of this.sessions.values()) session.shutdown()
		this.registry.close()
	}
}
