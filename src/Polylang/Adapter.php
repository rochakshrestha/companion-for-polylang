<?php
/**
 * The only place in Companion that touches Polylang internals.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Polylang;

defined( 'ABSPATH' ) || exit;

/**
 * Thin wrapper around free Polylang.
 *
 * Every method documents which Polylang API it relies on (see docs/polylang-api.md).
 * Modules call this class instead of PLL() or PLL_* classes, so a Polylang change
 * is fixed in one file. Prefer the public `pll_*` functions; reach into PLL() only
 * when no public function exists, and guard every such access.
 */
class Adapter {

	/**
	 * Polylang version, or null when Polylang is not loaded.
	 */
	public function version(): ?string {
		return defined( 'POLYLANG_VERSION' ) ? (string) constant( 'POLYLANG_VERSION' ) : null;
	}

	/**
	 * Whether Polylang Pro is loaded (it defines POLYLANG_PRO).
	 */
	public function is_pro(): bool {
		return defined( 'POLYLANG_PRO' ) && (bool) constant( 'POLYLANG_PRO' );
	}

	/**
	 * Whether the Polylang API (src/api.php) is loaded. It is loaded just before `pll_init`.
	 */
	public function api_loaded(): bool {
		return function_exists( 'pll_languages_list' );
	}

	/**
	 * Language slugs. Uses `pll_languages_list()`.
	 *
	 * @return string[]
	 */
	public function language_slugs(): array {
		if ( ! $this->api_loaded() ) {
			return array();
		}
		$slugs = pll_languages_list( array( 'fields' => 'slug' ) );
		return is_array( $slugs ) ? array_map( 'strval', $slugs ) : array();
	}

	/**
	 * Language names keyed by slug, in Polylang's order. Uses `pll_languages_list()`.
	 *
	 * @return array<string, string>
	 */
	public function language_names(): array {
		if ( ! $this->api_loaded() ) {
			return array();
		}
		$slugs = pll_languages_list( array( 'fields' => 'slug' ) );
		$names = pll_languages_list( array( 'fields' => 'name' ) );
		if ( ! is_array( $slugs ) || ! is_array( $names ) || count( $slugs ) !== count( $names ) ) {
			return array();
		}
		return array_combine( array_map( 'strval', $slugs ), array_map( 'strval', $names ) );
	}

	/**
	 * Whether Polylang translates a post type. Uses `pll_is_translated_post_type()`.
	 *
	 * @param string $post_type Post type.
	 */
	public function is_translated_post_type( string $post_type ): bool {
		return function_exists( 'pll_is_translated_post_type' ) && (bool) pll_is_translated_post_type( $post_type );
	}

	/**
	 * Whether Polylang translates a taxonomy. Uses `pll_is_translated_taxonomy()`.
	 *
	 * @param string $taxonomy Taxonomy.
	 */
	public function is_translated_taxonomy( string $taxonomy ): bool {
		return function_exists( 'pll_is_translated_taxonomy' ) && (bool) pll_is_translated_taxonomy( $taxonomy );
	}

	/**
	 * Slug of the current language, or null. Uses `pll_current_language()`.
	 */
	public function current_language(): ?string {
		if ( ! function_exists( 'pll_current_language' ) ) {
			return null;
		}
		$slug = pll_current_language( 'slug' );
		return is_string( $slug ) && '' !== $slug ? $slug : null;
	}

	/**
	 * Slug of a language passed to a Polylang hook (a `PLL_Language`) or given as a slug, or null.
	 *
	 * @param mixed $language `PLL_Language` or language slug.
	 */
	public function language_slug( mixed $language ): ?string {
		if ( $language instanceof \PLL_Language ) {
			$language = $language->slug;
		}
		return is_string( $language ) && '' !== $language ? $language : null;
	}

	/**
	 * W3C locales (`en-US`) keyed by language slug, the locales Polylang builds hreflang keys from.
	 * Uses `pll_languages_list()` with the `w3c` field.
	 *
	 * @return array<string, string>
	 */
	public function language_locales(): array {
		if ( ! $this->api_loaded() ) {
			return array();
		}
		$slugs   = pll_languages_list( array( 'fields' => 'slug' ) );
		$locales = pll_languages_list( array( 'fields' => 'w3c' ) );
		if ( ! is_array( $slugs ) || ! is_array( $locales ) || count( $slugs ) !== count( $locales ) ) {
			return array();
		}
		return array_combine( array_map( 'strval', $slugs ), array_map( 'strval', $locales ) );
	}

