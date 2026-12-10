<?php
/**
 * Content duplication (docs/specs/dup.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Dup;

use CompanionForPolylang\Modules\ModuleInterface;
use CompanionForPolylang\Polylang\Adapter;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Fills the title, content and excerpt of a new translation opened from Polylang's "+" link.
 *
 * WordPress applies `default_content`, `default_title` and `default_excerpt` in get_default_post_to_edit(),
 * to the auto-draft object the editor receives. Polylang's sync then copies terms and metas on
 * `use_block_editor_for_post` at priority 5000; this module fires `cfpll_after_duplicate` on that filter
 * at priority 10, before it. Outside a new-translation request every callback returns at once without a
 * database query (DUP-13).
 */
final class DupModule implements ModuleInterface {

	/**
	 * Polylang adapter.
	 *
	 * @var Adapter|null
	 */
	private ?Adapter $polylang = null;

	/**
	 * Per target post ID: the source and language, or false when the request gives nothing to copy.
	 *
	 * @var array<int, array{source: WP_Post, lang: string}|false>
	 */
	private array $requests = array();

	/**
	 * Target post IDs that received at least one field.
	 *
	 * @var array<int, bool>
	 */
	private array $filled = array();

	/**
	 * Target post IDs for which `cfpll_after_duplicate` fired.
	 *
	 * @var array<int, bool>
	 */
	private array $fired = array();

	/**
	 * Module id.
	 */
	public function id(): string {
		return 'dup';
	}

	/**
	 * Title.
	 */
	public function title(): string {
		return __( 'Content duplication', 'companion-for-polylang' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Fills a new translation with the title, content and excerpt of the original, with images and links pointing to their translations.', 'companion-for-polylang' );
	}

	/**
	 * Polylang Pro duplicates content too.
	 */
	public function overlaps_pro(): bool {
		return true;
	}

	/**
	 * Adds the hooks.
	 *
	 * @param Adapter $polylang Polylang adapter.
	 */
	public function register( Adapter $polylang ): void {
		$this->polylang = $polylang;
		add_filter( 'default_content', array( $this, 'default_content' ), 10, 2 );
		add_filter( 'default_title', array( $this, 'default_title' ), 10, 2 );
		add_filter( 'default_excerpt', array( $this, 'default_excerpt' ), 10, 2 );
		add_filter( 'use_block_editor_for_post', array( $this, 'after_duplicate' ), 10, 2 );
	}

	/**
	 * Filters `default_content`.
	 *
	 * @param mixed $value Default content.
	 * @param mixed $post  New post.
	 * @return mixed
	 */
	public function default_content( $value, $post = null ) {
		return $this->fill( $value, $post, 'post_content' );
	}

	/**
	 * Filters `default_title`.
	 *
	 * @param mixed $value Default title.
	 * @param mixed $post  New post.
	 * @return mixed
	 */
	public function default_title( $value, $post = null ) {
		return $this->fill( $value, $post, 'post_title' );
	}

	/**
	 * Filters `default_excerpt`.
	 *
	 * @param mixed $value Default excerpt.
	 * @param mixed $post  New post.
	 * @return mixed
	 */
	public function default_excerpt( $value, $post = null ) {
		return $this->fill( $value, $post, 'post_excerpt' );
	}

	/**
	 * Fires `cfpll_after_duplicate` once per duplicated post. Hooked to `use_block_editor_for_post`,
	 * which post-new.php applies to the new post in the block and the classic editor.
	 *
	 * @param mixed $use_block_editor Filtered value, returned unchanged.
	 * @param mixed $post             Post being edited.
	 * @return mixed
	 */
	public function after_duplicate( $use_block_editor, $post = null ) {
		if ( ! $post instanceof WP_Post || empty( $this->filled[ $post->ID ] ) || ! empty( $this->fired[ $post->ID ] ) ) {
			return $use_block_editor;
		}
		$request = $this->requests[ $post->ID ] ?? false;
		if ( false === $request ) {
			return $use_block_editor;
		}
		$this->fired[ $post->ID ] = true;

		/**
		 * Fires once after a new translation was filled from its source.
		 *
		 * The filled fields live on the post object the editor receives; the auto-draft in the
		 * database is still empty until the user saves.
		 *
		 * @param int    $source_id Source post ID.
		 * @param int    $target_id New translation (auto-draft) ID.
		 * @param string $lang      Target language slug.
		 */
		do_action( 'cfpll_after_duplicate', (int) $request['source']->ID, (int) $post->ID, $request['lang'] );

		return $use_block_editor;
	}

	/**
	 * Gives a field of the new post the source's value.
	 *
	 * @param mixed  $value Default value.
	 * @param mixed  $post  New post.
	 * @param string $field Post field.
	 * @return mixed
	 */
	private function fill( $value, $post, string $field ) {
		if ( ! $post instanceof WP_Post || 'auto-draft' !== $post->post_status ) {
			return $value;
		}
		$request = $this->request( $post );
		if ( false === $request ) {
			return $value;
		}

		// An earlier callback already supplied this field (COMPAT-01): give way to it.
		if ( is_string( $value ) && '' !== $value ) {
			return $value;
		}

		$source = (string) $request['source']->$field;
		if ( '' === $source ) {
			return $value;
		}
		if ( 'post_content' === $field ) {
			$source = ( new ContentTranslator( $request['lang'] ) )->translate( $source );
		}

		/**
		 * Filters the text DUP copies into a field of a new translation, after its reference replacements.
		 *
		 * Applied once for each field DUP fills, only on a new-translation request that passed DUP's
		 * checks. A non-string return value is ignored, an empty string leaves the field empty.
		 *
		 * @param string $value     Text DUP would copy.
		 * @param string $field     `post_title`, `post_content` or `post_excerpt`.
		 * @param int    $source_id Source post ID.
		 * @param int    $target_id New translation (auto-draft) ID.
		 * @param string $lang      Target language slug.
		 */
		$filtered = apply_filters( 'cfpll_duplicate_field', $source, $field, (int) $request['source']->ID, (int) $post->ID, $request['lang'] );
		if ( is_string( $filtered ) ) {
			$source = $filtered;
		}

		if ( '' === $source ) {
			return '';
		}
		$this->filled[ $post->ID ] = true;
		return $source;
	}

	/**
	 * The source and target language for a new post, or false when nothing may be copied.
	 *
	 * @param WP_Post $post New post.
	 * @return array{source: WP_Post, lang: string}|false
	 */
	private function request( WP_Post $post ) {
		if ( array_key_exists( $post->ID, $this->requests ) ) {
			return $this->requests[ $post->ID ];
		}
		$this->requests[ $post->ID ] = false;

		$data = null === $this->polylang ? null : $this->polylang->new_post_translation_request();
		if ( null === $data ) {
			return false;
		}
		$source = $data['from_post'];
		if (
			! $source instanceof WP_Post
			|| 'trash' === $source->post_status
			|| $source->post_type !== $post->post_type
			|| ! pll_is_translated_post_type( $source->post_type )
			|| ! current_user_can( 'read_post', $source->ID )
			// read_post ignores the post password, so a protected source needs edit_post (DUP-14).
			|| ( '' !== $source->post_password && ! current_user_can( 'edit_post', $source->ID ) )
			|| '' === $data['new_lang']
		) {
			return false;
		}

		$this->requests[ $post->ID ] = array(
			'source' => $source,
			'lang'   => $data['new_lang'],
		);
		return $this->requests[ $post->ID ];
	}
}
