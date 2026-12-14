import { test, expect } from './fixtures';
import type { Page } from './seo-site';
import {
	checksum,
	containerFile,
	dict,
	dropTranslatePress,
	getOption,
	getPost,
	getTerm,
	gettext,
	link,
	makePost,
	makeUser,
	mu,
	polylang,
	putContainerFile,
	removeContainerFile,
	settings,
	tpImport,
	tpiSetup,
	tpiTeardown,
	translationOf,
	trpSettings,
	wp,
	type TpiIds,
	type TpiPost,
} from './tpi-site';
import { wpCli } from './wp-cli';

/**
 * TP-IMPORT amendment (docs/specs/tp-import-bundle.md): bundles (`export`, `apply` and the bundle screen),
 * ACF sub-fields, the final ID pass, misses, page chrome, `verify`, `export-strings`. Built on the fixture
 * site of tests/e2e/tp-import.spec.ts (tests/e2e/sites/tpi-setup.php). The commands' TranslatePress child
 * process needs committed data, so these criteria cannot run in PHPUnit. The registration and cost of the
 * `tpi_bundle` module are in tests/phpunit/Integration/TpImportBundleModuleTest.php.
 *
 * "The copy" and "production" are the same site: `export` runs first, then the import is undone, or
 * TranslatePress's data dropped, before `apply` (the spec's fixture note). Files live in the WordPress
 * container under wp-content, which every WP-CLI call shares.
 *
 * The bundle's layout is not pinned by the spec beyond its header, so these tests read a bundle only as
 * JSON text and change it only where a criterion names the change.
 *
 * The commands and the screen do not depend on the theme, so the tests run in the `block` project only.
 */

const FR = 'fr_FR';
const NE = 'ne_NP';
const DIR = '/var/www/html/wp-content/cfpll-e2e-tpi';
const BUNDLE = `${ DIR }/bundle.json`;
const SCREEN = /Apply TranslatePress bundle/i;

let ids: TpiIds;

/** The fixture's English content, the scope of every command here unless a test passes its own `--ids`. */
function scope(): string {
	return `--ids=${ [ ids.company, ids.about, ids.home, ids.story ].join( ',' ) }`;
}

/** Runs a command on the fixture content (unless `--ids` is given). */
function cmd( command: 'plan' | 'run' | 'verify' | 'export' | 'apply' | 'undo', ...flags: string[] ): { code: number; out: string } {
	const scoped = command === 'apply' || command === 'undo' || flags.some( ( f ) => f.startsWith( '--ids=' ) ) ? flags : [ scope(), ...flags ];
	return tpImport( command, ...scoped );
}

/** Runs a command and asserts it exits 0. */
function ok( command: 'plan' | 'run' | 'verify' | 'export' | 'apply' | 'undo', ...flags: string[] ): string {
	const result = cmd( command, ...flags );
	expect( result.code, `${ command }: ${ result.out }` ).toBe( 0 );
	return result.out;
}

/** The French translation of a post, asserted to exist. */
function frPost( id: number ): number {
	const fr = translationOf( 'post', id, 'fr' );
	expect( fr, `French translation of post ${ id }` ).toBeGreaterThan( 0 );
	return fr;
}

/** The bundle file's text, asserted to exist. */
function bundleText( path = BUNDLE ): string {
	const file = containerFile( path );
	expect( file.exists, `${ path } exists` ).toBe( true );
	return file.content;
}

/** Every key and value of a JSON document, depth first, as [key, value] pairs. */
function walk( value: unknown, out: [ string, unknown ][] = [] ): [ string, unknown ][] {
	if ( Array.isArray( value ) ) {
		value.forEach( ( item, i ) => {
			out.push( [ String( i ), item ] );
			walk( item, out );
		} );
	} else if ( value !== null && typeof value === 'object' ) {
		for ( const [ key, item ] of Object.entries( value as Record< string, unknown > ) ) {
			out.push( [ key, item ] );
			walk( item, out );
		}
	}
	return out;
}

/**
 * What a run leaves for the fixture content, without ids: for each English source, its French
 * translation's fields, meta (the run id aside), terms by slug and parent by source. Comparing two of
 * these says whether two imports wrote the same thing.
 */
function imported( sources: number[] ): Record< string, unknown > {
	const out: Record< string, unknown > = {};
	for ( const source of sources ) {
		const fr = translationOf( 'post', source, 'fr' );
		if ( ! fr ) {
			out[ source ] = null;
			continue;
		}
		const post: TpiPost = getPost( fr );
		const meta = { ...post.meta };
		delete meta._cfpll_tpi_run;
		delete meta._edit_lock;
		delete meta._edit_last;
		const terms: Record< string, string[] > = {};
		for ( const [ taxonomy, termIds ] of Object.entries( post.terms ) ) {
			if ( taxonomy === 'post_translations' ) {
				continue; // A translation group's slug is random (pll_<uniqid>), so it differs after every undo.
			}
			terms[ taxonomy ] = termIds.map( ( id ) => getTerm( id ).slug ).sort();
		}
		const parent = post.post_parent ? getPost( post.post_parent ).translations.en ?? -1 : 0;
		out[ source ] = {
			post_title: post.post_title,
			post_name: post.post_name,
			post_content: post.post_content,
			post_excerpt: post.post_excerpt,
			post_status: post.post_status,
			post_type: post.post_type,
			post_author: post.post_author,
			menu_order: post.menu_order,
			post_date: post.post_date,
			parent_source: parent,
			meta,
			terms,
			lang: post.lang,
		};
	}
	return {
		posts: out,
		pagination: getOption( 'cfpll_tpi_pagination' )?.value ?? null,
		bases: ( getOption< { slug?: { bases?: unknown } } >( 'cfpll_settings' )?.value.slug?.bases ) ?? null,
		category: translationOf( 'term', ids.raw, 'fr' ) ? getTerm( translationOf( 'term', ids.raw, 'fr' ) ).slug : null,
	};
}