	/**
	 * WordPress locales (`en_US`) keyed by language slug. Uses `pll_languages_list()` with the `locale` field.
	 *
	 * @return array<string, string>
	 */
	public function language_wp_locales(): array {
		if ( ! $this->api_loaded() ) {
			return array();
		}
		$slugs   = pll_languages_list( array( 'fields' => 'slug' ) );
		$locales = pll_languages_list( array( 'fields' => 'locale' ) );
		if ( ! is_array( $slugs ) || ! is_array( $locales ) || count( $slugs ) !== count( $locales ) ) {
			return array();
		}
		return array_combine( array_map( 'strval', $slugs ), array_map( 'strval', $locales ) );
	}

	/**
	 * Default language slug, or null. Uses `pll_default_language()`.
	 */
	public function default_language(): ?string {
		if ( ! function_exists( 'pll_default_language' ) ) {
			return null;
		}
		$slug = pll_default_language( 'slug' );
		return is_string( $slug ) && '' !== $slug ? $slug : null;
	}

	/**
	 * Reads one Polylang option, e.g. `media_support` or `sync`. Uses `PLL()->options` (`WP_Syntex\Polylang\Options\Options`, ArrayAccess).
	 *
	 * @param string $key Option key.
	 * @return mixed Null when unavailable.
	 */
	public function option( string $key ) {
		$pll = $this->pll();
		if ( null === $pll ) {
			return null;
		}
		$options = $pll->options;
		if ( ! $options instanceof \ArrayAccess || ! isset( $options[ $key ] ) ) {
			return null;
		}
		return $options[ $key ];
	}

	/**
	 * Keys enabled in Polylang's own synchronization settings (`options['sync']`),
	 * e.g. `taxonomies`, `post_meta`, `_thumbnail_id`. Modules must not re-copy these.
	 *
	 * @return string[]
	 */
	public function polylang_sync_keys(): array {
		$sync = $this->option( 'sync' );
		return is_array( $sync ) ? array_values( array_map( 'strval', $sync ) ) : array();
	}

	/**
	 * Whether Polylang's media translation (`media_support` option) is enabled.
	 */
	public function media_support(): bool {
		return (bool) $this->option( 'media_support' );
	}

	/**
	 * Language slug of a post, or null when it has none. Uses `pll_get_post_language()`.
	 *
	 * @param int $post_id Post ID.
	 */
	public function post_language( int $post_id ): ?string {
		if ( ! function_exists( 'pll_get_post_language' ) ) {
			return null;
		}
		$slug = pll_get_post_language( $post_id, 'slug' );
		return is_string( $slug ) && '' !== $slug ? $slug : null;
	}

	/**
	 * Language slug of a term, or null when it has none. Uses `pll_get_term_language()`.
	 *
	 * @param int $term_id Term ID.
	 */
	public function term_language( int $term_id ): ?string {
		if ( ! function_exists( 'pll_get_term_language' ) ) {
			return null;
		}
		$slug = pll_get_term_language( $term_id, 'slug' );
		return is_string( $slug ) && '' !== $slug ? $slug : null;
	}

	/**
	 * Translation group of a term keyed by language slug. Uses `pll_get_term_translations()`.
	 *
	 * @param int $term_id Term ID.
	 * @return array<string, int>
	 */
	public function term_translations( int $term_id ): array {
		if ( ! function_exists( 'pll_get_term_translations' ) ) {
			return array();
		}
		$translations = pll_get_term_translations( $term_id );
		if ( ! is_array( $translations ) ) {
			return array();
		}
		$out = array();
		foreach ( $translations as $lang => $tr_id ) {
			if ( is_string( $lang ) && '' !== $lang && (int) $tr_id > 0 ) {
				$out[ $lang ] = (int) $tr_id;
			}
		}
		return $out;
	}

	/**
	 * Inserts a term in a language through Polylang's `pll_insert_term()`.
	 *
	 * @param string               $name     Term name.
	 * @param string               $taxonomy Taxonomy.
	 * @param string               $lang     Language slug.
	 * @param array<string, mixed> $args     `wp_insert_term()` arguments.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function insert_term( string $name, string $taxonomy, string $lang, array $args = array() ): mixed {
		if ( ! function_exists( 'pll_insert_term' ) ) {
			return new \WP_Error( 'pll_missing', __( 'Polylang is not loaded.', 'companion-for-polylang' ) );
		}
		return pll_insert_term( $name, $taxonomy, $lang, $args );
	}

	/**
	 * Updates a term through Polylang's `pll_update_term()`.
	 *
	 * @param int                  $term_id Term ID.
	 * @param array<string, mixed> $args    Arguments.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function update_term( int $term_id, array $args = array() ): mixed {
		if ( ! function_exists( 'pll_update_term' ) ) {
			return new \WP_Error( 'pll_missing', __( 'Polylang is not loaded.', 'companion-for-polylang' ) );
		}
		return pll_update_term( $term_id, $args );
	}

	/**
	 * Adds a term to the translation group of another. Uses `pll_get_term_translations()` and
	 * `pll_save_term_translations()`.
	 *
	 * @param int    $source Source term already in the group.
	 * @param int    $target Term to add.
	 * @param string $lang   Language slug of the target.
	 */
	public function link_term_translation( int $source, int $target, string $lang ): void {
		if ( ! function_exists( 'pll_save_term_translations' ) ) {
			return;
		}
		$group = $this->term_translations( $source );
		$src   = $this->term_language( $source );
		if ( null !== $src ) {
			$group[ $src ] = $source;
		}
		$group[ $lang ] = $target;
		pll_save_term_translations( $group );
	}

