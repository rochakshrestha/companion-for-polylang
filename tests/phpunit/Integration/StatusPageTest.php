<?php
/**
 * Tests the STATUS screen: menu, summary, detail view, "+" links and the limit (docs/specs/status.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Tests\Fixtures\StatusSite;
use WP_UnitTestCase;

/**
 * Every test boots the module and asserts it is booted first, so it fails on a base without it.
 */
class StatusPageTest extends WP_UnitTestCase {

	use StatusSite;

	/**
	 * Languages, types and groups.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_status_site();
	}

	/**
	 * Restores Polylang and the roles.
	 */
	public function tear_down(): void {
		$this->tear_down_status_site();
		parent::tear_down();
	}

	/**
	 * @spec STATUS-01
	 * @group pending
	 */
	public function test_the_submenu_is_for_administrators_when_the_module_is_on(): void {
		$this->boot_status( true );
		$this->assert_status_booted();

		$this->login();
		$entry = $this->menu_entry();
		$this->assertNotNull( $entry, 'An administrator gets the submenu.' );
		$this->assertSame( 'manage_options', $entry[1] ?? '' );
		$this->assertNotSame( '', $this->page(), 'Control: the page renders for an administrator.' );

		$this->login( 'editor' );
		$this->assertNull( $this->menu_entry(), 'An editor gets no submenu.' );
		$this->assertSame( '', $this->page(), 'The page is not served to an editor.' );
		$GLOBALS['pagenow']     = 'admin.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		$GLOBALS['plugin_page'] = 'cfpll-status'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		$this->assertFalse( user_can_access_admin_page(), 'WordPress refuses the URL to an editor.' );
	}

	/**
	 * @spec STATUS-01
	 * @group pending
	 */
	public function test_with_the_module_off_there_is_no_submenu(): void {
		$this->boot_status( true );
		$this->assert_status_booted();
		$this->login();
		$this->assertNotNull( $this->menu_entry(), 'Control: on, the submenu exists.' );

		remove_all_actions( 'admin_menu' );
		$this->boot_status( false );
		$this->assertNotContains( 'status', $this->status_plugin->registry()->booted() );
		$this->assertNull( $this->menu_entry(), 'Off, there is no submenu.' );
		$this->assertSame( '', $this->page() );
		$GLOBALS['pagenow']     = 'admin.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		$GLOBALS['plugin_page'] = 'cfpll-status'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		$this->assertFalse( user_can_access_admin_page(), 'WordPress refuses the URL while the module is off.' );
	}

	/**
	 * @spec STATUS-02
	 * @group pending
	 */
	public function test_the_summary_counts_groups_that_miss_a_language(): void {
		$this->boot_status( true );
		$this->assert_status_booted();
		$this->login();

		$html    = $this->page();
		$summary = $this->summary( $html );

		$this->assertSame(
			array(
				'en'     => 1,
				'fr'     => 2,
				'ne'     => 4,
				'groups' => 5,
			),
			array_map( static fn( $c ) => $c['n'], $summary['post'] ?? array() ),
			'Posts.'
		);
		$this->assertSame(
			array(
				'en'     => 0,
				'fr'     => 1,
				'ne'     => 1,
				'groups' => 2,
			),
			array_map( static fn( $c ) => $c['n'], $summary[ self::$book ] ?? array() ),
			'Books.'
		);
		$this->assertArrayNotHasKey( self::$note, $summary, 'An untranslated type has no row.' );
		$this->assertStringContainsString( 'Complete', $summary[ self::$book ]['en']['text'] ?? '', 'A cell at 0 says so in words.' );

		// A cell above 0 links to its detail view.
		$xp = $this->xpath( $html );
		$this->assertGreaterThan( 0, $xp->query( '//a[contains(@href,"cfpll-status") and contains(@href,"lang=ne")]' )->length );
	}

	/**
	 * @spec STATUS-03
	 * @group pending
	 */
	public function test_the_empty_states_say_what_is_missing(): void {
		$this->boot_status( true );
		$this->assert_status_booted();
		$this->login();
		$this->assertNotSame( array(), $this->summary( $this->page() ), 'Control: with the fixtures there is a table.' );

		// Every group complete.
		foreach ( array( 'B', 'C', 'D', 'E', 'K2' ) as $name ) {
			foreach ( $this->groups[ $name ] as $id ) {
				wp_delete_post( $id, true );
			}
		}
		$this->assertStringContainsString( 'Every post has a translation in every language.', $this->text( $this->page() ) );

		// No translated post types.
		add_filter( 'pll_get_post_types', '__return_empty_array', 99 );
		PLL()->model->clean_languages_cache();
		$html = $this->page();
		$this->assertSame( array(), $this->summary( $html ), 'No table without translated types.' );
		$this->assertNotSame( '', trim( str_ireplace( 'Translation status', '', $this->text( $html ) ) ), 'The page says so, beyond its heading.' );
		remove_filter( 'pll_get_post_types', '__return_empty_array', 99 );
		PLL()->model->clean_languages_cache();

		// Fewer than two languages.
		foreach ( array( 'fr', 'ne' ) as $slug ) {
			$lang = PLL()->model->get_language( $slug );
			$this->assertNotFalse( $lang );
			PLL()->model->delete_language( $lang->term_id );
		}
		$html = $this->page();
		$this->assertSame( array(), $this->summary( $html ), 'No table with one language.' );
		$this->assertStringContainsString( 'second language', $this->text( $html ) );
	}

