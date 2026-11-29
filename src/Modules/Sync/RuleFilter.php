<?php
/**
 * Adds the meta keys of the sync rules to Polylang's copy and sync (docs/specs/sync.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Sync;

use CompanionForPolylang\Polylang\Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * SYNC writes nothing itself. Polylang's `PLL_Sync_Post_Metas` asks `pll_copy_post_metas` which keys to
 * copy (`$sync = false`, the "+" link) or keep in sync (`$sync = true`, live meta writes and
 * `pll_save_post`), and this filter adds the keys of the matching rules. Polylang then does every write,
 * deletion and value translation.
 *
 * Re-entrancy guard (SYNC-05): while Polylang syncs from a source post, the module brackets that work
 * (priorities 9 and 11 around Polylang's 10) and remembers the source. If a third-party callback saves
 * another member of the same translation group meanwhile, the filter adds no rule key for copies from
 * that member, so nothing is written back to the source and no loop starts.
 */
final class RuleFilter {

	/**
	 * Meta actions Polylang syncs on, at priority 10.
	 */
	private const META_ACTIONS = array( 'added_post_meta', 'update_post_meta', 'delete_post_meta', 'deleted_post_meta' );

	/**
	 * Clean rules.
	 *
	 * @var array<int, array{key: string, post_type: string, source: string}>
	 */
	private array $rules;

	/**
	 * Polylang adapter.
	 *
	 * @var Adapter
	 */
	private Adapter $polylang;

	/**
	 * Source post of the sync in progress, or null.
	 *
	 * @var int|null
	 */
	private ?int $source = null;

	/**
	 * One entry per open bracket: whether that bracket set the source.
	 *
	 * @var bool[]
	 */
	private array $brackets = array();

	/**
	 * Constructor.
	 *
	 * @param array<int, array{key: string, post_type: string, source: string}> $rules    Clean, non-empty rules.
	 * @param Adapter                                                           $polylang Polylang adapter.
	 */
	public function __construct( array $rules, Adapter $polylang ) {
		$this->rules    = $rules;
		$this->polylang = $polylang;
	}

	/**
	 * Adds the filter and the guard's brackets.
	 */
	public function register(): void {
		add_filter( 'pll_copy_post_metas', array( $this, 'copy_post_metas' ), 10, 5 );

		foreach ( self::META_ACTIONS as $action ) {
			add_action( $action, array( $this, 'open_meta' ), 9, 2 );
			add_action( $action, array( $this, 'close' ), 11, 0 );
		}
		add_action( 'pll_save_post', array( $this, 'open_save' ), 9, 1 );
		add_action( 'pll_save_post', array( $this, 'close' ), 11, 0 );
	}

	/**
	 * Opens a bracket around Polylang's live meta sync.
	 *
	 * @param mixed $meta_id   Meta ID(s), unused.
	 * @param mixed $object_id Post ID.
	 */
	public function open_meta( $meta_id, $object_id ): void {
		$this->open( (int) $object_id );
	}

	/**
	 * Opens a bracket around Polylang's `pll_save_post` copy.
	 *
	 * @param mixed $post_id Post ID.
	 */
	public function open_save( $post_id ): void {
		$this->open( (int) $post_id );
	}

	/**
	 * Remembers the source unless a sync is already in progress.
	 *
	 * @param int $post_id Post ID.
	 */
	private function open( int $post_id ): void {
		$sets             = null === $this->source && $post_id > 0;
		$this->brackets[] = $sets;
		if ( $sets ) {
			$this->source = $post_id;
		}
	}

	/**
	 * Closes the innermost bracket.
	 */
	public function close(): void {
		if ( true === array_pop( $this->brackets ) ) {
			$this->source = null;
		}
	}

	/**
	 * Adds the keys of the rules that match a copy from `$from` to `$to`.
	 *
	 * Checks in the order SYNC-10 gives, stopping at the first mismatch: post type, source language, then
	 * (only with a logged-in user) `edit_post` on both posts.
	 *
	 * @param mixed $keys Meta keys Polylang copies.
	 * @param mixed $sync True for synchronization, false for the initial copy.
	 * @param mixed $from Source post ID.
	 * @param mixed $to   Target post ID.
	 * @param mixed $lang Target language slug.
	 * @return mixed
	 */
	public function copy_post_metas( $keys, $sync = false, $from = 0, $to = 0, $lang = '' ) {
		if ( ! is_array( $keys ) || ( defined( 'WP_IMPORTING' ) && (bool) constant( 'WP_IMPORTING' ) ) ) {
			return $keys;
		}
		$from = (int) $from;
		$to   = (int) $to;
		if ( $from <= 0 || $to <= 0 || $this->is_nested_copy( $from ) ) {
			return $keys;
		}

		$post_type = (string) get_post_type( $from );
		$language  = null;
		$matching  = array();
		foreach ( $this->rules as $rule ) {
			if ( '' !== $rule['post_type'] && $post_type !== $rule['post_type'] ) {
				continue;
			}
			if ( Rules::ANY !== $rule['source'] ) {
				$language = $language ?? (string) $this->polylang->post_language( $from );
				if ( $language !== $rule['source'] ) {
					continue;
				}
			}
			$matching[] = $rule['key'];
		}
		if ( array() === $matching || ! $this->user_can_sync( $from, $to ) ) {
			return $keys;
		}

		return array_values( array_unique( array_merge( array_map( 'strval', $keys ), $matching ) ) );
	}

	/**
	 * Whether a copy from this post happens inside a sync from another member of its translation group.
	 *
	 * @param int $from Source post of the copy.
	 */
	private function is_nested_copy( int $from ): bool {
		if ( null === $this->source || $from === $this->source ) {
			return false;
		}
		return in_array( $from, $this->polylang->post_translations( $this->source ), true );
	}

	/**
	 * With a logged-in user, whether that user can edit both posts. With none (WP-CLI, cron, imports),
	 * true, as Polylang's own sync does (owner decision 8).
	 *
	 * @param int $from Source post.
	 * @param int $to   Target post.
	 */
	private function user_can_sync( int $from, int $to ): bool {
		if ( 0 === get_current_user_id() ) {
			return true;
		}
		return current_user_can( 'edit_post', $from ) && current_user_can( 'edit_post', $to );
	}
}
