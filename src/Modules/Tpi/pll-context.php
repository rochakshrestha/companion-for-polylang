<?php
/**
 * The Polylang front-end context of `wp cfpll tp-import verify` (docs/specs/tp-import.md, TPI-20). Passed
 * to a WP-CLI child process with `--require` and `--url`: Polylang then builds its front-end context
 * instead of its admin one (docs/polylang-api.md, `PLL_ADMIN`) and takes the language from the URL, so
 * the page renders as a visitor sees it.
 *
 * Outside WP-CLI this file does nothing (TPI-21).
 *
 * @package CompanionForPolylang
 */

// Direct access: exit. WP-CLI loads a --require file before WordPress defines ABSPATH, so WP-CLI is let through.
( defined( 'WP_CLI' ) && WP_CLI ) || defined( 'ABSPATH' ) || exit;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( 'WP_CLI', false ) ) {
	return;
}

if ( ! defined( 'PLL_ADMIN' ) ) {
	define( 'PLL_ADMIN', false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Polylang's own constant (docs/polylang-api.md).
}

WP_CLI::add_command(
	'cfpll-tpi-render',
	static function ( $args ) {
		require_once dirname( __DIR__, 2 ) . '/autoload.php';
		\CompanionForPolylang\Modules\Tpi\Renderer::to_file( (string) ( $args[0] ?? '' ) );
	},
	array( 'shortdesc' => 'Internal: renders the --url page for `wp cfpll tp-import verify`.' )
);

WP_CLI::add_command(
	'cfpll-tpi-worker',
	static function ( $args ) {
		require_once dirname( __DIR__, 2 ) . '/autoload.php';
		\CompanionForPolylang\Modules\Tpi\Worker::run( array_map( 'strval', (array) $args ) );
	},
	array( 'shortdesc' => 'Internal: persistent render worker for `wp cfpll tp-import verify`.' )
);
