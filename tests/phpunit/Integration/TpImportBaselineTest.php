<?php
/**
 * Baseline snapshot and parity verify (docs/specs/tp-import-baseline.md, TPI-53 to TPI-56).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Modules\Tpi\HttpFetcher;
use CompanionForPolylang\Tests\Fixtures\TpImportFakes;
use CompanionForPolylang\Tests\Fixtures\TpImportRunSite;
use WP_UnitTestCase;

/**
 * `wp cfpll tp-import snapshot` and `verify --baseline`: the snapshot reads the pages over the HTTP
 * API (answered by the test), and the baseline verify renders the Polylang site in-process
 * (TpImportFakes), never the TranslatePress context.
 */
class TpImportBaselineTest extends WP_UnitTestCase {

	use TpImportRunSite;

	/**
	 * URLs the snapshot requested, in order.
	 *
	 * @var list<string>
	 */
	private array $fetched = array();

	/**
	 * Paths requested in each context by the baseline verify: `pll` and `tp`.
	 *
	 * @var array<string, list<string>>
	 */
	private array $requested = array();

	/**
	 * Arguments passed to the HTTP API by snapshot.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $http_args = array();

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
		HttpFetcher::use_runner( null );
		$this->fetched   = array();
		$this->http_args = array();
		$this->requested = array(
			'pll' => array(),
			'tp'  => array(),
		);
	}

	/**
	 * Restores Polylang.
	 */
	public function tear_down(): void {
		HttpFetcher::use_runner( null );
		$this->tpi_run_tear_down();
		parent::tear_down();
	}

