<?php
/**
 * Pure helpers of the TranslatePress import: path rules, text samples and term SEO expansion.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Unit;

use CompanionForPolylang\Compat\TranslatePress\Adapter as TranslatePress;
use CompanionForPolylang\Modules\Tpi\Child;
use CompanionForPolylang\Modules\Tpi\Plan;
use CompanionForPolylang\Modules\Tpi\Verifier;
use WP_UnitTestCase;

/**
 * Helper branches used by plan, verify and extraction.
 */
class TpiHelperTest extends WP_UnitTestCase {

	/**
	 * Invokes a private static method.
	 *
	 * @param class-string $class_name Class.
	 * @param string       $method     Method.
	 * @param mixed        ...$args    Arguments.
	 * @return mixed
	 */
	private function call( string $class_name, string $method, ...$args ): mixed {
		$reflection = new \ReflectionMethod( $class_name, $method );
		$reflection->setAccessible( true );
		return $reflection->invoke( null, ...$args );
	}

	/**
	 * Invokes a private instance method.
	 *
	 * @param object       $target     Object.
	 * @param class-string $class_name Class.
	 * @param string       $method     Method.
	 * @param mixed        ...$args    Arguments.
	 * @return mixed
	 */
	private function call_obj( object $target, string $class_name, string $method, ...$args ): mixed {
		$reflection = new \ReflectionMethod( $class_name, $method );
		$reflection->setAccessible( true );
		return $reflection->invoke( $target, ...$args );
	}

	/**
	 * A Plan without running its constructor.
	 */
	private function blank_plan(): Plan {
		$reflection = new \ReflectionClass( Plan::class );
		return $reflection->newInstanceWithoutConstructor();
	}

	/**
	 * Sets a private property on an object.
	 *
	 * @param object       $target     Object.
	 * @param class-string $class_name Class.
	 * @param string       $property   Property.
	 * @param mixed        $value      Value.
	 */
	private function set_private( object $target, string $class_name, string $property, mixed $value ): void {
		$reflection = new \ReflectionProperty( $class_name, $property );
		$reflection->setAccessible( true );
		$reflection->setValue( $target, $value );
	}

	/**
	 * TranslatePress path rules match exact paths, query strings, home and wildcard prefixes.
	 *
	 * @spec TPI-55
	 */
	public function test_excluded_path_matches_rules(): void {
		$this->assertTrue( $this->call( Plan::class, 'excluded_path_matches', array( 'about' ), '/about/' ) );
		$this->assertTrue( $this->call( Plan::class, 'excluded_path_matches', array( 'about/*' ), '/about/team/?x=1' ) );
		$this->assertFalse( $this->call( Plan::class, 'excluded_path_matches', array( 'about/*' ), '/about/' ) );
		$this->assertFalse( $this->call( Plan::class, 'excluded_path_matches', array( 'about/*' ), '/other/page/' ) );
		$this->assertTrue( $this->call( Plan::class, 'excluded_path_matches', array( '{{home}}' ), '/' ) );
		$this->assertFalse( $this->call( Plan::class, 'excluded_path_matches', array( 'docs' ), '/other/' ) );
	}

	/**
	 * Text helpers replace whole-word term variants and truncate samples and decoded paths.
	 *
	 * @spec TPI-50
	 */
	public function test_verifier_text_helpers(): void {
		$this->assertNull( $this->call( Verifier::class, 'replace_term_occurrence', 'Wool shop', array( 'wool' ) ) );
		$this->assertSame( "\x1f shop", $this->call( Verifier::class, 'replace_term_occurrence', 'wool shop', array( 'wool' ) ) );
		$this->assertNull( $this->call( Verifier::class, 'replace_term_occurrence', 'w shop', array( 'w' ) ) );
		$this->assertSame( "\x1f", $this->call( Verifier::class, 'replace_term_occurrence', 'w', array( 'w' ) ) );
		$this->assertNull( $this->call( Verifier::class, 'replace_term_occurrence', 'wool shop', array( 'w' ) ) );
		$this->assertSame( str_repeat( 'x', 160 ), $this->call( Verifier::class, 'sample', ' ' . str_repeat( 'x', 200 ) . ' ' ) );
		$this->assertSame( '/a b/', $this->call( Verifier::class, 'decoded_path', 'https://example.test/a%20b/' ) );
	}

