<?php
/**
 * Importer Functions
 *
 * Public APIs to Import the sites.
 *
 * @author      Starter Pack
 * @category    Admin
 * @package     WP_Ultimo\Functions
 * @version     2.5.0
 */

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Imports a site into the network or as a main site.
 *
 * @since 2.5.0
 *
 * @param string $file_name The zip file name.
 * @param array  $options   The flags on what to import.
 * @param bool   $async     If we should generate the import file asynchronously.
 * @return \WP_Error|true
 */
function wu_exporter_import(string $file_name, array $options = [], bool $async = true) {

	if ($async) {
		$hash = wu_exporter_add_pending_import($file_name, $options, $async);

		if (is_wp_error($hash)) {
			return $hash;
		}
	} else {
		do_action_ref_array(
			'wu_import_site',
			[
				'file_name' => $file_name,
				'options'   => $options,
			],
			'site-import'
		);
	}

	return true;
}

/**
 * Imports a network bundle into the current multisite network.
 *
 * @since 2.5.0
 *
 * @param string $zip_path The network bundle zip file path.
 * @param array  $options  Import options.
 * @param bool   $async    If we should run the import asynchronously.
 * @return \WP_Error|true|array
 */
function wu_exporter_import_network(string $zip_path, array $options = [], bool $async = true) {

	$options['network_import'] = true;

	if ($async) {
		$hash = wu_exporter_add_pending_network_import($zip_path, $options);

		if (is_wp_error($hash)) {
			return $hash;
		}

		return true;
	}

	return \WP_Ultimo\Site_Exporter\Network_Importer::get_instance()->import($zip_path, $options);
}

/**
 * Adds a network import as pending.
 *
 * @since 2.5.0
 *
 * @param string $zip_path The network bundle zip file path.
 * @param array  $options  Import options.
 * @return string|\WP_Error
 */
function wu_exporter_add_pending_network_import(string $zip_path, array $options = []) {

	if (! file_exists($zip_path) || ! in_array(mime_content_type($zip_path), ['application/zip', 'application/x-gzip'], true)) {
		return new \WP_Error('invalid-type', __('File does not exists or it has an invalid mime-type.', 'ultimate-multisite'));
	}

	$base = [
		$zip_path,
		$options,
	];

	$hash = md5(serialize($base)); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize

	$base[] = $hash;

	wu_exporter_set_transient("wu_pending_network_import_{$hash}", $base, 2 * HOUR_IN_SECONDS);
	wu_exporter_schedule_import_cron('wu_import_network');

	return $hash;
}

/**
 * Adds a particular site import as pending.
 *
 * @since 2.5.0
 *
 * @param string $file_name The zip file name.
 * @param array  $options   The flags on what to import.
 * @param bool   $async     Reserved for future use.
 * @return string|\WP_Error
 */
function wu_exporter_add_pending_import(string $file_name, array $options = [], bool $async = false) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed

	if (! file_exists($file_name) || ! in_array(mime_content_type($file_name), ['application/zip', 'application/x-gzip'], true)) {
		return new \WP_Error('invalid-type', __('File does not exists or it has an invalid mime-type.', 'ultimate-multisite'));
	}

	$base = [
		$file_name,
		$options,
	];

	$hash = md5(serialize($base)); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize

	$base[] = $hash;

	if (! wu_exporter_save_import_recovery($hash, $base)) {
		return new \WP_Error('recovery-state-failed', __('The import could not be queued because its recovery state could not be saved.', 'ultimate-multisite'));
	}

	$transient_key = "wu_pending_site_import_{$hash}";
	$queued        = wu_exporter_set_transient($transient_key, $base, 2 * HOUR_IN_SECONDS);
	$stored        = is_multisite() ? get_site_transient($transient_key) : get_transient($transient_key);

	// An unchanged transient returns false even though the identical job remains queued.
	if (! $queued && $stored !== $base) {
		wu_exporter_delete_import_recovery($hash);

		return new \WP_Error('queue-state-failed', __('The import could not be queued.', 'ultimate-multisite'));
	}

	wu_exporter_schedule_import_cron('wu_import_site');

	return $hash;
}

/**
 * Get the path for an import recovery record outside the WordPress tables.
 *
 * @since n.e.x.t
 *
 * @param string $hash Import hash.
 * @return string|false
 */
function wu_exporter_get_import_recovery_path(string $hash) {

	if (1 !== preg_match('/^[a-f0-9]{32}$/', $hash)) {
		return false;
	}

	$directory = trailingslashit(wu_maybe_create_folder('wu-site-exports')) . 'import-recovery';

	if (! is_dir($directory) && ! wp_mkdir_p($directory)) {
		return false;
	}

	return trailingslashit($directory) . $hash . '.json';
}

/**
 * Save import recovery state in the protected exporter directory.
 *
 * @since n.e.x.t
 *
 * @param string $hash Import hash.
 * @param array  $state Pending import state.
 * @return bool
 */
