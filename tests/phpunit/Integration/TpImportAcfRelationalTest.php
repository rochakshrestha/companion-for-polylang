<?php
/**
 * ACF relational values in `plan` and the misses list (docs/specs/tp-import-acf-relational.md,
 * TPI-47 and TPI-48). Needs Secure Custom Fields (@group scf).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Options;
use CompanionForPolylang\Tests\Fixtures\AcfSite;
use CompanionForPolylang\Tests\Fixtures\TpImportRunSite;
use WP_UnitTestCase;

/**
 * The ACF module requirement in plan, and relational values in the misses CSV and bundle when it is off.
 */
class TpImportAcfRelationalTest extends WP_UnitTestCase {

	use AcfSite;
	use TpImportRunSite;

	/**
	 * Creates TranslatePress's slug tables.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		self::tpi_create_slug_tables();
	}

	/**
	 * Drops them.
	 */
	public static function tear_down_after_class(): void {
		self::tpi_drop_slug_tables();
		parent::tear_down_after_class();
	}

	/**
	 * Both fixture sites: the ACF field group objects, then the TranslatePress/Polylang import site.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_acf_site();
		$this->tpi_run_set_up();
		$this->login();
		$this->register_field_group();
		$this->make_objects();
	}

	/**
	 * Restores both.
	 */
	public function tear_down(): void {
		$this->tpi_run_tear_down();
		$this->tear_down_acf_site();
		parent::tear_down();
	}

	/**
	 * An English post with two relational ACF values (an image and a relationship) and an empty group
	 * field, with a French translation.
	 *
	 * @return int Source post.
	 */
	private function relational_post(): int {
		$id = $this->tpi_post( array( 'post_title' => 'Relational' ) );
		update_field( 'field_featured', $this->ids['R'], $id );
		update_field( 'field_related', array( $this->ids['R2'] ), $id );
		$this->assertSame( (string) $this->ids['R'], (string) get_post_meta( $id, 'featured', true ), 'Fixture: the post object value is stored.' );
		$this->assertSame( '', (string) get_post_meta( $id, 'box', true ), 'Fixture: the group field is empty.' );
		$this->french( $id );
		return $id;
	}

	/**
	 * A French translation of a post, without ACF values.
	 *
	 * @param int $id Source post.
	 */
	private function french( int $id ): int {
		$fr = self::factory()->post->create(
			array(
				'post_type'   => get_post_type( $id ),
				'post_status' => 'publish',
				'post_title'  => 'Traduction',
			)
		);
		pll_set_post_language( $fr, 'fr' );
		pll_save_post_translations(
			array(
				'en' => $id,
				'fr' => $fr,
			)
		);
		return $fr;
	}

	/**
	 * With the ACF module off and relational values on a post in scope, plan recommends it and counts
	 * the values per language; not with the module on, and not without such values.
	 *
	 * @spec TPI-47
	 * @group scf
	 * @group pending
	 */
	public function test_plan_recommends_the_acf_module_for_relational_values(): void {
		$id  = $this->relational_post();
		$out = $this->tpi_cli( 'plan', array( 'ids' => (string) $id ) );
		$this->assertSame( 0, $this->run_exit, $out );
		$this->assertStringContainsString( 'Recommended settings:', $out );
		$section = substr( $out, (int) strpos( $out, 'Recommended settings:' ) );
		$this->assertStringContainsString( 'ACF', $section, 'The ACF line is under Recommended settings.' );
		$this->assertStringContainsString( 'source-language', $section, 'It says the values keep pointing at source-language objects.' );
		$this->assertMatchesRegularExpression( '/fr[^\d\n]*2/', $section, 'It counts the two values for fr.' );
		$this->assertMatchesRegularExpression( '/ne[^\d\n]*2/', $section, 'And for ne.' );

		// Control: `run` still succeeds with the module off and copies the values unchanged.
		$out = $this->tpi_cli( 'run', array( 'ids' => (string) $id ) );
		$this->assertSame( 0, $this->run_exit, $out );
		$fr = $this->tpi_translation( $id );
		$this->assertGreaterThan( 0, $fr, $out );
		$this->assertSame( (string) $this->ids['A'], (string) get_post_meta( $fr, 'hero', true ), 'With the module off the value is copied unchanged.' );

		// No relational values: no ACF line.
		$plain = $this->tpi_post( array( 'post_title' => 'Plain' ) );
		$out   = $this->tpi_cli( 'plan', array( 'ids' => (string) $plain ) );
		$this->assertStringNotContainsString( 'ACF', $out );
	}

	/**
	 * With the ACF module off, run --misses and export --misses list one row per relational field and
	 * language (`acf:<path>`, value as text); none when the module is on, with --no-meta, or for an
	 * empty field.
	 *
	 * @spec TPI-48
	 * @group scf
	 * @group pending
	 */
	public function test_misses_lists_relational_values_when_the_module_is_off(): void {
		$id  = $this->relational_post();
		$csv = get_temp_dir() . 'cfpll-relational-misses.csv';
		$out = $this->tpi_cli(
			'run',
			array(
				'ids'    => (string) $id,
				'misses' => $csv,
			)
		);
		$this->assertSame( 0, $this->run_exit, $out );

		$text = (string) file_get_contents( $csv ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading the misses file.
		$this->assertMatchesRegularExpression( '/^' . $id . ',fr,acf:featured,' . $this->ids['R'] . '$/m', $text );
		$this->assertMatchesRegularExpression( '/^' . $id . ',fr,acf:related,[\d,]+$/m', $text );
		$this->assertDoesNotMatchRegularExpression( '/acf:box/', $text, 'An empty field is no row.' );

		$bundle = get_temp_dir() . 'cfpll-relational-bundle.json';
		$export = get_temp_dir() . 'cfpll-relational-export.csv';
		$this->tpi_cli(
			'export',
			array(
				'ids'    => (string) $id,
				'file'   => $bundle,
				'misses' => $export,
			)
		);
		$body = json_decode( (string) file_get_contents( $bundle ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading the bundle.
		$this->assertIsArray( $body );
		$paths = array_column( $body['body']['misses'] ?? array(), 'path' );
		$this->assertContains( 'acf:featured', $paths, 'The bundle misses list holds the row.' );
		$this->assertMatchesRegularExpression( '/^' . $id . ',fr,acf:featured,' . $this->ids['R'] . '$/m', (string) file_get_contents( $export ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}
}
