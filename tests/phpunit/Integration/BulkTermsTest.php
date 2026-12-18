<?php
/**
 * Bulk translations for taxonomies (docs/specs/bulk-terms.md, BULK-18 to BULK-27).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

// phpcs:disable WordPress.NamingConventions.ValidHookName.UseUnderscores -- Core hooks with dynamic names.

use CompanionForPolylang\Dependency;
use CompanionForPolylang\Options;
use CompanionForPolylang\Plugin;
use CompanionForPolylang\Tests\Fixtures\BulkSite;
use WP_Syntex\Polylang\Capabilities\Capabilities;
use WP_Syntex\Polylang\Capabilities\User\Creator;
use WP_Syntex\Polylang\Capabilities\User\Creator_Interface;
use WP_Syntex\Polylang\Capabilities\User\NOOP;
use WP_Syntex\Polylang\Capabilities\User\User_Interface;
use WP_UnitTestCase;

/**
 * The "Create missing translations" action on term lists.
 */
class BulkTermsTest extends WP_UnitTestCase {

	use BulkSite;

	/**
	 * Untranslated taxonomy registered for the screen test.
	 */
	private const PLAIN_TAX = 'cfpll_plain_tax';

	/**
	 * Hook calls: [source_id, target_id, lang].
	 *
	 * @var array<int, array{0: mixed, 1: mixed, 2: mixed}>
	 */
	private array $term_calls = array();

