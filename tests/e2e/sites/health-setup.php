<?php
/**
 * Builds and removes the HEALTH fixture site on the wp-env development site. Run through WP-CLI:
 *
 *   wp eval-file wp-content/plugins/companion-for-polylang/tests/e2e/sites/health-setup.php <command>
 *
 * Commands:
 *   setup     Installs the loopback must-use plugin (health-loopback.php), saves the current settings, sets
 *             pretty permalinks, Polylang directory mode with hide_default off and blog_public on, creates
 *             three posts translated into en, fr and ne (the most recently modified, so they are HEALTH's
 *             whole post sample) and switches HEALTH on. Prints "ok".
 *   teardown  Deletes the posts and the must-use plugin and restores what setup saved. Prints "ok".
 *
 * @package CompanionForPolylang
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Test-only CLI script.

$cfpll_e2e_backup = 'cfpll_e2e_health_backup';
$cfpll_e2e_mu     = WPMU_PLUGIN_DIR . '/cfpll-e2e-health-loopback.php';
$cfpll_e2e_args   = isset( $args ) && is_array( $args ) ? $args : array();
$cfpll_e2e_cmd    = $cfpll_e2e_args[0] ?? '';

/**
 * Sets one Polylang option, both stored and in memory (Polylang may save its in-memory options).
 *
 * @param string $key   Option key.
 * @param mixed  $value Value.
 */
function cfpll_e2e_health_polylang_option( string $key, $value ): void {
	$options         = get_option( 'polylang', array() );
	$options         = is_array( $options ) ? $options : array();
	$options[ $key ] = $value;
	update_option( 'polylang', $options );
	if ( function_exists( 'PLL' ) && PLL() instanceof PLL_Base ) {
		PLL()->options[ $key ] = $value;
	}
}

/**
 * Deletes the fixture posts.
 */
function cfpll_e2e_health_delete_posts(): void {
	$ids = get_posts(
		array(
			'post_type'      => 'post',
			'post_status'    => 'any',
			'meta_key'       => '_cfpll_e2e_health', // phpcs:ignore WordPress.DB.SlowDBQuery -- test-only, a handful of posts.
			'fields'         => 'ids',
			'posts_per_page' => -1,
			'lang'           => '',
		)
	);
	foreach ( $ids as $id ) {
		wp_delete_post( (int) $id, true );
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
		copy( __DIR__ . '/health-loopback.php', $cfpll_e2e_mu );

		update_option( 'permalink_structure', '/%postname%/' );
		update_option( 'blog_public', '1' );
		cfpll_e2e_health_polylang_option( 'force_lang', 1 );
		cfpll_e2e_health_polylang_option( 'hide_default', false );
		delete_option( 'rewrite_rules' );

		cfpll_e2e_health_delete_posts();
		foreach ( array( 1, 2, 3 ) as $cfpll_e2e_i ) {
			$cfpll_e2e_group = array();
			foreach ( array(
				'en' => 'Health check',
				'fr' => 'Vérification',
				'ne' => 'जाँच',
			) as $cfpll_e2e_lang => $cfpll_e2e_title ) {
				$cfpll_e2e_post = wp_insert_post(
					array(
						'post_title'   => $cfpll_e2e_title . ' ' . $cfpll_e2e_i,
						'post_content' => $cfpll_e2e_title,
						'post_status'  => 'publish',
						'meta_input'   => array( '_cfpll_e2e_health' => '1' ),
					),
					true
				);
				if ( is_wp_error( $cfpll_e2e_post ) ) {
					WP_CLI::error( $cfpll_e2e_post->get_error_message() );
				}
				pll_set_post_language( $cfpll_e2e_post, $cfpll_e2e_lang );
				$cfpll_e2e_group[ $cfpll_e2e_lang ] = $cfpll_e2e_post;
			}
			pll_save_post_translations( $cfpll_e2e_group );
		}

		$cfpll_e2e_settings            = get_option( 'cfpll_settings', array() );
		$cfpll_e2e_settings            = is_array( $cfpll_e2e_settings ) ? $cfpll_e2e_settings : array();
		$cfpll_e2e_settings['modules'] = array_merge( (array) ( $cfpll_e2e_settings['modules'] ?? array() ), array( 'health' => true ) );
		update_option( 'cfpll_settings', $cfpll_e2e_settings );
		delete_transient( 'cfpll_health_last' );
		break;

	case 'teardown':
		cfpll_e2e_health_delete_posts();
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
		delete_option( 'rewrite_rules' );
		delete_transient( 'cfpll_health_last' );
		break;

	default:
		WP_CLI::error( 'Unknown command: ' . $cfpll_e2e_cmd );
}

echo "ok\n";
