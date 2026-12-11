<?php
/**
 * Creates one draft translation of a post (docs/specs/bulk.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Bulk;

use CompanionForPolylang\Modules\Dup\ContentTranslator;
use CompanionForPolylang\Polylang\Adapter;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Inserts the post through Polylang, fills it like DUP does, and links it into the group last, so
 * Polylang's save sync never sees a half-built member of the group.
 */
final class TranslationBuilder {

	/**
	 * Polylang adapter.
	 *
	 * @var Adapter
	 */
	private Adapter $polylang;

	/**
	 * Whether to copy content and excerpt (the `copy_content` setting).
	 *
	 * @var bool
	 */
	private bool $copy_content;

	/**
	 * Constructor.
	 *
	 * @param Adapter $polylang     Polylang adapter.
	 * @param bool    $copy_content Whether to copy content and excerpt.
	 */
	public function __construct( Adapter $polylang, bool $copy_content ) {
		$this->polylang     = $polylang;
		$this->copy_content = $copy_content;
	}

	/**
	 * Creates the translation of a source post in a language.
	 *
	 * Steps (BULK-02, BULK-16, BULK-17): an auto-draft placeholder gives the filters a real target ID;
	 * the fields pass through `cfpll_duplicate_field`; the post is deleted when all three end up empty,
	 * otherwise updated to a draft; only then is it linked into the group, given Polylang's copy of terms
	 * and metas, and announced with `cfpll_after_bulk_translation`.
	 *
	 * @param WP_Post $source Source post.
	 * @param string  $lang   Target language slug.
	 * @return int New post ID, or 0 when nothing was created.
	 */
	public function create( WP_Post $source, string $lang ): int {
		$target = $this->polylang->insert_post(
			array(
				'post_type'   => $source->post_type,
				'post_status' => 'auto-draft',
				'post_title'  => 'Auto Draft',
			),
			$lang
		);
		if ( $target <= 0 ) {
			return 0;
		}

		$fields = $this->fields( $source, $target, $lang );
		if ( '' === $fields['post_title'] && '' === $fields['post_content'] && '' === $fields['post_excerpt'] ) {
			wp_delete_post( $target, true );
			return 0;
		}

		$args = array_merge(
			array(
				'ID'          => $target,
				'post_status' => 'draft',
			),
			$fields,
			$this->synced_fields( $source, $lang )
		);

		$updated = wp_update_post( wp_slash( $args ), true );
		if ( is_wp_error( $updated ) || 0 === $updated ) {
			wp_delete_post( $target, true );
			return 0;
		}

		$this->polylang->link_translation( $source->ID, $target, $lang );
		$this->polylang->copy_to_translation( $source->ID, $target, $lang );

		/**
		 * Fires once for each translation the bulk action created, after the post, its language, its
		 * translation group and Polylang's copy of terms and metas exist. AI add-ons use it to translate the draft.
		 *
		 * @param int    $source_id Source post ID.
		 * @param int    $target_id New translation ID.
		 * @param string $lang      Target language slug.
		 */
		do_action( 'cfpll_after_bulk_translation', $source->ID, $target, $lang );

		return $target;
	}

	/**
	 * Title, content and excerpt of the new post, each through `cfpll_duplicate_field` as DUP does.
	 *
	 * @param WP_Post $source Source post.
	 * @param int     $target New post ID (the placeholder).
	 * @param string  $lang   Target language slug.
	 * @return array{post_title: string, post_content: string, post_excerpt: string}
	 */
	private function fields( WP_Post $source, int $target, string $lang ): array {
		$values = array(
			'post_title'   => (string) $source->post_title,
			'post_content' => '',
			'post_excerpt' => '',
		);
		if ( $this->copy_content ) {
			$values['post_content'] = ( new ContentTranslator( $lang ) )->translate( (string) $source->post_content );
			$values['post_excerpt'] = (string) $source->post_excerpt;
		}

		foreach ( $values as $field => $value ) {
			if ( '' === $value ) {
				continue;
			}
			/** This filter is documented in src/Modules/Dup/DupModule.php. */
			$filtered = apply_filters( 'cfpll_duplicate_field', $value, $field, $source->ID, $target, $lang );
			if ( is_string( $filtered ) ) {
				$values[ $field ] = $filtered;
			}
		}

		return $values;
	}

	/**
	 * The post fields Polylang's save sync would write onto the whole group, for each sync option that is on (BULK-17).
	 * Giving the draft the source's values keeps a later save of the draft from changing the source.
	 *
	 * @param WP_Post $source Source post.
	 * @param string  $lang   Target language slug.
	 * @return array<string, mixed>
	 */
	private function synced_fields( WP_Post $source, string $lang ): array {
		$sync   = $this->polylang->polylang_sync_keys();
		$fields = array();

		foreach ( array( 'comment_status', 'ping_status', 'menu_order' ) as $key ) {
			if ( in_array( $key, $sync, true ) ) {
				$fields[ $key ] = $source->$key;
			}
		}
		if ( in_array( 'post_date', $sync, true ) ) {
			$fields['post_date']     = $source->post_date;
			$fields['post_date_gmt'] = $source->post_date_gmt;
			$fields['edit_date']     = true; // Otherwise WordPress gives a draft with a zero GMT date the current time.
		}
		if ( in_array( 'post_parent', $sync, true ) && $source->post_parent > 0 ) {
			$fields['post_parent'] = $this->parent_translation( $source, $lang );
		}

		return $fields;
	}

	/**
	 * The translation of the source's parent in a language, or 0.
	 *
	 * @param WP_Post $source Source post.
	 * @param string  $lang   Target language slug.
	 */
	public function parent_translation( WP_Post $source, string $lang ): int {
		return $source->post_parent > 0 ? ( $this->polylang->post_translations( (int) $source->post_parent )[ $lang ] ?? 0 ) : 0;
	}
}
