<?php
/**
 * @package TenUp\MU_Migration
 */
namespace TenUp\MU_Migration\Commands;

use TenUp\MU_Migration\Helpers;
use WP_CLI;
use Alchemy\Zippy\Zippy;

class ImportCommand extends MUMigrationBase {

	/**
	 * Set when the database import itself failed (as opposed to a validation
	 * failure before any database work), so callers can keep the recovery
	 * state of a half-applied import.
	 *
	 * Static so it is not registered as a WP-CLI subcommand.
	 *
	 * @since n.e.x.t
	 * @var bool
	 */
	protected static $database_error = false;

	/**
	 * Set after the database import succeeds, even if a later import phase fails.
	 *
	 * @since n.e.x.t
	 * @var bool
	 */
	protected static $database_imported = false;

	/**
	 * Whether the last tables() run failed while importing into the database.
	 *
	 * @since n.e.x.t
	 * @return bool
	 */
	public static function has_database_error() {
		return self::$database_error;
	}

	/**
	 * Whether the last all() run successfully replaced the database tables.
	 *
	 * @since n.e.x.t
	 * @return bool
	 */
	public static function has_database_imported() {
		return self::$database_imported;
	}

	/**
	 * Imports all users from .csv file.
	 *
	 * This command will create a map file containing the new user_id for each user, we do this because with this map file
	 * we can update the post_author of all posts with the corresponding new user ID.
	 *
	 * ## OPTIONS
	 *
	 * <inputfile>
	 * : The name of the exported .csv file
	 *
	 * ## EXAMPLES
	 *
	 *   wp mu-migration import users users.csv --map_file=ids_maps.json
	 *
	 * @synopsis <inputfile> --map_file=<map> [--blog_id=<blog_id>]
	 *
	 * @param array $args
	 * @param array $assoc_args
	 * @param bool  $verbose
	 */
	public function users($args = [], $assoc_args = [], $verbose = true) {
		global $wpdb;

		$is_multisite = is_multisite();

		$this->process_args(
			[
				0 => '', // .csv to import users.
			],
			$args,
			[
				'blog_id'  => 1,
				'map_file' => 'ids_maps.json',
			],
			$assoc_args
		);

		$filename = $this->args[0];

		if ( empty($filename) || ! file_exists($filename) ) {
			WP_CLI::error(__('Invalid input file', 'mu-migration'));
		}

		$input_file_handler = fopen($filename, 'r');

		$delimiter = ',';

		/**
		 * This array will hold the new id for each old id.
		 *
		 * Example:
		 *    array(
		 *      'OLD_ID' => 'NEW_ID'
		 *    );
		 */
		$ids_maps       = [];
		$labels         = [];
		$count          = 0;
		$existing_users = 0;

		if ( false !== $input_file_handler ) {
			$this->line(sprintf(__('Parsing %s...', 'mu-migration'), $filename), $verbose);

			$line = 0;

			Helpers\maybe_switch_to_blog($this->assoc_args['blog_id']);

			wp_suspend_cache_addition(true);
			// Match the fputcsv() arguments used by ExportCommand::users() so
			// users.csv files round-trip correctly under PHP 8.4+, where the
			// default $escape value is being deprecated and removed.
			while ( false !== ($data = fgetcsv($input_file_handler, 0, $delimiter, '"', '\\')) ) {
				// Read the labels and skip.
				if ( 0 === $line++ ) {
					$labels = $data;
					continue;
				}

				$user_data = array_combine($labels, $data);

				$old_id = $user_data['ID'];
				unset($user_data['ID']);

				$user_exists = $wpdb->get_col(
					$wpdb->prepare(
						"SELECT ID FROM {$wpdb->users} WHERE user_login = %s OR (user_email = %s AND user_email != '');",
						$user_data['user_login'],
						$user_data['user_email']
					)
				);

				$user_exists = $user_exists ? $user_exists[0] : false;

				if ( ! $user_exists ) {

					/*
					 * wp_insert_users accepts only the default user meta keys.
					 */
					$default_user_data = [];
					foreach ( ExportCommand::getCSVHeaders() as $key ) {
						if ( isset($user_data[ $key ]) ) {
							$default_user_data[ $key ] = $user_data[ $key ];
						}
					}

					// All custom user meta data.
					$user_meta_data = array_diff_assoc($user_data, $default_user_data);

					$new_id = wp_insert_user($default_user_data);

					if ( ! is_wp_error($new_id) ) {
						$wpdb->update($wpdb->users, ['user_pass' => $user_data['user_pass']], ['ID' => $new_id]);

						$user = new \WP_User($new_id);

						// Inserts all custom meta data
						foreach ( $user_meta_data as $meta_key => $meta_value ) {
							update_user_meta($new_id, $meta_key, maybe_unserialize($meta_value));
						}

						/**
						 * Fires before exporting the custom user data.
						 *
						 * @since 0.1.0
						 *
						 * @param array    $user_data The user data array.
						 * @param \WP_User $user      The user object.
						 */
						do_action('mu_migration/import/user/custom_data_before', $user_data, $user);

						/**
						 * Ignores it is already documented in
						 * inc/mu-migration/includes/commands/class-mu-migration-export.php:335.
						 *
						 * @ignore
						 */
						$custom_user_data = apply_filters('mu_migration/export/user/data', [], $user);

						if ( ! empty($custom_user_data) ) {
							foreach ( $custom_user_data as $meta_key => $meta_value ) {
								if ( isset($user_data[ $meta_key ]) ) {
									update_user_meta($new_id, $meta_key, sanitize_text_field($meta_value));
								}
							}
						}

						/**
						 * Fires after exporting the custom user data.
						 *
						 * @since 0.1.0
						 *
						 * @param array    $user_data The user data array.
						 * @param \WP_User $user      The user object.
						 */
						do_action('mu_migration/import/user/custom_data_after', $user_data, $user);

						++$count;
						$ids_maps[ $old_id ] = $new_id;
						if ( $is_multisite ) {
							Helpers\light_add_user_to_blog($this->assoc_args['blog_id'], $new_id, $user_data['role']);
						}
					} else {
						$this->warning(
							sprintf(
								__('An error has occurred when inserting %1$s: %2$s.', 'mu-migration'),
								$user_data['user_login'],
								implode(', ', $new_id->get_error_messages())
							),
							$verbose
						);
					}
				} else {
					$this->warning(
						sprintf(
							__('%1$s exists, using his ID (%2$d)...', 'mu-migration'),
							$user_data['user_login'],
							$user_exists
						),
						$verbose
					);

					++$existing_users;
					$ids_maps[ $old_id ] = $user_exists;
					if ( $is_multisite ) {
						Helpers\light_add_user_to_blog($this->assoc_args['blog_id'], $user_exists, $user_data['role']);
					}
				}

				unset($user_exists);
				unset($user_data);
				unset($data);
			}

			wp_suspend_cache_addition(false);

			Helpers\maybe_restore_current_blog();

			if ( ! empty($ids_maps) ) {
				// Saving the ids_maps to a file.
				$output_file_handler = fopen($this->assoc_args['map_file'], 'w+');
				fwrite($output_file_handler, json_encode($ids_maps));
				fclose($output_file_handler);

				$this->success(
					sprintf(
						__('A map file has been created: %s', 'mu-migration'),
						$this->assoc_args['map_file']
					),
					$verbose
				);
			}

			$this->success(
				sprintf(
					__('%1$d users have been imported and %2$d users already existed', 'mu-migration'),
					absint($count),
					absint($existing_users)
				),
				$verbose
			);
		} else {
			WP_CLI::error(
				sprintf(
					__('Can not read the file %s', 'mu-migration'),
					$filename
				)
			);
		}
	}

