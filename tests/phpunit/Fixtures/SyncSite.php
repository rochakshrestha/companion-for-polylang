<?php
/**
 * Shared site set-up for the SYNC tests (docs/specs/sync.md).
 *
 * @package ToolkitForPolylang
 */

namespace ToolkitForPolylang\Tests\Fixtures;

use ToolkitForPolylang\Admin\Settings;
use ToolkitForPolylang\Options;
use ToolkitForPolylang\Plugin;
use WP_Post;

/**
 * Builds a three-language site (en default, fr, ne) with the spec's post types and Polylang's sync.
 *
 * The module is found only by its id `sync` and configured only through `tkpll_settings`, so these
 * tests depend on nothing but the surface the spec names.
 *
 * The test database has no languages when Polylang initialises, so Polylang builds neither
 * PLL()->posts (PLL_CRUD_Posts, whose `save_post` fires `pll_save_post`), PLL()->links nor its admin
 * sync (the live meta sync, the `pll_save_post` copy and the "+" copy on `use_block_editor_for_post`).
 * set_up_sync_site() builds them once the languages exist, the way PLL_Base::init(),
 * PLL_Admin_Base::init() and modules/sync/load.php do in a real request.
 */
trait SyncSite {

	/**
	 * Translated custom post type of the spec.
	 *
	 * @var string
	 */
	protected static string $product = 'product';

	/**
	 * Custom post type that Polylang does not translate.
	 *
	 * @var string
	 */
	protected static string $internal_log = 'internal_log';

	/**
	 * Plugin instance built by boot_sync().
	 *
	 * @var Plugin|null
	 */
	protected ?Plugin $sync_plugin = null;

	/**
	 * Polylang objects and options before set-up, restored in tear_down_sync_site().
	 *
	 * @var array<string, mixed>
	 */
	private array $previous_pll = array();

	/**
	 * Languages, post types, and Polylang's CRUD, links and sync objects, with every sync option off.
	 *
	 * @param string[] $sync_options  Polylang's `options['sync']`.
	 * @param bool     $media_support Polylang's `media_support`.
	 */
	protected function set_up_sync_site( array $sync_options = array(), bool $media_support = false ): void {
		$model = PLL()->model;
		foreach ( array( array( 'English', 'en', 'en_US', 'gb' ), array( 'Français', 'fr', 'fr_FR', 'fr' ), array( 'नेपाली', 'ne', 'ne_NP', 'np' ) ) as $i => $l ) {
			if ( ! $model->get_language( $l[1] ) ) {
				$added = $model->add_language(
					array(
						'name'       => $l[0],
						'slug'       => $l[1],
						'locale'     => $l[2],
						'rtl'        => 0,
						'term_group' => $i,
						'flag'       => $l[3],
					)
				);
				$this->assertNotInstanceOf( \WP_Error::class, $added, 'Fixture: could not create language ' . $l[1] . '.' );
			}
		}

		$type_args = array(
			'public'       => true,
			'show_in_rest' => true,
			'supports'     => array( 'title', 'editor', 'excerpt', 'custom-fields', 'thumbnail' ),
		);
		register_post_type( self::$product, $type_args );
		register_post_type( self::$internal_log, $type_args );
		add_filter(
			'pll_get_post_types',
			static function ( $types ) {
				$types[ self::$product ] = self::$product;
				unset( $types[ self::$internal_log ] );
				return $types;
			}
		);

		$pll                = PLL();
		$this->previous_pll = array(
			'links'         => $pll->links ?? null,
			'posts'         => $pll->posts ?? null,
			'sync'          => $pll->sync ?? null,
			'pref_lang'     => $pll->pref_lang ?? null,
			'media_support' => $pll->options['media_support'],
			'sync_options'  => $pll->options['sync'],
		);

		$pll->options['media_support'] = $media_support;
		$pll->options['sync']          = $sync_options;
		$model->clean_languages_cache(); // Also drops the cached list of translated post types.

		// The constructors take Polylang by reference, so pass a variable. Each reads the options now.
		$pll->links     = new \PLL_Admin_Links( $pll );
		$pll->posts     = new \PLL_CRUD_Posts( $pll );
		$sync           = new \PLL_Admin_Sync( $pll );
		$pll->sync      = $sync;
		$pll->pref_lang = $model->get_language( 'en' ); // Always defined in the admin.

		// Fixture sanity: a failure here is a broken test site, not a missing module.
		$this->assertTrue( pll_is_translated_post_type( self::$product ), 'Fixture: the product post type is not translated.' );
		$this->assertFalse( pll_is_translated_post_type( self::$internal_log ), 'Fixture: internal_log must not be translated.' );
		$this->assertSame( 10, has_action( 'save_post', array( $pll->posts, 'save_post' ) ), 'Fixture: Polylang does not fire pll_save_post.' );
		$this->assertSame( 10, has_action( 'pll_save_post', array( $sync->post_metas, 'save_object' ) ), 'Fixture: Polylang\'s meta sync is not hooked to pll_save_post.' );
		$this->assertSame( 10, has_action( 'added_post_meta', array( $sync->post_metas, 'add_meta' ) ), 'Fixture: Polylang\'s live meta sync is not hooked.' );
		$this->assertSame( 5000, has_filter( 'use_block_editor_for_post', array( $sync, 'new_post_translation' ) ), 'Fixture: Polylang\'s "+" copy is not hooked.' );
	}

