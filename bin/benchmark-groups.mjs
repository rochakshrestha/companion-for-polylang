#!/usr/bin/env node
// Group gates 7, 8, 11 and 12 for bin/benchmark. Reads the PHPUnit testdox XML that gate 3 wrote
// instead of booting PHPUnit again for every group. The counts use the same groupCounts() as the CI
// benchmark summary, so a local run and a CI run agree.
//
// Usage: node bin/benchmark-groups.mjs <group> <testdox.xml> [testdox-scf.xml] [--run-passed]
// Exit: 0 PASS, 1 FAIL, 2 N/A (the group has no test yet), 3 error (no usable report)
import { existsSync, readFileSync } from 'node:fs';
import { groupCounts } from './ci-benchmark-summary.mjs';

function main() {
	const argv = process.argv.slice( 2 );
	const runPassed = argv.includes( '--run-passed' );
	const [ group, ...files ] = argv.filter( ( a ) => a !== '--run-passed' );
	if ( ! group || files.length === 0 ) {
		process.stderr.write( 'Usage: node bin/benchmark-groups.mjs <group> <testdox.xml> [testdox-scf.xml] [--run-passed]\n' );
		return 3;
	}

	const present = files.filter( ( f ) => existsSync( f ) );
	if ( present.length === 0 ) {
		process.stderr.write( `No testdox report from gate 3 (looked for: ${ files.join( ', ' ) }).\n` );
		return 3;
	}

	const xml = present.map( ( f ) => readFileSync( f, 'utf8' ) ).join( '\n' );
	const counts = groupCounts( xml, runPassed )[ group ];
	if ( ! counts ) {
		process.stdout.write( `N/A: no test in @group ${ group } yet\n` );
		return 2;
	}

	// One line per test in the group, with the method name so a failing gate log names the test
	// (bin/benchmark-selftest matches its Expect regex against this log).
	const tagRe = /<test\b[^>]*>/g;
	for ( const m of xml.matchAll( tagRe ) ) {
		const tag = m[ 0 ];
		const groups = ( /\bgroups="([^"]*)"/.exec( tag )?.[ 1 ] ?? '' ).split( ',' ).map( ( s ) => s.trim() );
		if ( ! groups.includes( group ) ) {
			continue;
		}
		const status = /\bstatus="(-?\d+)"/.exec( tag )?.[ 1 ];
		const className = /\bclassName="([^"]*)"/.exec( tag )?.[ 1 ] ?? '';
		const methodName = /\bmethodName="([^"]*)"/.exec( tag )?.[ 1 ] ?? '';
		const passed = status === '0' || ( status === '-1' && runPassed );
		process.stdout.write( `${ passed ? 'PASS' : 'FAIL' } ${ className }::${ methodName }${ status === undefined ? '' : ` (status ${ status })` }\n` );
	}
	if ( counts.notPassed ) {
		process.stdout.write( `FAIL: ${ counts.notPassed } of ${ counts.tests } test(s) in @group ${ group } did not pass\n` );
		return 1;
	}
	process.stdout.write( `PASS: ${ counts.tests } test(s) in @group ${ group }\n` );
	return 0;
}

process.exitCode = main();
