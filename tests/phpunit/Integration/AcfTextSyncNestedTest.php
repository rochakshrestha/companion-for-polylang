<?php
/**
 * Tests that `text_sync` `'keep'` finds a key's field from its own path, not the post's current
 * top-level fields (docs/specs/acf-sync-text-nested.md, ACF-35 to ACF-37).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Tests\Fixtures\AcfSite;
use WP_UnitTestCase;

/**
 * Polylang's `post_meta` sync is on. As in AcfTextSyncTest, each test makes S, copies it to a new fr
 * translation T, links them, gives T its own text with Polylang's meta sync paused, then writes on one
 * post through ACF's API by field key, saves it (`pll_save_post` runs Polylang's `copy()` in sync mode)
 * and reads the other post's stored meta. Every test needs Secure Custom Fields (`@group scf`).
 *
 * The spec's extra fields sit in their own local field groups, so the fixtures of the implemented ACF
 * tests stay as they are: `nest` (active, on `post`), `G_off` (inactive, on `post`) and `G_cat`
 * (active, on posts in category C).
 */
class AcfTextSyncNestedTest extends WP_UnitTestCase {

	use AcfSite;

	/**
	 * Key of the group that holds `nest`.
	 *
	 * @var string
	 */
	private static string $nest_group = 'group_cfpll_acf_nest';

	/**
	 * Key of the inactive group `G_off`.
	 *
	 * @var string
	 */
	private static string $off_group = 'group_cfpll_acf_off';

	/**
	 * Key of the group `G_cat`, on posts in category C.
	 *
	 * @var string
	 */
	private static string $cat_group = 'group_cfpll_acf_cat';

	/**
	 * A second attachment with an fr translation.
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
		$this->make_objects();
		$this->register_extra_groups();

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
	 * A location on posts.
	 *
	 * @return array<int, array<int, array<string, string>>>
	 */
	private static function on_posts(): array {
		return array(
			array(
				array(
					'param'    => 'post_type',
					'operator' => '==',
					'value'    => 'post',
				),
			),
		);
	}

	/**
	 * A repeater of an image (ID) and a text sub-field.
	 *
	 * @param string $key   Field key and name, without `field_`.
	 * @param string $img   Image sub-field name.
	 * @param string $label Text sub-field name.
	 * @return array<string, mixed>
	 */
	private static function repeater( string $key, string $img, string $label ): array {
		return array(
			'key'        => 'field_' . $key,
			'name'       => $key,
			'label'      => $key,
			'type'       => 'repeater',
			'sub_fields' => array(
				array(
					'key'           => 'field_' . $img,
					'name'          => $img,
					'label'         => $img,
					'type'          => 'image',
					'return_format' => 'id',
				),
				array(
					'key'   => 'field_' . $label,
					'name'  => $label,
					'label' => $label,
					'type'  => 'text',
				),
			),
		);
	}

