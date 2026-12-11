<?php
/**
 * Tests BULK's capability, nonce, settings and cost guards (docs/specs/bulk.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Admin\Settings;
use CompanionForPolylang\Modules\HasSettings;
use CompanionForPolylang\Options;
use CompanionForPolylang\Plugin;
use CompanionForPolylang\Tests\Fixtures\BulkSite;
use WP_Syntex\Polylang\Capabilities\Capabilities;
use WP_Syntex\Polylang\Capabilities\User\Creator;
use WP_Syntex\Polylang\Capabilities\User\Creator_Interface;
use WP_Syntex\Polylang\Capabilities\User\NOOP;
use WP_Syntex\Polylang\Capabilities\User\User_Interface;
use WP_UnitTestCase;

/**
 * Each negative assertion follows a control that only holds once the module exists.
 */
class BulkGuardsTest extends WP_UnitTestCase {

	use BulkSite;

	/**
	 * Languages and Polylang's objects.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_bulk_site();
	}

	/**
	 * Restores Polylang and the registered setting.
	 */
	public function tear_down(): void {
		unregister_setting( Settings::GROUP, Options::OPTION_NAME );
		Capabilities::set_user_creator( new Creator() );
		$this->tear_down_bulk_site();
		parent::tear_down();
	}

	/**
	 * The registered `bulk` module, which must have settings.
	 */
	protected function module(): HasSettings {
		$modules = ( new Plugin() )->registry()->all();
		$this->assertArrayHasKey( 'bulk', $modules, 'No module with id "bulk" is registered.' );
		$this->assertInstanceOf( HasSettings::class, $modules['bulk'], 'The "bulk" module has no settings.' );
		return $modules['bulk'];
	}

	/**
	 * @spec BULK-08
	 * @group pending
	 * @group security
	 */
	public function test_a_user_who_cannot_create_posts_creates_nothing(): void {
		$p = $this->make_post( 'en' );
		$this->boot_bulk();
		$this->assert_bulk_booted();

		$this->login();
		$key = $this->bulk_key();
		$this->assertSame( '2', $this->arg( $this->run_bulk( array( $p ) ), 'cfpll_bulk_created' ), 'Control: an administrator creates them.' );

		// A forged request: the dropdown offers a subscriber nothing, so the action key is passed explicitly.
		$q = $this->make_post( 'en' );
		$this->login( 'subscriber' );
		$before = $this->count_posts_of( 'post' );
		$this->run_bulk_or_die( array( $q ), null, 'post', $key );
		$this->assertSame( $before, $this->count_posts_of( 'post' ) );
		$this->assertSame( array( 'en' => $q ), $this->group_of( $q ) );
	}

	/**
	 * @spec BULK-08
	 * @group pending
	 * @group security
	 */
	public function test_a_language_the_user_may_not_translate_into_is_refused(): void {
		$p = $this->make_post( 'en' );
		$this->boot_bulk();
		$this->assert_bulk_booted();
		$this->login();
		$this->assertSame( '2', $this->arg( $this->run_bulk( array( $this->make_post( 'en' ) ) ), 'cfpll_bulk_created' ), 'Control: unrestricted, both languages are created.' );

		// Polylang's own restriction hook: free uses a user that allows everything, so swap in one that refuses `ne`.
		$this->restrict_language( 'ne' );

		$location = $this->run_bulk( array( $p ) );

		$group = $this->group_of( $p );
		$this->assertArrayHasKey( 'fr', $group );
		$this->assertArrayNotHasKey( 'ne', $group );
		$this->assertSame( '1', $this->arg( $location, 'cfpll_bulk_skipped' ), 'The source counts as skipped.' );
	}

	/**
	 * Makes Polylang's `can_translate()` refuse a language, through its public user-creator setter.
	 *
	 * @param string $slug Language slug.
	 */
	private function restrict_language( string $slug ): void {
		Capabilities::set_user_creator(
			new class( $slug ) implements Creator_Interface {
				/**
				 * Refused language slug.
				 *
				 * @var string
				 */
				private string $refused;

				/**
				 * Constructor.
				 *
				 * @param string $refused Language slug.
				 */
				public function __construct( string $refused ) {
					$this->refused = $refused;
				}

				/**
				 * A user that refuses one language.
				 *
				 * @param \WP_User $user User.
				 */
				public function get( \WP_User $user ): User_Interface {
					return new class( $user, $this->refused ) extends NOOP {
						/**
						 * Refused language slug.
						 *
						 * @var string
						 */
						private string $refused;

						/**
						 * Constructor.
						 *
						 * @param \WP_User $user    User.
						 * @param string   $refused Language slug.
						 */
						public function __construct( \WP_User $user, string $refused ) {
							parent::__construct( $user );
							$this->refused = $refused;
						}

						/**
						 * Refuses one language.
						 *
						 * @param \PLL_Language $language Language.
						 */
						public function can_translate( \PLL_Language $language ): bool {
							return $language->slug !== $this->refused;
						}
					};
				}
			}
		);
	}

