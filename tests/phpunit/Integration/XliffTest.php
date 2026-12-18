<?php
/**
 * Tests for the XLIFF export/import module (docs/specs/xliff.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Dependency;
use CompanionForPolylang\Modules\Xliff\Exporter;
use CompanionForPolylang\Modules\Xliff\Importer;
use CompanionForPolylang\Modules\Xliff\XliffModule;
use CompanionForPolylang\Options;
use CompanionForPolylang\Plugin;
use CompanionForPolylang\Tests\Fixtures\DupSite;
use WPDieException;
use WP_UnitTestCase;

/**
 * The module is driven at its public surface: `Exporter::export()` returns the XLIFF document,
 * `Importer::import()` writes targets to existing translations and reports unit counts, and the
 * module registers `admin_post_cfpll_xliff_export` / `admin_post_cfpll_xliff_import` handlers
 * (`handle_export()` / `handle_import()`) gated by the `edit_posts` capability and the
 * `cfpll_xliff_export` / `cfpll_xliff_import` nonces. Settings live in
 * `cfpll_settings[xliff][meta_keys]` (one key per line).
 *
 * Every test asserts the module registered and booted first (the control that makes it red on a
 * base without the module), then checks the behaviour.
 */
class XliffTest extends WP_UnitTestCase {

	use DupSite;

	/**
	 * Plugin instance built by boot_xliff().
	 *
	 * @var Plugin|null
	 */
	private ?Plugin $xliff_plugin = null;

	/**
	 * Languages and post types from the shared DUP fixture site.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_dup_site();
	}

	/**
	 * Clears the simulated request.
	 */
	public function tear_down(): void {
		foreach ( array( '_wpnonce', 'source_lang', 'target_lang', 'cfpll_notice', 'updated', 'skipped' ) as $key ) {
			unset( $_REQUEST[ $key ], $_GET[ $key ] );
		}
		$this->tear_down_dup_site();
		parent::tear_down();
	}

	/**
	 * Switches the module on (or off) through the stored settings and boots a fresh plugin.
	 *
	 * @param bool   $enabled   Value of `cfpll_settings[modules][xliff]`.
	 * @param string $meta_keys The `meta_keys` setting (one key per line).
	 */
	private function boot_xliff( bool $enabled = true, string $meta_keys = '' ): Plugin {
		update_option(
			Options::OPTION_NAME,
			array(
				'modules' => array( 'xliff' => $enabled ),
				'xliff'   => array( 'meta_keys' => $meta_keys ),
			)
		);
		$this->xliff_plugin = new Plugin();
		$this->xliff_plugin->boot();
		return $this->xliff_plugin;
	}

	/**
	 * Control assertion: the `xliff` module exists and was booted.
	 */
	private function assert_xliff_booted(): void {
		$this->assertNotNull( $this->xliff_plugin, 'boot_xliff() was not called.' );
		$this->assertArrayHasKey( 'xliff', $this->xliff_plugin->registry()->all(), 'No module with id "xliff" is registered.' );
		$this->assertContains( 'xliff', $this->xliff_plugin->registry()->booted(), 'The "xliff" module did not boot.' );
	}

	/**
	 * A published English post of the translated fixture type.
	 *
	 * @param array<string, mixed> $args Overrides.
	 */
	private function source_post( array $args = array() ): int {
		$defaults = array(
			'post_type'    => self::$book,
			'post_status'  => 'publish',
			'post_title'   => 'Source title',
			'post_content' => '<p>Source content</p>',
			'post_excerpt' => 'Source excerpt',
		);
		return $this->make_post( 'en', wp_slash( array_merge( $defaults, $args ) ) );
	}

	/**
	 * An English post and its linked French translation, both of the translated fixture type.
	 *
	 * @param array<string, mixed> $en_args English post arguments.
	 * @param array<string, mixed> $fr_args French post arguments.
	 * @return array{0: int, 1: int} [ English ID, French ID ].
	 */
	private function linked_pair( array $en_args = array(), array $fr_args = array() ): array {
		$en = $this->source_post( $en_args );
		$fr = $this->make_post(
			'fr',
			wp_slash(
				array_merge(
					array(
						'post_type'    => self::$book,
						'post_status'  => 'publish',
						'post_title'   => 'Titre source',
						'post_content' => '<p>Contenu source</p>',
						'post_excerpt' => 'Résumé source',
					),
					$fr_args
				)
			)
		);
		$this->link_pair( $en, $fr );
		$this->assertSame( $fr, (int) pll_get_post( $en, 'fr' ), 'Fixture: the pair is not linked.' );
		return array( $en, $fr );
	}

	/**
	 * Title, content, excerpt and the `price` meta of a post, for before/after comparisons.
	 *
	 * @param int $id Post.
	 * @return array<string, mixed>
	 */
	private function snapshot( int $id ): array {
		$post = get_post( $id );
		return array(
			'title'   => $post->post_title,
			'content' => $post->post_content,
			'excerpt' => $post->post_excerpt,
			'price'   => get_post_meta( $id, 'price', true ),
		);
	}

