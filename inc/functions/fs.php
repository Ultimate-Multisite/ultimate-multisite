<?php
/**
 * File System Functions
 *
 * @package WP_Ultimo\Functions
 * @since   2.0.11
 */

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Invalidates PHP's filesystem and opcode caches for a file.
 *
 * Hosts can configure OPcache to wait several minutes before checking file
 * timestamps. Explicit invalidation ensures configuration changes are visible
 * to the next request without flushing unrelated cached scripts.
 *
 * @since 2.17.3
 *
 * @param string $file_path Absolute path to the updated file.
 * @return bool Whether OPcache invalidated the cached script.
 */
function wu_invalidate_opcode_cache($file_path) {

	clearstatcache(true, $file_path);

	if ( ! function_exists('opcache_invalidate')) {
		return false;
	}

	$invalidated       = opcache_invalidate($file_path, true);
	$enabled_directive = in_array(PHP_SAPI, ['cli', 'phpdbg'], true) ? 'opcache.enable_cli' : 'opcache.enable';
	$opcache_enabled   = filter_var(ini_get($enabled_directive), FILTER_VALIDATE_BOOLEAN);

	if ( ! $invalidated && $opcache_enabled && function_exists('wu_log_add')) {
		wu_log_add(
			'opcache',
			sprintf(
				/* translators: %s is a file name. */
				__('OPcache could not invalidate the updated file: %s', 'ultimate-multisite'),
				basename($file_path)
			),
			\Psr\Log\LogLevel::WARNING
		);
	}

	return $invalidated;
}

/**
 * Returns the main site uploads dir array from WordPress.
 *
 * @since 2.0.11
 * @return array
 */
function wu_get_main_site_upload_dir() {

	global $current_site;

	$should_restore = false;

	if (is_multisite()) {
		if (empty($current_site->id)) {
			$current_site->id = 1;
		}

		if (empty($current_site->site_id)) {
			$current_site->site_id = $current_site->id;
		}

		if (empty($current_site->blog_id)) {
			$current_site->blog_id = get_current_blog_id();
		}

		if ( ! isset($current_site->path)) {
			$current_site->path = '/';
		}

		if ( ! isset($current_site->cookie_domain)) {
			$current_site->cookie_domain = $current_site->domain ?? '';
		}

		$main_site_id = (int) $current_site->blog_id;

		switch_to_blog($main_site_id);
		$should_restore = true;
	}

	if ( ! defined('WP_CONTENT_URL')) {
		define('WP_CONTENT_URL', get_option('siteurl') . '/wp-content');
	}

	$uploads = wp_upload_dir(null, false);

	if ($should_restore) {
		restore_current_blog();
	}

	return $uploads;
}

/**
 * Creates a Ultimate Multisite folder inside the uploads folder - if needed - and return its path.
 *
 * @since 2.0.11
 *
 * @param string $folder Name of the folder.
 * @param string ...$path Additional path segments to be attached to the folder path.
 * @return string The path to the folder
 */
function wu_maybe_create_folder($folder, ...$path) {

	$uploads = wu_get_main_site_upload_dir();

	$folder_path = trailingslashit($uploads['basedir'] . '/' . $folder);

	/*
	 * Checks if the folder exists.
	 */
	if ( ! file_exists($folder_path)) {

		// Creates the Folder
		wp_mkdir_p($folder_path);
	}

	// Protects the folder on Apache 2.2 and 2.4 when .htaccess is enabled.
	$htaccess         = $folder_path . '.htaccess';
	$htaccess_content = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";

	if (is_dir($folder_path) && ( ! file_exists($htaccess) || @file_get_contents($htaccess) !== $htaccess_content)) { // phpcs:ignore
		// random_bytes() instead of wp_generate_password(): this can run before pluggable functions load.
		$temp_file = $folder_path . '.htaccess.' . bin2hex(random_bytes(6)) . '.tmp';
		$fp        = @fopen($temp_file, 'w'); // phpcs:ignore

		if ($fp) {
			$written = @fwrite($fp, $htaccess_content); // phpcs:ignore
			$flushed = @fflush($fp); // phpcs:ignore
			@fclose($fp); // phpcs:ignore

			if (strlen($htaccess_content) === $written && $flushed && @rename($temp_file, $htaccess)) { // phpcs:ignore
				$temp_file = '';
			}
		}

		if ($temp_file && file_exists($temp_file)) {
			wp_delete_file($temp_file);
		}
	}

	// Creates index
	$index = $folder_path . 'index.html';

	if ( ! file_exists($index)) {
		$fp = @fopen($index, 'w'); // phpcs:ignore

		if ($fp) {
			@fwrite($fp, ''); // phpcs:ignore
			@fclose($fp); // phpcs:ignore
		}
	}

	return $folder_path . implode('/', $path);
}

/**
 * Gets the URL for the folders created with maybe_create_folder().
 *
 * @see wu_maybe_create_folder()
 * @since 2.0.0
 *
 * @param string $folder The name of the folder.
 * @return string
 */
function wu_get_folder_url($folder) {

	$uploads = wu_get_main_site_upload_dir();

	$folder_url = trailingslashit($uploads['baseurl'] . '/' . $folder);

	return set_url_scheme($folder_url);
}
