<?php
/**
 * Tests the BLK module's read rule, coexistence and cost (docs/specs/block-ids.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Options;
use CompanionForPolylang\Plugin;
use CompanionForPolylang\Tests\Fixtures\BlkSite;
use WP_UnitTestCase;

/**
 * Each copy is DUP's "+" request for fr, with DUP on, unless a test says otherwise.
 */
class BlkGuardsTest extends WP_UnitTestCase {

	use BlkSite;

	/**
	 * Languages, Polylang's objects, pretty permalinks and an administrator.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_blk_site();
	}

	/**
	 * Restores Polylang and the request.
	 */
	public function tear_down(): void {
		$this->tear_down_blk_site();
		parent::tear_down();
	}

	/**
	 * Page N (published) whose fr translation N_fr is the administrator's private page, and category
	 * C with C_fr.
	 *
	 * @return array{n: int, n_fr: int, c: int, c_fr: int}
	 */
	private function private_target(): array {
		$map  = $this->resolve_placeholders( '{{post:page_n:fr}} {{term:c:fr}}' );
		$n_fr = (int) $map['{{post:page_n:fr}}'];
		wp_update_post(
			array(
				'ID'          => $n_fr,
				'post_status' => 'private',
				'post_author' => get_current_user_id(),
			)
		);
		return array(
			'n'    => (int) $map['{{post:page_n}}'],
			'n_fr' => $n_fr,
			'c'    => (int) $map['{{term:c}}'],
			'c_fr' => (int) $map['{{term:c:fr}}'],
		);
	}

	/**
	 * A link to N and a link to C.
	 *
	 * @param int $n Page.
	 * @param int $c Category.
	 */
	private static function links( int $n, int $c ): string {
		return self::nav_link( $n, (string) get_permalink( $n ) ) . "\n" . self::nav_link( $c, (string) get_term_link( $c ), 'taxonomy', 'category' );
	}

	/**
	 * An author who can read N but not N_fr keeps N; the term link is still mapped. Control: the
	 * administrator's copy stores N_fr. The source is a post, because an author cannot create pages.
	 *
	 * @spec BLK-12
	 * @group pending
	 * @group security
	 */
	public function test_a_translation_the_user_cannot_read_is_not_used(): void {
		$this->boot_blk();
		$this->assert_blk_booted();
		$t      = $this->private_target();
		$source = self::links( $t['n'], $t['c'] );

		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$post   = $this->make_post(
			'en',
			array(
				'post_status' => 'publish',
				'post_author' => $author,
			)
		);
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_content' => $source ), array( 'ID' => $post ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_post_cache( $post );

		$admin = $this->new_translation( $post )->post_content;
		$this->assertStringContainsString( '"id":' . $t['n_fr'] . ',', $admin, 'Control: the administrator\'s copy stores N_fr.' );

		wp_set_current_user( $author );
		$this->assertTrue( current_user_can( 'read_post', $t['n'] ), 'Fixture: the author can read N.' );
		$this->assertFalse( current_user_can( 'read_post', $t['n_fr'] ), 'Fixture: the author cannot read N_fr.' );

		$content = $this->new_translation( $post )->post_content;

		$this->assertSame( self::nav_link( $t['n'], (string) get_permalink( $t['n'] ) ) . "\n" . self::nav_link( $t['c_fr'], (string) get_term_link( $t['c_fr'] ), 'taxonomy', 'category' ), $content );
	}

