<?php
/**
 * The "Create machine translations" post-list bulk action (docs/specs/machine-translation.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Mt;

use CompanionForPolylang\Polylang\Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the action, calls the provider per target language and creates draft translations.
 */
final class MtAction {

	/**
	 * Bulk action key.
	 */
	public const ACTION = 'cfpll_machine_translate';

	/**
	 * Query arg: translations created.
	 */
	public const CREATED_ARG = 'cfpll_mt_created';

	/**
	 * Query arg: posts skipped.
	 */
	public const SKIPPED_ARG = 'cfpll_mt_skipped';

	/**
	 * Posts per action.
	 */
	public const LIMIT = 10;

	/**
	 * Polylang adapter.
	 *
	 * @var Adapter
	 */
	private Adapter $polylang;

	/**
	 * Module, for settings.
	 *
	 * @var MtModule
	 */
	private MtModule $module;

	/**
	 * Provider.
	 *
	 * @var MtProvider
	 */
	private MtProvider $provider;

	/**
	 * Constructor.
	 *
	 * @param Adapter    $polylang Polylang adapter.
	 * @param MtModule   $module   Module.
	 * @param MtProvider $provider Provider.
	 */
	public function __construct( Adapter $polylang, MtModule $module, MtProvider $provider ) {
		$this->polylang = $polylang;
		$this->module   = $module;
		$this->provider = $provider;
	}

	/**
	 * The saved API key, or ''.
	 */
	private function key(): string {
		$secrets = get_option( \CompanionForPolylang\Options::SECRETS_NAME );
		return is_array( $secrets ) && isset( $secrets['mt'] ) && is_string( $secrets['mt'] ) ? $secrets['mt'] : '';
	}

	/**
	 * Whether a key is saved, read from the autoloaded flag so the post list needs no extra query.
	 */
	private function has_key(): bool {
		return '1' === get_option( 'cfpll_mt_key_set' );
	}

	/**
	 * Whether the current user may use the action on a post type.
	 *
	 * @param string $post_type Post type.
	 */
	private function allowed( string $post_type ): bool {
		$object = get_post_type_object( $post_type );
		return null !== $object && $this->polylang->is_translated_post_type( $post_type ) && current_user_can( $object->cap->create_posts );
	}

	/**
	 * Adds the action when a key is configured and the user may create posts of the type.
	 *
	 * @param mixed  $actions   Existing actions.
	 * @param string $post_type Post type.
	 * @return mixed
	 */
	public function register_action( $actions, string $post_type ) {
		if ( ! is_array( $actions ) || ! $this->has_key() || ! $this->allowed( $post_type ) ) {
			return $actions;
		}
		$actions[ self::ACTION ] = __( 'Create machine translations', 'companion-for-polylang' );
		return $actions;
	}

	/**
	 * Runs the action.
	 *
	 * @param mixed  $redirect_to Redirect URL.
	 * @param mixed  $action      Action key.
	 * @param mixed  $post_ids    Selected post IDs.
	 * @param string $post_type   Post type.
	 * @return mixed
	 */
	public function handle_action( $redirect_to, $action, $post_ids, string $post_type ) {
		if ( self::ACTION !== $action || ! is_string( $redirect_to ) ) {
			return $redirect_to;
		}
		check_admin_referer( 'bulk-posts' );

		if ( ! $this->has_key() || ! $this->allowed( $post_type ) ) {
			return $redirect_to;
		}

		$ids     = array_values( array_unique( array_map( 'intval', array_filter( (array) $post_ids, 'is_numeric' ) ) ) );
		$skipped = max( 0, count( $ids ) - self::LIMIT );
		$created = 0;
		foreach ( array_slice( $ids, 0, self::LIMIT ) as $post_id ) {
			$result = $this->translate( $post_id, $post_type );
			if ( null === $result ) {
				++$skipped;
				continue;
			}
			$created += $result['created'];
			if ( $result['failed'] ) {
				++$skipped;
			}
		}

		return add_query_arg(
			array(
				self::CREATED_ARG => $created,
				self::SKIPPED_ARG => $skipped,
			),
			remove_query_arg( array( self::CREATED_ARG, self::SKIPPED_ARG ), $redirect_to )
		);
	}

