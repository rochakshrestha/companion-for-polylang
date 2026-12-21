<?php
/**
 * Pure helpers and baseline-file validation of `wp cfpll tp-import` (docs/specs/tp-import-baseline.md
 * and docs/specs/tp-import.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Unit;

use CompanionForPolylang\Modules\Tpi\Command;
use CompanionForPolylang\Modules\Tpi\HttpFetcher;
use WP_Error;
use WP_UnitTestCase;

/**
 * Command static helpers, snapshot URL/header normalization and baseline file validation.
 */
class TpiCommandHelperTest extends WP_UnitTestCase {

	/**
	 * Temporary files to remove.
	 *
	 * @var list<string>
	 */
	private array $files = array();

	/**
	 * Clears HTTP filters and the test fetcher, and removes temp files.
	 */
	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		HttpFetcher::use_runner( null );
		foreach ( $this->files as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test cleanup.
			}
		}
		parent::tear_down();
	}

	/**
	 * Invokes a private static method.
	 *
	 * @param string $method Method.
	 * @param mixed  ...$args Arguments.
	 * @return mixed
	 */
	private function call_static( string $method, ...$args ): mixed {
		$reflection = new \ReflectionMethod( Command::class, $method );
		$reflection->setAccessible( true );
		return $reflection->invoke( null, ...$args );
	}

	/**
	 * Invokes a private instance method on a Command without constructor.
	 *
	 * @param string $method Method.
	 * @param mixed  ...$args Arguments.
	 * @return mixed
	 */
	private function call_instance( string $method, ...$args ): mixed {
		$reflection = new \ReflectionClass( Command::class );
		$command    = $reflection->newInstanceWithoutConstructor();
		$method     = new \ReflectionMethod( Command::class, $method );
		$method->setAccessible( true );
		return $method->invoke( $command, ...$args );
	}

	/**
	 * Writes a temp file.
	 *
	 * @param string $content Content.
	 */
	private function temp_file( string $content ): string {
		$file = trailingslashit( get_temp_dir() ) . 'cfpll-command-' . wp_generate_password( 8, false ) . '.txt';
		file_put_contents( $file, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		$this->files[] = $file;
		return $file;
	}

	/**
	 * Chrome export keeps short single-line plain strings and drops site identity, empty, long,
	 * multiline and HTML/markdown strings.
	 *
	 * @spec TPI-39
	 */
	public function test_chrome_string_exportable_filters_content_and_identity(): void {
		update_option( 'blogname', 'Wool Shop' );
		update_option( 'blogdescription', 'Small shop' );
		$this->assertFalse( $this->call_static( 'chrome_string_exportable', ' ', 'x' ) );
		$this->assertFalse( $this->call_static( 'chrome_string_exportable', 'x', '' ) );
		$this->assertFalse( $this->call_static( 'chrome_string_exportable', 'Wool Shop', 'Boutique' ) );
		$this->assertFalse( $this->call_static( 'chrome_string_exportable', 'Small shop', 'Petite boutique' ) );
		$this->assertFalse( $this->call_static( 'chrome_string_exportable', str_repeat( 'a', 301 ), 'b' ) );
		$this->assertFalse( $this->call_static( 'chrome_string_exportable', "a\nb", 'c' ) );
		$this->assertFalse( $this->call_static( 'chrome_string_exportable', "a\tb", 'c' ) );
		$this->assertFalse( $this->call_static( 'chrome_string_exportable', 'x', "c\nd" ) );
		foreach ( array( '# Heading', '```code```', '[link](https://example.test)', '<pre>x</pre>', '<code>x</code>', '<!-- c -->', '<strong>x</strong>' ) as $bad ) {
			$this->assertFalse( $this->call_static( 'chrome_string_exportable', $bad, 'ok' ), $bad );
		}
		$this->assertTrue( $this->call_static( 'chrome_string_exportable', 'About us', 'À propos' ) );
	}

	/**
	 * Snapshot URL keys normalize scheme/host/port, decoded path, query and fragment; origins and
	 * URL replacement reject invalid URLs and schemes.
	 *
	 * @spec TPI-53
	 */
	public function test_snapshot_url_key_origin_and_replacement(): void {
		$this->assertSame(
			'https://example.test:8443/a b?x=1#top',
			$this->call_static( 'snapshot_url_key', 'HTTPS://EXAMPLE.TEST:8443/a%20b/?x=1#top' )
		);
		$this->assertSame( 'https://example.test/', $this->call_static( 'snapshot_url_key', 'https://example.test' ) );
		$this->assertSame( '', $this->call_static( 'origin', 'not a url' ) );
		$this->assertSame( '', $this->call_static( 'origin', 'ftp://example.test/path' ) );
		$this->assertSame( 'http://example.test:8080', $this->call_static( 'origin', 'HTTP://Example.Test:8080/path' ) );
		$this->assertSame(
			'https://new.test:8443/path?q=1#frag',
			$this->call_static( 'replace_origin', 'http://old.test/path?q=1#frag', 'https://new.test:8443' )
		);
	}

	/**
	 * Sequential snapshot fetching and retries use the WordPress HTTP API, join repeated headers
	 * with a comma, and preserve transport errors; concurrent batch results keep WP_Error and retry
	 * nulls.
	 *
	 * @spec TPI-53
	 */
	public function test_snapshot_fetch_batch_sequential_and_retry_paths(): void {
		$urls = array( 'http://example.test/a', 'http://example.test/b' );
		remove_all_filters( 'pre_http_request' );
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) {
				unset( $args );
				if ( str_ends_with( (string) $url, '/b' ) ) {
					return new WP_Error( 'http_request_failed', 'offline' );
				}
				return array(
					'headers'  => array(
						'location'     => '/target',
						'x-robots-tag' => array( 'noindex', 'noarchive' ),
					),
					'body'     => '<html>ok</html>',
					'response' => array(
						'code'    => 301,
						'message' => 'Moved',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			3
		);
		$out = $this->call_instance( 'snapshot_fetch_batch', $urls, 'http://example.test', 1, 5 );
		$this->assertSame(
			array(
				'status'       => 301,
				'location'     => '/target',
				'html'         => '<html>ok</html>',
				'x_robots_tag' => 'noindex, noarchive',
			),
			$out['http://example.test/a']
		);
		$this->assertInstanceOf( WP_Error::class, $out['http://example.test/b'] );

		HttpFetcher::use_runner(
			static function ( array $urls, int $jobs_limit, string $origin, int $timeout ): array {
				unset( $urls, $jobs_limit, $origin, $timeout );
				return array(
					'http://example.test/a' => array(
						'status'       => 200,
						'location'     => '',
						'html'         => '<html>batch</html>',
						'x_robots_tag' => '',
					),
					'http://example.test/b' => new WP_Error( 'http_request_failed', 'offline' ),
					'http://example.test/c' => null,
				);
			}
		);
		$out = $this->call_instance( 'snapshot_fetch_batch', array( 'http://example.test/a', 'http://example.test/b', 'http://example.test/c' ), 'http://example.test', 4, 5 );
		$this->assertSame( '<html>batch</html>', $out['http://example.test/a']['html'] );
		$this->assertInstanceOf( WP_Error::class, $out['http://example.test/b'] );
		$this->assertSame( '<html>ok</html>', $out['http://example.test/c']['html'], 'A null concurrent result is retried sequentially.' );
	}

	/**
	 * Baseline files validate page shapes, hreflang arrays of scalars and scalar fields, and return
	 * the home URL and pages when valid.
	 *
	 * @spec TPI-55
	 */
	public function test_read_baseline_validates_file_shape(): void {
		$this->assertNull( $this->call_static( 'read_baseline', $this->temp_file( '{bad json' ) ) );
		$this->assertNull( $this->call_static( 'read_baseline', $this->temp_file( '{"format":2,"pages":[]}' ) ) );
		$this->assertNull( $this->call_static( 'read_baseline', $this->temp_file( '{"format":1,"pages":["bad"]}' ) ) );
		$this->assertNull( $this->call_static( 'read_baseline', $this->temp_file( '{"format":1,"pages":[{"hreflang":"bad"}]}' ) ) );
		$this->assertNull( $this->call_static( 'read_baseline', $this->temp_file( '{"format":1,"pages":[{"hreflang":[["bad"]]}]}' ) ) );
		$this->assertNull( $this->call_static( 'read_baseline', $this->temp_file( '{"format":1,"pages":[{"title":["bad"]}]}' ) ) );
		$valid = $this->call_static( 'read_baseline', $this->temp_file( '{"format":1,"home":"https://example.test","pages":[{"url":"https://example.test/","status":200,"hreflang":{"en":"https://example.test/"}}]}' ) );
		$this->assertSame(
			array(
				'home'  => 'https://example.test',
				'pages' => array(
					array(
						'url'      => 'https://example.test/',
						'status'   => 200,
						'hreflang' => array( 'en' => 'https://example.test/' ),
					),
				),
			),
			$valid
		);
	}

	/**
	 * Builds the TranslatePress and Polylang render job shapes and worker metadata.
	 *
	 * @spec TPI-55
	 */
	public function test_render_job_and_job_count(): void {
		$tp = Command::render_job( 'tp', 'https://example.test/fr/about/', 'https://example.test/about/', 'https://example.test/fr/' );
		$this->assertSame( array( 'cfpll-tpi-child', 'render', '{out}', 'https://example.test/about/' ), $tp['command'] );
		$this->assertSame( 'tp', $tp['worker']['context'] );
		$this->assertSame( 'https://example.test/about/', $tp['worker']['source'] );
		$this->assertSame( 'https://example.test/fr/', $tp['worker']['base'] );
		$same_source = Command::render_job( 'tp', 'https://example.test/about/', 'https://example.test/about/' );
		$this->assertSame( array( 'cfpll-tpi-child', 'render', '{out}' ), $same_source['command'] );
		$this->assertSame( '', $same_source['worker']['source'], 'A source equal to the URL is not sent to the worker.' );
		$pll = Command::render_job( 'pll', 'https://example.test/fr/about/' );
		$this->assertStringEndsWith( '/pll-context.php', $pll['require'] );
		$this->assertSame( array( 'cfpll-tpi-render', '{out}' ), $pll['command'] );
		$this->assertSame( 1, $this->call_static( 'job_count', array( 'jobs' => 0 ) ) );
		$this->assertSame( 32, $this->call_static( 'job_count', array( 'jobs' => 99 ) ) );
	}
}
