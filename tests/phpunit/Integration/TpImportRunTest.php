<?php
/**
 * Runs `wp cfpll tp-import plan|run|undo` in this process (docs/specs/tp-import.md). The Playwright
 * tests run the same criteria through real WP-CLI processes; these run the command's own code under
 * PHPUnit, with the TranslatePress context's extraction done in this process (see TpImportFakes).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Options;
use CompanionForPolylang\Tests\Fixtures\TpImportFakes;
use CompanionForPolylang\Tests\Fixtures\TpImportRunSite;
use WP_UnitTestCase;

/**
 * In-process runs of the import.
 */
class TpImportRunTest extends WP_UnitTestCase {

	use TpImportRunSite;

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
	}

	/**
	 * Restores Polylang.
	 */
	public function tear_down(): void {
		$this->tpi_run_tear_down();
		parent::tear_down();
	}

	/**
	 * `plan` prints the languages and their Polylang match, what it would translate, the slug
	 * translations, and no blocking problem; it writes nothing.
	 *
	 * @spec TPI-01
	 * @group pending
	 */
	public function test_plan_prints_languages_counts_and_slugs_and_writes_nothing(): void {
		$this->tpi_slug( 'post', 'about-us', 'fr_FR', 'a-propos' );
		$before = $this->tpi_counts();

		$out = $this->tpi_cli( 'plan', array( 'ids' => implode( ',', array( $this->run_ids['company'], $this->run_ids['about'], $this->run_ids['story'] ) ) ) );

		$this->assertSame( 0, $this->run_exit, $out );
		$this->assertMatchesRegularExpression( '/fr_FR\s+fr\s+→ Polylang fr/u', $out );
		$this->assertMatchesRegularExpression( '/ne_NP\s+ne\s+→ Polylang ne/u', $out );
		$this->assertMatchesRegularExpression( '/page: 2\b/', $out );
		$this->assertMatchesRegularExpression( '/post: 1\b/', $out );
		$this->assertStringContainsString( 'Slug translations:', $out );
		$this->assertStringContainsString( 'No blocking problem.', $out );
		$this->assertSame( $before, $this->tpi_counts(), 'plan writes nothing' );
		$this->assertSame( array(), TpImportFakes::$commands, 'plan starts no TranslatePress context' );
	}

	/**
	 * A TranslatePress language Polylang has under another slug stops `run` with the exact name,
	 * locale and slug to create, and nothing is written.
	 *
	 * @spec TPI-02
	 * @group pending
	 */
	public function test_a_language_mismatch_stops_run_and_names_the_language_to_create(): void {
		$settings                       = get_option( 'trp_settings' );
		$settings['url-slugs']['ne_NP'] = 'np';
		update_option( 'trp_settings', $settings );
		$before = $this->tpi_counts();

		$out = $this->tpi_cli( 'run', array( 'ids' => (string) $this->run_ids['about'] ) );

		$this->assertSame( 1, $this->run_exit, $out );
		$this->assertStringContainsString( 'ne_NP', $out );
		$this->assertStringContainsString( 'slug np', $out );
		$this->assertStringContainsString( 'Polylang has it under the slug ne', $out );
		$this->assertSame( $before, $this->tpi_counts(), 'nothing is written' );
		$this->assertSame( 0, $this->tpi_translation( $this->run_ids['about'] ) );
	}

	/**
	 * With Polylang syncing custom fields, `run` stops and names the option; `--no-meta` runs.
	 *
	 * @spec TPI-03
	 * @group pending
	 */
	public function test_post_meta_sync_stops_run_unless_no_meta(): void {
		PLL()->options['sync'] = array_merge( (array) PLL()->options['sync'], array( 'post_meta' ) );
		TpImportFakes::dict(
			'fr_FR',
			array(
				array(
					'original'   => 'About us',
					'translated' => 'À propos',
				),
			)
		);

		$out = $this->tpi_cli( 'run', array( 'ids' => (string) $this->run_ids['about'] ) );
		$this->assertSame( 1, $this->run_exit, $out );
		$this->assertStringContainsString( 'post_meta', $out );
		$this->assertSame( 0, $this->tpi_translation( $this->run_ids['about'] ), 'nothing is written' );

		$out = $this->tpi_cli(
			'run',
			array(
				'ids'  => (string) $this->run_ids['about'],
				'meta' => false,
			)
		);
		$this->assertSame( 0, $this->run_exit, $out );
		$this->assertSame( 'À propos', get_the_title( $this->tpi_translation( $this->run_ids['about'] ) ) );
	}

	/**
	 * A translated page lands in the source's translation group with the source's fields, its French
	 * parent, its TranslatePress slug, its custom fields and its template; a post gets its French terms.
	 *
	 * @spec TPI-04
	 * @group pending
	 */
	public function test_a_translated_page_keeps_the_source_fields_parent_and_terms(): void {
		TpImportFakes::dict(
			'fr_FR',
			array(
				array(
					'original'   => 'About us',
					'translated' => 'À propos',
				),
				array(
					'original'   => 'Who we are.',
					'translated' => 'Qui nous sommes.',
				),
				array(
					'original'   => 'Company',
					'translated' => 'Entreprise',
				),
				array(
					'original'   => 'Our story',
					'translated' => 'Notre histoire',
				),
				array(
					'original'   => 'Raw materials',
					'translated' => 'Matières premières',
				),
			)
		);
		$this->tpi_slug( 'post', 'about-us', 'fr_FR', 'a-propos' );

		$out = $this->tpi_cli( 'run', array( 'ids' => implode( ',', array( $this->run_ids['company'], $this->run_ids['about'], $this->run_ids['story'] ) ) ) );
		$this->assertSame( 0, $this->run_exit, $out );
		$this->assertStringContainsString( 'Success: Import done.', $out );

		$source = get_post( $this->run_ids['about'] );
		$fr     = get_post( $this->tpi_translation( $this->run_ids['about'] ) );
		$this->assertInstanceOf( \WP_Post::class, $fr );
		$this->assertSame( 'fr', pll_get_post_language( $fr->ID ) );
		$this->assertSame( $this->run_ids['about'], (int) pll_get_post( $fr->ID, 'en' ), 'same translation group' );
		$this->assertSame( 'À propos', $fr->post_title );
		$this->assertSame( "<!-- wp:paragraph -->\n<p>Qui nous sommes.</p>\n<!-- /wp:paragraph -->", $fr->post_content );
		$this->assertSame( 'a-propos', $fr->post_name );
		$this->assertSame( 'page', $fr->post_type );
		$this->assertSame( 'publish', $fr->post_status );
		$this->assertSame( 3, $fr->menu_order );
		$this->assertSame( $source->post_date, $fr->post_date );
		$this->assertSame( $source->post_author, $fr->post_author );
		$this->assertSame( $this->tpi_translation( $this->run_ids['company'] ), $fr->post_parent, 'the French parent' );
		$this->assertSame( 'page-no-title', get_post_meta( $fr->ID, '_wp_page_template', true ) );
		$this->assertSame( '+977 1 555', get_post_meta( $fr->ID, 'phone', true ), 'other custom fields are copied' );

		$story = $this->tpi_translation( $this->run_ids['story'] );
		$raw   = (int) pll_get_term( $this->run_ids['raw'], 'fr' );
		$this->assertGreaterThan( 0, $raw, 'the French category exists' );
		$this->assertSame( array( $raw ), wp_get_object_terms( $story, 'category', array( 'fields' => 'ids' ) ) );
		$this->assertSame( array( (int) pll_get_term( $this->run_ids['wool'], 'fr' ) ), wp_get_object_terms( $story, 'post_tag', array( 'fields' => 'ids' ) ) );
		$this->assertSame( 'Matières premières', get_term( $raw )->name );
	}

	/**
	 * A field without a translation keeps the English value; the translation is still created and the
	 * summary counts the misses.
	 *
	 * @spec TPI-09
	 * @group pending
	 */
	public function test_untranslated_fields_stay_english_and_are_counted(): void {
		TpImportFakes::dict(
			'fr_FR',
			array(
				array(
					'original'   => 'Our story',
					'translated' => 'Notre histoire',
				),
			)
		);

		$out = $this->tpi_cli( 'run', array( 'ids' => (string) $this->run_ids['story'] ) );

		$this->assertSame( 0, $this->run_exit, $out );
		$fr = get_post( $this->tpi_translation( $this->run_ids['story'] ) );
		$this->assertSame( 'Notre histoire', $fr->post_title );
		$this->assertSame( get_post( $this->run_ids['story'] )->post_content, $fr->post_content, 'English content kept' );
		$this->assertSame( 'Since 1999.', $fr->post_excerpt );
		$this->assertMatchesRegularExpression( '/post ' . $this->run_ids['story'] . ' \(fr\): 2 \(post_content, post_excerpt\)/', $out );
		$this->assertGreaterThan( 0, $this->tpi_translation( $this->run_ids['story'], 'ne' ), 'created even with nothing translated' );
	}

	/**
	 * A category gets its TranslatePress slug, its name and the French parent; a term Polylang already
	 * created is reused; with no TranslatePress slug and shared slugs off, the term gets `-fr`.
	 *
	 * @spec TPI-11
	 * @group pending
	 */
	public function test_terms_get_their_slug_name_and_french_parent(): void {
		$existing = self::factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'Laine',
				'slug'     => 'laine',
			)
		);
		pll_set_term_language( $existing, 'fr' );
		pll_save_term_translations(
			array(
				'en' => $this->run_ids['wool'],
				'fr' => $existing,
			)
		);
		$stored                        = get_option( Options::OPTION_NAME );
		$stored['slug']['share_slugs'] = false;
		update_option( Options::OPTION_NAME, $stored );
		TpImportFakes::dict(
			'fr_FR',
			array(
				array(
					'original'   => 'Raw materials',
					'translated' => 'Matières premières',
				),
				array(
					'original'   => 'Materials',
					'translated' => 'Matériaux',
				),
				array(
					'original'   => 'Wool',
					'translated' => 'Laine fine',
				),
			)
		);
		$this->tpi_slug( 'term', 'raw-materials', 'fr_FR', 'matieres-premieres' );

		$out = $this->tpi_cli( 'run', array( 'ids' => (string) $this->run_ids['story'] ) );
		$this->assertSame( 0, $this->run_exit, $out );

		$raw       = get_term( (int) pll_get_term( $this->run_ids['raw'], 'fr' ) );
		$materials = get_term( (int) pll_get_term( $this->run_ids['materials'], 'fr' ) );
		$this->assertInstanceOf( \WP_Term::class, $raw );
		$this->assertSame( 'matieres-premieres', $raw->slug );
		$this->assertSame( 'Matières premières', $raw->name );
		$this->assertSame( $materials->term_id, $raw->parent, 'the French parent' );
		// Polylang's admin term filters add `-fr`; PHPUnit does not load them, so only uniqueness is checked here
		// (Playwright checks the exact slug).
		$this->assertStringStartsWith( 'materials-', $materials->slug, 'no TranslatePress slug, not shared: made unique' );
		$this->assertSame( $existing, (int) pll_get_term( $this->run_ids['wool'], 'fr' ), 'the term Polylang created is reused' );
		$this->assertSame( 'Laine fine', get_term( $existing )->name );
	}

	/**
	 * A TranslatePress slug over 200 bytes is not cut: the translation keeps the source's slug and
	 * the old slug is stored for the redirect.
	 *
	 * @spec TPI-12
	 * @group seo
	 * @group pending
	 */
	public function test_a_slug_over_200_bytes_keeps_the_source_slug_and_is_stored(): void {
		$long = str_repeat( '%c3%a9t%c3%a9-', 20 ) . 'fin';
		$this->assertGreaterThan( 200, strlen( $long ), 'fixture: over 200 bytes' );
		$this->tpi_slug( 'post', 'our-story', 'fr_FR', $long );

		$plan = $this->tpi_cli( 'plan', array( 'ids' => (string) $this->run_ids['story'] ) );
		$this->assertStringContainsString( 'URL changes:', $plan );
		$this->assertStringContainsString( (string) $this->run_ids['story'], $plan, 'plan lists the URL change' );

		$out = $this->tpi_cli( 'run', array( 'ids' => (string) $this->run_ids['story'] ) );
		$this->assertSame( 0, $this->run_exit, $out );
		$fr = $this->tpi_translation( $this->run_ids['story'] );
		$this->assertSame( 'our-story', get_post_field( 'post_name', $fr ) );
		$this->assertSame( $long, get_post_meta( $fr, '_cfpll_tpi_legacy_slug', true ) );
	}

	/**
	 * TranslatePress's translated bases go to SLUG and its pagination word to `cfpll_tpi_pagination`;
	 * existing bases are kept, and rewrite rules are generated once.
	 *
	 * @spec TPI-15
	 * @spec TPI-13
	 * @group seo
	 * @group pending
	 */
	public function test_bases_and_pagination_word_are_written_once(): void {
		$stored                  = get_option( Options::OPTION_NAME );
		$stored['slug']['bases'] = array( 'post_type:product' => array( 'fr' => 'produits' ) );
		update_option( Options::OPTION_NAME, $stored );
		$this->tpi_slug( 'taxonomy', 'category', 'fr_FR', 'categorie' );
		$this->tpi_slug( 'other', 'page', 'fr_FR', 'pagina' );
		$this->slug_reset_rebuilds();

		$out = $this->tpi_cli( 'run', array( 'ids' => (string) $this->run_ids['about'] ) );

		$this->assertSame( 0, $this->run_exit, $out );
		$bases = Options::raw()['slug']['bases'];
		$this->assertSame( array( 'fr' => 'categorie' ), $bases['taxonomy:category'] );
		$this->assertSame( array( 'fr' => 'produits' ), $bases['post_type:product'], 'existing entries are kept' );
		$this->assertSame( array( 'fr' => 'pagina' ), get_option( 'cfpll_tpi_pagination' ) );
		$this->assertLessThanOrEqual( 1, $this->slug_rebuilds, 'rewrite rules generated at most once' );
	}

	/**
	 * A TranslatePress slug a post of the same type uses in another language is shared with shared
	 * slugs on.
	 *
	 * @spec TPI-16
	 * @group pending
	 */
	public function test_a_slug_used_in_another_language_is_shared_with_share_slugs_on(): void {
		$this->tpi_post(
			array(
				'post_name'  => 'news',
				'post_title' => 'News',
			)
		);
		$this->tpi_slug( 'post', 'our-story', 'fr_FR', 'news' );

		$out = $this->tpi_cli( 'run', array( 'ids' => (string) $this->run_ids['story'] ) );

		$this->assertSame( 0, $this->run_exit, $out );
		$fr = $this->tpi_translation( $this->run_ids['story'] );
		$this->assertSame( 'news', get_post_field( 'post_name', $fr ), 'shared with the English post news' );
		$this->assertSame( '', get_post_meta( $fr, '_cfpll_tpi_legacy_slug', true ) );
	}

	/**
	 * With shared slugs off, the slug is made unique and the old one is stored for the redirect.
	 *
	 * @spec TPI-16
	 * @group pending
	 */
	public function test_a_slug_used_in_another_language_is_made_unique_with_share_slugs_off(): void {
		$stored                        = get_option( Options::OPTION_NAME );
		$stored['slug']['share_slugs'] = false;
		update_option( Options::OPTION_NAME, $stored );
		$this->tpi_post(
			array(
				'post_name'  => 'news',
				'post_title' => 'News',
			)
		);
		$this->tpi_slug( 'post', 'our-story', 'fr_FR', 'news' );

		$plan = $this->tpi_cli( 'plan', array( 'ids' => (string) $this->run_ids['story'] ) );
		$this->assertMatchesRegularExpression( '#post ' . $this->run_ids['story'] . ' \(fr\): /fr/…/news/#u', $plan, 'plan lists the URL change' );

		$out = $this->tpi_cli( 'run', array( 'ids' => (string) $this->run_ids['story'] ) );
		$this->assertSame( 0, $this->run_exit, $out );
		$fr = $this->tpi_translation( $this->run_ids['story'] );
		$this->assertGreaterThan( 0, $fr, 'Control: the translation exists' );
		$this->assertNotSame( 'news', get_post_field( 'post_name', $fr ), 'made unique' );
		$this->assertSame( 'news', get_post_meta( $fr, '_cfpll_tpi_legacy_slug', true ) );
	}

	/**
	 * A second run updates in place; a translation edited since is skipped and listed, unless
	 * `--overwrite-edited`. A dry run writes nothing.
	 *
	 * @spec TPI-18
	 * @group pending
	 */
	public function test_a_second_run_updates_in_place_and_skips_edited_translations(): void {
		TpImportFakes::dict(
			'fr_FR',
			array(
				array(
					'original'   => 'About us',
					'translated' => 'À propos',
				),
			)
		);
		$ids = array( 'ids' => (string) $this->run_ids['about'] );
		$this->tpi_cli( 'run', $ids );
		$fr = $this->tpi_translation( $this->run_ids['about'] );
		$this->assertGreaterThan( 0, $fr );
		$before = $this->tpi_counts();

		TpImportFakes::dict(
			'fr_FR',
			array(
				array(
					'original'   => 'About us',
					'translated' => 'À propos de nous',
				),
			)
		);
		$dry = $this->tpi_cli( 'run', $ids + array( 'dry-run' => true ) );
		$this->assertStringContainsString( 'Dry run', $dry );
		$this->assertSame( 'À propos', get_the_title( $fr ), 'a dry run writes nothing' );

		$out = $this->tpi_cli( 'run', $ids );
		$this->assertSame( 0, $this->run_exit, $out );
		$this->assertSame( $before, $this->tpi_counts(), 'nothing created' );
		$this->assertSame( $fr, $this->tpi_translation( $this->run_ids['about'] ), 'updated in place' );
		$this->assertSame( 'À propos de nous', get_the_title( $fr ) );

		global $wpdb;
		// Edited by hand a minute after the run.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_title'        => 'Édité',
				'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', time() + 60 ),
				'post_modified'     => gmdate( 'Y-m-d H:i:s', time() + 60 ),
			),
			array( 'ID' => $fr )
		);
		clean_post_cache( $fr );
		TpImportFakes::dict(
			'fr_FR',
			array(
				array(
					'original'   => 'About us',
					'translated' => 'Qui sommes-nous',
				),
			)
		);
		$out = $this->tpi_cli( 'run', $ids );
		$this->assertSame( 'Édité', get_the_title( $fr ), 'an edited translation is skipped' );
		$this->assertStringContainsString( (string) $fr, $out, 'and listed' );

		$this->tpi_cli( 'run', $ids + array( 'overwrite-edited' => true ) );
		$this->assertSame( 'Qui sommes-nous', get_the_title( $fr ) );
	}

	/**
	 * `undo` deletes what runs created and takes it out of its group; a translation that existed before,
	 * the sources and pre-existing terms stay.
	 *
	 * @spec TPI-19
	 * @group pending
	 */
	public function test_undo_removes_only_what_runs_created(): void {
		$before = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_title'  => 'Entreprise',
				'post_status' => 'publish',
			)
		);
		pll_set_post_language( $before, 'fr' );
		pll_save_post_translations(
			array(
				'en' => $this->run_ids['company'],
				'fr' => $before,
			)
		);
		TpImportFakes::dict(
			'fr_FR',
			array(
				array(
					'original'   => 'Our story',
					'translated' => 'Notre histoire',
				),
			)
		);
		$out = $this->tpi_cli( 'run', array( 'ids' => implode( ',', array( $this->run_ids['company'], $this->run_ids['story'] ) ) ) );
		$this->assertStringContainsString( (string) $before, $out, 'the existing translation is skipped and listed' );
		$story = $this->tpi_translation( $this->run_ids['story'] );
		$this->assertGreaterThan( 0, $story, 'Control: the run created the French post' );
		$term = (int) pll_get_term( $this->run_ids['raw'], 'fr' );
		$this->assertGreaterThan( 0, $term, 'Control: and the French category' );

		$dry = $this->tpi_cli( 'undo', array( 'dry-run' => true ) );
		$this->assertStringContainsString( 'Dry run', $dry );
		$this->assertInstanceOf( \WP_Post::class, get_post( $story ), 'a dry run deletes nothing' );

		$out = $this->tpi_cli( 'undo' );
		$this->assertSame( 0, $this->run_exit, $out );
		$this->assertNull( get_post( $story ) );
		$this->assertNotInstanceOf( \WP_Term::class, get_term( $term ) );
		$this->assertSame( 0, $this->tpi_translation( $this->run_ids['story'] ) );
		$this->assertSame( array( 'en' => $this->run_ids['story'] ), pll_get_post_translations( $this->run_ids['story'] ), 'no group of one left' );
		$this->assertSame( $before, $this->tpi_translation( $this->run_ids['company'] ), 'the pre-existing translation stays' );
		$this->assertInstanceOf( \WP_Post::class, get_post( $this->run_ids['story'] ) );
	}
}
