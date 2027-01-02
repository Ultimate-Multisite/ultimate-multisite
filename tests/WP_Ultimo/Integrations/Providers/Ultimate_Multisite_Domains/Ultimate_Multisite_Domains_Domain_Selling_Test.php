<?php

namespace WP_Ultimo\Integrations\Providers\Ultimate_Multisite_Domains;

use WP_Error;
use WP_Ultimo\Domain_Registration\Domain_Registration_Client;
use WP_UnitTestCase;

class Ultimate_Multisite_Domains_Domain_Selling_Test extends WP_UnitTestCase {

	/**
	 * Client that records requests and answers with queued responses.
	 *
	 * @var Domain_Registration_Client
	 */
	private $client;

	/**
	 * @var Ultimate_Multisite_Domains_Integration
	 */
	private $integration;

	/**
	 * @var Ultimate_Multisite_Domains_Domain_Selling
	 */
	private $module;

	public function setUp(): void {

		parent::setUp();

		delete_site_transient(Ultimate_Multisite_Domains_Domain_Selling::PRICE_LIST_TRANSIENT);

		$this->client = new class() extends Domain_Registration_Client {

			public $token = 'account-token';

			public $calls = [];

			public $responses = [];

			protected function get_access_token() {

				return $this->token;
			}

			public function request($method, $path, array $params = [], $idempotency_key = '') {

				$this->calls[] = compact('method', 'path', 'params', 'idempotency_key');

				return array_shift($this->responses);
			}
		};

		$this->integration = new Ultimate_Multisite_Domains_Integration();
		$this->integration->set_client($this->client);

		$this->module = new Ultimate_Multisite_Domains_Domain_Selling();
		$this->module->set_integration($this->integration);
	}

	public function tearDown(): void {

		remove_all_filters('wu_domain_registration_service_enabled');
		delete_site_transient(Ultimate_Multisite_Domains_Domain_Selling::PRICE_LIST_TRANSIENT);

		parent::tearDown();
	}

	public function test_service_is_off_until_enabled(): void {

		$this->assertFalse(Ultimate_Multisite_Domains_Integration::is_available());

		add_filter('wu_domain_registration_service_enabled', '__return_true');

		$this->assertTrue(Ultimate_Multisite_Domains_Integration::is_available());
	}

	public function test_integration_is_set_up_when_the_account_is_connected(): void {

		$this->assertTrue($this->integration->is_setup());

		$this->client->token = '';

		$this->assertFalse($this->integration->is_setup());
	}

	public function test_module_is_a_domain_registration_provider(): void {

		$this->assertSame('domain-selling', $this->module->get_capability_id());
		$this->assertTrue($this->module->supports('domain-registration'));
	}

	public function test_base_price_adds_renewal_years_and_caches_the_price_list(): void {

		$this->client->responses[] = [
			'tlds' => [
				[
					'tld'                => '.com',
					'registration_price' => 11.44,
					'renewal_price'      => 12.44,
					'currency'           => 'usd',
				],
			],
		];

		$this->assertEqualsWithDelta(36.32, $this->module->get_base_price('com', 3), 0.001);
		$this->assertSame(0.0, $this->module->get_base_price('dev'));
		$this->assertSame(['com'], $this->module->get_supported_tlds());
		$this->assertCount(1, $this->client->calls);
	}

	public function test_register_domain_sends_one_idempotent_purchase(): void {

		$response = [
			'status'       => 'active',
			'expires_at'   => '2028-01-02T00:00:00Z',
			'operation_id' => 'op_1',
			'charged'      => [
				'amount'   => 11.44,
				'currency' => 'usd',
				'order_id' => 55,
			],
		];

		$this->client->responses = [$response, $response];

		$registrant = [
			'FirstName'    => 'Ada',
			'last_name'    => 'Lovelace',
			'EmailAddress' => 'ada@example.com',
			'max_price'    => '12.00',
			'auto_renew'   => false,
		];

		$result = $this->module->register_domain('https://Example.com/', $registrant, 1);
		$this->module->register_domain('example.com', $registrant, 1);

		$first  = $this->client->calls[0];
		$second = $this->client->calls[1];

		$this->assertSame('POST', $first['method']);
		$this->assertSame('registrations', $first['path']);
		$this->assertSame('example.com', $first['params']['domain']);
		$this->assertSame('Ada', $first['params']['registrant']['first_name']);
		$this->assertSame('ada@example.com', $first['params']['registrant']['email']);
		$this->assertSame(12.0, $first['params']['max_price']);
		$this->assertFalse($first['params']['auto_renew']);
		$this->assertNotSame('', $first['idempotency_key']);
		$this->assertSame($first['idempotency_key'], $second['idempotency_key']);

		$this->assertTrue($result['success']);
		$this->assertSame('active', $result['status']);
		$this->assertSame('55', $result['order_id']);
		$this->assertSame(11.44, $result['charged_amount']);
		$this->assertSame('USD', $result['currency']);
		$this->assertSame($result['expiry_date'], $result['data']['expiry_date']);
	}

	public function test_service_error_keeps_its_code(): void {

		$this->client->responses[] = new WP_Error('insufficient_balance', 'Add funds to register this domain.');

		$result = $this->module->register_domain('example.com', [], 1);

		$this->assertFalse($result['success']);
		$this->assertSame('insufficient_balance', $result['error_code']);
		$this->assertSame('Add funds to register this domain.', $result['message']);
	}

	public function test_nameservers_cannot_be_changed(): void {

		$result = $this->module->update_nameservers('example.com', ['ns1.example.net']);

		$this->assertFalse($result['success']);
		$this->assertSame([], $this->client->calls);
	}
}
