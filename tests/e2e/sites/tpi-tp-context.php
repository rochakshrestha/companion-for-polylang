<?php
/**
 * Loads TranslatePress instead of Polylang and Companion in one WP-CLI process, as the TP-IMPORT
 * module's own child process does (docs/specs/tp-import.md, "TranslatePress context"). Used by
 * tests/e2e/tpi-site.ts to let TranslatePress 3.4.2 create its tables and options once, so the
 * fixture starts from the state a TranslatePress site has. Run as:
 *
 *   Usage: wp --require=<this file> eval-file <tpi-setup.php> tp_state
 *
 * @package CompanionForPolylang
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

WP_CLI::add_wp_hook(
	'option_active_plugins',
	static function ( $plugins ) {
		$plugins   = array_values( array_diff( (array) $plugins, array( 'polylang/polylang.php', 'companion-for-polylang/companion-for-polylang.php' ) ) );
		$plugins[] = 'translatepress-multilingual/index.php';
		return $plugins;
	}
);