	/**
	 * Imports the tables from a single site instance.
	 *
	 * This command will perform the search-replace as well as
	 * the necessary updates to make the new tables work with multisite.
	 *
	 * ## OPTIONS
	 *
	 * <inputfile>
	 * : The name of the exported .sql file
	 *
	 * ## EXAMPLES
	 *
	 *   wp mu-migration import tables site.sql --old_prefix=wp_ --old_url=old_domain.com --new_url=new_domain.com
	 *
	 * @synopsis <inputfile> --blog_id=<blog_id> --old_prefix=<old> --new_prefix=<new> --overwrite [--original_blog_id=<ID>] [--source_is_multisite=<bool>] [--allowed_tables=<table_list>] [--old_url=<olddomain>] [--new_url=<newdomain>]
	 *
	 * @param array $args
	 * @param array $assoc_args
	 * @param bool  $verbose
	 */
	public function tables($args = [], $assoc_args = [], $verbose = true) {
		global $wpdb, $wu_site_exporter_site_id;

		self::$database_error    = false;
		self::$database_imported = false;

		$this->process_args(
			[
				0 => '', // .sql file to import.
			],
			$args,
			[
				'blog_id'          => '',
				'old_url'          => '',
				'new_url'          => '',
				'old_prefix'       => $wpdb->prefix,
				'new_prefix'       => '',
				'original_blog_id' => 0,
				'source_is_multisite' => false,
				'allowed_tables'   => null,
				'overwrite'        => false,
			],
			$assoc_args
		);

		$filename = $this->args[0];

		if ( empty($filename) || ! file_exists($filename) ) {
			WP_CLI::error(__('Invalid input file', 'mu-migration'));
		}

		if ( empty($this->assoc_args['blog_id']) ) {
			WP_CLI::error(__('Please, provide a blog_id ', 'mu-migration'));
		}

		if ( empty($this->assoc_args['overwrite']) ) {
			WP_CLI::error(__('Importing tables replaces existing database tables. Re-run with --overwrite to confirm.', 'mu-migration'));
		}

		$wu_site_exporter_site_id = $this->assoc_args['blog_id'];

		/*
		 * Check what the SQL touches before anything is rewritten or run:
		 * first against the source site, then against the target site.
		 */
		$this->assert_source_tables_are_valid(
			$filename,
			$this->assoc_args['old_prefix'],
			(int) $this->assoc_args['original_blog_id'],
			$this->assoc_args['allowed_tables'],
			$this->normalize_boolean($this->assoc_args['source_is_multisite'])
		);

		// Rewrite a working copy so a failed standalone import can retry the
		// untouched source SQL with its original arguments.
		$import_filename = $filename;

		if ( ! empty($this->assoc_args['new_prefix']) && $this->assoc_args['old_prefix'] !== $this->assoc_args['new_prefix'] ) {
			$import_filename = $this->replace_db_prefix($filename, $this->assoc_args['old_prefix'], $this->assoc_args['new_prefix']);
		}

		try {
			$this->assert_tables_belong_to_target($import_filename, (int) $this->assoc_args['blog_id']);

			$import = Helpers\runcommand('db import', [$import_filename]);

			if ( 0 !== $import->return_code ) {
				self::$database_error = true;

				WP_CLI::error(
					sprintf(
						/* translators: %s: database error message(s) */
						__('The database import failed and was stopped. The site may be partially imported; the import package has been kept for recovery. %s', 'mu-migration'),
						trim((string) $import->stderr)
					)
				);

				return;
			}

			self::$database_imported = true;
			$this->log(__('Database imported', 'mu-migration'), $verbose);

			// Perform search and replace.
			if ( ! empty($this->assoc_args['old_url']) && ! empty($this->assoc_args['new_url']) ) {
				$this->log(__('Running search-replace', 'mu-migration'), $verbose);

				$old_url         = Helpers\parse_url_for_search_replace($this->assoc_args['old_url']);
				$new_url         = Helpers\parse_url_for_search_replace($this->assoc_args['new_url']);
				$imported_tables = $this->get_imported_table_names($import_filename);

				if ( empty($imported_tables) ) {
					WP_CLI::warning(__('Could not determine imported tables; skipping search-replace to avoid changing unrelated network tables.', 'mu-migration'));
				} else {
					$search_replace = Helpers\launch_self(
						'search-replace',
						array_merge(
							[
								$old_url,
								$new_url,
							],
							$imported_tables
						),
						[],
						false,
						false,
						['url' => $new_url]
					);

					if ( 0 === $search_replace ) {
						$this->log(__('Search and Replace has been successfully executed', 'mu-migration'), $verbose);
					}

					$this->log(__('Running Search and Replace for uploads paths', 'mu-migration'), $verbose);

					$from = $to = 'wp-content/uploads';

					if ( isset($this->assoc_args['original_blog_id']) && $this->assoc_args['original_blog_id'] > 1 ) {
						$from = 'wp-content/uploads/sites/' . (int) $this->assoc_args['original_blog_id'];
					}

					if ( $this->assoc_args['blog_id'] > 1 ) {
						$to = 'wp-content/uploads/sites/' . (int) $this->assoc_args['blog_id'];
					}

					if ( $from && $to ) {
						$search_replace = Helpers\launch_self(
							'search-replace',
							array_merge([$from, $to], $imported_tables),
							[],
							false,
							false,
							['url' => $new_url]
						);

						if ( 0 === $search_replace ) {
							$this->log(sprintf(__('Uploads paths have been successfully updated: %1$s -> %2$s', 'mu-migration'), $from, $to), $verbose);
						}
					}
				}
			}

			Helpers\maybe_switch_to_blog((int) $this->assoc_args['blog_id']);

			// Update the new tables to work properly with multisite.
			$new_wp_roles_option_key = $wpdb->prefix . 'user_roles';
			$old_wp_roles_option_key = $this->assoc_args['old_prefix'] . 'user_roles';

			// Updating user_roles option key.
			$wpdb->update(
				$wpdb->options,
				[
					'option_name' => $new_wp_roles_option_key,
				],
				[
					'option_name' => $old_wp_roles_option_key,
				],
				[
					'%s',
				],
				[
					'%s',
				]
			);

			Helpers\maybe_restore_current_blog();
		} finally {
			$this->delete_transformed_sql($filename, $import_filename);
		}
	}

