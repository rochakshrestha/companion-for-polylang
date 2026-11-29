<?php
/**
 * Shared site set-up for the MEDIA tests (docs/specs/media.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Fixtures;

use CompanionForPolylang\Admin\Settings;
use CompanionForPolylang\Options;
use CompanionForPolylang\Plugin;

/**
 * Builds a three-language site (en default, fr, ne) with Polylang's media translation on.
 *
 * The module is found only by its id `media` and configured only through `cfpll_settings`, so these
 * tests depend on nothing but the surface the spec names. Its bulk action is found by its label.
 *
 * The test database has no languages when Polylang initialises, so Polylang builds neither
 * PLL()->posts (PLL_CRUD_Posts: the language of a new attachment, the shared-file guard), PLL()->links
 * nor its admin sync (the live sync of the media file keys, `pll_translate_media`, `edit_attachment`).
 * set_up_media_site() builds them once the languages exist and `media_support` is on, the way
 * PLL_Base::init(), PLL_Admin_Base::init() and modules/sync/load.php do in a real request.
 */
trait MediaSite {

	/**
	 * Meta key of the alt text.
	 *
	 * @var string
	 */
	protected static string $alt_key = '_wp_attachment_image_alt';

	/**
	 * The four values of image `A` in the spec's fixtures.
	 *
	 * @var array<string, string>
	 */
	protected static array $a_values = array(
		'title'       => 'Chair',
		'alt'         => 'A red chair',
		'caption'     => 'Our chair',
		'description' => 'Oak, 2024',
	);

	/**
	 * Plugin instance built by boot_media().
	 *
	 * @var Plugin|null
	 */
	protected ?Plugin $media_plugin = null;

	/**
	 * File stems of the uploads made by a test, removed in tear_down_media_site().
	 *
	 * @var string[]
	 */
	protected array $upload_stems = array();

	/**
	 * Polylang objects and options before set-up, restored in tear_down_media_site().
	 *
	 * @var array<string, mixed>
	 */
	private array $previous_pll = array();

	/**
	 * Languages, Polylang's media translation, its CRUD, links and sync objects.
	 */
	protected function set_up_media_site(): void {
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

		$pll                = PLL();
		$this->previous_pll = array(
			'links'         => $pll->links ?? null,
			'posts'         => $pll->posts ?? null,
			'sync'          => $pll->sync ?? null,
			'pref_lang'     => $pll->pref_lang ?? null,
			'media_support' => $pll->options['media_support'],
			'sync_options'  => $pll->options['sync'],
		);

		$pll->options['media_support'] = true;
		$pll->options['sync']          = array( 'taxonomies', 'post_meta' );
		$model->clean_languages_cache(); // Also drops the cached list of translated post types.

		// The constructors take Polylang by reference, so pass a variable. Each reads `media_support` now.
		$pll->links     = new \PLL_Admin_Links( $pll );
		$pll->posts     = new \PLL_CRUD_Posts( $pll );
		$pll->sync      = new \PLL_Admin_Sync( $pll );
		$pll->pref_lang = $model->get_language( 'en' ); // Always defined in the admin.

		// Fixture sanity: a failure here is a broken test site, not a missing module.
		$this->assertTrue( pll_is_translated_post_type( 'attachment' ), 'Fixture: media are not translated.' );
		$this->assertSame( 10, has_action( 'add_attachment', array( $pll->posts, 'set_default_language' ) ), 'Fixture: Polylang does not set the language of new media.' );
		$this->assertSame( 10, has_filter( 'wp_delete_file', array( $pll->posts, 'wp_delete_file' ) ), 'Fixture: Polylang\'s shared-file guard is not hooked.' );
		$this->assertSame( 10, has_action( 'edit_attachment', array( $pll->sync, 'edit_attachment' ) ), 'Fixture: Polylang\'s media sync is not hooked.' );
	}

