<?php
/**
 * XLIFF 1.2 export (docs/specs/xliff.md, XLIFF-01 to XLIFF-03, XLIFF-12).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Xliff;

defined( 'ABSPATH' ) || exit;

/**
 * Builds one XLIFF 1.2 document for the title, content, excerpt and allow-listed custom fields of the
 * posts of one language. It only reads, and the document depends on nothing but the stored posts and
 * settings (no dates, no random ids), so the same input always gives the same bytes (XLIFF-12).
 */
final class Exporter {

	/**
	 * The fields that always travel, in document order, as unit field name => post property.
	 */
	public const FIELDS = array(
		'title'   => 'post_title',
		'content' => 'post_content',
		'excerpt' => 'post_excerpt',
	);

	/**
	 * Exports posts of a language as one XLIFF 1.2 document.
	 *
	 * @param string     $source   Source language slug.
	 * @param string     $target   Target language slug.
	 * @param int[]|null $post_ids Restrict to these posts, or null for every post of the source language.
	 */
	public static function export( string $source, string $target, ?array $post_ids = null ): string {
		$posts = self::posts( $source, $post_ids );
		$meta  = XliffModule::meta_keys();
		$body  = '';
		foreach ( $posts as $post ) {
			$id = (int) $post->ID;
			foreach ( self::FIELDS as $field => $property ) {
				$body .= self::unit( $id, $field, (string) $post->$property );
			}
			foreach ( $meta as $key ) {
				if ( metadata_exists( 'post', $id, $key ) ) {
					$value = get_post_meta( $id, $key, true );
					$body .= self::unit( $id, $key, is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value ) );
				}
			}
		}

		return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
			. '<xliff version="1.2" xmlns="urn:oasis:names:tc:xliff:document:1.2">' . "\n"
			. '<file source-language="' . self::escape( $source ) . '" target-language="' . self::escape( $target )
			. '" datatype="plaintext" original="' . self::escape( implode( ',', array_map( 'strval', wp_list_pluck( $posts, 'ID' ) ) ) ) . '">' . "\n"
			. "<body>\n" . $body . "</body>\n</file>\n</xliff>\n";
	}

	/**
	 * The posts of a language in translated post types, by ID. Attachments have their own module
	 * (MEDIA), so they are left out.
	 *
	 * @param string     $source   Source language slug.
	 * @param int[]|null $post_ids Restrict to these IDs.
	 * @return \WP_Post[]
	 */
	private static function posts( string $source, ?array $post_ids ): array {
		$types = array();
		foreach ( get_post_types( array(), 'names' ) as $type ) {
			if ( 'attachment' !== $type && pll_is_translated_post_type( $type ) ) {
				$types[] = $type;
			}
		}
		if ( array() === $types ) {
			return array();
		}
		$args = array(
			'post_type'      => $types,
			'post_status'    => array( 'publish', 'future', 'draft', 'pending', 'private' ),
			'posts_per_page' => -1,
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'lang'           => $source,
		);
		if ( null !== $post_ids ) {
			$args['post__in'] = array_values( array_filter( array_map( 'intval', $post_ids ) ) );
			if ( array() === $args['post__in'] ) {
				return array();
			}
		}
		$found = get_posts( $args );
		return array_values(
			array_filter(
				is_array( $found ) ? $found : array(),
				static fn( $post ): bool => $post instanceof \WP_Post
					&& current_user_can( 'read_post', $post->ID )
					&& ( '' === $post->post_password || current_user_can( 'edit_post', $post->ID ) )
			)
		);
	}

	/**
	 * One trans-unit whose target starts empty. A value that is not valid UTF-8 becomes an empty
	 * source/target pair, so the document stays well-formed (edge case in the spec).
	 *
	 * @param int    $post  Post ID.
	 * @param string $field Field name.
	 * @param string $value Field value.
	 */
	private static function unit( int $post, string $field, string $value ): string {
		$value = 1 === preg_match( '//u', $value ) ? $value : '';
		return '<trans-unit id="' . self::escape( $post . ':' . $field ) . '"><source>' . self::escape( $value )
			. '</source><target></target></trans-unit>' . "\n";
	}

	/**
	 * Escapes text and attribute values for XML.
	 *
	 * @param string $value Value.
	 */
	private static function escape( string $value ): string {
		return htmlspecialchars( $value, ENT_QUOTES | ENT_XML1, 'UTF-8' );
	}
}
