<?php
/**
 * The screen of the STATUS module (docs/specs/status.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Status;

use CompanionForPolylang\Polylang\Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * Prints the summary and the detail view. Read-only: it needs no nonce, and every query arg is validated.
 */
final class StatusPage {

	public const PER_PAGE = 20;

	/**
	 * Report reader.
	 *
	 * @var Report
	 */
	private Report $report;

	/**
	 * Polylang adapter.
	 *
	 * @var Adapter
	 */
	private Adapter $adapter;

	/**
	 * Constructor.
	 *
	 * @param Report  $report  Report reader.
	 * @param Adapter $adapter Polylang adapter.
	 */
	public function __construct( Report $report, Adapter $adapter ) {
		$this->report  = $report;
		$this->adapter = $adapter;
	}

	/**
	 * Prints the page.
	 */
	public function render(): void {
		echo '<div class="wrap cfpll-admin cfpll-status-page"><h1>' . esc_html__( 'Translation status', 'companion-for-polylang' ) . '</h1>';

		$names = $this->language_names();
		if ( count( $names ) < 2 ) {
			echo '<div class="cfpll-empty-state"><p>' . esc_html__( 'Add a second language to see which posts miss a translation.', 'companion-for-polylang' ) . '</p></div></div>';
			return;
		}
		$types = $this->report->types();
		if ( array() === $types ) {
			echo '<div class="cfpll-empty-state"><p>' . esc_html__( 'No post type with translations is available to you.', 'companion-for-polylang' ) . '</p></div></div>';
			return;
		}

		// Read-only view selection: values are compared to known ones, never output as given.
		$type  = $this->arg( 'type' );
		$lang  = $this->arg( 'lang' );
		$paged = isset( $_GET['paged'] ) && is_string( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view.

		$default = pll_default_language();
		$default = is_string( $default ) ? $default : (string) array_key_first( $names );
		$scans   = array();
		$detail  = null !== $type && null !== $lang && isset( $types[ $type ], $names[ $lang ] );
		foreach ( $types as $name => $object ) {
			if ( ! $detail || $name === $type ) { // A detail view reads only its own type.
				$scans[ $name ] = $this->report->scan( $name, array_keys( $names ), $default );
			}
		}

		if ( $detail ) {
			$this->detail( $types[ $type ], $scans[ $type ], $lang, $names[ $lang ], $paged );
		} else {
			$this->summary( $types, $scans, $names );
		}
		echo '</div>';
	}

	/**
	 * A query arg that is a string, or null.
	 *
	 * @param string $key Arg name.
	 */
	private function arg( string $key ): ?string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view.
		return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : null;
	}

	/**
	 * Language names by slug.
	 *
	 * @return array<string, string>
	 */
	private function language_names(): array {
		$out = array();
		foreach ( (array) pll_languages_list( array( 'fields' => '' ) ) as $language ) {
			if ( is_object( $language ) ) {
				$out[ (string) $language->slug ] = (string) $language->name;
			}
		}
		return $out;
	}

	/**
	 * The page URL with some query args.
	 *
	 * @param array<string, string|int> $args Query args.
	 */
	private function url( array $args = array() ): string {
		return add_query_arg( array( 'page' => StatusModule::PAGE_SLUG ) + $args, admin_url( 'admin.php' ) );
	}

	/**
	 * The summary table.
	 *
	 * @param array<string, \WP_Post_Type>                                                            $types Types.
	 * @param array<string, array{groups: int, missing: array<string, int[]>, read: int, total: int}> $scans Scans.
	 * @param array<string, string>                                                                   $names Language names.
	 */
	private function summary( array $types, array $scans, array $names ): void {
		$any = false;
		foreach ( $scans as $scan ) {
			foreach ( $scan['missing'] as $ids ) {
				$any = $any || array() !== $ids;
			}
		}
		if ( ! $any ) {
			echo '<div class="cfpll-empty-state"><p>' . esc_html__( 'Every post has a translation in every language.', 'companion-for-polylang' ) . '</p></div>';
		}
		echo '<div class="cfpll-table-wrap"><table class="widefat striped"><caption>' . esc_html__( 'Translation groups that miss a language, by post type', 'companion-for-polylang' ) . '</caption><thead><tr><th scope="col">' . esc_html__( 'Post type', 'companion-for-polylang' ) . '</th>';
		foreach ( $names as $slug => $name ) {
			echo '<th scope="col">' . esc_html( $name ) . ' (' . esc_html( $slug ) . ')</th>';
		}
		echo '<th scope="col">' . esc_html__( 'Groups', 'companion-for-polylang' ) . '</th></tr></thead><tbody>';
		$totals = array_fill_keys( array_keys( $names ), 0 );
		$groups = 0;
		foreach ( $types as $type => $object ) {
			$scan    = $scans[ $type ];
			$groups += $scan['groups'];
			foreach ( $totals as $slug => $count ) {
				$totals[ $slug ] = $count + count( $scan['missing'][ $slug ] ?? array() );
			}
			echo '<tr><th scope="row">' . esc_html( $object->labels->name );
			if ( $scan['total'] > $scan['read'] ) {
				echo '<br><small>' . esc_html(
					sprintf(
						/* translators: 1: number of posts read, 2: number of posts of the type. */
						__( 'Checked the first %1$d of %2$d posts of this type.', 'companion-for-polylang' ),
						$scan['read'],
						$scan['total']
					)
				) . '</small>';
			}
			echo '</th>';
			foreach ( $names as $slug => $name ) {
				$n = count( $scan['missing'][ $slug ] ?? array() );
				echo '<td>';
				if ( $n > 0 ) {
					echo '<a href="' . esc_url(
						$this->url(
							array(
								'type' => $type,
								'lang' => $slug,
							)
						)
					) . '">' . esc_html(
						sprintf(
							/* translators: 1: number of groups, 2: language name. */
							_n( '%1$d without a %2$s translation', '%1$d without a %2$s translation', $n, 'companion-for-polylang' ),
							$n,
							$name
						)
					) . '</a>';
				} else {
					echo esc_html__( '0 — Complete', 'companion-for-polylang' );
				}
				echo '</td>';
			}
			echo '<td>' . esc_html(
				sprintf(
					/* translators: %d: number of translation groups. */
					_n( '%d group', '%d groups', $scan['groups'], 'companion-for-polylang' ),
					$scan['groups']
				)
			) . '</td></tr>';
		}
		echo '<tr><th scope="row">' . esc_html__( 'Total', 'companion-for-polylang' ) . '</th>';
		foreach ( $totals as $count ) {
			$percent = $groups > 0 ? (int) round( 100 * ( $groups - $count ) / $groups ) : 100;
			echo '<td>' . esc_html(
				sprintf(
					/* translators: 1: number of groups missing the language, 2: complete percentage. */
					__( '%1$d (%2$d%% complete)', 'companion-for-polylang' ),
					$count,
					$percent
				)
			) . '</td>';
		}
		echo '<td>' . esc_html(
			sprintf(
				/* translators: %d: number of translation groups. */
				_n( '%d group', '%d groups', $groups, 'companion-for-polylang' ),
				$groups
			)
		) . '</td></tr>';
		echo '</tbody></table></div>';
	}

