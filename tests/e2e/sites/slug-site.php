<?php
/**
 * Plugin Name: Companion for Polylang E2E: SLUG fixture site
 * Description: Test-only must-use plugin, installed and removed by tests/e2e/sites/slug-setup.php.
 *
 * Registers the fixture types of docs/specs/slug.md and prints Polylang's language switcher.
 *
 * @package CompanionForPolylang
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers `product` (rewrite slug `products`, archive on), `product_cat` (`product-category`) and
 * `book` (rewrite slug `book`, docs/specs/slug-share-posts.md).
 */
function cfpll_e2e_slug_register(): void {
	if ( ! post_type_exists( 'product' ) ) {
		register_post_type(
			'product',
			array(
				'label'       => 'Products',
				'public'      => true,
				'has_archive' => true,
				'rewrite'     => array( 'slug' => 'products' ),
			)
		);
	}
	if ( ! post_type_exists( 'book' ) ) {
		register_post_type(
			'book',
			array(
				'label'   => 'Books',
				'public'  => true,
				'rewrite' => array( 'slug' => 'book' ),
			)
		);
	}
	if ( ! taxonomy_exists( 'product_cat' ) ) {
		register_taxonomy(
			'product_cat',
			'product',
			array(
				'label'        => 'Product categories',
				'public'       => true,
				'hierarchical' => true,
				'rewrite'      => array( 'slug' => 'product-category' ),
			)
		);
	}
}
add_action( 'init', 'cfpll_e2e_slug_register', 0 );

add_filter(
	'pll_get_post_types',
	static function ( $types ) {
		return array_merge(
			(array) $types,
			array(
				'product' => 'product',
				'book'    => 'book',
			)
		);
	}
);
add_filter(
	'pll_get_taxonomies',
	static function ( $taxonomies ) {
		return array_merge( (array) $taxonomies, array( 'product_cat' => 'product_cat' ) );
	}
);

// Neither default theme prints a language switcher; tests read this one.
add_action(
	'wp_footer',
	static function () {
		if ( ! function_exists( 'pll_the_languages' ) ) {
			return;
		}
		echo '<ul class="cfpll-e2e-switcher">';
		pll_the_languages(
			array(
				'show_wrapper'  => false,
				'show_labels'   => 'names',
				'hide_if_empty' => false,
				'hide_current'  => false,
			)
		);
		echo '</ul>';
	}
);
