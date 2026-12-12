<?php
/**
 * Tests the BLK module on duplicated content (docs/specs/block-ids.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Tests\Fixtures\BlkSite;
use WP_UnitTestCase;

/**
 * Each copy is DUP's "+" request for fr, with DUP on; the source content is stored as is.
 */
class BlkContentTest extends WP_UnitTestCase {

	use BlkSite;

	/**
	 * Languages, Polylang's objects, pretty permalinks and an administrator.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_blk_site();
	}

	/**
	 * Restores Polylang and the request.
	 */
	public function tear_down(): void {
		$this->tear_down_blk_site();
		parent::tear_down();
	}

	/**
	 * Cases of the Fixtures table of docs/specs/block-ids.md.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function fixture_cases(): array {
		$cases = array();
		foreach ( array( 'nav-link-post', 'nav-link-taxonomy', 'nav-link-custom-url', 'nav-link-untranslated-type', 'submenu', 'untranslated', 'nested-navigation', 'reusable-block', 'dup-and-acf-attributes', 'untouched' ) as $case ) {
			$cases[ $case ] = array( $case );
		}
		return $cases;
	}

	/**
	 * Placeholders: see BlkSite::resolve_placeholders(). Every case but `untouched` holds one link to the
	 * translated page N that must change, so a case whose other links must stay unchanged also fails
	 * when the module does nothing.
	 *
	 * @dataProvider fixture_cases
	 * @spec BLK-01 BLK-02 BLK-03 BLK-04 BLK-05 BLK-06 BLK-09 BLK-10 BLK-17
	 * @group pending
	 *
	 * @param string $name Case name.
	 */
	public function test_fixture( string $name ): void {
		$this->boot_blk();
		$this->assert_blk_booted();
		list( $input, $expected ) = self::blk_fixture( $name );
		$map                      = $this->resolve_placeholders( $input . $expected );

		$content = $this->copy_content( strtr( $input, $map ) );

		$this->assertSame( strtr( $expected, $map ), $content );
	}

	/**
	 * The mapped `id` stays a JSON number, and a numeric string `id` is written as the number core
	 * writes (decision 6).
	 *
	 * @spec BLK-01
	 * @group pending
	 */
	public function test_mapped_ids_are_json_numbers(): void {
		$this->boot_blk();
		$this->assert_blk_booted();
		$map = $this->resolve_placeholders( '{{post:page_n:fr}}' );
		$n   = (int) $map['{{post:page_n}}'];
		$fr  = (int) $map['{{post:page_n:fr}}'];
		$url = (string) get_permalink( $n );
		$as  = '<!-- wp:navigation-link {"label":"Link","type":"page","kind":"post-type","id":"' . $n . '","url":"' . self::json_string( $url ) . '"} /-->';

		$content = $this->copy_content( self::nav_link( $n, $url ) . "\n" . $as );

		$expected = self::nav_link( $fr, (string) get_permalink( $fr ) );
		$this->assertSame( $expected . "\n" . $expected, $content );
		$this->assertStringContainsString( '"id":' . $fr . ',', $content );
	}

	/**
	 * Media blocks are left to DUP: with Polylang's media support on and off, the output with the module
	 * on equals DUP's alone, except for the one navigation link, which only the module maps.
	 *
	 * @spec BLK-07
	 * @group pending
	 */
	public function test_media_blocks_are_left_to_dup(): void {
		$dir   = dirname( __DIR__, 2 ) . '/fixtures/dup/';
		$media = '';
		foreach ( array( 'image', 'gallery', 'cover-media-text', 'file-video-audio' ) as $case ) {
			$media .= (string) file_get_contents( $dir . $case . '.input.html' ) . "\n"; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local fixture.
		}
		$map  = $this->resolve_placeholders( $media . '{{media:a:fr}} {{media:c:fr}} {{media:e:fr}} {{post:page_n:fr}}' );
		$link = '<!-- wp:navigation-link {"label":"About","type":"page","kind":"post-type","id":{{post:page_n}},"url":"{{url:page_n}}"} /-->';
		$to   = '<!-- wp:navigation-link {"label":"About","type":"page","kind":"post-type","id":{{post:page_n:fr}},"url":"{{url:page_n:fr}}"} /-->';
		$src  = strtr( $media . $link . "\n", $map );

		foreach ( array( true, false ) as $media_support ) {
			PLL()->options['media_support'] = $media_support;
			PLL()->model->clean_languages_cache();
			$dup_only = self::with_hooks_restored(
				function () use ( $src ) {
					$this->boot_blk( false );
					$this->assert_blk_registered_not_booted();
					return $this->copy_content( $src );
				}
			);
			$with_blk = self::with_hooks_restored(
				function () use ( $src ) {
					$this->boot_blk();
					$this->assert_blk_booted();
					return $this->copy_content( $src );
				}
			);

			$label = $media_support ? 'media support on' : 'media support off';
			$this->assertStringContainsString( strtr( $link, $map ), $dup_only, "Control ({$label}): DUP alone leaves the navigation link." );
			$this->assertSame( str_replace( strtr( $link, $map ), strtr( $to, $map ), $dup_only ), $with_blk, $label );
		}
	}

