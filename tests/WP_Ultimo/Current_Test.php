<?php
/**
 * Unit tests for Current class.
 */

namespace WP_Ultimo;

/**
 * Unit tests for Current class.
 */
class Current_Test extends \WP_UnitTestCase {

	/**
	 * Current instance.
	 *
	 * @var Current
	 */
	protected $current;
	private $request_globals;

	/**
	 * Set up test environment.
	 */
	public function setUp(): void {
		parent::setUp();

		// phpcs:ignore WordPress.Security.NonceVerification -- Preserve synthetic request state for test isolation.
		$this->request_globals = [$_GET, $_POST, $_REQUEST];
		$_GET                  = [];
		$_POST                 = [];
		$_REQUEST              = [];
		set_current_screen('front');

		$this->current = Current::get_instance();
	}

	public function tearDown(): void {
		[$_GET, $_POST, $_REQUEST] = $this->request_globals;
		parent::tearDown();
	}

	/** Checkout preselection must not turn a static front page into the blog index. */
	public function test_static_front_page_with_checkout_query_vars(): void {

		$front_page = self::factory()->post->create(['post_type' => 'page']);
		update_option('show_on_front', 'page');
		update_option('page_on_front', $front_page);

		$this->go_to(
			add_query_arg(
				[
					'products'      => [123],
					'duration'      => 1,
					'duration_unit' => 'month',
				],
				home_url('/')
			)
		);

		$this->assertTrue(is_front_page());
		$this->assertTrue(is_page());
		$this->assertFalse(is_home());
		$this->assertSame($front_page, get_queried_object_id());
		$this->assertSame(['123'], get_query_var('products'));
	}

	/** WordPress also imports public query variables from the native form's POST body. */
	public function test_static_front_page_with_checkout_post_vars(): void {

		$front_page = self::factory()->post->create(['post_type' => 'page']);
		update_option('show_on_front', 'page');
		update_option('page_on_front', $front_page);
		$this->go_to(home_url('/'));

		$_POST = [
			'products'        => [123],
			'checkout_action' => 'wu_checkout',
		];
		try {
			$GLOBALS['wp']->main();

			$this->assertTrue(is_front_page());
			$this->assertTrue(is_page());
			$this->assertFalse(is_home());
			$this->assertSame($front_page, get_queried_object_id());
			$this->assertSame(['123'], get_query_var('products'));
		} finally {
			$_POST = [];
		}
	}

	/** Explicit content routes and unrelated plugin query variables must win. */
	public function test_static_front_page_preserves_other_routes(): void {

		update_option('show_on_front', 'page');
		update_option('page_on_front', self::factory()->post->create(['post_type' => 'page']));

		foreach (['pagename', 'page_id', 'p', 's', 'feed', 'error', 'post_type', 'author', 'other_plugin_route'] as $key) {
			$vars = [
				'products' => [123],
				$key       => 'another-route',
			];
			$this->assertSame($vars, $this->current->preserve_static_front_page($vars), $key);
		}
		$this->assertSame([], $this->current->preserve_static_front_page([]));
	}

	/** A latest-posts homepage remains a blog index even with checkout state. */
	public function test_static_front_page_does_not_override_posts_homepage(): void {

		update_option('show_on_front', 'posts');
		$this->go_to(add_query_arg('products', [123], home_url('/')));

		$this->assertTrue(is_home());
		$this->assertTrue(is_front_page());
		$this->assertFalse(is_page());
		$this->assertSame(['123'], get_query_var('products'));
	}

	/** Preserve the complete parameter set and WordPress's multipage correction. */
	public function test_static_front_page_retains_parameters_and_pagination(): void {

		$front_page = self::factory()->post->create(['post_type' => 'page']);
		update_option('show_on_front', 'page');
		update_option('page_on_front', $front_page);

		$vars = array_fill_keys($this->current->add_query_vars([]), 'value');

		$vars['pagename'] = '';
		$vars['embed']    = 'true';
		$vars['paged']    = 2;

		$expected = $vars;

		$expected['page_id'] = $front_page;
		$expected['page']    = 2;

		$this->assertSame($expected, $this->current->preserve_static_front_page($vars));
		update_option('page_on_front', 0);
		$this->assertSame($vars, $this->current->preserve_static_front_page($vars));
	}

