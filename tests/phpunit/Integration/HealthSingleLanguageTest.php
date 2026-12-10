<?php
/**
 * HEALTH on a site with one language (docs/specs/health.md, HEALTH-01).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Tests\Fixtures\HealthSite;
use WP_UnitTestCase;

/**
 * Polylang prints no hreflang with a single language, so HEALTH adds no test.
 */
class HealthSingleLanguageTest extends WP_UnitTestCase {

	use HealthSite;

	/**
	 * English only.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_health_site( array( 'en' ) );
	}

	/**
	 * Stops serving pages.
	 */
	public function tear_down(): void {
		$this->tear_down_health_site();
		parent::tear_down();
	}

	/**
	 * @spec HEALTH-01
	 * @group pending
	 */
	public function test_with_one_language_no_test_is_added(): void {
		$this->boot_health( true );
		$this->assert_health_booted();

		$async = $this->status_tests()['async'];

		$this->assertArrayNotHasKey( 'cfpll_hreflang', $async );
		$this->assertArrayNotHasKey( 'cfpll_canonical', $async );
	}
}
