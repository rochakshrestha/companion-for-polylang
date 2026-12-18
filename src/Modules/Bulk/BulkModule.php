<?php
/**
 * Bulk create translations module (docs/specs/bulk.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Bulk;

use CompanionForPolylang\Modules\HasSettings;
use CompanionForPolylang\Options;
use CompanionForPolylang\Polylang\Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * Adds "Create missing translations" to the bulk actions of every translated post type.
 *
 * Post types do not exist yet when `register()` runs (on `pll_init`), so the per-type filters are added on
 * `load-edit.php`, once WordPress knows which list is being shown. Nothing else runs on any other request (BULK-14).
 */
final class BulkModule implements HasSettings {

	/**
	 * Action handler, built in register().
	 *
	 * @var BulkAction|null
	 */
	private ?BulkAction $action = null;

	/**
	 * Term action handler, built in register().
	 *
	 * @var TermBulkAction|null
	 */
	private ?TermBulkAction $term_action = null;

	/**
	 * Post types whose filters are already added.
	 *
	 * @var array<string, bool>
	 */
	private array $hooked = array();

	/**
	 * Module id.
	 */
	public function id(): string {
		return 'bulk';
	}

	/**
	 * Title.
	 */
	public function title(): string {
		return __( 'Bulk translations', 'companion-for-polylang' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Adds a bulk action to post lists that creates draft translations, filled from the original, in every missing language.', 'companion-for-polylang' );
	}

	/**
	 * Polylang Pro can create translations in bulk too.
	 */
	public function overlaps_pro(): bool {
		return true;
	}

	/**
	 * Default module settings.
	 *
	 * @return array{copy_content: bool}
	 */
	public function default_settings(): array {
		return array( 'copy_content' => true );
	}

	/**
	 * Sanitizes raw tab input into the one boolean switch.
	 *
	 * @param mixed $input Raw input.
	 * @return array{copy_content: bool}
	 */
	public function sanitize_settings( mixed $input ): array {
		$input = is_array( $input ) ? $input : array();
		$val   = $input['copy_content'] ?? null;
		return array( 'copy_content' => true === $val || '1' === $val || 1 === $val );
	}

	/**
	 * Renders the settings tab.
	 *
	 * @param array<string, mixed> $values      Current settings merged over defaults.
	 * @param string               $name_prefix Form field name prefix.
	 */
	public function render_settings( array $values, string $name_prefix ): void {
		?>
		<table class="form-table" role="presentation">
			<tbody>
				<tr>
					<th scope="row">
						<label for="cfpll-bulk-copy_content"><?php esc_html_e( 'Copy content and excerpt', 'companion-for-polylang' ); ?></label>
					</th>
					<td>
						<input
							type="checkbox"
							id="cfpll-bulk-copy_content"
							name="<?php echo esc_attr( $name_prefix . '[copy_content]' ); ?>"
							value="1"
							aria-describedby="cfpll-bulk-copy_content-desc"
							<?php checked( ! empty( $values['copy_content'] ) ); ?>
						/>
						<p class="description" id="cfpll-bulk-copy_content-desc">
							<?php esc_html_e( 'Fill each new translation with the original\'s title, content and excerpt, with images and links pointing to their translations. When off, only the title is copied. Translations are always created as drafts.', 'companion-for-polylang' ); ?>
						</p>
					</td>
				</tr>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Adds the hooks.
	 *
	 * @param Adapter $polylang Polylang adapter.
	 */
	public function register( Adapter $polylang ): void {
		$settings = Options::module_settings( $this );
		$action   = new BulkAction( $polylang, new TranslationBuilder( $polylang, ! empty( $settings['copy_content'] ) ) );

		$this->action      = $action;
		$this->term_action = new TermBulkAction( $polylang, ! empty( $settings['copy_content'] ) );
		add_action( 'load-edit.php', array( $this, 'on_load_edit' ) );
		add_action( 'load-edit-tags.php', array( $this, 'on_load_edit_tags' ) );
		add_filter( 'removable_query_args', array( $action, 'removable_query_args' ) );
		add_action( 'admin_notices', array( $action, 'admin_notices' ) );
	}

	/**
	 * Adds the bulk action filters of the post type whose list is being loaded.
	 */
	public function on_load_edit(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$type   = $screen instanceof \WP_Screen ? $screen->post_type : '';
		if ( null === $this->action || '' === $type || isset( $this->hooked[ $type ] ) ) {
			return;
		}
		$this->hooked[ $type ] = true;
		$action                = $this->action;

		add_filter(
			'bulk_actions-edit-' . $type,
			static fn( $actions ) => $action->register_action( $actions, $type )
		);
		add_filter(
			'handle_bulk_actions-edit-' . $type,
			static fn( $redirect_to, $action_key = '', $post_ids = array() ) => $action->handle_action( $redirect_to, $action_key, $post_ids, $type ),
			10,
			3
		);
	}

	/**
	 * Adds the bulk action filters of the taxonomy whose term list is being loaded.
	 */
	public function on_load_edit_tags(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$tax    = $screen instanceof \WP_Screen && is_string( $screen->taxonomy ) ? $screen->taxonomy : '';
		if ( '' === $tax && isset( $_REQUEST['taxonomy'] ) && is_string( $_REQUEST['taxonomy'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the screen taxonomy, read-only.
			$tax = sanitize_key( wp_unslash( $_REQUEST['taxonomy'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the screen taxonomy, read-only.
		}
		if ( null === $this->term_action || '' === $tax || isset( $this->hooked[ 'tax:' . $tax ] ) ) {
			return;
		}
		$this->hooked[ 'tax:' . $tax ] = true;
		$action                        = $this->term_action;

		add_filter(
			'bulk_actions-edit-' . $tax,
			static fn( $actions ) => $action->register_action( $actions, $tax )
		);
		add_filter(
			'handle_bulk_actions-edit-' . $tax,
			static fn( $redirect_to, $action_key = '', $term_ids = array() ) => $action->handle_action( $redirect_to, $action_key, $term_ids, $tax ),
			10,
			3
		);
	}
}
