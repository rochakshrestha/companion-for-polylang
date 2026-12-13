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
 *   share <0|1>         Sets the SLUG `share_slugs` setting (off removes the key).
 *   shared              Creates the shared-slug content of docs/specs/slug-share.md: pages
 *                       `contact` in en and fr, and product categories `tables` in en and fr
 *                       (holding `chair` and `chaise`), each pair linked as translations. Each
 *                       French object is saved with the shared slug once it has its language, so
 *                       its slug is `contact` / `tables` only when sharing works. Run it after
 *                       `share 1`, in its own process, so the module boots with sharing on.
 *   shared_posts        Creates the shared-slug content of docs/specs/slug-share-posts.md: posts
 *                       `shared-post` (en "Shared post", fr "Article partagé") and books
 *                       `shared-book` (en "Shared book", fr "Livre partagé"), dated 2026-01-15,
 *                       each pair linked as translations. Same rules as `shared`: run it after
 *                       `share 1`, in its own process.
 *   book_base <0|1>     Stores (1) or removes (0) the French `book` base `livre`.
 *   permalinks <value>  Sets the permalink structure (teardown restores it).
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
 * Deletes every product and product category, and the pages, posts and books created by `shared`
 * and `shared_posts`.
 */
function cfpll_e2e_slug_delete_objects(): void {
	$objects = cfpll_e2e_slug_objects();
	$pages   = get_posts(
		array(
			'post_type'   => array( 'page', 'post', 'book' ),
			'post_status' => 'any',
			'numberposts' => -1,
			'fields'      => 'ids',
			'lang'        => '',
			'meta_key'    => '_cfpll_e2e_slug', // phpcs:ignore WordPress.DB.SlowDBQuery -- Test-only.
		)
	);
	foreach ( array_merge( $objects['posts'], array_map( 'intval', (array) $pages ) ) as $id ) {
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

	case 'share':
		$cfpll_e2e_settings = get_option( 'cfpll_settings', array() );
		$cfpll_e2e_settings = is_array( $cfpll_e2e_settings ) ? $cfpll_e2e_settings : array();
		if ( '1' === $cfpll_e2e_value ) {
			$cfpll_e2e_settings['slug']['share_slugs'] = true;
		} else {
			unset( $cfpll_e2e_settings['slug']['share_slugs'] );
		}
		update_option( 'cfpll_settings', $cfpll_e2e_settings );
		break;

	case 'shared':
		$cfpll_e2e_pages = array();
		foreach ( array(
			'en' => 'Contact us',
			'fr' => 'Nous contacter',
		) as $cfpll_e2e_lang => $cfpll_e2e_title ) {
			$cfpll_e2e_page = wp_insert_post(
				array(
					'post_type'    => 'page',
					'post_name'    => 'cfpll-e2e-placeholder-' . $cfpll_e2e_lang,
					'post_title'   => $cfpll_e2e_title,
					'post_content' => $cfpll_e2e_title,
					'post_status'  => 'publish',
					'meta_input'   => array( '_cfpll_e2e_slug' => '1' ),
				),
				true
			);
			if ( is_wp_error( $cfpll_e2e_page ) ) {
				WP_CLI::error( $cfpll_e2e_page->get_error_message() );
			}
			pll_set_post_language( $cfpll_e2e_page, $cfpll_e2e_lang );
			$cfpll_e2e_pages[ $cfpll_e2e_lang ] = $cfpll_e2e_page;
			pll_save_post_translations( $cfpll_e2e_pages );
			wp_update_post(
				array(
					'ID'        => $cfpll_e2e_page,
					'post_name' => 'contact',
				)
			);
		}

		$cfpll_e2e_terms = array();
		foreach ( array(
			'en' => array( 'Tables', 'chair' ),
			'fr' => array( 'Tables FR', 'chaise' ),
		) as $cfpll_e2e_lang => $cfpll_e2e_names ) {
			// What Polylang's term form tells it: the language of the term being inserted.
			$cfpll_e2e_known = static function ( $found ) use ( $cfpll_e2e_lang ) {
				return $found instanceof PLL_Language ? $found : PLL()->model->get_language( $cfpll_e2e_lang );
			};
			add_filter( 'pll_inserted_term_language', $cfpll_e2e_known, 5 );
			$cfpll_e2e_term = wp_insert_term( $cfpll_e2e_names[0], 'product_cat', array( 'slug' => 'tables' ) );
			remove_filter( 'pll_inserted_term_language', $cfpll_e2e_known, 5 );
			if ( is_wp_error( $cfpll_e2e_term ) ) {
				WP_CLI::error( $cfpll_e2e_term->get_error_message() );
			}
			pll_set_term_language( (int) $cfpll_e2e_term['term_id'], $cfpll_e2e_lang );
			$cfpll_e2e_terms[ $cfpll_e2e_lang ] = (int) $cfpll_e2e_term['term_id'];

			$cfpll_e2e_product = get_posts(
				array(
					'post_type'   => 'product',
					'name'        => $cfpll_e2e_names[1],
					'numberposts' => 1,
					'fields'      => 'ids',
					'lang'        => '',
				)
			);
			if ( array() === $cfpll_e2e_product ) {
				WP_CLI::error( "Run setup first: no product {$cfpll_e2e_names[1]}." );
			}
			wp_set_object_terms( (int) $cfpll_e2e_product[0], array( $cfpll_e2e_terms[ $cfpll_e2e_lang ] ), 'product_cat', true );
		}
		pll_save_term_translations( $cfpll_e2e_terms );
		break;

	case 'shared_posts':
		foreach ( array(
			'post' => array(
				'shared-post',
				array(
					'en' => 'Shared post',
					'fr' => 'Article partagé',
				),
			),
			'book' => array(
				'shared-book',
				array(
					'en' => 'Shared book',
					'fr' => 'Livre partagé',
				),
			),
		) as $cfpll_e2e_type => $cfpll_e2e_pair ) {
			$cfpll_e2e_ids = array();
			foreach ( $cfpll_e2e_pair[1] as $cfpll_e2e_lang => $cfpll_e2e_title ) {
				$cfpll_e2e_id = wp_insert_post(
					array(
						'post_type'    => $cfpll_e2e_type,
						'post_name'    => 'cfpll-e2e-placeholder-' . $cfpll_e2e_type . '-' . $cfpll_e2e_lang,
						'post_title'   => $cfpll_e2e_title,
						'post_content' => $cfpll_e2e_title,
						'post_status'  => 'publish',
						'post_date'    => '2026-01-15 10:00:00',
						'meta_input'   => array( '_cfpll_e2e_slug' => '1' ),
					),
					true
				);
				if ( is_wp_error( $cfpll_e2e_id ) ) {
					WP_CLI::error( $cfpll_e2e_id->get_error_message() );
				}
				pll_set_post_language( $cfpll_e2e_id, $cfpll_e2e_lang );
				$cfpll_e2e_ids[ $cfpll_e2e_lang ] = $cfpll_e2e_id;
				pll_save_post_translations( $cfpll_e2e_ids );
				wp_update_post(
					array(
						'ID'        => $cfpll_e2e_id,
						'post_name' => $cfpll_e2e_pair[0],
					)
				);
			}
		}
		break;

	case 'book_base':
		$cfpll_e2e_settings = get_option( 'cfpll_settings', array() );
		$cfpll_e2e_settings = is_array( $cfpll_e2e_settings ) ? $cfpll_e2e_settings : array();
		if ( '1' === $cfpll_e2e_value ) {
			$cfpll_e2e_settings['slug']['bases']['post_type:book'] = array( 'fr' => 'livre' );
		} else {
			unset( $cfpll_e2e_settings['slug']['bases']['post_type:book'] );
		}
		update_option( 'cfpll_settings', $cfpll_e2e_settings );
		break;

	case 'permalinks':
		update_option( 'permalink_structure', $cfpll_e2e_value );
		break;

	default:
		WP_CLI::error( "Unknown command: {$cfpll_e2e_cmd}" );
}

delete_option( 'rewrite_rules' );
echo "ok\n";