	/**
	 * Imports a new site into multisite from a zip package.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : The name of the exported .zip file
	 *
	 * [--blog_id=<blog_id>]
	 * : Import into this existing site instead of creating a new one. Requires --overwrite.
	 *
	 * [--overwrite]
	 * : Confirm that the existing site given by --blog_id may have its tables replaced.
	 *
	 * ## EXAMPLES
	 *
	 *      wp mu-migration import all site.zip --uid_fields=_content_audit_owner
	 *
	 * @synopsis <zipfile> [--blog_id=<blog_id>] [--overwrite] [--new_url=<new_url>] [--verbose] [--mysql-single-transaction] [--uid_fields=<uid_fields>]
	 *
	 * @param array $args
	 * @param array $assoc_args
	 */
	public function all($args = [], $assoc_args = []) {
		self::$database_error    = false;
		self::$database_imported = false;

		$this->process_args(
			[],
			$args,
			[
				'blog_id'                  => '',
				'overwrite'                => false,
				'new_url'                  => '',
				'mysql-single-transaction' => false,
				'uid_fields'               => '',
			],
			$assoc_args
		);

		$is_multisite = is_multisite();

		$verbose = false;

		if ( isset($assoc_args['verbose']) ) {
			$verbose = true;
		}

		$assoc_args = $this->assoc_args;

		$filename = $this->args[0];

		/*
		 * Importing into an existing site replaces its tables. Refuse unless the
		 * caller explicitly confirmed it, and do so before extracting or
		 * touching the database. Creating a new site needs no confirmation.
		 */
		if ( ! empty($assoc_args['blog_id']) && $is_multisite ) {
			$target_blog_id = (int) $assoc_args['blog_id'];

			if ( ! get_site($target_blog_id) ) {
				WP_CLI::error(
					sprintf(
						/* translators: %d: blog ID */
						__('Site %d does not exist. Omit --blog_id to create a new site.', 'mu-migration'),
						$target_blog_id
					)
				);
			}

			if ( empty($assoc_args['overwrite']) ) {
				WP_CLI::error(
					sprintf(
						/* translators: %d: blog ID */
						__('Site %d already exists and importing would replace its tables. Re-run with --overwrite to confirm, or omit --blog_id to create a new site.', 'mu-migration'),
						$target_blog_id
					)
				);
			}
		}

		if ( ! Helpers\is_zip_file($filename) ) {
			WP_CLI::error(__('The provided file does not appear to be a zip file', 'mu-migration'));
		}

		$temp_dir = 'mu-migration' . time() . '/';

		WP_CLI::log(__('Extracting zip package...', 'mu-migration'));

		/*
		 * Extract the file to the $temp_dir
		 */
		Helpers\extract($filename, $temp_dir);

		/*
		 * Looks for required (.json, .csv and .sql) files and for the optional folders
		 * that can live in the zip package (plugins, themes and uploads).
		 */
		$site_meta_data = glob($temp_dir . '/*.json');
		$users          = glob($temp_dir . '/*.csv');
		$sql            = glob($temp_dir . '/*.sql');
		$plugins_folder = glob($temp_dir . '/wp-content/plugins');
		$themes_folder  = glob($temp_dir . '/wp-content/themes');
		$uploads_folder = glob($temp_dir . '/wp-content/uploads');

		if ( empty($site_meta_data) || empty($users) || empty($sql) ) {
			WP_CLI::error(__("There's something wrong with your zip package, unable to find required files", 'mu-migration'));
		}

		$site_meta_data = json_decode(file_get_contents($site_meta_data[0]));

		if ( ! is_object($site_meta_data) || ! isset($site_meta_data->url, $site_meta_data->db_prefix) ) {
			Helpers\delete_folder($temp_dir);
			WP_CLI::error(__("There's something wrong with your zip package, the site meta data is invalid", 'mu-migration'));
		}

		/*
		 * Validate the SQL against the source site before creating a site or
		 * touching the database, so a rejected archive leaves nothing behind
		 * but a removed temp folder. Packages exported by this version declare
		 * their tables; older ones are checked against the source prefix.
		 */
		$allowed_tables = ( isset($site_meta_data->tables) && is_array($site_meta_data->tables) ) ? $site_meta_data->tables : null;
		$source_blog_id = isset($site_meta_data->blog_id) ? (int) $site_meta_data->blog_id : 0;
		$source_is_multisite = isset($site_meta_data->is_multisite) ? (bool) $site_meta_data->is_multisite : null;

		$problems = Helpers\validate_source_tables(
			Helpers\extract_sql_table_names($sql[0]),
			$site_meta_data->db_prefix,
			$source_blog_id,
			$allowed_tables,
			$source_is_multisite
		);

		if ( ! empty($problems) ) {
			Helpers\delete_folder($temp_dir);

			WP_CLI::error(
				sprintf(
					/* translators: %s: description of the unexpected tables */
					__('The package cannot be imported safely, it contains %s', 'mu-migration'),
					implode('; ', $problems)
				)
			);
		}

		$old_url = $site_meta_data->url;

		/*
		 * Normalise new_url once here so every downstream path receives a
		 * consistent, scheme-qualified URL.  The import modal placeholder
		 * shows bare-domain format ("newsite.example.com" / "newsite.example.com:8080"),
		 * so users commonly omit the scheme.  esc_url() treats the leading
		 * subdomain segment as the URL scheme when no "://" is present and
		 * silently returns ""; parse_url() then returns no 'host' key, which
		 * causes create_new_site() and the search-replace path to fail.
		 *
		 * Prepending "http://" once here means:
		 *  - $site_meta_data->url passed to create_new_site() is scheme-qualified.
		 *  - $tables_assoc_args['new_url'] = esc_url($assoc_args['new_url']) (line ~484)
		 *    produces a well-formed URL instead of an empty string.
		 *  - Helpers\parse_url_for_search_replace() receives a usable value.
		 */
		if ( ! empty($assoc_args['new_url']) && ! preg_match( '#^https?://#i', $assoc_args['new_url'] ) ) {
			$assoc_args['new_url'] = 'http://' . $assoc_args['new_url'];
		}

		if ( ! empty($assoc_args['new_url']) ) {
			$site_meta_data->url = $assoc_args['new_url'];
		}

		if ( empty($assoc_args['blog_id']) && $is_multisite ) {
			$blog_id = $this->create_new_site($site_meta_data);
		} elseif ( $is_multisite ) {
			$blog_id = (int) $assoc_args['blog_id'];
		} else {
			// Single-site install: import into the existing site (blog_id = 1).
			// The import will overwrite the current site's database tables.
			$blog_id = 1;
			WP_CLI::log( __( 'Single-site install detected. Importing into the existing site (blog_id=1). Existing content will be overwritten by the imported data.', 'mu-migration' ) );
		}

		if ( ! $blog_id ) {
			WP_CLI::error(__('Unable to create new site', 'mu-migration'));
		}

		$tables_assoc_args = [
			'blog_id'          => $blog_id,
			'original_blog_id' => $source_blog_id,
			'source_is_multisite' => $source_is_multisite,
			'old_prefix'       => $site_meta_data->db_prefix,
			'new_prefix'       => Helpers\get_db_prefix($blog_id),
			'allowed_tables'   => $allowed_tables,
			'overwrite'        => true,
		];

		/*
		 * If changing URL, then set the proper params to force search-replace in the tables method.
		 */
		if ( ! empty($assoc_args['new_url']) ) {
			$tables_assoc_args['new_url'] = esc_url($assoc_args['new_url']);
			$tables_assoc_args['old_url'] = esc_url($old_url);
		}

		WP_CLI::log(__('Importing tables...', 'mu-migration'));

		/*
		 * If the flag --mysql-single-transaction is passed, then the SQL is wrapped with
		 * START TRANSACTION and COMMIT to insert in one single transaction.
		 */
		if ( $assoc_args['mysql-single-transaction'] ) {
			Helpers\addTransaction($sql[0]);
		}

		$this->tables([$sql[0]], $tables_assoc_args, $verbose);

		$map_file = $temp_dir . '/users_map.json';

		$users_assoc_args = [
			'map_file' => $map_file,
			'blog_id'  => $blog_id,
		];

		WP_CLI::log(__('Moving files...', 'mu-migration'));

		if ( ! empty($plugins_folder) ) {
			$blog_plugins    = isset($site_meta_data->blog_plugins) ? (array) $site_meta_data->blog_plugins : false;
			$network_plugins = isset($site_meta_data->network_plugins) ? array_keys((array) $site_meta_data->network_plugins) : false;
			$this->move_and_activate_plugins($plugins_folder[0], (array) $site_meta_data->plugins, $blog_plugins, $network_plugins);
		}

		if ( ! empty($uploads_folder) ) {
			$this->move_uploads($uploads_folder[0], $blog_id);
		}

		if ( ! empty($themes_folder) ) {
			$this->move_themes($themes_folder[0]);
		}

		WP_CLI::log(__('Importing Users...', 'mu-migration'));

		$this->users([$users[0]], $users_assoc_args, $verbose);

		if ( file_exists($map_file) ) {
			$postsCommand = new PostsCommand();

			$postsCommand->update_author(
				[$map_file],
				[
					'blog_id'    => $blog_id,
					'uid_fields' => $assoc_args['uid_fields'],
				],
				$verbose
			);
		}

		WP_CLI::log(__('Flushing rewrite rules...', 'mu-migration'));

		add_action(
			'init',
			function () use ($blog_id) {
				/*
				* Flush the rewrite rules for the newly created site, just in case.
				*/
				Helpers\maybe_switch_to_blog($blog_id);
				flush_rewrite_rules();
				Helpers\maybe_restore_current_blog();
			},
			9999
		);

		WP_CLI::log(__('Removing temporary files....', 'mu-migration'));

		Helpers\delete_folder($temp_dir);

		WP_CLI::success(
			sprintf(
				__('All done, your new site is available at %s. Remember to flush the cache (memcache, redis etc).', 'mu-migration'),
				esc_url($site_meta_data->url)
			)
		);
	}

