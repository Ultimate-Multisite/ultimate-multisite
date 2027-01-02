<?php
/**
 * @package TenUp\MU_Migration
 */
namespace TenUp\MU_Migration\Helpers;

/**
 * Checks if WooCommerce is active.
 *
 * @return bool
 */
function is_woocommerce_active() {
	return in_array(
		'woocommerce/woocommerce.php',
		apply_filters('active_plugins', get_option('active_plugins'))
	);
}

/**
 * Checks if $filename is a zip file by checking it's first few bytes sequence.
 *
 * @param string $filename
 * @return bool
 */
function is_zip_file($filename) {
	$fh = fopen($filename, 'r');

	if ( ! $fh ) {
		return false;
	}

	$blob = fgets($fh, 5);

	fclose($fh);

	if ( strpos($blob, 'PK') !== false ) {
		return true;
	} else {
		return false;
	}
}

/**
 * Parses a url for use in search-replace by removing its protocol.
 *
 * @param string $url
 * @return string
 */
function parse_url_for_search_replace($url) {
	$parsed_url = parse_url(esc_url($url));

	$path = isset($parsed_url['path']) ? $parsed_url['path'] : '';

	return $parsed_url['host'] . $path;
}

/**
 * Recursively removes a directory and its files.
 *
 * @param string $dirPath
 * @param bool   $deleteParent
 */
function delete_folder($dirPath, $deleteParent = true) {
	$limit = 0;

	/*
	 * We may hit the recursion depth,
	 * so let's keep trying until everything has been deleted.
	 *
	 * The limit check avoids infinite loops.
	 */
	while ( file_exists($dirPath) && $limit++ < 10 ) {
		foreach (
			new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator($dirPath, \FilesystemIterator::SKIP_DOTS),
				\RecursiveIteratorIterator::CHILD_FIRST
			) as $path
		) {
			$path->isFile() ? @unlink($path->getPathname()) : @rmdir($path->getPathname());
		}

		if ( $deleteParent ) {
			rmdir($dirPath);
		}
	}
}

/**
 * Recursively copies a directory and its files.
 *
 * @param string $source
 * @param string $dest
 */
function move_folder($source, $dest) {
	if ( ! file_exists($dest) ) {
		mkdir($dest);
	}

	foreach (
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($source, \RecursiveDirectoryIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::SELF_FIRST
		) as $item
	) {
		if ( $item->isDir() ) {
			$dir = $dest . DIRECTORY_SEPARATOR . $iterator->getSubPathName();
			if ( ! file_exists($dir) ) {
				mkdir($dir);
			}
		} else {
			$dest_file = $dest . DIRECTORY_SEPARATOR . $iterator->getSubPathName();
			if ( ! file_exists($dest_file) ) {
				rename($item, $dest_file);
			}
		}
	}
}

/**
 * Retrieves the db prefix based on the $blog_id.
 *
 * @uses wpdb
 *
 * @param int $blog_id
 * @return string
 */
function get_db_prefix($blog_id) {
	global $wpdb;

	if ( $blog_id > 1 ) {
		$new_db_prefix = $wpdb->base_prefix . $blog_id . '_';
	} else {
		$new_db_prefix = $wpdb->prefix;
	}

	return $new_db_prefix;
}

/**
 * Table-name suffixes (after the base prefix) that are network-wide.
 *
 * These tables never belong to a single site, so they must never be exported
 * with, imported from, or dropped by a single-site archive. Anything that
 * starts with `wu_` is the network-wide Ultimate Multisite schema.
 *
 * @since n.e.x.t
 *
 * @return array<int,string>
 */
function get_network_table_suffixes() {
	return [
		'users',
		'usermeta',
		'blogs',
		'blogmeta',
		'blog_versions',
		'site',
		'sitemeta',
		'registration_log',
		'signups',
		'sitecategories',
	];
}

/**
 * Checks whether the part of a table name that follows the base prefix is a
 * network-wide table.
 *
 * @since n.e.x.t
 *
 * @param string $suffix Table name without the base prefix.
 * @return bool
 */
function is_network_table_suffix($suffix) {
	return in_array($suffix, get_network_table_suffixes(), true) || 0 === strpos($suffix, 'wu_');
}

