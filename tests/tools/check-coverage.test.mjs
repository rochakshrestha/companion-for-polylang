// Tests for bin/check-coverage.mjs (coverage gate). Run: npm run test:tools
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const script = join( dirname( fileURLToPath( import.meta.url ) ), '../../bin/check-coverage.mjs' );
const root = '/var/www/html/wp-content/plugins/companion-for-polylang';

/** A Clover report: file path => { line number => hit count }. */
function clover( files ) {
	const body = Object.entries( files )
		.map( ( [ path, lines ] ) => {
			const rows = Object.entries( lines )
				.map( ( [ num, count ] ) => `      <line num="${ num }" type="stmt" count="${ count }"/>` )
				.join( '\n' );
			return `    <file name="${ root }/${ path }">\n      <class name="X"><metrics statements="1" coveredstatements="1"/></class>\n      <line num="1" type="method" name="f" count="9"/>\n${ rows }\n      <metrics statements="0" coveredstatements="0"/>\n    </file>`;
		} )
		.join( '\n' );
	const dir = mkdtempSync( join( tmpdir(), 'cfpll-cov-' ) );
	const file = join( dir, 'clover.xml' );
	writeFileSync( file, `<?xml version="1.0"?>\n<coverage>\n  <project>\n${ body }\n  </project>\n</coverage>\n` );
	return file;
}

const run = ( ...args ) => spawnSync( process.execPath, [ script, ...args ], { encoding: 'utf8' } );

test( 'counts statement lines of src/ only, not method lines or other folders', () => {
	const r = run( clover( { 'src/A.php': { 2: 1, 3: 0 }, 'src/autoload.php': { 2: 0 }, 'tests/T.php': { 2: 0 } } ), '--min', '50' );
	assert.equal( r.status, 0, r.stderr );
	assert.match( r.stdout, /50\.00% \(1\/2\)/ );
} );

test( 'fails below the minimum', () => {
	const r = run( clover( { 'src/A.php': { 2: 1, 3: 0, 4: 0 } } ), '--min', '50' );
	assert.equal( r.status, 1 );
	assert.match( r.stderr, /below 50%/ );
} );

test( 'a statement covered by either of two reports counts once, as covered', () => {
	const first = clover( { 'src/A.php': { 2: 1, 3: 0 }, 'src/B.php': { 2: 0 } } );
	const second = clover( { 'src/A.php': { 2: 0, 3: 4 }, 'src/B.php': { 2: 0 } } );
	const r = run( first, second, '--min', '60' );
	assert.equal( r.status, 0, r.stderr );
	assert.match( r.stdout, /66\.67% \(2\/3\)/ );
} );

test( 'a missing report fails', () => {
	const r = run( clover( { 'src/A.php': { 2: 1 } } ), join( tmpdir(), 'cfpll-none', 'clover.xml' ) );
	assert.equal( r.status, 1 );
	assert.match( r.stderr, /not found/ );
} );
