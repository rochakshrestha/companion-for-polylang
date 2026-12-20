<?php
/**
 * Child WP-CLI processes of `wp cfpll tp-import`.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Tpi;

defined( 'ABSPATH' ) || exit;

/**
 * Starts WP-CLI child processes on the same site: `verify` renders every URL in a process of its own,
 * because a page renders once per process and the language comes from `--url`.
 *
 * A child's result goes to a temporary file, never to standard output: in the TranslatePress context,
 * TranslatePress's output buffer would translate it. With a job limit above 1, a bounded pool of child
 * processes runs at once while their result files keep the assembly deterministic.
 */
final class Spawner {

	/**
	 * Test-only process runner override: open, wait and terminate callables.
	 *
	 * @var array{open: callable, wait: callable, terminate: callable}|null
	 */
	private static ?array $runner = null;

	/**
	 * Sets or clears the test process runner (PHPUnit cannot start real WP-CLI children inside its
	 * rolled-back transaction).
	 *
	 * @param array{open: callable, wait: callable, terminate: callable}|null $runner Runner or null.
	 */
	public static function use_runner( ?array $runner ): void {
		self::$runner = $runner;
	}

	/**
	 * Runs child commands and returns, for each job key, its result file's JSON (null when it failed).
	 *
	 * @param array<array-key, array{require: string, url: string, command: string[], input?: mixed}> $jobs Jobs by key.
	 * @param int                                                                                     $jobs_limit Maximum child processes at once.
	 * @return array<string, mixed>
	 */
	public static function run( array $jobs, int $jobs_limit = 1 ): array {
		$jobs_limit = max( 1, min( 32, $jobs_limit ) );
		if ( $jobs_limit <= 1 || ! self::can_parallelize() ) {
			return self::run_sequential( $jobs );
		}
		return self::run_pool( $jobs, $jobs_limit );
	}

	/**
	 * Whether real WP-CLI child processes can be started and waited on concurrently.
	 */
	private static function can_parallelize(): bool {
		return null !== self::$runner || ( defined( 'WP_CLI_ROOT' ) && defined( 'WP_CLI' ) && WP_CLI && function_exists( 'proc_open' ) && '' !== self::wp_binary() );
	}

	/**
	 * Runs jobs one after another through `WP_CLI::runcommand()`.
	 *
	 * @param array<array-key, array{require: string, url: string, command: string[], input?: mixed}> $jobs Jobs by key.
	 * @return array<string, mixed>
	 */
	private static function run_sequential( array $jobs ): array {
		$dir     = self::temp_dir();
		$results = array();
		try {
			foreach ( $jobs as $key => $job ) {
				$key  = (string) $key;
				$out  = $dir . '/out-' . md5( $key ) . '.json';
				$in   = self::write_input( $job, $dir, $key );
				$args = self::command_args( $job, $in, $out );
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
				$errors          = is_object( $process ) && isset( $process->stderr ) && is_string( $process->stderr ) ? trim( $process->stderr ) : '';
				$results[ $key ] = self::read_result( $out, $errors );
				self::cleanup_files( array( $in, $out ) );
			}
		} finally {
			@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Empty by now; harmless if not.
		}
		return $results;
	}

