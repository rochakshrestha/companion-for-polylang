<?php
/**
 * Keeps a translation's ACF text out of Polylang's live sync (docs/specs/acf-sync-text.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Acf;

defined( 'ABSPATH' ) || exit;

/**
 * Registered only when the ACF module's `text_sync` setting is `'keep'`. In sync mode, removes from
 * Polylang's key list the ACF keys that would overwrite text a translation already has:
 *
 * - a key of a text field (`text`, `textarea`, `wysiwyg`, `link`, at any depth) that the target has
 *   (ACF-28, ACF-31);
 * - in a repeater or flexible content field with a text sub-field, every key at a row position the
 *   target has, and the row count or layout list unless it grows by appending (ACF-30).
 *
 * Keys the target lacks still sync, so new text and new rows reach it (ACF-29). Copy mode, used for a
 * new translation, is never filtered. Polylang still does every write.
 */
final class TextSync {

	/**
	 * Field types whose value is text (owner decision 2).
	 */
	private const TEXT = array( 'text', 'textarea', 'wysiwyg', 'link' );

	/**
	 * Field types that store rows by position.
	 */
	private const ROWS = array( 'repeater', 'flexible_content' );

	/**
	 * Resolves the field behind a meta key.
	 *
	 * @var FieldResolver
	 */
	private FieldResolver $resolver;

	/**
	 * Top-level fields of each post's field groups, looked up once per post and request.
	 *
	 * @var array<int, list<array<string, mixed>>>
	 */
	private array $tops = array();

	/**
	 * Values being written, by post and key, noted before the write and forgotten after it.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $pending = array();

	/**
	 * Constructor.
	 *
	 * @param FieldResolver $resolver Field resolver shared with the module's other filters.
	 */
	public function __construct( FieldResolver $resolver ) {
		$this->resolver = $resolver;
	}

	/**
	 * Hooks the filter, after SYNC (10) and the AI add-ons (up to 100) and before the module's reference
	 * callback (200), and the pair of meta actions that note the value being written.
	 */
	public function register(): void {
		add_filter( 'pll_copy_post_metas', array( $this, 'filter_keys' ), 150, 4 );
		add_action( 'update_post_meta', array( $this, 'note_write' ), 5, 4 );
		add_action( 'updated_post_meta', array( $this, 'forget_write' ), 99, 3 );
	}

	/**
	 * Notes the value about to be written. Polylang's live sync runs on this action at priority 10,
	 * before WordPress writes, so the source still holds its old value during `pll_copy_post_metas`.
	 *
	 * @param int    $meta_id    Meta ID.
	 * @param int    $object_id  Post ID.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value New value.
	 */
	public function note_write( $meta_id, $object_id, $meta_key, $meta_value ): void {
		$this->pending[ (int) $object_id ][ (string) $meta_key ] = $meta_value;
	}

	/**
	 * Forgets the value once it is written.
	 *
	 * @param int    $meta_id   Meta ID.
	 * @param int    $object_id Post ID.
	 * @param string $meta_key  Meta key.
	 */
	public function forget_write( $meta_id, $object_id, $meta_key ): void {
		unset( $this->pending[ (int) $object_id ][ (string) $meta_key ] );
	}

	/**
	 * Filters `pll_copy_post_metas` in sync mode.
	 *
	 * @param mixed $keys Meta keys Polylang copies or syncs.
	 * @param mixed $sync True when syncing, false when copying to a new translation.
	 * @param mixed $from Source post ID.
	 * @param mixed $to   Target post ID.
	 * @return mixed
	 */
	public function filter_keys( $keys, $sync = false, $from = 0, $to = 0 ) {
		if ( ! $sync || ! is_array( $keys ) || (int) $to <= 0 ) {
			return $keys;
		}
		$from = (int) $from;
		$to   = (int) $to;
		$out  = array();

		foreach ( $keys as $key ) {
			$key = (string) $key;
			if ( '' === $key || str_starts_with( $key, '_' ) || ! metadata_exists( 'post', $to, $key ) || ! $this->keeps( $from, $to, $key ) ) {
				$out[] = $key;
				continue;
			}
			// The value stays; its reference still reaches a translation that lacks it (ACF-28).
			if ( ! metadata_exists( 'post', $to, '_' . $key ) && FieldResolver::is_field_key( get_post_meta( $from, '_' . $key, true ) ) ) {
				$out[] = '_' . $key;
			}
		}

		return $out;
	}

