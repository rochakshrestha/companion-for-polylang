<?php
/**
 * Tests STATUS's access rules, input handling, read-only behaviour, switch and cost (docs/specs/status.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Admin\Settings;
use CompanionForPolylang\Dependency;
use CompanionForPolylang\Plugin;
use CompanionForPolylang\Tests\Fixtures\StatusSite;
use WP_UnitTestCase;

/**
 * Every test boots the module and asserts it is booted first, so it fails on a base without it.
 */
class StatusGuardsTest extends WP_UnitTestCase {

	use StatusSite;

	/**
	 * Languages, types and groups.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_status_site();
	}

	/**
	 * Restores Polylang and the roles.
	 */
	public function tear_down(): void {
		$this->tear_down_status_site();
		parent::tear_down();
	}

	/**
	 * @spec STATUS-08
	 * @group pending
	 * @group security
	 */
	public function test_a_type_the_user_cannot_edit_others_posts_of_is_left_out(): void {
		$this->boot_status( true );
		$this->assert_status_booted();
		$this->login();
		$summary = $this->summary( $this->page() );
		$this->assertArrayHasKey( self::$book, $summary, 'Control: with the capabilities the book row is there.' );
		$this->assertSame( 1, $summary[ self::$book ]['fr']['n'] ?? -1 );

		$this->revoke_book_caps();
		$this->login();
		$this->assertFalse( current_user_can( get_post_type_object( self::$book )->cap->edit_others_posts ), 'Fixture: the administrator lacks the book capabilities.' );
		$html    = $this->page();
		$summary = $this->summary( $html );
		$this->assertArrayNotHasKey( self::$book, $summary, 'No book row.' );
		$this->assertSame( 4, $summary['post']['ne']['n'] ?? -1, 'Posts are unaffected.' );

		$forged = $this->page(
			array(
				'type' => self::$book,
				'lang' => 'fr',
			)
		);
		$this->assertNotSame( array(), $this->summary( $forged ), 'The summary shows instead.' );
		$this->assertSame( array(), $this->detail( $forged ), 'No book detail.' );
		$this->assertStringNotContainsString( 'post=' . $this->groups['K2']['en'] . '&', $forged );
	}

	/**
	 * @spec STATUS-08
	 * @group pending
	 * @group security
	 */
	public function test_a_source_the_user_cannot_edit_is_not_shown(): void {
		$this->boot_status( true );
		$this->assert_status_booted();
		$this->login();
		$hidden = $this->groups['C']['en'];
		$args   = array(
			'type' => 'post',
			'lang' => 'ne',
		);
		$this->assertContains( $hidden, $this->sources( $this->page( $args ) ), 'Control: C is listed with its link.' );

		add_filter(
			'map_meta_cap',
			static function ( $caps, $cap, $user, $args ) use ( $hidden ) {
				return 'edit_post' === $cap && (int) ( $args[0] ?? 0 ) === $hidden ? array( 'do_not_allow' ) : $caps;
			},
			10,
			4
		);
		$rows = $this->detail( $this->page( $args ) );

		$this->assertGreaterThan( 1, count( $rows ), 'The other rows stay.' );
		$found = false;
		foreach ( $rows as $row ) {
			if ( str_contains( $row['text'], '(not available)' ) ) {
				$found = true;
				$this->assertSame( array(), $row['edit'], 'No link.' );
				$this->assertSame( array(), $row['plus'], 'No "Add translation".' );
				$this->assertStringNotContainsString( get_the_title( $hidden ), $row['text'], 'No title.' );
			}
		}
		$this->assertTrue( $found, 'A row says "(not available)".' );
	}

