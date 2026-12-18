<?php
/**
 * The chrome dictionary and its WP-CLI operations (docs/specs/chrome.md, CHROME-01 and CHROME-02).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Modules\Chrome\Strings;
use CompanionForPolylang\Tests\Fixtures\DupSite;
use WP_UnitTestCase;

/**
 * Imports exported `<locale>.php` files into the `cfpll_chrome` option and reads them back.
 */
class ChromeStringsTest extends WP_UnitTestCase {

	use DupSite;

	/**
	 * Languages.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_dup_site();
	}

	/**
	 * Removes the option.
	 */
	public function tear_down(): void {
		delete_option( 'cfpll_chrome' );
		$this->tear_down_dup_site();
		parent::tear_down();
	}

	/**
	 * A directory of exported files, named `<locale>.php`, each returning its content (a string is
	 * written as PHP as it is).
	 *
	 * @param array<string, mixed> $files File name without extension => returned value, or PHP source.
	 */
	private function export_dir( array $files ): string {
		$dir = get_temp_dir() . 'cfpll-chrome-' . substr( md5( (string) wp_rand() ), 0, 8 );
		mkdir( $dir, 0777, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- a test fixture.
		foreach ( $files as $name => $content ) {
			$php = is_string( $content ) ? $content : '<?php return ' . var_export( $content, true ) . ';'; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- a test fixture.
			file_put_contents( $dir . '/' . $name . '.php', $php ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test fixture.
		}
		return $dir;
	}

	/**
	 * A file is used only for a known language locale, every file is validated before anything is
	 * written, and an unknown locale is ignored and listed.
	 *
	 * @spec CHROME-01
	 * @group security
	 * @group pending
	 */
	public function test_import_validates_every_file_before_writing(): void {
		$dir    = $this->export_dir(
			array(
				'fr_FR' => array(
					'The Journal' => 'Le Journal',
					'About us'    => 'À propos',
				),
				'de_DE' => array( 'Hallo' => 'Bonjour' ),
			)
		);
		$result = Strings::import( $dir );

		$this->assertSame( array(), $result['errors'] );
		$this->assertSame( array( 'fr' => 2 ), $result['imported'], 'Control: one count per imported language.' );
		$this->assertSame( array( 'de_DE.php' ), $result['ignored'], 'A file for no known language is ignored and listed.' );
		$stored = get_option( 'cfpll_chrome' );
		$this->assertSame(
			array(
				'The Journal' => 'Le Journal',
				'About us'    => 'À propos',
			),
			$stored['languages']['fr']
		);

		$before = get_option( 'cfpll_chrome' );
		foreach ( array(
			'not an array'   => '<?php return "not an array";',
			'a non-string'   => array( 'Key' => 1 ),
			'a syntax error' => '<?php return array( "Key" => ',
		) as $label => $content ) {
			$result = Strings::import( $this->export_dir( array( 'fr_FR' => $content ) ) );
			$this->assertNotEmpty( $result['errors'], $label . ': an error is reported.' );
			$this->assertStringContainsString( 'fr_FR.php', implode( "\n", $result['errors'] ), $label . ': the failing file is named.' );
			$this->assertSame( $before, get_option( 'cfpll_chrome' ), $label . ': nothing is written.' );
		}
	}

	/**
	 * Replace, merge and one language; status; audit of what a language misses; clear one or all.
	 *
	 * @spec CHROME-02
	 * @group pending
	 */
	public function test_import_merge_status_audit_and_clear(): void {
		if ( ! PLL()->model->get_language( 'ne' ) ) {
			$added = PLL()->model->add_language(
				array(
					'name'       => 'नेपाली',
					'slug'       => 'ne',
					'locale'     => 'ne_NP',
					'rtl'        => 0,
					'term_group' => 2,
					'flag'       => 'np',
				)
			);
			$this->assertNotInstanceOf( \WP_Error::class, $added, 'Fixture: ne is created.' );
			PLL()->model->clean_languages_cache();
		}
		$dir = $this->export_dir(
			array(
				'fr_FR' => array( 'The Journal' => 'Le Journal' ),
				'ne_NP' => array(
					'The Journal' => 'पत्रिका',
					'Search'      => 'खोज्नुहोस्',
				),
			)
		);

		// Replace both languages.
		$result = Strings::import( $dir );
		$this->assertSame( array(), $result['errors'] );
		$this->assertSame(
			array(
				'fr' => 1,
				'ne' => 2,
			),
			$result['imported']
		);
		$stored = get_option( 'cfpll_chrome' );
		$this->assertSame( array( 'The Journal' => 'Le Journal' ), $stored['languages']['fr'] );
		$this->assertSame(
			array(
				'The Journal' => 'पत्रिका',
				'Search'      => 'खोज्नुहोस्',
			),
			$stored['languages']['ne']
		);
		$this->assertArrayNotHasKey( 'en', $stored['languages'], 'No entry for a language without a file.' );

		// Merge one language: existing keys stay, file keys win.
		$merged = Strings::import( $this->export_dir( array( 'fr_FR' => array( 'About us' => 'À propos' ) ) ), 'fr', true );
		$this->assertSame( array( 'fr' => 1 ), $merged['imported'] );
		$stored = get_option( 'cfpll_chrome' );
		$this->assertSame(
			array(
				'The Journal' => 'Le Journal',
				'About us'    => 'À propos',
			),
			$stored['languages']['fr']
		);
		$this->assertSame(
			array(
				'The Journal' => 'पत्रिका',
				'Search'      => 'खोज्नुहोस्',
			),
			$stored['languages']['ne'],
			'The other language is unchanged.'
		);

		// Status: string count per language.
		$status = Strings::status();
		$this->assertSame( 2, $status['fr']['strings'] );
		$this->assertSame( 2, $status['ne']['strings'] );
		$this->assertNotSame( '', $status['fr']['updated'] );

		// Audit: originals another language has and fr misses, in no particular order.
		$missing = Strings::audit( 'fr' );
		$this->assertContains( 'Search', $missing );
		$this->assertNotContains( 'The Journal', $missing, 'An original fr has is not missing.' );
		$all = Strings::audit();
		$this->assertSame( $missing, $all['fr'] ?? array() );
		$this->assertContains( 'About us', $all['ne'] ?? array(), 'ne misses what only fr has.' );

		// Clear one, then all.
		$this->assertSame( 2, Strings::clear( 'fr' ) );
		$stored = get_option( 'cfpll_chrome' );
		$this->assertArrayNotHasKey( 'fr', $stored['languages'] );
		$this->assertArrayHasKey( 'ne', $stored['languages'] );
		$this->assertSame( 2, Strings::clear() );
		$this->assertFalse( get_option( 'cfpll_chrome' ), 'The option is deleted when no language remains.' );
	}
}
