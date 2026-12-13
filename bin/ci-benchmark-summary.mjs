#!/usr/bin/env node
// Benchmark summary from a CI run: the same gate table bin/benchmark writes, built from the results
// of the CI jobs instead of a local run. Used by the benchmark-summary job in .github/workflows/ci.yml.
//
// Usage: node bin/ci-benchmark-summary.mjs <needs.json> <gates-dir> [--event <name>] [--sha <sha>]
//   needs.json  ${{ toJSON(needs) }} of the summary job: each job's result, and the static job's
//               step outcomes as outputs.
//   gates-dir   the phpunit coverage leg's artifact: outcomes/outcomes.json ({ phpunit, coverage }) and
//               testdox/testdox.xml (one <test> per test with its groups and status; pending tests are not
//               in it, phpunit.xml.dist excludes them), and testdox/testdox-scf.xml from the pass that runs
//               the @group scf tests with Secure Custom Fields loaded; the two are counted together.
// Prints the Markdown table. It reports only: the exit code is 0 unless the input cannot be read.
import { readFileSync, existsSync } from 'node:fs';
import { join } from 'node:path';

const RESULT = { success: 'PASS', failure: 'FAIL', cancelled: 'CANCELLED', skipped: 'SKIP' };

// Gates 7, 8, 11 and 12 are PHPUnit groups. A group with no test is N/A, never PASS (docs/PLAN.md).
export const GROUP_GATES = [
	[ 7, 'URL/SEO output', 'seo' ],
	[ 8, 'Coexistence', 'coexistence' ],
	[ 11, 'Performance', 'performance' ],
	[ 12, 'Security', 'security' ],
];

/**
 * Per group: how many tests ran and how many did not pass. Testdox status 0 = passed; any other
 * status (skipped, incomplete, failure, error, risky, warning) fails the run, because
 * phpunit.xml.dist sets every failOn* option, so it counts as not passing here too.
 *
 * Status -1 (unknown) is what PHPUnit 9 records for every `@runInSeparateProcess` test: the parent
 * process never copies the child's status back (AbstractPhpProcess::processChildResult()). A failing
 * isolated test still fails the run, so -1 counts as passed only when `runPassed` says the PHPUnit run
 * that wrote the testdox succeeded.
 */
export function groupCounts( testdoxXml, runPassed = false ) {
	const counts = {};
	for ( const m of testdoxXml.matchAll( /<test\b[^>]*>/g ) ) {
		const groups = /\bgroups="([^"]*)"/.exec( m[ 0 ] )?.[ 1 ] ?? '';
		const status = /\bstatus="(-?\d+)"/.exec( m[ 0 ] )?.[ 1 ];
		for ( const g of groups.split( ',' ).map( ( s ) => s.trim() ).filter( Boolean ) ) {
			counts[ g ] ??= { tests: 0, notPassed: 0 };
			counts[ g ].tests++;
			if ( status !== '0' && ! ( status === '-1' && runPassed ) ) {
				counts[ g ].notPassed++;
			}
		}
	}
	return counts;
}

const result = ( r ) => RESULT[ r ] ?? 'UNKNOWN';