/**
 * Checks whether a table belongs to the given blog.
 *
 * On multisite every subsite table is `base_prefix + <blog_id> + _*`. That
 * means the network base prefix also begins every subsite table name, so the
 * main site cannot be matched by prefix alone: its tables are the ones that
 * start with the base prefix but are neither another site's tables
 * (`base_prefix + <digits> + _*`) nor network-wide tables.
 *
 * On single-site installs every table with the prefix belongs to the site,
 * except the network-wide ones.
 *
 * @since n.e.x.t
 *
 * @param string $table        Table name.
 * @param int    $blog_id      Blog ID the table should belong to.
 * @param string $base_prefix  Network base prefix.
 * @param bool   $is_multisite Whether the install is a multisite.
 * @return bool
 */
function table_belongs_to_blog($table, $blog_id, $base_prefix, $is_multisite = true) {
	$table   = (string) $table;
	$blog_id = (int) $blog_id;

	if ( '' === $base_prefix || 0 !== strpos($table, $base_prefix) ) {
		return false;
	}

	if ( $is_multisite && $blog_id > 1 ) {
		return 0 === strpos($table, $base_prefix . $blog_id . '_') && strlen($table) > strlen($base_prefix . $blog_id . '_');
	}

	$suffix = substr($table, strlen($base_prefix));

	if ( '' === $suffix || is_network_table_suffix($suffix) ) {
		return false;
	}

	// Another site's table: base prefix, a numeric blog ID, an underscore.
	if ( $is_multisite && preg_match('/^\d+_/', $suffix) ) {
		return false;
	}

	return true;
}

/**
 * Splits a list of tables into those that belong to the blog and the rest.
 *
 * @since n.e.x.t
 *
 * @param array  $tables       Table names.
 * @param int    $blog_id      Blog ID.
 * @param string $base_prefix  Network base prefix.
 * @param bool   $is_multisite Whether the install is a multisite.
 * @return array{allowed: array<int,string>, rejected: array<int,string>}
 */
function partition_tables_for_blog(array $tables, $blog_id, $base_prefix, $is_multisite = true) {
	$allowed  = [];
	$rejected = [];

	foreach ( $tables as $table ) {
		$table = trim((string) $table);

		if ( '' === $table ) {
			continue;
		}

		if ( table_belongs_to_blog($table, $blog_id, $base_prefix, $is_multisite) ) {
			$allowed[ $table ] = $table;
		} else {
			$rejected[ $table ] = $table;
		}
	}

	return [
		'allowed'  => array_values($allowed),
		'rejected' => array_values($rejected),
	];
}

/**
 * Lists the database tables that belong to a blog.
 *
 * Unlike `wp db tables`, this includes custom per-site plugin tables, and for
 * the main site on multisite it leaves out every other site's tables and the
 * network-wide tables.
 *
 * @since n.e.x.t
 *
 * @param int $blog_id Blog ID.
 * @return array<int,string>
 */
function get_blog_table_names($blog_id) {
	global $wpdb;

	$blog_id      = (int) $blog_id;
	$is_multisite = is_multisite();
	$prefix       = ( $is_multisite && $blog_id > 1 ) ? $wpdb->base_prefix . $blog_id . '_' : $wpdb->base_prefix;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Table discovery has no WordPress API.
	$tables = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($prefix) . '%'));

	if ( ! is_array($tables) ) {
		return [];
	}

	return partition_tables_for_blog($tables, $blog_id, $wpdb->base_prefix, $is_multisite)['allowed'];
}

/**
 * Extracts the table names an SQL dump reads or writes.
 *
 * Complete statements are buffered before inspection so operands continued on
 * later lines cannot bypass validation. Names are returned in order of first
 * appearance. Unsupported executable statements are reported as unparseable.
 *
 * @since n.e.x.t
 *
 * @param string $filename SQL file path.
 * @return array<int,string>
 */
