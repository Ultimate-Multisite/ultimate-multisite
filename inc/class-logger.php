<?php
/**
 * Ultimate Multisite Logger
 *
 * Log string messages to a file with a timestamp. Useful for debugging.
 *
 * @package WP_Ultimo
 * @subpackage Logger
 * @since 2.0.0
 */

namespace WP_Ultimo;

// Exit if accessed directly
defined('ABSPATH') || exit;

use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;

/**
 * Ultimate Multisite Logger
 *
 * @since 2.0.0
 */
class Logger extends AbstractLogger {

	use \WP_Ultimo\Traits\Singleton;

	/**
	 * Site option that stores the latest error-level log entry.
	 *
	 * @since 2.14.3
	 * @var string
	 */
	private const RECENT_ERROR_OPTION = 'wu_recent_error_log_entry';

	/**
	 * How long an error log entry should be considered recent.
	 *
	 * @since 2.14.3
	 * @var int
	 */
	private const RECENT_ERROR_TTL = DAY_IN_SECONDS;

	/**
	 * Maximum portable filename length in bytes.
	 *
	 * @since n.e.x.t
	 * @var int
	 */
	private const MAX_FILENAME_LENGTH = 255;

	/**
	 * Whether legacy logs were migrated during this request.
	 *
	 * @since n.e.x.t
	 * @var bool
	 */
	private static $legacy_logs_migrated = false;

	/**
	 * Holds the log file path.
	 *
	 * @since 2.1
	 * @var string
	 */
	protected $log_file = '';

	/**
	 * Returns the logs folder
	 *
	 * @return string
	 */
	public static function get_logs_folder() {

		$logs_folder = wu_maybe_create_folder('wu-logs');

		if ( ! self::$legacy_logs_migrated) {
			self::$legacy_logs_migrated = true;
			self::migrate_legacy_logs($logs_folder);
		}

		return $logs_folder;
	}

	/**
	 * Migrates predictable log file names already present in the logs folder.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $logs_folder Absolute logs folder path.
	 * @return void
	 */
	private static function migrate_legacy_logs(string $logs_folder): void {

		foreach (self::list_log_files($logs_folder) as $file_name) {
			$legacy_log_file = $logs_folder . $file_name;
			$handle          = basename($file_name, '.log');

			if (self::is_protected_log_name($handle)) {
				continue;
			}

			$protected_handle = sanitize_file_name($handle);
			$log_file         = $logs_folder . self::get_protected_log_filename($protected_handle, self::get_handle_hash($protected_handle));

			if ( ! file_exists($log_file)) {
				$log_file = self::find_protected_log_file($logs_folder, $protected_handle) ?: $log_file;
			}

			self::migrate_log_file($legacy_log_file, $log_file);
		}
	}

