<?php
/**
 * Tests the MEDIA "Create missing translations" bulk action (docs/specs/media.md).
 *
 * @package ToolkitForPolylang
 */

namespace ToolkitForPolylang\Tests\Integration;

use ToolkitForPolylang\Tests\Fixtures\MediaSite;
use WP_UnitTestCase;
use WPDieException;

/**
 * The action is found by its label in `bulk_actions-upload` and run through `handle_bulk_actions-upload`,
 * the filter upload.php applies after its own `bulk-media` nonce check.
 */
class MediaBulkTest extends WP_UnitTestCase {

	use MediaSite;

	/**
	 * Languages and Polylang's media objects.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_media_site();
	}

	/**
	 * Restores Polylang.
	 */
	public function tear_down(): void {
		$this->tear_down_media_site();
		parent::tear_down();
	}

	/**
	 * Runs the bulk action and swallows the wp_die() of a failed nonce check.
	 *
	 * @param int[]       $ids   Selected IDs.
	 * @param string|null $nonce Nonce, see run_bulk().
	 * @return string|null The redirect location, or null when the request died.
	 */
	private function run_bulk_or_die( array $ids, ?string $nonce ): ?string {
		try {
			return $this->run_bulk( $ids, $nonce );
		} catch ( WPDieException $e ) {
			unset( $e );
			return null;
		}
	}

	/**
	 * @spec MEDIA-08
	 * @group pending
	 */
	public function test_the_bulk_action_creates_the_missing_translations_and_reports_a_count(): void {
		$a = $this->media_group();
		$b = $this->make_image( 'en' );
		$this->boot_media();
		$this->assert_media_booted();
		$this->login();

		$before   = $this->count_attachments();
		$location = $this->run_bulk( array( $a['en'], $b ) );

		$this->assertSame( $before + 3, $this->count_attachments(), 'A gets ne, B gets fr and ne, nothing else.' );
		$this->assertSame( array( 'en', 'fr', 'ne' ), array_keys( $this->group_of( $a['en'] ) ) );
		$this->assertSame( $a['fr'], $this->group_of( $a['en'] )['fr'], 'The existing translation is kept.' );
		$this->assertSame( array( 'en', 'fr', 'ne' ), array_keys( $this->group_of( $b ) ) );
		$this->assertSame( '3', $this->created_count( $location ) );

		// Idempotent.
		$location = $this->run_bulk( array( $a['en'], $b ) );
		$this->assertSame( $before + 3, $this->count_attachments() );
		$this->assertSame( '0', $this->created_count( $location ) );
	}

	/**
	 * @spec MEDIA-08
	 * @group pending
	 */
	public function test_the_notice_reports_the_count(): void {
		$this->boot_media();
		$this->assert_media_booted();
		$this->login();

		$this->assertStringContainsString( '3 media translations created.', $this->text( $this->notices( '3' ) ) );
		$this->assertStringContainsString( '1 media translation created.', $this->text( $this->notices( '1' ) ) );
		$this->assertStringContainsString( 'No media translations were missing.', $this->text( $this->notices( '0' ) ) );

		$html = $this->notices( '7<script>alert(1)</script>' );
		$this->assertStringContainsString( '7 media translations created.', $this->text( $html ) );
		$this->assertStringNotContainsString( '<script>', $html );

		$this->assertContains( 'tkpll_media_created', wp_removable_query_args() );
	}

	/**
	 * @spec MEDIA-09
	 * @group security
	 * @group pending
	 */
	public function test_a_missing_or_invalid_nonce_creates_nothing(): void {
		$ok      = $this->make_image( 'en' );
		$invalid = $this->make_image( 'en' );
		$missing = $this->make_image( 'en' );
		$this->boot_media();
		$this->assert_media_booted();
		$this->login();

		// Control: a valid nonce creates the translations.
		$this->assertSame( '2', $this->created_count( (string) $this->run_bulk_or_die( array( $ok ), null ) ) );
		$this->assertCount( 3, $this->group_of( $ok ) );

		$before = $this->count_attachments();
		$this->run_bulk_or_die( array( $invalid ), 'not-a-nonce' );
		$this->run_bulk_or_die( array( $missing ), '' );

		$this->assertSame( $before, $this->count_attachments() );
		$this->assertSame( array( 'en' => $invalid ), $this->group_of( $invalid ) );
		$this->assertSame( array( 'en' => $missing ), $this->group_of( $missing ) );
	}

	/**
	 * @spec MEDIA-09
	 * @group security
	 * @group pending
	 */
	public function test_only_attachments_the_user_may_translate_get_translations(): void {
		$admin   = $this->login();
		$author  = self::factory()->user->create( array( 'role' => 'author' ) );
		$own     = $this->make_image( 'en', null, array( 'post_author' => $author ) );
		$others  = $this->make_image( 'en', null, array( 'post_author' => $admin ) );
		$control = $this->make_image( 'en' );
		$this->assertTrue( user_can( $author, 'upload_files' ), 'Fixture: authors can upload.' );
		$this->assertFalse( user_can( $author, 'edit_post', $others ), 'Fixture: the author cannot edit the other image.' );
		$this->boot_media();
		$this->assert_media_booted();

		// Control: the administrator's same request creates them.
		$key = $this->bulk_key();
		$this->assertSame( '2', $this->created_count( $this->run_bulk( array( $control ), null, $key ) ) );

		// An author: only their own attachment, and the count covers only what was created.
		wp_set_current_user( $author );
		$before   = $this->count_attachments();
		$location = $this->run_bulk_or_die( array( $own, $others ), wp_create_nonce( 'bulk-media' ) );
		$this->assertSame( '2', $this->created_count( (string) $location ) );
		$this->assertCount( 3, $this->group_of( $own ) );
		$this->assertSame( array( 'en' => $others ), $this->group_of( $others ) );
		$this->assertSame( $before + 2, $this->count_attachments() );

		// A user without upload_files gets nothing.
		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$target     = $this->make_image( 'en' );
		wp_set_current_user( $subscriber );
		$before = $this->count_attachments();
		$this->run_bulk_or_die( array( $target ), wp_create_nonce( 'bulk-media' ) );
		$this->assertSame( $before, $this->count_attachments() );
		$this->assertSame( array( 'en' => $target ), $this->group_of( $target ) );
	}

	/**
	 * @spec MEDIA-09
	 * @group security
	 * @group pending
	 */
	public function test_other_actions_and_ids_that_are_not_attachments_are_ignored(): void {
		$image = $this->make_image( 'en' );
		$post  = self::factory()->post->create();
		pll_set_post_language( $post, 'en' );
		$this->boot_media();
		$this->assert_media_booted();
		$this->login();
		$key = $this->bulk_key();

		$before = $this->count_attachments();
		$this->assertSame( 'upload.php', $this->run_bulk( array( $image ), null, 'tkpll_something_else' ), 'Another action leaves the location alone.' );
		$this->assertSame( $before, $this->count_attachments() );

		// Control: the module's own action on the same image works; the post next to it is skipped.
		$location = $this->run_bulk( array( $post, $image ), null, $key );
		$this->assertSame( '2', $this->created_count( $location ) );
		$this->assertSame( array( 'en' => $post ), array_map( 'intval', pll_get_post_translations( $post ) ) );
		$this->assertSame( $before + 2, $this->count_attachments() );
	}
}
