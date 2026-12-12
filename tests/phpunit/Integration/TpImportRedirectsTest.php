<?php
/**
 * Tests the 301s for TranslatePress addresses Polylang cannot keep (docs/specs/tp-import.md,
 * TPI-12 and TPI-13).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Tests\Fixtures\TpImportSite;
use WP_UnitTestCase;

/**
 * The import's data is seeded as a completed run leaves it (see TpImportSite); only the request
 * handling is tested here.
 */
class TpImportRedirectsTest extends WP_UnitTestCase {

	use TpImportSite;

	/**
	 * Builds the fixture.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->tpi_set_up();
	}

	/**
	 * Restores Polylang.
	 */
	public function tear_down(): void {
		$this->tpi_tear_down();
		parent::tear_down();
	}

	/**
	 * The old TranslatePress address of a slug over 200 bytes answers 301 to the post's permalink,
	 * never the post whose slug is WordPress's 200-byte cut of it.
	 *
	 * @spec TPI-12
	 * @group pending
	 * @group seo
	 */
	public function test_a_legacy_slug_over_200_bytes_answers_301_to_the_permalink(): void {
		$this->tpi_boot();
		$permalink = (string) get_permalink( $this->slug_ids['chaise'] );
		$this->assertSame( home_url( '/fr/produits/chaise/' ), $permalink, 'Control: the French product keeps the source slug.' );

		$redirect = $this->tpi_request( home_url( '/fr/produits/' . self::tpi_legacy_slug() . '/' ) );

		$this->assertNotNull( $redirect, 'The legacy address redirects.' );
		$this->assertSame( 301, $redirect->status );
		$this->assertSame( $permalink, $redirect->location );
		$this->assertNotSame( (string) get_permalink( $this->tpi_ids['cut'] ), $redirect->location, 'Never the post with the cut slug.' );
	}

	/**
	 * The check runs on `parse_request`, before the query: the old address never reaches the main
	 * query, which would find the post with the cut slug.
	 *
	 * @spec TPI-12
	 * @group pending
	 * @group seo
	 */
	public function test_the_legacy_check_runs_before_the_main_query(): void {
		$this->tpi_boot();
		$queried = array();
		add_action(
			'pre_get_posts',
			static function ( $query ) use ( &$queried ) {
				if ( $query->is_main_query() ) {
					$queried[] = (string) $query->get( 'name' );
				}
			}
		);

		$redirect = $this->tpi_request( home_url( '/fr/produits/' . self::tpi_legacy_slug() . '/' ) );

		$this->assertNotNull( $redirect, 'Control: the legacy address redirects.' );
		$this->assertSame( array(), $queried, 'The main query never ran for the legacy address.' );
	}

	/**
	 * A request whose last path segment is 200 encoded bytes or fewer adds no database query.
	 *
	 * @spec TPI-12
	 * @group pending
	 * @group seo
	 */
	public function test_a_short_last_segment_adds_no_query(): void {
		$requests = function () {
			$this->assertNull( $this->tpi_request( home_url( '/fr/produits/' . self::tpi_cut_slug() . '/' ) ), 'A 200-byte segment is not redirected.' );
			$this->assertNull( $this->tpi_request( home_url( '/fr/produits/chaise/' ) ), 'A normal address is not redirected.' );
		};

		list( $off, $on ) = $this->companion_queries_off_and_on( $requests );

		$this->assertNotNull( $this->tpi_request( home_url( '/fr/produits/' . self::tpi_legacy_slug() . '/' ) ), 'Control: the legacy address redirects.' );
		$this->assertSame( $off, $on, 'Queries from Companion for addresses of 200 bytes or fewer, module off vs on.' );
	}

	/**
	 * TranslatePress's translated pagination word answers 301 to Polylang's, with the query
	 * string kept.
	 *
	 * @spec TPI-13
	 * @group pending
	 * @group seo
	 */
	public function test_the_translated_pagination_word_answers_301(): void {
		$this->tpi_boot();

		$redirect = $this->tpi_request( home_url( '/fr/blog/pagina/2/?x=1' ) );

		$this->assertNotNull( $redirect, 'The TranslatePress pagination address redirects.' );
		$this->assertSame( 301, $redirect->status );
		$this->assertSame( home_url( '/fr/blog/page/2/?x=1' ), $redirect->location );
	}

	/**
	 * A slug that only starts with the word, and English addresses, are untouched; the check adds
	 * no database query.
	 *
	 * @spec TPI-13
	 * @group pending
	 * @group seo
	 */
	public function test_the_pagination_check_leaves_other_addresses_and_adds_no_query(): void {
		$requests = function () {
			$this->assertNull( $this->tpi_request( home_url( '/fr/pagina-x/' ) ), '/fr/pagina-x/ is untouched.' );
			$this->assertNull( $this->tpi_request( home_url( '/blog/pagina/2/' ) ), 'An English address is untouched.' );
		};

		list( $off, $on ) = $this->companion_queries_off_and_on( $requests );

		$queries = $this->tpi_queries(
			function () {
				$this->assertNotNull( $this->tpi_request( home_url( '/fr/blog/pagina/2/?x=1' ) ), 'Control: the pagination address redirects.' );
			}
		);
		$this->assertSame( $off, $on, 'Queries from Companion for untouched addresses, module off vs on.' );
		$this->assertSame( array(), self::tpi_from_companion( $queries ), 'Queries from Companion before the pagination redirect.' );
	}

	/**
	 * Companion's queries for the same requests with the module off and then on (after a warm-up
	 * run, so both see the same caches). The module stays booted afterwards.
	 *
	 * @param callable $requests Requests to make.
	 * @return array{0: string[], 1: string[]}
	 */
	private function companion_queries_off_and_on( callable $requests ): array {
		$off = self::tpi_with_hooks_restored(
			function () use ( $requests ) {
				$this->tpi_boot( false );
				$requests();
				return self::tpi_from_companion( $this->tpi_queries( $requests ) );
			}
		);
		$this->tpi_boot();
		$requests();
		$on = self::tpi_from_companion( $this->tpi_queries( $requests ) );
		return array( $off, $on );
	}
}
