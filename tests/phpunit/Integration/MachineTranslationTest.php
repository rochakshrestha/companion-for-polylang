<?php
/**
 * Optional machine translation with Google Cloud Translation and Gemini (docs/specs/machine-translation.md,
 * MT-01 to MT-14).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

// phpcs:disable WordPress.NamingConventions.ValidHookName.UseUnderscores -- Core hooks with dynamic names.

use CompanionForPolylang\Admin\Settings;
use CompanionForPolylang\Dependency;
use CompanionForPolylang\Modules\HasSettings;
use CompanionForPolylang\Options;
use CompanionForPolylang\Plugin;
use CompanionForPolylang\Tests\Fixtures\BulkSite;
use WP_UnitTestCase;

/**
 * Settings, provider HTTP calls (mocked via pre_http_request), drafts, security, hook and cost.
 */
class MachineTranslationTest extends WP_UnitTestCase {

	use BulkSite;

	/**
	 * Captured HTTP requests: [url, args].
	 *
	 * @var array<int, array{0: string, 1: array<string, mixed>}>
	 */
	private array $http = array();

	/**
	 * Machine-translation hook calls: [source, target, lang, provider].
	 *
	 * @var array<int, array{0: mixed, 1: mixed, 2: mixed, 3: mixed}>
	 */
	private array $mt_calls = array();

