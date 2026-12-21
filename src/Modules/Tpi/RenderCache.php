<?php
/**
 * Persistent cache of rendered pages for repeated `verify` runs (TPI-20, TPI-55).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Tpi;

use CompanionForPolylang\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Stores each render job's JSON result under a private directory, keyed by the job and a state
 * fingerprint (plugin/settings/import state), with a short TTL. Reusing the same cache between normal
 * and baseline verify lets both commands share Polylang renders.
 */
final class RenderCache {

	/**
	 * Cache directory.
	 *
	 * @var string
	 */
	private string $dir;

	/**
	 * Maximum age in seconds; 0 means no expiry.
	 *
	 * @var int
	 */
	private int $ttl;

	/**
	 * State fingerprint included in every cache key.
	 *
	 * @var string
	 */
	private string $fingerprint;

	/**
	 * Jobs served from cache.
	 *
	 * @var int
	 */
	public int $hits = 0;

	/**
	 * Jobs not found in cache or expired.
	 *
	 * @var int
	 */
	public int $misses = 0;

	/**
	 * Whether expired files were pruned in this cache instance.
	 *
	 * @var bool
	 */
	private bool $pruned = false;

	/**
	 * Constructor.
	 *
	 * @param string $dir Cache directory.
	 * @param int    $ttl Maximum age in seconds (0: no expiry).
	 */
	public function __construct( string $dir, int $ttl = 900 ) {
		$this->dir         = untrailingslashit( trim( $dir ) );
		$this->ttl         = max( 0, $ttl );
		$this->fingerprint = self::fingerprint();
		if ( '' === $this->dir || is_link( $this->dir ) ) {
			return;
		}
		if ( ! is_dir( $this->dir ) ) {
			wp_mkdir_p( $this->dir );
			@chmod( $this->dir, 0700 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Keeps the rendered pages private.
		}
	}

	/**
	 * Builds a cache from `verify` options, or null when the option is not set.
	 *
	 * @param array<string, mixed> $assoc Command options.
	 */
	public static function from_options( array $assoc ): ?self {
		if ( ! array_key_exists( 'cache-renders', $assoc ) ) {
			return null;
		}
		$value = $assoc['cache-renders'];
		if ( false === $value || null === $value || 0 === $value || '0' === $value || ( is_string( $value ) && 'false' === strtolower( trim( $value ) ) ) ) {
			return null;
		}
		$dir = is_string( $value ) && '' !== trim( $value ) ? trim( $value ) : self::default_dir();
		$ttl = isset( $assoc['cache-ttl'] ) && is_numeric( $assoc['cache-ttl'] ) ? max( 0, (int) $assoc['cache-ttl'] ) : 900;
		return new self( $dir, $ttl );
	}

	/**
	 * The default cache directory for this site.
	 */
	public static function default_dir(): string {
		$uid = function_exists( 'posix_geteuid' ) ? (string) posix_geteuid() : '0';
		$key = substr( md5( home_url() . '|' . ABSPATH . '|' . $uid ), 0, 12 );
		return trailingslashit( get_temp_dir() ) . 'cfpll-tpi-renders-' . $key;
	}

	/**
	 * Whether the cache directory exists, is private to this user and is writable.
	 */
	public function ready(): bool {
		if ( '' === $this->dir || ! is_dir( $this->dir ) || is_link( $this->dir ) ) {
			return false;
		}
		if ( function_exists( 'posix_geteuid' ) ) {
			$owner = @fileowner( $this->dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Ownership check for a shared temp directory.
			if ( is_int( $owner ) && posix_geteuid() !== $owner ) {
				return false;
			}
		}
		return wp_is_writable( $this->dir );
	}

	/**
	 * Cached result for a job, or null on a miss.
	 *
	 * @param array<string, mixed> $job Job.
	 * @return array{status: int, location: string, html: string}|null
	 */
	public function get( array $job ): ?array {
		$file = $this->file( $job );
		if ( ! is_readable( $file ) ) {
			++$this->misses;
			return null;
		}
		if ( $this->ttl > 0 && time() - (int) filemtime( $file ) > $this->ttl ) {
			++$this->misses;
			return null;
		}
		$raw  = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Cache file written by this class.
		$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $data ) || ! isset( $data['result'] ) || ! is_array( $data['result'] ) ) {
			++$this->misses;
			return null;
		}
		$result = $data['result'];
		if ( ! isset( $result['status'], $result['location'], $result['html'] ) || ! is_numeric( $result['status'] ) || ! is_string( $result['location'] ) || ! is_string( $result['html'] ) ) {
			++$this->misses;
			return null;
		}
		++$this->hits;
		return array(
			'status'   => (int) $result['status'],
			'location' => $result['location'],
			'html'     => $result['html'],
		);
	}

