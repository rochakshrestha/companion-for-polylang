<?php
/**
 * Replaces media and post references in duplicated content by their translations.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Dup;

defined( 'ABSPATH' ) || exit;

/**
 * Works on the raw content string and never re-serializes blocks, so content in which nothing is
 * replaced comes back byte for byte (DUP-12). Only a block opener whose attributes change is re-encoded.
 *
 * References replaced (docs/specs/dup.md, "References replaced"):
 * - attributes of core media blocks and `core/block` `ref`;
 * - `wp-image-N` classes: in block content only for media IDs mapped from those attributes, in classic
 *   content for any attachment;
 * - `[gallery ids="…"]`;
 * - `<a href>` to a same-site post.
 */
final class ContentTranslator {

	/**
	 * A block opener with attributes. Same shape as WordPress's block parser delimiter, except the
	 * attributes may not cross a `-->` (DUP-15): an opener whose invalid JSON has no `}` before its
	 * own `-->` then matches nothing instead of swallowing the next opener, so it is copied unchanged
	 * and the valid block after it still maps. Valid saved attributes never hold `-->` because
	 * `serialize_block_attributes()` escapes `--`.
	 */
	private const OPENER = '/<!--\s+wp:(?P<name>(?:[a-z][a-z0-9_-]*\/)?[a-z][a-z0-9_-]*)\s+(?P<attrs>\{(?:(?:(?!-->)[^}])++|\}+(?=\})|(?!-->)(?!\}\s+\/?-->).)*+\})\s+\/?-->/s';

	/**
	 * Media attributes per core block. `ids` holds a list.
	 *
	 * @var array<string, string[]>
	 */
	private const MEDIA_ATTRIBUTES = array(
		'core/image'      => array( 'id' ),
		'core/cover'      => array( 'id' ),
		'core/media-text' => array( 'mediaId' ),
		'core/file'       => array( 'id' ),
		'core/video'      => array( 'id' ),
		'core/audio'      => array( 'id' ),
		'core/gallery'    => array( 'ids' ),
	);

	/**
	 * Target language slug.
	 *
	 * @var string
	 */
	private string $lang;

	/**
	 * Media translations found in block attributes: source ID => translation ID.
	 *
	 * @var array<int, int>
	 */
	private array $block_media = array();

	/**
	 * Constructor.
	 *
	 * @param string $lang Target language slug.
	 */
	public function __construct( string $lang ) {
		$this->lang = $lang;
	}

	/**
	 * Translated content.
	 *
	 * @param string $content Source content.
	 */
	public function translate( string $content ): string {
		if ( '' === $content ) {
			return $content;
		}

		$this->block_media = array();
		$has_blocks        = str_contains( $content, '<!-- wp:' );

		if ( $has_blocks ) {
			$content = $this->replace( self::OPENER, array( $this, 'opener' ), $content );
		}
		$content = $this->replace( '/(\bclass\s*=\s*)(["\'])([^"\']*)\2/i', fn( array $m ): string => $this->classes( $m, $has_blocks ), $content );
		$content = $this->replace( '/\[gallery\b[^\]]*\]/i', array( $this, 'gallery_shortcode' ), $content );
		return $this->replace( '/(<a\b[^>]*?\bhref\s*=\s*)(["\'])([^"\']*)\2/i', array( $this, 'link' ), $content );
	}

	/**
	 * Runs preg_replace_callback() and gives back the subject unchanged when PCRE fails (e.g. backtrack limit).
	 *
	 * @param string   $pattern  Pattern.
	 * @param callable $callback Callback.
	 * @param string   $subject  Subject.
	 */
	private function replace( string $pattern, callable $callback, string $subject ): string {
		$result = preg_replace_callback( $pattern, $callback, $subject );
		return is_string( $result ) ? $result : $subject;
	}

	/**
	 * Maps the attributes of one block opener.
	 *
	 * @param array<int|string, string> $m Match.
	 */
	private function opener( array $m ): string {
		$name = str_contains( $m['name'], '/' ) ? $m['name'] : 'core/' . $m['name'];
		if ( 'core/block' !== $name && ! isset( self::MEDIA_ATTRIBUTES[ $name ] ) ) {
			return $m[0];
		}

		$attrs = json_decode( $m['attrs'], true );
		if ( ! is_array( $attrs ) ) {
			return $m[0]; // Invalid JSON: copied unchanged.
		}

		$changed = false;
		if ( 'core/block' === $name ) {
			$ref = isset( $attrs['ref'] ) ? $this->post( $attrs['ref'] ) : null;
			if ( null !== $ref ) {
				$attrs['ref'] = $ref;
				$changed      = true;
			}
		} else {
			foreach ( self::MEDIA_ATTRIBUTES[ $name ] as $key ) {
				if ( ! array_key_exists( $key, $attrs ) ) {
					continue;
				}
				if ( 'ids' === $key ) {
					if ( ! is_array( $attrs[ $key ] ) ) {
						continue;
					}
					foreach ( $attrs[ $key ] as $i => $id ) {
						$tr = $this->media( $id );
						if ( null !== $tr ) {
							$attrs[ $key ][ $i ] = $tr;
							$changed             = true;
						}
					}
					continue;
				}
				$tr = $this->media( $attrs[ $key ] );
				if ( null !== $tr ) {
					$attrs[ $key ] = $tr;
					$changed       = true;
				}
			}
		}

		if ( ! $changed ) {
			return $m[0];
		}

		$start = strpos( $m[0], $m['attrs'] );
		if ( false === $start ) {
			return $m[0];
		}
		return substr_replace( $m[0], serialize_block_attributes( $attrs ), $start, strlen( $m['attrs'] ) );
	}

