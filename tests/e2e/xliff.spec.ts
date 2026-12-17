import { test, expect } from './fixtures';
import { readFileSync } from 'node:fs';
import { wpCli, wpCliOk } from './wp-cli';

/**
 * XLIFF-01, XLIFF-04 and XLIFF-07 to XLIFF-08 in the browser: the Tools screen downloads the units,
 * imports edited targets into the existing translation, and refuses a bad file, a missing file or
 * one language chosen for both sides. Runs in both projects (`block` and `classic`).
 */

const TOOLS_URL = '/wp-admin/tools.php?page=cfpll-xliff';
const TITLE = 'CFPLL XLIFF source title';
const CONTENT = 'CFPLL XLIFF source content';

let previousSettings = '';
let en = 0;
let fr = 0;

test.describe( 'XLIFF translation exchange', () => {
	test.beforeAll( () => {
		previousSettings = wpCliOk( 'option', 'get', 'cfpll_settings' ) ? wpCli( 'option', 'get', 'cfpll_settings', '--format=json' ) : '';
		wpCli( 'option', 'update', 'cfpll_settings', JSON.stringify( { modules: { xliff: true }, xliff: { meta_keys: 'price' } } ), '--format=json' );
		en = Number(
			wpCli(
				'post',
				'create',
				`--post_title=${ TITLE }`,
				`--post_content=${ CONTENT }`,
				'--post_status=publish',
				'--porcelain'
			)
		);
		fr = Number( wpCli( 'post', 'create', '--post_title=Titre avant', '--post_content=Contenu avant', '--post_status=publish', '--porcelain' ) );
		wpCli(
			'eval',
			`pll_set_post_language( ${ en }, 'en' ); pll_set_post_language( ${ fr }, 'fr' ); ` +
				`pll_save_post_translations( array( 'en' => ${ en }, 'fr' => ${ fr } ) ); ` +
				`update_post_meta( ${ en }, 'price', '10' ); update_post_meta( ${ fr }, 'price', '0' );`
		);
	} );

	test.afterAll( () => {
		if ( en ) {
			wpCli( 'eval', `foreach ( pll_get_post_translations( ${ en } ) as $id ) { wp_delete_post( $id, true ); }` );
		}
		if ( previousSettings ) {
			wpCli( 'option', 'update', 'cfpll_settings', previousSettings, '--format=json' );
		} else {
			wpCli( 'option', 'delete', 'cfpll_settings' );
		}
	} );

	test( 'XLIFF-01 export downloads the units and XLIFF-04 imports the targets into the translation', async ( { page } ) => {
		await page.goto( TOOLS_URL );
		await page.getByLabel( 'From' ).selectOption( 'en' );
		await page.getByLabel( 'To', { exact: true } ).selectOption( 'fr' );

		const [ download ] = await Promise.all( [
			page.waitForEvent( 'download' ),
			page.getByRole( 'button', { name: 'Download XLIFF file' } ).click(),
		] );
		const path = await download.path();
		const xml = readFileSync( path ?? '', 'utf8' );
		expect( xml ).toContain( `id="${ en }:title"` );
		expect( xml ).toContain( `<source>${ TITLE }</source>` );
		expect( xml ).toContain( `<source>${ CONTENT }</source>` );
		expect( xml ).toContain( `id="${ en }:price"` );
		expect( xml ).toContain( 'target-language="fr"' );

		// Import a translator's file for the same post: one filled title target, one empty content target.
		const edited = `<?xml version="1.0" encoding="UTF-8"?>
<xliff version="1.2" xmlns="urn:oasis:names:tc:xliff:document:1.2">
<file source-language="en" target-language="fr" datatype="plaintext">
<body>
<trans-unit id="${ en }:title"><source>${ TITLE }</source><target>Titre importé</target></trans-unit>
<trans-unit id="${ en }:content"><source>${ CONTENT }</source><target></target></trans-unit>
</body>
</file>
</xliff>`;
		await page.goto( TOOLS_URL );
		await page.locator( '#cfpll-xliff-file' ).setInputFiles( {
			name: 'edited.xliff',
			mimeType: 'application/xliff+xml',
			buffer: Buffer.from( edited ),
		} );
		await page.getByLabel( 'Into' ).selectOption( 'fr' );
		await page.getByRole( 'button', { name: 'Import translations' } ).click();

		await expect( page.getByText( 'The translations were imported.' ) ).toBeVisible();
		const notice = await page.locator( '.notice' ).innerText();
		expect( notice, notice ).toContain( '1 updated, 1 skipped' );
		const frTitle = wpCli( 'eval', `echo get_post_field( 'post_title', ${ fr } );` );
		const diagnostic = wpCli(
			'eval',
			`echo 'lookup=' . (int) pll_get_post( ${ en }, 'fr' ) . ' fr=' . ${ fr } . ' fr_lang=' . pll_get_post_language( ${ fr } ) . ' en_title=' . get_post_field( 'post_title', ${ en } );`
		);
		expect( frTitle, `${ notice } | ${ diagnostic }` ).toBe( 'Titre importé' );
		expect( wpCli( 'eval', `echo get_post_field( 'post_title', ${ en } );` ) ).toBe( TITLE );
		expect( wpCli( 'eval', `echo get_post_meta( ${ en }, 'price', true );` ), 'Polylang sync does not write the source post' ).toBe( '10' );
	} );

	test( 'XLIFF-07 a file that is not XLIFF is refused with an error notice', async ( { page } ) => {
		const before = wpCli( 'eval', `echo get_post_field( 'post_title', ${ fr } );` );
		await page.goto( TOOLS_URL );
		await page.locator( '#cfpll-xliff-file' ).setInputFiles( {
			name: 'bad.xliff',
			mimeType: 'application/xml',
			buffer: Buffer.from( '<notxliff/>' ),
		} );
		await page.getByLabel( 'Into' ).selectOption( 'fr' );
		await page.getByRole( 'button', { name: 'Import translations' } ).click();

		await expect( page.getByText( 'Some units could not be imported. The others were saved.' ) ).toBeVisible();
		expect( wpCli( 'eval', `echo get_post_field( 'post_title', ${ fr } );` ) ).toBe( before );
	} );

	test( 'XLIFF-08 one language for both sides, or no file, goes back with a notice', async ( { page } ) => {
		await page.goto( TOOLS_URL );
		await page.getByLabel( 'From' ).selectOption( 'fr' );
		await page.getByLabel( 'To', { exact: true } ).selectOption( 'fr' );
		await page.getByRole( 'button', { name: 'Download XLIFF file' } ).click();
		await expect( page.getByText( 'Choose two different languages.' ) ).toBeVisible();

		await page.goto( TOOLS_URL );
		await page.locator( '#cfpll-xliff-file' ).evaluate( ( input ) => input.removeAttribute( 'required' ) );
		await page.getByRole( 'button', { name: 'Import translations' } ).click();
		await expect( page.getByText( 'No XLIFF file was uploaded.' ) ).toBeVisible();
	} );
} );
