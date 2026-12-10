<?php
/**
 * Tests of the HEALTH Site Health checks (docs/specs/health.md): registration, the sample, what each check reports.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Tests\Fixtures\HealthSite;
use WP_UnitTestCase;

/**
 * Pages are served through `pre_http_request` (see HealthSite). Every test first boots the plugin and runs a
 * HEALTH test through Site Health, which only exists once the module does.
 */
class HealthChecksTest extends WP_UnitTestCase {

	use HealthSite;

	/**
	 * The two HEALTH tests.
	 *
	 * @var string[]
	 */
	private static array $tests = array( 'cfpll_hreflang', 'cfpll_canonical' );

	/**
	 * Languages en, fr, ne and the translated post P, with correct pages served.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_health_site();
	}

	/**
	 * Stops serving pages.
	 */
	public function tear_down(): void {
		$this->tear_down_health_site();
		parent::tear_down();
	}

	/**
	 * @spec HEALTH-01
	 * @group pending
	 */
	public function test_both_tests_are_async_site_health_tests_with_a_rest_route_and_a_direct_runner(): void {
		$this->boot_health( true );
		$this->assert_health_booted();

		$async = $this->status_tests()['async'];
		foreach ( self::$tests as $name ) {
			$this->assertArrayHasKey( $name, $async, $name . ' is not an async Site Health test.' );
			$this->assertTrue( $async[ $name ]['has_rest'] ?? false, $name . ': has_rest' );
			$this->assertSame( rest_url( 'cfpll/v1/site-health/' . $name ), $async[ $name ]['test'] ?? null, $name . ': test URL' );
			$this->assertTrue( is_callable( $async[ $name ]['async_direct_test'] ?? null ), $name . ': async_direct_test' );
		}
	}

	/**
	 * @spec HEALTH-02
	 * @group pending
	 */
	public function test_a_run_fetches_every_home_and_translation_once_as_a_logged_out_visitor(): void {
		$this->login();
		$this->boot_health();
		$this->assert_health_booted();

		$result = $this->run_test( 'cfpll_hreflang' );

		$expected = array_merge( array_values( $this->home_urls() ), array_values( $this->urls( $this->p ) ) );
		foreach ( $expected as $url ) {
			$this->assertContains( $url, $this->fetched, 'Not fetched: ' . $url );
		}
		$this->assertSame( array_values( array_unique( $this->fetched ) ), $this->fetched, 'A URL was fetched twice in one run.' );
		$this->assertCount( 6, $this->fetched, 'The sample is the three homes and the three translations of P.' );
		foreach ( $this->fetch_args as $i => $args ) {
			$url = $this->fetched[ $i ];
			$this->assertSame( 0, (int) ( $args['redirection'] ?? -1 ), $url . ': redirection' );
			$this->assertEquals( 5, $args['timeout'] ?? null, $url . ': timeout' );
			$this->assertEmpty( $args['cookies'] ?? array(), $url . ': no cookies' );
			$headers = array_change_key_case( (array) ( $args['headers'] ?? array() ) );
			$this->assertArrayNotHasKey( 'cookie', $headers, $url . ': no Cookie header' );
		}
		$this->assertMatchesRegularExpression( '/\b6\b/', $this->result_text( $result ), 'The description says how many pages were checked.' );
	}

	/**
	 * @spec HEALTH-02
	 * @group pending
	 */
	public function test_the_sample_takes_the_three_most_recently_modified_translated_posts_per_language(): void {
		$this->set_modified( $this->p, '2025-01-01 00:00:00' );
		$groups = array();
		foreach ( array( 1, 2, 3, 4 ) as $i ) {
			$groups[ $i ] = $this->make_group( array( 'en', 'fr', 'ne' ), 'G' . $i );
			$this->set_modified( $groups[ $i ], '2026-01-0' . $i . ' 00:00:00' );
		}
		$lone = $this->make_group( array( 'en' ), 'Lone' );
		$this->set_modified( $lone, '2026-02-01 00:00:00' );
		$this->boot_health();
		$this->assert_health_booted();

		$this->run_test( 'cfpll_hreflang' );

		foreach ( array( 4, 3, 2 ) as $i ) {
			foreach ( $this->urls( $groups[ $i ] ) as $url ) {
				$this->assertContains( $url, $this->fetched, 'G' . $i . ' is among the three most recent: ' . $url );
			}
		}
		foreach ( array_merge( array_values( $this->urls( $groups[1] ) ), array_values( $this->urls( $this->p ) ) ) as $url ) {
			$this->assertNotContains( $url, $this->fetched, 'Older than the three most recent: ' . $url );
		}
		$this->assertNotContains( (string) get_permalink( $lone['en'] ), $this->fetched, 'A post without a translation is not sampled.' );
	}

