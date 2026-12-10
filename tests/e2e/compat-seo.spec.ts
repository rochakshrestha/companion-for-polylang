import { test, expect } from './fixtures';
import { abs, slugSite, URLS } from './slug-site';
import { locs, seoActivate, seoBases, seoDeactivate } from './seo-site';

/**
 * COMPAT part 2 (docs/specs/compat-seo.md): Yoast SEO and Rank Math next to SLUG. The fixture site is
 * SLUG's (tests/e2e/sites/slug-setup.php). The plugin is activated for the test, its caches are
 * filled while SLUG's bases are off, and the bases are then switched on, as an owner would.
 */

function baseURL(): string {
	return test.info().project.use.baseURL ?? process.env.WP_BASE_URL ?? 'http://localhost:8888';
}

test.describe( 'COMPAT-06 Yoast SEO', () => {
	test.beforeAll( () => {
		slugSite( 'setup' );
		seoBases( 'bases_off' );
		seoActivate( 'yoast' );
	} );
	test.afterAll( () => {
		seoDeactivate( 'yoast' );
		slugSite( 'teardown' );
	} );

	test( 'COMPAT-06 @seo Yoast canonicals and sitemaps carry the translated URLs after the bases are saved', async ( { page, request } ) => {
		// Fill Yoast's indexables and sitemaps with the registered-base URLs first.
		for ( const path of [ '/fr/products/chaise/', '/fr/product-category/chaises/', '/fr/products/' ] ) {
			expect( ( await request.get( path ) ).status(), path ).toBe( 200 );
		}
		await locs( request, '/sitemap_index.xml' );
		await locs( request, '/product-sitemap.xml' );

		seoBases( 'bases_on' );

		for ( const [ path, kind ] of [
			[ URLS.product.fr, 'product' ],
			[ URLS.term.fr, 'term' ],
		] ) {
			await page.goto( path );
			await expect( page.locator( 'link[rel="canonical"]' ), `${ kind } canonical` ).toHaveAttribute( 'href', abs( baseURL(), path ) );
			await expect( page.locator( 'link[rel="canonical"]' ) ).toHaveCount( 1 );
		}

		const products = await locs( request, '/product-sitemap.xml' );
		expect( products ).toContain( abs( baseURL(), URLS.product.fr ) );
		expect( products, 'archive entry of French' ).toContain( abs( baseURL(), URLS.archive.fr ) );
		const terms = await locs( request, '/product_cat-sitemap.xml' );
		expect( terms ).toContain( abs( baseURL(), URLS.term.fr ) );
		for ( const url of [ ...products, ...terms ] ) {
			expect( url, 'no registered-base URL for French' ).not.toMatch( /\/fr\/(products|product-category)\// );
		}
	} );
} );
