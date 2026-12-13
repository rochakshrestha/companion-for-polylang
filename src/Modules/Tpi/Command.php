<?php
/**
 * `wp cfpll tp-import`.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Tpi;

use CompanionForPolylang\Compat\TranslatePress\Adapter as TranslatePress;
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
	 * [--dry-run]
	 * : Run every step but write nothing.
	 *
	 * @param string[]             $args  Arguments.
	 * @param array<string, mixed> $assoc Options.
	 */
	public function run( array $args, array $assoc ): void {
		unset( $args );
		$plan = new Plan( $this->polylang, $assoc );
		if ( array() !== $plan->problems ) {
			foreach ( $plan->problems as $problem ) {
				\WP_CLI::warning( $problem );
			}
			\WP_CLI::error( __( 'Nothing was written.', 'companion-for-polylang' ) );
		}

		$no_meta   = array_key_exists( 'meta', $assoc ) && false === $assoc['meta'];
		$seo       = self::seo_plugin();
		$extracted = $this->extract( $plan, $seo, $no_meta );
		if ( null === $extracted ) {
			\WP_CLI::error( __( 'The TranslatePress context failed: nothing was written.', 'companion-for-polylang' ) );
		}

		$dry  = ! empty( $assoc['dry-run'] );
		$runs = get_option( Writer::RUNS_OPTION, array() );
		$runs = is_array( $runs ) ? $runs : array();
		$run  = array() === $runs ? 1 : max( array_map( 'intval', array_keys( $runs ) ) ) + 1;
		$time = time();

		$writer = new Writer(
			$plan,
			$extracted,
			array(
				'dry-run'          => $dry,
				'overwrite-edited' => ! empty( $assoc['overwrite-edited'] ),
				'no-meta'          => $no_meta,
				'seo'              => $seo,
			),
			$run
		);
		$writer->write();
		$report = $writer->report;

		if ( ! $dry ) {
			$runs[ $run ] = array(
				'id'     => $run,
				'time'   => $time,
				'counts' => array(
					'created'       => $report['created'],
					'updated'       => $report['updated'],
					'terms_created' => $report['terms_created'],
					'terms_updated' => $report['terms_updated'],
				),
				'args'   => array_map( static fn( $value ) => is_scalar( $value ) ? $value : '', $assoc ),
			);
			update_option( Writer::RUNS_OPTION, $runs, false );
		}

		\WP_CLI\Utils\format_items(
			'table',
			array(
				array(
					'run'           => $dry ? '-' : (string) $run,
					'posts created' => $report['created'],
					'posts updated' => $report['updated'],
					'terms created' => $report['terms_created'],
					'terms updated' => $report['terms_updated'],
					'with misses'   => count( $report['misses'] ),
				),
			),
			array( 'run', 'posts created', 'posts updated', 'terms created', 'terms updated', 'with misses' )
		);
		self::section( __( 'Untranslated fields (misses), kept in the source language: type ID (language): count (fields)', 'companion-for-polylang' ), $report['misses'] );
		self::section( __( 'Skipped, edited since the import (use --overwrite-edited): source (language): translation', 'companion-for-polylang' ), $report['edited'] );
		self::section( __( 'Skipped, translated before the import: source (language): translation', 'companion-for-polylang' ), $report['existing'] );
		self::section( __( 'Errors:', 'companion-for-polylang' ), $report['errors'] );
		if ( array() !== $report['errors'] ) {
			\WP_CLI::halt( 1 );
		}
		\WP_CLI::success( $dry ? __( 'Dry run: nothing was written.', 'companion-for-polylang' ) : __( 'Import done.', 'companion-for-polylang' ) );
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
		$dry     = ! empty( $assoc['dry-run'] );
		$default = $this->polylang->default_language();

		$posts     = get_posts(
			array(
				'post_type'      => 'any',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_key'       => Writer::RUN_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'lang'           => '',
			)
		);
		$deleted   = 0;
		$survivors = array(
			'post' => array(),
			'term' => array(),
		);
		foreach ( $posts as $id ) {
			if ( $this->polylang->post_language( (int) $id ) === $default ) {
				continue; // Imports never create default-language posts.
			}
			if ( ! $dry ) {
				$survivors['post'] += array_flip( $this->polylang->post_translations( (int) $id ) );
				wp_delete_post( (int) $id, true );
			}
			++$deleted;
		}

		$terms         = get_terms(
			array(
				'taxonomy'   => array_values( get_taxonomies() ),
				'hide_empty' => false,
				'meta_key'   => Writer::RUN_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'lang'       => '',
			)
		);
		$terms_deleted = 0;
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( ! $term instanceof \WP_Term || $this->polylang->term_language( $term->term_id ) === $default ) {
				continue;
			}
			if ( ! $dry ) {
				$survivors['term'] += array_flip( array_map( 'intval', function_exists( 'pll_get_term_translations' ) ? (array) pll_get_term_translations( $term->term_id ) : array() ) );
				if ( '' !== $term->taxonomy ) {
					wp_delete_term( $term->term_id, $term->taxonomy );
				}
			}
			++$terms_deleted;
		}
		// Polylang leaves the source alone in its translation group; take it out, as before the import.
		foreach ( $survivors as $type => $ids ) {
			foreach ( array_keys( $ids ) as $id ) {
				$exists = 'term' === $type ? get_term( (int) $id ) instanceof \WP_Term : get_post( (int) $id ) instanceof \WP_Post;
				if ( $exists ) {
					$this->polylang->leave_lone_group( $type, (int) $id );
				}
			}
		}

		/* translators: 1: number of posts, 2: number of terms. */
		$would = __( 'Dry run: %1$d posts and %2$d terms would be deleted.', 'companion-for-polylang' );
		/* translators: 1: number of posts, 2: number of terms. */
		$done = __( 'Deleted %1$d posts and %2$d terms.', 'companion-for-polylang' );
		\WP_CLI::success( sprintf( $dry ? $would : $done, $deleted, $terms_deleted ) );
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
		foreach ( $verifier->notes as $note ) {
			\WP_CLI::line( $note );
		}
		foreach ( $lines as $line ) {
			\WP_CLI::line( $line );
		}
		if ( array() !== $lines ) {
			\WP_CLI::error(
				sprintf(
					/* translators: %d: number of differences. */
					_n( '%d difference.', '%d differences.', count( $lines ), 'companion-for-polylang' ),
					count( $lines )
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
	 * @param Plan   $plan    Plan.
	 * @param string $seo     Active SEO plugin.
	 * @param bool   $no_meta Whether custom fields are left out.
	 * @param bool   $titles  Only post titles (verify).
	 * @return array<string, mixed>|null
	 */
	public function extract( Plan $plan, string $seo, bool $no_meta, bool $titles = false ): ?array {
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
	 * @return array{require: string, url: string, command: list<string>}
	 */
	public static function render_job( string $context, string $url ): array {
		return 'tp' === $context
			? array(
				'require' => __DIR__ . '/tp-context.php',
				'url'     => $url,
				'command' => array( 'cfpll-tpi-child', 'render', '{out}' ),
			)
			: array(
				'require' => __DIR__ . '/pll-context.php',
				'url'     => $url,
				'command' => array( 'cfpll-tpi-render', '{out}' ),
			);
	}

	/**
	 * The URL TranslatePress served a source post at in a language: the source's path, under the
	 * language's URL slug.
	 *
	 * @param Plan   $plan   Plan.
	 * @param int    $id     Source post.
	 * @param string $locale Locale.
	 */
	public function tp_url( Plan $plan, int $id, string $locale ): string {
		$home = untrailingslashit( home_url() );
		$path = substr( (string) get_permalink( $id ), strlen( $home ) );
		$lang = (string) $this->polylang->default_language();
		if ( str_starts_with( $path, '/' . $lang . '/' ) ) {
			$path = substr( $path, strlen( $lang ) + 1 );
		}
		$path    = '' === $path ? '/' : $path;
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
