<?php
/**
 * What an import would do: languages, scope, blocking problems and URL changes.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Tpi;

use CompanionForPolylang\Compat\TranslatePress\Adapter as TranslatePress;
use CompanionForPolylang\Options;
use CompanionForPolylang\Polylang\Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the site, Polylang and TranslatePress's settings and slug tables, and writes nothing. `plan`
 * prints it (TPI-01); `run` stops on its blocking problems (TPI-02, TPI-03, TPI-14, TPI-22).
 */
final class Plan {

	/**
	 * Statuses imported by default.
	 */
	private const STATUSES = array( 'publish', 'private', 'future' );

	/**
	 * Polylang.
	 *
	 * @var Adapter
	 */
	public Adapter $polylang;

	/**
	 * TranslatePress default locale.
	 *
	 * @var string
	 */
	public string $default = '';

	/**
	 * Translation locale => Polylang language slug, for every locale that matches.
	 *
	 * @var array<string, string>
	 */
	public array $locales = array();

	/**
	 * TranslatePress locale => its URL slug.
	 *
	 * @var array<string, string>
	 */
	public array $tp_slugs = array();

	/**
	 * Whether TranslatePress's default language also has a URL prefix.
	 *
	 * @var bool
	 */
	public bool $default_subdirectory = false;

	/**
	 * Problems that stop `run`.
	 *
	 * @var list<string>
	 */
	public array $problems = array();

	/**
	 * Addresses that will change.
	 *
	 * @var list<string>
	 */
	public array $url_changes = array();

	/**
	 * Translation group members that no longer exist (TPI-45), one line each.
	 *
	 * @var list<string>
	 */
	public array $stale = array();

	/**
	 * Settings worth changing.
	 *
	 * @var list<string>
	 */
	public array $recommendations = array();

	/**
	 * Source post IDs, in the default language.
	 *
	 * @var list<int>
	 */
	public array $posts = array();

	/**
	 * Source term IDs, in the default language, parents first.
	 *
	 * @var list<int>
	 */
	public array $terms = array();

	/**
	 * Whether the slug tables exist.
	 *
	 * @var bool
	 */
	public bool $has_slug_tables = false;

	/**
	 * Slug translations: type => original => locale => translated.
	 *
	 * @var array<string, array<string, array<string, string>>>
	 */
	public array $slugs = array();

	/**
	 * Text of every post field in scope, cached for targeted chrome checks (TPI-55).
	 *
	 * @var array{nodes: array<string, true>, all: string}|null
	 */
	private ?array $scope_texts = null;

	/**
	 * Normalized TranslatePress translated/excluded path rules, or null when unset (issue #275).
	 *
	 * @var array{mode: string, paths: list<string>}|null
	 */
	private ?array $translation_path_rules = null;

	/**
	 * Whether translation path rules were read.
	 *
	 * @var bool
	 */
	private bool $translation_paths_read = false;

	/**
	 * Translated bases to write to SLUG: `taxonomy:category` => language slug => base.
	 *
	 * @var array<string, array<string, string>>
	 */
	public array $bases = array();

	/**
	 * Language slug => TranslatePress's word for `page`.
	 *
	 * @var array<string, string>
	 */
	public array $pagination = array();

	/**
	 * Whether translations may share a slug with another language (SLUG-12).
	 *
	 * @var bool
	 */
	public bool $shared_slugs = false;

	/**
	 * Whether the SLUG module is on and booted (not switched off by Polylang Pro).
	 *
	 * @var bool
	 */
	public bool $slug_module = false;

	/**
	 * Constructor.
	 *
	 * @param Adapter                   $polylang Polylang.
	 * @param array<string, mixed>      $args     Command arguments.
	 * @param array<string, mixed>|null $bundle   A bundle's body: the plan of `apply`, which needs no TranslatePress data.
	 */
	public function __construct( Adapter $polylang, array $args, ?array $bundle = null ) {
		$this->polylang = $polylang;

		if ( TranslatePress::loaded() ) {
			$this->problems[] = __( 'TranslatePress is active next to Polylang in this request. Deactivate TranslatePress first; the import reads its data without it.', 'companion-for-polylang' );
		}
		if ( null !== $bundle ) {
			$this->from_bundle( $bundle );
			return;
		}

		$settings = TranslatePress::settings();
		if ( null === $settings ) {
			$this->problems[] = __( 'No TranslatePress settings (trp_settings) found: there is nothing to import.', 'companion-for-polylang' );
			return;
		}
		$this->default              = $settings['default'];
		$this->tp_slugs             = $settings['slugs'];
		$this->default_subdirectory = $settings['default_subdirectory'];

		$this->check_languages();
		$this->check_polylang( ! empty( $args['no-meta'] ) || ( array_key_exists( 'meta', $args ) && false === $args['meta'] ) );
		$this->read_slugs();
		$this->scope( $args );
		$this->list_stale();
		$this->list_url_changes();
		$this->recommend();
	}

	/**
	 * The plan of a bundle on the site it is applied to: the checks of TPI-02, TPI-03 and TPI-22 against
	 * this site, and the bundle's scope (TPI-26).
	 *
	 * @param array<string, mixed> $body Bundle body.
	 */
	private function from_bundle( array $body ): void {
		$pll_locales = $this->polylang->language_wp_locales();
		$default     = $this->polylang->default_language();
		if ( (string) ( $body['default'] ?? '' ) !== (string) $default ) {
			$this->problems[] = sprintf(
				/* translators: 1: language slug in the bundle, 2: this site's. */
				__( 'The bundle\'s default language is %1$s, and Polylang\'s default language on this site is %2$s. Make them the same first.', 'companion-for-polylang' ),
				(string) ( $body['default'] ?? '' ),
				(string) $default
			);
		}
		foreach ( (array) ( $body['locales'] ?? array() ) as $locale => $lang ) {
			$locale = (string) $locale;
			$lang   = (string) $lang;
			if ( ( $pll_locales[ $lang ] ?? null ) !== $locale ) {
				$this->problems[] = sprintf(
					/* translators: 1: locale, 2: language slug. */
					__( 'The bundle\'s language %1$s (slug %2$s) has no matching Polylang language on this site. Create it in Polylang with locale %1$s and slug %2$s.', 'companion-for-polylang' ),
					$locale,
					$lang
				);
				continue;
			}
			$this->locales[ $locale ] = $lang;
		}
		$this->check_polylang( ! empty( $body['no_meta'] ) );
		foreach ( (array) ( $body['posts'] ?? array() ) as $post ) {
			$this->posts[] = (int) ( is_array( $post ) ? ( $post['id'] ?? 0 ) : 0 );
		}
		foreach ( (array) ( $body['terms'] ?? array() ) as $term ) {
			$this->terms[] = (int) ( is_array( $term ) ? ( $term['id'] ?? 0 ) : 0 );
		}
		$this->bases       = (array) ( $body['bases'] ?? array() );
		$this->pagination  = array_map( 'strval', (array) ( $body['pagination'] ?? array() ) );
		$this->url_changes = array_values( array_map( 'strval', (array) ( $body['url_changes'] ?? array() ) ) );
	}

