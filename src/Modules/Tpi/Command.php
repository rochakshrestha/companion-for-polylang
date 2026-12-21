<?php
/**
 * `wp cfpll tp-import`.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Tpi;

use CompanionForPolylang\Compat\TranslatePress\Adapter as TranslatePress;
use CompanionForPolylang\Options;
use CompanionForPolylang\Polylang\Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * Imports TranslatePress translations into Polylang (docs/specs/tp-import.md).
 */
final class Command {

	/**
	 * Polylang.
	 *
	 * @var Adapter
	 */
	private Adapter $polylang;

	/**
	 * Child processes to run at once for extraction and verification.
	 *
	 * @var int
	 */
	private int $jobs = 1;

	/**
	 * Constructor.
	 *
	 * @param Adapter $polylang Polylang.
	 */
	public function __construct( Adapter $polylang ) {
		$this->polylang = $polylang;
	}

	/**
	 * Shows what an import would do, and every problem that stops it. Writes nothing.
	 *
	 * ## OPTIONS
	 *
	 * [--post_type=<types>]
	 * : Post types, comma-separated. Default: every translated public post type.
	 *
	 * [--ids=<ids>]
	 * : Source post IDs, comma-separated.
	 *
	 * [--status=<statuses>]
	 * : Post statuses. Default: publish,private,future.
	 *
	 * [--[no-]meta]
	 * : With --no-meta, custom fields are not translated.
	 *
	 * @param string[]             $args  Arguments.
	 * @param array<string, mixed> $assoc Options.
	 */
	public function plan( array $args, array $assoc ): void {
		unset( $args );
		$plan = new Plan( $this->polylang, $assoc );

		\WP_CLI::line( __( 'TranslatePress languages:', 'companion-for-polylang' ) );
		foreach ( $plan->tp_slugs as $locale => $slug ) {
			$match = $locale === $plan->default
				? __( 'default language', 'companion-for-polylang' )
				: ( isset( $plan->locales[ $locale ] ) ? 'Polylang ' . $plan->locales[ $locale ] : __( 'no matching Polylang language', 'companion-for-polylang' ) );
			\WP_CLI::line( sprintf( '  %-8s %-6s → %s', $locale, $slug, $match ) );
		}

		\WP_CLI::line( __( 'To translate (per language):', 'companion-for-polylang' ) );
		foreach ( $plan->post_counts() + $plan->term_counts() as $type => $count ) {
			\WP_CLI::line( sprintf( '  %s: %d', $type, $count ) );
		}

		\WP_CLI::line( __( 'Slug translations:', 'companion-for-polylang' ) );
		if ( ! $plan->has_slug_tables ) {
			\WP_CLI::line( '  ' . __( 'none: TranslatePress\'s slug tables do not exist. Every translation keeps its source\'s slug.', 'companion-for-polylang' ) );
		} else {
			foreach ( $plan->slug_counts() as $type => $count ) {
				\WP_CLI::line( sprintf( '  %s: %d', $type, $count ) );
			}
		}

		self::section( __( 'URL changes:', 'companion-for-polylang' ), $plan->url_changes );
		/* translators: heading of a list of "type source-ID (language): missing-ID" lines. */
		$stale = __( 'Translation groups that list a deleted post or term; run creates the translation again: source (language): missing ID', 'companion-for-polylang' );
		self::section( $stale, $plan->stale );

		$chrome = array();
		foreach ( $plan->chrome() as $locale => $rows ) {
			$chrome[] = sprintf(
				/* translators: 1: locale, 2: language slug, 3: number of dictionary strings, 4: number of gettext strings. */
				__( '%1$s (%2$s): %3$d dictionary strings no imported post uses, %4$d translated gettext strings', 'companion-for-polylang' ),
				$locale,
				$plan->locales[ $locale ] ?? '',
				count( $rows['dictionary'] ),
				count( $rows['gettext'] )
			);
		}
		self::section( __( 'Page chrome and theme strings, not imported (menus, template parts, patterns, theme and plugin strings; wp cfpll tp-import export-strings writes them as PHP files):', 'companion-for-polylang' ), $chrome );
		self::section( __( 'Recommended settings:', 'companion-for-polylang' ), $plan->recommendations );
		self::section( __( 'Blocking problems (run stops):', 'companion-for-polylang' ), $plan->problems );
		if ( array() === $plan->problems ) {
			\WP_CLI::success( __( 'No blocking problem.', 'companion-for-polylang' ) );
		}
	}

	/**
	 * Imports the translations.
	 *
	 * ## OPTIONS
	 *
	 * [--post_type=<types>]
	 * : Post types, comma-separated. Default: every translated public post type.
	 *
	 * [--ids=<ids>]
	 * : Source post IDs, comma-separated.
	 *
	 * [--status=<statuses>]
	 * : Post statuses. Default: publish,private,future.
	 *
	 * [--overwrite-edited]
	 * : Also update translations edited since their import.
	 *
	 * [--[no-]meta]
	 * : With --no-meta, custom fields are not translated.
	 *
	 * [--misses=<file>]
	 * : Write every untranslated field to this CSV file.
	 *
	 * [--misses-summary=<file>]
	 * : Write the compact misses summary to this text file.
	 *
	 * [--skip-cache-purge]
	 * : Suspend known cache plugins' per-object purges during the import and purge once at the end.
	 *
	 * [--dry-run]
	 * : Run every step but write nothing.
	 *
	 * @param string[]             $args  Arguments.
	 * @param array<string, mixed> $assoc Options.
	 */
	public function run( array $args, array $assoc ): void {
		unset( $args );
		list( $plan, $body ) = $this->build( $assoc );
		$this->write( $plan, $body, $assoc );
	}

	/**
	 * Writes what `run` would write to a bundle file, to apply on another copy of the site where WP-CLI may
	 * be missing. Writes nothing to the database.
	 *
	 * ## OPTIONS
	 *
	 * --file=<path>
	 * : The bundle file to write (mode 0600).
	 *
	 * [--post_type=<types>]
	 * : Post types, comma-separated. Default: every translated public post type.
	 *
	 * [--ids=<ids>]
	 * : Source post IDs, comma-separated.
	 *
	 * [--status=<statuses>]
	 * : Post statuses. Default: publish,private,future.
	 *
	 * [--[no-]meta]
	 * : With --no-meta, custom fields are not translated.
	 *
	 * [--misses=<file>]
	 * : Also write every untranslated field to this CSV file.
	 *
	 * [--misses-summary=<file>]
	 * : Write the compact misses summary to this text file.
	 *
	 * @param string[]             $args  Arguments.
	 * @param array<string, mixed> $assoc Options.
	 */
	public function export( array $args, array $assoc ): void {
		unset( $args );
		$file = isset( $assoc['file'] ) && is_string( $assoc['file'] ) ? $assoc['file'] : '';
		if ( '' === $file ) {
			\WP_CLI::error( __( 'Give the bundle file with --file=<path>.', 'companion-for-polylang' ) );
		}
		list( $plan, $body ) = $this->build( $assoc );
		$error               = Bundle::write_private( $file, Bundle::encode( $body, $this->polylang, defined( 'CFPLL_VERSION' ) ? (string) CFPLL_VERSION : '' ) );
		if ( null !== $error ) {
			\WP_CLI::error( $error );
		}
		$misses = Bundle::miss_list( $body['misses'] ?? array() );
		$this->misses_file( $assoc, $misses );
		$this->misses_summary( $assoc, $misses );
		\WP_CLI::success(
			sprintf(
				/* translators: 1: number of posts, 2: number of terms, 3: file. */
				__( 'Exported %1$d posts and %2$d terms to %3$s.', 'companion-for-polylang' ),
				count( $plan->posts ),
				count( $plan->terms ),
				$file
			)
		);
	}

