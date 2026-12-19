<?php
/**
 * Tests for the Limitable trait via the Product model.
 *
 * @package WP_Ultimo\Tests
 */

namespace WP_Ultimo\Models\Traits;

use WP_UnitTestCase;
use WP_Ultimo\Models\Product;
use WP_Ultimo\Objects\Limitations;

/**
 * Test class for the Limitable trait.
 *
 * Uses Product because it implements Limitable and is simpler to instantiate
 * than Site or Membership (no foreign key requirements).
 */
class Limitable_Trait_Test extends WP_UnitTestCase {

	/**
	 * Create a saved product for tests that need persistence.
	 */
	protected function create_saved_product(): Product {

		$product = wu_create_product([
			'name'            => 'Test Plan',
			'slug'            => 'test-plan-' . uniqid(),
			'amount'          => 9.99,
			'duration'        => 1,
			'duration_unit'   => 'month',
			'type'            => 'plan',
			'skip_validation' => true,
		]);

		return $product;
	}

	public function test_get_limitations_returns_limitations_object(): void {

		$product = $this->create_saved_product();

		$limitations = $product->get_limitations(false);

		$this->assertInstanceOf(Limitations::class, $limitations);
	}

	public function test_has_limitations_returns_bool(): void {

		$product = $this->create_saved_product();

		$result = $product->has_limitations();

		$this->assertIsBool($result);
	}

	public function test_has_module_limitation_returns_bool(): void {

		$product = $this->create_saved_product();

		$result = $product->has_module_limitation('plugins');

		$this->assertIsBool($result);
	}

	public function test_limitations_to_merge_returns_array(): void {

		$product = $this->create_saved_product();

		$result = $product->limitations_to_merge();

		$this->assertIsArray($result);
	}

	public function test_get_applicable_product_slugs_returns_array(): void {

		$product = $this->create_saved_product();

		$result = $product->get_applicable_product_slugs();

		$this->assertIsArray($result);
	}

	/**
	 * Creates a plan with sparse limitations (only the sites module set).
	 */
	protected function create_plan_with_sites_limit(int $sites): Product {

		$plan = $this->create_saved_product();

		$plan->update_meta('wu_limitations', [
			'sites' => [
				'enabled' => true,
				'limit'   => $sites,
			],
		]);

		return $plan;
	}

	/**
	 * Creates a saved membership on the given plan.
	 */
	protected function create_membership_on_plan(Product $plan) {

		$user_id = self::factory()->user->create();

		$customer = wu_create_customer(
			[
				'user_id'            => $user_id,
				'email_verification' => 'none',
				'skip_validation'    => true,
			]
		);

		return wu_create_membership(
			[
				'customer_id'     => $customer->get_id(),
				'plan_id'         => $plan->get_id(),
				'status'          => 'active',
				'skip_validation' => true,
			]
		);
	}

	/**
	 * Simulates submitting the membership edit form with the given modules.
	 */
	protected function submit_modules(array $modules): void {

		$_POST['modules']    = $modules;
		$_REQUEST['modules'] = $modules;
	}

	/**
	 * Builds the module values the edit form would display (and re-submit unchanged).
	 *
	 * @param \WP_Ultimo\Models\Membership $membership The membership.
	 */
	protected function get_form_modules($membership): array {

		$effective = $membership->get_limitations();
		$modules   = [];

		foreach (array_keys(Limitations::repository()) as $id) {
			$modules[ $id ] = [
				'enabled' => (int) $effective->{$id}->is_enabled(),
				'limit'   => $effective->{$id}->get_limit(),
			];
		}

		return $modules;
	}

	public function test_saving_unchanged_limits_stores_no_overrides(): void {

		$plan       = $this->create_plan_with_sites_limit(5);
		$membership = $this->create_membership_on_plan($plan);

		$modules = $this->get_form_modules($membership);

		$this->submit_modules($modules);

		$membership->handle_limitations();

		$saved = $membership->meta['wu_limitations'];

		$this->assertArrayNotHasKey('sites', $saved);
		$this->assertArrayNotHasKey('users', $saved);
	}