	/**
	 * @spec BULK-09
	 * @group pending
	 * @group security
	 */
	public function test_a_source_the_user_cannot_read_is_skipped(): void {
		$mine   = $this->make_post( 'en' );
		$secret = $this->make_post(
			'en',
			array(
				'post_status' => 'private',
				'post_author' => self::factory()->user->create( array( 'role' => 'editor' ) ),
			)
		);
		$locked = $this->make_post( 'en', array( 'post_password' => 'pw' ) );
		$this->boot_bulk();
		$this->assert_bulk_booted();

		// Control: an administrator translates all three.
		$this->login();
		$this->assertSame( '6', $this->arg( $this->run_bulk( array( $mine, $secret, $locked ) ), 'cfpll_bulk_created' ) );

		$secret2 = $this->make_post(
			'en',
			array(
				'post_status' => 'private',
				'post_author' => self::factory()->user->create( array( 'role' => 'editor' ) ),
			)
		);
		$locked2 = $this->make_post( 'en', array( 'post_password' => 'pw' ) );
		$mine2   = $this->make_post( 'en' );
		$this->login( 'contributor' );
		$location = $this->run_bulk( array( $secret2, $locked2, $mine2 ) );

		$this->assertSame( array( 'en' => $secret2 ), $this->group_of( $secret2 ) );
		$this->assertSame( array( 'en' => $locked2 ), $this->group_of( $locked2 ) );
		$this->assertSame( '2', $this->arg( $location, 'cfpll_bulk_skipped' ) );
	}

	/**
	 * @spec BULK-10
	 * @group pending
	 * @group security
	 */
	public function test_a_missing_or_invalid_nonce_creates_nothing(): void {
		$ok      = $this->make_post( 'en' );
		$invalid = $this->make_post( 'en' );
		$missing = $this->make_post( 'en' );
		$this->boot_bulk();
		$this->assert_bulk_booted();
		$this->login();

		$this->assertSame( '2', $this->arg( (string) $this->run_bulk_or_die( array( $ok ), null ), 'cfpll_bulk_created' ), 'Control: a valid nonce creates them.' );

		$before = $this->count_posts_of( 'post' );
		$this->run_bulk_or_die( array( $invalid ), 'not-a-nonce' );
		$this->run_bulk_or_die( array( $missing ), '' );

		$this->assertSame( $before, $this->count_posts_of( 'post' ) );
		$this->assertSame( array( 'en' => $invalid ), $this->group_of( $invalid ) );
		$this->assertSame( array( 'en' => $missing ), $this->group_of( $missing ) );
	}

	/**
	 * @spec BULK-10
	 * @group pending
	 * @group security
	 */
	public function test_other_actions_and_unfit_posts_are_ignored(): void {
		$p     = $this->make_post( 'en' );
		$trash = $this->make_post( 'en', array( 'post_status' => 'trash' ) );
		$auto  = $this->make_post( 'en', array( 'post_status' => 'auto-draft' ) );
		$page  = $this->make_post( 'en', array( 'post_type' => 'page' ) );
		$this->boot_bulk();
		$this->assert_bulk_booted();
		$this->login();

		$key = $this->bulk_key();
		$this->assertNotSame( '', $key, 'Control: the action is offered.' );

		$other = $this->run_bulk( array( $p ), 'post', null, 'trash' );
		$this->assertNull( $this->arg( $other, 'cfpll_bulk_created' ), 'Another action key is not ours.' );
		$this->assertSame( array( 'en' => $p ), $this->group_of( $p ) );

		$location = $this->run_bulk( array( $trash, $auto, $page ) );
		$this->assertSame( '0', $this->arg( $location, 'cfpll_bulk_created' ) );
		foreach ( array( $trash, $auto, $page ) as $id ) {
			$this->assertSame( array( 'en' => $id ), $this->group_of( $id ) );
		}
		$this->assertSame( '3', $this->arg( $location, 'cfpll_bulk_skipped' ), 'The trashed, auto-draft and wrong-type posts are skipped.' );

		// IDs that are not posts at all: nothing is created and nothing fatal happens.
		$before = $this->count_posts_of( 'post' );
		$this->run_bulk( array( 0, -5, 999999 ) );
		$this->assertSame( $before, $this->count_posts_of( 'post' ) );
	}

