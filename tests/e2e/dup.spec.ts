import { test, expect } from './fixtures';
import { wpCli, wpCliOk } from './wp-cli';

/**
 * DUP-01 in the browser: Polylang's "+" link opens a new translation that already holds the source's
 * title, content and excerpt. Runs in both projects: `block` (block editor) and `classic` (Classic Editor).
 */

const TITLE = 'TKPLL DUP source title';
const CONTENT = 'TKPLL DUP source content';
const EXCERPT = 'TKPLL DUP source excerpt';

let previousSettings = '';
let sourceId = '';

test.describe( 'Content duplication', () => {
	// WordPress's Classic Editor scripts add an `unload` listener, which Chrome reports under its permissions policy.
	test.use( { allowedConsoleErrors: [ /Permissions policy violation: unload is not allowed in this document/ ] } );

	test.beforeAll( () => {
		previousSettings = wpCliOk( 'option', 'get', 'tkpll_settings' ) ? wpCli( 'option', 'get', 'tkpll_settings', '--format=json' ) : '';
		wpCli( 'option', 'update', 'tkpll_settings', JSON.stringify( { modules: { dup: true } } ), '--format=json' );
		sourceId = wpCli(
			'post',
			'create',
			`--post_title=${ TITLE }`,
			`--post_content=<!-- wp:paragraph --><p>${ CONTENT }</p><!-- /wp:paragraph -->`,
			`--post_excerpt=${ EXCERPT }`,
			'--post_status=publish',
			'--porcelain'
		);
		wpCli( 'eval', `pll_set_post_language( ${ Number( sourceId ) }, 'en' );` );
	} );

	test.afterAll( () => {
		if ( sourceId ) {
			// The translations include the source itself.
			wpCli( 'eval', `foreach ( pll_get_post_translations( ${ Number( sourceId ) } ) as $id ) { wp_delete_post( $id, true ); } wp_delete_post( ${ Number( sourceId ) }, true );` );
		}
		if ( previousSettings ) {
			wpCli( 'option', 'update', 'tkpll_settings', previousSettings, '--format=json' );
		} else {
			wpCli( 'option', 'delete', 'tkpll_settings' );
		}
	} );

	test.fixme( 'DUP-01 the "+" link opens a translation with the source title, content and excerpt', async ( { page } ) => {
		await page.goto( '/wp-admin/edit.php?post_type=post&lang=all' );
		const row = page.locator( `#post-${ sourceId }` );
		await row.locator( '.column-language_fr a.pll_icon_add' ).click();
		await page.waitForURL( /post-new\.php\?.*from_post=\d+.*new_lang=fr/ );

		if ( test.info().project.name === 'classic' ) {
			await expect( page.locator( '#title' ) ).toHaveValue( TITLE );
			await expect( page.locator( '#content' ) ).toHaveValue( new RegExp( CONTENT ) );
			await expect( page.locator( '#excerpt' ) ).toHaveValue( EXCERPT );
			return;
		}

		const values = await page.waitForFunction( () => {
			const data = ( window as unknown as { wp?: { data?: { select: ( store: string ) => Record< string, ( key: string ) => string > } } } ).wp?.data;
			if ( ! data ) {
				return null;
			}
			const editor = data.select( 'core/editor' );
			const title = editor.getEditedPostAttribute( 'title' );
			return title ? { title, content: editor.getEditedPostAttribute( 'content' ), excerpt: editor.getEditedPostAttribute( 'excerpt' ) } : null;
		} );
		const { title, content, excerpt } = ( await values.jsonValue() ) as { title: string; content: string; excerpt: string };
		expect( title ).toBe( TITLE );
		expect( content ).toContain( CONTENT );
		expect( excerpt ).toBe( EXCERPT );
	} );
} );
