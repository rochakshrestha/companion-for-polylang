<?php
/**
 * Tests that each sampled page opens in its own language (docs/specs/health-url-language.md): sampled pages
 * that redirect or return an error, the shared-slug sample, and escaping of the redirect target.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Tests\Fixtures\HealthSite;
use WP_UnitTestCase;

/**
 * Pages are served through `pre_http_request` (see HealthSite). Where a test checks that a broken page is
 * reported, it first runs the same test with every page correct and expects `good`. On the base branch a
 * sampled page that redirects is dropped without an issue, so those tests fail there.
 */
class HealthUrlLanguageTest extends WP_UnitTestCase {

	use HealthSite;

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
	 * What P_fr answers, and the pattern of the issue it gives.
	 *
	 * @return array<string, array{int, string, string}>
	 */
	public static function broken_answers(): array {
		return array(
			'301 to the English version' => array( 301, 'en', '/redirects to the English version/i' ),
			'302 to the English version' => array( 302, 'en', '/redirects to the English version/i' ),
			'307 to the English version' => array( 307, 'en', '/redirects to the English version/i' ),
			'308 to the English version' => array( 308, 'en', '/redirects to the English version/i' ),
			'301 to the Nepali version'  => array( 301, 'ne', '/redirects to the नेपाली version/iu' ),
			'301 to another site'        => array( 301, 'elsewhere', '/redirects to another address/i' ),
			'returns 404'                => array( 404, '', '/returns an error.*\b404\b/i' ),
			'returns 410'                => array( 410, '', '/returns an error.*\b410\b/i' ),
		);
	}

	/**
	 * @spec HEALTH-18
	 * @group pending
	 * @group seo
	 * @dataProvider broken_answers
	 *
	 * @param int    $code    Status code P_fr answers with.
	 * @param string $to      Where a redirect leads: a language slug, `elsewhere`, or '' for no redirect.
	 * @param string $pattern The issue.
	 */
	public function test_a_sampled_page_that_redirects_or_returns_an_error_is_reported( int $code, string $to, string $pattern ): void {
		$posts = $this->urls( $this->p );
		$this->boot_health();
		$this->assert_health_booted();

		$control = $this->run_test( 'cfpll_canonical' );
		$this->assertSame( 'good', $control['status'] ?? null, 'Control: with P_fr served 200 in French, the test is good. ' . $this->result_text( $control ) );

		$this->fetched = array();
		if ( '' === $to ) {
			$this->serve( $posts['fr'], $this->page( 'en', array(), null ), $code );
		} else {
			$location = 'elsewhere' === $to ? 'https://elsewhere.example/page/' : $posts[ $to ];
			$this->serve( $posts['fr'], '', $code, array( 'location' => $location ) );
		}

		$result = $this->run_test( 'cfpll_canonical' );
		$text   = $this->result_text( $result );

		$this->assertContains( $posts['fr'], $this->fetched, 'Fixture: P_fr is sampled.' );
		$this->assertSame( 'recommended', $result['status'] ?? null, $text );
		$this->assertStringContainsString( $posts['fr'], $text, 'The issue names the page.' );
		$this->assertMatchesRegularExpression( $pattern, $text );
		if ( '' !== $to ) {
			$this->assertStringContainsString( 'elsewhere' === $to ? 'https://elsewhere.example/page/' : $posts[ $to ], $text, 'The issue says where the page redirects.' );
		}
	}

