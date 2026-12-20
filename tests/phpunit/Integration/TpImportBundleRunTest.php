<?php
/**
 * Runs `wp cfpll tp-import export|apply|export-strings|verify` and the `plan` additions in this process
 * (docs/specs/tp-import-bundle.md). tests/e2e/tp-import-bundle.spec.ts runs the same criteria through real
 * WP-CLI processes; these run the command's own code under PHPUnit (see TpImportFakes).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Tests\Fixtures\TpImportFakes;
use CompanionForPolylang\Tests\Fixtures\TpImportRunSite;
use WP_UnitTestCase;

/**
 * In-process bundles, page chrome and verify.
 */
class TpImportBundleRunTest extends WP_UnitTestCase {

	use TpImportRunSite;

	/**
	 * TranslatePress's dictionary and gettext tables for French (TranslatePress 3.4.2's columns that the
	 * import reads). Like the slug tables, real tables: `SHOW TABLES` lists no temporary table.
	 */
	private const STRING_TABLES = array( 'trp_dictionary_en_us_fr_fr', 'trp_gettext_fr_fr' );

	/**
	 * This test's folder for bundles and CSV files.
	 *
	 * @var string
	 */
	private string $dir = '';

	/**
	 * Creates TranslatePress's tables.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		self::tpi_create_slug_tables();
		global $wpdb;
		$collate = $wpdb->get_charset_collate();
		foreach ( self::STRING_TABLES as $table ) {
			// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query -- Past the test library's CREATE TEMPORARY TABLE filter.
			mysqli_query( $wpdb->dbh, "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}{$table}` ( id bigint(20) AUTO_INCREMENT NOT NULL PRIMARY KEY, original longtext NOT NULL, translated longtext, status int(20) DEFAULT 0 ) ENGINE=InnoDB {$collate}" );
		}
	}

	/**
	 * Drops them.
	 */
	public static function tear_down_after_class(): void {
		global $wpdb;
		foreach ( self::STRING_TABLES as $table ) {
			// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query
			mysqli_query( $wpdb->dbh, "DROP TABLE IF EXISTS `{$wpdb->prefix}{$table}`" );
		}
		self::tpi_drop_slug_tables();
		parent::tear_down_after_class();
	}

	/**
	 * Builds the fixture and a private folder.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->tpi_run_set_up();
		$this->dir = trailingslashit( get_temp_dir() ) . 'cfpll-tpi-bundle-test-' . wp_generate_password( 8, false );
		wp_mkdir_p( $this->dir );
	}

	/**
	 * Restores Polylang and deletes the folder.
	 */
	public function tear_down(): void {
		self::delete_tree( $this->dir );
		$this->tpi_run_tear_down();
		parent::tear_down();
	}

	/**
	 * Deletes a folder and everything in it.
	 *
	 * @param string $dir Folder.
	 */
	private static function delete_tree( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $items as $item ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.WP.AlternativeFunctions.unlink_unlink
			$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}

	/**
	 * French dictionary rows for the fixture's posts; "Who we are." stays untranslated (a miss).
	 */
	private function dictionary(): void {
		TpImportFakes::dict(
			'fr_FR',
			array(
				array(
					'original'   => 'Company',
					'translated' => 'Entreprise',
				),
				array(
					'original'   => 'About us',
					'translated' => 'À propos',
				),
				array(
					'original'   => 'Our story',
					'translated' => 'Notre histoire',
				),
				array(
					'original'   => 'Our story begins in 1999.',
					'translated' => 'Notre histoire commence en 1999.',
				),
			)
		);
	}

	/**
	 * The fixture's three source posts, as --ids.
	 */
	private function scope(): string {
		return implode( ',', array( $this->run_ids['company'], $this->run_ids['about'], $this->run_ids['story'] ) );
	}

