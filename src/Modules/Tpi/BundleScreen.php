<?php
/**
 * Tools > Apply TranslatePress bundle (docs/specs/tp-import-bundle.md, TPI-29 to TPI-32).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Tpi;

use CompanionForPolylang\Options;
use CompanionForPolylang\Polylang\Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * Uploads a bundle, shows what applying it would do, applies it in batches (one AJAX request each), and
 * offers to continue, undo or cancel. The uploaded file is read from PHP's temporary upload and stored in
 * options that are not autoloaded, split into chunks; it is never moved into a served folder.
 */
final class BundleScreen {

	public const CAPABILITY = 'manage_options';

	/**
	 * Action and nonce action of every request.
	 */
	public const ACTION = 'cfpll_tpi_bundle';

	/**
	 * Option holding the state of the bundle being applied.
	 */
	public const STATE_OPTION = 'cfpll_tpi_bundle';

	/**
	 * Largest chunk of the stored bundle, in bytes (under the spec's 512 KB, with room for serialization).
	 */
	private const CHUNK = 500 * 1024;

	/**
	 * Polylang.
	 *
	 * @var Adapter
	 */
	private Adapter $polylang;

	/**
	 * Sources per request.
	 *
	 * @var int
	 */
	private int $batch;

	/**
	 * Constructor.
	 *
	 * @param Adapter $polylang Polylang.
	 * @param int     $batch    Sources per request.
	 */
	public function __construct( Adapter $polylang, int $batch ) {
		$this->polylang = $polylang;
		$this->batch    = max( 1, min( 100, $batch ) );
	}

