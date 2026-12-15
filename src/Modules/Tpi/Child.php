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
}
