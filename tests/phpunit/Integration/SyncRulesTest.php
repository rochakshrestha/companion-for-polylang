<?php
/**
 * Tests the SYNC module's per-field rules, their scope, direction and initial copy (docs/specs/sync.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Tests\Fixtures\SyncSite;
use WP_UnitTestCase;

/**
 * Each test sets up its posts before the module boots, checks the source got the write, and only then
 * asserts that the module booted (the red-first control) and checks the translations.
 */
class SyncRulesTest extends WP_UnitTestCase {

	use SyncSite;

	/**
	 * Meta keys registered for REST by a test, unregistered in tear_down().
	 *
	 * @var string[]
	 */
	private array $rest_keys = array();

	/**
	 * Languages, post types and Polylang's sync, with every Polylang sync option off.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_sync_site();
	}

	/**
	 * Restores Polylang and the registered meta.
	 */
	public function tear_down(): void {
		foreach ( $this->rest_keys as $key ) {
			unregister_post_meta( 'post', $key );
		}
		$this->tear_down_sync_site();
		parent::tear_down();
	}

	/**
	 * The two rules of SYNC-01.
	 *
	 * @return array<int, array{key: string, post_type: string, source: string}>
	 */
	private static function price_and_sku(): array {
		return array( self::rule( 'price' ), self::rule( '_sku' ) );
	}

