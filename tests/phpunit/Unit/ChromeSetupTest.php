<?php
/**
 * Page-chrome readiness checks for the TranslatePress import (TPI-54, issue #279).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Unit;

use CompanionForPolylang\Modules\Tpi\ChromeSetup;
use CompanionForPolylang\Options;
use CompanionForPolylang\Tests\Fixtures\DupSite;
use WP_UnitTestCase;

/**
 * Enabled state, dictionaries per language and the warning text.
 */
class ChromeSetupTest extends WP_UnitTestCase {

	use DupSite;

	/**
	 * Options before the test.
	 *
	 * @var array<string, mixed>
	 */
	private array $saved = array();

	/**
	 * Languages en (default) and fr.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->saved = array(
			'cfpll_settings' => get_option( Options::OPTION_NAME, false ),
			'cfpll_chrome'   => get_option( 'cfpll_chrome', false ),
		);
		$this->set_up_dup_site();
	}

	/**
	 * Restores options.
	 */
	public function tear_down(): void {
		foreach ( $this->saved as $name => $value ) {
			if ( false === $value ) {
				delete_option( $name );
			} else {
				update_option( $name, $value );
			}
		}
		$this->tear_down_dup_site();
		parent::tear_down();
	}

	/**
	 * The default language needs no dictionary; another language needs the Chrome module and its
	 * dictionary; warning names the missing language or the off module.
	 *
	 * @spec TPI-54
	 */
	public function test_configured_for_language_and_warnings(): void {
		delete_option( Options::OPTION_NAME );
		delete_option( 'cfpll_chrome' );

		$this->assertTrue( ChromeSetup::configured_for_language( 'en', 'en' ), 'The default language always counts as configured.' );
		$this->assertFalse( ChromeSetup::configured_for_language( 'fr', 'en' ), 'Chrome module off: fr is not configured.' );
		$off = ChromeSetup::warning();
		$this->assertStringContainsString( 'module is off', $off );

		update_option( Options::OPTION_NAME, array( 'modules' => array( 'chrome' => true ) ) );
		$this->assertFalse( ChromeSetup::configured_for_language( 'fr', 'en' ), 'Enabled without a fr dictionary: not configured.' );
		$missing = ChromeSetup::warning();
		$this->assertStringContainsString( 'fr', $missing );

		update_option(
			'cfpll_chrome',
			array(
				'updated'   => '2026-12-21T00:00:00Z',
				'languages' => array( 'fr' => array( 'Hello' => 'Bonjour' ) ),
			)
		);
		$this->assertTrue( ChromeSetup::configured_for_language( 'fr', 'en' ), 'Enabled with a fr dictionary: configured.' );
		$this->assertSame( '', ChromeSetup::warning(), 'No warning when every non-default language has dictionaries.' );
	}
}
