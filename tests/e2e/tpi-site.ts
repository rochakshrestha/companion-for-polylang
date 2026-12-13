import { spawnSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { WP_ENV_BIN, wpCli } from './wp-cli';

/**
 * Helpers for tests/e2e/tp-import.spec.ts (docs/specs/tp-import.md): the TP-IMPORT fixture site,
 * built by tests/e2e/sites/tpi-setup.php through WP-CLI, and the module's `wp cfpll tp-import`
 * commands with their exit code and whole output.
 */

const SETUP = '/var/www/html/wp-content/plugins/companion-for-polylang/tests/e2e/sites/tpi-setup.php';

/** The plugin folder as the site sees it. */
export const PLUGIN_DIR = '/var/www/html/wp-content/plugins/companion-for-polylang';

/** Ids of the content `setup` creates. */
export type TpiIds = {
	materials: number;
	raw: number;
	wool: number;
	company: number;
	about: number;
	home: number;
	story: number;
};

/** A dictionary row; status defaults to 2 (human reviewed), block_type to 0. */
export type DictRow = { original: string; translated: string; status?: number; block_type?: number };

/** A slug translation row of the SEO Pack tables; status defaults to 2. */
export type SlugRow = { original: string; type: 'post' | 'term' | 'taxonomy' | 'post-type-base' | 'other'; language: string; translated: string; status?: number };

/** A post as `get_post` prints it. */
export type TpiPost = {
	ID: number;
	post_title: string;
	post_name: string;
	post_type: string;
	post_status: string;
	post_author: string;
	post_content: string;
	post_excerpt: string;
	post_parent: number;
	menu_order: number;
	post_date: string;
	post_modified: string;
	meta: Record< string, unknown >;
	lang: string | false;
	translations: Record< string, number >;
	terms: Record< string, number[] >;
	permalink: string;
};

/** A term as `get_term` prints it. */
export type TpiTerm = {
	term_id: number;
	name: string;
	slug: string;
	parent: number;
	taxonomy: string;
	lang: string | false;
	translations: Record< string, number >;
	link: string;
};

function b64( value: unknown ): string {
	return Buffer.from( JSON.stringify( value ), 'utf8' ).toString( 'base64' );
}

/** Runs a tpi-setup.php command and returns its line of output. */
export function tpiSite( command: string, data?: unknown, flag?: string ): string {
	const args = [ 'eval-file', SETUP, command ];
	if ( data !== undefined ) {
		args.push( typeof data === 'string' || typeof data === 'number' ? String( data ) : b64( data ) );
	}
	if ( flag !== undefined ) {
		args.push( flag );
	}
	return wpCli( ...args );
}

/** Runs a tpi-setup.php command that prints "ok". */
export function tpiDo( command: string, data?: unknown, flag?: string ): void {
	const out = tpiSite( command, data, flag );
	if ( out !== 'ok' ) {
		throw new Error( `tpi-setup.php ${ command }: ${ out }` );
	}
}

/** Runs a tpi-setup.php command that prints JSON. */
export function tpiJson< T >( command: string, data?: unknown ): T {
	return JSON.parse( tpiSite( command, data ) ) as T;
}

/** The TranslatePress context of tests/e2e/sites/tpi-tp-context.php. */
const TP_CONTEXT = `${ PLUGIN_DIR }/tests/e2e/sites/tpi-tp-context.php`;

/**
 * Builds the fixture site and returns its content ids. TranslatePress then creates its own tables
 * and options in its context, as on a site that ran it. It takes two loads to settle: the first
 * stores `trp_plugin_version`, the second runs the upgrade checks that version enables. After that,
 * loading TranslatePress again changes no row (checked against 3.4.2), so a command's TranslatePress
 * child process starts from a settled site.
 */
export function tpiSetup(): TpiIds {
	const ids = tpiJson< TpiIds >( 'setup' );
	for ( let load = 0; load < 2; load++ ) {
		const out = wpCli( `--require=${ TP_CONTEXT }`, 'eval-file', SETUP, 'tp_state' );
		if ( out !== 'ok' ) {
			throw new Error( `tpi-setup.php tp_state: ${ out }` );
		}
	}
	return ids;
}

/** Removes the fixture site, imported objects included. */
export function tpiTeardown(): void {
	tpiDo( 'teardown' );
}

/** Adds dictionary rows for a translation locale (fr_FR, ne_NP); `replace` first deletes rows with the same originals. */
export function dict( locale: string, rows: DictRow[], replace = false ): void {
	tpiDo( 'dict', { locale, rows, replace } );
}

/** Adds slug translations, creating the SEO Pack slug tables. */
export function slugs( rows: SlugRow[] ): void {
	tpiDo( 'slugs', rows );
}

/** Creates a post (English unless `lang` is given) and returns its id. */
export function makePost( data: Record< string, unknown > ): number {
	return Number( tpiSite( 'post', data ) );
}

/** Creates a term and returns its id. */
export function makeTerm( data: { taxonomy: string; name: string; slug: string; parent?: number; lang?: string } ): number {
	return Number( tpiSite( 'term', data ) );
}

/** Saves a translation group. */
export function link( kind: 'post' | 'term', ids: Record< string, number > ): void {
	tpiDo( 'link', { kind, ids } );
}

export function getPost( id: number ): TpiPost {
	return tpiJson< TpiPost >( 'get_post', id );
}

export function getTerm( id: number ): TpiTerm {
	return tpiJson< TpiTerm >( 'get_term', id );
}

/** The id of an object's translation, or 0. */
export function translationOf( kind: 'post' | 'term', id: number, lang: string ): number {
	return Number( tpiSite( 'translation', { kind, id, lang } ) );
}

/** md5 of the WordPress content tables and options, or of TranslatePress's tables and settings. */
export function checksum( scope: 'wp' | 'trp' ): string {
	return tpiSite( 'checksum', scope );
}

export function polylang( options: Record< string, unknown > ): void {
	tpiDo( 'polylang', options );
}

/** Merges into `cfpll_settings`. */
export function settings( changes: Record< string, unknown > ): void {
	tpiDo( 'settings', changes );
}

/** Merges into `trp_settings`. */
export function trpSettings( changes: Record< string, unknown > ): void {
	tpiDo( 'trp', changes );
}

/** Sets (or, with null, deletes) an option. */
export function setOption( name: string, value: unknown ): void {
	tpiDo( 'option', { name, value } );
}

export function getOption< T >( name: string ): { value: T; autoload: string; bytes: number } | null {
	return tpiJson( 'option_get', name );
}

/** Installs or removes one of tpi-setup.php's must-use plugins. */
export function mu( name: 'tp_active' | 'pro' | 'rewrites' | 'acf' | 'acf_nested' | 'no_unfiltered_html' | 'book' | 'title_var', on: boolean ): void {
	tpiDo( 'mu', name, on ? '1' : '0' );
}

/** PHP files of the folder that holds tp-context.php, relative to the plugin. */
export function moduleFiles(): string[] {
	return tpiJson< string[] >( 'module_files' );
}

/** Runs WP-CLI and returns its exit code and whole output (stdout, then stderr). */
export function wp( ...args: string[] ): { code: number; out: string } {
	const result = spawnSync( process.execPath, [ WP_ENV_BIN, 'run', 'cli', 'wp', ...args ], { encoding: 'utf8' } );
	return { code: result.status ?? -1, out: `${ result.stdout ?? '' }\n${ result.stderr ?? '' }` };
}

/** Runs `wp cfpll tp-import <command>`. */
export function tpImport( command: 'plan' | 'run' | 'undo' | 'verify' | 'export' | 'apply' | 'export-strings', ...flags: string[] ): { code: number; out: string } {
	return wp( 'cfpll', 'tp-import', command, ...flags );
}

/** A fixture case of tests/fixtures/tp-import/, without the files' final newline. */
export function fixture( name: string ): { input: string; dictionary: DictRow[]; expected: string } {
	const dir = join( __dirname, '..', 'fixtures', 'tp-import' );
	return {
		input: readFileSync( join( dir, `${ name }.input.html` ), 'utf8' ).replace( /\n$/, '' ),
		dictionary: JSON.parse( readFileSync( join( dir, `${ name }.dictionary.json` ), 'utf8' ) ) as DictRow[],
		expected: readFileSync( join( dir, `${ name }.expected.html` ), 'utf8' ).replace( /\n$/, '' ),
	};
}

/** Merges keys into an array option (an SEO plugin's settings). */
export function mergeOption( name: string, changes: Record< string, unknown > ): void {
	const current = getOption< Record< string, unknown > >( name );
	setOption( name, { ...( current && typeof current.value === 'object' && current.value !== null ? current.value : {} ), ...changes } );
}

/** Adds gettext rows for a translation locale (fr_FR, ne_NP). Needs the tables tp_state creates. */
export function gettext( locale: string, rows: { original: string; translated: string; domain?: string; status?: number }[] ): void {
	tpiDo( 'gettext', { locale, rows } );
}

/** A file in the WordPress container: whether it exists, its mode (octal, e.g. "600") and its content. */
export function containerFile( path: string ): { exists: boolean; mode: string; content: string } {
	return tpiJson( 'file_get', path );
}

/** Writes a file in the WordPress container. */
export function putContainerFile( path: string, content: string ): void {
	tpiDo( 'file_put', { path, content } );
}

/** Removes a file, or a folder and its files, in the WordPress container. */
export function removeContainerFile( path: string ): void {
	tpiDo( 'file_rm', path );
}

/** Creates a user with a role; teardown deletes it. */
export function makeUser( role: string ): { id: number; login: string; password: string } {
	return tpiJson( 'user', role );
}

/** Drops TranslatePress's tables and options: the site then looks like one that never had TranslatePress data. */
export function dropTranslatePress(): void {
	tpiDo( 'drop_trp' );
}
