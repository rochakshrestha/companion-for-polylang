<?php
/**
 * Tests MEDIA propagation from the media modal (`wp_ajax_save-attachment`, docs/specs/media.md).
 *
 * @package ToolkitForPolylang
 */

namespace ToolkitForPolylang\Tests\Integration;

use ToolkitForPolylang\Tests\Fixtures\MediaSite;
use WP_Ajax_UnitTestCase;
use WPAjaxDieContinueException;

/**
 * The media modal saves one changed value per request through admin-ajax.php.
 */
class MediaAjaxTest extends WP_Ajax_UnitTestCase {

	use MediaSite;

	/**
	 * Languages and Polylang's media objects.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_media_site();

		// WP_Ajax_UnitTestCase hooks the core handlers once per class, and the hooks restored after a
		// test can drop them, so hook the one these tests use for every test. Restored after each test.
		require_once ABSPATH . 'wp-admin/includes/ajax-actions.php';
		add_action( 'wp_ajax_save-attachment', 'wp_ajax_save_attachment', 1 );
	}

	/**
	 * Restores Polylang.
	 */
	public function tear_down(): void {
		$this->tear_down_media_site();
		parent::tear_down();
	}

	/**
	 * The four values, as the modal names them in `changes`.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function fields(): array {
		return array(
			'title'       => array( 'title' ),
			'alt'         => array( 'alt' ),
			'caption'     => array( 'caption' ),
			'description' => array( 'description' ),
		);
	}

	/**
	 * @dataProvider fields
	 * @spec MEDIA-02
	 * @group pending
	 *
	 * @param string $field Edited value.
	 */
	public function test_an_edit_in_the_media_modal_reaches_the_translations( string $field ): void {
		$group = $this->media_group();
		$this->boot_media();
		$this->assert_media_booted();
		$this->_setRole( 'administrator' );

		$_POST['id']      = (string) $group['en']; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- simulates the request.
		$_POST['nonce']   = wp_create_nonce( 'update-post_' . $group['en'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- simulates the request.
		$_POST['changes'] = array( $field => 'New value' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- simulates the request.
		try {
			$this->_handleAjax( 'save-attachment' );
		} catch ( WPAjaxDieContinueException $e ) {
			unset( $e ); // wp_send_json_success() ends the request this way.
		}

		$this->assertSame( 'New value', $this->value( $group['en'], $field ), 'Fixture: the modal did not save the edit.' );
		$this->assertSame( 'New value', $this->value( $group['fr'], $field ) );
	}
}
