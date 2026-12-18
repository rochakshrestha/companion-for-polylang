<?php
/**
 * `wp cfpll chrome` commands (docs/specs/chrome.md, CHROME-01 and CHROME-02).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Chrome;

defined( 'ABSPATH' ) || exit;

/**
 * WP-CLI commands that manage the per-language chrome dictionaries: import, status, audit and clear.
 */
final class ChromeCommand {

	/**
	 * Imports exported `<locale>.php` files from a directory.
	 *
	 * ## OPTIONS
	 *
	 * --dir=<path>
	 * : Folder holding `<locale>.php` files.
	 *
	 * [--language=<slug>]
	 * : Import only this language slug.
	 *
	 * [--merge]
	 * : Keep stored keys the files do not have.
	 *
	 * @param string[]             $args  Arguments.
	 * @param array<string, mixed> $assoc Options.
	 * @subcommand import
	 */
	public function import( array $args, array $assoc ): void {
		unset( $args );
		$dir = isset( $assoc['dir'] ) && is_string( $assoc['dir'] ) ? $assoc['dir'] : '';
		if ( '' === $dir ) {
			\WP_CLI::error( __( 'Give the folder with --dir=<path>.', 'companion-for-polylang' ) );
		}
		$language = isset( $assoc['language'] ) && is_string( $assoc['language'] ) && '' !== $assoc['language'] ? $assoc['language'] : null;
		$result   = Strings::import( $dir, $language, ! empty( $assoc['merge'] ) );
		if ( array() !== $result['errors'] ) {
			\WP_CLI::error( implode( ' ', $result['errors'] ) );
		}
		foreach ( $result['ignored'] as $ignored ) {
			/* translators: %s: file name ignored. */
			\WP_CLI::line( sprintf( __( 'Ignored %s: no Polylang language uses that locale.', 'companion-for-polylang' ), (string) $ignored ) );
		}
		foreach ( $result['imported'] as $slug => $count ) {
			/* translators: 1: number of strings, 2: language slug. */
			\WP_CLI::line( sprintf( __( '%1$d strings imported for %2$s.', 'companion-for-polylang' ), (int) $count, (string) $slug ) );
		}
		\WP_CLI::success( __( 'Chrome strings imported.', 'companion-for-polylang' ) );
	}

	/**
	 * Prints per language the number of loaded strings and the last import time.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format: table or json. Default: table.
	 *
	 * @param string[]             $args  Arguments.
	 * @param array<string, mixed> $assoc Options.
	 */
	public function status( array $args, array $assoc ): void {
		unset( $args );
		$rows = array();
		foreach ( Strings::status() as $slug => $row ) {
			$rows[] = array(
				'language' => (string) $slug,
				'strings'  => (int) $row['strings'],
				'updated'  => (string) $row['updated'],
			);
		}
		$format = isset( $assoc['format'] ) && 'json' === $assoc['format'] ? 'json' : 'table';
		if ( 'json' === $format ) {
			\WP_CLI::line( (string) wp_json_encode( $rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
			return;
		}
		if ( function_exists( '\\WP_CLI\\Utils\\format_items' ) ) {
			\WP_CLI\Utils\format_items( 'table', $rows, array( 'language', 'strings', 'updated' ) );
			return;
		}
		foreach ( $rows as $row ) {
			\WP_CLI::line( sprintf( '%s: %d (%s)', $row['language'], $row['strings'], $row['updated'] ) );
		}
	}

	/**
	 * Prints originals present in another stored language and missing from a language (or each language).
	 *
	 * ## OPTIONS
	 *
	 * [--language=<slug>]
	 * : Check only this language.
	 *
	 * @param string[]             $args  Arguments.
	 * @param array<string, mixed> $assoc Options.
	 */
	public function audit( array $args, array $assoc ): void {
		unset( $args );
		$language = isset( $assoc['language'] ) && is_string( $assoc['language'] ) && '' !== $assoc['language'] ? $assoc['language'] : null;
		$result   = Strings::audit( $language );
		if ( null !== $language ) {
			foreach ( (array) $result as $original ) {
				if ( is_string( $original ) ) {
					\WP_CLI::line( self::terminal( $original ) );
				}
			}
			return;
		}
		foreach ( (array) $result as $slug => $missing ) {
			if ( ! is_array( $missing ) ) {
				continue;
			}
			\WP_CLI::line( (string) $slug . ':' );
			foreach ( $missing as $original ) {
				\WP_CLI::line( '  ' . self::terminal( (string) $original ) );
			}
		}
	}

	/**
	 * Removes one language's dictionary, or all dictionaries.
	 *
	 * ## OPTIONS
	 *
	 * [--language=<slug>]
	 * : Remove only this language's dictionary.
	 *
	 * @param string[]             $args  Arguments.
	 * @param array<string, mixed> $assoc Options.
	 */
	public function clear( array $args, array $assoc ): void {
		unset( $args );
		$language = isset( $assoc['language'] ) && is_string( $assoc['language'] ) && '' !== $assoc['language'] ? $assoc['language'] : null;
		$removed  = Strings::clear( $language );
		/* translators: %d: number of removed strings. */
		$message = sprintf( _n( '%d string removed.', '%d strings removed.', $removed, 'companion-for-polylang' ), $removed );
		\WP_CLI::success( $message );
	}

	/**
	 * A string escaped for terminal output.
	 *
	 * @param string $text Text.
	 */
	private static function terminal( string $text ): string {
		return esc_html( $text );
	}
}
