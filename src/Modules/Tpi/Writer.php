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
 * Creates or updates one translation per source and language from a bundle body (Bundle::body()), in
 * Polylang's own translation groups (TPI-04 to TPI-18, TPI-26 to TPI-29, TPI-34). `run` builds the body and
 * writes it at once; `apply` and the bundle screen read it from a file, the screen in batches.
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
	public const SKIPPED_META = array( '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date', '_encloseme', '_pingme', '_wp_trash_meta_status', '_wp_trash_meta_time', '_wp_desired_post_slug' );

	/**
	 * Plan.
	 *
	 * @var Plan
	 */
	private Plan $plan;

	/**
	 * Bundle body.
	 *
	 * @var array<string, mixed>
	 */
	private array $body;

	/**
	 * Options: dry-run, overwrite-edited.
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
	 * @var array{created: int, updated: int, terms_created: int, terms_updated: int, edited: list<string>, existing: list<string>, misses: list<string>, errors: list<string>, skipped: list<string>}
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
		'skipped'       => array(),
	);

	/**
	 * Misses of the translations written, for the miss file (TPI-35).
	 *
	 * @var list<array{source: int, lang: string, path: string, text: string, reason: string}>
	 */
	public array $missed = array();

	/**
	 * Whether a final cache purge ran after `--skip-cache-purge`.
	 *
	 * @var bool
	 */
	public bool $cache_purged = false;

	/**
	 * Constructor.
	 *
	 * @param Plan                 $plan    Plan.
	 * @param array<string, mixed> $body    Bundle body.
	 * @param array<string, mixed> $options Options.
	 * @param int                  $run     Run ID.
	 */
	public function __construct( Plan $plan, array $body, array $options, int $run ) {
		$this->plan    = $plan;
		$this->body    = $body;
		$this->options = $options;
		$this->run     = $run;
	}

	/**
	 * Writes everything, terms first.
	 */
	public function write(): void {
		$suspend = ! $this->dry() && ! empty( $this->options['skip-cache-purge'] );
		if ( $suspend ) {
			Cache::suspend();
		}
		try {
			$this->start();
			$this->terms();
			$this->posts( 0, count( $this->sources() ) );
			$this->finish();
		} finally {
			if ( $suspend ) {
				Cache::restore();
			}
		}
		if ( $suspend && array() === $this->report['errors'] ) {
			Cache::purge();
			$this->cache_purged = true;
		}
	}

	/**
	 * Before the first write of a request. WP-CLI has no user, and a user who may post unfiltered HTML saves
	 * markup as it is: content is written as TranslatePress stored it. Any other user's content goes through
	 * the same KSES filtering as that user's own save (TPI-30).
	 */
	public function start(): void {
		if ( function_exists( 'kses_remove_filters' ) && ( ! is_user_logged_in() || current_user_can( 'unfiltered_html' ) ) ) {
			kses_remove_filters();
		}
	}

	/**
	 * Every term translation (TPI-11). A term that is not on this site is skipped and listed (TPI-27).
	 */
	public function terms(): void {
		foreach ( (array) ( $this->body['terms'] ?? array() ) as $term ) {
			if ( ! is_array( $term ) ) {
				continue;
			}
			$live = get_term( (int) ( $term['id'] ?? 0 ) );
			if ( ! $live instanceof \WP_Term || ( $term['taxonomy'] ?? '' ) !== $live->taxonomy ) {
				$this->report['skipped'][] = sprintf(
					/* translators: 1: taxonomy, 2: term ID, 3: term slug. */
					__( '%1$s %2$d (%3$s): the term does not exist on this site.', 'companion-for-polylang' ),
					(string) ( $term['taxonomy'] ?? '' ),
					(int) ( $term['id'] ?? 0 ),
					(string) ( $term['slug'] ?? '' )
				);
				continue;
			}
			$source_slug = isset( $term['source_slug'] ) && is_string( $term['source_slug'] ) && '' !== $term['source_slug']
				? $term['source_slug']
				: $this->plan->source_term_slug( $live );
			if ( ! $this->dry() && $source_slug !== $live->slug ) {
				$source_updated = pll_update_term( (int) $live->term_id, array( 'slug' => $source_slug ) );
				if ( is_wp_error( $source_updated ) ) {
					$this->report['errors'][] = sprintf( '%s %d (%s): %s', $live->taxonomy, (int) $live->term_id, (string) $this->plan->polylang->default_language(), $source_updated->get_error_message() );
				} elseif ( is_array( $source_updated ) && isset( $source_updated['term_id'] ) ) {
					$live = get_term( (int) $source_updated['term_id'] );
				}
			}
			if ( ! $live instanceof \WP_Term ) {
				continue;
			}
			$meta = isset( $term['meta'] ) && is_array( $term['meta'] ) ? $term['meta'] : array();
			foreach ( (array) ( $term['translations'] ?? array() ) as $lang => $translation ) {
				$translation = (array) $translation;
				$overrides   = isset( $translation['meta'] ) && is_array( $translation['meta'] ) ? $translation['meta'] : array();
				$this->term( $live, (string) $lang, $translation, array_merge( $meta, $overrides ) );
			}
		}
	}

	/**
	 * The source posts of the body.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function sources(): array {
		return array_values( array_filter( (array) ( $this->body['posts'] ?? array() ), 'is_array' ) );
	}

	/**
	 * Post translations of `$count` sources from index `$from`.
	 *
	 * @param int $from  First source.
	 * @param int $count Number of sources.
	 * @return int The index of the next source.
	 */
	public function posts( int $from, int $count ): int {
		$sources = $this->sources();
		$end     = min( count( $sources ), max( 0, $from ) + max( 0, $count ) );
		for ( $i = max( 0, $from ); $i < $end; $i++ ) {
			$source = $this->check_source( $sources[ $i ] );
			if ( null === $source ) {
				continue;
			}
			foreach ( (array) ( $sources[ $i ]['translations'] ?? array() ) as $lang => $translation ) {
				$this->post( $source, $sources[ $i ], (string) $lang, (array) $translation );
			}
		}
		return $end;
	}

	/**
	 * After the last source: parents created after their children, the ID pass and site-wide data.
	 */
	public function finish(): void {
		if ( $this->dry() ) {
			return;
		}
		$this->parents();
		$this->map_ids();
		$this->site();
	}

	/**
	 * The live source of a bundled one, or null when it changed after the export (TPI-27).
	 *
	 * @param array<string, mixed> $bundled Bundled source.
	 */
	private function check_source( array $bundled ): ?\WP_Post {
		$id     = (int) ( $bundled['id'] ?? 0 );
		$type   = (string) ( $bundled['post_type'] ?? '' );
		$source = get_post( $id );
		if ( ! $source instanceof \WP_Post ) {
			/* translators: 1: post type, 2: post ID. */
			$this->report['skipped'][] = sprintf( __( '%1$s %2$d: the post does not exist on this site.', 'companion-for-polylang' ), $type, $id );
			return null;
		}
		if ( $type !== $source->post_type || (string) ( $bundled['post_name'] ?? '' ) !== $source->post_name ) {
			$this->report['skipped'][] = sprintf(
				/* translators: 1: post type, 2: post ID, 3: bundled post type and slug, 4: the site's. */
				__( '%1$s %2$d: the post type or slug changed after the export (bundle %3$s, this site %4$s).', 'companion-for-polylang' ),
				$type,
				$id,
				$type . '/' . (string) ( $bundled['post_name'] ?? '' ),
				$source->post_type . '/' . $source->post_name
			);
			return null;
		}
		if ( (string) ( $bundled['post_modified_gmt'] ?? '' ) !== $source->post_modified_gmt ) {
			$this->report['skipped'][] = sprintf(
				/* translators: 1: post type, 2: post ID, 3: bundled modification time, 4: the site's. */
				__( '%1$s %2$d: the post was modified after the export (bundle %3$s, this site %4$s, UTC).', 'companion-for-polylang' ),
				$type,
				$id,
				(string) ( $bundled['post_modified_gmt'] ?? '' ),
				$source->post_modified_gmt
			);
			return null;
		}
		return $source;
	}

	/**
	 * The ID of the next run.
	 */
	public static function next_run(): int {
		$runs = get_option( self::RUNS_OPTION, array() );
		$runs = is_array( $runs ) ? $runs : array();
		return array() === $runs ? 1 : max( array_map( 'intval', array_keys( $runs ) ) ) + 1;
	}

	/**
	 * Records a run: its time, counts and arguments.
	 *
	 * @param int                  $run    Run ID.
	 * @param int                  $time   Start time.
	 * @param array<string, mixed> $report Report.
	 * @param array<string, mixed> $args   Arguments.
	 */
	public static function record_run( int $run, int $time, array $report, array $args ): void {
		$runs         = get_option( self::RUNS_OPTION, array() );
		$runs         = is_array( $runs ) ? $runs : array();
		$runs[ $run ] = array(
			'id'     => $run,
			'time'   => $time,
			'counts' => array(
				'created'       => (int) ( $report['created'] ?? 0 ),
				'updated'       => (int) ( $report['updated'] ?? 0 ),
				'terms_created' => (int) ( $report['terms_created'] ?? 0 ),
				'terms_updated' => (int) ( $report['terms_updated'] ?? 0 ),
			),
			'args'   => $args,
		);
		update_option( self::RUNS_OPTION, $runs, false );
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
	 * @param \WP_Term             $term        Source.
	 * @param string               $lang        Language slug.
	 * @param array<string, mixed> $translation Name and slug.
	 * @param array<string, mixed> $meta        Term meta key => values.
	 */
	private function term( \WP_Term $term, string $lang, array $translation, array $meta = array() ): void {
		$term_id     = (int) $term->term_id;
		$name        = (string) ( $translation['name'] ?? $term->name );
		$slug        = (string) ( $translation['slug'] ?? $term->slug );
		$description = (string) ( $translation['description'] ?? $term->description );
		$parent      = $term->parent > 0 ? (int) $this->plan->polylang_term( $term->parent, $lang ) : 0;

		$existing = $this->plan->polylang_term( $term_id, $lang );
		if ( $this->dry() ) {
			null === $existing ? ++$this->report['terms_created'] : ++$this->report['terms_updated'];
			return;
		}
		if ( null !== $existing ) {
			$args = array(
				'name'        => $name,
				'description' => $description,
				'parent'      => $parent,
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
			$group          = function_exists( 'pll_get_term_translations' ) ? (array) pll_get_term_translations( $term_id ) : array();
			$group[ $lang ] = $existing;
			$group[ (string) $this->plan->polylang->default_language() ] = $term_id;
			pll_save_term_translations( array_map( 'intval', array_filter( $group ) ) );
			$this->term_meta( $existing, $meta );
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
				'slug'        => $slug,
				'description' => $description,
				'parent'      => $parent,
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
					'slug'        => sanitize_title( $slug ) . '-' . $lang . '-' . wp_generate_password( 6, false, false ),
					'description' => $description,
					'parent'      => $parent,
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
		$this->term_meta( $id, $meta );
		++$this->report['terms_created'];
	}

	/**
	 * Writes a term translation's custom fields from the source term, through the term meta API.
	 *
	 * @param int                  $id   Translation term ID.
	 * @param array<string, mixed> $meta Meta key => values.
	 */
	private function term_meta( int $id, array $meta ): void {
		if ( $id <= 0 ) {
			return;
		}
		foreach ( $meta as $key => $values ) {
			$key = (string) $key;
			if ( ! Bundle::copied( $key ) ) {
				continue;
			}
			delete_term_meta( $id, $key );
			foreach ( array_values( (array) $values ) as $value ) {
				add_term_meta( $id, $key, wp_slash( $value ) );
			}
		}
	}

	/**
	 * One post translation (TPI-04 to TPI-10, TPI-12, TPI-16, TPI-18).
	 *
	 * @param \WP_Post             $source      Source, as it is on this site.
	 * @param array<string, mixed> $bundled     Bundled source.
	 * @param string               $lang        Language slug.
	 * @param array<string, mixed> $translation What the translation gets.
	 */
	private function post( \WP_Post $source, array $bundled, string $lang, array $translation ): void {
		$source_id = (int) $source->ID;
		$existing  = $this->translated_post( $source_id, $lang );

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

		$this->count_misses( $source, $lang, (array) ( $translation['misses'] ?? array() ) );
		if ( $this->dry() ) {
			$existing > 0 ? ++$this->report['updated'] : ++$this->report['created'];
			return;
		}

		$source_parent = (int) ( $bundled['post_parent'] ?? 0 );
		$postarr       = array(
			'post_type'      => $source->post_type,
			'post_status'    => (string) ( $bundled['post_status'] ?? $source->post_status ),
			'post_author'    => (int) ( $bundled['post_author'] ?? $source->post_author ),
			'menu_order'     => (int) ( $bundled['menu_order'] ?? $source->menu_order ),
			'post_date'      => (string) ( $bundled['post_date'] ?? $source->post_date ),
			'post_date_gmt'  => (string) ( $bundled['post_date_gmt'] ?? $source->post_date_gmt ),
			'comment_status' => (string) ( $bundled['comment_status'] ?? $source->comment_status ),
			'ping_status'    => (string) ( $bundled['ping_status'] ?? $source->ping_status ),
			'post_password'  => (string) ( $bundled['post_password'] ?? $source->post_password ),
			'post_mime_type' => (string) ( $bundled['post_mime_type'] ?? $source->post_mime_type ),
			'post_parent'    => $source_parent > 0 ? $this->translated_post( $source_parent, $lang ) : 0,
			'post_title'     => (string) ( $translation['post_title'] ?? $source->post_title ),
			'post_content'   => (string) ( $translation['post_content'] ?? $source->post_content ),
			'post_excerpt'   => (string) ( $translation['post_excerpt'] ?? $source->post_excerpt ),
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

		$this->slug( $source, $id, (string) ( $translation['slug'] ?? $source->post_name ) );
		$this->terms_of( (array) ( $bundled['terms'] ?? array() ), $id, $lang );
		$this->meta( $id, (array) ( $translation['meta'] ?? array() ) );
		self::set_meta( $id, self::RUN_META, (string) $this->run );

		global $wpdb;
		// Last: every save above moved post_modified (TPI-04).
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->posts,
			array(
				'post_modified'     => (string) ( $bundled['post_modified'] ?? $source->post_modified ),
				'post_modified_gmt' => (string) ( $bundled['post_modified_gmt'] ?? $source->post_modified_gmt ),
			),
			array( 'ID' => $id )
		);
		clean_post_cache( $id );
	}

	/**
	 * Counts untranslated text per post and language (TPI-09) and keeps each miss for the miss file (TPI-35).
	 *
	 * @param \WP_Post     $source Source.
	 * @param string       $lang   Language slug.
	 * @param array<mixed> $misses Misses: path and text.
	 */
	private function count_misses( \WP_Post $source, string $lang, array $misses ): void {
		$names = array();
		$count = 0;
		foreach ( $misses as $miss ) {
			if ( ! is_array( $miss ) ) {
				continue;
			}
			++$count;
			$path                                 = (string) ( $miss['path'] ?? '' );
			$names[ explode( ':', $path, 2 )[0] ] = true;
			$this->missed[]                       = array(
				'source' => (int) $source->ID,
				'lang'   => $lang,
				'path'   => $path,
				'text'   => (string) ( $miss['text'] ?? '' ),
				'reason' => (string) ( $miss['reason'] ?? '' ),
			);
		}
		if ( array() !== $names ) {
			$this->report['misses'][] = sprintf( '%s %d (%s): %d (%s)', $source->post_type, $source->ID, $lang, $count, implode( ', ', array_keys( $names ) ) );
		}
	}

	/**
	 * The translation's slug: TranslatePress's, cut to the source's when over 200 bytes, made unique
	 * where it must be; an address that could not be kept is stored for the 301 (TPI-12, TPI-16).
	 *
	 * @param \WP_Post $source  Source.
	 * @param int      $id      Translation.
	 * @param string   $desired The slug TranslatePress gave it.
	 */
	private function slug( \WP_Post $source, int $id, string $desired ): void {
		global $wpdb;
		if ( $id <= 0 ) {
			return;
		}
		$legacy = '';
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
	 * @param array<string, mixed> $attached Taxonomy => source term IDs.
	 * @param int                  $id       Translation.
	 * @param string               $lang     Language slug.
	 */
	private function terms_of( array $attached, int $id, string $lang ): void {
		foreach ( $attached as $taxonomy => $terms ) {
			$taxonomy = (string) $taxonomy;
			if ( 'language' === $taxonomy || 'post_translations' === $taxonomy || ! taxonomy_exists( $taxonomy ) ) {
				continue;
			}
			$ids = array();
			foreach ( (array) $terms as $term_id ) {
				if ( $this->plan->polylang->is_translated_taxonomy( $taxonomy ) ) {
					$translated = $this->plan->polylang_term( (int) $term_id, $lang );
					if ( null !== $translated ) {
						$ids[] = $translated;
					}
				} elseif ( get_term( (int) $term_id, $taxonomy ) instanceof \WP_Term ) {
					$ids[] = (int) $term_id;
				}
			}
			wp_set_object_terms( $id, $ids, $taxonomy );
		}
	}

	/**
	 * Custom fields, as the body holds them: copied, with translated ACF values and literal SEO values
	 * (TPI-07, TPI-08). Values are written through `add_post_meta()`, so a string reads back as that string
	 * (TPI-28).
	 *
	 * @param int                  $id   Translation.
	 * @param array<string, mixed> $meta Meta key => values.
	 */
	private function meta( int $id, array $meta ): void {
		if ( $id <= 0 ) {
			return;
		}
		foreach ( $meta as $key => $values ) {
			$key = (string) $key;
			if ( ! Bundle::copied( $key ) ) {
				continue;
			}
			$values = array_values( (array) $values );
			if ( '_wp_page_template' === $key ) {
				self::set_meta( $id, $key, is_scalar( $values[0] ?? '' ) ? (string) ( $values[0] ?? '' ) : '' ); // wp_update_post() rejects templates WP-CLI can't see.
				continue;
			}
			delete_post_meta( $id, $key );
			foreach ( $values as $value ) {
				add_post_meta( $id, $key, wp_slash( $value ) );
			}
		}
	}

	/**
	 * The translations this run wrote, by source: [source ID, language, translation ID].
	 *
	 * @return list<array{0: int, 1: string, 2: int}>
	 */
	private function written(): array {
		$out = array();
		foreach ( $this->sources() as $source ) {
			$source_id = (int) ( $source['id'] ?? 0 );
			foreach ( array_keys( (array) ( $source['translations'] ?? array() ) ) as $lang ) {
				$id = $this->translated_post( $source_id, (string) $lang );
				if ( $id > 0 && (string) get_post_meta( $id, self::RUN_META, true ) === (string) $this->run ) {
					$out[] = array( $source_id, (string) $lang, $id );
				}
			}
		}
		return $out;
	}

	/**
	 * Second pass: parents written after their children (Edge cases), once every source is written.
	 */
	private function parents(): void {
		global $wpdb;
		$parents = array();
		foreach ( $this->sources() as $source ) {
			$parents[ (int) ( $source['id'] ?? 0 ) ] = (int) ( $source['post_parent'] ?? 0 );
		}
		foreach ( $this->written() as list( $source_id, $lang, $id ) ) {
			$parent = $parents[ $source_id ] ?? 0;
			$want   = $parent > 0 ? $this->translated_post( $parent, $lang ) : 0;
			if ( $want > 0 && (int) wp_get_post_parent_id( $id ) !== $want ) {
				$wpdb->update( $wpdb->posts, array( 'post_parent' => $want ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				clean_post_cache( $id );
			}
		}
	}

	/**
	 * Final pass, once every post and term of the run exists (TPI-34): with the ACF module on, each
	 * relational ACF value goes through `pll_translate_post_meta`; each `post_content` goes through
	 * `cfpll_duplicate_field` once, as DUP and BULK apply it. No read check applies, as for a copy made
	 * without a logged-in user (BLK-13), so who runs the import changes nothing.
	 */
	private function map_ids(): void {
		global $wpdb;
		$written = $this->written();
		if ( array() === $written ) {
			return;
		}
		$acf  = Options::is_module_enabled( 'acf' );
		$user = get_current_user_id();
		wp_set_current_user( 0 );
		try {
			foreach ( $written as list( $source_id, $lang, $id ) ) {
				if ( $acf ) {
					foreach ( array_keys( AcfFields::relational( $id ) ) as $key ) {
						$value = get_post_meta( $id, $key, true );
						/** This filter is documented in Polylang's modules/sync/sync-metas.php. */
						$mapped = apply_filters( 'pll_translate_post_meta', $value, $key, $lang, $source_id, $id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Polylang's filter (docs/polylang-api.md).
						if ( $mapped !== $value ) {
							update_post_meta( $id, $key, wp_slash( $mapped ) );
						}
					}
				}
				$content = (string) get_post_field( 'post_content', $id, 'raw' );
				/** This filter is documented in src/Modules/Dup/DupModule.php. */
				$mapped = apply_filters( 'cfpll_duplicate_field', $content, 'post_content', $source_id, $id, $lang );
				if ( is_string( $mapped ) && $mapped !== $content ) {
					$wpdb->update( $wpdb->posts, array( 'post_content' => $mapped ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					clean_post_cache( $id );
				}
			}
		} finally {
			wp_set_current_user( $user );
		}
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
		return $post_id > 0 ? (int) $this->plan->polylang_post( $post_id, $lang ) : 0;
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
		$pagination = array_map( 'strval', (array) ( $this->body['pagination'] ?? array() ) );
		if ( array() !== $pagination ) {
			update_option( self::PAGINATION_OPTION, $pagination, true );
		}
		$new_bases = (array) ( $this->body['bases'] ?? array() );
		if ( ! $this->plan->slug_module || array() === $new_bases ) {
			return;
		}
		$stored = Options::raw();
		$slug   = isset( $stored['slug'] ) && is_array( $stored['slug'] ) ? $stored['slug'] : array();
		$bases  = isset( $slug['bases'] ) && is_array( $slug['bases'] ) ? $slug['bases'] : array();
		$before = $bases;
		foreach ( $new_bases as $key => $per_lang ) {
			$bases[ $key ] = array_merge( isset( $bases[ $key ] ) && is_array( $bases[ $key ] ) ? $bases[ $key ] : array(), array_map( 'strval', (array) $per_lang ) );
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
