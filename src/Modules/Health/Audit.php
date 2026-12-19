<?php
/**
 * The Languages → SEO audit screen (docs/specs/seo-audit.md, SEO-01 to SEO-14).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Health;

use CompanionForPolylang\Admin\Settings;
use CompanionForPolylang\Options;
use CompanionForPolylang\Polylang\Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * Builds, stores and renders the structured SEO audit snapshot from a HEALTH Scanner scan.
 *
 * @phpstan-import-type Scan from Scanner
 * @phpstan-import-type Page from Scanner
 */
final class Audit {

	public const TRANSIENT = 'cfpll_seo_audit';
	public const OPTION    = 'cfpll_seo_audit_last';
	public const LIFETIME  = WEEK_IN_SECONDS + DAY_IN_SECONDS;
	public const PAGE_SLUG = 'cfpll-seo-audit';

	/**
	 * Check definitions: key => [ title, explanation ].
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function checks(): array {
		return array(
			'hreflang'     => array(
				__( 'Language alternate links (hreflang)', 'companion-for-polylang' ),
				__( 'Each page should list its translated versions once, with full URLs on this site, and every translation should link back. Search engines use these links to show the right language.', 'companion-for-polylang' ),
			),
			'canonical'    => array(
				__( 'Canonical URLs', 'companion-for-polylang' ),
				__( 'The canonical link tells search engines which address is the main version. It should point to the page itself, not to another language or another address.', 'companion-for-polylang' ),
			),
			'page-lang'    => array(
				__( 'Page language', 'companion-for-polylang' ),
				__( 'The HTML lang value should match the language the page is written in, so browsers and search engines know which language it uses.', 'companion-for-polylang' ),
			),
			'urls'         => array(
				__( 'Translated URLs open in their language', 'companion-for-polylang' ),
				__( 'Each translated URL should open normally (HTTP 200) in its own language, without redirecting to another address or failing to load.', 'companion-for-polylang' ),
			),
			'indexability' => array(
				__( 'Indexability', 'companion-for-polylang' ),
				__( 'Noindex tells search engines not to list a page. Sampled pages and pages linked as translations should not ask search engines to hide them.', 'companion-for-polylang' ),
			),
		);
	}

	/**
	 * Builds the snapshot stored in the transient.
	 *
	 * @param array $scan Scan.
	 * @return array{time: int, pages: int, languages: array<string, array{name: string, locale: string, home: string, pages: int, checks: array<string, string>}>, checks: array<string, array{status: string, issues: int}>, rows: list<array<string, mixed>>, flags: array{unreachable: bool, stopped: bool, limited: bool, failed: int}}
	 *
	 * @phpstan-param Scan $scan
	 */
	public static function build( array $scan ): array {
		$categorized = self::issues( $scan );
		$keys        = array_keys( self::checks() );
		$statuses    = array();
		$has_failed  = self::failed_pages( $scan );
		$base        = array() === $scan['pages'] || $scan['unreachable'] ? 'not_checked' : '';

		foreach ( $keys as $key ) {
			if ( 'not_checked' === $base ) {
				$status = 'not_checked';
			} elseif ( array() !== $categorized[ $key ] ) {
				$status = 'recommended';
			} else {
				$status = 'good';
			}
			$statuses[ $key ] = array(
				'status' => $status,
				'issues' => count( $categorized[ $key ] ),
			);
		}

		$languages = array();
		foreach ( $scan['languages'] as $slug => $language ) {
			$languages[ (string) $slug ] = array(
				'name'   => (string) ( $language['name'] ?? $slug ),
				'locale' => (string) ( $language['locale'] ?? '' ),
				'home'   => (string) ( $scan['homes'][ $slug ] ?? '' ),
				'pages'  => 0,
				'checks' => array_fill_keys( $keys, 'not_checked' ),
			);
		}

		$rows = array();
		foreach ( $scan['pages'] as $url => $page ) {
			$url        = (string) $url;
			$lang       = self::row_language( $scan, $url );
			$msgs       = array();
			$row_checks = array();
			foreach ( $categorized as $key => $issues ) {
				foreach ( $issues as $issue ) {
					if ( $issue['url'] === $url ) {
						$msgs[]       = $issue['message'];
						$row_checks[] = (string) $key;
					}
				}
			}
			$msgs       = array_values( array_unique( $msgs ) );
			$row_checks = array_values( array_unique( $row_checks ) );
			$failed     = Scanner::failed( $page );
			$status     = $failed ? 'not_checked' : ( array() !== $row_checks ? 'recommended' : 'good' );
			$rows[]     = array(
				'url'           => $url,
				'lang'          => $lang,
				'http'          => (int) $page['code'],
				'declared_lang' => (string) $page['lang'],
				'canonical'     => (string) $page['canonical'],
				'alternates'    => count( (array) $page['alternates'] ),
				'status'        => $status,
				'checks'        => $row_checks,
				'issues'        => $msgs,
			);
			if ( isset( $languages[ $lang ] ) ) {
				++$languages[ $lang ]['pages'];
			}
		}

		foreach ( $languages as $slug => &$language ) {
			if ( $language['pages'] > 0 ) {
				$language['checks'] = array_fill_keys( $keys, 'good' );
			}
			foreach ( $rows as $row ) {
				if ( (string) $row['lang'] !== (string) $slug ) {
					continue;
				}
				foreach ( (array) $row['checks'] as $key ) {
					if ( isset( $language['checks'][ $key ] ) ) {
						$language['checks'][ $key ] = 'recommended';
					}
				}
			}
		}
		unset( $language );

		return array(
			'time'      => time(),
			'pages'     => count( $scan['pages'] ),
			'languages' => $languages,
			'checks'    => $statuses,
			'rows'      => $rows,
			'flags'     => array(
				'unreachable' => (bool) $scan['unreachable'],
				'stopped'     => (bool) $scan['stopped'],
				'limited'     => (bool) $scan['limited'],
				'failed'      => $has_failed,
			),
		);
	}

