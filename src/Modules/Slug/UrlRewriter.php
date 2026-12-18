<?php
/**
 * Translated base slugs in links, rewrite rules, canonical redirects and hreflang (docs/specs/slug.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Slug;

use CompanionForPolylang\Options;
use CompanionForPolylang\Polylang\Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * Puts each language's base in the URLs Polylang builds, and adds one rule set per language with
 * that language's base. Works in Polylang's directory URL mode only (`force_lang` 1): in every
 * other mode each method returns its input unchanged (SLUG-09).
 *
 * A URL path is read as: rewrite root, language prefix (`fr/`, none for the default language with
 * `hide_default`), permalink front, then the base.
 */
final class UrlRewriter {

	/**
	 * Polylang adapter.
	 *
	 * @var Adapter
	 */
	private Adapter $polylang;

	/**
	 * Types and their metadata.
	 *
	 * @var Types
	 */
	private Types $types;

	/**
	 * Reads the stored SLUG settings.
	 *
	 * @var \Closure
	 * @phpstan-var \Closure(): array<string, mixed>
	 */
	private \Closure $settings_reader;

	/**
	 * Stored settings, read once per request and after each save.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $settings = null;

	/**
	 * Metadata of the translated types with a base looked up so far, by key. A miss is not kept:
	 * the type may be registered later in the request.
	 *
	 * @var array<string, array{label: string, base: string, front: string, archive: bool}>
	 */
	private array $meta = array();

	/**
	 * Keys of the rewrite rules this class added, so Polylang leaves them as they are.
	 *
	 * @var array<string, true>
	 */
	private array $own_rules = array();

	/**
	 * Constructor.
	 *
	 * @param Adapter  $polylang        Polylang adapter.
	 * @param Types    $types           Types.
	 * @param \Closure $settings_reader Returns the module's settings.
	 *
	 * @phpstan-param \Closure(): array<string, mixed> $settings_reader
	 */
	public function __construct( Adapter $polylang, Types $types, \Closure $settings_reader ) {
		$this->polylang        = $polylang;
		$this->types           = $types;
		$this->settings_reader = $settings_reader;
	}

	/**
	 * Adds the hooks.
	 */
	public function hook(): void {
		add_filter( 'pll_post_type_link', array( $this, 'post_link' ), 10, 3 );
		add_filter( 'pll_term_link', array( $this, 'term_link' ), 10, 3 );
		add_filter( 'post_type_archive_link', array( $this, 'archive_link' ), 30, 2 ); // After Polylang's (20).
		add_filter( 'pll_get_archive_url', array( $this, 'translation_archive_url' ), 10, 2 );
		add_filter( 'rewrite_rules_array', array( $this, 'add_rules' ), 9 ); // Before Polylang's (10).
		add_filter( 'pll_modify_rewrite_rule', array( $this, 'keep_own_rule' ), 10, 2 );
		add_filter( 'pll_check_canonical_url', array( $this, 'canonical_url' ), 10, 2 );
		add_filter( 'pre_redirect_guess_404_permalink', array( $this, 'no_guess_for_foreign_base' ) );
		add_filter( 'pll_rel_hreflang_attributes', array( $this, 'hreflang' ) );
		add_filter( 'author_link', array( $this, 'special_author_link' ), 10, 3 );
		add_filter( 'search_link', array( $this, 'special_search_link' ), 10, 2 );
		add_filter( 'year_link', array( $this, 'special_date_link' ) );
		add_filter( 'month_link', array( $this, 'special_date_link' ) );
		add_filter( 'day_link', array( $this, 'special_date_link' ) );
		add_filter( 'feed_link', array( $this, 'special_feed_link' ), 10, 2 );
		add_filter( 'category_feed_link', array( $this, 'special_feed_link' ), 10, 2 );
		add_filter( 'tag_feed_link', array( $this, 'special_feed_link' ), 10, 2 );
		add_filter( 'taxonomy_feed_link', array( $this, 'special_feed_link' ), 10, 2 );
		add_action( 'update_option_' . Options::OPTION_NAME, array( $this, 'forget_settings' ), 0, 0 );
		add_action( 'add_option_' . Options::OPTION_NAME, array( $this, 'forget_settings' ), 0, 0 );
	}

