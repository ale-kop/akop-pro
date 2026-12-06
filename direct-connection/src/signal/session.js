// The Signal session layer, as WhatsApp speaks it: X3DH key agreement and the
// Double Ratchet, message format version 3. Receiving side only.
//
// Why this is ours and not @signalapp/libsignal-client's: Signal removed X3DH
// from libsignal — 0.106.1 requires a Kyber prekey in every bundle and its
// binary carries "X3DH no longer supported" — and WhatsApp still opens every
// session with X3DH. Signal's library cannot read a first message from any
// WhatsApp contact, so the session is implemented here, over the curve
// primitives in crypto.js.
//
// Written from Signal's published specifications and nothing else: "The X3DH
// Key Agreement Protocol" and "The Double Ratchet Algorithm" (signal.org/docs),
// instantiated with the parameters version 3 of the wire format fixes —
// X25519, SHA-256, HKDF with the info strings below, AES-256-CBC, an 8-byte
// HMAC — and the message layout in proto/wa.proto. No Signal library's source
// was used. The record keeps the shape earlier versions of this file wrote, so
// a session saved before this rewrite still decrypts after it.
//
// **There is no encrypt function, on purpose.** This client never sends a chat
// message, so it never needs a sending chain's message keys. The ratchet still
// derives a sending chain when it steps — the root key the *next* receiving
// chain comes from depends on it — but nothing here turns one into ciphertext.
//
// State is plain JSON (base64 strings), so the store persists it as it likes.
// `decrypt` works on a copy and returns the new record; the caller saves it
// only after the plaintext is in hand, so a forged or broken message never
// moves a ratchet.

import { timingSafeEqual } from 'node:crypto'
import { PreKeySignalMessage, SignalMessage, decode } from '../proto.js'
import { aesCbcDecrypt, curve, hkdf, hmacSha256, prefixed } from '../crypto.js'

export const VERSION = 3
const MAC_LENGTH = 8

/** How far ahead of a chain a message may be. */
const MAX_SKIP = 2000
/** Receiving chains kept per session; older ones are forgotten. */
const MAX_RECEIVING_CHAINS = 5
/** Unused message keys kept per chain, for messages that arrive out of order. */
const MAX_SKIPPED_KEYS = 2000
/** Superseded sessions kept per address, for messages still in flight to them. */
const MAX_ARCHIVED = 40

export class SignalError extends Error {
	constructor(code, message) {
		super(message)
		this.code = code
	}
}

export const NO_SESSION = 'no_session'
/** The one-time prekey the message names is not in our store. */
export const MISSING_PREKEY = 'missing_prekey'
export const MISSING_SIGNED_PREKEY = 'missing_signed_prekey'
export const BAD_MAC = 'bad_mac'
/** "Key used already or never filled": WhatsApp answers these with a 487 NACK. */
export const OLD_COUNTER = 'old_counter'
export const TOO_FAR_AHEAD = 'too_far_ahead'
export const MALFORMED = 'malformed'

// ---------------------------------------------------------------------------
// Bytes in the record
// ---------------------------------------------------------------------------

const toBase64 = bytes => Buffer.from(bytes).toString('base64')
const fromBase64 = text => Buffer.from(text, 'base64')

/**
 * How a public key is named in the record: its 33-byte wire form (type byte
 * first), base64. Chains are keyed by it, so both spellings of a key — with
 * and without the type byte — land on the same chain.
 */
const keyName = publicKey => toBase64(prefixed(Buffer.from(publicKey)))

const has = (message, field) => Object.prototype.hasOwnProperty.call(message, field)

// ---------------------------------------------------------------------------
// The protocol's key derivation functions
// ---------------------------------------------------------------------------

const ZEROS = Buffer.alloc(32)
/** X3DH's F: 32 bytes of 0xFF ahead of the DH outputs, for X25519. */
const X3DH_F = Buffer.alloc(32, 0xff)

/** X3DH's KDF: the session's first root key. */
const x3dhRootKey = dhOutputs => hkdf(Buffer.concat([X3DH_F, ...dhOutputs]), 32, { salt: ZEROS, info: 'WhisperText' })

/** KDF_RK: a DH output moves the root key and opens a chain. */
function kdfRoot(rootKey, dhOutput) {
	const okm = hkdf(dhOutput, 64, { salt: rootKey, info: 'WhisperRatchet' })
	return { rootKey: okm.subarray(0, 32), chainKey: okm.subarray(32, 64) }
}