function wu_exporter_save_import_recovery(string $hash, array $state): bool {

	$path = wu_exporter_get_import_recovery_path($hash);
	$json = wp_json_encode($state);

	if (false === $path || false === $json) {
		return false;
	}

	$temp_path = $path . '.tmp-' . wp_generate_password(8, false, false);
	$written   = file_put_contents($temp_path, $json, LOCK_EX); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Atomic recovery record independent of the database being replaced.

	// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic replacement keeps a complete recovery record on disk.
	if (false === $written || ! rename($temp_path, $path)) {
		if (is_file($temp_path)) {
			wp_delete_file($temp_path);
		}

		return false;
	}

	return true;
}

/**
 * Delete a durable import recovery record.
 *
 * @since n.e.x.t
 *
 * @param string $hash Import hash.
 * @return bool
 */
function wu_exporter_delete_import_recovery(string $hash): bool {

	$path = wu_exporter_get_import_recovery_path($hash);

	return false === $path || ! is_file($path) || wp_delete_file($path);
}

/**
 * Schedule an import cron hook if it is not already scheduled.
 *
 * @since 2.5.1
 *
 * @param string $hook The import cron hook to schedule.
 * @return bool
 */
function wu_exporter_schedule_import_cron(string $hook): bool {

	if (wp_next_scheduled($hook)) {
		return true;
	}

	return false !== wp_schedule_event(time() + 10, 'wu_site_every_minute', $hook);
}

/**
 * Get pending imports.
 *
 * @since 2.5.0
 * @return array
 */
function wu_exporter_get_pending_imports(): array {

	global $wpdb;

	if (is_multisite()) {
		$table = "{$wpdb->base_prefix}sitemeta";
		$like  = $wpdb->esc_like('_site_transient_wu_pending_site_import_') . '%';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is built from $wpdb->base_prefix, not user input.
		$query = $wpdb->prepare("SELECT meta_key, meta_value as options FROM {$table} WHERE meta_key LIKE %s", $like);
	} else {
		$table = "{$wpdb->base_prefix}options";
		$like  = $wpdb->esc_like('_transient_wu_pending_site_import_') . '%';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is built from $wpdb->base_prefix, not user input.
		$query = $wpdb->prepare("SELECT option_name, option_value as options FROM {$table} WHERE option_name LIKE %s", $like);
	}

	$results = $wpdb->get_results($query); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	$results = is_array($results) ? $results : [];

	$results = array_map(
		function ($item) {

			$item->options = maybe_unserialize($item->options);

			return $item;
		},
		$results
	);

	$pending = [];

	foreach ($results as $item) {
		$hash = $item->options[2] ?? '';

		if (is_string($hash) && 1 === preg_match('/^[a-f0-9]{32}$/', $hash)) {
			$pending[ $hash ] = $item;
		}
	}

	$recovery_directory = trailingslashit(wu_maybe_create_folder('wu-site-exports')) . 'import-recovery';
	$recovery_files     = is_dir($recovery_directory) ? glob(trailingslashit($recovery_directory) . '*.json') : [];

	foreach (is_array($recovery_files) ? $recovery_files : [] as $recovery_file) {
		$hash  = basename($recovery_file, '.json');
		$state = json_decode((string) file_get_contents($recovery_file), true); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local protected recovery record.

		if (1 !== preg_match('/^[a-f0-9]{32}$/', $hash) || ! is_array($state) || ($state[2] ?? '') !== $hash) {
			continue;
		}

		if (! empty($pending[ $hash ]->options[1]['error'])) {
			$state[1]['error'] = $pending[ $hash ]->options[1]['error'];
		}

		$item = new \stdClass();

		$item->options = $state;

		$pending[ $hash ] = $item;
	}

	return $pending;
}

/**
 * Get pending network imports.
 *
 * @since 2.5.0
 * @return array
 */
function wu_exporter_get_pending_network_imports(): array {

	global $wpdb;

	if (is_multisite()) {
		$table = "{$wpdb->base_prefix}sitemeta";
		$like  = $wpdb->esc_like('_site_transient_wu_pending_network_import_') . '%';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is built from $wpdb->base_prefix, not user input.
		$query = $wpdb->prepare("SELECT meta_key, meta_value as options FROM {$table} WHERE meta_key LIKE %s", $like);
	} else {
		$table = "{$wpdb->base_prefix}options";
		$like  = $wpdb->esc_like('_transient_wu_pending_network_import_') . '%';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is built from $wpdb->base_prefix, not user input.
		$query = $wpdb->prepare("SELECT option_name, option_value as options FROM {$table} WHERE option_name LIKE %s", $like);
	}

	$results = $wpdb->get_results($query); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared

	$results = array_map(
		function ($item) {

			$item->options = maybe_unserialize($item->options);

			return $item;
		},
		$results
	);

	return $results;
}

