<?php
/**
 * Shared site set-up for the ACF tests (docs/specs/acf.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Fixtures;

use CompanionForPolylang\Options;
use CompanionForPolylang\Plugin;
use WP_Post;

/**
 * Builds the spec's fixtures: en (default), fr and ne with media support, the spec's field group, the
 * attachment A, the posts R and R2, the category C and their fr translations, and the source post S.
 *
 * The module is found only by its id `acf` and switched only through `cfpll_settings`. Field values are
 * written with ACF's own API (`update_field()`, `add_row()` …), by field key, so the tests need no form
 * submission. Tests that call anything from ACF carry `@group scf`: they run only in the pass that loads
 * Secure Custom Fields (tests/phpunit/bootstrap.php).
 *
 * The test database has no languages when Polylang initialises, so Polylang builds neither
 * PLL()->posts, PLL()->links nor its admin sync; set_up_acf_site() builds them once the languages
 * exist, as SyncSite does.
 */
trait AcfSite {

	/**
	 * Key of the spec's field group.
	 *
	 * @var string
	 */
	protected static string $acf_group = 'group_cfpll_acf';

	/**
	 * Post type Polylang does not translate.
	 *
	 * @var string
	 */
	protected static string $untranslated_type = 'cfpll_acf_log';

	/**
	 * Plugin instance built by boot_acf().
	 *
	 * @var Plugin|null
	 */
	protected ?Plugin $acf_plugin = null;

	/**
	 * The fixture objects: A, A_fr, R, R_fr, R2, R2_fr (posts and attachments), C, C_fr (categories).
	 *
	 * @var array<string, int>
	 */
	protected array $ids = array();

	/**
	 * Polylang objects and options before set-up.
	 *
	 * @var array<string, mixed>
	 */
	private array $previous_acf_pll = array();

	/**
	 * Languages, media support, Polylang's CRUD, links and sync, and an untranslated post type.
	 *
	 * @param string[] $sync_options Polylang's `options['sync']` (add 'post_meta' for live sync).
	 */
	protected function set_up_acf_site( array $sync_options = array() ): void {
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

		register_post_type(
			self::$untranslated_type,
			array(
				'public'   => true,
				'supports' => array( 'title', 'editor', 'custom-fields' ),
			)
		);
		add_filter(
			'pll_get_post_types',
			static function ( $types ) {
				unset( $types[ self::$untranslated_type ] );
				return $types;
			}
		);

		$pll = PLL();
		if ( array() === $this->previous_acf_pll ) { // A second call (another sync setting) keeps the first state to restore.
			$this->previous_acf_pll = array(
				'links'         => $pll->links ?? null,
				'posts'         => $pll->posts ?? null,
				'sync'          => $pll->sync ?? null,
				'pref_lang'     => $pll->pref_lang ?? null,
				'media_support' => $pll->options['media_support'],
				'sync_options'  => $pll->options['sync'],
			);
		}

		$pll->options['media_support'] = true;
		$pll->options['sync']          = $sync_options;
		$model->clean_languages_cache();

		// The constructors take Polylang by reference, so pass a variable. Each reads the options now.
		$pll->links     = new \PLL_Admin_Links( $pll );
		$pll->posts     = new \PLL_CRUD_Posts( $pll );
		$sync           = new \PLL_Admin_Sync( $pll );
		$pll->sync      = $sync;
		$pll->pref_lang = $model->get_language( 'en' );

		// Fixture sanity: a failure here is a broken test site, not a missing module.
		$this->assertTrue( pll_is_translated_post_type( 'attachment' ), 'Fixture: media are not translated.' );
		$this->assertFalse( pll_is_translated_post_type( self::$untranslated_type ), 'Fixture: the log type must not be translated.' );
		$this->assertSame( 10, has_action( 'added_post_meta', array( $sync->post_metas, 'add_meta' ) ), 'Fixture: Polylang\'s live meta sync is not hooked.' );
	}

