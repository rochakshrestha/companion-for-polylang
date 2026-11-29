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
		$this->plain_admin_request( $id );
		$this->front_end_request( $id );

		$this->boot_media( false );
		$first = $this->queries( fn() => $this->front_end_request( $id ) );
		$again = $this->queries( fn() => $this->front_end_request( $id ) );
		$this->assertSame( $first, $again );
		$this->assertSame( $this->queries( fn() => $this->plain_admin_request( $id ) ), $this->queries( fn() => $this->plain_admin_request( $id ) ) );
	}
}
