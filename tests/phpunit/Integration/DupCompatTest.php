<?php
/**
 * Tests how DUP gives way to other plugins and its `cfpll_duplicate_field` filter (docs/specs/compat.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Dependency;
use CompanionForPolylang\Plugin;
use CompanionForPolylang\Tests\Fixtures\DupSite;
use WP_UnitTestCase;

/**
 * Each negative assertion follows a control that only holds once the feature exists: the filter was
 * applied on the positive path of the same test.
 */
class DupCompatTest extends WP_UnitTestCase {

	use DupSite;

	/**
	 * Languages, post types, Polylang's links and sync.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_dup_site();
	}

	/**
	 * Clears the simulated request.
	 */
	public function tear_down(): void {
		$this->tear_down_dup_site();
		parent::tear_down();
	}

	/**
	 * A published English post with a title, content and excerpt.
	 *
	 * @param array<string, mixed> $args Overrides.
	 */
	private function source( array $args = array() ): int {
		$defaults = array(
			'post_status'  => 'publish',
			'post_title'   => 'Chaise',
			'post_content' => 'Source content',
			'post_excerpt' => 'Source excerpt',
		);
		return $this->make_post( 'en', wp_slash( array_merge( $defaults, $args ) ) );
	}

	/**
	 * Records every application of `cfpll_duplicate_field`, each as [ value, field, source, target, lang ].
	 * The callback returns the value unchanged.
	 *
	 * @param array<int, array<int, mixed>> $calls Receives the calls.
	 */
	private function record_filter( array &$calls ): void {
		add_filter(
			'cfpll_duplicate_field',
			static function ( $value = null, $field = null, $source_id = null, $target_id = null, $lang = null ) use ( &$calls ) {
				$calls[] = array( $value, $field, $source_id, $target_id, $lang );
				return $value;
			},
			10,
			5
		);
	}

	/**
	 * Makes an earlier callback (priority 5, below DUP's 10) supply a value for each given field.
	 *
	 * @param array<string, string> $values `default_*` field name without prefix => value.
	 */
	private function earlier_callbacks( array $values ): void {
		foreach ( $values as $field => $value ) {
			add_filter( 'default_' . $field, static fn() => $value, 5 );
		}
	}

	/**
	 * @spec COMPAT-01
	 * @group coexistence
	 * @group pending
	 */
	public function test_dup_gives_way_to_a_value_an_earlier_callback_set(): void {
		$this->boot_dup();
		$this->assert_dup_booted();
		$this->login();
		$calls = array();
		$this->record_filter( $calls );
		$this->earlier_callbacks( array( 'content' => '<p>Already translated</p>' ) );

		$post = $this->new_translation( $this->source() );

		$this->assertSame( '<p>Already translated</p>', $post->post_content );
		$this->assertSame( 'Chaise', $post->post_title );
		$this->assertSame( 'Source excerpt', $post->post_excerpt );
		$this->assertEqualsCanonicalizing( array( 'post_title', 'post_excerpt' ), array_column( $calls, 1 ), 'Control: the filter ran for the fields DUP filled, and not for post_content.' );
	}

	/**
	 * @spec COMPAT-02
	 * @group pending
	 */
	public function test_filter_changes_the_copied_text_and_receives_the_request(): void {
		$this->boot_dup();
		$this->assert_dup_booted();
		$this->login();
		$seen = array();
		add_filter(
			'cfpll_duplicate_field',
			static function ( $value = null, $field = null, $source_id = null, $target_id = null, $lang = null ) use ( &$seen ) {
				$seen[] = array( $field, $source_id, $target_id, $lang );
				return 'post_title' === $field && is_string( $value ) ? strtoupper( $value ) : $value;
			},
			10,
			5
		);
		$source = $this->source();

		$post = $this->new_translation( $source );

		$this->assertSame( 'CHAISE', $post->post_title );
		$this->assertContains( array( 'post_title', $source, $post->ID, 'fr' ), $seen );
		$this->assertSame( 'Source content', $post->post_content );
	}

	/**
	 * @spec COMPAT-02
	 * @group pending
	 */
	public function test_filter_returning_an_empty_string_leaves_the_field_empty(): void {
		$this->boot_dup();
		$this->assert_dup_booted();
		$this->login();
		$calls = array();
		$this->record_filter( $calls );
		$this->assertSame( 'Chaise', $this->new_translation( $this->source() )->post_title, 'Control: the filter ran and DUP copied the title.' );
		$this->assertNotSame( array(), $calls, 'Control: the filter was applied.' );
		$this->duplicated = array();

		remove_all_filters( 'cfpll_duplicate_field' );
		add_filter( 'cfpll_duplicate_field', static fn( $value, $field = '' ) => 'post_title' === $field ? '' : $value, 10, 2 );
		$post = $this->new_translation( $this->source() );

		$this->assertSame( '', $post->post_title );
		$this->assertSame( 'Source content', $post->post_content );
		$this->assertCount( 1, $this->duplicated, 'A field is still non-empty, so cfpll_after_duplicate fires.' );
	}

