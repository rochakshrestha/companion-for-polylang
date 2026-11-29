<?php
/**
 * Tests MEDIA auto-creation on upload and its coexistence with Polylang (docs/specs/media.md).
 *
 * @package ToolkitForPolylang
 */

namespace ToolkitForPolylang\Tests\Integration;

use ToolkitForPolylang\Tests\Fixtures\MediaSite;
use WP_UnitTestCase;

/**
 * Uploads run in French: Polylang gives a new attachment the admin's preferred language.
 */
class MediaUploadTest extends WP_UnitTestCase {

	use MediaSite;

	/**
	 * Taxonomy on attachments, for MEDIA-07.
	 *
	 * @var string
	 */
	private static string $tag = 'tkpll_media_tag';

	/**
	 * Languages and Polylang's media objects; uploads in French.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_media_site();
		PLL()->pref_lang = PLL()->model->get_language( 'fr' );
	}

	/**
	 * Restores Polylang and removes uploaded files.
	 */
	public function tear_down(): void {
		_unregister_taxonomy( self::$tag );
		$this->tear_down_media_site();
		parent::tear_down();
	}

	/**
	 * Both settings on.
	 *
	 * @param bool $auto_create Value of `auto_create`.
	 */
	private function boot_auto_create( bool $auto_create = true ): void {
		$this->boot_media(
			true,
			array(
				'propagate'   => true,
				'auto_create' => $auto_create,
			)
		);
		$this->assert_media_booted();
	}

	/**
	 * Meta rows of a post, each key with every stored value, raw.
	 *
	 * @param int $id Post.
	 * @return array<string, array<int, string>>
	 */
	private function meta_rows( int $id ): array {
		wp_cache_delete( $id, 'post_meta' );
		$rows = get_post_meta( $id );
		$rows = is_array( $rows ) ? $rows : array();
		ksort( $rows );
		return $rows;
	}

	/**
	 * Asserts the translations of an upload against MEDIA-05.
	 *
	 * @param int                $upload  The uploaded attachment.
	 * @param array<string, int> $parents Expected `post_parent` per language.
	 */
	private function assert_translations_of_upload( int $upload, array $parents ): void {
		$this->assertSame( 'fr', pll_get_post_language( $upload ), 'Fixture: the upload is not French.' );

		$group = $this->group_of( $upload );
		$this->assertSame( array( 'en', 'fr', 'ne' ), array_keys( $group ) );
		$this->assertSame( $upload, $group['fr'] );

		$source = $this->meta_rows( $upload );
		foreach ( array( 'en', 'ne' ) as $lang ) {
			$id = $group[ $lang ];
			$this->assertNotSame( $upload, $id );
			$this->assertSame( $lang, pll_get_post_language( $id ) );
			$this->assertSame( $source['_wp_attached_file'] ?? null, $this->meta_rows( $id )['_wp_attached_file'] ?? null, "$lang: same file." );
			$this->assertSame( $source['_wp_attachment_metadata'] ?? null, $this->meta_rows( $id )['_wp_attachment_metadata'] ?? null, "$lang: same metadata." );
			$this->assertSame( $this->values( $upload ), $this->values( $id ), "$lang: same four values." );
			$this->assertSame( $parents[ $lang ], (int) get_post_field( 'post_parent', $id ), "$lang: parent." );
		}
	}

	/**
	 * @spec MEDIA-05
	 * @group pending
	 */
	public function test_an_upload_gets_a_translation_in_every_other_language_sharing_its_file(): void {
		$this->login();
		$parent_fr = self::factory()->post->create();
		$parent_en = self::factory()->post->create();
		pll_set_post_language( $parent_fr, 'fr' );
		pll_set_post_language( $parent_en, 'en' );
		pll_save_post_translations(
			array(
				'fr' => $parent_fr,
				'en' => $parent_en,
			)
		);

		// Files WordPress writes for one upload with the module off.
		$this->boot_media( false );
		$plain = $this->stem();
		$this->upload( $plain, $parent_fr );
		$expected_files = str_replace( $plain, '{stem}', $this->files_of( $plain ) );

		$this->boot_auto_create();
		$stem   = $this->stem();
		$upload = $this->upload( $stem, $parent_fr );

		$this->assert_translations_of_upload(
			$upload,
			array(
				'en' => $parent_en,
				'ne' => 0,
			)
		);
		$this->assertSame( $expected_files, str_replace( $stem, '{stem}', $this->files_of( $stem ) ), 'No file may be added or copied.' );
	}

