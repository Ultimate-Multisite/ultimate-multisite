<?php
/**
 * Template Library API Client.
 *
 * Fetches template products from the WooCommerce Store API.
 *
 * @package WP_Ultimo\Template_Library
 * @since 2.5.0
 */

namespace WP_Ultimo\Template_Library;

use WP_Error;

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Template Library API Client for fetching template products.
 *
 * @since 2.5.0
 */
class API_Client extends \WP_Ultimo\Helpers\Base_API_Client {

	/**
	 * Returns the WP_Error code for a failed request.
	 *
	 * @since n.e.x.t
	 * @return string
	 */
	protected function get_request_error_code() {

		return 'template_api_error';
	}

	/**
	 * Returns the translated message format for a failed request.
	 *
	 * @since n.e.x.t
	 * @return string
	 */
	protected function get_request_error_message_format() {

		/* translators: %1$s: HTTP response code, %2$s: response body */
		return __('Template API request failed with status %1$s: %2$s', 'ultimate-multisite');
	}

	/**
	 * Gets template products with specific metadata.
	 *
	 * @since 2.5.0
	 * @return array|WP_Error Array of template products or WP_Error on failure.
	 */
	public function get_templates() {

		$params = [
			'per_page'     => 100,
			'status'       => 'publish',
			'downloadable' => true,
			'tag'          => 'template',
		];

		$result = $this->execute_request('products', $params);

		if (is_wp_error($result)) {
			return $result;
		}

		// Parse and enhance template data
		return array_map([$this, 'parse_template_data'], $result);
	}

	/**
	 * Parses and enhances template data from the API response.
	 *
	 * @since 2.5.0
	 * @param array $template Raw template data from API.
	 * @return array Enhanced template data.
	 */
	private function parse_template_data(array $template): array {

		$extensions = $template['extensions']['wp-update-server-plugin'] ?? [];

		return [
			'id'                => $template['id'] ?? 0,
			'slug'              => $template['slug'] ?? '',
			'name'              => $template['name'] ?? '',
			'description'       => $template['description'] ?? '',
			// short_description and price_html are rendered with Vue v-html in the
			// Template Library grid; the data is fetched over HTTP from the remote
			// marketplace, so sanitize the HTML to allowed post markup to neutralize
			// any injected script while preserving legitimate formatting.
			'short_description' => wp_kses_post($template['short_description'] ?? ''),
			'price_html'        => wp_kses_post($template['price_html'] ?? ''),
			'permalink'         => $template['permalink'] ?? '',
			'is_free'           => empty($template['prices']['price'] ?? 0),
			'prices'            => $template['prices'] ?? [],
			'images'            => $template['images'] ?? [],
			'categories'        => $template['categories'] ?? [],

			// Template-specific metadata from extensions
			'icon'              => $extensions['icon'] ?? '',
			'download_url'      => $extensions['download_url'] ?? '',
			'author'            => $extensions['author']['display_name'] ?? 'Ultimate Multisite Team',
			'demo_url'          => $extensions['demo_url'] ?? '',
			'industry_type'     => $extensions['industry_type'] ?? '',
			'page_count'        => (int) ($extensions['page_count'] ?? 0),
			'included_plugins'  => $extensions['included_plugins'] ?? [],
			'included_themes'   => $extensions['included_themes'] ?? [],
			'template_version'  => $extensions['template_version'] ?? '1.0.0',
			'compatibility'     => [
				'wp_version' => $extensions['compatibility']['wp_version'] ?? '',
				'wu_version' => $extensions['compatibility']['wu_version'] ?? '',
			],

			// Internal tracking
			'installed'         => false,
		];
	}

	/**
	 * Gets a single template by slug.
	 *
	 * @since 2.5.0
	 * @param string $slug The template slug.
	 * @return array|WP_Error Template data or WP_Error on failure.
	 */
	public function get_template(string $slug) {

		$templates = $this->get_templates();

		if (is_wp_error($templates)) {
			return $templates;
		}

		foreach ($templates as $template) {
			if ($template['slug'] === $slug) {
				return $template;
			}
		}

		return new WP_Error(
			'template_not_found',
			sprintf(
				/* translators: %s: template slug */
				__('Template "%s" not found.', 'ultimate-multisite'),
				$slug
			)
		);
	}
}
