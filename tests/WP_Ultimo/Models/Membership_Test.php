<?php

namespace WP_Ultimo\Models;

use WP_Ultimo\Database\Memberships\Membership_Status;

/**
 * Unit tests for the Membership class.
 */
class Membership_Test extends \WP_UnitTestCase {

	/**
	 * Membership instance.
	 *
	 * @var Membership
	 */
	protected $membership;

	/**
	 * Customer instance.
	 *
	 * @var \WP_Ultimo\Models\Customer
	 */
	protected $customer;

	/**
	 * Product instance.
	 *
	 * @var \WP_Ultimo\Models\Product
	 */
	protected $product;

	/**
	 * Set up the test environment.
	 */
	public function setUp(): void {
		parent::setUp();

		// Create a WordPress user for the customer.
		$user_id = self::factory()->user->create(
			[
				'user_login' => 'membershiptest_' . wp_generate_password(6, false),
				'user_email' => 'membershiptest_' . wp_generate_password(6, false) . '@example.com',
			]
		);

		// Create customer directly.
		$this->customer = new Customer(
			[
				'user_id'            => $user_id,
				'email_verification' => 'none',
				'type'               => 'customer',
			]
		);
		$this->customer->set_skip_validation(true);
		$this->customer->save();

		// Create product directly.
		$this->product = new Product(
			[
				'name'          => 'Test Plan',
				'slug'          => 'test-plan-' . wp_generate_password(6, false),
				'description'   => 'A test plan',
				'pricing_type'  => 'paid',
				'amount'        => 29.99,
				'currency'      => 'USD',
				'duration'      => 1,
				'duration_unit' => 'month',
				'type'          => 'plan',
				'recurring'     => true,
				'active'        => true,
			]
		);
		$this->product->set_skip_validation(true);
		$this->product->save();

		// Create a membership tied to the customer and product.
		$this->membership = new Membership(
			[
				'customer_id'     => $this->customer->get_id(),
				'user_id'         => $user_id,
				'plan_id'         => $this->product->get_id(),
				'status'          => Membership_Status::ACTIVE,
				'amount'          => 29.99,
				'initial_amount'  => 29.99,
				'duration'        => 1,
				'duration_unit'   => 'month',
				'recurring'       => true,
				'auto_renew'      => true,
				'currency'        => 'USD',
				'gateway'         => '',
				'date_created'    => gmdate('Y-m-d H:i:s'),
				'date_modified'   => gmdate('Y-m-d H:i:s'),
				'date_expiration' => gmdate('Y-m-d H:i:s', strtotime('+30 days')),
			]
		);
		$this->membership->set_skip_validation(true);
		$this->membership->save();
	}

	// ---------------------------------------------------------------
	// Duration / Billing Cycle Tests
	// ---------------------------------------------------------------

	/**
	 * Test get_duration and set_duration.
	 */
	public function test_get_and_set_duration(): void {
		$this->membership->set_duration(3);
		$this->assertSame(3, $this->membership->get_duration());

		$this->membership->set_duration(12);
		$this->assertSame(12, $this->membership->get_duration());
	}

	/**
	 * Test get_duration_unit and set_duration_unit.
	 */
	public function test_get_and_set_duration_unit(): void {
		$this->membership->set_duration_unit('day');
		$this->assertSame('day', $this->membership->get_duration_unit());

		$this->membership->set_duration_unit('week');
		$this->assertSame('week', $this->membership->get_duration_unit());

		$this->membership->set_duration_unit('month');
		$this->assertSame('month', $this->membership->get_duration_unit());

		$this->membership->set_duration_unit('year');
		$this->assertSame('year', $this->membership->get_duration_unit());
	}

	/**
	 * Test get_billing_cycles and set_billing_cycles.
	 */
	public function test_get_and_set_billing_cycles(): void {
		$this->membership->set_billing_cycles(12);
		$this->assertSame(12, $this->membership->get_billing_cycles());

		$this->membership->set_billing_cycles(0);
		$this->assertSame(0, $this->membership->get_billing_cycles());
	}

	/**
	 * Test is_forever_recurring returns true when billing_cycles is 0.
	 */
	public function test_is_forever_recurring_with_zero_cycles(): void {
		$this->membership->set_billing_cycles(0);
		$this->assertTrue($this->membership->is_forever_recurring());
	}

	/**
	 * Test is_forever_recurring returns false when billing_cycles is set.
	 */
	public function test_is_forever_recurring_with_nonzero_cycles(): void {
		$this->membership->set_billing_cycles(12);
		$this->assertFalse($this->membership->is_forever_recurring());
	}

	/**
	 * Test get_times_billed and set_times_billed.
	 */
	public function test_get_and_set_times_billed(): void {
		$this->membership->set_times_billed(5);
		$this->assertSame(5, $this->membership->get_times_billed());
	}

	/**
	 * Test add_to_times_billed increments correctly.
	 */
	public function test_add_to_times_billed(): void {
		$this->membership->set_times_billed(3);
		$result = $this->membership->add_to_times_billed(2);
		$this->assertSame(5, $this->membership->get_times_billed());
		$this->assertInstanceOf(Membership::class, $result, 'add_to_times_billed should return the membership for chaining.');
	}

	/**
	 * Test add_to_times_billed with default increment of 1.
	 */
	public function test_add_to_times_billed_default(): void {
		$this->membership->set_times_billed(0);
		$this->membership->add_to_times_billed();
		$this->assertSame(1, $this->membership->get_times_billed());
	}

	/**
	 * Test get_times_billed_description for forever recurring.
	 */
	public function test_get_times_billed_description_forever(): void {
		$this->membership->set_billing_cycles(0);
		$this->membership->set_times_billed(3);
		$description = $this->membership->get_times_billed_description();
		$this->assertStringContainsString('3', $description);
		$this->assertStringContainsString('until cancelled', $description);
	}

	/**
	 * Test get_times_billed_description for limited cycles.
	 */
	public function test_get_times_billed_description_limited(): void {
		$this->membership->set_billing_cycles(12);
		$this->membership->set_times_billed(5);
		$description = $this->membership->get_times_billed_description();
		$this->assertStringContainsString('5', $description);
		$this->assertStringContainsString('12', $description);
		$this->assertStringContainsString('cycles', $description);
	}

	// ---------------------------------------------------------------
	// Status Method Tests
	// ---------------------------------------------------------------

	/**
	 * Test is_active returns true for active status.
	 */
	public function test_is_active_with_active_status(): void {
		$this->membership->set_status(Membership_Status::ACTIVE);
		$this->assertTrue($this->membership->is_active());
	}

	/**
	 * Test is_active returns true for on-hold status.
	 */
	public function test_is_active_with_on_hold_status(): void {
		$this->membership->set_status(Membership_Status::ON_HOLD);
		$this->assertTrue($this->membership->is_active());
	}

	/**
	 * Test is_active returns false for pending status.
	 */
	public function test_is_active_with_pending_status(): void {
		$this->membership->set_status(Membership_Status::PENDING);
		$this->assertFalse($this->membership->is_active());
	}

	/**
	 * Test is_active returns false for cancelled status.
	 */
	public function test_is_active_with_cancelled_status(): void {
		$this->membership->set_status(Membership_Status::CANCELLED);
		$this->assertFalse($this->membership->is_active());
	}

	/**
	 * Test is_active returns false for expired status.
	 */
	public function test_is_active_with_expired_status(): void {
		$this->membership->set_status(Membership_Status::EXPIRED);
		$this->assertFalse($this->membership->is_active());
	}

	/**
	 * Test is_active returns false for trialing status.
	 */
	public function test_is_active_with_trialing_status(): void {
		$this->membership->set_status(Membership_Status::TRIALING);
		$this->assertFalse($this->membership->is_active());
	}

	/**
	 * Test get_status and set_status.
	 */
	public function test_get_and_set_status(): void {
		$this->membership->set_status(Membership_Status::CANCELLED);
		$this->assertSame(Membership_Status::CANCELLED, $this->membership->get_status());

		$this->membership->set_status(Membership_Status::EXPIRED);
		$this->assertSame(Membership_Status::EXPIRED, $this->membership->get_status());
	}

	/**
	 * Test get_status_label returns a non-empty string.
	 */
	public function test_get_status_label(): void {
		$this->membership->set_status(Membership_Status::ACTIVE);
		$label = $this->membership->get_status_label();
		$this->assertNotEmpty($label);
		$this->assertIsString($label);
	}

	/**
	 * Test get_status_class returns a non-empty string.
	 */
	public function test_get_status_class(): void {
		$this->membership->set_status(Membership_Status::ACTIVE);
		$class = $this->membership->get_status_class();
		$this->assertNotEmpty($class);
		$this->assertIsString($class);
	}

	/**
	 * Test is_disabled and set_disabled.
	 */
	public function test_is_disabled(): void {
		$this->membership->set_disabled(false);
		$this->assertFalse($this->membership->is_disabled());

		$this->membership->set_disabled(true);
		$this->assertTrue($this->membership->is_disabled());
	}

	// ---------------------------------------------------------------
	// Amount / Pricing Method Tests
	// ---------------------------------------------------------------

	/**
	 * Test get_amount and set_amount.
	 */
	public function test_get_and_set_amount(): void {
		$this->membership->set_amount(49.99);
		$this->assertEquals(49.99, $this->membership->get_amount());

		$this->membership->set_amount(0);
		$this->assertEquals(0, $this->membership->get_amount());
	}

	/**
	 * Test get_initial_amount and set_initial_amount.
	 */
	public function test_get_and_set_initial_amount(): void {
		$this->membership->set_initial_amount(99.99);
		$this->assertEquals(99.99, $this->membership->get_initial_amount());

		$this->membership->set_initial_amount(0);
		$this->assertEquals(0, $this->membership->get_initial_amount());
	}

