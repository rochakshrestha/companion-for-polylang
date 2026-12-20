<?php
/**
 * The `verify` fixes of docs/specs/tp-import-field-fixes.md: translated TranslatePress addresses and SEO
 * values TranslatePress prints in the source language. Runs the command's own code in this process, with
 * the rendered pages given by the test (see TpImportFakes).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Options;
use CompanionForPolylang\Tests\Fixtures\TpImportFakes;
use CompanionForPolylang\Tests\Fixtures\TpImportRunSite;
use WP_UnitTestCase;

/**
 * Field-report fixes of `verify`.
 */
class TpImportFieldVerifyTest extends WP_UnitTestCase {

	use TpImportRunSite;

	/**
	 * Paths requested in each context: `tp` and `pll`.
	 *
	 * @var array<string, list<string>>
	 */
	private array $requested = array();

	/**
	 * TranslatePress's French dictionary table (TranslatePress 3.4.2's columns the import reads). Like
	 * the slug tables, a real table: `verify` reads the dictionary from it as on a site (TPI-58).
	 */
	private const DICTIONARY_TABLE = 'trp_dictionary_en_us_fr_fr';

	/**
	 * Creates TranslatePress's slug and dictionary tables.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		self::tpi_create_slug_tables();
		global $wpdb;
		$table   = $wpdb->prefix . self::DICTIONARY_TABLE;
		$collate = $wpdb->get_charset_collate();
		// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query -- Past the test library's CREATE TEMPORARY TABLE filter.
		mysqli_query( $wpdb->dbh, "CREATE TABLE IF NOT EXISTS `{$table}` ( id bigint(20) AUTO_INCREMENT NOT NULL PRIMARY KEY, original longtext NOT NULL, translated longtext, status int(20) DEFAULT 0 ) ENGINE=InnoDB {$collate}" );
	}

	/**
	 * Drops them.
	 */
	public static function tear_down_after_class(): void {
		global $wpdb;
		$table = $wpdb->prefix . self::DICTIONARY_TABLE;
		// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query
		mysqli_query( $wpdb->dbh, "DROP TABLE IF EXISTS `{$table}`" );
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
		$this->requested           = array();
	}

	/**
	 * Restores Polylang.
	 */
	public function tear_down(): void {
		$this->tpi_run_tear_down();
		parent::tear_down();
	}

	/**
	 * The TranslatePress address is built from the slug tables, segment by segment.
	 *
	 * @spec TPI-43
	 * @group seo
	 */
	public function test_verify_renders_the_translated_translatepress_addresses(): void {
		$this->set_permalink_structure( '/%category%/%postname%/' );
		$stool = $this->tpi_post(
			array(
				'post_type'  => 'product',
				'post_name'  => 'stool',
				'post_title' => 'Stool',
			)
		);
		foreach ( array( $this->run_ids['about'], $this->run_ids['story'], $stool ) as $id ) {
			$this->french( $id );
		}
		$this->tpi_slug( 'post', 'about-us', 'fr_FR', 'a-propos' );
		$this->tpi_slug( 'other', 'company', 'fr_FR', 'entreprise' );
		$this->tpi_slug( 'post', 'our-story', 'fr_FR', 'notre-histoire' );
		$this->tpi_slug( 'term', 'raw-materials', 'fr_FR', 'matieres-premieres' );
		$this->tpi_slug( 'post-type-base', 'products', 'fr_FR', 'produits' );
		$this->pages_answer();

		$this->tpi_cli( 'verify', array( 'ids' => implode( ',', array( $this->run_ids['about'], $this->run_ids['story'], $stool ) ) ) );

		$this->assertContains( '/fr/entreprise/a-propos/', $this->requested['tp'], '`post` and `other` segments' );
		$this->assertContains( '/fr/materials/matieres-premieres/notre-histoire/', $this->requested['tp'], 'a term segment; one without a row stays' );
		$this->assertContains( '/fr/produits/stool/', $this->requested['tp'], 'a post type base' );
	}