	/**
	 * Maps `wp-image-N` inside one class attribute.
	 *
	 * @param array<int, string> $m          Match: prefix, quote, class list.
	 * @param bool               $has_blocks Whether the content has blocks.
	 */
	private function classes( array $m, bool $has_blocks ): string {
		if ( ! str_contains( $m[3], 'wp-image-' ) ) {
			return $m[0];
		}
		$classes = $this->replace(
			'/(?<![\w-])wp-image-(\d+)(?![\w-])/',
			function ( array $c ) use ( $has_blocks ): string {
				$id = (int) $c[1];
				$tr = $has_blocks ? ( $this->block_media[ $id ] ?? null ) : $this->media( $id );
				return null === $tr ? $c[0] : 'wp-image-' . $tr;
			},
			$m[3]
		);
		return $m[1] . $m[2] . $classes . $m[2];
	}

	/**
	 * Maps the `ids` of one `[gallery]` shortcode.
	 *
	 * @param array<int, string> $m Match.
	 */
	private function gallery_shortcode( array $m ): string {
		return $this->replace(
			'/(\bids\s*=\s*)(["\'])([^"\']*)\2/i',
			function ( array $a ): string {
				$ids = $this->replace(
					'/\d+/',
					function ( array $d ): string {
						$tr = $this->media( (int) $d[0] );
						return null === $tr ? $d[0] : (string) $tr;
					},
					$a[3]
				);
				return $a[1] . $a[2] . $ids . $a[2];
			},
			$m[0]
		);
	}

	/**
	 * Maps one `<a href>` to a same-site post, keeping its query string and fragment.
	 *
	 * @param array<int, string> $m Match: prefix, quote, URL.
	 */
	private function link( array $m ): string {
		$raw  = $m[3];
		$cut  = strcspn( $raw, '?#' );
		$base = substr( $raw, 0, $cut );
		$rest = substr( $raw, $cut );

		$host = wp_parse_url( html_entity_decode( $base ), PHP_URL_HOST );
		$home = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( ! is_string( $host ) || ! is_string( $home ) || strtolower( $host ) !== strtolower( $home ) ) {
			return $m[0]; // External or relative URL.
		}

		$id = url_to_postid( html_entity_decode( $raw ) );
		if ( $id <= 0 || 'attachment' === get_post_type( $id ) ) {
			return $m[0];
		}
		$tr = $this->post( $id );
		if ( null === $tr ) {
			return $m[0];
		}
		$permalink = get_permalink( $tr );
		if ( ! is_string( $permalink ) || '' === $permalink ) {
			return $m[0];
		}
		return $m[1] . $m[2] . $permalink . $rest . $m[2];
	}

	/**
	 * Translation of an attachment, or null.
	 *
	 * @param mixed $id Attachment ID from the content.
	 */
	private function media( $id ): ?int {
		if ( ! is_int( $id ) || $id <= 0 || 'attachment' !== get_post_type( $id ) ) {
			return null;
		}
		if ( isset( $this->block_media[ $id ] ) ) {
			return $this->block_media[ $id ];
		}
		$tr = $this->translation( $id );
		if ( null !== $tr && 'attachment' === get_post_type( $tr ) ) {
			$this->block_media[ $id ] = $tr;
			return $tr;
		}
		return null;
	}

	/**
	 * Translation of a post or synced pattern, or null.
	 *
	 * @param mixed $id Post ID from the content.
	 */
	private function post( $id ): ?int {
		if ( ! is_int( $id ) || $id <= 0 || ! get_post( $id ) ) {
			return null;
		}
		return $this->translation( $id );
	}

	/**
	 * Translation ID in the target language, or null when there is none.
	 *
	 * @param int $id Source ID.
	 */
	private function translation( int $id ): ?int {
		$tr = pll_get_post( $id, $this->lang );
		$tr = is_numeric( $tr ) ? (int) $tr : 0;
		return $tr > 0 && $tr !== $id ? $tr : null;
	}
}
