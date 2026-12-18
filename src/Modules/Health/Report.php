<?php
/**
 * Turns a HEALTH scan into Site Health results, stores the last ones and shows them (docs/specs/health.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Health;

defined( 'ABSPATH' ) || exit;

/**
 * Results of the two tests, the stored `cfpll_health_last`, the Info tab section and the Companion page panel.
 *
 * Issue lines are kept as a URL and a plain-text sentence, and escaped where they are printed: URLs through
 * esc_url() (or esc_html() when the "URL" is not an address), sentences through esc_html().
 *
 * @phpstan-import-type Scan from Scanner
 * @phpstan-import-type Page from Scanner
 * @phpstan-type Issue array{url: string, message: string}
 * @phpstan-type Stored array{time: int, pages: int, status: string, label: string, issues: list<Issue>, more: int}
 */
final class Report {

	public const HREFLANG   = 'cfpll_hreflang';
	public const CANONICAL  = 'cfpll_canonical';
	public const TRANSIENT  = 'cfpll_health_last';
	public const MAX_ISSUES = 10;
	public const GUIDE_URL  = 'https://developers.google.com/search/docs/specialty/international/localized-versions';

	/**
	 * The two test names.
	 *
	 * @return string[]
	 */
	public static function tests(): array {
		return array( self::HREFLANG, self::CANONICAL );
	}

	/**
	 * Every hreflang issue of a scan, without the truncation of result().
	 *
	 * @param array $scan Scan.
	 * @return list<Issue>
	 *
	 * @phpstan-param Scan $scan
	 */
	public static function all_hreflang_issues( array $scan ): array {
		return self::hreflang_issues( $scan );
	}

	/**
	 * Short title of a test, for the test list, the Info tab and the panel.
	 *
	 * @param string $test Test name.
	 */
	public static function title( string $test ): string {
		return self::HREFLANG === $test
			? __( 'Language alternate links (hreflang)', 'companion-for-polylang' )
			: __( 'Canonical links and page languages', 'companion-for-polylang' );
	}

