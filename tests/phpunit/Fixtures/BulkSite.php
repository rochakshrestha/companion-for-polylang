<?php
/**
 * Shared site set-up for the BULK tests (docs/specs/bulk.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Fixtures;

use CompanionForPolylang\Options;
use CompanionForPolylang\Plugin;

/**
 * Builds a three-language site (en default, fr, ne) and runs the posts bulk action as edit.php does.
 *
 * The module is found only by its id `bulk` and configured only through `cfpll_settings`. Its bulk
 * action is found by its label. The test database has no languages when Polylang initialises, so
 * set_up_bulk_site() builds Polylang's CRUD, links and admin sync objects once the languages exist,
 * the way PLL_Base::init(), PLL_Admin_Base::init() and modules/sync/load.php do in a real request.
 */
trait BulkSite {

	/**
	 * Translated custom post type.
	 *
	 * @var string
	 */
	protected static string $book = 'cfpll_book';

	/**
	 * Custom post type that Polylang does not translate.
	 *
	 * @var string
	 */
	protected static string $memo = 'cfpll_memo';

	/**
	 * Plugin instance built by boot_bulk().
	 *
	 * @var Plugin|null
	 */
	protected ?Plugin $bulk_plugin = null;

	/**
	 * Calls to `cfpll_after_bulk_translation`, each as [ source_id, target_id, lang ].
	 *
	 * @var array<int, array{0: mixed, 1: mixed, 2: mixed}>
	 */
	protected array $bulk_calls = array();

	/**
	 * Polylang objects and options before set-up, restored in tear_down_bulk_site().
	 *
	 * @var array<string, mixed>
	 */
	private array $previous_bulk_pll = array();

	/**
	 * Languages, post types, Polylang's CRUD, links and sync objects, and a listener on the module's action.
	 *
	 * @param string[] $sync Polylang's `sync` option for the test.
	 */
	protected function set_up_bulk_site( array $sync = array( 'taxonomies', 'post_meta', '_thumbnail_id' ) ): void {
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
			'hierarchical' => true,
			'supports'     => array( 'title', 'editor', 'excerpt', 'page-attributes' ),
		);
		register_post_type( self::$book, $type_args );
		register_post_type( self::$memo, $type_args );
		add_filter(
			'pll_get_post_types',
			static function ( $types ) {
				$types[ self::$book ] = self::$book;
				unset( $types[ self::$memo ] );
				return $types;
			}
		);

		$pll                     = PLL();
		$this->previous_bulk_pll = array(
			'links'         => $pll->links ?? null,
			'posts'         => $pll->posts ?? null,
			'sync'          => $pll->sync ?? null,
			'pref_lang'     => $pll->pref_lang ?? null,
			'media_support' => $pll->options['media_support'],
			'sync_options'  => $pll->options['sync'],
		);

		$pll->options['media_support'] = true;
		$pll->options['sync']          = $sync;
		$model->clean_languages_cache(); // Also drops the cached list of translated post types.

		// The constructors take Polylang by reference, so pass a variable.
		$pll->links     = new \PLL_Admin_Links( $pll );
		$pll->posts     = new \PLL_CRUD_Posts( $pll );
		$pll->sync      = new \PLL_Admin_Sync( $pll );
		$pll->pref_lang = $model->get_language( 'en' );

		// Fixture sanity: a failure here is a broken test site, not a missing module.
		$this->assertTrue( pll_is_translated_post_type( 'post' ), 'Fixture: posts are not translated.' );
		$this->assertTrue( pll_is_translated_post_type( self::$book ), 'Fixture: the custom post type is not translated.' );
		$this->assertFalse( pll_is_translated_post_type( self::$memo ), 'Fixture: the memo type must stay untranslated.' );
		$this->assertInstanceOf( \PLL_Admin_Sync::class, PLL()->sync, 'Fixture: Polylang\'s admin sync was not built.' );