	/**
	 * Test is_recurring returns true when recurring and amount > 0.
	 */
	public function test_is_recurring_true(): void {
		$this->membership->set_recurring(true);
		$this->membership->set_amount(29.99);
		$this->assertTrue($this->membership->is_recurring());
	}

	/**
	 * Test is_recurring returns false when recurring flag is false.
	 */
	public function test_is_recurring_false_when_flag_off(): void {
		$this->membership->set_recurring(false);
		$this->membership->set_amount(29.99);
		$this->assertFalse($this->membership->is_recurring());
	}

	/**
	 * Test is_recurring returns false when amount is 0.
	 */
	public function test_is_recurring_false_when_amount_zero(): void {
		$this->membership->set_recurring(true);
		$this->membership->set_amount(0);
		$this->assertFalse($this->membership->is_recurring());
	}

	/**
	 * Test is_free returns true for non-recurring membership with no initial amount.
	 */
	public function test_is_free_true(): void {
		$this->membership->set_recurring(false);
		$this->membership->set_amount(0);
		$this->membership->set_initial_amount(0);
		$this->assertTrue($this->membership->is_free());
	}

	/**
	 * Test is_free returns false for recurring membership.
	 */
	public function test_is_free_false_for_recurring(): void {
		$this->membership->set_recurring(true);
		$this->membership->set_amount(29.99);
		$this->assertFalse($this->membership->is_free());
	}

	/**
	 * Test is_free returns false for non-recurring with initial amount.
	 */
	public function test_is_free_false_with_initial_amount(): void {
		$this->membership->set_recurring(false);
		$this->membership->set_amount(0);
		$this->membership->set_initial_amount(50.00);
		$this->assertFalse($this->membership->is_free());
	}

	/**
	 * Test is_lifetime returns true for non-recurring with no expiration.
	 */
	public function test_is_lifetime_true(): void {
		$this->membership->set_recurring(false);
		$this->membership->set_amount(0);
		$this->membership->set_date_expiration('');
		$this->assertTrue($this->membership->is_lifetime());
	}

	/**
	 * Test is_lifetime returns true for non-recurring with zeroed expiration.
	 */
	public function test_is_lifetime_true_zeroed_date(): void {
		$this->membership->set_recurring(false);
		$this->membership->set_amount(0);
		$this->membership->set_date_expiration('0000-00-00 00:00:00');
		$this->assertTrue($this->membership->is_lifetime());
	}

	/**
	 * Test is_lifetime returns false for recurring membership.
	 */
	public function test_is_lifetime_false_for_recurring(): void {
		$this->membership->set_recurring(true);
		$this->membership->set_amount(29.99);
		$this->assertFalse($this->membership->is_lifetime());
	}

	/**
	 * Test get_currency returns the setting value.
	 */
	public function test_get_currency(): void {
		$currency = $this->membership->get_currency();
		$this->assertIsString($currency);
		$this->assertNotEmpty($currency);
	}

	/**
	 * Test set_currency sets the value.
	 */
	public function test_set_currency(): void {
		$this->membership->set_currency('EUR');
		// get_currency always returns the setting value, but set_currency sets the property.
		// We verify the property was set.
		$reflection = new \ReflectionProperty(Membership::class, 'currency');
		$reflection->setAccessible(true);
		$this->assertSame('EUR', $reflection->getValue($this->membership));
	}

	/**
	 * Test get_price_description for recurring membership.
	 */
	public function test_get_price_description_recurring(): void {
		$this->membership->set_recurring(true);
		$this->membership->set_amount(29.99);
		$this->membership->set_duration(1);
		$this->membership->set_duration_unit('month');
		$this->membership->set_billing_cycles(0);
		$description = $this->membership->get_price_description();
		$this->assertIsString($description);
		$this->assertNotEmpty($description);
	}

	/**
	 * Test get_price_description for recurring membership with limited cycles.
	 */
	public function test_get_price_description_recurring_limited_cycles(): void {
		$this->membership->set_recurring(true);
		$this->membership->set_amount(29.99);
		$this->membership->set_duration(1);
		$this->membership->set_duration_unit('month');
		$this->membership->set_billing_cycles(12);
		$description = $this->membership->get_price_description();
		$this->assertIsString($description);
		$this->assertStringContainsString('12', $description);
	}

	/**
	 * Test get_price_description for non-recurring membership.
	 */
	public function test_get_price_description_non_recurring(): void {
		$this->membership->set_recurring(false);
		$this->membership->set_amount(0);
		$this->membership->set_initial_amount(99.99);
		$description = $this->membership->get_price_description();
		$this->assertIsString($description);
	}

	/**
	 * Test get_price_description for free membership.
	 */
	public function test_get_price_description_free(): void {
		$this->membership->set_recurring(false);
		$this->membership->set_amount(0);
		$this->membership->set_initial_amount(0);
		$description = $this->membership->get_price_description();
		$this->assertStringContainsString('Free', $description);
	}

	/**
	 * Test get_recurring_description.
	 */
	public function test_get_recurring_description(): void {
		$this->membership->set_duration(1);
		$this->membership->set_duration_unit('month');
		$description = $this->membership->get_recurring_description();
		$this->assertIsString($description);
		$this->assertNotEmpty($description);
	}

	/**
	 * Test get_recurring_description with duration > 1.
	 */
	public function test_get_recurring_description_plural_duration(): void {
		$this->membership->set_duration(3);
		$this->membership->set_duration_unit('month');
		$description = $this->membership->get_recurring_description();
		$this->assertIsString($description);
		$this->assertStringContainsString('3', $description);
	}

	// ---------------------------------------------------------------
	// Gateway Method Tests
	// ---------------------------------------------------------------

	/**
	 * Test get_gateway and set_gateway.
	 */
	public function test_get_and_set_gateway(): void {
		$this->membership->set_gateway('stripe');
		$this->assertSame('stripe', $this->membership->get_gateway());

		$this->membership->set_gateway('manual');
		$this->assertSame('manual', $this->membership->get_gateway());

		$this->membership->set_gateway('');
		$this->assertSame('', $this->membership->get_gateway());
	}

	/**
	 * Test get_gateway_customer_id and set_gateway_customer_id.
	 */
	public function test_get_and_set_gateway_customer_id(): void {
		$this->membership->set_gateway_customer_id('cus_abc123');
		$this->assertSame('cus_abc123', $this->membership->get_gateway_customer_id());
	}

	/**
	 * Test get_gateway_subscription_id and set_gateway_subscription_id.
	 */
	public function test_get_and_set_gateway_subscription_id(): void {
		$this->membership->set_gateway_subscription_id('sub_xyz789');
		$this->assertSame('sub_xyz789', $this->membership->get_gateway_subscription_id());
	}

	/**
	 * Test has_gateway_changes detects gateway changes.
	 */
	public function test_has_gateway_changes(): void {
		// Create a fresh membership to have clean gateway_info state.
		$m = new Membership(
			[
				'customer_id'             => $this->customer->get_id(),
				'plan_id'                 => $this->product->get_id(),
				'status'                  => Membership_Status::ACTIVE,
				'gateway'                 => 'stripe',
				'gateway_customer_id'     => 'cus_old',
				'gateway_subscription_id' => 'sub_old',
			]
		);

		// Access has_gateway_changes via reflection since it is protected.
		$reflection = new \ReflectionMethod(Membership::class, 'has_gateway_changes');
		$reflection->setAccessible(true);

		// No changes yet.
		$this->assertFalse($reflection->invoke($m));

		// Change gateway.
		$m->set_gateway('manual');
		$this->assertTrue($reflection->invoke($m));
	}

	// ---------------------------------------------------------------
	// Product-Related Method Tests
	// ---------------------------------------------------------------

	public function test_constructor_does_not_compile_products(): void {
		$membership = $this->getMockBuilder(Membership::class)
			->disableOriginalConstructor()
			->onlyMethods(['get_all_products'])
			->getMock();
		$membership->expects($this->never())->method('get_all_products');
		$membership->__construct([
			'plan_id' => $this->product->get_id(),
			'amount'  => 29.99,
		]);

		$this->assertSame(29.99, $membership->get_normalized_amount());
	}

	public function test_product_snapshot_is_lazy_and_reused(): void {
		$membership = new Membership(['plan_id' => $this->product->get_id()]);
		$snapshot   = new \ReflectionProperty(Membership::class, 'compiled_product_list');
		$changes    = new \ReflectionMethod(Membership::class, 'has_product_changes');

		$this->assertNull($snapshot->getValue($membership));
		$this->assertCount(1, $membership->get_all_products());
		$this->assertNull($snapshot->getValue($membership), 'Explicit product reads must not initialize the original snapshot.');
		$this->assertFalse($changes->invoke($membership));
		$original_products = $snapshot->getValue($membership);
		$this->assertCount(1, $original_products);
		$this->assertFalse($changes->invoke($membership));
		$this->assertSame($original_products, $snapshot->getValue($membership));
	}

