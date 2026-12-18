<?php
/**
 * The chrome dictionary: exported theme and plugin strings, per language
 * (docs/specs/chrome.md, CHROME-01 and CHROME-02).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Chrome;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the `cfpll_chrome` option, which holds one dictionary per language slug. The
 * dictionaries come from `<locale>.php` files written by `wp cfpll tp-import export-strings`.
 *
 * The option is not autoloaded, and nothing here runs outside a WP-CLI command or the admin tab.
 */
final class Strings {

	/**
	 * The option holding the dictionaries (not autoloaded).
	 */
	public const OPTION = 'cfpll_chrome';

	/**
	 * Imports a directory of exported files, one per locale of a Polylang language.
	 *
	 * Every file is validated before anything is written: one invalid file writes nothing. Files for
	 * an unknown locale (or another language when `$language` is given) are ignored and listed.
	 *
	 * @param string      $dir      Directory of `<locale>.php` files.
	 * @param string|null $language Limit the import to this language slug.
	 * @param bool        $merge    Keep stored keys the files do not have.
	 * @return array{imported: array<string, int>, ignored: string[], errors: string[]}
	 */
	public static function import( string $dir, ?string $language = null, bool $merge = false ): array {
		$result = array(
			'imported' => array(),
			'ignored'  => array(),
			'errors'   => array(),
		);
		$files  = glob( trailingslashit( $dir ) . '*.php' );
		$files  = is_array( $files ) ? $files : array();
		sort( $files );
		$by_locale = self::languages();
		$read      = array();
		foreach ( $files as $file ) {
			$name   = basename( $file );
			$locale = basename( $file, '.php' );
			$slug   = $by_locale[ $locale ] ?? '';
			if ( '' === $slug || ( null !== $language && $slug !== $language ) ) {
				$result['ignored'][] = $name;
				continue;
			}
			if ( ! is_readable( $file ) ) {
				/* translators: %s: file name. */
				$result['errors'][] = sprintf( __( '%s is not readable.', 'companion-for-polylang' ), $name );
				continue;
			}
			try {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_include -- a file of the exported directory, validated below.
				$value = ( static function ( string $path ) {
					return include $path;
				} )( $file );
			} catch ( \Throwable $e ) {
				/* translators: 1: file name, 2: error message. */
				$result['errors'][] = sprintf( __( '%1$s could not be read: %2$s', 'companion-for-polylang' ), $name, $e->getMessage() );
				continue;
			}
			if ( ! is_array( $value ) ) {
				/* translators: %s: file name. */
				$result['errors'][] = sprintf( __( '%s does not return an array.', 'companion-for-polylang' ), $name );
				continue;
			}
			$strings = array();
			foreach ( $value as $original => $translation ) {
				if ( ! is_string( $translation ) ) {
					/* translators: %s: file name. */
					$result['errors'][] = sprintf( __( '%s holds a value that is not a string.', 'companion-for-polylang' ), $name );
					continue 2;
				}
				$original = self::storable( (string) $original );
				if ( '' === trim( $original ) ) {
					continue;
				}
				$strings[ $original ] = self::storable( $translation );
			}
			$read[ $slug ] = array(
				'name'    => $name,
				'strings' => $strings,
			);
		}
		if ( array() !== $result['errors'] ) {
			return $result;
		}

		$stored    = self::stored();
		$languages = $stored['languages'];
		foreach ( $read as $slug => $file ) {
			$languages[ $slug ] = $merge ? array_merge( $languages[ $slug ] ?? array(), $file['strings'] ) : $file['strings'];
		}
		if ( array() !== $read ) {
			$value = array(
				'updated'   => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'languages' => $languages,
			);
			update_option( self::OPTION, $value, false );
			if ( get_option( self::OPTION ) !== $value ) {
				global $wpdb;
				$why = isset( $wpdb->last_error ) && is_string( $wpdb->last_error ) && '' !== $wpdb->last_error
					? $wpdb->last_error
					: __( 'WordPress could not store the option (the database may not accept 4-byte characters).', 'companion-for-polylang' );
				/* translators: %s: why the dictionary was not stored. */
				$result['errors'][] = sprintf( __( 'The chrome dictionary was not saved: %s', 'companion-for-polylang' ), $why );
				return $result;
			}
			foreach ( $read as $slug => $file ) {
				$result['imported'][ $slug ] = count( $file['strings'] );
			}
		}
		return $result;
	}