/** The fixture's dictionary: titles, a paragraph and a term, enough for every source to get a translation. */
function seedDictionary(): void {
	dict( FR, [
		{ original: 'About us', translated: 'À propos' },
		{ original: 'Company', translated: 'Entreprise' },
		{ original: 'Home', translated: 'Accueil' },
		{ original: 'Welcome', translated: 'Bienvenue' },
		{ original: 'Our story', translated: 'Notre histoire' },
		{ original: 'Our story begins in 1999.', translated: 'Notre histoire commence en 1999.' },
		{ original: 'Raw materials', translated: 'Matières premières' },
		{ original: 'Materials', translated: 'Matériaux' },
		{ original: 'Wool', translated: 'Laine' },
	] );
}

/** Number of posts of the fixture's post types, any status. */
function postCount(): string {
	return wpCli( 'post', 'list', '--post_type=page,post', '--post_status=any', '--format=count' );
}

/** The bundle screen's URL, found through the Tools menu. */
async function openScreen( page: Page ): Promise< void > {
	await page.goto( '/wp-admin/tools.php' );
	await page.locator( '#adminmenu' ).getByRole( 'link', { name: SCREEN } ).click();
	await expect( page.getByRole( 'heading', { name: SCREEN } ) ).toBeVisible();
}

/** Uploads the bundle on the screen and waits for the dry-run summary. */
async function upload( page: Page, text = bundleText() ): Promise< void > {
	await page.locator( 'input[type="file"]' ).setInputFiles( { name: 'bundle.json', mimeType: 'application/json', buffer: Buffer.from( text, 'utf8' ) } );
	await page.getByRole( 'button', { name: /upload|check|read/i } ).click();
	await expect( page.getByRole( 'button', { name: /^apply/i } ) ).toBeVisible();
}

/** Waits until the screen's apply has finished: its stored state is gone (spec, "Data stored"). */
async function finished(): Promise< void > {
	await expect.poll( () => getOption( 'cfpll_tpi_bundle' ), { timeout: 120_000, intervals: [ 1000 ] } ).toBeNull();
}

