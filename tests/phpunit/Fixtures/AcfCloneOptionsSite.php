<?php
/**
 * Fixture additions of docs/specs/acf-gallery-clone-options.md: clone fields and the options page.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Fixtures;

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
}