	/**
	 * Moves one legacy log to its protected path.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $legacy_log_file Predictable legacy path.
	 * @param string $log_file Protected destination path.
	 * @return bool Whether the legacy file is absent after migration.
	 */
	private static function migrate_log_file(string $legacy_log_file, string $log_file): bool {

		if ( ! file_exists($legacy_log_file)) {
			return true;
		}

		$source = @fopen($legacy_log_file, 'r'); // phpcs:ignore

		if ( ! $source || ! flock($source, LOCK_EX)) {
			$source && fclose($source); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return ! file_exists($legacy_log_file);
		}

		// A concurrent request may have migrated the file while we waited for the lock.
		clearstatcache(true, $legacy_log_file);
		$source_stat = fstat($source);
		$path_stat   = file_exists($legacy_log_file) ? @stat($legacy_log_file) : false; // phpcs:ignore

		if ( ! $source_stat || ! $path_stat || $source_stat['ino'] !== $path_stat['ino'] || $source_stat['dev'] !== $path_stat['dev']) {
			flock($source, LOCK_UN);
			fclose($source); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return ! file_exists($legacy_log_file);
		}

		$destination_created = ! file_exists($log_file);
		$destination = @fopen($log_file, 'c+'); // phpcs:ignore

		if ( ! $destination || ! flock($destination, LOCK_EX) || 0 !== fseek($destination, 0, SEEK_END)) {
			$destination && fclose($destination); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			flock($source, LOCK_UN);
			fclose($source); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return false;
		}

		// Never leave the merged log readable by more accounts than either file was,
		// but keep it writable by its owner so new entries are not lost.
		$destination_stat = fstat($destination);
		$source_mode      = $source_stat['mode'] & 0777;
		$destination_mode = $destination_stat['mode'] & 0777;
		$merged_mode      = ($destination_created ? $source_mode : $source_mode & $destination_mode) | 0600;

		// Group permissions only carry over when both files belong to the same group.
		if ($source_stat['gid'] !== $destination_stat['gid']) {
			$merged_mode &= ~0070;
		}

		if ($merged_mode !== $destination_mode && ! @chmod($log_file, $merged_mode)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod
			flock($destination, LOCK_UN);
			fclose($destination); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			$destination_created && wp_delete_file($log_file);
			flock($source, LOCK_UN);
			fclose($source); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return false;
		}

		$original_size = ftell($destination);
		$complete      = true;

		// Stream in bounded chunks to avoid loading large logs into memory.
		while ( ! feof($source)) {
			$chunk = fread($source, 8192); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread

			if (false === $chunk) {
				$complete = false;
				break;
			}

			$offset     = 0;
			$chunk_size = strlen($chunk);

			while ($offset < $chunk_size) {
				$result = fwrite($destination, substr($chunk, $offset)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

				if (false === $result || 0 === $result) {
					$complete = false;
					break 2;
				}

				$offset += $result;
			}
		}

		if ($complete && fflush($destination)) {
			wp_delete_file($legacy_log_file);
		}

		if (file_exists($legacy_log_file) && false !== $original_size) {
			ftruncate($destination, $original_size);
			fflush($destination);
		}

		flock($destination, LOCK_UN);
		fclose($destination); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		flock($source, LOCK_UN);
		fclose($source); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return ! file_exists($legacy_log_file);
	}

	/**
	 * Finds an existing protected file for a handle.
	 *
	 * Reusing an existing random suffix keeps historical logs readable after
	 * WordPress salts change.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $logs_folder Absolute logs folder path.
	 * @param string $handle Sanitized log handle.
	 * @return string|false
	 */
	private static function find_protected_log_file(string $logs_folder, string $handle) {

		$prefix = substr(self::get_protected_log_filename($handle, str_repeat('0', 32)), 0, -36);

		foreach (self::list_log_files($logs_folder) as $file_name) {
			if (preg_match('/^' . preg_quote($prefix, '/') . '[a-f0-9]{32}\.log$/', $file_name)) {
				return $logs_folder . $file_name;
			}
		}

		return false;
	}

	/**
	 * Lists the log file names in the logs folder, sorted by name.
	 *
	 * Avoids glob(), which reads brackets in the folder path as a pattern.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $logs_folder Absolute logs folder path.
	 * @return string[]
	 */
	private static function list_log_files(string $logs_folder): array {

		$file_names = is_dir($logs_folder) ? scandir($logs_folder) : false;

		return array_filter(
			$file_names ?: [],
			static fn(string $file_name): bool => '.' !== $file_name[0] && '.log' === substr($file_name, -4)
		);
	}

	/**
	 * Whether a log name, without its extension, already carries a protected suffix.
	 *
	 * Handles are sanitized, which collapses repeated dashes, so the double dash
	 * tells our suffix apart from a legacy handle that ends in a hash.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $name Log file name without the .log extension.
	 * @return bool
	 */
	public static function is_protected_log_name(string $name): bool {

		return 1 === preg_match('/--[a-f0-9]{32}$/', $name);
	}

	/**
	 * Returns a protected filename bounded for common filesystems.
	 *
	 * A handle that has to be shortened keeps a digest of its full value, so
	 * long handles with the same beginning never share a file.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $handle Sanitized log handle.
	 * @param string $hash Unguessable suffix derived from the full handle.
	 * @return string
	 */
	private static function get_protected_log_filename(string $handle, string $hash): string {

		$max_handle_length = self::MAX_FILENAME_LENGTH - strlen($hash) - strlen('--.log');

		// Only shortened names use the full length, so they never match a complete handle.
		if (strlen($handle) >= $max_handle_length) {
			$digest = '-' . md5($handle);
			$handle = substr($handle, 0, $max_handle_length - strlen($digest)) . $digest;
		}

		return $handle . '--' . $hash . '.log';
	}

	/**
	 * Returns the unguessable suffix for a log handle.
	 *
	 * Logging can run before pluggable functions load; a random suffix is used
	 * then, and later lookups reuse whichever protected file exists.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $handle Sanitized log handle.
	 * @return string
	 */
	private static function get_handle_hash(string $handle): string {

		if (function_exists('wp_hash')) {
			return wp_hash($handle);
		}

		return bin2hex(random_bytes(16));
	}

	/**
	 * Returns the protected path for a log handle.
	 *
	 * Existing predictable log files are migrated the first time their handle is
	 * used. The hash prevents direct web requests from guessing log file names on
	 * servers that do not honor .htaccess files.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $handle Name of the log file.
	 * @param bool   $for_writing Whether the path will receive a new log entry.
	 * @return string
	 */
	public static function get_log_file($handle, $for_writing = false) {

		$handle          = sanitize_file_name((string) $handle);
		$logs_folder     = self::get_logs_folder();
		$legacy_log_file = $logs_folder . $handle . '.log';
		$log_file        = $logs_folder . self::get_protected_log_filename($handle, self::get_handle_hash($handle));
		$existing_file   = self::find_protected_log_file($logs_folder, $handle);

		if ( ! file_exists($log_file) && $existing_file) {
			$log_file = $existing_file;
		}

		$migrated = self::migrate_log_file($legacy_log_file, $log_file);

		if ( ! $migrated && ! $for_writing && file_exists($legacy_log_file)) {
			return $legacy_log_file;
		}

		return $log_file;
	}

	/**
	 * Add a log entry to chosen file.
	 *
	 * @param string           $handle Name of the log file to write to.
	 * @param string|\WP_Error $message Log message to write.
	 * @param string           $log_level Log level to write.
	 */
	public static function add($handle, $message, $log_level = LogLevel::INFO): void {

		$allowed_log_level = wu_get_setting('error_logging_level', 'default');

		if ('disabled' === $allowed_log_level) {
			return;
		}

		if ('default' === $allowed_log_level) {
			/**
			 * Get from default php reporting level
			 *
			 * Here we are converting the PHP error reporting level to the PSR-3 log level.
			 */
			$reporting_level = error_reporting(); // phpcs:ignore WordPress.PHP

			$psr_log_levels = [
				E_ERROR             => LogLevel::ERROR,
				E_WARNING           => LogLevel::WARNING,
				E_PARSE             => LogLevel::ERROR,
				E_NOTICE            => LogLevel::NOTICE,
				E_CORE_ERROR        => LogLevel::CRITICAL,
				E_CORE_WARNING      => LogLevel::WARNING,
				E_COMPILE_ERROR     => LogLevel::ALERT,
				E_COMPILE_WARNING   => LogLevel::WARNING,
				E_USER_ERROR        => LogLevel::ERROR,
				E_USER_WARNING      => LogLevel::WARNING,
				E_USER_NOTICE       => LogLevel::NOTICE,
				E_RECOVERABLE_ERROR => LogLevel::ERROR,
				E_DEPRECATED        => LogLevel::NOTICE,
				E_USER_DEPRECATED   => LogLevel::NOTICE,
			];

			$current_log_levels = [];

			foreach ($psr_log_levels as $php_level => $psr_level) {
				if ($reporting_level & $php_level) {
					$current_log_levels[] = $psr_level;
				}
			}

			if ( ! in_array($log_level, $current_log_levels, true) && ($reporting_level & ~E_ALL)) {
				return;
			}
		} elseif ('errors' === $allowed_log_level && LogLevel::ERROR !== $log_level && LogLevel::CRITICAL !== $log_level) {
			return;
		}

		$instance = self::get_instance();

		$instance->set_log_file(self::get_log_file($handle, true));

		if (is_wp_error($message)) {
			$message = $message->get_error_message();
		}

		$instance->log($log_level, $message);

		self::maybe_store_recent_error($handle, (string) $message, $log_level);

		do_action('wu_log_add', $handle, $message, $log_level);
	}

	/**
	 * Stores the latest error-level log entry for admin notices.
	 *
	 * @since 2.14.3
	 *
	 * @param string $handle    Name of the log file written to.
	 * @param string $message   Log message written.
	 * @param string $log_level PSR-3 log level.
	 * @return void
	 */
	private static function maybe_store_recent_error(string $handle, string $message, string $log_level): void {

		if ( ! in_array($log_level, [LogLevel::EMERGENCY, LogLevel::ALERT, LogLevel::CRITICAL, LogLevel::ERROR], true)) {
			return;
		}

		$message = wp_strip_all_tags($message);

		update_site_option(
			self::RECENT_ERROR_OPTION,
			[
				'handle'    => sanitize_file_name($handle),
				'file'      => basename(self::get_log_file($handle, true)),
				'message'   => substr($message, 0, 300),
				'level'     => $log_level,
				'timestamp' => time(),
			]
		);
	}

	/**
	 * Returns the latest recent error-level log entry.
	 *
	 * @since 2.14.3
	 *
	 * @return array|false Latest error entry, or false when none is recent.
	 */
	public static function get_recent_error() {

		$entry = get_site_option(self::RECENT_ERROR_OPTION, false);

		if ( ! is_array($entry) || empty($entry['timestamp'])) {
			return false;
		}

		if ((int) $entry['timestamp'] < time() - self::RECENT_ERROR_TTL) {
			return false;
		}

		return $entry;
	}

	/**
	 * Get the log contents
	 *
	 * @since  1.6.0
	 *
	 * @param  string  $handle File name to read.
	 * @param  integer $lines Number of lines to retrieve, defaults to 10.
	 * @return array
	 */
	public static function read_lines($handle, $lines = 10) {

		$all_lines = [];

		foreach (self::get_readable_log_files($handle) as $file) {
			// read file
			$content = file_get_contents($file); // phpcs:ignore WordPress.WP.AlternativeFunctions

			// split into lines
			$arr_content = explode(PHP_EOL, $content);

			// remove last line if empty
			if (empty(end($arr_content))) {
				array_pop($arr_content);
			}

			$all_lines = array_merge($all_lines, $arr_content);
		}

		// return last lines
		return array_slice($all_lines, -$lines);
	}

	/**
	 * Returns the existing files holding a handle's entries, oldest first.
	 *
	 * There are two only while a legacy file cannot be migrated: the legacy
	 * file, and the protected file that receives new entries.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $handle Name of the log file.
	 * @return string[]
	 */
	private static function get_readable_log_files($handle): array {

		return array_filter(array_unique([self::get_log_file($handle), self::get_log_file($handle, true)]), 'file_exists');
	}

	/**
	 * Clear entries from chosen file.
	 *
	 * @param mixed $handle Name of the log file to clear.
	 */
	public static function clear($handle): void {

		foreach (self::get_readable_log_files($handle) as $file) {
			@unlink($file); // phpcs:ignore
		}

		do_action('wu_log_clear', $handle);
	}

	/**
	 * Takes a callable as a parameter and logs how much time it took to execute it.
	 *
	 * @since 2.0.0
	 *
	 * @param string   $handle Name of the log file to write to.
	 * @param string   $message  Log message to write.
	 * @param callable $callback Function to track the execution time.
	 * @return array
	 */
	public static function track_time($handle, $message, $callback) {

		$start = microtime(true);

		$return = call_user_func($callback);

		$time_elapsed = microtime(true) - $start;

		// translators: the placeholder %s will be replaced by the time in seconds (float).
		$message .= ' - ' . sprintf(__('This action took %s seconds.', 'ultimate-multisite'), $time_elapsed);

		self::add($handle, $message);

		return $return;
	}

	/**
	 * Set the log file path.
	 *
	 * @since 2.1
	 *
	 * @param string $log_file The log file path.
	 */
	public function set_log_file($log_file): void {

		$this->log_file = $log_file;
	}

	/**
	 * Logs with an arbitrary level.
	 *
	 * @since 2.1
	 *
	 * @param mixed   $level   The log level.
	 * @param string  $message The message to log.
	 * @param mixed[] $context The context.
	 *
	 * @return void
	 */
	public function log($level, $message, array $context = []): void {

		if ( ! $this->is_valid_log_level($level) ) {
			return;
		}

		$formatted_message = $this->format_message($level, $message, $context);

		$this->write_to_file($formatted_message);
	}

	/**
	 * Check if the log level is valid.
	 *
	 * @since 2.1
	 *
	 * @param string $level The log level to check.
	 */
	protected function is_valid_log_level($level): bool {

		$valid_log_levels = [
			LogLevel::EMERGENCY,
			LogLevel::ALERT,
			LogLevel::CRITICAL,
			LogLevel::ERROR,
			LogLevel::WARNING,
			LogLevel::NOTICE,
			LogLevel::INFO,
			LogLevel::DEBUG,
		];

		return in_array($level, $valid_log_levels, true);
	}

	/**
	 * Format the message to be logged.
	 *
	 * @since 2.1
	 *
	 * @param string $level The log level.
	 * @param string $message The message to log.
	 * @param array  $context The context of the message.
	 * @return string
	 */
	protected function format_message($level, $message, $context = []) {

		$date = new \DateTime();

		$formatted_message = sprintf(
			'[%s] [%s] %s' . PHP_EOL,
			$date->format('Y-m-d H:i:s'),
			strtoupper($level),
			$message
		);

		return $formatted_message;
	}

	/**
	 * Write the message to the log file.
	 *
	 * @since 2.1
	 *
	 * @param string $message The message to log.
	 * @return void
	 */
	protected function write_to_file($message) {

		if ( ! file_exists($this->log_file)) {
			touch($this->log_file); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}

		if ( ! is_writable($this->log_file)) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			return;
		}

		file_put_contents($this->log_file, $message, FILE_APPEND | LOCK_EX); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}
}
