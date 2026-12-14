<?php
/**
 * Fixture additions of docs/specs/acf-gallery-clone-options.md: clone fields and the options page.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Fixtures;

use CompanionForPolylang\Admin\Settings;
use CompanionForPolylang\Plugin;
use WPDieException;

/**
 * Adds to AcfSite (use both in the test class):
 * - field group `seo_group` (`seo_title` text, `seo_img` image ID) and `card_group` (`img` image ID,
 *   `caption` text), shown on no screen: they exist only to be cloned;
 * - on `post`: `seo` (seamless clone of seo_group, prefix_name off), `pseo` (seamless, prefix_name on),
 *   `card` (group clone of card_group, prefix_name on) and `plain` (group clone, prefix_name off);
 * - the options page `site` (`post_id` `options`, the default) with `footer_img` (image ID) and
 *   `footer_text` (text).
 *
 * Every test using it needs Secure Custom Fields (`@group scf`).
 */
trait AcfCloneOptionsSite {

	/**
	 * Polylang's current language before a test set it.
	 *
	 * @var \PLL_Language|null|false
	 */
	private $previous_curlang = false;

	/**
	 * Registers the clone groups, the options page and its field group, once per process.
	 */
	protected function register_clone_options_groups(): void {
		$this->assertTrue( function_exists( 'acf_add_local_field_group' ), 'Fixture: Secure Custom Fields is not loaded (run with CFPLL_TESTS_SCF=1).' );
		$this->assertTrue( function_exists( 'acf_add_options_page' ), 'Fixture: this SCF has no options pages.' );
		if ( acf_is_local_field_group( 'group_cfpll_clone' ) ) {
			return;
		}
		$nowhere = array(
			array(
				array(
					'param'    => 'post_type',
					'operator' => '==',
					'value'    => 'cfpll_nowhere',
				),
			),
		);
		$image   = static fn( string $key, string $name ): array => array(
			'key'           => $key,
			'name'          => $name,
			'label'         => $name,
			'type'          => 'image',
			'return_format' => 'id',
		);
		$text    = static fn( string $key, string $name ): array => array(
			'key'   => $key,
			'name'  => $name,
			'label' => $name,
			'type'  => 'text',
		);
		$clone   = static fn( string $key, string $name, string $group, string $display, int $prefix ): array => array(
			'key'          => $key,
			'name'         => $name,
			'label'        => $name,
			'type'         => 'clone',
			'clone'        => array( $group ),
			'display'      => $display,
			'layout'       => 'block',
			'prefix_label' => 0,
			'prefix_name'  => $prefix,
		);

		acf_add_local_field_group(
			array(
				'key'      => 'group_cfpll_seo',
				'title'    => 'seo_group',
				'fields'   => array( $text( 'field_seo_title', 'seo_title' ), $image( 'field_seo_img', 'seo_img' ) ),
				'location' => $nowhere,
			)
		);
		acf_add_local_field_group(
			array(
				'key'      => 'group_cfpll_card',
				'title'    => 'card_group',
				'fields'   => array( $image( 'field_card_img', 'img' ), $text( 'field_card_caption', 'caption' ) ),
				'location' => $nowhere,
			)
		);
		acf_add_local_field_group(
			array(
				'key'      => 'group_cfpll_clone',
				'title'    => 'CFPLL clone fixture',
				'fields'   => array(
					$clone( 'field_seo', 'seo', 'group_cfpll_seo', 'seamless', 0 ),
					$clone( 'field_pseo', 'pseo', 'group_cfpll_seo', 'seamless', 1 ),
					$clone( 'field_card', 'card', 'group_cfpll_card', 'group', 1 ),
					$clone( 'field_plain', 'plain', 'group_cfpll_card', 'group', 0 ),
				),
				'location' => array(
					array(
						array(
							'param'    => 'post_type',
							'operator' => '==',
							'value'    => 'post',
						),
					),
				),
			)
		);

		acf_add_options_page(
			array(
				'page_title' => 'Site',
				'menu_title' => 'Site',
				'menu_slug'  => 'site',
				'capability' => 'manage_options',
			)
		);
		acf_add_local_field_group(
			array(
				'key'      => 'group_cfpll_site',
				'title'    => 'Site options',
				'fields'   => array( $image( 'field_footer_img', 'footer_img' ), $text( 'field_footer_text', 'footer_text' ) ),
				'location' => array(
					array(
						array(
							'param'    => 'options_page',
							'operator' => '==',
							'value'    => 'site',
						),
					),
				),
			)
		);

		$this->assertSame( 'clone', acf_get_field( 'field_card' )['type'] ?? null, 'Fixture: the clone group did not register.' );
		$this->assertSame( 'options', acf_get_options_page( 'site' )['post_id'] ?? null, 'Fixture: the options page did not register with post_id "options".' );
	}

