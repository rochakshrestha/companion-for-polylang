<?php
/**
 * In-process stand-ins for WP-CLI and TranslatePress, so PHPUnit can run `wp cfpll tp-import` (docs/specs/tp-import.md).
 *
 * - `WP_CLI` records each line. `error()` and `halt()` throw TpImportExit instead of exiting.
 *   `runcommand()` runs the extraction child in this process, inside the test's transaction (the real child
 *   is a separate process that rolls back its own transaction, which would end the test's here). A render
 *   child (`verify`) answers with the page TpImportFakes::$render returns for its context and URL.
 * - `trp_translate()` translates text nodes from a dictionary set by the test. Like TranslatePress, it
 *   matches the text of a node without surrounding whitespace (`&nbsp;` included), keeps that whitespace,
 *   skips status 0, and lets a row spanning inline markup replace an element's whole inside.
 *
 * Neither exists when the real ones are loaded; PHPUnit never loads WP-CLI or TranslatePress.
 *
 * @package CompanionForPolylang
 */

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed, Generic.CodeAnalysis.UnusedFunctionParameter, Generic.Files.OneObjectStructurePerFile.MultipleFound, Universal.Namespaces.DisallowCurlyBraceSyntax.Forbidden, Universal.Namespaces.OneDeclarationPerFile.MultipleFound, Universal.Namespaces.DisallowDeclarationWithoutName.Forbidden, WordPress.NamingConventions.PrefixAllGlobals, Squiz.Commenting.FunctionComment.Missing, Generic.Files.OneObjectStructurePerFile, Squiz.Classes.ClassFileName, PSR1.Classes.ClassDeclaration, WordPress.Files.FileName

namespace CompanionForPolylang\Tests\Fixtures {

	use CompanionForPolylang\Modules\Tpi\Child;

	/**
	 * Thrown by the fake `WP_CLI::error()` and `WP_CLI::halt()`.
	 */
	final class TpImportExit extends \RuntimeException {
	}

	/**
	 * A stand-in for a cache plugin callback (its class name matches the LiteSpeed pattern).
	 */
	final class LiteSpeed_Cache_Probe {

		/**
		 * Calls seen.
		 *
		 * @var int
		 */
		public int $count = 0;

		/**
		 * Purge hook.
		 *
		 * @param mixed ...$args Hook arguments.
		 */
		public function purge( ...$args ): void {
			unset( $args );
			++$this->count;
		}

		/**
		 * A closure whose scope class is this cache-plugin class.
		 */
		public function closure(): \Closure {
			return function (): void {
				++$this->count;
			};
		}
	}

	/**
	 * A stand-in for GT Performance's page-cache purge callbacks.
	 */
	final class GTPerformanceProbe {

		/**
		 * Calls seen.
		 *
		 * @var int
		 */
		public int $count = 0;

		/**
		 * Purge hook.
		 *
		 * @param mixed ...$args Hook arguments.
		 */
		public function purge( ...$args ): void {
			unset( $args );
			++$this->count;
		}
	}

	/**
	 * A string cache callback for the suspend/restore test.
	 *
	 * @param mixed ...$args Hook arguments.
	 */
	function litespeed_cache_probe_purge( ...$args ): void {
		unset( $args );
		$GLOBALS['cfpll_litespeed_probe_count'] = (int) ( $GLOBALS['cfpll_litespeed_probe_count'] ?? 0 ) + 1;
	}

	/**
	 * State of the fakes.
	 */
	final class TpImportFakes {

		/**
		 * Lines printed through WP_CLI.
		 *
		 * @var string[]
		 */
		public static array $lines = array();

		/**
		 * Dictionaries: locale => original => [translated, status].
		 *
		 * @var array<string, array<string, array{0: string, 1: int}>>
		 */
		public static array $dictionary = array();

		/**
		 * Child commands run, as WP-CLI would have started them.
		 *
		 * @var string[]
		 */
		public static array $commands = array();