/** KDF_CK, in two halves: the step's message-key seed, and the chain's next key. */
const chainSeed = chainKey => hmacSha256(chainKey, Buffer.from([0x01]))
const chainNext = chainKey => hmacSha256(chainKey, Buffer.from([0x02]))

/** A seed expands into the three things one message needs. */
function messageKeysFrom(seed) {
	const okm = hkdf(seed, 80, { salt: ZEROS, info: 'WhisperMessageKeys' })
	return { encryptionKey: okm.subarray(0, 32), macKey: okm.subarray(32, 64), iv: okm.subarray(64, 80) }
}

// ---------------------------------------------------------------------------
// The wire format
// ---------------------------------------------------------------------------

function checkVersion(data) {
	if (!data.length) throw new SignalError(MALFORMED, 'empty message')
	const major = data[0] >> 4
	if (major !== VERSION) throw new SignalError(MALFORMED, `unsupported message version ${major}`)
}

/**
 * A SignalMessage as it travels: a version byte, the protobuf, then the first
 * eight bytes of an HMAC over both identities and everything before it.
 */
function readSignalMessage(bytes) {
	const data = Buffer.from(bytes)
	checkVersion(data)
	if (data.length <= 1 + MAC_LENGTH) throw new SignalError(MALFORMED, 'message too short')

	const authenticated = data.subarray(0, data.length - MAC_LENGTH)
	let fields
	try {
		fields = decode(SignalMessage, authenticated.subarray(1))
	} catch (error) {
		throw new SignalError(MALFORMED, error.message)
	}
	if (!fields.ratchetKey?.length || !fields.ciphertext?.length) {
		throw new SignalError(MALFORMED, 'message without a ratchet key or ciphertext')
	}

	return {
		authenticated,
		mac: data.subarray(data.length - MAC_LENGTH),
		ratchetKey: Buffer.from(fields.ratchetKey),
		counter: fields.counter ?? 0,
		previousCounter: fields.previousCounter ?? 0,
		ciphertext: Buffer.from(fields.ciphertext),
	}
}

function readPreKeyMessage(bytes) {
	const data = Buffer.from(bytes)
	checkVersion(data)
	let fields
	try {
		fields = decode(PreKeySignalMessage, data.subarray(1))
	} catch (error) {
		throw new SignalError(MALFORMED, error.message)
	}
	if (!fields.baseKey?.length || !fields.identityKey?.length || !fields.message?.length || !has(fields, 'signedPreKeyId')) {
		throw new SignalError(MALFORMED, 'first message without its keys')
	}
	return fields
}

// ---------------------------------------------------------------------------
// Records
//
// record   { sessions: [session] }, at most one with `closed: null` (the open one)
// session  { baseKey, registrationId, remoteIdentityKey, rootKey,
//            ourRatchet: { private, public }, theirRatchetKey, previousCounter,
//            chains: { [keyName]: chain }, closed, created, used }
// chain    { type: 'receiving' | 'sending', counter, key, messageKeys: { [n]: seed }, added }
//
// `chain.counter` is the index of the last message key derived (-1 for none),
// `chain.key` the chain key that derives the next one, or null once the chain
// can carry nothing further. `messageKeys` holds the seeds of keys derived but
// not yet used.
// ---------------------------------------------------------------------------

export const emptyRecord = () => ({ sessions: [] })

const copyOf = record => JSON.parse(JSON.stringify(record ?? emptyRecord()))

const openSessionOf = record => record.sessions.find(session => session.closed === null)

/** Closes a session, keeping it for late messages, and forgets the oldest past the limit. */
function archive(record, session) {
	session.closed = Date.now()
	const archived = record.sessions.filter(s => s.closed !== null).sort((a, b) => a.closed - b.closed)
	for (const stale of archived.slice(0, Math.max(0, archived.length - MAX_ARCHIVED))) {
		record.sessions.splice(record.sessions.indexOf(stale), 1)
	}
}

/** The registration id of the address's open session, as a retry receipt names it. */
export const registrationIdOf = record => (record ? openSessionOf(record)?.registrationId : undefined)

// ---------------------------------------------------------------------------
// X3DH, as the responder
// ---------------------------------------------------------------------------

