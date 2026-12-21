<?php
/**
 * Tests SLUG's settings, rewrite rule rebuilds and coexistence (docs/specs/slug.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Admin\Settings;
use CompanionForPolylang\Dependency;
use CompanionForPolylang\Modules\HasSettings;
use CompanionForPolylang\Modules\Registry;
use CompanionForPolylang\Options;
use CompanionForPolylang\Plugin;
use CompanionForPolylang\Tests\Fixtures\SlugSite;
use WP_UnitTestCase;

/**
 * The tab saves `cfpll_settings[_tab]` = `slug` plus `cfpll_settings[slug][bases][<type key>][<lang>]`
 * and `cfpll_settings[slug][x_default]`. A rejected base is reported with add_settings_error().
 * Rewrite rule rebuilds are counted on WordPress's `generate_rewrite_rules` action.
 */
class SlugSettingsTest extends WP_UnitTestCase {

	use SlugSite;

	/**
	 * Number of settings errors before the last save().
	 *
	 * @var int
	 */
	private int $errors_before = 0;

	/**
	 * Builds the fixture site.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->slug_set_up();
	}

	/**
	 * Clears the registered setting and request state.
	 */
	public function tear_down(): void {
		unset( $_GET['tab'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		unregister_setting( Settings::GROUP, Options::OPTION_NAME );
		$this->slug_tear_down();
		parent::tear_down();
	}

	/**
	 * Saves the option the way options.php does: update_option() runs the registered sanitize callback.
	 *
	 * @param array<string, mixed> $posted Posted `cfpll_settings` value.
	 * @return array<mixed> The stored option.
	 */
	private function save( array $posted ): array {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		( new Settings( new Plugin() ) )->register_setting();
		$this->errors_before = count( get_settings_errors() );
		update_option( Options::OPTION_NAME, $posted );
		$stored = get_option( Options::OPTION_NAME );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Saves the SLUG tab and returns the stored SLUG settings.
	 *
	 * @param array<string, mixed> $fields Posted `cfpll_settings[slug]` value.
	 * @return array<mixed>
	 */
	private function save_tab( array $fields ): array {
		$stored = $this->save(
			array(
				'_tab' => 'slug',
				'slug' => $fields,
			)
		);
		return isset( $stored['slug'] ) && is_array( $stored['slug'] ) ? $stored['slug'] : array();
	}

	/**
	 * Saves the Modules tab with the SLUG switch.
	 *
	 * @param bool $on SLUG switch.
	 */
	private function save_switch( bool $on ): void {
		$this->save(
			array(
				'_tab'    => 'modules',
				'modules' => array( 'slug' => $on ? '1' : '' ),
			)
		);
	}

	/**
	 * Settings errors (admin notices) added by the last save().
	 */
	private function new_errors(): int {
		return count( get_settings_errors() ) - $this->errors_before;
	}

	/**
	 * The array with its keys sorted at every level, so comparisons ignore key order.
	 *
	 * @param array<mixed> $value Array.
	 * @return array<mixed>
	 */
	private function sorted( array $value ): array {
		ksort( $value );
		foreach ( $value as $key => $item ) {
			if ( is_array( $item ) ) {
				$value[ $key ] = $this->sorted( $item );
			}
		}
		return $value;
	}

	/**
	 * The SLUG module as a module with settings. Control assertion: fails until it exists.
	 */
	private function settings_module(): HasSettings {
		$module = $this->slug_module();
		$this->assertInstanceOf( HasSettings::class, $module, 'SLUG has its own settings tab' );
		return $module;
	}

	/**
	 * The stored bases of the SLUG settings.
	 *
	 * @param array<mixed> $slug Stored SLUG settings.
	 * @return array<mixed>
	 */
	private function bases( array $slug ): array {
		$this->assertArrayHasKey( 'bases', $slug );
		$this->assertIsArray( $slug['bases'] );
		return $slug['bases'];
	}

	/**
	 * Creates a published page in a language.
	 *
	 * @param string $slug Page slug.
	 * @param string $lang Language slug.
	 */
	private function page( string $slug, string $lang ): void {
		$id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => $slug,
				'post_status' => 'publish',
			)
		);
		pll_set_post_language( $id, $lang );
	}

	/**
	 * @spec SLUG-07
	 * @group security
	 */
	public function test_valid_bases_are_stored_sanitized_and_unknown_keys_are_dropped(): void {
		$this->settings_module();

		$slug = $this->save_tab(
			array(
				'bases'     => array(
					'post_type:product'      => array(
						'fr' => ' Pro Duits ',
						'ne' => '',
					),
					'taxonomy:product_cat'   => array(
						'fr' => 'Catégorie Produit',
						'ne' => '<script>alert(1)</script>Vargā',
					),
					'post_type:untranslated' => array( 'fr' => 'non-traduit' ),
					'post_type:missing'      => array( 'fr' => 'absent' ),
					'taxonomy:missing'       => array( 'fr' => 'absent' ),
					'garbage'                => 'x',
				),
				'x_default' => 'default_language',
			)
		);

		$this->assertSame(
			$this->sorted(
				array(
					'post_type:product'    => array( 'fr' => 'pro-duits' ),
					'taxonomy:product_cat' => array(
						'fr' => 'categorie-produit',
						'ne' => sanitize_title( '<script>alert(1)</script>Vargā' ),
					),
				)
			),
			$this->sorted( $this->bases( $slug ) ),
			'each base is sanitize_title() of the input; an empty base and keys of untranslated or unknown types are dropped'
		);
		$this->assertSame( 'default_language', $slug['x_default'] ?? null );
		$this->assertSame( 0, $this->new_errors(), 'valid input gives no notice' );
	}


	/**
	 * Percent-encoded non-Latin bases are shown decoded on the settings tab and in rejected-base
	 * notices, while the stored option remains URL-encoded.
	 *
	 * @spec SLUG-07
	 * @group security
	 */
	public function test_percent_encoded_base_is_readable_in_settings_and_notices(): void {
		$module  = $this->settings_module();
		$word    = 'वर्ग';
		$encoded = sanitize_title( $word );
		$this->assertNotSame( $word, $encoded, 'Fixture: WordPress percent-encodes the non-Latin base.' );

		$slug  = $this->save_tab(
			array(
				'bases' => array(
					'post_type:product'    => array( 'fr' => $word ),
					'taxonomy:product_cat' => array( 'fr' => $word ),
				),
			)
		);
		$bases = $this->bases( $slug );
		$this->assertSame( $encoded, $bases['post_type:product']['fr'] ?? null, 'The stored base stays URL-encoded.' );

		$messages = array();
		foreach ( array_slice( get_settings_errors(), $this->errors_before ) as $error ) {
			$messages[] = (string) ( $error['message'] ?? '' );
		}
		$notices = implode( "\n", $messages );
		$this->assertStringContainsString( $word, $notices, 'A rejected base is named in readable text.' );
		$this->assertStringNotContainsString( $encoded, $notices, 'The notice does not print the percent-encoded form.' );

		ob_start();
		$module->render_settings(
			array(
				'bases'       => array( 'post_type:product' => array( 'fr' => $encoded ) ),
				'x_default'   => 'polylang',
				'share_slugs' => false,
			),
			'cfpll_settings[slug]'
		);
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'value="' . esc_attr( $word ) . '"', $html, 'The settings input shows the readable base.' );
	}

