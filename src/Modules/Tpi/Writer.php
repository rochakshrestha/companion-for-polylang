<?php
/**
 * Writes the Polylang translations of an import run.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Tpi;

use CompanionForPolylang\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Creates or updates one translation per source and language from what the TranslatePress context
 * returned, in Polylang's own translation groups (TPI-04 to TPI-18).
 */
final class Writer {

	/**
	 * Run marker meta key.
	 */
	public const RUN_META = '_cfpll_tpi_run';

	/**
	 * Legacy slug meta key.
	 */
	public const LEGACY_META = '_cfpll_tpi_legacy_slug';

	/**
	 * Option holding the runs.
	 */
	public const RUNS_OPTION = 'cfpll_tpi_runs';

	/**
	 * Option holding the pagination words.
	 */
	public const PAGINATION_OPTION = 'cfpll_tpi_pagination';

	/**
	 * Meta keys never copied (TPI-07).
	 */
	private const SKIPPED_META = array( '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date', '_encloseme', '_pingme', '_wp_trash_meta_status', '_wp_trash_meta_time', '_wp_desired_post_slug' );

	/**
	 * Plan.
	 *
	 * @var Plan
	 */
	private Plan $plan;

	/**
	 * Child results.
	 *
	 * @var array<string, mixed>
	 */
	private array $extracted;

	/**
	 * Options: dry-run, overwrite-edited, no-meta, seo (rankmath|yoast|'').
	 *
	 * @var array<string, mixed>
	 */
	private array $options;

	/**
	 * Run ID.
	 *
	 * @var int
	 */
	private int $run;

	/**
	 * What happened.
	 *
	 * @var array{created: int, updated: int, terms_created: int, terms_updated: int, edited: list<string>, existing: list<string>, misses: list<string>, errors: list<string>}
	 */
	public array $report = array(
		'created'       => 0,
		'updated'       => 0,
		'terms_created' => 0,
		'terms_updated' => 0,
		'edited'        => array(),
		'existing'      => array(),
		'misses'        => array(),
		'errors'        => array(),
	);

	/**
	 * Translations whose parent waits for the second pass: translation => [source, language].
	 *
	 * @var array<int, array{0: int, 1: string}>
	 */
	private array $orphans = array();

	/**
	 * Constructor.
	 *
	 * @param Plan                 $plan      Plan.
	 * @param array<string, mixed> $extracted Child results.
	 * @param array<string, mixed> $options   Options.
	 * @param int                  $run       Run ID.
	 */
	public function __construct( Plan $plan, array $extracted, array $options, int $run ) {
		$this->plan      = $plan;
		$this->extracted = $extracted;
		$this->options   = $options;
		$this->run       = $run;
	}

