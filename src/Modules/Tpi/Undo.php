<?php
/**
 * Removes what imports created (TPI-19).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Tpi;

use CompanionForPolylang\Polylang\Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * Deletes every post and term with `_cfpll_tpi_run` and removes it from its translation group. The
 * sources, translations that existed before and TranslatePress's data stay as they are. Used by
 * `wp cfpll tp-import undo` and the bundle screen's "Undo" (TPI-29).
 */
final class Undo {

	/**
	 * Deletes, or with `$dry` only counts, what imports created.
	 *
	 * @param Adapter $polylang Polylang.
	 * @param bool    $dry      Count only.
	 * @return array{posts: int, terms: int}
	 */
	public static function run( Adapter $polylang, bool $dry ): array {
		$default = $polylang->default_language();

		$posts     = get_posts(
			array(
				'post_type'      => 'any',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_key'       => Writer::RUN_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'lang'           => '',
			)
		);
		$deleted   = 0;
		$survivors = array(
			'post' => array(),
			'term' => array(),
		);
		foreach ( $posts as $id ) {
			if ( $polylang->post_language( (int) $id ) === $default ) {
				continue; // Imports never create default-language posts.
			}
			if ( ! $dry ) {
				$survivors['post'] += array_flip( $polylang->post_translations( (int) $id ) );
				wp_delete_post( (int) $id, true );
			}
			++$deleted;
		}

		$terms         = get_terms(
			array(
				'taxonomy'   => array_values( get_taxonomies() ),
				'hide_empty' => false,
				'meta_key'   => Writer::RUN_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'lang'       => '',
			)
		);
		$terms_deleted = 0;
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( ! $term instanceof \WP_Term || $polylang->term_language( $term->term_id ) === $default ) {
				continue;
			}
			if ( ! $dry ) {
				$survivors['term'] += array_flip( array_map( 'intval', function_exists( 'pll_get_term_translations' ) ? (array) pll_get_term_translations( $term->term_id ) : array() ) );
				if ( '' !== $term->taxonomy ) {
					wp_delete_term( $term->term_id, $term->taxonomy );
				}
			}
			++$terms_deleted;
		}
		// Polylang leaves the source alone in its translation group; take it out, as before the import.
		foreach ( $survivors as $type => $ids ) {
			foreach ( array_keys( $ids ) as $id ) {
				$exists = 'term' === $type ? get_term( (int) $id ) instanceof \WP_Term : get_post( (int) $id ) instanceof \WP_Post;
				if ( $exists ) {
					$polylang->leave_lone_group( $type, (int) $id );
				}
			}
		}
		return array(
			'posts' => $deleted,
			'terms' => $terms_deleted,
		);
	}
}
