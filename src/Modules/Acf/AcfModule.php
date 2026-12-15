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
 * duplicates content. Its `option_values` setting keeps one set of options page values for every
 * language (the default) or separate values per language (docs/specs/acf-option-values.md,
 * acf-gallery-clone-options.md). Its `text_sync` setting can keep a translation's own text out of live
 * sync (docs/specs/acf-sync-text.md).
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

		$settings     = Options::module_settings( $this );
		$keep_text    = 'keep' === ( $settings['text_sync'] ?? '' );
		$per_language = 'language' === ( $settings['option_values'] ?? '' );

		$attach = static function () use ( $ids, $blocks, $keep_text, $per_language ): void {
			$resolver = new FieldResolver();
			$blocks->use_resolver( $resolver );
			( new MetaFilter( $resolver, $ids ) )->register();
			( new ValueCache() )->register();
			if ( $per_language ) {
				( new OptionLanguage() )->register();
			} else {
				( new OptionRows() )->register();
			}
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
	 * Default settings: text syncs as Polylang decides (ACF-32), and an options page has one set of
	 * values for every language (ACF-38), so nothing changes until a site opts in.
	 *
	 * @return array<string, mixed>
	 */
	public function default_settings(): array {
		return array(
			'text_sync'     => 'polylang',
			'option_values' => 'shared',
		);
	}

	/**
	 * Any value other than `polylang` or `keep` is stored as `polylang` (ACF-32), and any value other than
	 * `shared` or `language` as `shared` (ACF-40).
	 *
	 * @param mixed $input Raw input.
	 * @return array<string, mixed>
	 */
	public function sanitize_settings( mixed $input ): array {
		$text_sync     = is_array( $input ) ? ( $input['text_sync'] ?? null ) : null;
		$option_values = is_array( $input ) ? ( $input['option_values'] ?? null ) : null;

		return array(
			'text_sync'     => 'keep' === $text_sync ? 'keep' : 'polylang',
			'option_values' => 'language' === $option_values ? 'language' : 'shared',
		);
	}

	/**
	 * The tab's two fields, and, while options pages share their values, a notice naming the languages
	 * whose separately saved values are not used (ACF-41).
	 *
	 * @param array<string, mixed> $values      Current values.
	 * @param string               $name_prefix Field name prefix.
	 */
	public function render_settings( array $values, string $name_prefix ): void {
		$current = 'keep' === ( $values['text_sync'] ?? '' ) ? 'keep' : 'polylang';
		$options = 'language' === ( $values['option_values'] ?? '' ) ? 'language' : 'shared';
		if ( 'shared' === $options ) {
			$unused = OptionRows::languages();
			if ( array() !== $unused ) {
				$message = sprintf(
					/* translators: %s: list of language names. */
					__( 'Options pages have values saved separately for %s. They are not used while options pages have the same values in every language. Nothing was deleted: choose "Separate values for each language" below to use them again.', 'companion-for-polylang' ),
					wp_sprintf_l( '%l', array_values( $unused ) )
				);
				echo '<div class="notice notice-info inline"><p>' . esc_html( $message ) . '</p></div>';
			}
		}
		$option_choices = array(
			'shared'   => __( 'Same values in every language', 'companion-for-polylang' ),
			'language' => __( 'Separate values for each language', 'companion-for-polylang' ),
		);
		$choices        = array(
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
				<tr>
					<th scope="row">
						<label for="cfpll-acf-option-values"><?php esc_html_e( 'Options pages', 'companion-for-polylang' ); ?></label>
					</th>
					<td>
						<select id="cfpll-acf-option-values" name="<?php echo esc_attr( $name_prefix . '[option_values]' ); ?>" aria-describedby="cfpll-acf-option-values-desc">
							<?php foreach ( $option_choices as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $options, $value ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
						<div class="description" id="cfpll-acf-option-values-desc">
							<p><?php esc_html_e( 'Applies to ACF options pages. With "Same values in every language", an options page has one set of values, whichever language is selected in the admin bar, as without this module.', 'companion-for-polylang' ); ?></p>
							<p><?php esc_html_e( 'Pick "Separate values for each language" when options pages hold text to translate. The values you save while a language is selected in the admin bar then belong to that language only, and a field never saved in a language shows the default language\'s value. Switching back keeps the separate values; they are used again when you switch to separate values.', 'companion-for-polylang' ); ?></p>
						</div>
					</td>
				</tr>
			</tbody>
		</table>
		<?php
	}
}
