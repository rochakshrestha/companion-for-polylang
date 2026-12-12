<?php
/**
 * Tests the ACF module under Polylang's live `post_meta` sync (docs/specs/acf.md, ACF-04, ACF-13 and the SYNC part of ACF-05).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Tests\Fixtures\AcfSite;
use WP_UnitTestCase;

/**
 * Polylang's `post_meta` sync is on. Each test makes S, copies it to a new fr translation T with the
 * module's state of that test, links S and T, then writes through ACF's API and reads T's stored meta.
 * Every test needs Secure Custom Fields (`@group scf`).
 */
class AcfLiveSyncTest extends WP_UnitTestCase {

	use AcfSite;

	/**
	 * Languages with Polylang's live meta sync, an administrator, the field group and the fixture objects.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_acf_site( array( 'post_meta' ) );
		$this->login();
		$this->register_field_group();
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
	 * S and its fr translation T, linked, T made by Polylang's copy.
	 *
	 * @return array{0: int, 1: int}
	 */
	private function pair(): array {
		$s = $this->make_source();
		$t = $this->copy_to_new( $s );
		$this->link(
			array(
				'en' => $s,
				'fr' => $t,
			)
		);
		return array( $s, $t );
	}

	/**
	 * @spec ACF-04
	 * @group scf
	 * @group pending
	 */
	public function test_live_sync_maps_ids_in_both_directions(): void {
		$this->boot_acf();
		$this->assert_acf_booted();
		$ids           = $this->ids;
		list( $s, $t ) = $this->pair();
		$this->assertSame( array( 'field_related' ), $this->rows( $t, '_related' ), 'T has its references after the copy (ACF-01).' );

		update_field( 'field_related', array( $ids['R'], $ids['R2'] ), $s );
		$this->assertSame( array( (string) $ids['R_fr'], (string) $ids['R2_fr'] ), $this->stored( $t, 'related' ) );

		update_field( 'field_related', array( $ids['R2_fr'] ), $t );
		$this->assertSame( array( (string) $ids['R2'] ), $this->stored( $s, 'related' ) );
	}

	/**
	 * Control of ACF-04: with the module off, the IDs are synced unchanged.
	 *
	 * @spec ACF-04
	 * @group scf
	 * @group pending
	 */
	public function test_with_the_module_off_live_sync_copies_ids_unchanged(): void {
		$this->boot_acf( false );
		$this->assert_acf_registered_not_booted();
		$ids           = $this->ids;
		list( $s, $t ) = $this->pair();

		update_field( 'field_related', array( $ids['R'], $ids['R2'] ), $s );

		$this->assertSame( array( (string) $ids['R'], (string) $ids['R2'] ), $this->stored( $t, 'related' ) );
	}

	/**
	 * A new repeater row is written before its reference; the row is resolved through the parent.
	 * Deleting the row deletes its reference on T too.
	 *
	 * @spec ACF-13
	 * @group scf
	 * @group pending
	 */
	public function test_repeater_row_added_and_deleted_under_live_sync(): void {
		$this->boot_acf();
		$this->assert_acf_booted();
		$ids           = $this->ids;
		list( $s, $t ) = $this->pair();

		update_field( 'field_rows', array( array( 'field_row_img' => $ids['A'] ), array( 'field_row_img' => $ids['A'] ) ), $s );

		$this->assertSame( '2', $this->stored( $t, 'rows' ) );
		$this->assertSame( (string) $ids['A_fr'], $this->stored( $t, 'rows_1_row_img' ) );
		$this->assertSame( array( 'field_row_img' ), $this->rows( $t, '_rows_1_row_img' ) );

		delete_row( 'field_rows', 2, $s );

		$this->assertSame( '1', $this->stored( $t, 'rows' ) );
		$this->assertSame( array(), $this->rows( $t, 'rows_1_row_img' ) );
		$this->assertSame( array(), $this->rows( $t, '_rows_1_row_img' ) );
	}

	/**
	 * New flexible content rows: a sub-field unique to its layout is mapped; `media_img`, whose name two
	 * layouts share with different types, is copied unchanged at the moment of the write (rule 3).
	 *
	 * @spec ACF-13
	 * @group scf
	 * @group pending
	 */
	public function test_flexible_content_rows_added_under_live_sync(): void {
		$this->boot_acf();
		$this->assert_acf_booted();
		$ids           = $this->ids;
		list( $s, $t ) = $this->pair();

		add_row(
			'field_blocks',
			array(
				'acf_fc_layout'    => 'media',
				'field_media_img'  => $ids['A'],
				'field_media_more' => array( array( 'field_more_post' => $ids['R'] ) ),
			),
			$s
		);

		$this->assertSame( array( 'media', 'quote', 'media' ), $this->stored( $t, 'blocks' ) );
		$this->assertSame( (string) $ids['R_fr'], $this->stored( $t, 'blocks_2_media_more_0_more_post' ) );
		$this->assertSame( array( 'field_more_post' ), $this->rows( $t, '_blocks_2_media_more_0_more_post' ) );
		$this->assertSame( (string) $ids['A'], $this->stored( $t, 'blocks_2_media_img' ) );

		add_row(
			'field_blocks',
			array(
				'acf_fc_layout'         => 'quote',
				'field_quote_text'      => 'More',
				'field_quote_media_img' => (string) $ids['R'],
			),
			$s
		);

		$this->assertSame( (string) $ids['R'], $this->stored( $t, 'blocks_3_media_img' ) );
	}

