<?php
/**
 * Fixture for running `wp cfpll tp-import` in PHPUnit (docs/specs/tp-import.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Fixtures;

use CompanionForPolylang\Modules\Tpi\Command;
use CompanionForPolylang\Options;
use CompanionForPolylang\Plugin;

/**
 * Builds SlugSite (en, fr, ne; SLUG and TP-IMPORT on, shared slugs on; directory URLs) plus a TranslatePress site with the same languages,
 * and runs the command's subcommands in this process through TpImportFakes. The plugin boots at the first
 * subcommand, with the options the test set by then.
 *
 * The extraction child runs in this process, inside the test's transaction. TranslatePress's slug tables
 * are created once per class as real tables, because the test library turns `CREATE TABLE` into temporary
 * tables, which `SHOW TABLES` does not list; their rows roll back with each test.
 *
 * For a WP_UnitTestCase: call tpi_run_set_up() in set_up() and tpi_run_tear_down() in tear_down(), and
 * tpi_create_slug_tables() / tpi_drop_slug_tables() in set_up_before_class() / tear_down_after_class().
 */
trait TpImportRunSite {

	use SlugSite;

	/**
	 * Fixture object ids: materials, raw, wool (terms); company, about, story (posts).
	 *
	 * @var array<string, int>
	 */
	protected array $run_ids = array();

	/**
	 * Exit status of the last subcommand: 0, or the status passed to WP_CLI::error() / halt().
	 *
	 * @var int
	 */
	protected int $run_exit = 0;

	/**
	 * Polylang options the fixture changes, as they were.
	 *
	 * @var array<string, mixed>
	 */
	private array $run_saved = array();

	/**
	 * PLL()->posts and PLL()->terms as they were.
	 *
	 * @var array<string, mixed>
	 */
	private array $run_saved_crud = array();

	/**
	 * Whether the plugin was booted for this test.
	 *
	 * @var bool
	 */
	private bool $run_booted = false;

	/**
	 * Creates TranslatePress's slug tables (TranslatePress 3.4.2's columns that free TranslatePress reads).
	 */
	protected static function tpi_create_slug_tables(): void {
		global $wpdb;
		$collate = $wpdb->get_charset_collate();
		// Directly on the connection: past the test library's CREATE TEMPORARY TABLE filter.
		// phpcs:disable WordPress.DB.RestrictedFunctions.mysql_mysqli_query
		mysqli_query( $wpdb->dbh, "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}trp_slug_originals` ( id bigint(20) AUTO_INCREMENT NOT NULL PRIMARY KEY, original longtext NOT NULL, type varchar(20) NOT NULL DEFAULT '' ) ENGINE=InnoDB {$collate}" );
		mysqli_query( $wpdb->dbh, "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}trp_slug_translations` ( id bigint(20) AUTO_INCREMENT NOT NULL PRIMARY KEY, original_id bigint(20) NOT NULL, translated longtext NOT NULL, language varchar(20) NOT NULL, status int(20) DEFAULT 0 ) ENGINE=InnoDB {$collate}" );
		// phpcs:enable
	}

	/**
	 * Drops TranslatePress's slug tables.
	 */
	protected static function tpi_drop_slug_tables(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query
		mysqli_query( $wpdb->dbh, "DROP TABLE IF EXISTS `{$wpdb->prefix}trp_slug_originals`, `{$wpdb->prefix}trp_slug_translations`" );
	}

	/**
	 * Builds the fixture.
	 */
	protected function tpi_run_set_up(): void {
		$this->slug_set_up( true );
		TpImportFakes::reset();
		$this->run_booted = false;

		// Polylang builds these at `pll_init` only when languages exist, which they do not yet in PHPUnit. On a
		// site they exist: deleting or creating a post or term updates its translation group.
		$pll                  = PLL();
		$this->run_saved_crud = array(
			'posts' => $pll->posts ?? null,
			'terms' => $pll->terms ?? null,
		);
		$pll->posts           = new \PLL_CRUD_Posts( $pll );
		$pll->terms           = new \PLL_CRUD_Terms( $pll );

		foreach ( array( 'sync', 'redirect_lang' ) as $key ) {
			$this->run_saved[ $key ] = PLL()->options[ $key ];
		}
		PLL()->options['sync']          = array_values( array_diff( (array) PLL()->options['sync'], array( 'post_meta' ) ) );
		PLL()->options['redirect_lang'] = true;

		update_option(
			'trp_settings',
			array(
				'default-language'                     => 'en_US',
				'translation-languages'                => array( 'en_US', 'fr_FR', 'ne_NP' ),
				'url-slugs'                            => array(
					'en_US' => 'en',
					'fr_FR' => 'fr',
					'ne_NP' => 'ne',
				),
				'add-subdirectory-to-default-language' => 'no',
			)
		);

		$stored            = get_option( Options::OPTION_NAME );
		$stored            = is_array( $stored ) ? $stored : array();
		$stored['modules'] = array(
			'slug' => true,
			'tpi'  => true,
		);
		$stored['slug']    = array(
			'bases'       => array(),
			'x_default'   => 'polylang',
			'share_slugs' => true,
		);
		update_option( Options::OPTION_NAME, $stored );

		$this->run_ids['materials'] = $this->tpi_term( 'category', 'Materials', 'materials' );
		$this->run_ids['raw']       = $this->tpi_term( 'category', 'Raw materials', 'raw-materials', $this->run_ids['materials'] );
		$this->run_ids['wool']      = $this->tpi_term( 'post_tag', 'Wool', 'wool' );
		$this->run_ids['company']   = $this->tpi_post(
			array(
				'post_type'  => 'page',
				'post_name'  => 'company',
				'post_title' => 'Company',
			)
		);
		$this->run_ids['about']     = $this->tpi_post(
			array(
				'post_type'    => 'page',
				'post_name'    => 'about-us',
				'post_title'   => 'About us',
				'post_content' => "<!-- wp:paragraph -->\n<p>Who we are.</p>\n<!-- /wp:paragraph -->",
				'post_parent'  => $this->run_ids['company'],
				'menu_order'   => 3,
			)
		);
		update_post_meta( $this->run_ids['about'], '_wp_page_template', 'page-no-title' );
		update_post_meta( $this->run_ids['about'], 'phone', '+977 1 555' );
		$this->run_ids['story'] = $this->tpi_post(
			array(
				'post_name'    => 'our-story',
				'post_title'   => 'Our story',
				'post_content' => "<!-- wp:paragraph -->\n<p>Our story begins in 1999.</p>\n<!-- /wp:paragraph -->",
				'post_excerpt' => 'Since 1999.',
			)
		);
		wp_set_object_terms( $this->run_ids['story'], array( $this->run_ids['raw'] ), 'category' );
		wp_set_object_terms( $this->run_ids['story'], array( $this->run_ids['wool'] ), 'post_tag' );

		$this->assertSame( 'en', pll_get_post_language( $this->run_ids['about'] ), 'fixture: the source page is English' );
		$this->assertSame( 0, (int) pll_get_post( $this->run_ids['about'], 'fr' ), 'fixture: no French page yet' );
	}

