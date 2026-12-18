<?php
/**
 * The chrome module: when it hooks, what it translates and what it leaves alone
 * (docs/specs/chrome.md, CHROME-03, CHROME-05, CHROME-07 and CHROME-09).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Dependency;
use CompanionForPolylang\Options;
use CompanionForPolylang\Plugin;
use CompanionForPolylang\Tests\Fixtures\DupSite;
use WP_UnitTestCase;

/**
 * Boots the module with a stored dictionary and checks its hooks in the different request contexts.
 */
class ChromeModuleTest extends WP_UnitTestCase {

	use DupSite;

	/**
	 * Booted plugin.
	 *
	 * @var Plugin|null
	 */
	private ?Plugin $chrome_plugin = null;

	/**
	 * Language before the test.
	 *
	 * @var mixed
	 */
	private $previous_curlang = null;

	/**
	 * Languages and post types.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_dup_site();
		$this->set_permalink_structure( '/%postname%/' ); // So a link with a query and a fragment is a valid URL.
		$this->previous_curlang = PLL()->curlang ?? null;
	}

	/**
	 * Restores Polylang (and its current language) and removes the stored dictionary.
	 */
	public function tear_down(): void {
		PLL()->curlang = $this->previous_curlang;
		delete_option( 'cfpll_chrome' );
		set_current_screen( 'front' );
		$this->tear_down_dup_site();
		parent::tear_down();
	}

	/**
	 * Sets Polylang's current language, as the front-end request does.
	 *
	 * @param string $slug Language slug.
	 */
	private function current_language( string $slug ): void {
		$language = PLL()->model->get_language( $slug );
		$this->assertNotFalse( $language, "Fixture: no language {$slug}." );
		PLL()->curlang = $language;
	}

	/**
	 * Stores a dictionary and boots a fresh plugin.
	 *
	 * @param bool                                $enabled    The module switch.
	 * @param array<string, array<string,string>> $dictionary Language slug => ( original => translation ).
	 */
	private function boot_chrome( bool $enabled = true, array $dictionary = array() ): Plugin {
		update_option(
			'cfpll_chrome',
			array(
				'updated'   => '2026-12-18T00:00:00Z',
				'languages' => $dictionary,
			)
		);
		update_option( Options::OPTION_NAME, array( 'modules' => array( 'chrome' => $enabled ) ) );
		$this->chrome_plugin = new Plugin();
		$this->chrome_plugin->boot();
		return $this->chrome_plugin;
	}

	/**
	 * Control assertion: the module exists and was booted.
	 */
	private function assert_chrome_booted(): void {
		$this->assertNotNull( $this->chrome_plugin, 'boot_chrome() was not called.' );
		$this->assertArrayHasKey( 'chrome', $this->chrome_plugin->registry()->all(), 'No module with id "chrome" is registered.' );
		$this->assertContains( 'chrome', $this->chrome_plugin->registry()->booted(), 'The "chrome" module did not boot.' );
	}