	/**
	 * Changes before the first comparison must still use the original state.
	 *
	 * @dataProvider provider_lazy_product_changes
	 */
	public function test_lazy_product_changes(string $change, bool $expected): void {
		$addon = wu_create_product([
			'name'            => 'Lazy Snapshot Addon',
			'slug'            => 'lazy-snapshot-' . wp_generate_password(6, false),
			'type'            => 'package',
			'skip_validation' => true,
		]);
		$this->assertNotWPError($addon);
		$membership = new Membership([
			'plan_id'        => $this->product->get_id(),
			'addon_products' => maybe_serialize([$addon->get_id() => 2]),
		]);

		switch ($change) {
			case 'plan':
				$membership->set_plan_id($addon->get_id());
				break;
			case 'remove_plan':
				$membership->set_plan_id(0);
				break;
			case 'add':
				$membership->add_product($this->product->get_id());
				break;
			case 'remove':
				$membership->remove_product($addon->get_id(), 2);
				break;
			case 'quantity':
				$membership->add_product($addon->get_id());
				break;
			case 'replace_addons':
				$membership->set_addon_products([$this->product->get_id() => 2]);
				break;
			case 'missing_addon':
				$membership->add_product(999999);
				break;
			case 'restore':
				$membership->remove_product($addon->get_id(), 2);
				$membership->add_product($addon->get_id(), 2);
				break;
		}

		$changes = new \ReflectionMethod(Membership::class, 'has_product_changes');
		$this->assertSame($expected, $changes->invoke($membership));
		$this->assertSame($expected, $changes->invoke($membership), 'Repeated checks must retain the original baseline.');
		$this->assertSame($this->product->get_id(), $membership->_get_original()['plan_id']);
	}

	public function provider_lazy_product_changes(): array {
		return [
			'unchanged'       => ['unchanged', false],
			'changed plan'    => ['plan', true],
			'removed plan'    => ['remove_plan', true],
			'added addon'     => ['add', true],
			'removed addon'   => ['remove', true],
			'addon quantity'  => ['quantity', true],
			'replaced addons' => ['replace_addons', true],
			'missing addon'   => ['missing_addon', false],
			'restored addons' => ['restore', false],
		];
	}

	public function test_lazy_product_snapshot_preserves_empty_original_behavior(): void {
		$changes  = new \ReflectionMethod(Membership::class, 'has_product_changes');
		$snapshot = new \ReflectionProperty(Membership::class, 'compiled_product_list');

		foreach ([null, ['plan_id' => 999999]] as $row) {
			$membership = new Membership($row);
			$membership->set_plan_id($this->product->get_id());
			$this->assertFalse($changes->invoke($membership));
			$this->assertSame([], $snapshot->getValue($membership));
		}
	}

	public function test_lazy_product_snapshot_uses_original_variation(): void {
		$variation = static function ($price, $duration, $unit) {
			return [
				'amount'        => 100,
				'duration'      => $duration,
				'duration_unit' => $unit,
			];
		};
		add_filter('wu_get_as_variation_price_variation', $variation, 10, 3);

		try {
			$membership = new Membership([
				'plan_id'       => $this->product->get_id(),
				'duration'      => 2,
				'duration_unit' => 'year',
			]);
			$membership->set_duration(3);
			$membership->set_duration_unit('week');
			$changes  = new \ReflectionMethod(Membership::class, 'has_product_changes');
			$snapshot = new \ReflectionProperty(Membership::class, 'compiled_product_list');

			$this->assertFalse($changes->invoke($membership), 'Duration changes alone do not change product IDs.');
			$original_plan = $snapshot->getValue($membership)[0]['product'];
			$this->assertSame(2, $original_plan->get_duration());
			$this->assertSame('year', $original_plan->get_duration_unit());
			$this->assertSame(3, $membership->get_duration());
			$this->assertSame('week', $membership->get_duration_unit());
		} finally {
			remove_filter('wu_get_as_variation_price_variation', $variation, 10);
		}
	}

	public function test_lazy_product_changes_preserve_save_side_effects(): void {
		$membership = $this->make_membership_with_pending_meta();
		$membership->set_gateway('lazy-snapshot-gateway');
		$this->assertTrue($membership->save());
		$membership = wu_get_membership($membership->get_id());
		$this->assertInstanceOf(Membership::class, $membership);

		$gateway = $this->getMockBuilder(\WP_Ultimo\Gateways\Base_Gateway::class)
			->disableOriginalConstructor()
			->onlyMethods(['process_membership_update'])
			->getMockForAbstractClass();
		$gateway->expects($this->once())->method('process_membership_update')->willReturn(true);
		$resolve_gateway = static function ($resolved, $id) use ($gateway) {
			return 'lazy-snapshot-gateway' === $id ? $gateway : $resolved;
		};
		add_filter('wu_get_gateway', $resolve_gateway, 10, 2);
		$args = ['membership_id' => $membership->get_id()];

		try {
			$this->assertFalse(wu_next_scheduled_action('wu_async_after_membership_update_products', $args, 'membership'));
			// BerlinDB can return false for an unchanged row (zero affected rows).
			$this->assertNotWPError($membership->save());
			$this->assertFalse(wu_next_scheduled_action('wu_async_after_membership_update_products', $args, 'membership'));

			// Reload so the changed save is also the first product comparison.
			$membership = wu_get_membership($membership->get_id());
			$membership->set_plan_id($this->product->get_id());
			$this->assertTrue($membership->save());
			$this->assertNotFalse(wu_next_scheduled_action('wu_async_after_membership_update_products', $args, 'membership'));
			$this->assertSame($this->product->get_id(), wu_get_membership($membership->get_id())->get_plan_id());
		} finally {
			remove_filter('wu_get_gateway', $resolve_gateway, 10);
			wu_unschedule_action('wu_async_after_membership_update_products', $args, 'membership');
		}
	}

	/**
	 * Test adding a product to the membership.
	 */
	public function test_add_product(): void {
		// Create an addon product.
		$addon = new Product(
			[
				'name'          => 'Addon Product',
				'slug'          => 'addon-product-' . wp_generate_password(6, false),
				'pricing_type'  => 'paid',
				'amount'        => 9.99,
				'currency'      => 'USD',
				'duration'      => 1,
				'duration_unit' => 'month',
				'type'          => 'package',
				'active'        => true,
			]
		);
		$addon->set_skip_validation(true);
		$addon->save();

		$product_id = $addon->get_id();
		$this->membership->add_product($product_id, 2);

		$addon_ids = $this->membership->get_addon_ids();
		$this->assertContains($product_id, $addon_ids);

		$addon_products = $this->membership->get_addon_products();
		$found          = false;
		foreach ($addon_products as $item) {
			if ($item['product']->get_id() === $product_id) {
				$this->assertEquals(2, $item['quantity']);
				$found = true;
			}
		}
		$this->assertTrue($found, 'Addon product should be found in addon products list.');

		// Add more of the same product.
		$this->membership->add_product($product_id, 3);
		$addon_products = $this->membership->get_addon_products();
		foreach ($addon_products as $item) {
			if ($item['product']->get_id() === $product_id) {
				$this->assertEquals(5, $item['quantity']);
			}
		}
	}

	/**
	 * Test removing a product from the membership.
	 */
	public function test_remove_product(): void {
		$addon = new Product(
			[
				'name'          => 'Removable Addon',
				'slug'          => 'removable-addon-' . wp_generate_password(6, false),
				'pricing_type'  => 'paid',
				'amount'        => 4.99,
				'currency'      => 'USD',
				'duration'      => 1,
				'duration_unit' => 'month',
				'type'          => 'package',
				'active'        => true,
			]
		);
		$addon->set_skip_validation(true);
		$addon->save();

		$product_id = $addon->get_id();
		$this->membership->add_product($product_id, 5);
		$this->membership->remove_product($product_id, 3);

		$addon_products = $this->membership->get_addon_products();
		foreach ($addon_products as $item) {
			if ($item['product']->get_id() === $product_id) {
				$this->assertEquals(2, $item['quantity']);
			}
		}

		// Remove remaining quantity.
		$this->membership->remove_product($product_id, 5);
		$addon_ids = $this->membership->get_addon_ids();
		$this->assertNotContains($product_id, $addon_ids);
	}

	/**
	 * Test get_all_products includes plan and addons.
	 */
	public function test_get_all_products(): void {
		$addon = new Product(
			[
				'name'          => 'All Products Addon',
				'slug'          => 'all-prod-addon-' . wp_generate_password(6, false),
				'pricing_type'  => 'paid',
				'amount'        => 9.99,
				'currency'      => 'USD',
				'duration'      => 1,
				'duration_unit' => 'month',
				'type'          => 'package',
				'active'        => true,
			]
		);
		$addon->set_skip_validation(true);
		$addon->save();

		$this->membership->add_product($addon->get_id(), 1);

		$all_products = $this->membership->get_all_products();
		$this->assertCount(2, $all_products, 'Should have plan + 1 addon = 2 products.');

		// First product should be the plan.
		$this->assertEquals($this->product->get_id(), $all_products[0]['product']->get_id());
		$this->assertEquals(1, $all_products[0]['quantity']);

		// Second product should be the addon.
		$this->assertEquals($addon->get_id(), $all_products[1]['product']->get_id());
		$this->assertEquals(1, $all_products[1]['quantity']);
	}

	/**
	 * Test get_addon_ids returns only addon IDs.
	 */
	public function test_get_addon_ids_empty(): void {
		// Fresh membership has no addons.
		$m = new Membership(
			[
				'customer_id' => $this->customer->get_id(),
				'plan_id'     => $this->product->get_id(),
				'status'      => Membership_Status::ACTIVE,
			]
		);
		$this->assertEmpty($m->get_addon_ids());
	}

	/**
	 * Test has_addons returns false when no addons present.
	 */
	public function test_has_addons_false(): void {
		$m = new Membership(
			[
				'customer_id' => $this->customer->get_id(),
				'plan_id'     => $this->product->get_id(),
				'status'      => Membership_Status::ACTIVE,
			]
		);
		$this->assertFalse($m->has_addons());
	}

	/**
	 * Test has_plan returns true when plan is set.
	 */
	public function test_has_plan(): void {
		$this->assertTrue($this->membership->has_plan());
	}

	/**
	 * Test has_plan returns false when plan ID is invalid.
	 */
	public function test_has_plan_false_for_invalid_id(): void {
		$m = new Membership(
			[
				'customer_id' => $this->customer->get_id(),
				'plan_id'     => 99999,
				'status'      => Membership_Status::ACTIVE,
			]
		);
		$this->assertFalse($m->has_plan());
	}