	/**
	 * Edge case "More than 30 URLs to fetch".
	 *
	 * @spec HEALTH-02
	 * @group pending
	 */
	public function test_a_run_stops_at_thirty_fetches_and_says_so(): void {
		$posts = $this->urls( $this->p );
		$extra = array();
		foreach ( range( 1, 40 ) as $i ) {
			$extra[ 'en-' . str_pad( (string) $i, 3, '0', STR_PAD_LEFT ) ] = home_url( '/extra-' . $i . '/' );
		}
		$this->serve( $posts['en'], $this->page( 'en', $posts + $extra, $posts['en'] ) );
		$this->boot_health();
		$this->assert_health_booted();

		$result = $this->run_test( 'cfpll_hreflang' );

		$this->assertCount( 30, $this->fetched );
		$this->assertCount( 30, array_unique( $this->fetched ) );
		$this->assertMatchesRegularExpression( '/\b30\b/', $this->result_text( $result ), 'The description says the check was limited to 30 pages.' );
	}

	/**
	 * @spec HEALTH-04
	 * @group seo
	 * @group pending
	 */
	public function test_a_second_hreflang_set_is_reported(): void {
		$posts = $this->urls( $this->p );
		foreach ( $posts as $slug => $url ) {
			$this->serve( $url, $this->page( $slug, $posts, $url, $this->hreflang_set( $posts ) ) );
		}
		$this->boot_health();
		$this->assert_health_booted();

		$result = $this->run_test( 'cfpll_hreflang' );
		$text   = $this->result_text( $result );

		$this->assertSame( 'recommended', $result['status'] ?? null );
		$this->assertStringContainsString( $posts['fr'], $text );
		$this->assertMatchesRegularExpression( '/more than one set/i', $text );
	}

	/**
	 * @spec HEALTH-05
	 * @group seo
	 * @group pending
	 */
	public function test_a_missing_self_reference_and_a_missing_return_link_are_reported(): void {
		$posts = $this->urls( $this->p );
		$no_fr = $posts;
		unset( $no_fr['fr'] );
		$this->serve( $posts['fr'], $this->page( 'fr', $no_fr, $posts['fr'] ) );
		$this->boot_health();
		$this->assert_health_booted();

		$result = $this->run_test( 'cfpll_hreflang' );
		$text   = $this->result_text( $result );

		$this->assertSame( 'recommended', $result['status'] ?? null );
		$this->assertStringContainsString( $posts['fr'], $text );
		$this->assertMatchesRegularExpression( '/does not list itself/i', $text );
		$this->assertMatchesRegularExpression( '/does not link back/i', $text );
	}

	/**
	 * Broken hreflang links, with the pattern of the issue each gives.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function broken_links(): array {
		return array(
			'relative href'         => array( 'relative', '/not absolute/i' ),
			'href to another site'  => array( 'foreign', '/another site/i' ),
			'invalid language code' => array( 'code', '/not valid/i' ),
			'two x-default links'   => array( 'x-default', '/more than one[^.]*x-default|x-default[^.]*more than one/i' ),
		);
	}

	/**
	 * @spec HEALTH-06
	 * @group seo
	 * @group pending
	 * @dataProvider broken_links
	 *
	 * @param string $broken  Which link is broken.
	 * @param string $pattern The issue.
	 */
	public function test_a_broken_hreflang_link_is_reported( string $broken, string $pattern ): void {
		$posts = $this->urls( $this->p );
		$alts  = $posts;
		$more  = '';
		switch ( $broken ) {
			case 'relative':
				$alts['ne'] = wp_make_link_relative( $posts['ne'] );
				break;
			case 'foreign':
				$alts['ne'] = 'https://other.example/ne/';
				break;
			case 'code':
				$alts = array( 'en_US' => $posts['en'] ) + $alts;
				unset( $alts['en'] );
				break;
			default:
				$alts['x-default'] = $posts['en'];
				$more              = $this->hreflang_set( array( 'x-default' => $this->home_urls()['en'] ) );
		}
		$this->serve( $posts['fr'], $this->page( 'fr', $alts, $posts['fr'], $more ) );
		$this->boot_health();
		$this->assert_health_booted();

		$result = $this->run_test( 'cfpll_hreflang' );
		$text   = $this->result_text( $result );

		$this->assertSame( 'recommended', $result['status'] ?? null );
		$this->assertStringContainsString( $posts['fr'], $text );
		$this->assertMatchesRegularExpression( $pattern, $text );
	}

