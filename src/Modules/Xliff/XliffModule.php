<?php
/**
 * XLIFF translation exchange module (docs/specs/xliff.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Xliff;

use CompanionForPolylang\Modules\HasSettings;
use CompanionForPolylang\Options;
use CompanionForPolylang\Polylang\Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * Tools > Translation exchange (XLIFF): exports the posts of a language as an XLIFF file and imports
 * the translated file into the existing translations. The settings tab holds the custom-field
 * allow-list. Off by default; it overlaps Polylang Pro's translation file exchange, so it stays off
 * while POLYLANG_PRO is defined (XLIFF-10). Its hooks only exist in admin requests (XLIFF-11).
 */
final class XliffModule implements HasSettings {

	public const ID = 'xliff';

	/**
	 * Tools page slug.
	 */
	public const PAGE_SLUG = 'cfpll-xliff';

	/**
	 * Actions submitted to admin-post.php, each also the nonce action of its form.
	 */
	public const EXPORT_ACTION = 'cfpll_xliff_export';
	public const IMPORT_ACTION = 'cfpll_xliff_import';

	/**
	 * Capability needed to export or import (XLIFF-08).
	 */
	public const CAPABILITY = 'edit_posts';

	/**
	 * Module id.
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * Title.
	 */
	public function title(): string {
		return __( 'Translation exchange (XLIFF)', 'companion-for-polylang' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Adds Tools > Translation exchange: download the title, content, excerpt and chosen custom fields of one language as an XLIFF 1.2 file for a translator, and import the file back into the existing translations. Nothing is created, and slugs, status and dates are never changed.', 'companion-for-polylang' );
	}

	/**
	 * Polylang Pro ships a translation file exchange too.
	 */
	public function overlaps_pro(): bool {
		return true;
	}

	/**
	 * Default settings: no custom fields travel.
	 *
	 * @return array{meta_keys: string}
	 */
	public function default_settings(): array {
		return array( 'meta_keys' => '' );
	}

	/**
	 * Sanitizes the settings: one meta key per line, trimmed, valid key characters only, no duplicates.
	 *
	 * @param mixed $input Raw input.
	 * @return array{meta_keys: string}
	 */
	public function sanitize_settings( mixed $input ): array {
		$input = is_array( $input ) ? $input : array();
		$lines = preg_split( '/\R/', (string) ( is_scalar( $input['meta_keys'] ?? '' ) ? $input['meta_keys'] : '' ) );
		$keys  = array();
		foreach ( is_array( $lines ) ? $lines : array() as $key ) {
			$key = trim( $key );
			if ( '' !== $key && 1 === preg_match( '/^[A-Za-z0-9_\-]+$/', $key ) && ! in_array( $key, $keys, true ) ) {
				$keys[] = $key;
			}
		}
		return array( 'meta_keys' => implode( "\n", $keys ) );
	}

	/**
	 * The allowed meta keys, as stored (also read by Exporter and Importer).
	 *
	 * @return string[]
	 */
	public static function meta_keys(): array {
		$stored = Options::raw();
		$raw    = isset( $stored[ self::ID ]['meta_keys'] ) && is_string( $stored[ self::ID ]['meta_keys'] ) ? $stored[ self::ID ]['meta_keys'] : '';
		$lines  = preg_split( '/\R/', $raw );
		return array_values(
			array_filter(
				array_map( 'trim', is_array( $lines ) ? $lines : array() ),
				static fn( string $key ): bool => '' !== $key
			)
		);
	}

	/**
	 * Adds the Tools page and the two admin-post handlers.
	 *
	 * @param Adapter $polylang Polylang.
	 */
	public function register( Adapter $polylang ): void {
		unset( $polylang );
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_post_' . self::EXPORT_ACTION, array( $this, 'handle_export' ) );
		add_action( 'admin_post_' . self::IMPORT_ACTION, array( $this, 'handle_import' ) );
	}

	/**
	 * Adds the Tools page.
	 */
	public function add_page(): void {
		add_management_page(
			__( 'Translation exchange (XLIFF)', 'companion-for-polylang' ),
			__( 'Translation exchange (XLIFF)', 'companion-for-polylang' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Prints the page.
	 */
	public function render(): void {
		( new XliffScreen() )->render();
	}

	/**
	 * The export handler.
	 */
	public function handle_export(): void {
		( new XliffScreen() )->export();
	}

	/**
	 * The import handler.
	 */
	public function handle_import(): void {
		( new XliffScreen() )->import();
	}

	/**
	 * Settings fields: the custom-field allow-list.
	 *
	 * @param array<string, mixed> $values      Current values.
	 * @param string               $name_prefix Field name prefix.
	 */
	public function render_settings( array $values, string $name_prefix ): void {
		$id = 'cfpll-xliff-meta-keys';
		?>
		<p>
			<label for="<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Custom fields to exchange', 'companion-for-polylang' ); ?></label>
			<textarea id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name_prefix . '[meta_keys]' ); ?>" rows="4" class="large-text code" aria-describedby="<?php echo esc_attr( $id . '-description' ); ?>"><?php echo esc_textarea( (string) ( $values['meta_keys'] ?? '' ) ); ?></textarea>
		</p>
		<p class="description" id="<?php echo esc_attr( $id . '-description' ); ?>"><?php esc_html_e( 'One custom field key per line, such as price. Only these fields are exported and imported; leave it empty to exchange the title, content and excerpt only. The export and import forms are under Tools > Translation exchange.', 'companion-for-polylang' ); ?></p>
		<?php
	}
}
