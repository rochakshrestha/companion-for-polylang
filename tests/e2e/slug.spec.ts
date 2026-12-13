import { test, expect } from './fixtures';
import { PERMALINKS, SHARED, SHARED_POSTS, URLS, abs, hreflangs, sitemapUrls, slugSite, switcherLinks, type APIRequestContext, type Page, type PageKind, type SharedKind } from './slug-site';

/**
 * SLUG (docs/specs/slug.md) on the development site: languages en (default), fr and ne,
 * directory mode, hide_default off, `product` / `product_cat` with French bases `produits` and
 * `categorie-produit`. tests/e2e/sites/slug-setup.php builds the site and restores it afterwards.
 */

const KINDS: PageKind[] = [ 'product', 'archive', 'term' ];

function baseURL(): string {
	return test.info().project.use.baseURL ?? process.env.WP_BASE_URL ?? 'http://localhost:8888';
}

test.describe( 'SLUG fixture site', () => {
	// Plumbing, no criterion: proves the setup script works before the module exists. The module is
	// switched off, so Polylang's own URLs answer, before and after SLUG ships (SLUG-11).
	test( 'builds, serves Polylang URLs with the module off, and restores the site', async ( { page, request } ) => {
		slugSite( 'setup' );
		try {
			slugSite( 'module', '0' );
			const response = await request.get( '/fr/products/chaise/', { maxRedirects: 0 } );
			expect( response.status() ).toBe( 200 );

			await page.goto( '/fr/products/chaise/' );
			await expect( page.locator( 'html' ) ).toHaveAttribute( 'lang', /^fr/ );
			expect( ( await hreflangs( page ) ).en ).toEqual( [ abs( baseURL(), '/en/products/chair/' ) ] );
			expect( await switcherLinks( page ) ).toContain( abs( baseURL(), '/ne/products/kursi/' ) );
		} finally {
			slugSite( 'teardown' );
		}
		expect( ( await request.get( '/fr/products/chaise/', { maxRedirects: 0 } ) ).status() ).toBe( 404 );
	} );
} );

