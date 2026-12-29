<?php

namespace WP_Ultimo\Integrations\Providers\Cloudflare;

use WP_UnitTestCase;

class Cloudflare_Domain_Mapping_Test extends WP_UnitTestCase {

	private Cloudflare_Domain_Mapping $module;
	private Cloudflare_Integration $integration;

	public function setUp(): void {

		parent::setUp();

		$this->integration = $this->getMockBuilder(Cloudflare_Integration::class)
			->onlyMethods(['cloudflare_api_call', 'get_credential'])
			->getMock();

		$this->module = new Cloudflare_Domain_Mapping();
		$this->module->set_integration($this->integration);
	}

	public function test_get_capability_id(): void {

		$this->assertSame('domain-mapping', $this->module->get_capability_id());
	}

	public function test_get_title(): void {

		$this->assertNotEmpty($this->module->get_title());
	}

	public function test_get_explainer_lines_has_will_and_will_not_keys(): void {

		$this->integration->method('get_credential')
			->willReturn('');

		$lines = $this->module->get_explainer_lines();

		$this->assertArrayHasKey('will', $lines);
		$this->assertArrayHasKey('will_not', $lines);
	}

	public function test_get_explainer_lines_omits_subdirectory_when_saas_zone_id_set(): void {

		$this->with_saas_zone();

		$lines = $this->module->get_explainer_lines();

		$this->assertArrayHasKey('custom_hostnames', $lines['will']);
		$this->assertArrayNotHasKey('subdirectory', $lines['will']);
	}

	public function test_register_hooks_adds_actions(): void {

		$this->module->register_hooks();

		$this->assertIsInt(has_action('wu_add_domain', [$this->module, 'on_add_domain']));
		$this->assertIsInt(has_action('wu_remove_domain', [$this->module, 'on_remove_domain']));
		$this->assertIsInt(has_action('wu_add_subdomain', [$this->module, 'on_add_subdomain']));
		$this->assertIsInt(has_action('wu_remove_subdomain', [$this->module, 'on_remove_subdomain']));
	}

	public function test_register_hooks_adds_dns_filter(): void {

		$this->module->register_hooks();

		$this->assertIsInt(has_filter('wu_domain_dns_get_record', [$this->module, 'add_cloudflare_dns_entries']));
	}

	public function test_on_add_domain_skips_when_no_saas_zone_id(): void {

		$this->integration->method('get_credential')
			->willReturn('');

		$this->integration->expects($this->never())
			->method('cloudflare_api_call');

		$this->module->on_add_domain('example.com', 1);
	}

	private function with_saas_zone(): void {

		$this->integration->method('get_credential')
			->willReturnCallback(function (string $key) {
				return 'WU_CLOUDFLARE_SAAS_ZONE_ID' === $key ? 'zone123' : '';
			});
	}

	public function test_on_add_domain_also_posts_www_hostname_by_default(): void {

		$this->with_saas_zone();
		wu_save_setting('auto_create_www_subdomain', 'always');

		$hostnames = [];

		$this->integration->expects($this->exactly(2))
			->method('cloudflare_api_call')
			->willReturnCallback(function ($endpoint, $method, $data) use (&$hostnames) {
				$hostnames[] = $data['hostname'];

				return (object) ['result' => (object) ['id' => 'ch']];
			});

		$this->module->on_add_domain('example.com', 1);

		$this->assertSame(['example.com', 'www.example.com'], $hostnames);
	}

	public function test_on_add_domain_skips_www_when_saved_domain_is_www(): void {

		$this->with_saas_zone();
		wu_save_setting('auto_create_www_subdomain', 'always');

		$this->integration->expects($this->once())
			->method('cloudflare_api_call')
			->willReturn((object) ['result' => (object) ['id' => 'ch']]);

		$this->module->on_add_domain('www.example.com', 1);
	}

	public function test_on_remove_domain_deletes_both_hostnames(): void {

		$this->with_saas_zone();

		$calls = [];

		$this->integration->expects($this->exactly(4))
			->method('cloudflare_api_call')
			->willReturnCallback(function ($endpoint, $method, $data = []) use (&$calls) {
				$calls[] = $method . ' ' . ($data['hostname'] ?? $endpoint);

				return (object) ['result' => [(object) ['id' => 'ch']]];
			});

		$this->module->on_remove_domain('example.com', 1);

		$this->assertSame('GET example.com', $calls[0]);
		$this->assertSame('GET www.example.com', $calls[2]);
	}

	public function test_on_remove_domain_preserves_separately_mapped_www_hostname(): void {

		$this->with_saas_zone();

		$www_domain = wu_create_domain(
			[
				'blog_id' => 1,
				'domain'  => 'www.example.com',
				'active'  => true,
			]
		);

		$this->assertNotWPError($www_domain);

		$this->integration->expects($this->exactly(2))
			->method('cloudflare_api_call')
			->withConsecutive(
				[$this->stringContains('custom_hostnames'), 'GET', ['hostname' => 'example.com']],
				[$this->stringContains('custom_hostnames/ch'), 'DELETE']
			)
			->willReturnOnConsecutiveCalls(
				(object) ['result' => [(object) ['id' => 'ch']]],
				(object) ['result' => (object) ['id' => 'ch']]
			);

		$this->module->on_remove_domain('example.com', 1);
	}

	public function test_on_add_domain_calls_api_when_saas_zone_id_set(): void {

		$this->with_saas_zone();
		wu_save_setting('auto_create_www_subdomain', 'never');

		$this->integration->expects($this->once())
			->method('cloudflare_api_call')
			->with(
				$this->stringContains('custom_hostnames'),
				'POST',
				$this->callback(function ($data) {
					return $data['hostname'] === 'custom.example.com';
				})
			)
			->willReturn((object) ['result' => (object) ['id' => 'ch_123']]);

		$this->module->on_add_domain('custom.example.com', 1);
	}

	public function test_on_add_domain_handles_api_error(): void {

		$this->integration->method('get_credential')
			->willReturnCallback(function (string $key) {
				if ('WU_CLOUDFLARE_SAAS_ZONE_ID' === $key) {
					return 'zone123';
				}

				return '';
			});

		$this->integration->method('cloudflare_api_call')
			->willReturn(new \WP_Error('cloudflare-error', 'API failed'));

		// Should not throw — just logs the error.
		$this->module->on_add_domain('fail.example.com', 1);

		$this->assertTrue(true);
	}

	public function test_on_remove_domain_skips_when_no_saas_zone_id(): void {

		$this->integration->method('get_credential')
			->willReturn('');

		$this->integration->expects($this->never())
			->method('cloudflare_api_call');

		$this->module->on_remove_domain('example.com', 1);
	}

