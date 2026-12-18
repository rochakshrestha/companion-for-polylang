import { test, expect } from './fixtures';
import { seoActivate, seoDeactivate, type Page } from './seo-site';
import { hreflangs } from './slug-site';
import {
	checksum,
	dict,
	fixture,
	getOption,
	getPost,
	getTerm,
	link,
	makePost,
	makeTerm,
	mergeOption,
	moduleFiles,
	mu,
	PLUGIN_DIR,
	polylang,
	setOption,
	settings,
	slugs,
	tpImport,
	tpiSetup,
	tpiTeardown,
	translationOf,
	trpSettings,
	wp,
	type TpiIds,
} from './tpi-site';
import { wpCli } from './wp-cli';

/**
 * TP-IMPORT (docs/specs/tp-import.md): `wp cfpll tp-import plan|run|undo|verify` on the wp-env
 * development site. TranslatePress 3.4.2 is installed (.wp-env.json) but never activated; its data
 * is seeded per test by tests/e2e/sites/tpi-setup.php. The import's child process needs committed
 * data, so these criteria cannot run in PHPUnit (its tests run inside a rolled-back transaction).
 *
 * The commands do not depend on the theme, so the tests run in the `block` project only.
 */

const FR = 'fr_FR';
const NE = 'ne_NP';

let ids: TpiIds;

/** Path of an absolute URL of the site. */
function path( url: string ): string {
	const u = new URL( url );
	return u.pathname + u.search;
}

/** The French translation of a post, asserted to exist. */
function frPost( id: number ): number {
	const fr = translationOf( 'post', id, 'fr' );
	expect( fr, `French translation of post ${ id }` ).toBeGreaterThan( 0 );
	return fr;
}

/**
 * Runs a command on the fixture content only: the development site holds other content, which
 * would change the counts and the time a whole-site import takes. Flags that pass `--ids` keep theirs.
 */
function cmd( command: 'plan' | 'run' | 'verify', ...flags: string[] ): { code: number; out: string } {
	const scoped = flags.some( ( f ) => f.startsWith( '--ids=' ) ) ? flags : [ `--ids=${ [ ids.company, ids.about, ids.home, ids.story ].join( ',' ) }`, ...flags ];
	return tpImport( command, ...scoped );
}

/** Runs `run` (on the fixture content unless `--ids` is given) and asserts it succeeds. */
function run( ...flags: string[] ): string {
	const result = cmd( 'run', ...flags );
	expect( result.code, result.out ).toBe( 0 );
	return result.out;
}

/** <title>, og:title, twitter:title and the meta description of a page. */
async function seoHead( page: Page, url: string ): Promise< { title: string; og: string | null; twitter: string | null; description: string | null } > {
	await page.goto( path( url ) );
	const title = await page.title();
	const meta = await page.evaluate( () => {
		const content = ( selector: string ) => document.querySelector( selector )?.getAttribute( 'content' ) ?? null;
		return {
			og: content( 'meta[property="og:title"]' ),
			twitter: content( 'meta[name="twitter:title"]' ),
			description: content( 'meta[name="description"]' ),
		};
	} );
	return { title, ...meta };
}