	/**
	 * Applies a bundle written by `export`. TranslatePress need not be installed.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : The bundle file.
	 *
	 * [--overwrite-edited]
	 * : Also update translations edited since their import.
	 *
	 * [--misses=<file>]
	 * : Write every untranslated field to this CSV file.
	 *
	 * [--misses-summary=<file>]
	 * : Write the compact misses summary to this text file.
	 *
	 * [--skip-cache-purge]
	 * : Suspend known cache plugins' per-object purges during the import and purge once at the end.
	 *
	 * [--dry-run]
	 * : Check everything and print the summary, but write nothing.
	 *
	 * @param string[]             $args  Arguments.
	 * @param array<string, mixed> $assoc Options.
	 */
	public function apply( array $args, array $assoc ): void {
		$path = (string) ( $args[0] ?? '' );
		$text = '' !== $path && is_readable( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file the command was given.
		if ( false === $text ) {
			/* translators: %s: file. */
			\WP_CLI::error( sprintf( __( 'Cannot read %s.', 'companion-for-polylang' ), $path ) );
		}
		$file = Bundle::read( (string) $text, $this->polylang );
		if ( is_wp_error( $file ) ) {
			/* translators: %s: why the bundle is refused. */
			\WP_CLI::error( sprintf( __( '%s Nothing was written.', 'companion-for-polylang' ), $file->get_error_message() ) );
		}
		$body = (array) $file['body'];
		$plan = new Plan( $this->polylang, $assoc, $body );
		self::stop_on_problems( $plan );
		$this->write( $plan, $body, $assoc );
	}

	/**
	 * Writes the page-chrome and theme strings `plan` counts as PHP files, one per language, each returning an
	 * array of original => translation. Writes nothing to the database; the import never reads these files.
	 *
	 * ## OPTIONS
	 *
	 * --dir=<path>
	 * : The folder for the files. It is created if it can be.
	 *
	 * [--post_type=<types>]
	 * : Post types whose text is not page chrome, comma-separated. Default: every translated public post type.
	 *
	 * [--status=<statuses>]
	 * : Post statuses. Default: publish,private,future.
	 *
	 * @subcommand export-strings
	 *
	 * @param string[]             $args  Arguments.
	 * @param array<string, mixed> $assoc Options.
	 */
	public function export_strings( array $args, array $assoc ): void {
		unset( $args );
		$dir = isset( $assoc['dir'] ) && is_string( $assoc['dir'] ) ? untrailingslashit( $assoc['dir'] ) : '';
		if ( '' === $dir ) {
			\WP_CLI::error( __( 'Give the folder with --dir=<path>.', 'companion-for-polylang' ) );
		}
		if ( ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) || ! wp_is_writable( $dir ) ) {
			/* translators: %s: folder. */
			\WP_CLI::error( sprintf( __( 'The folder %s does not exist and cannot be created, or is not writable. Nothing was written.', 'companion-for-polylang' ), $dir ) );
		}
		$plan = new Plan( $this->polylang, array( 'meta' => false ) + $assoc );
		if ( '' === $plan->default ) {
			self::stop_on_problems( $plan );
		}
		foreach ( $plan->chrome() as $locale => $rows ) {
			$strings = array();
			foreach ( array_merge( $rows['dictionary'], $rows['gettext'] ) as $original => $translated ) {
				if ( self::chrome_string_exportable( (string) $original, (string) $translated ) ) {
					$strings[ (string) $original ] = (string) $translated;
				}
			}
			$php   = "<?php\n// Page chrome and theme strings exported from TranslatePress by `wp cfpll tp-import export-strings`: original => translation.\nreturn " . var_export( array_map( 'strval', $strings ), true ) . ";\n"; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Writes the strings as PHP literals, so including the file runs no code from them (TPI-39).
			$error = Bundle::write_private( $dir . '/' . sanitize_file_name( $locale ) . '.php', $php );
			if ( null !== $error ) {
				\WP_CLI::error( $error );
			}
			/* translators: 1: number of strings, 2: locale. */
			\WP_CLI::line( sprintf( __( '%1$d strings for %2$s.', 'companion-for-polylang' ), count( $strings ), $locale ) );
		}
		\WP_CLI::success( __( 'Strings exported.', 'companion-for-polylang' ) );
	}

	/**
	 * Whether a dictionary row is a short chrome string, not a post content paragraph, markdown
	 * document or HTML block: at most 300 characters, no line break and no markdown fence/heading.
	 *
	 * @param string $original   Original.
	 * @param string $translated Translation.
	 */
	private static function chrome_string_exportable( string $original, string $translated ): bool {
		if ( '' === trim( $original ) || '' === trim( $translated ) ) {
			return false;
		}
		foreach ( array( get_option( 'blogname' ), get_option( 'blogdescription' ) ) as $identity ) {
			if ( is_string( $identity ) && '' !== trim( $identity ) && trim( wp_strip_all_tags( $identity ) ) === trim( wp_strip_all_tags( $original ) ) ) {
				return false;
			}
		}
		if ( mb_strlen( $original ) > 300 || mb_strlen( $translated ) > 300 ) {
			return false;
		}
		if ( preg_match( '/[\r\n\t]/', $original ) || preg_match( '/[\r\n]/', $translated ) ) {
			return false;
		}
		return 1 !== preg_match( '/^(#{1,6}\s|```)|```|\]\([^)]*\)|<pre\b|<code\b|<!--|<[a-z!\/]/imu', $original );
	}

	/**
	 * The plan and the bundle body of `run` and `export`. Stops on a blocking problem.
	 *
	 * @param array<string, mixed> $assoc Options.
	 * @return array{0: Plan, 1: array<string, mixed>}
	 */
	private function build( array $assoc ): array {
		$this->jobs = self::job_count( $assoc );
		$plan       = new Plan( $this->polylang, $assoc );
		self::stop_on_problems( $plan );
		$no_meta   = array_key_exists( 'meta', $assoc ) && false === $assoc['meta'];
		$seo       = self::seo_plugin();
		$extracted = Extractor::run( $plan, $this->jobs, $seo, $no_meta );
		if ( null === $extracted ) {
			\WP_CLI::error( __( 'The TranslatePress context failed: nothing was written.', 'companion-for-polylang' ) );
		}
		return array( $plan, Bundle::body( $plan, $extracted, $no_meta, $seo ) );
	}

	/**
	 * Prints a plan's blocking problems and stops, if it has any.
	 *
	 * @param Plan $plan Plan.
	 */
	private static function stop_on_problems( Plan $plan ): void {
		if ( array() === $plan->problems ) {
			return;
		}
		foreach ( $plan->problems as $problem ) {
			\WP_CLI::warning( $problem );
		}
		\WP_CLI::error( __( 'Nothing was written.', 'companion-for-polylang' ) );
	}

