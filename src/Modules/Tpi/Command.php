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

		$relational = Options::is_module_enabled( 'acf' ) ? 0 : $plan->relational_count();
		if ( $relational > 0 ) {
			$lines = array();
			foreach ( $plan->locales as $lang ) {
				$lines[] = sprintf( '%s: %d', $lang, $relational );
			}
			self::section( __( 'Relational ACF values (images, galleries, post links) that will keep pointing at source-language objects; the ACF module maps them when it is on:', 'companion-for-polylang' ), $lines );
		}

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
		$this->misses_file( $assoc, Bundle::miss_list( $body['misses'] ?? array() ) );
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
			$strings = $rows['dictionary'];
			foreach ( $rows['gettext'] as $original => $translated ) {
				$strings[ $original ] = $translated;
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
	 * The plan and the bundle body of `run` and `export`. Stops on a blocking problem.
	 *
	 * @param array<string, mixed> $assoc Options.
	 * @return array{0: Plan, 1: array<string, mixed>}
	 */
	private function build( array $assoc ): array {
		$plan = new Plan( $this->polylang, $assoc );
		self::stop_on_problems( $plan );
		$no_meta   = array_key_exists( 'meta', $assoc ) && false === $assoc['meta'];
		$seo       = self::seo_plugin();
		$extracted = $this->extract( $plan, $seo, $no_meta );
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
			),
			$run
		);
		$writer->write();
		$report = $writer->report;
		if ( ! $dry ) {
			Writer::record_run( $run, $time, $report, array_map( static fn( $value ) => is_scalar( $value ) ? $value : '', $assoc ) );
		}
		$this->misses_file( $assoc, $writer->missed );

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
	 * @param string[]             $args  Arguments.
	 * @param array<string, mixed> $assoc Options.
	 */
	public function verify( array $args, array $assoc ): void {
		unset( $args );
		$plan = new Plan( $this->polylang, $assoc + array( 'meta' => false ) );
		if ( TranslatePress::loaded() ) {
			\WP_CLI::error( __( 'TranslatePress is active next to Polylang in this request. Deactivate TranslatePress first.', 'companion-for-polylang' ) );
		}
		$verifier = new Verifier( $plan, $this );
		$lines    = $verifier->run();
		$strict   = ! empty( $assoc['strict'] );
		self::section(
			$strict
				? __( 'Differences in typography only (counted with --strict):', 'companion-for-polylang' )
				: __( 'Differences in typography only (not counted; --strict counts them):', 'companion-for-polylang' ),
			$verifier->notes
		);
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
	 * Runs the TranslatePress context once for every post and term in scope.
	 *
	 * @param Plan                                                                     $plan    Plan.
	 * @param string                                                                   $seo     Active SEO plugin.
	 * @param bool                                                                     $no_meta Whether custom fields are left out.
	 * @param bool                                                                     $titles  Only post titles (verify).
	 * @param array<string, array{locale: string, title: string, description: string}> $printed Head values to
	 *                        translate too, as `verify` got them from TranslatePress's pages (TPI-46).
	 * @return array<string, mixed>|null
	 */
	public function extract( Plan $plan, string $seo, bool $no_meta, bool $titles = false, array $printed = array() ): ?array {
		$heads = array();
		if ( '' !== $seo && ! $no_meta && ! $titles ) {
			$jobs = array();
			foreach ( $plan->posts as $id ) {
				$jobs[ (string) $id ] = self::render_job( 'tp', $this->tp_url( $plan, $id, $plan->default ) );
			}
			foreach ( Spawner::run( $jobs ) as $id => $result ) {
				if ( is_array( $result ) && 200 === (int) ( $result['status'] ?? 0 ) ) {
					$head         = Renderer::head( (string) $result['html'] );
					$heads[ $id ] = array(
						'title'       => $head['title'],
						'description' => $head['description'],
					);
				}
			}
		}

		$result = Spawner::run(
			array(
				'extract' => array(
					'require' => __DIR__ . '/tp-context.php',
					'url'     => home_url( '/' ),
					'command' => array( 'cfpll-tpi-child', 'extract', '{in}', '{out}' ),
					'input'   => array(
						'default' => $plan->default,
						'locales' => $plan->locales,
						'posts'   => $plan->posts,
						'terms'   => $titles ? array() : $plan->terms,
						'seo'     => $heads,
						'meta'    => ! $no_meta && ! $titles,
						'titles'  => $titles,
						'printed' => $printed,
					),
				),
			)
		);
		return is_array( $result['extract'] ?? null ) ? $result['extract'] : null;
	}

	/**
	 * A render job.
	 *
	 * @param string $context `tp` (TranslatePress) or `pll` (Polylang).
	 * @param string $url     URL.
	 * @param string $source  TranslatePress only: the URL with the source's slugs, which finds the content
	 *                        when `$url` has translated ones and no add-on is there to read them.
	 * @return array{require: string, url: string, command: list<string>}
	 */
	public static function render_job( string $context, string $url, string $source = '' ): array {
		return 'tp' === $context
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
	}

	/**
	 * The URL TranslatePress served a source post at in a language: under the language's URL slug, with
	 * the translated slugs of the source's path (TPI-43).
	 *
	 * @param Plan   $plan   Plan.
	 * @param int    $id     Source post.
	 * @param string $locale Locale.
	 * @param bool   $source Keep the source's path, as free TranslatePress alone serves it.
	 */
	public function tp_url( Plan $plan, int $id, string $locale, bool $source = false ): string {
		$home = untrailingslashit( home_url() );
		$path = substr( (string) get_permalink( $id ), strlen( $home ) );
		$lang = (string) $this->polylang->default_language();
		if ( str_starts_with( $path, '/' . $lang . '/' ) ) {
			$path = substr( $path, strlen( $lang ) + 1 );
		}
		$path = '' === $path ? '/' : $path;
		$post = get_post( $id );
		if ( ! $source && $locale !== $plan->default && $post instanceof \WP_Post ) {
			$path = $plan->tp_path( $post, $path, $locale );
		}
		$default = $locale === $plan->default && ! $plan->default_subdirectory;
		return $default ? $home . $path : $home . '/' . ( $plan->tp_slugs[ $locale ] ?? '' ) . $path;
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