	/**
	 * Handles one action. Every action needs `manage_options` and the screen's nonce (TPI-30).
	 */
	public function handle(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			$this->refuse( __( 'Sorry, you are not allowed to apply a bundle.', 'companion-for-polylang' ), 403 );
		}
		$nonce = isset( $_REQUEST['_wpnonce'] ) && is_string( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::ACTION ) ) {
			$this->refuse( __( 'The link has expired. Open the page again.', 'companion-for-polylang' ), 403 );
		}
		$step = isset( $_REQUEST['step'] ) && is_string( $_REQUEST['step'] ) ? sanitize_key( wp_unslash( $_REQUEST['step'] ) ) : '';

		if ( in_array( $step, array( 'upload', 'apply', 'continue' ), true ) && ! Options::is_module_enabled( TpiModule::ID ) ) {
			$this->refuse( self::tpi_off_message(), 409 );
		}
		if ( 'upload' === $step ) {
			$this->upload();
		} elseif ( 'apply' === $step || 'continue' === $step ) {
			$this->batch();
		} elseif ( 'undo' === $step ) {
			Undo::run( $this->polylang, false );
			self::clear();
			$this->back( 'undone' );
		} elseif ( 'cancel' === $step ) {
			self::clear();
			$this->back( 'cancelled' );
		} elseif ( 'misses' === $step ) {
			$this->misses();
		} else {
			$this->refuse( __( 'Unknown action.', 'companion-for-polylang' ), 400 );
		}
	}

	/**
	 * Stops the request with a message and a status.
	 *
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 * @return never
	 */
	private function refuse( string $message, int $status ) {
		if ( wp_doing_ajax() ) {
			wp_send_json_error( array( 'message' => $message ), $status );
		}
		wp_die(
			esc_html( $message ),
			esc_html__( 'Apply TranslatePress bundle', 'companion-for-polylang' ),
			array(
				'response'  => (int) $status, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- An HTTP status code.
				'back_link' => true,
			)
		);
	}

	/**
	 * Back to the page, with a notice.
	 *
	 * @param string $done What was done.
	 * @return never
	 */
	private function back( string $done ) {
		wp_safe_redirect( add_query_arg( 'done', $done, self::url() ) );
		exit;
	}

	/**
	 * The page's URL.
	 */
	private static function url(): string {
		return admin_url( 'tools.php?page=' . TpiBundleModule::PAGE_SLUG );
	}

	/**
	 * What the page says when the `tpi` module is off (TPI-31).
	 */
	private static function tpi_off_message(): string {
		return __( 'The TranslatePress import module must be on to apply a bundle: imported content needs its literal SEO titles and its redirects from old addresses. Turn it on in the Companion settings first.', 'companion-for-polylang' );
	}

	/**
	 * Reads the uploaded bundle, checks it (TPI-28) and stores it.
	 */
	private function upload(): void {
		$state = self::state();
		if ( null !== $state ) {
			$this->refuse( __( 'Another bundle is being applied. Continue or cancel it first.', 'companion-for-polylang' ), 409 );
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- Nonce checked in handle(); the temporary upload is only read, after is_uploaded_file().
		$file  = isset( $_FILES['bundle'] ) && is_array( $_FILES['bundle'] ) ? $_FILES['bundle'] : array();
		$error = (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE );
		if ( UPLOAD_ERR_INI_SIZE === $error || UPLOAD_ERR_FORM_SIZE === $error ) {
			/* translators: %s: PHP's upload_max_filesize value. */
			$this->refuse( sprintf( __( 'The bundle is larger than this server accepts (PHP upload_max_filesize is %s). Ask your host to raise it, or export fewer posts per bundle with --ids or --post_type.', 'companion-for-polylang' ), (string) ini_get( 'upload_max_filesize' ) ), 413 );
		}
		$tmp  = (string) ( $file['tmp_name'] ?? '' );
		$text = UPLOAD_ERR_OK === $error && '' !== $tmp && is_uploaded_file( $tmp ) ? file_get_contents( $tmp ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- PHP's temporary upload.
		if ( false === $text ) {
			$this->refuse( __( 'No bundle was uploaded.', 'companion-for-polylang' ), 400 );
		}
		$read = Bundle::read( (string) $text, $this->polylang );
		if ( is_wp_error( $read ) ) {
			/* translators: %s: why the bundle is refused. */
			$this->refuse( sprintf( __( '%s Nothing was written.', 'companion-for-polylang' ), $read->get_error_message() ), 400 );
		}

		self::clear();
		$chunks = 0;
		$text   = (string) $text;
		for ( $offset = 0, $length = strlen( $text ); $offset < $length; ) {
			$chunk = mb_strcut( $text, $offset, self::CHUNK, 'UTF-8' );
			if ( '' === $chunk ) {
				break;
			}
			++$chunks;
			update_option( self::STATE_OPTION . '_' . $chunks, $chunk, false );
			$offset += strlen( $chunk );
		}
		$header = $read;
		unset( $header['body'] );
		update_option(
			self::STATE_OPTION,
			array(
				'header' => $header,
				'chunks' => $chunks,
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
		$this->back( 'uploaded' );
	}

	/**
	 * Applies the next batch of sources (TPI-29): the terms with the first batch, the final pass after the
	 * last. Each request saves where it stopped, so a request cut off midway is done again, and writes no
	 * duplicate: a translation already written is updated.
	 */
	private function batch(): void {
		$state = self::state();
		$body  = null === $state ? null : $this->body();
		if ( null === $state || null === $body ) {
			$this->refuse( __( 'There is no bundle to apply. Upload it again.', 'companion-for-polylang' ), 409 );
		}
		$plan = new Plan( $this->polylang, array(), $body );
		if ( array() !== $plan->problems ) {
			$this->refuse( implode( ' ', $plan->problems ), 409 );
		}

		if ( (int) $state['run'] <= 0 ) {
			$state['run']   = Writer::next_run();
			$state['time']  = time();
			$state['phase'] = 'applying';
		}
		global $wpdb;
		// One transaction per batch: a request cut off midway leaves nothing of its batch, which the next
		// request then applies whole, so no source is written twice.
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$writer = new Writer( $plan, $body, array(), (int) $state['run'] );
		$writer->start();
		if ( empty( $state['terms'] ) ) {
			$writer->terms();
			$state['terms'] = true;
		}
		$total         = count( $writer->sources() );
		$state['next'] = $writer->posts( (int) $state['next'], $this->batch );
		$done          = $state['next'] >= $total;
		if ( $done ) {
			$writer->finish();
		}

		$report = is_array( $state['report'] ) ? $state['report'] : array();
		foreach ( $writer->report as $key => $value ) {
			$report[ $key ] = is_array( $value ) ? array_merge( (array) ( $report[ $key ] ?? array() ), $value ) : (int) ( $report[ $key ] ?? 0 ) + (int) $value;
		}
		$state['report'] = $report;
		Writer::record_run(
			(int) $state['run'],
			(int) $state['time'],
			$report,
			array(
				'screen' => 1,
				'bundle' => (string) ( $state['header']['time'] ?? '' ),
			)
		);

		if ( $done ) {
			self::clear();
		} else {
			update_option( self::STATE_OPTION, $state, false );
		}
		$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $done ) {
			/* translators: 1: number of posts, 2: run ID. */
			$message = sprintf( __( 'Done: %1$d source posts applied (run %2$d).', 'companion-for-polylang' ), $total, (int) $state['run'] );
		} else {
			/* translators: 1: sources applied, 2: all sources. */
			$message = sprintf( __( 'Applied %1$d of %2$d source posts…', 'companion-for-polylang' ), (int) $state['next'], $total );
		}
		wp_send_json_success(
			array(
				'done'    => $done,
				'message' => $message,
			)
		);
	}

	/**
	 * Sends the bundle's misses as a CSV file (TPI-35).
	 */
	private function misses(): void {
		$body = self::state() ? $this->body() : null;
		if ( null === $body ) {
			$this->refuse( __( 'There is no bundle to apply. Upload it again.', 'companion-for-polylang' ), 409 );
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=translatepress-misses.csv' );
		echo Bundle::misses_csv( Bundle::miss_list( $body['misses'] ?? array() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A CSV download, not HTML.
		exit;
	}

	/**
	 * The stored state, or null.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function state(): ?array {
		$state = get_option( self::STATE_OPTION );
		return is_array( $state ) && isset( $state['chunks'] ) ? $state : null;
	}

	/**
	 * The stored bundle's body, checked again, or null.
	 *
	 * @return array<string, mixed>|null
	 */
	private function body(): ?array {
		$state = self::state();
		if ( null === $state ) {
			return null;
		}
		$text = '';
		for ( $i = 1; $i <= (int) $state['chunks']; $i++ ) {
			$chunk = get_option( self::STATE_OPTION . '_' . $i );
			if ( ! is_string( $chunk ) ) {
				return null;
			}
			$text .= $chunk;
		}
		$read = Bundle::read( $text, $this->polylang );
		return is_wp_error( $read ) ? null : (array) $read['body'];
	}

	/**
	 * Deletes the stored bundle and its state.
	 */
	public static function clear(): void {
		delete_option( self::STATE_OPTION );
		$i = 1;
		while ( delete_option( self::STATE_OPTION . '_' . $i ) ) {
			++$i;
		}
	}

	/**
	 * Prints the page.
	 */
	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'companion-for-polylang' ), '', array( 'response' => 403 ) );
		}
		echo '<div class="wrap cfpll-admin cfpll-tpi-bundle"><h1>' . esc_html__( 'Apply TranslatePress bundle', 'companion-for-polylang' ) . '</h1>';
		if ( ! Options::is_module_enabled( TpiModule::ID ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( self::tpi_off_message() ) . '</p></div></div>';
			return;
		}
		$this->notice();
		$state = self::state();
		echo '<div class="cfpll-panel">';
		if ( null === $state ) {
			$this->render_upload();
		} else {
			$this->render_bundle( $state );
		}
		echo '</div></div>';
	}

	/**
	 * The notice after an action.
	 */
	private function notice(): void {
		$done     = isset( $_GET['done'] ) && is_string( $_GET['done'] ) ? sanitize_key( wp_unslash( $_GET['done'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks a fixed message.
		$messages = array(
			'uploaded'  => __( 'The bundle passed every check. Below is what applying it does.', 'companion-for-polylang' ),
			'undone'    => __( 'Every post and term the import created was deleted.', 'companion-for-polylang' ),
			'cancelled' => __( 'The uploaded bundle was deleted. What was already applied stays.', 'companion-for-polylang' ),
		);
		if ( isset( $messages[ $done ] ) ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html( $messages[ $done ] ) . '</p></div>';
		}
	}

	/**
	 * A form that posts one action.
	 *
	 * @param string $step      Action.
	 * @param string $label     Button label.
	 * @param string $button    Button class.
	 * @param bool   $multipart Whether the form uploads a file.
	 * @param string $fields    Extra fields, already escaped.
	 */
	private static function form( string $step, string $label, string $button, bool $multipart = false, string $fields = '' ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . ( $multipart ? ' enctype="multipart/form-data"' : '' ) . ' class="cfpll-tool-form">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
		echo '<input type="hidden" name="step" value="' . esc_attr( $step ) . '" />';
		wp_nonce_field( self::ACTION );
		echo $fields; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the caller.
		echo '<p><button type="submit" class="button ' . esc_attr( $button ) . '">' . esc_html( $label ) . '</button></p></form>';
	}

	/**
	 * The upload form, and "Undo" when an import exists.
	 */
	private function render_upload(): void {
		echo '<p>' . esc_html__( 'Upload a bundle written by wp cfpll tp-import export on a copy of this site. It is checked, and nothing is written until you apply it.', 'companion-for-polylang' ) . '</p>';
		$fields  = '<p><label for="cfpll-tpi-bundle-file">' . esc_html__( 'Bundle file (.json)', 'companion-for-polylang' ) . '</label><br />';
		$fields .= '<input type="file" id="cfpll-tpi-bundle-file" name="bundle" accept=".json,application/json" required aria-describedby="cfpll-tpi-bundle-limit" /></p>';
		/* translators: %s: largest upload size. */
		$fields .= '<p class="description" id="cfpll-tpi-bundle-limit">' . esc_html( sprintf( __( 'Largest upload on this server: %s.', 'companion-for-polylang' ), size_format( wp_max_upload_size() ) ) ) . '</p>';
		self::form( 'upload', __( 'Upload and check', 'companion-for-polylang' ), 'button-primary', true, $fields );

		$runs = get_option( Writer::RUNS_OPTION );
		if ( is_array( $runs ) && array() !== $runs ) {
			echo '<h2>' . esc_html__( 'Undo', 'companion-for-polylang' ) . '</h2>';
			echo '<p>' . esc_html__( 'Deletes every post and term an import created, as wp cfpll tp-import undo does. Translations that existed before and the source posts stay.', 'companion-for-polylang' ) . '</p>';
			self::form( 'undo', __( 'Undo the import', 'companion-for-polylang' ), 'button-secondary' );
		}
	}

	/**
	 * The uploaded bundle: its summary (as `apply --dry-run`), then Apply or Continue, and Cancel.
	 *
	 * @param array<string, mixed> $state State.
	 */
	private function render_bundle( array $state ): void {
		$body   = $this->body();
		$header = (array) ( $state['header'] ?? array() );
		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: site address, 2: time, 3: Companion version. */
				__( 'Bundle exported from %1$s at %2$s with Companion %3$s.', 'companion-for-polylang' ),
				(string) ( $header['home'] ?? '' ),
				(string) ( $header['time'] ?? '' ),
				(string) ( $header['companion'] ?? '' )
			)
		) . '</p>';
		if ( null === $body ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The stored bundle cannot be read. Cancel and upload it again.', 'companion-for-polylang' ) . '</p></div>';
			self::form( 'cancel', __( 'Cancel', 'companion-for-polylang' ), 'button-secondary' );
			return;
		}

		$plan = new Plan( $this->polylang, array(), $body );
		$dry  = new Writer( $plan, $body, array( 'dry-run' => true ), 0 );
		$dry->write();
		$report = $dry->report;

		echo '<h2>' . esc_html__( 'What applying it does', 'companion-for-polylang' ) . '</h2>';
		/* translators: %s: language slugs. */
		echo '<p>' . esc_html( sprintf( __( 'Languages: %s.', 'companion-for-polylang' ), implode( ', ', $plan->locales ) ) ) . '</p>';
		echo '<table class="widefat striped" style="max-width:40em"><tbody>';
		$rows = array(
			__( 'Posts created', 'companion-for-polylang' ) => (string) $report['created'],
			__( 'Posts updated', 'companion-for-polylang' ) => (string) $report['updated'],
			__( 'Terms created', 'companion-for-polylang' ) => (string) $report['terms_created'],
			__( 'Terms updated', 'companion-for-polylang' ) => (string) $report['terms_updated'],
			__( 'Posts with misses', 'companion-for-polylang' ) => (string) count( $report['misses'] ),
			__( 'Skipped (changed here)', 'companion-for-polylang' ) => (string) count( $report['skipped'] ),
		);
		foreach ( $rows as $label => $value ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
		}
		echo '</tbody></table>';

		$lists = array(
			__( 'Blocking problems: fix them before applying.', 'companion-for-polylang' ) => $plan->problems,
			__( 'Skipped, changed on this site after the export:', 'companion-for-polylang' ) => $report['skipped'],
			__( 'Skipped, edited since the import:', 'companion-for-polylang' ) => $report['edited'],
			__( 'Skipped, translated before the import:', 'companion-for-polylang' ) => $report['existing'],
			__( 'URL changes:', 'companion-for-polylang' ) => $plan->url_changes,
		);
		foreach ( $lists as $title => $lines ) {
			if ( array() === $lines ) {
				continue;
			}
			echo '<h3>' . esc_html( $title ) . '</h3><ul class="ul-disc">';
			foreach ( $lines as $line ) {
				echo '<li>' . esc_html( (string) $line ) . '</li>';
			}
			echo '</ul>';
		}
		if ( array() !== (array) ( $body['misses'] ?? array() ) ) {
			$url = wp_nonce_url( add_query_arg( array( 'action' => self::ACTION, 'step' => 'misses' ), admin_url( 'admin-post.php' ) ), self::ACTION ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			echo '<p><a href="' . esc_url( $url ) . '">' . esc_html__( 'Download the untranslated fields (CSV)', 'companion-for-polylang' ) . '</a></p>';
		}

		if ( array() === $plan->problems ) {
			$applying = 'applying' === ( $state['phase'] ?? '' );
			if ( $applying ) {
				echo '<p>' . esc_html(
					sprintf(
						/* translators: 1: sources applied, 2: all sources. */
						__( 'An apply stopped after %1$d of %2$d source posts. Continue applies each remaining source once.', 'companion-for-polylang' ),
						(int) ( $state['next'] ?? 0 ),
						count( $dry->sources() )
					)
				) . '</p>';
			}
			echo '<p><button type="button" class="button button-primary" id="cfpll-tpi-bundle-apply" data-step="' . esc_attr( $applying ? 'continue' : 'apply' ) . '">' . esc_html( $applying ? __( 'Continue', 'companion-for-polylang' ) : __( 'Apply', 'companion-for-polylang' ) ) . '</button></p>';
			echo '<p id="cfpll-tpi-bundle-progress" role="status" aria-live="polite"></p>';
			$this->script();
		}
		self::form( 'cancel', __( 'Cancel', 'companion-for-polylang' ), 'button-secondary' );
	}

	/**
	 * The script that sends the batches, one request after another.
	 */
	private function script(): void {
		$config = array(
			'ajax'    => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( self::ACTION ),
			'working' => __( 'Applying…', 'companion-for-polylang' ),
			'failed'  => __( 'A request failed. Click the button again to continue.', 'companion-for-polylang' ),
			'confirm' => __( 'Apply this bundle to this site? It creates and updates posts and terms.', 'companion-for-polylang' ),
		);
		$js     = 'var c=' . wp_json_encode( $config ) . ';'
			. 'var b=document.getElementById("cfpll-tpi-bundle-apply"),o=document.getElementById("cfpll-tpi-bundle-progress");if(!b){return;}'
			. 'function f(m){o.textContent=m;b.disabled=false;}'
			. 'function send(s){var d=new URLSearchParams();d.append("action","cfpll_tpi_bundle");d.append("step",s);d.append("_wpnonce",c.nonce);'
			. 'fetch(c.ajax,{method:"POST",credentials:"same-origin",body:d}).then(function(r){return r.json();}).then(function(r){'
			. 'if(!r||!r.success){f(r&&r.data&&r.data.message?r.data.message:c.failed);return;}'
			. 'b.setAttribute("data-step","continue");o.textContent=r.data.message;if(r.data.done){b.hidden=true;return;}send("continue");'
			. '}).catch(function(){f(c.failed);});}'
			. 'b.addEventListener("click",function(){var s=b.getAttribute("data-step");if(s==="apply"&&!window.confirm(c.confirm)){return;}b.disabled=true;o.textContent=c.working;send(s);});';
		wp_register_script( 'cfpll-tpi-bundle', false, array(), CFPLL_VERSION, true );
		wp_enqueue_script( 'cfpll-tpi-bundle' );
		wp_add_inline_script( 'cfpll-tpi-bundle', '(function(){' . $js . '})();' );
	}
}
