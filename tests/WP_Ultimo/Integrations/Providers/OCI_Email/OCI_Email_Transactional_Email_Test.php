<?php

namespace WP_Ultimo\Integrations\Providers\OCI_Email;

use WP_UnitTestCase;

class OCI_Email_Transactional_Email_Test extends WP_UnitTestCase {

	private OCI_Email_Transactional_Email $module;
	private OCI_Email_Integration $integration;

	public function setUp(): void {

		parent::setUp();

		$this->integration = $this->getMockBuilder(OCI_Email_Integration::class)
			->onlyMethods(['oci_api_call'])
			->getMock();

		$this->module = new OCI_Email_Transactional_Email();
		$this->module->set_integration($this->integration);
	}

	public function test_verify_domain_reuses_existing_sender_from_senders_endpoint(): void {

		$this->integration->expects($this->exactly(4))
			->method('oci_api_call')
			->withConsecutive(
				['emailDomains?compartmentId=&name=example.com'],
				['dkims?emailDomainId=email-domain-id'],
				['dkims/dkim-id'],
				['senders?compartmentId=&emailAddress=support%40example.com']
			)
			->willReturnOnConsecutiveCalls(
				[
					'items' => [
						[
							'id'   => 'email-domain-id',
							'name' => 'example.com',
						],
					],
				],
				[
					'items' => [
						[
							'id' => 'dkim-id',
						],
					],
				],
				[
					'dnsTxtRecordValue' => 'dkim-value',
				],
				[
					'items' => [
						[
							'emailAddress'   => 'support@example.com',
							'lifecycleState' => 'ACTIVE',
						],
					],
				]
			);

		$result = $this->module->verify_domain('example.com');

		$this->assertTrue($result['success']);
		$this->assertSame('support@example.com', $result['approved_sender']);
	}

	public function test_verify_domain_creates_sender_at_senders_endpoint(): void {

		$this->integration->expects($this->exactly(5))
			->method('oci_api_call')
			->withConsecutive(
				['emailDomains?compartmentId=&name=example.com'],
				['dkims?emailDomainId=email-domain-id'],
				['dkims/dkim-id'],
				['senders?compartmentId=&emailAddress=support%40example.com'],
				[
					'senders',
					'POST',
					[
						'compartmentId' => '',
						'emailAddress'  => 'support@example.com',
					],
				]
			)
			->willReturnOnConsecutiveCalls(
				[
					'items' => [
						[
							'id'   => 'email-domain-id',
							'name' => 'example.com',
						],
					],
				],
				[
					'items' => [
						[
							'id' => 'dkim-id',
						],
					],
				],
				[
					'dnsTxtRecordValue' => 'dkim-value',
				],
				new \WP_Error('oracle-oci-approved-sender-not-found'),
				[
					'emailAddress'   => 'support@example.com',
					'lifecycleState' => 'ACTIVE',
				]
			);

		$result = $this->module->verify_domain('example.com');

		$this->assertTrue($result['success']);
		$this->assertSame('support@example.com', $result['approved_sender']);
	}

	public function test_get_domain_dns_records_reuses_existing_dkim_from_dkims_endpoint(): void {

		$this->integration->expects($this->exactly(3))
			->method('oci_api_call')
			->withConsecutive(
				['emailDomains?compartmentId=&name=example.com'],
				['dkims?emailDomainId=email-domain-id'],
				['dkims/dkim-id']
			)
			->willReturnOnConsecutiveCalls(
				[
					'items' => [
						[
							'id'   => 'email-domain-id',
							'name' => 'example.com',
						],
					],
				],
				[
					'items' => [
						[
							'id' => 'dkim-id',
						],
					],
				],
				[
					'dnsTxtRecordValue' => 'dkim-value',
				]
			);

		$result = $this->module->get_domain_dns_records('example.com');

		$this->assertTrue($result['success']);
		$this->assertContains('dkim-value', array_column($result['dns_records'], 'value'));
	}

	public function test_get_domain_dns_records_creates_dkim_at_dkims_endpoint(): void {

		$this->integration->expects($this->exactly(3))
			->method('oci_api_call')
			->withConsecutive(
				['emailDomains?compartmentId=&name=example.com'],
				['dkims?emailDomainId=email-domain-id'],
				[
					'dkims',
					'POST',
					[
						'name'          => 'ultimate-multisite',
						'emailDomainId' => 'email-domain-id',
					],
				]
			)
			->willReturnOnConsecutiveCalls(
				[
					'items' => [
						[
							'id'   => 'email-domain-id',
							'name' => 'example.com',
						],
					],
				],
				new \WP_Error('oracle-oci-dkim-not-found'),
				[
					'id'                => 'dkim-id',
					'dnsTxtRecordValue' => 'dkim-value',
				]
			);

		$result = $this->module->get_domain_dns_records('example.com');

		$this->assertTrue($result['success']);
	}

	/**
	 * Creates a site with one active mapped domain.
	 *
	 * @param string $domain_name Domain to map.
	 * @return array{0: int, 1: \WP_Ultimo\Models\Domain}
	 */
	private function create_mapped_domain(string $domain_name): array {

		$site_id = self::factory()->blog->create();

		$domain = wu_create_domain(
			[
				'domain'  => $domain_name,
				'blog_id' => $site_id,
				'active'  => true,
				'stage'   => 'done',
			]
		);

		$this->assertNotWPError($domain);

		return [$site_id, $domain];
	}

