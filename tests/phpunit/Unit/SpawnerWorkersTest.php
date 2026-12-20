<?php
/**
 * Persistent worker path of the render spawner: one batch per language base URL and sequential fallback
 * for pages a worker did not return.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Unit;

use CompanionForPolylang\Modules\Tpi\Spawner;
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
		$calls  = array();
		$worker = static function ( string $context_file, string $base, string $batch, string $log ) use ( &$calls ): mixed {
			$calls[] = array(
				'context' => $context_file,
				'base'    => $base,
				'batch'   => $batch,
				'log'     => $log,
			);
			$raw     = (string) file_get_contents( $batch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Internal temp batch.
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
					return 0;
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
		$this->assertNull( $out['fr:missing'], 'A page the worker did not return has no result.' );
		$this->assertCount( 2, $calls, 'One worker batch per language base.' );
		$this->assertEqualsCanonicalizing(
			array( home_url( '/fr/' ), home_url( '/' ) ),
			array_column( $calls, 'base' )
		);
		$this->assertStringContainsString(
			'Persistent render worker did not return every page; falling back to sequential renders.',
			implode( "\n", TpImportFakes::$lines )
		);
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
