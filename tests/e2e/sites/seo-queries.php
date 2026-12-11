<?php
/**
 * Plugin Name: Companion for Polylang E2E: query counter
 * Description: Test-only must-use plugin, installed and removed by tests/e2e/sites/seo-setup.php.
 *
 * On a front-end request with `?cfpll_count=1`, appends an HTML comment with the number of database
 * queries whose call stack passes through Companion code (namespace `CompanionForPolylang\`).
 *
 * @package CompanionForPolylang
 */

defined( 'ABSPATH' ) || exit;

if ( isset( $_GET['cfpll_count'] ) && ! is_admin() ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Test-only.
	if ( ! defined( 'SAVEQUERIES' ) ) {
		define( 'SAVEQUERIES', true );
	}
	add_action(
		'shutdown',
		static function () {
			global $wpdb;
			$own = 0;
			foreach ( (array) $wpdb->queries as $query ) {
				if ( isset( $query[2] ) && str_contains( (string) $query[2], 'CompanionForPolylang\\' ) ) {
					++$own;
				}
			}
			echo "\n<!-- cfpll-queries: " . (int) $own . ' -->'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Integer.
		},
		PHP_INT_MAX
	);
}
