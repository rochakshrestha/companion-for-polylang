<?php
/**
 * Translated URL slugs module (docs/specs/slug.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Slug;

use CompanionForPolylang\Modules\HasSettings;
use CompanionForPolylang\Options;
use CompanionForPolylang\Polylang\Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * A per-language base for each translated post type and taxonomy (`/fr/produits/chaise/`).
 */
final class SlugModule implements HasSettings {

	/**
	 * Polylang adapter, set by register() or built on first use.
	 *
	 * @var Adapter|null
	 */
	private ?Adapter $polylang = null;

	/**
	 * Module id.
	 */
	public function id(): string {
		return 'slug';
	}

	/**
	 * Title.
	 */
	public function title(): string {
		return __( 'Translated URL slugs', 'companion-for-polylang' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Gives each translated post type and taxonomy its own base in every language, such as /fr/produits/ next to /en/products/, in links, the language switcher, hreflang, canonical links and sitemaps.', 'companion-for-polylang' );
	}

	/**
	 * Polylang Pro translates slugs itself.
	 */
	public function overlaps_pro(): bool {
		return true;
	}

	/**
	 * Default module settings.
	 *
	 * @return array{bases: array<string, array<string, string>>, x_default: string, share_slugs: bool}
	 */
	public function default_settings(): array {
		return array(
			'bases'       => array(),
			'x_default'   => 'polylang',
			'share_slugs' => false,
		);
	}

	/**
	 * Sanitizes raw tab input (SLUG-07).
	 *
	 * @param mixed $input Raw input.
	 * @return array{bases: array<string, array<string, string>>, x_default: string, share_slugs?: bool}
	 */
	public function sanitize_settings( mixed $input ): array {
		return ( new Types( $this->adapter() ) )->sanitize( $input );
	}

	/**
	 * Adds the hooks.
	 *
	 * @param Adapter $polylang Polylang adapter.
	 */
	public function register( Adapter $polylang ): void {
		$this->polylang = $polylang;
		$rewriter       = new UrlRewriter(
			$polylang,
			new Types( $polylang ),
			fn(): array => Options::module_settings( $this )
		);
		$rewriter->hook();

		// Shared slugs, only in the directory URL mode like the rest of the module (SLUG-09). With the
		// option off nothing is hooked, so slugs behave as without Companion (SLUG-15).
		$settings = Options::module_settings( $this );
		if ( ! empty( $settings['share_slugs'] ) && 1 === (int) $polylang->option( 'force_lang' ) ) {
			( new SharedSlugs( $polylang ) )->hook();
		}
	}

	/**
	 * Echoes the tab: a note when the URL mode is not supported, one base field per translated type
	 * and language, the `x_default` choice and the pages that take a translated base.
	 *
	 * @param array<string, mixed> $values      Current values.
	 * @param string               $name_prefix Field name prefix.
	 */
	public function render_settings( array $values, string $name_prefix ): void {
		$polylang  = $this->adapter();
		$types     = new Types( $polylang );
		$languages = $polylang->language_names();
		$bases     = isset( $values['bases'] ) && is_array( $values['bases'] ) ? $values['bases'] : array();
		$x_default = isset( $values['x_default'] ) && is_string( $values['x_default'] ) ? $values['x_default'] : 'polylang';

		if ( 1 !== (int) $polylang->option( 'force_lang' ) ) {
			?>
			<div class="notice notice-warning inline cfpll-slug-url-mode">
				<p><?php esc_html_e( 'Translated bases work only when Polylang sets the language from the directory name in pretty permalinks (the directory URL mode, such as /fr/). With the current Polylang URL setting they change nothing.', 'companion-for-polylang' ); ?></p>
			</div>
			<?php
		}

		$this->render_bases( $types->all(), $languages, $bases, $name_prefix );
		$this->render_conflicts( $types, $languages, $bases );
		$this->render_x_default( $x_default, $name_prefix );
		$this->render_share( ! empty( $values['share_slugs'] ), $name_prefix );
	}

	/**
	 * The `share_slugs` switch (docs/specs/slug-share.md).
	 *
	 * @param bool   $on          Stored value.
	 * @param string $name_prefix Field name prefix.
	 */
	private function render_share( bool $on, string $name_prefix ): void {
		?>
		<h3><?php esc_html_e( 'Shared slugs', 'companion-for-polylang' ); ?></h3>
		<p class="cfpll-slug-share">
			<label>
				<input type="checkbox" name="<?php echo esc_attr( $name_prefix . '[share_slugs]' ); ?>" value="1" aria-describedby="cfpll-slug-share-description" <?php checked( $on ); ?> />
				<?php esc_html_e( 'Let translations keep the same slug, such as /en/contact/ and /fr/contact/', 'companion-for-polylang' ); ?>
			</label>
		</p>
		<p class="description" id="cfpll-slug-share-description">
			<?php esc_html_e( 'Applies to posts, pages and terms saved from now on; slugs already made unique are not renamed. Switching it off renames nothing either, but a page that shares its slug with a translation may then open in only one of the languages until it gets a slug of its own.', 'companion-for-polylang' ); ?>
		</p>
		<?php
	}

	/**
	 * One table per translated type, one text field per language.
	 *
	 * @param array<string, array{label: string, base: string, front: string, archive: bool}> $types       Types.
	 * @param array<string, string>                                                           $languages   Language names by slug.
	 * @param array<mixed>                                                                    $bases       Stored bases.
	 * @param string                                                                          $name_prefix Field name prefix.
	 */
	private function render_bases( array $types, array $languages, array $bases, string $name_prefix ): void {
		?>
		<h3><?php esc_html_e( 'Bases', 'companion-for-polylang' ); ?></h3>
		<?php if ( array() === $types ) : ?>
			<p class="cfpll-slug-no-types"><?php esc_html_e( 'No translated post type or taxonomy has a URL base.', 'companion-for-polylang' ); ?></p>
			<?php
			return;
		endif;
		?>
		<p class="description"><?php esc_html_e( 'Leave a field empty to keep the registered base in that language.', 'companion-for-polylang' ); ?></p>
		<p class="description cfpll-inline-hint"><?php esc_html_e( 'For example, enter produits for French to create /fr/produits/.', 'companion-for-polylang' ); ?></p>
		<?php foreach ( $types as $key => $meta ) : ?>
			<?php $stored = isset( $bases[ $key ] ) && is_array( $bases[ $key ] ) ? $bases[ $key ] : array(); ?>
			<table class="form-table cfpll-slug-type" role="presentation">
				<caption class="screen-reader-text"><?php echo esc_html( $meta['label'] ); ?></caption>
				<tbody>
					<tr>
						<th scope="row" colspan="2">
							<?php
							printf(
								/* translators: 1: post type or taxonomy name, 2: its registered URL base. */
								esc_html__( '%1$s (registered base: %2$s)', 'companion-for-polylang' ),
								esc_html( $meta['label'] ),
								'<code>' . esc_html( $meta['base'] ) . '</code>'
							);
							?>
						</th>
					</tr>
					<?php foreach ( $languages as $lang => $name ) : ?>
						<?php
						$field_id = 'cfpll-slug-' . sanitize_html_class( str_replace( ':', '-', $key ) ) . '-' . sanitize_html_class( $lang );
						$value    = isset( $stored[ $lang ] ) && is_string( $stored[ $lang ] ) ? self::readable( $stored[ $lang ] ) : '';
						?>
						<tr>
							<th scope="row"><label for="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $name ); ?></label></th>
							<td>
								<input
									type="text"
									class="regular-text code"
									id="<?php echo esc_attr( $field_id ); ?>"
									name="<?php echo esc_attr( $name_prefix . '[bases][' . $key . '][' . $lang . ']' ); ?>"
									value="<?php echo esc_attr( $value ); ?>"
									placeholder="<?php echo esc_attr( $meta['base'] ); ?>"
								/>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endforeach; ?>
		<?php
	}

	/**
	 * Lists published pages whose slug is a translated base in their language: the base wins, so
	 * such a page is reachable only through its `?page_id=` URL.
	 *
	 * @param Types                 $types     Types.
	 * @param array<string, string> $languages Language names by slug.
	 * @param array<mixed>          $bases     Stored bases.
	 */
	private function render_conflicts( Types $types, array $languages, array $bases ): void {
		$conflicts = array();
		foreach ( $bases as $per_language ) {
			if ( ! is_array( $per_language ) ) {
				continue;
			}
			foreach ( $per_language as $lang => $base ) {
				if ( ! is_string( $lang ) || ! is_string( $base ) || ! isset( $languages[ $lang ] ) ) {
					continue;
				}
				foreach ( $types->pages_with_slug( $base, $lang ) as $page_id ) {
					$conflicts[ $page_id ] = array( $base, $languages[ $lang ] );
				}
			}
		}
		if ( array() === $conflicts ) {
			return;
		}
		?>
		<div class="notice notice-warning inline cfpll-slug-conflicts">
			<p><?php esc_html_e( 'These pages have the same slug as a translated base in their language. The base wins, so each page opens only through its ?page_id= link until you change the base or the page slug:', 'companion-for-polylang' ); ?></p>
			<ul>
				<?php foreach ( $conflicts as $page_id => list( $base, $language ) ) : ?>
					<li>
						<?php
						printf(
							/* translators: 1: page title, 2: language name, 3: the slug shared by the page and a base. */
							esc_html__( '%1$s (%2$s): %3$s', 'companion-for-polylang' ),
							esc_html( get_the_title( $page_id ) ),
							esc_html( $language ),
							'<code>' . esc_html( self::readable( $base ) ) . '</code>'
						);
						?>
					</li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php
	}

	/**
	 * The `x_default` choice.
	 *
	 * @param string $current     Stored value.
	 * @param string $name_prefix Field name prefix.
	 */
	private function render_x_default( string $current, string $name_prefix ): void {
		$choices = array(
			'polylang'         => __( 'As Polylang outputs it', 'companion-for-polylang' ),
			'default_language' => __( 'Point to the default language version of each page', 'companion-for-polylang' ),
			'off'              => __( 'None', 'companion-for-polylang' ),
		);
		?>
		<h3><?php esc_html_e( 'hreflang x-default', 'companion-for-polylang' ); ?></h3>
		<fieldset class="cfpll-slug-x-default">
			<legend class="screen-reader-text"><?php esc_html_e( 'hreflang x-default', 'companion-for-polylang' ); ?></legend>
			<?php foreach ( $choices as $value => $label ) : ?>
				<p>
					<label>
						<input type="radio" name="<?php echo esc_attr( $name_prefix . '[x_default]' ); ?>" value="<?php echo esc_attr( $value ); ?>" <?php checked( $current, $value ); ?> />
						<?php echo esc_html( $label ); ?>
					</label>
				</p>
			<?php endforeach; ?>
		</fieldset>
		<?php
	}

	/**
	 * A stored base as readable text for the settings screen. WordPress keeps non-Latin slugs
	 * percent-encoded; decoding here is for display only, the stored value stays URL-encoded.
	 *
	 * @param string $base Stored base slug.
	 */
	private static function readable( string $base ): string {
		return rawurldecode( $base );
	}

	/**
	 * Polylang adapter.
	 */
	private function adapter(): Adapter {
		if ( null === $this->polylang ) {
			$this->polylang = new Adapter();
		}
		return $this->polylang;
	}
}
