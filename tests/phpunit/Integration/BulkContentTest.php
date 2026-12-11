<?php
/**
 * Tests what BULK copies into a new translation (docs/specs/bulk.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Tests\Fixtures\BulkSite;
use WP_UnitTestCase;

/**
 * Content is compared with the DUP fixtures `image` and `image-untranslated`, so BULK and DUP share one translator.
 */
class BulkContentTest extends WP_UnitTestCase {

	use BulkSite;

	/**
	 * Languages and Polylang's objects.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_bulk_site();
	}

	/**
	 * Restores Polylang.
	 */
	public function tear_down(): void {
		$this->tear_down_bulk_site();
		parent::tear_down();
	}

	/**
	 * @spec BULK-04
	 * @group pending
	 */
	public function test_title_and_excerpt_are_copied(): void {
		$p = $this->make_post( 'en', array( 'post_title' => 'Chair &amp; "table" \\ 椅子' ) );
		$this->boot_bulk();
		$this->assert_bulk_booted();
		$this->login();
		$source = $this->fresh( $p );

		$this->run_bulk( array( $p ) );

		foreach ( array( 'fr', 'ne' ) as $lang ) {
			$new = $this->fresh( $this->group_of( $p )[ $lang ] );
			$this->assertSame( $source->post_title, $new->post_title );
			$this->assertSame( $source->post_excerpt, $new->post_excerpt );
		}
	}

