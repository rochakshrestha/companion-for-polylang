<?php
/**
 * Tests the read rule of the ACF module (docs/specs/acf.md, ACF-08).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Tests\Fixtures\AcfSite;
use WP_UnitTestCase;

/**
 * R_fr is a private post of another user. An author who can read S and R, but not R_fr, makes the fr
 * translation: the module keeps R. The administrator's same copy is the control. Terms, a copy with no
 * logged-in user and live sync map without the check.
 */
class AcfSecurityTest extends WP_UnitTestCase {

	use AcfSite;

	/**
	 * Languages and Polylang's sync objects; the fixture objects are made by an administrator.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_acf_site();
		$this->login();
	}

	/**
	 * Restores Polylang.
	 */
	public function tear_down(): void {
		$this->tear_down_acf_site();
		parent::tear_down();
	}

	/**
	 * Makes R_fr a private post of another author.
	 */
	private function make_r_fr_private(): void {
		$owner = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_update_post(
			array(
				'ID'          => $this->ids['R_fr'],
				'post_status' => 'private',
				'post_author' => $owner,
			)
		);
	}

	/**
	 * @spec ACF-08
	 * @group security
	 * @group scf
	 * @group pending
	 */
	public function test_copy_keeps_the_source_id_when_the_user_cannot_read_the_translation(): void {
		$this->register_field_group();
		$ids = $this->make_objects();
		$this->make_r_fr_private();
		$this->boot_acf();
		$this->assert_acf_booted();
		$s = $this->make_source();

		// Control: the administrator's copy maps to R_fr.
		$admin_copy = $this->copy_to_new( $s );
		$this->assertSame( (string) $ids['R_fr'], $this->stored( $admin_copy, 'featured' ) );
		$this->assertSame( array( (string) $ids['R_fr'] ), $this->stored( $admin_copy, 'related' ) );

		$author = $this->login( 'author' );
		$this->assertTrue( current_user_can( 'read_post', $s ), 'Fixture: the author can read S.' );
		$this->assertTrue( current_user_can( 'read_post', $ids['R'] ), 'Fixture: the author can read R.' );
		$this->assertFalse( current_user_can( 'read_post', $ids['R_fr'] ), 'Fixture: the author cannot read R_fr.' );

		$t = $this->copy_to_new( $s, 'fr', array( 'post_author' => $author ) );

		$this->assertSame( array( 'field_featured' ), $this->rows( $t, '_featured' ), 'Control: the author\'s copy gets the references.' );
		$this->assertSame( (string) $ids['R'], $this->stored( $t, 'featured' ) );
		$this->assertSame( array( (string) $ids['R'] ), $this->stored( $t, 'related' ) );
		$this->assertSame( (string) $ids['A_fr'], $this->stored( $t, 'hero' ), 'A translation the author can read is still mapped.' );
		$this->assertSame( array( $ids['C_fr'] ), $this->stored( $t, 'topics' ), 'Term IDs are mapped without a read check.' );
	}

	/**
	 * With no logged-in user (WP-CLI, cron, an import), the copy maps without the read check, as
	 * Polylang's own sync does (SYNC-07).
	 *
	 * @spec ACF-08
	 * @group security
	 * @group scf
	 * @group pending
	 */
	public function test_copy_with_no_logged_in_user_maps_without_the_read_check(): void {
		$this->register_field_group();
		$ids = $this->make_objects();
		$this->make_r_fr_private();
		$this->boot_acf();
		$this->assert_acf_booted();
		$s = $this->make_source();

		wp_set_current_user( 0 );
		$this->assertFalse( current_user_can( 'read_post', $ids['R_fr'] ), 'Fixture: R_fr is private, so no read capability exists.' );

		$t = $this->copy_to_new( $s );

		$this->assertSame( (string) $ids['R_fr'], $this->stored( $t, 'featured' ) );
		$this->assertSame( array( (string) $ids['R_fr'] ), $this->stored( $t, 'related' ) );
	}

	/**
	 * Live sync maps through the translation group without the read check: an author who cannot read
	 * R_fr changes S, and T, which already stores R_fr, gets the mapped list.
	 *
	 * @spec ACF-08
	 * @group security
	 * @group scf
	 * @group pending
	 */
	public function test_live_sync_maps_without_the_read_check(): void {
		$this->set_up_acf_site( array( 'post_meta' ) );
		$this->register_field_group();
		$ids = $this->make_objects();
		$this->make_r_fr_private();
		$this->boot_acf();
		$this->assert_acf_booted();
		$s = $this->make_source();
		$t = $this->copy_to_new( $s );
		$this->link(
			array(
				'en' => $s,
				'fr' => $t,
			)
		);
		$this->assertSame( array( (string) $ids['R_fr'] ), $this->stored( $t, 'related' ), 'Control: the administrator\'s copy stores R_fr.' );

		$this->login( 'author' );
		$this->assertFalse( current_user_can( 'read_post', $ids['R_fr'] ), 'Fixture: the author cannot read R_fr.' );

		update_field( 'field_related', array( $ids['R'], $ids['R2'] ), $s );

		$this->assertSame( array( (string) $ids['R_fr'], (string) $ids['R2_fr'] ), $this->stored( $t, 'related' ) );
	}

	/**
	 * The same rule for block IDs in duplicated content (here `core/query` `query.exclude`, no ACF needed).
	 *
	 * @spec ACF-08
	 * @group security
	 * @group pending
	 */
	public function test_block_ids_keep_the_source_id_when_the_user_cannot_read_the_translation(): void {
		$r    = $this->make_post( 'en', array( 'post_status' => 'publish' ) );
		$r_fr = $this->make_post( 'fr', array( 'post_status' => 'publish' ) );
		$this->link(
			array(
				'en' => $r,
				'fr' => $r_fr,
			)
		);
		$this->ids = array(
			'R'    => $r,
			'R_fr' => $r_fr,
		);
		$this->make_r_fr_private();
		$this->boot_acf();
		$this->assert_acf_booted();
		$s       = $this->make_post( 'en', array( 'post_status' => 'publish' ) );
		$t       = $this->make_post( 'fr', array( 'post_status' => 'draft' ) );
		$content = '<!-- wp:query {"queryId":1,"query":{"perPage":3,"postType":"post","exclude":[' . $r . ']}} -->' . "\n"
			. '<div class="wp-block-query"></div>' . "\n" . '<!-- /wp:query -->';

		// Control: for the administrator the ID is mapped.
		$this->assertSame(
			str_replace( '[' . $r . ']', '[' . $r_fr . ']', $content ),
			apply_filters( 'cfpll_duplicate_field', $content, 'post_content', $s, $t, 'fr' )
		);

		$this->login( 'author' );
		$this->assertFalse( current_user_can( 'read_post', $r_fr ), 'Fixture: the author cannot read R_fr.' );
		$this->assertSame( $content, apply_filters( 'cfpll_duplicate_field', $content, 'post_content', $s, $t, 'fr' ) );
	}
}
