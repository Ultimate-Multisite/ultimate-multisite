<?php
/**
 * Base Custom Database Table Schema Class.
 */

namespace WP_Ultimo\Database\Engine;

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * The base class that all other database base classes extend.
 *
 * This class attempts to provide some universal immutability to all other
 * classes that extend it, starting with a magic getter, but likely expanding
 * into a magic call handler and others.
 *
 * @since 1.0.0
 */
class Schema extends \BerlinDB\Database\Schema {

	use Network_Prefix;

	protected $prefix = 'wu';

	/**
	 * Column objects by schema class and table prefix.
	 *
	 * @since n.e.x.t
	 * @var array<string, array>
	 */
	private static $built_columns = [];

	/**
	 * Change the prefix if needed.
	 */
	public function __construct() {

		$this->update_prefix_with_network_id();

		// Every model query creates its schema again. The columns of a schema class never
		// change during a request, and building and validating them is the slow part.
		$key = static::class . '|' . $this->prefix;

		if (isset(self::$built_columns[ $key ])) {
			$this->columns = self::$built_columns[ $key ];

			return;
		}

		parent::__construct();

		self::$built_columns[ $key ] = $this->columns;
	}
}
