<?php
/**
 * Database Import Class
 *
 * PDO class to import sql from a .sql file
 * Adapted from thamaraiselvam's import-database-file-using-php class.
 *
 * @see https://github.com/thamaraiselvam/import-database-file-using-php
 * @package WP_Ultimo\Site_Exporter\Database
 * @since 2.5.0
 */

// phpcs:disable WordPress.NamingConventions, WordPress.PHP.YodaConditions, WordPress.WP.AlternativeFunctions, Generic.CodeAnalysis, Squiz.Commenting

namespace WP_Ultimo\Site_Exporter\Database;

use PDO;
use PDOException;
use Exception;
use Error;

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * PDO class to import sql from a .sql file
 */
class Import {

	/**
	 * PDO database connection.
	 *
	 * @var PDO|null
	 */
	private ?PDO $db = null;

	/**
	 * The SQL file to import.
	 *
	 * @var string
	 */
	private string $filename;

	/**
	 * Database username.
	 *
	 * @var string
	 */
	private string $username;

	/**
	 * Database password.
	 *
	 * @var string
	 */
	private string $password;

	/**
	 * Database name.
	 *
	 * @var string
	 */
	private string $database;

	/**
	 * Database host.
	 *
	 * @var string
	 */
	private string $host;

	/**
	 * Force drop tables flag.
	 *
	 * @var bool
	 */
	private bool $forceDropTables;

	/**
	 * Errors recorded while connecting, dropping tables or running the SQL.
	 *
	 * @since n.e.x.t
	 * @var string[]
	 */
	private array $errors = [];

	/**
	 * Constructor.
	 *
	 * Connects, optionally drops the tables the SQL file is about to recreate,
	 * then runs the file. It never throws: any problem is recorded and the run
	 * stops at the first one, so callers must check has_errors().
	 *
	 * @param string   $filename        Name of the file to import.
	 * @param string   $username        Database username.
	 * @param string   $password        Database password.
	 * @param string   $database        Database name.
	 * @param string   $host            Address host localhost or ip address.
	 * @param bool     $dropTables      When set to true drop the existing tables the SQL file recreates.
	 * @param bool     $forceDropTables When set to true foreign key checks will be disabled during deletion.
	 * @param int|bool $site_id         The site ID for multisite.
	 */
	public function __construct(
		string $filename,
		string $username,
		string $password,
		string $database,
		string $host,
		bool $dropTables,
		bool $forceDropTables = false,
		$site_id = false
	) {
		// Set the variables to properties
		$this->filename        = $filename;
		$this->username        = $username;
		$this->password        = $password;
		$this->database        = $database;
		$this->host            = $host;
		$this->forceDropTables = $forceDropTables;

		// Connect to the database
		$this->connect();

		if (null === $this->db) {
			return;
		}

		$this->validateStatementBoundaries();

		// If dropTables is true then delete the tables
		if ($dropTables === true && empty($this->errors)) {
			$this->dropTables($site_id);
		}

		// Never run the SQL on top of a failed or refused drop.
		if (empty($this->errors)) {
			$this->openfile();
		}
	}

	/**
	 * Whether the connection, table drop or any SQL statement failed.
	 *
	 * @since n.e.x.t
	 * @return bool
	 */
	public function has_errors(): bool {

		return ! empty($this->errors);
	}

	/**
	 * The errors recorded during the import.
	 *
	 * @since n.e.x.t
	 * @return string[]
	 */
	public function get_errors(): array {

		return $this->errors;
	}

	/**
	 * Connect to the database
	 *
	 * @return void
	 */
	private function connect(): void {

		try {
			$host = $this->host;
			$port = '';

			// DB_HOST may carry a port ("127.0.0.1:3307"), which a PDO DSN needs separately.
			if (preg_match('/^([^:\/]+):(\d+)$/', $host, $matches)) {
				$host = $matches[1];
				$port = ';port=' . $matches[2];
			}

			$this->db = new PDO('mysql:host=' . $host . $port . ';dbname=' . $this->database, $this->username, $this->password);
			$this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		} catch (PDOException $e) {
			$this->db       = null;
			$this->errors[] = 'Cannot connect: ' . $e->getMessage();
		}
	}

	/**
	 * Run queries
	 *
	 * Failures are recorded, never echoed: this runs in web/AJAX and cron
	 * contexts where output is lost, and a swallowed error previously let the
	 * import report success.
	 *
	 * @param string $query The query to perform.
	 * @return \PDOStatement|false
	 */
	private function query(string $query) {

		try {
			$statement = $this->db->query($query);

			// A multi-statement query reports later failures only when
			// its remaining result sets are consumed.
			if ($statement instanceof \PDOStatement) {
				while ($statement->nextRowset()) {
					continue;
				}
			}

			return $statement;
		} catch (PDOException $e) {
			$this->errors[] = 'Error with query: ' . $e->getMessage();
			return false;
		} catch (Error $e) {
			$this->errors[] = 'Error with query: ' . $e->getMessage();
			return false;
		}
	}

