<?php
/**
 * Schema for event@update.
 *
 * @package WP_Ultimo\API\Schemas
 * @since 2.0.11
 */

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Schema for event@update.
 *
 * @since 2.0.11
 * Loaded by wu_rest_get_endpoint_schema() for the REST API, WP-CLI and MCP.
 * Maintained by hand: update it when the model's settable fields change.
 *
 * @since 2.0.11
 */
return [
	'severity'         => [
		'description' => __('Severity of the problem.', 'ultimate-multisite'),
		'type'        => 'integer',
		'required'    => false,
	],
	'date_created'     => [
		'description' => __('Date when the event was created.', 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
	],
	'payload'          => [
		'description' => __('Payload of the event.', 'ultimate-multisite'),
		'type'        => 'object',
		'required'    => false,
	],
	'initiator'        => [
		'description' => __('The type of user responsible for initiating the event. There are two options: Manual and System. By default, the event is saved as manual.', 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
		'enum'        => [
			'system',
			'manual',
		],
	],
	'object_type'      => [
		'description' => __("The type of object related to this event. It's usually the model name.", 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
	],
	'slug'             => [
		'description' => __('The event slug. It needs to be unique and preferably make it clear what it is about. Example: account_created is about creating an account.', 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
	],
	'object_id'        => [
		'description' => __('The ID of the related objects.', 'ultimate-multisite'),
		'type'        => 'integer',
		'required'    => false,
	],
	'date_modified'    => [
		'description' => __('Model last modification date.', 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
	],
	'migrated_from_id' => [
		'description' => __('The ID of the original 1.X model that was used to generate this item on migration.', 'ultimate-multisite'),
		'type'        => 'integer',
		'required'    => false,
	],
	'skip_validation'  => [
		'description' => __('Set true to have field information validation bypassed when saving this event.', 'ultimate-multisite'),
		'type'        => 'boolean',
		'required'    => false,
	],
];