	/**
	 * Term SEO variable expansion covers site name, separator, description, page and case options.
	 *
	 * @spec TPI-11
	 */
	public function test_child_expands_term_seo_variables_and_candidates(): void {
		$term_id = self::factory()->term->create(
			array(
				'taxonomy'    => 'category',
				'name'        => 'Wool & Yarn',
				'description' => '<p>Soft wool.</p>',
			)
		);
		$term    = get_term( $term_id );
		$this->assertInstanceOf( \WP_Term::class, $term );
		update_option( 'blogname', 'Wool Shop' );
		update_option( 'rank-math-options-titles', array( 'title_separator' => '|' ) );

		$expanded = $this->call( Child::class, 'expand_term_seo', '%sitename% %sep% %term_description% %page% %term(lowercase)% %category(uppercase)% %tag(capitalize)% %custom%', $term, '-' );
		$this->assertSame( 'Wool Shop - Soft wool.  wool &amp; yarn WOOL &AMP; YARN Wool &Amp; Yarn %custom%', $expanded );
		$this->assertSame( '|', $this->call( Child::class, 'title_separator' ) );
		delete_option( 'rank-math-options-titles' );
		update_option( 'wpseo_titles', array( 'separator' => '–' ) );
		$this->assertSame( '–', $this->call( Child::class, 'title_separator' ) );
		delete_option( 'wpseo_titles' );
		$this->assertSame( '-', $this->call( Child::class, 'title_separator' ) );

		$candidates = $this->call( Child::class, 'term_seo_candidates', '%%sep%% %%term%%', $term );
		$this->assertContains( '- Wool &amp; Yarn', $candidates );
		$this->assertContains( '%%sep%% %%term%%', $candidates );
	}

	/**
	 * TranslatePress path setting normalizes arrays, invalid modes and missing options.
	 *
	 * @spec TPI-55
	 */
	public function test_translatepress_translation_paths_setting(): void {
		$previous = get_option( 'trp_advanced_settings' );
		delete_option( 'trp_advanced_settings' );
		$this->assertNull( TranslatePress::translation_paths() );
		update_option( 'trp_advanced_settings', array( 'translateable_content' => 'bad' ) );
		$this->assertNull( TranslatePress::translation_paths() );
		update_option(
			'trp_advanced_settings',
			array(
				'translateable_content' => array(
					'option' => 'exclude',
					'paths'  => array( '/about/', '/docs/' ),
				),
			)
		);
		$this->assertSame(
			array(
				'mode'  => 'exclude',
				'paths' => "/about/\n/docs/",
			),
			TranslatePress::translation_paths()
		);
		update_option(
			'trp_advanced_settings',
			array(
				'translateable_content' => array(
					'option' => 'include',
					'paths'  => ' ',
				),
			)
		);
		$this->assertNull( TranslatePress::translation_paths() );
		if ( false === $previous ) {
			delete_option( 'trp_advanced_settings' );
		} else {
			update_option( 'trp_advanced_settings', $previous );
		}
	}

