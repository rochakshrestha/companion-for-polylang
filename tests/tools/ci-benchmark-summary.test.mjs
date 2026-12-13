// Tests for bin/ci-benchmark-summary.mjs (benchmark summary of a CI run). Run: npm run test:tools
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, mkdirSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { groupCounts, rows, markdown, testdox as joinTestdox } from '../../bin/ci-benchmark-summary.mjs';

const script = join( dirname( fileURLToPath( import.meta.url ) ), '../../bin/ci-benchmark-summary.mjs' );

const t = ( groups, status = 0 ) => `<test className="A" methodName="m" status="${ status }" groups="${ groups }"><group name="x"/></test>`;
const testdox = ( ...tests ) => `<?xml version="1.0"?>\n<tests>${ tests.join( '' ) }</tests>`;

const green = {
	static: { result: 'success', outputs: { phpcs: 'success', phpstan: 'success', specs: 'success', zip: 'success' } },
	phpunit: { result: 'success' },
	e2e: { result: 'success' },
	'ai-addons': { result: 'success' },
	'wp-checks': { result: 'success' },
	package: { result: 'success' },
	'red-first': { result: 'success' },
	'protected-paths': { result: 'success' },
};
const leg = ( xml, phpunit = 'success', coverage = 'success' ) => ( { outcomes: { phpunit, coverage }, testdox: xml } );
const byGate = ( list ) => Object.fromEntries( list.map( ( r ) => [ r.num, r ] ) );

test( 'groupCounts counts tests per group and the ones not passing', () => {
	const c = groupCounts( testdox( t( 'seo' ), t( 'seo,security', 3 ), t( 'default' ) ) );
	assert.deepEqual( c.seo, { tests: 2, notPassed: 1 } );
	assert.deepEqual( c.security, { tests: 1, notPassed: 1 } );
	assert.equal( c.performance, undefined );
} );

test( 'all green: every gate PASS except an empty group, which is N/A', () => {
	const g = byGate( rows( green, leg( testdox( t( 'seo' ), t( 'coexistence' ), t( 'security' ) ) ), 'pull_request' ) );
	for ( const n of [ 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 12, 13, 14, 15 ] ) {
		assert.equal( g[ n ].status, 'PASS', `gate ${ n }` );
	}
	assert.equal( g[ 11 ].status, 'N/A' );
	assert.match( g[ 11 ].note, /@group performance/ );
	assert.deepEqual( Object.keys( g ).map( Number ), [ 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15 ] );
} );

test( 'a failing test in a group fails that gate only', () => {
	const g = byGate( rows( green, leg( testdox( t( 'seo', 4 ), t( 'security' ) ) ), 'pull_request' ) );
	assert.equal( g[ 7 ].status, 'FAIL' );
	assert.match( g[ 7 ].note, /1 not passing/ );
	assert.equal( g[ 12 ].status, 'PASS' );
} );

test( 'a risky (5) or skipped (1) test counts as not passing, as phpunit.xml.dist fails on both', () => {
	const g = byGate( rows( green, leg( testdox( t( 'performance', 5 ), t( 'coexistence', 1 ), t( 'security' ) ) ), 'pull_request' ) );
	assert.equal( g[ 11 ].status, 'FAIL' );
	assert.equal( g[ 8 ].status, 'FAIL' );
	assert.equal( g[ 12 ].status, 'PASS' );
} );

test( 'an isolated test (status -1) counts as passed only when the PHPUnit run passed', () => {
	assert.deepEqual( groupCounts( testdox( t( 'coexistence', -1 ) ) ).coexistence, { tests: 1, notPassed: 1 }, 'Without a run result, -1 is not passing.' );
	assert.deepEqual( groupCounts( testdox( t( 'coexistence', -1 ) ), true ).coexistence, { tests: 1, notPassed: 0 } );
	assert.deepEqual( groupCounts( testdox( t( 'coexistence', 3 ) ), true ).coexistence, { tests: 1, notPassed: 1 }, 'A real failure status still counts.' );

	const passed = byGate( rows( green, leg( testdox( t( 'coexistence', -1 ), t( 'coexistence' ) ) ), 'pull_request' ) );
	assert.equal( passed[ 8 ].status, 'PASS' );
	assert.equal( passed[ 8 ].note, '2 tests' );

	const failed = byGate( rows( green, leg( testdox( t( 'coexistence', -1 ), t( 'coexistence' ) ), 'failure' ), 'pull_request' ) );
	assert.equal( failed[ 8 ].status, 'FAIL', 'When the run failed, the isolated test may be the failure.' );
	assert.match( failed[ 8 ].note, /1 not passing/ );
} );

