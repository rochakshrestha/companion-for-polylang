<?php
/**
 * Tests the ACF module's `text_sync` setting under Polylang's live `post_meta` sync
 * (docs/specs/acf-sync-text.md, ACF-28 to ACF-31, ACF-33 and ACF-34).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Tests\Fixtures\AcfSite;
use WP_UnitTestCase;

/**
 * Polylang's `post_meta` sync is on. Each test makes S, copies it to a new fr translation T, links them,
 * gives T its own text with Polylang's meta sync paused (as a translator's edit before this spec would
 * have been overwritten), then writes on S through ACF's API and reads T's stored meta.
 * Every test needs Secure Custom Fields (`@group scf`).
 */
class AcfTextSyncTest extends WP_UnitTestCase {

	use AcfSite;

	/**
	 * Key of the extra field group of ACF-29, kept apart from the spec's group so the implemented ACF
	 * tests keep their fixtures.
	 *
	 * @var string
	 */
	private static string $notes_group = 'group_cfpll_acf_notes';

	/**
	 * A second attachment with an fr translation, for the media controls.
	 *
	 * @var array{A2: int, A2_fr: int}
	 */
	private array $a2 = array(
		'A2'    => 0,
		'A2_fr' => 0,
	);

	/**
	 * Languages with Polylang's live meta sync, an administrator, the field groups and the fixture objects.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_acf_site( array( 'post_meta' ) );
		$this->login();
		$this->register_field_group();
		$this->register_notes_group();
		$this->make_objects();

		$a2    = $this->make_attachment( 'en' );
		$a2_fr = $this->make_attachment( 'fr' );
		pll_save_post_translations(
			array(
				'en' => $a2,
				'fr' => $a2_fr,
			)
		);
		$this->a2 = array(
			'A2'    => $a2,
			'A2_fr' => $a2_fr,
		);
	}

	/**
	 * Restores Polylang.
	 */
	public function tear_down(): void {
		$this->tear_down_acf_site();
		parent::tear_down();
	}