function extract_sql_table_names($filename) {
	$handle = is_readable($filename) ? fopen($filename, 'r') : false;

	if ( false === $handle ) {
		return [];
	}

	$pattern   = '/^\s*(?:\/\*!\d+\s+)?(DROP\s+TABLES?(?:\s+IF\s+EXISTS)?|CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?|INSERT(?:\s+IGNORE)?\s+INTO|REPLACE(?:\s+INTO)?|LOCK\s+TABLES|ALTER\s+TABLE|TRUNCATE(?:\s+TABLE)?|DELETE\s+FROM|UPDATE|RENAME\s+TABLE)\s+/is';
	$tables    = [];
	$statement = '';

	while ( false !== ($line = fgets($handle)) ) {
		$trimmed = trim($line);

		if ( '' === $trimmed || 0 === strpos($trimmed, '--') || 0 === strpos($trimmed, '#') ) {
			continue;
		}

		$statement .= $line;

		if ( ! preg_match('/;\s*(?:(?:--|#).*)?$/', $trimmed) ) {
			continue;
		}

		if ( preg_match($pattern, $statement, $matches) ) {
			foreach ( parse_sql_statement_tables(strtoupper(preg_replace('/\s+/', ' ', $matches[1])), substr($statement, strlen($matches[0]))) as $name ) {
				$tables[ $name ] = true;
			}
		} elseif ( ! preg_match('/^\s*(?:\/\*!\d+\s+)?(?:SET\b|START\s+TRANSACTION\b|COMMIT\b|ROLLBACK\b|UNLOCK\s+TABLES\b)/i', $statement) ) {
			$tables[ UNPARSEABLE_SQL_TABLE ] = true;
		}

		$statement = '';
	}

	fclose($handle);

	if ( '' !== trim($statement) ) {
		$tables[ UNPARSEABLE_SQL_TABLE ] = true;
	}

	return array_map('strval', array_keys($tables));
}

/**
 * Name reported for a statement the extractor cannot fully parse.
 *
 * It never starts with a valid table prefix, so validation rejects it.
 *
 * @since n.e.x.t
 */
const UNPARSEABLE_SQL_TABLE = '(unparseable SQL statement)';

/**
 * Parses the table operands of one SQL statement line.
 *
 * Every operand of DROP/LOCK/RENAME lists is returned, quoted identifiers are
 * read in full (hyphens, escaped backticks), and anything the parser cannot
 * account for (a second statement on the line, `INSERT ... SELECT`, trailing
 * operands) yields UNPARSEABLE_SQL_TABLE so the archive is refused.
 *
 * @since n.e.x.t
 *
 * @param string $kind Normalised statement keywords, e.g. `DROP TABLE IF EXISTS`.
 * @param string $rest The line after the statement keywords.
 * @return array<int,string>
 */