	/**
	 * Restores Polylang, the post types and the simulated request.
	 */
	protected function tear_down_sync_site(): void {
		foreach ( array( 'from_post', 'new_lang', 'post_type', '_wpnonce', 'tab' ) as $key ) {
			unset( $_GET[ $key ], $_REQUEST[ $key ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		}
		$_POST = array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- simulates the request.
		unset( $GLOBALS['pagenow'], $GLOBALS['post_type'], $GLOBALS['post'] );
		_unregister_post_type( self::$product );
		_unregister_post_type( self::$internal_log );

		// The hooks these objects added are restored by WP_UnitTestCase; the objects themselves are not.
		$pll                           = PLL();
		$pll->links                    = $this->previous_pll['links'];
		$pll->posts                    = $this->previous_pll['posts'];
		$pll->sync                     = $this->previous_pll['sync'];
		$pll->pref_lang                = $this->previous_pll['pref_lang'];
		$pll->options['media_support'] = $this->previous_pll['media_support'];
		$pll->options['sync']          = $this->previous_pll['sync_options'];
		PLL()->model->clean_languages_cache();
	}

	/**
	 * Switches the module on (or off) and stores its rules, then boots a fresh plugin.
	 *
	 * @param bool                                   $enabled Value of `tkpll_settings[modules][sync]`.
	 * @param array<int, array<string, string>>|null $rules   Value of `tkpll_settings[sync][rules]`; none stored if null.
	 */
	protected function boot_sync( bool $enabled = true, ?array $rules = null ): Plugin {
		$option = array( 'modules' => array( 'sync' => $enabled ) );
		if ( null !== $rules ) {
			$option['sync'] = array( 'rules' => $rules );
		}
		update_option( Options::OPTION_NAME, $option );
		$this->sync_plugin = new Plugin();
		$this->sync_plugin->boot();
		return $this->sync_plugin;
	}

	/**
	 * Control assertion: the `sync` module exists and was booted. It fails on a base without the
	 * module, which is what makes every pending test of this suite red first.
	 */
	protected function assert_sync_booted(): void {
		$this->assertNotNull( $this->sync_plugin, 'boot_sync() was not called.' );
		$this->assertArrayHasKey( 'sync', $this->sync_plugin->registry()->all(), 'No module with id "sync" is registered.' );
		$this->assertContains( 'sync', $this->sync_plugin->registry()->booted(), 'The "sync" module did not boot.' );
	}

	/**
	 * A rule as the spec writes it.
	 *
	 * @param string $key       Meta key.
	 * @param string $post_type '' for every translated post type, or a post type.
	 * @param string $source    'any' or a language slug.
	 * @return array{key: string, post_type: string, source: string}
	 */
	protected static function rule( string $key, string $post_type = '', string $source = 'any' ): array {
		return array(
			'key'       => $key,
			'post_type' => $post_type,
			'source'    => $source,
		);
	}

	/**
	 * A user with the given role, made current. PLL()->links is rebuilt for that user: since Polylang
	 * 3.9.2, PLL_Admin_Links keeps the user who was current when it was built.
	 *
	 * @param string $role Role.
	 */
	protected function login( string $role = 'administrator' ): int {
		$id = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $id );
		$pll        = PLL();
		$pll->links = new \PLL_Admin_Links( $pll );
		return $id;
	}

	/**
	 * A published post with a language.
	 *
	 * @param string               $lang Language slug.
	 * @param array<string, mixed> $args wp_insert_post() arguments.
	 */
	protected function make_post( string $lang, array $args = array() ): int {
		$id = self::factory()->post->create( $args );
		pll_set_post_language( $id, $lang );
		return $id;
	}

	/**
	 * Linked translations in every given language, of one post type. Call before boot_sync().
	 *
	 * @param string                              $post_type Post type.
	 * @param string[]                            $langs     Language slugs.
	 * @param array<string, array<string, mixed>> $args      Language slug => more wp_insert_post() arguments.
	 * @return array<string, int> Language slug => post ID.
	 */
	protected function group( string $post_type = 'post', array $langs = array( 'en', 'fr', 'ne' ), array $args = array() ): array {
		$group = array();
		foreach ( $langs as $lang ) {
			$group[ $lang ] = $this->make_post( $lang, array_merge( array( 'post_type' => $post_type ), $args[ $lang ] ?? array() ) );
		}
		pll_save_post_translations( $group );
		$this->assertSame( $group, $this->group_of( $group[ $langs[0] ] ), 'Fixture: the translations are not linked.' );
		return $group;
	}

	/**
	 * The translation group of a post, read fresh.
	 *
	 * @param int $id Post.
	 * @return array<string, int> Language slug => post ID, in the order en, fr, ne.
	 */
	protected function group_of( int $id ): array {
		clean_object_term_cache( $id, (string) get_post_type( $id ) );
		$found = array_map( 'intval', pll_get_post_translations( $id ) );
		$group = array();
		foreach ( array( 'en', 'fr', 'ne' ) as $lang ) {
			if ( isset( $found[ $lang ] ) ) {
				$group[ $lang ] = $found[ $lang ];
			}
		}
		return $group;
	}

	/**
	 * Every value of a meta key on a post, read from the database (one entry per row, in row order).
	 *
	 * @param int    $id  Post.
	 * @param string $key Meta key.
	 * @return string[]
	 */
	protected function rows( int $id, string $key ): array {
		global $wpdb;
		return array_map(
			'strval',
			$wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM $wpdb->postmeta WHERE post_id = %d AND meta_key = %s ORDER BY meta_id", $id, $key ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		);
	}

	/**
	 * Writes meta rows straight to the database, without any meta hook (fixture set-up only).
	 *
	 * @param int                   $id     Post.
	 * @param array<string, string> $values Meta key => value.
	 */
	protected function seed( int $id, array $values ): void {
		global $wpdb;
		foreach ( $values as $key => $value ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->postmeta,
				array(
					'post_id'    => $id,
					'meta_key'   => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_query_meta_key
					'meta_value' => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_query_meta_value
				)
			);
		}
		wp_cache_delete( $id, 'post_meta' );
	}

	/**
	 * Simulates post-new.php opened from Polylang's "+" link, as the current user: the request
	 * arguments, get_default_post_to_edit() and `use_block_editor_for_post`, where Polylang copies
	 * terms and metas at priority 5000. Polylang copies once per source post and request.
	 *
	 * @param int    $source_id Source post (sent as `from_post`).
	 * @param string $lang      Target language (sent as `new_lang`).
	 * @return WP_Post The new auto-draft.
	 */
	protected function new_translation( int $source_id, string $lang ): WP_Post {
		$post_type = (string) get_post_type( $source_id );
		$request   = array(
			'from_post' => (string) $source_id,
			'new_lang'  => $lang,
			'post_type' => $post_type,
			'_wpnonce'  => wp_create_nonce( 'new-post-translation' ),
		);
		foreach ( $request as $key => $value ) {
			$_GET[ $key ]     = $value; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
			$_REQUEST[ $key ] = $value; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		}
		$GLOBALS['pagenow']   = 'post-new.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- simulates the request.
		$GLOBALS['post_type'] = $post_type; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- simulates the request.

		// Built for the current user (Polylang 3.9.2+). PLL_Admin_Sync holds PLL()->links by reference.
		$pll        = PLL();
		$pll->links = new \PLL_Admin_Links( $pll );

		$post            = get_default_post_to_edit( $post_type, true );
		$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- post-new.php sets it.
		apply_filters( 'use_block_editor_for_post', true, $post );
		return $post;
	}

	/**
	 * SQL statements a callback runs, with numbers replaced by N so new IDs and dates compare equal.
	 *
	 * @param callable $run Callback.
	 * @return string[]
	 */
	protected function queries( callable $run ): array {
		$sql      = array();
		$recorder = static function ( $query ) use ( &$sql ) {
			$sql[] = (string) preg_replace( '/\d+/', 'N', (string) $query );
			return $query;
		};
		add_filter( 'query', $recorder, PHP_INT_MAX );
		$run();
		remove_filter( 'query', $recorder, PHP_INT_MAX );
		return $sql;
	}

	/**
	 * Runs a callback once to warm the caches it reads, then returns the statements of a second run.
	 *
	 * @param callable $run Callback.
	 * @return string[]
	 */
	protected function measure( callable $run ): array {
		$run();
		return $this->queries( $run );
	}

	/**
	 * The module's settings tab, rendered for the current user.
	 */
	protected function render_tab(): string {
		$_GET['tab'] = 'sync'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		ob_start();
		( new Settings( $this->sync_plugin ?? new Plugin() ) )->render();
		return (string) ob_get_clean();
	}

	/**
	 * Visible text of some HTML, entities decoded and whitespace collapsed.
	 *
	 * @param string $html HTML.
	 */
	protected function text( string $html ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) ) );
	}
}
