<?php
/**
 * The bundle screen's AJAX handler and page, in this process (docs/specs/tp-import-bundle.md, TPI-29 to
 * TPI-31). tests/e2e/tp-import-bundle.spec.ts drives the same screen in a browser, including the steps that
 * end with a redirect (upload, undo, cancel) or a download (misses), which PHPUnit cannot follow.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Integration;

use CompanionForPolylang\Modules\Tpi\BundleScreen;
use CompanionForPolylang\Options;
use CompanionForPolylang\Plugin;
use CompanionForPolylang\Tests\Fixtures\TpImportFakes;
use CompanionForPolylang\Tests\Fixtures\TpImportRunSite;
use WP_Ajax_UnitTestCase;
use WPAjaxDieContinueException;
use WPAjaxDieStopException;

/**
 * The screen stores an uploaded bundle in options (`cfpll_tpi_bundle` and its chunks) and applies it in
 * batches. These tests store an exported bundle the way an upload does, then send the batch requests.
 */
class TpImportBundleScreenTest extends WP_Ajax_UnitTestCase {

	use TpImportRunSite;

	/**
	 * The handler under test, hooked to wp_ajax_cfpll_tpi_bundle.
	 *
	 * @var BundleScreen|null
	 */
	private ?BundleScreen $screen = null;

	/**
	 * A folder for the bundle.
	 *
	 * @var string
	 */
	private string $dir = '';

	/**
	 * Creates TranslatePress's slug tables.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		self::tpi_create_slug_tables();
	}

	/**
	 * Drops them.
	 */
	public static function tear_down_after_class(): void {
		self::tpi_drop_slug_tables();
		parent::tear_down_after_class();
	}

