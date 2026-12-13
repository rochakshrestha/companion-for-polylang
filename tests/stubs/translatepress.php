<?php
/**
 * The TranslatePress 3.4.2 function the TranslatePress import calls (docs/translatepress-api.md), for PHPStan.
 * Not loaded at runtime: it exists only in the TranslatePress context of docs/specs/tp-import.md.
 *
 * @package CompanionForPolylang
 */

// phpcs:disable

/**
 * Translates HTML into a language (`includes/functions.php:923`).
 *
 * @param string      $content                  HTML.
 * @param string|null $language                 Locale; null for the current language.
 * @param bool        $prevent_over_translation Whether to wrap the result in `data-no-translation`.
 * @return string
 */
function trp_translate( $content, $language = null, $prevent_over_translation = true ) {
	return '';
}