	/**
	 * @spec STATUS-09
	 * @group pending
	 * @group security
	 */
	public function test_query_args_are_validated_and_never_printed_raw(): void {
		$this->boot_status( true );
		$this->assert_status_booted();
		$this->login();
		$valid = $this->page(
			array(
				'type' => 'post',
				'lang' => 'ne',
			)
		);
		$this->assertNotSame( array(), $this->detail( $valid ), 'Control: valid args show the detail.' );

		$bad = array(
			array( 'type' => '<script>alert(1)</script>' ),
			array(
				'type' => 'post',
				'lang' => 'zz',
			),
			array(
				'type' => self::$note,
				'lang' => 'ne',
			),
			array(
				'type' => 'post',
				'lang' => '"><script>alert(1)</script>',
			),
			array(
				'type'  => 'post',
				'lang'  => 'ne',
				'paged' => '-5',
			),
			array(
				'type'  => array( 'post' ),
				'lang'  => 'ne',
				'paged' => 'x',
			),
		);
		foreach ( $bad as $i => $args ) {
			$html = $this->page( $args );
			$this->assertStringNotContainsString( '<script>alert', $html, 'Case ' . $i );
			$this->assertStringNotContainsString( 'alert(1)', $html, 'Case ' . $i );
			if ( 'post' === ( $args['type'] ?? '' ) && 'ne' === ( $args['lang'] ?? '' ) ) {
				continue; // A bad `paged` only: the detail still shows.
			}
			$this->assertSame( array(), $this->detail( $html ), 'Case ' . $i . ' shows the summary.' );
			$this->assertSame( 4, $this->summary( $html )['post']['ne']['n'] ?? -1, 'Case ' . $i . ' shows the summary.' );
		}
	}

	/**
	 * @spec STATUS-10
	 * @group pending
	 * @group coexistence
	 */
	public function test_viewing_the_screen_writes_nothing(): void {
		$this->boot_status( true );
		$this->assert_status_booted();
		$this->login();
		$snapshot = static function (): array {
			global $wpdb;
			$out = array();
			foreach ( array( 'posts', 'postmeta', 'terms', 'term_taxonomy', 'term_relationships', 'termmeta' ) as $table ) {
				$out[ $table ] = md5( (string) wp_json_encode( $wpdb->get_results( "SELECT * FROM {$wpdb->$table} ORDER BY 1, 2", ARRAY_A ) ) ); // phpcs:ignore WordPress.DB
			}
			$options        = $wpdb->get_results( "SELECT option_name, option_value FROM $wpdb->options WHERE option_name NOT LIKE '\\_transient\\_%' AND option_name NOT LIKE '\\_site\\_transient\\_%' ORDER BY option_name", ARRAY_A ); // phpcs:ignore WordPress.DB
			$out['options'] = md5( (string) wp_json_encode( $options ) );
			return $out;
		};
		$before   = $snapshot();

		$summary = $this->summary( $this->page() );
		$detail  = $this->detail(
			$this->page(
				array(
					'type' => 'post',
					'lang' => 'ne',
				)
			)
		);

		$this->assertSame( 4, $summary['post']['ne']['n'] ?? -1, 'Control: the page rendered its numbers.' );
		$this->assertCount( 4, $detail );
		$this->assertSame( $before, $snapshot(), 'Posts, meta, terms and options are unchanged.' );
	}