test.describe( 'SLUG translated base slugs', () => {
	test.beforeAll( () => slugSite( 'setup' ) );
	test.afterAll( () => slugSite( 'teardown' ) );

	test( 'SLUG-02 @seo translated URLs answer 200, registered-base URLs 301, a base of another language 404', async ( { request } ) => {
		for ( const [ path, text ] of [
			[ URLS.product.fr, 'Chaise' ],
			[ URLS.archive.fr, 'Chaise' ],
			[ URLS.term.fr, 'Chaise' ],
		] ) {
			const response = await request.get( path, { maxRedirects: 0 } );
			expect( response.status(), path ).toBe( 200 );
			const html = await response.text();
			expect( html, `${ path } is French` ).toMatch( /<html[^>]*\slang="fr/ );
			expect( html, `${ path } shows the French product` ).toContain( text );
		}

		for ( const [ from, to ] of [
			[ '/fr/products/chaise/', URLS.product.fr ],
			[ '/fr/products/', URLS.archive.fr ],
			[ '/fr/product-category/chaises/', URLS.term.fr ],
		] ) {
			const response = await request.get( from, { maxRedirects: 0 } );
			expect( response.status(), from ).toBe( 301 );
			expect( abs( baseURL(), response.headers().location ?? '' ), from ).toBe( abs( baseURL(), to ) );
		}

		for ( const path of [ '/en/produits/chair/', '/en/categorie-produit/chairs/', '/ne/produits/kursi/' ] ) {
			expect( ( await request.get( path, { maxRedirects: 0 } ) ).status(), path ).toBe( 404 );
		}
	} );

	test( 'SLUG-03 @seo switcher and hreflang link every language to its translated URL, reciprocal, one set', async ( { page } ) => {
		for ( const kind of KINDS ) {
			const expected = Object.fromEntries( Object.entries( URLS[ kind ] ).map( ( [ lang, path ] ) => [ lang, abs( baseURL(), path ) ] ) );

			for ( const path of Object.values( URLS[ kind ] ) ) {
				await page.goto( path );
				const set = await hreflangs( page );
				for ( const [ lang, hrefs ] of Object.entries( set ) ) {
					expect( hrefs, `${ path }: one ${ lang } entry, one set` ).toHaveLength( 1 );
					expect( hrefs[ 0 ], `${ path }: ${ lang } is absolute` ).toMatch( /^https?:\/\// );
				}
				// Reciprocal: every translation of the page lists the same URLs.
				for ( const lang of [ 'en', 'fr', 'ne' ] ) {
					expect( set[ lang ], `${ path }: hreflang ${ lang }` ).toEqual( [ expected[ lang ] ] );
				}
				const switcher = await switcherLinks( page );
				for ( const url of Object.values( expected ) ) {
					expect( switcher, `${ path }: switcher` ).toContain( url );
				}
			}
		}
	} );

	test( 'SLUG-04 @seo canonical is the translated URL and translated URLs are never redirected', async ( { page, request } ) => {
		for ( const path of Object.values( URLS.product ) ) {
			await page.goto( path );
			await expect( page.locator( 'link[rel="canonical"]' ) ).toHaveAttribute( 'href', abs( baseURL(), path ) );
		}
		for ( const kind of KINDS ) {
			for ( const path of Object.values( URLS[ kind ] ) ) {
				expect( ( await request.get( path, { maxRedirects: 0 } ) ).status(), `${ path } is not redirected` ).toBe( 200 );
				const response = await page.goto( path );
				expect( response?.status(), path ).toBe( 200 );
				expect( page.url(), `${ path } ends where it started` ).toBe( abs( baseURL(), path ) );
			}
		}
	} );

	test( 'SLUG-05 @seo core sitemaps list translated URLs only and are valid XML', async ( { page, request } ) => {
		const urls = await sitemapUrls( request, page );

		expect( urls ).toContain( abs( baseURL(), URLS.product.fr ) );
		expect( urls ).toContain( abs( baseURL(), URLS.term.fr ) );
		expect( urls ).toContain( abs( baseURL(), URLS.product.en ) );
		const untranslated = urls.filter( ( url ) => /\/fr\/(products|product-category)\//.test( url ) );
		expect( untranslated, 'no French URL with the registered base' ).toEqual( [] );
	} );

	test( 'SLUG-06 @seo x-default follows the setting and the module prints no hreflang of its own', async ( { page } ) => {
		const front = '/en/';
		const xDefault = async ( path: string ): Promise< string[] > => {
			await page.goto( path );
			const set = await hreflangs( page );
			for ( const [ lang, hrefs ] of Object.entries( set ) ) {
				expect( hrefs, `${ path }: one ${ lang } entry (Polylang's set only)` ).toHaveLength( 1 );
			}
			return set[ 'x-default' ] ?? [];
		};

		try {
			slugSite( 'x_default', 'polylang' );
			// Polylang's own rule (docs/polylang-api.md): front page only, the site root.
			expect( await xDefault( front ) ).toEqual( [ abs( baseURL(), '/' ) ] );
			expect( await xDefault( URLS.product.fr ) ).toEqual( [] );

			slugSite( 'x_default', 'default_language' );
			expect( await xDefault( URLS.product.fr ) ).toEqual( [ abs( baseURL(), URLS.product.en ) ] );
			expect( await xDefault( URLS.term.fr ) ).toEqual( [ abs( baseURL(), URLS.term.en ) ] );
			expect( await xDefault( front ), 'front page: the default-language URL of its set' ).toEqual( ( await hreflangs( page ) ).en );

			slugSite( 'x_default', 'off' );
			expect( await xDefault( front ) ).toEqual( [] );
			expect( await xDefault( URLS.product.fr ) ).toEqual( [] );
		} finally {
			slugSite( 'x_default', 'polylang' );
		}
	} );

	test( 'SLUG-10 with hide_default the default language has no prefix and the 200/301/404 rules hold', async ( { page, request } ) => {
		try {
			slugSite( 'hide_default', '1' );

			const english = await request.get( '/products/chair/', { maxRedirects: 0 } );
			expect( english.status() ).toBe( 200 );
			expect( await english.text() ).toMatch( /<html[^>]*\slang="en/ );
			expect( ( await request.get( URLS.product.fr, { maxRedirects: 0 } ) ).status() ).toBe( 200 );
			expect( ( await request.get( '/products/', { maxRedirects: 0 } ) ).status() ).toBe( 200 );

			const old = await request.get( '/fr/products/chaise/', { maxRedirects: 0 } );
			expect( old.status() ).toBe( 301 );
			expect( abs( baseURL(), old.headers().location ?? '' ) ).toBe( abs( baseURL(), URLS.product.fr ) );

			expect( ( await request.get( '/produits/chair/', { maxRedirects: 0 } ) ).status(), 'a French base without prefix' ).toBe( 404 );

			await page.goto( URLS.product.fr );
			expect( ( await hreflangs( page ) ).en ).toEqual( [ abs( baseURL(), '/products/chair/' ) ] );
		} finally {
			slugSite( 'hide_default', '0' );
		}
	} );
} );

test.describe( 'SLUG shared slugs', () => {
	// docs/specs/slug-share.md: the fixture site plus pages `contact` and product categories `tables`
	// in en and fr, the French ones saved with the English slug while `share_slugs` is on.
	test.beforeAll( () => {
		slugSite( 'setup' );
		slugSite( 'share', '1' );
		slugSite( 'shared' );
	} );
	test.afterAll( () => slugSite( 'teardown' ) );

	const SHARED_KINDS: SharedKind[] = [ 'page', 'term' ];

	test( 'SLUG-12 a page and its translation share the slug contact and each answers 200 in its own language', async ( { request } ) => {
		for ( const [ path, lang, text ] of [
			[ SHARED.page.en, 'en', 'Contact us' ],
			[ SHARED.page.fr, 'fr', 'Nous contacter' ],
		] ) {
			const response = await request.get( path, { maxRedirects: 0 } );
			expect( response.status(), path ).toBe( 200 );
			const html = await response.text();
			expect( html, `${ path } is in ${ lang }` ).toMatch( new RegExp( `<html[^>]*\\slang="${ lang }` ) );
			expect( html, `${ path } shows its own page` ).toContain( text );
		}
	} );

	test( 'SLUG-13 a term and its translation share the slug tables and both archives answer in their own language', async ( { request } ) => {
		for ( const [ path, lang, product ] of [
			[ SHARED.term.en, 'en', 'Chair' ],
			[ SHARED.term.fr, 'fr', 'Chaise' ],
		] ) {
			const response = await request.get( path, { maxRedirects: 0 } );
			expect( response.status(), path ).toBe( 200 );
			const html = await response.text();
			expect( html, `${ path } is in ${ lang }` ).toMatch( new RegExp( `<html[^>]*\\slang="${ lang }` ) );
			expect( html, `${ path } lists the ${ lang } product` ).toContain( product );
		}
	} );

	test( 'SLUG-14 @seo switcher, hreflang and canonical of shared slugs point to each language, also with hide_default', async ( { page, request } ) => {
		for ( const kind of SHARED_KINDS ) {
			const expected = Object.fromEntries( Object.entries( SHARED[ kind ] ).map( ( [ lang, path ] ) => [ lang, abs( baseURL(), path ) ] ) );
			for ( const path of Object.values( SHARED[ kind ] ) ) {
				const response = await page.goto( path );
				expect( response?.status(), path ).toBe( 200 );
				expect( page.url(), `${ path } is not redirected` ).toBe( abs( baseURL(), path ) );
				const set = await hreflangs( page );
				for ( const lang of [ 'en', 'fr' ] ) {
					expect( set[ lang ], `${ path }: hreflang ${ lang }` ).toEqual( [ expected[ lang ] ] );
				}
				const switcher = await switcherLinks( page );
				for ( const url of Object.values( expected ) ) {
					expect( switcher, `${ path }: switcher` ).toContain( url );
				}
			}
		}
		for ( const path of Object.values( SHARED.page ) ) {
			await page.goto( path );
			await expect( page.locator( 'link[rel="canonical"]' ) ).toHaveAttribute( 'href', abs( baseURL(), path ) );
		}

		try {
			slugSite( 'hide_default', '1' );
			for ( const [ path, lang, text ] of [
				[ '/contact/', 'en', 'Contact us' ],
				[ SHARED.page.fr, 'fr', 'Nous contacter' ],
			] ) {
				const response = await request.get( path, { maxRedirects: 0 } );
				expect( response.status(), path ).toBe( 200 );
				const html = await response.text();
				expect( html, `${ path } is in ${ lang }` ).toMatch( new RegExp( `<html[^>]*\\slang="${ lang }` ) );
				expect( html, `${ path } shows its own page` ).toContain( text );
			}
			await page.goto( SHARED.page.fr );
			expect( ( await hreflangs( page ) ).en ).toEqual( [ abs( baseURL(), '/contact/' ) ] );
			await page.goto( '/contact/' );
			await expect( page.locator( 'link[rel="canonical"]' ) ).toHaveAttribute( 'href', abs( baseURL(), '/contact/' ) );
		} finally {
			slugSite( 'hide_default', '0' );
		}
	} );
} );

test.describe( 'SLUG shared slugs: posts and other non-hierarchical types', () => {
	// docs/specs/slug-share-posts.md: the fixture site plus posts `shared-post` and books `shared-book`
	// in en and fr, the French ones saved with the English slug while `share_slugs` is on.
	test.beforeAll( () => {
		slugSite( 'setup' );
		slugSite( 'share', '1' );
		slugSite( 'shared_posts' );
	} );
	test.afterAll( () => slugSite( 'teardown' ) );

	/** Asserts a path answers 200, not redirected, in a language, showing a title. */
	async function answersIn( request: APIRequestContext, path: string, lang: string, title: string ): Promise< void > {
		const response = await request.get( path, { maxRedirects: 0 } );
		expect( response.status(), `${ path } answers 200, no redirect` ).toBe( 200 );
		const html = await response.text();
		expect( html, `${ path } is in ${ lang }` ).toMatch( new RegExp( `<html[^>]*\\slang="${ lang }` ) );
		expect( html, `${ path } shows its own post` ).toContain( title );
	}

	/** Asserts the hreflang set, switcher and canonical of each URL of a pair point to that pair. */
	async function seoPointsToEachLanguage( page: Page, pair: Record< string, string > ): Promise< void > {
		const expected = Object.fromEntries( Object.entries( pair ).map( ( [ lang, path ] ) => [ lang, abs( baseURL(), path ) ] ) );
		for ( const path of Object.values( pair ) ) {
			await page.goto( path );
			expect( page.url(), `${ path } is not redirected` ).toBe( abs( baseURL(), path ) );
			const set = await hreflangs( page );
			for ( const lang of [ 'en', 'fr' ] ) {
				expect( set[ lang ], `${ path }: hreflang ${ lang }` ).toEqual( [ expected[ lang ] ] );
			}
			const switcher = await switcherLinks( page );
			for ( const url of Object.values( expected ) ) {
				expect( switcher, `${ path }: switcher` ).toContain( url );
			}
			await expect( page.locator( 'link[rel="canonical"]' ), `${ path }: canonical` ).toHaveAttribute( 'href', abs( baseURL(), path ) );
		}
	}

	test.fixme( 'SLUG-16 @seo a post and its translation share the slug shared-post and each answers 200 in its own language, with both permalink structures and hide_default on and off', async ( { page, request } ) => {
		try {
			for ( const structure of [ 'postname', 'date' ] as const ) {
				slugSite( 'permalinks', PERMALINKS[ structure ] );
				for ( const hidden of [ true, false ] ) {
					slugSite( 'hide_default', hidden ? '1' : '0' );
					const pair = SHARED_POSTS[ structure ][ hidden ? 'hidden' : 'shown' ];
					await answersIn( request, pair.en, 'en', 'Shared post' );
					await answersIn( request, pair.fr, 'fr', 'Article partagé' );
					await seoPointsToEachLanguage( page, pair );
				}
			}
		} finally {
			slugSite( 'permalinks', PERMALINKS.postname );
			slugSite( 'hide_default', '0' );
		}
	} );

	test.fixme( 'SLUG-17 @seo a book and its translation share the slug shared-book, without and with the French base livre', async ( { page, request } ) => {
		try {
			slugSite( 'hide_default', '1' );
			for ( const based of [ false, true ] ) {
				slugSite( 'book_base', based ? '1' : '0' );
				const pair = SHARED_POSTS.book[ based ? 'based' : 'plain' ];
				await answersIn( request, pair.en, 'en', 'Shared book' );
				await answersIn( request, pair.fr, 'fr', 'Livre partagé' );
				await seoPointsToEachLanguage( page, pair );
			}
		} finally {
			slugSite( 'book_base', '0' );
			slugSite( 'hide_default', '0' );
		}
	} );

	test.fixme( 'SLUG-18 @coexistence with share_slugs off, a shared post slug answers as with the module off', async ( { request } ) => {
		const paths = Object.values( SHARED_POSTS.postname.shown );
		const answers = async (): Promise< string[] > => {
			const out: string[] = [];
			for ( const path of paths ) {
				const response = await request.get( path, { maxRedirects: 0 } );
				out.push( `${ path } ${ response.status() } ${ response.headers().location ?? '' }` );
			}
			return out;
		};

		// Control: with sharing on, the French post opens in French.
		await answersIn( request, SHARED_POSTS.postname.shown.fr, 'fr', 'Article partagé' );

		try {
			slugSite( 'share', '0' );
			const shareOff = await answers();
			slugSite( 'module', '0' );
			const moduleOff = await answers();
			expect( shareOff, 'share_slugs off answers as the module off' ).toEqual( moduleOff );
		} finally {
			slugSite( 'module', '1' );
			slugSite( 'share', '1' );
		}
	} );
} );
