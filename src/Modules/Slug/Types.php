<?php
/**
 * Post types and taxonomies whose base SLUG can translate, and the sanitizing of the bases.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Slug;

use CompanionForPolylang\Options;
use CompanionForPolylang\Polylang\Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * A type is keyed `post_type:<name>` or `taxonomy:<name>`. Its metadata:
 * - `label`: the type's name for the settings tab.
 * - `base`: the registered rewrite slug (`products`).
 * - `front`: the part of WordPress's permalink front that comes before the base when the type is
 *   registered `with_front`, without the rewrite root (`blog/`, usually empty).
 * - `archive`: whether the post type archive lives under the same base.
 */
final class Types {

	/**
	 * `x_default` values (docs/specs/slug.md, Settings).
	 */
	public const X_DEFAULT = array( 'polylang', 'default_language', 'off' );

	/**
	 * WordPress reserved terms a base may not take (SLUG-07).
	 */
	public const RESERVED = array( 'wp-admin', 'wp-content', 'wp-includes', 'wp-json', 'feed', 'page', 'comments' );

	/**
	 * Polylang adapter.
	 *
	 * @var Adapter
	 */
	private Adapter $polylang;

	/**
	 * Constructor.
	 *
	 * @param Adapter $polylang Polylang adapter.
	 */
	public function __construct( Adapter $polylang ) {
		$this->polylang = $polylang;
	}

	/**
	 * Every public post type and taxonomy Polylang translates that has a rewrite base, keyed by type key.
	 *
	 * @return array<string, array{label: string, base: string, front: string, archive: bool}>
	 */
	public function all(): array {
		$out = array();
		foreach ( get_post_types( array( 'public' => true ), 'names' ) as $name ) {
			$meta = $this->meta( 'post_type:' . $name );
			if ( null !== $meta ) {
				$out[ 'post_type:' . $name ] = $meta;
			}
		}
		foreach ( get_taxonomies( array( 'public' => true ), 'names' ) as $name ) {
			$meta = $this->meta( 'taxonomy:' . $name );
			if ( null !== $meta ) {
				$out[ 'taxonomy:' . $name ] = $meta;
			}
		}
		foreach ( array_keys( self::special_meta() ) as $key ) {
			$out[ $key ] = self::special_meta()[ $key ];
		}
		return $out;
	}

	/**
	 * Metadata of WordPress's special URL bases (SLUG-19).
	 *
	 * @return array<string, array{label: string, base: string, front: string, archive: bool}>
	 */
	public static function special_meta(): array {
		return array(
			'author'  => array(
				'label'   => __( 'Author archives', 'companion-for-polylang' ),
				'base'    => 'author',
				'front'   => '',
				'archive' => false,
			),
			'search'  => array(
				'label'   => __( 'Search results', 'companion-for-polylang' ),
				'base'    => 'search',
				'front'   => '',
				'archive' => false,
			),
			'archive' => array(
				'label'   => __( 'Date archives', 'companion-for-polylang' ),
				'base'    => '',
				'front'   => '',
				'archive' => false,
			),
			'feed'    => array(
				'label'   => __( 'Feeds', 'companion-for-polylang' ),
				'base'    => 'feed',
				'front'   => '',
				'archive' => false,
			),
		);
	}

	/**
	 * Whether a type key is one of WordPress's special base keys.
	 *
	 * @param string $key Key.
	 */
	public static function is_special( string $key ): bool {
		return in_array( $key, array( 'author', 'search', 'archive', 'feed' ), true );
	}

