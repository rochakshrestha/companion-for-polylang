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
 * Both save the setting through update_option(), as the settings tab does, and print "ok".
 *
 * @package CompanionForPolylang
 */

defined( 'ABSPATH' ) || exit;

$cfpll_e2e_args = isset( $args ) && is_array( $args ) ? $args : array();
$cfpll_e2e_cmd  = $cfpll_e2e_args[0] ?? '';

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
