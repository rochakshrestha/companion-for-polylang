<?php
/**
 * Persistent worker path of the render spawner: one batch per language base URL and sequential fallback
 * for pages a worker did not return.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Unit;

use CompanionForPolylang\Modules\Tpi\Spawner;
use CompanionForPolylang\Modules\Tpi\Worker;
use CompanionForPolylang\Tests\Fixtures\TpImportFakes;
use WP_UnitTestCase;

/**
 * Spawner workers with a test process runner.
 */
class SpawnerWorkersTest extends WP_UnitTestCase {

	/**
	 * Restores the real runner and fixtures.
	 */
	public function tear_down(): void {
		Spawner::use_runner( null );
		TpImportFakes::reset();
		parent::tear_down();
	}

	/**
	 * Polylang jobs grouped by language base run through one worker batch per base; a page the worker
	 * does not write falls back to a sequential render.
	 *
	 * @spec TPI-55
	 */
	public function test_persistent_worker_batches_by_base_and_falls_back_for_missing_pages(): void {
		TpImportFakes::reset();
		TpImportFakes::$render = static function (): string {
			return '<html>fallback</html>';
		};
		$calls                 = array();
		$worker                = static function ( string $context_file, string $base, string $batch, string $log ) use ( &$calls ): mixed {
			$calls[] = array(
				'context' => $context_file,
				'base'    => $base,
				'batch'   => $batch,
				'log'     => $log,
			);
			file_put_contents( $log, 'worker failed' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test worker output.
			$raw = (string) file_get_contents( $batch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Internal temp batch.
			foreach ( (array) json_decode( $raw, true ) as $job ) {
				if ( str_contains( (string) $job['url'], 'missing' ) ) {
					continue;
				}
				file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test worker output.
					(string) $job['out'],
					(string) wp_json_encode(
						array(
							'status'   => 200,
							'location' => '',
							'html'     => '<html>' . $job['url'] . '</html>',
						)
					)
				);
			}
			return fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Test process handle.
		};
		Spawner::use_runner(
			array(
				'open'      => static function (): mixed {
					return fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Test process handle.
				},
				'wait'      => static function ( $process ): int {
					if ( is_resource( $process ) ) {
						fclose( $process ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Test process handle.
					}
					return 1;
				},
				'terminate' => static function ( $process ): void {
					unset( $process );
				},
				'worker'    => $worker,
			)
		);
		$jobs = array(
			'fr:one'     => self::job( home_url( '/fr/' ), home_url( '/fr/one/' ) ),
			'fr:missing' => self::job( home_url( '/fr/' ), home_url( '/fr/missing/' ) ),
			'home:one'   => self::job( home_url( '/' ), home_url( '/about/' ) ),
		);
		$out  = Spawner::run( $jobs, 2, null, true );
		$this->assertSame( 200, $out['fr:one']['status'] ?? null );
		$this->assertSame( '<html>' . home_url( '/fr/one/' ) . '</html>', $out['fr:one']['html'] ?? null );
		$this->assertSame( 200, $out['home:one']['status'] ?? null );
		$this->assertSame( '<html>fallback</html>', $out['fr:missing']['html'] ?? null, 'A missing page falls back to a sequential render.' );
		$this->assertCount( 2, $calls, 'One worker batch per language base.' );
		$this->assertEqualsCanonicalizing(
			array( home_url( '/fr/' ), home_url( '/' ) ),
			array_column( $calls, 'base' )
		);
		$lines = implode( "\n", TpImportFakes::$lines );
		$this->assertStringContainsString( 'worker failed', $lines );
		$this->assertStringContainsString(
			'Persistent render worker did not return every page; falling back to sequential renders.',
			$lines
		);
	}

	/**
	 * The worker entry point returns early without a readable batch file, and the real worker process
	 * starter reports failure when no process can be opened.
	 *
	 * @spec TPI-55
	 */
	public function test_worker_entry_point_and_unavailable_process_start(): void {
		TpImportFakes::reset();
		$file = trailingslashit( get_temp_dir() ) . 'cfpll-worker-batch-' . wp_generate_password( 8, false ) . '.json';
		file_put_contents( $file, '[]' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		try {
			Worker::run( array( $file ) );
			$this->assertFileExists( $file, 'The worker entry point leaves its batch file alone when it stops early.' );
			$method = new \ReflectionMethod( Spawner::class, 'start_worker_process' );
			$out    = $method->invoke( null, '/path/pll-context.php', home_url( '/' ), $file, $file . '.log' );
			$this->assertNull( $out, 'A worker process that cannot be opened returns null.' );
		} finally {
			unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test cleanup.
		}
	}

	/**
	 * After a forked child exits, the parent closes and reopens its database connection so the next
	 * child does not inherit the connection the child's shutdown closed.
	 *
	 * @spec TPI-55
	 */
	public function test_worker_reconnects_database_after_a_forked_child_exits(): void {
		global $wpdb;
		$previous = $wpdb;
		$fake     = new class() {
			/**
			 * Close calls.
			 *
			 * @var int
			 */
			public int $closed = 0;

			/**
			 * Connect calls.
			 *
			 * @var int
			 */
			public int $connected = 0;

			/**
			 * Closes the connection.
			 */
			public function close(): bool {
				++$this->closed;
				return true;
			}

			/**
			 * Reconnects.
			 *
			 * @param bool $allow_bail Whether to bail on failure.
			 */
			public function db_connect( $allow_bail = true ): bool {
				unset( $allow_bail );
				++$this->connected;
				return true;
			}
		};
		$wpdb     = $fake; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test double for the DB connection.
		try {
			$method = new \ReflectionMethod( Worker::class, 'reconnect_database' );
			$method->setAccessible( true );
			$method->invoke( null );
			$this->assertSame( 1, $fake->closed );
			$this->assertSame( 1, $fake->connected );
		} finally {
			$wpdb = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the real DB connection.
		}
	}

	/**
	 * A job with a worker descriptor.
	 *
	 * @param string $base Base URL.
	 * @param string $url  Target URL.
	 * @return array<string, mixed>
	 */
	private static function job( string $base, string $url ): array {
		return array(
			'require' => '/path/pll-context.php',
			'url'     => $url,
			'command' => array( 'cfpll-tpi-render', '{out}' ),
			'worker'  => array(
				'context' => 'pll',
				'url'     => $url,
				'source'  => '',
				'base'    => $base,
			),
		);
	}
}
