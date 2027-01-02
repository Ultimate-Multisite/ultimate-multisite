<?php
/**
 * Regression tests for table scoping in the site exporter/importer (GH#1691).
 *
 * A main-site export must only contain the main site's tables, an import must
 * refuse archives carrying other sites' tables, importing over an existing
 * site must be explicit, and SQL errors must fail the import.
 */

namespace WP_Ultimo\Tests\Site_Exporter;

use WP_UnitTestCase;
use TenUp\MU_Migration\Helpers;
use WP_Ultimo\Site_Exporter\Database\Import;
use WP_Ultimo\Site_Exporter\Site_Exporter;

/**
 * @group site-exporter
 * @group table-scoping
 */
class Table_Scoping_Test extends WP_UnitTestCase {

	/**
	 * Real tables created through a separate PDO connection, dropped in tear_down.
	 *
	 * @var string[]
	 */
	private $created_tables = [];

	/**
	 * Temp files to remove.
	 *
	 * @var string[]
	 */
	private $temp_files = [];

	/**
	 * Load the exporter dependencies (helpers and WP-CLI command classes).
	 */
	public function set_up(): void {

		parent::set_up();

		Site_Exporter::get_instance()->load_dependencies();
	}

	/**
	 * Remove fixtures.
	 */
	public function tear_down(): void {

		if ($this->created_tables) {
			$pdo = $this->pdo();

			foreach ($this->created_tables as $table) {
				$pdo->exec('DROP TABLE IF EXISTS `' . $table . '`');
			}
		}

		foreach ($this->temp_files as $file) {
			if (is_file($file)) {
				wp_delete_file($file);
			}
		}

		parent::tear_down();
	}

	/**
	 * Tables of a main site, two subsites, sites whose ID starts with a
	 * subsite's, and the network-wide tables.
	 *
	 * @return array<string,string[]>
	 */
	private function fixture_tables(): array {

		global $wpdb;

		$p = $wpdb->base_prefix;

		return [
			'main'    => [$p . 'posts', $p . 'options', $p . 'postmeta', $p . 'gh1691_custom'],
			'site2'   => [$p . '2_posts', $p . '2_options', $p . '2_gh1691_custom'],
			'site3'   => [$p . '3_posts', $p . '3_options'],
			'site20'  => [$p . '20_posts', $p . '20_options'],
			'network' => [$p . 'users', $p . 'usermeta', $p . 'blogs', $p . 'site', $p . 'sitemeta', $p . 'signups', $p . 'wu_memberships'],
		];
	}

	/**
	 * Separate connection so DDL is real and visible outside the test transaction.
	 */
	private function pdo(): \PDO {

		$host = DB_HOST;
		$port = '';

		if (preg_match('/^([^:\/]+):(\d+)$/', $host, $matches)) {
			$host = $matches[1];
			$port = ';port=' . $matches[2];
		}

		// phpcs:disable WordPress.DB.RestrictedClasses.mysql__PDO -- A second connection is needed to see committed DDL outside the test transaction.
		$pdo = new \PDO('mysql:host=' . $host . $port . ';dbname=' . DB_NAME, DB_USER, DB_PASSWORD);
		$pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
		// phpcs:enable WordPress.DB.RestrictedClasses.mysql__PDO

		return $pdo;
	}

	/**
	 * Create a real table and schedule it for removal.
	 *
	 * @param string $table Table name.
	 */
	private function create_real_table(string $table): void {

		$this->pdo()->exec('CREATE TABLE IF NOT EXISTS `' . $table . '` (id int)');

		$this->created_tables[] = $table;
	}

	/**
	 * Whether a real table exists.
	 *
	 * @param string $table Table name.
	 */
	private function real_table_exists(string $table): bool {

		return (bool) $this->pdo()->query("SHOW TABLES LIKE '" . $table . "'")->fetchColumn(); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Test fixture name.
	}

	/**
	 * Write a temp file.
	 *
	 * @param string $suffix  File suffix.
	 * @param string $content File content.
	 */
	private function temp_file(string $suffix, string $content): string {

		$path = tempnam(sys_get_temp_dir(), 'wu_gh1691_') . $suffix;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		file_put_contents($path, $content);

		$this->temp_files[] = $path;

		return $path;
	}