/**
 * The session a first message opens. The DH outputs go in the order the X3DH
 * specification gives them, from the initiator's side: DH(IK_A, SPK_B),
 * DH(EK_A, IK_B), DH(EK_A, SPK_B) and, when one was used, DH(EK_A, OPK_B).
 */
function respondTo(first, { identity, signedPreKey, oneTimePreKey }) {
	const dhOutputs = [
		curve.sharedKey(signedPreKey.private, first.identityKey),
		curve.sharedKey(identity.private, first.baseKey),
		curve.sharedKey(signedPreKey.private, first.baseKey),
	]
	if (oneTimePreKey) dhOutputs.push(curve.sharedKey(oneTimePreKey.private, first.baseKey))

	const now = Date.now()
	return {
		baseKey: keyName(first.baseKey),
		registrationId: first.registrationId,
		remoteIdentityKey: keyName(first.identityKey),
		rootKey: toBase64(x3dhRootKey(dhOutputs)),
		// The responder's first ratchet key pair is its signed prekey. The
		// initiator's first message names its own ratchet key, so the first
		// DH ratchet step happens on reading it.
		ourRatchet: { private: toBase64(signedPreKey.private), public: keyName(signedPreKey.public) },
		theirRatchetKey: keyName(first.baseKey),
		previousCounter: 0,
		chains: {},
		closed: null,
		created: now,
		used: now,
	}
}

// ---------------------------------------------------------------------------
// The Double Ratchet, receiving
// ---------------------------------------------------------------------------

function openChain(session, name, chainKey, type) {
	if (session.chains[name]) throw new SignalError(MALFORMED, 'chain already exists')
	const order = Object.values(session.chains).map(chain => chain.added ?? 0)
	session.chains[name] = {
		type,
		counter: -1,
		key: toBase64(chainKey),
		messageKeys: {},
		added: order.length ? Math.max(...order) + 1 : 0,
	}
}

/** Derives a chain's message keys up to `counter`, keeping each seed until it is used. */
function advance(chain, counter) {
	if (counter <= chain.counter) return
	if (chain.key === null) throw new SignalError(OLD_COUNTER, 'chain closed')
	if (counter - chain.counter > MAX_SKIP) throw new SignalError(TOO_FAR_AHEAD, `${counter - chain.counter} messages ahead`)

	let chainKey = fromBase64(chain.key)
	while (chain.counter < counter) {
		chain.counter += 1
		chain.messageKeys[chain.counter] = toBase64(chainSeed(chainKey))
		chainKey = chainNext(chainKey)
	}
	chain.key = toBase64(chainKey)

	const kept = Object.keys(chain.messageKeys).map(Number).sort((a, b) => a - b)
	for (const stale of kept.slice(0, Math.max(0, kept.length - MAX_SKIPPED_KEYS))) delete chain.messageKeys[stale]
}

/** Forgets the oldest receiving chains past the limit. */
function forgetOldChains(session) {
	const receiving = Object.entries(session.chains)
		.filter(([, chain]) => chain.type === 'receiving')
		.sort(([, a], [, b]) => (a.added ?? 0) - (b.added ?? 0))
	for (const [name] of receiving.slice(0, Math.max(0, receiving.length - MAX_RECEIVING_CHAINS))) {
		delete session.chains[name]
	}
}

/**
 * The DH ratchet step a new ratchet key from the other side calls for. The
 * chain they are leaving is filled up to the count they say they sent on it,
 * so late messages on it can still be read, and then closed.
 */
function stepTo(session, theirRatchetKey, previousCounter) {
	const theirs = keyName(theirRatchetKey)
	if (session.chains[theirs]) return

	const leaving = session.chains[session.theirRatchetKey]
	if (leaving?.type === 'receiving') {
		advance(leaving, previousCounter)
		leaving.key = null
	}

	const received = kdfRoot(fromBase64(session.rootKey), curve.sharedKey(fromBase64(session.ourRatchet.private), theirRatchetKey))
	openChain(session, theirs, received.chainKey, 'receiving')

	const ourOldChain = session.chains[session.ourRatchet.public]
	if (ourOldChain) {
		session.previousCounter = ourOldChain.counter
		delete session.chains[session.ourRatchet.public]
	}

	const ours = curve.generateKeyPair()
	const sent = kdfRoot(received.rootKey, curve.sharedKey(ours.private, theirRatchetKey))
	session.ourRatchet = { private: toBase64(ours.private), public: keyName(ours.public) }
	openChain(session, session.ourRatchet.public, sent.chainKey, 'sending')

	session.rootKey = toBase64(sent.rootKey)
	session.theirRatchetKey = theirs
	forgetOldChains(session)
}

