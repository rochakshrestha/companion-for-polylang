<?php
/**
 * Tests the MEDIA module's settings, its Polylang Pro guard and its cost (docs/specs/media.md).
 *
 * @package ToolkitForPolylang
 */

namespace ToolkitForPolylang\Tests\Integration;

use ToolkitForPolylang\Admin\Settings;
use ToolkitForPolylang\Dependency;
use ToolkitForPolylang\Modules\HasSettings;
use ToolkitForPolylang\Options;
use ToolkitForPolylang\Plugin;
use ToolkitForPolylang\Tests\Fixtures\MediaSite;
use WP_UnitTestCase;

/**
 * Each negative assertion follows a control that only holds once the module exists.
 */
class MediaSettingsTest extends WP_UnitTestCase {

	use MediaSite;

	/**
	 * Languages and Polylang's media objects.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_media_site();
	}

	/**
	 * Restores Polylang and the registered setting.
	 */
	public function tear_down(): void {
		unregister_setting( Settings::GROUP, Options::OPTION_NAME );
		$this->tear_down_media_site();
		parent::tear_down();
	}

	/**
	 * The registered `media` module, which must have settings.
	 */
	protected function module(): HasSettings {
		$modules = ( new Plugin() )->registry()->all();
		$this->assertArrayHasKey( 'media', $modules, 'No module with id "media" is registered.' );
		$this->assertInstanceOf( HasSettings::class, $modules['media'], 'The "media" module has no settings.' );
		return $modules['media'];
	}

	/**
	 * Raw tab input and the settings it must give.
	 *
	 * @return array<string, array{0: mixed, 1: array{propagate: bool, auto_create: bool}}>
	 */
	public static function inputs(): array {
		$both_off = array(
			'propagate'   => false,
			'auto_create' => false,
		);
		return array(
			'both checked'          => array(
				array(
					'propagate'   => '1',
					'auto_create' => '1',
				),
				array(
					'propagate'   => true,
					'auto_create' => true,
				),
			),
			'only propagate'        => array(
				array( 'propagate' => '1' ),
				array(
					'propagate'   => true,
					'auto_create' => false,
				),
			),
			'nothing checked'       => array( array(), $both_off ),
			'values other than 1'   => array(
				array(
					'propagate'   => 'yes',
					'auto_create' => '0',
				),
				$both_off,
			),
			'arrays instead of 1'   => array(
				array(
					'propagate'   => array( '1' ),
					'auto_create' => array( 'x' => '1' ),
				),
				$both_off,
			),
			'unknown keys dropped'  => array(
				array(
					'propagate' => '1',
					'evil'      => '<script>',
				),
				array(
					'propagate'   => true,
					'auto_create' => false,
				),
			),
			'not an array'          => array( 'propagate', $both_off ),
			'null'                  => array( null, $both_off ),
			'its own output (true)' => array(
				array(
					'propagate'   => true,
					'auto_create' => true,
				),
				array(
					'propagate'   => true,
					'auto_create' => true,
				),
			),
		);
	}

	/**
	 * @spec MEDIA-10
	 * @group security
	 * @group pending
	 */
	public function test_defaults(): void {
		$this->assertSame(
			array(
				'propagate'   => true,
				'auto_create' => false,
			),
			$this->module()->default_settings()
		);
	}

	/**
	 * @dataProvider inputs
	 * @spec MEDIA-10
	 * @group security
	 * @group pending
	 *
	 * @param mixed               $input    Raw input.
	 * @param array<string, bool> $expected Clean settings.
	 */
	public function test_sanitize_settings_keeps_two_booleans( mixed $input, array $expected ): void {
		$module = $this->module();

		$clean = $module->sanitize_settings( $input );

		$this->assertSame( $expected, $clean );
		$this->assertSame( $clean, $module->sanitize_settings( $clean ), 'sanitize_settings() returns its own output unchanged.' );
	}

