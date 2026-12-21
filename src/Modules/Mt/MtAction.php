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
	 * Query arg: translations not attempted because the per-run request cap was reached.
	 */
	public const CAPPED_ARG = 'cfpll_mt_capped';

	/**
	 * Query arg: requests that were still rate-limited after a retry.
	 */
	public const RATE_ARG = 'cfpll_mt_rate_limited';

	/**
	 * Non-autoloaded option: response cache hash => translated fields.
	 */
	public const CACHE_OPTION = 'cfpll_mt_cache';

	/**
	 * Non-autoloaded option: last run's local usage counts.
	 */
	public const LAST_OPTION = 'cfpll_mt_last_run';

	/**
	 * Post meta marker on translations created automatically on save: a hash of the fields written,
	 * so a manual edit makes the translation stop being updated automatically.
	 */
	public const AUTO_META = '_cfpll_mt_auto';

	/**
	 * Post meta on translations created automatically on save: the source post ID, allowing their
	 * group links to be restored if a later save (such as the block editor's legacy metabox save)
	 * overwrites the source's translation group with stale fields.
	 */
	public const SOURCE_META = '_cfpll_mt_source';

	/**
	 * Posts per action.
	 */
	public const LIMIT = 10;

	/**
	 * Most cache entries kept.
	 */
	private const CACHE_LIMIT = 200;

	/**
	 * Requests made in this action.
	 *
	 * @var int
	 */
	private int $requests = 0;

	/**
	 * Characters sent in this action.
	 *
	 * @var int
	 */
	private int $characters = 0;

	/**
	 * Cache hits in this action.
	 *
	 * @var int
	 */
	private int $cache_hits = 0;

	/**
	 * Translations stopped by the cap in this action.
	 *
	 * @var int
	 */
	private int $capped = 0;

	/**
	 * Requests still rate-limited after a retry.
	 *
	 * @var int
	 */
	private int $rate_limited = 0;

	/**
	 * Request cap for this action.
	 *
	 * @var int
	 */
	private int $cap = 100;

	/**
	 * Whether the response cache is on for this action.
	 *
	 * @var bool
	 */
	private bool $use_cache = true;

	/**
	 * Loaded response cache.
	 *
	 * @var array<string, array{title: string, content: string, excerpt: string}>
	 */
	private array $cache = array();

	/**
	 * Whether the response cache was loaded.
	 *
	 * @var bool
	 */
	private bool $cache_loaded = false;

	/**
	 * Whether automatic save translation is currently creating or updating a translation.
	 *
	 * @var bool
	 */
	private bool $auto_running = false;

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
	 * Resets the per-run counters, cap and cache for a bulk action or a save.
	 *
	 * @param array<string, mixed> $settings Module settings.
	 */
	private function begin_run( array $settings ): void {
		$this->cap          = max( 1, min( 1000, (int) ( $settings['max_requests'] ?? 100 ) ) );
		$this->use_cache    = ! empty( $settings['cache'] );
		$this->requests     = 0;
		$this->characters   = 0;
		$this->cache_hits   = 0;
		$this->capped       = 0;
		$this->rate_limited = 0;
		$this->cache        = array();
		$this->cache_loaded = false;
	}

	/**
	 * Automatically creates missing translations and updates auto-created ones after a post is saved.
	 *
	 * @param mixed $post_id     Post ID.
	 * @param mixed $post        Saved post.
	 * @param mixed $update      Whether this is an update.
	 * @param mixed $post_before Post before the update, or null on creation.
	 */
	public function on_save( $post_id, $post, $update, $post_before ): void {
		unset( $post_id, $update );
		if ( $this->auto_running || ! $post instanceof \WP_Post ) {
			return;
		}
		if ( wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( in_array( $post->post_status, array( 'auto-draft', 'trash', 'inherit', 'revision' ), true ) ) {
			return;
		}
		$settings = $this->module->settings();
		if ( empty( $settings['auto_translate'] ) || ! $this->has_key() || ! $this->allowed( $post->post_type ) || ! current_user_can( 'read_post', $post->ID ) ) {
			return;
		}
		if ( '' !== get_post_meta( $post->ID, self::AUTO_META, true ) ) {
			return;
		}
		$this->auto_running = true;
		try {
			$this->begin_run( $settings );
			$this->link_auto_targets( $post );
			if ( ! ( $post_before instanceof \WP_Post && 'auto-draft' !== $post_before->post_status && $this->same_source_fields( $post_before, $post ) ) ) {
				$this->translate( (int) $post->ID, $post->post_type, $settings, true );
			}
		} finally {
			$this->auto_running = false;
		}
	}

	/**
	 * Restores the translation group links of auto-created translations of a source post.
	 *
	 * The block editor saves its legacy metabox form in a second post.php request with translation
	 * fields captured before auto-translation ran. Polylang then saves those stale empty fields and
	 * replaces the source's group with only the source. Re-linking the target posts by their source
	 * marker repairs that overwrite without creating new posts or calling the provider.
	 *
	 * @param \WP_Post $source Source post.
	 */
	private function link_auto_targets( \WP_Post $source ): void {
		$source_lang = $this->polylang->post_language( $source->ID );
		if ( null === $source_lang ) {
			return;
		}
		$targets = get_posts(
			array(
				'post_type'   => $source->post_type,
				'post_status' => array( 'draft', 'publish', 'pending', 'private', 'future' ),
				'numberposts' => -1,
				'fields'      => 'ids',
				'meta_key'    => self::SOURCE_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Lookup by the auto-translation source marker.
				'meta_value'  => (string) $source->ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Lookup by the auto-translation source marker.
				'lang'        => '',
			)
		);
		if ( ! is_array( $targets ) || array() === $targets ) {
			return;
		}
		$group = $this->polylang->post_translations( $source->ID );
		foreach ( $targets as $target_id ) {
			$target_id = (int) $target_id;
			$target    = get_post( $target_id );
			if ( ! $target instanceof \WP_Post || $target->post_type !== $source->post_type || in_array( $target->post_status, array( 'trash', 'auto-draft' ), true ) ) {
				continue;
			}
			$lang = $this->polylang->post_language( $target_id );
			if ( null === $lang || $lang === $source_lang ) {
				continue;
			}
			if ( isset( $group[ $lang ] ) && (int) $group[ $lang ] === $target_id ) {
				continue;
			}
			if ( isset( $group[ $lang ] ) && get_post( (int) $group[ $lang ] ) instanceof \WP_Post ) {
				continue;
			}
			$this->polylang->link_translation( $source->ID, $target_id, $lang );
			$group = $this->polylang->post_translations( $source->ID );
		}
	}

	/**
	 * Whether two posts have the same translated source fields.
	 *
	 * @param \WP_Post $before Post before the update.
	 * @param \WP_Post $after  Post after the update.
	 */
	private function same_source_fields( \WP_Post $before, \WP_Post $after ): bool {
		return (string) $before->post_title === (string) $after->post_title
			&& (string) $before->post_content === (string) $after->post_content
			&& (string) $before->post_excerpt === (string) $after->post_excerpt;
	}

	/**
	 * Hash of the title, content and excerpt fields.
	 *
	 * @param array<string, string> $fields Fields keyed title, content, excerpt.
	 */
	private function fields_hash( array $fields ): string {
		return hash(
			'sha256',
			(string) wp_json_encode(
				array(
					'title'   => (string) ( $fields['title'] ?? '' ),
					'content' => (string) ( $fields['content'] ?? '' ),
					'excerpt' => (string) ( $fields['excerpt'] ?? '' ),
				),
				JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
			)
		);
	}

	/**
	 * Whether an existing translation was created automatically and has not been edited by hand since.
	 *
	 * @param \WP_Post $target Translation post.
	 */
	private function is_auto_editable( \WP_Post $target ): bool {
		$marker = get_post_meta( $target->ID, self::AUTO_META, true );
		if ( ! is_string( $marker ) || '' === $marker ) {
			return false;
		}
		return hash_equals(
			$marker,
			$this->fields_hash(
				array(
					'title'   => (string) $target->post_title,
					'content' => (string) $target->post_content,
					'excerpt' => (string) $target->post_excerpt,
				)
			)
		);
	}

	/**
	 * Updates the translated fields of an auto-created translation, keeping its status and slug.
	 *
	 * @param \WP_Post                                               $target     Translation post.
	 * @param array{title: string, content: string, excerpt: string} $translated Translated fields.
	 * @param int                                                    $source_id  Source post ID.
	 */
	private function update_auto( \WP_Post $target, array $translated, int $source_id ): bool {
		$fields  = array(
			'title'   => (string) ( $translated['title'] ?? '' ),
			'content' => (string) ( $translated['content'] ?? '' ),
			'excerpt' => (string) ( $translated['excerpt'] ?? '' ),
		);
		$updated = wp_update_post(
			wp_slash(
				array(
					'ID'           => $target->ID,
					'post_title'   => $fields['title'],
					'post_content' => $fields['content'],
					'post_excerpt' => $fields['excerpt'],
				)
			),
			true
		);
		if ( is_wp_error( $updated ) || 0 === $updated ) {
			return false;
		}
		update_post_meta( $target->ID, self::AUTO_META, $this->fields_hash( $fields ) );
		update_post_meta( $target->ID, self::SOURCE_META, (string) $source_id );
		return true;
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

		$settings = $this->module->settings();
		$this->begin_run( $settings );

		$ids     = array_values( array_unique( array_map( 'intval', array_filter( (array) $post_ids, 'is_numeric' ) ) ) );
		$skipped = max( 0, count( $ids ) - self::LIMIT );
		$created = 0;
		foreach ( array_slice( $ids, 0, self::LIMIT ) as $post_id ) {
			$result = $this->translate( $post_id, $post_type, $settings );
			if ( null === $result ) {
				++$skipped;
				continue;
			}
			$created += $result['created'];
			if ( $result['failed'] ) {
				++$skipped;
			}
		}

		update_option(
			self::LAST_OPTION,
			array(
				'time'         => time(),
				'provider'     => isset( $settings['provider'] ) && is_string( $settings['provider'] ) ? $settings['provider'] : 'google',
				'requests'     => $this->requests,
				'characters'   => $this->characters,
				'cache_hits'   => $this->cache_hits,
				'created'      => $created,
				'skipped'      => $skipped,
				'capped'       => $this->capped,
				'rate_limited' => $this->rate_limited,
			),
			false
		);

		return add_query_arg(
			array(
				self::CREATED_ARG => $created,
				self::SKIPPED_ARG => $skipped,
				self::CAPPED_ARG  => $this->capped,
				self::RATE_ARG    => $this->rate_limited,
			),
			remove_query_arg( array( self::CREATED_ARG, self::SKIPPED_ARG, self::CAPPED_ARG, self::RATE_ARG ), $redirect_to )
		);
	}

	/**
	 * Creates missing translations of one selected post.
	 *
	 * @param int                  $post_id   Post ID.
	 * @param string               $post_type Post type.
	 * @param array<string, mixed> $settings  Module settings.
	 * @param bool                 $auto      Whether this is an automatic save translation.
	 * @return array{created: int, failed: bool}|null
	 */
	private function translate( int $post_id, string $post_type, array $settings, bool $auto = false ): ?array {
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
		$provider = isset( $settings['provider'] ) && is_string( $settings['provider'] ) ? $settings['provider'] : 'google';
		$source   = $this->language_code( $lang );

		foreach ( $this->polylang->language_slugs() as $target_lang ) {
			if ( $target_lang === $lang ) {
				continue;
			}
			$target_post = isset( $existing[ $target_lang ] ) ? get_post( (int) $existing[ $target_lang ] ) : null;
			$update_auto = false;
			if ( $target_post instanceof \WP_Post ) {
				if ( ! $auto || ! $this->is_auto_editable( $target_post ) ) {
					continue;
				}
				$update_auto = true;
			}
			if ( ! $this->polylang->can_translate( $target_lang ) ) {
				$failed = true;
				continue;
			}
			if ( $post->post_parent > 0 && in_array( 'post_parent', $this->polylang->polylang_sync_keys(), true ) && 0 === (int) ( $this->polylang->post_translations( (int) $post->post_parent )[ $target_lang ] ?? 0 ) ) {
				$failed = true;
				continue;
			}
			$target     = $this->language_code( $target_lang );
			$translated = $this->cached( $fields, $source, $target, $provider, $settings );
			if ( null !== $translated ) {
				++$this->cache_hits;
			} else {
				if ( $this->requests >= $this->cap ) {
					++$this->capped;
					$failed = true;
					continue;
				}
				++$this->requests;
				$this->characters += strlen( $fields['title'] ) + strlen( $fields['content'] ) + strlen( $fields['excerpt'] );
				$translated        = $this->provider->translate( $fields, $source, $target, $settings, $this->key() );
				if ( is_wp_error( $translated ) ) {
					if ( 'mt_rate_limited' === $translated->get_error_code() ) {
						++$this->rate_limited;
					}
					$failed = true;
					continue;
				}
				$this->remember( $fields, $source, $target, $provider, $settings, $translated );
			}
			if ( $update_auto ) {
				if ( ! $this->update_auto( $target_post, $translated, (int) $post->ID ) ) {
					$failed = true;
				}
			} elseif ( $this->create( $post, $translated, $target_lang, $provider, $auto ) > 0 ) {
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
	 * @param bool                                                   $auto       Whether to mark the translation as auto-created.
	 */
	private function create( \WP_Post $source, array $translated, string $lang, string $provider, bool $auto = false ): int {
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
		if ( $auto ) {
			update_post_meta( $target, self::SOURCE_META, (string) $source->ID );
		}
		$linked = false;
		try {
			$fields = array(
				'post_title'   => (string) ( $translated['title'] ?? '' ),
				'post_content' => (string) ( $translated['content'] ?? '' ),
				'post_excerpt' => (string) ( $translated['excerpt'] ?? '' ),
			);
			if ( '' === $fields['post_title'] && '' === $fields['post_content'] && '' === $fields['post_excerpt'] ) {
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
				return 0;
			}
			$this->polylang->link_translation( $source->ID, $target, $lang );
			$source_group = $this->polylang->post_translations( $source->ID );
			$target_group = $this->polylang->post_translations( $target );
			if ( ! $this->is_linked( $source_group, $source->ID, $target, $lang ) || ! $this->is_linked( $target_group, $source->ID, $target, $lang ) ) {
				return 0;
			}
			$linked = true;
			$this->polylang->copy_to_translation( $source->ID, $target, $lang );
			if ( $auto ) {
				update_post_meta(
					$target,
					self::AUTO_META,
					$this->fields_hash(
						array(
							'title'   => (string) ( $translated['title'] ?? '' ),
							'content' => (string) ( $translated['content'] ?? '' ),
							'excerpt' => (string) ( $translated['excerpt'] ?? '' ),
						)
					)
				);
			}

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
		} finally {
			if ( ! $linked ) {
				wp_delete_post( $target, true );
			}
		}
	}

	/**
	 * Whether a translation group contains the source and the new target in their languages.
	 *
	 * @param array<string, int> $group   Translation group keyed by language slug.
	 * @param int                $source  Source post ID.
	 * @param int                $target  New translation ID.
	 * @param string             $lang    Target language slug.
	 */
	private function is_linked( array $group, int $source, int $target, string $lang ): bool {
		$source_lang = $this->polylang->post_language( $source );
		if ( null === $source_lang ) {
			return false;
		}
		return isset( $group[ $source_lang ], $group[ $lang ] )
			&& (int) $group[ $source_lang ] === $source
			&& (int) $group[ $lang ] === $target;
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
		$args[] = self::CAPPED_ARG;
		$args[] = self::RATE_ARG;
		return $args;
	}

	/**
	 * Loads the response cache option once per action.
	 */
	private function load_cache(): void {
		if ( $this->cache_loaded ) {
			return;
		}
		$this->cache_loaded = true;
		$stored             = get_option( self::CACHE_OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		foreach ( $stored as $key => $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['title'], $entry['content'], $entry['excerpt'] ) ) {
				continue;
			}
			$this->cache[ (string) $key ] = array(
				'title'   => (string) $entry['title'],
				'content' => (string) $entry['content'],
				'excerpt' => (string) $entry['excerpt'],
			);
		}
	}

	/**
	 * A cached translation for unchanged provider, model, language and fields, or null.
	 *
	 * @param array{title: string, content: string, excerpt: string} $fields   Source fields.
	 * @param string                                                 $source   Source language code.
	 * @param string                                                 $target   Target language code.
	 * @param string                                                 $provider Provider slug.
	 * @param array<string, mixed>                                   $settings Settings.
	 * @return array{title: string, content: string, excerpt: string}|null
	 */
	private function cached( array $fields, string $source, string $target, string $provider, array $settings ): ?array {
		if ( ! $this->use_cache ) {
			return null;
		}
		$this->load_cache();
		$key = $this->cache_key( $fields, $source, $target, $provider, $settings );
		return $this->cache[ $key ] ?? null;
	}

	/**
	 * Stores one successful translation in the response cache.
	 *
	 * @param array{title: string, content: string, excerpt: string} $fields     Source fields.
	 * @param string                                                 $source     Source language code.
	 * @param string                                                 $target     Target language code.
	 * @param string                                                 $provider   Provider slug.
	 * @param array<string, mixed>                                   $settings   Settings.
	 * @param array{title: string, content: string, excerpt: string} $translated Result.
	 */
	private function remember( array $fields, string $source, string $target, string $provider, array $settings, array $translated ): void {
		if ( ! $this->use_cache ) {
			return;
		}
		$this->load_cache();
		$this->cache[ $this->cache_key( $fields, $source, $target, $provider, $settings ) ] = array(
			'title'   => (string) ( $translated['title'] ?? '' ),
			'content' => (string) ( $translated['content'] ?? '' ),
			'excerpt' => (string) ( $translated['excerpt'] ?? '' ),
		);
		if ( count( $this->cache ) > self::CACHE_LIMIT ) {
			$this->cache = array_slice( $this->cache, -self::CACHE_LIMIT, null, true );
		}
		update_option( self::CACHE_OPTION, $this->cache, false );
	}

	/**
	 * Cache key: provider, model, source and target language and the exact fields, never the API key.
	 *
	 * @param array{title: string, content: string, excerpt: string} $fields   Source fields.
	 * @param string                                                 $source   Source language code.
	 * @param string                                                 $target   Target language code.
	 * @param string                                                 $provider Provider slug.
	 * @param array<string, mixed>                                   $settings Settings.
	 */
	private function cache_key( array $fields, string $source, string $target, string $provider, array $settings ): string {
		return hash(
			'sha256',
			(string) wp_json_encode(
				array(
					'provider' => $provider,
					'model'    => 'gemini' === $provider ? (string) ( $settings['model'] ?? '' ) : '',
					'source'   => $source,
					'target'   => $target,
					'fields'   => $fields,
				),
				JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
			)
		);
	}

	/**
	 * Prints the pre-run estimate script on the post list: sums the visible selected posts' missing
	 * target languages, characters and the configured cap, updating as checkboxes change.
	 */
	public function estimate_script(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen instanceof \WP_Screen || 'edit' !== $screen->base || ! $this->has_key() || ! $this->allowed( $screen->post_type ) ) {
			return;
		}
		$items = array();
		if ( isset( $GLOBALS['wp_list_table'] ) && is_object( $GLOBALS['wp_list_table'] ) && isset( $GLOBALS['wp_list_table']->items ) && is_array( $GLOBALS['wp_list_table']->items ) ) {
			$items = $GLOBALS['wp_list_table']->items;
		} elseif ( isset( $GLOBALS['wp_query'] ) && is_object( $GLOBALS['wp_query'] ) && isset( $GLOBALS['wp_query']->posts ) && is_array( $GLOBALS['wp_query']->posts ) ) {
			$items = $GLOBALS['wp_query']->posts;
		}
		$languages = $this->polylang->language_slugs();
		$estimate  = array();
		foreach ( $items as $item ) {
			if ( ! $item instanceof \WP_Post || $item->post_type !== $screen->post_type ) {
				continue;
			}
			$lang     = $this->polylang->post_language( $item->ID );
			$missing  = 0;
			$existing = $this->polylang->post_translations( $item->ID );
			foreach ( $languages as $target ) {
				if ( $target === $lang ) {
					continue;
				}
				if ( isset( $existing[ $target ] ) && get_post( (int) $existing[ $target ] ) instanceof \WP_Post ) {
					continue;
				}
				++$missing;
			}
			$chars                          = ( function_exists( 'mb_strlen' ) ? mb_strlen( (string) $item->post_title ) : strlen( (string) $item->post_title ) )
				+ ( function_exists( 'mb_strlen' ) ? mb_strlen( (string) $item->post_content ) : strlen( (string) $item->post_content ) )
				+ ( function_exists( 'mb_strlen' ) ? mb_strlen( (string) $item->post_excerpt ) : strlen( (string) $item->post_excerpt ) );
			$estimate[ (string) $item->ID ] = array(
				'targets' => $missing,
				'chars'   => $chars,
			);
		}
		$settings = $this->module->settings();
		$config   = array(
			'posts' => $estimate,
			'cap'   => max( 1, min( 1000, (int) ( $settings['max_requests'] ?? 100 ) ) ),
			'limit' => self::LIMIT,
		);
		$js       = 'var c=' . wp_json_encode( $config ) . ';'
			. 'var n=document.getElementById("cfpll-mt-estimate");if(!n){return;}var p=n.querySelector("p");'
			. 'function u(){var b=document.querySelectorAll("input[name=\\"post[]\\"]:checked"),r=0,ch=0,m=0;'
			. 'for(var i=0;i<b.length&&i<c.limit;i++){var d=c.posts[b[i].value];if(!d){continue;}r+=d.targets;ch+=d.chars*d.targets;m++;}'
			. 'if(!m){p.textContent=' . wp_json_encode( __( 'Machine translation estimate: select posts to see how many requests and characters the bulk action will send. A run makes at most one request per missing language per post, for up to 10 posts, and is stopped at the maximum requests per run setting.', 'companion-for-polylang' ) ) . ';return;}'
			. 'var done=Math.min(r,c.cap);p.textContent=' . wp_json_encode( __( 'Machine translation estimate for the selected posts:', 'companion-for-polylang' ) ) . '+" "+done+" "'
			. '+' . wp_json_encode( __( 'request(s) up to the cap of', 'companion-for-polylang' ) ) . '+" "+c.cap+", ~"+ch+" "'
			. '+' . wp_json_encode( __( 'character(s) of text sent; cached translations need no request.', 'companion-for-polylang' ) ) . ';}'
			. 'document.addEventListener("change",function(e){if(e.target&&e.target.name==="post[]"){u();}});u();';
		wp_print_inline_script_tag( $js );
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
		$capped  = isset( $_GET[ self::CAPPED_ARG ] ) && is_scalar( $_GET[ self::CAPPED_ARG ] ) ? absint( wp_unslash( $_GET[ self::CAPPED_ARG ] ) ) : 0;
		$limited = isset( $_GET[ self::RATE_ARG ] ) && is_scalar( $_GET[ self::RATE_ARG ] ) ? absint( wp_unslash( $_GET[ self::RATE_ARG ] ) ) : 0;
		// phpcs:enable
		if ( null === $created ) {
			$object = get_post_type_object( $screen->post_type );
			if ( null !== $object && $this->has_key() && $this->allowed( $screen->post_type ) ) {
				echo '<div class="notice notice-info inline" id="cfpll-mt-estimate"><p>' . esc_html__( 'Machine translation estimate: select posts to see how many requests and characters the bulk action will send. A run makes at most one request per missing language per post, for up to 10 posts, and is stopped at the maximum requests per run setting.', 'companion-for-polylang' ) . '</p></div>';
			}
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
		if ( $capped > 0 ) {
			$message .= ' ' . sprintf(
				/* translators: %d: number of translations stopped by the cap. */
				_n( '%d translation was stopped by the maximum requests per run setting.', '%d translations were stopped by the maximum requests per run setting.', $capped, 'companion-for-polylang' ),
				$capped
			);
		}
		if ( $limited > 0 ) {
			$message .= ' ' . __( 'Some provider requests were rate-limited; wait a little and run the action again.', 'companion-for-polylang' );
		}
		printf(
			'<div class="notice %s is-dismissible"><p>%s</p></div>',
			esc_attr( $skipped > 0 ? 'notice-warning' : ( 0 === $created ? 'notice-info' : 'notice-success' ) ),
			esc_html( $message )
		);
	}
}
