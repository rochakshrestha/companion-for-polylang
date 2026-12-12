<?php
/**
 * Shared site set-up for the STATUS tests (docs/specs/status.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Fixtures;

use CompanionForPolylang\Options;
use CompanionForPolylang\Plugin;

/**
 * Builds the fixtures of the spec: languages en (default), fr and ne; post groups A to F; the translated
 * type `cfpll_book` (own capability type, groups K1 and K2); the untranslated type `cfpll_note`.
 *
 * The module is found only by its id `status` and its page only by its menu slug `cfpll-status` under
 * Polylang's `mlang` menu. Its screen is read from the page's HTML, with no markup the spec does not name:
 * a table whose header cells hold each language's name or slug and the word "Groups", rows whose first cell
 * holds the post type's plural label, and, in a detail view, links to post.php (the source) and
 * to the "+" link (a `from_post` query arg).
 */
trait StatusSite {

	/**
	 * Translated custom post type.
	 *
	 * @var string
	 */
	protected static string $book = 'cfpll_book';

	/**
	 * Custom post type that Polylang does not translate.
	 *
	 * @var string
	 */
	protected static string $note = 'cfpll_note';

	/**
	 * Plugin instance built by boot_status().
	 *
	 * @var Plugin|null
	 */
	protected ?Plugin $status_plugin = null;

	/**
	 * Groups by name (A to F, K1, K2): language slug => post ID.
	 *
	 * @var array<string, array<string, int>>
	 */
	protected array $groups = array();

	/**
	 * Polylang objects before set-up, restored in tear_down_status_site().
	 *
	 * @var array<string, mixed>
	 */
	private array $previous_status_pll = array();

	/**
	 * Capabilities grant_book_caps() added to the administrator role, so revoke_book_caps() takes away only those.
	 *
	 * @var string[]
	 */
	private array $granted_book_caps = array();

	/**
	 * Languages, types, Polylang's admin links and the groups.
	 */
	protected function set_up_status_site(): void {
		$model = PLL()->model;
		foreach ( array( array( 'English', 'en', 'en_US', 'gb' ), array( 'Français', 'fr', 'fr_FR', 'fr' ), array( 'नेपाली', 'ne', 'ne_NP', 'np' ) ) as $i => $l ) {
			if ( ! $model->get_language( $l[1] ) ) {
				$added = $model->add_language(
					array(
						'name'       => $l[0],
						'slug'       => $l[1],
						'locale'     => $l[2],
						'rtl'        => 0,
						'term_group' => $i,
						'flag'       => $l[3],
					)
				);
				$this->assertNotInstanceOf( \WP_Error::class, $added, 'Fixture: could not create language ' . $l[1] . '.' );
			}
		}

		register_post_type(
			self::$book,
			array(
				'public'          => true,
				'labels'          => array(
					'name'          => 'Books',
					'singular_name' => 'Book',
				),
				'capability_type' => 'book',
				'map_meta_cap'    => true,
				'supports'        => array( 'title', 'editor' ),
			)
		);
		register_post_type(
			self::$note,
			array(
				'public'   => true,
				'labels'   => array(
					'name'          => 'Notes',
					'singular_name' => 'Note',
				),
				'supports' => array( 'title', 'editor' ),
			)
		);
		add_filter(
			'pll_get_post_types',
			static function ( $types ) {
				$types[ self::$book ] = self::$book;
				unset( $types[ self::$note ] );
				return $types;
			}
		);

		$pll                       = PLL();
		$this->previous_status_pll = array(
			'links' => $pll->links ?? null,
			'posts' => $pll->posts ?? null,
		);
		$model->clean_languages_cache(); // Also drops the cached list of translated post types.
		$pll->links = new \PLL_Admin_Links( $pll );
		$pll->posts = new \PLL_CRUD_Posts( $pll );

		$this->assertTrue( pll_is_translated_post_type( 'post' ), 'Fixture: posts are not translated.' );
		$this->assertTrue( pll_is_translated_post_type( self::$book ), 'Fixture: the book type is not translated.' );
		$this->assertFalse( pll_is_translated_post_type( self::$note ), 'Fixture: the note type must stay untranslated.' );

		// The install's own sample post and page have no language and would add to every count.
		wp_delete_post( 1, true );
		wp_delete_post( 2, true );
		set_current_screen( 'dashboard' ); // So is_admin() is true while the plugin boots.
		$this->grant_book_caps();

		$this->groups = array(
			'A'  => $this->make_group( 'post', array( 'en', 'fr', 'ne' ) ),
			'B'  => $this->make_group( 'post', array( 'en', 'fr' ) ),
			'C'  => $this->make_group( 'post', array( 'en' ) ),
			'D'  => $this->make_group( 'post', array( 'fr' ) ),
			'E'  => $this->make_group( 'post', array( 'en' ), 'draft' ),
			'F'  => $this->make_group( 'post', array( 'en' ), 'trash' ),
			'K1' => $this->make_group( self::$book, array( 'en', 'fr', 'ne' ) ),
			'K2' => $this->make_group( self::$book, array( 'en' ) ),
		);
	}