	/**
	 * An old address Polylang answers with a 404 is a status difference.
	 *
	 * @spec TPI-44
	 * @group seo
	 */
	public function test_a_lost_translatepress_address_is_a_status_difference(): void {
		$about = $this->renamed_about();
		$this->pages_answer( array( '/fr/company/a-propos/' => array( 'status' => 404 ) ) );

		$out = $this->tpi_cli( 'verify', array( 'ids' => (string) $about ) );

		$this->assertSame( 1, $this->run_exit, $out );
		$this->assertMatchesRegularExpression( '#/fr/company/a-propos/.*status#', $out );
	}

	/**
	 * An old address that shows another object is a status difference.
	 *
	 * @spec TPI-44
	 * @group seo
	 */
	public function test_an_old_address_showing_another_page_is_a_status_difference(): void {
		$about = $this->renamed_about();
		$this->pages_answer(
			array(
				'/fr/company/a-propos/' => array(
					'status' => 200,
					'html'   => self::html( 'Something else', 'Another page', home_url( '/fr/company/' ) ),
				),
			)
		);

		$out = $this->tpi_cli( 'verify', array( 'ids' => (string) $about ) );

		$this->assertSame( 1, $this->run_exit, $out );
		$this->assertMatchesRegularExpression( '#/fr/company/a-propos/.*status#', $out );
	}

	/**
	 * An old address that shows the translation, or redirects once to it, is no difference.
	 *
	 * @spec TPI-44
	 * @group seo
	 */
	public function test_an_old_address_that_reaches_the_translation_passes(): void {
		$about     = $this->renamed_about();
		$ids       = array( 'ids' => (string) $about );
		$permalink = (string) get_permalink( $this->tpi_translation( $about ) );

		$this->pages_answer();
		$out = $this->tpi_cli( 'verify', $ids );
		$this->assertContains( '/fr/company/a-propos/', $this->requested['pll'], 'the old address is requested under Polylang' );
		$this->assertSame( 0, $this->run_exit, 'A 200 showing the translation passes. ' . $out );

		$this->pages_answer(
			array(
				'/fr/company/a-propos/' => array(
					'status'   => 301,
					'location' => $permalink,
				),
			)
		);
		$out = $this->tpi_cli( 'verify', $ids );
		$this->assertSame( 0, $this->run_exit, 'So does one 301 to it. ' . $out );
	}

	/**
	 * A change `plan` lists without a redirect (a translated base with SLUG off) stays ignored.
	 *
	 * @spec TPI-44
	 * @group seo
	 */
	public function test_a_listed_url_change_without_a_redirect_stays_ignored(): void {
		$stored                    = get_option( Options::OPTION_NAME );
		$stored['modules']['slug'] = false;
		update_option( Options::OPTION_NAME, $stored );
		// The command needs no booted module, and tpi_cli() would switch SLUG on to boot it.
		$this->run_booted = true;

		$stool = $this->tpi_post(
			array(
				'post_type'  => 'product',
				'post_name'  => 'stool',
				'post_title' => 'Stool',
			)
		);
		$this->french( $stool );
		$this->french( $this->run_ids['about'] );
		$this->tpi_slug( 'post-type-base', 'products', 'fr_FR', 'produits' );
		$this->tpi_slug( 'post', 'about-us', 'fr_FR', 'a-propos' );
		$this->pages_answer(
			array(
				'/fr/produits/stool/'   => array( 'status' => 404 ),
				'/fr/company/a-propos/' => array( 'status' => 404 ),
			)
		);

		$out = $this->tpi_cli( 'verify', array( 'ids' => $stool . ',' . $this->run_ids['about'] ) );

		$this->assertMatchesRegularExpression( '#/fr/company/a-propos/.*status#', $out, 'Control: an unlisted loss is reported' );
		$this->assertStringNotContainsString( '/fr/produits/', $out );
	}