	/**
	 * Writes a bundle body, records the run and prints the summary (`run` and `apply`).
	 *
	 * @param Plan                 $plan  Plan.
	 * @param array<string, mixed> $body  Bundle body.
	 * @param array<string, mixed> $assoc Options.
	 */
	private function write( Plan $plan, array $body, array $assoc ): void {
		$dry    = ! empty( $assoc['dry-run'] );
		$run    = Writer::next_run();
		$time   = time();
		$writer = new Writer(
			$plan,
			$body,
			array(
				'dry-run'          => $dry,
				'overwrite-edited' => ! empty( $assoc['overwrite-edited'] ),
				'skip-cache-purge' => ! empty( $assoc['skip-cache-purge'] ),
			),
			$run
		);
		$writer->write();
		$report = $writer->report;
		if ( ! $dry ) {
			Writer::record_run( $run, $time, $report, array_map( static fn( $value ) => is_scalar( $value ) ? $value : '', $assoc ) );
		}
		$this->misses_file( $assoc, $writer->missed );
		$this->misses_summary( $assoc, $writer->missed );

		\WP_CLI\Utils\format_items(
			'table',
			array(
				array(
					'run'           => $dry ? '-' : (string) $run,
					'languages'     => implode( ',', $plan->locales ),
					'posts created' => $report['created'],
					'posts updated' => $report['updated'],
					'terms created' => $report['terms_created'],
					'terms updated' => $report['terms_updated'],
					'with misses'   => count( $report['misses'] ),
					'skipped'       => count( $report['skipped'] ),
				),
			),
			array( 'run', 'languages', 'posts created', 'posts updated', 'terms created', 'terms updated', 'with misses', 'skipped' )
		);
		self::section( __( 'Untranslated fields (misses), kept in the source language: type ID (language): count (fields)', 'companion-for-polylang' ), $report['misses'] );
		self::section( __( 'Skipped, changed on this site after the export:', 'companion-for-polylang' ), $report['skipped'] );
		self::section( __( 'Skipped, edited since the import (use --overwrite-edited): source (language): translation', 'companion-for-polylang' ), $report['edited'] );
		self::section( __( 'Skipped, translated before the import: source (language): translation', 'companion-for-polylang' ), $report['existing'] );
		self::section( __( 'Errors:', 'companion-for-polylang' ), $report['errors'] );
		if ( ! $dry && ! empty( $assoc['skip-cache-purge'] ) ) {
			\WP_CLI::line(
				$writer->cache_purged
					? __( 'Cache purged once after the import.', 'companion-for-polylang' )
					: __( 'Cache purge was skipped because the import reported errors; clear the cache manually.', 'companion-for-polylang' )
			);
		}
		if ( array() !== $report['errors'] ) {
			\WP_CLI::halt( 1 );
		}
		\WP_CLI::success( $dry ? __( 'Dry run: nothing was written.', 'companion-for-polylang' ) : __( 'Import done.', 'companion-for-polylang' ) );
	}

	/**
	 * Writes the misses to the file given with --misses (TPI-35).
	 *
	 * @param array<string, mixed>                                               $assoc  Options.
	 * @param list<array{source: int, lang: string, path: string, text: string}> $misses Misses.
	 */
	private function misses_file( array $assoc, array $misses ): void {
		$file = isset( $assoc['misses'] ) && is_string( $assoc['misses'] ) ? $assoc['misses'] : '';
		if ( '' === $file ) {
			return;
		}
		$error = Bundle::write_private( $file, Bundle::misses_csv( $misses ) );
		if ( null !== $error ) {
			\WP_CLI::warning( $error );
		}
	}

	/**
	 * Prints the compact misses summary and writes it to `--misses-summary` when given (TPI-35).
	 *
	 * @param array<string, mixed>                                                                    $assoc  Options.
	 * @param list<array{source?: int, lang?: string, path?: string, text?: string, reason?: string}> $misses Misses.
	 */
	private function misses_summary( array $assoc, array $misses ): void {
		$lines = Bundle::misses_summary( $misses );
		if ( array() === $lines ) {
			return;
		}
		self::section( __( 'Misses summary:', 'companion-for-polylang' ), $lines );
		$file = isset( $assoc['misses-summary'] ) && is_string( $assoc['misses-summary'] ) ? $assoc['misses-summary'] : '';
		if ( '' === $file ) {
			return;
		}
		$error = Bundle::write_private( $file, implode( "\n", $lines ) . "\n" );
		if ( null !== $error ) {
			\WP_CLI::warning( $error );
		}
	}

	/**
	 * Deletes every post and term an import created. TranslatePress's data and translations that existed
	 * before are left as they are.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : List what would be deleted.
	 *
	 * @param string[]             $args  Arguments.
	 * @param array<string, mixed> $assoc Options.
	 */
	public function undo( array $args, array $assoc ): void {
		unset( $args );
		if ( TranslatePress::loaded() ) {
			\WP_CLI::error( __( 'TranslatePress is active next to Polylang in this request. Deactivate TranslatePress first. Nothing was deleted.', 'companion-for-polylang' ) );
		}
		$dry    = ! empty( $assoc['dry-run'] );
		$counts = Undo::run( $this->polylang, $dry );

		/* translators: 1: number of posts, 2: number of terms. */
		$would = __( 'Dry run: %1$d posts and %2$d terms would be deleted.', 'companion-for-polylang' );
		/* translators: 1: number of posts, 2: number of terms. */
		$done = __( 'Deleted %1$d posts and %2$d terms.', 'companion-for-polylang' );
		\WP_CLI::success( sprintf( $dry ? $would : $done, $counts['posts'], $counts['terms'] ) );
	}

