<?php
/**
 * Tests shared slugs (docs/specs/slug-share.md): translations keep the same slug.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Options;
use CompanionForPolylang\Tests\Fixtures\SlugSite;
use WP_UnitTestCase;

/**
 * Slug uniqueness with `cfpll_settings[slug][share_slugs]` on and off.
 *
 * A post gets its language before its slug is saved: it is created with a placeholder slug, given
 * its language and translations, then saved with the slug under test, as in the editor, where the
 * draft already has its language when it is published. (A post with no language is treated as
 * unique, see the spec's edge cases.) A term's language is known while it is inserted through
 * Polylang's `pll_inserted_term_language` filter, as on Polylang's term form.
 *
 * Every test first asserts that a slug is kept (no `-2`, no `-<lang>`), which only holds once
 * sharing exists, before any assertion that also holds without it.
 */
class SlugShareTest extends WP_UnitTestCase {

	use SlugSite;

	/**
	 * Copies of the registered hooks taken before the module booted; see reboot().
	 *
	 * @var array<string, \WP_Hook>|null
	 */
	private ?array $hooks_before_boot = null;

	/**
	 * Builds the fixture site.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->slug_set_up();
	}

	/**
	 * Undoes the fixture.
	 */
	public function tear_down(): void {
		$this->hooks_before_boot = null;
		$this->slug_tear_down();
		parent::tear_down();
	}

	/**
	 * Post types whose slugs may be shared.
	 *
	 * @return array<string, array{string}>
	 */
	public static function post_types(): array {
		return array(
			'page'    => array( 'page' ),
			'product' => array( 'product' ),
		);
	}

	/**
	 * Stores `share_slugs` in the SLUG settings. Off removes the key: an absent key means off.
	 *
	 * @param bool $on Share slugs.
	 */
	private function set_share( bool $on ): void {
		$stored = get_option( Options::OPTION_NAME );
		$stored = is_array( $stored ) ? $stored : array();
		$slug   = isset( $stored['slug'] ) && is_array( $stored['slug'] ) ? $stored['slug'] : $this->slug_default_settings();
		if ( $on ) {
			$slug['share_slugs'] = true;
		} else {
			unset( $slug['share_slugs'] );
		}
		$stored['slug'] = $slug;
		update_option( Options::OPTION_NAME, $stored );
	}

