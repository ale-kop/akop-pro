// Loads proto/wa.proto once. Every protobuf the client touches is declared there.

import { fileURLToPath } from 'node:url'
import protobuf from 'protobufjs'

const root = protobuf.loadSync(fileURLToPath(new URL('../proto/wa.proto', import.meta.url)))

const type = name => root.lookupType(`wa.${name}`)

export const HandshakeMessage = type('HandshakeMessage')
export const CertChain = type('CertChain')
export const NoiseCertificateDetails = type('CertChain.NoiseCertificate.Details')
export const ClientPayload = type('ClientPayload')
export const DeviceProps = type('DeviceProps')
export const ADVSignedDeviceIdentityHMAC = type('ADVSignedDeviceIdentityHMAC')
export const ADVSignedDeviceIdentity = type('ADVSignedDeviceIdentity')
export const ADVDeviceIdentity = type('ADVDeviceIdentity')
export const SignalMessage = type('SignalMessage')
export const PreKeySignalMessage = type('PreKeySignalMessage')
export const Message = type('Message')
export const HistorySync = type('HistorySync')

/** Encodes a plain object, refusing fields the schema does not know. */
export function encode(messageType, object) {
	const problem = messageType.verify(object)
	if (problem) throw new Error(`${messageType.name}: ${problem}`)
	return Buffer.from(messageType.encode(messageType.fromObject(object)).finish())
}

export const decode = (messageType, bytes) => messageType.decode(bytes)