	/**
	 * Issues grouped by audit check key.
	 *
	 * @param array $scan Scan.
	 * @return array<string, list<array{url: string, message: string}>>
	 *
	 * @phpstan-param Scan $scan
	 */
	private static function issues( array $scan ): array {
		$out = array_fill_keys( array_keys( self::checks() ), array() );
		foreach ( $scan['sampled'] as $url => $sampled ) {
			$url  = (string) $url;
			$page = $scan['pages'][ $url ] ?? null;
			if ( null === $page ) {
				continue;
			}
			$slug = (string) ( $sampled['lang'] ?? '' );
			$name = (string) ( $scan['languages'][ $slug ]['name'] ?? $slug );
			if ( Scanner::failed( $page ) ) {
				$out['urls'][] = array(
					'url'     => $url,
					'message' => '' !== $page['error']
						? sprintf(
							/* translators: %s: error message. */
							__( 'This page could not be checked: %s', 'companion-for-polylang' ),
							$page['error']
						)
						: sprintf(
							/* translators: %d: HTTP status code. */
							__( 'This page could not be checked: the server answered with an error (HTTP %d).', 'companion-for-polylang' ),
							$page['code']
						),
				);
				continue;
			}
			if ( $page['code'] >= 300 && $page['code'] < 400 ) {
				$out['urls'][] = array(
					'url'     => $url,
					'message' => '' !== $page['location']
						? sprintf( /* translators: 1: language name, 2: URL. */ __( 'This %1$s page redirects to another address (%2$s), so search engines may not index it.', 'companion-for-polylang' ), $name, $page['location'] )
						: __( 'This page redirects to another address, so links and alternate links to it lead to a redirect.', 'companion-for-polylang' ),
				);
				continue;
			}
			if ( $page['code'] >= 400 ) {
				$out['urls'][] = array(
					'url'     => $url,
					'message' => sprintf( /* translators: %d: HTTP status code. */ __( 'This page returns an error (HTTP %d), so search engines may not index it.', 'companion-for-polylang' ), $page['code'] ),
				);
				continue;
			}
			if ( $page['code'] < 200 ) {
				continue;
			}
			if ( '' !== $page['canonical'] ) {
				$canonical = self::resolve( (string) $page['canonical'], $url );
				if ( Scanner::normalize( $url ) !== Scanner::normalize( $canonical ) ) {
					$out['canonical'][] = array(
						'url'     => $url,
						'message' => sprintf( /* translators: %s: URL. */ __( 'The canonical of this page points to another address (%s), so search engines may drop this page.', 'companion-for-polylang' ), $canonical ),
					);
				}
			}
			if ( '' !== $page['lang'] && isset( $scan['languages'][ $slug ] ) ) {
				$expected = self::primary( (string) $scan['languages'][ $slug ]['locale'] );
				$declared = self::primary( (string) $page['lang'] );
				if ( '' !== $expected && $declared !== $expected ) {
					$out['page-lang'][] = array(
						'url'     => $url,
						'message' => sprintf(
							/* translators: 1: language name of the page, 2: the language the page declares. */
							__( 'This page is %1$s but declares %2$s in its lang attribute.', 'companion-for-polylang' ),
							$name,
							(string) $page['lang']
						),
					);
				}
			}
			if ( $page['noindex'] ) {
				$out['indexability'][] = array(
					'url'     => $url,
					'message' => __( 'This page asks search engines not to index it.', 'companion-for-polylang' ),
				);
			}
			foreach ( (array) $page['alternates'] as $alt ) {
				$target = $scan['pages'][ $alt['href'] ] ?? null;
				if ( is_array( $target ) && ! empty( $target['noindex'] ) ) {
					$out['indexability'][] = array(
						'url'     => $url,
						'message' => sprintf( /* translators: %s: URL. */ __( 'The hreflang link to %s goes to a page that asks search engines not to index it.', 'companion-for-polylang' ), $alt['href'] ),
					);
				}
			}
		}

		foreach ( Report::all_hreflang_issues( $scan ) as $issue ) {
			$out['hreflang'][] = array(
				'url'     => (string) $issue['url'],
				'message' => (string) $issue['message'],
			);
		}
		return $out;
	}

