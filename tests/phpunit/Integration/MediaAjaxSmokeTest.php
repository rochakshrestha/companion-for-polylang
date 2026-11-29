<?php
/**
 * TEMPORARY: runs the media-modal save with the MEDIA module off, so CI proves the fixture works
 * before the module exists. Removed before the tests PR is merged.
 *
 * @package ToolkitForPolylang
 */

namespace ToolkitForPolylang\Tests\Integration;

use WPAjaxDieContinueException;

/**
 * Extends the media-modal tests; their own test is pending.
 */
class MediaAjaxSmokeTest extends MediaAjaxTest {

	/**
	 * The modal saves the edit on the edited item.
	 *
	 * @dataProvider fields
	 *
	 * @param string $field Edited value.
	 */
	public function test_smoke_the_modal_saves_the_edit( string $field ): void {
		$group = $this->media_group();
		$this->_setRole( 'administrator' );

		$_POST['id']      = (string) $group['en']; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- simulates the request.
		$_POST['nonce']   = wp_create_nonce( 'update-post_' . $group['en'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- simulates the request.
		$_POST['changes'] = array( $field => 'New value' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- simulates the request.
		try {
			$this->_handleAjax( 'save-attachment' );
		} catch ( WPAjaxDieContinueException $e ) {
			unset( $e );
		}

		$this->assertNotFalse( has_action( 'wp_ajax_save-attachment' ), 'The core ajax handler is not hooked.' );
		$this->assertSame( 'New value', $this->value( $group['en'], $field ), 'Ajax response: ' . $this->_last_response );
	}
}