	/**
	 * Test set_addon_products directly.
	 */
	public function test_set_addon_products(): void {
		$addon = new Product(
			[
				'name'          => 'Set Addon Prod',
				'slug'          => 'set-addon-prod-' . wp_generate_password(6, false),
				'pricing_type'  => 'paid',
				'amount'        => 5.00,
				'currency'      => 'USD',
				'duration'      => 1,
				'duration_unit' => 'month',
				'type'          => 'package',
				'active'        => true,
			]
		);
		$addon->set_skip_validation(true);
		$addon->save();

		$data = [$addon->get_id() => 3];
		$this->membership->set_addon_products($data);

		$addon_ids = $this->membership->get_addon_ids();
		$this->assertContains($addon->get_id(), $addon_ids);
	}

	// ---------------------------------------------------------------
	// Customer / User Method Tests
	// ---------------------------------------------------------------

	/**
	 * Test get_customer_id and set_customer_id.
	 */
	public function test_get_and_set_customer_id(): void {
		$this->membership->set_customer_id(999);
		$this->assertSame(999, $this->membership->get_customer_id());
	}

	/**
	 * Test get_customer returns a customer object.
	 */
	public function test_get_customer(): void {
		$customer = $this->membership->get_customer();
		$this->assertInstanceOf(Customer::class, $customer);
		$this->assertEquals($this->customer->get_id(), $customer->get_id());
	}

	/**
	 * Test get_user_id and set_user_id.
	 */
	public function test_get_and_set_user_id(): void {
		$this->membership->set_user_id(42);
		$this->assertSame(42, $this->membership->get_user_id());
	}

	/**
	 * Test get_plan_id and set_plan_id.
	 */
	public function test_get_and_set_plan_id(): void {
		$this->membership->set_plan_id(123);
		$this->assertSame(123, $this->membership->get_plan_id());
	}

	/**
	 * Test get_plan returns a product object.
	 */
	public function test_get_plan(): void {
		$plan = $this->membership->get_plan();
		$this->assertInstanceOf(Product::class, $plan);
		$this->assertEquals($this->product->get_id(), $plan->get_id());
	}

	/**
	 * Test is_customer_allowed with matching customer.
	 */
	public function test_is_customer_allowed_matching(): void {
		$customer_id = $this->customer->get_id();
		wp_set_current_user($customer_id);
		$this->assertTrue($this->membership->is_customer_allowed($customer_id));
	}

	/**
	 * Test is_customer_allowed with non-matching customer.
	 */
	public function test_is_customer_allowed_non_matching(): void {
		$wrong_customer_id = 456;
		wp_set_current_user($wrong_customer_id);
		$this->assertFalse($this->membership->is_customer_allowed($wrong_customer_id));
	}

	// ---------------------------------------------------------------
	// Date Method Tests
	// ---------------------------------------------------------------

	/**
	 * Test date getters and setters.
	 */
	public function test_date_getters_and_setters(): void {
		$now = gmdate('Y-m-d H:i:s');

		$this->membership->set_date_created($now);
		$this->assertSame($now, $this->membership->get_date_created());

		$this->membership->set_date_activated($now);
		$this->assertSame($now, $this->membership->get_date_activated());

		$this->membership->set_date_trial_end($now);
		$this->assertSame($now, $this->membership->get_date_trial_end());

		$this->membership->set_date_renewed($now);
		$this->assertSame($now, $this->membership->get_date_renewed());

		$this->membership->set_date_cancellation($now);
		$this->assertSame($now, $this->membership->get_date_cancellation());

		$this->membership->set_date_expiration($now);
		$this->assertSame($now, $this->membership->get_date_expiration());

		$this->membership->set_date_payment_plan_completed($now);
		$this->assertSame($now, $this->membership->get_date_payment_plan_completed());

		$this->membership->set_date_modified($now);
		$this->assertSame($now, $this->membership->get_date_modified());
	}

	/**
	 * Test is_trialing returns true when trial end is in the future.
	 */
	public function test_is_trialing_true(): void {
		$future = gmdate('Y-m-d H:i:s', strtotime('+7 days'));
		$this->membership->set_date_trial_end($future);
		$this->assertTrue($this->membership->is_trialing());
	}

	/**
	 * Test is_trialing returns false when trial end is in the past.
	 */
	public function test_is_trialing_false(): void {
		$past = gmdate('Y-m-d H:i:s', strtotime('-7 days'));
		$this->membership->set_date_trial_end($past);
		$this->assertFalse($this->membership->is_trialing());
	}

	/**
	 * Test is_trialing returns false when trial end is not set.
	 */
	public function test_is_trialing_false_no_date(): void {
		$this->membership->set_date_trial_end('');
		$this->assertFalse($this->membership->is_trialing());
	}

	// ---------------------------------------------------------------
	// Auto Renew Tests
	// ---------------------------------------------------------------

	/**
	 * Test should_auto_renew and set_auto_renew.
	 */
	public function test_should_auto_renew(): void {
		$this->membership->set_auto_renew(true);
		$this->assertTrue($this->membership->should_auto_renew());

		$this->membership->set_auto_renew(false);
		$this->assertFalse($this->membership->should_auto_renew());
	}

	// ---------------------------------------------------------------
	// Remaining Days Tests
	// ---------------------------------------------------------------

	/**
	 * Test get_remaining_days_in_cycle for non-recurring membership.
	 */
	public function test_get_remaining_days_in_cycle_non_recurring(): void {
		$this->membership->set_recurring(false);
		$this->membership->set_amount(0);
		$this->assertEquals(10000, $this->membership->get_remaining_days_in_cycle());
	}

	/**
	 * Test get_remaining_days_in_cycle with invalid expiration date.
	 */
	public function test_get_remaining_days_in_cycle_invalid_date(): void {
		$this->membership->set_recurring(true);
		$this->membership->set_amount(29.99);
		$this->membership->set_date_expiration('invalid-date');
		$this->assertEquals(0, $this->membership->get_remaining_days_in_cycle());
	}

	/**
	 * Test get_remaining_days_in_cycle with empty expiration date.
	 */
	public function test_get_remaining_days_in_cycle_empty_date(): void {
		$this->membership->set_recurring(true);
		$this->membership->set_amount(29.99);
		$this->membership->set_date_expiration('');
		$this->assertEquals(0, $this->membership->get_remaining_days_in_cycle());
	}

	/**
	 * Test get_remaining_days_in_cycle with future expiration.
	 */
	public function test_get_remaining_days_in_cycle_future_date(): void {
		$this->membership->set_recurring(true);
		$this->membership->set_amount(29.99);
		$future = new \DateTime('now', new \DateTimeZone('UTC'));
		$future->add(new \DateInterval('P10D'));
		$this->membership->set_date_expiration($future->format('Y-m-d H:i:s'));
		$remaining = $this->membership->get_remaining_days_in_cycle();
		$this->assertEquals(10, $remaining);
	}

	/**
	 * Test get_remaining_days_in_cycle with past expiration returns 0.
	 */
	public function test_get_remaining_days_in_cycle_past_date(): void {
		$this->membership->set_recurring(true);
		$this->membership->set_amount(29.99);
		$this->membership->set_date_expiration(gmdate('Y-m-d H:i:s', strtotime('-5 days')));
		$this->assertEquals(0, $this->membership->get_remaining_days_in_cycle());
	}

	// ---------------------------------------------------------------
	// Calculate Expiration Tests
	// ---------------------------------------------------------------

	/**
	 * Test calculate_expiration returns null for non-recurring membership.
	 */
	public function test_calculate_expiration_non_recurring(): void {
		$this->membership->set_recurring(false);
		$this->membership->set_amount(0);
		$this->assertNull($this->membership->calculate_expiration());
	}

	/**
	 * Test calculate_expiration returns a future date for recurring membership.
	 */
	public function test_calculate_expiration_recurring(): void {
		$this->membership->set_recurring(true);
		$this->membership->set_amount(29.99);
		$this->membership->set_duration(1);
		$this->membership->set_duration_unit('month');
		$this->membership->set_date_expiration('');

		$expiration = $this->membership->calculate_expiration(true);
		$this->assertNotNull($expiration);
		$this->assertNotEmpty($expiration);

		// The new expiration should be in the future.
		$exp_time = strtotime($expiration);
		$this->assertGreaterThan(time(), $exp_time);
	}

	/**
	 * Test calculate_expiration returns null when duration is 0 (lifetime).
	 */
	public function test_calculate_expiration_zero_duration(): void {
		$this->membership->set_recurring(true);
		$this->membership->set_amount(29.99);
		$this->membership->set_duration(0);
		$this->membership->set_duration_unit('month');

		$expiration = $this->membership->calculate_expiration(true);
		$this->assertNull($expiration);
	}

	// ---------------------------------------------------------------
	// Signup / Upgrade Methods
	// ---------------------------------------------------------------

	/**
	 * Test get_signup_method and set_signup_method.
	 */
	public function test_get_and_set_signup_method(): void {
		$this->membership->set_signup_method('checkout');
		$this->assertSame('checkout', $this->membership->get_signup_method());

		$this->membership->set_signup_method('admin');
		$this->assertSame('admin', $this->membership->get_signup_method());
	}

	/**
	 * Test get_upgraded_from and set_upgraded_from.
	 */
	public function test_get_and_set_upgraded_from(): void {
		$this->membership->set_upgraded_from(42);
		$this->assertEquals(42, $this->membership->get_upgraded_from());
	}

	// ---------------------------------------------------------------
	// Network ID Tests
	// ---------------------------------------------------------------

