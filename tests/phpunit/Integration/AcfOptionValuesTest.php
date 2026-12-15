<?php
/**
 * Tests the ACF module's `option_values` setting on options pages (docs/specs/acf-option-values.md,
 * ACF-38, ACF-39 and ACF-41 to ACF-44).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Options;
use CompanionForPolylang\Tests\Fixtures\AcfCloneOptionsSite;
use CompanionForPolylang\Tests\Fixtures\AcfSite;
use WP_UnitTestCase;

/**
 * Saves go through SCF's own options page handler and reads through `get_field( …, 'option' )`, as in
 * AcfOptionsPageTest. A boot of the module does not undo an earlier boot's hooks, so a test that boots
 * twice runs the first boot inside with_hooks_restored(). Every test needs Secure Custom Fields
 * (`@group scf`).
 */
class AcfOptionValuesTest extends WP_UnitTestCase {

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
		unset( $GLOBALS['plugin_page'], $_GET['tab'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- resets the simulated request.
		$this->tear_down_acf_site();
		parent::tear_down();
	}

	/**
	 * Saves `site` with the admin language set.
	 *
	 * @param string|null          $lang   Admin language, or null for "all languages".
	 * @param array<string, mixed> $values Field key => value.
	 */
	private function save_in( ?string $lang, array $values ): void {
		$this->set_language( $lang );
		$this->assertSame( 'saved', $this->submit_site( $values ), 'Fixture: SCF saved the options page.' );
	}

	/**
	 * `footer_text` as a front-end request in a language reads it.
	 *
	 * @param string $lang Language slug.
	 * @return mixed
	 */
	private function read_in( string $lang ) {
		$this->set_language( $lang );
		return get_field( 'footer_text', 'option' );
	}

	/**
	 * Writes the en values (`Hello`) and the fr values (`Bonjour`) with per-language values, as 1.4.0 did,
	 * and puts the hooks back.
	 */
	private function save_per_language_rows(): void {
		self::with_hooks_restored(
			function () {
				$this->boot_acf( true, array(), self::per_language() );
				$this->assert_acf_booted();
				$this->save_in(
					'en',
					array(
						'field_footer_img'  => $this->ids['A'],
						'field_footer_text' => 'Hello',
					)
				);
				$this->save_in(
					'fr',
					array(
						'field_footer_img'  => $this->ids['A_fr'],
						'field_footer_text' => 'Bonjour',
					)
				);
			}
		);
		$this->assertSame( 'Bonjour', self::option_row( 'options_fr_footer_text' ), 'Fixture: the per-language save wrote the fr row.' );
		$this->assertSame( 'field_footer_text', self::option_row( '_options_fr_footer_text' ), 'Fixture: the fr row has its reference.' );
		$this->assertSame( 'Hello', self::option_row( 'options_footer_text' ), 'Fixture: the en row.' );
	}

	/**
	 * With the default settings, and with settings stored as 1.4.0 stored them (only `text_sync`), a fr
	 * save writes the default names and every language reads the same value. Control: per-language
	 * values write the fr row.
	 *
	 * @spec ACF-38
	 * @group scf
	 */
	public function test_by_default_an_options_page_has_one_set_of_values(): void {
		self::with_hooks_restored(
			function () {
				$this->boot_acf( true, array(), array( 'acf' => array( 'text_sync' => 'polylang' ) ) );
				$this->assert_acf_booted();
				$module = $this->acf_plugin->registry()->all()['acf'];
				$this->assertInstanceOf( \CompanionForPolylang\Modules\HasSettings::class, $module );
				$this->assertSame( 'shared', Options::module_settings( $module )['option_values'] ?? null, 'Settings stored by 1.4.0 read as shared.' );

				$this->save_in(
					'fr',
					array(
						'field_footer_img'  => $this->ids['A_fr'],
						'field_footer_text' => 'Bonjour',
					)
				);

				$this->assertSame( 'Bonjour', self::option_row( 'options_footer_text' ) );
				$this->assertSame( 'field_footer_text', self::option_row( '_options_footer_text' ) );
				$this->assertSame( (string) $this->ids['A_fr'], self::option_row( 'options_footer_img' ) );
				$this->assertSame( 'field_footer_img', self::option_row( '_options_footer_img' ) );
				$this->assertSame( array(), self::option_names( 'options_fr_' ) );
				$this->assertSame( array(), self::option_names( '_options_fr_' ) );
				$this->assertSame( 'Bonjour', $this->read_in( 'fr' ) );
				$this->assertSame( 'Bonjour', $this->read_in( 'en' ), 'en reads the value saved with the admin language fr.' );
			}
		);

		$this->boot_acf( true, array(), self::per_language() );
		$this->assert_acf_booted();
		$this->save_in( 'fr', array( 'field_footer_text' => 'Salut' ) );
		$this->assertSame( 'Salut', self::option_row( 'options_fr_footer_text' ), 'Control: per-language values write the fr row.' );
		$this->assertSame( 'Bonjour', self::option_row( 'options_footer_text' ) );
	}

	/**
	 * A new install (no stored settings at all) also gets shared values.
	 *
	 * @spec ACF-38
	 * @group scf
	 */
	public function test_without_stored_settings_values_are_shared(): void {
		$this->boot_acf();
		$this->assert_acf_booted();

		$this->save_in( 'fr', array( 'field_footer_text' => 'Bonjour' ) );

		$this->assertSame( 'Bonjour', self::option_row( 'options_footer_text' ) );
		$this->assertSame( array(), self::option_names( 'options_fr_' ) );
		$this->assertSame( 'Bonjour', $this->read_in( 'en' ) );
	}

	/**
	 * Rows saved per language are ignored while values are shared, survive a shared save, and are read
	 * again once the site goes back to per-language values.
	 *
	 * @spec ACF-39
	 * @group scf
	 */
	public function test_per_language_rows_are_kept_and_ignored_while_shared(): void {
		$this->save_per_language_rows();

		self::with_hooks_restored(
			function () {
				$this->boot_acf( true, array(), self::option_values( 'shared' ) );
				$this->assert_acf_booted();

				$this->assertSame( 'Hello', $this->read_in( 'fr' ), 'While shared, fr reads the shared value.' );

				$this->save_in( 'fr', array( 'field_footer_text' => 'Salut' ) );
				$this->assertSame( 'Salut', self::option_row( 'options_footer_text' ), 'A shared save with the admin language fr writes the shared row.' );
				$this->assertSame( 'Bonjour', self::option_row( 'options_fr_footer_text' ), 'The fr row is kept.' );
				$this->assertSame( 'field_footer_text', self::option_row( '_options_fr_footer_text' ), 'The fr reference is kept.' );
			}
		);

		$this->boot_acf( true, array(), self::per_language() );
		$this->assert_acf_booted();
		$this->assertSame( 'Bonjour', $this->read_in( 'fr' ), 'Back to per-language values, fr reads its own row again.' );
		$this->assertSame( 'Salut', $this->read_in( 'en' ) );
	}

	/**
	 * While values are shared, the ACF tab names the languages whose per-language rows are ignored, and
	 * only those: a default-language field whose name starts with a slug, or a name that matches only
	 * through a `LIKE` wildcard, does not count. No row, or per-language values: no such notice.
	 *
	 * @spec ACF-41
	 * @group scf
	 */
	public function test_the_acf_tab_names_languages_whose_rows_are_ignored(): void {
		$this->save_per_language_rows();
		// Not ne rows: the reference names a field whose name is not the rest of the row name, and a
		// row that matches `_options_ne_` only where `_` is a wildcard.
		update_option( '_options_ne_title', 'field_footer_text', false );
		update_option( '_options-ne-footer_text', 'field_footer_text', false );
		$fr = $this->language_name( 'fr' );
		$ne = $this->language_name( 'ne' );

		self::with_hooks_restored(
			function () use ( $fr, $ne ) {
				$this->boot_acf( true, array(), self::option_values( 'shared' ) );
				$this->assert_acf_booted();

				$tab = $this->acf_tab_view();
				$this->assertStringContainsString( 'cfpll_settings[acf]', $tab, 'Fixture: the ACF tab was rendered.' );
				$this->assertStringContainsString( $fr, $tab, 'The tab names Français, whose rows are ignored.' );
				$this->assertStringNotContainsString( $ne, $tab, 'No ne row counts: the tab does not name ne.' );

				self::delete_language_rows( 'fr' );
				$this->assertStringNotContainsString( $fr, $this->acf_tab_view(), 'With no fr row, the tab does not name Français.' );
			}
		);

		update_option( '_options_fr_footer_text', 'field_footer_text', false );
		update_option( 'options_fr_footer_text', 'Bonjour', false );
		$this->boot_acf( true, array(), self::per_language() );
		$this->assert_acf_booted();
		$this->assertStringNotContainsString( $fr, $this->acf_tab_view(), 'With per-language values, the rows are used: no notice.' );
	}

	/**
	 * While values are shared, the options page opened in fr says that fr's own values are not used.
	 * In en, and in ne (no row), it does not.
	 *
	 * @spec ACF-41
	 * @group scf
	 */
	public function test_the_options_page_says_its_language_rows_are_ignored(): void {
		$this->save_per_language_rows();
		$fr = $this->language_name( 'fr' );

		$this->boot_acf( true, array(), self::option_values( 'shared' ) );
		$this->assert_acf_booted();

		$this->set_language( 'fr' );
		$notices = $this->site_notices();
		$this->assertStringContainsString( 'notice', $notices );
		$this->assertStringContainsString( $fr, $notices, 'In fr, the page names Français.' );

		$this->set_language( 'en' );
		$this->assertStringNotContainsString( $fr, $this->site_notices(), 'In en, no notice about fr.' );
		$this->set_language( 'ne' );
		$this->assertStringNotContainsString( $fr, $this->site_notices(), 'In ne, which has no row, no notice about fr.' );
	}

	/**
	 * With per-language values, the options page opened in fr says its values are saved for Français only
	 * and names the default language whose values show until then; before and after a save. Not in en,
	 * and not in fr when values are shared.
	 *
	 * @spec ACF-42
	 * @group scf
	 */
	public function test_per_language_options_page_says_where_values_are_saved(): void {
		$fr = $this->language_name( 'fr' );
		$en = $this->language_name( 'en' );

		self::with_hooks_restored(
			function () use ( $fr, $en ) {
				$this->boot_acf( true, array(), self::per_language() );
				$this->assert_acf_booted();

				$this->set_language( 'fr' );
				$before = $this->site_notices();
				$this->assertStringContainsString( 'notice', $before );
				$this->assertStringContainsString( $fr, $before, 'Before any save, the notice names Français.' );
				$this->assertStringContainsString( $en, $before, 'It names the default language.' );

				$this->save_in( 'fr', array( 'field_footer_text' => 'Bonjour' ) );
				$this->set_language( 'fr' );
				$after = $this->site_notices();
				$this->assertStringContainsString( $fr, $after, 'After a save, the notice is still shown.' );
				$this->assertStringContainsString( $en, $after );

				$this->set_language( 'en' );
				$this->assertStringNotContainsString( $fr, $this->site_notices(), 'In the default language, no such notice.' );
			}
		);

		self::delete_language_rows( 'fr' );
		$this->boot_acf( true, array(), self::option_values( 'shared' ) );
		$this->assert_acf_booted();
		$this->set_language( 'fr' );
		$this->assertStringNotContainsString( $fr, $this->site_notices(), 'With shared values and no fr row, no notice names Français.' );
	}

	/**
	 * With shared values, the module adds no options callback and no options-page notice, and its post
	 * features stay. Control: with per-language values, the `acf/decode_post_id` callback is added.
	 *
	 * @spec ACF-43
	 * @group coexistence
	 * @group scf
	 */
	public function test_shared_values_leave_options_to_acf(): void {
		$en = $this->language_name( 'en' );

		self::with_hooks_restored(
			function () use ( $en ) {
				$this->boot_acf( true, self::others_off(), self::option_values( 'shared', array( 'text_sync' => 'keep' ) ) );
				$this->assert_acf_booted();

				$this->assertSame( 0, self::companion_callbacks( 'acf/decode_post_id' ), 'No options post ID mapping.' );
				$this->assertSame( 0, self::companion_callbacks( 'acf/load_value' ), 'No options fallback.' );
				$this->assertGreaterThan( 0, self::companion_callbacks( 'pll_copy_post_metas' ), 'The reference copy for posts (ACF-13) stays.' );
				$this->assertGreaterThan( 0, self::companion_callbacks( 'update_post_meta' ), 'text_sync keep (ACF-28) stays.' );

				$this->save_in( null, array( 'field_footer_text' => 'Hello' ) );
				$this->assertSame( 'Hello', self::option_row( 'options_footer_text' ) );
				$this->assertStringNotContainsString( $en, $this->site_notices(), 'No ACF-22 notice for "all languages".' );
				$this->set_language( 'fr' );
				$this->assertStringNotContainsString( $en, $this->site_notices(), 'No ACF-42 notice in fr.' );
			}
		);

		$this->boot_acf( true, self::others_off(), self::per_language() );
		$this->assert_acf_booted();
		$this->assertSame( 1, self::companion_callbacks( 'acf/decode_post_id' ), 'Control: per-language values add the mapping.' );
	}

	/**
	 * The check for ignored rows runs one query of its own on the ACF tab and at most one on the options
	 * page, and none on a front-end request or another admin page.
	 *
	 * @spec ACF-44
	 * @group performance
	 * @group scf
	 */
	public function test_the_row_check_runs_only_on_its_screens(): void {
		$this->register_field_group();
		$s = $this->make_source();
		$this->save_per_language_rows();
		$this->boot_acf( true, self::others_off(), self::option_values( 'shared' ) );
		$this->assert_acf_booted();

		$tab  = $this->attributed_queries(
			function () {
				$this->acf_tab_view();
			}
		);
		$like = array_values( array_filter( $this->from_companion( $tab ), static fn( string $q ): bool => false !== stripos( $q, 'LIKE' ) ) );
		$this->assertCount( 1, $like, 'Control: the ACF tab runs the row check once.' );

		$this->set_language( 'fr' );
		$page      = $this->attributed_queries(
			function () {
				$this->site_notices();
			}
		);
		$page_like = array_filter( $this->from_companion( $page ), static fn( string $q ): bool => false !== stripos( $q, 'LIKE' ) );
		$this->assertLessThanOrEqual( 1, count( $page_like ), 'The options page runs the check at most once.' );

		$this->set_language( 'fr' );
		$front = $this->attributed_queries(
			function () use ( $s ) {
				$this->go_to( (string) get_permalink( $s ) );
				get_field( 'hero', $s );
				get_field( 'footer_text', 'option' );
			}
		);
		$this->assertNotSame( array(), $front, 'Control: the query recorder sees the request.' );
		$this->assertSame( array(), $this->from_companion( $front ), 'A front-end request: no query from Companion.' );

		set_current_screen( 'dashboard' );
		$admin = $this->attributed_queries(
			static function () {
				do_action( 'admin_notices' );
			}
		);
		set_current_screen( 'front' );
		$this->assertSame( array(), $this->from_companion( $admin ), 'Another admin page: no query from Companion.' );
	}

	/**
	 * The language named in the ACF-42 notice is language data, so it is HTML-escaped when printed.
	 * The extra language exists only in this test.
	 *
	 * @spec ACF-42
	 * @group security
	 * @group scf
	 */
	public function test_per_language_notice_escapes_the_language_name(): void {
		$added = PLL()->model->add_language(
			array(
				'name'       => 'Français & "Co"',
				'slug'       => 'fc',
				'locale'     => 'fr_FR',
				'rtl'        => 0,
				'term_group' => 3,
				'flag'       => 'fr',
			)
		);
		$this->assertNotInstanceOf( \WP_Error::class, $added, 'Fixture: could not create the fc language.' );
		PLL()->model->clean_languages_cache();

		self::with_hooks_restored(
			function () {
				$this->boot_acf( true, array(), self::per_language() );
				$this->assert_acf_booted();

				$this->set_language( 'fc' );
				$notices = $this->site_notices();
				$this->assertStringContainsString( 'Français &amp; &quot;Co&quot;', $notices, 'The language name is escaped in the notice.' );
				$this->assertStringNotContainsString( '& "Co"', $notices, 'The raw language name is not printed.' );
			}
		);
	}

	/**
	 * With the ACF module off, its per-language options notice is not printed. Control: with the
	 * module on, the notice is printed in fr.
	 *
	 * @spec ACF-42
	 * @group coexistence
	 * @group scf
	 */
	public function test_per_language_notice_is_not_shown_with_the_module_off(): void {
		self::with_hooks_restored(
			function () {
				$this->boot_acf( true, array(), self::per_language() );
				$this->assert_acf_booted();

				$this->set_language( 'fr' );
				$this->assertStringContainsString( 'saved for', $this->site_notices(), 'Control: with the module on, the notice is printed.' );
			}
		);

		$this->boot_acf( false, array(), self::per_language() );
		$this->assert_acf_registered_not_booted();
		$this->set_language( 'fr' );
		$notices = $this->site_notices();
		$this->assertStringNotContainsString( 'saved for', $notices, 'With the module off, no per-language notice.' );
		$this->assertStringNotContainsString( $this->language_name( 'fr' ), $notices, 'With the module off, no notice names Français.' );
	}
}
