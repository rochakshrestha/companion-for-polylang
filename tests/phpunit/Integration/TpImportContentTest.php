<?php
/**
 * Tests how stored content is translated text node by text node (docs/specs/tp-import.md, TPI-05 and
 * TPI-06), through the extraction the TranslatePress context runs, with TpImportFakes' trp_translate().
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Modules\Tpi\Child;
use CompanionForPolylang\Tests\Fixtures\TpImportFakes;
use WP_UnitTestCase;

/**
 * Extraction of posts and terms.
 */
class TpImportContentTest extends WP_UnitTestCase {

	/**
	 * Clears the fakes.
	 */
	public function set_up(): void {
		parent::set_up();
		TpImportFakes::reset();
		// An editor with unfiltered_html, as the site's own content was written: kses would rewrite the fixtures' markup.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Clears the fakes.
	 */
	public function tear_down(): void {
		TpImportFakes::reset();
		parent::tear_down();
	}

	/**
	 * The fixtures of the spec's Fixtures table.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function fixtures(): array {
		$out = array();
		foreach ( array( 'paragraphs', 'texturized', 'blocks', 'inline-markup', 'untranslated', 'nbsp-trailing', 'classic', 'multibyte', 'typographic-quotes' ) as $name ) {
			$out[ $name ] = array( $name );
		}
		return $out;
	}

	/**
	 * Every text node with a translation of status 1, 2 or 3 is translated; untranslated nodes stay
	 * English; block comments, attributes and markup are byte-identical.
	 *
	 * @dataProvider fixtures
	 * @spec TPI-05
	 * @group pending
	 *
	 * @param string $name Fixture.
	 */
	public function test_fixture_text_nodes_translated_markup_byte_identical( string $name ): void {
		$dir        = dirname( __DIR__, 2 ) . '/fixtures/tp-import/';
		$input      = (string) file_get_contents( $dir . $name . '.input.html' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$expected   = (string) file_get_contents( $dir . $name . '.expected.html' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$dictionary = json_decode( (string) file_get_contents( $dir . $name . '.dictionary.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		TpImportFakes::dict( 'fr_FR', (array) $dictionary );
		$post = self::factory()->post->create(
			array(
				'post_title'   => 'Fixture',
				'post_content' => $input,
			)
		);

		$result = ( new Child() )->extract(
			array(
				'locales' => array( 'fr_FR' => 'fr' ),
				'posts'   => array( $post ),
				'meta'    => false,
			)
		);

		$this->assertSame( $expected, $result['posts'][ (string) $post ]['fr_FR']['post_content']['value'] );
	}

	/**
	 * A title with a straight apostrophe matches the dictionary key TranslatePress stored from the
	 * rendered (curly) title, and a translation with typographic quotes is stored unchanged. Term
	 * names are translated as text.
	 *
	 * @spec TPI-06
	 * @group pending
	 */
	public function test_a_straight_apostrophe_title_matches_the_rendered_key(): void {
		TpImportFakes::dict(
			'fr_FR',
			array(
				array(
					'original'   => 'We&#8217;re knitters',
					'translated' => 'Nous sommes tricoteurs',
				),
				array(
					'original'   => 'Wool',
					'translated' => 'Laine',
				),
			)
		);
		TpImportFakes::dict(
			'de_DE',
			array(
				array(
					'original'   => 'We&#8217;re knitters',
					'translated' => '„Wir stricken“',
				),
			)
		);
		$post = self::factory()->post->create( array( 'post_title' => "We're knitters" ) );
		$term = self::factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'Wool',
			)
		);

		$result = ( new Child() )->extract(
			array(
				'locales' => array(
					'fr_FR' => 'fr',
					'de_DE' => 'de',
				),
				'posts'   => array( $post ),
				'terms'   => array( $term ),
				'meta'    => false,
			)
		);

		$this->assertSame( 'Nous sommes tricoteurs', $result['posts'][ (string) $post ]['fr_FR']['post_title']['value'] );
		$this->assertSame( '„Wir stricken“', $result['posts'][ (string) $post ]['de_DE']['post_title']['value'] );
		$this->assertSame( 'Laine', $result['terms'][ (string) $term ]['fr_FR']['value'] );
	}
}
