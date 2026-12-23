<?php
/**
 * Tests for recurring add-ons bought on a membership that already has a Stripe subscription.
 *
 * @package WP_Ultimo\Tests
 */

namespace WP_Ultimo\Gateways;

use WP_Ultimo\Checkout\Cart;
use WP_Ultimo\Models\Membership;
use WP_UnitTestCase;

/**
 * Test class for Base_Stripe_Gateway::is_addon_billed_on_plan_subscription().
 */
class Stripe_Addon_Plan_Subscription_Test extends WP_UnitTestCase {

	/**
	 * Calls the protected helper.
	 *
	 * @param string $cart_type       Cart type.
	 * @param string $gateway         Membership gateway.
	 * @param string $subscription_id Membership gateway subscription ID.
	 * @return bool
	 */
	private function billed_on_plan_subscription(string $cart_type, string $gateway, string $subscription_id): bool {

		$cart = $this->getMockBuilder(Cart::class)
			->disableOriginalConstructor()
			->onlyMethods(['get_cart_type'])
			->getMock();

		$cart->method('get_cart_type')->willReturn($cart_type);

		$membership = new Membership();
		$membership->set_gateway($gateway);
		$membership->set_gateway_subscription_id($subscription_id);

		$method = new \ReflectionMethod(Stripe_Gateway::class, 'is_addon_billed_on_plan_subscription');
		$method->setAccessible(true);

		return $method->invoke(new Stripe_Gateway(), $cart, $membership);
	}

	/**
	 * An add-on on a membership with a Stripe subscription is billed on that subscription.
	 */
	public function test_addon_with_plan_subscription_uses_it(): void {

		$this->assertTrue($this->billed_on_plan_subscription('addon', 'stripe', 'sub_plan'));
		$this->assertTrue($this->billed_on_plan_subscription('addon', 'stripe-checkout', 'sub_plan'));
	}

	/**
	 * Without a stored Stripe subscription the add-on needs its own.
	 */
	public function test_addon_without_plan_subscription_needs_its_own(): void {

		$this->assertFalse($this->billed_on_plan_subscription('addon', 'stripe', ''));
		$this->assertFalse($this->billed_on_plan_subscription('addon', 'manual', 'sub_plan'));
	}

	/**
	 * Other cart types keep creating their own subscription.
	 */
	public function test_other_cart_types_are_not_affected(): void {

		foreach (['new', 'upgrade', 'downgrade', 'retry', 'reactivation'] as $type) {
			$this->assertFalse($this->billed_on_plan_subscription($type, 'stripe', 'sub_plan'), $type);
		}
	}
}
