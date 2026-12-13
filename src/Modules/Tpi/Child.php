<?php
/**
 * The TranslatePress side of `wp cfpll tp-import`: runs in the TranslatePress context (tp-context.php).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Tpi;

use CompanionForPolylang\Compat\TranslatePress\Adapter as TranslatePress;

defined( 'ABSPATH' ) || exit;

/**
 * Reads what TranslatePress would show for each source and returns it as JSON in a file. Polylang and
 * Companion are not loaded here, so nothing here calls Polylang: the parent process chooses the sources
 * and does every write.
 *
 * Everything runs in a database transaction that is rolled back, and TranslatePress is told not to save
 * the strings it meets (`trp_allow_string_saving`), so TranslatePress's tables stay byte-identical (TPI-22)
 * and `plan` writes nothing (TPI-01).
 */
final class Child {

	/**
	 * Field types whose value is text to translate.
	 */
	private const TEXT_TYPES = array(
		'text'     => 'text',
		'textarea' => 'html',
		'wysiwyg'  => 'html',
	);

	/**
	 * Entry point: `cfpll-tpi-child <op> <input file> <output file>`.
	 *
	 * @param string[] $args Arguments.
	 */
	public static function run( array $args ): void {
		$op  = $args[0] ?? '';
		$in  = $args[1] ?? '';
		$out = $args[2] ?? '';

		if ( 'render' === $op ) {
			Renderer::to_file( $in );
			return;
		}

		$request = '' !== $in && is_readable( $in ) ? json_decode( (string) file_get_contents( $in ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- The command's own temporary file.
		if ( ! is_array( $request ) || '' === $out ) {
			return;
		}

		global $wpdb;
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		try {
			$result = ( new self() )->extract( $request );
		} finally {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		file_put_contents( $out, (string) wp_json_encode( $result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The command's own temporary file.
	}

	/**
	 * Translations of every requested post and term into every requested locale.
	 *
	 * @param array<string, mixed> $request Request: `default`, `locales` (locale => Polylang slug), `posts`, `terms`, `seo`.
	 * @return array<string, mixed>
	 */
	public function extract( array $request ): array {
		$locales = array_keys( (array) ( $request['locales'] ?? array() ) );
		$seo     = (array) ( $request['seo'] ?? array() );
		$meta    = ! empty( $request['meta'] );
		$titles  = ! empty( $request['titles'] );

		$posts = array();
		$paths = array();
		foreach ( (array) ( $request['posts'] ?? array() ) as $id ) {
			$post = get_post( (int) $id );
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			$fields = array(
				'post_title'   => array(
					'value' => $post->post_title,
					'mode'  => 'text',
				),
				'post_content' => array(
					'value' => $post->post_content,
					'mode'  => 'html',
				),
				'post_excerpt' => array(
					'value' => $post->post_excerpt,
					'mode'  => 'html',
				),
			);
			if ( $titles ) {
				$fields = array( 'post_title' => $fields['post_title'] );
			}
			foreach ( $meta ? $this->acf_fields( $post->ID ) : array() as $key => $leaf ) {
				$fields[ 'meta:' . $key ]   = array(
					'value' => $leaf['value'],
					'mode'  => $leaf['mode'],
					'raw'   => 'text' === $leaf['mode'],
				);
				$paths[ $post->ID ][ $key ] = $leaf['path'];
			}
			foreach ( (array) ( $seo[ (string) $post->ID ] ?? array() ) as $name => $value ) {
				if ( is_string( $value ) && '' !== $value ) {
					$fields[ 'seo:' . $name ] = array(
						'value' => $value,
						'mode'  => 'text',
					);
				}
			}
			$fields = array_filter( $fields, static fn( array $field ): bool => '' !== trim( (string) $field['value'] ) );

			foreach ( $locales as $locale ) {
				$translator                             = new ContentTranslator( static fn( string $html ): string => TranslatePress::translate( $html, (string) $locale ) );
				$posts[ (string) $post->ID ][ $locale ] = $translator->translate( $fields );
			}
		}

		$terms = array();
		foreach ( (array) ( $request['terms'] ?? array() ) as $id ) {
			$term = get_term( (int) $id );
			if ( ! $term instanceof \WP_Term ) {
				continue;
			}
			foreach ( $locales as $locale ) {
				$translator                                  = new ContentTranslator( static fn( string $html ): string => TranslatePress::translate( $html, (string) $locale ) );
				$terms[ (string) $term->term_id ][ $locale ] = $translator->translate(
					array(
						'name' => array(
							'value' => $term->name,
							'mode'  => 'text',
						),
					)
				)['name'];
			}
		}

		return array(
			'posts'           => $posts,
			'paths'           => $paths,
			'terms'           => $terms,
			'has_slug_tables' => TranslatePress::has_slug_tables(),
			'slugs'           => TranslatePress::slug_translations(),
		);
	}

	/**
	 * Text fields of a post's ACF values, walked from the top-level fields through every row, layout,
	 * group and clone (TPI-07, TPI-33). Fields come from their stored reference `_<name>`, never from the
	 * meta key's name; a key without a reference, or whose reference names no field, is left out.
	 *
	 * @param int $post_id Post.
	 * @return array<string, array{value: string, mode: string, path: string}> Meta key => leaf.
	 */
	private function acf_fields( int $post_id ): array {
		if ( ! function_exists( 'acf_get_field' ) ) {
			return array();
		}
		$meta = array();
		foreach ( (array) get_post_meta( $post_id ) as $key => $values ) {
			$meta[ (string) $key ] = maybe_unserialize( is_array( $values ) ? (string) ( $values[0] ?? '' ) : '' );
		}

		$leaves = array();
		foreach ( $meta as $key => $value ) {
			if ( str_starts_with( $key, '_' ) || ! isset( $meta[ '_' . $key ] ) || ! is_string( $meta[ '_' . $key ] ) ) {
				continue;
			}
			$field = function_exists( 'acf_get_field' ) ? acf_get_field( $meta[ '_' . $key ] ) : null;
			if ( ! is_array( $field ) || ( $field['name'] ?? '' ) !== $key || $this->has_parent_field( $field ) ) {
				continue;
			}
			$this->walk( $field, '', (string) $field['name'], $meta, $leaves );
		}
		return $leaves;
	}

	/**
	 * Whether a field sits inside another field.
	 *
	 * @param array<string, mixed> $field Field.
	 */
	private function has_parent_field( array $field ): bool {
		$parent = $field['parent'] ?? 0;
		if ( empty( $parent ) ) {
			return false;
		}
		return function_exists( 'acf_get_field' ) && is_array( acf_get_field( $parent ) );
	}

	/**
	 * Collects the text leaves below a field.
	 *
	 * @param array<string, mixed>                                            $field  Field.
	 * @param string                                                          $prefix Meta key prefix of the field's level.
	 * @param string                                                          $path   Path of the field (`sections.1.quote`).
	 * @param array<string, mixed>                                            $meta   The post's meta, unserialized.
	 * @param array<string, array{value: string, mode: string, path: string}> $leaves Leaves found (by reference).
	 * @param int                                                             $depth  Nesting depth.
	 */
	private function walk( array $field, string $prefix, string $path, array $meta, array &$leaves, int $depth = 0 ): void {
		if ( $depth > 32 ) {
			return;
		}
		$type = (string) ( $field['type'] ?? '' );
		$name = $prefix . (string) ( $field['name'] ?? '' );

		if ( isset( self::TEXT_TYPES[ $type ] ) ) {
			if ( isset( $meta[ $name ] ) && is_string( $meta[ $name ] ) && '' !== $meta[ $name ] ) {
				$leaves[ $name ] = array(
					'value' => $meta[ $name ],
					'mode'  => self::TEXT_TYPES[ $type ],
					'path'  => $path,
				);
			}
			return;
		}

		$subs = isset( $field['sub_fields'] ) && is_array( $field['sub_fields'] ) ? $field['sub_fields'] : ( function_exists( 'acf_get_fields' ) ? (array) acf_get_fields( $field ) : array() );
		switch ( $type ) {
			case 'group':
				foreach ( $subs as $sub ) {
					$this->walk( (array) $sub, $name . '_', $path . '.' . $sub['name'], $meta, $leaves, $depth + 1 );
				}
				break;
			case 'clone':
				$inner = empty( $field['prefix_name'] ) ? $prefix : $name . '_';
				foreach ( $subs as $sub ) {
					$this->walk( (array) $sub, $inner, ( empty( $field['prefix_name'] ) ? substr( $path, 0, (int) strrpos( '.' . $path, '.' ) ) : $path . '.' ) . $sub['name'], $meta, $leaves, $depth + 1 );
				}
				break;
			case 'repeater':
				$rows = isset( $meta[ $name ] ) && is_numeric( $meta[ $name ] ) ? (int) $meta[ $name ] : 0;
				for ( $i = 0; $i < $rows; $i++ ) {
					foreach ( $subs as $sub ) {
						$this->walk( (array) $sub, $name . '_' . $i . '_', $path . '.' . $i . '.' . $sub['name'], $meta, $leaves, $depth + 1 );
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
							$this->walk( (array) $sub, $name . '_' . $i . '_', $path . '.' . $i . '.' . $sub['name'], $meta, $leaves, $depth + 1 );
						}
					}
				}
				break;
		}
	}
}