	/**
	 * @spec COMPAT-02
	 * @group pending
	 */
	public function test_filter_returning_a_non_string_falls_back_to_the_copied_value(): void {
		$this->boot_dup();
		$this->assert_dup_booted();
		$this->login();
		$calls = array();
		$this->record_filter( $calls );
		$this->new_translation( $this->source() );
		$this->assertNotSame( array(), $calls, 'Control: the filter was applied.' );

		remove_all_filters( 'cfpll_duplicate_field' );
		add_filter( 'cfpll_duplicate_field', static fn( $value, $field = '' ) => 'post_title' === $field ? array( 'not', 'a string' ) : $value, 10, 2 );
		$post = $this->new_translation( $this->source() );

		$this->assertSame( 'Chaise', $post->post_title );
	}

	/**
	 * @spec COMPAT-02
	 * @group pending
	 */
	public function test_after_duplicate_fires_only_if_a_field_is_non_empty_after_the_filter(): void {
		$this->boot_dup();
		$this->assert_dup_booted();
		$this->login();
		$calls = array();
		$this->record_filter( $calls );
		$this->new_translation( $this->source() );
		$this->assertNotSame( array(), $calls, 'Control: the filter was applied.' );
		$this->assertCount( 1, $this->duplicated, 'Control: the action fires when a field survives.' );
		$this->duplicated = array();

		remove_all_filters( 'cfpll_duplicate_field' );
		add_filter( 'cfpll_duplicate_field', static fn() => '' );
		$post = $this->new_translation( $this->source() );

		$this->assert_empty_fields( $post );
		$this->assertSame( array(), $this->duplicated );
	}

	/**
	 * @spec COMPAT-03
	 * @group security
	 * @group pending
	 */
	public function test_source_text_of_an_unreadable_post_reaches_no_callback(): void {
		$this->boot_dup();
		$this->assert_dup_booted();
		$owner   = $this->login( 'author' );
		$private = $this->source(
			array(
				'post_status' => 'private',
				'post_author' => $owner,
				'post_title'  => 'Private title',
			)
		);
		$calls   = array();
		$this->record_filter( $calls );

		// Positive path: a user who can read it gets the copy and the filter runs.
		$this->login( 'editor' );
		$this->assertTrue( current_user_can( 'read_post', $private ) );
		$this->assertSame( 'Private title', $this->new_translation( $private )->post_title );
		$this->assertNotSame( array(), $calls, 'Control: the filter was applied for a reader.' );
		$calls = array();

		// Another author cannot read it.
		$this->login( 'author' );
		$this->assertFalse( current_user_can( 'read_post', $private ) );
		$post = $this->new_translation( $private );

		$this->assert_empty_fields( $post );
		$this->assertSame( array(), $calls );
	}

