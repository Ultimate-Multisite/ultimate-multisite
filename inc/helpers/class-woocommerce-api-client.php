<?php
/**
 * WooCommerce API Client for fetching addon products.
 *
 * @package WP_Ultimo
 * @subpackage Helpers
 * @since 2.0.0
 */

namespace WP_Ultimo\Helpers;

use WP_Error;
use WP_Ultimo\Addon_Repository;

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * WooCommerce API Client for fetching addon products.
 *
 * @since 2.0.0
 */
class WooCommerce_API_Client extends Base_API_Client {

	/**
	 * Returns the WP_Error code for a failed request.
	 *
	 * @since n.e.x.t
	 * @return string
	 */
	protected function get_request_error_code() {

		return 'woocommerce_api_error';
	}

	/**
	 * Returns the translated message format for a failed request.
	 *
	 * @since n.e.x.t
	 * @return string
	 */
	protected function get_request_error_message_format() {

		/* translators: %1$s: HTTP response code, %2$s: response body */
		return __('WooCommerce API request failed with status %1$s: %2$s', 'ultimate-multisite');
	}

	/**
	 * Gets downloadable products (addons) with specific metadata.
	 *
	 * @since 2.0.0
	 * @return array|WP_Error Array of addon products or WP_Error on failure.
	 */
	public function get_addons() {
		$params = [
			'per_page'     => 100,
			'status'       => 'publish',
			'downloadable' => true,
			'type'         => 'subscription',
			'tag'          => 'addon',
			'beta'         => wu_get_setting('enable_beta_updates', false) ? '1' : '0',
		];

		return $this->execute_request('products', $params);
	}
}