	/**
	 * Build a SQL dump that names the given tables.
	 *
	 * @param string[] $tables Table names.
	 */
	private function sql_for(array $tables): string {

		$sql = "-- fixture\n";

		foreach ($tables as $table) {
			$sql .= "DROP TABLE IF EXISTS `$table`;\n";
			$sql .= "CREATE TABLE `$table` (`id` int);\n";
			$sql .= "INSERT INTO `$table` VALUES (1);\n";
		}

		return $sql;
	}

	/**
	 * Main-site tables are separated from other sites' and network tables.
	 */
	public function test_main_site_classifier_excludes_other_sites_and_network_tables(): void {

		global $wpdb;

		$tables = $this->fixture_tables();
		$all    = array_merge(...array_values($tables));

		$result = Helpers\partition_tables_for_blog($all, 1, $wpdb->base_prefix, true);

		$this->assertEqualsCanonicalizing($tables['main'], $result['allowed'], 'Only main-site and custom main-site tables are allowed');
		$this->assertEqualsCanonicalizing(
			array_merge($tables['site2'], $tables['site3'], $tables['site20'], $tables['network']),
			$result['rejected']
		);
	}

	/**
	 * Site 2's tables must not include sites 20-29 or 200-299.
	 */
	public function test_subsite_classifier_does_not_match_longer_site_ids(): void {

		global $wpdb;

		$tables = $this->fixture_tables();
		$all    = array_merge(...array_values($tables));

		$result = Helpers\partition_tables_for_blog($all, 2, $wpdb->base_prefix, true);

		$this->assertEqualsCanonicalizing($tables['site2'], $result['allowed']);
		$this->assertNotContains($wpdb->base_prefix . '20_posts', $result['allowed']);
	}

	/**
	 * On a single-site install every prefixed table is the site's, except network ones.
	 */
	public function test_single_site_classifier_keeps_numeric_names(): void {

		$this->assertTrue(Helpers\table_belongs_to_blog('wp_2_things', 1, 'wp_', false));
		$this->assertTrue(Helpers\table_belongs_to_blog('wp_posts', 1, 'wp_', false));
		$this->assertFalse(Helpers\table_belongs_to_blog('wp_users', 1, 'wp_', false));
		$this->assertFalse(Helpers\table_belongs_to_blog('other_posts', 1, 'wp_', false));
	}

	/**
	 * The live table discovery returns main-site custom tables but nothing else.
	 */
	public function test_get_blog_table_names_for_main_site_ignores_subsite_tables(): void {

		global $wpdb;

		$tables = $this->fixture_tables();

		foreach (['main', 'site2', 'site3', 'site20'] as $group) {
			foreach ($tables[ $group ] as $table) {
				if (in_array($table, [$wpdb->base_prefix . 'posts', $wpdb->base_prefix . 'options', $wpdb->base_prefix . 'postmeta'], true)) {
					continue;
				}

				$this->create_real_table($table);
			}
		}

		$main = Helpers\get_blog_table_names(1);

		$this->assertContains($wpdb->base_prefix . 'posts', $main);
		$this->assertContains($wpdb->base_prefix . 'gh1691_custom', $main, 'Custom per-site tables are preserved');
		$this->assertNotContains($wpdb->base_prefix . 'users', $main);
		$this->assertNotContains($wpdb->base_prefix . 'blogs', $main);

		foreach (['site2', 'site3', 'site20'] as $group) {
			foreach ($tables[ $group ] as $table) {
				$this->assertNotContains($table, $main, "$table belongs to another site");
			}
		}

		$site2 = Helpers\get_blog_table_names(2);

		$this->assertContains($wpdb->base_prefix . '2_gh1691_custom', $site2);
		$this->assertNotContains($wpdb->base_prefix . '20_posts', $site2);
	}