	/**
	 * Prints a read-only production cutover readiness summary: blocking plan problems, the last import
	 * run, baseline file validity, known non-goals and the manual browser/rollback gates to confirm.
	 * Writes nothing (issue #261).
	 *
	 * ## OPTIONS
	 *
	 * [--baseline=<file>]
	 * : Baseline written by `snapshot`, checked for readability and format.
	 *
	 * [--post_type=<types>]
	 * : Post types used for the read-only plan check, comma-separated.
	 *
	 * [--ids=<ids>]
	 * : Source post IDs used for the read-only plan check, comma-separated.
	 *
	 * [--status=<statuses>]
	 * : Post statuses used for the read-only plan check.
	 *
	 * @param string[]             $args  Arguments.
	 * @param array<string, mixed> $assoc Options.
	 */
	public function readiness( array $args, array $assoc ): void {
		unset( $args );
		$blocking = false;
		$lines    = array();

		if ( TranslatePress::loaded() ) {
			$lines[]  = __( 'FAIL: TranslatePress is active next to Polylang in this request; deactivate it before the cutover.', 'companion-for-polylang' );
			$blocking = true;
		} elseif ( null !== TranslatePress::settings() ) {
			$plan     = new Plan( $this->polylang, $assoc );
			$problems = $plan->problems;
			if ( array() !== $problems ) {
				$blocking = true;
				$lines[]  = sprintf(
					/* translators: %d: number of blocking plan problems. */
					__( 'FAIL: %d blocking plan problem(s):', 'companion-for-polylang' ),
					count( $problems )
				);
				foreach ( $problems as $problem ) {
					$lines[] = '  - ' . $problem;
				}
			} else {
				/* translators: 1: post count in scope, 2: term count in scope. */
				$lines[] = sprintf( __( 'PASS: plan finds no blocking problem (%1$d post(s), %2$d term(s) in scope).', 'companion-for-polylang' ), count( $plan->posts ), count( $plan->terms ) );
			}
			$lines[] = sprintf(
				/* translators: 1: URL change count, 2: stale group member count. */
				__( 'CHECK: plan lists %1$d URL change(s) and %2$d stale translation group member(s); review `wp cfpll tp-import plan`.', 'companion-for-polylang' ),
				count( $plan->url_changes ),
				count( $plan->stale )
			);
		} else {
			$lines[] = __( 'INFO: no TranslatePress settings on this site (expected on production after cutover).', 'companion-for-polylang' );
		}

		$runs = get_option( Writer::RUNS_OPTION, array() );
		$runs = is_array( $runs ) ? $runs : array();
		if ( array() === $runs ) {
			$lines[] = __( 'CHECK: no import run is recorded yet; run the import on a copy and rehearse `wp cfpll tp-import undo`.', 'companion-for-polylang' );
		} else {
			$last    = $runs[ max( array_map( 'intval', array_keys( $runs ) ) ) ];
			$counts  = is_array( $last['counts'] ?? null ) ? $last['counts'] : array();
			$lines[] = sprintf(
				/* translators: 1: run ID, 2: UTC date/time, 3: posts created, 4: posts updated, 5: terms created, 6: terms updated. */
				__( 'PASS: last import run is %1$d at %2$s UTC (%3$d posts created, %4$d updated; %5$d terms created, %6$d updated).', 'companion-for-polylang' ),
				(int) ( $last['id'] ?? 0 ),
				gmdate( 'Y-m-d H:i:s', (int) ( $last['time'] ?? 0 ) ),
				(int) ( $counts['created'] ?? 0 ),
				(int) ( $counts['updated'] ?? 0 ),
				(int) ( $counts['terms_created'] ?? 0 ),
				(int) ( $counts['terms_updated'] ?? 0 )
			);
		}

		$baseline_file = isset( $assoc['baseline'] ) && is_string( $assoc['baseline'] ) ? $assoc['baseline'] : '';
		if ( '' === $baseline_file ) {
			$lines[] = __( 'CHECK: no --baseline file given. Take a fresh production snapshot right before cutover with `wp cfpll tp-import snapshot --file=baseline.json --base=https://production.example --taxonomies`.', 'companion-for-polylang' );
		} else {
			$baseline = self::read_baseline( $baseline_file );
			if ( null === $baseline ) {
				$blocking = true;
				$lines[]  = sprintf(
					/* translators: %s: baseline file path. */
					__( 'FAIL: baseline %s is missing, unreadable or not a version 1 baseline.', 'companion-for-polylang' ),
					$baseline_file
				);
			} else {
				$lines[] = sprintf(
					/* translators: 1: baseline file path, 2: baseline URL count, 3: baseline home URL or "unknown". */
					__( 'PASS: baseline %1$s has %2$d URL(s), home %3$s. Run `wp cfpll tp-import verify --baseline=%1$s --content-only --compare-text` and confirm Content differences is empty.', 'companion-for-polylang' ),
					$baseline_file,
					count( $baseline['pages'] ),
					'' === $baseline['home'] ? __( 'unknown', 'companion-for-polylang' ) : $baseline['home']
				);
			}
		}

		$chrome_status = ChromeSetup::status();
		if ( $chrome_status['configured'] ) {
			$lines[] = __( 'PASS: page chrome is configured for every language.', 'companion-for-polylang' );
		} else {
			$lines[] = 'WARN: ' . ChromeSetup::warning();
		}

		$manual  = array(
			__( 'Term-archive spot checks for translated category/tag titles, H1 labels and empty-term hreflang.', 'companion-for-polylang' ),
			__( 'Configure the Chrome module and language switcher before cutover: export and import chrome strings for every non-default language, add the `cfpll/language-switcher` block or `[cfpll_language_switcher]` shortcode to the header, and re-run verify --compare-text until no page-chrome-only differences remain.', 'companion-for-polylang' ),
			__( 'Browser checks in every language: header/footer/menu page chrome, the language switcher, and form submission/validation (for example Fluent Forms).', 'companion-for-polylang' ),
			__( 'Cache and noindex checks: a clean production cache, no staging noindex left on, and one final purge after the import.', 'companion-for-polylang' ),
			__( 'Backup and restore rehearsal plus `wp cfpll tp-import undo` on a copy before touching production.', 'companion-for-polylang' ),
			__( 'Chosen production database cutover method confirmed with the hosting/operations owner.', 'companion-for-polylang' ),
			__( 'Known expected non-goals documented: page chrome strings imported with the Chrome module, language-pack archive label wording, URL changes listed by `plan`.', 'companion-for-polylang' ),
			__( 'Open TranslatePress migration issues reviewed: https://github.com/rochakshrestha/companion-for-polylang/issues?q=is%3Aissue+is%3Aopen+TPI', 'companion-for-polylang' ),
		);
		$lines[] = __( 'Manual cutover checklist (confirm each item):', 'companion-for-polylang' );
		foreach ( $manual as $item ) {
			$lines[] = '  [ ] ' . $item;
		}

		\WP_CLI::line( __( 'TranslatePress migration readiness (read-only):', 'companion-for-polylang' ) );
		foreach ( $lines as $line ) {
			\WP_CLI::line( $line );
		}
		if ( $blocking ) {
			\WP_CLI::halt( 1 );
		}
		\WP_CLI::success( __( 'Read-only readiness check complete. Confirm the manual cutover checklist before switching production.', 'companion-for-polylang' ) );
	}

