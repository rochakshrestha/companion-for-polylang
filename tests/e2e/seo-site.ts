import { expect } from './fixtures';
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
	wpCli( 'plugin', 'install', slug, `--version=${ version }`, '--force' );
	wpCli( 'plugin', 'activate', slug );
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
	wpCli( 'option', 'delete', 'rewrite_rules' );
}

/** Runs a seo-setup.php command (bases_off, bases_on). */
export function seoBases( command: 'bases_off' | 'bases_on' ): void {
	const out = wpCli( 'eval-file', SETUP, command );
	if ( out !== 'ok' ) {
		throw new Error( `seo-setup.php ${ command }: ${ out }` );
	}
}

/** Every `<loc>` of a sitemap URL, asserting it answers 200. */
export async function locs( request: import( '@playwright/test' ).APIRequestContext, path: string ): Promise< string[] > {
	const response = await request.get( path, { maxRedirects: 0 } );
	if ( response.status() !== 200 ) {
		const probes: string[] = [];
		for ( const probe of [ '/sitemap_index.xml', '/?sitemap=1', '/sitemap.xml', '/wp-sitemap.xml', '/en/sitemap_index.xml' ] ) {
			const r = await request.get( probe, { maxRedirects: 0 } );
			probes.push( `${ probe }=${ r.status() } ${ r.headers().location ?? '' }` );
		}
		const home = await ( await request.get( '/en/' ) ).text();
		const marker = /Rank Math/i.test( home ) ? 'yes' : 'no';
		let active = '?';
		try {
			active = wpCli( 'eval', 'echo class_exists( "RankMath\\\\Helper" ) ? ( RankMath\\Helper::is_module_active( "sitemap" ) ? "sitemap-active" : "sitemap-inactive" ) : "no-helper";' );
		} catch {
			active = 'eval failed';
		}
		const body = ( await response.text() ).replace( /\s+/g, ' ' ).slice( 0, 200 );
		throw new Error( `${ path } answered ${ response.status() }; probes: ${ probes.join( ' | ' ) }; body: ${ body }; rankmath-in-home-html: ${ marker }; cli: ${ active }; permalinks: ${ wpCli( 'option', 'get', 'permalink_structure' ) }; headers: ${ JSON.stringify( response.headers() ).slice( 0, 300 ) }` );
	}
	expect( response.status(), path ).toBe( 200 );
	const xml = await response.text();
	return [ ...xml.matchAll( /<loc>\s*([^<\s]+)\s*<\/loc>/g ) ].map( ( m ) => m[ 1 ].replace( /&amp;/g, '&' ) );
}
