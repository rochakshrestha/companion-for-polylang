<?php
/**
 * Tests BULK next to Polylang's own sync and Polylang Pro (docs/specs/bulk.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Dependency;
use CompanionForPolylang\Plugin;
use CompanionForPolylang\Tests\Fixtures\BulkSite;
use WP_UnitTestCase;

/**
 * Each negative assertion follows a control that only holds once the module exists.
 */
class BulkCoexistenceTest extends WP_UnitTestCase {

	use BulkSite;

	/**
	 * Languages and Polylang's objects.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_bulk_site();
	}

	/**
	 * Restores Polylang.
	 */
	public function tear_down(): void {
		$this->tear_down_bulk_site();
		parent::tear_down();
	}

	/**
	 * Shared category (translated to fr) and image (translated to fr) for the sources of one test.
	 *
	 * @return array{cat: int, cat_fr: int, image: int}
	 */
	private function shared_parts(): array {
		$cat    = self::factory()->category->create( array( 'name' => 'Seating' ) );
		$cat_fr = self::factory()->category->create( array( 'name' => 'Sièges' ) );
		pll_set_term_language( $cat, 'en' );
		pll_set_term_language( $cat_fr, 'fr' );
		pll_save_term_translations(
			array(
				'en' => $cat,
				'fr' => $cat_fr,
			)
		);
		$image = $this->make_image( 'en' );
		PLL()->model->post->create_media_translation( $image, 'fr' );
		return array(
			'cat'    => $cat,
			'cat_fr' => $cat_fr,
			'image'  => $image,
		);
	}

	/**
	 * A source post with the shared category and image, a custom field and a sticky flag.
	 *
	 * @param array{cat: int, cat_fr: int, image: int} $parts Shared parts.
	 * @param array<string, mixed>                     $args  More wp_insert_post() arguments.
	 */
	private function rich_post( array $parts, array $args = array() ): int {
		$post = $this->make_post( 'en', $args );
		wp_set_post_categories( $post, array( $parts['cat'] ) );
		update_post_meta( $post, 'cfpll_color', 'red' );
		set_post_thumbnail( $post, $parts['image'] );
		stick_post( $post );
		return $post;
	}

