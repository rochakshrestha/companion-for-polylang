<?php
/**
 * Translated archive, author, search and feed URL bases (docs/specs/slug-url-bases.md, SLUG-19 to SLUG-28).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Dependency;
use CompanionForPolylang\Modules\HasSettings;
use CompanionForPolylang\Options;
use CompanionForPolylang\Plugin;
use CompanionForPolylang\Tests\Fixtures\SlugSite;
use WP_UnitTestCase;

/**
 * Links, rewrite rules, settings and rebuilds for the special WordPress URL bases.
 */
class SlugUrlBasesTest extends WP_UnitTestCase {

	use SlugSite;

	/**
	 * Author user ID.
	 *
	 * @var int
	 */
	private int $author_id = 0;

	/**
	 * Builds the fixture with the default language hidden (en unprefixed).
	 */
	public function set_up(): void {
		parent::set_up();
		$this->slug_set_up( true );
		$id              = self::factory()->user->create(
			array(
				'user_login'    => 'jean',
				'user_nicename' => 'jean',
				'role'          => 'author',
			)
		);
		$this->author_id = (int) $id;
		update_user_meta( $this->author_id, 'nickname', 'Jean' );
	}

	/**
	 * Restores Polylang.
	 */
	public function tear_down(): void {
		$this->slug_tear_down();
		parent::tear_down();
	}

	/**
	 * Special-base settings merged over the fixture's defaults.
	 *
	 * @param array<string, mixed> $changes Base overrides.
	 * @return array<string, mixed>
	 */
	private function special_settings( array $changes = array() ): array {
		$settings          = $this->slug_default_settings();
		$settings['bases'] = array_merge(
			$settings['bases'],
			array(
				'author'  => array( 'fr' => 'auteur' ),
				'search'  => array( 'fr' => 'recherche' ),
				'archive' => array( 'fr' => 'archives' ),
				'feed'    => array( 'fr' => 'flux' ),
			),
			$changes
		);
		return $settings;
	}

	/**
	 * Stores the special settings and boots SLUG in a fresh plugin.
	 */
	private function boot_special(): void {
		update_option(
			Options::OPTION_NAME,
			array(
				'modules' => array( 'slug' => true ),
				'slug'    => $this->special_settings(),
			)
		);
		$this->slug_boot();
	}

	/**
	 * Sets Polylang's current language and resets the fixture cache.
	 *
	 * @param string $lang Language slug.
	 */
	private function lang( string $lang ): void {
		$this->slug_set_current_language( $lang );
	}

	/**
	 * The registered SLUG module with settings.
	 */
	private function settings_module(): HasSettings {
		$module = $this->slug_module();
		$this->assertInstanceOf( HasSettings::class, $module, 'The SLUG module must have settings.' );
		return $module;
	}

	/**
	 * Stored bases of the SLUG settings.
	 *
	 * @param array<string, mixed> $slug Stored SLUG settings.
	 * @return array<string, mixed>
	 */
	private function bases( array $slug ): array {
		return isset( $slug['bases'] ) && is_array( $slug['bases'] ) ? $slug['bases'] : array();
	}