	/**
	 * Renders each translated URL as TranslatePress and as Polylang serve it, and prints every difference.
	 *
	 * ## OPTIONS
	 *
	 * [--post_type=<types>]
	 * : Post types, comma-separated.
	 *
	 * [--ids=<ids>]
	 * : Source post IDs, comma-separated.
	 *
	 * [--status=<statuses>]
	 * : Post statuses. Default: publish,private,future.
	 *
	 * [--strict]
	 * : Also count differences in typography only (quotes, dashes, ellipses, spaces).
	 *
	 * [--baseline=<file>]
	 * : Compare the Polylang site with a baseline file written by `snapshot`, without the TranslatePress context.
	 *
	 * [--content-only]
	 * : With --baseline, only content differences fail the command.
	 *
	 * [--verbose]
	 * : With --baseline, list every staging canonical and robots difference instead of a summary.
	 *
	 * [--jobs=<n|auto>]
	 * : Child processes to run at once while rendering URLs. `auto` uses detected CPUs, capped at 4. Default: auto.
	 *
	 * [--cache-renders[=<dir>]]
	 * : Reuse rendered pages from a persistent cache across verify runs (normal and baseline share it).
	 *
	 * [--cache-ttl=<seconds>]
	 * : Maximum age of cached renders. Default: 900.
	 *
	 * [--http-render]
	 * : With --baseline, fetch Polylang pages over HTTP in parallel instead of WP-CLI renders.
	 *
	 * [--http-jobs=<n>]
	 * : Most concurrent HTTP requests with --http-render. Default: 8.
	 *
	 * [--[no-]workers]
	 * : With --jobs above 1, use persistent forked Polylang render workers (default: on; --no-workers uses one child process per URL; requires the pcntl extension, otherwise the bounded child pool is used).
	 *
	 * [--compare-text]
	 * : Also compare the full visible body text (header, footer, menus and content), not only head fields.
	 *
	 * @param string[]             $args  Arguments.
	 * @param array<string, mixed> $assoc Options.
	 */
	public function verify( array $args, array $assoc ): void {
		unset( $args );
		$this->jobs = self::job_count( $assoc );
		$cache      = RenderCache::from_options( $assoc );
		if ( null !== $cache && ! $cache->ready() ) {
			\WP_CLI::error( __( 'The render cache directory is not writable.', 'companion-for-polylang' ) );
		}
		$http = ! empty( $assoc['http-render'] );
		if ( $http && ( ! isset( $assoc['baseline'] ) || ! is_string( $assoc['baseline'] ) || '' === $assoc['baseline'] ) ) {
			\WP_CLI::error( __( '--http-render works only with --baseline.', 'companion-for-polylang' ) );
		}
		if ( $http && ! HttpFetcher::available() ) {
			\WP_CLI::error( __( '--http-render requires the PHP curl extension.', 'companion-for-polylang' ) );
		}
		$http_jobs    = isset( $assoc['http-jobs'] ) && is_numeric( $assoc['http-jobs'] ) ? max( 1, min( 32, (int) $assoc['http-jobs'] ) ) : 8;
		$workers      = ! array_key_exists( 'workers', $assoc ) || ! empty( $assoc['workers'] );
		$compare_text = ! empty( $assoc['compare-text'] );
		$plan         = new Plan( $this->polylang, $assoc + array( 'meta' => false ) );
		if ( $compare_text ) {
			$chrome_warning = ChromeSetup::warning();
			if ( '' !== $chrome_warning ) {
				\WP_CLI::line( 'WARN: ' . $chrome_warning );
			}
		}
		if ( isset( $assoc['baseline'] ) && is_string( $assoc['baseline'] ) && '' !== $assoc['baseline'] ) {
			$this->verify_baseline( $plan, $assoc['baseline'], ! empty( $assoc['content-only'] ), ! empty( $assoc['verbose'] ), $compare_text, $cache, $http, $http_jobs, $workers );
			return;
		}
		if ( TranslatePress::loaded() ) {
			\WP_CLI::error( __( 'TranslatePress is active next to Polylang in this request. Deactivate TranslatePress first.', 'companion-for-polylang' ) );
		}
		$verifier = new Verifier( $plan, $this->jobs, $compare_text, $cache, false, 8, $workers );
		$lines    = $verifier->run();
		self::print_cache_stats( $cache );
		$strict = ! empty( $assoc['strict'] );
		self::section(
			$strict
				? __( 'Differences in typography only (counted with --strict):', 'companion-for-polylang' )
				: __( 'Differences in typography only (not counted; --strict counts them):', 'companion-for-polylang' ),
			$verifier->notes
		);
		self::section( __( 'Expected term-archive differences (not counted):', 'companion-for-polylang' ), $verifier->expected );
		self::section( __( 'Visible text summary:', 'companion-for-polylang' ), $verifier->text_summary );
		self::section( __( 'Differences:', 'companion-for-polylang' ), $lines );
		$count = count( $lines ) + ( $strict ? count( $verifier->notes ) : 0 );
		if ( $count > 0 ) {
			\WP_CLI::error(
				sprintf(
					/* translators: %d: number of differences. */
					_n( '%d difference.', '%d differences.', $count, 'companion-for-polylang' ),
					$count
				)
			);
		}
		\WP_CLI::success(
			sprintf(
				/* translators: %d: number of URLs. */
				__( '%d translated URLs render the same.', 'companion-for-polylang' ),
				$verifier->checked
			)
		);
	}

	/**
	 * Compares the Polylang site with a baseline written by `snapshot` (TPI-54 to TPI-56): three
	 * sections, Content differences, Expected non-goals and Planned URL changes.
	 *
	 * @param Plan             $plan         Plan.
	 * @param string           $file         Baseline file.
	 * @param bool             $content_only Whether only content differences fail.
	 * @param bool             $verbose      List every staging noise line.
	 * @param bool             $compare_text Compare full visible page text with the baseline.
	 * @param RenderCache|null $cache        Optional render cache.
	 * @param bool             $http         Fetch Polylang pages over HTTP in parallel.
	 * @param int              $http_jobs    Most concurrent HTTP requests.
	 * @param bool             $workers      Use persistent forked Polylang workers.
	 */
	private function verify_baseline( Plan $plan, string $file, bool $content_only, bool $verbose = false, bool $compare_text = false, ?RenderCache $cache = null, bool $http = false, int $http_jobs = 8, bool $workers = false ): void {
		$baseline = self::read_baseline( $file );
		if ( null === $baseline ) {
			/* translators: %s: file. */
			\WP_CLI::error( sprintf( __( 'The baseline %s is missing, unreadable or not a version 1 baseline.', 'companion-for-polylang' ), $file ) );
		}
		if ( '' !== $baseline['home'] ) {
			/* translators: %s: baseline home URL. */
			\WP_CLI::line( sprintf( __( 'Baseline home: %s', 'companion-for-polylang' ), $baseline['home'] ) );
		}
		/* translators: %s: current site home URL. */
		\WP_CLI::line( sprintf( __( 'Current home: %s', 'companion-for-polylang' ), untrailingslashit( home_url() ) ) );
		$result = ( new Verifier( $plan, $this->jobs, $compare_text, $cache, $http, $http_jobs, $workers ) )->against( $baseline, $verbose );
		self::print_cache_stats( $cache );
		foreach ( array(
			__( 'Content differences', 'companion-for-polylang' )                     => $result['content'],
			__( 'Expected term-archive differences (not counted)', 'companion-for-polylang' ) => $result['expected'],
			__( 'Expected non-goals', 'companion-for-polylang' )                      => $result['non_goals'],
			__( 'Planned URL changes', 'companion-for-polylang' )                    => $result['planned'],
		) as $title => $lines ) {
			\WP_CLI::line( sprintf( '%s (%d):', $title, count( $lines ) ) );
			foreach ( $lines as $line ) {
				\WP_CLI::line( '  ' . $line );
			}
		}
		if ( array() !== $result['text_summary'] ) {
			\WP_CLI::line( __( 'Visible text summary:', 'companion-for-polylang' ) );
			foreach ( $result['text_summary'] as $line ) {
				\WP_CLI::line( '  ' . $line );
			}
		}
		$count = count( $result['content'] ) + ( $content_only ? 0 : count( $result['non_goals'] ) );
		if ( $count > 0 ) {
			\WP_CLI::error(
				sprintf(
					/* translators: %d: number of differences. */
					_n( '%d difference.', '%d differences.', $count, 'companion-for-polylang' ),
					$count
				)
			);
		}
		\WP_CLI::success(
			sprintf(
				/* translators: %d: number of URLs. */
				__( '%d baseline URLs matched.', 'companion-for-polylang' ),
				$result['matched']
			)
		);
	}

	/**
	 * A baseline file, validated (TPI-56): format 1, a pages array of arrays whose fields are scalars
	 * (hreflang an array of scalars).
	 *
	 * @param string $file File.
	 * @return array{home: string, pages: array<int, array<string, mixed>>}|null Null when invalid.
	 */
	private static function read_baseline( string $file ): ?array {
		if ( ! is_readable( $file ) ) {
			return null;
		}
		$json = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a local file.
		$data = is_string( $json ) ? json_decode( $json, true ) : null;
		if ( ! is_array( $data ) || 1 !== (int) ( $data['format'] ?? 0 ) || ! isset( $data['pages'] ) || ! is_array( $data['pages'] ) ) {
			return null;
		}
		$pages = array();
		foreach ( $data['pages'] as $page ) {
			if ( ! is_array( $page ) ) {
				return null;
			}
			foreach ( $page as $key => $value ) {
				if ( 'hreflang' === $key ) {
					if ( ! is_array( $value ) ) {
						return null;
					}
					foreach ( $value as $href ) {
						if ( ! is_scalar( $href ) ) {
							return null;
						}
					}
				} elseif ( ! is_scalar( $value ) ) {
					return null;
				}
			}
			$pages[] = $page;
		}
		return array(
			'home'  => (string) ( $data['home'] ?? '' ),
			'pages' => $pages,
		);
	}

