<?php
/**
 * XLIFF 1.2 import (docs/specs/xliff.md, XLIFF-04 to XLIFF-09).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Xliff;

defined( 'ABSPATH' ) || exit;

/**
 * Reads an XLIFF document and writes each trans-unit's target to the existing translation of its
 * source post. It never creates a post, restores a trashed one, or touches slugs, status, dates,
 * author or language assignment: only the field named by the unit id is written.
 */
final class Importer {

	/**
	 * Imports an XLIFF document into one language.
	 *
	 * @param string $xml    XLIFF document.
	 * @param string $target Target language slug.
	 * @return array{errors: string[], updated: int, skipped: int}
	 */
	public static function import( string $xml, string $target ): array {
		$report = array(
			'errors'  => array(),
			'updated' => 0,
			'skipped' => 0,
		);
		$dom    = self::parse( $xml, $report['errors'] );
		if ( null === $dom ) {
			return $report;
		}

		$allowed = array_flip( XliffModule::meta_keys() );
		$seen    = array();
		foreach ( $dom->getElementsByTagNameNS( '*', 'trans-unit' ) as $unit ) {
			$id = $unit->getAttribute( 'id' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
			if ( isset( $seen[ $id ] ) ) {
				++$report['skipped'];
				continue;
			}
			$seen[ $id ] = true;
			if ( 1 !== preg_match( '/^(\d+):(.+)$/', $id, $match ) ) {
				++$report['skipped'];
				continue;
			}
			$target_element = $unit->getElementsByTagNameNS( '*', 'target' )->item( 0 );
			$text           = null === $target_element ? '' : $target_element->textContent; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
			if ( '' === $text ) {
				++$report['skipped'];
				continue;
			}
			$source      = (int) $match[1];
			$field       = $match[2];
			$translation = get_post( $source ) instanceof \WP_Post ? (int) pll_get_post( $source, $target ) : 0;
			if ( $translation <= 0 || 'trash' === get_post_status( $translation ) || ! current_user_can( 'edit_post', $translation ) ) {
				++$report['skipped'];
				continue;
			}
			if ( isset( Exporter::FIELDS[ $field ] ) ) {
				$result = wp_update_post(
					array(
						'ID'                       => $translation,
						Exporter::FIELDS[ $field ] => wp_slash( $text ),
					),
					true
				);
			} elseif ( isset( $allowed[ $field ] ) ) {
				$result = self::write_meta( $translation, $field, $text );
			} else {
				++$report['skipped'];
				continue;
			}
			if ( is_wp_error( $result ) || false === $result ) {
				/* translators: %s: trans-unit id. */
				$report['errors'][] = sprintf( __( 'Could not save %s.', 'companion-for-polylang' ), $id );
				continue;
			}
			++$report['updated'];
		}
		return $report;
	}

	/**
	 * Writes one meta value of the translation without Polylang's live sync copying it to the other
	 * translations: the import writes the target post only (XLIFF-04). `pll_copy_post_metas` is
	 * Polylang's documented filter on the keys a write syncs (docs/polylang-api.md).
	 *
	 * @param int    $post Post ID (the translation).
	 * @param string $key  Meta key.
	 * @param string $text Value.
	 */
	private static function write_meta( int $post, string $key, string $text ): bool {
		$keep = static function ( $keys ) use ( $key ) {
			return array_values( array_diff( (array) $keys, array( $key ) ) );
		};
		add_filter( 'pll_copy_post_metas', $keep );
		try {
			return false !== update_post_meta( $post, $key, wp_slash( $text ) );
		} finally {
			remove_filter( 'pll_copy_post_metas', $keep );
		}
	}

	/**
	 * Parses the document. Anything that is not well-formed XLIFF fails with an error, and so does a
	 * document type: no external entity is ever loaded (XLIFF-07).
	 *
	 * @param string   $xml    Document.
	 * @param string[] $errors Filled with the reason when null is returned.
	 */
	private static function parse( string $xml, array &$errors ): ?\DOMDocument {
		if ( '' === trim( $xml ) || 1 === preg_match( '/<!DOCTYPE/i', $xml ) ) {
			$errors[] = __( 'The file is not a valid XLIFF file without a document type.', 'companion-for-polylang' );
			return null;
		}
		$dom      = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$loaded   = $dom->loadXML( $xml, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( false === $loaded || ! ( $dom->documentElement instanceof \DOMElement ) || 'xliff' !== $dom->documentElement->localName ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
			$errors[] = __( 'The file is not a well-formed XLIFF document.', 'companion-for-polylang' );
			return null;
		}
		return $dom;
	}
}
