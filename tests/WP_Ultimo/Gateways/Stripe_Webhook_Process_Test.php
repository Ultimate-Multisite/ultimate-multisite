<?php
/**
 * Tests for the Stripe webhook processing functionality.
 *
 * Covers:
 * - livemode operator-precedence bug fix (line 2577)
 * - customer.subscription.updated → membership status sync
 * - customer.subscription.deleted → membership cancellation
 * - invoice.payment_failed → payment_failed event
 * - install_webhook detects OAuth token changes
 *
 * @package WP_Ultimo\Gateways
 * @since 2.0.0
 */

namespace WP_Ultimo\Gateways;

use WP_Ultimo\Database\Memberships\Membership_Status;
use WP_Ultimo\Models\Customer;
use Stripe\StripeClient;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Unit tests for Stripe webhook processing.
 */
class Stripe_Webhook_Process_Test extends \WP_UnitTestCase {

	/**
	 * @var \WP_Ultimo\Gateways\Stripe_Gateway
	 */
	private $gateway;

	/**
	 * @var MockObject|StripeClient
	 */
	private $stripe_client_mock;

	/**
	 * @var MockObject|\Stripe\Service\EventService
	 */
	private $events_mock;

	/**
	 * @var MockObject|\Stripe\Service\SubscriptionService
	 */
	private $subscriptions_mock;

	/**
	 * @var MockObject|\Stripe\Service\InvoicePaymentService
	 */
	private $invoice_payments_mock;

	/**
	 * @var MockObject|\Stripe\Service\PaymentIntentService
	 */
	private $payment_intents_mock;

	/**
	 * @var \WP_Ultimo\Models\Membership
	 */
	private $membership;

	/**
	 * @var Customer
	 */
	private static Customer $customer;

	/**
	 * Set up test customer once for the class.
	 *
	 * @return void
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();

		self::$customer = wu_create_customer(
			[
				'username' => 'webhook_testuser',
				'email'    => 'webhook_test@example.com',
				'password' => 'password123',
			]
		);
	}

	/**
	 * Set up test environment before each test.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();

		// Create a membership for the customer.
		$product = wu_create_product(
			[
				'name'                => 'Webhook Test Plan',
				'slug'                => 'webhook-test-plan-' . uniqid(),
				'amount'              => 29.00,
				'duration'            => 1,
				'duration_unit'       => 'month',
				'trial_duration'      => 0,
				'trial_duration_unit' => 'day',
				'type'                => 'plan',
				'pricing_type'        => 'paid',
				'active'              => true,
			]
		);

		$this->membership = wu_create_membership(
			[
				'customer_id'             => self::$customer->get_id(),
				'plan_id'                 => $product->get_id(),
				'status'                  => Membership_Status::ACTIVE,
				'gateway'                 => 'stripe',
				'gateway_subscription_id' => 'sub_test123',
				'gateway_customer_id'     => 'cus_test123',
				'recurring'               => true,
				'amount'                  => 29.00,
				'currency'                => 'USD',
			]
		);

		// Build Stripe service mocks.
		$this->stripe_client_mock = $this->getMockBuilder(StripeClient::class)
			->disableOriginalConstructor()
			->getMock();

		$this->events_mock = $this->getMockBuilder(\Stripe\Service\EventService::class)
			->disableOriginalConstructor()
			->getMock();

		$this->subscriptions_mock = $this->getMockBuilder(\Stripe\Service\SubscriptionService::class)
			->disableOriginalConstructor()
			->getMock();

		$this->invoice_payments_mock = $this->getMockBuilder(\Stripe\Service\InvoicePaymentService::class)
			->disableOriginalConstructor()
			->getMock();

		$this->payment_intents_mock = $this->getMockBuilder(\Stripe\Service\PaymentIntentService::class)
			->disableOriginalConstructor()
			->getMock();

		$this->stripe_client_mock->method('__get')
			->willReturnCallback(
				function ($property) {
					switch ($property) {
						case 'events':
							return $this->events_mock;
						case 'subscriptions':
							return $this->subscriptions_mock;
						case 'invoicePayments':
							return $this->invoice_payments_mock;
						case 'paymentIntents':
							return $this->payment_intents_mock;
						default:
							return null;
					}
				}
			);

		// Create gateway and inject mock client.
		$this->gateway = new \WP_Ultimo\Gateways\Stripe_Gateway();
		$this->gateway->set_stripe_client($this->stripe_client_mock);
	}

	/**
	 * Tear down after each test.
	 *
	 * @return void
	 */
	public function tearDown(): void {
		if ($this->membership) {
			$this->membership->delete();
		}

		parent::tearDown();
	}

