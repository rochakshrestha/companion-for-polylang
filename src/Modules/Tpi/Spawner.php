<?php
/**
 * Child WP-CLI processes of `wp cfpll tp-import`.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Tpi;

defined( 'ABSPATH' ) || exit;

/**
 * Starts WP-CLI child processes on the same site with `WP_CLI::runcommand( …, [ 'launch' => true ] )`, one
 * after another: `verify` renders every URL in a process of its own, because a page renders once per
 * process and the language comes from `--url`.
 *
 * A child's result goes to a temporary file, never to standard output: in the TranslatePress context,
 * TranslatePress's output buffer would translate it.
 */
final class Spawner {

	/**
	 * Runs child commands and returns, for each job key, its result file's JSON (null when it failed).
	 *
	 * @param array<array-key, array{require: string, url: string, command: string[], input?: mixed}> $jobs Jobs by key.
	 * @return array<string, mixed>
	 */
	public static function run( array $jobs ): array {
		$dir     = self::temp_dir();
		$results = array();
		foreach ( $jobs as $key => $job ) {
			$key = (string) $key;
			$out = $dir . '/out-' . md5( $key ) . '.json';
			$in  = '';
			if ( array_key_exists( 'input', $job ) ) {
				$in = $dir . '/in-' . md5( $key ) . '.json';
				file_put_contents( $in, (string) wp_json_encode( $job['input'] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The command's own temporary file.
			}
			$args = array_map(
				static fn( string $arg ): string => strtr(
					$arg,
					array(
						'{in}'  => $in,
						'{out}' => $out,
					)
				),
				$job['command']
			);
			// Global parameters given here win over the parent's, which WP-CLI passes on.
			$command         = implode( ' ', array_map( 'escapeshellarg', array_merge( array( '--url=' . $job['url'], '--require=' . $job['require'] ), $args ) ) );
			$process         = \WP_CLI::runcommand(
				$command,
				array(
					'launch'     => true,
					'return'     => 'all',
					'exit_error' => false,
				)
			);
			$raw             = is_readable( $out ) ? (string) file_get_contents( $out ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- The command's own temporary file.
			$decoded         = '' === $raw ? null : json_decode( $raw, true );
			$results[ $key ] = $decoded;
			$errors          = is_object( $process ) && isset( $process->stderr ) && is_string( $process->stderr ) ? trim( $process->stderr ) : '';
			if ( null === $decoded && '' !== $errors ) {
				\WP_CLI::warning( $errors );
			}
			foreach ( array( $in, $out ) as $file ) {
				if ( '' !== $file && file_exists( $file ) ) {
					wp_delete_file( $file );
				}
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Empty by now; harmless if not.
		return $results;
	}

	/**
	 * A private temporary folder for the run's files.
	 */
	private static function temp_dir(): string {
		$dir = trailingslashit( get_temp_dir() ) . 'cfpll-tpi-' . wp_generate_password( 12, false );
		wp_mkdir_p( $dir );
		@chmod( $dir, 0700 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Keeps the extracted content private.
		return $dir;
	}
}