	/**
	 * The trans-units of an XLIFF document, in document order.
	 *
	 * @param string $xml Document.
	 * @return array<int, array{id: string, source: string, target: string|null}>
	 */
	private function units( string $xml ): array {
		$dom      = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$loaded   = $dom->loadXML( $xml );
		libxml_use_internal_errors( $previous );
		$this->assertNotFalse( $loaded, 'The document is not well-formed XML: ' . $xml );
		$units = array();
		foreach ( $dom->getElementsByTagNameNS( '*', 'trans-unit' ) as $unit ) {
			$source  = $unit->getElementsByTagNameNS( '*', 'source' )->item( 0 );
			$target  = $unit->getElementsByTagNameNS( '*', 'target' )->item( 0 );
			$units[] = array(
				'id'     => $unit->getAttribute( 'id' ),
				'source' => null === $source ? '' : $source->textContent, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
				'target' => null === $target ? null : $target->textContent, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
			);
		}
		return $units;
	}

	/**
	 * The `<file>` attributes of an XLIFF document.
	 *
	 * @param string $xml Document.
	 * @return array<string, string>
	 */
	private function file_attributes( string $xml ): array {
		$dom      = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$loaded   = $dom->loadXML( $xml );
		libxml_use_internal_errors( $previous );
		$this->assertNotFalse( $loaded, 'The document is not well-formed XML: ' . $xml );
		$file = $dom->getElementsByTagNameNS( '*', 'file' )->item( 0 );
		$this->assertNotNull( $file, 'The document has no <file> element.' );
		return array(
			'source-language' => $file->getAttribute( 'source-language' ),
			'target-language' => $file->getAttribute( 'target-language' ),
			'version'         => $dom->documentElement->getAttribute( 'version' ), // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
		);
	}

	/**
	 * An XLIFF document holding the given units, for import tests.
	 *
	 * @param array<int, array{0: string, 1: string, 2: string}> $units [ id, source, target ] per unit.
	 */
	private function xliff_doc( array $units ): string {
		$body = '';
		foreach ( $units as $unit ) {
			$body .= '<trans-unit id="' . esc_attr( $unit[0] ) . '"><source>'
				. htmlspecialchars( $unit[1], ENT_QUOTES | ENT_XML1, 'UTF-8' ) . '</source><target>'
				. htmlspecialchars( $unit[2], ENT_QUOTES | ENT_XML1, 'UTF-8' ) . '</target></trans-unit>' . "\n";
		}
		return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
			. '<xliff version="1.2" xmlns="urn:oasis:names:tc:xliff:document:1.2">'
			. '<file source-language="en" target-language="fr" datatype="plaintext"><body>' . "\n"
			. $body
			. '</body></file></xliff>' . "\n";
	}