	/**
	 * Whether the target's value of a key it already has is kept.
	 *
	 * @param int    $from Source post ID.
	 * @param int    $to   Target post ID.
	 * @param string $key  Meta key.
	 */
	private function keeps( int $from, int $to, string $key ): bool {
		$top = $this->top( $from, $key );
		if ( null === $top ) {
			return false; // Not an ACF field of this post: unchanged (ACF-33).
		}
		$is_rows = in_array( $top['type'] ?? '', self::ROWS, true );

		$field = $this->resolver->resolve( $from, $key );
		if ( null !== $field && in_array( $field['type'] ?? '', self::TEXT, true ) ) {
			return true;
		}
		if ( null === $field && $key !== $top['name'] && ! $is_rows ) {
			return true; // An ACF key whose type cannot be resolved is treated as text.
		}
		if ( ! $is_rows || ! self::has_text( $top ) ) {
			return false;
		}
		if ( $key !== $top['name'] ) {
			return true; // A row position the target already has (ACF-30).
		}

		return ! $this->appends( $from, $to, $key, (string) $top['type'] );
	}

	/**
	 * Whether the source's row count or layout list grows the target's by appending.
	 *
	 * @param int    $from Source post ID.
	 * @param int    $to   Target post ID.
	 * @param string $key  The field's own meta key.
	 * @param string $type `repeater` or `flexible_content`.
	 */
	private function appends( int $from, int $to, string $key, string $type ): bool {
		$src = array_key_exists( $key, $this->pending[ $from ] ?? array() ) ? $this->pending[ $from ][ $key ] : get_post_meta( $from, $key, true );
		$tgt = get_post_meta( $to, $key, true );

		if ( 'repeater' === $type ) {
			return is_numeric( $src ) && is_numeric( $tgt ) && (int) $src > (int) $tgt;
		}
		$src = is_array( $src ) ? array_values( $src ) : array();
		$tgt = is_array( $tgt ) ? array_values( $tgt ) : array();

		return count( $src ) > count( $tgt ) && array_slice( $src, 0, count( $tgt ) ) === $tgt;
	}

	/**
	 * The top-level field of the post's field groups that the key belongs to (longest name prefix).
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @return array<string, mixed>|null
	 */
	private function top( int $post_id, string $key ): ?array {
		if ( ! isset( $this->tops[ $post_id ] ) ) {
			$this->tops[ $post_id ] = array();
			$groups                 = function_exists( 'acf_get_field_groups' ) ? acf_get_field_groups( array( 'post_id' => $post_id ) ) : array();
			foreach ( (array) $groups as $group ) {
				$fields = function_exists( 'acf_get_fields' ) ? acf_get_fields( $group ) : array();
				foreach ( (array) $fields as $field ) {
					if ( is_array( $field ) ) {
						$this->tops[ $post_id ][] = $field;
					}
				}
			}
		}

		$best = null;
		$len  = 0;
		foreach ( $this->tops[ $post_id ] as $field ) {
			$name = (string) ( $field['name'] ?? '' );
			if ( '' !== $name && strlen( $name ) > $len && ( $key === $name || str_starts_with( $key, $name . '_' ) ) ) {
				$best = $field;
				$len  = strlen( $name );
			}
		}

		return $best;
	}

	/**
	 * Whether a field has a text sub-field at any depth, in its sub-fields or its layouts.
	 *
	 * @param array<string, mixed> $field ACF field.
	 */
	private static function has_text( array $field ): bool {
		$subs = (array) ( $field['sub_fields'] ?? array() );
		foreach ( (array) ( $field['layouts'] ?? array() ) as $layout ) {
			$subs = array_merge( $subs, (array) ( $layout['sub_fields'] ?? array() ) );
		}
		foreach ( $subs as $sub ) {
			$sub = (array) $sub;
			if ( in_array( $sub['type'] ?? '', self::TEXT, true ) || self::has_text( $sub ) ) {
				return true;
			}
		}

		return false;
	}
}
