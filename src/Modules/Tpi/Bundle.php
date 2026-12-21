<?php
/**
 * Everything an import run writes, as data: built by `run` and `export`, read by `apply` and the bundle
 * screen (docs/specs/tp-import-bundle.md, TPI-25 to TPI-28).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Tpi;

use CompanionForPolylang\Options;
use CompanionForPolylang\Polylang\Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * The body holds, for each source post, what `run` would write in each language: fields, meta values,
 * slug, terms and misses; plus the terms, the slug bases, the pagination words and the URL changes. `run`
 * builds a body and writes it at once, so `run` and `apply` write through the same code (TPI-26).
 *
 * Collections of IDs are lists of objects, never maps keyed by ID, so a decoded body encodes back to the
 * same text and its checksum can be checked.
 */
final class Bundle {

	/**
	 * Format version.
	 */
	public const FORMAT = 1;

	/**
	 * JSON flags of the file and of the checksum.
	 */
	private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

	/**
	 * Builds the body from a plan and what the TranslatePress context returned.
	 *
	 * @param Plan                 $plan      Plan.
	 * @param array<string, mixed> $extracted Child results.
	 * @param bool                 $no_meta   Whether custom fields are left out.
	 * @param string               $seo       Active SEO plugin (rankmath|yoast|'').
	 * @return array<string, mixed>
	 */
	public static function body( Plan $plan, array $extracted, bool $no_meta, string $seo ): array {
		$terms = array();
		foreach ( $plan->terms as $term_id ) {
			$term = get_term( $term_id );
			if ( ! $term instanceof \WP_Term ) {
				continue;
			}
			$meta         = self::term_meta( $term, $no_meta );
			$translations = array();
			foreach ( $plan->locales as $locale => $lang ) {
				$result      = $extracted['terms'][ (string) $term_id ][ $locale ] ?? null;
				$translation = array(
					'name' => is_array( $result ) && ! empty( $result['translated'] ) ? (string) $result['value'] : $term->name,
					'slug' => rawurldecode( $plan->term_slug( $term, $locale ) ),
				);
				if ( is_array( $result ) && isset( $result['description'] ) && is_array( $result['description'] ) && ! empty( $result['description']['translated'] ) ) {
					$translation['description'] = (string) ( $result['description']['value'] ?? $term->description );
				}
				$overrides = self::translated_term_meta( $meta, $result );
				if ( array() !== $overrides ) {
					$translation['meta'] = $overrides;
				}
				$translations[ $lang ] = $translation;
			}
			$terms[] = array(
				'id'           => (int) $term->term_id,
				'taxonomy'     => $term->taxonomy,
				'slug'         => $term->slug,
				'source_slug'  => $plan->source_term_slug( $term ),
				'parent'       => (int) $term->parent,
				'meta'         => $meta,
				'translations' => $translations,
			);
		}

		$posts  = array();
		$misses = array();
		foreach ( $plan->posts as $post_id ) {
			$source = get_post( $post_id );
			if ( ! $source instanceof \WP_Post ) {
				continue;
			}
			$attached = array();
			foreach ( get_object_taxonomies( $source->post_type ) as $taxonomy ) {
				if ( 'language' === $taxonomy || 'post_translations' === $taxonomy ) {
					continue;
				}
				$ids = wp_get_object_terms( $source->ID, $taxonomy, array( 'fields' => 'ids' ) );
				if ( is_array( $ids ) ) {
					$attached[ $taxonomy ] = array_map( 'intval', $ids );
				}
			}
			$paths        = (array) ( $extracted['paths'][ (string) $source->ID ] ?? array() );
			$translations = array();
			foreach ( $plan->locales as $locale => $lang ) {
				$fields      = (array) ( $extracted['posts'][ (string) $source->ID ][ $locale ] ?? array() );
				$post_misses = self::misses( $fields, $paths, $seo );
				if ( ! $no_meta && ! Options::is_module_enabled( 'acf' ) ) {
					// With the ACF module off, relational values stay in the source language: list them too (TPI-48).
					$post_misses = array_merge( $post_misses, self::relational_misses( $source ) );
				}
				$translations[ $lang ] = array(
					'post_title'   => self::value( $fields, 'post_title', $source->post_title ),
					'post_content' => self::value( $fields, 'post_content', $source->post_content ),
					'post_excerpt' => self::value( $fields, 'post_excerpt', $source->post_excerpt ),
					'slug'         => $plan->post_slug( $source, $locale ),
					'meta'         => self::meta( $source, $fields, $no_meta, $seo ),
					'misses'       => $post_misses,
				);
				foreach ( $post_misses as $miss ) {
					$misses[] = array(
						'source' => (int) $source->ID,
						'lang'   => $lang,
						'path'   => $miss['path'],
						'text'   => $miss['text'],
						'reason' => (string) ( $miss['reason'] ?? '' ),
					);
				}
			}
			$posts[] = array(
				'id'                => (int) $source->ID,
				'post_type'         => $source->post_type,
				'post_name'         => $source->post_name,
				'post_modified_gmt' => $source->post_modified_gmt,
				'post_modified'     => $source->post_modified,
				'post_status'       => $source->post_status,
				'post_author'       => (int) $source->post_author,
				'menu_order'        => (int) $source->menu_order,
				'post_date'         => $source->post_date,
				'post_date_gmt'     => $source->post_date_gmt,
				'comment_status'    => $source->comment_status,
				'ping_status'       => $source->ping_status,
				'post_password'     => $source->post_password,
				'post_mime_type'    => $source->post_mime_type,
				'post_parent'       => (int) $source->post_parent,
				'terms'             => $attached,
				'translations'      => $translations,
			);
		}

		return array(
			'default'     => (string) $plan->polylang->default_language(),
			'locales'     => $plan->locales,
			'no_meta'     => $no_meta,
			'seo'         => $seo,
			'terms'       => $terms,
			'posts'       => $posts,
			'bases'       => $plan->bases,
			'pagination'  => $plan->pagination,
			'url_changes' => $plan->url_changes,
			'misses'      => $misses,
		);
	}