	/**
	 * Moves the plugins to the right location.
	 *
	 * @param string     $plugins_dir
	 * @param array|bool $blog_plguins
	 * @param array|bool $network_plugins
	 */
	private function move_and_activate_plugins($plugins_dir, $plugins, $blog_plugins, $network_plugins) {
		if ( file_exists($plugins_dir) ) {
			WP_CLI::log(__('Moving Plugins...', 'mu-migration'));
			$installed_plugins = WP_PLUGIN_DIR;
			$check_plugins     = false !== $blog_plugins && false !== $network_plugins;
			foreach ( $plugins as $plugin_name => $plugin ) {
				/*
				 * $plugin_name comes from the imported site manifest (untrusted
				 * JSON). A plugin basename is "<folder>/<file>.php" or
				 * "<file>.php" — never absolute and never containing a
				 * parent-directory segment. Reject anything else so a crafted
				 * manifest cannot drive rename()/activate_plugin() to a path
				 * outside WP_PLUGIN_DIR (path traversal / arbitrary inclusion).
				 */
				if ( ! is_string($plugin_name) || '' === $plugin_name
					|| false !== strpos($plugin_name, "\0")
					|| 0 === strpos($plugin_name, '/')
					|| 0 === strpos($plugin_name, '\\')
					|| preg_match('#(^|[\\\\/])\.\.([\\\\/]|$)#', $plugin_name) ) {
					WP_CLI::warning(sprintf(__('Skipping plugin with unsafe path: %s', 'mu-migration'), (string) $plugin_name));
					continue;
				}

				$plugin_folder  = dirname($plugin_name);
				$fullPluginPath = $plugins_dir . '/' . $plugin_folder;

				if ( $check_plugins && ! in_array($plugin_name, $blog_plugins, true) &&
					! in_array($plugin_name, $network_plugins, true) ) {
					continue;
				}

				if ( ! file_exists($installed_plugins . '/' . $plugin_folder) ) {
					WP_CLI::log(sprintf(__('Moving %s to plugins folder'), $plugin_name));
					rename($fullPluginPath, $installed_plugins . '/' . $plugin_folder);
				}

				if ( $check_plugins && in_array($plugin_name, $blog_plugins, true) ) {
					WP_CLI::log(sprintf(__('Activating plugin: %s '), $plugin_name));
					activate_plugin($installed_plugins . '/' . $plugin_name);
				} elseif ( $check_plugins && in_array($plugin_name, $network_plugins, true) ) {
					WP_CLI::log(sprintf(__('Activating plugin network-wide: %s '), $plugin_name));
					activate_plugin($installed_plugins . '/' . $plugin_name, '', true);
				}
			}
		}
	}