	/**
	 * Removes what set_up_status_site() added.
	 */
	protected function tear_down_status_site(): void {
		foreach ( array( 'type', 'lang', 'paged', 'page' ) as $key ) {
			unset( $_GET[ $key ] );
		}
		$this->revoke_book_caps();
		_unregister_post_type( self::$book );
		_unregister_post_type( self::$note );
		$pll        = PLL();
		$pll->links = $this->previous_status_pll['links'];
		$pll->posts = $this->previous_status_pll['posts'];
		$pll->model->clean_languages_cache();
	}

	/**
	 * Gives administrators the capabilities of the book type that they lack.
	 *
	 * The type's `cap` object also lists capabilities administrators already have, such as `read`. Those are
	 * not recorded, so revoke_book_caps() leaves them alone.
	 */
	protected function grant_book_caps(): void {
		$role = get_role( 'administrator' );
		$this->assertNotNull( $role );
		foreach ( array_unique( array_values( (array) get_post_type_object( self::$book )->cap ) ) as $cap ) {
			$cap = (string) $cap;
			if ( $role->has_cap( $cap ) ) {
				continue;
			}
			$role->add_cap( $cap );
			$this->granted_book_caps[] = $cap;
		}
		wp_roles()->for_site();
	}

	/**
	 * Takes away the capabilities grant_book_caps() added, and no others.
	 *
	 * The role lives in memory across tests (the database rollback does not reset it), so removing a capability
	 * administrators had before, such as `read`, would leak into every later test.
	 */
	protected function revoke_book_caps(): void {
		$role = get_role( 'administrator' );
		if ( null !== $role ) {
			foreach ( $this->granted_book_caps as $cap ) {
				$role->remove_cap( $cap );
			}
		}
		$this->granted_book_caps = array();
	}

	/**
	 * Posts of one type in the given languages, linked into one translation group.
	 *
	 * @param string   $type   Post type.
	 * @param string[] $langs  Language slugs.
	 * @param string   $status Post status of every member.
	 * @param string   $title  Title; empty for "<type> <lang> #n".
	 * @return array<string, int> Language slug => post ID.
	 */
	protected function make_group( string $type, array $langs, string $status = 'publish', ?string $title = null ): array {
		static $n = 0;
		++$n;
		$group = array();
		foreach ( $langs as $lang ) {
			$id = self::factory()->post->create(
				array(
					'post_type'    => $type,
					'post_status'  => $status,
					'post_title'   => $title ?? ( $type . ' ' . $lang . ' #' . $n ),
					'post_content' => 'Body ' . $n,
				)
			);
			pll_set_post_language( $id, $lang );
			$group[ $lang ] = $id;
		}
		if ( count( $group ) > 1 ) {
			pll_save_post_translations( $group );
		}
		return $group;
	}