	/**
	 * Queries a callback runs that have a Companion frame (outside the tests) on their call stack.
	 *
	 * @param callable $run Callback.
	 * @return array{all: int, ours: string[]}
	 */
	private function attributed_queries( callable $run ): array {
		$all      = 0;
		$ours     = array();
		$recorder = static function ( $query ) use ( &$all, &$ours ) {
			++$all;
			$frames = (array) wp_debug_backtrace_summary( null, 0, false ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_wp_debug_backtrace_summary -- attributes each query to its caller.
			foreach ( $frames as $frame ) {
				$frame = (string) $frame;
				if ( str_starts_with( $frame, 'CompanionForPolylang\\' ) && ! str_starts_with( $frame, 'CompanionForPolylang\\Tests\\' ) ) {
					$ours[] = (string) $query . ' FROM ' . implode( ', ', array_map( 'strval', $frames ) );
					break;
				}
			}
			return $query;
		};
		add_filter( 'query', $recorder, PHP_INT_MAX );
		$run();
		remove_filter( 'query', $recorder, PHP_INT_MAX );
		return array(
			'all'  => $all,
			'ours' => $ours,
		);
	}

	/**
	 * @spec COMPAT-04
	 * @group performance
	 * @group pending
	 */
	public function test_filter_runs_three_times_and_adds_no_query(): void {
		$this->boot_dup();
		$this->assert_dup_booted();
		$this->login();
		$sources = array( $this->source(), $this->source(), $this->source() );

		$this->new_translation( $sources[0] ); // Warm-up: caches filled on the first run.
		$without = $this->attributed_queries( fn() => $this->new_translation( $sources[1] ) );

		$calls = array();
		$this->record_filter( $calls );
		$with = $this->attributed_queries( fn() => $this->new_translation( $sources[2] ) );

		$this->assertEqualsCanonicalizing( array( 'post_title', 'post_content', 'post_excerpt' ), array_column( $calls, 1 ), 'Applied exactly three times.' );
		$this->assertGreaterThan( 0, $with['all'], 'Control: the recorder sees the queries of the request.' );
		$this->assertCount( count( $without['ours'] ), $with['ours'], 'A callback adds no query from Companion code.' );
	}

	/**
	 * @spec COMPAT-04
	 * @group performance
	 * @group pending
	 */
	public function test_filter_is_never_applied_outside_new_translation_requests(): void {
		$this->boot_dup();
		$this->assert_dup_booted();
		$this->login();
		$calls = array();
		$this->record_filter( $calls );
		$existing = $this->source();

		// Control: a new-translation request applies it.
		$this->new_translation( $this->source() );
		$this->assertCount( 3, $calls, 'Control: applied on a new-translation request.' );
		$calls = array();

		// Admin request that is not a new-translation request.
		$GLOBALS['pagenow']   = 'post-new.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- simulates the request.
		$GLOBALS['post_type'] = 'post'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- simulates the request.
		foreach ( array( 'from_post', 'new_lang', '_wpnonce' ) as $key ) {
			unset( $_GET[ $key ], $_REQUEST[ $key ] );
		}
		$post            = get_default_post_to_edit( 'post', true );
		$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- simulates the request.
		apply_filters( 'use_block_editor_for_post', true, $post );
		$GLOBALS['pagenow'] = 'post.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- simulates the request.
		apply_filters( 'default_title', '', get_post( $existing ) );

		// Front-end request.
		$this->go_to( get_permalink( $existing ) );
		while ( have_posts() ) {
			the_post();
			apply_filters( 'the_content', get_the_content() );
			get_the_excerpt();
		}
		wp_reset_postdata();

		$this->assertSame( array(), $calls );
	}

	/**
	 * @spec COMPAT-05
	 * @group coexistence
	 * @group pending
	 */
	public function test_dup_off_leaves_earlier_values_and_never_applies_the_filter(): void {
		$plugin = $this->boot_dup( false );
		$this->assertNotContains( 'dup', $plugin->registry()->booted() );
		$this->login();
		$calls = array();
		$this->record_filter( $calls );
		$this->earlier_callbacks(
			array(
				'title'   => 'Early title',
				'content' => 'Early content',
				'excerpt' => 'Early excerpt',
			)
		);

		$off = $this->new_translation( $this->source() );

		$this->assertSame( 'Early title', $off->post_title );
		$this->assertSame( 'Early content', $off->post_content );
		$this->assertSame( 'Early excerpt', $off->post_excerpt );
		$this->assertSame( array(), $calls );

		// Control: with the module on, the filter exists and is applied.
		remove_all_filters( 'default_title' );
		remove_all_filters( 'default_content' );
		remove_all_filters( 'default_excerpt' );
		$this->boot_dup();
		$this->assert_dup_booted();
		$this->new_translation( $this->source() );
		$this->assertNotSame( array(), $calls, 'Control: applied with DUP on.' );
	}

	/**
	 * @spec COMPAT-05
	 * @group coexistence
	 * @group pending
	 */
	public function test_pro_active_leaves_earlier_values_and_never_applies_the_filter(): void {
		$plugin = new Plugin();
		$this->login();
		$calls = array();
		$this->record_filter( $calls );
		$this->earlier_callbacks(
			array(
				'title'   => 'Early title',
				'content' => 'Early content',
				'excerpt' => 'Early excerpt',
			)
		);

		$booted = $plugin->registry()->boot( array( 'dup' => true ), Dependency::PRO_ACTIVE, $plugin->adapter() );
		$this->assertNotContains( 'dup', $booted );
		$post = $this->new_translation( $this->source() );

		$this->assertSame( 'Early title', $post->post_title );
		$this->assertSame( 'Early content', $post->post_content );
		$this->assertSame( 'Early excerpt', $post->post_excerpt );
		$this->assertSame( array(), $calls );

		// Control: with Pro absent, the same request applies the filter.
		remove_all_filters( 'default_title' );
		remove_all_filters( 'default_content' );
		remove_all_filters( 'default_excerpt' );
		$this->boot_dup();
		$this->assert_dup_booted();
		$this->new_translation( $this->source() );
		$this->assertNotSame( array(), $calls, 'Control: applied without Pro.' );
	}
}