	/**
	 * Clean settings come back unchanged, so a second sanitize (WordPress runs the callback twice
	 * on a fresh site) changes nothing.
	 *
	 * @spec SLUG-07
	 * @group security
	 */
	public function test_sanitizing_clean_settings_again_changes_nothing(): void {
		$module = $this->settings_module();

		foreach ( array( 'polylang', 'default_language', 'off' ) as $x_default ) {
			$settings              = $this->slug_default_settings();
			$settings['x_default'] = $x_default;

			$clean = $module->sanitize_settings( $settings );

			$this->assertSame( $this->sorted( $settings ), $this->sorted( $clean ) );
			$this->assertSame( $this->sorted( $clean ), $this->sorted( $module->sanitize_settings( $clean ) ) );
		}
	}

	/**
	 * Values of `x_default` outside its three values.
	 *
	 * @return array<string, array{mixed}>
	 */
	public static function bad_x_default(): array {
		return array(
			'unknown string' => array( 'always' ),
			'upper case'     => array( 'OFF' ),
			'empty'          => array( '' ),
			'array'          => array( array( 'off' ) ),
			'number'         => array( 1 ),
		);
	}

	/**
	 * @spec SLUG-07
	 * @group security
	 * @dataProvider bad_x_default
	 *
	 * @param mixed $value Posted x_default.
	 */
	public function test_x_default_outside_its_values_falls_back_to_polylang( $value ): void {
		$this->settings_module();
		// Control: a valid value is stored first, so the fallback below is a real change.
		$this->assertSame( 'off', $this->save_tab( array( 'x_default' => 'off' ) )['x_default'] ?? null );

		$slug = $this->save_tab( array( 'x_default' => $value ) );

		$this->assertSame( 'polylang', $slug['x_default'] ?? null );
	}

