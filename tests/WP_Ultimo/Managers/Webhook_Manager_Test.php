<?php
/**
 * Unit tests for Webhook_Manager.
 *
 * @package WP_Ultimo\Tests\Managers
 */

namespace WP_Ultimo\Tests\Managers;

use WP_Ultimo\Managers\Webhook_Manager;

class Webhook_Manager_Test extends \WP_UnitTestCase {

	use Manager_Test_Trait;

	protected function get_manager_class(): string {
		return Webhook_Manager::class;
	}

	protected function get_expected_slug(): ?string {
		return 'webhook';
	}

	protected function get_expected_model_class(): ?string {
		return \WP_Ultimo\Models\Webhook::class;
	}

	public function test_send_webhooks_only_sends_active_webhooks(): void {

		$event = 'active_webhook_test';

		$active_webhook = wu_create_webhook([
			'name'            => 'Active Webhook',
			'webhook_url'     => 'https://example.com/active-webhook',
			'event'           => $event,
			'active'          => true,
			'skip_validation' => true,
		]);

		$inactive_webhook = wu_create_webhook([
			'name'            => 'Inactive Webhook',
			'webhook_url'     => 'https://example.com/inactive-webhook',
			'event'           => $event,
			'active'          => false,
			'skip_validation' => true,
		]);

		$this->assertNotWPError($active_webhook);
		$this->assertNotWPError($inactive_webhook);

		$requested_urls = [];
		$http_filter    = static function ($preempt, $args, $url) use (&$requested_urls) {
			$requested_urls[] = $url;

			return [
				'headers'  => [],
				'body'     => '',
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'cookies'  => [],
			];
		};

		$manager = Webhook_Manager::get_instance();
		$hook    = 'wu_event_' . $event;

		add_filter('pre_http_request', $http_filter, 10, 3);
		add_action($hook, [$manager, 'send_webhooks']);

		try {
			do_action($hook, ['payload' => 'test']);
		} finally {
			remove_action($hook, [$manager, 'send_webhooks']);
			remove_filter('pre_http_request', $http_filter, 10);
		}

		$this->assertSame(['https://example.com/active-webhook'], $requested_urls);
	}
}
