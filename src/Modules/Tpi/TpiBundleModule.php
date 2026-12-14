<?php
/**
 * TranslatePress bundle module (docs/specs/tp-import-bundle.md, TPI-29 to TPI-32).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Tpi;

use CompanionForPolylang\Modules\HasSettings;
use CompanionForPolylang\Options;
use CompanionForPolylang\Polylang\Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * A Tools screen that applies a bundle written by `wp cfpll tp-import export`, for sites without WP-CLI.
 * Off by default; the `tpi` module itself adds no web entry point (TPI-21, TPI-31). Its hooks only point at
 * the screen class, which is loaded when the screen or one of its actions is used (TPI-32).
 */
final class TpiBundleModule implements HasSettings {

	public const ID = 'tpi_bundle';

	/**
	 * Screen slug, under Tools.
	 */
	public const PAGE_SLUG = 'cfpll-tpi-bundle';

	/**
	 * Polylang.
	 *
	 * @var Adapter|null
	 */
	private ?Adapter $polylang = null;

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
		return __( 'TranslatePress bundle', 'companion-for-polylang' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Adds Tools > Apply TranslatePress bundle, which applies a bundle written by wp cfpll tp-import export on a copy of the site, in batches, for hosts without WP-CLI. Turn it on for the move and off again afterwards; it needs the TranslatePress import module.', 'companion-for-polylang' );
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
	 * @return array{batch: int}
	 */
	public function default_settings(): array {
		return array( 'batch' => 10 );
	}

	/**
	 * Sanitizes the settings: the batch size is 1 to 100.
	 *
	 * @param mixed $input Raw input.
	 * @return array{batch: int}
	 */
	public function sanitize_settings( mixed $input ): array {
		$input = is_array( $input ) ? $input : array();
		$batch = isset( $input['batch'] ) && is_numeric( $input['batch'] ) ? (int) $input['batch'] : 10;
		return array( 'batch' => max( 1, min( 100, $batch ) ) );
	}

	/**
	 * Adds the screen and its actions.
	 *
	 * @param Adapter $polylang Polylang.
	 */
	public function register( Adapter $polylang ): void {
		$this->polylang = $polylang;
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_post_cfpll_tpi_bundle', array( $this, 'handle' ) );
		add_action( 'wp_ajax_cfpll_tpi_bundle', array( $this, 'handle' ) );
	}

	/**
	 * Adds the Tools page.
	 */
	public function add_page(): void {
		add_management_page(
			__( 'Apply TranslatePress bundle', 'companion-for-polylang' ),
			__( 'Apply TranslatePress bundle', 'companion-for-polylang' ),
			BundleScreen::CAPABILITY,
			self::PAGE_SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Prints the page.
	 */
	public function render(): void {
		$this->screen()->render();
	}

	/**
	 * Handles an action of the page (admin-post or AJAX).
	 */
	public function handle(): void {
		$this->screen()->handle();
	}

	/**
	 * The screen.
	 */
	private function screen(): BundleScreen {
		return new BundleScreen( $this->polylang ?? new Adapter(), (int) Options::module_settings( $this )['batch'] );
	}

	/**
	 * Settings fields.
	 *
	 * @param array<string, mixed> $values      Current values.
	 * @param string               $name_prefix Field name prefix.
	 */
	public function render_settings( array $values, string $name_prefix ): void {
		$id = 'cfpll-tpi-bundle-batch';
		?>
		<p>
			<label for="<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Posts applied per request', 'companion-for-polylang' ); ?></label>
			<input type="number" min="1" max="100" step="1" class="small-text" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name_prefix . '[batch]' ); ?>" value="<?php echo esc_attr( (string) (int) ( $values['batch'] ?? 10 ) ); ?>" aria-describedby="<?php echo esc_attr( $id . '-description' ); ?>" />
		</p>
		<p class="description" id="<?php echo esc_attr( $id . '-description' ); ?>"><?php esc_html_e( 'From 1 to 100. Lower it if requests time out on your host.', 'companion-for-polylang' ); ?></p>
		<?php
	}
}