	/**
	 * Buys a one-time add-on for the test membership and returns its pending payment.
	 *
	 * @return array{0: \WP_Ultimo\Models\Payment, 1: \WP_Ultimo\Checkout\Cart, 2: object} Payment, cart and gateway double.
	 */
	private function buy_one_time_addon(): array {

		// Only the owner of a membership can build a cart for it.
		wp_set_current_user(self::$customer->get_user_id());

		$addon = wu_create_product(
			[
				'name'         => 'One-time add-on',
				'slug'         => 'one-time-addon-' . uniqid(),
				'amount'       => 13.02,
				'recurring'    => false,
				'type'         => 'service',
				'pricing_type' => 'paid',
				'active'       => true,
			]
		);

		$cart = new \WP_Ultimo\Checkout\Cart(
			[
				'products'      => [$addon->get_id()],
				'membership_id' => $this->membership->get_id(),
				'auto_renew'    => true,
			]
		);

		$this->assertSame('addon', $cart->get_cart_type());

		$payment = wu_create_payment(
			[
				'customer_id'   => self::$customer->get_id(),
				'membership_id' => $this->membership->get_id(),
				'gateway'       => 'stripe',
				'status'        => 'pending',
				'subtotal'      => 13.02,
				'total'         => 13.02,
			]
		);

		$payment->update_meta('wu_original_cart', $cart);
		$payment->update_meta('stripe_payment_intent_id', 'pi_addon');

		// The gateway Membership::save() talks to: records calls instead of reaching Stripe.
		$gateway_double = new class() extends \WP_Ultimo\Gateways\Stripe_Gateway {
			public $updates       = 0;
			public $cancellations = 0;

			public function process_membership_update(&$membership, $customer) {
				++$this->updates;
				return true;
			}

			public function process_cancellation($membership, $customer) {
				++$this->cancellations;
			}
		};

		add_filter('wu_get_gateway', fn($gateway, $id) => 'stripe' === $id ? $gateway_double : $gateway, 10, 2);

		$this->membership->set_date_expiration('2030-01-19 23:59:59');
		$this->membership->set_times_billed(1);
		$this->membership->save();

		$gateway_double->updates = 0;

		return [$payment, $cart, $gateway_double];
	}

	/**
	 * Asserts that the plan is untouched and the add-on was added once.
	 *
	 * @param object $gateway_double Gateway double.
	 * @return void
	 */
	private function assert_plan_untouched_by_addon($gateway_double): void {

		$membership = wu_get_membership($this->membership->get_id());

		$this->assertSame('2030-01-19 23:59:59', $membership->get_date_expiration());
		$this->assertSame(1, (int) $membership->get_times_billed());
		$this->assertSame('sub_test123', $membership->get_gateway_subscription_id());
		$this->assertSame([1], array_map(fn($addon) => (int) $addon['quantity'], array_values($membership->get_addon_products())));
		$this->assertSame(0, $gateway_double->cancellations, 'The plan subscription must not be cancelled.');
		$this->assertSame(1, $gateway_double->updates, 'The subscription items must be replaced once.');
	}

	/**
	 * The charge webhook of a one-time add-on must not renew the plan (GH#2272).
	 */
	public function test_charge_webhook_for_one_time_addon_does_not_renew_plan(): void {

		[$payment, , $gateway_double] = $this->buy_one_time_addon();

		$this->dispatch_addon_charge($payment);

		$this->assertSame('completed', wu_get_payment($payment->get_id())->get_status());
		$this->assert_plan_untouched_by_addon($gateway_double);
	}

	/**
	 * The checkout request that loses the race against the webhook must not
	 * apply the add-on again, renew the plan or drop its subscription (GH#2272).
	 */
	public function test_checkout_after_webhook_for_one_time_addon_changes_nothing(): void {

		[$payment, $cart, $gateway_double] = $this->buy_one_time_addon();

		// Loaded before the webhook ran, as in a parallel request.
		$stale_membership = wu_get_membership($this->membership->get_id());
		$stale_payment    = wu_get_payment($payment->get_id());
		$stale_payment->get_meta('stripe_membership_swap_processed');

		$this->dispatch_addon_charge($payment);

		$method = new \ReflectionMethod($this->gateway, 'apply_membership_swap_after_payment');
		$method->setAccessible(true);
		$arguments = [$stale_payment, &$stale_membership, $cart];

		$this->assertFalse($method->invokeArgs($this->gateway, $arguments));
		$this->assertCount(1, $stale_membership->get_addon_ids(), 'The outdated copy must be replaced by the stored membership.');

		$this->assert_plan_untouched_by_addon($gateway_double);
	}

	/**
	 * One payment renews the plan once, whichever request comes first (GH#2272).
	 */
	public function test_payment_renews_membership_only_once(): void {

		$payment = wu_create_payment(
			[
				'customer_id'   => self::$customer->get_id(),
				'membership_id' => $this->membership->get_id(),
				'gateway'       => 'stripe',
				'status'        => 'pending',
				'subtotal'      => 10,
				'total'         => 10,
			]
		);

		$this->membership->set_date_expiration('2030-01-19 23:59:59');
		$this->membership->set_times_billed(1);
		$this->membership->save();

		$method = new \ReflectionMethod($this->gateway, 'claim_membership_renewal');
		$method->setAccessible(true);

		// The checkout request claims it first.
		$this->assertTrue($method->invoke($this->gateway, $payment));

		$this->dispatch_addon_charge($payment);

		$membership = wu_get_membership($this->membership->get_id());

		$this->assertSame('completed', wu_get_payment($payment->get_id())->get_status());
		$this->assertSame('2030-01-19 23:59:59', $membership->get_date_expiration());
		$this->assertSame(1, (int) $membership->get_times_billed());
		$this->assertFalse($method->invoke($this->gateway, wu_get_payment($payment->get_id())));
	}

