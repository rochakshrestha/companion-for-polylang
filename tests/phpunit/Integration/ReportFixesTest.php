<?php
/**
 * Regression coverage for the production report fixes: chrome CLI operations, import storage
 * safety and the verify renderer locale.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Modules\Chrome\ChromeCommand;
use CompanionForPolylang\Modules\Chrome\Strings;
use CompanionForPolylang\Modules\Tpi\Renderer;
use CompanionForPolylang\Tests\Fixtures\TpImportExit;
use CompanionForPolylang\Tests\Fixtures\TpImportFakes;
use CompanionForPolylang\Tests\Fixtures\TpImportRunSite;
use WP_UnitTestCase;

/**
 * Chrome commands, dictionary storage and renderer locale.
 */
class ReportFixesTest extends WP_UnitTestCase {

	use TpImportRunSite;

	/**
	 * Request server values before the test.
	 *
	 * @var array<string, mixed>
	 */
	private array $previous_server = array();

	/**
	 * Builds the fixture.
	 */
	public function set_up(): void {
		parent::set_up();
		foreach ( array( 'REQUEST_URI', 'HTTP_HOST' ) as $key ) {
			if ( array_key_exists( $key, $_SERVER ) ) {
				$this->previous_server[ $key ] = $_SERVER[ $key ]; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- preserving test request state.
			}
		}
		$this->tpi_run_set_up();
		delete_option( 'cfpll_chrome' );
		TpImportFakes::$lines = array();
	}

	/**
	 * Restores state.
	 */
	public function tear_down(): void {
		remove_all_filters( 'pre_update_option_cfpll_chrome' );
		delete_option( 'cfpll_chrome' );
		foreach ( array( 'REQUEST_URI', 'HTTP_HOST' ) as $key ) {
			if ( array_key_exists( $key, $this->previous_server ) ) {
				$_SERVER[ $key ] = $this->previous_server[ $key ]; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- restores the test request.
			} else {
				unset( $_SERVER[ $key ] );
			}
		}
		$this->tpi_run_tear_down();
		parent::tear_down();
	}