	/**
	 * Writes everything, terms first.
	 */
	public function write(): void {
		if ( function_exists( 'kses_remove_filters' ) ) {
			kses_remove_filters(); // WP-CLI has no user: content is written as TranslatePress stored it.
		}
		foreach ( $this->plan->terms as $term_id ) {
			foreach ( $this->plan->locales as $locale => $lang ) {
				$this->term( $term_id, $locale, $lang );
			}
		}
		foreach ( $this->plan->posts as $post_id ) {
			foreach ( $this->plan->locales as $locale => $lang ) {
				$this->post( $post_id, $locale, $lang );
			}
		}
		// Second pass: parents created after their children (Edge cases).
		foreach ( $this->orphans as $translation => list( $source, $lang ) ) {
			$parent = $this->translated_post( (int) wp_get_post_parent_id( $source ), $lang );
			if ( $parent > 0 && ! $this->dry() ) {
				global $wpdb;
				$wpdb->update( $wpdb->posts, array( 'post_parent' => $parent ), array( 'ID' => $translation ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				clean_post_cache( $translation );
			}
		}
		$this->site();
	}

	/**
	 * Whether this is a dry run.
	 */
	private function dry(): bool {
		return ! empty( $this->options['dry-run'] );
	}

	/**
	 * One term translation (TPI-11).
	 *
	 * @param int    $term_id Source.
	 * @param string $locale  Locale.
	 * @param string $lang    Language slug.
	 */
	private function term( int $term_id, string $locale, string $lang ): void {
		$term = get_term( $term_id );
		if ( ! $term instanceof \WP_Term ) {
			return;
		}
		$result = $this->extracted['terms'][ (string) $term_id ][ $locale ] ?? null;
		$name   = is_array( $result ) && ! empty( $result['translated'] ) ? (string) $result['value'] : $term->name;
		$slug   = rawurldecode( $this->plan->term_slug( $term, $locale ) );
		$parent = $term->parent > 0 ? (int) $this->plan->polylang_term( $term->parent, $lang ) : 0;

		$existing = $this->plan->polylang_term( $term_id, $lang );
		if ( $this->dry() ) {
			null === $existing ? ++$this->report['terms_created'] : ++$this->report['terms_updated'];
			return;
		}
		if ( null !== $existing ) {
			$args = array(
				'name'   => $name,
				'parent' => $parent,
			);
			if ( $slug !== $term->slug || '' !== (string) get_term_meta( $existing, self::RUN_META, true ) ) {
				$args['slug'] = $slug;
			}
			$updated = pll_update_term( $existing, $args );
			if ( is_wp_error( $updated ) ) {
				$this->report['errors'][] = sprintf( '%s %d (%s): %s', $term->taxonomy, $term_id, $lang, $updated->get_error_message() );
				return;
			}
			if ( '' !== (string) get_term_meta( $existing, self::RUN_META, true ) ) {
				update_term_meta( $existing, self::RUN_META, (string) $this->run );
			}
			++$this->report['terms_updated'];
			return;
		}

		$group          = function_exists( 'pll_get_term_translations' ) ? (array) pll_get_term_translations( $term_id ) : array();
		$group[ $lang ] = 0;
		$created        = pll_insert_term(
			$name,
			$term->taxonomy,
			$lang,
			array(
				'slug'   => $slug,
				'parent' => $parent,
			)
		);
		if ( is_wp_error( $created ) && 'term_exists' === $created->get_error_code() ) {
			// An untranslated name equals the source's: WordPress takes the same name only with another
			// slug. Insert with a temporary one, then give it the slug as an update, where shared slugs apply.
			$created = pll_insert_term(
				$name,
				$term->taxonomy,
				$lang,
				array(
					'slug'   => sanitize_title( $slug ) . '-' . $lang . '-' . wp_generate_password( 6, false, false ),
					'parent' => $parent,
				)
			);
			if ( is_array( $created ) ) {
				$renamed = pll_update_term( (int) $created['term_id'], array( 'slug' => $slug ) );
				if ( ! is_array( $renamed ) ) {
					pll_update_term( (int) $created['term_id'], array( 'slug' => sanitize_title( $slug ) . '-' . $lang ) ); // Polylang's own suffix.
				}
			}
		}
		if ( ! is_array( $created ) ) {
			$this->report['errors'][] = sprintf( '%s %d (%s): %s', $term->taxonomy, $term_id, $lang, $created->get_error_message() );
			return;
		}
		$id             = (int) $created['term_id'];
		$group[ $lang ] = $id;
		$group[ (string) $this->plan->polylang->default_language() ] = $term_id;
		pll_save_term_translations( array_map( 'intval', array_filter( $group ) ) );
		update_term_meta( $id, self::RUN_META, (string) $this->run );
		++$this->report['terms_created'];
	}

	/**
	 * One post translation (TPI-04 to TPI-10, TPI-12, TPI-16, TPI-18).
	 *
	 * @param int    $source_id Source.
	 * @param string $locale    Locale.
	 * @param string $lang      Language slug.
	 */
	private function post( int $source_id, string $locale, string $lang ): void {
		$source = get_post( $source_id );
		if ( ! $source instanceof \WP_Post ) {
			return;
		}
		$fields   = (array) ( $this->extracted['posts'][ (string) $source_id ][ $locale ] ?? array() );
		$existing = $this->translated_post( $source_id, $lang );

		if ( $existing > 0 ) {
			$run = (string) get_post_meta( $existing, self::RUN_META, true );
			if ( '' === $run ) {
				$this->report['existing'][] = sprintf( '%s %d (%s): %d', $source->post_type, $source_id, $lang, $existing );
				return;
			}
			if ( empty( $this->options['overwrite-edited'] ) && $this->edited_since( $existing, (int) $run ) ) {
				$this->report['edited'][] = sprintf( '%s %d (%s): %d', $source->post_type, $source_id, $lang, $existing );
				return;
			}
		}

		$this->count_misses( $source, $lang, $fields );
		if ( $this->dry() ) {
			$existing > 0 ? ++$this->report['updated'] : ++$this->report['created'];
			return;
		}

		$parent = 0;
		if ( $source->post_parent > 0 ) {
			$parent = $this->translated_post( $source->post_parent, $lang );
		}
		$postarr = array(
			'post_type'      => $source->post_type,
			'post_status'    => $source->post_status,
			'post_author'    => (int) $source->post_author,
			'menu_order'     => $source->menu_order,
			'post_date'      => $source->post_date,
			'post_date_gmt'  => $source->post_date_gmt,
			'comment_status' => $source->comment_status,
			'ping_status'    => $source->ping_status,
			'post_password'  => $source->post_password,
			'post_mime_type' => $source->post_mime_type,
			'post_parent'    => $parent,
			'post_title'     => self::value( $fields, 'post_title', $source->post_title ),
			'post_content'   => self::value( $fields, 'post_content', $source->post_content ),
			'post_excerpt'   => self::value( $fields, 'post_excerpt', $source->post_excerpt ),
			'post_name'      => $existing > 0 ? get_post_field( 'post_name', $existing ) : '',
		);

		if ( $existing > 0 ) {
			$postarr['ID'] = $existing;
			$id            = wp_insert_post( wp_slash( $postarr ), true );
		} else {
			$id = pll_insert_post( wp_slash( $postarr ), $lang );
		}
		if ( is_wp_error( $id ) || ! is_int( $id ) || $id <= 0 ) {
			$this->report['errors'][] = sprintf( '%s %d (%s): %s', $source->post_type, $source_id, $lang, is_wp_error( $id ) ? $id->get_error_message() : '' );
			return;
		}
		if ( 0 === $existing ) {
			$this->plan->polylang->link_translation( $source_id, $id, $lang );
			++$this->report['created'];
		} else {
			++$this->report['updated'];
		}
		if ( $source->post_parent > 0 && 0 === $parent ) {
			$this->orphans[ $id ] = array( $source_id, $lang );
		}

		$this->slug( $source, $id, $locale );
		$this->terms( $source, $id, $lang );
		$this->meta( $source, $id, $fields );
		self::set_meta( $id, self::RUN_META, (string) $this->run );

		global $wpdb;
		// Last: every save above moved post_modified (TPI-04).
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->posts,
			array(
				'post_modified'     => $source->post_modified,
				'post_modified_gmt' => $source->post_modified_gmt,
			),
			array( 'ID' => $id )
		);
		clean_post_cache( $id );
	}

	/**
	 * A field's value: translated or the source's (TPI-09).
	 *
	 * @param array<mixed> $fields   Fields.
	 * @param string       $name     Field.
	 * @param string       $fallback Source value.
	 */
	private static function value( array $fields, string $name, string $fallback ): string {
		return isset( $fields[ $name ]['value'] ) && is_string( $fields[ $name ]['value'] ) ? $fields[ $name ]['value'] : $fallback;
	}

	/**
	 * Counts untranslated text per post and language (TPI-09).
	 *
	 * @param \WP_Post     $source Source.
	 * @param string       $lang   Language slug.
	 * @param array<mixed> $fields Fields.
	 */
	private function count_misses( \WP_Post $source, string $lang, array $fields ): void {
		$names = array();
		foreach ( $fields as $name => $field ) {
			if ( is_array( $field ) && ! empty( $field['misses'] ) ) {
				$names[] = (string) $name;
			}
		}
		if ( array() !== $names ) {
			$this->report['misses'][] = sprintf( '%s %d (%s): %d (%s)', $source->post_type, $source->ID, $lang, count( $names ), implode( ', ', $names ) );
		}
	}

	/**
	 * The translation's slug: TranslatePress's, cut to the source's when over 200 bytes, made unique
	 * where it must be; an address that could not be kept is stored for the 301 (TPI-12, TPI-16).
	 *
	 * @param \WP_Post $source Source.
	 * @param int      $id     Translation.
	 * @param string   $locale Locale.
	 */
	private function slug( \WP_Post $source, int $id, string $locale ): void {
		global $wpdb;
		if ( $id <= 0 ) {
			return;
		}
		$desired = $this->plan->post_slug( $source, $locale );
		$legacy  = '';
		if ( strlen( $desired ) > 200 ) {
			$legacy  = $desired;
			$desired = $source->post_name;
		}
		$post   = get_post( $id );
		$unique = $post instanceof \WP_Post ? wp_unique_post_slug( $desired, $id, $post->post_status, $post->post_type, $post->post_parent ) : $desired;
		if ( $unique !== $desired && '' === $legacy ) {
			$legacy = $desired;
		}
		$wpdb->update( $wpdb->posts, array( 'post_name' => $unique ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_post_cache( $id );
		if ( '' !== $legacy ) {
			self::set_meta( $id, self::LEGACY_META, $legacy );
		} else {
			delete_post_meta( $id, self::LEGACY_META );
		}
	}

	/**
	 * The source's terms, mapped to their translations (TPI-04).
	 *
	 * @param \WP_Post $source Source.
	 * @param int      $id     Translation.
	 * @param string   $lang   Language slug.
	 */
	private function terms( \WP_Post $source, int $id, string $lang ): void {
		foreach ( get_object_taxonomies( $source->post_type ) as $taxonomy ) {
			if ( 'language' === $taxonomy || 'post_translations' === $taxonomy ) {
				continue;
			}
			$terms = wp_get_object_terms( $source->ID, $taxonomy, array( 'fields' => 'ids' ) );
			if ( ! is_array( $terms ) ) {
				continue;
			}
			$ids = array();
			foreach ( $terms as $term_id ) {
				if ( $this->plan->polylang->is_translated_taxonomy( $taxonomy ) ) {
					$translated = $this->plan->polylang_term( (int) $term_id, $lang );
					if ( null !== $translated ) {
						$ids[] = $translated;
					}
				} else {
					$ids[] = (int) $term_id;
				}
			}
			wp_set_object_terms( $id, $ids, $taxonomy );
		}
	}

	/**
	 * Custom fields: copied, with translated ACF values and literal SEO values (TPI-07, TPI-08).
	 *
	 * @param \WP_Post     $source Source.
	 * @param int          $id     Translation.
	 * @param array<mixed> $fields Fields.
	 */
	private function meta( \WP_Post $source, int $id, array $fields ): void {
		if ( $id <= 0 ) {
			return;
		}
		$no_meta = ! empty( $this->options['no-meta'] );
		foreach ( (array) get_post_meta( $source->ID ) as $key => $values ) {
			$key = (string) $key;
			if ( ! self::copied( $key ) || ( $no_meta && ! is_protected_meta( $key, 'post' ) ) ) {
				continue;
			}
			$values = array_map( static fn( $value ) => maybe_unserialize( (string) $value ), (array) $values );
			if ( '_wp_page_template' === $key ) {
				self::set_meta( $id, $key, (string) ( $values[0] ?? '' ) ); // wp_update_post() rejects templates WP-CLI can't see.
				continue;
			}
			if ( isset( $fields[ 'meta:' . $key ]['value'] ) && 1 === count( $values ) ) {
				$values = array( (string) $fields[ 'meta:' . $key ]['value'] );
			}
			delete_post_meta( $id, $key );
			foreach ( $values as $value ) {
				add_post_meta( $id, $key, wp_slash( $value ) );
			}
		}
		if ( $no_meta ) {
			return;
		}
		$keys = array(
			'rankmath' => array( 'rank_math_title', 'rank_math_description' ),
			'yoast'    => array( '_yoast_wpseo_title', '_yoast_wpseo_metadesc' ),
		);
		$seo  = (string) ( $this->options['seo'] ?? '' );
		if ( isset( $keys[ $seo ] ) ) {
			foreach ( array(
				'seo:title'       => $keys[ $seo ][0],
				'seo:description' => $keys[ $seo ][1],
			) as $field => $key ) {
				if ( ! empty( $fields[ $field ]['translated'] ) && isset( $fields[ $field ]['value'] ) ) {
					update_post_meta( $id, $key, wp_slash( (string) $fields[ $field ]['value'] ) );
				}
			}
		}
	}

	/**
	 * Whether a meta key is copied to translations.
	 *
	 * @param string $key Meta key.
	 */
	private static function copied( string $key ): bool {
		return ! in_array( $key, self::SKIPPED_META, true )
			&& ! str_starts_with( $key, '_pll_' )
			&& ! str_starts_with( $key, '_cfpll_' )
			&& ! str_starts_with( $key, '_oembed_' )
			&& ! str_starts_with( $key, '_transient' );
	}

	/**
	 * Writes one meta value without meta hooks, so Polylang's sync never sees it.
	 *
	 * @param int    $id    Post.
	 * @param string $key   Meta key.
	 * @param string $value Value.
	 */
	private static function set_meta( int $id, string $key, string $value ): void {
		global $wpdb;
		$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->postmeta,
			array(
				'post_id'  => $id,
				'meta_key' => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			)
		);
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->postmeta,
			array(
				'post_id'    => $id,
				'meta_key'   => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		wp_cache_delete( $id, 'post_meta' );
	}

	/**
	 * A post's translation in Polylang, or 0.
	 *
	 * @param int    $post_id Post.
	 * @param string $lang    Language slug.
	 */
	private function translated_post( int $post_id, string $lang ): int {
		return $post_id > 0 ? (int) ( $this->plan->polylang->post_translations( $post_id )[ $lang ] ?? 0 ) : 0;
	}

	/**
	 * Whether an imported translation was changed after the run that wrote it (TPI-18).
	 *
	 * @param int $id  Translation.
	 * @param int $run Run ID.
	 */
	private function edited_since( int $id, int $run ): bool {
		$runs = get_option( self::RUNS_OPTION, array() );
		$time = is_array( $runs ) && isset( $runs[ $run ]['time'] ) ? (int) $runs[ $run ]['time'] : 0;
		$post = get_post( $id );
		if ( 0 === $time || ! $post instanceof \WP_Post ) {
			return false;
		}
		return strtotime( $post->post_modified_gmt . ' UTC' ) > $time;
	}

	/**
	 * Site-wide data: translated bases for SLUG and the pagination words (TPI-13, TPI-15).
	 */
	private function site(): void {
		if ( $this->dry() ) {
			return;
		}
		if ( array() !== $this->plan->pagination ) {
			update_option( self::PAGINATION_OPTION, $this->plan->pagination, true );
		}
		if ( ! $this->plan->slug_module || array() === $this->plan->bases ) {
			return;
		}
		$stored = Options::raw();
		$slug   = isset( $stored['slug'] ) && is_array( $stored['slug'] ) ? $stored['slug'] : array();
		$bases  = isset( $slug['bases'] ) && is_array( $slug['bases'] ) ? $slug['bases'] : array();
		$before = $bases;
		foreach ( $this->plan->bases as $key => $per_lang ) {
			$bases[ $key ] = array_merge( isset( $bases[ $key ] ) && is_array( $bases[ $key ] ) ? $bases[ $key ] : array(), $per_lang );
		}
		if ( $bases === $before ) {
			return;
		}
		$slug['bases']  = $bases;
		$stored['slug'] = $slug;
		update_option( Options::OPTION_NAME, $stored );
		flush_rewrite_rules( false ); // Once, now that the bases changed.
	}
}