	/**
	 * A one-time add-on bought through Stripe Checkout keeps the plan's subscription.
	 */
	public function test_checkout_session_for_one_time_addon_keeps_subscription(): void {

		[$payment, , $gateway_double] = $this->buy_one_time_addon();

		$this->dispatch_webhook(
			$this->make_stripe_event(
				'checkout.session.completed',
				[
					'id'           => 'cs_addon',
					'object'       => 'checkout.session',
					'customer'     => 'cus_test123',
					'subscription' => null,
					'metadata'     => [
						'membership_id' => $this->membership->get_id(),
						'payment_id'    => $payment->get_id(),
					],
				]
			)
		);

		$this->assertSame('sub_test123', wu_get_membership($this->membership->get_id())->get_gateway_subscription_id());
		$this->assertSame(0, $gateway_double->cancellations);
	}

	/**
	 * Dispatches the charge webhook for a payment.
	 *
	 * @param \WP_Ultimo\Models\Payment $payment The payment.
	 * @return void
	 */
	private function dispatch_addon_charge($payment): void {

		$this->dispatch_webhook(
			$this->make_stripe_event(
				'charge.succeeded',
				[
					'id'             => 'ch_addon_' . $payment->get_id(),
					'object'         => 'charge',
					'payment_intent' => 'pi_addon',
					'customer'       => 'cus_test123',
					'currency'       => 'usd',
					'amount'         => 1302,
					'metadata'       => ['membership_id' => $this->membership->get_id()],
				]
			)
		);
	}

	public static function invoice_subscription_shapes(): array {
		$expanded = [
			'id'     => 'sub_test123',
			'object' => 'subscription',
		];
		return [
			'legacy ID'       => [['subscription' => 'sub_test123'], true],
			'legacy expanded' => [['subscription' => $expanded], true],
			'Basil ID'        => [['parent' => ['subscription_details' => ['subscription' => 'sub_test123']]], true],
			'Basil expanded'  => [['parent' => ['subscription_details' => ['subscription' => $expanded]]], true],
			'no reference'    => [[], false],
		];
	}

	/**
	 * @dataProvider invoice_subscription_shapes
	 */
	public function test_invoice_payment_completes_active_membership(array $shape, bool $linked): void {
		$payment = wu_create_payment([
			'customer_id'   => self::$customer->get_id(),
			'membership_id' => $this->membership->get_id(),
			'gateway'       => 'stripe',
			'status'        => 'pending',
			'subtotal'      => 29,
			'total'         => 29,
		]);
		$this->assertNotWPError($payment);
		$this->assertGreaterThan(0, $payment->get_id());

		$this->subscriptions_mock->expects($linked ? $this->once() : $this->never())
			->method('retrieve')
			->with('sub_test123')
			->willReturn($this->make_stripe_subscription());

		$event = $this->make_stripe_event('invoice.payment_succeeded', array_merge([
			'id'          => 'in_active_membership',
			'object'      => 'invoice',
			'customer'    => 'cus_test123',
			'currency'    => 'usd',
			'amount_paid' => 2900,
			'total'       => 2900,
		], $shape));

		try {
			$this->dispatch_webhook($event);
			$this->assertSame($linked ? 'completed' : 'pending', wu_get_payment($payment->get_id())->get_status());
			$this->assertSame(Membership_Status::ACTIVE, wu_get_membership($this->membership->get_id())->get_status());
		} finally {
			$payment->delete();
		}
	}

	/**
	 * A webhook that finishes the checkout before the browser returns must store
	 * the Stripe customer, or the saved card is not offered on a plan change.
	 */
	public function test_charge_webhook_stores_stripe_customer(): void {
		$this->membership->set_gateway_customer_id('');
		$this->membership->save();

		$payment = wu_create_payment(
			[
				'customer_id'   => self::$customer->get_id(),
				'membership_id' => $this->membership->get_id(),
				'gateway'       => 'stripe',
				'status'        => 'pending',
				'subtotal'      => 29,
				'total'         => 29,
			]
		);

		$this->dispatch_webhook(
			$this->make_stripe_event(
				'charge.succeeded',
				[
					'id'       => 'ch_first_payment',
					'object'   => 'charge',
					'customer' => 'cus_first_payment',
					'amount'   => 2900,
					'currency' => 'usd',
					'metadata' => ['membership_id' => $this->membership->get_id()],
				]
			)
		);

		$this->assertSame('cus_first_payment', wu_get_membership($this->membership->get_id())->get_gateway_customer_id());
		$this->assertSame('completed', wu_get_payment($payment->get_id())->get_status());

		$payment->delete();
	}