	/**
	 * The Site Health result of a test.
	 *
	 * @param string $test Test name.
	 * @param array  $scan Scan.
	 * @return array<string, mixed> The Site Health keys, plus `issues`, `more` and `pages` for store() (see for_site_health()).
	 *
	 * @phpstan-param Scan $scan
	 */
	public static function result( string $test, array $scan ): array {
		$failed = self::failures( $scan );
		$issues = array_merge( $failed, self::HREFLANG === $test ? self::hreflang_issues( $scan ) : self::canonical_issues( $scan ) );
		$pages  = count( $scan['pages'] );

		if ( ! empty( $failed ) || $scan['unreachable'] ) {
			$status = 'recommended';
			$label  = __( 'Some pages could not be checked', 'companion-for-polylang' );
		} elseif ( ! empty( $issues ) ) {
			$status = 'recommended';
			$label  = self::HREFLANG === $test
				? __( 'Some language alternate links (hreflang) need attention', 'companion-for-polylang' )
				: __( 'Some canonical links or page languages need attention', 'companion-for-polylang' );
		} elseif ( $scan['stopped'] ) {
			$status = 'recommended';
			$label  = __( 'The multilingual check stopped early', 'companion-for-polylang' );
		} else {
			$status = 'good';
			$label  = self::HREFLANG === $test
				? __( 'Language alternate links (hreflang) are set correctly', 'companion-for-polylang' )
				: __( 'Canonical links and page languages match', 'companion-for-polylang' );
		}

		$description = '<p>' . esc_html(
			self::HREFLANG === $test
				? __( 'Companion for Polylang fetched a sample of your pages as a logged-out visitor and checked their language alternate links (hreflang): one set per page, each page listing itself, every alternate linking back, and every target answering without a redirect or a request not to be indexed.', 'companion-for-polylang' )
				: __( 'Companion for Polylang fetched a sample of your pages as a logged-out visitor and checked that each page\'s canonical link points to itself and that its language attribute matches its language.', 'companion-for-polylang' )
		) . '</p>';
		if ( $scan['unreachable'] ) {
			$description .= '<p>' . esc_html__( 'None of the language home pages could be fetched, so nothing else was checked. Your site may block requests to itself (loopback requests), for example with HTTP authentication or a firewall. See the "Loopback request" test in Tools → Site Health.', 'companion-for-polylang' ) . '</p>';
		}
		if ( $scan['stopped'] ) {
			$description .= '<p>' . esc_html(
				sprintf(
					/* translators: %d: seconds. */
					__( 'The check stopped early because the site answered too slowly: no page is fetched more than %d seconds after the check began.', 'companion-for-polylang' ),
					(int) Scanner::TIME_BUDGET
				)
			) . '</p>';
		}
		if ( $scan['limited'] ) {
			$description .= '<p>' . esc_html(
				sprintf(
					/* translators: %d: maximum number of pages. */
					__( 'The check was limited to %d pages.', 'companion-for-polylang' ),
					Scanner::MAX_FETCHES
				)
			) . '</p>';
		}
		$description .= '<p>' . esc_html(
			sprintf(
				/* translators: %d: number of pages. */
				_n( '%d page checked.', '%d pages checked.', $pages, 'companion-for-polylang' ),
				$pages
			)
		) . '</p>';
		$description .= self::issue_list( array_slice( $issues, 0, self::MAX_ISSUES ), max( 0, count( $issues ) - self::MAX_ISSUES ) );

		$actions = sprintf(
			'<p><a href="%s" target="_blank" rel="noopener">%s</a></p>',
			esc_url( self::GUIDE_URL ),
			esc_html__( 'Google Search Central: tell Google about localized versions of your page', 'companion-for-polylang' )
		);

		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Companion for Polylang', 'companion-for-polylang' ),
				'color' => 'blue',
			),
			'description' => $description,
			'actions'     => $actions,
			'test'        => $test,
			'issues'      => array_slice( $issues, 0, self::MAX_ISSUES ),
			'more'        => max( 0, count( $issues ) - self::MAX_ISSUES ),
			'pages'       => $pages,
		);
	}

	/**
	 * Stores a result in `cfpll_health_last`, next to the other test's last result.
	 *
	 * @param array<string, mixed> $result Result from result().
	 */
	public static function store( array $result ): void {
		$stored = self::stored();
		$test   = (string) ( $result['test'] ?? '' );
		if ( ! in_array( $test, self::tests(), true ) ) {
			return;
		}
		$stored[ $test ] = array(
			'time'   => time(),
			'pages'  => (int) ( $result['pages'] ?? 0 ),
			'status' => (string) ( $result['status'] ?? '' ),
			'label'  => (string) ( $result['label'] ?? '' ),
			'issues' => array_values( (array) ( $result['issues'] ?? array() ) ),
			'more'   => (int) ( $result['more'] ?? 0 ),
		);
		set_transient( self::TRANSIENT, $stored, WEEK_IN_SECONDS + DAY_IN_SECONDS );
	}

	/**
	 * The result for Site Health: the stored-only keys removed.
	 *
	 * @param array<string, mixed> $result Result from result().
	 * @return array<string, mixed>
	 */
	public static function for_site_health( array $result ): array {
		unset( $result['issues'], $result['more'], $result['pages'] );
		return $result;
	}

	/**
	 * The stored results, by test name.
	 *
	 * @return array<string, Stored>
	 */
	public static function stored(): array {
		$stored = get_transient( self::TRANSIENT );
		if ( ! is_array( $stored ) ) {
			return array();
		}
		$out = array();
		foreach ( self::tests() as $test ) {
			if ( isset( $stored[ $test ] ) && is_array( $stored[ $test ] ) ) {
				$issues = array();
				foreach ( (array) ( $stored[ $test ]['issues'] ?? array() ) as $issue ) {
					if ( is_array( $issue ) ) {
						$issues[] = array(
							'url'     => (string) ( $issue['url'] ?? '' ),
							'message' => (string) ( $issue['message'] ?? '' ),
						);
					}
				}
				$out[ $test ] = array(
					'time'   => (int) ( $stored[ $test ]['time'] ?? 0 ),
					'pages'  => (int) ( $stored[ $test ]['pages'] ?? 0 ),
					'status' => (string) ( $stored[ $test ]['status'] ?? '' ),
					'label'  => (string) ( $stored[ $test ]['label'] ?? '' ),
					'issues' => $issues,
					'more'   => (int) ( $stored[ $test ]['more'] ?? 0 ),
				);
			}
		}
		return $out;
	}

	/**
	 * The Info tab section.
	 *
	 * @return array{label: string, description: string, fields: array<string, array{label: string, value: string}>}
	 */
	public static function info(): array {
		$stored = self::stored();
		$fields = array();
		foreach ( self::tests() as $test ) {
			if ( ! isset( $stored[ $test ] ) ) {
				$value = __( 'Not run yet', 'companion-for-polylang' );
			} else {
				$run   = $stored[ $test ];
				$parts = array(
					$run['label'],
					sprintf(
						/* translators: %s: date and time. */
						__( 'Last run: %s', 'companion-for-polylang' ),
						self::when( $run['time'] )
					),
					sprintf(
						/* translators: %d: number of pages. */
						__( 'Pages checked: %d', 'companion-for-polylang' ),
						$run['pages']
					),
				);
				foreach ( $run['issues'] as $issue ) {
					$parts[] = $issue['url'] . ' — ' . $issue['message'];
				}
				if ( $run['more'] > 0 ) {
					$parts[] = self::more( $run['more'] );
				}
				$value = implode( '; ', $parts );
			}
			$fields[ $test ] = array(
				'label' => self::title( $test ),
				'value' => $value,
			);
		}

		return array(
			'label'       => __( 'Companion for Polylang: multilingual check', 'companion-for-polylang' ),
			'description' => __( 'The last result of each multilingual check, as shown in the Status tab.', 'companion-for-polylang' ),
			'fields'      => $fields,
		);
	}

	/**
	 * The panel on the Modules tab of the Companion page. Reads `cfpll_health_last` only.
	 *
	 * @param bool $finished Whether the user just came back from "Check now".
	 */
	public static function panel( bool $finished ): void {
		$stored = self::stored();
		?>
		<div class="cfpll-health" id="cfpll-health">
			<h2><?php esc_html_e( 'Multilingual check', 'companion-for-polylang' ); ?></h2>
			<?php if ( $finished ) : ?>
				<div class="notice notice-success inline"><p><?php esc_html_e( 'The multilingual check finished.', 'companion-for-polylang' ); ?></p></div>
			<?php endif; ?>
			<p><?php esc_html_e( 'Fetches a sample of your pages as a logged-out visitor and checks their hreflang links, canonical links and page languages. It only reads your pages.', 'companion-for-polylang' ); ?></p>
			<?php foreach ( self::tests() as $test ) : ?>
				<?php
				if ( ! isset( $stored[ $test ] ) ) {
					continue;
				}
				$run = $stored[ $test ];
				?>
				<h3><?php echo esc_html( self::title( $test ) ); ?></h3>
				<p>
					<strong><?php echo esc_html( 'good' === $run['status'] ? __( 'Good:', 'companion-for-polylang' ) : __( 'Recommended:', 'companion-for-polylang' ) ); ?></strong>
					<?php echo esc_html( $run['label'] ); ?>
				</p>
				<p>
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: date and time, 2: number of pages. */
							__( 'Last run: %1$s. Pages checked: %2$d.', 'companion-for-polylang' ),
							self::when( $run['time'] ),
							$run['pages']
						)
					);
					?>
				</p>
				<?php echo self::issue_list( $run['issues'], $run['more'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts in issue_list(). ?>
			<?php endforeach; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="cfpll-health-form">
				<input type="hidden" name="action" value="cfpll_health_check" />
				<?php wp_nonce_field( 'cfpll_health_check' ); ?>
				<p>
					<?php submit_button( __( 'Check now', 'companion-for-polylang' ), 'secondary', 'cfpll-health-check', false ); ?>
					<?php if ( empty( $stored ) ) : ?>
						<span class="cfpll-health-not-run"><?php esc_html_e( 'Not run yet', 'companion-for-polylang' ); ?></span>
					<?php endif; ?>
					<a href="<?php echo esc_url( admin_url( 'site-health.php' ) ); ?>"><?php esc_html_e( 'Open Tools → Site Health', 'companion-for-polylang' ); ?></a>
				</p>
			</form>
			<script>
				(function(){var f=document.getElementById('cfpll-health-form'),b=document.getElementById('cfpll-health-check');if(!f||!b){return;}f.addEventListener('submit',function(){b.disabled=true;b.value='<?php echo esc_js( __( 'Checking…', 'companion-for-polylang' ) ); ?>';f.setAttribute('aria-busy','true');});})();
			</script>
		</div>
		<?php
	}

	/**
	 * An issue list, escaped.
	 *
	 * @param array $issues Issues to list.
	 * @param int   $more   How many more were found.
	 *
	 * @phpstan-param list<Issue> $issues
	 */
	private static function issue_list( array $issues, int $more ): string {
		if ( empty( $issues ) ) {
			return '';
		}
		$out = '<ul>';
		foreach ( $issues as $issue ) {
			$url  = $issue['url'];
			$link = Scanner::is_absolute( $url )
				? '<a href="' . esc_url( $url ) . '">' . esc_html( $url ) . '</a>'
				: '<code>' . esc_html( $url ) . '</code>';
			$id   = Scanner::is_absolute( $url ) ? (int) url_to_postid( $url ) : 0;
			if ( $id > 0 && current_user_can( 'edit_post', $id ) ) {
				$edit = get_edit_post_link( $id, 'raw' );
				if ( is_string( $edit ) && '' !== $edit ) {
					$link .= ' (<a href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit', 'companion-for-polylang' ) . '</a>)';
				}
			}
			$out .= '<li>' . $link . ' — ' . esc_html( $issue['message'] ) . '</li>';
		}
		$out .= '</ul>';
		if ( $more > 0 ) {
			$out .= '<p>' . esc_html( self::more( $more ) ) . '</p>';
		}
		return $out;
	}

	/**
	 * "and N more issues".
	 *
	 * @param int $more Count.
	 */
	private static function more( int $more ): string {
		return sprintf(
			/* translators: %d: number of issues not listed. */
			_n( 'and %d more issue', 'and %d more issues', $more, 'companion-for-polylang' ),
			$more
		);
	}

	/**
	 * A time for display.
	 *
	 * @param int $time Timestamp.
	 */
	private static function when( int $time ): string {
		return (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time );
	}

	/**
	 * One "could not be checked" issue per page whose fetch failed.
	 *
	 * @param array $scan Scan.
	 * @return list<Issue>
	 *
	 * @phpstan-param Scan $scan
	 */
	private static function failures( array $scan ): array {
		$out = array();
		foreach ( $scan['pages'] as $url => $page ) {
			if ( ! Scanner::failed( $page ) ) {
				continue;
			}
			$out[] = array(
				'url'     => (string) $url,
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
		}
		return $out;
	}

	/**
	 * Sampled pages that answered with a page, by URL.
	 *
	 * @param array $scan Scan.
	 * @return array<string, Page>
	 *
	 * @phpstan-param Scan $scan
	 */
	private static function checked_pages( array $scan ): array {
		$out = array();
		foreach ( array_keys( $scan['sampled'] ) as $url ) {
			$page = $scan['pages'][ $url ] ?? null;
			if ( null !== $page && ! Scanner::failed( $page ) && $page['code'] >= 200 && $page['code'] < 300 ) {
				$out[ $url ] = $page;
			}
		}
		return $out;
	}

	/**
	 * Whether an hreflang code is valid: `x-default`, or a 2 or 3 letter language with an optional region of
	 * 2 letters or 3 digits.
	 *
	 * @param string $code Code.
	 */
	public static function valid_code( string $code ): bool {
		return 1 === preg_match( '/^(x-default|[a-z]{2,3}(-([a-z]{2}|[0-9]{3}))?)$/i', $code );
	}

	/**
	 * Issues of `cfpll_hreflang`, in sample order.
	 *
	 * @param array $scan Scan.
	 * @return list<Issue>
	 *
	 * @phpstan-param Scan $scan
	 */
	private static function hreflang_issues( array $scan ): array {
		$out = array();
		foreach ( self::checked_pages( $scan ) as $url => $page ) {
			if ( empty( $page['alternates'] ) ) {
				continue; // No hreflang on the page: Polylang prints none on an untranslated page.
			}
			$self  = Scanner::normalize( $url );
			$codes = array_count_values( array_map( static fn( array $alt ): string => strtolower( $alt['code'] ), $page['alternates'] ) );
			if ( ( $codes['x-default'] ?? 0 ) > 1 ) {
				$out[] = self::issue( $url, __( 'This page has more than one x-default hreflang link.', 'companion-for-polylang' ) );
			}
			unset( $codes['x-default'] );
			if ( ! empty( $codes ) && max( $codes ) > 1 ) {
				$out[] = self::issue( $url, __( 'This page has more than one set of hreflang links, so search engines may ignore them. Another plugin or the theme probably adds its own.', 'companion-for-polylang' ) );
			}

			$lists_itself = false;
			foreach ( $page['alternates'] as $alt ) {
				if ( Scanner::is_absolute( $alt['href'] ) && Scanner::normalize( $alt['href'] ) === $self ) {
					$lists_itself = true;
				}
			}
			if ( ! $lists_itself ) {
				$out[] = self::issue( $url, __( 'This page does not list itself in its hreflang links.', 'companion-for-polylang' ) );
			}

			foreach ( $page['alternates'] as $alt ) {
				$out = array_merge( $out, self::alternate_issues( $scan, $url, $alt ) );
			}
		}
		return $out;
	}

	/**
	 * Issues of one hreflang link on a page.
	 *
	 * @param array  $scan Scan.
	 * @param string $url  Page URL.
	 * @param array  $alt  The link.
	 * @return list<Issue>
	 *
	 * @phpstan-param Scan $scan
	 * @phpstan-param array{code: string, href: string} $alt
	 */
	private static function alternate_issues( array $scan, string $url, array $alt ): array {
		$code      = $alt['code'];
		$href      = $alt['href'];
		$x_default = 'x-default' === strtolower( $code );
		$out       = array();

		if ( ! self::valid_code( $code ) ) {
			$out[] = self::issue(
				$url,
				sprintf(
					/* translators: %s: hreflang code. */
					__( 'The hreflang language code "%s" is not valid. Use a language code such as "fr" or "fr-CA", or "x-default".', 'companion-for-polylang' ),
					$code
				)
			);
		}
		if ( ! Scanner::is_absolute( $href ) ) {
			$out[] = self::issue(
				$url,
				sprintf(
					/* translators: %s: the href of the link. */
					__( 'The hreflang link "%s" is not absolute. Search engines need the full URL, with the scheme and the domain.', 'companion-for-polylang' ),
					$href
				)
			);
			return $out;
		}
		if ( ! self::on_site( $scan, $href ) ) {
			$out[] = self::issue(
				$url,
				sprintf(
					/* translators: %s: URL. */
					__( 'The hreflang link to %s points to another site.', 'companion-for-polylang' ),
					$href
				)
			);
			return $out;
		}

		$target = $scan['pages'][ $href ] ?? null;
		if ( null === $target || Scanner::failed( $target ) ) {
			return $out; // Not fetched (a limit was reached), or already reported as a page that could not be checked.
		}
		if ( $target['code'] >= 300 && $target['code'] < 400 ) {
			if ( ! $x_default ) {
				$out[] = self::issue(
					$url,
					'' !== $target['location']
						? sprintf(
							/* translators: 1: URL, 2: URL it redirects to. */
							__( 'The hreflang link to %1$s redirects to %2$s. Link to the final address.', 'companion-for-polylang' ),
							$href,
							$target['location']
						)
						: sprintf(
							/* translators: %s: URL. */
							__( 'The hreflang link to %s redirects. Link to the final address.', 'companion-for-polylang' ),
							$href
						)
				);
			}
			return $out;
		}
		if ( $target['code'] < 200 || $target['code'] >= 300 ) {
			$out[] = self::issue(
				$url,
				sprintf(
					/* translators: 1: URL, 2: HTTP status code. */
					__( 'The hreflang link to %1$s returns an error (HTTP %2$d).', 'companion-for-polylang' ),
					$href,
					$target['code']
				)
			);
			return $out;
		}
		if ( $target['noindex'] ) {
			$out[] = self::issue(
				$url,
				sprintf(
					/* translators: %s: URL. */
					__( 'The hreflang link to %s goes to a page that asks search engines not to index it.', 'companion-for-polylang' ),
					$href
				)
			);
		}

		$self = Scanner::normalize( $url );
		$them = Scanner::normalize( $href );
		if ( $x_default || ! self::valid_code( $code ) || $them === $self || empty( $target['alternates'] ) ) {
			return $out;
		}
		// The target links back when its own set lists this page and lists the target under the same code.
		$lists_page = false;
		$lists_self = false;
		foreach ( $target['alternates'] as $back ) {
			if ( ! Scanner::is_absolute( $back['href'] ) ) {
				continue;
			}
			$back_href = Scanner::normalize( $back['href'] );
			if ( $back_href === $self ) {
				$lists_page = true;
			}
			if ( $back_href === $them && strtolower( $back['code'] ) === strtolower( $code ) ) {
				$lists_self = true;
			}
		}
		if ( ! $lists_page || ! $lists_self ) {
			$out[] = self::issue(
				$url,
				sprintf(
					/* translators: 1: URL, 2: hreflang code. */
					__( 'This page links to %1$s as its "%2$s" version, but that page does not link back with the same hreflang set.', 'companion-for-polylang' ),
					$href,
					$code
				)
			);
		}
		return $out;
	}

	/**
	 * Issues of `cfpll_canonical`, in sample order.
	 *
	 * @param array $scan Scan.
	 * @return list<Issue>
	 *
	 * @phpstan-param Scan $scan
	 */
	private static function canonical_issues( array $scan ): array {
		$out       = array();
		$languages = $scan['languages'];
		foreach ( $scan['sampled'] as $url => $sampled ) {
			$url  = (string) $url;
			$page = $scan['pages'][ $url ] ?? null;
			if ( null === $page || Scanner::failed( $page ) ) {
				continue; // Not fetched (a limit was reached), or already reported as a page that could not be checked.
			}
			$slug = $sampled['lang'];
			$name = $languages[ $slug ]['name'] ?? $slug;

			if ( $page['code'] >= 300 && $page['code'] < 400 ) {
				$out[] = self::redirect_issue( $scan, $url, $page['location'] );
				continue;
			}
			if ( $page['code'] >= 400 ) {
				$out[] = self::issue(
					$url,
					sprintf(
						/* translators: %d: HTTP status code. */
						__( 'This page returns an error (HTTP %d), so search engines may not index it.', 'companion-for-polylang' ),
						$page['code']
					)
				);
				continue;
			}
			if ( $page['code'] < 200 ) {
				continue;
			}

			if ( '' !== $page['canonical'] ) {
				$canonical = self::resolve( $page['canonical'], $url );
				$target    = Scanner::normalize( $canonical );
				if ( Scanner::normalize( $url ) !== $target ) {
					$other = '';
					foreach ( $sampled['group'] as $other_slug => $other_url ) {
						if ( $other_slug !== $slug && '' !== $other_url && Scanner::normalize( $other_url ) === $target ) {
							$other = (string) $other_slug;
						}
					}
					if ( '' !== $other ) {
						$out[] = self::issue(
							$url,
							sprintf(
								/* translators: 1: language name of the page, 2: language name of the other version, 3: URL. */
								__( 'The canonical of this %1$s page points to the %2$s version (%3$s), so search engines may drop the %1$s page.', 'companion-for-polylang' ),
								$name,
								$languages[ $other ]['name'] ?? $other,
								$canonical
							)
						);
					} else {
						$out[] = self::issue(
							$url,
							sprintf(
								/* translators: %s: URL. */
								__( 'The canonical of this page points to another address (%s), so search engines may drop this page.', 'companion-for-polylang' ),
								$canonical
							)
						);
					}
				}
			}

			if ( '' !== $page['lang'] && isset( $languages[ $slug ] ) ) {
				$expected = self::primary( $languages[ $slug ]['locale'] );
				$declared = self::primary( $page['lang'] );
				if ( '' !== $expected && $declared !== $expected ) {
					$declared_name = $page['lang'];
					foreach ( $languages as $language ) {
						if ( self::primary( $language['locale'] ) === $declared ) {
							$declared_name = $language['name'] . ' (' . $page['lang'] . ')';
						}
					}
					$out[] = self::issue(
						$url,
						sprintf(
							/* translators: 1: language name of the page, 2: the language the page declares. */
							__( 'This page is %1$s but declares %2$s in its lang attribute.', 'companion-for-polylang' ),
							$name,
							$declared_name
						)
					);
				}
			}
		}
		return $out;
	}

	/**
	 * The issue of a sampled page that redirects (HEALTH-18), naming the language the redirect leads to.
	 *
	 * That language is the one of the translation in the page's group whose URL the target is, else the one whose
	 * home URL is the longest prefix of the target. The run does not follow the redirect.
	 *
	 * @param array  $scan     Scan.
	 * @param string $url      Page URL.
	 * @param string $location The `Location` header.
	 * @return Issue
	 *
	 * @phpstan-param Scan $scan
	 */
	private static function redirect_issue( array $scan, string $url, string $location ): array {
		$languages = $scan['languages'];
		$sampled   = $scan['sampled'][ $url ];
		$slug      = $sampled['lang'];
		$target    = trim( $location );

		if ( '' === $target ) {
			return self::issue( $url, __( 'This page redirects to another address, so links and alternate links to it lead to a redirect.', 'companion-for-polylang' ) );
		}

		$target   = \WP_Http::make_absolute_url( $target, $url );
		$other    = '';
		$in_group = false;
		if ( Scanner::is_absolute( $target ) ) {
			$normal = Scanner::normalize( $target );
			foreach ( $sampled['group'] as $other_slug => $other_url ) {
				if ( (string) $other_slug !== $slug && '' !== $other_url && Scanner::normalize( $other_url ) === $normal ) {
					$other    = (string) $other_slug;
					$in_group = true;
				}
			}
			if ( '' === $other ) {
				$length = -1;
				foreach ( $scan['homes'] as $home_slug => $home ) {
					$prefix = Scanner::normalize( $home );
					if ( strlen( $prefix ) > $length && self::has_prefix( $normal, $prefix ) ) {
						$other  = (string) $home_slug;
						$length = strlen( $prefix );
					}
				}
			}
		}

		if ( '' === $other || $other === $slug ) {
			return self::issue(
				$url,
				sprintf(
					/* translators: %s: URL the page redirects to. */
					__( 'This page redirects to another address (%s), so links and alternate links to it lead to a redirect.', 'companion-for-polylang' ),
					$target
				)
			);
		}

		$name       = $languages[ $slug ]['name'] ?? $slug;
		$other_name = $languages[ $other ]['name'] ?? $other;
		return self::issue(
			$url,
			$in_group
				? sprintf(
					/* translators: 1: language name of the page, 2: language name of the other version, 3: URL. */
					__( 'This %1$s page redirects to the %2$s version (%3$s), so search engines may not index the %1$s page.', 'companion-for-polylang' ),
					$name,
					$other_name,
					$target
				)
				: sprintf(
					/* translators: 1: language name of the page, 2: language name of the page it redirects to, 3: URL. */
					__( 'This %1$s page redirects to a page in %2$s (%3$s), so search engines may not index the %1$s page.', 'companion-for-polylang' ),
					$name,
					$other_name,
					$target
				)
		);
	}

	/**
	 * Whether a normalized URL starts with a normalized home URL, at a path boundary.
	 *
	 * @param string $url    Normalized URL.
	 * @param string $prefix Normalized home URL.
	 */
	private static function has_prefix( string $url, string $prefix ): bool {
		if ( '' === $prefix || ! str_starts_with( $url, $prefix ) ) {
			return false;
		}
		$next = substr( $url, strlen( $prefix ), 1 );
		return '' === $next || '/' === $next || '?' === $next;
	}

	/**
	 * The language part of a locale or language tag, lowercase.
	 *
	 * @param string $tag Locale (`fr_FR`) or tag (`fr-FR`).
	 */
	private static function primary( string $tag ): string {
		$parts = preg_split( '/[-_]/', strtolower( trim( $tag ) ) );
		return is_array( $parts ) ? (string) $parts[0] : '';
	}

	/**
	 * A canonical made absolute against the page URL when it starts with `/`.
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
	 * Whether a URL is on the scheme and host of a language home.
	 *
	 * @param array  $scan Scan.
	 * @param string $url  URL.
	 *
	 * @phpstan-param Scan $scan
	 */
	private static function on_site( array $scan, string $url ): bool {
		$origin = Scanner::origin( $url );
		foreach ( $scan['homes'] as $home ) {
			if ( Scanner::origin( $home ) === $origin ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * An issue.
	 *
	 * @param string $url     Page URL.
	 * @param string $message Plain-text sentence.
	 * @return Issue
	 */
	private static function issue( string $url, string $message ): array {
		return array(
			'url'     => $url,
			'message' => $message,
		);
	}
}
