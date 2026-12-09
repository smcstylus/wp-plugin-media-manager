/**
 * SMCStylus Media Manager – Playwright configuration for the end-to-end tests.
 *
 * @author    Mihai-Călin SIMION <smcstylus@gmail.com> | https://www.smcstylus.com
 * @copyright Copyright (c) 2026 Mihai-Călin SIMION
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */

const { defineConfig } = require( '@playwright/test' );

module.exports = defineConfig( {
	testDir: './tests/e2e',
	timeout: 180_000,
	fullyParallel: false,
	workers: 1,
	reporter: 'line',
	use: {
		baseURL: process.env.SMC_E2E_BASE_URL || 'http://localhost:8080',
		ignoreHTTPSErrors: true,
		trace: 'retain-on-failure',
		screenshot: 'only-on-failure',
		viewport: { width: 1440, height: 1000 },
	},
} );
