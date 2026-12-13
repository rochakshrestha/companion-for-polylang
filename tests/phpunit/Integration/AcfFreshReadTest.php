<?php
/**
 * Tests that `get_field()` on a translation sees the values Polylang has just written, in the same
 * request (docs/specs/acf-late-load.md, ACF-27).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Tests\Fixtures\AcfSite;
use WP_UnitTestCase;

/**
 * Every test needs Secure Custom Fields (`@group scf`). Each one reads the translation through ACF
 * first, so ACF's in-request value cache holds it, then lets Polylang write the translation's meta,
 * then reads it again. The expected value is a read with ACF's value cache emptied, which is what the
 * next request would see.
 */
class AcfFreshReadTest extends WP_UnitTestCase {

	use AcfSite;

	/**
	 * Restores Polylang.
	 */
	public function tear_down(): void {
		$this->tear_down_acf_site();
		parent::tear_down();
	}

	/**
	 * Languages (with or without Polylang's live meta sync), an administrator, the field group, the
	 * fixture objects and the module on.
	 *
	 * @param string[] $sync Polylang sync options.
	 * @return array<string, int> Fixture objects.
	 */
	private function site( array $sync ): array {
		$this->set_up_acf_site( $sync );
		$this->login();
		$this->register_field_group();
		$ids = $this->make_objects();
		$this->boot_acf();
		$this->assert_acf_booted();
		return $ids;
	}

	/**
	 * What a later request reads: the same field with ACF's value cache emptied.
	 *
	 * @param string $name Field name.
	 * @param int    $id   Post.
	 * @return mixed
	 */
	private static function fresh( string $name, int $id ) {
		acf_get_store( 'values' )->reset();
		return get_field( $name, $id, false );
	}

	/**
	 * Under live sync, the rows of S are reordered after T's rows were read.
	 *
	 * @spec ACF-27
	 * @group pending
	 * @group scf
	 */
	public function test_a_read_after_live_sync_returns_the_new_rows(): void {
		$ids = $this->site( array( 'post_meta' ) );
		$s   = $this->make_source();
		$t   = $this->copy_to_new( $s );
		$this->link(
			array(
				'en' => $s,
				'fr' => $t,
			)
		);
		$this->assertSame( array( 'media', 'quote' ), array_column( (array) get_field( 'blocks', $t, false ), 'acf_fc_layout' ), 'Fixture: T has the rows of S, read through ACF.' );

		update_field(
			'field_blocks',
			array(
				array(
					'acf_fc_layout'    => 'quote',
					'field_quote_text' => 'Hi',
				),
				array(
					'acf_fc_layout'    => 'media',
					'field_media_more' => array( array( 'field_more_post' => $ids['R'] ) ),
				),
			),
			$s
		);
		$after = get_field( 'blocks', $t, false );

		$fresh = self::fresh( 'blocks', $t );
		$this->assertSame( array( 'quote', 'media' ), array_column( (array) $fresh, 'acf_fc_layout' ), 'Control: Polylang synced the new order to T.' );
		$this->assertSame( $fresh, $after, 'A read in the same request returns the new rows.' );
	}

	/**
	 * Polylang copies S again into its translation T after T's fields were read: the copy overwrites
	 * T's `subtitle` with the new value of S.
	 *
	 * @spec ACF-27
	 * @group pending
	 * @group scf
	 */
	public function test_a_read_after_a_copy_returns_the_copied_value(): void {
		$this->site( array() );
		$s = $this->make_source();
		$t = $this->copy_to_new( $s );
		$this->assertSame( 'Hello', get_field( 'subtitle', $t, false ), 'Fixture: T has the subtitle of S, read through ACF.' );

		update_post_meta( $s, 'subtitle', 'Bye' );
		PLL()->sync->post_metas->copy( $s, $t, 'fr' );
		$after = get_field( 'subtitle', $t, false );

		$fresh = self::fresh( 'subtitle', $t );
		$this->assertSame( 'Bye', $fresh, 'Control: Polylang copied the new subtitle to T.' );
		$this->assertSame( $fresh, $after, 'A read in the same request returns the copied value.' );
	}
}
