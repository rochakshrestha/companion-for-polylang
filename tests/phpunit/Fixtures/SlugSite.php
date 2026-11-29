<?php
/**
 * The SLUG fixture site of docs/specs/slug.md, for PHPUnit.
 *
 * @package ToolkitForPolylang
 */

namespace ToolkitForPolylang\Tests\Fixtures;

use ToolkitForPolylang\Modules\ModuleInterface;
use ToolkitForPolylang\Options;
use ToolkitForPolylang\Plugin;

/**
 * Languages en (default), fr and ne; a translated post type `product` (rewrite slug `products`,
 * archive on) and a translated taxonomy `product_cat` (rewrite slug `product-category`); pretty
 * permalinks in Polylang's directory mode. Content: products `chair` (en), `chaise` (fr) and
 * `kursi` (ne), and terms `chairs`, `chaises` and `kursiharu`, each set linked as translations.
 * Stored SLUG settings: `post_type:product` → fr `produits`, `taxonomy:product_cat` → fr
 * `categorie-produit`.
 *
 * The module is looked up by its id `slug`, never by class, so these tests fix only the public
 * contract. slug_set_up() asserts the Polylang-only baseline first, so a broken fixture fails
 * there and not on a SLUG assertion.
 *
 * For a WP_UnitTestCase: call slug_set_up() in set_up() and slug_tear_down() in tear_down().
 */
trait SlugSite {

	/**
	 * Fixture object ids: chair, chaise, kursi (posts) and chairs, chaises, kursiharu (term ids).
	 *
	 * @var array<string, int>
	 */
	protected array $slug_ids = array();

	/**
	 * How many times WordPress generated rewrite rules since the last slug_reset_rebuilds().
	 *
	 * @var int
	 */
	protected int $slug_rebuilds = 0;

	/**
	 * Polylang's URL options and links model before the fixture changed them; restored on tear down.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $slug_saved_polylang = null;

	/**
	 * The SLUG settings the fixture stores.
	 *
	 * @return array<string, mixed>
	 */
	protected function slug_default_settings(): array {
		return array(
			'bases'     => array(
				'post_type:product'    => array( 'fr' => 'produits' ),
				'taxonomy:product_cat' => array( 'fr' => 'categorie-produit' ),
			),
			'x_default' => 'polylang',
		);
	}

	/**
	 * Builds the fixture site. The SLUG module is stored on but not booted; see slug_boot().
	 *
	 * @param bool $hide_default Polylang's "hide the language code for the default language".
	 * @param int  $force_lang   Polylang URL mode: 0 content, 1 directory, 2 subdomain, 3 domains.
	 */
	protected function slug_set_up( bool $hide_default = false, int $force_lang = 1 ): void {
		$this->slug_save_polylang();
		$this->slug_clean_polylang_cache();
		$this->slug_add_languages();
		// Before the types: WordPress adds a type's permastruct only when pretty permalinks are on
		// at registration (WP_Post_Type::add_rewrite_rules()), otherwise links stay `?product=…`.
		$this->set_permalink_structure( '/%postname%/' );

		register_post_type(
			'product',
			array(
				'label'       => 'Products',
				'public'      => true,
				'has_archive' => true,
				'rewrite'     => array( 'slug' => 'products' ),
			)
		);
		register_taxonomy(
			'product_cat',
			'product',
			array(
				'label'        => 'Product categories',
				'public'       => true,
				'hierarchical' => true,
				'rewrite'      => array( 'slug' => 'product-category' ),
			)
		);
		register_post_type(
			'untranslated',
			array(
				'label'   => 'Untranslated',
				'public'  => true,
				'rewrite' => array( 'slug' => 'untranslated' ),
			)
		);
		add_filter(
			'pll_get_post_types',
			static function ( $types ) {
				return array_merge( (array) $types, array( 'product' => 'product' ) );
			}
		);
		add_filter(
			'pll_get_taxonomies',
			static function ( $taxonomies ) {
				return array_merge( (array) $taxonomies, array( 'product_cat' => 'product_cat' ) );
			}
		);
		$this->slug_clean_polylang_cache();

		add_action(
			'generate_rewrite_rules',
			function () {
				++$this->slug_rebuilds;
			}
		);

		$this->slug_set_url_mode( $hide_default, $force_lang );
		$this->slug_create_content();
		update_option(
			Options::OPTION_NAME,
			array(
				'modules' => array( 'slug' => true ),
				'slug'    => $this->slug_default_settings(),
			)
		);
		$this->slug_reset_rebuilds();

		// Polylang-only baseline: if one of these fails, the fixture is broken, not the module.
		$this->assertSame( array( 'en', 'fr', 'ne' ), array_values( array_intersect( array( 'en', 'fr', 'ne' ), (array) pll_languages_list( array( 'fields' => 'slug' ) ) ) ), 'fixture: languages en, fr, ne' );
		$this->assertSame( 'en', pll_default_language(), 'fixture: en is the default language' );
		$this->assertTrue( pll_is_translated_post_type( 'product' ), 'fixture: product is translated' );
		$this->assertTrue( pll_is_translated_taxonomy( 'product_cat' ), 'fixture: product_cat is translated' );
		$this->assertFalse( pll_is_translated_post_type( 'untranslated' ), 'fixture: untranslated is not translated' );
		$this->assertSame( 'fr', pll_get_post_language( $this->slug_ids['chaise'] ), 'fixture: chaise is French' );
		$this->assertSame( $this->slug_ids['chaise'], pll_get_post( $this->slug_ids['chair'], 'fr' ), 'fixture: chaise translates chair' );
		$this->assertSame( $this->slug_ids['chaises'], pll_get_term( $this->slug_ids['chairs'], 'fr' ), 'fixture: chaises translates chairs' );
		if ( 1 === $force_lang ) {
			$this->assertSame( home_url( '/fr/products/chaise/' ), get_permalink( $this->slug_ids['chaise'] ), 'fixture: Polylang directory permalink before SLUG boots' );
			$this->assertSame( home_url( $hide_default ? '/products/chair/' : '/en/products/chair/' ), get_permalink( $this->slug_ids['chair'] ), 'fixture: Polylang default-language permalink before SLUG boots' );
			$this->assertSame( home_url( '/fr/product-category/chaises/' ), get_term_link( $this->slug_ids['chaises'], 'product_cat' ), 'fixture: Polylang term link before SLUG boots' );
		}
	}

