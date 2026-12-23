<?php
/**
 * Tests for PayPal REST Webhook Handler.
 *
 * @package WP_Ultimo
 * @subpackage Tests
 * @since 2.x.x
 */

namespace WP_Ultimo\Gateways;

use WP_UnitTestCase;
use WP_Ultimo\Database\Payments\Payment_Status;
use WP_Ultimo\Database\Memberships\Membership_Status;

/**
 * PayPal Webhook Handler Test class.
 */
class PayPal_Webhook_Handler_Test extends WP_UnitTestCase {

	/**
	 * Test handler instance.
	 *
	 * @var PayPal_Webhook_Handler
	 */
	protected $handler;

	/**
	 * Setup test.
	 */
	public function setUp(): void {
		parent::setUp();

		wu_save_setting('paypal_rest_sandbox_mode', 1);

		$this->handler = PayPal_Webhook_Handler::get_instance();
		$this->handler->init();
	}

	/**
	 * Test handler is singleton.
	 */
	public function test_singleton(): void {

		$instance1 = PayPal_Webhook_Handler::get_instance();
		$instance2 = PayPal_Webhook_Handler::get_instance();

		$this->assertSame($instance1, $instance2);
	}

	/**
	 * Test handler initialization registers webhook action.
	 */
	public function test_init_registers_webhook_action(): void {

		$this->assertNotFalse(has_action('wu_paypal-rest_process_webhooks', [$this->handler, 'process_webhook']));
	}

	/**
	 * Test API base URL in sandbox mode.
	 */
	public function test_api_base_url_sandbox(): void {

		$reflection = new \ReflectionClass($this->handler);
		$method     = $reflection->getMethod('get_api_base_url');

		$url = $method->invoke($this->handler);
		$this->assertEquals('https://api-m.sandbox.paypal.com', $url);
	}

	/**
	 * Test API base URL in live mode.
	 */
	public function test_api_base_url_live(): void {

		wu_save_setting('paypal_rest_sandbox_mode', 0);

		$handler = PayPal_Webhook_Handler::get_instance();
		$handler->init();

		$reflection = new \ReflectionClass($handler);
		$method     = $reflection->getMethod('get_api_base_url');

		$url = $method->invoke($handler);
		$this->assertEquals('https://api-m.paypal.com', $url);
	}

	/**
	 * Test verify_webhook_signature returns false with missing headers.
	 */
	public function test_verify_signature_fails_without_headers(): void {

		// Clear any server headers
		unset(
			$_SERVER['HTTP_PAYPAL_AUTH_ALGO'],
			$_SERVER['HTTP_PAYPAL_CERT_URL'],
			$_SERVER['HTTP_PAYPAL_TRANSMISSION_ID'],
			$_SERVER['HTTP_PAYPAL_TRANSMISSION_SIG'],
			$_SERVER['HTTP_PAYPAL_TRANSMISSION_TIME']
		);

		$reflection = new \ReflectionClass($this->handler);
		$method     = $reflection->getMethod('verify_webhook_signature');

		$result = $method->invoke($this->handler, '{"test": true}');
		$this->assertFalse($result);
	}

	/**
	 * Test verify_webhook_signature with skip filter.
	 */
	public function test_verify_signature_skip_with_filter(): void {

		// Clear server headers
		unset(
			$_SERVER['HTTP_PAYPAL_AUTH_ALGO'],
			$_SERVER['HTTP_PAYPAL_CERT_URL'],
			$_SERVER['HTTP_PAYPAL_TRANSMISSION_ID'],
			$_SERVER['HTTP_PAYPAL_TRANSMISSION_SIG'],
			$_SERVER['HTTP_PAYPAL_TRANSMISSION_TIME']
		);

		add_filter('wu_paypal_skip_webhook_verification', '__return_true');

		$reflection = new \ReflectionClass($this->handler);
		$method     = $reflection->getMethod('verify_webhook_signature');

		$result = $method->invoke($this->handler, '{"test": true}');
		$this->assertTrue($result);

		remove_filter('wu_paypal_skip_webhook_verification', '__return_true');
	}

