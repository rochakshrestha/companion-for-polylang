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
		$this->remove_directory( $this->dir );
		delete_option( Writer::RUNS_OPTION );
		parent::tear_down();
	}

	/**
	 * Deletes a test directory's files and the directory itself.
	 *
	 * @param string $dir Directory.
	 */
	private function remove_directory( string $dir ): void {
		foreach ( (array) glob( $dir . '/*' ) as $file ) {
			if ( is_string( $file ) && is_file( $file ) ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test cleanup.
			}
		}
		if ( '' !== $dir && is_dir( $dir ) ) {
			rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test cleanup.
		}
	}

	/**
	 * `from_options` builds a cache only when enabled, honors an explicit directory and TTL, and falls
	 * back to the default directory for an empty path.
	 *
	 * @spec TPI-20
	 */
	public function test_render_cache_options_parse_flag_directory_and_ttl(): void {
		$this->assertNull( RenderCache::from_options( array() ) );
		foreach ( array( false, 0, '0', 'false', null ) as $off ) {
			$this->assertNull( RenderCache::from_options( array( 'cache-renders' => $off ) ) );
		}
		$explicit = RenderCache::from_options(
			array(
				'cache-renders' => $this->dir,
				'cache-ttl'     => '30',
			)
		);
		$this->assertInstanceOf( RenderCache::class, $explicit );
		$this->assertTrue( $explicit->ready() );
		$job    = array(
			'require' => '/path/pll-context.php',
			'url'     => home_url( '/fr/page/' ),
			'command' => array( 'cfpll-tpi-render', '{out}' ),
		);
		$result = array(
			'status'   => 200,
			'location' => '',
			'html'     => '<html>ok</html>',
		);
		$explicit->put( $job, $result );
		$this->assertSame( $result, $explicit->get( $job ) );

		$default_dir = RenderCache::default_dir();
		try {
			$default = RenderCache::from_options( array( 'cache-renders' => true ) );
			$this->assertInstanceOf( RenderCache::class, $default );
			$this->assertTrue( $default->ready() );
			$empty = RenderCache::from_options( array( 'cache-renders' => '' ) );
			$this->assertInstanceOf( RenderCache::class, $empty );
			$this->assertTrue( $empty->ready() );
		} finally {
			$this->remove_directory( $default_dir );
		}
	}

	/**
	 * Editing a TranslatePress dictionary table invalidates cached renders.
	 *
	 * @spec TPI-20
	 */
	public function test_render_cache_invalidates_when_translatepress_dictionary_changes(): void {
		global $wpdb;
		$table  = $wpdb->prefix . 'trp_dictionary_en_us';
		$job    = array(
			'require' => '/path/tp-context.php',
			'url'     => home_url( '/fr/page/' ),
			'command' => array( 'cfpll-tpi-child', 'render', '{out}' ),
		);
		$result = array(
			'status'   => 200,
			'location' => '',
			'html'     => '<html>ok</html>',
		);
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Temporary TranslatePress fixture table.
		$wpdb->query( "CREATE TABLE IF NOT EXISTS {$table} ( id bigint(20) NOT NULL AUTO_INCREMENT PRIMARY KEY, original longtext NOT NULL, translated longtext NOT NULL, status int(20) DEFAULT 0 )" );
		$wpdb->insert(
			$table,
			array(
				'original'   => 'Hello',
				'translated' => 'Bonjour',
				'status'     => 2,
			)
		);
		// phpcs:enable
		try {
			$cache = new RenderCache( $this->dir, 60 );
			$cache->put( $job, $result );
			$this->assertSame( $result, ( new RenderCache( $this->dir, 60 ) )->get( $job ) );
			$wpdb->update( $table, array( 'translated' => 'Salut' ), array( 'id' => 1 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Temporary fixture table.
			$this->assertNull( ( new RenderCache( $this->dir, 60 ) )->get( $job ), 'A dictionary change changes the fingerprint.' );
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Temporary TranslatePress fixture table.
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		}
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
	 * Malformed cache entries miss, an unready cache ignores writes, and a failed atomic replace leaves
	 * no temporary file behind.
	 *
	 * @spec TPI-20
	 */
	public function test_render_cache_handles_malformed_entries_and_write_failures(): void {
		$job    = array(
			'require' => '/path/pll-context.php',
			'url'     => home_url( '/fr/page/' ),
			'command' => array( 'cfpll-tpi-render', '{out}' ),
		);
		$result = array(
			'status'   => 200,
			'location' => '',
			'html'     => '<html>ok</html>',
		);
		$cache  = new RenderCache( $this->dir, 60 );
		$cache->put( $job, $result );
		$files = (array) glob( $this->dir . '/render-*.json' );
		$this->assertCount( 1, $files );
		$file = (string) $files[0];

		file_put_contents( $file, 'not json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		$this->assertNull( ( new RenderCache( $this->dir, 60 ) )->get( $job ), 'Invalid JSON misses.' );

		file_put_contents( $file, '{"result":{"status":"bad","location":"","html":""}}' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		$this->assertNull( ( new RenderCache( $this->dir, 60 ) )->get( $job ), 'An entry with the wrong result shape misses.' );

		unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test fixture.
		wp_mkdir_p( $file );
		$cache->put( $job, $result );
		$this->assertSame( array(), (array) glob( $this->dir . '/render-*.json.tmp-*' ), 'A failed rename removes its temporary file.' );
		rmdir( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test cleanup.

		if ( function_exists( 'symlink' ) ) {
			$target = $this->dir . '-unready-target';
			$link   = $this->dir . '-unready-link';
			wp_mkdir_p( $target );
			$this->assertTrue( symlink( $target, $link ) );
			( new RenderCache( $link, 60 ) )->put( $job, $result );
			$this->assertSame( array(), (array) glob( $target . '/*' ), 'An unready cache writes nothing.' );
			unlink( $link ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test cleanup.
			rmdir( $target ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test cleanup.
		}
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

		$fresh = new RenderCache( $this->dir, 60 );
		$fresh->put( $job, $result );
		$previous_public = get_option( 'blog_public' );
		update_option( 'blog_public', '0' === (string) $previous_public ? '1' : '0' );
		try {
			$this->assertNull( ( new RenderCache( $this->dir, 60 ) )->get( $job ), 'Changing blog_public changes the fingerprint.' );
		} finally {
			update_option( 'blog_public', $previous_public );
		}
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
		$stale_tmp    = $this->dir . '/render-dead.json.tmp-old';
		file_put_contents( $stale_tmp, 'partial' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		touch( $stale_tmp, time() - 7200 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Test expiry.
		$next = new RenderCache( $this->dir, 60 );
		$next->put( $other, $two );
		$files = (array) glob( $this->dir . '/render-*.json' );
		$this->assertCount( 1, $files, 'The expired entry is pruned when a new entry is written.' );
		$this->assertFileDoesNotExist( $stale_tmp, 'A stale temporary cache file is pruned.' );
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
