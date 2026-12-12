<?php
/**
 * Shared site set-up for the BLK tests (docs/specs/block-ids.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Fixtures;

use CompanionForPolylang\Options;
use CompanionForPolylang\Plugin;
use WP_Post;

/**
 * The site of AcfSite (en, fr and ne, media support, Polylang's links, CRUD and sync, the untranslated
 * post type `cfpll_acf_log`) with pretty permalinks; no ACF plugin is needed. The module is found only
 * by its id `blk` and switched on only through `cfpll_settings[modules][blk]`; DUP is on in every
 * copy, because the "+" request is DUP's.
 */
trait BlkSite {

	use AcfSite;

	/**
	 * Plugin instance built by boot_blk().
	 *
	 * @var Plugin|null
	 */
	protected ?Plugin $blk_plugin = null;

	/**
	 * Languages, Polylang's objects, pretty permalinks and an administrator.
	 */
	protected function set_up_blk_site(): void {
		$this->set_up_acf_site();
		$this->set_permalink_structure( '/%postname%/' );
		$this->login();
	}

	/**
	 * Restores Polylang and the request.
	 */
	protected function tear_down_blk_site(): void {
		$this->tear_down_acf_site();
	}

	/**
	 * Switches the module on or off through the stored settings and boots a fresh plugin. DUP is on.
	 *
	 * @param bool                $enabled Value of `cfpll_settings[modules][blk]`.
	 * @param array<string, bool> $others  Other modules' switches; DUP is on unless given.
	 */
	protected function boot_blk( bool $enabled = true, array $others = array() ): Plugin {
		update_option( Options::OPTION_NAME, array( 'modules' => array_merge( array( 'dup' => true ), $others, array( 'blk' => $enabled ) ) ) );
		$this->blk_plugin = new Plugin();
		$this->blk_plugin->boot();
		return $this->blk_plugin;
	}

	/**
	 * Control assertion: the `blk` module exists and was booted. It fails on a base without the module,
	 * which is what makes every pending test of this suite red first.
	 */
	protected function assert_blk_booted(): void {
		$this->assertNotNull( $this->blk_plugin, 'boot_blk() was not called.' );
		$this->assertArrayHasKey( 'blk', $this->blk_plugin->registry()->all(), 'No module with id "blk" is registered.' );
		$this->assertContains( 'blk', $this->blk_plugin->registry()->booted(), 'The "blk" module did not boot.' );
		$this->assertContains( 'dup', $this->blk_plugin->registry()->booted(), 'Fixture: DUP did not boot.' );
	}

	/**
	 * Control assertion for a test of the module switched off: it exists but did not boot.
	 */
	protected function assert_blk_registered_not_booted(): void {
		$this->assertNotNull( $this->blk_plugin, 'boot_blk() was not called.' );
		$this->assertArrayHasKey( 'blk', $this->blk_plugin->registry()->all(), 'No module with id "blk" is registered.' );
		$this->assertNotContains( 'blk', $this->blk_plugin->registry()->booted(), 'The "blk" module booted although it is off.' );
	}

