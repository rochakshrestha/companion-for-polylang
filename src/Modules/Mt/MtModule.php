<?php
/**
 * Optional machine translation with the site's own API key (docs/specs/machine-translation.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Mt;

use CompanionForPolylang\Modules\HasSettings;
use CompanionForPolylang\Options;
use CompanionForPolylang\Polylang\Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * Google Cloud Translation and Gemini drafts from the post list and on post save. Off by default.
 */
final class MtModule implements HasSettings {

	/**
	 * Module id.
	 */
	public const ID = 'mt';

	/**
	 * Action handler, built in register().
	 *
	 * @var MtAction|null
	 */
	private ?MtAction $action = null;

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
		return self::ID;
	}

	/**
	 * Title.
	 */
	public function title(): string {
		return __( 'Machine translation', 'companion-for-polylang' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Adds a post-list bulk action that creates draft translations with Google Cloud Translation or Gemini using the site\'s own API key, plus optional automatic translation when a post is saved. It translates only the title, content and excerpt.', 'companion-for-polylang' );
	}

	/**
	 * Polylang Pro offers translation features that overlap.
	 */
	public function overlaps_pro(): bool {
		return true;
	}

	/**
	 * Default settings.
	 *
	 * @return array{provider: string, model: string, max_requests: int, cache: bool, auto_translate: bool}
	 */
	public function default_settings(): array {
		return array(
			'provider'       => 'google',
			'model'          => 'gemini-4-helium',
			'max_requests'   => 100,
			'cache'          => true,
			'auto_translate' => true,
		);
	}

	/**
	 * Current settings merged over defaults (used by the action).
	 *
	 * @return array<string, mixed>
	 */
	public function settings(): array {
		return Options::module_settings( $this );
	}

	/**
	 * Sanitizes settings and stores a new key in the existing non-autoloaded secrets option.
	 *
	 * @param mixed $input Raw input.
	 * @return array{provider: string, model: string, max_requests: int, cache: bool, auto_translate: bool}
	 */
	public function sanitize_settings( mixed $input ): array {
		$input        = is_array( $input ) ? $input : array();
		$provider     = isset( $input['provider'] ) && is_string( $input['provider'] ) && in_array( $input['provider'], array( 'google', 'gemini' ), true ) ? $input['provider'] : 'google';
		$model        = isset( $input['model'] ) && is_string( $input['model'] ) ? preg_replace( '/[^a-z0-9.-]/i', '', trim( $input['model'] ) ) : '';
		$model        = is_string( $model ) && '' !== $model ? $model : 'gemini-4-helium';
		$max_requests = isset( $input['max_requests'] ) && is_numeric( $input['max_requests'] ) ? (int) $input['max_requests'] : 100;
		$max_requests = max( 1, min( 1000, $max_requests ) );
		$cache        = ! empty( $input['cache'] );
		$auto         = ! empty( $input['auto_translate'] );

		$secrets = get_option( Options::SECRETS_NAME );
		$secrets = is_array( $secrets ) ? $secrets : array();
		if ( ! empty( $input['remove_api_key'] ) ) {
			unset( $secrets['mt'] );
			delete_option( 'cfpll_mt_cache' );
			if ( array() === $secrets ) {
				delete_option( Options::SECRETS_NAME );
			} else {
				update_option( Options::SECRETS_NAME, $secrets, false );
			}
		} elseif ( isset( $input['api_key'] ) && is_string( $input['api_key'] ) ) {
			$key = trim( sanitize_text_field( $input['api_key'] ) );
			if ( '' !== $key ) {
				$secrets['mt'] = $key;
				update_option( Options::SECRETS_NAME, $secrets, false );
			}
		}
		if ( isset( $secrets['mt'] ) && is_string( $secrets['mt'] ) && '' !== $secrets['mt'] ) {
			update_option( 'cfpll_mt_key_set', '1', true );
		} else {
			update_option( 'cfpll_mt_key_set', '0', true );
		}

		return array(
			'provider'       => $provider,
			'model'          => $model,
			'max_requests'   => $max_requests,
			'cache'          => $cache,
			'auto_translate' => $auto,
		);
	}

	/**
	 * Gemini models offered in the settings dropdown.
	 *
	 * @return list<string>
	 */
	private function gemini_models(): array {
		return array(
			'gemini-4-helium',
			'gemini-2.5-pro',
			'gemini-2.5-flash-lite',
			'gemini-3.1-flash-lite',
			'gemini-3.5-flash-lite',
			'gemini-3.6-flash',
			'gemini-3.8-flash',
			'gemini-helium',
			'gemini-4-carbon',
			'gemini-4-neon',
		);
	}

	/**
	 * Renders the settings tab. The saved key is never printed back.
	 *
	 * @param array<string, mixed> $values      Current settings.
	 * @param string               $name_prefix Field name prefix.
	 */
	public function render_settings( array $values, string $name_prefix ): void {
		$provider         = isset( $values['provider'] ) && is_string( $values['provider'] ) ? $values['provider'] : 'google';
		$current_provider = 'gemini' === $provider ? 'gemini' : 'google';
		$model            = isset( $values['model'] ) && is_string( $values['model'] ) ? $values['model'] : 'gemini-4-helium';
		$secrets          = get_option( Options::SECRETS_NAME );
		$has_key          = is_array( $secrets ) && isset( $secrets['mt'] ) && is_string( $secrets['mt'] ) && '' !== $secrets['mt'];
		$links            = array(
			'google' => array(
				'key'   => array( __( 'Create an API key', 'companion-for-polylang' ), 'https://console.cloud.google.com/apis/credentials' ),
				'usage' => array( __( 'Check usage and quotas', 'companion-for-polylang' ), 'https://console.cloud.google.com/apis/dashboard' ),
			),
			'gemini' => array(
				'key'   => array( __( 'Get a Gemini API key', 'companion-for-polylang' ), 'https://aistudio.google.com/apikey' ),
				'usage' => array( __( 'Check API usage', 'companion-for-polylang' ), 'https://console.cloud.google.com/apis/dashboard' ),
			),
		);
		$current_links    = $links[ $current_provider ];
		?>
		<table class="form-table" role="presentation">
			<tbody>
				<tr>
					<th scope="row"><label for="cfpll-mt-provider"><?php esc_html_e( 'Provider', 'companion-for-polylang' ); ?></label></th>
					<td>
						<select id="cfpll-mt-provider" name="<?php echo esc_attr( $name_prefix . '[provider]' ); ?>">
							<option value="google" <?php selected( $provider, 'google' ); ?>><?php esc_html_e( 'Google Cloud Translation', 'companion-for-polylang' ); ?></option>
							<option value="gemini" <?php selected( $provider, 'gemini' ); ?>><?php esc_html_e( 'Gemini', 'companion-for-polylang' ); ?></option>
						</select>
					</td>
				</tr>
				<tr id="cfpll-mt-model-row"<?php echo 'gemini' === $current_provider ? '' : ' hidden'; ?>>
					<th scope="row"><label for="cfpll-mt-model"><?php esc_html_e( 'Gemini model', 'companion-for-polylang' ); ?></label></th>
					<td>
						<?php $models = $this->gemini_models(); ?>
						<select id="cfpll-mt-model" name="<?php echo esc_attr( $name_prefix . '[model]' ); ?>">
							<?php foreach ( $models as $option ) : ?>
								<option value="<?php echo esc_attr( $option ); ?>" <?php selected( $model, $option ); ?>><?php echo esc_html( $option ); ?></option>
							<?php endforeach; ?>
							<?php if ( ! in_array( $model, $models, true ) ) : ?>
								<option value="<?php echo esc_attr( $model ); ?>" selected><?php echo esc_html( $model ); ?></option>
							<?php endif; ?>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="cfpll-mt-max-requests"><?php esc_html_e( 'Maximum requests per run', 'companion-for-polylang' ); ?></label></th>
					<td>
						<input type="number" class="small-text" min="1" max="1000" step="1" id="cfpll-mt-max-requests" name="<?php echo esc_attr( $name_prefix . '[max_requests]' ); ?>" value="<?php echo esc_attr( (string) (int) ( $values['max_requests'] ?? 100 ) ); ?>" aria-describedby="cfpll-mt-max-requests-description" />
						<p class="description" id="cfpll-mt-max-requests-description"><?php esc_html_e( 'The bulk action stops before making more provider requests than this. Cached translations do not count. Each selected post sends one request per missing language, for up to 10 posts.', 'companion-for-polylang' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Automatic translation', 'companion-for-polylang' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( $name_prefix . '[auto_translate]' ); ?>" value="1" <?php checked( ! empty( $values['auto_translate'] ) ); ?> />
							<?php esc_html_e( 'Create missing draft translations and update auto-created translations when a post is saved', 'companion-for-polylang' ); ?>
						</label>
						<p class="description"><?php esc_html_e( 'Uses the selected provider on save and sends the post\'s title, content and excerpt. Existing translations that were not created automatically and translations you edited by hand are never overwritten. Provider charges apply.', 'companion-for-polylang' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Cached translations', 'companion-for-polylang' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( $name_prefix . '[cache]' ); ?>" value="1" <?php checked( ! empty( $values['cache'] ) ); ?> />
							<?php esc_html_e( 'Reuse translations for unchanged content instead of paying for the same request again', 'companion-for-polylang' ); ?>
						</label>
						<p class="description"><?php esc_html_e( 'The cache is kept in a non-autoloaded option on this site until the API key is removed, the plugin is uninstalled, or you turn this option off.', 'companion-for-polylang' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="cfpll-mt-key"><?php esc_html_e( 'API key', 'companion-for-polylang' ); ?></label></th>
					<td>
						<input type="password" class="regular-text" id="cfpll-mt-key" name="<?php echo esc_attr( $name_prefix . '[api_key]' ); ?>" value="" autocomplete="off" />
						<p class="description">
							<span class="cfpll-status-pill <?php echo $has_key ? 'is-good' : 'is-muted'; ?>">
								<?php echo esc_html( $has_key ? __( 'A key is saved. Leave this empty to keep it.', 'companion-for-polylang' ) : __( 'No key is saved yet.', 'companion-for-polylang' ) ); ?>
							</span>
						</p>
						<p>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( $name_prefix . '[remove_api_key]' ); ?>" value="1" />
								<?php esc_html_e( 'Remove saved API key', 'companion-for-polylang' ); ?>
							</label>
						</p>
						<p class="description">
							<?php esc_html_e( 'Google bills your project directly. Companion for Polylang does not track usage or costs.', 'companion-for-polylang' ); ?>
						</p>
						<p
							class="cfpll-mt-links"
							data-google-key-href="<?php echo esc_url( $links['google']['key'][1] ); ?>"
							data-google-key-label="<?php echo esc_attr( $links['google']['key'][0] ); ?>"
							data-google-usage-href="<?php echo esc_url( $links['google']['usage'][1] ); ?>"
							data-google-usage-label="<?php echo esc_attr( $links['google']['usage'][0] ); ?>"
							data-gemini-key-href="<?php echo esc_url( $links['gemini']['key'][1] ); ?>"
							data-gemini-key-label="<?php echo esc_attr( $links['gemini']['key'][0] ); ?>"
							data-gemini-usage-href="<?php echo esc_url( $links['gemini']['usage'][1] ); ?>"
							data-gemini-usage-label="<?php echo esc_attr( $links['gemini']['usage'][0] ); ?>"
						>
							<a class="cfpll-mt-link-key" href="<?php echo esc_url( $current_links['key'][1] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $current_links['key'][0] ); ?></a>
							&middot;
							<a class="cfpll-mt-link-usage" href="<?php echo esc_url( $current_links['usage'][1] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $current_links['usage'][0] ); ?></a>
						</p>
					</td>
				</tr>
			</tbody>
		</table>
		<?php
		$last = get_option( 'cfpll_mt_last_run' );
		if ( is_array( $last ) ) :
			?>
			<p class="description">
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: provider, 2: requests, 3: characters, 4: cache hits, 5: created translations, 6: skipped, 7: capped translations, 8: date and time. */
						__( 'Last run (%8$s) with %1$s: %2$d provider request(s), %3$d character(s) sent, %4$d cache hit(s), %5$d translation(s) created, %6$d post(s) skipped, %7$d translation(s) stopped by the cap.', 'companion-for-polylang' ),
						(string) ( $last['provider'] ?? '' ),
						(int) ( $last['requests'] ?? 0 ),
						(int) ( $last['characters'] ?? 0 ),
						(int) ( $last['cache_hits'] ?? 0 ),
						(int) ( $last['created'] ?? 0 ),
						(int) ( $last['skipped'] ?? 0 ),
						(int) ( $last['capped'] ?? 0 ),
						wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), (int) ( $last['time'] ?? 0 ) )
					)
				);
				?>
			</p>
			<?php
		endif;
	}

	/**
	 * Adds the hooks. Bulk action work is limited to the post list; the automatic save hook checks
	 * the module settings only when a post is actually saved.
	 *
	 * @param Adapter $polylang Polylang adapter.
	 */
	public function register( Adapter $polylang ): void {
		$action       = new MtAction( $polylang, $this, new MtProvider() );
		$this->action = $action;
		add_action( 'load-edit.php', array( $this, 'on_load_edit' ) );
		add_filter( 'removable_query_args', array( $action, 'removable_query_args' ) );
		add_action( 'admin_notices', array( $action, 'admin_notices' ) );
		add_action( 'admin_footer-edit.php', array( $action, 'estimate_script' ) );
		add_action( 'wp_after_insert_post', array( $action, 'on_save' ), 20, 4 );
	}

	/**
	 * Adds the action filters of the post type whose list is being loaded.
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
}
