<?php
/**
 * The Languages → SEO audit screen (docs/specs/seo-audit.md, SEO-01 to SEO-11).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Dependency;
use CompanionForPolylang\Options;
use CompanionForPolylang\Plugin;
use CompanionForPolylang\Tests\Fixtures\HealthRedirect;
use CompanionForPolylang\Tests\Fixtures\HealthSite;
use WPDieException;
use WP_UnitTestCase;

// phpcs:disable WordPress.NamingConventions.ValidHookName.UseUnderscores -- Core admin page hooks.
/**
 * Screen registration, audit snapshot, visual cards, URL table, configuration and guards.
 */
class SeoAuditTest extends WP_UnitTestCase {

	use HealthSite;

	/**
	 * Resets the transient and site.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_health_site();
		delete_transient( 'cfpll_seo_audit' );
	}

	/**
	 * Cleans up.
	 */
	public function tear_down(): void {
		delete_transient( 'cfpll_seo_audit' );
		$this->tear_down_health_site();
		parent::tear_down();
	}

	/**
	 * The Languages submenu entry for the SEO audit page, or null.
	 */
	private function menu_entry(): ?array {
		global $menu, $submenu, $_registered_pages, $_wp_submenu_nopriv, $_wp_menu_nopriv, $_parent_pages, $admin_page_hooks;
		$menu               = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- rebuilt for the test.
		$submenu            = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		$_registered_pages  = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		$_wp_submenu_nopriv = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		$_wp_menu_nopriv    = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		$_parent_pages      = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		$admin_page_hooks   = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		do_action( 'admin_menu' );
		foreach ( (array) ( $submenu['mlang'] ?? array() ) as $entry ) {
			if ( 'cfpll-seo-audit' === ( $entry[2] ?? '' ) ) {
				return $entry;
			}
		}
		return null;
	}

