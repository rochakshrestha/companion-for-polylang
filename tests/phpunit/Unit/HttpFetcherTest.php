<?php
/**
 * Concurrent HTTP renderer origin restriction (TPI-55).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Unit;

use CompanionForPolylang\Modules\Tpi\HttpFetcher;
use WP_UnitTestCase;

/**
 * HTTP baseline renders stay on the current site origin.
 */
class HttpFetcherTest extends WP_UnitTestCase {

	/**
	 * Only http(s) URLs on the site's current origin are fetched; other hosts, schemes, ports and
	 * credentialed URLs are refused.
	 *
	 * @spec TPI-55
	 */
	public function test_http_render_is_restricted_to_the_current_site_origin(): void {
		$origin = home_url( '/' );
		$parts  = wp_parse_url( $origin );
		$this->assertIsArray( $parts );
		$scheme = (string) ( $parts['scheme'] ?? 'http' );
		$host   = (string) ( $parts['host'] ?? 'localhost' );
		$port   = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 );

		$this->assertTrue( HttpFetcher::allowed( home_url( '/fr/about/?x=1' ), $origin ) );
		$this->assertTrue( HttpFetcher::allowed( home_url( '/fr/about/?x=1' ) ), 'The default origin is the current site home.' );
		$this->assertFalse( HttpFetcher::allowed( $scheme . '://other.example/fr/about/', $origin ), 'Another host on the same scheme is refused.' );
		$this->assertFalse( HttpFetcher::allowed( 'https://example.com/fr/about/', $origin ) );
		$this->assertFalse( HttpFetcher::allowed( ( 'https' === $scheme ? 'http' : 'https' ) . '://' . $host . '/fr/about/', $origin ) );
		$this->assertFalse( HttpFetcher::allowed( $scheme . '://' . $host . ':' . ( $port + 1 ) . '/fr/about/', $origin ) );
		$this->assertFalse( HttpFetcher::allowed( $scheme . '://user:pass@' . $host . ( isset( $parts['port'] ) ? ':' . $port : '' ) . '/fr/about/', $origin ) );
		$this->assertFalse( HttpFetcher::allowed( '/fr/about/', $origin ) );
		$this->assertFalse( HttpFetcher::allowed( 'ftp://' . $host . '/fr/about/', $origin ) );

		$out = HttpFetcher::run( array( 'https://example.com/fr/about/' ), 2, $origin );
		$this->assertSame( array( 'https://example.com/fr/about/' => null ), $out );
	}

	/**
	 * Same-origin pages are fetched concurrently with their status, redirect location and HTML; a
	 * refused URL in the same batch stays null.
	 *
	 * @spec TPI-55
	 */
	public function test_http_render_returns_status_location_and_html_for_same_origin_urls(): void {
		$dir   = trailingslashit( get_temp_dir() ) . 'cfpll-http-fetcher-' . wp_generate_password( 8, false );
		$port  = $this->free_port();
		$log   = $dir . '/server.log';
		$proc  = false;
		$pipes = array();
		wp_mkdir_p( $dir );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		file_put_contents(
			$dir . '/router.php',
			'<?php
			$path = (string) parse_url( $_SERVER["REQUEST_URI"], PHP_URL_PATH );
			if ( "/redirect" === $path ) {
				http_response_code( 302 );
				header( "Location: /fr/target/" );
				return;
			}
			if ( "/robots" === $path ) {
				header( "Content-Type: text/html; charset=utf-8" );
				header( "X-Robots-Tag: noindex, nofollow" );
				echo "<html>robots</html>";
				return;
			}
			header( "Content-Type: text/html; charset=utf-8" );
			echo "<html>ok</html>";
			'
		);
		try {
			$proc = proc_open( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Local test HTTP server.
				array( PHP_BINARY, '-S', '127.0.0.1:' . $port, $dir . '/router.php' ),
				array(
					0 => array( 'pipe', 'r' ),
					1 => array( 'file', $log, 'a' ),
					2 => array( 'file', $log, 'a' ),
				),
				$pipes
			);
			$this->assertIsResource( $proc, 'The local test HTTP server starts.' );
			foreach ( $pipes as $pipe ) {
				if ( is_resource( $pipe ) ) {
					fclose( $pipe ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Test process pipe.
				}
			}
			$this->wait_for_port( $port );
			$origin = 'http://127.0.0.1:' . $port;
			$out    = HttpFetcher::run(
				array(
					$origin . '/ok',
					$origin . '/redirect',
					$origin . '/robots',
					$origin . '/ok',
					'',
					'https://example.com/fr/about/',
				),
				2,
				$origin
			);
			$this->assertSame(
				array(
					'status'   => 200,
					'location' => '',
					'html'     => '<html>ok</html>',
				),
				$out[ $origin . '/ok' ]
			);
			$this->assertSame(
				array(
					'status'   => 302,
					'location' => '/fr/target/',
					'html'     => '',
				),
				$out[ $origin . '/redirect' ]
			);
			$this->assertSame(
				array(
					'status'       => 200,
					'location'     => '',
					'html'         => '<html>robots</html>',
					'x_robots_tag' => 'noindex, nofollow',
				),
				$out[ $origin . '/robots' ],
				'The X-Robots-Tag header is returned when present.'
			);
			$this->assertNull( $out['https://example.com/fr/about/'], 'Another origin is refused in the same batch.' );
		} finally {
			if ( is_resource( $proc ) ) {
				proc_terminate( $proc );
				proc_close( $proc );
			}
			foreach ( (array) glob( $dir . '/*' ) as $file ) {
				if ( is_string( $file ) && is_file( $file ) ) {
					unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test cleanup.
				}
			}
			if ( is_dir( $dir ) ) {
				rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test cleanup.
			}
		}
	}

	/**
	 * An unused local TCP port.
	 */
	private function free_port(): int {
		$server = stream_socket_server( 'tcp://127.0.0.1:0', $errno, $errstr );
		$this->assertIsResource( $server, 'A local test port is available: ' . $errstr );
		$name = (string) stream_socket_get_name( $server, false );
		fclose( $server ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Test socket.
		unset( $errno );
		return (int) substr( $name, strrpos( $name, ':' ) + 1 );
	}

	/**
	 * Waits until a local test HTTP server accepts connections.
	 *
	 * @param int $port Port.
	 */
	private function wait_for_port( int $port ): void {
		for ( $i = 0; $i < 60; $i++ ) {
			$connection = @fsockopen( '127.0.0.1', $port, $errno, $errstr, 0.1 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fsockopen -- Polling the test server.
			if ( is_resource( $connection ) ) {
				fclose( $connection ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Test socket.
				return;
			}
			unset( $errno, $errstr );
			usleep( 50000 );
		}
		$this->fail( 'The local test HTTP server did not start.' );
	}
}
