<?php
/**
 * Test site for HEALTH (docs/specs/health.md): languages, a translated post, and pages served through `pre_http_request`.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Fixtures;

use CompanionForPolylang\Admin\Settings;
use CompanionForPolylang\Options;
use CompanionForPolylang\Plugin;
use WpOrg\Requests\Utility\CaseInsensitiveDictionary;

/**
 * HEALTH fetches pages with `wp_remote_get()`. A filter added in the test process never reaches a page served
 * by the web server, so every response here is built in the test and returned from `pre_http_request`
 * ("How fetches are tested" in the spec). URLs come from `pll_home_url()` and `get_permalink()` at runtime, so
 * nothing depends on the permalink format. A URL without a served page answers 404 and is recorded too.
 *
 * Nothing here names a class of the HEALTH module: the module is reached through the registry id `health`,
 * WordPress hooks, the REST route and the `admin-post.php` action.
 */
trait HealthSite {

	/**
	 * Locales of the test languages, by slug.
	 *
	 * @var array<string, string>
	 */
	private static array $health_locales = array(
		'en' => 'en_US',
		'fr' => 'fr_FR',
		'ne' => 'ne_NP',
	);

	/**
	 * The translated post P, by language slug.
	 *
	 * @var array<string, int>
	 */
	protected array $p = array();

	/**
	 * Served responses by URL: a response array or a WP_Error.
	 *
	 * @var array<string, array<string, mixed>|\WP_Error>
	 */
	protected array $served = array();

	/**
	 * Every URL fetched, in order.
	 *
	 * @var string[]
	 */
	protected array $fetched = array();

	/**
	 * The arguments of every fetch, in order.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	protected array $fetch_args = array();

	/**
	 * The fake clock HEALTH reads through `cfpll_health_now`, in seconds.
	 *
	 * @var float
	 */
	protected float $clock = 1000.0;

	/**
	 * Seconds each fetch takes on the fake clock.
	 *
	 * @var float
	 */
	protected float $tick = 0.0;

	/**
	 * Polylang's links object before the fixture replaced it.
	 *
	 * @var object|null
	 */
	private ?object $previous_links = null;

	/**
	 * The plugin booted by boot_health().
	 *
	 * @var Plugin|null
	 */
	protected ?Plugin $health_plugin = null;

	/**
	 * Creates the languages and the translated post P, and starts serving pages.
	 *
	 * @param string[] $langs Language slugs to create, the first being the default.
	 */
	protected function set_up_health_site( array $langs = array( 'en', 'fr', 'ne' ) ): void {
		$names = array(
			'en' => 'English',
			'fr' => 'Français',
			'ne' => 'नेपाली',
		);
		$flags = array(
			'en' => 'gb',
			'fr' => 'fr',
			'ne' => 'np',
		);
		$model = PLL()->model;
		$model->clean_languages_cache();
		foreach ( $langs as $i => $slug ) {
			if ( ! $model->get_language( $slug ) ) {
				$added = $model->add_language(
					array(
						'name'       => $names[ $slug ],
						'slug'       => $slug,
						'locale'     => self::$health_locales[ $slug ],
						'rtl'        => 0,
						'term_group' => $i,
						'flag'       => $flags[ $slug ],
					)
				);
				$this->assertNotInstanceOf( \WP_Error::class, $added, 'Fixture: could not create language ' . $slug . '.' );
			}
		}
		$model->clean_languages_cache();
		$this->assertSame( $langs, pll_languages_list( array( 'fields' => 'slug' ) ), 'Fixture: the languages are not the expected ones.' );

		// Polylang builds its links object only when languages exist at load, which they do not in PHPUnit.
		// Without it, pll_home_url() gives home_url( '/' ) for every language. The constructor takes Polylang by reference.
		$pll                  = PLL();
		$this->previous_links = $pll->links ?? null;
		$pll->links           = new \PLL_Admin_Links( $pll );

		$this->p = $this->make_group( $langs, 'P' );

		add_filter( 'pre_http_request', array( $this, 'health_serve' ), 10, 3 );
		add_filter( 'cfpll_health_now', array( $this, 'health_now' ) );
		add_filter( 'wp_redirect', array( $this, 'health_redirect' ) );

		$this->serve_default_pages();
	}

