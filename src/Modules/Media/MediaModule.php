<?php
/**
 * Improved media module (docs/specs/media.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Media;

use CompanionForPolylang\Modules\HasSettings;
use CompanionForPolylang\Options;
use CompanionForPolylang\Polylang\Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * Propagates attachment text edits across translations, optionally auto-creates translations on upload,
 * and provides a Media list bulk action to create missing translations.
 */
final class MediaModule implements HasSettings {

	/**
	 * Polylang adapter.
	 *
	 * @var Adapter|null
	 */
	private ?Adapter $polylang = null;

	/**
	 * Shared translation creator.
	 *
	 * @var TranslationCreator|null
	 */
	private ?TranslationCreator $creator = null;

	/**
	 * Module id.
	 */
	public function id(): string {
		return 'media';
	}

	/**
	 * Title.
	 */
	public function title(): string {
		return __( 'Improved media', 'companion-for-polylang' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Propagates title, alt text, caption and description edits across media translations, optionally creates translations on upload, and adds a bulk action to translate existing media.', 'companion-for-polylang' );
	}

	/**
	 * Polylang Pro provides enhanced media handling too.
	 */
	public function overlaps_pro(): bool {
		return true;
	}

	/**
	 * Default module settings.
	 *
	 * @return array{propagate: bool, auto_create: bool}
	 */
	public function default_settings(): array {
		return array(
			'propagate'   => true,
			'auto_create' => false,
		);
	}

	/**
	 * Sanitizes raw tab input into the two boolean switches.
	 *
	 * @param mixed $input Raw input.
	 * @return array{propagate: bool, auto_create: bool}
	 */
	public function sanitize_settings( mixed $input ): array {
		$input = is_array( $input ) ? $input : array();
		$clean = array();

		foreach ( array( 'propagate', 'auto_create' ) as $key ) {
			$val           = $input[ $key ] ?? null;
			$clean[ $key ] = true === $val || '1' === $val || 1 === $val;
		}

		return $clean;
	}

	/**
	 * Renders the Media settings tab.
	 *
	 * @param array<string, mixed> $values      Current settings merged over defaults.
	 * @param string               $name_prefix Form field name prefix.
	 */
	public function render_settings( array $values, string $name_prefix ): void {
		if ( ! $this->adapter()->media_support() ) {
			printf(
				'<div class="notice notice-warning inline cfpll-media-support-off"><p>%s</p></div>',
				esc_html__( 'Turn on media translation in Languages → Settings → Media first. Until then this module does nothing.', 'companion-for-polylang' )
			);
		}

		$fields = array(
			'propagate'   => array(
				'label'       => __( 'Propagate edits across translations', 'companion-for-polylang' ),
				'description' => __( 'Copy changes to title, alt text, caption and description to peer translations that still hold the previous value.', 'companion-for-polylang' ),
			),
			'auto_create' => array(
				'label'       => __( 'Create translations on upload', 'companion-for-polylang' ),
				'description' => __( 'Automatically create media translations in every other language when a new file is uploaded.', 'companion-for-polylang' ),
			),
		);
		?>
		<table class="form-table" role="presentation">
			<tbody>
			<?php foreach ( $fields as $key => $field ) : ?>
				<?php $field_id = 'cfpll-media-' . $key; ?>
				<tr>
					<th scope="row">
						<label for="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $field['label'] ); ?></label>
					</th>
					<td>
						<input
							type="checkbox"
							id="<?php echo esc_attr( $field_id ); ?>"
							name="<?php echo esc_attr( $name_prefix . '[' . $key . ']' ); ?>"
							value="1"
							aria-describedby="<?php echo esc_attr( $field_id . '-desc' ); ?>"
							<?php checked( ! empty( $values[ $key ] ) ); ?>
						/>
						<p class="description" id="<?php echo esc_attr( $field_id . '-desc' ); ?>">
							<?php echo esc_html( $field['description'] ); ?>
						</p>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Adds the module's hooks when Polylang's media translation is enabled.
	 *
	 * @param Adapter $polylang Polylang adapter.
	 */
	public function register( Adapter $polylang ): void {
		$this->polylang = $polylang;
		if ( ! $polylang->media_support() ) {
			return;
		}

		$this->creator = new TranslationCreator( $polylang );
		$settings      = Options::module_settings( $this );

		( new MediaBulkAction( $polylang, $this->creator ) )->register();

		if ( ! empty( $settings['propagate'] ) ) {
			( new MediaPropagator( $polylang, $this->creator ) )->register();
		}

		if ( ! empty( $settings['auto_create'] ) ) {
			add_action( 'add_attachment', array( $this, 'on_add_attachment' ), 20 );
		}
	}

	/**
	 * Auto-creates missing translations when a new attachment is inserted (after Polylang assigns its language at priority 10).
	 *
	 * @param int $post_id Attachment ID.
	 */
	public function on_add_attachment( int $post_id ): void {
		if ( defined( 'WP_IMPORTING' ) && (bool) constant( 'WP_IMPORTING' ) ) {
			return;
		}
		if ( null === $this->creator ) {
			return;
		}

		$this->creator->create_missing( $post_id );
	}

	/**
	 * Returns the adapter passed to register(), or a fresh one for unbooted settings screens.
	 */
	private function adapter(): Adapter {
		if ( null === $this->polylang ) {
			$this->polylang = new Adapter();
		}
		return $this->polylang;
	}
}