	/**
	 * A whitespace-insensitive canonical form of an XML document, for fixture comparison.
	 *
	 * @param string $xml Document.
	 */
	private function canonical( string $xml ): string {
		$dom      = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$loaded   = $dom->loadXML( $xml );
		libxml_use_internal_errors( $previous );
		$this->assertNotFalse( $loaded, 'Not well-formed XML: ' . $xml );
		$strip = static function ( \DOMNode $node ) use ( &$strip ): void {
			foreach ( iterator_to_array( $node->childNodes ) as $child ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
				if ( $child instanceof \DOMText && '' === trim( $child->textContent ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
					$node->removeChild( $child );
				} else {
					$strip( $child );
				}
			}
		};
		$strip( $dom );
		return (string) $dom->saveXML();
	}

	/**
	 * @spec XLIFF-01
	 */
	public function test_export_holds_one_unit_per_field_in_order(): void {
		$this->boot_xliff();
		$this->assert_xliff_booted();
		$this->login();
		$p1 = $this->source_post(
			array(
				'post_title'   => 'First',
				'post_content' => 'Body one',
				'post_excerpt' => 'Excerpt one',
			)
		);
		$p2 = $this->source_post(
			array(
				'post_title'   => 'Second',
				'post_content' => 'Body two',
				'post_excerpt' => 'Excerpt two',
			)
		);

		$xml   = Exporter::export( 'en', 'fr' );
		$attrs = $this->file_attributes( $xml );
		$this->assertSame( 'en', $attrs['source-language'] );
		$this->assertSame( 'fr', $attrs['target-language'] );
		$this->assertSame( '1.2', $attrs['version'] );

		$units = $this->units( $xml );
		$this->assertSame(
			array(
				$p1 . ':title',
				$p1 . ':content',
				$p1 . ':excerpt',
				$p2 . ':title',
				$p2 . ':content',
				$p2 . ':excerpt',
			),
			array_column( $units, 'id' )
		);
		$this->assertSame(
			array( 'First', 'Body one', 'Excerpt one', 'Second', 'Body two', 'Excerpt two' ),
			array_column( $units, 'source' )
		);
		foreach ( $units as $unit ) {
			$this->assertSame( '', $unit['target'], 'Export targets start empty.' );
		}

		// Control: a meta key in the setting is exported after the excerpt.
		update_post_meta( $p1, 'price', '42' );
		$this->boot_xliff( true, 'price' );
		$units = $this->units( Exporter::export( 'en', 'fr' ) );
		$this->assertContains( $p1 . ':price', array_column( $units, 'id' ) );
		foreach ( $units as $unit ) {
			if ( $p1 . ':price' === $unit['id'] ) {
				$this->assertSame( '42', $unit['source'] );
			}
		}
	}

	/**
	 * @spec XLIFF-01
	 */
	public function test_export_replaces_an_invalid_utf8_field_with_an_empty_pair(): void {
		$this->boot_xliff( true, 'price' );
		$this->assert_xliff_booted();
		$this->login();
		$p1 = $this->source_post( array( 'post_excerpt' => 'Good excerpt' ) );
		update_post_meta( $p1, 'price', '42' );
		// MariaDB refuses invalid UTF-8 in a utf8mb4 column, so the broken bytes are served from memory
		// through the documented get_post_metadata filter, as a corrupted import would serve them.
		add_filter(
			'get_post_metadata',
			static function ( $value, $object_id, $meta_key, $single ) use ( $p1 ) {
				if ( $p1 === $object_id && 'price' === $meta_key && $single ) {
					return "Bad \xC3\x28 value";
				}
				return $value;
			},
			10,
			4
		);

		$units = $this->units( Exporter::export( 'en', 'fr', array( $p1 ) ) );
		$by_id = array();
		foreach ( $units as $unit ) {
			$by_id[ $unit['id'] ] = $unit;
		}
		$this->assertSame( '', $by_id[ $p1 . ':price' ]['source'] );
		$this->assertSame( '', $by_id[ $p1 . ':price' ]['target'] );
		$this->assertSame( 'Good excerpt', $by_id[ $p1 . ':excerpt' ]['source'], 'The other fields still export.' );
	}

	/**
	 * @spec XLIFF-02
	 */
	public function test_export_only_source_language_posts_of_translated_types(): void {
		$this->boot_xliff();
		$this->assert_xliff_booted();
		$this->login();
		$book      = $this->source_post( array( 'post_excerpt' => '' ) );
		$untrans   = $this->make_post(
			'en',
			wp_slash(
				array(
					'post_type'  => self::$memo,
					'post_title' => 'Memo',
				)
			)
		);
		$french    = $this->make_post(
			'fr',
			wp_slash(
				array(
					'post_type'  => self::$book,
					'post_title' => 'Français',
				)
			)
		);
		$units     = $this->units( Exporter::export( 'en', 'fr' ) );
		$ids       = array_column( $units, 'id' );
		$published = array_unique( array_map( static fn( string $id ): string => strtok( $id, ':' ), $ids ) );

		$this->assertSame( array( (string) $book ), array_values( $published ) );
		$this->assertNotContains( (string) $untrans, $published, 'An untranslated post type is not exported.' );
		$this->assertNotContains( (string) $french, $published, 'A post in another language is not exported.' );
		$this->assertContains( $book . ':excerpt', $ids, 'An empty excerpt still gets a unit.' );
		foreach ( $units as $unit ) {
			if ( $book . ':excerpt' === $unit['id'] ) {
				$this->assertSame( '', $unit['source'] );
				$this->assertSame( '', $unit['target'] );
			}
		}
	}

	/**
	 * @spec XLIFF-03
	 */
	public function test_export_respects_the_meta_allow_list(): void {
		$this->boot_xliff( true, "price\nmissing_key" );
		$this->assert_xliff_booted();
		$this->login();
		$p1 = $this->source_post();
		update_post_meta( $p1, 'price', '42' );
		update_post_meta( $p1, 'secret_note', 'hidden value' );

		$xml = Exporter::export( 'en', 'fr', array( $p1 ) );
		$this->assertStringContainsString( $p1 . ':price', $xml );
		$this->assertStringContainsString( '>42<', $xml );
		$this->assertStringNotContainsString( 'secret_note', $xml );
		$this->assertStringNotContainsString( 'hidden value', $xml );
		$this->assertStringNotContainsString( ':missing_key', $xml, 'A setting key no post has makes no unit and no error.' );
	}

	/**
	 * @spec XLIFF-04
	 */
	public function test_import_writes_targets_to_the_translation_only(): void {
		$this->boot_xliff( true, 'price' );
		$this->assert_xliff_booted();
		$this->login();
		list( $en, $fr ) = $this->linked_pair();
		update_post_meta( $fr, 'price', '0' );
		$before = $this->snapshot( $en );

		$report = Importer::import(
			$this->xliff_doc(
				array(
					array( $en . ':title', 'Source title', 'Titre traduit' ),
					array( $en . ':content', '<p>Source content</p>', '<p>Contenu traduit</p>' ),
					array( $en . ':excerpt', 'Source excerpt', 'Résumé traduit' ),
					array( $en . ':price', '', '99' ),
				)
			),
			'fr'
		);

		$this->assertSame( array(), $report['errors'] );
		$this->assertSame( 4, $report['updated'] );
		$after = $this->snapshot( $fr );
		$this->assertSame( 'Titre traduit', $after['title'] );
		$this->assertSame( '<p>Contenu traduit</p>', $after['content'] );
		$this->assertSame( 'Résumé traduit', $after['excerpt'] );
		$this->assertSame( '99', (string) $after['price'] );
		$this->assertSame( $before, $this->snapshot( $en ), 'The source post is unchanged field for field.' );
	}

	/**
	 * @spec XLIFF-05
	 */
	public function test_import_skips_a_post_whose_translation_does_not_exist(): void {
		$this->boot_xliff();
		$this->assert_xliff_booted();
		$this->login();
		$orphan          = $this->source_post( array( 'post_title' => 'Orphan' ) );
		list( $en, $fr ) = $this->linked_pair();
		$fr_before       = $this->snapshot( $fr );
		$fr_count        = count(
			get_posts(
				array(
					'post_type'      => self::$book,
					'lang'           => 'fr',
					'posts_per_page' => -1,
					'fields'         => 'ids',
				)
			)
		);

		$report = Importer::import(
			$this->xliff_doc(
				array(
					array( $orphan . ':title', 'Orphan', 'Orphelin' ),
					array( $orphan . ':content', 'x', 'y' ),
					array( $en . ':title', 'Source title', 'Titre traduit' ),
				)
			),
			'fr'
		);

		$this->assertSame( 1, $report['updated'], 'Control: the existing translation is updated.' );
		$this->assertSame( 'Titre traduit', $this->snapshot( $fr )['title'] );
		$this->assertSame( 2, $report['skipped'], 'The missing translation counts as skipped.' );
		$this->assertEmpty( pll_get_post( $orphan, 'fr' ), 'No translation is created.' );
		$this->assertSame(
			$fr_count,
			count(
				get_posts(
					array(
						'post_type'      => self::$book,
						'lang'           => 'fr',
						'posts_per_page' => -1,
						'fields'         => 'ids',
					)
				)
			)
		);
		$this->assertNotSame( $fr_before['title'], $this->snapshot( $fr )['title'] );
	}

	/**
	 * @spec XLIFF-05
	 */
	public function test_import_skips_a_trashed_translation(): void {
		$this->boot_xliff();
		$this->assert_xliff_booted();
		$this->login();
		list( $en, $fr ) = $this->linked_pair();
		wp_trash_post( $fr );
		$this->assertSame( 'trash', get_post_status( $fr ), 'Fixture: the translation is trashed.' );

		$report = Importer::import( $this->xliff_doc( array( array( $en . ':title', 'Source title', 'Titre traduit' ) ) ), 'fr' );

		$this->assertSame( 0, $report['updated'] );
		$this->assertSame( 1, $report['skipped'] );
		$this->assertSame( 'trash', get_post_status( $fr ), 'Nothing is restored.' );
	}

	/**
	 * @spec XLIFF-06
	 */
	public function test_import_empty_target_keeps_the_current_value(): void {
		$this->boot_xliff();
		$this->assert_xliff_booted();
		$this->login();
		list( $en, $fr ) = $this->linked_pair();
		$verbatim        = "<b>\"Cité\"</b>\nDeuxième ligne";

		$report = Importer::import(
			$this->xliff_doc(
				array(
					array( $en . ':title', 'Source title', '' ),
					array( $en . ':content', '<p>Source content</p>', '<p>Contenu traduit</p>' ),
					array( $en . ':excerpt', 'Source excerpt', $verbatim ),
				)
			),
			'fr'
		);

		$this->assertSame( array(), $report['errors'] );
		$after = $this->snapshot( $fr );
		$this->assertSame( 'Titre source', $after['title'], 'An empty target keeps the current value.' );
		$this->assertSame( '<p>Contenu traduit</p>', $after['content'] );
		$this->assertSame( $verbatim, $after['excerpt'], 'Markup, quotes and newlines are stored verbatim.' );
	}

	/**
	 * @spec XLIFF-07
	 * @group security
	 */
	public function test_import_refuses_malformed_foreign_and_xxe_documents(): void {
		$this->boot_xliff();
		$this->assert_xliff_booted();
		$this->login();
		list( $en, $fr ) = $this->linked_pair( array(), array( 'post_title' => 'Titre avant' ) );
		$before          = $this->snapshot( $fr );

		$payloads = array(
			'not xml'         => 'this is not xml {{{',
			'foreign root'    => '<?xml version="1.0"?><notxliff><file/></notxliff>',
			'external entity' => '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
				. '<!DOCTYPE xliff [ <!ENTITY xxe SYSTEM "file:///etc/passwd"> ]>' . "\n"
				. '<xliff version="1.2" xmlns="urn:oasis:names:tc:xliff:document:1.2"><file source-language="en" target-language="fr"><body>'
				. '<trans-unit id="' . $en . ':title"><source>Source title</source><target>&xxe;</target></trans-unit>'
				. '</body></file></xliff>',
		);
		foreach ( $payloads as $label => $xml ) {
			$report = Importer::import( $xml, 'fr' );
			$this->assertNotEmpty( $report['errors'], $label . ': an error is reported.' );
			$this->assertSame( 0, $report['updated'], $label . ': nothing is imported.' );
			$this->assertSame( $before, $this->snapshot( $fr ), $label . ': nothing is written.' );
		}
		$this->assertStringNotContainsString( 'root:', (string) $this->snapshot( $fr )['title'], 'No external resource is fetched.' );
	}

	/**
	 * @spec XLIFF-08
	 * @group security
	 */
	public function test_handlers_refuse_low_capability_and_bad_nonce(): void {
		$this->boot_xliff();
		$this->assert_xliff_booted();
		$module          = $this->xliff_plugin->registry()->all()['xliff'];
		list( $en, $fr ) = $this->linked_pair();
		$before          = $this->snapshot( $fr );

		// Control: an administrator's export works at the API the handlers wrap.
		$this->login();
		$this->assertNotSame( '', Exporter::export( 'en', 'fr', array( $en ) ) );

		$refusals = array(
			'subscriber export'      => function () use ( $module ): void {
				$this->login( 'subscriber' );
				$_REQUEST['_wpnonce'] = wp_create_nonce( 'cfpll_xliff_export' );
				$module->handle_export();
			},
			'admin bad nonce export' => function () use ( $module ): void {
				$this->login();
				$_REQUEST['_wpnonce'] = 'stale';
				$module->handle_export();
			},
			'subscriber import'      => function () use ( $module ): void {
				$this->login( 'subscriber' );
				$_REQUEST['_wpnonce'] = wp_create_nonce( 'cfpll_xliff_import' );
				$module->handle_import();
			},
			'admin bad nonce import' => function () use ( $module ): void {
				$this->login();
				$_REQUEST['_wpnonce'] = 'stale';
				$module->handle_import();
			},
		);
		foreach ( $refusals as $label => $attempt ) {
			ob_start();
			try {
				$attempt();
				$output = (string) ob_get_clean();
				$this->fail( $label . ': the handler did not refuse.' );
			} catch ( WPDieException $e ) {
				$output = (string) ob_get_clean();
			}
			$this->assertSame( '', $output, $label . ': no file is downloaded.' );
			$this->assertSame( $before, $this->snapshot( $fr ), $label . ': nothing is written.' );
		}
	}

	/**
	 * @spec XLIFF-09
	 * @group security
	 */
	public function test_import_first_duplicate_unit_wins(): void {
		$this->boot_xliff();
		$this->assert_xliff_booted();
		$this->login();
		list( $en, $fr ) = $this->linked_pair();

		$report = Importer::import(
			$this->xliff_doc(
				array(
					array( $en . ':title', 'Source title', 'Premier' ),
					array( $en . ':title', 'Source title', 'Deuxième' ),
				)
			),
			'fr'
		);

		$this->assertSame( 'Premier', $this->snapshot( $fr )['title'] );
		$this->assertSame( 1, $report['updated'] );
		$this->assertSame( 1, $report['skipped'], 'The later duplicate is counted as skipped.' );
	}

	/**
	 * @spec XLIFF-10
	 * @group coexistence
	 */
	public function test_module_off_and_pro_offer_no_screen_or_handler(): void {
		// Off: registered, not booted, no handler.
		$this->boot_xliff( false );
		$this->assertArrayHasKey( 'xliff', $this->xliff_plugin->registry()->all(), 'No module with id "xliff" is registered.' );
		$this->assertNotContains( 'xliff', $this->xliff_plugin->registry()->booted(), 'Off by default.' );
		$this->assertTrue( $this->xliff_plugin->registry()->all()['xliff']->overlaps_pro() );
		$this->assertFalse( has_action( 'admin_post_cfpll_xliff_export' ) );

		// Pro: stays off even when switched on.
		$plugin = new Plugin();
		$this->assertArrayHasKey( 'xliff', $plugin->registry()->all() );
		$booted = $plugin->registry()->boot( array( 'xliff' => true ), Dependency::PRO_ACTIVE, $plugin->adapter() );
		$this->assertNotContains( 'xliff', $booted );
		$this->assertFalse( has_action( 'admin_post_cfpll_xliff_export' ) );

		// Control: on and no Pro, the handlers are offered.
		$this->boot_xliff( true );
		$this->assert_xliff_booted();
		$this->assertNotFalse( has_action( 'admin_post_cfpll_xliff_export' ) );
		$this->assertNotFalse( has_action( 'admin_post_cfpll_xliff_import' ) );
	}

	/**
	 * @spec XLIFF-11
	 * @group performance
	 */
	public function test_front_page_adds_no_query_or_front_hook(): void {
		global $wpdb;
		$front_hooks = array( 'wp', 'template_redirect', 'the_content', 'wp_head', 'init' );
		$count_hooks = static function () use ( $front_hooks ): array {
			$counts = array();
			foreach ( $front_hooks as $hook ) {
				$counts[ $hook ] = isset( $GLOBALS['wp_filter'][ $hook ] ) ? count( $GLOBALS['wp_filter'][ $hook ]->callbacks ) : 0;
			}
			return $counts;
		};
		$measure     = function () use ( $wpdb ): int {
			wp_cache_flush();
			$before = $wpdb->num_queries;
			$this->go_to( home_url( '/' ) );
			return $wpdb->num_queries - $before;
		};

		// Off: warm, then measure the front page and the front-end hook stack.
		$this->boot_xliff( false );
		$this->login();
		$this->go_to( home_url( '/' ) );
		$off_hooks   = $count_hooks();
		$off_queries = $measure();

		// On: the same front page must cost the same, and no front-end hook may appear.
		$this->boot_xliff( true );
		$this->assert_xliff_booted();
		$this->go_to( home_url( '/' ) );
		$this->assertSame( $off_hooks, $count_hooks(), 'The module registers no front-end hook.' );
		$this->assertSame( $off_queries, $measure(), 'The module adds no database query to the front page.' );

		// Control: the export the module exists for still runs.
		$this->assertNotSame( '', Exporter::export( 'en', 'fr' ) );
	}

	/**
	 * @spec XLIFF-12
	 */
	public function test_export_is_byte_identical_when_repeated(): void {
		$this->boot_xliff( true, 'price' );
		$this->assert_xliff_booted();
		$this->login();
		$p1 = $this->source_post();
		update_post_meta( $p1, 'price', '42' );

		$first  = Exporter::export( 'en', 'fr' );
		$second = Exporter::export( 'en', 'fr' );
		$this->assertSame( $first, $second );
	}

	/**
	 * The export request builds the document for two different languages and refuses otherwise;
	 * the import request needs a target language and an uploaded file.
	 *
	 * @spec XLIFF-01
	 * @spec XLIFF-08
	 */
	public function test_screen_requests(): void {
		$this->boot_xliff( true, 'price' );
		$this->assert_xliff_booted();
		$this->login();
		$p1 = $this->source_post();
		update_post_meta( $p1, 'price', '42' );
		$screen = new \CompanionForPolylang\Modules\Xliff\XliffScreen();

		$_REQUEST['source_lang'] = 'en';
		$_REQUEST['target_lang'] = 'fr';
		$document                = $screen->export_document();
		$this->assertNotNull( $document );
		$this->assertStringContainsString( $p1 . ':price', $document );
		$this->assertStringContainsString( 'target-language="fr"', $document );

		$_REQUEST['source_lang'] = 'fr';
		$this->assertNull( $screen->export_document(), 'One language for both sides is refused.' );
		$_REQUEST['source_lang'] = 'xx';
		$this->assertNull( $screen->export_document(), 'A language the site does not have is refused.' );

		$this->assertNull( $screen->import_report(), 'No uploaded file, no report.' );
	}

	/**
	 * Per-post capability checks: export leaves out other users' drafts, private and password-protected
	 * posts, and import skips translations the current user cannot edit.
	 *
	 * @spec XLIFF-08
	 * @group security
	 */
	public function test_export_and_import_respect_per_post_capabilities(): void {
		$this->boot_xliff();
		$this->assert_xliff_booted();
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$other  = self::factory()->user->create( array( 'role' => 'author' ) );

		wp_set_current_user( $other );
		$own    = $this->source_post(
			array(
				'post_author' => $author,
				'post_status' => 'draft',
				'post_title'  => 'Own draft',
			)
		);
		$own_fr = $this->make_post(
			'fr',
			wp_slash(
				array(
					'post_type'    => self::$book,
					'post_status'  => 'draft',
					'post_author'  => $author,
					'post_title'   => 'Propre brouillon',
					'post_content' => 'Contenu',
					'post_excerpt' => '',
				)
			)
		);
		$this->link_pair( $own, $own_fr );
		$other_draft     = $this->source_post(
			array(
				'post_author' => $other,
				'post_status' => 'draft',
				'post_title'  => 'Other draft secret',
			)
		);
		$other_private   = $this->source_post(
			array(
				'post_author' => $other,
				'post_status' => 'private',
				'post_title'  => 'Other private secret',
			)
		);
		$other_password  = $this->source_post(
			array(
				'post_author'   => $other,
				'post_status'   => 'publish',
				'post_password' => 'secret',
				'post_title'    => 'Other password secret',
			)
		);
		$other_published = $this->source_post(
			array(
				'post_author' => $other,
				'post_status' => 'publish',
				'post_title'  => 'Other published',
			)
		);
		$other_fr        = $this->make_post(
			'fr',
			wp_slash(
				array(
					'post_type'    => self::$book,
					'post_status'  => 'publish',
					'post_author'  => $other,
					'post_title'   => 'Autre publié',
					'post_content' => 'Contenu',
					'post_excerpt' => '',
				)
			)
		);
		$this->link_pair( $other_published, $other_fr );

		wp_set_current_user( $author );
		$xml = Exporter::export( 'en', 'fr' );
		$this->assertStringContainsString( $own . ':title', $xml, 'Control: the author exports their own draft.' );
		$this->assertStringNotContainsString( 'Other draft secret', $xml, 'Another user\'s draft is not exported.' );
		$this->assertStringNotContainsString( 'Other private secret', $xml, 'A private post the author cannot read is not exported.' );
		$this->assertStringNotContainsString( 'Other password secret', $xml, 'A password-protected post the author cannot edit is not exported.' );
		$this->assertStringNotContainsString( $other_draft . ':title', $xml );
		$this->assertStringNotContainsString( $other_private . ':title', $xml );
		$this->assertStringNotContainsString( $other_password . ':title', $xml );

		$report = Importer::import(
			$this->xliff_doc(
				array(
					array( $own . ':title', 'Own draft', 'Propre brouillon mis à jour' ),
					array( $other_published . ':title', 'Other published', 'Autre publié modifié' ),
				)
			),
			'fr'
		);
		$this->assertSame( 1, $report['updated'], 'Only the translation the author may edit is updated.' );
		$this->assertSame( 1, $report['skipped'], 'Another user\'s published translation is skipped.' );
		$this->assertSame( 'Propre brouillon mis à jour', $this->snapshot( $own_fr )['title'] );
		$this->assertSame( 'Autre publié', $this->snapshot( $other_fr )['title'], 'The other translation is unchanged.' );
	}

	/**
	 * An empty selection exports an empty document, and import counts units it cannot use as skipped.
	 *
	 * @spec XLIFF-02
	 * @spec XLIFF-05
	 */
	public function test_empty_selection_and_unusable_units(): void {
		$this->boot_xliff();
		$this->assert_xliff_booted();
		$this->login();
		$this->assertSame( array(), $this->units( Exporter::export( 'en', 'fr', array() ) ), 'No posts, no units.' );

		list( $en ) = $this->linked_pair();
		$report     = Importer::import(
			$this->xliff_doc(
				array(
					array( 'no-colon', 'a', 'b' ),
					array( $en . ':not_a_field', 'a', 'b' ),
					array( $en . ':title', 'Source title', 'Titre' ),
				)
			),
			'fr'
		);
		$this->assertSame( 2, $report['skipped'], 'An id without a field, and a field that is neither a post field nor allowed meta.' );
		$this->assertSame( 1, $report['updated'] );
	}

	/**
	 * A write WordPress refuses is reported as an error, not counted as updated.
	 *
	 * @spec XLIFF-05
	 */
	public function test_a_refused_write_is_an_error(): void {
		$this->boot_xliff();
		$this->assert_xliff_booted();
		$this->login();
		list( $en ) = $this->linked_pair();

		add_filter( 'wp_insert_post_empty_content', '__return_true' );
		$report = Importer::import( $this->xliff_doc( array( array( $en . ':title', 'Source title', 'Titre' ) ) ), 'fr' );
		remove_filter( 'wp_insert_post_empty_content', '__return_true' );

		$this->assertNotEmpty( $report['errors'] );
		$this->assertSame( 0, $report['updated'] );
		$this->assertSame( 0, $report['skipped'] );
	}

	/**
	 * The Tools page is registered, and the screen offers both forms: nonces, every language, the
	 * default language preselected as the source, and the file input.
	 *
	 * @spec XLIFF-01
	 * @spec XLIFF-08
	 */
	public function test_tools_screen_offers_export_and_import(): void {
		$plugin = $this->boot_xliff();
		$this->assert_xliff_booted();
		$this->login();

		set_current_screen( 'dashboard' );
		$plugin->registry()->all()['xliff']->add_page();
		$tools = (array) ( $GLOBALS['submenu']['tools.php'] ?? array() );
		$this->assertContains( XliffModule::PAGE_SLUG, array_column( $tools, 2 ), 'The Tools page is registered.' );
		set_current_screen( 'front' );

		$html = $this->screen_html( $plugin );
		$this->assertStringContainsString( 'admin-post.php', $html );
		$this->assertStringContainsString( XliffModule::EXPORT_ACTION, $html );
		$this->assertStringContainsString( XliffModule::IMPORT_ACTION, $html );
		$this->assertSame( 2, substr_count( $html, 'name="_wpnonce"' ), 'One nonce per form.' );
		$this->assertStringContainsString( 'multipart/form-data', $html );
		$this->assertStringContainsString( 'name="xliff_file"', $html );
		foreach ( array( 'English', 'Français' ) as $name ) {
			$this->assertStringContainsString( $name, $html, 'Every language is offered.' );
		}
		$this->assertMatchesRegularExpression( '/<option value="en"[^>]*selected/', $html, 'The default language is the source.' );
		$this->assertStringContainsString( 'id="cfpll-xliff-export-target-lang"', $html );
		$this->assertStringContainsString( 'id="cfpll-xliff-import-target-lang"', $html, 'Both forms are on one page: their ids differ.' );
		$this->assertStringNotContainsString( 'Add at least two languages', $html );
	}

	/**
	 * The screen refuses a user who cannot edit posts (XLIFF-08). Control: an administrator sees it.
	 *
	 * @spec XLIFF-08
	 */
	public function test_tools_screen_refuses_a_user_who_cannot_edit_posts(): void {
		$plugin = $this->boot_xliff();
		$this->assert_xliff_booted();
		$this->login();
		$this->assertNotSame( '', $this->screen_html( $plugin ), 'Control: an administrator sees the screen.' );

		$this->login( 'subscriber' );
		$this->expectException( WPDieException::class );
		$this->screen_html( $plugin );
	}

	/**
	 * Each notice code prints its message (with the counts), and an unknown one prints no notice.
	 *
	 * @spec XLIFF-05
	 */
	public function test_tools_screen_notices(): void {
		$plugin = $this->boot_xliff();
		$this->assert_xliff_booted();
		$this->login();
		$messages = array(
			'imported'      => 'The translations were imported.',
			'import_error'  => 'Some units could not be imported.',
			'no_file'       => 'No XLIFF file was uploaded.',
			'bad_languages' => 'Choose two different languages.',
		);
		foreach ( $messages as $code => $text ) {
			$_GET['cfpll_notice'] = $code;
			$this->assertStringContainsString( $text, $this->screen_html( $plugin ), $code );
		}
		$_GET['cfpll_notice'] = 'imported';
		$_GET['updated']      = '3';
		$_GET['skipped']      = '2';
		$this->assertStringContainsString( '3 updated, 2 skipped.', $this->screen_html( $plugin ) );

		$_GET['cfpll_notice'] = 'unknown';
		unset( $_GET['updated'], $_GET['skipped'] );
		$this->assertStringNotContainsString( 'class="notice', $this->screen_html( $plugin ), 'An unknown code prints nothing.' );
	}

	/**
	 * The settings tab holds the meta key allow-list, and sanitizing keeps one valid key per line.
	 *
	 * @spec XLIFF-03
	 */
	public function test_settings_tab_holds_the_meta_key_allow_list(): void {
		$plugin = $this->boot_xliff( true, 'price' );
		$this->assert_xliff_booted();
		$module = $plugin->registry()->all()['xliff'];
		$this->assertInstanceOf( \CompanionForPolylang\Modules\HasSettings::class, $module );
		$this->assertSame( 'xliff', $module->id() );
		$this->assertNotSame( '', $module->title() );
		$this->assertNotSame( '', $module->description() );
		$this->assertSame( array( 'meta_keys' => '' ), $module->default_settings() );
		$this->assertSame(
			array( 'meta_keys' => "price\nsecret_note" ),
			$module->sanitize_settings( array( 'meta_keys' => " price \nprice\nbad key!\nsecret_note\n" ) ),
			'Trimmed, deduplicated, invalid keys dropped.'
		);
		$this->assertSame( array( 'meta_keys' => '' ), $module->sanitize_settings( 'not an array' ) );

		ob_start();
		$module->render_settings( array( 'meta_keys' => "price\nsecret_note" ), 'cfpll_settings[xliff]' );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'name="cfpll_settings[xliff][meta_keys]"', $html );
		$this->assertStringContainsString( "price\nsecret_note", $html );
	}