	/**
	 * Refuse an SQL file with a statement the executor would leave buffered.
	 *
	 * This runs before any table is dropped. It deliberately uses the same
	 * line-boundary rules as openfile(), including trailing SQL comments.
	 *
	 * @since n.e.x.t
	 * @return void
	 */
	private function validateStatementBoundaries(): void {

		if (! is_readable($this->filename)) {
			$this->errors[] = 'Error importing: File could not be opened.';
			return;
		}

		$fp       = fopen($this->filename, 'r');
		$buffered = '';

		if (false === $fp) {
			$this->errors[] = 'Error importing: File could not be opened.';
			return;
		}

		while (($line = fgets($fp)) !== false) {
			$trimmed = trim($line);

			if ('' === $trimmed || 0 === strpos($trimmed, '--') || 0 === strpos($trimmed, '#')) {
				continue;
			}

			$buffered .= $line;

			if ($this->lineEndsStatement($line)) {
				$buffered = '';
			}
		}

		fclose($fp);

		if ('' !== trim($buffered)) {
			$this->errors[] = 'Refusing to import: the SQL file ends with an incomplete statement.';
		}
	}

	/**
	 * Whether a line closes a statement, optionally followed by a SQL comment.
	 *
	 * @since n.e.x.t
	 * @param string $line SQL line.
	 * @return bool
	 */
	private function lineEndsStatement(string $line): bool {

		return 1 === preg_match('/;\s*(?:(?:--|#).*)?$/', trim($line));
	}

	/**
	 * Drop the tables the SQL file is about to recreate.
	 *
	 * The set is exactly the tables named in the file, never a prefix match:
	 * `{base_prefix}{site_id}%` also matches the tables of sites 20-29 and
	 * 200-299 when importing into site 2. Every name must belong to the target
	 * site; a file that names anything else is refused before any table is
	 * dropped.
	 *
	 * @param int|bool $site_id The site ID.
	 * @return void
	 */
	private function dropTables($site_id = false): void {

		global $wpdb;

		if (! $site_id) {
			return;
		}

		$tables = \TenUp\MU_Migration\Helpers\extract_sql_table_names($this->filename);

		$partition = \TenUp\MU_Migration\Helpers\partition_tables_for_blog($tables, (int) $site_id, $wpdb->base_prefix, is_multisite());

		if (! empty($partition['rejected'])) {
			$this->errors[] = 'Refusing to import: the SQL file references tables that do not belong to site ' . (int) $site_id . ': ' . implode(', ', array_slice($partition['rejected'], 0, 10));
			return;
		}

		foreach ($partition['allowed'] as $table) {
			$table = str_replace('`', '``', $table);

			if ($this->forceDropTables === true) {
				// Delete table with foreign key checks disabled — split into
				// separate statements because PDO does not support multi-statement
				// queries by default (PDO::ATTR_EMULATE_PREPARES off).
				$this->query('SET FOREIGN_KEY_CHECKS=0');
				$dropped = $this->query('DROP TABLE IF EXISTS `' . $table . '`');
				$this->query('SET FOREIGN_KEY_CHECKS=1');
			} else {
				// Delete table
				$dropped = $this->query('DROP TABLE IF EXISTS `' . $table . '`');
			}

			if (false === $dropped) {
				return;
			}
		}
	}

	/**
	 * Open $filename, loop through and import the commands
	 *
	 * Stops at the first failing statement and rolls back any open
	 * transaction, so the caller sees a failed import instead of a partial
	 * one reported as complete.
	 *
	 * @return void
	 */
	private function openfile(): void {

		try {
			// If file cannot be found throw error
			if (! file_exists($this->filename)) {
				throw new Exception('File not found.');
			}

			// Read in entire file
			$fp = fopen($this->filename, 'r');

			if (false === $fp) {
				throw new Exception('File could not be opened.');
			}

			// Temporary variable, used to store current query
			$templine = '';

			// Loop through each line
			while (($line = fgets($fp)) !== false) {
				$trimmed = trim($line);

				// Match preflight: skip blank, indented --, and # comment lines.
				if ('' === $trimmed || 0 === strpos($trimmed, '--') || 0 === strpos($trimmed, '#')) {
					continue;
				}

				// Add this line to the current segment
				$templine .= $line;

				// A trailing SQL comment after the terminator is still the end.
				if ($this->lineEndsStatement($line)) {
					if (false === $this->query($templine)) {
						$this->query('ROLLBACK');
						break;
					}

					// Reset temp variable to empty
					$templine = '';
				}
			}

			if ('' !== trim($templine) && empty($this->errors)) {
				$this->errors[] = 'Error importing: the SQL file ended with an incomplete statement.';
			}

			// Close the file
			fclose($fp);
		} catch (Exception $e) {
			$this->errors[] = 'Error importing: ' . $e->getMessage();
		}
	}
}
