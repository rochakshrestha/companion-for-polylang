<?php
/**
 * Tests that DUP copies nothing from a password-protected source the user cannot edit
 * (docs/specs/dup-password.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Tests\Fixtures\DupSite;
use WP_UnitTestCase;

/**
 * The negative assertion follows two controls: an administrator gets the copy of the protected
 * source, and the same contributor gets the copy of a public one.
 */
class DupPasswordTest extends WP_UnitTestCase {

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
	 * A published English post by an administrator, with a title, content and an excerpt.
	 *
	 * @param int    $author   Author.
	 * @param string $password Post password, '' for none.
	 * @param string $label    Prefix of the three fields.
	 */
	private function source( int $author, string $password, string $label ): int {
		return $this->make_post(
			'en',
			array(
				'post_status'   => 'publish',
				'post_author'   => $author,
				'post_password' => $password,
				'post_title'    => $label . ' title',
				'post_content'  => $label . ' content',
				'post_excerpt'  => $label . ' excerpt',
			)
		);
	}

	/**
	 * @spec DUP-14
	 * @group security
	 * @group pending
	 */
	public function test_contributor_gets_nothing_from_a_password_protected_post(): void {
		$this->boot_dup();
		$this->assert_dup_booted();
		$admin     = $this->login();
		$protected = $this->source( $admin, 'secret', 'Protected' );
		$public    = $this->source( $admin, '', 'Public' );

		// Control: an administrator gets the copy of the protected post.
		$this->assertSame(
			array(
				'title'   => 'Protected title',
				'content' => 'Protected content',
				'excerpt' => 'Protected excerpt',
			),
			$this->fields( $this->new_translation( $protected ) )
		);
		$this->assertCount( 1, $this->duplicated );
		$this->duplicated = array();

		// Control: a contributor gets the copy of a public post by someone else.
		$this->login( 'contributor' );
		$this->assertTrue( current_user_can( 'read_post', $protected ), 'Fixture: the contributor can read the protected post.' );
		$this->assertFalse( current_user_can( 'edit_post', $protected ), 'Fixture: the contributor cannot edit the protected post.' );
		$this->assertSame(
			array(
				'title'   => 'Public title',
				'content' => 'Public content',
				'excerpt' => 'Public excerpt',
			),
			$this->fields( $this->new_translation( $public ) )
		);
		$this->assertCount( 1, $this->duplicated );
		$this->duplicated = array();

		// The same contributor gets nothing from the protected post.
		$post = $this->new_translation( $protected );

		$this->assert_empty_fields( $post );
		$this->assertSame( array(), $this->duplicated );
	}
}
