<?php
/**
 * Finds the ACF field of a meta key (docs/specs/acf.md, ACF-13).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Acf;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the field of a value key `K` on a source post, the same way every time it is asked:
 * 1. `_K` on the source holds a field key: that field.
 * 2. Otherwise the nearest parent whose reference is on the source, or else a top-level field of the
 *    field groups that apply to the source, followed through sub-field names: `P_<sub>` for a group,
 *    `P_<n>_<sub>` for a repeater or flexible content row (every layout is searched). A clone shown as a
 *    group is searched by the stored names of its sub-fields (ACF-18).
 * 3. No field, or several fields of different kinds: null, so the value is copied unchanged.
 *
 * Every ACF call is guarded, so nothing fails when a function is missing. Field definitions and the
 * field groups of a post are looked up once per request (ACF-12).
 */
final class FieldResolver {

	/**
	 * Kind of the IDs a field type stores.
	 */
	public const POST = 'post';
	public const TERM = 'term';

	/**
	 * Field types whose value holds post or attachment IDs.
	 */
	private const POST_TYPES = array( 'image', 'file', 'gallery', 'post_object', 'page_link', 'relationship' );

	/**
	 * Field types whose value is stored under sub-field names.
	 */
	private const CONTAINERS = array( 'group', 'repeater', 'flexible_content' );

	/**
	 * Field definitions by field key; null when ACF finds none.
	 *
	 * @var array<string, array<string, mixed>|null>
	 */
	private array $fields = array();

	/**
	 * Top-level fields of the field groups that apply to a post, by post ID.
	 *
	 * @var array<int, array<int, array<string, mixed>>>
	 */
	private array $top_level = array();

	/**
	 * The kind of IDs a field stores: self::POST, self::TERM or '' (not mapped).
	 *
	 * @param array<string, mixed> $field Field.
	 */
	public static function kind( array $field ): string {
		$type = (string) ( $field['type'] ?? '' );
		if ( in_array( $type, self::POST_TYPES, true ) ) {
			return self::POST;
		}
		return 'taxonomy' === $type ? self::TERM : '';
	}

	/**
	 * Whether a value is an ACF field key.
	 *
	 * @param mixed $value Value.
	 */
	public static function is_field_key( $value ): bool {
		return is_string( $value ) && function_exists( 'acf_is_field_key' ) && (bool) acf_is_field_key( $value );
	}

	/**
	 * The field key `_K` holds on a post, or null.
	 *
	 * @param int    $post_id Post.
	 * @param string $key     Value key `K`.
	 */
	public function reference( int $post_id, string $key ): ?string {
		$ref = get_post_meta( $post_id, '_' . $key, true );
		return self::is_field_key( $ref ) ? (string) $ref : null;
	}

	/**
	 * A field definition by field key, or null.
	 *
	 * @param string $field_key Field key.
	 * @return array<string, mixed>|null
	 */
	public function field( string $field_key ): ?array {
		if ( ! array_key_exists( $field_key, $this->fields ) ) {
			$field                      = function_exists( 'acf_get_field' ) ? acf_get_field( $field_key ) : null;
			$this->fields[ $field_key ] = is_array( $field ) ? $field : null;
		}
		return $this->fields[ $field_key ];
	}

	/**
	 * The field of a value key on a source post, or null (rule 3: copy unchanged).
	 *
	 * @param int    $post_id Source post.
	 * @param string $key     Value key.
	 * @return array<string, mixed>|null
	 */
	public function resolve( int $post_id, string $key ): ?array {
		// Rule 1: the key's own reference.
		$ref = $this->reference( $post_id, $key );
		if ( null !== $ref ) {
			return $this->field( $ref );
		}

		// Rule 2: the nearest parent whose reference is on the source.
		$underscores = array_keys( str_split( $key ), '_', true );
		foreach ( array_reverse( $underscores ) as $pos ) {
			if ( 0 === $pos ) {
				continue;
			}
			$prefix = substr( $key, 0, $pos );
			$ref    = $this->reference( $post_id, $prefix );
			$parent = null === $ref ? null : $this->field( $ref );
			if ( null !== $parent && self::is_container( $parent ) ) {
				return self::single( $this->descend( $parent, substr( $key, $pos + 1 ) ) );
			}
			if ( null !== $parent && self::is_group_clone( $parent ) ) {
				return self::single( $this->clone_matches( $parent, $key ) );
			}
		}

		// Rule 2, top level: the fields of the groups that apply to the source.
		$candidates = array();
		foreach ( $this->top_level_fields( $post_id ) as $field ) {
			if ( self::is_group_clone( $field ) ) {
				$candidates = array_merge( $candidates, $this->clone_matches( $field, $key ) );
				continue;
			}
			$name = (string) ( $field['name'] ?? '' );
			if ( '' === $name ) {
				continue;
			}
			if ( $key === $name ) {
				$candidates[] = $field;
			} elseif ( self::is_container( $field ) && str_starts_with( $key, $name . '_' ) ) {
				$candidates = array_merge( $candidates, $this->descend( $field, substr( $key, strlen( $name ) + 1 ) ) );
			}
		}
		return self::single( $candidates );
	}