function parse_sql_statement_tables($kind, $rest) {
	$ident = '(?:`((?:[^`]|``)+)`|([A-Za-z0-9_$]+))';
	$names = [];
	$read  = static function (&$text) use ($ident, &$names) {
		if ( ! preg_match('/^\s*' . $ident . '/', $text, $m) ) {
			return false;
		}

		$name    = isset($m[2]) && '' !== $m[2] ? $m[2] : str_replace('``', '`', $m[1]);
		$names[] = $name;
		$text    = substr($text, strlen($m[0]));

		return true;
	};
	$collect_references = static function ($text) use ($ident, &$names) {
		if ( ! preg_match_all('/\bREFERENCES\s+' . $ident . '/i', $text, $matches, PREG_SET_ORDER) ) {
			return;
		}

		foreach ( $matches as $match ) {
			$names[] = isset($match[2]) && '' !== $match[2] ? $match[2] : str_replace('``', '`', $match[1]);
		}
	};

	if ( ! $read($rest) ) {
		return [ UNPARSEABLE_SQL_TABLE ];
	}

	$is_list = 0 === strpos($kind, 'DROP') || 0 === strpos($kind, 'LOCK') || 0 === strpos($kind, 'RENAME');

	if ( $is_list ) {
		while ( true ) {
			if ( 0 === strpos($kind, 'LOCK') ) {
				$rest = (string) preg_replace('/^\s+(?:AS\s+' . $ident . '\s+)?(?:READ(?:\s+LOCAL)?|(?:LOW_PRIORITY\s+)?WRITE)\b/i', '', $rest);
			} elseif ( 0 === strpos($kind, 'RENAME') ) {
				if ( ! preg_match('/^\s+TO\b/i', $rest, $m) ) {
					return [ UNPARSEABLE_SQL_TABLE ];
				}

				$rest = substr($rest, strlen($m[0]));

				if ( ! $read($rest) ) {
					return [ UNPARSEABLE_SQL_TABLE ];
				}
			}

			if ( ! preg_match('/^\s*,/', $rest, $m) ) {
				break;
			}

			$rest = substr($rest, strlen($m[0]));

			if ( ! $read($rest) ) {
				return [ UNPARSEABLE_SQL_TABLE ];
			}
		}

		if ( ! preg_match('/^\s*(?:(?:RESTRICT|CASCADE)\s*)?;?\s*(?:(?:--|#).*)?$/i', $rest) ) {
			$names[] = UNPARSEABLE_SQL_TABLE;
		}

		return $names;
	}

	// Remove quoted values and identifiers before looking for another executable
	// statement. Semicolons inside values are data, while an unquoted semicolon
	// followed by anything except a SQL comment is a second statement.
	$stripped = (string) preg_replace(
		[
			"/'(?:[^'\\\\]|\\\\.|'')*'/s",
			'/"(?:[^"\\\\]|\\\\.|"")*"/s',
			'/`(?:[^`]|``)*`/',
		],
		'',
		$rest
	);

	if ( preg_match('/;\s*(?!(?:--|#))\S/', $stripped) ) {
		$names[] = UNPARSEABLE_SQL_TABLE;
	}

	if ( 0 === strpos($kind, 'INSERT') || 0 === strpos($kind, 'REPLACE') ) {
		if ( ! preg_match('/^\s*(?:\([^)]*\)\s*)?(?:VALUES?|SET)\b/i', $rest) ) {
			$names[] = UNPARSEABLE_SQL_TABLE;
		}

		return array_values(array_unique($names));
	}

	if ( 0 === strpos($kind, 'CREATE TABLE') ) {
		$collect_references($rest);

		if ( preg_match('/\b(?:AS\s+)?SELECT\b|\b(?:FROM|JOIN)\b/i', $stripped) ) {
			$names[] = UNPARSEABLE_SQL_TABLE;
		}

		return array_values(array_unique($names));
	}

	if ( 0 === strpos($kind, 'ALTER TABLE') ) {
		$collect_references($rest);

		if ( preg_match('/^\s+RENAME\s+(?:TO\s+)?/i', $rest, $matches) ) {
			$rest = substr($rest, strlen($matches[0]));

			if ( ! $read($rest) || ! preg_match('/^\s*;?\s*(?:(?:--|#).*)?$/', $rest) ) {
				$names[] = UNPARSEABLE_SQL_TABLE;
			}
		} elseif ( preg_match('/\b(?:SELECT|FROM|JOIN|USING)\b/i', $stripped) ) {
			$names[] = UNPARSEABLE_SQL_TABLE;
		}

		return array_values(array_unique($names));
	}

	if ( 0 === strpos($kind, 'UPDATE') ) {
		if ( ! preg_match('/^(.*?)\bSET\b/is', $rest, $target_clause) || preg_match('/\bJOIN\b|,|\b(?:SELECT|FROM|USING)\b/i', $target_clause[1]) || preg_match('/\b(?:SELECT|FROM|JOIN|USING)\b/i', $stripped) ) {
			$names[] = UNPARSEABLE_SQL_TABLE;
		}

		return array_values(array_unique($names));
	}

	if ( 0 === strpos($kind, 'DELETE FROM') ) {
		if ( ! preg_match('/^\s*(?:(?:AS\s+)?[A-Za-z0-9_$]+\s+)?(?:WHERE\b|ORDER\s+BY\b|LIMIT\b|;|--|#)/i', $rest) || preg_match('/\b(?:SELECT|FROM|JOIN|USING)\b/i', $stripped) ) {
			$names[] = UNPARSEABLE_SQL_TABLE;
		}

		return array_values(array_unique($names));
	}

	if ( 0 === strpos($kind, 'TRUNCATE') && ! preg_match('/^\s*;?\s*(?:(?:--|#).*)?$/', $rest) ) {
		$names[] = UNPARSEABLE_SQL_TABLE;
	}

	return array_values(array_unique($names));
}

/**
 * Validates the tables found in an archive's SQL against the source site.
 *
 * Returns a list of human-readable problems; an empty list means the archive
 * is safe to rewrite onto a target prefix. Checks:
 *
 * - every table starts with the source prefix, so the prefix rewrite maps it
 *   to the target site (anything else would be written to a live table name);
 * - no network-wide table is present when the source is the main site;
 * - when the archive declares the tables it was exported with, nothing else
 *   is present;
 * - for archives that declare nothing (older exports) of a main site, no
 *   table of another site (`base_prefix + <digits> + _*`) is present, since
 *   those would be recreated as `target_prefix + <digits> + _*`.
 *
 * @since n.e.x.t
 *
 * @param array      $sql_tables     Tables found in the SQL file.
 * @param string     $old_prefix     Source site table prefix.
 * @param int        $source_blog_id Source blog ID.
 * @param array|null $allowed_tables      Tables the archive declares, if any.
 * @param bool|null  $source_is_multisite Whether the source is multisite. Null preserves conservative legacy handling.
 * @return array<int,string>
 */
