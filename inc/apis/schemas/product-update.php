<?php
/**
 * Schema for product@update.
 *
 * @package WP_Ultimo\API\Schemas
 * @since 2.0.11
 */

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Schema for product@update.
 *
 * @since 2.0.11
 * Loaded by wu_rest_get_endpoint_schema() for the REST API, WP-CLI and MCP.
 * Maintained by hand: update it when the model's settable fields change.
 *
 * @since 2.0.11
 */
return [
	'featured_image_id'     => [
		'description' => __('The ID of the feature image of the product.', 'ultimate-multisite'),
		'type'        => 'integer',
		'required'    => false,
	],
	'slug'                  => [
		'description' => __('The product slug. It needs to be unique and preferably make it clear what it is about. Example: my_new_product.', 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
	],
	'name'                  => [
		'description' => __('Your product name, which is used as product title as well.', 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
	],
	'description'           => [
		'description' => __('A description for the product, usually a short text.', 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
	],
	'currency'              => [
		'description' => __("The currency that this product accepts. It's a 3-letter code. E.g. 'USD'.", 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
	],
	'pricing_type'          => [
		'description' => __("The pricing type can be 'free', 'paid', 'contact_us' or 'pay_what_you_want'.", 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
		'enum'        => [
			'free',
			'paid',
			'contact_us',
			'pay_what_you_want',
		],
	],
	'trial_duration'        => [
		'description' => __('The duration of the trial period of this product, if the product has one.', 'ultimate-multisite'),
		'type'        => 'integer',
		'required'    => false,
	],
	'trial_duration_unit'   => [
		'description' => __('The unit of the trial duration amount. Can be day, week, month or year.', 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
		'enum'        => [
			'day',
			'week',
			'month',
			'year',
		],
	],
	'duration'              => [
		'description' => __('Time interval between charges.', 'ultimate-multisite'),
		'type'        => 'integer',
		'required'    => false,
	],
	'duration_unit'         => [
		'description' => __('Time interval unit between charges.', 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
		'enum'        => [
			'day',
			'month',
			'week',
			'year',
		],
	],
	'amount'                => [
		'description' => __('The value of this product. E.g. 19.99.', 'ultimate-multisite'),
		'type'        => 'integer',
		'required'    => false,
	],
	'setup_fee'             => [
		'description' => __('The setup fee value, if the product has one. E.g. 159.99.', 'ultimate-multisite'),
		'type'        => 'integer',
		'required'    => false,
	],
	'active'                => [
		'description' => __('Set this product as active (true), which means available to be used, or inactive (false).', 'ultimate-multisite'),
		'type'        => 'boolean',
		'required'    => false,
	],
	'type'                  => [
		'description' => __("The default product types are 'product', 'service' and 'package'. More types can be add using the product type filter.", 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
		'enum'        => [
			'plan',
			'service',
			'package',
		],
	],
	'parent_id'             => [
		'description' => __('The ID from another Product that this product is related to.', 'ultimate-multisite'),
		'type'        => 'integer',
		'required'    => false,
	],
	'recurring'             => [
		'description' => __('Set this product as a recurring one (true), which means the customer paid a defined amount each period of time, or not recurring (false).', 'ultimate-multisite'),
		'type'        => 'boolean',
		'required'    => false,
	],
	'billing_cycles'        => [
		'description' => __('The number of times we should charge this product.', 'ultimate-multisite'),
		'type'        => 'integer',
		'required'    => false,
	],
	'date_created'          => [
		'description' => __('Date when this was created.', 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
	],
	'date_modified'         => [
		'description' => __('Date when this was last modified.', 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
	],
	'taxable'               => [
		'description' => __('Set this product as a taxable one (true), which means tax rules are applied to, or not taxable (false).', 'ultimate-multisite'),
		'type'        => 'boolean',
		'required'    => false,
	],
	'tax_category'          => [
		'description' => __('Category of taxes applied to this product. You need to set this if taxable is set to true.', 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
	],
	'contact_us_label'      => [
		'description' => __("If the product is the 'contact_us' type, it will need a label for the contact us button.", 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
	],
	'contact_us_link'       => [
		'description' => __('The url where the contact us button will lead to.', 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
	],
	'feature_list'          => [
		'description' => __('A list (array) of features of the product.', 'ultimate-multisite'),
		'type'        => 'array',
		'required'    => false,
	],
	'customer_role'         => [
		'description' => __('The customer role of this product.', 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
	],
	'available_addons'      => [
		'description' => __('The available addons of this product.', 'ultimate-multisite'),
		'type'        => 'array',
		'required'    => false,
	],
	'group'                 => [
		'description' => __('The group of this product, if has any.', 'ultimate-multisite'),
		'type'        => 'array',
		'required'    => false,
	],
	'legacy_options'        => [
		'description' => __('If the legacy options are enabled.', 'ultimate-multisite'),
		'type'        => 'boolean',
		'required'    => false,
	],
	'migrated_from_id'      => [
		'description' => __('The ID of the original 1.X model that was used to generate this item on migration.', 'ultimate-multisite'),
		'type'        => 'integer',
		'required'    => false,
	],
	'skip_validation'       => [
		'description' => __('Set true to have field information validation bypassed when saving this event.', 'ultimate-multisite'),
		'type'        => 'boolean',
		'required'    => false,
	],
	'featured_plan'         => [
		'description' => __('Feature list for pricing tables.', 'ultimate-multisite'),
		'type'        => 'array',
		'required'    => false,
	],
	'demo_behavior'         => [
		'description' => __("Either 'delete_after_time' or 'keep_until_live'. Null is ignored (default applied at read time).", 'ultimate-multisite'),
		'type'        => ['string', 'null'],
		'required'    => false,
	],
	'pwyw_minimum_amount'   => [
		'description' => __('The minimum amount customers can pay.', 'ultimate-multisite'),
		'type'        => 'number',
		'required'    => false,
	],
	'pwyw_suggested_amount' => [
		'description' => __('The suggested price shown as the default value.', 'ultimate-multisite'),
		'type'        => 'number',
		'required'    => false,
	],
	'pwyw_recurring_mode'   => [
		'description' => __("The recurring mode: 'customer_choice', 'force_recurring', or 'force_one_time'.", 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
	],
	'network_id'            => [
		'description' => __('Network ID.', 'ultimate-multisite'),
		'type'        => ['integer', 'null'],
		'required'    => false,
	],
];
