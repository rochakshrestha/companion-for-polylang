<?php
/**
 * Tests the SYNC module's guards: untouched post fields, re-entrancy and capabilities (docs/specs/sync.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Tests\Fixtures\SyncSite;
use WP_UnitTestCase;

/**
 * Each negative assertion follows a control that only holds once the module exists: the module is
 * booted, and the positive path ran first in the same test.
 */
class SyncGuardsTest extends WP_UnitTestCase {

	use SyncSite;

	/**
	 * Languages, post types and Polylang's sync, with every Polylang sync option off.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_sync_site();
	}

	/**
	 * Restores Polylang.
	 */
	public function tear_down(): void {
		$this->tear_down_sync_site();
		parent::tear_down();
	}

	/**
	 * The post fields, language and translation group SYNC-05 says syncing never alters.
	 *
	 * @param int $id Post.
	 * @return array<string, mixed>
	 */
	private function untouchable( int $id ): array {
		clean_post_cache( $id );
		$post = get_post( $id );
		$this->assertNotNull( $post, 'Post ' . $id . ' does not exist.' );
		return array(
			'post_status'  => $post->post_status,
			'post_name'    => $post->post_name,
			'post_title'   => $post->post_title,
			'post_content' => $post->post_content,
			'post_excerpt' => $post->post_excerpt,
			'post_author'  => $post->post_author,
			'language'     => pll_get_post_language( $id ),
			'group'        => $this->group_of( $id ),
		);
	}

	/**
	 * @spec SYNC-05
	 * @group pending
	 */
	public function test_syncing_never_alters_status_slug_text_author_or_language(): void {
		$other  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$group  = $this->group(
			'post',
			array( 'en', 'fr', 'ne' ),
			array(
				'fr' => array(
					'post_status'  => 'draft',
					'post_name'    => 'chaise',
					'post_title'   => 'Chaise',
					'post_content' => 'Contenu',
					'post_excerpt' => 'Extrait',
					'post_author'  => $other,
				),
			)
		);
		$before = $this->untouchable( $group['fr'] );
		$this->boot_sync( true, array( self::rule( 'price' ), self::rule( '_sku' ) ) );
		$this->login();

		update_post_meta( $group['en'], 'price', '25' );
		wp_update_post(
			array(
				'ID'           => $group['en'],
				'post_title'   => 'Chair, new',
				'post_content' => 'New content',
				'post_excerpt' => 'New excerpt',
				'post_name'    => 'chair-new',
				'meta_input'   => array( '_sku' => 'CH-01' ),
			)
		);

		$this->assertSame( 'Chair, new', get_the_title( $group['en'] ), 'Fixture: P_en was not saved.' );
		$this->assert_sync_booted();
		$this->assertSame( array( '25' ), $this->rows( $group['fr'], 'price' ), 'Control: price synced.' );
		$this->assertSame( array( 'CH-01' ), $this->rows( $group['fr'], '_sku' ), 'Control: _sku synced.' );
		$this->assertSame( $before, $this->untouchable( $group['fr'] ) );
	}

	/**
	 * How P_en is written while a third-party callback saves P_fr.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function source_writes(): array {
		return array(
			'update_post_meta()'          => array( 'api' ),
			'wp_update_post() meta_input' => array( 'wp_update_post' ),
		);
	}

	/**
	 * Writes `price = 25` on a post.
	 *
	 * @param string $how `api` or `wp_update_post`.
	 * @param int    $id  Post.
	 */
	private function write_price( string $how, int $id ): void {
		if ( 'api' === $how ) {
			update_post_meta( $id, 'price', '25' );
			return;
		}
		wp_update_post(
			array(
				'ID'         => $id,
				'meta_input' => array( 'price' => '25' ),
			)
		);
	}

	/**
	 * @dataProvider source_writes
	 * @spec SYNC-05
	 * @group pending
	 *
	 * @param string $how How P_en is written.
	 */
	public function test_a_third_party_save_during_sync_does_not_write_back_or_loop( string $how ): void {
		// Group A gets the third-party callback; group B is the same scenario without it.
		$a = $this->group();
		$b = $this->group();
		foreach ( array( $a['en'], $b['en'] ) as $en ) {
			// On P_en only, so P_fr does not have it yet when the callback saves P_fr.
			$this->seed( $en, array( '_sku' => 'CH-01' ) );
		}
		$this->boot_sync( true, array( self::rule( 'price' ), self::rule( '_sku' ) ) );
		$this->login();

		$calls    = 0;
		$target   = $a['fr'];
		$callback = static function ( $meta_id, $object_id, $meta_key ) use ( $target, &$calls ) {
			if ( $target !== (int) $object_id || 'price' !== $meta_key || ++$calls > 5 ) {
				return; // The cap turns a missing guard into a failure instead of endless recursion.
			}
			wp_update_post(
				array(
					'ID'           => $target,
					'post_excerpt' => 'Saved by a third party ' . $calls,
				)
			);
		};
		add_action( 'added_post_meta', $callback, 10, 3 );
		add_action( 'updated_post_meta', $callback, 10, 3 );

		$this->write_price( $how, $a['en'] );

		remove_action( 'added_post_meta', $callback, 10 );
		remove_action( 'updated_post_meta', $callback, 10 );
		$this->write_price( $how, $b['en'] );

		$this->assertSame( array( '25' ), $this->rows( $a['en'], 'price' ), 'Fixture: the write did not reach P_en.' );
		$this->assert_sync_booted();
		$this->assertSame( array( '25' ), $this->rows( $b['fr'], 'price' ), 'Control: price synced without the callback.' );
		$this->assertGreaterThan( 0, $calls, 'Control: the third-party callback ran.' );
		$this->assertLessThanOrEqual( 5, $calls, 'The callback was re-entered in a loop.' );

		$this->assertSame( array( 'CH-01' ), $this->rows( $a['en'], '_sku' ), 'Nothing was written back to P_en.' );
		$this->assertSame( array( '25' ), $this->rows( $a['en'], 'price' ), 'P_en keeps the value it was saved with.' );
		foreach ( array( 'price', '_sku' ) as $key ) {
			foreach ( array( 'fr', 'ne' ) as $lang ) {
				$this->assertSame( $this->rows( $b[ $lang ], $key ), $this->rows( $a[ $lang ], $key ), $key . ' on P_' . $lang . ' as without the callback.' );
			}
		}
	}

