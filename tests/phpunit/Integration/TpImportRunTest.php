<?php
/**
 * Runs `wp cfpll tp-import plan|run|undo` in this process (docs/specs/tp-import.md). The Playwright
 * tests run the same criteria through real WP-CLI processes; these run the command's own code under
 * PHPUnit, with the TranslatePress context's extraction done in this process (see TpImportFakes).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Modules\Tpi\Cache;
use CompanionForPolylang\Modules\Tpi\RenderCache;
use CompanionForPolylang\Modules\Tpi\Spawner;
use CompanionForPolylang\Modules\Tpi\Writer;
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
	 * `readiness` prints the cutover checklist status, known manual gates and open issues, and writes
	 * nothing.
	 *
	 * @spec TPI-01
	 */
	public function test_readiness_is_read_only_and_lists_cutover_gates(): void {
		$before = $this->tpi_counts();
		$out    = $this->tpi_cli( 'readiness', array( 'ids' => (string) $this->run_ids['story'] ) );
		$this->assertSame( 0, $this->run_exit, $out );
		$this->assertStringContainsString( 'TranslatePress migration readiness (read-only):', $out );
		$this->assertStringContainsString( 'PASS: plan finds no blocking problem', $out );
		$this->assertStringContainsString( 'no import run is recorded yet', $out );
		$this->assertStringContainsString( 'Manual cutover checklist', $out );
		$this->assertStringContainsString( 'Fluent Forms', $out );
		$this->assertStringContainsString( 'issues?q=is%3Aissue+is%3Aopen+TPI', $out );
		$this->assertSame( $before, $this->tpi_counts(), 'readiness writes nothing' );

		update_option(
			\CompanionForPolylang\Modules\Tpi\Writer::RUNS_OPTION,
			array(
				3 => array(
					'id'     => 3,
					'time'   => time(),
					'counts' => array(
						'created'       => 2,
						'updated'       => 1,
						'terms_created' => 1,
						'terms_updated' => 0,
					),
				),
			)
		);
		$out = $this->tpi_cli( 'readiness', array( 'ids' => (string) $this->run_ids['story'] ) );
		$this->assertSame( 0, $this->run_exit, $out );
		$this->assertStringContainsString( 'PASS: last import run is 3', $out );
	}

	/**
	 * `readiness` validates a baseline file when given and stops with exit 1 when it is missing or
	 * invalid.
	 *
	 * @spec TPI-01
	 */
	public function test_readiness_checks_the_baseline_file(): void {
		$valid = trailingslashit( get_temp_dir() ) . 'cfpll-readiness-baseline.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
		file_put_contents(
			$valid,
			(string) wp_json_encode(
				array(
					'format' => 1,
					'pages'  => array(),
				)
			)
		);
		$out = $this->tpi_cli( 'readiness', array( 'baseline' => $valid ) );
		$this->assertSame( 0, $this->run_exit, $out );
		$this->assertStringContainsString( 'PASS: baseline', $out );

		$out = $this->tpi_cli( 'readiness', array( 'baseline' => get_temp_dir() . 'cfpll-no-such-baseline.json' ) );
		$this->assertSame( 1, $this->run_exit, $out );
		$this->assertStringContainsString( 'FAIL: baseline', $out );
	}

	/**
	 * The bounded child-process pool keeps job order, handles a job that writes no result, falls back
	 * when a process cannot start, and cleans its temporary files.
	 *
	 * @spec TPI-20
	 */
	public function test_spawner_pool_keeps_order_and_handles_failures(): void {
		$open      = static function ( array $cmd, array $descriptors, array &$pipes ): mixed {
			unset( $descriptors );
			$pipes = array();
			$out   = (string) $cmd[ count( $cmd ) - 2 ];
			$label = (string) $cmd[ count( $cmd ) - 1 ];
			if ( 'fallback' === $label ) {
				return false;
			}
			if ( 'empty' === $label ) {
				return fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- test process handle.
			}
			file_put_contents( $out, (string) wp_json_encode( array( 'label' => $label ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
			return fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- test process handle.
		};
		$wait      = static function ( $process ): int {
			if ( is_resource( $process ) ) {
				fclose( $process ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- test process handle.
			}
			return 0;
		};
		$terminate = static function ( $process ): void {
			unset( $process );
		};
		Spawner::use_runner(
			array(
				'open'      => $open,
				'wait'      => $wait,
				'terminate' => $terminate,
			)
		);
		try {
			$jobs = array();
			foreach ( array( 'first', 'empty', 'fallback', 'last' ) as $label ) {
				$jobs[ $label ] = array(
					'require' => __FILE__,
					'url'     => home_url( '/' ),
					'command' => array( 'fake', '{out}', $label ),
				);
			}
			$results = Spawner::run( $jobs, 2 );
			$this->assertSame( array( 'first', 'empty', 'fallback', 'last' ), array_keys( $results ), 'Result order follows the input jobs.' );
			$this->assertSame( array( 'label' => 'first' ), $results['first'] );
			$this->assertNull( $results['empty'] );
			$this->assertNull( $results['fallback'] );
			$this->assertSame( array( 'label' => 'last' ), $results['last'] );
		} finally {
			Spawner::use_runner( null );
		}
	}

	/**
	 * Repeated spawner runs reuse cached render results without starting another child; a new import
	 * run invalidates the cache.
	 *
	 * @spec TPI-20
	 */
	public function test_spawner_uses_render_cache_until_run_state_changes(): void {
		$dir  = trailingslashit( get_temp_dir() ) . 'cfpll-spawner-cache-' . wp_generate_password( 8, false );
		$runs = 0;
		$open = static function ( array $cmd, array $descriptors, array &$pipes ) use ( &$runs ): mixed {
			unset( $descriptors );
			$pipes = array();
			++$runs;
			$out = (string) $cmd[ count( $cmd ) - 1 ];
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
			file_put_contents(
				$out,
				(string) wp_json_encode(
					array(
						'status'   => 200,
						'location' => '',
						'html'     => '<html>' . $runs . '</html>',
					)
				)
			);
			return fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Test process handle.
		};
		$wait = static function ( $process ): int {
			if ( is_resource( $process ) ) {
				fclose( $process ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Test process handle.
			}
			return 0;
		};
		Spawner::use_runner(
			array(
				'open'      => $open,
				'wait'      => $wait,
				'terminate' => static function ( $process ): void {
					unset( $process );
				},
			)
		);
		try {
			$jobs  = array(
				'one' => array(
					'require' => __FILE__,
					'url'     => home_url( '/one/' ),
					'command' => array( 'fake', '{out}' ),
				),
			);
			$first = Spawner::run( $jobs, 2, new RenderCache( $dir, 60 ) );
			$this->assertSame( 1, $runs );
			$second = Spawner::run( $jobs, 2, new RenderCache( $dir, 60 ) );
			$this->assertSame( 1, $runs, 'The second run is served from cache.' );
			$this->assertSame( $first['one'], $second['one'] );
			update_option( Writer::RUNS_OPTION, array( 1 => array( 'id' => 1 ) ), false );
			Spawner::run( $jobs, 2, new RenderCache( $dir, 60 ) );
			$this->assertSame( 2, $runs, 'A new import run invalidates the cache.' );
		} finally {
			Spawner::use_runner( null );
			delete_option( Writer::RUNS_OPTION );
			foreach ( (array) glob( $dir . '/*' ) as $file ) {
				if ( is_string( $file ) && is_file( $file ) ) {
					unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test cleanup.
				}
			}
			if ( is_dir( $dir ) ) {
				rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test cleanup.
			}
		}
	}

	/**
	 * A field without a translation keeps the English value; the translation is still created and the
	 * summary counts the misses.
	 *
	 * @spec TPI-09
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
	 * A term translation gets the translated description and SEO title/description; an untranslated
	 * description and other technical term meta stay the source's.
	 *
	 * @spec TPI-11
	 * @group seo
	 */
	public function test_term_descriptions_and_seo_meta_are_translated_or_fall_back(): void {
		$raw  = $this->run_ids['raw'];
		$wool = $this->run_ids['wool'];
		wp_update_term(
			$raw,
			'category',
			array(
				'description' => 'Wool from Nepal',
			)
		);
		wp_update_term(
			$wool,
			'post_tag',
			array(
				'description' => 'Soft wool',
			)
		);
		update_term_meta( $raw, 'rank_math_title', 'Raw materials | Shop' );
		update_term_meta( $raw, 'rank_math_description', 'Wool from Nepal' );
		update_term_meta( $raw, '_technical', 'keep-me' );
		TpImportFakes::dict(
			'fr_FR',
			array(
				array(
					'original'   => 'Raw materials',
					'translated' => 'Matières premières',
				),
				array(
					'original'   => 'Wool from Nepal',
					'translated' => 'Laine du Népal',
				),
				array(
					'original'   => 'Raw materials | Shop',
					'translated' => 'Matières premières | Boutique',
				),
			)
		);

		$out = $this->tpi_cli( 'run', array( 'ids' => (string) $this->run_ids['story'] ) );
		$this->assertSame( 0, $this->run_exit, $out );

		$fr_raw = (int) pll_get_term( $raw, 'fr' );
		$this->assertGreaterThan( 0, $fr_raw, 'Control: the French category is created.' );
		$this->assertSame( 'Laine du Népal', get_term( $fr_raw )->description, 'The translated description is stored.' );
		$this->assertSame( 'Matières premières | Boutique', get_term_meta( $fr_raw, 'rank_math_title', true ) );
		$this->assertSame( 'Laine du Népal', get_term_meta( $fr_raw, 'rank_math_description', true ) );
		$this->assertSame( 'keep-me', get_term_meta( $fr_raw, '_technical', true ), 'Non-SEO term meta is copied unchanged.' );

		$fr_wool = (int) pll_get_term( $wool, 'fr' );
		$this->assertGreaterThan( 0, $fr_wool, 'Control: the French tag is created.' );
		$this->assertSame( 'Soft wool', get_term( $fr_wool )->description, 'A description without a translation falls back to the source.' );
	}

	/**
	 * A TranslatePress slug over 200 bytes is not cut: the translation keeps the source's slug and
	 * the old slug is stored for the redirect.
	 *
	 * @spec TPI-12
	 * @group seo
	 */
	public function test_a_slug_over_200_bytes_keeps_the_source_slug_and_is_stored(): void {
		$long = str_repeat( '%c3%a9t%c3%a9-', 20 ) . 'fin';
		$this->assertGreaterThan( 200, strlen( $long ), 'fixture: over 200 bytes' );
		$this->tpi_slug( 'post', 'our-story', 'fr_FR', $long );

		$plan = $this->tpi_cli( 'plan', array( 'ids' => (string) $this->run_ids['story'] ) );
		$this->assertStringContainsString( 'URL changes:', $plan );
		$this->assertStringContainsString( (string) $this->run_ids['story'], $plan, 'plan lists the URL change' );
		$this->assertStringContainsString( '/fr/' . $long . '/', $plan, 'the old address path is listed' );
		$this->assertStringContainsString( '/fr/our-story/', $plan, 'the kept address path is listed' );

		$plugin = new \CompanionForPolylang\Plugin();
		$p      = new \CompanionForPolylang\Modules\Tpi\Plan( $plugin->adapter(), array( 'ids' => (string) $this->run_ids['story'] ) );
		$this->assertTrue( $p->lists_url_change( home_url( '/fr/' . $long . '/' ), home_url( '/fr/our-story/' ) ), 'both decoded paths match the plan line' );
		$this->assertTrue( $p->matches_url_change( home_url( '/fr/' . $long . '/' ), home_url( '/fr/our-story/' ) ) );

		$out = $this->tpi_cli( 'run', array( 'ids' => (string) $this->run_ids['story'] ) );
		$this->assertSame( 0, $this->run_exit, $out );
		$fr = $this->tpi_translation( $this->run_ids['story'] );
		$this->assertSame( 'our-story', get_post_field( 'post_name', $fr ) );
		$this->assertSame( $long, get_post_meta( $fr, '_cfpll_tpi_legacy_slug', true ) );
	}

	/**
	 * Normal `verify` ignores a planned overlong-slug 301: the status difference is matched by the
	 * shared URL-change helper, while an unplanned redirect to the wrong object is still a difference.
	 *
	 * @spec TPI-20
	 * @spec TPI-44
	 * @group seo
	 */
	public function test_verify_accepts_a_planned_overlong_slug_status_change(): void {
		$long = str_repeat( '%c3%a9t%c3%a9-', 20 ) . 'fin';
		$this->tpi_slug( 'post', 'our-story', 'fr_FR', $long );
		$out = $this->tpi_cli( 'run', array( 'ids' => (string) $this->run_ids['story'] ) );
		$this->assertSame( 0, $this->run_exit, $out );
		$fr_url                = home_url( '/fr/our-story/' );
		$html                  = '<!doctype html><html lang="fr-FR"><head><title>Our story</title><meta name="description" content="Text"></head><body><h1>Our story</h1></body></html>';
		TpImportFakes::$render = static function ( string $context, string $url ) use ( $fr_url, $html ) {
			if ( 'pll' === $context ) {
				if ( untrailingslashit( $url ) === untrailingslashit( $fr_url ) || str_contains( $url, 'fin/' ) ) {
					return array(
						'status'   => 301,
						'location' => $fr_url,
						'html'     => '',
					);
				}
			}
			return $html;
		};

		$out = $this->tpi_cli( 'verify', array( 'ids' => (string) $this->run_ids['story'] ) );
		$this->assertSame( 0, $this->run_exit, $out );
		$this->assertStringNotContainsString( 'status: TranslatePress', $out );
	}

	/**
	 * `--skip-cache-purge` suspends known cache-plugin per-object callbacks, restores them, and calls
	 * one final purge; without it the cache callback runs on every save.
	 *
	 * @spec TPI-26
	 */
	public function test_skip_cache_purge_suspends_per_object_purges_and_purges_once(): void {
		$probe   = new \CompanionForPolylang\Tests\Fixtures\LiteSpeed_Cache_Probe();
		$gt      = new \CompanionForPolylang\Tests\Fixtures\GTPerformanceProbe();
		$purges  = 0;
		$trigger = static function () use ( &$purges ): void {
			++$purges;
		};
		add_action( 'save_post', array( $probe, 'purge' ) );
		add_action( 'create_term', array( $probe, 'purge' ) );
		add_action( 'created_term', array( $probe, 'purge' ) );
		add_action( 'edit_terms', array( $gt, 'purge' ) );
		add_action( 'edited_term', array( $gt, 'purge' ) );
		add_action( 'cfpll_tpi_purge_cache', $trigger );
		try {
			$out = $this->tpi_cli(
				'run',
				array(
					'ids'              => (string) $this->run_ids['story'],
					'skip-cache-purge' => true,
				)
			);
			$this->assertSame( 0, $this->run_exit, $out );
			$this->assertSame( 0, $probe->count, 'LiteSpeed per-object purges were suspended, including create_term.' );
			$this->assertSame( 0, $gt->count, 'GT Performance per-object purges were suspended, including edit_terms.' );
			$this->assertSame( 1, $purges, 'One final purge ran.' );
			$this->assertStringContainsString( 'Cache purged once after the import.', $out );

			$out = $this->tpi_cli( 'run', array( 'ids' => (string) $this->run_ids['story'] ) );
			$this->assertSame( 0, $this->run_exit, $out );
			$this->assertGreaterThan( 0, $probe->count, 'Control: without the flag the LiteSpeed callbacks run.' );
			$this->assertGreaterThan( 0, $gt->count, 'Control: without the flag the GT Performance callbacks run.' );
			$this->assertStringContainsString(
				'Cache purged once',
				$this->tpi_cli(
					'run',
					array(
						'ids'              => (string) $this->run_ids['story'],
						'skip-cache-purge' => true,
					)
				)
			);
		} finally {
			remove_action( 'save_post', array( $probe, 'purge' ) );
			remove_action( 'create_term', array( $probe, 'purge' ) );
			remove_action( 'created_term', array( $probe, 'purge' ) );
			remove_action( 'edit_terms', array( $gt, 'purge' ) );
			remove_action( 'edited_term', array( $gt, 'purge' ) );
			remove_action( 'cfpll_tpi_purge_cache', $trigger );
		}
	}

	/**
	 * Cache suspension detaches known cache plugin callbacks in object, closure and string forms,
	 * ignores a second suspend call, and restores them.
	 *
	 * @spec TPI-26
	 */
	public function test_cache_suspend_detaches_all_callback_shapes_and_restores(): void {
		$probe   = new \CompanionForPolylang\Tests\Fixtures\LiteSpeed_Cache_Probe();
		$gt      = new \CompanionForPolylang\Tests\Fixtures\GTPerformanceProbe();
		$closure = $probe->closure();
		$string  = 'CompanionForPolylang\\Tests\\Fixtures\\litespeed_cache_probe_purge';
		add_action( 'clean_post_cache', array( $probe, 'purge' ) );
		add_action( 'create_term', array( $probe, 'purge' ) );
		add_action( 'clean_term_cache', $closure );
		add_action( 'edit_terms', array( $gt, 'purge' ) );
		add_action( 'profile_update', $string );
		try {
			Cache::suspend();
			Cache::suspend();
			$this->assertFalse( has_action( 'clean_post_cache', array( $probe, 'purge' ) ) );
			$this->assertFalse( has_action( 'create_term', array( $probe, 'purge' ) ) );
			$this->assertFalse( has_action( 'clean_term_cache', $closure ) );
			$this->assertFalse( has_action( 'edit_terms', array( $gt, 'purge' ) ) );
			$this->assertFalse( has_action( 'profile_update', $string ) );
			Cache::restore();
			$this->assertSame( 10, has_action( 'clean_post_cache', array( $probe, 'purge' ) ) );
			$this->assertSame( 10, has_action( 'create_term', array( $probe, 'purge' ) ) );
			$this->assertSame( 10, has_action( 'clean_term_cache', $closure ) );
			$this->assertSame( 10, has_action( 'edit_terms', array( $gt, 'purge' ) ) );
			$this->assertSame( 10, has_action( 'profile_update', $string ) );
		} finally {
			Cache::restore();
			remove_action( 'clean_post_cache', array( $probe, 'purge' ) );
			remove_action( 'create_term', array( $probe, 'purge' ) );
			remove_action( 'clean_term_cache', $closure );
			remove_action( 'edit_terms', array( $gt, 'purge' ) );
			remove_action( 'profile_update', $string );
		}
	}

	/**
	 * `readiness` reports blocking plan problems with exit 1.
	 *
	 * @spec TPI-01
	 */
	public function test_readiness_reports_blocking_plan_problems(): void {
		PLL()->options['sync'] = array_merge( (array) PLL()->options['sync'], array( 'post_meta' ) );
		$out                   = $this->tpi_cli( 'readiness', array( 'ids' => (string) $this->run_ids['story'] ) );
		$this->assertSame( 1, $this->run_exit, $out );
		$this->assertStringContainsString( 'FAIL: 1 blocking plan problem', $out );
	}

	/**
	 * TranslatePress's translated bases go to SLUG and its pagination word to `cfpll_tpi_pagination`;
	 * existing bases are kept, and rewrite rules are generated once.
	 *
	 * @spec TPI-15
	 * @spec TPI-13
	 * @group seo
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

	/**
	 * Terms use `other` slug rows and resolve renamed source slugs through their name or default-language
	 * suffix, so categories such as Event, Manufacturing, Official, Products and Uncategorized keep
	 * their translated slugs (issue #272).
	 *
	 * @spec TPI-11
	 * @spec TPI-41
	 */
	public function test_term_slugs_use_other_rows_and_resolve_renamed_source_slugs(): void {
		$cases = array(
			'Event'         => array( 'event', 'ereignis' ),
			'Manufacturing' => array( 'manufacturing', 'herstellung' ),
			'Official'      => array( 'official', 'offiziell' ),
			'Products'      => array( 'products', 'produkte' ),
		);
		$terms = array();
		foreach ( $cases as $name => $case ) {
			$term_id = $this->tpi_term( 'category', $name, $case[0] );
			$this->tpi_slug( 'other', $case[0], 'fr_FR', $case[1] );
			$terms[] = array( $term_id, $case[1] );
		}
		$uncategorized = (int) get_option( 'default_category' );
		wp_update_term(
			$uncategorized,
			'category',
			array(
				'name' => 'Uncategorized',
				'slug' => 'uncategorized-en',
			)
		);
		pll_set_term_language( $uncategorized, 'en' );
		$this->tpi_slug( 'term', 'uncategorized', 'fr_FR', 'non-categorise' );
		$terms[] = array( $uncategorized, 'non-categorise' );
		TpImportFakes::dict(
			'fr_FR',
			array(
				array(
					'original'   => 'Event',
					'translated' => 'Événement',
				),
				array(
					'original'   => 'Manufacturing',
					'translated' => 'Fabrication',
				),
				array(
					'original'   => 'Official',
					'translated' => 'Officiel',
				),
				array(
					'original'   => 'Products',
					'translated' => 'Produits',
				),
				array(
					'original'   => 'Uncategorized',
					'translated' => 'Non classé',
				),
			)
		);

		$plugin = new \CompanionForPolylang\Plugin();
		$plan   = new \CompanionForPolylang\Modules\Tpi\Plan( $plugin->adapter(), array() );
		foreach ( $terms as $case ) {
			$this->assertSame( $case[1], $plan->term_slug( get_term( $case[0] ), 'fr_FR' ), 'plan uses the same term slug fallback' );
		}

		$out = $this->tpi_cli( 'run' );
		$this->assertSame( 0, $this->run_exit, $out );
		foreach ( $terms as $case ) {
			$translation = (int) pll_get_term( $case[0], 'fr' );
			$this->assertGreaterThan( 0, $translation, 'the French term is created' );
			$this->assertSame( $case[1], get_term( $translation )->slug );
		}
	}

	/**
	 * A rerun updates an imported term's translated slug when TranslatePress's slug row changed.
	 *
	 * @spec TPI-18
	 */
	public function test_a_rerun_updates_an_existing_translated_term_slug(): void {
		$this->tpi_slug( 'term', 'raw-materials', 'fr_FR', 'matieres-premieres' );
		$ids = array( 'ids' => (string) $this->run_ids['story'] );
		$out = $this->tpi_cli( 'run', $ids );
		$this->assertSame( 0, $this->run_exit, $out );
		$fr = (int) pll_get_term( $this->run_ids['raw'], 'fr' );
		$this->assertGreaterThan( 0, $fr );
		$this->assertSame( 'matieres-premieres', get_term( $fr )->slug );

		$this->tpi_slug( 'term', 'raw-materials', 'fr_FR', 'matieres' );
		$out = $this->tpi_cli( 'run', $ids );
		$this->assertSame( 0, $this->run_exit, $out );
		$this->assertSame( $fr, (int) pll_get_term( $this->run_ids['raw'], 'fr' ), 'updated in place' );
		$this->assertSame( 'matieres', get_term( $fr )->slug );
	}
}
