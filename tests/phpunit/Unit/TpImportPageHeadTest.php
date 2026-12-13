<?php
/**
 * Tests what `verify` reads from each rendered page (docs/specs/tp-import.md, TPI-20).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Unit;

use CompanionForPolylang\Modules\Tpi\Renderer;
use WP_UnitTestCase;

/**
 * The fields `verify` compares, as a visitor's browser reads them.
 */
class TpImportPageHeadTest extends WP_UnitTestCase {

	/**
	 * `verify` compares the page language, `<title>`, meta description, first `<h1>`, canonical link and
	 * hreflang set, read as printed: entities decoded, whitespace (non-breaking too) collapsed, the first description and
	 * canonical only.
	 *
	 * @spec TPI-20
	 * @group seo
	 * @group pending
	 */
	public function test_verify_reads_the_printed_head_fields(): void {
		$html = <<<'HTML'
<!DOCTYPE html>
<html lang="fr-FR" class="no-js">
<head>
<title>Notre histoire &raquo;
  Boutique</title>
<meta name="description" content="Droits de 5&nbsp;% et TVA">
<meta name="description" content="A second one">
<meta property="og:title" content='Notre histoire » Boutique'>
<meta property="og:description" content="Depuis 1999">
<link rel="canonical" href="http://example.org/fr/notre-histoire/?a=1&amp;b=2">
<link rel="canonical" href="http://example.org/other/">
<link rel="alternate" hreflang="FR" href="http://example.org/fr/notre-histoire/">
<link rel="alternate" hreflang="en" href="http://example.org/our-story/">
<link rel="icon" href="http://example.org/icon.png">
</head>
<body><h1 class="wp-block-post-title">Notre <em>histoire</em></h1><h1>Second</h1></body>
</html>
HTML;

		$head = Renderer::head( $html );

		$this->assertSame( 'fr-FR', $head['lang'] );
		$this->assertSame( 'Notre histoire » Boutique', $head['title'] );
		$this->assertSame( 'Droits de 5 % et TVA', $head['description'] );
		$this->assertSame( 'Notre histoire', $head['h1'] );
		$this->assertSame( 'http://example.org/fr/notre-histoire/?a=1&b=2', $head['canonical'] );
		$this->assertSame(
			array(
				'en' => 'http://example.org/our-story/',
				'fr' => 'http://example.org/fr/notre-histoire/',
			),
			$head['hreflang']
		);
		$this->assertSame( 'Notre histoire » Boutique', $head['og_title'] );
		$this->assertSame( 'Depuis 1999', $head['og_description'] );
	}

	/**
	 * A page without these fields gives empty values, never another page's.
	 *
	 * @spec TPI-20
	 * @group seo
	 * @group pending
	 */
	public function test_a_page_without_head_fields_reads_empty(): void {
		$head = Renderer::head( '<html><body><p>Nothing</p></body></html>' );

		$this->assertSame( '', $head['title'] );
		$this->assertSame( '', $head['canonical'] );
		$this->assertSame( array(), $head['hreflang'] );
		$this->assertArrayHasKey( 'og_description', $head, 'Control: the fields are read' );
	}
}