	/**
	 * The Tools screen HTML, rendered as the current user.
	 *
	 * @param Plugin $plugin Booted plugin.
	 */
	private function screen_html( Plugin $plugin ): string {
		$module                 = $plugin->registry()->all()['xliff'];
		$GLOBALS['plugin_page'] = XliffModule::PAGE_SLUG; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the admin page being shown, as in AcfCloneOptionsSite.
		ob_start();
		try {
			$module->render();
		} finally {
			$html = (string) ob_get_clean();
			unset( $GLOBALS['plugin_page'] );
		}
		return $html;
	}

	/**
	 * Golden fixture cases (docs/specs/xliff.md, "Fixtures").
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function fixture_cases(): array {
		return array(
			'basic'           => array( 'basic' ),
			'meta-allow-list' => array( 'meta-allow-list' ),
			'html-content'    => array( 'html-content' ),
		);
	}

	/**
	 * @dataProvider fixture_cases
	 * @spec XLIFF-03 XLIFF-04
	 *
	 * @param string $name Fixture case name.
	 */
	public function test_fixture( string $name ): void {
		$this->boot_xliff( true, 'price' );
		$this->assert_xliff_booted();
		$this->login();
		$dir      = dirname( __DIR__, 2 ) . '/fixtures/xliff/';
		$input    = rtrim( (string) file_get_contents( $dir . $name . '.input.html' ), "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a fixture.
		$expected = rtrim( (string) file_get_contents( $dir . $name . '.expected.html' ), "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a fixture.

		if ( 'meta-allow-list' === $name ) {
			$p1 = $this->source_post(
				array(
					'post_title'   => 'Price list post',
					'post_content' => $input,
					'post_excerpt' => '',
				)
			);
			update_post_meta( $p1, 'price', '42' );
			update_post_meta( $p1, 'secret_note', 'hidden value' );
			$xml = Exporter::export( 'en', 'fr', array( $p1 ) );
			$this->assertSame(
				$this->canonical( str_replace( '{{post:p1}}', (string) $p1, $expected ) ),
				$this->canonical( $xml )
			);
			$this->assertStringNotContainsString( 'secret_note', $xml );
			return;
		}

		list( $en, $fr ) = $this->linked_pair(
			array(
				'post_title'   => 'English title',
				'post_content' => 'English content',
				'post_excerpt' => 'English excerpt',
			),
			array(
				// Not empty: WordPress refuses a post whose title, content and excerpt are all empty,
				// even on update. The import overwrites all three.
				'post_title'   => 'Titre à traduire',
				'post_content' => 'Contenu à traduire',
				'post_excerpt' => 'Résumé à traduire',
			)
		);
		$report          = Importer::import( str_replace( '{{post:p1}}', (string) $en, $input ), 'fr' );
		$this->assertSame( array(), $report['errors'], $name . ': import errors.' );
		$this->assertSame( $expected, $this->snapshot( $fr )['content'], $name . ': the translation content.' );
	}
}