	/**
	 * Restores Polylang, the post type and the simulated request.
	 */
	protected function tear_down_acf_site(): void {
		foreach ( array( 'from_post', 'new_lang', 'post_type', '_wpnonce' ) as $key ) {
			unset( $_GET[ $key ], $_REQUEST[ $key ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		}
		unset( $GLOBALS['pagenow'], $GLOBALS['post_type'], $GLOBALS['post'] );
		_unregister_post_type( self::$untranslated_type );

		$pll                           = PLL();
		$pll->links                    = $this->previous_acf_pll['links'];
		$pll->posts                    = $this->previous_acf_pll['posts'];
		$pll->sync                     = $this->previous_acf_pll['sync'];
		$pll->pref_lang                = $this->previous_acf_pll['pref_lang'];
		$pll->options['media_support'] = $this->previous_acf_pll['media_support'];
		$pll->options['sync']          = $this->previous_acf_pll['sync_options'];
		PLL()->model->clean_languages_cache();
	}

	/**
	 * Switches modules on or off through the stored settings and boots a fresh plugin.
	 *
	 * @param bool                 $enabled Value of `cfpll_settings[modules][acf]`.
	 * @param array<string, bool>  $others  Other modules' switches, e.g. `[ 'dup' => true ]`.
	 * @param array<string, mixed> $extra  More top-level settings, e.g. `[ 'sync' => [ 'rules' => … ] ]`.
	 */
	protected function boot_acf( bool $enabled = true, array $others = array(), array $extra = array() ): Plugin {
		update_option( Options::OPTION_NAME, array_merge( array( 'modules' => array_merge( $others, array( 'acf' => $enabled ) ) ), $extra ) );
		$this->acf_plugin = new Plugin();
		$this->acf_plugin->boot();
		return $this->acf_plugin;
	}

	/**
	 * Control assertion: the `acf` module exists and was booted. It fails on a base without the module,
	 * which is what makes every pending test of this suite red first.
	 */
	protected function assert_acf_booted(): void {
		$this->assertNotNull( $this->acf_plugin, 'boot_acf() was not called.' );
		$this->assertArrayHasKey( 'acf', $this->acf_plugin->registry()->all(), 'No module with id "acf" is registered.' );
		$this->assertContains( 'acf', $this->acf_plugin->registry()->booted(), 'The "acf" module did not boot.' );
	}

	/**
	 * Control assertion for a test of the module switched off: the module exists (so the test is red on
	 * a base without it) but did not boot.
	 */
	protected function assert_acf_registered_not_booted(): void {
		$this->assertNotNull( $this->acf_plugin, 'boot_acf() was not called.' );
		$this->assertArrayHasKey( 'acf', $this->acf_plugin->registry()->all(), 'No module with id "acf" is registered.' );
		$this->assertNotContains( 'acf', $this->acf_plugin->registry()->booted(), 'The "acf" module booted although it is off.' );
	}

	/**
	 * Every other built-in module switched off, for tests that count Companion's callbacks or queries.
	 *
	 * @return array<string, bool>
	 */
	protected static function others_off(): array {
		return array_fill_keys( array( 'dup', 'bulk', 'media', 'sync', 'slug', 'health', 'status' ), false );
	}

	/**
	 * The spec's field group on `post`, registered once per process with fixed field keys.
	 */
	protected function register_field_group(): void {
		$this->assertTrue( function_exists( 'acf_add_local_field_group' ), 'Fixture: Secure Custom Fields is not loaded (run with CFPLL_TESTS_SCF=1).' );
		if ( acf_is_local_field_group( self::$acf_group ) ) {
			return;
		}
		$image = static fn( string $key, string $name, string $format = 'id' ): array => array(
			'key'           => $key,
			'name'          => $name,
			'label'         => $name,
			'type'          => 'image',
			'return_format' => $format,
		);
		$post  = static fn( string $key, string $name ): array => array(
			'key'           => $key,
			'name'          => $name,
			'label'         => $name,
			'type'          => 'post_object',
			'return_format' => 'id',
			'multiple'      => 0,
		);
		$text  = static fn( string $key, string $name ): array => array(
			'key'   => $key,
			'name'  => $name,
			'label' => $name,
			'type'  => 'text',
		);
		acf_add_local_field_group(
			array(
				'key'      => self::$acf_group,
				'title'    => 'CFPLL ACF fixture',
				'fields'   => array(
					$text( 'field_subtitle', 'subtitle' ),
					$image( 'field_hero', 'hero', 'array' ),
					array(
						'key'           => 'field_doc',
						'name'          => 'doc',
						'label'         => 'doc',
						'type'          => 'file',
						'return_format' => 'id',
					),
					array(
						'key'           => 'field_pics',
						'name'          => 'pics',
						'label'         => 'pics',
						'type'          => 'gallery',
						'return_format' => 'id',
					),
					array(
						'key'           => 'field_related',
						'name'          => 'related',
						'label'         => 'related',
						'type'          => 'relationship',
						'return_format' => 'object',
					),
					$post( 'field_featured', 'featured' ),
					array(
						'key'      => 'field_target',
						'name'     => 'target',
						'label'    => 'target',
						'type'     => 'page_link',
						'multiple' => 0,
					),
					array(
						'key'           => 'field_topics',
						'name'          => 'topics',
						'label'         => 'topics',
						'type'          => 'taxonomy',
						'taxonomy'      => 'category',
						'field_type'    => 'multi_select',
						'return_format' => 'id',
						'save_terms'    => 0,
						'load_terms'    => 0,
					),
					array(
						'key'        => 'field_box',
						'name'       => 'box',
						'label'      => 'box',
						'type'       => 'group',
						'sub_fields' => array( $post( 'field_box_post', 'box_post' ) ),
					),
					array(
						'key'        => 'field_rows',
						'name'       => 'rows',
						'label'      => 'rows',
						'type'       => 'repeater',
						'sub_fields' => array( $image( 'field_row_img', 'row_img' ) ),
					),
					array(
						'key'     => 'field_blocks',
						'name'    => 'blocks',
						'label'   => 'blocks',
						'type'    => 'flexible_content',
						'layouts' => array(
							'layout_media' => array(
								'key'        => 'layout_media',
								'name'       => 'media',
								'label'      => 'Media',
								'display'    => 'block',
								'sub_fields' => array(
									$image( 'field_media_img', 'media_img' ),
									array(
										'key'        => 'field_media_more',
										'name'       => 'media_more',
										'label'      => 'media_more',
										'type'       => 'repeater',
										'sub_fields' => array( $post( 'field_more_post', 'more_post' ) ),
									),
								),
							),
							'layout_quote' => array(
								'key'        => 'layout_quote',
								'name'       => 'quote',
								'label'      => 'Quote',
								'display'    => 'block',
								'sub_fields' => array(
									$text( 'field_quote_text', 'quote_text' ),
									// Same name as the media layout's image field, different type (deliberate).
									$text( 'field_quote_media_img', 'media_img' ),
								),
							),
						),
					),
				),
				'location' => array(
					array(
						array(
							'param'    => 'post_type',
							'operator' => '==',
							'value'    => 'post',
						),
					),
				),
			)
		);
		$this->assertSame( 'image', acf_get_field( 'field_hero' )['type'] ?? null, 'Fixture: the field group did not register.' );
	}

	/**
	 * The fixture objects of the spec: A (attachment) with A_fr, R and R2 (published posts) with R_fr and
	 * R2_fr, C (category) with C_fr. None has an ne translation.
	 *
	 * @return array<string, int>
	 */
	protected function make_objects(): array {
		$a    = $this->make_attachment( 'en' );
		$a_fr = $this->make_attachment( 'fr' );
		pll_save_post_translations(
			array(
				'en' => $a,
				'fr' => $a_fr,
			)
		);

		$ids = array(
			'A'    => $a,
			'A_fr' => $a_fr,
		);
		foreach ( array( 'R', 'R2' ) as $name ) {
			$en = $this->make_post(
				'en',
				array(
					'post_status' => 'publish',
					'post_title'  => $name,
				)
			);
			$fr = $this->make_post(
				'fr',
				array(
					'post_status' => 'publish',
					'post_title'  => $name . ' fr',
				)
			);
			pll_save_post_translations(
				array(
					'en' => $en,
					'fr' => $fr,
				)
			);
			$ids[ $name ]         = $en;
			$ids[ $name . '_fr' ] = $fr;
		}

		$c    = self::factory()->category->create( array( 'name' => 'C' ) );
		$c_fr = self::factory()->category->create( array( 'name' => 'C fr' ) );
		pll_set_term_language( $c, 'en' );
		pll_set_term_language( $c_fr, 'fr' );
		pll_save_term_translations(
			array(
				'en' => $c,
				'fr' => $c_fr,
			)
		);
		$ids['C']    = $c;
		$ids['C_fr'] = $c_fr;

		$this->assertSame( $a_fr, pll_get_post( $a, 'fr' ), 'Fixture: A is not linked to A_fr.' );
		$this->assertSame( $c_fr, pll_get_term( $c, 'fr' ), 'Fixture: C is not linked to C_fr.' );
		$this->ids = $ids;
		return $ids;
	}

	/**
	 * The source post S of the spec, its fields written with `update_field()` by field key.
	 *
	 * @param int $rows Number of `rows` rows (each with `row_img` A); the spec's S has one.
	 */
	protected function make_source( int $rows = 1 ): int {
		$ids = $this->ids;
		$s   = $this->make_post(
			'en',
			array(
				'post_status' => 'publish',
				'post_title'  => 'S',
			)
		);

		$values = array(
			'field_subtitle' => 'Hello',
			'field_hero'     => $ids['A'],
			'field_doc'      => $ids['A'],
			'field_pics'     => array( $ids['A'] ),
			'field_related'  => array( $ids['R'] ),
			'field_featured' => $ids['R'],
			'field_target'   => $ids['R'],
			'field_topics'   => array( $ids['C'] ),
			'field_box'      => array( 'field_box_post' => $ids['R'] ),
			'field_rows'     => array_fill( 0, $rows, array( 'field_row_img' => $ids['A'] ) ),
			'field_blocks'   => array(
				array(
					'acf_fc_layout'    => 'media',
					'field_media_img'  => $ids['A'],
					'field_media_more' => array( array( 'field_more_post' => $ids['R'] ) ),
				),
				array(
					'acf_fc_layout'         => 'quote',
					'field_quote_text'      => 'Hi',
					'field_quote_media_img' => (string) $ids['A'],
				),
			),
		);
		foreach ( $values as $key => $value ) {
			update_field( $key, $value, $s );
		}

		// Fixture sanity: ACF stored the spec's flat format with references.
		$this->assertSame( 'field_hero', get_post_meta( $s, '_hero', true ), 'Fixture: no reference for hero.' );
		$this->assertSame( 'field_more_post', get_post_meta( $s, '_blocks_0_media_more_0_more_post', true ), 'Fixture: no reference for the nested repeater.' );
		$this->assertSame( array( 'media', 'quote' ), get_post_meta( $s, 'blocks', true ), 'Fixture: unexpected layout list.' );
		return $s;
	}

	/**
	 * The ACF value keys the spec's S holds (each has a `_` reference on S).
	 *
	 * @param int $rows Number of `rows` rows of S.
	 * @return string[]
	 */
	protected static function value_keys( int $rows = 1 ): array {
		$keys = array( 'subtitle', 'hero', 'doc', 'pics', 'related', 'featured', 'target', 'topics', 'box', 'box_box_post', 'rows' );
		for ( $i = 0; $i < $rows; $i++ ) {
			$keys[] = 'rows_' . $i . '_row_img';
		}
		return array_merge( $keys, array( 'blocks', 'blocks_0_media_img', 'blocks_0_media_more', 'blocks_0_media_more_0_more_post', 'blocks_1_quote_text', 'blocks_1_media_img' ) );
	}

	/**
	 * Polylang's own copy to a new translation, in copy mode: what the "+" request and BULK
	 * (`Adapter::copy_to_translation()`) run. The target is a new empty post in `$lang`, linked to the
	 * source afterwards as the "+" flow does on save.
	 *
	 * @param int                  $source Source post.
	 * @param string               $lang   Target language.
	 * @param array<string, mixed> $args More wp_insert_post() arguments for the target.
	 * @return int Target post.
	 */
	protected function copy_to_new( int $source, string $lang = 'fr', array $args = array() ): int {
		$target = $this->make_post( $lang, array_merge( array( 'post_status' => 'draft' ), $args ) );
		PLL()->sync->post_metas->copy( $source, $target, $lang );
		wp_cache_delete( $target, 'post_meta' );
		return $target;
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
	 * A user with the given role, made current; PLL()->links is rebuilt for that user (Polylang 3.9.2+).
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
	 * An image attachment with a language.
	 *
	 * @param string $lang Language slug.
	 */
	protected function make_attachment( string $lang ): int {
		$id = self::factory()->attachment->create(
			array(
				'post_mime_type' => 'image/jpeg',
				'file'           => 'cfpll-acf-' . wp_generate_password( 8, false ) . '.jpg',
			)
		);
		pll_set_post_language( $id, $lang );
		return $id;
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
	 * The stored value of a meta key, unserialized, read fresh.
	 *
	 * @param int    $id  Post.
	 * @param string $key Meta key.
	 * @return mixed
	 */
	protected function stored( int $id, string $key ) {
		wp_cache_delete( $id, 'post_meta' );
		return get_post_meta( $id, $key, true );
	}

	/**
	 * Simulates post-new.php opened from Polylang's "+" link, as the current user (DUP's request).
	 *
	 * @param int    $source_id Source post.
	 * @param string $lang      Target language.
	 * @return WP_Post The new auto-draft as the editor receives it.
	 */
	protected function new_translation( int $source_id, string $lang = 'fr' ): WP_Post {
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

		$pll        = PLL();
		$pll->links = new \PLL_Admin_Links( $pll );

		$post            = get_default_post_to_edit( $post_type, true );
		$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- post-new.php sets it.
		apply_filters( 'use_block_editor_for_post', true, $post );
		return $post;
	}

	/**
	 * Callbacks on a hook that live in Companion code outside the tests (class methods and closures).
	 *
	 * @param string $hook Hook name.
	 */
	protected static function companion_callbacks( string $hook ): int {
		global $wp_filter;
		$count = 0;
		if ( ! isset( $wp_filter[ $hook ] ) ) {
			return 0;
		}
		foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$function = $callback['function'];
				if ( is_array( $function ) && is_object( $function[0] ) ) {
					$class = get_class( $function[0] );
				} elseif ( is_array( $function ) ) {
					$class = (string) $function[0];
				} elseif ( $function instanceof \Closure ) {
					$scope = ( new \ReflectionFunction( $function ) )->getClosureScopeClass();
					$class = $scope ? $scope->getName() : '';
				} else {
					$class = is_string( $function ) ? $function : '';
				}
				if ( str_starts_with( $class, 'CompanionForPolylang\\' ) && ! str_starts_with( $class, 'CompanionForPolylang\\Tests\\' ) ) {
					++$count;
				}
			}
		}
		return $count;
	}
}