	/**
	 * Saves a post the way post.php does: Polylang's post-field sync only runs for the screen's own post type.
	 *
	 * @param int    $id        Post.
	 * @param string $post_type Post type of the screen.
	 */
	private function save_as_editor( int $id, string $post_type ): void {
		$GLOBALS['post_type'] = $post_type; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- simulates post.php; removed again below.
		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => 'Edited',
			)
		);
		unset( $GLOBALS['post_type'] );
	}

	/**
	 * What Polylang's "+" request does to a new translation, minus the editor: its two copy() calls.
	 *
	 * @param int    $source Source post.
	 * @param string $lang   Target language.
	 */
	private function plus_translation( int $source, string $lang ): int {
		$id = $this->translate_post( $source, $lang );
		PLL()->sync->taxonomies->copy( $source, $id, $lang );
		PLL()->sync->post_metas->copy( $source, $id, $lang );
		if ( is_sticky( $source ) ) {
			stick_post( $id );
		}
		return $id;
	}

	/**
	 * Term IDs, public custom fields and the featured image of a post.
	 *
	 * @param int $id Post.
	 * @return array<string, mixed>
	 */
	private function copied_state( int $id ): array {
		clean_post_cache( $id );
		wp_cache_delete( $id, 'post_meta' );
		$terms = wp_get_object_terms( $id, 'category', array( 'fields' => 'ids' ) );
		sort( $terms );
		return array(
			'terms'    => $terms,
			'color'    => get_post_meta( $id, 'cfpll_color', false ),
			'template' => get_post_meta( $id, '_wp_page_template', true ),
			'thumb'    => (int) get_post_meta( $id, '_thumbnail_id', true ),
			'sticky'   => is_sticky( $id ),
		);
	}

	/**
	 * Both states of Polylang's sync options.
	 *
	 * @return array<string, array{0: string[]}>
	 */
	public static function sync_states(): array {
		return array(
			'sync options on'  => array( array( 'taxonomies', 'post_meta', '_thumbnail_id', '_wp_page_template' ) ),
			'sync options off' => array( array() ),
		);
	}

	/**
	 * @dataProvider sync_states
	 * @spec BULK-07
	 * @group pending
	 * @group coexistence
	 *
	 * @param string[] $sync Polylang's `sync` option.
	 */
	public function test_terms_fields_and_featured_image_match_a_plus_translation( array $sync ): void {
		PLL()->options['sync'] = $sync;
		$parts                 = $this->shared_parts();
		$plus                  = $this->rich_post( $parts );
		$bulk                  = $this->rich_post( $parts );
		$this->boot_bulk();
		$this->assert_bulk_booted();
		$this->login();

		$expected = $this->copied_state( $this->plus_translation( $plus, 'fr' ) );
		$this->assertSame( array( $parts['cat_fr'] ), $expected['terms'], 'Control: Polylang copies the translated term in copy mode.' );
		$this->assertTrue( $expected['sticky'], 'Control: Polylang carries the sticky flag.' );

		$this->run_bulk( array( $bulk ) );

		$new = $this->group_of( $bulk );
		$this->assertArrayHasKey( 'fr', $new, 'Control: the bulk action made the translation.' );
		$this->assertSame( $expected, $this->copied_state( $new['fr'] ) );
	}

	/**
	 * @spec BULK-17
	 * @group pending
	 * @group coexistence
	 */
	public function test_a_draft_matches_the_source_and_saving_it_leaves_the_source_alone(): void {
		$fields = array( 'post_date', 'post_parent', 'menu_order', 'comment_status', 'ping_status' );
		$base   = array( 'taxonomies', 'post_meta' );

		$parent    = $this->make_post( 'en', array( 'post_type' => self::$book ) );
		$parent_fr = $this->translate_post( $parent, 'fr' );
		$source    = $this->make_post(
			'en',
			array(
				'post_type'      => self::$book,
				'post_parent'    => $parent,
				'post_date'      => '2020-03-04 10:00:00',
				'menu_order'     => 7,
				'comment_status' => 'closed',
				'ping_status'    => 'closed',
			)
		);
		$this->boot_bulk();
		$this->assert_bulk_booted();
		$this->login();

		// On.
		PLL()->options['sync'] = array_merge( $base, $fields );
		$this->run_bulk( array( $source ), self::$book );
		$fr = $this->fresh( $this->group_of( $source )['fr'] );
		$this->assertSame( '2020-03-04 10:00:00', $fr->post_date );
		$this->assertSame( $parent_fr, (int) $fr->post_parent );
		$this->assertSame( 7, (int) $fr->menu_order );
		$this->assertSame( 'closed', $fr->comment_status );
		$this->assertSame( 'closed', $fr->ping_status );

		wp_update_post(
			array(
				'ID'         => $fr->ID,
				'post_title' => 'Edited',
			)
		); // phpcs:ignore Universal.Arrays.MultipleStatementAlignment -- one-line fixture call.
		$after = $this->fresh( $source );
		$this->assertSame( '2020-03-04 10:00:00', $after->post_date );
		$this->assertSame( $parent, (int) $after->post_parent );
		$this->assertSame( 7, (int) $after->menu_order );
		$this->assertSame( 'closed', $after->comment_status );
		$this->assertSame( 'closed', $after->ping_status );

		// Off: the draft keeps WordPress's defaults and the source is still unchanged after a save.
		PLL()->options['sync'] = $base;
		$other                 = $this->make_post(
			'en',
			array(
				'post_type'   => self::$book,
				'post_parent' => $parent,
				'post_date'   => '2019-01-02 10:00:00',
				'menu_order'  => 3,
			)
		); // phpcs:ignore Universal.Arrays.MultipleStatementAlignment -- one-line fixture call.
		$this->run_bulk( array( $other ), self::$book );
		$fr2 = $this->fresh( $this->group_of( $other )['fr'] );
		$this->assertSame( 0, (int) $fr2->post_parent );
		$this->assertSame( 0, (int) $fr2->menu_order );
		$this->assertNotSame( '2019-01-02 10:00:00', $fr2->post_date );
		wp_update_post(
			array(
				'ID'         => $fr2->ID,
				'post_title' => 'Edited',
			)
		); // phpcs:ignore Universal.Arrays.MultipleStatementAlignment -- one-line fixture call.
		$this->assertSame( $parent, (int) $this->fresh( $other )->post_parent );
		$this->assertSame( '2019-01-02 10:00:00', $this->fresh( $other )->post_date );
	}

	/**
	 * @spec BULK-17
	 * @group pending
	 * @group coexistence
	 */
	public function test_a_source_whose_parent_has_no_translation_is_skipped_for_that_language(): void {
		PLL()->options['sync'] = array( 'taxonomies', 'post_meta', 'post_parent' );
		$parent                = $this->make_post( 'en', array( 'post_type' => self::$book ) );
		$source                = $this->make_post(
			'en',
			array(
				'post_type'   => self::$book,
				'post_parent' => $parent,
			)
		);
		$this->boot_bulk();
		$this->assert_bulk_booted();
		$this->login();

		$location = $this->run_bulk( array( $source ), self::$book );

		$this->assertSame( '0', $this->arg( $location, 'cfpll_bulk_created' ) );
		$this->assertSame( '1', $this->arg( $location, 'cfpll_bulk_skipped' ) );
		$this->assertSame( array( 'en' => $source ), $this->group_of( $source ) );
		$this->assertSame( $parent, (int) $this->fresh( $source )->post_parent );
	}

	/**
	 * @spec BULK-13
	 * @group pending
	 * @group coexistence
	 */
	public function test_module_is_off_by_default_and_held_back_by_pro(): void {
		delete_option( \CompanionForPolylang\Options::OPTION_NAME );
		$plugin = new Plugin();
		$plugin->boot();
		$this->assertArrayHasKey( 'bulk', $plugin->registry()->all(), 'Control: the module is registered.' );
		$this->assertNotContains( 'bulk', $plugin->registry()->booted() );
		$this->login();
		$this->assertSame( '', $this->bulk_key(), 'Off: no entry in the dropdown.' );

		$this->assertTrue( $plugin->registry()->all()['bulk']->overlaps_pro() );
		$booted = $plugin->registry()->boot( array( 'bulk' => true ), Dependency::PRO_ACTIVE, $plugin->adapter() );
		$this->assertNotContains( 'bulk', $booted );
		$this->assertContains( 'bulk', $plugin->registry()->blocked_by_pro() );

		$p = $this->make_post( 'en' );
		$this->boot_bulk();
		$this->assert_bulk_booted();
		$this->assertNotSame( '', $this->bulk_key(), 'Control: on, the entry exists.' );
		$this->assertSame( array( 'en' => $p ), $this->group_of( $p ), 'Nothing was created while it was off.' );
	}
}
