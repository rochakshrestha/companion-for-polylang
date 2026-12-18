<?php
/**
 * Translates rendered chrome with the dictionary (docs/specs/chrome.md, CHROME-04 and CHROME-06).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Chrome;

defined( 'ABSPATH' ) || exit;

/**
 * Applies a dictionary to a rendered HTML fragment. Only text nodes are translated: tags, attributes
 * and block comments stay byte-identical. A key is applied at most once per text node, so a value
 * that is also a key is not translated again. A translation is plain text except for `<a href>`
 * links, which must point at an http(s) or site-relative URL; everything else in it is escaped.
 */
final class Translator {

	/**
	 * Applies a dictionary to the text of a rendered fragment.
	 *
	 * @param string                $html       Rendered fragment.
	 * @param array<string, string> $dictionary Original => translation.
	 * @param callable|null         $map_link   Maps a link URL to its translated URL, or null.
	 */
	public static function apply( string $html, array $dictionary, ?callable $map_link = null ): string {
		$dictionary = array_filter( $dictionary, static fn( $translation ): bool => is_string( $translation ) && '' !== $translation );
		if ( array() === $dictionary ) {
			return $html;
		}
		$parts = preg_split( '/(<!--.*?-->|<[^>]*>)/s', $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		$out   = '';
		foreach ( is_array( $parts ) ? $parts : array() as $part ) {
			$out .= str_starts_with( $part, '<' ) ? $part : self::text( $part, $dictionary, $map_link );
		}
		return $out;
	}

	/**
	 * One text node: each dictionary key replaced once (longest key first), then made safe.
	 *
	 * @param string                $text       Text node.
	 * @param array<string, string> $dictionary Original => translation.
	 * @param callable|null         $map_link   Link mapper.
	 */
	private static function text( string $text, array $dictionary, ?callable $map_link ): string {
		if ( '' === $text || array() === $dictionary ) {
			return $text;
		}
		if ( 1 !== preg_match( '/^(\s*)(.*?)(\s*)$/us', $text, $parts ) ) {
			return $text;
		}
		$core = $parts[2];
		if ( '' === $core ) {
			return $text;
		}
		$translation = $dictionary[ $core ] ?? null;
		if ( ! is_string( $translation ) ) {
			$decoded     = html_entity_decode( $core, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$translation = $dictionary[ $decoded ] ?? null;
			if ( ! is_string( $translation ) ) {
				$collapsed   = preg_replace( '/\s+/u', ' ', $decoded );
				$translation = is_string( $collapsed ) ? ( $dictionary[ trim( $collapsed ) ] ?? null ) : null;
			}
		}
		if ( ! is_string( $translation ) ) {
			return $text; // No match: leave the node byte-identical, entities included.
		}
		return $parts[1] . self::safe( $translation, $map_link ) . $parts[3];
	}

	/**
	 * The translated text made safe: only `<a href>` survives (other attributes and tags are dropped),
	 * its URL is mapped and must be http(s) or site-relative, and the rest is escaped.
	 *
	 * @param string        $text     Translated text.
	 * @param callable|null $map_link Link mapper.
	 */
	private static function safe( string $text, ?callable $map_link ): string {
		$links = array();
		$text  = (string) preg_replace_callback(
			'#<a\b([^>]*)>(.*?)</a>#is',
			static function ( array $found ) use ( &$links, $map_link ): string {
				if ( 1 !== preg_match( '#\bhref\s*=\s*(["\'])(.*?)\1#i', $found[1], $href ) ) {
					return $found[2];
				}
				$url = html_entity_decode( $href[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				if ( null !== $map_link ) {
					$url = (string) call_user_func( $map_link, $url );
				}
				if ( ! self::safe_url( $url ) ) {
					return $found[2];
				}
				$token           = 'CFPLLLINK' . count( $links ) . 'CFPLL';
				$links[ $token ] = '<a href="' . esc_url( $url ) . '">' . esc_html( $found[2] ) . '</a>';
				return $token;
			},
			$text
		);
		return strtr( esc_html( $text ), $links );
	}

	/**
	 * Whether a URL may be a link: http, https or site-relative.
	 *
	 * @param string $url URL.
	 */
	private static function safe_url( string $url ): bool {
		if ( str_starts_with( $url, '/' ) && ! str_starts_with( $url, '//' ) ) {
			return true;
		}
		return in_array( strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ), array( 'http', 'https' ), true );
	}
}
