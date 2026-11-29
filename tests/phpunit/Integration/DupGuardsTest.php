<?php
/**
 * Tests the DUP module's coexistence, security and performance guards (docs/specs/dup.md).
 *
 * @package ToolkitForPolylang
 */

namespace ToolkitForPolylang\Tests\Integration;

use ToolkitForPolylang\Dependency;
use ToolkitForPolylang\Options;
use ToolkitForPolylang\Plugin;
use ToolkitForPolylang\Tests\Fixtures\DupSite;
use WP_UnitTestCase;
use WPDieException;

/**
 * Each negative assertion follows a control that only holds once the module exists: the module is
 * registered or booted, or the positive path ran first in the same test.
 */
class DupGuardsTest extends WP_UnitTestCase {

	use DupSite;

	/**
	 * Languages, post types, Polylang's links and sync.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_dup_site();
	}

	/**
	 * Clears the simulated request.
	 */
	public function tear_down(): void {
		$this->tear_down_dup_site();
		parent::tear_down();
	}

	/**
	 * A published English post with a title, content and an excerpt.
	 *
	 * @param array<string, mixed> $args Overrides.
	 */
	private function source( array $args = array() ): int {
		$defaults = array(
			'post_status'  => 'publish',
			'post_title'   => 'Source title',
			'post_content' => 'Source content',
			'post_excerpt' => 'Source excerpt',
		);
		return $this->make_post( 'en', wp_slash( array_merge( $defaults, $args ) ) );
	}

	/**
	 * A source that Polylang's sync has something to copy from: a translated category, a tag,
	 * public metas (one with two rows) and a featured image with a French translation.
	 *
	 * @param array<string, int> $shared IDs from a previous call to reuse (terms, attachments).
	 * @return array{id: int, shared: array<string, int>}
	 */
	private function rich_source( array $shared = array() ): array {
		if ( ! $shared ) {
			$cat_en = self::factory()->category->create( array( 'name' => 'Furniture' ) );
			$cat_fr = self::factory()->category->create( array( 'name' => 'Mobilier' ) );
			pll_set_term_language( $cat_en, 'en' );
			pll_set_term_language( $cat_fr, 'fr' );
			pll_save_term_translations(
				array(
					'en' => $cat_en,
					'fr' => $cat_fr,
				)
			);
			$thumb_en = $this->make_attachment( 'en' );
			$thumb_fr = $this->make_attachment( 'fr' );
			$this->link_pair( $thumb_en, $thumb_fr );
			$shared = array(
				'cat_en'   => $cat_en,
				'cat_fr'   => $cat_fr,
				'thumb_en' => $thumb_en,
				'thumb_fr' => $thumb_fr,
			);
		}
		$id = $this->source();
		wp_set_post_categories( $id, array( $shared['cat_en'] ) );
		add_post_meta( $id, 'color', 'red' );
		add_post_meta( $id, 'size', 's' );
		add_post_meta( $id, 'size', 'm' );
		set_post_thumbnail( $id, $shared['thumb_en'] );
		return array(
			'id'     => $id,
			'shared' => $shared,
		);
	}