	/**
	 * Basil renewal charges carry no invoice reference, so a paid
	 * subscription_cycle invoice without a pending payment must create the
	 * renewal payment and extend the membership exactly once.
	 */
	public function test_basil_cycle_invoice_creates_renewal_payment_once(): void {
		// Midday, so the gateway's +2 hour charge window never crosses into the next day.
		$period_end = strtotime('tomorrow 12:00:00 UTC');

		$this->subscriptions_mock->method('retrieve')->willReturn($this->make_stripe_subscription('active', $period_end));

		$this->invoice_payments_mock->method('all')
			->with(['invoice' => 'in_basil_cycle'])
			->willReturn(
				\Stripe\Collection::constructFrom(
					[
						'object' => 'list',
						'data'   => [
							[
								'id'      => 'inpay_basil',
								'object'  => 'invoice_payment',
								'status'  => 'paid',
								'invoice' => 'in_basil_cycle',
								'payment' => [
									'type'           => 'payment_intent',
									'payment_intent' => 'pi_basil',
								],
							],
						],
					]
				)
			);

		$this->payment_intents_mock->method('retrieve')
			->with('pi_basil')
			->willReturn(\Stripe\PaymentIntent::constructFrom([
				'id'            => 'pi_basil',
				'latest_charge' => 'ch_basil_renewal',
			]));

		$times_billed = wu_get_membership($this->membership->get_id())->get_times_billed();

		$event = $this->make_stripe_event('invoice.payment_succeeded', $this->make_basil_invoice('in_basil_cycle', 'subscription_cycle'));

		$this->dispatch_webhook($event);

		$payments = wu_get_payments(['membership_id' => $this->membership->get_id()]);
		$this->assertCount(1, $payments);

		$payment = $payments[0];
		$this->assertSame('completed', $payment->get_status());
		$this->assertSame('ch_basil_renewal', $payment->get_gateway_payment_id());
		$this->assertEquals(29, $payment->get_total());

		$membership = wu_get_membership($this->membership->get_id());
		$this->assertSame($times_billed + 1, $membership->get_times_billed());
		$this->assertSame(gmdate('Y-m-d', $period_end), substr((string) $membership->get_date_expiration(), 0, 10));
		$this->assertSame(Membership_Status::ACTIVE, $membership->get_status());

		// Stripe retries and the parallel invoice event must not bill twice.
		try {
			$this->dispatch_webhook($event);
			$this->fail('A repeated renewal invoice should be reported as a duplicate.');
		} catch (Ignorable_Exception $e) {
			$this->assertStringContainsString('Duplicate', $e->getMessage());
		}

		$this->assertCount(1, wu_get_payments(['membership_id' => $this->membership->get_id()]));
		$this->assertSame($times_billed + 1, wu_get_membership($this->membership->get_id())->get_times_billed());

		$payment->delete();
	}

	/**
	 * The invoice ID is the fallback reference when the charge cannot be resolved.
	 */
	public function test_basil_cycle_invoice_falls_back_to_invoice_id(): void {
		$this->subscriptions_mock->method('retrieve')->willReturn($this->make_stripe_subscription());

		$this->invoice_payments_mock->method('all')->willThrowException(new \Exception('API unavailable'));

		$this->dispatch_webhook($this->make_stripe_event('invoice.payment_succeeded', $this->make_basil_invoice('in_basil_fallback', 'subscription_cycle')));

		$payments = wu_get_payments(['membership_id' => $this->membership->get_id()]);
		$this->assertCount(1, $payments);
		$this->assertSame('in_basil_fallback', $payments[0]->get_gateway_payment_id());

		$payments[0]->delete();
	}

	/**
	 * Renewal lines as Stripe sends them: description and Stripe product ID.
	 *
	 * @return array
	 */
	public static function renewal_line_shapes(): array {
		return [
			'no description, product ID'      => [null, true, true],
			'price description, no product'   => ['1 × %s (at $29.00 / month)', false, true],
			'legacy description, no product'  => ['1 × %s - Monthly', false, true],
			'no description, unknown product' => [null, false, false],
		];
	}

	/**
	 * A renewal payment must name its product, or receipts show a blank name.
	 *
	 * @dataProvider renewal_line_shapes
	 *
	 * @param string|null $description     Line description, with %s for the product name.
	 * @param bool        $send_product_id Whether the line names the Stripe product.
	 * @param bool        $matched         Whether the membership product should be found.
	 */
	public function test_renewal_line_item_names_the_product(?string $description, bool $send_product_id, bool $matched): void {
		$this->subscriptions_mock->method('retrieve')->willReturn($this->make_stripe_subscription());
		$this->invoice_payments_mock->method('all')->willThrowException(new \Exception('API unavailable'));

		$plan    = wu_get_membership($this->membership->get_id())->get_plan();
		$invoice = $this->make_basil_invoice('in_basil_line', 'subscription_cycle');
		$line    = &$invoice['lines']['data'][0];

		$line['description'] = null === $description ? null : str_replace('%s', $plan->get_name(), $description);

		if ($send_product_id) {
			$line['pricing']['price_details'] = ['product' => 'wu-' . sanitize_title_with_dashes($plan->get_name())];
		}

		unset($line);

		$this->dispatch_webhook($this->make_stripe_event('invoice.payment_succeeded', $invoice));

		$payments = wu_get_payments(['membership_id' => $this->membership->get_id()]);
		$this->assertCount(1, $payments);

		$line_items = array_values($payments[0]->get_line_items());
		$this->assertCount(1, $line_items);
		$this->assertSame($matched ? $plan->get_name() : 'Subscription', $line_items[0]->get_title());
		$this->assertSame($matched ? $plan->get_id() : 0, (int) $line_items[0]->get_product_id());
		$this->assertEquals(29, $line_items[0]->get_unit_price());
		$this->assertEquals(29, $line_items[0]->get_total());

		$payments[0]->delete();
	}