	/**
	 * Fetches the site's public pages and writes their head fields to a baseline file (TPI-53).
	 *
	 * ## OPTIONS
	 *
	 * --file=<path>
	 * : Baseline file to write (mode 0600).
	 *
	 * [--urls=<sitemap|file>]
	 * : `sitemap` (default) or a text file with one URL per line, blank lines and # comments ignored.
	 *
	 * [--sitemap=<url>]
	 * : Sitemap index to read. Default: the site's /wp-sitemap.xml.
	 *
	 * [--base=<url>]
	 * : Only http(s) URLs on this URL's host are fetched. Default: home_url().
	 *
	 * [--limit=<n>]
	 * : Most URLs to fetch. Default: 2000.
	 *
	 * [--taxonomies]
	 * : Also include translated category, tag and other public taxonomy archive URLs.
	 *
	 * [--http-jobs=<n>]
	 * : Most concurrent HTTP requests when fetching snapshot URLs. Default: 8. Use 1 for sequential WordPress HTTP API fetching (also used when curl is unavailable).
	 *
	 * @param string[]             $args  Arguments.
	 * @param array<string, mixed> $assoc Options.
	 */
	public function snapshot( array $args, array $assoc ): void {
		unset( $args );
		$file = isset( $assoc['file'] ) && is_string( $assoc['file'] ) ? $assoc['file'] : '';
		if ( '' === $file ) {
			\WP_CLI::error( __( 'Give the baseline file with --file=<path>.', 'companion-for-polylang' ) );
		}
		$base          = isset( $assoc['base'] ) && is_string( $assoc['base'] ) ? $assoc['base'] : home_url();
		$limit         = isset( $assoc['limit'] ) && is_numeric( $assoc['limit'] ) ? max( 1, (int) $assoc['limit'] ) : 2000;
		$http_jobs     = isset( $assoc['http-jobs'] ) && is_numeric( $assoc['http-jobs'] ) ? max( 1, min( 32, (int) $assoc['http-jobs'] ) ) : 8;
		$host          = (string) wp_parse_url( $base, PHP_URL_HOST );
		$taxonomy_urls = ! empty( $assoc['taxonomies'] ) ? $this->taxonomy_urls( $base ) : array();
		$taxonomy_set  = array();
		foreach ( $taxonomy_urls as $taxonomy_url ) {
			$taxonomy_set[ self::snapshot_url_key( $taxonomy_url ) ] = true;
		}

		$kept = array();
		$seen = array();
		$skip = array();
		$over = array();
		foreach ( array_merge( $taxonomy_urls, $this->snapshot_urls( $assoc ) ) as $url ) {
			if ( ! self::snapshot_url_allowed( $url, $host ) ) {
				$skip[] = $url;
				continue;
			}
			$key = self::snapshot_url_key( $url );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			if ( count( $kept ) >= $limit ) {
				$over[] = $url;
				continue;
			}
			$kept[] = $url;
		}

		$pages  = array();
		$cursor = 0;
		$total  = count( $kept );
		while ( $cursor < $total ) {
			$batch   = array_slice( $kept, $cursor );
			$fetched = $this->snapshot_fetch_batch( $batch, $base, $http_jobs, 20 );
			foreach ( $batch as $url ) {
				$result = $fetched[ $url ] ?? null;
				if ( $result instanceof \WP_Error ) {
					\WP_CLI::error( $result->get_error_message() );
				}
				if ( ! is_array( $result ) ) {
					/* translators: %s: URL. */
					\WP_CLI::error( sprintf( __( 'The request to %s failed.', 'companion-for-polylang' ), $url ) );
				}
				$body     = (string) ( $result['html'] ?? '' );
				$head     = Renderer::head( $body );
				$robots   = $head['robots'];
				$x_robots = (string) ( $result['x_robots_tag'] ?? '' );
				if ( '' !== $x_robots ) {
					$robots = '' === $robots ? $x_robots : $robots . ', ' . $x_robots;
				}
				$regions = Renderer::visible_regions( $body );
				$pages[] = array(
					'url'              => $url,
					'status'           => (int) ( $result['status'] ?? 0 ),
					'location'         => (string) ( $result['location'] ?? '' ),
					'lang'             => $head['lang'],
					'title'            => $head['title'],
					'description'      => $head['description'],
					'h1'               => $head['h1'],
					'canonical'        => $head['canonical'],
					'robots'           => $robots,
					'hreflang'         => (object) $head['hreflang'],
					'text_hash'        => hash( 'sha256', Renderer::visible_text( $body ) ),
					'text_main_hash'   => hash( 'sha256', $regions['main'] ),
					'text_chrome_hash' => hash( 'sha256', $regions['chrome'] ),
				);
				if ( ! empty( $assoc['taxonomies'] ) ) {
					foreach ( $head['hreflang'] as $href ) {
						$href = trim( (string) $href );
						if ( '' === $href ) {
							continue;
						}
						$key = self::snapshot_url_key( $href );
						if ( ! self::snapshot_url_allowed( $href, $host ) ) {
							if ( ! isset( $seen[ $key ] ) ) {
								$seen[ $key ] = true;
								$skip[]       = $href;
							}
							continue;
						}
						if ( isset( $seen[ $key ] ) ) {
							continue;
						}
						$seen[ $key ] = true;
						if ( count( $kept ) >= $limit ) {
							$over[] = $href;
							continue;
						}
						$kept[] = $href;
					}
				}
			}
			$cursor += count( $batch );
			$total   = count( $kept );
		}
		$taxonomy_count = count( array_filter( $kept, static fn( string $url ): bool => isset( $taxonomy_set[ self::snapshot_url_key( $url ) ] ) ) );
		$other_count    = count( $kept ) - $taxonomy_count;

		$error = Bundle::write_private(
			$file,
			(string) wp_json_encode(
				array(
					'format' => 1,
					'time'   => gmdate( 'Y-m-d\TH:i:s\Z' ),
					'home'   => untrailingslashit( $base ),
					'pages'  => $pages,
				),
				JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
			) . "\n"
		);
		if ( null !== $error ) {
			\WP_CLI::error( $error );
		}
		foreach ( $skip as $url ) {
			/* translators: 1: host, 2: URL. */
			\WP_CLI::line( sprintf( __( 'Skipped, not http(s) on %1$s: %2$s', 'companion-for-polylang' ), $host, $url ) );
		}
		if ( array() !== $over ) {
			/* translators: 1: number of URLs, 2: limit. */
			\WP_CLI::line( sprintf( __( '%1$d URLs over the limit (%2$d) were not fetched.', 'companion-for-polylang' ), count( $over ), $limit ) );
			foreach ( $over as $url ) {
				/* translators: %s: URL. */
				\WP_CLI::line( sprintf( __( 'Not fetched (over limit): %s', 'companion-for-polylang' ), $url ) );
			}
		}
		if ( ! empty( $assoc['taxonomies'] ) ) {
			\WP_CLI::line(
				sprintf(
					/* translators: 1: taxonomy archive URL count, 2: other URL count. */
					__( 'URLs by type: taxonomy archives: %1$d, other: %2$d.', 'companion-for-polylang' ),
					$taxonomy_count,
					$other_count
				)
			);
		}
		\WP_CLI::success(
			sprintf(
				/* translators: 1: number of URLs, 2: file. */
				__( 'Wrote %1$d URLs to %2$s.', 'companion-for-polylang' ),
				count( $pages ),
				$file
			)
		);
	}