	/**
	 * Routes mocked OCI calls by endpoint so tests do not depend on call order.
	 *
	 * @param string $sender_state    Lifecycle state of the approved sender.
	 * @param string $dkim_state      Lifecycle state of the DKIM.
	 * @param bool   $create_conflict Whether POST senders answers 409 Conflict.
	 * @return void
	 */
	private function mock_oci(string $sender_state, string $dkim_state, bool $create_conflict = false): void {

		$posted = false;

		$this->integration->method('oci_api_call')->willReturnCallback(
			function (string $endpoint, string $method = 'GET') use ($sender_state, $dkim_state, $create_conflict, &$posted) {

				if (0 === strpos($endpoint, 'emailDomains?')) {
					return [
						'items' => [
							[
								'id'   => 'email-domain-id',
								'name' => 'mail.example.com',
							],
						],
					];
				}

				if (0 === strpos($endpoint, 'dkims?')) {
					return [
						'items' => [
							[
								'id'                => 'dkim-id',
								'lifecycleState'    => $dkim_state,
								'dnsTxtRecordValue' => 'dkim-value',
							],
						],
					];
				}

				if (0 === strpos($endpoint, 'senders?')) {
					// With a conflict the first lookup misses (stale list), the retry after the 409 finds it.
					if ($create_conflict && ! $posted) {
						return ['items' => []];
					}

					return [
						'items' => [
							[
								'id'             => 'sender-id',
								'emailAddress'   => 'office@mail.example.com',
								'lifecycleState' => $sender_state,
							],
						],
					];
				}

				if ('senders' === $endpoint && 'POST' === $method) {
					$posted = true;

					return new \WP_Error('oracle-oci-error', 'conflict', ['status' => 409]);
				}

				return [];
			}
		);
	}

	public function test_verified_senders_only_include_verified_senders_of_active_domains(): void {

		[$site_id, $domain] = $this->create_mapped_domain('mail.example.com');

		wu_register_transactional_sender_record($domain, 'office@mail.example.com', 'verified', true);
		wu_register_transactional_sender_record($domain, 'sales@mail.example.com', 'pending_dns');
		wu_register_transactional_sender_record($domain, 'info@mail.example.com', 'verified');

		$senders = wu_get_verified_transactional_senders($site_id);

		$this->assertCount(2, $senders);
		$this->assertEquals(
			[
				'office@mail.example.com' => true,
				'info@mail.example.com'   => false,
			],
			array_column($senders, 'default', 'address')
		);

		$domain->set_active(false);
		$domain->save();

		$this->assertSame([], wu_get_verified_transactional_senders($site_id));
	}

	public function test_request_sender_refuses_domains_of_other_sites(): void {

		add_filter('wu_transactional_senders_enabled', '__return_true');

		[, $domain] = $this->create_mapped_domain('mail.example.com');
		$other_site = self::factory()->blog->create();

		$result = wu_request_transactional_sender($other_site, 'office', $domain->get_id());

		$this->assertWPError($result);
		$this->assertSame('wu_transactional_sender_foreign_domain', $result->get_error_code());
		$this->assertSame([], wu_get_site_transactional_senders($other_site));

		remove_filter('wu_transactional_senders_enabled', '__return_true');
	}

	public function test_request_sender_enforces_the_per_site_limit(): void {

		add_filter('wu_transactional_senders_enabled', '__return_true');
		add_filter('wu_transactional_sender_limit', fn() => 1);

		[$site_id, $domain] = $this->create_mapped_domain('mail.example.com');

		$this->assertNotWPError(wu_request_transactional_sender($site_id, 'office', $domain->get_id()));

		$second = wu_request_transactional_sender($site_id, 'sales', $domain->get_id());

		$this->assertWPError($second);
		$this->assertSame('wu_transactional_sender_limit', $second->get_error_code());

		remove_all_filters('wu_transactional_sender_limit');
		remove_filter('wu_transactional_senders_enabled', '__return_true');
	}

	public function test_status_changes_fire_the_status_action(): void {

		[, $domain] = $this->create_mapped_domain('mail.example.com');

		$events = [];

		add_action(
			'wu_transactional_sender_status_changed',
			function ($address, $site_id, $old_status, $new_status) use (&$events) {

				$events[] = [$address, $old_status, $new_status];
			},
			10,
			4
		);

		wu_register_transactional_sender_record($domain, 'office@mail.example.com', 'requested');
		wu_update_transactional_sender($domain, 'office@mail.example.com', ['status' => 'verified']);

		$this->assertSame(
			[
				['office@mail.example.com', '', 'requested'],
				['office@mail.example.com', 'requested', 'verified'],
			],
			$events
		);
	}

	public function test_process_sender_marks_verified_only_when_sender_and_dkim_are_active(): void {

		[, $domain] = $this->create_mapped_domain('mail.example.com');

		wu_register_transactional_sender_record($domain, 'office@mail.example.com', 'requested', true);

		$this->mock_oci('ACTIVE', 'CREATING');

		$records = wu_get_domain_transactional_senders($domain);
		$this->module->process_sender($domain, $records['office@mail.example.com']);

		$records = wu_get_domain_transactional_senders($domain);
		$this->assertSame('pending_dns', $records['office@mail.example.com']['status']);
	}

	public function test_process_sender_verifies_active_sender_and_reuses_it_on_conflict(): void {

		[$site_id, $domain] = $this->create_mapped_domain('mail.example.com');

		wu_register_transactional_sender_record($domain, 'office@mail.example.com', 'requested', true);

		$this->mock_oci('ACTIVE', 'ACTIVE', true);

		$records = wu_get_domain_transactional_senders($domain);
		$this->module->process_sender($domain, $records['office@mail.example.com']);

		$records = wu_get_domain_transactional_senders($domain);
		$this->assertSame('verified', $records['office@mail.example.com']['status']);
		$this->assertSame(
			[
				[
					'address' => 'office@mail.example.com',
					'domain'  => 'mail.example.com',
					'default' => true,
				],
			],
			wu_get_verified_transactional_senders($site_id)
		);
	}
}
