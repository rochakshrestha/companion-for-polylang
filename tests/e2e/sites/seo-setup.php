<?php
/**
 * Switches the SLUG bases of the fixture site on and off, for tests/e2e/compat-seo.spec.ts.
 *
 * Run through WP-CLI after `slug-setup.php setup`:
 *
 *   wp eval-file wp-content/plugins/companion-for-polylang/tests/e2e/sites/seo-setup.php <command>
 *
 * Commands:
 *   bases_off   Removes the stored SLUG bases, so URLs carry the registered bases (`/fr/products/…`).
 *   bases_on    Stores the fixture bases again (fr `produits`, fr `categorie-produit`).
 *   counter_on  Installs the must-use plugin seo-queries.php (query count of Companion code).
 *   counter_off Removes it.
 *   cache_clears Saves changed, unchanged and removed bases in one process and prints how many times
 *               Rank Math's sitemap cache clear (filter rank_math/sitemap/invalidate_storage) ran for each.
 *   rankmath_sitemaps Lists the `product` post type and the `product_cat` taxonomy in Rank Math's sitemap settings.
 * The bases commands save the setting through update_option(), as the settings tab does, and print "ok".
 *
 * @package CompanionForPolylang
 */

defined( 'ABSPATH' ) || exit;

$cfpll_e2e_args = isset( $args ) && is_array( $args ) ? $args : array();
$cfpll_e2e_cmd  = $cfpll_e2e_args[0] ?? '';

$cfpll_e2e_mu = WPMU_PLUGIN_DIR . '/cfpll-e2e-seo-queries.php';

if ( 'counter_on' === $cfpll_e2e_cmd ) {
	wp_mkdir_p( WPMU_PLUGIN_DIR );
	copy( __DIR__ . '/seo-queries.php', $cfpll_e2e_mu ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test-only CLI script.
	echo "ok\n";
	return;
}
if ( 'counter_off' === $cfpll_e2e_cmd ) {
	if ( file_exists( $cfpll_e2e_mu ) ) {
		unlink( $cfpll_e2e_mu ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test-only CLI script.
	}
	echo "ok\n";
	return;
}

if ( 'cache_clears' === $cfpll_e2e_cmd ) {
	$cfpll_e2e_clears = 0;
	add_filter(
		'rank_math/sitemap/invalidate_storage',
		static function ( $allow ) use ( &$cfpll_e2e_clears ) {
			++$cfpll_e2e_clears;
			return $allow;
		}
	);
	$cfpll_e2e_save = static function ( array $bases ) use ( &$cfpll_e2e_clears ): int {
		$cfpll_e2e_clears = 0;
		$settings         = get_option( 'cfpll_settings', array() );
		$settings         = is_array( $settings ) ? $settings : array();
		$settings['slug'] = isset( $settings['slug'] ) && is_array( $settings['slug'] ) ? $settings['slug'] : array();
		$settings['slug']['bases'] = $bases;
		update_option( 'cfpll_settings', $settings );
		return $cfpll_e2e_clears;
	};
	$cfpll_e2e_on  = array(
		'post_type:product'    => array( 'fr' => 'produits' ),
		'taxonomy:product_cat' => array( 'fr' => 'categorie-produit' ),
	);
	$cfpll_e2e_out = array(
		'changed=' . $cfpll_e2e_save( $cfpll_e2e_on ),
		'unchanged=' . $cfpll_e2e_save( $cfpll_e2e_on ),
		'removed=' . $cfpll_e2e_save( array() ),
	);
	echo implode( ' ', $cfpll_e2e_out ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput -- CLI output.
	return;
}

if ( 'rankmath_sitemaps' === $cfpll_e2e_cmd ) {
	$cfpll_e2e_rm                            = get_option( 'rank-math-options-sitemap', array() );
	$cfpll_e2e_rm                            = is_array( $cfpll_e2e_rm ) ? $cfpll_e2e_rm : array();
	$cfpll_e2e_rm['pt_product_sitemap']      = 'on';
	$cfpll_e2e_rm['tax_product_cat_sitemap'] = 'on';
	update_option( 'rank-math-options-sitemap', $cfpll_e2e_rm );
	delete_option( 'rewrite_rules' );
	echo "ok\n";
	return;
}

$cfpll_e2e_settings         = get_option( 'cfpll_settings', array() );
$cfpll_e2e_settings         = is_array( $cfpll_e2e_settings ) ? $cfpll_e2e_settings : array();
$cfpll_e2e_settings['slug'] = isset( $cfpll_e2e_settings['slug'] ) && is_array( $cfpll_e2e_settings['slug'] ) ? $cfpll_e2e_settings['slug'] : array();

switch ( $cfpll_e2e_cmd ) {
	case 'bases_off':
		$cfpll_e2e_settings['slug']['bases'] = array();
		break;
	case 'bases_on':
		$cfpll_e2e_settings['slug']['bases'] = array(
			'post_type:product'    => array( 'fr' => 'produits' ),
			'taxonomy:product_cat' => array( 'fr' => 'categorie-produit' ),
		);
		break;
	default:
		WP_CLI::error( "Unknown command: {$cfpll_e2e_cmd}" );
}

update_option( 'cfpll_settings', $cfpll_e2e_settings );
delete_option( 'rewrite_rules' );
echo "ok\n";