		add_action(
			'cfpll_after_bulk_translation',
			function ( $source_id = null, $target_id = null, $lang = null ) {
				$this->bulk_calls[] = array( $source_id, $target_id, $lang );
			},
			10,
			3
		);
	}

	/**
	 * Clears the simulated request and restores Polylang.
	 */
	protected function tear_down_bulk_site(): void {
		unset( $GLOBALS['post_type'], $_REQUEST['_wpnonce'], $_GET['cfpll_bulk_created'], $_GET['cfpll_bulk_skipped'], $_GET['tab'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		_unregister_post_type( self::$book );
		_unregister_post_type( self::$memo );

		// The hooks these objects added are restored by WP_UnitTestCase; the objects themselves are not.
		$pll                           = PLL();
		$pll->links                    = $this->previous_bulk_pll['links'];
		$pll->posts                    = $this->previous_bulk_pll['posts'];
		$pll->sync                     = $this->previous_bulk_pll['sync'];
		$pll->pref_lang                = $this->previous_bulk_pll['pref_lang'];
		$pll->options['media_support'] = $this->previous_bulk_pll['media_support'];
		$pll->options['sync']          = $this->previous_bulk_pll['sync_options'];
		PLL()->model->clean_languages_cache();
	}

	/**
	 * Switches the module on (or off) and stores its settings, then boots a fresh plugin.
	 *
	 * @param bool                 $enabled  Value of `cfpll_settings[modules][bulk]`.
	 * @param array<string, mixed> $settings Value of `cfpll_settings[bulk]`; the module's defaults if empty.
	 */
	protected function boot_bulk( bool $enabled = true, array $settings = array() ): Plugin {
		$option = array( 'modules' => array( 'bulk' => $enabled ) );
		if ( array() !== $settings ) {
			$option['bulk'] = $settings;
		}
		update_option( Options::OPTION_NAME, $option );
		$this->bulk_plugin = new Plugin();
		$this->bulk_plugin->boot();
		return $this->bulk_plugin;
	}

	/**
	 * Control assertion: the `bulk` module exists and was booted. It fails on a base without the module,
	 * which is what makes every pending test of this suite red first.
	 */
	protected function assert_bulk_booted(): void {
		$this->assertNotNull( $this->bulk_plugin, 'boot_bulk() was not called.' );
		$this->assertArrayHasKey( 'bulk', $this->bulk_plugin->registry()->all(), 'No module with id "bulk" is registered.' );
		$this->assertContains( 'bulk', $this->bulk_plugin->registry()->booted(), 'The "bulk" module did not boot.' );
	}

	/**
	 * A user with the given role, made current.
	 *
	 * @param string $role Role.
	 */
	protected function login( string $role = 'administrator' ): int {
		$id = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $id );
		return $id;
	}

	/**
	 * A published post with a language.
	 *
	 * @param string               $lang Language slug.
	 * @param array<string, mixed> $args wp_insert_post() arguments.
	 */
	protected function make_post( string $lang = 'en', array $args = array() ): int {
		$id = self::factory()->post->create(
			array_merge(
				array(
					'post_title'   => 'Chair',
					'post_content' => 'Oak, 2024',
					'post_excerpt' => 'Our chair',
					'post_status'  => 'publish',
				),
				$args
			)
		);
		pll_set_post_language( $id, $lang );
		return $id;
	}

	/**
	 * An image attachment with a language. No file is written.
	 *
	 * @param string $lang Language slug.
	 */
	protected function make_image( string $lang ): int {
		$id = self::factory()->attachment->create(
			array(
				'post_mime_type' => 'image/jpeg',
				'file'           => 'cfpll-' . wp_generate_password( 8, false, false ) . '.jpg',
			)
		);
		pll_set_post_language( $id, $lang );
		return $id;
	}

	/**
	 * A post translation made by Polylang's own API, the way a finished "+" translation exists.
	 *
	 * @param int    $source Source post.
	 * @param string $lang   Target language.
	 */
	protected function translate_post( int $source, string $lang ): int {
		$src = get_post( $source );
		$this->assertNotNull( $src );
		$id = pll_insert_post(
			array(
				'post_title'   => $src->post_title,
				'post_content' => $src->post_content,
				'post_type'    => $src->post_type,
				'post_status'  => 'publish',
			),
			$lang
		);
		$this->assertIsInt( $id, 'Fixture: could not create the translation.' );
		pll_save_post_translations( array_merge( pll_get_post_translations( $source ), array( $lang => $id ) ) );
		return $id;
	}

	/**
	 * The translation group of a post, read fresh.
	 *
	 * @param int $id Post.
	 * @return array<string, int> Language slug => post ID.
	 */
	protected function group_of( int $id ): array {
		clean_object_term_cache( $id, get_post_type( $id ) );
		$group = array_map( 'intval', pll_get_post_translations( $id ) );
		ksort( $group );
		return $group;
	}

	/**
	 * Number of posts of a type on the site, any status and language.
	 *
	 * @param string $type Post type.
	 */
	protected function count_posts_of( string $type = 'post' ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->posts WHERE post_type = %s AND post_status <> 'auto-draft'", $type ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * A post read fresh from the database.
	 *
	 * @param int $id Post.
	 */
	protected function fresh( int $id ): \WP_Post {
		clean_post_cache( $id );
		$post = get_post( $id );
		$this->assertInstanceOf( \WP_Post::class, $post, 'Post ' . $id . ' does not exist.' );
		return $post;
	}

	/**
	 * The bulk actions of a post list, as edit.php builds them.
	 *
	 * @param string $post_type Post type of the screen.
	 * @return array<string, string> Action key => label.
	 */
	protected function bulk_actions( string $post_type = 'post' ): array {
		set_current_screen( 'edit-' . $post_type );
		do_action( 'load-edit.php' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- core hook name.
		return (array) apply_filters( 'bulk_actions-edit-' . $post_type, array( 'trash' => 'Move to Trash' ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- core hook name.
	}

	/**
	 * Key of the module's "Create missing translations" bulk action, or '' when it is not offered.
	 *
	 * @param string $post_type Post type of the screen.
	 */
	protected function bulk_key( string $post_type = 'post' ): string {
		$key = array_search( 'Create missing translations', $this->bulk_actions( $post_type ), true );
		return is_string( $key ) ? $key : '';
	}

	/**
	 * Applies the bulk action to the selected IDs, as edit.php does after its nonce check.
	 *
	 * @param int[]       $ids       Selected post IDs.
	 * @param string      $post_type Post type of the screen.
	 * @param string|null $nonce     `_wpnonce` value; a valid `bulk-posts` one by default, '' to send none.
	 * @param string|null $action    Action key; the module's by default.
	 * @return string The redirect location.
	 */
	protected function run_bulk( array $ids, string $post_type = 'post', ?string $nonce = null, ?string $action = null ): string {
		$action = $action ?? $this->bulk_key( $post_type );
		$this->assertNotSame( '', $action, 'The post list offers no "Create missing translations" bulk action.' );

		$nonce = $nonce ?? wp_create_nonce( 'bulk-posts' );
		unset( $_REQUEST['_wpnonce'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		if ( '' !== $nonce ) {
			$_REQUEST['_wpnonce'] = $nonce; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		}
		return (string) apply_filters( 'handle_bulk_actions-edit-' . $post_type, 'edit.php', $action, $ids ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- core hook name.
	}

	/**
	 * Runs the bulk action and swallows the wp_die() of a failed nonce check.
	 *
	 * @param int[]       $ids       Selected post IDs.
	 * @param string|null $nonce     See run_bulk().
	 * @param string      $post_type Post type of the screen.
	 * @param string|null $action    Action key, for a user to whom the dropdown offers none.
	 * @return string|null The redirect location, or null when the request died.
	 */
	protected function run_bulk_or_die( array $ids, ?string $nonce, string $post_type = 'post', ?string $action = null ): ?string {
		try {
			return $this->run_bulk( $ids, $post_type, $nonce, $action );
		} catch ( \WPDieException $e ) {
			unset( $e );
			return null;
		}
	}

	/**
	 * A query arg of a redirect location, or null when it has none.
	 *
	 * @param string $location Redirect location.
	 * @param string $name     `cfpll_bulk_created` or `cfpll_bulk_skipped`.
	 */
	protected function arg( string $location, string $name ): ?string {
		parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $args );
		return isset( $args[ $name ] ) && is_string( $args[ $name ] ) ? $args[ $name ] : null;
	}

	/**
	 * Visible text of the admin notices on the posts list, after a redirect with the given counts.
	 *
	 * @param string $created Value of `cfpll_bulk_created`.
	 * @param string $skipped Value of `cfpll_bulk_skipped`.
	 */
	protected function notices( string $created, string $skipped = '0' ): string {
		$_GET['cfpll_bulk_created'] = $created; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		$_GET['cfpll_bulk_skipped'] = $skipped; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		set_current_screen( 'edit-post' );
		ob_start();
		do_action( 'admin_notices' );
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

	/**
	 * A front-end request for a post: the query, the loop and the content filters.
	 *
	 * @param int $id Post.
	 */
	protected function front_end_request( int $id ): void {
		$this->go_to( (string) get_permalink( $id ) );
		while ( have_posts() ) {
			the_post();
			apply_filters( 'the_content', get_the_content() );
			get_the_excerpt();
		}
		wp_reset_postdata();
	}

	/**
	 * Links posts into one translation group, as Polylang's "+" flow ends up with.
	 *
	 * @param array<string, int> $group Language slug => post ID.
	 */
	protected function link_group( array $group ): void {
		pll_save_post_translations( $group );
	}

	/**
	 * Queries a callback runs that have a Companion frame (outside the tests) on their call stack.
	 *
	 * @param callable $run Callback.
	 * @return string[] The SQL of those queries.
	 */
	protected function our_queries( callable $run ): array {
		$ours     = array();
		$recorder = static function ( $query ) use ( &$ours ) {
			$frames = (array) wp_debug_backtrace_summary( null, 0, false ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_wp_debug_backtrace_summary -- attributes each query to its caller.
			foreach ( $frames as $frame ) {
				$frame = (string) $frame;
				if ( str_starts_with( $frame, 'CompanionForPolylang\\' ) && ! str_starts_with( $frame, 'CompanionForPolylang\\Tests\\' ) ) {
					$ours[] = (string) $query;
					break;
				}
			}
			return $query;
		};
		add_filter( 'query', $recorder, PHP_INT_MAX );
		$run();
		remove_filter( 'query', $recorder, PHP_INT_MAX );
		return $ours;
	}
}