	/**
	 * Bases that collide with WordPress reserved terms.
	 *
	 * @return array<string, array{string}>
	 */
	public static function reserved_bases(): array {
		return array(
			'wp-admin'   => array( 'wp-admin' ),
			'wp-content' => array( 'wp-content' ),
			'wp-json'    => array( 'wp-json' ),
			'feed'       => array( 'feed' ),
			'page'       => array( 'page' ),
			'comments'   => array( 'comments' ),
		);
	}

	/**
	 * @spec SLUG-07
	 * @group security
	 * @dataProvider reserved_bases
	 *
	 * @param string $base Posted base.
	 */
	public function test_a_reserved_base_is_rejected_with_a_notice( string $base ): void {
		$this->settings_module();

		$bases = $this->bases(
			$this->save_tab(
				array(
					'bases' => array(
						'post_type:product'    => array( 'fr' => $base ),
						'taxonomy:product_cat' => array( 'fr' => 'categorie-produit' ),
					),
				)
			)
		);

		$this->assertArrayNotHasKey( 'fr', $bases['post_type:product'] ?? array(), "{$base} must not be stored" );
		$this->assertSame( 'categorie-produit', $bases['taxonomy:product_cat']['fr'] ?? null, 'the valid base of the same save is stored' );
		$this->assertGreaterThan( 0, $this->new_errors(), 'a rejected base gives an admin notice' );
	}

	/**
	 * @spec SLUG-07
	 * @group security
	 */
	public function test_a_base_equal_to_another_base_of_the_same_language_is_rejected(): void {
		$this->settings_module();

		$bases = $this->bases(
			$this->save_tab(
				array(
					'bases' => array(
						'post_type:product'    => array(
							'fr' => 'catalogue',
							'ne' => 'catalogue',
						),
						'taxonomy:product_cat' => array( 'fr' => 'catalogue' ),
					),
				)
			)
		);

		$french = array_filter(
			array(
				$bases['post_type:product']['fr'] ?? null,
				$bases['taxonomy:product_cat']['fr'] ?? null,
			),
			static fn( $v ) => 'catalogue' === $v
		);
		$this->assertLessThanOrEqual( 1, count( $french ), 'two French bases may not both be `catalogue`' );
		$this->assertSame( 'catalogue', $bases['post_type:product']['ne'] ?? null, 'the same base in another language is allowed' );
		$this->assertGreaterThan( 0, $this->new_errors(), 'a rejected base gives an admin notice' );
	}

	/**
	 * @spec SLUG-07
	 * @group security
	 */
	public function test_a_base_equal_to_a_registered_base_of_another_type_is_rejected(): void {
		$this->settings_module();

		$bases = $this->bases(
			$this->save_tab(
				array(
					'bases' => array(
						'post_type:product'    => array( 'fr' => 'product-category' ),
						'taxonomy:product_cat' => array(
							'fr' => 'products',
							'ne' => 'saman-varga',
						),
					),
				)
			)
		);

		$this->assertArrayNotHasKey( 'fr', $bases['post_type:product'] ?? array(), 'product-category is product_cat\'s registered base' );
		$this->assertArrayNotHasKey( 'fr', $bases['taxonomy:product_cat'] ?? array(), 'products is product\'s registered base' );
		$this->assertSame( 'saman-varga', $bases['taxonomy:product_cat']['ne'] ?? null, 'the valid base of the same save is stored' );
		$this->assertGreaterThan( 0, $this->new_errors(), 'a rejected base gives an admin notice' );
	}

