<?php
/**
 * Exposes the public API to handle site duplication.
 *
 * @package WP_Ultimo
 * @subpackage Helper
 * @since 2.0.0
 */

namespace WP_Ultimo\Helpers;

use Psr\Log\LogLevel;

// Exit if accessed directly
defined('ABSPATH') || exit;

require_once WP_ULTIMO_PLUGIN_DIR . '/inc/duplication/duplicate.php';

if ( ! defined('MUCD_PRIMARY_SITE_ID')) {
	define('MUCD_PRIMARY_SITE_ID', get_current_network_id()); // phpcs:ignore
}
if ( ! defined('MUCD_NETWORK_PAGE_DUPLICATE_COPY_FILE_ERROR')) {
	// translators: %s the file path that failed.
	define('MUCD_NETWORK_PAGE_DUPLICATE_COPY_FILE_ERROR', __('Failed to copy files : check permissions on <strong>%s</strong>', 'ultimate-multisite')); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
}
if ( ! defined('MUCD_NETWORK_PAGE_DUPLICATE_VIEW_LOG')) {
	define('MUCD_NETWORK_PAGE_DUPLICATE_VIEW_LOG', __('View log', 'ultimate-multisite')); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
}
if ( ! defined('MUCD_MAX_NUMBER_OF_SITE')) {
	define('MUCD_MAX_NUMBER_OF_SITE', 5000); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
}

/**
 * Exposes the public API to handle site duplication.
 *
 * The decision to create a buffer interface (this file), as the API layer
 * for the duplication functions is simple: it allows us to swith the duplication
 * component used without breaking backwards-compatibility in the future.
 *
 * @since 2.0.0
 */
class Site_Duplicator {

	/** Host-owned clone state, never inherited from a template. */
	public const CLONE_STATUS_META = 'wu_clone_status';

	/** Timestamp recording when a clone entered its copying state. */
	private const CLONE_STATUS_STARTED_AT_META = 'wu_clone_status_started_at';

	/** Seconds a clone may remain in copying before it is considered failed. */
	private const CLONE_STATUS_TIMEOUT = 300;

	/**
	 * Options that identify one site and must not be inherited from a template.
	 *
	 * Each is removed from the clone rather than blanked: the owning plugin
	 * creates a fresh value when it first needs one, while an empty value could
	 * be matched by an empty request parameter.
	 *
	 * - woocommerce_share_key: random key behind WooCommerce's "Coming soon"
	 *   private link. WooCommerce compares it with a strict equality, so a key
	 *   shared by clones lets one store's link open every other clone.
	 */
	private const CLONE_EXCLUDED_OPTIONS = [
		'woocommerce_share_key',
	];

	/**
	 * Non-fatal database-copy errors of the last clone, keyed by table name.
	 * The wu_clone_ prefix keeps it destination-owned: never copied from a template.
	 */
	public const CLONE_WARNINGS_META = 'wu_clone_warnings';

	/** Destination URLs retained outside the copied options table until success. */
	private const CLONE_DESTINATION_URLS_META = 'wu_clone_destination_urls';

	/**
	 * Get the clone status and expire interrupted copying operations.
	 *
	 * @param int $site_id Destination blog ID.
	 * @return string Clone status.
	 */
	public static function get_clone_status($site_id) {
		$status = (string) get_site_meta($site_id, self::CLONE_STATUS_META, true);

		if ('copying' === $status) {
			$started_at = (int) get_site_meta($site_id, self::CLONE_STATUS_STARTED_AT_META, true);
			if (0 === $started_at || time() - $started_at >= self::CLONE_STATUS_TIMEOUT) {
				self::set_clone_status($site_id, 'failed');
				return 'failed';
			}
		}

		return $status;
	}

	/**
	 * Determine whether the clone has reached a terminal failure state.
	 *
	 * @param int $site_id Destination blog ID.
	 * @return bool Whether the clone failed.
	 */
	public static function is_clone_failed($site_id) {
		return 'failed' === self::get_clone_status($site_id);
	}

	/**
	 * Check native cloning and storage readiness without a plugin-specific marker.
	 *
	 * @param int $site_id Destination blog ID.
	 * @return bool Whether the site can receive its customer handoff.
	 */
	public static function is_site_ready($site_id) {
		$site = get_site($site_id);
		if ( ! $site || $site->archived || $site->spam || $site->deleted) {
			return false;
		}

		$status = self::get_clone_status($site_id);
		if ('complete' !== $status && ('' !== $status || get_site_meta($site_id, 'wu_template_id', true))) {
			return false;
		}

		/** Storage providers may defer readiness until the completed clone is synchronized. */
		return (bool) apply_filters('wu_site_clone_ready', true, (int) $site_id);
	}

	/**
	 * Persist clone state and retain a timeout marker while copying.
	 *
	 * @param int    $site_id Destination blog ID.
	 * @param string $status Clone status.
	 * @return void
	 */
	private static function set_clone_status($site_id, $status): void {
		if ('copying' === $status) {
			update_site_meta($site_id, self::CLONE_STATUS_STARTED_AT_META, time());
			update_site_meta($site_id, self::CLONE_STATUS_META, $status);
			return;
		}

		update_site_meta($site_id, self::CLONE_STATUS_META, $status);
		delete_site_meta($site_id, self::CLONE_STATUS_STARTED_AT_META);
	}

	/**
	 * Non-fatal database-copy errors recorded by the last clone of a site.
	 *
	 * The clone completed, but these tables may be missing or incomplete.
	 *
	 * @since 2.19.0
	 * @param int $site_id Destination blog ID.
	 * @return array<string,string> MySQL error keyed by table name.
	 */
	public static function get_clone_warnings($site_id) {

		$warnings = get_site_meta($site_id, self::CLONE_WARNINGS_META, true);

		return is_array($warnings) ? $warnings : [];
	}

	/**
	 * Persist and log the non-fatal database-copy errors of a clone.
	 *
	 * Clears warnings from an earlier clone of the same site when this one had none.
	 *
	 * @param int                  $site_id      Destination blog ID.
	 * @param int                  $from_site_id Template blog ID.
	 * @param array<string,string> $warnings     MySQL error keyed by table name.
	 * @return void
	 */
	private static function record_copy_warnings(int $site_id, int $from_site_id, array $warnings): void {

		if ( ! $warnings) {
			delete_site_meta($site_id, self::CLONE_WARNINGS_META);
			return;
		}

		update_site_meta($site_id, self::CLONE_WARNINGS_META, $warnings);

		foreach ($warnings as $table => $error) {
			wu_log_add(
				'site-duplication',
				sprintf('Site %d: copying template %d continued after a non-fatal error on %s: %s', $site_id, $from_site_id, $table, $error),
				LogLevel::WARNING
			);
		}
	}

	/**
	 * Fail a clone on the fatal database-copy error recorded by MUCD_Data.
	 *
	 * The MySQL error is logged only: the returned message can reach customers
	 * at checkout, so it names at most the failing table.
	 *
	 * @param int $site_id      Destination blog ID.
	 * @param int $from_site_id Template blog ID.
	 * @return \WP_Error
	 */
	private static function fail_database_copy(int $site_id, int $from_site_id): \WP_Error {

		self::set_clone_status($site_id, 'failed');

		$failed_table = \MUCD_Data::get_copy_error_table();

		wu_log_add(
			'site-duplication',
			sprintf(
				'Site %d: copying template %d failed on %s: %s',
				$site_id,
				$from_site_id,
				'' !== $failed_table ? $failed_table : 'the template table list',
				\MUCD_Data::get_copy_error()
			),
			LogLevel::ERROR
		);

		if ('' === $failed_table) {
			return new \WP_Error('site_clone_database_failed', __('Could not copy the complete template database.', 'ultimate-multisite'));
		}

		// translators: %s is the database table that could not be copied.
		return new \WP_Error('site_clone_database_failed', sprintf(__('Could not copy the complete template database: the required table %s could not be copied.', 'ultimate-multisite'), $failed_table));
	}

