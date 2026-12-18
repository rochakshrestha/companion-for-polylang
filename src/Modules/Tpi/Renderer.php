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
		add_filter( // @phpstan-ignore return.missing (it throws to stop the render and never returns)
			'wp_redirect',
			static function ( $location, $code ): never {
				throw new RenderRedirect( (string) $location, (int) $code ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Caught below, never printed.
			},
			PHP_INT_MAX,
			2
		);

		$level = ob_get_level();
		ob_start();
		try {
			$wp->main();
			if ( ! defined( 'WP_USE_THEMES' ) ) {
				define( 'WP_USE_THEMES', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant.
			}
			require ABSPATH . 'wp-includes/template-loader.php';
		} catch ( RenderRedirect $redirect ) {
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
	 * Text as printed: entities decoded, whitespace collapsed.
	 *
	 * @param string $text Text.
	 */
	private static function text( string $text ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	}
}
