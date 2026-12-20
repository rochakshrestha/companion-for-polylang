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
		$this->assertFalse( HttpFetcher::allowed( 'https://example.com/fr/about/', $origin ) );
		$this->assertFalse( HttpFetcher::allowed( ( 'https' === $scheme ? 'http' : 'https' ) . '://' . $host . '/fr/about/', $origin ) );
		$this->assertFalse( HttpFetcher::allowed( $scheme . '://' . $host . ':' . ( $port + 1 ) . '/fr/about/', $origin ) );
		$this->assertFalse( HttpFetcher::allowed( $scheme . '://user:pass@' . $host . ( isset( $parts['port'] ) ? ':' . $port : '' ) . '/fr/about/', $origin ) );
		$this->assertFalse( HttpFetcher::allowed( '/fr/about/', $origin ) );
		$this->assertFalse( HttpFetcher::allowed( 'ftp://' . $host . '/fr/about/', $origin ) );

		$out = HttpFetcher::run( array( 'https://example.com/fr/about/' ), 2, $origin );
		$this->assertSame( array( 'https://example.com/fr/about/' => null ), $out );
	}
}