	/**
	 * The sub-fields a name below a container can be, at any depth.
	 *
	 * @param array<string, mixed> $container Group, repeater or flexible content field.
	 * @param string               $rest   The rest of the meta key after `P_`.
	 * @return array<int, array<string, mixed>>
	 */
	private function descend( array $container, string $rest ): array {
		if ( 'group' === ( $container['type'] ?? '' ) ) {
			$subs = self::list_of( $container['sub_fields'] ?? null );
		} else {
			if ( 1 !== preg_match( '/^[0-9]+_(.+)$/s', $rest, $m ) ) {
				return array();
			}
			$rest = $m[1];
			if ( 'repeater' === ( $container['type'] ?? '' ) ) {
				$subs = self::list_of( $container['sub_fields'] ?? null );
			} else {
				$subs = array();
				foreach ( self::list_of( $container['layouts'] ?? null ) as $layout ) {
					$subs = array_merge( $subs, self::list_of( $layout['sub_fields'] ?? null ) );
				}
			}
		}

		$out = array();
		foreach ( $subs as $sub ) {
			$name = (string) ( $sub['name'] ?? '' );
			if ( '' === $name ) {
				continue;
			}
			if ( $rest === $name ) {
				$out[] = $sub;
			} elseif ( self::is_container( $sub ) && str_starts_with( $rest, $name . '_' ) ) {
				$out = array_merge( $out, $this->descend( $sub, substr( $rest, strlen( $name ) + 1 ) ) );
			}
		}
		return $out;
	}

	/**
	 * The sub-fields of a group clone a value key can be (ACF-18). SCF gives each sub-field the name its
	 * value is stored under: `<clone name>_<sub name>` with `prefix_name` on, the sub-field's own name
	 * otherwise. So the whole key is compared, and containers among the sub-fields are followed as at the
	 * top level.
	 *
	 * @param array<string, mixed> $group_clone Clone field with `display` `group`.
	 * @param string               $key   Value key.
	 * @return array<int, array<string, mixed>>
	 */
	private function clone_matches( array $group_clone, string $key ): array {
		$out = array();
		foreach ( self::list_of( $group_clone['sub_fields'] ?? null ) as $sub ) {
			$name = (string) ( $sub['name'] ?? '' );
			if ( '' === $name ) {
				continue;
			}
			if ( $key === $name ) {
				$out[] = $sub;
			} elseif ( self::is_container( $sub ) && str_starts_with( $key, $name . '_' ) ) {
				$out = array_merge( $out, $this->descend( $sub, substr( $key, strlen( $name ) + 1 ) ) );
			}
		}
		return $out;
	}

	/**
	 * Top-level fields of the field groups that apply to a post, read once per post.
	 *
	 * @param int $post_id Post.
	 * @return array<int, array<string, mixed>>
	 */
	private function top_level_fields( int $post_id ): array {
		if ( isset( $this->top_level[ $post_id ] ) ) {
			return $this->top_level[ $post_id ];
		}
		$fields = array();
		$groups = function_exists( 'acf_get_field_groups' ) ? acf_get_field_groups( array( 'post_id' => $post_id ) ) : array();
		foreach ( self::list_of( $groups ) as $group ) {
			$fields = array_merge( $fields, self::list_of( function_exists( 'acf_get_fields' ) ? acf_get_fields( $group ) : array() ) );
		}
		$this->top_level[ $post_id ] = $fields;
		return $fields;
	}

	/**
	 * The one field the candidates stand for: null when there is none or when they differ in kind.
	 *
	 * @param array<int, array<string, mixed>> $candidates Matching fields.
	 * @return array<string, mixed>|null
	 */
	private static function single( array $candidates ): ?array {
		if ( array() === $candidates ) {
			return null;
		}
		$kinds = array_unique( array_map( array( self::class, 'signature' ), $candidates ) );
		return 1 === count( $kinds ) ? $candidates[0] : null;
	}

	/**
	 * What the mapping of a field depends on: its kind and, for a taxonomy field, its taxonomy.
	 *
	 * @param array<string, mixed> $field Field.
	 */
	private static function signature( array $field ): string {
		$kind = self::kind( $field );
		return self::TERM === $kind ? $kind . ':' . (string) ( $field['taxonomy'] ?? '' ) : $kind;
	}

	/**
	 * Whether a field is a clone shown as a group. ACF replaces a seamless clone by its sub-fields in
	 * `acf_get_fields()`, but keeps a group clone as one field whose sub-fields hold the values.
	 *
	 * @param array<string, mixed> $field Field.
	 */
	private static function is_group_clone( array $field ): bool {
		return 'clone' === ( $field['type'] ?? '' ) && 'group' === ( $field['display'] ?? '' );
	}

	/**
	 * Whether a field stores its value under sub-field names.
	 *
	 * @param array<string, mixed> $field Field.
	 */
	private static function is_container( array $field ): bool {
		return in_array( $field['type'] ?? '', self::CONTAINERS, true );
	}

	/**
	 * The arrays in a list (sub-fields, layouts, groups), anything else dropped.
	 *
	 * @param mixed $items Items.
	 * @return array<int, array<string, mixed>>
	 */
	private static function list_of( $items ): array {
		return is_array( $items ) ? array_values( array_filter( $items, 'is_array' ) ) : array();
	}
}