function validate_source_tables(array $sql_tables, $old_prefix, $source_blog_id, $allowed_tables = null, $source_is_multisite = null) {
	$problems            = [];
	$source_main         = (int) $source_blog_id <= 1;
	$source_is_multisite = null === $source_is_multisite ? null : (bool) $source_is_multisite;
	$multisite_main      = $source_main && false !== $source_is_multisite;
	$allowed_map         = null === $allowed_tables ? null : array_flip(array_map('strval', $allowed_tables));
	$prefix_len          = strlen((string) $old_prefix);
	$unexpected          = [];
	$foreign             = [];
	$network             = [];
	$undeclared          = [];

	foreach ( $sql_tables as $table ) {
		if ( '' === $old_prefix || 0 !== strpos($table, $old_prefix) ) {
			$unexpected[] = $table;
			continue;
		}

		$suffix = substr($table, $prefix_len);

		if ( $multisite_main && is_network_table_suffix($suffix) ) {
			$network[] = $table;
			continue;
		}

		if ( null !== $allowed_map ) {
			if ( ! isset($allowed_map[ $table ]) ) {
				$undeclared[] = $table;
			}

			continue;
		}

		if ( $multisite_main && preg_match('/^\d+_/', $suffix) ) {
			$foreign[] = $table;
		}
	}

	$messages = [
		'unexpected' => [
			$unexpected,
			/* translators: %s: comma separated list of table names */
			__('tables outside the source site prefix: %s', 'mu-migration'),
		],
		'network'    => [
			$network,
			/* translators: %s: comma separated list of table names */
			__('network-wide tables: %s', 'mu-migration'),
		],
		'undeclared' => [
			$undeclared,
			/* translators: %s: comma separated list of table names */
			__('tables the archive does not declare: %s', 'mu-migration'),
		],
		'foreign'    => [
			$foreign,
			/* translators: %s: comma separated list of table names */
			__('tables that belong to other sites: %s', 'mu-migration'),
		],
	];

	foreach ( $messages as $entry ) {
		[$list, $format] = $entry;

		if ( ! empty($list) ) {
			$shown      = array_slice($list, 0, 5);
			$extra      = count($list) - count($shown);
			$list_label = implode(', ', $shown) . ( $extra > 0 ? sprintf(' (+%d)', $extra) : '' );
			$problems[] = sprintf($format, $list_label);
		}
	}

	return $problems;
}

/**
 * Does the same thing that add_user_to_blog does, but without calling switch_to_blog().
 *
 * @param int    $blog_id
 * @param int    $user_id
 * @param string $role
 * @return \WP_Error
 */
function light_add_user_to_blog($blog_id, $user_id, $role) {
	$user = get_userdata($user_id);

	if ( ! $user ) {
		restore_current_blog();
		return new \WP_Error('user_does_not_exist', __('The requested user does not exist.'));
	}

	if ( ! get_user_meta($user_id, 'primary_blog', true) ) {
		update_user_meta($user_id, 'primary_blog', $blog_id);
		$details = get_blog_details($blog_id);
		update_user_meta($user_id, 'source_domain', $details->domain);
	}

	$user->set_role($role);

	/**
	 * Fires immediately after a user is added to a site.
	 *
	 * @since MU
	 *
	 * @param int    $user_id User ID.
	 * @param string $role    User role.
	 * @param int    $blog_id Blog ID.
	 */
	do_action('add_user_to_blog', $user_id, $role, $blog_id);
	wp_cache_delete($user_id, 'users');
	wp_cache_delete($blog_id . '_user_count', 'blog-details');
}

/**
 * Frees up memory for long running processes.
 */
