<?php
/**
 * Rebuilds rewrite rules when the SLUG bases or the SLUG switch change (SLUG-08, SLUG-11).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Slug;

use CompanionForPolylang\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Hooked by the plugin itself, not by the module: a switched-off module's code does not run, yet
 * switching it off must drop its rules.
 *
 * The stored rules are deleted, so WordPress rebuilds them once, on the next request, from the
 * new settings. Rebuilding them during the save would use the hooks of the request that saved,
 * which still has the module in its old state.
 */
final class RewriteFlush {

	/**
	 * Adds the hooks.
	 *
	 * @param string $plugin_file Main plugin file, for the activation and deactivation hooks.
	 */
	public static function hook( string $plugin_file ): void {
		add_action( 'update_option_' . Options::OPTION_NAME, array( self::class, 'on_update' ), 10, 2 );
		add_action( 'add_option_' . Options::OPTION_NAME, array( self::class, 'on_add' ), 10, 2 );
		register_activation_hook( $plugin_file, array( self::class, 'on_activate_or_deactivate' ) );
		register_deactivation_hook( $plugin_file, array( self::class, 'on_activate_or_deactivate' ) );
	}

	/**
	 * After the settings change.
	 *
	 * @param mixed $old_value Previous settings.
	 * @param mixed $value     New settings.
	 */
	public static function on_update( mixed $old_value, mixed $value ): void {
		if ( self::rules_state( $old_value ) !== self::rules_state( $value ) ) {
			self::clear();
		}
	}

	/**
	 * After the settings are first stored.
	 *
	 * @param mixed $option Option name.
	 * @param mixed $value  Settings.
	 */
	public static function on_add( mixed $option, mixed $value ): void {
		if ( null !== self::rules_state( $value ) ) {
			self::clear();
		}
	}

	/**
	 * When Companion is activated or deactivated: the stored rules were built with the plugin in its
	 * other state, so with or without the translated bases.
	 */
	public static function on_activate_or_deactivate(): void {
		if ( null !== self::rules_state( Options::raw() ) ) {
			self::clear();
		}
	}

	/**
	 * What decides the module's rewrite rules: its bases while it is switched on, else null.
	 *
	 * @param mixed $settings Stored `cfpll_settings`.
	 * @return array<mixed>|null
	 */
	public static function rules_state( mixed $settings ): ?array {
		if ( ! is_array( $settings ) || ! isset( $settings['modules'] ) || ! is_array( $settings['modules'] ) || empty( $settings['modules']['slug'] ) ) {
			return null;
		}
		$slug  = isset( $settings['slug'] ) && is_array( $settings['slug'] ) ? $settings['slug'] : array();
		$bases = $slug['bases'] ?? array();
		return is_array( $bases ) && array() !== $bases ? $bases : null;
	}

	/**
	 * Deletes the stored rewrite rules (WordPress rebuilds them on the next request) and, when Rank
	 * Math is active, its cached sitemaps, which still list the URLs of the old bases (COMPAT-07).
	 * Yoast reads URLs live and needs nothing (COMPAT-06).
	 */
	private static function clear(): void {
		delete_option( 'rewrite_rules' );
		if ( class_exists( '\RankMath\Sitemap\Cache' ) && is_callable( array( '\RankMath\Sitemap\Cache', 'invalidate_storage' ) ) ) {
			\RankMath\Sitemap\Cache::invalidate_storage();
		}
	}
}