	/**
	 * @spec STATUS-04
	 * @group pending
	 */
	public function test_the_detail_view_lists_the_groups_that_miss_the_language(): void {
		$this->boot_status( true );
		$this->assert_status_booted();
		$this->login();
		$g = $this->groups;
		$this->set_modified( $g['D']['fr'], '2024-01-01 10:00:00' );
		$this->set_modified( $g['B']['en'], '2024-01-02 10:00:00' );
		$this->set_modified( $g['C']['en'], '2024-01-03 10:00:00' );
		$this->set_modified( $g['E']['en'], '2024-01-03 10:00:00' );

		$html = $this->page(
			array(
				'type' => 'post',
				'lang' => 'ne',
			)
		);

		// E and C share a date: the higher ID first. D's source is its only member, in fr.
		$this->assertSame( array( $g['E']['en'], $g['C']['en'], $g['B']['en'], $g['D']['fr'] ), $this->sources( $html ) );
		$rows = $this->detail( $html );
		$this->assertStringContainsString( 'draft', strtolower( $rows[0]['text'] ), 'The status of E.' );
		$this->assertStringContainsString( '2024', $rows[1]['text'], 'The last-modified date.' );
		$this->assertNotSame( array(), $rows[1]['plus'], 'The "Add translation" action.' );
	}

	/**
	 * @spec STATUS-04
	 * @group pending
	 */
	public function test_the_source_is_the_default_language_member_and_an_empty_title_is_named(): void {
		$this->boot_status( true );
		$this->assert_status_booted();
		$this->login();
		$pair = $this->make_group( 'post', array( 'fr', 'en' ) ); // The fr member has the lower ID.
		$none = $this->make_group( 'post', array( 'en' ), 'publish', '' );
		$none = $none['en'];
		wp_update_post(
			array(
				'ID'         => $none,
				'post_title' => '',
			)
		);

		$html = $this->page(
			array(
				'type' => 'post',
				'lang' => 'ne',
			)
		);

		$rows = $this->detail( $html );
		$ids  = $this->sources( $html );
		$this->assertContains( $pair['en'], $ids, 'The default-language member is the source.' );
		$this->assertNotContains( $pair['fr'], $ids );
		$this->assertContains( $none, $ids );
		$this->assertStringContainsString( '(no title)', implode( ' ', array_column( $rows, 'text' ) ) );
	}

	/**
	 * @spec STATUS-04
	 * @group pending
	 */
	public function test_the_detail_view_has_twenty_rows_per_page_and_clamps_the_page_number(): void {
		$this->boot_status( true );
		$this->assert_status_booted();
		$this->login();
		for ( $i = 0; $i < 23; $i++ ) {
			$this->make_group( 'post', array( 'en' ) );
		}
		$args = array(
			'type' => 'post',
			'lang' => 'fr',
		);

		$first = $this->sources( $this->page( $args ) );
		$this->assertCount( 20, $first );
		$second = $this->sources( $this->page( $args + array( 'paged' => '2' ) ) );
		$this->assertCount( 5, $second, '25 groups miss fr: 20 and 5.' );
		$this->assertSame( array(), array_intersect( $first, $second ) );
		$this->assertSame( $second, $this->sources( $this->page( $args + array( 'paged' => '99' ) ) ), 'A page beyond the last shows the last.' );
	}

	/**
	 * @spec STATUS-05
	 * @group pending
	 */
	public function test_the_rows_of_a_detail_view_add_up_to_its_cell(): void {
		$this->boot_status( true );
		$this->assert_status_booted();
		$this->login();
		for ( $i = 0; $i < 22; $i++ ) {
			$this->make_group( 'post', array( 'en' ) );
		}
		$summary = $this->summary( $this->page() );
		$this->assertSame( 24, $summary['post']['fr']['n'] ?? 0, 'Control: the cell counts the added groups.' );

		foreach ( array( 'post', self::$book ) as $type ) {
			foreach ( array( 'en', 'fr', 'ne' ) as $lang ) {
				$expected = $summary[ $type ][ $lang ]['n'] ?? -1;
				$total    = 0;
				for ( $paged = 1; $paged <= 3 && $expected > 0; $paged++ ) {
					$total += count(
						$this->detail(
							$this->page(
								array(
									'type'  => $type,
									'lang'  => $lang,
									'paged' => (string) $paged,
								)
							)
						)
					);
					if ( $total >= $expected ) {
						break;
					}
				}
				$this->assertSame( max( 0, $expected ), $total, $type . ' / ' . $lang );
			}
		}
	}

