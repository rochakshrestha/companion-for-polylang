<?php
/**
 * ACF fields and block references module (docs/specs/acf.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Acf;

use CompanionForPolylang\Modules\HasSettings;
use CompanionForPolylang\Options;
use CompanionForPolylang\Polylang\Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * Makes ACF fields and block references survive Polylang's copy and sync. Polylang still does every
 * write, deletion and sync; the module only adds ACF's reference keys to its key list, maps the IDs of
 * relational ACF fields, and maps the IDs in ACF blocks and three core blocks when DUP or BULK
 * duplicates content. Values of ACF options pages are kept per language (docs/specs/acf-gallery-clone-options.md).
 * Its `text_sync` setting can keep a translation's own text out of live sync
 * (docs/specs/acf-sync-text.md).
 */
final class AcfModule implements HasSettings {

	/**
	 * Module id.
	 */
	public function id(): string {
		return 'acf';
	}

	/**
	 * Title.
	 */
	public function title(): string {
		return __( 'ACF fields and blocks', 'companion-for-polylang' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Keeps ACF fields working in translations: copies their field references, points image, file, post and term fields at the translated objects, and does the same for the IDs in ACF blocks and in Query Loop, Latest Posts and Page List blocks when content is duplicated.', 'companion-for-polylang' );
	}

	/**
	 * Polylang Pro has its own ACF integration.
	 */
	public function overlaps_pro(): bool {
		return true;
	}

	/**
	 * Adds the block mapping, and the meta filters when ACF or Secure Custom Fields is active (ACF-07).
	 * ACF included by a theme loads after `pll_init`: the module then attaches on `acf/init`, which
	 * ACF fires on WordPress `init` (ACF-26).
	 *
	 * @param Adapter $polylang Polylang adapter.
	 */
	public function register( Adapter $polylang ): void {
		$ids    = new IdMapper( $polylang );
		$blocks = new BlockMapper( $ids, null );
		$blocks->register();

		$keep_text = 'keep' === ( Options::module_settings( $this )['text_sync'] ?? '' );

		$attach = static function () use ( $ids, $blocks, $keep_text ): void {
			$resolver = new FieldResolver();
			$blocks->use_resolver( $resolver );
			( new MetaFilter( $resolver, $ids ) )->register();
			( new ValueCache() )->register();
			( new OptionLanguage() )->register();
			if ( $keep_text ) {
				( new TextSync( $resolver ) )->register();
			}
		};

		if ( function_exists( 'acf_get_field' ) ) {
			$attach();
			return;
		}
		$attached = false;
		add_action(
			'acf/init',
			static function () use ( $attach, &$attached ): void {
				if ( ! $attached && function_exists( 'acf_get_field' ) ) {
					$attached = true;
					$attach();
				}
			}
		);
	}

	/**
	 * Default settings (ACF-32): text syncs as Polylang decides, so nothing changes until a site opts in.
	 *
	 * @return array<string, mixed>
	 */
	public function default_settings(): array {
		return array( 'text_sync' => 'polylang' );
	}

	/**
	 * Any value other than `polylang` or `keep` is stored as the default (ACF-32).
	 *
	 * @param mixed $input Raw input.
	 * @return array<string, mixed>
	 */
	public function sanitize_settings( mixed $input ): array {
		$value = is_array( $input ) ? ( $input['text_sync'] ?? null ) : null;

		return array( 'text_sync' => 'keep' === $value ? 'keep' : 'polylang' );
	}

	/**
	 * The tab's one field.
	 *
	 * @param array<string, mixed> $values      Current values.
	 * @param string               $name_prefix Field name prefix.
	 */
	public function render_settings( array $values, string $name_prefix ): void {
		$current = 'keep' === ( $values['text_sync'] ?? '' ) ? 'keep' : 'polylang';
		$choices = array(
			'polylang' => __( 'Sync like other custom fields', 'companion-for-polylang' ),
			'keep'     => __( 'Keep each translation\'s own text', 'companion-for-polylang' ),
		);
		?>
		<table class="form-table" role="presentation">
			<tbody>
				<tr>
					<th scope="row">
						<label for="cfpll-acf-text-sync"><?php esc_html_e( 'Text fields in live sync', 'companion-for-polylang' ); ?></label>
					</th>
					<td>
						<select id="cfpll-acf-text-sync" name="<?php echo esc_attr( $name_prefix . '[text_sync]' ); ?>" aria-describedby="cfpll-acf-text-sync-desc">
							<?php foreach ( $choices as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $current, $value ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
						<div class="description" id="cfpll-acf-text-sync-desc">
							<p><?php esc_html_e( 'Applies when Polylang syncs custom fields (Languages → Settings → Synchronization → Custom fields). With "Sync like other custom fields", a change to an ACF text, text area, WYSIWYG or link field is written to every translation, replacing its translated text.', 'companion-for-polylang' ); ?></p>
							<p><?php esc_html_e( 'Pick "Keep each translation\'s own text" when translations have their own text. Text then reaches a translation only where it has none yet, and new rows are still added. Images, files, links to posts and choices keep syncing. In a repeater or flexible content field that contains text, rows a translation already has are its own: reordering or deleting rows, or changing an image inside an existing row, has to be done on each translation too.', 'companion-for-polylang' ); ?></p>
						</div>
					</td>
				</tr>
			</tbody>
		</table>
		<?php
	}
}