test.describe( 'TP-IMPORT bundles and amendments', () => {
	test.beforeEach( () => {
		test.skip( test.info().project.name !== 'block', 'The import does not depend on the theme: block project only.' );
		ids = tpiSetup();
		removeContainerFile( DIR );
	} );
	test.afterEach( () => {
		if ( test.info().project.name === 'block' ) {
			removeContainerFile( DIR );
			tpiTeardown();
		}
	} );

	test.describe( 'Bundles', () => {
		test.fixme( 'TPI-25 export writes a bundle with its header and everything run would write, and writes nothing else', () => {
			seedDictionary();
			const before = checksum( 'wp' );
			const trp = checksum( 'trp' );

			const out = ok( 'export', `--file=${ BUNDLE }` );

			expect( checksum( 'wp' ), 'no row written' ).toBe( before );
			expect( checksum( 'trp' ), "TranslatePress's data unchanged" ).toBe( trp );
			const file = containerFile( BUNDLE );
			expect( file.exists, out ).toBe( true );
			expect( file.mode, 'created with mode 0600' ).toBe( '600' );

			const json = JSON.parse( file.content ) as unknown;
			const pairs = walk( json );
			const text = JSON.stringify( json );
			expect( pairs.some( ( [ key, value ] ) => /format|version/i.test( key ) && String( value ) === '1' ), 'format version 1' ).toBe( true );
			expect( text, 'the Companion version' ).toContain( wpCli( 'eval', 'echo CFPLL_VERSION;' ) );
			expect( text, "the copy's home URL" ).toContain( wpCli( 'option', 'get', 'home' ) );
			expect( text, 'a SHA-256 checksum' ).toMatch( /"[0-9a-f]{64}"/ );
			for ( const [ slug, locale ] of [ [ 'fr', FR ], [ 'ne', NE ] ] ) {
				expect( text, `Polylang language ${ slug }` ).toContain( locale );
			}
			for ( const source of [ ids.company, ids.about, ids.home, ids.story ] ) {
				expect( pairs.some( ( [ , value ] ) => value === source || value === String( source ) ), `source ${ source } by id` ).toBe( true );
			}
			expect( text, 'what run would write: a translated title' ).toContain( 'À propos' );
			expect( text, 'a translated paragraph' ).toContain( 'Notre histoire commence en 1999.' );
			expect( text, 'a term' ).toContain( 'Matières premières' );
			expect( text, "each source's post_modified_gmt" ).toContain( getPost( ids.about ).post_modified.slice( 0, 10 ) );
		} );

		test.fixme( 'TPI-25 export stops on a language mismatch and writes no file', () => {
			trpSettings( { 'url-slugs': { ne_NP: 'np' } } );
			const before = checksum( 'wp' );

			const result = cmd( 'export', `--file=${ BUNDLE }` );

			expect( result.code, result.out ).toBe( 1 );
			expect( result.out ).toContain( 'ne_NP' );
			expect( containerFile( BUNDLE ).exists, 'no file' ).toBe( false );
			expect( checksum( 'wp' ) ).toBe( before );

			trpSettings( { 'url-slugs': { ne_NP: 'ne' } } );
			ok( 'export', `--file=${ BUNDLE }` );
			expect( containerFile( BUNDLE ).exists, 'Control: with matching slugs, the file is written' ).toBe( true );
		} );

		test.fixme( 'TPI-26 apply on a site without TranslatePress data writes what run writes', () => {
			seedDictionary();
			ok( 'export', `--file=${ BUNDLE }` );
			ok( 'run' );
			const byRun = imported( [ ids.company, ids.about, ids.home, ids.story ] );
			expect( translationOf( 'post', ids.about, 'fr' ), 'Control: run imported the fixture' ).toBeGreaterThan( 0 );
			ok( 'undo' );
			expect( translationOf( 'post', ids.about, 'fr' ), 'Control: undo removed it' ).toBe( 0 );
			dropTranslatePress();

			const out = ok( 'apply', BUNDLE );

			expect( imported( [ ids.company, ids.about, ids.home, ids.story ] ), out ).toEqual( byRun );
			expect( wpCli( 'post', 'list', '--post_type=any', '--post_status=any', '--meta_key=_cfpll_tpi_run', '--format=count' ), 'each imported post carries its run' ).not.toBe( '0' );
		} );

		test.fixme( 'TPI-26 apply --dry-run prints the summary and writes nothing', () => {
			seedDictionary();
			ok( 'export', `--file=${ BUNDLE }` );
			const before = checksum( 'wp' );

			const out = ok( 'apply', BUNDLE, '--dry-run' );

			expect( checksum( 'wp' ), 'nothing written' ).toBe( before );
			expect( out, 'a summary that names the language' ).toMatch( /\bfr\b/ );
			ok( 'apply', BUNDLE );
			expect( translationOf( 'post', ids.about, 'fr' ), 'Control: without --dry-run, apply writes' ).toBeGreaterThan( 0 );
		} );

		test.fixme( "TPI-26 apply runs run's checks against the site it writes to", () => {
			seedDictionary();
			ok( 'export', `--file=${ BUNDLE }` );

			polylang( { sync: [ 'taxonomies', 'post_meta' ] } );
			let before = checksum( 'wp' );
			let result = cmd( 'apply', BUNDLE );
			expect( result.code, result.out ).toBe( 1 );
			expect( result.out, 'TPI-03 names the option' ).toContain( 'post_meta' );
			expect( checksum( 'wp' ) ).toBe( before );
			polylang( { sync: [ 'taxonomies' ] } );

			mu( 'tp_active', true );
			try {
				before = checksum( 'wp' );
				result = cmd( 'apply', BUNDLE );
				expect( result.code, `TPI-22: ${ result.out }` ).toBe( 1 );
				expect( checksum( 'wp' ) ).toBe( before );
			} finally {
				mu( 'tp_active', false );
			}

			ok( 'apply', BUNDLE );
			expect( translationOf( 'post', ids.about, 'fr' ), 'Control: with the checks passing, apply writes' ).toBeGreaterThan( 0 );
		} );

		test.fixme( 'TPI-26 a second apply updates in place, and undo removes what apply created', () => {
			seedDictionary();
			ok( 'export', `--file=${ BUNDLE }` );
			ok( 'apply', BUNDLE );
			const fr = frPost( ids.about );
			const count = postCount();

			ok( 'apply', BUNDLE );
			expect( postCount(), 'TPI-18: nothing created' ).toBe( count );
			expect( frPost( ids.about ) ).toBe( fr );

			ok( 'undo' );
			expect( translationOf( 'post', ids.about, 'fr' ), 'TPI-19' ).toBe( 0 );
			expect( wpCli( 'post', 'list', '--post_type=any', '--post_status=any', '--meta_key=_cfpll_tpi_run', '--format=count' ) ).toBe( '0' );
		} );

		test.fixme( 'TPI-27 apply skips and lists sources and terms that changed after the export', async () => {
			seedDictionary();
			const gone = makePost( { post_name: 'gone-post', post_title: 'Gone' } );
			dict( FR, [ { original: 'Gone', translated: 'Parti' } ] );
			ok( 'export', `--file=${ BUNDLE }`, `--ids=${ [ ids.company, ids.about, ids.home, ids.story, gone ].join( ',' ) }` );

			await new Promise( ( resolve ) => setTimeout( resolve, 1100 ) ); // post_modified has one-second resolution.
			wpCli( 'post', 'update', String( ids.about ), '--post_content=Edited on production.' );
			wpCli( 'post', 'update', String( ids.home ), '--post_name=home-renamed' );
			wpCli( 'post', 'delete', String( gone ), '--force' );
			wpCli( 'term', 'delete', 'post_tag', String( ids.wool ) );

			const dry = ok( 'apply', BUNDLE, '--dry-run' );
			for ( const skipped of [ ids.about, ids.home, gone ] ) {
				expect( dry, `--dry-run lists ${ skipped }` ).toContain( String( skipped ) );
			}

			const out = ok( 'apply', BUNDLE );

			expect( translationOf( 'post', ids.about, 'fr' ), 'modified since the export: skipped' ).toBe( 0 );
			expect( translationOf( 'post', ids.home, 'fr' ), 'post_name changed: skipped' ).toBe( 0 );
			expect( out ).toContain( String( ids.about ) );
			expect( out ).toContain( String( ids.home ) );
			expect( out, 'a source that no longer exists is listed' ).toContain( String( gone ) );
			expect( out, 'a term that no longer exists is listed' ).toMatch( new RegExp( `\\b${ ids.wool }\\b|\\bwool\\b` ) );
			expect( out, 'with a reason' ).toMatch( /modified|changed|not exist|missing/i );
			expect( translationOf( 'post', ids.company, 'fr' ), 'the others are applied' ).toBeGreaterThan( 0 );
			expect( translationOf( 'post', ids.story, 'fr' ) ).toBeGreaterThan( 0 );
		} );

		test.fixme( 'TPI-28 @security apply refuses a bundle that fails a check and writes nothing', () => {
			seedDictionary();
			ok( 'export', `--file=${ BUNDLE }` );
			const good = bundleText();
			const json = JSON.parse( good ) as unknown;
			const versionKey = walk( json ).find( ( [ key, value ] ) => /format|version/i.test( key ) && String( value ) === '1' );
			expect( versionKey, 'Fixture: the header holds format version 1' ).toBeDefined();

			const cases: { name: string; text: string; message: RegExp }[] = [
				{ name: 'not JSON', text: good.slice( 0, Math.floor( good.length / 2 ) ), message: /json/i },
				{ name: 'format version 2', text: good.replace( new RegExp( `("${ versionKey![ 0 ] }"\\s*:\\s*)"?1"?` ), '$12' ), message: /version/i },
				{ name: 'checksum', text: good.replace( 'Notre histoire commence en 1999.', 'Notre histoire commence en 2000.' ), message: /checksum/i },
				// The bundle's layout is not pinned, so this change also breaks the checksum; either check may name it.
				{ name: 'excluded meta key', text: good.replace( /"_wp_page_template"\s*:/, '"_edit_lock":"1","_wp_page_template":' ), message: /_edit_lock|checksum/i },
			];
			for ( const c of cases ) {
				putContainerFile( `${ DIR }/bad.json`, c.text );
				const before = checksum( 'wp' );
				const result = cmd( 'apply', `${ DIR }/bad.json` );
				expect( result.code, `${ c.name }: ${ result.out }` ).not.toBe( 0 );
				expect( result.out, `${ c.name }: the message names the check` ).toMatch( c.message );
				expect( checksum( 'wp' ), `${ c.name }: nothing written` ).toBe( before );
			}

			ok( 'apply', BUNDLE );
			expect( translationOf( 'post', ids.about, 'fr' ), 'Control: the valid bundle is applied' ).toBeGreaterThan( 0 );
		} );

		test.fixme( 'TPI-28 @security apply refuses a post type Polylang does not translate on the target site', () => {
			mu( 'book', true );
			polylang( { post_types: [ 'cfpll_e2e_book' ] } );
			const book = makePost( { post_type: 'cfpll_e2e_book', post_name: 'knitting-book', post_title: 'Knitting book' } );
			dict( FR, [ { original: 'Knitting book', translated: 'Livre de tricot' } ] );
			ok( 'export', `--file=${ BUNDLE }`, `--ids=${ book }`, '--post_type=cfpll_e2e_book' );

			polylang( { post_types: [] } );
			const before = checksum( 'wp' );
			const result = cmd( 'apply', BUNDLE );
			expect( result.code, result.out ).not.toBe( 0 );
			expect( result.out ).toContain( 'cfpll_e2e_book' );
			expect( checksum( 'wp' ), 'nothing written' ).toBe( before );

			polylang( { post_types: [ 'cfpll_e2e_book' ] } );
			ok( 'apply', BUNDLE );
			expect( translationOf( 'post', book, 'fr' ), 'Control: translated again, the bundle applies' ).toBeGreaterThan( 0 );
		} );

		test.fixme( 'TPI-28 @security a PHP-serialized string in the bundle reads back as that string', () => {
			const serialized = 'O:8:"stdClass":1:{s:1:"x";s:1:"y";}';
			const id = makePost( { post_name: 'serial', post_title: 'Serial', meta: { cfpll_e2e_raw: serialized } } );
			expect( getPost( id ).meta.cfpll_e2e_raw, 'Fixture: the source holds the string' ).toBe( serialized );
			dict( FR, [ { original: 'Serial', translated: 'Série' } ] );
			ok( 'export', `--file=${ BUNDLE }`, `--ids=${ id }` );

			ok( 'apply', BUNDLE );

			const fr = frPost( id );
			expect( getPost( fr ).meta.cfpll_e2e_raw, 'the same string, not an object' ).toBe( serialized );
			expect( wpCli( 'eval', `var_export( is_string( get_post_meta( ${ fr }, 'cfpll_e2e_raw', true ) ) );` ) ).toBe( 'true' );
		} );
	} );

	test.describe( 'The bundle screen', () => {
		test.beforeEach( () => {
			test.slow(); // Each test also exports, applies and undoes from WP-CLI.
			settings( { modules: { tpi_bundle: true } } );
		} );

		test.fixme( 'TPI-29 the screen validates, shows the dry-run summary and applies the same as WP-CLI', async ( { page } ) => {
			seedDictionary();
			ok( 'export', `--file=${ BUNDLE }` );
			ok( 'apply', BUNDLE );
			const byCli = imported( [ ids.company, ids.about, ids.home, ids.story ] );
			ok( 'undo' );
			expect( translationOf( 'post', ids.about, 'fr' ), 'Control: undo removed the CLI apply' ).toBe( 0 );

			await openScreen( page );
			await upload( page );
			await expect( page.locator( '#wpbody' ), 'the dry-run summary names the language' ).toContainText( /\bfr\b/ );
			expect( translationOf( 'post', ids.about, 'fr' ), 'the summary writes nothing' ).toBe( 0 );
			await page.getByRole( 'button', { name: /^apply/i } ).click();
			await finished();

			expect( imported( [ ids.company, ids.about, ids.home, ids.story ] ) ).toEqual( byCli );
		} );

		test.fixme( 'TPI-29 the dry-run summary lists the sources apply would skip', async ( { page } ) => {
			seedDictionary();
			ok( 'export', `--file=${ BUNDLE }` );
			await new Promise( ( resolve ) => setTimeout( resolve, 1100 ) );
			wpCli( 'post', 'update', String( ids.about ), '--post_content=Edited on production.' );

			await openScreen( page );
			await upload( page );

			await expect( page.locator( '#wpbody' ) ).toContainText( String( ids.about ) );
		} );

		test.describe( 'interrupted', () => {
			// Later batch requests are aborted on purpose, to leave the apply half done.
			// One pattern: Playwright reads an array whose second item is an object (a RegExp is) as [ value, options ].
			test.use( { allowedConsoleErrors: [ /admin-ajax\.php|net::ERR_FAILED|Failed to load resource/ ] } );

			/**
			 * Lets the first batch request through and aborts every later one. `aborted` settles once a batch
			 * request was aborted: unroute only after that, or the next batch can still get through. (It is
			 * wrapped in an object because an async function returning a promise would wait for it.)
			 */
			async function stopAfterOneBatch( page: Page ): Promise< { aborted: Promise< void > } > {
				let batches = 0;
				let aborted: () => void = () => {};
				const abortedOne = new Promise< void >( ( resolve ) => {
					aborted = resolve;
				} );
				await page.route( '**/wp-admin/admin-ajax.php', ( route ) => {
					if ( ( route.request().postData() ?? '' ).includes( 'cfpll_tpi_bundle' ) && ++batches > 1 ) {
						aborted();
						return route.abort();
					}
					return route.continue();
				} );
				return { aborted: abortedOne };
			}

			test.fixme( 'TPI-29 an interrupted apply continues without duplicates, and undo and cancel work', async ( { page } ) => {
				seedDictionary();
				settings( { tpi_bundle: { batch: 1 } } );
				ok( 'export', `--file=${ BUNDLE }` );
				const before = postCount();
				const importedCount = () => Number( wpCli( 'post', 'list', '--post_type=any', '--post_status=any', '--meta_key=_cfpll_tpi_run', '--format=count' ) );
				// What the whole bundle creates, from WP-CLI: the translations into every language the bundle holds.
				ok( 'apply', BUNDLE );
				const total = importedCount();
				const afterCli = postCount();
				expect( total, 'Fixture: the bundle creates more posts than one batch does' ).toBeGreaterThan( 1 );
				ok( 'undo' );
				expect( importedCount(), 'Fixture: undo removed the CLI apply' ).toBe( 0 );

				await openScreen( page );
				await upload( page );
				const stopped = await stopAfterOneBatch( page );
				await page.getByRole( 'button', { name: /^apply/i } ).click();
				await stopped.aborted;
				await expect.poll( importedCount, { timeout: 60_000 } ).toBeGreaterThan( 0 );
				expect( importedCount(), 'Control: one batch of one source does not apply the whole bundle' ).toBeLessThan( total );
				expect( getOption( 'cfpll_tpi_bundle' ), 'Control: the apply is unfinished' ).not.toBeNull();
				await page.unroute( '**/wp-admin/admin-ajax.php' );

				await openScreen( page );
				await page.getByRole( 'button', { name: /continue/i } ).click();
				await finished();

				expect( importedCount(), 'every source once, no duplicate' ).toBe( total );
				expect( postCount(), 'the same posts as the WP-CLI apply' ).toBe( afterCli );
				for ( const source of [ ids.company, ids.about, ids.home, ids.story ] ) {
					frPost( source );
				}

				await openScreen( page );
				await page.getByRole( 'button', { name: /undo/i } ).click();
				await expect.poll( importedCount, { timeout: 60_000 } ).toBe( 0 );
				expect( postCount(), 'undo removes what the screen applied' ).toBe( before );

				await openScreen( page );
				await upload( page );
				const stoppedAgain = await stopAfterOneBatch( page );
				await page.getByRole( 'button', { name: /^apply/i } ).click();
				await stoppedAgain.aborted;
				await expect.poll( importedCount, { timeout: 60_000 } ).toBeGreaterThan( 0 );
				await page.unroute( '**/wp-admin/admin-ajax.php' );
				const applied = importedCount();
				expect( applied, 'Control: the apply is half done' ).toBeLessThan( total );
				await openScreen( page );
				await page.getByRole( 'button', { name: /cancel/i } ).click();
				await expect.poll( () => getOption( 'cfpll_tpi_bundle' ) ).toBeNull();
				expect( wpCli( 'eval', "global $wpdb; echo (int) $wpdb->get_var( \"SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE 'cfpll\\\\_tpi\\\\_bundle%'\" );" ), 'cancel deletes the stored bundle' ).toBe( '0' );
				expect( importedCount(), 'and keeps what was applied' ).toBe( applied );
			} );
		} );

		test.fixme( 'TPI-32 @performance the stored bundle is split into options that are not autoloaded', async ( { page } ) => {
			seedDictionary();
			ok( 'export', `--file=${ BUNDLE }` );

			await openScreen( page );
			await upload( page );

			const state = getOption( 'cfpll_tpi_bundle' );
			expect( state, 'the state is stored' ).not.toBeNull();
			expect( state!.autoload ).not.toMatch( /^(yes|on|auto-on)$/ );
			const chunks = JSON.parse( wpCli( 'eval', "global $wpdb; echo wp_json_encode( $wpdb->get_results( \"SELECT option_name, autoload, LENGTH(option_value) AS bytes FROM {$wpdb->options} WHERE option_name LIKE 'cfpll\\\\_tpi\\\\_bundle\\\\_%'\" ) );" ) ) as { option_name: string; autoload: string; bytes: string }[];
			expect( chunks.length, 'at least one chunk' ).toBeGreaterThan( 0 );
			for ( const chunk of chunks ) {
				expect( chunk.autoload, chunk.option_name ).not.toMatch( /^(yes|on|auto-on)$/ );
				expect( Number( chunk.bytes ), `${ chunk.option_name } is at most 512 KB` ).toBeLessThanOrEqual( 512 * 1024 );
			}
			expect( wpCli( 'eval', "echo (int) count( glob( wp_upload_dir()['basedir'] . '/*bundle*' ) ?: array() );" ), 'the upload is not moved into uploads' ).toBe( '0' );
		} );

		test.fixme( 'TPI-30 @security the screen actions refuse a missing nonce and users without manage_options', async ( { page, baseURL, playwright } ) => {
			seedDictionary();
			ok( 'export', `--file=${ BUNDLE }` );
			const editor = makeUser( 'editor' );
			const editorContext = await playwright.request.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
			try {
				const login = await editorContext.post( '/wp-login.php', {
					form: { log: editor.login, pwd: editor.password, 'wp-submit': 'Log In', redirect_to: '/wp-admin/', testcookie: '1' },
					headers: { Cookie: 'wordpress_test_cookie=WP%20Cookie%20check' },
				} );
				expect( login.ok(), 'Fixture: the editor is logged in' ).toBe( true );

				for ( const step of [ 'upload', 'apply', 'continue', 'undo', 'cancel' ] ) {
					const before = checksum( 'wp' );
					const admin = await page.request.post( '/wp-admin/admin-post.php', { multipart: { action: 'cfpll_tpi_bundle', step, bundle: { name: 'bundle.json', mimeType: 'application/json', buffer: Buffer.from( bundleText(), 'utf8' ) } } } );
					expect( admin.status(), `${ step }: an administrator without a nonce` ).toBe( 403 );
					const ajax = await page.request.post( '/wp-admin/admin-ajax.php', { form: { action: 'cfpll_tpi_bundle', step } } );
					expect( ajax.status(), `${ step }: AJAX without a nonce` ).toBe( 403 );
					const asEditor = await editorContext.post( '/wp-admin/admin-ajax.php', { form: { action: 'cfpll_tpi_bundle', step } } );
					expect( asEditor.status(), `${ step }: an editor` ).toBe( 403 );
					expect( checksum( 'wp' ), `${ step }: nothing written` ).toBe( before );
				}
			} finally {
				await editorContext.dispose();
			}

			await openScreen( page );
			await upload( page );
			await page.getByRole( 'button', { name: /^apply/i } ).click();
			await finished();
			expect( translationOf( 'post', ids.about, 'fr' ), 'Control: the administrator, through the screen and its nonce, writes' ).toBeGreaterThan( 0 );
		} );

		test.fixme( 'TPI-30 @security without unfiltered_html the content is filtered as that user saves it; with it, byte-identical', async ( { page } ) => {
			const content = '<!-- wp:paragraph -->\n<p>Soft wool.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:html -->\n<script>window.cfpllE2e = 1;</script>\n<!-- /wp:html -->';
			const id = makePost( { post_name: 'scripted', post_title: 'Scripted', post_content: content } );
			dict( FR, [ { original: 'Scripted', translated: 'Scripté' }, { original: 'Soft wool.', translated: 'Laine douce.' } ] );
			ok( 'export', `--file=${ BUNDLE }`, `--ids=${ id }` );

			mu( 'no_unfiltered_html', true );
			try {
				await openScreen( page );
				await upload( page );
				await page.getByRole( 'button', { name: /^apply/i } ).click();
				await finished();
				const filtered = getPost( frPost( id ) ).post_content;
				expect( filtered, 'Control: the paragraph is imported' ).toContain( 'Laine douce.' );
				expect( filtered, 'KSES removed the script' ).not.toContain( '<script>' );
			} finally {
				mu( 'no_unfiltered_html', false );
			}

			ok( 'undo' );
			await openScreen( page );
			await upload( page );
			await page.getByRole( 'button', { name: /^apply/i } ).click();
			await finished();
			expect( getPost( frPost( id ) ).post_content, 'with unfiltered_html, the markup is kept' ).toBe( content.replace( 'Soft wool.', 'Laine douce.' ) );
		} );

		test.fixme( 'TPI-31 @coexistence the screen needs the tpi module, and works with POLYLANG_PRO defined', async ( { page } ) => {
			seedDictionary();
			ok( 'export', `--file=${ BUNDLE }` );

			settings( { modules: { tpi: false } } );
			await openScreen( page );
			await expect( page.locator( '#wpbody' ) ).toContainText( /TranslatePress import module must be on/i );
			await expect( page.locator( 'input[type="file"]' ), 'nothing to apply' ).toHaveCount( 0 );
			settings( { modules: { tpi: true } } );

			mu( 'pro', true );
			try {
				await openScreen( page );
				await upload( page );
				await page.getByRole( 'button', { name: /^apply/i } ).click();
				await finished();
				expect( translationOf( 'post', ids.about, 'fr' ), 'applied with POLYLANG_PRO defined' ).toBeGreaterThan( 0 );
			} finally {
				mu( 'pro', false );
			}
		} );
	} );

	test.describe( 'ACF', () => {
		test.beforeEach( () => {
			wpCli( 'plugin', 'activate', 'secure-custom-fields' );
			mu( 'acf_nested', true );
		} );
		test.afterEach( () => {
			mu( 'acf_nested', false );
			wpCli( 'plugin', 'deactivate', 'secure-custom-fields' );
		} );

		test.fixme( 'TPI-33 text in repeater, flexible content and group sub-fields is translated at any depth', () => {
			const id = makePost( {
				post_name: 'nested-fields',
				post_title: 'Nested',
				meta: {
					sections: '2',
					_sections: 'field_cfpll_tpi_sections',
					sections_0_quote: 'Soft wool.',
					_sections_0_quote: 'field_cfpll_tpi_quote',
					sections_1_quote: "We're knitters",
					_sections_1_quote: 'field_cfpll_tpi_quote',
					blocks: [ 'text_block' ],
					_blocks: 'field_cfpll_tpi_blocks',
					blocks_0_body: 'Line one\n\nLine two',
					_blocks_0_body: 'field_cfpll_tpi_body',
					extra: '',
					_extra: 'field_cfpll_tpi_extra',
					extra_note: 'Hand-made.',
					_extra_note: 'field_cfpll_tpi_note',
					extra_items: '1',
					_extra_items: 'field_cfpll_tpi_items',
					extra_items_0_label: 'Blue',
					_extra_items_0_label: 'field_cfpll_tpi_label',
					old_quote: 'Old text',
					gone: 'Gone text',
					_gone: 'field_cfpll_tpi_deleted',
				},
			} );
			dict( FR, [
				{ original: 'Nested', translated: 'Imbriqué' },
				{ original: 'Soft wool.', translated: 'Laine douce.' },
				// TranslatePress keys the text as wptexturize prints it (TPI-06); ACF prints a text field raw.
				{ original: 'We&#8217;re knitters', translated: 'Nous sommes tricoteurs' },
				{ original: 'Line one', translated: 'Ligne un' },
				{ original: 'Line two', translated: 'Ligne deux' },
				{ original: 'Hand-made.', translated: 'Fait main.' },
				{ original: 'Blue', translated: 'Bleu' },
				{ original: 'Old text', translated: 'Ancien texte' },
				{ original: 'Gone text', translated: 'Texte parti' },
			] );

			ok( 'run', `--ids=${ id }` );

			const meta = getPost( frPost( id ) ).meta;
			expect( meta.sections_0_quote, 'repeater > text' ).toBe( 'Laine douce.' );
			expect( meta.sections_1_quote, 'repeater > text, looked up after wptexturize' ).toBe( 'Nous sommes tricoteurs' );
			expect( meta.blocks_0_body, 'flexible > textarea, stored without the <p> wpautop adds' ).toBe( 'Ligne un\n\nLigne deux' );
			expect( meta.extra_note, 'group > WYSIWYG, without <p>' ).toBe( 'Fait main.' );
			expect( meta.extra_items_0_label, 'group > repeater > text' ).toBe( 'Bleu' );
			expect( meta.sections, 'row count copied as stored' ).toBe( '2' );
			expect( meta.extra_items ).toBe( '1' );
			expect( meta.blocks, 'layout list copied as stored' ).toEqual( [ 'text_block' ] );
			expect( meta._sections_1_quote, 'references copied' ).toBe( 'field_cfpll_tpi_quote' );
			expect( meta.old_quote, 'a key with no reference is copied unchanged' ).toBe( 'Old text' );
			expect( meta.gone, 'a reference to no field: copied unchanged' ).toBe( 'Gone text' );
		} );

		test.fixme( 'TPI-34 with the ACF module on, relational values point at the French objects after the run', () => {
			settings( { modules: { acf: true } } );
			polylang( { media_support: 1 } );
			const media = ( name: string, lang: string ) => makePost( { post_type: 'attachment', post_status: 'inherit', post_mime_type: 'image/jpeg', post_name: `${ name }-${ lang }`, post_title: `${ name } ${ lang }`, lang } );
			const hero = { en: media( 'hero', 'en' ), fr: media( 'hero', 'fr' ) };
			const a = { en: media( 'a', 'en' ), fr: media( 'a', 'fr' ) };
			const b = { en: media( 'b', 'en' ), fr: media( 'b', 'fr' ) };
			for ( const group of [ hero, a, b ] ) {
				link( 'post', group );
			}
			const source = makePost( { post_name: 'with-links', post_title: 'Links' } );
			const related = makePost( { post_name: 'related-post', post_title: 'Related' } ); // Created after the post that points at it.
			wpCli( 'post', 'meta', 'update', String( source ), 'hero', String( hero.en ) );
			wpCli( 'post', 'meta', 'update', String( source ), '_hero', 'field_cfpll_tpi_hero' );
			wpCli( 'post', 'meta', 'update', String( source ), 'photos', JSON.stringify( [ String( a.en ), String( b.en ) ] ), '--format=json' );
			wpCli( 'post', 'meta', 'update', String( source ), '_photos', 'field_cfpll_tpi_photos' );
			wpCli( 'post', 'meta', 'update', String( source ), 'related', String( related ) );
			wpCli( 'post', 'meta', 'update', String( source ), '_related', 'field_cfpll_tpi_related' );
			dict( FR, [ { original: 'Links', translated: 'Liens' }, { original: 'Related', translated: 'Associé' } ] );

			ok( 'run', `--ids=${ source },${ related }` );

			const meta = getPost( frPost( source ) ).meta;
			expect( String( meta.hero ), 'image' ).toBe( String( hero.fr ) );
			expect( ( meta.photos as unknown[] ).map( String ), 'gallery' ).toEqual( [ String( a.fr ), String( b.fr ) ] );
			expect( String( meta.related ), 'post object imported after the post that points at it' ).toBe( String( frPost( related ) ) );
		} );

		test.fixme( 'TPI-34 with the ACF module off, relational values are copied and plan counts them', () => {
			settings( { modules: { acf: false } } );
			const source = makePost( { post_name: 'with-links', post_title: 'Links' } );
			const related = makePost( { post_name: 'related-post', post_title: 'Related' } );
			wpCli( 'post', 'meta', 'update', String( source ), 'related', String( related ) );
			wpCli( 'post', 'meta', 'update', String( source ), '_related', 'field_cfpll_tpi_related' );
			dict( FR, [ { original: 'Links', translated: 'Liens' }, { original: 'Related', translated: 'Associé' } ] );

			const plan = ok( 'plan', `--ids=${ source },${ related }` );
			expect( plan, 'plan counts the relational values and names the ACF module' ).toMatch( /relational[\s\S]{0,200}ACF|ACF[\s\S]{0,200}relational/i );
			expect( plan ).toMatch( /\bfr\b[^\n]*\b1\b|\b1\b[^\n]*\bfr\b/ );

			ok( 'run', `--ids=${ source },${ related }` );
			expect( String( getPost( frPost( source ) ).meta.related ), 'copied unchanged (TPI-07)' ).toBe( String( related ) );
		} );
	} );

	test.describe( 'Misses and page chrome', () => {
		test.fixme( 'TPI-35 --misses writes one line per miss with its field path; the bundle holds the same list', () => {
			wpCli( 'plugin', 'activate', 'secure-custom-fields' );
			mu( 'acf_nested', true );
			try {
				const long = `Long paragraph ${ 'x'.repeat( 300 ) } END`;
				const id = makePost( {
					post_name: 'misses',
					post_title: 'Untranslated title',
					post_content: `<!-- wp:paragraph -->\n<p>Translated paragraph.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>${ long }</p>\n<!-- /wp:paragraph -->`,
					meta: { sections: '2', _sections: 'field_cfpll_tpi_sections', sections_0_quote: 'Soft wool.', _sections_0_quote: 'field_cfpll_tpi_quote', sections_1_quote: 'Missing quote', _sections_1_quote: 'field_cfpll_tpi_quote' },
				} );
				dict( FR, [ { original: 'Translated paragraph.', translated: 'Paragraphe traduit.' }, { original: 'Soft wool.', translated: 'Laine douce.' } ] );

				ok( 'run', `--ids=${ id }`, `--misses=${ DIR }/misses.csv` );

				const csv = containerFile( `${ DIR }/misses.csv` ).content;
				const lines = csv.split( '\n' ).filter( ( l ) => l.includes( String( id ) ) && /\bfr\b/.test( l ) );
				const find = ( path: RegExp ) => lines.find( ( l ) => path.test( l ) );
				expect( find( /post_title/ ), 'title' ).toContain( 'Untranslated title' );
				expect( find( /post_content/ ), 'content, with the node position' ).toContain( 'Long paragraph' );
				expect( find( /acf:sections\.1\.quote/ ), 'ACF sub-field path' ).toContain( 'Missing quote' );
				expect( lines.some( ( l ) => l.includes( 'acf:sections.0.quote' ) ), 'a translated field is not a miss' ).toBe( false );
				expect( csv, 'English text cut to 200 characters' ).not.toContain( ' END' );

				ok( 'export', `--file=${ BUNDLE }`, `--ids=${ id }` );
				expect( bundleText(), 'the bundle holds the same list' ).toContain( 'acf:sections.1.quote' );
			} finally {
				mu( 'acf_nested', false );
				wpCli( 'plugin', 'deactivate', 'secure-custom-fields' );
			}
		} );

		test.fixme( 'TPI-36 plan counts the dictionary and gettext strings no imported post uses, and run imports none', () => {
			// Only text the four fixture posts render, so the two rows below are the only chrome rows.
			dict( FR, [
				{ original: 'About us', translated: 'À propos' },
				{ original: 'Company', translated: 'Entreprise' },
				{ original: 'Home', translated: 'Accueil' },
				{ original: 'Our story', translated: 'Notre histoire' },
				{ original: 'Our story begins in 1999.', translated: 'Notre histoire commence en 1999.' },
			] );
			dict( FR, [ { original: 'Free shipping over 50 €', translated: 'Livraison offerte dès 50 €' }, { original: 'Follow us', translated: 'Suivez-nous' } ] );
			gettext( FR, [ { original: 'Read more', translated: 'Lire la suite' }, { original: 'Search', translated: 'Rechercher' }, { original: 'Menu', translated: 'Menu' } ] );

			const plan = ok( 'plan' );

			expect( plan ).toMatch( /page chrome and theme strings, not imported/i );
			const section = plan.slice( plan.search( /page chrome and theme strings, not imported/i ) );
			expect( section, 'fr: 2 dictionary rows no post uses' ).toMatch( /\bfr\w*\b[^\n]*\b2\b/i );
			expect( section, 'fr: 3 gettext rows' ).toMatch( /\bfr\w*\b[^\n]*\b3\b/i );

			ok( 'run' );
			expect( wpCli( 'post', 'list', '--post_type=any', '--post_status=any', '--s=Livraison offerte', '--format=count' ), 'run imports none of them' ).toBe( '0' );
		} );

		test.fixme( 'TPI-39 @security export-strings writes plain pairs per language that run no code', () => {
			const sentinel = "<?php update_option( 'cfpll_e2e_tpi_pwned', 1 ); ?>";
			dict( FR, [
				{ original: 'About us', translated: 'À propos' },
				{ original: 'Footer line', translated: `Pied d'page \\ ?> ${ sentinel }` },
				{ original: 'Step 1', translated: 'Étape 1' },
				{ original: 'Step 2', translated: 'Étape 2' },
			] );
			dict( NE, [ { original: 'Follow us', translated: 'हामीलाई पछ्याउनुहोस्' } ] );
			gettext( FR, [ { original: 'Read more', translated: 'Lire la suite' } ] );
			const before = checksum( 'wp' );

			const result = tpImport( 'export-strings', `--dir=${ DIR }/strings` );

			expect( result.code, result.out ).toBe( 0 );
			expect( checksum( 'wp' ), 'no row written' ).toBe( before );
			for ( const locale of [ FR, NE ] ) {
				const file = containerFile( `${ DIR }/strings/${ locale }.php` );
				expect( file.exists, locale ).toBe( true );
				expect( file.mode, `${ locale }: mode 0600` ).toBe( '600' );
			}
			const read = ( locale: string ) => JSON.parse( wpCli( 'eval', `echo wp_json_encode( include '${ DIR }/strings/${ locale }.php' );` ) ) as Record< string, string >;
			expect( read( FR ), 'exactly the rows plan counts, numbered strings as they are' ).toEqual( {
				'Footer line': `Pied d'page \\ ?> ${ sentinel }`,
				'Step 1': 'Étape 1',
				'Step 2': 'Étape 2',
				'Read more': 'Lire la suite',
			} );
			expect( read( NE ) ).toEqual( { 'Follow us': 'हामीलाई पछ्याउनुहोस्' } );
			expect( getOption( 'cfpll_e2e_tpi_pwned' ), 'including the file ran no code from a translation' ).toBeNull();

			const missing = tpImport( 'export-strings', '--dir=/proc/cfpll-e2e-no-such-dir' );
			expect( missing.code, missing.out ).toBe( 1 );
		} );
	} );

	test.describe( 'verify', () => {
		test.fixme( 'TPI-37 typography-only differences are listed apart and fail only with --strict', () => {
			// TranslatePress prints a stored title raw; WordPress curls its quotes and dashes ("Edge cases" in tp-import.md).
			dict( FR, [ { original: 'About us', translated: "L'atelier - d'ici..." }, { original: 'Company', translated: 'Entreprise' } ] );
			ok( 'run' );
			const fr = frPost( ids.about );

			const loose = cmd( 'verify' );
			expect( loose.code, loose.out ).toBe( 0 );
			expect( loose.out ).toMatch( /typography/i );
			expect( loose.out ).toContain( new URL( getPost( fr ).permalink ).pathname );

			const strict = cmd( 'verify', '--strict' );
			expect( strict.code, strict.out ).toBe( 1 );

			wpCli( 'post', 'update', String( frPost( ids.company ) ), '--post_title=Autre titre' );
			const real = cmd( 'verify' );
			expect( real.code, `Control: another difference still counts. ${ real.out }` ).toBe( 1 );
		} );

		test.fixme( 'TPI-38 @seo verify flags an unreplaced variable in an imported title even when TranslatePress printed it too', () => {
			mu( 'title_var', true );
			try {
				dict( FR, [ { original: 'About us', translated: 'À propos' }, { original: 'Company', translated: 'Entreprise' } ] );
				ok( 'run' );
				const fr = frPost( ids.about );
				const url = new URL( getPost( fr ).permalink ).pathname;
				// run also imports the Nepali translation, which verify checks too: it gets the same title.
				const ne = translationOf( 'post', ids.about, 'ne' );
				expect( ne, 'Fixture: Nepali translation of the About page' ).toBeGreaterThan( 0 );
				const setTitle = ( title: string ) => {
					for ( const id of [ ids.about, fr, ne ] ) {
						wpCli( 'post', 'meta', 'update', String( id ), '_cfpll_e2e_title', title );
					}
				};

				setTitle( 'Laine 5% mérinos | Boutique' );
				const percent = cmd( 'verify' );
				expect( percent.code, `Control: a literal percent sign is not a variable. ${ percent.out }` ).toBe( 0 );

				for ( const variable of [ '%date%', '%%sitename%%' ] ) {
					const title = `À propos ${ variable } Boutique`;
					setTitle( title );
					const flagged = cmd( 'verify' );
					expect( flagged.code, `${ variable }: ${ flagged.out }` ).toBe( 1 );
					expect( flagged.out ).toContain( url );
					expect( flagged.out ).toContain( variable );
				}
			} finally {
				mu( 'title_var', false );
			}
		} );
	} );
} );