	/**
	 * Runs a bounded pool of real WP-CLI child processes, keeping the input job order in the results.
	 *
	 * @param array<array-key, array{require: string, url: string, command: string[], input?: mixed}> $jobs Jobs by key.
	 * @param int                                                                                     $jobs_limit Maximum running at once.
	 * @return array<string, mixed>
	 */
	private static function run_pool( array $jobs, int $jobs_limit ): array {
		$dir     = self::temp_dir();
		$results = array_fill_keys( array_map( 'strval', array_keys( $jobs ) ), null );
		$metas   = array();
		$active  = array();
		foreach ( $jobs as $key => $job ) {
			$key           = (string) $key;
			$metas[ $key ] = array(
				'job' => $job,
				'out' => $dir . '/out-' . md5( $key ) . '.json',
				'in'  => self::write_input( $job, $dir, $key ),
				'err' => $dir . '/err-' . md5( $key ) . '.txt',
			);
		}
		$keys  = array_keys( $metas );
		$total = count( $keys );
		$next  = 0;
		try {
			while ( $next < $total || array() !== $active ) {
				$running = count( $active );
				while ( $next < $total && $running < $jobs_limit ) {
					$key   = $keys[ $next++ ];
					$entry = self::start_process( $metas[ $key ] );
					if ( null === $entry ) {
						$results[ $key ] = self::run_fallback( $metas[ $key ] );
						continue;
					}
					$active[ $key ] = $entry;
					++$running;
				}
				if ( array() === $active ) {
					continue;
				}
				// Wait for the oldest active child first: the others keep running in the background.
				$key   = (string) array_key_first( $active );
				$entry = $active[ $key ];
				$code  = self::wait_process( $entry['process'] );
				unset( $active[ $key ] );
				$errors  = is_readable( $metas[ $key ]['err'] ) ? trim( (string) file_get_contents( $metas[ $key ]['err'] ) ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- The command's own temporary file.
				$raw     = is_readable( $metas[ $key ]['out'] ) ? (string) file_get_contents( $metas[ $key ]['out'] ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- The command's own temporary file.
				$decoded = '' === $raw ? null : json_decode( $raw, true );
				if ( null === $decoded && '' !== $errors ) {
					\WP_CLI::warning( $errors );
				}
				if ( null === $decoded && 0 !== $code ) {
					$errors = '' === $errors ? 'exit ' . $code : $errors;
					\WP_CLI::warning( $errors );
				}
				$results[ $key ] = $decoded;
				self::cleanup_files( array( $metas[ $key ]['in'], $metas[ $key ]['out'], $metas[ $key ]['err'] ) );
			}
		} finally {
			foreach ( $active as $entry ) {
				self::terminate_process( $entry['process'] );
				self::wait_process( $entry['process'] );
			}
			foreach ( $metas as $meta ) {
				self::cleanup_files( array( $meta['in'], $meta['out'], $meta['err'] ) );
			}
			@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Empty by now; harmless if not.
		}
		return $results;
	}

	/**
	 * Starts one real WP-CLI child process, or null when it could not be started.
	 *
	 * @param array<string, mixed> $meta Job metadata.
	 * @return array{process: resource, code: int}|null
	 */
	private static function start_process( array $meta ): ?array {
		$job  = (array) $meta['job'];
		$args = self::command_args( $job, (string) $meta['in'], (string) $meta['out'] );
		$php  = defined( 'WP_CLI_PHP_USED' ) && is_string( WP_CLI_PHP_USED ) && '' !== WP_CLI_PHP_USED ? WP_CLI_PHP_USED : PHP_BINARY;
		$wp   = self::wp_binary();
		$cmd  = array_values(
			array_merge(
				array( $php, $wp, '--path=' . untrailingslashit( ABSPATH ), '--url=' . $job['url'], '--require=' . $job['require'] ),
				$args
			)
		);
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			$cmd[] = '--allow-root';
		}
		$pipes       = array();
		$descriptors = array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'file', (string) $meta['err'], 'w' ),
			2 => array( 'file', (string) $meta['err'], 'a' ),
		);
		if ( null !== self::$runner ) {
			$proc = ( self::$runner['open'] )( $cmd, $descriptors, $pipes );
		} else {
			$proc = \WP_CLI\Utils\proc_open_compat( $cmd, $descriptors, $pipes );
		}
		if ( ! is_resource( $proc ) ) {
			return null;
		}
		foreach ( $pipes as $pipe ) {
			if ( is_resource( $pipe ) ) {
				fclose( $pipe ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- A child process pipe.
			}
		}
		return array(
			'process' => $proc,
			'code'    => 0,
		);
	}

