<?php
/**
 * Builds and removes the TP-IMPORT fixture site of docs/specs/tp-import.md on the wp-env
 * development site, for tests/e2e/tp-import.spec.ts. Run through WP-CLI:
 *
 *   Usage: wp eval-file wp-content/plugins/companion-for-polylang/tests/e2e/sites/tpi-setup.php <command> [base64 JSON]
 *
 * TranslatePress 3.4.2 is mapped into the plugins folder by .wp-env.json and never activated. What it
 * would have stored is written here, with the table layout of docs/translatepress-api.md.
 * Arguments that carry data are base64-encoded JSON, so quoting never changes them on the way.
 *
 * Commands (each prints one line: "ok", an id, or JSON):
 *   setup            Saves what it changes, then: Polylang directory mode with en unprefixed
 *                    (hide_default), redirect_lang on, no `post_meta` in sync; `trp_settings` for
 *                    en_US (default), fr_FR and ne_NP with URL slugs en, fr and ne; empty dictionary
 *                    tables for fr_FR and ne_NP; modules tpi and slug on, share_slugs on, the tpi
 *                    defaults; the English content below. Prints the content ids as JSON.
 *                    Pages: `company` (Company), `about-us` (About us: parent company, menu order 3,
 *                    template page-no-title), `home` (Home, the static front page). Categories:
 *                    `materials`, `raw-materials` (child of materials); tag `wool`. Post: `our-story`
 *                    (Our story) in raw-materials and wool.
 *   tp_state         Run in the TranslatePress context (tpi-tp-context.php) right after setup: lets
 *                    TranslatePress create the tables it creates when its settings are saved
 *                    (class-settings.php, sanitize_settings()), so the site has a TranslatePress
 *                    site's tables and options.
 *   teardown         Deletes every fixture and imported object, the TranslatePress tables and options,
 *                    the TP-IMPORT options and the must-use plugins, and restores what setup saved.
 *   dict <json>      {locale, rows: [{original, translated, status = 2, block_type = 0}], replace?}: dictionary
 *                    rows, linked to `trp_original_strings` as TranslatePress links them; with `replace`,
 *                    rows with the same originals are deleted first. Originals are the text TranslatePress
 *                    sees in the rendered page: wptexturize's output keeps its numeric entities
 *                    (`We&#8217;re`), as TranslatePress 3.4.2 looks them up.
 *   slugs <json>     [{original, type, language, translated, status = 2}]: creates the SEO Pack slug
 *                    tables when missing and adds the rows, lowercased and URL-encoded as TranslatePress stores them.
 *   post <json>      wp_insert_post() arguments plus `lang` (default en), `meta`, `terms` ({taxonomy: [ids]}).
 *                    Prints the id.
 *   term <json>      {taxonomy, name, slug, parent?, lang = en}. Prints the term id.
 *   link <json>      {kind: post|term, ids: {lang: id}}: saves the translation group.
 *   get_post <id>    The post's fields, meta, language, translations and term ids, as JSON.
 *   get_term <id>    The term's fields, language and translations, as JSON.
 *   translation <json> {kind: post|term, id, lang}: the translation's id, or 0.
 *   checksum <wp|trp> md5 of the WordPress content tables and options (transients left out), or of
 *                    every `trp_*` table and `trp_settings`.
 *   polylang <json>  Sets Polylang options.
 *   settings <json>  Merges into `cfpll_settings` (recursively).
 *   trp <json>       Merges into `trp_settings`.
 *   option <json>    {name, value}: update_option(); a null value deletes the option.
 *   option_get <name> {value, autoload, bytes} as JSON.
 *   mu <name> <0|1>  Installs or removes a must-use plugin: tp_active (TranslatePress listed as active
 *                    next to Polylang), pro (defines POLYLANG_PRO), rewrites (counts rewrite rule
 *                    generations in the option cfpll_e2e_tpi_rewrites), acf (SCF's field group: textarea
 *                    `notes` with new_lines br, WYSIWYG `story`).
 *   module_files     Paths, relative to the plugin, of the PHP files in the folder that holds tp-context.php.
 *
 * @package CompanionForPolylang
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.SlowDBQuery -- Test-only CLI script.

global $wpdb;

$cfpll_tpi_backup = 'cfpll_e2e_tpi_backup';
$cfpll_tpi_args   = isset( $args ) && is_array( $args ) ? $args : array();
$cfpll_tpi_cmd    = (string) ( $cfpll_tpi_args[0] ?? '' );
$cfpll_tpi_raw    = (string) ( $cfpll_tpi_args[1] ?? '' );
$cfpll_tpi_flag   = (string) ( $cfpll_tpi_args[2] ?? '' );

/**
 * The command's base64 JSON argument, decoded.
 *
 * @param string $raw Base64 JSON.
 * @return mixed
 */