	/**
	 * Language slug of a term being saved, as Polylang's `pll_inserted_term_language` filter gives it
	 * (the language chosen on Polylang's term form), or null when it is not known.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param string $slug     Requested slug.
	 */
	public function inserted_term_language( string $taxonomy, string $slug ): ?string {
		return $this->language_slug( apply_filters( 'pll_inserted_term_language', null, $taxonomy, $slug ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Polylang's filter, read as Polylang reads it.
	}

	/**
	 * Translation group of a post keyed by language slug. Uses `pll_get_post_translations()`.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, int>
	 */
	public function post_translations( int $post_id ): array {
		if ( ! function_exists( 'pll_get_post_translations' ) ) {
			return array();
		}
		$translations = pll_get_post_translations( $post_id );
		if ( ! is_array( $translations ) ) {
			return array();
		}
		$out = array();
		foreach ( $translations as $lang => $tr_id ) {
			if ( is_string( $lang ) && '' !== $lang && (int) $tr_id > 0 ) {
				$out[ $lang ] = (int) $tr_id;
			}
		}
		return $out;
	}

	/**
	 * Creates one media translation through Polylang's `PLL()->model->post->create_media_translation()`.
	 *
	 * @param int    $post_id Source attachment ID.
	 * @param string $lang    Target language slug.
	 * @return int Created attachment ID, or 0 on failure.
	 */
	public function create_media_translation( int $post_id, string $lang ): int {
		$pll = $this->pll();
		if ( null === $pll || ! $pll->model instanceof \PLL_Model || ! $pll->model->post instanceof \PLL_Translated_Post ) {
			return 0;
		}
		return (int) $pll->model->post->create_media_translation( $post_id, $lang );
	}

	/**
	 * Whether the current user may translate into a language. Uses Polylang's user decoration,
	 * `Capabilities::get_user()->can_translate()` (3.8+). Free Polylang's user allows every language;
	 * the check is Polylang's own and is kept so a restriction added by other code is honoured.
	 *
	 * @param string $lang Language slug.
	 */
	public function can_translate( string $lang ): bool {
		$language = null === $this->pll() ? null : PLL()->model->get_language( $lang );
		if ( ! $language instanceof \PLL_Language ) {
			return false;
		}
		$capabilities = '\\WP_Syntex\\Polylang\\Capabilities\\Capabilities';
		if ( ! class_exists( $capabilities ) || ! is_callable( array( $capabilities, 'get_user' ) ) ) {
			return true; // Polylang before 3.8 has no per-user language restriction.
		}
		$user = call_user_func( array( $capabilities, 'get_user' ) );
		return is_object( $user ) && is_callable( array( $user, 'can_translate' ) ) ? (bool) $user->can_translate( $language ) : true;
	}

	/**
	 * The "+" link that creates a translation of a post, the one Polylang's language column uses.
	 * Uses `PLL_Admin_Links::get_new_post_translation_link()` (3.8+, `WP_Post` argument), which returns an
	 * empty string when the current user may not translate into the language or create posts of the type.
	 *
	 * @param \WP_Post $post Source post.
	 * @param string   $lang Target language slug.
	 * @return string The URL (HTML-escaped, as for display), or '' when there is none.
	 */
	public function new_translation_link( \WP_Post $post, string $lang ): string {
		$pll      = $this->pll();
		$language = null === $pll ? null : $pll->model->get_language( $lang );
		$links    = null === $pll ? null : ( $pll->links ?? null );
		if ( ! $language instanceof \PLL_Language || ! $links instanceof \PLL_Admin_Links ) {
			return '';
		}
		// 3.8+ takes a WP_Post (CFPLL_MIN_POLYLANG is 3.9); the bundled stubs still say int.
		return $links->get_new_post_translation_link( $post, $language ); // @phpstan-ignore argument.type
	}

	/**
	 * Inserts a post in a language through Polylang's `pll_insert_post()` (3.7+).
	 *
	 * @param array<string, mixed> $postarr Slashed `wp_insert_post()` arguments.
	 * @param string               $lang    Language slug.
	 * @return int New post ID, or 0 on failure.
	 */
	public function insert_post( array $postarr, string $lang ): int {
		if ( ! function_exists( 'pll_insert_post' ) ) {
			return 0;
		}
		$id = pll_insert_post( $postarr, $lang );
		return is_int( $id ) && $id > 0 ? $id : 0;
	}

	/**
	 * Adds a post to the translation group of another. Uses `pll_get_post_translations()` and `pll_save_post_translations()`.
	 *
	 * @param int    $source Post already in the group.
	 * @param int    $target Post to add.
	 * @param string $lang   Language slug of the target.
	 */
	public function link_translation( int $source, int $target, string $lang ): void {
		if ( ! function_exists( 'pll_save_post_translations' ) ) {
			return;
		}
		$group = $this->post_translations( $source );
		$src   = $this->post_language( $source );
		if ( null === $src ) {
			return;
		}
		$group[ $src ]  = $source;
		$group[ $lang ] = $target;
		pll_save_post_translations( $group );
	}

	/**
	 * Takes a post or term out of a translation group it is alone in, the way Polylang does when a
	 * member is deleted (`PLL_Translated_Object::delete_translation()`, docs/polylang-api.md). Polylang
	 * leaves the last member in a group of one; TP-IMPORT's `undo` restores the source as it was (TPI-19).
	 *
	 * @param string $type `post` or `term`.
	 * @param int    $id   Post or term ID.
	 */
	public function leave_lone_group( string $type, int $id ): void {
		$pll   = $this->pll();
		$model = null === $pll ? null : ( $pll->model->{$type} ?? null );
		if ( ! $model instanceof \PLL_Translated_Object ) {
			return;
		}
		$group = 'term' === $type
			? ( function_exists( 'pll_get_term_translations' ) ? (array) pll_get_term_translations( $id ) : array() )
			: $this->post_translations( $id );
		if ( count( $group ) <= 1 ) {
			$model->delete_translation( $id );
		}
	}

	/**
	 * Copies terms, public custom fields, page template and featured image from a post to its new
	 * translation, as Polylang does for a "+" translation (`PLL_Admin_Sync::new_post_translation()`,
	 * which reads the "+" request itself and so cannot be called here). Uses `PLL()->sync->taxonomies->copy()`
	 * and `PLL()->sync->post_metas->copy()` in copy mode, then repeats its sticky step. This is the only
	 * method that touches those objects (docs/polylang-api.md).
	 *
	 * @param int    $from Source post.
	 * @param int    $to   New translation.
	 * @param string $lang Target language slug.
	 */
	public function copy_to_translation( int $from, int $to, string $lang ): void {
		$pll  = $this->pll();
		$sync = null === $pll ? null : ( $pll->sync ?? null );
		if ( ! $sync instanceof \PLL_Sync ) {
			return;
		}
		$sync->taxonomies->copy( $from, $to, $lang );
		$sync->post_metas->copy( $from, $to, $lang );
		if ( is_sticky( $from ) ) {
			stick_post( $to );
		}
	}

	/**
	 * Source post and target language of a "+" new-translation request in post-new.php.
	 *
	 * Uses `PLL()->links->get_data_from_new_post_translation_request()` (Polylang 3.7+),
	 * which also verifies the `new-post-translation` nonce.
	 *
	 * @return array{from_post: \WP_Post, new_lang: string}|null
	 */
	public function new_post_translation_request(): ?array {
		$pll = $this->pll();
		if ( ! $pll instanceof \PLL_Admin_Base || ! $pll->links instanceof \PLL_Admin_Links ) {
			return null; // Only the admin context handles post-new.php.
		}

		// The 3.7 stubs still declare a parameter that Polylang 3.8 removed; 3.9 takes none (docs/polylang-api.md).
		$data = $pll->links->get_data_from_new_post_translation_request(); // @phpstan-ignore arguments.count
		if ( empty( $data ) ) {
			return null;
		}

		return array(
			'from_post' => $data['from_post'],
			'new_lang'  => (string) $data['new_lang']->slug,
		);
	}

	/**
	 * The Polylang context object (PLL_Admin, PLL_Settings, PLL_Frontend or PLL_REST_Request), or null.
	 */
	protected function pll(): ?\PLL_Base {
		if ( ! function_exists( 'PLL' ) ) {
			return null;
		}
		$pll = PLL();
		return $pll instanceof \PLL_Base ? $pll : null;
	}
}