	/**
	 * Raw tab input and the settings it must give.
	 *
	 * @return array<string, array{0: mixed, 1: array{copy_content: bool}}>
	 */
	public static function inputs(): array {
		$off = array( 'copy_content' => false );
		$on  = array( 'copy_content' => true );
		return array(
			'checked'              => array( array( 'copy_content' => '1' ), $on ),
			'nothing checked'      => array( array(), $off ),
			'values other than 1'  => array( array( 'copy_content' => 'yes' ), $off ),
			'zero'                 => array( array( 'copy_content' => '0' ), $off ),
			'array instead of 1'   => array( array( 'copy_content' => array( '1' ) ), $off ),
			'unknown keys dropped' => array(
				array(
					'copy_content' => '1',
					'evil'         => '<script>',
				),
				$on,
			),
			'not an array'         => array( 'copy_content', $off ),
			'null'                 => array( null, $off ),
			'its own output'       => array( array( 'copy_content' => true ), $on ),
		);
	}

	/**
	 * @spec BULK-11
	 * @group pending
	 * @group security
	 */
	public function test_defaults(): void {
		$this->assertSame( array( 'copy_content' => true ), $this->module()->default_settings() );
	}

	/**
	 * @dataProvider inputs
	 * @spec BULK-11
	 * @group pending
	 * @group security
	 *
	 * @param mixed               $input    Raw input.
	 * @param array<string, bool> $expected Clean settings.
	 */
	public function test_sanitize_settings_keeps_one_boolean( mixed $input, array $expected ): void {
		$module = $this->module();

		$clean = $module->sanitize_settings( $input );

		$this->assertSame( $expected, $clean );
		$this->assertSame( $clean, $module->sanitize_settings( $clean ), 'sanitize_settings() returns its own output unchanged.' );
	}

	/**
	 * @spec BULK-11
	 * @group pending
	 * @group security
	 */
	public function test_saving_the_tab_stores_the_sanitized_settings_and_stays_admin_only(): void {
		$module = $this->module();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		( new Settings( new Plugin() ) )->register_setting();
		update_option(
			Options::OPTION_NAME,
			array(
				'_tab' => 'bulk',
				'bulk' => array(
					'copy_content' => '1',
					'evil'         => 'x',
				),
			)
		);
		$stored = get_option( Options::OPTION_NAME );

		$this->assertIsArray( $stored );
		$this->assertSame( array( 'copy_content' => true ), $stored['bulk'] ?? null );
		$this->assertSame( $module->sanitize_settings( array( 'copy_content' => '1' ) ), $stored['bulk'] ?? null );

		// What options.php relies on for the nonce and capability checks (CORE-12).
		$this->assertContains( Options::OPTION_NAME, $GLOBALS['new_allowed_options'][ Settings::GROUP ] ?? array() );
		$this->assertSame( 'manage_options', apply_filters( 'option_page_capability_' . Settings::GROUP, 'manage_options' ) );
	}

	/**
	 * @spec BULK-14
	 * @group pending
	 * @group performance
	 */
	public function test_requests_with_nothing_to_do_run_no_query_from_the_module(): void {
		$p = $this->make_post( 'en' );
		$this->boot_bulk();
		$this->assert_bulk_booted();
		$this->login();

		$front = $this->our_queries( fn() => $this->front_end_request( $p ) );
		$admin = $this->our_queries( fn() => $this->bulk_actions() );
		$this->assertSame( array(), $front );
		$this->assertSame( array(), $admin );

		// The action's cost per post does not depend on how many posts the site has.
		$first = count( $this->our_queries( fn() => $this->run_bulk( array( $p ) ) ) );
		for ( $i = 0; $i < 30; $i++ ) {
			$this->make_post( 'en' );
		}
		$q      = $this->make_post( 'en' );
		$second = count( $this->our_queries( fn() => $this->run_bulk( array( $q ) ) ) );
		$this->assertGreaterThan( 0, $first, 'Control: the action does run queries.' );
		$this->assertLessThanOrEqual( $first + 2, $second );
	}
}