function cfpll_tpi_json( string $raw ) {
	$json = base64_decode( $raw, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Transport of test data.
	if ( false === $json ) {
		WP_CLI::error( 'Argument is not base64.' );
	}
	return json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
}

/**
 * Prints a value as one line of JSON.
 *
 * @param mixed $value Value.
 */
function cfpll_tpi_print( $value ): void {
	echo wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), "\n";
}

/**
 * Merges arrays recursively; lists and scalars of $changes replace those of $base.
 *
 * @param array<mixed> $base    Base.
 * @param array<mixed> $changes Changes.
 * @return array<mixed>
 */
function cfpll_tpi_merge( array $base, array $changes ): array {
	foreach ( $changes as $key => $value ) {
		if ( is_array( $value ) && ! array_is_list( $value ) && isset( $base[ $key ] ) && is_array( $base[ $key ] ) ) {
			$base[ $key ] = cfpll_tpi_merge( $base[ $key ], $value );
		} else {
			$base[ $key ] = $value;
		}
	}
	return $base;
}

/**
 * Sets Polylang options, both stored and in memory.
 *
 * @param array<string, mixed> $options Options.
 */
function cfpll_tpi_polylang( array $options ): void {
	$stored = get_option( 'polylang', array() );
	$stored = is_array( $stored ) ? $stored : array();
	foreach ( $options as $key => $value ) {
		$stored[ $key ] = $value;
		if ( function_exists( 'PLL' ) && PLL() instanceof PLL_Base ) {
			PLL()->options[ $key ] = $value;
		}
	}
	update_option( 'polylang', $stored );
}

/**
 * The dictionary table name for a translation locale (docs/translatepress-api.md).
 *
 * @param string $locale Translation locale.
 */
function cfpll_tpi_dictionary_table( string $locale ): string {
	global $wpdb;
	return $wpdb->prefix . 'trp_dictionary_en_us_' . strtolower( $locale );
}

/**
 * Creates a dictionary table with TranslatePress 3.4.2's layout, unless it exists.
 *
 * @param string $locale Translation locale.
 */
function cfpll_tpi_create_dictionary( string $locale ): void {
	global $wpdb;
	$table = cfpll_tpi_dictionary_table( $locale );
	$wpdb->query(
		"CREATE TABLE IF NOT EXISTS `{$table}` (
			id bigint(20) AUTO_INCREMENT NOT NULL PRIMARY KEY,
			original longtext NOT NULL,
			translated longtext,
			status int(20) DEFAULT 0,
			block_type int(20) DEFAULT 0,
			original_id bigint(20) DEFAULT NULL,
			UNIQUE KEY id (id),
			KEY index_name (original(100)),
			KEY block_type (block_type)
		) " . $wpdb->get_charset_collate()
	);
}

/**
 * Creates the SEO Pack slug tables with the columns free TranslatePress reads, unless they exist.
 */
function cfpll_tpi_create_slug_tables(): void {
	global $wpdb;
	$collate = $wpdb->get_charset_collate();
	$wpdb->query( "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}trp_slug_originals` ( id bigint(20) AUTO_INCREMENT NOT NULL PRIMARY KEY, original longtext NOT NULL, type varchar(20) NOT NULL DEFAULT '' ) {$collate}" );
	$wpdb->query( "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}trp_slug_translations` ( id bigint(20) AUTO_INCREMENT NOT NULL PRIMARY KEY, original_id bigint(20) NOT NULL, translated longtext NOT NULL, language varchar(20) NOT NULL, status int(20) DEFAULT 0 ) {$collate}" );
}

/**
 * Names of every TranslatePress table.
 *
 * @return string[]
 */
function cfpll_tpi_trp_tables(): array {
	global $wpdb;
	$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'trp_' ) . '%' ) );
	sort( $tables );
	return $tables;
}

/**
 * Must-use plugins this script can install, by name.
 *
 * @return array<string, string>
 */