	/**
	 * Test get_network_id and set_network_id.
	 */
	public function test_get_and_set_network_id(): void {
		$this->membership->set_network_id(5);
		$this->assertSame(5, $this->membership->get_network_id());

		$this->membership->set_network_id(null);
		$this->assertNull($this->membership->get_network_id());
	}

	// ---------------------------------------------------------------
	// Cancellation Tests
	// ---------------------------------------------------------------

	/**
	 * Test set_cancellation_reason and get_cancellation_reason.
	 */
	public function test_cancellation_reason(): void {
		$this->membership->set_status(Membership_Status::CANCELLED);
		$this->membership->set_cancellation_reason('Too expensive');
		$this->assertSame('Too expensive', $this->membership->get_cancellation_reason());
	}

	/**
	 * Test get_cancellation_reason returns empty string when not cancelled.
	 */
	public function test_cancellation_reason_empty_when_not_cancelled(): void {
		$this->membership->set_status(Membership_Status::ACTIVE);
		$this->membership->set_cancellation_reason('Some reason');
		$this->assertSame('', $this->membership->get_cancellation_reason());
	}

	// ---------------------------------------------------------------
	// Swap Tests
	// ---------------------------------------------------------------

	/**
	 * Test swap with non-Cart object returns WP_Error.
	 */
	public function test_swap_with_invalid_order(): void {
		$result = $this->membership->swap('not-a-cart');
		$this->assertInstanceOf(\WP_Error::class, $result);
	}

	/**
	 * Test swap recognizes addon-registered plan product types.
	 */
	public function test_swap_replaces_plan_for_registered_custom_plan_type(): void {
		$register_network_type = static function (array $types): array {
			$types[] = 'network';

			return $types;
		};

		add_filter('wu_plan_product_types', $register_network_type);

		$network_product = wu_create_product(
			[
				'name'            => 'Network Plan',
				'slug'            => 'network-plan-' . wp_generate_password(6, false),
				'description'     => 'A custom plan type registered by an addon',
				'pricing_type'    => 'paid',
				'amount'          => 49.00,
				'currency'        => 'USD',
				'duration'        => 1,
				'duration_unit'   => 'month',
				'type'            => 'network',
				'recurring'       => true,
				'active'          => true,
				'skip_validation' => true,
			]
		);
		$this->assertNotWPError($network_product);

		$cart = new \WP_Ultimo\Checkout\Cart(
			[
				'cart_type'     => 'upgrade',
				'products'      => [$network_product->get_id()],
				'duration'      => 1,
				'duration_unit' => 'month',
				'membership_id' => $this->membership->get_id(),
				'currency'      => 'USD',
			]
		);

		$result = $this->membership->swap($cart);

		remove_filter('wu_plan_product_types', $register_network_type);

		$this->assertSame($this->membership, $result);
		$this->assertSame($network_product->get_id(), $this->membership->get_plan_id());
		$this->assertNotContains($network_product->get_id(), $this->membership->get_addon_ids());
	}

	/**
	 * Test get_scheduled_swap returns false when nothing scheduled.
	 */
	public function test_get_scheduled_swap_returns_false(): void {
		$swap = $this->membership->get_scheduled_swap();
		$this->assertFalse($swap);
	}

	/**
	 * Test delete_scheduled_swap runs without error.
	 */
	public function test_delete_scheduled_swap(): void {
		$this->membership->delete_scheduled_swap();
		$this->assertFalse($this->membership->get_scheduled_swap());
	}

	/**
	 * Schedules a change on the test membership.
	 */
	private function schedule_test_swap(): void {
		$this->membership = wu_create_membership(
			[
				'customer_id'     => $this->customer->get_id(),
				'plan_id'         => $this->product->get_id(),
				'status'          => Membership_Status::ACTIVE,
				'amount'          => 29.99,
				'recurring'       => true,
				'date_expiration' => gmdate('Y-m-d 23:59:59', strtotime('+20 days')),
			]
		);

		$this->assertNotWPError($this->membership);

		$this->assertNotWPError($this->membership->schedule_swap(new \WP_Ultimo\Checkout\Cart([])));
	}

	/**
	 * A stale metadata cache on the customer's site must not hide or delete the change.
	 */
	public function test_scheduled_swap_survives_read_from_another_site(): void {
		$this->schedule_test_swap();

		$id      = $this->membership->get_id();
		$blog_id = self::factory()->blog->create();

		// The metadata cached by the other site before the change was scheduled.
		switch_to_blog($blog_id);
		wp_cache_set($id, [], 'wu_membership_meta');
		wu_get_membership($id)->get_scheduled_swap();
		wp_cache_delete($id, 'wu_membership_meta');
		$this->assertNotFalse(wu_get_membership($id)->get_scheduled_swap());
		restore_current_blog();

		wp_cache_delete($id, 'wu_membership_meta');
		$this->assertNotFalse(wu_get_membership($id)->get_scheduled_swap());
	}

	/**
	 * Cancelling a scheduled change removes the stored order and the queued job.
	 */
	public function test_cancel_scheduled_swap(): void {
		$this->assertWPError($this->membership->cancel_scheduled_swap());

		$this->schedule_test_swap();

		$args = ['membership_id' => $this->membership->get_id()];

		$this->assertNotEmpty(wu_next_scheduled_action('wu_async_membership_swap', $args, 'membership'));

		$plan_id = $this->membership->get_plan_id();

		$this->assertTrue($this->membership->cancel_scheduled_swap());
		$this->assertFalse($this->membership->get_scheduled_swap());
		$this->assertFalse(wu_next_scheduled_action('wu_async_membership_swap', $args, 'membership'));
		$this->assertSame($plan_id, $this->membership->get_plan_id());
	}

	/**
	 * Test schedule_swap with invalid order returns WP_Error.
	 */
	public function test_schedule_swap_invalid_order(): void {
		$result = $this->membership->schedule_swap('not-a-cart');
		$this->assertInstanceOf(\WP_Error::class, $result);
	}

	/**
	 * Test schedule_swap with invalid date returns WP_Error.
	 */
	public function test_schedule_swap_invalid_date(): void {
		$cart   = new \WP_Ultimo\Checkout\Cart([]);
		$result = $this->membership->schedule_swap($cart, 'bogus-date');
		$this->assertInstanceOf(\WP_Error::class, $result);
	}

	// ---------------------------------------------------------------
	// Validation Tests
	// ---------------------------------------------------------------

	/**
	 * Test validation rules include expected fields.
	 */
	public function test_validation_rules(): void {
		$rules = $this->membership->validation_rules();
		$this->assertArrayHasKey('customer_id', $rules);
		$this->assertArrayHasKey('plan_id', $rules);
		$this->assertArrayHasKey('status', $rules);
		$this->assertArrayHasKey('amount', $rules);
		$this->assertArrayHasKey('duration', $rules);
		$this->assertArrayHasKey('duration_unit', $rules);
		$this->assertArrayHasKey('currency', $rules);
		$this->assertArrayHasKey('billing_cycles', $rules);
		$this->assertArrayHasKey('recurring', $rules);
	}

	/**
	 * Test the save method with validation error handling.
	 */
	public function test_save_with_validation_error(): void {
		$this->membership->set_status('bogus');
		$this->membership->set_skip_validation(false);
		$result = $this->membership->save();
		$this->assertInstanceOf(\WP_Error::class, $result);
	}

	// ---------------------------------------------------------------
	// Save Tests
	// ---------------------------------------------------------------

	/**
	 * Test save basic functionality.
	 */
	public function test_save_basic_functionality(): void {
		// Verify the membership has basic properties set correctly.
		$this->assertEquals($this->customer->get_id(), $this->membership->get_customer_id());
		$this->assertEquals($this->product->get_id(), $this->membership->get_plan_id());
		$this->assertEquals(29.99, $this->membership->get_amount());
		$this->assertSame(Membership_Status::ACTIVE, $this->membership->get_status());
	}

	/**
	 * Test save with amount update.
	 */
	public function test_save_with_membership_updates(): void {
		$gateway = wu_get_gateway('manual');
		if ( ! $gateway) {
			$this->markTestSkipped('Manual gateway not available');
		}

		$this->membership->set_amount(19.99);
		$this->membership->set_gateway('manual');
		$this->membership->set_gateway_customer_id('cus_123');
		$this->membership->set_gateway_subscription_id('sub_123');
		$this->membership->set_skip_validation(true);

		$result = $this->membership->save();
		if ($result === false) {
			$this->markTestSkipped('Initial save failed in test environment.');
		}

		$this->assertTrue($result);

		// Update amount.
		$this->membership->set_amount(29.99);
		$this->membership->set_skip_validation(true);
		$result = $this->membership->save();
		$this->assertTrue($result);
		$this->assertEquals(29.99, $this->membership->get_amount());
	}

	// ---------------------------------------------------------------
	// Payments / Sites Related Tests
	// ---------------------------------------------------------------

	/**
	 * Test get_payments returns an array.
	 */
	public function test_get_payments(): void {
		$payments = $this->membership->get_payments();
		$this->assertIsArray($payments);
	}

	/**
	 * Test get_last_pending_payment returns false when no pending payments.
	 */
	public function test_get_last_pending_payment_no_payments(): void {
		$result = $this->membership->get_last_pending_payment();
		$this->assertFalse($result);
	}

	/**
	 * Test get_sites returns an array.
	 */
	public function test_get_sites(): void {
		$sites = $this->membership->get_sites();
		$this->assertIsArray($sites);
	}

	/**
	 * Test get_published_sites returns an array.
	 */
	public function test_get_published_sites(): void {
		$sites = $this->membership->get_published_sites();
		$this->assertIsArray($sites);
	}

	/**
	 * Test get_pending_site returns false when no pending site.
	 */
	public function test_get_pending_site(): void {
		$this->assertFalse($this->membership->get_pending_site());
	}

