<?php
/**
 * Per-field sync rules: sanitizing saved input and reading stored rules (docs/specs/sync.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Sync;

use CompanionForPolylang\Options;
use CompanionForPolylang\Polylang\Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * A rule is `array{key: string, post_type: string, source: string}`: a meta key, `''` (every translated
 * post type) or one post type, and `'any'` or the one language it syncs from.
 *
 * @phpstan-type Rule array{key: string, post_type: string, source: string}
 */
final class Rules {

	/**
	 * Source value of a rule that syncs from every language.
	 */
	public const ANY = 'any';

	/**
	 * Meta keys that WordPress, Polylang or this plugin manage, or that Polylang syncs through its own
	 * checkboxes (SYNC-08). Keys starting with `_cfpll_` are blocked too.
	 */
	public const BLOCKED = array(
		'_edit_lock',
		'_edit_last',
		'_wp_old_slug',
		'_wp_old_date',
		'_wp_trash_meta_status',
		'_wp_trash_meta_time',
		'_wp_desired_post_slug',
		'_encloseme',
		'_pingme',
		'_wp_attached_file',
		'_wp_attachment_metadata',
		'_wp_attachment_backup_sizes',
		'_wp_attachment_is_custom_header',
		'_wp_attachment_image_alt',
		'_thumbnail_id',
		'_wp_page_template',
	);

	/**
	 * Whether a meta key may never be the key of a rule.
	 *
	 * @param string $key Meta key.
	 */
	public static function is_blocked( string $key ): bool {
		return in_array( $key, self::BLOCKED, true ) || str_starts_with( $key, '_cfpll_' );
	}

	/**
	 * Clean rules from raw tab input (SYNC-08). Rejected blocked keys are reported with add_settings_error().
	 *
	 * @param mixed   $input    Raw `rules` value.
	 * @param Adapter $polylang Polylang adapter.
	 * @return array<int, array{key: string, post_type: string, source: string}>
	 */
	public static function sanitize( mixed $input, Adapter $polylang ): array {
		if ( ! is_array( $input ) ) {
			return array();
		}

		$languages = $polylang->language_slugs();
		$clean     = array();
		$seen      = array();
		foreach ( $input as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['key'] ) || ! is_string( $row['key'] ) ) {
				continue;
			}
			$key = trim( sanitize_text_field( $row['key'] ) );
			if ( '' === $key ) {
				continue;
			}
			if ( self::is_blocked( $key ) ) {
				self::report_blocked( $key );
				continue;
			}

			$post_type = isset( $row['post_type'] ) && is_string( $row['post_type'] ) ? $row['post_type'] : '';
			if ( '' !== $post_type && ! $polylang->is_translated_post_type( $post_type ) ) {
				continue;
			}

			$source = isset( $row['source'] ) && is_string( $row['source'] ) ? $row['source'] : self::ANY;
			if ( self::ANY !== $source && ! in_array( $source, $languages, true ) ) {
				$source = self::ANY;
			}

			$id = $key . "\0" . $post_type;
			if ( isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$clean[]     = array(
				'key'       => $key,
				'post_type' => $post_type,
				'source'    => $source,
			);
		}
		return $clean;
	}

	/**
	 * Stored rules in their clean shape, for use at runtime. Rows that are not well-formed, and blocked
	 * keys, are skipped; nothing is reported.
	 *
	 * @param mixed $stored Stored `rules` value.
	 * @return array<int, array{key: string, post_type: string, source: string}>
	 */
	public static function from_stored( mixed $stored ): array {
		if ( ! is_array( $stored ) ) {
			return array();
		}
		$rules = array();
		foreach ( $stored as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['key'] ) || ! is_string( $row['key'] ) || '' === $row['key'] || self::is_blocked( $row['key'] ) ) {
				continue;
			}
			$rules[] = array(
				'key'       => $row['key'],
				'post_type' => isset( $row['post_type'] ) && is_string( $row['post_type'] ) ? $row['post_type'] : '',
				'source'    => isset( $row['source'] ) && is_string( $row['source'] ) && '' !== $row['source'] ? $row['source'] : self::ANY,
			);
		}
		return $rules;
	}

	/**
	 * Reports a rejected key on the settings screen.
	 *
	 * @param string $key Blocked meta key.
	 */
	private static function report_blocked( string $key ): void {
		if ( ! function_exists( 'add_settings_error' ) ) {
			require_once ABSPATH . 'wp-admin/includes/template.php';
		}
		add_settings_error(
			Options::OPTION_NAME,
			'cfpll-sync-blocked-' . md5( $key ),
			sprintf(
				/* translators: %s: a custom field (meta) key. */
				__( 'The custom field "%s" cannot be synced: WordPress, Polylang or Companion manages it. The rule was not saved.', 'companion-for-polylang' ),
				$key
			)
		);
	}
}
