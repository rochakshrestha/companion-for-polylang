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
	 * Test-only process runner override: open, wait and terminate callables, plus an optional persistent
	 * worker starter.
	 *
	 * @var array{open: callable, wait: callable, terminate: callable, worker?: callable}|null
	 */
	private static ?array $runner = null;

	/**
	 * Sets or clears the test process runner (PHPUnit cannot start real WP-CLI children inside its
	 * rolled-back transaction).
	 *
	 * @param array{open: callable, wait: callable, terminate: callable, worker?: callable}|null $runner Runner or null.
	 */
	public static function use_runner( ?array $runner ): void {
		self::$runner = $runner;
	}

	/**
	 * Runs child commands and returns, for each job key, its result file's JSON (null when it failed).
	 *
	 * @param array<array-key, array{require: string, url: string, command: string[], input?: mixed}> $jobs Jobs by key.
	 * @param int                                                                                     $jobs_limit Maximum child processes at once.
	 * @param RenderCache|null                                                                        $cache Optional render cache.
	 * @param bool                                                                                    $workers Use persistent forked Polylang workers.
	 * @return array<string, mixed>
	 */
	public static function run( array $jobs, int $jobs_limit = 1, ?RenderCache $cache = null, bool $workers = false ): array {
		$jobs_limit = max( 1, min( 32, $jobs_limit ) );
		$results    = array();
		$pending    = array();
		$by_key     = array();
		foreach ( $jobs as $key => $job ) {
			$key            = (string) $key;
			$by_key[ $key ] = $job;
			if ( null !== $cache ) {
				$hit = $cache->get( $job );
				if ( null !== $hit ) {
					$results[ $key ] = $hit;
					continue;
				}
			}
			$pending[ $key ] = $job;
		}
		$fresh = array();
		if ( array() !== $pending ) {
			if ( $jobs_limit <= 1 || ! self::can_parallelize() ) {
				$fresh = self::run_sequential( $pending );
			} else {
				$worker_jobs = array();
				$legacy_jobs = array();
				foreach ( $pending as $key => $job ) {
					if ( $workers && self::can_use_workers() && self::is_persistent_worker_job( $job ) ) {
						$worker_jobs[ $key ] = $job;
					} else {
						$legacy_jobs[ $key ] = $job;
					}
				}
				if ( array() !== $worker_jobs ) {
					$fresh = self::run_workers( $worker_jobs, $jobs_limit );
				}
				if ( array() !== $legacy_jobs ) {
					$fresh += self::run_pool( $legacy_jobs, $jobs_limit );
				}
			}
			if ( null !== $cache ) {
				foreach ( $fresh as $key => $result ) {
					if ( is_array( $result ) && isset( $by_key[ (string) $key ], $result['status'], $result['location'], $result['html'] ) && is_numeric( $result['status'] ) && is_string( $result['location'] ) && is_string( $result['html'] ) ) {
						$cache->put(
							$by_key[ (string) $key ],
							array(
								'status'   => (int) $result['status'],
								'location' => $result['location'],
								'html'     => $result['html'],
							)
						);
					}
				}
			}
		}
		$ordered = array();
		foreach ( $by_key as $key => $job ) {
			unset( $job );
			$ordered[ $key ] = $results[ $key ] ?? $fresh[ $key ] ?? null;
		}
		return $ordered;
	}

	/**
	 * Whether persistent render workers can be used: pcntl fork/wait and proc_open, in real WP-CLI, or
	 * the test runner's worker callable.
	 */
	private static function can_use_workers(): bool {
		if ( null !== self::$runner ) {
			return isset( self::$runner['worker'] );
		}
		return function_exists( 'pcntl_fork' ) && function_exists( 'pcntl_waitpid' ) && function_exists( 'proc_open' ) && defined( 'WP_CLI' ) && WP_CLI;
	}

	/**
	 * Whether a job can use a persistent worker: only Polylang renders, whose request is fully
	 * URL-driven after bootstrap. TranslatePress pages need one boot per URL/context.
	 *
	 * @param mixed $job Job.
	 */
	private static function is_persistent_worker_job( $job ): bool {
		return is_array( $job ) && ! empty( $job['worker'] ) && is_array( $job['worker'] ) && 'pll' === ( $job['worker']['context'] ?? '' ) && isset( $job['worker']['url'] );
	}

	/**
	 * Runs jobs through persistent workers, one bootstrapped process per context/language base URL; each
	 * worker forks one clean child per page and writes its result file.
	 *
	 * @param array<string, array<string, mixed>> $jobs       Jobs by key.
	 * @param int                                 $jobs_limit Most worker processes at once.
	 * @return array<string, mixed>
	 */
	private static function run_workers( array $jobs, int $jobs_limit ): array {
		$dir     = self::temp_dir();
		$results = array_fill_keys( array_keys( $jobs ), null );
		$groups  = array();
		$outs    = array();
		foreach ( $jobs as $key => $job ) {
			$key    = (string) $key;
			$worker = (array) $job['worker'];
			$base   = (string) ( $worker['base'] ?? '' );
			if ( '' === $base ) {
				$base = home_url( '/' );
			}
			$gkey = (string) ( $job['require'] ?? '' ) . '|' . $base;
			if ( ! isset( $groups[ $gkey ] ) ) {
				$groups[ $gkey ] = array(
					'require' => (string) ( $job['require'] ?? '' ),
					'base'    => $base,
					'jobs'    => array(),
					'log'     => $dir . '/worker-' . md5( $gkey ) . '.log',
					'batch'   => $dir . '/batch-' . md5( $gkey ) . '.json',
				);
			}
			$out                             = $dir . '/out-' . md5( $key ) . '.json';
			$groups[ $gkey ]['jobs'][ $key ] = array(
				'key'    => $key,
				'url'    => (string) $worker['url'],
				'source' => (string) ( $worker['source'] ?? '' ),
				'out'    => $out,
			);
			$outs[ $key ]                    = $out;
		}
		$queue  = array_keys( $groups );
		$total  = count( $queue );
		$active = array();
		$next   = 0;
		try {
			while ( $next < $total || array() !== $active ) {
				$running = count( $active );
				while ( $next < $total && $running < $jobs_limit ) {
					$gkey  = (string) $queue[ $next++ ];
					$group = $groups[ $gkey ];
					$json  = wp_json_encode( array_values( $group['jobs'] ) );
					if ( ! is_string( $json ) || false === file_put_contents( $group['batch'], $json ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Internal temp batch file.
						continue;
					}
					@chmod( $group['batch'], 0600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Private temp file.
					$proc = self::start_worker_process( $group['require'], $group['base'], $group['batch'], $group['log'] );
					if ( null !== $proc ) {
						$active[ $gkey ] = $proc;
						++$running;
					}
				}
				if ( array() === $active ) {
					continue;
				}
				$gkey = (string) array_key_first( $active );
				$proc = $active[ $gkey ];
				$code = self::wait_process( $proc );
				unset( $active[ $gkey ] );
				$group = $groups[ $gkey ];
				$log   = is_readable( $group['log'] ) ? trim( (string) file_get_contents( $group['log'] ) ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Internal temp log.
				if ( 0 !== $code && '' !== $log ) {
					\WP_CLI::warning( $log );
				}
				foreach ( array_keys( $group['jobs'] ) as $job_key ) {
					$job_key = (string) $job_key;
					$out     = $outs[ $job_key ] ?? '';
					$raw     = '' !== $out && is_readable( $out ) ? (string) file_get_contents( $out ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Internal temp result.
					$decoded = '' === $raw ? null : json_decode( $raw, true );
					if ( is_array( $decoded ) ) {
						$results[ $job_key ] = $decoded;
					}
					self::cleanup_files( array( $out ) );
				}
				self::cleanup_files( array( $group['batch'], $group['log'] ) );
			}
		} finally {
			foreach ( $active as $proc ) {
				self::terminate_process( $proc );
				self::wait_process( $proc );
			}
			foreach ( $groups as $group ) {
				self::cleanup_files( array( $group['batch'], $group['log'] ) );
			}
			foreach ( $outs as $out ) {
				self::cleanup_files( array( $out ) );
			}
			@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Empty by now; harmless if not.
		}
		$missing = array();
		foreach ( $results as $key => $result ) {
			if ( null === $result && isset( $jobs[ $key ] ) ) {
				$missing[ $key ] = $jobs[ $key ];
			}
		}
		if ( array() !== $missing ) {
			\WP_CLI::warning( __( 'Persistent render worker did not return every page; falling back to sequential renders.', 'companion-for-polylang' ) );
			$fallback = self::run_sequential( $missing );
			foreach ( $fallback as $key => $result ) {
				if ( null !== $result ) {
					$results[ (string) $key ] = $result;
				}
			}
		}
		return $results;
	}

	/**
	 * Starts a persistent worker process.
	 *
	 * @param string $context_file Context file.
	 * @param string $base    Base URL for the context/language.
	 * @param string $batch   Batch JSON file.
	 * @param string $log     Error log file.
	 * @return resource|null
	 */
	private static function start_worker_process( string $context_file, string $base, string $batch, string $log ) {
		if ( null !== self::$runner && isset( self::$runner['worker'] ) ) {
			$proc = ( self::$runner['worker'] )( $context_file, $base, $batch, $log );
			return is_resource( $proc ) ? $proc : null;
		}
		$php = defined( 'WP_CLI_PHP_USED' ) && is_string( WP_CLI_PHP_USED ) && '' !== WP_CLI_PHP_USED ? WP_CLI_PHP_USED : PHP_BINARY;
		$wp  = self::wp_binary();
		if ( '' === $wp ) {
			return null;
		}
		$cmd         = array_values(
			array_merge(
				array( $php ),
				self::php_ini_args(),
				array( $wp, '--path=' . untrailingslashit( ABSPATH ), '--url=' . $base, '--require=' . $context_file, 'cfpll-tpi-worker', $batch ),
				function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ? array( '--allow-root' ) : array()
			)
		);
		$pipes       = array();
		$descriptors = array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'file', $log, 'w' ),
			2 => array( 'file', $log, 'a' ),
		);
		$proc        = \WP_CLI\Utils\proc_open_compat( $cmd, $descriptors, $pipes );
		if ( ! is_resource( $proc ) ) {
			return null;
		}
		foreach ( $pipes as $pipe ) {
			if ( is_resource( $pipe ) ) {
				fclose( $pipe ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- A child process pipe.
			}
		}
		return $proc;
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
	 * @param array<array-key, array<string, mixed>> $jobs Jobs by key.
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
				array( $php ),
				self::php_ini_args(),
				array( $wp, '--path=' . untrailingslashit( ABSPATH ), '--url=' . $job['url'], '--require=' . $job['require'] ),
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
	 * PHP CLI OPcache flags for spawned children: a shared file cache makes repeated boots faster.
	 *
	 * @return string[]
	 */
	private static function php_ini_args(): array {
		if ( ! extension_loaded( 'Zend OPcache' ) ) {
			return array();
		}
		$dir = self::opcache_dir();
		if ( '' === $dir ) {
			return array();
		}
		return array(
			'-d',
			'opcache.enable_cli=1',
			'-d',
			'opcache.file_cache=' . $dir,
			'-d',
			'opcache.validate_timestamps=1',
			'-d',
			'opcache.revalidate_freq=0',
		);
	}

	/**
	 * A private, persistent OPcache file-cache directory for this install/user, or '' when unusable.
	 */
	private static function opcache_dir(): string {
		$uid = function_exists( 'posix_geteuid' ) ? (string) posix_geteuid() : '0';
		$dir = trailingslashit( get_temp_dir() ) . 'cfpll-tpi-opcache-' . substr( md5( ABSPATH . '|' . $uid ), 0, 12 );
		if ( is_link( $dir ) ) {
			return '';
		}
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			@chmod( $dir, 0700 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Private cache directory.
		}
		if ( is_link( $dir ) || ! is_dir( $dir ) ) {
			return '';
		}
		if ( function_exists( 'posix_geteuid' ) ) {
			$owner = @fileowner( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Ownership check for a shared temp directory.
			if ( is_int( $owner ) && posix_geteuid() !== $owner ) {
				return '';
			}
		}
		return wp_is_writable( $dir ) ? $dir : '';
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
