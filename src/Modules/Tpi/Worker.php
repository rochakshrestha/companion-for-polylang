<?php
/**
 * Persistent render worker: boots WordPress once per context/language, then forks one short-lived
 * child per page so pages keep the normal one-render-per-process isolation (TPI-20, TPI-55).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Tpi;

defined( 'ABSPATH' ) || exit;

/**
 * Reads a batch of render jobs from a JSON file and renders each in a forked child of this already
 * bootstrapped process. The parent never runs a template itself, so every child starts from the same
 * clean, bootstrapped WordPress state and writes `{status, location, html}` to its own result file.
 */
final class Worker {

	/**
	 * Entry point: `cfpll-tpi-worker <batch-file>`.
	 *
	 * @param string[] $args Arguments.
	 */
	public static function run( array $args ): void {
		$file = (string) ( $args[0] ?? '' );
		if ( '' === $file || ! is_readable( $file ) || ! function_exists( 'pcntl_fork' ) || ! function_exists( 'pcntl_waitpid' ) ) {
			return;
		}
		$raw  = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Internal temp batch file.
		$jobs = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $jobs ) ) {
			return;
		}
		foreach ( $jobs as $job ) {
			if ( ! is_array( $job ) || ! isset( $job['url'], $job['out'] ) ) {
				continue;
			}
			$pid = pcntl_fork();
			if ( -1 === $pid ) {
				continue;
			}
			if ( 0 === $pid ) {
				self::child( (string) $job['url'], (string) ( $job['source'] ?? '' ), (string) $job['out'] );
				exit( 0 );
			}
			pcntl_waitpid( $pid, $status );
			self::reconnect_database();
		}
	}

	/**
	 * Reopens the parent's database connection after a forked child exits. PHP shutdown in the child
	 * destroys its inherited mysqli handle, which sends a close on the connection shared with the
	 * parent; without reconnecting, the next child would inherit a dead connection.
	 */
	private static function reconnect_database(): void {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'db_connect' ) ) {
			return;
		}
		if ( method_exists( $wpdb, 'close' ) ) {
			$wpdb->close();
		}
		$wpdb->db_connect( false );
	}

	/**
	 * Renders one job in a forked child.
	 *
	 * @param string $url    Target URL.
	 * @param string $source TranslatePress context: the source-slug URL, or ''.
	 * @param string $out    Result file.
	 */
	private static function child( string $url, string $source, string $out ): void {
		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
		$query = wp_parse_url( $url, PHP_URL_QUERY );
		$uri   = '' === $path ? '/' : $path;
		if ( is_string( $query ) && '' !== $query ) {
			$uri .= '?' . $query;
		}
		$query_string            = is_string( $query ) ? $query : '';
		$_SERVER['REQUEST_URI']  = $uri; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Internal render URL.
		$_SERVER['QUERY_STRING'] = $query_string; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Internal render query.
		unset( $_SERVER['PATH_INFO'] );
		$parsed = array();
		parse_str( $query_string, $parsed );
		$_GET     = $parsed;
		$_POST    = array();
		$_REQUEST = $parsed;
		Renderer::to_file( $out, $source );
	}
}