	/**
	 * Exports the fixture's posts and returns the bundle's path.
	 *
	 * @param array<string, mixed> $assoc More options.
	 */
	private function export( array $assoc = array() ): string {
		$file = $this->dir . '/bundle.json';
		$out  = $this->tpi_cli( 'export', $assoc + array( 'file' => $file, 'ids' => $this->scope() ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( 0, $this->run_exit, $out );
		$this->assertFileExists( $file );
		return $file;
	}

	/**
	 * What the import wrote for the fixture's posts, in a form two imports can be compared by.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function snapshot(): array {
		$out = array();
		foreach ( array( 'company', 'about', 'story' ) as $name ) {
			foreach ( array( 'fr', 'ne' ) as $lang ) {
				$id   = $this->tpi_translation( $this->run_ids[ $name ], $lang );
				$post = $id > 0 ? get_post( $id ) : null;
				if ( ! $post instanceof \WP_Post ) {
					continue;
				}
				$terms = array();
				foreach ( array( 'category', 'post_tag' ) as $taxonomy ) {
					$terms[ $taxonomy ] = wp_get_object_terms( $id, $taxonomy, array( 'fields' => 'slugs' ) );
				}
				$out[ $name . ':' . $lang ] = array(
					'type'     => $post->post_type,
					'status'   => $post->post_status,
					'title'    => $post->post_title,
					'content'  => $post->post_content,
					'excerpt'  => $post->post_excerpt,
					'slug'     => $post->post_name,
					'order'    => $post->menu_order,
					'parent'   => $post->post_parent > 0 ? (int) pll_get_post( $post->post_parent, 'en' ) : 0,
					'template' => get_post_meta( $id, '_wp_page_template', true ),
					'phone'    => get_post_meta( $id, 'phone', true ),
					'terms'    => $terms,
				);
			}
		}
		return $out;
	}

	/**
	 * Recomputes a changed bundle's checksum, as a hand-edited but consistent file would have it.
	 *
	 * @param array<string, mixed> $file Decoded bundle.
	 * @return array<string, mixed>
	 */
	private static function resign( array $file ): array {
		$file['checksum'] = hash( 'sha256', (string) wp_json_encode( $file['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		return $file;
	}

	/**
	 * `export` writes one JSON file only its owner can read, with the format version, the source site, the
	 * languages and a SHA-256 checksum of the body, and writes nothing to the database.
	 *
	 * @spec TPI-25
	 */
	public function test_export_writes_a_private_checksummed_bundle_and_nothing_else(): void {
		$this->dictionary();
		$out = $this->tpi_cli( 'export', array( 'ids' => $this->scope() ) );
		$this->assertSame( 1, $this->run_exit, 'Without --file, export stops. ' . $out );

		$before = $this->tpi_counts();
		$file   = $this->export();

		$this->assertSame( $before, $this->tpi_counts(), 'export writes nothing to the database' );
		$this->assertSame( 0, $this->tpi_translation( $this->run_ids['about'] ) );
		$this->assertSame( '0600', substr( sprintf( '%o', fileperms( $file ) ), -4 ), 'only its owner can read the bundle' );

		$bundle = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertIsArray( $bundle );
		$this->assertSame( 1, $bundle['format'] );
		$this->assertSame( home_url(), $bundle['home'] );
		$this->assertEqualsCanonicalizing( array( 'en', 'fr', 'ne' ), array_column( $bundle['languages'], 'slug' ) );
		$this->assertSame( self::resign( $bundle )['checksum'], $bundle['checksum'], 'the checksum is the SHA-256 of the body' );
		$this->assertEqualsCanonicalizing(
			array( $this->run_ids['company'], $this->run_ids['about'], $this->run_ids['story'] ),
			array_column( $bundle['body']['posts'], 'id' )
		);
		$about = current( wp_list_filter( $bundle['body']['posts'], array( 'id' => $this->run_ids['about'] ) ) );
		$this->assertSame( 'À propos', $about['translations']['fr']['post_title'] );
	}

	/**
	 * `apply` on a site without TranslatePress data writes what `run` writes; `--dry-run` writes nothing.
	 *
	 * @spec TPI-26
	 */
	public function test_apply_writes_what_run_writes_and_dry_run_writes_nothing(): void {
		$this->dictionary();
		$out = $this->tpi_cli( 'run', array( 'ids' => $this->scope() ) );
		$this->assertSame( 0, $this->run_exit, $out );
		$run = $this->snapshot();
		$this->assertSame( 'À propos', $run['about:fr']['title'] ?? null, 'Control: run imports the French page.' );

		$file = $this->export();
		$this->tpi_cli( 'undo' );
		$this->assertSame( 0, $this->tpi_translation( $this->run_ids['about'] ), 'Fixture: undo removed the run.' );

		$before = $this->tpi_counts();
		$out    = $this->tpi_cli( 'apply', array( 'dry-run' => true ), array( $file ) );
		$this->assertSame( 0, $this->run_exit, $out );
		$this->assertStringContainsString( 'Dry run: nothing was written.', $out );
		$this->assertSame( $before, $this->tpi_counts(), '--dry-run writes nothing' );

		$out = $this->tpi_cli( 'apply', array(), array( $file ) );
		$this->assertSame( 0, $this->run_exit, $out );
		$this->assertStringContainsString( 'Import done.', $out );
		$this->assertSame( $run, $this->snapshot(), 'apply writes what run wrote' );
	}

	/**
	 * A source post changed after the export is skipped and listed with the reason; the others are applied.
	 *
	 * @spec TPI-27
	 */
	public function test_apply_skips_sources_changed_after_the_export(): void {
		global $wpdb;
		$this->dictionary();
		$file = $this->export();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => '2030-01-01 00:00:00' ), array( 'ID' => $this->run_ids['about'] ) );
		clean_post_cache( $this->run_ids['about'] );
		wp_update_post(
			array(
				'ID'        => $this->run_ids['company'],
				'post_name' => 'firm',
			)
		);

		$out = $this->tpi_cli( 'apply', array(), array( $file ) );

		$this->assertSame( 0, $this->run_exit, $out );
		$this->assertStringContainsString( 'Skipped, changed on this site after the export:', $out );
		$this->assertStringContainsString( 'page ' . $this->run_ids['about'] . ': the post was modified after the export', $out );
		$this->assertStringContainsString( 'page ' . $this->run_ids['company'] . ': the post type or slug changed after the export', $out );
		$this->assertSame( 0, $this->tpi_translation( $this->run_ids['about'] ), 'the changed page is not translated' );
		$this->assertSame( 0, $this->tpi_translation( $this->run_ids['company'] ), 'nor the renamed one' );
		$this->assertGreaterThan( 0, $this->tpi_translation( $this->run_ids['story'] ), 'Control: the unchanged post is applied.' );
	}

	/**
	 * Bundles that fail a check.
	 *
	 * @return array<string, array{0: callable(string): string, 1: string}>
	 */
	public static function refused_bundles(): array {
		$edit = static function ( callable $change ): callable {
			return static fn( string $text ): string => (string) wp_json_encode( $change( json_decode( $text, true ) ) );
		};
		return array(
			'not JSON'           => array( static fn(): string => 'a:1:{s:4:"body";s:0:"";}', 'not valid JSON' ),
			'cut short'          => array( static fn( string $text ): string => substr( $text, 0, (int) ( strlen( $text ) / 2 ) ), 'not valid JSON' ),
			'another format'     => array(
				$edit(
					static function ( array $file ): array {
						$file['format'] = 2;
						return $file;
					}
				),
				'format version is 2',
			),
			'changed body'       => array(
				$edit(
					static function ( array $file ): array {
						$file['body']['posts'][0]['translations']['fr']['post_title'] = 'Changed';
						return $file;
					}
				),
				'checksum does not match',
			),
			'unknown language'   => array(
				$edit(
					static function ( array $file ): array {
						$file['body']['locales']['de_DE'] = 'de';
						return self::resign( $file );
					}
				),
				'language de is not a Polylang language',
			),
			'unknown post type'  => array(
				$edit(
					static function ( array $file ): array {
						$file['body']['posts'][0]['post_type'] = 'cfpll_none';
						return self::resign( $file );
					}
				),
				'post type cfpll_none is not translated',
			),
			'excluded meta key'  => array(
				$edit(
					static function ( array $file ): array {
						$file['body']['posts'][0]['translations']['fr']['meta']['_edit_lock'] = array( '1:1' );
						return self::resign( $file );
					}
				),
				'meta key _edit_lock',
			),
			'unknown taxonomy'   => array(
				$edit(
					static function ( array $file ): array {
						$file['body']['terms'][0]['taxonomy'] = 'cfpll_none';
						return self::resign( $file );
					}
				),
				'taxonomy cfpll_none is not translated',
			),
			'excluded term meta' => array(
				$edit(
					static function ( array $file ): array {
						$file['body']['terms'][0]['meta']['_edit_lock'] = array( '1:1' );
						return self::resign( $file );
					}
				),
				'meta key _edit_lock',
			),
		);
	}

	/**
	 * A bundle that is not JSON, of another format, changed after the export, or holding a language, type,
	 * taxonomy or meta key this site does not accept is refused with the reason, and nothing is written.
	 *
	 * @dataProvider refused_bundles
	 * @spec TPI-28
	 * @group security
	 *
	 * @param callable(string): string $change  Turns the exported text into the bad one.
	 * @param string                   $message Part of the reason.
	 */
	public function test_apply_refuses_a_bundle_that_fails_a_check( callable $change, string $message ): void {
		$this->dictionary();
		$file = $this->export();
		$out  = $this->tpi_cli( 'apply', array( 'dry-run' => true ), array( $file ) );
		$this->assertSame( 0, $this->run_exit, 'Control: the bundle as exported is accepted. ' . $out );

		$bad = $this->dir . '/bad.json';
		file_put_contents( $bad, $change( (string) file_get_contents( $file ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$before = $this->tpi_counts();

		$out = $this->tpi_cli( 'apply', array(), array( $bad ) );

		$this->assertSame( 1, $this->run_exit, $out );
		$this->assertStringContainsString( $message, $out );
		$this->assertStringContainsString( 'Nothing was written.', $out );
		$this->assertSame( $before, $this->tpi_counts(), 'nothing is written' );
		$this->assertFalse( get_option( 'cfpll_tpi_runs' ), 'no run is recorded' );
	}

	/**
	 * A file that cannot be read stops `apply`.
	 *
	 * @spec TPI-28
	 * @group security
	 */
	public function test_apply_stops_on_a_missing_file(): void {
		$this->dictionary();
		$file = $this->export();
		$this->tpi_cli( 'apply', array( 'dry-run' => true ), array( $file ) );
		$this->assertSame( 0, $this->run_exit, 'Control: an exported file is read.' );

		$out = $this->tpi_cli( 'apply', array(), array( $this->dir . '/missing.json' ) );
		$this->assertSame( 1, $this->run_exit, $out );
		$this->assertStringContainsString( 'Cannot read', $out );
	}

	/**
	 * `--misses` writes a CSV of every untranslated field: source ID, language, field path, source text.
	 *
	 * @spec TPI-35
	 */
	public function test_misses_lists_every_untranslated_field_as_csv(): void {
		$this->dictionary();
		$csv     = $this->dir . '/misses.csv';
		$summary = $this->dir . '/misses-summary.txt';
		$file    = $this->export(
			array(
				'misses'         => $csv,
				'misses-summary' => $summary,
			)
		);

		$text = (string) file_get_contents( $csv ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertStringStartsWith( "source,language,field,text\n", $text );
		$this->assertMatchesRegularExpression( '/^' . $this->run_ids['about'] . ',fr,post_content[^,\n]*,"?Who we are\."?$/m', $text, 'the untranslated paragraph' );
		$this->assertMatchesRegularExpression( '/^' . $this->run_ids['about'] . ',ne,post_title,"?About us"?$/m', $text, 'every field of a language without dictionary rows' );
		$this->assertDoesNotMatchRegularExpression( '/^' . $this->run_ids['about'] . ',fr,post_title,/m', $text, 'a translated field is no miss' );
		$summary_text = (string) file_get_contents( $summary ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertStringContainsString( 'By field:', $summary_text );
		$this->assertStringContainsString( 'post_content', $summary_text );
		$this->assertStringContainsString( '"Who we are."', $summary_text, 'The most frequent missing string is named.' );

		$applied = $this->dir . '/applied.csv';
		$out     = $this->tpi_cli( 'apply', array( 'misses' => $applied ), array( $file ) );
		$this->assertSame( 0, $this->run_exit, $out );
		$this->assertMatchesRegularExpression( '/^' . $this->run_ids['about'] . ',fr,post_content[^,\n]*,"?Who we are\."?$/m', (string) file_get_contents( $applied ), 'apply writes the misses too' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertStringContainsString( 'Misses summary:', $out );
	}

	/**
	 * A dictionary row translating a string to itself is not counted as an untranslated miss.
	 *
	 * @spec TPI-35
	 */
	public function test_identity_dictionary_rows_are_not_counted_as_misses(): void {
		TpImportFakes::dict(
			'fr_FR',
			array(
				array(
					'original'   => 'Keep me',
					'translated' => 'Keep me',
				),
			)
		);
		$this->string_rows( array( array( 'Keep me', 'Keep me', 2 ) ), array() );
		$id  = $this->tpi_post(
			array(
				'post_title'   => 'Keep me',
				'post_content' => "<!-- wp:paragraph -->\n<p>Keep me</p>\n<!-- /wp:paragraph -->",
			)
		);
		$csv = $this->dir . '/identity-misses.csv';

		$out = $this->tpi_cli(
			'run',
			array(
				'ids'    => (string) $id,
				'misses' => $csv,
			)
		);
		$this->assertSame( 0, $this->run_exit, $out );
		$this->assertStringContainsString( 'Success: Import done.', $out );
		$text = (string) file_get_contents( $csv ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading the misses file.
		$this->assertDoesNotMatchRegularExpression( '/^' . $id . ',fr,post_title,/m', $text, 'The identity title is no miss.' );
		$this->assertDoesNotMatchRegularExpression( '/^' . $id . ',fr,post_content[^,]*,"?Keep me"?$/m', $text, 'The identity paragraph is no miss.' );
		$this->assertMatchesRegularExpression( '/^' . $id . ',ne,post_title,"?Keep me"?$/m', $text, 'Control: another language without the identity row still lists the miss.' );
	}

	/**
	 * Adds rows to TranslatePress's French dictionary and gettext tables.
	 *
	 * @param array<int, array{0: string, 1: string, 2: int}> $dictionary Rows: original, translated, status.
	 * @param array<int, array{0: string, 1: string, 2: int}> $gettext    Rows: original, translated, status.
	 */
	private function string_rows( array $dictionary, array $gettext ): void {
		global $wpdb;
		foreach ( array(
			'trp_dictionary_en_us_fr_fr' => $dictionary,
			'trp_gettext_fr_fr'          => $gettext,
		) as $table => $rows ) {
			foreach ( $rows as $row ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->insert(
					$wpdb->prefix . $table,
					array(
						'original'   => $row[0],
						'translated' => $row[1],
						'status'     => $row[2],
					)
				);
			}
		}
	}

	/**
	 * `plan` counts, per language, the dictionary rows no imported post uses and the translated gettext rows.
	 *
	 * @spec TPI-36
	 */
	public function test_plan_counts_page_chrome_and_theme_strings(): void {
		$this->string_rows(
			array(
				array( 'Follow us', 'Suivez-nous', 2 ),
				array( 'Newsletter', 'Lettre', 1 ),
				array( 'About us', 'À propos', 2 ),
				array( 'Not translated', '', 2 ),
				array( 'Draft', 'Brouillon', 0 ),
			),
			array(
				array( 'Search', 'Rechercher', 2 ),
				array( 'Skip', 'Passer', 0 ),
			)
		);

		$out = $this->tpi_cli( 'plan', array( 'ids' => $this->scope() ) );

		$this->assertSame( 0, $this->run_exit, $out );
		$this->assertStringContainsString( 'Page chrome and theme strings, not imported', $out );
		$this->assertStringContainsString( 'fr_FR (fr): 2 dictionary strings no imported post uses, 1 translated gettext strings', $out );
		$this->assertStringContainsString( 'ne_NP (ne): 0 dictionary strings no imported post uses, 0 translated gettext strings', $out );
	}

	/**
	 * `export-strings` writes one PHP file per language returning plain original => translation pairs; a
	 * string that looks like code stays a string, and including the file runs nothing.
	 *
	 * @spec TPI-39
	 * @group security
	 */
	public function test_export_strings_writes_plain_pairs_that_run_no_code(): void {
		$original = "It's \"quoted\", a \\ and \$var";
		$code     = "'); echo 'ran'; ('<?php echo \"ran\"; ?>";
		$this->string_rows(
			array(
				array( 'Follow us', 'Suivez-nous', 2 ),
				array( $original, $code, 2 ),
			),
			array( array( 'Search', 'Rechercher', 2 ) )
		);

		$out = $this->tpi_cli( 'export_strings', array() );
		$this->assertSame( 1, $this->run_exit, 'Without --dir, export-strings stops. ' . $out );
		$before = $this->tpi_counts();

		$dir = $this->dir . '/strings/nested';
		$out = $this->tpi_cli( 'export_strings', array( 'dir' => $dir ) );
		$this->assertSame( 0, $this->run_exit, $out );
		$this->assertStringContainsString( '3 strings for fr_FR.', $out );

		$fr = $dir . '/fr_FR.php';
		$this->assertFileExists( $fr );
		$this->assertSame( '0600', substr( sprintf( '%o', fileperms( $fr ) ), -4 ) );
		ob_start();
		$pairs = include $fr;
		$this->assertSame( '', (string) ob_get_clean(), 'including the file prints nothing' );
		$this->assertSame(
			array(
				'Follow us' => 'Suivez-nous',
				$original   => $code,
				'Search'    => 'Rechercher',
			),
			$pairs
		);
		$this->assertSame( array(), include $dir . '/ne_NP.php', 'a language without rows gets an empty file' );
		$this->assertSame( $before, $this->tpi_counts(), 'export-strings writes nothing to the database' );
	}

	/**
	 * Source term SEO meta is exported and copied to term translations; skipped meta keys are not.
	 *
	 * @spec TPI-11
	 * @spec TPI-28
	 */
	public function test_term_meta_is_exported_and_copied_to_translations(): void {
		$this->dictionary();
		$raw = $this->run_ids['raw'];
		update_term_meta( $raw, 'rank_math_title', 'Matières premières | Boutique' );
		update_term_meta( $raw, 'rank_math_description', 'Laine de qualité' );
		update_term_meta( $raw, '_edit_lock', '1:1' );

		$file   = $this->export();
		$bundle = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$term   = current( wp_list_filter( $bundle['body']['terms'], array( 'id' => $raw ) ) );
		$this->assertIsArray( $term );
		$this->assertSame( array( 'Matières premières | Boutique' ), $term['meta']['rank_math_title'] ?? null, 'Term SEO meta is in the bundle.' );
		$this->assertArrayNotHasKey( '_edit_lock', $term['meta'] ?? array(), 'Skipped meta keys are not exported.' );

		$out = $this->tpi_cli( 'apply', array(), array( $file ) );
		$this->assertSame( 0, $this->run_exit, $out );
		$fr = (int) pll_get_term( $raw, 'fr' );
		$this->assertGreaterThan( 0, $fr, 'Control: the French term is created.' );
		$this->assertSame( 'Matières premières | Boutique', get_term_meta( $fr, 'rank_math_title', true ) );
		$this->assertSame( 'Laine de qualité', get_term_meta( $fr, 'rank_math_description', true ) );
		$this->assertSame( '', get_term_meta( $fr, '_edit_lock', true ), 'A skipped meta key is not copied.' );
	}

	/**
	 * `export-strings` keeps short chrome strings and skips site identity, long content, line
	 * breaks, markdown and HTML blocks.
	 *
	 * @spec TPI-39
	 */
	public function test_export_strings_skips_content_and_site_identity(): void {
		update_option( 'blogname', 'My Shop' );
		update_option( 'blogdescription', 'Wool from Nepal' );
		$long_original   = str_repeat( 'a', 301 );
		$long_translated = str_repeat( 'b', 301 );
		$this->string_rows(
			array(
				array( 'Follow us', 'Suivez-nous', 2 ),
				array( 'My Shop', 'Boutique', 2 ),
				array( 'Wool from Nepal', 'Laine du Népal', 2 ),
				array( $long_original, $long_translated, 2 ),
				array( "Line one\nLine two", 'Deux lignes', 2 ),
				array( '# Heading', 'Titre', 2 ),
				array( '<div>Block</div>', 'Bloc', 2 ),
				array( '[Link](https://example.com)', 'Lien', 2 ),
			),
			array( array( 'Search', 'Rechercher', 2 ) )
		);

		$out = $this->tpi_cli( 'export_strings', array( 'dir' => $this->dir . '/strings' ) );
		$this->assertSame( 0, $this->run_exit, $out );
		$pairs = include $this->dir . '/strings/fr_FR.php';
		$this->assertIsArray( $pairs );
		$this->assertSame(
			array(
				'Follow us' => 'Suivez-nous',
				'Search'    => 'Rechercher',
			),
			$pairs,
			'Only short chrome strings are exported.'
		);
	}

	/**
	 * Page heads for verify: both sides print the same head, except what the test changes.
	 *
	 * @param string $tp_title  TranslatePress's title.
	 * @param string $pll_title Polylang's title.
	 * @param string $desc      Both sides' meta description.
	 */
	private static function pages( string $tp_title, string $pll_title, string $desc = 'Wool from Nepal' ): void {
		TpImportFakes::$render = static function ( string $context, string $url ) use ( $tp_title, $pll_title, $desc ): string {
			unset( $url );
			$title = 'tp' === $context ? $tp_title : $pll_title;
			return '<!doctype html><html lang="fr-FR"><head><title>' . esc_html( $title ) . '</title><meta name="description" content="' . esc_attr( $desc ) . '"></head><body><h1>À propos</h1></body></html>';
		};
	}

	/**
	 * Titles that differ in typography only are listed apart and fail `verify` only with `--strict`; another
	 * difference fails it.
	 *
	 * @spec TPI-37
	 */
	public function test_typography_only_differences_fail_only_with_strict(): void {
		$this->dictionary();
		$this->tpi_cli( 'run', array( 'ids' => (string) $this->run_ids['about'] ) );
		$this->assertGreaterThan( 0, $this->tpi_translation( $this->run_ids['about'] ), 'Fixture: the page is imported.' );
		$ids = array( 'ids' => (string) $this->run_ids['about'] );

		self::pages( "Qui l'a fait - Boutique...", 'Qui l’a fait – Boutique…' );
		$out = $this->tpi_cli( 'verify', $ids );
		$this->assertSame( 0, $this->run_exit, $out );
		$this->assertStringContainsString( 'Differences in typography only (not counted; --strict counts them):', $out );
		$this->assertStringContainsString( 'title: typography only', $out );

		$out = $this->tpi_cli( 'verify', $ids + array( 'strict' => true ) );
		$this->assertSame( 1, $this->run_exit, '--strict counts them. ' . $out );
		$this->assertStringContainsString( '(counted with --strict)', $out );

		self::pages( 'Qui l’a fait – Boutique', 'Something else' );
		$out = $this->tpi_cli( 'verify', $ids );
		$this->assertSame( 1, $this->run_exit, 'Control: another difference counts. ' . $out );
		$this->assertStringContainsString( 'title: TranslatePress "Qui l’a fait – Boutique", Polylang "Something else"', $out );
	}

	/**
	 * An SEO variable left in the imported page's title or description fails `verify`, even when TranslatePress
	 * printed it too; a lone percent sign is no variable.
	 *
	 * @spec TPI-38
	 * @group seo
	 */
	public function test_verify_flags_an_unreplaced_seo_variable(): void {
		$this->dictionary();
		$this->tpi_cli( 'run', array( 'ids' => (string) $this->run_ids['about'] ) );
		$fr = $this->tpi_translation( $this->run_ids['about'] );
		$this->assertGreaterThan( 0, $fr, 'Fixture: the page is imported.' );
		$path = (string) wp_parse_url( (string) get_permalink( $fr ), PHP_URL_PATH );
		$ids  = array( 'ids' => (string) $this->run_ids['about'] );

		self::pages( 'Laine 5% mérinos | Boutique', 'Laine 5% mérinos | Boutique' );
		$out = $this->tpi_cli( 'verify', $ids );
		$this->assertSame( 0, $this->run_exit, 'Control: a percent sign alone is no variable. ' . $out );
		$this->assertStringContainsString( 'translated URLs render the same.', $out );

		self::pages( 'À propos %date% Boutique', 'À propos %date% Boutique' );
		$out = $this->tpi_cli( 'verify', $ids );
		$this->assertSame( 1, $this->run_exit, $out );
		$this->assertStringContainsString( $path . ' title: unreplaced variable %date%', $out );

		self::pages( 'À propos', 'À propos', '%%sitename%% wool' );
		$out = $this->tpi_cli( 'verify', $ids );
		$this->assertSame( 1, $this->run_exit, $out );
		$this->assertStringContainsString( $path . ' description: unreplaced variable %%sitename%%', $out );
	}
}
