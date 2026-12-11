import { test, expect } from './fixtures';
import { abs, hreflangs, slugSite, URLS } from './slug-site';
import { wpCli } from './wp-cli';
import { companionQueries, headLinks, locs, seoActivate, seoBases, seoBasesOn, seoCacheClears, seoCounter, seoDeactivate, typedCanonical, type APIRequestContext, type Page, type SeoPlugin } from './seo-site';

/**
 * COMPAT part 2 (docs/specs/compat-seo.md): Yoast SEO and Rank Math next to SLUG. The fixture site is
 * SLUG's (tests/e2e/sites/slug-setup.php). Each describe block installs one plugin at the version
 * the spec was written against, fills its caches while SLUG's bases are off, switches the bases on
 * as an owner would, and removes the plugin afterwards. Never both plugins at once.
 */

function baseURL(): string {
	return test.info().project.use.baseURL ?? process.env.WP_BASE_URL ?? 'http://localhost:8888';
}

const PLUGINS: Array< { id: SeoPlugin; name: string } > = [
	{ id: 'yoast', name: 'Yoast SEO' },
	{ id: 'rankmath', name: 'Rank Math' },
];

/** Registered-base URLs, the state before SLUG's bases are saved. */
const OLD = [ '/fr/products/chaise/', '/fr/product-category/chaises/', '/fr/products/' ];

/** Fills the plugin's indexables and sitemap caches with the registered-base URLs. */
async function fill( request: APIRequestContext ): Promise< void > {
	for ( const path of OLD ) {
		expect( ( await request.get( path ) ).status(), path ).toBe( 200 );
	}
	await locs( request, '/sitemap_index.xml' );
	await locs( request, '/product-sitemap.xml' );
	await locs( request, '/product_cat-sitemap.xml' );
}

/** Every product and term sitemap URL. */
async function sitemapLocs( request: APIRequestContext ): Promise< string[] > {
	return [ ...( await locs( request, '/product-sitemap.xml' ) ), ...( await locs( request, '/product_cat-sitemap.xml' ) ) ];
}