	/**
	 * A head TranslatePress prints in the source language is expected as its dictionary translation.
	 *
	 * @spec TPI-46
	 * @group seo
	 */
	public function test_verify_expects_the_dictionary_translation_of_seo_values(): void {
		$title       = 'Wool from Patan - My Shop';
		$description = "Visit our shop's workshop.";
		$this->dictionary(
			array(
				array(
					'original'   => 'About us',
					'translated' => 'À propos',
				),
				array(
					'original'   => $title,
					'translated' => 'Laine de Patan - My Shop',
				),
				array(
					'original'   => $description,
					'translated' => 'Visitez notre atelier.',
				),
			)
		);
		$this->tpi_cli( 'run', array( 'ids' => (string) $this->run_ids['about'] ) );
		$this->assertGreaterThan( 0, $this->tpi_translation( $this->run_ids['about'] ), 'Fixture: the page is imported.' );
		$ids = array( 'ids' => (string) $this->run_ids['about'] );

		$this->seo_pages( array( $title, $description ), array( 'Laine de Patan - My Shop', 'Visitez notre atelier.' ) );
		$out = $this->tpi_cli( 'verify', $ids );
		$this->assertSame( 0, $this->run_exit, 'The imported values are no difference. ' . $out );

		$this->seo_pages( array( $title, $description ), array( $title, $description ) );
		$out = $this->tpi_cli( 'verify', $ids );
		$this->assertSame( 1, $this->run_exit, 'A page that lost them is. ' . $out );
		$this->assertStringContainsString( ' title: TranslatePress', $out );
		$this->assertStringContainsString( ' description: TranslatePress', $out );
	}

	/**
	 * A TranslatePress hreflang URL TranslatePress never served is compared by language code only;
	 * a missing language is still a difference.
	 *
	 * @spec TPI-57
	 * @group seo
	 */
	public function test_hreflang_with_an_unserved_translatepress_url_is_no_difference(): void {
		$about = $this->run_ids['about'];
		$fr    = $this->french( $about );
		wp_update_post(
			array(
				'ID'        => $fr,
				'post_name' => 'a-propos',
			)
		);
		$this->tpi_slug( 'post', 'about-us', 'fr_FR', 'a-propos' );
		$en_url = (string) get_permalink( $about );
		$fr_url = (string) get_permalink( $fr );

		$links                 = static function ( array $set ): string {
			$out = '';
			foreach ( $set as $lang => $href ) {
				$out .= '<link rel="alternate" hreflang="' . esc_attr( $lang ) . '" href="' . esc_url( $href ) . '">';
			}
			return $out;
		};
		$page                  = static fn( string $title, string $hreflang ): string => '<!doctype html><html lang="fr-FR"><head><title>' . esc_html( $title ) . '</title>' . $hreflang . '</head><body><h1>' . esc_html( $title ) . '</h1></body></html>';
		$ids                   = array( 'ids' => (string) $about );
		TpImportFakes::$render = function ( string $context, string $url ) use ( $en_url, $fr_url, $links, $page ) {
			unset( $url );
			if ( 'tp' === $context ) {
				// Free TranslatePress prints the path it renders (the French one) for every language (#180):
				// the English URL it prints was never served and is not in the address map.
				return $page(
					'À propos',
					$links(
						array(
							'en' => home_url( '/company/a-propos/' ),
							'fr' => $fr_url,
						)
					)
				);
			}
			return $page(
				'À propos',
				$links(
					array(
						'en' => $en_url,
						'fr' => $fr_url,
					)
				)
			);
		};

		$out = $this->tpi_cli( 'verify', $ids );
		$this->assertSame( 0, $this->run_exit, 'An unserved TranslatePress URL is no difference. ' . $out );
		$this->assertStringNotContainsString( 'hreflang:', $out );

		// Control: a language missing on the TranslatePress side is still a difference.
		TpImportFakes::$render = function ( string $context, string $url ) use ( $en_url, $fr_url, $links, $page ) {
			unset( $url );
			return 'tp' === $context
				? $page( 'À propos', $links( array( 'en' => home_url( '/company/a-propos/' ) ) ) )
				: $page(
					'À propos',
					$links(
						array(
							'en' => $en_url,
							'fr' => $fr_url,
						)
					)
				);
		};
		$out                   = $this->tpi_cli( 'verify', $ids );
		$this->assertSame( 1, $this->run_exit, $out );
		$this->assertStringContainsString( 'hreflang:', $out );
	}

