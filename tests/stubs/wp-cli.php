<?php
/**
 * The parts of WP-CLI 3.0 that Companion calls, for PHPStan. Not loaded at runtime: WP-CLI defines them
 * when a command runs.
 *
 * @package CompanionForPolylang
 */

// phpcs:disable

namespace {

/**
 * WP-CLI's static API.
 */
class WP_CLI {

	/**
	 * Registers a command.
	 *
	 * @param string               $name     Command name, such as `cfpll tp-import`.
	 * @param callable|object|string $callable Command class, instance or callable.
	 * @param array<string, mixed> $args     Registration arguments.
	 */
	public static function add_command( $name, $callable, $args = array() ): bool {
		return true;
	}

	/**
	 * Runs a callback at a point of WP-CLI's run, such as `after_wp_load`.
	 *
	 * @param string   $when     Hook name.
	 * @param callable $callback Callback.
	 */
	public static function add_hook( $when, $callback ): void {
	}

	/**
	 * Adds a WordPress hook before WordPress is loaded.
	 *
	 * @param string   $tag             Hook name.
	 * @param callable $function_to_add Callback.
	 * @param int      $priority        Priority.
	 * @param int      $accepted_args   Arguments.
	 */
	public static function add_wp_hook( $tag, $function_to_add, $priority = 10, $accepted_args = 1 ): bool {
		return true;
	}

	/**
	 * Runs a WP-CLI command, here or in a new process.
	 *
	 * @param string               $command Command and arguments.
	 * @param array<string, mixed> $options `launch`, `exit_error`, `return` (`stdout`, `stderr`, `return_code`, `all`), `parse`.
	 * @return mixed With `return` => `all`, an object with `stdout`, `stderr` and `return_code`.
	 */
	public static function runcommand( $command, $options = array() ) {
		return null;
	}

	/**
	 * Prints a line.
	 *
	 * @param string $message Message.
	 */
	public static function line( $message = '' ): void {
	}

	/**
	 * Prints a message unless `--quiet`.
	 *
	 * @param string $message Message.
	 */
	public static function log( $message ): void {
	}

	/**
	 * Prints a success message.
	 *
	 * @param string $message Message.
	 */
	public static function success( $message ): void {
	}

	/**
	 * Prints a warning.
	 *
	 * @param string $message Message.
	 */
	public static function warning( $message ): void {
	}

	/**
	 * Prints an error and exits with status 1. Companion never passes `$exit` false.
	 *
	 * @param string|\WP_Error $message Message.
	 * @param bool|int         $exit    Exit status.
	 * @return never
	 */
	public static function error( $message, $exit = true ) {
		exit( 1 );
	}

	/**
	 * Exits with a status.
	 *
	 * @param int $return_code Exit status.
	 * @return never
	 */
	public static function halt( $return_code ) {
		exit( (int) $return_code );
	}
}

}

namespace WP_CLI\Utils {

/**
 * Prints items as a table, JSON, CSV or YAML.
 *
 * @param string                           $format Format.
 * @param array<int, array<string, mixed>> $items  Rows.
 * @param string[]|string                  $fields Columns.
 */
function format_items( $format, $items, $fields ): void {
}

/**
 * A flag's value from the associative arguments.
 *
 * @param array<string, mixed> $assoc_args Arguments.
 * @param string               $flag       Flag.
 * @param mixed                $default    Default.
 * @return mixed
 */
function get_flag_value( $assoc_args, $flag, $default = null ) {
	return $default;
}

/**
 * Windows-compatible proc_open() wrapper, provided by WP-CLI. Returns a process resource or false.
 *
 * @param string|string[]      $cmd            Command.
 * @param array<int, mixed>    $descriptorspec Descriptor specification.
 * @param array<int, resource> $pipes          Pipes, filled by reference.
 * @param string|null          $cwd            Working directory.
 * @param array<string,string>|null $env       Environment.
 * @param array<string, mixed>|null $other_options Other options.
 * @return resource|false
 */
function proc_open_compat( $cmd, $descriptorspec, &$pipes, $cwd = null, $env = null, $other_options = null ) {
	return false;
}

}
