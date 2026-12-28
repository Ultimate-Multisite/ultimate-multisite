<?php
/**
 * Base API client for the WooCommerce Store API.
 *
 * @package WP_Ultimo
 * @subpackage Helpers
 * @since n.e.x.t
 */

namespace WP_Ultimo\Helpers;

use WP_Error;

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Shares the HTTP request code between the WooCommerce Store API clients.
 *
 * @since n.e.x.t
 */
abstract class Base_API_Client {

	/**
	 * Base URL for the WooCommerce API.
	 *
	 * @since n.e.x.t
	 * @var string
	 */
	protected $base_url;

	/**
	 * Constructor.
	 *
	 * @since n.e.x.t
	 * @param string $base_url The base URL for the WooCommerce API.
	 */
	public function __construct($base_url) {

		$this->base_url = trailingslashit($base_url);
	}

	/**
	 * Returns the WP_Error code used when the API answers with a non-2xx status.
	 *
	 * @since n.e.x.t
	 * @return string
	 */
	abstract protected function get_request_error_code();

	/**
	 * Returns the translated, sprintf-style message for a failed request.
	 *
	 * Receives the HTTP status (%1$s) and the response body (%2$s).
	 *
	 * @since n.e.x.t
	 * @return string
	 */
	abstract protected function get_request_error_message_format();

	/**
	 * Executes the HTTP request.
	 *
	 * @since n.e.x.t
	 * @param string $endpoint The request URL.
	 * @param array  $params   Query parameters.
	 * @param string $method   HTTP method.
	 * @return array|WP_Error API response or WP_Error on failure.
	 */
	protected function execute_request($endpoint, $params = [], $method = 'GET') {

		$url = $this->base_url . 'wp-json/wc/store/v1/' . ltrim($endpoint, '/');

		if ('GET' === $method) {
			$url  = add_query_arg($params, $url);
			$args = [
				'method'  => 'GET',
				'timeout' => 30,
			];
		} else {
			$args = [
				'method'  => $method,
				'body'    => wp_json_encode($params),
				'headers' => [
					'Content-Type' => 'application/json',
				],
				'timeout' => 30,
			];
		}

		// Add authorization if available
		$addon_repo = \WP_Ultimo::get_instance()->get_addon_repository();

		$access_token = $addon_repo->get_access_token();

		if ($access_token) {
			$args['headers']['Authorization'] = 'Bearer ' . $access_token;
		}

		$response = wp_remote_request($url, $args);

		if (is_wp_error($response)) {
			return $response;
		}

		$response_code = wp_remote_retrieve_response_code($response);
		$response_body = wp_remote_retrieve_body($response);

		if ($response_code < 200 || $response_code >= 300) {
			return new WP_Error(
				$this->get_request_error_code(),
				sprintf(
					$this->get_request_error_message_format(),
					$response_code,
					$response_body
				)
			);
		}

		$data = json_decode($response_body, true);

		if (null === $data) {
			return new WP_Error(
				'json_decode_error',
				__('Failed to decode API response JSON', 'ultimate-multisite')
			);
		}

		return $data;
	}
}