	/**
	 * The `notes` repeater of ACF-29: `note_text` (text) and `note_img` (image, ID).
	 */
	private function register_notes_group(): void {
		if ( acf_is_local_field_group( self::$notes_group ) ) {
			return;
		}
		acf_add_local_field_group(
			array(
				'key'      => self::$notes_group,
				'title'    => 'CFPLL ACF notes fixture',
				'fields'   => array(
					array(
						'key'        => 'field_notes',
						'name'       => 'notes',
						'label'      => 'notes',
						'type'       => 'repeater',
						'sub_fields' => array(
							array(
								'key'   => 'field_note_text',
								'name'  => 'note_text',
								'label' => 'note_text',
								'type'  => 'text',
							),
							array(
								'key'           => 'field_note_img',
								'name'          => 'note_img',
								'label'         => 'note_img',
								'type'          => 'image',
								'return_format' => 'id',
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
		$this->assertSame( 'text', acf_get_field( 'field_note_text' )['type'] ?? null, 'Fixture: the notes group did not register.' );
	}

	/**
	 * Boots the module with a `text_sync` value.
	 *
	 * @param string $text_sync `'keep'` or `'polylang'`.
	 * @param bool   $enabled   Module switch.
	 */
	private function boot_with( string $text_sync, bool $enabled = true ): void {
		$this->boot_acf( $enabled, array(), array( 'acf' => array( 'text_sync' => $text_sync ) ) );
	}

	/**
	 * S and its fr translation T, linked, T made by Polylang's copy, then T's text translated:
	 * `subtitle` `Bonjour` and `blocks_1_quote_text` `Salut`.
	 *
	 * @param array<string, mixed> $extra More meta written on T with the sync paused.
	 * @param callable|null        $before Run on S before the copy.
	 * @return array{0: int, 1: int}
	 */
	private function pair( array $extra = array(), ?callable $before = null ): array {
		$s = $this->make_source();
		if ( null !== $before ) {
			$before( $s );
		}
		$t = $this->copy_to_new( $s );
		$this->link(
			array(
				'en' => $s,
				'fr' => $t,
			)
		);
		$this->translate(
			$t,
			array_merge(
				array(
					'subtitle'            => 'Bonjour',
					'blocks_1_quote_text' => 'Salut',
				),
				$extra
			)
		);
		$this->assertSame( 'Hello', $this->stored( $s, 'subtitle' ), 'Fixture: translating T did not touch S.' );
		return array( $s, $t );
	}

	/**
	 * Writes meta on a post with Polylang's meta sync paused, as a translator's own text.
	 *
	 * @param int                  $post   Post.
	 * @param array<string, mixed> $values Meta key => value.
	 */
	private function translate( int $post, array $values ): void {
		$metas = PLL()->sync->post_metas;
		$metas->remove_all_meta_actions();
		foreach ( $values as $key => $value ) {
			update_post_meta( $post, $key, $value );
		}
		$metas->add_all_meta_actions();
		wp_cache_delete( $post, 'post_meta' );
	}

	/**
	 * Saves a post as the editor does after its fields: `pll_save_post` then runs Polylang's `copy()` in
	 * sync mode for every listed key, which overwrites a translation's differing value. A live meta
	 * update alone only changes a translation whose value equals the mapped previous one.
	 *
	 * @param int $post Post.
	 */
	private function save( int $post ): void {
		wp_update_post(
			array(
				'ID'         => $post,
				'post_title' => 'Saved ' . $post,
			)
		);
	}

	/**
	 * The fixture's `blocks` rows of S, in the given order, with `quote_text` set.
	 *
	 * @param string $quote_text Text of the quote row.
	 * @param bool   $swapped    Quote row first.
	 * @return array<int, array<string, mixed>>
	 */
	private function blocks_rows( string $quote_text, bool $swapped = false ): array {
		$ids   = $this->ids;
		$media = array(
			'acf_fc_layout'    => 'media',
			'field_media_img'  => $ids['A'],
			'field_media_more' => array( array( 'field_more_post' => $ids['R'] ) ),
		);
		$quote = array(
			'acf_fc_layout'         => 'quote',
			'field_quote_text'      => $quote_text,
			'field_quote_media_img' => (string) $ids['A'],
		);
		return $swapped ? array( $quote, $media ) : array( $media, $quote );
	}

	/**
	 * A text change on S, a rewrite of the flexible content, a save of S, and a text change on T in the
	 * other direction: T's text and S's text stay their own, with their references. A media change still
	 * syncs.
	 *
	 * @spec ACF-28
	 * @group pending
	 * @group scf
	 */
	public function test_live_sync_keeps_the_translation_text_in_both_directions(): void {
		$this->boot_with( 'keep' );
		$this->assert_acf_booted();
		list( $s, $t ) = $this->pair();

		update_field( 'field_subtitle', 'Hello!', $s );
		$this->assertSame( 'Hello!', $this->stored( $s, 'subtitle' ), 'Fixture: S has the new text.' );
		$this->assertSame( 'Bonjour', $this->stored( $t, 'subtitle' ), 'A text change on S leaves T\'s text.' );

		update_field( 'field_blocks', $this->blocks_rows( 'Hi!' ), $s );
		$this->assertSame( 'Hi!', $this->stored( $s, 'blocks_1_quote_text' ), 'Fixture: S has the new quote.' );
		$this->assertSame( 'Salut', $this->stored( $t, 'blocks_1_quote_text' ), 'A text change inside flexible content leaves T\'s text.' );

		$this->save( $s );
		$this->assertSame( 'Bonjour', $this->stored( $t, 'subtitle' ), 'Saving S (pll_save_post) leaves T\'s text.' );
		$this->assertSame( 'Salut', $this->stored( $t, 'blocks_1_quote_text' ), 'Saving S leaves T\'s quote.' );
		$this->assertSame( array( 'field_subtitle' ), $this->rows( $t, '_subtitle' ), 'T keeps the reference of subtitle.' );
		$this->assertSame( array( 'field_quote_text' ), $this->rows( $t, '_blocks_1_quote_text' ), 'T keeps the reference of quote_text.' );

		update_field( 'field_subtitle', 'Coucou', $t );
		$this->save( $t );
		$this->assertSame( 'Coucou', $this->stored( $t, 'subtitle' ), 'Fixture: T has its new text.' );
		$this->assertSame( 'Hello!', $this->stored( $s, 'subtitle' ), 'A text change on T leaves S\'s text.' );

		update_field( 'field_hero', $this->a2['A2'], $s );
		$this->assertSame( (string) $this->a2['A2_fr'], $this->stored( $t, 'hero' ), 'Control: a media change still syncs, mapped.' );
	}

	/**
	 * A new repeater row on S brings its text to T, which had none at that position, with the row's
	 * image mapped and both references. A copy to a new translation copies every text field.
	 *
	 * @spec ACF-29
	 * @group pending
	 * @group scf
	 */
	public function test_text_reaches_a_translation_that_has_none(): void {
		$this->boot_with( 'keep' );
		$this->assert_acf_booted();
		$ids           = $this->ids;
		list( $s, $t ) = $this->pair(
			array( 'notes_0_note_text' => 'Note fr' ),
			static function ( int $s ) use ( $ids ): void {
				update_field(
					'field_notes',
					array(
						array(
							'field_note_text' => 'Note',
							'field_note_img'  => $ids['A'],
						),
					),
					$s
				);
			}
		);
		$this->assertSame( '1', $this->stored( $t, 'notes' ), 'Fixture: T has the notes row from the copy.' );

		add_row(
			'field_notes',
			array(
				'field_note_text' => 'New',
				'field_note_img'  => $ids['A'],
			),
			$s
		);

		$this->assertSame( '2', $this->stored( $t, 'notes' ), 'The appended row reaches T.' );
		$this->assertSame( 'New', $this->stored( $t, 'notes_1_note_text' ), 'The new row\'s text reaches T, which had none.' );
		$this->assertSame( (string) $ids['A_fr'], $this->stored( $t, 'notes_1_note_img' ), 'The new row\'s image is mapped.' );
		$this->assertSame( array( 'field_note_text' ), $this->rows( $t, '_notes_1_note_text' ) );
		$this->assertSame( array( 'field_note_img' ), $this->rows( $t, '_notes_1_note_img' ) );
		$this->assertSame( 'Note fr', $this->stored( $t, 'notes_0_note_text' ), 'The existing row keeps T\'s text.' );

		$t_ne = $this->copy_to_new( $s, 'ne' );
		$this->assertSame( 'Hello', $this->stored( $t_ne, 'subtitle' ), 'A copy to a new translation copies text.' );
		$this->assertSame( 'New', $this->stored( $t_ne, 'notes_1_note_text' ), 'A copy copies text at any depth.' );

		update_field( 'field_subtitle', 'Hello!', $s );
		$this->save( $s );
		$this->assertSame( 'Bonjour', $this->stored( $t, 'subtitle' ), 'Control: text_sync keep is active (ACF-28).' );
		$this->assertSame( 'Note fr', $this->stored( $t, 'notes_0_note_text' ), 'Control: saving S keeps the existing row\'s text.' );
	}

	/**
	 * A field with text: appended rows sync; an in-place image change and a middle deletion do not reach
	 * T, whose rows are its own. A field without text (`rows`) still syncs in place.
	 *
	 * @spec ACF-30
	 * @group pending
	 * @group scf
	 */
	public function test_existing_rows_of_a_field_with_text_stay_the_translation_s_own(): void {
		$this->boot_with( 'keep' );
		$this->assert_acf_booted();
		$ids           = $this->ids;
		list( $s, $t ) = $this->pair();

		add_row(
			'field_blocks',
			array(
				'acf_fc_layout'    => 'media',
				'field_media_img'  => $ids['A'],
				'field_media_more' => array( array( 'field_more_post' => $ids['R'] ) ),
			),
			$s
		);
		$this->assertSame( array( 'media', 'quote', 'media' ), $this->stored( $t, 'blocks' ), 'An appended row reaches T\'s layout list.' );
		$this->assertSame( (string) $ids['R_fr'], $this->stored( $t, 'blocks_2_media_more_0_more_post' ), 'The appended row\'s keys reach T, mapped.' );
		$this->assertSame( 'Salut', $this->stored( $t, 'blocks_1_quote_text' ), 'T keeps its quote.' );

		update_sub_field( array( 'field_blocks', 1, 'field_media_img' ), $this->a2['A2'], $s );
		$this->assertSame( (string) $this->a2['A2'], $this->stored( $s, 'blocks_0_media_img' ), 'Fixture: S has the new image.' );
		$this->assertSame( (string) $ids['A_fr'], $this->stored( $t, 'blocks_0_media_img' ), 'An in-place change inside a field with text does not reach T.' );

		delete_row( 'field_blocks', 2, $s );
		$this->assertSame( array( 'media', 'media' ), $this->stored( $s, 'blocks' ), 'Fixture: S lost its quote row.' );
		$this->assertSame( array( 'media', 'quote', 'media' ), $this->stored( $t, 'blocks' ), 'A middle deletion does not reach T.' );
		$this->assertSame( 'Salut', $this->stored( $t, 'blocks_1_quote_text' ), 'T keeps its quote row.' );

		update_field( 'field_rows', array( array( 'field_row_img' => $this->a2['A2'] ) ), $s );
		$this->assertSame( (string) $this->a2['A2_fr'], $this->stored( $t, 'rows_0_row_img' ), 'A field without text still syncs in place.' );
	}

	/**
	 * Swapping the rows of a field with text on S leaves T's rows in their order, so each text stays in
	 * the row it was translated in.
	 *
	 * @spec ACF-30
	 * @group pending
	 * @group scf
	 */
	public function test_a_reorder_of_a_field_with_text_does_not_reach_the_translation(): void {
		$this->boot_with( 'keep' );
		$this->assert_acf_booted();
		$ids           = $this->ids;
		list( $s, $t ) = $this->pair();

		update_field( 'field_blocks', $this->blocks_rows( 'Hi', true ), $s );

		$this->assertSame( array( 'quote', 'media' ), $this->stored( $s, 'blocks' ), 'Fixture: S\'s rows are swapped.' );
		$this->assertSame( array( 'media', 'quote' ), $this->stored( $t, 'blocks' ), 'T\'s rows keep their order.' );
		$this->assertSame( (string) $ids['A_fr'], $this->stored( $t, 'blocks_0_media_img' ) );
		$this->assertSame( (string) $ids['R_fr'], $this->stored( $t, 'blocks_0_media_more_0_more_post' ) );
		$this->assertSame( 'Salut', $this->stored( $t, 'blocks_1_quote_text' ), 'T\'s text stays in its row.' );
		$this->assertSame( array( 'field_quote_text' ), $this->rows( $t, '_blocks_1_quote_text' ) );
	}

	/**
	 * Deleting a text field on S leaves T's text and reference; deleting a media field deletes both.
	 *
	 * @spec ACF-31
	 * @group pending
	 * @group scf
	 */
	public function test_a_deleted_text_value_is_not_deleted_on_the_translation(): void {
		$this->boot_with( 'keep' );
		$this->assert_acf_booted();
		list( $s, $t ) = $this->pair();

		delete_field( 'field_subtitle', $s );
		$this->assertSame( array(), $this->rows( $s, 'subtitle' ), 'Fixture: S lost subtitle.' );
		$this->assertSame( 'Bonjour', $this->stored( $t, 'subtitle' ), 'T keeps its text.' );
		$this->assertSame( array( 'field_subtitle' ), $this->rows( $t, '_subtitle' ), 'T keeps the reference.' );

		delete_field( 'field_hero', $s );
		$this->assertSame( array(), $this->rows( $t, 'hero' ), 'Control: a deleted media value is deleted on T.' );
		$this->assertSame( array(), $this->rows( $t, '_hero' ), 'Control: with its reference.' );
	}

	/**
	 * With `text_sync` `'polylang'`, text syncs as Polylang decides. Control in the same test: a second
	 * boot with `'keep'` keeps the text of another pair.
	 *
	 * @spec ACF-33
	 * @group coexistence
	 * @group pending
	 * @group scf
	 */
	public function test_text_sync_polylang_syncs_text_as_before(): void {
		$this->boot_with( 'polylang' );
		$this->assert_acf_booted();
		list( $s, $t ) = $this->pair();

		update_field( 'field_subtitle', 'Hello!', $s );
		$this->save( $s );
		$this->assertSame( 'Hello!', $this->stored( $t, 'subtitle' ), 'With polylang, saving S gives T S\'s text.' );
		$this->assertSame( array( 'field_subtitle' ), $this->rows( $t, '_subtitle' ) );
		update_field( 'field_blocks', $this->blocks_rows( 'Hi', true ), $s );
		$this->assertSame( array( 'quote', 'media' ), $this->stored( $t, 'blocks' ), 'With polylang, a reorder reaches T.' );

		$this->boot_with( 'keep' );
		list( $s2, $t2 ) = $this->pair();
		update_field( 'field_subtitle', 'Hello!', $s2 );
		$this->save( $s2 );
		$this->assertSame( 'Bonjour', $this->stored( $t2, 'subtitle' ), 'Control: with keep, T keeps its text.' );
	}

	/**
	 * With the module off, `'keep'` stored changes nothing. Control: with it on, T keeps its text.
	 *
	 * @spec ACF-33
	 * @group coexistence
	 * @group pending
	 * @group scf
	 */
	public function test_module_off_ignores_text_sync(): void {
		$this->boot_with( 'keep', false );
		$this->assert_acf_registered_not_booted();
		list( $s, $t ) = $this->pair();

		update_field( 'field_subtitle', 'Hello!', $s );
		$this->save( $s );
		$this->assertSame( 'Hello!', $this->stored( $t, 'subtitle' ), 'With the module off, saving S gives T S\'s text.' );

		$this->boot_with( 'keep' );
		$this->assert_acf_booted();
		list( $s2, $t2 ) = $this->pair();
		update_field( 'field_subtitle', 'Hello!', $s2 );
		$this->save( $s2 );
		$this->assertSame( 'Bonjour', $this->stored( $t2, 'subtitle' ), 'Control: with the module on, T keeps its text.' );
	}

	/**
	 * A public meta that is not an ACF field still syncs under `'keep'`, next to a kept ACF text.
	 *
	 * @spec ACF-33
	 * @group coexistence
	 * @group pending
	 * @group scf
	 */
	public function test_non_acf_meta_still_syncs_with_keep(): void {
		$this->boot_with( 'keep' );
		$this->assert_acf_booted();
		list( $s, $t ) = $this->pair();

		update_post_meta( $s, 'price', '25' );
		update_field( 'field_subtitle', 'Hello!', $s );
		$this->save( $s );

		$this->assertSame( '25', $this->stored( $t, 'price' ), 'A non-ACF public meta still syncs.' );
		$this->assertSame( 'Bonjour', $this->stored( $t, 'subtitle' ), 'Control: the ACF text is kept.' );
	}

	/**
	 * With `'keep'`, a front-end request and an admin request that writes no meta run no query from the
	 * module, and a save of S costs the module as many queries with 20 rows as with 1.
	 *
	 * @spec ACF-34
	 * @group performance
	 * @group pending
	 * @group scf
	 */
	public function test_keep_costs_nothing_when_idle_and_does_not_grow_with_rows(): void {
		$this->boot_acf( true, self::others_off(), array( 'acf' => array( 'text_sync' => 'keep' ) ) );
		$this->assert_acf_booted();
		list( $small_s, $small_t ) = $this->pair();
		list( $large_s, $large_t ) = $this->pair(
			array(),
			function ( int $s ): void {
				update_field( 'field_rows', array_fill( 0, 20, array( 'field_row_img' => $this->ids['A'] ) ), $s );
			}
		);

		$front = $this->attributed_queries(
			function () use ( $small_s ) {
				$this->go_to( (string) get_permalink( $small_s ) );
				while ( have_posts() ) {
					the_post();
					get_field( 'subtitle', $small_s );
					get_field( 'blocks', $small_s );
				}
				wp_reset_postdata();
			}
		);
		$admin = $this->attributed_queries(
			static function () use ( $small_s ) {
				set_current_screen( 'edit-post' );
				get_field( 'subtitle', $small_s );
				get_the_title( $small_s );
			}
		);
		$this->assertNotSame( array(), $front, 'Control: the query recorder sees the front-end request.' );
		$this->assertSame( array(), $this->from_companion( $front ), 'Front-end request: queries from Companion.' );
		$this->assertSame( array(), $this->from_companion( $admin ), 'Admin request: queries from Companion.' );

		$save           = static function ( int $s ): callable {
			return static function () use ( $s ): void {
				update_post_meta( $s, 'subtitle', 'Hello!' );
				wp_update_post(
					array(
						'ID'         => $s,
						'post_title' => 'S saved',
					)
				);
			};
		};
		list( $warm_s ) = $this->pair();
		$save( $warm_s )(); // Warms the caches a first save fills.
		$small = $this->attributed_queries( $save( $small_s ) );
		$large = $this->attributed_queries( $save( $large_s ) );

		$this->assertNotSame( array(), $large, 'Control: the query recorder sees the sync\'s own queries.' );
		$this->assertSame( 'Bonjour', $this->stored( $small_t, 'subtitle' ), 'Control: keep is active on the small pair.' );
		$this->assertSame( 'Bonjour', $this->stored( $large_t, 'subtitle' ), 'Control: keep is active on the large pair.' );
		$this->assertCount( count( $this->from_companion( $small ) ), $this->from_companion( $large ), 'Module queries of a save with 20 rows vs 1 row.' );
	}

	/**
	 * Whether Companion code outside the tests is on the current call stack, and the stack.
	 *
	 * @return array{0: bool, 1: string}
	 */
	private static function companion_on_stack(): array {
		$frames = array_map( 'strval', (array) wp_debug_backtrace_summary( null, 0, false ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_wp_debug_backtrace_summary -- attributes each query to its caller.
		$ours   = false;
		foreach ( $frames as $frame ) {
			if ( str_starts_with( $frame, 'CompanionForPolylang\\' ) && ! str_starts_with( $frame, 'CompanionForPolylang\\Tests\\' ) ) {
				$ours = true;
			}
		}
		return array( $ours, implode( ', ', $frames ) );
	}

	/**
	 * Queries a callback runs, each with its call stack and whether Companion code is on it.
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
	 * Queries issued from Companion code, each with its stack, numbers replaced by N.
	 *
	 * @param array<int, array{sql: string, stack: string, ours: bool}> $queries Recorded queries.
	 * @return string[]
	 */
	private function from_companion( array $queries ): array {
		$out = array();
		foreach ( $queries as $q ) {
			if ( $q['ours'] ) {
				$out[] = (string) preg_replace( '/\d+/', 'N', $q['sql'] ) . ' FROM ' . $q['stack'];
			}
		}
		return $out;
	}
}