	/**
	 * TranslatePress settings default the default language, skip invalid locale entries and fall
	 * back to the locale prefix for a URL slug; translation helpers return input without TranslatePress.
	 *
	 * @spec TPI-55
	 */
	public function test_translatepress_settings_and_empty_lookups(): void {
		$previous = get_option( 'trp_settings', false );
		delete_option( 'trp_settings' );
		$this->assertNull( TranslatePress::settings() );
		update_option(
			'trp_settings',
			array(
				'default-language'                     => '',
				'translation-languages'                => array( '', 'fr_FR', 5 ),
				'url-slugs'                            => array( 'fr_FR' => 'Fr' ),
				'add-subdirectory-to-default-language' => 'yes',
			)
		);
		$settings = TranslatePress::settings();
		$this->assertSame( 'en_US', $settings['default'] );
		$this->assertSame(
			array(
				'en_US' => 'en',
				'fr_FR' => 'fr',
			),
			$settings['slugs']
		);
		$this->assertTrue( $settings['default_subdirectory'] );
		if ( false === $previous ) {
			delete_option( 'trp_settings' );
		} else {
			update_option( 'trp_settings', $previous );
		}

		$this->assertSame( array(), TranslatePress::dictionary_exact( 'en_US', 'fr_FR' ) );
		$this->assertSame( array(), TranslatePress::dictionary_containing( 'en_US', 'fr_FR', array() ) );
		$this->assertSame( array(), TranslatePress::gettext_exact( 'fr_FR' ) );
		$this->assertIsString( TranslatePress::translate( '<p>Hello</p>', 'fr_FR' ) );
		$this->assertIsString( TranslatePress::translate_current( '<p>Hello</p>' ) );
	}

	/**
	 * Plan normalizes TranslatePress path rules from the option, resolves default-subdirectory
	 * prefixes and supports exclude and include modes.
	 *
	 * @spec TPI-55
	 */
	public function test_plan_translation_paths_and_exclusion_modes(): void {
		$previous = get_option( 'trp_advanced_settings', false );
		$home     = untrailingslashit( home_url() );
		try {
			update_option(
				'trp_advanced_settings',
				array(
					'translateable_content' => array(
						'option' => 'exclude',
						'paths'  => implode( "\n", array( $home . '/en/about/', $home, '/Docs/Team/', ' ' ) ),
					),
				)
			);
			$plan                       = $this->blank_plan();
			$plan->default              = 'en_US';
			$plan->tp_slugs             = array(
				'en_US' => 'en',
				'fr_FR' => 'fr',
			);
			$plan->default_subdirectory = true;
			$rules                      = $this->call_obj( $plan, Plan::class, 'translation_path_rules' );
			$this->assertSame(
				array(
					'mode'  => 'exclude',
					'paths' => array( 'about', '{{home}}', 'Docs/Team' ),
				),
				$rules
			);
			$this->assertTrue( $plan->is_translation_excluded( '/about/' ) );
			$this->assertTrue( $plan->is_translation_excluded( '/' ) );
			$this->assertFalse( $plan->is_translation_excluded( '/Docs/Team/foo/' ) );

			update_option(
				'trp_advanced_settings',
				array(
					'translateable_content' => array(
						'option' => 'include',
						'paths'  => 'docs/*',
					),
				)
			);
			$include           = $this->blank_plan();
			$include->default  = 'en_US';
			$include->tp_slugs = array(
				'en_US' => 'en',
				'fr_FR' => 'fr',
			);
			$include_rules     = $this->call_obj( $include, Plan::class, 'translation_path_rules' );
			$this->assertSame(
				array(
					'mode'  => 'include',
					'paths' => array( 'docs/*' ),
				),
				$include_rules
			);
			$this->assertFalse( $include->is_translation_excluded( '/docs/team/' ), 'A path matched by include mode is translated.' );
			$this->assertTrue( $include->is_translation_excluded( '/docs/' ), 'The wildcard prefix itself is not matched.' );
			$this->assertTrue( $include->is_translation_excluded( '/other/' ) );

			delete_option( 'trp_advanced_settings' );
			$none           = $this->blank_plan();
			$none->default  = 'en_US';
			$none->tp_slugs = array( 'en_US' => 'en' );
			$this->assertNull( $this->call_obj( $none, Plan::class, 'translation_path_rules' ) );
			$this->assertFalse( $none->is_translation_excluded( '/about/' ) );
		} finally {
			if ( false === $previous ) {
				delete_option( 'trp_advanced_settings' );
			} else {
				update_option( 'trp_advanced_settings', $previous );
			}
		}
	}

