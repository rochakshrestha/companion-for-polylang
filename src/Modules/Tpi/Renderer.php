<?php
/**
 * Renders the requested page in a WP-CLI process, and reads what `verify` compares from it.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Tpi;

use CompanionForPolylang\Compat\TranslatePress\Adapter as TranslatePress;

defined( 'ABSPATH' ) || exit;

/**
 * Runs the front end for the URL WP-CLI was given with `--url`, in-process: no HTTP, so a staging site
 * behind a password or `noindex` renders the same (TPI-20). In the TranslatePress context the page goes
 * through TranslatePress's `translate_page()`, as its output buffer would send it.
 */
final class Renderer {

	/**
	 * Closure added to locale filters when switch_to_locale() refuses a locale with no core pack.
	 *
	 * @var callable|null
	 */
	private static $forced_locale_filter = null;

	/**
	 * Locale before a forced locale switch, to restore when the render ends.
	 *
	 * @var string
	 */
	private static string $forced_previous_locale = '';

	/**
	 * Renders the page and writes `{status, location, html}` as JSON to a file. The result never goes to
	 * standard output, which TranslatePress's buffer would translate. Every database write of the render
	 * is rolled back.
	 *
	 * @param string $file   Output file.
	 * @param string $source TranslatePress context: the URL with the source's slugs, or ''.
	 */
	public static function to_file( string $file, string $source = '' ): void {
		if ( '' === $file ) {
			return;
		}
		global $wpdb;
		// A render writes nothing: WordPress would store the rewrite rules it builds when there are
		// none, which in the TranslatePress context are rules without Polylang's languages.
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		try {
			// Without the SEO Pack add-on nothing reads translated slugs: WordPress would find the imported
			// Polylang page at that address, or nothing. TranslatePress took the language when it loaded.
			if ( '' !== $source && ! class_exists( 'TRP_Slug_Query', false ) ) {
				$_SERVER['REQUEST_URI'] = (string) wp_parse_url( $source, PHP_URL_PATH );
			}
			$result = self::render();
		} finally {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		file_put_contents( $file, (string) wp_json_encode( $result ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A temporary file of the command.
	}

	/**
	 * Renders the page of the current request.
	 *
	 * @return array{status: int, location: string, html: string}
	 */
	public static function render(): array {
		global $wp;

		$status = 200;
		add_filter(
			'status_header',
			static function ( $header, $code ) use ( &$status ) {
				$status = (int) $code;
				return $header;
			},
			PHP_INT_MAX,
			2
		);
		// Before every other wp_redirect callback: WP-CLI's bootstrap guard (priority 10) returns false
		// and would otherwise replace the real location with false in the filter chain before we see it.
		add_filter( // @phpstan-ignore return.missing (it throws to stop the render and never returns)
			'wp_redirect',
			static function ( $location, $code ): never {
				throw new RenderRedirect( (string) $location, (int) $code ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Caught below, never printed.
			},
			PHP_INT_MIN,
			2
		);

		$level = ob_get_level();
		ob_start();
		$switched = false;
		try {
			$wp->main();
			$switched = self::switch_locale();
			if ( ! defined( 'WP_USE_THEMES' ) ) {
				define( 'WP_USE_THEMES', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant.
			}
			require ABSPATH . 'wp-includes/template-loader.php';
		} catch ( RenderRedirect $redirect ) {
			if ( $switched ) {
				self::restore_locale();
			}
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
			return array(
				'status'   => $redirect->status,
				'location' => $redirect->location,
				'html'     => '',
			);
		}
		while ( ob_get_level() > $level + 1 ) {
			ob_end_flush();
		}
		$html = (string) ob_get_clean();
		if ( $switched ) {
			self::restore_locale();
		}
		if ( TranslatePress::loaded() ) {
			$html = TranslatePress::translate_current( $html );
		}
		return array(
			'status'   => $status,
			'location' => '',
			'html'     => $html,
		);
	}

	/**
	 * Loads the request language's WordPress translations in the verify child, so theme and plugin
	 * gettext strings (such as a tag archive's "Tag:") are in the page's language, not the site default.
	 *
	 * @return bool Whether the locale was switched.
	 */
	private static function switch_locale(): bool {
		self::$forced_locale_filter   = null;
		self::$forced_previous_locale = '';
		$locale                       = self::requested_locale();
		if ( '' === $locale && isset( $GLOBALS['TRP_LANGUAGE'] ) && is_string( $GLOBALS['TRP_LANGUAGE'] ) && preg_match( '/^[a-z]{2,3}(?:_[A-Z]{2})?$/', $GLOBALS['TRP_LANGUAGE'] ) ) {
			$locale = $GLOBALS['TRP_LANGUAGE'];
		}
		if ( '' === $locale ) {
			return false;
		}
		if ( determine_locale() !== $locale && switch_to_locale( $locale ) ) {
			return true;
		}
		// switch_to_locale() only accepts locales with a core language pack in wp-content/languages,
		// and can leave text domains loaded in the site default when the locale was already filtered.
		// Force the locale and reload all loaded text domains for this render.
		$filter                       = static fn(): string => $locale;
		self::$forced_locale_filter   = $filter;
		self::$forced_previous_locale = determine_locale();
		add_filter( 'locale', $filter, PHP_INT_MAX );
		add_filter( 'determine_locale', $filter, PHP_INT_MAX );
		self::reload_textdomains( $locale );
		return true;
	}

	/**
	 * The locale of the language requested by the URL: its first path segment, a `lang` query
	 * argument, or the current/default Polylang language when no language is explicit in the URL.
	 */
	private static function requested_locale(): string {
		if ( ! function_exists( 'pll_languages_list' ) ) {
			return '';
		}
		$slugs   = array_values( array_map( 'strval', (array) pll_languages_list( array( 'fields' => 'slug' ) ) ) );
		$locales = array_values( array_map( 'strval', (array) pll_languages_list( array( 'fields' => 'locale' ) ) ) );
		$map     = array();
		foreach ( $slugs as $i => $slug ) {
			if ( '' !== $slug && isset( $locales[ $i ] ) && '' !== $locales[ $i ] ) {
				$map[ $slug ] = $locales[ $i ];
			}
		}
		$uri   = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$query = array();
		parse_str( (string) wp_parse_url( $uri, PHP_URL_QUERY ), $query );
		foreach ( array(
			'lang'     => $query['lang'] ?? '',
			'language' => $query['language'] ?? '',
		) as $key ) {
			if ( is_string( $key ) && isset( $map[ $key ] ) ) {
				return $map[ $key ];
			}
		}
		$path  = rawurldecode( (string) wp_parse_url( $uri, PHP_URL_PATH ) );
		$bits  = array_values( array_filter( explode( '/', trim( $path, '/' ) ), static fn( string $bit ): bool => '' !== $bit ) );
		$first = (string) ( $bits[0] ?? '' );
		if ( '' !== $first && isset( $map[ $first ] ) ) {
			return $map[ $first ];
		}
		if ( function_exists( 'pll_current_language' ) ) {
			$current = pll_current_language( 'locale' );
			if ( is_string( $current ) && '' !== $current ) {
				return $current;
			}
		}
		$default = function_exists( 'pll_default_language' ) ? pll_default_language( 'locale' ) : '';
		return is_string( $default ) ? $default : '';
	}

	/**
	 * Restores the locale after a render.
	 */
	private static function restore_locale(): void {
		if ( null !== self::$forced_locale_filter ) {
			$previous = self::$forced_previous_locale;
			remove_filter( 'locale', self::$forced_locale_filter, PHP_INT_MAX );
			remove_filter( 'determine_locale', self::$forced_locale_filter, PHP_INT_MAX );
			self::$forced_locale_filter   = null;
			self::$forced_previous_locale = '';
			if ( '' !== $previous ) {
				self::reload_textdomains( $previous );
			}
			return;
		}
		restore_previous_locale();
	}

	/**
	 * Reloads the translations of every loaded domain in a locale.
	 *
	 * @param string $locale Locale.
	 */
	private static function reload_textdomains( string $locale ): void {
		global $l10n;
		$domains = is_array( $l10n ) ? array_keys( $l10n ) : array();
		load_default_textdomain( $locale );
		foreach ( $domains as $domain ) {
			if ( 'default' === $domain ) {
				continue;
			}
			unload_textdomain( (string) $domain, true );
			get_translations_for_domain( (string) $domain );
		}
		if ( class_exists( '\WP_Translation_Controller' ) ) {
			\WP_Translation_Controller::get_instance()->set_locale( $locale );
		}
	}

	/**
	 * What `verify` compares in a rendered page.
	 *
	 * @param string $html Page.
	 * @return array{lang: string, title: string, description: string, h1: string, canonical: string, robots: string, hreflang: array<string, string>, og_title: string, og_description: string}
	 */
	public static function head( string $html ): array {
		$out = array(
			'lang'           => '',
			'title'          => '',
			'description'    => '',
			'h1'             => '',
			'canonical'      => '',
			'robots'         => '',
			'hreflang'       => array(),
			'og_title'       => '',
			'og_description' => '',
		);
		if ( preg_match( '#<html\b[^>]*\blang=["\']([^"\']*)["\']#i', $html, $m ) ) {
			$out['lang'] = $m[1];
		}
		if ( preg_match( '#<title\b[^>]*>(.*?)</title>#is', $html, $m ) ) {
			$out['title'] = self::text( $m[1] );
		}
		if ( preg_match( '#<h1\b[^>]*>(.*?)</h1>#is', $html, $m ) ) {
			$out['h1'] = self::text( wp_strip_all_tags( $m[1] ) );
		}
		if ( preg_match_all( '#<(?:meta|link)\b[^>]*>#i', $html, $tags ) ) {
			foreach ( $tags[0] as $tag ) {
				$attrs = self::attributes( $tag );
				$name  = strtolower( $attrs['name'] ?? $attrs['property'] ?? '' );
				$rel   = strtolower( $attrs['rel'] ?? '' );
				if ( 'description' === $name && '' === $out['description'] ) {
					$out['description'] = self::text( $attrs['content'] ?? '' );
				} elseif ( 'robots' === $name && '' === $out['robots'] ) {
					$out['robots'] = self::text( $attrs['content'] ?? '' );
				} elseif ( 'og:title' === $name ) {
					$out['og_title'] = self::text( $attrs['content'] ?? '' );
				} elseif ( 'og:description' === $name ) {
					$out['og_description'] = self::text( $attrs['content'] ?? '' );
				} elseif ( 'canonical' === $rel && '' === $out['canonical'] ) {
					$out['canonical'] = html_entity_decode( $attrs['href'] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				} elseif ( 'alternate' === $rel && isset( $attrs['hreflang'] ) ) {
					$out['hreflang'][ strtolower( $attrs['hreflang'] ) ] = html_entity_decode( $attrs['href'] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				}
			}
		}
		ksort( $out['hreflang'] );
		return $out;
	}

	/**
	 * A tag's attributes.
	 *
	 * @param string $tag Tag.
	 * @return array<string, string>
	 */
	private static function attributes( string $tag ): array {
		$out = array();
		if ( preg_match_all( '#([a-zA-Z_:-]+)\s*=\s*("([^"]*)"|\'([^\']*)\')#', $tag, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $attr ) {
				$out[ strtolower( $attr[1] ) ] = $attr[3] ?? '';
				if ( '' === $out[ strtolower( $attr[1] ) ] && isset( $attr[4] ) ) {
					$out[ strtolower( $attr[1] ) ] = $attr[4];
				}
			}
		}
		return $out;
	}

	/**
	 * Visible page text for `verify --compare-text`: head, script, style, template and comment contents
	 * are removed, tags stripped, entities decoded and whitespace collapsed (TPI-20).
	 *
	 * @param string $html Page HTML.
	 */
	public static function visible_text( string $html ): string {
		$html = (string) preg_replace( '#<!--.*?-->#s', ' ', $html );
		$html = (string) preg_replace( '#<(?:script|style|noscript|template)\b[^>]*>.*?</(?:script|style|noscript|template)>#is', ' ', $html );
		$html = (string) preg_replace( '#<head\b[^>]*>.*?</head>#is', ' ', $html );
		$html = (string) preg_replace( '#<[^>]+>#', ' ', $html );
		$text = html_entity_decode( $html, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( (string) preg_replace( '/[\s\x{00A0}]+/u', ' ', $text ) );
	}

	/**
	 * Visible text split into the main content (`<main>` elements) and page chrome (everything else:
	 * header, footer, menus and the language switcher, issue #279). A page without a `<main>` element
	 * falls back to one main region so full-text comparison still works. The filter
	 * `cfpll_tpi_text_regions` may return different `main` and `chrome` strings for a theme that does
	 * not use `<main>`.
	 *
	 * @param string $html Page HTML.
	 * @return array{main: string, chrome: string, has_main: bool}
	 */
	public static function visible_regions( string $html ): array {
		$main_parts = array();
		$rest       = preg_replace_callback(
			'#<main\b[^>]*>(.*?)</main>#is',
			static function ( array $matches ) use ( &$main_parts ): string {
				$main_parts[] = $matches[1];
				return ' ';
			},
			$html
		);
		if ( null === $rest || array() === $main_parts ) {
			$regions = array(
				'main'     => self::visible_text( $html ),
				'chrome'   => '',
				'has_main' => false,
			);
		} else {
			$regions = array(
				'main'     => self::visible_text( implode( ' ', $main_parts ) ),
				'chrome'   => self::visible_text( $rest ),
				'has_main' => true,
			);
		}
		$filtered = apply_filters( 'cfpll_tpi_text_regions', $regions, $html );
		if (
			is_array( $filtered )
			&& isset( $filtered['main'], $filtered['chrome'] )
			&& is_string( $filtered['main'] )
			&& is_string( $filtered['chrome'] )
		) {
			return array(
				'main'     => $filtered['main'],
				'chrome'   => $filtered['chrome'],
				'has_main' => ! empty( $filtered['has_main'] ),
			);
		}
		return $regions;
	}

	/**
	 * Text as printed: entities decoded, whitespace collapsed.
	 *
	 * @param string $text Text.
	 */
	private static function text( string $text ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	}
}
