<?php
/**
 * Tests what the DUP module copies into a new translation (docs/specs/dup.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Tests\Fixtures\DupSite;
use WP_UnitTestCase;

/**
 * Every test boots the module and first asserts it booted (the control that makes it red on a base
 * without the module), then runs a new-translation request and checks the object post-new.php hands to
 * the editor. Fields are read from that object, not from the database: `default_title`, `default_content`
 * and `default_excerpt` change the object only.
 */
class DupContentTest extends WP_UnitTestCase {

	use DupSite;

	/**
	 * Languages, post types, Polylang's links and sync.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_dup_site();
		$this->set_permalink_structure( '/%postname%/' );
	}

	/**
	 * Clears the simulated request.
	 */
	public function tear_down(): void {
		$this->tear_down_dup_site();
		parent::tear_down();
	}

	/**
	 * A published English post with a title, content and an excerpt.
	 *
	 * @param array<string, mixed> $args Overrides.
	 */
	private function source( array $args = array() ): int {
		// wp_insert_post() unslashes its input; slash it so backslashes in content survive byte for byte.
		$defaults = array(
			'post_status'  => 'publish',
			'post_title'   => 'Source title',
			'post_content' => "<!-- wp:paragraph -->\n<p>Source content</p>\n<!-- /wp:paragraph -->",
			'post_excerpt' => 'Source excerpt',
		);
		return $this->make_post( 'en', wp_slash( array_merge( $defaults, $args ) ) );
	}

	/**
	 * @spec DUP-01
	 */
	public function test_new_translation_gets_title_content_and_excerpt(): void {
		$this->boot_dup();
		$this->assert_dup_booted();
		$this->login();
		$source = $this->source();

		$post = $this->new_translation( $source );

		$this->assertSame(
			array(
				'title'   => 'Source title',
				'content' => "<!-- wp:paragraph -->\n<p>Source content</p>\n<!-- /wp:paragraph -->",
				'excerpt' => 'Source excerpt',
			),
			$this->fields( $post )
		);
	}

	/**
	 * The classic editor gets the same fields: it reads the same object, and `use_block_editor_for_post`
	 * returns false there. The browser half of DUP-01 is in tests/e2e/dup.spec.ts.
	 *
	 * @spec DUP-01
	 */
	public function test_new_translation_is_filled_when_the_classic_editor_is_used(): void {
		$this->boot_dup();
		$this->assert_dup_booted();
		$this->login();
		add_filter( 'use_block_editor_for_post', '__return_false', 100 );
		$source = $this->source( array( 'post_content' => '<p>Classic content</p>' ) );

		$post = $this->new_translation( $source );

		$this->assertSame( 'Source title', $post->post_title );
		$this->assertSame( '<p>Classic content</p>', $post->post_content );
		$this->assertSame( 'Source excerpt', $post->post_excerpt );
	}

	/**
	 * Edge case: an empty field stays empty and the others are still filled.
	 *
	 * @spec DUP-01
	 */
	public function test_empty_source_field_stays_empty_and_others_are_filled(): void {
		$this->boot_dup();
		$this->assert_dup_booted();
		$this->login();
		$source = $this->source( array( 'post_excerpt' => '' ) );

		$post = $this->new_translation( $source );

		$this->assertSame( 'Source title', $post->post_title );
		$this->assertNotSame( '', $post->post_content );
		$this->assertSame( '', $post->post_excerpt );
	}

	/**
	 * A broken `core/image` opener (invalid JSON, no `}` before its own `-->`) does not stop the valid
	 * image block after it from being mapped. The broken block, which refers to another translated
	 * attachment `B`, is copied byte for byte. Control: the valid block alone maps the same way.
	 *
	 * @spec DUP-15
	 * @group pending
	 */
	public function test_an_image_after_a_broken_opener_is_mapped(): void {
		$this->boot_dup();
		$this->assert_dup_booted();
		$this->login();
		$a    = $this->make_attachment( 'en' );
		$a_fr = $this->make_attachment( 'fr' );
		$b    = $this->make_attachment( 'en' );
		$b_fr = $this->make_attachment( 'fr' );
		$this->link_pair( $a, $a_fr );
		$this->link_pair( $b, $b_fr );
		$broken = '<!-- wp:image {"id":' . $b . ',"sizeSlug": -->' . "\n"
			. '<figure class="wp-block-image"><img src="http://example.org/wp-content/uploads/b.jpg" alt="" class="wp-image-' . $b . '"/></figure>' . "\n"
			. "<!-- /wp:image -->\n\n";
		$image  = static function ( int $id ): string {
			return '<!-- wp:image {"id":' . $id . ',"sizeSlug":"large","linkDestination":"none"} -->' . "\n"
				. '<figure class="wp-block-image size-large"><img src="http://example.org/wp-content/uploads/a.jpg" alt="" class="wp-image-' . $id . '"/></figure>' . "\n"
				. '<!-- /wp:image -->';
		};

		$alone = $this->new_translation( $this->source( array( 'post_content' => $image( $a ) ) ) );
		$this->assertSame( $image( $a_fr ), $alone->post_content, 'Control: the valid block alone is mapped.' );

		$post = $this->new_translation( $this->source( array( 'post_content' => $broken . $image( $a ) ) ) );

		$this->assertSame( $broken . $image( $a_fr ), $post->post_content );
	}