	/**
	 * Undoes the fixture.
	 */
	protected function tpi_run_tear_down(): void {
		foreach ( $this->run_saved as $key => $value ) {
			PLL()->options[ $key ] = $value;
		}
		PLL()->posts = $this->run_saved_crud['posts'];
		PLL()->terms = $this->run_saved_crud['terms'];
		TpImportFakes::reset();
		$this->slug_tear_down();
	}

	/**
	 * Creates an English post.
	 *
	 * @param array<string, mixed> $data Post data.
	 */
	protected function tpi_post( array $data ): int {
		$id = self::factory()->post->create( $data + array( 'post_status' => 'publish' ) );
		pll_set_post_language( $id, 'en' );
		return $id;
	}

	/**
	 * Creates an English term.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param string $name     Name.
	 * @param string $slug     Slug.
	 * @param int    $parent_id Parent.
	 */
	protected function tpi_term( string $taxonomy, string $name, string $slug, int $parent_id = 0 ): int {
		$id = self::factory()->term->create(
			array(
				'taxonomy' => $taxonomy,
				'name'     => $name,
				'slug'     => $slug,
				'parent'   => $parent_id,
			)
		);
		pll_set_term_language( $id, 'en' );
		return $id;
	}

	/**
	 * Adds a TranslatePress slug translation.
	 *
	 * @param string $type       `post`, `term`, `taxonomy`, `post-type-base` or `other`.
	 * @param string $original   Original slug.
	 * @param string $locale     Locale.
	 * @param string $translated Translated slug.
	 * @param int    $status     Status (0: not translated).
	 */
	protected function tpi_slug( string $type, string $original, string $locale, string $translated, int $status = 2 ): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$original_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}trp_slug_originals WHERE original = %s AND type = %s", $original, $type ) );
		if ( 0 === $original_id ) {
			$wpdb->insert(
				$wpdb->prefix . 'trp_slug_originals',
				array(
					'original' => $original,
					'type'     => $type,
				)
			);
			$original_id = (int) $wpdb->insert_id;
		}
		$wpdb->insert(
			$wpdb->prefix . 'trp_slug_translations',
			array(
				'original_id' => $original_id,
				'translated'  => $translated,
				'language'    => $locale,
				'status'      => $status,
			)
		);
		// phpcs:enable
	}

	/**
	 * Runs a subcommand of `wp cfpll tp-import` and returns what it printed.
	 *
	 * @param string               $subcommand plan, run, undo, export, apply, export_strings or verify.
	 * @param array<string, mixed> $assoc      Options.
	 * @param string[]             $args       Arguments, such as apply's file.
	 */
	protected function tpi_cli( string $subcommand, array $assoc = array(), array $args = array() ): string {
		if ( ! $this->run_booted ) {
			// Booted at the first command, after the test set its options, as the site boots per request.
			$this->slug_boot();
			$this->run_booted = true;
		}
		$plugin               = new Plugin();
		$command              = new Command( $plugin->adapter() );
		TpImportFakes::$lines = array();
		$this->run_exit       = 0;
		try {
			$command->$subcommand( $args, $assoc );
		} catch ( TpImportExit $exit ) {
			$this->run_exit = $exit->getCode();
		}
		// Each WP-CLI command is a process of its own: nothing it cached outlives it.
		wp_cache_flush();
		return TpImportFakes::output();
	}

	/**
	 * The French translation of a post, 0 when none.
	 *
	 * @param int    $id   Post.
	 * @param string $lang Language.
	 */
	protected function tpi_translation( int $id, string $lang = 'fr' ): int {
		return (int) pll_get_post( $id, $lang );
	}

	/**
	 * How many posts (revisions aside) and terms exist, to tell that nothing was written.
	 *
	 * @return array{posts: int, terms: int}
	 */
	protected function tpi_counts(): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		return array(
			'posts' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type <> 'revision'" ),
			'terms' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->terms}" ),
		);
		// phpcs:enable
	}
}
