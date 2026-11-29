<?php
/**
 * Media list bulk action to create missing translations.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Media;

use CompanionForPolylang\Polylang\Adapter;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the "Create missing translations" bulk action to the Media list and shows its result notice (MEDIA-08, MEDIA-09).
 */
final class MediaBulkAction {

	/**
	 * Bulk action key on `upload.php`.
	 */
	public const ACTION = 'cfpll_create_media_translations';

	/**
	 * Query arg carrying the created translations count on redirect.
	 */
	public const QUERY_ARG = 'cfpll_media_created';

	/**
	 * Polylang adapter.
	 *
	 * @var Adapter
	 */
	private Adapter $polylang;

	/**
	 * Translation creator.
	 *
	 * @var TranslationCreator
	 */
	private TranslationCreator $creator;

	/**
	 * Constructor.
	 *
	 * @param Adapter            $polylang Polylang adapter.
	 * @param TranslationCreator $creator  Translation creator.
	 */
	public function __construct( Adapter $polylang, TranslationCreator $creator ) {
		$this->polylang = $polylang;
		$this->creator  = $creator;
	}

	/**
	 * Registers bulk action and notice hooks.
	 */
	public function register(): void {
		add_filter( 'bulk_actions-upload', array( $this, 'register_action' ) );
		add_filter( 'handle_bulk_actions-upload', array( $this, 'handle_action' ), 10, 3 );
		add_filter( 'removable_query_args', array( $this, 'removable_query_args' ) );
		add_action( 'admin_notices', array( $this, 'admin_notices' ) );
	}

	/**
	 * Adds the bulk action to the Media list dropdown when media translation is enabled.
	 *
	 * @param mixed $actions Existing bulk actions.
	 * @return mixed
	 */
	public function register_action( $actions ) {
		if ( ! is_array( $actions ) || ! $this->polylang->media_support() ) {
			return $actions;
		}

		$actions[ self::ACTION ] = __( 'Create missing translations', 'companion-for-polylang' );
		return $actions;
	}

	/**
	 * Creates missing translations for the selected attachments.
	 *
	 * @param mixed $redirect_to Redirect URL.
	 * @param mixed $action      Bulk action name.
	 * @param mixed $post_ids    Selected post IDs.
	 * @return mixed
	 */
	public function handle_action( $redirect_to, $action = '', $post_ids = array() ) {
		if ( self::ACTION !== $action || ! is_string( $redirect_to ) || ! $this->polylang->media_support() ) {
			return $redirect_to;
		}

		check_admin_referer( 'bulk-media' );

		if ( ! current_user_can( 'upload_files' ) ) {
			return $redirect_to;
		}

		$created = 0;
		$ids     = array_unique( array_map( 'intval', array_filter( (array) $post_ids, 'is_numeric' ) ) );
		foreach ( $ids as $post_id ) {
			if ( $post_id <= 0 ) {
				continue;
			}
			$post = get_post( $post_id );
			if ( ! $post instanceof WP_Post || 'attachment' !== $post->post_type || 'trash' === $post->post_status ) {
				continue;
			}
			if ( ! current_user_can( 'edit_post', $post_id ) ) {
				continue;
			}
			$created += $this->creator->create_missing( $post_id );
		}

		return add_query_arg(
			self::QUERY_ARG,
			$created,
			remove_query_arg( self::QUERY_ARG, $redirect_to )
		);
	}

	/**
	 * Registers the query arg as removable by WordPress after the notice renders.
	 *
	 * @param mixed $args Removable query args.
	 * @return mixed
	 */
	public function removable_query_args( $args ) {
		if ( ! is_array( $args ) ) {
			return $args;
		}
		$args[] = self::QUERY_ARG;
		return $args;
	}

	/**
	 * Prints the result notice after the bulk action redirects back to the Media list.
	 */
	public function admin_notices(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen instanceof \WP_Screen || 'upload' !== $screen->id ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- display-only count from redirect query arg; checked for scalar and sanitized with absint().
		$raw = isset( $_GET[ self::QUERY_ARG ] ) ? wp_unslash( $_GET[ self::QUERY_ARG ] ) : null;
		if ( ! is_scalar( $raw ) ) {
			return;
		}

		$count = absint( $raw );
		if ( 0 === $count ) {
			$message = __( 'No media translations were missing.', 'companion-for-polylang' );
		} else {
			$message = sprintf(
				/* translators: %d: number of media translations created. */
				_n( '%d media translation created.', '%d media translations created.', $count, 'companion-for-polylang' ),
				$count
			);
		}

		printf(
			'<div class="notice %s is-dismissible"><p>%s</p></div>',
			esc_attr( 0 === $count ? 'notice-info' : 'notice-success' ),
			esc_html( $message )
		);
	}
}