	/**
	 * @spec SYNC-07
	 * @group security
	 * @group pending
	 */
	public function test_a_logged_in_user_syncs_only_to_translations_they_can_edit(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$other  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$group  = $this->group(
			'post',
			array( 'en', 'fr', 'ne' ),
			array(
				'en' => array( 'post_author' => $author ),
				'fr' => array( 'post_author' => $other ),
				'ne' => array( 'post_author' => $author ),
			)
		);
		$this->seed( $group['fr'], array( 'price' => 'old' ) );
		$this->boot_sync( true, array( self::rule( 'price' ) ) );
		wp_set_current_user( $author );
		$this->assertTrue( current_user_can( 'edit_post', $group['en'] ), 'Fixture: the author cannot edit P_en.' );
		$this->assertTrue( current_user_can( 'edit_post', $group['ne'] ), 'Fixture: the author cannot edit P_ne.' );
		$this->assertFalse( current_user_can( 'edit_post', $group['fr'] ), 'Fixture: the author can edit P_fr.' );

		update_post_meta( $group['en'], 'price', '5' );

		$this->assertSame( array( '5' ), $this->rows( $group['en'], 'price' ), 'Fixture: the write did not reach P_en.' );
		$this->assert_sync_booted();
		$this->assertSame( array( '5' ), $this->rows( $group['ne'], 'price' ), 'Control: the author\'s edit reaches P_ne.' );
		$this->assertSame( array( 'old' ), $this->rows( $group['fr'], 'price' ), 'The author cannot edit P_fr, so it is unchanged.' );

		update_post_meta( $group['en'], 'price', '7' );
		wp_update_post(
			array(
				'ID'         => $group['en'],
				'post_title' => 'Saved by the author',
			)
		);
		$this->assertSame( array( '7' ), $this->rows( $group['ne'], 'price' ), 'Control: the author\'s save reaches P_ne.' );
		$this->assertSame( array( 'old' ), $this->rows( $group['fr'], 'price' ), 'The author\'s save leaves P_fr unchanged.' );

		// Control: an administrator's same edit updates P_fr. It is saved too: Polylang's live update
		// only rewrites target rows that held the source's previous value, and P_fr still holds 'old'.
		$this->login();
		update_post_meta( $group['en'], 'price', '6' );
		wp_update_post(
			array(
				'ID'         => $group['en'],
				'post_title' => 'Saved by an administrator',
			)
		);
		$this->assertSame( array( '6' ), $this->rows( $group['fr'], 'price' ) );
		$this->assertSame( array( '6' ), $this->rows( $group['ne'], 'price' ) );
	}

	/**
	 * @spec SYNC-07
	 * @group security
	 * @group pending
	 */
	public function test_with_no_logged_in_user_the_edit_post_check_is_skipped(): void {
		$owner = self::factory()->user->create( array( 'role' => 'editor' ) );
		$group = $this->group(
			'post',
			array( 'en', 'fr', 'ne' ),
			array(
				'en' => array( 'post_author' => $owner ),
				'fr' => array( 'post_author' => $owner ),
				'ne' => array( 'post_author' => $owner ),
			)
		);
		$this->boot_sync( true, array( self::rule( 'price' ) ) );
		wp_set_current_user( 0 );
		$this->assertFalse( current_user_can( 'edit_post', $group['fr'] ), 'Fixture: a logged-out user can edit P_fr.' );

		update_post_meta( $group['en'], 'price', '40' );

		$this->assertSame( array( '40' ), $this->rows( $group['en'], 'price' ), 'Fixture: the write did not reach P_en.' );
		$this->assert_sync_booted();
		$this->assertSame( array( '40' ), $this->rows( $group['fr'], 'price' ), 'WP-CLI, cron and imports sync like Polylang does.' );
		$this->assertSame( array( '40' ), $this->rows( $group['ne'], 'price' ) );
	}
}