	/**
	 * Moves the uploads folder to the right location.
	 *
	 * @param string $uploads_dir
	 * @param int    $blog_id
	 */
	private function move_uploads($uploads_dir, $blog_id) {
		if ( file_exists($uploads_dir) ) {
			\WP_CLI::log(__('Moving Uploads...', 'mu-migration'));
			Helpers\maybe_switch_to_blog($blog_id);
			$dest_uploads_dir = wp_upload_dir();
			Helpers\maybe_restore_current_blog();

			Helpers\move_folder($uploads_dir, $dest_uploads_dir['basedir']);
		}
	}

	/**
	 * Moves the themes to the right location.
	 *
	 * @param string $themes_dir
	 */
	private function move_themes($themes_dir) {
		if ( file_exists($themes_dir) ) {
			WP_CLI::log(__('Moving Themes...', 'mu-migration'));
			$themes           = new \DirectoryIterator($themes_dir);
			$installed_themes = get_theme_root();

			foreach ( $themes as $theme ) {
				if ( $theme->isDot() ) {
					continue;
				}

				if ( $theme->isDir() ) {
					$fullPluginPath = $themes_dir . '/' . $theme->getFilename();
					$destThemePath = $installed_themes . '/' . $theme->getFilename();

					if ( ! file_exists($destThemePath) ) {
						WP_CLI::log(sprintf(__('Moving %s to themes folder'), $theme->getFilename()));
						Helpers\move_folder($fullPluginPath, $destThemePath);

						Helpers\runcommand('theme enable', [$theme->getFilename()]);
					}
				}
			}
		}
	}