	/**
	 * @spec SLUG-07
	 * @group security
	 */
	public function test_a_base_equal_to_a_published_page_slug_in_that_language_is_rejected(): void {
		$this->settings_module();
		$this->page( 'contact', 'fr' );
		$this->page( 'about', 'en' );

		$bases = $this->bases(
			$this->save_tab(
				array(
					'bases' => array(
						'post_type:product'    => array( 'fr' => 'contact' ),
						'taxonomy:product_cat' => array( 'fr' => 'about' ),
					),
				)
			)
		);

		$this->assertArrayNotHasKey( 'fr', $bases['post_type:product'] ?? array(), 'a French page is called contact' );
		$this->assertSame( 'about', $bases['taxonomy:product_cat']['fr'] ?? null, 'about is an English page only, so it is free in French' );
		$this->assertGreaterThan( 0, $this->new_errors(), 'a rejected base gives an admin notice' );
	}

	/**
	 * @spec SLUG-08
	 * @group performance
	 */
	public function test_a_save_that_changes_bases_rebuilds_the_rules_once(): void {
		$this->slug_boot();
		$this->slug_flush();
		$this->assertTrue( $this->slug_rules_have( $this->slug_stored_rules(), 'fr', 'produits' ), 'control: the stored base has rules' );
		$this->slug_reset_rebuilds();

		$this->save_tab(
			array(
				'bases'     => array(
					'post_type:product'    => array( 'fr' => 'articles' ),
					'taxonomy:product_cat' => array( 'fr' => 'categorie-produit' ),
				),
				'x_default' => 'polylang',
			)
		);
		// The next read of the rules (a later request) builds them if the save only cleared them.
		$rules = $GLOBALS['wp_rewrite']->wp_rewrite_rules();
		$GLOBALS['wp_rewrite']->wp_rewrite_rules();

		$this->assertSame( 1, $this->slug_rebuilds, 'rules are rebuilt exactly once, after the save' );
		$this->assertTrue( $this->slug_rules_have( (array) $rules, 'fr', 'articles' ) );
		$this->assertFalse( $this->slug_rules_have( (array) $rules, 'fr', 'produits' ) );
	}

	/**
	 * @spec SLUG-08
	 * @group performance
	 */
	public function test_a_save_that_keeps_the_bases_rebuilds_nothing(): void {
		$this->slug_boot();
		$this->slug_flush();
		$before = $this->slug_stored_rules();
		$this->assertTrue( $this->slug_rules_have( $before, 'fr', 'produits' ), 'control: the stored base has rules' );
		$this->slug_reset_rebuilds();

		$settings              = $this->slug_default_settings();
		$settings['x_default'] = 'off';
		$this->assertSame( 'off', $this->save_tab( $settings )['x_default'] ?? null, 'control: the save happened' );
		$GLOBALS['wp_rewrite']->wp_rewrite_rules();

		$this->assertSame( 0, $this->slug_rebuilds );
		$this->assertSame( $before, $this->slug_stored_rules() );
	}

	/**
	 * Boots a fresh plugin and builds the fixture's links, counting queries and option writes.
	 *
	 * @return array{queries: int, writes: int, links: string[]}
	 */
	private function measure_request(): array {
		$writes  = 0;
		$counter = static function () use ( &$writes ) {
			++$writes;
		};
		add_action( 'added_option', $counter );
		add_action( 'updated_option', $counter );
		add_action( 'deleted_option', $counter );
		wp_cache_flush();
		$this->slug_clean_polylang_cache();

		$before = get_num_queries();
		( new Plugin() )->boot();

		$links   = array(
			(string) get_permalink( $this->slug_ids['chair'] ),
			(string) get_permalink( $this->slug_ids['chaise'] ),
			(string) get_permalink( $this->slug_ids['kursi'] ),
			(string) get_term_link( $this->slug_ids['chaises'], 'product_cat' ),
		);
		$queries = get_num_queries() - $before;

		remove_action( 'added_option', $counter );
		remove_action( 'updated_option', $counter );
		remove_action( 'deleted_option', $counter );
		return array(
			'queries' => $queries,
			'writes'  => $writes,
			'links'   => $links,
		);
	}