	public function test_on_remove_domain_handles_empty_result(): void {

		$this->integration->method('get_credential')
			->willReturnCallback(function (string $key) {
				if ('WU_CLOUDFLARE_SAAS_ZONE_ID' === $key) {
					return 'zone123';
				}

				return '';
			});

		$this->integration->method('cloudflare_api_call')
			->willReturn((object) ['result' => []]);

		$this->module->on_remove_domain('missing.example.com', 1);

		$this->assertTrue(true);
	}

	public function test_on_add_subdomain_skips_when_no_zone_id(): void {

		$this->integration->method('get_credential')
			->with('WU_CLOUDFLARE_ZONE_ID')
			->willReturn('');

		$this->integration->expects($this->never())
			->method('cloudflare_api_call');

		$this->module->on_add_subdomain('sub.example.com', 1);
	}

	public function test_on_remove_subdomain_skips_when_no_zone_id(): void {

		$this->integration->method('get_credential')
			->with('WU_CLOUDFLARE_ZONE_ID')
			->willReturn('');

		$this->integration->expects($this->never())
			->method('cloudflare_api_call');

		$this->module->on_remove_subdomain('sub.example.com', 1);
	}

	/**
	 * Runs $callback with the network domain set to $domain, then restores it.
	 */
	private function with_network_domain(string $domain, callable $callback): void {

		global $current_site;

		$original             = $current_site->domain;
		$current_site->domain = $domain;

		try {
			$callback();
		} finally {
			$current_site->domain = $original;
		}
	}

	public function test_on_add_subdomain_creates_record_on_www_network(): void {

		$this->integration->method('get_credential')
			->willReturnCallback(function (string $key) {
				return 'WU_CLOUDFLARE_ZONE_ID' === $key ? 'zone123' : '';
			});
		wu_save_setting('auto_create_www_subdomain', 'never');

		$names = [];

		$this->integration->expects($this->once())
			->method('cloudflare_api_call')
			->willReturnCallback(function ($endpoint, $method, $data) use (&$names) {
				$names[] = $data['name'];

				return (object) ['result' => (object) ['id' => 'rec']];
			});

		$this->with_network_domain('www.example.com', function () {
			$this->module->on_add_subdomain('sub.example.com', 1);
		});

		$this->assertSame(['sub'], $names);
	}

	public function test_on_remove_subdomain_deletes_record_on_www_network(): void {

		$this->integration->method('get_credential')
			->willReturnCallback(function (string $key) {
				return 'WU_CLOUDFLARE_ZONE_ID' === $key ? 'zone123' : '';
			});

		$calls = [];

		$this->integration->method('cloudflare_api_call')
			->willReturnCallback(function ($endpoint, $method, $data = []) use (&$calls) {
				$calls[] = $method . ' ' . ($data['name'] ?? $endpoint);

				if ('GET' === $method) {
					return (object) ['result' => 'sub.example.com' === $data['name'] ? [(object) ['id' => 'rec']] : []];
				}

				return (object) ['result' => (object) ['id' => 'rec']];
			});

		$this->with_network_domain('www.example.com', function () {
			$this->module->on_remove_subdomain('sub.example.com', 1);
		});

		$this->assertSame(['GET sub.example.com', 'DELETE client/v4/zones/zone123/dns_records/rec', 'GET www.sub.example.com'], $calls);
	}

	public function test_add_cloudflare_dns_entries_returns_unchanged_when_no_zone_id(): void {

		$this->integration->method('get_credential')
			->willReturn('');

		$this->integration->method('cloudflare_api_call')
			->willReturn(new \WP_Error('fail', 'error'));

		$existing = [
			[
				'type' => 'A',
				'data' => '1.2.3.4',
			],
		];

		$result = $this->module->add_cloudflare_dns_entries($existing, 'example.com');

		$this->assertSame($existing, $result);
	}

	public function test_add_cloudflare_dns_entries_returns_unchanged_on_api_error(): void {

		$this->integration->method('get_credential')
			->willReturnCallback(function (string $key) {
				if ('WU_CLOUDFLARE_ZONE_ID' === $key) {
					return '12345';
				}

				return '';
			});

		$this->integration->method('cloudflare_api_call')
			->willReturn(new \WP_Error('fail', 'error'));

		$existing = [
			[
				'type' => 'A',
				'data' => '1.2.3.4',
			],
		];

		$result = $this->module->add_cloudflare_dns_entries($existing, 'example.com');

		$this->assertSame($existing, $result);
	}

	public function test_test_connection_delegates_to_integration(): void {

		$this->integration->expects($this->once())
			->method('cloudflare_api_call')
			->with('client/v4/user/tokens/verify')
			->willReturn((object) ['result' => (object) ['status' => 'active']]);

		$result = $this->module->test_connection();

		$this->assertTrue($result);
	}

	public function test_test_connection_returns_wp_error_on_failure(): void {

		$error = new \WP_Error('cloudflare-error', 'Auth failed');

		$this->integration->expects($this->once())
			->method('cloudflare_api_call')
			->willReturn($error);

		$result = $this->module->test_connection();

		$this->assertInstanceOf(\WP_Error::class, $result);
	}

	/*
	 * Full-zone onboarding. The Cloudflare API is replaced by a small in-memory
	 * fake, so no test creates anything in a real account.
	 */

	/** @var array<string, object> Zones by ID. */
	private array $zones = [];

	/** @var array<string, array<string, object>> DNS records by zone ID, then record ID. */
	private array $records = [];

	/** @var string[] Every API call as "METHOD endpoint". */
	private array $calls = [];

	/** @var array[] Records Cloudflare "imports" into every zone created by the fake. */
	private array $imported = [];

	private int $next_id = 1;

	private function use_fake_api(bool $with_account = true): void {

		$this->integration->method('get_credential')
			->willReturnCallback(fn(string $key) => $this->creds[$key] ?? ($with_account && 'WU_CLOUDFLARE_ACCOUNT_ID' === $key ? 'acct1' : ''));

		$this->integration->method('cloudflare_api_call')
			->willReturnCallback([$this, 'fake_api']);

		add_filter('wu_cloudflare_web_record_target', fn() => $this->target);

		// Other tests in this class set it to "never"; the setting is cached between tests.
		wu_save_setting('auto_create_www_subdomain', 'always');
	}

	private function seed_zone(string $name, string $id, string $status = 'active'): void {

		$this->zones[ $id ]   = (object) [
			'id'           => $id,
			'name'         => $name,
			'status'       => $status,
			'name_servers' => ['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com'],
			'account'      => (object) ['id' => 'acct1'],
		];
		$this->records[ $id ] = [];
	}

	private function seed_record(string $zone_id, array $record): object {

		$id = 'rec' . $this->next_id++;

		$this->records[ $zone_id ][ $id ] = (object) array_merge([
			'id'      => $id,
			'proxied' => false,
			'comment' => '',
		], $record);

		return $this->records[ $zone_id ][ $id ];
	}