	/**
	 * Creates a new site within multisite.
	 *
	 * @param object $meta_data
	 * @return bool|false|int
	 */
	private function create_new_site($meta_data) {
		$url = $meta_data->url;

		// esc_url() strips URLs whose scheme is not in the allowed list.
		// Users (and the import modal form) often provide just a domain
		// like "newsite.example.com" or "newsite.example.com:8080" without
		// a scheme. Ensure a scheme is present so esc_url() and parse_url()
		// both return a 'host' key.
		if ( ! preg_match( '#^https?://#i', $url ) ) {
			$url = 'http://' . $url;
		}

		$parsed_url = parse_url(esc_url($url));
		$site_id    = get_main_network_id();

		/*
		 * parse_url() returns false for seriously malformed input, and omits
		 * the 'host' key when the URL has no scheme (esc_url() silently strips
		 * scheme-less URLs).  The caller normalises new_url before setting
		 * $meta_data->url, so this should only trigger for unexpected inputs;
		 * fail early with a clear message rather than an "Undefined index" notice.
		 */
		if ( empty($parsed_url['host']) ) {
			WP_CLI::error(
				sprintf(
					/* translators: %s: the URL that could not be parsed */
					__( 'Unable to parse host from URL "%s". Ensure new_url includes a valid scheme (e.g. http://newsite.example.com).', 'mu-migration' ),
					$meta_data->url
				)
			);
		}

		$parsed_url['path'] = isset($parsed_url['path']) ? $parsed_url['path'] : '/';

		if ( domain_exists($parsed_url['host'], $parsed_url['path'], $site_id) ) {
			return false;
		}

		$blog_id = wp_insert_site(
			[
				'domain'     => $parsed_url['host'],
				'path'       => $parsed_url['path'],
				'network_id' => $site_id,
			]
		);

		if ( ! $blog_id ) {
			return false;
		}

		return $blog_id;
	}