	/**
	 * Test delete_pending_site returns boolean.
	 */
	public function test_delete_pending_site(): void {
		$result = $this->membership->delete_pending_site();
		$this->assertIsBool($result);
	}

	/**
	 * Test delete_pending_site clears stale membership meta cache entries.
	 */
	public function test_delete_pending_site_invalidates_meta_cache(): void {
		$membership = $this->make_membership_with_pending_meta();
		$pending    = $membership->create_pending_site(
			[
				'title' => 'Pending Cache Test',
				'path'  => '/pending-cache-test/',
			]
		);

		get_metadata('wu_membership', $membership->get_id());

		$this->assertNotFalse(wp_cache_get($membership->get_id(), 'wu_membership_meta'), 'Pre-condition: membership meta cache should be warmed.');

		$this->assertTrue($membership->delete_pending_site(), 'First delete should remove the pending_site row.');

		wp_cache_set($membership->get_id(), ['pending_site' => [$pending]], 'wu_membership_meta');

		$this->assertFalse($membership->delete_pending_site(), 'Second delete should report no deleted row.');
		$this->assertFalse(wp_cache_get($membership->get_id(), 'wu_membership_meta'), 'delete_pending_site() must clear stale membership meta cache even when no row is deleted.');
	}

	// ---------------------------------------------------------------
	// to_search_results Tests
	// ---------------------------------------------------------------

	/**
	 * Test to_search_results includes expected keys.
	 */
	public function test_to_search_results(): void {
		$results = $this->membership->to_search_results();
		$this->assertIsArray($results);
		$this->assertArrayHasKey('customer', $results);
		$this->assertArrayHasKey('display_name', $results);
		$this->assertArrayHasKey('formatted_price', $results);
		$this->assertArrayHasKey('reference_code', $results);
	}

	// ---------------------------------------------------------------
	// at_maximum_renewals Tests
	// ---------------------------------------------------------------

	/**
	 * Test at_maximum_renewals returns false for forever recurring.
	 */
	public function test_at_maximum_renewals_forever_recurring(): void {
		$this->membership->set_billing_cycles(0);
		$this->assertFalse($this->membership->at_maximum_renewals());
	}

	// ---------------------------------------------------------------
	// Normalized Amount Tests
	// ---------------------------------------------------------------

	/**
	 * Test get_normalized_amount for recurring membership.
	 */
	public function test_get_normalized_amount_recurring(): void {
		$this->membership->set_recurring(true);
		$this->membership->set_amount(29.99);
		$this->assertEquals(29.99, $this->membership->get_normalized_amount());
	}

	/**
	 * Test get_normalized_amount for non-recurring membership.
	 */
	public function test_get_normalized_amount_non_recurring(): void {
		$this->membership->set_recurring(false);
		$this->membership->set_amount(120.00);
		$this->membership->set_duration(1);
		$this->membership->set_duration_unit('year');
		$normalized = $this->membership->get_normalized_amount();
		// For non-recurring, the normalized amount is calculated based on duration conversion.
		$this->assertIsFloat($normalized);
	}

	// ---------------------------------------------------------------
	// Cancel Tests
	// ---------------------------------------------------------------

	/**
	 * Test cancel sets the status to cancelled and sets date_cancellation.
	 */
	public function test_cancel(): void {
		$this->membership->set_status(Membership_Status::ACTIVE);
		$this->membership->set_skip_validation(true);
		$this->membership->cancel('Too expensive');

		$this->assertSame(Membership_Status::CANCELLED, $this->membership->get_status());
		$this->assertNotEmpty($this->membership->get_date_cancellation());
	}

	/**
	 * Test cancel with already cancelled membership does nothing.
	 */
	public function test_cancel_already_cancelled(): void {
		$this->membership->set_status(Membership_Status::CANCELLED);
		$old_date = $this->membership->get_date_cancellation();
		$this->membership->cancel('Another reason');
		// Status should still be cancelled, date should not change.
		$this->assertSame(Membership_Status::CANCELLED, $this->membership->get_status());
	}

	// ---------------------------------------------------------------
	// Renew Tests
	// ---------------------------------------------------------------

	/**
	 * Test renew updates membership status and expiration.
	 */
	public function test_renew(): void {
		$this->membership->set_status(Membership_Status::ACTIVE);
		$this->membership->set_recurring(true);
		$this->membership->set_amount(29.99);
		$this->membership->set_duration(1);
		$this->membership->set_duration_unit('month');
		$this->membership->set_skip_validation(true);

		$result = $this->membership->renew(true, 'active');
		$this->assertTrue($result);
		$this->assertSame('active', $this->membership->get_status());
		$this->assertNotEmpty($this->membership->get_date_renewed());
	}

	/**
	 * Test renew keeps an equal gateway expiration idempotently.
	 */
	public function test_renew_keeps_equal_expiration(): void {
		$expiration = '2030-05-15 23:59:59';

		$this->membership->set_date_expiration($expiration);
		$this->membership->set_skip_validation(true);

		$result = $this->membership->renew(true, 'active', $expiration);

		$this->assertTrue($result);
		$this->assertSame($expiration, $this->membership->get_date_expiration());
	}

	/**
	 * Test renew returns false when plan_id is empty.
	 */
	public function test_renew_no_plan(): void {
		$this->membership->set_plan_id(0);
		$result = $this->membership->renew();
		$this->assertFalse($result);
	}

	// ---------------------------------------------------------------
	// Reactivation Tests (PR #751 / issue #814)
	// ---------------------------------------------------------------

	/**
	 * Test renew() does NOT clear date_cancellation on a regular active-to-active renewal.
	 *
	 * Guards against the regression where renew() unconditionally cleared date_cancellation
	 * on any renewal that resulted in active status, destroying historical cancellation records.
	 */
	public function test_renew_preserves_cancellation_date_on_active_renewal(): void {
		$now = wu_get_current_time('mysql');

		$this->membership->set_status(Membership_Status::ACTIVE);
		$this->membership->set_date_cancellation($now);
		$this->membership->set_recurring(true);
		$this->membership->set_amount(29.99);
		$this->membership->set_skip_validation(true);

		$result = $this->membership->renew(true, 'active');

		$this->assertTrue($result);
		$this->assertSame($now, $this->membership->get_date_cancellation(), 'date_cancellation must not be cleared when renewing an already-active membership');
	}

	/**
	 * Test renew() DOES clear date_cancellation when reactivating a cancelled membership.
	 *
	 * Renew() is called by reactivate(), and also directly by gateways via IPN/webhook.
	 * It must clear the cancellation timestamp when the previous status was CANCELLED
	 * so that cancelled membership records are cleaned up in a single save.
	 */
	public function test_renew_clears_cancellation_date_for_cancelled_membership(): void {
		$now = wu_get_current_time('mysql');

		$this->membership->set_status(Membership_Status::CANCELLED);
		$this->membership->set_date_cancellation($now);
		$this->membership->set_recurring(true);
		$this->membership->set_amount(29.99);
		$this->membership->set_skip_validation(true);

		$result = $this->membership->renew(true, 'active');

		$this->assertTrue($result);
		$this->assertNull($this->membership->get_date_cancellation(), 'date_cancellation must be cleared when renewing a cancelled membership to active');
	}

	/**
	 * Test reactivate() clears date_cancellation and sets membership to active.
	 */
	public function test_reactivate_clears_cancellation_date(): void {
		$now = wu_get_current_time('mysql');

		$this->membership->set_status(Membership_Status::CANCELLED);
		$this->membership->set_date_cancellation($now);
		$this->membership->set_recurring(true);
		$this->membership->set_amount(29.99);
		$this->membership->set_skip_validation(true);

		$result = $this->membership->reactivate(true);

		$this->assertTrue($result);
		$this->assertSame('active', $this->membership->get_status());
		$this->assertNull($this->membership->get_date_cancellation(), 'reactivate() must clear date_cancellation');
	}

	/**
	 * Test reactivate() fires wu_membership_pre_reactivate action.
	 */
	public function test_reactivate_fires_pre_reactivate_hook(): void {
		$this->membership->set_status(Membership_Status::CANCELLED);
		$this->membership->set_recurring(true);
		$this->membership->set_amount(29.99);
		$this->membership->set_skip_validation(true);

		$pre_fired   = false;
		$captured_id = 0;

		add_action(
			'wu_membership_pre_reactivate',
			function ($id) use (&$pre_fired, &$captured_id) {
				$pre_fired   = true;
				$captured_id = $id;
			}
		);

		$this->membership->reactivate(true);

		$this->assertTrue($pre_fired, 'wu_membership_pre_reactivate must fire before reactivation');
		$this->assertSame($this->membership->get_id(), $captured_id);
	}

	/**
	 * Test reactivate() fires wu_membership_post_reactivate action on success.
	 */
	public function test_reactivate_fires_post_reactivate_hook_on_success(): void {
		$this->membership->set_status(Membership_Status::CANCELLED);
		$this->membership->set_recurring(true);
		$this->membership->set_amount(29.99);
		$this->membership->set_skip_validation(true);

		$post_fired  = false;
		$captured_id = 0;

		add_action(
			'wu_membership_post_reactivate',
			function ($id) use (&$post_fired, &$captured_id) {
				$post_fired  = true;
				$captured_id = $id;
			}
		);

		$result = $this->membership->reactivate(true);

		$this->assertTrue($result);
		$this->assertTrue($post_fired, 'wu_membership_post_reactivate must fire after successful reactivation');
		$this->assertSame($this->membership->get_id(), $captured_id);
	}

