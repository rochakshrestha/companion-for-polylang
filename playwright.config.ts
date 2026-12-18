// Protected file: changes need the spec-change label.
import { defineConfig, devices } from '@playwright/test';

const baseURL = process.env.WP_BASE_URL ?? 'http://localhost:8888';

export default defineConfig( {
	testDir: './tests/e2e',
	globalSetup: './tests/e2e/global-setup.ts',
	fullyParallel: false,
	workers: 1,
	forbidOnly: !! process.env.CI,
	retries: process.env.CI ? 1 : 0,
	reporter: process.env.CI ? [ [ 'list' ], [ 'html', { open: 'never' } ] ] : 'list',
	use: {
		baseURL,
		storageState: 'build/e2e/storage-state.json',
		trace: 'retain-on-failure',
		screenshot: 'only-on-failure',
	},
	// Every spec runs twice: on the default block theme with the block editor, then on a classic
	// theme with the Classic Editor. The chain runs in order because both projects change one site:
	// block → classic-setup → classic → classic-teardown (block is a top-level project run before
	// the classic chain). Only the classic chain uses a project dependency, so `--shard` splits the
	// block and classic tests across shards instead of re-running all of block in every shard.
	// If a block test fails, the classic tests still run (shards need that independence).
	projects: [
		{ name: 'block', testMatch: /.*\.spec\.ts$/, use: { ...devices[ 'Desktop Chrome' ] } },
		{ name: 'classic-setup', testMatch: /classic\.setup\.ts$/, teardown: 'classic-teardown' },
		{ name: 'classic-teardown', testMatch: /classic\.teardown\.ts$/ },
		{ name: 'classic', testMatch: /.*\.spec\.ts$/, dependencies: [ 'classic-setup' ], use: { ...devices[ 'Desktop Chrome' ] } },
	],
} );