	/**
	 * Replaces the db_prefix with a new one using pure PHP string replacement.
	 *
	 * Processes the SQL file line by line to avoid loading the entire file into
	 * memory, and writes output to a separate temporary file.
	 * Works in both CLI and web/AJAX contexts (no sed dependency).
	 *
	 * @param string $filename      The filename of the sql file to which the db prefix should be replaced.
	 * @param string $old_db_prefix The db prefix to be replaced.
	 * @param string $new_db_prefix The new db prefix.
	 * @return string Transformed SQL file path.
	 */
	private function replace_db_prefix($filename, $old_db_prefix, $new_db_prefix) {
		$new_prefix = $new_db_prefix;

		if ( ! empty($new_prefix) ) {
			$mysql_keywords = [
				'DROP TABLE IF EXISTS',
				'CREATE TABLE',
				'LOCK TABLES',
				'INSERT INTO',
				'CREATE TABLE IF NOT EXISTS',
				'ALTER TABLE',
				'CONSTRAINT',
				'REFERENCES',
			];

			$temp_filename = tempnam(dirname($filename), 'mu-migration-sql-');

			if ( false === $temp_filename ) {
				\WP_CLI::error(__('Could not create a temporary SQL file for prefix replacement', 'mu-migration'));
			}

			$input         = fopen($filename, 'r');
			$output        = fopen($temp_filename, 'w');

			if ( false === $input || false === $output ) {
				if ( $input ) {
					fclose($input);
				}

				if ( $output ) {
					fclose($output);
				}

				wp_delete_file($temp_filename);
				\WP_CLI::error(__('Could not open SQL file for prefix replacement', 'mu-migration'));
			}

			while ( false !== ($line = fgets($input)) ) {
				foreach ( $mysql_keywords as $keyword ) {
					$line = str_replace(
						$keyword . ' `' . $old_db_prefix,
						$keyword . ' `' . $new_prefix,
						$line
					);
				}
				fwrite($output, $line);
			}

			fclose($input);
			fclose($output);

			return $temp_filename;
		}

		return $filename;
	}

