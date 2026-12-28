<?php
/**
 * Schema for customer@update.
 *
 * @package WP_Ultimo\API\Schemas
 * @since 2.0.11
 */

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Schema for customer@update.
 *
 * @since 2.0.11
 * Loaded by wu_rest_get_endpoint_schema() for the REST API, WP-CLI and MCP.
 * Maintained by hand: update it when the model's settable fields change.
 *
 * @since 2.0.11
 */
return [
	'user_id'            => [
		'description' => __('The WordPress user ID attached to this customer.', 'ultimate-multisite'),
		'type'        => 'integer',
		'required'    => false,
	],
	'date_registered'    => [
		'description' => __('Date when the customer was created.', 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
	],
	'email_verification' => [
		'description' => __('Email verification status - either `none`, `pending`, or `verified`.', 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
		'enum'        => [
			'verified',
			'pending',
			'none',
		],
	],
	'last_login'         => [
		'description' => __('Date this customer last logged in.', 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
	],
	'has_trialed'        => [
		'description' => __('Whether or not the customer has trialed before.', 'ultimate-multisite'),
		'type'        => 'boolean',
		'required'    => false,
	],
	'vip'                => [
		'description' => __('If this customer is a VIP customer or not.', 'ultimate-multisite'),
		'type'        => 'boolean',
		'required'    => false,
	],
	'ips'                => [
		'description' => __('List of IP addresses used by this customer.', 'ultimate-multisite'),
		'type'        => 'array',
		'required'    => false,
	],
	'extra_information'  => [
		'description' => __('Any extra information related to this customer.', 'ultimate-multisite'),
		'type'        => 'array',
		'required'    => false,
	],
	'type'               => [
		'description' => __("The customer type. Can be 'customer'.", 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
		'enum'        => [
			'customer',
		],
	],
	'signup_form'        => [
		'description' => __('The form used to signup.', 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
	],
	'date_created'       => [
		'description' => __('Model creation date.', 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
	],
	'date_modified'      => [
		'description' => __('Model last modification date.', 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
	],
	'migrated_from_id'   => [
		'description' => __('The ID of the original 1.X model that was used to generate this item on migration.', 'ultimate-multisite'),
		'type'        => 'integer',
		'required'    => false,
	],
	'skip_validation'    => [
		'description' => __('Set true to have field information validation bypassed when saving this event.', 'ultimate-multisite'),
		'type'        => 'boolean',
		'required'    => false,
	],
	'checkout_blog_id'   => [
		'description' => __('The blog ID.', 'ultimate-multisite'),
		'type'        => 'integer',
		'required'    => false,
	],
	'network_id'         => [
		'description' => __('Network ID.', 'ultimate-multisite'),
		'type'        => ['integer', 'null'],
		'required'    => false,
	],
];