function stop_the_insanity() {
	global $wpdb, $wp_actions, $wp_filter, $wp_object_cache;

	// reset queries
	$wpdb->queries = [];
	// Prevent wp_actions from growing out of control
	$wp_actions = [];

	if ( is_object($wp_object_cache) ) {
		$wp_object_cache->group_ops      = [];
		$wp_object_cache->stats          = [];
		$wp_object_cache->memcache_debug = [];
		$wp_object_cache->cache          = [];

		if ( method_exists($wp_object_cache, '__remoteset') ) {
			$wp_object_cache->__remoteset();
		}
	}

	/*
	 * The WP_Query class hooks a reference to one of its own methods
	 * onto filters if update_post_term_cache or
	 * update_post_meta_cache are true, which prevents PHP's garbage
	 * collector from cleaning up the WP_Query instance on long-
	 * running processes.
	 *
	 * By manually removing these callbacks (often created by things
	 * like get_posts()), we're able to properly unallocate memory
	 * once occupied by a WP_Query object.
	 *
	 */
	if ( isset($wp_filter['get_term_metadata']) ) {
		/*
		 * WordPress 4.7 has a new Hook infrastructure, so we need to make sure
		 * we're accessing the global array properly.
		 */
		if ( class_exists('WP_Hook') && $wp_filter['get_term_metadata'] instanceof \WP_Hook ) {
			$filter_callbacks = &$wp_filter['get_term_metadata']->callbacks;
		} else {
			$filter_callbacks = &$wp_filter['get_term_metadata'];
		}

		if ( isset($filter_callbacks[10]) ) {
			foreach ( $filter_callbacks[10] as $hook => $content ) {
				if ( preg_match('#^[0-9a-f]{32}lazyload_term_meta$#', $hook) ) {
					unset($filter_callbacks[10][ $hook ]);
				}
			}
		}
	}
}

/**
 * Add START TRANSACTION and COMMIT to the sql export.
 * shamelessly stolen from http://stackoverflow.com/questions/1760525/need-to-write-at-beginning-of-file-with-php
 *
 * @param string $orig_filename SQL dump file name.
 */
function addTransaction($orig_filename) {
	$context   = stream_context_create();
	$orig_file = fopen($orig_filename, 'r', 1, $context);

	$temp_filename = tempnam(sys_get_temp_dir(), 'php_prepend_');
	file_put_contents($temp_filename, 'START TRANSACTION;' . PHP_EOL);
	file_put_contents($temp_filename, $orig_file, FILE_APPEND);
	file_put_contents($temp_filename, 'COMMIT;', FILE_APPEND);

	fclose($orig_file);
	unlink($orig_filename);
	rename($temp_filename, $orig_filename);
}

/**
 * Switches to another blog if on Multisite
 *
 * @param $blog_id
 */
function maybe_switch_to_blog($blog_id) {
	if ( is_multisite() ) {
		switch_to_blog($blog_id);
	}
}

/**
 * Restore the current blog if on multisite
 */
function maybe_restore_current_blog() {
	if ( is_multisite() ) {
		restore_current_blog();
	}
}


/**
 * Extracts a zip file to the $dest_dir.
 *
 * Uses PHP's built-in ZipArchive (available since PHP 5.2, required by WP 5.3+).
 *
 * @param string $filename
 * @param string $dest_dir
 */
function extract($filename, $dest_dir) {
	$zip = new \ZipArchive();

	if ( $zip->open($filename) !== true ) {
		return;
	}

	if ( ! file_exists($dest_dir) ) {
		mkdir($dest_dir, 0755, true);
	}

	$zip->extractTo($dest_dir);
	$zip->close();
}

/**
 * Creates a zip file with the provided files/folders.
 *
 * Uses PHP's built-in ZipArchive (available since PHP 5.2, required by WP 5.3+).
 * The $files_to_zip array maps archive entry names (keys) to filesystem paths (values).
 * When key equals value (both are the same filesystem path), the basename is used as
 * the archive entry name (e.g. individual export files like .sql, .csv, .json).
 * When the key is a relative path (e.g. 'wp-content/plugins'), all contents of the
 * filesystem directory (value) are added recursively under that prefix.
 *
 * @param string $zip_file    The path of the zip file to create.
 * @param array  $files_to_zip Archive-entry => filesystem-path pairs.
 *
 * @return bool True on success, false on failure.
 */
