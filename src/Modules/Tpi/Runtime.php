<?php
/**
 * Front-end behaviour of imported content.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Tpi;

use CompanionForPolylang\Polylang\Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * Legacy 301s (TPI-12, TPI-13, TPI-16), literal SEO output (TPI-10) and hreflang region variants
 * (TPI-17). Each part is hooked only while its setting is on, and none adds a database query to a
 * request for a page that is not imported (TPI-24).
 */
final class Runtime {

	/**
	 * WordPress's `post_name` limit, in bytes.
	 */
	private const SLUG_LIMIT = 200;

	/**
	 * Polylang.
	 *
	 * @var Adapter
	 */
	private Adapter $polylang;

	/**
	 * Constructor.
	 *
	 * @param Adapter $polylang Polylang.
	 */
	public function __construct( Adapter $polylang ) {
		$this->polylang = $polylang;
	}

	/**
	 * Adds the hooks of the settings that are on.
	 *
	 * @param array<string, mixed> $settings Module settings.
	 */
	public function hook( array $settings ): void {
		if ( ! empty( $settings['legacy_redirects'] ) ) {
			add_action( 'parse_request', array( $this, 'parse_request' ), 1 );
			add_action( 'template_redirect', array( $this, 'not_found' ), 1 );
		}
		if ( ! empty( $settings['literal_seo'] ) ) {
			add_filter( 'pre_get_document_title', array( $this, 'document_title' ), 99 );
			add_filter( 'rank_math/frontend/description', array( $this, 'description' ), 99 );
			add_filter( 'rank_math/opengraph/facebook/og_title', array( $this, 'title' ), 99 );
			add_filter( 'rank_math/opengraph/facebook/og_description', array( $this, 'description' ), 99 );
			add_filter( 'rank_math/opengraph/twitter/twitter_title', array( $this, 'title' ), 99 );
			add_filter( 'rank_math/opengraph/twitter/twitter_description', array( $this, 'description' ), 99 );
			add_filter( 'wpseo_title', array( $this, 'title' ), 99 );
			add_filter( 'wpseo_metadesc', array( $this, 'description' ), 99 );
			add_filter( 'wpseo_opengraph_title', array( $this, 'title' ), 99 );
			add_filter( 'wpseo_opengraph_desc', array( $this, 'description' ), 99 );
			add_filter( 'wpseo_twitter_title', array( $this, 'title' ), 99 );
			add_filter( 'wpseo_twitter_description', array( $this, 'description' ), 99 );
		}
		if ( ! empty( $settings['hreflang_regions'] ) ) {
			add_filter( 'pll_rel_hreflang_attributes', array( $this, 'hreflang' ), 20 ); // After SLUG's x-default (10).
		}
	}

