<?php
/**
 * Builds and removes the SLUG fixture site on the wp-env development site. Run through WP-CLI:
 *
 *   wp eval-file wp-content/plugins/companion-for-polylang/tests/e2e/sites/slug-setup.php <command> [value]
 *
 * Commands:
 *   setup               Installs the fixture must-use plugin, saves the current settings, sets
 *                       pretty permalinks, Polylang directory mode with hide_default off and
 *                       blog_public on, creates the fixture content and stores the SLUG settings
 *                       (module on). Prints "ok".
 *   teardown            Deletes the content and the must-use plugin and restores what setup saved.
 *   x_default <value>   Sets the SLUG `x_default` setting.
 *   hide_default <0|1>  Sets Polylang's hide_default.
 *   module <0|1>        Switches the SLUG module.
 * Every command clears the stored rewrite rules, so the next page request rebuilds them from the
 * new state (this process booted with the old one).
 *
 * @package CompanionForPolylang
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Test-only CLI script.

$cfpll_e2e_backup = 'cfpll_e2e_slug_backup';
$cfpll_e2e_mu     = WPMU_PLUGIN_DIR . '/cfpll-e2e-slug-site.php';
$cfpll_e2e_args   = isset( $args ) && is_array( $args ) ? $args : array();
$cfpll_e2e_cmd    = $cfpll_e2e_args[0] ?? '';
$cfpll_e2e_value  = $cfpll_e2e_args[1] ?? '';

/**
 * Sets one Polylang option, both stored and in memory (Polylang may save its in-memory options).
 *
 * @param string $key   Option key.
 * @param mixed  $value Value.
 */
function cfpll_e2e_polylang_option( string $key, $value ): void {
	$options         = get_option( 'polylang', array() );
	$options         = is_array( $options ) ? $options : array();
	$options[ $key ] = $value;
	update_option( 'polylang', $options );
	if ( function_exists( 'PLL' ) && PLL() instanceof PLL_Base ) {
		PLL()->options[ $key ] = $value;
	}
}

/**
 * Updates one key of the SLUG settings or the SLUG switch.
 *
 * @param string|null $key   Key under `cfpll_settings[slug]`, or null for the switch.
 * @param mixed       $value Value.
 */
function cfpll_e2e_slug_setting( ?string $key, $value ): void {
	$settings = get_option( 'cfpll_settings', array() );
	$settings = is_array( $settings ) ? $settings : array();
	if ( null === $key ) {
		$settings['modules']         = isset( $settings['modules'] ) && is_array( $settings['modules'] ) ? $settings['modules'] : array();
		$settings['modules']['slug'] = (bool) $value;
	} else {
		$settings['slug']         = isset( $settings['slug'] ) && is_array( $settings['slug'] ) ? $settings['slug'] : array();
		$settings['slug'][ $key ] = $value;
	}
	update_option( 'cfpll_settings', $settings );
}

/**
 * Ids of the fixture objects, created by setup.
 *
 * @return array{posts: int[], terms: int[]}
 */
function cfpll_e2e_slug_objects(): array {
	$posts = get_posts(
		array(
			'post_type'   => 'product',
			'post_status' => 'any',
			'numberposts' => -1,
			'fields'      => 'ids',
			'lang'        => '',
		)
	);
	$terms = get_terms(
		array(
			'taxonomy'   => 'product_cat',
			'hide_empty' => false,
			'fields'     => 'ids',
			'lang'       => '',
		)
	);
	return array(
		'posts' => array_map( 'intval', (array) $posts ),
		'terms' => is_array( $terms ) ? array_map( 'intval', $terms ) : array(),
	);
}

/**
 * Deletes every product and product category.
 */
function cfpll_e2e_slug_delete_objects(): void {
	$objects = cfpll_e2e_slug_objects();
	foreach ( $objects['posts'] as $id ) {
		wp_delete_post( $id, true );
	}
	foreach ( $objects['terms'] as $id ) {
		wp_delete_term( $id, 'product_cat' );
	}
}

