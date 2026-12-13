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
	 * ACF included by a theme loads after `pll_init`: the module then attaches on `acf/init`, which
	 * ACF fires on WordPress `init` (ACF-26).
	 *
	 * @param Adapter $polylang Polylang adapter.
	 */
	public function register( Adapter $polylang ): void {
		$ids    = new IdMapper( $polylang );
		$blocks = new BlockMapper( $ids, null );
		$blocks->register();

		$attach = static function () use ( $ids, $blocks ): void {
			$resolver = new FieldResolver();
			$blocks->use_resolver( $resolver );
			( new MetaFilter( $resolver, $ids ) )->register();
			( new ValueCache() )->register();
		};

		if ( function_exists( 'acf_get_field' ) ) {
			$attach();
			return;
		}
		$attached = false;
		add_action(
			'acf/init',
			static function () use ( $attach, &$attached ): void {
				if ( ! $attached && function_exists( 'acf_get_field' ) ) {
					$attached = true;
					$attach();
				}
			}
		);
	}
}
