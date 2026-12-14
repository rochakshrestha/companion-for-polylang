<?php
/**
 * Tests the ACF module's `option_values` setting: its default, sanitizing and tab (ACF-40,
 * docs/specs/acf-option-values.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Admin\Settings;
use CompanionForPolylang\Modules\HasSettings;
use CompanionForPolylang\Options;
use CompanionForPolylang\Plugin;
use CompanionForPolylang\Tests\Fixtures\AcfSite;
use WP_UnitTestCase;

/**
 * Runs in the default pass, with no ACF plugin loaded. Every assertion reads the `option_values` key,
 * which only exists once the setting does.
 */
class AcfOptionValuesSettingsTest extends WP_UnitTestCase {

	use AcfSite;

	/**
	 * Languages and Polylang's sync objects.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_acf_site();
	}

	/**
	 * Restores Polylang and the registered setting.
	 */
	public function tear_down(): void {
		unregister_setting( Settings::GROUP, Options::OPTION_NAME );
		unset( $_GET['tab'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		$this->tear_down_acf_site();
		parent::tear_down();
	}

	/**
	 * The registered `acf` module, which must have settings.
	 */
	private function module(): HasSettings {
		$modules = ( new Plugin() )->registry()->all();
		$this->assertArrayHasKey( 'acf', $modules, 'No module with id "acf" is registered.' );
		$this->assertInstanceOf( HasSettings::class, $modules['acf'], 'The "acf" module has no settings.' );
		return $modules['acf'];
	}

	/**
	 * The module's tab, as the current user sees it.
	 */
	private function render_tab(): string {
		$_GET['tab'] = 'acf'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		ob_start();
		( new Settings( new Plugin() ) )->render();
		return (string) ob_get_clean();
	}

	/**
	 * Raw tab input, and the `option_values` and `text_sync` it must give.
	 *
	 * @return array<string, array{0: mixed, 1: string, 2: string}>
	 */
	public static function inputs(): array {
		return array(
			'language'               => array( array( 'option_values' => 'language' ), 'language', 'polylang' ),
			'shared'                 => array( array( 'option_values' => 'shared' ), 'shared', 'polylang' ),
			'unknown value'          => array( array( 'option_values' => 'per-page' ), 'shared', 'polylang' ),
			'wrong case'             => array( array( 'option_values' => 'LANGUAGE' ), 'shared', 'polylang' ),
			'not a string'           => array( array( 'option_values' => array( 'language' ) ), 'shared', 'polylang' ),
			'missing'                => array( array(), 'shared', 'polylang' ),
			'not an array'           => array( 'language', 'shared', 'polylang' ),
			'null'                   => array( null, 'shared', 'polylang' ),
			'with text_sync keep'    => array(
				array(
					'text_sync'     => 'keep',
					'option_values' => 'language',
				),
				'language',
				'keep',
			),
			'text_sync keep, shared' => array(
				array(
					'text_sync'     => 'keep',
					'option_values' => 'shared',
				),
				'shared',
				'keep',
			),
		);
	}

	/**
	 * The default is shared; text_sync keeps its own default.
	 *
	 * @spec ACF-40
	 * @group pending
	 * @group security
	 */
	public function test_default_is_shared(): void {
		$defaults = $this->module()->default_settings();

		$this->assertSame( 'shared', $defaults['option_values'] ?? null );
		$this->assertSame( 'polylang', $defaults['text_sync'] ?? null );
	}

	/**
	 * Any value other than `shared` or `language` is stored as `shared`, and `text_sync` is kept as
	 * submitted.
	 *
	 * @dataProvider inputs
	 * @spec ACF-40
	 * @group pending
	 * @group security
	 *
	 * @param mixed  $input         Raw input.
	 * @param string $option_values Expected `option_values`.
	 * @param string $text_sync     Expected `text_sync`.
	 */
	public function test_sanitize_settings_keeps_one_of_two_values( mixed $input, string $option_values, string $text_sync ): void {
		$module = $this->module();

		$clean = $module->sanitize_settings( $input );

		$this->assertSame( $option_values, $clean['option_values'] ?? null );
		$this->assertSame( $text_sync, $clean['text_sync'] ?? null );
		$this->assertSame( $clean, $module->sanitize_settings( $clean ), 'sanitize_settings() returns its own output unchanged.' );
	}

	/**
	 * Saving the tab stores the sanitized value next to text_sync; the tab has a labelled control; only
	 * an administrator sees it.
	 *
	 * @spec ACF-40
	 * @group pending
	 * @group security
	 */
	public function test_saving_the_tab_stores_option_values_and_stays_admin_only(): void {
		$module = $this->module();
		$posted = array(
			'text_sync'     => 'keep',
			'option_values' => 'language',
			'evil'          => 'x',
		);

		$this->login();
		( new Settings( new Plugin() ) )->register_setting();
		update_option(
			Options::OPTION_NAME,
			array(
				'_tab' => 'acf',
				'acf'  => $posted,
			)
		);
		$stored = get_option( Options::OPTION_NAME );

		$this->assertIsArray( $stored );
		$this->assertSame( 'language', $stored['acf']['option_values'] ?? null, 'Control: a valid save stores language.' );
		$this->assertSame( 'keep', $stored['acf']['text_sync'] ?? null, 'text_sync is stored as submitted.' );
		$this->assertArrayNotHasKey( 'evil', $stored['acf'] );
		$this->assertSame( $module->sanitize_settings( $posted ), $stored['acf'] );

		$html = $this->render_tab();
		$this->assertSame( 1, preg_match( '/<(?:select|input)\b[^>]*name="cfpll_settings\[acf\]\[option_values\]"[^>]*>/', $html, $tag ), 'The tab has the option_values control.' );
		$this->assertSame( 1, preg_match( '/\bid="([^"]+)"/', $tag[0], $id ), 'The control has an id.' );
		$this->assertStringContainsString( '<label for="' . $id[1] . '"', $html, 'The control has its own label.' );

		// What options.php relies on for the nonce and capability checks (CORE-12).
		$this->assertContains( Options::OPTION_NAME, $GLOBALS['new_allowed_options'][ Settings::GROUP ] ?? array() );
		$this->assertSame( 'manage_options', apply_filters( 'option_page_capability_' . Settings::GROUP, 'manage_options' ) );
		$this->login( 'editor' );
		$this->assertSame( '', $this->render_tab(), 'An editor sees no settings form.' );
	}
}