	/**
	 * Creates missing translations of one selected post.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $post_type Post type.
	 * @return array{created: int, failed: bool}|null
	 */
	private function translate( int $post_id, string $post_type ): ?array {
		$post = $post_id > 0 ? get_post( $post_id ) : null;
		if (
			! $post instanceof \WP_Post
			|| $post->post_type !== $post_type
			|| in_array( $post->post_status, array( 'trash', 'auto-draft' ), true )
			|| ! current_user_can( 'read_post', $post->ID )
			|| ( '' !== $post->post_password && ! current_user_can( 'edit_post', $post->ID ) )
		) {
			return null;
		}
		$lang = $this->polylang->post_language( $post->ID );
		if ( null === $lang ) {
			return null;
		}

		$existing = $this->polylang->post_translations( $post->ID );
		$created  = 0;
		$failed   = false;
		$fields   = array(
			'title'   => (string) $post->post_title,
			'content' => (string) $post->post_content,
			'excerpt' => (string) $post->post_excerpt,
		);

		foreach ( $this->polylang->language_slugs() as $target_lang ) {
			if ( $target_lang === $lang ) {
				continue;
			}
			if ( isset( $existing[ $target_lang ] ) && get_post( (int) $existing[ $target_lang ] ) instanceof \WP_Post ) {
				continue;
			}
			if ( ! $this->polylang->can_translate( $target_lang ) ) {
				$failed = true;
				continue;
			}
			if ( $post->post_parent > 0 && in_array( 'post_parent', $this->polylang->polylang_sync_keys(), true ) && 0 === (int) ( $this->polylang->post_translations( (int) $post->post_parent )[ $target_lang ] ?? 0 ) ) {
				$failed = true;
				continue;
			}
			$settings   = $this->module->settings();
			$provider   = isset( $settings['provider'] ) && is_string( $settings['provider'] ) ? $settings['provider'] : 'google';
			$translated = $this->provider->translate(
				$fields,
				$this->language_code( $lang ),
				$this->language_code( $target_lang ),
				$settings,
				$this->key()
			);
			if ( is_wp_error( $translated ) ) {
				$failed = true;
				continue;
			}
			if ( $this->create( $post, $translated, $target_lang, $provider ) > 0 ) {
				++$created;
			} else {
				$failed = true;
			}
		}

		return array(
			'created' => $created,
			'failed'  => $failed,
		);
	}

	/**
	 * The language code sent to a provider: lower-case WordPress locale without region.
	 *
	 * @param string $lang Language slug.
	 */
	private function language_code( string $lang ): string {
		$locales = $this->polylang->language_wp_locales();
		$locale  = isset( $locales[ $lang ] ) ? (string) $locales[ $lang ] : $lang;
		$parts   = explode( '_', strtolower( $locale ) );
		return $parts[0];
	}

	/**
	 * Creates a draft translation with the translated fields and links it.
	 *
	 * @param \WP_Post                                               $source     Source post.
	 * @param array{title: string, content: string, excerpt: string} $translated Translated fields.
	 * @param string                                                 $lang       Target language.
	 * @param string                                                 $provider   Provider slug.
	 */
	private function create( \WP_Post $source, array $translated, string $lang, string $provider ): int {
		$target = $this->polylang->insert_post(
			array(
				'post_type'   => $source->post_type,
				'post_status' => 'auto-draft',
				'post_title'  => 'Auto Draft',
			),
			$lang
		);
		if ( $target <= 0 ) {
			return 0;
		}
		$fields = array(
			'post_title'   => (string) ( $translated['title'] ?? '' ),
			'post_content' => (string) ( $translated['content'] ?? '' ),
			'post_excerpt' => (string) ( $translated['excerpt'] ?? '' ),
		);
		if ( '' === $fields['post_title'] && '' === $fields['post_content'] && '' === $fields['post_excerpt'] ) {
			wp_delete_post( $target, true );
			return 0;
		}
		$args    = array_merge(
			array(
				'ID'          => $target,
				'post_status' => 'draft',
			),
			$fields,
			$this->synced_fields( $source, $lang )
		);
		$updated = wp_update_post( wp_slash( $args ), true );
		if ( is_wp_error( $updated ) || 0 === $updated ) {
			wp_delete_post( $target, true );
			return 0;
		}
		$this->polylang->link_translation( $source->ID, $target, $lang );
		$this->polylang->copy_to_translation( $source->ID, $target, $lang );

		/**
		 * Fires once for each translation the machine translation action created.
		 *
		 * @param int    $source_id Source post ID.
		 * @param int    $target_id New translation ID.
		 * @param string $lang      Target language slug.
		 * @param string $provider  Provider used (`google` or `gemini`).
		 */
		do_action( 'cfpll_after_machine_translation', $source->ID, $target, $lang, $provider );
		return $target;
	}