	/**
	 * An event for payment A must not match pending payment B.
	 */
	public function test_pending_payment_matched_by_gateway_reference(): void {
		$base = [
			'customer_id'   => self::$customer->get_id(),
			'membership_id' => $this->membership->get_id(),
			'gateway'       => 'stripe',
			'status'        => \WP_Ultimo\Database\Payments\Payment_Status::PENDING,
			'total'         => 10,
			'currency'      => 'USD',
		];

		$old = wu_create_payment(array_merge($base, ['gateway_payment_id' => 'pi_old']));
		$new = wu_create_payment(array_merge($base, ['gateway_payment_id' => 'pi_new']));

		$method = new \ReflectionMethod($this->gateway, 'get_pending_payment_for_event');
		$method->setAccessible(true);

		$has_ref = false;
		$args    = [$this->membership, (object) ['id' => 'pi_old'], 'pi_old', &$has_ref];
		$match   = $method->invokeArgs($this->gateway, $args);

		$this->assertSame($old->get_id(), $match->get_id());

		$has_ref = false;
		$args    = [$this->membership, (object) ['id' => 'pi_unknown'], 'pi_unknown', &$has_ref];
		$this->assertFalse($method->invokeArgs($this->gateway, $args));
		$this->assertTrue($has_ref);

		$old->delete();
		$new->delete();
	}

	/**
	 * The first subscription invoice is recorded by checkout, not the webhook.
	 */
	public function test_basil_create_invoice_without_pending_payment_is_ignored(): void {
		$this->subscriptions_mock->method('retrieve')->willReturn($this->make_stripe_subscription());

		$this->invoice_payments_mock->method('all')->willReturn(\Stripe\Collection::constructFrom([
			'object' => 'list',
			'data'   => [],
		]));

		$times_billed = wu_get_membership($this->membership->get_id())->get_times_billed();

		$this->dispatch_webhook($this->make_stripe_event('invoice.payment_succeeded', $this->make_basil_invoice('in_basil_create', 'subscription_create')));

		$this->assertCount(0, wu_get_payments(['membership_id' => $this->membership->get_id()]));
		$this->assertSame($times_billed, wu_get_membership($this->membership->get_id())->get_times_billed());
	}

	/**
	 * Subscription schedule IDs (sub_sched_*) contain "sub_" but are not
	 * subscriptions; looking them up threw "No such subscription" and made
	 * Stripe retry the event for days.
	 */
	public function test_subscription_schedule_event_is_not_retrieved_as_subscription(): void {
		$this->subscriptions_mock->expects($this->never())->method('retrieve');

		$this->dispatch_webhook($this->make_stripe_event('subscription_schedule.updated', [
			'id'           => 'sub_sched_test123',
			'object'       => 'subscription_schedule',
			'customer'     => 'cus_test123',
			'subscription' => 'sub_test123',
		]));

		$this->assertSame(Membership_Status::ACTIVE, wu_get_membership($this->membership->get_id())->get_status());
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Build a paid invoice in the Stripe 2025-08-27.basil shape.
	 *
	 * @param string $id             Invoice ID.
	 * @param string $billing_reason Invoice billing reason.
	 * @return array
	 */
	private function make_basil_invoice(string $id, string $billing_reason): array {
		return [
			'id'                  => $id,
			'object'              => 'invoice',
			'customer'            => 'cus_test123',
			'currency'            => 'usd',
			'billing_reason'      => $billing_reason,
			'amount_paid'         => 2900,
			'total'               => 2900,
			'total_excluding_tax' => 2900,
			'total_taxes'         => [],
			'parent'              => [
				'type'                 => 'subscription_details',
				'subscription_details' => ['subscription' => 'sub_test123'],
			],
			'lines'               => [
				'object' => 'list',
				'data'   => [
					[
						'id'          => 'il_' . $id,
						'object'      => 'line_item',
						'amount'      => 2900,
						'currency'    => 'usd',
						'description' => '1 × Webhook Test Plan (at $29.00 / month)',
						'quantity'    => 1,
						'taxes'       => [],
						'pricing'     => ['unit_amount_decimal' => '2900'],
					],
				],
			],
		];
	}

	/**
	 * Build a minimal Stripe Event object for testing.
	 *
	 * @param string $type           Stripe event type.
	 * @param array  $data_object    The event data.object attributes.
	 * @param array  $previous_attrs Optional previous_attributes for .updated events.
	 * @param bool   $livemode       Whether this is a live-mode event.
	 * @return \Stripe\Event
	 */
	private function make_stripe_event(string $type, array $data_object, array $previous_attrs = [], bool $livemode = false): \Stripe\Event {
		$event_data = [
			'id'       => 'evt_' . uniqid(),
			'type'     => $type,
			'livemode' => $livemode,
			'data'     => [
				'object' => $data_object,
			],
		];

		if ( ! empty($previous_attrs)) {
			$event_data['data']['previous_attributes'] = $previous_attrs;
		}

		return \Stripe\Event::constructFrom($event_data);
	}

	/**
	 * Build a minimal Stripe Subscription object for testing.
	 *
	 * @param string $status Subscription status.
	 * @param int    $period_end Unix timestamp for current_period_end.
	 * @return \Stripe\Subscription
	 */
	private function make_stripe_subscription(string $status = 'active', int $period_end = 0): \Stripe\Subscription {
		if (0 === $period_end) {
			$period_end = strtotime('+30 days');
		}

		return \Stripe\Subscription::constructFrom(
			[
				'id'     => 'sub_test123',
				'status' => $status,
				'items'  => [
					'object' => 'list',
					'data'   => [
						[
							'id'                 => 'si_test123',
							'current_period_end' => $period_end,
						],
					],
				],
			]
		);
	}

	/**
	 * Simulate process_webhooks() by injecting a raw event payload into php://input
	 * and calling the method directly.
	 *
	 * Because process_webhooks() reads php://input via wu_get_input(), we mock the
	 * events->retrieve() call to return our pre-built event object instead.
	 *
	 * @param \Stripe\Event $event The event to process.
	 * @return void
	 */
	private function dispatch_webhook(\Stripe\Event $event): void {
		// Mock events->retrieve() to return our event.
		$this->events_mock->expects($this->any())
			->method('retrieve')
			->willReturn($event);

		// Stub wu_get_input() to return a minimal object with just the event ID.
		// We use a filter to override the function since it reads php://input.
		$event_id = $event->id;

		add_filter(
			'wu_get_input_override',
			function () use ($event_id) {
				return (object) [
					'id'       => $event_id,
					'livemode' => false,
				];
			}
		);

		try {
			$this->gateway->process_webhooks();
		} finally {
			remove_all_filters('wu_get_input_override');
		}
	}

	// -------------------------------------------------------------------------
	// Bug fix: livemode operator-precedence
	// -------------------------------------------------------------------------

	/**
	 * Test that a live-mode event received while gateway is in test mode
	 * correctly switches test_mode to false before loading API keys.
	 *
	 * Before the fix: `! $received_event->livemode !== $this->test_mode`
	 * was evaluated as `(!livemode) !== test_mode` = `false !== true` = `true`,
	 * so test_mode was always set to `! livemode = false` for live events,
	 * which is correct by accident. But for test events (livemode=false) when
	 * test_mode=false, the condition was `true !== false` = `true`, incorrectly
	 * switching test_mode to true.
	 *
	 * After the fix: `(bool) $received_event->livemode === $this->test_mode`
	 * correctly detects the mismatch and updates test_mode to match the event.
	 *
	 * @return void
	 */
	public function test_livemode_flag_sets_test_mode_correctly_for_live_event(): void {
		// Gateway starts in test mode (default).
		$reflection = new \ReflectionClass($this->gateway);
		$prop       = $reflection->getProperty('test_mode');
		$prop->setAccessible(true);
		$prop->setValue($this->gateway, true); // test mode ON

		// Build a live-mode event.
		$subscription = $this->make_stripe_subscription('active');
		$event        = $this->make_stripe_event(
			'customer.subscription.updated',
			[
				'id'       => 'sub_test123',
				'object'   => 'subscription',
				'status'   => 'active',
				'customer' => 'cus_test123',
				'items'    => [
					'object' => 'list',
					'data'   => [
						[
							'id'                 => 'si_test123',
							'current_period_end' => strtotime('+30 days'),
						],
					],
				],
			],
			[],
			true // livemode = true
		);

		$this->events_mock->expects($this->any())
			->method('retrieve')
			->willReturn($event);

		$this->subscriptions_mock->expects($this->any())
			->method('retrieve')
			->willReturn($subscription);

		// Simulate receiving the event with livemode=true in the raw payload.
		$event_id = $event->id;

		add_filter(
			'wu_get_input_override',
			function () use ($event_id) {
				return (object) [
					'id'       => $event_id,
					'livemode' => true, // live event
				];
			}
		);

		try {
			// Should not throw — the gateway should switch to live mode.
			$this->gateway->process_webhooks();
		} catch (\Exception $e) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// Ignorable exceptions (e.g. no membership found) are acceptable.
		} finally {
			remove_all_filters('wu_get_input_override');
		}

		// After processing, test_mode should be false (live mode).
		$this->assertFalse($prop->getValue($this->gateway), 'test_mode should be false after receiving a live-mode event');
	}