	/**
	 * Plan URL-change helpers match term archives, paired paths, redirect target slugs and hreflang lines.
	 *
	 * @spec TPI-55
	 */
	public function test_plan_url_change_matchers(): void {
		$plan              = $this->blank_plan();
		$plan->default     = 'en_US';
		$plan->url_changes = array(
			'category 1: the term archive /a/ changed hreflang',
			'post 2: the address moves from /old/ to /new/',
			'post 3: /old2/ gets new-slug and redirects (301)',
			'category 2: /conflict/ hreflang differs',
		);

		$this->assertFalse( $plan->lists_url_change( '', '' ) );
		$this->assertTrue( $plan->lists_url_change( 'https://example.test/a/', 'https://example.test/a/' ) );
		$this->assertTrue( $plan->lists_url_change( '/old/', '/new/' ) );
		$this->assertFalse( $plan->lists_url_change( '/old2/', '/other/' ) );
		$this->assertFalse( $plan->mentions_url_change( '' ) );
		$this->assertTrue( $plan->mentions_url_change( '/new/' ) );
		$this->assertFalse( $plan->matches_url_change( '/old/', '' ) );
		$this->assertFalse( $plan->matches_url_change( '/x/', '/x/' ) );
		$this->assertTrue( $plan->matches_url_change( '/nope/', '/conflict/' ) );
		$this->assertTrue( $plan->matches_url_change( '/nope2/', '/new-slug/' ) );
		$this->assertFalse( $plan->matches_url_change( '/nope3/', '/absent/' ) );
		$this->assertFalse( $plan->lists_hreflang_change( '' ) );
		$this->assertTrue( $plan->lists_hreflang_change( '/conflict/' ) );
		$this->assertFalse( $plan->lists_hreflang_change( '/new/' ) );
	}

	/**
	 * Plan content-text lookup reads scope texts lazily and matches nodes and raw HTML originals.
	 *
	 * @spec TPI-55
	 */
	public function test_plan_is_content_text_branches(): void {
		$plan = $this->blank_plan();
		$this->assertFalse( $plan->is_content_text( '   ' ), 'Empty visible text is not content; this also fills the empty scope cache.' );
		$this->assertFalse( $plan->is_content_text( '<p>Anything</p>' ) );

		$this->set_private(
			$plan,
			Plan::class,
			'scope_texts',
			array(
				'nodes' => array( 'Hello world' => true ),
				'all'   => '<p>Hello world</p>',
			)
		);
		$this->assertTrue( $plan->is_content_text( 'Hello world' ) );
		$this->assertFalse( $plan->is_content_text( 'Other text' ) );
		$this->assertTrue( $plan->is_content_text( '<p>Hello world</p>' ) );

		$this->set_private(
			$plan,
			Plan::class,
			'scope_texts',
			array(
				'nodes' => array(),
				'all'   => '<p>Raw html only</p>',
			)
		);
		$this->assertTrue( $plan->is_content_text( '<p>Raw html only</p>' ), 'Raw HTML originals match the all-text fallback.' );
	}

	/**
	 * Verifier archive, text difference, hreflang and language-set helper branches.
	 *
	 * @spec TPI-50
	 */
	public function test_verifier_archive_and_comparison_helpers(): void {
		$this->assertNull( $this->call( Verifier::class, 'archive_shape', '   ', array( 'wool' ) ) );
		$this->assertSame( 'TranslatePress "…abcx…", Polylang "…abcy…"', $this->call( Verifier::class, 'text_difference', 'abcx', 'abcy' ) );
		$this->assertTrue(
			$this->call(
				Verifier::class,
				'hreflang_difference',
				array( 'en' => 'a' ),
				array( 'en' => 'x' ),
				array( 'en' => 'y' ),
				array( 'a' => true )
			)
		);
		$this->assertSame(
			array( 'en' => 'u' ),
			$this->call(
				Verifier::class,
				'languages',
				array(
					'x-default' => 'u',
					'en-US'     => 'u',
					'en'        => 'u',
				),
				array()
			)
		);
		$this->assertSame( array( 'wool' ), $this->call( Verifier::class, 'stripped_label_candidates', 'Archive wool' ) );
		$this->assertSame( array( 'wool' ), $this->call( Verifier::class, 'stripped_label_candidates', 'wool Archive' ) );
		$this->assertSame( array(), $this->call( Verifier::class, 'stripped_label_candidates', 'wool' ) );
	}
}