function cfpll_tpi_mu_plugins(): array {
	return array(
		'tp_active' => "<?php\n// TP-IMPORT e2e: TranslatePress listed as active next to Polylang (TPI-22).\nadd_filter( 'option_active_plugins', static function ( \$plugins ) { \$plugins = (array) \$plugins; \$plugins[] = 'translatepress-multilingual/index.php'; return array_values( array_unique( \$plugins ) ); } );\n",
		'pro'       => "<?php\n// TP-IMPORT e2e: Polylang Pro's constant (TPI-23).\nif ( ! defined( 'POLYLANG_PRO' ) ) { define( 'POLYLANG_PRO', true ); }\n",
		'rewrites'  => "<?php\n// TP-IMPORT e2e: counts rewrite rule generations (TPI-15).\nadd_action( 'generate_rewrite_rules', static function () { update_option( 'cfpll_e2e_tpi_rewrites', (int) get_option( 'cfpll_e2e_tpi_rewrites', 0 ) + 1, false ); } );\n",
		'acf'       => "<?php\n// TP-IMPORT e2e: SCF field group for TPI-07.\nadd_action( 'acf/init', static function () { acf_add_local_field_group( array( 'key' => 'group_cfpll_tpi', 'title' => 'TPI', 'fields' => array( array( 'key' => 'field_cfpll_tpi_notes', 'name' => 'notes', 'label' => 'Notes', 'type' => 'textarea', 'new_lines' => 'br' ), array( 'key' => 'field_cfpll_tpi_story', 'name' => 'story', 'label' => 'Story', 'type' => 'wysiwyg' ) ), 'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ) ) ); } );\n",
	);
}

/**
 * Ids of the posts and terms setup and the commands created, and of every imported object.
 *
 * @return array{posts: int[], terms: array<int, string>}
 */
