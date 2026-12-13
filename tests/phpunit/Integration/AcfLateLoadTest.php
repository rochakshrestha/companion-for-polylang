<?php
/**
 * Tests the ACF module when ACF is loaded after `pll_init`, as a theme's `functions.php` loads it
 * (docs/specs/acf-late-load.md, ACF-26).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Tests\Fixtures\AcfSite;
use WP_UnitTestCase;

/**
 * Runs in the default pass, where no ACF plugin is loaded at boot (`@group no-scf`), and in its own
 * process: it loads Secure Custom Fields part way through, which no later test in the process may see.
 */
class AcfLateLoadTest extends WP_UnitTestCase {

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
	 * The module boots with no ACF, then SCF is loaded and ACF's own `init` runs (which fires
	 * `acf/init`): a copy then keeps the reference and maps the image, as in ACF-01 and ACF-02.
	 *
	 * @spec ACF-26
	 * @group pending
	 * @group coexistence
	 * @group no-scf
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_acf_loaded_after_pll_init_still_gets_the_meta_callbacks(): void {
		$this->assertFalse( function_exists( 'acf_get_field' ), 'Fixture: no ACF plugin is loaded at boot (default pass).' );
		$before = array( self::companion_callbacks( 'pll_copy_post_metas' ), self::companion_callbacks( 'pll_translate_post_meta' ) );
		$this->boot_acf( true, self::others_off() );
		$this->assert_acf_booted();
		$this->assertSame(
			$before,
			array( self::companion_callbacks( 'pll_copy_post_metas' ), self::companion_callbacks( 'pll_translate_post_meta' ) ),
			'ACF-07 still holds: with no ACF yet, the module adds no meta callback.'
		);

		$scf = WP_PLUGIN_DIR . '/secure-custom-fields/secure-custom-fields.php';
		$this->assertFileExists( $scf, 'Fixture: Secure Custom Fields is mapped in (.wp-env.json).' );
		require_once $scf;
		acf()->init(); // What WordPress `init` (priority 5) runs for a theme's copy of ACF; it fires `acf/init`.
		$this->assertSame( 1, did_action( 'acf/init' ), 'Fixture: acf/init fired once.' );

		$this->register_field_group();
		$ids = $this->make_objects();
		$s   = $this->make_source();
		$t   = $this->copy_to_new( $s );

		$this->assertSame( array( 'field_hero' ), $this->rows( $t, '_hero' ), 'T has the reference of hero.' );
		$this->assertSame( (string) $ids['A_fr'], $this->stored( $t, 'hero' ), 'hero is mapped to the French attachment.' );
	}
}