	/**
	 * Cases of the Fixtures table of docs/specs/dup.md.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function fixture_cases(): array {
		$cases = array();
		foreach ( array( 'image', 'image-untranslated', 'gallery', 'cover-media-text', 'file-video-audio', 'nested', 'classic', 'links', 'synced-pattern', 'untouched' ) as $case ) {
			$cases[ $case ] = array( $case );
		}
		return $cases;
	}

	/**
	 * Placeholders: `{{media:a}}` and `{{post:p}}` are source IDs, `{{media:a:fr}}` and `{{post:p:fr}}`
	 * their French translations, `{{url:p}}` and `{{url:p:fr}}` permalinks. An item gets a French
	 * translation only when the case refers to it with `:fr`. A post whose name starts with `pattern`
	 * is a synced pattern (`wp_block`).
	 *
	 * @dataProvider fixture_cases
	 * @spec DUP-02 DUP-03 DUP-12
	 *
	 * @param string $name Case name.
	 */
	public function test_fixture( string $name ): void {
		$this->boot_dup();
		$this->assert_dup_booted();
		$this->login();

		$dir      = dirname( __DIR__, 2 ) . '/fixtures/dup/';
		$input    = (string) file_get_contents( $dir . $name . '.input.html' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local fixture.
		$expected = (string) file_get_contents( $dir . $name . '.expected.html' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local fixture.
		$map      = $this->resolve_placeholders( $input . $expected );

		$source = $this->source( array( 'post_content' => strtr( $input, $map ) ) );
		$this->assertSame( strtr( $input, $map ), get_post_field( 'post_content', $source, 'raw' ), 'The fixture was changed on insert.' );

		$post = $this->new_translation( $source );

		$this->assertSame( strtr( $expected, $map ), $post->post_content );
	}

	/**
	 * Creates the items a case refers to and returns placeholder => value.
	 *
	 * @param string $text Input and expected text of a case.
	 * @return array<string, string>
	 */
	private function resolve_placeholders( string $text ): array {
		preg_match_all( '/\{\{(media|post|url):([a-z0-9_]+)(:fr)?\}\}/', $text, $m, PREG_SET_ORDER );
		$translated = array();
		$names      = array();
		foreach ( $m as $match ) {
			$kind = 'media' === $match[1] ? 'media' : 'post';

			$names[ $kind ][ $match[2] ] = true;
			if ( ! empty( $match[3] ) ) {
				$translated[ $kind ][ $match[2] ] = true;
			}
		}

		$map = array();
		foreach ( array_keys( $names['media'] ?? array() ) as $item ) {
			$en = $this->make_attachment( 'en' );

			$map[ '{{media:' . $item . '}}' ] = (string) $en;
			if ( ! empty( $translated['media'][ $item ] ) ) {
				$fr = $this->make_attachment( 'fr' );
				$this->link_pair( $en, $fr );
				$map[ '{{media:' . $item . ':fr}}' ] = (string) $fr;
			}
		}
		foreach ( array_keys( $names['post'] ?? array() ) as $item ) {
			$type = str_starts_with( $item, 'pattern' ) ? 'wp_block' : 'post';
			$args = array(
				'post_type'   => $type,
				'post_status' => 'publish',
				'post_name'   => 'cfpll-' . str_replace( '_', '-', $item ),
			);

			$en = $this->make_post( 'en', $args );

			$map[ '{{post:' . $item . '}}' ] = (string) $en;
			$map[ '{{url:' . $item . '}}' ]  = (string) get_permalink( $en );
			if ( ! empty( $translated['post'][ $item ] ) ) {
				$fr = $this->make_post( 'fr', array_merge( $args, array( 'post_name' => $args['post_name'] . '-fr' ) ) );
				$this->link_pair( $en, $fr );
				$map[ '{{post:' . $item . ':fr}}' ] = (string) $fr;
				$map[ '{{url:' . $item . ':fr}}' ]  = (string) get_permalink( $fr );
			}
		}
		return $map;
	}

	/**
	 * Edge case: malformed block markup and an ID that is not a positive integer or points to a deleted
	 * attachment are copied unchanged, without a PHP warning (PHPUnit fails on warnings).
	 *
	 * @spec DUP-02 DUP-12
	 */
	public function test_malformed_blocks_and_bad_ids_are_copied_unchanged(): void {
		$this->boot_dup();
		$this->assert_dup_booted();
		$this->login();
		$deleted = $this->make_attachment( 'en' );
		$fr      = $this->make_attachment( 'fr' );
		$this->link_pair( $deleted, $fr );
		wp_delete_attachment( $deleted, true );

		$content = implode(
			"\n\n",
			array(
				'<!-- wp:image {"id":12,"sizeSlug": -->' . "\n" . '<figure class="wp-block-image"><img src="x.jpg" alt=""/></figure>' . "\n" . '<!-- /wp:image -->',
				'<!-- wp:image {"id":"abc"} -->' . "\n" . '<figure class="wp-block-image"><img src="x.jpg" alt="" class="wp-image-abc"/></figure>' . "\n" . '<!-- /wp:image -->',
				'<!-- wp:image {"id":-4} -->' . "\n" . '<figure class="wp-block-image"><img src="x.jpg" alt=""/></figure>' . "\n" . '<!-- /wp:image -->',
				'<!-- wp:image {"id":' . $deleted . '} -->' . "\n" . '<figure class="wp-block-image"><img src="x.jpg" alt="" class="wp-image-' . $deleted . '"/></figure>' . "\n" . '<!-- /wp:image -->',
				'<!-- wp:group --><div class="wp-block-group"><p>unclosed group</p></div>',
			)
		);

		$source = $this->source( array( 'post_content' => $content ) );

		$post = $this->new_translation( $source );

		$this->assertSame( $content, $post->post_content );
	}

	/**
	 * Edge case: content larger than 1 MB is duplicated without a fatal error.
	 *
	 * @spec DUP-01 DUP-12
	 */
	public function test_large_content_is_duplicated(): void {
		$this->boot_dup();
		$this->assert_dup_booted();
		$this->login();
		$block   = "<!-- wp:paragraph -->\n<p>" . str_repeat( 'Lorem ipsum dolor sit amet. ', 40 ) . "</p>\n<!-- /wp:paragraph -->\n\n";
		$content = str_repeat( $block, (int) ceil( 1100000 / strlen( $block ) ) );
		$this->assertGreaterThan( 1048576, strlen( $content ) );
		$source = $this->source( array( 'post_content' => $content ) );

		$post = $this->new_translation( $source );

		$this->assertSame( $content, $post->post_content );
	}

	/**
	 * @spec DUP-05
	 */
	public function test_existing_posts_are_never_changed(): void {
		$this->boot_dup();
		$this->assert_dup_booted();
		$this->login();
		$source = $this->source();

		// Positive path first: the new auto-draft of this request is filled.
		$new = $this->new_translation( $source );
		$this->assertSame( 'Source title', $new->post_title );

		foreach ( array( 'draft', 'publish', 'pending', 'private', 'future' ) as $status ) {
			$args = array(
				'post_status'  => $status,
				'post_title'   => 'Existing ' . $status,
				'post_content' => 'Existing content',
				'post_excerpt' => 'Existing excerpt',
			);
			if ( 'future' === $status ) {
				$args['post_date'] = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
			}
			$existing = $this->make_post( 'fr', $args );

			// The same new-translation request is still in $_GET while these run.
			$GLOBALS['post'] = get_post( $existing ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- simulates the edit screen.
			apply_filters( 'use_block_editor_for_post', true, get_post( $existing ) );
			wp_update_post(
				array(
					'ID'         => $existing,
					'menu_order' => 3,
				)
			);
			$this->assertSame( 'Existing ' . $status, apply_filters( 'default_title', 'Existing ' . $status, get_post( $existing ) ) );
			$this->assertSame( 'Existing content', apply_filters( 'default_content', 'Existing content', get_post( $existing ) ) );
			$this->assertSame( 'Existing excerpt', apply_filters( 'default_excerpt', 'Existing excerpt', get_post( $existing ) ) );

			clean_post_cache( $existing );
			$after = get_post( $existing );
			$this->assertSame( 'Existing ' . $status, $after->post_title, $status );
			$this->assertSame( 'Existing content', $after->post_content, $status );
			$this->assertSame( 'Existing excerpt', $after->post_excerpt, $status );
		}
	}

	/**
	 * @spec DUP-06
	 */
	public function test_status_slug_author_date_parent_and_language_are_not_copied(): void {
		$this->boot_dup();
		$this->assert_dup_booted();
		$owner  = $this->login();
		$parent = $this->make_post( 'en', array( 'post_type' => 'page' ) ); // No French translation, so Polylang keeps no parent.
		$source = $this->make_post(
			'en',
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_name'    => 'cfpll-source-slug',
				'post_author'  => $owner,
				'post_date'    => '2020-01-02 03:04:05',
				'post_parent'  => $parent,
				'post_title'   => 'Source title',
				'post_content' => 'Source content',
			)
		);

		$translator = $this->login( 'editor' );

		$post = $this->new_translation( $source );

		$this->assertSame( 'Source title', $post->post_title ); // Control: duplication ran.
		$this->assertSame( 'auto-draft', $post->post_status );
		$this->assertNotSame( 'cfpll-source-slug', $post->post_name );
		$this->assertSame( (string) $translator, (string) $post->post_author );
		$this->assertNotSame( '2020-01-02 03:04:05', $post->post_date );
		$this->assertSame( 0, (int) $post->post_parent );
		$this->assertNotSame( 'en', pll_get_post_language( $post->ID ) );

		clean_post_cache( $post->ID );
		$stored = get_post( $post->ID );
		$this->assertSame( 'auto-draft', $stored->post_status );
		$this->assertNotSame( 'cfpll-source-slug', $stored->post_name );
		$this->assertSame( (string) $translator, (string) $stored->post_author );
		$this->assertNotSame( '2020-01-02 03:04:05', $stored->post_date );
		$this->assertSame( 0, (int) $stored->post_parent );
	}

	/**
	 * @spec DUP-07
	 */
	public function test_after_duplicate_fires_once_with_ids_and_language(): void {
		$this->boot_dup();
		$this->assert_dup_booted();
		$this->login();
		$source = $this->source();

		// The block editor screen applies the filter more than once.
		$post = $this->new_translation( $source, 'fr', null, null, 3 );

		$this->assertSame( 'Source title', $post->post_title );
		$this->assertSame( 'Source excerpt', $post->post_excerpt );
		$this->assertSame( array( array( $source, $post->ID, 'fr' ) ), $this->duplicated );
	}

	/**
	 * @spec DUP-07
	 */
	public function test_after_duplicate_does_not_fire_without_a_new_translation_request(): void {
		$this->boot_dup();
		$this->assert_dup_booted();
		$this->login();

		$GLOBALS['pagenow']   = 'post-new.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- simulates the request.
		$GLOBALS['post_type'] = 'post'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- simulates the request.
		$post                 = get_default_post_to_edit( 'post', true );
		$GLOBALS['post']      = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- simulates the request.
		apply_filters( 'use_block_editor_for_post', true, $post );

		$this->assertSame( '', $post->post_title );
		$this->assertSame( array(), $this->duplicated );
	}

	/**
	 * @spec DUP-11
	 */
	public function test_custom_translated_post_type_is_duplicated(): void {
		$this->boot_dup();
		$this->assert_dup_booted();
		$this->login();
		$this->assertTrue( pll_is_translated_post_type( self::$book ) );
		$source = $this->source( array( 'post_type' => self::$book ) );

		$post = $this->new_translation( $source );

		$this->assertSame( self::$book, $post->post_type );
		$this->assertSame( 'Source title', $post->post_title );
		$this->assertSame( 'Source excerpt', $post->post_excerpt );
		$this->assertCount( 1, $this->duplicated );
	}

	/**
	 * @spec DUP-11
	 */
	public function test_untranslated_post_type_missing_and_trashed_sources_are_not_duplicated(): void {
		$this->boot_dup();
		$this->assert_dup_booted();
		$this->login();

		// Positive path first.
		$this->assertSame( 'Source title', $this->new_translation( $this->source() )->post_title );
		$this->duplicated = array();

		$this->assertFalse( pll_is_translated_post_type( self::$memo ) );
		$memo = self::factory()->post->create(
			array(
				'post_type'    => self::$memo,
				'post_status'  => 'publish',
				'post_title'   => 'Memo',
				'post_content' => 'Memo content',
			)
		);
		$this->assert_empty_fields( $this->new_translation( $memo, 'fr', self::$memo ) );

		$missing = $this->source();
		wp_delete_post( $missing, true );
		$this->assert_empty_fields( $this->new_translation( $missing, 'fr', 'post' ) );

		$trashed = $this->source();
		wp_trash_post( $trashed );
		$this->assert_empty_fields( $this->new_translation( $trashed, 'fr', 'post' ) );

		$this->assertSame( array(), $this->duplicated );
	}
}