	/**
	 * Copy the offloaded media of the template into the clone's own storage location.
	 *
	 * A failure is logged and never fails the duplication: the clone stays
	 * usable and the copier can be run again for the same site.
	 *
	 * @since 2.22.0
	 * @param int $from_site_id Template blog ID.
	 * @param int $site_id      Destination blog ID.
	 * @return void
	 */
	private static function copy_offloaded_media(int $from_site_id, int $site_id): void {

		try {
			// The copier logs the failed attachments itself.
			\WP_Ultimo\Duplication\Media_Offload_Copier::get_instance()->copy_media($from_site_id, $site_id);
		} catch (\Throwable $exception) {
			wu_log_add(
				'site-duplication',
				sprintf('Site %d: copying offloaded media of template %d stopped: %s', $site_id, $from_site_id, $exception->getMessage()),
				LogLevel::WARNING
			);
		}
	}

	/**
	 * Delete per-site options that the options-table copy brought over from the template.
	 *
	 * The options table is copied whole, so values that only make sense for one
	 * site, such as WooCommerce's random "Coming soon" share key, would otherwise
	 * be identical in every clone of a template. The options are deleted, not
	 * emptied: the owning plugin generates a new value on first use.
	 *
	 * @since 2.21.0
	 *
	 * @param int $to_site_id   Destination blog ID.
	 * @param int $from_site_id Template blog ID.
	 * @return true|\WP_Error True when no excluded option remains, WP_Error when one could not be deleted.
	 */
	private static function remove_excluded_options(int $to_site_id, int $from_site_id) {

		/**
		 * Filters the options deleted from a site right after a template is copied into it.
		 *
		 * Use it to add options that hold a per-site secret or identifier, or to
		 * return an empty array to keep every option the template had.
		 *
		 * @since 2.21.0
		 *
		 * @param string[] $options      Option names to delete from the clone.
		 * @param int      $to_site_id   Destination blog ID.
		 * @param int      $from_site_id Template blog ID.
		 */
		$options = apply_filters('wu_site_clone_excluded_options', self::CLONE_EXCLUDED_OPTIONS, $to_site_id, $from_site_id);

		if ( ! is_array($options)) {
			return true;
		}

		global $wpdb;

		$options_table = $wpdb->get_blog_prefix($to_site_id) . 'options';

		foreach ($options as $option_name) {
			if ( ! is_string($option_name) || '' === $option_name) {
				continue;
			}

			// delete_blog_option() also returns false for an option that is already
			// absent, so only an option that is still there counts as a failure. The
			// check reads the table: after a failed delete, core has already marked the
			// option as missing in the object cache, which would hide the failure.
			if (delete_blog_option($to_site_id, $option_name)) {
				continue;
			}

			$still_exists = $wpdb->get_var($wpdb->prepare('SELECT option_id FROM %i WHERE option_name = %s LIMIT 1', $options_table, $option_name)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			// A database error is not proof the option is gone, so it counts as a failure too.
			if (null === $still_exists && '' === $wpdb->last_error) {
				continue;
			}

			wu_log_add(
				'site-duplication',
				sprintf('Site %d: could not delete the option %s copied from template %d.', $to_site_id, $option_name, $from_site_id),
				LogLevel::ERROR
			);

			return new \WP_Error('site_clone_option_removal_failed', __('Could not remove a per-site option copied from the template.', 'ultimate-multisite'));
		}

		return true;
	}

	/**
	 * Static-only class.
	 */
	private function __construct() {}

	/**
	 * Duplicate an existing network site.
	 *
	 * @since 2.0.0
	 *
	 * @param int    $from_site_id ID of the site you wish to copy.
	 * @param string $title Title of the new site.
	 * @param array  $args List of duplication parameters, check Site_Duplicator::process_duplication for reference.
	 * @return int|\WP_Error ID of the newly created site or error.
	 */
	public static function duplicate_site($from_site_id, $title, $args = []) {

		$from_site = get_site($from_site_id);

		if ( ! $from_site) {
			// translators: %d is the source template site ID.
			$duplicate_site = new \WP_Error('source_template_site_not_found', sprintf(__('Source template site %d not found. Cannot duplicate site.', 'ultimate-multisite'), $from_site_id));
		} else {
			$args['from_site_id'] = $from_site_id;
			$args['title']        = $title;

			$duplicate_site = self::process_duplication($args);
		}

		if (is_wp_error($duplicate_site)) {

			// translators: %s id the template site id and %s is the error message returned.
			$message = sprintf(__('Attempt to duplicate site %1$d failed: %2$s', 'ultimate-multisite'), $from_site_id, $duplicate_site->get_error_message());

			wu_log_add('site-duplication', $message, LogLevel::ERROR);

			return $duplicate_site;
		}

		// translators: %1$d is the ID of the site template used, and %2$d is the id of the new site.
		$message = sprintf(__('Attempt to duplicate site %1$d successful - New site id: %2$d', 'ultimate-multisite'), $from_site_id, $duplicate_site);

		wu_log_add('site-duplication', $message);

		return $duplicate_site;
	}

	/**
	 * Replace the contents of a site with the contents of another.
	 *
	 * @since 2.0.0
	 *
	 * @param int   $from_site_id Site to get the data from.
	 * @param int   $to_site_id Site to override.
	 * @param array $args List of duplication parameters, check Site_Duplicator::process_duplication for reference.
	 * @return int|false ID of the created site.
	 */
	public static function override_site($from_site_id, $to_site_id, $args = []) {

		$from_site = wu_get_site($from_site_id);

		if ( ! $from_site) {
			// translators: %d is the source template site ID.
			$message = sprintf(__('Source template site %d not found. Cannot override site.', 'ultimate-multisite'), $from_site_id);

			wu_log_add('site-duplication', new \WP_Error('source_template_site_not_found', $message), LogLevel::ERROR);

			return false;
		}

		$to_site = wu_get_site($to_site_id);

		if ( ! $to_site) {
			// translators: %d is the destination site ID.
			$message = sprintf(__('Destination site %d not found. Cannot override site.', 'ultimate-multisite'), $to_site_id);

			wu_log_add('site-duplication', new \WP_Error('destination_site_not_found', $message), LogLevel::ERROR);

			return false;
		}

		/*
		 * Capture the caller's blog ID so we can restore it on exit.
		 *
		 * MUCD_Data::copy_data() may leave $wpdb in template-blog context
		 * without calling restore_current_blog(). On consecutive override
		 * calls within the same request, this causes email_exists() to
		 * query the wrong users table and create_admin() to fail.
		 *
		 * We unwind any stale switch state now, then restore the caller's
		 * context in the cleanup epilogue.
		 *
		 * @since 2.4.0
		 * @see https://github.com/Ultimate-Multisite/ultimate-multisite/pull/1082
		 */
		$caller_blog_id = get_current_blog_id();

		while ( function_exists('ms_is_switched') && ms_is_switched() ) {
			restore_current_blog();
		}

		wp_cache_flush();

		/*
		 * Pre-extend timeouts for sites with large media directories.
		 * Only raise the memory limit — never lower an existing higher value.
		 *
		 * @since 2.4.0
		 */
		@set_time_limit(300); // phpcs:ignore

		$current_memory = wp_convert_hr_to_bytes((string) ini_get('memory_limit'));

		if ( $current_memory > 0 && $current_memory < 512 * MB_IN_BYTES ) {
			@ini_set('memory_limit', '512M'); // phpcs:ignore
		}

		if ( ! defined('WP_IMPORTING') ) {
			define('WP_IMPORTING', true);
		}

		/*
		 * Snapshot identity options BEFORE process_duplication() runs.
		 *
		 * copy_data() will overwrite admin_email and blogdescription from
		 * the template. URL identity is persisted separately by
		 * process_duplication() so it survives failed copies and retries.
		 *
		 * @since 2.4.0
		 */
		$identity_snapshot = [
			'blogname'        => get_blog_option($to_site_id, 'blogname'),
			'blogdescription' => get_blog_option($to_site_id, 'blogdescription'),
			'admin_email'     => get_blog_option($to_site_id, 'admin_email'),
		];

		$to_site_membership_id = $to_site->get_membership_id();

		$to_site_membership = $to_site->get_membership();

		$to_site_customer = $to_site_membership ? $to_site_membership->get_customer() : false;

		// Determine email - use customer email if available, otherwise use site admin email
		$email = $to_site_customer ? $to_site_customer->get_email_address() : get_blog_option($to_site_id, 'admin_email');

		/*
		 * Pre-clean user cache so email_exists() returns the correct
		 * value during create_admin().
		 *
		 * @since 2.4.0
		 */
		if ( $to_site_customer && method_exists($to_site_customer, 'get_user_id') ) {
			clean_user_cache($to_site_customer->get_user_id());
		}

		$args = wp_parse_args(
			$args,
			[
				'email'        => $email,
				'title'        => $to_site->get_title(),
				'path'         => $to_site->get_path(),
				'from_site_id' => $from_site_id,
				'to_site_id'   => $to_site_id,
				'meta'         => $to_site->meta,
			]
		);

		$duplicate_site_id = self::process_duplication($args);

		if (is_wp_error($duplicate_site_id)) {

			// translators: %s id the template site id and %s is the error message returned.
			$message = sprintf(__('Attempt to override site %1$d with data from site %2$d failed: %3$s', 'ultimate-multisite'), $from_site_id, $to_site_id, $duplicate_site_id->get_error_message());

			wu_log_add('site-duplication', $message, LogLevel::ERROR);

			self::cleanup_override_context($to_site_id, $to_site_customer, $caller_blog_id);

			return false;
		}

		self::restore_identity_options($to_site_id, $identity_snapshot);

		$new_to_site = wu_get_site($duplicate_site_id);

		$new_to_site->set_membership_id($to_site_membership_id);

		$new_to_site->set_customer_id($to_site->get_customer_id());

		$new_to_site->set_template_id($from_site_id);

		$new_to_site->set_type('customer_owned');

		$new_to_site->set_title($to_site->get_title());

		$saved = $new_to_site->save();

		if (is_wp_error($saved)) {
			// translators: %s id the template site id and %s is the error message returned.
			$message = sprintf(__('Attempt to override site %1$d with data from site %2$d failed: %3$s', 'ultimate-multisite'), $from_site_id, $to_site_id, $saved->get_error_message());

			wu_log_add('site-duplication', $message, LogLevel::ERROR);

			self::cleanup_override_context($to_site_id, $to_site_customer, $caller_blog_id);

			return false;
		}

		self::cleanup_override_context($to_site_id, $to_site_customer, $caller_blog_id);

		// translators: %1$d is the ID of the site template used, and %2$d is the ID of the overridden site.
		$message = sprintf(__('Attempt to override destination site %2$d with data from source template site %1$d successful.', 'ultimate-multisite'), $from_site_id, $duplicate_site_id);

		wu_log_add('site-duplication', $message);

		return $saved;
	}

	/**
	 * Clean up blog/cache context after an override_site() call.
	 *
	 * Unwinds any lingering switch_to_blog() state left by MUCD, flushes
	 * caches, and restores the caller's original blog context so
	 * consecutive override calls and downstream code start clean.
	 *
	 * @since 2.4.0
	 * @see https://github.com/Ultimate-Multisite/ultimate-multisite/pull/1082
	 *
	 * @param int          $to_site_id      Target site blog ID (for cache invalidation).
	 * @param object|false $to_site_customer Customer object or false.
	 * @param int          $caller_blog_id  Blog ID captured at method entry.
	 */
	private static function cleanup_override_context($to_site_id, $to_site_customer, $caller_blog_id) {

		while ( function_exists('ms_is_switched') && ms_is_switched() ) {
			restore_current_blog();
		}

		wp_cache_flush();
		clean_blog_cache($to_site_id);

		if ( $to_site_customer && method_exists($to_site_customer, 'get_user_id') ) {
			clean_user_cache($to_site_customer->get_user_id());
		}

		// Restore the caller's blog context rather than leaving the
		// request in the network root context.
		if ( get_current_blog_id() !== $caller_blog_id ) {
			switch_to_blog($caller_blog_id);
		}
	}

	/**
	 * Retain each destination URL before copying, including its scheme and path.
	 *
	 * MUCD preserves destination-owned wu_clone_ metadata during copying. Never
	 * replace a saved snapshot with options contaminated by a failed attempt.
	 *
	 * @param int $to_site_id Destination blog ID.
	 * @return array|\WP_Error Destination URLs or a persistence error.
	 */
	private static function snapshot_destination_urls($to_site_id) {
		$urls = get_site_meta($to_site_id, self::CLONE_DESTINATION_URLS_META, true);

		if (is_array($urls) && array_key_exists('home', $urls) && array_key_exists('siteurl', $urls)) {
			return $urls;
		}

		$urls = [
			'home'    => get_blog_option($to_site_id, 'home'),
			'siteurl' => get_blog_option($to_site_id, 'siteurl'),
		];
		$urls = self::recover_legacy_destination_urls($to_site_id, $urls);

		$saved = update_site_meta($to_site_id, self::CLONE_DESTINATION_URLS_META, $urls);
		if (is_wp_error($saved) || false === $saved) {
			return new \WP_Error('site_clone_identity_snapshot_failed', __('Could not preserve the destination site URLs before copying.', 'ultimate-multisite'));
		}

		return $urls;
	}

	/**
	 * Recover template URLs left by failures predating durable snapshots.
	 *
	 * Only options still matching the recorded failed template are reconstructed.
	 * Lost custom paths/schemes cannot be recovered without an original snapshot.
	 *
	 * @param int   $to_site_id Destination blog ID.
	 * @param array $urls       Current destination URL options.
	 * @return array Destination URLs with known template contamination removed.
	 */
	private static function recover_legacy_destination_urls($to_site_id, $urls) {
		$template_id = (int) get_site_meta($to_site_id, 'wu_template_id', true);
		if ( ! self::is_clone_failed($to_site_id) || ! $template_id || $template_id === (int) $to_site_id || ! get_site($template_id)) {
			return $urls;
		}

		$contaminated = [];
		foreach ($urls as $option => $url) {
			if (is_string($url) && '' !== $url && get_blog_option($template_id, $option) === $url) {
				$contaminated[ $option ] = true;
			}
		}
		if ( ! $contaminated) {
			return $urls;
		}

		$site    = get_site($to_site_id);
		$sources = [
			isset($contaminated['siteurl']) ? '' : $urls['siteurl'],
			isset($contaminated['home']) ? '' : $urls['home'],
			get_blog_option(get_main_site_id($site->network_id), 'siteurl'),
		];
		$scheme  = is_ssl() ? 'https' : 'http';
		foreach ($sources as $source) {
			$candidate = wp_parse_url((string) $source, PHP_URL_SCHEME);
			if (in_array($candidate, ['http', 'https'], true)) {
				$scheme = $candidate;
				break;
			}
		}
		foreach (array_keys($contaminated) as $option) {
			$urls[ $option ] = untrailingslashit(set_url_scheme('http://' . $site->domain . $site->path, $scheme));
		}

		return $urls;
	}

	/**
	 * Restore site identity options after an override table copy.
	 *
	 * Blank values are valid identity settings, particularly an intentionally
	 * empty blogdescription, so only missing option sentinels are skipped.
	 *
	 * @since 2.4.0
	 *
	 * @param int   $to_site_id        Target site blog ID.
	 * @param array $identity_snapshot Snapshot of identity option values keyed by option name.
	 */
	private static function restore_identity_options($to_site_id, $identity_snapshot) {

		foreach ($identity_snapshot as $opt_key => $opt_val) {
			if ( false !== $opt_val && null !== $opt_val ) {
				update_blog_option($to_site_id, $opt_key, $opt_val);
			}
		}
	}

	/**
	 * Persist the destination title without trusting an options cache primed before the table copy.
	 *
	 * MUCD writes the options table directly. A persistent object cache can therefore still hold
	 * the requested title while the database contains the template title, causing update_option()
	 * to incorrectly treat the requested title as unchanged and skip the database write.
	 *
	 * update_option() also compares against the *filtered* old value. Plugins that filter
	 * `option_blogname` with their own in-memory cache (Polylang caches translated option values
	 * per blog and language) return the requested title read before the table copy, so the write
	 * is skipped even with a clean object cache. The stored row is therefore checked afterwards
	 * and written directly when it still differs.
	 *
	 * @since 2.21.0
	 * @since 2.22.0 Verifies the stored row and writes it directly when a filtered read skipped the update.
	 *
	 * @param int    $to_site_id Destination blog ID.
	 * @param string $title      Requested destination title.
	 * @return void
	 */
	private static function persist_destination_title($to_site_id, $title): void {

		global $wpdb;

		switch_to_blog($to_site_id);

		try {
			wp_cache_delete('alloptions', 'options');
			wp_cache_delete('notoptions', 'options');
			wp_cache_delete('blogname', 'options');
			update_option('blogname', $title);

			$expected = (string) sanitize_option('blogname', $title);
			$stored   = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", 'blogname')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			if (null !== $stored && $expected !== $stored) {
				$wpdb->update($wpdb->options, ['option_value' => $expected], ['option_name' => 'blogname']); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

				wp_cache_delete('alloptions', 'options');
				wp_cache_delete('notoptions', 'options');
				wp_cache_delete('blogname', 'options');
				clean_blog_cache($to_site_id);
			}
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Record a sovereign provisioning profiling stage when UM-MT profiling is enabled.
	 *
	 * @param int                 $blog_id Blog ID.
	 * @param string              $stage   Stage label.
	 * @param float               $seconds Elapsed seconds.
	 * @param array<string,mixed> $context Non-secret scalar context.
	 * @return void
	 */
	private static function profile_sovereign_provisioning_stage($blog_id, string $stage, float $seconds, array $context = []): void {

		\WP_Ultimo\Provisioning\Provisioning_Progress::observe_stage($stage);

		if (class_exists('\Ultimate_Multisite_Multi_Tenancy\Providers\Local_Provider')) {
			\Ultimate_Multisite_Multi_Tenancy\Providers\Local_Provider::profile_stage((int) $blog_id, $stage, $seconds, $context);
		}
	}

	/**
	 * Processes a site duplication.
	 *
	 * @since 2.0.0
	 *
	 * @param array $args List of parameters of the duplication.
	 *                    - email Email of the admin user to be created.
	 *                    - title Title of the (new or not) site.
	 *                    - path  Path of the new site.
	 *                    - from_site_id ID of the template site being used.
	 *                    - to_site_id   ID of the target site. Can be false to create new site.
	 *                    - keep_users   If we should keep users or not. Defaults to true.
	 *                    - copy_files   If we should copy the uploaded files or not. Defaults to true.
	 *                    - public       If the (new or not) site should be public. Defaults to true.
	 *                    - domain       The domain of the new site.
	 *                    - network_id   The network ID to allow for multi-network support.
	 * @return int|\WP_Error The Site ID.
	 */
	protected static function process_duplication($args) {

		$profile_total = microtime(true);

		global $current_site, $wpdb;

		$args = wp_parse_args(
			$args,
			[
				'email'        => '',    // Required arguments.
				'title'        => '',    // Required arguments.
				'path'         => '/',   // Required arguments.
				'from_site_id' => false, // Required arguments.
				'to_site_id'   => false,
				'keep_users'   => true,
				'public'       => true,
				'domain'       => $current_site->domain,
				'copy_files'   => '' !== wu_get_setting('copy_media', true) ? (bool) wu_get_setting('copy_media', true) : true,
				'network_id'   => get_current_network_id(),
				'meta'         => [],
				'user_id'      => 0,
			]
		);

		// Checks
		$args = (object) $args;

		$site_domain = $args->domain . $args->path;

		$wpdb->hide_errors();

		if ( ! $args->from_site_id) {
			return new \WP_Error('from_site_id_required', __('You need to provide a valid site to duplicate.', 'ultimate-multisite'));
		}

		$user_id = ! empty($args->user_id) ? $args->user_id : self::create_admin($args->email, $site_domain);

		if (is_wp_error($user_id)) {
			return $user_id;
		}

		if ( ! $args->to_site_id) {
			$meta = array_merge($args->meta, ['public' => $args->public]);

			$profile_stage    = microtime(true);
			$args->to_site_id = wpmu_create_blog($args->domain, $args->path, $args->title, $user_id, $meta, $args->network_id);

			if ( ! is_wp_error($args->to_site_id) && is_numeric($args->to_site_id)) {
				self::profile_sovereign_provisioning_stage(
					(int) $args->to_site_id,
					'um_duplicator.wpmu_create_blog',
					microtime(true) - $profile_stage,
					array('ok' => true)
				);
			}

			$wpdb->show_errors();
		}

		if (is_wp_error($args->to_site_id)) {
			return $args->to_site_id;
		}

		if ( ! is_numeric($args->to_site_id)) {
			return new \WP_Error('site_creation_failed', __('An attempt to create a new site failed.', 'ultimate-multisite'));
		}

		$destination_urls = self::snapshot_destination_urls($args->to_site_id);
		if (is_wp_error($destination_urls)) {
			return $destination_urls;
		}

		if ( ! is_super_admin($user_id) && ! get_user_option('primary_blog', $user_id)) {
			update_user_option($user_id, 'primary_blog', $args->to_site_id, true);
		}

		\MUCD_Duplicate::bypass_server_limit();

		$archived          = (int) get_blog_status($args->to_site_id, 'archived');
		$previous_archived = get_site_meta($args->to_site_id, 'wu_clone_previous_archived', true);
		if ('' === $previous_archived) {
			update_site_meta($args->to_site_id, 'wu_clone_previous_archived', $archived);
		} else {
			$archived = (int) $previous_archived;
		}
		self::set_clone_status($args->to_site_id, 'copying');
		update_blog_status($args->to_site_id, 'archived', 1);
		$caller_blog_id = get_current_blog_id();
		$switch_depth   = count($GLOBALS['_wp_switched_stack'] ?? []);

		try {
			do_action('wu_before_site_clone', (int) $args->to_site_id, (int) $args->from_site_id);
			if ($args->copy_files) {
				$profile_stage = microtime(true);
				$copied_files  = \MUCD_Files::copy_files($args->from_site_id, $args->to_site_id);
				if (is_wp_error($copied_files)) {
					self::set_clone_status($args->to_site_id, 'failed');
					return $copied_files;
				}
				self::profile_sovereign_provisioning_stage(
				(int) $args->to_site_id,
				'um_duplicator.copy_files',
				microtime(true) - $profile_stage,
				array('from_site_id' => (int) $args->from_site_id)
				);
			}

			/**
			 * Supress email change notification on site duplication processes.
			 */
			add_filter('send_site_admin_email_change_email', '__return_false');

			$profile_stage = microtime(true);
			\MUCD_Data::copy_data($args->from_site_id, $args->to_site_id);
			update_site_meta($args->to_site_id, 'wu_template_id', (int) $args->from_site_id);
			if (\MUCD_Data::get_copy_error()) {
				// The options table may have been copied before or after the failing table, so the
				// failed clone must not keep the template's secrets either. A removal failure is
				// logged there; the copy error stays the reported cause.
				self::remove_excluded_options((int) $args->to_site_id, (int) $args->from_site_id);

				return self::fail_database_copy((int) $args->to_site_id, (int) $args->from_site_id);
			}

			self::profile_sovereign_provisioning_stage(
			(int) $args->to_site_id,
			'um_duplicator.copy_data',
			microtime(true) - $profile_stage,
			array('from_site_id' => (int) $args->from_site_id)
			);

			// Per-site identifiers must not be shared by every clone of a template.
			// A failure leaves the clone archived and failed, like a failed database copy.
			$removed_options = self::remove_excluded_options((int) $args->to_site_id, (int) $args->from_site_id);
			if (is_wp_error($removed_options)) {
				self::set_clone_status($args->to_site_id, 'failed');
				return $removed_options;
			}

			/*
			* Resolve the real template source from wu_template_id site meta.
			*
			* MUCD's hooks pass a from_site_id that may differ from the template
			* the customer actually selected at checkout. WP Ultimo stores the
			* customer's real choice in the wu_template_id site meta key.
			* Prefer that over the explicit param when available.
			*
			* Intentionally kept in a separate variable: copy_data() and
			* copy_files() have already run with $args->from_site_id. Mutating
			* that property would cause copy_users() and downstream callers to
			* reference a different source than the one whose data was copied,
			* creating an inconsistent clone. Use $template_site_id only for the
			* post-copy backfill, integrity check, and action payload.
			*
			* @since 2.3.1
			* @see https://github.com/Ultimate-Multisite/ultimate-multisite/issues/820
			*/
			$template_site_id = (int) $args->from_site_id;
			$profile_stage    = microtime(true);
			$meta_template    = (int) get_site_meta($args->to_site_id, 'wu_template_id', true);
			if (0 < $meta_template && $meta_template !== (int) $args->from_site_id) {
				$template_site_id = $meta_template;
			}
			self::profile_sovereign_provisioning_stage(
			(int) $args->to_site_id,
			'um_duplicator.resolve_template_site_id',
			microtime(true) - $profile_stage,
			array('template_site_id' => (int) $template_site_id)
			);

			/*
			* Backfill postmeta that MUCD_Data::copy_data() misses.
			*
			* MUCD copies table data with INSERT ... SELECT (full-table copy), but
			* certain post types end up with missing postmeta rows — particularly
			* nav_menu_item, attachment, and elementor_library posts. The Elementor
			* Kit post (usually ID 3) also gets stub postmeta that must be
			* overwritten with the real template values.
			*
			* @since 2.3.1
			* @see https://github.com/Ultimate-Multisite/ultimate-multisite/issues/820
			*/
			$profile_stage = microtime(true);
			self::backfill_postmeta($template_site_id, $args->to_site_id);
			self::profile_sovereign_provisioning_stage(
			(int) $args->to_site_id,
			'um_duplicator.backfill_postmeta',
			microtime(true) - $profile_stage,
			array('template_site_id' => (int) $template_site_id)
			);

			/*
			* Rewrite source URLs to target URLs in backfilled postmeta rows.
			*
			* backfill_postmeta() inserts rows after MUCD_Data::copy_data() has
			* already run its source→target URL replacement pass, so those rows
			* contain raw template URLs. Apply the same replacement here.
			*
			* @since 2.3.2
			* @see https://github.com/Ultimate-Multisite/ultimate-multisite/issues/834
			*/
			$profile_stage = microtime(true);
			self::rewrite_backfilled_postmeta_urls($template_site_id, $args->to_site_id);
			self::profile_sovereign_provisioning_stage(
			(int) $args->to_site_id,
			'um_duplicator.rewrite_backfilled_postmeta_urls',
			microtime(true) - $profile_stage,
			array('template_site_id' => (int) $template_site_id)
			);

			// A wu_mucd_copy_error_is_fatal override can make a rewrite failure fatal.
			if (\MUCD_Data::get_copy_error()) {
				return self::fail_database_copy((int) $args->to_site_id, (int) $args->from_site_id);
			}

			// Includes failures of the URL rewrite above, which are warnings by default.
			self::record_copy_warnings((int) $args->to_site_id, (int) $args->from_site_id, \MUCD_Data::get_copy_warnings());

			/*
			* Verify Kit integrity after backfill.
			*
			* Compares the byte length of _elementor_page_settings between the
			* template and the clone. If the clone has less than 80% of the
			* template's byte count, the Kit fix is re-applied as a safety net.
			*
			* @since 2.3.1
			* @see https://github.com/Ultimate-Multisite/ultimate-multisite/issues/820
			*/
			$profile_stage = microtime(true);
			self::verify_kit_integrity($template_site_id, $args->to_site_id);
			self::profile_sovereign_provisioning_stage(
			(int) $args->to_site_id,
			'um_duplicator.verify_kit_integrity',
			microtime(true) - $profile_stage,
			array('template_site_id' => (int) $template_site_id)
			);

			/*
			* Give the clone its own copy of offloaded media.
			*
			* copy_files() only copies the template's local uploads, so cloned
			* attachments of an offloaded template still point at the template's
			* remote objects. Adapters registered on wu_duplicate_media_adapters
			* copy them; with none registered this does nothing. Never fatal.
			*
			* Runs even when template file copying is off: hosts that copy
			* remotely do not need a local duplicate of the template's uploads.
			* Adapters that need the local files skip what is missing.
			*
			* Runs after verify_kit_integrity(): its Kit backfill writes the
			* template's raw values, which would bring back the template's media
			* URLs after the rewrite.
			*
			* @since 2.22.0
			*/
			$profile_stage = microtime(true);
			self::copy_offloaded_media($template_site_id, (int) $args->to_site_id);
			self::profile_sovereign_provisioning_stage(
			(int) $args->to_site_id,
			'um_duplicator.copy_offloaded_media',
			microtime(true) - $profile_stage,
			array('template_site_id' => (int) $template_site_id)
			);

			if ($args->keep_users) {
				$profile_stage = microtime(true);
				\MUCD_Duplicate::copy_users($args->from_site_id, $args->to_site_id);
				self::profile_sovereign_provisioning_stage(
				(int) $args->to_site_id,
				'um_duplicator.copy_users',
				microtime(true) - $profile_stage,
				array('from_site_id' => (int) $args->from_site_id)
				);
			}

			$profile_stage = microtime(true);
			wp_cache_flush();

			/*
			* Rebuild the in-memory role map from the copied options table before
			* invoking extension hooks. A cache flush does not reset WP_Roles, and
			* a hook that adds a role with an empty role map would overwrite
			* user_roles with that single role.
			*/
			wp_roles()->for_site($args->to_site_id);

			self::profile_sovereign_provisioning_stage(
			(int) $args->to_site_id,
			'um_duplicator.wp_cache_flush',
			microtime(true) - $profile_stage
			);

			// Ensure the requested title is applied after duplication, since the
			// table copy may overwrite the blogname option set during site creation.
			// When no title was provided (e.g. WooCommerce checkout flow), fall back
			// to the subdomain portion of the site's domain so the duplicated site
			// doesn't keep the template's blogname.
			$new_title = ! empty($args->title)
			? $args->title
			: ucfirst(preg_replace('/\..*$/', '', $args->domain));

			$profile_stage = microtime(true);
			self::persist_destination_title($args->to_site_id, $new_title);
			self::profile_sovereign_provisioning_stage(
			(int) $args->to_site_id,
			'um_duplicator.update_blogname',
			microtime(true) - $profile_stage
			);

			/**
			 * Allow developers to hook after a site duplication happens.
			 *
			 * @since 1.9.4
			 * @return void
			 */
			$profile_stage = microtime(true);
			do_action(
			'wu_duplicate_site',
			[
				'from_site_id' => $template_site_id,
				'site_id'      => $args->to_site_id,
			]
			);
			self::profile_sovereign_provisioning_stage(
			(int) $args->to_site_id,
			'um_duplicator.duplicate_site_hooks',
			microtime(true) - $profile_stage
			);

			switch_to_blog($args->to_site_id);
			try {
				$configuration = get_option('wu_template_clone_configuration', []);
				$configuration = is_array($configuration) ? $configuration : [];
				if (array_key_exists('public', $configuration)) {
					update_option('blog_public', (int) (bool) $configuration['public']);
					update_blog_status($args->to_site_id, 'public', (int) (bool) $configuration['public']);
				}

				$payload = [
					'from_site_id' => (int) $args->from_site_id,
					'site_id'      => (int) $args->to_site_id,
				];
				$result  = \WP_Ultimo\Compat\Template_Clone_Compat::initialize($configuration, $payload);
				/**
				 * Initialize plugin-owned state after the final data copy, in destination context.
				 * Return WP_Error to leave the clone unavailable; never overwrite a prior error.
				 *
				 * @param true|\WP_Error $result Initialization result.
				 * @param array $clone Source and destination blog IDs.
				 */
				$result = apply_filters(
				'wu_initialize_cloned_site',
				$result,
				[
					'from_site_id' => (int) $args->from_site_id,
					'site_id'      => (int) $args->to_site_id,
				]
				);
				if (true !== $result) {
					self::set_clone_status($args->to_site_id, 'failed');
					return is_wp_error($result) ? $result : new \WP_Error('site_clone_initialization_failed', __('Clone initialization did not complete.', 'ultimate-multisite'));
				}
			} finally {
				restore_current_blog();
			}

			self::restore_identity_options($args->to_site_id, $destination_urls);

			// Clone initialization hooks run after the first title write. Reassert the
			// checkout title as the final identity value before marking the clone complete.
			self::persist_destination_title($args->to_site_id, $new_title);
			self::set_clone_status($args->to_site_id, 'complete');
			update_blog_status($args->to_site_id, 'archived', $archived);
			delete_site_meta($args->to_site_id, 'wu_clone_previous_archived');
			delete_site_meta($args->to_site_id, self::CLONE_DESTINATION_URLS_META);

			self::profile_sovereign_provisioning_stage(
			(int) $args->to_site_id,
			'um_duplicator.total',
			microtime(true) - $profile_total,
			array('from_site_id' => (int) $args->from_site_id)
			);

			return $args->to_site_id;
		} catch (\Throwable $error) {
			self::set_clone_status($args->to_site_id, 'failed');
			wu_log_add('site-duplication', $error->getMessage(), LogLevel::ERROR);
			return new \WP_Error('site_clone_failed', __('The template clone could not be completed.', 'ultimate-multisite'));
		} finally {
			remove_filter('send_site_admin_email_change_email', '__return_false');
			$remaining_switches = count($GLOBALS['_wp_switched_stack'] ?? []) - $switch_depth;
			while ($remaining_switches > 0) {
				restore_current_blog();
				--$remaining_switches;
			}
			if (get_current_blog_id() !== $caller_blog_id) {
				switch_to_blog($caller_blog_id);
			}
		}
	}

	/**
	 * Creates an admin user if no user exists with this email.
	 *
	 * @since 2.0.0
	 * @param  string $email The email.
	 * @param  string $domain The domain.
	 * @return int|\WP_Error Id of the user created.
	 */
	public static function create_admin($email, $domain) {

		// Create New site Admin if not exists
		$password = 'N/A';

		$user_id = email_exists($email);

		if ( ! $user_id) { // Create a new user with a random password

			$password = wp_generate_password(12, false);

			$user_id = wpmu_create_user($domain, $password, $email);

			if (false === $user_id) {
				return new \WP_Error('user_creation_error', __('We were not able to create a new admin user for the site being duplicated.', 'ultimate-multisite'));
			} else {
				wp_new_user_notification($user_id);
			}
		}

		return $user_id;
	}

	/**
	 * Backfill postmeta rows that MUCD_Data::copy_data() misses.
	 *
	 * MUCD copies table data with INSERT ... SELECT, but certain post types
	 * end up with missing or stub postmeta rows. This method fills the gaps
	 * for nav_menu_item, attachment, and Elementor post types, and force-
	 * overwrites the Elementor Kit settings which MUCD inserts as stubs.
	 *
	 * @since 2.3.1
	 * @see https://github.com/Ultimate-Multisite/ultimate-multisite/issues/820
	 *
	 * @param int $from_site_id Source (template) blog ID.
	 * @param int $to_site_id   Target (cloned) blog ID.
	 */
	protected static function backfill_postmeta($from_site_id, $to_site_id) {

		$from_site_id = (int) $from_site_id;
		$to_site_id   = (int) $to_site_id;

		if ( ! $from_site_id || ! $to_site_id || $from_site_id === $to_site_id) {
			return;
		}

		self::backfill_nav_menu_postmeta($from_site_id, $to_site_id);
		self::backfill_attachment_postmeta($from_site_id, $to_site_id);
		self::backfill_elementor_postmeta($from_site_id, $to_site_id);
		self::backfill_all_postmeta($from_site_id, $to_site_id);
		self::backfill_kit_settings($from_site_id, $to_site_id);
	}

	/**
	 * Rewrite source-site URLs to target-site URLs across all cloned tables.
	 *
	 * Backfill_postmeta() inserts rows after MUCD_Data::copy_data() has already
	 * run its source→target URL replacement pass (db_update_data()), so those
	 * rows contain raw template-site URLs. This method applies the same URL
	 * substitution to the target's postmeta, posts, options, termmeta, and
	 * commentmeta tables, correcting any template references left by the
	 * backfill or missed by MUCD's pass.
	 *
	 * The substitution has to be serialize-aware. postmeta and options routinely
	 * hold PHP-serialized values (Elementor `_extra`, image-optimizer LCP data,
	 * plugin settings, currency tables...). A raw SQL REPLACE() rewrites the
	 * bytes of every `s:N:"..."` string that contains the host but leaves N
	 * untouched, so whenever the target host length differs from the template
	 * host length every such value stops unserializing (unserialize() returns
	 * false) and the plugin that owns it silently falls back to its defaults.
	 * MUCD_Data::update() already implements the row-by-row, primary-key based,
	 * serialize-aware pass that copy_data() runs on the copied rows; this method
	 * reuses it instead of issuing REPLACE().
	 *
	 * Safe to run after MUCD has already rewritten the copied rows: those rows
	 * no longer contain the source URL, so they are never selected.
	 *
	 * @since 2.3.2
	 * @since 2.16.1 Routes the rewrite through MUCD_Data::update() (serialize-aware) instead of SQL REPLACE().
	 * @see https://github.com/Ultimate-Multisite/ultimate-multisite/issues/834
	 *
	 * @param int $from_site_id Source (template) blog ID.
	 * @param int $to_site_id   Target (cloned) blog ID.
	 */
	protected static function rewrite_backfilled_postmeta_urls($from_site_id, $to_site_id) {

		global $wpdb;

		$from_site_id = (int) $from_site_id;
		$to_site_id   = (int) $to_site_id;

		if ( ! $from_site_id || ! $to_site_id || $from_site_id === $to_site_id) {
			return;
		}

		$from_blog_url = get_blog_option($from_site_id, 'siteurl');
		$to_blog_url   = get_blog_option($to_site_id, 'siteurl');

		$from_clean = wu_replace_scheme((string) $from_blog_url);
		$to_clean   = wu_replace_scheme((string) $to_blog_url);

		if ($from_clean === $to_clean) {
			return;
		}

		$to_prefix = $wpdb->get_blog_prefix($to_site_id);

		/*
		 * Mirror MUCD's two-pass approach: plain URL replacement and a
		 * JSON-escaped variant (forward slashes encoded as \/).
		 */
		$replacements = [
			$from_clean                          => $to_clean,
			str_replace('/', '\\/', $from_clean) => str_replace('/', '\\/', $to_clean),
		];

		/*
		 * Tables and columns to rewrite. postmeta is the primary target
		 * (backfilled rows), but posts.post_content, options.option_value,
		 * termmeta.meta_value, and commentmeta.meta_value may also contain
		 * stale template URLs — either from the backfill or from MUCD's
		 * pass missing a JSON-encoded variant.
		 */
		$tables = [
			"{$to_prefix}postmeta"    => 'meta_value',
			"{$to_prefix}posts"       => 'post_content',
			"{$to_prefix}options"     => 'option_value',
			"{$to_prefix}termmeta"    => 'meta_value',
			"{$to_prefix}commentmeta" => 'meta_value',
		];

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		foreach ($tables as $table => $column) {

			// Catalogue queries omit temporary tables and can be restricted by DB permissions.
			$suppressed = $wpdb->suppress_errors();
			$exists     = $wpdb->get_results($wpdb->prepare('DESCRIBE %i', $table));
			$wpdb->suppress_errors($suppressed);

			if ( ! $exists) {
				continue;
			}

			foreach ($replacements as $from => $to) {
				if ($from === $to) {
					continue;
				}

				/*
				 * Serialize-aware, primary-key based replacement — the same
				 * pass MUCD_Data::db_update_data() runs on the copied rows.
				 * Rows that do not contain $from are never selected, and rows
				 * whose value does not change are skipped by update(). Failures
				 * are copy warnings, like those of MUCD's own replacement pass.
				 */
				\MUCD_Data::update_as_warning($table, [$column], $from, $to, substr($table, strlen($to_prefix)));
			}
		}
		// phpcs:enable
	}

	/**
	 * Catch-all: backfill ANY missing postmeta for ANY post type.
	 *
	 * Final safety net after the targeted backfill methods (nav_menu,
	 * attachment, Elementor). Copies every postmeta row from the source
	 * that exists for a post present in the target but is missing from
	 * the target's postmeta table.
	 *
	 * Covers: _thumbnail_id, _wp_page_template, page-builder meta,
	 * LMS course meta, WooCommerce product meta, and any custom fields
	 * not handled by the specific backfill methods above.
	 *
	 * NOT EXISTS guard makes it idempotent — safe to re-run, never duplicates.
	 *
	 * @since 2.3.3
	 * @see https://github.com/Ultimate-Multisite/ultimate-multisite/issues/820
	 *
	 * @param int $from_site_id Source blog ID.
	 * @param int $to_site_id   Target blog ID.
	 */
	protected static function backfill_all_postmeta($from_site_id, $to_site_id) {

		global $wpdb;

		$from_prefix = $wpdb->get_blog_prefix((int) $from_site_id);
		$to_prefix   = $wpdb->get_blog_prefix((int) $to_site_id);

		if ($from_prefix === $to_prefix) {
			return;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$wpdb->query(
			"INSERT INTO {$to_prefix}postmeta (post_id, meta_key, meta_value)
			SELECT tgt.ID, src.meta_key, src.meta_value
			FROM {$from_prefix}postmeta src
			INNER JOIN {$from_prefix}posts src_post
					ON src_post.ID = src.post_id
			INNER JOIN {$to_prefix}posts tgt
					ON tgt.post_type = src_post.post_type
					AND tgt.ID = src.post_id
			WHERE NOT EXISTS (
				SELECT 1 FROM {$to_prefix}postmeta tpm
				WHERE tpm.post_id = tgt.ID
				  AND tpm.meta_key = src.meta_key
			)"
		);
		// phpcs:enable

		wp_cache_flush();
	}

	/**
	 * Backfill nav_menu_item postmeta from template to cloned site.
	 *
	 * MUCD copies nav_menu_item posts (preserving IDs) but not their postmeta
	 * rows. Without these rows, menus render as empty list items with no
	 * titles, URLs, or parent relationships.
	 *
	 * @since 2.3.1
	 *
	 * @param int $from_site_id Source blog ID.
	 * @param int $to_site_id   Target blog ID.
	 */
	protected static function backfill_nav_menu_postmeta($from_site_id, $to_site_id) {

		global $wpdb;

		$from_prefix = $wpdb->get_blog_prefix($from_site_id);
		$to_prefix   = $wpdb->get_blog_prefix($to_site_id);

		if ($from_prefix === $to_prefix) {
			return;
		}

		$meta_keys = [
			'_menu_item_type',
			'_menu_item_menu_item_parent',
			'_menu_item_object_id',
			'_menu_item_object',
			'_menu_item_target',
			'_menu_item_classes',
			'_menu_item_xfn',
			'_menu_item_url',
		];

		$placeholders = implode(',', array_fill(0, count($meta_keys), '%s'));

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$to_prefix}postmeta (post_id, meta_key, meta_value)
				SELECT tgt.ID, src.meta_key, src.meta_value
				FROM {$from_prefix}postmeta src
				INNER JOIN {$from_prefix}posts src_post
						ON src_post.ID = src.post_id
						AND src_post.post_type = 'nav_menu_item'
				INNER JOIN {$to_prefix}posts tgt
						ON tgt.post_type = src_post.post_type
						AND tgt.ID = src.post_id
				WHERE src.meta_key IN ({$placeholders})
				  AND NOT EXISTS (
					  SELECT 1 FROM {$to_prefix}postmeta tpm
					  WHERE tpm.post_id = tgt.ID
						AND tpm.meta_key = src.meta_key
					  )", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				...$meta_keys
			)
		);
		// phpcs:enable

		wp_cache_flush();
	}

