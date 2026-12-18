<?php
/**
 * Block-theme chrome and string translation (docs/specs/chrome.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Chrome;

use CompanionForPolylang\Modules\HasSettings;
use CompanionForPolylang\Polylang\Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * Translates rendered front-end chrome in non-default languages with the dictionary stored by
 * `Strings`: rendered blocks except post content and post title (CHROME-04), links inside that
 * chrome to the translated posts and terms (CHROME-05), and theme or plugin gettext strings
 * (CHROME-07). Off by default; it overlaps Polylang Pro's string translation, so it stays off while
 * `POLYLANG_PRO` is defined (CHROME-03). It does nothing in the default language, in admin, REST,
 * feed, AJAX, cron or WP-CLI requests, and reads the dictionary at most once per request (CHROME-09).
 * It also renders the server-rendered language switcher block and shortcode (CHROME-08) and its
 * read-only settings tab (CHROME-10).
 */
final class ChromeModule implements HasSettings {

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
		add_shortcode( 'cfpll_language_switcher', array( $this, 'render_switcher' ) );
		if ( \WP_Block_Type_Registry::get_instance()->is_registered( 'cfpll/language-switcher' ) ) {
			unregister_block_type( 'cfpll/language-switcher' );
		}
		register_block_type(
			'cfpll/language-switcher',
			array(
				'render_callback' => array( $this, 'render_switcher' ),
			)
		);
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
		if ( in_array( $name, array( 'core/post-content', 'core/post-title', 'cfpll/language-switcher' ), true ) ) {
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
	 * Renders the switcher for the `[cfpll_language_switcher]` shortcode and the
	 * `cfpll/language-switcher` block (CHROME-08).
	 *
	 * One nav with one link per language from `pll_the_languages( [ 'raw' => true ] )`. A label is
	 * the current language's dictionary entry `language-switcher:<slug>` when present and not empty,
	 * otherwise the language name from Polylang. Only on a non-default language request is the
	 * dictionary read (CHROME-09).
	 */
	public function render_switcher(): string {
		$items = pll_the_languages( array( 'raw' => true ) );
		if ( ! is_array( $items ) || array() === $items ) {
			return '';
		}
		$labels = $this->active() ? $this->dictionary() : array();
		$html   = '<nav class="cfpll-language-switcher">';
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$slug   = (string) ( $item['slug'] ?? '' );
			$name   = (string) ( $item['name'] ?? '' );
			$label  = $labels[ 'language-switcher:' . $slug ] ?? '';
			$label  = '' !== $label ? $label : $name;
			$locale = (string) ( $item['locale'] ?? '' );
			$html  .= '<a href="' . esc_url( (string) ( $item['url'] ?? '' ) ) . '"'
				. ' hreflang="' . esc_attr( $locale ) . '"'
				. ' lang="' . esc_attr( $locale ) . '"';
			if ( ! empty( $item['is_current'] ) ) {
				$html .= ' aria-current="true"';
			}
			$html .= '>' . esc_html( $label ) . '</a>';
		}
		return $html . '</nav>';
	}

	/**
	 * No settings of its own: the Chrome tab is a read-only audit (CHROME-10).
	 *
	 * @return array<string, mixed>
	 */
	public function default_settings(): array {
		return array();
	}

	/**
	 * No settings of its own: always stores an empty array.
	 *
	 * @param mixed $input Raw input.
	 * @return array<string, mixed>
	 */
	public function sanitize_settings( mixed $input ): array {
		unset( $input );
		return array();
	}

	/**
	 * Renders the read-only audit: per language, the loaded count and up to 100 missing originals
	 * from `Strings::audit()`, then the total missing count when more than 100 exist (CHROME-10).
	 *
	 * @param array<string, mixed> $values      Current values (unused: no settings).
	 * @param string               $name_prefix Field name prefix (unused: no fields).
	 */
	public function render_settings( array $values, string $name_prefix ): void {
		unset( $values, $name_prefix );
		$status = Strings::status();
		$loaded = 0;
		foreach ( $status as $row ) {
			$loaded += (int) $row['strings'];
		}
		if ( 0 === $loaded ) {
			echo '<p class="cfpll-chrome-empty">' . esc_html__( 'No chrome strings loaded.', 'companion-for-polylang' ) . '</p>';
			return;
		}

		$slugs    = array_values( (array) pll_languages_list( array( 'fields' => 'slug' ) ) );
		$names    = array_values( (array) pll_languages_list( array( 'fields' => 'name' ) ) );
		$audit    = Strings::audit();
		$sections = '';
		foreach ( $slugs as $i => $slug ) {
			$slug      = (string) $slug;
			$name      = (string) ( $names[ $i ] ?? $slug );
			$count     = (int) ( $status[ $slug ]['strings'] ?? 0 );
			$missing   = isset( $audit[ $slug ] ) && is_array( $audit[ $slug ] ) ? $audit[ $slug ] : array();
			$sections .= '<section class="cfpll-chrome-language" data-language="' . esc_attr( $slug ) . '">';
			$sections .= '<h3>' . esc_html( $name . ' (' . $slug . ')' ) . '</h3>';
			$sections .= '<p class="cfpll-chrome-loaded">' . esc_html(
				sprintf(
				/* translators: %d: number of loaded strings. */
					_n( '%d string loaded.', '%d strings loaded.', $count, 'companion-for-polylang' ),
					$count
				)
			) . '</p>';
			if ( array() !== $missing ) {
				$sections .= '<p>' . esc_html__( 'Missing originals:', 'companion-for-polylang' ) . '</p>';
				$sections .= '<ul class="cfpll-chrome-missing">';
				foreach ( array_slice( $missing, 0, 100 ) as $original ) {
					$sections .= '<li>' . esc_html( (string) $original ) . '</li>';
				}
				$sections .= '</ul>';
				$total     = count( $missing );
				if ( $total > 100 ) {
					$sections .= '<p class="cfpll-chrome-missing-total">' . esc_html(
						sprintf(
						/* translators: %d: total number of missing originals. */
							_n( '%d missing original in total.', '%d missing originals in total.', $total, 'companion-for-polylang' ),
							$total
						)
					) . '</p>';
				}
			}
			$sections .= '</section>';
		}
		echo $sections; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Every value is escaped above.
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
