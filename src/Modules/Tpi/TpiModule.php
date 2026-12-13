<?php
/**
 * TranslatePress import module (docs/specs/tp-import.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Tpi;

use CompanionForPolylang\Modules\HasSettings;
use CompanionForPolylang\Options;
use CompanionForPolylang\Polylang\Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * `wp cfpll tp-import`, and how imported content behaves on the front end. The import itself runs
 * from WP-CLI only: no screen, route or action starts it (TPI-21).
 */
final class TpiModule implements HasSettings {

	public const ID = 'tpi';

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
		return __( 'TranslatePress import', 'companion-for-polylang' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Imports TranslatePress translations of posts, pages and terms into Polylang with WP-CLI (wp cfpll tp-import), and keeps their old addresses, SEO titles and hreflang. TranslatePress\'s data is left untouched.', 'companion-for-polylang' );
	}

	/**
	 * Polylang Pro has no TranslatePress import.
	 */
	public function overlaps_pro(): bool {
		return false;
	}

	/**
	 * Default settings.
	 *
	 * @return array{literal_seo: bool, legacy_redirects: bool, hreflang_regions: bool}
	 */
	public function default_settings(): array {
		return array(
			'literal_seo'      => true,
			'legacy_redirects' => true,
			'hreflang_regions' => false,
		);
	}

	/**
	 * Sanitizes the settings: unchecked boxes are off.
	 *
	 * @param mixed $input Raw input.
	 * @return array<string, bool>
	 */
	public function sanitize_settings( mixed $input ): array {
		$input = is_array( $input ) ? $input : array();
		$out   = array();
		foreach ( array_keys( $this->default_settings() ) as $key ) {
			$out[ $key ] = ! empty( $input[ $key ] );
		}
		return $out;
	}

	/**
	 * Adds the command and the front-end hooks.
	 *
	 * @param Adapter $polylang Polylang.
	 */
	public function register( Adapter $polylang ): void {
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI', false ) ) {
			\WP_CLI::add_command( 'cfpll tp-import', new Command( $polylang ) );
		}
		( new Runtime( $polylang ) )->hook( Options::module_settings( $this ) );
	}

	/**
	 * Settings fields.
	 *
	 * @param array<string, mixed> $values      Current values.
	 * @param string               $name_prefix Field name prefix.
	 */
	public function render_settings( array $values, string $name_prefix ): void {
		$fields = array(
			'literal_seo'      => array(
				__( 'Print imported SEO titles and descriptions exactly as stored', 'companion-for-polylang' ),
				__( 'For imported posts only. Rank Math and Yoast SEO would otherwise capitalize them or read a % sign as a variable.', 'companion-for-polylang' ),
			),
			'legacy_redirects' => array(
				__( 'Redirect old TranslatePress addresses (301)', 'companion-for-polylang' ),
				__( 'Slugs longer than WordPress allows, slugs made unique, and the translated word for "page" in paginated addresses.', 'companion-for-polylang' ),
			),
			'hreflang_regions' => array(
				__( 'Add region variants to hreflang, such as en-US next to en', 'companion-for-polylang' ),
				__( 'TranslatePress printed both.', 'companion-for-polylang' ),
			),
		);
		foreach ( $fields as $key => list( $label, $help ) ) {
			$id = 'cfpll-tpi-' . str_replace( '_', '-', $key );
			?>
			<p>
				<label>
					<input type="checkbox" name="<?php echo esc_attr( $name_prefix . '[' . $key . ']' ); ?>" value="1" aria-describedby="<?php echo esc_attr( $id . '-description' ); ?>" <?php checked( ! empty( $values[ $key ] ) ); ?> />
					<?php echo esc_html( $label ); ?>
				</label>
			</p>
			<p class="description" id="<?php echo esc_attr( $id . '-description' ); ?>"><?php echo esc_html( $help ); ?></p>
			<?php
		}
	}
}
