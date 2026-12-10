<?php
/**
 * Companion for Polylang
 *
 * @package           CompanionForPolylang
 * @license           GPL-2.0-or-later
 *
 * @wordpress-plugin
 * Plugin Name:       Companion for Polylang
 * Plugin URI:        https://github.com/rochakshrestha/companion-for-polylang
 * Description:       Essential extras for free Polylang: translated slugs, content duplication, field sync and better media handling. Not affiliated with WP SYNTEX / Polylang.
 * Version:           0.3.0-dev
 * Requires at least: 6.8
 * Requires PHP:      8.3
 * Author:            Rochak Shrestha
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       companion-for-polylang
 */

// This file must stay parseable by old PHP versions so the version guard below can show a notice instead of a fatal error.

defined( 'ABSPATH' ) || exit;

define( 'CFPLL_VERSION', '0.3.0-dev' );
define( 'CFPLL_FILE', __FILE__ );
define( 'CFPLL_DIR', __DIR__ );
define( 'CFPLL_MIN_PHP', '8.3' );
define( 'CFPLL_MIN_POLYLANG', '3.9' );

if ( version_compare( PHP_VERSION, CFPLL_MIN_PHP, '<' ) ) {
	add_action(
		'admin_notices',
		function () {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: required PHP version, 2: current PHP version. */
						__( 'Companion for Polylang needs PHP %1$s or newer. This site runs PHP %2$s, so the plugin is not active.', 'companion-for-polylang' ),
						CFPLL_MIN_PHP,
						PHP_VERSION
					)
				)
			);
		}
	);
	return;
}

require_once CFPLL_DIR . '/src/autoload.php';

\CompanionForPolylang\Plugin::instance()->hook();
