<?php
/**
 * Tests of who reaches HEALTH and where it shows (docs/specs/health.md): REST, Info tab, default switch, Pro,
 * cost outside its screens, the Companion page panel and the "Check now" action.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Admin\Settings;
use CompanionForPolylang\Dependency;
use CompanionForPolylang\Modules\Health\Report;
use CompanionForPolylang\Options;
use CompanionForPolylang\Plugin;
use CompanionForPolylang\Tests\Fixtures\HealthSite;
use WP_UnitTestCase;
use WPDieException;

/**
 * Each negative assertion follows a control that only holds once the module exists.
 */
class HealthAccessTest extends WP_UnitTestCase {

	use HealthSite;

	/**
	 * Name of the switch field of the module on the Modules tab.
	 *
	 * @var string
	 */
	private static string $switch = 'cfpll_settings[modules][health]';

	/**
	 * Languages en, fr, ne and the translated post P, with correct pages served.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_health_site();
		delete_transient( 'cfpll_health_last' );
	}

	/**
	 * Stops serving pages.
	 */
	public function tear_down(): void {
		$this->tear_down_health_site();
		parent::tear_down();
	}

	/**
	 * @spec HEALTH-11
	 * @group security
	 */
	public function test_the_rest_route_answers_users_who_can_view_site_health_only(): void {
		$this->boot_health();
		$this->assert_health_booted();

		$this->login();
		$ok = $this->rest_test( 'cfpll_hreflang' );
		$this->assertSame( 200, $ok->get_status(), 'Control: an administrator gets the result.' );
		$data = $ok->get_data();
		$this->assertSame( 'cfpll_hreflang', is_array( $data ) ? ( $data['test'] ?? null ) : null );
		$this->assertNotSame( array(), $this->fetched, 'Control: the administrator\'s request fetched pages.' );

		$this->login( 'editor' );
		$this->assertFalse( current_user_can( 'view_site_health_checks' ), 'Fixture: an editor cannot view Site Health checks.' );
		$this->fetched = array();
		$this->assertContains( $this->rest_test( 'cfpll_hreflang' )->get_status(), array( 401, 403 ), 'An editor is refused.' );
		$this->assertSame( array(), $this->fetched, 'An editor\'s request fetches nothing.' );

		wp_set_current_user( 0 );
		$this->assertContains( $this->rest_test( 'cfpll_canonical' )->get_status(), array( 401, 403 ), 'A logged-out request is refused.' );
		$this->assertSame( array(), $this->fetched, 'A logged-out request fetches nothing.' );

		$this->login();
		$this->assertSame( 404, $this->rest_test( 'cfpll_unknown' )->get_status(), 'An unknown test name.' );
	}

	/**
	 * @spec HEALTH-12
	 */
	public function test_the_info_tab_shows_the_last_run_of_each_test(): void {
		$this->boot_health();
		$this->assert_health_booted();
		$this->login();
		$hreflang  = $this->run_test( 'cfpll_hreflang' );
		$canonical = $this->run_test( 'cfpll_canonical' );

		$section = $this->info_section();
		$this->assertNotNull( $section, 'No "Companion for Polylang: multilingual check" section in the Info tab.' );
		$text = $this->section_text( $section );
		$this->assertStringContainsString( (string) $hreflang['label'], $text );
		$this->assertStringContainsString( (string) $canonical['label'], $text );
		$this->assertMatchesRegularExpression( '/\b6\b/', $text, 'The pages checked.' );
		$this->assertStringNotContainsString( 'Not run yet', $text );
		foreach ( (array) ( $section['fields'] ?? array() ) as $key => $field ) {
			$this->assertEmpty( is_array( $field ) ? ( $field['private'] ?? false ) : false, 'Field ' . $key . ' is private.' );
		}
	}

	/**
	 * @spec HEALTH-12
	 */
	public function test_the_info_tab_says_not_run_yet_without_a_stored_result(): void {
		$this->boot_health();
		$this->assert_health_booted();

		$section = $this->info_section();

		$this->assertNotNull( $section, 'No "Companion for Polylang: multilingual check" section in the Info tab.' );
		$this->assertStringContainsString( 'Not run yet', $this->section_text( $section ) );
	}

	/**
	 * @spec HEALTH-13
	 * @group coexistence
	 */
	public function test_without_a_stored_switch_the_module_is_on_and_its_switch_is_ticked(): void {
		$this->boot_health( null );
		$this->assert_health_booted();

		$async = $this->status_tests()['async'];
		$this->assertArrayHasKey( 'cfpll_hreflang', $async );
		$this->assertArrayHasKey( 'cfpll_canonical', $async );

		$this->login();
		$this->assertTrue( $this->switch_checked( $this->render_modules_tab() ), 'The switch is ticked.' );
	}

