<?php
/**
 * Settings page under Polylang's "Languages" menu.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Admin;

use CompanionForPolylang\Dependency;
use CompanionForPolylang\Modules\HasSettings;
use CompanionForPolylang\Options;
use CompanionForPolylang\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Languages → Companion.
 */
final class Settings {

	public const PAGE_SLUG   = 'cfpll';
	public const PARENT_SLUG = 'mlang'; // Polylang's menu slug, see docs/polylang-api.md.
	public const CAPABILITY  = 'manage_options';
	public const GROUP       = 'cfpll';
	public const MODULES_TAB = 'modules';

	/**
	 * Plugin instance.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin instance.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Adds hooks.
	 */
	public function hook(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ), 20 ); // After Polylang adds its menu.
		add_action( 'admin_init', array( $this, 'register_setting' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( CFPLL_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * Adds the shared admin stylesheet and script on Companion screens only.
	 */
	public function enqueue_assets(): void {
		$screen    = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$screen_id = $screen instanceof \WP_Screen ? (string) $screen->id : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only fallback screen check against known slugs.
		$page    = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$screens = array( 'languages_page_cfpll', 'languages_page_cfpll-status', 'languages_page_cfpll-seo-audit', 'tools_page_cfpll-xliff', 'tools_page_cfpll-tpi-bundle' );
		$pages   = array( self::PAGE_SLUG, 'cfpll-status', 'cfpll-seo-audit', 'cfpll-xliff', 'cfpll-tpi-bundle' );
		$is_ours = '' !== $screen_id ? in_array( $screen_id, $screens, true ) : in_array( $page, $pages, true );
		if ( ! $is_ours ) {
			return;
		}
		wp_enqueue_style(
			'cfpll-admin',
			plugins_url( 'assets/css/admin.css', CFPLL_FILE ),
			array(),
			CFPLL_VERSION
		);
		wp_enqueue_script(
			'cfpll-admin',
			plugins_url( 'assets/js/admin.js', CFPLL_FILE ),
			array(),
			CFPLL_VERSION,
			true
		);
	}

	/**
	 * Registers the submenu page.
	 */
	public function add_page(): void {
		add_submenu_page(
			self::PARENT_SLUG,
			__( 'Companion for Polylang', 'companion-for-polylang' ),
			__( 'Companion', 'companion-for-polylang' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Registers the option with the Settings API (handles nonce and capability on save).
	 */
	public function register_setting(): void {
		register_setting(
			self::GROUP,
			Options::OPTION_NAME,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => Options::defaults(),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Sanitize callback. Saves only the tab named in `_tab` and keeps every other key.
	 *
	 * Without `_tab` the input is a whole option: WordPress passes the first result back in when it
	 * sanitizes twice (first save on a fresh site), so the switches and every module's settings are
	 * sanitized again from it, which gives the same result.
	 *
	 * @param mixed $input Raw input.
	 * @return array<mixed>
	 */
	public function sanitize( $input ): array {
		$registry = $this->plugin->registry();
		$input    = is_array( $input ) ? $input : array();
		$tab      = isset( $input['_tab'] ) && is_string( $input['_tab'] ) ? $input['_tab'] : null;
		$out      = Options::raw();
		unset( $out['_tab'] );
		$out['modules'] = Options::get()['modules'];

		if ( null === $tab || self::MODULES_TAB === $tab ) {
			$out['modules'] = Options::sanitize( $input, $registry->ids() )['modules'];
		}
		foreach ( $registry->with_settings() as $id => $module ) {
			if ( ( null === $tab && array_key_exists( $id, $input ) ) || $id === $tab ) {
				$out[ $id ] = $module->sanitize_settings( $input[ $id ] ?? array() );
			}
		}
		return $out;
	}

	/**
	 * The tab being viewed: a module id with settings, or the Modules tab.
	 *
	 * Read-only view selection, so no nonce. The value must equal a module id exactly.
	 */
	private function current_tab(): string {
		$requested = isset( $_GET['tab'] ) ? wp_unslash( $_GET['tab'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared to known ids only, never output.
		if ( ! is_string( $requested ) ) {
			return self::MODULES_TAB;
		}
		return isset( $this->plugin->registry()->with_settings()[ $requested ] ) ? $requested : self::MODULES_TAB;
	}

	/**
	 * Adds a "Settings" link on the Plugins screen.
	 *
	 * @param string[] $links Existing links.
	 * @return string[]
	 */
	public function action_links( array $links ): array {
		$url = admin_url( 'admin.php?page=' . self::PAGE_SLUG );
		array_unshift(
			$links,
			sprintf( '<a href="%s">%s</a>', esc_url( $url ), esc_html__( 'Settings', 'companion-for-polylang' ) )
		);
		return $links;
	}

	/**
	 * Renders the page: the plugin header, the tab links and current tab, then the disclaimer.
	 */
	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$tab = $this->current_tab();
		?>
		<div class="wrap cfpll-admin cfpll-settings">
			<header class="cfpll-page-header">
				<h1><?php esc_html_e( 'Companion for Polylang', 'companion-for-polylang' ); ?></h1>
				<span class="cfpll-version-badge" aria-hidden="true">v<?php echo esc_html( CFPLL_VERSION ); ?></span>
				<p class="cfpll-page-tagline"><?php esc_html_e( 'Extra features for free Polylang: translated slugs, content duplication, field sync, media, SEO and more.', 'companion-for-polylang' ); ?></p>
			</header>

			<?php $this->render_summary( $tab ); ?>
			<?php
			$this->render_tab_links( $tab );
			$with_settings = $this->plugin->registry()->with_settings();
			if ( isset( $with_settings[ $tab ] ) ) {
				$this->render_module_tab( $with_settings[ $tab ] );
			} else {
				$this->render_modules_tab();
			}
			?>

			<div class="notice notice-info inline cfpll-disclaimer">
				<p>
					<?php esc_html_e( 'Companion for Polylang is an independent, free add-on for free Polylang. It is not affiliated with or endorsed by WP SYNTEX, the makers of Polylang.', 'companion-for-polylang' ); ?>
				</p>
				<p>
					<a href="https://polylang.pro/documentation/"><?php esc_html_e( 'Official Polylang documentation', 'companion-for-polylang' ); ?></a>
					&middot;
					<a href="https://polylang.pro/"><?php esc_html_e( 'For official premium support and advanced features, see Polylang Pro', 'companion-for-polylang' ); ?></a>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * Tab links: Modules first, then one per enabled module with settings, in registry order.
	 * An off or held-back module's tab still appears as the active tab while it is viewed from its
	 * module card's Settings link.
	 *
	 * @param string $current Current tab.
	 */
	private function render_tab_links( string $current ): void {
		$base     = admin_url( 'admin.php?page=' . self::PAGE_SLUG );
		$registry = $this->plugin->registry();
		$settings = Options::get();
		$blocked  = $registry->blocked_by_pro();
		$tabs     = array( self::MODULES_TAB => array( __( 'Modules', 'companion-for-polylang' ), $base ) );
		foreach ( $registry->with_settings() as $id => $module ) {
			$id      = (string) $id;
			$enabled = $registry->switched_on( $settings['modules'], $id ) && ! in_array( $id, $blocked, true );
			if ( ! $enabled && $id !== $current ) {
				continue;
			}
			$label = $module->title();
			if ( ! $enabled ) {
				/* translators: %s: module title. */
				$label = sprintf( __( '%s (off)', 'companion-for-polylang' ), $label );
			}
			$tabs[ $id ] = array( $label, add_query_arg( 'tab', $id, $base ) );
		}
		?>
		<nav class="nav-tab-wrapper cfpll-tabs" aria-label="<?php esc_attr_e( 'Companion settings', 'companion-for-polylang' ); ?>">
			<?php
			foreach ( $tabs as $id => list( $label, $url ) ) {
				if ( $id === $current ) {
					printf( '<a href="%s" class="nav-tab nav-tab-active" aria-current="page">%s</a>', esc_url( $url ), esc_html( $label ) );
				} else {
					printf( '<a href="%s" class="nav-tab">%s</a>', esc_url( $url ), esc_html( $label ) );
				}
			}
			?>
		</nav>
		<?php
	}

	/**
	 * Module categories used by the filter on the Modules tab.
	 *
	 * @return array<string, string>
	 */
	private function module_groups(): array {
		return array(
			'content'     => __( 'Content and fields', 'companion-for-polylang' ),
			'translation' => __( 'Translation', 'companion-for-polylang' ),
			'seo'         => __( 'SEO and status', 'companion-for-polylang' ),
			'import'      => __( 'Import and export', 'companion-for-polylang' ),
			'other'       => __( 'Other', 'companion-for-polylang' ),
		);
	}

	/**
	 * Category of one module.
	 *
	 * @param string $id Module id.
	 */
	private function module_group( string $id ): string {
		$groups = array(
			'dup'        => 'content',
			'bulk'       => 'content',
			'media'      => 'content',
			'sync'       => 'content',
			'acf'        => 'content',
			'blk'        => 'content',
			'chrome'     => 'translation',
			'mt'         => 'translation',
			'slug'       => 'seo',
			'health'     => 'seo',
			'status'     => 'seo',
			'tpi'        => 'import',
			'tpi_bundle' => 'import',
			'xliff'      => 'import',
		);
		return $groups[ $id ] ?? 'other';
	}

	/**
	 * Save bar and unsaved-changes indicator of a settings form.
	 */
	private function render_save_bar(): void {
		?>
		<div class="cfpll-save-bar">
			<?php submit_button( __( 'Save Changes', 'companion-for-polylang' ), 'primary', 'submit', false ); ?>
			<span class="cfpll-unsaved" role="status" aria-live="polite" hidden><?php esc_html_e( 'Unsaved changes', 'companion-for-polylang' ); ?></span>
		</div>
		<?php
	}

	/**
	 * The Modules tab: one on/off switch per registered module.
	 */
	private function render_modules_tab(): void {
		$settings = Options::get();
		$registry = $this->plugin->registry();
		$modules  = $registry->all();
		$pro      = Dependency::PRO_ACTIVE === $this->plugin->status();
		$count    = count( $modules );
		?>
		<form method="post" action="options.php" class="cfpll-form">
			<?php
			settings_fields( self::GROUP );
			$this->render_tab_field( self::MODULES_TAB );
			if ( ! empty( $modules ) ) {
				$this->render_save_bar();
			}
			?>
			<div class="cfpll-panel">
				<div class="cfpll-panel-header">
					<h2><?php esc_html_e( 'Modules', 'companion-for-polylang' ); ?></h2>
					<?php
					$on = 0;
					foreach ( array_keys( $modules ) as $id ) {
						if ( $registry->switched_on( $settings['modules'], $id ) ) {
							++$on;
						}
					}
					?>
					<?php /* translators: 1: modules on, 2: total modules. */ ?>
					<p class="cfpll-modules-count" data-total="<?php echo esc_attr( (string) $count ); ?>" data-template="<?php echo esc_attr__( '%1$d of %2$d modules on.', 'companion-for-polylang' ); ?>" aria-live="polite">
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: modules on, 2: total modules. */
								__( '%1$d of %2$d modules on.', 'companion-for-polylang' ),
								$on,
								$count
							)
						);
						?>
					</p>
				</div>
				<div class="cfpll-panel-body">
					<?php if ( empty( $modules ) ) : ?>
						<p class="cfpll-no-modules cfpll-empty-state"><?php esc_html_e( 'No modules are available yet.', 'companion-for-polylang' ); ?></p>
					<?php else : ?>
						<div class="cfpll-module-toolbar">
							<div class="cfpll-module-search-wrap">
								<label class="screen-reader-text" for="cfpll-module-search"><?php esc_html_e( 'Filter modules', 'companion-for-polylang' ); ?></label>
								<input type="search" id="cfpll-module-search" class="cfpll-module-search" placeholder="<?php echo esc_attr__( 'Search modules…', 'companion-for-polylang' ); ?>" />
							</div>
							<div class="cfpll-module-group-wrap">
								<label class="screen-reader-text" for="cfpll-module-group"><?php esc_html_e( 'Module category', 'companion-for-polylang' ); ?></label>
								<select id="cfpll-module-group" class="cfpll-module-group">
									<option value=""><?php esc_html_e( 'All modules', 'companion-for-polylang' ); ?></option>
									<?php foreach ( $this->module_groups() as $group => $label ) : ?>
										<option value="<?php echo esc_attr( $group ); ?>"><?php echo esc_html( $label ); ?></option>
									<?php endforeach; ?>
								</select>
							</div>
						</div>
						<div class="cfpll-module-grid" data-on-label="<?php echo esc_attr__( 'On', 'companion-for-polylang' ); ?>" data-off-label="<?php echo esc_attr__( 'Off', 'companion-for-polylang' ); ?>">
							<?php foreach ( $modules as $id => $module ) : ?>
								<?php
								$field_id = 'cfpll-module-' . $id;
								$blocked  = $pro && $module->overlaps_pro();
								$is_on    = $registry->switched_on( $settings['modules'], $id );
								$search   = wp_strip_all_tags( $module->title() . ' ' . $module->description() );
								?>
								<div class="cfpll-module-card<?php echo $is_on ? ' is-on' : ' is-off'; ?><?php echo $blocked ? ' is-blocked' : ''; ?>" data-module="<?php echo esc_attr( (string) $id ); ?>" data-group="<?php echo esc_attr( $this->module_group( (string) $id ) ); ?>" data-search="<?php echo esc_attr( $search ); ?>">
									<div class="cfpll-module-card-top">
										<input
											type="checkbox"
											id="<?php echo esc_attr( $field_id ); ?>"
											name="<?php echo esc_attr( Options::OPTION_NAME . '[modules][' . $id . ']' ); ?>"
											value="1"
											aria-describedby="<?php echo esc_attr( $field_id . '-desc' ); ?>"
											<?php checked( $is_on ); ?>
											<?php disabled( $blocked ); ?>
										/>
										<label for="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $module->title() ); ?></label>
										<span class="cfpll-state-badge<?php echo $is_on ? ' is-on' : ' is-off'; ?>" aria-live="polite"><?php echo esc_html( $is_on ? __( 'On', 'companion-for-polylang' ) : __( 'Off', 'companion-for-polylang' ) ); ?></span>
									</div>
									<p class="description" id="<?php echo esc_attr( $field_id . '-desc' ); ?>">
										<?php echo esc_html( $module->description() ); ?>
										<?php if ( $blocked ) : ?>
											<strong><?php esc_html_e( 'Off while Polylang Pro is active.', 'companion-for-polylang' ); ?></strong>
										<?php endif; ?>
										<?php if ( $module instanceof HasSettings ) : ?>
											<a href="<?php echo esc_url( add_query_arg( 'tab', $id, admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ) ); ?>"><?php esc_html_e( 'Settings', 'companion-for-polylang' ); ?></a>
										<?php endif; ?>
									</p>
								</div>
							<?php endforeach; ?>
						</div>
						<p class="cfpll-no-match cfpll-empty-state" id="cfpll-modules-no-match" hidden><?php esc_html_e( 'No modules match your filters.', 'companion-for-polylang' ); ?></p>
					<?php endif; ?>
				</div>
			</div>
		</form>
		<?php
	}

	/**
	 * A module's own tab: a note when the module is not running, then its fields.
	 *
	 * @param HasSettings $module Module.
	 */
	private function render_module_tab( HasSettings $module ): void {
		$id = $module->id();
		if ( in_array( $id, $this->plugin->registry()->blocked_by_pro(), true ) ) {
			$note = __( 'This module is off while Polylang Pro is active, because Polylang Pro has a similar feature. Its settings are kept.', 'companion-for-polylang' );
		} elseif ( ! Options::is_module_enabled( $id ) ) {
			$note = __( 'This module is switched off. Its settings are kept and apply once you switch it on in the Modules tab.', 'companion-for-polylang' );
		} else {
			$note = '';
		}
		?>
		<form method="post" action="options.php" class="cfpll-form">
			<?php
			settings_fields( self::GROUP );
			$this->render_tab_field( $id );
			$this->render_save_bar();
			?>
			<div class="cfpll-panel">
				<div class="cfpll-panel-header">
					<h2><?php echo esc_html( $module->title() ); ?></h2>
					<p class="cfpll-panel-description"><?php echo esc_html( $module->description() ); ?></p>
				</div>
				<?php if ( '' !== $note ) : ?>
					<div class="notice notice-warning inline cfpll-module-off"><p><?php echo esc_html( $note ); ?></p></div>
				<?php endif; ?>
				<div class="cfpll-panel-body">
					<?php $module->render_settings( Options::module_settings( $module ), Options::OPTION_NAME . '[' . $id . ']' ); ?>
				</div>
			</div>
		</form>
		<?php
	}

	/**
	 * The hidden field naming the tab a form saves (see sanitize()).
	 *
	 * @param string $tab Tab id.
	 */
	private function render_tab_field( string $tab ): void {
		printf(
			'<input type="hidden" name="%s" value="%s" />',
			esc_attr( Options::OPTION_NAME . '[_tab]' ),
			esc_attr( $tab )
		);
	}
	/**
	 * The "At a glance" panel: Polylang and language status, modules on, and the multilingual check panel.
	 *
	 * @param string $tab Current tab.
	 */
	private function render_summary( string $tab ): void {
		$settings = Options::get();
		$registry = $this->plugin->registry();
		$modules  = $registry->all();
		$on       = 0;
		foreach ( array_keys( $modules ) as $id ) {
			if ( $registry->switched_on( $settings['modules'], $id ) ) {
				++$on;
			}
		}
		$version   = defined( 'POLYLANG_VERSION' ) ? (string) POLYLANG_VERSION : '';
		$languages = function_exists( 'pll_languages_list' ) ? count( (array) pll_languages_list() ) : 0;
		?>
		<div class="cfpll-summary">
			<div class="cfpll-summary-header">
				<h2><?php esc_html_e( 'At a glance', 'companion-for-polylang' ); ?></h2>
				<?php if ( $registry->switched_on( $settings['modules'], 'status' ) ) : ?>
					<a class="cfpll-summary-action" href="<?php echo esc_url( admin_url( 'admin.php?page=' . \CompanionForPolylang\Modules\Status\StatusModule::PAGE_SLUG ) ); ?>"><?php esc_html_e( 'Open Translation status', 'companion-for-polylang' ); ?></a>
				<?php endif; ?>
			</div>
			<ul class="cfpll-stat-grid">
				<li class="cfpll-stat cfpll-stat-polylang">
					<?php
					echo esc_html(
						'' !== $version
							? sprintf(
								/* translators: %s: Polylang version. */
								__( 'Polylang: active, version %s.', 'companion-for-polylang' ),
								$version
							)
							: __( 'Polylang: active.', 'companion-for-polylang' )
					);
					?>
				</li>
				<li class="cfpll-stat cfpll-stat-languages">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: number of languages. */
							_n( '%d language.', '%d languages.', $languages, 'companion-for-polylang' ),
							$languages
						)
					);
					?>
				</li>
				<?php /* translators: 1: modules on, 2: total modules. */ ?>
				<li class="cfpll-stat cfpll-stat-modules" data-total="<?php echo esc_attr( (string) count( $modules ) ); ?>" data-template="<?php echo esc_attr__( '%1$d of %2$d modules on.', 'companion-for-polylang' ); ?>" aria-live="polite">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: modules on, 2: total modules. */
							__( '%1$d of %2$d modules on.', 'companion-for-polylang' ),
							$on,
							count( $modules )
						)
					);
					?>
				</li>
			</ul>
			<?php if ( array() !== $registry->blocked_by_pro() ) : ?>
				<p><?php esc_html_e( 'Some modules are switched off while Polylang Pro is active.', 'companion-for-polylang' ); ?></p>
			<?php endif; ?>
			<?php
			if ( self::MODULES_TAB === $tab ) {
				/** This action is documented in src/Modules/Health/HealthModule.php. */
				do_action( 'cfpll_settings_modules_tab', $this->plugin );
			}
			?>
		</div>
		<?php
	}
}
