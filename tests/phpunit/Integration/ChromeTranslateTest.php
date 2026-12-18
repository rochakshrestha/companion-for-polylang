<?php
/**
 * Translating rendered chrome with the dictionary (docs/specs/chrome.md, CHROME-04 and CHROME-06).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Modules\Chrome\Translator;
use CompanionForPolylang\Tests\Fixtures\DupSite;
use WP_UnitTestCase;

/**
 * Applies a dictionary to a rendered HTML fragment: text nodes only, tags and attributes untouched.
 */
class ChromeTranslateTest extends WP_UnitTestCase {

	use DupSite;

	/**
	 * Languages.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_dup_site();
	}

	/**
	 * Restores Polylang.
	 */
	public function tear_down(): void {
		$this->tear_down_dup_site();
		parent::tear_down();
	}

	/**
	 * Golden cases in tests/fixtures/chrome/ (docs/specs/chrome.md, "Fixtures").
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function fixture_cases(): array {
		return array(
			'template-part' => array( 'template-part' ),
		);
	}

	/**
	 * Links in a translation: a site-relative URL is kept, an unsafe one drops the link but keeps its
	 * text, a link without href keeps its text, and the map callback rewrites the URL. An empty
	 * dictionary changes nothing.
	 *
	 * @spec CHROME-06
	 * @group security
	 */
	public function test_links_in_a_translation(): void {
		$this->assertSame( '<p>As is</p>', Translator::apply( '<p>As is</p>', array() ), 'An empty dictionary changes nothing.' );
		$map = static function ( string $url ): string {
			return 'https://example.org/about/' === $url ? 'https://example.org/fr/a-propos/' : $url;
		};

		$out = Translator::apply(
			'<p>Links</p>',
			array( 'Links' => '<a href="/fr/">Relatif</a> <a href="javascript:alert(1)">Mauvais</a> <a>Texte</a> <a href="https://example.org/about/">À propos</a>' ),
			$map
		);

		$this->assertStringContainsString( '<a href="/fr/">Relatif</a>', $out, 'A site-relative URL is kept.' );
		$this->assertStringContainsString( 'Mauvais', $out );
		$this->assertStringNotContainsString( 'javascript:', $out, 'An unsafe URL drops the link.' );
		$this->assertStringContainsString( 'Texte', $out, 'A link without href keeps its text.' );
		$this->assertStringContainsString( '<a href="https://example.org/fr/a-propos/">À propos</a>', $out, 'The link is mapped.' );
	}

	/**
	 * A rendered template part is translated and its markup stays byte-identical.
	 *
	 * @dataProvider fixture_cases
	 * @spec CHROME-04
	 *
	 * @param string $name Fixture case.
	 */
	public function test_fixture( string $name ): void {
		$dir        = dirname( __DIR__, 2 ) . '/fixtures/chrome/';
		$input      = rtrim( (string) file_get_contents( $dir . $name . '.input.html' ), "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a fixture.
		$expected   = rtrim( (string) file_get_contents( $dir . $name . '.expected.html' ), "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a fixture.
		$dictionary = json_decode( (string) file_get_contents( $dir . $name . '.dictionary.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a fixture.
		$this->assertIsArray( $dictionary );

		$this->assertSame( $expected, Translator::apply( $input, $dictionary ) );
	}

	/**
	 * A dictionary key whose value is another key applies once, not twice.
	 *
	 * @spec CHROME-04
	 */
	public function test_a_chain_applies_once(): void {
		$out = Translator::apply(
			'<p>A</p>',
			array(
				'A' => 'B',
				'B' => 'C',
			)
		);
		$this->assertSame( '<p>B</p>', $out );
	}

	/**
	 * Untranslated text nodes stay byte-identical; entities and collapsed whitespace match keys, and
	 * leading/trailing whitespace is kept.
	 *
	 * @spec CHROME-04
	 */
	public function test_text_nodes_match_entities_and_collapsed_whitespace(): void {
		$dictionary = array(
			'Café'     => 'Café FR',
			'Milk tea' => 'Thé au lait',
		);
		$out        = Translator::apply(
			"<p>   </p><p>  Caf&eacute;  </p><p>  Milk\n tea </p><p>No &amp; match</p>",
			$dictionary
		);
		$this->assertStringContainsString( '<p>   </p>', $out, 'A whitespace-only node is untouched.' );
		$this->assertStringContainsString( '<p>  Café FR  </p>', $out, 'The entity-decoded key matches and surrounding whitespace is kept.' );
		$this->assertStringContainsString( '<p>  Thé au lait </p>', $out, 'Collapsed whitespace matches the key.' );
		$this->assertStringContainsString( '<p>No &amp; match</p>', $out, 'No match leaves the node byte-identical, entities included.' );
	}

	/**
	 * A translation holding markup is escaped: only an allowed <a href> survives (CHROME-06).
	 *
	 * @spec CHROME-06
	 * @group security
	 */
	public function test_a_translation_is_escaped_and_keeps_only_safe_links(): void {
		$dictionary = array(
			'Title'    => '<script>alert(1)</script>',
			'Subtitle' => '<a href="https://example.org/fr/" onmouseover="alert(1)">Lien</a>',
			'Quote'    => 'Fish & chips < fresh',
			'Evil'     => '"><img src=x onerror=alert(1)>',
		);

		$out = Translator::apply( '<h2>Title</h2><p>Subtitle</p><p>Quote</p><p>Evil</p>', $dictionary );

		$this->assertStringNotContainsString( '<script', $out );
		$this->assertStringNotContainsString( 'onmouseover', $out );
		$this->assertStringNotContainsString( '<img', $out );
		$this->assertStringContainsString( '&lt;img src=x', $out, 'The payload is escaped text, not markup.' );
		$this->assertStringContainsString( '<a href="https://example.org/fr/">Lien</a>', $out );
		$this->assertStringContainsString( 'Fish &amp; chips &lt; fresh', $out );
		$this->assertStringContainsString( '<h2>', $out, 'The surrounding markup is untouched.' );
	}
}