	private function records_named(string $zone_id, string $name, ?string $type = null): array {

		return array_values(
			array_filter(
				$this->records[ $zone_id ] ?? [],
				fn($record) => $record->name === $name && (null === $type || $record->type === $type)
			)
		);
	}

	private function calls_matching(string $prefix): array {

		return array_values(array_filter($this->calls, fn($call) => str_starts_with($call, $prefix)));
	}

	/**
	 * Minimal stand-in for the Cloudflare zones and DNS records API.
	 *
	 * @param string $endpoint API path.
	 * @param string $method   HTTP verb.
	 * @param array  $data     Query (GET) or body.
	 * @return object|\WP_Error
	 */
	public function fake_api(string $endpoint = '', string $method = 'GET', array $data = []) {

		$path          = trim($endpoint, '/');
		$this->calls[] = $method . ' ' . $path;
		if ($this->fail && preg_match($this->fail, $method . ' ' . $path . ' ' . wp_json_encode($data))) {
			return new \WP_Error('cloudflare-error', 'simulated outage');
		}

		if ('client/v4/zones' === $path) {
			if ('GET' === $method) {
				$found = array_filter(
					$this->zones,
					fn($zone) => (! isset($data['name']) || $zone->name === $data['name'])
						&& (! isset($data['status']) || $zone->status === $data['status'])
						&& (! isset($data['account.id']) || $zone->account->id === $data['account.id'])
				);

				return (object) ['result' => array_values($found)];
			}

			foreach ($this->zones as $zone) {
				if ($zone->name === $data['name']) {
					return new \WP_Error('cloudflare-error', 'Bad Request: {"errors":[{"code":1061,"message":"already exists"}]}');
				}
			}

			$id = 'zone' . $this->next_id++;

			$this->seed_zone($data['name'], $id, 'pending');

			foreach ($this->imported as $record) {
				$this->seed_record($id, $record);
			}

			return (object) ['result' => $this->zones[ $id ]];
		}

		if (preg_match('#^client/v4/zones/([^/]+)$#', $path, $matches)) {
			return isset($this->zones[ $matches[1] ])
				? (object) ['result' => $this->zones[ $matches[1] ]]
				: new \WP_Error('cloudflare-error', 'Not Found');
		}

		if (preg_match('#^client/v4/zones/([^/]+)/dns_records(?:/([^/]+))?$#', $path, $matches)) {
			$zone_id   = $matches[1];
			$record_id = $matches[2] ?? null;

			switch ($method) {
				case 'GET':
					$found = array_filter(
						$this->records[ $zone_id ] ?? [],
						fn($record) => (! isset($data['name']) || $record->name === $data['name'])
							&& (! isset($data['type']) || $record->type === $data['type'])
							&& ('true' !== ($data['proxied'] ?? '') || $record->proxied)
					);

					return (object) [
						'result'      => array_values($found),
						'result_info' => (object) ['total_pages' => 1],
					];

				case 'POST':
					return (object) ['result' => $this->seed_record($zone_id, $data)];

				case 'PUT':
					$this->records[ $zone_id ][ $record_id ] = (object) array_merge(['id' => $record_id], $data);

					return (object) ['result' => $this->records[ $zone_id ][ $record_id ]];

				case 'PATCH':
					foreach ($data as $key => $value) {
						$this->records[ $zone_id ][ $record_id ]->$key = $value;
					}

					return (object) ['result' => $this->records[ $zone_id ][ $record_id ]];

				case 'DELETE':
					unset($this->records[ $zone_id ][ $record_id ]);

					return (object) ['result' => (object) ['id' => $record_id]];
			}
		}

		return new \WP_Error('unhandled', $endpoint);
	}

	private function seed_imported_records(): void {

		$this->imported = [
			[
				'type'    => 'A',
				'name'    => 'example.com',
				'content' => '1.2.3.4',
				'proxied' => true,
			],
			[
				'type'    => 'A',
				'name'    => 'www.example.com',
				'content' => '1.2.3.4',
				'proxied' => true,
			],
			[
				'type'    => 'A',
				'name'    => 'mail.example.com',
				'content' => '5.6.7.8',
				'proxied' => true,
			],
			[
				'type'    => 'CNAME',
				'name'    => 'autodiscover.example.com',
				'content' => 'mail.example.com',
				'proxied' => true,
			],
			[
				'type'    => 'CNAME',
				'name'    => 'email.mg.example.com',
				'content' => 'mailgun.org',
				'proxied' => true,
			],
			[
				'type'     => 'MX',
				'name'     => 'example.com',
				'content'  => 'mail.example.com',
				'proxied'  => false,
				'priority' => 10,
			],
		];
	}

	public function test_register_hooks_adds_zone_onboarding_hooks(): void {

		$this->module->register_hooks();

		$this->assertIsInt(has_action('wu_publish_domain_dns_records', [$this->module, 'publish_domain_dns_records']));
		$this->assertIsInt(has_action('wu_cloudflare_check_zone', [$this->module, 'check_zone_activation']));
	}

	public function test_explainer_reports_zone_creation_only_with_account_id(): void {

		$this->use_fake_api(false);

		$this->assertArrayHasKey('send_domain', $this->module->get_explainer_lines()['will_not']);
	}

	public function test_ensure_zone_returns_error_and_sends_nothing_without_account_id(): void {

		$this->use_fake_api(false);

		$this->assertWPError($this->module->ensure_zone('example.com', 1));
		$this->assertSame([], $this->calls);
	}

	public function test_on_add_domain_sends_no_zone_request_without_account_id(): void {

		$this->use_fake_api(false);

		$this->module->on_add_domain('example.com', 1);

		$this->assertSame([], $this->calls);
	}

	public function test_ensure_zone_creates_zone_and_reports_name_servers(): void {

		$this->use_fake_api();

		$pending = [];

		add_action(
			'wu_cloudflare_zone_pending',
			function ($domain, $site_id, $name_servers) use (&$pending) {
				$pending[] = [$domain, $site_id, $name_servers];
			},
			10,
			3
		);

		$result = $this->module->ensure_zone('example.com', 7);

		$this->assertSame(
			[
				'zone_id'      => 'zone1',
				'status'       => 'pending',
				'name_servers' => ['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com'],
			],
			$result
		);
		$this->assertSame([['example.com', 7, ['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com']]], $pending);
	}

