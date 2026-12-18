<?php
/**
 * The server-rendered language switcher block and shortcode (docs/specs/chrome.md, CHROME-08).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Options;
use CompanionForPolylang\Plugin;
use CompanionForPolylang\Tests\Fixtures\DupSite;
use WP_UnitTestCase;

/**
 * Boots the module on a French front-end request and renders the block and the shortcode.
 */
class ChromeSwitcherTest extends WP_UnitTestCase {

	use DupSite;

	/**
	 * Language before the test.
	 *
	 * @var mixed
	 */
	private $previous_curlang = null;

	/**
	 * Links before the test.
	 *
	 * @var mixed
	 */
	private $previous_links = null;

	/**
	 * Links model before the test.
	 *
	 * @var mixed
	 */
	private $previous_links_model = null;

	/**
	 * Languages and post types.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_dup_site();
		$this->set_permalink_structure( '/%postname%/' );
		$pll                        = PLL();
		$this->previous_curlang     = $pll->curlang ?? null;
		$this->previous_links       = $pll->links ?? null;
		$this->previous_links_model = $pll->links_model ?? null;
	}

	/**
	 * Restores Polylang and removes the stored options.
	 */
	public function tear_down(): void {
		$pll              = PLL();
		$pll->curlang     = $this->previous_curlang;
		$pll->links       = $this->previous_links;
		$pll->links_model = $this->previous_links_model;
		delete_option( 'cfpll_chrome' );
		delete_option( Options::OPTION_NAME );
		remove_shortcode( 'cfpll_language_switcher' );
		unregister_block_type( 'cfpll/language-switcher' );
		$this->tear_down_dup_site();
		parent::tear_down();
	}

	/**
	 * A published post in both languages and a front-end request for one of them (French by default).
	 *
	 * @param string $language Language slug of the request.
	 */
	private function front_end( string $language = 'fr' ): void {
		$en = $this->make_post(
			'en',
			array(
				'post_title'  => 'Welcome',
				'post_status' => 'publish',
			)
		);
		$fr = $this->make_post(
			'fr',
			array(
				'post_title'  => 'Bienvenue',
				'post_status' => 'publish',
			)
		);
		$this->link(
			array(
				'en' => $en,
				'fr' => $fr,
			)
		);

		$pll              = PLL();
		$pll->links_model = $pll->model->get_links_model();
		if ( method_exists( $pll->links_model, 'init' ) ) {
			$pll->links_model->init();
		}
		$pll->links   = new \PLL_Frontend_Links( $pll );
		$pll->curlang = $pll->model->get_language( $language );
		$this->go_to( (string) get_permalink( 'en' === $language ? $en : $fr ) );
	}

	/**
	 * Stores a dictionary and boots a fresh plugin with the module on.
	 *
	 * @param array<string, array<string, string>> $dictionary Language slug => ( original => translation ).
	 */
	private function boot_chrome( array $dictionary ): Plugin {
		update_option(
			'cfpll_chrome',
			array(
				'updated'   => '2026-12-18T00:00:00Z',
				'languages' => $dictionary,
			)
		);
		update_option( Options::OPTION_NAME, array( 'modules' => array( 'chrome' => true ) ) );
		$plugin = new Plugin();
		$plugin->boot();
		return $plugin;
	}

	/**
	 * Links of a rendered switcher, keyed by their href attribute.
	 *
	 * @param string $html Switcher HTML.
	 * @return array<string, array{attrs: array<string, string>, text: string}>
	 */
	private function links( string $html ): array {
		preg_match_all( '/<a\b([^>]*)>(.*?)<\/a>/is', $html, $matches, PREG_SET_ORDER );
		$out = array();
		foreach ( $matches as $match ) {
			preg_match_all( '/\b([a-zA-Z_:][-a-zA-Z0-9_:.]*)="([^"]*)"/', $match[1], $attrs, PREG_SET_ORDER );
			$map = array();
			foreach ( $attrs as $attr ) {
				$map[ strtolower( $attr[1] ) ] = $attr[2];
			}
			$out[ $map['href'] ?? '' ] = array(
				'attrs' => $map,
				'text'  => $match[2],
			);
		}
		return $out;
	}

	/**
	 * One `<nav class="cfpll-language-switcher">` and no other `<nav>`.
	 *
	 * @param string $html Switcher HTML.
	 */
	private function assert_one_switcher_nav( string $html ): void {
		preg_match_all( '/<nav\b[^>]*>/i', $html, $navs );
		$this->assertCount( 1, $navs[0], 'The switcher prints one nav.' );
		$this->assertMatchesRegularExpression( '/\bclass="[^"]*\bcfpll-language-switcher\b[^"]*"/', $navs[0][0], 'The nav has the switcher class.' );
	}

