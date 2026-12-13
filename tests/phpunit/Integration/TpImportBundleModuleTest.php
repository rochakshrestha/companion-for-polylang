<?php
/**
 * Tests of the `tpi_bundle` module's registration and cost (docs/specs/tp-import-bundle.md, TPI-31 and
 * TPI-32). What the bundle screen does is tested in tests/e2e/tp-import-bundle.spec.ts.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Options;
use CompanionForPolylang\Plugin;
use CompanionForPolylang\Tests\Fixtures\TpImportSite;
use WP_UnitTestCase;

/**
 * The module is reached through the registry id `tpi_bundle` and WordPress hooks, never by class. Every test
 * first asserts the module is registered, which it is not before the code exists.
 */
class TpImportBundleModuleTest extends WP_UnitTestCase {

	use TpImportSite;

	/**
	 * Hooks of the bundle screen (spec, "Polylang hooks and functions used").
	 */
	private const SCREEN_HOOKS = array( 'admin_menu', 'admin_post_cfpll_tpi_bundle', 'wp_ajax_cfpll_tpi_bundle' );

	/**
	 * Builds the TP-IMPORT fixture.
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
	 * Stores the switches of `tpi` and `tpi_bundle` (SLUG on), then boots a fresh plugin.
	 *
	 * @param bool|null $bundle The stored `tpi_bundle` switch; null stores no key.
	 * @param bool      $tpi    The `tpi` switch.
	 */
	private function boot_bundle( ?bool $bundle, bool $tpi = true ): Plugin {
		$stored            = get_option( Options::OPTION_NAME );
		$stored            = is_array( $stored ) ? $stored : array();
		$stored['modules'] = array(
			'tpi'  => $tpi,
			'slug' => true,
		);
		if ( null !== $bundle ) {
			$stored['modules']['tpi_bundle'] = $bundle;
		}
		update_option( Options::OPTION_NAME, $stored );

		$plugin = new Plugin();
		$plugin->boot();
		$this->assertArrayHasKey( 'tpi_bundle', $plugin->registry()->all(), 'No module with id "tpi_bundle" is registered.' );
		return $plugin;
	}

	/**
	 * Number of callbacks from Companion code (outside the tests) on each screen hook.
	 *
	 * @return array<string, int>
	 */
	private static function screen_callbacks(): array {
		global $wp_filter;
		$out = array();
		foreach ( self::SCREEN_HOOKS as $hook ) {
			$out[ $hook ] = 0;
			if ( ! isset( $wp_filter[ $hook ] ) ) {
				continue;
			}
			foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];
					$class    = '';
					if ( is_array( $function ) ) {
						$class = is_object( $function[0] ) ? get_class( $function[0] ) : (string) $function[0];
					} elseif ( $function instanceof \Closure ) {
						$scope = ( new \ReflectionFunction( $function ) )->getClosureScopeClass();
						$class = $scope ? $scope->getName() : '';
					} elseif ( is_string( $function ) ) {
						$class = $function;
					}
					if ( str_starts_with( $class, 'CompanionForPolylang\\' ) && ! str_starts_with( $class, 'CompanionForPolylang\\Tests\\' ) ) {
						++$out[ $hook ];
					}
				}
			}
		}
		return $out;
	}

	/**
	 * Off by default: with no stored switch the module does not boot and adds no hook; switched on, it
	 * adds a callback on each screen hook.
	 *
	 * @spec TPI-31
	 * @group pending
	 * @group coexistence
	 */
	public function test_the_module_is_off_by_default_and_adds_no_hook_while_off(): void {
		$baseline = self::tpi_with_hooks_restored(
			function () {
				$plugin = $this->boot_bundle( null );
				$this->assertNotContains( 'tpi_bundle', $plugin->registry()->booted(), 'Off by default: no stored switch, no boot.' );
				return array( self::tpi_companion_hooks(), self::screen_callbacks() );
			}
		);

		$off = self::tpi_with_hooks_restored(
			function () {
				$plugin = $this->boot_bundle( false );
				$this->assertNotContains( 'tpi_bundle', $plugin->registry()->booted() );
				return array( self::tpi_companion_hooks(), self::screen_callbacks() );
			}
		);
		$this->assertSame( $baseline, $off, 'Switched off, the module adds no hook.' );

		$on = self::tpi_with_hooks_restored(
			function () {
				$plugin = $this->boot_bundle( true );
				$this->assertContains( 'tpi_bundle', $plugin->registry()->booted(), 'Control: switched on, it boots.' );
				return self::screen_callbacks();
			}
		);
		foreach ( self::SCREEN_HOOKS as $hook ) {
			$this->assertGreaterThan( $off[1][ $hook ], $on[ $hook ], 'Control: switched on, the module hooks ' . $hook . '.' );
		}
	}

	/**
	 * TPI-21 stays true for the `tpi` module: the only web entry points that start an import are `tpi_bundle`'s.
	 *
	 * @spec TPI-31
	 * @group pending
	 * @group coexistence
	 */
	public function test_the_tpi_module_alone_still_adds_no_web_entry_point(): void {
		$without_bundle = self::tpi_with_hooks_restored(
			function () {
				$this->boot_bundle( false );
				return self::screen_callbacks();
			}
		);
		$this->assertSame( 0, $without_bundle['admin_post_cfpll_tpi_bundle'], 'With tpi on and tpi_bundle off, no admin-post handler.' );
		$this->assertSame( 0, $without_bundle['wp_ajax_cfpll_tpi_bundle'], 'With tpi on and tpi_bundle off, no AJAX handler.' );

		$with_bundle = self::tpi_with_hooks_restored(
			function () {
				$this->boot_bundle( true );
				return self::screen_callbacks();
			}
		);
		$this->assertGreaterThan( 0, $with_bundle['wp_ajax_cfpll_tpi_bundle'], 'Control: tpi_bundle adds its AJAX handler.' );
	}

	/**
	 * Given POLYLANG_PRO, the module still boots, as `tpi` does (TPI-23).
	 *
	 * @spec TPI-31
	 * @group pending
	 * @group coexistence
	 */
	public function test_the_module_does_not_overlap_polylang_pro(): void {
		$plugin = $this->boot_bundle( true );
		$this->assertFalse( $plugin->registry()->all()['tpi_bundle']->overlaps_pro(), 'The module keeps working with POLYLANG_PRO defined.' );
	}

	/**
	 * A front-end request and an admin request for another screen run no query from the module: the same
	 * Companion queries with the module on as with it off.
	 *
	 * @spec TPI-32
	 * @group pending
	 * @group performance
	 */
	public function test_other_requests_run_no_query_from_the_module(): void {
		$requests = array(
			'front end'       => function () {
				$this->go_to( home_url( '/' ) );
			},
			'admin dashboard' => function () {
				set_current_screen( 'dashboard' );
				do_action( 'admin_menu' );
				do_action( 'admin_enqueue_scripts', 'index.php' );
			},
		);
		foreach ( $requests as $name => $request ) {
			$off = self::tpi_with_hooks_restored(
				function () use ( $request ) {
					$this->boot_bundle( false );
					return self::tpi_from_companion( $this->tpi_queries( $request ) );
				}
			);
			$on  = self::tpi_with_hooks_restored(
				function () use ( $request ) {
					$plugin = $this->boot_bundle( true );
					$this->assertContains( 'tpi_bundle', $plugin->registry()->booted(), 'Control: the module boots.' );
					return self::tpi_from_companion( $this->tpi_queries( $request ) );
				}
			);
			$this->assertSame( $off, $on, $name . ': the module adds no query.' );
		}
		set_current_screen( 'front' );
	}
}
