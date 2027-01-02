<?php
/**
 * Client for the Ultimate Multisite domain registration service.
 *
 * @package WP_Ultimo
 * @subpackage Domain_Registration
 * @since n.e.x.t
 */

namespace WP_Ultimo\Domain_Registration;

use WP_Error;

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Calls the domain registration service on ultimatemultisite.com.
 *
 * Requests are authenticated with the account token the site obtains when the
 * network admin connects it to ultimatemultisite.com. Registrations and
 * renewals are billable, so those requests always carry an idempotency key.
 *
 * @since n.e.x.t
 */
class Domain_Registration_Client {

	/**
	 * REST namespace of the service.
	 *
	 * @since n.e.x.t
	 * @var string
	 */
	const API_NAMESPACE = 'um-domains/v1';

	/**
	 * Base URL of the site that hosts the service, with a trailing slash.
	 *
	 * @since n.e.x.t
	 * @var string
	 */
	protected $base_url;

	/**
	 * Constructor.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $base_url Base URL of the service site. Defaults to the update server.
	 */
	public function __construct($base_url = '') {

		if ('' === $base_url) {
			$base_url = defined('MULTISITE_ULTIMATE_UPDATE_URL') ? MULTISITE_ULTIMATE_UPDATE_URL : 'https://ultimatemultisite.com/';
		}

		/**
		 * Filters the base URL of the domain registration service.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $base_url Base URL of the site that hosts the service.
		 */
		$this->base_url = trailingslashit((string) apply_filters('wu_domain_registration_service_url', $base_url));
	}

	/**
	 * Returns the account token, or an empty string when the site is not connected.
	 *
	 * @since n.e.x.t
	 * @return string
	 */
	protected function get_access_token() {

		return (string) \WP_Ultimo::get_instance()->get_addon_repository()->get_access_token();
	}

	/**
	 * Whether the site is connected to an ultimatemultisite.com account.
	 *
	 * @since n.e.x.t
	 * @return bool
	 */
	public function is_connected() {

		return '' !== $this->get_access_token();
	}

	/**
	 * Returns the account state: billing readiness, balance, terms and limits.
	 *
	 * @since n.e.x.t
	 * @return array|WP_Error
	 */
	public function get_account() {

		return $this->request('GET', 'account');
	}

	/**
	 * Returns the extensions the service sells and the price of each.
	 *
	 * @since n.e.x.t
	 * @return array|WP_Error
	 */
	public function get_tlds() {

		return $this->request('GET', 'tlds');
	}

	/**
	 * Searches for domain suggestions.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $query Domain label or phrase.
	 * @param array  $tlds  Extensions to limit the search to.
	 * @return array|WP_Error
	 */
	public function search_domains($query, array $tlds = []) {

		return $this->request(
			'POST',
			'domains/search',
			[
				'query' => $query,
				'tlds'  => array_values($tlds),
			]
		);
	}

	/**
	 * Checks live availability and price of specific domains.
	 *
	 * @since n.e.x.t
	 *
	 * @param array $domains Full domain names.
	 * @return array|WP_Error
	 */
	public function check_domains(array $domains) {

		return $this->request('POST', 'domains/check', ['domains' => array_values($domains)]);
	}

	/**
	 * Registers a domain. Billable.
	 *
	 * @since n.e.x.t
	 *
	 * @param array  $payload         Registration data: domain, years, auto_renew, registrant, site_url, max_price.
	 * @param string $idempotency_key Key that identifies this purchase across retries.
	 * @return array|WP_Error
	 */
	public function register_domain(array $payload, $idempotency_key) {

		return $this->request('POST', 'registrations', $payload, $idempotency_key);
	}

	/**
	 * Returns the state of a registration.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain Full domain name.
	 * @return array|WP_Error
	 */
	public function get_registration($domain) {

		return $this->request('GET', 'registrations/' . rawurlencode($domain));
	}

