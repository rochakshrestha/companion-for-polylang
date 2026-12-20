<?php
/**
 * Multilingual health check module (docs/specs/health.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Health;

use CompanionForPolylang\Admin\Settings;
use CompanionForPolylang\Modules\EnabledByDefault;
use CompanionForPolylang\Options;
use CompanionForPolylang\Polylang\Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * Two Site Health tests that fetch a sample of the site's own pages and report hreflang, canonical and
 * language problems, the last result in the Info tab, and a panel with a "Check now" button on the Modules tab.
 *
 * Registering only adds hooks: no query and no HTTP request happen until a hook below runs.
 */
final class HealthModule implements EnabledByDefault {

	public const ID            = 'health';
	public const REST_NS       = 'cfpll/v1';
	public const CAPABILITY    = 'view_site_health_checks';
	public const ACTION        = 'cfpll_health_check';
	public const AUDIT_ACTION  = 'cfpll_seo_audit';
	public const SEO_PAGE_SLUG = 'cfpll-seo-audit';

	/**
	 * Polylang adapter, for the audit screen configuration summary.
	 *
	 * @var Adapter|null
	 */
	private ?Adapter $polylang = null;

	/**
	 * Module id.
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * Title.
	 */
	public function title(): string {
		return __( 'Multilingual health check', 'companion-for-polylang' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Adds two tests to Tools → Site Health that fetch a sample of your pages and report hreflang, canonical and page-language problems. It only reads your pages.', 'companion-for-polylang' );
	}

	/**
	 * Polylang Pro has no such check, and HEALTH only reads.
	 */
	public function overlaps_pro(): bool {
		return false;
	}

	/**
	 * Adds the hooks.
	 *
	 * @param Adapter $polylang Polylang adapter, used by the audit configuration summary.
	 */
	public function register( Adapter $polylang ): void {
		$this->polylang = $polylang;
		add_filter( 'site_status_tests', array( $this, 'add_tests' ) );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'debug_information', array( $this, 'add_info' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'check_now' ) );
		add_action( 'admin_post_' . self::AUDIT_ACTION, array( $this, 'run_audit' ) );
		add_action( 'delete_transient_' . Audit::TRANSIENT, array( Audit::class, 'forget' ) );
		add_action( 'admin_menu', array( $this, 'add_page' ), 30 );
		add_action( 'cfpll_settings_modules_tab', array( $this, 'render_panel' ) );
	}

	/**
	 * Adds the two async tests when at least two languages exist.
	 *
	 * @param mixed $tests Site Health tests.
	 * @return mixed
	 */
	public function add_tests( $tests ) {
		if ( ! is_array( $tests ) || ! $this->switched_on() || count( (array) pll_languages_list() ) < 2 ) {
			return $tests;
		}
		$tests['async'] = isset( $tests['async'] ) && is_array( $tests['async'] ) ? $tests['async'] : array();
		foreach ( Report::tests() as $test ) {
			$tests['async'][ $test ] = array(
				'label'             => Report::title( $test ),
				'test'              => rest_url( self::REST_NS . '/site-health/' . $test ),
				'has_rest'          => true,
				'async_direct_test' => Report::HREFLANG === $test ? array( $this, 'run_hreflang' ) : array( $this, 'run_canonical' ),
			);
		}
		return $tests;
	}

	/**
	 * Registers `GET cfpll/v1/site-health/<test>`.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::REST_NS,
			'/site-health/(?P<test>' . implode( '|', Report::tests() ) . ')',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'rest_run' ),
				'permission_callback' => static fn(): bool => current_user_can( self::CAPABILITY ),
			)
		);
	}

	/**
	 * REST callback: runs one test.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	public function rest_run( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response( $this->run( (string) $request->get_param( 'test' ) ) );
	}

	/**
	 * `async_direct_test` of `cfpll_hreflang`.
	 *
	 * @return array<string, mixed>
	 */
	public function run_hreflang(): array {
		return $this->run( Report::HREFLANG );
	}

