<?php
/**
 * Tests options pages in the ACF module (docs/specs/acf-gallery-clone-options.md, ACF-19 to ACF-24).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Dependency;
use CompanionForPolylang\Plugin;
use CompanionForPolylang\Tests\Fixtures\AcfCloneOptionsSite;
use CompanionForPolylang\Tests\Fixtures\AcfSite;
use WP_UnitTestCase;

/**
 * A save of the options page `site` runs the handler of SCF or ACF PRO,
 * `acf_admin_options_page::admin_load()`, with a valid `options` nonce, as the form posts it; its
 * redirect is caught. A read is `get_field( …, 'option' )` with Polylang's current language set.
 * Every test needs Secure Custom Fields (`@group scf`). Since docs/specs/acf-option-values.md, ACF-20
 * to ACF-24 hold with the ACF module's `option_values` setting `'language'`, so every boot here sets it.
 */
class AcfOptionsPageTest extends WP_UnitTestCase {

	use AcfSite;
	use AcfCloneOptionsSite;

	/**
	 * Languages, an administrator, the options page and its field group, and the fixture objects.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_acf_site();
		$this->login();
		$this->register_clone_options_groups();
		$this->make_objects();
	}

	/**
	 * Restores Polylang, the current language and the request.
	 */
	public function tear_down(): void {
		$this->restore_language();
		$_POST    = array();
		$_REQUEST = array();
		unset( $GLOBALS['plugin_page'] );
		$this->tear_down_acf_site();
		parent::tear_down();
	}

	/**
	 * The fr save of ACF-20: `footer_img` A_fr and `footer_text` Bonjour, admin language fr.
	 */
	private function save_fr(): void {
		$this->set_language( 'fr' );
		$this->assertSame(
			'saved',
			$this->submit_site(
				array(
					'field_footer_img'  => $this->ids['A_fr'],
					'field_footer_text' => 'Bonjour',
				)
			)
		);
	}

	/**
	 * The en save: `footer_img` A and `footer_text` Hello, admin language en.
	 */
	private function save_en(): void {
		$this->set_language( 'en' );
		$this->assertSame(
			'saved',
			$this->submit_site(
				array(
					'field_footer_img'  => $this->ids['A'],
					'field_footer_text' => 'Hello',
				)
			)
		);
	}

	/**
	 * A save in fr writes the `options_fr_` rows with their references; the default rows stay.
	 *
	 * @spec ACF-20
	 * @group scf
	 */
	public function test_a_fr_save_writes_the_fr_option_names(): void {
		$this->boot_acf( true, array(), self::per_language() );
		$this->assert_acf_booted();
		$this->save_en();

		$this->save_fr();

		$this->assertSame( (string) $this->ids['A_fr'], self::option_row( 'options_fr_footer_img' ) );
		$this->assertSame( 'field_footer_img', self::option_row( '_options_fr_footer_img' ) );
		$this->assertSame( 'Bonjour', self::option_row( 'options_fr_footer_text' ) );
		$this->assertSame( 'field_footer_text', self::option_row( '_options_fr_footer_text' ) );
		$this->assertSame( 'Hello', self::option_row( 'options_footer_text' ), 'The default language\'s value is unchanged.' );
		$this->assertSame( (string) $this->ids['A'], self::option_row( 'options_footer_img' ) );
	}

	/**
	 * Control of ACF-20: with the module off, the fr save writes the default names and nothing for fr.
	 * Switched on, the same save writes the fr names.
	 *
	 * @spec ACF-20
	 * @group scf
	 */
	public function test_with_the_module_off_a_fr_save_writes_the_default_names(): void {
		self::with_hooks_restored(
			function () {
				$this->boot_acf( false );
				$this->assert_acf_registered_not_booted();
				$this->save_fr();
			}
		);
		$this->assertSame( 'Bonjour', self::option_row( 'options_footer_text' ) );
		$this->assertSame( array(), self::option_names( 'options_fr_' ) );

		$this->boot_acf( true, array(), self::per_language() );
		$this->assert_acf_booted();
		$this->set_language( 'fr' );
		$this->assertSame( 'saved', $this->submit_site( array( 'field_footer_text' => 'Salut' ) ) );
		$this->assertSame( 'Salut', self::option_row( 'options_fr_footer_text' ), 'Control: switched on, the fr save writes the fr name.' );
		$this->assertSame( 'Bonjour', self::option_row( 'options_footer_text' ), 'Control: switched on, the default name is unchanged.' );
	}