		/**
		 * The page a render child returns: fn( string $context, string $url ): string, the context being `tp`
		 * (TranslatePress) or `pll` (Polylang). A string is a 200 page; an array gives `status`, `location` and
		 * `html`, as for a missing page or a redirect. Null: render children fail, as when a page cannot be
		 * rendered.
		 *
		 * @var callable|null
		 */
		public static $render = null;

		/**
		 * Whether `trp_translate()` works only inside an extraction child, as on a site, where TranslatePress
		 * is loaded in no other process. A test turns it on so that translating anywhere else does nothing.
		 *
		 * @var bool
		 */
		public static bool $child_only = false;

		/**
		 * Whether an extraction child is running.
		 *
		 * @var bool
		 */
		public static bool $in_child = false;

		/**
		 * Clears all state.
		 */
		public static function reset(): void {
			self::$lines      = array();
			self::$dictionary = array();
			self::$commands   = array();
			self::$render     = null;
			self::$child_only = false;
			self::$in_child   = false;
		}

		/**
		 * Adds dictionary rows.
		 *
		 * @param string                           $locale Locale.
		 * @param array<int, array<string, mixed>> $rows   Rows: original, translated, status (default 2).
		 */
		public static function dict( string $locale, array $rows ): void {
			foreach ( $rows as $row ) {
				self::$dictionary[ $locale ][ (string) $row['original'] ] = array( (string) $row['translated'], (int) ( $row['status'] ?? 2 ) );
			}
		}

		/**
		 * The output so far, one string.
		 */
		public static function output(): string {
			return implode( "\n", self::$lines );
		}

		/**
		 * Translates the text nodes of an HTML string.
		 *
		 * @param string $html   HTML.
		 * @param string $locale Locale.
		 */
		public static function translate( string $html, string $locale ): string {
			$dictionary = self::$dictionary[ $locale ] ?? array();
			// Rows spanning inline markup (`block_type` 1) replace an element's whole inside.
			foreach ( $dictionary as $original => $row ) {
				if ( str_contains( $original, '<' ) && 0 !== $row[1] && '' !== $row[0] ) {
					$html = str_replace( '>' . $original . '<', '>' . $row[0] . '<', $html );
					unset( $dictionary[ $original ] );
				}
			}
			$space = '(?:\s|&nbsp;|\x{00A0})*';
			return (string) preg_replace_callback(
				'/(^|>)([^<]+)(?=<|$)/u',
				static function ( array $m ) use ( $dictionary, $space ): string {
					if ( ! preg_match( '/^(' . $space . ')(.*?)(' . $space . ')$/su', $m[2], $parts ) || '' === $parts[2] ) {
						return $m[0];
					}
					$row = $dictionary[ $parts[2] ] ?? null;
					if ( null === $row || 0 === $row[1] || '' === $row[0] ) {
						return $m[0];
					}
					return $m[1] . $parts[1] . $row[0] . $parts[3];
				},
				$html
			);
		}

