<?php
/**
 * Persistent render cache for repeated verify runs.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Unit;

use CompanionForPolylang\Modules\Tpi\RenderCache;
use CompanionForPolylang\Modules\Tpi\Writer;
use WP_UnitTestCase;

/**
 * Render cache hits, TTL expiry and state-fingerprint invalidation.
 */
class RenderCacheTest extends WP_UnitTestCase {

	/**
	 * Directory created for the test.
	 *
	 * @var string
	 */
	private string $dir = '';

	/**
	 * Builds a unique cache directory.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->dir = trailingslashit( get_temp_dir() ) . 'cfpll-render-cache-test-' . wp_generate_password( 8, false );
	}

	/**
	 * Removes the cache directory.
	 */
	public function tear_down(): void {
		foreach ( (array) glob( $this->dir . '/*' ) as $file ) {
			if ( is_string( $file ) && is_file( $file ) ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test cleanup.
			}
		}
		if ( is_dir( $this->dir ) ) {
			rmdir( $this->dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test cleanup.
		}
		delete_option( Writer::RUNS_OPTION );
		parent::tear_down();
	}

	/**
	 * A stored render is served on a new cache instance, expires after its TTL, and is invalidated by
	 * a new recorded import run.
	 *
	 * @spec TPI-20
	 */
	public function test_render_cache_hits_expires_and_invalidates_on_run_change(): void {
		$job    = array(
			'require' => '/path/tp-context.php',
			'url'     => home_url( '/fr/page/' ),
			'command' => array( 'cfpll-tpi-child', 'render', '{out}' ),
		);
		$result = array(
			'status'   => 200,
			'location' => '',
			'html'     => '<html><title>Bonjour</title></html>',
		);
		$cache  = new RenderCache( $this->dir, 60 );
		$this->assertTrue( $cache->ready() );
		$this->assertNull( $cache->get( $job ), 'A cold cache misses.' );
		$cache->put( $job, $result );

		$again = new RenderCache( $this->dir, 60 );
		$this->assertSame( $result, $again->get( $job ), 'A new cache instance hits the stored render.' );
		$this->assertSame( 1, $again->hits );

		$stale = new RenderCache( $this->dir, 1 );
		$file  = (array) glob( $this->dir . '/render-*.json' );
		$this->assertCount( 1, $file );
		touch( (string) $file[0], time() - 120 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Test expiry.
		$this->assertNull( $stale->get( $job ), 'A cache entry older than its TTL misses.' );
		touch( (string) $file[0], time() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Restore mtime.

		$valid = new RenderCache( $this->dir, 60 );
		$this->assertNotNull( $valid->get( $job ) );
		update_option( Writer::RUNS_OPTION, array( 1 => array( 'id' => 1 ) ), false );
		$changed = new RenderCache( $this->dir, 60 );
		$this->assertNull( $changed->get( $job ), 'A new recorded import run changes the fingerprint.' );
	}

	/**
	 * Changing a widget's stored content or its sidebar assignment invalidates cached renders.
	 *
	 * @spec TPI-20
	 */
	public function test_render_cache_invalidates_when_widget_content_changes(): void {
		$job    = array(
			'require' => '/path/pll-context.php',
			'url'     => home_url( '/fr/page/' ),
			'command' => array( 'cfpll-tpi-render', '{out}' ),
		);
		$result = array(
			'status'   => 200,
			'location' => '',
			'html'     => '<html><title>Bonjour</title></html>',
		);
		update_option(
			'widget_text',
			array(
				2 => array(
					'title' => 'First',
					'text'  => 'Hello',
				),
			),
			false
		);
		$cache = new RenderCache( $this->dir, 60 );
		$cache->put( $job, $result );
		$this->assertSame( $result, ( new RenderCache( $this->dir, 60 ) )->get( $job ) );

		update_option(
			'widget_text',
			array(
				2 => array(
					'title' => 'Second',
					'text'  => 'Changed',
				),
			),
			false
		);
		$this->assertNull( ( new RenderCache( $this->dir, 60 ) )->get( $job ), 'A changed widget instance changes the fingerprint.' );
		delete_option( 'widget_text' );
	}

	/**
	 * Expired entries are pruned when a new entry is written, and a symlink cache directory is refused.
	 *
	 * @spec TPI-20
	 */
	public function test_render_cache_prunes_expired_entries_and_rejects_symlink_directory(): void {
		$job   = array(
			'require' => '/path/pll-context.php',
			'url'     => home_url( '/fr/page/' ),
			'command' => array( 'cfpll-tpi-render', '{out}' ),
		);
		$one   = array(
			'status'   => 200,
			'location' => '',
			'html'     => '<html>one</html>',
		);
		$two   = array(
			'status'   => 200,
			'location' => '',
			'html'     => '<html>two</html>',
		);
		$cache = new RenderCache( $this->dir, 60 );
		$cache->put( $job, $one );
		$files = (array) glob( $this->dir . '/render-*.json' );
		$this->assertCount( 1, $files );
		touch( (string) $files[0], time() - 120 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Test expiry.
		$other        = $job;
		$other['url'] = home_url( '/fr/other/' );
		$next         = new RenderCache( $this->dir, 60 );
		$next->put( $other, $two );
		$files = (array) glob( $this->dir . '/render-*.json' );
		$this->assertCount( 1, $files, 'The expired entry is pruned when a new entry is written.' );
		$this->assertNotNull( $next->get( $other ) );

		if ( function_exists( 'symlink' ) ) {
			$target = $this->dir . '-target';
			$link   = $this->dir . '-link';
			wp_mkdir_p( $target );
			$this->assertTrue( symlink( $target, $link ) );
			$linked = new RenderCache( $link, 60 );
			$this->assertFalse( $linked->ready(), 'A symlink cache directory is refused.' );
			unlink( $link ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test cleanup.
			rmdir( $target ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test cleanup.
		}
	}
}
