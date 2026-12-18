<?php
/**
 * Block-theme chrome and string translation (docs/specs/chrome.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Chrome;

use CompanionForPolylang\Modules\ModuleInterface;
use CompanionForPolylang\Polylang\Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * Translates rendered front-end chrome in non-default languages with the dictionary stored by
 * `Strings`: rendered blocks except post content and post title (CHROME-04), links inside that
 * chrome to the translated posts and terms (CHROME-05), and theme or plugin gettext strings
 * (CHROME-07). Off by default; it overlaps Polylang Pro's string translation, so it stays off while
 * `POLYLANG_PRO` is defined (CHROME-03). It does nothing in the default language, in admin, REST,
 * feed, AJAX, cron or WP-CLI requests, and reads the dictionary at most once per request (CHROME-09).
 */
final class ChromeModule implements ModuleInterface {

	public const ID = 'chrome';

	/**
	 * The current language's dictionary, read once.
	 *
	 * @var array<string, string>
	 */
	private array $dictionary = array();

	/**
	 * Whether the dictionary was read.
	 *
	 * @var bool
	 */
	private bool $loaded = false;

	/**
	 * Module id.
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * Title.
	 */
	public function title(): string {
		return __( 'Block theme chrome', 'companion-for-polylang' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Translates the texts of your theme and blocks (template parts, menus, synced patterns, archive headings and theme strings) with a string dictionary per language, and maps their links to the translated pages. It does not touch post content or titles.', 'companion-for-polylang' );
	}

	/**
	 * Polylang Pro has its own string translation.
	 */
	public function overlaps_pro(): bool {
		return true;
	}

	/**
	 * Adds the front-end hooks, none in admin, REST, feed, AJAX, cron or WP-CLI requests.
	 *
	 * @param Adapter $polylang Polylang.
	 */
	public function register( Adapter $polylang ): void {
		unset( $polylang );
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || is_feed() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		add_filter( 'render_block', array( $this, 'render_block' ), 10, 2 );
		add_filter( 'gettext', array( $this, 'gettext' ), 10, 3 );
	}

	/**
	 * Translates one rendered block, except post content and post title, which Polylang translates.
	 *
	 * @param string                    $content Rendered block.
	 * @param array<string, mixed>|null $block   Block.
	 */
	public function render_block( $content, $block ): string {
		$content = (string) $content;
		if ( ! $this->active() ) {
			return $content;
		}
		$name = is_array( $block ) ? (string) ( $block['blockName'] ?? '' ) : '';
		if ( in_array( $name, array( 'core/post-content', 'core/post-title' ), true ) ) {
			return $content;
		}
		return Translator::apply( $content, $this->dictionary(), array( $this, 'map_link' ) );
	}

	/**
	 * Translates a theme or plugin string, unless another filter already did.
	 *
	 * @param string $translation Translation.
	 * @param string $text        Original.
	 * @param string $domain      Text domain.
	 */
	public function gettext( $translation, $text, $domain ): string {
		unset( $domain );
		$translation = (string) $translation;
		$text        = (string) $text;
		if ( ! $this->active() || $translation !== $text ) {
			return $translation;
		}
		return $this->dictionary()[ $text ] ?? $translation;
	}

	/**
	 * Maps a link in translated chrome to the translation of the post it points at, keeping the query
	 * string and the fragment. Another host, an unknown object and an object without translations
	 * stay as they are (CHROME-05).
	 *
	 * @param string $url URL.
	 */
	public function map_link( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || wp_parse_url( home_url(), PHP_URL_HOST ) !== ( $parts['host'] ?? '' ) ) {
			return $url;
		}
		$id = url_to_postid( $url );
		if ( 0 === $id && isset( $parts['query'] ) ) {
			parse_str( (string) $parts['query'], $query );
			$id = (int) ( $query['p'] ?? $query['page_id'] ?? 0 );
		}
		$translated = $id > 0 ? (int) pll_get_post( $id, (string) pll_current_language() ) : 0;
		if ( $translated <= 0 || $translated === $id ) {
			return $url;
		}
		$new = (string) get_permalink( $translated );
		if ( isset( $parts['query'] ) ) {
			parse_str( (string) $parts['query'], $query );
			$args = array();
			foreach ( $query as $key => $value ) {
				if ( is_scalar( $value ) ) {
					$args[ $key ] = (string) $value;
				}
			}
			$new = (string) add_query_arg( $args, $new );
		}
		if ( isset( $parts['fragment'] ) ) {
			$new .= '#' . $parts['fragment'];
		}
		return $new;
	}

	/**
	 * Whether the request is in a language other than the default one.
	 */
	private function active(): bool {
		$language = (string) pll_current_language();
		return '' !== $language && (string) pll_default_language() !== $language;
	}

	/**
	 * The current language's dictionary, read from the option once per request.
	 *
	 * @return array<string, string>
	 */
	private function dictionary(): array {
		if ( ! $this->loaded ) {
			$this->loaded = true;
			$stored       = get_option( Strings::OPTION );
			$language     = (string) pll_current_language();
			$strings      = is_array( $stored ) && is_array( $stored['languages'][ $language ] ?? null ) ? $stored['languages'][ $language ] : array();
			foreach ( $strings as $original => $translation ) {
				if ( is_string( $translation ) ) {
					$this->dictionary[ (string) $original ] = $translation;
				}
			}
		}
		return $this->dictionary;
	}
}
