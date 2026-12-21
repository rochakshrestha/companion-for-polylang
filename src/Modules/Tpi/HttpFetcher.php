<?php
/**
 * Concurrent HTTP renderer for baseline verify (TPI-55).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Tpi;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_multi_init, WordPress.WP.AlternativeFunctions.curl_curl_init, WordPress.WP.AlternativeFunctions.curl_curl_setopt_array, WordPress.WP.AlternativeFunctions.curl_curl_multi_add_handle, WordPress.WP.AlternativeFunctions.curl_curl_multi_exec, WordPress.WP.AlternativeFunctions.curl_curl_multi_select, WordPress.WP.AlternativeFunctions.curl_curl_multi_info_read, WordPress.WP.AlternativeFunctions.curl_curl_multi_getcontent, WordPress.WP.AlternativeFunctions.curl_curl_getinfo, WordPress.WP.AlternativeFunctions.curl_curl_multi_remove_handle, WordPress.WP.AlternativeFunctions.curl_curl_multi_close -- Concurrent HTTP renders require curl_multi; wp_remote_get() is blocking.

/**
 * Fetches pages over HTTP with `curl_multi`, in parallel, returning the same render shape as the
 * in-process renderer: status, redirect location and HTML. Used by `verify --baseline --http-render`
 * and by the baseline `snapshot` command.
 */
final class HttpFetcher {

	/**
	 * Test-only batch fetcher override (PHPUnit cannot use real curl_multi against the mocked WP HTTP
	 * API inside the rolled-back transaction).
	 *
	 * @var (callable(string[], int, string, int): array<string, array{status: int, location: string, html: string, x_robots_tag?: string}|\WP_Error>)|null
	 */
	private static $runner = null;

	/**
	 * Sets or clears the test batch fetcher.
	 *
	 * @param (callable(string[], int, string, int): array<string, array{status: int, location: string, html: string, x_robots_tag?: string}|\WP_Error>)|null $runner Runner or null.
	 */
	public static function use_runner( ?callable $runner ): void {
		self::$runner = $runner;
	}

	/**
	 * Whether curl_multi is available.
	 */
	public static function available(): bool {
		return function_exists( 'curl_multi_init' ) && function_exists( 'curl_init' );
	}

	/**
	 * Fetches URLs concurrently.
	 *
	 * @param string[] $urls       URLs.
	 * @param int      $jobs_limit Most requests in flight at once.
	 * @param string   $origin     Current site origin; requests to any other origin are refused.
	 * @param int      $timeout    Per-request timeout in seconds.
	 * @return array<string, array{status: int, location: string, html: string, x_robots_tag?: string}|\WP_Error|null>
	 */
	public static function run( array $urls, int $jobs_limit = 8, string $origin = '', int $timeout = 30 ): array {
		if ( null !== self::$runner ) {
			return ( self::$runner )( $urls, $jobs_limit, $origin, max( 1, $timeout ) );
		}
		$all  = array_values( array_unique( array_filter( array_map( 'strval', $urls ), static fn( string $url ): bool => '' !== $url ) ) );
		$out  = array_fill_keys( $all, null );
		$urls = array_values( array_filter( $all, static fn( string $url ): bool => self::allowed( $url, $origin ) ) );
		if ( array() === $urls || ! self::available() ) {
			return $out;
		}
		$limit       = max( 1, min( 32, $jobs_limit ) );
		$timeout     = max( 1, $timeout );
		$multi       = curl_multi_init();
		$queue       = $urls;
		$active      = array();
		$by_handle   = array();
		$header_data = array();
		$add         = static function ( string $url ) use ( $multi, &$active, &$by_handle, &$header_data, $timeout ): void {
			if ( '' === $url ) {
				return;
			}
			$ch                  = curl_init();
			$header_data[ $url ] = array(
				'status'       => 0,
				'location'     => '',
				'x_robots_tag' => '',
			);
			$options             = array(
				CURLOPT_URL            => $url,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_CONNECTTIMEOUT => min( 10, $timeout ),
				CURLOPT_TIMEOUT        => $timeout,
				CURLOPT_ENCODING       => '',
				CURLOPT_SSL_VERIFYPEER => true,
				CURLOPT_SSL_VERIFYHOST => 2,
				CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; CompanionForPolylang TPI verify)',
				CURLOPT_HEADERFUNCTION => static function ( $ch, string $line ) use ( $url, &$header_data ): int {
					unset( $ch );
					$length = strlen( $line );
					$trim   = trim( $line );
					if ( 1 === preg_match( '#^HTTP/\S+\s+(\d{3})#', $trim, $m ) ) {
						$header_data[ $url ] = array(
							'status'       => (int) $m[1],
							'location'     => '',
							'x_robots_tag' => '',
						);
					} elseif ( 0 === stripos( $trim, 'location:' ) ) {
						$header_data[ $url ]['location'] = trim( substr( $trim, 9 ) );
					} elseif ( 0 === stripos( $trim, 'x-robots-tag:' ) ) {
						$value = trim( substr( $trim, 13 ) );
						$have  = (string) ( $header_data[ $url ]['x_robots_tag'] ?? '' );
						$header_data[ $url ]['x_robots_tag'] = '' === $have ? $value : $have . ', ' . $value;
					}
					return $length;
				},
			);
			curl_setopt_array( $ch, $options );
			$id               = self::handle_id( $ch );
			$active[ $url ]   = $ch;
			$by_handle[ $id ] = $url;
			curl_multi_add_handle( $multi, $ch );
		};