	public function test_ensure_zone_called_twice_creates_one_zone(): void {

		$this->use_fake_api();

		$pending = 0;

		add_action(
			'wu_cloudflare_zone_pending',
			function () use (&$pending) {
				++$pending;
			}
		);

		$first  = $this->module->ensure_zone('example.com', 1);
		$repeat = $this->module->ensure_zone('example.com', 1);
		$second = $this->module->ensure_zone('www.example.com', 1);

		$this->assertSame($first, $repeat);
		$this->assertSame($first['zone_id'], $second['zone_id']);
		$this->assertCount(1, array_filter($this->calls, fn($call) => 'POST client/v4/zones' === $call));
		$this->assertCount(1, $this->zones);
		$this->assertSame(2, $pending, 'The pending notification fires once per mapped domain, not per call.');
	}

	public function test_ensure_zone_uses_registrable_domain_for_zone_name(): void {

		$this->use_fake_api();

		$this->module->ensure_zone('www.shop.example.co.uk', 1);

		$this->assertSame('example.co.uk', $this->zones['zone1']->name);
	}

	public function test_ensure_zone_recovers_when_cloudflare_reports_the_zone_exists(): void {

		$this->use_fake_api();

		// The zone appears between our lookup and our create call.
		$this->seed_zone('example.com', 'zone9', 'pending');
		$this->zones['zone9']->account = (object) ['id' => 'someone-else'];

		$result = $this->module->ensure_zone('example.com', 1);

		$this->assertWPError($result);
		$this->assertSame('cloudflare-zone-unavailable', $result->get_error_code());
	}

	public function test_imported_non_web_records_become_dns_only(): void {

		$this->use_fake_api();
		$this->seed_imported_records();

		$this->module->ensure_zone('example.com', 1);

		$this->assertFalse($this->records_named('zone1', 'mail.example.com', 'A')[0]->proxied);
		$this->assertFalse($this->records_named('zone1', 'autodiscover.example.com', 'CNAME')[0]->proxied);
		$this->assertFalse($this->records_named('zone1', 'email.mg.example.com', 'CNAME')[0]->proxied);
		$this->assertTrue($this->records_named('zone1', 'example.com', 'A')[0]->proxied, 'Mapped web hostnames are left for the activation step.');
	}

	public function test_activation_fires_hook_once_and_publishes_web_records(): void {

		$this->use_fake_api();
		$this->seed_imported_records();

		$activated = [];

		add_action(
			'wu_cloudflare_zone_activated',
			function ($domain, $site_id, $zone_id) use (&$activated) {
				$activated[] = [$domain, $site_id, $zone_id];
			},
			10,
			3
		);

		$this->module->ensure_zone('example.com', 7);

		$this->check_while_pending('example.com', 7);

		$this->assertSame([], $activated, 'Nothing fires while the zone is pending.');

		$this->zones['zone1']->status = 'active';

		$this->module->check_zone_activation('example.com', 7);
		$this->module->check_zone_activation('example.com', 7);

		$this->assertSame([['example.com', 7, 'zone1']], $activated);

		foreach (['example.com', 'www.example.com'] as $hostname) {
			$records = $this->records_named('zone1', $hostname);
			$web     = array_values(array_filter($records, fn($record) => 'CNAME' === $record->type));

			$this->assertCount(1, $web, $hostname);
			$this->assertSame('network.test', $web[0]->content);
			$this->assertFalse($web[0]->proxied);
			$this->assertSame('ultimate-multisite:web', $web[0]->comment);
			$this->assertSame([], $this->records_named('zone1', $hostname, 'A'), 'The imported address record is replaced.');
		}

		$this->assertFalse($this->records_named('zone1', 'mail.example.com', 'A')[0]->proxied);
		$this->assertCount(1, $this->records_named('zone1', 'example.com', 'MX'));
	}

	private function check_while_pending(string $domain, int $site_id): void {

		$this->module->check_zone_activation($domain, $site_id);
	}

	public function test_zone_already_in_account_is_treated_as_active_and_not_recreated(): void {

		$this->use_fake_api();
		$this->seed_zone('example.com', 'zone9', 'active');

		$existing = $this->seed_record('zone9', [
			'type'    => 'A',
			'name'    => 'example.com',
			'content' => '9.9.9.9',
			'proxied' => true,
		]);

		$activated = 0;

		add_action(
			'wu_cloudflare_zone_activated',
			function () use (&$activated) {
				++$activated;
			}
		);

		$result = $this->module->ensure_zone('example.com', 1);

		$this->assertSame('active', $result['status']);
		$this->assertSame('zone9', $result['zone_id']);
		$this->assertSame([], array_values(array_filter($this->calls, fn($call) => 'POST client/v4/zones' === $call)), 'No zone is created.');
		$this->assertSame(1, $activated);
		$this->assertSame([], $this->calls_matching('DELETE'), 'A zone that already existed never loses records.');
		$this->assertSame('9.9.9.9', $this->records_named('zone9', 'example.com', 'A')[0]->content);
		$this->assertTrue($existing->proxied);
		$this->assertCount(1, $this->records_named('zone9', 'www.example.com', 'CNAME'), 'Missing web hostnames are still added.');
	}

	public function test_publish_domain_dns_records_never_proxies_mail_records_and_merges_spf(): void {

		$this->use_fake_api();
		$this->seed_zone('example.com', 'zone9', 'active');

		$this->seed_record('zone9', [
			'type'    => 'TXT',
			'name'    => 'example.com',
			'content' => 'v=spf1 include:_spf.google.com ~all',
		]);
		$this->seed_record('zone9', [
			'type'    => 'TXT',
			'name'    => 'example.com',
			'content' => 'site-verification=abc',
		]);
		$this->seed_record('zone9', [
			'type'    => 'TXT',
			'name'    => '_dmarc.example.com',
			'content' => 'v=DMARC1; p=reject',
		]);
		$this->seed_record('zone9', [
			'type'     => 'MX',
			'name'     => 'example.com',
			'content'  => 'old.mail.test',
			'priority' => 5,
		]);

		$this->module->publish_domain_dns_records(
			'example.com',
			1,
			[
				[
					'type'     => 'MX',
					'name'     => 'example.com',
					'value'    => 'mail.provider.test',
					'priority' => 10,
				],
				[
					'type'    => 'A',
					'name'    => 'mail.example.com',
					'value'   => '5.6.7.8',
					'proxied' => true,
				],
				[
					'type'    => 'CNAME',
					'name'    => 'autodiscover.example.com',
					'value'   => 'mail.provider.test',
					'proxied' => true,
				],
				[
					'type'    => 'CNAME',
					'name'    => 'k1._domainkey.example.com',
					'value'   => 'k1.provider.test',
					'proxied' => true,
				],
				[
					'type'  => 'TXT',
					'name'  => 'example.com',
					'value' => 'v=spf1 include:_spf.provider.test ~all',
				],
				[
					'type'  => 'TXT',
					'name'  => '_dmarc.example.com',
					'value' => 'v=DMARC1; p=none',
				],
			]
		);

		$mx = $this->records_named('zone9', 'example.com', 'MX');

		$this->assertCount(2, $mx, 'Existing MX records are kept.');
		$this->assertFalse($mx[1]->proxied);
		$this->assertSame(10, $mx[1]->priority);

		foreach ([['mail.example.com', 'A'], ['autodiscover.example.com', 'CNAME'], ['k1._domainkey.example.com', 'CNAME']] as [$name, $type]) {
			$record = $this->records_named('zone9', $name, $type);

			$this->assertCount(1, $record, $name);
			$this->assertFalse($record[0]->proxied, $name);
			$this->assertSame('ultimate-multisite:email', $record[0]->comment);
		}

		$txt  = $this->records_named('zone9', 'example.com', 'TXT');
		$spf  = array_values(array_filter($txt, fn($record) => str_starts_with($record->content, 'v=spf1')));
		$rest = array_values(array_filter($txt, fn($record) => ! str_starts_with($record->content, 'v=spf1')));

		$this->assertCount(1, $spf);
		$this->assertStringContainsString('include:_spf.google.com', $spf[0]->content);
		$this->assertStringContainsString('include:_spf.provider.test', $spf[0]->content);
		$this->assertCount(1, $rest, 'The customer\'s other TXT record is untouched.');

		$dmarc = $this->records_named('zone9', '_dmarc.example.com', 'TXT');

		$this->assertCount(1, $dmarc);
		$this->assertSame('v=DMARC1; p=reject', $dmarc[0]->content, 'An existing DMARC record is preserved.');
	}