	/**
	 * @spec MEDIA-05
	 * @group pending
	 */
	public function test_a_rest_upload_gets_its_translations_with_the_values_sent_after_the_insert(): void {
		$this->login();
		$this->boot_auto_create();

		$upload = $this->rest_upload(
			$this->stem(),
			array(
				'alt_text' => 'A red chair',
				'caption'  => 'Our chair',
			)
		);

		$this->assertSame( 'A red chair', $this->value( $upload, 'alt' ), 'Fixture: REST did not store the alt text.' );
		$this->assert_translations_of_upload(
			$upload,
			array(
				'en' => 0,
				'ne' => 0,
			)
		);
	}

	/**
	 * @spec MEDIA-05
	 * @group pending
	 */
	public function test_with_propagate_off_the_translations_keep_the_values_copied_at_insert(): void {
		$this->login();
		$this->boot_media(
			true,
			array(
				'propagate'   => false,
				'auto_create' => true,
			)
		);
		$this->assert_media_booted();

		$upload = $this->rest_upload( $this->stem(), array( 'alt_text' => 'A red chair' ) );

		$group = $this->group_of( $upload );
		$this->assertSame( array( 'en', 'fr', 'ne' ), array_keys( $group ) );
		foreach ( array( 'en', 'ne' ) as $lang ) {
			$this->assertSame( '', $this->value( $group[ $lang ], 'alt' ), "$lang: the alt was written after the insert." );
			$this->assertSame( $this->meta_rows( $upload )['_wp_attachment_metadata'] ?? null, $this->meta_rows( $group[ $lang ] )['_wp_attachment_metadata'] ?? null, "$lang: Polylang syncs the metadata." );
		}
	}

	/**
	 * @spec MEDIA-06
	 * @group coexistence
	 * @group pending
	 */
	public function test_one_upload_adds_exactly_one_group_of_three(): void {
		$this->login();

		$this->boot_media( false );
		$before = $this->count_attachments();
		$this->upload( $this->stem() );
		$this->assertSame( $before + 1, $this->count_attachments(), 'auto_create off: only the upload.' );

		$this->boot_auto_create();
		$before     = $this->count_attachments();
		$translated = did_action( 'pll_translate_media' );
		$upload     = $this->upload( $this->stem() );

		$this->assertSame( $before + 3, $this->count_attachments() );
		$this->assertSame( 2, did_action( 'pll_translate_media' ) - $translated );
		$this->assertCount( 3, $this->group_of( $upload ) );
	}

	/**
	 * @spec MEDIA-06
	 * @group coexistence
	 * @group pending
	 */
	public function test_with_auto_create_off_an_upload_adds_one_attachment(): void {
		$this->login();
		$this->boot_auto_create( false );

		$before = $this->count_attachments();
		$upload = $this->upload( $this->stem() );

		$this->assertSame( $before + 1, $this->count_attachments() );
		$this->assertSame( array( 'fr' => $upload ), $this->group_of( $upload ) );
	}

