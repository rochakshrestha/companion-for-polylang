<?php
/**
 * Shared slugs (docs/specs/slug-share.md): translations may keep the same slug.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Slug;

use CompanionForPolylang\Polylang\Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * Lets a post, page or term keep a slug that only posts or terms in other languages use, and opens
 * a shared page path in the language of the URL. Hooked only while `share_slugs` is on, in the
 * directory URL mode.
 *
 * WordPress and Polylang still decide every slug; this class only undoes a suffix (`-2` from
 * WordPress, `-<lang>` from Polylang) whose sole reason is a post or term in another language.
 */
final class SharedSlugs {

	/**
	 * Polylang adapter.
	 *
	 * @var Adapter
	 */
	private Adapter $polylang;

	/**
	 * Slug requested for the term being saved, by taxonomy, read before Polylang suffixes it.
	 *
	 * @var array<string, string>
	 */
	private array $requested_term_slug = array();

	/**
	 * Name of the term being saved: Polylang builds the slug from it when none is given.
	 *
	 * @var string
	 */
	private string $term_name = '';

	/**
	 * Term being updated, until WordPress has checked its slug for duplicates.
	 *
	 * @var array{taxonomy: string, lang: string}|null
	 */
	private ?array $updating_term = null;

	/**
	 * Constructor.
	 *
	 * @param Adapter $polylang Polylang adapter.
	 */
	public function __construct( Adapter $polylang ) {
		$this->polylang = $polylang;
	}

	/**
	 * Adds the hooks.
	 */
	public function hook(): void {
		add_filter( 'wp_unique_post_slug', array( $this, 'post_slug' ), 10, 6 );
		add_filter( 'pre_term_name', array( $this, 'remember_term_name' ), 20 );
		add_filter( 'pre_term_slug', array( $this, 'remember_term_slug' ), 9, 2 );
		add_filter( 'pre_term_slug', array( $this, 'term_slug_without_suffix' ), 11, 2 ); // After Polylang's (10).
		add_filter( 'wp_unique_term_slug_is_bad_slug', array( $this, 'term_slug_needs_suffix' ), 10, 3 );
		add_filter( 'wp_insert_term_duplicate_term_check', array( $this, 'duplicate_term' ), 10, 3 );
		add_filter( 'wp_update_term_parent', array( $this, 'remember_updated_term' ), 10, 3 );
		add_filter( 'terms_pre_query', array( $this, 'duplicate_slug_lookup' ), 10, 2 );
		add_action( 'edit_terms', array( $this, 'forget_updated_term' ), 10, 0 );
		add_action( 'parse_query', array( $this, 'page_in_language' ), 1 ); // Before Polylang's query filter (6).
		add_action( 'parse_query', array( $this, 'post_in_language' ), 1 );
	}

	/**
	 * Keeps a post slug that WordPress made unique only because posts in other languages use it
	 * (SLUG-12). Every other reason WordPress has for a suffix still applies (`wp_unique_post_slug`).
	 * Hierarchical post types other than pages keep WordPress's slug.
	 *
	 * @param mixed $slug      Slug WordPress chose.
	 * @param mixed $post_id   Post ID.
	 * @param mixed $status    Post status.
	 * @param mixed $type      Post type.
	 * @param mixed $parent_id Parent post ID.
	 * @param mixed $original  Requested slug.
	 * @return mixed
	 */
	public function post_slug( mixed $slug, mixed $post_id, mixed $status, mixed $type, mixed $parent_id, mixed $original ): mixed {
		unset( $status );
		if ( ! is_string( $slug ) || ! is_string( $original ) || $slug === $original || '' === $original || ! is_string( $type ) || ! is_numeric( $post_id ) ) {
			return $slug;
		}
		if ( 'attachment' === $type || ! $this->polylang->is_translated_post_type( $type ) ) {
			return $slug;
		}
		if ( 'page' !== $type && is_post_type_hierarchical( $type ) ) {
			return $slug; // Only page paths are opened in the language of the URL (page_in_language()).
		}
		$lang = $this->polylang->post_language( (int) $post_id );
		if ( null === $lang || $this->post_slug_is_reserved( $original, $type, (int) $parent_id ) ) {
			return $slug;
		}

		$clashes = $this->posts_with_slug( $original, $type, (int) $post_id, (int) $parent_id );
		if ( array() === $clashes ) {
			return $slug; // WordPress had a reason of its own.
		}
		foreach ( $clashes as $id => $clash_type ) {
			if ( 'attachment' === $clash_type || ! $this->in_other_language( $this->polylang->post_language( $id ), $lang ) ) {
				return $slug;
			}
		}
		return $original;
	}