	/**
	 * Stops serving pages and forgets the REST server, so the next test builds its routes again.
	 */
	protected function tear_down_health_site(): void {
		remove_filter( 'pre_http_request', array( $this, 'health_serve' ), 10 );
		remove_filter( 'cfpll_health_now', array( $this, 'health_now' ) );
		remove_filter( 'wp_redirect', array( $this, 'health_redirect' ) );
		PLL()->links               = $this->previous_links;
		PLL()->model->clean_languages_cache(); // The languages go with the test's transaction; the next fixture must not see them cached.
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- forgets the test's REST server.
		unset( $_POST['action'], $_REQUEST['action'], $_REQUEST['_wpnonce'], $_POST['_wpnonce'], $_GET['tab'] ); // phpcs:ignore WordPress.Security.NonceVerification -- restores the simulated request.
	}

	/**
	 * A group of published posts, one per language, linked as translations.
	 *
	 * @param string[] $langs Language slugs.
	 * @param string   $title Title stem.
	 * @return array<string, int> Post ids by language.
	 */
	protected function make_group( array $langs, string $title ): array {
		$group = array();
		foreach ( $langs as $slug ) {
			$id = self::factory()->post->create(
				array(
					'post_title'  => $title . ' ' . $slug,
					'post_status' => 'publish',
				)
			);
			pll_set_post_language( $id, $slug );
			$group[ $slug ] = $id;
		}
		if ( count( $group ) > 1 ) {
			pll_save_post_translations( $group );
		}
		return $group;
	}

	/**
	 * Serves a correct page for every language home and every translation of P.
	 */
	protected function serve_default_pages(): void {
		$homes = $this->home_urls();
		foreach ( $homes as $slug => $url ) {
			$this->serve( $url, $this->page( $slug, $homes, $url ) );
		}
		$posts = $this->urls( $this->p );
		foreach ( $posts as $slug => $url ) {
			$this->serve( $url, $this->page( $slug, $posts, $url ) );
		}
	}

	/**
	 * `pll_home_url()` of every language.
	 *
	 * @return array<string, string>
	 */
	protected function home_urls(): array {
		$urls = array();
		foreach ( pll_languages_list( array( 'fields' => 'slug' ) ) as $slug ) {
			$urls[ $slug ] = (string) pll_home_url( $slug );
		}
		$this->assertCount( count( $urls ), array_unique( $urls ), 'Fixture: two languages share a home URL.' );
		return $urls;
	}

	/**
	 * Permalinks of a group, by language.
	 *
	 * @param array<string, int> $group Post ids by language.
	 * @return array<string, string>
	 */
	protected function urls( array $group ): array {
		return array_map( static fn( int $id ): string => (string) get_permalink( $id ), $group );
	}

	/**
	 * HTML of a page.
	 *
	 * @param string                $slug       Language of the page.
	 * @param array<string, string> $alternates hreflang code => href. Empty: no hreflang set.
	 * @param string|null           $canonical  Canonical URL, or null for none.
	 * @param string                $more_head  More markup inside `<head>`.
	 * @param string|null           $html_lang  The `lang` attribute; null for the language's own.
	 */
	protected function page( string $slug, array $alternates, ?string $canonical, string $more_head = '', ?string $html_lang = null ): string {
		$lang = $html_lang ?? str_replace( '_', '-', self::$health_locales[ $slug ] );
		$head = '<meta charset="UTF-8"><title>Page ' . $slug . '</title>' . $this->hreflang_set( $alternates );
		if ( null !== $canonical ) {
			$head .= '<link rel="canonical" href="' . esc_url( $canonical ) . '" />';
		}
		return '<!DOCTYPE html><html lang="' . esc_attr( $lang ) . '"><head>' . $head . $more_head . '</head><body><p>Body ' . $slug . '</p></body></html>';
	}