	/**
	 * Table names are extracted from a main + two subsite dump.
	 */
	public function test_sql_table_names_cover_every_site_in_a_dump(): void {

		$tables = $this->fixture_tables();
		$file   = $this->temp_file('.sql', $this->sql_for(array_merge($tables['main'], $tables['site2'], $tables['site3'])));

		$found = Helpers\extract_sql_table_names($file);

		$this->assertEqualsCanonicalizing(array_merge($tables['main'], $tables['site2'], $tables['site3']), $found);
	}

	/**
	 * A second executable statement after INSERT is rejected, while quoted
	 * semicolons remain valid data.
	 */
	public function test_insert_parser_rejects_trailing_statement_but_accepts_quoted_semicolon(): void {

		$unsafe = Helpers\parse_sql_statement_tables('INSERT INTO', '`wp_3_a` VALUES (1); DROP TABLE `wp_5_posts`;');
		$safe   = Helpers\parse_sql_statement_tables('INSERT INTO', '`wp_3_a` VALUES (1, \'value; still data\');');

		$this->assertContains(Helpers\UNPARSEABLE_SQL_TABLE, $unsafe);
		$this->assertNotContains(Helpers\UNPARSEABLE_SQL_TABLE, $safe);
	}

	/**
	 * Multiline table lists are buffered and every DROP operand is extracted.
	 */
	public function test_multiline_drop_extracts_every_table(): void {

		$file = $this->temp_file('.sql', "DROP TABLE `wp_2_a`,\n `wp_5_posts`;\n");

		$this->assertSame(['wp_2_a', 'wp_5_posts'], Helpers\extract_sql_table_names($file));
	}

	/**
	 * Unsupported statements that can touch secondary tables are rejected.
	 */
	public function test_secondary_table_operands_are_extracted_or_rejected(): void {

		$update    = Helpers\parse_sql_statement_tables('UPDATE', '`wp_2_a` JOIN `wp_5_posts` ON 1=1 SET `wp_5_posts`.`x` = 0;');
		$delete    = Helpers\parse_sql_statement_tables('DELETE FROM', '`wp_2_a` USING `wp_2_a` JOIN `wp_5_posts` ON 1=1;');
		$select    = Helpers\parse_sql_statement_tables('CREATE TABLE', '`wp_2_a` AS SELECT * FROM `wp_5_posts`;');
		$rename    = Helpers\parse_sql_statement_tables('ALTER TABLE', '`wp_2_a` RENAME TO `wp_5_posts`;');
		$reference = Helpers\parse_sql_statement_tables('CREATE TABLE', '`wp_2_a` (`id` int, FOREIGN KEY (`id`) REFERENCES `wp_5_posts` (`id`));');

		$this->assertContains(Helpers\UNPARSEABLE_SQL_TABLE, $update);
		$this->assertContains(Helpers\UNPARSEABLE_SQL_TABLE, $delete);
		$this->assertContains(Helpers\UNPARSEABLE_SQL_TABLE, $select);
		$this->assertContains('wp_5_posts', $rename);
		$this->assertContains('wp_5_posts', $reference);
	}

	/**
	 * A declared allowlist rejects anything outside it.
	 */
	public function test_validation_uses_the_declared_allowlist(): void {

		global $wpdb;

		$tables = $this->fixture_tables();
		$sql    = array_merge($tables['main'], $tables['site2']);

		$this->assertSame([], Helpers\validate_source_tables($tables['main'], $wpdb->base_prefix, 1, $tables['main']));
		$this->assertNotEmpty(Helpers\validate_source_tables($sql, $wpdb->base_prefix, 1, $tables['main']));
	}

	/**
	 * Archives from older versions declare nothing, so the prefix rules apply.
	 */
	public function test_validation_without_allowlist_rejects_foreign_and_network_tables(): void {

		global $wpdb;

		$tables = $this->fixture_tables();

		$this->assertSame([], Helpers\validate_source_tables($tables['main'], $wpdb->base_prefix, 1));
		$this->assertNotEmpty(Helpers\validate_source_tables(array_merge($tables['main'], $tables['site3']), $wpdb->base_prefix, 1), 'Another site\'s tables are rejected');
		$this->assertNotEmpty(Helpers\validate_source_tables(array_merge($tables['main'], $tables['network']), $wpdb->base_prefix, 1), 'Network tables are rejected');
		$this->assertNotEmpty(Helpers\validate_source_tables(['unrelated_table'], $wpdb->base_prefix, 1), 'Tables outside the source prefix are rejected');

		// A subsite archive legitimately contains its own numeric prefix.
		$this->assertSame([], Helpers\validate_source_tables($tables['site2'], $wpdb->base_prefix, 2));
	}

