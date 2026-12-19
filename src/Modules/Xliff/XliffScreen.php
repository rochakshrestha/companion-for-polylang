<?php
/**
 * Tools > Translation exchange (XLIFF) (docs/specs/xliff.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Xliff;

defined( 'ABSPATH' ) || exit;

/**
 * The screen and the admin-post handlers of the XLIFF module: export posts of a language as a
 * download, and import the translated file into the existing translations. Every request needs the
 * capability and the nonce of its action (XLIFF-08); nothing here runs outside an admin request
 * (XLIFF-11).
 */
final class XliffScreen {

	/**
	 * Prints the page: the export form and the import form, each posting to its admin-post action.
	 */
	public function render(): void {
		if ( ! current_user_can( XliffModule::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to exchange translations.', 'companion-for-polylang' ), '', array( 'response' => 403 ) );
		}
		$languages = self::languages();
		?>
		<div class="wrap cfpll-admin cfpll-xliff">
			<h1><?php echo esc_html__( 'Translation exchange (XLIFF)', 'companion-for-polylang' ); ?></h1>
			<?php $this->notice(); ?>
			<?php if ( count( $languages ) < 2 ) : ?>
				<div class="cfpll-panel"><div class="cfpll-panel-body"><p><?php esc_html_e( 'Add at least two languages in Languages to exchange translations.', 'companion-for-polylang' ); ?></p></div></div>
			<?php else : ?>
				<div class="cfpll-tool-grid">
					<section class="cfpll-tool-card">
						<h2><?php esc_html_e( 'Export', 'companion-for-polylang' ); ?></h2>
						<p><?php esc_html_e( 'Download the title, content, excerpt and the custom fields listed on the XLIFF settings tab of one language, as an XLIFF 1.2 file for a translator.', 'companion-for-polylang' ); ?></p>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="cfpll-tool-form">
							<input type="hidden" name="action" value="<?php echo esc_attr( XliffModule::EXPORT_ACTION ); ?>" />
							<?php wp_nonce_field( XliffModule::EXPORT_ACTION ); ?>
							<?php $this->language_selects( $languages, 'export' ); ?>
							<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Download XLIFF file', 'companion-for-polylang' ); ?></button></p>
						</form>
					</section>

					<section class="cfpll-tool-card">
						<h2><?php esc_html_e( 'Import', 'companion-for-polylang' ); ?></h2>
						<p><?php esc_html_e( 'Upload the file with its targets translated. Only existing translations are updated: nothing is created, and units whose target is empty keep their current value.', 'companion-for-polylang' ); ?></p>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" class="cfpll-tool-form">
							<input type="hidden" name="action" value="<?php echo esc_attr( XliffModule::IMPORT_ACTION ); ?>" />
							<?php wp_nonce_field( XliffModule::IMPORT_ACTION ); ?>
							<p>
								<label for="cfpll-xliff-file"><?php esc_html_e( 'XLIFF file', 'companion-for-polylang' ); ?></label>
								<input type="file" id="cfpll-xliff-file" name="xliff_file" accept=".xliff,.xlf,.xml" required />
							</p>
							<?php $this->language_selects( $languages, 'import', false ); ?>
							<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Import translations', 'companion-for-polylang' ); ?></button></p>
						</form>
					</section>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The export handler: refuses without the capability or nonce, then sends the document.
	 */
	public function export(): void {
		$this->guard( XliffModule::EXPORT_ACTION );
		$this->send_export( $this->export_document() );
	}

	/**
	 * The document an export request asks for, or null when the two languages are missing or equal.
	 * Separated from sending it so the request handling is testable (the download ends the request).
	 */
	public function export_document(): ?string {
		$source = self::request_language( 'source_lang' );
		$target = self::request_language( 'target_lang' );
		if ( '' === $source || '' === $target || $source === $target ) {
			return null;
		}
		return Exporter::export( $source, $target );
	}

	/**
	 * Sends the document as a download, or goes back with a notice.
	 *
	 * @param string|null $xml Document, or null.
	 * @return never
	 */
	private function send_export( ?string $xml ) {
		if ( null === $xml ) {
			$this->back( 'bad_languages' );
		}
		$source = self::request_language( 'source_lang' );
		$target = self::request_language( 'target_lang' );
		nocache_headers();
		header( 'Content-Type: application/xliff+xml; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="translations-' . $source . '-' . $target . '.xliff"' );
		echo $xml; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- An XML document, every value escaped by Exporter.
		exit;
	}

	/**
	 * The import handler: refuses without the capability or nonce, then writes the uploaded targets.
	 */
	public function import(): void {
		$this->guard( XliffModule::IMPORT_ACTION );
		$this->finish_import( $this->import_report() );
	}

	/**
	 * The report of an imported file, or null when no target language or uploaded file is given.
	 * Separated from the redirect so the request handling is testable.
	 *
	 * @return array{errors: string[], updated: int, skipped: int}|null
	 */
	public function import_report(): ?array {
		$target = self::request_language( 'target_lang' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- guard() checked the nonce; the uploaded file is read from its temporary path and its name is never used.
		$file = isset( $_FILES['xliff_file'] ) && is_array( $_FILES['xliff_file'] ) ? $_FILES['xliff_file'] : array();
		$tmp  = isset( $file['tmp_name'] ) && is_string( $file['tmp_name'] ) ? $file['tmp_name'] : '';
		if ( '' === $target || '' === $tmp || ! is_uploaded_file( $tmp ) ) {
			return null;
		}
		$xml = (string) file_get_contents( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading the uploaded temporary file.
		return Importer::import( $xml, $target );
	}

	/**
	 * Goes back to the page with the report, or with the missing-file notice.
	 *
	 * @param array{errors: string[], updated: int, skipped: int}|null $report Import report, or null.
	 * @return never
	 */
	private function finish_import( ?array $report ) {
		if ( null === $report ) {
			$this->back( 'no_file' );
		}
		$this->back(
			array() === $report['errors'] ? 'imported' : 'import_error',
			array(
				'updated' => (string) $report['updated'],
				'skipped' => (string) $report['skipped'],
			)
		);
	}

	/**
	 * Refuses a request without the capability or with a missing or stale nonce (XLIFF-08).
	 *
	 * @param string $action admin-post action, also the nonce action.
	 */
	private function guard( string $action ): void {
		if ( ! current_user_can( XliffModule::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to exchange translations.', 'companion-for-polylang' ), '', array( 'response' => 403 ) );
		}
		$nonce = isset( $_REQUEST['_wpnonce'] ) && is_string( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, $action ) ) {
			wp_die( esc_html__( 'The link has expired. Open the page again.', 'companion-for-polylang' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Back to the page with a notice.
	 *
	 * @param string                $notice Notice code read by notice().
	 * @param array<string, string> $extra  Extra query arguments.
	 * @return never
	 */
	private function back( string $notice, array $extra = array() ) {
		wp_safe_redirect(
			add_query_arg(
				array_merge(
					array(
						'page'         => XliffModule::PAGE_SLUG,
						'cfpll_notice' => $notice,
					),
					$extra
				),
				admin_url( 'tools.php' )
			)
		);
		exit;
	}

	/**
	 * Prints the notice named in the request, if any.
	 */
	private function notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A read-only message code.
		$notice   = isset( $_GET['cfpll_notice'] ) && is_string( $_GET['cfpll_notice'] ) ? sanitize_key( wp_unslash( $_GET['cfpll_notice'] ) ) : '';
		$messages = array(
			'imported'      => __( 'The translations were imported.', 'companion-for-polylang' ),
			'import_error'  => __( 'Some units could not be imported. The others were saved.', 'companion-for-polylang' ),
			'no_file'       => __( 'No XLIFF file was uploaded.', 'companion-for-polylang' ),
			'bad_languages' => __( 'Choose two different languages.', 'companion-for-polylang' ),
		);
		if ( ! isset( $messages[ $notice ] ) ) {
			return;
		}
		$extra = '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A read-only count.
		if ( isset( $_GET['updated'], $_GET['skipped'] ) && is_string( $_GET['updated'] ) && is_string( $_GET['skipped'] ) ) {
			$updated = sanitize_text_field( wp_unslash( $_GET['updated'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A read-only count, as the notice code above.
			$skipped = sanitize_text_field( wp_unslash( $_GET['skipped'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A read-only count.
			/* translators: 1: updated units, 2: skipped units. */
			$extra = ' ' . sprintf( __( '%1$s updated, %2$s skipped.', 'companion-for-polylang' ), $updated, $skipped );
		}
		$class = 'import_error' === $notice ? 'notice-error' : ( 'no_file' === $notice || 'bad_languages' === $notice ? 'notice-warning' : 'notice-success' );
		echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>' . esc_html( $messages[ $notice ] . $extra ) . '</p></div>';
	}

	/**
	 * Two language selects, source and target (or only the target), with ids unique per form: both
	 * forms are on one page, so a shared id would bind a label to the other form's select.
	 *
	 * @param array<string, string> $languages slug => name.
	 * @param string                $prefix    Form prefix for the ids, e.g. `export`.
	 * @param bool                  $source    Whether to print the source select too.
	 */
	private function language_selects( array $languages, string $prefix, bool $source = true ): void {
		$default = (string) pll_default_language();
		$fields  = $source ? array(
			'source_lang' => __( 'From', 'companion-for-polylang' ),
			'target_lang' => __( 'To', 'companion-for-polylang' ),
		) : array( 'target_lang' => __( 'Into', 'companion-for-polylang' ) );
		foreach ( $fields as $name => $label ) {
			$id     = 'cfpll-xliff-' . $prefix . '-' . str_replace( '_', '-', $name );
			$chosen = 'source_lang' === $name ? $default : '';
			?>
			<p>
				<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
				<select id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>">
					<?php foreach ( $languages as $slug => $language_name ) : ?>
						<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $chosen, $slug ); ?>><?php echo esc_html( $language_name ); ?></option>
					<?php endforeach; ?>
				</select>
			</p>
			<?php
		}
	}

	/**
	 * The site's languages, slug => name, in Polylang's order.
	 *
	 * @return array<string, string>
	 */
	private static function languages(): array {
		$slugs = array_values( (array) pll_languages_list( array( 'fields' => 'slug' ) ) );
		$names = array_values( (array) pll_languages_list( array( 'fields' => 'name' ) ) );
		$out   = array();
		foreach ( $slugs as $i => $slug ) {
			$out[ (string) $slug ] = (string) ( $names[ $i ] ?? $slug );
		}
		return $out;
	}

	/**
	 * A language slug from the request, or '' when it is not a language of the site.
	 *
	 * @param string $key Request key.
	 */
	private static function request_language( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The nonce is checked by guard() before this runs.
		$value = isset( $_REQUEST[ $key ] ) && is_string( $_REQUEST[ $key ] ) ? sanitize_key( wp_unslash( $_REQUEST[ $key ] ) ) : '';
		return in_array( $value, array_keys( self::languages() ), true ) ? $value : '';
	}
}