	/**
	 * Languages, Polylang objects and an untranslated taxonomy.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_bulk_site();
		register_taxonomy(
			self::PLAIN_TAX,
			array( 'post' ),
			array(
				'public'       => true,
				'hierarchical' => true,
			)
		);
		add_action(
			'cfpll_after_bulk_term_translation',
			function ( $source_id = null, $target_id = null, $lang = null ) {
				$this->term_calls[] = array( $source_id, $target_id, $lang );
			},
			10,
			3
		);
	}

	/**
	 * Restores Polylang and unregisters the extra taxonomy.
	 */
	public function tear_down(): void {
		unset( $_REQUEST['taxonomy'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		_unregister_taxonomy( self::PLAIN_TAX );
		Capabilities::set_user_creator( new Creator() );
		$this->tear_down_bulk_site();
		parent::tear_down();
	}

	/**
	 * Creates a term with a language.
	 *
	 * @param string $taxonomy    Taxonomy.
	 * @param string $name        Name.
	 * @param string $lang        Language slug.
	 * @param int    $parent_id   Parent term ID.
	 * @param string $description Description.
	 */
	private function make_term( string $taxonomy, string $name, string $lang = 'en', int $parent_id = 0, string $description = '' ): int {
		$result = wp_insert_term(
			$name,
			$taxonomy,
			array(
				'slug'        => sanitize_title( $name ),
				'parent'      => $parent_id,
				'description' => $description,
			)
		);
		$this->assertIsArray( $result, 'Fixture: could not create term ' . $name . '.' );
		$id = (int) $result['term_id'];
		pll_set_term_language( $id, $lang );
		return $id;
	}

	/**
	 * An existing French translation of a term, linked into its group.
	 *
	 * @param int    $source Source term.
	 * @param string $name   French name.
	 */
	private function translate_term( int $source, string $name ): int {
		$term    = get_term( $source );
		$created = pll_insert_term( $name, $term->taxonomy, 'fr', array( 'slug' => $term->slug . '-fr' ) );
		$this->assertIsArray( $created, 'Fixture: could not create the French term.' );
		$id = (int) $created['term_id'];
		pll_save_term_translations(
			array(
				'en' => $source,
				'fr' => $id,
			)
		);
		return $id;
	}

	/**
	 * The translation group of a term, fresh.
	 *
	 * @param int $id Term ID.
	 * @return array<string, int>
	 */
	private function term_group( int $id ): array {
		$term = get_term( $id );
		$this->assertInstanceOf( \WP_Term::class, $term );
		clean_term_cache( $id, $term->taxonomy );
		$group = array_map( 'intval', (array) pll_get_term_translations( $id ) );
		ksort( $group );
		return $group;
	}

	/**
	 * The term-list bulk actions as edit-tags.php builds them.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return array<string, string>
	 */
	private function term_actions( string $taxonomy ): array {
		$_REQUEST['taxonomy'] = $taxonomy; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		set_current_screen( 'edit-' . $taxonomy );
		do_action( 'load-edit-tags.php' );
		return (array) apply_filters( 'bulk_actions-edit-' . $taxonomy, array( 'bulk-delete' => 'Delete' ) );
	}

	/**
	 * Key of the "Create missing translations" term action, or ''.
	 *
	 * @param string $taxonomy Taxonomy.
	 */
	private function term_key( string $taxonomy = 'category' ): string {
		$key = array_search( 'Create missing translations', $this->term_actions( $taxonomy ), true );
		return is_string( $key ) ? $key : '';
	}

	/**
	 * Applies the term bulk action as edit-tags.php does after its nonce check.
	 *
	 * @param int[]       $ids      Term IDs.
	 * @param string      $taxonomy Taxonomy.
	 * @param string|null $nonce    Nonce or null for valid; '' for none.
	 * @param string|null $action   Action key or null for ours.
	 */
	private function run_term_bulk( array $ids, string $taxonomy = 'category', ?string $nonce = null, ?string $action = null ): string {
		$action = $action ?? $this->term_key( $taxonomy );
		$this->assertNotSame( '', $action, 'The term list offers no "Create missing translations" action.' );
		$nonce = $nonce ?? wp_create_nonce( 'bulk-tags' );
		unset( $_REQUEST['_wpnonce'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		if ( '' !== $nonce ) {
			$_REQUEST['_wpnonce'] = $nonce; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		}
		return (string) apply_filters( 'handle_bulk_actions-edit-' . $taxonomy, 'edit-tags.php?taxonomy=' . $taxonomy, $action, $ids );
	}

	/**
	 * Runs the action and swallows wp_die() from a failed nonce.
	 *
	 * @param int[]       $ids      Term IDs.
	 * @param string|null $nonce    See run_term_bulk().
	 * @param string      $taxonomy Taxonomy.
	 * @param string|null $action   Action key.
	 */
	private function run_term_bulk_or_die( array $ids, ?string $nonce, string $taxonomy = 'category', ?string $action = null ): ?string {
		try {
			return $this->run_term_bulk( $ids, $taxonomy, $nonce, $action );
		} catch ( \WPDieException $e ) {
			unset( $e );
			return null;
		}
	}

	/**
	 * Visible text of the term-list admin notice after a redirect.
	 *
	 * @param string $created Value of cfpll_bulk_created.
	 * @param string $skipped Value of cfpll_bulk_skipped.
	 */
	private function term_notices( string $created, string $skipped = '0' ): string {
		$_GET['cfpll_bulk_created'] = $created; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		$_GET['cfpll_bulk_skipped'] = $skipped; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
		set_current_screen( 'edit-category' );
		ob_start();
		do_action( 'admin_notices' );
		return $this->text( (string) ob_get_clean() );
	}

	/**
	 * The term list offers the action only for translated taxonomies and users who can manage their terms.
	 *
	 * @spec BULK-18
	 * @group security
	 * @group pending
	 */
	public function test_term_list_offers_the_action_only_where_it_applies(): void {
		$this->boot_bulk();
		$this->assert_bulk_booted();
		$this->login();

		$this->assertNotSame( '', $this->term_key( 'category' ), 'Control: an administrator sees it on categories.' );
		$this->assertNotSame( '', $this->term_key( 'post_tag' ), 'And on tags.' );
		$this->assertSame( '', $this->term_key( self::PLAIN_TAX ), 'An untranslated taxonomy has no entry.' );

		$this->login( 'subscriber' );
		$this->assertSame( '', $this->term_key( 'category' ), 'A user who cannot manage terms does not see it.' );
	}

	/**
	 * The action creates linked terms in every missing language, copies name/description, sets the parent and fires the hook.
	 *
	 * @spec BULK-19, BULK-22, BULK-27
	 * @group pending
	 */
	public function test_bulk_terms_are_created_linked_preserve_hierarchy_and_fire_the_hook(): void {
		$materials = $this->make_term( 'category', 'Materials', 'en', 0, 'Natural fibres.' );
		$existing  = $this->translate_term( $materials, 'Matériaux' );
		$raw       = $this->make_term( 'category', 'Raw materials', 'en', $materials, 'Wool and cotton.' );
		$this->boot_bulk( true, array( 'copy_content' => true ) );
		$this->assert_bulk_booted();
		$admin = $this->login();

		$location = $this->run_term_bulk( array( $raw, $materials ) ); // Deliberately child first.

		$this->assertSame( '3', $this->arg( $location, 'cfpll_bulk_created' ), 'Materials ne, Raw materials fr and ne.' );
		$this->assertSame( '0', $this->arg( $location, 'cfpll_bulk_skipped' ) );

		$materials_group = $this->term_group( $materials );
		$this->assertSame( array( 'en', 'fr', 'ne' ), array_keys( $materials_group ) );
		$this->assertSame( $existing, $materials_group['fr'], 'The existing French term is unchanged.' );

		$raw_group = $this->term_group( $raw );
		$this->assertSame( array( 'en', 'fr', 'ne' ), array_keys( $raw_group ) );

		$fr = get_term( $raw_group['fr'] );
		$ne = get_term( $raw_group['ne'] );
		$this->assertInstanceOf( \WP_Term::class, $fr );
		$this->assertInstanceOf( \WP_Term::class, $ne );
		$this->assertSame( 'Raw materials', $fr->name );
		$this->assertSame( 'Wool and cotton.', $fr->description );
		$this->assertSame( $materials_group['fr'], $fr->parent, 'The French child uses the French parent.' );
		$this->assertSame( $materials_group['ne'], $ne->parent, 'The Nepali child uses the Nepali parent created earlier in this action.' );
		$this->assertSame( 'fr', pll_get_term_language( $raw_group['fr'] ) );
		$this->assertStringStartsWith( 'raw-materials-', $fr->slug, 'With shared slugs off, the translation slug is made unique.' );
		$this->assertStringEndsWith( '-fr', $fr->slug, 'Polylang adds the language suffix.' );

		$this->assertCount( 3, $this->term_calls );
		foreach ( $this->term_calls as $call ) {
			$this->assertContains( $call[0], array( $materials, $raw ) );
			$this->assertSame( $call[2], pll_get_term_language( (int) $call[1] ) );
			$this->assertSame( (int) $call[1], $this->term_group( (int) $call[0] )[ $call[2] ] ?? 0 );
		}
		$this->assertSame( array( 'en', 'fr', 'ne' ), array_keys( $this->term_group( $materials ) ) );
		$this->assertGreaterThan( 0, $admin );
	}

	/**
	 * A child selected without its parent's translation is skipped for that language; the other language continues.
	 *
	 * @spec BULK-22
	 * @group pending
	 */
	public function test_a_child_without_a_parent_translation_is_skipped_for_that_language(): void {
		$parent = $this->make_term( 'category', 'Archive parent', 'en' );
		$child  = $this->make_term( 'category', 'Archive child', 'en', $parent );
		$this->boot_bulk();
		$this->assert_bulk_booted();
		$this->login();

		$location = $this->run_term_bulk( array( $child ) );

		$this->assertSame( '0', $this->arg( $location, 'cfpll_bulk_created' ), 'No target language has the parent translation.' );
		$this->assertSame( '1', $this->arg( $location, 'cfpll_bulk_skipped' ), 'The source term counts as skipped once.' );
		$this->assertSame( array( 'en' => $child ), $this->term_group( $child ), 'No orphan child was created.' );
	}

	/**
	 * A second run creates nothing; copy_content off copies only the name; the limit cuts selections at 100.
	 *
	 * @spec BULK-20, BULK-21, BULK-26
	 * @group pending
	 */
	public function test_second_run_copy_off_notice_and_limit(): void {
		$term = $this->make_term( 'category', 'Second run', 'en', 0, 'Description.' );
		$this->boot_bulk( true, array( 'copy_content' => false ) );
		$this->assert_bulk_booted();
		$this->login();

		$location = $this->run_term_bulk( array( $term ) );
		$this->assertSame( '2', $this->arg( $location, 'cfpll_bulk_created' ), 'Control: both missing languages are created.' );
		$group = $this->term_group( $term );
		foreach ( array( 'fr', 'ne' ) as $lang ) {
			$new = get_term( $group[ $lang ] );
			$this->assertSame( 'Second run', $new->name, 'The name is copied.' );
			$this->assertSame( '', $new->description, 'With copy_content off the description is empty.' );
		}

		$before = count(
			get_terms(
				array(
					'taxonomy'   => 'category',
					'hide_empty' => false,
					'fields'     => 'ids',
				)
			)
		);
		$again  = $this->run_term_bulk( array( $term ) );
		$this->assertSame( '0', $this->arg( $again, 'cfpll_bulk_created' ) );
		$this->assertSame(
			$before,
			count(
				get_terms(
					array(
						'taxonomy'   => 'category',
						'hide_empty' => false,
						'fields'     => 'ids',
					)
				)
			)
		);
		$this->assertStringContainsString( 'No translations were missing.', $this->term_notices( '0' ) );
		$this->assertStringContainsString( '2 terms were skipped.', $this->term_notices( '0', '2' ) );
		$this->assertContains( 'cfpll_bulk_created', wp_removable_query_args() );

		$ids = array();
		for ( $i = 0; $i < 101; $i++ ) {
			$ids[] = $this->make_term( 'category', 'Bulk limit term ' . $i, 'en' );
		}
		$this->term_calls = array();
		$cut              = $this->run_term_bulk( $ids );
		$this->assertSame( '200', $this->arg( $cut, 'cfpll_bulk_created' ), 'The first 100 terms get two translations each.' );
		$this->assertSame( '1', $this->arg( $cut, 'cfpll_bulk_skipped' ), 'One term is over the limit.' );
		$this->assertSame( array( 'en' => $ids[100] ), $this->term_group( $ids[100] ), 'The 101st is untouched.' );
	}

	/**
	 * Capability, nonce and forged-ID guards for the term action.
	 *
	 * @spec BULK-23
	 * @group security
	 * @group pending
	 */
	public function test_term_bulk_security_guards(): void {
		$ok    = $this->make_term( 'category', 'Guarded term', 'en' );
		$other = $this->make_term( 'post_tag', 'Other taxonomy term', 'en' );
		$this->boot_bulk();
		$this->assert_bulk_booted();
		$this->login();

		$this->assertNotSame( '', $this->term_key( 'category' ), 'Control: the action is offered.' );
		$key = $this->term_key( 'category' );
		$this->assertSame( '2', $this->arg( $this->run_term_bulk( array( $ok ) ), 'cfpll_bulk_created' ) );

		$q = $this->make_term( 'category', 'Second guarded term', 'en' );
		$this->login( 'subscriber' );
		$before = count(
			get_terms(
				array(
					'taxonomy'   => 'category',
					'hide_empty' => false,
					'fields'     => 'ids',
				)
			)
		);
		$this->run_term_bulk_or_die( array( $q ), null, 'category', $key );
		$this->assertSame(
			$before,
			count(
				get_terms(
					array(
						'taxonomy'   => 'category',
						'hide_empty' => false,
						'fields'     => 'ids',
					)
				)
			)
		);

		$this->login( 'administrator' );
		$bad = $this->make_term( 'category', 'Bad nonce term', 'en' );
		$this->run_term_bulk_or_die( array( $bad ), 'not-a-nonce' );
		$this->assertSame( array( 'en' => $bad ), $this->term_group( $bad ) );
		$this->run_term_bulk_or_die( array( $bad ), '' );
		$this->assertSame( array( 'en' => $bad ), $this->term_group( $bad ) );

		$location = $this->run_term_bulk( array( $other, 999999, 0 ), 'category' );
		$this->assertSame( '0', $this->arg( $location, 'cfpll_bulk_created' ) );
		$this->assertSame( '3', $this->arg( $location, 'cfpll_bulk_skipped' ) );
		$this->assertSame( array( 'en' => $other ), $this->term_group( $other ) );

		// Polylang's per-user language restriction: the ne language is refused and the source counts as skipped.
		$restricted = $this->make_term( 'category', 'Restricted language term', 'en' );
		Capabilities::set_user_creator(
			// phpcs:disable Squiz.Commenting.VariableComment.Missing, Squiz.Commenting.FunctionComment.Missing
			new class('ne') implements Creator_Interface {
				private string $refused;
				public function __construct( string $refused ) {
					$this->refused = $refused;
				}
				public function get( \WP_User $user ): User_Interface {
					return new class( $user, $this->refused ) extends NOOP {
						private string $refused;
						public function __construct( \WP_User $user, string $refused ) {
							parent::__construct( $user );
							$this->refused = $refused;
						}
						public function can_translate( \PLL_Language $language ): bool {
							return $language->slug !== $this->refused;
						}
					};
				}
			}
			// phpcs:enable Squiz.Commenting.VariableComment.Missing, Squiz.Commenting.FunctionComment.Missing
		);
		$restricted_location = $this->run_term_bulk( array( $restricted ) );
		$this->assertSame( '1', $this->arg( $restricted_location, 'cfpll_bulk_created' ), 'fr is created.' );
		$this->assertSame( '1', $this->arg( $restricted_location, 'cfpll_bulk_skipped' ), 'The refused ne language makes the source skipped.' );
		$this->assertArrayNotHasKey( 'ne', $this->term_group( $restricted ) );

		// Another action key is ignored.
		$ignored = $this->make_term( 'category', 'Ignored action term', 'en' );
		$result  = $this->run_term_bulk( array( $ignored ), 'category', null, 'trash' );
		$this->assertSame( 'edit-tags.php?taxonomy=category', $result );
		$this->assertSame( array( 'en' => $ignored ), $this->term_group( $ignored ) );
	}

	/**
	 * Off by default and held back by Pro; on with consent it creates terms.
	 *
	 * @spec BULK-24
	 * @group coexistence
	 * @group pending
	 */
	public function test_term_bulk_coexistence_off_by_default_and_pro(): void {
		$builtin = array_values( array_filter( \CompanionForPolylang\Modules\Registry::builtin(), static fn( $m ) => 'bulk' === $m->id() ) );
		$this->assertCount( 1, $builtin );
		$this->assertTrue( $builtin[0]->overlaps_pro() );

		delete_option( Options::OPTION_NAME );
		$off = new Plugin();
		$off->boot();
		$this->assertNotContains( 'bulk', $off->registry()->booted(), 'Off by default.' );
		$this->login();
		$this->assertSame( '', $this->term_key( 'category' ), 'With the module off the term list has no action.' );

		$pro    = new Plugin();
		$booted = $pro->registry()->boot( array( 'bulk' => true ), Dependency::PRO_ACTIVE, $pro->adapter() );
		$this->assertNotContains( 'bulk', $booted, 'Held back while POLYLANG_PRO is defined.' );

		$this->boot_bulk();
		$this->assert_bulk_booted();
		$this->login();
		$this->assertNotSame( '', $this->term_key( 'category' ), 'Control: with the module on, the action exists.' );
	}

	/**
	 * A normal admin request runs no query from the term bulk action.
	 *
	 * @spec BULK-25
	 * @group performance
	 * @group pending
	 */
	public function test_term_bulk_adds_no_query_when_not_applying_the_action(): void {
		$this->boot_bulk();
		$this->assert_bulk_booted();
		$this->login();
		$this->assertNotSame( '', $this->term_key( 'category' ), 'Control: the module is on.' );

		$queries = $this->our_queries(
			function (): void {
				$_REQUEST['taxonomy'] = 'category'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the request.
				set_current_screen( 'edit-category' );
				do_action( 'load-edit-tags.php' );
				apply_filters( 'bulk_actions-edit-category', array() );
			}
		);
		$this->assertSame( array(), $queries, 'Registering the term action runs no query.' );
	}
}
