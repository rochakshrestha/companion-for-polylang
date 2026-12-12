<?php
/**
 * Tests the references and IDs the ACF module adds to Polylang's copy to a new translation
 * (docs/specs/acf.md, ACF-01 to ACF-03).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Tests\Fixtures\AcfSite;
use WP_Post;
use WP_UnitTestCase;

/**
 * Every test needs Secure Custom Fields (`@group scf`). Each boots the module and first asserts that it
 * booted (or, for the module-off control, that it exists and did not boot), which makes the test red on
 * a base without the module.
 */
class AcfCopyTest extends WP_UnitTestCase {

	use AcfSite;

	/**
	 * Languages, Polylang's sync objects, an administrator, the field group and the fixture objects.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_acf_site();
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
	 * @spec ACF-01
	 * @group scf
	 * @group pending
	 */
	public function test_copy_adds_every_reference_and_get_field_formats_the_values(): void {
		$this->boot_acf();
		$this->assert_acf_booted();
		$s = $this->make_source();

		$t = $this->copy_to_new( $s );

		foreach ( self::value_keys() as $key ) {
			$this->assertSame( array( get_post_meta( $s, '_' . $key, true ) ), $this->rows( $t, '_' . $key ), 'Reference of ' . $key );
		}

		$hero = get_field( 'hero', $t );
		$this->assertIsArray( $hero );
		$this->assertSame( $this->ids['A_fr'], $hero['ID'] );

		$rows = get_field( 'rows', $t );
		$this->assertIsArray( $rows );
		$this->assertCount( 1, $rows );

		$blocks = get_field( 'blocks', $t );
		$this->assertIsArray( $blocks );
		$this->assertSame( array( 'media', 'quote' ), array_column( $blocks, 'acf_fc_layout' ) );
		$this->assertIsArray( $blocks[0]['media_more'] );
		$this->assertCount( 1, $blocks[0]['media_more'] );

		$related = get_field( 'related', $t );
		$this->assertIsArray( $related );
		$this->assertCount( 1, $related );
		$this->assertInstanceOf( WP_Post::class, $related[0] );
	}

	/**
	 * Control of ACF-01: with the module off, Polylang's copy leaves the translation without references.
	 *
	 * @spec ACF-01
	 * @group scf
	 * @group pending
	 */
	public function test_with_the_module_off_the_copy_has_no_reference(): void {
		$this->boot_acf( false );
		$this->assert_acf_registered_not_booted();
		$s = $this->make_source();

		$t = $this->copy_to_new( $s );

		$this->assertSame( array(), $this->rows( $t, '_hero' ) );
		$this->assertSame( (string) $this->ids['A'], get_field( 'hero', $t ) );
		$this->assertSame( '1', get_field( 'rows', $t ) );
	}

	/**
	 * @spec ACF-02
	 * @group scf
	 * @group pending
	 */
	public function test_copy_maps_relational_ids_and_keeps_every_value_shape(): void {
		$this->boot_acf();
		$this->assert_acf_booted();
		$ids = $this->ids;
		$s   = $this->make_source();

		$t = $this->copy_to_new( $s );

		$expected = array(
			'hero'                            => (string) $ids['A_fr'],
			'doc'                             => (string) $ids['A_fr'],
			'pics'                            => array( (string) $ids['A_fr'] ),
			'related'                         => array( (string) $ids['R_fr'] ),
			'featured'                        => (string) $ids['R_fr'],
			'target'                          => (string) $ids['R_fr'],
			'box_box_post'                    => (string) $ids['R_fr'],
			'topics'                          => array( $ids['C_fr'] ),
			'rows_0_row_img'                  => (string) $ids['A_fr'],
			'blocks_0_media_img'              => (string) $ids['A_fr'],
			'blocks_0_media_more_0_more_post' => (string) $ids['R_fr'],
			'subtitle'                        => 'Hello',
			'blocks_1_quote_text'             => 'Hi',
			// A text field of the quote layout: not mapped although A has a translation.
			'blocks_1_media_img'              => (string) $ids['A'],
			'rows'                            => '1',
			'blocks_0_media_more'             => '1',
			'blocks'                          => array( 'media', 'quote' ),
		);
		foreach ( $expected as $key => $value ) {
			$this->assertSame( $value, $this->stored( $t, $key ), 'Value of ' . $key );
		}
		$this->assertSame( array( $ids['C'] ), $this->stored( $s, 'topics' ), 'Fixture: topics holds an integer on the source.' );
	}

