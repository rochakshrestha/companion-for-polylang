<?php
/**
 * Tests that settings stored under the former name, Toolkit for Polylang, move to the new options.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Migration;
use CompanionForPolylang\Options;
use CompanionForPolylang\Plugin;
use WP_UnitTestCase;

/**
 * Migration tests (CORE-13).
 */
class MigrationTest extends WP_UnitTestCase {

	/**
	 * Resets the screen so later tests are not in admin.
	 */
	public function tear_down(): void {
		unset( $GLOBALS['current_screen'] );
		parent::tear_down();
	}

	/**
	 * @spec CORE-13
	 */
	public function test_former_options_are_copied_and_deleted(): void {
		$settings = array( 'modules' => array( 'dup' => true ) );
		update_option( 'tkpll_settings', $settings );
		update_option( 'tkpll_secrets', array( 'key' => 'v' ) );
		delete_option( Options::OPTION_NAME );
		delete_option( Options::SECRETS_NAME );

		Migration::run();

		$this->assertSame( $settings, get_option( Options::OPTION_NAME ) );
		$this->assertSame( array( 'key' => 'v' ), get_option( Options::SECRETS_NAME ) );
		$this->assertFalse( get_option( 'tkpll_settings' ) );
		$this->assertFalse( get_option( 'tkpll_secrets' ) );
		$this->assertTrue( Options::is_module_enabled( 'dup' ) );

		global $wpdb;
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Options::SECRETS_NAME ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertContains( $autoload, array( 'no', 'off' ), 'Secrets must not be autoloaded.' );
	}

	/**
	 * @spec CORE-13
	 */
	public function test_an_existing_new_option_is_never_overwritten(): void {
		update_option( Options::OPTION_NAME, array( 'modules' => array( 'media' => true ) ) );
		update_option( 'tkpll_settings', array( 'modules' => array( 'dup' => true ) ) );

		Migration::run();

		$this->assertSame( array( 'modules' => array( 'media' => true ) ), get_option( Options::OPTION_NAME ) );
		$this->assertSame( array( 'modules' => array( 'dup' => true ) ), get_option( 'tkpll_settings' ), 'Control: the former option is left alone.' );
	}

	/**
	 * @spec CORE-13
	 */
	public function test_hook_migrates_in_admin_only(): void {
		update_option( 'tkpll_settings', array( 'modules' => array( 'dup' => true ) ) );
		delete_option( Options::OPTION_NAME );

		set_current_screen( 'front' );
		$this->assertFalse( is_admin(), 'Fixture: the request is a front-end request.' );
		( new Plugin() )->hook();
		$this->assertFalse( get_option( Options::OPTION_NAME ), 'A front-end request must not migrate.' );

		set_current_screen( 'dashboard' );
		$this->assertTrue( is_admin(), 'Fixture: the request is an admin request.' );
		( new Plugin() )->hook();
		$this->assertSame( array( 'modules' => array( 'dup' => true ) ), get_option( Options::OPTION_NAME ) );
		$this->assertFalse( get_option( 'tkpll_settings' ) );
	}
}