	/**
	 * @spec MEDIA-07
	 * @group coexistence
	 * @group pending
	 */
	public function test_a_bulk_created_translation_equals_one_made_by_polylang(): void {
		// A taxonomy Polylang translates, so its sync copies the term's translation (it copies only translated taxonomies).
		register_taxonomy( self::$tag, 'attachment' );
		add_filter(
			'pll_get_taxonomies',
			static function ( $taxonomies ) {
				$taxonomies[ self::$tag ] = self::$tag;
				return $taxonomies;
			}
		);
		PLL()->model->clean_languages_cache();
		$this->assertTrue( pll_is_translated_taxonomy( self::$tag ), 'Fixture: the taxonomy is not translated.' );
		$studio_en = (int) wp_insert_term( 'Studio', self::$tag )['term_id'];
		$studio_fr = (int) wp_insert_term( 'Studio FR', self::$tag )['term_id'];
		pll_set_term_language( $studio_en, 'en' );
		pll_set_term_language( $studio_fr, 'fr' );
		pll_save_term_translations(
			array(
				'en' => $studio_en,
				'fr' => $studio_fr,
			)
		);
		$this->login();
		$file = 'tkpll-shared-' . wp_generate_password( 6, false, false ) . '.jpg';

		// Two identical English sources sharing one file.
		$sources = array();
		foreach ( array( 'reference', 'module' ) as $which ) {
			$id = $this->make_image( 'en', null, array( 'file' => $file ) );
			update_post_meta( $id, 'tkpll_credit', 'Studio' );
			wp_update_attachment_metadata(
				$id,
				array(
					'width'  => 8,
					'height' => 8,
					'file'   => $file,
				)
			);
			wp_set_object_terms( $id, array( $studio_en ), self::$tag );
			$sources[ $which ] = $id;
		}

		$reference = $this->translate( $sources['reference'], 'fr' );
		$this->boot_media();
		$this->assert_media_booted();
		$translated = did_action( 'pll_translate_media' );
		$this->run_bulk( array( $sources['module'] ) );
		$this->assertSame( 2, did_action( 'pll_translate_media' ) - $translated, 'One Polylang media translation per missing language (fr, ne).' );

		$module = $this->group_of( $sources['module'] )['fr'] ?? 0;
		$this->assertGreaterThan( 0, $module, 'The bulk action created no French translation.' );

		$fields = static function ( int $id ): array {
			$post = get_post( $id, ARRAY_A );
			$post = is_array( $post ) ? $post : array();
			foreach ( array( 'ID', 'guid', 'post_name', 'post_date', 'post_date_gmt', 'post_modified', 'post_modified_gmt' ) as $key ) {
				unset( $post[ $key ] );
			}
			return $post;
		};
		$this->assertSame( $fields( $reference ), $fields( $module ), 'Post fields.' );

		$meta = $this->meta_rows( $module );
		$this->assertSame( $this->meta_rows( $reference ), $meta, 'Meta rows.' );
		foreach ( $meta as $key => $values ) {
			$this->assertCount( 1, $values, "Meta key $key exists exactly once." );
		}

		$terms = static function ( int $id ): array {
			$names = wp_get_object_terms( $id, self::$tag, array( 'fields' => 'names' ) );
			return is_array( $names ) ? $names : array();
		};
		$this->assertSame( array( 'Studio FR' ), $terms( $reference ), 'Fixture: Polylang copied the term\'s translation.' );
		$this->assertSame( $terms( $reference ), $terms( $module ), 'Term relations.' );
		$this->assertSame( 'fr', pll_get_post_language( $module ) );
	}

	/**
	 * @spec MEDIA-07
	 * @group coexistence
	 * @group pending
	 */
	public function test_an_auto_created_translation_has_each_meta_row_once(): void {
		$this->login();
		$this->boot_auto_create();

		$upload = $this->upload( $this->stem() );

		$group = $this->group_of( $upload );
		$this->assertCount( 3, $group );
		foreach ( array( 'en', 'ne' ) as $lang ) {
			$meta = $this->meta_rows( $group[ $lang ] );
			$this->assertSame( array_keys( $this->meta_rows( $upload ) ), array_keys( $meta ), "$lang: the same meta keys as the upload." );
			foreach ( $meta as $key => $values ) {
				$this->assertCount( 1, $values, "$lang: meta key $key exists exactly once." );
			}
		}
	}
}