	/**
	 * @spec STATUS-10
	 * @group pending
	 * @group coexistence
	 */
	public function test_the_post_list_columns_are_unchanged(): void {
		$base = (array) apply_filters( 'manage_posts_columns', array( 'title' => 'Title' ), 'post' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- core hook.
		$this->boot_status( true );
		$this->assert_status_booted();
		$this->login();
		$this->page(); // Control: the module's hooks are in place.

		$this->assertSame( $base, (array) apply_filters( 'manage_posts_columns', array( 'title' => 'Title' ), 'post' ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- core hook.
		$this->assertSame( $base, (array) apply_filters( 'manage_post_posts_columns', $base ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- core hook.
	}

	/**
	 * @spec STATUS-11
	 * @group pending
	 * @group coexistence
	 */
	public function test_without_a_stored_switch_the_module_is_on(): void {
		$this->boot_status( null );
		$this->assert_status_booted();
		$this->login();
		$this->assertNotNull( $this->menu_entry() );
		$this->assertInstanceOf( \CompanionForPolylang\Modules\EnabledByDefault::class, $this->status_plugin->registry()->all()['status'] );
	}

	/**
	 * @spec STATUS-11
	 * @group pending
	 * @group coexistence
	 */
	public function test_saving_the_modules_tab_with_the_switch_unticked_turns_it_off(): void {
		$this->boot_status( null );
		$this->assert_status_booted();
		$this->login();
		$this->assertNotNull( $this->menu_entry(), 'Control: before saving, the menu exists.' );

		delete_option( \CompanionForPolylang\Options::OPTION_NAME );
		( new Settings( new Plugin() ) )->register_setting();
		update_option(
			\CompanionForPolylang\Options::OPTION_NAME,
			array(
				'_tab'    => 'modules',
				'modules' => array(),
			)
		);
		$stored = get_option( \CompanionForPolylang\Options::OPTION_NAME );
		$this->assertIsArray( $stored );
		$this->assertArrayHasKey( 'status', (array) ( $stored['modules'] ?? array() ) );
		$this->assertFalse( $stored['modules']['status'] );

		remove_all_actions( 'admin_menu' );
		$plugin = new Plugin();
		$plugin->boot();
		$this->assertNotContains( 'status', $plugin->registry()->booted(), 'Off on later requests.' );
		$this->assertNull( $this->menu_entry(), 'No menu.' );
	}

	/**
	 * @spec STATUS-11
	 * @group pending
	 * @group coexistence
	 */
	public function test_with_polylang_pro_the_module_still_boots(): void {
		$plugin = new Plugin();

		$booted = $plugin->registry()->boot( array( 'status' => true ), Dependency::PRO_ACTIVE, $plugin->adapter() );

		$this->assertContains( 'status', $booted );
		$this->assertFalse( $plugin->registry()->all()['status']->overlaps_pro() );
		$this->login();
		$this->assertNotNull( $this->menu_entry(), 'The submenu exists.' );
	}

	/**
	 * @spec STATUS-12
	 * @group pending
	 * @group coexistence
	 */
	public function test_the_admin_language_filter_does_not_change_the_numbers(): void {
		$this->boot_status( true );
		$this->assert_status_booted();
		$this->login();
		$before = $this->summary( $this->page() );
		$this->assertNotSame( array(), $before );

		$fr = PLL()->model->get_language( 'fr' );
		add_action(
			'parse_query',
			static function ( $query ) use ( $fr ) {
				( new \PLL_Query( $query, PLL()->model ) )->filter_query( $fr );
			}
		);
		$plain = ( new \WP_Query() )->query(
			array(
				'post_type'   => 'post',
				'post_status' => 'any',
				'fields'      => 'ids',
			)
		);
		$this->assertEqualsCanonicalizing( array( $this->groups['A']['fr'], $this->groups['B']['fr'], $this->groups['D']['fr'] ), $plain, 'Control: the filter leaves only fr posts to a plain query.' );

		$this->assertSame( $before, $this->summary( $this->page() ) );
		$this->assertEqualsCanonicalizing(
			array( $this->groups['E']['en'], $this->groups['C']['en'], $this->groups['B']['en'], $this->groups['D']['fr'] ),
			$this->sources(
				$this->page(
					array(
						'type' => 'post',
						'lang' => 'ne',
					)
				)
			),
			'The detail view lists the same groups.'
		);
	}

	/**
	 * @spec STATUS-13
	 * @group pending
	 * @group performance
	 */
	public function test_other_requests_run_no_query_from_the_module(): void {
		$this->boot_status( true );
		$this->assert_status_booted();
		$this->login();
		$page = $this->our_queries( fn() => $this->page() );
		$this->assertNotSame( array(), $page, 'Control: the recorder sees the module\'s own page.' );

		$post  = $this->groups['A']['en'];
		$front = $this->our_queries(
			function () use ( $post ) {
				$this->go_to( (string) get_permalink( $post ) );
				while ( have_posts() ) {
					the_post();
					apply_filters( 'the_content', get_the_content() );
				}
				wp_reset_postdata();
			}
		);
		$this->assertSame( array(), $front, 'Front end.' );

		$admin = $this->our_queries(
			static function (): void {
				set_current_screen( 'edit-post' );
				ob_start();
				do_action( 'admin_notices' );
				ob_end_clean();
			}
		);
		$this->assertSame( array(), $admin, 'Another admin screen.' );
	}

	/**
	 * @spec STATUS-13
	 * @group pending
	 * @group performance
	 */
	public function test_queries_do_not_grow_with_the_number_of_posts_in_a_batch(): void {
		global $wpdb;
		$this->boot_status( true );
		$this->assert_status_booted();
		$this->login();
		$this->page(); // Warm Polylang's own caches.
		$measure = function () use ( $wpdb ): int {
			wp_cache_flush();
			$before = $wpdb->num_queries;
			$this->assertNotSame( array(), $this->summary( $this->page() ) );
			return $wpdb->num_queries - $before;
		};
		$small   = $measure();
		for ( $i = 0; $i < 25; $i++ ) {
			$this->make_group( 'post', array( 'en', 'fr' ) );
		}
		$large = $measure();

		$this->assertGreaterThan( 0, $small, 'Control: the page queries the database.' );
		$this->assertSame( $small, $large, '8 posts and 58 posts cost the same number of queries.' );
	}
}
