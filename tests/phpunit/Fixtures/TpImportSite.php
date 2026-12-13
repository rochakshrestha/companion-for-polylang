<?php
/**
 * The TP-IMPORT fixture of docs/specs/tp-import.md, for the PHPUnit tests of its run-time parts.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Fixtures;

use CompanionForPolylang\Options;
use CompanionForPolylang\Plugin;

/**
 * The SLUG fixture site (SlugSite) with en as the default language without a prefix, fr and ne,
 * plus what a completed import leaves behind: the French product `chaise` marked as imported
 * (`_cfpll_tpi_run`) with a TranslatePress slug it could not keep (`_cfpll_tpi_legacy_slug`, over
 * WordPress's 200-byte `post_name` limit), a French product whose slug is WordPress's 200-byte cut
 * of that legacy slug, a French page `blog`, and `cfpll_tpi_pagination` (fr: `pagina`).
 *
 * Only what the import writes is seeded here. The import itself runs as a WP-CLI child process
 * against committed data, which a WP_UnitTestCase transaction cannot provide, so its criteria are
 * tested in tests/e2e/tp-import.spec.ts.
 *
 * The module is looked up by its id `tpi`, never by class, so these tests fix only the public
 * contract.
 */
trait TpImportSite {

	use SlugSite;

	/**
	 * Fixture ids beyond SlugSite's: `cut` (the post holding the 200-byte cut slug), `blog` (French page).
	 *
	 * @var array<string, int>
	 */
	protected array $tpi_ids = array();