	/**
	 * An hreflang set as Polylang prints it.
	 *
	 * @param array<string, string> $alternates hreflang code => href.
	 */
	protected function hreflang_set( array $alternates ): string {
		$out = '';
		foreach ( $alternates as $code => $href ) {
			$out .= '<link rel="alternate" href="' . esc_attr( $href ) . '" hreflang="' . esc_attr( (string) $code ) . '" />';
		}
		return $out;
	}

	/**
	 * Serves a response for a URL.
	 *
	 * @param string                $url     URL.
	 * @param string                $body    HTML.
	 * @param int                   $code    Status code.
	 * @param array<string, string> $headers Response headers.
	 */
	protected function serve( string $url, string $body, int $code = 200, array $headers = array() ): void {
		$this->served[ $url ] = array(
			'headers'  => new CaseInsensitiveDictionary( $headers + array( 'content-type' => 'text/html; charset=UTF-8' ) ),
			'body'     => $body,
			'response' => array(
				'code'    => $code,
				'message' => get_status_header_desc( $code ),
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Makes a URL fail like a timeout.
	 *
	 * @param string $url URL.
	 */
	protected function fail_fetch( string $url ): void {
		$this->served[ $url ] = new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 5001 milliseconds' );
	}

	/**
	 * `pre_http_request` callback: answers every request from the served pages and records it.
	 *
	 * @param false|array|\WP_Error $pre  Short-circuit value.
	 * @param array<string, mixed>  $args Request arguments.
	 * @param string                $url  URL.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function health_serve( $pre, $args, $url ) {
		unset( $pre );
		$this->fetched[]    = (string) $url;
		$this->fetch_args[] = (array) $args;
		$this->clock       += $this->tick;
		if ( ! isset( $this->served[ $url ] ) ) {
			$this->serve( (string) $url, '<!DOCTYPE html><html lang="en-US"><head><title>Not found</title></head><body></body></html>', 404 );
		}
		return $this->served[ $url ];
	}

	/**
	 * `cfpll_health_now` callback: the fake clock.
	 *
	 * @return float
	 */
	public function health_now(): float {
		return $this->clock;
	}

	/**
	 * `wp_redirect` callback: throws instead of letting the handler `exit`.
	 *
	 * @param string $location Location.
	 * @throws HealthRedirect Always.
	 */
	public function health_redirect( $location ): string {
		throw new HealthRedirect( (string) $location ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test-only, never printed.
	}

	/**
	 * Stores the module switches and boots a fresh plugin.
	 *
	 * @param bool|null $on The stored `health` switch; null stores no `health` key.
	 */
	protected function boot_health( ?bool $on = null ): Plugin {
		$modules = null === $on ? array() : array( 'health' => $on );
		update_option( Options::OPTION_NAME, array( 'modules' => $modules ) );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- built again on the next REST call, so `rest_api_init` sees the module's route.
		$this->health_plugin       = new Plugin();
		$this->health_plugin->boot();
		return $this->health_plugin;
	}

	/**
	 * Control: the HEALTH module is registered and booted.
	 */
	protected function assert_health_booted(): void {
		$this->assertNotNull( $this->health_plugin, 'Fixture: boot_health() was not called.' );
		$this->assertArrayHasKey( 'health', $this->health_plugin->registry()->all(), 'The HEALTH module is not registered.' );
		$this->assertContains( 'health', $this->health_plugin->registry()->booted(), 'The HEALTH module did not boot.' );
	}

	/**
	 * Logs in a new user with a role.
	 *
	 * @param string $role Role.
	 */
	protected function login( string $role = 'administrator' ): int {
		$user = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $user );
		if ( 'administrator' === $role ) {
			$this->assertTrue( current_user_can( 'view_site_health_checks' ), 'Fixture: the administrator cannot view Site Health checks.' );
		}
		return $user;
	}

	/**
	 * Takes `view_site_health_checks` away from every user.
	 */
	protected function deny_site_health(): void {
		add_filter(
			'map_meta_cap',
			static function ( $caps, $cap ) {
				return 'view_site_health_checks' === $cap ? array( 'do_not_allow' ) : $caps;
			},
			10,
			2
		);
	}

	/**
	 * The Site Health test list, as the status screen builds it.
	 *
	 * @return array{direct: array<string, mixed>, async: array<string, mixed>}
	 */
	protected function status_tests(): array {
		$tests = apply_filters(
			'site_status_tests',
			array(
				'direct' => array(),
				'async'  => array(),
			)
		);
		return array(
			'direct' => (array) ( $tests['direct'] ?? array() ),
			'async'  => (array) ( $tests['async'] ?? array() ),
		);
	}

	/**
	 * Runs a HEALTH test through its `async_direct_test` callback, as the REST route and the weekly cron do.
	 *
	 * @param string $name Test name.
	 * @return array<string, mixed> The Site Health result.
	 */
	protected function run_test( string $name ): array {
		$async = $this->status_tests()['async'];
		$this->assertArrayHasKey( $name, $async, 'Site Health has no test ' . $name . '.' );
		$this->assertTrue( isset( $async[ $name ]['async_direct_test'] ) && is_callable( $async[ $name ]['async_direct_test'] ), $name . ' has no async_direct_test callable.' );
		$result = call_user_func( $async[ $name ]['async_direct_test'] );
		$this->assertIsArray( $result, $name . ' returned no result.' );
		return $result;
	}

	/**
	 * The description and actions of a result as visible text.
	 *
	 * @param array<string, mixed> $result Site Health result.
	 */
	protected function result_text( array $result ): string {
		return $this->text( (string) ( $result['label'] ?? '' ) . ' ' . (string) ( $result['description'] ?? '' ) . ' ' . (string) ( $result['actions'] ?? '' ) );
	}

	/**
	 * Visible text of some HTML, entities decoded and whitespace collapsed.
	 *
	 * @param string $html HTML.
	 */
	protected function text( string $html ): string {
		$text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/**
	 * Dispatches a REST request to a HEALTH test route.
	 *
	 * @param string $name Test name.
	 */
	protected function rest_test( string $name ): \WP_REST_Response {
		$response = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/cfpll/v1/site-health/' . $name ) );
		return rest_ensure_response( $response );
	}

	/**
	 * The Modules tab of the Companion page, rendered for the current user.
	 */
	protected function render_modules_tab(): string {
		unset( $_GET['tab'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		ob_start();
		( new Settings( $this->health_plugin ?? new Plugin() ) )->render();
		return (string) ob_get_clean();
	}

	/**
	 * Posts the "Check now" form to the `admin-post.php` action.
	 *
	 * @param string|null $nonce The nonce; null sends none.
	 * @return string|null The redirect location, or null when the handler returned without redirecting.
	 */
	protected function check_now( ?string $nonce ): ?string {
		// phpcs:disable WordPress.Security.NonceVerification -- simulates the form post.
		$_POST['action']    = 'cfpll_health_check';
		$_REQUEST['action'] = 'cfpll_health_check';
		if ( null !== $nonce ) {
			$_POST['_wpnonce']    = $nonce;
			$_REQUEST['_wpnonce'] = $nonce;
		}
		// phpcs:enable WordPress.Security.NonceVerification
		try {
			do_action( 'admin_post_cfpll_health_check' );
		} catch ( HealthRedirect $redirect ) {
			return $redirect->location;
		}
		return null;
	}

	/**
	 * Queries a callback runs, each with its call stack and whether Companion code outside the tests is on it.
	 *
	 * @param callable $run Callback.
	 * @return array<int, array{sql: string, stack: string, ours: bool}>
	 */
	protected function attributed_queries( callable $run ): array {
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
				'sql'   => (string) $query,
				'stack' => implode( ', ', $frames ),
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
	 * Queries issued from Companion code, each with its stack.
	 *
	 * @param array<int, array{sql: string, stack: string, ours: bool}> $queries Recorded queries.
	 * @return string[]
	 */
	protected function from_companion( array $queries ): array {
		$out = array();
		foreach ( $queries as $q ) {
			if ( $q['ours'] ) {
				$out[] = $q['sql'] . ' FROM ' . $q['stack'];
			}
		}
		return $out;
	}
}
