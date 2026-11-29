<?php
/**
 * Tests the SYNC module's settings tab, its Polylang Pro guard and its cost (docs/specs/sync.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Admin\Settings;
use CompanionForPolylang\Dependency;
use CompanionForPolylang\Modules\HasSettings;
use CompanionForPolylang\Options;
use CompanionForPolylang\Plugin;
use CompanionForPolylang\Tests\Fixtures\SyncSite;
use WP_UnitTestCase;

/**
 * Each negative assertion follows a control that only holds once the module exists.
 */
class SyncSettingsTest extends WP_UnitTestCase {

	use SyncSite;

	/**
	 * The warning of SYNC-08, as the spec writes it.
	 *
	 * @var string
	 */
	private static string $warning = "Polylang's Custom fields sync is on, so this field also syncs from every other language.";

	/**
	 * Languages, post types and Polylang's sync, with every Polylang sync option off.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_sync_site();
		$GLOBALS['wp_settings_errors'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- starts each test without notices.
	}

	/**
	 * Restores Polylang and the registered setting.
	 */
	public function tear_down(): void {
		unregister_setting( Settings::GROUP, Options::OPTION_NAME );
		$GLOBALS['wp_settings_errors'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- leaves no notices behind.
		$this->tear_down_sync_site();
		parent::tear_down();
	}

	/**
	 * The registered `sync` module, which must have settings.
	 */
	protected function module(): HasSettings {
		$modules = ( new Plugin() )->registry()->all();
		$this->assertArrayHasKey( 'sync', $modules, 'No module with id "sync" is registered.' );
		$this->assertInstanceOf( HasSettings::class, $modules['sync'], 'The "sync" module has no settings.' );
		return $modules['sync'];
	}

	/**
	 * Settings with each rule's keys in one order, so rules compare by content.
	 *
	 * @param mixed $settings Settings.
	 * @return mixed
	 */
	private static function canonical( mixed $settings ): mixed {
		if ( is_array( $settings ) && isset( $settings['rules'] ) && is_array( $settings['rules'] ) ) {
			foreach ( $settings['rules'] as $i => $rule ) {
				if ( is_array( $rule ) ) {
					ksort( $rule );
					$settings['rules'][ $i ] = $rule;
				}
			}
		}
		return $settings;
	}

	/**
	 * Messages of the settings errors added so far.
	 */
	private static function settings_messages(): string {
		return implode( "\n", array_map( static fn( $error ) => (string) ( $error['message'] ?? '' ), get_settings_errors() ) );
	}

	/**
	 * Raw tab input and the settings it must give.
	 *
	 * @return array<string, array{0: mixed, 1: array{rules: array<int, array<string, string>>}}>
	 */
	public static function inputs(): array {
		$color = self::rule( 'color' );
		return array(
			'valid rules are kept'                      => array(
				array( 'rules' => array( self::rule( 'price' ), self::rule( '_sku', 'product', 'en' ), self::rule( 'Product.Price-EU', '', 'fr' ) ) ),
				array( 'rules' => array( self::rule( 'price' ), self::rule( '_sku', 'product', 'en' ), self::rule( 'Product.Price-EU', '', 'fr' ) ) ),
			),
			'key is trimmed and text-sanitized'         => array(
				array( 'rules' => array( self::rule( '  price  ' ), self::rule( '<b>size</b>' ) ) ),
				array( 'rules' => array( self::rule( 'price' ), self::rule( 'size' ) ) ),
			),
			'empty keys are dropped'                    => array(
				array( 'rules' => array( self::rule( '' ), self::rule( '   ' ), $color ) ),
				array( 'rules' => array( $color ) ),
			),
			'untranslated or unknown post types'        => array(
				array( 'rules' => array( self::rule( 'a', 'internal_log' ), self::rule( 'b', 'nope' ), self::rule( 'c', 'product' ) ) ),
				array( 'rules' => array( self::rule( 'c', 'product' ) ) ),
			),
			'unknown sources fall back to any'          => array(
				array(
					'rules' => array(
						self::rule( 'a', '', 'de' ),
						self::rule( 'b', '', '' ),
						array(
							'key'       => 'c',
							'post_type' => '',
						),
						self::rule( 'd', '', 'ne' ),
					),
				),
				array( 'rules' => array( self::rule( 'a' ), self::rule( 'b' ), self::rule( 'c' ), self::rule( 'd', '', 'ne' ) ) ),
			),
			'duplicates keep the first'                 => array(
				array( 'rules' => array( self::rule( 'price', '', 'fr' ), self::rule( 'price' ), self::rule( 'price', 'product' ) ) ),
				array( 'rules' => array( self::rule( 'price', '', 'fr' ), self::rule( 'price', 'product' ) ) ),
			),
			'unknown keys are dropped'                  => array(
				array(
					'rules' => array( array_merge( $color, array( 'evil' => '<script>' ) ) ),
					'evil'  => 'x',
				),
				array( 'rules' => array( $color ) ),
			),
			'rows that are not arrays are dropped'      => array(
				array( 'rules' => array( 'price', 7, null, $color ) ),
				array( 'rules' => array( $color ) ),
			),
			'rules that are not a list give no rules'   => array( array( 'rules' => 'price' ), array( 'rules' => array() ) ),
			'input that is not an array gives no rules' => array( 'rules', array( 'rules' => array() ) ),
			'null gives no rules'                       => array( null, array( 'rules' => array() ) ),
		);
	}

	/**
	 * @spec SYNC-08
	 * @group security
	 * @group pending
	 */
	public function test_defaults(): void {
		$this->assertSame( array( 'rules' => array() ), $this->module()->default_settings() );
	}

	/**
	 * @dataProvider inputs
	 * @spec SYNC-08
	 * @group security
	 * @group pending
	 *
	 * @param mixed                $input    Raw input.
	 * @param array<string, mixed> $expected Clean settings.
	 */
	public function test_sanitize_settings_keeps_only_clean_rules( mixed $input, array $expected ): void {
		$module = $this->module();

		$clean = $module->sanitize_settings( $input );

		$this->assertSame( self::canonical( $expected ), self::canonical( $clean ) );
		$this->assertSame( $clean, $module->sanitize_settings( $clean ), 'sanitize_settings() returns its own output unchanged.' );
	}

	/**
	 * Keys the tab must reject.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function blocked_keys(): array {
		$keys = array(
			'_edit_lock',
			'_edit_last',
			'_wp_old_slug',
			'_wp_old_date',
			'_wp_trash_meta_status',
			'_wp_trash_meta_time',
			'_wp_desired_post_slug',
			'_encloseme',
			'_pingme',
			'_wp_attached_file',
			'_wp_attachment_metadata',
			'_wp_attachment_backup_sizes',
			'_wp_attachment_is_custom_header',
			'_wp_attachment_image_alt',
			'_cfpll_anything',
			'_thumbnail_id',
			'_wp_page_template',
		);
		return array_combine( $keys, array_map( static fn( $key ) => array( $key ), $keys ) );
	}

	/**
	 * @dataProvider blocked_keys
	 * @spec SYNC-08
	 * @group security
	 * @group pending
	 *
	 * @param string $key Blocked meta key.
	 */
	public function test_blocked_keys_are_rejected_with_a_notice( string $key ): void {
		$module = $this->module();
		$color  = self::rule( 'color' );

		$clean = $module->sanitize_settings( array( 'rules' => array( self::rule( $key ), $color ) ) );

		$this->assertSame( self::canonical( array( 'rules' => array( $color ) ) ), self::canonical( $clean ) );
		$this->assertStringContainsString( $key, self::settings_messages(), 'An admin notice names the rejected key.' );
	}

	/**
	 * @spec SYNC-08
	 * @group security
	 * @group pending
	 */
	public function test_saving_the_tab_stores_the_sanitized_settings_and_stays_admin_only(): void {
		$module = $this->module();
		$posted = array(
			'rules' => array( self::rule( ' price ' ), self::rule( '_edit_lock' ), self::rule( 'size', 'internal_log' ) ),
			'evil'  => 'x',
		);

		$this->login();
		( new Settings( new Plugin() ) )->register_setting();
		update_option(
			Options::OPTION_NAME,
			array(
				'_tab' => 'sync',
				'sync' => $posted,
			)
		);
		$stored = get_option( Options::OPTION_NAME );

		$this->assertIsArray( $stored );
		$this->assertSame( self::canonical( $module->sanitize_settings( $posted ) ), self::canonical( $stored['sync'] ?? null ) );
		$this->assertSame( self::canonical( array( 'rules' => array( self::rule( 'price' ) ) ) ), self::canonical( $stored['sync'] ?? null ) );

		// What options.php relies on for the nonce and capability checks (CORE-12).
		$this->assertContains( Options::OPTION_NAME, $GLOBALS['new_allowed_options'][ Settings::GROUP ] ?? array() );
		$this->assertSame( 'manage_options', apply_filters( 'option_page_capability_' . Settings::GROUP, 'manage_options' ) );
		$this->login( 'editor' );
		$this->assertSame( '', $this->render_tab(), 'An editor sees no settings form.' );
	}

	/**
	 * Form controls of some HTML that have no `<label>`: neither a `label[for]` naming their id nor
	 * an enclosing `<label>`. Hidden inputs and buttons need none.
	 *
	 * @param string $html HTML.
	 * @return string[] The `name` of each unlabelled control.
	 */
	private function unlabelled_controls( string $html ): array {
		$dom = new \DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8"?><body>' . $html . '</body>' );
		libxml_clear_errors();
		$xpath = new \DOMXPath( $dom );

		$missing  = array();
		$controls = $xpath->query( '//input[not(@type="hidden" or @type="submit" or @type="button" or @type="reset" or @type="image")] | //select | //textarea' );
		foreach ( false === $controls ? array() : $controls as $control ) {
			if ( ! $control instanceof \DOMElement ) {
				continue;
			}
			$id        = $control->getAttribute( 'id' );
			$by_for    = '' !== $id && $xpath->query( '//label[@for="' . $id . '"]' )->length > 0;
			$enclosing = $xpath->query( 'ancestor::label', $control )->length > 0;
			if ( ! $by_for && ! $enclosing ) {
				$missing[] = $control->getAttribute( 'name' );
			}
		}
		return $missing;
	}

	/**
	 * Visible text of the tab, with typographic apostrophes made plain.
	 */
	private function tab_text(): string {
		return str_replace( array( '’', '&#8217;' ), "'", $this->text( $this->render_tab() ) );
	}

	/**
	 * @spec SYNC-08
	 * @group security
	 * @group pending
	 */
	public function test_the_tab_shows_what_syncs_and_labels_every_control(): void {
		PLL()->options['sync'] = array( 'taxonomies', 'post_meta' );
		$this->boot_sync( true, array( self::rule( 'price' ), self::rule( '_sku', self::$product, 'en' ) ) );
		$this->login();

		$html = $this->render_tab();
		$text = $this->text( $html );

		$this->assert_sync_booted();
		$this->assertNotSame( '', $text, 'The tab renders for an administrator.' );
		$this->assertStringContainsString( 'Polylang', $text, 'Polylang\'s own sync options are labelled as Polylang\'s.' );
		$this->assertTrue( str_contains( $text, 'Taxonomies' ) || str_contains( $text, 'taxonomies' ), 'Polylang\'s active taxonomy sync is shown.' );
		$this->assertTrue( str_contains( $text, 'Custom fields' ) || str_contains( $text, 'post_meta' ), 'Polylang\'s active custom-field sync is shown.' );
		foreach ( array( 'price', '_sku', self::$product ) as $shown ) {
			$this->assertStringContainsString( $shown, $text, 'Each rule shows its key and post type scope.' );
		}
		$this->assertTrue( str_contains( $text, 'English' ) || preg_match( '/\ben\b/', $text ), 'A rule shows its source language.' );
		$this->assertSame( array(), $this->unlabelled_controls( $html ), 'Every input and select has a <label>.' );
	}

	/**
	 * @spec SYNC-08
	 * @group security
	 * @group pending
	 */
	public function test_a_one_way_rule_on_a_public_key_warns_while_polylang_syncs_custom_fields(): void {
		PLL()->options['sync'] = array( 'post_meta' );
		$this->boot_sync( true, array( self::rule( 'price', '', 'en' ), self::rule( '_sku', '', 'en' ), self::rule( 'color' ) ) );
		$this->login();

		$with_post_meta        = $this->tab_text();
		PLL()->options['sync'] = array();
		$without_post_meta     = $this->tab_text();

		$this->assert_sync_booted();
		$this->assertSame( 1, substr_count( $with_post_meta, self::$warning ), 'Only the one-way rule on a public key warns.' );
		$this->assertSame( 0, substr_count( $without_post_meta, self::$warning ), 'No warning while Polylang\'s Custom fields sync is off.' );
	}

	/**
	 * @spec SYNC-09
	 * @group coexistence
	 * @group pending
	 */
	public function test_module_is_registered_and_off_by_default(): void {
		delete_option( Options::OPTION_NAME );
		$plugin = new Plugin();
		$plugin->boot();

		$this->assertArrayHasKey( 'sync', $plugin->registry()->all() );
		$this->assertNotContains( 'sync', $plugin->registry()->booted() );
	}

	/**
	 * @spec SYNC-09
	 * @group coexistence
	 * @group pending
	 */
	public function test_module_overlaps_pro_and_is_held_back_when_pro_is_active(): void {
		$plugin  = new Plugin();
		$modules = $plugin->registry()->all();
		$this->assertArrayHasKey( 'sync', $modules );
		$this->assertTrue( $modules['sync']->overlaps_pro() );

		$booted = $plugin->registry()->boot( array( 'sync' => true ), Dependency::PRO_ACTIVE, $plugin->adapter() );

		$this->assertNotContains( 'sync', $booted );
		$this->assertContains( 'sync', $plugin->registry()->blocked_by_pro() );
	}

	/**
	 * @spec SYNC-09
	 * @group coexistence
	 * @group pending
	 */
	public function test_module_off_changes_nothing_even_with_rules_saved(): void {
		$rules  = array( self::rule( 'price' ), self::rule( '_sku' ) );
		$off    = $this->group( 'post', array( 'en', 'fr' ) );
		$pll_on = $this->group( 'post', array( 'en', 'fr' ) );
		$on     = $this->group( 'post', array( 'en', 'fr' ) );
		$plugin = $this->boot_sync( false, $rules );
		$this->assertArrayHasKey( 'sync', $plugin->registry()->all() );
		$this->assertNotContains( 'sync', $plugin->registry()->booted() );
		$this->login();

		// Polylang's custom-field sync off: nothing syncs.
		update_post_meta( $off['en'], 'price', '25' );
		wp_update_post(
			array(
				'ID'         => $off['en'],
				'post_title' => 'Saved',
			)
		);
		$this->assertSame( array(), $this->rows( $off['fr'], 'price' ) );

		// Polylang's custom-field sync on: only what Polylang syncs, so the public key and not `_sku`.
		PLL()->options['sync'] = array( 'post_meta' );
		update_post_meta( $pll_on['en'], 'price', '25' );
		update_post_meta( $pll_on['en'], '_sku', 'CH-01' );
		$this->assertSame( array( '25' ), $this->rows( $pll_on['fr'], 'price' ), 'Polylang syncs the public key.' );
		$this->assertSame( array(), $this->rows( $pll_on['fr'], '_sku' ), 'The saved rule for _sku does nothing.' );

		// Control: with the module on, the same edit syncs.
		PLL()->options['sync'] = array();
		$this->boot_sync( true, $rules );
		$this->assert_sync_booted();
		update_post_meta( $on['en'], 'price', '25' );
		$this->assertSame( array( '25' ), $this->rows( $on['fr'], 'price' ) );
	}

	/**
	 * A front-end view of a post.
	 *
	 * @param int $id Post.
	 */
	private function front_end_request( int $id ): void {
		$this->go_to( (string) get_permalink( $id ) );
		while ( have_posts() ) {
			the_post();
			apply_filters( 'the_content', get_the_content() );
			get_post_meta( $id, 'price', true );
		}
		wp_reset_postdata();
	}

	/**
	 * An admin screen that neither saves a post nor writes post metadata.
	 *
	 * @param int $id Post.
	 */
	private function plain_admin_request( int $id ): void {
		set_current_screen( 'edit-post' );
		ob_start();
		do_action( 'admin_notices' );
		ob_end_clean();
		get_post_meta( $id, 'price', true );
		get_the_title( $id );
	}

	/**
	 * SYNC-10 in its own terms: with the module on and rules saved, no query of these requests is
	 * issued from Companion code (a frame of `CompanionForPolylang\` outside the tests on its call
	 * stack), and Companion code writes no option. Comparing the queries of a run with the module off
	 * against a run with it on does not test that: the runs differ without any Companion query, e.g.
	 * WordPress creates the first revision of a post on its first save and caches warm up between runs.
	 * Each request is measured on its first run after boot, as in production where every request is a
	 * fresh process, then once more.
	 *
	 * @spec SYNC-10
	 * @group performance
	 * @group pending
	 */
	public function test_requests_with_nothing_to_do_run_no_query_from_the_module(): void {
		$rules = array( self::rule( 'price' ), self::rule( '_sku', self::$product, 'en' ) );
		$group = $this->group( 'post', array( 'en', 'fr' ) );
		$solo  = $this->make_post( 'en' );
		$log   = self::factory()->post->create( array( 'post_type' => self::$internal_log ) );
		$this->login();

		// Each save sets another menu_order, so it really writes.
		$order = 1;
		$save  = static function ( int $id ) use ( &$order ): void {
			wp_update_post(
				array(
					'ID'         => $id,
					'menu_order' => ++$order,
				)
			);
		};

		$this->boot_sync( true, $rules );
		$this->assert_sync_booted();

		$states = array(
			'Front-end request'                                                => fn() => $this->front_end_request( $group['en'] ),
			'Admin request that neither saves a post nor writes post metadata' => fn() => $this->plain_admin_request( $group['en'] ),
			'Saving a post of an untranslated post type'                       => fn() => $save( $log ),
			'Saving a post with no translations'                               => fn() => $save( $solo ),
		);
		$options = array();
		$this->record_option_writes( $options );
		foreach ( array( 'first', 'second' ) as $run ) {
			foreach ( $states as $state => $request ) {
				$queries = $this->attributed_queries( $request );
				if ( 'Saving a post of an untranslated post type' === $state ) {
					$this->assertNotSame( array(), $queries, 'Control: the query recorder sees the save.' );
				}
				$this->assertSame( array(), $this->from_companion( $queries ), $state . ', ' . $run . ' run: queries from Companion.' );
			}
		}
		$this->stop_recording_option_writes();
		$this->assertSame( array(), $options, 'Options written by Companion.' );

		// Control: a matching write still syncs.
		update_post_meta( $group['en'], 'price', '25' );
		$this->assertSame( array( '25' ), $this->rows( $group['fr'], 'price' ) );
	}

	/**
	 * Whether Companion code outside the tests is on the current call stack, and the stack.
	 *
	 * @return array{0: bool, 1: string}
	 */
	private static function companion_on_stack(): array {
		$frames = array_map( 'strval', (array) wp_debug_backtrace_summary( null, 0, false ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_wp_debug_backtrace_summary -- attributes each write to its caller.
		$ours   = false;
		foreach ( $frames as $frame ) {
			if ( str_starts_with( $frame, 'CompanionForPolylang\\' ) && ! str_starts_with( $frame, 'CompanionForPolylang\\Tests\\' ) ) {
				$ours = true;
			}
		}
		return array( $ours, implode( ', ', $frames ) );
	}

	/**
	 * Queries a callback runs, each with its call stack and whether Companion code outside the tests is on it.
	 *
	 * @param callable $run Callback.
	 * @return array<int, array{sql: string, stack: string, ours: bool}>
	 */
	private function attributed_queries( callable $run ): array {
		$queries  = array();
		$recorder = static function ( $query ) use ( &$queries ) {
			list( $ours, $stack ) = self::companion_on_stack();
			$queries[]            = array(
				'sql'   => (string) $query,
				'stack' => $stack,
				'ours'  => $ours,
			);
			return $query;
		};
		add_filter( 'query', $recorder, PHP_INT_MAX );
		$run();
		remove_filter( 'query', $recorder, PHP_INT_MAX );
		return $queries;
	}

	/**
	 * Queries issued from Companion code, each with its stack.
	 *
	 * @param array<int, array{sql: string, stack: string, ours: bool}> $queries Recorded queries.
	 * @return string[]
	 */
	private function from_companion( array $queries ): array {
		$out = array();
		foreach ( $queries as $q ) {
			if ( $q['ours'] ) {
				$out[] = $q['sql'] . ' FROM ' . $q['stack'];
			}
		}
		return $out;
	}

	/**
	 * Option write recorders added by record_option_writes().
	 *
	 * @var array<string, callable>
	 */
	private array $option_recorders = array();

	/**
	 * Records each option Companion code adds, updates or deletes, with its stack, until stop_recording_option_writes().
	 *
	 * @param string[] $writes Receives the writes.
	 */
	private function record_option_writes( array &$writes ): void {
		$note = static function ( string $what, string $option ) use ( &$writes ): void {
			list( $ours, $stack ) = self::companion_on_stack();
			if ( $ours ) {
				$writes[] = $what . ' ' . $option . ' FROM ' . $stack;
			}
		};

		$this->option_recorders = array(
			'pre_update_option' => static function ( $value, $option ) use ( $note ) {
				$note( 'update', (string) $option );
				return $value;
			},
			'add_option'        => static function ( $option ) use ( $note ): void {
				$note( 'add', (string) $option );
			},
			'delete_option'     => static function ( $option ) use ( $note ): void {
				$note( 'delete', (string) $option );
			},
		);
		add_filter( 'pre_update_option', $this->option_recorders['pre_update_option'], PHP_INT_MAX, 2 );
		add_action( 'add_option', $this->option_recorders['add_option'], PHP_INT_MAX );
		add_action( 'delete_option', $this->option_recorders['delete_option'], PHP_INT_MAX );
	}

	/**
	 * Removes the recorders record_option_writes() added.
	 */
	private function stop_recording_option_writes(): void {
		remove_filter( 'pre_update_option', $this->option_recorders['pre_update_option'], PHP_INT_MAX );
		remove_action( 'add_option', $this->option_recorders['add_option'], PHP_INT_MAX );
		remove_action( 'delete_option', $this->option_recorders['delete_option'], PHP_INT_MAX );
		$this->option_recorders = array();
	}
}