	/**
	 * A link whose `id` is already the fr object is unchanged; the link to N in the same copy maps.
	 *
	 * @spec BLK-08
	 * @group pending
	 */
	public function test_an_id_already_in_the_target_language_is_unchanged(): void {
		$this->boot_blk();
		$this->assert_blk_booted();
		$map = $this->resolve_placeholders( '{{post:page_n:fr}}' );
		$n   = (int) $map['{{post:page_n}}'];
		$fr  = (int) $map['{{post:page_n:fr}}'];
		$this->assertSame( $fr, pll_get_post( $fr, 'fr' ), 'Fixture: pll_get_post() of a fr page in fr is the page itself.' );
		$already = self::nav_link( $fr, (string) get_permalink( $fr ) );

		$content = $this->copy_content( $already . "\n" . self::nav_link( $n, (string) get_permalink( $n ) ) );

		$this->assertSame( $already . "\n" . self::nav_link( $fr, (string) get_permalink( $fr ) ), $content );
	}

	/**
	 * The `ref` is DUP's to map; no post but the new translation is written: R, R_fr and N keep their
	 * content and `post_modified`, which are set in the past so a write in the same second shows.
	 *
	 * @spec BLK-10
	 * @group pending
	 */
	public function test_a_reusable_block_is_not_written(): void {
		global $wpdb;
		$this->boot_blk();
		$this->assert_blk_booted();
		$map  = $this->resolve_placeholders( '{{post:pattern_r:fr}} {{post:page_n:fr}}' );
		$r    = (int) $map['{{post:pattern_r}}'];
		$r_fr = (int) $map['{{post:pattern_r:fr}}'];
		$n    = (int) $map['{{post:page_n}}'];
		$fr   = (int) $map['{{post:page_n:fr}}'];
		$link = self::nav_link( $n, (string) get_permalink( $n ) );
		foreach ( array( $r, $r_fr, $n ) as $id ) {
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->posts,
				array(
					'post_content'      => $link,
					'post_modified'     => '2020-01-01 00:00:00',
					'post_modified_gmt' => '2020-01-01 00:00:00',
				),
				array( 'ID' => $id )
			);
			clean_post_cache( $id );
		}
		$before = array_map( static fn( $id ) => get_post( $id )->to_array(), array( $r, $r_fr, $n ) );

		$content = $this->copy_content( '<!-- wp:block {"ref":' . $r . '} /-->' . "\n" . $link );