	/**
	 * Builds the fixture. No module is booted yet; see tpi_boot().
	 */
	protected function tpi_set_up(): void {
		$this->slug_set_up( true );
		add_filter( 'wp_redirect_status', array( $this, 'tpi_redirect' ), 10, 2 );

		$this->set_slug_share( true );

		$chaise = $this->slug_ids['chaise'];
		update_post_meta( $chaise, '_cfpll_tpi_run', '1' );
		update_post_meta( $chaise, '_cfpll_tpi_legacy_slug', self::tpi_legacy_slug() );

		$cut = self::factory()->post->create(
			array(
				'post_type'   => 'product',
				'post_title'  => 'Cut',
				'post_status' => 'publish',
			)
		);
		pll_set_post_language( $cut, 'fr' );
		// Written directly: wp_insert_post() would make it unique against nothing, but this keeps the exact bytes.
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_name' => self::tpi_cut_slug() ), array( 'ID' => $cut ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_post_cache( $cut );
		$this->tpi_ids['cut'] = $cut;

		$blog = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'blog',
				'post_title'  => 'Blog',
				'post_status' => 'publish',
			)
		);
		pll_set_post_language( $blog, 'fr' );
		$this->tpi_ids['blog'] = $blog;

		update_option( 'cfpll_tpi_pagination', array( 'fr' => 'pagina' ) );

		// Baseline: the fixture holds what the criteria start from.
		$this->assertSame( self::tpi_cut_slug(), get_post_field( 'post_name', $cut ), 'fixture: the cut post has the 200-byte cut slug' );
		$this->assertGreaterThan( 200, strlen( self::tpi_legacy_slug() ), 'fixture: the legacy slug is over 200 bytes' );
		$this->assertSame( 200, strlen( self::tpi_cut_slug() ), 'fixture: the cut slug is 200 bytes' );
	}

	/**
	 * Undoes the fixture.
	 */
	protected function tpi_tear_down(): void {
		remove_filter( 'wp_redirect_status', array( $this, 'tpi_redirect' ), 10 );
		$this->slug_tear_down();
	}

	/**
	 * The TranslatePress slug the French `chaise` could not keep: lowercased and URL-encoded as
	 * TranslatePress stores it, 203 bytes.
	 */
	protected static function tpi_legacy_slug(): string {
		return strtolower( rawurlencode( str_repeat( 'é', 30 ) ) ) . '-chaise-longue-en-laine';
	}

	/**
	 * WordPress's 200-byte cut of the legacy slug, the way sanitize_title() cuts a requested slug.
	 */
	protected static function tpi_cut_slug(): string {
		return substr( self::tpi_legacy_slug(), 0, 200 );
	}

	/**
	 * Turns SLUG's `share_slugs` on or off.
	 *
	 * @param bool $on Whether slugs are shared.
	 */
	protected function set_slug_share( bool $on ): void {
		$stored = get_option( Options::OPTION_NAME );
		$stored = is_array( $stored ) ? $stored : array();
		$slug   = isset( $stored['slug'] ) && is_array( $stored['slug'] ) ? $stored['slug'] : $this->slug_default_settings();

		$slug['share_slugs'] = $on;
		$stored['slug']      = $slug;
		update_option( Options::OPTION_NAME, $stored );
	}

	/**
	 * Stores the module switches (SLUG stays on) and the TP-IMPORT settings, then boots a fresh
	 * plugin instance.
	 *
	 * @param bool                $on       Whether the TP-IMPORT module is switched on.
	 * @param array<string, bool> $settings TP-IMPORT settings to store (`cfpll_settings[tpi]`).
	 */
	protected function tpi_boot( bool $on = true, array $settings = array() ): Plugin {
		$stored = get_option( Options::OPTION_NAME );
		$stored = is_array( $stored ) ? $stored : array();

		$stored['modules']         = isset( $stored['modules'] ) && is_array( $stored['modules'] ) ? $stored['modules'] : array();
		$stored['modules']['tpi']  = $on;
		$stored['modules']['slug'] = true;
		$stored['tpi']             = array_merge(
			array(
				'literal_seo'      => true,
				'legacy_redirects' => true,
				'hreflang_regions' => false,
			),
			$settings
		);
		update_option( Options::OPTION_NAME, $stored );

		$plugin = new Plugin();
		$plugin->boot();
		$this->assertArrayHasKey( 'tpi', $plugin->registry()->all(), 'the TP-IMPORT module is registered with id "tpi"' );
		if ( $on ) {
			$this->assertContains( 'tpi', $plugin->registry()->booted(), 'the TP-IMPORT module boots when switched on' );
		} else {
			$this->assertNotContains( 'tpi', $plugin->registry()->booted(), 'the TP-IMPORT module does not boot when switched off' );
		}
		return $plugin;
	}

	/**
	 * Requests a URL in the test request and returns the redirect it answers with, or null.
	 *
	 * @param string $url Absolute URL.
	 */
	protected function tpi_request( string $url ): ?TpImportRedirect {
		try {
			$this->go_to( $url );
		} catch ( TpImportRedirect $redirect ) {
			return $redirect;
		}
		return null;
	}

	/**
	 * `wp_redirect_status` callback: throws instead of letting the handler send headers and exit.
	 *
	 * @param int    $status   HTTP status.
	 * @param string $location Redirect location.
	 * @throws TpImportRedirect Always.
	 */
	public function tpi_redirect( $status, $location ): int {
		throw new TpImportRedirect( (string) $location, (int) $status ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test-only, never printed.
	}

	/**
	 * Queries a callback runs, each with whether Companion code outside the tests is on its call stack.
	 * A redirect thrown by the callback ends the recording.
	 *
	 * @param callable $run Callback.
	 * @return array<int, array{sql: string, ours: bool}>
	 */
	protected function tpi_queries( callable $run ): array {
		$queries  = array();
		$recorder = static function ( $query ) use ( &$queries ) {
			$frames = array_map( 'strval', (array) wp_debug_backtrace_summary( null, 0, false ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_wp_debug_backtrace_summary -- attributes each query to its caller.
			$ours   = false;
			foreach ( $frames as $frame ) {
				if ( str_starts_with( $frame, 'CompanionForPolylang\\' ) && ! str_starts_with( $frame, 'CompanionForPolylang\\Tests\\' ) ) {
					$ours = true;
				}
			}
			$queries[] = array(
				'sql'  => (string) $query,
				'ours' => $ours,
			);
			return $query;
		};
		add_filter( 'query', $recorder, PHP_INT_MAX );
		try {
			$run();
		} finally {
			remove_filter( 'query', $recorder, PHP_INT_MAX );
		}
		return $queries;
	}

	/**
	 * Queries from Companion code, numbers replaced by N.
	 *
	 * @param array<int, array{sql: string, ours: bool}> $queries Recorded queries.
	 * @return string[]
	 */
	protected static function tpi_from_companion( array $queries ): array {
		$out = array();
		foreach ( $queries as $q ) {
			if ( $q['ours'] ) {
				$out[] = (string) preg_replace( '/\d+/', 'N', $q['sql'] );
			}
		}
		return $out;
	}

	/**
	 * Names of the hooks that hold a callback from Companion code outside the tests.
	 *
	 * @return string[]
	 */
	protected static function tpi_companion_hooks(): array {
		global $wp_filter;
		$hooks = array();
		foreach ( $wp_filter as $hook => $wp_hook ) {
			foreach ( $wp_hook->callbacks as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];
					if ( is_array( $function ) && is_object( $function[0] ) ) {
						$class = get_class( $function[0] );
					} elseif ( is_array( $function ) ) {
						$class = (string) $function[0];
					} elseif ( $function instanceof \Closure ) {
						$scope = ( new \ReflectionFunction( $function ) )->getClosureScopeClass();
						$class = $scope ? $scope->getName() : '';
					} else {
						$class = is_string( $function ) ? $function : '';
					}
					if ( str_starts_with( $class, 'CompanionForPolylang\\' ) && ! str_starts_with( $class, 'CompanionForPolylang\\Tests\\' ) ) {
						$hooks[ (string) $hook ] = true;
					}
				}
			}
		}
		$hooks = array_keys( $hooks );
		sort( $hooks );
		return $hooks;
	}

	/**
	 * Runs a callback and puts every hook back as it was before, so two boots in one test do not add up.
	 *
	 * @param callable $run Callback.
	 * @return mixed What the callback returns.
	 */
	protected static function tpi_with_hooks_restored( callable $run ) {
		global $wp_filter, $wp_actions, $wp_filters;
		$saved_filter  = array();
		$saved_actions = $wp_actions;
		$saved_filters = $wp_filters;
		foreach ( $wp_filter as $hook => $wp_hook ) {
			$saved_filter[ $hook ] = clone $wp_hook;
		}
		try {
			return $run();
		} finally {
			$wp_filter  = $saved_filter; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restores the test's own hooks.
			$wp_actions = $saved_actions; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$wp_filters = $saved_filters; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
	}
}