	/**
	 * Unhealthy hreflang targets, with the pattern of the issue each gives.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function unhealthy_targets(): array {
		return array(
			'404'          => array( '404', '/404/' ),
			'301 redirect' => array( 'redirect', '/redirect/i' ),
			'robots meta'  => array( 'meta', '/not to index/i' ),
			'X-Robots-Tag' => array( 'header', '/not to index/i' ),
		);
	}

	/**
	 * @spec HEALTH-07
	 * @group seo
	 * @group pending
	 * @dataProvider unhealthy_targets
	 *
	 * @param string $target_kind What is wrong with the target.
	 * @param string $pattern     The issue.
	 */
	public function test_an_unhealthy_hreflang_target_is_reported( string $target_kind, string $pattern ): void {
		$posts  = $this->urls( $this->p );
		$target = home_url( '/health-target/' );
		$this->serve( $posts['fr'], $this->page( 'fr', $posts + array( 'de' => $target ), $posts['fr'] ) );
		switch ( $target_kind ) {
			case '404':
				$this->serve( $target, $this->page( 'en', array(), null ), 404 );
				break;
			case 'redirect':
				$this->serve( $target, '', 301, array( 'location' => home_url( '/elsewhere/' ) ) );
				break;
			case 'meta':
				$this->serve( $target, $this->page( 'en', array(), null, '<meta name="robots" content="noindex, follow" />' ) );
				break;
			default:
				$this->serve( $target, $this->page( 'en', array(), null ), 200, array( 'x-robots-tag' => 'noindex' ) );
		}
		$this->boot_health();
		$this->assert_health_booted();

		$result = $this->run_test( 'cfpll_hreflang' );
		$text   = $this->result_text( $result );

		$this->assertSame( 'recommended', $result['status'] ?? null );
		$this->assertStringContainsString( $target, $text );
		$this->assertMatchesRegularExpression( $pattern, $text );
		if ( 'redirect' === $target_kind ) {
			$this->assertStringContainsString( home_url( '/elsewhere/' ), $text, 'The issue says where the target redirects.' );
		}
	}

	/**
	 * Polylang's output with hide_default off: `x-default` on the homes points at the root, which redirects.
	 *
	 * @spec HEALTH-07
	 * @spec HEALTH-05
	 * @group seo
	 * @group pending
	 */
	public function test_a_redirecting_x_default_is_not_reported_but_another_redirecting_link_is(): void {
		$homes = $this->home_urls();
		$root  = home_url( '/root/' );
		foreach ( $homes as $slug => $url ) {
			$this->serve( $url, $this->page( $slug, $homes + array( 'x-default' => $root ), $url ) );
		}
		$this->serve( $root, '', 302, array( 'location' => $homes['en'] ) );
		$posts  = $this->urls( $this->p );
		$target = home_url( '/moved/' );
		$this->serve( $posts['fr'], $this->page( 'fr', $posts + array( 'de' => $target ), $posts['fr'] ) );
		$this->serve( $target, '', 301, array( 'location' => home_url( '/elsewhere/' ) ) );
		$this->boot_health();
		$this->assert_health_booted();

		$result = $this->run_test( 'cfpll_hreflang' );
		$text   = $this->result_text( $result );

		$this->assertContains( $root, $this->fetched, 'Control: the x-default target is fetched.' );
		$this->assertStringContainsString( $target, $text, 'Control: a redirecting link that is not x-default is reported.' );
		$this->assertMatchesRegularExpression( '/redirect/i', $text );
		$this->assertStringNotContainsString( $root, $text, 'The redirecting x-default target is neither a redirect issue nor a missing return link.' );
	}

	/**
	 * @spec HEALTH-07
	 * @group seo
	 * @group pending
	 */
	public function test_an_x_default_target_that_returns_404_is_still_reported(): void {
		$homes = $this->home_urls();
		$gone  = home_url( '/gone/' );
		foreach ( $homes as $slug => $url ) {
			$this->serve( $url, $this->page( $slug, $homes + array( 'x-default' => $gone ), $url ) );
		}
		$this->serve( $gone, $this->page( 'en', array(), null ), 404 );
		$this->boot_health();
		$this->assert_health_booted();

		$result = $this->run_test( 'cfpll_hreflang' );
		$text   = $this->result_text( $result );

		$this->assertSame( 'recommended', $result['status'] ?? null );
		$this->assertStringContainsString( $gone, $text );
		$this->assertMatchesRegularExpression( '/404/', $text );
	}