	/**
	 * Explicit single-site source mode preserves numeric custom table names.
	 */
	public function test_single_site_source_validation_keeps_numeric_table_names(): void {

		$this->assertSame([], Helpers\validate_source_tables(['wp_2_things'], 'wp_', 0, null, false));
		$this->assertNotEmpty(Helpers\validate_source_tables(['wp_2_things'], 'wp_', 0, null, true));
	}

	/**
	 * The export refuses a user supplied list that names other sites' tables.
	 */
	public function test_export_resolve_tables_rejects_foreign_tables(): void {

		global $wpdb;

		$command    = new \TenUp\MU_Migration\Commands\ExportCommand();
		$reflection = new \ReflectionMethod($command, 'resolve_tables');
		$reflection->setAccessible(true);

		$this->expectException(\RuntimeException::class);

		$reflection->invoke($command, 1, $wpdb->base_prefix . 'posts,' . $wpdb->base_prefix . '3_posts');
	}

	/**
	 * An export of the main site resolves to main-site tables only.
	 */
	public function test_export_resolve_tables_for_main_site(): void {

		global $wpdb;

		$this->create_real_table($wpdb->base_prefix . '3_gh1691_posts');
		$this->create_real_table($wpdb->base_prefix . '4_gh1691_posts');
		$this->create_real_table($wpdb->base_prefix . 'gh1691_custom');

		$command    = new \TenUp\MU_Migration\Commands\ExportCommand();
		$reflection = new \ReflectionMethod($command, 'resolve_tables');
		$reflection->setAccessible(true);

		$resolved = $reflection->invoke($command, 1);

		$this->assertContains($wpdb->base_prefix . 'gh1691_custom', $resolved);
		$this->assertNotContains($wpdb->base_prefix . '3_gh1691_posts', $resolved);
		$this->assertNotContains($wpdb->base_prefix . '4_gh1691_posts', $resolved);

		foreach ($resolved as $table) {
			$this->assertDoesNotMatchRegularExpression('/^' . preg_quote($wpdb->base_prefix, '/') . '\d+_/', $table);
		}
	}

	/**
	 * Importing into an existing site without --overwrite fails before any work.
	 */
	public function test_import_into_existing_site_requires_overwrite(): void {

		$blog_id = self::factory()->blog->create();

		$command = new \TenUp\MU_Migration\Commands\ImportCommand();

		try {
			$command->all(['/nonexistent/package.zip'], ['blog_id' => $blog_id]);
			$this->fail('Import into an existing site must fail without --overwrite');
		} catch (\RuntimeException $exception) {
			$this->assertStringContainsString('--overwrite', $exception->getMessage());
		}

		// With the flag the guard passes and the next check (the zip) is what fails.
		try {
			$command->all(['/nonexistent/package.zip'], [
				'blog_id'   => $blog_id,
				'overwrite' => true,
			]);
			$this->fail('A missing zip must still fail');
		} catch (\RuntimeException $exception) {
			$this->assertStringNotContainsString('--overwrite', $exception->getMessage());
		}
	}

	/**
	 * The standalone tables command also requires destructive confirmation.
	 */
	public function test_standalone_table_import_requires_overwrite(): void {

		$file    = $this->temp_file('.sql', "CREATE TABLE `wp_posts` (`id` int);\n");
		$command = new \TenUp\MU_Migration\Commands\ImportCommand();

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('--overwrite');

		$command->tables([$file], [
			'blog_id'    => 1,
			'old_prefix' => 'wp_',
			'new_prefix' => 'wp_',
		]);
	}

