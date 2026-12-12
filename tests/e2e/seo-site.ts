import type { APIRequestContext, Page } from '@playwright/test';
import { expect } from './fixtures';

export type { APIRequestContext, Page };
import { wpCli } from './wp-cli';

/**
 * Helpers for tests/e2e/compat-seo.spec.ts (docs/specs/compat-seo.md): installs one SEO plugin at
 * the version the spec was written against, activates it for the test and removes it afterwards, and
 * switches SLUG's bases through tests/e2e/sites/seo-setup.php.
 */

const SETUP = '/var/www/html/wp-content/plugins/companion-for-polylang/tests/e2e/sites/seo-setup.php';

export const SEO_PLUGINS = {
	yoast: { slug: 'wordpress-seo', version: '29.0' },
	rankmath: { slug: 'seo-by-rank-math', version: '1.0.284' },
} as const;

export type SeoPlugin = keyof typeof SEO_PLUGINS;

/** Installs (pinned, once) and activates the plugin. Never run with the other one active. */
export function seoActivate( plugin: SeoPlugin ): void {
	const { slug, version } = SEO_PLUGINS[ plugin ];
	if ( plugin === 'rankmath' ) {
		// Without a connected Rank Math account, Rank Math stops loading after its registration check
		// (rank-math.php, instantiate()): no module manager, no sitemap rules, no head output. This
		// stored option is the one its own Helper::is_invalid_registration() reads, for development.
		wpCli( 'option', 'update', 'rank_math_registration_skip', '1' );
	}
	wpCli( 'plugin', 'install', slug, `--version=${ version }`, '--force' );
	wpCli( 'plugin', 'activate', slug );
	if ( plugin === 'rankmath' ) {
		// Rank Math lists only the post types and taxonomies its sitemap settings enable; the fixture's
		// `product` and `product_cat` are not on by default.
		seoSetup( 'rankmath_sitemaps' );
	}
	// Polylang redirects the first admin load after activation; a transient left over would make
	// later WP-CLI plugin commands a no-op.
	wpCli( 'transient', 'delete', 'pll_activation_redirect' );
	// Rules built before the plugin was active lack its sitemap rules, and a flush in WP-CLI would
	// store rules without them too (Rank Math adds its sitemap rule on web requests only). Delete them,
	// so the next web request builds them with the plugin loaded.
	wpCli( 'option', 'delete', 'rewrite_rules' );
}

/** Deactivates and deletes the plugin, with the data it created. */
export function seoDeactivate( plugin: SeoPlugin ): void {
	const { slug } = SEO_PLUGINS[ plugin ];
	// One command, so a plugin that is still active never survives into the next test.
	wpCli( 'plugin', 'uninstall', slug, '--deactivate' );
	if ( plugin === 'rankmath' ) {
		wpCli( 'option', 'delete', 'rank_math_registration_skip' );
	}
	wpCli( 'option', 'delete', 'rewrite_rules' );
}

/** Runs a seo-setup.php command (bases_off, bases_on). */
export function seoBases( command: 'bases_off' | 'bases_on' ): void {
	seoSetup( command );
}

/** Switches SLUG's bases on. */
export function seoBasesOn(): void {
	seoSetup( 'bases_on' );
}

/** Installs or removes the query counter of tests/e2e/sites/seo-queries.php. */
export function seoCounter( command: 'counter_on' | 'counter_off' ): void {
	seoSetup( command );
}

/**
 * Saves changed, unchanged and removed bases in one WP-CLI process and returns how many times Rank
 * Math's sitemap cache was cleared for each save.
 */
export function seoCacheClears(): { changed: number; unchanged: number; removed: number } {
	const out = wpCli( 'eval-file', SETUP, 'cache_clears' );
	const match = out.match( /changed=(\d+) unchanged=(\d+) removed=(\d+)/ );
	if ( ! match ) {
		throw new Error( `seo-setup.php cache_clears: ${ out }` );
	}
	return { changed: Number( match[ 1 ] ), unchanged: Number( match[ 2 ] ), removed: Number( match[ 3 ] ) };
}

function seoSetup( command: string ): void {
	const out = wpCli( 'eval-file', SETUP, command );
	if ( out !== 'ok' ) {
		throw new Error( `seo-setup.php ${ command }: ${ out }` );
	}
}

/** What a failed sitemap request needs to be understood: the active plugins, Rank Math's modules and the sitemap rules. */
function diagnostics(): string {
	const run = ( ...args: string[] ): string => {
		try {
			return wpCli( ...args );
		} catch ( error ) {
			return `(failed: ${ String( error ).slice( 0, 120 ) })`;
		}
	};
	return [
		`plugins: ${ run( 'plugin', 'list', '--status=active', '--field=name' ) }`,
		`rank_math_modules: ${ run( 'option', 'get', 'rank_math_modules', '--format=json' ) }`,
		`rules: ${ run( 'rewrite', 'list', '--match=sitemap_index.xml', '--format=count' ) }`,
	].join( '\n' );
}

/** Every `<loc>` of a sitemap URL, asserting it answers 200. */
export async function locs( request: APIRequestContext, path: string ): Promise< string[] > {
	const response = await request.get( path );
	// diagnostics() costs three WP-CLI runs: only gather it when the assertion is about to fail.
	expect( response.status(), response.status() === 200 ? path : `${ path }\n${ diagnostics() }` ).toBe( 200 );
	const xml = await response.text();
	return [ ...xml.matchAll( /<loc>\s*([^<\s]+)\s*<\/loc>/g ) ].map( ( m ) => m[ 1 ].replace( /&amp;/g, '&' ) );
}

/** Writes (or clears) the canonical a site owner types in the editor, for the product with this slug. */
export function typedCanonical( plugin: SeoPlugin, product: string, url: string | null ): void {
	const key = plugin === 'yoast' ? '_yoast_wpseo_canonical' : 'rank_math_canonical_url';
	const id = wpCli( 'post', 'list', '--post_type=product', `--name=${ product }`, '--field=ID' );
	if ( url === null ) {
		try {
			wpCli( 'post', 'meta', 'delete', id, key );
		} catch {
			// WP-CLI fails when the meta is already gone; clearing it twice is fine.
		}
	} else {
		wpCli( 'post', 'meta', 'update', id, key, url );
	}
}

/** Number of database queries run by Companion code on a front-end request, from tests/e2e/sites/seo-queries.php. */
export async function companionQueries( request: APIRequestContext, path: string ): Promise< number > {
	const response = await request.get( `${ path }${ path.includes( '?' ) ? '&' : '?' }cfpll_count=1` );
	expect( response.status(), path ).toBe( 200 );
	const match = ( await response.text() ).match( /<!-- cfpll-queries: (\d+) -->/ );
	expect( match, `${ path } carries the query count` ).not.toBeNull();
	return Number( match?.[ 1 ] );
}

/** The `rel="canonical"` hrefs and hreflang links of a page, from its HTML. */
export function headLinks( html: string ): { canonicals: string[]; hreflangs: string[] } {
	const canonicals = [ ...html.matchAll( /<link[^>]+rel=["']canonical["'][^>]*>/g ) ].map( ( m ) => m[ 0 ].match( /href=["']([^"']+)["']/ )?.[ 1 ] ?? '' );
	const hreflangs = [ ...html.matchAll( /<link[^>]+hreflang=["'][^"']+["'][^>]*>/g ) ].map( ( m ) => m[ 0 ] );
	return { canonicals, hreflangs };
}