	public function test_publish_domain_dns_records_waits_for_a_pending_zone(): void {

		$this->use_fake_api();

		$this->module->ensure_zone('example.com', 1);
		$this->module->publish_domain_dns_records('example.com', 1, [
			[
				'type'     => 'MX',
				'name'     => 'example.com',
				'value'    => 'mail.provider.test',
				'priority' => 10,
			],
		]);

		$this->assertSame([], $this->records_named('zone1', 'example.com', 'MX'));

		$this->zones['zone1']->status = 'active';

		$this->module->check_zone_activation('example.com', 1);

		$mx = $this->records_named('zone1', 'example.com', 'MX');

		$this->assertCount(1, $mx);
		$this->assertFalse($mx[0]->proxied);
	}

	public function test_transactional_records_still_only_accept_cname_and_txt(): void {

		$this->use_fake_api();
		$this->seed_zone('example.com', 'zone9', 'active');

		$this->module->publish_transactional_email_dns_records(
			'example.com',
			1,
			[
				[
					'type'  => 'MX',
					'name'  => 'example.com',
					'value' => 'mail.provider.test',
				],
				[
					'type'  => 'CNAME',
					'name'  => 'k1._domainkey.example.com',
					'value' => 'k1.provider.test',
				],
			]
		);

		$this->assertSame([], $this->records_named('zone9', 'example.com', 'MX'));
		$this->assertCount(1, $this->records_named('zone9', 'k1._domainkey.example.com', 'CNAME'));
	}

	public function test_removing_a_domain_never_deletes_the_zone_or_customer_records(): void {

		$this->use_fake_api();
		$this->seed_imported_records();

		$this->module->ensure_zone('example.com', 1);

		$this->zones['zone1']->status = 'active';

		$this->module->check_zone_activation('example.com', 1);

		$customer = $this->seed_record('zone1', [
			'type'    => 'TXT',
			'name'    => 'example.com',
			'content' => 'keep-me',
		]);

		$this->calls = [];

		$this->module->on_remove_domain('example.com', 1);

		$this->assertSame([], array_values(array_filter($this->calls, fn($call) => 'DELETE client/v4/zones/zone1' === $call)), 'The zone is not deleted.');
		$this->assertArrayHasKey('zone1', $this->zones);
		$this->assertSame([], $this->records_named('zone1', 'example.com', 'CNAME'));
		$this->assertSame([], $this->records_named('zone1', 'www.example.com', 'CNAME'));
		$this->assertArrayHasKey($customer->id, $this->records['zone1']);
		$this->assertCount(1, $this->records_named('zone1', 'example.com', 'MX'), 'Records the integration did not create stay.');
		$this->assertCount(1, $this->records_named('zone1', 'mail.example.com', 'A'));
	}

	public function test_activation_restarts_a_failed_domain_check_and_mirrors_zone_meta(): void {

		$this->use_fake_api();

		$domain = wu_create_domain(
			[
				'blog_id' => 1,
				'domain'  => 'example.com',
				'active'  => true,
				'stage'   => 'failed',
			]
		);

		$this->assertNotWPError($domain);

		$this->module->ensure_zone('example.com', 1);

		$model = wu_get_domain_by_domain('example.com');

		$this->assertSame('pending', $model->get_meta('cloudflare_zone_status'));
		$this->assertSame('zone1', $model->get_meta('cloudflare_zone_id'));
		$this->assertSame(['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com'], $model->get_meta('cloudflare_name_servers'));

		$this->zones['zone1']->status = 'active';

		$this->module->check_zone_activation('example.com', 1);

		$model = wu_get_domain_by_domain('example.com');

		$this->assertSame('checking-dns', $model->get_stage());
		$this->assertSame('active', $model->get_meta('cloudflare_zone_status'));
	}

	public function test_zone_notice_shows_name_servers_while_pending(): void {

		$this->use_fake_api();

		$domain = wu_create_domain(
			[
				'blog_id' => 1,
				'domain'  => 'example.com',
				'active'  => true,
			]
		);

		$this->assertNotWPError($domain);

		$this->module->ensure_zone('example.com', 1);

		ob_start();
		$this->module->render_zone_notice(wu_get_domain_by_domain('example.com'));
		$html = ob_get_clean();

		$this->assertStringContainsString('ada.ns.cloudflare.com', $html);
		$this->assertStringContainsString('bob.ns.cloudflare.com', $html);

		$this->zones['zone1']->status = 'active';

		$this->module->check_zone_activation('example.com', 1);

		ob_start();
		$this->module->render_zone_notice(wu_get_domain_by_domain('example.com'));

		$this->assertSame('', ob_get_clean(), 'No notice once the zone is active.');
	}

	/** @var array<string, string> Credentials that override the ones use_fake_api() sets. */
	private array $creds = [];

	/** @var string Where web records point. */
	private string $target = 'network.test';

	/** @var string Regex of the "METHOD endpoint json" calls the fake API rejects. */
	private string $fail = '';

	private function mx(string $value = 'mail.provider.test'): array {

		return [
			[
				'type'     => 'MX',
				'name'     => 'example.com',
				'value'    => $value,
				'priority' => 10,
			],
		];
	}

	private function activate(): void {

		$this->zones['zone1']->status = 'active';
		$this->module->check_zone_activation('example.com', 1);
	}