	/** The early request filter must leave paged available when WordPress computes flags. */
	public function test_static_front_page_keeps_is_paged_flag(): void {

		$front_page = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_content' => 'First page<!--nextpage-->Second page',
			]
		);
		update_option('show_on_front', 'page');
		update_option('page_on_front', $front_page);
		$this->go_to(
			add_query_arg(
				[
					'products' => [123],
					'paged'    => 2,
				],
				home_url('/')
			)
		);

		$this->assertTrue(is_paged());
		$this->assertTrue(is_front_page());
		$this->assertTrue(is_page());
		$this->assertSame($front_page, get_queried_object_id());
		$this->assertSame(2, (int) get_query_var('page'));
		$this->assertSame(['123'], get_query_var('products'));
	}

	/**
	 * Test that load_currents skips re-run on admin when site is already set.
	 */
	public function test_load_currents_skips_rerun_in_admin(): void {

		set_current_screen('dashboard');

		// Create a site object and pre-set it to simulate the init run.
		$site = wu_get_current_site();
		$this->current->set_site($site);

		// Confirm init has already fired (it has in test bootstrap).
		$this->assertGreaterThan(0, did_action('init'), 'init should have fired.');

		// Record the site before calling load_currents again.
		$site_before = $this->current->get_site();

		// Call load_currents again — this simulates the wp hook re-run.
		$this->current->load_currents();

		// Site should be the same object — the early return skipped re-processing.
		$this->assertSame(
			$site_before,
			$this->current->get_site(),
			'load_currents should skip re-run on admin when site is already set.'
		);
	}

	/**
	 * Test that load_currents runs fully on frontend even when site is set.
	 */
	public function test_load_currents_runs_on_frontend(): void {

		set_current_screen('front');

		// Pre-set a site to simulate the init run.
		$site = wu_get_current_site();
		$this->current->set_site($site);

		// On frontend, load_currents should NOT early-return —
		// it needs to check for query var overrides.
		// We verify by checking it doesn't throw and completes.
		$this->current->load_currents();

		// The site should still be set (may be same or updated from URL params).
		$this->assertNotNull(
			$this->current->get_site(),
			'load_currents should complete on frontend and site should remain set.'
		);
	}

	/**
	 * Test that load_currents runs on the first call (init hook).
	 */
	public function test_load_currents_runs_on_first_init_call(): void {

		set_current_screen('dashboard');

		// Clear the site to simulate a fresh state.
		$this->current->set_site(null);

		// With site = null, the guard should NOT trigger even in admin,
		// because the condition requires $this->site to be truthy.
		$this->current->load_currents();

		// After the first run the site should be populated (admin branch calls wu_get_current_site).
		$this->assertNotNull(
			$this->current->get_site(),
			'First load_currents call should populate the site even in admin.'
		);
	}

	/**
	 * Test that set_site and get_site work correctly.
	 */
	public function test_set_and_get_site(): void {

		$site = wu_get_current_site();
		$this->current->set_site($site);

		$this->assertSame($site, $this->current->get_site());
	}

	/**
	 * Test that set_customer and get_customer work correctly.
	 */
	public function test_set_and_get_customer(): void {

		$this->current->set_customer(null);
		$this->assertNull($this->current->get_customer());

		$user_id  = $this->factory()->user->create(['role' => 'subscriber']);
		$customer = wu_create_customer(
			[
				'user_id'       => $user_id,
				'email_address' => 'current-test@example.com',
			]
		);

		$this->current->set_customer($customer);
		$this->assertSame($customer, $this->current->get_customer());
	}

	/**
	 * Test that set_membership and get_membership work correctly.
	 */
	public function test_set_and_get_membership(): void {

		$this->current->set_membership(false);
		$this->assertFalse($this->current->get_membership());
	}

	/**
	 * Test that accessors lazy-load currents when read before the init hook cache is populated.
	 */
	public function test_accessors_lazy_load_currents(): void {

		$user_id = $this->factory()->user->create(['role' => 'subscriber']);

		$customer = wu_create_customer(
			[
				'user_id'       => $user_id,
				'email_address' => 'current-lazy-load@example.com',
			]
		);

		$product = wu_create_product(
			[
				'name'          => 'Current Lazy Load Product',
				'slug'          => 'current-lazy-load-product-' . wp_rand(),
				'type'          => 'plan',
				'amount'        => 10,
				'duration'      => 1,
				'duration_unit' => 'month',
				'pricing_type'  => 'paid',
			]
		);

		$membership = wu_create_membership(
			[
				'customer_id'     => $customer->get_id(),
				'plan_id'         => $product->get_id(),
				'status'          => \WP_Ultimo\Database\Memberships\Membership_Status::ACTIVE,
				'amount'          => 10,
				'currency'        => 'USD',
				'skip_validation' => true,
			]
		);

		wp_set_current_user($user_id);

		$this->current->set_site(null);
		$this->current->set_customer(null);
		$this->current->set_membership(null);
		$this->set_loaded_state(false);

		$this->assertSame($customer->get_id(), $this->current->get_customer()->get_id());
		$this->assertSame($membership->get_id(), $this->current->get_membership()->get_id());
	}

	/**
	 * Sets the protected loaded flag for lazy-load tests.
	 *
	 * @param bool $loaded Whether the current cache should be marked loaded.
	 */
	protected function set_loaded_state($loaded): void {

		$property = new \ReflectionProperty(Current::class, 'loaded');
		$property->setAccessible(true);
		$property->setValue($this->current, $loaded);
	}

	/**
	 * Regression test for the wu-ajax `plugins_loaded` fatal.
	 *
	 * The light-ajax pipeline (`Light_Ajax::process_light_ajax`) dispatches
	 * `wu_ajax_*` handlers at `plugins_loaded` priority 20. The handler for
	 * `wu_switch_template` calls `Site::is_customer_allowed()`, which (after
	 * the lazy-load entry from PR #1118) calls `Current::load_currents()`
	 * before the `wp` action has fired. At that point the global
	 * `$wp_query` is null, and any `get_query_var()` call inside
	 * `load_currents()` throws `Call to a member function get() on null`
	 * on PHP 8+ — surfacing in the customer-panel template-switching UI as
	 * a generic "A network error occurred" banner because the AJAX call
	 * died with a 500 instead of returning JSON.
	 *
	 * This test temporarily nulls `$GLOBALS['wp_query']` to simulate the
	 * early-call condition, then asserts `load_currents()` runs to
	 * completion without fataling. The hash-override branches must be
	 * skipped via the `$query_vars_ready` guard so the lazy-load can
	 * still populate the customer/membership fields.
	 */
	public function test_load_currents_survives_when_wp_query_is_null(): void {

		set_current_screen('front');

		$user_id = $this->factory()->user->create(['role' => 'subscriber']);

		wu_create_customer(
			[
				'user_id'       => $user_id,
				'email_address' => 'current-no-wp-query@example.com',
			]
		);

		wp_set_current_user($user_id);

		$this->current->set_site(null);
		$this->current->set_customer(null);
		$this->current->set_membership(null);
		$this->set_loaded_state(false);

		// Save and null out the global wp_query to simulate the
		// plugins_loaded entry path where it has not yet been set up.
		$saved_wp_query      = $GLOBALS['wp_query'] ?? null;
		$GLOBALS['wp_query'] = null;

		try {
			$this->current->load_currents();

			// Sanity assertion — if get_query_var() had been called we
			// would have fataled before reaching this line.
			$this->assertTrue(true, 'load_currents survived a null $wp_query.');
		} finally {
			$GLOBALS['wp_query'] = $saved_wp_query;
		}
	}

	/**
	 * Test param_key returns expected defaults.
	 */
	public function test_param_key_returns_defaults(): void {

		$this->assertEquals('site', Current::param_key('site'));
		$this->assertEquals('customer', Current::param_key('customer'));
		$this->assertEquals('membership', Current::param_key('membership'));
	}

	/**
	 * Test param_key falls back to the type string for unknown types.
	 */
	public function test_param_key_falls_back_for_unknown_type(): void {

		$this->assertEquals('unknown', Current::param_key('unknown'));
	}

	/** In-page selectors must not follow integrations that redirect the manage URL. */
	public function test_get_context_url_ignores_the_manage_url_filter(): void {

		$this->set_permalink_structure('/%postname%/');

		$page_id = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'account',
			]
		);
		$hash    = \WP_Ultimo\Helpers\Hash::encode(7, 'site');
		$filter  = static fn() => 'https://integration.example/dashboard';

		$this->go_to(get_permalink($page_id));

		add_filter('wu_current_site_get_manage_url', $filter);

		$this->assertSame('https://integration.example/dashboard', Current::get_manage_url(7, 'site'));
		$this->assertSame(home_url('/account/site/' . $hash), Current::get_context_url(7, 'site'));

		remove_filter('wu_current_site_get_manage_url', $filter);

		$this->assertSame(home_url('/account/site/' . $hash), Current::get_manage_url(7, 'site'));
	}

	/** The pretty form cannot route from the home path, so a static front page uses the plain form. */
	public function test_get_context_url_uses_the_plain_form_on_a_static_front_page(): void {

		$this->set_permalink_structure('/%postname%/');

		$front_page = self::factory()->post->create(['post_type' => 'page']);
		$hash       = \WP_Ultimo\Helpers\Hash::encode(7, 'site');

		update_option('show_on_front', 'page');
		update_option('page_on_front', $front_page);

		$this->go_to(home_url('/'));

		$this->assertSame(home_url('/') . '?site=' . $hash, Current::get_context_url(7, 'site'));
	}

	/** A subdirectory install's home path counts as the home path too. */
	public function test_get_context_url_treats_a_subdirectory_home_as_the_home_path(): void {

		$this->set_permalink_structure('/%postname%/');

		add_filter('pre_option_home', static fn() => 'http://example.org/sub');

		$this->go_to('/sub/');

		$hash = \WP_Ultimo\Helpers\Hash::encode(7, 'site');

		$this->assertSame('http://example.org/sub/?site=' . $hash, Current::get_context_url(7, 'site'));
	}

	/**
	 * Test load_currents skips re-run during AJAX in admin.
	 */
	public function test_load_currents_skips_rerun_during_ajax(): void {

		set_current_screen('front');

		// Simulate AJAX context.
		add_filter('wp_doing_ajax', '__return_true');

		$site = wu_get_current_site();
		$this->current->set_site($site);

		$site_before = $this->current->get_site();

		$this->current->load_currents();

		$this->assertSame(
			$site_before,
			$this->current->get_site(),
			'load_currents should skip re-run during AJAX when site is already set.'
		);

		remove_filter('wp_doing_ajax', '__return_true');
	}

	/** URL-selected account objects require the real owner's authentication. */
	public function test_request_context_requires_ownership(): void {

		$saved_current = clone $this->current;
		$saved_user_id = get_current_user_id();
		$saved_hash    = get_query_var('site_hash', '');
		$admin_id      = 0;

		try {
			$owner_id    = self::factory()->user->create(['role' => 'subscriber']);
			$stranger_id = self::factory()->user->create(['role' => 'subscriber']);
			$admin_id    = self::factory()->user->create(['role' => 'administrator']);
			$customer    = wu_create_customer(['user_id' => $owner_id]);
			$stranger    = wu_create_customer(['user_id' => $stranger_id]);
			$this->assertNotWPError($customer);
			$this->assertNotWPError($stranger);

			$membership = wu_create_membership(
				[
					'customer_id'     => $customer->get_id(),
					'status'          => 'active',
					'skip_validation' => true,
				]
			);
			$this->assertNotWPError($membership);

			$site = wu_get_site(self::factory()->blog->create(['user_id' => $owner_id]));
			$site->set_type('customer_owned');
			$site->set_customer_id($customer->get_id());
			$site->set_membership_id($membership->get_id());
			$this->assertNotWPError($site->save());

			$this->go_to(home_url('/'));
			set_current_screen('front');
			grant_super_admin($admin_id);

			foreach ([$owner_id, $stranger_id, 0, $admin_id] as $viewer_id) {
				wp_set_current_user($viewer_id);

				foreach (['membership', 'site', 'pretty_site', 'customer', 'spoofed_customer'] as $context_type) {
					$_GET     = [];
					$_REQUEST = [];
					set_query_var('site_hash', '');

					if ('pretty_site' === $context_type) {
						set_query_var('site_hash', $site->get_hash());
					} elseif ('spoofed_customer' === $context_type) {
						$_GET = [
							'customer'   => $customer->get_id(),
							'membership' => $membership->get_hash(),
						];
					} else {
						$values = [
							'membership' => $membership->get_hash(),
							'site'       => $site->get_hash(),
							'customer'   => $customer->get_id(),
						];
						$_GET   = [$context_type => $values[$context_type]];
					}

					// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Synthetic request selection; ownership is the boundary under test.
					$_REQUEST = $_GET;
					$this->current->load_currents();

					if (in_array($viewer_id, [$owner_id, $admin_id], true)) {
						$this->assertSame($membership->get_id(), $this->current->get_membership()->get_id(), $context_type);
					} else {
						$this->assertFalse($this->current->get_membership(), $context_type);
						$this->assertFalse($this->current->get_customer(), $context_type);
						$this->assertFalse($this->current->get_site(), $context_type);
						$this->assertFalse($this->current->is_site_set_via_request());
						$this->assertFalse($this->current->is_membership_set_via_request());
					}
				}
			}
		} finally {
			if ($admin_id) {
				revoke_super_admin($admin_id);
			}

			set_query_var('site_hash', $saved_hash);
			wp_set_current_user($saved_user_id);

			// Do not leave the final synthetic membership in the shared singleton.
			foreach ((new \ReflectionClass(Current::class))->getProperties() as $property) {
				if ( ! $property->isStatic()) {
					$property->setAccessible(true);
					$property->setValue($this->current, $property->getValue($saved_current));
				}
			}
		}
	}

	/**
	 * Builds an unsaved membership for the default-membership tests.
	 *
	 * @param string $status  Membership status.
	 * @param int    $plan_id Plan ID.
	 * @return \WP_Ultimo\Models\Membership
	 */
	private function make_membership(string $status, int $plan_id): \WP_Ultimo\Models\Membership {

		$membership = new \WP_Ultimo\Models\Membership();
		$membership->set_status($status);
		$membership->set_plan_id($plan_id);

		return $membership;
	}

	/**
	 * Calls the protected default-membership picker.
	 *
	 * @param array $memberships Memberships to choose from.
	 * @return mixed
	 */
	private function pick_default_membership(array $memberships) {

		$method = new \ReflectionMethod(Current::class, 'get_default_membership');
		$method->setAccessible(true);

		return $method->invoke($this->current, $memberships);
	}

	/**
	 * A pending add-on membership must not hide the active plan membership (GH#2275).
	 */
	public function test_default_membership_prefers_active_plan_over_pending_addon(): void {

		$pending = $this->make_membership('pending', 0);
		$plan    = $this->make_membership('active', 7);

		$this->assertSame($plan, $this->pick_default_membership([$pending, $plan]));
	}

	/**
	 * A trialing membership with a plan is also preferred over a pending one.
	 */
	public function test_default_membership_accepts_trialing_plan(): void {

		$pending  = $this->make_membership('pending', 3);
		$trialing = $this->make_membership('trialing', 7);

		$this->assertSame($trialing, $this->pick_default_membership([$pending, $trialing]));
	}

	/**
	 * With no active plan membership, the first membership is still used.
	 */
	public function test_default_membership_falls_back_to_first(): void {

		$pending   = $this->make_membership('pending', 0);
		$cancelled = $this->make_membership('cancelled', 7);

		$this->assertSame($pending, $this->pick_default_membership([$pending, $cancelled]));
		$this->assertFalse($this->pick_default_membership([]));
	}
}
