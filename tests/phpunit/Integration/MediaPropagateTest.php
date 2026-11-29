<?php
/**
 * Tests the MEDIA module's scope switch and the propagation of edits (docs/specs/media.md).
 *
 * @package ToolkitForPolylang
 */

namespace ToolkitForPolylang\Tests\Integration;

use ToolkitForPolylang\Tests\Fixtures\MediaSite;
use WP_UnitTestCase;

/**
 * Each negative assertion follows a control that only holds once the module exists: the module is
 * booted, or the positive path ran first in the same test.
 */
class MediaPropagateTest extends WP_UnitTestCase {

	use MediaSite;

	/**
	 * Values of the ne member that must never change: they differ from `A`'s.
	 *
	 * @var array<string, string>
	 */
	private static array $ne_values = array(
		'title'       => 'Kursi',
		'alt'         => 'Rato kursi',
		'caption'     => 'Hamro kursi',
		'description' => 'Sal, 2024',
	);

	/**
	 * Languages and Polylang's media objects.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_media_site();
	}

	/**
	 * Restores Polylang.
	 */
	public function tear_down(): void {
		$this->tear_down_media_site();
		parent::tear_down();
	}

	/**
	 * Edits one of the four values the way the given screen does.
	 *
	 * @param string $channel `api`, `post.php` or `rest`.
	 * @param int    $id      Attachment.
	 * @param string $field   `title`, `alt`, `caption` or `description`.
	 * @param string $value   New value.
	 */
	protected function edit( string $channel, int $id, string $field, string $value ): void {
		$this->edit_fields( $channel, $id, array( $field => $value ) );
	}

