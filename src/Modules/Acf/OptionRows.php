<?php
/**
 * Option values saved per language that shared values leave unused (docs/specs/acf-option-values.md,
 * ACF-41 and ACF-44).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Acf;

defined( 'ABSPATH' ) || exit;

/**
 * With the ACF module's `option_values` setting `'shared'`, ACF reads and writes options pages under
 * its own names, so the `options_<lang>_<name>` rows written with per-language values are kept but not
 * used. This class finds the languages that have such rows, for the notice on the module's tab and on an
 * options page opened in one of those languages. It runs one query, and only when one of those screens
 * is shown (ACF-44).
 */
final class OptionRows {

	/**
	 * The post IDs ACF uses for the default options page (`option` is an alias of `options`).
	 */
	private const OPTION_IDS = array( 'options', 'option' );

	/**
	 * Adds the options page notice.
	 */
	public function register(): void {
		add_action( 'admin_notices', array( $this, 'notice' ) );
	}

	/**
	 * Languages other than the default that have option values of the default options page stored
	 * separately, as slug => name, in Polylang's order. A reference row `_options_<lang>_<name>` counts
	 * only when its value is the key of a field named `<name>`, so a default-language field whose name
	 * starts with a slug (`fr_title`) does not count for that language.
	 *
	 * @return array<string, string>
	 */
	public static function languages(): array {
		global $wpdb;
		if ( ! function_exists( 'acf_get_field' ) ) {
			return array();
		}
		$default = pll_default_language();
		$slugs   = array();
		foreach ( (array) pll_languages_list( array( 'fields' => 'slug' ) ) as $slug ) {
			// A slug with `_` is never used in an option name (acf-gallery-clone-options.md, edge cases).
			if ( is_string( $slug ) && '' !== $slug && $slug !== $default && ! str_contains( $slug, '_' ) ) {
				$slugs[] = $slug;
			}
		}
		if ( array() === $slugs ) {
			return array();
		}

		$where = implode( ' OR ', array_fill( 0, count( $slugs ), 'option_name LIKE %s' ) );
		$like  = array_map( static fn( string $slug ): string => $wpdb->esc_like( '_options_' . $slug . '_' ) . '%', $slugs );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one read on two admin screens; $where holds only placeholders.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE {$where}", $like ) );

		$found = array();
		foreach ( $slugs as $slug ) {
			$prefix = '_options_' . $slug . '_';
			foreach ( $rows as $row ) {
				$name = (string) ( $row->option_name ?? '' );
				if ( ! str_starts_with( $name, $prefix ) ) {
					continue;
				}
				$field = acf_get_field( (string) ( $row->option_value ?? '' ) );
				if ( is_array( $field ) && substr( $name, strlen( $prefix ) ) === ( $field['name'] ?? null ) ) {
					$found[ $slug ] = OptionLanguage::language_name( $slug );
					break;
				}
			}
		}
		return $found;
	}

	/**
	 * On the default options page opened in a language whose separate values are not used, says so and
	 * where the setting is (ACF-41).
	 */
	public function notice(): void {
		global $plugin_page;
		if ( ! is_string( $plugin_page ) || '' === $plugin_page || ! function_exists( 'acf_get_options_page' ) ) {
			return;
		}
		$page = acf_get_options_page( $plugin_page );
		if ( ! is_array( $page ) || ! in_array( $page['post_id'] ?? null, self::OPTION_IDS, true ) ) {
			return;
		}
		$current = pll_current_language();
		if ( ! is_string( $current ) || '' === $current || pll_default_language() === $current ) {
			return;
		}
		$languages = self::languages();
		if ( ! isset( $languages[ $current ] ) ) {
			return;
		}
		$message = sprintf(
			/* translators: %s: language name. */
			__( 'Values saved separately for %s on this page are not used: this page shows and saves the values that every language shares. To use the separate values again, choose "Separate values for each language" for options pages under Languages > Companion > ACF fields and blocks. Nothing was deleted.', 'companion-for-polylang' ),
			$languages[ $current ]
		);
		echo '<div class="notice notice-info"><p>' . esc_html( $message ) . '</p></div>';
	}
}