	/**
	 * Drops the settings read so far, after a save.
	 */
	public function forget_settings(): void {
		$this->settings = null;
	}

	/**
	 * A post's permalink with the base of its language (`pll_post_type_link`).
	 *
	 * @param mixed $link     Link.
	 * @param mixed $language The post's language.
	 * @param mixed $post     Post.
	 * @return mixed
	 */
	public function post_link( mixed $link, mixed $language, mixed $post ): mixed {
		if ( ! is_string( $link ) || ! $post instanceof \WP_Post ) {
			return $link;
		}
		return $this->to_language_base( $link, 'post_type:' . $post->post_type, $this->polylang->language_slug( $language ) );
	}

	/**
	 * A term's link with the base of its language (`pll_term_link`).
	 *
	 * @param mixed $link     Link.
	 * @param mixed $language The term's language.
	 * @param mixed $term     Term.
	 * @return mixed
	 */
	public function term_link( mixed $link, mixed $language, mixed $term ): mixed {
		if ( ! is_string( $link ) || ! $term instanceof \WP_Term ) {
			return $link;
		}
		return $this->to_language_base( $link, 'taxonomy:' . $term->taxonomy, $this->polylang->language_slug( $language ) );
	}

	/**
	 * The post type archive link with the base of the current language (`post_type_archive_link`).
	 *
	 * @param mixed $link      Link.
	 * @param mixed $post_type Post type.
	 * @return mixed
	 */
	public function archive_link( mixed $link, mixed $post_type ): mixed {
		if ( ! is_string( $link ) || ! is_string( $post_type ) ) {
			return $link;
		}
		$meta = $this->meta( 'post_type:' . $post_type );
		if ( null === $meta || ! $meta['archive'] ) {
			return $link;
		}
		return $this->to_language_base( $link, 'post_type:' . $post_type, $this->polylang->current_language() );
	}

	/**
	 * The URL of the current post type archive in another language (`pll_get_archive_url`).
	 * Polylang builds it from the current URL, so it carries the current language's base.
	 *
	 * @param mixed $url      URL with the language switched.
	 * @param mixed $language Target language.
	 * @return mixed
	 */
	public function translation_archive_url( mixed $url, mixed $language ): mixed {
		if ( ! is_string( $url ) || ! $this->active() || ! is_post_type_archive() ) {
			return $url;
		}
		$post_type = get_query_var( 'post_type' );
		$lang      = $this->polylang->language_slug( $language );
		if ( ! is_string( $post_type ) || null === $lang ) {
			return $url;
		}
		$key  = 'post_type:' . $post_type;
		$meta = $this->meta( $key );
		if ( null === $meta || ! $meta['archive'] ) {
			return $url;
		}

		$target = $this->bases()[ $key ][ $lang ] ?? $meta['base'];
		foreach ( array_unique( array_merge( array( $meta['base'] ), array_values( $this->bases()[ $key ] ?? array() ) ) ) as $from ) {
			$swapped = $this->swap( $url, $lang, $meta['front'], $from, $target );
			if ( $swapped !== $url ) {
				return $swapped;
			}
		}
		return $url;
	}

	/**
	 * Author link with the language's author base (SLUG-19, SLUG-26).
	 *
	 * @param mixed $link    Link.
	 * @param mixed $author  Author ID.
	 * @param mixed $nicename Author nicename.
	 * @return mixed
	 */
	public function special_author_link( mixed $link, mixed $author = 0, mixed $nicename = '' ): mixed {
		unset( $author, $nicename );
		return is_string( $link ) ? $this->special_url( $link, 'author', $this->special_language() ) : $link;
	}

	/**
	 * Search link with the language's search base (SLUG-19).
	 *
	 * @param mixed $link   Link.
	 * @param mixed $search Query.
	 * @return mixed
	 */
	public function special_search_link( mixed $link, mixed $search = '' ): mixed {
		unset( $search );
		return is_string( $link ) ? $this->special_url( $link, 'search', $this->special_language() ) : $link;
	}

