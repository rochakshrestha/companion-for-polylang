<?php
/**
 * Plugin Name: Companion for Polylang E2E: loopback
 * Description: Test-only must-use plugin, installed and removed by tests/e2e/sites/health-setup.php.
 *
 * In wp-env the site's address (http://localhost:8888) is the host's port, which the WordPress and CLI
 * containers cannot reach, so a request from the site to itself fails. This sends GET requests for the
 * site's own address to the `wordpress` service on port 80 with the original Host header, so WordPress
 * answers as if the request came from outside. Other methods (POST: cron spawn, Ajax) are left alone, so
 * this does not start wp-cron runs during the tests.
 *
 * @package CompanionForPolylang
 */

defined( 'ABSPATH' ) || exit;

add_filter(
	'pre_http_request',
	/**
	 * Re-sends a GET request for the site's own address inside the Docker network.
	 *
	 * @param false|array|WP_Error $pre  Short-circuit value.
	 * @param array                $args Request arguments.
	 * @param string               $url  URL.
	 * @return false|array|WP_Error
	 */
	static function ( $pre, $args, $url ) {
		static $busy = false;
		if ( false !== $pre || $busy || 'GET' !== strtoupper( (string) ( $args['method'] ?? 'GET' ) ) ) {
			return $pre;
		}
		$target = wp_parse_url( (string) $url );
		$home   = wp_parse_url( home_url() );
		if ( ! is_array( $target ) || ! is_array( $home ) || empty( $home['port'] ) ) {
			return $pre;
		}
		if ( ( $target['host'] ?? '' ) !== ( $home['host'] ?? '' ) || (int) ( $target['port'] ?? 80 ) !== (int) $home['port'] ) {
			return $pre;
		}

		$inner                      = 'http://wordpress' . ( $target['path'] ?? '/' ) . ( isset( $target['query'] ) ? '?' . $target['query'] : '' );
		$headers                    = is_array( $args['headers'] ?? null ) ? $args['headers'] : array();
		$headers['Host']            = $home['host'] . ':' . $home['port'];
		$args['headers']            = $headers;
		$args['reject_unsafe_urls'] = false; // The `wordpress` service has a private address.

		$busy     = true;
		$response = wp_remote_request( $inner, $args );
		$busy     = false;
		return $response;
	},
	1,
	3
);

/*
 * Probe for the plumbing test in tests/e2e/health.spec.ts: fetches the site's home from the site with a GET,
 * as HEALTH does, and prints the final status code. WordPress's own loopback test cannot prove this plugin,
 * because it sends a POST to wp-cron.php, which this plugin leaves alone on purpose.
 */
add_action(
	'wp_ajax_cfpll_e2e_loopback',
	static function (): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( '', '', 403 );
		}
		// The default language's home: with hide_default off, the root redirects there, and a redirect followed
		// inside the HTTP library would bypass this plugin. HEALTH itself never follows redirects.
		$home     = function_exists( 'pll_home_url' ) && function_exists( 'pll_default_language' ) ? (string) pll_home_url( (string) pll_default_language() ) : home_url( '/' );
		$response = wp_remote_get( $home, array( 'redirection' => 0 ) );
		echo is_wp_error( $response ) ? esc_html( $response->get_error_message() ) : (int) wp_remote_retrieve_response_code( $response );
		wp_die();
	}
);