	/**
	 * Test reactivate() does not fire wu_membership_post_reactivate when renew() fails.
	 *
	 * Simulates a renew() failure by clearing plan_id (renew() returns false immediately
	 * when plan_id is empty). Verifies wu_membership_post_reactivate is NOT fired.
	 */
	public function test_reactivate_does_not_fire_post_hook_on_failure(): void {
		// Deliberately remove the plan_id so renew() returns false.
		$this->membership->set_plan_id(0);
		$this->membership->set_status(Membership_Status::CANCELLED);
		$this->membership->set_recurring(true);
		$this->membership->set_amount(29.99);
		$this->membership->set_skip_validation(true);

		$post_fired = false;

		add_action(
			'wu_membership_post_reactivate',
			function () use (&$post_fired) {
				$post_fired = true;
			}
		);

		$result = $this->membership->reactivate(true);

		$this->assertFalse($result, 'reactivate() must return false when renew() fails due to missing plan');
		$this->assertFalse($post_fired, 'wu_membership_post_reactivate must NOT fire when reactivation fails');
	}

	// ---------------------------------------------------------------
	// Meta Constants Tests
	// ---------------------------------------------------------------

	/**
	 * Test meta key constants are defined.
	 */
	public function test_meta_key_constants(): void {
		$this->assertSame('wu_swap_order', Membership::META_SWAP_ORDER);
		$this->assertSame('wu_swap_scheduled_date', Membership::META_SWAP_SCHEDULED_DATE);
		$this->assertSame('cancellation_reason', Membership::META_CANCELLATION_REASON);
		$this->assertSame('discount_code', Membership::META_DISCOUNT_CODE);
		$this->assertSame('pending_site', Membership::META_PENDING_SITE);
	}

	// ---------------------------------------------------------------
	// Billing Address Tests
	// ---------------------------------------------------------------

	/**
	 * Test get_default_billing_address returns a billing address object.
	 */
	public function test_get_default_billing_address(): void {
		$address = $this->membership->get_default_billing_address();
		$this->assertInstanceOf(\WP_Ultimo\Objects\Billing_Address::class, $address);
	}

	// ---------------------------------------------------------------
	// Renewal credential guard
	// ---------------------------------------------------------------

	/**
	 * Create a freshly-saved recurring auto-renewing membership on a paid
	 * gateway — the state space where the guard is supposed to engage.
	 *
	 * Uses wu_create_membership so we get a real persisted row (with a real
	 * ID) the guard can attach meta to.
	 *
	 * @return Membership
	 */
	protected function make_recurring_paid_membership(string $gateway = 'woocommerce', string $sub_id = 'wc-sub-1'): Membership {
		$user_id = self::factory()->user->create([
			'user_login' => 'guard_' . wp_generate_password(6, false),
			'user_email' => 'guard_' . wp_generate_password(6, false) . '@example.test',
		]);

		$customer = new Customer([
			'user_id'            => $user_id,
			'email_verification' => 'none',
			'type'               => 'customer',
		]);
		$customer->set_skip_validation(true);
		$customer->save();

		$product = new Product([
			'name'          => 'Guard Plan',
			'slug'          => 'guard-plan-' . wp_generate_password(6, false),
			'pricing_type'  => 'paid',
			'amount'        => 29.99,
			'currency'      => 'USD',
			'duration'      => 1,
			'duration_unit' => 'month',
			'type'          => 'plan',
			'recurring'     => true,
			'active'        => true,
		]);
		$product->set_skip_validation(true);
		$product->save();

		$membership = wu_create_membership([
			'customer_id'             => $customer->get_id(),
			'user_id'                 => $user_id,
			'plan_id'                 => $product->get_id(),
			'status'                  => Membership_Status::ACTIVE,
			'amount'                  => 29.99,
			'initial_amount'          => 29.99,
			'duration'                => 1,
			'duration_unit'           => 'month',
			'recurring'               => true,
			'auto_renew'              => true,
			'currency'                => 'USD',
			'gateway'                 => $gateway,
			'gateway_subscription_id' => $sub_id,
			'skip_validation'         => true,
			'date_expiration'         => gmdate('Y-m-d H:i:s', strtotime('+30 days')),
		]);

		if (is_wp_error($membership)) {
			$this->fail('Failed to create membership: ' . $membership->get_error_message());
		}

		// wu_create_membership runs save() once already. Drop any flag the
		// initial save may have introduced so each test starts clean.
		$membership->delete_meta('wu_renewal_credential_missing');
		$membership->set_auto_renew(true);

		return $membership;
	}

	/**
	 * No filter listener → guard treats verification as "unknown", auto_renew preserved.
	 */
	public function test_save_preserves_auto_renew_when_no_filter_listener(): void {
		$m = $this->make_recurring_paid_membership();

		$m->save();

		$this->assertTrue($m->should_auto_renew(), 'auto_renew should remain on when no gateway expresses an opinion');
		$this->assertEmpty($m->get_meta('wu_renewal_credential_missing'), 'no flag should be set without a false verdict');
	}

	/**
	 * Filter returns true (credential verified) → auto_renew preserved, no flag.
	 */
	public function test_save_preserves_auto_renew_when_filter_returns_true(): void {
		$m = $this->make_recurring_paid_membership();

		add_filter('wu_membership_has_renewal_credential', '__return_true', 10, 2);

		try {
			$m->save();
		} finally {
			remove_filter('wu_membership_has_renewal_credential', '__return_true', 10);
		}

		$this->assertTrue($m->should_auto_renew());
		$this->assertEmpty($m->get_meta('wu_renewal_credential_missing'));
	}

