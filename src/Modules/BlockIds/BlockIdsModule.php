<?php
/**
 * Block IDs in duplicated content (docs/specs/block-ids.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\BlockIds;

use CompanionForPolylang\Modules\ModuleInterface;
use CompanionForPolylang\Polylang\Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * When content duplication or bulk translations fill a new translation, points navigation links and
 * submenus at the translated page, post or term. DUP and ACF map every other block ID; this module maps
 * only `core/navigation-link` and `core/navigation-submenu` (BLK-15).
 */
final class BlockIdsModule implements ModuleInterface {

	/**
	 * Module id.
	 */
	public function id(): string {
		return 'blk';
	}

	/**
	 * Title.
	 */
	public function title(): string {
		return __( 'Navigation links in duplicated content', 'companion-for-polylang' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'When content duplication or bulk translations fill a new translation, navigation links and submenus in its content point to the translated page, post or category where one exists. Custom links are left as they are.', 'companion-for-polylang' );
	}

	/**
	 * Polylang Pro duplicates content with its own block mapping (BLK-14).
	 */
	public function overlaps_pro(): bool {
		return true;
	}

	/**
	 * Maps the content at priority 5, before add-ons at the default 10 (BLK-16). Nothing runs on any
	 * other request (BLK-18).
	 *
	 * @param Adapter $polylang Polylang adapter.
	 */
	public function register( Adapter $polylang ): void {
		unset( $polylang );
		add_filter( 'cfpll_duplicate_field', array( new NavigationMapper(), 'filter' ), 5, 5 );
	}
}