	/**
	 * Term relations and meta rows of a post, in a comparable form.
	 *
	 * @param int $id Post ID.
	 * @return array{terms: array<string, int[]>, meta: array<int, array{0: string, 1: string}>}
	 */
	private function relations( int $id ): array {
		global $wpdb;
		$terms = array();
		foreach ( array( 'category', 'post_tag' ) as $taxonomy ) {
			$ids = wp_get_object_terms( $id, $taxonomy, array( 'fields' => 'ids' ) );
			sort( $ids );
			$terms[ $taxonomy ] = array_map( 'intval', $ids );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- every row, duplicates included.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key NOT LIKE %s ORDER BY meta_key, meta_value", $id, $wpdb->esc_like( '_edit_' ) . '%' ), ARRAY_N );
		return array(
			'terms' => $terms,
			'meta'  => array_map( static fn( $r ) => array( (string) $r[0], (string) $r[1] ), $rows ),
		);
	}

	/**
	 * Polylang copies once on the new auto-draft. DUP off runs first (hooks cannot be removed once the
	 * module boots), then DUP on, each from its own source because Polylang copies once per source.
	 *
	 * @spec DUP-04
	 * @group coexistence
	 * @group pending
	 */
	public function test_polylang_sync_copies_terms_and_metas_exactly_once(): void {
		$this->login();
		$this->assertSame( array( 'taxonomies', 'post_meta', '_thumbnail_id' ), PLL()->options['sync'] );

		// DUP off: what Polylang alone copies.
		$off_source = $this->rich_source();
		$off        = $this->relations( $this->new_translation( $off_source['id'] )->ID );
		$this->assertSame( array( $off_source['shared']['cat_fr'] ), $off['terms']['category'], 'Control: Polylang copied the translated category.' );
		$this->assertContains( array( 'color', 'red' ), $off['meta'], 'Control: Polylang copied the metas.' );
		$this->assertContains( array( '_thumbnail_id', (string) $off_source['shared']['thumb_fr'] ), $off['meta'], 'Control: Polylang copied the featured image.' );

		// DUP on, same data.
		$this->boot_dup();
		$this->assert_dup_booted();
		$on_source = $this->rich_source( $off_source['shared'] );
		$post      = $this->new_translation( $on_source['id'] );

		$this->assertSame( 'Source title', $post->post_title );
		$this->assertSame( $off, $this->relations( $post->ID ) );
		$counts = array_count_values( array_map( static fn( $r ) => $r[0] . '=' . $r[1], $this->relations( $post->ID )['meta'] ) );
		$this->assertSame( 1, $counts['color=red'] );
		$this->assertSame( 1, $counts['size=s'] );
		$this->assertSame( 1, $counts['size=m'] );
		$this->assertSame( 1, $counts[ '_thumbnail_id=' . $on_source['shared']['thumb_fr'] ] );
	}

	/**
	 * @spec DUP-08
	 * @group coexistence
	 * @group pending
	 */
	public function test_module_is_registered_and_off_by_default(): void {
		delete_option( Options::OPTION_NAME );
		$plugin = new Plugin();
		$plugin->boot();

		$this->assertArrayHasKey( 'dup', $plugin->registry()->all() );
		$this->assertNotContains( 'dup', $plugin->registry()->booted() );
	}

	/**
	 * @spec DUP-08
	 * @group coexistence
	 * @group pending
	 */
	public function test_module_overlaps_pro_and_is_held_back_when_pro_is_active(): void {
		$plugin  = new Plugin();
		$modules = $plugin->registry()->all();
		$this->assertArrayHasKey( 'dup', $modules );
		$this->assertTrue( $modules['dup']->overlaps_pro() );

		$booted = $plugin->registry()->boot( array( 'dup' => true ), Dependency::PRO_ACTIVE, $plugin->adapter() );

		$this->assertNotContains( 'dup', $booted );
		$this->assertContains( 'dup', $plugin->registry()->blocked_by_pro() );
	}

	/**
	 * @spec DUP-08
	 * @group coexistence
	 * @group pending
	 */
	public function test_module_off_leaves_new_translation_empty(): void {
		$plugin = $this->boot_dup( false );
		$this->assertArrayHasKey( 'dup', $plugin->registry()->all() );
		$this->assertNotContains( 'dup', $plugin->registry()->booted() );
		$this->login();

		$post = $this->new_translation( $this->source() );

		$this->assert_empty_fields( $post );
		$this->assertSame( array(), $this->duplicated );
	}

	/**
	 * @spec DUP-09
	 * @group security
	 * @group pending
	 */
	public function test_user_who_cannot_read_the_source_gets_nothing(): void {
		$this->boot_dup();
		$this->assert_dup_booted();
		$owner   = $this->login( 'author' );
		$private = $this->source(
			array(
				'post_status' => 'private',
				'post_author' => $owner,
				'post_title'  => 'Private title',
			)
		);

		// Positive path: a user who can read it gets the copy.
		$this->login( 'editor' );
		$this->assertTrue( current_user_can( 'read_post', $private ) );
		$this->assertSame( 'Private title', $this->new_translation( $private )->post_title );
		$this->assertCount( 1, $this->duplicated );
		$this->duplicated = array();

		// Another author cannot read it.
		$this->login( 'author' );
		$this->assertFalse( current_user_can( 'read_post', $private ) );
		$post = $this->new_translation( $private );

		$this->assert_empty_fields( $post );
		$this->assertSame( array(), $this->duplicated );
	}

	/**
	 * Polylang's check_admin_referer() stops an invalid nonce with wp_die(), a WPDieException here.
	 * A missing nonce makes Polylang return no request data. Either way nothing is copied.
	 *
	 * @spec DUP-10
	 * @group security
	 * @group pending
	 */
	public function test_missing_or_invalid_nonce_copies_nothing(): void {
		$this->boot_dup();
		$this->assert_dup_booted();
		$this->login();
		$source = $this->source();

		// Positive path: a valid nonce gets the copy.
		$this->assertSame( 'Source title', $this->new_translation( $source )->post_title );
		$this->assertCount( 1, $this->duplicated );
		$this->duplicated = array();

		// Missing nonce.
		$post = $this->new_translation( $this->source(), 'fr', null, '' );
		$this->assert_empty_fields( $post );

		// Invalid nonce: get_default_post_to_edit() and the editor filter, each allowed to die.
		$this->set_request( $this->source(), 'fr', 'post', 'not-a-nonce' );
		$post = null;
		try {
			$post = get_default_post_to_edit( 'post', true );
		} catch ( WPDieException $e ) {
			unset( $e ); // Polylang stopped the request.
		}
		if ( null !== $post ) {
			$this->assert_empty_fields( $post );
			$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- simulates the request.
			try {
				apply_filters( 'use_block_editor_for_post', true, $post );
			} catch ( WPDieException $e ) {
				unset( $e );
			}
			$this->assert_empty_fields( $post );
		}

		$this->assertSame( array(), $this->duplicated );
	}

	/**
	 * Runs an admin screen that is not a new-translation request: a new post without `from_post`,
	 * the editor filter, and editing an existing post.
	 *
	 * @param int $existing Existing post.
	 */
	private function plain_admin_request( int $existing ): void {
		$GLOBALS['pagenow']   = 'post-new.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- simulates the request.
		$GLOBALS['post_type'] = 'post'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- simulates the request.
		$post                 = get_default_post_to_edit( 'post', true );
		$GLOBALS['post']      = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- simulates the request.
		apply_filters( 'use_block_editor_for_post', true, $post );

		$GLOBALS['pagenow'] = 'post.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- simulates the request.
		$GLOBALS['post']    = get_post( $existing ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- simulates the request.
		apply_filters( 'use_block_editor_for_post', true, $GLOBALS['post'] );
		apply_filters( 'default_title', '', $GLOBALS['post'] );
		apply_filters( 'default_content', '', $GLOBALS['post'] );
		apply_filters( 'default_excerpt', '', $GLOBALS['post'] );
	}

	/**
	 * Renders a post on the front end.
	 *
	 * @param int $existing Post.
	 */
	private function front_end_request( int $existing ): void {
		$this->go_to( get_permalink( $existing ) );
		while ( have_posts() ) {
			the_post();
			apply_filters( 'the_content', get_the_content() );
			get_the_excerpt();
		}
		wp_reset_postdata();
	}

	/**
	 * Same sequence with the module off and on; the module may add no query. The sequence runs once
	 * first so caches are warm, and each state is measured right after an identical boot. The PHPUnit bootstrap forces Polylang's
	 * admin context, so the front-end half measures WordPress's front-end rendering, not PLL_Frontend.
	 *
	 * @spec DUP-13
	 * @group performance
	 * @group pending
	 */
	public function test_enabled_module_adds_no_query_outside_new_translation_requests(): void {
		$this->login();
		$existing = $this->source();

		// The option exists with another value before either boot, so both boots below really write it
		// (update_option() skips a write that keeps the value, which would make the two states differ).
		update_option( Options::OPTION_NAME, array( 'modules' => array() ) );

		// Warm caches, then measure each state right after the same kind of boot (an option write and a fresh plugin).
		$this->plain_admin_request( $existing );
		$this->front_end_request( $existing );

		$this->boot_dup( false );
		$cache_off = $this->permalink_cache_state();
		$admin_off = $this->queries( fn() => $this->plain_admin_request( $existing ) );
		$front_off = $this->queries( fn() => $this->front_end_request( $existing ) );

		$this->boot_dup();
		$this->assert_dup_booted();
		$cache_on1 = $this->permalink_cache_state();
		$admin_on1 = $this->queries( fn() => $this->plain_admin_request( $existing ) );
		$front_on  = $this->queries( fn() => $this->front_end_request( $existing ) );
		$cache_on2 = $this->permalink_cache_state();
		$admin_on2 = $this->queries( fn() => $this->plain_admin_request( $existing ) );

		// The spec's own terms: no query is issued from toolkit code. In production every request is a fresh
		// process, so this also catches a query the module would run only on its first call.
		$this->assertSame( array(), $this->from_toolkit( $admin_on1 ), 'Admin request that is not a new-translation request.' );
		$this->assertSame( array(), $this->from_toolkit( $admin_on2 ), 'Second admin request.' );
		$this->assertSame( array(), $this->from_toolkit( $front_on ), 'Front-end request.' );

		// Differential with the module off. On failure the message names the cache state and the stack of
		// every permalink_structure query, so a difference can be traced to its caller.
		$details = wp_json_encode(
			array(
				'permalink_cache' => array(
					'off' => $cache_off,
					'on1' => $cache_on1,
					'on2' => $cache_on2,
				),
				'stacks'          => array(
					'off' => $this->stacks_of( $admin_off, 'permalink_structure' ),
					'on1' => $this->stacks_of( $admin_on1, 'permalink_structure' ),
					'on2' => $this->stacks_of( $admin_on2, 'permalink_structure' ),
				),
			),
			JSON_PRETTY_PRINT
		);
		$this->assertSame( array_column( $admin_off, 'sql' ), array_column( $admin_on1, 'sql' ), 'Admin request, module off and on. ' . $details );
		$this->assertSame( array_column( $front_off, 'sql' ), array_column( $front_on, 'sql' ), 'Front-end request, module off and on.' );
		$this->assertSame( array(), $this->duplicated );
	}

	/**
	 * Queries a callback runs: SQL with numbers replaced by N (so new post IDs and dates compare equal),
	 * the call stack, and whether toolkit code outside the tests is on that stack.
	 *
	 * @param callable $run Callback.
	 * @return array<int, array{sql: string, stack: string, toolkit: bool}>
	 */
	private function queries( callable $run ): array {
		$queries  = array();
		$recorder = static function ( $query ) use ( &$queries ) {
			$frames  = (array) wp_debug_backtrace_summary( null, 0, false );
			$toolkit = false;
			foreach ( $frames as $frame ) {
				$frame = (string) $frame;
				if ( str_starts_with( $frame, 'ToolkitForPolylang\\' ) && ! str_starts_with( $frame, 'ToolkitForPolylang\\Tests\\' ) ) {
					$toolkit = true;
				}
			}
			$queries[] = array(
				'sql'     => (string) preg_replace( '/\d+/', 'N', (string) $query ),
				'stack'   => implode( ', ', array_map( 'strval', $frames ) ),
				'toolkit' => $toolkit,
			);
			return $query;
		};
		add_filter( 'query', $recorder, PHP_INT_MAX );
		$run();
		remove_filter( 'query', $recorder, PHP_INT_MAX );
		return $queries;
	}

	/**
	 * Queries issued from toolkit code, with their stacks.
	 *
	 * @param array<int, array{sql: string, stack: string, toolkit: bool}> $queries Recorded queries.
	 * @return string[]
	 */
	private function from_toolkit( array $queries ): array {
		$out = array();
		foreach ( $queries as $q ) {
			if ( $q['toolkit'] ) {
				$out[] = $q['sql'] . ' FROM ' . $q['stack'];
			}
		}
		return $out;
	}

	/**
	 * Stacks of the recorded queries whose SQL contains a string.
	 *
	 * @param array<int, array{sql: string, stack: string, toolkit: bool}> $queries Recorded queries.
	 * @param string                                                       $needle  Text to look for.
	 * @return string[]
	 */
	private function stacks_of( array $queries, string $needle ): array {
		$out = array();
		foreach ( $queries as $q ) {
			if ( str_contains( $q['sql'], $needle ) ) {
				$out[] = $q['stack'];
			}
		}
		return $out;
	}

	/**
	 * Whether `permalink_structure` is in the object cache, on its own or in `alloptions`. Runs no query.
	 *
	 * @return array{own: bool, alloptions: bool}
	 */
	private function permalink_cache_state(): array {
		$all = wp_cache_get( 'alloptions', 'options' );
		return array(
			'own'        => false !== wp_cache_get( 'permalink_structure', 'options' ),
			'alloptions' => is_array( $all ) && array_key_exists( 'permalink_structure', $all ),
		);
	}
}