	/**
	 * With no logged-in user (WP-CLI, cron, an import), IDs are mapped without the read check. The copy
	 * runs through `cfpll_duplicate_field`, which DUP and BULK both apply. Control: an author who
	 * cannot read N_fr gets N through the same call.
	 *
	 * @spec BLK-13
	 * @group pending
	 * @group security
	 */
	public function test_with_no_user_ids_are_mapped_without_the_read_check(): void {
		$this->boot_blk();
		$this->assert_blk_booted();
		$t      = $this->private_target();
		$source = $this->source_with_content( self::links( $t['n'], $t['c'] ) );
		$target = $this->make_post( 'fr', array( 'post_type' => 'page' ) );
		$copy   = static fn() => apply_filters( 'cfpll_duplicate_field', get_post_field( 'post_content', $source, 'raw' ), 'post_content', $source, $target, 'fr' );

		$this->login( 'author' );
		$this->assertStringContainsString( '"id":' . $t['n'] . ',', (string) $copy(), 'Control: a user who cannot read N_fr keeps N.' );

		wp_set_current_user( 0 );
		$this->assertFalse( current_user_can( 'read_post', $t['n_fr'] ), 'Fixture: N_fr is private, so no read capability exists.' );

		$this->assertSame( self::links( $t['n_fr'], $t['c_fr'] ), $copy() );
	}

	/**
	 * Off by default and overlapping Polylang Pro; with the module off, a copy is DUP's alone. Control:
	 * switched on, the link maps.
	 *
	 * @spec BLK-14
	 * @group pending
	 * @group coexistence
	 */
	public function test_off_by_default_overlaps_pro_and_off_changes_nothing(): void {
		delete_option( Options::OPTION_NAME );
		$plugin = new Plugin();
		$plugin->boot();
		$this->assertArrayHasKey( 'blk', $plugin->registry()->all(), 'No module with id "blk" is registered.' );
		$this->assertNotContains( 'blk', $plugin->registry()->booted() );
		$this->assertTrue( $plugin->registry()->all()['blk']->overlaps_pro() );

		$map  = $this->resolve_placeholders( '{{post:page_n:fr}}' );
		$n    = (int) $map['{{post:page_n}}'];
		$fr   = (int) $map['{{post:page_n:fr}}'];
		$link = self::nav_link( $n, (string) get_permalink( $n ) );
		$off  = self::with_hooks_restored(
			function () use ( $link ) {
				$this->boot_blk( false );
				$this->assert_blk_registered_not_booted();
				return $this->copy_content( $link );
			}
		);
		$this->assertSame( $link, $off, 'With the module off, the copy is DUP\'s.' );

		$this->boot_blk();
		$this->assert_blk_booted();
		$this->assertSame( self::nav_link( $fr, (string) get_permalink( $fr ) ), $this->copy_content( $link ), 'Control: switched on, the link maps.' );
	}

	/**
	 * The module changes nothing that DUP or ACF-10 map: the `dup-and-acf-attributes` case copied with
	 * the module off and on differs only in its navigation link opener.
	 *
	 * @spec BLK-15
	 * @group pending
	 * @group coexistence
	 */
	public function test_dup_and_acf_attributes_are_left_alone(): void {
		list( $input ) = self::blk_fixture( 'dup-and-acf-attributes' );
		$link          = '<!-- wp:navigation-link {"label":"About","type":"page","kind":"post-type","id":{{post:page_n}},"url":"{{url:page_n}}"} /-->';
		$to            = '<!-- wp:navigation-link {"label":"About","type":"page","kind":"post-type","id":{{post:page_n:fr}},"url":"{{url:page_n:fr}}"} /-->';
		$map           = $this->resolve_placeholders( $input . $to . ' {{term:c:fr}}' );
		$this->assertStringContainsString( $link, $input, 'Fixture: the case holds the navigation link.' );
		$source = strtr( $input, $map );

		$off = self::with_hooks_restored(
			function () use ( $source ) {
				$this->boot_blk( false );
				$this->assert_blk_registered_not_booted();
				return $this->copy_content( $source );
			}
		);
		$this->boot_blk();
		$this->assert_blk_booted();
		$on = $this->copy_content( $source );

		$this->assertNotSame( $off, $on, 'Control: the module changes the navigation link.' );
		$this->assertSame( str_replace( strtr( $link, $map ), strtr( $to, $map ), $off ), $on );
	}

