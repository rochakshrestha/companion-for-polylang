<?php
/**
 * Thrown by the TpImportSite fixture's `wp_redirect_status` filter, so a handler that redirects and exits ends the test request instead of PHPUnit.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Fixtures;

/**
 * Carries the redirect location and status.
 */
final class TpImportRedirect extends \RuntimeException {

	/**
	 * Where the handler redirected to.
	 *
	 * @var string
	 */
	public string $location;

	/**
	 * The HTTP status of the redirect.
	 *
	 * @var int
	 */
	public int $status;

	/**
	 * Remembers the location and status.
	 *
	 * @param string $location Redirect location.
	 * @param int    $status   HTTP status.
	 */
	public function __construct( string $location, int $status ) {
		parent::__construct( "Redirect {$status} to {$location}" );
		$this->location = $location;
		$this->status   = $status;
	}
}