		$this->assertSame( '<!-- wp:block {"ref":' . $r_fr . '} /-->' . "\n" . self::nav_link( $fr, (string) get_permalink( $fr ) ), $content, 'Control: the direct link is mapped in the same copy.' );
		foreach ( array( $r, $r_fr, $n ) as $i => $id ) {
			clean_post_cache( $id );
			$this->assertSame( $before[ $i ], get_post( $id )->to_array(), "Post {$id} was written." );
		}
	}

	/**
	 * A reusable block whose content refers back to the source does not loop.
	 *
	 * @spec BLK-11
	 * @group pending
	 */
	public function test_a_ref_loop_finishes_in_one_pass(): void {
		global $wpdb;
		$this->boot_blk();
		$this->assert_blk_booted();
		$map    = $this->resolve_placeholders( '{{post:pattern_r}} {{post:page_n:fr}}' );
		$r      = (int) $map['{{post:pattern_r}}'];
		$n      = (int) $map['{{post:page_n}}'];
		$fr     = (int) $map['{{post:page_n:fr}}'];
		$source = $this->source_with_content( '<!-- wp:block {"ref":' . $r . '} /-->' . "\n" . self::nav_link( $n, (string) get_permalink( $n ) ) );
		$wpdb->update( $wpdb->posts, array( 'post_content' => '<!-- wp:block {"ref":' . $source . '} /-->' ), array( 'ID' => $r ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_post_cache( $r );

		$content = $this->new_translation( $source )->post_content;

		$this->assertSame( '<!-- wp:block {"ref":' . $r . '} /-->' . "\n" . self::nav_link( $fr, (string) get_permalink( $fr ) ), $content );
	}

	/**
	 * An add-on's callback at priority 10 (and at 6) sees the mapped IDs; one at 4 sees the source IDs,
	 * which pins the module's callback at priority 5.
	 *
	 * @spec BLK-16
	 * @group pending
	 * @group coexistence
	 */
	public function test_add_ons_after_priority_5_see_mapped_content(): void {
		$this->boot_blk();
		$this->assert_blk_booted();
		$map    = $this->resolve_placeholders( '{{post:page_n:fr}} {{term:c:fr}}' );
		$n      = (int) $map['{{post:page_n}}'];
		$c      = (int) $map['{{term:c}}'];
		$source = self::nav_link( $n, (string) get_permalink( $n ) ) . "\n" . self::nav_link( $c, (string) get_term_link( $c ), 'taxonomy', 'category' );
		$mapped = self::nav_link( (int) $map['{{post:page_n:fr}}'], (string) get_permalink( (int) $map['{{post:page_n:fr}}'] ) ) . "\n"
			. self::nav_link( (int) $map['{{term:c:fr}}'], (string) get_term_link( (int) $map['{{term:c:fr}}'] ), 'taxonomy', 'category' );
		$seen   = array();
		foreach ( array( 4, 6, 10 ) as $priority ) {
			add_filter(
				'cfpll_duplicate_field',
				static function ( $value, $field = '' ) use ( &$seen, $priority ) {
					if ( 'post_content' === $field ) {
						$seen[ $priority ] = $value;
					}
					return $value;
				},
				$priority,
				2
			);
		}

		$this->copy_content( $source );

		$this->assertSame( $source, $seen[4] ?? null, 'Priority 4 sees the source IDs.' );
		$this->assertSame( $mapped, $seen[6] ?? null, 'Priority 6 sees the mapped IDs.' );
		$this->assertSame( $mapped, $seen[10] ?? null, 'Priority 10 sees the mapped IDs.' );
	}

	/**
	 * Control of BLK-17: the `untouched` case with one valid link to N added maps that link and
	 * nothing else.
	 *
	 * @spec BLK-17
	 * @group pending
	 */
	public function test_untouched_content_with_one_valid_link_maps_only_that_link(): void {
		$this->boot_blk();
		$this->assert_blk_booted();
		list( $input ) = self::blk_fixture( 'untouched' );
		$link          = '<!-- wp:navigation-link {"label":"About","type":"page","kind":"post-type","id":{{post:page_n}},"url":"{{url:page_n}}"} /-->';
		$to            = '<!-- wp:navigation-link {"label":"About","type":"page","kind":"post-type","id":{{post:page_n:fr}},"url":"{{url:page_n:fr}}"} /-->';
		$map           = $this->resolve_placeholders( $input . $to );

		$content = $this->copy_content( strtr( $input . $link, $map ) );

		$this->assertSame( strtr( $input . $to, $map ), $content );
	}

	/**
	 * Content larger than 1 MB is copied, and a link at its very end is mapped.
	 *
	 * @spec BLK-19
	 * @group pending
	 */
	public function test_large_content_is_copied(): void {
		$this->boot_blk();
		$this->assert_blk_booted();
		$map     = $this->resolve_placeholders( '{{post:page_n:fr}}' );
		$n       = (int) $map['{{post:page_n}}'];
		$fr      = (int) $map['{{post:page_n:fr}}'];
		$block   = "<!-- wp:paragraph -->\n<p>" . str_repeat( 'Lorem ipsum dolor sit amet. ', 40 ) . "</p>\n<!-- /wp:paragraph -->\n\n";
		$padding = str_repeat( $block, (int) ceil( 1100000 / strlen( $block ) ) );
		$this->assertGreaterThan( 1048576, strlen( $padding ) );

		$content = $this->copy_content( $padding . self::nav_link( $n, (string) get_permalink( $n ) ) );

		$this->assertSame( $padding . self::nav_link( $fr, (string) get_permalink( $fr ) ), $content );
	}
}
