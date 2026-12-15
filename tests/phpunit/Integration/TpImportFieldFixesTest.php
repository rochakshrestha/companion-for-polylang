<?php
/**
 * The import fixes of docs/specs/tp-import-field-fixes.md: slugs stored as `other`, SEO values with
 * punctuation and stale translation group members. Runs the command's own code in this process (see
 * TpImportFakes).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Modules\Tpi\Bundle;
use CompanionForPolylang\Modules\Tpi\Command;
use CompanionForPolylang\Modules\Tpi\Plan;
use CompanionForPolylang\Options;
use CompanionForPolylang\Plugin;
use CompanionForPolylang\Tests\Fixtures\TpImportFakes;
use CompanionForPolylang\Tests\Fixtures\TpImportRunSite;
use WP_UnitTestCase;

/**
 * Field-report fixes of the import.
 */
class TpImportFieldFixesTest extends WP_UnitTestCase {

	use TpImportRunSite;

	/**
	 * IDs of the group members that no longer exist, unlike any number `plan` prints otherwise.
	 */
	private const STALE_POST = 987654;
	private const STALE_TERM = 987655;

	/**
	 * Bundle file of this test.
	 *
	 * @var string
	 */
	private string $bundle = '';

	/**
	 * Creates TranslatePress's slug tables.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		self::tpi_create_slug_tables();
	}

	/**
	 * Drops them.
	 */
	public static function tear_down_after_class(): void {
		self::tpi_drop_slug_tables();
		parent::tear_down_after_class();
	}

	/**
	 * Builds the fixture.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->tpi_run_set_up();
		TpImportFakes::$child_only = true;
		$this->bundle              = trailingslashit( get_temp_dir() ) . 'cfpll-tpi-fixes-' . wp_generate_password( 8, false ) . '.json';
	}

	/**
	 * Restores Polylang and deletes the bundle.
	 */
	public function tear_down(): void {
		if ( is_file( $this->bundle ) ) {
			wp_delete_file( $this->bundle );
		}
		$this->tpi_run_tear_down();
		parent::tear_down();
	}

	/**
	 * A page's translated slug stored as `other` is used, for the parent and the child.
	 *
	 * @spec TPI-40
	 * @group seo
	 * @group pending
	 */
	public function test_other_slugs_give_translated_page_addresses(): void {
		$this->tpi_slug( 'other', 'company', 'fr_FR', 'entreprise' );
		$this->tpi_slug( 'other', 'about-us', 'fr_FR', 'a-propos' );

		$out = $this->tpi_cli( 'run', array( 'ids' => $this->pages() ) );
		$this->assertSame( 0, $this->run_exit, $out );

		$company = $this->tpi_translation( $this->run_ids['company'] );
		$about   = $this->tpi_translation( $this->run_ids['about'] );
		$this->assertSame( 'entreprise', get_post_field( 'post_name', $company ) );
		$this->assertSame( 'a-propos', get_post_field( 'post_name', $about ) );
		$this->assertSame( home_url( '/fr/entreprise/a-propos/' ), get_permalink( $about ) );
		$this->go_to( get_permalink( $about ) );
		$this->assertFalse( is_404(), 'the translated address answers' );
		$this->assertSame( $about, get_queried_object_id(), 'with the French child' );
	}

	/**
	 * A bundle carries the same `other` slugs.
	 *
	 * @spec TPI-40
	 * @group seo
	 * @group pending
	 */
	public function test_an_applied_bundle_gives_the_same_other_slugs(): void {
		$this->tpi_slug( 'other', 'company', 'fr_FR', 'entreprise' );
		$this->tpi_slug( 'other', 'about-us', 'fr_FR', 'a-propos' );

		$this->export_and_apply( $this->pages() );

		$this->assertSame( 'entreprise', get_post_field( 'post_name', $this->tpi_translation( $this->run_ids['company'] ) ) );
		$this->assertSame( 'a-propos', get_post_field( 'post_name', $this->tpi_translation( $this->run_ids['about'] ) ) );
	}

