<?php
/**
 * The part of WP-CLI the plugin uses, declared for static analysis only. WP-CLI provides the
 * real classes when the commands run; PHPStan reads this file through scanFiles.
 *
 * @package WrittenByHuman
 */

namespace {

	/**
	 * WP-CLI's command and output API.
	 */
	class WP_CLI {

		/**
		 * Registers a command.
		 *
		 * @param string                 $name     Command name.
		 * @param callable|object|string $callback Handler.
		 * @param array<string, mixed>   $args     Options.
		 */
		public static function add_command( string $name, $callback, array $args = array() ): bool {
			return true;
		}

		/**
		 * Prints a line.
		 *
		 * @param string $message Message.
		 */
		public static function log( string $message ): void {
		}

		/**
		 * Prints a line to standard output, also with --quiet.
		 *
		 * @param string $message Message.
		 */
		public static function line( string $message = '' ): void {
		}

		/**
		 * Prints a success line.
		 *
		 * @param string $message Message.
		 */
		public static function success( string $message ): void {
		}

		/**
		 * Prints a warning line.
		 *
		 * @param string $message Message.
		 */
		public static function warning( string $message ): void {
		}

		/**
		 * Prints an error and stops.
		 *
		 * @param string   $message Message.
		 * @param bool|int $exit    Exit code, or true for 1.
		 */
		public static function error( string $message, bool|int $exit = true ): never {
			exit( 1 );
		}
	}
}

namespace WP_CLI\Utils {

	/**
	 * Prints items as a table, CSV, JSON and so on.
	 *
	 * @param string                    $format Format.
	 * @param array<array<mixed>>       $items  Rows.
	 * @param list<string>|string       $fields Columns.
	 */
	function format_items( string $format, array $items, array|string $fields ): void {
	}
}