	/**
	 * Also checks the badge every result carries.
	 *
	 * @spec HEALTH-08
	 * @group seo
	 * @group pending
	 */
	public function test_self_canonicals_and_matching_languages_are_good_and_a_page_without_canonical_is_fine(): void {
		$posts = $this->urls( $this->p );
		$this->serve( $posts['ne'], $this->page( 'ne', $posts, null ) );
		$this->boot_health();
		$this->assert_health_booted();

		$result = $this->run_test( 'cfpll_canonical' );

		$this->assertSame( 'good', $result['status'] ?? null, $this->result_text( $result ) );
		$this->assertSame( 'Canonical links and page languages match', $result['label'] ?? null );
		$this->assertSame( 'Companion for Polylang', $result['badge']['label'] ?? null );
		$this->assertSame( 'blue', $result['badge']['color'] ?? null );
		$this->assertSame( 'cfpll_canonical', $result['test'] ?? null );
	}

	/**
	 * Canonical and language problems on P_fr, with the pattern of the issue each gives.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function canonical_problems(): array {
		return array(
			'canonical to the English version' => array( 'other-language', '/English version/' ),
			'canonical to another address'     => array( 'elsewhere', '/another address/i' ),
			'html lang of another language'    => array( 'lang', '/declares (English|en)/i' ),
		);
	}

	/**
	 * @spec HEALTH-08
	 * @group seo
	 * @group pending
	 * @dataProvider canonical_problems
	 *
	 * @param string $problem What is wrong on P_fr.
	 * @param string $pattern The issue.
	 */
	public function test_a_canonical_or_language_problem_is_reported( string $problem, string $pattern ): void {
		$posts = $this->urls( $this->p );
		switch ( $problem ) {
			case 'other-language':
				$page = $this->page( 'fr', $posts, $posts['en'] );
				break;
			case 'elsewhere':
				$page = $this->page( 'fr', $posts, home_url( '/elsewhere/' ) );
				break;
			default:
				$page = $this->page( 'fr', $posts, $posts['fr'], '', 'en-US' );
		}
		$this->serve( $posts['fr'], $page );
		$this->boot_health();
		$this->assert_health_booted();

		$result = $this->run_test( 'cfpll_canonical' );
		$text   = $this->result_text( $result );

		$this->assertSame( 'recommended', $result['status'] ?? null );
		$this->assertStringContainsString( $posts['fr'], $text );
		$this->assertMatchesRegularExpression( $pattern, $text );
	}

	/**
	 * Failed fetches of P_fr.
	 *
	 * @return array<string, array{string}>
	 */
	public static function failed_fetches(): array {
		return array(
			'timeout' => array( 'timeout' ),
			'503'     => array( '503' ),
		);
	}

	/**
	 * @spec HEALTH-09
	 * @group pending
	 * @dataProvider failed_fetches
	 *
	 * @param string $failure How the fetch fails.
	 */
	public function test_a_page_that_cannot_be_fetched_is_reported_and_the_others_are_still_checked( string $failure ): void {
		$posts = $this->urls( $this->p );
		if ( 'timeout' === $failure ) {
			$this->fail_fetch( $posts['fr'] );
		} else {
			$this->serve( $posts['fr'], 'Service Unavailable', 503 );
		}
		$this->boot_health();
		$this->assert_health_booted();

		foreach ( self::$tests as $name ) {
			$result = $this->run_test( $name );
			$text   = $this->result_text( $result );
			$this->assertSame( 'recommended', $result['status'] ?? null, $name );
			$this->assertSame( 'Some pages could not be checked', $result['label'] ?? null, $name );
			$this->assertStringContainsString( $posts['fr'], $text, $name );
			$this->assertMatchesRegularExpression( '/could not be checked/i', $text, $name );
			$this->assertContains( $posts['ne'], $this->fetched, $name . ': the other pages are still checked.' );
		}
	}

