<?php
/**
 * Translation status report module (docs/specs/status.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Status;

use CompanionForPolylang\Admin\Settings;
use CompanionForPolylang\Modules\EnabledByDefault;
use CompanionForPolylang\Polylang\Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * Languages → "Translation status": what is still untranslated, by post type and language. Read-only.
 *
 * Registering only adds the menu hook: no query runs on any other request (STATUS-13).
 */
final class StatusModule implements EnabledByDefault {

	public const ID         = 'status';
	public const PAGE_SLUG  = 'cfpll-status';
	public const CAPABILITY = 'manage_options';

	/**
	 * Polylang adapter.
	 *
	 * @var Adapter|null
	 */
	private ?Adapter $adapter = null;

	/**
	 * Module id.
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * Title.
	 */
	public function title(): string {
		return __( 'Translation status', 'companion-for-polylang' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Adds a screen under Languages that shows which posts still miss a translation, by post type and language. It only reads your content.', 'companion-for-polylang' );
	}

	/**
	 * It only reads and adds a screen of its own.
	 */
	public function overlaps_pro(): bool {
		return false;
	}

	/**
	 * Adds the hooks.
	 *
	 * @param Adapter $polylang Polylang adapter.
	 */
	public function register( Adapter $polylang ): void {
		$this->adapter = $polylang;
		add_action( 'admin_menu', array( $this, 'add_page' ), 30 ); // After Polylang's own menu.
	}

	/**
	 * Adds the submenu page.
	 */
	public function add_page(): void {
		add_submenu_page(
			Settings::PARENT_SLUG,
			__( 'Translation status', 'companion-for-polylang' ),
			__( 'Translation status', 'companion-for-polylang' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Prints the page.
	 */
	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) || null === $this->adapter ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'companion-for-polylang' ), '', array( 'response' => 403 ) );
		}
		( new StatusPage( new Report(), $this->adapter ) )->render();
	}
}
