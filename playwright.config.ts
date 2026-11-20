/**
 * End-to-end tests in Chromium, Firefox and WebKit against a running wp-env site
 * (PLAN.md section 12). Start the site first with npm run env:start (port 8888). Another
 * site of this project, such as the WordPress 7.0 one on port 8886, is chosen with
 * NIBTRACE_E2E_BASE_URL.
 *
 * The WordPress test utilities read WP_BASE_URL, WP_USERNAME and WP_PASSWORD, which other
 * projects on the same machine may set; they are overwritten here, inside the test process
 * only, so these tests never log in anywhere but this project's site.
 */
import { defineConfig, devices } from '@playwright/test';
import { join } from 'node:path';

const baseURL = process.env.NIBTRACE_E2E_BASE_URL ?? 'http://localhost:8888';
process.env.WP_BASE_URL = baseURL;
// The wp-env defaults of the local development site.
process.env.WP_USERNAME = process.env.NIBTRACE_E2E_USER ?? 'admin';
process.env.WP_PASSWORD = process.env.NIBTRACE_E2E_PASSWORD ?? 'password';

const artifacts = join( process.cwd(), 'artifacts' );
process.env.WP_ARTIFACTS_PATH = artifacts;
process.env.STORAGE_STATE_PATH = join( artifacts, 'storage-states/admin.json' );

export default defineConfig( {
	testDir: './tests/e2e',
	outputDir: join( artifacts, 'test-results' ),
	reporter: [ [ 'list' ] ],
	// One WordPress site serves every test, so they run one at a time.
	workers: 1,
	fullyParallel: false,
	timeout: 180_000,
	globalSetup:
		require.resolve( '@wordpress/scripts/config/playwright/global-setup.js' ),
	use: {
		baseURL,
		storageState: process.env.STORAGE_STATE_PATH,
		locale: 'en-US',
		viewport: { width: 1280, height: 900 },
		actionTimeout: 15_000,
		trace: 'retain-on-failure',
		screenshot: 'only-on-failure',
	},
	projects: [
		{ name: 'chromium', use: { ...devices[ 'Desktop Chrome' ] } },
		{ name: 'firefox', use: { ...devices[ 'Desktop Firefox' ] } },
		{ name: 'webkit', use: { ...devices[ 'Desktop Safari' ] } },
	],
} );