	/**
	 * Writes meta values on a post the way the given channel does.
	 *
	 * @param string                $channel `post.php`, `api`, `wp_update_post` or `rest`.
	 * @param int                   $id      Post.
	 * @param array<string, string> $values  Meta key => value.
	 */
	private function write( string $channel, int $id, array $values ): void {
		if ( 'api' === $channel ) {
			foreach ( $values as $key => $value ) {
				update_post_meta( $id, $key, wp_slash( $value ) );
			}
			return;
		}

		if ( 'wp_update_post' === $channel ) {
			wp_update_post(
				array(
					'ID'         => $id,
					'meta_input' => wp_slash( $values ),
				)
			);
			return;
		}

		if ( 'post.php' === $channel ) {
			// The Edit Post screen posts the form to edit_post(); a plugin's own meta box saves its
			// fields on `save_post` with update_post_meta(), as core's custom-fields box cannot hold
			// protected (`_`-prefixed) keys.
			require_once ABSPATH . 'wp-admin/includes/post.php';
			$slashed  = wp_slash( $values );
			$meta_box = static function ( $post_id ) use ( $id, $slashed ) {
				if ( $id !== (int) $post_id ) {
					return;
				}
				foreach ( $slashed as $key => $value ) {
					update_post_meta( $post_id, $key, $value );
				}
			};
			add_action( 'save_post', $meta_box, 5 );
			edit_post(
				array(
					'post_ID'   => $id,
					'post_type' => 'post',
					'action'    => 'editpost',
				)
			);
			remove_action( 'save_post', $meta_box, 5 );
			return;
		}

		foreach ( array_keys( $values ) as $key ) {
			if ( ! in_array( $key, $this->rest_keys, true ) ) {
				register_post_meta(
					'post',
					$key,
					array(
						'show_in_rest'  => true,
						'single'        => true,
						'type'          => 'string',
						'auth_callback' => '__return_true', // Lets REST write protected keys such as `_sku`.
					)
				);
				$this->rest_keys[] = $key;
			}
		}
		$request = new \WP_REST_Request( 'POST', '/wp/v2/posts/' . $id );
		$request->set_param( 'meta', $values );
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 200, $response->get_status(), 'Fixture: the REST update failed.' );
	}

	/**
	 * The write channels of SYNC-01.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function channels(): array {
		return array(
			'Edit Post screen (post.php)' => array( 'post.php' ),
			'update_post_meta()'          => array( 'api' ),
			'wp_update_post()'            => array( 'wp_update_post' ),
			'REST POST /wp/v2/posts/<id>' => array( 'rest' ),
		);
	}

	/**
	 * @dataProvider channels
	 * @spec SYNC-01
	 * @group pending
	 *
	 * @param string $channel Write channel.
	 */
	public function test_only_the_fields_of_a_rule_sync_to_every_translation( string $channel ): void {
		$group = $this->group();
		$this->seed( $group['fr'], array( 'local_note' => 'Mine' ) );
		$this->boot_sync( true, self::price_and_sku() );
		$this->login();

		$this->write(
			$channel,
			$group['en'],
			array(
				'price'      => '25',
				'_sku'       => 'CH-01',
				'local_note' => 'Draft',
			)
		);

		$this->assertSame( array( '25' ), $this->rows( $group['en'], 'price' ), 'Fixture: the write did not reach P_en.' );
		$this->assertSame( array( 'Draft' ), $this->rows( $group['en'], 'local_note' ), 'Fixture: the write did not reach P_en.' );
		$this->assert_sync_booted();
		foreach ( array( 'fr', 'ne' ) as $lang ) {
			$this->assertSame( array( '25' ), $this->rows( $group[ $lang ], 'price' ), 'price on P_' . $lang );
			$this->assertSame( array( 'CH-01' ), $this->rows( $group[ $lang ], '_sku' ), '_sku on P_' . $lang );
		}
		$this->assertSame( array( 'Mine' ), $this->rows( $group['fr'], 'local_note' ), 'An unconfigured field is untouched.' );
		$this->assertSame( array(), $this->rows( $group['ne'], 'local_note' ), 'An unconfigured field is not copied.' );
	}

	/**
	 * Values that must propagate byte for byte.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function values(): array {
		return array(
			'empty string'       => array( '' ),
			'quotes, backslash'  => array( 'A "big" chair\'s \\ price' ),
			'multibyte'          => array( 'कुर्सी — chaise ✓' ),
			'HTML-like and JSON' => array( '<b>25</b> {"a":"\\u00e9"}' ),
		);
	}

	/**
	 * @dataProvider values
	 * @spec SYNC-01
	 * @group pending
	 *
	 * @param string $value Meta value.
	 */
	public function test_special_values_propagate_unchanged( string $value ): void {
		$group = $this->group();
		$this->boot_sync( true, self::price_and_sku() );
		$this->login();

		update_post_meta( $group['en'], 'price', wp_slash( $value ) );
		update_post_meta( $group['en'], '_sku', wp_slash( $value ) );

		$this->assertSame( array( $value ), $this->rows( $group['en'], 'price' ), 'Fixture: the write did not reach P_en.' );
		$this->assert_sync_booted();
		foreach ( array( 'fr', 'ne' ) as $lang ) {
			$this->assertSame( array( $value ), $this->rows( $group[ $lang ], 'price' ), 'price on P_' . $lang );
			$this->assertSame( array( $value ), $this->rows( $group[ $lang ], '_sku' ), '_sku on P_' . $lang );
		}
	}

	/**
	 * @spec SYNC-01
	 * @group pending
	 */
	public function test_multiple_values_and_deletions_propagate(): void {
		$group = $this->group();
		$this->boot_sync( true, self::price_and_sku() );
		$this->login();

		add_post_meta( $group['en'], 'price', '1' );
		add_post_meta( $group['en'], 'price', '2' );
		update_post_meta( $group['en'], '_sku', 'CH-01' );

		$this->assertSame( array( '1', '2' ), $this->rows( $group['en'], 'price' ), 'Fixture: the writes did not reach P_en.' );
		$this->assert_sync_booted();
		foreach ( array( 'fr', 'ne' ) as $lang ) {
			$this->assertSame( array( '1', '2' ), $this->rows( $group[ $lang ], 'price' ), 'Both values of price on P_' . $lang );
			$this->assertSame( array( 'CH-01' ), $this->rows( $group[ $lang ], '_sku' ), '_sku on P_' . $lang );
		}

		delete_post_meta( $group['en'], 'price' );
		delete_post_meta( $group['en'], '_sku' );

		foreach ( array( 'fr', 'ne' ) as $lang ) {
			$this->assertSame( array(), $this->rows( $group[ $lang ], 'price' ), 'price deleted on P_' . $lang );
			$this->assertSame( array(), $this->rows( $group[ $lang ], '_sku' ), '_sku deleted on P_' . $lang );
		}
	}

	/**
	 * @spec SYNC-02
	 * @group pending
	 */
	public function test_a_rule_can_be_scoped_to_one_post_type(): void {
		$posts    = $this->group( 'post', array( 'en', 'fr' ) );
		$products = $this->group( self::$product, array( 'en', 'fr' ) );
		$log      = self::factory()->post->create( array( 'post_type' => self::$internal_log ) );
		$this->seed( $posts['fr'], array( 'sku' => 'mine' ) );
		$this->boot_sync( true, array( self::rule( 'sku', self::$product ), self::rule( 'subtitle' ) ) );
		$this->login();

		foreach ( array( $products['en'], $posts['en'] ) as $id ) {
			update_post_meta( $id, 'sku', 'S1' );
			update_post_meta( $id, 'subtitle', 'Sub' );
			wp_update_post(
				array(
					'ID'         => $id,
					'post_title' => 'Saved',
				)
			);
		}
		update_post_meta( $log, 'subtitle', 'Log' );

		$this->assertSame( array( 'S1' ), $this->rows( $posts['en'], 'sku' ), 'Fixture: the write did not reach P_en.' );
		$this->assert_sync_booted();
		$this->assertSame( array( 'S1' ), $this->rows( $products['fr'], 'sku' ), 'sku on Prod_fr' );
		$this->assertSame( array( 'Sub' ), $this->rows( $products['fr'], 'subtitle' ), 'subtitle on Prod_fr' );
		$this->assertSame( array( 'Sub' ), $this->rows( $posts['fr'], 'subtitle' ), 'subtitle on P_fr' );
		$this->assertSame( array( 'mine' ), $this->rows( $posts['fr'], 'sku' ), 'A product-only rule leaves posts alone.' );

		global $wpdb;
		$this->assertSame( '1', $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->postmeta WHERE meta_key = 'subtitle' AND meta_value = 'Log'" ), 'A post of an untranslated type is never synced.' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * @spec SYNC-03
	 * @group pending
	 */
	public function test_a_rule_with_a_source_language_syncs_one_way(): void {
		$group = $this->group();
		$this->boot_sync( true, array( self::rule( 'price', '', 'en' ) ) );
		$this->login();

		update_post_meta( $group['en'], 'price', '30' );

		$this->assertSame( array( '30' ), $this->rows( $group['en'], 'price' ), 'Fixture: the write did not reach P_en.' );
		$this->assert_sync_booted();
		$this->assertSame( array( '30' ), $this->rows( $group['fr'], 'price' ), 'From the source language to fr.' );
		$this->assertSame( array( '30' ), $this->rows( $group['ne'], 'price' ), 'From the source language to ne.' );

		update_post_meta( $group['fr'], 'price', '99' );
		wp_update_post(
			array(
				'ID'         => $group['fr'],
				'post_title' => 'Enregistré',
			)
		);

		$this->assertSame( array( '99' ), $this->rows( $group['fr'], 'price' ), 'Fixture: the write did not reach P_fr.' );
		$this->assertSame( array( '30' ), $this->rows( $group['en'], 'price' ), 'Nothing syncs back to the source language.' );
		$this->assertSame( array( '30' ), $this->rows( $group['ne'], 'price' ), 'Nothing syncs from another language.' );
	}

	/**
	 * @spec SYNC-03
	 * @group pending
	 */
	public function test_a_rule_from_any_language_syncs_between_peers(): void {
		$group = $this->group();
		$this->boot_sync( true, array( self::rule( 'price' ) ) );
		$this->login();

		update_post_meta( $group['fr'], 'price', '99' );

		$this->assertSame( array( '99' ), $this->rows( $group['fr'], 'price' ), 'Fixture: the write did not reach P_fr.' );
		$this->assert_sync_booted();
		$this->assertSame( array( '99' ), $this->rows( $group['en'], 'price' ) );
		$this->assertSame( array( '99' ), $this->rows( $group['ne'], 'price' ) );
	}

	/**
	 * @spec SYNC-03
	 * @group pending
	 */
	public function test_polylang_custom_field_sync_still_syncs_a_public_key_from_every_language(): void {
		$group = $this->group();
		$this->boot_sync( true, array( self::rule( 'price', '', 'en' ), self::rule( '_sku', '', 'en' ) ) );
		$this->login();
		PLL()->options['sync'] = array( 'post_meta' );

		update_post_meta( $group['en'], '_sku', 'CH-01' );
		update_post_meta( $group['fr'], 'price', '99' );
		update_post_meta( $group['fr'], '_sku', 'FR-99' );

		$this->assert_sync_booted();
		$this->assertSame( array( 'CH-01' ), $this->rows( $group['ne'], '_sku' ), 'Control: the module syncs the protected key from en.' );
		$this->assertSame( array( '99' ), $this->rows( $group['en'], 'price' ), 'Polylang keeps syncing the public key from fr.' );
		$this->assertSame( array( 'CH-01' ), $this->rows( $group['en'], '_sku' ), 'The protected key still syncs one way only.' );
	}

	/**
	 * @spec SYNC-04
	 * @group pending
	 */
	public function test_a_protected_rule_key_is_copied_by_the_plus_link_and_kept_on_publish(): void {
		$source = $this->make_post( 'en', array( 'post_title' => 'Chair' ) );
		$this->seed( $source, array( '_sku' => 'CH-01' ) );
		$this->boot_sync( true, array( self::rule( '_sku' ) ) );
		$this->login();

		$draft = $this->new_translation( $source, 'fr' );

		$this->assertSame( 'auto-draft', $draft->post_status, 'Fixture: the "+" link made no auto-draft.' );
		$this->assert_sync_booted();
		$this->assertSame( array( 'CH-01' ), $this->rows( $draft->ID, '_sku' ), 'Copied on creation ($sync = false).' );

		pll_set_post_language( $draft->ID, 'fr' );
		pll_save_post_translations(
			array(
				'en' => $source,
				'fr' => $draft->ID,
			)
		);
		wp_update_post(
			array(
				'ID'          => $draft->ID,
				'post_title'  => 'Chaise',
				'post_status' => 'publish',
			)
		);

		$this->assertSame( 'publish', get_post_status( $draft->ID ), 'Fixture: P_fr was not published.' );
		$this->assertSame( array( 'CH-01' ), $this->rows( $source, '_sku' ), 'Publishing P_fr does not delete _sku on P_en.' );
		$this->assertSame( array( 'CH-01' ), $this->rows( $draft->ID, '_sku' ) );
	}
}