	/**
	 * The detail view of one type and language.
	 *
	 * @param \WP_Post_Type                                                            $type  Type.
	 * @param array{groups: int, missing: array<string, int[]>, read: int, total: int} $scan  Scan.
	 * @param string                                                                   $lang  Language slug.
	 * @param string                                                                   $name  Language name.
	 * @param int                                                                      $paged Requested page.
	 */
	private function detail( \WP_Post_Type $type, array $scan, string $lang, string $name, int $paged ): void {
		$ids   = $scan['missing'][ $lang ] ?? array();
		$pages = max( 1, (int) ceil( count( $ids ) / self::PER_PAGE ) );
		$paged = min( $paged, $pages );
		$slice = array_slice( $ids, ( $paged - 1 ) * self::PER_PAGE, self::PER_PAGE );

		echo '<p><a href="' . esc_url( $this->url() ) . '">' . esc_html__( '← Back to the summary', 'companion-for-polylang' ) . '</a></p>';
		echo '<div class="cfpll-table-wrap"><table class="widefat striped"><caption>' . esc_html(
			sprintf(
				/* translators: 1: post type name, 2: language name. */
				__( '%1$s without a %2$s translation', 'companion-for-polylang' ),
				$type->labels->name,
				$name
			)
		) . '</caption><thead><tr>';
		foreach ( array( __( 'Title', 'companion-for-polylang' ), __( 'Language', 'companion-for-polylang' ), __( 'Status', 'companion-for-polylang' ), __( 'Last modified', 'companion-for-polylang' ), __( 'Action', 'companion-for-polylang' ) ) as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $slice as $id ) {
			$this->row( $id, $lang );
		}
		echo '</tbody></table></div>';

		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post(
				(string) paginate_links(
					array(
						'base'    => add_query_arg(
							array(
								'page'  => StatusModule::PAGE_SLUG,
								'type'  => $type->name,
								'lang'  => $lang,
								'paged' => '%#%',
							),
							admin_url( 'admin.php' )
						),
						'format'  => '',
						'total'   => $pages,
						'current' => $paged,
					)
				)
			) . '</div></div>';
		}
	}

	/**
	 * One row of the detail view.
	 *
	 * @param int    $id   Source post.
	 * @param string $lang Missing language.
	 */
	private function row( int $id, string $lang ): void {
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		$can  = current_user_can( 'edit_post', $id );
		$from = pll_get_post_language( $id, 'name' );
		$stat = get_post_status_object( $post->post_status );

		echo '<tr><td>';
		if ( $can ) {
			$title = '' === trim( $post->post_title ) ? __( '(no title)', 'companion-for-polylang' ) : $post->post_title;
			echo '<a href="' . esc_url( (string) get_edit_post_link( $id, 'raw' ) ) . '">' . esc_html( $title ) . '</a>';
		} else {
			echo esc_html__( '(not available)', 'companion-for-polylang' );
		}
		echo '</td><td>' . esc_html( is_string( $from ) ? $from : '' ) . '</td><td>' . esc_html( null === $stat ? $post->post_status : (string) $stat->label ) . '</td><td>';
		echo esc_html( (string) mysql2date( (string) get_option( 'date_format' ), $post->post_modified ) ) . '</td><td>';
		$link = $can ? $this->adapter->new_translation_link( $post, $lang ) : '';
		if ( '' !== $link ) {
			echo '<a href="' . esc_url( $link ) . '">' . esc_html__( 'Add translation', 'companion-for-polylang' ) . '</a>';
		}
		echo '</td></tr>';
	}
}
