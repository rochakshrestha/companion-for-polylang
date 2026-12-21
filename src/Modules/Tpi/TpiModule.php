<?php
/**
 * TranslatePress import module (docs/specs/tp-import.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Tpi;

use CompanionForPolylang\Compat\TranslatePress\Adapter as TranslatePress;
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
		$this->render_guide();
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

	/**
	 * The migration guide, last-run summary and warnings above the settings.
	 */
	private function render_guide(): void {
		$commands = array(
			'wp cfpll tp-import plan',
			'wp cfpll tp-import snapshot --file=baseline.json --base=https://production.example --taxonomies',
			'wp cfpll tp-import run --misses=misses.csv',
			'wp cfpll tp-import verify --baseline=baseline.json --content-only --compare-text',
			'wp cfpll tp-import verify --compare-text',
			'wp cfpll tp-import readiness --baseline=baseline.json',
			'wp cfpll tp-import undo',
		);
		$runs     = get_option( Writer::RUNS_OPTION, array() );
		$runs     = is_array( $runs ) ? $runs : array();
		$last     = array() === $runs ? null : $runs[ max( array_map( 'intval', array_keys( $runs ) ) ) ];
		?>
		<div class="cfpll-tpi-guide">
			<h3><?php esc_html_e( 'How to migrate', 'companion-for-polylang' ); ?></h3>
			<ol>
				<?php foreach ( $commands as $command ) : ?>
					<li><code><?php echo esc_html( $command ); ?></code></li>
				<?php endforeach; ?>
			</ol>
			<p class="description"><?php esc_html_e( 'Take the production snapshot before the import: pass --base=https://your-production-site.example with the URL list or sitemap so the file remembers the production home. On the copy, verify --baseline compares Polylang with that snapshot without the TranslatePress context, and --content-only fails only on content differences, not on expected non-goals.', 'companion-for-polylang' ); ?></p>
			<p class="description"><?php esc_html_e( 'For a server without WP-CLI, export a bundle on the copy and apply it on the site: wp cfpll tp-import export --file=bundle.json, then wp cfpll tp-import apply bundle.json. The Tools → Apply TranslatePress bundle screen applies the same bundle in batches.', 'companion-for-polylang' ); ?></p>
			<p class="description"><?php esc_html_e( 'If production used the TranslatePress Business or SEO Pack add-ons, keep their plugin files installed on the copy: verify loads them in its TranslatePress context so translated SEO titles and descriptions render as production did. Otherwise compare SEO titles with verify --baseline, or expect differences for them.', 'companion-for-polylang' ); ?></p>
			<p class="description"><?php esc_html_e( 'Cache plugins such as LiteSpeed purge on every save and print a line per imported post, which can fill the import log with thousands of lines. Add --skip-cache-purge to run or apply to suspend known cache plugins\' per-object purges and purge once at the end, or suspend the cache plugin during the import and flush its cache afterwards.', 'companion-for-polylang' ); ?></p>
			<h4><?php esc_html_e( 'Production cutover checklist', 'companion-for-polylang' ); ?></h4>
			<ol class="cfpll-tpi-checklist">
				<li><?php esc_html_e( 'Take a fresh production snapshot immediately before cutover with --taxonomies so category and tag archives are included; then run verify --baseline --content-only --compare-text and confirm Content differences is empty. The Visible text summary separates page-chrome-only differences from main-content differences.', 'companion-for-polylang' ); ?></li>
				<li><?php esc_html_e( 'Spot-check translated category and tag archives: titles, headings and empty-archive hreflang.', 'companion-for-polylang' ); ?></li>
				<li><?php esc_html_e( 'Configure page chrome and the language switcher before cutover: enable the Block theme chrome module, export strings with wp cfpll tp-import export-strings --dir=<path>, import them with wp cfpll chrome import --dir=<path>, add the cfpll/language-switcher block or [cfpll_language_switcher] shortcode to the header, and re-run verify --compare-text until no page-chrome-only differences remain.', 'companion-for-polylang' ); ?></li>
				<li><?php esc_html_e( 'In a browser, check every language: header, footer and menus, the language switcher, and form submission and validation (for example Fluent Forms).', 'companion-for-polylang' ); ?></li>
				<li><?php esc_html_e( 'Check caching and noindex: staging noindex is off, the production cache is clean, and one final purge ran after the import.', 'companion-for-polylang' ); ?></li>
				<li><?php esc_html_e( 'Rehearse a backup and restore, and run wp cfpll tp-import undo on a copy before touching production.', 'companion-for-polylang' ); ?></li>
				<li><?php esc_html_e( 'Confirm the production database cutover method with your hosting or operations owner before copying the database.', 'companion-for-polylang' ); ?></li>
				<li><?php esc_html_e( 'Run wp cfpll tp-import readiness --baseline=baseline.json (read-only) and review the open migration issues. Differences are expected only when listed under Expected non-goals or Planned URL changes; content differences block cutover.', 'companion-for-polylang' ); ?></li>
			</ol>
			<p class="description"><?php esc_html_e( 'These settings only change front-end display and redirects. They do not start or change an import.', 'companion-for-polylang' ); ?></p>
			<?php if ( TranslatePress::loaded() ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'TranslatePress is active. Deactivate it before you run the import.', 'companion-for-polylang' ); ?></p></div>
			<?php endif; ?>
			<h3><?php esc_html_e( 'Last import run', 'companion-for-polylang' ); ?></h3>
			<?php if ( ! is_array( $last ) ) : ?>
				<p><?php esc_html_e( 'No import run yet.', 'companion-for-polylang' ); ?></p>
			<?php else : ?>
				<?php $counts = is_array( $last['counts'] ?? null ) ? $last['counts'] : array(); ?>
				<p>
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: run ID, 2: date and time, 3: posts created, 4: posts updated. */
							__( 'Run %1$d on %2$s: %3$d posts created, %4$d posts updated. Undo: wp cfpll tp-import undo', 'companion-for-polylang' ),
							(int) ( $last['id'] ?? 0 ),
							wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), (int) ( $last['time'] ?? 0 ) ),
							(int) ( $counts['created'] ?? 0 ),
							(int) ( $counts['updated'] ?? 0 )
						)
					);
					?>
				</p>
			<?php endif; ?>
			<?php if ( Options::is_module_enabled( TpiBundleModule::ID ) ) : ?>
				<p><a href="<?php echo esc_url( admin_url( 'tools.php?page=' . TpiBundleModule::PAGE_SLUG ) ); ?>"><?php esc_html_e( 'Open Tools → Apply TranslatePress bundle', 'companion-for-polylang' ); ?></a></p>
			<?php endif; ?>
		</div>
		<?php
	}
}
