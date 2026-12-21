<?php
/**
 * The render options of `wp cfpll tp-import verify`: cache directory, TTL, auto jobs and workers.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Tests\Fixtures\TpImportFakes;
use CompanionForPolylang\Tests\Fixtures\TpImportRunSite;
use WP_UnitTestCase;

/**
 * Render cache and job options of `verify`.
 */
class TpiVerifyOptionsTest extends WP_UnitTestCase {

	use TpImportRunSite;

	/**
	 * Creates TranslatePress's slug tables.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		self::tpi_create_slug_tables();
	}

	/**
	 * Drops them.
	 */
	public static function tear_down_after_class(): void {
		self::tpi_drop_slug_tables();
		parent::tear_down_after_class();
	}

	/**
	 * Builds the fixture.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->tpi_run_set_up();
	}

	/**
	 * Restores Polylang.
	 */
	public function tear_down(): void {
		$this->tpi_run_tear_down();
		parent::tear_down();
	}

	/**
	 * `verify --cache-renders=<dir> --jobs=auto --workers` prints cache stats and the second run reuses
	 * the first run's renders; a baseline verify with a cache prints stats too.
	 *
	 * @spec TPI-20
	 */
	public function test_verify_cache_jobs_auto_and_baseline_options(): void {
		$fr = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'a-propos',
				'post_title'  => 'À propos',
				'post_status' => 'publish',
			)
		);
		$this->assertIsInt( $fr );
		pll_set_post_language( $fr, 'fr' );
		pll_save_post_translations(
			array(
				'en' => $this->run_ids['about'],
				'fr' => $fr,
			)
		);
		$dir                   = trailingslashit( get_temp_dir() ) . 'cfpll-verify-options-' . wp_generate_password( 8, false );
		$file                  = $dir . '-baseline.json';
		TpImportFakes::$render = static function ( string $context, string $url ): string {
			unset( $context, $url );
			return '<!doctype html><html lang="en"><head><title>Page</title><meta name="description" content=""></head><body><h1>Page</h1></body></html>';
		};
		$previous              = getenv( 'CFPLL_TPI_CPUS' );
		putenv( 'CFPLL_TPI_CPUS=2' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- Test CPU cap.
		try {
			$options = array(
				'ids'           => (string) $this->run_ids['about'],
				'cache-renders' => $dir,
				'cache-ttl'     => '120',
				'jobs'          => 'auto',
				'workers'       => true,
				'http-jobs'     => '4',
			);
			$first   = $this->tpi_cli( 'verify', $options );
			$this->assertStringContainsString( 'Render cache:', $first );
			$this->assertMatchesRegularExpression( '/Render cache: 0 reused, [1-9]\d* rendered\./', $first );
			$second = $this->tpi_cli( 'verify', $options );
			$this->assertMatchesRegularExpression( '/Render cache: [1-9]\d* reused,/', $second );

			file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temporary baseline.
				$file,
				(string) wp_json_encode(
					array(
						'format' => 1,
						'home'   => '',
						'pages'  => array(),
					)
				)
			);
			$baseline = $this->tpi_cli(
				'verify',
				array(
					'baseline'      => $file,
					'cache-renders' => $dir,
					'jobs'          => '2',
					'workers'       => true,
				)
			);
			$this->assertSame( 0, $this->run_exit, $baseline );
			$this->assertStringContainsString( 'Render cache:', $baseline );

			putenv( 'CFPLL_TPI_CPUS' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- Exercise CPU detection.
			$auto = $this->tpi_cli(
				'verify',
				array(
					'ids'  => (string) $this->run_ids['about'],
					'jobs' => 'auto',
				)
			);
			$this->assertStringContainsString( 'translated URLs render the same.', $auto );
		} finally {
			if ( false === $previous ) {
				putenv( 'CFPLL_TPI_CPUS' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- Restore environment.
			} else {
				putenv( 'CFPLL_TPI_CPUS=' . $previous ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- Restore environment.
			}
			if ( is_file( $file ) ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test cleanup.
			}
			foreach ( (array) glob( $dir . '/*' ) as $cached ) {
				if ( is_string( $cached ) && is_file( $cached ) ) {
					unlink( $cached ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test cleanup.
				}
			}
			if ( is_dir( $dir ) ) {
				rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test cleanup.
			}
		}
	}

	/**
	 * `verify --baseline --http-render` fetches the matched Polylang URL over HTTP and compares its
	 * status and head with the baseline.
	 *
	 * @spec TPI-55
	 */
	public function test_verify_baseline_http_render_fetches_the_same_origin_page(): void {
		$dir   = trailingslashit( get_temp_dir() ) . 'cfpll-verify-http-' . wp_generate_password( 8, false );
		$cache = trailingslashit( get_temp_dir() ) . 'cfpll-verify-http-cache-' . wp_generate_password( 8, false );
		$port  = $this->free_port();
		$log   = $dir . '/server.log';
		$file  = $dir . '/baseline.json';
		$proc  = false;
		$pipes = array();
		wp_mkdir_p( $dir );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		file_put_contents(
			$dir . '/router.php',
			'<?php
			header( "Content-Type: text/html; charset=utf-8" );
			echo "<!doctype html><html lang=\"\"><head><title></title><meta name=\"description\" content=\"\"></head><body></body></html>";
			'
		);
		$origin = 'http://127.0.0.1:' . $port;
		$filter = static function ( $url, $path = '' ) use ( $origin ): string {
			unset( $url );
			$path = (string) $path;
			return $origin . ( '' === $path ? '/' : '/' . ltrim( $path, '/' ) );
		};
		add_filter( 'home_url', $filter, 10, 2 );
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
			file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temporary baseline.
				$file,
				(string) wp_json_encode(
					array(
						'format' => 1,
						'home'   => $origin,
						'pages'  => array(
							array(
								'url'         => $origin . '/',
								'status'      => 200,
								'lang'        => '',
								'title'       => '',
								'description' => '',
								'h1'          => '',
								'canonical'   => '',
								'robots'      => '',
								'hreflang'    => array(),
							),
						),
					)
				)
			);
			$options = array(
				'baseline'      => $file,
				'http-render'   => true,
				'http-jobs'     => '2',
				'cache-renders' => $cache,
				'cache-ttl'     => '120',
			);
			$out     = $this->tpi_cli( 'verify', $options );
			$this->assertSame( 0, $this->run_exit, $out );
			$this->assertStringContainsString( '1 baseline URLs matched.', $out );
			$this->assertStringContainsString( 'Render cache: 0 reused, 1 rendered.', $out );

			$again = $this->tpi_cli( 'verify', $options );
			$this->assertSame( 0, $this->run_exit, $again );
			$this->assertStringContainsString( 'Render cache: 1 reused, 0 rendered.', $again, 'The HTTP render is served from the cache on a second run.' );
		} finally {
			remove_filter( 'home_url', $filter, 10 );
			if ( is_resource( $proc ) ) {
				proc_terminate( $proc );
				proc_close( $proc );
			}
			foreach ( array( $dir, $cache ) as $clean ) {
				foreach ( (array) glob( $clean . '/*' ) as $created ) {
					if ( is_string( $created ) && is_file( $created ) ) {
						unlink( $created ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test cleanup.
					}
				}
				if ( is_dir( $clean ) ) {
					rmdir( $clean ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test cleanup.
				}
			}
		}
	}

	/**
	 * An unusable cache directory and `--http-render` without `--baseline` stop `verify` with a clear
	 * error before rendering anything.
	 *
	 * @spec TPI-55
	 */
	public function test_verify_rejects_an_unusable_cache_and_http_render_without_baseline(): void {
		$target = trailingslashit( get_temp_dir() ) . 'cfpll-verify-options-target-' . wp_generate_password( 8, false );
		$link   = $target . '-link';
		wp_mkdir_p( $target );
		try {
			if ( function_exists( 'symlink' ) ) {
				$this->assertTrue( symlink( $target, $link ) );
				$out = $this->tpi_cli( 'verify', array( 'cache-renders' => $link ) );
				$this->assertSame( 1, $this->run_exit, $out );
				$this->assertStringContainsString( 'render cache directory is not writable', $out );
				unlink( $link ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test cleanup.
			}
			$out = $this->tpi_cli(
				'verify',
				array(
					'http-render' => true,
					'ids'         => (string) $this->run_ids['about'],
				)
			);
			$this->assertSame( 1, $this->run_exit, $out );
			$this->assertStringContainsString( '--http-render works only with --baseline', $out );
		} finally {
			if ( is_link( $link ) ) {
				unlink( $link ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test cleanup.
			}
			if ( is_dir( $target ) ) {
				rmdir( $target ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test cleanup.
			}
		}
	}

	/**
	 * A home URL with a subdirectory still resolves each language base for persistent workers.
	 *
	 * @spec TPI-55
	 */
	public function test_verify_worker_bases_strip_a_subdirectory_home(): void {
		$fr = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'a-propos',
				'post_title'  => 'À propos',
				'post_status' => 'publish',
			)
		);
		$this->assertIsInt( $fr );
		pll_set_post_language( $fr, 'fr' );
		pll_save_post_translations(
			array(
				'en' => $this->run_ids['about'],
				'fr' => $fr,
			)
		);
		$filter = static function ( $url, $path = '' ): string {
			unset( $url );
			$path = (string) $path;
			return 'http://example.org/sub' . ( '' === $path ? '' : '/' . ltrim( $path, '/' ) );
		};
		add_filter( 'home_url', $filter, 10, 2 );
		try {
			$out = $this->tpi_cli(
				'verify',
				array(
					'ids'     => (string) $this->run_ids['about'],
					'jobs'    => '2',
					'workers' => true,
				)
			);
			$this->assertStringContainsString( 'Differences:', $out );
		} finally {
			remove_filter( 'home_url', $filter, 10 );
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