	/**
	 * Number of pages whose fetch failed.
	 *
	 * @param array $scan Scan.
	 *
	 * @phpstan-param Scan $scan
	 */
	private static function failed_pages( array $scan ): int {
		$count = 0;
		foreach ( $scan['pages'] as $page ) {
			if ( Scanner::failed( $page ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Language slug of a fetched URL.
	 *
	 * @param array  $scan Scan.
	 * @param string $url  URL.
	 *
	 * @phpstan-param Scan $scan
	 */
	private static function row_language( array $scan, string $url ): string {
		if ( isset( $scan['sampled'][ $url ]['lang'] ) ) {
			return (string) $scan['sampled'][ $url ]['lang'];
		}
		foreach ( $scan['sampled'] as $sampled ) {
			foreach ( (array) ( $sampled['group'] ?? array() ) as $lang => $href ) {
				if ( (string) $href === $url ) {
					return (string) $lang;
				}
			}
		}
		foreach ( $scan['homes'] as $lang => $home ) {
			if ( (string) $home === $url ) {
				return (string) $lang;
			}
		}
		return '';
	}

	/**
	 * Canonical made absolute against the page URL.
	 *
	 * @param string $href Canonical.
	 * @param string $url  Page URL.
	 */
	private static function resolve( string $href, string $url ): string {
		if ( Scanner::is_absolute( $href ) || ! str_starts_with( $href, '/' ) || str_starts_with( $href, '//' ) ) {
			return $href;
		}
		return Scanner::origin( $url ) . $href;
	}

	/**
	 * Primary language subtag, lowercase.
	 *
	 * @param string $tag Locale or lang tag.
	 */
	private static function primary( string $tag ): string {
		$parts = preg_split( '/[-_]/', strtolower( trim( $tag ) ) );
		return is_array( $parts ) ? (string) $parts[0] : '';
	}

	/**
	 * Stores a snapshot in a transient, with a non-autoloaded option fallback for sites where
	 * transients are dropped or cleared early.
	 *
	 * @param array<string, mixed> $audit Snapshot.
	 */
	public static function store( array $audit ): void {
		set_transient( self::TRANSIENT, $audit, self::LIFETIME );
		update_option(
			self::OPTION,
			array(
				'time'  => time(),
				'audit' => $audit,
			),
			false
		);
	}

	/**
	 * The stored snapshot, or null when missing or corrupt.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function stored(): ?array {
		$audit = get_transient( self::TRANSIENT );
		if ( self::is_snapshot( $audit ) ) {
			return $audit;
		}
		$saved = get_option( self::OPTION );
		if (
			is_array( $saved )
			&& isset( $saved['time'], $saved['audit'] )
			&& time() - (int) $saved['time'] <= self::LIFETIME
			&& self::is_snapshot( $saved['audit'] )
		) {
			return $saved['audit'];
		}
		return null;
	}

	/**
	 * Removes the fallback snapshot when the transient is deleted.
	 */
	public static function forget(): void {
		delete_option( self::OPTION );
	}

	/**
	 * Whether a value looks like an audit snapshot.
	 *
	 * @param mixed $audit Value.
	 */
	private static function is_snapshot( $audit ): bool {
		return is_array( $audit ) && isset( $audit['checks'], $audit['rows'], $audit['languages'] ) && is_array( $audit['checks'] ) && is_array( $audit['rows'] );
	}

	/**
	 * Whether any check needs attention, the summary is not checked yet, or all are good.
	 *
	 * @param array<string, mixed> $audit Snapshot.
	 */
	private static function summary_status( array $audit ): string {
		$flags = isset( $audit['flags'] ) && is_array( $audit['flags'] ) ? $audit['flags'] : array();
		if ( ! empty( $flags['unreachable'] ) || ! empty( $flags['stopped'] ) || ! empty( $flags['failed'] ) || 0 === (int) ( $audit['pages'] ?? 0 ) ) {
			return 'not_checked';
		}
		foreach ( $audit['checks'] as $check ) {
			if ( is_array( $check ) && 'recommended' === ( $check['status'] ?? '' ) ) {
				return 'recommended';
			}
		}
		return 'good';
	}

	/**
	 * Renders the screen.
	 *
	 * @param Adapter $polylang Polylang adapter.
	 */
	public static function render( Adapter $polylang ): void {
		$languages = (array) pll_languages_list( array( 'fields' => '' ) );
		$audit     = self::stored();
		$done      = isset( $_GET['cfpll_seo'] ) && 'done' === sanitize_key( wp_unslash( $_GET['cfpll_seo'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice selection.
		$failed    = isset( $_GET['cfpll_seo'] ) && 'failed' === sanitize_key( wp_unslash( $_GET['cfpll_seo'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice selection.
		?>
		<div class="wrap cfpll-admin cfpll-seo-audit">
			<h1><?php esc_html_e( 'Multilingual SEO audit', 'companion-for-polylang' ); ?></h1>
			<p class="cfpll-seo-intro">
				<span class="cfpll-readonly-badge" title="<?php esc_attr_e( 'This audit only reads your pages. It never edits content, options, redirects or Polylang settings.', 'companion-for-polylang' ); ?>"><?php esc_html_e( 'Read-only', 'companion-for-polylang' ); ?></span>
				<?php esc_html_e( 'Checks how your multilingual pages look to search engines: hreflang links, canonical URLs, page languages, translated URLs and indexability. The audit fetches a sample of your pages as a logged-out visitor and never changes your content or settings.', 'companion-for-polylang' ); ?>
			</p>
			<?php if ( count( $languages ) < 2 ) : ?>
				<p><?php esc_html_e( 'Add a second language to run the multilingual SEO audit.', 'companion-for-polylang' ); ?></p>
			<?php else : ?>
				<?php if ( $done ) : ?>
					<div class="notice notice-success inline"><p><?php esc_html_e( 'The SEO audit finished.', 'companion-for-polylang' ); ?></p></div>
				<?php elseif ( $failed ) : ?>
					<div class="notice notice-error inline"><p><?php esc_html_e( 'The SEO audit ran but its results could not be saved. Please try again.', 'companion-for-polylang' ); ?></p></div>
				<?php endif; ?>
				<?php self::summary( $audit ); ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="cfpll-seo-audit-form">
					<input type="hidden" name="action" value="cfpll_seo_audit" />
					<?php wp_nonce_field( 'cfpll_seo_audit' ); ?>
					<button type="submit" class="button button-primary" id="cfpll-seo-audit-run" name="cfpll-seo-audit-run" title="<?php esc_attr_e( 'Fetches a sample of your pages as a logged-out visitor. Read-only: it never changes your content or settings.', 'companion-for-polylang' ); ?>"><?php esc_html_e( 'Run SEO audit', 'companion-for-polylang' ); ?></button>
					<a class="button" href="<?php echo esc_url( admin_url( 'site-health.php' ) ); ?>" title="<?php esc_attr_e( 'Opens the same multilingual checks under Tools → Site Health.', 'companion-for-polylang' ); ?>"><?php esc_html_e( 'Open Site Health', 'companion-for-polylang' ); ?></a>
				</form>
				<?php if ( null !== $audit ) : ?>
					<?php self::check_cards( $audit ); ?>
					<?php self::language_cards( $audit ); ?>
					<?php self::url_table( $audit ); ?>
				<?php else : ?>
					<?php self::getting_started(); ?>
				<?php endif; ?>
				<h2><?php esc_html_e( 'Configuration summary', 'companion-for-polylang' ); ?></h2>
				<p class="cfpll-seo-section-help"><?php esc_html_e( 'These are your current site settings, shown for context only. The audit does not change any of them.', 'companion-for-polylang' ); ?></p>
				<?php self::config_table( $polylang ); ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The readiness summary.
	 *
	 * @param array<string, mixed>|null $audit Snapshot.
	 */
	private static function summary( ?array $audit ): void {
		if ( null === $audit ) {
			?>
			<div class="cfpll-seo-summary" data-status="not_checked">
				<h2><?php esc_html_e( 'No SEO audit has been run yet.', 'companion-for-polylang' ); ?></h2>
				<p><?php esc_html_e( 'Run the audit to check whether your translated pages are easy for search engines to understand. It reads a small sample of your pages as a normal visitor would and then tells you what passed and what needs attention.', 'companion-for-polylang' ); ?></p>
			</div>
			<?php
			return;
		}
		$status = self::summary_status( $audit );
		$label  = array(
			'good'        => __( 'Multilingual SEO ready', 'companion-for-polylang' ),
			'recommended' => __( 'SEO improvements recommended', 'companion-for-polylang' ),
			'not_checked' => __( 'Some pages could not be checked', 'companion-for-polylang' ),
		)[ $status ];
		$next   = array(
			'good'        => __( 'Nothing needs fixing in the sampled pages. Run the audit again after you change translations, URLs or SEO settings.', 'companion-for-polylang' ),
			'recommended' => __( 'Open the checks marked Needs attention below, fix the listed problems on those URLs, then run the audit again.', 'companion-for-polylang' ),
			'not_checked' => __( 'Some pages could not be fetched. Make sure your site can request its own pages (loopback requests), then run the audit again. Any results that were collected are still shown below.', 'companion-for-polylang' ),
		)[ $status ];
		$passed = 0;
		$total  = count( self::checks() );
		foreach ( (array) $audit['checks'] as $check ) {
			if ( is_array( $check ) && 'good' === ( $check['status'] ?? '' ) ) {
				++$passed;
			}
		}
		$time = (int) ( $audit['time'] ?? 0 );
		printf(
			'<div class="cfpll-seo-summary" data-status="%s"><h2><span class="cfpll-seo-icon" aria-hidden="true">%s</span> %s</h2><p>%s</p><p class="cfpll-seo-next">%s</p></div>',
			esc_attr( $status ),
			esc_html( 'good' === $status ? '✓' : ( 'recommended' === $status ? '!' : '–' ) ),
			esc_html( $label ),
			esc_html(
				sprintf(
					/* translators: 1: languages, 2: pages, 3: checks passed, 4: checks total, 5: date and time. */
					__( 'Languages: %1$d. Pages checked: %2$d. Checks passed: %3$d of %4$d. Last run: %5$s.', 'companion-for-polylang' ),
					count( (array) $audit['languages'] ),
					(int) ( $audit['pages'] ?? 0 ),
					$passed,
					$total,
					$time > 0 ? (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time ) : __( 'unknown', 'companion-for-polylang' )
				)
			),
			esc_html( $next )
		);
	}

	/**
	 * Plain-language introduction shown before the first audit.
	 */
	private static function getting_started(): void {
		?>
		<div class="cfpll-seo-getting-started">
			<h2><?php esc_html_e( 'How the audit works', 'companion-for-polylang' ); ?></h2>
			<ol class="cfpll-seo-steps">
				<li><strong><?php esc_html_e( 'Run the audit.', 'companion-for-polylang' ); ?></strong> <?php esc_html_e( 'It fetches a small sample of pages from each language as a logged-out visitor.', 'companion-for-polylang' ); ?></li>
				<li><strong><?php esc_html_e( 'Read the results.', 'companion-for-polylang' ); ?></strong> <?php esc_html_e( 'Each check says what it found and links to the exact URLs that need attention.', 'companion-for-polylang' ); ?></li>
				<li><strong><?php esc_html_e( 'Fix and run again.', 'companion-for-polylang' ); ?></strong> <?php esc_html_e( 'The audit only reads your pages. Make changes in your site or Polylang settings, then run it again to see if the issue is gone.', 'companion-for-polylang' ); ?></li>
			</ol>
			<h3><?php esc_html_e( 'What the audit checks', 'companion-for-polylang' ); ?></h3>
			<ul class="cfpll-seo-preview">
				<?php foreach ( self::checks() as list( $title, $explanation ) ) : ?>
					<li><strong><?php echo esc_html( $title ); ?></strong> <?php echo esc_html( $explanation ); ?></li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php
	}

	/**
	 * The five check cards.
	 *
	 * @param array<string, mixed>|null $audit Snapshot.
	 */
	private static function check_cards( ?array $audit ): void {
		echo '<h2>' . esc_html__( 'SEO checks', 'companion-for-polylang' ) . '</h2><p class="cfpll-seo-section-help">' . esc_html__( 'Each card covers one area search engines check. Open the link on a card to see the affected URLs and what to fix.', 'companion-for-polylang' ) . '</p><div class="cfpll-seo-checks">';
		foreach ( self::checks() as $key => list( $title, $explanation ) ) {
			$check  = null !== $audit && isset( $audit['checks'][ $key ] ) && is_array( $audit['checks'][ $key ] ) ? $audit['checks'][ $key ] : null;
			$status = null === $check ? 'not_checked' : (string) ( $check['status'] ?? 'not_checked' );
			$issues = null === $check ? 0 : (int) ( $check['issues'] ?? 0 );
			$label  = 'good' === $status ? __( 'Passed', 'companion-for-polylang' ) : ( 'recommended' === $status ? __( 'Needs attention', 'companion-for-polylang' ) : __( 'Not checked', 'companion-for-polylang' ) );
			$help   = $explanation . ' ' . self::status_help( $status );
			printf(
				'<div class="cfpll-seo-check" data-check="%s" data-status="%s" title="%s"><h3>%s</h3><p><span class="cfpll-seo-badge" data-status="%s" title="%s">%s</span></p><p>%s</p><p>%s</p><p><a href="#cfpll-seo-issues-%s">%s</a></p></div>',
				esc_attr( $key ),
				esc_attr( $status ),
				esc_attr( $help ),
				esc_html( $title ),
				esc_attr( $status ),
				esc_attr( $help ),
				esc_html( $label ),
				esc_html( $explanation ),
				esc_html(
					sprintf(
						/* translators: %d: issues. */
						_n( '%d issue', '%d issues', $issues, 'companion-for-polylang' ),
						$issues
					)
				),
				esc_attr( $key ),
				esc_html__( 'View URLs and issues', 'companion-for-polylang' )
			);
		}
		echo '</div>';
	}

	/**
	 * Hover help for a check or URL status.
	 *
	 * @param string $status Status key.
	 */
	private static function status_help( string $status ): string {
		if ( 'good' === $status ) {
			return __( 'Read-only: this check passed and found no issues in the sampled pages.', 'companion-for-polylang' );
		}
		if ( 'recommended' === $status ) {
			return __( 'Read-only: this check found issues to review in the listed URLs and issues.', 'companion-for-polylang' );
		}
		return __( 'Read-only: this check could not be completed, for example because a page fetch failed.', 'companion-for-polylang' );
	}

	/**
	 * Per-language cards.
	 *
	 * @param array<string, mixed> $audit Snapshot.
	 */
	private static function language_cards( array $audit ): void {
		echo '<h2>' . esc_html__( 'By language', 'companion-for-polylang' ) . '</h2><p class="cfpll-seo-section-help">' . esc_html__( 'A quick summary for each language: how many of its sampled pages were checked and how many checks passed.', 'companion-for-polylang' ) . '</p><div class="cfpll-seo-languages">';
		$cats    = array_keys( self::checks() );
		$default = function_exists( 'pll_default_language' ) ? (string) pll_default_language() : '';
		foreach ( (array) $audit['languages'] as $slug => $language ) {
			$slug        = (string) $slug;
			$rows        = array_values( array_filter( (array) $audit['rows'], static fn( $row ): bool => (string) ( $row['lang'] ?? '' ) === $slug ) );
			$pages       = isset( $language['pages'] ) ? (int) $language['pages'] : count( $rows );
			$count       = 0;
			$not_checked = false;
			foreach ( $rows as $row ) {
				$count += count( (array) ( $row['issues'] ?? array() ) );
				if ( 'not_checked' === ( $row['status'] ?? '' ) ) {
					$not_checked = true;
				}
			}
			if ( 0 === $pages ) {
				$passed = __( 'No pages checked', 'companion-for-polylang' );
				$state  = __( 'Not checked', 'companion-for-polylang' );
			} else {
				if ( isset( $language['checks'] ) && is_array( $language['checks'] ) ) {
					$ok = 0;
					foreach ( $cats as $cat ) {
						if ( 'good' === ( $language['checks'][ $cat ] ?? '' ) ) {
							++$ok;
						}
					}
				} else {
					$ok = count( $cats );
					foreach ( $rows as $row ) {
						if ( 'good' !== ( $row['status'] ?? '' ) ) {
							$ok = max( 0, $ok - 1 );
						}
					}
				}
				$passed = sprintf(
					/* translators: 1: passed checks, 2: total checks. */
					__( '%1$d of %2$d checks passed', 'companion-for-polylang' ),
					$ok,
					count( $cats )
				);
				$state = $not_checked ? __( 'Could not check', 'companion-for-polylang' ) : ( $count > 0 ? __( 'Needs attention', 'companion-for-polylang' ) : __( 'OK', 'companion-for-polylang' ) );
			}
			$name = (string) ( $language['name'] ?? $slug );
			$home = (string) ( $language['home'] ?? '' );
			if ( '' === $home && function_exists( 'pll_home_url' ) ) {
				$home = (string) pll_home_url( $slug );
			}
			$label = $slug === $default ? sprintf( /* translators: %s: language name. */ __( '%s — default language', 'companion-for-polylang' ), $name ) : $name;
			?>
			<div class="cfpll-seo-language" data-language="<?php echo esc_attr( $slug ); ?>">
				<h3><?php echo esc_html( $label ); ?></h3>
				<p><code><?php echo esc_html( $slug ); ?></code> · <?php echo esc_html( (string) ( $language['locale'] ?? '' ) ); ?></p>
				<p><?php echo '' !== $home ? '<a href="' . esc_url( $home ) . '">' . esc_html( $home ) . '</a>' : '—'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?></p>
				<p><?php echo esc_html( sprintf( /* translators: %d: pages checked. */ _n( '%d page checked', '%d pages checked', $pages, 'companion-for-polylang' ), $pages ) ); ?></p>
				<p><?php echo esc_html( $passed ); ?></p>
				<p title="<?php esc_attr_e( 'Read-only: OK means no issues were found for this language; Needs attention means at least one check found an issue; Could not check means a page fetch failed.', 'companion-for-polylang' ); ?>"><?php echo esc_html( $state . ' · ' . sprintf( /* translators: %d: issues. */ _n( '%d issue', '%d issues', $count, 'companion-for-polylang' ), $count ) ); ?></p>
			</div>
			<?php
		}
		echo '</div>';
	}

	/**
	 * The URL detail table.
	 *
	 * @param array<string, mixed> $audit Snapshot.
	 */
	private static function url_table( array $audit ): void {
		$keys    = array_keys( self::checks() );
		$placed  = array_fill_keys( $keys, false );
		$present = array_fill_keys( $keys, false );
		foreach ( (array) $audit['rows'] as $row ) {
			foreach ( (array) ( $row['checks'] ?? array() ) as $check ) {
				if ( isset( $present[ (string) $check ] ) ) {
					$present[ (string) $check ] = true;
				}
			}
		}
		?>
		<h2><?php esc_html_e( 'URLs checked', 'companion-for-polylang' ); ?></h2>
		<p class="cfpll-seo-section-help"><?php esc_html_e( 'Every URL the audit fetched, with its language, HTTP status, declared page language, canonical link and the issues found on that page.', 'companion-for-polylang' ); ?></p>
		<?php foreach ( $keys as $check ) : ?>
			<?php if ( ! $present[ $check ] ) : ?>
				<span id="cfpll-seo-issues-<?php echo esc_attr( $check ); ?>" class="cfpll-seo-anchor"></span>
			<?php endif; ?>
		<?php endforeach; ?>
		<div class="cfpll-table-wrap">
		<table class="widefat striped cfpll-seo-urls">
			<caption><?php esc_html_e( 'Each URL fetched during the last SEO audit, with its language, status and issues.', 'companion-for-polylang' ); ?></caption>
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Language', 'companion-for-polylang' ); ?></th>
				<th scope="col"><?php esc_html_e( 'URL', 'companion-for-polylang' ); ?></th>
				<th scope="col"><?php esc_html_e( 'HTTP', 'companion-for-polylang' ); ?></th>
				<th scope="col"><?php esc_html_e( 'HTML lang', 'companion-for-polylang' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Canonical', 'companion-for-polylang' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Hreflang set', 'companion-for-polylang' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Status and issues', 'companion-for-polylang' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( (array) $audit['rows'] as $row ) : ?>
				<?php
				$url    = (string) ( $row['url'] ?? '' );
				$status = (string) ( $row['status'] ?? 'not_checked' );
				$label  = 'good' === $status ? __( 'OK', 'companion-for-polylang' ) : ( 'recommended' === $status ? __( 'Needs attention', 'companion-for-polylang' ) : __( 'Could not check', 'companion-for-polylang' ) );
				$lang   = (string) ( $row['lang'] ?? '' );
				$http   = (int) ( $row['http'] ?? 0 );
				$issues = (array) ( $row['issues'] ?? array() );
				$checks = array_values( array_filter( array_map( 'strval', (array) ( $row['checks'] ?? array() ) ), static fn( string $check ): bool => isset( $placed[ $check ] ) ) );
				?>
				<tr class="cfpll-seo-url" data-status="<?php echo esc_attr( $status ); ?>">
					<td><?php echo esc_html( '' !== $lang ? $lang : '—' ); ?></td>
					<td><?php echo Scanner::is_absolute( $url ) ? '<a href="' . esc_url( $url ) . '">' . esc_html( $url ) . '</a>' : '<code>' . esc_html( $url ) . '</code>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?></td>
					<td><?php echo esc_html( $http > 0 ? (string) $http : '—' ); ?></td>
					<td><?php echo esc_html( '' !== (string) ( $row['declared_lang'] ?? '' ) ? (string) $row['declared_lang'] : __( 'None', 'companion-for-polylang' ) ); ?></td>
					<td><?php echo esc_html( '' !== (string) ( $row['canonical'] ?? '' ) ? (string) $row['canonical'] : __( 'None', 'companion-for-polylang' ) ); ?></td>
					<td><?php echo esc_html( 0 === (int) ( $row['alternates'] ?? 0 ) ? __( 'None', 'companion-for-polylang' ) : sprintf( /* translators: %d: hreflang links. */ _n( '%d link', '%d links', (int) $row['alternates'], 'companion-for-polylang' ), (int) $row['alternates'] ) ); ?></td>
					<td>
						<?php
						foreach ( $checks as $check ) :
							if ( ! $placed[ $check ] ) :
								$placed[ $check ] = true;
								?>
								<span id="cfpll-seo-issues-<?php echo esc_attr( $check ); ?>" class="cfpll-seo-anchor"></span>
								<?php
							endif;
						endforeach;
						?>
						<span class="cfpll-seo-badge" data-status="<?php echo esc_attr( $status ); ?>" title="<?php echo esc_attr( self::status_help( $status ) ); ?>"><?php echo esc_html( $label ); ?></span>
						<?php if ( array() !== $issues ) : ?>
							<ul class="cfpll-seo-issues">
								<?php foreach ( $issues as $message ) : ?>
									<li><?php echo esc_html( (string) $message ); ?></li>
								<?php endforeach; ?>
							</ul>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		</div>
		<?php
	}

	/**
	 * The configuration summary rows.
	 *
	 * @param Adapter $polylang Polylang adapter.
	 */
	private static function config_table( Adapter $polylang ): void {
		$mode    = (int) $polylang->option( 'force_lang' );
		$modes   = array(
			0 => __( 'Language from content', 'companion-for-polylang' ),
			1 => __( 'Directory', 'companion-for-polylang' ),
			2 => __( 'Subdomain', 'companion-for-polylang' ),
			3 => __( 'Domain', 'companion-for-polylang' ),
		);
		$raw     = Options::raw();
		$slug_on = Options::is_module_enabled( 'slug' );
		$slug    = isset( $raw['slug'] ) && is_array( $raw['slug'] ) ? $raw['slug'] : array();
		$bases   = 0;
		if ( isset( $slug['bases'] ) && is_array( $slug['bases'] ) ) {
			foreach ( $slug['bases'] as $per_language ) {
				if ( is_array( $per_language ) ) {
					$bases += count( array_filter( $per_language, 'is_string' ) );
				}
			}
		}
		$yoast   = defined( 'WPSEO_VERSION' );
		$rank    = class_exists( 'RankMath' );
		$plugin  = $yoast ? __( 'Yoast SEO — compatible', 'companion-for-polylang' ) : ( $rank ? __( 'Rank Math — compatible', 'companion-for-polylang' ) : __( 'No supported SEO plugin detected', 'companion-for-polylang' ) );
		$core    = function_exists( 'wp_sitemaps_get_server' ) && wp_sitemaps_get_server()->sitemaps_enabled();
		$sitemap = $core
			? array( __( 'WordPress core sitemaps enabled', 'companion-for-polylang' ), 'OK' )
			: ( $yoast || $rank
				? array( __( 'Handled by your SEO plugin', 'companion-for-polylang' ), 'OK' )
				: array( __( 'Sitemaps disabled', 'companion-for-polylang' ), 'Needs attention' ) );
		$rows    = array(
			array( __( 'Polylang URL mode', 'companion-for-polylang' ), $modes[ $mode ] ?? __( 'Unknown', 'companion-for-polylang' ), 'Info', __( 'How Polylang places the language in your URLs: directory, subdomain, domain or language from content.', 'companion-for-polylang' ) ),
			array( __( 'Translated URL slugs', 'companion-for-polylang' ), $slug_on ? sprintf( /* translators: %d: custom bases. */ __( 'On — %d custom bases', 'companion-for-polylang' ), $bases ) : __( 'Off — standard Polylang URLs', 'companion-for-polylang' ), 'Info', __( 'Whether Companion for Polylang translates URL slugs and how many custom bases are configured.', 'companion-for-polylang' ) ),
		);
		if ( $slug_on ) {
			$rows[] = array( __( 'hreflang x-default', 'companion-for-polylang' ), (string) ( $slug['x_default'] ?? 'polylang' ), 'Info', __( 'Which URL is sent as x-default in hreflang links: the Polylang default or a chosen language.', 'companion-for-polylang' ) );
		}
		$rows[] = array( __( 'SEO plugin compatibility', 'companion-for-polylang' ), $plugin, ( $yoast || $rank ) ? 'OK' : 'Info', __( 'Shows whether Yoast SEO or Rank Math is active and recognised as compatible.', 'companion-for-polylang' ) );
		$rows[] = array( __( 'Sitemaps', 'companion-for-polylang' ), $sitemap[0], $sitemap[1], __( 'Checks whether WordPress core sitemaps are enabled, or whether your SEO plugin handles sitemaps.', 'companion-for-polylang' ) );
		?>
		<p class="cfpll-seo-config-help"><?php esc_html_e( 'Status key: OK means the setting is configured as expected; Info is for reference only and needs no action; Needs attention means you should review the setting because it can affect multilingual SEO.', 'companion-for-polylang' ); ?></p>
		<div class="cfpll-table-wrap">
		<table class="widefat striped cfpll-seo-config">
			<caption><?php esc_html_e( 'Read-only summary of the site configuration used for multilingual SEO.', 'companion-for-polylang' ); ?></caption>
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Setting', 'companion-for-polylang' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Value', 'companion-for-polylang' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Status', 'companion-for-polylang' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $rows as list( $label, $value, $status, $help ) ) : ?>
				<?php $status_help = 'OK' === $status ? __( 'Configured as expected.', 'companion-for-polylang' ) : ( 'Needs attention' === $status ? __( 'Review this setting: it can affect multilingual SEO.', 'companion-for-polylang' ) : __( 'For reference only; no action needed.', 'companion-for-polylang' ) ); ?>
				<tr><th scope="row" title="<?php echo esc_attr( $help ); ?>"><?php echo esc_html( $label ); ?></th><td title="<?php echo esc_attr( $help ); ?>"><?php echo esc_html( $value ); ?></td><td title="<?php echo esc_attr( $status_help ); ?>"><?php echo esc_html( $status ); ?></td></tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		</div>
		<?php
	}
}