	/**
	 * A language home is a sampled URL too.
	 *
	 * @spec HEALTH-18
	 * @group pending
	 * @group seo
	 */
	public function test_a_language_home_that_redirects_to_another_language_is_reported(): void {
		$homes = $this->home_urls();
		$this->boot_health();
		$this->assert_health_booted();

		$control = $this->run_test( 'cfpll_canonical' );
		$this->assertSame( 'good', $control['status'] ?? null, 'Control: every home served 200. ' . $this->result_text( $control ) );

		$this->serve( $homes['fr'], '', 301, array( 'location' => $homes['en'] ) );

		$result = $this->run_test( 'cfpll_canonical' );
		$text   = $this->result_text( $result );

		$this->assertSame( 'recommended', $result['status'] ?? null, $text );
		$this->assertStringContainsString( $homes['fr'], $text );
		$this->assertMatchesRegularExpression( '/redirects to .*English/i', $text, 'The issue names the language the home redirects to.' );
	}

	/**
	 * @spec HEALTH-19
	 * @group pending
	 * @group seo
	 */
	public function test_a_post_that_shares_its_slug_with_a_translation_is_in_the_sample(): void {
		global $wpdb;
		$this->set_modified( $this->p, '2025-01-01 00:00:00' );
		$wpdb->update( $wpdb->posts, array( 'post_name' => get_post_field( 'post_name', $this->p['en'] ) ), array( 'ID' => $this->p['fr'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- fixture: a shared slug, as SLUG-12 saves it.
		clean_post_cache( $this->p['fr'] );
		$this->assertSame( get_post_field( 'post_name', $this->p['en'] ), get_post_field( 'post_name', $this->p['fr'] ), 'Fixture: P_fr shares P_en\'s slug.' );

		$groups = array();
		foreach ( array( 1, 2, 3, 4 ) as $i ) {
			$groups[ $i ] = $this->make_group( array( 'en', 'fr', 'ne' ), 'G' . $i );
			$this->set_modified( $groups[ $i ], '2026-01-0' . $i . ' 00:00:00' );
		}
		$this->boot_health();
		$this->assert_health_booted();

		$this->run_test( 'cfpll_canonical' );

		$this->assertContains( $this->urls( $this->p )['fr'], $this->fetched, 'The shared-slug post is sampled although four French posts are newer.' );
		foreach ( array( 4, 3 ) as $i ) {
			$this->assertContains( $this->urls( $groups[ $i ] )['fr'], $this->fetched, 'G' . $i . ' fills one of the other two places.' );
		}
		$french = array_map( static fn( array $group ): string => (string) get_permalink( $group['fr'] ), $groups );
		$this->assertNotContains( $french[2], $this->fetched, 'Still three French posts: G2 gives its place to the shared-slug post.' );
		$this->assertNotContains( $french[1], $this->fetched );
	}

	/**
	 * @spec HEALTH-20
	 * @group pending
	 * @group security
	 */
	public function test_a_location_header_with_markup_is_escaped_in_the_result_and_on_the_companion_page(): void {
		$posts   = $this->urls( $this->p );
		$payload = '"><script>alert(1)</script>';
		$this->serve( $posts['fr'], '', 301, array( 'location' => $payload ) );
		$this->boot_health();
		$this->assert_health_booted();

		$result = $this->run_test( 'cfpll_canonical' );
		$text   = $this->result_text( $result );

		$this->assertSame( 'recommended', $result['status'] ?? null, 'Control: the redirect gives an issue. ' . $text );
		$this->assertStringContainsString( $posts['fr'], $text, 'Control: the issue names the page.' );
		$raw = (string) ( $result['description'] ?? '' ) . (string) ( $result['actions'] ?? '' ) . (string) ( $result['label'] ?? '' );
		$this->assertStringNotContainsString( '<script>alert(1)</script>', $raw );
		$this->assertStringNotContainsString( '"><script', $raw );

		$this->login();
		$html = $this->render_modules_tab();
		$this->assertStringContainsString( esc_url( $posts['fr'] ), $html, 'Control: the Companion page lists the stored issue.' );
		$this->assertStringNotContainsString( '<script>alert(1)</script>', $html );
		$this->assertStringNotContainsString( '"><script', $html );
	}

	/**
	 * Gives a group a fixed modified date.
	 *
	 * @param array<string, int> $group Post ids by language.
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
