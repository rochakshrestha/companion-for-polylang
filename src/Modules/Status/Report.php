<?php
/**
 * Reads the translation groups of a post type (docs/specs/status.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Status;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the groups that miss a language. Read-only: public `pll_*` functions and `WP_Query` only.
 */
final class Report {

	public const LIMIT = 5000;
	public const BATCH = 200;

	/**
	 * Statuses that count (STATUS definitions).
	 *
	 * @var string[]
	 */
	public const STATUSES = array( 'publish', 'future', 'draft', 'pending', 'private' );

	/**
	 * Translated post types the current user may see: `edit_others_posts` of the type.
	 *
	 * @return array<string, \WP_Post_Type> Keyed by name.
	 */
	public function types(): array {
		$out = array();
		foreach ( get_post_types( array(), 'objects' ) as $name => $type ) {
			// Media has its own list (MEDIA); attachments have no counted status anyway.
			if ( 'attachment' !== $name && pll_is_translated_post_type( $name ) && current_user_can( $type->cap->edit_others_posts ) ) {
				$out[ $name ] = $type;
			}
		}
		return $out;
	}

	/**
	 * The posts read per type.
	 *
	 * @param string $type Post type.
	 */
	public function limit( string $type ): int {
		$limit = apply_filters( 'cfpll_status_limit', self::LIMIT, $type );
		return is_int( $limit ) && $limit > 0 ? $limit : self::LIMIT;
	}

	/**
	 * Groups of a type and the sources of those that miss each language.
	 *
	 * @param string   $type  Post type.
	 * @param string[] $langs Language slugs.
	 * @param string   $default_lang Default language slug.
	 * @return array{groups: int, missing: array<string, int[]>, read: int, total: int}
	 *         `missing[lang]` holds source post IDs, newest-modified first.
	 */
	public function scan( string $type, array $langs, string $default_lang ): array {
		$limit   = $this->limit( $type );
		$read    = 0;
		$groups  = array();
		$by_lang = array_fill_keys( $langs, array() );

		while ( $read < $limit ) {
			$query = new \WP_Query(
				array(
					'post_type'              => $type,
					'post_status'            => self::STATUSES,
					'lang'                   => '',
					'orderby'                => 'ID',
					'order'                  => 'ASC',
					'posts_per_page'         => min( self::BATCH, $limit - $read ),
					'offset'                 => $read,
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'ignore_sticky_posts'    => true,
				)
			);
			$posts = (array) $query->posts;
			if ( array() === $posts ) {
				break;
			}
			$read   += count( $posts );
			$members = array();
			$batch   = array();
			foreach ( $posts as $post ) {
				if ( ! $post instanceof \WP_Post || false === pll_get_post_language( $post->ID ) ) {
					continue;
				}
				$translations = array_map( 'intval', pll_get_post_translations( $post->ID ) );
				$key          = (int) min( array_merge( array( $post->ID ), array_values( $translations ) ) );
				if ( isset( $groups[ $key ] ) || isset( $batch[ $key ] ) ) {
					continue;
				}
				$batch[ $key ] = $translations;
				$members       = array_merge( $members, array_values( $translations ) );
			}

			// One query primes the posts (and their terms) of every member of this batch.
			$alive = array();
			if ( array() !== $members ) {
				$found = new \WP_Query(
					array(
						'post_type'              => $type,
						'post_status'            => self::STATUSES,
						'post__in'               => array_values( array_unique( $members ) ),
						'lang'                   => '',
						'posts_per_page'         => -1,
						'no_found_rows'          => true,
						'update_post_meta_cache' => false,
					)
				);
				foreach ( (array) $found->posts as $post ) {
					if ( $post instanceof \WP_Post ) {
						$alive[ $post->ID ] = $post;
					}
				}
			}
			foreach ( $batch as $key => $translations ) {
				$present = array();
				foreach ( $translations as $lang => $id ) {
					if ( isset( $alive[ $id ] ) && in_array( $lang, $langs, true ) ) {
						$present[ $lang ] = $id;
					}
				}
				if ( array() === $present ) {
					continue;
				}
				$source         = $present[ $default_lang ] ?? min( $present );
				$groups[ $key ] = true;
				foreach ( $langs as $lang ) {
					if ( ! isset( $present[ $lang ] ) ) {
						$by_lang[ $lang ][] = $source;
					}
				}
			}
		}

		foreach ( $by_lang as $lang => $ids ) {
			usort(
				$ids,
				static function ( int $a, int $b ): int {
					$date = strcmp( (string) get_post_field( 'post_modified', $b ), (string) get_post_field( 'post_modified', $a ) );
					return 0 !== $date ? $date : $b <=> $a;
				}
			);
			$by_lang[ $lang ] = $ids;
		}

		return array(
			'groups'  => count( $groups ),
			'missing' => $by_lang,
			'read'    => $read,
			'total'   => $read >= $limit ? $this->count( $type ) : $read,
		);
	}

	/**
	 * Number of counted posts of a type, without reading them.
	 *
	 * @param string $type Post type.
	 */
	private function count( string $type ): int {
		$query = new \WP_Query(
			array(
				'post_type'      => $type,
				'post_status'    => self::STATUSES,
				'lang'           => '',
				'fields'         => 'ids',
				'posts_per_page' => 1,
			)
		);
		return (int) $query->found_posts;
	}
}