	/**
	 * Whether a snapshot URL is http(s) on the base host (TPI-56).
	 *
	 * @param string $url  URL.
	 * @param string $host Base host.
	 */
	private static function snapshot_url_allowed( string $url, string $host ): bool {
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		return in_array( $scheme, array( 'http', 'https' ), true ) && wp_parse_url( $url, PHP_URL_HOST ) === $host;
	}

	/**
	 * Fetches one snapshot batch. Uses `curl_multi` concurrency unless disabled by `--http-jobs=1` or
	 * curl is unavailable, in which case it falls back to the WordPress HTTP API sequentially. A URL
	 * that fails during the concurrent batch is retried sequentially once after the batch.
	 *
	 * @param string[] $urls      URLs.
	 * @param string   $base      Base URL/origin.
	 * @param int      $http_jobs Most concurrent requests.
	 * @param int      $timeout   Per-request timeout in seconds.
	 * @return array<string, array{status: int, location: string, html: string, x_robots_tag?: string}|\WP_Error>
	 */
	private function snapshot_fetch_batch( array $urls, string $base, int $http_jobs, int $timeout ): array {
		$out = array();
		if ( $http_jobs > 1 && HttpFetcher::available() ) {
			$fetched = HttpFetcher::run( $urls, $http_jobs, $base, $timeout );
			$retry   = array();
			foreach ( $urls as $url ) {
				$result = $fetched[ $url ] ?? null;
				if ( is_array( $result ) ) {
					$out[ $url ] = $result;
				} elseif ( $result instanceof \WP_Error ) {
					$out[ $url ] = $result;
				} else {
					$retry[] = $url;
				}
			}
			foreach ( $retry as $url ) {
				$out[ $url ] = $this->snapshot_fetch_url( $url, $timeout );
			}
			return $out;
		}
		foreach ( $urls as $url ) {
			$out[ $url ] = $this->snapshot_fetch_url( $url, $timeout );
		}
		return $out;
	}

	/**
	 * Fetches one URL through the WordPress HTTP API (sequential fallback and retry).
	 *
	 * @param string $url     URL.
	 * @param int    $timeout Per-request timeout in seconds.
	 * @return array{status: int, location: string, html: string, x_robots_tag: string}|\WP_Error
	 */
	private function snapshot_fetch_url( string $url, int $timeout ): array|\WP_Error {
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => $timeout,
				'redirection' => 0,
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		return array(
			'status'       => (int) wp_remote_retrieve_response_code( $response ),
			'location'     => self::snapshot_response_header( $response, 'location' ),
			'html'         => (string) wp_remote_retrieve_body( $response ),
			'x_robots_tag' => self::snapshot_response_header( $response, 'x-robots-tag' ),
		);
	}

	/**
	 * A response header as a string (multiple headers joined with a comma).
	 *
	 * @param array<string, mixed> $response WP HTTP response.
	 * @param string               $name     Header name.
	 */
	private static function snapshot_response_header( array $response, string $name ): string {
		$value = wp_remote_retrieve_header( $response, $name );
		return is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value;
	}

