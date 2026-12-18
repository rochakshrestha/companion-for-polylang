<?php
/**
 * The Chrome tab's read-only audit (docs/specs/chrome.md, CHROME-10).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Admin\Settings;
use CompanionForPolylang\Modules\Chrome\Strings;
use CompanionForPolylang\Options;
use CompanionForPolylang\Plugin;
use CompanionForPolylang\Tests\Fixtures\DupSite;
use WP_UnitTestCase;

/**
 * Renders Languages → Companion with `tab=chrome` and checks the missing-string audit per language.
 */
class ChromeAdminTest extends WP_UnitTestCase {

	use DupSite;

	/**
	 * Languages and options.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_dup_site();
		delete_option( 'cfpll_chrome' );
		delete_option( Options::OPTION_NAME );
	}

	/**
	 * Clears request state, the registered setting and the stored options.
	 */
	public function tear_down(): void {
		unset( $_GET['tab'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		unregister_setting( Settings::GROUP, Options::OPTION_NAME );
		delete_option( 'cfpll_chrome' );
		delete_option( Options::OPTION_NAME );
		$this->tear_down_dup_site();
		parent::tear_down();
	}

	/**
	 * Renders the settings page for a logged-in user on the Chrome tab.
	 *
	 * @param string $role Role of the current user.
	 */
	private function render( string $role = 'administrator' ): string {
		$_GET['tab'] = 'chrome'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		ob_start();
		( new Settings( new Plugin() ) )->render();
		return (string) ob_get_clean();
	}

	/**
	 * The form of the Chrome tab: from its hidden tab field to the closing form tag.
	 *
	 * @param string $html Page HTML.
	 */
	private function chrome_form( string $html ): string {
		$start = strpos( $html, 'name="cfpll_settings[_tab]" value="chrome"' );
		$this->assertNotFalse( $start, 'The Chrome tab form was not rendered.' );
		$end = strpos( $html, '</form>', (int) $start );
		$this->assertNotFalse( $end, 'The Chrome tab form has no closing tag.' );
		return substr( $html, (int) $start, (int) $end - (int) $start );
	}

	/**
	 * One language's section in the Chrome tab.
	 *
	 * @param string $form Form HTML.
	 * @param string $slug Language slug.
	 */
	private function language_section( string $form, string $slug ): string {
		$pattern = '/<section\b[^>]*\bdata-language="' . preg_quote( $slug, '/' ) . '"[^>]*>.*?<\/section>/s';
		$this->assertSame( 1, preg_match( $pattern, $form, $matches ), 'No audit section for language ' . $slug . '.' );
		return $matches[0];
	}

	/**
	 * The Chrome tab is the active tab link.
	 *
	 * @param string $html Page HTML.
	 */
	private function assert_chrome_tab_active( string $html ): void {
		$this->assertMatchesRegularExpression(
			'/<a\b[^>]*href="[^"]*tab=chrome"[^>]*aria-current="page"/',
			$html,
			'The Chrome tab is active.'
		);
	}

	/**
	 * Loaded counts, up to 100 missing originals per language from the audit, the total when the
	 * list is cut off, escaping and no writes.
	 *
	 * @spec CHROME-10
	 * @group pending
	 */
	public function test_the_chrome_tab_shows_loaded_counts_and_missing_originals(): void {
		$en = array();
		for ( $i = 1; $i <= 105; $i++ ) {
			$en[ sprintf( 'Original %03d', $i ) ] = 'EN ' . $i;
		}
		$fr = array(
			'Original 001'          => 'FR 1',
			'Original 002'          => 'FR 2',
			'Original 003'          => 'FR 3',
			'Zeta & <b>Only fr</b>' => 'FR zeta',
		);
		update_option(
			'cfpll_chrome',
			array(
				'updated'   => '2026-12-18T00:00:00Z',
				'languages' => array(
					'en' => $en,
					'fr' => $fr,
				),
			)
		);
		update_option( Options::OPTION_NAME, array( 'modules' => array( 'chrome' => true ) ) );
		$before = get_option( 'cfpll_chrome' );

		$html = $this->render();
		$this->assert_chrome_tab_active( $html );
		$form = $this->chrome_form( $html );
		$this->assertStringNotContainsString( 'cfpll-module-off', $form, 'The module is on.' );

		$en_block = $this->language_section( $form, 'en' );
		$fr_block = $this->language_section( $form, 'fr' );
		$this->assertStringContainsString( '105 strings loaded', $en_block );
		$this->assertStringContainsString( '4 strings loaded', $fr_block );

		$missing = Strings::audit( 'fr' );
		$this->assertCount( 102, $missing, 'Control: the audit lists the 102 missing originals of fr.' );
		foreach ( array_slice( $missing, 0, 100 ) as $original ) {
			$this->assertStringContainsString( esc_html( $original ), $fr_block, 'The first 100 missing originals are listed.' );
		}
		$this->assertStringNotContainsString( esc_html( $missing[100] ), $fr_block, 'The 101st missing original is not listed.' );
		$this->assertStringNotContainsString( esc_html( $missing[101] ), $fr_block, 'The 102nd missing original is not listed.' );
		$this->assertStringContainsString( '102 missing originals in total', $fr_block, 'The total is shown after the first 100.' );
		$this->assertStringNotContainsString( 'missing originals in total', $en_block, 'No total when 100 or fewer are missing.' );

		$en_missing = Strings::audit( 'en' );
		$this->assertSame( array( 'Zeta & <b>Only fr</b>' ), $en_missing, 'Control: the audit lists the one missing original of en.' );
		$this->assertStringContainsString( 'Zeta &amp; &lt;b&gt;Only fr&lt;/b&gt;', $en_block, 'Missing originals are escaped.' );
		$this->assertStringNotContainsString( '<b>Only fr</b>', $form );
		$this->assertStringNotContainsString( '<a ', $en_block, 'No missing original is linked.' );
		$this->assertStringNotContainsString( '<a ', $fr_block, 'No missing original is linked.' );
		$this->assertStringNotContainsString( 'name="cfpll_settings[chrome]', $form, 'The tab is read-only.' );
		$this->assertSame( $before, get_option( 'cfpll_chrome' ), 'Rendering the tab writes nothing.' );
	}

	/**
	 * No stored strings (missing option, non-array or invalid language table): says no strings are
	 * loaded and shows no missing list.
	 *
	 * @spec CHROME-10
	 * @group pending
	 */
	public function test_the_chrome_tab_says_no_strings_are_loaded_when_there_are_none(): void {
		$cases = array(
			'missing option'                 => null,
			'not an array'                   => 'garbage',
			'language value is not an array' => array(
				'updated'   => '2026-12-18T00:00:00Z',
				'languages' => array( 'fr' => 'garbage' ),
			),
		);
		foreach ( $cases as $label => $value ) {
			if ( null === $value ) {
				delete_option( 'cfpll_chrome' );
			} else {
				update_option( 'cfpll_chrome', $value );
			}
			$html = $this->render();
			$this->assert_chrome_tab_active( $html );
			$form = $this->chrome_form( $html );
			$this->assertStringContainsString( 'No chrome strings loaded.', $form, $label );
			$this->assertStringNotContainsString( '<ul', $form, $label . ': no missing list.' );
			$this->assertStringNotContainsString( 'cfpll-chrome-missing', $form, $label . ': no missing list.' );
		}
	}

	/**
	 * The tab opens for a module that is off, says so, and still shows the audit.
	 *
	 * @spec CHROME-10
	 * @group pending
	 */
	public function test_the_chrome_tab_opens_when_the_module_is_off_and_says_so(): void {
		delete_option( Options::OPTION_NAME );
		update_option(
			'cfpll_chrome',
			array(
				'updated'   => '2026-12-18T00:00:00Z',
				'languages' => array(
					'fr' => array( 'Hello' => 'Bonjour' ),
				),
			)
		);

		$html = $this->render();
		$this->assert_chrome_tab_active( $html );
		$form = $this->chrome_form( $html );
		$this->assertStringContainsString( 'cfpll-module-off', $form, 'The module-off note is shown.' );
		$fr_block = $this->language_section( $form, 'fr' );
		$this->assertStringContainsString( '1 string loaded', $fr_block, 'The audit is still shown while the module is off.' );
	}
}