	/**
	 * @spec HEALTH-09
	 * @group pending
	 */
	public function test_when_every_fetch_fails_the_result_points_to_the_loopback_test(): void {
		foreach ( array_merge( array_values( $this->home_urls() ), array_values( $this->urls( $this->p ) ) ) as $url ) {
			$this->fail_fetch( $url );
		}
		$this->boot_health();
		$this->assert_health_booted();

		$result = $this->run_test( 'cfpll_hreflang' );

		$this->assertSame( 'recommended', $result['status'] ?? null );
		$this->assertMatchesRegularExpression( '/loopback/i', $this->result_text( $result ) );
	}

	/**
	 * @spec HEALTH-10
	 * @group security
	 * @group pending
	 */
	public function test_markup_from_a_fetched_page_is_escaped_and_the_result_links_to_google(): void {
		$posts   = $this->urls( $this->p );
		$payload = '"><script>alert(1)</script>';
		$this->serve( $posts['fr'], $this->page( 'fr', $posts + array( 'de' => $payload ), $posts['fr'] ) );
		$this->boot_health();
		$this->assert_health_booted();

		$result = $this->run_test( 'cfpll_hreflang' );

		$this->assertSame( 'recommended', $result['status'] ?? null, 'Control: the link with the payload gives an issue.' );
		$raw = (string) ( $result['description'] ?? '' ) . (string) ( $result['actions'] ?? '' ) . (string) ( $result['label'] ?? '' );
		$this->assertStringNotContainsString( '<script>alert(1)</script>', $raw );
		$this->assertStringNotContainsString( '"><script', $raw );
		$this->assertStringContainsString( 'developers.google.com/search/docs/specialty/international', (string) ( $result['actions'] ?? '' ) );
	}

	/**
	 * @spec HEALTH-10
	 * @group security
	 * @group pending
	 */
	public function test_a_result_lists_at_most_ten_issues_then_says_how_many_more(): void {
		$posts = $this->urls( $this->p );
		$alts  = $posts;
		foreach ( range( 1, 12 ) as $i ) {
			$alts[ 'bad_' . $i ] = $posts['fr'];
		}
		$this->serve( $posts['fr'], $this->page( 'fr', $alts, $posts['fr'] ) );
		$this->boot_health();
		$this->assert_health_booted();

		$result = $this->run_test( 'cfpll_hreflang' );
		$text   = $this->result_text( $result );

		$this->assertSame( 'recommended', $result['status'] ?? null );
		$this->assertMatchesRegularExpression( '/and \d+ more/i', $text );
		$this->assertLessThanOrEqual( 10, preg_match_all( '/not valid/i', $text ), 'At most 10 issues are listed.' );
	}

	/**
	 * Each fetch takes 6 seconds on the fake clock: fetches start at 0, 6, 12 and 18 seconds, and none at 24.
	 *
	 * @spec HEALTH-17
	 * @group pending
	 */
	public function test_a_run_starts_no_fetch_after_twenty_seconds_and_says_it_stopped_early(): void {
		$this->tick = 6.0;
		$this->boot_health();
		$this->assert_health_booted();

		$result = $this->run_test( 'cfpll_hreflang' );

		$this->assertCount( 4, $this->fetched, implode( ', ', $this->fetched ) );
		$this->assertSame( 'recommended', $result['status'] ?? null );
		$this->assertMatchesRegularExpression( '/stopped early/i', $this->result_text( $result ) );
	}

	/**
	 * @spec HEALTH-17
	 * @group pending
	 */
	public function test_a_run_stops_after_the_homes_when_none_answers(): void {
		$homes = $this->home_urls();
		foreach ( $homes as $url ) {
			$this->fail_fetch( $url );
		}
		$this->boot_health();
		$this->assert_health_booted();

		$result = $this->run_test( 'cfpll_hreflang' );

		$this->assertEqualsCanonicalizing( array_values( $homes ), $this->fetched, 'Only the home URLs are fetched.' );
		$this->assertSame( 'recommended', $result['status'] ?? null );
		$this->assertMatchesRegularExpression( '/loopback/i', $this->result_text( $result ) );
	}

	/**
	 * Sets the modified date of posts.
	 *
	 * @param array<string, int> $group Post ids.
	 * @param string             $date  MySQL date.
	 */
	private function set_modified( array $group, string $date ): void {
		global $wpdb;
		foreach ( $group as $id ) {
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- fixture: a fixed modified date.
				$wpdb->posts,
				array(
					'post_modified'     => $date,
					'post_modified_gmt' => $date,
				),
				array( 'ID' => $id )
			);
			clean_post_cache( $id );
		}
	}
}
