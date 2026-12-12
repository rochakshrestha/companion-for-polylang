<?php
/**
 * PHPUnit bootstrap: loads the WordPress test library, free Polylang, then Companion.
 *
 * Runs inside wp-env's tests-cli container (WP_TESTS_DIR is set there).
 *
 * @package CompanionForPolylang
 */

// Composer autoloader: test fixtures and PHPUnit polyfills.
require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';

$cfpll_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $cfpll_tests_dir ) {
	$cfpll_tests_dir = '/wordpress-phpunit';
}

if ( ! file_exists( $cfpll_tests_dir . '/includes/functions.php' ) ) {
	fwrite( STDERR, "WordPress test library not found in {$cfpll_tests_dir}. Run inside wp-env: npm run test:php\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	exit( 1 );
}

require_once $cfpll_tests_dir . '/includes/functions.php';

/*
 * A PHPUnit run is neither admin, cron nor WP-CLI, and the test database has no languages,
 * so free Polylang would build no context: no PLL(), no pll_* API, no `pll_init`.
 * Forcing the admin context makes Polylang load fully (see docs/polylang-api.md, "Load order").
 * Tests that need the front-end context build it themselves.
 */
if ( ! defined( 'PLL_ADMIN' ) ) {
	define( 'PLL_ADMIN', true );
}

/*
 * Secure Custom Fields (the free wordpress.org fork of ACF) is loaded only for the run that sets
 * CFPLL_TESTS_SCF=1, which runs the tests marked @group scf (docs/specs/acf.md, decision 1). Every
 * other test runs without any ACF plugin, as before. wp-env maps the plugin in (.wp-env.json
 * `mappings`) without activating it, so the dev and e2e sites do not load it.
 */
$cfpll_with_scf = '1' === getenv( 'CFPLL_TESTS_SCF' );

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $cfpll_with_scf ) {
		if ( $cfpll_with_scf ) {
			$scf = WP_PLUGIN_DIR . '/secure-custom-fields/secure-custom-fields.php';
			if ( ! file_exists( $scf ) ) {
				fwrite( STDERR, "CFPLL_TESTS_SCF=1 but {$scf} is missing. Restart wp-env so the .wp-env.json mapping applies.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				exit( 1 );
			}
			require_once $scf;
		}
		// Same path strings WordPress uses for active plugins, so require_once never loads a file twice.
		require_once WP_PLUGIN_DIR . '/polylang/polylang.php';
		require_once WP_PLUGIN_DIR . '/companion-for-polylang/companion-for-polylang.php';
	}
);

require $cfpll_tests_dir . '/includes/bootstrap.php';