	/**
	 * The spec's extra groups: `nest` > `items` > { `item_img`, `item_label` }; `G_off` (inactive) with
	 * `old_text` and `old_rows` > { `old_img`, `old_label` }; `G_cat` (on category C) with `cat_text`.
	 * Registered once per process; the location of `G_cat` names C's slug, which every test's C shares.
	 */
	private function register_extra_groups(): void {
		if ( ! acf_is_local_field_group( self::$nest_group ) ) {
			$items = self::repeater( 'items', 'item_img', 'item_label' );
			acf_add_local_field_group(
				array(
					'key'      => self::$nest_group,
					'title'    => 'CFPLL ACF nest fixture',
					'fields'   => array(
						array(
							'key'        => 'field_nest',
							'name'       => 'nest',
							'label'      => 'nest',
							'type'       => 'group',
							'sub_fields' => array( $items ),
						),
					),
					'location' => self::on_posts(),
				)
			);
		}
		if ( ! acf_is_local_field_group( self::$off_group ) ) {
			acf_add_local_field_group(
				array(
					'key'      => self::$off_group,
					'title'    => 'CFPLL ACF inactive fixture',
					'active'   => false,
					'fields'   => array(
						array(
							'key'   => 'field_old_text',
							'name'  => 'old_text',
							'label' => 'old_text',
							'type'  => 'text',
						),
						self::repeater( 'old_rows', 'old_img', 'old_label' ),
					),
					'location' => self::on_posts(),
				)
			);
		}
		if ( ! acf_is_local_field_group( self::$cat_group ) ) {
			$c = get_term( $this->ids['C'], 'category' );
			$this->assertInstanceOf( \WP_Term::class, $c, 'Fixture: no category C.' );
			acf_add_local_field_group(
				array(
					'key'      => self::$cat_group,
					'title'    => 'CFPLL ACF category fixture',
					'fields'   => array(
						array(
							'key'   => 'field_cat_text',
							'name'  => 'cat_text',
							'label' => 'cat_text',
							'type'  => 'text',
						),
					),
					'location' => array(
						array(
							array(
								'param'    => 'post_category',
								'operator' => '==',
								'value'    => 'category:' . $c->slug,
							),
						),
					),
				)
			);
		}
		$this->assertSame( 'text', acf_get_field( 'field_item_label' )['type'] ?? null, 'Fixture: the nest group did not register.' );
		$this->assertSame( 'text', acf_get_field( 'field_old_label' )['type'] ?? null, 'Fixture: ACF finds the fields of the inactive group.' );
	}

	/**
	 * Boots the module with a `text_sync` value.
	 *
	 * @param string $text_sync `'keep'` or `'polylang'`.
	 */
	private function boot_with( string $text_sync ): void {
		$this->boot_acf( true, array(), array( 'acf' => array( 'text_sync' => $text_sync ) ) );
	}

	/**
	 * Two rows of image and label, by sub-field key.
	 *
	 * @param string                         $img   Image sub-field key.
	 * @param string                         $label Text sub-field key.
	 * @param array<int, array{int, string}> $rows  Image ID and label of each row.
	 * @return array<int, array<string, mixed>>
	 */
	private static function rows_of( string $img, string $label, array $rows ): array {
		return array_map(
			static function ( array $row ) use ( $img, $label ): array {
				return array(
					$img   => $row[0],
					$label => $row[1],
				);
			},
			$rows
		);
	}

	/**
	 * Writes `nest`'s rows on a post.
	 *
	 * @param int                            $post Post.
	 * @param array<int, array{int, string}> $rows Image ID and label of each row.
	 */
	private static function set_nest( int $post, array $rows ): void {
		update_field( 'field_nest', array( 'field_items' => self::rows_of( 'field_item_img', 'field_item_label', $rows ) ), $post );
	}