	/**
	 * Backfill attachment postmeta from template to cloned site.
	 *
	 * MUCD copies attachment posts but not their postmeta. Without
	 * _wp_attached_file, wp_get_attachment_image_url() returns false and
	 * images disappear even though the physical files exist on disk.
	 *
	 * @since 2.3.1
	 *
	 * @param int $from_site_id Source blog ID.
	 * @param int $to_site_id   Target blog ID.
	 */
	protected static function backfill_attachment_postmeta($from_site_id, $to_site_id) {

		global $wpdb;

		$from_prefix = $wpdb->get_blog_prefix($from_site_id);
		$to_prefix   = $wpdb->get_blog_prefix($to_site_id);

		if ($from_prefix === $to_prefix) {
			return;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			"INSERT INTO {$to_prefix}postmeta (post_id, meta_key, meta_value)
			SELECT tgt.ID, src.meta_key, src.meta_value
			FROM {$from_prefix}postmeta src
			INNER JOIN {$from_prefix}posts src_post
					ON src_post.ID = src.post_id
					AND src_post.post_type = 'attachment'
			INNER JOIN {$to_prefix}posts tgt
					ON tgt.post_type = src_post.post_type
					AND tgt.ID = src.post_id
			WHERE NOT EXISTS (
				SELECT 1 FROM {$to_prefix}postmeta tpm
				WHERE tpm.post_id = tgt.ID
				  AND tpm.meta_key = src.meta_key
			)"
		);
		// phpcs:enable

		wp_cache_flush();
	}

