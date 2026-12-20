<?php
/**
 * Limitation manager.
 *
 * This class centralizes the limitation modules.
 *
 * @package WP_Ultimo
 * @subpackage Limitations
 * @since 2.0.0
 */

namespace WP_Ultimo\Objects;

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Limitation manager.
 *
 * This class centralizes the limitation modules.
 *
 * @since 2.0.0
 *
 * @property-read \WP_Ultimo\Limitations\Limit_Post_Types $post_types
 * @property-read \WP_Ultimo\Limitations\Limit_Plugins $plugins
 * @property-read \WP_Ultimo\Limitations\Limit_Sites $sites
 * @property-read \WP_Ultimo\Limitations\Limit_Themes $themes
 * @property-read \WP_Ultimo\Limitations\Limit_Visits $visits
 * @property-read \WP_Ultimo\Limitations\Limit_Disk_Space $disk_space
 * @property-read \WP_Ultimo\Limitations\Limit_Users $users
 * @property-read \WP_Ultimo\Limitations\Limit_Site_Templates $site_templates
 * @property-read \WP_Ultimo\Limitations\Limit_Domain_Mapping $domain_mapping
 * @property-read \WP_Ultimo\Limitations\Limit_Customer_User_Role $customer_user_role
 * @property-read \WP_Ultimo\Limitations\Limit_Hide_Footer_Credits $hide_credits
 */
class Limitations implements \JsonSerializable {

	/**
	 * Caches early limitation queries to prevent
	 * to many database hits.
	 *
	 * @since 2.0.0
	 * @var array
	 */
	private static $limitations_cache = [];

	/**
	 * Version of the limitation schema.
	 *
	 * @since 2.0.0
	 * @var integer
	 */
	protected $version = 2;

	/**
	 * Limitation modules.
	 *
	 * @since 2.0.0
	 * @var array
	 */
	protected $modules = [];

	/**
	 * The current limitation being merged in merge_recursive.
	 *
	 * @since 2.1.0
	 * @var string
	 */
	protected $current_merge_id = '';

	protected array $raw_module_data;

	/**
	 * Constructs the limitation class with module data.
	 *
	 * @since 2.0.0
	 *
	 * @param array $modules_data Array of modules data.
	 */
	public function __construct($modules_data = []) {

		$this->raw_module_data = $modules_data;
	}

	/**
	 * Returns the module via magic getter.
	 *
	 * @since 2.0.0
	 *
	 * @param string $name The module name.
	 * @return \WP_Ultimo\Limitations\Limit
	 */
	public function __get($name) {

		$module = wu_get_isset($this->modules, $name, false);

		if (false === $module) {
			$module = self::build($this->raw_module_data[ $name ] ?? [], $name);
			if ($module) {
				$this->modules[ $name ] = $module;
				return $this->modules[ $name ];
			}
		}

		return $module;
	}

	/**
	 * Prepare to serialization.
	 *
	 * @see requires php 7.3
	 * @since 2.0.0
	 * @return array
	 */
	public function __serialize() {

		return $this->to_array();
	}

	/**
	 * Handles un-serialization.
	 *
	 * @since 2.0.0
	 *
	 * @see requires php 7.3
	 * @param array $modules_data Array of modules data.
	 * @return void
	 */
	public function __unserialize($modules_data) {
		$this->raw_module_data = $modules_data;
	}

	/**
	 * Builds the module list based on the module data.
	 *
	 * @since 2.0.0
	 *
	 * @param array $modules_data Array of modules data.
	 * @return self
	 */
	public function build_modules($modules_data) {

		$this->raw_module_data = $modules_data;

		return $this;
	}

	/**
	 * Build a module, based on the data.
	 *
	 * @since 2.0.0
	 *
	 * @param string|array $data The module data.
	 * @param string       $module_name The module_name.
	 * @return false|\WP_Ultimo\Limitations\Limit
	 */
	public static function build($data, $module_name) {

		$class = wu_get_isset(self::repository(), $module_name);

		if (class_exists($class)) {
			if (is_string($data)) {
				$data = json_decode($data, true);
			}

			return new $class($data);
		}

		return false;
	}

	/**
	 * Checks if a limitation model exists in this limitations.
	 *
	 * @since 2.0.0
	 *
	 * @param string $module The module name.
	 * @return bool
	 */
	public function exists($module) {

		return (bool) wu_get_isset($this->raw_module_data, $module, false);
	}

