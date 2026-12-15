import { describe, expect, it } from 'vitest'
import { verifyCertChain } from '../src/noise.js'
import { CertChain, NoiseCertificateDetails, encode } from '../src/proto.js'
import { curve } from '../src/crypto.js'

// A chain built the way the server's is: a root we hold the private key of,
// an intermediate it signs, and a leaf the intermediate signs.
function chain({ leafKey, leafIssuer = 7, leafDetails, intermediateIssuer = 0, signLeafWith } = {}) {
	const root = curve.generateKeyPair()
	const intermediateKeys = curve.generateKeyPair()
	const server = curve.generateKeyPair()

	const intermediate = encode(NoiseCertificateDetails, { serial: 7, issuerSerial: intermediateIssuer, key: intermediateKeys.public })
	const leaf =
		leafDetails ??
		encode(NoiseCertificateDetails, { serial: 99, issuerSerial: leafIssuer, ...(leafKey === null ? {} : { key: leafKey ?? server.public }) })

	const bytes = encode(CertChain, {
		intermediate: { details: intermediate, signature: curve.sign(root, intermediate) },
		leaf: { details: leaf, signature: curve.sign(signLeafWith ?? intermediateKeys, leaf) },
	})

	return { bytes, server: server.public, root: { serial: 0, publicKey: root.public } }
}

describe('the server certificate chain', () => {
	it('accepts a chain from the root to a leaf naming the server key', () => {
		const { bytes, server, root } = chain()
		expect(() => verifyCertChain(bytes, server, root)).not.toThrow()
	})

	it('refuses a leaf that names no key, rather than skipping the binding', () => {
		const { bytes, server, root } = chain({ leafKey: null })
		expect(() => verifyCertChain(bytes, server, root)).toThrow(/without a key/)
	})

	it('refuses a valid chain replayed beside another server key', () => {
		const { bytes, root } = chain()
		expect(() => verifyCertChain(bytes, curve.generateKeyPair().public, root)).toThrow(/does not name the server key/)
	})

	it('refuses a leaf issued by somebody other than the intermediate', () => {
		const { bytes, server, root } = chain({ leafIssuer: 8 })
		expect(() => verifyCertChain(bytes, server, root)).toThrow(/not issued by the intermediate/)
	})

	it('refuses a leaf the intermediate did not sign', () => {
		const { bytes, server, root } = chain({ signLeafWith: curve.generateKeyPair() })
		expect(() => verifyCertChain(bytes, server, root)).toThrow(/leaf certificate signature invalid/)
	})

	it('refuses an intermediate the root did not issue or sign', () => {
		const issued = chain({ intermediateIssuer: 3 })
		expect(() => verifyCertChain(issued.bytes, issued.server, issued.root)).toThrow(/not issued by the root/)

		const { bytes, server } = chain()
		expect(() => verifyCertChain(bytes, server, { serial: 0, publicKey: curve.generateKeyPair().public })).toThrow(
			/intermediate certificate signature invalid/,
		)
	})

	it('refuses details that do not decode', () => {
		const { bytes, server, root } = chain({ leafDetails: Buffer.from([0x0a, 0xff]) })
		expect(() => verifyCertChain(bytes, server, root)).toThrow(/undecodable noise leaf certificate/)
	})
})
