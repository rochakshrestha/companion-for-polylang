<?php
/**
 * Removes everything Companion stored. Never touches Polylang data.
 *
 * @package CompanionForPolylang
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Deletes Companion data for the current site.
 */
function cfpll_uninstall_site(): void {
	global $wpdb;

	delete_option( 'cfpll_settings' );
	delete_option( 'cfpll_secrets' );

	// Options and transients added by modules, all prefixed `cfpll_`.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off cleanup on uninstall.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( 'cfpll_' ) . '%',
			$wpdb->esc_like( '_transient_cfpll_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_cfpll_' ) . '%'
		)
	);

	// Leftovers from the plugin's former name, Toolkit for Polylang (`tkpll_`).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off cleanup on uninstall.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( 'tkpll_' ) . '%',
			$wpdb->esc_like( '_transient_tkpll_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_tkpll_' ) . '%'
		)
	);

	// Post and term meta added by modules, all prefixed `_cfpll_`.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off cleanup on uninstall.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_cfpll_' ) . '%' ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off cleanup on uninstall.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->termmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_cfpll_' ) . '%' ) );

	wp_cache_flush();
}

if ( is_multisite() ) {
	$cfpll_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $cfpll_site_ids as $cfpll_site_id ) {
		switch_to_blog( (int) $cfpll_site_id );
		cfpll_uninstall_site();
		restore_current_blog();
	}
} else {
	cfpll_uninstall_site();
}