	/**
	 * Date archive link with the language's archive prefix (SLUG-19, SLUG-27).
	 *
	 * @param mixed $link Link.
	 * @return mixed
	 */
	public function special_date_link( mixed $link ): mixed {
		return is_string( $link ) ? $this->special_url( $link, 'archive', $this->special_language() ) : $link;
	}

	/**
	 * Feed link with the language's feed base (SLUG-19).
	 *
	 * @param mixed $link Link.
	 * @param mixed $feed Feed type.
	 * @return mixed
	 */
	public function special_feed_link( mixed $link, mixed $feed = '' ): mixed {
		unset( $feed );
		return is_string( $link ) ? $this->special_url( $link, 'feed', $this->special_language() ) : $link;
	}

	/**
	 * Current language slug for special links, falling back to the default language.
	 */
	private function special_language(): ?string {
		return $this->polylang->current_language() ?? $this->default_language();
	}

	/**
	 * The base a language uses for a special URL key, or its registered base.
	 *
	 * @param string      $key  Special key.
	 * @param string|null $lang Language slug.
	 */
	private function special_base( string $key, ?string $lang ): string {
		if ( null === $lang ) {
			$lang = $this->default_language() ?? '';
		}
		$stored = $this->bases();
		if ( isset( $stored[ $key ][ $lang ] ) && is_string( $stored[ $key ][ $lang ] ) ) {
			return $stored[ $key ][ $lang ];
		}
		$defaults = array(
			'author'  => 'author',
			'search'  => 'search',
			'archive' => '',
			'feed'    => 'feed',
		);
		return $defaults[ $key ] ?? '';
	}