	/**
	 * A value both sides print identically is no difference when it is itself a dictionary
	 * translation; the source-language case of TPI-46 is still a difference.
	 *
	 * @spec TPI-58
	 * @group seo
	 */
	public function test_identical_printed_values_are_no_difference_unless_source(): void {
		$this->dictionary(
			array(
				array(
					'original'   => 'Journal',
					'translated' => 'Le Journal',
				),
				array(
					'original'   => 'Le Journal',
					'translated' => 'Journal traduit',
				),
				array(
					'original'   => 'About us',
					'translated' => 'À propos',
				),
			)
		);
		$about = $this->run_ids['about'];
		$this->tpi_cli( 'run', array( 'ids' => (string) $about ) );
		$ids = array( 'ids' => (string) $about );

		// Both print 'Le Journal', which is already a translation: its other dictionary row must not count.
		$this->seo_pages( array( 'Le Journal', 'Text' ), array( 'Le Journal', 'Text' ) );
		$out = $this->tpi_cli( 'verify', $ids );
		$this->assertSame( 0, $this->run_exit, 'Identical values are no difference. ' . $out );
		$this->assertStringNotContainsString( ' title:', $out );

		// Control (TPI-46): both print the source title, which the dictionary does translate.
		$this->seo_pages( array( 'About us', 'Text' ), array( 'About us', 'Text' ) );
		$out = $this->tpi_cli( 'verify', $ids );
		$this->assertSame( 1, $this->run_exit, $out );
		$this->assertMatchesRegularExpression( '/title: TranslatePress "About us".*expected "À propos"/', $out, 'The line names the expected translation instead of printing the same value twice.' );
	}

	/**
	 * `--compare-text` catches English-only header/footer chrome when the head fields match; without
	 * it the same pages pass (TPI-20). Control: identical visible text passes with the flag.
	 *
	 * @spec TPI-20
	 * @group seo
	 */
	public function test_compare_text_catches_untranslated_page_chrome(): void {
		$about = $this->run_ids['about'];
		$this->french( $about );
		$ids                   = array( 'ids' => (string) $about );
		TpImportFakes::$render = static function ( string $context, string $url ) {
			unset( $url );
			$chrome = 'tp' === $context ? 'Boutique' : 'Shop';
			return '<!doctype html><html lang="fr-FR"><head><title>Page</title><meta name="description" content="Text"></head><body><header>' . esc_html( $chrome ) . '</header><main><h1>Page</h1></main></body></html>';
		};

		$out = $this->tpi_cli( 'verify', $ids );
		$this->assertSame( 0, $this->run_exit, 'Head fields alone still pass without the flag. ' . $out );

		$out = $this->tpi_cli( 'verify', $ids + array( 'compare-text' => true ) );
		$this->assertSame( 1, $this->run_exit, $out );
		$this->assertStringContainsString( 'text: visible text differs:', $out );
		$this->assertStringContainsString( 'Boutique', $out );
		$this->assertStringContainsString( 'Shop', $out );

		TpImportFakes::$render = static fn(): string => '<!doctype html><html lang="fr-FR"><head><title>Page</title><meta name="description" content="Text"></head><body><header>Shop</header><main><h1>Page</h1></main></body></html>';
		$out                   = $this->tpi_cli( 'verify', $ids + array( 'compare-text' => true ) );
		$this->assertSame( 0, $this->run_exit, 'Identical visible text passes. ' . $out );
	}

