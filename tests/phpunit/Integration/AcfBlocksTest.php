<?php
/**
 * Tests the block IDs the ACF module maps in duplicated content (docs/specs/acf.md, ACF-09 to ACF-11).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Tests\Fixtures\AcfSite;
use WP_UnitTestCase;

/**
 * DUP duplicates the content of a source post into a new fr translation ("+" request) with the ACF module
 * on; the fixtures of tests/fixtures/acf/ are the source content and the expected content.
 */
class AcfBlocksTest extends WP_UnitTestCase {

	use AcfSite;

	/**
	 * Languages and Polylang's sync objects, as an administrator.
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
	 * Cases of the Fixtures table of docs/specs/acf.md.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function fixture_cases(): array {
		$cases = array();
		foreach ( array( 'acf-block-image', 'acf-block-relational', 'acf-block-nested', 'acf-block-repeater', 'acf-block-flexible', 'acf-block-key-format', 'query-legacy', 'query-include-exclude', 'latest-posts', 'page-list', 'untouched' ) as $case ) {
			$cases[ $case ] = array( $case );
		}
		return $cases;
	}

	/**
	 * Placeholders: `{{media:x}}`, `{{post:x}}` and `{{term:x}}` are English IDs; `:fr` after the name is
	 * the French translation. Every item has a French translation unless its name is `u` or ends with
	 * `_u`. A post whose name starts with `page` is a page; a term whose name starts with `tag` is a tag,
	 * any other a category. The ACF block `acf/probe` is registered and the spec's field group gives the
	 * field keys their types. The source content is stored as is: SCF's own `content_save_pre` callback
	 * would rewrite ACF block data on insert.
	 *
	 * @dataProvider fixture_cases
	 * @spec ACF-09 ACF-10 ACF-11
	 * @group scf
	 *
	 * @param string $name Case name.
	 */
	public function test_fixture( string $name ): void {
		$this->register_field_group();
		$this->register_probe_block();
		$this->boot_acf( true, array( 'dup' => true ) );
		$this->assert_acf_booted();

		$dir      = dirname( __DIR__, 2 ) . '/fixtures/acf/';
		$input    = (string) file_get_contents( $dir . $name . '.input.html' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local fixture.
		$expected = (string) file_get_contents( $dir . $name . '.expected.html' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local fixture.
		$map      = $this->resolve_placeholders( $input . $expected );

		$source = $this->source_with_content( strtr( $input, $map ) );

		$post = $this->new_translation( $source );

		$this->assertSame( strtr( $expected, $map ), $post->post_content );
	}

	/**
	 * A `cfpll_duplicate_field` callback at priority 10 receives the content with the IDs already mapped.
	 *
	 * @spec ACF-11
	 */
	public function test_a_callback_at_priority_10_receives_mapped_content(): void {
		$this->boot_acf( true, array( 'dup' => true ) );
		$this->assert_acf_booted();
		$map     = $this->resolve_placeholders( '{{term:c}} {{term:c:fr}}' );
		$content = '<!-- wp:query {"queryId":1,"query":{"perPage":3,"postType":"post","taxQuery":{"category":[' . $map['{{term:c}}'] . ']}}} -->' . "\n"
			. '<div class="wp-block-query"></div>' . "\n" . '<!-- /wp:query -->';

		$seen = null;
		add_filter(
			'cfpll_duplicate_field',
			static function ( $value, $field = '' ) use ( &$seen ) {
				if ( 'post_content' === $field ) {
					$seen = $value;
				}
				return $value;
			},
			10,
			2
		);

		$this->new_translation( $this->source_with_content( $content ) );

		$this->assertSame( str_replace( '[' . $map['{{term:c}}'] . ']', '[' . $map['{{term:c:fr}}'] . ']', $content ), $seen );
	}

	/**
	 * A broken ACF block opener does not stop the valid ACF block after it from being mapped, nor a broken
	 * `core/query` opener the valid query block after it. The broken openers are copied byte for byte.
	 * Control: the valid blocks alone map the same way.
	 *
	 * @spec ACF-25
	 * @group pending
	 * @group scf
	 */
	public function test_blocks_after_a_broken_opener_are_mapped(): void {
		$this->register_field_group();
		$this->register_probe_block();
		$this->boot_acf( true, array( 'dup' => true ) );
		$this->assert_acf_booted();
		$map = $this->resolve_placeholders( '{{media:a}} {{media:a:fr}} {{term:c}} {{term:c:fr}}' );

		$broken_probe = '<!-- wp:acf/probe {"name":"acf/probe","data":{"hero":' . $map['{{media:a}}'] . ',"_hero": -->' . "\n"
			. "<p>Broken</p>\n<!-- /wp:acf/probe -->\n\n";
		$broken_query = '<!-- wp:query {"queryId":2,"query":{"taxQuery":{"category":[' . $map['{{term:c}}'] . '] -->' . "\n"
			. "<div class=\"wp-block-query\"></div>\n<!-- /wp:query -->\n\n";
		$probe        = static function ( string $media ): string {
			return '<!-- wp:acf/probe {"name":"acf/probe","data":{"hero":' . $media . ',"_hero":"field_hero"},"mode":"preview"} /-->' . "\n\n";
		};
		$query        = static function ( string $term ): string {
			return '<!-- wp:query {"queryId":1,"query":{"perPage":3,"postType":"post","taxQuery":{"category":[' . $term . ']}}} -->' . "\n"
				. '<div class="wp-block-query"></div>' . "\n" . '<!-- /wp:query -->';
		};
		$a            = $map['{{media:a}}'];
		$a_fr         = $map['{{media:a:fr}}'];
		$c            = $map['{{term:c}}'];
		$c_fr         = $map['{{term:c:fr}}'];

		$alone = $this->new_translation( $this->source_with_content( $probe( $a ) . $query( $c ) ) );
		$this->assertSame( $probe( $a_fr ) . $query( $c_fr ), $alone->post_content, 'Control: the valid blocks alone are mapped.' );

		$post = $this->new_translation( $this->source_with_content( $broken_probe . $probe( $a ) . $broken_query . $query( $c ) ) );

		$this->assertSame( $broken_probe . $probe( $a_fr ) . $broken_query . $query( $c_fr ), $post->post_content );
	}

	/**
	 * The ACF block of the fixtures, rendered as nothing.
	 */
	private function register_probe_block(): void {
		if ( ! acf_has_block_type( 'acf/probe' ) ) {
			acf_register_block_type(
				array(
					'name'            => 'probe',
					'title'           => 'Probe',
					'render_callback' => '__return_empty_string',
				)
			);
		}
		$this->assertTrue( acf_has_block_type( 'acf/probe' ), 'Fixture: acf/probe is not registered.' );
		$this->assertFalse( acf_has_block_type( 'acf/other' ), 'Fixture: acf/other must stay unregistered.' );
	}

	/**
	 * A published English post whose content is stored byte for byte, without any save filter.
	 *
	 * @param string $content Post content.
	 */
	private function source_with_content( string $content ): int {
		global $wpdb;
		$id = $this->make_post( 'en', array( 'post_status' => 'publish' ) );
		$wpdb->update( $wpdb->posts, array( 'post_content' => $content ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_post_cache( $id );
		$this->assertSame( $content, get_post_field( 'post_content', $id, 'raw' ), 'Fixture: the content was not stored as is.' );
		return $id;
	}

	/**
	 * Creates the items a case refers to and returns placeholder => ID.
	 *
	 * @param string $text Input and expected text of a case.
	 * @return array<string, string>
	 */
	private function resolve_placeholders( string $text ): array {
		preg_match_all( '/\{\{(media|post|term):([a-z0-9_]+)(?::fr)?\}\}/', $text, $m, PREG_SET_ORDER );
		$map = array();
		foreach ( $m as $match ) {
			list( , $kind, $name ) = $match;
			if ( isset( $map[ '{{' . $kind . ':' . $name . '}}' ] ) ) {
				continue;
			}
			$translated = 'u' !== $name && ! str_ends_with( $name, '_u' );
			$pair       = array();
			foreach ( $translated ? array( 'en', 'fr' ) : array( 'en' ) as $lang ) {
				if ( 'media' === $kind ) {
					$pair[ $lang ] = $this->make_attachment( $lang );
				} elseif ( 'post' === $kind ) {
					$pair[ $lang ] = $this->make_post(
						$lang,
						array(
							'post_type'   => str_starts_with( $name, 'page' ) ? 'page' : 'post',
							'post_status' => 'publish',
						)
					);
				} else {
					$pair[ $lang ] = self::factory()->term->create(
						array(
							'taxonomy' => str_starts_with( $name, 'tag' ) ? 'post_tag' : 'category',
							'name'     => $name . ' ' . $lang,
						)
					);
					pll_set_term_language( $pair[ $lang ], $lang );
				}
			}
			if ( $translated ) {
				if ( 'term' === $kind ) {
					pll_save_term_translations( $pair );
				} else {
					$this->link( $pair );
				}
				$map[ '{{' . $kind . ':' . $name . ':fr}}' ] = (string) $pair['fr'];
			}
			$map[ '{{' . $kind . ':' . $name . '}}' ] = (string) $pair['en'];
		}
		return $map;
	}
}
