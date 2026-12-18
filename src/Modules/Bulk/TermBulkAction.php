<?php
/**
 * The "Create missing translations" bulk action of a term list (docs/specs/bulk-terms.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Bulk;

use CompanionForPolylang\Polylang\Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the action for one taxonomy, runs it and creates linked terms.
 */
final class TermBulkAction {

	/**
	 * Bulk action key on term lists.
	 */
	public const ACTION = BulkAction::ACTION;

	/**
	 * Polylang adapter.
	 *
	 * @var Adapter
	 */
	private Adapter $polylang;

	/**
	 * Whether to copy the description too (the `copy_content` setting).
	 *
	 * @var bool
	 */
	private bool $copy_content;

	/**
	 * Constructor.
	 *
	 * @param Adapter $polylang     Polylang adapter.
	 * @param bool    $copy_content Whether to copy descriptions.
	 */
	public function __construct( Adapter $polylang, bool $copy_content ) {
		$this->polylang     = $polylang;
		$this->copy_content = $copy_content;
	}

	/**
	 * Whether the current user may use the action on a taxonomy.
	 *
	 * @param string $taxonomy Taxonomy.
	 */
	private function allowed( string $taxonomy ): bool {
		$object = get_taxonomy( $taxonomy );
		return $object instanceof \WP_Taxonomy && $this->polylang->is_translated_taxonomy( $taxonomy ) && current_user_can( $object->cap->manage_terms );
	}

	/**
	 * Adds the action to the dropdown of a taxonomy term list (BULK-18).
	 *
	 * @param mixed  $actions  Existing bulk actions.
	 * @param string $taxonomy Taxonomy.
	 * @return mixed
	 */
	public function register_action( $actions, string $taxonomy ) {
		if ( ! is_array( $actions ) || ! $this->allowed( $taxonomy ) ) {
			return $actions;
		}
		$actions[ self::ACTION ] = __( 'Create missing translations', 'companion-for-polylang' );
		return $actions;
	}

	/**
	 * Runs the action for the selected terms.
	 *
	 * @param mixed  $redirect_to Redirect URL.
	 * @param mixed  $action      Bulk action name.
	 * @param mixed  $term_ids    Selected term IDs.
	 * @param string $taxonomy    Taxonomy of the list.
	 * @return mixed
	 */
	public function handle_action( $redirect_to, $action, $term_ids, string $taxonomy ) {
		if ( self::ACTION !== $action || ! is_string( $redirect_to ) ) {
			return $redirect_to;
		}

		check_admin_referer( 'bulk-tags' );

		if ( ! $this->allowed( $taxonomy ) ) {
			return $redirect_to;
		}

		$ids     = array_values( array_unique( array_map( 'intval', array_filter( (array) $term_ids, 'is_numeric' ) ) ) );
		$skipped = max( 0, count( $ids ) - BulkAction::LIMIT );
		$created = 0;
		$ids     = array_slice( $ids, 0, BulkAction::LIMIT );

		// Process parents before children within the selected set, keeping the original order otherwise.
		$order = array_flip( $ids );
		usort(
			$ids,
			function ( int $a, int $b ) use ( $taxonomy, $order ): int {
				$depth = count( get_ancestors( $a, $taxonomy, 'taxonomy' ) ) <=> count( get_ancestors( $b, $taxonomy, 'taxonomy' ) );
				return 0 !== $depth ? $depth : $order[ $a ] <=> $order[ $b ];
			}
		);

		foreach ( $ids as $term_id ) {
			$result = $this->translate( $term_id, $taxonomy );
			if ( null === $result ) {
				++$skipped;
				continue;
			}
			$created += $result['created'];
			if ( $result['failed'] ) {
				++$skipped;
			}
		}

		return add_query_arg(
			array(
				BulkAction::CREATED_ARG => $created,
				BulkAction::SKIPPED_ARG => $skipped,
			),
			remove_query_arg( array( BulkAction::CREATED_ARG, BulkAction::SKIPPED_ARG ), $redirect_to )
		);
	}

	/**
	 * Creates the missing translations of one selected term.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy.
	 * @return array{created: int, failed: bool}|null Null when the term is skipped as a whole.
	 */
	private function translate( int $term_id, string $taxonomy ): ?array {
		$term = $term_id > 0 ? get_term( $term_id, $taxonomy ) : null;
		if ( ! $term instanceof \WP_Term || $term->taxonomy !== $taxonomy ) {
			return null;
		}

		$lang = $this->polylang->term_language( $term->term_id );
		if ( null === $lang ) {
			return null;
		}

		$existing = $this->polylang->term_translations( $term->term_id );
		$created  = 0;
		$failed   = false;

		foreach ( $this->polylang->language_slugs() as $target_lang ) {
			if ( $target_lang === $lang ) {
				continue;
			}
			if ( isset( $existing[ $target_lang ] ) && get_term( (int) $existing[ $target_lang ], $taxonomy ) instanceof \WP_Term ) {
				continue;
			}
			if ( ! $this->polylang->can_translate( $target_lang ) ) {
				$failed = true;
				continue;
			}
			$parent = 0;
			if ( $term->parent > 0 ) {
				$parent_group = $this->polylang->term_translations( (int) $term->parent );
				$parent       = (int) ( $parent_group[ $target_lang ] ?? 0 );
				if ( $parent <= 0 || ! get_term( $parent, $taxonomy ) instanceof \WP_Term ) {
					$failed = true;
					continue;
				}
			}
			if ( $this->create( $term, $target_lang, $parent ) > 0 ) {
				++$created;
			} else {
				$failed = true;
			}
		}

		return array(
			'created' => $created,
			'failed'  => $failed,
		);
	}

	/**
	 * Creates one term translation, links it and fires the add-on hook.
	 *
	 * @param \WP_Term $source Source term.
	 * @param string   $lang   Target language slug.
	 * @param int      $parent_id Translated parent term ID, or 0.
	 */
	private function create( \WP_Term $source, string $lang, int $parent_id ): int {
		$args = array(
			'slug'        => $source->slug,
			'parent'      => $parent_id,
			'description' => $this->copy_content ? (string) $source->description : '',
		);
		$new  = $this->polylang->insert_term( (string) $source->name, $source->taxonomy, $lang, $args );
		if ( is_wp_error( $new ) && 'term_exists' === $new->get_error_code() ) {
			// The source has the same name; insert with a temporary slug and then give it the source slug.
			$temp = sanitize_title( $source->slug ) . '-' . $lang . '-' . wp_generate_password( 6, false, false );
			$new  = $this->polylang->insert_term( (string) $source->name, $source->taxonomy, $lang, array_merge( $args, array( 'slug' => $temp ) ) );
			if ( is_array( $new ) && ! empty( $new['term_id'] ) ) {
				$renamed = $this->polylang->update_term( (int) $new['term_id'], array( 'slug' => $source->slug ) );
				if ( is_wp_error( $renamed ) ) {
					$this->polylang->update_term( (int) $new['term_id'], array( 'slug' => sanitize_title( $source->slug ) . '-' . $lang ) );
				}
			}
		}
		if ( ! is_array( $new ) || empty( $new['term_id'] ) ) {
			return 0;
		}

		$target = (int) $new['term_id'];
		$this->polylang->link_term_translation( $source->term_id, $target, $lang );

		/**
		 * Fires once for each term translation the bulk action created.
		 *
		 * @param int    $source_id Source term ID.
		 * @param int    $target_id New term ID.
		 * @param string $lang      Target language slug.
		 */
		do_action( 'cfpll_after_bulk_term_translation', $source->term_id, $target, $lang );

		return $target;
	}
}