	/**
	 * Sets a post's last-modified date.
	 *
	 * @param int    $id   Post.
	 * @param string $date `Y-m-d H:i:s`.
	 */
	protected function set_modified( int $id, string $date ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture.
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_modified'     => $date,
				'post_modified_gmt' => $date,
			),
			array( 'ID' => $id )
		);
		clean_post_cache( $id );
	}

	/**
	 * Stores the module switch and boots a fresh plugin.
	 *
	 * @param bool|null $on The stored `status` switch; null stores no `status` key.
	 */
	protected function boot_status( ?bool $on = null ): Plugin {
		$modules = null === $on ? array() : array( 'status' => $on );
		update_option( Options::OPTION_NAME, array( 'modules' => $modules ) );
		$this->status_plugin = new Plugin();
		$this->status_plugin->boot();
		return $this->status_plugin;
	}

	/**
	 * Control: the `status` module exists and was booted. It fails on a base without the module, which is
	 * what makes every pending test of this suite red first.
	 */
	protected function assert_status_booted(): void {
		$this->assertNotNull( $this->status_plugin, 'boot_status() was not called.' );
		$this->assertArrayHasKey( 'status', $this->status_plugin->registry()->all(), 'No module with id "status" is registered.' );
		$this->assertContains( 'status', $this->status_plugin->registry()->booted(), 'The "status" module did not boot.' );
	}

	/**
	 * A user with the given role, made current.
	 *
	 * @param string $role Role.
	 */
	protected function login( string $role = 'administrator' ): int {
		$id = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $id );
		// Polylang's links object keeps the user it was built for, so build it again for this one.
		$pll        = PLL();
		$pll->links = new \PLL_Admin_Links( $pll );
		return $id;
	}

	/**
	 * Builds the admin menu again for the current user and returns the module's submenu entry.
	 *
	 * @return array<int, string>|null The entry `[ title, capability, slug, … ]`, or null when it is not there.
	 */
	protected function menu_entry(): ?array {
		global $menu, $submenu, $_registered_pages, $_wp_submenu_nopriv, $_wp_menu_nopriv, $_parent_pages, $admin_page_hooks;
		$menu               = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- rebuilt for the test.
		$submenu            = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		$_registered_pages  = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		$_wp_submenu_nopriv = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		$_wp_menu_nopriv    = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		$_parent_pages      = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		$admin_page_hooks   = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		do_action( 'admin_menu' );
		foreach ( (array) ( $submenu['mlang'] ?? array() ) as $entry ) {
			if ( 'cfpll-status' === ( $entry[2] ?? '' ) ) {
				return $entry;
			}
		}
		return null;
	}

	/**
	 * Renders the page for the current user with the given query args.
	 *
	 * @param array<string, string> $args `type`, `lang`, `paged`.
	 * @return string The HTML, or '' when the page is not there for this user.
	 */
	protected function page( array $args = array() ): string {
		foreach ( array( 'type', 'lang', 'paged' ) as $key ) {
			unset( $_GET[ $key ] );
		}
		$_GET['page'] = 'cfpll-status';
		foreach ( $args as $key => $value ) {
			$_GET[ $key ] = $value;
		}
		if ( null === $this->menu_entry() ) {
			return '';
		}
		ob_start();
		do_action( get_plugin_page_hookname( 'cfpll-status', 'mlang' ) );
		return (string) ob_get_clean();
	}

	/**
	 * A DOM for some HTML.
	 *
	 * @param string $html HTML.
	 */
	protected function xpath( string $html ): \DOMXPath {
		$dom = new \DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8"?><div>' . $html . '</div>' );
		libxml_clear_errors();
		return new \DOMXPath( $dom );
	}

	/**
	 * Visible text of some HTML, entities decoded and whitespace collapsed.
	 *
	 * @param string $html HTML.
	 */
	protected function text( string $html ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) ) );
	}

	/**
	 * Visible text of a DOM node.
	 *
	 * @param \DOMNode $node Node.
	 */
	private function node_text( \DOMNode $node ): string {
		return $this->text( (string) $node->textContent ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
	}

	/**
	 * The summary table: post type => column ( language slug or `groups` ) => [ n, text ].
	 *
	 * @param string $html Page HTML.
	 * @return array<string, array<string, array{n: int, text: string}>>
	 */
	protected function summary( string $html ): array {
		$xp   = $this->xpath( $html );
		$cols = array();
		foreach ( $xp->query( '(//table)[1]//thead//th' ) ?: array() as $i => $th ) { // phpcs:ignore Universal.Operators.DisallowShortTernary
			$cols[ $i ] = $this->column_key( $this->node_text( $th ) );
		}
		$labels = array(
			'post'      => 'Posts',
			self::$book => 'Books',
		);
		$out    = array();
		foreach ( $xp->query( '(//table)[1]//tbody/tr' ) ?: array() as $tr ) { // phpcs:ignore Universal.Operators.DisallowShortTernary
			$cells = $xp->query( './th|./td', $tr );
			if ( ! $cells || 0 === $cells->length ) {
				continue;
			}
			$label = $this->node_text( $cells->item( 0 ) );
			$type  = null;
			foreach ( $labels as $slug => $name ) {
				if ( str_starts_with( $label, $name ) ) {
					$type = $slug;
				}
			}
			if ( null === $type ) {
				continue;
			}
			foreach ( $cells as $i => $cell ) {
				$key = $cols[ $i ] ?? '';
				if ( $i > 0 && '' !== $key ) {
					$text                 = $this->node_text( $cell );
					$out[ $type ][ $key ] = array(
						'n'    => preg_match( '/\d+/', $text, $m ) ? (int) $m[0] : -1,
						'text' => $text,
					);
				}
			}
		}
		return $out;
	}

	/**
	 * The language slug or `groups` a column header names, or ''.
	 *
	 * @param string $header Header text.
	 */
	private function column_key( string $header ): string {
		if ( false !== stripos( $header, 'group' ) ) {
			return 'groups';
		}
		foreach ( (array) PLL()->model->get_languages_list() as $lang ) {
			if ( false !== mb_stripos( $header, (string) $lang->name ) || 1 === preg_match( '/\b' . preg_quote( (string) $lang->slug, '/' ) . '\b/i', $header ) ) {
				return (string) $lang->slug;
			}
		}
		return '';
	}

	/**
	 * The rows of a detail view.
	 *
	 * @param string $html Page HTML.
	 * @return array<int, array{text: string, edit: int[], plus: string[]}> `edit` holds the IDs of post.php links, `plus` the hrefs with a `from_post` arg.
	 */
	protected function detail( string $html ): array {
		$xp   = $this->xpath( $html );
		$rows = array();
		foreach ( $xp->query( '(//table)[1]//tbody/tr' ) ?: array() as $tr ) { // phpcs:ignore Universal.Operators.DisallowShortTernary
			$edit = array();
			$plus = array();
			foreach ( $xp->query( './/a[@href]', $tr ) ?: array() as $a ) { // phpcs:ignore Universal.Operators.DisallowShortTernary
				$href = html_entity_decode( (string) $a->getAttribute( 'href' ) );
				if ( str_contains( $href, 'from_post=' ) ) {
					$plus[] = $href;
				} elseif ( preg_match( '/post\.php\?post=(\d+)/', $href, $m ) ) {
					$edit[] = (int) $m[1];
				}
			}
			$rows[] = array(
				'text' => $this->node_text( $tr ),
				'edit' => $edit,
				'plus' => $plus,
			);
			if ( array() === $edit && ! str_contains( $rows[ count( $rows ) - 1 ]['text'], '(not available)' ) ) {
				array_pop( $rows ); // Not a post row: a row of the summary table.
			}
		}
		return $rows;
	}

	/**
	 * Source post IDs of a detail view, in order.
	 *
	 * @param string $html Page HTML.
	 * @return int[]
	 */
	protected function sources( string $html ): array {
		return array_map( static fn( $row ) => $row['edit'][0] ?? 0, $this->detail( $html ) );
	}

	/**
	 * Queries a callback runs that have a Companion frame (outside the tests) on their call stack.
	 *
	 * @param callable $run Callback.
	 * @return string[] The SQL of those queries.
	 */
	protected function our_queries( callable $run ): array {
		$ours     = array();
		$recorder = static function ( $query ) use ( &$ours ) {
			$frames = (array) wp_debug_backtrace_summary( null, 0, false ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_wp_debug_backtrace_summary -- attributes each query to its caller.
			foreach ( $frames as $frame ) {
				$frame = (string) $frame;
				if ( str_starts_with( $frame, 'CompanionForPolylang\\' ) && ! str_starts_with( $frame, 'CompanionForPolylang\\Tests\\' ) ) {
					$ours[] = (string) $query;
					break;
				}
			}
			return $query;
		};
		add_filter( 'query', $recorder, PHP_INT_MAX );
		$run();
		remove_filter( 'query', $recorder, PHP_INT_MAX );
		return $ours;
	}
}