	/**
	 * @spec HEALTH-13
	 * @group coexistence
	 */
	public function test_saving_the_modules_tab_with_the_switch_unticked_keeps_the_module_off(): void {
		$this->login();
		delete_option( Options::OPTION_NAME );
		( new Settings( new Plugin() ) )->register_setting();
		update_option(
			Options::OPTION_NAME,
			array(
				'_tab'    => 'modules',
				'modules' => array(),
			)
		);
		$stored = get_option( Options::OPTION_NAME );
		$this->assertIsArray( $stored );
		$this->assertArrayHasKey( 'health', (array) ( $stored['modules'] ?? array() ), 'The unticked switch is stored.' );
		$this->assertFalse( $stored['modules']['health'] );

		$plugin = new Plugin();
		$plugin->boot();
		$this->assertArrayHasKey( 'health', $plugin->registry()->all(), 'Control: the module is registered.' );
		$this->assertNotContains( 'health', $plugin->registry()->booted(), 'The module stays off on a later request.' );
		$off_tests = $this->status_tests();
		$off_info  = apply_filters( 'debug_information', array() );

		add_filter( 'cfpll_modules', '__return_empty_array' );
		( new Plugin() )->boot();
		$without_tests = $this->status_tests();
		$without_info  = apply_filters( 'debug_information', array() );
		remove_filter( 'cfpll_modules', '__return_empty_array' );

		$this->assertEquals( $without_tests, $off_tests, 'site_status_tests with the module off.' );
		$this->assertEquals( $without_info, $off_info, 'debug_information with the module off.' );

		// Control: the comparison sees the module once it runs.
		$this->boot_health( true );
		$this->assertNotEquals( $without_tests, $this->status_tests() );
	}

	/**
	 * @spec HEALTH-13
	 * @group coexistence
	 */
	public function test_with_polylang_pro_the_module_still_boots(): void {
		$plugin = new Plugin();

		$booted = $plugin->registry()->boot( array( 'health' => true ), Dependency::PRO_ACTIVE, $plugin->adapter() );

		$this->assertContains( 'health', $booted );
		$this->assertFalse( $plugin->registry()->all()['health']->overlaps_pro() );
	}

	/**
	 * @spec HEALTH-13
	 * @group coexistence
	 */
	public function test_polylang_site_health_tests_and_info_are_unchanged(): void {
		$before      = $this->status_tests();
		$info_before = apply_filters( 'debug_information', array() );

		$this->boot_health();
		$this->assert_health_booted();
		$after      = $this->status_tests();
		$info_after = apply_filters( 'debug_information', array() );

		$ours = array();
		foreach ( array( 'direct', 'async' ) as $kind ) {
			$this->assertEquals( $this->others( $before[ $kind ] ), $this->others( $after[ $kind ] ), $kind . ' tests of others are unchanged.' );
			$ours = array_merge( $ours, array_diff( array_keys( $after[ $kind ] ), array_keys( $this->others( $after[ $kind ] ) ) ) );
		}
		$this->assertEqualsCanonicalizing( array( 'cfpll_hreflang', 'cfpll_canonical' ), $ours, 'HEALTH adds exactly its two tests.' );
		$this->assertEquals( $this->others( (array) $info_before ), $this->others( (array) $info_after ), 'Info sections of others are unchanged.' );
	}

	/**
	 * HEALTH-14 in its own terms, as SYNC-10 does: no query of a front-end request has Companion code on its stack,
	 * and none of these requests fetches a page.
	 *
	 * @spec HEALTH-14
	 * @group performance
	 */
	public function test_requests_outside_its_screens_fetch_nothing_and_the_front_end_runs_no_query_from_it(): void {
		$this->boot_health();
		$this->assert_health_booted();
		$this->login();
		$this->run_test( 'cfpll_hreflang' ); // A stored result, so the Companion page has something to show.

		$front = function (): void {
			$this->go_to( (string) get_permalink( $this->p['en'] ) );
			while ( have_posts() ) {
				the_post();
				apply_filters( 'the_content', get_the_content() );
			}
			wp_reset_postdata();
		};
		$admin = static function (): void {
			set_current_screen( 'edit-post' );
			ob_start();
			do_action( 'admin_notices' );
			ob_end_clean();
		};

		foreach ( array( 'first', 'second' ) as $run ) {
			$this->fetched = array();
			$queries       = $this->attributed_queries( $front );
			$this->assertNotSame( array(), $queries, 'Control: the query recorder sees the front-end request.' );
			$this->assertSame( array(), $this->from_companion( $queries ), 'Front-end request, ' . $run . ' run: queries from Companion.' );
			$this->assertSame( array(), $this->fetched, 'Front-end request, ' . $run . ' run: pages fetched.' );

			$admin();
			$this->assertSame( array(), $this->fetched, 'Admin request, ' . $run . ' run: pages fetched.' );

			$this->render_modules_tab();
			$this->assertSame( array(), $this->fetched, 'Companion page, ' . $run . ' run: pages fetched.' );
		}
	}