	public function test_changing_one_limit_stores_only_that_override(): void {

		$plan       = $this->create_plan_with_sites_limit(5);
		$membership = $this->create_membership_on_plan($plan);

		$modules = $this->get_form_modules($membership);

		$modules['sites']['limit'] = 9;

		$this->submit_modules($modules);

		$membership->handle_limitations();

		$saved = $membership->meta['wu_limitations'];

		$this->assertEquals(9, $saved['sites']['limit']);
		$this->assertArrayNotHasKey('users', $saved);
	}

	public function test_unchanged_role_defaults_are_not_stored_as_overrides(): void {

		$plan       = $this->create_plan_with_sites_limit(5);
		$membership = $this->create_membership_on_plan($plan);

		$modules = $this->get_form_modules($membership);

		$modules['users']['limit'] = [
			'subscriber' => [
				'enabled' => true,
				'number'  => '',
			],
			'editor'     => [
				'enabled' => true,
				'number'  => '3',
			],
		];

		$this->submit_modules($modules);

		$membership->handle_limitations();

		$saved = $membership->meta['wu_limitations'];

		$this->assertArrayNotHasKey('subscriber', $saved['users']['limit'] ?? []);
		$this->assertEquals('3', $saved['users']['limit']['editor']['number']);
	}

	public function test_changing_plan_clears_limitation_overrides(): void {

		$plan_a = $this->create_plan_with_sites_limit(5);
		$plan_b = $this->create_plan_with_sites_limit(20);

		$membership = $this->create_membership_on_plan($plan_a);

		$membership->update_meta('wu_limitations', [
			'sites' => [
				'enabled' => true,
				'limit'   => 1,
			],
		]);

		$cart = new \WP_Ultimo\Checkout\Cart(
			[
				'cart_type' => 'upgrade',
				'products'  => [$plan_b->get_id()],
			]
		);

		$membership->swap($cart);

		$this->assertEquals(20, $membership->get_limitations()->sites->get_limit());

		$membership->save();

		$fresh = wu_get_membership($membership->get_id());

		$this->assertEquals(20, $fresh->get_limitations()->sites->get_limit());
	}

	public function test_scheduled_swap_preview_compares_against_new_plan(): void {

		$plan_a = $this->create_plan_with_sites_limit(5);
		$plan_b = $this->create_plan_with_sites_limit(20);

		$membership = $this->create_membership_on_plan($plan_a);

		$cart = new \WP_Ultimo\Checkout\Cart(
			[
				'cart_type' => 'upgrade',
				'products'  => [$plan_b->get_id()],
			]
		);

		$membership->swap($cart);

		$modules = $this->get_form_modules($membership);

		$modules['sites'] = [
			'enabled' => 1,
			'limit'   => 20,
		];

		$this->submit_modules($modules);
		$_REQUEST['preview-swap'] = 1;

		$membership->handle_limitations();

		$this->assertArrayNotHasKey('sites', $membership->meta['wu_limitations']);
	}

	public function test_disabling_sparse_inherited_limit_preserves_override(): void {

		$plan       = $this->create_saved_product();
		$membership = $this->create_membership_on_plan($plan);

		$modules = $this->get_form_modules($membership);

		$modules['sites'] = [
			'enabled' => 0,
			'limit'   => 5,
		];

		$this->submit_modules($modules);

		$membership->handle_limitations();

		$this->assertFalse($membership->meta['wu_limitations']['sites']['enabled']);

		$membership->save();

		$fresh = wu_get_membership($membership->get_id());

		$this->assertFalse($fresh->get_limitations()->sites->is_enabled());
	}

	public function tearDown(): void {

		unset($_POST['modules'], $_REQUEST['modules'], $_REQUEST['preview-swap']);

		$products = Product::get_all();

		if ($products) {
			foreach ($products as $product) {
				if ($product->get_id()) {
					$product->delete();
				}
			}
		}

		parent::tearDown();
	}
}
