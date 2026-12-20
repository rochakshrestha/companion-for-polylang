// Tests for bin/benchmark-groups.mjs (group gates 7, 8, 11, 12 from gate 3's testdox XML). Run: npm run test:tools
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const script = join( dirname( fileURLToPath( import.meta.url ) ), '../../bin/benchmark-groups.mjs' );

const t = ( method, groups, status = 0 ) =>
	`<test className="Tests\\SeoTest" methodName="${ method }" status="${ status }" groups="${ groups }"><group name="x"/></test>`;
const write = ( ...tests ) => {
	const file = join( mkdtempSync( join( tmpdir(), 'cfpll-groups-' ) ), 'testdox.xml' );
	writeFileSync( file, `<?xml version="1.0"?>\n<tests>${ tests.join( '' ) }</tests>` );
	return file;
};
const run = ( ...args ) => spawnSync( process.execPath, [ script, ...args ], { encoding: 'utf8' } );

test( 'a passing group exits 0 and names its tests', () => {
	const r = run( 'seo', write( t( 'test_ok', 'seo' ) ), '--run-passed' );
	assert.equal( r.status, 0, r.stderr );
	assert.match( r.stdout, /PASS Tests\\SeoTest::test_ok/ );
	assert.match( r.stdout, /PASS: 1 test\(s\) in @group seo/ );
} );

test( 'a failing test exits 1 and prints its method name for the gate log', () => {
	const r = run( 'seo', write( t( 'test_broken', 'seo,large' , 4 ) ), '--run-passed' );
	assert.equal( r.status, 1, r.stderr );
	assert.match( r.stdout, /FAIL Tests\\SeoTest::test_broken/ );
	assert.match( r.stdout, /FAIL: 1 of 1 test\(s\) in @group seo did not pass/ );
} );

test( 'a group with no tests exits 2 (N/A, never PASS)', () => {
	const r = run( 'security', write( t( 'test_ok', 'seo' ) ), '--run-passed' );
	assert.equal( r.status, 2, r.stderr );
	assert.match( r.stdout, /N\/A: no test in @group security yet/ );
} );

test( 'missing testdox report exits 3', () => {
	const r = run( 'seo', join( tmpdir(), 'cfpll-missing-testdox.xml' ), '--run-passed' );
	assert.equal( r.status, 3 );
	assert.match( r.stderr, /No testdox report from gate 3/ );
} );

test( 'an isolated test (-1) passes only when the PHPUnit run passed', () => {
	const file = write( t( 'test_isolated', 'coexistence', -1 ) );
	assert.equal( run( 'coexistence', file, '--run-passed' ).status, 0 );
	assert.equal( run( 'coexistence', file ).status, 1 );
} );

test( 'the SCF pass report is counted with the main one', () => {
	const main = write( t( 'test_main', 'security' ) );
	const scf = write( t( 'test_acf', 'security,scf' ) );
	const r = run( 'security', main, scf, '--run-passed' );
	assert.equal( r.status, 0, r.stderr );
	assert.match( r.stdout, /PASS: 2 test\(s\) in @group security/ );
} );
