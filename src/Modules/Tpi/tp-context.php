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
		$plugins = (array) $plugins;
		$kept    = array();
		$trp     = array();
		foreach ( $plugins as $plugin ) {
			$plugin = (string) $plugin;
			if ( in_array( $plugin, array( 'polylang/polylang.php', 'companion-for-polylang/companion-for-polylang.php' ), true ) || str_starts_with( $plugin, 'companion-for-polylang/' ) ) {
				continue;
			}
			if ( str_contains( strtolower( $plugin ), 'translatepress' ) ) {
				$trp[] = $plugin;
				continue;
			}
			$kept[] = $plugin;
		}
		// Load the free plugin first, then any installed TranslatePress add-on (Business, SEO Pack),
		// even when it was deactivated with TranslatePress after the cutover: production rendered
		// its translated SEO titles and slugs, so verify has to render them too.
		$trp[] = 'translatepress-multilingual/index.php';
		$base  = defined( 'WP_PLUGIN_DIR' ) ? (string) WP_PLUGIN_DIR : ( defined( 'WP_CONTENT_DIR' ) ? (string) WP_CONTENT_DIR . '/plugins' : '' );
		if ( '' !== $base && is_dir( $base ) ) {
			$nested = glob( $base . '/*/*.php' );
			$single = glob( $base . '/*.php' );
			$files  = array_merge( is_array( $nested ) ? $nested : array(), is_array( $single ) ? $single : array() );
			foreach ( $files as $file ) {
				$file = (string) $file;
				if ( str_starts_with( $file, $base . '/translatepress-multilingual/' ) || str_starts_with( $file, $base . '/polylang/' ) || str_starts_with( $file, $base . '/companion-for-polylang/' ) ) {
					continue;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading only the plugin header of installed plugins.
				$head = is_readable( $file ) ? (string) file_get_contents( $file, false, null, 0, 4096 ) : '';
				if ( false !== stripos( $head, 'Plugin Name:' ) && preg_match( '/Plugin Name:[^\r\n]*TranslatePress/i', $head ) ) {
					$trp[] = ltrim( substr( $file, strlen( $base ) ), '/\\' );
				}
			}
		}
		$trp = array_values( array_unique( $trp ) );
		return array_values( array_unique( array_merge( $kept, $trp ) ) );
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