	/**
	 * Metadata of a translated type with a rewrite base, or null.
	 *
	 * @param string $key Type key.
	 * @return array{label: string, base: string, front: string, archive: bool}|null
	 */
	public function meta( string $key ): ?array {
		if ( self::is_special( $key ) ) {
			return self::special_meta()[ $key ] ?? null;
		}
		$parts = explode( ':', $key, 2 );
		if ( 2 !== count( $parts ) ) {
			return null;
		}
		list( $kind, $name ) = $parts;

		if ( 'post_type' === $kind ) {
			$object = get_post_type_object( $name );
			if ( ! $object instanceof \WP_Post_Type || ! $object->public || ! $this->polylang->is_translated_post_type( $name ) ) {
				return null;
			}
			$rewrite = $object->rewrite;
			$label   = (string) $object->label;
			$archive = $object->has_archive;
		} elseif ( 'taxonomy' === $kind ) {
			$object = get_taxonomy( $name );
			if ( ! $object instanceof \WP_Taxonomy || ! $object->public || ! $this->polylang->is_translated_taxonomy( $name ) ) {
				return null;
			}
			$rewrite = $object->rewrite;
			$label   = (string) $object->label;
			$archive = false;
		} else {
			return null;
		}

		if ( ! is_array( $rewrite ) || empty( $rewrite['slug'] ) || ! is_string( $rewrite['slug'] ) ) {
			return null;
		}
		$base = trim( $rewrite['slug'], '/' );
		if ( '' === $base ) {
			return null;
		}

		return array(
			'label'   => $label,
			'base'    => $base,
			'front'   => self::front( ! empty( $rewrite['with_front'] ) ),
			'archive' => true === $archive || ( is_string( $archive ) && trim( $archive, '/' ) === $base ),
		);
	}

	/**
	 * The permalink front before a base, without the rewrite root (WP_Rewrite::add_permastruct()
	 * prefixes a type's structure with `front` when `with_front`, otherwise with `root`).
	 *
	 * @param bool $with_front The type's `with_front`.
	 */
	public static function front( bool $with_front ): string {
		global $wp_rewrite;
		if ( ! $with_front || ! $wp_rewrite instanceof \WP_Rewrite ) {
			return '';
		}
		$front = ltrim( (string) $wp_rewrite->front, '/' );
		$root  = (string) $wp_rewrite->root;
		if ( '' !== $root && str_starts_with( $front, $root ) ) {
			$front = substr( $front, strlen( $root ) );
		}
		return $front;
	}

	/**
	 * Registered rewrite bases of every post type and taxonomy, translated or not: base => type key.
	 *
	 * @return array<string, string>
	 */
	public function registered_bases(): array {
		$out = array();
		foreach ( get_post_types( array(), 'objects' ) as $name => $object ) {
			if ( is_array( $object->rewrite ) && ! empty( $object->rewrite['slug'] ) && is_string( $object->rewrite['slug'] ) ) {
				$out[ trim( $object->rewrite['slug'], '/' ) ] = 'post_type:' . $name;
			}
		}
		foreach ( get_taxonomies( array(), 'objects' ) as $name => $object ) {
			if ( is_array( $object->rewrite ) && ! empty( $object->rewrite['slug'] ) && is_string( $object->rewrite['slug'] ) ) {
				$out[ trim( $object->rewrite['slug'], '/' ) ] = 'taxonomy:' . $name;
			}
		}
		$out['author'] = 'author';
		$out['search'] = 'search';
		$out['feed']   = 'feed';
		unset( $out[''] );
		return $out;
	}