	/**
	 * Test verify_webhook_signature fails without webhook_id.
	 */
	public function test_verify_signature_fails_without_webhook_id(): void {

		// Set headers but no webhook ID
		$_SERVER['HTTP_PAYPAL_AUTH_ALGO']         = 'SHA256withRSA';
		$_SERVER['HTTP_PAYPAL_CERT_URL']          = 'https://api.sandbox.paypal.com/cert.pem';
		$_SERVER['HTTP_PAYPAL_TRANSMISSION_ID']   = 'trans-123';
		$_SERVER['HTTP_PAYPAL_TRANSMISSION_SIG']  = 'sig-abc';
		$_SERVER['HTTP_PAYPAL_TRANSMISSION_TIME'] = '2026-01-01T00:00:00Z';

		wu_save_setting('paypal_rest_sandbox_webhook_id', '');

		$reflection = new \ReflectionClass($this->handler);
		$method     = $reflection->getMethod('verify_webhook_signature');

		$result = $method->invoke($this->handler, '{"test": true}');
		$this->assertFalse($result);

		// Cleanup
		unset(
			$_SERVER['HTTP_PAYPAL_AUTH_ALGO'],
			$_SERVER['HTTP_PAYPAL_CERT_URL'],
			$_SERVER['HTTP_PAYPAL_TRANSMISSION_ID'],
			$_SERVER['HTTP_PAYPAL_TRANSMISSION_SIG'],
			$_SERVER['HTTP_PAYPAL_TRANSMISSION_TIME']
		);
	}

	/**
	 * Test get_membership_by_subscription returns null for empty ID.
	 */
	public function test_get_membership_by_subscription_empty(): void {

		$reflection = new \ReflectionClass($this->handler);
		$method     = $reflection->getMethod('get_membership_by_subscription');

		$result = $method->invoke($this->handler, '');
		$this->assertNull($result);
	}

	/**
	 * Test get_membership_by_subscription returns null/false for non-existent subscription.
	 */
	public function test_get_membership_by_subscription_not_found(): void {

		$reflection = new \ReflectionClass($this->handler);
		$method     = $reflection->getMethod('get_membership_by_subscription');

		$result = $method->invoke($this->handler, 'I-NONEXISTENT123');
		$this->assertEmpty($result);
	}

	/**
	 * Test handle_subscription_activated with valid membership.
	 */
	public function test_handle_subscription_activated(): void {

		// Create test data
		$customer = wu_create_customer(
			[
				'user_id'  => self::factory()->user->create(),
				'email'    => 'paypal-test@example.com',
				'username' => 'paypaltest',
			]
		);

		$product = wu_create_product(
			[
				'name'          => 'PayPal Test Plan',
				'slug'          => 'paypal-test-plan',
				'type'          => 'plan',
				'amount'        => 29.99,
				'recurring'     => true,
				'duration'      => 1,
				'duration_unit' => 'month',
				'currency'      => 'USD',
				'list_order'    => 0,
				'pricing_type'  => 'paid',
				'feature_list'  => [],
			]
		);

		$membership = wu_create_membership(
			[
				'customer_id'             => $customer->get_id(),
				'plan_id'                 => $product->get_id(),
				'gateway'                 => 'paypal-rest',
				'gateway_subscription_id' => 'I-TESTACTIVATE',
				'status'                  => Membership_Status::PENDING,
				'amount'                  => 29.99,
				'currency'                => 'USD',
			]
		);

		$reflection = new \ReflectionClass($this->handler);
		$method     = $reflection->getMethod('handle_subscription_activated');

		$method->invoke($this->handler, ['id' => 'I-TESTACTIVATE']);

		// Reload membership
		$membership = wu_get_membership($membership->get_id());
		$this->assertEquals(Membership_Status::ACTIVE, $membership->get_status());
	}