	/**
	 * The shortcode and the block print the same nav: one link per language from
	 * pll_the_languages( [ 'raw' => true ] ), locales, current item, dictionary label and fallback name.
	 *
	 * @spec CHROME-08
	 * @group pending
	 */
	public function test_shortcode_and_block_render_the_same_switcher_with_dictionary_labels_and_fallback(): void {
		$this->front_end();
		$plugin = $this->boot_chrome( array( 'fr' => array( 'language-switcher:fr' => 'Français choisi' ) ) );
		$this->assertNotNull( $plugin );
		$this->assertArrayHasKey( 'chrome', $plugin->registry()->all() );
		$this->assertContains( 'chrome', $plugin->registry()->booted(), 'Control: the chrome module booted.' );
		$raw = pll_the_languages( array( 'raw' => true ) );
		$this->assertIsArray( $raw );
		$this->assertArrayHasKey( 'en', $raw );
		$this->assertArrayHasKey( 'fr', $raw );

		$shortcode = trim( do_shortcode( '[cfpll_language_switcher]' ) );
		$block     = trim( do_blocks( '<!-- wp:cfpll/language-switcher /-->' ) );

		$this->assertNotSame( '', $shortcode, 'The shortcode renders a switcher.' );
		$this->assertSame( $shortcode, $block, 'The shortcode and the block render the same list.' );

		foreach ( array(
			'shortcode' => $shortcode,
			'block'     => $block,
		) as $kind => $html ) {
			$this->assert_one_switcher_nav( $html );
			$links = $this->links( $html );
			$this->assertCount( 2, $links, $kind . ': one link per language.' );
			foreach ( array( 'en', 'fr' ) as $slug ) {
				$url = (string) $raw[ $slug ]['url'];
				$this->assertArrayHasKey( $url, $links, $kind . ': link for ' . $slug . '.' );
				$link = $links[ $url ];
				$this->assertSame( $url, $link['attrs']['href'] ?? null );
				$this->assertSame( (string) $raw[ $slug ]['locale'], $link['attrs']['hreflang'] ?? null, $kind . ': hreflang is the locale.' );
				$this->assertSame( (string) $raw[ $slug ]['locale'], $link['attrs']['lang'] ?? null, $kind . ': lang is the locale.' );
				if ( 'fr' === $slug ) {
					$this->assertSame( 'Français choisi', $link['text'], $kind . ': dictionary label for the current language.' );
					$this->assertSame( 'true', $link['attrs']['aria-current'] ?? null, $kind . ': current language is marked.' );
				} else {
					$this->assertSame( (string) $raw[ $slug ]['name'], $link['text'], $kind . ': Polylang language name when the dictionary has no label.' );
					$this->assertArrayNotHasKey( 'aria-current', $link['attrs'], $kind . ': other languages are not current.' );
				}
			}
		}
	}

	/**
	 * A dictionary label in the switcher is escaped as text and never becomes markup or an attribute.
	 *
	 * @spec CHROME-06 CHROME-08
	 * @group security
	 * @group pending
	 */
	public function test_switcher_labels_are_escaped(): void {
		$this->front_end();
		$plugin = $this->boot_chrome(
			array(
				'fr' => array(
					'language-switcher:en' => 'Tom & "Jerry" <img src=x onerror=alert(1)>',
					'language-switcher:fr' => '<script>alert(1)</script>',
				),
			)
		);
		$this->assertNotNull( $plugin );
		$this->assertContains( 'chrome', $plugin->registry()->booted(), 'Control: the chrome module booted.' );
		$raw = pll_the_languages( array( 'raw' => true ) );
		$this->assertIsArray( $raw );

		foreach ( array( do_shortcode( '[cfpll_language_switcher]' ), do_blocks( '<!-- wp:cfpll/language-switcher /-->' ) ) as $html ) {
			$html = trim( $html );
			$this->assertNotSame( '', $html, 'Control: the switcher rendered.' );
			$this->assert_one_switcher_nav( $html );
			$links = $this->links( $html );
			$this->assertCount( 2, $links );

			$en = $links[ (string) $raw['en']['url'] ]['text'];
			$fr = $links[ (string) $raw['fr']['url'] ]['text'];
			$this->assertStringContainsString( 'Tom &amp; &quot;Jerry&quot;', $en );
			$this->assertStringContainsString( '&lt;img src=x', $en, 'The payload is escaped text.' );
			$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $fr, 'The payload is escaped text.' );

			$this->assertStringNotContainsString( '<script', $html );
			$this->assertStringNotContainsString( '<img', $html );
			preg_match_all( '/<[^>]+>/', $html, $tags );
			foreach ( $tags[0] as $tag ) {
				$this->assertDoesNotMatchRegularExpression( '/\son[a-z]+\s*=/i', $tag, 'No event handler attribute.' );
			}
		}
	}

	/**
	 * The default language uses the Polylang names and does not read cfpll_chrome; the switcher
	 * renders there too (CHROME-09).
	 *
	 * @spec CHROME-09
	 * @group performance
	 * @group pending
	 */
	public function test_the_switcher_reads_no_dictionary_in_the_default_language(): void {
		$reads = 0;
		add_filter(
			'pre_option_cfpll_chrome',
			static function () use ( &$reads ) {
				++$reads;
				return false;
			}
		);
		$this->front_end( 'en' );
		$plugin = $this->boot_chrome(
			array(
				'fr' => array( 'language-switcher:en' => 'French dictionary label' ),
				'en' => array( 'language-switcher:en' => 'Default dictionary label' ),
			)
		);
		$this->assertContains( 'chrome', $plugin->registry()->booted(), 'Control: the chrome module booted.' );
		$raw = pll_the_languages( array( 'raw' => true ) );
		$this->assertIsArray( $raw );
		$this->assertArrayHasKey( 'en', $raw );
		$this->assertArrayHasKey( 'fr', $raw );

		$reads     = 0;
		$shortcode = trim( do_shortcode( '[cfpll_language_switcher]' ) );
		$block     = trim( do_blocks( '<!-- wp:cfpll/language-switcher /-->' ) );

		$this->assertNotSame( '', $shortcode, 'Control: the switcher rendered in the default language.' );
		$this->assertSame( $shortcode, $block );
		$links = $this->links( $shortcode );
		$this->assertCount( 2, $links );
		$this->assertSame(
			(string) $raw['en']['name'],
			$links[ (string) $raw['en']['url'] ]['text'],
			'The default language uses the Polylang name, not a dictionary label.'
		);
		$this->assertSame( 0, $reads, 'The default language does not read cfpll_chrome.' );
	}
}
