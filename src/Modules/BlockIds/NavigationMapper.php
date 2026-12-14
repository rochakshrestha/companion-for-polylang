<?php
/**
 * Maps the IDs and URLs of navigation links in duplicated content (docs/specs/block-ids.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\BlockIds;

defined( 'ABSPATH' ) || exit;

/**
 * Rewrites the `id` and `url` attributes of `core/navigation-link` and `core/navigation-submenu` block
 * openers in the `post_content` a copy writes. A link is mapped only when:
 * - its `kind` is `post-type` or `taxonomy`, and its `type` is translated (BLK-04);
 * - its `url` is exactly the link of its `id`, otherwise it is a custom link (BLK-03);
 * - its `id` has a translation in the target language other than itself (BLK-06, BLK-08);
 * - for a post, a logged-in user can read the translation (BLK-12, BLK-13). Terms have no read check.
 *
 * Every other byte is kept: only an opener whose attributes change is re-encoded (BLK-17). `ref`
 * attributes are not followed (BLK-10, BLK-11).
 */
final class NavigationMapper {

	/**
	 * A block opener. The attributes stop at the first `-->`, so an opener with invalid JSON cannot swallow
	 * the next one (BLK-17).
	 */
	private const OPENER = '/<!--\s+wp:(?P<name>(?:[a-z][a-z0-9_-]*\/)?[a-z][a-z0-9_-]*)\s+(?P<attrs>\{(?:(?!-->).)*?\})\s+\/?-->/s';

	/**
	 * The blocks this module maps, with and without the `core/` namespace.
	 */
	private const BLOCKS = array( 'navigation-link', 'navigation-submenu', 'core/navigation-link', 'core/navigation-submenu' );

	/**
	 * Target language of the copy being mapped.
	 *
	 * @var string
	 */
	private string $lang = '';

	/**
	 * Translations looked up during one copy, by `p<id>` or `t<id>` (BLK-18).
	 *
	 * @var array<string, int>
	 */
	private array $translations = array();

	/**
	 * `cfpll_duplicate_field` callback.
	 *
	 * @param mixed $value  Field value.
	 * @param mixed $field  Field name.
	 * @param mixed $source Source post ID.
	 * @param mixed $target Target post ID.
	 * @param mixed $lang   Target language slug.
	 * @return mixed
	 */
	public function filter( $value, $field = '', $source = 0, $target = 0, $lang = '' ) {
		unset( $source, $target );
		if ( 'post_content' !== $field || ! is_string( $value ) || ! is_string( $lang ) || '' === $lang || ! str_contains( $value, 'wp:' ) || ! str_contains( $value, 'navigation-' ) ) {
			return $value;
		}
		$this->lang         = $lang;
		$this->translations = array();
		$out                = preg_replace_callback( self::OPENER, array( $this, 'opener' ), $value );
		$this->translations = array();
		return is_string( $out ) ? $out : $value;
	}

	/**
	 * One block opener, mapped or as it was.
	 *
	 * @param array<int|string, string> $m Match.
	 */
	private function opener( array $m ): string {
		if ( ! in_array( $m['name'], self::BLOCKS, true ) ) {
			return $m[0];
		}
		$attrs = json_decode( $m['attrs'], true );
		if ( ! is_array( $attrs ) || ! isset( $attrs['id'], $attrs['kind'], $attrs['type'], $attrs['url'] ) || ! is_string( $attrs['url'] ) || ! is_string( $attrs['type'] ) ) {
			return $m[0];
		}
		$id = self::id( $attrs['id'] );
		if ( $id <= 0 ) {
			return $m[0];
		}

		$type = $attrs['type'];
		if ( 'post-type' === $attrs['kind'] ) {
			$mapped = $this->post( $id, $type, $attrs['url'] );
		} elseif ( 'taxonomy' === $attrs['kind'] ) {
			$mapped = $this->term( $id, $type, $attrs['url'] );
		} else {
			return $m[0];
		}
		if ( null === $mapped ) {
			return $m[0];
		}

		$attrs['id']  = $mapped[0];
		$attrs['url'] = $mapped[1];
		$start        = (int) strpos( $m[0], $m['attrs'] );
		return substr_replace( $m[0], serialize_block_attributes( $attrs ), $start, strlen( $m['attrs'] ) );
	}

	/**
	 * The translated ID and permalink of a post link, or null to keep the link.
	 *
	 * @param int    $id   Post ID.
	 * @param string $type Post type.
	 * @param string $url  The link's URL.
	 * @return array{int, string}|null
	 */
	private function post( int $id, string $type, string $url ): ?array {
		if ( ! pll_is_translated_post_type( $type ) || ! get_post( $id ) || get_permalink( $id ) !== $url ) {
			return null;
		}
		$key = 'p' . $id;
		if ( ! isset( $this->translations[ $key ] ) ) {
			$this->translations[ $key ] = (int) pll_get_post( $id, $this->lang );
		}
		$translation = $this->translations[ $key ];
		if ( $translation <= 0 || $translation === $id ) {
			return null;
		}
		// The read check applies to a person; WP-CLI, cron and imports map as Polylang's own sync does.
		if ( get_current_user_id() && ! current_user_can( 'read_post', $translation ) ) {
			return null;
		}
		$link = get_permalink( $translation );
		return is_string( $link ) ? array( $translation, $link ) : null;
	}

	/**
	 * The translated ID and link of a term link, or null to keep the link.
	 *
	 * @param int    $id       Term ID.
	 * @param string $taxonomy Taxonomy.
	 * @param string $url      The link's URL.
	 * @return array{int, string}|null
	 */
	private function term( int $id, string $taxonomy, string $url ): ?array {
		if ( ! pll_is_translated_taxonomy( $taxonomy ) ) {
			return null;
		}
		$link = get_term_link( $id, $taxonomy );
		if ( ! is_string( $link ) || $link !== $url ) {
			return null;
		}
		$key = 't' . $id;
		if ( ! isset( $this->translations[ $key ] ) ) {
			$this->translations[ $key ] = (int) pll_get_term( $id, $this->lang );
		}
		$translation = $this->translations[ $key ];
		if ( $translation <= 0 || $translation === $id ) {
			return null;
		}
		$link = get_term_link( $translation, $taxonomy );
		return is_string( $link ) ? array( $translation, $link ) : null;
	}

	/**
	 * A positive ID from a number or a digit string (decision 6), else 0.
	 *
	 * @param mixed $value Attribute value.
	 */
	private static function id( $value ): int {
		if ( is_int( $value ) ) {
			return $value;
		}
		return is_string( $value ) && '' !== $value && ctype_digit( $value ) ? (int) $value : 0;
	}
}