	/**
	 * @spec SLUG-08
	 * @group performance
	 */
	public function test_a_request_with_the_module_on_rebuilds_nothing_writes_nothing_and_adds_no_query(): void {
		$this->slug_flush();
		$switches = Options::raw();

		$switches['modules'] = array( 'slug' => false );
		update_option( Options::OPTION_NAME, $switches );
		$off = $this->measure_request();

		$switches['modules'] = array( 'slug' => true );
		update_option( Options::OPTION_NAME, $switches );
		$this->slug_reset_rebuilds();
		$on = $this->measure_request();

		$this->assertSame( home_url( '/fr/produits/chaise/' ), $on['links'][1], 'control: the module ran' );
		$this->assertSame( 0, $this->slug_rebuilds, 'a request rebuilds no rules' );
		$this->assertSame( $off['writes'], $on['writes'], 'a request writes no option' );
		$this->assertLessThanOrEqual( $off['queries'], $on['queries'], 'the module adds no database query' );
	}

	/**
	 * @spec SLUG-09
	 * @group coexistence
	 */
	public function test_module_is_built_in_off_by_default_and_held_back_by_polylang_pro(): void {
		$builtin = array_values( array_filter( Registry::builtin(), static fn( $m ) => 'slug' === $m->id() ) );
		$this->assertCount( 1, $builtin, 'SLUG is a built-in module' );
		$this->assertTrue( $builtin[0]->overlaps_pro() );

		delete_option( Options::OPTION_NAME );
		$plugin = new Plugin();
		$plugin->boot();
		$this->assertNotContains( 'slug', $plugin->registry()->booted(), 'off by default' );

		$pro = new Plugin();
		$this->assertNotContains( 'slug', $pro->registry()->boot( array( 'slug' => true ), Dependency::PRO_ACTIVE, $pro->adapter() ), 'held back by Pro (a module on by default may still boot)' );
		$this->assertContains( 'slug', $pro->registry()->blocked_by_pro() );

		$ok = new Plugin();
		$this->assertContains( 'slug', $ok->registry()->boot( array( 'slug' => true ), Dependency::OK, $ok->adapter() ), 'control: it boots without Pro' );
	}

	/**
	 * Permalinks, term links, archive links, rewrite rules and hreflang of the fixture site.
	 *
	 * @return array<string, mixed>
	 */
	private function snapshot(): array {
		$this->slug_flush();
		$this->slug_set_current_language( 'fr' );
		$archive = get_post_type_archive_link( 'product' );

		PLL()->curlang = null;

		$hreflang = array(
			'en' => (string) get_permalink( $this->slug_ids['chair'] ),
			'fr' => (string) get_permalink( $this->slug_ids['chaise'] ),
		);

		return array(
			'permalinks' => array_map( static fn( $id ) => get_permalink( $id ), array( $this->slug_ids['chair'], $this->slug_ids['chaise'], $this->slug_ids['kursi'] ) ),
			'term_links' => array_map( static fn( $id ) => get_term_link( $id, 'product_cat' ), array( $this->slug_ids['chairs'], $this->slug_ids['chaises'] ) ),
			'archive'    => $archive,
			'rules'      => $this->slug_stored_rules(),
			'hreflang'   => apply_filters( 'pll_rel_hreflang_attributes', $hreflang ),
		);
	}

	/**
	 * @spec SLUG-09
	 * @group coexistence
	 */
	public function test_with_the_module_off_output_is_identical_to_a_site_without_the_toolkit(): void {
		$this->slug_module();
		$stored = Options::raw();

		$stored['modules'] = array( 'slug' => false );
		update_option( Options::OPTION_NAME, $stored );
		( new Plugin() )->boot();
		$off = $this->snapshot();

		add_filter( 'cfpll_modules', '__return_empty_array' );
		( new Plugin() )->boot();
		$without = $this->snapshot();
		remove_filter( 'cfpll_modules', '__return_empty_array' );

		$this->assertSame( $without, $off );

		// Control: the comparison sees the module once it runs.
		$this->slug_boot();
		$this->assertNotSame( $without, $this->snapshot() );
	}

	/**
	 * Polylang URL modes SLUG does not support in this version.
	 *
	 * @return array<string, array{int}>
	 */
	public static function unsupported_url_modes(): array {
		return array(
			'language from content' => array( 0 ),
			'subdomain'             => array( 2 ),
			'domains'               => array( 3 ),
		);
	}