	/**
	 * Copied to ne, where no object has a translation, every ID keeps its source value.
	 *
	 * @spec ACF-02
	 * @group scf
	 * @group pending
	 */
	public function test_copy_to_a_language_without_translations_keeps_the_source_ids(): void {
		$this->boot_acf();
		$this->assert_acf_booted();
		$ids = $this->ids;
		$s   = $this->make_source();

		$t = $this->copy_to_new( $s, 'ne' );

		$this->assertSame( array( 'field_hero' ), $this->rows( $t, '_hero' ), 'Control: the references are copied to ne.' );
		$this->assertSame( (string) $ids['A'], $this->stored( $t, 'hero' ) );
		$this->assertSame( array( (string) $ids['A'] ), $this->stored( $t, 'pics' ) );
		$this->assertSame( array( (string) $ids['R'] ), $this->stored( $t, 'related' ) );
		$this->assertSame( (string) $ids['R'], $this->stored( $t, 'featured' ) );
		$this->assertSame( array( $ids['C'] ), $this->stored( $t, 'topics' ) );
		$this->assertSame( (string) $ids['A'], $this->stored( $t, 'rows_0_row_img' ) );
	}

	/**
	 * Values of the page_link field `target`: each case is the stored value on the source, then the
	 * value expected on the fr copy. `R` and `R_fr` stand for those posts' IDs.
	 *
	 * @return array<string, array{0: mixed, 1: mixed}>
	 */
	public static function page_link_values(): array {
		return array(
			'URL'                       => array( 'https://example.test/fr/', 'https://example.test/fr/' ),
			'non-numeric string'        => array( 'archive', 'archive' ),
			'list of an ID and a URL'   => array( array( 'R', 'https://example.test/fr/' ), array( 'R_fr', 'https://example.test/fr/' ) ),
			'zero'                      => array( '0', '0' ),
			'empty string'              => array( '', '' ),
			'negative number'           => array( '-5', '-5' ),
			'ID of no object'           => array( '999999', '999999' ),
			'post of untranslated type' => array( 'LOG', 'LOG' ),
		);
	}

	/**
	 * @dataProvider page_link_values
	 * @spec ACF-03
	 * @group scf
	 * @group pending
	 *
	 * @param mixed $stored   Value on the source.
	 * @param mixed $expected Value expected on the copy.
	 */
	public function test_page_link_urls_and_invalid_ids_are_copied_unchanged( $stored, $expected ): void {
		$this->boot_acf();
		$this->assert_acf_booted();
		$log = self::factory()->post->create(
			array(
				'post_type'   => self::$untranslated_type,
				'post_status' => 'publish',
			)
		);
		$map = array(
			'R'    => (string) $this->ids['R'],
			'R_fr' => (string) $this->ids['R_fr'],
			'LOG'  => (string) $log,
		);
		$sub = static fn( $v ) => is_array( $v ) ? array_map( static fn( $i ) => $map[ $i ] ?? $i, $v ) : ( $map[ $v ] ?? $v );

		$s = $this->make_post( 'en', array( 'post_status' => 'publish' ) );
		update_post_meta( $s, 'target', $sub( $stored ) );
		update_post_meta( $s, '_target', 'field_target' );
		update_post_meta( $s, 'featured', (string) $this->ids['R'] );
		update_post_meta( $s, '_featured', 'field_featured' );

		$t = $this->copy_to_new( $s );

		$this->assertSame( (string) $this->ids['R_fr'], $this->stored( $t, 'featured' ), 'Control: an ID in the same copy is mapped.' );
		$this->assertSame( $sub( $expected ), $this->stored( $t, 'target' ) );
	}
}