	/**
	 * Restores Polylang and removes the files the test uploaded.
	 */
	protected function tear_down_media_site(): void {
		foreach ( array( 'tab', 'cfpll_media_created' ) as $key ) {
			unset( $_GET[ $key ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		}
		unset( $_REQUEST['_wpnonce'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.

		$dir = wp_upload_dir();
		foreach ( $this->upload_stems as $stem ) {
			foreach ( (array) glob( trailingslashit( $dir['path'] ) . $stem . '*' ) as $file ) {
				if ( is_string( $file ) && is_file( $file ) ) {
					unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- wp_delete_file() would go through Polylang's guard.
				}
			}
		}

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
	 * Switches the module on (or off) and stores its settings, then boots a fresh plugin.
	 *
	 * @param bool                 $enabled  Value of `cfpll_settings[modules][media]`.
	 * @param array<string, mixed> $settings Value of `cfpll_settings[media]`; the module's defaults if empty.
	 */
	protected function boot_media( bool $enabled = true, array $settings = array() ): Plugin {
		$option = array( 'modules' => array( 'media' => $enabled ) );
		if ( array() !== $settings ) {
			$option['media'] = $settings;
		}
		update_option( Options::OPTION_NAME, $option );
		$this->media_plugin = new Plugin();
		$this->media_plugin->boot();
		return $this->media_plugin;
	}

	/**
	 * Control assertion: the `media` module exists and was booted. It fails on a base without the
	 * module, which is what makes every pending test of this suite red first.
	 */
	protected function assert_media_booted(): void {
		$this->assertNotNull( $this->media_plugin, 'boot_media() was not called.' );
		$this->assertArrayHasKey( 'media', $this->media_plugin->registry()->all(), 'No module with id "media" is registered.' );
		$this->assertContains( 'media', $this->media_plugin->registry()->booted(), 'The "media" module did not boot.' );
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
	 * An image attachment with a language and the four values. No file is written.
	 *
	 * @param string                     $lang   Language slug.
	 * @param array<string, string>|null $values The four values; `A`'s by default.
	 * @param array<string, mixed>       $args   More wp_insert_attachment() arguments.
	 */
	protected function make_image( string $lang, ?array $values = null, array $args = array() ): int {
		$values = $values ?? self::$a_values;
		$id     = self::factory()->attachment->create(
			array_merge(
				array(
					'post_mime_type' => 'image/jpeg',
					'file'           => 'cfpll-' . wp_generate_password( 8, false, false ) . '.jpg',
					'post_title'     => $values['title'],
					'post_excerpt'   => $values['caption'],
					'post_content'   => $values['description'],
				),
				$args
			)
		);
		pll_set_post_language( $id, $lang );
		if ( '' !== $values['alt'] ) {
			update_post_meta( $id, self::$alt_key, $values['alt'] );
		}
		return $id;
	}

	/**
	 * Image `A` (en) and `A_fr`, made the way Polylang's "+" link makes it. Call before boot_media().
	 *
	 * @param array<string, string>|null $ne_values When given, also an ne translation holding these values.
	 * @return array<string, int> Language slug => attachment ID.
	 */
	protected function media_group( ?array $ne_values = null ): array {
		$group = array( 'en' => $this->make_image( 'en' ) );
		$fr    = $this->translate( $group['en'], 'fr' );

		$group['fr'] = $fr;
		if ( null !== $ne_values ) {
			$group['ne'] = $this->translate( $group['en'], 'ne' );
			$this->set_values( $group['ne'], $ne_values );
		}
		$this->assertSame( $this->values( $group['en'] ), $this->values( $fr ), 'Fixture: A_fr must hold A\'s values.' );
		return $group;
	}

	/**
	 * A media translation made by Polylang itself, as its "+" link does.
	 *
	 * @param int    $source Source attachment.
	 * @param string $lang   Target language.
	 */
	protected function translate( int $source, string $lang ): int {
		$id = (int) PLL()->model->post->create_media_translation( $source, $lang );
		$this->assertGreaterThan( 0, $id, 'Fixture: Polylang created no media translation.' );
		return $id;
	}

	/**
	 * Writes the four values without going through any edit screen (fixture set-up only).
	 *
	 * @param int                   $id     Attachment.
	 * @param array<string, string> $values The four values.
	 */
	protected function set_values( int $id, array $values ): void {
		wp_update_post(
			array(
				'ID'           => $id,
				'post_title'   => $values['title'],
				'post_excerpt' => $values['caption'],
				'post_content' => $values['description'],
			)
		);
		update_post_meta( $id, self::$alt_key, $values['alt'] );
	}

	/**
	 * The four values of an attachment, read fresh from the database.
	 *
	 * @param int $id Attachment.
	 * @return array{title: string, alt: string, caption: string, description: string}
	 */
	protected function values( int $id ): array {
		clean_post_cache( $id );
		wp_cache_delete( $id, 'post_meta' );
		$post = get_post( $id );
		$this->assertNotNull( $post, 'Attachment ' . $id . ' does not exist.' );
		return array(
			'title'       => (string) $post->post_title,
			'alt'         => (string) get_post_meta( $id, self::$alt_key, true ),
			'caption'     => (string) $post->post_excerpt,
			'description' => (string) $post->post_content,
		);
	}

	/**
	 * One of the four values of an attachment.
	 *
	 * @param int    $id    Attachment.
	 * @param string $field `title`, `alt`, `caption` or `description`.
	 */
	protected function value( int $id, string $field ): string {
		return $this->values( $id )[ $field ];
	}

	/**
	 * Number of attachments on the site, in every language.
	 */
	protected function count_attachments(): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->posts WHERE post_type = 'attachment'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * The translation group of an attachment, read fresh.
	 *
	 * @param int $id Attachment.
	 * @return array<string, int> Language slug => attachment ID.
	 */
	protected function group_of( int $id ): array {
		clean_object_term_cache( $id, 'attachment' );
		$group = array_map( 'intval', pll_get_post_translations( $id ) );
		ksort( $group );
		return $group;
	}

	/**
	 * A small JPEG in a temporary file, for uploads.
	 *
	 * @param string $stem File stem the upload will get; recorded for clean-up.
	 * @return string Path of the temporary file.
	 */
	protected function jpeg( string $stem ): string {
		$this->upload_stems[] = $stem;
		$tmp                  = wp_tempnam( $stem . '.jpg' );
		$image                = imagecreatetruecolor( 8, 8 );
		$this->assertNotFalse( $image, 'Fixture: GD could not create an image.' );
		imagejpeg( $image, $tmp );
		return $tmp;
	}

	/**
	 * A unique file stem for an upload.
	 */
	protected function stem(): string {
		return 'cfpll-up-' . strtolower( wp_generate_password( 10, false, false ) );
	}

	/**
	 * Files in the uploads folder whose name starts with the stem.
	 *
	 * @param string $stem File stem.
	 * @return string[] File names.
	 */
	protected function files_of( string $stem ): array {
		$dir   = wp_upload_dir();
		$files = array_map( 'basename', array_filter( (array) glob( trailingslashit( $dir['path'] ) . $stem . '*' ), 'is_string' ) );
		sort( $files );
		return $files;
	}

	/**
	 * Uploads a JPEG the way Media → Add New does once the file is on the server: media_handle_sideload()
	 * runs the same insert and metadata steps as media_handle_upload(), which PHPUnit cannot use because
	 * is_uploaded_file() fails outside a real upload.
	 *
	 * @param string $stem      File stem.
	 * @param int    $parent_id Parent post.
	 */
	protected function upload( string $stem, int $parent_id = 0 ): int {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$id = media_handle_sideload(
			array(
				'name'     => $stem . '.jpg',
				'tmp_name' => $this->jpeg( $stem ),
			),
			$parent_id
		);
		$this->assertIsInt( $id, 'Fixture: the upload failed.' );
		return $id;
	}

	/**
	 * Uploads a JPEG through REST `POST /wp/v2/media`, as the block editor does.
	 *
	 * @param string               $stem   File stem.
	 * @param array<string, mixed> $params More request parameters (alt_text, caption, …).
	 */
	protected function rest_upload( string $stem, array $params = array() ): int {
		$request = new \WP_REST_Request( 'POST', '/wp/v2/media' );
		$request->set_header( 'Content-Type', 'image/jpeg' );
		$request->set_header( 'Content-Disposition', 'attachment; filename=' . $stem . '.jpg' );
		$request->set_body( (string) file_get_contents( $this->jpeg( $stem ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local temporary file.
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 201, $response->get_status(), 'Fixture: the REST upload failed.' );
		$data = $response->get_data();
		return (int) ( is_array( $data ) ? $data['id'] : 0 );
	}

	/**
	 * The bulk actions of the Media list, as upload.php builds them.
	 *
	 * @return array<string, string> Action key => label.
	 */
	protected function bulk_actions(): array {
		set_current_screen( 'upload' );
		do_action( 'load-upload.php' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- core hook name.
		return (array) apply_filters( 'bulk_actions-upload', array( 'delete' => 'Delete permanently' ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- core hook name.
	}

	/**
	 * Key of the module's "Create missing translations" bulk action, or '' when it is not offered.
	 */
	protected function bulk_key(): string {
		$key = array_search( 'Create missing translations', $this->bulk_actions(), true );
		return is_string( $key ) ? $key : '';
	}

	/**
	 * Applies a bulk action to the selected IDs, as upload.php does after its nonce check.
	 *
	 * @param int[]       $ids    Selected post IDs.
	 * @param string|null $nonce  `_wpnonce` value; a valid `bulk-media` one by default, '' to send none.
	 * @param string|null $action Action key; the module's by default.
	 * @return string The redirect location.
	 */
	protected function run_bulk( array $ids, ?string $nonce = null, ?string $action = null ): string {
		$action = $action ?? $this->bulk_key();
		$this->assertNotSame( '', $action, 'The Media list offers no "Create missing translations" bulk action.' );

		$nonce = $nonce ?? wp_create_nonce( 'bulk-media' );
		unset( $_REQUEST['_wpnonce'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		if ( '' !== $nonce ) {
			$_REQUEST['_wpnonce'] = $nonce; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		}
		return (string) apply_filters( 'handle_bulk_actions-upload', 'upload.php', $action, $ids ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- core hook name.
	}

	/**
	 * The `cfpll_media_created` value of a redirect location, or null when it has none.
	 *
	 * @param string $location Redirect location.
	 */
	protected function created_count( string $location ): ?string {
		parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $args );
		return isset( $args['cfpll_media_created'] ) && is_string( $args['cfpll_media_created'] ) ? $args['cfpll_media_created'] : null;
	}

	/**
	 * Text of the admin notices on the Media list, after a redirect with the given count.
	 *
	 * @param string $count Value of `cfpll_media_created`.
	 */
	protected function notices( string $count ): string {
		$_GET['cfpll_media_created'] = $count; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		set_current_screen( 'upload' );
		ob_start();
		do_action( 'admin_notices' );
		return (string) ob_get_clean();
	}

	/**
	 * The module's settings tab, rendered for the current user.
	 */
	protected function render_tab(): string {
		$_GET['tab'] = 'media'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		ob_start();
		( new Settings( $this->media_plugin ?? new Plugin() ) )->render();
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