	/**
	 * Prefix replacement writes a working copy and leaves source SQL retryable.
	 */
	public function test_prefix_replacement_preserves_source_sql(): void {

		$source_sql = "CREATE TABLE `wp_posts` (`id` int);\n";
		$file       = $this->temp_file('.sql', $source_sql);
		$command    = new \TenUp\MU_Migration\Commands\ImportCommand();
		$reflection = new \ReflectionMethod($command, 'replace_db_prefix');

		$reflection->setAccessible(true);

		$transformed = $reflection->invoke($command, $file, 'wp_', 'wp_2_');

		$this->temp_files[] = $transformed;

		$this->assertSame($source_sql, file_get_contents($file)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test fixture.
		$this->assertStringContainsString('`wp_2_posts`', file_get_contents($transformed)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test fixture.
	}

	/**
	 * Target validation failure removes only the transformed SQL copy.
	 */
	public function test_target_validation_failure_cleans_transformed_sql(): void {

		$source_sql = "CREATE TABLE wp_3_a (id int);\n";
		$file       = $this->temp_file('.sql', $source_sql);
		$pattern    = dirname($file) . '/mu-migration-sql-*';
		$before     = glob($pattern);
		$command    = new \TenUp\MU_Migration\Commands\ImportCommand();

		try {
			$command->tables([$file], [
				'blog_id'             => 2,
				'old_prefix'          => 'wp_3_',
				'new_prefix'          => 'wp_2_',
				'original_blog_id'    => 3,
				'source_is_multisite' => true,
				'overwrite'           => true,
			]);
			$this->fail('Target validation must reject the unchanged foreign table name');
		} catch (\RuntimeException $exception) {
			$this->assertStringContainsString('do not belong to site 2', $exception->getMessage());
			$this->assertStringContainsString('wp_3_a', $exception->getMessage());
		}

		$this->assertSame($before, glob($pattern));
		$this->assertSame($source_sql, file_get_contents($file)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test fixture.
	}

	/**
	 * Importing into a site that does not exist is refused.
	 */
	public function test_import_into_missing_site_is_refused(): void {

		$command = new \TenUp\MU_Migration\Commands\ImportCommand();

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('does not exist');

		$command->all(['/nonexistent/package.zip'], [
			'blog_id'   => 987654,
			'overwrite' => true,
		]);
	}

	/**
	 * A main-site archive that carries subsite tables is rejected before any database work.
	 */
	public function test_import_rejects_archive_with_subsite_tables(): void {

		global $wpdb;

		if ( ! class_exists('ZipArchive')) {
			$this->markTestSkipped('ZipArchive is required');
		}

		$tables = $this->fixture_tables();
		$zip    = $this->temp_file('.zip', '');

		wp_delete_file($zip);

		$archive = new \ZipArchive();
		$archive->open($zip, \ZipArchive::CREATE);
		$archive->addFromString('site.sql', $this->sql_for(array_merge($tables['main'], $tables['site2'], $tables['site3'])));
		$archive->addFromString('users.csv', "ID,user_login\n");
		$archive->addFromString(
			'site.json',
			wp_json_encode(
				[
					'url'       => 'http://source.test',
					'db_prefix' => $wpdb->base_prefix,
					'blog_id'   => 1,
				]
			)
		);
		$archive->close();

		$sites_before = count(get_sites([
			'number' => 0,
			'fields' => 'ids',
		]));

		$command = new \TenUp\MU_Migration\Commands\ImportCommand();

		try {
			$command->all([$zip], ['new_url' => 'http://gh1691-target.test']);
			$this->fail('An archive with other sites\' tables must be rejected');
		} catch (\RuntimeException $exception) {
			$this->assertStringContainsString('cannot be imported safely', $exception->getMessage());
		}

		$this->assertCount($sites_before, get_sites([
			'number' => 0,
			'fields' => 'ids',
		]), 'No site is created for a rejected archive');
		$this->assertEmpty(glob('mu-migration*/'), 'The extracted package is removed after a rejected archive');
	}

	/**
	 * A clean import creates the tables it declares.
	 */
	public function test_database_import_creates_tables_without_errors(): void {

		global $wpdb;

		$table = $wpdb->base_prefix . '2_gh1691_fresh';

		$this->created_tables[] = $table;

		$file   = $this->temp_file('.sql', $this->sql_for([$table]));
		$import = $this->run_import($file, true, 2);

		$this->assertFalse($import->has_errors(), implode('; ', $import->get_errors()));
		$this->assertTrue($this->real_table_exists($table));
	}

	/**
	 * A SQL error is recorded so the caller can fail the import.
	 */
	public function test_database_import_reports_sql_errors(): void {

		global $wpdb;

		$table = $wpdb->base_prefix . '2_gh1691_broken';

		$this->created_tables[] = $table;

		$sql = $this->sql_for([$table]) . "INSERT INTO `{$table}_does_not_exist` VALUES (1);\n";

		$import = $this->run_import($this->temp_file('.sql', $sql), true, 2);

		$this->assertTrue($import->has_errors(), 'A failing statement must be reported');
		$this->assertNotEmpty($import->get_errors());
	}

	/**
	 * An incomplete dump is rejected before the existing table is dropped.
	 */
	public function test_incomplete_sql_is_rejected_before_drop(): void {

		global $wpdb;

		$table = $wpdb->base_prefix . '2_gh1691_incomplete';

		$this->create_real_table($table);

		$import = $this->run_import($this->temp_file('.sql', "CREATE TABLE `{$table}` (`id` int)"), true, 2);

		$this->assertTrue($import->has_errors());
		$this->assertTrue($this->real_table_exists($table), 'Pre-existing table must survive a dump with an incomplete statement');
	}

	/**
	 * A terminator followed by a comment is executed instead of discarded.
	 */
	public function test_sql_statement_with_trailing_comment_is_executed(): void {

		global $wpdb;

		$table = $wpdb->base_prefix . '2_gh1691_comment';

		$this->create_real_table($table);

		$sql    = "CREATE TABLE `{$table}` (`id` int); -- retained comment\n";
		$import = $this->run_import($this->temp_file('.sql', $sql), true, 2);

		$this->assertFalse($import->has_errors(), implode('; ', $import->get_errors()));
		$this->assertTrue($this->real_table_exists($table));
	}

	/**
	 * Comment-only footer lines do not become an incomplete SQL statement.
	 */
	public function test_comment_only_footer_is_ignored(): void {

		global $wpdb;

		$table = $wpdb->base_prefix . '2_gh1691_footer';

		$this->created_tables[] = $table;

		$sql    = "CREATE TABLE `{$table}` (`id` int);\n   -- footer\n# final footer\n";
		$import = $this->run_import($this->temp_file('.sql', $sql), true, 2);

		$this->assertFalse($import->has_errors(), implode('; ', $import->get_errors()));
		$this->assertTrue($this->real_table_exists($table));
	}

	/**
	 * Dropping tables for site 2 leaves site 20 alone and refuses foreign names.
	 */
	public function test_database_import_only_drops_the_named_target_tables(): void {

		global $wpdb;

		$site2  = $wpdb->base_prefix . '2_gh1691_t';
		$site20 = $wpdb->base_prefix . '20_gh1691_t';

		$this->create_real_table($site2);
		$this->create_real_table($site20);

		$import = $this->run_import($this->temp_file('.sql', $this->sql_for([$site2])), true, 2);

		$this->assertFalse($import->has_errors(), implode('; ', $import->get_errors()));
		$this->assertTrue($this->real_table_exists($site20), 'Site 20 must not be dropped when importing into site 2');

		// A file that names a table of another site is refused outright.
		$import = $this->run_import($this->temp_file('.sql', $this->sql_for([$site2, $site20])), true, 2);

		$this->assertTrue($import->has_errors());
		$this->assertTrue($this->real_table_exists($site20), 'Refused imports must not touch other sites');
	}

	/**
	 * Run the PDO importer against the test database.
	 *
	 * @param string $file    SQL file.
	 * @param bool   $drop    Drop tables first.
	 * @param int    $site_id Target site.
	 */
	private function run_import(string $file, bool $drop, int $site_id): Import {

		return new Import($file, DB_USER, DB_PASSWORD, DB_NAME, DB_HOST, $drop, false, $site_id);
	}
}
