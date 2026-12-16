#!/usr/bin/env node
/**
 * Coverage gate (benchmark gate 4). Reads one or more Clover reports and checks line coverage of src/.
 * With several reports (the default PHPUnit pass and the Secure Custom Fields pass), a statement
 * counts as covered when any report covers it.
 *
 * Usage: node bin/check-coverage.mjs [clover.xml ...] [--min 80] [--baseline <percent>] [--json <path>]
 *   --baseline: fail if coverage drops more than 0.1 point below this value (CI passes main's value).
 *   --json: also write { percent, covered, statements } there. CI publishes it from main and reads it
 *   back as the baseline on pull requests, so the number is never edited by hand.
 */
import { readFileSync, existsSync, mkdirSync, writeFileSync } from 'node:fs';
import { dirname } from 'node:path';

const args = process.argv.slice( 2 );
const opt = ( name, fallback ) => {
	const i = args.indexOf( name );
	return i >= 0 ? args[ i + 1 ] : fallback;
};
const valueOpts = new Set( [ '--min', '--baseline', '--json' ] );
const files = args.filter( ( a, i ) => ! a.startsWith( '--' ) && ! valueOpts.has( args[ i - 1 ] ) );
if ( files.length === 0 ) {
	files.push( 'build/coverage/clover.xml' );
}
const min = Number( opt( '--min', process.env.MIN_COVERAGE ?? '80' ) );
const baselineArg = opt( '--baseline', process.env.COVERAGE_BASELINE );
// An empty value (CI on a PR before main has published one) means "no baseline", not 0%.
const baseline = baselineArg === undefined || baselineArg === '' ? undefined : baselineArg;
const jsonPath = opt( '--json' );

// src file => Map( statement line => covered in any report ).
const lines = new Map();
// <file name="/var/www/html/wp-content/plugins/companion-for-polylang/src/Plugin.php"> … <line num="12" type="stmt" count="1"/>
const fileRe = /<file name="([^"]+)">([\s\S]*?)<\/file>/g;
const lineRe = /<line\s+num="(\d+)"\s+type="stmt"\s+count="(\d+)"/g;
for ( const file of files ) {
	if ( ! existsSync( file ) ) {
		process.stderr.write( `✗ Coverage report not found: ${ file }\n` );
		process.exit( 1 );
	}
	const xml = readFileSync( file, 'utf8' );
	for ( const m of xml.matchAll( fileRe ) ) {
		if ( ! /\/src\//.test( m[ 1 ] ) || /\/src\/autoload\.php$/.test( m[ 1 ] ) ) {
			continue;
		}
		const name = m[ 1 ].slice( m[ 1 ].lastIndexOf( '/src/' ) );
		const seen = lines.get( name ) ?? new Map();
		for ( const l of m[ 2 ].matchAll( lineRe ) ) {
			seen.set( l[ 1 ], ( seen.get( l[ 1 ] ) ?? false ) || Number( l[ 2 ] ) > 0 );
		}
		lines.set( name, seen );
	}
}

let statements = 0;
let covered = 0;
for ( const seen of lines.values() ) {
	statements += seen.size;
	covered += [ ...seen.values() ].filter( Boolean ).length;
}

if ( statements === 0 ) {
	process.stderr.write( '✗ No src/ statements found in the coverage report.\n' );
	process.exit( 1 );
}

const pct = ( covered / statements ) * 100;
process.stdout.write( `Line coverage of src/: ${ pct.toFixed( 2 ) }% (${ covered }/${ statements }), minimum ${ min }%\n` );

// Written before the exit decision: main records its baseline even on a run the gate failed, so a
// later PR is measured against main's real number rather than an older one.
if ( jsonPath !== undefined ) {
	mkdirSync( dirname( jsonPath ), { recursive: true } );
	writeFileSync( jsonPath, JSON.stringify( { percent: Number( pct.toFixed( 2 ) ), covered, statements }, null, '\t' ) + '\n' );
}

let failed = false;
if ( pct < min ) {
	process.stderr.write( `✗ Coverage is below ${ min }%.\n` );
	failed = true;
}
if ( baseline !== undefined && pct < Number( baseline ) - 0.1 ) {
	process.stderr.write( `✗ Coverage dropped from ${ Number( baseline ).toFixed( 2 ) }% on main.\n` );
	failed = true;
}
process.exit( failed ? 1 : 0 );
