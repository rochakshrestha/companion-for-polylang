<?php
/**
 * TEMPORARY: runs the MEDIA test helpers with the module off, so CI proves the fixture works before
 * the module exists. Removed before the tests PR is merged.
 *
 * @package ToolkitForPolylang
 */

namespace ToolkitForPolylang\Tests\Integration;

/**
 * Extends the propagation tests for their edit helpers; their own tests are all pending.
 */
class MediaFixtureSmokeTest extends MediaPropagateTest {

	/**
	 * Every edit channel saves its edit on the edited item.
	 *
	 * @dataProvider channels_and_fields
	 *
	 * @param string $channel Edit screen.
	 * @param string $field   Edited value.
	 */
	public function test_smoke_edit_channels_save_the_edit( string $channel, string $field ): void {
		$group = $this->media_group();
		$this->login();

		$this->edit( $channel, $group['en'], $field, 'New value' );

		$this->assertSame( 'New value', $this->value( $group['en'], $field ) );
		$this->assertSame( array( 'en', 'fr' ), array_keys( $this->group_of( $group['en'] ) ) );
	}

	/**
	 * Uploads get the admin's preferred language, a file and metadata.
	 */
	public function test_smoke_uploads(): void {
		PLL()->pref_lang = PLL()->model->get_language( 'fr' );
		$this->login();

		$stem   = $this->stem();
		$upload = $this->upload( $stem );
		$this->assertSame( 'fr', pll_get_post_language( $upload ) );
		$this->assertNotSame( array(), $this->files_of( $stem ) );
		$this->assertIsArray( wp_get_attachment_metadata( $upload ) );

		$rest = $this->rest_upload( $this->stem(), array( 'alt_text' => 'A red chair' ) );
		$this->assertSame( 'fr', pll_get_post_language( $rest ) );
		$this->assertSame( 'A red chair', $this->value( $rest, 'alt' ) );

		// Polylang's live sync gives an existing translation the metadata written later (MEDIA-05 relies on it).
		$tr   = $this->translate( $upload, 'en' );
		$meta = (array) wp_get_attachment_metadata( $upload );

		$meta['tkpll_smoke'] = 1;
		wp_update_attachment_metadata( $upload, $meta );
		$this->assertSame( wp_get_attachment_metadata( $upload ), wp_get_attachment_metadata( $tr ) );
	}

	/**
	 * Screens, bulk plumbing, users and the taxonomy copy behave as the tests expect.
	 */
	public function test_smoke_screens_and_users(): void {
		$admin = $this->login();
		$this->assertArrayHasKey( 'delete', $this->bulk_actions() );
		$this->assertSame( '', $this->bulk_key() );
		$this->assertSame( 'upload.php', $this->run_bulk( array( 1 ), null, 'tkpll_something_else' ) );
		$this->assertNull( $this->created_count( 'upload.php' ) );
		$this->assertSame( '3', $this->created_count( 'upload.php?tkpll_media_created=3' ) );
		$this->assertIsString( $this->notices( '3' ) );
		$this->assertNotSame( '', $this->render_tab() );

		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$own    = $this->make_image( 'en', null, array( 'post_author' => $author ) );
		$others = $this->make_image( 'en', null, array( 'post_author' => $admin ) );
		$this->assertTrue( user_can( $author, 'edit_post', $own ) );
		$this->assertFalse( user_can( $author, 'edit_post', $others ) );
		$this->assertTrue( user_can( $author, 'upload_files' ) );

		$this->assertGreaterThan( 0, $this->count_attachments() );
	}
}