	/**
	 * Sets Polylang's current language, as the admin language filter or a front-end request does.
	 *
	 * @param string|null $slug Language slug, or null for "all languages".
	 */
	protected function set_language( ?string $slug ): void {
		if ( false === $this->previous_curlang ) {
			$this->previous_curlang = PLL()->curlang ?? null;
		}
		PLL()->curlang = null === $slug ? null : PLL()->model->get_language( $slug );
		if ( null !== $slug ) {
			$this->assertSame( $slug, pll_current_language(), "Fixture: the current language is not {$slug}." );
		} else {
			$this->assertFalse( pll_current_language(), 'Fixture: "all languages" is not set.' );
		}
		acf_get_store( 'values' )->reset();
	}

	/**
	 * Restores Polylang's current language. Call from tear_down().
	 */
	protected function restore_language(): void {
		if ( false !== $this->previous_curlang ) {
			PLL()->curlang          = $this->previous_curlang;
			$this->previous_curlang = false;
		}
	}

	/**
	 * Saves the options page `site` the way ACF's API does (`update_field( …, 'option' )`).
	 *
	 * @param array<string, mixed> $values Field key => value.
	 */
	protected function save_site( array $values ): void {
		foreach ( $values as $key => $value ) {
			update_field( $key, $value, 'option' );
		}
		acf_get_store( 'values' )->reset();
	}

	/**
	 * An option row as stored, or null when it does not exist.
	 *
	 * @param string $name Option name.
	 */
	protected static function option_row( string $name ): ?string {
		global $wpdb;
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM $wpdb->options WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return null === $value ? null : (string) $value;
	}