/**
 * Saves the time it took to import the zip.
 *
 * @since 2.5.0
 *
 * @param string $file The import filename.
 * @param float  $time The time it took.
 * @return bool
 */
function wu_exporter_save_import_time(string $file, float $time): bool {

	$times = wu_get_option('exporter_import_times', []);

	$times[ $file ] = $time;

	return wu_save_option('exporter_import_times', $times);
}

/**
 * Converts a file URL to a file path
 *
 * @since 2.5.0
 *
 * @param string $url The file URL.
 * @return string
 */
function wu_exporter_url_to_path(string $url): string {

	$path = str_replace(set_url_scheme(site_url('/'), 'https'), ABSPATH, set_url_scheme($url, 'https'));

	if (file_exists($path)) {
		return $path;
	}

	return get_attached_file(attachment_url_to_postid($url));
}

/**
 * Get the site from the new url.
 *
 * @since 2.5.0
 *
 * @param string $url The file url.
 * @return \WP_Site|object|false
 */
function wu_exporter_url_to_site(string $url) {

	$parsed = wp_parse_url($url);

	if (! isset($parsed['host'])) {
		return false;
	}

	$site = wu_exporter_maybe_get_site_by_path($parsed['host'], $parsed['path'] ?? '');

	return $site;
}

/**
 * Gets a site by domain and path.
 *
 * @since 2.5.0
 *
 * @param string $domain The site domain.
 * @param string $path   The site path.
 * @return \WP_Site|object|false
 */
function wu_exporter_maybe_get_site_by_path(string $domain, string $path) {

	if (is_multisite()) {
		return get_site_by_path($domain, $path);
	} else {
		return (object) [
			'blog_id' => 1,
		];
	}
}

// --------------------------------------------------------
// Backwards compatibility aliases for deprecated functions
// --------------------------------------------------------

/**
 * Deprecated: Use wu_exporter_import() instead.
 *
 * @deprecated 2.5.0
 *
 * @param string $file_name The zip file name.
 * @param array  $options   The flags on what to import.
 * @param bool   $async     If we should generate the import file asynchronously.
 * @return \WP_Error|true
 */
function wu_site_exporter_import(string $file_name, array $options = [], bool $async = true) {

	_deprecated_function(__FUNCTION__, '2.5.0', 'wu_exporter_import');

	return wu_exporter_import($file_name, $options, $async);
}

/**
 * Deprecated: Use wu_exporter_add_pending_import() instead.
 *
 * @deprecated 2.5.0
 *
 * @param string $file_name The zip file name.
 * @param array  $options   The flags on what to import.
 * @param bool   $async     If we should generate the import file asynchronously.
 * @return string|\WP_Error
 */
function wu_site_exporter_add_pending_import(string $file_name, array $options = [], bool $async = false) {

	_deprecated_function(__FUNCTION__, '2.5.0', 'wu_exporter_add_pending_import');

	return wu_exporter_add_pending_import($file_name, $options, $async);
}

/**
 * Deprecated: Use wu_exporter_get_pending_imports() instead.
 *
 * @deprecated 2.5.0
 * @return array
 */
function wu_site_exporter_get_pending_imports(): array {

	_deprecated_function(__FUNCTION__, '2.5.0', 'wu_exporter_get_pending_imports');

	return wu_exporter_get_pending_imports();
}

/**
 * Deprecated: Use wu_exporter_save_import_time() instead.
 *
 * @deprecated 2.5.0
 *
 * @param string $file The import filename.
 * @param float  $time The time it took.
 * @return bool
 */
function wu_site_exporter_save_import_time(string $file, float $time): bool {

	_deprecated_function(__FUNCTION__, '2.5.0', 'wu_exporter_save_import_time');

	return wu_exporter_save_import_time($file, $time);
}

/**
 * Deprecated: Use wu_exporter_url_to_path() instead.
 *
 * @deprecated 2.5.0
 *
 * @param string $url The file URL.
 * @return string
 */
function wu_site_exporter_url_to_path(string $url): string {

	_deprecated_function(__FUNCTION__, '2.5.0', 'wu_exporter_url_to_path');

	return wu_exporter_url_to_path($url);
}

/**
 * Deprecated: Use wu_exporter_url_to_site() instead.
 *
 * @deprecated 2.5.0
 *
 * @param string $url The file url.
 * @return \WP_Site|object|false
 */
function wu_site_exporter_url_to_site(string $url) {

	_deprecated_function(__FUNCTION__, '2.5.0', 'wu_exporter_url_to_site');

	return wu_exporter_url_to_site($url);
}

/**
 * Deprecated: Use wu_exporter_maybe_get_site_by_path() instead.
 *
 * @deprecated 2.5.0
 *
 * @param string $domain The site domain.
 * @param string $path   The site path.
 * @return \WP_Site|object|false
 */
function wp_ultimo_site_exporter_maybe_get_site_by_path(string $domain, string $path) {

	return wu_exporter_maybe_get_site_by_path($domain, $path);
}