	public function test_deferred_records_survive_a_failed_publish(): void {

		$this->use_fake_api();
		$this->module->ensure_zone('example.com', 1);
		$this->module->publish_domain_dns_records('example.com', 1, $this->mx());
		$this->fail = '#^POST .*dns_records.*"MX"#';
		$this->activate();
		$this->fail = '';
		$this->module->check_zone_activation('example.com', 1);
		$this->module->ensure_zone('example.com', 1);
		$this->assertCount(1, $this->records_named('zone1', 'example.com', 'MX'), 'MX lost for good after one API error');
	}

	public function test_records_deferred_after_completion_are_retried(): void {

		$this->use_fake_api();
		$this->module->ensure_zone('example.com', 1);
		$this->activate();
		wu_unschedule_all_actions('wu_cloudflare_check_zone', ['example.com', 1], 'domain');
		$this->fail = '#^GET client/v4/zones(/zone1)? #';
		$this->module->publish_domain_dns_records('example.com', 1, $this->mx());
		$this->fail = '';
		$scheduled  = is_int(wu_next_scheduled_action('wu_cloudflare_check_zone', ['example.com', 1], 'domain'));
		$this->module->check_zone_activation('example.com', 1);
		$this->module->ensure_zone('example.com', 1);
		$this->assertSame([
			'scheduled' => true,
			'mx'        => 1,
		], [
			'scheduled' => $scheduled,
			'mx'        => count($this->records_named('zone1', 'example.com', 'MX')),
		]);
	}

	public function test_conflicting_imported_address_is_removed(): void {

		$this->use_fake_api();
		$this->target   = '10.0.0.1';
		$this->imported = [
			[
				'type'    => 'A',
				'name'    => 'example.com',
				'content' => '10.0.0.1',
				'proxied' => false,
			],
			[
				'type'    => 'A',
				'name'    => 'example.com',
				'content' => '1.2.3.4',
				'proxied' => false,
			],
			[
				'type'    => 'AAAA',
				'name'    => 'example.com',
				'content' => '2001:db8::1',
				'proxied' => false,
			],
		];
		$this->module->ensure_zone('example.com', 1);
		$this->activate();
		$left = array_map(fn($r) => $r->content, array_merge($this->records_named('zone1', 'example.com', 'A'), $this->records_named('zone1', 'example.com', 'AAAA')));
		$this->assertSame(['10.0.0.1'], $left, 'old host still receives traffic');
	}

	public function test_imported_proxied_web_record_becomes_dns_only(): void {

		$this->use_fake_api();
		$this->imported = [
			[
				'type'    => 'CNAME',
				'name'    => 'example.com',
				'content' => 'network.test',
				'proxied' => true,
			],
		];
		$this->module->ensure_zone('example.com', 1);
		$this->activate();
		$this->assertFalse($this->records_named('zone1', 'example.com', 'CNAME')[0]->proxied);
	}

	public function test_removal_cleans_up_after_account_id_is_cleared(): void {

		$this->use_fake_api();
		$this->module->ensure_zone('example.com', 1);
		$this->creds['WU_CLOUDFLARE_ACCOUNT_ID'] = '';
		$this->module->on_remove_domain('example.com', 1);
		$scheduled = is_int(wu_next_scheduled_action('wu_cloudflare_check_zone', ['example.com', 1], 'domain'));
		unset($this->creds['WU_CLOUDFLARE_ACCOUNT_ID']);
		$this->calls = [];
		$this->module->check_zone_activation('example.com', 1);
		$this->assertSame([
			'scheduled' => false,
			'calls'     => [],
		], [
			'scheduled' => $scheduled,
			'calls'     => $this->calls,
		]);
	}

	public function test_mx_target_already_in_zone_is_not_proxied(): void {

		$this->use_fake_api();
		$this->seed_zone('example.com', 'zone9');
		$this->seed_record('zone9', [
			'type'     => 'MX',
			'name'     => 'example.com',
			'content'  => 'hosting1.example.com',
			'priority' => 10,
		]);
		$this->module->publish_domain_dns_records('example.com', 1, [
			[
				'type'    => 'A',
				'name'    => 'hosting1.example.com',
				'value'   => '5.6.7.8',
				'proxied' => true,
			],
		]);
		$this->assertFalse($this->records_named('zone9', 'hosting1.example.com', 'A')[0]->proxied);
	}

	public function test_mx_target_in_same_batch_is_not_proxied(): void {

		$this->use_fake_api();
		$this->seed_zone('example.com', 'zone9');
		$this->module->publish_domain_dns_records('example.com', 1, array_merge($this->mx('hosting1.example.com'), [
			[
				'type'    => 'A',
				'name'    => 'hosting1.example.com',
				'value'   => '5.6.7.8',
				'proxied' => true,
			],
		]));
		$this->assertFalse($this->records_named('zone9', 'hosting1.example.com', 'A')[0]->proxied);
	}

	/**
	 * @dataProvider suffixes
	 */
	public function test_registrable_domain(string $domain, string $apex): void {

		$this->use_fake_api();
		$this->module->ensure_zone($domain, 1);
		$this->assertSame($apex, $this->zones['zone1']->name);
	}

	public function suffixes(): array {

		return [
			['www.example.co.uk', 'example.co.uk'],
			['www.example.me.uk', 'example.me.uk'],
			['www.example.asso.fr', 'example.asso.fr'],
			['www.example.gen.tr', 'example.gen.tr'],
			['www.example.art.br', 'example.art.br'],
			['www.example.firm.in', 'example.firm.in'],
			['www.example.uk.com', 'example.uk.com'],
		];
	}

	public function test_txt_value_zero_is_published(): void {

		$this->use_fake_api();
		$this->seed_zone('example.com', 'zone9');
		$this->module->publish_domain_dns_records('example.com', 1, [
			[
				'type'  => 'TXT',
				'name'  => 'x.example.com',
				'value' => '0',
			],
		]);
		$this->assertCount(1, $this->records_named('zone9', 'x.example.com', 'TXT'));
	}

	public function test_proxy_flag_change_is_applied(): void {

		$this->use_fake_api();
		$this->seed_zone('example.com', 'zone9');
		$this->seed_record('zone9', [
			'type'    => 'CNAME',
			'name'    => 'autodiscover.example.com',
			'content' => 'mail.provider.test',
			'proxied' => true,
		]);
		$this->module->publish_domain_dns_records('example.com', 1, [
			[
				'type'  => 'CNAME',
				'name'  => 'autodiscover.example.com',
				'value' => 'mail.provider.test',
			],
		]);
		$this->assertFalse($this->records_named('zone9', 'autodiscover.example.com', 'CNAME')[0]->proxied);
	}

