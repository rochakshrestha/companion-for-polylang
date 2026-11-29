<?php
/**
 * Shared site set-up for the DUP tests (docs/specs/dup.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Fixtures;

use CompanionForPolylang\Options;
use CompanionForPolylang\Plugin;
use WP_Post;

/**
 * Builds a two-language site (en default, fr) and simulates Polylang's "+" new-translation request.
 *
 * The module is found only by its id `dup` and switched on only through `cfpll_settings[modules][dup]`,
 * so these tests depend on nothing but the surface the spec names.
 *
 * The test database has no languages when Polylang initialises, so Polylang builds neither
 * `PLL()->links` (PLL_Admin_Links) nor its admin sync (the `use_block_editor_for_post` filter at
 * priority 5000). set_up_dup_site() builds both once the languages exist, the way PLL_Admin_Base::init()
 * and modules/sync/load.php do in a real request.
 */
trait DupSite {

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
	 * Plugin instance built by boot_dup().
	 *
	 * @var Plugin|null
	 */
	protected ?Plugin $dup_plugin = null;

	/**
	 * Calls to `cfpll_after_duplicate`, each as [ source_id, target_id, lang ].
	 *
	 * @var array<int, array{0: mixed, 1: mixed, 2: mixed}>
	 */
	protected array $duplicated = array();

	/**
	 * `PLL()->links` before set-up.
	 *
	 * @var mixed
	 */
	private $previous_links = null;

	/**
	 * `PLL()->sync` before set-up.
	 *
	 * @var mixed
	 */
	private $previous_sync = null;

