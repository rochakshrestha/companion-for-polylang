<?php
/**
 * Basic synchronization module (docs/specs/sync.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Sync;

use CompanionForPolylang\Modules\HasSettings;
use CompanionForPolylang\Options;
use CompanionForPolylang\Polylang\Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps chosen custom fields in sync between translations, per post type and optionally from one
 * language only, on top of Polylang's all-or-nothing custom-field sync.
 */
final class SyncModule implements HasSettings {

	/**
	 * Polylang adapter.
	 *
	 * @var Adapter|null
	 */
	private ?Adapter $polylang = null;

	/**
	 * Module id.
	 */
	public function id(): string {
		return 'sync';
	}

	/**
	 * Title.
	 */
	public function title(): string {
		return __( 'Basic synchronization', 'companion-for-polylang' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Keeps the custom fields you choose in sync between translations, for every or one post type, and from every or one language.', 'companion-for-polylang' );
	}

	/**
	 * Polylang Pro has its own synchronization features.
	 */
	public function overlaps_pro(): bool {
		return true;
	}

	/**
	 * Default module settings.
	 *
	 * @return array{rules: array<int, array{key: string, post_type: string, source: string}>}
	 */
	public function default_settings(): array {
		return array( 'rules' => array() );
	}

	/**
	 * Sanitizes raw tab input (SYNC-08).
	 *
	 * @param mixed $input Raw input.
	 * @return array{rules: array<int, array{key: string, post_type: string, source: string}>}
	 */
	public function sanitize_settings( mixed $input ): array {
		$rules = is_array( $input ) && isset( $input['rules'] ) ? $input['rules'] : array();
		return array( 'rules' => Rules::sanitize( $rules, $this->adapter() ) );
	}

	/**
	 * Adds the rule filter when there are rules.
	 *
	 * @param Adapter $polylang Polylang adapter.
	 */
	public function register( Adapter $polylang ): void {
		$this->polylang = $polylang;
		$settings       = Options::module_settings( $this );
		$rules          = Rules::from_stored( $settings['rules'] ?? array() );
		if ( array() === $rules ) {
			return;
		}
		( new RuleFilter( $rules, $polylang ) )->register();
	}

	/**
	 * Renders the Sync tab: what syncs now, then the rules form (SYNC-08).
	 *
	 * @param array<string, mixed> $values      Current settings merged over defaults.
	 * @param string               $name_prefix Form field name prefix.
	 */
	public function render_settings( array $values, string $name_prefix ): void {
		$rules      = Rules::from_stored( $values['rules'] ?? array() );
		$languages  = $this->adapter()->language_names();
		$post_types = $this->post_types();
		$pll_sync   = $this->adapter()->polylang_sync_keys();

		$this->render_summary( $rules, $pll_sync, $languages );
		$this->render_form( $rules, $name_prefix, $languages, $post_types );
	}

	/**
	 * What currently syncs: Polylang's own options, then each rule with its scope and source.
	 *
	 * @param array<int, array{key: string, post_type: string, source: string}> $rules     Rules.
	 * @param string[]                                                          $pll_sync  Polylang's active sync options.
	 * @param array<string, string>                                             $languages Language names by slug.
	 */
	private function render_summary( array $rules, array $pll_sync, array $languages ): void {
		$labels = self::polylang_sync_labels();
		$active = array();
		foreach ( $pll_sync as $key ) {
			$active[] = $labels[ $key ] ?? $key;
		}
		?>
		<h3><?php esc_html_e( 'What syncs now', 'companion-for-polylang' ); ?></h3>
		<p>
			<strong><?php esc_html_e( 'Polylang global settings:', 'companion-for-polylang' ); ?></strong>
			<?php echo esc_html( array() === $active ? __( 'none', 'companion-for-polylang' ) : implode( ', ', $active ) ); ?>
		</p>
		<?php if ( array() === $rules ) : ?>
			<p><?php esc_html_e( 'Companion rules: none yet.', 'companion-for-polylang' ); ?></p>
			<?php
			return;
		endif;
		$post_meta_on = in_array( 'post_meta', $pll_sync, true );
		?>
		<p><strong><?php esc_html_e( 'Companion rules:', 'companion-for-polylang' ); ?></strong></p>
		<ul class="cfpll-sync-rules">
			<?php foreach ( $rules as $rule ) : ?>
				<li>
					<code><?php echo esc_html( $rule['key'] ); ?></code>
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: post type scope, 2: source language. */
							__( '— %1$s, from %2$s', 'companion-for-polylang' ),
							'' === $rule['post_type'] ? __( 'all translated post types', 'companion-for-polylang' ) : $rule['post_type'],
							Rules::ANY === $rule['source'] ? __( 'any language', 'companion-for-polylang' ) : ( $languages[ $rule['source'] ] ?? $rule['source'] )
						)
					);
					?>
					<?php if ( $post_meta_on && Rules::ANY !== $rule['source'] && ! is_protected_meta( $rule['key'], 'post' ) ) : ?>
						<br /><em class="cfpll-sync-warning"><?php esc_html_e( "Polylang's Custom fields sync is on, so this field also syncs from every other language.", 'companion-for-polylang' ); ?></em>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php
	}

	/**
	 * The rules form: one row per rule plus an empty row to add one. A row with an empty key is removed on save.
	 *
	 * @param array<int, array{key: string, post_type: string, source: string}> $rules       Rules.
	 * @param string                                                            $name_prefix Field name prefix.
	 * @param array<string, string>                                             $languages   Language names by slug.
	 * @param array<string, string>                                             $post_types  Translated post type labels by name.
	 */
	private function render_form( array $rules, string $name_prefix, array $languages, array $post_types ): void {
		$rows   = $rules;
		$rows[] = array(
			'key'       => '',
			'post_type' => '',
			'source'    => Rules::ANY,
		);
		?>
		<h3><?php esc_html_e( 'Rules', 'companion-for-polylang' ); ?></h3>
		<p class="description"><?php esc_html_e( 'Each rule keeps one custom field equal across translations. Clear a field name to remove its rule.', 'companion-for-polylang' ); ?></p>
		<p class="description cfpll-inline-hint"><?php esc_html_e( 'For example, keep price or phone_number the same across every translation.', 'companion-for-polylang' ); ?></p>
		<table class="widefat striped cfpll-sync-form" role="presentation">
			<tbody>
			<?php foreach ( $rows as $i => $row ) : ?>
				<?php
				$base = $name_prefix . '[rules][' . $i . ']';
				$id   = 'cfpll-sync-' . $i;
				?>
				<tr>
					<td>
						<label for="<?php echo esc_attr( $id . '-key' ); ?>"><?php esc_html_e( 'Custom field name', 'companion-for-polylang' ); ?></label>
						<input type="text" class="regular-text code" id="<?php echo esc_attr( $id . '-key' ); ?>" name="<?php echo esc_attr( $base . '[key]' ); ?>" value="<?php echo esc_attr( $row['key'] ); ?>" />
					</td>
					<td>
						<label for="<?php echo esc_attr( $id . '-post-type' ); ?>"><?php esc_html_e( 'Post type', 'companion-for-polylang' ); ?></label>
						<select id="<?php echo esc_attr( $id . '-post-type' ); ?>" name="<?php echo esc_attr( $base . '[post_type]' ); ?>">
							<option value="" <?php selected( $row['post_type'], '' ); ?>><?php esc_html_e( 'All translated post types', 'companion-for-polylang' ); ?></option>
							<?php foreach ( $post_types as $name => $label ) : ?>
								<option value="<?php echo esc_attr( $name ); ?>" <?php selected( $row['post_type'], $name ); ?>><?php echo esc_html( $label . ' (' . $name . ')' ); ?></option>
							<?php endforeach; ?>
						</select>
					</td>
					<td>
						<label for="<?php echo esc_attr( $id . '-source' ); ?>"><?php esc_html_e( 'Sync from', 'companion-for-polylang' ); ?></label>
						<select id="<?php echo esc_attr( $id . '-source' ); ?>" name="<?php echo esc_attr( $base . '[source]' ); ?>">
							<option value="<?php echo esc_attr( Rules::ANY ); ?>" <?php selected( $row['source'], Rules::ANY ); ?>><?php esc_html_e( 'Any language', 'companion-for-polylang' ); ?></option>
							<?php foreach ( $languages as $slug => $name ) : ?>
								<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $row['source'], $slug ); ?>><?php echo esc_html( $name ); ?></option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Translated post types, label by name.
	 *
	 * @return array<string, string>
	 */
	private function post_types(): array {
		$out = array();
		foreach ( get_post_types( array(), 'objects' ) as $name => $object ) {
			if ( $this->adapter()->is_translated_post_type( (string) $name ) ) {
				$out[ (string) $name ] = (string) $object->label;
			}
		}
		return $out;
	}

	/**
	 * Labels of Polylang's sync options (`options['sync']` keys).
	 *
	 * @return array<string, string>
	 */
	private static function polylang_sync_labels(): array {
		return array(
			'taxonomies'        => __( 'Taxonomies', 'companion-for-polylang' ),
			'post_meta'         => __( 'Custom fields', 'companion-for-polylang' ),
			'comment_status'    => __( 'Comment status', 'companion-for-polylang' ),
			'ping_status'       => __( 'Ping status', 'companion-for-polylang' ),
			'sticky_posts'      => __( 'Sticky posts', 'companion-for-polylang' ),
			'post_date'         => __( 'Published date', 'companion-for-polylang' ),
			'post_format'       => __( 'Post format', 'companion-for-polylang' ),
			'post_parent'       => __( 'Page parent', 'companion-for-polylang' ),
			'_wp_page_template' => __( 'Page template', 'companion-for-polylang' ),
			'menu_order'        => __( 'Page order', 'companion-for-polylang' ),
			'_thumbnail_id'     => __( 'Featured image', 'companion-for-polylang' ),
		);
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