	/**
	 * A `post` row wins over an `other` row, an untranslated `other` row is ignored, and terms take none.
	 *
	 * @spec TPI-41
	 * @group pending
	 */
	public function test_a_post_row_wins_and_terms_take_no_other_row(): void {
		$shop = $this->tpi_post(
			array(
				'post_type'  => 'page',
				'post_name'  => 'shop',
				'post_title' => 'Shop',
			)
		);
		$blog = $this->tpi_post(
			array(
				'post_type'  => 'page',
				'post_name'  => 'blog',
				'post_title' => 'Blog',
			)
		);
		$faq  = $this->tpi_post(
			array(
				'post_type'  => 'page',
				'post_name'  => 'faq',
				'post_title' => 'FAQ',
			)
		);
		$this->tpi_slug( 'other', 'shop', 'fr_FR', 'boutique' );
		$this->tpi_slug( 'post', 'blog', 'fr_FR', 'journal' );
		$this->tpi_slug( 'other', 'blog', 'fr_FR', 'blogue' );
		$this->tpi_slug( 'other', 'faq', 'fr_FR', 'questions', 0 );
		$this->tpi_slug( 'other', 'wool', 'fr_FR', 'laine' );

		$out = $this->tpi_cli( 'run', array( 'ids' => implode( ',', array( $shop, $blog, $faq, $this->run_ids['story'] ) ) ) );
		$this->assertSame( 0, $this->run_exit, $out );

		$this->assertSame( 'boutique', get_post_field( 'post_name', $this->tpi_translation( $shop ) ), 'Control: the `other` row is used' );
		$this->assertSame( 'journal', get_post_field( 'post_name', $this->tpi_translation( $blog ) ) );
		$this->assertSame( 'faq', get_post_field( 'post_name', $this->tpi_translation( $faq ) ) );
		$wool = (int) pll_get_term( $this->run_ids['wool'], 'fr' );
		$this->assertGreaterThan( 0, $wool, 'Fixture: the tag is imported' );
		$this->assertStringStartsNotWith( 'laine', (string) get_term( $wool )->slug );
	}

	/**
	 * An `other` slug over 200 bytes is handled as a `post` slug is.
	 *
	 * @spec TPI-41
	 * @group pending
	 */
	public function test_a_long_other_slug_is_stored_for_the_redirect(): void {
		$long = str_repeat( 'histoire-', 25 ) . 'fin';
		$this->tpi_slug( 'other', 'our-story', 'fr_FR', $long );

		$out = $this->tpi_cli( 'run', array( 'ids' => (string) $this->run_ids['story'] ) );
		$this->assertSame( 0, $this->run_exit, $out );

		$fr = $this->tpi_translation( $this->run_ids['story'] );
		$this->assertSame( 'our-story', get_post_field( 'post_name', $fr ) );
		$this->assertSame( $long, get_post_meta( $fr, '_cfpll_tpi_legacy_slug', true ) );
	}

	/**
	 * An `other` slug that cannot be shared is handled as a `post` slug is.
	 *
	 * @spec TPI-41
	 * @group pending
	 */
	public function test_a_taken_other_slug_is_stored_with_share_slugs_off(): void {
		$stored                        = get_option( Options::OPTION_NAME );
		$stored['slug']['share_slugs'] = false;
		update_option( Options::OPTION_NAME, $stored );
		$this->tpi_post(
			array(
				'post_name'  => 'news',
				'post_title' => 'News',
			)
		);
		$this->tpi_slug( 'other', 'our-story', 'fr_FR', 'news' );

		$out = $this->tpi_cli( 'run', array( 'ids' => (string) $this->run_ids['story'] ) );
		$this->assertSame( 0, $this->run_exit, $out );

		$fr = $this->tpi_translation( $this->run_ids['story'] );
		$this->assertNotSame( 'news', get_post_field( 'post_name', $fr ) );
		$this->assertSame( 'news', get_post_meta( $fr, '_cfpll_tpi_legacy_slug', true ) );
	}

