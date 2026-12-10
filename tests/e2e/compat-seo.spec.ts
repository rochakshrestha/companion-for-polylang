import { test, expect } from './fixtures';
import { abs, slugSite, URLS } from './slug-site';
import { wpCli } from './wp-cli';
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

test.describe( 'COMPAT-07 Rank Math', () => {
	test.beforeAll( () => {
		slugSite( 'setup' );
		seoBases( 'bases_off' );
		seoActivate( 'rankmath' );
	} );
	test.afterAll( () => {
		seoDeactivate( 'rankmath' );
		slugSite( 'teardown' );
	} );

	test( 'COMPAT-07 @seo Rank Math canonicals and cached sitemaps carry the translated URLs after the bases are saved', async ( { page, request } ) => {
		// Generate and cache Rank Math's sitemaps with the registered-base URLs first.
		await locs( request, '/sitemap_index.xml' );
		await locs( request, '/product-sitemap.xml' );
		await locs( request, '/product_cat-sitemap.xml' );

		seoBases( 'bases_on' );

		for ( const path of [ URLS.product.fr, URLS.term.fr ] ) {
			await page.goto( path );
			await expect( page.locator( 'link[rel="canonical"]' ), `${ path } canonical` ).toHaveAttribute( 'href', abs( baseURL(), path ) );
			await expect( page.locator( 'link[rel="canonical"]' ) ).toHaveCount( 1 );
		}

		// No cache is cleared by the test: whatever Rank Math serves now is what a visitor gets.
		const products = await locs( request, '/product-sitemap.xml' );
		expect( products ).toContain( abs( baseURL(), URLS.product.fr ) );
		const terms = await locs( request, '/product_cat-sitemap.xml' );
		expect( terms ).toContain( abs( baseURL(), URLS.term.fr ) );
		for ( const url of [ ...products, ...terms ] ) {
			expect( url, 'no registered-base URL for French' ).not.toMatch( /\/fr\/(products|product-category)\// );
		}
	} );
} );

test.describe( 'Isolation: Rank Math with Polylang only', () => {
	test.beforeAll( () => {
		slugSite( 'setup' );
		seoBases( 'bases_off' );
		seoActivate( 'rankmath' );
	} );
	test.afterAll( () => {
		wpCli( 'plugin', 'activate', 'companion-for-polylang' );
		seoDeactivate( 'rankmath' );
		slugSite( 'teardown' );
	} );

	test( 'Rank Math serves its sitemap index with Companion deactivated', async ( { request } ) => {
		wpCli( 'plugin', 'deactivate', 'companion-for-polylang' );
		wpCli( 'option', 'delete', 'rewrite_rules' );
		const results: string[] = [];
		for ( const path of [ '/sitemap_index.xml', '/?sitemap=1', '/wp-sitemap.xml' ] ) {
			const response = await request.get( path, { maxRedirects: 0 } );
			results.push( `${ path }=${ response.status() }` );
		}
		const home = await ( await request.get( '/en/' ) ).text();
		results.push( `rankmath-in-home-html=${ /Rank Math/i.test( home ) }` );
		expect( results.join( ' ' ), 'status of each sitemap URL with Companion off' ).toContain( '/sitemap_index.xml=200' );
	} );
} );