	/**
	 * @spec HEALTH-15
	 * @group security
	 */
	public function test_the_companion_page_shows_the_check_a_button_and_a_link_to_site_health(): void {
		$this->boot_health();
		$this->assert_health_booted();
		$this->login();

		$html = $this->render_modules_tab();
		$text = $this->text( $html );

		$this->assertStringContainsString( 'Multilingual check', $text );
		$this->assertStringContainsString( 'Not run yet', $text );
		$this->assertStringContainsString( 'Check now', $text . ' ' . $html );
		$this->assertStringContainsString( 'admin-post.php', $html );
		$this->assertStringContainsString( 'cfpll_health_check', $html );
		$this->assertStringContainsString( 'site-health.php', $html );
	}

	/**
	 * @spec HEALTH-15
	 * @group security
	 */
	public function test_the_companion_page_shows_the_last_result_with_markup_from_pages_escaped(): void {
		$posts = $this->urls( $this->p );
		$this->serve( $posts['fr'], $this->page( 'fr', $posts + array( 'de' => '"><script>alert(1)</script>' ), $posts['fr'] ) );
		$this->boot_health();
		$this->assert_health_booted();
		$this->login();
		$result = $this->run_test( 'cfpll_hreflang' );
		$this->assertSame( 'recommended', $result['status'] ?? null, 'Control: the link with the payload gives an issue.' );

		$html = $this->render_modules_tab();
		$text = $this->text( $html );

		$this->assertStringContainsString( $this->text( (string) $result['label'] ), $text, 'The status is shown as text.' );
		$this->assertStringNotContainsString( 'Not run yet', $text );
		$this->assertStringNotContainsString( '<script>alert(1)</script>', $html );
		$this->assertStringNotContainsString( '"><script', $html );
	}

	/**
	 * Absolute issue URLs link to the page, with Edit when the user can edit it; relative URLs stay code.
	 *
	 * @spec HEALTH-15
	 */
	public function test_issue_links_point_to_the_page_and_its_edit_screen(): void {
		$this->boot_health();
		$this->assert_health_booted();
		$this->login();
		$url = (string) get_permalink( $this->p['en'] );
		set_transient(
			Report::TRANSIENT,
			array(
				'cfpll_hreflang' => array(
					'time'   => time(),
					'pages'  => 1,
					'status' => 'recommended',
					'label'  => 'Some links need attention',
					'issues' => array(
						array(
							'url'     => $url,
							'message' => 'Missing self link',
						),
						array(
							'url'     => '/fr/missing/',
							'message' => 'Relative path',
						),
					),
					'more'   => 0,
				),
			)
		);

		$html = $this->render_modules_tab();

		$this->assertStringContainsString( 'href="' . esc_url( $url ) . '"', $html );
		$this->assertStringContainsString( '>Edit</a>', $html );
		$this->assertStringContainsString( '<code>/fr/missing/</code>', $html );
	}

	/**
	 * @spec HEALTH-15
	 * @group security
	 */
	public function test_the_section_is_not_shown_when_the_module_is_off(): void {
		$this->login();
		$plugin = $this->boot_health( false );
		$this->assertArrayHasKey( 'health', $plugin->registry()->all(), 'Control: the module is registered.' );

		$html = $this->render_modules_tab();

		$this->assertTrue( str_contains( $html, esc_attr( self::$switch ) ), 'Control: the module\'s switch is on the page.' );
		$this->assertFalse( $this->switch_checked( $html ), 'Fixture: the switch is off.' );
		$this->assertStringNotContainsString( 'Multilingual check', $this->text( $html ) );
	}

