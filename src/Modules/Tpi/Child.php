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
	 * Whether a visible original has a dictionary row that translates it to itself, per locale.
	 *
	 * @var array<string, array<string, bool>>
	 */
	private array $identity = array();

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
			Renderer::to_file( $in, $args[2] ?? '' );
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
		$locales        = array_keys( (array) ( $request['locales'] ?? array() ) );
		$default_locale = (string) ( $request['default'] ?? '' );
		$seo            = (array) ( $request['seo'] ?? array() );
		$meta           = ! empty( $request['meta'] );
		$titles         = ! empty( $request['titles'] );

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
			foreach ( $meta ? AcfFields::text( $post->ID ) : array() as $key => $leaf ) {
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
						'raw'   => true, // A head prints them as they are, not texturized (TPI-42).
					);
				}
			}
			$fields = array_filter( $fields, static fn( array $field ): bool => '' !== trim( (string) $field['value'] ) );

			foreach ( $locales as $locale ) {
				$translator                             = new ContentTranslator( static fn( string $html ): string => TranslatePress::translate( $html, (string) $locale ) );
				$translated                             = $translator->translate( $fields );
				$posts[ (string) $post->ID ][ $locale ] = $this->drop_identity_misses( $translated, $default_locale, (string) $locale );
			}
		}

		$terms = array();
		foreach ( (array) ( $request['terms'] ?? array() ) as $id ) {
			$term = get_term( (int) $id );
			if ( ! $term instanceof \WP_Term ) {
				continue;
			}
			$term_fields = array(
				'name' => array(
					'value' => $term->name,
					'mode'  => 'text',
				),
			);
			if ( '' !== trim( $term->description ) ) {
				$term_fields['description'] = array(
					'value' => $term->description,
					'mode'  => 'html',
				);
			}
			if ( $meta ) {
				foreach ( self::term_seo_keys() as $key ) {
					$value = get_term_meta( $term->term_id, $key, true );
					if ( is_string( $value ) && '' !== trim( $value ) ) {
						$term_fields[ 'meta:' . $key ] = array(
							'value' => $value,
							'mode'  => 'text',
							'raw'   => true,
						);
					}
				}
			}
			foreach ( $locales as $locale ) {
				$translator = new ContentTranslator( static fn( string $html ): string => TranslatePress::translate( $html, (string) $locale ) );
				$translated = $this->drop_identity_misses( $translator->translate( $term_fields ), $default_locale, (string) $locale );
				$result     = $translated['name'];
				if ( isset( $translated['description'] ) ) {
					$result['description'] = $translated['description'];
				}
				$result['meta'] = array();
				foreach ( self::term_seo_keys() as $key ) {
					if ( isset( $translated[ 'meta:' . $key ] ) ) {
						$result['meta'][ $key ] = $translated[ 'meta:' . $key ];
					}
				}
				$terms[ (string) $term->term_id ][ $locale ] = $result;
			}
		}

		$printed = array();
		foreach ( (array) ( $request['printed'] ?? array() ) as $key => $head ) {
			$locale = (string) ( $head['locale'] ?? '' );
			$fields = array();
			foreach ( array( 'title', 'description' ) as $name ) {
				if ( '' !== (string) ( $head[ $name ] ?? '' ) ) {
					$fields[ $name ] = array(
						'value' => (string) $head[ $name ],
						'mode'  => 'text',
						'raw'   => true,
					);
				}
			}
			$translator               = new ContentTranslator( static fn( string $html ): string => TranslatePress::translate( $html, $locale ) );
			$printed[ (string) $key ] = array() === $fields ? array() : $translator->translate( $fields );
		}

		return array(
			'printed'         => $printed,
			'posts'           => $posts,
			'paths'           => $paths,
			'terms'           => $terms,
			'has_slug_tables' => TranslatePress::has_slug_tables(),
			'slugs'           => TranslatePress::slug_translations(),
		);
	}

	/**
	 * Drops misses that are a deliberate identity translation in TranslatePress's dictionary: the
	 * dictionary row translates the original to the same text, so it is not an untranslated miss
	 * (TPI-35).
	 *
	 * @param array<string, array{value: string, translated: bool, misses: list<array{position: int, text: string}>}> $fields  Translation results.
	 * @param string                                                                                                  $default_locale Default locale.
	 * @param string                                                                                                  $locale         Translation locale.
	 * @return array<string, array{value: string, translated: bool, misses: list<array{position: int, text: string}>}>
	 */
	private function drop_identity_misses( array $fields, string $default_locale, string $locale ): array {
		if ( ! isset( $this->identity[ $locale ] ) ) {
			$this->identity[ $locale ] = array();
		}
		$pending = array();
		foreach ( $fields as $field ) {
			if ( empty( $field['misses'] ) || ! is_array( $field['misses'] ) ) {
				continue;
			}
			foreach ( $field['misses'] as $miss ) {
				$text = (string) ( $miss['text'] ?? '' );
				$key  = ContentTranslator::visible( $text );
				if ( '' !== $key && ! isset( $this->identity[ $locale ][ $key ] ) ) {
					$pending[ $key ]                   = $text;
					$this->identity[ $locale ][ $key ] = false;
				}
			}
		}
		if ( array() !== $pending ) {
			$candidates = array();
			foreach ( $pending as $key => $text ) {
				$candidates[] = $key;
				$candidates[] = $text;
			}
			foreach ( TranslatePress::dictionary_exact( $default_locale, $locale, $candidates ) as $row ) {
				$key = ContentTranslator::visible( $row['original'] );
				if ( '' !== $key && ContentTranslator::visible( $row['translated'] ) === $key ) {
					$this->identity[ $locale ][ $key ] = true;
				}
			}
		}
		foreach ( $fields as $name => $field ) {
			if ( empty( $field['misses'] ) || ! is_array( $field['misses'] ) ) {
				continue;
			}
			$fields[ $name ]['misses'] = array_values(
				array_filter(
					$field['misses'],
					fn( array $miss ): bool => empty( $this->identity[ $locale ][ ContentTranslator::visible( (string) ( $miss['text'] ?? '' ) ) ] )
				)
			);
		}
		return $fields;
	}

	/**
	 * Term meta keys whose text TranslatePress printed on the term archive and whose translation is
	 * stored on each translated term. Other term meta is copied unchanged (TPI-11).
	 *
	 * @return list<string>
	 */
	private static function term_seo_keys(): array {
		return array(
			'rank_math_title',
			'rank_math_description',
			'_yoast_wpseo_title',
			'_yoast_wpseo_metadesc',
			'wpseo_title',
			'wpseo_desc',
		);
	}
}