switch ( $cfpll_e2e_cmd ) {
	case 'setup':
		if ( false === get_option( $cfpll_e2e_backup ) ) {
			update_option(
				$cfpll_e2e_backup,
				array(
					'cfpll_settings'      => get_option( 'cfpll_settings', null ),
					'polylang'            => get_option( 'polylang', null ),
					'blog_public'         => get_option( 'blog_public', null ),
					'permalink_structure' => get_option( 'permalink_structure', null ),
				),
				false
			);
		}

		wp_mkdir_p( WPMU_PLUGIN_DIR );
		copy( __DIR__ . '/slug-site.php', $cfpll_e2e_mu );
		require_once $cfpll_e2e_mu;
		cfpll_e2e_slug_register(); // `init` already ran in this process.
		if ( isset( PLL()->model->cache ) && is_object( PLL()->model->cache ) && method_exists( PLL()->model->cache, 'clean' ) ) {
			PLL()->model->cache->clean();
		}

		update_option( 'permalink_structure', '/%postname%/' );
		update_option( 'blog_public', '1' );
		cfpll_e2e_polylang_option( 'force_lang', 1 );
		cfpll_e2e_polylang_option( 'hide_default', false );

		cfpll_e2e_slug_delete_objects();
		$cfpll_e2e_posts = array();
		$cfpll_e2e_terms = array();
		foreach ( array(
			'en' => array( 'chair', 'Chair', 'chairs', 'Chairs' ),
			'fr' => array( 'chaise', 'Chaise', 'chaises', 'Chaises' ),
			'ne' => array( 'kursi', 'Kursi', 'kursiharu', 'Kursiharu' ),
		) as $cfpll_e2e_lang => $cfpll_e2e_names ) {
			$cfpll_e2e_term = wp_insert_term( $cfpll_e2e_names[3], 'product_cat', array( 'slug' => $cfpll_e2e_names[2] ) );
			if ( is_wp_error( $cfpll_e2e_term ) ) {
				WP_CLI::error( $cfpll_e2e_term->get_error_message() );
			}
			pll_set_term_language( (int) $cfpll_e2e_term['term_id'], $cfpll_e2e_lang );
			$cfpll_e2e_terms[ $cfpll_e2e_lang ] = (int) $cfpll_e2e_term['term_id'];

			$cfpll_e2e_post = wp_insert_post(
				array(
					'post_type'    => 'product',
					'post_name'    => $cfpll_e2e_names[0],
					'post_title'   => $cfpll_e2e_names[1],
					'post_content' => $cfpll_e2e_names[1],
					'post_status'  => 'publish',
				),
				true
			);
			if ( is_wp_error( $cfpll_e2e_post ) ) {
				WP_CLI::error( $cfpll_e2e_post->get_error_message() );
			}
			pll_set_post_language( $cfpll_e2e_post, $cfpll_e2e_lang );
			wp_set_object_terms( $cfpll_e2e_post, array( $cfpll_e2e_terms[ $cfpll_e2e_lang ] ), 'product_cat' );
			$cfpll_e2e_posts[ $cfpll_e2e_lang ] = $cfpll_e2e_post;
		}
		pll_save_post_translations( $cfpll_e2e_posts );
		pll_save_term_translations( $cfpll_e2e_terms );

		$cfpll_e2e_settings            = get_option( 'cfpll_settings', array() );
		$cfpll_e2e_settings            = is_array( $cfpll_e2e_settings ) ? $cfpll_e2e_settings : array();
		$cfpll_e2e_settings['modules'] = array_merge( (array) ( $cfpll_e2e_settings['modules'] ?? array() ), array( 'slug' => true ) );
		$cfpll_e2e_settings['slug']    = array(
			'bases'     => array(
				'post_type:product'    => array( 'fr' => 'produits' ),
				'taxonomy:product_cat' => array( 'fr' => 'categorie-produit' ),
			),
			'x_default' => 'polylang',
		);
		update_option( 'cfpll_settings', $cfpll_e2e_settings );
		break;

	case 'teardown':
		cfpll_e2e_slug_delete_objects();
		if ( file_exists( $cfpll_e2e_mu ) ) {
			unlink( $cfpll_e2e_mu );
		}
		$cfpll_e2e_saved = get_option( $cfpll_e2e_backup );
		if ( is_array( $cfpll_e2e_saved ) ) {
			foreach ( $cfpll_e2e_saved as $cfpll_e2e_name => $cfpll_e2e_old ) {
				if ( null === $cfpll_e2e_old ) {
					delete_option( $cfpll_e2e_name );
				} else {
					update_option( $cfpll_e2e_name, $cfpll_e2e_old );
				}
			}
			if ( is_array( $cfpll_e2e_saved['polylang'] ?? null ) && function_exists( 'PLL' ) && PLL() instanceof PLL_Base ) {
				foreach ( array( 'force_lang', 'hide_default' ) as $cfpll_e2e_key ) {
					if ( array_key_exists( $cfpll_e2e_key, $cfpll_e2e_saved['polylang'] ) ) {
						PLL()->options[ $cfpll_e2e_key ] = $cfpll_e2e_saved['polylang'][ $cfpll_e2e_key ];
					}
				}
			}
			delete_option( $cfpll_e2e_backup );
		}
		break;

	case 'x_default':
		cfpll_e2e_slug_setting( 'x_default', $cfpll_e2e_value );
		break;

	case 'hide_default':
		cfpll_e2e_polylang_option( 'hide_default', '1' === $cfpll_e2e_value );
		break;

	case 'module':
		cfpll_e2e_slug_setting( null, '1' === $cfpll_e2e_value );
		break;

	default:
		WP_CLI::error( "Unknown command: {$cfpll_e2e_cmd}" );
}

delete_option( 'rewrite_rules' );
echo "ok\n";