	/**
	 * @spec HEALTH-15
	 * @group security
	 */
	public function test_the_section_is_not_shown_to_a_user_who_cannot_view_site_health(): void {
		$this->boot_health();
		$this->assert_health_booted();
		$this->login();
		$this->assertStringContainsString( 'Multilingual check', $this->text( $this->render_modules_tab() ), 'Control: the administrator sees the section.' );

		$this->deny_site_health();
		$html = $this->render_modules_tab();

		$this->assertTrue( str_contains( $html, esc_attr( self::$switch ) ), 'Control: the page still renders the modules.' );
		$this->assertStringNotContainsString( 'Multilingual check', $this->text( $html ) );
	}

	/**
	 * @spec HEALTH-16
	 * @group security
	 */
	public function test_check_now_runs_the_tests_stores_them_and_returns_to_the_companion_page(): void {
		$this->boot_health();
		$this->assert_health_booted();
		$this->login();

		$location = $this->check_now( wp_create_nonce( 'cfpll_health_check' ) );

		$this->assertNotNull( $location, 'The handler redirects.' );
		$this->assertStringContainsString( 'page=cfpll', (string) $location );
		$this->assertNotSame( array(), $this->fetched, 'Pages were fetched.' );
		$this->assertNotFalse( get_transient( 'cfpll_health_last' ), 'The results are stored.' );
	}

	/**
	 * Refused "Check now" requests.
	 *
	 * @return array<string, array{string}>
	 */
	public static function refused_checks(): array {
		return array(
			'no nonce'                         => array( 'none' ),
			'invalid nonce'                    => array( 'invalid' ),
			'user who cannot view Site Health' => array( 'capability' ),
		);
	}

	/**
	 * @spec HEALTH-16
	 * @group security
	 * @dataProvider refused_checks
	 *
	 * @param string $refusal Why the request is refused.
	 */
	public function test_check_now_without_a_valid_nonce_or_the_capability_ends_with_403( string $refusal ): void {
		$this->boot_health();
		$this->assert_health_booted();
		$this->login();
		set_transient( 'cfpll_health_last', 'before', DAY_IN_SECONDS );
		$nonce = wp_create_nonce( 'cfpll_health_check' );
		if ( 'capability' === $refusal ) {
			$this->deny_site_health();
		}

		try {
			$this->check_now( 'none' === $refusal ? null : ( 'invalid' === $refusal ? 'not-a-nonce' : $nonce ) );
			$this->fail( 'The request was not refused.' );
		} catch ( WPDieException $refused ) {
			$this->assertSame( 403, $refused->getCode() );
		}

		$this->assertSame( array(), $this->fetched, 'No page is fetched.' );
		$this->assertSame( 'before', get_transient( 'cfpll_health_last' ), 'The stored result is unchanged.' );
	}

	/**
	 * The HEALTH section of the Info tab.
	 *
	 * @return array<string, mixed>|null
	 */
	private function info_section(): ?array {
		foreach ( (array) apply_filters( 'debug_information', array() ) as $section ) {
			if ( is_array( $section ) && 'Companion for Polylang: multilingual check' === ( $section['label'] ?? null ) ) {
				return $section;
			}
		}
		return null;
	}

	/**
	 * Labels and values of an Info section as text.
	 *
	 * @param array<string, mixed> $section Info section.
	 */
	private function section_text( array $section ): string {
		$parts = array( (string) ( $section['description'] ?? '' ) );
		foreach ( (array) ( $section['fields'] ?? array() ) as $field ) {
			if ( is_array( $field ) ) {
				$parts[] = (string) ( $field['label'] ?? '' );
				$parts[] = is_array( $field['value'] ?? null ) ? implode( ' ', array_map( 'strval', $field['value'] ) ) : (string) ( $field['value'] ?? '' );
			}
		}
		return $this->text( implode( ' ', $parts ) );
	}

	/**
	 * Entries whose key does not start with `cfpll`.
	 *
	 * @param array<string, mixed> $entries Tests or Info sections.
	 * @return array<string, mixed>
	 */
	private function others( array $entries ): array {
		return array_filter( $entries, static fn( $key ) => ! str_starts_with( (string) $key, 'cfpll' ), ARRAY_FILTER_USE_KEY );
	}

	/**
	 * Whether the module's switch is ticked on a rendered Modules tab.
	 *
	 * @param string $html Rendered page.
	 */
	private function switch_checked( string $html ): bool {
		$tags = new \WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag( 'input' ) ) {
			if ( self::$switch === $tags->get_attribute( 'name' ) ) {
				return null !== $tags->get_attribute( 'checked' );
			}
		}
		$this->fail( 'The module\'s switch is not on the Modules tab.' );
	}
}