	// -------------------------------------------------------------------------
	// customer.subscription.updated — status changes
	// -------------------------------------------------------------------------

	/**
	 * Test that a subscription transitioning to past_due expires the membership.
	 *
	 * @return void
	 */
	public function test_subscription_updated_past_due_expires_membership(): void {
		$this->assertSame(Membership_Status::ACTIVE, $this->membership->get_status(), 'Membership should start active');

		$subscription = $this->make_stripe_subscription('past_due');

		$event = $this->make_stripe_event(
			'customer.subscription.updated',
			[
				'id'       => 'sub_test123',
				'object'   => 'subscription',
				'status'   => 'past_due',
				'customer' => 'cus_test123',
				'items'    => [
					'object' => 'list',
					'data'   => [
						[
							'id'                 => 'si_test123',
							'current_period_end' => strtotime('+30 days'),
						],
					],
				],
			],
			['status' => 'active'] // previous_attributes
		);

		$this->events_mock->expects($this->any())
			->method('retrieve')
			->willReturn($event);

		$this->subscriptions_mock->expects($this->any())
			->method('retrieve')
			->willReturn($subscription);

		$event_id = $event->id;

		add_filter(
			'wu_get_input_override',
			function () use ($event_id) {
				return (object) [
					'id'       => $event_id,
					'livemode' => false,
				];
			}
		);

		try {
			$this->gateway->process_webhooks();
		} finally {
			remove_all_filters('wu_get_input_override');
		}

		// Reload membership from DB.
		$updated = wu_get_membership($this->membership->get_id());

		$this->assertSame(
			Membership_Status::EXPIRED,
			$updated->get_status(),
			'Membership should be expired after past_due webhook'
		);
	}

