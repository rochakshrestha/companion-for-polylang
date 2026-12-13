<?php
/**
 * Keeps ACF's in-request value cache in step with Polylang's meta copy and sync (ACF-27).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Acf;

defined( 'ABSPATH' ) || exit;

/**
 * Polylang writes a translation's meta with `update_post_meta()`, which ACF does not see, so a value
 * ACF cached for that post earlier in the request goes stale. This class notes each post Polylang
 * copies or syncs meta into and, when that post's meta changes, removes its entries from ACF's
 * `values` store. Writes to any other post are left to ACF.
 */
final class ValueCache {

	/**
	 * IDs of the posts Polylang has copied or synced meta into in this request, as keys.
	 *
	 * @var array<int, true>
	 */
	private array $targets = array();

	/**
	 * Notes the target before Polylang writes (the last `pll_copy_post_metas` callback), and clears
	 * the target's cache after each write.
	 */
	public function register(): void {
		add_filter( 'pll_copy_post_metas', array( $this, 'note_target' ), PHP_INT_MAX, 4 );
		add_action( 'added_post_meta', array( $this, 'meta_written' ), 10, 2 );
		add_action( 'updated_post_meta', array( $this, 'meta_written' ), 10, 2 );
		add_action( 'deleted_post_meta', array( $this, 'meta_written' ), 10, 2 );
	}

	/**
	 * Notes the post Polylang is about to write meta to. Returns the key list unchanged.
	 *
	 * @param mixed $keys Meta keys Polylang copies.
	 * @param mixed $sync True for synchronization, false for a copy.
	 * @param mixed $from Source post ID.
	 * @param mixed $to   Target post ID.
	 * @return mixed
	 */
	public function note_target( $keys, $sync = false, $from = 0, $to = 0 ) {
		$to = (int) $to;
		if ( $to > 0 ) {
			$this->targets[ $to ] = true;
		}
		return $keys;
	}

	/**
	 * Removes a target post's entries from ACF's value cache after its meta changed.
	 *
	 * @param mixed $meta_ids  Meta ID or IDs.
	 * @param mixed $object_id Post ID.
	 */
	public function meta_written( $meta_ids, $object_id = 0 ): void {
		$post_id = (int) $object_id;
		if ( ! isset( $this->targets[ $post_id ] ) || ! function_exists( 'acf_get_store' ) ) {
			return;
		}
		$store = acf_get_store( 'values' );
		if ( ! is_object( $store ) || ! method_exists( $store, 'get_data' ) || ! method_exists( $store, 'remove' ) ) {
			return;
		}
		$prefix = $post_id . ':';
		foreach ( array_keys( (array) $store->get_data() ) as $name ) {
			if ( str_starts_with( (string) $name, $prefix ) ) {
				$store->remove( $name );
			}
		}
	}
}