	/**
	 * Checks if we have any limitation modules setup at all.
	 *
	 * @since 2.0.0
	 * @return boolean
	 */
	public function has_limitations() {

		foreach ($this->raw_module_data as $module) {
			if (! empty($module['enabled'])) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Checks if a particular module is enabled.
	 *
	 * @since 2.0.0
	 *
	 * @param string $module_name Module name.
	 * @return boolean
	 */
	public function is_module_enabled($module_name) {

		return $this->raw_module_data[ $module_name ]['enabled'] ?? false;
	}

	/**
	 * Returns all user role quotas.
	 *
	 * Older integrations call this method through limitable models. The current
	 * customer-user-role limitation stores a single role instead of per-role
	 * quotas, so keep the compatibility API array-shaped without inventing quota
	 * values.
	 *
	 * @since 2.0.0
	 * @return array
	 */
	public function get_user_role_quotas() {

		return [];
	}

	/**
	 * Returns the customer roles allowed by these limitations.
	 *
	 * @since 2.0.0
	 * @return array
	 */
	public function get_allowed_user_roles() {

		$role = $this->customer_user_role->get_limit();

		return empty($role) ? [] : [$role];
	}

	/**
	 * Merges limitations from other entities.
	 *
	 * This is what we use to combine different limitations from
	 * different sources. For example: we override the limitations
	 * of site with restrictions coming from the membership,
	 * products, etc.
	 *
	 * @since 2.0.0
	 *
	 * @param array|bool $override    A limitation array or a boolean to override the values from first to last limitation.
	 * @param array      ...$limitations Limitation arrays.
	 * @return self
	 */
	public function merge($override = false, ...$limitations) {

		if ( ! is_bool($override)) {
			$limitations[] = $override;

			$override = false;
		}

		$results = $this->to_array();

		foreach ($limitations as $limitation) {
			if (is_a($limitation, self::class)) {
				$limitation = $limitation->to_array();
			}

			if ( ! is_array($limitation)) {
				continue;
			}

			if ( ! $override && is_array($results['site_templates'] ?? null) && is_array($limitation['site_templates'] ?? null) && 'default' !== ($results['site_templates']['mode'] ?? 'default') && 'default' === ($limitation['site_templates']['mode'] ?? 'default')) {
				/*
				 * The default site-template mode contributes no restriction. Do not let
				 * an addon using it weaken a previously merged plan restriction.
				 */
				$limitation['site_templates']['mode'] = $results['site_templates']['mode'];
			}

			$this->merge_recursive($results, $limitation, ! $override);
		}

		return new self($results);
	}

	/**
	 * Merges a limitation array
	 *
	 * @since 2.0.20
	 *
	 * @param array $array1 The arrays original.
	 * @param array $array2 The array to be merged in.
	 * @param bool  $should_sum If we should add up numeric values instead of replacing the original.
	 * @return void
	 */
	protected function merge_recursive(array &$array1, array &$array2, $should_sum = true) {

		$current_id = $this->current_merge_id;
		$a2_enabled = array_key_exists('enabled', $array2) ? $array2['enabled'] : 'not-set';

		$force_enabled_list = [
			'plugins',
			'themes',
		];

		$force_enabled = in_array($current_id, $force_enabled_list, true);

		/*
		 * Disabled additive modules contribute no restrictions. In particular,
		 * product editors can persist null here for modules hidden from the form.
		 * Plugins and themes are always force-enabled below, because per-item
		 * behaviours apply even when the module flag is off.
		 */
		if ($should_sum && ! $force_enabled && (false === $a2_enabled || null === $a2_enabled)) {
			return;
		}

		if ($force_enabled && (! wu_get_isset($array1, 'enabled', true) || ! wu_get_isset($array2, 'enabled', true))) {
			$array1['enabled'] = true;
			$array2['enabled'] = true;
		}

		/*
		 * Only collapse a module to {enabled:false} when the enabled flag is
		 * explicitly set to a boolean false — not when it is absent or an
		 * empty string. An empty string arrives from external flows (e.g. the
		 * WooCommerce addon) where capability flags were never written; it
		 * means "not configured" and must NOT suppress inherited values.
		 *
		 * @since 2.7.1
		 */
		$a1_enabled = wu_get_isset($array1, 'enabled', 'not-set');

		if (false === $a1_enabled) {
			$array1 = [
				'enabled' => false,
			];
		}

		foreach ($array2 as $key => &$value) {
			/**
			 * Here we need to work with arrays and some limits
			 * as themes and plugins have stdClass values.
			 */
			$value = is_object($value) ? get_object_vars($value) : $value;

			$is_default_behavior = ('behavior' === $key && 'default' === $value)
				|| (is_array($value) && 'default' === ($value['behavior'] ?? null));

			if ($should_sum && in_array($current_id, $force_enabled_list, true) && $is_default_behavior) {
				continue;
			}

			if (isset($array1[ $key ])) {
				$array1[ $key ] = is_object($array1[ $key ]) ? get_object_vars($array1[ $key ]) : $array1[ $key ];
			}

			if (is_array($value) && isset($array1[ $key ]) && is_array($array1[ $key ])) {
				$array1_id = wu_get_isset($array1[ $key ], 'id', $current_id ?: $key);

				$this->current_merge_id = wu_get_isset($value, 'id', $array1_id);

				$this->merge_recursive($array1[ $key ], $value, $should_sum);

				$this->current_merge_id = $current_id;
			} else {
				$original_value = wu_get_isset($array1, $key);

				// If the value is 0 or '' it can be an unlimited value
				$is_unlimited = (is_numeric($value) || '' === $value) && 0 === (int) $value;

				if ($should_sum && $is_unlimited) {
					/*
					 * Unlimited values saved by an add-on are neutral. They must not
					 * erase a finite restriction inherited from the membership plan.
					 */
					continue;
				} elseif ($should_sum && ('' === $original_value || 0 === $original_value)) {
					/**
					 *  We use values 0 or '' as unlimited in our limits
					 */
					continue;
				} elseif ($should_sum && is_null($value) && ! is_null($original_value)) {
					/*
					 * Null values should not overwrite existing values in additive mode.
					 * A null limit means "no restriction configured" and should not
					 * remove restrictions from previously merged limitations.
					 */
					continue;
				} elseif (isset($array1[ $key ]) && is_numeric($array1[ $key ]) && is_numeric($value) && $should_sum && ! $is_unlimited) {
					$array1[ $key ] = ((int) $array1[ $key ]) + $value;
				} elseif ('visibility' === $key && isset($array1[ $key ]) && $should_sum) {
					/*
					 * Hidden takes priority over visible: if any source restricts
					 * visibility to 'hidden', the item must be hidden. A product or
					 * membership that marks a plugin/theme as hidden should always
					 * override a default of 'visible'.
					 *
					 * Priority: hidden (1) > visible (0)
					 */
					$key_priority = [
						'visible' => 0,
						'hidden'  => 1,
					];

					$array1[ $key ] = $key_priority[ $value ] > $key_priority[ $array1[ $key ] ] ? $value : $array1[ $key ];
				} elseif ('behavior' === $key && isset($array1[ $key ]) && $should_sum) {
					$key_priority_list = [
						'plugins' => [
							'default'               => 10,
							'force_inactive_locked' => 20,
							'force_inactive'        => 30,
							'force_active_locked'   => 40,
							'force_active'          => 50,
						],
						'site'    => [
							'not_available' => 10,
							'available'     => 20,
							'pre_selected'  => 30,
						],
						'themes'  => [
							'not_available' => 10,
							'available'     => 20,
							'force_active'  => 30,
						],
					];

					$key_priority = apply_filters("wu_limitation_{$current_id}_priority", $key_priority_list[ $current_id ]);

					$array1[ $key ] = $key_priority[ $value ] > $key_priority[ $array1[ $key ] ] ? $value : $array1[ $key ];
				} else {

					// Avoid change true values
					$array1[ $key ] = true !== $original_value || ! $should_sum ? $value : true;
				}
			}
		}
	}

	/**
	 * Converts the limitations list to an array.
	 *
	 * @since 2.0.0
	 */
	public function to_array(): array {
		return $this->raw_module_data;
	}

	/**
	 * Returns a JSON-serializable representation of the limitations.
	 *
	 * Implements JsonSerializable so that json_encode() produces the same
	 * output as to_array() instead of serializing only public properties
	 * (which would yield {} because all properties are protected/private).
	 *
	 * @since 2.0.11
	 * @return array
	 */
	#[\ReturnTypeWillChange]
	public function jsonSerialize() {

		return $this->to_array();
	}

	/**
	 * Static method to return limitations in very early stages of the WordPress lifecycle.
	 *
	 * @since 2.0.0
	 *
	 * @param string $slug Slug of the model.
	 * @param int    $id ID of the model.
	 * @return \WP_Ultimo\Objects\Limitations
	 */
	public static function early_get_limitations($slug, $id) {

		$meta_table = self::get_meta_table($slug);

		if ( ! $meta_table) {
			return [];
		}

		[$table_name, $id_column] = $meta_table;

		$cache = static::$limitations_cache;

		// Model IDs are only unique within a network's own tables.
		$key = sprintf('%s-%s', $table_name, $id);

		if (isset($cache[ $key ])) {
			return $cache[ $key ];
		}

		global $wpdb;

		$limitations = [];

		$sql = $wpdb->prepare("SELECT meta_value FROM {$table_name} WHERE meta_key = 'wu_limitations' AND  {$id_column} = %d LIMIT 1", $id); // phpcs:ignore

		$results = $wpdb->get_var($sql); // phpcs:ignore

		if ( ! empty($results)) {
			$limitations = maybe_unserialize($results);
		}

		/*
		 * Caches the results.
		 */
		static::$limitations_cache[ $key ] = $limitations;

		return $limitations;
	}

	/**
	 * Flushes the in-memory limitations cache of a model.
	 *
	 * @since 2.21.0
	 *
	 * @param string $slug The slug of the model.
	 * @param int    $id The id of the model.
	 * @return void
	 */
	public static function flush_limitations_cache($slug, $id): void {

		$meta_table = self::get_meta_table($slug);

		if ( ! $meta_table) {
			return;
		}

		unset(static::$limitations_cache[ sprintf('%s-%s', $meta_table[0], $id) ]);
	}

	/**
	 * Delete limitations.
	 *
	 * @since 2.0.0
	 *
	 * @param string $slug The slug of the model.
	 * @param int    $id The id of the meta id.
	 * @return void
	 */
	public static function remove_limitations($slug, $id): void {

		global $wpdb;

		$meta_table = self::get_meta_table($slug);

		if ( ! $meta_table) {
			return;
		}

		[$table_name, $id_column] = $meta_table;

		$sql = $wpdb->prepare("DELETE FROM {$table_name} WHERE meta_key = 'wu_limitations' AND  {$id_column} = %d LIMIT 1", $id); // phpcs:ignore

		$wpdb->get_var($sql); // phpcs:ignore

		unset(static::$limitations_cache[ sprintf('%s-%s', $table_name, $id) ]);
	}

	/**
	 * Resolve the meta table and ID column that store a model's limitations.
	 *
	 * Ultimate Multisite tables are network-scoped (`wu_{network_id}_*`) on
	 * secondary networks, so model IDs must be looked up in the current
	 * network's table. Site limitations live in the shared blogmeta table.
	 *
	 * @since 2.17.3
	 *
	 * @param string $slug The model slug.
	 * @return array{0: string, 1: string}|null Table name and ID column, or null for unknown models.
	 */
	protected static function get_meta_table($slug): ?array {

		global $wpdb;

		/*
		 * $slug is used to build the meta table and column names, so it
		 * must never be taken from request input verbatim. Validate it against
		 * a fixed allow-list of the models that actually carry limitations to
		 * prevent SQL injection through the identifier.
		 */
		if ( ! in_array($slug, ['membership', 'product', 'customer', 'site'], true)) {
			return null;
		}

		if ('site' === $slug) {
			return ["{$wpdb->base_prefix}blogmeta", 'blog_id'];
		}

		$network_prefix = '';
		$network_id     = get_current_network_id();

		if (get_main_network_id() !== $network_id) {
			$network_prefix = $network_id . '_';
		}

		return ["{$wpdb->base_prefix}wu_{$network_prefix}{$slug}meta", "wu_{$slug}_id"];
	}

	/**
	 * Returns an empty permission set, with modules.
	 *
	 * @since 2.0.0
	 * @return self
	 */
	public static function get_empty() {

		$modules_data = [];

		foreach (self::repository() as $module_name => $class_name) {
			$modules_data[ $module_name ] = $class_name::default_state();
		}

		return new self($modules_data);
	}

	/**
	 * Repository of the limitation modules.
	 *
	 * @see wu_register_limit_module()
	 *
	 * @since 2.0.0
	 * @return array
	 */
	public static function repository() {

		$classes = [
			'post_types'         => \WP_Ultimo\Limitations\Limit_Post_Types::class,
			'plugins'            => \WP_Ultimo\Limitations\Limit_Plugins::class,
			'sites'              => \WP_Ultimo\Limitations\Limit_Sites::class,
			'themes'             => \WP_Ultimo\Limitations\Limit_Themes::class,
			'visits'             => \WP_Ultimo\Limitations\Limit_Visits::class,
			'disk_space'         => \WP_Ultimo\Limitations\Limit_Disk_Space::class,
			'users'              => \WP_Ultimo\Limitations\Limit_Users::class,
			'site_templates'     => \WP_Ultimo\Limitations\Limit_Site_Templates::class,
			'domain_mapping'     => \WP_Ultimo\Limitations\Limit_Domain_Mapping::class,
			'customer_user_role' => \WP_Ultimo\Limitations\Limit_Customer_User_Role::class,
			'hide_credits'       => \WP_Ultimo\Limitations\Limit_Hide_Footer_Credits::class,
		];

		return apply_filters('wu_limit_classes', $classes);
	}
}
