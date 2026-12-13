<?php
/**
 * A redirect met while rendering a page in-process.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Tpi;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown from `wp_redirect` so the render stops there instead of sending headers and exiting.
 */
final class RenderRedirect extends \RuntimeException {

	/**
	 * Redirect target.
	 *
	 * @var string
	 */
	public string $location;

	/**
	 * HTTP status.
	 *
	 * @var int
	 */
	public int $status;

	/**
	 * Constructor.
	 *
	 * @param string $location Redirect target.
	 * @param int    $status   HTTP status.
	 */
	public function __construct( string $location, int $status ) {
		parent::__construct( 'redirect' );
		$this->location = $location;
		$this->status   = $status;
	}
}