	/**
	 * Fields Polylang's save sync would write onto the group, as BULK-17 does for bulk drafts.
	 *
	 * @param \WP_Post $source Source post.
	 * @param string   $lang   Target language.
	 * @return array<string, mixed>
	 */
	private function synced_fields( \WP_Post $source, string $lang ): array {
		$sync   = $this->polylang->polylang_sync_keys();
		$fields = array();
		foreach ( array( 'comment_status', 'ping_status', 'menu_order' ) as $key ) {
			if ( in_array( $key, $sync, true ) ) {
				$fields[ $key ] = $source->$key;
			}
		}
		if ( in_array( 'post_date', $sync, true ) ) {
			$fields['post_date']     = $source->post_date;
			$fields['post_date_gmt'] = $source->post_date_gmt;
			$fields['edit_date']     = true;
		}
		if ( in_array( 'post_parent', $sync, true ) && $source->post_parent > 0 ) {
			$fields['post_parent'] = (int) ( $this->polylang->post_translations( (int) $source->post_parent )[ $lang ] ?? 0 );
		}
		return $fields;
	}

	/**
	 * Registers the two query args as removable.
	 *
	 * @param mixed $args Removable args.
	 * @return mixed
	 */
	public function removable_query_args( $args ) {
		if ( ! is_array( $args ) ) {
			return $args;
		}
		$args[] = self::CREATED_ARG;
		$args[] = self::SKIPPED_ARG;
		return $args;
	}

	/**
	 * Prints the result notice on a post list.
	 */
	public function admin_notices(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen instanceof \WP_Screen || 'edit' !== $screen->base ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only counts from the redirect, read with absint().
		$created = isset( $_GET[ self::CREATED_ARG ] ) && is_scalar( $_GET[ self::CREATED_ARG ] ) ? absint( wp_unslash( $_GET[ self::CREATED_ARG ] ) ) : null;
		$skipped = isset( $_GET[ self::SKIPPED_ARG ] ) && is_scalar( $_GET[ self::SKIPPED_ARG ] ) ? absint( wp_unslash( $_GET[ self::SKIPPED_ARG ] ) ) : 0;
		// phpcs:enable
		if ( null === $created ) {
			return;
		}
		$message = 0 === $created
			? __( 'No translations were missing.', 'companion-for-polylang' )
			: sprintf(
				/* translators: %d: number of translations created. */
				_n( '%d translation created.', '%d translations created.', $created, 'companion-for-polylang' ),
				$created
			);
		if ( $skipped > 0 ) {
			$message .= ' ' . sprintf(
				/* translators: %d: number of posts skipped. */
				_n( '%d post was skipped.', '%d posts were skipped.', $skipped, 'companion-for-polylang' ),
				$skipped
			);
		}
		printf(
			'<div class="notice %s is-dismissible"><p>%s</p></div>',
			esc_attr( $skipped > 0 ? 'notice-warning' : ( 0 === $created ? 'notice-info' : 'notice-success' ) ),
			esc_html( $message )
		);
	}
}