	/**
	 * Delete a transformed SQL copy without deleting the original source.
	 *
	 * @since n.e.x.t
	 * @param string $source      Original SQL path.
	 * @param string $transformed SQL path used for import.
	 * @return void
	 */
	private function delete_transformed_sql($source, $transformed) {
		if ( $source !== $transformed && is_file($transformed) ) {
			wp_delete_file($transformed);
		}
	}

	/**
	 * Normalize a CLI or metadata boolean while preserving unknown values.
	 *
	 * @since n.e.x.t
	 * @param mixed $value Raw boolean value.
	 * @return bool|null
	 */
	private function normalize_boolean($value) {
		if ( null === $value ) {
			return null;
		}

		return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
	}

	/**
	 * Get table names present in an imported SQL file.
	 *
	 * Used to scope WP-CLI search-replace to the newly imported site tables.
	 * Without explicit table names, `wp search-replace` can scan every network
	 * table and rewrite existing wp_blogs rows when importing a main-site export.
	 *
	 * @param string $filename SQL file path.
	 * @return array<int,string>
	 */
	private function get_imported_table_names($filename) {

		return Helpers\extract_sql_table_names($filename);
	}

	/**
	 * Fails the import when the SQL names tables that are not the source site's.
	 *
	 * Runs before any rewrite or database work. See
	 * Helpers\validate_source_tables() for the rules.
	 *
	 * @since n.e.x.t
	 *
	 * @param string            $filename       SQL file path.
	 * @param string            $old_prefix     Source site table prefix.
	 * @param int               $source_blog_id Source blog ID (0 when unknown).
	 * @param array|string|null $allowed_tables      Tables the archive declares, if any.
	 * @param bool|null         $source_is_multisite Whether the source is multisite.
	 * @return void
	 */
	private function assert_source_tables_are_valid($filename, $old_prefix, $source_blog_id, $allowed_tables, $source_is_multisite) {

		if ( is_string($allowed_tables) ) {
			$allowed_tables = '' === $allowed_tables ? null : array_map('trim', explode(',', $allowed_tables));
		}

		$problems = Helpers\validate_source_tables(
			Helpers\extract_sql_table_names($filename),
			$old_prefix,
			$source_blog_id,
			$allowed_tables,
			$source_is_multisite
		);

		if ( ! empty($problems) ) {
			WP_CLI::error(
				sprintf(
					/* translators: %s: description of the unexpected tables */
					__('The SQL file cannot be imported safely, it contains %s', 'mu-migration'),
					implode('; ', $problems)
				)
			);
		}
	}

	/**
	 * Fails the import when, after the prefix rewrite, the SQL names a table
	 * that does not belong to the target site.
	 *
	 * This also catches statements the prefix rewrite does not cover, which
	 * would otherwise run against the source-prefixed live tables.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $filename SQL file path.
	 * @param int    $blog_id  Target blog ID.
	 * @return void
	 */
	private function assert_tables_belong_to_target($filename, $blog_id) {
		global $wpdb;

		$partition = Helpers\partition_tables_for_blog(
			Helpers\extract_sql_table_names($filename),
			$blog_id,
			$wpdb->base_prefix,
			is_multisite()
		);

		if ( ! empty($partition['rejected']) ) {
			WP_CLI::error(
				sprintf(
					/* translators: 1: blog ID, 2: comma separated list of table names */
					__('Refusing to import: these tables do not belong to site %1$d: %2$s', 'mu-migration'),
					(int) $blog_id,
					implode(', ', array_slice($partition['rejected'], 0, 10))
				)
			);
		}
	}

	/**
	 * Checks whether sed is available or not.
	 *
	 * @param bool $exit_on_error If set to true the script will be terminated if sed is not available.
	 * @return bool
	 */
	private function check_for_sed_presence($exit_on_error = false) {
		$sed = \WP_CLI::launch('echo "wp_" | sed "s/wp_/wp_5_/g"', false, true);

		if ( 'wp_5_' !== trim($sed->stdout, "\x0A") ) {
			if ( $exit_on_error ) {
				\WP_CLI::error(__('sed not present, please install sed', 'mu-migration'));
			}

			return false;
		}

		return true;
	}
}

WP_CLI::add_command('mu-migration import', __NAMESPACE__ . '\\ImportCommand');
