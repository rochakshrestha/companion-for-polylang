import { test, expect } from './fixtures';
import { wpCli } from './wp-cli';

/**
 * HEALTH (docs/specs/health.md) on the development site: languages en (default), fr and ne,
 * directory mode, hide_default off, three posts translated into all three languages.
 * tests/e2e/sites/health-setup.php builds the site, installs the loopback must-use plugin
 * (tests/e2e/sites/health-loopback.php) and restores everything afterwards.
 */

const SETUP = 'wp-content/plugins/companion-for-polylang/tests/e2e/sites/health-setup.php';

function healthSite( command: 'setup' | 'teardown' ): void {
	const out = wpCli( 'eval-file', SETUP, command );
	if ( out !== 'ok' ) {
		throw new Error( `health-setup.php ${ command }: ${ out }` );
	}
}

/** The part of Playwright's request fixture used here (types come from ./fixtures only). */
type Requester = { get: ( url: string ) => Promise< { status(): number; text(): Promise< string > } > };

/** A REST nonce for the logged-in administrator of the stored session (page.request carries its cookies). */
async function restNonce( request: Requester ): Promise< string > {
	const response = await request.get( '/wp-admin/admin-ajax.php?action=rest-nonce' );
	expect( response.status() ).toBe( 200 );
	const nonce = ( await response.text() ).trim();
	expect( nonce ).toMatch( /^[a-f0-9]{10}$/ );
	return nonce;
}

test.describe( 'HEALTH fixture site', () => {
	test.beforeAll( () => healthSite( 'setup' ) );
	test.afterAll( () => healthSite( 'teardown' ) );

	// Plumbing, no criterion: proves the loopback must-use plugin before the module exists. Its probe fetches
	// the site's home from the site with a GET, as HEALTH does. (WordPress's own loopback test sends a POST to
	// wp-cron.php, which the must-use plugin leaves alone, so it cannot prove it.)
	test( 'the site can fetch its own pages', async ( { page } ) => {
		const response = await page.request.get( '/wp-admin/admin-ajax.php?action=cfpll_e2e_loopback' );
		expect( response.status() ).toBe( 200 );
		expect( ( await response.text() ).trim() ).toBe( '200' );
	} );

	test.fixme( 'HEALTH-03 @seo the output of Polylang passes both checks', async ( { page } ) => {
		const request = page.request;
		const nonce = await restNonce( request );
		const expected: Record< string, string > = {
			cfpll_hreflang: 'Language alternate links (hreflang) are set correctly',
			cfpll_canonical: 'Canonical links and page languages match',
		};
		for ( const [ name, label ] of Object.entries( expected ) ) {
			const response = await request.get( `/wp-json/cfpll/v1/site-health/${ name }`, {
				headers: { 'X-WP-Nonce': nonce },
			} );
			expect( response.status(), name ).toBe( 200 );
			const result = await response.json();
			expect( result.status, `${ name }: ${ JSON.stringify( result ) }` ).toBe( 'good' );
			expect( result.label, name ).toBe( label );
		}
	} );
} );