	public function test_records_never_go_to_another_accounts_zone(): void {

		$this->use_fake_api();
		$this->seed_zone('example.com', 'zone9');
		$this->zones['zone9']->account        = (object) ['id' => 'someone-else'];
		$this->creds['WU_CLOUDFLARE_ZONE_ID'] = 'zone9';
		$this->module->publish_domain_dns_records('example.com', 1, $this->mx());
		$this->assertCount(0, $this->records_named('zone9', 'example.com', 'MX'));
	}

	public function test_recreated_zone_is_onboarded_again(): void {

		$this->use_fake_api();
		$this->module->ensure_zone('example.com', 1);
		$this->activate();
		$this->zones = [];
		$this->module->ensure_zone('example.com', 1);
		$id                       = array_key_first($this->zones);
		$this->zones[$id]->status = 'active';
		$this->module->check_zone_activation('example.com', 1);
		$this->assertCount(1, $this->records_named($id, 'example.com', 'CNAME'));
	}

	public function test_other_customer_cannot_claim_a_subdomain(): void {

		$this->use_fake_api();
		[$a, $b] = [$this->create_customer_site(), $this->create_customer_site()];
		$this->assertNotWPError(wu_create_domain([
			'blog_id' => $a,
			'domain'  => 'example.com',
			'active'  => true,
			'stage'   => 'done',
		]));
		$this->module->ensure_zone('example.com', $a);
		$this->zones['zone1']->status = 'active';
		$this->module->check_zone_activation('example.com', $a);
		$mapped = wu_create_domain([
			'blog_id' => $b,
			'domain'  => 'login.example.com',
			'active'  => true,
			'stage'   => 'checking-dns',
		]);
		$this->assertNotWPError($mapped);
		$this->module->on_add_domain('login.example.com', $b);
		$this->assertSame([], $this->records_named('zone1', 'login.example.com'), 'site B got a DNS record inside customer A\'s zone');
	}

	public function test_default_zone_of_any_status_is_used_without_account_id(): void {

		$this->use_fake_api(false);
		$this->seed_zone('example.com', 'zone9', 'pending');
		$this->creds['WU_CLOUDFLARE_ZONE_ID'] = 'zone9';
		$this->module->publish_transactional_email_dns_records('example.com', 1, [
			[
				'type'  => 'CNAME',
				'name'  => 'k1._domainkey.example.com',
				'value' => 'k1.provider.test',
			],
		]);
		$this->assertCount(1, $this->records_named('zone9', 'k1._domainkey.example.com', 'CNAME'));
	}

	public function test_only_one_domain_stage_chain(): void {

		$this->use_fake_api();
		$domain = wu_create_domain([
			'blog_id' => 1,
			'domain'  => 'example.com',
			'active'  => true,
			'stage'   => 'checking-dns',
		]);
		$this->module->ensure_zone('example.com', 1);
		wu_unschedule_all_actions('wu_async_process_domain_stage');
		wu_schedule_single_action(time() + 300, 'wu_async_process_domain_stage', [
			'domain_id' => $domain->get_id(),
			'tries'     => 3,
		], 'domain');
		$this->activate();
		$pending = wu_get_scheduled_actions([
			'hook'     => 'wu_async_process_domain_stage',
			'status'   => 'pending',
			'per_page' => 50,
		], 'ids');
		$this->assertCount(1, $pending);
	}

	public function test_apex_mail_host_keeps_its_address(): void {

		$this->use_fake_api();
		$this->imported = [
			[
				'type'    => 'A',
				'name'    => 'example.com',
				'content' => '1.2.3.4',
				'proxied' => true,
			],
			[
				'type'     => 'MX',
				'name'     => 'example.com',
				'content'  => 'example.com',
				'priority' => 0,
			],
		];
		$this->module->ensure_zone('example.com', 1);
		$this->activate();
		$mx  = $this->records_named('zone1', 'example.com', 'MX')[0]->content;
		$ips = array_map(fn($r) => $r->content, array_merge($this->records_named('zone1', $mx, 'A'), $this->records_named('zone1', $mx, 'CNAME')));
		$this->assertSame(['1.2.3.4'], $ips, "Mail must still reach the old host, but the MX is $mx");
		$this->assertCount(1, $this->records_named('zone1', 'example.com', 'CNAME'), 'The website moves to the network.');
	}

	private function create_customer_site(): int {

		$customer = wu_create_customer([
			'user_id'            => self::factory()->user->create(),
			'email_verification' => 'none',
		]);

		$this->assertNotWPError($customer);

		$blog_id = self::factory()->blog->create();

		update_site_meta($blog_id, 'wu_customer_id', $customer->get_id());

		return $blog_id;
	}

	public function test_same_customer_can_map_a_subdomain_of_its_own_domain(): void {

		$this->use_fake_api();

		$a = $this->create_customer_site();
		$b = self::factory()->blog->create();

		update_site_meta($b, 'wu_customer_id', get_site_meta($a, 'wu_customer_id', true));
		$this->seed_zone('example.com', 'zone9');
		$this->assertNotWPError(wu_create_domain([
			'blog_id' => $a,
			'domain'  => 'example.com',
		]));

		$this->module->on_add_domain('shop.example.com', $b);

		$this->assertCount(1, $this->records_named('zone9', 'shop.example.com', 'CNAME'));
	}

	public function test_waiting_subdomain_is_dropped_once_the_owner_maps_the_parent(): void {

		$this->use_fake_api();

		[$owner, $other] = [$this->create_customer_site(), $this->create_customer_site()];

		$this->module->ensure_zone('login.example.com', $other);
		$this->assertNotWPError(wu_create_domain([
			'blog_id' => $owner,
			'domain'  => 'example.com',
		]));

		$this->zones['zone1']->status = 'active';

		$this->module->check_zone_activation('login.example.com', $other);

		$this->assertSame([], $this->records_named('zone1', 'login.example.com'));
	}

	public function test_email_records_are_not_published_under_another_customers_domain(): void {

		$this->use_fake_api();
		$this->seed_zone('example.com', 'zone9');

		[$owner, $other] = [$this->create_customer_site(), $this->create_customer_site()];

		$this->assertNotWPError(wu_create_domain([
			'blog_id' => $owner,
			'domain'  => 'example.com',
		]));

		$this->module->publish_domain_dns_records('login.example.com', $other, [
			[
				'type'  => 'TXT',
				'name'  => 'login.example.com',
				'value' => 'x',
			],
		]);

		$this->assertSame([], $this->records['zone9']);
	}

