<?php
/**
 * Tests the SYNC module alongside Polylang's own custom-field, taxonomy and featured-image sync
 * (docs/specs/sync.md, SYNC-06).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Tests\Fixtures\SyncSite;
use WP_UnitTestCase;

/**
 * One scenario runs on two identical groups, with the module off and then on, and the results are
 * compared. Only `_sku` reaching P_fr needs the module, so it is the control.
 */
class SyncCoexistenceTest extends WP_UnitTestCase {

	use SyncSite;

	/**
	 * Languages and Polylang's sync with custom fields, taxonomies and the featured image on.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_sync_site( array( 'post_meta', 'taxonomies', '_thumbnail_id' ), true );
	}

	/**
	 * Restores Polylang.
	 */
	public function tear_down(): void {
		$this->tear_down_sync_site();
		parent::tear_down();
	}

	/**
	 * A category in en and its fr translation.
	 *
	 * @return array<string, int> Language slug => term ID.
	 */
	private function category_pair(): array {
		$pair = array();
		foreach ( array( 'en', 'fr' ) as $lang ) {
			$pair[ $lang ] = self::factory()->category->create( array( 'name' => 'Chairs ' . $lang ) );
			pll_set_term_language( $pair[ $lang ], $lang );
		}
		pll_save_term_translations( $pair );
		return $pair;
	}

	/**
	 * An image in en and its fr translation.
	 *
	 * @return array<string, int> Language slug => attachment ID.
	 */
	private function image_pair(): array {
		$pair = array();
		foreach ( array( 'en', 'fr' ) as $lang ) {
			$pair[ $lang ] = self::factory()->attachment->create(
				array(
					'post_mime_type' => 'image/jpeg',
					'file'           => 'cfpll-' . wp_generate_password( 8, false, false ) . '.jpg',
				)
			);
			pll_set_post_language( $pair[ $lang ], $lang );
		}
		pll_save_post_translations( $pair );
		return $pair;
	}

	/**
	 * Saves P_en with price, _sku, a public field, a featured image and a category, and records the
	 * meta events on P_fr for `price`.
	 *
	 * @param array<string, int> $group    Language slug => post ID.
	 * @param array<string, int> $category Language slug => term ID.
	 * @param array<string, int> $image    Language slug => attachment ID.
	 * @return array<string, mixed> What P_fr ends with.
	 */
	private function scenario( array $group, array $category, array $image ): array {
		$events   = array();
		$target   = $group['fr'];
		$recorder = static function ( $meta_id, $object_id, $meta_key ) use ( $target, &$events ) {
			if ( $target === (int) $object_id && 'price' === $meta_key ) {
				$events[] = current_action();
			}
		};
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, $recorder, 10, 3 );
		}

		update_post_meta( $group['en'], 'price', '25' );
		update_post_meta( $group['en'], '_sku', 'CH-01' );
		update_post_meta( $group['en'], 'color', 'red' );
		set_post_thumbnail( $group['en'], $image['en'] );
		wp_set_post_categories( $group['en'], array( $category['en'] ) );
		wp_update_post(
			array(
				'ID'         => $group['en'],
				'post_title' => 'Saved',
			)
		);
		update_post_meta( $group['en'], 'price', '30' );

		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			remove_action( $hook, $recorder, 10 );
		}

		$this->assertSame( array( '30' ), $this->rows( $group['en'], 'price' ), 'Fixture: the write did not reach P_en.' );
		clean_object_term_cache( $target, 'post' );
		return array(
			'price'         => $this->rows( $target, 'price' ),
			'color'         => $this->rows( $target, 'color' ),
			'_thumbnail_id' => $this->rows( $target, '_thumbnail_id' ),
			'categories'    => array_map( 'intval', wp_get_post_categories( $target ) ),
			'events'        => $events,
		);
	}

	/**
	 * @spec SYNC-06
	 * @group coexistence
	 * @group pending
	 */
	public function test_with_polylang_sync_on_every_meta_is_written_once_and_polylang_works_as_before(): void {
		$category = $this->category_pair();
		$image    = $this->image_pair();
		$off      = $this->group( 'post', array( 'en', 'fr' ) );
		$on       = $this->group( 'post', array( 'en', 'fr' ) );
		$rules    = array( self::rule( 'price' ), self::rule( '_sku' ) );
		$this->login();

		$this->boot_sync( false, $rules );
		$without = $this->scenario( $off, $category, $image );

		$this->boot_sync( true, $rules );
		$this->assert_sync_booted();
		$with = $this->scenario( $on, $category, $image );

		$this->assertSame( array( 'CH-01' ), $this->rows( $on['fr'], '_sku' ), 'Control: the module syncs the protected key.' );
		$this->assertSame( array(), $this->rows( $off['fr'], '_sku' ), 'Fixture: Polylang alone does not sync protected keys.' );

		$this->assertSame( array( '30' ), $with['price'], 'Exactly one price row on P_fr.' );
		$this->assertSame( array( 'red' ), $with['color'], 'Exactly one row of another public field on P_fr.' );
		$this->assertSame( array( (string) $image['fr'] ), $with['_thumbnail_id'], 'Exactly one featured image row, translated by Polylang.' );
		$this->assertSame( array( $category['fr'] ), $with['categories'], 'Polylang\'s taxonomy sync.' );
		$this->assertSame( $without, $with, 'Everything Polylang syncs, and every meta event on P_fr for price, is the same as with the module off.' );
	}
}
