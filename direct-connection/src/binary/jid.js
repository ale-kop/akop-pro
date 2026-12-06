// JIDs: `user[_agent][:device]@server`. A phone number lives on
// s.whatsapp.net; the same person may also appear under a LID (`@lid`), an
// opaque id that does not reveal the number. Read from the reference's
// src/WABinary/jid-utils.ts (baileys@7.0.0-rc14).

export const JID_DOMAIN = { WHATSAPP: 0, LID: 1, HOSTED: 128, HOSTED_LID: 129 }

export const SERVER = 's.whatsapp.net'

export function decodeJid(jid) {
	if (typeof jid !== 'string') return undefined
	const at = jid.indexOf('@')
	if (at < 0) return undefined

	const server = jid.slice(at + 1)
	const [userAgent, device] = jid.slice(0, at).split(':')
	const [user, agent] = userAgent.split('_')

	let domainType = JID_DOMAIN.WHATSAPP
	if (server === 'lid') domainType = JID_DOMAIN.LID
	else if (server === 'hosted') domainType = JID_DOMAIN.HOSTED
	else if (server === 'hosted.lid') domainType = JID_DOMAIN.HOSTED_LID
	else if (agent) domainType = Number.parseInt(agent, 10)

	return { user, server, domainType, device: device ? Number(device) : undefined }
}

export function encodeJid({ user, server, device }) {
	return `${user ?? ''}${device ? `:${device}` : ''}@${server}`
}

/** The account a JID belongs to, without the device: `5511…@s.whatsapp.net`. */
export function bareJid(jid) {
	const decoded = decodeJid(jid)
	if (!decoded) return ''
	return `${decoded.user}@${decoded.server === 'c.us' ? SERVER : decoded.server}`
}

export const sameUser = (a, b) => {
	const x = decodeJid(a)
	return x !== undefined && x.user === decodeJid(b)?.user
}

export const isUser = jid => typeof jid === 'string' && (jid.endsWith('@s.whatsapp.net') || jid.endsWith('@lid'))
export const isLid = jid => typeof jid === 'string' && jid.endsWith('@lid')
export const isGroup = jid => typeof jid === 'string' && jid.endsWith('@g.us')
export const isBroadcast = jid => typeof jid === 'string' && jid.endsWith('@broadcast')
export const isNewsletter = jid => typeof jid === 'string' && jid.endsWith('@newsletter')