	/**
	 * Renders the audit page.
	 *
	 * @param array<string, string> $get Query args.
	 */
	private function audit_page( array $get = array() ): string {
		if ( null === $this->health_plugin || ! in_array( 'health', $this->health_plugin->registry()->booted(), true ) ) {
			return '';
		}
		$stored = Options::get()['modules'];
		if ( array_key_exists( 'health', $stored ) && ! $stored['health'] ) {
			return '';
		}
		unset( $_GET['page'], $_GET['cfpll_seo'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- test request.
		$_GET['page'] = 'cfpll-seo-audit';
		foreach ( $get as $key => $value ) {
			$_GET[ $key ] = $value;
		}
		$GLOBALS['pagenow']     = 'admin.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		$GLOBALS['plugin_page'] = 'cfpll-seo-audit'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		set_current_screen( 'languages_page_cfpll-seo-audit' );
		ob_start();
		$this->health_plugin->registry()->all()['health']->render_audit_page();
		return (string) ob_get_clean();
	}

	/**
	 * Posts the run form.
	 *
	 * @param string|null $nonce Nonce value; null sends none.
	 * @return string|null Redirect location, or null if not redirected.
	 */
	private function run_audit( ?string $nonce ): ?string {
		// phpcs:disable WordPress.Security.NonceVerification -- simulates the form post.
		$_POST['action']    = 'cfpll_seo_audit';
		$_REQUEST['action'] = 'cfpll_seo_audit';
		if ( null !== $nonce ) {
			$_POST['_wpnonce']    = $nonce;
			$_REQUEST['_wpnonce'] = $nonce;
		}
		// phpcs:enable
		try {
			do_action( 'admin_post_cfpll_seo_audit' );
		} catch ( HealthRedirect $redirect ) {
			return $redirect->location;
		}
		return null;
	}

	/**
	 * Visible text.
	 *
	 * @param string $html HTML.
	 */
	private function text( string $html ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) ) );
	}

	/**
	 * The submenu, capability and page heading.
	 *
	 * @spec SEO-01
	 * @group security
	 * @group pending
	 */
	public function test_screen_menu_and_permissions(): void {
		$this->boot_health();
		$this->assert_health_booted();
		$this->login();

		$entry = $this->menu_entry();
		$this->assertNotNull( $entry, 'An administrator gets the SEO audit submenu.' );
		$this->assertSame( 'manage_options', $entry[1] ?? '' );
		$html = $this->audit_page();
		$this->assertStringContainsString( '<h1>Multilingual SEO audit</h1>', $html );

		$this->login( 'editor' );
		$this->assertNull( $this->menu_entry(), 'An editor gets no SEO audit submenu.' );
	}

	/**
	 * Empty state, configuration summary and accessible structure before any run.
	 *
	 * @spec SEO-02, SEO-06, SEO-09
	 * @group seo
	 * @group pending
	 */
	public function test_empty_state_and_configuration_summary(): void {
		$this->boot_health();
		$this->assert_health_booted();
		$this->login();

		$html = $this->audit_page();
		$text = $this->text( $html );
		$this->assertStringContainsString( 'No SEO audit has been run yet.', $text );
		$this->assertStringContainsString( 'Run SEO audit', $text );
		$this->assertStringContainsString( 'cfpll-seo-config', $html );
		$this->assertStringContainsString( 'Polylang URL mode', $text );
		$this->assertStringContainsString( 'SEO plugin compatibility', $text );
		$this->assertStringContainsString( 'No supported SEO plugin detected', $text );
		$this->assertStringContainsString( 'Translated URL slugs', $text );
		$this->assertStringContainsString( 'Sitemaps', $text );
		$this->assertSame( array(), $this->fetched, 'Rendering the screen makes no HTTP request.' );
		$this->assertSame( 1, substr_count( $html, '<h1' ), 'One h1.' );
		$this->assertStringContainsString( '<caption>', $html );
		$this->assertStringContainsString( 'scope="col"', $html );
		$this->assertStringNotContainsString( '<script', $html, 'No inline scripts.' );

		// Configuration changes are read live.
		update_option(
			Options::OPTION_NAME,
			array(
				'modules' => array(
					'health' => true,
					'slug'   => true,
				),
				'slug'    => array(
					'bases'     => array( 'post_type:product' => array( 'fr' => 'produits' ) ),
					'x_default' => 'default_language',
				),
			)
		);
		add_filter( 'wp_sitemaps_enabled', '__return_false' );
		$text = $this->text( $this->audit_page() );
		$this->assertStringContainsString( 'On — 1 custom bases', $text );
		$this->assertStringContainsString( 'default_language', $text );
		$this->assertStringContainsString( 'Sitemaps disabled', $text );
		$this->assertStringContainsString( 'Needs attention', $text );
		remove_filter( 'wp_sitemaps_enabled', '__return_false' );
	}

	/**
	 * A clean run stores the snapshot and health results and renders every visual section.
	 *
	 * @spec SEO-03, SEO-04, SEO-05, SEO-07
	 * @group seo
	 * @group security
	 * @group pending
	 */
	public function test_clean_run_renders_summary_checks_languages_urls_and_stores_results(): void {
		$this->boot_health();
		$this->assert_health_booted();
		$this->login();

		$before = count( $this->fetched );
		$this->audit_page();
		$this->assertSame( $before, count( $this->fetched ), 'Control: rendering before a run does not scan.' );

		$location = $this->run_audit( wp_create_nonce( 'cfpll_seo_audit' ) );
		$this->assertNotNull( $location );
		$this->assertStringContainsString( 'page=cfpll-seo-audit', $location );
		$this->assertStringContainsString( 'cfpll_seo=done', $location );
		$this->assertNotFalse( get_transient( 'cfpll_seo_audit' ) );
		$health = get_transient( 'cfpll_health_last' );
		$this->assertIsArray( $health );
		$this->assertArrayHasKey( 'cfpll_hreflang', $health );
		$this->assertArrayHasKey( 'cfpll_canonical', $health );

		$html = $this->audit_page( array( 'cfpll_seo' => 'done' ) );
		$text = $this->text( $html );
		$this->assertStringContainsString( 'Multilingual SEO ready', $text );
		$this->assertStringContainsString( 'Languages: 3', $text );
		$this->assertStringContainsString( 'Checks passed: 5 of 5', $text );
		$this->assertSame( 5, substr_count( $html, 'class="cfpll-seo-check"' ), 'Five check cards.' );
		foreach ( array( 'hreflang', 'canonical', 'page-lang', 'urls', 'indexability' ) as $check ) {
			$this->assertStringContainsString( 'data-check="' . $check . '"', $html, $check );
		}
		$this->assertSame( 5, substr_count( $html, 'Passed' ) );
		$this->assertStringContainsString( 'cfpll-seo-languages', $html );
		foreach ( array( 'en', 'fr', 'ne' ) as $lang ) {
			$this->assertStringContainsString( 'data-language="' . $lang . '"', $html );
		}
		$this->assertStringContainsString( 'cfpll-seo-urls', $html );
		$this->assertStringContainsString( 'URLs checked', $text );
		$this->assertStringContainsString( 'OK', $text );
		$audit = get_transient( 'cfpll_seo_audit' );
		$this->assertIsArray( $audit );
		$this->assertSame( count( $audit['rows'] ), substr_count( $html, 'class="cfpll-seo-url"' ) );
		$this->assertStringContainsString( 'The SEO audit finished.', $text );
	}

	/**
	 * Broken pages make categories and the language card show Needs attention while clean checks still pass.
	 *
	 * @spec SEO-03, SEO-04
	 * @group seo
	 * @group pending
	 */
	public function test_check_categories_and_language_status_follow_the_scan(): void {
		$urls = $this->urls( $this->p );
		$this->serve(
			$urls['fr'],
			$this->page(
				'fr',
				$urls,
				$urls['en'],
				'<meta name="robots" content="noindex">',
				'en-US'
			)
		);
		$this->boot_health();
		$this->assert_health_booted();
		$this->login();
		$this->run_audit( wp_create_nonce( 'cfpll_seo_audit' ) );

		$html = $this->audit_page();
		$text = $this->text( $html );
		$this->assertStringContainsString( 'SEO improvements recommended', $text );
		$this->assertStringContainsString( 'data-check="canonical" data-status="recommended"', $html );
		$this->assertStringContainsString( 'data-check="page-lang" data-status="recommended"', $html );
		$this->assertStringContainsString( 'data-check="indexability" data-status="recommended"', $html );
		$this->assertStringContainsString( 'data-check="urls" data-status="good"', $html );
		$this->assertStringContainsString( 'data-check="hreflang" data-status="recommended"', $html, 'A noindex hreflang target also flags hreflang.' );
		$this->assertStringNotContainsString( 'Multilingual SEO ready', $text );
		$this->assertStringContainsString( 'declares en-US', $text );
		$this->assertStringContainsString( 'asks search engines not to index it', $text );
		$this->assertMatchesRegularExpression( '#data-language="fr"[^>]*>.*?Needs attention#s', $html );
	}

	/**
	 * Secrets in stored snapshot fields are escaped, and the page is accessible.
	 *
	 * @spec SEO-08, SEO-09
	 * @group security
	 * @group pending
	 */
	public function test_snapshot_values_are_escaped_and_structure_is_accessible(): void {
		$this->boot_health();
		$this->assert_health_booted();
		$this->login();
		$payload = '"><script>alert(1)</script>';
		set_transient(
			'cfpll_seo_audit',
			array(
				'time'      => time(),
				'pages'     => 1,
				'languages' => array(
					'en' => array(
						'name'   => $payload,
						'locale' => 'en_US',
					),
				),
				'checks'    => array(
					'hreflang'     => array(
						'status' => 'recommended',
						'issues' => 1,
					),
					'canonical'    => array(
						'status' => 'good',
						'issues' => 0,
					),
					'page-lang'    => array(
						'status' => 'good',
						'issues' => 0,
					),
					'urls'         => array(
						'status' => 'good',
						'issues' => 0,
					),
					'indexability' => array(
						'status' => 'good',
						'issues' => 0,
					),
				),
				'rows'      => array(
					array(
						'url'           => $payload,
						'lang'          => 'en',
						'http'          => 200,
						'declared_lang' => $payload,
						'canonical'     => $payload,
						'alternates'    => 1,
						'status'        => 'recommended',
						'issues'        => array( $payload ),
					),
				),
				'flags'     => array(
					'unreachable' => false,
					'stopped'     => false,
					'limited'     => false,
					'failed'      => 0,
				),
			)
		);

		$html = $this->audit_page();
		$this->assertStringNotContainsString( '<script>alert(1)</script>', $html );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( 'onerror=', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
		$this->assertSame( 1, substr_count( $html, '<h1' ) );
		$this->assertStringContainsString( '<caption>', $html );
		$this->assertStringContainsString( 'scope="col"', $html );
		$this->assertStringContainsString( 'scope="row"', $html );
		$this->assertStringContainsString( 'Needs attention', $this->text( $html ) );
	}

	/**
	 * Run action refuses bad nonce/capability and a GET never scans.
	 *
	 * @spec SEO-07
	 * @group security
	 * @group pending
	 */
	public function test_run_audit_refuses_bad_requests_and_get_never_scans(): void {
		$this->boot_health();
		$this->assert_health_booted();
		$this->login();
		set_transient( 'cfpll_seo_audit', 'before', DAY_IN_SECONDS );

		$this->audit_page();
		$this->assertSame( array(), $this->fetched, 'A GET renders stored data only.' );
		$this->assertSame( 'before', get_transient( 'cfpll_seo_audit' ) );

		foreach ( array( null, 'not-a-nonce' ) as $nonce ) {
			try {
				$this->run_audit( $nonce );
				$this->fail( 'The request was not refused.' );
			} catch ( WPDieException $refused ) {
				$this->assertSame( 403, $refused->getCode() );
			}
			$this->assertSame( array(), $this->fetched );
			$this->assertSame( 'before', get_transient( 'cfpll_seo_audit' ) );
		}

		$this->login( 'editor' );
		$nonce = wp_create_nonce( 'cfpll_seo_audit' );
		try {
			$this->run_audit( $nonce );
			$this->fail( 'An editor cannot run the audit.' );
		} catch ( WPDieException $refused ) {
			$this->assertSame( 403, $refused->getCode() );
		}
		$this->assertSame( array(), $this->fetched );
	}

	/**
	 * Auditing does not add front-end HTTP or unwanted queries and the transient is not autoloaded.
	 *
	 * @spec SEO-10
	 * @group performance
	 * @group pending
	 */
	public function test_audit_cost_and_transient_autoload(): void {
		$this->boot_health();
		$this->assert_health_booted();
		$this->login();
		$this->run_audit( wp_create_nonce( 'cfpll_seo_audit' ) );
		global $wpdb;
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", '_transient_cfpll_seo_audit' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertContains( $autoload, array( 'no', 'off' ) );
		$this->assertLessThanOrEqual( 30, count( $this->fetched ) );
		$this->assertSame( array_values( array_unique( $this->fetched ) ), $this->fetched );

		$before = count( $this->fetched );
		$this->audit_page();
		$this->assertSame( $before, count( $this->fetched ), 'Rendering the screen makes no HTTP request.' );
	}

	/**
	 * HEALTH stays the switch: off no submenu, Pro active still available and existing HEALTH results unchanged.
	 *
	 * @spec SEO-11
	 * @group coexistence
	 * @group pending
	 */
	public function test_health_switch_and_coexistence(): void {
		$builtin = array_values( array_filter( \CompanionForPolylang\Modules\Registry::builtin(), static fn( $m ) => 'health' === $m->id() ) );
		$this->assertCount( 1, $builtin );
		$this->assertFalse( $builtin[0]->overlaps_pro() );

		$this->boot_health( true );
		$this->assert_health_booted();
		$this->login();
		$this->assertNotNull( $this->menu_entry(), 'Control: on, the submenu exists.' );
		$this->login( 'administrator' );
		$pro = new Plugin();
		$this->assertContains( 'health', $pro->registry()->boot( array( 'health' => true ), Dependency::PRO_ACTIVE, $pro->adapter() ), 'HEALTH still boots with Pro active.' );

		update_option( Options::OPTION_NAME, array( 'modules' => array( 'health' => false ) ) );
		$off = new Plugin();
		$off->boot();
		$this->assertNull( $this->menu_entry(), 'Off, there is no SEO audit submenu.' );
		$this->assertSame( '', $this->audit_page() );
	}
}