	/**
	 * Clean SLUG settings from raw tab input (SLUG-07). A rejected base is reported with
	 * add_settings_error() and not stored. `share_slugs` is stored only when it is on: an absent key
	 * means off (docs/specs/slug-share.md).
	 *
	 * @param mixed $input Raw input.
	 * @return array{bases: array<string, array<string, string>>, x_default: string, share_slugs?: bool}
	 */
	public function sanitize( mixed $input ): array {
		$input     = is_array( $input ) ? $input : array();
		$x_default = $input['x_default'] ?? 'polylang';
		$out       = array(
			'bases'     => array(),
			'x_default' => is_string( $x_default ) && in_array( $x_default, self::X_DEFAULT, true ) ? $x_default : 'polylang',
		);
		if ( ! empty( $input['share_slugs'] ) ) {
			$out['share_slugs'] = true;
		}

		$raw = isset( $input['bases'] ) && is_array( $input['bases'] ) ? $input['bases'] : array();
		if ( array() === $raw ) {
			return $out;
		}

		$types      = $this->all();
		$languages  = $this->polylang->language_slugs();
		$registered = $this->registered_bases();
		$taken      = array(); // Language => base => type key.

		foreach ( $raw as $key => $per_language ) {
			$key = (string) $key;
			if ( ! isset( $types[ $key ] ) || ! is_array( $per_language ) ) {
				continue;
			}
			foreach ( $languages as $lang ) {
				$value = $per_language[ $lang ] ?? '';
				$base  = is_scalar( $value ) ? sanitize_title( (string) $value ) : '';
				if ( '' === $base || $types[ $key ]['base'] === $base ) {
					continue; // No entry means the registered base.
				}

				$reason = $this->rejection( $base, $key, $lang, $registered, $taken );
				if ( null !== $reason ) {
					self::notice( $types[ $key ]['label'], $lang, $base, $reason );
					continue;
				}
				$out['bases'][ $key ][ $lang ] = $base;
				$taken[ $lang ][ $base ]       = $key;
			}
		}
		return $out;
	}

	/**
	 * Why a base cannot be stored, or null when it can.
	 *
	 * @param string                               $base       Sanitized base.
	 * @param string                               $key        Type key.
	 * @param string                               $lang       Language slug.
	 * @param array<string, string>                $registered Registered bases.
	 * @param array<string, array<string, string>> $taken      Bases already accepted in this save.
	 */
	private function rejection( string $base, string $key, string $lang, array $registered, array $taken ): ?string {
		if ( in_array( $base, self::RESERVED, true ) ) {
			return __( 'it is reserved by WordPress.', 'companion-for-polylang' );
		}
		if ( isset( $registered[ $base ] ) && $registered[ $base ] !== $key ) {
			return __( 'another post type or taxonomy is registered with it.', 'companion-for-polylang' );
		}
		if ( isset( $taken[ $lang ][ $base ] ) ) {
			return __( 'another base of the same language already uses it.', 'companion-for-polylang' );
		}
		if ( array() !== $this->pages_with_slug( $base, $lang ) ) {
			return __( 'a published page in that language has this slug.', 'companion-for-polylang' );
		}
		return null;
	}

	/**
	 * Ids of published pages in a language whose slug is `$slug`.
	 *
	 * @param string $slug Page slug.
	 * @param string $lang Language slug.
	 * @return int[]
	 */
	public function pages_with_slug( string $slug, string $lang ): array {
		$ids = get_posts(
			array(
				'post_type'   => 'page',
				'name'        => $slug,
				'post_status' => 'publish',
				'fields'      => 'ids',
				'numberposts' => 100,
				'lang'        => '', // Every language; filtered below.
			)
		);
		$out = array();
		foreach ( $ids as $id ) {
			$id = $id instanceof \WP_Post ? $id->ID : (int) $id;
			if ( $this->polylang->post_language( $id ) === $lang ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * Reports a rejected base on the settings screen.
	 *
	 * @param string $label  Type label.
	 * @param string $lang   Language slug.
	 * @param string $base   Rejected base.
	 * @param string $reason Why.
	 */
	private static function notice( string $label, string $lang, string $base, string $reason ): void {
		if ( ! function_exists( 'add_settings_error' ) ) {
			return;
		}
		add_settings_error(
			Options::OPTION_NAME,
			'cfpll-slug-' . md5( $label . '|' . $lang . '|' . $base ),
			sprintf(
				/* translators: 1: base slug, 2: post type or taxonomy name, 3: language code, 4: reason, a sentence fragment. */
				__( 'The base "%1$s" for %2$s (%3$s) was not saved: %4$s', 'companion-for-polylang' ),
				rawurldecode( $base ),
				$label,
				$lang,
				$reason
			),
			'error'
		);
	}
}
