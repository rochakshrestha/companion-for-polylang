<?php
/**
 * Term archives in `verify` and term URL changes in `plan` (docs/specs/tp-import-term-verify.md,
 * TPI-49 to TPI-52). Runs the command's own code in this process, with the rendered pages given by
 * the test (see TpImportFakes).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Modules\Tpi\Renderer;
use CompanionForPolylang\Tests\Fixtures\TpImportFakes;
use CompanionForPolylang\Tests\Fixtures\TpImportRunSite;
use WP_UnitTestCase;

/**
 * Term archive verification and term URL-change listing.
 */
class TpImportTermVerifyTest extends WP_UnitTestCase {

	use TpImportRunSite;

	/**
	 * Paths requested in each context: `tp` and `pll`.
	 *
	 * @var array<string, list<string>>
	 */
	private array $requested = array();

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
		$this->set_permalink_structure( '/%postname%/' );
		// set_permalink_structure() reinitializes the rewrite object, which drops the permastructs
		// register_taxonomy() added at init; a real site has them, so add them back.
		add_permastruct( 'category', 'category/%category%' );
		add_permastruct( 'post_tag', 'tag/%post_tag%' );
		TpImportFakes::$child_only = true;
		$this->requested           = array();
	}

	/**
	 * Restores Polylang and the pagination setting.
	 */
	public function tear_down(): void {
		delete_option( 'cfpll_tpi_pagination' );
		$this->tpi_run_tear_down();
		parent::tear_down();
	}

	/**
	 * Every translated term archive is rendered in both contexts and counts in the summary.
	 *
	 * @spec TPI-49
	 * @group seo
	 */
	public function test_verify_renders_translated_term_archives(): void {
		$this->pages_answer();
		$before = $this->checked( $this->tpi_cli( 'verify', array() ) );

		$fr = $this->term_translation( $this->run_ids['wool'] );
		$this->tpi_slug( 'term', 'wool', 'fr_FR', 'laine' );
		$this->pages_answer();
		$out = $this->tpi_cli( 'verify', array() );

		$pll_path = $this->term_path( $fr );
		$this->assertContains( $pll_path, $this->requested['pll'], 'The Polylang term archive is rendered.' );
		$this->assertNotEmpty(
			array_filter( $this->requested['tp'], static fn( string $path ): bool => str_contains( $path, 'laine' ) ),
			'The TranslatePress term archive is rendered at its translated slug.'
		);
		$this->assertSame( $before + 1, $this->checked( $out ), 'The term archive adds one checked URL.' );
		$this->assertSame( 0, $this->run_exit, 'Control: the post and page checks still pass. ' . $out );
	}

	/**
	 * A difference in a term archive is a line naming the archive URL and the field; a matching
	 * archive is no line.
	 *
	 * @spec TPI-50
	 * @group seo
	 */
	public function test_a_term_archive_difference_is_reported() {
		$fr       = $this->term_translation( $this->run_ids['raw'] );
		$pll_path = $this->term_path( $fr );

		$this->pages_answer();
		$out = $this->tpi_cli( 'verify', array() );
		$this->assertSame( 0, $this->run_exit, 'Matching archives: no difference. ' . $out );
		$this->assertStringNotContainsString( $pll_path . ' title:', $out );

		$this->pages_answer(
			array(
				$pll_path => array(
					'status' => 200,
					'html'   => self::html( 'Wrong title', 'Text' ),
				),
			)
		);
		$out = $this->tpi_cli( 'verify', array() );
		$this->assertSame( 1, $this->run_exit, $out );
		$this->assertStringContainsString( $pll_path . ' title: TranslatePress', $out );
	}

	/**
	 * A term whose TranslatePress archive address differs from its Polylang one is listed under URL
	 * changes with the taxonomy, the term ID and both addresses; a term whose addresses match is not.
	 *
	 * @spec TPI-51
	 * @group seo
	 */
	public function test_plan_lists_term_url_changes(): void {
		$fr = $this->term_translation( $this->run_ids['raw'], 'matiere' );
		$this->tpi_slug( 'term', 'raw-materials', 'fr_FR', 'matieres-premieres' );
		$this->tpi_slug( 'term', 'wool', 'fr_FR', 'laine' );
		$this->tpi_slug( 'term', 'wool', 'ne_NP', 'laine-ne' );
		$this->assertNotSame( get_term_link( $fr ), home_url( '/fr/category/matieres-premieres/' ), 'Fixture: the two addresses differ.' );

		$out = $this->tpi_cli( 'plan', array() );

		$this->assertStringContainsString( 'URL changes:', $out );
		$this->assertMatchesRegularExpression(
			'#category[^\n]*(?:' . $this->run_ids['raw'] . '|' . $fr . ')[^\n]*matieres-premieres#',
			$out,
			'The term URL change is listed with the taxonomy, the term ID and the TranslatePress address.'
		);

		// Control: the wool tag has a translated slug row whose predicted URL equals its TranslatePress URL.
		$this->assertStringNotContainsString( 'wool', $out );
	}

	/**
	 * Shared-slug term URL changes are listed for every language, including predicted URLs before
	 * the first run creates the translations.
	 *
	 * @spec TPI-51
	 * @group seo
	 */
	public function test_plan_lists_every_locale_for_shared_slug_terms_and_predicts_fresh_import(): void {
		$event = $this->tpi_term( 'post_tag', 'Event', 'event' );
		$this->tpi_slug( 'taxonomy', 'category', 'fr_FR', 'categorie' );

		$fresh = $this->tpi_cli( 'plan', array() );
		$this->assertSame( 0, $this->run_exit, $fresh );
		$this->assertStringContainsString( '/fr/tag/event/ shares the source term\'s slug', $fresh );
		$this->assertStringContainsString( '/ne/tag/event/ shares the source term\'s slug', $fresh );

		$fr = self::factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'Événement',
				'slug'     => 'event',
			)
		);
		pll_set_term_language( $fr, 'fr' );
		$ne = self::factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'कार्यक्रम',
				'slug'     => 'event',
			)
		);
		pll_set_term_language( $ne, 'ne' );
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $wpdb->terms, array( 'slug' => 'event' ), array( 'term_id' => $fr ) );
		$wpdb->update( $wpdb->terms, array( 'slug' => 'event' ), array( 'term_id' => $ne ) );
		// phpcs:enable
		clean_term_cache( $fr, 'post_tag' );
		clean_term_cache( $ne, 'post_tag' );
		pll_save_term_translations(
			array(
				'en' => $event,
				'fr' => $fr,
				'ne' => $ne,
			)
		);

		$out = $this->tpi_cli( 'plan', array() );
		$this->assertStringContainsString( '/fr/tag/event/ shares the source term\'s slug', $out );
		$this->assertStringContainsString( '/ne/tag/event/ shares the source term\'s slug', $out );

		$plugin = new \CompanionForPolylang\Plugin();
		$plan   = new \CompanionForPolylang\Modules\Tpi\Plan( $plugin->adapter(), array() );
		$source = get_term_link( $event );
		$this->assertIsString( $source );
		foreach ( array( $fr, $ne ) as $translation ) {
			$target = get_term_link( $translation );
			$this->assertIsString( $target );
			$this->assertTrue( $plan->lists_url_change( $source, $target ) );
		}
	}

	/**
	 * A term translation sharing the source slug and an empty source term are listed as URL changes;
	 * the plan helpers match encoded paths for both what and who.
	 *
	 * @spec TPI-51
	 * @group seo
	 */
	public function test_plan_lists_shared_slug_and_empty_term_url_changes(): void {
		global $wpdb;
		$shared_en = $this->tpi_term( 'post_tag', 'Shared', 'shared-tag' );
		$shared_fr = self::factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'Partagé',
				'slug'     => 'partage',
			)
		);
		pll_set_term_language( $shared_fr, 'fr' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $wpdb->terms, array( 'slug' => 'shared-tag' ), array( 'term_id' => $shared_fr ) );
		clean_term_cache( $shared_fr, 'post_tag' );
		pll_save_term_translations(
			array(
				'en' => $shared_en,
				'fr' => $shared_fr,
			)
		);

		$empty_en = $this->tpi_term( 'post_tag', 'Empty', 'empty-tag' );
		$empty_fr = self::factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'Vide',
				'slug'     => 'vide',
			)
		);
		pll_set_term_language( $empty_fr, 'fr' );
		pll_save_term_translations(
			array(
				'en' => $empty_en,
				'fr' => $empty_fr,
			)
		);

		$out = $this->tpi_cli( 'plan', array() );
		$this->assertStringContainsString( "shares the source term's slug", $out );
		$this->assertStringContainsString( 'empty term archive', $out );

		$plugin = new \CompanionForPolylang\Plugin();
		$plan   = new \CompanionForPolylang\Modules\Tpi\Plan( $plugin->adapter(), array() );
		$source = get_term_link( $shared_en );
		$target = get_term_link( $shared_fr );
		$this->assertIsString( $source );
		$this->assertIsString( $target );
		$this->assertTrue( $plan->lists_url_change( $source, $target ) );
		$this->assertTrue( $plan->mentions_url_change( $target ) );
		$this->assertFalse( $plan->lists_url_change( '', $target ) );
		$this->assertFalse( $plan->mentions_url_change( '' ) );
	}

	/**
	 * The translated pagination word of a term archive is requested under Polylang; a 301 to the
	/**
	 * Expected term-archive differences — a translated term name that TranslatePress printed in the
	 * source language and a language-pack archive label — are classified and not counted as failures.
	 *
	 * @spec TPI-50
	 * @group seo
	 */
	public function test_expected_term_archive_title_and_label_differences_are_classified(): void {
		$fr = $this->term_translation( $this->run_ids['wool'], 'laine' );
		wp_update_term( $fr, 'post_tag', array( 'name' => 'Laine' ) );
		$this->tpi_slug( 'term', 'wool', 'fr_FR', 'laine' );
		$this->assertSame( 'Laine', get_term( $fr )->name, 'Fixture: the French term has a translated name.' );
		TpImportFakes::$render = static function ( string $context, string $url ) {
			$title = 'Page';
			$h1    = 'Page';
			if ( str_contains( $url, '/tag/laine/' ) ) {
				$title = 'tp' === $context ? 'Wool Archives' : 'Laine Archives';
				$h1    = 'tp' === $context ? 'Tag: Wool' : 'Schlagwort: Laine';
			}
			return '<!doctype html><html lang="fr-FR"><head><title>' . esc_html( $title ) . '</title><meta name="description" content=""></head><body><h1>' . esc_html( $h1 ) . '</h1></body></html>';
		};

		$out = $this->tpi_cli( 'verify', array() );
		$this->assertSame( 0, $this->run_exit, $out );
		$this->assertStringContainsString( 'Expected term-archive differences (not counted):', $out );
		$this->assertStringContainsString( 'translated term name', $out );
		$this->assertStringContainsString( 'archive label wording', $out );

		TpImportFakes::$render = static function ( string $context, string $url ) {
			$title = str_contains( $url, '/tag/laine/' ) ? ( 'tp' === $context ? 'Wool' : 'Laine Archives' ) : 'Page';
			return '<!doctype html><html lang="fr-FR"><head><title>' . esc_html( $title ) . '</title><meta name="description" content=""></head><body><h1>Page</h1></body></html>';
		};
		$out                   = $this->tpi_cli( 'verify', array() );
		$this->assertSame( 0, $this->run_exit, $out );
		$this->assertStringContainsString( 'translated term name and archive suffix', $out );

		TpImportFakes::$render = static function ( string $context, string $url ) {
			$h1 = str_contains( $url, '/tag/laine/' ) ? ( 'tp' === $context ? 'Tag: Wool' : 'Schlagwort: Wool' ) : 'Page';
			return '<!doctype html><html lang="fr-FR"><head><title>Page</title><meta name="description" content=""></head><body><h1>' . esc_html( $h1 ) . '</h1></body></html>';
		};
		$out                   = $this->tpi_cli( 'verify', array() );
		$this->assertSame( 0, $this->run_exit, $out );
		$this->assertStringContainsString( 'archive label wording (language pack)', $out );
	}

	/**
	 * Term-archive wording classification is case-insensitive and understands archive label/suffix
	 * wording (`Wool Archiv` vs `Wolle Archives`); an unrelated title difference is still counted.
	 *
	 * @spec TPI-50
	 * @group seo
	 */
	public function test_term_archive_wording_is_case_insensitive_and_unrelated_titles_stay_counted(): void {
		$source = $this->run_ids['wool'];
		wp_update_term( $source, 'post_tag', array( 'name' => 'wool' ) );
		$fr = $this->term_translation( $source, 'wolle' );
		wp_update_term( $fr, 'post_tag', array( 'name' => 'Wolle' ) );
		$this->tpi_slug( 'term', 'wool', 'fr_FR', 'wolle' );
		$render                = static function ( string $context, string $url ): string {
			if ( str_contains( $url, '/tag/wolle/' ) ) {
				$title = 'tp' === $context ? 'Wool Archiv » Rochak Handknit' : 'Wolle Archives » Rochak Handknit';
				$h1    = 'tp' === $context ? 'Tag: Wool' : 'Schlagwort: Wolle';
				return '<!doctype html><html lang="fr-FR"><head><title>' . esc_html( $title ) . '</title><meta name="description" content=""></head><body><h1>' . esc_html( $h1 ) . '</h1></body></html>';
			}
			return self::html( 'Page', 'Text' );
		};
		TpImportFakes::$render = $render;

		$out = $this->tpi_cli( 'verify', array() );
		$this->assertSame( 0, $this->run_exit, $out );
		$this->assertStringContainsString( 'Expected term-archive differences (not counted):', $out );
		$this->assertStringContainsString( '/fr/tag/wolle/ title:', $out );

		TpImportFakes::$render = static function ( string $context, string $url ): string {
			if ( str_contains( $url, '/tag/wolle/' ) ) {
				$title = 'tp' === $context ? 'Wool Archiv » Rochak Handknit' : 'Wool News » Rochak Handknit';
				return '<!doctype html><html lang="fr-FR"><head><title>' . esc_html( $title ) . '</title><meta name="description" content=""></head><body><h1>' . esc_html( $title ) . '</h1></body></html>';
			}
			return self::html( 'Page', 'Text' );
		};

		$out = $this->tpi_cli( 'verify', array() );
		$this->assertSame( 1, $this->run_exit, $out );
		$this->assertStringContainsString( '/fr/tag/wolle/ title: TranslatePress "Wool Archiv', $out );
	}

	/**
	 * Generic label words and short term-name substrings outside the anchored archive structure do not
	 * hide real title differences: terms named Tag, Category, De and Wool with an extra label token or
	 * an unrelated word remain counted (TPI-50, issue #269).
	 *
	 * @spec TPI-50
	 * @group seo
	 */
	public function test_term_archive_classifier_keeps_unrelated_label_words_and_short_substrings_counted(): void {
		$source = $this->run_ids['wool'];
		$fr     = $this->term_translation( $source, 'wolle' );
		$this->tpi_slug( 'term', 'wool', 'fr_FR', 'wolle' );
		$cases = array(
			array( 'Tag', 'Tag', 'Tag Archives', 'Tag Archives Tag' ),
			array( 'Category', 'Category', 'Category Archives', 'Category Tag Archives' ),
			array( 'De', 'De', 'De Archives', 'Design Archives' ),
			array( 'Wool', 'Laine', 'Wool Archives', 'Woolen Archives' ),
			array( 'Wool', 'Laine', 'Wool Archives', 'Wool News Archives' ),
		);
		foreach ( $cases as $case ) {
			wp_update_term( $source, 'post_tag', array( 'name' => $case[0] ) );
			wp_update_term( $fr, 'post_tag', array( 'name' => $case[1] ) );
			$expected              = $case[2];
			$have                  = $case[3];
			TpImportFakes::$render = static function ( string $context, string $url ) use ( $expected, $have ): string {
				if ( str_contains( $url, '/tag/wolle/' ) ) {
					$title = 'tp' === $context ? $expected : $have;
					return '<!doctype html><html lang="fr-FR"><head><title>' . esc_html( $title ) . '</title><meta name="description" content=""></head><body><h1>Page</h1></body></html>';
				}
				return self::html( 'Page', 'Text' );
			};
			$out                   = $this->tpi_cli( 'verify', array() );
			$this->assertSame( 1, $this->run_exit, $case[0] . ' / ' . $have . ': ' . $out );
			$this->assertStringContainsString( '/fr/tag/wolle/ title: TranslatePress "' . $expected . '", Polylang "' . $have . '"', $out, $case[0] . ' / ' . $have . ' stays counted.' );
		}
	}

	/**
	 * The in-process renderer captures a redirect location even when WP-CLI's bootstrap guard filter
	 * (a `wp_redirect` callback returning false) runs first (TPI-20, TPI-44).
	 *
	 * @spec TPI-20
	 * @spec TPI-44
	 * @group seo
	 */
	public function test_renderer_captures_redirect_location_before_wp_cli_guard(): void {
		$target = home_url( '/fr/target/' );
		$guard  = static fn() => false;
		$redir  = static function () use ( $target ): void {
			wp_safe_redirect( $target, 301 );
		};
		add_filter( 'wp_redirect', $guard, 10 );
		add_action( 'template_redirect', $redir, 1 );
		$request_uri            = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ) : '';
		$_SERVER['REQUEST_URI'] = '/fr/tag/wolle/';
		try {
			$result = Renderer::render();
		} finally {
			remove_filter( 'wp_redirect', $guard, 10 );
			remove_action( 'template_redirect', $redir, 1 );
			$_SERVER['REQUEST_URI'] = $request_uri;
		}

		$this->assertSame( 301, $result['status'] );
		$this->assertSame( $target, $result['location'], 'The redirect target is kept despite the guard returning false.' );
	}

	/**
	 * An empty term archive's missing Polylang hreflang links are classified as expected; a
	 * non-empty archive missing them is still a difference.
	 *
	 * @spec TPI-50
	 * @group seo
	 */
	public function test_empty_term_archive_hreflang_difference_is_expected(): void {
		$empty = $this->tpi_term( 'post_tag', 'Empty', 'empty-tag' );
		$fr    = $this->term_translation( $empty, 'vide' );
		$this->tpi_slug( 'term', 'empty-tag', 'fr_FR', 'vide' );
		$this->assertSame( 0, (int) get_term( $fr )->count );
		TpImportFakes::$render = static function ( string $context, string $url ) {
			$links = '';
			if ( str_contains( $url, '/tag/vide/' ) && 'tp' === $context ) {
				$links = '<link rel="alternate" hreflang="en" href="' . esc_url( home_url( '/tag/empty-tag/' ) ) . '"><link rel="alternate" hreflang="fr" href="' . esc_url( home_url( '/fr/tag/vide/' ) ) . '">';
			}
			return '<!doctype html><html lang="fr-FR"><head><title>Empty</title><meta name="description" content="">' . $links . '</head><body><h1>Empty</h1></body></html>';
		};

		$out = $this->tpi_cli( 'verify', array() );
		$this->assertSame( 0, $this->run_exit, $out );
		$this->assertStringContainsString( 'empty term archive prints no Polylang hreflang links', $out );
	}

	/**
	 * TranslatePress redirecting a translated term archive to its source archive in the same language
	 * is a known term-archive behavior and not a Polylang status difference.
	 *
	 * @spec TPI-50
	 * @group seo
	 */
	public function test_term_archive_translatepress_source_redirect_is_no_difference(): void {
		$fr = $this->term_translation( $this->run_ids['raw'], 'matieres' );
		$this->tpi_slug( 'term', 'raw-materials', 'fr_FR', 'matieres' );
		$path                  = $this->term_path( $fr );
		TpImportFakes::$render = static function ( string $context, string $url ) {
			if ( str_contains( $url, '/category/matieres/' ) ) {
				if ( 'tp' === $context ) {
					return array(
						'status'   => 301,
						'location' => home_url( '/fr/category/raw-materials/' ),
						'html'     => '',
					);
				}
				return self::html( 'Matières', 'Text' );
			}
			return self::html( 'Page', 'Text' );
		};

		$out = $this->tpi_cli( 'verify', array() );
		$this->assertSame( 0, $this->run_exit, $out );
		$this->assertStringNotContainsString( $path . ' status:', $out );
	}

	/**
	 * The translated pagination word of a term archive is requested under Polylang; a 301 to the
	 * Polylang address is no difference, a 404 is a status difference.
	 *
	 * @spec TPI-52
	 * @group seo
	 */
	public function test_verify_checks_the_translated_term_pagination_address(): void {
		update_option( 'posts_per_page', 1 );
		$fr = $this->term_translation( $this->run_ids['wool'], 'laine' );
		$this->tpi_slug( 'term', 'wool', 'fr_FR', 'laine' );
		foreach ( array( 'First', 'Second' ) as $title ) {
			$id = $this->tpi_post( array( 'post_title' => $title ) );
			wp_set_object_terms( $id, array( $this->run_ids['wool'] ), 'post_tag' );
		}
		$this->tpi_slug( 'other', 'page', 'fr_FR', 'pagina' ); // TranslatePress's word for "page" (TPI-13), as plan reads it.
		$tp_page  = $this->term_path( $fr ) . 'pagina/2/';
		$pll_page = $this->term_path( $fr ) . 'page/2/';

		$this->pages_answer(
			array(
				$tp_page  => array(
					'status'   => 301,
					'location' => home_url( $pll_page ),
				),
				$pll_page => array( 'status' => 200 ),
			)
		);
		$out = $this->tpi_cli( 'verify', array() );
		$this->assertContains( $tp_page, $this->requested['pll'], 'The translated pagination address is requested under Polylang.' );
		$this->assertSame( 0, $this->run_exit, 'A 301 to the Polylang address is no difference. ' . $out );

		$this->pages_answer(
			array(
				$tp_page  => array( 'status' => 404 ),
				$pll_page => array( 'status' => 200 ),
			)
		);
		$out = $this->tpi_cli( 'verify', array() );
		$this->assertSame( 1, $this->run_exit, $out );
		$this->assertMatchesRegularExpression( '#' . preg_quote( $tp_page, '#' ) . '.*status#', $out );
	}

	/**
	 * A French translation of a term, linked to the source one.
	 *
	 * @param int    $source Source term.
	 * @param string $slug   French slug, or empty for the source slug with `-fr`.
	 */
	private function term_translation( int $source, string $slug = '' ): int {
		$term = get_term( $source );
		$this->assertInstanceOf( \WP_Term::class, $term, 'Fixture: the source term exists.' );
		$parent  = $term->parent > 0 ? $this->term_translation( (int) $term->parent ) : 0;
		$created = self::factory()->term->create(
			array(
				'taxonomy' => $term->taxonomy,
				'name'     => $term->name,
				'slug'     => '' === $slug ? $term->slug . '-fr' : $slug,
				'parent'   => $parent,
			)
		);
		$this->assertIsInt( $created );
		pll_set_term_language( $created, 'fr' );
		pll_save_term_translations(
			array(
				'en' => $source,
				'fr' => $created,
			)
		);
		$this->assertSame( $created, (int) pll_get_term( $source, 'fr' ), 'Fixture: the terms are linked.' );
		return $created;
	}

	/**
	 * The path of a term archive, as WordPress builds it.
	 *
	 * @param int $term Term.
	 */
	private function term_path( int $term ): string {
		$link = get_term_link( $term );
		$this->assertIsString( $link, 'Fixture: the term has an archive link.' );
		return (string) wp_parse_url( $link, PHP_URL_PATH );
	}

	/**
	 * The number of checked URLs in `verify`'s success line.
	 *
	 * @param string $out Output.
	 */
	private function checked( string $out ): int {
		$this->assertMatchesRegularExpression( '/\d+ translated URLs render the same\./', $out );
		preg_match( '/(\d+) translated URLs render the same\./', $out, $match );
		return (int) $match[1];
	}

	/**
	 * A page.
	 *
	 * @param string $title       Title.
	 * @param string $description Meta description.
	 */
	private static function html( string $title, string $description ): string {
		return '<!doctype html><html lang="fr-FR"><head><title>' . esc_html( $title ) . '</title><meta name="description" content="' . esc_attr( $description ) . '"></head><body><h1>' . esc_html( $title ) . '</h1></body></html>';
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
}
