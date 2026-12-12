<?php
/**
 * Tests the cost of the ACF module (docs/specs/acf.md, ACF-12).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Tests\Fixtures\AcfSite;
use WP_UnitTestCase;

/**
 * Queries are attributed to Companion when a frame of `CompanionForPolylang\` outside the tests is on
 * their call stack, as in SYNC-10. Every other module is off, so only the ACF module's queries count.
 */
class AcfPerformanceTest extends WP_UnitTestCase {

	use AcfSite;

	/**
	 * Languages, Polylang's sync objects, an administrator, the field group and the fixture objects.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_acf_site();
		$this->login();
		$this->register_field_group();
		$this->make_objects();
	}

	/**
	 * Restores Polylang.
	 */
	public function tear_down(): void {
		$this->tear_down_acf_site();
		parent::tear_down();
	}

	/**
	 * Neither a front-end request nor an admin request that copies no meta and duplicates no content
	 * runs a query from the module.
	 *
	 * @spec ACF-12
	 * @group performance
	 * @group scf
	 * @group pending
	 */
	public function test_requests_that_copy_nothing_run_no_query_from_the_module(): void {
		$s = $this->make_source();
		$this->boot_acf( true, self::others_off() );
		$this->assert_acf_booted();

		$front = $this->attributed_queries(
			function () use ( $s ) {
				$this->go_to( (string) get_permalink( $s ) );
				while ( have_posts() ) {
					the_post();
					apply_filters( 'the_content', get_the_content() );
					get_field( 'hero', $s );
					get_field( 'blocks', $s );
				}
				wp_reset_postdata();
			}
		);
		$admin = $this->attributed_queries(
			static function () use ( $s ) {
				set_current_screen( 'edit-post' );
				ob_start();
				do_action( 'admin_notices' );
				ob_end_clean();
				get_field( 'related', $s );
				get_the_title( $s );
			}
		);

		$this->assertNotSame( array(), $front, 'Control: the query recorder sees the front-end request.' );
		$this->assertSame( array(), $this->from_companion( $front ), 'Front-end request: queries from Companion.' );
		$this->assertSame( array(), $this->from_companion( $admin ), 'Admin request: queries from Companion.' );
	}

	/**
	 * The module's queries during one copy do not grow with the number of rows of a repeater or of a
	 * flexible content field.
	 *
	 * @spec ACF-12
	 * @group performance
	 * @group scf
	 * @group pending
	 */
	public function test_copy_cost_does_not_grow_with_rows(): void {
		$this->boot_acf( true, self::others_off() );
		$this->assert_acf_booted();
		$small = $this->make_source( 1 );
		$large = $this->make_source( 20 );
		update_field(
			'field_blocks',
			array_fill(
				0,
				20,
				array(
					'acf_fc_layout'   => 'media',
					'field_media_img' => $this->ids['A'],
				)
			),
			$large
		);
		$this->copy_to_new( $this->make_source( 1 ) ); // Warms the caches a first copy fills.

		$small_copy = array();
		$large_copy = array();
		$q_small    = $this->attributed_queries(
			function () use ( $small, &$small_copy ) {
				$small_copy[] = $this->copy_to_new( $small );
			}
		);
		$q_large    = $this->attributed_queries(
			function () use ( $large, &$large_copy ) {
				$large_copy[] = $this->copy_to_new( $large );
			}
		);

		$this->assertNotSame( array(), $q_large, 'Control: the query recorder sees the copy\'s own queries.' );
		$this->assertSame( (string) $this->ids['A_fr'], $this->stored( $large_copy[0], 'rows_19_row_img' ), 'Control: the large copy is mapped.' );
		$this->assertSame( (string) $this->ids['A_fr'], $this->stored( $large_copy[0], 'blocks_19_media_img' ), 'Control: the large flexible content is mapped.' );
		$this->assertCount( count( $this->from_companion( $q_small ) ), $this->from_companion( $q_large ), 'Module queries of a 20-row copy vs a 1-row copy.' );
	}

	/**
	 * Whether Companion code outside the tests is on the current call stack, and the stack.
	 *
	 * @return array{0: bool, 1: string}
	 */
	private static function companion_on_stack(): array {
		$frames = array_map( 'strval', (array) wp_debug_backtrace_summary( null, 0, false ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_wp_debug_backtrace_summary -- attributes each query to its caller.
		$ours   = false;
		foreach ( $frames as $frame ) {
			if ( str_starts_with( $frame, 'CompanionForPolylang\\' ) && ! str_starts_with( $frame, 'CompanionForPolylang\\Tests\\' ) ) {
				$ours = true;
			}
		}
		return array( $ours, implode( ', ', $frames ) );
	}

	/**
	 * Queries a callback runs, each with its call stack and whether Companion code is on it.
	 *
	 * @param callable $run Callback.
	 * @return array<int, array{sql: string, stack: string, ours: bool}>
	 */
	private function attributed_queries( callable $run ): array {
		$queries  = array();
		$recorder = static function ( $query ) use ( &$queries ) {
			list( $ours, $stack ) = self::companion_on_stack();
			$queries[]            = array(
				'sql'   => (string) $query,
				'stack' => $stack,
				'ours'  => $ours,
			);
			return $query;
		};
		add_filter( 'query', $recorder, PHP_INT_MAX );
		$run();
		remove_filter( 'query', $recorder, PHP_INT_MAX );
		return $queries;
	}

	/**
	 * Queries issued from Companion code, each with its stack, numbers replaced by N.
	 *
	 * @param array<int, array{sql: string, stack: string, ours: bool}> $queries Recorded queries.
	 * @return string[]
	 */
	private function from_companion( array $queries ): array {
		$out = array();
		foreach ( $queries as $q ) {
			if ( $q['ours'] ) {
				$out[] = (string) preg_replace( '/\d+/', 'N', $q['sql'] ) . ' FROM ' . $q['stack'];
			}
		}
		return $out;
	}
}
