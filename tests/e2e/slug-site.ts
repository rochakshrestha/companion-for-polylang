import type { APIRequestContext, Page } from '@playwright/test';
import { expect } from './fixtures';
import { wpCli } from './wp-cli';

export type { APIRequestContext, Page };

/**
 * Helpers for tests/e2e/slug.spec.ts: the SLUG fixture site of docs/specs/slug.md on the wp-env
 * development site, built by tests/e2e/sites/slug-setup.php through WP-CLI.
 */

const SETUP = '/var/www/html/wp-content/plugins/companion-for-polylang/tests/e2e/sites/slug-setup.php';

/** Runs a slug-setup.php command (setup, teardown, x_default, hide_default, module, share, shared, shared_posts, book_base, permalinks). */
export function slugSite( command: string, value?: string ): void {
	const out = wpCli( 'eval-file', SETUP, command, ...( value === undefined ? [] : [ value ] ) );
	if ( out !== 'ok' ) {
		throw new Error( `slug-setup.php ${ command } ${ value ?? '' }: ${ out }` );
	}
}

/** Translated URLs of the fixture objects, per page kind and language (bases: fr only). */
export const URLS = {
	product: { en: '/en/products/chair/', fr: '/fr/produits/chaise/', ne: '/ne/products/kursi/' },
	archive: { en: '/en/products/', fr: '/fr/produits/', ne: '/ne/products/' },
	term: { en: '/en/product-category/chairs/', fr: '/fr/categorie-produit/chaises/', ne: '/ne/product-category/kursiharu/' },
} as const;

export type PageKind = keyof typeof URLS;

/** URLs of the shared-slug objects of docs/specs/slug-share.md, created by `shared`. */
export const SHARED = {
	page: { en: '/en/contact/', fr: '/fr/contact/' },
	term: { en: '/en/product-category/tables/', fr: '/fr/categorie-produit/tables/' },
} as const;

export type SharedKind = keyof typeof SHARED;

/**
 * URLs of the shared-slug posts and books of docs/specs/slug-share-posts.md, created by
 * `shared_posts` (dated 2026-01-15), per permalink structure and `hide_default`.
 */
export const SHARED_POSTS = {
	postname: {
		shown: { en: '/en/shared-post/', fr: '/fr/shared-post/' },
		hidden: { en: '/shared-post/', fr: '/fr/shared-post/' },
	},
	date: {
		shown: { en: '/en/2026/01/shared-post/', fr: '/fr/2026/01/shared-post/' },
		hidden: { en: '/2026/01/shared-post/', fr: '/fr/2026/01/shared-post/' },
	},
	book: {
		plain: { en: '/book/shared-book/', fr: '/fr/book/shared-book/' },
		based: { en: '/book/shared-book/', fr: '/fr/livre/shared-book/' },
	},
} as const;

/** Permalink structures SLUG-16 runs with (owner decision 1 of docs/specs/slug-share-posts.md). */
export const PERMALINKS = { postname: '/%postname%/', date: '/%year%/%monthnum%/%postname%/' } as const;

/** Absolute URL of a site path. */
export function abs( baseURL: string, path: string ): string {
	return new URL( path, baseURL ).href;
}

/** The page's hreflang links, grouped by hreflang value (one set = one href per value). */
export async function hreflangs( page: Page ): Promise< Record< string, string[] > > {
	const pairs = await page
		.locator( 'link[rel="alternate"][hreflang]' )
		.evaluateAll( ( links ) => links.map( ( l ) => [ l.getAttribute( 'hreflang' ) ?? '', l.getAttribute( 'href' ) ?? '' ] ) );
	const out: Record< string, string[] > = {};
	for ( const [ lang, href ] of pairs ) {
		( out[ lang ] ??= [] ).push( href );
	}
	return out;
}

/** Hrefs of the fixture's language switcher (printed in the footer by tests/e2e/sites/slug-site.php). */
export async function switcherLinks( page: Page ): Promise< string[] > {
	return page.locator( '.cfpll-e2e-switcher a' ).evaluateAll( ( links ) => links.map( ( l ) => l.getAttribute( 'href' ) ?? '' ) );
}

/**
 * Every URL listed by the core sitemaps, following the index. Asserts each sitemap answers 200
 * and is well-formed XML (parsed by the browser's DOMParser).
 */
export async function sitemapUrls( request: APIRequestContext, page: Page ): Promise< string[] > {
	const queue = [ '/wp-sitemap.xml' ];
	const seen = new Set< string >();
	const urls: string[] = [];
	while ( queue.length ) {
		const url = queue.shift() as string;
		if ( seen.has( url ) ) {
			continue;
		}
		seen.add( url );
		const response = await request.get( url );
		expect( response.status(), url ).toBe( 200 );
		const xml = await response.text();
		const wellFormed = await page.evaluate(
			( source ) => new DOMParser().parseFromString( source, 'application/xml' ).getElementsByTagName( 'parsererror' ).length === 0,
			xml
		);
		expect( wellFormed, `${ url } is well-formed XML` ).toBe( true );
		const locs = [ ...xml.matchAll( /<loc>\s*([^<\s]+)\s*<\/loc>/g ) ].map( ( m ) => m[ 1 ].replace( /&amp;/g, '&' ) );
		if ( /<sitemapindex\b/.test( xml ) ) {
			queue.push( ...locs );
		} else {
			urls.push( ...locs );
		}
	}
	return urls;
}
