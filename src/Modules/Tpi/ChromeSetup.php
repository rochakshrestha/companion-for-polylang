<?php
/**
 * Page-chrome configuration checks for the TranslatePress import (TPI-54, issue #279).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Tpi;

use CompanionForPolylang\Modules\Chrome\Strings;
use CompanionForPolylang\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Tells `verify --compare-text` and `readiness` whether the Chrome module has dictionaries for every
 * non-default Polylang language, so chrome-only visible-text differences can be labelled as expected
 * unconfigured chrome rather than hiding among main-content differences.
 */
final class ChromeSetup {

	/**
	 * Module state: enabled, whether every non-default Polylang language has a dictionary, and the
	 * language slugs with no dictionary.
	 *
	 * @return array{enabled: bool, configured: bool, missing: list<string>}
	 */
	public static function status(): array {
		$enabled      = Options::is_module_enabled( 'chrome' );
		$missing      = array();
		$slugs        = function_exists( 'pll_languages_list' ) ? array_values( array_map( 'strval', (array) pll_languages_list( array( 'fields' => 'slug' ) ) ) ) : array();
		$default      = function_exists( 'pll_default_language' ) ? (string) pll_default_language( 'slug' ) : '';
		$dictionaries = Strings::status();
		foreach ( $slugs as $slug ) {
			if ( '' === $slug || ( '' !== $default && $slug === $default ) ) {
				continue;
			}
			if ( empty( $dictionaries[ $slug ]['strings'] ) ) {
				$missing[] = $slug;
			}
		}
		return array(
			'enabled'    => $enabled,
			'configured' => $enabled && array() === $missing,
			'missing'    => $missing,
		);
	}

	/**
	 * Whether a language has a configured Chrome dictionary. The default language needs no chrome
	 * dictionary because it prints the source strings.
	 *
	 * @param string $lang         Polylang language slug.
	 * @param string $default_lang Default language slug.
	 */
	public static function configured_for_language( string $lang, string $default_lang = '' ): bool {
		if ( '' !== $default_lang && $lang === $default_lang ) {
			return true;
		}
		if ( ! Options::is_module_enabled( 'chrome' ) ) {
			return false;
		}
		$dictionaries = Strings::status();
		return ! empty( $dictionaries[ $lang ]['strings'] );
	}

	/**
	 * A warning when page chrome is not configured for every language, or '' when it is.
	 */
	public static function warning(): string {
		$status = self::status();
		if ( $status['configured'] ) {
			return '';
		}
		if ( ! $status['enabled'] ) {
			return __( 'Page chrome is not configured: the Block theme chrome module is off. Enable it, export strings with `wp cfpll tp-import export-strings --dir=<path>`, and import them with `wp cfpll chrome import --dir=<path>`; until then --compare-text reports page-chrome-only differences.', 'companion-for-polylang' );
		}
		return sprintf(
			/* translators: %s: comma-separated Polylang language slugs. */
			__( 'Page chrome is configured without dictionary strings for language(s): %s. Import them with `wp cfpll chrome import --dir=<path>` before cutover; until then --compare-text reports page-chrome-only differences.', 'companion-for-polylang' ),
			implode( ', ', $status['missing'] )
		);
	}
}