	/**
	 * Backfill Elementor postmeta for all post types.
	 *
	 * Catch-all for any _elementor_* meta that MUCD missed. Covers
	 * elementor_library (headers, footers, popups), e-landing-page,
	 * elementor_snippet, and any custom post type with Elementor data.
	 *
	 * @since 2.3.1
	 *
	 * @param int $from_site_id Source blog ID.
	 * @param int $to_site_id   Target blog ID.
	 */
	protected static function backfill_elementor_postmeta($from_site_id, $to_site_id) {

		global $wpdb;

		$from_prefix = $wpdb->get_blog_prefix($from_site_id);
		$to_prefix   = $wpdb->get_blog_prefix($to_site_id);

		if ($from_prefix === $to_prefix) {
			return;
		}

		$like_pattern = $wpdb->esc_like('_elementor') . '%';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$to_prefix}postmeta (post_id, meta_key, meta_value)
				SELECT tgt.ID, src.meta_key, src.meta_value
				FROM {$from_prefix}postmeta src
				INNER JOIN {$from_prefix}posts src_post
						ON src_post.ID = src.post_id
				INNER JOIN {$to_prefix}posts tgt
						ON tgt.post_type = src_post.post_type
						AND tgt.ID = src.post_id
				WHERE src.meta_key LIKE %s
				  AND NOT EXISTS (
					  SELECT 1 FROM {$to_prefix}postmeta tpm
					  WHERE tpm.post_id = tgt.ID
						AND tpm.meta_key = src.meta_key
				  )",
				$like_pattern
			)
		);
		// phpcs:enable

		wp_cache_flush();
	}

	/**
	 * Force-overwrite the Elementor Kit settings on the cloned site.
	 *
	 * The Kit post (holding colors, typography, logo) gets created with stub
	 * Elementor defaults BEFORE MUCD runs its INSERT ... SELECT. Because MUCD
	 * uses INSERT NOT EXISTS, the stub row is never overwritten, leaving the
	 * clone with default Elementor colors instead of the template palette.
	 *
	 * This method reads the real settings from the template and uses
	 * update_post_meta() to guarantee the overwrite.
	 *
	 * @since 2.3.1
	 *
	 * @param int $from_site_id Source blog ID.
	 * @param int $to_site_id   Target blog ID.
	 */
	protected static function backfill_kit_settings($from_site_id, $to_site_id) {

		// Read kit settings from the template site.
		switch_to_blog($from_site_id);

		$kit_id_from  = (int) get_option('elementor_active_kit', 0);
		$kit_settings = $kit_id_from ? get_post_meta($kit_id_from, '_elementor_page_settings', true) : '';
		$kit_data     = $kit_id_from ? get_post_meta($kit_id_from, '_elementor_data', true) : '';

		restore_current_blog();

		if (empty($kit_settings)) {
			return;
		}

		// Force-overwrite kit settings on the target site.
		// Uses update_post_meta() instead of INSERT NOT EXISTS because
		// the target kit may already have stub metadata from Elementor's
		// activation routine. INSERT NOT EXISTS would silently skip the
		// row, leaving the clone with default Elementor colors.
		switch_to_blog($to_site_id);

		$kit_id_to = (int) get_option('elementor_active_kit', 0);

		if ( ! $kit_id_to && $kit_id_from) {
			$kit_id_to = $kit_id_from;
			update_option('elementor_active_kit', $kit_id_to);
		}

		if ($kit_id_to) {
			update_post_meta($kit_id_to, '_elementor_page_settings', $kit_settings);

			if ( ! empty($kit_data) && '[]' !== $kit_data) {
				update_post_meta($kit_id_to, '_elementor_data', $kit_data);
			}

			// Clear compiled CSS so Elementor_Compat::regenerate_css() will
			// rebuild with the correct Kit settings on wu_duplicate_site.
			delete_post_meta($kit_id_to, '_elementor_css');

			/*
			 * Actively regenerate Kit CSS so the frontend reflects
			 * new colors/typography immediately, without waiting for
			 * Elementor's lazy rebuild on wu_duplicate_site.
			 *
			 * @since 2.4.0
			 * @see https://github.com/Ultimate-Multisite/ultimate-multisite/pull/1082
			 */
			if ( class_exists('\Elementor\Core\Files\CSS\Post') ) {
				try {
					(new \Elementor\Core\Files\CSS\Post($kit_id_to))->update();
				} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
					// Non-fatal — CSS will be rebuilt on next page load.
				}
			}
		}

		restore_current_blog();
	}

	/**
	 * Verify Kit integrity after clone and re-apply if mismatched.
	 *
	 * Compares the byte length of _elementor_page_settings between the
	 * template and the clone. If the clone has less than 80% of the
	 * template's byte count, the Kit fix is re-applied as a safety net.
	 *
	 * This catches edge cases where update_post_meta() succeeded but the
	 * stored value was truncated by a concurrent write, or where Elementor's
	 * activation routine overwrote the Kit settings after backfill.
	 *
	 * @since 2.3.1
	 * @see https://github.com/Ultimate-Multisite/ultimate-multisite/issues/820
	 *
	 * @param int $from_site_id Source blog ID.
	 * @param int $to_site_id   Target blog ID.
	 */
	protected static function verify_kit_integrity($from_site_id, $to_site_id) {

		$from_site_id = (int) $from_site_id;
		$to_site_id   = (int) $to_site_id;

		if ( ! $from_site_id || ! $to_site_id || $from_site_id === $to_site_id) {
			return;
		}

		switch_to_blog($from_site_id);
		$kit_id_from = (int) get_option('elementor_active_kit', 0);
		$from_size   = $kit_id_from ? strlen(maybe_serialize(get_post_meta($kit_id_from, '_elementor_page_settings', true))) : 0;
		restore_current_blog();

		switch_to_blog($to_site_id);
		$kit_id_to = (int) get_option('elementor_active_kit', 0);
		$to_size   = $kit_id_to ? strlen(maybe_serialize(get_post_meta($kit_id_to, '_elementor_page_settings', true))) : 0;
		restore_current_blog();

		if ( ! $from_size || ! $to_size) {
			return;
		}

		// If the clone has less than 80% of the template's byte count,
		// the Kit settings are likely incomplete — re-apply the fix.
		if ($to_size < ($from_size * 0.8)) {
			self::backfill_kit_settings($from_site_id, $to_site_id);
		}
	}
}
