<?php
/**
 * `wp cfpll tp-import`: only intended public methods are WP-CLI subcommands (issue #271).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Modules\Tpi\Command;
use CompanionForPolylang\Modules\Tpi\Plan;
use WP_UnitTestCase;

/**
 * WP-CLI exposes every public non-static method of a command class as a subcommand.
 */
class TpiCommandExposureTest extends WP_UnitTestCase {

	/**
	 * Only real subcommands are public non-static methods on Command, and each has a valid OPTIONS
	 * synopsis; internal helpers live off the command class.
	 *
	 * @spec TPI-01
	 */
	public function test_only_real_subcommands_are_exposed_with_a_synopsis(): void {
		$reflection = new \ReflectionClass( Command::class );
		$expected   = array(
			'apply',
			'export',
			'export_strings',
			'plan',
			'readiness',
			'run',
			'snapshot',
			'undo',
			'verify',
		);
		$found      = array();
		foreach ( $reflection->getMethods( \ReflectionMethod::IS_PUBLIC ) as $method ) {
			if ( $method->isStatic() || str_starts_with( $method->getName(), '__' ) ) {
				continue;
			}
			$found[] = $method->getName();
			$doc     = (string) $method->getDocComment();
			$this->assertStringContainsString( '## OPTIONS', $doc, $method->getName() . ' has a valid CLI synopsis.' );
			$this->assertStringContainsString( '@param string[]', $doc, $method->getName() . ' accepts WP-CLI arguments.' );
			$this->assertStringContainsString( '@param array<string, mixed>', $doc, $method->getName() . ' accepts WP-CLI options.' );
		}
		sort( $found );
		sort( $expected );
		$this->assertSame( $expected, $found, 'Only intended subcommands are exposed (tp_url and extract are not).' );
		$this->assertFalse( $reflection->hasMethod( 'tp_url' ), 'tp_url is not a public WP-CLI subcommand.' );
		$this->assertFalse( $reflection->hasMethod( 'extract' ), 'extract is not a public WP-CLI subcommand.' );
		$this->assertTrue( ( new \ReflectionClass( Plan::class ) )->hasMethod( 'tp_url' ), 'Control: the internal URL helper still exists on Plan.' );
	}
}
