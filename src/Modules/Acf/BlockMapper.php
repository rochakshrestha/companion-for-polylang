<?php
/**
 * Maps the IDs in ACF blocks and three core blocks of duplicated content (docs/specs/acf.md, ACF-08 to
 * ACF-11).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Acf;

defined( 'ABSPATH' ) || exit;

/**
 * Works on the raw content string as DUP's `ContentTranslator` does and never re-serializes blocks, so
 * content in which nothing is mapped comes back byte for byte (ACF-11). Only a block opener whose
 * attributes change is re-encoded, with WordPress's own `serialize_block_attributes()`.
 *
 * Mapped (none of them is mapped by DUP):
 * - in a block ACF registered, each `data` value of a relational field, found through its `_K` entry;
 * - `core/query`: the term IDs of `query.taxQuery` (legacy and include/exclude formats), the post IDs of
 *   `query.exclude` and `query.parents`;
 * - `core/latest-posts`: the `id` of each `categories` item;
 * - `core/page-list`: `parentPageID`.
 */
final class BlockMapper {

	/**
	 * A block opener with attributes. Same shape as WordPress's block parser delimiter (and DUP's),
	 * except the attributes may not cross a `-->` (ACF-25): an opener whose invalid JSON has no `}`
	 * before its own `-->` then matches nothing instead of swallowing the next opener, so it is
	 * copied unchanged and the valid block after it still maps. Valid saved attributes never hold
	 * `-->` because `serialize_block_attributes()` escapes `--`.
	 */
	private const OPENER = '/<!--\s+wp:(?P<name>(?:[a-z][a-z0-9_-]*\/)?[a-z][a-z0-9_-]*)\s+(?P<attrs>\{(?:(?:(?!-->)[^}])++|\}+(?=\})|(?!-->)(?!\}\s+\/?-->).)*+\})\s+\/?-->/s';

	/**
	 * Core blocks whose attributes hold IDs.
	 */
	private const CORE = array( 'core/query', 'core/latest-posts', 'core/page-list' );

	/**
	 * ID mapper.
	 *
	 * @var IdMapper
	 */
	private IdMapper $ids;

	/**
	 * Field resolver, or null without ACF.
	 *
	 * @var FieldResolver|null
	 */
	private ?FieldResolver $resolver;

	/**
	 * Target language of the content being mapped.
	 *
	 * @var string
	 */
	private string $lang = '';

	/**
	 * Constructor.
	 *
	 * @param IdMapper           $ids      ID mapper.
	 * @param FieldResolver|null $resolver Field resolver, or null when ACF is not active.
	 */
	public function __construct( IdMapper $ids, ?FieldResolver $resolver ) {
		$this->ids      = $ids;
		$this->resolver = $resolver;
	}

	/**
	 * Sets the field resolver once ACF has loaded after the module booted (ACF-26).
	 *
	 * @param FieldResolver $resolver Field resolver.
	 */
	public function use_resolver( FieldResolver $resolver ): void {
		$this->resolver = $resolver;
	}

	/**
	 * Priority 5: before the default 10, so add-ons receive the mapped content (ACF-11).
	 */
	public function register(): void {
		add_filter( 'cfpll_duplicate_field', array( $this, 'duplicate_field' ), 5, 5 );
	}

	/**
	 * Maps the block IDs of duplicated `post_content`.
	 *
	 * @param mixed $value     Text DUP or BULK would copy.
	 * @param mixed $field     Post field.
	 * @param mixed $source_id Source post ID, unused.
	 * @param mixed $target_id Target post ID, unused.
	 * @param mixed $lang      Target language slug.
	 * @return mixed
	 */
	public function duplicate_field( $value, $field = '', $source_id = 0, $target_id = 0, $lang = '' ) {
		if ( 'post_content' !== $field || ! is_string( $value ) || ! is_string( $lang ) || '' === $lang || ! str_contains( $value, '<!-- wp:' ) ) {
			return $value;
		}
		$this->lang = $lang;
		$this->ids->reset();
		$result = preg_replace_callback( self::OPENER, array( $this, 'opener' ), $value );
		return is_string( $result ) ? $result : $value; // PCRE failure: unchanged.
	}

	/**
	 * Maps the attributes of one block opener.
	 *
	 * @param array<int|string, string> $m Match.
	 */
	private function opener( array $m ): string {
		$name = str_contains( $m['name'], '/' ) ? $m['name'] : 'core/' . $m['name'];
		$core = in_array( $name, self::CORE, true );
		if ( ! $core && ! $this->is_acf_block( $name ) ) {
			return $m[0];
		}

		$attrs = json_decode( $m['attrs'], true );
		if ( ! is_array( $attrs ) ) {
			return $m[0]; // Invalid JSON: copied unchanged.
		}

		if ( 'core/query' === $name ) {
			$mapped = $this->query( $attrs );
		} elseif ( 'core/latest-posts' === $name ) {
			$mapped = $this->latest_posts( $attrs );
		} elseif ( 'core/page-list' === $name ) {
			$mapped = $attrs;
			if ( array_key_exists( 'parentPageID', $attrs ) ) {
				$mapped['parentPageID'] = $this->post( $attrs['parentPageID'] );
			}
		} else {
			$mapped = $this->acf_data( $attrs );
		}

		// Each mapped ID keeps its type, so a strict comparison tells whether anything changed.
		if ( $mapped === $attrs ) {
			return $m[0];
		}
		$start = strpos( $m[0], $m['attrs'] );
		if ( false === $start ) {
			return $m[0];
		}
		return substr_replace( $m[0], serialize_block_attributes( $mapped ), $start, strlen( $m['attrs'] ) );
	}