function zip($zip_file, $files_to_zip) {
	$files_to_zip = apply_filters('wu_site_exporter_files_to_zip', $files_to_zip);

	$zip = new \ZipArchive();

	if ( $zip->open($zip_file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true ) {
		return false;
	}

	foreach ( $files_to_zip as $archive_path => $filesystem_path ) {
		if ( is_file($filesystem_path) ) {
			// When key === value both are the full filesystem path; store by basename.
			$entry_name = ( $archive_path === $filesystem_path ) ? basename($filesystem_path) : $archive_path;
			$zip->addFile($filesystem_path, $entry_name);
		} elseif ( is_dir($filesystem_path) ) {
			$filesystem_path  = rtrim($filesystem_path, DIRECTORY_SEPARATOR);
			$base_path_length = strlen($filesystem_path) + 1;

			$dir_iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator($filesystem_path, \RecursiveDirectoryIterator::SKIP_DOTS),
				\RecursiveIteratorIterator::LEAVES_ONLY
			);

			foreach ( $dir_iterator as $file_item ) {
				$relative_path = substr($file_item->getPathname(), $base_path_length);
				$zip->addFile($file_item->getPathname(), $archive_path . DIRECTORY_SEPARATOR . $relative_path);
			}
		}
	}

	return $zip->close();
}

/**
 * Run a command within WP_CLI
 *
 * @param string $command     The command to run
 * @param array  $args        The command arguments
 * @param array  $assoc_args  The associative arguments
 * @param array  $global_args The global arguments
 *
 * @return object Result object with stdout, stderr, and return_code properties
 */
function runcommand($command, $args = [], $assoc_args = [], $global_args = []) {
	global $wpdb, $wu_site_exporter_site_id;

	$assoc_args = array_merge($assoc_args, $global_args);

	$transformed_assoc_args = [];

	foreach ( $assoc_args as $key => $arg ) {
		$transformed_assoc_args[] = '--' . $key . '=' . $arg;
	}
	$params = sprintf('%s %s', implode(' ', $args), implode(' ', $transformed_assoc_args));

	$full_command = sprintf('%s %s', $command, $params);

	/**
	 * Use real WP-CLI only when actually running through it.
	 *
	 * The `WP_CLI` constant is defined by the WP-CLI bootstrap; checking
	 * `PHP_SAPI === 'cli'` alone is not enough because PHPUnit also runs
	 * under the CLI SAPI but does not bootstrap WP-CLI, and the
	 * `wp-cli/wp-cli` package is autoloaded as a dev/runtime dependency
	 * which makes `class_exists('\WP_CLI')` return true even when there is
	 * no live WP-CLI runtime. Calling \WP_CLI::runcommand() in that state
	 * fails with `Undefined constant WP_CLI_ROOT` and the export silently
	 * falls back to producing only the database dump (no plugins, themes,
	 * or uploads). Aligning with the rest of the codebase
	 * (Site_Exporter::setup, trait-wp-cli, external-cron-manager) avoids
	 * this trap.
	 */
	if (defined('WP_CLI') && WP_CLI && class_exists('\WP_CLI') && method_exists('\WP_CLI', 'runcommand')) {
		$options = [
			'return'     => 'all',
			'launch'     => false,
			'exit_error' => false,
		];
		return \WP_CLI::runcommand($full_command, $options);
	}

	/**
	 * Web/AJAX context - implement commands using pure PHP
	 * This is the polyfill implementation that works without WP-CLI
	 */
	$stdout      = '';
	$stderr      = '';
	$return_code = 0;

	if (strpos($full_command, 'db tables') === 0) {
		// Tables of the current site only. For the main site on multisite this
		// must not include the tables of every other site in the network.
		$stdout = implode(',', get_blog_table_names(get_current_blog_id()));
	} elseif (strpos($full_command, 'db export') === 0) {
		// Export database using mysqldump-php
		$table_list = [];
		preg_match('/--tables=(.+)/', $full_command, $table_list);

		$dump = new \Ifsnop\Mysqldump\Mysqldump(
			sprintf('mysql:dbname=%s;host=%s', DB_NAME, DB_HOST),
			DB_USER,
			DB_PASSWORD,
			[
				'compress'       => \Ifsnop\Mysqldump\Mysqldump::NONE,
				'include-tables' => explode(',', $table_list[1]),
			]
		);

		$file_name = str_replace('db export', '', $full_command);
		$file_name = preg_replace('/--tables=(.+)/', '', $file_name);
		$file_name = trim($file_name);

		$dump->start($file_name);
	} elseif (strpos($full_command, 'db import') === 0) {
		// Import database using custom importer
		$file_name = str_replace('db import', '', $full_command);
		$file_name = trim($file_name);

		$import = new \WP_Ultimo\Site_Exporter\Database\Import(
			$file_name,
			DB_USER,
			DB_PASSWORD,
			DB_NAME,
			DB_HOST,
			true, // drop_tables
			true, // force_drop_tables
			$wu_site_exporter_site_id
		);

		// The importer never throws; it records SQL errors and stops at the first one.
		if ($import->has_errors()) {
			$return_code = 1;
			$stderr      = implode("\n", $import->get_errors());
		}
	} elseif (strpos($full_command, 'theme enable') === 0) {
		/*
		 * Theme activation polyfill for web/AJAX context.
		 *
		 * ImportCommand::move_themes() copies imported theme directories into
		 * place, then calls Helpers\runcommand('theme enable', [<slug>]) to
		 * activate them. Without this branch the call fell through to the
		 * empty-stdout default, leaving the imported theme on disk but never
		 * activated (the destination site continued running its previous
		 * theme).  switch_theme() is the WordPress core equivalent.
		 *
		 * The slug arrives via the positional $args array, so it is in the
		 * remainder of $full_command after the literal "theme enable ".
		 */
		$theme_slug = trim(substr($full_command, strlen('theme enable')));
		$theme_slug = trim(preg_replace('/\s+--\S+(=\S+)?/', '', $theme_slug));

		if ('' !== $theme_slug) {
			switch_theme($theme_slug);
		}
	}

	return (object) [
		'stdout'      => $stdout,
		'stderr'      => $stderr,
		'return_code' => $return_code,
	];
}

