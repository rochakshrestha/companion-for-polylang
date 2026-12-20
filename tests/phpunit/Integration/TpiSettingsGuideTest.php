<?php
/**
 * The TP-IMPORT settings tab: migration guide, last run and bundle link (issues 192 and 185).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Admin\Settings;
use CompanionForPolylang\Modules\Tpi\TpiBundleModule;
use CompanionForPolylang\Modules\Tpi\Writer;
use CompanionForPolylang\Options;
use CompanionForPolylang\Plugin;
use WP_UnitTestCase;

/**
 * Renders the tpi settings tab directly.
 */
class TpiSettingsGuideTest extends WP_UnitTestCase {

	/**
	 * Administrator, tpi on, and the tpi tab.
	 */
	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['tab'] = 'tpi'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		$this->set_modules( false );
		delete_option( Writer::RUNS_OPTION );
	}

	/**
	 * Clears the request tab.
	 */
	public function tear_down(): void {
		unset( $_GET['tab'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- restores the request.
		parent::tear_down();
	}

	/**
	 * Sets the tpi and tpi_bundle switches.
	 *
	 * @param bool $bundle tpi_bundle switch.
	 */
	private function set_modules( bool $bundle ): void {
		$stored            = get_option( Options::OPTION_NAME );
		$stored            = is_array( $stored ) ? $stored : array();
		$stored['modules'] = array(
			'tpi'        => true,
			'tpi_bundle' => $bundle,
		);
		update_option( Options::OPTION_NAME, $stored );
	}

	/**
	 * The tab as printed.
	 */
	private function page(): string {
		ob_start();
		( new Settings( new Plugin() ) )->render();
		return (string) ob_get_clean();
	}

	/**
	 * The guide shows the CLI steps and says there is no run yet.
	 */
	public function test_the_guide_shows_the_commands_and_no_run_yet(): void {
		$html = $this->page();

		$this->assertStringContainsString( 'How to migrate', $html );
		$this->assertStringContainsString( 'wp cfpll tp-import plan', $html );
		$this->assertStringContainsString( 'wp cfpll tp-import run', $html );
		$this->assertStringContainsString( 'wp cfpll tp-import verify', $html );
		$this->assertStringContainsString( 'wp cfpll tp-import undo', $html );
		$this->assertStringContainsString( 'wp cfpll tp-import readiness --baseline=baseline.json', $html );
		$this->assertStringContainsString( '--taxonomies', $html );
		$this->assertStringContainsString( '--compare-text', $html );
		$this->assertStringContainsString( 'Production cutover checklist', $html );
		$this->assertStringContainsString( 'Fluent Forms', $html );
		$this->assertStringContainsString( 'backup and restore', strtolower( $html ) );
		$this->assertStringContainsString( 'No import run yet.', $html );
		$this->assertStringNotContainsString( 'Open Tools', $html, 'The bundle module is off.' );
	}

	/**
	 * The guide shows the last run and the bundle link when the bundle module is on.
	 */
	public function test_the_guide_shows_the_last_run_and_the_bundle_link(): void {
		$this->set_modules( true );
		update_option(
			Writer::RUNS_OPTION,
			array(
				4 => array(
					'id'     => 4,
					'time'   => 1767225600,
					'counts' => array(
						'created' => 1,
						'updated' => 2,
					),
				),
				7 => array(
					'id'     => 7,
					'time'   => 1767312000,
					'counts' => array(
						'created' => 5,
						'updated' => 3,
					),
				),
			)
		);

		$html = $this->page();

		$this->assertStringContainsString( 'Run 7 on', $html );
		$this->assertStringContainsString( '5 posts created, 3 posts updated', $html );
		$this->assertStringContainsString( 'Undo: wp cfpll tp-import undo', $html );
		$this->assertStringContainsString( 'tools.php?page=' . TpiBundleModule::PAGE_SLUG, $html );
	}
}