	/**
	 * @spec SLUG-09
	 * @group coexistence
	 * @dataProvider unsupported_url_modes
	 *
	 * @param int $force_lang Polylang URL mode.
	 */
	public function test_other_url_modes_change_nothing_and_the_tab_says_so( int $force_lang ): void {
		$this->slug_set_url_mode( false, $force_lang );
		$this->slug_flush();
		$before = array(
			get_permalink( $this->slug_ids['chaise'] ),
			get_term_link( $this->slug_ids['chaises'], 'product_cat' ),
			$this->slug_stored_rules(),
		);

		$plugin = $this->slug_boot();
		$this->slug_flush();

		$this->assertSame(
			$before,
			array(
				get_permalink( $this->slug_ids['chaise'] ),
				get_term_link( $this->slug_ids['chaises'], 'product_cat' ),
				$this->slug_stored_rules(),
			)
		);

		$_GET['tab'] = 'slug'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		( new Settings( $plugin ) )->render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'name="cfpll_settings[_tab]" value="slug"', $html, 'control: the SLUG tab rendered' );
		$this->assertMatchesRegularExpression( '/\bdirectory\b/i', wp_strip_all_tags( $html ), 'the tab says only the directory mode is supported' );
	}

	/**
	 * @spec SLUG-11
	 * @group coexistence
	 */
	public function test_switching_the_module_off_rebuilds_the_rules_without_the_bases(): void {
		$this->slug_boot();
		$this->slug_flush();
		$this->assertTrue( $this->slug_rules_have( $this->slug_stored_rules(), 'fr', 'produits' ), 'control: the bases have rules' );
		$this->slug_reset_rebuilds();

		$this->save_switch( false );

		$this->assertFalse( Options::is_module_enabled( 'slug' ), 'control: the switch was saved' );
		$this->assertLessThanOrEqual( 1, $this->slug_rebuilds );
		$rules = $this->slug_stored_rules();
		$this->assertTrue(
			array() === $rules || ! $this->slug_rules_have( $rules, 'fr', 'produits' ),
			'the rules are cleared for the next request, or rebuilt without the bases'
		);
	}

	/**
	 * @spec SLUG-11
	 * @group coexistence
	 */
	public function test_deactivating_the_toolkit_rebuilds_the_rules_without_the_bases(): void {
		$this->slug_boot();
		$this->slug_flush();
		$this->assertTrue( $this->slug_rules_have( $this->slug_stored_rules(), 'fr', 'produits' ), 'control: the bases have rules' );
		$this->slug_reset_rebuilds();

		do_action( 'deactivate_' . plugin_basename( CFPLL_FILE ), false );

		$this->assertLessThanOrEqual( 1, $this->slug_rebuilds );
		$rules = $this->slug_stored_rules();
		$this->assertTrue(
			array() === $rules || ! $this->slug_rules_have( $rules, 'fr', 'produits' ),
			'the rules are cleared for the next request, or rebuilt without the bases'
		);
	}

	/**
	 * @spec SLUG-11
	 * @group coexistence
	 */
	public function test_switching_the_module_back_on_rebuilds_the_rules_once_with_the_bases(): void {
		$this->slug_module();
		$stored            = Options::raw();
		$stored['modules'] = array( 'slug' => false );
		update_option( Options::OPTION_NAME, $stored );
		( new Plugin() )->boot();
		$this->slug_flush();
		$this->assertFalse( $this->slug_rules_have( $this->slug_stored_rules(), 'fr', 'produits' ), 'control: no base rules while off' );
		$this->slug_reset_rebuilds();

		$this->save_switch( true );
		// The next request: the module boots with the switch on, then WordPress reads the rules.
		$plugin = new Plugin();
		$plugin->boot();
		$this->assertContains( 'slug', $plugin->registry()->booted() );
		$rules = $GLOBALS['wp_rewrite']->wp_rewrite_rules();
		$GLOBALS['wp_rewrite']->wp_rewrite_rules();

		$this->assertSame( 1, $this->slug_rebuilds, 'rules are rebuilt exactly once' );
		$this->assertTrue( $this->slug_rules_have( (array) $rules, 'fr', 'produits' ) );
	}
}
