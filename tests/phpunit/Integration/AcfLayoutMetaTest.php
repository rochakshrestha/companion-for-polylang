<?php
/**
 * Tests the flexible content layout meta the ACF module adds to Polylang's copy and sync
 * (docs/specs/acf-layout-meta.md, ACF-14 and ACF-15).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Tests\Fixtures\AcfSite;
use WP_UnitTestCase;

/**
 * Every test needs Secure Custom Fields (`@group scf`). The ACF module already exists on the base
 * branch, so each test is red first through an assertion on `_blocks_layout_meta` on the translation,
 * which only holds once the module lists that key.
 *
 * Each test sets up the site itself, with or without Polylang's `post_meta` sync, so Polylang's sync
 * objects are built once per test.
 */
class AcfLayoutMetaTest extends WP_UnitTestCase {

	use AcfSite;

	/**
	 * The layout meta S stores once its media row is labelled and its quote row disabled.
	 *
	 * @var array{disabled: int[], renamed: array<int, string>}
	 */
	private const LAYOUT_META = array(
		'disabled' => array( 1 ),
		'renamed'  => array( 0 => 'Intro' ),
	);

	/**
	 * Restores Polylang.
	 */
	public function tear_down(): void {
		$this->tear_down_acf_site();
		parent::tear_down();
	}

	/**
	 * The site, an administrator, the field group and the fixture objects.
	 *
	 * @param string[] $sync_options Polylang's `options['sync']`.
	 */
	private function site( array $sync_options = array() ): void {
		$this->set_up_acf_site( $sync_options );
		$this->login();
		$this->register_field_group();
		$this->make_objects();
	}

	/**
	 * The rows of `blocks` as S holds them, with the media row's label and the rows' disabled state.
	 *
	 * @param bool $media_disabled Whether the media row is disabled too.
	 * @return array<int, array<string, mixed>>
	 */
	private function blocks_rows( bool $media_disabled = false ): array {
		$ids = $this->ids;
		return array(
			array(
				'acf_fc_layout'              => 'media',
				'acf_fc_layout_custom_label' => 'Intro',
				'acf_fc_layout_disabled'     => $media_disabled ? 1 : 0,
				'field_media_img'            => $ids['A'],
				'field_media_more'           => array( array( 'field_more_post' => $ids['R'] ) ),
			),
			array(
				'acf_fc_layout'          => 'quote',
				'acf_fc_layout_disabled' => 1,
				'field_quote_text'       => 'Hi',
				'field_quote_media_img'  => (string) $ids['A'],
			),
		);
	}

	/**
	 * S of the spec, saved again with its media row labelled `Intro` and its quote row disabled.
	 */
	private function source_with_layout_meta(): int {
		$s = $this->make_source();
		update_field( 'field_blocks', $this->blocks_rows(), $s );
		$this->assertSame( self::LAYOUT_META, $this->stored( $s, '_blocks_layout_meta' ), 'Fixture: SCF did not store the layout meta.' );
		$this->assertSame( array( 'media', 'quote' ), $this->stored( $s, 'blocks' ), 'Fixture: unexpected layout list.' );
		return $s;
	}

	/**
	 * @spec ACF-14
	 * @group scf
	 */
	public function test_copy_copies_the_layout_meta_and_the_disabled_row_stays_hidden(): void {
		$this->site();
		$this->boot_acf();
		$this->assert_acf_booted();
		$s = $this->source_with_layout_meta();

		$t = $this->copy_to_new( $s );

		$this->assertSame( array( maybe_serialize( self::LAYOUT_META ) ), $this->rows( $t, '_blocks_layout_meta' ) );
		$this->assertFalse( is_admin(), 'Fixture: the test reads values outside the editor.' );
		$blocks = get_field( 'blocks', $t );
		$this->assertIsArray( $blocks );
		$this->assertSame( array( 'media' ), array_column( $blocks, 'acf_fc_layout' ) );
		// A direct read of the disabled row's sub-field gives `false` in SCF but the stored value in
		// ACF PRO, on the source too (issue #109). Either way, the translation reads like its source.
		$this->assertSame( get_field( 'blocks_1_quote_text', $s ), get_field( 'blocks_1_quote_text', $t ) );
	}

