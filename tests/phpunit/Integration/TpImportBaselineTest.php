<?php
/**
 * Baseline snapshot and parity verify (docs/specs/tp-import-baseline.md, TPI-53 to TPI-56).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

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
		$this->fetched             = array();
		$this->requested           = array(
			'pll' => array(),
			'tp'  => array(),
		);
	}

	/**
	 * Restores Polylang.
	 */
	public function tear_down(): void {
		$this->tpi_run_tear_down();
		parent::tear_down();
	}

	/**
	 * A URL list is fetched once per URL as a visitor, and the baseline file holds one entry per URL
	 * with its head fields, mode 0600; other hosts and schemes are skipped and reported; --limit
	 * fetches only the first n and reports the rest.
	 *
	 * @spec TPI-53
	 * @group pending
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
	}

	/**
	 * --urls=sitemap reads the sitemap index and its children, fetching each page once.
	 *
	 * @spec TPI-53
	 * @group pending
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
	 * A baseline built from the current Polylang site gives no difference and renders every entry
	 * in-process, never in the TranslatePress context; a baseline with another title is a difference.
	 *
	 * @spec TPI-54
	 * @group seo
	 * @group pending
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
	 * @group pending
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
		$this->assertMatchesRegularExpression( '/Expected non-goals[^\n]*1|1[^\n]*Expected non-goals/', $out, 'The typography difference is counted as a non-goal.' );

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
	 * Invalid baseline files stop the command before anything is rendered, and snapshot only fetches
	 * http(s) URLs of the base host.
	 *
	 * @spec TPI-56
	 * @group security
	 * @group pending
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
	 * Writes a baseline file of the given pages.
	 *
	 * @param array<int, array<string, mixed>> $pages Pages.
	 */
	private function baseline( array $pages ): string {
		return $this->temp_file(
			'baseline.json',
			(string) wp_json_encode(
				array(
					'format' => 1,
					'time'   => '2026-12-17T10:00:00Z',
					'home'   => home_url(),
					'pages'  => $pages,
				)
			)
		);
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
	 * @param array<string, array{status?: int, html?: string, body?: string}> $answers URL => answer.
	 */
	private function fake_http( array $answers ): void {
		$this->fetched = array();
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $answers ) {
				unset( $args );
				$this->fetched[] = (string) $url;
				if ( ! isset( $answers[ (string) $url ] ) ) {
					return new \WP_Error( 'unreachable', 'No answer for ' . $url );
				}
				$answer = $answers[ (string) $url ];
				return array(
					'headers'  => array(),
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