	/**
	 * Test handle_subscription_cancelled sets auto_renew to false.
	 */
	public function test_handle_subscription_cancelled(): void {

		$customer = wu_create_customer(
			[
				'user_id'  => self::factory()->user->create(),
				'email'    => 'paypal-cancel@example.com',
				'username' => 'paypalcancel',
			]
		);

		$product = wu_create_product(
			[
				'name'          => 'PayPal Cancel Plan',
				'slug'          => 'paypal-cancel-plan',
				'type'          => 'plan',
				'amount'        => 19.99,
				'recurring'     => true,
				'duration'      => 1,
				'duration_unit' => 'month',
				'currency'      => 'USD',
				'list_order'    => 0,
				'pricing_type'  => 'paid',
				'feature_list'  => [],
			]
		);

		$membership = wu_create_membership(
			[
				'customer_id'             => $customer->get_id(),
				'plan_id'                 => $product->get_id(),
				'gateway'                 => 'paypal-rest',
				'gateway_subscription_id' => 'I-TESTCANCEL',
				'status'                  => Membership_Status::ACTIVE,
				'auto_renew'              => true,
				'amount'                  => 19.99,
				'currency'                => 'USD',
			]
		);

		$reflection = new \ReflectionClass($this->handler);
		$method     = $reflection->getMethod('handle_subscription_cancelled');

		$method->invoke($this->handler, ['id' => 'I-TESTCANCEL']);

		// Reload membership
		$membership = wu_get_membership($membership->get_id());
		$this->assertFalse($membership->should_auto_renew());
	}

	/**
	 * Test handle_payment_completed creates renewal payment and prevents duplicates.
	 */
	public function test_handle_payment_completed_creates_renewal(): void {

		$customer = wu_create_customer(
			[
				'user_id'  => self::factory()->user->create(),
				'email'    => 'paypal-renew@example.com',
				'username' => 'paypalrenew',
			]
		);

		$product = wu_create_product(
			[
				'name'          => 'PayPal Renewal Plan',
				'slug'          => 'paypal-renewal-plan',
				'type'          => 'plan',
				'amount'        => 49.99,
				'recurring'     => true,
				'duration'      => 1,
				'duration_unit' => 'month',
				'currency'      => 'USD',
				'list_order'    => 0,
				'pricing_type'  => 'paid',
				'feature_list'  => [],
			]
		);

		$membership = wu_create_membership(
			[
				'customer_id'             => $customer->get_id(),
				'plan_id'                 => $product->get_id(),
				'gateway'                 => 'paypal-rest',
				'gateway_subscription_id' => 'I-TESTRENEWAL',
				'status'                  => Membership_Status::ACTIVE,
				'amount'                  => 49.99,
				'currency'                => 'USD',
			]
		);

		$reflection = new \ReflectionClass($this->handler);
		$method     = $reflection->getMethod('handle_payment_completed');

		$resource = [
			'id'                   => 'SALE-12345',
			'billing_agreement_id' => 'I-TESTRENEWAL',
			'amount'               => [
				'total'    => '49.99',
				'currency' => 'USD',
			],
		];

		$method->invoke($this->handler, $resource);

		// Check that a payment was created
		$payment = wu_get_payment_by('gateway_payment_id', 'SALE-12345');
		$this->assertNotNull($payment);
		$this->assertEquals(Payment_Status::COMPLETED, $payment->get_status());
		$this->assertEquals('paypal-rest', $payment->get_gateway());

		// Call again with same sale ID — should not create duplicate
		$method->invoke($this->handler, $resource);

		// Still only one payment
		$all_payments = wu_get_payments(
			[
				'gateway_payment_id' => 'SALE-12345',
			]
		);
		$this->assertCount(1, $all_payments);
	}