	/**
	 * Edits several of the four values in one save, the way the given screen does.
	 *
	 * @param string                $channel `api`, `post.php` or `rest`.
	 * @param int                   $id      Attachment.
	 * @param array<string, string> $fields  Field => new value.
	 */
	protected function edit_fields( string $channel, int $id, array $fields ): void {
		if ( 'api' === $channel ) {
			$this->edit_through_api( $id, $fields );
			return;
		}

		if ( 'post.php' === $channel ) {
			// The Edit Media screen posts `post_title`, `excerpt`, `content` and `_wp_attachment_image_alt` to edit_post().
			require_once ABSPATH . 'wp-admin/includes/post.php';
			$names     = array(
				'title'       => 'post_title',
				'alt'         => '_wp_attachment_image_alt',
				'caption'     => 'excerpt',
				'description' => 'content',
			);
			$post_data = array(
				'post_ID'   => $id,
				'post_type' => 'attachment',
				'action'    => 'editpost',
			);
			foreach ( $fields as $field => $value ) {
				$post_data[ $names[ $field ] ] = wp_slash( $value );
			}
			edit_post( $post_data );
			return;
		}

		$names   = array(
			'title'       => 'title',
			'alt'         => 'alt_text',
			'caption'     => 'caption',
			'description' => 'description',
		);
		$request = new \WP_REST_Request( 'POST', '/wp/v2/media/' . $id );
		foreach ( $fields as $field => $value ) {
			$request->set_param( $names[ $field ], $value );
		}
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 200, $response->get_status(), 'Fixture: the REST update failed.' );
	}

	/**
	 * Edits through wp_update_post() and update_post_meta().
	 *
	 * @param int                   $id     Attachment.
	 * @param array<string, string> $fields Field => new value.
	 */
	protected function edit_through_api( int $id, array $fields ): void {
		$columns = array(
			'title'       => 'post_title',
			'caption'     => 'post_excerpt',
			'description' => 'post_content',
		);
		$postarr = array( 'ID' => $id );
		foreach ( $fields as $field => $value ) {
			if ( isset( $columns[ $field ] ) ) {
				$postarr[ $columns[ $field ] ] = wp_slash( $value );
			}
		}
		if ( count( $postarr ) > 1 ) {
			wp_update_post( $postarr );
		}
		if ( isset( $fields['alt'] ) ) {
			update_post_meta( $id, self::$alt_key, wp_slash( $fields['alt'] ) );
		}
	}

	/**
	 * Every edit screen of MEDIA-02 except the media modal (MediaAjaxTest), for each of the four values.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function channels_and_fields(): array {
		$cases = array();
		foreach ( array( 'api', 'post.php', 'rest' ) as $channel ) {
			foreach ( array( 'title', 'alt', 'caption', 'description' ) as $field ) {
				$cases[ $channel . ' ' . $field ] = array( $channel, $field );
			}
		}
		return $cases;
	}

	/**
	 * @spec MEDIA-01
	 * @group coexistence
	 * @group pending
	 */
	public function test_with_media_support_off_the_module_does_nothing_and_its_tab_says_so(): void {
		$group = $this->media_group();

		PLL()->options['media_support'] = false;
		$this->boot_media(
			true,
			array(
				'propagate'   => true,
				'auto_create' => true,
			)
		);
		$this->assert_media_booted();
		$this->login();

		// Control: only the module prints this sentence.
		$this->assertStringContainsString(
			'Turn on media translation in Languages → Settings → Media first. Until then this module does nothing.',
			$this->text( $this->render_tab() )
		);

		update_post_meta( $group['en'], self::$alt_key, 'A blue chair' );
		$this->assertSame( 'A blue chair', $this->value( $group['en'], 'alt' ) );
		$this->assertSame( 'A red chair', $this->value( $group['fr'], 'alt' ), 'No translation may change.' );

		$before = $this->count_attachments();
		$this->upload( $this->stem() );
		$this->assertSame( $before + 1, $this->count_attachments(), 'Only the upload itself may be created.' );

		$this->assertSame( '', $this->bulk_key(), 'The bulk action must not be offered.' );
	}

	/**
	 * @dataProvider channels_and_fields
	 * @spec MEDIA-02
	 * @group pending
	 *
	 * @param string $channel Edit screen.
	 * @param string $field   Edited value.
	 */
	public function test_an_edit_reaches_the_translations_that_still_hold_the_previous_value( string $channel, string $field ): void {
		$group = $this->media_group( self::$ne_values );
		$this->boot_media();
		$this->assert_media_booted();
		$this->login();

		$this->edit( $channel, $group['en'], $field, 'New value' );

		$this->assertSame( 'New value', $this->value( $group['en'], $field ), 'Fixture: the edit itself was not saved.' );
		$this->assertSame( 'New value', $this->value( $group['fr'], $field ), 'A_fr held the previous value.' );
		$this->assertSame( self::$ne_values, $this->values( $group['ne'] ), 'A member with other values is unchanged.' );

		$expected           = self::$a_values;
		$expected[ $field ] = 'New value';
		$this->assertSame( $expected, $this->values( $group['fr'] ), 'The other three values of A_fr are unchanged.' );
	}

	/**
	 * @spec MEDIA-02
	 * @group pending
	 */
	public function test_translations_are_peers(): void {
		$group = $this->media_group();
		$this->boot_media();
		$this->assert_media_booted();
		$this->login();

		$this->edit( 'api', $group['fr'], 'caption', 'Notre chaise' );

		$this->assertSame( 'Notre chaise', $this->value( $group['fr'], 'caption' ) );
		$this->assertSame( 'Notre chaise', $this->value( $group['en'], 'caption' ) );
	}

	/**
	 * @spec MEDIA-02
	 * @group pending
	 */
	public function test_empty_values_follow_the_same_rule(): void {
		$empty_alt        = self::$a_values;
		$empty_alt['alt'] = '';
		$group            = array( 'en' => $this->make_image( 'en', $empty_alt ) );
		$group['fr']      = $this->translate( $group['en'], 'fr' );
		$group['ne']      = $this->translate( $group['en'], 'ne' );
		$this->set_values( $group['ne'], self::$ne_values );
		$this->assertSame( '', $this->value( $group['fr'], 'alt' ), 'Fixture: A_fr starts with an empty alt.' );
		$this->boot_media();
		$this->assert_media_booted();
		$this->login();

		// An empty previous value fills the members that are still empty.
		$this->edit( 'api', $group['en'], 'alt', 'A red chair' );
		$this->assertSame( 'A red chair', $this->value( $group['fr'], 'alt' ) );
		$this->assertSame( 'Rato kursi', $this->value( $group['ne'], 'alt' ) );

		// An empty new value clears the members that held the previous value.
		$this->edit( 'api', $group['en'], 'caption', '' );
		$this->assertSame( '', $this->value( $group['en'], 'caption' ), 'Fixture: the caption was not cleared.' );
		$this->assertSame( '', $this->value( $group['fr'], 'caption' ) );
		$this->assertSame( 'Hamro kursi', $this->value( $group['ne'], 'caption' ) );
	}

	/**
	 * @spec MEDIA-02
	 * @group pending
	 */
	public function test_special_characters_are_propagated_byte_for_byte(): void {
		$group = $this->media_group();
		$this->boot_media();
		$this->assert_media_booted();
		$this->login();

		$value = 'Chaise "rouge" l\'été \\ <em>chêne</em> 椅子';
		$this->edit( 'api', $group['en'], 'description', $value );

		$this->assertSame( $value, $this->value( $group['en'], 'description' ), 'Fixture: the edit itself changed the value.' );
		$this->assertSame( $value, $this->value( $group['fr'], 'description' ) );
	}

	/**
	 * @spec MEDIA-03
	 * @group pending
	 */
	public function test_one_edit_writes_each_changed_field_once_and_never_loops(): void {
		$group = $this->media_group( self::$ne_values );
		$this->boot_media();
		$this->assert_media_booted();
		$this->login();

		$writes = array();
		$count  = static function ( int $id, string $field ) use ( &$writes ): void {
			$writes[ $id ][ $field ] = ( $writes[ $id ][ $field ] ?? 0 ) + 1;
		};
		add_action(
			'update_post_meta',
			static function ( $meta_id, $object_id, $meta_key ) use ( $count ): void {
				unset( $meta_id );
				if ( '_wp_attachment_image_alt' === $meta_key ) {
					$count( (int) $object_id, 'alt' );
				}
			},
			10,
			3
		);
		add_action(
			'add_post_meta',
			static function ( $object_id, $meta_key ) use ( $count ): void {
				if ( '_wp_attachment_image_alt' === $meta_key ) {
					$count( (int) $object_id, 'alt' );
				}
			},
			10,
			2
		);
		add_action(
			'attachment_updated',
			static function ( $post_id, $after, $before ) use ( $count ): void {
				$columns = array(
					'post_title'   => 'title',
					'post_excerpt' => 'caption',
					'post_content' => 'description',
				);
				foreach ( $columns as $column => $field ) {
					if ( $after->$column !== $before->$column ) {
						$count( (int) $post_id, $field );
					}
				}
			},
			10,
			3
		);

		$this->edit_fields(
			'post.php',
			$group['en'],
			array(
				'alt'     => 'A blue chair',
				'caption' => 'Our blue chair',
			)
		);

		$changed = array(
			'alt'     => 1,
			'caption' => 1,
		);
		ksort( $changed );
		foreach ( array( 'en', 'fr' ) as $lang ) {
			$seen = $writes[ $group[ $lang ] ] ?? array();
			ksort( $seen );
			$this->assertSame( $changed, $seen, "Writes on the $lang member." );
		}
		$this->assertArrayNotHasKey( $group['ne'], $writes, 'The ne member holds other values and is never written.' );

		$expected            = self::$a_values;
		$expected['alt']     = 'A blue chair';
		$expected['caption'] = 'Our blue chair';
		$this->assertSame( $expected, $this->values( $group['fr'] ) );
		$this->assertSame( $expected, $this->values( $group['en'] ) );
	}

	/**
	 * @spec MEDIA-03
	 * @group pending
	 */
	public function test_with_propagate_off_an_edit_changes_only_the_edited_item(): void {
		$group = $this->media_group();
		$this->boot_media(
			true,
			array(
				'propagate'   => false,
				'auto_create' => false,
			)
		);
		$this->assert_media_booted();
		$this->login();

		$this->edit_fields(
			'post.php',
			$group['en'],
			array(
				'alt'     => 'A blue chair',
				'caption' => 'Our blue chair',
			)
		);

		$this->assertSame( 'A blue chair', $this->value( $group['en'], 'alt' ), 'Fixture: the edit itself was not saved.' );
		$this->assertSame( self::$a_values, $this->values( $group['fr'] ) );
	}

	/**
	 * @spec MEDIA-04
	 * @group security
	 * @group pending
	 */
	public function test_only_translations_the_user_can_edit_are_written(): void {
		$admin  = $this->login();
		$author = self::factory()->user->create( array( 'role' => 'author' ) );

		$own       = $this->make_image( 'en', null, array( 'post_author' => $author ) );
		$others_fr = $this->translate( $own, 'fr' );
		wp_update_post(
			array(
				'ID'          => $others_fr,
				'post_author' => $admin,
			)
		);
		$control = $this->media_group();
		$this->assertTrue( user_can( $author, 'edit_post', $own ), 'Fixture: the author can edit A.' );
		$this->assertFalse( user_can( $author, 'edit_post', $others_fr ), 'Fixture: the author cannot edit A_fr.' );
		$this->boot_media();
		$this->assert_media_booted();

		// Control: the administrator's same edit propagates.
		$this->edit( 'api', $control['en'], 'alt', 'A blue chair' );
		$this->assertSame( 'A blue chair', $this->value( $control['fr'], 'alt' ) );

		wp_set_current_user( $author );
		$this->edit( 'api', $own, 'alt', 'A blue chair' );

		$this->assertSame( 'A blue chair', $this->value( $own, 'alt' ), 'Fixture: the author\'s edit was not saved.' );
		$this->assertSame( 'A red chair', $this->value( $others_fr, 'alt' ) );
	}
}