	/**
	 * Before the main query: an address whose last segment is over 200 bytes answers 301 to the post
	 * that stores it (TPI-12), and TranslatePress's word for `page` answers 301 to `page` (TPI-13).
	 *
	 * @param mixed $wp WordPress environment.
	 */
	public function parse_request( mixed $wp ): void {
		if ( ! $wp instanceof \WP ) {
			return;
		}
		$path = trim( (string) $wp->request, '/' );
		if ( '' === $path ) {
			return;
		}
		$segments = explode( '/', $path );

		$last    = strtolower( (string) end( $segments ) );
		$encoded = implode( '-', array_map( 'rawurlencode', explode( '-', rawurldecode( $last ) ) ) );
		if ( strlen( $last ) > self::SLUG_LIMIT || strlen( $encoded ) > self::SLUG_LIMIT ) {
			$this->redirect_legacy( $last, $segments[0] );
			return;
		}

		$words = self::pagination();
		$lang  = $segments[0];
		if ( count( $segments ) >= 3 && isset( $words[ $lang ] ) && $segments[ count( $segments ) - 2 ] === $words[ $lang ] && ctype_digit( $last ) ) {
			$segments[ count( $segments ) - 2 ] = 'page';
			$query                              = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_QUERY ) : '';
			$url                                = home_url( '/' . implode( '/', $segments ) . '/' ) . ( '' !== $query ? '?' . $query : '' );
			wp_safe_redirect( $url, 301 );
			exit;
		}
	}

	/**
	 * A TranslatePress slug that WordPress made unique answers 301 to its post (TPI-16): on a 404, or
	 * where the slug opened a post in another language than the URL's. Before Polylang's canonical
	 * redirect (`template_redirect` 4).
	 */
	public function not_found(): void {
		global $wp;
		if ( ! $wp instanceof \WP ) {
			return;
		}
		$lang = (string) $this->polylang->current_language();
		if ( ! is_404() ) {
			// WordPress found the slug's post in another language: Polylang would redirect to it (TPI-16).
			$id = is_singular() ? (int) get_queried_object_id() : 0;
			if ( $id <= 0 || '' === $lang || $this->polylang->post_language( $id ) === $lang ) {
				return;
			}
		}
		$segments = explode( '/', trim( (string) $wp->request, '/' ) );
		$last     = strtolower( (string) end( $segments ) );
		if ( '' !== $last ) {
			$this->redirect_legacy( $last, $lang, true );
		}
	}

	/**
	 * Answers 301 to the imported post whose old slug this is, preferring the language of the URL.
	 *
	 * @param string $slug Last path segment.
	 * @param string $lang   Language slug of the URL, or another first segment.
	 * @param bool   $strict Only a post in that language.
	 */
	private function redirect_legacy( string $slug, string $lang, bool $strict = false ): void {
		$decoded    = rawurldecode( $slug );
		$encoded    = strtolower( implode( '-', array_map( 'rawurlencode', explode( '-', $decoded ) ) ) );
		$candidates = array_values( array_unique( array_filter( array( strtolower( $slug ), $decoded, $encoded ) ) ) );
		$ids        = array();
		foreach ( $candidates as $candidate ) {
			$ids = get_posts(
				array(
					'post_type'      => array_values( get_post_types( array( 'public' => true ) ) ),
					'post_status'    => 'publish',
					'posts_per_page' => 10,
					'fields'         => 'ids',
					'meta_key'       => Writer::LEGACY_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value'     => $candidate, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					'lang'           => '',
					'no_found_rows'  => true,
				)
			);
			if ( array() !== $ids ) {
				break;
			}
		}
		if ( array() === $ids ) {
			return;
		}
		$target = $strict ? 0 : (int) $ids[0];
		foreach ( $ids as $id ) {
			if ( $this->polylang->post_language( (int) $id ) === $lang ) {
				$target = (int) $id;
				break;
			}
		}
		if ( $target <= 0 ) {
			return;
		}
		$url = get_permalink( $target );
		if ( is_string( $url ) && '' !== $url ) {
			wp_safe_redirect( $url, 301 );
			exit;
		}
	}

	/**
	 * Language slug => TranslatePress's word for `page`, from the autoloaded options only: no query.
	 *
	 * @return array<string, string>
	 */
	private static function pagination(): array {
		$all   = wp_load_alloptions();
		$value = isset( $all[ Writer::PAGINATION_OPTION ] ) ? maybe_unserialize( $all[ Writer::PAGINATION_OPTION ] ) : array();
		return is_array( $value ) ? array_filter( $value, 'is_string' ) : array();
	}

	/**
	 * `<title>` of an imported post, exactly as stored (TPI-10).
	 *
	 * @param mixed $title Title.
	 * @return mixed
	 */
	public function document_title( mixed $title ): mixed {
		$literal = $this->literal( array( 'rank_math_title', '_yoast_wpseo_title' ) );
		return null === $literal ? $title : esc_html( $literal );
	}

	/**
	 * A social or SEO-plugin title of an imported post.
	 *
	 * @param mixed $title Title.
	 * @return mixed
	 */
	public function title( mixed $title ): mixed {
		return $this->literal( array( 'rank_math_title', '_yoast_wpseo_title' ) ) ?? $title;
	}

	/**
	 * A description of an imported post.
	 *
	 * @param mixed $description Description.
	 * @return mixed
	 */
	public function description( mixed $description ): mixed {
		return $this->literal( array( 'rank_math_description', '_yoast_wpseo_metadesc' ) ) ?? $description;
	}

	/**
	 * The first stored value of an imported singular post, unless it holds an SEO-plugin variable.
	 *
	 * @param string[] $keys Meta keys.
	 */
	private function literal( array $keys ): ?string {
		$id = (int) get_queried_object_id();
		if ( ! is_singular() ) {
			if ( ! is_home() ) {
				return null;
			}
			if ( $id <= 0 ) {
				$id = (int) get_option( 'page_for_posts' );
			}
		}
		if ( $id <= 0 || '' === (string) get_post_meta( $id, Writer::RUN_META, true ) ) {
			return null;
		}
		foreach ( $keys as $key ) {
			$value = get_post_meta( $id, $key, true );
			if ( is_string( $value ) && '' !== $value ) {
				if ( preg_match( '/%%?[a-z_]+(\([^)]*\))?%%?/i', $value ) ) {
					return null;
				}
				// A value kept from the source (no translation) lets Rank Math and Yoast print it as they
				// do on the source, for example with their Capitalize Titles setting.
				if ( $this->from_source( $id, $key, $value ) ) {
					return null;
				}
				return $value;
			}
		}
		return null;
	}

	/**
	 * Whether a stored SEO value is the source post's value, not a translation.
	 *
	 * @param int    $id    Imported post.
	 * @param string $key   Meta key.
	 * @param string $value Stored value.
	 */
	private function from_source( int $id, string $key, string $value ): bool {
		$translations = $this->polylang->post_translations( $id );
		$default      = (string) $this->polylang->default_language();
		if ( isset( $translations[ $default ] ) && $translations[ $default ] !== $id ) {
			$source = get_post_meta( $translations[ $default ], $key, true );
			return is_string( $source ) && $source === $value;
		}
		return false;
	}

	/**
	 * Adds each language's region variant next to its language code (TPI-17).
	 *
	 * @param mixed $hreflangs URLs keyed by hreflang value.
	 * @return mixed
	 */
	public function hreflang( mixed $hreflangs ): mixed {
		if ( ! is_array( $hreflangs ) ) {
			return $hreflangs;
		}
		foreach ( $this->polylang->language_locales() as $locale ) {
			$code   = strtolower( (string) strtok( $locale, '-' ) );
			$region = $locale;
			if ( $region !== $code && isset( $hreflangs[ $code ] ) && ! isset( $hreflangs[ $region ] ) ) {
				$hreflangs[ $region ] = $hreflangs[ $code ];
			}
		}
		return $hreflangs;
	}
}