	/**
	 * Rewrites a special WordPress URL into the language's base and language prefix.
	 *
	 * @param string      $url  URL.
	 * @param string      $key  Special key.
	 * @param string|null $lang Language slug.
	 */
	private function special_url( string $url, string $key, ?string $lang ): string {
		if ( null === $lang || ! $this->active() ) {
			return $url;
		}
		$parts = wp_parse_url( $url );
		$home  = wp_parse_url( home_url( '/' ) );
		if ( ! is_array( $parts ) || ! is_array( $home ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
			return $url;
		}
		$home_path = isset( $home['path'] ) && is_string( $home['path'] ) && '' !== $home['path'] ? trailingslashit( $home['path'] ) : '/';
		$path      = isset( $parts['path'] ) && is_string( $parts['path'] ) ? $parts['path'] : '/';
		$relative  = str_starts_with( $path, $home_path ) ? substr( $path, strlen( $home_path ) ) : ltrim( $path, '/' );
		$relative  = $this->strip_language_prefix( ltrim( $relative, '/' ) );
		$relative  = $this->apply_special_base( $key, $lang, $relative );
		$new_path  = $home_path . $this->language_prefix( $lang ) . ltrim( $relative, '/' );
		$out       = $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . $new_path;
		if ( isset( $parts['query'] ) && is_string( $parts['query'] ) && '' !== $parts['query'] ) {
			$out .= '?' . $parts['query'];
		}
		if ( isset( $parts['fragment'] ) && is_string( $parts['fragment'] ) && '' !== $parts['fragment'] ) {
			$out .= '#' . $parts['fragment'];
		}
		return $out;
	}

	/**
	 * Removes any language prefix from a relative path.
	 *
	 * @param string $relative Relative path.
	 */
	private function strip_language_prefix( string $relative ): string {
		foreach ( $this->polylang->language_slugs() as $slug ) {
			$prefix = ltrim( $this->language_prefix( $slug ), '/' );
			if ( '' !== $prefix && str_starts_with( $relative, $prefix ) ) {
				return substr( $relative, strlen( $prefix ) );
			}
		}
		return $relative;
	}

	/**
	 * Replaces or inserts a special base in a relative path.
	 *
	 * @param string $key      Special key.
	 * @param string $lang     Language slug.
	 * @param string $relative Relative path.
	 */
	private function apply_special_base( string $key, string $lang, string $relative ): string {
		$target   = $this->special_base( $key, $lang );
		$relative = ltrim( $relative, '/' );
		$segments = '' === $relative ? array() : explode( '/', $relative );
		if ( 'author' === $key || 'search' === $key ) {
			$default = 'author' === $key ? 'author' : 'search';
			if ( isset( $segments[0] ) && ( $segments[0] === $default || $segments[0] === $target ) ) {
				$segments[0] = $target;
			} else {
				array_unshift( $segments, $target );
			}
			return implode( '/', $segments );
		}
		if ( 'feed' === $key ) {
			foreach ( $segments as $i => $segment ) {
				if ( 'feed' === $segment || $segment === $target ) {
					$segments[ $i ] = $target;
				}
			}
			return implode( '/', $segments );
		}
		if ( 'archive' === $key ) {
			if ( '' === $target ) {
				return $relative;
			}
			if ( $relative === $target || str_starts_with( $relative, $target . '/' ) ) {
				return $relative;
			}
			return $target . '/' . $relative;
		}
		return $relative;
	}

	/**
	 * Adds, before Polylang prefixes the rules (`rewrite_rules_array`, priority 9), one copy of each
	 * rule under a translated base per language that has one: `products/…` gives `fr/produits/…`
	 * with `lang=fr`. Polylang's own rules stay, so a registered-base URL still resolves and is
	 * redirected by canonical_url().
	 *
	 * @param mixed $rules Rewrite rules.
	 * @return mixed
	 */
	public function add_rules( mixed $rules ): mixed {
		global $wp_rewrite;
		if ( ! is_array( $rules ) || ! $this->active() || ! $wp_rewrite instanceof \WP_Rewrite ) {
			return $rules;
		}
		$root  = (string) $wp_rewrite->root;
		$added = array();

		foreach ( $this->bases() as $key => $per_language ) {
			if ( in_array( $key, array( 'archive', 'feed' ), true ) ) {
				continue;
			}
			$meta = $this->meta( $key );
			if ( null === $meta ) {
				continue;
			}
			$prefix = $root . $meta['front'] . $meta['base'] . '/';
			foreach ( $rules as $pattern => $query ) {
				if ( ! is_string( $pattern ) || ! is_string( $query ) ) {
					continue;
				}
				$pattern = ltrim( $pattern, '^' );
				if ( ! str_starts_with( $pattern, $prefix ) ) {
					continue;
				}
				if ( ! $meta['archive'] && str_contains( $query, 'post_type=' ) ) {
					continue; // An archive registered under another slug.
				}
				$rest = substr( $pattern, strlen( $prefix ) );
				foreach ( $per_language as $lang => $base ) {
					$new_pattern                     = $root . $this->language_prefix( $lang ) . $meta['front'] . $base . '/' . $rest;
					$added[ $new_pattern ]           = (string) preg_replace( '/\?/', '?lang=' . $lang . '&', $query, 1 );
					$this->own_rules[ $new_pattern ] = true;
				}
			}
		}

		$bases = $this->bases();
		foreach ( $bases['feed'] ?? array() as $lang => $base ) {
			if ( ! is_string( $lang ) || ! is_string( $base ) || '' === $base || 'feed' === $base ) {
				continue;
			}
			$prefix                    = $root . $this->language_prefix( $lang );
			$main                      = $prefix . $base . '/?$';
			$added[ $main ]            = 'index.php?lang=' . rawurlencode( $lang ) . '&feed=rss2';
			$this->own_rules[ $main ]  = true;
			$typed                     = $prefix . $base . '/(feed|rdf|rss|rss2|atom)/?$';
			$added[ $typed ]           = 'index.php?lang=' . rawurlencode( $lang ) . '&feed=$matches[1]';
			$this->own_rules[ $typed ] = true;
			foreach ( $rules as $pattern => $query ) {
				if ( ! is_string( $pattern ) || ! is_string( $query ) ) {
					continue;
				}
				$trim = ltrim( $pattern, '^' );
				$new  = null;
				if ( str_starts_with( $trim, 'feed/' ) ) {
					$new = $prefix . $base . '/' . substr( $trim, 5 );
				} elseif ( str_contains( $trim, '/feed/' ) ) {
					$new = $prefix . str_replace( '/feed/', '/' . $base . '/', $trim );
				}
				if ( null !== $new ) {
					$added[ $new ]           = $this->add_language_query( $query, $lang );
					$this->own_rules[ $new ] = true;
				}
			}
		}
		foreach ( $bases['archive'] ?? array() as $lang => $base ) {
			if ( ! is_string( $lang ) || ! is_string( $base ) || '' === $base ) {
				continue;
			}
			$prefix = $root . $this->language_prefix( $lang ) . $base . '/';
			foreach ( $rules as $pattern => $query ) {
				if ( ! is_string( $pattern ) || ! is_string( $query ) || ! str_contains( $query, 'year=' ) ) {
					continue;
				}
				$new                     = $prefix . ltrim( $pattern, '^' );
				$added[ $new ]           = $this->add_language_query( $query, $lang );
				$this->own_rules[ $new ] = true;
			}
		}

		return array() === $added ? $rules : array_merge( $added, $rules );
	}

	/**
	 * Adds the language query arg to a rewrite rule query.
	 *
	 * @param string $query Query.
	 * @param string $lang  Language slug.
	 */
	private function add_language_query( string $query, string $lang ): string {
		if ( str_contains( $query, '?' ) ) {
			return (string) preg_replace( '/\?/', '?lang=' . rawurlencode( $lang ) . '&', $query, 1 );
		}
		return 'index.php?lang=' . rawurlencode( $lang ) . '&' . ltrim( $query, '/' );
	}

	/**
	 * Keeps Polylang from prefixing the rules add_rules() built (`pll_modify_rewrite_rule`).
	 *
	 * @param mixed $modify Whether Polylang modifies the rule.
	 * @param mixed $rule   The rule, `[ pattern => query ]`.
	 * @return mixed
	 */
	public function keep_own_rule( mixed $modify, mixed $rule ): mixed {
		if ( is_array( $rule ) && array() !== $this->own_rules && isset( $this->own_rules[ (string) array_key_first( $rule ) ] ) ) {
			return false;
		}
		return $modify;
	}

	/**
	 * The canonical URL of the queried object with its language's base (`pll_check_canonical_url`):
	 * a registered-base URL answers 301 to the translated one, and a translated URL is never
	 * redirected back.
	 *
	 * @param mixed $redirect_url URL Polylang would redirect to, or false.
	 * @param mixed $language     Language Polylang detected.
	 * @return mixed
	 */
	public function canonical_url( mixed $redirect_url, mixed $language ): mixed {
		if ( ! is_string( $redirect_url ) || '' === $redirect_url ) {
			return $redirect_url;
		}
		$key = $this->queried_key();
		return null === $key ? $redirect_url : $this->to_language_base( $redirect_url, $key, $this->polylang->language_slug( $language ) );
	}

	/**
	 * Skips WordPress's "did you mean" 404 redirect for a path under a base that belongs to another
	 * language (`/en/produits/chair/`), which must answer 404 (SLUG-02, SLUG-10).
	 *
	 * @param mixed $pre Short-circuit value.
	 * @return mixed
	 */
	public function no_guess_for_foreign_base( mixed $pre ): mixed {
		global $wp;
		if ( null !== $pre || ! $this->active() || ! $wp instanceof \WP || ! is_string( $wp->request ) ) {
			return $pre;
		}
		$path = trim( $wp->request, '/' ) . '/';
		$lang = null;
		foreach ( $this->polylang->language_slugs() as $slug ) {
			$prefix = $this->language_prefix( $slug );
			if ( '' !== $prefix && str_starts_with( $path, $prefix ) ) {
				$lang = $slug;
				$path = substr( $path, strlen( $prefix ) );
				break;
			}
		}
		if ( null === $lang ) {
			if ( ! $this->polylang->option( 'hide_default' ) ) {
				return $pre;
			}
			$lang = $this->default_language();
		}

		foreach ( $this->bases() as $key => $per_language ) {
			if ( Types::is_special( $key ) ) {
				$current = $this->special_base( $key, $lang );
				foreach ( $per_language as $other => $base ) {
					if ( $other !== $lang && is_string( $base ) && '' !== $base && $current !== $base && str_starts_with( $path, $base . '/' ) ) {
						return false;
					}
				}
				continue;
			}
			$meta = $this->meta( $key );
			if ( null === $meta ) {
				continue;
			}
			foreach ( $per_language as $other => $base ) {
				if ( $other !== $lang && ( $per_language[ $lang ] ?? null ) !== $base && str_starts_with( $path, $meta['front'] . $base . '/' ) ) {
					return false;
				}
			}
		}
		return $pre;
	}

	/**
	 * The `x-default` hreflang entry, per the `x_default` setting (`pll_rel_hreflang_attributes`).
	 *
	 * @param mixed $hreflangs URLs keyed by hreflang value.
	 * @return mixed
	 */
	public function hreflang( mixed $hreflangs ): mixed {
		if ( ! is_array( $hreflangs ) ) {
			return $hreflangs;
		}
		$mode = $this->settings()['x_default'] ?? 'polylang';
		if ( 'off' === $mode ) {
			unset( $hreflangs['x-default'] );
		} elseif ( 'default_language' === $mode ) {
			unset( $hreflangs['x-default'] );
			$url = $this->default_language_url( $hreflangs );
			if ( null !== $url ) {
				$hreflangs['x-default'] = $url;
			}
		}
		return $hreflangs;
	}

	/**
	 * The default language's URL in an hreflang set, or null when the set has none. Polylang keys
	 * the set by the W3C locale, or by its language part when no other language shares it.
	 *
	 * @param array<mixed> $hreflangs URLs keyed by hreflang value.
	 */
	private function default_language_url( array $hreflangs ): ?string {
		$default = $this->default_language();
		$locale  = null === $default ? null : ( $this->polylang->language_locales()[ $default ] ?? null );
		if ( null === $locale ) {
			return null;
		}
		$short = explode( '-', $locale )[0];
		foreach ( array( $locale, $short ) as $candidate ) {
			if ( isset( $hreflangs[ $candidate ] ) && is_string( $hreflangs[ $candidate ] ) ) {
				return $hreflangs[ $candidate ];
			}
		}
		return null;
	}

	/**
	 * Type key of the queried object when it can have a translated base, or null.
	 */
	private function queried_key(): ?string {
		if ( is_author() ) {
			return 'author';
		}
		if ( is_search() ) {
			return 'search';
		}
		if ( is_date() ) {
			return 'archive';
		}
		if ( is_singular() ) {
			$post = get_queried_object();
			return $post instanceof \WP_Post ? 'post_type:' . $post->post_type : null;
		}
		if ( is_tax() || is_category() || is_tag() ) {
			$term = get_queried_object();
			return $term instanceof \WP_Term ? 'taxonomy:' . $term->taxonomy : null;
		}
		if ( is_post_type_archive() ) {
			$post_type = get_query_var( 'post_type' );
			$meta      = is_string( $post_type ) ? $this->meta( 'post_type:' . $post_type ) : null;
			return null !== $meta && $meta['archive'] ? 'post_type:' . $post_type : null;
		}
		return null;
	}

	/**
	 * A URL of a type in a language, with the registered base replaced by the language's base.
	 *
	 * @param string      $url  URL.
	 * @param string      $key  Type key.
	 * @param string|null $lang Language slug.
	 */
	private function to_language_base( string $url, string $key, ?string $lang ): string {
		if ( null === $lang || ! $this->active() ) {
			return $url;
		}
		if ( Types::is_special( $key ) ) {
			return $this->special_url( $url, $key, $lang );
		}
		$base = $this->bases()[ $key ][ $lang ] ?? null;
		$meta = null === $base ? null : $this->meta( $key );
		if ( null === $base || null === $meta ) {
			return $url;
		}
		return $this->swap( $url, $lang, $meta['front'], $meta['base'], $base );
	}

	/**
	 * Replaces the base segment `$from` with `$to` in a site URL of a language.
	 *
	 * @param string $url   URL.
	 * @param string $lang  Language slug.
	 * @param string $front Permalink front before the base.
	 * @param string $from  Base in the URL.
	 * @param string $to    Base to put in.
	 */
	private function swap( string $url, string $lang, string $front, string $from, string $to ): string {
		global $wp_rewrite;
		if ( $from === $to || ! $wp_rewrite instanceof \WP_Rewrite ) {
			return $url;
		}
		$home = (string) preg_replace( '#^https?:#', '', trailingslashit( (string) get_option( 'home' ) ) );
		$bare = (string) preg_replace( '#^https?:#', '', $url );
		if ( '' === $home || ! str_starts_with( $bare, $home ) ) {
			return $url;
		}
		$head = substr( $url, 0, strlen( $url ) - strlen( $bare ) ) . $home;
		$rest = substr( $bare, strlen( $home ) );

		$prefix = (string) $wp_rewrite->root . $this->language_prefix( $lang ) . $front;
		$search = $prefix . $from;
		if ( ! str_starts_with( $rest, $search ) ) {
			return $url;
		}
		$after = substr( $rest, strlen( $search ) );
		if ( '' !== $after && ! in_array( $after[0], array( '/', '?', '#' ), true ) ) {
			return $url; // `products-old/` is not under `products`.
		}
		return $head . $prefix . $to . $after;
	}

	/**
	 * The language part of a path: `fr/` (or `language/fr/` when Polylang keeps `/language/`),
	 * empty for the default language when `hide_default` is on.
	 *
	 * @param string $lang Language slug.
	 */
	private function language_prefix( string $lang ): string {
		if ( $this->polylang->option( 'hide_default' ) && $this->default_language() === $lang ) {
			return '';
		}
		$rewrite = $this->polylang->option( 'rewrite' );
		return ( null === $rewrite || $rewrite ? '' : 'language/' ) . $lang . '/';
	}

	/**
	 * Polylang's default language from its in-memory options (no query).
	 */
	private function default_language(): ?string {
		$default = $this->polylang->option( 'default_lang' );
		return is_string( $default ) && '' !== $default ? $default : $this->polylang->default_language();
	}

	/**
	 * Whether Polylang uses the directory URL mode, the only one supported (SLUG-09).
	 */
	private function active(): bool {
		return 1 === (int) $this->polylang->option( 'force_lang' );
	}

	/**
	 * Stored settings.
	 *
	 * @return array<string, mixed>
	 */
	private function settings(): array {
		if ( null === $this->settings ) {
			$this->settings = ( $this->settings_reader )();
		}
		return $this->settings;
	}

	/**
	 * Stored bases of translated types that exist: type key => language => base.
	 *
	 * @return array<string, array<string, string>>
	 */
	private function bases(): array {
		$stored = $this->settings()['bases'] ?? array();
		$out    = array();
		if ( ! is_array( $stored ) ) {
			return $out;
		}
		foreach ( $stored as $key => $per_language ) {
			if ( ! is_string( $key ) || ! is_array( $per_language ) ) {
				continue;
			}
			foreach ( $per_language as $lang => $base ) {
				if ( is_string( $lang ) && is_string( $base ) && '' !== $base ) {
					$out[ $key ][ $lang ] = $base;
				}
			}
		}
		return $out;
	}

	/**
	 * Cached type metadata.
	 *
	 * @param string $key Type key.
	 * @return array{label: string, base: string, front: string, archive: bool}|null
	 */
	private function meta( string $key ): ?array {
		if ( ! isset( $this->meta[ $key ] ) ) {
			$meta = $this->types->meta( $key );
			if ( null === $meta ) {
				return null;
			}
			$this->meta[ $key ] = $meta;
		}
		return $this->meta[ $key ];
	}
}