function cfpll_tpi_objects(): array {
	global $wpdb;
	$posts = $wpdb->get_col( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ( '_cfpll_e2e_tpi', '_cfpll_tpi_run' )" );
	$terms = $wpdb->get_results( "SELECT DISTINCT tm.term_id, tt.taxonomy FROM {$wpdb->termmeta} tm JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = tm.term_id WHERE tm.meta_key IN ( '_cfpll_e2e_tpi', '_cfpll_tpi_run' )" );
	$out   = array();
	foreach ( $terms as $term ) {
		$out[ (int) $term->term_id ] = (string) $term->taxonomy;
	}
	return array(
		'posts' => array_map( 'intval', $posts ),
		'terms' => $out,
	);
}

/**
 * The md5 of the rows of some tables.
 *
 * @param string[] $tables Table names.
 * @param string   $where  Extra condition per table name.
 * @param string[] $wheres Conditions, keyed by table name.
 */
function cfpll_tpi_rows_md5( array $tables, string $where = '', array $wheres = array() ): string {
	global $wpdb;
	$hash = hash_init( 'md5' );
	foreach ( $tables as $table ) {
		$condition = $wheres[ $table ] ?? $where;
		$rows      = $wpdb->get_results( "SELECT * FROM `{$table}`" . ( '' !== $condition ? " WHERE {$condition}" : '' ), ARRAY_N );
		$lines     = array_map( 'serialize', (array) $rows );
		sort( $lines );
		hash_update( $hash, $table . "\n" . implode( "\n", $lines ) . "\n" );
	}
	return hash_final( $hash );
}

/**
 * Creates a post from the command's arguments.
 *
 * @param array<string, mixed> $data Arguments.
 */
function cfpll_tpi_insert_post( array $data ): int {
	$lang  = (string) ( $data['lang'] ?? 'en' );
	$meta  = (array) ( $data['meta'] ?? array() );
	$terms = (array) ( $data['terms'] ?? array() );
	unset( $data['lang'], $data['meta'], $data['terms'] );
	$data = array_merge(
		array(
			'post_type'   => 'post',
			'post_status' => 'publish',
			'post_author' => 1,
		),
		$data
	);
	$id   = wp_insert_post( wp_slash( $data ), true );
	if ( is_wp_error( $id ) ) {
		WP_CLI::error( $id->get_error_message() );
	}
	pll_set_post_language( $id, $lang );
	update_post_meta( $id, '_cfpll_e2e_tpi', '1' );
	foreach ( $meta as $key => $value ) {
		update_post_meta( $id, (string) $key, wp_slash( $value ) );
	}
	foreach ( $terms as $taxonomy => $ids ) {
		wp_set_object_terms( $id, array_map( 'intval', (array) $ids ), (string) $taxonomy );
	}
	return (int) $id;
}

/**
 * Creates a term from the command's arguments.
 *
 * @param array<string, mixed> $data {taxonomy, name, slug, parent?, lang?}.
 */
function cfpll_tpi_insert_term( array $data ): int {
	$term = wp_insert_term(
		(string) $data['name'],
		(string) $data['taxonomy'],
		array(
			'slug'   => (string) $data['slug'],
			'parent' => (int) ( $data['parent'] ?? 0 ),
		)
	);
	if ( is_wp_error( $term ) ) {
		WP_CLI::error( $term->get_error_message() );
	}
	$id = (int) $term['term_id'];
	pll_set_term_language( $id, (string) ( $data['lang'] ?? 'en' ) );
	update_term_meta( $id, '_cfpll_e2e_tpi', '1' );
	return $id;
}

switch ( $cfpll_tpi_cmd ) {
	case 'setup':
		if ( false === get_option( $cfpll_tpi_backup ) ) {
			$cfpll_tpi_saved = array();
			foreach ( array( 'cfpll_settings', 'polylang', 'show_on_front', 'page_on_front', 'blogname', 'permalink_structure', 'blog_public' ) as $cfpll_tpi_name ) {
				$cfpll_tpi_saved[ $cfpll_tpi_name ] = get_option( $cfpll_tpi_name, null );
			}
			update_option( $cfpll_tpi_backup, $cfpll_tpi_saved, false );
		}

		update_option( 'permalink_structure', '/%postname%/' );
		update_option( 'blog_public', '1' );
		$cfpll_tpi_sync = get_option( 'polylang', array() );
		$cfpll_tpi_sync = is_array( $cfpll_tpi_sync ) && isset( $cfpll_tpi_sync['sync'] ) ? (array) $cfpll_tpi_sync['sync'] : array();
		cfpll_tpi_polylang(
			array(
				'force_lang'    => 1,
				'hide_default'  => true,
				'redirect_lang' => 1,
				'sync'          => array_values( array_diff( $cfpll_tpi_sync, array( 'post_meta' ) ) ),
			)
		);

		update_option(
			'trp_settings',
			array(
				'default-language'                     => 'en_US',
				'translation-languages'                => array( 'en_US', 'fr_FR', 'ne_NP' ),
				'publish-languages'                    => array( 'en_US', 'fr_FR', 'ne_NP' ),
				'url-slugs'                            => array(
					'en_US' => 'en',
					'fr_FR' => 'fr',
					'ne_NP' => 'ne',
				),
				'add-subdirectory-to-default-language' => 'no',
			)
		);
		cfpll_tpi_create_dictionary( 'fr_FR' );
		cfpll_tpi_create_dictionary( 'ne_NP' );

		$cfpll_tpi_settings            = get_option( 'cfpll_settings', array() );
		$cfpll_tpi_settings            = is_array( $cfpll_tpi_settings ) ? $cfpll_tpi_settings : array();
		$cfpll_tpi_settings['modules'] = array_merge(
			(array) ( $cfpll_tpi_settings['modules'] ?? array() ),
			array(
				'tpi'  => true,
				'slug' => true,
			)
		);
		$cfpll_tpi_settings['slug']    = array(
			'bases'       => array(),
			'x_default'   => 'polylang',
			'share_slugs' => true,
		);
		$cfpll_tpi_settings['tpi']     = array(
			'literal_seo'      => true,
			'legacy_redirects' => true,
			'hreflang_regions' => false,
		);
		update_option( 'cfpll_settings', $cfpll_tpi_settings );

		$cfpll_tpi_ids              = array();
		$cfpll_tpi_ids['materials'] = cfpll_tpi_insert_term(
			array(
				'taxonomy' => 'category',
				'name'     => 'Materials',
				'slug'     => 'materials',
			)
		);
		$cfpll_tpi_ids['raw']       = cfpll_tpi_insert_term(
			array(
				'taxonomy' => 'category',
				'name'     => 'Raw materials',
				'slug'     => 'raw-materials',
				'parent'   => $cfpll_tpi_ids['materials'],
			)
		);
		$cfpll_tpi_ids['wool']      = cfpll_tpi_insert_term(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'Wool',
				'slug'     => 'wool',
			)
		);
		$cfpll_tpi_ids['company']   = cfpll_tpi_insert_post(
			array(
				'post_type'  => 'page',
				'post_name'  => 'company',
				'post_title' => 'Company',
			)
		);
		$cfpll_tpi_ids['about']     = cfpll_tpi_insert_post(
			array(
				'post_type'    => 'page',
				'post_name'    => 'about-us',
				'post_title'   => 'About us',
				'post_content' => "<!-- wp:paragraph -->\n<p>Who we are.</p>\n<!-- /wp:paragraph -->",
				'post_parent'  => $cfpll_tpi_ids['company'],
				'menu_order'   => 3,
				'post_date'    => '2024-03-01 10:00:00',
				'meta'         => array( '_wp_page_template' => 'page-no-title' ),
			)
		);
		$cfpll_tpi_ids['home']      = cfpll_tpi_insert_post(
			array(
				'post_type'    => 'page',
				'post_name'    => 'home',
				'post_title'   => 'Home',
				'post_content' => "<!-- wp:heading {\"level\":1} -->\n<h1 class=\"wp-block-heading\">Welcome</h1>\n<!-- /wp:heading -->",
			)
		);
		$cfpll_tpi_ids['story']     = cfpll_tpi_insert_post(
			array(
				'post_name'    => 'our-story',
				'post_title'   => 'Our story',
				'post_content' => "<!-- wp:paragraph -->\n<p>Our story begins in 1999.</p>\n<!-- /wp:paragraph -->",
				'post_date'    => '2024-03-01 10:00:00',
				'terms'        => array(
					'category' => array( $cfpll_tpi_ids['raw'] ),
					'post_tag' => array( $cfpll_tpi_ids['wool'] ),
				),
			)
		);
		// A modification time apart from the creation time, so TPI-04 can tell them apart.
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_modified'     => '2024-03-02 11:00:00',
				'post_modified_gmt' => '2024-03-02 11:00:00',
			),
			array( 'ID' => $cfpll_tpi_ids['about'] )
		);
		clean_post_cache( $cfpll_tpi_ids['about'] );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $cfpll_tpi_ids['home'] );
		delete_option( 'rewrite_rules' );
		cfpll_tpi_print( $cfpll_tpi_ids );
		break;

	case 'tp_state':
		if ( ! class_exists( 'TRP_Translate_Press' ) ) {
			WP_CLI::error( 'TranslatePress is not loaded: run through tpi-tp-context.php.' );
		}
		$cfpll_tpi_query    = TRP_Translate_Press::get_trp_instance()->get_component( 'query' );
		$cfpll_tpi_gettext  = $cfpll_tpi_query->get_query_component( 'gettext_table_creation' );
		$cfpll_tpi_settings = (array) get_option( 'trp_settings', array() );
		foreach ( (array) $cfpll_tpi_settings['translation-languages'] as $cfpll_tpi_locale ) {
			if ( $cfpll_tpi_settings['default-language'] !== $cfpll_tpi_locale ) {
				$cfpll_tpi_query->check_table( $cfpll_tpi_settings['default-language'], $cfpll_tpi_locale );
			}
			$cfpll_tpi_gettext->check_gettext_table( $cfpll_tpi_locale );
		}
		$cfpll_tpi_query->check_original_table();
		$cfpll_tpi_query->check_original_meta_table();
		$cfpll_tpi_gettext->check_gettext_original_table();
		$cfpll_tpi_gettext->check_gettext_original_meta_table();
		$cfpll_tpi_query->check_machine_translation_lock_table();
		echo "ok\n";
		break;

	case 'teardown':
		$cfpll_tpi_objects = cfpll_tpi_objects();
		foreach ( $cfpll_tpi_objects['posts'] as $cfpll_tpi_id ) {
			wp_delete_post( $cfpll_tpi_id, true );
		}
		foreach ( $cfpll_tpi_objects['terms'] as $cfpll_tpi_id => $cfpll_tpi_taxonomy ) {
			wp_delete_term( $cfpll_tpi_id, $cfpll_tpi_taxonomy );
		}
		foreach ( cfpll_tpi_trp_tables() as $cfpll_tpi_table ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$cfpll_tpi_table}`" );
		}
		$cfpll_tpi_names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'trp_' ) . '%' ) );
		foreach ( array_merge( $cfpll_tpi_names, array( 'cfpll_tpi_pagination', 'cfpll_tpi_runs', 'cfpll_e2e_tpi_rewrites' ) ) as $cfpll_tpi_name ) {
			delete_option( $cfpll_tpi_name );
		}
		foreach ( array_keys( cfpll_tpi_mu_plugins() ) as $cfpll_tpi_name ) {
			$cfpll_tpi_file = WPMU_PLUGIN_DIR . "/cfpll-e2e-tpi-{$cfpll_tpi_name}.php";
			if ( file_exists( $cfpll_tpi_file ) ) {
				unlink( $cfpll_tpi_file );
			}
		}
		$cfpll_tpi_saved = get_option( $cfpll_tpi_backup );
		if ( is_array( $cfpll_tpi_saved ) ) {
			foreach ( $cfpll_tpi_saved as $cfpll_tpi_name => $cfpll_tpi_old ) {
				if ( null === $cfpll_tpi_old ) {
					delete_option( $cfpll_tpi_name );
				} else {
					update_option( $cfpll_tpi_name, $cfpll_tpi_old );
				}
			}
			delete_option( $cfpll_tpi_backup );
		}
		delete_option( 'rewrite_rules' );
		echo "ok\n";
		break;

	case 'dict':
		$cfpll_tpi_data = cfpll_tpi_json( $cfpll_tpi_raw );
		cfpll_tpi_create_dictionary( (string) $cfpll_tpi_data['locale'] );
		foreach ( (array) $cfpll_tpi_data['rows'] as $cfpll_tpi_row ) {
			if ( ! empty( $cfpll_tpi_data['replace'] ) ) {
				$wpdb->delete( cfpll_tpi_dictionary_table( (string) $cfpll_tpi_data['locale'] ), array( 'original' => (string) $cfpll_tpi_row['original'] ) );
			}
			$cfpll_tpi_original_id = null;
			$cfpll_tpi_originals   = $wpdb->prefix . 'trp_original_strings';
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $cfpll_tpi_originals ) ) === $cfpll_tpi_originals ) {
				$cfpll_tpi_original_id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$cfpll_tpi_originals}` WHERE original = %s", (string) $cfpll_tpi_row['original'] ) );
				if ( null === $cfpll_tpi_original_id ) {
					$wpdb->insert( $cfpll_tpi_originals, array( 'original' => (string) $cfpll_tpi_row['original'] ) );
					$cfpll_tpi_original_id = $wpdb->insert_id;
				}
			}
			$wpdb->insert(
				cfpll_tpi_dictionary_table( (string) $cfpll_tpi_data['locale'] ),
				array(
					'original_id' => null === $cfpll_tpi_original_id ? null : (int) $cfpll_tpi_original_id,
					'original'   => (string) $cfpll_tpi_row['original'],
					'translated' => (string) $cfpll_tpi_row['translated'],
					'status'     => (int) ( $cfpll_tpi_row['status'] ?? 2 ),
					'block_type' => (int) ( $cfpll_tpi_row['block_type'] ?? 0 ),
				)
			);
		}
		echo "ok\n";
		break;

	case 'slugs':
		cfpll_tpi_create_slug_tables();
		foreach ( (array) cfpll_tpi_json( $cfpll_tpi_raw ) as $cfpll_tpi_row ) {
			$cfpll_tpi_original = strtolower( rawurlencode( rawurldecode( (string) $cfpll_tpi_row['original'] ) ) );
			$cfpll_tpi_type     = (string) $cfpll_tpi_row['type'];
			$cfpll_tpi_oid      = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}trp_slug_originals WHERE original = %s AND type = %s", $cfpll_tpi_original, $cfpll_tpi_type ) );
			if ( 0 === $cfpll_tpi_oid ) {
				$wpdb->insert(
					$wpdb->prefix . 'trp_slug_originals',
					array(
						'original' => $cfpll_tpi_original,
						'type'     => $cfpll_tpi_type,
					)
				);
				$cfpll_tpi_oid = (int) $wpdb->insert_id;
			}
			$wpdb->insert(
				$wpdb->prefix . 'trp_slug_translations',
				array(
					'original_id' => $cfpll_tpi_oid,
					'translated'  => strtolower( rawurlencode( rawurldecode( (string) $cfpll_tpi_row['translated'] ) ) ),
					'language'    => (string) $cfpll_tpi_row['language'],
					'status'      => (int) ( $cfpll_tpi_row['status'] ?? 2 ),
				)
			);
		}
		echo "ok\n";
		break;

	case 'post':
		echo cfpll_tpi_insert_post( (array) cfpll_tpi_json( $cfpll_tpi_raw ) ), "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- An int.
		break;

	case 'term':
		echo cfpll_tpi_insert_term( (array) cfpll_tpi_json( $cfpll_tpi_raw ) ), "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- An int.
		break;

	case 'link':
		$cfpll_tpi_data = cfpll_tpi_json( $cfpll_tpi_raw );
		$cfpll_tpi_ids  = array_map( 'intval', (array) $cfpll_tpi_data['ids'] );
		if ( 'term' === $cfpll_tpi_data['kind'] ) {
			pll_save_term_translations( $cfpll_tpi_ids );
		} else {
			pll_save_post_translations( $cfpll_tpi_ids );
		}
		echo "ok\n";
		break;

	case 'get_post':
		$cfpll_tpi_post = get_post( (int) $cfpll_tpi_raw );
		if ( ! $cfpll_tpi_post ) {
			cfpll_tpi_print( null );
			break;
		}
		$cfpll_tpi_meta = array();
		foreach ( (array) get_post_meta( $cfpll_tpi_post->ID ) as $cfpll_tpi_key => $cfpll_tpi_values ) {
			$cfpll_tpi_meta[ $cfpll_tpi_key ] = maybe_unserialize( $cfpll_tpi_values[0] );
		}
		$cfpll_tpi_terms = array();
		foreach ( get_object_taxonomies( $cfpll_tpi_post->post_type ) as $cfpll_tpi_taxonomy ) {
			$cfpll_tpi_terms[ $cfpll_tpi_taxonomy ] = array_map( 'intval', wp_get_object_terms( $cfpll_tpi_post->ID, $cfpll_tpi_taxonomy, array( 'fields' => 'ids' ) ) );
		}
		cfpll_tpi_print(
			array_merge(
				$cfpll_tpi_post->to_array(),
				array(
					'meta'         => $cfpll_tpi_meta,
					'lang'         => pll_get_post_language( $cfpll_tpi_post->ID ),
					'translations' => pll_get_post_translations( $cfpll_tpi_post->ID ),
					'terms'        => $cfpll_tpi_terms,
					'permalink'    => get_permalink( $cfpll_tpi_post ),
				)
			)
		);
		break;

	case 'get_term':
		$cfpll_tpi_term = get_term( (int) $cfpll_tpi_raw );
		if ( ! $cfpll_tpi_term instanceof WP_Term ) {
			cfpll_tpi_print( null );
			break;
		}
		cfpll_tpi_print(
			array_merge(
				$cfpll_tpi_term->to_array(),
				array(
					'lang'         => pll_get_term_language( $cfpll_tpi_term->term_id ),
					'translations' => pll_get_term_translations( $cfpll_tpi_term->term_id ),
					'link'         => get_term_link( $cfpll_tpi_term ),
				)
			)
		);
		break;

	case 'translation':
		$cfpll_tpi_data = cfpll_tpi_json( $cfpll_tpi_raw );
		$cfpll_tpi_id   = 'term' === $cfpll_tpi_data['kind']
			? pll_get_term( (int) $cfpll_tpi_data['id'], (string) $cfpll_tpi_data['lang'] )
			: pll_get_post( (int) $cfpll_tpi_data['id'], (string) $cfpll_tpi_data['lang'] );
		echo (int) $cfpll_tpi_id, "\n";
		break;

	case 'checksum':
		if ( 'trp' === $cfpll_tpi_raw ) {
			$cfpll_tpi_tables = cfpll_tpi_trp_tables();
			$cfpll_tpi_create = array();
			foreach ( $cfpll_tpi_tables as $cfpll_tpi_table ) {
				// Columns, indexes and rows count; the AUTO_INCREMENT counter does not (a rolled-back insert still raises it).
				$cfpll_tpi_create[] = (string) preg_replace( '/ AUTO_INCREMENT=\d+/', '', (string) $wpdb->get_var( "SHOW CREATE TABLE `{$cfpll_tpi_table}`", 1 ) );
			}
			echo md5( implode( "\n", $cfpll_tpi_create ) . cfpll_tpi_rows_md5( $cfpll_tpi_tables ) . serialize( $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'trp_settings'" ) ) ), "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- A hash.
		} else {
			echo cfpll_tpi_rows_md5( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A hash.
				array( $wpdb->posts, $wpdb->postmeta, $wpdb->terms, $wpdb->termmeta, $wpdb->term_taxonomy, $wpdb->term_relationships, $wpdb->options ),
				'',
				array( $wpdb->options => "option_name NOT LIKE '\\_transient\\_%' AND option_name NOT LIKE '\\_site\\_transient\\_%'" )
			), "\n";
		}
		break;

	case 'polylang':
		cfpll_tpi_polylang( (array) cfpll_tpi_json( $cfpll_tpi_raw ) );
		delete_option( 'rewrite_rules' );
		echo "ok\n";
		break;

	case 'settings':
		$cfpll_tpi_settings = get_option( 'cfpll_settings', array() );
		update_option( 'cfpll_settings', cfpll_tpi_merge( is_array( $cfpll_tpi_settings ) ? $cfpll_tpi_settings : array(), (array) cfpll_tpi_json( $cfpll_tpi_raw ) ) );
		delete_option( 'rewrite_rules' );
		echo "ok\n";
		break;

	case 'trp':
		$cfpll_tpi_settings = get_option( 'trp_settings', array() );
		update_option( 'trp_settings', cfpll_tpi_merge( is_array( $cfpll_tpi_settings ) ? $cfpll_tpi_settings : array(), (array) cfpll_tpi_json( $cfpll_tpi_raw ) ) );
		echo "ok\n";
		break;

	case 'option':
		$cfpll_tpi_data = cfpll_tpi_json( $cfpll_tpi_raw );
		if ( null === $cfpll_tpi_data['value'] ) {
			delete_option( (string) $cfpll_tpi_data['name'] );
		} else {
			update_option( (string) $cfpll_tpi_data['name'], $cfpll_tpi_data['value'] );
		}
		echo "ok\n";
		break;

	case 'option_get':
		$cfpll_tpi_row = $wpdb->get_row( $wpdb->prepare( "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", $cfpll_tpi_raw ) );
		cfpll_tpi_print(
			$cfpll_tpi_row ? array(
				'value'    => maybe_unserialize( $cfpll_tpi_row->option_value ),
				'autoload' => (string) $cfpll_tpi_row->autoload,
				'bytes'    => strlen( (string) $cfpll_tpi_row->option_value ),
			) : null
		);
		break;

	case 'mu':
		$cfpll_tpi_plugins = cfpll_tpi_mu_plugins();
		if ( ! isset( $cfpll_tpi_plugins[ $cfpll_tpi_raw ] ) ) {
			WP_CLI::error( "Unknown must-use plugin {$cfpll_tpi_raw}." );
		}
		$cfpll_tpi_file = WPMU_PLUGIN_DIR . "/cfpll-e2e-tpi-{$cfpll_tpi_raw}.php";
		if ( '1' === $cfpll_tpi_flag ) {
			wp_mkdir_p( WPMU_PLUGIN_DIR );
			file_put_contents( $cfpll_tpi_file, $cfpll_tpi_plugins[ $cfpll_tpi_raw ] );
		} elseif ( file_exists( $cfpll_tpi_file ) ) {
			unlink( $cfpll_tpi_file );
		}
		delete_option( 'cfpll_e2e_tpi_rewrites' );
		echo "ok\n";
		break;

	case 'module_files':
		$cfpll_tpi_root  = dirname( __DIR__, 3 );
		$cfpll_tpi_found = array();
		$cfpll_tpi_iter  = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $cfpll_tpi_root . '/src', FilesystemIterator::SKIP_DOTS ) );
		foreach ( $cfpll_tpi_iter as $cfpll_tpi_file ) {
			if ( 'tp-context.php' === $cfpll_tpi_file->getFilename() ) {
				$cfpll_tpi_found[] = $cfpll_tpi_file->getPath();
			}
		}
		$cfpll_tpi_files = array();
		foreach ( $cfpll_tpi_found as $cfpll_tpi_dir ) {
			foreach ( (array) glob( $cfpll_tpi_dir . '/*.php' ) as $cfpll_tpi_php ) {
				$cfpll_tpi_files[] = substr( (string) $cfpll_tpi_php, strlen( $cfpll_tpi_root ) + 1 );
			}
		}
		sort( $cfpll_tpi_files );
		cfpll_tpi_print( $cfpll_tpi_files );
		break;

	default:
		WP_CLI::error( "Unknown command {$cfpll_tpi_cmd}." );
}