	/**
	 * Whether a rewrite rule pattern exists in this set.
	 *
	 * @param array<string, string> $rules   Rules.
	 * @param string                $pattern Regex on the pattern.
	 */
	private function has_rule( array $rules, string $pattern ): bool {
		foreach ( array_keys( $rules ) as $rule ) {
			if ( preg_match( $pattern, (string) $rule ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The special links use the language's own base; empty or absent settings use WordPress's base.
	 *
	 * @spec SLUG-19, SLUG-21, SLUG-25, SLUG-26, SLUG-27
	 * @group seo
	 * @group pending
	 */
	public function test_special_links_use_each_languages_base_or_the_registered_base(): void {
		$this->boot_special();

		$this->lang( 'fr' );
		$this->assertSame( home_url( '/fr/auteur/jean/' ), get_author_posts_url( $this->author_id ) );
		$this->assertSame( home_url( '/fr/recherche/wool/' ), get_search_link( 'wool' ) );
		$this->assertSame( home_url( '/fr/archives/2024/' ), get_year_link( 2024 ) );
		$this->assertSame( home_url( '/fr/archives/2024/03/' ), get_month_link( 2024, 3 ) );
		$this->assertSame( home_url( '/fr/archives/2024/03/02/' ), get_day_link( 2024, 3, 2 ) );
		$this->assertSame( home_url( '/fr/flux/' ), get_feed_link() );
		$category_feed = get_term_feed_link( $this->slug_ids['chaises'], 'product_cat', 'rss2' );
		$this->assertStringContainsString( '/fr/', (string) $category_feed );
		$this->assertStringContainsString( '/flux/', (string) $category_feed );
		$this->assertStringNotContainsString( '/feed/', (string) $category_feed );

		$this->lang( 'en' );
		$this->assertSame( home_url( '/author/jean/' ), get_author_posts_url( $this->author_id ) );
		$this->assertSame( home_url( '/search/wool/' ), get_search_link( 'wool' ) );
		$this->assertSame( home_url( '/2024/03/' ), get_month_link( 2024, 3 ) );
		$this->assertSame( home_url( '/feed/' ), get_feed_link() );

		$this->lang( 'ne' );
		$this->assertSame( home_url( '/ne/author/jean/' ), get_author_posts_url( $this->author_id ), 'A language without a base uses the registered base.' );
		$this->assertSame( home_url( '/ne/search/wool/' ), get_search_link( 'wool' ) );
		$this->assertSame( home_url( '/ne/2024/03/' ), get_month_link( 2024, 3 ) );
		$this->assertSame( home_url( '/ne/feed/' ), get_feed_link() );
	}

	/**
	 * Rewrite rules exist under each translated base and not under a foreign language's base.
	 *
	 * @spec SLUG-20
	 * @group seo
	 * @group pending
	 */
	public function test_special_rewrite_rules_exist_for_translated_bases_only(): void {
		$this->boot_special();
		$this->slug_flush();
		$rules = $this->slug_stored_rules();

		$this->assertTrue( $this->has_rule( $rules, '#^fr/auteur/#i' ), 'French author rules exist.' );
		$this->assertTrue( $this->has_rule( $rules, '#^fr/recherche/#i' ), 'French search rules exist.' );
		$this->assertTrue( $this->has_rule( $rules, '#^fr/archives/\(\[0-9\]\{4\}\)#i' ), 'French date archive rules exist.' );
		$this->assertTrue( $this->has_rule( $rules, '#^fr/flux/\?\$$#i' ), 'French feed rules exist.' );
		$this->assertFalse( $this->has_rule( $rules, '#^en/auteur/#i' ), 'An English base is not added.' );
		$this->assertFalse( $this->has_rule( $rules, '#^ne/recherche/#i' ), 'A base of another language is not addded.' );

		$fr_author = array_filter(
			$rules,
			static fn( $pattern ): bool => str_starts_with( (string) $pattern, 'fr/auteur/' ),
			ARRAY_FILTER_USE_KEY
		);
		$query     = (string) reset( $fr_author );
		$this->assertStringContainsString( 'lang=fr', $query );
		$this->assertStringContainsString( 'author_name=', $query );
	}

	/**
	 * Special bases settings are sanitized and conflicts produce notices.
	 *
	 * @spec SLUG-22, SLUG-25
	 * @group security
	 * @group pending
	 */
	public function test_special_bases_are_sanitized_and_conflicts_rejected(): void {
		$module = $this->settings_module();
		$before = count( get_settings_errors() );

		$clean = $module->sanitize_settings(
			array(
				'bases'     => array(
					'author'  => array( 'fr' => ' Auteur ' ),
					'search'  => array( 'fr' => 'feed' ),
					'archive' => array( 'fr' => 'Archives/2024' ),
					'feed'    => array( 'fr' => 'flux' ),
					'unknown' => array( 'fr' => 'x' ),
				),
				'x_default' => 'polylang',
			)
		);

		$bases = $this->bases( $clean );
		$this->assertSame( 'auteur', $bases['author']['fr'] ?? null );
		$this->assertArrayNotHasKey( 'fr', $bases['search'] ?? array(), 'feed is reserved.' );
		$this->assertSame( 'archives-2024', $bases['archive']['fr'] ?? null );
		$this->assertSame( 'flux', $bases['feed']['fr'] ?? null );
		$this->assertArrayNotHasKey( 'unknown', $bases );
		$this->assertGreaterThan( $before, count( get_settings_errors() ), 'A rejected base produces a notice.' );

		$clean = $module->sanitize_settings(
			array(
				'bases'     => array(
					'author'  => array( 'fr' => 'meme' ),
					'search'  => array( 'fr' => 'meme' ),
					'feed'    => array( 'ne' => 'meme' ),
					'archive' => array( 'en' => '' ),
				),
				'x_default' => 'polylang',
			)
		);
		$bases = $this->bases( $clean );
		$this->assertSame( 'meme', $bases['author']['fr'] ?? null, 'The first French base takes meme.' );
		$this->assertArrayNotHasKey( 'fr', $bases['search'] ?? array(), 'The second French base collides and is rejected.' );
		$this->assertSame( 'meme', $bases['feed']['ne'] ?? null, 'Another language may use the same base.' );

		$clean = $module->sanitize_settings(
			array(
				'bases'     => array(
					'author'  => array( 'fr' => 'author' ),
					'search'  => array( 'fr' => 'search' ),
					'archive' => array( 'fr' => '' ),
				),
				'x_default' => 'polylang',
			)
		);
		$bases = $this->bases( $clean );
		$this->assertArrayNotHasKey( 'fr', $bases['author'] ?? array(), 'Own registered base is not stored.' );
		$this->assertArrayNotHasKey( 'fr', $bases['search'] ?? array() );
		$this->assertArrayNotHasKey( 'fr', $bases['archive'] ?? array(), 'Empty archive base removes the entry.' );
	}

	/**
	 * A save that changes a special base clears the rules once; a front-end link adds no query.
	 *
	 * @spec SLUG-23
	 * @group performance
	 * @group pending
	 */
	public function test_special_base_save_rebuilds_rules_once(): void {
		$this->boot_special();
		$this->slug_flush();
		$this->assertTrue( $this->has_rule( $this->slug_stored_rules(), '#^fr/auteur/#i' ), 'Control: the special rules are stored.' );
		$this->slug_reset_rebuilds();

		$stored         = Options::raw();
		$stored['slug'] = $this->special_settings( array( 'author' => array( 'fr' => 'auteurs' ) ) );
		update_option( Options::OPTION_NAME, $stored );
		$rules = $GLOBALS['wp_rewrite']->wp_rewrite_rules();
		$GLOBALS['wp_rewrite']->wp_rewrite_rules();

		$this->assertSame( 1, $this->slug_rebuilds, 'The rules are rebuilt exactly once.' );
		$this->assertTrue( is_array( $rules ) && $this->has_rule( $rules, '#^fr/auteurs/#i' ) );
		$this->assertFalse( is_array( $rules ) && $this->has_rule( $rules, '#^fr/auteur/#i' ) );

		$this->lang( 'fr' );
		get_author_posts_url( $this->author_id ); // Prime WordPress's user cache before counting queries.
		$before = get_num_queries();
		get_author_posts_url( $this->author_id );
		get_search_link( 'wool' );
		get_month_link( 2024, 3 );
		$this->assertSame( $before, get_num_queries(), 'Reading the links adds no database query.' );
	}

	/**
	 * Off, Pro and a save changing both a post-type and a special base: ignored when off, one rebuild when on.
	 *
	 * @spec SLUG-24, SLUG-28
	 * @group coexistence
	 * @group pending
	 */
	public function test_special_bases_coexist_and_rebuild_once_with_other_bases(): void {
		$this->lang( 'fr' );
		$this->assertSame( home_url( '/author/jean/' ), get_author_posts_url( $this->author_id ), 'Off: Polyang keeps the registered base.' );

		$builtin = array_values( array_filter( \CompanionForPolylang\Modules\Registry::builtin(), static fn( $m ) => 'slug' === $m->id() ) );
		$this->assertCount( 1, $builtin );
		$this->assertTrue( $builtin[0]->overlaps_pro() );
		$pro = new Plugin();
		$this->assertNotContains( 'slug', $pro->registry()->boot( array( 'slug' => true ), Dependency::PRO_ACTIVE, $pro->adapter() ) );

		$this->boot_special();
		$this->slug_flush();
		$this->assertSame( home_url( '/fr/auteur/jean/' ), get_author_posts_url( $this->author_id ), 'Control: with the module on the special base applies.' );
		$this->slug_reset_rebuilds();

		$stored         = Options::raw();
		$stored['slug'] = $this->special_settings(
			array(
				'post_type:product' => array( 'fr' => 'articles' ),
				'author'            => array( 'fr' => 'auteurs' ),
			)
		);
		update_option( Options::OPTION_NAME, $stored );
		$GLOBALS['wp_rewrite']->wp_rewrite_rules();
		$GLOBALS['wp_rewrite']->wp_rewrite_rules();
		$this->assertSame( 1, $this->slug_rebuilds, 'Changing both kinds of base still rebuilds once.' );
	}
}
