<?php
/**
 * Cloudflare Integration.
 *
 * Cloudflare integration providing API access for DNS management.
 *
 * @package WP_Ultimo
 * @subpackage Integrations/Providers
 * @since 2.5.0
 */

namespace WP_Ultimo\Integrations\Providers\Cloudflare;

use WP_Ultimo\Integrations\Integration;

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Cloudflare integration provider.
 *
 * @since 2.5.0
 */
class Cloudflare_Integration extends Integration {

	/**
	 * Constructor.
	 *
	 * @since 2.5.0
	 */
	public function __construct() {

		parent::__construct('cloudflare', 'Cloudflare');

		$this->set_logo(function_exists('wu_get_asset') ? wu_get_asset('cloudflare.svg', 'img/hosts') : '');
		$this->set_tutorial_link('https://ultimatemultisite.com/docs/user-guide/host-integrations/cloudflare');
		$this->set_constants(['WU_CLOUDFLARE_API_KEY', 'WU_CLOUDFLARE_ZONE_ID']);
		$this->set_optional_constants(['WU_CLOUDFLARE_SAAS_ZONE_ID', 'WU_CLOUDFLARE_ACCOUNT_ID']);
		$this->set_supports(['autossl']);
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_description(): string {

		return __('Cloudflare secures and ensures the reliability of your external-facing resources such as websites, APIs, and applications. It protects your internal resources such as behind-the-firewall applications, teams, and devices. And it is your platform for developing globally-scalable applications.', 'ultimate-multisite');
	}

	/**
	 * {@inheritdoc}
	 */
	public function detect(): bool {

		/**
		 * As Cloudflare recently enabled wildcards for all customers,
		 * this integration is no longer auto-detected.
		 *
		 * @since 2.1
		 */
		return false;
	}

	/**
	 * Tests the connection with the Cloudflare API.
	 *
	 * @since 2.5.0
	 * @return true|\WP_Error
	 */
	public function test_connection() {

		$results = $this->cloudflare_api_call('client/v4/user/tokens/verify');

		if (is_wp_error($results)) {
			return $results;
		}

		return true;
	}

	/**
	 * Returns the list of installation fields.
	 *
	 * @since 2.5.0
	 * @return array
	 */
	public function get_fields(): array {

		return [
			'WU_CLOUDFLARE_ZONE_ID'      => [
				'title'       => __('Zone ID', 'ultimate-multisite'),
				'placeholder' => __('e.g. 644c7705723d62e31f700bb798219c75', 'ultimate-multisite'),
			],
			'WU_CLOUDFLARE_API_KEY'      => [
				'title'       => __('API Key', 'ultimate-multisite'),
				'placeholder' => __('e.g. xKGbxxVDpdcUv9dUzRf4i4ngv0QNf1wCtbehiec_o', 'ultimate-multisite'),
				'type'        => 'password',
				'html_attr'   => [
					'autocomplete' => 'new-password',
				],
			],
			'WU_CLOUDFLARE_SAAS_ZONE_ID' => [
				'title'       => __('Custom Hostnames Zone ID', 'ultimate-multisite'),
				'placeholder' => __('e.g. 644c7705723d62e31f700bb798219c75', 'ultimate-multisite'),
				'desc'        => __('Optional. The Zone ID of the Cloudflare zone with Custom Hostnames enabled. When set, custom domains added to subsites will be registered as Custom Hostnames in that zone, enabling automatic SSL provisioning for mapped domains.', 'ultimate-multisite'),
			],
			'WU_CLOUDFLARE_ACCOUNT_ID'   => [
				'title'       => __('Account ID', 'ultimate-multisite'),
				'placeholder' => __('e.g. 023e105f4ecef8ad9ca31a8372d0c353', 'ultimate-multisite'),
				'desc'        => __('Optional. When set, mapping a domain that has no Cloudflare zone yet creates the zone in this account and shows the customer the nameservers to switch to. The API token needs the Zone:Edit and DNS:Edit permissions for the account.', 'ultimate-multisite'),
			],
		];
	}

	/**
	 * Returns the configured Cloudflare account ID, or an empty string.
	 *
	 * @since n.e.x.t
	 * @return string
	 */
	public function get_account_id() {

		return trim($this->get_credential('WU_CLOUDFLARE_ACCOUNT_ID'));
	}

	/**
	 * Whether full-zone onboarding is enabled (an account ID is configured).
	 *
	 * @since n.e.x.t
	 * @return bool
	 */
	public function is_zone_onboarding_enabled() {

		return '' !== $this->get_account_id();
	}

	/**
	 * Fetches a zone by ID.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $zone_id The Cloudflare zone ID.
	 * @return object|\WP_Error The zone object (the API `result`).
	 */
	public function get_zone(string $zone_id) {

		$response = $this->cloudflare_api_call('client/v4/zones/' . rawurlencode($zone_id));

		if (is_wp_error($response)) {
			return $response;
		}

		if (empty($response->result)) {
			return new \WP_Error('cloudflare-zone-not-found', __('Cloudflare returned no zone for this ID.', 'ultimate-multisite'));
		}

		return $response->result;
	}

	/**
	 * Finds a zone by its exact name, limited to the configured account.
	 *
	 * Zones of any status are returned (pending zones included).
	 *
	 * @since n.e.x.t
	 *
	 * @param string $name The zone name, e.g. example.com.
	 * @return object|null|\WP_Error The zone, null when none exists, or an error when the lookup failed.
	 */
	public function find_zone_by_name(string $name) {

		$query      = ['name' => $name];
		$account_id = $this->get_account_id();

		if ('' !== $account_id) {
			$query['account.id'] = $account_id;
		}

		$response = $this->cloudflare_api_call('client/v4/zones', 'GET', $query);

		if (is_wp_error($response)) {
			return $response;
		}

		foreach ((array) ($response->result ?? []) as $zone) {
			if (strtolower((string) ($zone->name ?? '')) !== strtolower($name)) {
				continue;
			}

			// Only operate on zones that belong to the configured account.
			if ('' !== $account_id && isset($zone->account->id) && $account_id !== (string) $zone->account->id) {
				continue;
			}

			return $zone;
		}

		return null;
	}

	/**
	 * Creates a full (nameserver-delegated) zone in the configured account.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $name The zone name, e.g. example.com.
	 * @return object|\WP_Error The created zone (the API `result`).
	 */
	public function create_zone(string $name) {

		$account_id = $this->get_account_id();

		if ('' === $account_id) {
			return new \WP_Error('cloudflare-no-account-id', __('No Cloudflare account ID is configured.', 'ultimate-multisite'));
		}

		$response = $this->cloudflare_api_call(
			'client/v4/zones',
			'POST',
			[
				'name'       => $name,
				'account'    => ['id' => $account_id],
				'type'       => 'full',
				'jump_start' => true,
			]
		);

		if (is_wp_error($response)) {
			return $response;
		}

		if (empty($response->result)) {
			return new \WP_Error('cloudflare-zone-create-failed', __('Cloudflare did not return the created zone.', 'ultimate-multisite'));
		}

		return $response->result;
	}

	/**
	 * Renders the instructions content.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public function get_instructions(): void {

		wu_get_template('wizards/host-integrations/cloudflare-instructions');
	}

	/**
	 * Sends an API call to Cloudflare.
	 *
	 * @since 2.5.0
	 *
	 * @param string $endpoint The endpoint to call.
	 * @param string $method   The HTTP verb. Defaults to GET.
	 * @param array  $data     The data to send.
	 * @return object|\WP_Error
	 */
	public function cloudflare_api_call(string $endpoint = 'client/v4/user/tokens/verify', string $method = 'GET', array $data = []) {

		$api_url = 'https://api.cloudflare.com/';

		$endpoint_url = $api_url . $endpoint;

		$response = wp_remote_request(
			$endpoint_url,
			[
				'method'      => $method,
				'body'        => 'GET' === $method ? $data : wp_json_encode($data),
				'data_format' => 'body',
				'headers'     => [
					'Authorization' => sprintf('Bearer %s', $this->get_credential('WU_CLOUDFLARE_API_KEY')),
					'Content-Type'  => 'application/json',
				],
			]
		);

		if ( ! is_wp_error($response)) {
			$body        = wp_remote_retrieve_body($response);
			$status_code = wp_remote_retrieve_response_code($response);

			// Accept 200 OK and 201 Created (returned by Custom Hostnames POST).
			if (200 === $status_code || 201 === $status_code) {
				return json_decode($body);
			} else {
				$error_message = wp_remote_retrieve_response_message($response);

				return new \WP_Error('cloudflare-error', sprintf('%s: %s', $error_message, $body));
			}
		}

		return $response;
	}
}