test( 'a missing coverage-leg artifact is UNKNOWN, never PASS', () => {
	const g = byGate( rows( green, { outcomes: null, testdox: null }, 'pull_request' ) );
	for ( const n of [ 3, 4, 7, 8, 11, 12 ] ) {
		assert.equal( g[ n ].status, 'UNKNOWN', `gate ${ n }` );
	}
} );

test( 'static steps after a failure are NOT RUN, and skipped jobs show SKIP', () => {
	const needs = {
		...green,
		static: { result: 'failure', outputs: { phpcs: 'failure', phpstan: 'skipped', specs: 'skipped', zip: 'skipped' } },
		'red-first': { result: 'skipped' },
	};
	const g = byGate( rows( needs, leg( testdox() ), 'push' ) );
	assert.equal( g[ 1 ].status, 'FAIL' );
	assert.equal( g[ 2 ].status, 'NOT RUN' );
	assert.equal( g[ 5 ].status, 'NOT RUN' );
	assert.equal( g[ 15 ].status, 'NOT RUN' );
	assert.equal( g[ 4 ].status, 'PASS' );
} );

test( 'coverage skipped after a PHPUnit failure is NOT RUN', () => {
	const g = byGate( rows( green, leg( testdox(), 'failure', 'skipped' ), 'pull_request' ) );
	assert.equal( g[ 3 ].status, 'FAIL' );
	assert.equal( g[ 4 ].status, 'NOT RUN' );
} );

test( 'markdown has the bin/benchmark header and PR-only checks on pull requests only', () => {
	const pr = markdown( green, leg( testdox( t( 'seo' ) ) ), { event: 'pull_request', sha: 'abcdef1234' } );
	assert.match( pr, /^### Benchmark summary \(CI abcdef1\)\n\n\| # \| Gate \| Result \| Note \|/ );
	assert.match( pr, /\| red-first \| PASS \|/ );
	assert.doesNotMatch( markdown( green, leg( testdox() ), { event: 'push' } ), /red-first/ );
} );

test( 'CLI reads needs.json and the gates dir', () => {
	const dir = mkdtempSync( join( tmpdir(), 'cfpll-sum-' ) );
	writeFileSync( join( dir, 'needs.json' ), JSON.stringify( green ) );
	mkdirSync( join( dir, 'outcomes' ) );
	mkdirSync( join( dir, 'testdox' ) );
	writeFileSync( join( dir, 'outcomes', 'outcomes.json' ), JSON.stringify( { phpunit: 'success', coverage: 'success' } ) );
	writeFileSync( join( dir, 'testdox', 'testdox.xml' ), testdox( t( 'performance' ) ) );
	const r = spawnSync( process.execPath, [ script, join( dir, 'needs.json' ), dir, '--event', 'pull_request' ], { encoding: 'utf8' } );
	assert.equal( r.status, 0, r.stderr );
	assert.match( r.stdout, /\| 11 \| Performance \| PASS \| 1 tests \|/ );
	assert.match( r.stdout, /\| 7 \| URL\/SEO output \| N\/A \|/ );
} );

test( 'the testdox of the SCF pass is counted with the main one, and is optional', () => {
	const files = {
		'testdox/testdox.xml': '<tests><test name="a" groups="security" status="0"/></tests>',
		'testdox/testdox-scf.xml': '<tests><test name="b" groups="security,scf" status="0"/></tests>',
	};
	const both = joinTestdox( ( f ) => files[ f ] ?? null );
	assert.deepEqual( groupCounts( both ).security, { tests: 2, notPassed: 0 } );
	assert.equal( joinTestdox( ( f ) => ( 'testdox/testdox.xml' === f ? files[ f ] : null ) ), files[ 'testdox/testdox.xml' ] );
	assert.equal( joinTestdox( () => null ), null );
} );
