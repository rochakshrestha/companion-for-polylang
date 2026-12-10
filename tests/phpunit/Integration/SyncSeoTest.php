<?php
/**
 * Tests that SYNC refuses per-language SEO fields as rule keys (docs/specs/sync-seo.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Modules\HasSettings;
use CompanionForPolylang\Options;
use CompanionForPolylang\Plugin;
use CompanionForPolylang\Tests\Fixtures\SyncSite;
use WP_UnitTestCase;

/**
 * Each negative assertion follows a control that only holds once the module exists.
 */
class SyncSeoTest extends WP_UnitTestCase {

	use SyncSite;

	/**
	 * The SYNC-08 notice wording, which SYNC-11's notice must not reuse.
	 *
	 * @var string
	 */
	private static string $managed_notice = 'WordPress, Polylang or Companion manages it';

	/**
	 * Languages, post types and Polylang's sync, with every Polylang sync option off.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_sync_site();
		$GLOBALS['wp_settings_errors'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- starts each test without notices.
	}

	/**
	 * Restores Polylang.
	 */
	public function tear_down(): void {
		$GLOBALS['wp_settings_errors'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- leaves no notices behind.
		$this->tear_down_sync_site();
		parent::tear_down();
	}

	/**
	 * The SEO keys of the spec.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function seo_keys(): array {
		$keys = array(
			'_yoast_wpseo_title',
			'_yoast_wpseo_metadesc',
			'_yoast_wpseo_focuskw',
			'_yoast_wpseo_canonical',
			'_yoast_wpseo_bctitle',
			'_yoast_wpseo_opengraph-title',
			'_yoast_wpseo_opengraph-description',
			'_yoast_wpseo_twitter-title',
			'_yoast_wpseo_twitter-description',
			'rank_math_title',
			'rank_math_description',
			'rank_math_focus_keyword',
			'rank_math_canonical_url',
			'rank_math_breadcrumb_title',
			'rank_math_facebook_title',
			'rank_math_facebook_description',
			'rank_math_twitter_title',
			'rank_math_twitter_description',
		);
		return array_combine( $keys, array_map( static fn( $key ) => array( $key ), $keys ) );
	}

	/**
	 * @dataProvider seo_keys
	 * @spec SYNC-11
	 * @group security
	 * @group pending
	 *
	 * @param string $key SEO meta key.
	 */
	public function test_seo_keys_are_rejected_with_their_own_notice( string $key ): void {
		$module = $this->module();
		$color  = self::rule( 'color' );

		$clean = $module->sanitize_settings( array( 'rules' => array( self::rule( $key ), $color ) ) );

		$this->assertSame( self::canonical( array( 'rules' => array( $color ) ) ), self::canonical( $clean ), 'The color rule is stored and the SEO rule is not.' );

		$notices = $this->notices_naming( $key );
		$this->assertCount( 1, $notices, 'One admin notice names the rejected key.' );
		$this->assertStringContainsString( 'SEO', $notices[0], 'The notice says the field is SEO text or a canonical URL.' );
		$this->assertStringNotContainsString( self::$managed_notice, $notices[0], 'The notice is not the SYNC-08 notice.' );
	}

	/**
	 * @spec SYNC-12
	 * @group security
	 * @group pending
	 */
	public function test_a_stored_seo_rule_is_ignored_while_other_rules_sync(): void {
		$group = $this->group( 'post', array( 'en', 'fr' ) );
		$this->seed( $group['fr'], array( '_yoast_wpseo_title' => 'Titre français' ) );
		$this->boot_sync( true, array( self::rule( 'price' ), self::rule( '_yoast_wpseo_title' ) ) );
		$this->login();

		update_post_meta( $group['en'], 'price', '25' );
		update_post_meta( $group['en'], '_yoast_wpseo_title', 'English title' );
		wp_update_post(
			array(
				'ID'         => $group['en'],
				'post_title' => 'Saved',
			)
		);

		$this->assert_sync_booted();
		$this->assertSame( array( '25' ), $this->rows( $group['fr'], 'price' ), 'Control: the price rule still syncs.' );
		$this->assertSame( array( 'Titre français' ), $this->rows( $group['fr'], '_yoast_wpseo_title' ), 'The French translation keeps its own SEO title.' );
	}

	/**
	 * @spec SYNC-12
	 * @group security
	 * @group pending
	 */
	public function test_a_stored_seo_rule_adds_no_row_to_a_translation_without_one(): void {
		$group = $this->group( 'post', array( 'en', 'fr' ) );
		$this->boot_sync( true, array( self::rule( 'price' ), self::rule( 'rank_math_description' ) ) );
		$this->login();

		update_post_meta( $group['en'], 'price', '30' );
		update_post_meta( $group['en'], 'rank_math_description', 'English description' );
		wp_update_post(
			array(
				'ID'         => $group['en'],
				'post_title' => 'Saved',
			)
		);

		$this->assert_sync_booted();
		$this->assertSame( array( '30' ), $this->rows( $group['fr'], 'price' ), 'Control: the price rule still syncs.' );
		$this->assertSame( array(), $this->rows( $group['fr'], 'rank_math_description' ), 'No SEO row is added to the translation.' );
	}

	/**
	 * The registered `sync` module, which must have settings.
	 */
	private function module(): HasSettings {
		$modules = ( new Plugin() )->registry()->all();
		$this->assertArrayHasKey( 'sync', $modules, 'No module with id "sync" is registered.' );
		$this->assertInstanceOf( HasSettings::class, $modules['sync'], 'The "sync" module has no settings.' );
		return $modules['sync'];
	}

	/**
	 * Settings with each rule's keys in one order, so rules compare by content.
	 *
	 * @param mixed $settings Settings.
	 * @return mixed
	 */
	private static function canonical( mixed $settings ): mixed {
		if ( is_array( $settings ) && isset( $settings['rules'] ) && is_array( $settings['rules'] ) ) {
			foreach ( $settings['rules'] as $i => $rule ) {
				if ( is_array( $rule ) ) {
					ksort( $rule );
					$settings['rules'][ $i ] = $rule;
				}
			}
		}
		return $settings;
	}

	/**
	 * Messages of the settings errors on this plugin's option that name a key.
	 *
	 * @param string $key Meta key.
	 * @return string[]
	 */
	private function notices_naming( string $key ): array {
		$messages = array();
		foreach ( get_settings_errors( Options::OPTION_NAME ) as $error ) {
			$message = (string) ( $error['message'] ?? '' );
			if ( str_contains( $message, $key ) ) {
				$messages[] = $message;
			}
		}
		return $messages;
	}
}