	/**
	 * TPI-02: every TranslatePress language needs a Polylang language with the same locale and slug.
	 */
	private function check_languages(): void {
		$pll_locales = $this->polylang->language_wp_locales();
		$by_locale   = array_flip( $pll_locales );
		$default     = $this->polylang->default_language();

		foreach ( $this->tp_slugs as $locale => $slug ) {
			$pll = $by_locale[ $locale ] ?? null;
			if ( $locale === $this->default ) {
				if ( null === $pll || $pll !== $default ) {
					$this->problems[] = sprintf(
						/* translators: %s: locale. */
						__( 'TranslatePress\'s default language %s is not Polylang\'s default language. Make it Polylang\'s default language first.', 'companion-for-polylang' ),
						$locale
					);
				}
				continue;
			}
			if ( null === $pll || $pll !== $slug ) {
				/* translators: %s: language slug. */
				$under            = __( 'Polylang has it under the slug %s.', 'companion-for-polylang' );
				$this->problems[] = sprintf(
					/* translators: 1: locale, 2: URL slug, 3: language name, 4: locale, 5: slug, 6: what Polylang has now. */
					__( 'TranslatePress language %1$s (URL slug %2$s) has no matching Polylang language. Create it in Polylang with name "%3$s", locale %4$s and slug %5$s. %6$s', 'companion-for-polylang' ),
					$locale,
					$slug,
					self::language_name( $locale ),
					$locale,
					$slug,
					null === $pll
						? __( 'Polylang has no language with this locale.', 'companion-for-polylang' )
						: sprintf( $under, $pll )
				);
				continue;
			}
			$this->locales[ $locale ] = $pll;
		}
	}

	/**
	 * TPI-03 and TPI-14: Polylang options the import needs. They are only read.
	 *
	 * @param bool $no_meta Whether custom fields are left out.
	 */
	private function check_polylang( bool $no_meta ): void {
		if ( ! $no_meta && in_array( 'post_meta', $this->polylang->polylang_sync_keys(), true ) ) {
			$this->problems[] = __( 'Polylang synchronizes custom fields (the post_meta entry of its "sync" option): it would copy every translated custom field back to all languages. Turn that off in Languages > Settings > Synchronization, or run with --no-meta.', 'companion-for-polylang' );
		}
		if ( 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) > 0 && ! $this->polylang->option( 'redirect_lang' ) ) {
			$this->problems[] = __( 'Polylang\'s redirect_lang option is off ("The front page URL contains the language code instead of the page name"): Polylang would serve the translated front pages at /<language>/<slug>/ while TranslatePress served them at /<language>/. Turn it on in Languages > Settings > URL modifications.', 'companion-for-polylang' );
		}