	/**
	 * Create a new-signup membership and its checkout payment, as checkout leaves them.
	 *
	 * @param string $slug           Unique slug.
	 * @param string $payment_status Checkout payment status.
	 * @param string $member_status  Membership status.
	 * @param int    $times_billed   Times billed.
	 * @return array{0: \WP_Ultimo\Models\Membership, 1: \WP_Ultimo\Models\Payment, 2: string}
	 */
	private function create_checkout_membership(string $slug, string $payment_status, string $member_status, int $times_billed): array {

		$customer = wu_create_customer(
			[
				'user_id'  => self::factory()->user->create(),
				'email'    => "{$slug}@example.com",
				'username' => $slug,
			]
		);

		$product = wu_create_product(
			[
				'name'          => "Plan {$slug}",
				'slug'          => "plan-{$slug}",
				'type'          => 'plan',
				'amount'        => 24.95,
				'recurring'     => true,
				'duration'      => 1,
				'duration_unit' => 'month',
				'currency'      => 'USD',
				'pricing_type'  => 'paid',
			]
		);

		$expiration = gmdate('Y-m-d 23:59:59', strtotime('+1 month'));

		$membership = wu_create_membership(
			[
				'customer_id'             => $customer->get_id(),
				'plan_id'                 => $product->get_id(),
				'gateway'                 => 'paypal-rest',
				'gateway_subscription_id' => "I-{$slug}",
				'status'                  => $member_status,
				'amount'                  => 24.95,
				'currency'                => 'USD',
				'recurring'               => true,
				'duration'                => 1,
				'duration_unit'           => 'month',
				'auto_renew'              => true,
				'times_billed'            => $times_billed,
				'date_expiration'         => $expiration,
			]
		);

		$payment = wu_create_payment(
			[
				'customer_id'   => $customer->get_id(),
				'membership_id' => $membership->get_id(),
				'gateway'       => 'paypal-rest',
				'currency'      => 'USD',
				'subtotal'      => 24.95,
				'total'         => 24.95,
				'status'        => $payment_status,
				'product_id'    => $product->get_id(),
			]
		);

		return [$membership, $payment, $expiration];
	}

	/**
	 * The first sale after the checkout confirmation completed the payment must not renew again.
	 */
	public function test_first_sale_links_completed_checkout_payment_without_renewing(): void {

		[$membership, $payment, $expiration] = $this->create_checkout_membership('ppfirstsale', Payment_Status::COMPLETED, Membership_Status::ACTIVE, 1);

		$method = (new \ReflectionClass($this->handler))->getMethod('handle_payment_completed');

		$method->invoke(
			$this->handler,
			[
				'id'                   => 'SALE-FIRST',
				'billing_agreement_id' => 'I-ppfirstsale',
				'custom'               => "{$payment->get_id()}|{$membership->get_id()}|{$membership->get_customer_id()}",
				'amount'               => [
					'total'    => '24.95',
					'currency' => 'USD',
				],
			]
		);

		$membership = wu_get_membership($membership->get_id());

		$this->assertSame($payment->get_id(), wu_get_payment_by('gateway_payment_id', 'SALE-FIRST')->get_id());
		$this->assertCount(1, wu_get_payments(['membership_id' => $membership->get_id()]));
		$this->assertSame($expiration, $membership->get_date_expiration());
		$this->assertSame(1, (int) $membership->get_times_billed());

		// The next month's sale is a genuine renewal.
		$method->invoke(
			$this->handler,
			[
				'id'                   => 'SALE-SECOND',
				'billing_agreement_id' => 'I-ppfirstsale',
				'custom'               => "{$payment->get_id()}|{$membership->get_id()}|{$membership->get_customer_id()}",
				'amount'               => [
					'total'    => '24.95',
					'currency' => 'USD',
				],
			]
		);

		$membership = wu_get_membership($membership->get_id());

		$this->assertCount(2, wu_get_payments(['membership_id' => $membership->get_id()]));
		$this->assertGreaterThan(strtotime($expiration), strtotime($membership->get_date_expiration()));
		$this->assertTrue($membership->should_auto_renew());
	}