	/**
	 * A fr read falls back to the default values until fr is saved, then reads the fr values; an empty
	 * fr value is a value. The en read keeps the en values throughout.
	 *
	 * @spec ACF-21
	 * @group scf
	 */
	public function test_a_fr_read_falls_back_until_fr_is_saved(): void {
		$this->boot_acf( true, array(), self::per_language() );
		$this->assert_acf_booted();
		$this->save_en();

		$this->set_language( 'fr' );
		$this->assertSame( 'Hello', get_field( 'footer_text', 'option' ), 'Before any fr save, the fr read falls back to en.' );
		$this->assertSame( $this->ids['A'], get_field( 'footer_img', 'option' ) );

		$this->save_fr();
		$this->set_language( 'fr' );
		$this->assertSame( 'Bonjour', get_field( 'footer_text', 'option' ) );
		$this->assertSame( $this->ids['A_fr'], get_field( 'footer_img', 'option' ) );
		$this->set_language( 'en' );
		$this->assertSame( 'Hello', get_field( 'footer_text', 'option' ), 'The en read keeps the en value.' );
		$this->assertSame( $this->ids['A'], get_field( 'footer_img', 'option' ) );

		$this->set_language( 'fr' );
		$this->assertSame( 'saved', $this->submit_site( array( 'field_footer_text' => '' ) ) );
		$this->set_language( 'fr' );
		$this->assertSame( '', get_field( 'footer_text', 'option' ), 'An empty fr value does not fall back.' );
		$this->set_language( 'en' );
		$this->assertSame( 'Hello', get_field( 'footer_text', 'option' ), 'The fr empty value did not reach en.' );
	}

	/**
	 * Control of ACF-21: with the module off, a fr read returns the default values. Switched on, after
	 * a fr save, it returns the fr value.
	 *
	 * @spec ACF-21
	 * @group scf
	 */
	public function test_with_the_module_off_a_fr_read_returns_the_default_values(): void {
		$this->save_site(
			array(
				'field_footer_img'  => $this->ids['A'],
				'field_footer_text' => 'Hello',
			)
		);
		self::with_hooks_restored(
			function () {
				$this->boot_acf( false );
				$this->assert_acf_registered_not_booted();
				$this->set_language( 'fr' );
				$this->assertSame( 'Hello', get_field( 'footer_text', 'option' ) );
				$this->assertSame( $this->ids['A'], get_field( 'footer_img', 'option' ) );
			}
		);

		$this->boot_acf( true, array(), self::per_language() );
		$this->assert_acf_booted();
		$this->save_fr();
		$this->set_language( 'en' );
		$this->assertSame( 'Hello', get_field( 'footer_text', 'option' ), 'Control: switched on, the fr save left en as it was.' );
	}

	/**
	 * A language named in the request (`lang`, `acf_lang`) is ignored: the save goes to the admin
	 * language fr. `ne` is a site language, so writing to it would be a real mistake.
	 *
	 * @spec ACF-22
	 * @group security
	 * @group scf
	 */
	public function test_a_language_named_in_the_request_is_ignored(): void {
		$this->boot_acf( true, array(), self::per_language() );
		$this->assert_acf_booted();
		$this->set_language( 'fr' );

		$this->assertSame(
			'saved',
			$this->submit_site(
				array( 'field_footer_text' => 'Bonjour' ),
				array(
					'lang'     => 'ne',
					'acf_lang' => 'ne',
				)
			)
		);

		$this->assertSame( 'Bonjour', self::option_row( 'options_fr_footer_text' ), 'Control: the save went to the admin language.' );
		$this->assertSame( array(), self::option_names( 'options_ne_' ) );
		$this->assertSame( array(), self::option_names( '_options_ne_' ) );
		$this->assertNull( self::option_row( 'options_footer_text' ) );
	}