	/**
	 * Names of the option rows that start with a prefix.
	 *
	 * @param string $prefix Prefix, e.g. `options_fr_`.
	 * @return string[]
	 */
	protected static function option_names( string $prefix ): array {
		global $wpdb;
		return array_map( 'strval', $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM $wpdb->options WHERE option_name LIKE %s ORDER BY option_name", $wpdb->esc_like( $prefix ) . '%' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Runs a callback and puts every hook back as it was, so a later boot in the same test starts clean.
	 *
	 * @param callable $run Callback.
	 * @return mixed What the callback returns.
	 */
	protected static function with_hooks_restored( callable $run ) {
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
			acf_get_store( 'values' )->reset();
		}
	}

	/**
	 * Posts the options page form of `site` through the handler of SCF or ACF PRO as the current user.
	 *
	 * @param array<string, mixed>  $values Field key => value, as `acf[...]`.
	 * @param array<string, string> $extra  Other request parameters.
	 * @return string `saved` (the handler redirected after the save), `denied` or `shown` (no save).
	 */
	protected function submit_site( array $values, array $extra = array() ): string {
		$this->load_options_page_handler();
		// SCF's handler checks the page's capability itself. ACF PRO's relies on WordPress, which checks
		// it in wp-admin/admin.php before the handler runs, so the check is made here for ACF PRO.
		$file = (string) ( new \ReflectionClass( 'acf_admin_options_page' ) )->getFileName();
		if ( str_contains( wp_normalize_path( $file ), '/pro/admin/' ) && ! current_user_can( acf_get_options_page( 'site' )['capability'] ) ) {
			return 'denied';
		}
		$GLOBALS['plugin_page'] = 'site'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the admin page being loaded.
		$_POST                  = array_merge(
			$extra,
			array(
				'_acf_nonce'   => wp_create_nonce( 'options' ),
				'_acf_post_id' => 'options',
				'acf'          => $values,
			)
		);
		$_REQUEST               = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the test builds the request.
		$throw                  = static function () {
			throw new \RuntimeException( 'cfpll-test: redirected after the save' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a fixed test message.
		};
		add_filter( 'wp_redirect', $throw, PHP_INT_MAX );
		try {
			( new \acf_admin_options_page() )->admin_load();
			$result = 'shown';
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'cfpll-test: redirected after the save', $e->getMessage() );
			$result = 'saved';
		} catch ( WPDieException $e ) {
			$result = 'denied';
		} finally {
			remove_filter( 'wp_redirect', $throw, PHP_INT_MAX );
			$_POST    = array();
			$_REQUEST = array();
			acf_get_store( 'values' )->reset();
		}
		return $result;
	}

	/**
	 * Loads the options page handler, which SCF and ACF PRO keep in different files. Neither includes
	 * it outside the admin.
	 */
	protected function load_options_page_handler(): void {
		if ( ! class_exists( 'acf_admin_options_page' ) ) {
			$scf = 'includes/admin/class-acf-admin-options-page.php';
			acf_include( is_file( acf_get_path( $scf ) ) ? $scf : 'pro/admin/admin-options-page.php' );
		}
		$this->assertTrue( class_exists( 'acf_admin_options_page' ), 'Fixture: the options page handler is not loaded.' );
	}

	/**
	 * The admin notices printed on the options page `site`.
	 */
	protected function site_notices(): string {
		set_current_screen( 'toplevel_page_site' );
		$GLOBALS['plugin_page'] = 'site'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the admin page being shown.
		ob_start();
		do_action( 'admin_notices' );
		$notices = (string) ob_get_clean();
		set_current_screen( 'front' );
		unset( $GLOBALS['plugin_page'] );
		return $notices;
	}

	/**
	 * Whether Companion code outside the tests is on the current call stack, and the stack.
	 *
	 * @return array{0: bool, 1: string}
	 */
	protected static function companion_on_stack(): array {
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
	protected function attributed_queries( callable $run ): array {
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
	 * Queries issued from Companion code, each with its stack.
	 *
	 * @param array<int, array{sql: string, stack: string, ours: bool}> $queries Recorded queries.
	 * @return string[]
	 */
	protected function from_companion( array $queries ): array {
		$out = array();
		foreach ( $queries as $q ) {
			if ( $q['ours'] ) {
				$out[] = $q['sql'] . ' <- ' . $q['stack'];
			}
		}
		return $out;
	}

	/**
	 * The ACF module's settings for options-page values (docs/specs/acf-option-values.md).
	 *
	 * @param string               $mode `'language'` (ACF-20 to ACF-24) or `'shared'`.
	 * @param array<string, mixed> $more Other ACF module settings, e.g. `[ 'text_sync' => 'keep' ]`.
	 * @return array<string, mixed> Top-level settings for boot_acf()'s `$extra`.
	 */
	protected static function option_values( string $mode, array $more = array() ): array {
		return array( 'acf' => array_merge( $more, array( 'option_values' => $mode ) ) );
	}

	/**
	 * Per-language option values, as ACF-20 to ACF-24 require since acf-option-values.md.
	 *
	 * @return array<string, mixed> Top-level settings for boot_acf()'s `$extra`.
	 */
	protected static function per_language(): array {
		return self::option_values( 'language' );
	}

	/**
	 * A language's name as Polylang stores it, escaped as a notice prints it.
	 *
	 * @param string $slug Language slug.
	 */
	protected function language_name( string $slug ): string {
		$language = PLL()->model->get_language( $slug );
		$this->assertNotFalse( $language, "Fixture: no language {$slug}." );
		return esc_html( $language->name );
	}

	/**
	 * What an administrator sees on the ACF tab of Companion's settings (`admin.php?page=cfpll&tab=acf`):
	 * the admin notices of that screen, then the page itself, rendered with the booted plugin.
	 */
	protected function acf_tab_view(): string {
		$_GET['tab']            = 'acf'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		$GLOBALS['plugin_page'] = Settings::PAGE_SLUG; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the admin page being shown.
		set_current_screen( 'languages_page_' . Settings::PAGE_SLUG );
		ob_start();
		do_action( 'admin_notices' );
		( new Settings( $this->acf_plugin ?? new Plugin() ) )->render();
		$html = (string) ob_get_clean();
		set_current_screen( 'front' );
		unset( $_GET['tab'], $GLOBALS['plugin_page'] );
		return $html;
	}

	/**
	 * Deletes every option row of a language's options page values (`options_<lang>_…` and references).
	 *
	 * @param string $slug Language slug.
	 */
	protected static function delete_language_rows( string $slug ): void {
		foreach ( array_merge( self::option_names( "options_{$slug}_" ), self::option_names( "_options_{$slug}_" ) ) as $name ) {
			delete_option( $name );
		}
	}
}
