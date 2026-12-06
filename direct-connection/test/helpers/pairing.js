import { ADVDeviceIdentity, ADVSignedDeviceIdentity, ADVSignedDeviceIdentityHMAC, encode } from '../../src/proto.js'
import { curve, hmacSha256 } from '../../src/crypto.js'

/** What the phone sends at pair-success, signed the way the phone signs it. */
export function phoneVouchesFor(creds, { accountKey = curve.generateKeyPair(), biz = false, hmacKey = creds.advSecretKey } = {}) {
	const details = encode(ADVDeviceIdentity, { rawId: 1, timestamp: 1700000000, keyIndex: 3, deviceType: 0 })
	const accountSignature = curve.sign(
		accountKey,
		Buffer.concat([Buffer.from([6, 0]), details, creds.signedIdentityKey.public]),
	)
	const signed = encode(ADVSignedDeviceIdentity, { details, accountSignatureKey: accountKey.public, accountSignature })
	const wrapped = encode(ADVSignedDeviceIdentityHMAC, { details: signed, hmac: hmacSha256(hmacKey, signed) })

	return {
		tag: 'iq',
		attrs: { id: 'P1', type: 'set', from: 's.whatsapp.net' },
		content: [
			{
				tag: 'pair-success',
				attrs: {},
				content: [
					{ tag: 'device-identity', attrs: {}, content: wrapped },
					{ tag: 'platform', attrs: { name: 'android' } },
					{ tag: 'device', attrs: { jid: '5520900000001:7@s.whatsapp.net', lid: '123456789012345:7@lid' } },
					...(biz ? [{ tag: 'biz', attrs: { name: 'Loja' } }] : []),
				],
			},
		],
	}
}