test.describe( 'TP-IMPORT', () => {
	test.beforeEach( () => {
		test.skip( test.info().project.name !== 'block', 'The import does not depend on the theme: block project only.' );
		ids = tpiSetup();
	} );
	test.afterEach( () => {
		if ( test.info().project.name === 'block' ) {
			tpiTeardown();
		}
	} );

	test.describe( 'Preflight', () => {
		test( 'TPI-01 plan lists languages, counts and blocking problems, and writes nothing', () => {
			dict( FR, [ { original: 'About us', translated: 'À propos' } ] );
			polylang( { sync: [ 'taxonomies', 'post_meta' ] } );
			const before = checksum( 'wp' );

			const { code, out } = cmd( 'plan' );

			expect( code, out ).toBe( 0 );
			expect( out ).toMatch( /fr_FR\b[^\n]*\bfr\b/ );
			expect( out ).toMatch( /ne_NP\b[^\n]*\bne\b/ );
			expect( out, 'pages to translate' ).toMatch( /\bpage\b\D{0,40}\b3\b/ );
			expect( out, 'posts to translate' ).toMatch( /\bpost\b\D{0,40}\b1\b/ );
			expect( out, 'no slug tables: the source slugs are kept' ).toMatch( /slug/i );
			expect( out, 'a kept slug is listed as a URL change' ).toContain( 'about-us' );
			expect( out, 'the TPI-03 problem' ).toContain( 'post_meta' );
			expect( checksum( 'wp' ), 'no row written' ).toBe( before );
		} );

		test( 'TPI-01 plan counts the slug translations per type when the slug tables exist', () => {
			slugs( [
				{ original: 'about-us', type: 'post', language: FR, translated: 'a-propos' },
				{ original: 'our-story', type: 'post', language: FR, translated: 'notre-histoire' },
				{ original: 'raw-materials', type: 'term', language: FR, translated: 'matieres-premieres' },
			] );
			const before = checksum( 'wp' );

			const { code, out } = cmd( 'plan' );

			expect( code, out ).toBe( 0 );
			expect( out ).toMatch( /\bpost\b\D{0,40}\b2\b/ );
			expect( out ).toMatch( /\bterm\b\D{0,40}\b1\b/ );
			expect( checksum( 'wp' ) ).toBe( before );
		} );

		test( 'TPI-02 run stops when a TranslatePress language has no matching Polylang language', () => {
			trpSettings( { 'url-slugs': { ne_NP: 'np' } } );
			const before = checksum( 'wp' );

			const { code, out } = cmd( 'run' );

			expect( code, out ).toBe( 1 );
			expect( out ).toContain( 'ne_NP' );
			expect( out, 'the slug to create' ).toMatch( /\bnp\b/ );
			expect( checksum( 'wp' ), 'nothing written' ).toBe( before );

			trpSettings( { 'url-slugs': { ne_NP: 'ne' } } );
			expect( cmd( 'run' ).code, 'Control: with matching slugs, run succeeds' ).toBe( 0 );
		} );

		test( 'TPI-03 run stops while Polylang syncs custom fields, unless --no-meta', () => {
			dict( FR, [ { original: 'About us', translated: 'À propos' } ] );
			polylang( { sync: [ 'taxonomies', 'post_meta' ] } );
			const before = checksum( 'wp' );

			const { code, out } = cmd( 'run' );

			expect( code, out ).toBe( 1 );
			expect( out ).toContain( 'post_meta' );
			expect( checksum( 'wp' ), 'nothing written' ).toBe( before );

			run( '--no-meta' );
			frPost( ids.about );
		} );
	} );

	test.describe( 'Posts and pages', () => {
		test( 'TPI-04 a translated page keeps the source fields, its parent and its terms', () => {
			dict( FR, [
				{ original: 'About us', translated: 'À propos' },
				{ original: 'Company', translated: 'Entreprise' },
				{ original: 'Our story', translated: 'Notre histoire' },
				{ original: 'Materials', translated: 'Matériaux' },
				{ original: 'Raw materials', translated: 'Matières premières' },
				{ original: 'Wool', translated: 'Laine' },
			] );

			run();

			const en = getPost( ids.about );
			const fr = getPost( frPost( ids.about ) );
			expect( fr.lang ).toBe( 'fr' );
			expect( fr.translations.en, 'same translation group' ).toBe( ids.about );
			expect( fr.post_title ).toBe( 'À propos' );
			for ( const key of [ 'post_type', 'post_status', 'post_author', 'menu_order', 'post_date', 'post_modified' ] as const ) {
				expect( fr[ key ], key ).toBe( en[ key ] );
			}
			expect( fr.meta._wp_page_template ).toBe( 'page-no-title' );
			expect( fr.post_parent, 'the French parent' ).toBe( frPost( ids.company ) );

			const story = getPost( frPost( ids.story ) );
			expect( story.terms.category ).toEqual( [ translationOf( 'term', ids.raw, 'fr' ) ] );
			expect( story.terms.post_tag ).toEqual( [ translationOf( 'term', ids.wool, 'fr' ) ] );
			expect( story.terms.category[ 0 ] ).not.toBe( ids.raw );
		} );

		for ( const name of [ 'paragraphs', 'texturized', 'blocks', 'inline-markup', 'untranslated', 'nbsp-trailing', 'classic', 'multibyte', 'typographic-quotes' ] ) {
			test( `TPI-05 fixture ${ name }: translated text nodes, markup byte-identical`, () => {
				const f = fixture( name );
				const id = makePost( { post_name: `tpi-fixture-${ name }`, post_title: `Fixture ${ name }`, post_content: f.input } );
				dict( FR, [ ...f.dictionary, { original: `Fixture ${ name }`, translated: `Fixture ${ name } FR` } ] );

				run( `--ids=${ id }` );

				expect( getPost( frPost( id ) ).post_content ).toBe( f.expected );
			} );
		}

		test( 'TPI-05 post_excerpt is translated like the content', () => {
			const id = makePost( { post_name: 'tpi-excerpt', post_title: 'Excerpt', post_excerpt: 'Soft wool, spun by hand.' } );
			dict( FR, [
				{ original: 'Excerpt', translated: 'Extrait' },
				{ original: 'Soft wool, spun by hand.', translated: 'Laine douce, filée à la main.' },
			] );

			run( `--ids=${ id }` );

			expect( getPost( frPost( id ) ).post_excerpt ).toBe( 'Laine douce, filée à la main.' );
		} );

		test( 'TPI-06 titles match the dictionary through wptexturize, and typographic quotes are kept', () => {
			const knitters = makePost( { post_name: 'knitters', post_title: "We're knitters" } );
			const yarn = makePost( { post_name: 'yarn', post_title: 'Our yarn' } );
			dict( FR, [
				// TranslatePress 3.4.2 keys the rendered title as wptexturize prints it, numeric entity included.
				{ original: 'We&#8217;re knitters', translated: 'Nous sommes tricoteurs' },
				{ original: 'Our yarn', translated: '„Notre fil“' },
			] );

			run( `--ids=${ knitters },${ yarn }` );

			expect( getPost( frPost( knitters ) ).post_title ).toBe( 'Nous sommes tricoteurs' );
			expect( getPost( frPost( yarn ) ).post_title ).toBe( '„Notre fil“' );
		} );

		test( 'TPI-07 ACF values are imported in their stored format; other custom fields are copied', () => {
			wpCli( 'plugin', 'activate', 'secure-custom-fields' );
			mu( 'acf', true );
			try {
				const id = makePost( {
					post_name: 'tpi-acf',
					post_title: 'Fields',
					meta: {
						notes: 'Line one\nLine two',
						_notes: 'field_cfpll_tpi_notes',
						story: 'Soft wool.',
						_story: 'field_cfpll_tpi_story',
						color: 'blue',
						_edit_last: '1',
						_wp_old_slug: 'old-fields',
						_cfpll_note: 'x',
					},
				} );
				dict( FR, [
					{ original: 'Fields', translated: 'Champs' },
					{ original: 'Line one', translated: 'Ligne un' },
					{ original: 'Line two', translated: 'Ligne deux' },
					{ original: 'Soft wool.', translated: 'Laine douce.' },
				] );

				run( `--ids=${ id }` );

				const meta = getPost( frPost( id ) ).meta;
				expect( meta.notes, 'textarea: no <br> added' ).toBe( 'Ligne un\nLigne deux' );
				expect( meta.story, 'WYSIWYG: no <p> added' ).toBe( 'Laine douce.' );
				expect( meta._notes ).toBe( 'field_cfpll_tpi_notes' );
				expect( meta.color, 'other custom fields are copied' ).toBe( 'blue' );
				for ( const key of [ '_edit_last', '_wp_old_slug', '_cfpll_note' ] ) {
					expect( meta[ key ], key ).toBeUndefined();
				}
			} finally {
				mu( 'acf', false );
				wpCli( 'plugin', 'deactivate', 'secure-custom-fields' );
			}
		} );

		test( 'TPI-08 @seo Rank Math title and description are imported as literals', () => {
			seoActivate( 'rankmath' );
			try {
				// Rank Math keeps its options when uninstalled: TPI-10 leaves "Capitalize titles" on.
				mergeOption( 'rank-math-options-titles', { capitalize_titles: 'off', title_separator: '»', pt_post_title: '%title% %sep% %sitename%' } );
				setOption( 'blogname', 'Shop' );
				const id = makePost( { post_name: 'yarn-guide', post_title: 'Yarn guide', meta: { rank_math_description: 'Hand-made wool.' } } );
				dict( FR, [
					{ original: 'Yarn guide', translated: 'Guide des fils' },
					{ original: 'Yarn guide » Shop', translated: 'Guide des fils » Boutique' },
					{ original: 'Hand-made wool.', translated: 'Laine faite main.' },
				] );

				run( `--ids=${ id }` );

				const meta = getPost( frPost( id ) ).meta;
				expect( meta.rank_math_title ).toBe( 'Guide des fils » Boutique' );
				expect( meta.rank_math_description ).toBe( 'Laine faite main.' );
			} finally {
				seoDeactivate( 'rankmath' );
			}
		} );

		test( 'TPI-08 @seo Yoast SEO title and description are imported as literals', () => {
			seoActivate( 'yoast' );
			try {
				mergeOption( 'wpseo_titles', { separator: 'sc-raquo', 'title-post': '%%title%% %%sep%% %%sitename%%' } );
				setOption( 'blogname', 'Shop' );
				const id = makePost( { post_name: 'yarn-guide', post_title: 'Yarn guide', meta: { _yoast_wpseo_metadesc: 'Hand-made wool.' } } );
				dict( FR, [
					{ original: 'Yarn guide', translated: 'Guide des fils' },
					{ original: 'Yarn guide » Shop', translated: 'Guide des fils » Boutique' },
					{ original: 'Hand-made wool.', translated: 'Laine faite main.' },
				] );

				run( `--ids=${ id }` );

				const meta = getPost( frPost( id ) ).meta;
				expect( meta._yoast_wpseo_title ).toBe( 'Guide des fils » Boutique' );
				expect( meta._yoast_wpseo_metadesc ).toBe( 'Laine faite main.' );
			} finally {
				seoDeactivate( 'yoast' );
			}
		} );

		test( 'TPI-09 a field without a translation keeps the English value and is counted as a miss', () => {
			dict( FR, [ { original: 'Our story', translated: 'Notre histoire' } ] );

			const out = run( `--ids=${ ids.story }` );

			const fr = getPost( frPost( ids.story ) );
			expect( fr.post_title ).toBe( 'Notre histoire' );
			expect( fr.post_content, 'untranslated content stays English' ).toBe( getPost( ids.story ).post_content );
			expect( out, 'the summary counts the misses' ).toMatch( /miss/i );
			expect( out ).toContain( String( ids.story ) );
		} );

		test( 'TPI-10 @seo imported Rank Math titles and descriptions print literally', async ( { page } ) => {
			// Installs Rank Math from wordpress.org, then renders seven pages: longer than the default 30 s.
			test.slow();
			seoActivate( 'rankmath' );
			try {
				mergeOption( 'rank-math-options-titles', { capitalize_titles: 'on', title_separator: '|', pt_post_title: '%title% %sep% %sitename%' } );
				setOption( 'blogname', 'Boutique' );
				const en = makePost( { post_name: 'merino', post_title: 'Merino', meta: { rank_math_title: 'our wool 5% merino | Boutique' } } );
				const fr = makePost( {
					post_name: 'merinos',
					post_title: 'Mérinos',
					lang: 'fr',
					meta: { _cfpll_tpi_run: '1', rank_math_title: 'Notre laine 5% mérinos | Boutique', rank_math_description: 'Droits de 5% et TVA de 13%' },
				} );
				const variable = makePost( {
					post_name: 'variable',
					post_title: 'notre titre variable',
					lang: 'fr',
					meta: { _cfpll_tpi_run: '1', rank_math_title: '%title% | Boutique' },
				} );
				link( 'post', { en, fr } );

				const literal = await seoHead( page, getPost( fr ).permalink );
				expect( literal.title ).toBe( 'Notre laine 5% mérinos | Boutique' );
				expect( literal.og ).toBe( 'Notre laine 5% mérinos | Boutique' );
				expect( literal.twitter ).toBe( 'Notre laine 5% mérinos | Boutique' );
				expect( literal.description ).toBe( 'Droits de 5% et TVA de 13%' );
				const enOn = await seoHead( page, getPost( en ).permalink );
				const variableOn = await seoHead( page, getPost( variable ).permalink );

				settings( { tpi: { literal_seo: false } } );
				const off = await seoHead( page, getPost( fr ).permalink );
				expect( off.title, 'Control: without literal_seo, Rank Math changes the title' ).not.toBe( literal.title );
				expect( await seoHead( page, getPost( en ).permalink ), 'a post without _cfpll_tpi_run is left to Rank Math' ).toEqual( enOn );
				expect( await seoHead( page, getPost( variable ).permalink ), 'a value with a variable is left to Rank Math' ).toEqual( variableOn );
			} finally {
				seoDeactivate( 'rankmath' );
			}
		} );
	} );

	test.describe( 'Terms', () => {
		test( 'TPI-11 a category gets its TranslatePress slug, name and French parent', () => {
			slugs( [
				{ original: 'raw-materials', type: 'term', language: FR, translated: 'matieres-premieres' },
				{ original: 'materials', type: 'term', language: FR, translated: 'materiaux' },
			] );
			dict( FR, [
				{ original: 'Raw materials', translated: 'Matières premières' },
				{ original: 'Materials', translated: 'Matériaux' },
			] );

			run();

			const fr = getTerm( translationOf( 'term', ids.raw, 'fr' ) );
			expect( fr.slug ).toBe( 'matieres-premieres' );
			expect( fr.name ).toBe( 'Matières premières' );
			expect( fr.lang ).toBe( 'fr' );
			expect( fr.translations.en ).toBe( ids.raw );
			expect( fr.parent, 'the French parent' ).toBe( translationOf( 'term', ids.materials, 'fr' ) );
		} );

		test( 'TPI-11 a term Polylang already created is reused and renamed', () => {
			const existing = makeTerm( { taxonomy: 'category', name: 'Raw materials', slug: 'raw-materials-fr', lang: 'fr' } );
			link( 'term', { en: ids.raw, fr: existing } );
			slugs( [ { original: 'raw-materials', type: 'term', language: FR, translated: 'matieres-premieres' } ] );
			dict( FR, [ { original: 'Raw materials', translated: 'Matières premières' } ] );

			run();

			expect( translationOf( 'term', ids.raw, 'fr' ), 'not duplicated' ).toBe( existing );
			const fr = getTerm( existing );
			expect( fr.slug ).toBe( 'matieres-premieres' );
			expect( fr.name ).toBe( 'Matières premières' );
		} );

		test( 'TPI-11 without a TranslatePress slug and with share_slugs off, the term gets the -fr slug, listed by plan', () => {
			settings( { slug: { share_slugs: false } } );
			dict( FR, [ { original: 'Raw materials', translated: 'Matières premières' } ] );

			const plan = cmd( 'plan' );
			expect( plan.code, plan.out ).toBe( 0 );
			expect( plan.out, 'listed as a URL change' ).toContain( 'raw-materials-fr' );

			run();

			expect( getTerm( translationOf( 'term', ids.raw, 'fr' ) ).slug ).toBe( 'raw-materials-fr' );
		} );
	} );

	test.describe( 'Slugs and URLs', () => {
		test( 'TPI-12 @seo a slug over 200 bytes keeps the source slug and its old address answers 301', async ( { request } ) => {
			const long = `${ 'é'.repeat( 30 ) }-chaise-longue-en-laine`;
			const encoded = encodeURIComponent( long ).toLowerCase();
			expect( encoded.length, 'fixture: over 200 bytes' ).toBeGreaterThan( 200 );
			slugs( [ { original: 'our-story', type: 'post', language: FR, translated: long } ] );
			dict( FR, [ { original: 'Our story', translated: 'Notre histoire' } ] );

			run( `--ids=${ ids.story }` );

			const fr = getPost( frPost( ids.story ) );
			expect( fr.post_name ).toBe( 'our-story' );
			expect( fr.meta._cfpll_tpi_legacy_slug ).toBe( encoded );
			const response = await request.get( `/fr/${ encoded }/`, { maxRedirects: 0 } );
			expect( response.status() ).toBe( 301 );
			expect( response.headers().location ).toBe( fr.permalink );
		} );

		test( 'TPI-13 @seo the translated pagination word is stored and answers 301', async ( { request } ) => {
			slugs( [
				{ original: 'page', type: 'other', language: FR, translated: 'pagina' },
				{ original: 'page', type: 'other', language: NE, translated: 'prishtha' },
			] );

			run();

			expect( getOption< Record< string, string > >( 'cfpll_tpi_pagination' )?.value ).toEqual( { fr: 'pagina', ne: 'prishtha' } );
			const response = await request.get( '/fr/blog/pagina/2/?x=1', { maxRedirects: 0 } );
			expect( response.status() ).toBe( 301 );
			expect( path( response.headers().location ?? '' ) ).toBe( '/fr/blog/page/2/?x=1' );
		} );

		test( 'TPI-14 @seo the French front page answers at /fr/, and plan blocks while redirect_lang is off', async ( { request } ) => {
			dict( FR, [
				{ original: 'Home', translated: 'Accueil' },
				{ original: 'Welcome', translated: 'Bienvenue' },
			] );

			run();

			const response = await request.get( '/fr/' );
			expect( response.status() ).toBe( 200 );
			expect( await response.text() ).toContain( 'Bienvenue' );

			polylang( { redirect_lang: 0 } );
			// Polylang's options object stores it as false: compare with what is stored before plan.
			const off = getOption< Record< string, unknown > >( 'polylang' )?.value.redirect_lang;
			expect( off, 'fixture: redirect_lang is off' ).toBeFalsy();
			const plan = cmd( 'plan' );
			expect( plan.out ).toContain( 'redirect_lang' );
			expect( getOption< Record< string, unknown > >( 'polylang' )?.value.redirect_lang, 'Polylang options are never changed' ).toBe( off );
		} );

		test( 'TPI-15 translated bases go to SLUG, existing entries are kept, rules are flushed once', async ( { request } ) => {
			settings( { slug: { bases: { 'taxonomy:post_tag': { fr: 'etiquette' } } } } );
			slugs( [ { original: 'category', type: 'taxonomy', language: FR, translated: 'categorie' } ] );
			await request.get( '/' ); // Builds the rewrite rules before counting.
			mu( 'rewrites', true );

			run();

			const bases = getOption< { slug: { bases: Record< string, Record< string, string > > } } >( 'cfpll_settings' )?.value.slug.bases;
			expect( bases?.[ 'taxonomy:category' ] ).toEqual( { fr: 'categorie' } );
			expect( bases?.[ 'taxonomy:post_tag' ], 'existing entries are kept' ).toEqual( { fr: 'etiquette' } );
			// Options come back as strings ("1").
			expect( Number( getOption< number | string >( 'cfpll_e2e_tpi_rewrites' )?.value ), 'rewrite rules generated once' ).toBe( 1 );
		} );

		test( 'TPI-15 with SLUG off, plan lists the translated bases as URL changes', () => {
			settings( { modules: { slug: false } } );
			slugs( [ { original: 'category', type: 'taxonomy', language: FR, translated: 'categorie' } ] );

			const plan = cmd( 'plan' );

			expect( plan.code, plan.out ).toBe( 0 );
			expect( plan.out ).toContain( 'categorie' );
		} );

		test( 'TPI-16 a slug used by another language is shared with share_slugs on', () => {
			const english = makePost( { post_name: 'laine', post_title: 'Laine yarn' } );
			slugs( [ { original: 'our-story', type: 'post', language: FR, translated: 'laine' } ] );
			dict( FR, [ { original: 'Our story', translated: 'Notre histoire' } ] );

			run( `--ids=${ ids.story }` );

			expect( getPost( frPost( ids.story ) ).post_name ).toBe( 'laine' );
			expect( getPost( english ).post_name ).toBe( 'laine' );
		} );

		test( 'TPI-16 with share_slugs off, the slug is made unique and the old address answers 301', async ( { request } ) => {
			settings( { slug: { share_slugs: false } } );
			makePost( { post_name: 'laine', post_title: 'Laine yarn' } );
			slugs( [ { original: 'our-story', type: 'post', language: FR, translated: 'laine' } ] );
			dict( FR, [ { original: 'Our story', translated: 'Notre histoire' } ] );

			run( `--ids=${ ids.story }` );

			const fr = getPost( frPost( ids.story ) );
			expect( fr.post_name ).not.toBe( 'laine' );
			expect( fr.meta._cfpll_tpi_legacy_slug ).toBe( 'laine' );
			const response = await request.get( '/fr/laine/', { maxRedirects: 0 } );
			expect( response.status() ).toBe( 301 );
			expect( response.headers().location ).toBe( fr.permalink );
		} );

		test( 'TPI-17 @seo hreflang_regions adds the region variants to the one hreflang set', async ( { page } ) => {
			settings( { tpi: { hreflang_regions: true }, slug: { x_default: 'default_language' } } );
			dict( FR, [ { original: 'About us', translated: 'À propos' }, { original: 'Company', translated: 'Entreprise' } ] );
			dict( NE, [ { original: 'About us', translated: 'हाम्रो बारेमा' }, { original: 'Company', translated: 'कम्पनी' } ] );

			run();

			const english = getPost( ids.about ).permalink;
			const pages = [ english, getPost( frPost( ids.about ) ).permalink, getPost( translationOf( 'post', ids.about, 'ne' ) ).permalink ];
			for ( const url of pages ) {
				await page.goto( path( url ) );
				const set = await hreflangs( page );
				expect( Object.keys( set ).sort(), url ).toEqual( [ 'en', 'en-US', 'fr', 'fr-FR', 'ne', 'ne-NP', 'x-default' ] );
				for ( const [ lang, hrefs ] of Object.entries( set ) ) {
					expect( hrefs, `${ url }: one ${ lang }` ).toHaveLength( 1 );
				}
				expect( set[ 'x-default' ][ 0 ] ).toBe( english );
				expect( set[ 'en-US' ][ 0 ] ).toBe( set.en[ 0 ] );
			}

			settings( { tpi: { hreflang_regions: false } } );
			await page.goto( path( english ) );
			expect( Object.keys( await hreflangs( page ) ).sort(), 'setting off: the set is unchanged' ).toEqual( [ 'en', 'fr', 'ne', 'x-default' ] );
		} );
	} );

	test.describe( 'Re-runs, undo, verify', () => {
		test( 'TPI-18 a second run updates in place and skips translations edited since', async () => {
			dict( FR, [ { original: 'About us', translated: 'À propos' } ] );
			run();
			const fr = frPost( ids.about );
			const count = () => wpCli( 'post', 'list', '--post_type=page,post', '--post_status=any', '--format=count' );
			const before = count();

			dict( FR, [ { original: 'About us', translated: 'À propos de nous' } ], true );
			run();
			expect( count(), 'no post created' ).toBe( before );
			expect( frPost( ids.about ), 'updated in place' ).toBe( fr );
			expect( getPost( fr ).post_title ).toBe( 'À propos de nous' );

			await new Promise( ( resolve ) => setTimeout( resolve, 1100 ) ); // post_modified has one-second resolution.
			wpCli( 'post', 'update', String( fr ), '--post_title=Édité à la main' );
			dict( FR, [ { original: 'About us', translated: 'Qui sommes-nous' } ], true );
			const out = run();
			expect( getPost( fr ).post_title, 'an edited translation is skipped' ).toBe( 'Édité à la main' );
			expect( out, 'and listed' ).toContain( String( fr ) );

			run( '--overwrite-edited' );
			expect( getPost( fr ).post_title ).toBe( 'Qui sommes-nous' );
		} );

		test( 'TPI-19 undo removes only what the run created', () => {
			const manual = makePost( { post_name: 'notre-histoire-manuelle', post_title: 'Notre histoire (manuelle)', lang: 'fr' } );
			link( 'post', { en: ids.story, fr: manual } );
			dict( FR, [
				{ original: 'About us', translated: 'À propos' },
				{ original: 'Raw materials', translated: 'Matières premières' },
			] );
			const enAbout = getPost( ids.about );
			const trp = checksum( 'trp' );
			run();
			const fr = frPost( ids.about );
			expect( translationOf( 'term', ids.raw, 'fr' ), 'Control: a term was imported' ).toBeGreaterThan( 0 );

			const undo = tpImport( 'undo' );

			expect( undo.code, undo.out ).toBe( 0 );
			expect( translationOf( 'post', ids.about, 'fr' ) ).toBe( 0 );
			expect( wp( 'post', 'get', String( fr ) ).code, 'the imported post is deleted' ).not.toBe( 0 );
			expect( translationOf( 'term', ids.raw, 'fr' ) ).toBe( 0 );
			expect( wpCli( 'post', 'list', '--post_type=any', '--post_status=any', '--meta_key=_cfpll_tpi_run', '--format=count' ) ).toBe( '0' );
			expect( translationOf( 'post', ids.story, 'fr' ), 'the earlier French translation stays' ).toBe( manual );
			expect( getPost( ids.about ) ).toEqual( enAbout );
			expect( checksum( 'trp' ), "TranslatePress's data is unchanged" ).toBe( trp );
		} );

		test( 'TPI-20 @seo verify passes when the pages match and prints each difference', () => {
			dict( FR, [ { original: 'About us', translated: 'À propos' }, { original: 'Company', translated: 'Entreprise' } ] );
			run();

			const same = cmd( 'verify' );
			expect( same.code, same.out ).toBe( 0 );

			const fr = frPost( ids.about );
			wpCli( 'post', 'update', String( fr ), '--post_title=Autre titre' );
			const differs = cmd( 'verify' );

			expect( differs.code, differs.out ).toBe( 1 );
			expect( differs.out ).toContain( path( getPost( fr ).permalink ) );
			expect( differs.out ).toMatch( /title/i );
		} );

		test.fixme( 'TPI-59 @seo the TranslatePress render shows the source post after the import, not the imported translation', () => {
			dict( FR, [
				{ original: 'About us', translated: 'À propos' },
				{ original: 'Company', translated: 'Entreprise' },
				{ original: 'Who we are.', translated: 'Qui sommes-nous.' },
				{ original: 'Our story', translated: 'Notre histoire' },
				{ original: 'Our story begins in 1999.', translated: 'Notre histoire commence en 1999.' },
			] );
			slugs( [
				{ original: 'about-us', type: 'post', language: FR, translated: 'a-propos' },
				{ original: 'company', type: 'other', language: FR, translated: 'entreprise' },
			] );
			run();

			const story = frPost( ids.story );
			expect( getPost( story ).post_title, 'Control: run imported the translated title' ).toBe( 'Notre histoire' );
			expect( new URL( getPost( story ).permalink ).pathname, 'Control: the post keeps its shared source slug' ).toBe( '/fr/our-story/' );
			const same = cmd( 'verify' );
			expect( same.code, same.out ).toBe( 0 );

			// Make the imported translation win the shared-slug query and edit it. The TranslatePress
			// render must hide it (TPI-59), so its title still comes from the source post and the dictionary.
			wpCli( 'post', 'update', String( story ), '--post_title=Autre titre', '--post_date=2024-03-02 00:00:00', '--post_date_gmt=2024-03-02 00:00:00' );
			const differs = cmd( 'verify' );
			expect( differs.code, differs.out ).toBe( 1 );
			expect( differs.out ).toContain( path( getPost( story ).permalink ) );
			expect( differs.out ).toMatch( /\/fr\/our-story\/ title: TranslatePress "Our story/ );
			expect( differs.out, 'TranslatePress did not render the edited imported translation' ).not.toMatch( /\/fr\/our-story\/ title: TranslatePress "Autre titre/ );
		} );
	} );

	test.describe( 'Safety, coexistence, cost', () => {
		test( 'TPI-21 @security a direct request for a module file ends without output or side effects', async ( { request } ) => {
			const files = moduleFiles();
			const context = files.find( ( f ) => f.endsWith( '/tp-context.php' ) );
			expect( context, 'tp-context.php exists' ).toBeDefined();
			const before = checksum( 'wp' );

			for ( const file of files ) {
				const response = await request.get( `/wp-content/plugins/companion-for-polylang/${ file }` );
				expect( ( await response.text() ).trim(), file ).toBe( '' );
			}

			expect( checksum( 'wp' ), 'no side effects' ).toBe( before );
			const swapped = wp( `--require=${ PLUGIN_DIR }/${ context }`, 'option', 'get', 'active_plugins', '--format=var_export' ); // JSON would escape the slashes.
			expect( swapped.out, 'Control: run through WP-CLI, it swaps the plugins' ).toContain( 'translatepress-multilingual/index.php' );
			expect( swapped.out ).not.toContain( 'polylang/polylang.php' );
		} );

		test( 'TPI-22 @coexistence write commands stop while TranslatePress is active next to Polylang', () => {
			dict( FR, [ { original: 'About us', translated: 'À propos' } ] );
			mu( 'tp_active', true );
			try {
				const before = checksum( 'wp' );
				for ( const command of [ 'run', 'undo' ] as const ) {
					const result = command === 'run' ? cmd( command ) : tpImport( command );
					expect( result.code, `${ command }: ${ result.out }` ).toBe( 1 );
				}
				expect( checksum( 'wp' ), 'nothing written' ).toBe( before );
			} finally {
				mu( 'tp_active', false );
			}
			run();
			frPost( ids.about );
		} );

		test( "TPI-22 @coexistence a run leaves TranslatePress's tables and settings byte-identical", () => {
			dict( FR, [ { original: 'About us', translated: 'À propos' }, { original: 'Raw materials', translated: 'Matières premières' } ] );
			slugs( [ { original: 'about-us', type: 'post', language: FR, translated: 'a-propos' }, { original: 'page', type: 'other', language: FR, translated: 'pagina' } ] );
			const before = checksum( 'trp' );

			run();

			frPost( ids.about );
			expect( checksum( 'trp' ) ).toBe( before );
		} );

		test( 'TPI-23 @coexistence with POLYLANG_PRO defined the import runs and plan lists what SLUG cannot keep', () => {
			slugs( [ { original: 'category', type: 'taxonomy', language: FR, translated: 'categorie' } ] );
			dict( FR, [ { original: 'Our story', translated: 'Notre histoire' } ] );
			mu( 'pro', true );
			try {
				const plan = cmd( 'plan' );
				expect( plan.code, plan.out ).toBe( 0 );
				expect( plan.out, 'the translated base is a URL change' ).toContain( 'categorie' );
				expect( plan.out, 'the shared slug is a URL change' ).toContain( 'our-story' );

				run();
				frPost( ids.story );
			} finally {
				mu( 'pro', false );
			}
		} );

		test( 'TPI-24 @performance the pagination option is autoloaded and under 1 KB', () => {
			slugs( [
				{ original: 'page', type: 'other', language: FR, translated: 'pagina' },
				{ original: 'page', type: 'other', language: NE, translated: 'prishtha' },
			] );

			run();

			const option = getOption< Record< string, string > >( 'cfpll_tpi_pagination' );
			expect( option?.value ).toEqual( { fr: 'pagina', ne: 'prishtha' } );
			expect( option?.autoload ).toMatch( /^(yes|on|auto-on|auto)$/ );
			expect( option?.bytes ).toBeLessThan( 1024 );
		} );
	} );
} );
