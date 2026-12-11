<?php
/**
 * Tests the BULK action, its result and its add-on hook (docs/specs/bulk.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Tests\Fixtures\BulkSite;
use WP_UnitTestCase;

/**
 * The action is found by its label in `bulk_actions-edit-{type}` and run through
 * `handle_bulk_actions-edit-{type}`, the filter edit.php applies after its own `bulk-posts` nonce check.
 * Every test starts with a control assertion that only holds once the module exists.
 */
class BulkActionTest extends WP_UnitTestCase {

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
	 * @spec BULK-01
	 * @group pending
	 */
	public function test_the_dropdown_offers_the_action_only_where_it_applies(): void {
		$this->boot_bulk();
		$this->assert_bulk_booted();
		$this->login();

		$this->assertNotSame( '', $this->bulk_key( 'post' ) );
		$this->assertNotSame( '', $this->bulk_key( self::$book ), 'A translated custom post type gets it too.' );
		$this->assertSame( '', $this->bulk_key( self::$memo ), 'An untranslated post type does not.' );

		$this->login( 'subscriber' );
		$this->assertSame( '', $this->bulk_key( 'post' ), 'A user who cannot create posts does not see it.' );
	}

	/**
	 * @spec BULK-02
	 * @group pending
	 */
	public function test_it_creates_linked_draft_translations_and_reports_the_counts(): void {
		$p1    = $this->make_post( 'en' );
		$p2    = $this->make_post( 'en' );
		$p1_fr = $this->translate_post( $p1, 'fr' );
		$this->boot_bulk();
		$this->assert_bulk_booted();
		$admin = $this->login();

		$before   = $this->count_posts_of( 'post' );
		$location = $this->run_bulk( array( $p1, $p2 ) );

		$this->assertSame( $before + 3, $this->count_posts_of( 'post' ), 'P1 gets ne, P2 gets fr and ne, nothing else.' );
		$this->assertSame( array( 'en', 'fr', 'ne' ), array_keys( $this->group_of( $p1 ) ) );
		$this->assertSame( $p1_fr, $this->group_of( $p1 )['fr'], 'The existing translation is kept.' );
		$this->assertSame( array( 'en', 'fr', 'ne' ), array_keys( $this->group_of( $p2 ) ) );
		$this->assertSame( '3', $this->arg( $location, 'cfpll_bulk_created' ) );
		$this->assertSame( '0', $this->arg( $location, 'cfpll_bulk_skipped' ) );

		foreach ( array( 'fr', 'ne' ) as $lang ) {
			$new = $this->fresh( $this->group_of( $p2 )[ $lang ] );
			$this->assertSame( $lang, pll_get_post_language( $new->ID ) );
			$this->assertSame( 'draft', $new->post_status );
			$this->assertSame( (string) $admin, (string) $new->post_author );
			$this->assertSame( '', $new->post_name, 'A draft has no slug and none is copied from the source.' );
		}
	}

	/**
	 * @spec BULK-03
	 * @group pending
	 */
	public function test_a_second_run_creates_nothing_and_the_notice_reads_the_counts(): void {
		$p = $this->make_post( 'en' );
		$this->boot_bulk();
		$this->assert_bulk_booted();
		$this->login();

		$this->assertSame( '2', $this->arg( $this->run_bulk( array( $p ) ), 'cfpll_bulk_created' ) );
		$count    = $this->count_posts_of( 'post' );
		$location = $this->run_bulk( array( $p ) );
		$this->assertSame( $count, $this->count_posts_of( 'post' ) );
		$this->assertSame( '0', $this->arg( $location, 'cfpll_bulk_created' ) );

		$this->assertStringContainsString( '3 translations created.', $this->text( $this->notices( '3' ) ) );
		$this->assertStringContainsString( '1 translation created.', $this->text( $this->notices( '1' ) ) );
		$this->assertStringContainsString( 'No translations were missing.', $this->text( $this->notices( '0' ) ) );
		$this->assertStringContainsString( '2 posts were skipped.', $this->text( $this->notices( '1', '2' ) ) );
		$this->assertStringContainsString( '1 post was skipped.', $this->text( $this->notices( '1', '1' ) ) );
		$this->assertStringNotContainsString( 'skipped', $this->text( $this->notices( '1', '0' ) ) );

		$html = $this->notices( '7<script>alert(1)</script>' );
		$this->assertStringContainsString( '7 translations created.', $this->text( $html ) );
		$this->assertStringNotContainsString( '<script>', $html );

		$this->assertContains( 'cfpll_bulk_created', wp_removable_query_args() );
		$this->assertContains( 'cfpll_bulk_skipped', wp_removable_query_args() );
	}

	/**
	 * @spec BULK-12
	 * @group pending
	 */
	public function test_the_add_on_hook_fires_once_per_created_translation_only(): void {
		$p1 = $this->make_post( 'en' );
		$p2 = $this->make_post( 'en' );
		$this->boot_bulk();
		$this->assert_bulk_booted();
		$this->login();
		$duplicates = 0;
		add_action(
			'cfpll_after_duplicate',
			static function () use ( &$duplicates ) {
				++$duplicates;
			}
		);

		$this->run_bulk( array( $p1, $p2 ) );

		$this->assertCount( 4, $this->bulk_calls );
		foreach ( $this->bulk_calls as $call ) {
			$this->assertContains( $call[0], array( $p1, $p2 ) );
			$this->assertSame( $call[2], pll_get_post_language( (int) $call[1] ), 'The target post already has its language.' );
			$this->assertSame( (int) $call[1], $this->group_of( (int) $call[0] )[ $call[2] ] ?? 0, 'And its place in the group.' );
		}
		$this->assertSame( 0, $duplicates, 'cfpll_after_duplicate stays the editor hook.' );

		$this->bulk_calls = array();
		$this->run_bulk( array( $p1, $p2 ) );
		$this->assertSame( array(), $this->bulk_calls, 'Nothing was created, nothing fires.' );
	}

	/**
	 * @spec BULK-15
	 * @group pending
	 */
	public function test_a_selection_above_the_limit_is_cut_and_reported(): void {
		$this->boot_bulk();
		$this->assert_bulk_booted();
		$this->login();
		$ids = array();
		for ( $i = 0; $i < 102; $i++ ) {
			$ids[] = $this->make_post( 'en' );
		}

		$location = $this->run_bulk( $ids );

		$this->assertSame( '200', $this->arg( $location, 'cfpll_bulk_created' ), 'The first 100 posts get two translations each.' );
		$this->assertSame( '2', $this->arg( $location, 'cfpll_bulk_skipped' ) );
		$this->assertSame( array( 'en' => $ids[101] ), $this->group_of( $ids[101] ), 'The last ones are untouched.' );
		$this->assertCount( 3, $this->group_of( $ids[0] ) );
	}
}