	/**
	 * The first sale for a still-pending checkout activates the first period without extending it.
	 */
	public function test_first_sale_for_pending_checkout_activates_without_extending(): void {

		[$membership, $payment, $expiration] = $this->create_checkout_membership('ppfirstpending', Payment_Status::PENDING, Membership_Status::PENDING, 0);

		$method = (new \ReflectionClass($this->handler))->getMethod('handle_payment_completed');

		$method->invoke(
			$this->handler,
			[
				'id'                   => 'SALE-PENDING',
				'billing_agreement_id' => 'I-ppfirstpending',
				'custom'               => "{$payment->get_id()}|{$membership->get_id()}|{$membership->get_customer_id()}",
				'amount'               => [
					'total'    => '24.95',
					'currency' => 'USD',
				],
			]
		);

		$membership = wu_get_membership($membership->get_id());
		$payment    = wu_get_payment($payment->get_id());

		$this->assertSame(Payment_Status::COMPLETED, $payment->get_status());
		$this->assertSame('SALE-PENDING', $payment->get_gateway_payment_id());
		$this->assertSame(Membership_Status::ACTIVE, $membership->get_status());
		$this->assertSame($expiration, $membership->get_date_expiration());
		$this->assertSame(1, (int) $membership->get_times_billed());
	}

	/**
	 * A sale completing a checkout the confirmation never ran stores the subscription ID.
	 */
	public function test_first_sale_stores_subscription_id_when_confirmation_never_ran(): void {

		[$membership, $payment] = $this->create_checkout_membership('ppnosubid', Payment_Status::PENDING, Membership_Status::PENDING, 0);

		$membership->set_gateway_subscription_id('');
		$membership->save();

		(new \ReflectionClass($this->handler))->getMethod('handle_payment_completed')->invoke(
			$this->handler,
			[
				'id'                   => 'SALE-NOSUBID',
				'billing_agreement_id' => 'I-ppnosubid',
				'custom'               => "{$payment->get_id()}|{$membership->get_id()}|{$membership->get_customer_id()}",
				'amount'               => [
					'total'    => '24.95',
					'currency' => 'USD',
				],
			]
		);

		$membership = wu_get_membership($membership->get_id());

		$this->assertSame('I-ppnosubid', $membership->get_gateway_subscription_id());
		$this->assertSame(Membership_Status::ACTIVE, $membership->get_status());
	}

	/**
	 * The ACTIVATED webhook activates a new membership without extending its first period.
	 */
	public function test_subscription_activated_does_not_extend_first_period(): void {

		[$membership, , $expiration] = $this->create_checkout_membership('ppactivated', Payment_Status::PENDING, Membership_Status::PENDING, 0);

		(new \ReflectionClass($this->handler))->getMethod('handle_subscription_activated')->invoke($this->handler, ['id' => 'I-ppactivated']);

		$membership = wu_get_membership($membership->get_id());

		$this->assertSame(Membership_Status::ACTIVE, $membership->get_status());
		$this->assertSame($expiration, $membership->get_date_expiration());
		$this->assertNotEmpty($membership->get_meta(PayPal_Webhook_Handler::INITIAL_ACTIVATION_META));
		$this->assertTrue($membership->should_auto_renew());
	}

	/**
	 * A reactivation sale arriving before the return-URL confirmation reactivates the membership once.
	 */
	public function test_first_sale_before_confirmation_reactivates_expired_membership(): void {

		[$membership, $payment] = $this->create_checkout_membership('ppreactivate', Payment_Status::PENDING, Membership_Status::EXPIRED, 3);

		$method = (new \ReflectionClass($this->handler))->getMethod('handle_payment_completed');

		$method->invoke(
			$this->handler,
			[
				'id'                   => 'SALE-REACTIVATE',
				'billing_agreement_id' => 'I-ppreactivate',
				'custom'               => "{$payment->get_id()}|{$membership->get_id()}|{$membership->get_customer_id()}",
				'amount'               => [
					'total'    => '24.95',
					'currency' => 'USD',
				],
			]
		);

		$membership = wu_get_membership($membership->get_id());
		$payment    = wu_get_payment($payment->get_id());

		$this->assertSame(Membership_Status::ACTIVE, $membership->get_status());
		$this->assertSame(Payment_Status::COMPLETED, $payment->get_status());
		$this->assertNotEmpty($payment->get_meta(PayPal_REST_Gateway::CONFIRMED_PERIOD_META));
		$this->assertCount(1, wu_get_payments(['membership_id' => $membership->get_id()]));
	}