/** Reads one SignalMessage with one session, changing that session only if it succeeds. */
function readWith(session, message, ourIdentityPublic) {
	stepTo(session, message.ratchetKey, message.previousCounter)

	const chain = session.chains[keyName(message.ratchetKey)]
	if (chain?.type !== 'receiving') throw new SignalError(MALFORMED, 'not a receiving chain')
	advance(chain, message.counter)

	const seed = chain.messageKeys[message.counter]
	if (seed === undefined) throw new SignalError(OLD_COUNTER, 'Key used already or never filled')
	delete chain.messageKeys[message.counter]

	const keys = messageKeysFrom(fromBase64(seed))
	const mac = hmacSha256(
		keys.macKey,
		Buffer.concat([fromBase64(session.remoteIdentityKey), prefixed(Buffer.from(ourIdentityPublic)), message.authenticated]),
	).subarray(0, MAC_LENGTH)
	if (!timingSafeEqual(mac, message.mac)) throw new SignalError(BAD_MAC, 'bad mac')

	let plaintext
	try {
		plaintext = aesCbcDecrypt(message.ciphertext, keys.encryptionKey, keys.iv)
	} catch (error) {
		throw new SignalError(MALFORMED, error.message)
	}
	session.used = Date.now()
	return plaintext
}

// ---------------------------------------------------------------------------
// Entry points
// ---------------------------------------------------------------------------

/**
 * A `msg`: tries the open session first, then the archived ones, most recent
 * first. Returns { record, plaintext }; throws a SignalError otherwise — the
 * open session's, when every session failed.
 */
export function decryptMessage(record, bytes, { identity }) {
	const message = readSignalMessage(bytes)
	const sessions = (record ?? emptyRecord()).sessions
	if (!sessions.length) throw new SignalError(NO_SESSION, 'no session')

	const order = sessions
		.map((session, index) => ({ session, index }))
		.sort((a, b) => {
			if (a.session.closed === null) return -1
			if (b.session.closed === null) return 1
			return b.session.used - a.session.used
		})

	let firstFailure
	for (const { index } of order) {
		const next = copyOf(record)
		try {
			return { record: next, plaintext: readWith(next.sessions[index], message, identity.public) }
		} catch (error) {
			if (!(error instanceof SignalError)) throw error
			firstFailure ??= error
		}
	}
	throw firstFailure
}

/**
 * A `pkmsg`: the sender's first message under a new session. Returns
 * { record, plaintext, usedPreKeyId, identityKey } — the caller removes that
 * one-time prekey in the same commit that saves the record.
 *
 * The sender wraps every message in one until it hears back, so a session the
 * record already holds for this base key reads it as an ordinary message.
 *
 * @param keys { identity, signedPreKey(id) => pair|undefined, preKey(id) => pair|undefined }
 */
export function decryptPreKeyMessage(record, bytes, keys) {
	const first = readPreKeyMessage(bytes)
	const message = readSignalMessage(first.message)
	const next = copyOf(record)

	const known = next.sessions.find(session => session.baseKey === keyName(first.baseKey))
	if (known) {
		const plaintext = readWith(known, message, keys.identity.public)
		return { record: next, plaintext, usedPreKeyId: undefined, identityKey: Buffer.from(first.identityKey) }
	}

	const signedPreKey = keys.signedPreKey(first.signedPreKeyId)
	if (!signedPreKey) throw new SignalError(MISSING_SIGNED_PREKEY, `no signed prekey ${first.signedPreKeyId}`)

	let oneTimePreKey
	let usedPreKeyId
	if (has(first, 'preKeyId')) {
		oneTimePreKey = keys.preKey(first.preKeyId)
		if (!oneTimePreKey) throw new SignalError(MISSING_PREKEY, `no prekey ${first.preKeyId}`)
		usedPreKeyId = first.preKeyId
	}

	const session = respondTo(first, { identity: keys.identity, signedPreKey, oneTimePreKey })
	const plaintext = readWith(session, message, keys.identity.public)

	const open = openSessionOf(next)
	if (open) archive(next, open)
	next.sessions.push(session)

	return { record: next, plaintext, usedPreKeyId, identityKey: Buffer.from(first.identityKey) }
}