	/**
	 * A field's value: translated or the source's (TPI-09).
	 *
	 * @param array<mixed> $fields   Fields.
	 * @param string       $name     Field.
	 * @param string       $fallback Source value.
	 */
	private static function value( array $fields, string $name, string $fallback ): string {
		return isset( $fields[ $name ]['value'] ) && is_string( $fields[ $name ]['value'] ) ? $fields[ $name ]['value'] : $fallback;
	}

	/**
	 * The relational ACF values of a source post that stay in the source language because the ACF
	 * module is off (TPI-48): one row per non-empty field, with its field path and its IDs as text,
	 * cut to 200 characters.
	 *
	 * @param \WP_Post $source Source.
	 * @return list<array{path: string, text: string, reason: string}>
	 */
	private static function relational_misses( \WP_Post $source ): array {
		$out = array();
		foreach ( AcfFields::relational( $source->ID ) as $key => $path ) {
			$text = self::relational_text( get_post_meta( $source->ID, $key, true ) );
			if ( '' === $text ) {
				continue;
			}
			$out[] = array(
				'path'   => 'acf:' . $path,
				'text'   => substr( $text, 0, 200 ),
				'reason' => 'acf-relational',
			);
		}
		return $out;
	}

	/**
	 * A relational value as text: the ID, or the IDs of a gallery, relationship or taxonomy value,
	 * comma-separated.
	 *
	 * @param mixed $value Stored value.
	 */
	private static function relational_text( $value ): string {
		if ( is_array( $value ) ) {
			$ids = array();
			foreach ( $value as $item ) {
				if ( is_object( $item ) && isset( $item->ID ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ACF object.
					$ids[] = (string) $item->ID; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ACF object.
				} elseif ( is_scalar( $item ) ) {
					$ids[] = (string) $item;
				}
			}
			return implode( ',', $ids );
		}
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * The misses of one post in one language, each with its field path (TPI-35).
	 *
	 * @param array<mixed>          $fields Fields.
	 * @param array<string, string> $paths  ACF meta key => field path.
	 * @param string                $seo    Active SEO plugin.
	 * @return list<array{path: string, text: string}>
	 */
	private static function misses( array $fields, array $paths, string $seo ): array {
		$seo_keys = array(
			'rankmath' => array(
				'seo:title'       => 'rank_math_title',
				'seo:description' => 'rank_math_description',
			),
			'yoast'    => array(
				'seo:title'       => '_yoast_wpseo_title',
				'seo:description' => '_yoast_wpseo_metadesc',
			),
		);
		$out      = array();
		foreach ( $fields as $name => $field ) {
			if ( ! is_array( $field ) || empty( $field['misses'] ) || ! is_array( $field['misses'] ) ) {
				continue;
			}
			$name = (string) $name;
			foreach ( $field['misses'] as $miss ) {
				if ( ! is_array( $miss ) ) {
					continue;
				}
				if ( str_starts_with( $name, 'meta:' ) ) {
					$key  = substr( $name, 5 );
					$path = 'acf:' . ( $paths[ $key ] ?? $key );
				} elseif ( str_starts_with( $name, 'seo:' ) ) {
					$path = $seo_keys[ $seo ][ $name ] ?? $name;
				} elseif ( 'post_content' === $name ) {
					$path = 'post_content:' . (int) ( $miss['position'] ?? 0 );
				} else {
					$path = $name;
				}
				$out[] = array(
					'path' => $path,
					'text' => (string) ( $miss['text'] ?? '' ),
				);
			}
		}
		return $out;
	}

	/**
	 * The meta values a translation gets: the source's, with translated ACF values and literal SEO values
	 * (TPI-07, TPI-08). Each key holds the list of its values.
	 *
	 * @param \WP_Post     $source  Source.
	 * @param array<mixed> $fields  Fields.
	 * @param bool         $no_meta Whether custom fields are left out.
	 * @param string       $seo     Active SEO plugin.
	 * @return array<string, list<mixed>>
	 */
	private static function meta( \WP_Post $source, array $fields, bool $no_meta, string $seo ): array {
		$out = array();
		foreach ( (array) get_post_meta( $source->ID ) as $key => $values ) {
			$key = (string) $key;
			if ( ! self::copied( $key ) || ( $no_meta && ! is_protected_meta( $key, 'post' ) ) ) {
				continue;
			}
			$values = array_values( array_map( static fn( $value ) => maybe_unserialize( (string) $value ), (array) $values ) );
			if ( '_wp_page_template' !== $key && isset( $fields[ 'meta:' . $key ]['value'] ) && 1 === count( $values ) ) {
				$values = array( (string) $fields[ 'meta:' . $key ]['value'] );
			}
			$out[ $key ] = $values;
		}
		if ( $no_meta ) {
			return $out;
		}
		$keys = array(
			'rankmath' => array( 'rank_math_title', 'rank_math_description' ),
			'yoast'    => array( '_yoast_wpseo_title', '_yoast_wpseo_metadesc' ),
		);
		if ( isset( $keys[ $seo ] ) ) {
			foreach ( array(
				'seo:title'       => $keys[ $seo ][0],
				'seo:description' => $keys[ $seo ][1],
			) as $field => $key ) {
				if ( ! empty( $fields[ $field ]['translated'] ) && isset( $fields[ $field ]['value'] ) ) {
					$out[ $key ] = array( (string) $fields[ $field ]['value'] );
				}
			}
		}
		return $out;
	}

	/**
	 * A source term's custom fields copied to its translations: the same keys as post meta, with
	 * Polylang's term sync keys and cache keys left out. Rank Math and Yoast term SEO titles and
	 * descriptions are included (TranslatePress kept them on the source term).
	 *
	 * @param \WP_Term $term    Source term.
	 * @param bool     $no_meta Whether custom fields are left out.
	 * @return array<string, list<mixed>>
	 */
	private static function term_meta( \WP_Term $term, bool $no_meta ): array {
		$out = array();
		foreach ( (array) get_term_meta( $term->term_id ) as $key => $values ) {
			$key = (string) $key;
			if ( ! self::copied( $key ) || ( $no_meta && ! is_protected_meta( $key, 'term' ) ) ) {
				continue;
			}
			$out[ $key ] = array_values( array_map( static fn( $value ) => maybe_unserialize( (string) $value ), (array) $values ) );
		}
		return $out;
	}

	/**
	 * Term meta values a translated term gets instead of the source's: only the SEO title and
	 * description keys whose text TranslatePress printed translated (TPI-11). Other term meta stays
	 * as copied.
	 *
	 * @param array<string, list<mixed>> $source Source term meta.
	 * @param mixed                      $result Child translation result for one locale.
	 * @return array<string, list<mixed>>
	 */
	private static function translated_term_meta( array $source, $result ): array {
		if ( ! is_array( $result ) || ! isset( $result['meta'] ) || ! is_array( $result['meta'] ) ) {
			return array();
		}
		$out = array();
		foreach ( $result['meta'] as $key => $translation ) {
			$key = (string) $key;
			if ( ! array_key_exists( $key, $source ) || ! is_array( $translation ) || empty( $translation['translated'] ) ) {
				continue;
			}
			$out[ $key ] = array( (string) ( $translation['value'] ?? '' ) );
		}
		return $out;
	}

	/**
	 * Whether a meta key is copied to translations, and may be in a bundle (TPI-07, TPI-28).
	 *
	 * @param string $key Meta key.
	 */
	public static function copied( string $key ): bool {
		return ! in_array( $key, Writer::SKIPPED_META, true )
			&& ! str_starts_with( $key, '_pll_' )
			&& ! str_starts_with( $key, '_cfpll_' )
			&& ! str_starts_with( $key, '_oembed_' )
			&& ! str_starts_with( $key, '_transient' );
	}

	/**
	 * The file's text: the header, then the body.
	 *
	 * @param array<string, mixed> $body      Body.
	 * @param Adapter              $polylang  Polylang.
	 * @param string               $companion Companion version.
	 */
	public static function encode( array $body, Adapter $polylang, string $companion ): string {
		$languages = array();
		$names     = $polylang->language_names();
		foreach ( $polylang->language_wp_locales() as $slug => $locale ) {
			$languages[] = array(
				'slug'   => (string) $slug,
				'locale' => (string) $locale,
				'name'   => (string) ( $names[ $slug ] ?? $slug ),
			);
		}
		$file = array(
			'format'    => self::FORMAT,
			'companion' => $companion,
			'home'      => home_url(),
			'time'      => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'languages' => $languages,
			'checksum'  => hash( 'sha256', (string) wp_json_encode( $body, self::JSON_FLAGS ) ),
			'body'      => $body,
		);
		return (string) wp_json_encode( $file, self::JSON_FLAGS | JSON_PRETTY_PRINT );
	}

	/**
	 * Reads a bundle's text and checks it (TPI-28). Nothing is written.
	 *
	 * @param string  $text     File text.
	 * @param Adapter $polylang Polylang of the site the bundle is applied to.
	 * @return array<string, mixed>|\WP_Error The file (header and body), or why it is refused.
	 */
	public static function read( string $text, Adapter $polylang ) {
		$file = json_decode( $text, true );
		if ( ! is_array( $file ) ) {
			return new \WP_Error( 'cfpll_tpi_bundle_json', __( 'The bundle is not valid JSON.', 'companion-for-polylang' ) );
		}
		if ( self::FORMAT !== ( $file['format'] ?? null ) ) {
			/* translators: %s: format version found. */
			return new \WP_Error( 'cfpll_tpi_bundle_version', sprintf( __( 'The bundle\'s format version is %s; this version of Companion reads format version 1.', 'companion-for-polylang' ), is_scalar( $file['format'] ?? null ) ? (string) $file['format'] : '-' ) );
		}
		$body = $file['body'] ?? null;
		if ( ! is_array( $body ) || ! is_string( $file['checksum'] ?? null ) || ! hash_equals( $file['checksum'], hash( 'sha256', (string) wp_json_encode( $body, self::JSON_FLAGS ) ) ) ) {
			return new \WP_Error( 'cfpll_tpi_bundle_checksum', __( 'The bundle\'s checksum does not match its body: it was changed or cut after the export.', 'companion-for-polylang' ) );
		}
		$problem = self::check_body( $body, $polylang );
		return null === $problem ? $file : new \WP_Error( 'cfpll_tpi_bundle_content', $problem );
	}

	/**
	 * Checks the body's languages, post types, taxonomies and meta keys.
	 *
	 * @param array<string, mixed> $body     Body.
	 * @param Adapter              $polylang Polylang.
	 * @return string|null Why the body is refused, or null.
	 */
	private static function check_body( array $body, Adapter $polylang ): ?string {
		$languages = $polylang->language_wp_locales();
		$locales   = $body['locales'] ?? null;
		if ( ! is_array( $locales ) || ! is_array( $body['posts'] ?? null ) || ! is_array( $body['terms'] ?? null ) ) {
			return __( 'The bundle has no languages, posts or terms.', 'companion-for-polylang' );
		}
		foreach ( $locales as $lang ) {
			if ( ! is_string( $lang ) || ! isset( $languages[ $lang ] ) ) {
				/* translators: %s: language slug. */
				return sprintf( __( 'The bundle\'s language %s is not a Polylang language on this site.', 'companion-for-polylang' ), is_scalar( $lang ) ? (string) $lang : '-' );
			}
		}
		foreach ( $body['terms'] as $term ) {
			$taxonomy = is_array( $term ) ? (string) ( $term['taxonomy'] ?? '' ) : '';
			if ( ! taxonomy_exists( $taxonomy ) || ! $polylang->is_translated_taxonomy( $taxonomy ) ) {
				/* translators: %s: taxonomy. */
				return sprintf( __( 'The bundle\'s taxonomy %s is not translated in Polylang on this site.', 'companion-for-polylang' ), $taxonomy );
			}
			foreach ( array_keys( (array) ( $term['meta'] ?? array() ) ) as $key ) {
				$key = (string) $key;
				if ( ! self::copied( $key ) ) {
					/* translators: %s: meta key. */
					return sprintf( __( 'The bundle holds the meta key %s, which an import never writes.', 'companion-for-polylang' ), $key );
				}
			}
		}
		foreach ( $body['posts'] as $post ) {
			$type = is_array( $post ) ? (string) ( $post['post_type'] ?? '' ) : '';
			if ( ! post_type_exists( $type ) || ! $polylang->is_translated_post_type( $type ) ) {
				/* translators: %s: post type. */
				return sprintf( __( 'The bundle\'s post type %s is not translated in Polylang on this site.', 'companion-for-polylang' ), $type );
			}
			foreach ( (array) ( $post['translations'] ?? array() ) as $lang => $translation ) {
				if ( ! isset( $languages[ (string) $lang ] ) || ! is_array( $translation ) ) {
					/* translators: %s: language slug. */
					return sprintf( __( 'The bundle\'s language %s is not a Polylang language on this site.', 'companion-for-polylang' ), (string) $lang );
				}
				foreach ( array_keys( (array) ( $translation['meta'] ?? array() ) ) as $key ) {
					$key = (string) $key;
					if ( ! self::copied( $key ) && Writer::LEGACY_META !== $key ) {
						/* translators: %s: meta key. */
						return sprintf( __( 'The bundle holds the meta key %s, which an import never writes.', 'companion-for-polylang' ), $key );
					}
				}
			}
		}
		return null;
	}

	/**
	 * Writes a file readable by its owner only (mode 0600), creating its folder.
	 *
	 * @param string $path    File.
	 * @param string $content Content.
	 * @return string|null Why it could not be written, or null.
	 */
	public static function write_private( string $path, string $content ): ?string {
		$dir = dirname( $path );
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			/* translators: %s: folder. */
			return sprintf( __( 'The folder %s does not exist and could not be created.', 'companion-for-polylang' ), $dir );
		}
		if ( ! wp_is_writable( $dir ) ) {
			/* translators: %s: folder. */
			return sprintf( __( 'The folder %s is not writable.', 'companion-for-polylang' ), $dir );
		}
		$temp = tempnam( $dir, 'cfpll-tpi-' ); // Created with mode 0600.
		if ( false === $temp ) {
			/* translators: %s: folder. */
			return sprintf( __( 'The folder %s is not writable.', 'companion-for-polylang' ), $dir );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.rename_rename -- A file the command was asked to write, outside the site's files.
		if ( false === file_put_contents( $temp, $content ) || ! rename( $temp, $path ) ) {
			wp_delete_file( $temp );
			/* translators: %s: file. */
			return sprintf( __( 'The file %s could not be written.', 'companion-for-polylang' ), $path );
		}
		chmod( $path, 0600 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		return null;
	}

	/**
	 * A compact summary of misses for the run/export output and `--misses-summary`: counts by field type,
	 * expected versus unexpected rows (ACF relational rows when the ACF module is off are expected), and
	 * the most frequent source strings with their languages (TPI-35).
	 *
	 * @param list<array{source?: int, lang?: string, path?: string, text?: string, reason?: string}> $misses Misses.
	 * @return list<string>
	 */
	public static function misses_summary( array $misses ): array {
		if ( array() === $misses ) {
			return array();
		}
		$types    = array();
		$texts    = array();
		$expected = 0;
		$other    = 0;
		foreach ( $misses as $miss ) {
			$path   = (string) ( $miss['path'] ?? '' );
			$reason = (string) ( $miss['reason'] ?? '' );
			if ( str_starts_with( $path, 'acf:' ) ) {
				$type = 'acf';
			} elseif ( str_starts_with( $path, 'post_content' ) ) {
				$type = 'post_content';
			} elseif ( in_array( $path, array( 'post_title', 'post_excerpt' ), true ) ) {
				$type = $path;
			} elseif ( preg_match( '/^(?:rank_math_|_?yoast|wpseo)/i', $path ) ) {
				$type = 'seo';
			} else {
				$type = '' === $path ? 'other' : $path;
			}
			$types[ $type ] = ( $types[ $type ] ?? 0 ) + 1;
			if ( 'acf-relational' === $reason ) {
				++$expected;
			} else {
				++$other;
			}
			$text = trim( (string) preg_replace( '/\s+/u', ' ', (string) ( $miss['text'] ?? '' ) ) );
			if ( '' === $text ) {
				continue;
			}
			$key = mb_substr( $text, 0, 200 );
			if ( ! isset( $texts[ $key ] ) ) {
				$texts[ $key ] = array(
					'count' => 0,
					'langs' => array(),
					'types' => array(),
				);
			}
			++$texts[ $key ]['count'];
			$texts[ $key ]['langs'][ (string) ( $miss['lang'] ?? '' ) ] = true;
			$texts[ $key ]['types'][ $type ]                            = true;
		}
		ksort( $types );
		$lines = array();
		$parts = array();
		foreach ( $types as $type => $count ) {
			$parts[] = $type . ': ' . $count;
		}
		/* translators: %s: comma-separated field type counts, such as "post_content: 2, acf: 1". */
		$lines[] = sprintf( __( 'By field: %s', 'companion-for-polylang' ), implode( ', ', $parts ) );
		if ( $expected > 0 ) {
			$lines[] = sprintf(
				/* translators: %d: number of expected relational ACF misses. */
				_n( 'Expected: %d relational ACF value kept because the ACF module is off.', 'Expected: %d relational ACF values kept because the ACF module is off.', $expected, 'companion-for-polylang' ),
				$expected
			);
		}
		if ( $other > 0 ) {
			/* translators: %d: number of misses to review. */
			$lines[] = sprintf( _n( 'Unexpected: %d untranslated field to review.', 'Unexpected: %d untranslated fields to review.', $other, 'companion-for-polylang' ), $other );
		}
		uasort(
			$texts,
			static function ( array $a, array $b ): int {
				$order = $b['count'] <=> $a['count'];
				return 0 !== $order ? $order : strcmp( (string) array_key_first( $a['langs'] ), (string) array_key_first( $b['langs'] ) );
			}
		);
		$shown = 0;
		foreach ( $texts as $text => $info ) {
			if ( ++$shown > 10 ) {
				break;
			}
			$langs = array_keys( $info['langs'] );
			sort( $langs );
			$type_list = array_keys( $info['types'] );
			sort( $type_list );
			$lines[] = sprintf(
				/* translators: 1: source string, 2: count, 3: comma-separated languages, 4: comma-separated field types. */
				__( '"%1$s" ×%2$d (%3$s; %4$s)', 'companion-for-polylang' ),
				$text,
				(int) $info['count'],
				implode( ', ', $langs ),
				implode( ', ', $type_list )
			);
		}
		if ( count( $texts ) > 10 ) {
			/* translators: %d: number of additional distinct source strings. */
			$lines[] = sprintf( _n( 'and %d more distinct string in the detailed file.', 'and %d more distinct strings in the detailed file.', count( $texts ) - 10, 'companion-for-polylang' ), count( $texts ) - 10 );
		}
		return $lines;
	}

	/**
	 * The misses of a decoded body, typed.
	 *
	 * @param mixed $rows Rows.
	 * @return list<array{source: int, lang: string, path: string, text: string, reason: string}>
	 */
	public static function miss_list( $rows ): array {
		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) ) {
				$out[] = array(
					'source' => (int) ( $row['source'] ?? 0 ),
					'lang'   => (string) ( $row['lang'] ?? '' ),
					'path'   => (string) ( $row['path'] ?? '' ),
					'text'   => (string) ( $row['text'] ?? '' ),
					'reason' => (string) ( $row['reason'] ?? '' ),
				);
			}
		}
		return $out;
	}

	/**
	 * Writes the misses as CSV: source post ID, language, field path, source text cut to 200 characters (TPI-35).
	 *
	 * @param list<array{source: int, lang: string, path: string, text: string, reason?: string}> $misses Misses.
	 */
	public static function misses_csv( array $misses ): string {
		$handle = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- In memory.
		if ( false === $handle ) {
			return '';
		}
		fputcsv( $handle, array( 'source', 'language', 'field', 'text' ), ',', '"', '\\' );
		foreach ( $misses as $miss ) {
			$text = trim( (string) preg_replace( '/\s+/u', ' ', $miss['text'] ) );
			fputcsv( $handle, array( (string) $miss['source'], $miss['lang'], $miss['path'], mb_substr( $text, 0, 200 ) ), ',', '"', '\\' );
		}
		rewind( $handle );
		$csv = (string) stream_get_contents( $handle );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $csv;
	}
}
