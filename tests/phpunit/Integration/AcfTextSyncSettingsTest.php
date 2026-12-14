<?php
/**
 * Tests the ACF module's `text_sync` setting: its tab and sanitizing (ACF-32), and the module without
 * any ACF plugin (ACF-33) (docs/specs/acf-sync-text.md).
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
 * Runs in the default pass, with no ACF plugin loaded. Each negative assertion follows a control that
 * only holds once the setting exists.
 */
class AcfTextSyncSettingsTest extends WP_UnitTestCase {

	use AcfSite;

	/**
	 * Languages and Polylang's sync objects.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_acf_site( array( 'post_meta' ) );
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
	 * Raw tab input and the settings it must give.
	 *
	 * @return array<string, array{0: mixed, 1: array{text_sync: string}}>
	 */
	public static function inputs(): array {
		$default = array( 'text_sync' => 'polylang' );
		return array(
			'keep'           => array( array( 'text_sync' => 'keep' ), array( 'text_sync' => 'keep' ) ),
			'polylang'       => array( array( 'text_sync' => 'polylang' ), $default ),
			'unknown value'  => array( array( 'text_sync' => 'never' ), $default ),
			'wrong case'     => array( array( 'text_sync' => 'KEEP' ), $default ),
			'not a string'   => array( array( 'text_sync' => array( 'keep' ) ), $default ),
			'missing'        => array( array(), $default ),
			'unknown key'    => array(
				array(
					'text_sync' => 'keep',
					'evil'      => 'x',
				),
				array( 'text_sync' => 'keep' ),
			),
			'not an array'   => array( 'keep', $default ),
			'null'           => array( null, $default ),
			'its own output' => array( array( 'text_sync' => 'keep' ), array( 'text_sync' => 'keep' ) ),
		);
	}

	/**
	 * @spec ACF-32
	 * @group security
	 */
	public function test_default_is_polylang(): void {
		$this->assertSame( 'polylang', $this->module()->default_settings()['text_sync'] ?? null );
	}

	/**
	 * @dataProvider inputs
	 * @spec ACF-32
	 * @group security
	 *
	 * @param mixed                    $input    Raw input.
	 * @param array{text_sync: string} $expected Clean settings.
	 */
	public function test_sanitize_settings_keeps_one_of_two_values( mixed $input, array $expected ): void {
		$module = $this->module();

		$clean = $module->sanitize_settings( $input );

		$this->assertSame( $expected['text_sync'], $clean['text_sync'] ?? null );
		$this->assertArrayNotHasKey( 'evil', $clean );
		$this->assertSame( $clean, $module->sanitize_settings( $clean ), 'sanitize_settings() returns its own output unchanged.' );
	}

	/**
	 * Saving the tab stores the sanitized value; the tab has a labelled control; only an administrator
	 * sees it.
	 *
	 * @spec ACF-32
	 * @group security
	 */
	public function test_saving_the_tab_stores_the_sanitized_setting_and_stays_admin_only(): void {
		$module = $this->module();
		$posted = array(
			'text_sync' => 'keep',
			'evil'      => 'x',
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
		$this->assertSame( $module->sanitize_settings( $posted ), $stored['acf'] ?? null );
		$this->assertSame( 'keep', $stored['acf']['text_sync'] ?? null, 'Control: a valid save stores keep.' );
		$this->assertArrayNotHasKey( 'evil', $stored['acf'] );

		$html = $this->render_tab();
		$this->assertSame( 1, preg_match( '/<(?:select|input)\b[^>]*name="cfpll_settings\[acf\]\[text_sync\]"[^>]*>/', $html, $tag ), 'The tab has the text_sync control.' );
		$this->assertSame( 1, preg_match( '/\bid="([^"]+)"/', $tag[0], $id ), 'The control has an id.' );
		$this->assertStringContainsString( '<label for="' . $id[1] . '"', $html, 'The control has its own label.' );

		// What options.php relies on for the nonce and capability checks (CORE-12).
		$this->assertContains( Options::OPTION_NAME, $GLOBALS['new_allowed_options'][ Settings::GROUP ] ?? array() );
		$this->assertSame( 'manage_options', apply_filters( 'option_page_capability_' . Settings::GROUP, 'manage_options' ) );
		$this->login( 'editor' );
		$this->assertSame( '', $this->render_tab(), 'An editor sees no settings form.' );
	}

	/**
	 * Without ACF or SCF, `'keep'` changes nothing: a public custom field syncs as with Polylang alone.
	 * Runs in the default pass; `@group no-scf` keeps it out of any pass that loads SCF.
	 *
	 * @spec ACF-33
	 * @group coexistence
	 * @group no-scf
	 */
	public function test_without_acf_keep_changes_nothing(): void {
		$this->assertArrayHasKey( 'text_sync', $this->module()->default_settings(), 'Control: the module has the text_sync setting.' );
		$this->login();
		$this->boot_acf( true, self::others_off(), array( 'acf' => array( 'text_sync' => 'keep' ) ) );
		$this->assert_acf_booted();
		$this->assertFalse( function_exists( 'acf_get_field' ), 'Fixture: this test runs without any ACF plugin (default pass).' );

		$s = $this->make_post( 'en', array( 'post_status' => 'publish' ) );
		$t = $this->make_post( 'fr', array( 'post_status' => 'publish' ) );
		$this->link(
			array(
				'en' => $s,
				'fr' => $t,
			)
		);
		update_post_meta( $s, 'subtitle', 'Hello' );
		$this->assertSame( 'Hello', $this->stored( $t, 'subtitle' ), 'Fixture: Polylang synced the new field.' );

		update_post_meta( $s, 'subtitle', 'Hello!' );
		$this->assertSame( 'Hello!', $this->stored( $t, 'subtitle' ), 'Without ACF, a text change syncs as with Polylang alone.' );
	}
}