for ( const { id, name } of PLUGINS ) {
	test.describe( `COMPAT part 2: ${ name }`, () => {
		test.beforeAll( () => {
			slugSite( 'setup' );
			seoBases( 'bases_off' );
			seoActivate( id );
		} );
		test.afterAll( () => {
			seoDeactivate( id );
			slugSite( 'teardown' );
		} );

		const translatedUrls = async ( { page, request }: { page: Page; request: APIRequestContext } ) => {
			await fill( request );
			typedCanonical( id, 'kursi', 'https://example.org/typed/' );

			seoBases( 'bases_on' );

			for ( const path of [ URLS.product.fr, URLS.term.fr ] ) {
				await page.goto( path );
				await expect( page.locator( 'link[rel="canonical"]' ), `${ path } canonical` ).toHaveAttribute( 'href', abs( baseURL(), path ) );
				await expect( page.locator( 'link[rel="canonical"]' ) ).toHaveCount( 1 );
			}
			await page.goto( URLS.product.ne );
			await expect( page.locator( 'link[rel="canonical"]' ), 'a typed canonical stays as typed' ).toHaveAttribute( 'href', 'https://example.org/typed/' );

			const products = await locs( request, '/product-sitemap.xml' );
			expect( products ).toContain( abs( baseURL(), URLS.product.fr ) );
			expect( products, 'the archive entries of other languages carry their own base' ).toContain( abs( baseURL(), URLS.archive.fr ) );
			const terms = await locs( request, '/product_cat-sitemap.xml' );
			expect( terms ).toContain( abs( baseURL(), URLS.term.fr ) );
			for ( const url of [ ...products, ...terms ] ) {
				expect( url, 'no registered-base URL for French' ).not.toMatch( /\/fr\/(products|product-category)\// );
			}
			typedCanonical( id, 'kursi', null );
		};

		if ( id === 'yoast' ) {
			test( 'COMPAT-06 @seo Yoast SEO canonicals and sitemaps carry the translated URLs after the bases are saved', translatedUrls );
		} else {
			test( 'COMPAT-07 @seo Rank Math canonicals and sitemaps carry the translated URLs after the bases are saved', translatedUrls );
		}

		const compat08 = async ( { page, request }: { page: Page; request: APIRequestContext } ) => {
			seoBasesOn();
			for ( const path of [ URLS.product.fr, URLS.archive.fr, URLS.term.fr ] ) {
				const html = await ( await request.get( path ) ).text();
				const { canonicals, hreflangs: alternates } = headLinks( html );
				expect( canonicals, `${ path }: one canonical` ).toHaveLength( 1 );
				await page.goto( path );
				const set = await hreflangs( page );
				for ( const [ lang, hrefs ] of Object.entries( set ) ) {
					expect( hrefs, `${ path }: one ${ lang } entry, Polylang's set only` ).toHaveLength( 1 );
				}
				expect( alternates.length, `${ path }: as many hreflang links as languages` ).toBe( Object.keys( set ).length );
			}
		};
		if ( id === 'yoast' ) {
			test( `COMPAT-08 @seo ${ name } adds no hreflang and no second canonical of its own`, compat08 );
		} else {
			test( `COMPAT-08 @seo ${ name } adds no hreflang and no second canonical of its own`, compat08 );
		}

		const compat09 = async ( { page, request }: { page: Page; request: APIRequestContext } ) => {
			seoBasesOn();
			await fill( request );
			typedCanonical( id, 'kursi', 'https://example.org/typed/' );

			seoBases( 'bases_off' );

			for ( const path of [ '/fr/products/chaise/', '/fr/product-category/chaises/' ] ) {
				await page.goto( path );
				await expect( page.locator( 'link[rel="canonical"]' ), `${ path } canonical` ).toHaveAttribute( 'href', abs( baseURL(), path ) );
			}
			await page.goto( '/ne/products/kursi/' );
			await expect( page.locator( 'link[rel="canonical"]' ), 'a typed canonical stays as typed' ).toHaveAttribute( 'href', 'https://example.org/typed/' );
			const urls = await sitemapLocs( request );
			expect( urls ).toContain( abs( baseURL(), '/fr/products/chaise/' ) );
			expect( urls.filter( ( url ) => /\/fr\/(produits|categorie-produit)\//.test( url ) ), 'no stale translated URL' ).toEqual( [] );
			typedCanonical( id, 'kursi', null );
		};
		if ( id === 'yoast' ) {
			test( `COMPAT-09 @seo ${ name } lists the registered-base URLs again when the bases are removed`, compat09 );
		} else {
			test( `COMPAT-09 @seo ${ name } lists the registered-base URLs again when the bases are removed`, compat09 );
		}

		const compat10 = async ( { request }: { request: APIRequestContext } ) => {
			const snapshot = async (): Promise< string > => {
				const pages = [];
				for ( const path of OLD ) {
					pages.push( headLinks( await ( await request.get( path ) ).text() ).canonicals.join( ' ' ) );
				}
				return JSON.stringify( [ pages, await sitemapLocs( request ) ] );
			};

			wpCli( 'plugin', 'deactivate', 'companion-for-polylang' );
			let without: string;
			try {
				without = await snapshot();
			} finally {
				wpCli( 'plugin', 'activate', 'companion-for-polylang' );
			}

			slugSite( 'module', '0' );
			expect( await snapshot(), 'SLUG off: the same output as without the plugin' ).toBe( without );
			slugSite( 'module', '1' );
		};
		if ( id === 'yoast' ) {
			test( `COMPAT-10 @coexistence ${ name } output is identical to a site without Companion while SLUG is off`, compat10 );
		} else {
			test( `COMPAT-10 @coexistence ${ name } output is identical to a site without Companion while SLUG is off`, compat10 );
		}

		const compat11 = async ( { request }: { request: APIRequestContext } ) => {
			seoBasesOn();
			seoCounter( 'counter_on' );
			try {
				for ( const path of [ URLS.product.fr, URLS.archive.fr, URLS.term.fr, '/product-sitemap.xml' ] ) {
					expect( await companionQueries( request, path ), `${ path }: queries from Companion code` ).toBe( 0 );
				}
			} finally {
				seoCounter( 'counter_off' );
			}
		};
		if ( id === 'yoast' ) {
			test( `COMPAT-11 @performance ${ name } costs no database query of Companion code on front-end requests`, compat11 );
		} else {
			test( `COMPAT-11 @performance ${ name } costs no database query of Companion code on front-end requests`, compat11 );
		}

		if ( id === 'rankmath' ) {
			test( 'COMPAT-11 @performance Rank Math clears its sitemap cache once per change of the bases and not on a save that changes nothing', async () => {
				seoBases( 'bases_off' );
				const clears = seoCacheClears();
				// Control: a changed save does clear the cache, so the zero below means something.
				expect( clears.changed, 'a changed save clears the cache' ).toBe( 1 );
				expect( clears.unchanged, 'a save with the same bases clears nothing' ).toBe( 0 );
				expect( clears.removed, 'removing the bases clears the cache' ).toBe( 1 );
			} );
		}
	} );
}