	/**
	 * Callbacks of the chrome module on a hook.
	 *
	 * @param string $hook Hook.
	 */
	private function chrome_callbacks( string $hook ): int {
		$count = 0;
		foreach ( (array) ( $GLOBALS['wp_filter'][ $hook ]->callbacks ?? array() ) as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$function = $callback['function'];
				if ( is_array( $function ) && is_object( $function[0] ) && str_starts_with( get_class( $function[0] ), 'CompanionForPolylang\\Modules\\Chrome' ) ) {
					++$count;
				}
			}
		}
		return $count;
	}

	/**
	 * Off unless switched on, and held back while Polylang Pro is active.
	 *
	 * @spec CHROME-03
	 * @group coexistence
	 * @group pending
	 */
	public function test_off_by_default_and_held_back_by_pro(): void {
		delete_option( Options::OPTION_NAME );
		$plugin = new Plugin();
		$plugin->boot();
		$this->assertArrayHasKey( 'chrome', $plugin->registry()->all() );
		$this->assertNotContains( 'chrome', $plugin->registry()->booted(), 'Off by default.' );
		$this->assertTrue( $plugin->registry()->all()['chrome']->overlaps_pro() );

		$fresh  = new Plugin();
		$booted = $fresh->registry()->boot( array( 'chrome' => true ), Dependency::PRO_ACTIVE, $fresh->adapter() );
		$this->assertNotContains( 'chrome', $booted, 'Not booted while POLYLANG_PRO is defined.' );
		$this->assertSame( array(), $fresh->registry()->blocked_by_pro() === array() ? array() : array_diff( $fresh->registry()->blocked_by_pro(), array( 'chrome' ) ), 'The module is held back by Pro, not something else.' );
	}

	/**
	 * Rendered chrome is translated in a non-default language, post content and titles are not,
	 * and the default language is unchanged.
	 *
	 * @spec CHROME-04
	 * @group pending
	 */
	public function test_rendered_chrome_is_translated(): void {
		$this->current_language( 'fr' );
		$this->boot_chrome( true, array( 'fr' => array( 'The Journal' => 'Le Journal' ) ) );
		$this->assert_chrome_booted();

		$module = $this->chrome_plugin->registry()->all()['chrome'];
		$chrome = array(
			'blockName' => 'core/template-part',
			'attrs'     => array(),
		);
		$this->assertSame( '<h1>Le Journal</h1>', $module->render_block( '<h1>The Journal</h1>', $chrome ) );
		$this->assertSame(
			'<p>The Journal</p>',
			$module->render_block(
				'<p>The Journal</p>',
				array(
					'blockName' => 'core/post-content',
					'attrs'     => array(),
				)
			),
			'Post content is Polylang\'s business.'
		);

		$this->current_language( 'en' );
		$this->assertSame( '<h1>The Journal</h1>', $module->render_block( '<h1>The Journal</h1>', $chrome ), 'The default language keeps the source chrome.' );
	}

	/**
	 * Links inside translated chrome point at the translated post, keep their query and fragment,
	 * and stay when there is no translation or the target is already in the language.
	 *
	 * @spec CHROME-05
	 * @group pending
	 */
	public function test_links_in_chrome_point_to_the_translation(): void {
		$en    = $this->make_post(
			'en',
			array(
				'post_title'  => 'Story',
				'post_status' => 'publish',
			)
		);
		$fr    = $this->make_post(
			'fr',
			array(
				'post_title'  => 'Récit',
				'post_status' => 'publish',
			)
		);
		$alone = $this->make_post(
			'en',
			array(
				'post_title'  => 'Alone',
				'post_status' => 'publish',
			)
		);
		pll_save_post_translations(
			array(
				'en' => $en,
				'fr' => $fr,
			)
		);
		$this->assertSame( $fr, (int) pll_get_post( $en, 'fr' ), 'Fixture: the posts are linked.' );

		$this->current_language( 'fr' );
		$this->boot_chrome(
			true,
			array(
				'fr' => array(
					'Read more' => '<a href="' . get_permalink( $en ) . '?x=1#top">our story</a>',
					'Visit'     => '<a href="' . get_permalink( $alone ) . '">alone</a> <a href="' . get_permalink( $fr ) . '">already fr</a>',
				),
			)
		);
		$this->assert_chrome_booted();
		$module = $this->chrome_plugin->registry()->all()['chrome'];
		$chrome = array(
			'blockName' => 'core/paragraph',
			'attrs'     => array(),
		);

		$out = $module->render_block( '<p>Read more</p>', $chrome );
		$this->assertStringContainsString( 'href="' . get_permalink( $fr ) . '?x=1#top"', $out, 'The link is mapped, query and fragment kept.' );

		$out = $module->render_block( '<p>Visit</p>', $chrome );
		$this->assertStringContainsString( 'href="' . get_permalink( $alone ) . '"', $out, 'No translation, no change.' );
		$this->assertStringContainsString( 'href="' . get_permalink( $fr ) . '"', $out, 'A link already in the language stays.' );
	}

	/**
	 * A theme or plugin string uses the dictionary in the front end of its language only, and is
	 * left alone when another filter already changed it.
	 *
	 * @spec CHROME-07
	 * @group pending
	 */
	public function test_gettext_uses_the_dictionary(): void {
		$this->current_language( 'fr' );
		$this->boot_chrome( true, array( 'fr' => array( 'Search' => 'Rechercher' ) ) );
		$this->assert_chrome_booted();

		$module = $this->chrome_plugin->registry()->all()['chrome'];
		$this->assertSame( 'Rechercher', $module->gettext( 'Search', 'Search', 'theme' ) );
		$this->assertSame( 'Rechercher', $module->gettext( 'Search', 'Search', 'other-domain' ), 'Only the string matters, not the domain.' );
		$this->assertSame( 'Choisi', $module->gettext( 'Choisi', 'Search', 'theme' ), 'A translation another filter made is not replaced.' );
	}

	/**
	 * The default language reads no dictionary, and a non-default request reads it at most once.
	 *
	 * @spec CHROME-09
	 * @group performance
	 * @group pending
	 */
	public function test_the_dictionary_is_read_at_most_once_and_never_in_the_default_language(): void {
		$reads = 0;
		add_filter(
			'pre_option_cfpll_chrome',
			static function () use ( &$reads ) {
				++$reads;
				return false;
			}
		);
		$chrome = array(
			'blockName' => 'core/template-part',
			'attrs'     => array(),
		);

		$this->current_language( 'en' );
		$this->boot_chrome( true, array( 'fr' => array( 'The Journal' => 'Le Journal' ) ) );
		$module = $this->chrome_plugin->registry()->all()['chrome'];
		$reads  = 0;
		$module->render_block( '<h1>The Journal</h1>', $chrome );
		$this->assertSame( 0, $reads, 'The default language does not read the dictionary.' );

		$this->current_language( 'fr' );
		$this->chrome_plugin = new Plugin();
		$this->chrome_plugin->boot();
		$module = $this->chrome_plugin->registry()->all()['chrome'];
		$reads  = 0;
		$module->render_block( '<h1>The Journal</h1>', $chrome );
		$module->render_block( '<h1>About us</h1>', $chrome );
		$this->assertSame( 1, $reads, 'At most one read per request, no query per string.' );
	}

	/**
	 * An admin request adds no chrome hook and reads no dictionary.
	 *
	 * @spec CHROME-09
	 * @group performance
	 * @group pending
	 */
	public function test_an_admin_request_adds_no_hooks(): void {
		set_current_screen( 'dashboard' );
		$reads = 0;
		add_filter(
			'pre_option_cfpll_chrome',
			static function () use ( &$reads ) {
				++$reads;
				return false;
			}
		);
		$this->current_language( 'fr' );
		$this->boot_chrome( true, array( 'fr' => array( 'X' => 'Y' ) ) );
		$this->assert_chrome_booted();
		$reads = 0;

		$this->assertSame( 0, $this->chrome_callbacks( 'render_block' ) );
		$this->assertSame( 0, $this->chrome_callbacks( 'gettext' ) );
		$this->assertSame( 0, $reads );
	}
}
