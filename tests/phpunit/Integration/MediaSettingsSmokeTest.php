<?php
/**
 * TEMPORARY: runs the MEDIA performance helpers with the module off, so CI proves they work before
 * the module exists. Removed before the tests PR is merged.
 *
 * @package ToolkitForPolylang
 */

namespace ToolkitForPolylang\Tests\Integration;

/**
 * Extends the settings tests for their helpers; their own tests are all pending.
 */
class MediaSettingsSmokeTest extends MediaSettingsTest {

	/**
	 * The measured requests run and repeat with the same statements.
	 */
	public function test_smoke_measured_requests_repeat_alike(): void {
		$group = $this->media_group();
		$id    = $group['en'];
		$this->login();
		$this->boot_media( false );

		$this->assertSame( $this->measure( fn() => $this->front_end_request( $id ) ), $this->measure( fn() => $this->front_end_request( $id ) ) );
		$admin = $this->measure( fn() => $this->plain_admin_request( $id ) );
		$this->front_end_request( $id ); // The cache state go_to() leaves behind must not matter.
		$this->assertSame( $admin, $this->measure( fn() => $this->plain_admin_request( $id ) ) );
		$this->assertNotSame( array(), $this->measure( fn() => $this->save_menu_order_for_smoke( $id ) ), 'A save runs queries.' );
	}

	/**
	 * Saves the attachment with a new menu order each time.
	 *
	 * @param int $id Attachment.
	 */
	private function save_menu_order_for_smoke( int $id ): void {
		static $order = 10;
		wp_update_post(
			array(
				'ID'         => $id,
				'menu_order' => ++$order,
			)
		);
	}
}
