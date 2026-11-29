<?php
/**
 * Creates missing translations for an attachment through Polylang's API.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Media;

use CompanionForPolylang\Polylang\Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * Shared translation creator used by both upload auto-creation and the Media list bulk action.
 */
final class TranslationCreator {

	/**
	 * Polylang adapter.
	 *
	 * @var Adapter
	 */
	private Adapter $polylang;

	/**
	 * Re-entrancy guard while Polylang inserts media translations.
	 *
	 * @var bool
	 */
	private bool $creating = false;

	/**
	 * Constructor.
	 *
	 * @param Adapter $polylang Polylang adapter.
	 */
	public function __construct( Adapter $polylang ) {
		$this->polylang = $polylang;
	}

	/**
	 * Whether media translations are currently being created by this helper.
	 */
	public function is_creating(): bool {
		return $this->creating;
	}

	/**
	 * Creates a translation in every Polylang language missing from the attachment's group.
	 *
	 * @param int $post_id Source attachment ID.
	 * @return int Number of translations created.
	 */
	public function create_missing( int $post_id ): int {
		if ( $this->creating || ! $this->polylang->media_support() ) {
			return 0;
		}

		$lang = $this->polylang->post_language( $post_id );
		if ( null === $lang ) {
			return 0;
		}

		$translations = $this->polylang->post_translations( $post_id );
		$languages    = $this->polylang->language_slugs();
		$created      = 0;

		$this->creating = true;
		try {
			foreach ( $languages as $target_lang ) {
				if ( $target_lang === $lang || isset( $translations[ $target_lang ] ) ) {
					continue;
				}
				$tr_id = $this->polylang->create_media_translation( $post_id, $target_lang );
				if ( $tr_id > 0 ) {
					++$created;
					$translations[ $target_lang ] = $tr_id;
				}
			}
		} finally {
			$this->creating = false;
		}

		return $created;
	}
}
