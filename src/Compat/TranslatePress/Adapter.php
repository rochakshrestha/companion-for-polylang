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
	 * TranslatePress's "Do not translate certain paths" advanced setting: whether paths in the list
	 * are excluded from translation (`exclude`) or only those paths are translated (`include`), and
	 * the raw newline-separated path patterns (issue #275). Null when the setting is inactive.
	 *
	 * @return array{mode: string, paths: string}|null
	 */
	public static function translation_paths(): ?array {
		$advanced = get_option( 'trp_advanced_settings' );
		if ( ! is_array( $advanced ) ) {
			return null;
		}
		$config = $advanced['translateable_content'] ?? null;
		if ( ! is_array( $config ) ) {
			return null;
		}
		$mode  = isset( $config['option'] ) && is_string( $config['option'] ) ? $config['option'] : '';
		$paths = $config['paths'] ?? '';
		$paths = is_array( $paths ) ? implode( "\n", array_map( 'strval', $paths ) ) : ( is_string( $paths ) ? $paths : '' );
		if ( ! in_array( $mode, array( 'exclude', 'include' ), true ) || '' === trim( $paths ) ) {
			return null;
		}
		return array(
			'mode'  => $mode,
			'paths' => $paths,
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
	 * Translated rows of a language's dictionary table: status 1, 2 or 3 and a translation (TPI-36).
	 *
	 * @param string $source Default (source) locale.
	 * @param string $locale Translation locale.
	 * @return list<array{original: string, translated: string}>
	 */
	public static function dictionary_rows( string $source, string $locale ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'trp_dictionary_' . strtolower( $source ) . '_' . strtolower( $locale );
		if ( ! self::table_exists( $table ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- TranslatePress's own table, read once per run.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT original, translated FROM %i WHERE status IN (1, 2, 3) AND translated <> '' ORDER BY id", $table ), ARRAY_A );
		return self::pairs( $rows );
	}

	/**
	 * Dictionary rows whose original or translation is one of the given values (TPI-50, TPI-58). Used
	 * instead of loading a whole dictionary table when verify only needs a term or a printed value.
	 *
	 * @param string   $source     Default (source) locale.
	 * @param string   $locale     Translation locale.
	 * @param string[] $originals  Exact originals to look for.
	 * @param string[] $translated Exact translations to look for.
	 * @param int      $max_length Skip rows with either side longer than this (0: no limit).
	 * @return list<array{original: string, translated: string}>
	 */
	public static function dictionary_exact( string $source, string $locale, array $originals = array(), array $translated = array(), int $max_length = 0 ): array {
		$originals  = array_values( array_unique( array_filter( array_map( 'strval', $originals ), static fn( string $value ): bool => '' !== $value ) ) );
		$translated = array_values( array_unique( array_filter( array_map( 'strval', $translated ), static fn( string $value ): bool => '' !== $value ) ) );
		if ( array() === $originals && array() === $translated ) {
			return array();
		}
		global $wpdb;
		$table = $wpdb->prefix . 'trp_dictionary_' . strtolower( $source ) . '_' . strtolower( $locale );
		if ( ! self::table_exists( $table ) ) {
			return array();
		}
		$length = $max_length > 0 ? $max_length : 4294967295;
		$rows   = array();
		if ( array() !== $originals ) {
			$where  = implode( ' OR ', array_fill( 0, count( $originals ), 'original IN (%s)' ) );
			$params = array_merge( array( $table ), $originals, array( $length, $length ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- TranslatePress's own table, prepared targeted read; $where holds only placeholders.
			$rows = array_merge( $rows, $wpdb->get_results( $wpdb->prepare( "SELECT original, translated FROM %i WHERE status IN (1, 2, 3) AND translated <> '' AND ({$where}) AND CHAR_LENGTH(original) <= %d AND CHAR_LENGTH(translated) <= %d ORDER BY id", ...$params ), ARRAY_A ) );
		}
		if ( array() !== $translated ) {
			$where  = implode( ' OR ', array_fill( 0, count( $translated ), 'translated IN (%s)' ) );
			$params = array_merge( array( $table ), $translated, array( $length, $length ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- TranslatePress's own table, prepared targeted read; $where holds only placeholders.
			$rows = array_merge( $rows, $wpdb->get_results( $wpdb->prepare( "SELECT original, translated FROM %i WHERE status IN (1, 2, 3) AND translated <> '' AND ({$where}) AND CHAR_LENGTH(original) <= %d AND CHAR_LENGTH(translated) <= %d ORDER BY id", ...$params ), ARRAY_A ) );
		}
		return self::pairs( $rows );
	}

	/**
	 * Short dictionary rows whose original contains one of the given needles (TPI-50, TPI-58). Only the
	 * relevant rows are loaded; callers still validate them structurally.
	 *
	 * @param string   $source     Default (source) locale.
	 * @param string   $locale     Translation locale.
	 * @param string[] $needles    Text that the original must contain.
	 * @param int      $max_length Skip rows with either side longer than this (0: no limit).
	 * @return list<array{original: string, translated: string}>
	 */
	public static function dictionary_containing( string $source, string $locale, array $needles, int $max_length = 0 ): array {
		$needles = array_values( array_unique( array_filter( array_map( 'strval', $needles ), static fn( string $value ): bool => '' !== $value ) ) );
		if ( array() === $needles ) {
			return array();
		}
		global $wpdb;
		$table = $wpdb->prefix . 'trp_dictionary_' . strtolower( $source ) . '_' . strtolower( $locale );
		if ( ! self::table_exists( $table ) ) {
			return array();
		}
		$params = array( $table );
		foreach ( $needles as $needle ) {
			$params[] = '%' . $wpdb->esc_like( $needle ) . '%';
		}
		$where  = implode( ' OR ', array_fill( 0, count( $needles ), 'original LIKE %s' ) );
		$length = $max_length > 0 ? $max_length : 4294967295;
		$params = array_merge( $params, array( $length, $length ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- TranslatePress's own table, prepared targeted read; $where holds only placeholders.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT original, translated FROM %i WHERE status IN (1, 2, 3) AND translated <> '' AND ({$where}) AND CHAR_LENGTH(original) <= %d AND CHAR_LENGTH(translated) <= %d ORDER BY id", ...$params ), ARRAY_A );
		return self::pairs( $rows );
	}

	/**
	 * Translated rows of a language's gettext table (TPI-36).
	 *
	 * @param string $locale Translation locale.
	 * @return list<array{original: string, translated: string}>
	 */
	public static function gettext_rows( string $locale ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'trp_gettext_' . strtolower( $locale );
		if ( ! self::table_exists( $table ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- TranslatePress's own table, read once per run.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT original, translated FROM %i WHERE status <> 0 AND translated <> '' ORDER BY id", $table ), ARRAY_A );
		return self::pairs( $rows );
	}

	/**
	 * Gettext rows matching an exact original or translation (TPI-50, TPI-55). Targeted instead of
	 * loading the whole table for a single comparison.
	 *
	 * @param string   $locale     Translation locale.
	 * @param string[] $originals  Exact originals to look for.
	 * @param string[] $translated Exact translations to look for.
	 * @param int      $max_length Skip rows with either side longer than this (0: no limit).
	 * @return list<array{original: string, translated: string}>
	 */
	public static function gettext_exact( string $locale, array $originals = array(), array $translated = array(), int $max_length = 0 ): array {
		$originals  = array_values( array_unique( array_filter( array_map( 'strval', $originals ), static fn( string $value ): bool => '' !== $value ) ) );
		$translated = array_values( array_unique( array_filter( array_map( 'strval', $translated ), static fn( string $value ): bool => '' !== $value ) ) );
		if ( array() === $originals && array() === $translated ) {
			return array();
		}
		global $wpdb;
		$table = $wpdb->prefix . 'trp_gettext_' . strtolower( $locale );
		if ( ! self::table_exists( $table ) ) {
			return array();
		}
		$length = $max_length > 0 ? $max_length : 4294967295;
		$rows   = array();
		if ( array() !== $originals ) {
			$where  = implode( ' OR ', array_fill( 0, count( $originals ), 'original IN (%s)' ) );
			$params = array_merge( array( $table ), $originals, array( $length, $length ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- TranslatePress's own table, prepared targeted read; $where holds only placeholders.
			$rows = array_merge( $rows, $wpdb->get_results( $wpdb->prepare( "SELECT original, translated FROM %i WHERE status <> 0 AND translated <> '' AND ({$where}) AND CHAR_LENGTH(original) <= %d AND CHAR_LENGTH(translated) <= %d ORDER BY id", ...$params ), ARRAY_A ) );
		}
		if ( array() !== $translated ) {
			$where  = implode( ' OR ', array_fill( 0, count( $translated ), 'translated IN (%s)' ) );
			$params = array_merge( array( $table ), $translated, array( $length, $length ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- TranslatePress's own table, prepared targeted read; $where holds only placeholders.
			$rows = array_merge( $rows, $wpdb->get_results( $wpdb->prepare( "SELECT original, translated FROM %i WHERE status <> 0 AND translated <> '' AND ({$where}) AND CHAR_LENGTH(original) <= %d AND CHAR_LENGTH(translated) <= %d ORDER BY id", ...$params ), ARRAY_A ) );
		}
		return self::pairs( $rows );
	}

	/**
	 * Rows as original/translated pairs.
	 *
	 * @param mixed $rows Query result.
	 * @return list<array{original: string, translated: string}>
	 */
	private static function pairs( $rows ): array {
		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'original'   => (string) $row['original'],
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