	/**
	 * S (en, in C) and its fr translation T (in C_fr), linked, T made by Polylang's copy, with the spec's
	 * values, then T's text translated with the sync paused.
	 *
	 * @param array<string, mixed> $s_meta More meta on S before the copy.
	 * @param array<string, mixed> $t_meta More meta written on T with the sync paused.
	 * @return array{0: int, 1: int}
	 */
	private function pair( array $s_meta = array(), array $t_meta = array() ): array {
		$ids = $this->ids;
		$a2  = $this->a2['A2'];
		$s   = $this->make_source();
		wp_set_post_categories( $s, array( $ids['C'] ) );
		self::set_nest( $s, array( array( $ids['A'], 'Hats' ), array( $a2, 'Scarves' ) ) );
		update_field( 'field_old_text', 'Hello', $s );
		update_field( 'field_old_rows', self::rows_of( 'field_old_img', 'field_old_label', array( array( $ids['A'], 'Hats' ), array( $a2, 'Scarves' ) ) ), $s );
		update_field( 'field_cat_text', 'Hello', $s );
		foreach ( $s_meta as $key => $value ) {
			update_post_meta( $s, $key, $value );
		}
		$this->assertSame( 'field_item_label', get_post_meta( $s, '_nest_items_1_item_label', true ), 'Fixture: ACF stored nest with references.' );
		$this->assertSame( 'field_old_label', get_post_meta( $s, '_old_rows_1_old_label', true ), 'Fixture: ACF stored the inactive group by field key.' );
		$this->assertSame( 'field_cat_text', get_post_meta( $s, '_cat_text', true ), 'Fixture: ACF stored cat_text by field key.' );

		$t = $this->copy_to_new( $s, 'fr', array( 'post_category' => array( $ids['C_fr'] ) ) );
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
					'nest_items_0_item_label' => 'Chapeaux',
					'nest_items_1_item_label' => 'Echarpes',
					'old_text'                => 'Bonjour',
					'old_rows_0_old_label'    => 'Chapeaux',
					'old_rows_1_old_label'    => 'Echarpes',
					'cat_text'                => 'Bonjour',
				),
				$t_meta
			)
		);
		$this->assertSame( '2', $this->stored( $t, 'nest_items' ), 'Fixture: T has the nest rows from the copy.' );
		$this->assertSame( (string) $ids['A_fr'], $this->stored( $t, 'nest_items_0_item_img' ), 'Fixture: the copy mapped the nest image.' );
		$this->assertSame( 'Hats', $this->stored( $s, 'nest_items_0_item_label' ), 'Fixture: translating T did not touch S.' );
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
	 * Saves a post as the editor does after its fields: `pll_save_post` runs Polylang's `copy()` in sync
	 * mode for every listed key.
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
	 * Asserts T's `nest` row at a position: image and label.
	 *
	 * @param int    $t     T.
	 * @param int    $i     Row index.
	 * @param int    $img   Expected image ID.
	 * @param string $label Expected label.
	 * @param string $when  Step, for the message.
	 */
	private function assert_nest_row( int $t, int $i, int $img, string $label, string $when ): void {
		$this->assertSame( (string) $img, $this->stored( $t, "nest_items_{$i}_item_img" ), "{$when}: T's image of row {$i}." );
		$this->assertSame( $label, $this->stored( $t, "nest_items_{$i}_item_label" ), "{$when}: T's label of row {$i}." );
	}

	/**
	 * A repeater with text inside a group: a swap and a deletion on S do not reach T, whose rows are its
	 * own; an appended row does, with its references. Control with `'polylang'`: the swap reorders T.
	 *
	 * @spec ACF-35
	 * @group pending
	 * @group scf
	 */
	public function test_rows_of_a_repeater_inside_a_group_stay_the_translation_s_own(): void {
		$ids = $this->ids;
		$a2  = $this->a2;

		// Control first: a later boot does not unhook an earlier one (as in ACF-33's test).
		$this->boot_with( 'polylang' );
		$this->assert_acf_booted();
		list( $s2, $t2 ) = $this->pair();
		self::set_nest( $s2, array( array( $a2['A2'], 'Scarves' ), array( $ids['A'], 'Hats' ) ) );
		$this->save( $s2 );
		$this->assertSame( (string) $a2['A2_fr'], $this->stored( $t2, 'nest_items_0_item_img' ), 'Control: with polylang, the swap reorders T.' );

		$this->boot_with( 'keep' );
		list( $s, $t ) = $this->pair();

		self::set_nest( $s, array( array( $a2['A2'], 'Scarves' ), array( $ids['A'], 'Hats' ) ) );
		$this->save( $s );
		$this->assertSame( (string) $a2['A2'], $this->stored( $s, 'nest_items_0_item_img' ), 'Fixture: S\'s rows are swapped.' );
		$this->assertSame( '2', $this->stored( $t, 'nest_items' ), 'Swap: T\'s row count.' );
		$this->assert_nest_row( $t, 0, $ids['A_fr'], 'Chapeaux', 'Swap' );
		$this->assert_nest_row( $t, 1, $a2['A2_fr'], 'Echarpes', 'Swap' );

		self::set_nest( $s, array( array( $a2['A2'], 'Scarves' ), array( $ids['A'], 'Hats' ), array( $ids['A'], 'Gloves' ) ) );
		$this->save( $s );
		$this->assertSame( '3', $this->stored( $t, 'nest_items' ), 'Append: the row count grows on T.' );
		$this->assert_nest_row( $t, 2, $ids['A_fr'], 'Gloves', 'Append' );
		$this->assertSame( array( 'field_item_img' ), $this->rows( $t, '_nest_items_2_item_img' ), 'Append: the new image\'s reference.' );
		$this->assertSame( array( 'field_item_label' ), $this->rows( $t, '_nest_items_2_item_label' ), 'Append: the new label\'s reference.' );
		$this->assert_nest_row( $t, 0, $ids['A_fr'], 'Chapeaux', 'Append' );
		$this->assert_nest_row( $t, 1, $a2['A2_fr'], 'Echarpes', 'Append' );

		self::set_nest( $s, array( array( $a2['A2'], 'Scarves' ) ) );
		$this->save( $s );
		$this->assertSame( '1', $this->stored( $s, 'nest_items' ), 'Fixture: S has one row.' );
		$this->assertSame( '3', $this->stored( $t, 'nest_items' ), 'Deletion: T keeps its three rows.' );
		$this->assert_nest_row( $t, 1, $a2['A2_fr'], 'Echarpes', 'Deletion' );
		$this->assert_nest_row( $t, 2, $ids['A_fr'], 'Gloves', 'Deletion' );
	}

	/**
	 * Fields of an inactive group: a text change and a row swap on S leave T's text and rows. Control
	 * with `'polylang'`: the text change reaches T.
	 *
	 * @spec ACF-36
	 * @group pending
	 * @group scf
	 */
	public function test_text_of_an_inactive_field_group_is_kept(): void {
		$ids = $this->ids;
		$a2  = $this->a2;

		// Control first: a later boot does not unhook an earlier one (as in ACF-33's test).
		$this->boot_with( 'polylang' );
		$this->assert_acf_booted();
		list( $s2, $t2 ) = $this->pair();
		update_field( 'field_old_text', 'Hello!', $s2 );
		$this->save( $s2 );
		$this->assertSame( 'Hello!', $this->stored( $t2, 'old_text' ), 'Control: with polylang, the text change reaches T.' );

		$this->boot_with( 'keep' );
		list( $s, $t ) = $this->pair();
		$groups        = wp_list_pluck( acf_get_field_groups( array( 'post_id' => $s ) ), 'key' );
		$this->assertNotContains( self::$off_group, $groups, 'Fixture: the inactive group does not apply to S.' );

		update_field( 'field_old_text', 'Hello!', $s );
		update_field( 'field_old_rows', self::rows_of( 'field_old_img', 'field_old_label', array( array( $a2['A2'], 'Scarves' ), array( $ids['A'], 'Hats' ) ) ), $s );
		$this->save( $s );

		$this->assertSame( 'Hello!', $this->stored( $s, 'old_text' ), 'Fixture: S has the new text.' );
		$this->assertSame( 'Bonjour', $this->stored( $t, 'old_text' ), 'T keeps its text.' );
		$this->assertSame( (string) $ids['A_fr'], $this->stored( $t, 'old_rows_0_old_img' ), 'T keeps its row 0 image.' );
		$this->assertSame( 'Chapeaux', $this->stored( $t, 'old_rows_0_old_label' ), 'T keeps its row 0 label.' );
		$this->assertSame( array( 'field_old_text' ), $this->rows( $t, '_old_text' ), 'T keeps the reference of old_text.' );
		$this->assertSame( array( 'field_old_img' ), $this->rows( $t, '_old_rows_0_old_img' ), 'T keeps the reference of old_img.' );
		$this->assertSame( array( 'field_old_label' ), $this->rows( $t, '_old_rows_0_old_label' ), 'T keeps the reference of old_label.' );
	}

	/**
	 * A group whose location rule does not match the post that is written (T, in C_fr): a write on T
	 * leaves S's text.
	 *
	 * @spec ACF-36
	 * @group pending
	 * @group scf
	 */
	public function test_text_of_a_group_whose_location_does_not_match_is_kept(): void {
		$this->boot_with( 'keep' );
		$this->assert_acf_booted();
		list( $s, $t ) = $this->pair();
		$this->assertContains( self::$cat_group, wp_list_pluck( acf_get_field_groups( array( 'post_id' => $s ) ), 'key' ), 'Fixture: G_cat applies to S, in C.' );
		$this->assertNotContains( self::$cat_group, wp_list_pluck( acf_get_field_groups( array( 'post_id' => $t ) ), 'key' ), 'Fixture: G_cat does not apply to T, in C_fr.' );

		update_field( 'field_cat_text', 'Coucou', $t );
		$this->save( $t );
		$this->assertSame( 'Coucou', $this->stored( $t, 'cat_text' ), 'Fixture: T has its new text.' );
		$this->assertSame( 'Hello', $this->stored( $s, 'cat_text' ), 'A write on T leaves S\'s text.' );
	}

	/**
	 * A group whose location rule no longer matches the source: once S has left C, a write on S leaves
	 * T's text.
	 *
	 * @spec ACF-36
	 * @group pending
	 * @group scf
	 */
	public function test_text_of_a_group_whose_location_no_longer_matches_the_source_is_kept(): void {
		$this->boot_with( 'keep' );
		$this->assert_acf_booted();
		list( $s, $t ) = $this->pair();

		wp_set_post_categories( $s, array( (int) get_option( 'default_category' ) ) );
		$this->assertNotContains( self::$cat_group, wp_list_pluck( acf_get_field_groups( array( 'post_id' => $s ) ), 'key' ), 'Fixture: G_cat no longer applies to S.' );
		update_field( 'field_cat_text', 'Hello!', $s );
		$this->save( $s );
		$this->assertSame( 'Hello!', $this->stored( $s, 'cat_text' ), 'Fixture: S has the new text.' );
		$this->assertSame( 'Bonjour', $this->stored( $t, 'cat_text' ), 'A write on S, out of C, leaves T\'s text.' );
	}

	/**
	 * Keys that are not ACF still sync under `'keep'`: another plugin's pair `extra` / `_extra` (not a
	 * field key) and `price` with no reference. Control: the swap of ACF-35 leaves T's image.
	 *
	 * @spec ACF-37
	 * @group pending
	 * @group coexistence
	 * @group scf
	 */
	public function test_non_acf_meta_with_a_protected_pair_still_syncs(): void {
		$this->boot_with( 'keep' );
		$this->assert_acf_booted();
		$ids           = $this->ids;
		list( $s, $t ) = $this->pair(
			array(
				'extra'  => 'one',
				'_extra' => 'yes',
				'price'  => '10',
			),
			array(
				'extra'  => 'un',
				'_extra' => 'yes',
				'price'  => '12',
			)
		);
		$this->assertSame( 'un', $this->stored( $t, 'extra' ), 'Fixture: T has its own extra.' );

		update_post_meta( $s, 'extra', 'two' );
		update_post_meta( $s, 'price', '11' );
		self::set_nest( $s, array( array( $this->a2['A2'], 'Scarves' ), array( $ids['A'], 'Hats' ) ) );
		$this->save( $s );

		$this->assertSame( 'two', $this->stored( $t, 'extra' ), 'A public meta whose protected pair is not a field key still syncs.' );
		$this->assertSame( '11', $this->stored( $t, 'price' ), 'A public meta with no reference still syncs.' );
		$this->assertSame( (string) $ids['A_fr'], $this->stored( $t, 'nest_items_0_item_img' ), 'Control: keep protects the rows of nest.' );
	}
}
