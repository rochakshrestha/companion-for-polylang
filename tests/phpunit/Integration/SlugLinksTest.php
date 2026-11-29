<?php
/**
 * Tests the links SLUG builds: permalinks, term links and archive links (docs/specs/slug.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Options;
use CompanionForPolylang\Tests\Fixtures\SlugSite;
use WP_UnitTestCase;

/**
 * Links in the language of their object, with that language's base.
 */
class SlugLinksTest extends WP_UnitTestCase {

	use SlugSite;

	/**
	 * Tear down only; each test builds the fixture with the URL options it needs.
	 */
	public function tear_down(): void {
		$this->slug_tear_down();
		parent::tear_down();
	}

	/**
	 * @spec SLUG-01
	 * @group seo
	 * @group pending
	 */
	public function test_permalinks_use_the_base_of_the_post_language(): void {
		$this->slug_set_up();
		$this->slug_boot();

		$this->assertSame( home_url( '/fr/produits/chaise/' ), get_permalink( $this->slug_ids['chaise'] ) );
		$this->assertSame( home_url( '/en/products/chair/' ), get_permalink( $this->slug_ids['chair'] ) );
		$this->assertSame( home_url( '/ne/products/kursi/' ), get_permalink( $this->slug_ids['kursi'] ), 'ne has no base: registered base' );
	}

	/**
	 * @spec SLUG-01
	 * @group seo
	 * @group pending
	 */
	public function test_term_links_use_the_base_of_the_term_language(): void {
		$this->slug_set_up();
		$this->slug_boot();

		$this->assertSame( home_url( '/fr/categorie-produit/chaises/' ), get_term_link( $this->slug_ids['chaises'], 'product_cat' ) );
		$this->assertSame( home_url( '/en/product-category/chairs/' ), get_term_link( $this->slug_ids['chairs'], 'product_cat' ) );
		$this->assertSame( home_url( '/ne/product-category/kursiharu/' ), get_term_link( $this->slug_ids['kursiharu'], 'product_cat' ), 'ne has no base: registered base' );
	}

	/**
	 * @spec SLUG-01
	 * @group seo
	 * @group pending
	 */
	public function test_post_type_archive_link_uses_the_base_of_the_current_language(): void {
		$this->slug_set_up();
		$this->slug_set_current_language( 'fr' );
		$this->assertSame( home_url( '/fr/products/' ), get_post_type_archive_link( 'product' ), 'fixture: Polylang archive link in French before SLUG boots' );
		$this->slug_boot();

		$this->slug_set_current_language( 'fr' );
		$this->assertSame( home_url( '/fr/produits/' ), get_post_type_archive_link( 'product' ) );
		$this->slug_set_current_language( 'en' );
		$this->assertSame( home_url( '/en/products/' ), get_post_type_archive_link( 'product' ) );
		$this->slug_set_current_language( 'ne' );
		$this->assertSame( home_url( '/ne/products/' ), get_post_type_archive_link( 'product' ) );
	}

	/**
	 * @spec SLUG-10
	 * @group pending
	 */
	public function test_with_hide_default_the_default_language_keeps_no_prefix_and_its_own_base(): void {
		$this->slug_set_up( true );
		update_option(
			Options::OPTION_NAME,
			array(
				'modules' => array( 'slug' => true ),
				'slug'    => array(
					'bases'     => array(
						'post_type:product'    => array(
							'en' => 'items',
							'fr' => 'produits',
						),
						'taxonomy:product_cat' => array(
							'en' => 'item-category',
							'fr' => 'categorie-produit',
						),
					),
					'x_default' => 'polylang',
				),
			)
		);
		$this->slug_boot();

		$this->assertSame( home_url( '/items/chair/' ), get_permalink( $this->slug_ids['chair'] ) );
		$this->assertSame( home_url( '/item-category/chairs/' ), get_term_link( $this->slug_ids['chairs'], 'product_cat' ) );
		$this->assertSame( home_url( '/fr/produits/chaise/' ), get_permalink( $this->slug_ids['chaise'] ) );
		$this->slug_set_current_language( 'en' );
		$this->assertSame( home_url( '/items/' ), get_post_type_archive_link( 'product' ) );
	}

	/**
	 * @spec SLUG-10
	 * @group pending
	 */
	public function test_with_hide_default_and_no_default_base_the_registered_base_has_no_prefix(): void {
		$this->slug_set_up( true );
		$this->slug_boot();

		$this->assertSame( home_url( '/products/chair/' ), get_permalink( $this->slug_ids['chair'] ) );
		$this->assertSame( home_url( '/fr/produits/chaise/' ), get_permalink( $this->slug_ids['chaise'] ) );
		$this->assertSame( home_url( '/fr/categorie-produit/chaises/' ), get_term_link( $this->slug_ids['chaises'], 'product_cat' ) );
	}
}