	/**
	 * A retry after a request stopped mid-transition grants the paid period exactly once.
	 *
	 * @dataProvider interrupted_transition_provider
	 *
	 * @param bool $was_applied Whether the membership was renewed before the request stopped.
	 */
	public function test_sale_after_interrupted_transition_renews_once(bool $was_applied): void {

		$slug = $was_applied ? 'ppinterruptedafter' : 'ppinterruptedbefore';

		[$membership, $payment, $expiration] = $this->create_checkout_membership($slug, Payment_Status::PENDING, Membership_Status::ACTIVE, 2);

		$this->assertTrue(PayPal_REST_Gateway::begin_checkout_transition($payment, $membership, false));

		if ($was_applied) {
			$membership->add_to_times_billed(1);
			$this->assertTrue($membership->renew(true));
			$expiration = wu_get_membership($membership->get_id())->get_date_expiration();
		}

		(new \ReflectionClass($this->handler))->getMethod('handle_payment_completed')->invoke(
			$this->handler,
			[
				'id'                   => "SALE-{$slug}",
				'billing_agreement_id' => "I-{$slug}",
				'custom'               => "{$payment->get_id()}|{$membership->get_id()}|{$membership->get_customer_id()}",
				'amount'               => [
					'total'    => '24.95',
					'currency' => 'USD',
				],
			]
		);

		$membership = wu_get_membership($membership->get_id());

		if ($was_applied) {
			$this->assertSame($expiration, $membership->get_date_expiration());
		} else {
			$this->assertGreaterThan(strtotime($expiration), strtotime($membership->get_date_expiration()));
		}

		$this->assertSame(3, (int) $membership->get_times_billed());
		$this->assertSame(Payment_Status::COMPLETED, wu_get_payment($payment->get_id())->get_status());
	}

	/**
	 * Points at which a checkout transition can be interrupted.
	 *
	 * @return array
	 */
	public function interrupted_transition_provider(): array {

		return [
			'before the renewal'                => [false],
			'after the renewal, before marking' => [true],
		];
	}

	/**
	 * A webhook must not transition a checkout while the return request owns its payment lock.
	 */
	public function test_checkout_payment_lock_serializes_return_and_webhook_transitions(): void {
		global $wpdb;

		[$membership, $payment, $expiration] = $this->create_checkout_membership('pplocked', Payment_Status::PENDING, Membership_Status::ACTIVE, 2);

		$lock_name  = sprintf(
			'%s_%s_%d_%d',
			PayPal_REST_Gateway::CHECKOUT_LOCK_PREFIX,
			substr(md5(DB_NAME . '|' . $wpdb->base_prefix), 0, 12),
			get_current_network_id(),
			$payment->get_id()
		);
		$connection = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
		$method     = (new \ReflectionClass($this->handler))->getMethod('handle_payment_completed');
		$resource   = [
			'id'                   => 'SALE-LOCKED',
			'billing_agreement_id' => 'I-pplocked',
			'custom'               => "{$payment->get_id()}|{$membership->get_id()}|{$membership->get_customer_id()}",
			'amount'               => [
				'total'    => '24.95',
				'currency' => 'USD',
			],
		];

		add_filter('wu_paypal_checkout_lock_timeout', '__return_zero');

		try {
			$this->assertLessThanOrEqual(64, strlen($lock_name));
			$this->assertSame(1, (int) $connection->get_var($connection->prepare('SELECT GET_LOCK(%s, 0)', $lock_name)));

			try {
				$method->invoke($this->handler, $resource);
				$this->fail('The webhook should fail so PayPal retries after the lock owner finishes.');
			} catch (\RuntimeException $exception) {
				$this->assertStringContainsString('Another request is processing', $exception->getMessage());
			}

			$membership = wu_get_membership($membership->get_id());
			$this->assertSame($expiration, $membership->get_date_expiration());

			// Simulate the return request completing its one transition while it owns the lock.
			$this->assertTrue($membership->renew(true));
			$payment->update_meta(PayPal_REST_Gateway::CONFIRMED_PERIOD_META, 1);
			$payment->set_status(Payment_Status::COMPLETED);
			$payment->save();
			$after_return = wu_get_membership($membership->get_id())->get_date_expiration();
		} finally {
			$connection->get_var($connection->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));
			$connection->close();
			remove_filter('wu_paypal_checkout_lock_timeout', '__return_zero');
		}