	/**
	 * @spec STATUS-06
	 * @group pending
	 */
	public function test_the_add_translation_link_is_the_one_polylang_builds(): void {
		$this->boot_status( true );
		$this->assert_status_booted();
		$this->login();
		$source = $this->groups['C']['en'];
		$args   = array(
			'type' => 'post',
			'lang' => 'fr',
		);

		$rows = $this->detail( $this->page( $args ) );
		$row  = null;
		foreach ( $rows as $candidate ) {
			if ( in_array( $source, $candidate['edit'], true ) ) {
				$row = $candidate;
			}
		}
		$this->assertNotNull( $row, 'The row of C.' );
		$expected = PLL()->links->get_new_post_translation_link( get_post( $source ), PLL()->model->get_language( 'fr' ), 'display' );
		$this->assertNotSame( '', $expected, 'Control: Polylang builds a link for an administrator.' );
		$this->assertSame( array( html_entity_decode( $expected ) ), $row['plus'] );
		parse_str( (string) wp_parse_url( $row['plus'][0], PHP_URL_QUERY ), $q );
		$this->assertSame( 'fr', $q['new_lang'] ?? '' );
		$this->assertSame( (string) $source, $q['from_post'] ?? '' );
		$this->assertNotFalse( wp_verify_nonce( (string) ( $q['_wpnonce'] ?? '' ), 'new-post-translation' ) );

		// Polylang refuses: no action and no empty link.
		add_filter( 'pll_get_new_post_translation_link', '__return_empty_string' );
		$html = $this->page( $args );
		foreach ( $this->detail( $html ) as $refused ) {
			$this->assertSame( array(), $refused['plus'] );
		}
		$this->assertNotSame( array(), $this->sources( $html ), 'Control: the rows are still listed.' );
		$this->assertStringNotContainsString( 'href=""', $html );
	}

	/**
	 * @spec STATUS-07
	 * @group pending
	 */
	public function test_a_type_over_the_limit_is_read_in_part_and_says_so(): void {
		$this->boot_status( true );
		$this->assert_status_booted();
		$this->login();
		$this->assertStringNotContainsString( 'Checked the first', $this->text( $this->page() ), 'Below the default limit nothing is said.' );

		add_filter(
			'cfpll_status_limit',
			static fn() => 3
		);
		$html    = $this->page();
		$summary = $this->summary( $html );

		$this->assertStringContainsString( 'Checked the first 3 of 8 posts', $this->text( $html ) );
		$this->assertSame(
			array(
				'en'     => 0,
				'fr'     => 0,
				'ne'     => 0,
				'groups' => 1,
			),
			array_map( static fn( $c ) => $c['n'], $summary['post'] ?? array() ),
			'The first three posts by ID are group A.'
		);
	}

	/**
	 * @spec STATUS-07
	 * @group pending
	 */
	public function test_a_limit_that_is_not_a_positive_integer_is_ignored(): void {
		$this->boot_status( true );
		$this->assert_status_booted();
		$this->login();
		add_filter( 'cfpll_status_limit', static fn() => 3 );
		$this->assertStringContainsString( 'Checked the first 3', $this->text( $this->page() ), 'Control: the filter applies.' );

		remove_all_filters( 'cfpll_status_limit' );
		foreach ( array( 0, -4, 'many', 2.5 ) as $bad ) {
			add_filter( 'cfpll_status_limit', static fn() => $bad );
			$this->assertStringNotContainsString( 'Checked the first', $this->text( $this->page() ), 'Limit ' . wp_json_encode( $bad ) . ' falls back to 5000.' );
			remove_all_filters( 'cfpll_status_limit' );
		}
	}

	/**
	 * @spec STATUS-14
	 * @group pending
	 */
	public function test_tables_are_labelled_and_say_what_their_numbers_mean(): void {
		$this->boot_status( true );
		$this->assert_status_booted();
		$this->login();

		foreach ( array(
			array(),
			array(
				'type' => 'post',
				'lang' => 'ne',
			),
		) as $args ) {
			$xp = $this->xpath( $this->page( $args ) );
			$this->assertGreaterThan( 0, $xp->query( '//table' )->length, 'A table.' );
			$this->assertGreaterThan( 0, $xp->query( '//table/caption[normalize-space()]' )->length, 'A caption.' );
			$this->assertSame( 0, $xp->query( '//table//thead//th[not(@scope)]' )->length, 'Header cells have a scope.' );
			$this->assertGreaterThan( 0, $xp->query( '//table//th[@scope="col"]' )->length );
		}
		$summary = $this->summary( $this->page() );
		$this->assertGreaterThan( strlen( '4' ), strlen( $summary['post']['ne']['text'] ?? '' ), 'A number comes with words, not alone.' );
		$this->assertStringContainsString( 'Complete', $summary[ self::$book ]['en']['text'] ?? '', 'A zero is told in words, not by color.' );
	}
}