	/**
	 * Boots the module with `share_slugs` on or off, as a new request would. Hooks the module added
	 * on an earlier boot in this test are removed first, so only the new boot's hooks run.
	 *
	 * @param bool $share Share slugs.
	 */
	private function reboot( bool $share ): void {
		if ( null === $this->hooks_before_boot ) {
			$this->hooks_before_boot = array();
			foreach ( $GLOBALS['wp_filter'] as $hook_name => $hook ) {
				$this->hooks_before_boot[ $hook_name ] = clone $hook;
			}
		} else {
			$GLOBALS['wp_filter'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restores the snapshot, as WP_UnitTestCase does.
			foreach ( $this->hooks_before_boot as $hook_name => $hook ) {
				$GLOBALS['wp_filter'][ $hook_name ] = clone $hook; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			}
		}
		$this->set_share( $share );
		$this->slug_boot();
	}

	/**
	 * Creates a published post in a language and returns its id. Its slug is a placeholder until
	 * save_slug(); `$translations` (language slug => post id) are linked to it.
	 *
	 * @param string             $type         Post type.
	 * @param string             $lang         Language slug.
	 * @param array<string, int> $translations Existing translations.
	 */
	private function post_in( string $type, string $lang, array $translations = array() ): int {
		$id = self::factory()->post->create(
			array(
				'post_type'   => $type,
				'post_name'   => 'placeholder-' . $lang . '-' . wp_generate_password( 8, false ),
				'post_title'  => ucfirst( $type ) . ' ' . $lang,
				'post_status' => 'publish',
			)
		);
		pll_set_post_language( $id, $lang );
		if ( array() !== $translations ) {
			pll_save_post_translations( array_merge( $translations, array( $lang => $id ) ) );
		}
		$this->assertSame( $lang, pll_get_post_language( $id ), "fixture: post in {$lang}" );
		return $id;
	}

	/**
	 * Saves a post with a slug and returns the slug WordPress stored.
	 *
	 * @param int    $id   Post id.
	 * @param string $slug Requested slug.
	 */
	private function save_slug( int $id, string $slug ): string {
		$result = wp_update_post(
			array(
				'ID'        => $id,
				'post_name' => $slug,
			),
			true
		);
		$this->assertSame( $id, $result, 'the post is saved' );
		clean_post_cache( $id );
		return (string) get_post_field( 'post_name', $id );
	}

	/**
	 * Inserts a `product_cat` term in a language, with the language known during the insert, and
	 * returns its id.
	 *
	 * @param string $name Term name.
	 * @param string $slug Requested slug.
	 * @param string $lang Language slug.
	 */
	private function term_in( string $name, string $slug, string $lang ): int {
		$language = PLL()->model->get_language( $lang );
		$this->assertInstanceOf( \PLL_Language::class, $language, "fixture: language {$lang}" );

		// What Polylang's term form tells PLL_Term_Slug (PLL_Admin_Filters_Term::get_inserted_term_language()).
		$known = static function ( $found ) use ( $language ) {
			return $found instanceof \PLL_Language ? $found : $language;
		};
		add_filter( 'pll_inserted_term_language', $known, 5 );
		$term = wp_insert_term( $name, 'product_cat', array( 'slug' => $slug ) );
		remove_filter( 'pll_inserted_term_language', $known, 5 );

		$this->assertIsArray( $term, 'the term is inserted' );
		$id = (int) $term['term_id'];
		pll_set_term_language( $id, $lang );
		$this->assertSame( $lang, pll_get_term_language( $id ), "fixture: term in {$lang}" );
		return $id;
	}

	/**
	 * The stored slug of a `product_cat` term.
	 *
	 * @param int $id Term id.
	 */
	private function term_slug( int $id ): string {
		clean_term_cache( $id, 'product_cat' );
		$term = get_term( $id, 'product_cat' );
		$this->assertInstanceOf( \WP_Term::class, $term );
		return $term->slug;
	}

	/**
	 * Saves an English post and its French translation with the same slug; returns the French
	 * post's stored slug and the ids.
	 *
	 * @param string $type Post type.
	 * @param string $slug Slug.
	 * @return array{string, int, int} French slug, English id, French id.
	 */
	private function translated_pair( string $type, string $slug ): array {
		$en = $this->post_in( $type, 'en' );
		$this->assertSame( $slug, $this->save_slug( $en, $slug ), 'fixture: the English slug is free' );
		$fr = $this->post_in( $type, 'fr', array( 'en' => $en ) );
		return array( $this->save_slug( $fr, $slug ), $en, $fr );
	}

	/**
	 * @spec SLUG-12
	 * @group pending
	 * @dataProvider post_types
	 *
	 * @param string $type Post type.
	 */
	public function test_a_translation_keeps_the_slug_of_its_source( string $type ): void {
		$this->reboot( true );

		list( $fr_slug, $en, $fr ) = $this->translated_pair( $type, 'contact' );

		$this->assertSame( 'contact', $fr_slug, 'the French translation keeps the English slug, no -2' );
		$this->assertSame( 'contact', get_post_field( 'post_name', $en ), 'the English slug is unchanged' );
		$this->assertSame( $fr, pll_get_post( $en, 'fr' ), 'still linked as translations' );
	}

	/**
	 * @spec SLUG-12
	 * @group pending
	 * @dataProvider post_types
	 *
	 * @param string $type Post type.
	 */
	public function test_two_posts_in_the_same_language_still_get_unique_slugs( string $type ): void {
		$this->reboot( true );
		list( $fr_slug ) = $this->translated_pair( $type, 'contact' );
		$this->assertSame( 'contact', $fr_slug, 'control: the French translation keeps the shared slug' );

		$second_fr = $this->post_in( $type, 'fr' );
		$this->assertNotSame( 'contact', $this->save_slug( $second_fr, 'contact' ), 'a second French post gets a unique slug' );
		$second_en = $this->post_in( $type, 'en' );
		$this->assertNotSame( 'contact', $this->save_slug( $second_en, 'contact' ), 'a second English post gets a unique slug' );
	}

	/**
	 * @spec SLUG-13
	 * @group pending
	 */
	public function test_a_term_translation_keeps_the_slug_of_its_source(): void {
		$this->reboot( true );

		$en = $this->term_in( 'Tables', 'tables', 'en' );
		$this->assertSame( 'tables', $this->term_slug( $en ), 'fixture: the English slug is free' );
		$fr = $this->term_in( 'Tables FR', 'tables', 'fr' );
		pll_save_term_translations(
			array(
				'en' => $en,
				'fr' => $fr,
			)
		);

		$this->assertSame( 'tables', $this->term_slug( $fr ), 'the French translation keeps the English slug, no -fr' );
		$this->assertSame( 'tables', $this->term_slug( $en ), 'the English slug is unchanged' );
		$this->assertSame( $fr, pll_get_term( $en, 'fr' ), 'still linked as translations' );
	}

	/**
	 * @spec SLUG-13
	 * @group pending
	 */
	public function test_two_terms_in_the_same_language_still_get_unique_slugs(): void {
		$this->reboot( true );
		$this->term_in( 'Tables', 'tables', 'en' );
		$fr = $this->term_in( 'Tables FR', 'tables', 'fr' );
		$this->assertSame( 'tables', $this->term_slug( $fr ), 'control: the French term keeps the shared slug' );

		// Different names, so WordPress gives a unique slug and not a "term exists" error.
		$second_fr = $this->term_in( 'Tables encore', 'tables', 'fr' );
		$this->assertNotSame( 'tables', $this->term_slug( $second_fr ), 'a second French term gets a unique slug' );
		$second_en = $this->term_in( 'More tables', 'tables', 'en' );
		$this->assertNotSame( 'tables', $this->term_slug( $second_en ), 'a second English term gets a unique slug' );
	}

	/**
	 * @spec SLUG-15
	 * @group coexistence
	 * @group pending
	 */
	public function test_switching_sharing_off_changes_no_slug_and_makes_later_slugs_unique(): void {
		$this->reboot( true );
		$pair    = $this->translated_pair( 'page', 'contact' );
		$fr_slug = $pair[0];
		$fr_page = $pair[2];
		$this->term_in( 'Tables', 'tables', 'en' );
		$fr_term = $this->term_in( 'Tables FR', 'tables', 'fr' );
		$this->assertSame( 'contact', $fr_slug, 'control: shared post slug while on' );
		$this->assertSame( 'tables', $this->term_slug( $fr_term ), 'control: shared term slug while on' );

		$this->reboot( false );

		$this->assertSame( 'contact', get_post_field( 'post_name', $fr_page ), 'switching off renames no post' );
		$this->assertSame( 'tables', $this->term_slug( $fr_term ), 'switching off renames no term' );

		list( $later_slug ) = $this->translated_pair( 'page', 'about' );
		$this->assertNotSame( 'about', $later_slug, 'a post slug saved afterwards is unique again' );
		$this->term_in( 'Desks', 'desks', 'en' );
		$later_term = $this->term_in( 'Bureaux', 'desks', 'fr' );
		$this->assertNotSame( 'desks', $this->term_slug( $later_term ), 'a term slug saved afterwards is unique again' );
	}

	/**
	 * @spec SLUG-15
	 * @group coexistence
	 * @group pending
	 */
	public function test_with_sharing_off_slugs_are_the_same_as_without_the_module(): void {
		$scenario = function ( string $slug ): array {
			list( $post ) = $this->translated_pair( 'product', $slug );
			$this->term_in( ucfirst( $slug ), $slug, 'en' );
			$term = $this->term_slug( $this->term_in( ucfirst( $slug ) . ' FR', $slug, 'fr' ) );
			return array(
				'post' => $post,
				'term' => $term,
			);
		};

		// Polylang only: the SLUG module has not booted yet.
		$baseline = $scenario( 'alpha' );

		$this->reboot( true );
		$this->assertSame(
			array(
				'post' => 'beta',
				'term' => 'beta',
			),
			$scenario( 'beta' ),
			'control: slugs are shared while on'
		);

		$this->reboot( false );
		$expected = array_map(
			static function ( string $slug ): string {
				return 'gamma' . substr( $slug, strlen( 'alpha' ) );
			},
			$baseline
		);
		$this->assertSame( $expected, $scenario( 'gamma' ), 'with sharing off, slugs get the same suffixes as without the module' );
		$this->assertNotSame( 'gamma', $expected['post'], 'fixture: without the module the French post slug is made unique' );
	}
}