	/**
	 * A published English post (or page) whose content is stored byte for byte, without any save filter.
	 *
	 * @param string $content Post content.
	 * @param string $type    Post type.
	 */
	protected function source_with_content( string $content, string $type = 'page' ): int {
		global $wpdb;
		$id = $this->make_post(
			'en',
			array(
				'post_type'   => $type,
				'post_status' => 'publish',
				'post_title'  => 'Source',
			)
		);
		$wpdb->update( $wpdb->posts, array( 'post_content' => $content ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_post_cache( $id );
		$this->assertSame( $content, get_post_field( 'post_content', $id, 'raw' ), 'Fixture: the content was not stored as is.' );
		return $id;
	}

	/**
	 * The content of the fr translation of a new "+" copy of the given content.
	 *
	 * @param string $content Source content.
	 * @param string $type    Post type of the source.
	 */
	protected function copy_content( string $content, string $type = 'page' ): string {
		return $this->new_translation( $this->source_with_content( $content, $type ) )->post_content;
	}

	/**
	 * A navigation link opener, in the form WordPress saves it.
	 *
	 * @param int    $id    `id` attribute.
	 * @param string $url   `url` attribute.
	 * @param string $kind  `post-type` or `taxonomy`.
	 * @param string $type  Post type or taxonomy.
	 * @param string $block `navigation-link` or `navigation-submenu`.
	 */
	protected static function nav_link( int $id, string $url, string $kind = 'post-type', string $type = 'page', string $block = 'navigation-link' ): string {
		return '<!-- wp:' . $block . ' ' . serialize_block_attributes(
			array(
				'label' => 'Link',
				'type'  => $type,
				'kind'  => $kind,
				'id'    => $id,
				'url'   => $url,
			)
		) . ' /-->';
	}

	/**
	 * Placeholders, as DUP's fixtures use them, each with a `:fr` form for its French translation:
	 * - `{{post:x}}` a post ID; `x` starting with `page` is a page, `pattern` a synced pattern
	 *   (`wp_block`), `log` a post of the untranslated type, `navmenu` a `wp_navigation` post;
	 * - `{{url:x}}` the permalink of `{{post:x}}`, JSON-escaped as `serialize_block_attributes()` writes
	 *   it, so it can stand inside block attributes;
	 * - `{{term:x}}` a category ID and `{{termurl:x}}` its link, JSON-escaped;
	 * - `{{media:x}}` an attachment ID;
	 * - `{{deleted:x}}` the ID of a page that was deleted.
	 * An item gets a French translation only when the case refers to it with `:fr`.
	 *
	 * @param string $text Input and expected text of a case.
	 * @return array<string, string>
	 */
	protected function resolve_placeholders( string $text ): array {
		preg_match_all( '/\{\{(media|post|url|term|termurl|deleted):([a-z0-9_]+)(:fr)?\}\}/', $text, $m, PREG_SET_ORDER );
		$names      = array();
		$translated = array();
		foreach ( $m as $match ) {
			$kind = array(
				'url'     => 'post',
				'termurl' => 'term',
			)[ $match[1] ] ?? $match[1];

			$names[ $kind ][ $match[2] ] = true;
			if ( ! empty( $match[3] ) ) {
				$translated[ $kind ][ $match[2] ] = true;
			}
		}

		$map = array();
		foreach ( array_keys( $names['media'] ?? array() ) as $item ) {
			$pair = array( 'en' => $this->make_attachment( 'en' ) );
			if ( ! empty( $translated['media'][ $item ] ) ) {
				$pair['fr'] = $this->make_attachment( 'fr' );
				$this->link( $pair );
			}
			foreach ( $pair as $lang => $id ) {
				$map[ '{{media:' . $item . ( 'fr' === $lang ? ':fr' : '' ) . '}}' ] = (string) $id;
			}
		}
		foreach ( array_keys( $names['post'] ?? array() ) as $item ) {
			$type = 'post';
			foreach ( array(
				'page'    => 'page',
				'pattern' => 'wp_block',
				'log'     => self::$untranslated_type,
				'navmenu' => 'wp_navigation',
			) as $prefix => $prefix_type ) {
				if ( str_starts_with( $item, $prefix ) ) {
					$type = $prefix_type;
				}
			}
			$args = array(
				'post_type'   => $type,
				'post_status' => 'publish',
				'post_name'   => 'cfpll-' . str_replace( '_', '-', $item ),
			);
			$pair = array( 'en' => self::factory()->post->create( $args ) );
			if ( pll_is_translated_post_type( $type ) ) {
				pll_set_post_language( $pair['en'], 'en' );
				if ( ! empty( $translated['post'][ $item ] ) ) {
					$pair['fr'] = $this->make_post( 'fr', array_merge( $args, array( 'post_name' => $args['post_name'] . '-fr' ) ) );
					$this->link( $pair );
				}
			}
			foreach ( $pair as $lang => $id ) {
				$suffix                                    = 'fr' === $lang ? ':fr' : '';
				$map[ '{{post:' . $item . $suffix . '}}' ] = (string) $id;
				$map[ '{{url:' . $item . $suffix . '}}' ]  = self::json_string( (string) get_permalink( $id ) );
			}
		}
		foreach ( array_keys( $names['term'] ?? array() ) as $item ) {
			$pair = array();
			foreach ( ! empty( $translated['term'][ $item ] ) ? array( 'en', 'fr' ) : array( 'en' ) as $lang ) {
				$pair[ $lang ] = self::factory()->term->create(
					array(
						'taxonomy' => 'category',
						'name'     => $item . ' ' . $lang,
					)
				);
				pll_set_term_language( $pair[ $lang ], $lang );
			}
			if ( isset( $pair['fr'] ) ) {
				pll_save_term_translations( $pair );
			}
			foreach ( $pair as $lang => $id ) {
				$suffix = 'fr' === $lang ? ':fr' : '';
				$link   = get_term_link( $id, 'category' );
				$this->assertIsString( $link, 'Fixture: no term link.' );
				$map[ '{{term:' . $item . $suffix . '}}' ]    = (string) $id;
				$map[ '{{termurl:' . $item . $suffix . '}}' ] = self::json_string( $link );
			}
		}
		foreach ( array_keys( $names['deleted'] ?? array() ) as $item ) {
			$id = $this->make_post( 'en', array( 'post_type' => 'page' ) );
			wp_delete_post( $id, true );
			$this->assertNull( get_post( $id ), 'Fixture: the page was not deleted.' );
			$map[ '{{deleted:' . $item . '}}' ] = (string) $id;
		}
		return $map;
	}

	/**
	 * A string as it stands inside block attributes written by `serialize_block_attributes()`, without
	 * the quotes.
	 *
	 * @param string $value Value.
	 */
	protected static function json_string( string $value ): string {
		return substr( serialize_block_attributes( array( 'u' => $value ) ), 6, -2 );
	}

	/**
	 * Input and expected content of a case of tests/fixtures/blocks/.
	 *
	 * @param string $name Case name.
	 * @return array{0: string, 1: string}
	 */
	protected static function blk_fixture( string $name ): array {
		$dir = dirname( __DIR__, 2 ) . '/fixtures/blocks/';
		return array(
			(string) file_get_contents( $dir . $name . '.input.html' ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local fixture.
			(string) file_get_contents( $dir . $name . '.expected.html' ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local fixture.
		);
	}

	/**
	 * Runs a callback and puts every hook back as it was, so a later boot in the same test starts clean.
	 *
	 * @param callable $run Callback.
	 * @return mixed What the callback returns.
	 */
	protected static function with_hooks_restored( callable $run ) {
		global $wp_filter;
		$saved = array();
		foreach ( $wp_filter as $hook => $wp_hook ) {
			$saved[ $hook ] = clone $wp_hook;
		}
		try {
			return $run();
		} finally {
			$wp_filter = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restores the test's own hooks.
		}
	}
}
