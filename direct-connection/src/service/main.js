// The direct connection's service: every session, the control port, and a
// clean stop. Run by supervisor under its own user
// (deploy/supervisor/akop-pro-direct.conf).
//
//   AKOP_DIRECT_HOME          where sessions and the fleet record live (default /opt/akop-direct)
//   AKOP_DIRECT_CONTROL_KEY   path of the HMAC key shared with Laravel (0640, readable by this user only)
//   AKOP_DIRECT_CONTROL_PORT  loopback port Laravel calls (default 18450)
//   AKOP_DIRECT_PROXY         host:port of the egress proxy; empty to go out directly
//   AKOP_DIRECT_LOG_LEVEL     pino level (default info)
//
// Each is also read under its pre-rename name, AKOP_LINKED_*, for one release:
// a server whose supervisor conf still sets those keeps its sessions.

import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { captureUncaught, createLogger } from '../log.js'
import { ControlServer } from './control.js'
import { Fleet } from './fleet.js'
import { Revision } from './version.js'

const setting = name => process.env[`AKOP_DIRECT_${name}`] ?? process.env[`AKOP_LINKED_${name}`]

const home = setting('HOME') ?? '/opt/akop-direct'
const port = Number(setting('CONTROL_PORT') ?? 18450)
const proxyAddress = setting('PROXY')
const proxy = proxyAddress ? { host: proxyAddress.split(':')[0], port: Number(proxyAddress.split(':')[1]) } : null

const logger = createLogger({ level: setting('LOG_LEVEL') ?? 'info' })
captureUncaught(logger)

const key = readFileSync(setting('CONTROL_KEY') ?? join(home, 'control.key')).toString().trim()
if (key.length < 32) {
	logger.error('control key missing or too short')
	process.exit(1)
}

const fleet = new Fleet({
	home,
	revision: new Revision({ proxy, logger }),
	// Measured in phase 0: the only tuple a pairing code is accepted with, shown
	// on the phone as "Google Chrome (macOS)" (README.md, decision 3).
	config: { browser: ['Mac OS', 'Chrome', '14.4.1'], proxy },
	logger,
})
const control = new ControlServer({ fleet, key, logger })

await control.listen(port)
fleet.start()
logger.info('service started', { count: fleet.registry.devices().length })

let stopping = false
async function stop() {
	if (stopping) return
	stopping = true
	logger.info('service stopping')
	await control.close()
	// Every socket ends; nothing is unlinked. A shutdown that logged out would
	// unlink every seller.
	fleet.shutdown()
	setTimeout(() => process.exit(0), 500)
}

process.on('SIGTERM', stop)
process.on('SIGINT', stop)