	/**
	 * Updates registration settings: auto_renew, locked, privacy.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain  Full domain name.
	 * @param array  $changes Settings to change.
	 * @return array|WP_Error
	 */
	public function update_registration($domain, array $changes) {

		return $this->request('PATCH', 'registrations/' . rawurlencode($domain), $changes);
	}

	/**
	 * Pays for the next term of a registration. Billable.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain          Full domain name.
	 * @param int    $years           Number of years.
	 * @param string $idempotency_key Key that identifies this purchase across retries.
	 * @return array|WP_Error
	 */
	public function renew_registration($domain, $years, $idempotency_key) {

		return $this->request('POST', 'registrations/' . rawurlencode($domain) . '/renew', ['years' => (int) $years], $idempotency_key);
	}

	/**
	 * Returns the DNS records of a registered domain.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain Full domain name.
	 * @return array|WP_Error
	 */
	public function get_dns_records($domain) {

		return $this->request('GET', 'registrations/' . rawurlencode($domain) . '/dns-records');
	}

	/**
	 * Creates, updates or deletes a DNS record.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $method    HTTP method: POST to create, PATCH to update, DELETE to delete.
	 * @param string $domain    Full domain name.
	 * @param string $record_id Record ID. Empty when creating.
	 * @param array  $record    Record data.
	 * @return array|WP_Error
	 */
	public function write_dns_record($method, $domain, $record_id = '', array $record = []) {

		$path = 'registrations/' . rawurlencode($domain) . '/dns-records';

		if ('' !== $record_id) {
			$path .= '/' . rawurlencode($record_id);
		}

		return $this->request($method, $path, $record);
	}

	/**
	 * Sends a request to the service.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $method          HTTP method.
	 * @param string $path            Path below the service namespace.
	 * @param array  $params          Query arguments for GET, JSON body otherwise.
	 * @param string $idempotency_key Optional idempotency key.
	 * @return array|WP_Error Decoded response, or WP_Error with the service's error code.
	 */
	public function request($method, $path, array $params = [], $idempotency_key = '') {

		$access_token = $this->get_access_token();

		if ('' === $access_token) {
			return new WP_Error('wu_domains_not_connected', __('Connect this network to your UltimateMultisite.com account to register domains.', 'ultimate-multisite'));
		}

		$method = strtoupper($method);
		$url    = $this->base_url . 'wp-json/' . self::API_NAMESPACE . '/' . ltrim($path, '/');

		$args = [
			'method'  => $method,
			'timeout' => 45,
			'headers' => [
				'Authorization' => 'Bearer ' . $access_token,
				'Accept'        => 'application/json',
				'X-UM-Site'     => network_home_url(),
			],
		];

		if ('GET' === $method) {
			if ($params) {
				$url = add_query_arg($params, $url);
			}
		} else {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode($params ?: new \stdClass());
		}

		if ('' !== $idempotency_key) {
			$args['headers']['Idempotency-Key'] = $idempotency_key;
		}

		$response = wp_remote_request($url, $args);

		if (is_wp_error($response)) {
			return $response;
		}

		$status = (int) wp_remote_retrieve_response_code($response);
		$data   = json_decode(wp_remote_retrieve_body($response), true);

		if ($status >= 200 && $status < 300) {
			if ( ! is_array($data)) {
				return new WP_Error('wu_domains_invalid_response', __('The domain registration service returned a response that could not be read.', 'ultimate-multisite'), ['status' => $status]);
			}

			return $data;
		}

		$code    = is_array($data) && ! empty($data['code']) ? (string) $data['code'] : 'wu_domains_request_failed';
		$message = is_array($data) && ! empty($data['message'])
			? (string) $data['message']
			/* translators: %d: HTTP status code. */
			: sprintf(__('The domain registration service answered with HTTP status %d.', 'ultimate-multisite'), $status);

		return new WP_Error(
			$code,
			$message,
			[
				'status' => $status,
				'data'   => is_array($data) && isset($data['data']) ? $data['data'] : null,
			]
		);
	}
}