	/**
	 * Languages and Polylang objects.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_bulk_site();
		add_action(
			'cfpll_after_machine_translation',
			function ( $source = null, $target = null, $lang = null, $provider = null ) {
				$this->mt_calls[] = array( $source, $target, $lang, $provider );
			},
			10,
			4
		);
	}

	/**
	 * Clears request state and hooks.
	 */
	public function tear_down(): void {
		unset( $_GET['cfpll_mt_created'], $_GET['cfpll_mt_skipped'], $_GET['cfpll_mt_capped'], $_GET['cfpll_mt_rate_limited'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'cfpll_mt_retry_delay' );
		unregister_setting( Settings::GROUP, Options::OPTION_NAME );
		$this->tear_down_bulk_site();
		parent::tear_down();
	}

	/**
	 * The registered MT module with settings. Control assertion: fails on the base without the module.
	 */
	private function mt_module(): HasSettings {
		$modules = ( new Plugin() )->registry()->all();
		$this->assertArrayHasKey( 'mt', $modules, 'No module with id "mt" is registered.' );
		$this->assertInstanceOf( HasSettings::class, $modules['mt'], 'The "mt" module has no settings.' );
		return $modules['mt'];
	}

	/**
	 * Boots the MT module on/off with a key and settings.
	 *
	 * @param bool                 $enabled  Module switch.
	 * @param array<string, mixed> $settings Settings.
	 * @param string|null          $key      API key; null deletes cfpll_secrets.
	 */
	private function boot_mt( bool $enabled = true, array $settings = array(), ?string $key = 'test-key' ): Plugin {
		$option = array(
			'modules' => array( 'mt' => $enabled ),
			'mt'      => array_merge( $settings, array( 'auto_translate' => $settings['auto_translate'] ?? false ) ),
		);
		update_option( Options::OPTION_NAME, $option );
		$this->mt_plugin = new Plugin();
		$this->mt_plugin->boot();
		$modules = $this->mt_plugin->registry()->all();
		if ( null !== $key && isset( $modules['mt'] ) && $modules['mt'] instanceof HasSettings ) {
			$modules['mt']->sanitize_settings(
				array(
					'provider'       => $settings['provider'] ?? 'google',
					'model'          => $settings['model'] ?? 'gemini-4-helium',
					'auto_translate' => $settings['auto_translate'] ?? false,
					'api_key'        => $key,
				)
			);
		}
		return $this->mt_plugin;
	}

	/**
	 * Booted plugin.
	 *
	 * @var Plugin|null
	 */
	private ?Plugin $mt_plugin = null;

	/**
	 * Key of the "Create machine translations" post-list action, or ''.
	 *
	 * @param string $post_type Post type of the screen.
	 */
	private function mt_key( string $post_type = 'post' ): string {
		$key = array_search( 'Create machine translations', $this->bulk_actions( $post_type ), true );
		return is_string( $key ) ? $key : '';
	}

	/**
	 * Applies the MT bulk action as edit.php does after its nonce check.
	 *
	 * @param int[]       $ids       Post IDs.
	 * @param string      $post_type Post type.
	 * @param string|null $nonce     Nonce or null for valid; '' for none.
	 * @param string|null $action    Action key or null for ours.
	 */
	private function run_mt( array $ids, string $post_type = 'post', ?string $nonce = null, ?string $action = null ): string {
		$action = $action ?? $this->mt_key( $post_type );
		$this->assertNotSame( '', $action, 'The post list offers no "Create machine translations" action.' );
		$nonce = $nonce ?? wp_create_nonce( 'bulk-posts' );
		unset( $_REQUEST['_wpnonce'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		if ( '' !== $nonce ) {
			$_REQUEST['_wpnonce'] = $nonce; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		}
		return (string) apply_filters( 'handle_bulk_actions-edit-' . $post_type, 'edit.php?post_type=' . $post_type, $action, $ids );
	}

	/**
	 * Runs the MT action and swallows wp_die() from a failed nonce.
	 *
	 * @param int[]       $ids       Post IDs.
	 * @param string|null $nonce     Nonce.
	 * @param string      $post_type Post type.
	 * @param string|null $action    Action key.
	 */
	private function run_mt_or_die( array $ids, ?string $nonce, string $post_type = 'post', ?string $action = null ): ?string {
		try {
			return $this->run_mt( $ids, $post_type, $nonce, $action );
		} catch ( \WPDieException $e ) {
			unset( $e );
			return null;
		}
	}

	/**
	 * A redirect query arg.
	 *
	 * @param string $location Redirect location.
	 * @param string $name     Arg name.
	 */
	private function mt_arg( string $location, string $name ): ?string {
		parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $args );
		return isset( $args[ $name ] ) && is_string( $args[ $name ] ) ? $args[ $name ] : null;
	}

	/**
	 * Visible text of the MT result notice.
	 *
	 * @param string $created Value of cfpll_mt_created.
	 * @param string $skipped Value of cfpll_mt_skipped.
	 * @param string $capped  Value of cfpll_mt_capped.
	 * @param string $rate    Value of cfpll_mt_rate_limited.
	 */
	private function mt_notice( string $created, string $skipped = '0', string $capped = '0', string $rate = '0' ): string {
		$_GET['cfpll_mt_created']      = $created; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		$_GET['cfpll_mt_skipped']      = $skipped; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		$_GET['cfpll_mt_capped']       = $capped; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		$_GET['cfpll_mt_rate_limited'] = $rate; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		set_current_screen( 'edit-post' );
		ob_start();
		do_action( 'admin_notices' );
		return $this->text( (string) ob_get_clean() );
	}

	/**
	 * A standard mocked HTTP response.
	 *
	 * @param string $body Body JSON/string.
	 * @param int    $code Status code.
	 * @return array<string, mixed>
	 */
	private function response( string $body, int $code = 200 ): array {
		return array(
			'headers'  => array( 'content-type' => 'application/json' ),
			'body'     => $body,
			'response' => array(
				'code'    => $code,
				'message' => 200 === $code ? 'OK' : 'Error',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Mocks provider HTTP; the callback receives (url, args) and returns a response array.
	 *
	 * @param callable $handler Handler.
	 */
	private function mock_http( callable $handler ): void {
		remove_all_filters( 'pre_http_request' );
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $handler ) {
				$this->http[] = array( (string) $url, (array) $args );
				return $handler( (string) $url, (array) $args );
			},
			10,
			3
		);
	}

	/**
	 * A Google response with one translated text per source field.
	 *
	 * @param string[] $translations Translations in request order.
	 */
	private function google_response( array $translations ): array {
		return $this->response(
			(string) wp_json_encode(
				array(
					'data' => array(
						'translations' => array_map( static fn( string $text ): array => array( 'translatedText' => $text ), $translations ),
					),
				)
			)
		);
	}

	/**
	 * A Gemini response carrying a JSON object in its text part.
	 *
	 * @param array<string, string> $fields Fields.
	 */
	private function gemini_response( array $fields ): array {
		return $this->response(
			(string) wp_json_encode(
				array(
					'candidates' => array(
						array(
							'content' => array(
								'parts' => array(
									array( 'text' => wp_json_encode( $fields ) ),
								),
							),
						),
					),
				)
			)
		);
	}

	/**
	 * Settings, write-only key, sanitization and escaping.
	 *
	 * @spec MT-01, MT-02
	 * @group security
	 */
	public function test_mt_settings_store_secret_write_only_and_sanitize(): void {
		$module = $this->mt_module();
		update_option( Options::SECRETS_NAME, array( 'keep' => 'other' ), false );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		( new Settings( new Plugin() ) )->register_setting();

		update_option(
			Options::OPTION_NAME,
			array(
				'_tab' => 'mt',
				'mt'   => array(
					'provider'       => 'gemini',
					'model'          => 'gemini-test',
					'max_requests'   => '25',
					'cache'          => '1',
					'auto_translate' => '1',
					'api_key'        => 'test-key',
				),
			)
		);
		$stored = (array) get_option( Options::OPTION_NAME );
		$this->assertSame(
			array(
				'provider'       => 'gemini',
				'model'          => 'gemini-test',
				'max_requests'   => 25,
				'cache'          => true,
				'auto_translate' => true,
			),
			$stored['mt'] ?? null
		);
		$this->assertTrue( $module->default_settings()['auto_translate'] ?? false, 'Automatic translation is on by default.' );
		$this->assertSame(
			array(
				'keep' => 'other',
				'mt'   => 'test-key',
			),
			get_option( Options::SECRETS_NAME )
		);
		global $wpdb;
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Options::SECRETS_NAME ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertContains( $autoload, array( 'no', 'off' ) );

		// Empty key keeps it; remove checkbox deletes only mt.
		update_option(
			Options::OPTION_NAME,
			array(
				'_tab' => 'mt',
				'mt'   => array(
					'provider' => 'google',
					'model'    => '!!!',
					'api_key'  => '',
				),
			)
		);
		$this->assertSame( 'google', ( (array) get_option( Options::OPTION_NAME ) )['mt']['provider'] ?? null );
		$this->assertSame( 'gemini-4-helium', ( (array) get_option( Options::OPTION_NAME ) )['mt']['model'] ?? null );
		$this->assertFalse( ( (array) get_option( Options::OPTION_NAME ) )['mt']['auto_translate'] ?? null, 'An unchecked auto translate box saves false.' );
		$this->assertSame( 'test-key', ( (array) get_option( Options::SECRETS_NAME ) )['mt'] ?? null );
		update_option(
			'cfpll_mt_cache',
			array(
				'hash' => array(
					'title'   => 'T',
					'content' => 'C',
					'excerpt' => 'E',
				),
			),
			false
		);
		update_option(
			Options::OPTION_NAME,
			array(
				'_tab' => 'mt',
				'mt'   => array(
					'provider'       => 'google',
					'model'          => 'gemini-4-helium',
					'remove_api_key' => '1',
				),
			)
		);
		$this->assertSame( array( 'keep' => 'other' ), get_option( Options::SECRETS_NAME ) );
		$this->assertFalse( get_option( 'cfpll_mt_cache' ), 'Removing the key clears cached translations.' );

		update_option( Options::SECRETS_NAME, array( 'mt' => 'test-key' ), false );
		ob_start();
		$module->render_settings( Options::module_settings( $module ), 'cfpll_settings[mt]' );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Maximum requests per run', $html );
		$this->assertStringContainsString( 'type="password"', $html );
		$this->assertStringNotContainsString( 'value="test-key"', $html );
		$this->assertStringNotContainsString( 'test-key', $html, 'The saved key is never printed.' );

		ob_start();
		$module->render_settings(
			array(
				'provider' => 'invalid',
				'model'    => 'm&<>',
			),
			'cfpll_settings[mt]'
		);
		$escaped = (string) ob_get_clean();
		$this->assertStringContainsString( 'value="m&amp;&lt;&gt;"', $escaped );
		$this->assertStringNotContainsString( 'value="invalid"', $escaped, 'Only the two providers are offered.' );
	}

	/**
	 * The action is offered only with a key, for translated types and users who can create posts.
	 *
	 * @spec MT-03
	 */
	public function test_mt_action_is_offered_only_with_key_and_capability(): void {
		$this->boot_mt( true, array(), 'test-key' );
		$this->assertSame( $this->mt_module()->id(), 'mt' );
		$this->login();
		$this->assertNotSame( '', $this->mt_key( 'post' ), 'Control: with a key an administrator sees the action.' );
		$this->assertSame( '', $this->mt_key( self::$memo ), 'An untranslated post type has no entry.' );

		$this->login( 'subscriber' );
		$this->assertSame( '', $this->mt_key( 'post' ), 'A user who cannot create posts does not see it.' );

		$this->mt_module()->sanitize_settings(
			array(
				'provider'       => 'google',
				'model'          => 'gemini-4-helium',
				'remove_api_key' => '1',
			)
		);
		$this->login();
		$this->assertSame( '', $this->mt_key( 'post' ), 'Without a key there is no action.' );
	}

	/**
	 * Google drafts: translated fields, copy rules, request shape, notice and hook.
	 *
	 * @spec MT-04, MT-13
	 */
	public function test_google_creates_linked_drafts_and_sends_the_expected_request(): void {
		$this->boot_mt( true, array( 'provider' => 'google' ), 'test-key' );
		$this->assertSame( 'mt', $this->mt_module()->id() );
		$admin = $this->login();
		$p     = $this->make_post(
			'en',
			array(
				'post_title'   => 'Wool',
				'post_content' => '<p>Warm wool.</p>',
				'post_excerpt' => 'Soft.',
			)
		);
		$this->mock_http(
			function ( $url, $args ) {
				unset( $url );
				$body = json_decode( (string) ( $args['body'] ?? '' ), true );
				if ( 'fr' === ( $body['target'] ?? '' ) ) {
					return $this->google_response( array( 'Laine', '<p>Laine chaude.</p>', 'Douce.' ) );
				}
				return $this->google_response( array( 'ऊन', '<p>नरम ऊन।</p>', 'मुलायम।' ) );
			}
		);

		$location = $this->run_mt( array( $p ) );

		$this->assertSame( '2', $this->mt_arg( $location, 'cfpll_mt_created' ) );
		$this->assertSame( '0', $this->mt_arg( $location, 'cfpll_mt_skipped' ) );
		$group = $this->group_of( $p );
		$this->assertSame( array( 'en', 'fr', 'ne' ), array_keys( $group ) );
		foreach (
			array(
				'fr' => array( 'Laine', '<p>Laine chaude.</p>', 'Douce.' ),
				'ne' => array( 'ऊन', '<p>नरम ऊन।</p>', 'मुलायम।' ),
			) as $lang => $fields
		) {
			$new = $this->fresh( $group[ $lang ] );
			$this->assertSame( 'draft', $new->post_status );
			$this->assertSame( (string) $admin, (string) $new->post_author );
			$this->assertSame( '', $new->post_name, 'A draft has no slug.' );
			$this->assertSame( $lang, pll_get_post_language( $new->ID ) );
			$this->assertSame( $fields[0], $new->post_title );
			$this->assertSame( $fields[1], $new->post_content );
			$this->assertSame( $fields[2], $new->post_excerpt );
		}

		$this->assertCount( 2, $this->http );
		$targets = array();
		foreach ( $this->http as list( $url, $args ) ) {
			$this->assertSame( 'https://translation.googleapis.com/language/translate/v2', $url );
			$this->assertSame( 60, $args['timeout'] ?? null, 'Provider requests allow up to 60 seconds.' );
			$this->assertStringNotContainsString( 'test-key', $url );
			$body = json_decode( (string) $args['body'], true );
			$this->assertSame( 'test-key', $body['key'] );
			$this->assertSame( 'en', $body['source'] );
			$this->assertSame( 'html', $body['format'] );
			$this->assertSame( array( 'Wool', '<p>Warm wool.</p>', 'Soft.' ), $body['q'] );
			$targets[] = $body['target'];
		}
		sort( $targets );
		$this->assertSame( array( 'fr', 'ne' ), $targets );
		$this->assertCount( 2, $this->mt_calls );
		foreach ( $this->mt_calls as $call ) {
			$this->assertSame( $p, $call[0] );
			$this->assertSame( 'google', $call[3] );
			$this->assertSame( $call[2], pll_get_post_language( (int) $call[1] ) );
		}
		$this->assertStringContainsString( '2 translations created.', $this->mt_notice( '2', '0' ) );
	}

	/**
	 * Gemini provider: fixed endpoint/model, key header, prompt JSON request and draft fields.
	 *
	 * @spec MT-05
	 */
	public function test_gemini_provider_creates_a_draft_with_its_request_shape(): void {
		$this->boot_mt(
			true,
			array(
				'provider' => 'gemini',
				'model'    => 'gemini-test',
			),
			'test-key'
		);
		$this->assertSame( 'mt', $this->mt_module()->id() );
		$this->login();
		$p = $this->make_post(
			'en',
			array(
				'post_title'   => 'Wool',
				'post_content' => '<p>Warm wool.</p>',
				'post_excerpt' => 'Soft.',
			)
		);
		$this->mock_http(
			function ( $url, $args ) {
				unset( $url, $args );
				return $this->gemini_response(
					array(
						'title'   => 'Laine',
						'content' => '<p>Laine chaude.</p>',
						'excerpt' => 'Douce.',
					)
				);
			}
		);

		$location = $this->run_mt( array( $p ) );

		$this->assertSame( '2', $this->mt_arg( $location, 'cfpll_mt_created' ), 'fr and ne each get a Gemini draft.' );
		$this->assertCount( 2, $this->http );
		foreach ( $this->http as list( $url, $args ) ) {
			$this->assertSame( 'https://generativelanguage.googleapis.com/v1beta/models/gemini-test:generateContent', $url );
			$this->assertSame( 60, $args['timeout'] ?? null, 'Provider requests allow up to 60 seconds.' );
			$this->assertStringNotContainsString( 'test-key', $url );
			$headers = array_change_key_case( (array) ( $args['headers'] ?? array() ), CASE_LOWER );
			$this->assertSame( 'test-key', $headers['x-goog-api-key'] ?? null );
			$body = json_decode( (string) $args['body'], true );
			$this->assertSame( 'application/json', $body['generationConfig']['responseMimeType'] ?? null );
			$prompt = (string) ( $body['contents'][0]['parts'][0]['text'] ?? '' );
			$this->assertStringContainsString( 'Wool', $prompt );
			$this->assertStringContainsString( 'Warm wool.', $prompt );
			$this->assertStringContainsString( 'title', $prompt );
			$this->assertStringContainsString( 'content', $prompt );
			$this->assertStringContainsString( 'excerpt', $prompt );
		}
		$group = $this->group_of( $p );
		$this->assertSame( 'Laine', $this->fresh( $group['fr'] )->post_title );
		$this->assertSame( '<p>Laine chaude.</p>', $this->fresh( $group['fr'] )->post_content );
		$this->assertSame( 'Douce.', $this->fresh( $group['fr'] )->post_excerpt );
	}

	/**
	 * Existing translations are untouched, complete posts are not skipped, and a non-default source works.
	 *
	 * @spec MT-06
	 */
	public function test_existing_complete_and_non_default_sources(): void {
		$this->boot_mt( true, array( 'provider' => 'google' ), 'test-key' );
		$this->assertSame( 'mt', $this->mt_module()->id() );
		$this->login();
		$p    = $this->make_post( 'en' );
		$p_fr = $this->translate_post( $p, 'fr' );
		$done = $this->make_post( 'en' );
		$this->translate_post( $done, 'fr' );
		$this->translate_post( $done, 'ne' );
		$this->mock_http(
			function ( $url, $args ) {
				unset( $url, $args );
				return $this->google_response( array( 'Traduit', 'Tradbie', 'Tradciu' ) );
			}
		);

		$location = $this->run_mt( array( $p, $done ) );

		$this->assertSame( '1', $this->mt_arg( $location, 'cfpll_mt_created' ), 'Only the missing ne translation of p is created.' );
		$this->assertSame( '0', $this->mt_arg( $location, 'cfpll_mt_skipped' ), 'A complete post is not skipped.' );
		$this->assertSame( $p_fr, $this->group_of( $p )['fr'], 'The existing fr translation is untouched.' );
		$this->assertCount( 1, $this->http, 'Only p->ne calls the provider.' );
		$body = json_decode( (string) $this->http[0][1]['body'], true );
		$this->assertSame( 'ne', $body['target'] );

		$this->http = array();
		$fr         = $this->make_post( 'fr', array( 'post_title' => 'Laine' ) );
		$this->mock_http(
			function ( $url, $args ) {
				unset( $url );
				$body = json_decode( (string) $args['body'], true );
				return $this->google_response( array( 'Wool ' . $body['target'], 'C', 'E' ) );
			}
		);
		$this->run_mt( array( $fr ) );
		$this->assertCount( 2, $this->http );
		foreach ( $this->http as list( $url, $args ) ) {
			unset( $url );
			$body = json_decode( (string) $args['body'], true );
			$this->assertSame( 'fr', $body['source'], 'The selected post language is the source.' );
		}
		$this->assertSame( array( 'en', 'fr', 'ne' ), array_keys( $this->group_of( $fr ) ) );
	}

	/**
	 * Empty fields stay empty; failed provider responses create no partial draft.
	 *
	 * @spec MT-07, MT-08
	 */
	public function test_empty_fields_and_provider_failures(): void {
		$this->boot_mt( true, array( 'provider' => 'google' ), 'test-key' );
		$this->assertSame( 'mt', $this->mt_module()->id() );
		$this->login();
		$p = $this->make_post(
			'en',
			array(
				'post_title'   => 'Wool',
				'post_content' => '<p>Warm wool.</p>',
				'post_excerpt' => '',
			)
		);
		$this->mock_http(
			function ( $url, $args ) {
				unset( $url );
				$body = json_decode( (string) $args['body'], true );
				if ( 'fr' === $body['target'] ) {
					return $this->google_response( array( 'Laine', '<p>Laine chaude.</p>' ) );
				}
				if ( 'ne' === $body['target'] ) {
					return $this->response( '{"error":"no"}', 500 );
				}
				return $this->google_response( array( 'Only one', 'translation' ) );
			}
		);

		$location = $this->run_mt( array( $p ) );
		$this->assertSame( '1', $this->mt_arg( $location, 'cfpll_mt_created' ), 'fr succeeds with two fields.' );
		$this->assertSame( '1', $this->mt_arg( $location, 'cfpll_mt_skipped' ), 'ne fails.' );
		$group = $this->group_of( $p );
		$this->assertArrayHasKey( 'fr', $group );
		$this->assertArrayNotHasKey( 'ne', $group );
		$this->assertSame( '', $this->fresh( $group['fr'] )->post_excerpt );
		$body = json_decode( (string) $this->http[0][1]['body'], true );
		$this->assertSame( array( 'Wool', '<p>Warm wool.</p>' ), $body['q'], 'Only non-empty fields are sent.' );

		// A response with the wrong number of fields creates no translation and no partial post.
		$second     = $this->make_post(
			'en',
			array(
				'post_title'   => 'Second',
				'post_content' => '<p>Content.</p>',
				'post_excerpt' => 'Excerpt.',
			)
		);
		$this->http = array();
		$this->mock_http(
			function ( $url, $args ) {
				unset( $url, $args );
				return $this->response( '{"data":{"translations":[{"translatedText":"One"}]}}' );
			}
		);
		$before = $this->count_posts_of( 'post' );
		$failed = $this->run_mt( array( $second ) );
		$this->assertSame( '0', $this->mt_arg( $failed, 'cfpll_mt_created' ) );
		$this->assertSame( '1', $this->mt_arg( $failed, 'cfpll_mt_skipped' ) );
		$this->assertSame( $before, $this->count_posts_of( 'post' ), 'No auto-draft or partial post remains.' );
		$this->assertSame( array( 'en' => $second ), $this->group_of( $second ) );

		// WP_Error, malformed JSON and Gemini invalid JSON take the same failure path.
		foreach (
			array(
				'wp error' => static fn() => new \WP_Error( 'http', 'down' ),
				'bad json' => fn() => $this->response( 'not json' ),
			) as $label => $make
		) {
			$this->http = array();
			add_filter(
				'pre_http_request',
				function ( $pre, $args, $url ) use ( $make ) {
					unset( $args, $url );
					return $make();
				},
				10,
				3
			);
			$post = $this->make_post(
				'en',
				array(
					'post_title'   => 'Failure ' . $label,
					'post_content' => 'C',
					'post_excerpt' => 'E',
				)
			);
			$loc  = $this->run_mt( array( $post ) );
			$this->assertSame( '0', $this->mt_arg( $loc, 'cfpll_mt_created' ), $label );
			remove_all_filters( 'pre_http_request' );
		}
	}

	/**
	 * Action nonce, capability, post guards and no key: no post and no provider request.
	 *
	 * @spec MT-09
	 * @group security
	 */
	public function test_mt_action_security_guards(): void {
		$this->boot_mt( true, array( 'provider' => 'google' ), 'test-key' );
		$this->assertSame( 'mt', $this->mt_module()->id() );
		$this->login();
		$key = $this->mt_key( 'post' );
		$this->assertNotSame( '', $key, 'Control: the action is offered.' );
		$ok = $this->make_post( 'en' );
		$this->mock_http(
			function ( $url, $args ) {
				unset( $url, $args );
				return $this->google_response( array( 'T', 'C', 'E' ) );
			}
		);
		$this->run_mt( array( $ok ) );
		$this->assertSame( '2', $this->mt_arg( (string) $this->run_mt( array( $this->make_post( 'en' ) ) ), 'cfpll_mt_created' ), 'One post has two translations.' );

		$bad        = $this->make_post( 'en' );
		$before     = $this->count_posts_of( 'post' );
		$this->http = array();
		$this->run_mt_or_die( array( $bad ), 'not-a-nonce' );
		$this->run_mt_or_die( array( $bad ), '' );
		$this->assertSame( $before, $this->count_posts_of( 'post' ) );

		$this->login( 'subscriber' );
		$this->run_mt_or_die( array( $bad ), null, 'post', $key );
		$this->assertSame( $before, $this->count_posts_of( 'post' ) );

		$this->login( 'administrator' );
		$trash = $this->make_post( 'en', array( 'post_status' => 'trash' ) );
		$auto  = $this->make_post( 'en', array( 'post_status' => 'auto-draft' ) );
		$page  = $this->make_post( 'en', array( 'post_type' => 'page' ) );
		$loc   = $this->run_mt( array( $trash, $auto, $page, 0, 999999 ) );
		$this->assertSame( '0', $this->mt_arg( $loc, 'cfpll_mt_created' ) );
		$this->assertSame( array(), $this->http, 'No HTTP request for refused posts.' );

		// Other action key is ignored.
		$other = $this->make_post( 'en' );
		$res   = $this->run_mt( array( $other ), 'post', null, 'trash' );
		$this->assertSame( 'edit.php?post_type=post', $res );
		$this->assertSame( array( 'en' => $other ), $this->group_of( $other ) );

		// No key: a forged request makes no HTTP call and creates nothing.
		$this->mt_module()->sanitize_settings(
			array(
				'provider'       => 'google',
				'model'          => 'gemini-4-helium',
				'remove_api_key' => '1',
			)
		);
		$nokey      = $this->make_post( 'en' );
		$before_key = $this->count_posts_of( 'post' );
		$this->run_mt( array( $nokey ), 'post', null, $key );
		$this->assertSame( $before_key, $this->count_posts_of( 'post' ) );
		$this->assertSame( array(), $this->http );
	}

	/**
	 * The key goes only to the fixed provider endpoint and is never printed in notices or posts.
	 *
	 * @spec MT-10
	 * @group security
	 */
	public function test_mt_key_is_only_sent_to_the_fixed_provider_request(): void {
		$this->boot_mt( true, array( 'provider' => 'google' ), 'test-key' );
		$this->assertSame( 'mt', $this->mt_module()->id() );
		$this->login();
		$p = $this->make_post( 'en' );
		$this->mock_http(
			function ( $url, $args ) {
				unset( $url, $args );
				return $this->response( '{"error":"bad key test-key"}', 500 );
			}
		);
		$this->run_mt( array( $p ) );
		$this->assertCount( 2, $this->http );
		foreach ( $this->http as list( $url, $args ) ) {
			$this->assertSame( 'https://translation.googleapis.com/language/translate/v2', $url );
			$this->assertSame( 60, $args['timeout'] ?? null, 'Provider requests allow up to 60 seconds.' );
			$this->assertStringNotContainsString( 'test-key', $url );
			$this->assertStringContainsString( 'test-key', (string) $args['body'], 'The key travels in the body of the fixed endpoint.' );
		}
		$notice = $this->mt_notice( '0', '1' );
		$this->assertStringNotContainsString( 'test-key', $notice );
		$this->assertStringNotContainsString( 'bad key', $notice );
		$this->assertSame( array( 'en' => $p ), $this->group_of( $p ) );
	}

	/**
	 * Limit, notice wording and removable args.
	 *
	 * @spec MT-11
	 */
	public function test_mt_limit_notice_and_removable_args(): void {
		$this->boot_mt( true, array( 'provider' => 'google' ), 'test-key' );
		$this->assertSame( 'mt', $this->mt_module()->id() );
		$this->login();
		$ids = array();
		for ( $i = 0; $i < 11; $i++ ) {
			$ids[] = $this->make_post( 'en', array( 'post_title' => 'Limit ' . $i ) );
		}
		$this->mock_http(
			function ( $url, $args ) {
				unset( $url, $args );
				return $this->google_response( array( 'T', 'C', 'E' ) );
			}
		);

		$loc = $this->run_mt( $ids );

		$this->assertSame( '20', $this->mt_arg( $loc, 'cfpll_mt_created' ), 'The first 10 posts get two drafts each.' );
		$this->assertSame( '1', $this->mt_arg( $loc, 'cfpll_mt_skipped' ) );
		$this->assertSame( array( 'en' => $ids[10] ), $this->group_of( $ids[10] ) );
		$this->assertContains( 'cfpll_mt_created', wp_removable_query_args() );
		$this->assertContains( 'cfpll_mt_skipped', wp_removable_query_args() );
		$notice = $this->mt_notice( '3', '1' );
		$this->assertStringContainsString( '3 translations created.', $notice );
		$this->assertStringContainsString( '1 post was skipped.', $notice );
		$this->assertStringContainsString( 'No translations were missing.', $this->mt_notice( '0' ) );
		$this->assertStringContainsString( '1 translation created.', $this->mt_notice( '1' ) );
	}

	/**
	 * A per-run request cap stops new provider calls, reports the capped translations in the notice
	 * and records local usage counts; cached translations do not consume the cap.
	 *
	 * @spec MT-04, MT-11
	 */
	public function test_mt_request_cap_stops_new_provider_calls_and_is_reported(): void {
		$this->boot_mt(
			true,
			array(
				'provider'     => 'google',
				'max_requests' => 1,
				'cache'        => false,
			),
			'test-key'
		);
		$this->assertSame( 'mt', $this->mt_module()->id() );
		$this->login();
		$p = $this->make_post(
			'en',
			array(
				'post_title'   => 'Wool',
				'post_content' => '<p>Warm wool.</p>',
				'post_excerpt' => 'Soft.',
			)
		);
		$this->mock_http(
			function ( $url, $args ) {
				unset( $url, $args );
				return $this->google_response( array( 'Laine', '<p>Laine chaude.</p>', 'Douce.' ) );
			}
		);

		$location = $this->run_mt( array( $p ) );
		$this->assertSame( '1', $this->mt_arg( $location, 'cfpll_mt_created' ) );
		$this->assertSame( '1', $this->mt_arg( $location, 'cfpll_mt_skipped' ) );
		$this->assertSame( '1', $this->mt_arg( $location, 'cfpll_mt_capped' ) );
		$this->assertCount( 1, $this->http, 'Only one billable request was made.' );
		$this->assertStringContainsString( 'maximum requests per run setting', $this->mt_notice( '1', '1', '1' ) );
		$last = get_option( 'cfpll_mt_last_run' );
		$this->assertIsArray( $last );
		$this->assertSame( 1, (int) $last['requests'] );
		$this->assertSame( 1, (int) $last['capped'] );
		$this->assertStringContainsString( 'Last run', $this->render_mt_settings_text() );
	}

	/**
	 * Cached responses keyed by provider, languages and exact fields avoid duplicate paid requests
	 * for unchanged content and record cache hits locally.
	 *
	 * @spec MT-04, MT-11
	 */
	public function test_mt_cache_prevents_duplicate_paid_requests(): void {
		$this->boot_mt(
			true,
			array(
				'provider' => 'google',
				'cache'    => true,
			),
			'test-key'
		);
		$this->assertSame( 'mt', $this->mt_module()->id() );
		$this->login();
		$fields = array(
			'post_title'   => 'Wool',
			'post_content' => '<p>Warm wool.</p>',
			'post_excerpt' => 'Soft.',
		);
		$p1     = $this->make_post( 'en', $fields );
		$this->mock_http(
			function ( $url, $args ) {
				unset( $url, $args );
				return $this->google_response( array( 'Laine', '<p>Laine chaude.</p>', 'Douce.' ) );
			}
		);
		$location = $this->run_mt( array( $p1 ) );
		$this->assertSame( '2', $this->mt_arg( $location, 'cfpll_mt_created' ) );
		$this->assertCount( 2, $this->http );

		$p2       = $this->make_post( 'en', $fields );
		$location = $this->run_mt( array( $p2 ) );
		$this->assertSame( '2', $this->mt_arg( $location, 'cfpll_mt_created' ), 'Unchanged content is translated from the cache.' );
		$this->assertCount( 2, $this->http, 'No duplicate paid requests are made.' );
		$last = get_option( 'cfpll_mt_last_run' );
		$this->assertIsArray( $last );
		$this->assertSame( 0, (int) $last['requests'] );
		$this->assertSame( 2, (int) $last['cache_hits'] );
		global $wpdb;
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", \CompanionForPolylang\Modules\Mt\MtAction::CACHE_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertContains( $autoload, array( 'no', 'off' ) );
	}

	/**
	 * A rate-limited response is retried once; a persistent limit is reported clearly as skipped.
	 *
	 * @spec MT-08, MT-11
	 */
	public function test_mt_rate_limit_retries_once_and_reports_persistent_limits(): void {
		$this->boot_mt(
			true,
			array(
				'provider' => 'google',
				'cache'    => false,
			),
			'test-key'
		);
		$this->assertSame( 'mt', $this->mt_module()->id() );
		$this->login();
		$delay = static fn(): int => 0;
		add_filter( 'cfpll_mt_retry_delay', $delay );
		$p     = $this->make_post( 'en', array( 'post_title' => 'Wool' ) );
		$calls = 0;
		$this->mock_http(
			function ( $url, $args ) use ( &$calls ) {
				unset( $url, $args );
				++$calls;
				return 1 === $calls ? $this->response( '{"error":"slow down"}', 429 ) : $this->google_response( array( 'T', 'C', 'E' ) );
			}
		);
		$location = $this->run_mt( array( $p ) );
		$this->assertSame( '2', $this->mt_arg( $location, 'cfpll_mt_created' ) );
		$this->assertCount( 3, $this->http, 'The rate-limited request was retried once.' );
		$this->assertSame( '0', $this->mt_arg( $location, 'cfpll_mt_rate_limited' ) );

		$second = $this->make_post( 'en', array( 'post_title' => 'Second' ) );
		$this->mock_http(
			function ( $url, $args ) {
				unset( $url, $args );
				return $this->response( '{"error":"slow down"}', 429 );
			}
		);
		$location = $this->run_mt( array( $second ) );
		$this->assertSame( '0', $this->mt_arg( $location, 'cfpll_mt_created' ) );
		$this->assertSame( '2', $this->mt_arg( $location, 'cfpll_mt_rate_limited' ), 'Both target languages report the limit.' );
		$this->assertStringContainsString( 'rate-limited', $this->mt_notice( '0', '1', '0', '2' ) );
		remove_filter( 'cfpll_mt_retry_delay', $delay );
	}

	/**
	 * The post-list estimate notice and script are printed for a configured key and include the
	 * visible posts' missing language counts and the configured cap.
	 *
	 * @spec MT-11
	 */
	public function test_mt_estimate_notice_and_script_use_selected_posts(): void {
		$this->boot_mt(
			true,
			array(
				'provider'     => 'google',
				'max_requests' => 5,
			),
			'test-key'
		);
		$this->assertSame( 'mt', $this->mt_module()->id() );
		$this->login();
		$p = $this->make_post(
			'en',
			array(
				'post_title'   => 'Wool',
				'post_content' => 'Body text',
			)
		);
		unset( $_GET['cfpll_mt_created'], $_GET['cfpll_mt_skipped'], $_GET['cfpll_mt_capped'], $_GET['cfpll_mt_rate_limited'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates a plain list request.
		set_current_screen( 'edit-post' );
		ob_start();
		do_action( 'admin_notices' );
		$notice = (string) ob_get_clean();
		$this->assertStringContainsString( 'id="cfpll-mt-estimate"', $notice );
		$this->assertStringContainsString( 'select posts', $notice );

		$GLOBALS['wp_list_table'] = (object) array( 'items' => array( get_post( $p ) ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test fixture.
		ob_start();
		do_action( 'admin_footer-edit.php' );
		$script = (string) ob_get_clean();
		unset( $GLOBALS['wp_list_table'] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restores the global.
		$this->assertStringContainsString( '"' . $p . '"', $script );
		$this->assertStringContainsString( '"cap":5', $script );
		$this->assertStringContainsString( 'cfpll-mt-estimate', $script );
	}

	/**
	 * Automatic translation on save creates linked drafts once per target; turning it off makes no request.
	 *
	 * @spec MT-15
	 */
	public function test_mt_auto_translate_creates_drafts_on_save_and_can_be_turned_off(): void {
		$this->boot_mt(
			true,
			array(
				'provider'       => 'google',
				'auto_translate' => true,
			),
			'test-key'
		);
		$this->assertSame( 'mt', $this->mt_module()->id() );
		$this->login();
		$this->mock_http(
			function ( $url, $args ) {
				unset( $url );
				$body = json_decode( (string) ( $args['body'] ?? '' ), true );
				if ( 'fr' === ( $body['target'] ?? '' ) ) {
					return $this->google_response( array( 'Laine', '<p>Laine chaude.</p>', 'Douce.' ) );
				}
				return $this->google_response( array( 'ऊन', '<p>नरम ऊन।</p>', 'मुलायम।' ) );
			}
		);
		$p = $this->make_post(
			'en',
			array(
				'post_title'   => 'Wool',
				'post_content' => '<p>Warm wool.</p>',
				'post_excerpt' => 'Soft.',
			)
		);
		$this->assertCount( 2, $this->http, 'One request per missing language, and the created drafts do not trigger more.' );
		$group = $this->group_of( $p );
		$this->assertSame( array( 'en', 'fr', 'ne' ), array_keys( $group ) );
		foreach (
			array(
				'fr' => array( 'Laine', '<p>Laine chaude.</p>', 'Douce.' ),
				'ne' => array( 'ऊन', '<p>नरम ऊन।</p>', 'मुलायम।' ),
			) as $lang => $fields
		) {
			$new = $this->fresh( $group[ $lang ] );
			$this->assertSame( 'draft', $new->post_status );
			$this->assertSame( $fields[0], $new->post_title );
			$this->assertSame( $fields[1], $new->post_content );
			$this->assertSame( $fields[2], $new->post_excerpt );
			$this->assertNotSame( '', (string) get_post_meta( $new->ID, '_cfpll_mt_auto', true ), 'An automatic translation carries the auto marker.' );
			$this->assertSame( (string) $p, (string) get_post_meta( $new->ID, '_cfpll_mt_source', true ), 'An automatic translation remembers its source post.' );
		}
		$this->assertSame( '', (string) get_post_meta( $p, '_cfpll_mt_auto', true ), 'The source post is not marked as an automatic translation.' );
		$this->assertCount( 2, $this->mt_calls, 'The created-translation hook fires once per automatic draft.' );

		$this->login( 'subscriber' );
		$this->http = array();
		$this->make_post(
			'en',
			array(
				'post_title'   => 'Private',
				'post_content' => '<p>Not for translation.</p>',
				'post_excerpt' => 'No.',
			)
		);
		$this->assertSame( array(), $this->http, 'A user who cannot create posts makes no provider request.' );

		$this->login();
		$this->http = array();
		$memo       = self::factory()->post->create(
			array(
				'post_type'    => self::$memo,
				'post_title'   => 'Memo',
				'post_content' => 'Untranslated type',
				'post_status'  => 'publish',
			)
		);
		$this->assertGreaterThan( 0, $memo );
		$this->assertSame( array(), $this->http, 'An untranslated post type makes no provider request.' );

		$option                         = (array) get_option( Options::OPTION_NAME );
		$option['mt']['auto_translate'] = false;
		update_option( Options::OPTION_NAME, $option );
		$this->http = array();
		$p2         = $this->make_post(
			'en',
			array(
				'post_title'   => 'Cotton',
				'post_content' => '<p>Cool.</p>',
				'post_excerpt' => 'Light.',
			)
		);
		$this->assertSame( array(), $this->http, 'With automatic translation off, saving makes no request.' );
		$this->assertSame( array( 'en' ), array_keys( $this->group_of( $p2 ) ) );
	}

	/**
	 * Editing a source updates only untouched auto-created translations and never touches manual ones.
	 *
	 * @spec MT-16
	 */
	public function test_mt_auto_translate_on_edit_updates_only_auto_created_translations(): void {
		$this->boot_mt(
			true,
			array(
				'provider'       => 'google',
				'auto_translate' => true,
			),
			'test-key'
		);
		$this->assertSame( 'mt', $this->mt_module()->id() );
		$this->login();
		$edition = 1;
		$this->mock_http(
			function ( $url, $args ) use ( &$edition ) {
				unset( $url );
				$body = json_decode( (string) ( $args['body'] ?? '' ), true );
				if ( 'fr' === ( $body['target'] ?? '' ) ) {
					return $this->google_response( array( 'Laine ' . $edition, '<p>Laine chaude ' . $edition . '.</p>', 'Douce ' . $edition . '.' ) );
				}
				return $this->google_response( array( 'ऊन ' . $edition, '<p>नरम ऊन ' . $edition . '।</p>', 'मुलायम ' . $edition . '।' ) );
			}
		);
		$p     = $this->make_post(
			'en',
			array(
				'post_title'   => 'Wool',
				'post_content' => '<p>Warm wool.</p>',
				'post_excerpt' => 'Soft.',
			)
		);
		$group = $this->group_of( $p );
		$fr    = $group['fr'];
		$ne    = $group['ne'];
		$this->assertCount( 2, $this->http );

		wp_update_post(
			array(
				'ID'          => $fr,
				'post_status' => 'publish',
			)
		);
		$this->assertCount( 2, $this->http, 'Changing only the translation status makes no request.' );

		$edition = 2;
		wp_update_post(
			array(
				'ID'           => $p,
				'post_title'   => 'Wool 2',
				'post_content' => '<p>Warm wool 2.</p>',
			)
		);
		$this->assertCount( 4, $this->http, 'Both auto-created translations are refreshed on edit.' );
		$fr_post = $this->fresh( $fr );
		$ne_post = $this->fresh( $ne );
		$this->assertSame( 'Laine 2', $fr_post->post_title );
		$this->assertSame( 'ऊन 2', $ne_post->post_title );
		$this->assertSame( 'publish', $fr_post->post_status, 'Updating keeps the translation status.' );
		$this->assertCount( 2, $this->mt_calls, 'Updating a translation does not fire the created-translation hook.' );

		wp_update_post(
			array(
				'ID'         => $fr,
				'post_title' => 'Laine manuelle',
			)
		);
		$this->assertCount( 4, $this->http, 'Manually editing an auto-created translation makes no request.' );
		$edition = 3;
		wp_update_post(
			array(
				'ID'           => $p,
				'post_title'   => 'Wool 3',
				'post_content' => '<p>Warm wool 3.</p>',
			)
		);
		$this->assertCount( 5, $this->http, 'Only the auto-created translation without manual edits is refreshed.' );
		$this->assertSame( 'Laine manuelle', $this->fresh( $fr )->post_title );
		$this->assertSame( 'ऊन 3', $this->fresh( $ne )->post_title );

		$option                         = (array) get_option( Options::OPTION_NAME );
		$option['mt']['auto_translate'] = false;
		update_option( Options::OPTION_NAME, $option );
		$manual                         = $this->make_post(
			'en',
			array(
				'post_title'   => 'Cotton',
				'post_content' => '<p>Cool.</p>',
				'post_excerpt' => 'Light.',
			)
		);
		$manual_fr                      = $this->translate_post( $manual, 'fr' );
		$option['mt']['auto_translate'] = true;
		update_option( Options::OPTION_NAME, $option );
		$this->http = array();
		$edition    = 4;
		wp_update_post(
			array(
				'ID'           => $manual,
				'post_title'   => 'Cotton 2',
				'post_content' => '<p>Cool 2.</p>',
			)
		);
		$this->assertCount( 1, $this->http, 'Only the missing language gets a provider request.' );
		$manual_group = $this->group_of( $manual );
		$this->assertSame( array( 'en', 'fr', 'ne' ), array_keys( $manual_group ) );
		$this->assertSame( 'Cotton', $this->fresh( $manual_fr )->post_title, 'An existing manually created translation is left alone.' );
		$this->assertSame( '', (string) get_post_meta( $manual_fr, '_cfpll_mt_auto', true ) );
		$this->assertSame( 'ऊन 4', $this->fresh( $manual_group['ne'] )->post_title );
		$this->assertNotSame( '', (string) get_post_meta( $manual_group['ne'], '_cfpll_mt_auto', true ) );
	}

	/**
	 * A translation draft that cannot be linked into the source's group is deleted instead of left orphaned.
	 *
	 * @spec MT-15
	 */
	public function test_mt_auto_translate_cleans_up_an_unlinked_translation_draft(): void {
		$this->boot_mt(
			true,
			array(
				'provider'       => 'google',
				'auto_translate' => true,
			),
			'test-key'
		);
		$this->assertSame( 'mt', $this->mt_module()->id() );
		$this->login();
		$this->mock_http(
			function ( $url, $args ) {
				unset( $url );
				$body = json_decode( (string) ( $args['body'] ?? '' ), true );
				if ( 'fr' === ( $body['target'] ?? '' ) ) {
					return $this->google_response( array( 'Laine', '<p>Laine chaude.</p>', 'Douce.' ) );
				}
				return $this->google_response( array( 'ऊन', '<p>नरम ऊन।</p>', 'मुलायम।' ) );
			}
		);
		$source_id = 0;
		$remember  = static function ( $post_id, $post ) use ( &$source_id ): void {
			if ( $post instanceof \WP_Post && 'post' === $post->post_type && 'Wool' === $post->post_title ) {
				$source_id = (int) $post_id;
			}
		};
		$unlink    = static function ( $post_id, $post_after, $post_before ) use ( &$source_id ): void {
			unset( $post_id, $post_before );
			if ( $source_id > 0 && $post_after instanceof \WP_Post && 'post' === $post_after->post_type && 'draft' === $post_after->post_status && in_array( $post_after->post_title, array( 'Laine', 'ऊन' ), true ) ) {
				PLL()->model->post->delete_language( $source_id );
			}
		};
		add_action( 'save_post', $remember, 20, 2 );
		add_action( 'post_updated', $unlink, 10, 3 );
		try {
			$before = $this->count_posts_of( 'post' );
			$p      = $this->make_post(
				'en',
				array(
					'post_title'   => 'Wool',
					'post_content' => '<p>Warm wool.</p>',
					'post_excerpt' => 'Soft.',
				)
			);
			$this->assertSame( $before + 1, $this->count_posts_of( 'post' ), 'Unlinked translation drafts are deleted, leaving only the source post.' );
			$this->assertSame( array(), $this->mt_calls, 'No created-translation hook fires for a deleted draft.' );
			clean_post_cache( $p );
		} finally {
			remove_action( 'save_post', $remember, 20 );
			remove_action( 'post_updated', $unlink, 10 );
		}
	}

	/**
	 * A stale legacy metabox save that resets the source's translation group is repaired on the
	 * following save without calling the provider again.
	 *
	 * @spec MT-15, MT-16
	 */
	public function test_mt_auto_translate_restores_links_after_a_stale_metabox_save(): void {
		$this->boot_mt(
			true,
			array(
				'provider'       => 'google',
				'auto_translate' => true,
			),
			'test-key'
		);
		$this->assertSame( 'mt', $this->mt_module()->id() );
		$this->login();
		$this->mock_http(
			function ( $url, $args ) {
				unset( $url );
				$body = json_decode( (string) ( $args['body'] ?? '' ), true );
				if ( 'fr' === ( $body['target'] ?? '' ) ) {
					return $this->google_response( array( 'Laine', '<p>Laine chaude.</p>', 'Douce.' ) );
				}
				return $this->google_response( array( 'ऊन', '<p>नरम ऊन।</p>', 'मुलायम।' ) );
			}
		);
		$p     = $this->make_post(
			'en',
			array(
				'post_title'   => 'Wool',
				'post_content' => '<p>Warm wool.</p>',
				'post_excerpt' => 'Soft.',
			)
		);
		$group = $this->group_of( $p );
		$this->assertSame( array( 'en', 'fr', 'ne' ), array_keys( $group ) );
		$fr = (int) $group['fr'];
		$ne = (int) $group['ne'];

		// Mimic Polylang's legacy block-editor metabox save using translation fields captured before the
		// REST save created the drafts, then the post update that follows in the same request.
		PLL()->model->post->save_translations(
			$p,
			array(
				'fr' => 0,
				'ne' => 0,
			)
		);
		wp_update_post( array( 'ID' => $p ) );

		$restored = $this->group_of( $p );
		$this->assertSame( array( 'en', 'fr', 'ne' ), array_keys( $restored ), 'The same-field save restores the auto-created links.' );
		$this->assertSame( $fr, (int) $restored['fr'] );
		$this->assertSame( $ne, (int) $restored['ne'] );
		$fr_group = pll_get_post_translations( $fr );
		$ne_group = pll_get_post_translations( $ne );
		$this->assertSame( $p, (int) ( $fr_group['en'] ?? 0 ), 'The French draft links back to the source.' );
		$this->assertSame( $p, (int) ( $ne_group['en'] ?? 0 ), 'The Nepali draft links back to the source.' );
		$this->assertSame( $fr, (int) ( $fr_group['fr'] ?? 0 ) );
		$this->assertSame( $ne, (int) ( $ne_group['ne'] ?? 0 ) );
		$this->assertCount( 2, $this->http, 'Repairing links makes no new provider request.' );
	}

	/**
	 * The settings tab renders as text for the usage-line assertion.
	 */
	private function render_mt_settings_text(): string {
		ob_start();
		$this->mt_module()->render_settings( Options::module_settings( $this->mt_module() ), 'cfpll_settings[mt]' );
		return $this->text( (string) ob_get_clean() );
	}

	/**
	 * Off by default and held back by Pro.
	 *
	 * @spec MT-12
	 * @group coexistence
	 */
	public function test_mt_coexistence_off_by_default_and_pro(): void {
		$this->assertSame( 'mt', $this->mt_module()->id() );
		$builtin = array_values( array_filter( \CompanionForPolylang\Modules\Registry::builtin(), static fn( $m ) => 'mt' === $m->id() ) );
		$this->assertCount( 1, $builtin );
		$this->assertTrue( $builtin[0]->overlaps_pro() );

		delete_option( Options::OPTION_NAME );
		$off = new Plugin();
		$off->boot();
		$this->assertNotContains( 'mt', $off->registry()->booted(), 'Off by default.' );
		$this->login();
		$this->assertSame( '', $this->mt_key( 'post' ), 'With the module off there is no action.' );

		$pro = new Plugin();
		$this->assertNotContains( 'mt', $pro->registry()->boot( array( 'mt' => true ), Dependency::PRO_ACTIVE, $pro->adapter() ), 'Held back while Pro is active.' );

		$this->boot_mt( true, array( 'provider' => 'google' ), 'test-key' );
		$this->login();
		$this->assertNotSame( '', $this->mt_key( 'post' ), 'Control: on with a key, the action exists.' );
	}

	/**
	 * No HTTP request or module query on ordinary requests; the secret is not autoloaded.
	 *
	 * @spec MT-14
	 * @group performance
	 */
	public function test_mt_cost_and_secret_autoload(): void {
		$plugin = $this->boot_mt( true, array( 'provider' => 'google' ), 'test-key' );
		$this->assertSame( 'mt', $this->mt_module()->id() );
		$this->assertContains( 'mt', $plugin->registry()->booted() );
		global $wpdb;
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Options::SECRETS_NAME ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertContains( $autoload, array( 'no', 'off' ) );

		$p = $this->make_post( 'en' );
		$this->login();
		$this->http = array();
		$this->mock_http(
			function ( $url, $args ) {
				unset( $url, $args );
				return $this->google_response( array( 'T', 'C', 'E' ) );
			}
		);

		$queries = $this->our_queries(
			function () use ( $p ): void {
				$this->front_end_request( $p );
				set_current_screen( 'edit-post' );
				do_action( 'load-edit.php' );
				apply_filters( 'bulk_actions-edit-post', array() );
			}
		);

		$this->assertSame( array(), $queries, 'Ordinary requests add no module query.' );
		$this->assertSame( array(), $this->http, 'Ordinary requests make no provider request.' );
	}
}
