<?php
/**
 * ACF fields and block references module (docs/specs/acf.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Acf;

use CompanionForPolylang\Modules\ModuleInterface;
use CompanionForPolylang\Polylang\Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * Makes ACF fields and block references survive Polylang's copy and sync. Polylang still does every
 * write, deletion and sync; the module only adds ACF's reference keys to its key list, maps the IDs of
 * relational ACF fields, and maps the IDs in ACF blocks and three core blocks when DUP or BULK
 * duplicates content.
 */
final class AcfModule implements ModuleInterface {

	/**
	 * Module id.
	 */
	public function id(): string {
		return 'acf';
	}

	/**
	 * Title.
	 */
	public function title(): string {
		return __( 'ACF fields and blocks', 'companion-for-polylang' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Keeps ACF fields working in translations: copies their field references, points image, file, post and term fields at the translated objects, and does the same for the IDs in ACF blocks and in Query Loop, Latest Posts and Page List blocks when content is duplicated.', 'companion-for-polylang' );
	}

	/**
	 * Polylang Pro has its own ACF integration.
	 */
	public function overlaps_pro(): bool {
		return true;
	}

	/**
	 * Adds the block mapping, and the meta filters when ACF or Secure Custom Fields is active (ACF-07).
	 *
	 * @param Adapter $polylang Polylang adapter.
	 */
	public function register( Adapter $polylang ): void {
		$ids      = new IdMapper( $polylang );
		$resolver = function_exists( 'acf_get_field' ) ? new FieldResolver() : null;

		( new BlockMapper( $ids, $resolver ) )->register();
		if ( null !== $resolver ) {
			( new MetaFilter( $resolver, $ids ) )->register();
		}
	}
}