		$method->invoke($this->handler, $resource);

		$membership = wu_get_membership($membership->get_id());

		$this->assertSame($after_return, $membership->get_date_expiration());
		$this->assertSame($payment->get_id(), wu_get_payment_by('gateway_payment_id', 'SALE-LOCKED')->get_id());
	}

	/**
	 * Checkout refreshes must clear the current network's prefixed item caches.
	 */
	public function test_checkout_transition_cache_uses_current_network_groups(): void {
		global $current_site;

		$original_network_id = (int) $current_site->id;
		$network_id          = $original_network_id + 99;
		$payment_id          = 987654;
		$membership_id       = 987655;
		$payment_group       = "wu_{$network_id}-payments";
		$membership_group    = "wu_{$network_id}-memberships";

		wp_cache_set($payment_id, 'secondary-payment', $payment_group);
		wp_cache_set($membership_id, 'secondary-membership', $membership_group);
		wp_cache_set($payment_id, 'main-payment', 'wu-payments');
		wp_cache_set($membership_id, 'main-membership', 'wu-memberships');

		try {
			$current_site->id = $network_id;

			PayPal_REST_Gateway::clear_checkout_transition_cache($payment_id, $membership_id);

			$this->assertFalse(wp_cache_get($payment_id, $payment_group));
			$this->assertFalse(wp_cache_get($membership_id, $membership_group));
			$this->assertSame('main-payment', wp_cache_get($payment_id, 'wu-payments'));
			$this->assertSame('main-membership', wp_cache_get($membership_id, 'wu-memberships'));
		} finally {
			$current_site->id = $original_network_id;
			wp_cache_delete($payment_id, $payment_group);
			wp_cache_delete($membership_id, $membership_group);
			wp_cache_delete($payment_id, 'wu-payments');
			wp_cache_delete($membership_id, 'wu-memberships');
		}
	}

	/**
	 * A confirmed new checkout is linked even when the membership has earlier PayPal sales.
	 */
	public function test_first_sale_links_confirmed_checkout_despite_earlier_sales(): void {

		[$membership, $payment, $expiration] = $this->create_checkout_membership('ppreturning', Payment_Status::COMPLETED, Membership_Status::ACTIVE, 4);

		$payment->update_meta(PayPal_REST_Gateway::CONFIRMED_PERIOD_META, 1);

		wu_create_payment(
			[
				'customer_id'        => $membership->get_customer_id(),
				'membership_id'      => $membership->get_id(),
				'gateway'            => 'paypal-rest',
				'gateway_payment_id' => 'SALE-OLD',
				'currency'           => 'USD',
				'subtotal'           => 24.95,
				'total'              => 24.95,
				'status'             => Payment_Status::COMPLETED,
			]
		);

		(new \ReflectionClass($this->handler))->getMethod('handle_payment_completed')->invoke(
			$this->handler,
			[
				'id'                   => 'SALE-NEW',
				'billing_agreement_id' => 'I-ppreturning',
				'custom'               => "{$payment->get_id()}|{$membership->get_id()}|{$membership->get_customer_id()}",
				'amount'               => [
					'total'    => '24.95',
					'currency' => 'USD',
				],
			]
		);

		$membership = wu_get_membership($membership->get_id());

		$this->assertSame($payment->get_id(), wu_get_payment_by('gateway_payment_id', 'SALE-NEW')->get_id());
		$this->assertCount(2, wu_get_payments(['membership_id' => $membership->get_id()]));
		$this->assertSame($expiration, $membership->get_date_expiration());
	}

	/**
	 * Test handle_subscription_suspended sets membership on hold.
	 */
	public function test_handle_subscription_suspended(): void {

		$customer = wu_create_customer(
			[
				'user_id'  => self::factory()->user->create(),
				'email'    => 'paypal-suspend@example.com',
				'username' => 'paypalsuspend',
			]
		);

		$product = wu_create_product(
			[
				'name'          => 'PayPal Suspend Plan',
				'slug'          => 'paypal-suspend-plan',
				'type'          => 'plan',
				'amount'        => 9.99,
				'recurring'     => true,
				'duration'      => 1,
				'duration_unit' => 'month',
				'currency'      => 'USD',
				'list_order'    => 0,
				'pricing_type'  => 'paid',
				'feature_list'  => [],
			]
		);

		$membership = wu_create_membership(
			[
				'customer_id'             => $customer->get_id(),
				'plan_id'                 => $product->get_id(),
				'gateway'                 => 'paypal-rest',
				'gateway_subscription_id' => 'I-TESTSUSPEND',
				'status'                  => Membership_Status::ACTIVE,
				'amount'                  => 9.99,
				'currency'                => 'USD',
			]
		);

		$reflection = new \ReflectionClass($this->handler);
		$method     = $reflection->getMethod('handle_subscription_suspended');

		$method->invoke($this->handler, ['id' => 'I-TESTSUSPEND']);

		// Reload membership
		$membership = wu_get_membership($membership->get_id());
		$this->assertEquals(Membership_Status::ON_HOLD, $membership->get_status());
	}

	/**
	 * Test handle_capture_refunded marks payment as refunded.
	 */
	public function test_handle_capture_refunded(): void {

		$customer = wu_create_customer(
			[
				'user_id'  => self::factory()->user->create(),
				'email'    => 'paypal-refund@example.com',
				'username' => 'paypalrefund',
			]
		);

		$product = wu_create_product(
			[
				'name'          => 'PayPal Refund Plan',
				'slug'          => 'paypal-refund-plan',
				'type'          => 'plan',
				'amount'        => 59.99,
				'recurring'     => false,
				'duration'      => 0,
				'duration_unit' => 'month',
				'currency'      => 'USD',
				'list_order'    => 0,
				'pricing_type'  => 'paid',
				'feature_list'  => [],
			]
		);

		$membership = wu_create_membership(
			[
				'customer_id' => $customer->get_id(),
				'plan_id'     => $product->get_id(),
				'gateway'     => 'paypal-rest',
				'status'      => Membership_Status::ACTIVE,
				'amount'      => 59.99,
				'currency'    => 'USD',
			]
		);

		$payment = wu_create_payment(
			[
				'customer_id'        => $customer->get_id(),
				'membership_id'      => $membership->get_id(),
				'gateway'            => 'paypal-rest',
				'gateway_payment_id' => '8MC585209K746631H',
				'status'             => Payment_Status::COMPLETED,
				'total'              => 59.99,
				'subtotal'           => 59.99,
				'currency'           => 'USD',
				'product_id'         => $product->get_id(),
			]
		);

		$reflection = new \ReflectionClass($this->handler);
		$method     = $reflection->getMethod('handle_capture_refunded');

		$resource = [
			'id'     => 'REFUND-456',
			'amount' => ['value' => '59.99'],
			'links'  => [
				[
					'rel'  => 'up',
					'href' => 'https://api.sandbox.paypal.com/v2/payments/captures/8MC585209K746631H',
				],
			],
		];

		$method->invoke($this->handler, $resource);

		// Reload payment
		$payment = wu_get_payment($payment->get_id());
		$this->assertEquals(Payment_Status::REFUND, $payment->get_status());
	}

	/**
	 * Cleanup after all tests.
	 */
	public static function tear_down_after_class(): void {
		global $wpdb;

		$wpdb->query("TRUNCATE TABLE {$wpdb->base_prefix}wu_memberships");
		$wpdb->query("TRUNCATE TABLE {$wpdb->base_prefix}wu_payments");
		$wpdb->query("TRUNCATE TABLE {$wpdb->base_prefix}wu_customers");
		$wpdb->query("TRUNCATE TABLE {$wpdb->base_prefix}wu_products");

		parent::tear_down_after_class();
	}
}
