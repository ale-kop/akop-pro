// Who we say we are, inside the Noise handshake: a registration on the first
// connection, a login on every one after.
//
// Read from the reference's Utils/validate-connection.ts (baileys@7.0.0-rc14).
// Two deliberate differences: the country is BR, not the reference's default
// US, so the fleet's fingerprint is as Brazilian as its sellers; and the
// browser tuple is a parameter, because it is both the name the phone shows
// and what decides how much history is offered (README.md, decision 3).

import { createHash } from 'node:crypto'
import { ClientPayload, DeviceProps, encode } from './proto.js'
import { bigEndian } from './crypto.js'

const PLATFORM_WEB = 14
const WEB_SUB_PLATFORM = { browser: 0, 'Mac OS': 3, Windows: 4 }
const DEVICE_PLATFORM_TYPE = { CHROME: 1, FIREFOX: 2, IE: 3, OPERA: 4, SAFARI: 5, EDGE: 6, DESKTOP: 7 }
const KEY_BUNDLE_TYPE = Buffer.from([5])

/**
 * @param browser [os, browser, osVersion], e.g. ['Mac OS', 'Desktop', '14.4.1']
 * @param version [2, 3000, revision] — WhatsApp Web's current client revision
 */
function common({ browser, version, fullHistory }) {
	const [os, name] = browser
	const desktop = fullHistory && name === 'Desktop' && WEB_SUB_PLATFORM[os] !== undefined

	return {
		connectType: 1, // WIFI_UNKNOWN
		connectReason: 1, // USER_ACTIVATED
		userAgent: {
			platform: PLATFORM_WEB,
			appVersion: { primary: version[0], secondary: version[1], tertiary: version[2] },
			mcc: '000',
			mnc: '000',
			osVersion: '0.1',
			device: 'Desktop',
			osBuildNumber: '0.1',
			releaseChannel: 0,
			localeLanguageIso6391: 'pt',
			localeCountryIso31661Alpha2: 'BR',
		},
		webInfo: { webSubPlatform: desktop ? WEB_SUB_PLATFORM[os] : WEB_SUB_PLATFORM.browser },
	}
}

/** Every connection after pairing. */
export function loginPayload(creds, config) {
	const [userDevice] = creds.me.id.split('@')
	const [user, device] = userDevice.split(':')
	return encode(ClientPayload, {
		...common(config),
		passive: true,
		pull: true,
		username: Number(user),
		device: Number(device ?? 0),
		lidDbMigrated: false,
	})
}

/** The first connection: offers our keys to be vouched for by the phone. */
export function registrationPayload(creds, config) {
	const deviceProps = encode(DeviceProps, {
		os: config.browser[0],
		platformType: DEVICE_PLATFORM_TYPE[config.browser[1].toUpperCase()] ?? DEVICE_PLATFORM_TYPE.CHROME,
		requireFullSync: Boolean(config.fullHistory),
		historySyncConfig: {
			storageQuotaMb: 10240,
			inlineInitialPayloadInE2EeMsg: true,
			supportCallLogHistory: false,
			supportBotUserAgentChatHistory: true,
			supportCagReactionsAndPolls: true,
			supportBizHostedMsg: true,
			supportRecentSyncChunkMessageCountTuning: true,
			supportHostedGroupMsg: true,
			supportFbidBotChatHistory: true,
			supportMessageAssociation: true,
			supportGroupHistory: false,
		},
		version: { primary: 10, secondary: 15, tertiary: 7 },
	})

	return encode(ClientPayload, {
		...common(config),
		passive: false,
		pull: false,
		devicePairingData: {
			buildHash: createHash('md5').update(config.version.join('.')).digest(),
			deviceProps,
			eRegid: bigEndian(creds.registrationId),
			eKeytype: KEY_BUNDLE_TYPE,
			eIdent: creds.signedIdentityKey.public,
			eSkeyId: bigEndian(creds.signedPreKey.keyId, 3),
			eSkeyVal: creds.signedPreKey.keyPair.public,
			eSkeySig: creds.signedPreKey.signature,
		},
	})
}
