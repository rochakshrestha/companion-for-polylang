<?php
/**
 * The only place that touches TranslatePress (docs/translatepress-api.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Compat\TranslatePress;

defined( 'ABSPATH' ) || exit;

/**
 * Reads TranslatePress 3.4.2's settings and tables, and translates through its `trp_translate()`.
 *
 * Every read is pinned in docs/translatepress-api.md. Nothing here writes to a TranslatePress table or
 * option (TPI-22). Reading the tables needs no TranslatePress code, so a Polylang process may use the
 * table readers; translate() exists only in the TranslatePress context, where TranslatePress is loaded.
 */
final class Adapter {

	/**
	 * Whether TranslatePress is loaded in this request.
	 */
	public static function loaded(): bool {
		return class_exists( 'TRP_Translate_Press', false );
	}

	/**
	 * TranslatePress's languages: the default locale, every translation locale with its URL slug, and
	 * whether the default language also has a URL prefix.
	 *
	 * @return array{default: string, slugs: array<string, string>, default_subdirectory: bool}|null Null when there are no settings.
	 */
	public static function settings(): ?array {
		$settings = get_option( 'trp_settings' );
		if ( ! is_array( $settings ) ) {
			return null;
		}
		$default   = isset( $settings['default-language'] ) && is_string( $settings['default-language'] ) && '' !== $settings['default-language'] ? $settings['default-language'] : 'en_US';
		$languages = isset( $settings['translation-languages'] ) && is_array( $settings['translation-languages'] ) ? $settings['translation-languages'] : array();
		if ( ! in_array( $default, $languages, true ) ) {
			array_unshift( $languages, $default );
		}
		$url_slugs = isset( $settings['url-slugs'] ) && is_array( $settings['url-slugs'] ) ? $settings['url-slugs'] : array();

		$slugs = array();
		foreach ( $languages as $locale ) {
			if ( ! is_string( $locale ) || '' === $locale ) {
				continue;
			}
			$slug             = isset( $url_slugs[ $locale ] ) && is_string( $url_slugs[ $locale ] ) && '' !== $url_slugs[ $locale ]
				? sanitize_title( strtolower( $url_slugs[ $locale ] ) )
				: strtolower( (string) strtok( $locale, '_' ) );
			$slugs[ $locale ] = $slug;
		}
		return array(
			'default'              => $default,
			'slugs'                => $slugs,
			'default_subdirectory' => 'yes' === ( $settings['add-subdirectory-to-default-language'] ?? 'no' ),
		);
	}

	/**
	 * Whether the SEO Pack slug tables exist.
	 */
	public static function has_slug_tables(): bool {
		global $wpdb;
		return self::table_exists( $wpdb->prefix . 'trp_slug_originals' ) && self::table_exists( $wpdb->prefix . 'trp_slug_translations' );
	}

	/**
	 * Slug translations TranslatePress shows (status other than 0), decoded originals keyed by type.
	 *
	 * @return list<array{type: string, original: string, locale: string, translated: string}>
	 */
	public static function slug_translations(): array {
		global $wpdb;
		if ( ! self::has_slug_tables() ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			"SELECT o.original, o.type, t.translated, t.language FROM {$wpdb->prefix}trp_slug_translations t JOIN {$wpdb->prefix}trp_slug_originals o ON o.id = t.original_id WHERE t.status <> 0 AND t.translated <> '' ORDER BY t.id",
			ARRAY_A
		);
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'type'       => '' === (string) $row['type'] ? 'other' : (string) $row['type'],
				'original'   => (string) $row['original'],
				'locale'     => (string) $row['language'],
				'translated' => (string) $row['translated'],
			);
		}
		return $out;
	}

	/**
	 * Translates HTML into a locale with TranslatePress's own matching. TranslatePress context only.
	 * Strings TranslatePress has not seen are not saved (`trp_allow_string_saving`).
	 *
	 * @param string $html   HTML.
	 * @param string $locale Translation locale.
	 */
	public static function translate( string $html, string $locale ): string {
		if ( ! function_exists( 'trp_translate' ) ) {
			return $html;
		}
		add_filter( 'trp_allow_string_saving', '__return_false', PHP_INT_MAX ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- TranslatePress's filter.
		$out = trp_translate( $html, $locale, false );
		return is_string( $out ) ? $out : $html;
	}

	/**
	 * Translates a rendered page into the request's own language, as TranslatePress's output buffer
	 * does. TranslatePress context only.
	 *
	 * @param string $html Page.
	 */
	public static function translate_current( string $html ): string {
		if ( ! function_exists( 'trp_translate' ) ) {
			return $html;
		}
		add_filter( 'trp_allow_string_saving', '__return_false', PHP_INT_MAX ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- TranslatePress's filter.
		$out = trp_translate( $html, null, false );
		return is_string( $out ) ? $out : $html;
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Table name.
	 */
	private static function table_exists( string $table ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}
}