	/**
	 * @spec MEDIA-10
	 * @group security
	 * @group pending
	 */
	public function test_saving_the_tab_stores_the_sanitized_settings_and_stays_admin_only(): void {
		$module = $this->module();
		$posted = array(
			'propagate' => '1',
			'evil'      => 'x',
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		( new Settings( new Plugin() ) )->register_setting();
		update_option(
			Options::OPTION_NAME,
			array(
				'_tab'  => 'media',
				'media' => $posted,
			)
		);
		$stored = get_option( Options::OPTION_NAME );

		$this->assertIsArray( $stored );
		$this->assertSame( $module->sanitize_settings( $posted ), $stored['media'] ?? null );
		$this->assertSame(
			array(
				'propagate'   => true,
				'auto_create' => false,
			),
			$stored['media'] ?? null
		);

		// What options.php relies on for the nonce and capability checks (CORE-12).
		$this->assertContains( Options::OPTION_NAME, $GLOBALS['new_allowed_options'][ Settings::GROUP ] ?? array() );
		$this->assertSame( 'manage_options', apply_filters( 'option_page_capability_' . Settings::GROUP, 'manage_options' ) );
		$this->login( 'editor' );
		$this->assertSame( '', $this->render_tab(), 'An editor sees no settings form.' );
	}

	/**
	 * @spec MEDIA-11
	 * @group coexistence
	 * @group pending
	 */
	public function test_module_is_registered_and_off_by_default(): void {
		delete_option( Options::OPTION_NAME );
		$plugin = new Plugin();
		$plugin->boot();

		$this->assertArrayHasKey( 'media', $plugin->registry()->all() );
		$this->assertNotContains( 'media', $plugin->registry()->booted() );
	}

	/**
	 * @spec MEDIA-11
	 * @group coexistence
	 * @group pending
	 */
	public function test_module_overlaps_pro_and_is_held_back_when_pro_is_active(): void {
		$plugin  = new Plugin();
		$modules = $plugin->registry()->all();
		$this->assertArrayHasKey( 'media', $modules );
		$this->assertTrue( $modules['media']->overlaps_pro() );

		$booted = $plugin->registry()->boot( array( 'media' => true ), Dependency::PRO_ACTIVE, $plugin->adapter() );

		$this->assertNotContains( 'media', $booted );
		$this->assertContains( 'media', $plugin->registry()->blocked_by_pro() );
	}

	/**
	 * @spec MEDIA-11
	 * @group coexistence
	 * @group pending
	 */
	public function test_module_off_changes_nothing(): void {
		$group  = $this->media_group();
		$plugin = $this->boot_media( false );
		$this->assertArrayHasKey( 'media', $plugin->registry()->all() );
		$this->assertNotContains( 'media', $plugin->registry()->booted() );
		$this->login();

		update_post_meta( $group['en'], self::$alt_key, 'A blue chair' );
		$this->assertSame( 'A red chair', $this->value( $group['fr'], 'alt' ) );

		$before = $this->count_attachments();
		$this->upload( $this->stem() );
		$this->assertSame( $before + 1, $this->count_attachments() );

		$this->assertSame( '', $this->bulk_key() );

		// Control: with the module on, the Media list offers the action.
		$this->boot_media();
		$this->assert_media_booted();
		$this->assertNotSame( '', $this->bulk_key() );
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
	 * Measuring right after a warm-up keeps one request's cache state from leaking into the next
	 * (go_to() leaves the admin's option caches cold).
	 *
	 * @param callable $run Callback.
	 * @return string[]
	 */
	protected function measure( callable $run ): array {
		$run();
		return $this->queries( $run );
	}

	/**
	 * A front-end view of an attachment page and a post.
	 *
	 * @param int $attachment Attachment.
	 */
	protected function front_end_request( int $attachment ): void {
		$this->go_to( get_permalink( $attachment ) );
		while ( have_posts() ) {
			the_post();
			apply_filters( 'the_content', get_the_content() );
		}
		wp_reset_postdata();
	}

	/**
	 * Admin screens that neither write an attachment nor run the bulk action: the Media list's
	 * bulk actions and notices, and an attachment's edit form data.
	 *
	 * @param int $attachment Attachment.
	 */
	protected function plain_admin_request( int $attachment ): void {
		set_current_screen( 'upload' );
		apply_filters( 'bulk_actions-upload', array() ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- core hook name.
		ob_start();
		do_action( 'admin_notices' );
		ob_end_clean();
		get_post_meta( $attachment, self::$alt_key, true );
		wp_prepare_attachment_for_js( $attachment );
	}

	/**
	 * @spec MEDIA-12
	 * @group performance
	 * @group pending
	 */
	public function test_requests_with_nothing_to_do_run_no_query_from_the_module(): void {
		$settings = array(
			'propagate'   => true,
			'auto_create' => true,
		);
		$group    = $this->media_group();
		$id       = $group['en'];
		$this->login();

		// Each state is measured on the same attachment, right after a warm-up run, after the same kind
		// of boot. Each save sets another menu_order, so it really writes; the numbers compare equal as N.
		$order = 1;
		$save  = function () use ( $id, &$order ): void {
			$this->save_menu_order( $id, ++$order );
		};

		$this->boot_media( false, $settings );
		$admin_off = $this->measure( fn() => $this->plain_admin_request( $id ) );
		$front_off = $this->measure( fn() => $this->front_end_request( $id ) );
		$save_off  = $this->measure( $save );

		$this->boot_media( true, $settings );
		$this->assert_media_booted();
		$admin_on = $this->measure( fn() => $this->plain_admin_request( $id ) );
		$front_on = $this->measure( fn() => $this->front_end_request( $id ) );
		$save_on  = $this->measure( $save );

		// Comparing the statements, not only their number, shows any extra query in the failure diff.
		$this->assertSame( $admin_off, $admin_on, 'Admin request with nothing to do.' );
		$this->assertSame( $front_off, $front_on, 'Front-end request.' );
		$this->assertSame( $save_off, $save_on, 'Attachment save that changes none of the four values.' );
		$this->assertSame( self::$a_values, $this->values( $group['fr'] ) );
	}

	/**
	 * Saves an attachment with a new menu order only.
	 *
	 * @param int $id    Attachment.
	 * @param int $order Menu order.
	 */
	private function save_menu_order( int $id, int $order ): void {
		wp_update_post(
			array(
				'ID'         => $id,
				'menu_order' => $order,
			)
		);
	}

	/**
	 * An image whose title, and so slug, no other image shares: WordPress runs one slug query per
	 * suffix it tries, so shared titles would make the query count grow with the library.
	 *
	 * @param string $title Title.
	 * @param string $lang  Language slug.
	 */
	private function titled_image( string $title, string $lang = 'en' ): int {
		$values          = self::$a_values;
		$values['title'] = $title;
		return $this->make_image( $lang, $values );
	}

	/**
	 * @spec MEDIA-12
	 * @group performance
	 * @group pending
	 */
	public function test_bulk_queries_do_not_grow_with_the_size_of_the_media_library(): void {
		$warm  = $this->titled_image( 'Warm' );
		$small = $this->titled_image( 'Small' );
		$large = $this->titled_image( 'Large' );
		$this->boot_media();
		$this->assert_media_booted();
		$this->login();
		$key = $this->bulk_key();
		$this->run_bulk( array( $warm ), null, $key ); // Warms caches, so both measured runs start alike.

		$this->titled_image( 'Filler en' );
		$this->titled_image( 'Filler fr', 'fr' );
		$with_two = count( $this->queries( fn() => $this->run_bulk( array( $small ), null, $key ) ) );
		$this->assertCount( 3, $this->group_of( $small ), 'Control: the bulk action ran.' );

		for ( $i = 0; $i < 20; $i++ ) {
			$this->titled_image( 'Filler ' . $i, 0 === $i % 2 ? 'en' : 'fr' );
		}
		$with_twenty_two = count( $this->queries( fn() => $this->run_bulk( array( $large ), null, $key ) ) );
		$this->assertCount( 3, $this->group_of( $large ) );

		$this->assertSame( $with_two, $with_twenty_two );
	}
}
