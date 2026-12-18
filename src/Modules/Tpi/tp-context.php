<?php
/**
 * The TranslatePress context of the TranslatePress import (docs/specs/tp-import.md, "TranslatePress
 * context"). Passed to a WP-CLI child process with `--require`: for that one process, WordPress loads
 * TranslatePress instead of Polylang and Companion. The site itself keeps running Polylang, and
 * TranslatePress never needs to be active.
 *
 * It also registers the child's own command, `cfpll-tpi-child`, which the `wp cfpll tp-import` commands run.
 * Outside WP-CLI this file does nothing (TPI-21).
 *
 * @package CompanionForPolylang
 */

// Direct access: exit. WP-CLI loads a --require file before WordPress defines ABSPATH, so WP-CLI is let through.
( defined( 'WP_CLI' ) && WP_CLI ) || defined( 'ABSPATH' ) || exit;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( 'WP_CLI', false ) ) {
	return;
}

WP_CLI::add_wp_hook(
	'option_active_plugins',
	static function ( $plugins ) {
		$plugins   = array_values( array_diff( (array) $plugins, array( 'polylang/polylang.php', 'companion-for-polylang/companion-for-polylang.php' ) ) );
		$plugins[] = 'translatepress-multilingual/index.php';
		return array_values( array_unique( $plugins ) );
	},
	PHP_INT_MAX
);

WP_CLI::add_wp_hook(
	'pre_get_posts',
	static function ( $query ) {
		// After an import, a translated address can resolve to the imported translation: hide those
		// posts from the main query so TranslatePress renders the source post it served (TPI-59).
		if ( $query instanceof WP_Query && $query->is_main_query() ) {
			$query->set( 'meta_key', '_cfpll_tpi_run' );
			$query->set( 'meta_compare', 'NOT EXISTS' );
		}
	},
	PHP_INT_MAX
);

WP_CLI::add_command(
	'cfpll-tpi-child',
	static function ( $args ) {
		require_once dirname( __DIR__, 2 ) . '/autoload.php';
		\CompanionForPolylang\Modules\Tpi\Child::run( array_map( 'strval', (array) $args ) );
	},
	array( 'shortdesc' => 'Internal: the TranslatePress side of `wp cfpll tp-import`.' )
);