	/**
	 * Saves a result for a job.
	 *
	 * @param array<string, mixed>                               $job    Job.
	 * @param array{status: int, location: string, html: string} $result Result.
	 */
	public function put( array $job, array $result ): void {
		if ( ! $this->ready() ) {
			return;
		}
		$this->prune();
		$file = $this->file( $job );
		$tmp  = $file . '.tmp-' . wp_generate_password( 6, false );
		$data = wp_json_encode(
			array(
				'created' => time(),
				'result'  => array(
					'status'   => (int) ( $result['status'] ?? 0 ),
					'location' => (string) ( $result['location'] ?? '' ),
					'html'     => (string) ( $result['html'] ?? '' ),
				),
			)
		);
		if ( ! is_string( $data ) ) {
			return;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Private cache file.
		if ( false === file_put_contents( $tmp, $data ) ) {
			return;
		}
		@chmod( $tmp, 0600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Private cache file.
		if ( ! @rename( $tmp, $file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- Atomic cache write.
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean failed temp file.
		}
	}

	/**
	 * Deletes expired cache files and stale temporary files occasionally, so a persistent cache
	 * directory does not grow forever.
	 */
	private function prune(): void {
		if ( $this->pruned || $this->ttl <= 0 ) {
			return;
		}
		$this->pruned = true;
		$files        = glob( $this->dir . '/render-*.json' );
		foreach ( is_array( $files ) ? $files : array() as $file ) {
			if ( is_file( $file ) && ! is_link( $file ) && time() - (int) filemtime( $file ) > $this->ttl ) {
				wp_delete_file( $file );
			}
		}
		$temps = glob( $this->dir . '/render-*.json.tmp-*' );
		foreach ( is_array( $temps ) ? $temps : array() as $file ) {
			if ( is_file( $file ) && ! is_link( $file ) && time() - (int) filemtime( $file ) > 3600 ) {
				wp_delete_file( $file );
			}
		}
	}

	/**
	 * Cache file for a job.
	 *
	 * @param array<string, mixed> $job Job.
	 */
	private function file( array $job ): string {
		$worker = isset( $job['worker'] ) && is_array( $job['worker'] ) ? $job['worker'] : array();
		$key    = array(
			'fingerprint' => $this->fingerprint,
			'require'     => basename( (string) ( $job['require'] ?? '' ) ),
			'url'         => (string) ( $job['url'] ?? '' ),
			'source'      => (string) ( $worker['source'] ?? '' ),
			'command'     => array_values( array_map( 'strval', (array) ( $job['command'] ?? array() ) ) ),
			'input'       => $job['input'] ?? null,
		);
		return $this->dir . '/render-' . hash( 'sha256', (string) wp_json_encode( $key ) ) . '.json';
	}

	/**
	 * Fingerprint of the site state that affects rendered pages: plugin/settings, WordPress and
	 * plugin configuration, content, meta, terms and TranslatePress strings, plus import/run state.
	 */
	private static function fingerprint(): string {
		global $wpdb;
		$active                 = get_option( 'active_plugins' );
		$data                   = array(
			'schema'              => 3,
			'version'             => defined( 'CFPLL_VERSION' ) ? (string) CFPLL_VERSION : '',
			'wp'                  => get_bloginfo( 'version' ),
			'home'                => home_url(),
			'siteurl'             => get_option( 'siteurl' ),
			'blogname'            => get_option( 'blogname' ),
			'blogdescription'     => get_option( 'blogdescription' ),
			'blog_public'         => get_option( 'blog_public' ),
			'locale'              => get_option( 'WPLANG' ),
			'posts_per_page'      => get_option( 'posts_per_page' ),
			'date_format'         => get_option( 'date_format' ),
			'time_format'         => get_option( 'time_format' ),
			'timezone'            => array( get_option( 'timezone_string' ), get_option( 'gmt_offset' ) ),
			'active_plugins'      => $active,
			'active_sitewide'     => get_site_option( 'active_sitewide_plugins' ),
			'polylang'            => get_option( 'polylang' ),
			'cfpll'               => get_option( Options::OPTION_NAME ),
			'trp'                 => get_option( 'trp_settings' ),
			'stylesheet'          => get_option( 'stylesheet' ),
			'template'            => get_option( 'template' ),
			'theme_mods'          => function_exists( 'get_theme_mods' ) ? get_theme_mods() : null,
			'widgets'             => self::widgets_digest(),
			'front'               => array( get_option( 'show_on_front' ), get_option( 'page_on_front' ), get_option( 'page_for_posts' ) ),
			'permalink_structure' => get_option( 'permalink_structure' ),
			'taxonomy_bases'      => array( get_option( 'category_base' ), get_option( 'tag_base' ) ),
			'tpi_runs'            => get_option( Writer::RUNS_OPTION ),
			'tpi_pagination'      => get_option( Writer::PAGINATION_OPTION ),
		);
		$data['posts']          = self::digest_row(
			$wpdb->get_row( "SELECT COUNT(*) AS n, COALESCE(MAX(post_modified_gmt), '') AS m, COALESCE(SUM(CRC32(CONCAT_WS('|', ID, post_title, post_content, post_excerpt, post_status, post_type, post_name, post_parent))), 0) AS h FROM {$wpdb->posts} WHERE post_type NOT IN ('revision', 'auto-draft')", ARRAY_A ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Cache fingerprint state read.
			array( 'n', 'm', 'h' )
		);
		$data['post_meta']      = self::digest_row(
			$wpdb->get_row( "SELECT COUNT(*) AS n, COALESCE(MAX(meta_id), 0) AS m, COALESCE(SUM(CRC32(CONCAT_WS('|', post_id, meta_key, meta_value))), 0) AS h FROM {$wpdb->postmeta}", ARRAY_A ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Cache fingerprint state read.
			array( 'n', 'm', 'h' )
		);
		$data['terms']          = self::digest_row(
			$wpdb->get_row( "SELECT COUNT(*) AS n, COALESCE(SUM(CRC32(CONCAT_WS('|', t.term_id, t.name, t.slug, tt.description, tt.parent, tt.count))), 0) AS h FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id", ARRAY_A ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Cache fingerprint state read.
			array( 'n', 'h' )
		);
		$data['term_meta']      = self::digest_row(
			$wpdb->get_row( "SELECT COUNT(*) AS n, COALESCE(MAX(meta_id), 0) AS m, COALESCE(SUM(CRC32(CONCAT_WS('|', term_id, meta_key, meta_value))), 0) AS h FROM {$wpdb->termmeta}", ARRAY_A ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Cache fingerprint state read.
			array( 'n', 'm', 'h' )
		);
		$data['translatepress'] = self::translatepress_digest();
		return hash( 'sha256', (string) wp_json_encode( $data ) );
	}

	/**
	 * A row digest reduced to scalar strings.
	 *
	 * @param mixed    $row    Row.
	 * @param string[] $fields Field names.
	 * @return array<string, string>
	 */
	private static function digest_row( $row, array $fields ): array {
		$out = array();
		foreach ( $fields as $field ) {
			$out[ $field ] = is_array( $row ) && isset( $row[ $field ] ) && is_scalar( $row[ $field ] ) ? (string) $row[ $field ] : '';
		}
		return $out;
	}

	/**
	 * Digest of sidebar assignments and every widget instance option (`widget_text`, `widget_block`,
	 * ...), so widget content changes invalidate cached renders, not only widget placement.
	 *
	 * @return array<string, string>
	 */
	private static function widgets_digest(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Cache fingerprint state read.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS n, COALESCE(SUM(CRC32(CONCAT_WS('|', option_name, option_value))), 0) AS h FROM {$wpdb->options} WHERE option_name = %s OR option_name LIKE %s",
				'sidebars_widgets',
				$wpdb->esc_like( 'widget_' ) . '%'
			),
			ARRAY_A
		);
		return self::digest_row( $row, array( 'n', 'h' ) );
	}

	/**
	 * Digest of TranslatePress dictionary/gettext locale tables, so manual string changes invalidate
	 * cached TranslatePress renders.
	 *
	 * @return array<string, array<string, string>>
	 */
	private static function translatepress_digest(): array {
		global $wpdb;
		$out    = array();
		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'trp_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cache fingerprint state read.
		foreach ( is_array( $tables ) ? $tables : array() as $table ) {
			$table = (string) $table;
			if ( ! preg_match( '/trp_(?:dictionary|gettext)_[a-z]{2}_[a-z]{2}$/i', $table ) ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Locale table name validated above; fingerprint state read.
			$row           = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, COALESCE(MAX(id), 0) AS m, COALESCE(SUM(CRC32(CONCAT_WS('|', original, translated, status))), 0) AS h FROM %i", $table ), ARRAY_A );
			$out[ $table ] = self::digest_row( $row, array( 'n', 'm', 'h' ) );
		}
		ksort( $out );
		return $out;
	}
}
