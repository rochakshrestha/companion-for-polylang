<?php
/**
 * Tests what the TP-IMPORT module registers, and what it costs, on ordinary requests
 * (docs/specs/tp-import.md, TPI-21, TPI-23 and TPI-24).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Dependency;
use CompanionForPolylang\Plugin;
use CompanionForPolylang\Tests\Fixtures\TpImportSite;
use WP_UnitTestCase;

/**
 * The fixture holds imported content (see TpImportSite). The direct-request part of TPI-21 and the
 * import under Polylang Pro (TPI-23) run against the e2e site, in tests/e2e/tp-import.spec.ts.
 */
class TpImportGuardsTest extends WP_UnitTestCase {

	use TpImportSite;

	/**
	 * Hooks through which a request could start an import: AJAX, admin-post handlers, admin menus
	 * (a screen with a form) and REST.
	 */
	private const ENTRY_HOOKS = '/^(wp_ajax_|wp_ajax_nopriv_|admin_post_|admin_post_nopriv_|admin_menu$|network_admin_menu$|rest_api_init$)/';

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
	 * Booting the module adds no AJAX, admin-post, admin menu or REST entry point, and no REST
	 * route; it does add its front-end request handling.
	 *
	 * @spec TPI-21
	 * @group pending
	 * @group security
	 */
	public function test_the_module_registers_no_entry_point_that_starts_an_import(): void {
		$without = self::tpi_with_hooks_restored(
			function () {
				$this->tpi_boot( false );
				return self::tpi_companion_hooks();
			}
		);
		$this->tpi_boot();
		$added = array_values( array_diff( self::tpi_companion_hooks(), $without ) );

		$this->assertContains( 'parse_request', $added, 'Control: the module adds its legacy-address handling (TPI-12).' );
		$this->assertSame( array(), array_values( preg_grep( self::ENTRY_HOOKS, $added ) ), 'Entry points added by the module.' );

		do_action( 'rest_api_init', rest_get_server() );
		$routes = array_keys( rest_get_server()->get_routes() );
		$this->assertSame( array(), array_values( preg_grep( '#tp-?import|/tpi\b|translatepress#i', $routes ) ), 'REST routes of the module.' );
	}

	/**
	 * With the module off it registers no hook, even with imported content present, and the
	 * legacy address is not redirected. Control: switched on, it is.
	 *
	 * @spec TPI-23
	 * @group pending
	 * @group coexistence
	 */
	public function test_off_registers_no_hook_even_with_imported_content(): void {
		$legacy = home_url( '/fr/produits/' . self::tpi_legacy_slug() . '/' );

		$on = self::tpi_with_hooks_restored(
			function () use ( $legacy ) {
				$this->tpi_boot();
				return $this->tpi_request( $legacy );
			}
		);
		$this->assertNotNull( $on, 'Control: switched on, the legacy address redirects.' );

		$baseline = self::tpi_with_hooks_restored(
			function () {
				$stored = get_option( \CompanionForPolylang\Options::OPTION_NAME );
				$stored = is_array( $stored ) ? $stored : array();
				unset( $stored['tpi'] );
				$stored['modules'] = array( 'slug' => true );
				update_option( \CompanionForPolylang\Options::OPTION_NAME, $stored );
				( new Plugin() )->boot();
				return self::tpi_companion_hooks();
			}
		);

		$this->tpi_boot( false );
		$this->assertSame( $baseline, self::tpi_companion_hooks(), 'Companion hooks with the module off vs without its settings.' );
		$this->assertNull( $this->tpi_request( $legacy ), 'Off: the legacy address is not redirected.' );
	}

	/**
	 * With `POLYLANG_PRO` defined the module still boots (the import still runs), while SLUG,
	 * which overlaps Pro, does not.
	 *
	 * @spec TPI-23
	 * @group pending
	 * @group coexistence
	 */
	public function test_with_pro_the_module_boots_and_slug_does_not(): void {
		$plugin = new Plugin();
		$this->assertArrayHasKey( 'tpi', $plugin->registry()->all(), 'the TP-IMPORT module is registered with id "tpi"' );

		$booted = $plugin->registry()->boot(
			array(
				'tpi'  => true,
				'slug' => true,
			),
			Dependency::PRO_ACTIVE,
			$plugin->adapter()
		);

		$this->assertContains( 'tpi', $booted );
		$this->assertNotContains( 'slug', $booted );
		$this->assertFalse( $plugin->registry()->all()['tpi']->overlaps_pro() );
	}

	/**
	 * A request for an English page, or for a French page that was not imported, adds no
	 * database query and loads no TranslatePress code.
	 *
	 * @spec TPI-24
	 * @group pending
	 * @group performance
	 */
	public function test_ordinary_requests_add_no_query_and_load_no_translatepress_code(): void {
		$requests = function () {
			$this->assertNull( $this->tpi_request( home_url( '/products/chair/' ) ), 'English product' );
			$this->assertNull( $this->tpi_request( home_url( '/fr/produits/' . get_post_field( 'post_name', $this->tpi_ids['cut'] ) . '/' ) ), 'French product, not imported' );
		};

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

		$this->assertNotNull( $this->tpi_request( home_url( '/fr/produits/' . self::tpi_legacy_slug() . '/' ) ), 'Control: the module handles requests.' );
		$this->assertSame( $off, $on, 'Queries from Companion, module off vs on.' );
		$this->assertFalse( class_exists( 'TRP_Translation_Render', false ), 'TranslatePress classes loaded.' );
		$this->assertSame(
			array(),
			array_values( preg_grep( '#/plugins/translatepress-multilingual/#', get_included_files() ) ),
			'TranslatePress files loaded.'
		);
	}
}
