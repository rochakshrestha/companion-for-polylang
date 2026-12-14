<?php
/**
 * ACF values of a post, found through their stored field references.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Tpi;

defined( 'ABSPATH' ) || exit;

/**
 * Walks a post's ACF values from the top-level fields through every row, layout, group and clone
 * (TPI-07, TPI-33). Fields come from their stored reference `_<name>` and `acf_get_field()`, never from
 * the meta key's name; a key without a reference, or whose reference names no field, is left out.
 */
final class AcfFields {

	/**
	 * Field types whose value is text to translate, with the translation mode.
	 */
	public const TEXT_TYPES = array(
		'text'     => 'text',
		'textarea' => 'html',
		'wysiwyg'  => 'html',
	);

	/**
	 * Field types whose value holds post, attachment or term IDs (TPI-34).
	 */
	public const RELATIONAL_TYPES = array(
		'image'        => 'image',
		'file'         => 'file',
		'gallery'      => 'gallery',
		'post_object'  => 'post_object',
		'relationship' => 'relationship',
		'page_link'    => 'page_link',
		'taxonomy'     => 'taxonomy',
	);

	/**
	 * Text leaves of a post.
	 *
	 * @param int $post_id Post.
	 * @return array<string, array{value: string, mode: string, path: string}> Meta key => leaf.
	 */
	public static function text( int $post_id ): array {
		$leaves = array();
		foreach ( self::leaves( $post_id, self::TEXT_TYPES ) as $key => $leaf ) {
			if ( is_string( $leaf['value'] ) && '' !== $leaf['value'] ) {
				$leaves[ $key ] = array(
					'value' => $leaf['value'],
					'mode'  => self::TEXT_TYPES[ $leaf['type'] ],
					'path'  => $leaf['path'],
				);
			}
		}
		return $leaves;
	}

	/**
	 * Relational leaves of a post that hold a value.
	 *
	 * @param int $post_id Post.
	 * @return array<string, string> Meta key => field path.
	 */
	public static function relational( int $post_id ): array {
		$out = array();
		foreach ( self::leaves( $post_id, self::RELATIONAL_TYPES ) as $key => $leaf ) {
			if ( '' !== $leaf['value'] && array() !== $leaf['value'] && null !== $leaf['value'] && false !== $leaf['value'] ) {
				$out[ $key ] = $leaf['path'];
			}
		}
		return $out;
	}

	/**
	 * Leaves of the given field types.
	 *
	 * @param int                   $post_id Post.
	 * @param array<string, string> $types   Field types.
	 * @return array<string, array{value: mixed, type: string, path: string}>
	 */
	private static function leaves( int $post_id, array $types ): array {
		if ( ! function_exists( 'acf_get_field' ) ) {
			return array();
		}
		$meta = array();
		foreach ( (array) get_post_meta( $post_id ) as $key => $values ) {
			$meta[ (string) $key ] = maybe_unserialize( is_array( $values ) ? (string) ( $values[0] ?? '' ) : '' );
		}

		$leaves = array();
		foreach ( $meta as $key => $value ) {
			unset( $value );
			if ( str_starts_with( $key, '_' ) || ! isset( $meta[ '_' . $key ] ) || ! is_string( $meta[ '_' . $key ] ) ) {
				continue;
			}
			$field = acf_get_field( $meta[ '_' . $key ] );
			if ( ! is_array( $field ) || ( $field['name'] ?? '' ) !== $key || self::has_parent_field( $field ) ) {
				continue;
			}
			self::walk( $field, '', (string) $field['name'], $meta, $types, $leaves );
		}
		return $leaves;
	}

	/**
	 * Whether a field sits inside another field.
	 *
	 * @param array<string, mixed> $field Field.
	 */
	private static function has_parent_field( array $field ): bool {
		$parent = $field['parent'] ?? 0;
		if ( empty( $parent ) ) {
			return false;
		}
		return function_exists( 'acf_get_field' ) && is_array( acf_get_field( $parent ) );
	}

	/**
	 * Collects the leaves below a field.
	 *
	 * @param array<string, mixed>                                           $field  Field.
	 * @param string                                                         $prefix Meta key prefix of the field's level.
	 * @param string                                                         $path   Path of the field (`sections.1.quote`).
	 * @param array<string, mixed>                                           $meta   The post's meta, unserialized.
	 * @param array<string, string>                                          $types  Leaf field types.
	 * @param array<string, array{value: mixed, type: string, path: string}> $leaves Leaves found (by reference).
	 * @param int                                                            $depth  Nesting depth.
	 */
	private static function walk( array $field, string $prefix, string $path, array $meta, array $types, array &$leaves, int $depth = 0 ): void {
		if ( $depth > 32 ) {
			return;
		}
		$type = (string) ( $field['type'] ?? '' );
		$name = $prefix . (string) ( $field['name'] ?? '' );

		if ( isset( $types[ $type ] ) ) {
			if ( array_key_exists( $name, $meta ) ) {
				$leaves[ $name ] = array(
					'value' => $meta[ $name ],
					'type'  => $type,
					'path'  => $path,
				);
			}
			return;
		}

		$subs = isset( $field['sub_fields'] ) && is_array( $field['sub_fields'] ) ? $field['sub_fields'] : ( function_exists( 'acf_get_fields' ) ? (array) acf_get_fields( $field ) : array() );
		switch ( $type ) {
			case 'group':
				foreach ( $subs as $sub ) {
					self::walk( (array) $sub, $name . '_', $path . '.' . $sub['name'], $meta, $types, $leaves, $depth + 1 );
				}
				break;
			case 'clone':
				$inner = empty( $field['prefix_name'] ) ? $prefix : $name . '_';
				foreach ( $subs as $sub ) {
					self::walk( (array) $sub, $inner, ( empty( $field['prefix_name'] ) ? substr( $path, 0, (int) strrpos( '.' . $path, '.' ) ) : $path . '.' ) . $sub['name'], $meta, $types, $leaves, $depth + 1 );
				}
				break;
			case 'repeater':
				$rows = isset( $meta[ $name ] ) && is_numeric( $meta[ $name ] ) ? (int) $meta[ $name ] : 0;
				for ( $i = 0; $i < $rows; $i++ ) {
					foreach ( $subs as $sub ) {
						self::walk( (array) $sub, $name . '_' . $i . '_', $path . '.' . $i . '.' . $sub['name'], $meta, $types, $leaves, $depth + 1 );
					}
				}
				break;
			case 'flexible_content':
				$layouts = isset( $meta[ $name ] ) && is_array( $meta[ $name ] ) ? array_values( $meta[ $name ] ) : array();
				$keys    = array();
				foreach ( (array) ( $field['layouts'] ?? array() ) as $layout ) {
					if ( is_array( $layout ) && isset( $layout['name'], $layout['key'] ) ) {
						$keys[ (string) $layout['name'] ] = (string) $layout['key'];
					}
				}
				foreach ( $layouts as $i => $layout_name ) {
					$layout_key = $keys[ (string) $layout_name ] ?? null;
					foreach ( $subs as $sub ) {
						if ( null !== $layout_key && ( $sub['parent_layout'] ?? '' ) === $layout_key ) {
							self::walk( (array) $sub, $name . '_' . $i . '_', $path . '.' . $i . '.' . $sub['name'], $meta, $types, $leaves, $depth + 1 );
						}
					}
				}
				break;
		}
	}
}