	/**
	 * No query from the module on a front-end request or an admin request that copies nothing; during a
	 * copy, its queries do not grow when the same `id` appears 20 times instead of once. Caches are
	 * flushed before each measured copy, so the lookups are not hidden by a warm cache.
	 *
	 * @spec BLK-18
	 * @group pending
	 * @group performance
	 */
	public function test_the_module_costs_no_query_outside_a_copy_and_one_lookup_per_id(): void {
		$this->boot_blk( true, array( 'acf' => false ) );
		$this->assert_blk_booted();
		$map  = $this->resolve_placeholders( '{{post:page_n:fr}} {{term:c:fr}}' );
		$n    = (int) $map['{{post:page_n}}'];
		$c    = (int) $map['{{term:c}}'];
		$page = $this->source_with_content( self::links( $n, $c ) );

		$front = $this->attributed_queries(
			function () use ( $page ) {
				$this->go_to( (string) get_permalink( $page ) );
				while ( have_posts() ) {
					the_post();
					apply_filters( 'the_content', get_the_content() );
				}
				wp_reset_postdata();
			}
		);
		$admin = $this->attributed_queries(
			static function () use ( $page ) {
				set_current_screen( 'edit-page' );
				ob_start();
				do_action( 'admin_notices' );
				ob_end_clean();
				get_the_title( $page );
			}
		);
		set_current_screen( 'front' );
		$this->assertNotSame( array(), $front, 'Control: the query recorder sees the front-end request.' );
		$this->assertSame( array(), self::from_module( $front ), 'Front-end request: queries from the module.' );
		$this->assertSame( array(), self::from_module( $admin ), 'Admin request: queries from the module.' );

		$one    = $this->source_with_content( self::links( $n, $c ) );
		$twenty = $this->source_with_content( implode( "\n", array_fill( 0, 20, self::links( $n, $c ) ) ) );
		wp_cache_flush();
		$q_one = $this->attributed_queries(
			function () use ( $one ) {
				$this->new_translation( $one );
			}
		);
		wp_cache_flush();
		$q_twenty = $this->attributed_queries(
			function () use ( $twenty ) {
				$this->new_translation( $twenty );
			}
		);
		$this->assertNotSame( array(), $q_twenty, 'Control: the query recorder sees the copy\'s own queries.' );
		$this->assertNotSame( array(), self::from_module( $q_one ), 'Control: the module\'s lookups are recorded after the cache flush.' );
		$this->assertCount( count( self::from_module( $q_one ) ), self::from_module( $q_twenty ), 'Module queries for 20 links to the same objects vs one.' );
	}

	/**
	 * Queries a callback runs, each with its call stack.
	 *
	 * @param callable $run Callback.
	 * @return array<int, array{sql: string, frames: string[]}>
	 */
	private function attributed_queries( callable $run ): array {
		$queries  = array();
		$recorder = static function ( $query ) use ( &$queries ) {
			$queries[] = array(
				'sql'    => (string) $query,
				'frames' => array_map( 'strval', (array) wp_debug_backtrace_summary( null, 0, false ) ), // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_wp_debug_backtrace_summary -- attributes each query to its caller.
			);
			return $query;
		};
		add_filter( 'query', $recorder, PHP_INT_MAX );
		$run();
		remove_filter( 'query', $recorder, PHP_INT_MAX );
		return $queries;
	}

	/**
	 * Queries issued from Companion code other than the tests and DUP (whose copy the module joins),
	 * each with its stack.
	 *
	 * @param array<int, array{sql: string, frames: string[]}> $queries Recorded queries.
	 * @return string[]
	 */
	private static function from_module( array $queries ): array {
		$out = array();
		foreach ( $queries as $q ) {
			foreach ( $q['frames'] as $frame ) {
				if ( str_starts_with( $frame, 'CompanionForPolylang\\' ) && ! str_starts_with( $frame, 'CompanionForPolylang\\Tests\\' ) && ! str_starts_with( $frame, 'CompanionForPolylang\\Modules\\Dup\\' ) && ! str_starts_with( $frame, 'CompanionForPolylang\\Plugin' ) ) {
					$out[] = $q['sql'] . ' <- ' . implode( ', ', $q['frames'] );
					break;
				}
			}
		}
		return $out;
	}
}