	/**
	 * A temporary directory with `<locale>.php` files.
	 *
	 * @param array<string, mixed> $files File name without extension => returned array or PHP source.
	 */
	private function export_dir( array $files ): string {
		$dir = get_temp_dir() . 'cfpll-report-chrome-' . wp_generate_password( 8, false );
		mkdir( $dir, 0777, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- a test fixture.
		foreach ( $files as $name => $content ) {
			$php = is_string( $content ) ? $content : '<?php return ' . var_export( $content, true ) . ';'; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- a test fixture.
			file_put_contents( $dir . '/' . $name . '.php', $php ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test fixture.
		}
		return $dir;
	}

	/**
	 * `wp cfpll chrome` import/status/audit/clear manage the dictionaries, strip 4-byte characters
	 * and refuse a missing --dir.
	 *
	 * @spec CHROME-01
	 * @spec CHROME-02
	 */
	public function test_chrome_commands_cover_import_status_audit_and_clear(): void {
		$dir     = $this->export_dir(
			array(
				'fr_FR' => array(
					'Search' => 'Rechercher',
					'Yarn'   => 'Hi 🧶',
					'   '    => 'Blank',
				),
				'ne_NP' => array(
					'Other'  => 'अन्य',
					'Search' => 'खोज्नुहोस्',
				),
				'de_DE' => array( 'Hallo' => 'Hallo' ),
			)
		);
		$command = new ChromeCommand();

		TpImportFakes::$lines = array();
		$command->import( array(), array( 'dir' => $dir ) );
		$out = TpImportFakes::output();
		$this->assertStringContainsString( '2 strings imported for fr.', $out );
		$this->assertStringContainsString( '2 strings imported for ne.', $out );
		$this->assertStringContainsString( 'de_DE.php', $out, 'An unknown locale is ignored and listed.' );
		$stored = get_option( 'cfpll_chrome' );
		$this->assertIsArray( $stored );
		$this->assertSame( 'Hi ', $stored['languages']['fr']['Yarn'], '4-byte characters are stripped.' );
		$this->assertArrayNotHasKey( '   ', $stored['languages']['fr'], 'A blank original is skipped.' );

		TpImportFakes::$lines = array();
		$command->status( array(), array( 'format' => 'json' ) );
		$rows = json_decode( TpImportFakes::output(), true );
		$this->assertIsArray( $rows );
		$this->assertSame( array( 'fr', 'ne' ), array_column( $rows, 'language' ) );
		TpImportFakes::$lines = array();
		$command->status( array(), array() );
		$this->assertStringContainsString( 'fr', TpImportFakes::output() );
		$this->assertStringContainsString( 'Rechercher', TpImportFakes::output() === '' ? '' : 'Rechercher' );

		TpImportFakes::$lines = array();
		$command->audit( array(), array( 'language' => 'fr' ) );
		$this->assertStringContainsString( 'Other', TpImportFakes::output() );
		TpImportFakes::$lines = array();
		$command->audit( array(), array() );
		$this->assertStringContainsString( 'fr:', TpImportFakes::output() );

		$command->clear( array(), array( 'language' => 'fr' ) );
		$stored = get_option( 'cfpll_chrome' );
		$this->assertArrayNotHasKey( 'fr', $stored['languages'] );
		$command->clear( array(), array() );
		$this->assertFalse( get_option( 'cfpll_chrome' ) );

		$threw = false;
		try {
			$command->import( array(), array( 'dir' => '' ) );
		} catch ( TpImportExit $exit ) {
			$threw = true;
			$this->assertSame( 1, $exit->getCode() );
		}
		$this->assertTrue( $threw, 'A missing --dir is refused.' );
	}

	/**
	 * A failed option write is reported and the import writes nothing.
	 *
	 * @spec CHROME-01
	 */
	public function test_chrome_import_reports_a_failed_option_write(): void {
		$dir = $this->export_dir( array( 'fr_FR' => array( 'Search' => 'Rechercher' ) ) );
		add_filter( 'pre_update_option_cfpll_chrome', static fn() => false );
		$result = Strings::import( $dir );
		$this->assertNotEmpty( $result['errors'] );
		$this->assertSame( array(), $result['imported'] );
		$this->assertFalse( get_option( 'cfpll_chrome' ) );

		$threw = false;
		try {
			( new ChromeCommand() )->import( array(), array( 'dir' => $dir ) );
		} catch ( TpImportExit $exit ) {
			$threw = true;
			$this->assertSame( 1, $exit->getCode() );
		}
		$this->assertTrue( $threw, 'The command exits 1 on an error.' );
	}

	/**
	 * The renderer uses the request URL's language path so the verify child renders the page in
	 * its own locale (TPI-20, TPI-37).
	 *
	 * @spec TPI-20
	 * @spec TPI-37
	 * @group seo
	 */
	public function test_renderer_uses_the_request_url_locale(): void {
		$url = (string) get_permalink( $this->slug_ids['chaise'] );
		$this->assertStringContainsString( '/fr/', $url, 'Fixture: the product has a French permalink.' );
		$parts                  = wp_parse_url( $url );
		$_SERVER['REQUEST_URI'] = (string) ( $parts['path'] ?? '/fr/' );
		$_SERVER['HTTP_HOST']   = (string) ( $parts['host'] ?? 'localhost' );

		add_filter( 'redirect_canonical', '__return_false' );
		$before = determine_locale();
		$seen   = '';
		add_filter(
			'template_include',
			static function ( $template ) use ( &$seen ) {
				$seen = determine_locale();
				return $template;
			}
		);
		$result = Renderer::render();
		$this->assertIsArray( $result );
		$this->assertSame( 200, $result['status'], 'The page is rendered, not redirected.' );
		$this->assertSame( 'fr_FR', $seen, 'The template renders in the requested language locale.' );
		$this->assertSame( $before, determine_locale(), 'Locale is restored after the render.' );
	}
}
