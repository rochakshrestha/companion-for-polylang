<?php
/**
 * Cache-plugin purge handling for `wp cfpll tp-import run|apply --skip-cache-purge`.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Tpi;

defined( 'ABSPATH' ) || exit;

/**
 * Temporarily detaches known cache plugins' per-object purge callbacks while an import writes, then
 * restores them and performs one final purge after a successful run.
 */
final class Cache {

	/**
	 * Hooks cache plugins commonly use to purge on every post or term save.
	 */
	private const HOOKS = array(
		'save_post',
		'wp_insert_post',
		'post_updated',
		'edit_post',
		'transition_post_status',
		'set_object_terms',
		'create_term',
		'created_term',
		'edit_terms',
		'edited_term',
		'delete_term',
		'deleted_post',
		'clean_post_cache',
		'clean_term_cache',
		'profile_update',
		'edit_attachment',
		'add_attachment',
	);

	/**
	 * Hook name => saved WP_Hook clone.
	 *
	 * @var array<string, object>
	 */
	private static array $saved = array();

	/**
	 * Detaches known cache-plugin callbacks from write hooks.
	 */
	public static function suspend(): void {
		global $wp_filter;
		if ( ! is_array( $wp_filter ) || array() !== self::$saved ) {
			return;
		}
		foreach ( self::HOOKS as $hook ) {
			if ( empty( $wp_filter[ $hook ] ) || ! $wp_filter[ $hook ] instanceof \WP_Hook ) {
				continue;
			}
			self::$saved[ $hook ] = clone $wp_filter[ $hook ];
			foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'] ?? null;
					if ( self::is_cache_callback( $function ) ) {
						remove_filter( $hook, $function, $priority );
					}
				}
			}
		}
	}

	/**
	 * Restores the callbacks detached by suspend().
	 */
	public static function restore(): void {
		global $wp_filter;
		$wp_filter = is_array( $wp_filter ) ? $wp_filter : array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores WordPress's own filter registry.
		foreach ( self::$saved as $hook => $wp_hook ) {
			$wp_filter[ $hook ] = $wp_hook; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores WordPress's own filter registry.
		}
		self::$saved = array();
	}

	/**
	 * Performs one final purge after a successful import.
	 */
	public static function purge(): void {
		wp_cache_flush();
		/**
		 * Fires once after an import that used `--skip-cache-purge` finishes writing.
		 */
		do_action( 'cfpll_tpi_purge_cache' );
		// Common cache plugins' own whole-site purge entry points, when they are active.
		do_action( 'litespeed_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own hook.
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
		}
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
		}
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache();
		}
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache();
		}
	}

	/**
	 * Whether a callback belongs to a known cache plugin.
	 *
	 * @param mixed $callback Callback.
	 */
	private static function is_cache_callback( $callback ): bool {
		$name = '';
		if ( is_string( $callback ) ) {
			$name = $callback;
		} elseif ( is_array( $callback ) && isset( $callback[0] ) ) {
			$name = is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0];
		} elseif ( $callback instanceof \Closure ) {
			$scope = ( new \ReflectionFunction( $callback ) )->getClosureScopeClass();
			$name  = $scope ? $scope->getName() : '';
		}
		return '' !== $name && 1 === preg_match( '/litespeed|gt[_ -]?performance|wp[_ -]?rocket|rocket_clean|w3tc|w3[ _-]?total|wp[_ -]?super[_ -]?cache|supercache|sg[_ -]?cache|sgoptimizer|autoptimize|breeze|flying[_ -]?press|nitropack|hummingbird|swift[_ -]?performance|wp[_ -]?fastest[_ -]?cache|wpfc|cache[_ -]?enabler/i', $name );
	}
}