	/**
	 * Control of ACF-14: with the module off, the copy has no layout meta and the disabled row's text
	 * shows. Then, with the module on, the same copy has it.
	 *
	 * @spec ACF-14
	 * @group scf
	 */
	public function test_with_the_module_off_the_disabled_row_shows_on_the_copy(): void {
		$this->site();
		$this->boot_acf( false );
		$this->assert_acf_registered_not_booted();
		$s = $this->source_with_layout_meta();

		$t = $this->copy_to_new( $s );

		$this->assertSame( array(), $this->rows( $t, '_blocks_layout_meta' ) );
		$this->assertSame( 'Hi', get_field( 'blocks_1_quote_text', $t ) );

		$this->boot_acf();
		$this->assert_acf_booted();
		$t2 = $this->copy_to_new( $s );
		$this->assertSame( array( maybe_serialize( self::LAYOUT_META ) ), $this->rows( $t2, '_blocks_layout_meta' ), 'Control: with the module on, the layout meta is copied.' );
	}

	/**
	 * Under live sync, a change of the layout meta reaches the translation, and deleting the field
	 * deletes it there too.
	 *
	 * @spec ACF-14
	 * @group scf
	 */
	public function test_live_sync_updates_and_deletes_the_layout_meta(): void {
		$this->site( array( 'post_meta' ) );
		$this->boot_acf();
		$this->assert_acf_booted();
		$s = $this->source_with_layout_meta();
		$t = $this->copy_to_new( $s );
		$this->link(
			array(
				'en' => $s,
				'fr' => $t,
			)
		);

		update_field( 'field_blocks', $this->blocks_rows( true ), $s );

		$this->assertSame(
			array(
				'disabled' => array( 0, 1 ),
				'renamed'  => array( 0 => 'Intro' ),
			),
			$this->stored( $t, '_blocks_layout_meta' )
		);

		delete_field( 'field_blocks', $s );

		$this->assertSame( array(), $this->rows( $s, 'blocks' ), 'Fixture: the field is deleted on S.' );
		$this->assertSame( array(), $this->rows( $t, 'blocks' ) );
		$this->assertSame( array(), $this->rows( $t, '_blocks_layout_meta' ) );
	}

	/**
	 * The first save of a flexible content field under live sync: SCF writes the layout meta before the
	 * field's value and reference, so the field is resolved through the field group.
	 *
	 * @spec ACF-14
	 * @group scf
	 */
	public function test_live_sync_copies_the_layout_meta_of_a_first_save(): void {
		$this->site( array( 'post_meta' ) );
		$this->boot_acf();
		$this->assert_acf_booted();
		$s = $this->make_post( 'en', array( 'post_status' => 'publish' ) );
		$t = $this->make_post( 'fr', array( 'post_status' => 'publish' ) );
		$this->link(
			array(
				'en' => $s,
				'fr' => $t,
			)
		);

		update_field( 'field_blocks', $this->blocks_rows(), $s );

		$this->assertSame( self::LAYOUT_META, $this->stored( $s, '_blocks_layout_meta' ), 'Fixture: SCF stored the layout meta.' );
		$this->assertSame( array( 'media', 'quote' ), $this->stored( $t, 'blocks' ), 'Polylang synced the layout list.' );
		$this->assertSame( self::LAYOUT_META, $this->stored( $t, '_blocks_layout_meta' ) );
	}

	/**
	 * A layout meta follows its field: when an earlier filter removed `blocks`, the copy has neither.
	 *
	 * @spec ACF-15
	 * @group coexistence
	 * @group scf
	 */
	public function test_a_layout_meta_follows_its_field_past_earlier_filters(): void {
		$this->site();
		$this->boot_acf();
		$this->assert_acf_booted();
		$s = $this->source_with_layout_meta();

		$remove = static fn( $keys ) => array_values( array_diff( (array) $keys, array( 'blocks' ) ) );
		add_filter( 'pll_copy_post_metas', $remove, 99 );
		$t      = $this->copy_to_new( $s );
		remove_filter( 'pll_copy_post_metas', $remove, 99 );

		$this->assertSame( array(), $this->rows( $t, 'blocks' ) );
		$this->assertSame( array(), $this->rows( $t, '_blocks_layout_meta' ) );

		// Control: without that callback, the copy has both.
		$t2 = $this->copy_to_new( $s );
		$this->assertCount( 1, $this->rows( $t2, 'blocks' ) );
		$this->assertSame( array( maybe_serialize( self::LAYOUT_META ) ), $this->rows( $t2, '_blocks_layout_meta' ) );
	}
}