	/**
	 * A URL list is fetched once per URL as a visitor, and the baseline file holds one entry per URL
	 * with its head fields, mode 0600; other hosts and schemes are skipped and reported; --limit
	 * fetches only the first n and reports the rest.
	 *
	 * @spec TPI-53
	 */
	public function test_snapshot_writes_a_baseline_from_a_url_list(): void {
		$about   = home_url( '/fr/about/' );
		$company = home_url( '/fr/company/' );
		$list    = $this->temp_file(
			'urls.txt',
			$about . "\n# a comment\n\n" . $company . "\nhttps://other.test/fr/x/\nfile:///etc/passwd\n"
		);
		$this->fake_http(
			array(
				$about   => array(
					'html' => $this->html(
						'À propos',
						'La description',
						$about,
						'index,follow',
						array(
							'en' => home_url( '/about/' ),
							'fr' => $about,
						)
					),
				),
				$company => array(
					'status' => 404,
					'html'   => $this->html( 'Perdu', '', '' ),
				),
			)
		);
		$file = get_temp_dir() . 'cfpll-baseline.json';

		$out = $this->tpi_cli(
			'snapshot',
			array(
				'file'  => $file,
				'urls'  => $list,
				'limit' => 5,
			)
		);

		$this->assertSame( 0, $this->run_exit, $out );
		$this->assertFileExists( $file );
		$this->assertSame( '0600', substr( sprintf( '%o', fileperms( $file ) ), -4 ), 'The baseline is private.' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fileperms -- mode check.
		$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading the baseline.
		$this->assertIsArray( $data );
		$this->assertSame( 1, $data['format'] );
		$this->assertSame( home_url(), $data['home'] );
		$this->assertSame( array( $about, $company ), array_column( $data['pages'], 'url' ) );
		$this->assertSame( array( $about, $company ), $this->fetched, 'Each URL is fetched once; other hosts and schemes are not.' );

		$page = $data['pages'][0];
		$this->assertSame( 200, $page['status'] );
		$this->assertSame( 'fr-FR', $page['lang'] );
		$this->assertSame( 'À propos', $page['title'] );
		$this->assertSame( 'La description', $page['description'] );
		$this->assertSame( 'À propos', $page['h1'] );
		$this->assertSame( $about, $page['canonical'] );
		$this->assertSame( 'index,follow', $page['robots'] );
		$this->assertSame(
			array(
				'en' => home_url( '/about/' ),
				'fr' => $about,
			),
			$page['hreflang']
		);
		$this->assertSame( 404, $data['pages'][1]['status'], 'A non-200 page keeps its status.' );
		$this->assertSame( '', $data['pages'][1]['description'], 'A field the page does not print is empty.' );
		$this->assertStringContainsString( 'other.test', $out, 'Another host is reported as skipped.' );
		$this->assertStringContainsString( 'file:///etc/passwd', $out, 'A non-http scheme is reported as skipped.' );

		$out = $this->tpi_cli(
			'snapshot',
			array(
				'file'  => $file,
				'urls'  => $list,
				'limit' => 1,
			)
		);
		$this->assertSame( 1, count( json_decode( (string) file_get_contents( $file ), true )['pages'] ), 'Only the first URL is fetched.' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading the baseline.
		$this->assertStringContainsString( 'limit', $out, 'The over-limit URLs are reported.' );
		$this->assertStringContainsString( 'Not fetched (over limit): ' . $company, $out, 'Each omitted URL is named.' );
	}

	/**
	 * The default snapshot limit covers a realistic multi-language URL set (more than 500 URLs) without
	 * truncating, and an explicit limit still names every omitted URL (TPI-53, issue #268).
	 *
	 * @spec TPI-53
	 */
	public function test_snapshot_default_limit_does_not_truncate_a_realistic_url_set(): void {
		$urls    = array();
		$answers = array();
		for ( $i = 1; $i <= 504; $i++ ) {
			$url             = home_url( '/page-' . $i . '/' );
			$urls[]          = $url;
			$answers[ $url ] = array( 'html' => '<!doctype html><html lang="en-US"><head><title>Page ' . $i . '</title></head><body><h1>Page ' . $i . '</h1></body></html>' );
		}
		$list = $this->temp_file( 'many-urls.txt', implode( "\n", $urls ) . "\n" );
		$this->fake_http( $answers );
		$file = get_temp_dir() . 'cfpll-baseline-many.json';

		$out = $this->tpi_cli(
			'snapshot',
			array(
				'file' => $file,
				'urls' => $list,
			)
		);
		$this->assertSame( 0, $this->run_exit, $out );
		$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading the baseline.
		$this->assertCount( 504, $data['pages'], 'The default limit does not truncate a 504-URL set.' );
		$this->assertStringNotContainsString( 'over the limit', $out );
		$this->assertCount( 504, $this->fetched );

		$this->fake_http( $answers );
		$out = $this->tpi_cli(
			'snapshot',
			array(
				'file'  => $file,
				'urls'  => $list,
				'limit' => 503,
			)
		);
		$this->assertSame( 0, $this->run_exit, $out );
		$this->assertStringContainsString( '1 URL', $out );
		$this->assertStringContainsString( 'Not fetched (over limit): ' . $urls[503], $out );
	}

	/**
	 * --urls=sitemap reads the sitemap index and its children, fetching each page once.
	 *
	 * @spec TPI-53
	 */
	public function test_snapshot_reads_the_sitemap_index(): void {
		$one   = home_url( '/fr/about/' );
		$two   = home_url( '/fr/company/' );
		$index = '<?xml version="1.0" encoding="UTF-8"?><sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><sitemap><loc>' . home_url( '/wp-sitemap-posts-page-1.xml' ) . '</loc></sitemap></sitemapindex>';
		$child = '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>' . $one . '</loc></url><url><loc>' . $two . '</loc></url><url><loc>' . $one . '</loc></url></urlset>';
		$this->fake_http(
			array(
				home_url( '/wp-sitemap.xml' )              => array( 'body' => $index ),
				home_url( '/wp-sitemap-posts-page-1.xml' ) => array( 'body' => $child ),
				$one                                       => array( 'html' => $this->html( 'One', '', $one ) ),
				$two                                       => array( 'html' => $this->html( 'Two', '', $two ) ),
			)
		);
		$file = get_temp_dir() . 'cfpll-baseline-sitemap.json';

		$this->tpi_cli(
			'snapshot',
			array(
				'file' => $file,
				'urls' => 'sitemap',
			)
		);

		$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading the baseline.
		$this->assertSame( array( $one, $two ), array_column( $data['pages'], 'url' ), 'Duplicates are fetched once.' );
		$this->assertSame( array( home_url( '/wp-sitemap.xml' ), home_url( '/wp-sitemap-posts-page-1.xml' ), $one, $two ), $this->fetched );
	}

	/**
	 * `snapshot --taxonomies` includes translated category, tag and custom taxonomy archive URLs and
	 * reports how many of each type it fetched.
	 *
	 * @spec TPI-53
	 * @group seo
	 */
	public function test_snapshot_can_include_translated_taxonomy_archive_urls(): void {
		$fr = self::factory()->term->create(
			array(
				'taxonomy' => 'category',
				'name'     => 'Matières',
				'slug'     => 'matieres',
			)
		);
		pll_set_term_language( $fr, 'fr' );
		$fr_link = get_term_link( $fr );
		$this->assertIsString( $fr_link );

		$answers = array();
		foreach ( get_taxonomies( array( 'public' => true ) ) as $taxonomy ) {
			if ( ! pll_is_translated_taxonomy( $taxonomy ) ) {
				continue;
			}
			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
					'lang'       => '',
				)
			);
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				if ( ! $term instanceof \WP_Term ) {
					continue;
				}
				$link = get_term_link( $term );
				if ( is_string( $link ) ) {
					$answers[ $link ] = array( 'html' => $this->html( $term->name, '', $link ) );
				}
			}
		}
		$this->assertArrayHasKey( $fr_link, $answers, 'fixture: the French category archive URL is built.' );
		$this->fake_http( $answers );
		$file = get_temp_dir() . 'cfpll-baseline-taxonomies.json';
		$out  = $this->tpi_cli(
			'snapshot',
			array(
				'file'       => $file,
				'urls'       => $this->temp_file( 'tax-urls.txt', '' ),
				'taxonomies' => true,
			)
		);
		$this->assertSame( 0, $this->run_exit, $out );
		$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading the baseline.
		$this->assertContains( $fr_link, array_column( $data['pages'], 'url' ) );
		$this->assertStringContainsString( 'URLs by type: taxonomy archives: ' . count( $answers ), $out );
		$taxonomy_page = current( wp_list_filter( $data['pages'], array( 'url' => $fr_link ) ) );
		$this->assertSame( 'Matières', $taxonomy_page['title'] );
		$this->assertArrayHasKey( 'text_hash', $taxonomy_page, 'Snapshot stores a visible-text hash for --compare-text.' );
	}

	/**
	 * `snapshot --base=<production> --taxonomies` rewrites taxonomy archive URLs from the staging site
	 * to the production origin instead of skipping them as another host.
	 *
	 * @spec TPI-53
	 * @group seo
	 */
	public function test_snapshot_taxonomies_use_the_base_origin_cross_host(): void {
		$fr = self::factory()->term->create(
			array(
				'taxonomy' => 'category',
				'name'     => 'Matières',
				'slug'     => 'matieres',
			)
		);
		pll_set_term_language( $fr, 'fr' );
		$home  = untrailingslashit( home_url() );
		$prod  = 'https://production.example';
		$terms = array();
		foreach ( get_taxonomies( array( 'public' => true ) ) as $taxonomy ) {
			if ( ! pll_is_translated_taxonomy( $taxonomy ) ) {
				continue;
			}
			$found = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
					'lang'       => '',
				)
			);
			foreach ( is_array( $found ) ? $found : array() as $term ) {
				if ( $term instanceof \WP_Term ) {
					$terms[] = $term;
				}
			}
		}
		$this->assertNotSame( array(), $terms );
		$answers = array();
		foreach ( $terms as $term ) {
			$link = get_term_link( $term );
			$this->assertIsString( $link );
			$path            = substr( $link, strlen( $home ) );
			$url             = $prod . $path;
			$answers[ $url ] = array( 'html' => $this->html( $term->name, '', $url ) );
		}
		$fr_link = get_term_link( $fr );
		$this->assertIsString( $fr_link );
		$fr_prod = $prod . substr( $fr_link, strlen( $home ) );
		$this->assertArrayHasKey( $fr_prod, $answers );

		$this->fake_http( $answers );
		$file = get_temp_dir() . 'cfpll-baseline-taxonomies-cross-host.json';
		$out  = $this->tpi_cli(
			'snapshot',
			array(
				'file'       => $file,
				'urls'       => $this->temp_file( 'empty-tax-urls.txt', '' ),
				'base'       => $prod,
				'taxonomies' => true,
			)
		);
		$this->assertSame( 0, $this->run_exit, $out );
		$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading the baseline.
		$this->assertSame( $prod, $data['home'] );
		$this->assertContains( $fr_prod, array_column( $data['pages'], 'url' ) );
		foreach ( array_column( $data['pages'], 'url' ) as $url ) {
			$this->assertStringStartsWith( $prod . '/', $url, 'No staging-host taxonomy URLs are generated.' );
		}
		$this->assertEqualsCanonicalizing( array_keys( $answers ), $this->fetched, 'Every taxonomy URL is fetched once on the production host.' );
		$this->assertStringContainsString( 'URLs by type: taxonomy archives: ' . count( $answers ), $out );
	}

	/**
	 * `snapshot --taxonomies` builds production taxonomy URLs from TranslatePress's slug tables before
	 * the import, so translated archive URLs are included even when the staging site has no translated
	 * terms yet (issue #272).
	 *
	 * @spec TPI-53
	 * @group seo
	 */
	public function test_snapshot_taxonomies_use_translatepress_slugs_before_import(): void {
		$this->set_permalink_structure( '/%postname%/' );
		add_permastruct( 'category', 'category/%category%' );
		add_permastruct( 'post_tag', 'tag/%post_tag%' );
		$this->tpi_slug( 'taxonomy', 'category', 'fr_FR', 'categorie' );
		$this->tpi_slug( 'term', 'raw-materials', 'fr_FR', 'matieres-premieres' );
		$this->tpi_slug( 'other', 'wool', 'fr_FR', 'laine' );
		$home   = untrailingslashit( home_url() );
		$prod   = 'https://production.example';
		$plugin = new \CompanionForPolylang\Plugin();
		$plan   = new \CompanionForPolylang\Modules\Tpi\Plan(
			$plugin->adapter(),
			array(
				'post_type' => '_none_',
				'meta'      => false,
			)
		);
		$urls   = array();
		foreach ( $plan->terms as $term_id ) {
			$term = get_term( $term_id );
			if ( ! $term instanceof \WP_Term ) {
				continue;
			}
			foreach ( array_merge( array( $plan->default ), array_keys( $plan->locales ) ) as $locale ) {
				$link = $plan->tp_term_path( $term, (string) $locale );
				if ( is_string( $link ) && str_starts_with( $link, $home ) ) {
					$urls[] = $prod . substr( $link, strlen( $home ) );
				}
			}
		}
		$urls = array_values( array_unique( $urls ) );
		$this->assertContains( $prod . '/fr/categorie/materials/matieres-premieres/', $urls, 'Fixture: TranslatePress has the translated category archive.' );
		$answers = array();
		foreach ( $urls as $url ) {
			$answers[ $url ] = array( 'html' => $this->html( 'Archive', '', $url ) );
		}
		$this->fake_http( $answers );
		$file = get_temp_dir() . 'cfpll-baseline-tp-taxonomies.json';
		$out  = $this->tpi_cli(
			'snapshot',
			array(
				'file'       => $file,
				'urls'       => $this->temp_file( 'empty-tp-tax-urls.txt', '' ),
				'base'       => $prod,
				'taxonomies' => true,
			)
		);
		$this->assertSame( 0, $this->run_exit, $out );
		$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading the baseline.
		$this->assertContains( $prod . '/fr/categorie/materials/matieres-premieres/', array_column( $data['pages'], 'url' ) );
		$this->assertContains( $prod . '/fr/tag/laine/', array_column( $data['pages'], 'url' ) );
		foreach ( array_column( $data['pages'], 'url' ) as $url ) {
			$this->assertStringStartsWith( $prod . '/', $url );
		}
	}

	/**
	 * `snapshot --taxonomies` also follows same-host hreflang targets found on fetched pages.
	 *
	 * @spec TPI-53
	 * @group seo
	 */
	public function test_snapshot_taxonomies_adds_hreflang_targets(): void {
		$source  = home_url( '/source-page/' );
		$target  = home_url( '/fr/target-page/' );
		$answers = array(
			$source => array(
				'html' => $this->html(
					'Source',
					'',
					$source,
					'',
					array(
						'en' => '',
						'de' => 'https://other.test/x/',
						'fr' => $target,
						'ne' => $target,
					)
				),
			),
			$target => array( 'html' => $this->html( 'Cible', '', $target ) ),
		);
		foreach ( get_taxonomies( array( 'public' => true ) ) as $taxonomy ) {
			if ( ! pll_is_translated_taxonomy( $taxonomy ) ) {
				continue;
			}
			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
					'lang'       => '',
				)
			);
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				if ( $term instanceof \WP_Term ) {
					$link = get_term_link( $term );
					if ( is_string( $link ) ) {
						$answers[ $link ] = array( 'html' => $this->html( $term->name, '', $link ) );
					}
				}
			}
		}
		$this->fake_http( $answers );
		$file = get_temp_dir() . 'cfpll-baseline-hreflang-taxonomies.json';
		$out  = $this->tpi_cli(
			'snapshot',
			array(
				'file'       => $file,
				'urls'       => $this->temp_file( 'source-page-urls.txt', $source . "\n" . $target . "\n" ),
				'taxonomies' => true,
			)
		);
		$this->assertSame( 0, $this->run_exit, $out );
		$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading the baseline.
		$this->assertContains( $target, array_column( $data['pages'], 'url' ), 'The page hreflang target is in the baseline.' );
		$this->assertContains( $target, $this->fetched, 'The hreflang target is fetched once.' );
		$this->assertStringContainsString( 'https://other.test/x/', $out, 'An other-host hreflang target is skipped and reported.' );
	}

	/**
	 * `snapshot` keeps a 301/302 status and its Location header instead of following the redirect.
	 *
	 * @spec TPI-53
	 * @group seo
	 */
	public function test_snapshot_preserves_redirect_status_and_location(): void {
		$old = home_url( '/de/event/' );
		$new = home_url( '/de/ereignis/' );
		$this->fake_http(
			array(
				$old => array(
					'status'   => 301,
					'location' => $new,
					'body'     => '',
				),
			)
		);
		$file = get_temp_dir() . 'cfpll-baseline-redirect.json';
		$out  = $this->tpi_cli(
			'snapshot',
			array(
				'file' => $file,
				'urls' => $this->temp_file( 'redirect-urls.txt', $old . "\n" ),
			)
		);
		$this->assertSame( 0, $this->run_exit, $out );
		$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading the baseline.
		$this->assertSame( 301, $data['pages'][0]['status'] );
		$this->assertSame( $new, $data['pages'][0]['location'] );
		$this->assertSame( 0, (int) ( $this->http_args[0]['redirection'] ?? -1 ), 'Redirects are not followed.' );
	}

	/**
	 * Without a pre_http_request filter, snapshot uses the concurrent HttpFetcher path, keeps input
	 * order, redirects and X-Robots-Tag headers.
	 *
	 * @spec TPI-53
	 * @group seo
	 */
	public function test_snapshot_parallel_http_fetches_preserve_headers_and_order(): void {
		remove_all_filters( 'pre_http_request' );
		$dir   = trailingslashit( get_temp_dir() ) . 'cfpll-snapshot-parallel-' . wp_generate_password( 8, false );
		$port  = $this->snapshot_free_port();
		$log   = $dir . '/server.log';
		$proc  = false;
		$pipes = array();
		wp_mkdir_p( $dir );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		file_put_contents(
			$dir . '/router.php',
			'<?php
			$path = (string) parse_url( $_SERVER["REQUEST_URI"], PHP_URL_PATH );
			if ( "/redirect/" === $path ) {
				http_response_code( 302 );
				header( "Location: /two/" );
				return;
			}
			header( "Content-Type: text/html; charset=utf-8" );
			if ( "/one/" === $path ) {
				header( "X-Robots-Tag: noindex" );
				echo "<!doctype html><html lang=\"en-US\"><head><title>One</title></head><body><h1>One</h1></body></html>";
				return;
			}
			echo "<!doctype html><html lang=\"en-US\"><head><title>Two</title></head><body><h1>Two</h1></body></html>";
			'
		);
		try {
			$proc = proc_open( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Local test HTTP server.
				array( PHP_BINARY, '-S', '127.0.0.1:' . $port, $dir . '/router.php' ),
				array(
					0 => array( 'pipe', 'r' ),
					1 => array( 'file', $log, 'a' ),
					2 => array( 'file', $log, 'a' ),
				),
				$pipes
			);
			$this->assertIsResource( $proc, 'The local test HTTP server starts.' );
			foreach ( $pipes as $pipe ) {
				if ( is_resource( $pipe ) ) {
					fclose( $pipe ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Test process pipe.
				}
			}
			$this->snapshot_wait_for_port( $port );
			$origin = 'http://127.0.0.1:' . $port;
			$list   = $this->temp_file( 'parallel-urls.txt', $origin . "/one/\n" . $origin . "/redirect/\n" . $origin . "/two/\n" );
			$file   = get_temp_dir() . 'cfpll-baseline-parallel.json';
			$out    = $this->tpi_cli(
				'snapshot',
				array(
					'file'      => $file,
					'urls'      => $list,
					'base'      => $origin,
					'http-jobs' => 3,
				)
			);
			$this->assertSame( 0, $this->run_exit, $out );
			$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading the baseline.
			$this->assertSame(
				array( $origin . '/one/', $origin . '/redirect/', $origin . '/two/' ),
				array_column( $data['pages'], 'url' ),
				'Input order is preserved.'
			);
			$this->assertSame( 200, $data['pages'][0]['status'] );
			$this->assertSame( 'One', $data['pages'][0]['title'] );
			$this->assertSame( 'noindex', $data['pages'][0]['robots'], 'X-Robots-Tag is recorded.' );
			$this->assertSame( 302, $data['pages'][1]['status'] );
			$this->assertSame( '/two/', $data['pages'][1]['location'], 'Redirects are not followed and Location is kept.' );
			$this->assertSame( 200, $data['pages'][2]['status'] );
			$this->assertSame( 'Two', $data['pages'][2]['title'] );
		} finally {
			if ( is_resource( $proc ) ) {
				proc_terminate( $proc );
				proc_close( $proc );
			}
			foreach ( (array) glob( $dir . '/*' ) as $path ) {
				if ( is_string( $path ) && is_file( $path ) ) {
					unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test cleanup.
				}
			}
			if ( is_dir( $dir ) ) {
				rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test cleanup.
			}
		}
	}

	/**
	 * A baseline built from the current Polylang site gives no difference and renders every entry
	 * in-process, never in the TranslatePress context; a baseline with another title is a difference.
	 *
	 * @spec TPI-54
	 * @group seo
	 */
	public function test_verify_baseline_compares_the_polylang_site_with_the_file(): void {
		$url  = (string) get_permalink( $this->run_ids['about'] );
		$file = $this->baseline( array( $this->page_entry( $url ) ) );
		$this->pages_answer();

		$out = $this->tpi_cli( 'verify', array( 'baseline' => $file ) );

		$this->assertSame( 0, $this->run_exit, $out );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$this->assertContains( $path, $this->requested['pll'], 'The baseline URL is rendered in-process.' );
		$this->assertSame( array(), $this->requested['tp'], 'The TranslatePress context is not entered.' );
		$this->assertStringNotContainsString( ' title:', $out );

		$file = $this->baseline( array( $this->page_entry( $url, array( 'title' => 'Wrong title' ) ) ) );
		$out  = $this->tpi_cli( 'verify', array( 'baseline' => $file ) );
		$this->assertSame( 1, $this->run_exit, $out );
		$this->assertStringContainsString( $path . ' title:', $out, 'The difference names the page path, as the other verify lines do.' );
	}

	/**
	 * The three sections are named and counted: a typography-only difference is an expected non-goal
	 * (so --content-only passes), a title difference is content (so both exit 1).
	 *
	 * @spec TPI-55
	 */
	public function test_verify_baseline_separates_content_from_non_goals(): void {
		$url  = (string) get_permalink( $this->run_ids['about'] );
		$file = $this->baseline(
			array(
				$this->page_entry(
					$url,
					array(
						'title' => 'L’atelier',
						'h1'    => 'L’atelier',
					)
				),
			)
		);
		$this->pages_answer( array( $url => array( 'html' => $this->html( "L'atelier", 'Text', $url ) ) ) );

		$out = $this->tpi_cli( 'verify', array( 'baseline' => $file ) );
		$this->assertSame( 1, $this->run_exit, $out );
		foreach ( array( 'Content differences', 'Expected non-goals', 'Planned URL changes' ) as $section ) {
			$this->assertStringContainsString( $section, $out );
		}
		$this->assertMatchesRegularExpression( '/Expected non-goals[^\n]*[1-9]/', $out, 'The typography differences are counted as non-goals.' );

		$out = $this->tpi_cli(
			'verify',
			array(
				'baseline'     => $file,
				'content-only' => true,
			)
		);
		$this->assertSame( 0, $this->run_exit, 'Only non-goals: --content-only passes. ' . $out );

		$file = $this->baseline( array( $this->page_entry( $url, array( 'title' => 'Wrong title' ) ) ) );
		$out  = $this->tpi_cli(
			'verify',
			array(
				'baseline'     => $file,
				'content-only' => true,
			)
		);
		$this->assertSame( 1, $this->run_exit, 'A content difference fails with --content-only too. ' . $out );
	}

	/**
	 * `verify --baseline --compare-text` checks the stored visible-text hash: identical text passes,
	 * different chrome is a content difference, and an older baseline without a hash asks for a fresh
	 * snapshot (TPI-54).
	 *
	 * @spec TPI-54
	 * @group seo
	 */
	public function test_verify_baseline_compare_text_checks_visible_text_hash(): void {
		$url  = (string) get_permalink( $this->run_ids['about'] );
		$file = $this->baseline( array( $this->page_entry( $url, array( 'text_hash' => hash( 'sha256', 'Page' ) ) ) ) );
		$this->pages_answer();

		$out = $this->tpi_cli(
			'verify',
			array(
				'baseline'     => $file,
				'compare-text' => true,
			)
		);
		$this->assertSame( 0, $this->run_exit, 'Identical visible text passes. ' . $out );

		$file = $this->baseline( array( $this->page_entry( $url, array( 'text_hash' => hash( 'sha256', 'Boutique' ) ) ) ) );
		$out  = $this->tpi_cli(
			'verify',
			array(
				'baseline'     => $file,
				'content-only' => true,
				'compare-text' => true,
			)
		);
		$this->assertSame( 1, $this->run_exit, $out );
		$this->assertStringContainsString( 'text: visible text differs from baseline', $out );

		$file = $this->baseline( array( $this->page_entry( $url ) ) );
		$out  = $this->tpi_cli(
			'verify',
			array(
				'baseline'     => $file,
				'content-only' => true,
				'compare-text' => true,
			)
		);
		$this->assertSame( 1, $this->run_exit, $out );
		$this->assertStringContainsString( 'baseline has no text hash', $out );
	}

	/**
	 * Invalid baseline files stop the command before anything is rendered, and snapshot only fetches
	 * http(s) URLs of the base host.
	 *
	 * @spec TPI-56
	 * @group security
	 */
	public function test_baseline_input_is_validated(): void {
		$url   = (string) get_permalink( $this->run_ids['about'] );
		$cases = array(
			'missing'    => get_temp_dir() . 'cfpll-does-not-exist.json',
			'not json'   => $this->temp_file( 'not-json.json', 'this is not json {' ),
			'format 2'   => $this->temp_file(
				'format-2.json',
				(string) wp_json_encode(
					array(
						'format' => 2,
						'pages'  => array(),
					)
				)
			),
			'no pages'   => $this->temp_file( 'no-pages.json', (string) wp_json_encode( array( 'format' => 1 ) ) ),
			'non-scalar' => $this->temp_file(
				'non-scalar.json',
				(string) wp_json_encode(
					array(
						'format' => 1,
						'pages'  => array(
							array(
								'url'   => $url,
								'title' => array( 'x' ),
							),
						),
					)
				)
			),
		);
		$this->pages_answer();
		foreach ( $cases as $label => $file ) {
			$out = $this->tpi_cli( 'verify', array( 'baseline' => $file ) );
			$this->assertSame( 1, $this->run_exit, $label . ': ' . $out );
			$this->assertSame( array(), $this->requested['pll'], $label . ': nothing is rendered.' );
		}

		// Control: the same command with a valid file renders (TPI-54).
		$this->tpi_cli( 'verify', array( 'baseline' => $this->baseline( array( $this->page_entry( $url ) ) ) ) );
		$this->assertSame( array( (string) wp_parse_url( $url, PHP_URL_PATH ) ), $this->requested['pll'] );

		// Snapshot: another host is skipped and reported, and a sitemap on another host is refused.
		$this->fake_http( array() );
		$list = $this->temp_file( 'bad-urls.txt', "file:///etc/passwd\njavascript:alert(1)\nftp://other.test/x/\n" );
		$file = get_temp_dir() . 'cfpll-baseline-bad.json';
		$out  = $this->tpi_cli(
			'snapshot',
			array(
				'file' => $file,
				'urls' => $list,
			)
		);
		$this->assertSame( array(), $this->fetched, 'No other scheme or host is fetched.' );
		foreach ( array( 'file:///etc/passwd', 'javascript:', 'ftp://other.test/x/' ) as $url_text ) {
			$this->assertStringContainsString( $url_text, $out, 'Every skipped URL is reported.' );
		}
		$out = $this->tpi_cli(
			'snapshot',
			array(
				'file'    => $file,
				'urls'    => 'sitemap',
				'sitemap' => 'https://other.test/sitemap.xml',
			)
		);
		$this->assertSame( 1, $this->run_exit, 'A sitemap on another host is refused. ' . $out );
	}

	/**
	 * Baseline taxonomy archives use the same expected term-archive wording classification as normal
	 * verify: translated term names and archive labels, a production baseline that captured the source
	 * archive for a translated term URL, robots when both sides are noindex, and term hreflang URL
	 * changes are listed as expected/ non-goals; an unrelated title difference stays content.
	 *
	 * @spec TPI-54
	 * @spec TPI-55
	 * @group seo
	 */
	public function test_verify_baseline_classifies_expected_term_archive_differences(): void {
		$this->set_permalink_structure( '/%postname%/' );
		add_permastruct( 'category', 'category/%category%' );
		add_permastruct( 'post_tag', 'tag/%post_tag%' );
		$home = untrailingslashit( home_url() );
		$prod = 'https://prod.test';

		$source_wool = $this->run_ids['wool'];
		wp_update_term( $source_wool, 'post_tag', array( 'name' => 'wool' ) );
		$fr_wool = $this->translated_term( $source_wool, 'Wolle', 'wolle' );
		$this->tpi_slug( 'term', 'wool', 'fr_FR', 'wolle' );
		$wool_source_link = get_term_link( $source_wool );
		$wool_fr_link     = get_term_link( $fr_wool );
		$this->assertIsString( $wool_source_link );
		$this->assertIsString( $wool_fr_link );

		$source_training = self::factory()->term->create(
			array(
				'taxonomy'    => 'category',
				'name'        => 'Training',
				'slug'        => 'training',
				'description' => 'Source training description.',
			)
		);
		pll_set_term_language( $source_training, 'en' );
		$fr_training = self::factory()->term->create(
			array(
				'taxonomy'    => 'category',
				'name'        => 'Formation',
				'slug'        => 'formation',
				'description' => 'Description de formation.',
			)
		);
		pll_set_term_language( $fr_training, 'fr' );
		pll_save_term_translations(
			array(
				'en' => $source_training,
				'fr' => $fr_training,
			)
		);
		$training_source_link = get_term_link( $source_training );
		$training_fr_link     = get_term_link( $fr_training );
		$this->assertIsString( $training_source_link );
		$this->assertIsString( $training_fr_link );

		$wool_source_path  = (string) wp_parse_url( $wool_source_link, PHP_URL_PATH );
		$wool_fr_path      = (string) wp_parse_url( $wool_fr_link, PHP_URL_PATH );
		$training_src_path = (string) wp_parse_url( $training_source_link, PHP_URL_PATH );
		$training_fr_path  = (string) wp_parse_url( $training_fr_link, PHP_URL_PATH );

		$pages = array(
			$this->page_entry(
				$prod . $wool_fr_path,
				array(
					'title'       => 'Wool Archiv » Rochak Handknit',
					'description' => '',
					'h1'          => 'Schlagwort: Wolle',
					'canonical'   => $prod . $wool_fr_path,
					'robots'      => 'follow, noindex',
					'hreflang'    => array(
						'en' => $prod . $wool_source_path,
						'fr' => $prod . $wool_fr_path,
					),
				)
			),
			$this->page_entry(
				$prod . $training_fr_path,
				array(
					'lang'        => 'fr-FR',
					'title'       => 'Training Archives » Rochak Handknit',
					'description' => 'Description de formation.',
					'h1'          => 'Formation',
					'canonical'   => $prod . $training_fr_path,
					'robots'      => 'follow, noindex',
					'hreflang'    => array(
						'en' => $prod . $training_src_path,
						'fr' => $prod . $training_fr_path,
					),
				)
			),
		);
		$file  = $this->baseline( $pages, $prod );

		TpImportFakes::$render = function ( string $context, string $url ) use ( $home, $wool_source_path, $wool_fr_path, $training_src_path, $training_fr_path ) {
			unset( $context );
			$path = (string) wp_parse_url( $url, PHP_URL_PATH );
			if ( $wool_fr_path === $path ) {
				return $this->page_html(
					'fr-FR',
					'Wolle Archives » Rochak Handknit',
					'',
					'Tag: Wolle',
					$home . $wool_fr_path,
					'nofollow, noindex',
					array(
						'en' => $home . $wool_source_path,
						'fr' => $home . $wool_fr_path,
					)
				);
			}
			if ( $training_fr_path === $path ) {
				return $this->page_html(
					'fr-FR',
					'Formation Archives » Rochak Handknit',
					'Description de formation.',
					'Formation',
					'',
					'nofollow, noindex',
					array(
						'en' => $home . $training_src_path,
						'fr' => $home . $training_fr_path,
					)
				);
			}
			return $this->html( 'Page', 'Text', $url );
		};

		$out = $this->tpi_cli(
			'verify',
			array(
				'baseline'     => $file,
				'content-only' => true,
			)
		);
		$this->assertSame( 0, $this->run_exit, $out );
		$this->assertStringContainsString( 'Content differences (0)', $out );
		$this->assertStringContainsString( 'Expected term-archive differences (not counted)', $out );
		$this->assertStringContainsString( 'translated term name', $out );
		$this->assertStringContainsString( 'Staging environment noise:', $out );

		$changed = $this->baseline(
			array(
				$this->page_entry(
					$prod . $wool_fr_path,
					array(
						'title'       => 'Wolle Archives » Rochak Handknit',
						'description' => '',
						'h1'          => 'Tag: Wolle',
						'canonical'   => $prod . $wool_fr_path,
						'robots'      => 'nofollow, noindex',
						'hreflang'    => array(
							'en' => $prod . $wool_source_path,
							'fr' => $prod . '/fr/tag/old-wolle/',
						),
					)
				),
			),
			$prod
		);
		$out     = $this->tpi_cli(
			'verify',
			array(
				'baseline'     => $changed,
				'content-only' => true,
			)
		);
		$this->assertSame( 1, $this->run_exit, $out );
		$this->assertStringContainsString( $wool_fr_path . ' hreflang: baseline', $out, 'A term-archive hreflang URL change is a content difference.' );

		$bad = $this->baseline(
			array(
				$this->page_entry(
					$prod . $wool_fr_path,
					array(
						'title'       => 'Wool News » Rochak Handknit',
						'description' => '',
						'h1'          => 'Tag: Wolle',
						'canonical'   => $prod . $wool_fr_path,
						'robots'      => 'index,follow',
						'hreflang'    => array(
							'en' => $prod . $wool_source_path,
							'fr' => $prod . $wool_fr_path,
						),
					)
				),
			),
			$prod
		);
		$out = $this->tpi_cli(
			'verify',
			array(
				'baseline'     => $bad,
				'content-only' => true,
			)
		);
		$this->assertSame( 1, $this->run_exit, $out );
		$this->assertStringContainsString( $wool_fr_path . ' title: baseline "Wool News', $out );
	}

	/**
	 * Baseline verify uses the same hardened term-archive classifier: generic label tokens and short
	 * term substrings outside the anchored structure remain content differences (TPI-55, issue #269).
	 *
	 * @spec TPI-55
	 * @group seo
	 */
	public function test_verify_baseline_keeps_unrelated_term_archive_title_differences_counted(): void {
		$this->set_permalink_structure( '/%postname%/' );
		add_permastruct( 'category', 'category/%category%' );
		add_permastruct( 'post_tag', 'tag/%post_tag%' );
		$source = $this->run_ids['wool'];
		$fr     = $this->translated_term( $source, 'Wolle', 'wolle' );
		$this->tpi_slug( 'term', 'wool', 'fr_FR', 'wolle' );
		$fr_link = get_term_link( $fr );
		$this->assertIsString( $fr_link );
		$fr_path = (string) wp_parse_url( $fr_link, PHP_URL_PATH );
		$home    = untrailingslashit( home_url() );
		$prod    = 'https://prod.test';
		$cases   = array(
			array( 'Tag', 'Tag', 'Tag Archives', 'Tag Archives Tag' ),
			array( 'Category', 'Category', 'Category Archives', 'Category Tag Archives' ),
			array( 'De', 'De', 'De Archives', 'Design Archives' ),
			array( 'Wool', 'Laine', 'Wool Archives', 'Woolen Archives' ),
		);
		foreach ( $cases as $case ) {
			wp_update_term( $source, 'post_tag', array( 'name' => $case[0] ) );
			wp_update_term( $fr, 'post_tag', array( 'name' => $case[1] ) );
			$file                  = $this->baseline(
				array(
					$this->page_entry(
						$prod . $fr_path,
						array(
							'title'       => $case[2],
							'description' => '',
							'h1'          => 'Page',
							'canonical'   => $prod . $fr_path,
							'robots'      => '',
							'hreflang'    => array(),
						)
					),
				),
				$prod
			);
			$have                  = $case[3];
			TpImportFakes::$render = static function ( string $context, string $url ) use ( $home, $fr_path, $have ): string {
				unset( $context );
				if ( (string) wp_parse_url( $url, PHP_URL_PATH ) === $fr_path ) {
					return '<!doctype html><html lang="fr-FR"><head><title>' . esc_html( $have ) . '</title><meta name="description" content=""></head><body><h1>Page</h1></body></html>';
				}
				return '<!doctype html><html lang="fr-FR"><head><title>Page</title><meta name="description" content="Text"></head><body><h1>Page</h1></body></html>';
			};
			$out                   = $this->tpi_cli(
				'verify',
				array(
					'baseline'     => $file,
					'content-only' => true,
				)
			);
			$this->assertSame( 1, $this->run_exit, $case[0] . ' / ' . $have . ': ' . $out );
			$this->assertStringContainsString( $fr_path . ' title: baseline "' . $case[2] . '", Polylang "' . $have . '"', $out, $case[0] . ' / ' . $have . ' stays counted.' );
		}
	}

	/**
	 * Baseline verify counts a hreflang target that returns 301 or 404 on staging, and a baseline 301
	 * term archive that Polylang serves as 200 (issue #272).
	 *
	 * @spec TPI-54
	 * @spec TPI-55
	 * @group seo
	 */
	public function test_verify_baseline_counts_broken_hreflang_and_taxonomy_targets(): void {
		$this->set_permalink_structure( '/%postname%/' );
		add_permastruct( 'category', 'category/%category%' );
		add_permastruct( 'post_tag', 'tag/%post_tag%' );
		$home   = untrailingslashit( home_url() );
		$prod   = 'https://prod.test';
		$source = $this->run_ids['wool'];
		$fr     = $this->translated_term( $source, 'Wolle', 'wolle' );
		$this->tpi_slug( 'term', 'wool', 'fr_FR', 'wolle' );
		$source_link = get_term_link( $source );
		$fr_link     = get_term_link( $fr );
		$this->assertIsString( $source_link );
		$this->assertIsString( $fr_link );
		$fr_path               = (string) wp_parse_url( $fr_link, PHP_URL_PATH );
		$old_path              = '/fr/tag/old-wolle/';
		$bad_path              = '/fr/tag/missing/';
		$missing               = array(
			$old_path => array(
				'status'   => 301,
				'location' => $home . $fr_path,
				'html'     => '',
			),
			$bad_path => array(
				'status' => 404,
				'html'   => $this->html( 'Missing', '', '' ),
			),
		);
		$file                  = $this->baseline(
			array(
				$this->page_entry(
					$prod . $fr_path,
					array(
						'title'       => 'Wolle Archives » Rochak Handknit',
						'description' => '',
						'h1'          => 'Tag: Wolle',
						'canonical'   => $prod . $fr_path,
						'robots'      => '',
						'hreflang'    => array(
							'en' => $prod . (string) wp_parse_url( $source_link, PHP_URL_PATH ),
							'fr' => $prod . $fr_path,
							'de' => $prod . $old_path,
							'ne' => $prod . $bad_path,
						),
					)
				),
			),
			$prod
		);
		TpImportFakes::$render = function ( string $context, string $url ) use ( $home, $fr_path, $source_link, $missing ) {
			unset( $context );
			$path = (string) wp_parse_url( $url, PHP_URL_PATH );
			if ( isset( $missing[ $path ] ) ) {
				return $missing[ $path ];
			}
			if ( $path === $fr_path ) {
				return $this->page_html(
					'fr-FR',
					'Wolle Archives » Rochak Handknit',
					'',
					'Tag: Wolle',
					$home . $fr_path,
					'',
					array(
						'en' => $home . (string) wp_parse_url( $source_link, PHP_URL_PATH ),
						'fr' => $home . $fr_path,
						'de' => $home . '/fr/tag/old-wolle/',
						'ne' => $home . '/fr/tag/missing/',
					)
				);
			}
			return $this->html( 'Page', 'Text', $url );
		};
		$out                   = $this->tpi_cli(
			'verify',
			array(
				'baseline'     => $file,
				'content-only' => true,
			)
		);
		$this->assertSame( 1, $this->run_exit, $out );
		$this->assertStringContainsString( $old_path . ' hreflang target status: 301', $out );
		$this->assertStringContainsString( $bad_path . ' hreflang target status: 404', $out );

		$redirect_baseline = $this->baseline(
			array(
				$this->page_entry(
					$prod . $fr_path,
					array(
						'status'   => 301,
						'location' => $prod . '/fr/elsewhere/',
					)
				),
			),
			$prod
		);
		$out               = $this->tpi_cli(
			'verify',
			array(
				'baseline'     => $redirect_baseline,
				'content-only' => true,
			)
		);
		$this->assertSame( 1, $this->run_exit, $out );
		$this->assertStringContainsString( $fr_path . ' status: baseline 301, Polylang 200', $out );
	}

	/**
	 * A translated term created for a baseline test.
	 *
	 * @param int    $source Source term ID.
	 * @param string $name   Translated name.
	 * @param string $slug   Translated slug.
	 */
	private function translated_term( int $source, string $name, string $slug ): int {
		$term = get_term( $source );
		$this->assertInstanceOf( \WP_Term::class, $term );
		$created = self::factory()->term->create(
			array(
				'taxonomy' => $term->taxonomy,
				'name'     => $name,
				'slug'     => $slug,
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
		return $created;
	}

	/**
	 * A page with explicit head fields for a render closure.
	 *
	 * @param string                $lang        HTML language.
	 * @param string                $title       Title.
	 * @param string                $description Description.
	 * @param string                $h1          H1.
	 * @param string                $canonical   Canonical URL.
	 * @param string                $robots      Robots value.
	 * @param array<string, string> $hreflang    Language code => URL.
	 */
	private function page_html( string $lang, string $title, string $description, string $h1, string $canonical, string $robots, array $hreflang ): string {
		$links = '';
		foreach ( $hreflang as $code => $url ) {
			$links .= '<link rel="alternate" hreflang="' . esc_attr( $code ) . '" href="' . esc_url( $url ) . '">';
		}
		return '<!doctype html><html lang="' . esc_attr( $lang ) . '"><head><title>' . esc_html( $title ) . '</title>'
			. '<meta name="description" content="' . esc_attr( $description ) . '">'
			. ( '' === $robots ? '' : '<meta name="robots" content="' . esc_attr( $robots ) . '">' )
			. ( '' === $canonical ? '' : '<link rel="canonical" href="' . esc_url( $canonical ) . '">' )
			. $links . '</head><body><h1>' . esc_html( $h1 ) . '</h1></body></html>';
	}

	/**
	 * Baseline verify compares a 3xx redirect location and accepts relative hreflang targets, while
	 * checking the relative target for a 200 response.
	 *
	 * @spec TPI-54
	 * @spec TPI-55
	 */
	public function test_verify_baseline_compares_redirect_location_and_relative_hreflang(): void {
		$home                  = untrailingslashit( home_url() );
		$prod                  = 'https://prod.test';
		$file                  = $this->baseline(
			array(
				$this->page_entry(
					$prod . '/fr/redirected/',
					array(
						'status'   => 301,
						'location' => $prod . '/fr/expected/',
						'hreflang' => array(
							'en' => '',
							'fr' => '/fr/relative-target/',
						),
					)
				),
			),
			$prod
		);
		TpImportFakes::$render = function ( string $context, string $url ) use ( $home ) {
			unset( $context );
			$path = (string) wp_parse_url( $url, PHP_URL_PATH );
			if ( '/fr/redirected/' === $path ) {
				return array(
					'status'   => 301,
					'location' => $home . '/fr/other/',
					'html'     => '',
				);
			}
			if ( '/fr/relative-target/' === $path ) {
				return $this->html( 'Target', '', $home . '/fr/relative-target/' );
			}
			return $this->html( 'Page', 'Text', $url );
		};
		$out                   = $this->tpi_cli(
			'verify',
			array(
				'baseline'     => $file,
				'content-only' => true,
			)
		);
		$this->assertSame( 1, $this->run_exit, $out );
		$this->assertStringContainsString( '/fr/redirected/ location: baseline "' . $prod . '/fr/expected/", Polylang "' . $home . '/fr/other/"', $out );
		$this->assertStringNotContainsString( '/fr/relative-target/ hreflang target render:', $out );
	}

	/**
	 * A production baseline on another host and port maps URLs by path, treats canonical/robots
	 * staging noindex differences and a variable date title as non-goals, reports real canonical,
	 * robots, hreflang and status differences, and derives the baseline home when absent.
	 *
	 * @spec TPI-54
	 * @spec TPI-55
	 */
	public function test_verify_baseline_cross_host_paths_and_seo_non_goals(): void {
		$home = untrailingslashit( home_url() );
		$prod = 'https://prod.test:8443';
		update_post_meta( $this->run_ids['about'], 'rank_math_title', '%currentdate% - %title%' );

		TpImportFakes::$render = function ( string $context, string $url ) use ( $home, $prod ) {
			unset( $context );
			$path = (string) wp_parse_url( $url, PHP_URL_PATH );
			switch ( $path ) {
				case '/company/about-us/':
					return $this->html( 'Nouveau – About us', 'Texte', $home . '/company/about-us/', 'index,follow', array( 'fr' => $home . '/company/about-us/' ) );
				case '/company/':
					return $this->html( 'Company', 'Text', '', 'noindex,follow', array( 'en' => $home . '/company/' ) );
				case '/our-story/':
					return $this->html( 'Our story', 'Text', $home . '/wrong-canonical/', 'index,nofollow', array( 'en' => $home . '/other/' ) );
				case '/unknown/':
					return array(
						'status' => 404,
						'html'   => $this->html( 'Missing', '', '' ),
					);
				default:
					return $this->html( 'Page', 'Text', $home . '/some-canonical/', 'index,follow', array( 'en' => $home . '/page/' ) );
			}
		};

		$pages = array(
			$this->page_entry(
				$prod . '/company/about-us/',
				array(
					'title'       => 'Ancien – About us',
					'description' => 'Texte',
					'h1'          => 'Nouveau – About us',
					'canonical'   => $prod . '/company/about-us/',
					'robots'      => 'index,follow',
					'hreflang'    => array( 'fr' => $prod . '/company/about-us/' ),
				)
			),
			$this->page_entry(
				$prod . '/company/',
				array(
					'title'       => 'Company',
					'description' => 'Text',
					'h1'          => 'Company',
					'canonical'   => $prod . '/company/',
					'robots'      => 'index,follow',
					'hreflang'    => array( 'en' => $prod . '/company/' ),
				)
			),
			$this->page_entry(
				$prod . '/our-story/',
				array(
					'title'       => 'Our story',
					'description' => 'Text',
					'h1'          => 'Our story',
					'canonical'   => $prod . '/our-story/',
					'robots'      => 'index,follow',
					'hreflang'    => array( 'en' => $prod . '/our-story/' ),
				)
			),
			$this->page_entry( $prod . '/unknown/?x=1', array( 'status' => 200 ) ),
			$this->page_entry(
				$prod . '/unmapped/',
				array(
					'title'       => 'Page',
					'description' => 'Text',
					'h1'          => 'Page',
					'canonical'   => '',
					'robots'      => '',
					'hreflang'    => array( 'fr' => $prod . '/unmapped/' ),
				)
			),
		);
		$file  = $this->baseline( $pages, '' );

		$grouped = $this->tpi_cli(
			'verify',
			array(
				'baseline'     => $file,
				'content-only' => true,
			)
		);
		$this->assertSame( 1, $this->run_exit, $grouped );
		$this->assertStringContainsString( 'Staging environment noise: 1 canonical and 1 robots differences', $grouped );
		$this->assertStringNotContainsString( '/company/ canonical: staging noindex suppresses the canonical', $grouped, 'Staging noise is grouped by default.' );
		$this->assertStringNotContainsString( '/company/ robots: staging noindex:', $grouped );

		$out = $this->tpi_cli(
			'verify',
			array(
				'baseline'     => $file,
				'content-only' => true,
				'verbose'      => true,
			)
		);
		$this->assertSame( 1, $this->run_exit, $out );
		$this->assertStringContainsString( 'Rank Math variable title may change daily', $out );
		$this->assertStringContainsString( '/company/ canonical: staging noindex suppresses the canonical', $out );
		$this->assertStringContainsString( '/company/ robots: staging noindex: baseline "index,follow", Polylang "noindex,follow"', $out );
		$this->assertStringContainsString( '/our-story/ canonical: baseline', $out );
		$this->assertStringContainsString( '/our-story/ robots: baseline "index,follow", Polylang "index,nofollow"', $out );
		$this->assertStringContainsString( '/our-story/ hreflang: baseline', $out );
		$this->assertStringContainsString( '/unknown/ status: baseline 200, Polylang 404', $out );
		$this->assertStringContainsString( '/unmapped/ canonical: baseline "", Polylang', $out );
		$this->assertStringContainsString( '/unmapped/ hreflang: baseline', $out );
		$content = substr( $out, 0, (int) strpos( $out, 'Expected non-goals' ) );
		$this->assertStringNotContainsString( '/company/about-us/ title:', $content, 'A date-variable title is a non-goal, not content.' );
		$this->assertStringContainsString( 'Current home:', $out );
		$this->assertStringNotContainsString( 'Baseline home:', $out, 'An absent baseline home is not printed as empty.' );
	}

	/**
	 * Writes a baseline file of the given pages.
	/**
	 * Writes a baseline file of the given pages.
	 *
	 * @param array<int, array<string, mixed>> $pages Pages.
	 * @param string                           $home  Baseline home, or '' for absent.
	 */
	private function baseline( array $pages, string $home = '' ): string {
		$data = array(
			'format' => 1,
			'time'   => '2026-12-17T10:00:00Z',
			'pages'  => $pages,
		);
		if ( '' !== $home ) {
			$data['home'] = $home;
		}
		return $this->temp_file( 'baseline.json', (string) wp_json_encode( $data ) );
	}

	/**
	 * A baseline page entry.
	 *
	 * @param string               $url  URL.
	 * @param array<string, mixed> $over Overrides.
	 * @return array<string, mixed>
	 */
	private function page_entry( string $url, array $over = array() ): array {
		return array_merge(
			array(
				'url'         => $url,
				'status'      => 200,
				'lang'        => 'fr-FR',
				'title'       => 'Page',
				'description' => 'Text',
				'h1'          => 'Page',
				'canonical'   => $url,
				'robots'      => '',
				'hreflang'    => array(),
			),
			$over
		);
	}

	/**
	 * A page with the head fields the baseline reads.
	 *
	 * @param string                $title       Title.
	 * @param string                $description Meta description.
	 * @param string                $canonical   Canonical URL, or none.
	 * @param string                $robots      Robots value, or none.
	 * @param array<string, string> $hreflang    Language code => URL.
	 */
	private function html( string $title, string $description, string $canonical, string $robots = '', array $hreflang = array() ): string {
		$links = '';
		foreach ( $hreflang as $lang => $url ) {
			$links .= '<link rel="alternate" hreflang="' . esc_attr( $lang ) . '" href="' . esc_url( $url ) . '">';
		}
		return '<!doctype html><html lang="fr-FR"><head><title>' . esc_html( $title ) . '</title>'
			. '<meta name="description" content="' . esc_attr( $description ) . '">'
			. ( '' === $robots ? '' : '<meta name="robots" content="' . esc_attr( $robots ) . '">' )
			. ( '' === $canonical ? '' : '<link rel="canonical" href="' . esc_url( $canonical ) . '">' )
			. $links . '</head><body><h1>' . esc_html( $title ) . '</h1></body></html>';
	}

	/**
	 * Answers the HTTP API from a map, recording each requested URL.
	 *
	 * @param array<string, array{status?: int, html?: string, body?: string, location?: string, headers?: array<string, string>}> $answers URL => answer.
	 */
	private function fake_http( array $answers ): void {
		$this->fetched   = array();
		$this->http_args = array();
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $answers ) {
				$this->http_args[] = (array) $args;
				$this->fetched[]   = (string) $url;
				if ( ! isset( $answers[ (string) $url ] ) ) {
					return new \WP_Error( 'unreachable', 'No answer for ' . $url );
				}
				$answer  = $answers[ (string) $url ];
				$headers = isset( $answer['headers'] ) && is_array( $answer['headers'] ) ? $answer['headers'] : array();
				if ( isset( $answer['location'] ) ) {
					$headers['location'] = (string) $answer['location'];
				}
				return array(
					'headers'  => $headers,
					'body'     => (string) ( $answer['body'] ?? $answer['html'] ?? '' ),
					'response' => array(
						'code'    => (int) ( $answer['status'] ?? 200 ),
						'message' => '',
					),
					'cookies'  => array(),
				);
			},
			10,
			3
		);
		HttpFetcher::use_runner(
			function ( array $urls, int $jobs_limit, string $origin, int $timeout ) use ( $answers ): array {
				unset( $jobs_limit, $origin );
				$out = array();
				foreach ( $urls as $url ) {
					$this->http_args[] = array(
						'timeout'     => $timeout,
						'redirection' => 0,
					);
					$this->fetched[]   = (string) $url;
					if ( ! isset( $answers[ $url ] ) ) {
						$out[ $url ] = new \WP_Error( 'unreachable', 'No answer for ' . $url );
						continue;
					}
					$answer  = $answers[ $url ];
					$headers = isset( $answer['headers'] ) && is_array( $answer['headers'] ) ? $answer['headers'] : array();
					$x       = '';
					foreach ( $headers as $name => $value ) {
						if ( 0 === strcasecmp( (string) $name, 'x-robots-tag' ) ) {
							$x = is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value;
						}
					}
					$result = array(
						'status'   => (int) ( $answer['status'] ?? 200 ),
						'location' => isset( $answer['location'] ) ? (string) $answer['location'] : '',
						'html'     => (string) ( $answer['body'] ?? $answer['html'] ?? '' ),
					);
					if ( '' !== $x ) {
						$result['x_robots_tag'] = $x;
					}
					$out[ $url ] = $result;
				}
				return $out;
			}
		);
	}

	/**
	 * Every address answers with the same head, except those given; the requested paths are recorded.
	 *
	 * @param array<string, array<string, mixed>> $pages Answers by path.
	 */
	private function pages_answer( array $pages = array() ): void {
		$this->requested       = array(
			'pll' => array(),
			'tp'  => array(),
		);
		TpImportFakes::$render = function ( string $context, string $url ) use ( $pages ) {
			$path                          = (string) wp_parse_url( $url, PHP_URL_PATH );
			$this->requested[ $context ][] = $path;
			if ( 'pll' === $context && isset( $pages[ $url ] ) ) {
				return $pages[ $url ];
			}
			return $this->html( 'Page', 'Text', $url );
		};
	}

	/**
	 * An unused local TCP port.
	 */
	private function snapshot_free_port(): int {
		$server = stream_socket_server( 'tcp://127.0.0.1:0', $errno, $errstr );
		$this->assertIsResource( $server, 'A local test port is available: ' . $errstr );
		$name = (string) stream_socket_get_name( $server, false );
		fclose( $server ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Test socket.
		unset( $errno );
		return (int) substr( $name, strrpos( $name, ':' ) + 1 );
	}

	/**
	 * Waits until a local test HTTP server accepts connections.
	 *
	 * @param int $port Port.
	 */
	private function snapshot_wait_for_port( int $port ): void {
		for ( $i = 0; $i < 60; $i++ ) {
			$connection = @fsockopen( '127.0.0.1', $port, $errno, $errstr, 0.1 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fsockopen -- Polling the test server.
			if ( is_resource( $connection ) ) {
				fclose( $connection ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Test socket.
				return;
			}
			unset( $errno, $errstr );
			usleep( 50000 );
		}
		$this->fail( 'The local test HTTP server did not start.' );
	}

	/**
	 * Writes a temporary file and returns its path.
	 *
	 * @param string $name    File name.
	 * @param string $content Content.
	 */
	private function temp_file( string $name, string $content ): string {
		$file = get_temp_dir() . 'cfpll-' . $name;
		file_put_contents( $file, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test fixture.
		return $file;
	}
}
