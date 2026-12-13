<?php
/**
 * Tests group clone fields in the ACF module (docs/specs/acf-gallery-clone-options.md, ACF-18).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Tests\Fixtures\AcfCloneOptionsSite;
use CompanionForPolylang\Tests\Fixtures\AcfSite;
use WP_UnitTestCase;

/**
 * Polylang's `post_meta` sync is on. A value is written through the clone's key, as SCF's edit form
 * posts it; SCF's clone then writes each sub-field's value before its reference, so T sees a value
 * with no reference yet (ACF-13's live-sync path). Every test needs Secure Custom Fields (`@group scf`).
 */
class AcfCloneTest extends WP_UnitTestCase {

	use AcfSite;
	use AcfCloneOptionsSite;

	/**
	 * Languages with Polylang's live meta sync, an administrator, the clone groups and the fixture objects.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_acf_site( array( 'post_meta' ) );
		$this->login();
		$this->register_clone_options_groups();
		$this->make_objects();
	}

	/**
	 * Restores Polylang.
	 */
	public function tear_down(): void {
		$this->tear_down_acf_site();
		parent::tear_down();
	}

	/**
	 * Under live sync, a group clone's new sub-field values are mapped on T, with prefix_name on
	 * (`card_img`) and off (`img`).
	 *
	 * @spec ACF-18
	 * @group pending
	 * @group scf
	 */
	public function test_live_sync_maps_group_clone_sub_fields(): void {
		$this->boot_acf();
		$this->assert_acf_booted();
		$s = $this->make_post( 'en', array( 'post_status' => 'publish' ) );
		$t = $this->copy_to_new( $s );
		$this->link(
			array(
				'en' => $s,
				'fr' => $t,
			)
		);

		update_field(
			'field_card',
			array(
				'field_card_img'     => $this->ids['A'],
				'field_card_caption' => 'Card',
			),
			$s
		);
		update_field( 'img', $this->ids['A'], $s );

		$this->assertSame( 'field_card_img', $this->stored( $s, '_card_img' ), 'Fixture: the prefixed group clone stores card_img with the sub-field key.' );
		$this->assertSame( 'field_card_img', $this->stored( $s, '_img' ), 'Fixture: update_field() by name stores img with the sub-field key (through plain).' );
		$this->assertSame( (string) $this->ids['A_fr'], $this->stored( $t, 'card_img' ) );
		$this->assertSame( 'field_card_img', $this->stored( $t, '_card_img' ) );
		$this->assertSame( (string) $this->ids['A_fr'], $this->stored( $t, 'img' ) );
		$this->assertSame( 'field_card_img', $this->stored( $t, '_img' ) );
		$this->assertSame( 'Card', $this->stored( $t, 'card_caption' ), 'Text is synced unchanged.' );
	}

	/**
	 * Control of ACF-18: with the module off, the group clone's values are synced unchanged; switched on,
	 * the next value is mapped.
	 *
	 * @spec ACF-18
	 * @group pending
	 * @group scf
	 */
	public function test_with_the_module_off_group_clone_values_are_synced_unchanged(): void {
		$s = $this->make_post( 'en', array( 'post_status' => 'publish' ) );
		$t = $this->copy_to_new( $s );
		$this->link(
			array(
				'en' => $s,
				'fr' => $t,
			)
		);

		self::with_hooks_restored(
			function () use ( $s ) {
				$this->boot_acf( false );
				$this->assert_acf_registered_not_booted();
				update_field( 'field_card', array( 'field_card_img' => $this->ids['A'] ), $s );
				update_field( 'field_plain', array( 'field_card_img' => $this->ids['A'] ), $s );
			}
		);
		$this->assertSame( (string) $this->ids['A'], $this->stored( $t, 'card_img' ) );
		$this->assertSame( (string) $this->ids['A'], $this->stored( $t, 'img' ) );

		$this->boot_acf();
		$this->assert_acf_booted();
		$s2 = $this->make_post( 'en', array( 'post_status' => 'publish' ) );
		$t2 = $this->copy_to_new( $s2 );
		$this->link(
			array(
				'en' => $s2,
				'fr' => $t2,
			)
		);
		update_field( 'field_card', array( 'field_card_img' => $this->ids['A'] ), $s2 );
		$this->assertSame( (string) $this->ids['A_fr'], $this->stored( $t2, 'card_img' ), 'Control: switched on, the value is mapped.' );
	}
}