	/**
	 * Languages, post types, Polylang's links and sync, and a listener on `cfpll_after_duplicate`.
	 */
	protected function set_up_dup_site(): void {
		$model = PLL()->model;
		foreach ( array( array( 'English', 'en', 'en_US', 0 ), array( 'Français', 'fr', 'fr_FR', 1 ) ) as $l ) {
			if ( ! $model->get_language( $l[1] ) ) {
				$added = $model->add_language(
					array(
						'name'       => $l[0],
						'slug'       => $l[1],
						'locale'     => $l[2],
						'rtl'        => 0,
						'term_group' => $l[3],
						'flag'       => 'en' === $l[1] ? 'gb' : 'fr',
					)
				);
				$this->assertNotInstanceOf( \WP_Error::class, $added, 'Fixture: could not create language ' . $l[1] . '.' );
			}
		}

		$type_args = array(
			'public'   => true,
			'supports' => array( 'title', 'editor', 'excerpt' ),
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

		PLL()->options['media_support'] = true;
		PLL()->options['sync']          = array( 'taxonomies', 'post_meta', '_thumbnail_id' );
		$model->clean_languages_cache(); // Also drops the cached list of translated post types.

		// Both constructors take Polylang by reference, so pass a variable.
		$pll                  = PLL();
		$this->previous_links = $pll->links ?? null;
		$this->previous_sync  = $pll->sync ?? null;
		$pll->links           = new \PLL_Admin_Links( $pll );
		$pll->sync            = new \PLL_Admin_Sync( $pll );

		// Fixture sanity: a failure here is a broken test site, not a missing module.
		$this->assertTrue( pll_is_translated_post_type( 'attachment' ), 'Fixture: media are not translated.' );
		$this->assertTrue( pll_is_translated_post_type( self::$book ), 'Fixture: the custom post type is not translated.' );
		$this->assertInstanceOf( \PLL_Admin_Links::class, PLL()->links, 'Fixture: PLL()->links was not built.' );
		$this->assertSame( 5000, has_filter( 'use_block_editor_for_post', array( PLL()->sync, 'new_post_translation' ) ), 'Fixture: Polylang\'s admin sync is not hooked.' );

		add_action(
			'cfpll_after_duplicate',
			function ( $source_id = null, $target_id = null, $lang = null ) {
				$this->duplicated[] = array( $source_id, $target_id, $lang );
			},
			10,
			3
		);
	}

	/**
	 * Clears the simulated request.
	 */
	protected function tear_down_dup_site(): void {
		foreach ( array( 'from_post', 'new_lang', 'post_type', '_wpnonce' ) as $key ) {
			unset( $_GET[ $key ], $_REQUEST[ $key ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		}
		unset( $GLOBALS['pagenow'], $GLOBALS['post_type'], $GLOBALS['post'] );
		_unregister_post_type( self::$book );
		_unregister_post_type( self::$memo );

		// The hooks these objects added are restored by WP_UnitTestCase; the objects themselves are not.
		$pll        = PLL();
		$pll->links = $this->previous_links;
		$pll->sync  = $this->previous_sync;
		PLL()->model->clean_languages_cache();
	}

	/**
	 * Switches the module on (or off) through the stored settings and boots a fresh plugin.
	 *
	 * @param bool $enabled Value of `cfpll_settings[modules][dup]`.
	 */
	protected function boot_dup( bool $enabled = true ): Plugin {
		update_option( Options::OPTION_NAME, array( 'modules' => array( 'dup' => $enabled ) ) );
		$this->dup_plugin = new Plugin();
		$this->dup_plugin->boot();
		return $this->dup_plugin;
	}

	/**
	 * Control assertion: the `dup` module exists and was booted. It fails on a base without the module,
	 * which is what makes every pending test of this suite red first.
	 */
	protected function assert_dup_booted(): void {
		$this->assertNotNull( $this->dup_plugin, 'boot_dup() was not called.' );
		$this->assertArrayHasKey( 'dup', $this->dup_plugin->registry()->all(), 'No module with id "dup" is registered.' );
		$this->assertContains( 'dup', $this->dup_plugin->registry()->booted(), 'The "dup" module did not boot.' );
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
	 * A post with a language.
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
	 * An attachment with a language.
	 *
	 * @param string $lang Language slug.
	 */
	protected function make_attachment( string $lang ): int {
		$id = self::factory()->attachment->create(
			array(
				'post_mime_type' => 'image/jpeg',
				'file'           => 'cfpll-' . wp_generate_password( 8, false ) . '.jpg',
			)
		);
		pll_set_post_language( $id, $lang );
		return $id;
	}

	/**
	 * Links posts as translations of each other.
	 *
	 * @param array<string, int> $translations Language slug => post ID.
	 */
	protected function link( array $translations ): void {
		pll_save_post_translations( $translations );
	}

	/**
	 * Simulates post-new.php opened from Polylang's "+" link, as the current user.
	 *
	 * Runs what post-new.php runs: get_default_post_to_edit() (which applies `default_title`,
	 * `default_content` and `default_excerpt` to the returned object, not to the database), then
	 * `use_block_editor_for_post`, where Polylang's sync copies terms and metas at priority 5000.
	 *
	 * @param int         $source_id Source post (sent as `from_post`).
	 * @param string      $lang      Target language (sent as `new_lang`).
	 * @param string|null $post_type Post type; the source's by default.
	 * @param string|null $nonce     `_wpnonce` value; a valid one by default, '' to send none.
	 * @param int         $editor_calls How often the editor screen applies `use_block_editor_for_post`.
	 * @return WP_Post The new auto-draft as the editor receives it.
	 */
	protected function new_translation( int $source_id, string $lang = 'fr', ?string $post_type = null, ?string $nonce = null, int $editor_calls = 1 ): WP_Post {
		$post_type = $post_type ?? (string) get_post_type( $source_id );
		$this->set_request( $source_id, $lang, $post_type, $nonce );

		$post            = get_default_post_to_edit( $post_type, true );
		$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- post-new.php sets it.
		for ( $i = 0; $i < $editor_calls; $i++ ) {
			apply_filters( 'use_block_editor_for_post', true, $post );
		}
		return $post;
	}

	/**
	 * Sets the query arguments and globals of a new-translation request.
	 *
	 * @param int         $source_id Source post.
	 * @param string      $lang      Target language.
	 * @param string      $post_type Post type.
	 * @param string|null $nonce     Nonce; null for a valid one, '' for none.
	 */
	protected function set_request( int $source_id, string $lang, string $post_type, ?string $nonce = null ): void {
		$request = array(
			'from_post' => (string) $source_id,
			'new_lang'  => $lang,
			'post_type' => $post_type,
		);

		$nonce = $nonce ?? wp_create_nonce( 'new-post-translation' );
		if ( '' !== $nonce ) {
			$request['_wpnonce'] = $nonce;
		}
		foreach ( array( 'from_post', 'new_lang', 'post_type', '_wpnonce' ) as $key ) {
			unset( $_GET[ $key ], $_REQUEST[ $key ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		}
		foreach ( $request as $key => $value ) {
			$_GET[ $key ]     = $value; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
			$_REQUEST[ $key ] = $value; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		}
		$GLOBALS['pagenow']   = 'post-new.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- simulates the request.
		$GLOBALS['post_type'] = $post_type; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- simulates the request.

		// Since Polylang 3.9.2, PLL_Admin_Links keeps the user who was current when it was built and checks
		// `read_post` and the target language against that user. A real request builds it once the user is
		// known; here the user changes per test, so build it again for the current one. PLL_Admin_Sync holds
		// `PLL()->links` by reference and sees the new object.
		$pll        = PLL();
		$pll->links = new \PLL_Admin_Links( $pll );
	}

	/**
	 * Links an English post and its French translation.
	 *
	 * @param int $en English post.
	 * @param int $fr French post.
	 */
	protected function link_pair( int $en, int $fr ): void {
		$this->link(
			array(
				'en' => $en,
				'fr' => $fr,
			)
		);
	}

	/**
	 * Asserts that title, content and excerpt of a post object are empty.
	 *
	 * @param WP_Post $post Post.
	 */
	protected function assert_empty_fields( WP_Post $post ): void {
		$this->assertSame(
			array(
				'title'   => '',
				'content' => '',
				'excerpt' => '',
			),
			$this->fields( $post )
		);
	}

	/**
	 * Title, content and excerpt of a post object.
	 *
	 * @param WP_Post $post Post.
	 * @return array{title: string, content: string, excerpt: string}
	 */
	protected function fields( WP_Post $post ): array {
		return array(
			'title'   => (string) $post->post_title,
			'content' => (string) $post->post_content,
			'excerpt' => (string) $post->post_excerpt,
		);
	}
}