		/**
		 * Runs a child command the way the real child does, in this process.
		 *
		 * @param string $command Command line after `wp`.
		 */
		public static function run_child( string $command ): object {
			self::$commands[] = $command;
			preg_match_all( "/'((?:[^']|'\\\\'')*)'/", $command, $m );
			$args = array_map( static fn( string $arg ): string => str_replace( "'\\''", "'", $arg ), $m[1] );
			$url  = '';
			foreach ( $args as $arg ) {
				if ( str_starts_with( $arg, '--url=' ) ) {
					$url = substr( $arg, 6 );
				}
			}
			$args = array_values( array_filter( $args, static fn( string $arg ): bool => ! str_starts_with( $arg, '--' ) ) );
			if ( array( 'cfpll-tpi-child', 'extract' ) === array_slice( $args, 0, 2 ) ) {
				$request        = json_decode( (string) file_get_contents( $args[2] ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				self::$in_child = true;
				try {
					file_put_contents( $args[3], (string) wp_json_encode( ( new Child() )->extract( (array) $request ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				} finally {
					self::$in_child = false;
				}
			}
			$render = array( 'cfpll-tpi-child', 'render' ) === array_slice( $args, 0, 2 ) ? array( 'tp', $args[2] ?? '' ) : null;
			$render = 'cfpll-tpi-render' === ( $args[0] ?? '' ) ? array( 'pll', $args[1] ?? '' ) : $render;
			if ( null !== $render && null !== self::$render && '' !== $render[1] ) {
				$result = call_user_func( self::$render, $render[0], $url );
				$page   = ( is_array( $result ) ? $result : array( 'html' => (string) $result ) ) + array(
					'status'   => 200,
					'location' => '',
					'html'     => '',
				);
				file_put_contents( $render[1], (string) wp_json_encode( $page ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
			return (object) array(
				'stdout'      => '',
				'stderr'      => '',
				'return_code' => 0,
			);
		}
	}
}

namespace {

	use CompanionForPolylang\Tests\Fixtures\TpImportExit;
	use CompanionForPolylang\Tests\Fixtures\TpImportFakes;

	if ( ! class_exists( 'WP_CLI', false ) ) {
		/**
		 * Fake WP-CLI.
		 */
		class WP_CLI {
			public static function line( $message = '' ): void {
				TpImportFakes::$lines[] = (string) $message;
			}
			public static function log( $message ): void {
				TpImportFakes::$lines[] = (string) $message;
			}
			public static function success( $message ): void {
				TpImportFakes::$lines[] = 'Success: ' . $message;
			}
			public static function warning( $message ): void {
				TpImportFakes::$lines[] = 'Warning: ' . $message;
			}
			public static function error( $message, $status = true ): void {
				TpImportFakes::$lines[] = 'Error: ' . $message;
				throw new TpImportExit( 'exit 1', 1 );
			}
			public static function halt( $code ): void {
				throw new TpImportExit( 'exit ' . (int) $code, (int) $code );
			}
			public static function runcommand( $command, $options = array() ) {
				return TpImportFakes::run_child( (string) $command );
			}
			public static function add_command( ...$args ): void {
			}
			public static function add_wp_hook( ...$args ): void {
			}
		}
	}

	if ( ! function_exists( 'trp_translate' ) ) {
		function trp_translate( $content, $language = null, $prevent_over_translation = true ) {
			if ( TpImportFakes::$child_only && ! TpImportFakes::$in_child ) {
				return (string) $content;
			}
			return TpImportFakes::translate( (string) $content, (string) $language );
		}
	}
}

namespace WP_CLI\Utils {

	if ( ! function_exists( 'WP_CLI\Utils\format_items' ) ) {
		function format_items( $format, $items, $fields ): void {
			\WP_CLI::line( implode( "\t", (array) $fields ) );
			foreach ( (array) $items as $item ) {
				\WP_CLI::line( implode( "\t", array_map( 'strval', (array) $item ) ) );
			}
		}
	}

	if ( ! function_exists( 'WP_CLI\Utils\proc_open_compat' ) ) {
		/**
		 * In-process stand-in for WP-CLI's process starter: tests that need a child use Spawner's test
		 * runner instead, so a real start reports failure.
		 *
		 * @param string|string[]           $cmd            Command.
		 * @param array<int, mixed>         $descriptorspec Descriptors.
		 * @param array<int, resource>      $pipes          Pipes.
		 * @param string|null               $cwd            Working directory.
		 * @param array<string,string>|null $env       Environment.
		 * @param array<string, mixed>|null $other_options Other options.
		 * @return resource|false
		 */
		function proc_open_compat( $cmd, $descriptorspec, &$pipes, $cwd = null, $env = null, $other_options = null ) {
			unset( $cmd, $descriptorspec, $cwd, $env, $other_options );
			$pipes = array();
			return false;
		}
	}
}
