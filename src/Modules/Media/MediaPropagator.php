<?php
/**
 * Propagates edits of title, alt text, caption and description across media translations.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Media;

use CompanionForPolylang\Polylang\Adapter;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Listens to attachment updates and `_wp_attachment_image_alt` writes and copies each changed
 * field to peer translations that still hold the exact previous value (MEDIA-02 to MEDIA-04).
 */
final class MediaPropagator {

	/**
	 * Meta key for attachment alt text.
	 */
	private const ALT_META_KEY = '_wp_attachment_image_alt';

	/**
	 * Post columns propagated across media translations.
	 *
	 * @var string[]
	 */
	private const POST_COLUMNS = array(
		'post_title',
		'post_excerpt',
		'post_content',
	);

	/**
	 * Polylang adapter.
	 *
	 * @var Adapter
	 */
	private Adapter $polylang;

	/**
	 * Translation creator (checked so inserts made by `create_media_translation` do not propagate).
	 *
	 * @var TranslationCreator
	 */
	private TranslationCreator $creator;

	/**
	 * Re-entrancy guard while propagation writes to peer translations.
	 *
	 * @var bool
	 */
	private bool $propagating = false;

	/**
	 * Previous `_wp_attachment_image_alt` values captured before a write, keyed by attachment ID.
	 *
	 * @var array<int, string>
	 */
	private array $prev_alt = array();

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
	 * Registers propagation hooks.
	 */
	public function register(): void {
		add_action( 'attachment_updated', array( $this, 'on_attachment_updated' ), 10, 3 );
		add_filter( 'update_post_metadata', array( $this, 'capture_previous_alt' ), 999, 5 );
		add_filter( 'add_post_metadata', array( $this, 'capture_previous_alt' ), 999, 5 );
		add_action( 'added_post_meta', array( $this, 'on_alt_written' ), 10, 4 );
		add_action( 'updated_post_meta', array( $this, 'on_alt_written' ), 10, 4 );
	}

	/**
	 * Propagates changed `post_title`, `post_excerpt` and `post_content` from an updated attachment.
	 *
	 * @param int     $post_id     Attachment ID.
	 * @param WP_Post $post_after  Post object after the update.
	 * @param WP_Post $post_before Post object before the update.
	 */
	public function on_attachment_updated( int $post_id, WP_Post $post_after, WP_Post $post_before ): void {
		if ( ! $this->can_propagate() || 'attachment' !== $post_after->post_type ) {
			return;
		}

		$changed = array();
		foreach ( self::POST_COLUMNS as $column ) {
			$old = (string) $post_before->$column;
			$new = (string) $post_after->$column;
			if ( $new !== $old ) {
				$changed[ $column ] = array(
					'old' => $old,
					'new' => $new,
				);
			}
		}

		if ( empty( $changed ) ) {
			return;
		}

		$translations = $this->peer_translations( $post_id );
		if ( empty( $translations ) ) {
			return;
		}

		$this->propagating = true;
		try {
			foreach ( $translations as $tr_id ) {
				if ( ! current_user_can( 'edit_post', $tr_id ) ) {
					continue;
				}
				$tr_post = get_post( $tr_id );
				if ( ! $tr_post instanceof WP_Post || 'attachment' !== $tr_post->post_type ) {
					continue;
				}
				$update = array();
				foreach ( $changed as $column => $diff ) {
					if ( (string) $tr_post->$column === $diff['old'] ) {
						$update[ $column ] = $diff['new'];
					}
				}
				if ( ! empty( $update ) ) {
					wp_update_post( array_merge( array( 'ID' => $tr_id ), wp_slash( $update ) ) );
				}
			}
		} finally {
			$this->propagating = false;
		}
	}

	/**
	 * Captures the previous alt text before WordPress inserts or updates `_wp_attachment_image_alt`.
	 *
	 * @param mixed $check      Current short-circuit value.
	 * @param mixed $object_id  Post ID.
	 * @param mixed $meta_key   Meta key.
	 * @param mixed $meta_value New meta value (unslashed).
	 * @param mixed $prev_value Previous value to match, update only (WordPress skips a same-value write only without it).
	 * @return mixed Unmodified `$check`.
	 */
	public function capture_previous_alt( $check, $object_id = 0, $meta_key = '', $meta_value = null, $prev_value = '' ) {
		$object_id = (int) $object_id;
		if ( null !== $check || self::ALT_META_KEY !== $meta_key || $object_id <= 0 || ! $this->can_propagate() ) {
			return $check;
		}
		if ( 'attachment' !== get_post_type( $object_id ) ) {
			return $check;
		}

		$old = get_post_meta( $object_id, self::ALT_META_KEY, true );
		$old = is_string( $old ) ? $old : '';
		if (
			'update_post_metadata' === current_filter()
			&& is_string( $meta_value )
			&& $meta_value === $old
			&& empty( $prev_value )
			&& 1 === count( (array) get_post_meta( $object_id, self::ALT_META_KEY, false ) )
		) {
			// WordPress skips a write of the stored value, so no `*_post_meta` action would consume the entry.
			unset( $this->prev_alt[ $object_id ] );
			return $check;
		}
		$this->prev_alt[ $object_id ] = $old;

		return $check;
	}

	/**
	 * Propagates an added or updated `_wp_attachment_image_alt` value to peer translations.
	 *
	 * @param int    $meta_id    Meta ID (unused).
	 * @param int    $object_id  Post ID.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value New meta value (unslashed).
	 */
	public function on_alt_written( int $meta_id, int $object_id, string $meta_key, $meta_value ): void {
		unset( $meta_id );

		if ( self::ALT_META_KEY !== $meta_key || ! $this->can_propagate() ) {
			return;
		}

		$old = $this->prev_alt[ $object_id ] ?? '';
		unset( $this->prev_alt[ $object_id ] );

		if ( 'attachment' !== get_post_type( $object_id ) ) {
			return;
		}

		$new = is_scalar( $meta_value ) ? (string) $meta_value : '';
		if ( $new === $old ) {
			return;
		}

		$translations = $this->peer_translations( $object_id );
		if ( empty( $translations ) ) {
			return;
		}

		$this->propagating = true;
		try {
			foreach ( $translations as $tr_id ) {
				if ( ! current_user_can( 'edit_post', $tr_id ) || 'attachment' !== get_post_type( $tr_id ) ) {
					continue;
				}
				$current = get_post_meta( $tr_id, self::ALT_META_KEY, true );
				$current = is_string( $current ) ? $current : '';
				if ( $current === $old ) {
					update_post_meta( $tr_id, self::ALT_META_KEY, wp_slash( $new ) );
				}
			}
		} finally {
			$this->propagating = false;
		}
	}

	/**
	 * Whether propagation may run right now.
	 */
	private function can_propagate(): bool {
		return ! $this->propagating && ! $this->creator->is_creating() && $this->polylang->media_support();
	}

	/**
	 * Peer translation attachment IDs for an attachment that belongs to a language.
	 *
	 * @param int $post_id Edited attachment ID.
	 * @return int[]
	 */
	private function peer_translations( int $post_id ): array {
		if ( null === $this->polylang->post_language( $post_id ) ) {
			return array();
		}

		$peers = array();
		foreach ( $this->polylang->post_translations( $post_id ) as $tr_id ) {
			if ( $tr_id > 0 && $tr_id !== $post_id ) {
				$peers[] = $tr_id;
			}
		}
		return $peers;
	}
}