	/**
	 * Test that a subscription transitioning to unpaid expires the membership.
	 *
	 * @return void
	 */
	public function test_subscription_updated_unpaid_expires_membership(): void {
		$subscription = $this->make_stripe_subscription('unpaid');

		$event = $this->make_stripe_event(
			'customer.subscription.updated',
			[
				'id'       => 'sub_test123',
				'object'   => 'subscription',
				'status'   => 'unpaid',
				'customer' => 'cus_test123',
				'items'    => [
					'object' => 'list',
					'data'   => [
						[
							'id'                 => 'si_test123',
							'current_period_end' => strtotime('+30 days'),
						],
					],
				],
			],
			['status' => 'past_due']
		);

		$this->events_mock->expects($this->any())
			->method('retrieve')
			->willReturn($event);

		$this->subscriptions_mock->expects($this->any())
			->method('retrieve')
			->willReturn($subscription);

		$event_id = $event->id;

		add_filter(
			'wu_get_input_override',
			function () use ($event_id) {
				return (object) [
					'id'       => $event_id,
					'livemode' => false,
				];
			}
		);

		try {
			$this->gateway->process_webhooks();
		} finally {
			remove_all_filters('wu_get_input_override');
		}

		$updated = wu_get_membership($this->membership->get_id());

		$this->assertSame(
			Membership_Status::EXPIRED,
			$updated->get_status(),
			'Membership should be expired after unpaid webhook'
		);
	}

	/**
	 * Test that a subscription recovering from past_due to active renews the membership.
	 *
	 * @return void
	 */
	public function test_subscription_updated_recovery_to_active_renews_membership(): void {
		// Set membership to expired first (simulating a prior past_due event).
		$this->membership->set_status(Membership_Status::EXPIRED);
		$this->membership->save();

		$period_end   = strtotime('+30 days');
		$subscription = $this->make_stripe_subscription('active', $period_end);

		$event = $this->make_stripe_event(
			'customer.subscription.updated',
			[
				'id'       => 'sub_test123',
				'object'   => 'subscription',
				'status'   => 'active',
				'customer' => 'cus_test123',
				'items'    => [
					'object' => 'list',
					'data'   => [
						[
							'id'                 => 'si_test123',
							'current_period_end' => $period_end,
						],
					],
				],
			],
			['status' => 'past_due']
		);

		$this->events_mock->expects($this->any())
			->method('retrieve')
			->willReturn($event);

		$this->subscriptions_mock->expects($this->any())
			->method('retrieve')
			->willReturn($subscription);

		$event_id = $event->id;

		add_filter(
			'wu_get_input_override',
			function () use ($event_id) {
				return (object) [
					'id'       => $event_id,
					'livemode' => false,
				];
			}
		);

		try {
			$this->gateway->process_webhooks();
		} finally {
			remove_all_filters('wu_get_input_override');
		}

		$updated = wu_get_membership($this->membership->get_id());

		$this->assertSame(
			Membership_Status::ACTIVE,
			$updated->get_status(),
			'Membership should be active after subscription recovery webhook'
		);
	}

	/**
	 * Test that subscription.updated without a status change does not modify membership.
	 *
	 * Routine billing-cycle updates (e.g. current_period_end changes) should not
	 * trigger membership status transitions.
	 *
	 * @return void
	 */
	public function test_subscription_updated_no_status_change_leaves_membership_unchanged(): void {
		$this->assertSame(Membership_Status::ACTIVE, $this->membership->get_status());

		$subscription = $this->make_stripe_subscription('active');

		// previous_attributes does NOT include 'status' — only current_period_end changed.
		$event = $this->make_stripe_event(
			'customer.subscription.updated',
			[
				'id'       => 'sub_test123',
				'object'   => 'subscription',
				'status'   => 'active',
				'customer' => 'cus_test123',
				'items'    => [
					'object' => 'list',
					'data'   => [
						[
							'id'                 => 'si_test123',
							'current_period_end' => strtotime('+30 days'),
						],
					],
				],
			],
			['current_period_end' => strtotime('-1 day')] // only period changed, not status
		);

		$this->events_mock->expects($this->any())
			->method('retrieve')
			->willReturn($event);

		$this->subscriptions_mock->expects($this->any())
			->method('retrieve')
			->willReturn($subscription);

		$event_id = $event->id;

		add_filter(
			'wu_get_input_override',
			function () use ($event_id) {
				return (object) [
					'id'       => $event_id,
					'livemode' => false,
				];
			}
		);

		try {
			$this->gateway->process_webhooks();
		} finally {
			remove_all_filters('wu_get_input_override');
		}

		$updated = wu_get_membership($this->membership->get_id());

		$this->assertSame(
			Membership_Status::ACTIVE,
			$updated->get_status(),
			'Membership status should not change when only non-status fields changed'
		);
	}

	// -------------------------------------------------------------------------
	// customer.subscription.deleted
	// -------------------------------------------------------------------------