	/**
	 * Builds the fixture as an administrator.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->tpi_run_set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->dir = trailingslashit( get_temp_dir() ) . 'cfpll-tpi-screen-test-' . wp_generate_password( 8, false );
		wp_mkdir_p( $this->dir );
		// Each batch is one transaction on a site. Here that would commit the test's own transaction, whose
		// rollback keeps the tests apart, so the batch's transaction statements do nothing.
		add_filter( 'query', array( $this, 'keep_test_transaction' ) );
	}

	/**
	 * Restores Polylang.
	 */
	public function tear_down(): void {
		remove_filter( 'query', array( $this, 'keep_test_transaction' ) );
		$file = $this->dir . '/bundle.json';
		if ( file_exists( $file ) ) {
			wp_delete_file( $file );
		}
		if ( is_dir( $this->dir ) ) {
			rmdir( $this->dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
		$this->tpi_run_tear_down();
		parent::tear_down();
	}

	/**
	 * Turns the batch's START TRANSACTION and COMMIT into no-ops.
	 *
	 * @param string $query SQL.
	 */
	public function keep_test_transaction( string $query ): string {
		return in_array( strtoupper( trim( $query ) ), array( 'START TRANSACTION', 'COMMIT' ), true ) ? 'SELECT 1' : $query;
	}

	/**
	 * Exports the fixture's posts with French titles, stores the bundle as an upload does, and hooks the screen.
	 *
	 * @param int $batch Sources per request.
	 */
	private function stored_bundle( int $batch = 1 ): void {
		TpImportFakes::dict(
			'fr_FR',
			array(
				array(
					'original'   => 'About us',
					'translated' => 'À propos',
				),
				array(
					'original'   => 'Our story',
					'translated' => 'Notre histoire',
				),
			)
		);
		$file = $this->dir . '/bundle.json';
		$out  = $this->tpi_cli(
			'export',
			array(
				'file' => $file,
				'ids'  => implode( ',', array( $this->run_ids['company'], $this->run_ids['about'], $this->run_ids['story'] ) ),
			)
		);
		$this->assertSame( 0, $this->run_exit, $out );
		$text   = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$header = json_decode( $text, true );
		unset( $header['body'] );
		update_option( BundleScreen::STATE_OPTION . '_1', $text, false );
		update_option(
			BundleScreen::STATE_OPTION,
			array(
				'header' => $header,
				'chunks' => 1,
				'phase'  => 'uploaded',
				'run'    => 0,
				'next'   => 0,
				'terms'  => false,
				'report' => array(),
				'user'   => get_current_user_id(),
				'time'   => time(),
			),
			false
		);
		$this->hook( $batch );
	}

	/**
	 * Hooks a fresh screen handler.
	 *
	 * @param int $batch Sources per request.
	 */
	private function hook( int $batch = 1 ): void {
		$this->screen = new BundleScreen( ( new Plugin() )->adapter(), $batch );
		add_action( 'wp_ajax_' . BundleScreen::ACTION, array( $this->screen, 'handle' ) );
	}

	/**
	 * Sends one screen action over AJAX and returns the decoded JSON answer.
	 *
	 * @param string      $step  Action.
	 * @param string|null $nonce Nonce; null creates a valid one.
	 * @return array<string, mixed>
	 */
	private function send( string $step, ?string $nonce = null ): array {
		$_POST                = array(
			'step'     => $step,
			'_wpnonce' => $nonce ?? wp_create_nonce( BundleScreen::ACTION ),
		);
		$this->_last_response = '';
		try {
			$this->_handleAjax( BundleScreen::ACTION );
		} catch ( WPAjaxDieContinueException | WPAjaxDieStopException $e ) {
			unset( $e );
		}
		$answer = json_decode( $this->_last_response, true );
		$this->assertIsArray( $answer, 'A JSON answer: ' . $this->_last_response );
		wp_cache_flush();
		return $answer;
	}

	/**
	 * Imported posts (those with a run ID).
	 */
	private static function imported(): int {
		return count(
			get_posts(
				array(
					'post_type'      => 'any',
					'post_status'    => 'any',
					'meta_key'       => '_cfpll_tpi_run', // phpcs:ignore WordPress.DB.SlowDBQuery
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'lang'           => '',
				)
			)
		);
	}

	/**
	 * The page as printed.
	 */
	private function page(): string {
		$this->hook();
		ob_start();
		$this->screen->render();
		return (string) ob_get_clean();
	}

	/**
	 * Applying sends one batch per request until every source is applied, each once; the stored bundle is
	 * then deleted, the run recorded, and the translations are those WP-CLI writes.
	 *
	 * @spec TPI-29
	 * @group pending
	 */
	public function test_apply_runs_in_batches_until_every_source_is_applied_once(): void {
		$this->stored_bundle( 1 );

		$first = $this->send( 'apply' );
		$this->assertTrue( $first['success'], (string) wp_json_encode( $first ) );
		$this->assertFalse( $first['data']['done'], 'one source per request: not done after the first' );
		$this->assertStringContainsString( 'Applied 1 of 3', $first['data']['message'] );
		$this->assertSame( 'applying', get_option( BundleScreen::STATE_OPTION )['phase'] );
		$after_first = self::imported();
		$this->assertGreaterThan( 0, $after_first );

		$requests = 0;
		do {
			$answer = $this->send( 'continue' );
			++$requests;
			$this->assertTrue( $answer['success'], (string) wp_json_encode( $answer ) );
		} while ( ! $answer['data']['done'] && $requests < 10 );

		$this->assertSame( 2, $requests, 'three sources, one per request' );
		$this->assertStringContainsString( 'Done: 3 source posts applied', $answer['data']['message'] );
		$this->assertFalse( get_option( BundleScreen::STATE_OPTION ), 'the stored bundle is deleted' );
		$this->assertFalse( get_option( BundleScreen::STATE_OPTION . '_1' ), 'with its chunks' );
		$this->assertCount( 1, (array) get_option( 'cfpll_tpi_runs' ), 'one run is recorded' );

		$about = $this->tpi_translation( $this->run_ids['about'] );
		$this->assertSame( 'À propos', get_the_title( $about ) );
		$this->assertSame( $this->tpi_translation( $this->run_ids['company'] ), wp_get_post_parent_id( $about ), 'the final pass sets the French parent' );
		$this->assertSame( 6, self::imported(), 'every source once in French and Nepali, no duplicate' );

		$again = $this->send( 'continue' );
		$this->assertFalse( $again['success'], 'nothing left to apply' );
		$this->assertStringContainsString( 'There is no bundle to apply', $again['data']['message'] );
	}

	/**
	 * Before applying, the page shows the dry-run summary and Apply; without a stored bundle, the upload form.
	 *
	 * @spec TPI-29
	 * @group pending
	 */
	public function test_the_page_shows_the_dry_run_summary_or_the_upload_form(): void {
		$this->hook();
		$upload = $this->page();
		$this->assertStringContainsString( 'Upload and check', $upload );
		$this->assertStringContainsString( 'name="bundle"', $upload );
		$this->assertStringNotContainsString( 'Undo the import', $upload, 'no import to undo yet' );

		$this->stored_bundle();
		$before  = $this->tpi_counts();
		$summary = $this->page();
		$this->assertSame( $before, $this->tpi_counts(), 'the summary is a dry run' );
		$this->assertStringContainsString( 'What applying it does', $summary );
		$this->assertStringContainsString( 'Languages: fr, ne.', $summary );
		$this->assertMatchesRegularExpression( '#Posts created</th><td>6<#', $summary );
		$this->assertStringContainsString( 'id="cfpll-tpi-bundle-apply" data-step="apply"', $summary );
		$this->assertStringContainsString( 'Download the untranslated fields (CSV)', $summary );
		$this->assertStringContainsString( 'value="cancel"', $summary );

		$this->send( 'apply' );
		$stopped = $this->page();
		$this->assertStringContainsString( 'An apply stopped after 1 of 3 source posts', $stopped );
		$this->assertStringContainsString( 'data-step="continue"', $stopped );

		while ( ! $this->send( 'continue' )['data']['done'] ) {
			$this->assertNotFalse( get_option( BundleScreen::STATE_OPTION ) );
		}
		$this->assertStringContainsString( 'Undo the import', $this->page(), 'after an import, Undo is offered' );
	}

	/**
	 * An upload without a file, or while another bundle is stored, is refused.
	 *
	 * @spec TPI-29
	 * @group pending
	 */
	public function test_an_upload_without_a_file_or_over_a_stored_bundle_is_refused(): void {
		$this->hook();
		$none = $this->send( 'upload' );
		$this->assertFalse( $none['success'] );
		$this->assertStringContainsString( 'No bundle was uploaded.', $none['data']['message'] );

		$this->stored_bundle();
		$busy = $this->send( 'upload' );
		$this->assertFalse( $busy['success'] );
		$this->assertStringContainsString( 'Another bundle is being applied.', $busy['data']['message'] );
		$this->assertNotFalse( get_option( BundleScreen::STATE_OPTION ), 'the stored bundle stays' );
	}

	/**
	 * Every action needs the screen's nonce and `manage_options`; the page needs `manage_options`.
	 *
	 * @spec TPI-30
	 * @group pending
	 * @group security
	 */
	public function test_actions_need_the_nonce_and_manage_options(): void {
		$this->stored_bundle();
		$admin = get_current_user_id();

		foreach ( array( 'apply', 'continue', 'undo', 'cancel', 'upload', 'misses' ) as $step ) {
			$answer = $this->send( $step, 'not-a-nonce' );
			$this->assertFalse( $answer['success'], $step . ' without a valid nonce' );
			$this->assertStringContainsString( 'The link has expired.', $answer['data']['message'] );
		}

		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );
		foreach ( array( 'apply', 'continue', 'undo', 'cancel', 'upload', 'misses' ) as $step ) {
			$answer = $this->send( $step );
			$this->assertFalse( $answer['success'], $step . ' by an editor' );
			$this->assertStringContainsString( 'not allowed', $answer['data']['message'] );
		}
		$this->assertSame( 0, self::imported(), 'nothing was applied' );
		$this->assertNotFalse( get_option( BundleScreen::STATE_OPTION ), 'nor cancelled' );

		try {
			$this->page();
			$this->fail( 'The page refuses an editor.' );
		} catch ( \WPDieException $e ) {
			$this->assertStringContainsString( 'not allowed', $e->getMessage() );
		}

		wp_set_current_user( $admin );
		$this->assertTrue( $this->send( 'apply' )['success'], 'Control: the administrator with the nonce applies.' );
		$this->assertGreaterThan( 0, self::imported() );
	}

	/**
	 * With the `tpi` module off, the page says so and upload, apply and continue are refused.
	 *
	 * @spec TPI-31
	 * @group pending
	 * @group coexistence
	 */
	public function test_the_screen_needs_the_tpi_module(): void {
		$this->stored_bundle();
		$this->assertStringContainsString( 'What applying it does', $this->page(), 'Control: with tpi on, the summary shows.' );

		$stored                   = get_option( Options::OPTION_NAME );
		$stored['modules']['tpi'] = false;
		update_option( Options::OPTION_NAME, $stored );

		$this->assertStringContainsString( 'The TranslatePress import module must be on', $this->page() );
		foreach ( array( 'upload', 'apply', 'continue' ) as $step ) {
			$answer = $this->send( $step );
			$this->assertFalse( $answer['success'], $step );
			$this->assertStringContainsString( 'The TranslatePress import module must be on', $answer['data']['message'] );
		}
		$this->assertSame( 0, self::imported() );

		$unknown = $this->send( 'nothing' );
		$this->assertStringContainsString( 'Unknown action.', $unknown['data']['message'] );
	}
}