	/**
	 * SEO plugins and their title and description keys.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public static function data_seo_plugins(): array {
		return array(
			'Rank Math' => array( 'rankmath', 'rank_math_title', 'rank_math_description' ),
			'Yoast'     => array( 'yoast', '_yoast_wpseo_title', '_yoast_wpseo_metadesc' ),
		);
	}

	/**
	 * Head strings with a hyphen, an apostrophe or an ampersand match the dictionary as printed; a key
	 * stored texturized still matches.
	 *
	 * The extraction and the bundle body are what `run` writes. Running them here avoids defining an SEO
	 * plugin's class, which would last for the whole PHPUnit process.
	 *
	 * @spec TPI-42
	 * @group seo
	 * @group pending
	 *
	 * @dataProvider data_seo_plugins
	 *
	 * @param string $seo         SEO plugin.
	 * @param string $title_key   Title meta key.
	 * @param string $description Description meta key.
	 */
	public function test_seo_values_match_as_printed( string $seo, string $title_key, string $description ): void {
		$heads                 = array(
			'about-us'  => array( 'Cotton In Knitwear - My Shop', "Explore our shop's journal." ),
			'our-story' => array( 'Journal: Materials & Making | My Shop', "We're knitters since 1999." ),
		);
		TpImportFakes::$render = static function ( string $context, string $url ) use ( $heads ): string {
			unset( $context );
			$head = str_contains( $url, 'about-us' ) ? $heads['about-us'] : $heads['our-story'];
			return '<!doctype html><html lang="en-US"><head><title>' . esc_html( $head[0] ) . '</title><meta name="description" content="' . esc_attr( $head[1] ) . '"></head><body></body></html>';
		};
		TpImportFakes::dict(
			'fr_FR',
			array(
				array(
					'original'   => 'Cotton In Knitwear - My Shop',
					'translated' => 'Coton en maille - My Shop',
				),
				array(
					'original'   => "Explore our shop's journal.",
					'translated' => 'Découvrez le journal.',
				),
				array(
					'original'   => 'Journal: Materials & Making | My Shop',
					'translated' => 'Journal : matières | My Shop',
				),
				array(
					'original'   => 'We&#8217;re knitters since 1999.',
					'translated' => 'Nous tricotons depuis 1999.',
				),
			)
		);
		$ids = $this->run_ids['about'] . ',' . $this->run_ids['story'];
		$this->tpi_cli( 'plan', array( 'ids' => $ids ) );

		$plugin    = new Plugin();
		$plan      = new Plan( $plugin->adapter(), array( 'ids' => $ids ) );
		$extracted = ( new Command( $plugin->adapter() ) )->extract( $plan, $seo, false );
		$this->assertIsArray( $extracted );
		$body = Bundle::body( $plan, $extracted, false, $seo );

		$meta = array();
		foreach ( $body['posts'] as $post ) {
			$meta[ $post['post_name'] ] = $post['translations']['fr']['meta'];
		}
		$this->assertSame( array( 'Nous tricotons depuis 1999.' ), $meta['our-story'][ $description ] ?? null, 'Control: a texturized key matches' );
		$this->assertSame( array( 'Coton en maille - My Shop' ), $meta['about-us'][ $title_key ] ?? null );
		$this->assertSame( array( 'Découvrez le journal.' ), $meta['about-us'][ $description ] ?? null );
		$this->assertSame( array( 'Journal : matières | My Shop' ), $meta['our-story'][ $title_key ] ?? null );
	}

	/**
	 * `plan` lists group members that no longer exist, and writes nothing.
	 *
	 * @spec TPI-45
	 * @group pending
	 */
	public function test_plan_lists_stale_group_members(): void {
		$this->stale_members();
		$before = $this->tpi_counts();
		$groups = array( pll_get_post_translations( $this->run_ids['about'] ), pll_get_term_translations( $this->run_ids['raw'] ) );

		$out = $this->tpi_cli( 'plan', array( 'ids' => $this->stale_scope() ) );

		foreach ( array( self::STALE_POST, self::STALE_TERM ) as $id ) {
			$this->assertMatchesRegularExpression( '/^(?=.*\b' . $id . '\b)(?=.*\bfr\b).*$/m', $out, "plan lists {$id} with its language" );
		}
		$this->assertSame( $before, $this->tpi_counts() );
		$this->assertSame( $groups, array( pll_get_post_translations( $this->run_ids['about'] ), pll_get_term_translations( $this->run_ids['raw'] ) ) );
	}

	/**
	 * `run` treats a stale member as missing: it creates the translation and repairs the group.
	 *
	 * @spec TPI-45
	 * @group pending
	 */
	public function test_run_replaces_stale_group_members(): void {
		$this->stale_members();

		$out = $this->tpi_cli( 'run', array( 'ids' => $this->stale_scope() ) );

		$this->assert_repaired( $out );
	}