	public function test_customer_form_rejects_a_subdomain_of_another_customers_domain(): void {

		[$owner, $other] = [$this->create_customer_site(), $this->create_customer_site()];

		$this->assertNotWPError(wu_create_domain([
			'blog_id' => $owner,
			'domain'  => 'example.com',
		]));

		wp_set_current_user(wu_get_site($other)->get_customer()->get_user_id());

		$_REQUEST['current_site'] = $other;
		$_REQUEST['domain']       = 'login.example.com';

		add_filter('wp_doing_ajax', '__return_true');
		add_filter('wp_die_ajax_handler', fn() => function () {
			throw new \RuntimeException('stopped');
		});

		ob_start();

		try {
			\WP_Ultimo\UI\Domain_Mapping_Element::get_instance()->handle_user_add_new_domain_modal();
		} catch (\RuntimeException $e) {
			$this->assertSame('stopped', $e->getMessage());
		} finally {
			$response = json_decode(ob_get_clean(), true);

			unset($_REQUEST['current_site'], $_REQUEST['domain']);
		}

		$this->assertFalse($response['success']);
		$this->assertSame('domain-not-owned', $response['data'][0]['code']);
		$this->assertFalse(wu_get_domain_by_domain('login.example.com'));
	}

	public function test_registrable_domain_honours_wildcard_and_exception_rules(): void {

		$this->use_fake_api();

		$this->module->ensure_zone('www.shop.example.ck', 1);
		$this->module->ensure_zone('shop.www.ck', 1);

		$this->assertSame(['shop.example.ck', 'www.ck'], array_values(array_map(fn($zone) => $zone->name, $this->zones)));
	}

	public function test_ensure_zone_uses_the_mapped_site_when_site_id_is_omitted(): void {

		$this->use_fake_api();

		$site_id = $this->create_customer_site();

		foreach (['example.com', 'login.example.com'] as $name) {
			$this->assertNotWPError(wu_create_domain([
				'blog_id' => $site_id,
				'domain'  => $name,
			]));
		}

		$this->assertNotWPError($this->module->ensure_zone('login.example.com', 0));
	}

	private function map_example_domain(): void {

		$this->assertNotWPError(wu_create_domain([
			'blog_id' => 1,
			'domain'  => 'example.com',
			'active'  => true,
		]));
	}

	private function is_check_scheduled(): bool {

		return is_int(wu_next_scheduled_action('wu_cloudflare_check_zone', ['example.com', 1], 'domain'));
	}

	private function render_notice(): string {

		ob_start();
		$this->module->render_zone_notice(wu_get_domain_by_domain('example.com'));

		return ob_get_clean();
	}

	public function test_failed_zone_creation_is_retried(): void {

		$this->use_fake_api();
		$this->map_example_domain();

		$this->fail = '#^POST client/v4/zones #';
		$this->module->on_add_domain('example.com', 1);
		$this->module->publish_domain_dns_records('example.com', 1, $this->mx());

		$this->assertTrue($this->is_check_scheduled());

		$this->fail = '';
		$this->module->check_zone_activation('example.com', 1);

		$this->assertCount(1, $this->zones);

		$this->activate();

		$this->assertCount(1, $this->records_named('zone1', 'example.com', 'MX'));
		$this->assertCount(1, $this->records_named('zone1', 'example.com', 'CNAME'));
	}

	public function test_records_deferred_before_onboarding_schedule_it(): void {

		$this->use_fake_api();
		$this->map_example_domain();

		$this->module->publish_domain_dns_records('example.com', 1, $this->mx());

		$this->assertTrue($this->is_check_scheduled());

		$this->module->check_zone_activation('example.com', 1);

		$this->assertCount(1, $this->zones);
	}

	public function test_removed_domain_is_not_onboarded_by_a_late_retry(): void {

		$this->use_fake_api();

		$this->fail = '#^POST client/v4/zones #';
		$this->module->on_add_domain('example.com', 1);
		$this->module->on_remove_domain('example.com', 1);

		$this->assertFalse($this->is_check_scheduled());

		$this->fail = '';
		$this->module->check_zone_activation('example.com', 1);

		$this->assertSame([], $this->zones);
	}

	public function test_zone_in_another_account_is_not_retried(): void {

		$this->use_fake_api();
		$this->seed_zone('example.com', 'zone9');
		$this->zones['zone9']->account = (object) ['id' => 'someone-else'];

		$this->module->on_add_domain('example.com', 1);

		$this->assertFalse($this->is_check_scheduled());
	}

	public function test_mx_published_later_unproxies_only_our_email_records(): void {

		$this->use_fake_api();
		$this->seed_zone('example.com', 'zone9');

		$host = [
			[
				'type'    => 'A',
				'name'    => 'inbound.example.com',
				'value'   => '5.6.7.8',
				'proxied' => true,
			],
		];

		$this->module->publish_domain_dns_records('example.com', 1, $host);
		$this->assertTrue($this->records_named('zone9', 'inbound.example.com', 'A')[0]->proxied);

		$own = $this->seed_record('zone9', [
			'type'    => 'A',
			'name'    => 'office.example.com',
			'content' => '9.9.9.9',
			'proxied' => true,
		]);

		$this->module->publish_domain_dns_records('example.com', 1, array_merge($this->mx('inbound.example.com'), $this->mx('office.example.com')));

		$this->assertFalse($this->records_named('zone9', 'inbound.example.com', 'A')[0]->proxied);
		$this->assertTrue($own->proxied, 'The customer\'s own record is left alone.');
	}

	/**
	 * Moves the start of the retry window more than 48 hours back.
	 */
	private function expire_window(): void {

		$option         = 'wu_cloudflare_zone_state_' . md5('example.com');
		$state          = get_network_option(null, $option);
		$state['since'] = time() - 3 * DAY_IN_SECONDS;

		update_network_option(null, $option, $state);
	}

	public function test_notice_reports_records_that_were_never_published(): void {

		$this->use_fake_api();
		$this->map_example_domain();

		$this->module->ensure_zone('example.com', 1);
		$this->module->publish_domain_dns_records('example.com', 1, $this->mx());

		$this->fail = '#^POST .*dns_records.*"MX"#';
		$this->activate();
		$this->assertSame('', $this->render_notice(), 'Still retrying.');

		$this->expire_window();
		$this->module->check_zone_activation('example.com', 1);
		$this->assertStringContainsString('Setup incomplete', $this->render_notice());

		$this->fail = '';
		$this->module->ensure_zone('example.com', 1);
		$this->assertCount(1, $this->records_named('zone1', 'example.com', 'MX'));
		$this->assertSame('', $this->render_notice(), 'Cleared once everything is published.');
	}

	public function test_notice_reports_a_zone_that_was_never_created(): void {

		$this->use_fake_api();
		$this->map_example_domain();

		$this->fail = '#^POST client/v4/zones #';
		$this->module->on_add_domain('example.com', 1);
		$this->expire_window();
		$this->module->check_zone_activation('example.com', 1);

		$this->assertStringContainsString('Setup incomplete', $this->render_notice());
	}
}
