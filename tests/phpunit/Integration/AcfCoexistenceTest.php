<?php
/**
 * Tests how the ACF module coexists with other filters, the SYNC module, Polylang Pro and a site
 * without ACF (docs/specs/acf.md, ACF-05 to ACF-07).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Tests\Fixtures\AcfSite;
use WP_UnitTestCase;

/**
 * Tests marked `@group scf` need Secure Custom Fields. The ACF-06 default test and the ACF-07 test run in
 * the default pass, where no ACF plugin is loaded.
 */
class AcfCoexistenceTest extends WP_UnitTestCase {

	use AcfSite;

	/**
	 * Languages and Polylang's sync objects, as an administrator.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_acf_site();
		$this->login();
	}

	/**
	 * Restores Polylang.
	 */
	public function tear_down(): void {
		$this->tear_down_acf_site();
		parent::tear_down();
	}

	/**
	 * A key another filter removed before priority 200 gets no reference.
	 *
	 * @spec ACF-05
	 * @group coexistence
	 * @group scf
	 * @group pending
	 */
	public function test_a_key_removed_by_an_earlier_filter_gets_no_reference(): void {
		$this->register_field_group();
		$this->make_objects();
		$this->boot_acf();
		$this->assert_acf_booted();
		$s = $this->make_source();

		$remove = static fn( $keys ) => array_values( array_diff( (array) $keys, array( 'subtitle' ) ) );
		add_filter( 'pll_copy_post_metas', $remove, 99 );
		$t      = $this->copy_to_new( $s );
		remove_filter( 'pll_copy_post_metas', $remove, 99 );

		$this->assertSame( array(), $this->rows( $t, 'subtitle' ) );
		$this->assertSame( array(), $this->rows( $t, '_subtitle' ) );

		// Control: without that callback, the copy has both.
		$t2 = $this->copy_to_new( $s );
		$this->assertSame( array( 'Hello' ), $this->rows( $t2, 'subtitle' ) );
		$this->assertSame( array( 'field_subtitle' ), $this->rows( $t2, '_subtitle' ) );
	}

	/**
	 * Other protected meta is still not copied, and other public meta is copied unchanged even when it
	 * looks like an ID.
	 *
	 * @spec ACF-05
	 * @group coexistence
	 * @group scf
	 * @group pending
	 */
	public function test_other_meta_is_left_to_polylang(): void {
		$this->register_field_group();
		$ids = $this->make_objects();
		$this->boot_acf();
		$this->assert_acf_booted();
		$s = $this->make_source();
		update_post_meta( $s, '_note', 'abc' );
		update_post_meta( $s, 'price', (string) $ids['R'] );

		$t = $this->copy_to_new( $s );

		$this->assertSame( (string) $ids['R_fr'], $this->stored( $t, 'featured' ), 'Control: an ACF ID in the same copy is mapped.' );
		$this->assertSame( array(), $this->rows( $t, '_note' ) );
		$this->assertSame( array( (string) $ids['R'] ), $this->rows( $t, 'price' ) );
	}

	/**
	 * The module is off unless switched on, and it overlaps Polylang Pro (so it does not boot while
	 * `POLYLANG_PRO` is defined, CORE-04).
	 *
	 * @spec ACF-06
	 * @group coexistence
	 * @group pending
	 */
	public function test_off_by_default_and_overlaps_pro(): void {
		delete_option( \CompanionForPolylang\Options::OPTION_NAME );
		$plugin = new \CompanionForPolylang\Plugin();
		$plugin->boot();

		$this->assertArrayHasKey( 'acf', $plugin->registry()->all(), 'No module with id "acf" is registered.' );
		$this->assertNotContains( 'acf', $plugin->registry()->booted() );
		$this->assertTrue( $plugin->registry()->all()['acf']->overlaps_pro() );
	}

