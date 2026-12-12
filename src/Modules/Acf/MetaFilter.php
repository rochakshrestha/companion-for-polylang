<?php
/**
 * Adds ACF references to Polylang's meta copy and maps relational field values (docs/specs/acf.md,
 * ACF-01 to ACF-05, ACF-08, ACF-13).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Acf;

defined( 'ABSPATH' ) || exit;

/**
 * Polylang's `PLL_Sync_Post_Metas` asks `pll_copy_post_metas` which keys to copy (`$sync` false: a new
 * translation) or keep in sync (`$sync` true: live meta writes), then passes each value through
 * `pll_translate_post_meta`. Polylang calls the first filter before the second on every path (`copy()`,
 * `add_meta()`, `update_meta()`, and `store_metas_to_sync()` before `delete_meta()`), so the mode of the
 * last key-list call for a pair of posts is the mode of the values that follow.
 */
final class MetaFilter {

	/**
	 * Suffix of a flexible content field's layout meta, `_K_layout_meta`.
	 */
	private const LAYOUT_META = '_layout_meta';

	/**
	 * Field resolver.
	 *
	 * @var FieldResolver
	 */
	private FieldResolver $resolver;

	/**
	 * ID mapper.
	 *
	 * @var IdMapper
	 */
	private IdMapper $ids;

	/**
	 * Mode of the last key-list call per "from|to" pair: true for sync, false for a copy.
	 *
	 * @var array<string, bool>
	 */
	private array $sync = array();

	/**
	 * Constructor.
	 *
	 * @param FieldResolver $resolver Field resolver.
	 * @param IdMapper      $ids      ID mapper.
	 */
	public function __construct( FieldResolver $resolver, IdMapper $ids ) {
		$this->resolver = $resolver;
		$this->ids      = $ids;
	}

	/**
	 * Adds both filters. Priority 200 runs after SYNC and the AI add-ons, so a reference follows only the
	 * value keys that survived their filters (ACF-05).
	 */
	public function register(): void {
		add_filter( 'pll_copy_post_metas', array( $this, 'copy_post_metas' ), 200, 4 );
		add_filter( 'pll_translate_post_meta', array( $this, 'translate_post_meta' ), 10, 5 );
	}

	/**
	 * Adds `_K` for each value key `K` in the list whose `_K` on the source holds a field key. In sync
	 * mode, also `_K` while `K` is on neither post, so a deleted value's reference is deleted with it
	 * (ACF-13).
	 *
	 * @param mixed $keys Meta keys Polylang copies.
	 * @param mixed $sync True for synchronization, false for a copy.
	 * @param mixed $from Source post ID.
	 * @param mixed $to   Target post ID.
	 * @return mixed
	 */
	public function copy_post_metas( $keys, $sync = false, $from = 0, $to = 0 ) {
		if ( ! is_array( $keys ) ) {
			return $keys;
		}
		$from = (int) $from;
		$to   = (int) $to;
		if ( $from <= 0 ) {
			return $keys;
		}
		$sync                            = (bool) $sync;
		$this->sync[ $from . '|' . $to ] = $sync;
		$this->ids->reset();

		$keys  = array_map( 'strval', $keys );
		$added = array();
		foreach ( $keys as $key ) {
			if ( '' !== $key && ! is_protected_meta( $key, 'post' ) && null !== $this->resolver->reference( $from, $key ) ) {
				$added[] = '_' . $key;
			}
		}

		$listed = array_flip( $keys );
		foreach ( (array) get_post_custom_keys( $from ) as $meta_key ) {
			$meta_key = (string) $meta_key;
			if ( ! str_starts_with( $meta_key, '_' ) || isset( $listed[ $meta_key ] ) ) {
				continue;
			}

			// The layout meta of a flexible content field (ACF-14, ACF-15).
			if ( str_ends_with( $meta_key, self::LAYOUT_META ) ) {
				$key = substr( $meta_key, 1, -strlen( self::LAYOUT_META ) );
				if ( '' !== $key && ( isset( $listed[ $key ] ) || ( $sync && $this->on_neither( $key, $from, $to ) ) ) && $this->is_layout_meta( $from, $meta_key, $key ) ) {
					$added[] = $meta_key;
					continue;
				}
			}

			// The reference of a value deleted from both posts (ACF-13).
			$key = substr( $meta_key, 1 );
			if ( $sync && '' !== $key && ! isset( $listed[ $key ] ) && $this->on_neither( $key, $from, $to ) && null !== $this->resolver->reference( $from, $key ) ) {
				$added[] = $meta_key;
			}
		}

		return array() === $added ? $keys : array_values( array_unique( array_merge( $keys, $added ) ) );
	}

	/**
	 * Whether a key is on neither the source nor the target.
	 *
	 * @param string $key  Meta key.
	 * @param int    $from Source post.
	 * @param int    $to   Target post, 0 for none.
	 */
	private function on_neither( string $key, int $from, int $to ): bool {
		return ! metadata_exists( 'post', $from, $key ) && ! ( $to > 0 && metadata_exists( 'post', $to, $key ) );
	}

	/**
	 * Whether `_K_layout_meta` on the source is the layout meta of a flexible content field `K`.
	 *
	 * @param int    $from     Source post.
	 * @param string $meta_key `_K_layout_meta`.
	 * @param string $key      `K`.
	 */
	private function is_layout_meta( int $from, string $meta_key, string $key ): bool {
		if ( ! is_array( get_post_meta( $from, $meta_key, true ) ) ) {
			return false;
		}
		$field = $this->resolver->resolve( $from, $key );
		return null !== $field && 'flexible_content' === ( $field['type'] ?? '' );
	}

	/**
	 * Maps the IDs of a relational ACF field to their translations, keeping the value's shape and types.
	 *
	 * @param mixed $value Meta value.
	 * @param mixed $key   Meta key.
	 * @param mixed $lang  Target language slug.
	 * @param mixed $from  Source post ID.
	 * @param mixed $to    Target post ID.
	 * @return mixed
	 */
	public function translate_post_meta( $value, $key = '', $lang = '', $from = 0, $to = 0 ) {
		$key  = (string) $key;
		$lang = (string) $lang;
		$from = (int) $from;
		if ( '' === $key || '' === $lang || $from <= 0 || is_protected_meta( $key, 'post' ) ) {
			return $value;
		}
		$field = $this->resolver->resolve( $from, $key );
		if ( null === $field ) {
			return $value;
		}
		$kind = FieldResolver::kind( $field );
		if ( '' === $kind ) {
			return $value;
		}

		// The read rule applies to a copy only (ACF-08); live sync maps through the translation group.
		$check = ! ( $this->sync[ $from . '|' . (int) $to ] ?? true );
		if ( is_array( $value ) ) {
			foreach ( $value as $i => $item ) {
				$value[ $i ] = $this->map( $item, $kind, $lang, $check );
			}
			return $value;
		}
		return $this->map( $value, $kind, $lang, $check );
	}

	/**
	 * One ID mapped by kind.
	 *
	 * @param mixed  $value Value.
	 * @param string $kind  FieldResolver::POST or FieldResolver::TERM.
	 * @param string $lang  Target language slug.
	 * @param bool   $check Whether the read rule applies.
	 * @return mixed
	 */
	private function map( $value, string $kind, string $lang, bool $check ) {
		return FieldResolver::TERM === $kind ? $this->ids->term( $value, $lang ) : $this->ids->post( $value, $lang, $check );
	}
}