/** Builds the rows. `gates` is { outcomes, testdox } from the coverage leg, either may be null. */
export function rows( needs, gates, event ) {
	const job = ( name ) => needs[ name ]?.result;
	const step = ( name ) => needs.static?.outputs?.[ name ];
	const out = [];
	const add = ( num, name, status, note = '' ) => out.push( { num, name, status, note } );
	const notRun = ( s, why ) => ( s === 'SKIP' ? [ 'NOT RUN', why ] : [ s, '' ] );

	const staticNote = 'an earlier static step failed';
	add( 1, 'Coding standards', ...notRun( result( step( 'phpcs' ) ), staticNote ) );
	add( 2, 'Static analysis', ...notRun( result( step( 'phpstan' ) ), staticNote ) );

	const leg = gates.outcomes;
	const legNote = leg ? '' : 'no result from the phpunit coverage leg';
	add( 3, 'Integration tests (+coverage)', leg ? result( leg.phpunit ) : 'UNKNOWN', legNote );
	add( 4, 'Coverage >= 80%', ...( leg ? notRun( result( leg.coverage ), 'PHPUnit failed' ) : [ 'UNKNOWN', legNote ] ) );
	add( 5, 'Spec traceability', ...notRun( result( step( 'specs' ) ), staticNote ) );
	add( 6, 'End-to-end (+axe)', result( job( 'e2e' ) ) );

	const counts = gates.testdox === null ? null : groupCounts( gates.testdox, leg?.phpunit === 'success' );
	for ( const [ num, name, group ] of GROUP_GATES ) {
		const c = counts?.[ group ];
		if ( counts === null ) {
			add( num, name, 'UNKNOWN', 'no testdox from the phpunit coverage leg' );
		} else if ( ! c ) {
			add( num, name, 'N/A', `no test in @group ${ group } yet` );
		} else {
			add( num, name, c.notPassed ? 'FAIL' : 'PASS', `${ c.tests } tests${ c.notPassed ? `, ${ c.notPassed } not passing` : '' }` );
		}
	}

	add( 9, 'AI add-on compatibility', result( job( 'ai-addons' ) ), 'job ai-addons' );
	add( 10, 'Compatibility matrix', result( job( 'phpunit' ) ),
		event === 'pull_request' ? 'PR: the two required legs; main and weekly runs add three' : 'all phpunit legs' );
	add( 13, 'i18n (make-pot)', result( job( 'wp-checks' ) ), 'axe runs in gate 6' );
	add( 14, 'Plugin Check + package smoke (built zip)', result( job( 'package' ) ) );
	const zip = result( step( 'zip' ) );
	const pkg = result( job( 'package' ) );
	add( 15, 'Packaging', zip === 'PASS' ? pkg : notRun( zip, staticNote )[ 0 ], zip === 'PASS' ? '' : 'build-zip in static' );
	return out.sort( ( a, b ) => a.num - b.num );
}

/** Extra rows for the PR-only checks that are not numbered gates. */
export function extraRows( needs ) {
	return [ 'red-first', 'protected-paths' ].map( ( name ) => ( { name, status: result( needs[ name ]?.result ) } ) );
}

export function markdown( needs, gates, { event = '', sha = '' } = {} ) {
	const lines = [
		`### Benchmark summary (CI${ sha ? ` ${ sha.slice( 0, 7 ) }` : '' })`,
		'',
		'| # | Gate | Result | Note |',
		'|---|---|---|---|',
		...rows( needs, gates, event ).map( ( r ) => `| ${ r.num } | ${ r.name } | ${ r.status } | ${ r.note } |` ),
	];
	if ( event === 'pull_request' ) {
		lines.push( '', '| Check | Result |', '|---|---|', ...extraRows( needs ).map( ( r ) => `| ${ r.name } | ${ r.status } |` ) );
	}
	return lines.join( '\n' ) + '\n';
}

/** Both testdox reports joined (the SCF pass is optional), or null when the main one is missing. */
export function testdox( read ) {
	const main = read( 'testdox/testdox.xml' );
	return main === null ? null : main + ( read( 'testdox/testdox-scf.xml' ) ?? '' );
}

function main( argv ) {
	const [ needsFile, gatesDir ] = argv.filter( ( a, i ) => ! a.startsWith( '--' ) && ! argv[ i - 1 ]?.startsWith( '--' ) );
	const opt = ( name ) => {
		const i = argv.indexOf( `--${ name }` );
		return i === -1 ? '' : argv[ i + 1 ] ?? '';
	};
	if ( ! needsFile || ! gatesDir ) {
		console.error( 'Usage: node bin/ci-benchmark-summary.mjs <needs.json> <gates-dir> [--event <name>] [--sha <sha>]' );
		return 2;
	}
	const needs = JSON.parse( readFileSync( needsFile, 'utf8' ) );
	const read = ( f ) => ( existsSync( join( gatesDir, f ) ) ? readFileSync( join( gatesDir, f ), 'utf8' ) : null );
	const outcomes = read( 'outcomes/outcomes.json' );
	process.stdout.write( markdown( needs, { outcomes: outcomes ? JSON.parse( outcomes ) : null, testdox: testdox( read ) }, { event: opt( 'event' ), sha: opt( 'sha' ) } ) );
	return 0;
}

if ( import.meta.url === `file://${ process.argv[ 1 ] }` ) {
	process.exitCode = main( process.argv.slice( 2 ) );
}