	/**
	 * Term-archive wording uses TranslatePress dictionary rows for a different translated term name
	 * and translated site name, while the term's own name stays the fallback (TPI-50).
	 *
	 * @spec TPI-50
	 * @group seo
	 */
	public function test_term_archive_translated_wording_and_site_name_from_dictionary_are_expected(): void {
		$this->set_permalink_structure( '/%postname%/' );
		add_permastruct( 'category', 'category/%category%' );
		add_permastruct( 'post_tag', 'tag/%post_tag%' );
		$source = $this->run_ids['wool'];
		$fr     = self::factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'Laine',
				'slug'     => 'laine',
			)
		);
		$this->assertIsInt( $fr );
		pll_set_term_language( $fr, 'fr' );
		pll_save_term_translations(
			array(
				'en' => $source,
				'fr' => $fr,
			)
		);
		$this->tpi_slug( 'term', 'wool', 'fr_FR', 'laine' );
		$this->dictionary(
			array(
				array(
					'original'   => 'Rochak Handknit',
					'translated' => 'Rochak Tricot',
				),
				array(
					'original'   => 'Wool Archive » Rochak Handknit',
					'translated' => 'Laine tricotée Archives » Rochak Tricot',
				),
			)
		);
		TpImportFakes::$render = static function ( string $context, string $url ): string {
			if ( str_contains( $url, '/fr/tag/laine/' ) ) {
				$title = 'tp' === $context ? 'Laine tricotée Archives » Rochak Tricot' : 'Laine Archives » Rochak Handknit';
				return '<!doctype html><html lang="fr-FR"><head><title>' . esc_html( $title ) . '</title><meta name="description" content=""></head><body><h1>Page</h1></body></html>';
			}
			return self::html( 'Page', 'Text' );
		};

		$out = $this->tpi_cli( 'verify', array() );
		$this->assertSame( 0, $this->run_exit, $out );
		$this->assertStringContainsString( 'Expected term-archive differences (not counted):', $out );
		$this->assertStringContainsString( '/fr/tag/laine/ title:', $out );
	}

	/**
	 * A dictionary row that merely mentions the term in prose is not a title-shaped alias and cannot
	 * hide an unrelated title change (TPI-50, issue #269).
	 *
	 * @spec TPI-50
	 * @group seo
	 */
	public function test_term_archive_prose_dictionary_row_does_not_hide_unrelated_title(): void {
		$this->set_permalink_structure( '/%postname%/' );
		add_permastruct( 'category', 'category/%category%' );
		add_permastruct( 'post_tag', 'tag/%post_tag%' );
		$source = $this->run_ids['wool'];
		$fr     = self::factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'Laine',
				'slug'     => 'laine',
			)
		);
		$this->assertIsInt( $fr );
		pll_set_term_language( $fr, 'fr' );
		pll_save_term_translations(
			array(
				'en' => $source,
				'fr' => $fr,
			)
		);
		$this->tpi_slug( 'term', 'wool', 'fr_FR', 'laine' );
		$this->dictionary(
			array(
				array(
					'original'   => 'Wool is great',
					'translated' => 'La laine est formidable',
				),
			)
		);
		TpImportFakes::$render = static function ( string $context, string $url ): string {
			if ( str_contains( $url, '/fr/tag/laine/' ) ) {
				$title = 'tp' === $context ? 'Wool Archives' : 'La laine est formidable Archives';
				return '<!doctype html><html lang="fr-FR"><head><title>' . esc_html( $title ) . '</title><meta name="description" content=""></head><body><h1>Page</h1></body></html>';
			}
			return self::html( 'Page', 'Text' );
		};

		$out = $this->tpi_cli( 'verify', array() );
		$this->assertSame( 1, $this->run_exit, $out );
		$this->assertStringContainsString( '/fr/tag/laine/ title: TranslatePress "Wool Archives", Polylang "La laine est formidable Archives"', $out );
	}

	/**
	 * With thousands of unrelated dictionary rows, term-archive verification uses targeted queries
	 * whose count stays constant rather than loading or scanning the whole table per comparison
	 * (TPI-50, issue #270).
	 *
	 * @spec TPI-50
	 * @group seo
	 */
	public function test_term_archive_dictionary_queries_stay_targeted_with_a_large_table(): void {
		$this->set_permalink_structure( '/%postname%/' );
		add_permastruct( 'category', 'category/%category%' );
		add_permastruct( 'post_tag', 'tag/%post_tag%' );
		$source = $this->run_ids['wool'];
		$fr     = self::factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'Laine',
				'slug'     => 'laine',
			)
		);
		$this->assertIsInt( $fr );
		pll_set_term_language( $fr, 'fr' );
		pll_save_term_translations(
			array(
				'en' => $source,
				'fr' => $fr,
			)
		);
		$this->tpi_slug( 'term', 'wool', 'fr_FR', 'laine' );
		$this->dictionary(
			array(
				array(
					'original'   => 'Rochak Handknit',
					'translated' => 'Rochak Tricot',
				),
				array(
					'original'   => 'Wool Archive » Rochak Handknit',
					'translated' => 'Laine tricotée Archives » Rochak Tricot',
				),
			)
		);
		TpImportFakes::$render = static function ( string $context, string $url ): string {
			if ( str_contains( $url, '/fr/tag/laine/' ) ) {
				$title = 'tp' === $context ? 'Laine tricotée Archives » Rochak Tricot' : 'Laine Archives » Rochak Handknit';
				return '<!doctype html><html lang="fr-FR"><head><title>' . esc_html( $title ) . '</title><meta name="description" content=""></head><body><h1>Page</h1></body></html>';
			}
			return self::html( 'Page', 'Text' );
		};
		$capture               = false;
		$queries               = array();
		$hook                  = static function ( $query ) use ( &$capture, &$queries ) {
			if ( $capture && is_string( $query ) && str_contains( $query, 'SELECT original, translated FROM' ) && str_contains( $query, 'trp_dictionary_' ) ) {
				$queries[] = $query;
			}
			return $query;
		};
		add_filter( 'query', $hook );

		$capture = true;
		$out     = $this->tpi_cli( 'verify', array() );
		$capture = false;
		$this->assertSame( 0, $this->run_exit, $out );
		$this->assertNotEmpty( $queries, 'Verify reads dictionary rows for the expected wording.' );
		$small_count = count( $queries );

		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		for ( $i = 0; $i < 2000; $i++ ) {
			$wpdb->insert(
				$wpdb->prefix . self::DICTIONARY_TABLE,
				array(
					'original'   => 'Unrelated filler row ' . $i,
					'translated' => 'Ligne de remplissage ' . $i,
					'status'     => 2,
				)
			);
		}
		// phpcs:enable

		$capture = true;
		$queries = array();
		$out     = $this->tpi_cli( 'verify', array() );
		$capture = false;
		remove_filter( 'query', $hook );
		$this->assertSame( 0, $this->run_exit, $out );
		$this->assertStringContainsString( '/fr/tag/laine/ title:', $out );
		$this->assertSame( $small_count, count( $queries ), 'Query count does not grow with unrelated dictionary rows.' );
		foreach ( $queries as $query ) {
			$this->assertMatchesRegularExpression( '/original (?:IN|LIKE)|translated IN|CHAR_LENGTH/', $query );
			$this->assertDoesNotMatchRegularExpression( "/WHERE status IN \\(1, 2, 3\\) AND translated <> '' ORDER BY id$/", $query );
		}
	}

	/**
	 * French dictionary rows in both the in-process translator and the dictionary table.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows: original, translated, status (default 2).
	 */
	private function dictionary( array $rows ): void {
		TpImportFakes::dict( 'fr_FR', $rows );
		global $wpdb;
		foreach ( $rows as $row ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->insert(
				$wpdb->prefix . self::DICTIONARY_TABLE,
				array(
					'original'   => (string) $row['original'],
					'translated' => (string) $row['translated'],
					'status'     => (int) ( $row['status'] ?? 2 ),
				)
			);
		}
	}

	/**
	 * A page.
	 *
	 * @param string $title       Title.
	 * @param string $description Meta description.
	 * @param string $canonical   Canonical URL, or none.
	 */
	private static function html( string $title, string $description, string $canonical = '' ): string {
		$link = '' === $canonical ? '' : '<link rel="canonical" href="' . esc_url( $canonical ) . '">';
		return '<!doctype html><html lang="fr-FR"><head><title>' . esc_html( $title ) . '</title><meta name="description" content="' . esc_attr( $description ) . '">' . $link . '</head><body><h1>' . esc_html( $title ) . '</h1></body></html>';
	}

	/**
	 * Every address answers with the same head, except those given; the requested paths are recorded.
	 *
	 * @param array<string, array<string, mixed>> $polylang Polylang's answers by path.
	 */
	private function pages_answer( array $polylang = array() ): void {
		$this->requested       = array(
			'tp'  => array(),
			'pll' => array(),
		);
		TpImportFakes::$render = function ( string $context, string $url ) use ( $polylang ) {
			$path                          = (string) wp_parse_url( $url, PHP_URL_PATH );
			$this->requested[ $context ][] = $path;
			if ( 'pll' === $context && isset( $polylang[ $path ] ) ) {
				return $polylang[ $path ];
			}
			return self::html( 'Page', 'Text' );
		};
	}

	/**
	 * Gives each side its own title and description. Nepali has no dictionary, so its pages keep
	 * TranslatePress's on both sides.
	 *
	 * @param array{0: string, 1: string} $tp  TranslatePress's.
	 * @param array{0: string, 1: string} $pll Polylang's.
	 */
	private function seo_pages( array $tp, array $pll ): void {
		TpImportFakes::$render = static function ( string $context, string $url ) use ( $tp, $pll ): string {
			$head = 'tp' === $context || str_contains( $url, '/ne/' ) ? $tp : $pll;
			return '<!doctype html><html lang="fr-FR"><head><title>' . esc_html( $head[0] ) . '</title><meta name="description" content="' . esc_attr( $head[1] ) . '"></head><body><h1>À propos</h1></body></html>';
		};
	}

	/**
	 * A French translation of a source post, with its own slug.
	 *
	 * @param int $id Source post.
	 */
	private function french( int $id ): int {
		$source = get_post( $id );
		$parent = $source->post_parent > 0 ? (int) pll_get_post( $source->post_parent, 'fr' ) : 0;
		$fr     = self::factory()->post->create(
			array(
				'post_type'   => $source->post_type,
				'post_status' => 'publish',
				'post_name'   => $source->post_name . '-fr',
				'post_title'  => $source->post_title,
				'post_parent' => $parent,
			)
		);
		pll_set_post_language( $fr, 'fr' );
		pll_save_post_translations(
			array(
				'en' => $id,
				'fr' => $fr,
			)
		);
		return $fr;
	}

	/**
	 * `about-us` imported as `a-propos`, then renamed, so its TranslatePress address
	 * `/fr/company/a-propos/` differs from its permalink. Returns the source.
	 */
	private function renamed_about(): int {
		$this->tpi_slug( 'post', 'about-us', 'fr_FR', 'a-propos' );
		$ids = $this->run_ids['company'] . ',' . $this->run_ids['about'];
		$out = $this->tpi_cli( 'run', array( 'ids' => $ids ) );
		$this->assertSame( 0, $this->run_exit, $out );
		$fr = $this->tpi_translation( $this->run_ids['about'] );
		wp_update_post(
			array(
				'ID'        => $fr,
				'post_name' => 'qui',
			)
		);
		$this->assertStringNotContainsString( 'a-propos', (string) get_permalink( $fr ), 'fixture: renamed' );
		return $this->run_ids['about'];
	}
}