	/**
	 * Whether WordPress refuses a post slug for a reason other than another post using it: a feed
	 * name, `embed`, a number (pagination and date archives) or a plugin's "bad slug" filter.
	 *
	 * @param string $slug      Requested slug.
	 * @param string $type      Post type.
	 * @param int    $parent_id Parent post ID.
	 */
	private function post_slug_is_reserved( string $slug, string $type, int $parent_id ): bool {
		global $wp_rewrite;

		$feeds      = $wp_rewrite instanceof \WP_Rewrite && is_array( $wp_rewrite->feeds ) ? $wp_rewrite->feeds : array();
		$pagination = $wp_rewrite instanceof \WP_Rewrite ? preg_quote( $wp_rewrite->pagination_base, '@' ) : 'page';
		if ( in_array( $slug, $feeds, true ) || 'embed' === $slug || preg_match( '@^(' . $pagination . ')?\d+$@', $slug ) ) {
			return true;
		}

		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filters, asked again for the requested slug.
		$bad = is_post_type_hierarchical( $type )
			? apply_filters( 'wp_unique_post_slug_is_bad_hierarchical_slug', false, $slug, $type, $parent_id )
			: apply_filters( 'wp_unique_post_slug_is_bad_flat_slug', false, $slug, $type );
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		return (bool) $bad;
	}