	/**
	 * The DUP fixtures run through the bulk path (spec, "Fixtures"). Placeholders as in DupContentTest:
	 * `{{media:a}}` and `{{post:p}}` are source IDs, `{{media:a:fr}}` and `{{post:p:fr}}` their French
	 * translations, `{{url:p}}` and `{{url:p:fr}}` permalinks. The French translation holds the case's
	 * expected output, the Nepali one (nothing is translated into ne) holds its input.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function fixture_cases(): array {
		$cases = array();
		foreach ( array( 'image', 'image-untranslated', 'links' ) as $case ) {
			$cases[ $case ] = array( $case );
		}
		return $cases;
	}

	/**
	 * @dataProvider fixture_cases
	 * @spec BULK-04
	 * @group pending
	 *
	 * @param string $name Case name.
	 */
	public function test_fixture( string $name ): void {
		$this->set_permalink_structure( '/%postname%/' );
		$this->boot_bulk();
		$this->assert_bulk_booted();
		$this->login();

		$dir      = dirname( __DIR__, 2 ) . '/fixtures/dup/';
		$input    = (string) file_get_contents( $dir . $name . '.input.html' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local fixture.
		$expected = (string) file_get_contents( $dir . $name . '.expected.html' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local fixture.
		$map      = $this->resolve_placeholders( $input . $expected );

		$source = $this->make_post( 'en', wp_slash( array( 'post_content' => strtr( $input, $map ) ) ) );
		$this->run_bulk( array( $source ) );

		$group = $this->group_of( $source );
		$this->assertArrayHasKey( 'fr', $group, 'Control: the bulk action made the translation.' );
		$this->assertSame( strtr( $expected, $map ), $this->fresh( $group['fr'] )->post_content );
		$this->assertSame( strtr( $input, $map ), $this->fresh( $group['ne'] )->post_content );
	}

	/**
	 * Creates the items a case refers to and returns placeholder => value. An item gets a French
	 * translation only when the case refers to it with `:fr`.
	 *
	 * @param string $text Input and expected text of a case.
	 * @return array<string, string>
	 */
	private function resolve_placeholders( string $text ): array {
		preg_match_all( '/\{\{(media|post|url):([a-z0-9_]+)(:fr)?\}\}/', $text, $m, PREG_SET_ORDER );
		$translated = array();
		$names      = array();
		foreach ( $m as $match ) {
			$kind                        = 'media' === $match[1] ? 'media' : 'post';
			$names[ $kind ][ $match[2] ] = true;
			if ( ! empty( $match[3] ) ) {
				$translated[ $kind ][ $match[2] ] = true;
			}
		}

		$map = array();
		foreach ( array_keys( $names['media'] ?? array() ) as $item ) {
			$en = $this->make_image( 'en' );

			$map[ '{{media:' . $item . '}}' ] = (string) $en;
			if ( ! empty( $translated['media'][ $item ] ) ) {
				$fr = $this->make_image( 'fr' );
				$this->link_group(
					array(
						'en' => $en,
						'fr' => $fr,
					)
				);
				$map[ '{{media:' . $item . ':fr}}' ] = (string) $fr;
			}
		}
		foreach ( array_keys( $names['post'] ?? array() ) as $item ) {
			$args = array(
				'post_status' => 'publish',
				'post_name'   => 'cfpll-' . str_replace( '_', '-', $item ),
			);
			$en   = $this->make_post( 'en', $args );

			$map[ '{{post:' . $item . '}}' ] = (string) $en;
			$map[ '{{url:' . $item . '}}' ]  = (string) get_permalink( $en );
			if ( ! empty( $translated['post'][ $item ] ) ) {
				$fr = $this->make_post( 'fr', array_merge( $args, array( 'post_name' => $args['post_name'] . '-fr' ) ) );
				$this->link_group(
					array(
						'en' => $en,
						'fr' => $fr,
					)
				);
				$map[ '{{post:' . $item . ':fr}}' ] = (string) $fr;
				$map[ '{{url:' . $item . ':fr}}' ]  = (string) get_permalink( $fr );
			}
		}
		return $map;
	}

	/**
	 * @spec BULK-05
	 * @group pending
	 */
	public function test_without_copy_content_only_the_title_is_copied(): void {
		$p = $this->make_post( 'en' );
		$this->boot_bulk( true, array( 'copy_content' => false ) );
		$this->assert_bulk_booted();
		$this->login();

		$this->run_bulk( array( $p ) );

		$new = $this->fresh( $this->group_of( $p )['fr'] );
		$this->assertSame( 'Chair', $new->post_title );
		$this->assertSame( '', $new->post_content );
		$this->assertSame( '', $new->post_excerpt );
	}

	/**
	 * @spec BULK-06
	 * @group pending
	 */
	public function test_slug_author_and_status_are_never_taken_from_the_source(): void {
		$other = self::factory()->user->create( array( 'role' => 'editor' ) );
		$p     = $this->make_post(
			'en',
			array(
				'post_author' => $other,
				'post_name'   => 'the-source-slug',
				'post_status' => 'publish',
			)
		);
		$this->boot_bulk();
		$this->assert_bulk_booted();
		$admin = $this->login();

		$this->run_bulk( array( $p ) );

		$new = $this->fresh( $this->group_of( $p )['fr'] );
		$this->assertSame( 'draft', $new->post_status );
		$this->assertSame( (string) $admin, (string) $new->post_author );
		$this->assertNotSame( 'the-source-slug', $new->post_name );
	}

	/**
	 * @spec BULK-16
	 * @group pending
	 */
	public function test_each_field_passes_through_cfpll_duplicate_field(): void {
		$p = $this->make_post( 'en' );
		$this->boot_bulk();
		$this->assert_bulk_booted();
		$this->login();
		$seen = array();
		add_filter(
			'cfpll_duplicate_field',
			static function ( $value, $field, $source_id, $target_id, $lang ) use ( &$seen ) {
				$seen[] = array( $field, $source_id, $target_id, $lang );
				return 'post_title' === $field ? '[' . $lang . '] ' . $value : $value;
			},
			10,
			5
		);

		$this->run_bulk( array( $p ) );

		$fr = $this->group_of( $p )['fr'];
		$this->assertSame( '[fr] Chair', $this->fresh( $fr )->post_title );
		$this->assertContains( array( 'post_content', $p, $fr, 'fr' ), $seen );
		$this->assertContains( array( 'post_excerpt', $p, $fr, 'fr' ), $seen );
		$this->assertCount( 6, $seen, 'Three fields, two languages.' );
	}

	/**
	 * @spec BULK-16
	 * @group pending
	 */
	public function test_a_post_whose_three_fields_end_up_empty_is_skipped(): void {
		$p = $this->make_post(
			'en',
			array(
				'post_title'   => 'Chair',
				'post_content' => '',
				'post_excerpt' => '',
			)
		);
		$this->boot_bulk();
		$this->assert_bulk_booted();
		$this->login();
		add_filter( 'cfpll_duplicate_field', '__return_empty_string' );

		$location = $this->run_bulk( array( $p ) );

		$this->assertSame( '0', $this->arg( $location, 'cfpll_bulk_created' ) );
		$this->assertSame( '1', $this->arg( $location, 'cfpll_bulk_skipped' ) );
		$this->assertSame( array( 'en' => $p ), $this->group_of( $p ) );
	}
}