/**
 * Run a WP-CLI command in the same process (launch_self wrapper)
 *
 * @param string $command        WP-CLI command to call
 * @param array  $args          Positional arguments
 * @param array  $assoc_args    Associative arguments
 * @param bool   $exit_on_error Whether to exit if command returns elevated return code
 * @param bool   $return_detailed Whether to return exit status or detailed results
 * @param array  $runtime_args  Override global args (path, url, user, allow-root)
 *
 * @return int Return code (0 for success)
 */
function launch_self($command, $args = [], $assoc_args = [], $exit_on_error = true, $return_detailed = false, $runtime_args = []) {
	global $wpdb, $wu_site_exporter_site_id;

	/**
	 * Use real WP-CLI only when actually running through it.
	 *
	 * Same reasoning as runcommand() above: PHPUnit and other CLI processes
	 * may have the wp-cli/wp-cli package autoloaded without a live WP-CLI
	 * runtime, so we must test for the `WP_CLI` constant set by the WP-CLI
	 * bootstrap rather than `PHP_SAPI === 'cli'` alone.
	 */
	if (defined('WP_CLI') && WP_CLI && class_exists('\WP_CLI') && method_exists('\WP_CLI', 'launch_self')) {
		return \WP_CLI::launch_self($command, $args, $assoc_args, $exit_on_error, $return_detailed, $runtime_args);
	}

	/**
	 * Web/AJAX context - implement commands using pure PHP
	 */
	if ($command === 'search-replace') {
		$search  = $args[0];
		$replace = $args[1];

		$site = is_multisite() ? get_site($wu_site_exporter_site_id) : (object) [
			'blog_id' => 1,
		];

		if (! $site) {
			return 1;
		}

		$max_execution = new \WP_Ultimo\Site_Exporter\Database\Max_Execution_Time();
		$dbm           = new \WP_Ultimo\Site_Exporter\Database\Manager($wpdb);
		$replacer      = new \WP_Ultimo\Site_Exporter\Database\Replace($dbm, $max_execution);
		$tables        = $dbm->get_tables($site->blog_id);

		/*
		 * Callers pass the tables they imported after the two search/replace
		 * arguments. Restrict the run to those that also belong to the target
		 * site, so a crafted or mistaken list can never touch another site's
		 * tables.
		 */
		$requested_tables = array_slice($args, 2);

		if (! empty($requested_tables)) {
			$tables = array_values(array_intersect($tables, $requested_tables));
		}

		$replacer->set_dry_run(false);

		$report = $replacer->run_search_replace($search, $replace, $tables);

		if (is_wp_error($report)) {
			error_log('Site Exporter Error: ' . $report->get_error_message());
			return 1;
		} elseif (count($report['changes']) === 0) {
				error_log('Site Exporter Warning: Search pattern not found');
		}

		return 0;
	} elseif ($command === 'theme enable') {
		if (isset($args[0])) {
			switch_theme($args[0]);
		}
		return 0;
	}

	// Unknown command
	return 1;
}