	/**
	 * Test that subscription.deleted cancels an active membership.
	 *
	 * @return void
	 */
	public function test_subscription_deleted_cancels_active_membership(): void {
		$this->assertSame(Membership_Status::ACTIVE, $this->membership->get_status());

		$subscription = $this->make_stripe_subscription('canceled');

		$event = $this->make_stripe_event(
			'customer.subscription.deleted',
			[
				'id'       => 'sub_test123',
				'object'   => 'subscription',
				'status'   => 'canceled',
				'customer' => 'cus_test123',
				'items'    => [
					'object' => 'list',
					'data'   => [
						[
							'id'                 => 'si_test123',
							'current_period_end' => strtotime('+30 days'),
						],
					],
				],
			]
		);

		$this->events_mock->expects($this->any())
			->method('retrieve')
			->willReturn($event);

		$this->subscriptions_mock->expects($this->any())
			->method('retrieve')
			->willReturn($subscription);

		$event_id = $event->id;

		add_filter(
			'wu_get_input_override',
			function () use ($event_id) {
				return (object) [
					'id'       => $event_id,
					'livemode' => false,
				];
			}
		);

		try {
			$this->gateway->process_webhooks();
		} finally {
			remove_all_filters('wu_get_input_override');
		}

		$updated = wu_get_membership($this->membership->get_id());

		$this->assertSame(
			Membership_Status::CANCELLED,
			$updated->get_status(),
			'Membership should be cancelled after subscription.deleted webhook'
		);
	}

	// -------------------------------------------------------------------------
	// install_webhook — OAuth token change detection
	// -------------------------------------------------------------------------

	/**
	 * Test that install_webhook fires when an OAuth access token changes.
	 *
	 * Previously, the change-detection array only included direct API keys
	 * (pk_key, sk_key), so OAuth-connected sites never triggered webhook
	 * installation when they connected via Stripe Connect.
	 *
	 * @return void
	 */
	public function test_install_webhook_detects_oauth_token_change(): void {
		$webhook_endpoints_mock = $this->getMockBuilder(\Stripe\Service\WebhookEndpointService::class)
			->disableOriginalConstructor()
			->getMock();

		// Expect all() to be called (checking for existing webhook).
		$webhook_endpoints_mock->expects($this->once())
			->method('all')
			->willReturn(
				\Stripe\Collection::constructFrom(
					[
						'object' => 'list',
						'data'   => [],
					]
				)
			);

		// Expect create() to be called (no existing webhook found).
		$webhook_endpoints_mock->expects($this->once())
			->method('create')
			->with(
				$this->arrayHasKey('url')
			);

		$this->stripe_client_mock = $this->getMockBuilder(StripeClient::class)
			->disableOriginalConstructor()
			->getMock();

		$this->stripe_client_mock->method('__get')
			->willReturnCallback(
				function ($property) use ($webhook_endpoints_mock) {
					if ('webhookEndpoints' === $property) {
						return $webhook_endpoints_mock;
					}

					return null;
				}
			);

		$this->gateway = new \WP_Ultimo\Gateways\Stripe_Gateway();
		$this->gateway->set_stripe_client($this->stripe_client_mock);

		$id = 'stripe';

		// Simulate settings where the OAuth access token just changed.
		$settings = [
			"{$id}_sandbox_mode"      => '1',
			"{$id}_test_pk_key"       => '',
			"{$id}_test_sk_key"       => '',
			"{$id}_live_pk_key"       => '',
			"{$id}_live_sk_key"       => '',
			"{$id}_test_access_token" => 'sk_test_NEW_TOKEN',
			"{$id}_live_access_token" => '',
			'active_gateways'         => ['stripe'],
		];

		$saved_settings = [
			"{$id}_sandbox_mode"      => '1',
			"{$id}_test_pk_key"       => '',
			"{$id}_test_sk_key"       => '',
			"{$id}_live_pk_key"       => '',
			"{$id}_live_sk_key"       => '',
			"{$id}_test_access_token" => '', // was empty before
			"{$id}_live_access_token" => '',
		];

		$settings_to_save = $settings;

		// Should NOT return early — the OAuth token changed.
		$this->gateway->install_webhook($settings, $settings_to_save, $saved_settings);

		// PHPUnit will verify that create() was called exactly once (expectation above).
	}

	/**
	 * Test that install_webhook does NOT fire when nothing changed.
	 *
	 * @return void
	 */
	public function test_install_webhook_skips_when_nothing_changed(): void {
		$webhook_endpoints_mock = $this->getMockBuilder(\Stripe\Service\WebhookEndpointService::class)
			->disableOriginalConstructor()
			->getMock();

		// Expect all() to NOT be called (early return before checking).
		$webhook_endpoints_mock->expects($this->never())
			->method('all');

		$this->stripe_client_mock = $this->getMockBuilder(StripeClient::class)
			->disableOriginalConstructor()
			->getMock();

		$this->stripe_client_mock->method('__get')
			->willReturnCallback(
				function ($property) use ($webhook_endpoints_mock) {
					if ('webhookEndpoints' === $property) {
						return $webhook_endpoints_mock;
					}

					return null;
				}
			);

		$this->gateway = new \WP_Ultimo\Gateways\Stripe_Gateway();
		$this->gateway->set_stripe_client($this->stripe_client_mock);

		$id = 'stripe';

		// Identical settings — nothing changed.
		$settings = [
			"{$id}_sandbox_mode"      => '1',
			"{$id}_test_pk_key"       => 'pk_test_existing',
			"{$id}_test_sk_key"       => 'sk_test_existing',
			"{$id}_live_pk_key"       => '',
			"{$id}_live_sk_key"       => '',
			"{$id}_test_access_token" => '',
			"{$id}_live_access_token" => '',
			'active_gateways'         => ['stripe'],
		];

		$saved_settings = $settings;

		$this->gateway->install_webhook($settings, $settings, $saved_settings);

		// PHPUnit will verify that all() was never called (expectation above).
	}
}
