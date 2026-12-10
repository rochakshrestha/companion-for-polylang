<?php
/**
 * Thrown by the HealthSite fixture's `wp_redirect` filter, so a handler that redirects and exits ends the test request instead of PHPUnit.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Fixtures;

/**
 * Carries the redirect location.
 */
final class HealthRedirect extends \RuntimeException {

	/**
	 * Where the handler redirected to.
	 *
	 * @var string
	 */
	public string $location;

	/**
	 * Remembers the location.
	 *
	 * @param string $location Redirect location.
	 */
	public function __construct( string $location ) {
		parent::__construct( 'Redirect to ' . $location );
		$this->location = $location;
	}
}