	/**
	 * Whether ACF registered a block of this name.
	 *
	 * @param string $name Block name.
	 */
	private function is_acf_block( string $name ): bool {
		return null !== $this->resolver && function_exists( 'acf_has_block_type' ) && (bool) acf_has_block_type( $name );
	}

	/**
	 * `core/query`: term IDs in `taxQuery`, post IDs in `exclude` and `parents`.
	 *
	 * @param array<string, mixed> $attrs Block attributes.
	 * @return array<string, mixed>
	 */
	private function query( array $attrs ): array {
		if ( ! isset( $attrs['query'] ) || ! is_array( $attrs['query'] ) ) {
			return $attrs;
		}
		$query = $attrs['query'];
		if ( isset( $query['taxQuery'] ) && is_array( $query['taxQuery'] ) ) {
			$tax = $query['taxQuery'];
			if ( array_key_exists( 'include', $tax ) || array_key_exists( 'exclude', $tax ) ) {
				foreach ( array( 'include', 'exclude' ) as $part ) {
					if ( isset( $tax[ $part ] ) && is_array( $tax[ $part ] ) ) {
						$tax[ $part ] = $this->terms_by_taxonomy( $tax[ $part ] );
					}
				}
			} else {
				$tax = $this->terms_by_taxonomy( $tax );
			}
			$query['taxQuery'] = $tax;
		}
		foreach ( array( 'exclude', 'parents' ) as $key ) {
			if ( isset( $query[ $key ] ) && is_array( $query[ $key ] ) ) {
				foreach ( $query[ $key ] as $i => $id ) {
					$query[ $key ][ $i ] = $this->post( $id );
				}
			}
		}
		$attrs['query'] = $query;
		return $attrs;
	}

	/**
	 * Term IDs of a `{ taxonomy: [ ids ] }` map.
	 *
	 * @param array<mixed> $by_taxonomy Term IDs by taxonomy.
	 * @return array<mixed>
	 */
	private function terms_by_taxonomy( array $by_taxonomy ): array {
		foreach ( $by_taxonomy as $taxonomy => $ids ) {
			if ( ! is_array( $ids ) ) {
				continue;
			}
			foreach ( $ids as $i => $id ) {
				$ids[ $i ] = $this->term( $id );
			}
			$by_taxonomy[ $taxonomy ] = $ids;
		}
		return $by_taxonomy;
	}

	/**
	 * `core/latest-posts`: the `id` of each `categories` item.
	 *
	 * @param array<string, mixed> $attrs Block attributes.
	 * @return array<string, mixed>
	 */
	private function latest_posts( array $attrs ): array {
		if ( ! isset( $attrs['categories'] ) || ! is_array( $attrs['categories'] ) ) {
			return $attrs;
		}
		foreach ( $attrs['categories'] as $i => $item ) {
			if ( is_array( $item ) && array_key_exists( 'id', $item ) ) {
				$attrs['categories'][ $i ]['id'] = $this->term( $item['id'] );
			}
		}
		return $attrs;
	}

	/**
	 * An ACF block's `data` in name format: each value of a relational field, found through its `_K`
	 * entry. Data keyed by field key has no `_K` entries and is left unchanged.
	 *
	 * @param array<string, mixed> $attrs Block attributes.
	 * @return array<string, mixed>
	 */
	private function acf_data( array $attrs ): array {
		if ( null === $this->resolver || ! isset( $attrs['data'] ) || ! is_array( $attrs['data'] ) ) {
			return $attrs;
		}
		$data = $attrs['data'];
		foreach ( $data as $key => $value ) {
			$key = (string) $key;
			if ( str_starts_with( $key, '_' ) || ! FieldResolver::is_field_key( $data[ '_' . $key ] ?? null ) ) {
				continue;
			}
			$field = $this->resolver->field( (string) $data[ '_' . $key ] );
			$kind  = null === $field ? '' : FieldResolver::kind( $field );
			if ( '' === $kind ) {
				continue;
			}
			if ( is_array( $value ) ) {
				foreach ( $value as $i => $item ) {
					$value[ $i ] = FieldResolver::TERM === $kind ? $this->term( $item ) : $this->post( $item );
				}
			} else {
				$value = FieldResolver::TERM === $kind ? $this->term( $value ) : $this->post( $value );
			}
			$data[ $key ] = $value;
		}
		$attrs['data'] = $data;
		return $attrs;
	}

	/**
	 * A post ID mapped with the read rule (ACF-08).
	 *
	 * @param mixed $id Value.
	 * @return mixed
	 */
	private function post( $id ) {
		return $this->ids->post( $id, $this->lang, true );
	}

	/**
	 * A term ID mapped.
	 *
	 * @param mixed $id Value.
	 * @return mixed
	 */
	private function term( $id ) {
		return $this->ids->term( $id, $this->lang );
	}
}