	/**
	 * Undoes what WP_UnitTestCase does not undo by itself: Polylang's in-memory caches and language.
	 */
	protected function slug_tear_down(): void {
		if ( function_exists( 'PLL' ) && PLL() instanceof \PLL_Base ) {
			PLL()->curlang = null;
			if ( null !== $this->slug_saved_polylang ) {
				foreach ( array( 'force_lang', 'hide_default', 'domains' ) as $key ) {
					PLL()->options[ $key ] = $this->slug_saved_polylang[ $key ];
				}
				PLL()->links_model = $this->slug_saved_polylang['links_model'];
			}
		}
		$this->slug_saved_polylang = null;
		$this->set_permalink_structure( '' );
		$this->slug_clean_polylang_cache();
	}

	/**
	 * Remembers Polylang's URL options and links model, once per test.
	 */
	private function slug_save_polylang(): void {
		if ( null !== $this->slug_saved_polylang ) {
			return;
		}
		$this->slug_saved_polylang = array(
			'force_lang'   => PLL()->options['force_lang'],
			'hide_default' => PLL()->options['hide_default'],
			'domains'      => PLL()->options['domains'],
			'links_model'  => PLL()->links_model,
		);
	}

	/**
	 * Switches the SLUG module on (with the stored settings) and boots it in a fresh plugin instance.
	 *
	 * Control assertion of every SLUG test: fails until the module exists.
	 */
	protected function slug_boot(): Plugin {
		$stored   = get_option( Options::OPTION_NAME );
		$stored   = is_array( $stored ) ? $stored : array();
		$switches = isset( $stored['modules'] ) && is_array( $stored['modules'] ) ? $stored['modules'] : array();

		$switches['slug']  = true;
		$stored['modules'] = $switches;
		if ( ! isset( $stored['slug'] ) ) {
			$stored['slug'] = $this->slug_default_settings();
		}
		update_option( Options::OPTION_NAME, $stored );

		$plugin = new Plugin();
		$plugin->boot();
		$this->assertContains( 'slug', $plugin->registry()->booted(), 'the SLUG module is registered and boots when switched on' );
		return $plugin;
	}

	/**
	 * The registered SLUG module. Control assertion: fails until the module exists.
	 */
	protected function slug_module(): ModuleInterface {
		$modules = ( new Plugin() )->registry()->all();
		$this->assertArrayHasKey( 'slug', $modules, 'the SLUG module is registered' );
		return $modules['slug'];
	}

	/**
	 * Sets Polylang's current language, as on a request in that language.
	 *
	 * @param string $slug Language slug.
	 */
	protected function slug_set_current_language( string $slug ): void {
		$language = PLL()->model->get_language( $slug );
		$this->assertNotFalse( $language, "fixture: language {$slug}" );
		PLL()->curlang = $language;
	}

	/**
	 * Starts counting rewrite rule rebuilds from zero.
	 */
	protected function slug_reset_rebuilds(): void {
		$this->slug_rebuilds = 0;
	}

	/**
	 * Builds the rewrite rules now (a hard flush), as WordPress does after a permalink change.
	 */
	protected function slug_flush(): void {
		flush_rewrite_rules( false );
	}

	/**
	 * The stored rewrite rules, without generating them.
	 *
	 * @return array<string, string>
	 */
	protected function slug_stored_rules(): array {
		$rules = get_option( 'rewrite_rules' );
		return is_array( $rules ) ? $rules : array();
	}

