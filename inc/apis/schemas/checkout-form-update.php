<?php
/**
 * Schema for checkout@form-update.
 *
 * @package WP_Ultimo\API\Schemas
 * @since 2.0.11
 */

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Schema for checkout@form-update.
 *
 * @since 2.0.11
 * Loaded by wu_rest_get_endpoint_schema() for the REST API, WP-CLI and MCP.
 * Maintained by hand: update it when the model's settable fields change.
 *
 * @since 2.0.11
 */
return [
	'slug'                        => [
		'description' => __('The checkout form slug. It needs to be unique and preferably make it clear what it is about. E.g. my_checkout_form.', 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
	],
	'name'                        => [
		'description' => __('Your checkout form name, which is used as checkout form title as well.', 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
	],
	'active'                      => [
		'description' => __('Set this checkout form as active (true), which means available to be used, or inactive (false).', 'ultimate-multisite'),
		'type'        => 'boolean',
		'required'    => false,
	],
	'custom_css'                  => [
		'description' => __('Custom CSS code for the checkout form.', 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
	],
	'settings'                    => [
		'description' => __('The checkout form settings and configurations.', 'ultimate-multisite'),
		'type'        => ['array', 'object', 'string'],
		'required'    => false,
	],
	'allowed_countries'           => [
		'description' => __('The allowed countries that can access this checkout.', 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
	],
	'thank_you_page_id'           => [
		'description' => __('The thank you page ID. This page is shown after a successful purchase.', 'ultimate-multisite'),
		'type'        => 'integer',
		'required'    => false,
	],
	'conversion_snippets'         => [
		'description' => __('Snippets to run on thank you page.', 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
	],
	'template'                    => [
		'description' => __("Template mode. Can be either 'blank', 'single-step', 'multi-step' or 'simple'.", 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
		'enum'        => [
			'blank',
			'single-step',
			'multi-step',
			'simple',
		],
	],
	'date_created'                => [
		'description' => __('Model creation date.', 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
	],
	'date_modified'               => [
		'description' => __('Model last modification date.', 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
	],
	'migrated_from_id'            => [
		'description' => __('The ID of the original 1.X model that was used to generate this item on migration.', 'ultimate-multisite'),
		'type'        => 'integer',
		'required'    => false,
	],
	'skip_validation'             => [
		'description' => __('Set true to have field information validation bypassed when saving this event.', 'ultimate-multisite'),
		'type'        => 'boolean',
		'required'    => false,
	],
	'after_checkout_action'       => [
		'description' => __('Action to perform after checkout.', 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
	],
	'after_checkout_landing_path' => [
		'description' => __('Local path after authentication.', 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
	],
];