	/**
	 * A user without the page's capability writes nothing: the fr value stays. Control: the
	 * administrator's fr save went to the fr name first.
	 *
	 * @spec ACF-22
	 * @group security
	 * @group scf
	 */
	public function test_a_user_without_the_capability_writes_nothing(): void {
		$this->boot_acf( true, array(), self::per_language() );
		$this->assert_acf_booted();
		$this->set_language( 'fr' );
		$this->assertSame( 'saved', $this->submit_site( array( 'field_footer_text' => 'Bonjour' ) ) );
		$this->assertSame( 'Bonjour', self::option_row( 'options_fr_footer_text' ), 'Control: the administrator writes the fr name.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertFalse( current_user_can( 'manage_options' ), 'Fixture: an editor cannot manage options.' );

		$this->assertSame( 'denied', $this->submit_site( array( 'field_footer_text' => 'Pirate' ) ) );

		$this->assertSame( 'Bonjour', self::option_row( 'options_fr_footer_text' ) );
		$this->assertNull( self::option_row( 'options_footer_text' ) );
	}

	/**
	 * With "all languages" in the admin, the save goes to the default names and the options page shows
	 * a notice that names the default language. Control: the same save with admin language fr writes
	 * the fr name.
	 *
	 * @spec ACF-22
	 * @group security
	 * @group scf
	 */
	public function test_all_languages_saves_to_the_default_and_shows_a_notice(): void {
		$this->boot_acf( true, array(), self::per_language() );
		$this->assert_acf_booted();
		$this->set_language( 'fr' );
		$this->assertSame( 'saved', $this->submit_site( array( 'field_footer_text' => 'Bonjour' ) ) );
		$this->assertSame( 'Bonjour', self::option_row( 'options_fr_footer_text' ), 'Control: with admin language fr, the fr name is written.' );
		$default = PLL()->model->get_language( 'en' );
		$this->assertNotFalse( $default );

		$this->set_language( null );
		$this->assertSame( 'saved', $this->submit_site( array( 'field_footer_text' => 'Hello' ) ) );

		$this->assertSame( 'Hello', self::option_row( 'options_footer_text' ) );
		$this->assertSame( 'Bonjour', self::option_row( 'options_fr_footer_text' ) );

		$notices = $this->site_notices();
		$this->assertStringContainsString( 'notice', $notices );
		$this->assertStringContainsString( esc_html( $default->name ), $notices, 'The notice names the default language.' );
	}

	/**
	 * With Polylang Pro, the module does not boot and a fr save writes the default names. Control:
	 * without Pro, the same save writes the fr name.
	 *
	 * @spec ACF-19
	 * @group coexistence
	 * @group scf
	 */
	public function test_with_pro_options_stay_on_the_default_names(): void {
		self::with_hooks_restored(
			function () {
				$plugin = new Plugin();
				$this->assertArrayHasKey( 'acf', $plugin->registry()->all(), 'No module with id "acf" is registered.' );
				$booted = $plugin->registry()->boot( array( 'acf' => true ), Dependency::PRO_ACTIVE, $plugin->adapter() );
				$this->assertNotContains( 'acf', $booted );
				$this->save_fr();
			}
		);
		$this->assertSame( 'Bonjour', self::option_row( 'options_footer_text' ) );
		$this->assertSame( array(), self::option_names( 'options_fr_' ) );

		$this->boot_acf( true, array(), self::per_language() );
		$this->assert_acf_booted();
		$this->set_language( 'fr' );
		$this->assertSame( 'saved', $this->submit_site( array( 'field_footer_text' => 'Salut' ) ) );
		$this->assertSame( 'Salut', self::option_row( 'options_fr_footer_text' ), 'Control: without Pro, the fr name is written.' );
	}

	/**
	 * A save in the default language keeps ACF's own names. Control: a fr save writes the fr name.
	 *
	 * @spec ACF-23
	 * @group coexistence
	 * @group scf
	 */
	public function test_a_default_language_save_keeps_acfs_names(): void {
		$this->boot_acf( true, array(), self::per_language() );
		$this->assert_acf_booted();

		$this->save_en();

		$this->assertSame( 'Hello', self::option_row( 'options_footer_text' ) );
		$this->assertSame( 'field_footer_text', self::option_row( '_options_footer_text' ) );
		$this->assertSame( array(), self::option_names( 'options_fr_' ) );
		$this->assertSame( array(), self::option_names( 'options_en_' ) );

		$this->save_fr();
		$this->assertSame( 'Bonjour', self::option_row( 'options_fr_footer_text' ), 'Control: a fr save writes the fr name.' );
		$this->assertSame( 'Hello', self::option_row( 'options_footer_text' ) );
	}

	/**
	 * A request that reads no option and no clone field runs no query from the module; a fr request
	 * that reads two options resolves the language suffix once, so the second read runs no query from
	 * the module. Control: the fr reads return the fr values.
	 *
	 * @spec ACF-24
	 * @group performance
	 * @group scf
	 */
	public function test_option_reads_cost_no_extra_queries(): void {
		$this->register_field_group();
		$s = $this->make_source();
		$this->boot_acf( true, self::others_off(), self::per_language() );
		$this->assert_acf_booted();
		$this->save_en();
		$this->save_fr();

		$this->set_language( 'fr' );
		$plain = $this->attributed_queries(
			function () use ( $s ) {
				$this->go_to( (string) get_permalink( $s ) );
				get_field( 'hero', $s );
				get_the_title( $s );
			}
		);
		$this->assertNotSame( array(), $plain, 'Control: the query recorder sees the request.' );
		$this->assertSame( array(), $this->from_companion( $plain ), 'A request that reads no option: queries from Companion.' );

		$this->assertSame( 'Bonjour', self::option_row( 'options_fr_footer_text' ), 'Control: the fr save wrote the fr name.' );
		$this->set_language( 'fr' );
		$values = array();
		$first  = $this->attributed_queries(
			static function () use ( &$values ) {
				$values[] = get_field( 'footer_text', 'option' );
			}
		);
		$second = $this->attributed_queries(
			static function () use ( &$values ) {
				$values[] = get_field( 'footer_img', 'option' );
			}
		);

		$this->assertSame( array( 'Bonjour', $this->ids['A_fr'] ), $values, 'Control: the fr reads return the fr values.' );
		$this->assertLessThanOrEqual( 1, count( $this->from_companion( $first ) ), 'The first read resolves the suffix at most once.' );
		$this->assertSame( array(), $this->from_companion( $second ), 'The second read reuses the resolved suffix.' );
	}
}