	/**
	 * Whether a rule starts with the language and base, e.g. `fr` and `produits` match
	 * `fr/produits/…` and `(fr)/produits/…`.
	 *
	 * @param array<string, string> $rules Rewrite rules.
	 * @param string                $lang  Language slug.
	 * @param string                $base  Base slug.
	 */
	protected function slug_rules_have( array $rules, string $lang, string $base ): bool {
		$pattern = '#^\(?' . preg_quote( $lang, '#' ) . '\)?/' . preg_quote( $base, '#' ) . '/#';
		foreach ( array_keys( $rules ) as $rule ) {
			if ( preg_match( $pattern, (string) $rule ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Creates en, fr and ne unless they exist. The first one created is Polylang's default.
	 */
	private function slug_add_languages(): void {
		$existing  = (array) pll_languages_list( array( 'fields' => 'slug' ) );
		$languages = array(
			array( 'English', 'en', 'en_US', 'gb' ),
			array( 'Français', 'fr', 'fr_FR', 'fr' ),
			array( 'नेपाली', 'ne', 'ne_NP', 'np' ),
		);
		foreach ( $languages as $order => $language ) {
			if ( in_array( $language[1], $existing, true ) ) {
				continue;
			}
			PLL()->model->add_language(
				array(
					'name'       => $language[0],
					'slug'       => $language[1],
					'locale'     => $language[2],
					'rtl'        => 0,
					'term_group' => $order,
					'flag'       => $language[3],
				)
			);
		}
		$this->slug_clean_polylang_cache();
	}

	/**
	 * Sets Polylang's URL options and rebuilds its links model, which Polylang otherwise builds
	 * once, at load, from the permalink structure of that moment (none in PHPUnit).
	 *
	 * @param bool $hide_default Hide the default language's code.
	 * @param int  $force_lang   URL mode.
	 */
	private function slug_set_url_mode( bool $hide_default, int $force_lang ): void {
		$this->slug_save_polylang();
		PLL()->options['force_lang']   = $force_lang;
		PLL()->options['hide_default'] = $hide_default;
		if ( 3 === $force_lang ) {
			PLL()->options['domains'] = array(
				'en' => 'http://example.org',
				'fr' => 'http://fr.example.org',
				'ne' => 'http://ne.example.org',
			);
		}
		PLL()->links_model = PLL()->model->get_links_model();
		if ( method_exists( PLL()->links_model, 'init' ) ) {
			PLL()->links_model->init();
		}
		$this->slug_clean_polylang_cache();
	}

	/**
	 * Creates the products and terms and links them as translations.
	 */
	private function slug_create_content(): void {
		$posts = array(
			'chair'  => array( 'en', 'Chair' ),
			'chaise' => array( 'fr', 'Chaise' ),
			'kursi'  => array( 'ne', 'Kursi' ),
		);
		$terms = array(
			'chairs'    => array( 'en', 'Chairs' ),
			'chaises'   => array( 'fr', 'Chaises' ),
			'kursiharu' => array( 'ne', 'Kursiharu' ),
		);

		$post_translations = array();
		foreach ( $posts as $slug => list( $lang, $title ) ) {
			$id = self::factory()->post->create(
				array(
					'post_type'   => 'product',
					'post_name'   => $slug,
					'post_title'  => $title,
					'post_status' => 'publish',
				)
			);
			pll_set_post_language( $id, $lang );
			$this->slug_ids[ $slug ]    = $id;
			$post_translations[ $lang ] = $id;
		}
		pll_save_post_translations( $post_translations );

		$term_translations = array();
		foreach ( $terms as $slug => list( $lang, $name ) ) {
			$id = self::factory()->term->create(
				array(
					'taxonomy' => 'product_cat',
					'slug'     => $slug,
					'name'     => $name,
				)
			);
			pll_set_term_language( $id, $lang );
			$this->slug_ids[ $slug ]    = $id;
			$term_translations[ $lang ] = $id;
		}
		pll_save_term_translations( $term_translations );

		wp_set_object_terms( $this->slug_ids['chair'], array( $this->slug_ids['chairs'] ), 'product_cat' );
		wp_set_object_terms( $this->slug_ids['chaise'], array( $this->slug_ids['chaises'] ), 'product_cat' );
		wp_set_object_terms( $this->slug_ids['kursi'], array( $this->slug_ids['kursiharu'] ), 'product_cat' );
	}

	/**
	 * Clears Polylang's in-memory caches (languages, translated types). WP_UnitTestCase rolls the
	 * database back after each test, but not these.
	 */
	private function slug_clean_polylang_cache(): void {
		if ( ! function_exists( 'PLL' ) || ! PLL() instanceof \PLL_Base || empty( PLL()->model ) ) {
			return;
		}
		$model = PLL()->model;
		if ( isset( $model->languages ) && is_object( $model->languages ) && method_exists( $model->languages, 'clean_cache' ) ) {
			$model->languages->clean_cache();
		} elseif ( method_exists( $model, 'clean_languages_cache' ) ) {
			$model->clean_languages_cache();
		}
		if ( isset( $model->cache ) && is_object( $model->cache ) && method_exists( $model->cache, 'clean' ) ) {
			$model->cache->clean();
		}
	}
}