		while ( array() !== $queue || array() !== $active ) {
			$running = count( $active );
			while ( $running < $limit && array() !== $queue ) {
				$add( (string) array_shift( $queue ) );
				++$running;
			}
			if ( array() === $active ) {
				break;
			}
			do {
				$status = curl_multi_exec( $multi, $running );
				if ( $running ) {
					$selected = curl_multi_select( $multi, 1.0 );
					if ( -1 === $selected ) {
						usleep( 10000 );
					}
				}
			} while ( $running && CURLM_CALL_MULTI_PERFORM === $status );

			$info = curl_multi_info_read( $multi );
			while ( false !== $info ) {
				$ch  = $info['handle'];
				$id  = self::handle_id( $ch );
				$url = $by_handle[ $id ] ?? '';
				if ( '' === $url ) {
					continue;
				}
				$body     = curl_multi_getcontent( $ch );
				$code     = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
				$header   = $header_data[ $url ] ?? array(
					'status'       => 0,
					'location'     => '',
					'x_robots_tag' => '',
				);
				$location = (string) ( $header['location'] ?? '' );
				$x_robots = (string) ( $header['x_robots_tag'] ?? '' );
				$status   = $code > 0 ? $code : (int) ( $header['status'] ?? 0 );
				if ( CURLE_OK === (int) $info['result'] && $status > 0 ) {
					$entry = array(
						'status'   => $status,
						'location' => $location,
						'html'     => is_string( $body ) ? $body : '',
					);
					if ( '' !== $x_robots ) {
						$entry['x_robots_tag'] = $x_robots;
					}
					$out[ $url ] = $entry;
				}
				curl_multi_remove_handle( $multi, $ch );
				unset( $active[ $url ], $by_handle[ $id ] );
				$info = curl_multi_info_read( $multi );
			}
		}
		curl_multi_close( $multi );
		return $out;
	}

	/**
	 * Whether a URL is an http(s) address on the current site origin. Relative URLs, credentials,
	 * another host, scheme or port are refused so baseline input cannot make HTTP verify fetch
	 * arbitrary hosts.
	 *
	 * @param string $url    URL to check.
	 * @param string $origin Current site origin, or '' for home_url().
	 */
	public static function allowed( string $url, string $origin = '' ): bool {
		if ( '' === $origin ) {
			$origin = home_url( '/' );
		}
		$target = wp_parse_url( $url );
		$home   = wp_parse_url( $origin );
		if ( ! is_array( $target ) || ! is_array( $home ) || empty( $target['host'] ) || empty( $home['host'] ) ) {
			return false;
		}
		if ( isset( $target['user'] ) || isset( $target['pass'] ) ) {
			return false;
		}
		$scheme      = strtolower( (string) ( $target['scheme'] ?? '' ) );
		$home_scheme = strtolower( (string) ( $home['scheme'] ?? '' ) );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || $scheme !== $home_scheme ) {
			return false;
		}
		if ( strtolower( (string) $target['host'] ) !== strtolower( (string) $home['host'] ) ) {
			return false;
		}
		$target_port = isset( $target['port'] ) ? (int) $target['port'] : ( 'https' === $scheme ? 443 : 80 );
		$home_port   = isset( $home['port'] ) ? (int) $home['port'] : ( 'https' === $home_scheme ? 443 : 80 );
		return $target_port === $home_port;
	}

	/**
	 * Stable handle identifier across PHP resource and CurlHandle versions.
	 *
	 * @param mixed $handle Curl handle.
	 */
	private static function handle_id( $handle ): string {
		return is_object( $handle ) ? (string) spl_object_id( $handle ) : (string) (int) $handle;
	}
}