	/**
	 * Canonical dedupe key for a snapshot URL: lower-case scheme/host, percent-decoded path and no
	 * trailing slash, so percent-encoded taxonomy URLs and raw-Unicode hreflang targets collapse to
	 * one baseline entry (issue #276). The original URL format is kept for fetching and storing.
	 *
	 * @param string $url URL.
	 */
	private static function snapshot_url_key( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return $url;
		}
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host   = strtolower( (string) ( $parts['host'] ?? '' ) );
		$port   = isset( $parts['port'] ) && '' !== (string) $parts['port'] ? ':' . (int) $parts['port'] : '';
		$path   = rawurldecode( (string) ( $parts['path'] ?? '/' ) );
		$path   = '/' . ltrim( $path, '/' );
		if ( '/' !== $path ) {
			$path = untrailingslashit( $path );
		}
		$query    = isset( $parts['query'] ) && '' !== (string) $parts['query'] ? '?' . (string) $parts['query'] : '';
		$fragment = isset( $parts['fragment'] ) && '' !== (string) $parts['fragment'] ? '#' . (string) $parts['fragment'] : '';
		return $scheme . '://' . $host . $port . $path . $query . $fragment;
	}

	/**
	 * Translated public taxonomy archive URLs for `snapshot --taxonomies` (TPI-53, issue #272): use
	 * TranslatePress's slug tables and translated bases when available, so production's translated
	 * archive URLs are included before the import (not only the staging site's imported terms);
	 * otherwise fall back to the current translated public taxonomy terms. URLs are rewritten to the
	 * `--base` origin so a production snapshot taken from staging keeps its taxonomy URLs on the
	 * production host.
	 *
	 * @param string $base Base URL whose scheme and host the URLs use.
	 * @return list<string>
	 */
	private function taxonomy_urls( string $base ): array {
		$origin = self::origin( $base );
		if ( '' === $origin ) {
			$origin = self::origin( home_url() );
		}
		$urls = array();
		if ( null !== TranslatePress::settings() ) {
			$plan = new Plan(
				$this->polylang,
				array(
					'post_type' => '_none_',
					'meta'      => false,
				)
			);
			if ( array() !== $plan->slugs && array() !== $plan->terms && array() !== $plan->locales ) {
				foreach ( $plan->terms as $term_id ) {
					$term = get_term( $term_id );
					if ( ! $term instanceof \WP_Term || ( function_exists( 'pll_is_translated_taxonomy' ) && ! pll_is_translated_taxonomy( $term->taxonomy ) ) ) {
						continue;
					}
					$candidates = array( $plan->tp_term_path( $term, $plan->default ) );
					foreach ( array_keys( $plan->locales ) as $locale ) {
						$candidates[] = $plan->tp_term_path( $term, (string) $locale );
					}
					foreach ( $candidates as $link ) {
						if ( '' !== $link ) {
							$urls[] = self::replace_origin( $link, $origin );
						}
					}
				}
			}
		}
		if ( array() === $urls ) {
			$taxonomies = array_values(
				array_filter(
					get_taxonomies( array( 'public' => true ) ),
					static fn( string $taxonomy ): bool => function_exists( 'pll_is_translated_taxonomy' ) ? pll_is_translated_taxonomy( $taxonomy ) : true
				)
			);
			if ( array() !== $taxonomies ) {
				$terms = get_terms(
					array(
						'taxonomy'   => $taxonomies,
						'hide_empty' => false,
						'lang'       => '',
					)
				);
				foreach ( is_array( $terms ) ? $terms : array() as $term ) {
					if ( ! $term instanceof \WP_Term ) {
						continue;
					}
					$link = get_term_link( $term );
					if ( is_string( $link ) && '' !== $link ) {
						$urls[] = self::replace_origin( $link, $origin );
					}
				}
			}
		}
		return array_values( array_unique( $urls ) );
	}

	/**
	 * `scheme://host[:port]` of a URL, or ''.
	 *
	 * @param string $url URL.
	 */
	private static function origin( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}
		$scheme = strtolower( (string) ( $parts['scheme'] ?? 'https' ) );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return '';
		}
		return $scheme . '://' . strtolower( (string) $parts['host'] ) . ( empty( $parts['port'] ) ? '' : ':' . (int) $parts['port'] );
	}

	/**
	 * The same URL with its scheme, host and port replaced by an origin.
	 *
	 * @param string $url    URL.
	 * @param string $origin `scheme://host[:port]`.
	 */
	private static function replace_origin( string $url, string $origin ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || '' === $origin ) {
			return $url;
		}
		$path  = (string) ( $parts['path'] ?? '/' );
		$query = isset( $parts['query'] ) && '' !== $parts['query'] ? '?' . $parts['query'] : '';
		$hash  = isset( $parts['fragment'] ) && '' !== $parts['fragment'] ? '#' . $parts['fragment'] : '';
		return $origin . ( '' === $path ? '/' : $path ) . $query . $hash;
	}

	/**
	 * The URLs to snapshot: the sitemap's, or the lines of the list file.
	 *
	 * @param array<string, mixed> $assoc Options.
	 * @return string[]
	 */
	private function snapshot_urls( array $assoc ): array {
		$urls = isset( $assoc['urls'] ) && is_string( $assoc['urls'] ) ? $assoc['urls'] : 'sitemap';
		if ( 'sitemap' !== $urls ) {
			if ( ! is_readable( $urls ) ) {
				/* translators: %s: file. */
				\WP_CLI::error( sprintf( __( 'Cannot read %s.', 'companion-for-polylang' ), $urls ) );
			}
			$text = (string) file_get_contents( $urls ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a local file.
			$out  = array();
			foreach ( explode( "\n", $text ) as $line ) {
				$line = trim( $line );
				if ( '' === $line || str_starts_with( $line, '#' ) ) {
					continue;
				}
				$out[] = $line;
			}
			return $out;
		}
		$sitemap = isset( $assoc['sitemap'] ) && is_string( $assoc['sitemap'] ) ? $assoc['sitemap'] : home_url( '/wp-sitemap.xml' );
		return $this->sitemap_urls( $sitemap, 0 );
	}

	/**
	 * Page URLs of a sitemap index or urlset, read as XML data and following child sitemaps. Only the
	 * site's own host is read (TPI-56).
	 *
	 * @param string $url   Sitemap URL.
	 * @param int    $depth Recursion depth.
	 * @return string[]
	 */
	private function sitemap_urls( string $url, int $depth ): array {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		if ( $depth > 3 || wp_parse_url( $url, PHP_URL_HOST ) !== $host ) {
			/* translators: %s: URL. */
			\WP_CLI::error( sprintf( __( 'The sitemap %s is on another host than the site.', 'companion-for-polylang' ), $url ) );
		}
		$response = wp_remote_get( $url );
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			/* translators: %s: URL. */
			\WP_CLI::error( sprintf( __( 'Cannot read the sitemap %s.', 'companion-for-polylang' ), $url ) );
		}
		$xml = simplexml_load_string( (string) wp_remote_retrieve_body( $response ), 'SimpleXMLElement', LIBXML_NONET );
		if ( false === $xml ) {
			/* translators: %s: URL. */
			\WP_CLI::error( sprintf( __( 'The sitemap %s is not valid XML.', 'companion-for-polylang' ), $url ) );
		}
		$locs  = array();
		$nodes = $xml->xpath( '//*[local-name()="loc"]' );
		foreach ( is_array( $nodes ) ? $nodes : array() as $node ) {
			$locs[] = trim( (string) $node );
		}
		if ( 'sitemapindex' === $xml->getName() ) {
			$out = array();
			foreach ( $locs as $child ) {
				$out = array_merge( $out, $this->sitemap_urls( $child, $depth + 1 ) );
			}
			return $out;
		}
		return $locs;
	}

	/**
	 * The child job limit from `--jobs`: a number (clamped to 1..32) or `auto` (default).
	 *
	 * @param array<string, mixed> $assoc Options.
	 */
	private static function job_count( array $assoc ): int {
		if ( isset( $assoc['jobs'] ) && is_numeric( $assoc['jobs'] ) ) {
			return max( 1, min( 32, (int) $assoc['jobs'] ) );
		}
		return self::auto_job_count();
	}

	/**
	 * Default job limit: detected CPUs capped at 4, so the server and database keep CPU headroom.
	 */
	private static function auto_job_count(): int {
		$env  = getenv( 'CFPLL_TPI_CPUS' );
		$cpus = is_string( $env ) && is_numeric( $env ) ? (int) $env : 0;
		if ( $cpus <= 0 && is_readable( '/proc/cpuinfo' ) ) {
			$info = file_get_contents( '/proc/cpuinfo' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- CPU detection on Linux.
			if ( is_string( $info ) ) {
				$cpus = (int) preg_match_all( '/^processor\s*:/m', $info );
			}
		}
		if ( $cpus <= 0 ) {
			$env  = getenv( 'NUMBER_OF_PROCESSORS' );
			$cpus = is_string( $env ) && is_numeric( $env ) ? (int) $env : 1;
		}
		return max( 1, min( 4, $cpus ) );
	}

	/**
	 * Prints render cache hit/miss counts when a cache was enabled.
	 *
	 * @param RenderCache|null $cache Cache.
	 */
	private static function print_cache_stats( ?RenderCache $cache ): void {
		if ( null === $cache ) {
			return;
		}
		\WP_CLI::line(
			sprintf(
				/* translators: 1: reused renders, 2: new renders. */
				__( 'Render cache: %1$d reused, %2$d rendered.', 'companion-for-polylang' ),
				$cache->hits,
				$cache->misses
			)
		);
	}

	/**
	 * A render job.
	 *
	 * @param string $context `tp` (TranslatePress) or `pll` (Polylang).
	 * @param string $url     URL.
	 * @param string $source  TranslatePress only: the URL with the source's slugs, which finds the content
	 *                        when `$url` has translated ones and no add-on is there to read them.
	 * @param string $base    Language base URL for a persistent render worker ('' means home).
	 * @return array{require: string, url: string, command: list<string>, worker: array{context: string, url: string, source: string, base: string}}
	 */
	public static function render_job( string $context, string $url, string $source = '', string $base = '' ): array {
		$worker_source = 'tp' === $context && '' !== $source && $source !== $url ? $source : '';
		$job           = 'tp' === $context
			? array(
				'require' => __DIR__ . '/tp-context.php',
				'url'     => $url,
				'command' => '' === $source || $source === $url
					? array( 'cfpll-tpi-child', 'render', '{out}' )
					: array( 'cfpll-tpi-child', 'render', '{out}', $source ),
			)
			: array(
				'require' => __DIR__ . '/pll-context.php',
				'url'     => $url,
				'command' => array( 'cfpll-tpi-render', '{out}' ),
			);
		$job['worker'] = array(
			'context' => $context,
			'url'     => $url,
			'source'  => $worker_source,
			'base'    => $base,
		);
		return $job;
	}

	/**
	 * The active SEO plugin whose title and description are imported (TPI-08).
	 */
	private static function seo_plugin(): string {
		if ( class_exists( 'RankMath', false ) ) {
			return 'rankmath';
		}
		if ( defined( 'WPSEO_VERSION' ) ) {
			return 'yoast';
		}
		return '';
	}

	/**
	 * Prints a titled list, if not empty.
	 *
	 * @param string   $title Title.
	 * @param string[] $lines Lines.
	 */
	private static function section( string $title, array $lines ): void {
		if ( array() === $lines ) {
			return;
		}
		\WP_CLI::line( $title );
		foreach ( $lines as $line ) {
			\WP_CLI::line( '  ' . $line );
		}
	}
}
