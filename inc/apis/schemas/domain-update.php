<?php
/**
 * Schema for domain@update.
 *
 * @package WP_Ultimo\API\Schemas
 * @since 2.0.11
 */

// Exit if accessed directly
defined('ABSPATH') || exit;

use WP_Ultimo\Database\Domains\Domain_Stage;

/**
 * Schema for domain@update.
 *
 * @since 2.0.11
 * Loaded by wu_rest_get_endpoint_schema() for the REST API, WP-CLI and MCP.
 * Maintained by hand: update it when the model's settable fields change.
 *
 * @since 2.0.11
 */
return [
	'domain'           => [
		'description' => __("Your Domain name. You don't need to put http or https in front of your domain in this field. e.g: example.com.", 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
	],
	'blog_id'          => [
		'description' => __('The blog ID attached to this domain.', 'ultimate-multisite'),
		'type'        => 'integer',
		'required'    => false,
	],
	'active'           => [
		'description' => __('Set this domain as active (true), which means available to be used, or inactive (false).', 'ultimate-multisite'),
		'type'        => 'boolean',
		'required'    => false,
	],
	'primary_domain'   => [
		'description' => __("Define true to set this as primary domain of a site, meaning it's the main url, or set false.", 'ultimate-multisite'),
		'type'        => 'boolean',
		'required'    => false,
	],
	'secure'           => [
		'description' => __('If this domain has some SSL security or not.', 'ultimate-multisite'),
		'type'        => 'boolean',
		'required'    => false,
	],
	'stage'            => [
		'description' => __('The state of the domain model object. Can be one of this options: checking-dns, checking-ssl-cert, done-without-ssl, done and failed.', 'ultimate-multisite'),
		'type'        => 'string',
		'required'    => false,
		'enum'        => [
			Domain_Stage::CHECKING_DNS,
			Domain_Stage::CHECKING_SSL,
			Domain_Stage::DONE_WITHOUT_SSL,
			Domain_Stage::DONE,
			Domain_Stage::FAILED,
			Domain_Stage::SSL_FAILED,
		],
	],
	'date_created'     => [
		'description' => __('Date when the domain was created. If no date is set, the current date and time will be used.', 'ultimate-multisite'),
		'type'        => 'string',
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