	/**
	 * A row added to a repeater inside a flexible content row: resolution at depth, through names that
	 * contain `_` (`media_more`).
	 *
	 * @spec ACF-13
	 * @group scf
	 * @group pending
	 */
	public function test_nested_repeater_row_added_under_live_sync(): void {
		$this->boot_acf();
		$this->assert_acf_booted();
		$ids           = $this->ids;
		list( $s, $t ) = $this->pair();

		add_sub_row( array( 'field_blocks', 1, 'field_media_more' ), array( 'field_more_post' => $ids['R2'] ), $s );

		$this->assertSame( (string) $ids['R2_fr'], $this->stored( $t, 'blocks_0_media_more_1_more_post' ) );
		$this->assertSame( array( 'field_more_post' ), $this->rows( $t, '_blocks_0_media_more_1_more_post' ) );
	}

	/**
	 * Swapping the two flexible content rows: ACF deletes each row whose layout changed and writes it again.
	 *
	 * @spec ACF-13
	 * @group scf
	 * @group pending
	 */
	public function test_flexible_content_rows_reordered_under_live_sync(): void {
		$this->boot_acf();
		$this->assert_acf_booted();
		$ids           = $this->ids;
		list( $s, $t ) = $this->pair();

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

		$this->assertSame( array( 'quote', 'media' ), $this->stored( $t, 'blocks' ) );
		$this->assertSame( 'Hi', $this->stored( $t, 'blocks_0_quote_text' ) );
		$this->assertSame( array( 'field_quote_text' ), $this->rows( $t, '_blocks_0_quote_text' ) );
		$this->assertSame( (string) $ids['R_fr'], $this->stored( $t, 'blocks_1_media_more_0_more_post' ) );
		$this->assertSame( array( 'field_more_post' ), $this->rows( $t, '_blocks_1_media_more_0_more_post' ) );
	}

	/**
	 * Control of ACF-13: with the module off, the new row's ID is synced unchanged and has no reference.
	 *
	 * @spec ACF-13
	 * @group scf
	 * @group pending
	 */
	public function test_with_the_module_off_a_new_row_is_synced_unchanged(): void {
		$this->boot_acf( false );
		$this->assert_acf_registered_not_booted();
		$ids           = $this->ids;
		list( $s, $t ) = $this->pair();

		update_field( 'field_rows', array( array( 'field_row_img' => $ids['A'] ), array( 'field_row_img' => $ids['A'] ) ), $s );

		$this->assertSame( (string) $ids['A'], $this->stored( $t, 'rows_1_row_img' ) );
		$this->assertSame( array(), $this->rows( $t, '_rows_1_row_img' ) );
	}

	/**
	 * With Polylang's `post_meta` sync and a SYNC rule on `subtitle`, saving S leaves each value key and
	 * each reference exactly once on T.
	 *
	 * @spec ACF-05
	 * @group coexistence
	 * @group scf
	 * @group pending
	 */
	public function test_sync_rule_and_live_sync_leave_one_row_per_key(): void {
		$this->boot_acf(
			true,
			array( 'sync' => true ),
			array(
				'sync' => array(
					'rules' => array(
						array(
							'key'       => 'subtitle',
							'post_type' => '',
							'source'    => 'any',
						),
					),
				),
			)
		);
		$this->assert_acf_booted();
		$s = $this->make_source();
		$t = $this->copy_to_new( $s );
		$this->link(
			array(
				'en' => $s,
				'fr' => $t,
			)
		);

		update_field( 'field_subtitle', 'Bye', $s );
		wp_update_post(
			array(
				'ID'         => $s,
				'post_title' => 'S saved',
			)
		);

		$this->assertSame( array( 'Bye' ), $this->rows( $t, 'subtitle' ) );
		foreach ( self::value_keys() as $key ) {
			$this->assertCount( 1, $this->rows( $t, $key ), 'Rows of ' . $key );
			$this->assertCount( 1, $this->rows( $t, '_' . $key ), 'Rows of _' . $key );
		}
	}
}