	/**
	 * Per stored language, the number of strings and the last import time.
	 *
	 * @return array<string, array{strings: int, updated: string}>
	 */
	public static function status(): array {
		$stored = self::stored();
		$out    = array();
		foreach ( $stored['languages'] as $slug => $strings ) {
			$out[ $slug ] = array(
				'strings' => count( $strings ),
				'updated' => $stored['updated'],
			);
		}
		return $out;
	}

	/**
	 * The originals present in at least one stored language and missing from a language: one
	 * language when `$language` is given, otherwise each Polylang language.
	 *
	 * @param string|null $language Language slug.
	 * @return array<string, string[]>|string[] Every language's missing originals, or one language's.
	 */
	public static function audit( ?string $language = null ): array {
		$stored = self::stored();
		$all    = array();
		foreach ( $stored['languages'] as $strings ) {
			foreach ( array_keys( $strings ) as $original ) {
				$all[ (string) $original ] = true;
			}
		}
		$originals = array_map( 'strval', array_keys( $all ) );
		sort( $originals );
		$out = array();
		foreach ( array_values( self::languages() ) as $slug ) {
			$out[ $slug ] = array_values( array_diff( $originals, array_keys( $stored['languages'][ $slug ] ?? array() ) ) );
		}
		if ( null !== $language ) {
			return $out[ $language ] ?? array();
		}
		return $out;
	}

	/**
	 * Removes one language's dictionary, or all of them, and returns how many strings were removed.
	 *
	 * @param string|null $language Language slug.
	 */
	public static function clear( ?string $language = null ): int {
		$stored = self::stored();
		$before = null === $language
			? array_sum( array_map( 'count', $stored['languages'] ) )
			: count( $stored['languages'][ $language ] ?? array() );
		if ( null === $language ) {
			$stored['languages'] = array();
		} else {
			unset( $stored['languages'][ $language ] );
		}
		if ( array() === $stored['languages'] ) {
			delete_option( self::OPTION );
		} else {
			update_option( self::OPTION, $stored, false );
		}
		return $before;
	}

	/**
	 * A string as the database can store it: invalid UTF-8 and 4-byte characters (emoji, rare
	 * scripts) removed, because WordPress sites using utf8mb3 reject them and `update_option()`
	 * then silently fails.
	 *
	 * @param string $text Text.
	 */
	private static function storable( string $text ): string {
		$cleaned = wp_check_invalid_utf8( $text, true );
		$cleaned = is_string( $cleaned ) ? $cleaned : $text;
		$without = preg_replace( '/[\x{10000}-\x{10FFFF}]/u', '', $cleaned );
		if ( null !== $without ) {
			return $without;
		}
		$without = preg_replace( '/[\xF0-\xF4][\x80-\xBF]{3}/', '', $cleaned );
		return is_string( $without ) ? $without : $cleaned;
	}

	/**
	 * The stored value, cleaned: one array of string => string per language, invalid entries dropped
	 * (edge case in the spec).
	 *
	 * @return array{updated: string, languages: array<string, array<string, string>>}
	 */
	private static function stored(): array {
		$raw       = get_option( self::OPTION );
		$raw       = is_array( $raw ) ? $raw : array();
		$languages = array();
		foreach ( is_array( $raw['languages'] ?? null ) ? $raw['languages'] : array() as $slug => $strings ) {
			if ( ! is_array( $strings ) ) {
				continue;
			}
			foreach ( $strings as $original => $translation ) {
				if ( is_string( $translation ) ) {
					$languages[ (string) $slug ][ (string) $original ] = $translation;
				}
			}
			$languages[ (string) $slug ] = $languages[ (string) $slug ] ?? array();
		}
		return array(
			'updated'   => is_string( $raw['updated'] ?? null ) ? $raw['updated'] : '',
			'languages' => $languages,
		);
	}

	/**
	 * The site's languages, WordPress locale => Polylang slug. A locale shared by two languages maps to
	 * the last one, which nothing may use (edge case in the spec).
	 *
	 * @return array<string, string>
	 */
	private static function languages(): array {
		$slugs   = array_values( (array) pll_languages_list( array( 'fields' => 'slug' ) ) );
		$locales = array_values( (array) pll_languages_list( array( 'fields' => 'locale' ) ) );
		$out     = array();
		foreach ( $slugs as $i => $slug ) {
			$out[ (string) ( $locales[ $i ] ?? '' ) ] = (string) $slug;
		}
		return $out;
	}
}