	/**
	 * With the module off, the copy is exactly Polylang's own: every public meta of S, unchanged, and
	 * nothing else. Control: with the module on, `_hero` is on the copy.
	 *
	 * @spec ACF-06
	 * @group coexistence
	 * @group scf
	 * @group pending
	 */
	public function test_with_the_module_off_the_copy_is_polylangs_own(): void {
		$this->register_field_group();
		$this->make_objects();
		$this->boot_acf( false );
		$this->assert_acf_registered_not_booted();
		$s = $this->make_source();

		$t = $this->copy_to_new( $s );

		$expected = array();
		foreach ( get_post_meta( $s ) as $key => $values ) {
			if ( ! is_protected_meta( $key, 'post' ) ) {
				$expected[ $key ] = $values;
			}
		}
		$actual = get_post_meta( $t );
		ksort( $expected );
		ksort( $actual );
		$this->assertSame( $expected, $actual );

		$this->boot_acf();
		$this->assert_acf_booted();
		$t2 = $this->copy_to_new( $s );
		$this->assertSame( array( 'field_hero' ), $this->rows( $t2, '_hero' ), 'Control: with the module on, the reference is copied.' );
	}

	/**
	 * Without ACF or SCF, the module attaches nothing to Polylang's meta filters and a copy raises no
	 * notice, while its core block mapping (ACF-10) still works. Runs in the default pass, where no ACF
	 * plugin is loaded; `@group no-scf` keeps it out of any pass that loads SCF (bin/benchmark).
	 *
	 * @spec ACF-07
	 * @group coexistence
	 * @group no-scf
	 * @group pending
	 */
	public function test_without_acf_only_the_core_block_mapping_is_active(): void {
		$before = array( self::companion_callbacks( 'pll_copy_post_metas' ), self::companion_callbacks( 'pll_translate_post_meta' ) );
		$this->boot_acf( true, self::others_off() );
		$this->assert_acf_booted();
		$this->assertFalse( function_exists( 'acf_get_field' ), 'Fixture: this test runs without any ACF plugin (default pass).' );
		$after = array( self::companion_callbacks( 'pll_copy_post_metas' ), self::companion_callbacks( 'pll_translate_post_meta' ) );
		$this->assertSame( $before, $after, 'Callbacks the module added to pll_copy_post_metas and pll_translate_post_meta.' );

		$c    = self::factory()->category->create( array( 'name' => 'C' ) );
		$c_fr = self::factory()->category->create( array( 'name' => 'C fr' ) );
		pll_set_term_language( $c, 'en' );
		pll_set_term_language( $c_fr, 'fr' );
		pll_save_term_translations(
			array(
				'en' => $c,
				'fr' => $c_fr,
			)
		);
		$a = $this->make_attachment( 'en' );

		$s = $this->make_post( 'en', array( 'post_status' => 'publish' ) );
		update_post_meta( $s, 'hero', (string) $a );
		update_post_meta( $s, '_hero', 'field_hero' );
		$t = $this->copy_to_new( $s );
		$this->assertSame( array( (string) $a ), $this->rows( $t, 'hero' ) );
		$this->assertSame( array(), $this->rows( $t, '_hero' ) );

		// Control: the core block mapping of ACF-10 works without ACF.
		$content = '<!-- wp:query {"queryId":1,"query":{"perPage":3,"postType":"post","taxQuery":{"category":[' . $c . ']}}} -->' . "\n"
			. '<div class="wp-block-query"></div>' . "\n" . '<!-- /wp:query -->';
		$mapped  = apply_filters( 'cfpll_duplicate_field', $content, 'post_content', $s, $t, 'fr' );
		$this->assertSame( str_replace( '[' . $c . ']', '[' . $c_fr . ']', $content ), $mapped );
	}

	/**
	 * Control of ACF-07: with SCF loaded, the module attaches its callbacks to both filters.
	 *
	 * @spec ACF-07
	 * @group coexistence
	 * @group scf
	 * @group pending
	 */
	public function test_with_scf_the_meta_callbacks_are_attached(): void {
		$this->assertTrue( function_exists( 'acf_get_field' ), 'Fixture: SCF is loaded in this pass.' );
		$before = array( self::companion_callbacks( 'pll_copy_post_metas' ), self::companion_callbacks( 'pll_translate_post_meta' ) );
		$this->boot_acf( true, self::others_off() );
		$this->assert_acf_booted();

		$this->assertGreaterThan( $before[0], self::companion_callbacks( 'pll_copy_post_metas' ) );
		$this->assertGreaterThan( $before[1], self::companion_callbacks( 'pll_translate_post_meta' ) );
	}
}