	/**
	 * `apply` does the same.
	 *
	 * @spec TPI-45
	 * @group pending
	 */
	public function test_apply_replaces_stale_group_members(): void {
		$this->stale_members();

		$out = $this->export_and_apply( $this->stale_scope() );

		$this->assert_repaired( $out );
	}

	/**
	 * The fixture's two pages, as --ids.
	 */
	private function pages(): string {
		return $this->run_ids['company'] . ',' . $this->run_ids['about'];
	}

	/**
	 * A page and a post, as --ids: two translations each, and three terms.
	 */
	private function stale_scope(): string {
		return $this->run_ids['about'] . ',' . $this->run_ids['story'];
	}

	/**
	 * Exports, applies, and returns what `apply` printed.
	 *
	 * @param string $ids Source posts.
	 */
	private function export_and_apply( string $ids ): string {
		$out = $this->tpi_cli(
			'export',
			array(
				'file' => $this->bundle,
				'ids'  => $ids,
			)
		);
		$this->assertSame( 0, $this->run_exit, $out );
		$out = $this->tpi_cli( 'apply', array(), array( $this->bundle ) );
		$this->assertSame( 0, $this->run_exit, $out );
		return $out;
	}

	/**
	 * Gives the page `about-us` and the category `raw-materials` a French translation, then removes both
	 * rows behind Polylang's back, so the groups still list them.
	 */
	private function stale_members(): void {
		global $wpdb;
		$post = self::factory()->post->create(
			array(
				'import_id' => self::STALE_POST,
				'post_type' => 'page',
			)
		);
		$this->assertSame( self::STALE_POST, $post, 'fixture: the page has its ID' );
		pll_set_post_language( $post, 'fr' );
		pll_save_post_translations(
			array(
				'en' => $this->run_ids['about'],
				'fr' => $post,
			)
		);

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			$wpdb->terms,
			array(
				'term_id' => self::STALE_TERM,
				'name'    => 'Stale',
				'slug'    => 'stale',
			)
		);
		$wpdb->insert(
			$wpdb->term_taxonomy,
			array(
				'term_id'     => self::STALE_TERM,
				'taxonomy'    => 'category',
				'description' => '',
			)
		);
		clean_term_cache( self::STALE_TERM, 'category' );
		pll_set_term_language( self::STALE_TERM, 'fr' );
		pll_save_term_translations(
			array(
				'en' => $this->run_ids['raw'],
				'fr' => self::STALE_TERM,
			)
		);

		$wpdb->delete( $wpdb->posts, array( 'ID' => self::STALE_POST ) );
		$wpdb->delete( $wpdb->terms, array( 'term_id' => self::STALE_TERM ) );
		$wpdb->delete( $wpdb->term_taxonomy, array( 'term_id' => self::STALE_TERM ) );
		// phpcs:enable
		wp_cache_flush();

		$this->assertSame( self::STALE_POST, pll_get_post( $this->run_ids['about'], 'fr' ), 'fixture: the group still lists the page' );
		$this->assertSame( self::STALE_TERM, pll_get_term( $this->run_ids['raw'], 'fr' ), 'fixture: and the term' );
	}

	/**
	 * Asserts that both stale members were replaced by new translations, counted as created.
	 *
	 * @param string $out What the command printed.
	 */
	private function assert_repaired( string $out ): void {
		$this->assertSame( 0, $this->run_exit, $out );

		$page = $this->tpi_translation( $this->run_ids['about'] );
		$this->assertNotSame( self::STALE_POST, $page );
		$this->assertSame( 'page', get_post_type( $page ), 'the French page exists' );
		$term = (int) pll_get_term( $this->run_ids['raw'], 'fr' );
		$this->assertNotSame( self::STALE_TERM, $term );
		$this->assertInstanceOf( \WP_Term::class, get_term( $term, 'category' ), 'the French category exists' );
		$this->assertNotContains( self::STALE_POST, pll_get_post_translations( $this->run_ids['about'] ) );
		$this->assertNotContains( self::STALE_TERM, pll_get_term_translations( $this->run_ids['raw'] ) );

		// Columns: run, languages, posts created, posts updated, terms created, terms updated.
		$this->assertSame( 1, preg_match( '/^\d+\tfr,ne\t(\d+)\t(\d+)\t(\d+)\t(\d+)/m', $out, $counts ), $out );
		$this->assertSame( array( '4', '0', '6', '0' ), array_slice( $counts, 1 ), $out );
	}
}
