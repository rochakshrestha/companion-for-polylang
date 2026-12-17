<?php
/**
 * Front-end SEO behavior of imported posts: the posts page (issue 179) and source values kept by the
 * import (issue 178).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Modules\Tpi\Runtime;
use CompanionForPolylang\Modules\Tpi\Writer;
use CompanionForPolylang\Plugin;
use CompanionForPolylang\Tests\Fixtures\TpImportRunSite;
use WP_UnitTestCase;

/**
 * TPI-10 literal SEO output.
 */
class TpiRuntimeSeoTest extends WP_UnitTestCase {

	use TpImportRunSite;

	/**
	 * Builds the fixture.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->tpi_run_set_up();
	}

	/**
	 * Restores Polylang.
	 */
	public function tear_down(): void {
		delete_option( 'page_for_posts' );
		$this->tpi_run_tear_down();
		parent::tear_down();
	}

	/**
	 * The posts page uses its imported SEO title, not the posts loop title.
	 *
	 * @spec TPI-10
	 */
	public function test_the_posts_page_prints_its_imported_seo_title(): void {
		$page = $this->tpi_post(
			array(
				'post_type'  => 'page',
				'post_name'  => 'journal',
				'post_title' => 'Journal',
			)
		);
		update_post_meta( $page, Writer::RUN_META, '1' );
		update_post_meta( $page, 'rank_math_title', 'Journal – My Shop' );
		update_option( 'page_for_posts', $page );
		$this->go_to( (string) get_permalink( $page ) );
		$this->assertTrue( is_home(), 'Fixture: the posts page is the home query.' );

		$runtime = new Runtime( ( new Plugin() )->adapter() );

		$this->assertSame( 'Journal – My Shop', $runtime->document_title( 'Journal' ) );
	}

	/**
	 * A value equal to the source post's value is left to the SEO plugin, not printed literally.
	 *
	 * @spec TPI-10
	 */
	public function test_a_seo_value_kept_from_the_source_is_not_printed_literally(): void {
		$source = $this->tpi_post(
			array(
				'post_type'  => 'page',
				'post_name'  => 'about-us',
				'post_title' => 'About us',
			)
		);
		$fr     = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'a-propos',
				'post_title'  => 'À propos',
				'post_status' => 'publish',
			)
		);
		pll_set_post_language( $fr, 'fr' );
		pll_save_post_translations(
			array(
				'en' => $source,
				'fr' => $fr,
			)
		);
		update_post_meta( $fr, Writer::RUN_META, '1' );
		update_post_meta( $source, 'rank_math_title', 'Capitals From The Source' );
		update_post_meta( $fr, 'rank_math_title', 'Capitals From The Source' );
		$this->go_to( (string) get_permalink( $fr ) );
		$this->assertTrue( is_singular(), 'Fixture: the French page is singular.' );

		$runtime = new Runtime( ( new Plugin() )->adapter() );

		$this->assertSame( 'Fallback', $runtime->title( 'Fallback' ), 'The source value is not forced literally.' );
		update_post_meta( $fr, 'rank_math_title', 'Titre français' );
		$this->assertSame( 'Titre français', $runtime->title( 'Fallback' ), 'Control: a translated value is printed.' );
	}
}