		$this->slug_module  = Options::is_module_enabled( 'slug' ) && ! $this->polylang->is_pro();
		$raw                = Options::raw();
		$slug               = isset( $raw['slug'] ) && is_array( $raw['slug'] ) ? $raw['slug'] : array();
		$this->shared_slugs = $this->slug_module && ! empty( $slug['share_slugs'] ) && 1 === (int) $this->polylang->option( 'force_lang' );
	}

	/**
	 * Slug translations, by type.
	 */
	private function read_slugs(): void {
		$this->has_slug_tables = TranslatePress::has_slug_tables();
		foreach ( TranslatePress::slug_translations() as $row ) {
			$this->slugs[ $row['type'] ][ $row['original'] ][ $row['locale'] ] = strtolower( $row['translated'] );
		}

		foreach ( $this->slugs['other']['page'] ?? array() as $locale => $word ) {
			if ( isset( $this->locales[ $locale ] ) && 'page' !== $word && '' !== $word ) {
				$this->pagination[ $this->locales[ $locale ] ] = $word;
			}
		}

		$registered = ( new \CompanionForPolylang\Modules\Slug\Types( $this->polylang ) )->registered_bases();
		foreach ( array( 'taxonomy', 'post-type-base' ) as $type ) {
			foreach ( $this->slugs[ $type ] ?? array() as $original => $per_locale ) {
				$key = $registered[ trim( (string) $original, '/' ) ] ?? null;
				if ( null === $key ) {
					continue;
				}
				foreach ( $per_locale as $locale => $base ) {
					if ( isset( $this->locales[ $locale ] ) && $base !== $original ) {
						$this->bases[ $key ][ $this->locales[ $locale ] ] = sanitize_title( rawurldecode( $base ) );
					}
				}
			}
		}
	}

	/**
	 * Posts and terms to translate.
	 *
	 * @param array<string, mixed> $args Command arguments.
	 */
	private function scope( array $args ): void {
		$default = $this->polylang->default_language();
		if ( null === $default ) {
			$this->problems[] = __( 'Polylang has no default language.', 'companion-for-polylang' );
			return;
		}

		$types = isset( $args['post_type'] ) && is_string( $args['post_type'] ) && '' !== $args['post_type']
			? array_map( 'trim', explode( ',', $args['post_type'] ) )
			: array_values( get_post_types( array( 'public' => true ) ) );
		$types = array_values( array_filter( $types, fn( string $type ): bool => 'attachment' !== $type && post_type_exists( $type ) && $this->polylang->is_translated_post_type( $type ) ) );

		$statuses = isset( $args['status'] ) && is_string( $args['status'] ) && '' !== $args['status']
			? array_map( 'trim', explode( ',', $args['status'] ) )
			: self::STATUSES;

		$query = array(
			'post_type'      => $types,
			'post_status'    => $statuses,
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'lang'           => '',
			'no_found_rows'  => true,
		);
		if ( isset( $args['ids'] ) && '' !== (string) $args['ids'] ) {
			$query['post__in'] = array_map( 'intval', explode( ',', (string) $args['ids'] ) );
		}
		$posts = array() === $types ? array() : get_posts( $query );
		foreach ( $posts as $id ) {
			if ( $this->polylang->post_language( (int) $id ) === $default ) {
				$this->posts[] = (int) $id;
			}
		}

		$taxonomies = array_values(
			array_filter(
				get_taxonomies( array( 'public' => true ) ),
				fn( string $taxonomy ): bool => 'post_format' !== $taxonomy && $this->polylang->is_translated_taxonomy( $taxonomy )
			)
		);
		$terms      = array();
		if ( isset( $query['post__in'] ) ) {
			foreach ( $this->posts as $id ) {
				$attached = wp_get_object_terms( $id, $taxonomies, array( 'fields' => 'ids' ) );
				foreach ( is_array( $attached ) ? $attached : array() as $term_id ) {
					$term = get_term( (int) $term_id );
					if ( ! $term instanceof \WP_Term ) {
						continue;
					}
					$terms[ (int) $term_id ] = true;
					foreach ( get_ancestors( (int) $term_id, $term->taxonomy, 'taxonomy' ) as $ancestor ) {
						$terms[ (int) $ancestor ] = true;
					}
				}
			}
		} elseif ( array() !== $taxonomies ) {
			$all = get_terms(
				array(
					'taxonomy'   => $taxonomies,
					'hide_empty' => false,
					'fields'     => 'ids',
					'lang'       => '',
				)
			);
			foreach ( is_array( $all ) ? $all : array() as $term_id ) {
				$terms[ (int) $term_id ] = true;
			}
		}
		$depth = array();
		foreach ( array_keys( $terms ) as $term_id ) {
			$term = get_term( $term_id );
			if ( $term instanceof \WP_Term && $this->polylang->term_language( $term_id ) === $default ) {
				$depth[ $term_id ] = count( get_ancestors( $term_id, $term->taxonomy, 'taxonomy' ) );
			}
		}
		asort( $depth );
		$this->terms = array_map( 'intval', array_keys( $depth ) );
	}

	/**
	 * Translation group members of the scope that point at a deleted post or term, as an earlier Polylang
	 * install can leave them. `run` treats them as missing and replaces them (TPI-45).
	 */
	private function list_stale(): void {
		foreach ( $this->posts as $id ) {
			$group = $this->polylang->post_translations( $id );
			foreach ( $this->locales as $lang ) {
				$member = (int) ( $group[ $lang ] ?? 0 );
				if ( $member > 0 && null === $this->polylang_post( $id, $lang ) ) {
					$this->stale[] = sprintf( '%s %d (%s): %d', get_post_type( $id ), $id, $lang, $member );
				}
			}
		}
		foreach ( $this->terms as $id ) {
			$term  = get_term( $id );
			$group = function_exists( 'pll_get_term_translations' ) ? (array) pll_get_term_translations( $id ) : array();
			foreach ( $this->locales as $lang ) {
				$member = (int) ( $group[ $lang ] ?? 0 );
				if ( $term instanceof \WP_Term && $member > 0 && null === $this->polylang_term( $id, $lang ) ) {
					$this->stale[] = sprintf( '%s %d (%s): %d', $term->taxonomy, $id, $lang, $member );
				}
			}
		}
	}

	/**
	 * Addresses Polylang will not serve as TranslatePress did (TPI-01, TPI-11, TPI-12, TPI-15, TPI-16, TPI-23).
	 */
	private function list_url_changes(): void {
		if ( ! $this->has_slug_tables && array() !== $this->posts ) {
			$this->url_changes[] = __( 'No slug translations: TranslatePress\'s slug tables (from its SEO Pack add-on) do not exist, so every translation keeps its source\'s slug:', 'companion-for-polylang' );
			foreach ( $this->posts as $id ) {
				$this->url_changes[] = sprintf( '  %s %d %s', get_post_type( $id ), $id, get_post_field( 'post_name', $id ) );
			}
		}

		if ( ! $this->slug_module ) {
			foreach ( $this->bases as $key => $per_lang ) {
				foreach ( $per_lang as $lang => $base ) {
					$this->url_changes[] = sprintf(
						/* translators: 1: language slug, 2: translated base, 3: type key. */
						__( '/%1$s/%2$s/ (translated base of %3$s): the SLUG module is off, so the registered base is used.', 'companion-for-polylang' ),
						$lang,
						$base,
						$key
					);
				}
			}
		}

		foreach ( $this->posts as $id ) {
			$post = get_post( $id );
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			foreach ( $this->locales as $locale => $lang ) {
				$target = $this->post_slug( $post, $locale );
				if ( strlen( $target ) > 200 ) {
					$old_path            = $this->tp_post_path( $post, $locale );
					$new_path            = $this->polylang_post_path( $post, $lang, $post->post_name );
					$this->url_changes[] = sprintf(
						/* translators: 1: post type, 2: post ID, 3: language slug, 4: old address path, 5: new address path. */
						__( '%1$s %2$d (%3$s): the TranslatePress slug is over 200 bytes; the address moves from %4$s to %5$s and the old address redirects (301).', 'companion-for-polylang' ),
						$post->post_type,
						$id,
						$lang,
						$old_path,
						$new_path
					);
					$target = $post->post_name;
				}
				if ( ! $this->shared_slugs && $this->post_slug_taken( $target, $post, $lang ) ) {
					$this->url_changes[] = sprintf(
						/* translators: 1: post type, 2: post ID, 3: language slug, 4: slug. */
						__( '%1$s %2$d (%3$s): /%3$s/…/%4$s/ is used in another language and shared slugs are off, so the translation gets another slug and the old address redirects (301).', 'companion-for-polylang' ),
						$post->post_type,
						$id,
						$lang,
						$target
					);
				}
			}
		}

		if ( ! $this->shared_slugs ) {
			foreach ( $this->terms as $id ) {
				$term = get_term( $id );
				if ( ! $term instanceof \WP_Term ) {
					continue;
				}
				foreach ( $this->locales as $locale => $lang ) {
					if ( null !== $this->polylang_term( $id, $lang ) ) {
						continue;
					}
					$target = $this->term_slug( $term, $locale );
					$found  = get_terms(
						array(
							'taxonomy'   => $term->taxonomy,
							'slug'       => $target,
							'hide_empty' => false,
							'fields'     => 'ids',
							'lang'       => '',
						)
					);
					if ( array() !== $found ) {
						$this->url_changes[] = sprintf(
							/* translators: 1: taxonomy, 2: term slug, 3: language slug, 4: new slug. */
							__( '%1$s %2$s (%3$s): shared slugs are off, so the translation gets the slug %4$s.', 'companion-for-polylang' ),
							$term->taxonomy,
							$target,
							$lang,
							$target . '-' . $lang
						);
					}
				}
			}
		}

		foreach ( $this->terms as $id ) {
			$term = get_term( $id );
			if ( ! $term instanceof \WP_Term ) {
				continue;
			}
			foreach ( $this->locales as $locale => $lang ) {
				$translation = $this->polylang_term( $id, $lang );
				$tp          = $this->tp_term_path( $term, $locale );
				if ( null === $translation ) {
					$link = $this->predicted_term_path( $term, $locale );
				} else {
					$link = get_term_link( $translation );
					$link = is_string( $link ) ? (string) wp_parse_url( $link, PHP_URL_PATH ) : '';
				}
				if ( '' === $link || self::same_path( $tp, $link ) ) {
					continue;
				}
				$this->url_changes[] = sprintf(
					/* translators: 1: taxonomy, 2: term ID, 3: old address, 4: new address. */
					__( '%1$s %2$d: the term archive moves from %3$s to %4$s.', 'companion-for-polylang' ),
					$term->taxonomy,
					$id,
					(string) wp_parse_url( $tp, PHP_URL_PATH ),
					$link
				);
			}
		}

		foreach ( $this->terms as $id ) {
			$term = get_term( $id );
			if ( ! $term instanceof \WP_Term ) {
				continue;
			}
			// TranslatePress's source archive uses its original slug from the slug tables, even when the
			// source term's slug was renamed locally (issue #272).
			$source_tp   = $this->tp_term_path( $term, $this->default );
			$source_path = (string) wp_parse_url( $source_tp, PHP_URL_PATH );
			if ( '' === $source_path ) {
				continue;
			}
			$source_slug     = $this->source_term_slug( $term );
			$conflict        = $this->source_archive_conflict( $term, $source_path );
			$source_excluded = $this->is_translation_excluded( $source_path );
			if ( $source_excluded ) {
				$this->url_changes[] = sprintf(
					/* translators: 1: taxonomy, 2: term ID, 3: source archive path. */
					__( '%1$s %2$d: the source term archive %3$s is excluded from translation in TranslatePress; TranslatePress served it without hreflang while Polylang serves the archive with hreflang.', 'companion-for-polylang' ),
					$term->taxonomy,
					$id,
					$source_path
				);
			} elseif ( '' !== $conflict ) {
				$this->url_changes[] = sprintf(
					/* translators: 1: taxonomy, 2: term ID, 3: source archive path, 4: conflicting page path. */
					__( '%1$s %2$d: the source term archive %3$s conflicts with the page at %4$s; TranslatePress served it without hreflang while Polylang serves the archive with hreflang.', 'companion-for-polylang' ),
					$term->taxonomy,
					$id,
					$source_path,
					$conflict
				);
			}
			foreach ( $this->locales as $locale => $lang ) {
				$translation = $this->polylang_term( $id, $lang );
				$translated  = null === $translation ? null : get_term( $translation );
				if ( $translated instanceof \WP_Term ) {
					$link = get_term_link( $translated );
					$slug = $translated->slug;
				} else {
					$link = $this->predicted_term_path( $term, $locale );
					$slug = rawurldecode( $this->term_slug( $term, $locale ) );
				}
				if ( ! is_string( $link ) || '' === $link ) {
					continue;
				}
				$link_path = (string) wp_parse_url( $link, PHP_URL_PATH );
				if ( $source_excluded ) {
					$this->url_changes[] = sprintf(
						/* translators: 1: taxonomy, 2: term ID, 3: archive in its language, 4: source archive. */
						__( '%1$s %2$d: the term archive %3$s is excluded from translation in TranslatePress; TranslatePress redirected it to %4$s while Polylang serves %3$s.', 'companion-for-polylang' ),
						$term->taxonomy,
						$id,
						$link_path,
						$source_path
					);
					continue;
				}
				if ( '' !== $conflict ) {
					$this->url_changes[] = sprintf(
						/* translators: 1: taxonomy, 2: term ID, 3: archive in its language, 4: source archive. */
						__( '%1$s %2$d: the term archive %3$s conflicts with the page at its source path; TranslatePress redirected it to %4$s while Polylang serves %3$s.', 'companion-for-polylang' ),
						$term->taxonomy,
						$id,
						$link_path,
						$source_path
					);
					continue;
				}
				if ( $slug === $source_slug ) {
					$this->url_changes[] = sprintf(
						/* translators: 1: taxonomy, 2: term ID, 3: archive in its language, 4: source archive. */
						__( '%1$s %2$d: the term archive %3$s shares the source term\'s slug; TranslatePress redirected it to %4$s while Polylang serves %3$s.', 'companion-for-polylang' ),
						$term->taxonomy,
						$id,
						$link_path,
						$source_path
					);
					continue;
				}
				if ( 0 === (int) $term->count ) {
					$this->url_changes[] = sprintf(
						/* translators: 1: taxonomy, 2: term ID, 3: archive in its language, 4: source archive. */
						__( '%1$s %2$d: the empty term archive %3$s redirected to the source archive %4$s in TranslatePress; Polylang serves %3$s.', 'companion-for-polylang' ),
						$term->taxonomy,
						$id,
						$link_path,
						$source_path
					);
				}
			}
		}
	}

	/**
	 * Whether `plan` lists a URL change between two addresses (decoding percent-escapes).
	 *
	 * @param string $from One address.
	 * @param string $to   The other address.
	 */
	public function lists_url_change( string $from, string $to ): bool {
		$from_path = self::decoded_path( $from );
		$to_path   = self::decoded_path( $to );
		if ( '' === $from_path || '' === $to_path ) {
			return false;
		}
		foreach ( $this->url_changes as $line ) {
			$line = rawurldecode( $line );
			if ( $from_path === $to_path ) {
				// Lines naming a term archive only as the redirect target of another archive do not make
				// that archive itself a planned change (issue #272).
				if ( preg_match( '/(?:the\s+(?:[\p{L}\p{N}_-]+\s+)*)?term archive\s+' . preg_quote( $from_path, '/' ) . '(?:[\s.,;]|$)/u', $line ) ) {
					return true;
				}
				continue;
			}
			if ( str_contains( $line, $from_path ) && str_contains( $line, $to_path ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether `plan` mentions an address in any URL-change line.
	 *
	 * @param string $url Address.
	 */
	public function mentions_url_change( string $url ): bool {
		$path = self::decoded_path( $url );
		if ( '' === $path ) {
			return false;
		}
		foreach ( $this->url_changes as $line ) {
			if ( str_contains( rawurldecode( $line ), $path ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Shared URL-change matching helper for `verify` and `verify --baseline` (TPI-20, TPI-55): whether
	 * `plan` lists the move from one address to another, including older plan lines that named only the
	 * kept target slug and a 301/redirect reason.
	 *
	 * @param string $from Source address.
	 * @param string $to   Target address.
	 */
	public function matches_url_change( string $from, string $to ): bool {
		if ( $this->lists_url_change( $from, $to ) ) {
			return true;
		}
		$from_path = self::decoded_path( $from );
		$to_path   = self::decoded_path( $to );
		$to_slug   = basename( untrailingslashit( $to_path ) );
		if ( '' === $to_path ) {
			return false;
		}
		if ( '' !== $from_path && $from_path === $to_path ) {
			return false;
		}
		foreach ( $this->url_changes as $line ) {
			$line = rawurldecode( $line );
			if ( str_contains( $line, $to_path ) ) {
				return true;
			}
			if ( '' !== $to_slug && preg_match( '/(?<![\p{L}\p{N}_-])' . preg_quote( $to_slug, '/' ) . '(?![\p{L}\p{N}_-])/u', $line ) && ( str_contains( $line, '301' ) || false !== stripos( $line, 'redirect' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether `plan` lists an hreflang expectation for an address (for example a source term archive
	 * that conflicts with a page, issue #275).
	 *
	 * @param string $url Address.
	 */
	public function lists_hreflang_change( string $url ): bool {
		$path = self::decoded_path( $url );
		if ( '' === $path ) {
			return false;
		}
		foreach ( $this->url_changes as $line ) {
			$line = rawurldecode( $line );
			if ( str_contains( $line, $path ) && false !== stripos( $line, 'hreflang' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether TranslatePress excludes a source-language path from translation through its "Do not
	 * translate certain paths" advanced setting, in either exclude mode or include mode (issue #275).
	 * On an excluded path TranslatePress prints no hreflang and redirects translated URLs to the
	 * default-language source path.
	 *
	 * @param string $path Source-language URL path.
	 */
	public function is_translation_excluded( string $path ): bool {
		$rules = $this->translation_path_rules();
		if ( null === $rules ) {
			return false;
		}
		$matched = self::excluded_path_matches( $rules['paths'], $path );
		return 'exclude' === $rules['mode'] ? $matched : ! $matched;
	}

	/**
	 * Normalized TranslatePress path-rule configuration, read once (issue #275).
	 *
	 * @return array{mode: string, paths: list<string>}|null
	 */
	private function translation_path_rules(): ?array {
		if ( $this->translation_paths_read ) {
			return $this->translation_path_rules;
		}
		$this->translation_paths_read = true;
		$config                       = TranslatePress::translation_paths();
		if ( null === $config ) {
			return null;
		}
		$home     = untrailingslashit( (string) home_url() );
		$prefixes = array();
		if ( $this->default_subdirectory && isset( $this->tp_slugs[ $this->default ] ) && '' !== $this->tp_slugs[ $this->default ] ) {
			$prefixes[] = $home . '/' . $this->tp_slugs[ $this->default ];
		}
		$prefixes[] = $home;
		$paths      = array();
		foreach ( explode( "\n", str_replace( "\r", '', $config['paths'] ) ) as $rule ) {
			$rule = trim( $rule );
			if ( '' === $rule ) {
				continue;
			}
			foreach ( $prefixes as $prefix ) {
				if ( 0 === stripos( $rule, $prefix ) ) {
					$rule = substr( $rule, strlen( $prefix ) );
					break;
				}
			}
			$rule = trim( rawurldecode( $rule ), '/' );
			if ( '' === $rule ) {
				$rule = '{{home}}';
			}
			$paths[] = $rule;
		}
		if ( array() === $paths ) {
			return null;
		}
		$this->translation_path_rules = array(
			'mode'  => $config['mode'],
			'paths' => array_values( array_unique( $paths ) ),
		);
		return $this->translation_path_rules;
	}

	/**
	 * TranslatePress's path matching: an exact path or a trailing `/*` matching a deeper path below
	 * the prefix (does not match the prefix itself).
	 *
	 * @param string[] $rules Normalized rules.
	 * @param string   $path  Source-language URL path.
	 */
	private static function excluded_path_matches( array $rules, string $path ): bool {
		$path = rawurldecode( $path );
		$cut  = strpos( $path, '?' );
		if ( false !== $cut ) {
			$path = substr( $path, 0, $cut );
		}
		$current = trim( $path, '/' );
		if ( '' === $current ) {
			$current = '{{home}}';
		}
		$parts = explode( '/', $current );
		foreach ( $rules as $rule ) {
			if ( ! str_contains( $rule, '*' ) ) {
				if ( untrailingslashit( $current ) === untrailingslashit( $rule ) || $current === $rule ) {
					return true;
				}
				continue;
			}
			$prefix = str_replace( '/*', '', $rule );
			$base   = explode( '/', trim( $prefix, '/' ) );
			if ( count( $parts ) <= count( $base ) ) {
				continue;
			}
			$same = true;
			foreach ( $base as $index => $segment ) {
				if ( 0 !== strcmp( $parts[ $index ] ?? '', $segment ) ) {
					$same = false;
					break;
				}
			}
			if ( $same ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The path of a source post/page that conflicts with a term archive's source path, or '' (issue
	 * #275: a term archive whose source path is also a page, as the real Training category).
	 *
	 * @param \WP_Term $term        Source term.
	 * @param string   $source_path TranslatePress source archive path.
	 */
	private function source_archive_conflict( \WP_Term $term, string $source_path ): string {
		unset( $term );
		if ( '' === $source_path ) {
			return '';
		}
		foreach ( $this->posts as $id ) {
			$permalink = get_permalink( (int) $id );
			if ( ! is_string( $permalink ) || '' === $permalink ) {
				continue;
			}
			$path = (string) wp_parse_url( $permalink, PHP_URL_PATH );
			if ( '' !== $path && self::same_path( $source_path, $path ) ) {
				return $path;
			}
		}
		$trimmed = trim( rawurldecode( $source_path ), '/' );
		if ( '' !== $trimmed ) {
			// Look up the path directly instead of through url_to_postid(): that builds and stores the
			// rewrite_rules option when it is missing, and plan must write nothing (TPI-01).
			$post_types   = array_values( get_post_types( array( 'public' => true ) ) );
			$post_types[] = 'attachment';
			$conflict     = get_page_by_path( $trimmed, OBJECT, array_values( array_unique( $post_types ) ) );
			if ( $conflict instanceof \WP_Post ) {
				return $source_path;
			}
		}
		return '';
	}

	/**
	 * Decoded path of a URL, with leading slash.
	 *
	 * @param string $url URL.
	 */
	private static function decoded_path( string $url ): string {
		$path = rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		return '' === $path ? '' : '/' . ltrim( $path, '/' );
	}

	/**
	 * Whether two addresses have the same path, after decoding and dropping a trailing slash.
	 *
	 * @param string $a Address.
	 * @param string $b Address.
	 */
	private static function same_path( string $a, string $b ): bool {
		$path = static fn( string $url ): string => untrailingslashit( rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );
		return $path( $a ) === $path( $b );
	}

	/**
	 * Settings that make Polylang print what TranslatePress printed (TPI-17).
	 */
	private function recommend(): void {
		$raw = Options::raw();
		$tpi = isset( $raw['tpi'] ) && is_array( $raw['tpi'] ) ? $raw['tpi'] : array();
		if ( empty( $tpi['hreflang_regions'] ) ) {
			$this->recommendations[] = __( 'TranslatePress printed region variants in hreflang (en-US next to en): turn on "hreflang_regions" in this module\'s settings to keep them.', 'companion-for-polylang' );
		}
		$slug = isset( $raw['slug'] ) && is_array( $raw['slug'] ) ? $raw['slug'] : array();
		if ( ( $slug['x_default'] ?? 'polylang' ) !== 'default_language' ) {
			$this->recommendations[] = __( 'TranslatePress pointed x-default at the default language on every page: set the SLUG module\'s x-default to "default language" to keep it.', 'companion-for-polylang' );
		}
		$relational = Options::is_module_enabled( 'acf' ) ? 0 : $this->relational_count();
		if ( $relational > 0 ) {
			$counts = array();
			foreach ( $this->locales as $lang ) {
				$counts[] = sprintf( '%s: %d', $lang, $relational );
			}
			$this->recommendations[] = sprintf(
				/* translators: %s: number of values per language, such as "fr: 2, ne: 2". */
				__( 'Relational ACF values (images, galleries, post links) will keep pointing at source-language objects; turn on the ACF module to map them (%s).', 'companion-for-polylang' ),
				implode( ', ', $counts )
			);
		}
	}

	/**
	 * The path TranslatePress served a source post at in a language, built from its slug translations
	 * segment by segment (TPI-43): the post's and its ancestors' from `post`, else `other`; its terms' from
	 * `term`; a base from `taxonomy` or `post-type-base`. A segment without a row stays as it is.
	 *
	 * @param \WP_Post $post   Source.
	 * @param string   $path   The source's path, starting with a slash.
	 * @param string   $locale Locale.
	 */
	public function tp_path( \WP_Post $post, string $path, string $locale ): string {
		$segments = explode( '/', $path );
		$types    = array();

		// The post's own segment and, right before it, its ancestors'.
		$own = array_keys( $segments, $post->post_name, true );
		if ( '' !== $post->post_name && array() !== $own ) {
			$at    = (int) end( $own );
			$chain = array_merge( array( $post->ID ), get_post_ancestors( $post ) );
			foreach ( $chain as $id ) {
				if ( $at < 0 || get_post_field( 'post_name', $id ) !== $segments[ $at ] ) {
					break;
				}
				$types[ $at-- ] = array( 'post', 'other' );
			}
		}

		$terms = array();
		foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
			$attached = wp_get_object_terms( $post->ID, $taxonomy );
			foreach ( is_array( $attached ) ? $attached : array() as $term ) {
				$terms[ $term->slug ]                 = $term;
				$terms[ rawurldecode( $term->slug ) ] = $term;
				foreach ( get_ancestors( $term->term_id, $taxonomy, 'taxonomy' ) as $ancestor ) {
					$ancestor_term = get_term( (int) $ancestor, $taxonomy );
					if ( $ancestor_term instanceof \WP_Term ) {
						$terms[ $ancestor_term->slug ]                 = $ancestor_term;
						$terms[ rawurldecode( $ancestor_term->slug ) ] = $ancestor_term;
					}
				}
			}
		}

		foreach ( $segments as $i => $segment ) {
			if ( '' === $segment ) {
				continue;
			}
			$term = ! isset( $types[ $i ] ) ? ( $terms[ $segment ] ?? $terms[ rawurldecode( $segment ) ] ?? null ) : null;
			if ( $term instanceof \WP_Term ) {
				$translated = $this->translated_term_slug( $term, $locale );
				if ( '' !== $translated ) {
					$segments[ $i ] = $translated;
				}
				continue;
			}
			foreach ( $types[ $i ] ?? array( 'taxonomy', 'post-type-base' ) as $type ) {
				$translated = $this->slugs[ $type ][ $segment ][ $locale ] ?? '';
				if ( '' !== $translated ) {
					$segments[ $i ] = $translated;
					break;
				}
			}
		}
		return implode( '/', $segments );
	}

	/**
	 * The URL TranslatePress served a source post at in a language: under the language's URL slug, with
	 * the translated slugs of the source's path (TPI-43).
	 *
	 * @param int    $id     Source post.
	 * @param string $locale Locale.
	 * @param bool   $source Keep the source's path, as free TranslatePress alone serves it.
	 */
	public function tp_url( int $id, string $locale, bool $source = false ): string {
		$home = untrailingslashit( home_url() );
		$path = substr( (string) get_permalink( $id ), strlen( $home ) );
		$lang = (string) $this->polylang->default_language();
		if ( str_starts_with( $path, '/' . $lang . '/' ) ) {
			$path = substr( $path, strlen( $lang ) + 1 );
		}
		$path = '' === $path ? '/' : $path;
		$post = get_post( $id );
		if ( ! $source && $locale !== $this->default && $post instanceof \WP_Post ) {
			$path = $this->tp_path( $post, $path, $locale );
		}
		$default = $locale === $this->default && ! $this->default_subdirectory;
		return $default ? $home . $path : $home . '/' . ( $this->tp_slugs[ $locale ] ?? '' ) . $path;
	}

	/**
	 * Whether a path uses a translated base that Polylang will not serve, because the SLUG module is off:
	 * a URL change without a redirect, which `plan` lists (TPI-23, TPI-44).
	 *
	 * @param string $path Path.
	 * @param string $lang Language slug.
	 */
	public function uses_listed_base( string $path, string $lang ): bool {
		if ( $this->slug_module ) {
			return false;
		}
		$segments = array_map( static fn( string $segment ): string => sanitize_title( rawurldecode( $segment ) ), explode( '/', $path ) );
		foreach ( $this->bases as $per_lang ) {
			if ( isset( $per_lang[ $lang ] ) && in_array( $per_lang[ $lang ], $segments, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The URL TranslatePress served a term archive at in a language: the Polylang archive path with
	 * the translated taxonomy base and term slugs (TPI-49, TPI-51).
	 *
	 * @param \WP_Term $term   Source term.
	 * @param string   $locale Locale, or the default language slug for the untranslated address.
	 * @param bool     $source Whether to keep the source address (no translation).
	 */
	public function tp_term_path( \WP_Term $term, string $locale, bool $source = false ): string {
		$home = untrailingslashit( home_url() );
		$link = get_term_link( $term );
		$path = is_string( $link ) && str_starts_with( $link, $home ) ? substr( $link, strlen( $home ) ) : '';
		if ( str_starts_with( $path, '/' . $this->default . '/' ) ) {
			$path = substr( $path, strlen( $this->default ) + 1 );
		}
		$path = '' === $path ? '/' : $path;
		if ( $source || $locale === $this->default ) {
			$path = $this->source_term_path( $term, $path );
		} else {
			$path = $this->translated_term_path( $term, $path, $locale );
		}
		return $locale === $this->default && ! $this->default_subdirectory
			? $home . $path
			: $home . '/' . ( $this->tp_slugs[ $locale ] ?? '' ) . $path;
	}

	/**
	 * The path TranslatePress served a post at in a language (TPI-12, TPI-43).
	 *
	 * @param \WP_Post $post   Source.
	 * @param string   $locale Locale.
	 */
	private function tp_post_path( \WP_Post $post, string $locale ): string {
		$home         = untrailingslashit( home_url() );
		$path         = substr( (string) get_permalink( $post->ID ), strlen( $home ) );
		$default_lang = (string) $this->polylang->default_language();
		if ( '' !== $default_lang && str_starts_with( $path, '/' . $default_lang . '/' ) ) {
			$path = substr( $path, strlen( $default_lang ) + 1 );
		}
		$path = '' === $path ? '/' : $path;
		if ( $locale !== $this->default ) {
			$path = $this->tp_path( $post, $path, $locale );
		}
		return $locale === $this->default && ! $this->default_subdirectory
			? $path
			: '/' . ( $this->tp_slugs[ $locale ] ?? '' ) . $path;
	}

	/**
	 * The Polylang path a post translation will serve under a language and slug.
	 *
	 * @param \WP_Post $post Source.
	 * @param string   $lang Polylang language slug.
	 * @param string   $slug Target post slug.
	 */
	private function polylang_post_path( \WP_Post $post, string $lang, string $slug ): string {
		$home         = untrailingslashit( home_url() );
		$path         = substr( (string) get_permalink( $post->ID ), strlen( $home ) );
		$default_lang = (string) $this->polylang->default_language();
		if ( '' !== $default_lang && str_starts_with( $path, '/' . $default_lang . '/' ) ) {
			$path = substr( $path, strlen( $default_lang ) + 1 );
		}
		$path     = '' === $path ? '/' : $path;
		$slug     = rawurldecode( $slug );
		$segments = explode( '/', $path );
		for ( $i = count( $segments ) - 1; $i >= 0; $i-- ) {
			if ( '' === $segments[ $i ] ) {
				continue;
			}
			if ( $segments[ $i ] === $post->post_name || rawurldecode( $segments[ $i ] ) === $post->post_name ) {
				$segments[ $i ] = $slug;
			}
			break;
		}
		$path = implode( '/', $segments );
		return ( $lang === $default_lang ? '' : '/' . $lang ) . ( str_starts_with( $path, '/' ) ? $path : '/' . $path );
	}

	/**
	 * The archive path a term translation will serve, predicted from the slug tables and bases for a
	 * term that does not exist yet (TPI-51). Path only, with no host.
	 *
	 * @param \WP_Term $term   Source term.
	 * @param string   $locale Locale.
	 */
	private function predicted_term_path( \WP_Term $term, string $locale ): string {
		$lang = $this->locales[ $locale ] ?? '';
		if ( '' === $lang ) {
			return '';
		}
		$home = untrailingslashit( home_url() );
		$link = get_term_link( $term );
		if ( ! is_string( $link ) ) {
			return '';
		}
		$path         = substr( $link, strlen( $home ) );
		$default_lang = (string) $this->polylang->default_language();
		if ( '' !== $default_lang && str_starts_with( $path, '/' . $default_lang . '/' ) ) {
			$path = substr( $path, strlen( $default_lang ) + 1 );
		}
		$path     = '' === $path ? '/' : $path;
		$segments = explode( '/', $path );
		$chain    = array_merge( array( (int) $term->term_id ), array_map( 'intval', get_ancestors( (int) $term->term_id, $term->taxonomy, 'taxonomy' ) ) );
		$index    = count( $segments ) - 1;
		foreach ( $chain as $related_id ) {
			$related = get_term( $related_id );
			if ( ! $related instanceof \WP_Term ) {
				continue;
			}
			while ( $index >= 0 && ( '' === $segments[ $index ] || ( $segments[ $index ] !== $related->slug && rawurldecode( $segments[ $index ] ) !== $related->slug ) ) ) {
				--$index;
			}
			if ( $index >= 0 ) {
				$segments[ $index ] = rawurldecode( $this->term_slug( $related, $locale ) );
				--$index;
			}
		}
		if ( $this->slug_module ) {
			$base = $this->bases[ 'taxonomy:' . $term->taxonomy ][ $lang ] ?? '';
			if ( '' !== $base ) {
				$registered  = ( new \CompanionForPolylang\Modules\Slug\Types( $this->polylang ) )->registered_bases();
				$source_base = array_search( 'taxonomy:' . $term->taxonomy, $registered, true );
				if ( is_string( $source_base ) && '' !== $source_base ) {
					foreach ( $segments as $i => $segment ) {
						if ( $segment === $source_base ) {
							$segments[ $i ] = $base;
							break;
						}
					}
				}
			}
		}
		$out = implode( '/', $segments );
		return ( $lang === $default_lang ? '' : '/' . $lang ) . ( str_starts_with( $out, '/' ) ? $out : '/' . $out );
	}

	/**
	 * A term archive path with each term and ancestor segment replaced by the source term's
	 * TranslatePress original slug (issue #272).
	 *
	 * @param \WP_Term $term Source term.
	 * @param string   $path Archive path.
	 */
	private function source_term_path( \WP_Term $term, string $path ): string {
		$segments = explode( '/', $path );
		$slugs    = array();
		foreach ( array_merge( array( $term->term_id ), get_ancestors( $term->term_id, $term->taxonomy, 'taxonomy' ) ) as $id ) {
			$related = get_term( (int) $id );
			if ( $related instanceof \WP_Term ) {
				$source                                  = $this->source_term_slug( $related );
				$slugs[ $related->slug ]                 = $source;
				$slugs[ rawurldecode( $related->slug ) ] = $source;
				$slugs[ $source ]                        = $source;
			}
		}
		foreach ( $segments as $i => $segment ) {
			if ( '' === $segment ) {
				continue;
			}
			$source = $slugs[ $segment ] ?? $slugs[ rawurldecode( $segment ) ] ?? '';
			if ( '' !== $source ) {
				$segments[ $i ] = $source;
			}
		}
		return implode( '/', $segments );
	}

	/**
	 * A term archive path with each segment translated from the slug tables: the slugs of the term
	 * and its ancestors from `term`, the taxonomy base from `taxonomy`.
	 *
	 * @param \WP_Term $term   Source term.
	 * @param string   $path   Archive path.
	 * @param string   $locale Locale.
	 */
	private function translated_term_path( \WP_Term $term, string $path, string $locale ): string {
		$segments = explode( '/', $path );
		$slugs    = array();
		foreach ( array_merge( array( $term->term_id ), get_ancestors( $term->term_id, $term->taxonomy, 'taxonomy' ) ) as $id ) {
			$related = get_term( (int) $id );
			if ( $related instanceof \WP_Term ) {
				$source                                  = $this->source_term_slug( $related );
				$slugs[ $related->slug ]                 = $related;
				$slugs[ rawurldecode( $related->slug ) ] = $related;
				$slugs[ $source ]                        = $related;
			}
		}
		$lang = $this->locales[ $locale ] ?? '';
		foreach ( $segments as $i => $segment ) {
			if ( '' === $segment ) {
				continue;
			}
			$related    = $slugs[ $segment ] ?? $slugs[ rawurldecode( $segment ) ] ?? null;
			$translated = $related instanceof \WP_Term
				? $this->translated_term_slug( $related, $locale )
				: ( $this->bases[ 'taxonomy:' . $term->taxonomy ][ $lang ] ?? '' );
			if ( '' !== $translated ) {
				$segments[ $i ] = $translated;
			}
		}
		return implode( '/', $segments );
	}

	/**
	 * The slug a post's translation gets from TranslatePress, before any limit: its translated slug,
	 * else the source's. A post or page slug may also be stored as `other` (TPI-40, TPI-41).
	 *
	 * @param \WP_Post $post   Source.
	 * @param string   $locale Locale.
	 */
	public function post_slug( \WP_Post $post, string $locale ): string {
		$translated = $this->slugs['post'][ $post->post_name ][ $locale ] ?? ( $this->slugs['other'][ $post->post_name ][ $locale ] ?? '' );
		return '' !== $translated ? $translated : $post->post_name;
	}

	/**
	 * The slug a term's translation gets: its translated slug, else the source's. A term slug may be
	 * stored under `term` or `other` (issue #272). When the source slug was renamed (for example
	 * `uncategorized-en` while TranslatePress has `uncategorized`), its sanitized name and the slug
	 * without the default-language suffix are tried as aliases.
	 *
	 * @param \WP_Term $term   Source.
	 * @param string   $locale Locale.
	 */
	public function term_slug( \WP_Term $term, string $locale ): string {
		$translated = $this->translated_term_slug( $term, $locale );
		return '' !== $translated ? $translated : $this->source_term_slug( $term );
	}

	/**
	 * TranslatePress's original source slug for a term: the slug-table original that matches the
	 * term's current slug, name or default-language suffix alias, else the current slug (issue #272).
	 *
	 * @param \WP_Term $term Source term.
	 */
	public function source_term_slug( \WP_Term $term ): string {
		$current = (string) $term->slug;
		foreach ( array( $current, rawurldecode( $current ) ) as $slug ) {
			foreach ( array( 'term', 'other' ) as $type ) {
				foreach ( array_keys( $this->slugs[ $type ] ?? array() ) as $original ) {
					if ( 0 === strcasecmp( (string) $original, $slug ) ) {
						return (string) $original;
					}
				}
			}
		}
		foreach ( $this->term_slug_keys( $term ) as $candidate ) {
			foreach ( array( 'term', 'other' ) as $type ) {
				foreach ( array_keys( $this->slugs[ $type ] ?? array() ) as $original ) {
					if ( 0 === strcasecmp( (string) $original, $candidate ) ) {
						return (string) $original;
					}
				}
			}
		}
		return $current;
	}

	/**
	 * TranslatePress's translated slug for a term from the `term` or `other` rows.
	 *
	 * @param \WP_Term $term   Source term.
	 * @param string   $locale Locale.
	 */
	private function translated_term_slug( \WP_Term $term, string $locale ): string {
		foreach ( $this->term_slug_keys( $term ) as $key ) {
			foreach ( array( 'term', 'other' ) as $type ) {
				$translated = $this->slugs[ $type ][ $key ][ $locale ] ?? '';
				if ( '' !== $translated ) {
					return (string) $translated;
				}
			}
		}
		return '';
	}

	/**
	 * Original keys to try in the TranslatePress slug tables for a source term.
	 *
	 * @param \WP_Term $term Source term.
	 * @return list<string>
	 */
	private function term_slug_keys( \WP_Term $term ): array {
		$slug = (string) $term->slug;
		$keys = array( $slug, rawurldecode( $slug ) );
		$name = sanitize_title( $term->name );
		$lang = (string) $this->polylang->default_language();
		if ( '' !== $name ) {
			$keys[] = $name;
			$keys[] = rawurldecode( $name );
		}
		if ( '' !== $lang ) {
			$suffix = '-' . strtolower( $lang );
			foreach ( array( $slug, rawurldecode( $slug ) ) as $candidate ) {
				if ( str_ends_with( strtolower( $candidate ), $suffix ) && strlen( $candidate ) > strlen( $suffix ) ) {
					$keys[] = substr( $candidate, 0, strlen( $candidate ) - strlen( $suffix ) );
				}
			}
		}
		$out = array();
		foreach ( $keys as $key ) {
			$key = (string) $key;
			if ( '' === $key ) {
				continue;
			}
			$out[ $key ]               = true;
			$out[ strtolower( $key ) ] = true;
		}
		return array_map( 'strval', array_keys( $out ) );
	}

	/**
	 * A post's translation in Polylang, if it exists. A group member that was deleted is none (TPI-45).
	 *
	 * @param int    $post_id Post.
	 * @param string $lang    Language slug.
	 */
	public function polylang_post( int $post_id, string $lang ): ?int {
		$id = (int) ( $this->polylang->post_translations( $post_id )[ $lang ] ?? 0 );
		return $id > 0 && get_post( $id ) instanceof \WP_Post ? $id : null;
	}

	/**
	 * A term's translation in Polylang, if it exists.
	 *
	 * @param int    $term_id Term.
	 * @param string $lang    Language slug.
	 */
	public function polylang_term( int $term_id, string $lang ): ?int {
		$id = function_exists( 'pll_get_term' ) ? pll_get_term( $term_id, $lang ) : 0;
		return is_int( $id ) && $id > 0 && get_term( $id ) instanceof \WP_Term ? $id : null;
	}

	/**
	 * Whether a post of the same type, other than the translation itself, uses a slug.
	 *
	 * @param string   $slug Slug.
	 * @param \WP_Post $post Source.
	 * @param string   $lang Language of the translation.
	 */
	private function post_slug_taken( string $slug, \WP_Post $post, string $lang ): bool {
		global $wpdb;
		$translation = $this->polylang->post_translations( $post->ID )[ $lang ] ?? 0;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_type = %s", $slug, $post->post_type ) );
		foreach ( $ids as $id ) {
			if ( (int) $id !== $translation ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A language's name for the TPI-02 message.
	 *
	 * @param string $locale Locale.
	 */
	private static function language_name( string $locale ): string {
		if ( class_exists( '\Locale' ) ) {
			$name = \Locale::getDisplayLanguage( $locale, $locale );
			if ( is_string( $name ) && '' !== $name && $name !== $locale ) {
				return function_exists( 'mb_convert_case' ) ? mb_convert_case( mb_substr( $name, 0, 1 ), MB_CASE_UPPER ) . mb_substr( $name, 1 ) : ucfirst( $name );
			}
		}
		return $locale;
	}

	/**
	 * Number of posts per post type in scope.
	 *
	 * @return array<string, int>
	 */
	public function post_counts(): array {
		$out = array();
		foreach ( $this->posts as $id ) {
			$type         = (string) get_post_type( $id );
			$out[ $type ] = ( $out[ $type ] ?? 0 ) + 1;
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Number of terms per taxonomy in scope.
	 *
	 * @return array<string, int>
	 */
	public function term_counts(): array {
		$out = array();
		foreach ( $this->terms as $id ) {
			$term = get_term( $id );
			if ( $term instanceof \WP_Term ) {
				$out[ $term->taxonomy ] = ( $out[ $term->taxonomy ] ?? 0 ) + 1;
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Number of slug translations per type.
	 *
	 * @return array<string, int>
	 */
	public function slug_counts(): array {
		$out = array();
		foreach ( $this->slugs as $type => $originals ) {
			foreach ( $originals as $per_locale ) {
				$out[ $type ] = ( $out[ $type ] ?? 0 ) + count( $per_locale );
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Whether a dictionary original is content of a post in scope rather than page chrome (TPI-36,
	 * TPI-55). Lets baseline verify check one chrome row without loading every dictionary row.
	 *
	 * @param string $original Dictionary original.
	 */
	public function is_content_text( string $original ): bool {
		if ( null === $this->scope_texts ) {
			$this->scope_texts = $this->texts_in_scope();
		}
		$visible = ContentTranslator::visible( $original );
		if ( '' === $visible ) {
			return false;
		}
		return isset( $this->scope_texts['nodes'][ $visible ] )
			|| ( str_contains( $original, '<' ) && str_contains( $this->scope_texts['all'], $original ) );
	}

	/**
	 * Page chrome and theme strings per translation locale (TPI-36): the translated dictionary rows whose
	 * original appears in no field of any post in scope, and the translated gettext rows. Each as
	 * original => translation, dictionary rows first.
	 *
	 * @return array<string, array{dictionary: array<string, string>, gettext: array<string, string>}>
	 */
	public function chrome(): array {
		$texts = $this->texts_in_scope();
		$out   = array();
		foreach ( array_keys( $this->locales ) as $locale ) {
			$dictionary = array();
			foreach ( TranslatePress::dictionary_rows( $this->default, $locale ) as $row ) {
				$original = ContentTranslator::visible( $row['original'] );
				if ( '' === $original || isset( $texts['nodes'][ $original ] ) || ( str_contains( $row['original'], '<' ) && str_contains( $texts['all'], $original ) ) ) {
					continue;
				}
				$dictionary[ $row['original'] ] = $row['translated'];
			}
			$gettext = array();
			foreach ( TranslatePress::gettext_rows( $locale ) as $row ) {
				$gettext[ $row['original'] ] = $row['translated'];
			}
			$out[ $locale ] = array(
				'dictionary' => $dictionary,
				'gettext'    => $gettext,
			);
		}
		return $out;
	}

	/**
	 * The text of every field of the posts in scope, as TranslatePress would see it: each text node, and
	 * all text in one string.
	 *
	 * @return array{nodes: array<string, true>, all: string}
	 */
	private function texts_in_scope(): array {
		$nodes = array();
		$all   = array();
		foreach ( $this->posts as $id ) {
			$post = get_post( $id );
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			$values = array( $post->post_title, $post->post_content, $post->post_excerpt );
			foreach ( AcfFields::text( $id ) as $leaf ) {
				$values[] = $leaf['value'];
			}
			foreach ( $values as $value ) {
				foreach ( array( $value, wptexturize( $value ) ) as $variant ) {
					$all[]  = ContentTranslator::visible( wp_strip_all_tags( $variant ) );
					$pieces = preg_split( '/<[^>]*>|\R\s*\R/u', $variant );
					foreach ( is_array( $pieces ) ? $pieces : array() as $piece ) {
						$piece = ContentTranslator::visible( $piece );
						if ( '' !== $piece ) {
							$nodes[ $piece ] = true;
						}
					}
				}
			}
		}
		return array(
			'nodes' => $nodes,
			'all'   => implode( "\n", $all ),
		);
	}

	/**
	 * Relational ACF values of the posts in scope (TPI-34): with the ACF module off they keep pointing at
	 * source-language objects.
	 */
	public function relational_count(): int {
		$count = 0;
		foreach ( $this->posts as $id ) {
			$count += count( AcfFields::relational( $id ) );
		}
		return $count;
	}
}
