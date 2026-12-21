<?php
/**
 * Runs the TranslatePress context once for every post and term in scope.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Tpi;

defined( 'ABSPATH' ) || exit;

/**
 * Shared extraction helper for `run`, `export` and `verify`. Kept off the WP-CLI command class so
 * WP-CLI exposes only real subcommands (issue #271).
 */
final class Extractor {

	/**
	 * Runs extraction in child processes.
	 *
	 * @param Plan                                                                     $plan    Plan.
	 * @param int                                                                      $jobs    Child process limit.
	 * @param string                                                                   $seo     Active SEO plugin.
	 * @param bool                                                                     $no_meta Whether custom fields are left out.
	 * @param bool                                                                     $titles  Only post titles (verify).
	 * @param array<string, array{locale: string, title: string, description: string}> $printed Head values to
	 *                        translate too, as `verify` got them from TranslatePress's pages (TPI-46).
	 * @return array<string, mixed>|null
	 */
	public static function run( Plan $plan, int $jobs, string $seo, bool $no_meta, bool $titles = false, array $printed = array() ): ?array {
		$jobs  = max( 1, min( 32, $jobs ) );
		$heads = array();
		if ( '' !== $seo && ! $no_meta && ! $titles ) {
			$head_jobs = array();
			foreach ( $plan->posts as $id ) {
				$head_jobs[ (string) $id ] = Command::render_job( 'tp', $plan->tp_url( $id, $plan->default ) );
			}
			foreach ( Spawner::run( $head_jobs, $jobs ) as $id => $result ) {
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
			),
			$jobs
		);
		return is_array( $result['extract'] ?? null ) ? $result['extract'] : null;
	}
}