	/**
	 * `async_direct_test` of `cfpll_canonical`.
	 *
	 * @return array<string, mixed>
	 */
	public function run_canonical(): array {
		return $this->run( Report::CANONICAL );
	}

	/**
	 * Runs one test: a scan, then its result, which is stored.
	 *
	 * @param string $test Test name.
	 * @return array<string, mixed>
	 */
	private function run( string $test ): array {
		$result = Report::result( $test, ( new Scanner() )->scan() );
		Report::store( $result );
		return Report::for_site_health( $result );
	}

	/**
	 * Adds the Info tab section.
	 *
	 * @param mixed $info Debug information.
	 * @return mixed
	 */
	public function add_info( $info ) {
		if ( ! is_array( $info ) || ! $this->switched_on() ) {
			return $info;
		}
		$info['cfpll_health'] = Report::info();
		return $info;
	}

	/**
	 * `admin-post.php` handler of "Check now": runs both tests on one scan and goes back to the Companion page.
	 */
	public function check_now(): void {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( self::CAPABILITY ) || ! $this->switched_on() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to run the multilingual check.', 'companion-for-polylang' ), '', array( 'response' => 403 ) );
		}

		$scan = ( new Scanner() )->scan();
		Audit::store( Audit::build( $scan ) );
		foreach ( Report::tests() as $test ) {
			Report::store( Report::result( $test, $scan ) );
		}

		wp_safe_redirect( add_query_arg( 'cfpll_health', 'done', admin_url( 'admin.php?page=' . Settings::PAGE_SLUG ) ) . '#cfpll-health' );
		exit;
	}

	/**
	 * Adds the Languages → SEO audit screen.
	 */
	public function add_page(): void {
		if ( ! $this->switched_on() ) {
			return;
		}
		add_submenu_page(
			Settings::PARENT_SLUG,
			__( 'SEO audit', 'companion-for-polylang' ),
			__( 'SEO audit', 'companion-for-polylang' ),
			'manage_options',
			self::SEO_PAGE_SLUG,
			array( $this, 'render_audit_page' )
		);
	}

	/**
	 * Renders the SEO audit screen.
	 */
	public function render_audit_page(): void {
		if ( ! $this->switched_on() || ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'companion-for-polylang' ), '', array( 'response' => 403 ) );
		}
		Audit::render( $this->polylang ?? new Adapter() );
	}

	/**
	 * `admin-post.php` handler of “Run SEO audit”: one scan, stores the audit and both HEALTH results.
	 */
	public function run_audit(): void {
		check_admin_referer( self::AUDIT_ACTION );
		if ( ! $this->switched_on() || ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to run the SEO audit.', 'companion-for-polylang' ), '', array( 'response' => 403 ) );
		}
		$saved = false;
		if ( count( (array) pll_languages_list() ) >= 2 ) {
			$scan = ( new Scanner() )->scan();
			Audit::store( Audit::build( $scan ) );
			foreach ( Report::tests() as $test ) {
				Report::store( Report::result( $test, $scan ) );
			}
			$saved = null !== Audit::stored();
		}
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'      => self::SEO_PAGE_SLUG,
					'cfpll_seo' => $saved ? 'done' : 'failed',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * The panel on the Modules tab, for users who can view Site Health checks.
	 */
	public function render_panel(): void {
		if ( ! $this->switched_on() || ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$finished = isset( $_GET['cfpll_health'] ) && 'done' === sanitize_key( wp_unslash( $_GET['cfpll_health'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only notice selection, compared to a constant.
		Report::panel( $finished );
	}

	/**
	 * Whether the switch is still on when a hook runs: a stored `false` turns the module off even after it
	 * booted in this request (the default is on, see EnabledByDefault).
	 */
	private function switched_on(): bool {
		$modules = Options::get()['modules'];
		return ! array_key_exists( self::ID, $modules ) || $modules[ self::ID ];
	}
}
