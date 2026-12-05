<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Site duplication data helpers.
 *
 * @package WP_Ultimo
 * @subpackage Duplication
 * @since 0.2.0
 */

use Psr\Log\LogLevel;

defined('ABSPATH') || exit;

if ( ! class_exists('MUCD_Data') ) {

	/**
	 * Multisite Ultimate Clone Duplicator Data class.
	 *
	 * Handles database operations for site duplication, including copying
	 * and updating table data between sites.
	 */
	class MUCD_Data {

		private static $to_site_id;

		/** @var string First fatal SQL failure in the current copy, retained across later successful queries. */
		private static $copy_error = '';

		/** @var array<string,string> Non-fatal SQL failures in the current copy, first error per table. */
		private static $copy_warnings = [];

		/** @var array{phase:string,table:string,base:string} What the copy is doing, used to classify SQL failures. */
		private static $error_context = [
			'phase' => '',
			'table' => '',
			'base'  => '',
		];

		/** @var string Table of the first fatal SQL failure, empty when not table-specific. */
		private static $copy_error_table = '';

		/** @var array<string,string> Diagnostic context of the first fatal SQL failure. */
		private static $copy_error_details = [];

		/** Maximum length of a failed query kept for diagnostics. */
		private const ERROR_QUERY_MAX_LENGTH = 1000;

		/** @return string First fatal database-copy error, or an empty string. */
		public static function get_copy_error() {
			return self::$copy_error;
		}

		/**
		 * Diagnostic context of the fatal failure of the last copy.
		 *
		 * Meant for logs read by network administrators and support, never for
		 * customer-facing messages: it contains the raw MySQL error and query.
		 *
		 * @since n.e.x.t
		 * @return array<string,string> Keys: phase, table, table_base_name, error, query. Empty when the copy did not fail.
		 */
		public static function get_copy_error_details() {
			return self::$copy_error_details;
		}

		/**
		 * Table whose failure made the last copy fatal.
		 *
		 * @since 2.19.0
		 * @return string Full table name, or an empty string when the failure was not table-specific.
		 */
		public static function get_copy_error_table() {
			return self::$copy_error_table;
		}

		/**
		 * Non-fatal database-copy errors of the last copy.
		 *
		 * The clone completes despite these, so the site is usable, but the named
		 * tables may be missing or incomplete on the destination.
		 *
		 * @since 2.19.0
		 * @return array<string,string> MySQL error keyed by table name.
		 */
		public static function get_copy_warnings() {
			return self::$copy_warnings;
		}

		/**
		 * Copy and Update tables from a site to another
		 *
		 * @since 0.2.0
		 * @param  int $from_site_id Duplicated site id.
		 * @param  int $to_site_id   New site id.
		 */
		public static function copy_data($from_site_id, $to_site_id): void {
			self::$to_site_id       = $to_site_id;
			self::$copy_error       = '';
			self::$copy_error_table = '';
			self::$copy_warnings    = [];

			self::$copy_error_details = [];

			try {
				// Copy
				$saved_options = self::db_copy_tables($from_site_id, $to_site_id);
				self::db_copy_blog_meta($from_site_id, $to_site_id);
				// Update
				self::db_update_data($from_site_id, $to_site_id, $saved_options);
			} finally {
				self::set_error_context('');
			}
		}

		/**
		 * Record what the copy is doing so SQL failures can be classified.
		 *
		 * @since 2.19.0
		 * @param string $phase           'list' (reading the template's tables), 'copy' (creating and filling a table), 'update' (URL replacement) or '' (outside a copy).
		 * @param string $table           Full table name.
		 * @param string $table_base_name Table name without the blog prefix.
		 * @return void
		 */
		private static function set_error_context(string $phase, string $table = '', string $table_base_name = ''): void {
			self::$error_context = [
				'phase' => $phase,
				'table' => $table,
				'base'  => $table_base_name,
			];
		}

		/**
		 * Decide whether a SQL failure must fail the whole clone.
		 *
		 * A clone fails only when the site would be broken without the data:
		 * the template's table list could not be read, or a core WordPress site
		 * table could not be created or filled. Failures on plugin tables and in
		 * the URL replacement pass are recorded as warnings and the clone completes.
		 * Failures outside a classified phase stay fatal, as before.
		 *
		 * @since 2.19.0
		 * @param string $sql_error MySQL error message.
		 * @return bool Whether the failure is fatal.
		 */
		private static function is_fatal_copy_error(string $sql_error): bool {

			global $wpdb;

			$context = self::$error_context;

			switch ($context['phase']) {
				case 'copy':
					// $wpdb->tables lists the core per-site tables: posts, postmeta, options, terms, comments...
					$fatal = in_array($context['base'], (array) $wpdb->tables, true);
					break;
				case 'update':
					$fatal = false;
					break;
				default:
					$fatal = true;
					break;
			}

			/**
			 * Filter whether a SQL failure during site duplication fails the clone.
			 *
			 * Return true to make a plugin table required (the clone fails and the
			 * site stays archived), or false to let the clone complete with a warning.
			 *
			 * @since 2.19.0
			 *
			 * @param bool   $fatal           Whether the failure is fatal.
			 * @param string $table           Full table name, empty when not table-specific.
			 * @param string $table_base_name Table name without the blog prefix.
			 * @param string $phase           'list', 'copy', 'update' or ''.
			 * @param string $sql_error       MySQL error message.
			 */
			return (bool) apply_filters('wu_mucd_copy_error_is_fatal', $fatal, $context['table'], $context['base'], $context['phase'], $sql_error);
		}

		/**
		 * Record a SQL failure of the current copy as fatal or as a warning.
		 *
		 * @since 2.19.0
		 * @since n.e.x.t Accepts the failed query and keeps it with the fatal error details.
		 * @param string $sql_error MySQL error message.
		 * @param string $sql_query The query that failed.
		 * @return void
		 */
		private static function record_copy_error(string $sql_error, string $sql_query = ''): void {

			$table = self::$error_context['table'];

			if (self::is_fatal_copy_error($sql_error)) {
				if ('' === self::$copy_error) {
					global $wpdb;

					// Show '%' rather than the placeholder escape hash added by $wpdb->prepare().
					$sql_query = $wpdb->remove_placeholder_escape($sql_query);

					self::$copy_error         = $sql_error;
					self::$copy_error_table   = $table;
					self::$copy_error_details = [
						'phase'           => self::$error_context['phase'],
						'table'           => $table,
						'table_base_name' => self::$error_context['base'],
						'error'           => $sql_error,
						'query'           => strlen($sql_query) > self::ERROR_QUERY_MAX_LENGTH ? substr($sql_query, 0, self::ERROR_QUERY_MAX_LENGTH) . '...' : $sql_query,
					];
				}

				return;
			}

			$key = '' !== $table ? $table : 'unknown';

			if ( ! isset(self::$copy_warnings[ $key ])) {
				self::$copy_warnings[ $key ] = $sql_error;
			}
		}

		/**
		 * Copy blog meta data from source site to target site.
		 *
		 * Deletes existing meta data for the target site and copies all
		 * meta data from the source site.
		 *
		 * @since 0.2.0
		 * @param int $from_site_id Source site ID.
		 * @param int $to_site_id   Target site ID.
		 */
		public static function db_copy_blog_meta($from_site_id, $to_site_id): void {

			global $wpdb;

			$destination_meta = get_site_meta($to_site_id);

			// Delete everything
			$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				_get_meta_table('blog'),
				[
					'blog_id' => $to_site_id,
				]
			);
			wp_cache_delete($to_site_id, 'blog_meta');

			$meta = get_site_meta($from_site_id);

			foreach ($meta as $meta_key => $list) {
				if (str_starts_with($meta_key, 'wu_clone_') || str_starts_with($meta_key, 'wu_mt_')) {
					continue;
				}
				foreach ($list as $value) {
					add_site_meta($to_site_id, $meta_key, maybe_unserialize($value));
				}
			}
			foreach ($destination_meta as $meta_key => $list) {
				if (str_starts_with($meta_key, 'wu_clone_') || str_starts_with($meta_key, 'wu_mt_')) {
					foreach ($list as $value) {
						add_site_meta($to_site_id, $meta_key, maybe_unserialize($value));
					}
				}
			}
		}

		/**
		 * Copy tables from a site to another
		 *
		 * @since 0.2.0
		 * @param  int $from_site_id Duplicated site id.
		 * @param  int $to_site_id   New site id.
		 */
		public static function db_copy_tables($from_site_id, $to_site_id) {
			global $wpdb;

			// Source Site information
			$from_site_prefix        = $wpdb->get_blog_prefix($from_site_id);                    // prefix
			$from_site_prefix_length = strlen((string) $from_site_prefix);                           // prefix length

			// Destination Site information
			$to_site_prefix        = $wpdb->get_blog_prefix($to_site_id);                        // prefix
			$to_site_prefix_length = strlen((string) $to_site_prefix);                               // prefix length

			// Options that should be preserved in the new blog.
			$saved_options = MUCD_Option::get_saved_option();

			foreach ($saved_options as $option_name => $option_value) {
				$saved_options[ $option_name ] = get_blog_option($to_site_id, $option_name);
			}

			// Bugfix : escape '_' , '%' and '/' character for mysql 'like' queries
			$from_site_prefix_like = $wpdb->esc_like($from_site_prefix);

			// SCHEMA - TO FIX for HyperDB
			$schema = DB_NAME;

			// Get sources Tables
			self::set_error_context('list');

			if ((int) MUCD_PRIMARY_SITE_ID === (int) $from_site_id) {
				$from_site_table = self::get_primary_tables($from_site_prefix);
			} else {
				$sql_query       = $wpdb->prepare('SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME LIKE %s', $schema, $from_site_prefix_like . '%');
				$from_site_table = self::do_sql_query($sql_query, 'col');
			}

			// Registry-backed tables include required core/plugin tables hidden from INFORMATION_SCHEMA.
			$from_site_table = array_unique(array_merge((array) $from_site_table, self::get_existing_blog_tables($from_site_id)));

			// SQL views are recreated after every base table exists, never filled with rows.
			$views = [];

			foreach ($from_site_table as $table) {
				$table_base_name = substr((string) $table, $from_site_prefix_length);

				if (self::is_view($table)) {
					$views[ $table ] = $table_base_name;
					continue;
				}

				$copy_rows = self::should_copy_table($table, $table_base_name, $from_site_id, $to_site_id);

				// Runtime-only tables (sessions, logs, queues) skip their rows but keep
				// their structure, because plugins track their schema version in options
				// (which are copied) and will not recreate missing tables on their own.
				if ( ! $copy_rows && ! self::is_runtime_table($table_base_name)) {
					continue;
				}

				$table_name = $to_site_prefix . $table_base_name;

				self::set_error_context('copy', $table_name, $table_base_name);

				$wpdb->get_results('SET foreign_key_checks = 0'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

				// Drop table if exists (a view left by an earlier attempt is dropped as a view).
				self::drop_destination($table_name);

				// Create new table from source table
				// self::do_sql_query('CREATE TABLE IF NOT EXISTS `' . $table_name . '` LIKE `' . $schema . '`.`' . $table . '`');

				$create_statement = self::do_sql_query('SHOW CREATE TABLE `' . $table . '`', 'row_array');

				// A non-fatal failure lets the clone go on; skip the rest of this table.
				if (empty($create_statement[1])) {
					$wpdb->get_results('SET foreign_key_checks = 1'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					continue;
				}

				$create_statement_sql = str_replace($from_site_prefix, $to_site_prefix, (string) $create_statement[1]);

				$created = self::do_sql_query($create_statement_sql);

				// Populate database with data from source table
				if ($copy_rows && false !== $created) {
					self::do_sql_query(self::get_copy_rows_query($table, $table_name, $from_site_prefix, $to_site_prefix));
				}

				$wpdb->get_results('SET foreign_key_checks = 1'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			}

			foreach ($views as $view => $view_base_name) {
				self::copy_view($view, $view_base_name, $from_site_prefix, $to_site_prefix, $from_site_id, $to_site_id);
			}

			// apply key options from new blog.
			self::db_restore_data($to_site_id, $saved_options);

			return $saved_options;
		}

		/**
		 * Get the type of a table in the current database.
		 *
		 * @since n.e.x.t
		 * @param string $table Full table name.
		 * @return string 'BASE TABLE', 'VIEW', another server type, or '' when the table does not exist.
		 */
		private static function get_table_type($table) {

			global $wpdb;

			$row = self::do_sql_query($wpdb->prepare('SHOW FULL TABLES LIKE %s', $wpdb->esc_like((string) $table)), 'row_array', false, false);

			return is_array($row) && isset($row[1]) ? strtoupper((string) $row[1]) : '';
		}

		/**
		 * Whether a table is an SQL view.
		 *
		 * Plugins such as Uncanny Automator create per-site views (wp_N_uap_*_view).
		 * A view holds no rows: copying it with INSERT ... SELECT fails with
		 * "The target table ... is not insertable-into".
		 *
		 * @since n.e.x.t
		 * @param string $table Full table name.
		 * @return bool Whether the table is a view.
		 */
		public static function is_view($table) {

			return 'VIEW' === self::get_table_type($table);
		}

		/**
		 * Drop a destination table or view left by the destination site or an earlier attempt.
		 *
		 * DROP TABLE IF EXISTS silently ignores a view of the same name, so the
		 * following CREATE fails with "Table ... already exists" on every retry.
		 *
		 * @since n.e.x.t
		 * @param string $table_name Full destination table name.
		 * @return void
		 */
		private static function drop_destination($table_name): void {

			if (self::is_view($table_name)) {
				self::do_sql_query('DROP VIEW IF EXISTS `' . $table_name . '`');
				return;
			}

			self::do_sql_query('DROP TABLE IF EXISTS `' . $table_name . '`');
		}

		/**
		 * Recreate a template view on the destination site, pointing at the destination tables.
		 *
		 * Views are created after all base tables so their referenced tables exist.
		 * The DEFINER clause is removed so the view is owned by the current
		 * database user, which may lack the privilege to set another definer.
		 * No rows are copied: a view's rows come from its base tables.
		 *
		 * @since n.e.x.t
		 * @param string $view             Full source view name.
		 * @param string $view_base_name   View name without the blog prefix.
		 * @param string $from_site_prefix Source site table prefix.
		 * @param string $to_site_prefix   Destination site table prefix.
		 * @param int    $from_site_id     Source site ID.
		 * @param int    $to_site_id       Destination site ID.
		 * @return void
		 */
		private static function copy_view($view, $view_base_name, $from_site_prefix, $to_site_prefix, $from_site_id, $to_site_id): void {

			if ( ! self::should_copy_table($view, $view_base_name, $from_site_id, $to_site_id)) {
				return;
			}

			$view_name = $to_site_prefix . $view_base_name;

			self::set_error_context('copy', $view_name, $view_base_name);

			$create_statement = self::do_sql_query('SHOW CREATE VIEW `' . $view . '`', 'row_array');

			if (empty($create_statement[1])) {
				return;
			}

			$create_view_sql = str_replace($from_site_prefix, $to_site_prefix, (string) $create_statement[1]);
			$create_view_sql = (string) preg_replace('/\s+DEFINER\s*=\s*(?:`[^`]*`|\'[^\']*\'|[^\s@]+)@(?:`[^`]*`|\'[^\']*\'|\S+)/i', '', $create_view_sql, 1);

			if ('VIEW' === self::get_table_type($view_name)) {
				$create_view_sql = (string) preg_replace('/^CREATE\s+/i', 'CREATE OR REPLACE ', $create_view_sql, 1);
			} else {
				self::drop_destination($view_name);
			}

			self::do_sql_query($create_view_sql);
		}

		/**
		 * Build the query that copies all rows from a source table to its clone.
		 *
		 * Generated columns (VIRTUAL / STORED / PERSISTENT) cannot receive explicit
		 * values, so `INSERT ... SELECT *` fails for tables that contain them (for
		 * example FluentCRM's `fc_messages.activity_at`). When the source table has
		 * generated columns, the query lists only the writable columns and lets the
		 * database compute the generated values on the destination table.
		 *
		 * The destination table is created from the source `SHOW CREATE TABLE` with
		 * the site prefix replaced, which also renames any column whose name contains
		 * the prefix. Destination column names get the same replacement so they match.
		 *
		 * @since 2.19.0
		 *
		 * @param string $table       Source table name.
		 * @param string $table_name  Destination table name.
		 * @param string $from_prefix Source site table prefix.
		 * @param string $to_prefix   Destination site table prefix.
		 * @return string SQL query.
		 */
		public static function get_copy_rows_query($table, $table_name, $from_prefix = '', $to_prefix = '') {

			$columns = self::do_sql_query('SHOW COLUMNS FROM `' . $table . '`', 'results', false, false);

			$source_columns      = [];
			$destination_columns = [];
			$has_generated       = false;

			foreach ((array) $columns as $column) {
				$extra = isset($column['Extra']) ? (string) $column['Extra'] : '';

				// Match "VIRTUAL GENERATED", "STORED GENERATED" and MariaDB "PERSISTENT GENERATED",
				// but not MySQL 8's "DEFAULT_GENERATED", which marks a writable column with an expression default.
				if (preg_match('/\b(?:VIRTUAL|STORED|PERSISTENT)\s+GENERATED\b/i', $extra)) {
					$has_generated = true;
					continue;
				}

				$field       = (string) $column['Field'];
				$destination = '' !== $from_prefix ? str_replace($from_prefix, $to_prefix, $field) : $field;

				$source_columns[]      = '`' . str_replace('`', '``', $field) . '`';
				$destination_columns[] = '`' . str_replace('`', '``', $destination) . '`';
			}

			if ( ! $has_generated || empty($source_columns)) {
				return 'INSERT IGNORE `' . $table_name . '` SELECT * FROM `' . $table . '`';
			}

			return 'INSERT IGNORE `' . $table_name . '` (' . implode(', ', $destination_columns) . ') SELECT ' . implode(', ', $source_columns) . ' FROM `' . $table . '`';
		}

		/**
		 * Determine whether a source table should be copied to the duplicated site.
		 *
		 * Runtime-only tables have their rows skipped by default because queues, logs,
		 * caches, analytics, and sessions are regenerated on the destination site.
		 * Their structure is still created empty on the destination (see
		 * db_copy_tables()), since plugins do not recreate missing tables. Empty
		 * per-site tables are copied by default so plugins retain the complete schema
		 * they expect on the destination. Installations can opt into skipping empty
		 * optional tables through the dedicated filter.
		 *
		 * @since 2.5.1
		 *
		 * @param string $table           Full source table name.
		 * @param string $table_base_name Source table name without blog prefix.
		 * @param int    $from_site_id    Source site ID.
		 * @param int    $to_site_id      Target site ID.
		 * @return bool Whether the table should be copied.
		 */
		public static function should_copy_table($table, $table_base_name, $from_site_id, $to_site_id) {

			$copy = true;

			if (self::is_runtime_table($table_base_name)) {
				$copy = false;
			} elseif (self::should_skip_empty_table($table, $table_base_name, $from_site_id, $to_site_id)) {
				$copy = false;
			}

			/**
			 * Filter whether a source table should be copied during site duplication.
			 *
			 * For regular tables, returning true copies the table (structure and rows)
			 * and returning false skips it entirely.
			 *
			 * For runtime-only tables (see is_runtime_table()), which db_copy_tables()
			 * always recreates, returning true also copies their rows, while returning
			 * false keeps the empty table structure and skips only the rows.
			 *
			 * This preserves extension control over custom table duplication while
			 * keeping runtime table exclusions centralized.
			 *
			 * @since 2.5.1
			 *
			 * @param bool   $copy            Whether the table should be copied.
			 * @param string $table           Full source table name.
			 * @param string $table_base_name Source table name without blog prefix.
			 * @param int    $from_site_id    Source site ID.
			 * @param int    $to_site_id      Target site ID.
			 */
			return (bool) apply_filters('wu_mucd_should_copy_table', $copy, $table, $table_base_name, $from_site_id, $to_site_id);
		}

		/**
		 * Check whether a source table is runtime-only data that should not be cloned.
		 *
		 * @since 2.5.1
		 *
		 * @param string $table_base_name Source table name without blog prefix.
		 * @return bool Whether the table is runtime-only.
		 */
		public static function is_runtime_table($table_base_name) {

			$runtime_tables = [
				'actionscheduler_actions',
				'actionscheduler_claims',
				'actionscheduler_groups',
				'actionscheduler_logs',
				'blc_filters',
				'blc_instances',
				'blc_links',
				'blc_synch',
				'ewwwio_images',
				'icl_background_task',
				'icl_translate_job',
				'icl_translation_batches',
				'litespeed_avatar',
				'litespeed_img_optm',
				'litespeed_img_optming',
				'litespeed_url',
				'litespeed_url_file',
				'quform_entries',
				'quform_entry_data',
				'quform_entry_entry_labels',
				'quform_entry_labels',
				'redirection_404',
				'redirection_logs',
				'woocommerce_api_keys',
				'woocommerce_downloadable_product_permissions',
				'woocommerce_log',
				'woocommerce_sessions',
				'yoast_indexable',
				'yoast_indexable_hierarchy',
				'yoast_migrations',
				'yoast_primary_term',
				'yoast_seo_links',
				'yoast_seo_meta',
			];

			/**
			 * Filter runtime-only table base names skipped during site duplication.
			 *
			 * @since 2.5.1
			 *
			 * @param array $runtime_tables Runtime-only table base names.
			 */
			$runtime_tables = (array) apply_filters('wu_mucd_runtime_tables_to_ignore', $runtime_tables);

			return in_array($table_base_name, $runtime_tables, true);
		}

		/**
		 * Determine whether an empty source table can be skipped.
		 *
		 * @since 2.5.1
		 *
		 * @param string $table           Full source table name.
		 * @param string $table_base_name Source table name without blog prefix.
		 * @param int    $from_site_id    Source site ID.
		 * @param int    $to_site_id      Target site ID.
		 * @return bool Whether the table should be skipped because it is empty.
		 */
		private static function should_skip_empty_table($table, $table_base_name, $from_site_id, $to_site_id) {

			if ( ! self::skip_empty_tables($from_site_id, $to_site_id)) {
				return false;
			}

			if (self::is_required_table($table_base_name)) {
				return false;
			}

			return ! self::table_has_rows($table);
		}

		/**
		 * Check whether empty optional/custom tables should be skipped.
		 *
		 * @since 2.5.1
		 *
		 * @param int $from_site_id Source site ID.
		 * @param int $to_site_id   Target site ID.
		 * @return bool Whether empty optional/custom tables should be skipped.
		 */
		private static function skip_empty_tables($from_site_id, $to_site_id) {

			/**
			 * Filter whether empty optional/custom source tables are skipped.
			 *
			 * @since 2.5.1
			 *
			 * @param bool $skip_empty_tables Whether to skip empty optional tables.
			 * @param int  $from_site_id      Source site ID.
			 * @param int  $to_site_id        Target site ID.
			 */
			return (bool) apply_filters('wu_mucd_skip_empty_tables', false, $from_site_id, $to_site_id);
		}

		/**
		 * Check whether a table is required for a faithful template clone.
		 *
		 * @since 2.5.1
		 *
		 * @param string $table_base_name Source table name without blog prefix.
		 * @return bool Whether the table should be copied even when empty.
		 */
		private static function is_required_table($table_base_name) {

			$required_tables = [
				'commentmeta',
				'comments',
				'links',
				'options',
				'postmeta',
				'posts',
				'term_relationships',
				'term_taxonomy',
				'termmeta',
				'terms',
			];

			/**
			 * Filter required table base names copied even when empty.
			 *
			 * @since 2.5.1
			 *
			 * @param array $required_tables Required table base names.
			 */
			$required_tables = (array) apply_filters('wu_mucd_required_tables_to_copy', $required_tables);

			return in_array($table_base_name, $required_tables, true);
		}

		/**
		 * Check whether a source table has rows.
		 *
		 * @since 2.5.1
		 *
		 * @param string $table Full source table name.
		 * @return bool Whether the source table has rows.
		 */
		private static function table_has_rows($table) {
			global $wpdb;

			$wpdb->last_error = '';
			$has_rows         = self::do_sql_query('SELECT 1 FROM `' . $table . '` LIMIT 1', 'var', false, false);

			if ('' !== $wpdb->last_error) {
				return true;
			}

			return null !== $has_rows;
		}

		/**
		 * Get tables to copy if duplicated site is primary site
		 *
		 * @since 0.2.0
		 * @param  string $from_site_prefix DB prefix of duplicated site.
		 * @return array  Array of table names to copy.
		 */
		public static function get_primary_tables($from_site_prefix) {

			$default_tables = MUCD_Option::get_primary_tables_to_copy();

			foreach ($default_tables as $k => $default_table) {
				$default_tables[ $k ] = $from_site_prefix . $default_table;
			}

			return $default_tables;
		}

		/**
		 * Get source blog tables that exist on the current database connection.
		 *
		 * WordPress PHPUnit uses temporary per-blog tables for multisite fixtures.
		 * Those tables can be described and copied in the current connection, but
		 * they do not appear in INFORMATION_SCHEMA or SHOW TABLES. Falling back to
		 * the canonical WordPress blog table list keeps duplication working in tests
		 * while preserving the INFORMATION_SCHEMA path for production custom tables.
		 *
		 * @since 2.5.1
		 *
		 * @param int $site_id Source site ID.
		 * @return array Existing source blog table names.
		 */
		private static function get_existing_blog_tables($site_id) {

			global $wpdb;

			$tables            = [];
			$site_id           = (int) $site_id;
			$blog_set          = $wpdb->tables('blog', true, $site_id);
			$agent_initializer = '\SdAiAgent\Core\CloneInitialization';
			if (class_exists($agent_initializer)) {
				$blog_set = array_merge($blog_set, $agent_initializer::definition_tables($site_id));
			}
			/** Plugins may declare configuration tables that must accompany the core site tables. */
			$blog_set = (array) apply_filters('wu_mucd_blog_tables', $blog_set, $site_id);

			foreach ($blog_set as $table_name) {
				if ( ! is_string($table_name) || ! preg_match('/^[A-Za-z0-9_]+$/', $table_name) || ! str_starts_with($table_name, $wpdb->get_blog_prefix($site_id))) {
					continue;
				}
				$suppress_errors = $wpdb->suppress_errors();
				$exists          = (bool) $wpdb->get_results('DESCRIBE `' . $table_name . '`'); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Table names cannot be bound and temporary PHPUnit tables are intentionally probed.
				$wpdb->suppress_errors($suppress_errors);

				if ($exists) {
					$tables[] = $table_name;
				}
			}

			return $tables;
		}


		/**
		 * Updated tables from a site to another
		 *
		 * @since 0.2.0
		 * @param  int   $from_site_id  Duplicated site id.
		 * @param  int   $to_site_id    New site id.
		 * @param  array $saved_options Saved options from source site.
		 */
		public static function db_update_data($from_site_id, $to_site_id, $saved_options): void {

			global $wpdb;

			// URL replacement failures leave old URLs behind but never a broken site.
			self::set_error_context('update');

			$to_blog_prefix = $wpdb->get_blog_prefix($to_site_id);

			// Looking for uploads dirs
			switch_to_blog($from_site_id);

			$dir                       = wp_upload_dir();
			$from_upload_url_w_network = $dir['baseurl'];
			$from_upload_url           = str_replace(network_site_url(), get_bloginfo('url') . '/', $dir['baseurl']);
			$from_blog_url             = get_blog_option($from_site_id, 'siteurl');

			restore_current_blog();

			switch_to_blog($to_site_id);

			$dir                     = wp_upload_dir();
			$to_upload_url_w_network = $dir['baseurl'];
			$to_upload_url           = str_replace(network_site_url(), get_bloginfo('url') . '/', $dir['baseurl']);
			$to_blog_url             = get_blog_option($to_site_id, 'siteurl');

			restore_current_blog();

			$tables = [];

			// Bugfix : escape '_' , '%' and '/' character for mysql 'like' queries
			$to_blog_prefix_like = $wpdb->esc_like($to_blog_prefix);

			$results = self::do_sql_query('SHOW TABLES LIKE \'' . $to_blog_prefix_like . '%\'', 'col', false);

			foreach ( $results as $k => $v ) {
				$tables[ str_replace($to_blog_prefix, '', (string) $v) ] = [];
			}

			foreach ( $tables as $table => $col) {
				self::set_error_context('update', $to_blog_prefix . $table, (string) $table);

				$results = self::do_sql_query('SHOW COLUMNS FROM `' . $to_blog_prefix . $table . '`', 'results', false);

				$columns = [];

				foreach ( (array) $results as $column ) {
					$extra = isset($column['Extra']) ? (string) $column['Extra'] : '';

					// Generated columns are computed by the database and cannot be updated.
					if (preg_match('/\b(?:VIRTUAL|STORED|PERSISTENT)\s+GENERATED\b/i', $extra)) {
						continue;
					}

					$columns[] = $column['Field'];
				}

				$tables[ $table ] = $columns;
			}

			$default_tables = MUCD_Option::get_fields_to_update();

			foreach ( $default_tables as $table => $field) {
				$tables[ $table ] = $field;
			}

			$from_site_prefix = $wpdb->get_blog_prefix($from_site_id);
			$to_site_prefix   = $wpdb->get_blog_prefix($to_site_id);

			$from_upload_url_clean           = wu_replace_scheme($from_upload_url);
			$to_upload_url_clean             = wu_replace_scheme($to_upload_url);
			$from_upload_url_w_network_clean = wu_replace_scheme($from_upload_url_w_network);
			$to_upload_url_w_network_clean   = wu_replace_scheme($to_upload_url_w_network);
			$from_blog_url_clean             = wu_replace_scheme($from_blog_url);
			$to_blog_url_clean               = wu_replace_scheme($to_blog_url);
			$from_upload_path_segment        = 'wp-content/uploads/sites/' . (int) $from_site_id;
			$to_upload_path_segment          = 'wp-content/uploads/sites/' . (int) $to_site_id;

			$string_to_replace = [
				$from_upload_url_clean           => $to_upload_url_clean,
				$from_upload_url_w_network_clean => $to_upload_url_w_network_clean,
				$from_upload_path_segment        => $to_upload_path_segment,
				$from_blog_url_clean             => $to_blog_url_clean,
				$from_site_prefix                => $to_site_prefix,
			];

			// Add JSON-escaped versions of URLs (forward slashes escaped as \/).
			// Page builders like Elementor store URLs in JSON where / becomes \/.
			$json_replacements = [
				str_replace('/', '\\/', $from_upload_url_clean)           => str_replace('/', '\\/', $to_upload_url_clean),
				str_replace('/', '\\/', $from_upload_url_w_network_clean) => str_replace('/', '\\/', $to_upload_url_w_network_clean),
				str_replace('/', '\\/', $from_upload_path_segment)        => str_replace('/', '\\/', $to_upload_path_segment),
				str_replace('/', '\\/', $from_blog_url_clean)             => str_replace('/', '\\/', $to_blog_url_clean),
			];

			$string_to_replace = array_merge($string_to_replace, $json_replacements);

			$string_to_replace = apply_filters('mucd_string_to_replace', $string_to_replace, $from_site_id, $to_site_id);

			foreach ( $tables as $table => $field) {
				self::set_error_context('update', $to_blog_prefix . $table, (string) $table);

				foreach ( $string_to_replace as $from_string => $to_string) {
					self::update($to_blog_prefix . $table, $field, $from_string, $to_string);
				}
			}

			self::db_restore_data($to_site_id, $saved_options);
		}

		/**
		 * Restore options that should be preserved in the new blog
		 *
		 * @since 0.2.0
		 * @param  int   $to_site_id    Target site id.
		 * @param  array $saved_options Saved options to restore.
		 */
		public static function db_restore_data($to_site_id, $saved_options): void {

			switch_to_blog($to_site_id);

			foreach ( $saved_options as $option_name => $option_value ) {
				try {
						update_option($option_name, $option_value);
				} catch (\Throwable $exception) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
					// ...nothing
				}
			}

			restore_current_blog();
		}

		/**
		 * Get the primary key column name for a table.
		 *
		 * Uses a static cache to avoid repeated SHOW KEYS queries for the
		 * same table across multiple replacement passes.
		 *
		 * @since 2.3.1
		 * @param  string $table Full table name.
		 * @return string|null   Primary key column name, or null if not found.
		 */
		public static function get_primary_key($table) {
			static $cache = [];

			if (array_key_exists($table, $cache)) {
				return $cache[ $table ];
			}

			global $wpdb;

			$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				"SHOW KEYS FROM `{$table}` WHERE Key_name = 'PRIMARY'" // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names cannot be bound as placeholders.
			);

			$cache[ $table ] = $row ? $row->Column_name : null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Column_name is returned by SHOW KEYS.

			return $cache[ $table ];
		}

		/**
		 * Run a URL replacement on a cloned table after copy_data() has finished.
		 *
		 * Failures are classified like the copy's own replacement pass: by default
		 * they are added to get_copy_warnings() for the table. A
		 * wu_mucd_copy_error_is_fatal override records them in get_copy_error()
		 * instead, which the caller must check afterwards.
		 *
		 * @since 2.19.0
		 * @param string $table           Full table name.
		 * @param array  $fields          Fields to update.
		 * @param string $from_string     Original string to replace.
		 * @param string $to_string       New string.
		 * @param string $table_base_name Table name without the blog prefix, passed to the fatal-error filter.
		 * @return void
		 */
		public static function update_as_warning($table, $fields, $from_string, $to_string, $table_base_name = ''): void {
			$previous = self::$error_context;

			self::set_error_context('update', (string) $table, (string) $table_base_name);

			try {
				self::update($table, $fields, $from_string, $to_string);
			} finally {
				self::$error_context = $previous;
			}
		}

		/**
		 * Updates a table
		 *
		 * Identifies rows by primary key when available so that large
		 * serialized values (like Elementor Kit settings) are not used
		 * in the WHERE clause—preventing mismatches and accidental
		 * multi-row updates.
		 *
		 * @since 0.2.0
		 * @param  string $table       Table to update.
		 * @param  array  $fields      Fields to update.
		 * @param  string $from_string Original string to replace.
		 * @param  string $to_string   New string.
		 */
		public static function update($table, $fields, $from_string, $to_string): void {
			if (is_array($fields) || ! empty($fields)) {
				global $wpdb;

				$pk_column = self::get_primary_key($table);

				foreach ($fields as $field) {

					// Bugfix : escape '_' , '%' and '/' character for mysql 'like' queries
					$from_string_like = $wpdb->esc_like($from_string);

					$wpdb->query("SET SQL_MODE='ALLOW_INVALID_DATES';"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

					// Include primary key in SELECT when available for reliable row identification.
					if ($pk_column) {
						$sql_query = $wpdb->prepare(
							'SELECT `' . $pk_column . '`, `' . $field . '` FROM `' . $table . '` WHERE `' . $field . '` LIKE %s', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.QuotedSimplePlaceholder
							'%' . $from_string_like . '%'
						);
					} else {
						$sql_query = $wpdb->prepare(
							'SELECT `' . $field . '` FROM `' . $table . '` WHERE `' . $field . '` LIKE %s', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.QuotedSimplePlaceholder
							'%' . $from_string_like . '%'
						);
					}

					$results = self::do_sql_query($sql_query, 'results', false);

					if ($results) {
						foreach ($results as $row) {
							$old_value = $row[ $field ];
							$new_value = self::try_replace($row, $field, $from_string, $to_string);

							// Skip UPDATE when the replacement produced no change.
							if ($new_value === $old_value) {
								continue;
							}

							if ($pk_column && isset($row[ $pk_column ])) {
								$update_sql = $wpdb->prepare(
									'UPDATE `' . $table . '` SET `' . $field . '` = %s WHERE `' . $pk_column . '` = %s', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
									$new_value,
									$row[ $pk_column ]
								);
							} else {
								$update_sql = $wpdb->prepare(
									'UPDATE `' . $table . '` SET `' . $field . '` = %s WHERE `' . $field . '` = %s', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
									$new_value,
									$old_value
								);
							}

							self::do_sql_query($update_sql);
						}
					}
				}
			}
		}

		/**
		 * Replace $from_string with $to_string in $val
		 *
		 * @since 0.2.0
		 * @param  string $val         Original value to modify.
		 * @param  string $from_string String to replace.
		 * @param  string $to_string   Replacement string.
		 * @return string The new string.
		 */
		public static function replace($val, $from_string, $to_string) {
			if (is_string($val)) {
				// Replace decoded JSON values, not its syntax: checkout values may contain quotes.
				$json = json_decode($val);
				if (JSON_ERROR_NONE === json_last_error() && (is_object($json) || is_array($json))) {
					$original_json = wp_json_encode($json);
					$decoded_from  = str_replace('\\/', '/', $from_string);
					$decoded_to    = str_replace('\\/', '/', $to_string);
					$replace_json  = static function ($value) use (&$replace_json, $decoded_from, $decoded_to) {
						if (is_array($value) || is_object($value)) {
							foreach ($value as $key => $item) {
								if (is_object($value)) {
									$value->{$key} = $replace_json($item);
								} else {
									$value[ $key ] = $replace_json($item);
								}
							}
							return $value;
						}
						return is_string($value) ? str_replace($decoded_from, $decoded_to, $value) : $value;
					};
					$updated       = $replace_json($json);
					$encoded       = wp_json_encode($updated);
					if ($original_json === $encoded) {
						return $val;
					}
					return is_string($encoded) ? $encoded : $val;
				}
				// Guard: if the target string is already present and the source
				// is not, skip replacement to prevent double-substitution.
				if ($from_string !== $to_string && strpos($val, $to_string) !== false && strpos($val, $from_string) === false) {
					return $val;
				}

				return str_replace($from_string, $to_string, $val);
			}

			return $val;
		}

		/**
		 * Replace recursively $from_string with $to_string in $val
		 *
		 * @since 0.2.0
		 * @param  mixed  $val         Original value (string or array) to modify.
		 * @param  string $from_string String to replace.
		 * @param  string $to_string   Replacement string.
		 * @return mixed  The modified value.
		 */
		public static function replace_recursive($val, $from_string, $to_string) {
			$unset = [];
			if (is_array($val)) {
				foreach ($val as $k => $v) {
					$val[ $k ] = self::try_replace($val, $k, $from_string, $to_string);
				}
			} else {
				$val = self::replace($val, $from_string, $to_string);
			}

			foreach ($unset as $k) {
				unset($val[ $k ]);
			}

			return $val;
		}

		/**
		 * Try to replace $from_string with $to_string in a row
		 *
		 * @since 0.2.0
		 * @param  array  $row         The row data.
		 * @param  string $field       The field name.
		 * @param  string $from_string String to replace.
		 * @param  string $to_string   Replacement string.
		 * @return mixed  The modified data.
		 */
		public static function try_replace($row, $field, $from_string, $to_string) {
			if (is_serialized($row[ $field ])) {
				$double_serialize = false;
				$original_value   = $row[ $field ];
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Required for legacy serialized option/meta replacement during site duplication.
				$row[ $field ] = @unserialize($row[ $field ], ['allowed_classes' => false]);

				// Safety: if unserialize failed, return the original value
				// instead of re-serializing false — which would destroy the data.
				if (false === $row[ $field ] && 'b:0;' !== $original_value) {
					return $original_value;
				}

				// FOR SERIALISED OPTIONS, like in wp_carousel plugin
				if (is_serialized($row[ $field ])) {
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Required for legacy double-serialized option/meta replacement during site duplication.
					$inner_unserialized = @unserialize($row[ $field ], ['allowed_classes' => false]);

					if (false === $inner_unserialized && 'b:0;' !== $row[ $field ]) {
						// Inner unserialize failed — fall back to single-serialized handling.
						$double_serialize = false;
					} else {
						$row[ $field ]    = $inner_unserialized;
						$double_serialize = true;
					}
				}

				if ($row[ $field ] instanceof __PHP_Incomplete_Class) {
					return $original_value;
				}

				if (is_array($row[ $field ])) {
					$row[ $field ] = self::replace_recursive($row[ $field ], $from_string, $to_string);
				} elseif (is_object($row[ $field ])) {
					$array_object = (array) $row[ $field ];
					$array_object = self::replace_recursive($array_object, $from_string, $to_string);
					foreach ($array_object as $key => $value) {
						try {
							$row[ $field ]->$key = $value;
						} catch (\Throwable $exception) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Best-effort object property replacement.
							// ...nothing
						}
					}
				} else {
					$row[ $field ] = self::replace($row[ $field ], $from_string, $to_string);
				}

				$row[ $field ] = serialize($row[ $field ]); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Required for legacy serialized option/meta replacement during site duplication.

				// Pour des options comme wp_carousel...
				if ($double_serialize) {
					$row[ $field ] = serialize($row[ $field ]); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Required for legacy double-serialized option/meta replacement during site duplication.
				}
			} elseif (is_array($row[ $field ])) {
				$row[ $field ] = self::replace_recursive($row[ $field ], $from_string, $to_string);
			} elseif ($row[ $field ] instanceof __PHP_Incomplete_Class) {
				return $row[ $field ];
			} elseif (is_object($row[ $field ])) {
				$array_object = (array) $row[ $field ];
				$array_object = self::replace_recursive($array_object, $from_string, $to_string);
				foreach ($array_object as $key => $value) {
					try {
						$row[ $field ]->$key = $value;
					} catch (\Throwable $exception) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Best-effort object property replacement.
						// ...nothing
					}
				}
			} else {
				$row[ $field ] = self::replace($row[ $field ], $from_string, $to_string);
			}

			return $row[ $field ];
		}

		/**
		 * Runs a WPDB query
		 *
		 * @since 0.2.0
		 * @param  string $sql_query The SQL query to execute.
		 * @param  string $type      Type of result to return.
		 * @param  bool   $log       Whether to log the query.
		 * @param  bool   $capture_copy_error Whether to retain a query failure as a fatal copy error.
		 * @return mixed  Results of the query.
		 */
		public static function do_sql_query($sql_query, $type = '', $log = true, $capture_copy_error = true) {
			global $wpdb;

			$wpdb->suppress_errors();

			switch ($type) {
				case 'col':
					$results = $wpdb->get_col($sql_query);  // phpcs:ignore WordPress.DB
					break;
				case 'row':
					$results = $wpdb->get_row($sql_query);  // phpcs:ignore WordPress.DB
					break;
				case 'row_array':
					$results = $wpdb->get_row($sql_query, ARRAY_N); // phpcs:ignore WordPress.DB
					break;
				case 'var':
					$results = $wpdb->get_var($sql_query); // phpcs:ignore WordPress.DB
					break;
				case 'results':
					$results = $wpdb->get_results($sql_query, ARRAY_A); // phpcs:ignore WordPress.DB
					break;
				default:
					$results = $wpdb->query($sql_query); // phpcs:ignore WordPress.DB
					break;
			}

			if ($log) {
				MUCD_Duplicate::write_log('SQL :' . $sql_query);
				MUCD_Duplicate::write_log('Result :' . var_export($results, true)); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
			}

			if ('' !== $wpdb->last_error) {
				$last_error = $wpdb->last_error;
				if ($capture_copy_error) {
					self::record_copy_error($last_error, (string) $sql_query);
				}

				self::sql_error($sql_query, $last_error);

				$wpdb->last_error = $last_error;
			}

			$wpdb->suppress_errors(false);

			return $results;
		}

		/**
		 * Stop process on SQL Error, print and log error, removes the new blog
		 *
		 * @since 0.2.0
		 * @param  string $sql_query The SQL query that failed.
		 * @param  string $sql_error The error message.
		 */
		public static function sql_error($sql_query, $sql_error): void {
			wu_log_add('site-duplication-errors', sprintf('Got error "%s" while running: %s', $sql_error, $sql_query), LogLevel::ERROR);
		}
	}
}