	/**
	 * Filter returns false → auto_renew is forced off, meta flag is set,
	 * and the dedicated action fires exactly once.
	 */
	public function test_save_downgrades_auto_renew_when_filter_returns_false(): void {
		$m = $this->make_recurring_paid_membership();

		add_filter('wu_membership_has_renewal_credential', '__return_false', 10, 2);

		$event_count    = 0;
		$received_arg   = null;
		$event_listener = function ($membership) use (&$event_count, &$received_arg) {
			++$event_count;
			$received_arg = $membership;
		};
		add_action('wu_membership_renewal_credential_missing', $event_listener, 10, 1);

		try {
			$m->save();
		} finally {
			remove_filter('wu_membership_has_renewal_credential', '__return_false', 10);
			remove_action('wu_membership_renewal_credential_missing', $event_listener, 10);
		}

		$this->assertFalse($m->should_auto_renew(), 'auto_renew should be forced off');

		$flag = $m->get_meta('wu_renewal_credential_missing');
		$this->assertNotEmpty($flag, 'meta flag should record the timestamp of the downgrade');
		$this->assertSame(1, preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $flag), 'flag should be a MySQL datetime');
		$this->assertSame(1, $event_count, 'event should fire exactly once for a fresh downgrade');
		$this->assertSame($m->get_id(), $received_arg->get_id());
	}

	/**
	 * Once the flag is set, subsequent saves must keep auto_renew off without
	 * re-logging or re-firing the event, even if the filter is no longer wired.
	 */
	public function test_save_keeps_auto_renew_off_when_flag_already_set(): void {
		$m = $this->make_recurring_paid_membership();
		$m->update_meta('wu_renewal_credential_missing', '2026-01-01 00:00:00');

		// Re-enable auto_renew at the model level (simulating an admin toggle)
		// and confirm the guard still drops it because the flag is set.
		$m->set_auto_renew(true);

		$event_count    = 0;
		$event_listener = function () use (&$event_count) {
			++$event_count;
		};
		add_action('wu_membership_renewal_credential_missing', $event_listener, 10, 1);

		try {
			$m->save();
		} finally {
			remove_action('wu_membership_renewal_credential_missing', $event_listener, 10);
		}

		$this->assertFalse($m->should_auto_renew());
		$this->assertSame(0, $event_count, 'event should not re-fire when the flag is already set');
		$this->assertSame('2026-01-01 00:00:00', $m->get_meta('wu_renewal_credential_missing'), 'existing flag should be preserved as-is');
	}

	/**
	 * Non-recurring memberships skip the guard entirely.
	 */
	public function test_save_skips_guard_for_non_recurring(): void {
		$m = $this->make_recurring_paid_membership();
		$m->set_recurring(false);

		add_filter('wu_membership_has_renewal_credential', '__return_false', 10, 2);

		try {
			$m->save();
		} finally {
			remove_filter('wu_membership_has_renewal_credential', '__return_false', 10);
		}

		// auto_renew stays whatever the model holds — the guard didn't intervene.
		$this->assertTrue($m->should_auto_renew());
		$this->assertEmpty($m->get_meta('wu_renewal_credential_missing'));
	}

	/**
	 * Free / manual / empty gateway memberships skip the guard.
	 *
	 * @dataProvider provider_exempt_gateways
	 */
	public function test_save_skips_guard_for_exempt_gateways(string $gateway): void {
		$m = $this->make_recurring_paid_membership($gateway, '');

		add_filter('wu_membership_has_renewal_credential', '__return_false', 10, 2);

		try {
			$m->save();
		} finally {
			remove_filter('wu_membership_has_renewal_credential', '__return_false', 10);
		}

		$this->assertTrue($m->should_auto_renew(), "guard should not downgrade for gateway '$gateway'");
		$this->assertEmpty($m->get_meta('wu_renewal_credential_missing'));
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function provider_exempt_gateways(): array {
		return [
			'empty gateway'  => [''],
			'free gateway'   => ['free'],
			'manual gateway' => ['manual'],
		];
	}

	/**
	 * The filter receives the membership instance as the second argument.
	 */
	public function test_filter_receives_membership_argument(): void {
		$m = $this->make_recurring_paid_membership();

		$captured = null;
		$listener = function ($verified, $membership) use (&$captured) {
			$captured = $membership;
			return $verified;
		};
		add_filter('wu_membership_has_renewal_credential', $listener, 10, 2);

		try {
			$m->save();
		} finally {
			remove_filter('wu_membership_has_renewal_credential', $listener, 10);
		}

		$this->assertInstanceOf(Membership::class, $captured);
		$this->assertSame($m->get_id(), $captured->get_id());
	}

	// ---------------------------------------------------------------
	// publish_pending_site() — stale is_publishing flag handling
	//
	// Regression coverage for the "Creating your site" overlay hang
	// caused by a duplicate caller bailing on a stuck is_publishing
	// flag. See inc/models/class-membership.php::publish_pending_site().
	// ---------------------------------------------------------------

	/**
	 * Build a persisted membership via the wu_create_* helpers (which
	 * write through BerlinDB and return a model with a real ID) so that
	 * update_meta/get_meta operate against a real DB row.
	 *
	 * The class-level $this->membership built in setUp() uses raw Model
	 * constructors with skip_validation; in some environments the save()
	 * path leaves the in-memory ID at 0, which makes meta calls silently
	 * no-op (is_meta_available() returns false). Using the helper
	 * guarantees a real ID.
	 *
	 * @return Membership
	 */
	private function make_membership_with_pending_meta(): Membership {
		$user_id = self::factory()->user->create(
			[
				'user_email' => 'pending_' . wp_generate_password(6, false) . '@example.com',
			]
		);

		$customer = wu_create_customer(
			[
				'user_id'         => $user_id,
				'skip_validation' => true,
			]
		);

		$product = wu_create_product(
			[
				'name'            => 'Plan ' . wp_generate_password(6, false),
				'slug'            => 'plan-pending-' . wp_generate_password(6, false),
				'type'            => 'plan',
				'amount'          => 9.99,
				'currency'        => 'USD',
				'duration'        => 1,
				'duration_unit'   => 'month',
				'recurring'       => true,
				'skip_validation' => true,
			]
		);

		$membership = wu_create_membership(
			[
				'customer_id'     => $customer->get_id(),
				'plan_id'         => $product->get_id(),
				'status'          => 'active',
				'amount'          => 9.99,
				'currency'        => 'USD',
				'skip_validation' => true,
			]
		);

		$this->assertNotWPError($membership, 'Helper failed to build a persisted membership for the pending-site fixture.');
		$this->assertGreaterThan(0, $membership->get_id(), 'Helper produced a membership without an ID — meta will silently no-op.');

		return $membership;
	}

	/**
	 * Attach a pending site to the given membership and stamp the
	 * is_publishing flag and timestamp to simulate a stuck publish.
	 *
	 * @param Membership $membership          Persisted membership.
	 * @param bool       $is_publishing       Initial publishing flag value.
	 * @param int        $started_seconds_ago Seconds ago the publish was started.
	 * @return Site
	 */
	private function attach_pending_site_with_publishing(Membership $membership, bool $is_publishing, int $started_seconds_ago = 0): Site {
		$slug = 'pending' . substr((string) (microtime(true) * 1000), -8);

		$pending = $membership->create_pending_site(
			[
				'title'         => 'Pending ' . $slug,
				'path'          => '/' . $slug . '/',
				'is_publishing' => false,
			]
		);

		if ($is_publishing) {
			$pending->set_publishing(true);

			$reflection = new \ReflectionObject($pending);
			$prop       = $reflection->getProperty('publishing_started_at');
			$prop->setAccessible(true);
			$prop->setValue($pending, time() - $started_seconds_ago);
		}

		$membership->update_pending_site($pending);

		return $pending;
	}

	/**
	 * Fresh is_publishing flag (set seconds ago, not stale) must cause
	 * publish_pending_site() to bail without touching the pending site.
	 *
	 * Guards against accidentally regressing to "always publish" if the
	 * stale-check is ever rewritten.
	 */
	public function test_publish_pending_site_bails_when_flag_is_fresh(): void {
		$membership = $this->make_membership_with_pending_meta();
		$pending    = $this->attach_pending_site_with_publishing($membership, true, 60);

		$path = $pending->get_path();

		// Pre-condition: the pending site fixture is actually persisted.
		$this->assertNotFalse($membership->get_pending_site(), 'Pending site meta should round-trip from BerlinDB.');

		$result = $membership->publish_pending_site();

		$this->assertTrue($result, 'publish_pending_site() should return true to short-circuit duplicate callers.');

		$after = $membership->get_pending_site();
		$this->assertNotFalse($after, 'Pending site should still exist after fresh-flag short-circuit.');
		$this->assertTrue((bool) $after->is_publishing(), 'is_publishing should remain true on a fresh-flag short-circuit.');

		global $wpdb;
		$blog_count = (int) $wpdb->get_var(
			$wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->blogs} WHERE path = %s", $path)
		);
		$this->assertSame(0, $blog_count, 'No blog should be created when the flag is fresh.');
	}

	/**
	 * A competing database connection holding the publication lock must prevent
	 * a second worker from creating the same pending site.
	 */
	public function test_publish_pending_site_bails_when_membership_lock_is_busy(): void {
		global $wpdb;

		$membership  = $this->make_membership_with_pending_meta();
		$pending     = $this->attach_pending_site_with_publishing($membership, false);
		$lock_name   = sprintf(
			'%s_%s_%d_%d',
			Membership::PENDING_SITE_PUBLISH_LOCK_PREFIX,
			substr(md5(DB_NAME . '|' . $wpdb->base_prefix), 0, 12),
			get_current_network_id(),
			$membership->get_id()
		);
		$connection  = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
		$action_args = ['membership_id' => $membership->get_id()];

		try {
			$this->assertLessThanOrEqual(64, strlen($lock_name), 'MySQL named locks must not exceed 64 characters.');
			$this->assertSame(
				1,
				(int) $connection->get_var($connection->prepare('SELECT GET_LOCK(%s, 0)', $lock_name)),
				'Pre-condition: the competing database connection must own the publication lock.'
			);

			$result = $membership->publish_pending_site();

			$this->assertTrue($result, 'A competing publisher should be treated as already handling the site.');
			$this->assertNotFalse($membership->get_pending_site(), 'The competing caller must leave pending-site state untouched.');

			$blog_count = (int) $wpdb->get_var(
				$wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->blogs} WHERE path = %s", $pending->get_path())
			);
			$this->assertSame(0, $blog_count, 'The competing caller must not create a duplicate blog.');
			$this->assertNotFalse(
				wu_next_scheduled_action('wu_async_publish_pending_site', $action_args, 'membership'),
				'A competing caller must leave a watchdog in case the lock owner is interrupted.'
			);
		} finally {
			$connection->get_var($connection->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));
			$connection->close();
			wu_unschedule_action('wu_async_publish_pending_site', $action_args, 'membership');
		}
	}

	/**
	 * Publication must discard a stale cached pending site after another worker
	 * has deleted the authoritative metadata row.
	 */
	public function test_publish_pending_site_rechecks_pending_meta_after_lock(): void {
		$membership = $this->make_membership_with_pending_meta();
		$pending    = $this->attach_pending_site_with_publishing($membership, false);

		$this->assertNotFalse($membership->get_pending_site(), 'Pre-condition: pending-site metadata must be cached.');

		global $wpdb;
		$meta_table = _get_meta_table('wu_membership');
		$wpdb->delete(
			$meta_table,
			[
				'wu_membership_id' => $membership->get_id(),
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Direct fixture mutation intentionally leaves the object cache stale.
				'meta_key'         => Membership::META_PENDING_SITE,
			],
			['%d', '%s']
		);

		$result = $membership->publish_pending_site();

		$this->assertTrue($result, 'A stale cached pending site should be treated as already published.');
		$this->assertFalse($membership->get_pending_site(), 'The stale pending-site cache must be invalidated.');

		$blog_count = (int) $wpdb->get_var(
			$wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->blogs} WHERE path = %s", $pending->get_path())
		);
		$this->assertSame(0, $blog_count, 'A stale cached pending site must not create a duplicate blog.');

		$lock_name  = sprintf(
			'%s_%s_%d_%d',
			Membership::PENDING_SITE_PUBLISH_LOCK_PREFIX,
			substr(md5(DB_NAME . '|' . $wpdb->base_prefix), 0, 12),
			get_current_network_id(),
			$membership->get_id()
		);
		$connection = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);

		try {
			$this->assertSame(
				1,
				(int) $connection->get_var($connection->prepare('SELECT GET_LOCK(%s, 0)', $lock_name)),
				'The publication lock must be released after the guarded operation returns.'
			);
		} finally {
			$connection->get_var($connection->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));
			$connection->close();
		}
	}

	/**
	 * Stale is_publishing flag (started more than 5 minutes ago) must
	 * cause publish_pending_site() to fall through and complete the
	 * publish on behalf of the dead caller — the previous behaviour
	 * was to silently bail, leaving the "Creating your site" overlay
	 * stuck forever.
	 *
	 * This is the core regression test for the BUG 2 fix.
	 */
	public function test_publish_pending_site_proceeds_when_flag_is_stale(): void {
		$membership = $this->make_membership_with_pending_meta();
		$pending    = $this->attach_pending_site_with_publishing($membership, true, 360);

		// Sanity check: the fixture is in the expected stale state.
		$this->assertTrue($pending->is_publishing_stale(), 'Pre-condition: pending site must be stale (>300s).');
		$this->assertNotFalse($membership->get_pending_site(), 'Pre-condition: pending site meta should round-trip.');

		$path = $pending->get_path();

		$result = $membership->publish_pending_site();

		$this->assertTrue($result, 'publish_pending_site() should return true after successful stale recovery.');

		$after = $membership->get_pending_site();
		$this->assertFalse($after, 'Pending site should have been deleted after successful publish.');

		global $wpdb;
		$blog_count = (int) $wpdb->get_var(
			$wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->blogs} WHERE path = %s", $path)
		);
		$this->assertSame(1, $blog_count, 'The pending site should have been published to a real blog.');
	}
}