	/**
	 * Posts WordPress compares a slug with (`wp_unique_post_slug()`): of the same post type, and for
	 * a hierarchical type also attachments, with the same parent.
	 *
	 * @param string $slug      Slug.
	 * @param string $type      Post type.
	 * @param int    $post_id   Post being saved.
	 * @param int    $parent_id Parent post ID.
	 * @return array<int, string> Post type by post ID.
	 */
	private function posts_with_slug( string $slug, string $type, int $post_id, int $parent_id ): array {
		global $wpdb;

		if ( is_post_type_hierarchical( $type ) ) {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The query WordPress itself runs to check the slug.
				$wpdb->prepare(
					"SELECT ID, post_type FROM {$wpdb->posts} WHERE post_name = %s AND post_type IN ( %s, 'attachment' ) AND ID != %d AND post_parent = %d",
					$slug,
					$type,
					$post_id,
					$parent_id
				)
			);
		} else {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The query WordPress itself runs to check the slug.
				$wpdb->prepare(
					"SELECT ID, post_type FROM {$wpdb->posts} WHERE post_name = %s AND post_type = %s AND ID != %d",
					$slug,
					$type,
					$post_id
				)
			);
		}

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_object( $row ) && isset( $row->ID, $row->post_type ) ) {
				$out[ (int) $row->ID ] = (string) $row->post_type;
			}
		}
		return $out;
	}

	/**
	 * Remembers the name of the term being saved (`pre_term_name`, after WordPress sanitizes it).
	 *
	 * @param mixed $name Term name.
	 * @return mixed
	 */
	public function remember_term_name( mixed $name ): mixed {
		$this->term_name = is_string( $name ) ? $name : '';
		return $name;
	}

	/**
	 * Remembers the slug requested for a term, before Polylang suffixes it (`pre_term_slug` 9).
	 *
	 * @param mixed $slug     Requested slug.
	 * @param mixed $taxonomy Taxonomy.
	 * @return mixed
	 */
	public function remember_term_slug( mixed $slug, mixed $taxonomy ): mixed {
		if ( is_string( $slug ) && is_string( $taxonomy ) ) {
			$this->requested_term_slug[ $taxonomy ] = $slug;
		}
		return $slug;
	}

	/**
	 * Undoes the `-<lang>` suffix Polylang adds to a term slug that a term in another language uses
	 * (SLUG-13). Polylang adds it only in that case (`PLL_Term_Slug`), so the slug is put back only
	 * when the result is exactly the requested slug (or, with none, the name's) plus `-<lang>`.
	 *
	 * @param mixed $slug     Slug after Polylang.
	 * @param mixed $taxonomy Taxonomy.
	 * @return mixed
	 */
	public function term_slug_without_suffix( mixed $slug, mixed $taxonomy ): mixed {
		if ( ! is_string( $slug ) || ! is_string( $taxonomy ) || ! isset( $this->requested_term_slug[ $taxonomy ] ) ) {
			return $slug;
		}
		$requested = $this->requested_term_slug[ $taxonomy ];
		unset( $this->requested_term_slug[ $taxonomy ] );

		$base = sanitize_title( '' !== $requested ? $requested : $this->term_name );
		if ( '' === $base || $slug === $base ) {
			return $slug;
		}
		$lang = $this->polylang->inserted_term_language( $taxonomy, $requested );
		return null !== $lang && ( $base . '-' . $lang ) === $slug ? $base : $slug;
	}

	/**
	 * Tells WordPress a term slug needs no `-2` when only terms in other languages of the same
	 * taxonomy use it (`wp_unique_term_slug_is_bad_slug`, SLUG-13).
	 *
	 * @param mixed $needs_suffix Whether WordPress would add a suffix.
	 * @param mixed $slug         Slug.
	 * @param mixed $term         Term being saved (`taxonomy`, `term_id` when it exists).
	 * @return mixed
	 */
	public function term_slug_needs_suffix( mixed $needs_suffix, mixed $slug, mixed $term ): mixed {
		if ( true !== $needs_suffix || ! is_string( $slug ) || '' === $slug || ! is_object( $term ) || ! isset( $term->taxonomy ) || ! is_string( $term->taxonomy ) ) {
			return $needs_suffix;
		}
		$taxonomy = $term->taxonomy;
		if ( ! $this->polylang->is_translated_taxonomy( $taxonomy ) ) {
			return $needs_suffix;
		}
		$term_id = isset( $term->term_id ) && is_numeric( $term->term_id ) ? (int) $term->term_id : 0;
		$lang    = $term_id > 0 ? $this->polylang->term_language( $term_id ) : $this->polylang->inserted_term_language( $taxonomy, $slug );
		if ( null === $lang ) {
			return $needs_suffix;
		}

		$others = $this->terms_with_slug( $slug, $taxonomy, $term_id );
		if ( array() === $others ) {
			return $needs_suffix;
		}
		foreach ( $others as $other ) {
			if ( ! $this->in_other_language( $this->polylang->term_language( $other ), $lang ) ) {
				return $needs_suffix;
			}
		}
		return false;
	}

	/**
	 * Keeps a new term whose slug and parent match a term in another language: WordPress would
	 * delete it as a duplicate and return the other language's term (`wp_insert_term_duplicate_term_check`).
	 *
	 * @param mixed $duplicate Duplicate row (`term_id`, `slug`), or null.
	 * @param mixed $term      Term name.
	 * @param mixed $taxonomy  Taxonomy.
	 * @return mixed
	 */
	public function duplicate_term( mixed $duplicate, mixed $term, mixed $taxonomy ): mixed {
		unset( $term );
		if ( ! is_object( $duplicate ) || ! isset( $duplicate->term_id, $duplicate->slug ) || ! is_string( $taxonomy ) ) {
			return $duplicate;
		}
		$lang = $this->polylang->inserted_term_language( $taxonomy, (string) $duplicate->slug );
		return null !== $lang && $this->in_other_language( $this->polylang->term_language( (int) $duplicate->term_id ), $lang ) ? null : $duplicate;
	}

	/**
	 * Remembers the term being updated, so that WordPress's duplicate slug check that follows
	 * (`get_term_by( 'slug' )` in `wp_update_term()`) only looks at terms in its language.
	 *
	 * @param mixed $parent_id Parent term ID.
	 * @param mixed $term_id   Term ID.
	 * @param mixed $taxonomy  Taxonomy.
	 * @return mixed
	 */
	public function remember_updated_term( mixed $parent_id, mixed $term_id, mixed $taxonomy ): mixed {
		$this->updating_term = null;
		if ( is_numeric( $term_id ) && is_string( $taxonomy ) && $this->polylang->is_translated_taxonomy( $taxonomy ) ) {
			$lang = $this->polylang->term_language( (int) $term_id );
			if ( null !== $lang ) {
				$this->updating_term = array(
					'taxonomy' => $taxonomy,
					'lang'     => $lang,
				);
			}
		}
		return $parent_id;
	}

	/**
	 * Forgets the term being updated once WordPress has checked its slug (`edit_terms`).
	 */
	public function forget_updated_term(): void {
		$this->updating_term = null;
	}

	/**
	 * Answers WordPress's duplicate slug lookup during a term update with the term of that slug in
	 * the updated term's language, or a term with no language (`terms_pre_query`). Any other term
	 * query runs as usual.
	 *
	 * @param mixed $terms Terms, null to run the query.
	 * @param mixed $query Term query.
	 * @return mixed
	 */
	public function duplicate_slug_lookup( mixed $terms, mixed $query ): mixed {
		if ( null !== $terms || null === $this->updating_term || ! $query instanceof \WP_Term_Query ) {
			return $terms;
		}
		$vars     = $query->query_vars;
		$taxonomy = $this->updating_term['taxonomy'];
		$slug     = $vars['slug'] ?? '';
		if ( is_array( $slug ) && 1 === count( $slug ) ) {
			$slug = reset( $slug ); // WP_Term_Query has made `slug` a list by the time this filter runs.
		}
		if ( array( $taxonomy ) !== array_values( (array) ( $vars['taxonomy'] ?? array() ) ) || ! is_string( $slug ) || '' === $slug || 1 !== (int) ( $vars['number'] ?? 0 ) ) {
			return $terms;
		}
		$lang                = $this->updating_term['lang'];
		$this->updating_term = null;

		foreach ( $this->terms_with_slug( $slug, $taxonomy, 0 ) as $id ) {
			if ( ! $this->in_other_language( $this->polylang->term_language( $id ), $lang ) ) {
				$term = get_term( $id, $taxonomy );
				return $term instanceof \WP_Term ? array( $term ) : array();
			}
		}
		return array();
	}

	/**
	 * IDs of the terms of a taxonomy with a slug, whatever their language.
	 *
	 * @param string $slug     Slug.
	 * @param string $taxonomy Taxonomy.
	 * @param int    $exclude  Term ID to leave out, 0 for none.
	 * @return int[]
	 */
	private function terms_with_slug( string $slug, string $taxonomy, int $exclude ): array {
		global $wpdb;

		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A slug check while a term is saved; it must not go through Polylang's language filter.
			$wpdb->prepare(
				"SELECT t.term_id FROM {$wpdb->terms} AS t INNER JOIN {$wpdb->term_taxonomy} AS tt ON tt.term_id = t.term_id WHERE t.slug = %s AND tt.taxonomy = %s AND t.term_id != %d",
				$slug,
				$taxonomy,
				$exclude
			)
		);
		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Opens a shared page path in the language of the request (`parse_query` 1). WordPress finds the
	 * page with `get_page_by_path()`, which ignores languages, and Polylang then limits the query to
	 * the current language, so a page found in another language would give nothing (SLUG-12, SLUG-14).
	 *
	 * @param mixed $query Query.
	 */
	public function page_in_language( mixed $query ): void {
		if ( ! $query instanceof \WP_Query ) {
			return;
		}
		$path = $query->get( 'pagename' );
		if ( ! is_string( $path ) || '' === trim( $path, '/' ) ) {
			return;
		}
		$lang = $this->query_language( $query );
		if ( null === $lang ) {
			return;
		}
		$found = isset( $query->queried_object_id ) ? (int) $query->queried_object_id : 0;
		if ( $found > 0 && $this->polylang->post_language( $found ) === $lang ) {
			return;
		}

		$page = $this->page_by_path( $path, $lang );
		if ( null !== $page ) {
			$query->queried_object    = $page;
			$query->queried_object_id = $page->ID;
		}
	}

	/**
	 * Opens a shared post slug in the language of the request (`parse_query` 1), for posts and other
	 * translated, non-hierarchical post types. WordPress looks the post up by its `name`, which ignores
	 * languages, and Polylang does not limit that lookup, so `/fr/shared-post/` found the English post
	 * and Polylang redirected to it (SLUG-16, SLUG-17). When posts of that type in more than one
	 * language use the slug, the main query asks for the one in the request language by its ID. When
	 * no post in that language uses it, the query is left as it is.
	 *
	 * @param mixed $query Query.
	 */
	public function post_in_language( mixed $query ): void {
		if ( ! $query instanceof \WP_Query || ! $query->is_main_query() || is_admin() ) {
			return;
		}
		$name = $query->get( 'name' );
		if ( ! is_string( $name ) || '' === $name || '' !== (string) $query->get( 'pagename' ) || 0 !== (int) $query->get( 'p' ) ) {
			return;
		}
		$type = $query->get( 'post_type' );
		$type = '' === $type ? 'post' : $type;
		if ( ! is_string( $type ) || 'attachment' === $type || is_post_type_hierarchical( $type ) || ! $this->polylang->is_translated_post_type( $type ) ) {
			return;
		}
		$lang = $this->query_language( $query );
		if ( null === $lang ) {
			return;
		}

		global $wpdb;
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Like WP_Query's own lookup by name, before Polylang's language filter.
			$wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_type = %s ORDER BY ID", sanitize_title_for_query( $name ), $type )
		);
		$ids = array_map( 'intval', is_array( $ids ) ? $ids : array() );
		if ( count( $ids ) < 2 ) {
			return; // Not shared: WordPress and Polylang resolve it as before.
		}
		foreach ( $ids as $id ) {
			if ( $this->polylang->post_language( $id ) === $lang ) {
				$query->set( 'name', '' );
				if ( 'post' !== $type ) {
					$object = get_post_type_object( $type );
					if ( null !== $object && is_string( $object->query_var ) && '' !== $object->query_var ) {
						$query->set( $object->query_var, '' );
					}
				}
				$query->set( 'p', $id );
				return;
			}
		}
	}

	/**
	 * The language a query asks for: its `lang` query var when that is one language, else the
	 * current language.
	 *
	 * @param \WP_Query $query Query.
	 */
	private function query_language( \WP_Query $query ): ?string {
		$lang = $query->get( 'lang' );
		if ( is_string( $lang ) && in_array( $lang, $this->polylang->language_slugs(), true ) ) {
			return $lang;
		}
		return $this->polylang->current_language();
	}

	/**
	 * The page with a path in a language, or null.
	 *
	 * @param string $path Page path (`a-propos/contact`).
	 * @param string $lang Language slug.
	 */
	private function page_by_path( string $path, string $lang ): ?\WP_Post {
		global $wpdb;

		$path  = self::normalize_path( $path );
		$parts = explode( '/', $path );
		$leaf  = (string) end( $parts );

		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Like get_page_by_path(), which has no language and no filter.
			$wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_type = 'page' ORDER BY ID", $leaf )
		);
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			$id = (int) $id;
			if ( $this->polylang->post_language( $id ) === $lang && self::normalize_path( get_page_uri( $id ) ) === $path ) {
				$page = get_post( $id );
				return $page instanceof \WP_Post ? $page : null;
			}
		}
		return null;
	}

	/**
	 * A page path in the form WordPress stores slugs: URL-encoded, lowercase, no outer slashes.
	 *
	 * @param mixed $path Path.
	 */
	private static function normalize_path( mixed $path ): string {
		if ( ! is_string( $path ) ) {
			return '';
		}
		$encoded = rawurlencode( urldecode( trim( $path, '/' ) ) );
		return strtolower( str_replace( array( '%2F', '%20' ), array( '/', ' ' ), $encoded ) );
	}

	/**
	 * Whether another post or term is in a language other than `$lang`. One without a language
	 * counts as the same language, so WordPress's rules apply to it.
	 *
	 * @param string|null $other Its language.
	 * @param string      $lang  Language of the post or term being saved.
	 */
	private function in_other_language( ?string $other, string $lang ): bool {
		return null !== $other && $other !== $lang;
	}
}
