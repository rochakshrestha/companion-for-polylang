<?php
/**
 * The "Create missing translations" bulk action of a post list (docs/specs/bulk.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Bulk;

use CompanionForPolylang\Polylang\Adapter;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the action for one post type, runs it and prints its result notice.
 */
final class BulkAction {

	/**
	 * Bulk action key on `edit.php`.
	 */
	public const ACTION = 'cfpll_create_translations';

	/**
	 * Query arg carrying the number of created translations.
	 */
	public const CREATED_ARG = 'cfpll_bulk_created';

	/**
	 * Query arg carrying the number of skipped posts.
	 */
	public const SKIPPED_ARG = 'cfpll_bulk_skipped';

	/**
	 * Posts handled by one action; the rest count as skipped (BULK-15).
	 */
	public const LIMIT = 100;

	/**
	 * Polylang adapter.
	 *
	 * @var Adapter
	 */
	private Adapter $polylang;

	/**
	 * Translation builder.
	 *
	 * @var TranslationBuilder
	 */
	private TranslationBuilder $builder;

	/**
	 * Constructor.
	 *
	 * @param Adapter            $polylang Polylang adapter.
	 * @param TranslationBuilder $builder  Translation builder.
	 */
	public function __construct( Adapter $polylang, TranslationBuilder $builder ) {
		$this->polylang = $polylang;
		$this->builder  = $builder;
	}

	/**
	 * Whether the current user may use the action on a post type: Polylang translates it and the user can create posts of it.
	 *
	 * @param string $post_type Post type.
	 */
	private function allowed( string $post_type ): bool {
		$object = get_post_type_object( $post_type );
		return null !== $object && $this->polylang->is_translated_post_type( $post_type ) && current_user_can( $object->cap->create_posts );
	}

	/**
	 * Adds the action to the dropdown of a post type (BULK-01).
	 *
	 * @param mixed  $actions   Existing bulk actions.
	 * @param string $post_type Post type of the list.
	 * @return mixed
	 */
	public function register_action( $actions, string $post_type ) {
		if ( ! is_array( $actions ) || ! $this->allowed( $post_type ) ) {
			return $actions;
		}
		$actions[ self::ACTION ] = __( 'Create missing translations', 'companion-for-polylang' );
		return $actions;
	}

	/**
	 * Runs the action for the selected posts (BULK-02 to BULK-10, BULK-15).
	 *
	 * @param mixed  $redirect_to Redirect URL.
	 * @param mixed  $action      Bulk action name.
	 * @param mixed  $post_ids    Selected post IDs.
	 * @param string $post_type   Post type of the list.
	 * @return mixed
	 */
	public function handle_action( $redirect_to, $action, $post_ids, string $post_type ) {
		if ( self::ACTION !== $action || ! is_string( $redirect_to ) ) {
			return $redirect_to;
		}

		check_admin_referer( 'bulk-posts' );

		if ( ! $this->allowed( $post_type ) ) {
			return $redirect_to;
		}

		$ids     = array_values( array_unique( array_map( 'intval', array_filter( (array) $post_ids, 'is_numeric' ) ) ) );
		$skipped = max( 0, count( $ids ) - self::LIMIT );
		$created = 0;

		foreach ( array_slice( $ids, 0, self::LIMIT ) as $post_id ) {
			$result = $this->translate( $post_id, $post_type );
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
				self::CREATED_ARG => $created,
				self::SKIPPED_ARG => $skipped,
			),
			remove_query_arg( array( self::CREATED_ARG, self::SKIPPED_ARG ), $redirect_to )
		);
	}

	/**
	 * Creates the missing translations of one selected post.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $post_type Post type of the list.
	 * @return array{created: int, failed: bool}|null Null when the post is skipped as a whole.
	 */
	private function translate( int $post_id, string $post_type ): ?array {
		$post = $post_id > 0 ? get_post( $post_id ) : null;
		if (
			! $post instanceof WP_Post
			|| $post->post_type !== $post_type
			|| in_array( $post->post_status, array( 'trash', 'auto-draft' ), true )
			|| ! current_user_can( 'read_post', $post->ID )
			// read_post ignores the post password, so a protected source needs edit_post (as DUP).
			|| ( '' !== $post->post_password && ! current_user_can( 'edit_post', $post->ID ) )
		) {
			return null;
		}

		$lang = $this->polylang->post_language( $post->ID );
		if ( null === $lang ) {
			return null;
		}

		$existing = $this->polylang->post_translations( $post->ID );
		$sync     = $this->polylang->polylang_sync_keys();
		$created  = 0;
		$failed   = false;

		foreach ( $this->polylang->language_slugs() as $target_lang ) {
			if ( $target_lang === $lang || isset( $existing[ $target_lang ] ) ) {
				continue;
			}
			if (
				! $this->polylang->can_translate( $target_lang )
				// A draft without its parent's translation would write parent 0 onto the source when saved (BULK-17).
				|| ( in_array( 'post_parent', $sync, true ) && $post->post_parent > 0 && 0 === $this->builder->parent_translation( $post, $target_lang ) )
			) {
				$failed = true;
				continue;
			}
			if ( $this->builder->create( $post, $target_lang ) > 0 ) {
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
	 * Registers the argument as removable once the notice has been shown.
	 *
	 * @param mixed $args Removable query args.
	 * @return mixed
	 */
	public function removable_query_args( $args ) {
		if ( ! is_array( $args ) ) {
			return $args;
		}
		$args[] = self::CREATED_ARG;
		$args[] = self::SKIPPED_ARG;
		return $args;
	}

	/**
	 * Prints the result notice on the post list.
	 */
	public function admin_notices(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen instanceof \WP_Screen || ! in_array( $screen->base, array( 'edit', 'edit-tags' ), true ) ) {
			return;
		}
		$is_terms = 'edit-tags' === $screen->base;
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only counts from the redirect, read with absint().
		$created = isset( $_GET[ self::CREATED_ARG ] ) && is_scalar( $_GET[ self::CREATED_ARG ] ) ? absint( wp_unslash( $_GET[ self::CREATED_ARG ] ) ) : null;
		$skipped = isset( $_GET[ self::SKIPPED_ARG ] ) && is_scalar( $_GET[ self::SKIPPED_ARG ] ) ? absint( wp_unslash( $_GET[ self::SKIPPED_ARG ] ) ) : 0;
		// phpcs:enable
		if ( null === $created ) {
			return;
		}

		if ( 0 === $created ) {
			$message = __( 'No translations were missing.', 'companion-for-polylang' );
		} else {
			$message = sprintf(
				/* translators: %d: number of translations created. */
				_n( '%d translation created.', '%d translations created.', $created, 'companion-for-polylang' ),
				$created
			);
		}
		if ( $skipped > 0 ) {
			if ( $is_terms ) {
				$message .= ' ' . sprintf(
					/* translators: %d: number of terms skipped. */
					_n( '%d term was skipped.', '%d terms were skipped.', $skipped, 'companion-for-polylang' ),
					$skipped
				);
			} else {
				$message .= ' ' . sprintf(
					/* translators: %d: number of posts skipped. */
					_n( '%d post was skipped.', '%d posts were skipped.', $skipped, 'companion-for-polylang' ),
					$skipped
				);
			}
		}

		printf(
			'<div class="notice %s is-dismissible"><p>%s</p></div>',
			esc_attr( $skipped > 0 ? 'notice-warning' : ( 0 === $created ? 'notice-info' : 'notice-success' ) ),
			esc_html( $message )
		);
	}
}