	/**
	 * Runs one job through `WP_CLI::runcommand()` when `proc_open()` is unavailable.
	 *
	 * @param array<string, mixed> $meta Job metadata.
	 * @return mixed
	 */
	private static function run_fallback( array $meta ) {
		$job  = (array) $meta['job'];
		$args = self::command_args( $job, (string) $meta['in'], (string) $meta['out'] );
		$cmd  = implode( ' ', array_map( 'escapeshellarg', array_merge( array( '--url=' . $job['url'], '--require=' . $job['require'] ), $args ) ) );
		$res  = \WP_CLI::runcommand(
			$cmd,
			array(
				'launch'     => true,
				'return'     => 'all',
				'exit_error' => false,
			)
		);
		$err  = is_object( $res ) && isset( $res->stderr ) && is_string( $res->stderr ) ? trim( $res->stderr ) : '';
		$out  = self::read_result( (string) $meta['out'], $err );
		self::cleanup_files( array( (string) $meta['in'], (string) $meta['out'], (string) $meta['err'] ) );
		return $out;
	}

	/**
	 * Writes a job's input file, when it has one, and returns its path or ''.
	 *
	 * @param array<string, mixed> $job Job.
	 * @param string               $dir Temp folder.
	 * @param string               $key Job key.
	 */
	private static function write_input( array $job, string $dir, string $key ): string {
		if ( ! array_key_exists( 'input', $job ) ) {
			return '';
		}
		$in = $dir . '/in-' . md5( $key ) . '.json';
		file_put_contents( $in, (string) wp_json_encode( $job['input'] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The command's own temporary file.
		return $in;
	}

	/**
	 * A job's command arguments with `{in}` and `{out}` replaced.
	 *
	 * @param array<string, mixed> $job Job.
	 * @param string               $in  Input file.
	 * @param string               $out Output file.
	 * @return string[]
	 */
	private static function command_args( array $job, string $in, string $out ): array {
		return array_map(
			static fn( string $arg ): string => strtr(
				$arg,
				array(
					'{in}'  => $in,
					'{out}' => $out,
				)
			),
			(array) $job['command']
		);
	}

	/**
	 * Reads a child's result file and warns when it produced nothing.
	 *
	 * @param string $out    Output file.
	 * @param string $errors Child stderr.
	 * @return mixed
	 */
	private static function read_result( string $out, string $errors ) {
		$raw     = is_readable( $out ) ? (string) file_get_contents( $out ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- The command's own temporary file.
		$decoded = '' === $raw ? null : json_decode( $raw, true );
		if ( null === $decoded && '' !== $errors ) {
			\WP_CLI::warning( $errors );
		}
		return $decoded;
	}

	/**
	 * Deletes temporary files that exist.
	 *
	 * @param string[] $files Files.
	 */
	private static function cleanup_files( array $files ): void {
		foreach ( $files as $file ) {
			if ( '' !== $file && file_exists( $file ) ) {
				wp_delete_file( $file );
			}
		}
	}

	/**
	 * Waits for a child process and returns its exit code.
	 *
	 * @param resource $process Process handle.
	 */
	private static function wait_process( $process ): int {
		if ( null !== self::$runner ) {
			return (int) ( self::$runner['wait'] )( $process );
		}
		return proc_close( $process );
	}

	/**
	 * Terminates a child process that is still running when the pool exits.
	 *
	 * @param resource $process Process handle.
	 */
	private static function terminate_process( $process ): void {
		if ( null !== self::$runner ) {
			( self::$runner['terminate'] )( $process );
		} else {
			proc_terminate( $process );
		}
	}

	/**
	 * The WP-CLI executable path from this process's arguments, or ''.
	 */
	private static function wp_binary(): string {
		return isset( $_SERVER['argv'][0] ) && is_string( $_SERVER['argv'][0] ) ? sanitize_text_field( wp_unslash( $_SERVER['argv'][0] ) ) : '';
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
