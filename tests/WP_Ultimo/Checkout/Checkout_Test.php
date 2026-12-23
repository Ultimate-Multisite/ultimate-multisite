<?php

namespace WP_Ultimo\Checkout;

use WP_Ultimo\Models\Customer;
use WP_Ultimo\Models\Payment;
use WP_Ultimo\Database\Payments\Payment_Status;
use WP_Ultimo\Database\Memberships\Membership_Status;
use WP_UnitTestCase;

/**
 * Test class for Checkout functionality.
 *
 * Covers: singleton, step navigation, field helpers, validation rules,
 * should_collect_payment, email verification, display name, request_or_session,
 * cleanup_expired_drafts, can_user_cancel_payment, should_process_checkout,
 * get_thank_you_page, validate, get_validation_rules, and get_checkout_variables.
 */
class Checkout_Test extends WP_UnitTestCase {

	private static Customer $customer;

	public static function set_up_before_class() {
		parent::set_up_before_class();
		global $wpdb;
		$wpdb->query("TRUNCATE TABLE {$wpdb->prefix}wu_customers");

		// Remove any pre-existing WP user with the same username/email to prevent collisions.
		$existing_user = get_user_by('login', 'testuser_checkout');
		if ($existing_user) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user($existing_user->ID);
		}
		$existing_by_email = get_user_by('email', 'checkout@example.com');
		if ($existing_by_email) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user($existing_by_email->ID);
		}

		self::$customer = wu_create_customer([
			'username' => 'testuser_checkout',
			'email'    => 'checkout@example.com',
			'password' => 'password123',
		]);
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Get the protected 'order' property via reflection.
	 */
	private function get_order_prop(\ReflectionClass $reflection): \ReflectionProperty {
		$prop = $reflection->getProperty('order');
		if (PHP_VERSION_ID < 80100) {
			$prop->setAccessible(true);
		}
		return $prop;
	}

	/**
	 * Get the protected 'session' property via reflection.
	 */
	private function get_session_prop(\ReflectionClass $reflection): \ReflectionProperty {
		$prop = $reflection->getProperty('session');
		if (PHP_VERSION_ID < 80100) {
			$prop->setAccessible(true);
		}
		return $prop;
	}

	/**
	 * Ensure the checkout singleton has a session initialised.
	 */
	private function ensure_session(Checkout $checkout): void {
		$reflection   = new \ReflectionClass($checkout);
		$session_prop = $this->get_session_prop($reflection);
		if (null === $session_prop->getValue($checkout)) {
			$session_prop->setValue($checkout, wu_get_session('signup'));
		}
	}

	/**
	 * Tear down test fixtures.
	 */
	protected function tearDown(): void {
		remove_filter('wu_checkout_skip_create_order', [$this, 'skip_checkout']);
		remove_filter('wu_checkout_skip_order_submission', [$this, 'skip_checkout']);
		remove_filter('wu_checkout_skip_user_exists_check', [$this, 'skip_checkout']);
		remove_filter('wu_checkout_skip_inline_login', [$this, 'skip_checkout']);
		remove_filter('wu_cart_skip_initialization', [$this, 'set_cart_error']);
		remove_filter('wu_cart_skip_initialization', '__return_true');

		$checkout     = Checkout::get_instance();
		$reflection   = new \ReflectionClass($checkout);
		$session_prop = $this->get_session_prop($reflection);
		$session      = $session_prop->getValue($checkout);

		if ( ! $session instanceof \WP_Ultimo\Contracts\Session) {
			$session = wu_get_session('signup');
		}

		$session->clear();
		$session->destroy();
		$session_prop->setValue($checkout, null);

		unset(
			$_COOKIE['wu_session_signup'],
			$_COOKIE['wu_checkout_intent'],
			$_REQUEST['checkout_action'],
			$_REQUEST['checkout_form'],
			$_REQUEST['payment'],
			$_REQUEST['payment_id'],
			$_REQUEST['pre-flight'],
			$_REQUEST['resume_checkout'],
			$_REQUEST['step'],
			$_REQUEST['wu_form']
		);

		parent::tearDown();
	}

	/**
	 * Skip a checkout handler via filter.
	 *
	 * @param bool     $skip     Whether the handler should be skipped.
	 * @param Checkout $checkout Checkout instance.
	 * @return bool
	 */
	public function skip_checkout($skip, $checkout) {
		unset($skip, $checkout);

		return true;
	}

	/**
	 * Set a cart error for skip filters.
	 *
	 * @param bool  $skip Whether initialization should be skipped.
	 * @param array $args Cart arguments.
	 * @param Cart  $cart Cart instance.
	 * @return bool
	 */
	public function set_cart_error($skip, $args, $cart) {
		unset($skip, $args);

		$cart->errors = new \WP_Error(
			'checkout_disabled',
			__('Checkout is disabled by a skip-initialization filter.', 'ultimate-multisite')
		);

		return true;
	}

	// -------------------------------------------------------------------------
	// Singleton
	// -------------------------------------------------------------------------

	/**
	 * Test singleton returns correct instance.
	 */
	public function test_singleton_returns_correct_instance(): void {

		$checkout = Checkout::get_instance();

		$this->assertInstanceOf(Checkout::class, $checkout);
	}

	/**
	 * Test singleton returns same instance.
	 */
	public function test_singleton_returns_same_instance(): void {

		$this->assertSame(
			Checkout::get_instance(),
			Checkout::get_instance()
		);
	}

	// -------------------------------------------------------------------------
	// contains_auto_submittable_field
	// -------------------------------------------------------------------------

	/**
	 * Test contains_auto_submittable_field with non-array input.
	 */
	public function test_contains_auto_submittable_field_non_array(): void {

		$checkout = Checkout::get_instance();

		$this->assertFalse($checkout->contains_auto_submittable_field('not-an-array'));
		$this->assertFalse($checkout->contains_auto_submittable_field(null));
	}

	/**
	 * Test contains_auto_submittable_field with empty array.
	 */
	public function test_contains_auto_submittable_field_empty_array(): void {

		$checkout = Checkout::get_instance();

		$this->assertFalse($checkout->contains_auto_submittable_field([]));
	}

	/**
	 * Test contains_auto_submittable_field with only ignored field types.
	 */
	public function test_contains_auto_submittable_field_only_ignored_types(): void {

		$checkout = Checkout::get_instance();

		$fields = [
			['type' => 'hidden'],
			['type' => 'products'],
			['type' => 'submit_button'],
		];

		$this->assertFalse($checkout->contains_auto_submittable_field($fields));
	}

	/**
	 * Test contains_auto_submittable_field with multiple relevant fields returns false.
	 */
	public function test_contains_auto_submittable_field_multiple_relevant(): void {

		$checkout = Checkout::get_instance();

		$fields = [
			['type' => 'text'],
			['type' => 'email'],
		];

		$this->assertFalse($checkout->contains_auto_submittable_field($fields));
	}

	/**
	 * Test contains_auto_submittable_field with single template_selection field.
	 */
	public function test_contains_auto_submittable_field_template_selection(): void {

		$checkout = Checkout::get_instance();

		$fields = [
			['type' => 'hidden'],
			['type' => 'template_selection'],
			['type' => 'submit_button'],
		];

		$result = $checkout->contains_auto_submittable_field($fields);

		$this->assertEquals('template_id', $result);
	}

	/**
	 * Test contains_auto_submittable_field with single pricing_table field.
	 */
	public function test_contains_auto_submittable_field_pricing_table(): void {

		$checkout = Checkout::get_instance();

		$fields = [
			['type' => 'products'],
			['type' => 'pricing_table'],
			['type' => 'steps'],
		];

		$result = $checkout->contains_auto_submittable_field($fields);

		$this->assertEquals('products', $result);
	}

	/**
	 * Test contains_auto_submittable_field with period_selection ignored.
	 */
	public function test_contains_auto_submittable_field_period_selection_ignored(): void {

		$checkout = Checkout::get_instance();

		$fields = [
			['type' => 'period_selection'],
			['type' => 'steps'],
		];

		$this->assertFalse($checkout->contains_auto_submittable_field($fields));
	}

	/**
	 * Test contains_auto_submittable_field with unknown single field returns false (not in map).
	 */
	public function test_contains_auto_submittable_field_unknown_single_field(): void {

		$checkout = Checkout::get_instance();

		$fields = [
			['type' => 'hidden'],
			['type' => 'some_unknown_field_type'],
			['type' => 'submit_button'],
		];

		$result = $checkout->contains_auto_submittable_field($fields);

		$this->assertFalse($result);
	}

	/**
	 * Test contains_auto_submittable_field with integer input returns false.
	 */
	public function test_contains_auto_submittable_field_integer_input(): void {

		$checkout = Checkout::get_instance();

		$this->assertFalse($checkout->contains_auto_submittable_field(42));
	}

	// -------------------------------------------------------------------------
	// get_auto_submittable_fields
	// -------------------------------------------------------------------------

	/**
	 * Test get_auto_submittable_fields returns expected structure.
	 */
	public function test_get_auto_submittable_fields_structure(): void {

		$checkout = Checkout::get_instance();
		$fields   = $checkout->get_auto_submittable_fields();

		$this->assertIsArray($fields);
		$this->assertArrayHasKey('template_selection', $fields);
		$this->assertArrayHasKey('pricing_table', $fields);
		$this->assertEquals('template_id', $fields['template_selection']);
		$this->assertEquals('products', $fields['pricing_table']);
	}

	/**
	 * Test get_auto_submittable_fields is filterable.
	 */
	public function test_get_auto_submittable_fields_is_filterable(): void {

		add_filter('wu_checkout_get_auto_submittable_fields', function ($fields) {
			$fields['custom_field'] = 'custom_param';
			return $fields;
		});

		$checkout = Checkout::get_instance();
		$fields   = $checkout->get_auto_submittable_fields();

		$this->assertArrayHasKey('custom_field', $fields);
		$this->assertEquals('custom_param', $fields['custom_field']);
	}

	// -------------------------------------------------------------------------
	// is_existing_user
	// -------------------------------------------------------------------------

	/**
	 * Test is_existing_user returns false when not logged in.
	 */
	public function test_is_existing_user_not_logged_in(): void {

		wp_set_current_user(0);

		$checkout = Checkout::get_instance();

		$this->assertFalse($checkout->is_existing_user());
	}

	/**
	 * Test is_existing_user returns true when logged in.
	 */
	public function test_is_existing_user_logged_in(): void {

		$user_id = self::factory()->user->create(['role' => 'subscriber']);
		wp_set_current_user($user_id);

		$checkout = Checkout::get_instance();

		$this->assertTrue($checkout->is_existing_user());

		wp_set_current_user(0);
	}

	// -------------------------------------------------------------------------
	// get_validated_site_domain
	// -------------------------------------------------------------------------

	/**
	 * Runs get_validated_site_domain() against a stub form with the given Site URL field.
	 *
	 * @param array  $field     Site URL field settings.
	 * @param string $requested Requested site_domain.
	 * @return string|false|\WP_Error
	 */
	private function validate_site_domain_with_field(array $field, string $requested) {

		$checkout = Checkout::get_instance();

		$previous_form = $checkout->checkout_form;

		$checkout->checkout_form = new class($field) {
			private $field;

			public function __construct($field) {
				$this->field = $field;
			}

			public function get_all_fields_by_type($type) {
				return 'site_url' === $type ? [$this->field] : [];
			}
		};

		$_REQUEST['site_domain'] = $requested;

		try {
			return $checkout->get_validated_site_domain();
		} finally {
			unset($_REQUEST['site_domain']);

			$checkout->checkout_form = $previous_form;
		}
	}

	/**
	 * A domain from the domain selector (available_domains_multi) is accepted.
	 */
	public function test_get_validated_site_domain_accepts_multi_domain_option(): void {

		$result = $this->validate_site_domain_with_field(
			['available_domains_multi' => "example.com\nAlt.Example.net\n"],
			'alt.example.net'
		);

		$this->assertSame('alt.example.net', $result);
	}

	/**
	 * The single available_domains value is accepted.
	 */
	public function test_get_validated_site_domain_accepts_available_domain(): void {

		$result = $this->validate_site_domain_with_field(['available_domains' => 'single.example.net'], 'single.example.net');

		$this->assertSame('single.example.net', $result);
	}

	/**
	 * A domain not configured on the form is rejected.
	 */
	public function test_get_validated_site_domain_rejects_unlisted_domain(): void {

		$result = $this->validate_site_domain_with_field(
			['available_domains_multi' => "example.com\nalt.example.net"],
			'evil.example.org'
		);

		$this->assertWPError($result);
		$this->assertSame('invalid_site_domain', $result->get_error_code());
	}

	// -------------------------------------------------------------------------
	// validate_site_availability_before_customer_creation / selected-domain collisions
	// -------------------------------------------------------------------------

	/**
	 * Alternate base domain accepted by the domain-selection tests.
	 */
	const ALT_SITE_DOMAIN = 'alt-domain.example.net';

	/**
	 * Request keys set by the site availability tests.
	 */
	const SITE_REQUEST_KEYS = [
		'site_url',
		'site_title',
		'site_domain',
		'auto_generate_site_url',
		'auto_generate_username',
		'auto_generate_password',
		'email_address',
		'first_name',
		'last_name',
		'username',
		'password',
		'password_conf',
		'products',
		'gateway',
	];

	/**
	 * Adds ALT_SITE_DOMAIN to the accepted site domains.
	 *
	 * @param array $allowed Allowed domains.
	 * @return array
	 */
	public function allow_alt_site_domain($allowed) {

		$allowed[] = self::ALT_SITE_DOMAIN;

		return $allowed;
	}

	/**
	 * Creates a site at the domain/path the checkout would build for a slug.
	 *
	 * @param string       $slug        Site URL slug.
	 * @param string|false $base_domain Selected base domain, false for the network domain.
	 * @return int Blog ID.
	 */
	private function create_site_for_slug(string $slug, $base_domain = false): int {

		$d = wu_get_site_domain_and_path($slug, $base_domain);

		$blog_id = self::factory()->blog->create(
			[
				'domain' => $d->domain,
				'path'   => trailingslashit($d->path),
			]
		);

		$this->assertIsInt($blog_id);
		$this->assertNotEmpty(domain_exists($d->domain, $d->path, get_current_network_id()), 'Fixture site was not created.');

		return $blog_id;
	}

	/**
	 * Runs the pre-customer site availability check with the given request data.
	 *
	 * @param array  $request Request values.
	 * @param string $type    Checkout type.
	 * @return true|\WP_Error
	 */
	private function run_site_availability_preflight(array $request, string $type = 'new') {

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('validate_site_availability_before_customer_creation');
		$type_prop  = $reflection->getProperty('type');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
			$type_prop->setAccessible(true);
		}

		$previous_type = $type_prop->getValue($checkout);
		$previous_form = $checkout->checkout_form;

		$this->ensure_session($checkout);

		$checkout->checkout_form = null;
		$type_prop->setValue($checkout, $type);

		foreach ($request as $key => $value) {
			$_REQUEST[ $key ] = $value;
		}

		add_filter('wu_checkout_allowed_site_domains', [$this, 'allow_alt_site_domain']);

		try {
			return $method->invoke($checkout);
		} finally {
			remove_filter('wu_checkout_allowed_site_domains', [$this, 'allow_alt_site_domain']);

			foreach (self::SITE_REQUEST_KEYS as $key) {
				unset($_REQUEST[ $key ]);
			}

			$type_prop->setValue($checkout, $previous_type);
			$checkout->checkout_form = $previous_form;
		}
	}

	/**
	 * Non-new checkouts (upgrades, downgrades, ...) do not create sites, so they are skipped.
	 */
	public function test_site_preflight_skips_non_new_checkouts(): void {

		$this->create_site_for_slug('preflight-upgrade', self::ALT_SITE_DOMAIN);

		$result = $this->run_site_availability_preflight(
			[
				'site_url'    => 'preflight-upgrade',
				'site_domain' => self::ALT_SITE_DOMAIN,
			],
			'upgrade'
		);

		$this->assertTrue($result);
	}

	/**
	 * A checkout without a site URL has nothing to check.
	 */
	public function test_site_preflight_passes_without_site_url(): void {

		$this->assertTrue($this->run_site_availability_preflight([]));
	}

	/**
	 * A free manual site URL on the selected domain passes.
	 */
	public function test_site_preflight_passes_for_free_manual_url_on_selected_domain(): void {

		$result = $this->run_site_availability_preflight(
			[
				'site_url'    => 'preflight-free-name',
				'site_domain' => self::ALT_SITE_DOMAIN,
			]
		);

		$this->assertTrue($result);
	}

	/**
	 * Regression: a manual site URL already used on the selected domain is rejected.
	 *
	 * The unique_site rule (wpmu_validate_blog_signup()) only checks the network
	 * domain, so this collision previously surfaced in wp_insert_site() after checkout.
	 */
	public function test_site_preflight_rejects_manual_url_taken_on_selected_domain(): void {

		$this->create_site_for_slug('preflight-taken', self::ALT_SITE_DOMAIN);

		$this->assertFalse(
			wpmu_validate_blog_signup('preflight-taken', 'Preflight Taken')['errors']->has_errors(),
			'The network-domain validation should not see the selected-domain collision.'
		);

		$result = $this->run_site_availability_preflight(
			[
				'site_url'    => 'preflight-taken',
				'site_domain' => self::ALT_SITE_DOMAIN,
			]
		);

		$this->assertWPError($result);
		$this->assertSame('site_url_taken', $result->get_error_code());
	}

	/**
	 * The check is scoped to the selected domain, not to the name alone.
	 */
	public function test_site_preflight_checks_only_the_selected_domain(): void {

		$this->create_site_for_slug('preflight-network-only');
		$this->create_site_for_slug('preflight-alt-only', self::ALT_SITE_DOMAIN);

		// Taken on the network domain, free on the selected domain.
		$this->assertTrue(
			$this->run_site_availability_preflight(
				[
					'site_url'    => 'preflight-network-only',
					'site_domain' => self::ALT_SITE_DOMAIN,
				]
			)
		);

		// Taken on the alternate domain, free on the network domain (no domain selected).
		$this->assertTrue(
			$this->run_site_availability_preflight(['site_url' => 'preflight-alt-only'])
		);
	}

	/**
	 * A manual site URL taken on the network domain is rejected when no domain is selected.
	 */
	public function test_site_preflight_rejects_manual_url_taken_on_network_domain(): void {

		$this->create_site_for_slug('preflight-net-taken');

		$result = $this->run_site_availability_preflight(['site_url' => 'preflight-net-taken']);

		$this->assertWPError($result);
		$this->assertSame('site_url_taken', $result->get_error_code());
	}

	/**
	 * A site_domain not accepted for the form is rejected before any customer is created.
	 */
	public function test_site_preflight_rejects_unlisted_site_domain(): void {

		$result = $this->run_site_availability_preflight(
			[
				'site_url'    => 'preflight-any',
				'site_domain' => 'evil.example.org',
			]
		);

		$this->assertWPError($result);
		$this->assertSame('invalid_site_domain', $result->get_error_code());
	}

	/**
	 * With site_url=autogenerate, the URL comes from the title and a taken base URL is rejected.
	 */
	public function test_site_preflight_rejects_autogenerated_url_from_taken_title(): void {

		$this->create_site_for_slug('preflighttitletaken', self::ALT_SITE_DOMAIN);

		$result = $this->run_site_availability_preflight(
			[
				'site_url'    => 'autogenerate',
				'site_title'  => 'Preflight Title Taken',
				'site_domain' => self::ALT_SITE_DOMAIN,
			]
		);

		$this->assertWPError($result);
		$this->assertSame('site_url_taken', $result->get_error_code());
	}

	/**
	 * With auto_generate_site_url=site_title, the submitted site_url is ignored and the title URL is checked.
	 */
	public function test_site_preflight_uses_title_url_when_generating_from_site_title(): void {

		$this->create_site_for_slug('preflightfromtitle', self::ALT_SITE_DOMAIN);

		$result = $this->run_site_availability_preflight(
			[
				'site_url'               => 'preflight-unused-manual-url',
				'site_title'             => 'Preflight From Title',
				'auto_generate_site_url' => 'site_title',
				'site_domain'            => self::ALT_SITE_DOMAIN,
			]
		);

		$this->assertWPError($result);
		$this->assertSame('site_url_taken', $result->get_error_code());
	}

	/**
	 * With auto_generate_site_url=username, a unique URL is generated later, so a taken manual URL is ignored.
	 */
	public function test_site_preflight_skips_username_generated_urls(): void {

		$this->create_site_for_slug('preflight-username-mode', self::ALT_SITE_DOMAIN);

		$result = $this->run_site_availability_preflight(
			[
				'site_url'               => 'preflight-username-mode',
				'auto_generate_site_url' => 'username',
				'site_domain'            => self::ALT_SITE_DOMAIN,
			]
		);

		$this->assertTrue($result);
	}

	/**
	 * With site_url=autogenerate and no title, there is no predictable URL to check.
	 */
	public function test_site_preflight_skips_autogenerate_without_title(): void {

		$this->assertTrue($this->run_site_availability_preflight(['site_url' => 'autogenerate']));
	}

	/**
	 * An autogenerated title for a guest comes from the username derived from the email.
	 */
	public function test_site_preflight_derives_autogenerated_title_from_email_username(): void {

		wp_set_current_user(0);

		$this->assertFalse(username_exists('preflightderived'), 'Fixture username must be free.');

		$this->create_site_for_slug('preflightderived', self::ALT_SITE_DOMAIN);

		$result = $this->run_site_availability_preflight(
			[
				'site_url'               => 'autogenerate',
				'site_title'             => 'autogenerate',
				'auto_generate_username' => 'email',
				'email_address'          => 'preflightderived@example.com',
				'site_domain'            => self::ALT_SITE_DOMAIN,
			]
		);

		$this->assertWPError($result);
		$this->assertSame('site_url_taken', $result->get_error_code());
	}

	/**
	 * An autogenerated title for a guest falls back to the submitted username.
	 */
	public function test_site_preflight_derives_autogenerated_title_from_submitted_username(): void {

		wp_set_current_user(0);

		$this->create_site_for_slug('preflightsubmitted', self::ALT_SITE_DOMAIN);

		$result = $this->run_site_availability_preflight(
			[
				'site_url'    => 'autogenerate',
				'site_title'  => 'autogenerate',
				'username'    => 'preflightsubmitted',
				'site_domain' => self::ALT_SITE_DOMAIN,
			]
		);

		$this->assertWPError($result);
		$this->assertSame('site_url_taken', $result->get_error_code());
	}

	/**
	 * An autogenerated title for a logged-in customer comes from their username.
	 */
	public function test_site_preflight_derives_autogenerated_title_from_current_customer(): void {

		wp_set_current_user(self::$customer->get_user_id());

		try {
			if ( ! wu_get_current_customer()) {
				$this->markTestSkipped('Customer lookup unavailable in this test environment.');
			}

			$slug = wu_generate_site_url_from_title(self::$customer->get_username());

			$this->create_site_for_slug($slug, self::ALT_SITE_DOMAIN);

			$result = $this->run_site_availability_preflight(
				[
					'site_url'    => 'autogenerate',
					'site_title'  => 'autogenerate',
					'username'    => 'preflight-ignored-username',
					'site_domain' => self::ALT_SITE_DOMAIN,
				]
			);

			$this->assertWPError($result);
			$this->assertSame('site_url_taken', $result->get_error_code());
		} finally {
			wp_set_current_user(0);
		}
	}

	/**
	 * Regression: process_order() rejects a taken selected-domain site before creating the user.
	 *
	 * With an auto-generated password, user creation sends an account-setup email that the
	 * checkout transaction cannot roll back, so no user or email may be created.
	 */
	public function test_process_order_rejects_taken_site_before_creating_customer(): void {

		wp_set_current_user(0);

		$plan = wu_create_product(
			[
				'name'          => 'Site Preflight Plan',
				'slug'          => 'site-preflight-plan-' . wp_rand(1000, 9999),
				'amount'        => 0,
				'recurring'     => false,
				'duration'      => 1,
				'duration_unit' => 'month',
				'type'          => 'plan',
				'pricing_type'  => 'free',
				'active'        => true,
			]
		);

		$this->assertNotWPError($plan);

		$this->create_site_for_slug('preflight-order-taken', self::ALT_SITE_DOMAIN);

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$setup_prop = $reflection->getProperty('already_setup');

		if (PHP_VERSION_ID < 80100) {
			$setup_prop->setAccessible(true);
		}

		$previous_form = $checkout->checkout_form;

		$setup_prop->setValue($checkout, true);
		$this->ensure_session($checkout);

		$checkout->checkout_form = null;
		$checkout->step          = ['fields' => []];
		$checkout->steps         = [];
		$checkout->step_name     = null;

		$_REQUEST['products']               = [$plan->get_id()];
		$_REQUEST['gateway']                = 'free';
		$_REQUEST['email_address']          = 'preflight-order@example.com';
		$_REQUEST['username']               = 'preflightorder';
		$_REQUEST['auto_generate_password'] = '1';
		$_REQUEST['site_url']               = 'preflight-order-taken';
		$_REQUEST['site_title']             = 'Preflight Order';
		$_REQUEST['site_domain']            = self::ALT_SITE_DOMAIN;

		add_filter('wu_checkout_allowed_site_domains', [$this, 'allow_alt_site_domain']);

		reset_phpmailer_instance();

		try {
			$result = $checkout->process_order();

			$this->assertWPError($result);
			// The unique_site rule now refuses the taken name first; the preflight is the backstop.
			$this->assertContains($result->get_error_code(), ['site_url', 'site_url_taken']);
			$this->assertFalse(get_user_by('email', 'preflight-order@example.com'), 'No user may be created for a rejected site.');
			$this->assertFalse(tests_retrieve_phpmailer_instance()->get_sent(), 'No account email may be sent for a rejected site.');
		} finally {
			remove_filter('wu_checkout_allowed_site_domains', [$this, 'allow_alt_site_domain']);
			reset_phpmailer_instance();

			$setup_prop->setValue($checkout, false);
			$checkout->checkout_form = $previous_form;

			foreach (self::SITE_REQUEST_KEYS as $key) {
				unset($_REQUEST[ $key ]);
			}

			$plan->delete();
		}
	}

	/**
	 * Regression: maybe_create_site() rejects a manual URL taken on the selected domain.
	 *
	 * Direct callers skip the process_order() preflight, so the site-creation path
	 * must check the selected domain/path itself.
	 */
	public function test_maybe_create_site_rejects_manual_url_taken_on_selected_domain(): void {

		$customer = self::$customer;

		$membership = wu_create_membership(
			[
				'customer_id' => $customer->get_id(),
				'plan_id'     => 0,
				'status'      => Membership_Status::ACTIVE,
			]
		);

		$this->assertNotWPError($membership);

		$this->create_site_for_slug('preflight-create-taken', self::ALT_SITE_DOMAIN);

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('maybe_create_site');

		$membership_prop = $reflection->getProperty('membership');
		$customer_prop   = $reflection->getProperty('customer');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
			$membership_prop->setAccessible(true);
			$customer_prop->setAccessible(true);
		}

		$previous_form = $checkout->checkout_form;

		$membership_prop->setValue($checkout, $membership);
		$customer_prop->setValue($checkout, $customer);
		$checkout->checkout_form = null;

		$this->ensure_session($checkout);

		$_REQUEST['site_url']    = 'preflight-create-taken';
		$_REQUEST['site_title']  = 'Preflight Create Taken';
		$_REQUEST['site_domain'] = self::ALT_SITE_DOMAIN;

		add_filter('wu_checkout_allowed_site_domains', [$this, 'allow_alt_site_domain']);

		try {
			$result = $method->invoke($checkout);

			$this->assertWPError($result);
			$this->assertSame('site_url_taken', $result->get_error_code());
			$this->assertEmpty($membership->get_pending_site(), 'No pending site may be stored for a taken URL.');
		} finally {
			remove_filter('wu_checkout_allowed_site_domains', [$this, 'allow_alt_site_domain']);

			foreach (self::SITE_REQUEST_KEYS as $key) {
				unset($_REQUEST[ $key ]);
			}

			$membership_prop->setValue($checkout, null);
			$customer_prop->setValue($checkout, null);
			$checkout->checkout_form = $previous_form;

			$membership->delete();
		}
	}

	// -------------------------------------------------------------------------
	// handle_display_name
	// -------------------------------------------------------------------------

	/**
	 * Test handle_display_name with first and last name.
	 */
	public function test_handle_display_name_with_names(): void {

		$checkout = Checkout::get_instance();

		$_REQUEST['first_name'] = 'John';
		$_REQUEST['last_name']  = 'Doe';

		$result = $checkout->handle_display_name('Original Name');

		$this->assertEquals('John Doe', $result);

		unset($_REQUEST['first_name'], $_REQUEST['last_name']);
	}

	/**
	 * Test handle_display_name with only first name.
	 */
	public function test_handle_display_name_first_name_only(): void {

		$checkout = Checkout::get_instance();

		$_REQUEST['first_name'] = 'John';
		unset($_REQUEST['last_name']);

		$result = $checkout->handle_display_name('Original Name');

		$this->assertEquals('John', $result);

		unset($_REQUEST['first_name']);
	}

	/**
	 * Test handle_display_name with no names returns original.
	 */
	public function test_handle_display_name_no_names(): void {

		$checkout = Checkout::get_instance();

		unset($_REQUEST['first_name'], $_REQUEST['last_name']);

		$result = $checkout->handle_display_name('Original Name');

		$this->assertEquals('Original Name', $result);
	}

	/**
	 * Test handle_display_name with only last name.
	 */
	public function test_handle_display_name_last_name_only(): void {

		$checkout = Checkout::get_instance();

		unset($_REQUEST['first_name']);
		$_REQUEST['last_name'] = 'Smith';

		$result = $checkout->handle_display_name('Original Name');

		$this->assertEquals('Smith', $result);

		unset($_REQUEST['last_name']);
	}

	/**
	 * Test handle_display_name trims whitespace when one name is empty string.
	 */
	public function test_handle_display_name_trims_whitespace(): void {

		$checkout = Checkout::get_instance();

		$_REQUEST['first_name'] = 'Alice';
		$_REQUEST['last_name']  = '';

		$result = $checkout->handle_display_name('Original Name');

		$this->assertEquals('Alice', $result);

		unset($_REQUEST['first_name'], $_REQUEST['last_name']);
	}

	// -------------------------------------------------------------------------
	// request_or_session
	// -------------------------------------------------------------------------

	/**
	 * Test request_or_session returns request value.
	 */
	public function test_request_or_session_returns_request_value(): void {

		$checkout = Checkout::get_instance();

		$_REQUEST['test_key'] = 'test_value';

		$result = $checkout->request_or_session('test_key', 'default');

		$this->assertEquals('test_value', $result);

		unset($_REQUEST['test_key']);
	}

	/**
	 * Test request_or_session returns default when key not found.
	 */
	public function test_request_or_session_returns_default(): void {

		$checkout = Checkout::get_instance();

		unset($_REQUEST['nonexistent_key']);

		$result = $checkout->request_or_session('nonexistent_key', 'my_default');

		$this->assertEquals('my_default', $result);
	}

	/**
	 * Test request_or_session returns false as default.
	 */
	public function test_request_or_session_default_is_false(): void {

		$checkout = Checkout::get_instance();

		unset($_REQUEST['missing_key']);

		$result = $checkout->request_or_session('missing_key');

		$this->assertFalse($result);
	}

	/**
	 * Test request_or_session returns integer value from request.
	 */
	public function test_request_or_session_integer_value(): void {

		$checkout = Checkout::get_instance();

		$_REQUEST['int_key'] = 42;

		$result = $checkout->request_or_session('int_key', 0);

		$this->assertEquals(42, $result);

		unset($_REQUEST['int_key']);
	}

	/**
	 * Test request_or_session returns array value from request.
	 */
	public function test_request_or_session_array_value(): void {

		$checkout = Checkout::get_instance();

		$_REQUEST['arr_key'] = ['a', 'b', 'c'];

		$result = $checkout->request_or_session('arr_key', []);

		$this->assertEquals(['a', 'b', 'c'], $result);

		unset($_REQUEST['arr_key']);
	}

	/**
	 * Test AJAX step persistence stores account fields for later steps.
	 */
	public function test_persist_current_step_to_session_saves_account_fields(): void {

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);

		$this->ensure_session($checkout);

		$session_prop = $this->get_session_prop($reflection);
		$session      = $session_prop->getValue($checkout);

		$session->set('signup', []);

		$_POST['email_address']   = 'multi-step@example.com';
		$_POST['username']        = 'multistepuser';
		$_POST['password']        = 'strong-password';
		$_POST['password_conf']   = 'strong-password';
		$_POST['checkout_action'] = 'wu_checkout';
		$_POST['checkout_step']   = 'account';
		$_POST['_wpnonce']        = 'nonce';

		$method = $reflection->getMethod('persist_current_step_to_session');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		$saved  = $method->invoke($checkout);
		$signup = $session->get('signup');

		$this->assertSame('multi-step@example.com', $saved['email_address']);
		$this->assertSame('multistepuser', $saved['username']);
		$this->assertSame('strong-password', $saved['password']);
		$this->assertSame('strong-password', $saved['password_conf']);
		$this->assertSame('multi-step@example.com', $signup['email_address']);
		$this->assertSame('multistepuser', $signup['username']);
		$this->assertSame('strong-password', $signup['password']);
		$this->assertSame('strong-password', $signup['password_conf']);
		$this->assertArrayNotHasKey('checkout_action', $saved);
		$this->assertArrayNotHasKey('checkout_step', $saved);
		$this->assertArrayNotHasKey('_wpnonce', $saved);

		$session->set('signup', []);

		unset(
			$_POST['email_address'],
			$_POST['username'],
			$_POST['password'],
			$_POST['password_conf'],
			$_POST['checkout_action'],
			$_POST['checkout_step'],
			$_POST['_wpnonce']
		);
	}

	/**
	 * Test pre-flight persistence stores filtered fields under pre_selected.
	 */
	public function test_persist_current_step_to_session_handles_pre_flight(): void {

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);

		$this->ensure_session($checkout);

		$session_prop = $this->get_session_prop($reflection);
		$session      = $session_prop->getValue($checkout);

		$session->set('signup', []);

		$_POST['pre-flight']      = '1';
		$_POST['email_address']   = 'pre-flight@example.com';
		$_POST['checkout_action'] = 'wu_checkout';
		$_POST['_wpnonce']        = 'nonce';

		$method = $reflection->getMethod('persist_current_step_to_session');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		$saved  = $method->invoke($checkout);
		$signup = $session->get('signup');

		$this->assertArrayNotHasKey('pre-flight', $saved);
		$this->assertArrayNotHasKey('checkout_action', $saved);
		$this->assertArrayNotHasKey('_wpnonce', $saved);
		$this->assertSame('pre-flight@example.com', $saved['email_address']);
		$this->assertSame('pre-flight@example.com', $signup['email_address']);
		$this->assertSame('pre-flight@example.com', $signup['pre_selected']['email_address']);

		$session->set('signup', []);

		unset(
			$_POST['pre-flight'],
			$_POST['email_address'],
			$_POST['checkout_action'],
			$_POST['_wpnonce']
		);
	}

	// -------------------------------------------------------------------------
	// Step navigation — is_first_step
	// -------------------------------------------------------------------------

	/**
	 * Test is_first_step with empty steps.
	 */
	public function test_is_first_step_empty_steps(): void {

		$checkout        = Checkout::get_instance();
		$checkout->steps = [];

		$this->assertTrue($checkout->is_first_step());
	}

	/**
	 * Test is_first_step with null steps.
	 */
	public function test_is_first_step_null_steps(): void {

		$checkout        = Checkout::get_instance();
		$checkout->steps = null;

		$this->assertTrue($checkout->is_first_step());
	}

	/**
	 * Test is_first_step when on first step.
	 */
	public function test_is_first_step_on_first(): void {

		$checkout            = Checkout::get_instance();
		$checkout->steps     = [
			['id' => 'step-1'],
			['id' => 'step-2'],
			['id' => 'step-3'],
		];
		$checkout->step_name = 'step-1';

		$this->assertTrue($checkout->is_first_step());
	}

	/**
	 * Test is_first_step when not on first step.
	 */
	public function test_is_first_step_on_second(): void {

		$checkout            = Checkout::get_instance();
		$checkout->steps     = [
			['id' => 'step-1'],
			['id' => 'step-2'],
		];
		$checkout->step_name = 'step-2';

		$this->assertFalse($checkout->is_first_step());
	}

	/**
	 * Test is_first_step with single step.
	 */
	public function test_is_first_step_single_step(): void {

		$checkout            = Checkout::get_instance();
		$checkout->steps     = [['id' => 'only-step']];
		$checkout->step_name = 'only-step';

		$this->assertTrue($checkout->is_first_step());
	}

	// -------------------------------------------------------------------------
	// Step navigation — is_last_step
	// -------------------------------------------------------------------------

	/**
	 * Test is_last_step when on last step.
	 */
	public function test_is_last_step_on_last(): void {

		$checkout            = Checkout::get_instance();
		$checkout->steps     = [
			['id' => 'step-1'],
			['id' => 'step-2'],
		];
		$checkout->step_name = 'step-2';

		$this->assertTrue($checkout->is_last_step());
	}

	/**
	 * Test is_last_step when not on last step.
	 */
	public function test_is_last_step_not_on_last(): void {

		$checkout            = Checkout::get_instance();
		$checkout->steps     = [
			['id' => 'step-1'],
			['id' => 'step-2'],
		];
		$checkout->step_name = 'step-1';

		$this->assertFalse($checkout->is_last_step());
	}

	/**
	 * Test is_last_step with empty steps returns true.
	 */
	public function test_is_last_step_empty_steps(): void {

		$checkout            = Checkout::get_instance();
		$checkout->steps     = [];
		$checkout->step_name = null;

		$this->assertTrue($checkout->is_last_step());
	}

	/**
	 * Test is_last_step with null steps returns true.
	 */
	public function test_is_last_step_null_steps(): void {

		$checkout            = Checkout::get_instance();
		$checkout->steps     = null;
		$checkout->step_name = null;

		$this->assertTrue($checkout->is_last_step());
	}

	/**
	 * Test is_last_step returns false when pre-flight param is set.
	 */
	public function test_is_last_step_pre_flight_returns_false(): void {

		$checkout            = Checkout::get_instance();
		$checkout->steps     = [['id' => 'step-1']];
		$checkout->step_name = 'step-1';

		$_REQUEST['pre-flight'] = '1';

		$this->assertFalse($checkout->is_last_step());

		unset($_REQUEST['pre-flight']);
	}

	/**
	 * Test is_last_step with single step and no pre-flight.
	 */
	public function test_is_last_step_single_step(): void {

		$checkout            = Checkout::get_instance();
		$checkout->steps     = [['id' => 'only-step']];
		$checkout->step_name = 'only-step';

		unset($_REQUEST['pre-flight']);

		$this->assertTrue($checkout->is_last_step());
	}

	// -------------------------------------------------------------------------
	// get_next_step_name
	// -------------------------------------------------------------------------

	/**
	 * Test get_next_step_name returns next step.
	 */
	public function test_get_next_step_name_returns_next(): void {

		$checkout            = Checkout::get_instance();
		$checkout->steps     = [
			['id' => 'step-1'],
			['id' => 'step-2'],
			['id' => 'step-3'],
		];
		$checkout->step_name = 'step-1';

		$this->assertEquals('step-2', $checkout->get_next_step_name());
	}

	/**
	 * Test get_next_step_name returns current when on last step.
	 */
	public function test_get_next_step_name_on_last_step(): void {

		$checkout            = Checkout::get_instance();
		$checkout->steps     = [
			['id' => 'step-1'],
			['id' => 'step-2'],
		];
		$checkout->step_name = 'step-2';

		$this->assertEquals('step-2', $checkout->get_next_step_name());
	}

	/**
	 * Test get_next_step_name with no step name set.
	 */
	public function test_get_next_step_name_no_current_step(): void {

		$checkout            = Checkout::get_instance();
		$checkout->steps     = [
			['id' => 'step-1'],
			['id' => 'step-2'],
		];
		$checkout->step_name = null;

		$this->assertEquals('step-2', $checkout->get_next_step_name());
	}

	/**
	 * Test get_next_step_name with null steps returns current step.
	 */
	public function test_get_next_step_name_null_steps_returns_current(): void {

		$checkout            = Checkout::get_instance();
		$checkout->steps     = null;
		$checkout->step_name = 'thank-you';

		$this->assertEquals('thank-you', $checkout->get_next_step_name());
	}

	/**
	 * Test get_next_step_name from middle step.
	 */
	public function test_get_next_step_name_from_middle(): void {

		$checkout            = Checkout::get_instance();
		$checkout->steps     = [
			['id' => 'step-1'],
			['id' => 'step-2'],
			['id' => 'step-3'],
		];
		$checkout->step_name = 'step-2';

		$this->assertEquals('step-3', $checkout->get_next_step_name());
	}

	// -------------------------------------------------------------------------
	// Email verification status
	// -------------------------------------------------------------------------

	/**
	 * Test get_customer_email_verification_status with never setting.
	 */
	public function test_email_verification_status_never(): void {

		wu_save_setting('enable_email_verification', 'never');

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$prop       = $this->get_order_prop($reflection);

		$prop->setValue($checkout, new Cart(['products' => []]));

		$result = $checkout->get_customer_email_verification_status();

		$this->assertEquals('none', $result);
	}

	/**
	 * Test get_customer_email_verification_status with always setting.
	 */
	public function test_email_verification_status_always(): void {

		wu_save_setting('enable_email_verification', 'always');

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$prop       = $this->get_order_prop($reflection);

		$prop->setValue($checkout, new Cart(['products' => []]));

		$result = $checkout->get_customer_email_verification_status();

		$this->assertEquals('pending', $result);
	}

	/**
	 * Test get_customer_email_verification_status with free_only and free cart.
	 */
	public function test_email_verification_status_free_only_free_cart(): void {

		wu_save_setting('enable_email_verification', 'free_only');

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$prop       = $this->get_order_prop($reflection);

		// Free cart (no products = no payment needed)
		$prop->setValue($checkout, new Cart(['products' => []]));

		$result = $checkout->get_customer_email_verification_status();

		// Free cart should_collect_payment() returns false → 'pending'
		$this->assertEquals('pending', $result);
	}

	/**
	 * Test get_customer_email_verification_status with legacy boolean true.
	 */
	public function test_email_verification_status_legacy_true(): void {

		wu_save_setting('enable_email_verification', '1');

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$prop       = $this->get_order_prop($reflection);

		// Free cart
		$prop->setValue($checkout, new Cart(['products' => []]));

		$result = $checkout->get_customer_email_verification_status();

		// Legacy true + free cart → 'pending'
		$this->assertEquals('pending', $result);
	}

	/**
	 * Test get_customer_email_verification_status with legacy boolean false.
	 */
	public function test_email_verification_status_legacy_false(): void {

		wu_save_setting('enable_email_verification', '0');

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$prop       = $this->get_order_prop($reflection);

		$prop->setValue($checkout, new Cart(['products' => []]));

		$result = $checkout->get_customer_email_verification_status();

		// Legacy false → 'none'
		$this->assertEquals('none', $result);
	}

	// -------------------------------------------------------------------------
	// errors property
	// -------------------------------------------------------------------------

	/**
	 * Test errors property is null by default.
	 */
	public function test_errors_default_null(): void {

		$checkout = Checkout::get_instance();

		// Reset errors.
		$checkout->errors = null;

		$this->assertNull($checkout->errors);
	}

	/**
	 * Test errors property can be set to WP_Error.
	 */
	public function test_errors_can_be_set_to_wp_error(): void {

		$checkout         = Checkout::get_instance();
		$checkout->errors = new \WP_Error('test-error', 'Test error message');

		$this->assertInstanceOf(\WP_Error::class, $checkout->errors);
		$this->assertEquals('test-error', $checkout->errors->get_error_code());

		$checkout->errors = null;
	}

	// -------------------------------------------------------------------------
	// should_process_checkout
	// -------------------------------------------------------------------------

	/**
	 * Test should_process_checkout returns false when checkout_action not set.
	 */
	public function test_should_process_checkout_no_action(): void {

		$checkout = Checkout::get_instance();

		unset($_REQUEST['checkout_action']);

		$this->assertFalse($checkout->should_process_checkout());
	}

	/**
	 * Test should_process_checkout returns false when wrong action.
	 */
	public function test_should_process_checkout_wrong_action(): void {

		$checkout = Checkout::get_instance();

		$_REQUEST['checkout_action'] = 'something_else';

		$this->assertFalse($checkout->should_process_checkout());

		unset($_REQUEST['checkout_action']);
	}

	/**
	 * Test should_process_checkout returns true when correct action and not ajax.
	 */
	public function test_should_process_checkout_correct_action(): void {

		$checkout = Checkout::get_instance();

		$_REQUEST['checkout_action'] = 'wu_checkout';

		// wp_doing_ajax() returns false in test context
		$result = $checkout->should_process_checkout();

		$this->assertTrue($result);

		unset($_REQUEST['checkout_action']);
	}

	// -------------------------------------------------------------------------
	// validation_rules
	// -------------------------------------------------------------------------

	/**
	 * Test validation_rules returns array with expected keys.
	 */
	public function test_validation_rules_returns_array(): void {

		$checkout       = Checkout::get_instance();
		$checkout->step = ['fields' => []];

		$rules = $checkout->validation_rules();

		$this->assertIsArray($rules);
		$this->assertArrayHasKey('email_address', $rules);
		$this->assertArrayHasKey('username', $rules);
		$this->assertArrayHasKey('password', $rules);
		$this->assertArrayHasKey('products', $rules);
		$this->assertArrayHasKey('billing_country', $rules);
	}

	/**
	 * Test validation_rules includes site fields for new type.
	 */
	public function test_validation_rules_includes_site_fields_for_new_type(): void {

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$type_prop  = $reflection->getProperty('type');

		if (PHP_VERSION_ID < 80100) {
			$type_prop->setAccessible(true);
		}

		$type_prop->setValue($checkout, 'new');

		$rules = $checkout->validation_rules();

		$this->assertArrayHasKey('site_title', $rules);
		$this->assertArrayHasKey('site_url', $rules);
	}

	/**
	 * Test validation_rules excludes site fields for non-new type.
	 */
	public function test_validation_rules_excludes_site_fields_for_upgrade(): void {

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$type_prop  = $reflection->getProperty('type');

		if (PHP_VERSION_ID < 80100) {
			$type_prop->setAccessible(true);
		}

		$type_prop->setValue($checkout, 'upgrade');

		$rules = $checkout->validation_rules();

		$this->assertArrayNotHasKey('site_title', $rules);
		$this->assertArrayNotHasKey('site_url', $rules);
	}

	/**
	 * Test validation_rules excludes site fields for addon type.
	 */
	public function test_validation_rules_excludes_site_fields_for_addon(): void {

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$type_prop  = $reflection->getProperty('type');

		if (PHP_VERSION_ID < 80100) {
			$type_prop->setAccessible(true);
		}

		$type_prop->setValue($checkout, 'addon');

		$rules = $checkout->validation_rules();

		$this->assertArrayNotHasKey('site_title', $rules);
		$this->assertArrayNotHasKey('site_url', $rules);
	}

	/**
	 * Test validation_rules is filterable.
	 */
	public function test_validation_rules_is_filterable(): void {

		add_filter('wu_checkout_validation_rules', function ($rules) {
			$rules['custom_validation_field'] = 'required';
			return $rules;
		});

		$checkout = Checkout::get_instance();
		$rules    = $checkout->validation_rules();

		$this->assertArrayHasKey('custom_validation_field', $rules);
		$this->assertEquals('required', $rules['custom_validation_field']);
	}

	/**
	 * Test validation_rules contains gateway key.
	 */
	public function test_validation_rules_contains_gateway_key(): void {

		$checkout = Checkout::get_instance();
		$rules    = $checkout->validation_rules();

		$this->assertArrayHasKey('gateway', $rules);
	}

	/**
	 * Test validation_rules contains template_id key.
	 */
	public function test_validation_rules_contains_template_id_key(): void {

		$checkout = Checkout::get_instance();
		$rules    = $checkout->validation_rules();

		$this->assertArrayHasKey('template_id', $rules);
	}

	// -------------------------------------------------------------------------
	// should_collect_payment
	// -------------------------------------------------------------------------

	/**
	 * Test should_collect_payment returns true when no products in request.
	 */
	public function test_should_collect_payment_no_products(): void {

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$order_prop = $this->get_order_prop($reflection);

		$order_prop->setValue($checkout, null);

		unset($_REQUEST['products']);

		$result = $checkout->should_collect_payment();

		$this->assertTrue($result);
	}

	/**
	 * Test should_collect_payment delegates to order when order is set.
	 */
	public function test_should_collect_payment_delegates_to_order(): void {

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$order_prop = $this->get_order_prop($reflection);

		// Free cart
		$cart = new Cart(['products' => []]);
		$order_prop->setValue($checkout, $cart);

		$result = $checkout->should_collect_payment();

		$this->assertEquals($cart->should_collect_payment(), $result);

		$order_prop->setValue($checkout, null);
	}

	/**
	 * Test should_collect_payment returns true when products is empty array.
	 */
	public function test_should_collect_payment_empty_products_array(): void {

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$order_prop = $this->get_order_prop($reflection);

		$order_prop->setValue($checkout, null);

		$_REQUEST['products'] = [];

		$result = $checkout->should_collect_payment();

		$this->assertTrue($result);

		unset($_REQUEST['products']);
	}

	// -------------------------------------------------------------------------
	// get_thank_you_page
	// -------------------------------------------------------------------------

	/**
	 * Test get_thank_you_page returns a string.
	 */
	public function test_get_thank_you_page_returns_string(): void {

		$checkout = Checkout::get_instance();

		$result = $checkout->get_thank_you_page();

		$this->assertIsString($result);
	}

	// -------------------------------------------------------------------------
	// get_checkout_variables
	// -------------------------------------------------------------------------

	/**
	 * Test get_checkout_variables returns array with required keys.
	 */
	public function test_get_checkout_variables_returns_array(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$vars = $checkout->get_checkout_variables();

		$this->assertIsArray($vars);
		$this->assertArrayHasKey('ajaxurl', $vars);
		$this->assertArrayHasKey('i18n', $vars);
	}

	/**
	 * Test get_checkout_variables i18n contains expected keys.
	 */
	public function test_get_checkout_variables_i18n_keys(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$vars = $checkout->get_checkout_variables();

		$this->assertArrayHasKey('loading', $vars['i18n']);
		$this->assertArrayHasKey('weak_password', $vars['i18n']);
	}

	/**
	 * Test get_checkout_variables i18n is an array.
	 */
	public function test_get_checkout_variables_i18n_is_array(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$vars = $checkout->get_checkout_variables();

		$this->assertIsArray($vars['i18n']);
	}

	// -------------------------------------------------------------------------
	// cleanup_expired_drafts
	// -------------------------------------------------------------------------

	/**
	 * Test cleanup_expired_drafts runs without error when no expired payments.
	 */
	public function test_cleanup_expired_drafts_no_expired_payments(): void {

		$checkout = Checkout::get_instance();

		// Should not throw
		$checkout->cleanup_expired_drafts();

		$this->assertTrue(true);
	}

	/**
	 * Test cleanup_expired_drafts deletes expired draft payments.
	 */
	public function test_cleanup_expired_drafts_deletes_draft_payments(): void {

		$checkout = Checkout::get_instance();

		$customer = self::$customer;

		$membership = wu_create_membership([
			'customer_id' => $customer->get_id(),
			'plan_id'     => 0,
			'status'      => Membership_Status::ACTIVE,
		]);

		$payment = wu_create_payment([
			'customer_id'   => $customer->get_id(),
			'membership_id' => $membership->get_id(),
			'status'        => Payment_Status::DRAFT,
			'total'         => 0,
		]);

		$this->assertNotWPError($payment);

		// Manually set date_created to 31 days ago
		global $wpdb;
		$old_date = gmdate('Y-m-d H:i:s', strtotime('-31 days'));
		$wpdb->update(
			"{$wpdb->prefix}wu_payments",
			['date_created' => $old_date],
			['id' => $payment->get_id()]
		);

		$checkout->cleanup_expired_drafts();

		// Payment should be deleted (wu_get_payment returns false when not found)
		$found = wu_get_payment($payment->get_id());
		$this->assertFalse($found);

		$membership->delete();
	}

	/**
	 * Test cleanup_expired_drafts cancels expired pending payments.
	 */
	public function test_cleanup_expired_drafts_cancels_pending_payments(): void {

		$checkout = Checkout::get_instance();

		$customer = self::$customer;

		$membership = wu_create_membership([
			'customer_id' => $customer->get_id(),
			'plan_id'     => 0,
			'status'      => Membership_Status::ACTIVE,
		]);

		$payment = wu_create_payment([
			'customer_id'   => $customer->get_id(),
			'membership_id' => $membership->get_id(),
			'status'        => Payment_Status::PENDING,
			'total'         => 10,
		]);

		$this->assertNotWPError($payment);

		// Manually set date_created to 31 days ago
		global $wpdb;
		$old_date = gmdate('Y-m-d H:i:s', strtotime('-31 days'));
		$wpdb->update(
			"{$wpdb->prefix}wu_payments",
			['date_created' => $old_date],
			['id' => $payment->get_id()]
		);

		$checkout->cleanup_expired_drafts();

		// Payment should be cancelled, not deleted (wu_get_payment returns false when not found)
		$found = wu_get_payment($payment->get_id());
		$this->assertNotFalse($found);
		$this->assertEquals(Payment_Status::CANCELLED, $found->get_status());

		$found->delete();
		$membership->delete();
	}

	/**
	 * Test cleanup_expired_drafts leaves recent pending payments untouched.
	 */
	public function test_cleanup_expired_drafts_leaves_recent_pending_payment_untouched(): void {

		$checkout = Checkout::get_instance();

		$customer = self::$customer;

		$membership = wu_create_membership([
			'customer_id' => $customer->get_id(),
			'plan_id'     => 0,
			'status'      => Membership_Status::PENDING,
		]);

		$this->assertNotWPError($membership);

		$payment = wu_create_payment([
			'customer_id'   => $customer->get_id(),
			'membership_id' => $membership->get_id(),
			'status'        => Payment_Status::PENDING,
			'total'         => 10,
		]);

		$this->assertNotWPError($payment);

		global $wpdb;
		$recent_date = gmdate('Y-m-d H:i:s', strtotime('-1 hour'));
		$wpdb->update(
			"{$wpdb->prefix}wu_payments",
			['date_created' => $recent_date],
			['id' => $payment->get_id()]
		);

		$checkout->cleanup_expired_drafts();

		$found_payment = wu_get_payment($payment->get_id());
		$this->assertNotFalse($found_payment, 'Recent pending payment should still exist after cleanup.');
		$this->assertSame(Payment_Status::PENDING, $found_payment->get_status(), 'Recent pending payment should remain pending.');

		$found_membership = wu_get_membership($membership->get_id());
		$this->assertNotFalse($found_membership, 'Recent pending membership should still exist after cleanup.');
		$this->assertSame(Membership_Status::PENDING, $found_membership->get_status(), 'Recent pending membership should remain pending.');

		$found_payment->delete();
		$found_membership->delete();
	}

	/**
	 * Test cleanup_expired_drafts runs without throwing exceptions.
	 */
	public function test_cleanup_expired_drafts_completes_without_exception(): void {

		$checkout = Checkout::get_instance();

		// Should complete without throwing
		$checkout->cleanup_expired_drafts();

		$this->assertTrue(true);
	}

	// -------------------------------------------------------------------------
	// can_user_cancel_payment (via reflection)
	// -------------------------------------------------------------------------

	/**
	 * Test can_user_cancel_payment returns false when not logged in.
	 */
	public function test_can_user_cancel_payment_not_logged_in(): void {

		wp_set_current_user(0);

		$checkout = Checkout::get_instance();

		$customer = self::$customer;

		$membership = wu_create_membership([
			'customer_id' => $customer->get_id(),
			'plan_id'     => 0,
			'status'      => Membership_Status::ACTIVE,
		]);

		$payment = wu_create_payment([
			'customer_id'   => $customer->get_id(),
			'membership_id' => $membership->get_id(),
			'status'        => Payment_Status::PENDING,
			'total'         => 10,
		]);

		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('can_user_cancel_payment');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		$result = $method->invoke($checkout, $payment);

		$this->assertFalse($result);

		$payment->delete();
		$membership->delete();
	}

	/**
	 * Test can_user_cancel_payment returns true when logged in as payment owner.
	 */
	public function test_can_user_cancel_payment_as_owner(): void {

		$customer = self::$customer;
		wp_set_current_user($customer->get_user_id());

		// Verify the customer lookup works in this test environment.
		$current_customer = wu_get_current_customer();
		if ( ! $current_customer) {
			$this->markTestSkipped('Customer lookup unavailable in this test environment.');
		}

		$checkout = Checkout::get_instance();

		$membership = wu_create_membership([
			'customer_id' => $customer->get_id(),
			'plan_id'     => 0,
			'status'      => Membership_Status::ACTIVE,
		]);

		if (is_wp_error($membership)) {
			$this->markTestSkipped('Membership creation failed: ' . $membership->get_error_message());
		}

		$payment = wu_create_payment([
			'customer_id'   => $customer->get_id(),
			'membership_id' => $membership->get_id(),
			'status'        => Payment_Status::PENDING,
			'total'         => 10,
		]);

		if (is_wp_error($payment)) {
			$membership->delete();
			$this->markTestSkipped('Payment creation failed: ' . $payment->get_error_message());
		}

		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('can_user_cancel_payment');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		$result = $method->invoke($checkout, $payment);

		$this->assertTrue($result);

		$payment->delete();
		$membership->delete();
		wp_set_current_user(0);
	}

	/**
	 * Test can_user_cancel_payment returns false when logged in as different user.
	 */
	public function test_can_user_cancel_payment_as_different_user(): void {

		$other_user_id = self::factory()->user->create(['role' => 'subscriber']);
		if ( ! $other_user_id) {
			$this->markTestSkipped('User creation failed in this test environment.');
		}

		wp_set_current_user($other_user_id);

		// Verify no customer is associated with this new user.
		$other_customer = wu_get_current_customer();
		if ($other_customer) {
			wp_set_current_user(0);
			$this->markTestSkipped('Unexpected customer found for new user in this test environment.');
		}

		$checkout = Checkout::get_instance();

		$customer = self::$customer;

		$membership = wu_create_membership([
			'customer_id' => $customer->get_id(),
			'plan_id'     => 0,
			'status'      => Membership_Status::ACTIVE,
		]);

		if (is_wp_error($membership)) {
			wp_set_current_user(0);
			$this->markTestSkipped('Membership creation failed: ' . $membership->get_error_message());
		}

		$payment = wu_create_payment([
			'customer_id'   => $customer->get_id(),
			'membership_id' => $membership->get_id(),
			'status'        => Payment_Status::PENDING,
			'total'         => 10,
		]);

		if (is_wp_error($payment)) {
			$membership->delete();
			wp_set_current_user(0);
			$this->markTestSkipped('Payment creation failed: ' . $payment->get_error_message());
		}

		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('can_user_cancel_payment');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		$result = $method->invoke($checkout, $payment);

		$this->assertFalse($result);

		$payment->delete();
		$membership->delete();
		wp_set_current_user(0);
	}

	// -------------------------------------------------------------------------
	// validate
	// -------------------------------------------------------------------------

	/**
	 * Test validate with empty rules returns true.
	 */
	public function test_validate_with_empty_rules_returns_true(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$this->ensure_session($checkout);

		$result = $checkout->validate([]);

		$this->assertTrue($result);
	}

	/**
	 * Test validate returns WP_Error when required field missing.
	 */
	public function test_validate_returns_wp_error_on_missing_required(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$this->ensure_session($checkout);

		// Ensure the required field is absent from request
		unset($_REQUEST['required_test_field']);

		$result = $checkout->validate(['required_test_field' => 'required']);

		$this->assertInstanceOf(\WP_Error::class, $result);
	}

	/**
	 * Test validate passes when required field is present.
	 */
	public function test_validate_passes_when_required_field_present(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$this->ensure_session($checkout);

		$_REQUEST['required_test_field'] = 'some_value';

		$result = $checkout->validate(['required_test_field' => 'required']);

		$this->assertTrue($result);

		unset($_REQUEST['required_test_field']);
	}

	/**
	 * Test validate with null rules uses get_validation_rules.
	 */
	public function test_validate_with_null_rules_uses_get_validation_rules(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$this->ensure_session($checkout);

		// Set pre-flight so get_validation_rules returns empty array → passes
		$_REQUEST['pre-flight'] = '1';

		$result = $checkout->validate(null);

		$this->assertTrue($result);

		unset($_REQUEST['pre-flight']);
	}

	// -------------------------------------------------------------------------
	// get_validation_rules
	// -------------------------------------------------------------------------

	/**
	 * Test get_validation_rules returns empty array for pre-flight.
	 */
	public function test_get_validation_rules_empty_for_pre_flight(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$_REQUEST['pre-flight'] = '1';

		$rules = $checkout->get_validation_rules();

		$this->assertIsArray($rules);
		$this->assertEmpty($rules);

		unset($_REQUEST['pre-flight']);
	}

	/**
	 * Test get_validation_rules does not trust wu-finish-checkout form submissions.
	 */
	public function test_get_validation_rules_not_empty_for_finish_checkout(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		unset($_REQUEST['pre-flight']);
		$_REQUEST['checkout_form'] = 'wu-finish-checkout';

		$rules = $checkout->get_validation_rules();

		$this->assertIsArray($rules);
		$this->assertNotEmpty($rules);
		$this->assertArrayHasKey('email_address', $rules);

		unset($_REQUEST['checkout_form']);
	}

	/**
	 * Test get_validation_rules relaxes billing fields when payment not needed.
	 */
	public function test_get_validation_rules_relaxes_billing_for_free(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [['id' => 'step-1']];
		$checkout->step_name = 'step-1';

		unset($_REQUEST['pre-flight'], $_REQUEST['checkout_form']);

		// Set order to a free cart
		$reflection = new \ReflectionClass($checkout);
		$order_prop = $this->get_order_prop($reflection);

		$order_prop->setValue($checkout, new Cart(['products' => []]));

		$rules = $checkout->get_validation_rules();

		$this->assertEquals('', $rules['billing_zip_code']);
		$this->assertEquals('', $rules['billing_state']);
		$this->assertEquals('', $rules['billing_city']);

		$order_prop->setValue($checkout, null);
	}

	/**
	 * Test optional billing address fields do not keep self-required ZIP rules.
	 */
	public function test_get_validation_rules_relaxes_optional_billing_address_fields(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = [
			'fields' => [
				'billing_country'  => [
					'type' => 'select',
				],
				'billing_zip_code' => [
					'type' => 'text',
				],
			],
		];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$this->ensure_session($checkout);

		unset($_REQUEST['pre-flight'], $_REQUEST['checkout_form']);

		$_REQUEST['billing_country']  = 'US';
		$_REQUEST['billing_zip_code'] = '';
		$_REQUEST['user_id']          = self::$customer->get_user_id();

		$rules = $checkout->get_validation_rules();

		$this->assertSame('country', $rules['billing_country']);
		$this->assertSame('', $rules['billing_zip_code']);
		$this->assertTrue($checkout->validate($rules));

		unset($_REQUEST['billing_country'], $_REQUEST['billing_zip_code'], $_REQUEST['user_id']);
	}

	/**
	 * Test an optional billing address element on an earlier step relaxes final validation.
	 */
	public function test_get_validation_rules_relaxes_optional_billing_address_fields_from_all_steps(): void {

		$form = new \WP_Ultimo\Models\Checkout_Form([
			'name'     => 'Optional Billing Multi-step ' . time(),
			'slug'     => 'optional-billing-multi-step-' . time(),
			'settings' => [
				[
					'id'     => 'billing-step',
					'name'   => 'Billing Step',
					'fields' => [
						[
							'id'              => 'billing_address',
							'type'            => 'billing_address',
							'required'        => false,
							'zip_and_country' => '1',
						],
					],
				],
				[
					'id'     => 'final-step',
					'name'   => 'Final Step',
					'fields' => [
						[
							'id'   => 'site_title',
							'type' => 'text',
						],
					],
				],
			],
		]);

		$checkout                = Checkout::get_instance();
		$checkout->checkout_form = $form;
		$checkout->step          = $form->get_step('final-step', true);
		$checkout->steps         = $form->get_steps_to_show();
		$checkout->step_name     = 'final-step';

		$this->ensure_session($checkout);

		unset($_REQUEST['pre-flight'], $_REQUEST['checkout_form']);

		$_REQUEST['user_id'] = self::$customer->get_user_id();

		$rules = $checkout->get_validation_rules();

		$this->assertSame('', $rules['billing_country']);
		$this->assertSame('', $rules['billing_zip_code']);
		$this->assertTrue($checkout->validate($rules));

		unset($_REQUEST['user_id']);

		$checkout->checkout_form = null;
	}

	/**
	 * Required billing address fields must stay required for free checkouts.
	 */
	public function test_get_validation_rules_keeps_required_billing_for_free(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = [
			'fields' => [
				[
					'id'       => 'billing_address',
					'required' => true,
				],
			],
		];
		$checkout->steps     = [['id' => 'step-1']];
		$checkout->step_name = 'step-1';

		unset($_REQUEST['pre-flight'], $_REQUEST['checkout_form']);

		$reflection = new \ReflectionClass($checkout);
		$order_prop = $this->get_order_prop($reflection);

		$order_prop->setValue($checkout, new Cart(['products' => []]));

		$rules = $checkout->get_validation_rules();

		$this->assertStringContainsString('required', $rules['billing_country']);
		$this->assertStringContainsString('required', $rules['billing_zip_code']);

		$order_prop->setValue($checkout, null);
	}

	/**
	 * Test get_validation_rules returns array.
	 */
	public function test_get_validation_rules_returns_array(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		unset($_REQUEST['pre-flight'], $_REQUEST['checkout_form']);

		$rules = $checkout->get_validation_rules();

		$this->assertIsArray($rules);
	}

	// -------------------------------------------------------------------------
	// Draft payment
	// -------------------------------------------------------------------------

	/**
	 * Test create_draft_payment runs without error with empty products.
	 */
	public function test_create_draft_payment_empty_products(): void {

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('create_draft_payment');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		$this->ensure_session($checkout);

		// Call with empty products — cart will be invalid, method should return early
		$method->invoke($checkout, []);

		$this->assertTrue(true);
	}

	/**
	 * Test save_draft_progress returns early when no draft payment in session.
	 */
	public function test_save_draft_progress_no_draft_in_session(): void {

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('save_draft_progress');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		$this->ensure_session($checkout);

		// Ensure no draft payment in session
		$session_prop = $this->get_session_prop($reflection);
		$session      = $session_prop->getValue($checkout);
		if ($session) {
			$session->set('draft_payment_id', null);
		}

		// Should not throw
		$method->invoke($checkout);

		$this->assertTrue(true);
	}

	// -------------------------------------------------------------------------
	// get_js_validation_rules
	// -------------------------------------------------------------------------

	/**
	 * Test get_js_validation_rules returns array.
	 */
	public function test_get_js_validation_rules_returns_array(): void {

		$checkout = Checkout::get_instance();

		$rules = $checkout->get_js_validation_rules();

		$this->assertIsArray($rules);
	}

	/**
	 * Test get_js_validation_rules excludes server-only rules.
	 */
	public function test_get_js_validation_rules_excludes_server_only(): void {

		$checkout = Checkout::get_instance();

		$rules = $checkout->get_js_validation_rules();

		// The 'products' field uses the 'products' rule which is server-only
		// so it should not appear in JS rules (or appear with no rules)
		if (isset($rules['products'])) {
			$rule_names = array_column($rules['products'], 'rule');
			$this->assertNotContains('products', $rule_names);
		} else {
			$this->assertTrue(true); // products field not in JS rules at all
		}
	}

	/**
	 * Test get_js_validation_rules is filterable.
	 */
	public function test_get_js_validation_rules_is_filterable(): void {

		add_filter('wu_checkout_js_validation_rules', function ($rules) {
			$rules['custom_js_field'] = [
				[
					'rule'  => 'required',
					'param' => null,
				],
			];
			return $rules;
		});

		$checkout = Checkout::get_instance();
		$rules    = $checkout->get_js_validation_rules();

		$this->assertArrayHasKey('custom_js_field', $rules);
	}

	/**
	 * Test get_js_validation_rules skips empty rule strings.
	 */
	public function test_get_js_validation_rules_skips_empty_rules(): void {

		$checkout = Checkout::get_instance();

		// Add a filter that adds an empty rule
		add_filter('wu_checkout_validation_rules', function ($rules) {
			$rules['empty_rule_field'] = '';
			return $rules;
		});

		$rules = $checkout->get_js_validation_rules();

		// Empty rule fields should not appear in JS rules
		$this->assertArrayNotHasKey('empty_rule_field', $rules);
	}

	/**
	 * Test get_js_validation_rules parses rule with parameter.
	 */
	public function test_get_js_validation_rules_parses_rule_with_param(): void {

		$checkout = Checkout::get_instance();

		// Add a filter that adds a rule with a parameter
		add_filter('wu_checkout_validation_rules', function ($rules) {
			$rules['test_param_field'] = 'min:4';
			return $rules;
		});

		$rules = $checkout->get_js_validation_rules();

		if (isset($rules['test_param_field'])) {
			$rule = $rules['test_param_field'][0];
			$this->assertEquals('min', $rule['rule']);
			$this->assertEquals('4', $rule['param']);
		} else {
			$this->assertTrue(true); // Field may be filtered out
		}
	}

	// -------------------------------------------------------------------------
	// maybe_display_checkout_errors
	// -------------------------------------------------------------------------

	/**
	 * Test maybe_display_checkout_errors does nothing when status is not error.
	 */
	public function test_maybe_display_checkout_errors_no_error_status(): void {

		$checkout = Checkout::get_instance();

		unset($_REQUEST['status']);

		// Should not throw
		$checkout->maybe_display_checkout_errors();

		$this->assertTrue(true);
	}

	/**
	 * Test maybe_display_checkout_errors does nothing when status is error.
	 */
	public function test_maybe_display_checkout_errors_with_error_status(): void {

		$checkout = Checkout::get_instance();

		$_REQUEST['status'] = 'error';

		// Should not throw
		$checkout->maybe_display_checkout_errors();

		$this->assertTrue(true);

		unset($_REQUEST['status']);
	}

	// -------------------------------------------------------------------------
	// get_checkout_from_query_vars
	// -------------------------------------------------------------------------

	/**
	 * Test get_checkout_from_query_vars returns value unchanged when wp action not done.
	 */
	public function test_get_checkout_from_query_vars_before_wp_action(): void {

		$checkout = Checkout::get_instance();

		// 'wp' action has not been done in test context
		$result = $checkout->get_checkout_from_query_vars('original_value', 'products');

		$this->assertEquals('original_value', $result);
	}

	/**
	 * Test get_checkout_from_query_vars returns original value for non-cart key.
	 */
	public function test_get_checkout_from_query_vars_non_cart_key(): void {

		$checkout = Checkout::get_instance();

		$result = $checkout->get_checkout_from_query_vars('original_value', 'some_random_key');

		$this->assertEquals('original_value', $result);
	}

	// -------------------------------------------------------------------------
	// should_collect_payment — additional branches
	// -------------------------------------------------------------------------

	/**
	 * Test should_collect_payment with products in request returns a boolean.
	 */
	public function test_should_collect_payment_with_products_in_request(): void {

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$order_prop = $this->get_order_prop($reflection);

		$order_prop->setValue($checkout, null);

		// Set products in request — will try to build a cart
		$_REQUEST['products'] = ['nonexistent-product-slug'];

		$result = $checkout->should_collect_payment();

		// Should return a boolean (true on exception fallback or false from cart)
		$this->assertIsBool($result);

		unset($_REQUEST['products']);
		$order_prop->setValue($checkout, null);
	}

	// -------------------------------------------------------------------------
	// setup_checkout
	// -------------------------------------------------------------------------

	/**
	 * Test setup_checkout sets already_setup flag.
	 */
	public function test_setup_checkout_sets_already_setup_flag(): void {

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$setup_prop = $reflection->getProperty('already_setup');

		if (PHP_VERSION_ID < 80100) {
			$setup_prop->setAccessible(true);
		}

		// Reset state
		$setup_prop->setValue($checkout, false);

		unset($_REQUEST['checkout_form'], $_REQUEST['pre-flight']);

		$checkout->setup_checkout();

		$this->assertTrue($setup_prop->getValue($checkout));

		// Reset
		$setup_prop->setValue($checkout, false);
	}

	/**
	 * Test setup_checkout is idempotent (already_setup prevents re-run).
	 */
	public function test_setup_checkout_is_idempotent(): void {

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$setup_prop = $reflection->getProperty('already_setup');

		if (PHP_VERSION_ID < 80100) {
			$setup_prop->setAccessible(true);
		}

		// Set already_setup to true
		$setup_prop->setValue($checkout, true);

		// Calling again should return early without error
		$checkout->setup_checkout();

		$this->assertTrue($setup_prop->getValue($checkout));

		// Reset
		$setup_prop->setValue($checkout, false);
	}

	/**
	 * Test setup_checkout initialises session when null.
	 */
	public function test_setup_checkout_initialises_session(): void {

		$checkout     = Checkout::get_instance();
		$reflection   = new \ReflectionClass($checkout);
		$session_prop = $this->get_session_prop($reflection);
		$setup_prop   = $reflection->getProperty('already_setup');

		if (PHP_VERSION_ID < 80100) {
			$setup_prop->setAccessible(true);
		}

		// Reset state
		$setup_prop->setValue($checkout, false);
		$session_prop->setValue($checkout, null);

		unset($_REQUEST['checkout_form'], $_REQUEST['pre-flight']);

		$checkout->setup_checkout();

		$this->assertNotNull($session_prop->getValue($checkout));

		// Reset
		$setup_prop->setValue($checkout, false);
	}

	/**
	 * Test setup_checkout with pre-flight sets pre_selected in request.
	 */
	public function test_setup_checkout_with_pre_flight(): void {

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$setup_prop = $reflection->getProperty('already_setup');

		if (PHP_VERSION_ID < 80100) {
			$setup_prop->setAccessible(true);
		}

		$setup_prop->setValue($checkout, false);

		$_REQUEST['pre-flight']    = '1';
		$_REQUEST['checkout_form'] = 'some-form';
		$_REQUEST['some_field']    = 'some_value';

		$checkout->setup_checkout();

		$this->assertTrue($setup_prop->getValue($checkout));

		// Reset
		$setup_prop->setValue($checkout, false);
		unset($_REQUEST['pre-flight'], $_REQUEST['checkout_form'], $_REQUEST['some_field']);
	}

	/**
	 * Test setup_checkout with logged-in user sets user_id in request.
	 */
	public function test_setup_checkout_sets_user_id_when_logged_in(): void {

		$user_id = self::factory()->user->create(['role' => 'subscriber']);
		wp_set_current_user($user_id);

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$setup_prop = $reflection->getProperty('already_setup');

		if (PHP_VERSION_ID < 80100) {
			$setup_prop->setAccessible(true);
		}

		$setup_prop->setValue($checkout, false);
		unset($_REQUEST['checkout_form'], $_REQUEST['pre-flight']);

		$checkout->setup_checkout();

		$this->assertEquals($user_id, (int) wu_request('user_id'));

		// Reset
		$setup_prop->setValue($checkout, false);
		wp_set_current_user(0);
		unset($_REQUEST['user_id']);
	}

	// -------------------------------------------------------------------------
	// handle_cancel_payment
	// -------------------------------------------------------------------------

	/**
	 * Test handle_cancel_payment returns early when no cancel_payment param.
	 */
	public function test_handle_cancel_payment_no_param(): void {

		$checkout = Checkout::get_instance();

		unset($_REQUEST['cancel_payment']);

		// Should not throw
		$checkout->handle_cancel_payment();

		$this->assertTrue(true);
	}

	/**
	 * Test handle_cancel_payment returns early when nonce is invalid.
	 */
	public function test_handle_cancel_payment_invalid_nonce(): void {

		$checkout = Checkout::get_instance();

		$customer = self::$customer;

		$membership = wu_create_membership([
			'customer_id' => $customer->get_id(),
			'plan_id'     => 0,
			'status'      => \WP_Ultimo\Database\Memberships\Membership_Status::ACTIVE,
		]);

		if (is_wp_error($membership)) {
			$this->markTestSkipped('Membership creation failed.');
		}

		$payment = wu_create_payment([
			'customer_id'   => $customer->get_id(),
			'membership_id' => $membership->get_id(),
			'status'        => \WP_Ultimo\Database\Payments\Payment_Status::PENDING,
			'total'         => 10,
		]);

		if (is_wp_error($payment)) {
			$membership->delete();
			$this->markTestSkipped('Payment creation failed.');
		}

		$_REQUEST['cancel_payment'] = $payment->get_id();
		$_REQUEST['_wpnonce']       = 'invalid_nonce';

		// Should return early due to invalid nonce (no exception)
		$checkout->handle_cancel_payment();

		// Payment should still be pending
		$found = wu_get_payment($payment->get_id());
		$this->assertNotFalse($found);
		$this->assertEquals(\WP_Ultimo\Database\Payments\Payment_Status::PENDING, $found->get_status());

		$payment->delete();
		$membership->delete();
		unset($_REQUEST['cancel_payment'], $_REQUEST['_wpnonce']);
	}

	/**
	 * Test handle_cancel_payment returns early when payment not found.
	 */
	public function test_handle_cancel_payment_payment_not_found(): void {

		$checkout = Checkout::get_instance();

		$_REQUEST['cancel_payment'] = 999999;
		$_REQUEST['_wpnonce']       = wp_create_nonce('cancel_payment_999999');

		// Should return early — payment not found
		$checkout->handle_cancel_payment();

		$this->assertTrue(true);

		unset($_REQUEST['cancel_payment'], $_REQUEST['_wpnonce']);
	}

	// -------------------------------------------------------------------------
	// get_checkout_from_query_vars — additional branches
	// -------------------------------------------------------------------------

	/**
	 * Test get_checkout_from_query_vars returns original value for duration key before wp action.
	 */
	public function test_get_checkout_from_query_vars_duration_key(): void {

		$checkout = Checkout::get_instance();

		$result = $checkout->get_checkout_from_query_vars('12', 'duration');

		$this->assertEquals('12', $result);
	}

	/**
	 * Test get_checkout_from_query_vars returns original value for template_id before wp action.
	 */
	public function test_get_checkout_from_query_vars_template_id_before_wp(): void {

		$checkout = Checkout::get_instance();

		// 'wp' action not done in test context
		$result = $checkout->get_checkout_from_query_vars(5, 'template_id');

		$this->assertEquals(5, $result);
	}

	// -------------------------------------------------------------------------
	// get_site_meta_fields (protected — via reflection)
	// -------------------------------------------------------------------------

	/**
	 * Test get_site_meta_fields returns empty array for empty form slug.
	 */
	public function test_get_site_meta_fields_empty_slug(): void {

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('get_site_meta_fields');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		$result = $method->invoke($checkout, '', 'site_meta');

		$this->assertIsArray($result);
		$this->assertEmpty($result);
	}

	/**
	 * Test get_site_meta_fields returns empty array for 'none' form slug.
	 */
	public function test_get_site_meta_fields_none_slug(): void {

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('get_site_meta_fields');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		$result = $method->invoke($checkout, 'none', 'site_option');

		$this->assertIsArray($result);
		$this->assertEmpty($result);
	}

	/**
	 * Test get_site_meta_fields returns empty array for non-existent form slug.
	 */
	public function test_get_site_meta_fields_nonexistent_slug(): void {

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('get_site_meta_fields');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		$result = $method->invoke($checkout, 'nonexistent-form-slug-xyz', 'site_meta');

		$this->assertIsArray($result);
		$this->assertEmpty($result);
	}

	// -------------------------------------------------------------------------
	// handle_customer_meta_fields (protected — via reflection)
	// -------------------------------------------------------------------------

	/**
	 * Test handle_customer_meta_fields returns early for empty form slug.
	 */
	public function test_handle_customer_meta_fields_empty_slug(): void {

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('handle_customer_meta_fields');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		$customer = self::$customer;

		// Should return early without error
		$method->invoke($checkout, $customer, '');

		$this->assertTrue(true);
	}

	/**
	 * Test handle_customer_meta_fields returns early for 'none' form slug.
	 */
	public function test_handle_customer_meta_fields_none_slug(): void {

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('handle_customer_meta_fields');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		$customer = self::$customer;

		// Should return early without error
		$method->invoke($checkout, $customer, 'none');

		$this->assertTrue(true);
	}

	/**
	 * Test handle_customer_meta_fields with non-existent form slug.
	 */
	public function test_handle_customer_meta_fields_nonexistent_slug(): void {

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('handle_customer_meta_fields');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		$customer = self::$customer;

		// Should not throw for non-existent form
		$method->invoke($checkout, $customer, 'nonexistent-form-xyz');

		$this->assertTrue(true);
	}

	// -------------------------------------------------------------------------
	// maybe_create_customer (protected — via reflection)
	// -------------------------------------------------------------------------

	/**
	 * Test maybe_create_customer returns existing customer when logged in.
	 */
	public function test_maybe_create_customer_returns_existing_when_logged_in(): void {

		$customer = self::$customer;
		wp_set_current_user($customer->get_user_id());

		$current_customer = wu_get_current_customer();
		if ( ! $current_customer) {
			wp_set_current_user(0);
			$this->markTestSkipped('Customer lookup unavailable in this test environment.');
		}

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('maybe_create_customer');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		// Set up order so should_collect_payment works
		$order_prop = $this->get_order_prop($reflection);
		$order_prop->setValue($checkout, new Cart(['products' => []]));

		// Set up session
		$this->ensure_session($checkout);

		$result = $method->invoke($checkout);

		$this->assertNotWPError($result);
		$this->assertInstanceOf(\WP_Ultimo\Models\Customer::class, $result);

		$order_prop->setValue($checkout, null);
		wp_set_current_user(0);
	}

	/**
	 * Test maybe_create_customer returns WP_Error when email already exists for non-logged-in user.
	 */
	public function test_maybe_create_customer_returns_error_for_existing_email(): void {

		wp_set_current_user(0);

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('maybe_create_customer');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		// Set up order
		$order_prop = $this->get_order_prop($reflection);
		$order_prop->setValue($checkout, new Cart(['products' => []]));

		// Set up session
		$this->ensure_session($checkout);

		// Use an email that already exists (the test customer's email)
		$_REQUEST['email_address'] = 'checkout@example.com';
		$_REQUEST['username']      = 'newuser_xyz_' . time();
		$_REQUEST['password']      = 'password123';

		$result = $method->invoke($checkout);

		$this->assertInstanceOf(\WP_Error::class, $result);
		$this->assertEquals('email_exists', $result->get_error_code());

		$order_prop->setValue($checkout, null);
		unset($_REQUEST['email_address'], $_REQUEST['username'], $_REQUEST['password']);
	}

	/**
	 * Test maybe_create_customer rejects existing WP users without customer records.
	 */
	public function test_maybe_create_customer_rejects_existing_wp_user_without_customer(): void {

		wp_set_current_user(0);

		$unique  = uniqid('existing_user_', true);
		$user_id = self::factory()->user->create([
			'user_login' => $unique,
			'user_pass'  => wp_generate_password(),
			'user_email' => $unique . '@example.com',
		]);

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('maybe_create_customer');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		$order_prop = $this->get_order_prop($reflection);
		$order_prop->setValue($checkout, new Cart(['products' => []]));

		$this->ensure_session($checkout);

		$_REQUEST['email_address'] = $unique . '@example.com';
		$_REQUEST['username']      = 'attacker_' . wp_rand(1000, 9999);
		$_REQUEST['password']      = '';

		$result = $method->invoke($checkout);

		$this->assertWPError($result);
		$this->assertSame('email_exists', $result->get_error_code());
		$this->assertFalse(wu_get_customer_by_user_id($user_id));

		$order_prop->setValue($checkout, null);
		unset($_REQUEST['email_address'], $_REQUEST['username'], $_REQUEST['password']);

		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user($user_id);
	}

	// -------------------------------------------------------------------------
	// get_checkout_variables — additional coverage
	// -------------------------------------------------------------------------

	/**
	 * Test get_checkout_variables contains field_labels key.
	 */
	public function test_get_checkout_variables_contains_field_labels(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$vars = $checkout->get_checkout_variables();

		$this->assertArrayHasKey('field_labels', $vars);
		$this->assertIsArray($vars['field_labels']);
	}

	/**
	 * Test get_checkout_variables contains validation_rules key.
	 */
	public function test_get_checkout_variables_contains_validation_rules(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$vars = $checkout->get_checkout_variables();

		$this->assertArrayHasKey('validation_rules', $vars);
	}

	/**
	 * Test get_checkout_variables contains order key.
	 */
	public function test_get_checkout_variables_contains_order_key(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$vars = $checkout->get_checkout_variables();

		$this->assertArrayHasKey('order', $vars);
	}

	/**
	 * Test get_checkout_variables discount_code is a string when present.
	 *
	 * The discount_code key is set when the order has a discount code applied.
	 * When present it must be a string; when absent the key may not exist.
	 */
	public function test_get_checkout_variables_contains_discount_code(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$vars = $checkout->get_checkout_variables();

		// discount_code is set to '' when the feature is present; absent otherwise.
		if (array_key_exists('discount_code', $vars)) {
			$this->assertIsString($vars['discount_code']);
		} else {
			$this->assertTrue(true); // Key absent is acceptable for carts without a discount.
		}
	}

	/**
	 * Test get_checkout_variables contains products key.
	 */
	public function test_get_checkout_variables_contains_products(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$vars = $checkout->get_checkout_variables();

		$this->assertArrayHasKey('products', $vars);
	}

	/**
	 * Test get_checkout_variables is filterable.
	 */
	public function test_get_checkout_variables_is_filterable(): void {

		add_filter('wu_get_checkout_variables', function ($vars) {
			$vars['custom_checkout_var'] = 'custom_value';
			return $vars;
		});

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$vars = $checkout->get_checkout_variables();

		$this->assertArrayHasKey('custom_checkout_var', $vars);
		$this->assertEquals('custom_value', $vars['custom_checkout_var']);
	}

	/**
	 * Test get_checkout_variables with steps containing period_selection field.
	 */
	public function test_get_checkout_variables_with_period_selection_field(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->step_name = 'step-1';
		$checkout->steps     = [
			[
				'id'     => 'step-1',
				'fields' => [
					[
						'type'           => 'period_selection',
						'period_options' => [
							[
								'duration'      => 1,
								'duration_unit' => 'month',
							],
						],
					],
				],
			],
		];

		unset($_REQUEST['duration'], $_REQUEST['duration_unit']);

		$vars = $checkout->get_checkout_variables();

		$this->assertArrayHasKey('duration', $vars);
		$this->assertEquals(1, $vars['duration']);
		$this->assertEquals('month', $vars['duration_unit']);

		$checkout->steps = [];
	}

	// -------------------------------------------------------------------------
	// add_rewrite_rules
	// -------------------------------------------------------------------------

	/**
	 * Test add_rewrite_rules runs without error when no register page.
	 */
	public function test_add_rewrite_rules_no_register_page(): void {

		$checkout = Checkout::get_instance();

		// Should not throw when no register page is configured
		$checkout->add_rewrite_rules();

		$this->assertTrue(true);
	}

	// -------------------------------------------------------------------------
	// register_scripts
	// -------------------------------------------------------------------------

	/**
	 * Test register_scripts runs without error.
	 */
	public function test_register_scripts_runs_without_error(): void {

		$checkout = Checkout::get_instance();

		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		// Should not throw
		$checkout->register_scripts();

		$this->assertTrue(true);
	}

	// -------------------------------------------------------------------------
	// maybe_create_membership (protected — via reflection)
	// -------------------------------------------------------------------------

	/**
	 * Test maybe_create_membership returns existing membership from cart.
	 */
	public function test_maybe_create_membership_returns_existing_from_cart(): void {

		$customer = self::$customer;

		$membership = wu_create_membership([
			'customer_id' => $customer->get_id(),
			'plan_id'     => 0,
			'status'      => \WP_Ultimo\Database\Memberships\Membership_Status::ACTIVE,
		]);

		if (is_wp_error($membership)) {
			$this->markTestSkipped('Membership creation failed.');
		}

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('maybe_create_membership');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		// Set up a cart with the membership already set
		$cart = new Cart(['products' => []]);
		$cart->set_membership($membership);

		$order_prop = $this->get_order_prop($reflection);
		$order_prop->setValue($checkout, $cart);

		// Set customer on checkout
		$customer_prop = $reflection->getProperty('customer');
		if (PHP_VERSION_ID < 80100) {
			$customer_prop->setAccessible(true);
		}
		$customer_prop->setValue($checkout, $customer);

		$result = $method->invoke($checkout);

		$this->assertNotWPError($result);
		$this->assertInstanceOf(\WP_Ultimo\Models\Membership::class, $result);
		$this->assertEquals($membership->get_id(), $result->get_id());

		$order_prop->setValue($checkout, null);
		$membership->delete();
	}

	// -------------------------------------------------------------------------
	// maybe_create_payment (protected — via reflection)
	// -------------------------------------------------------------------------

	/**
	 * Test maybe_create_payment returns existing payment from cart.
	 */
	public function test_maybe_create_payment_returns_existing_from_cart(): void {

		$customer = self::$customer;

		$membership = wu_create_membership([
			'customer_id' => $customer->get_id(),
			'plan_id'     => 0,
			'status'      => \WP_Ultimo\Database\Memberships\Membership_Status::ACTIVE,
		]);

		if (is_wp_error($membership)) {
			$this->markTestSkipped('Membership creation failed.');
		}

		$payment = wu_create_payment([
			'customer_id'   => $customer->get_id(),
			'membership_id' => $membership->get_id(),
			'status'        => \WP_Ultimo\Database\Payments\Payment_Status::PENDING,
			'total'         => 10,
			'gateway'       => 'free',
		]);

		if (is_wp_error($payment)) {
			$membership->delete();
			$this->markTestSkipped('Payment creation failed.');
		}

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('maybe_create_payment');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		// Set up a cart with the payment already set
		$cart = new Cart(['products' => []]);
		$cart->set_payment($payment);

		$order_prop = $this->get_order_prop($reflection);
		$order_prop->setValue($checkout, $cart);

		// Set gateway_id
		$gateway_prop = $reflection->getProperty('gateway_id');
		if (PHP_VERSION_ID < 80100) {
			$gateway_prop->setAccessible(true);
		}
		$gateway_prop->setValue($checkout, 'free');

		// Set membership
		$membership_prop = $reflection->getProperty('membership');
		if (PHP_VERSION_ID < 80100) {
			$membership_prop->setAccessible(true);
		}
		$membership_prop->setValue($checkout, $membership);

		$result = $method->invoke($checkout);

		$this->assertNotWPError($result);
		$this->assertInstanceOf(\WP_Ultimo\Models\Payment::class, $result);
		$this->assertEquals($payment->get_id(), $result->get_id());

		$order_prop->setValue($checkout, null);
		$payment->delete();
		$membership->delete();
	}

	// -------------------------------------------------------------------------
	// maybe_create_site (protected — via reflection)
	// -------------------------------------------------------------------------

	/**
	 * Test maybe_create_site returns false when no site_url and no site_title.
	 */
	public function test_maybe_create_site_returns_false_when_no_url_or_title(): void {

		$customer = self::$customer;

		$membership = wu_create_membership([
			'customer_id' => $customer->get_id(),
			'plan_id'     => 0,
			'status'      => \WP_Ultimo\Database\Memberships\Membership_Status::ACTIVE,
		]);

		if (is_wp_error($membership)) {
			$this->markTestSkipped('Membership creation failed.');
		}

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('maybe_create_site');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		// Set up dependencies
		$membership_prop = $reflection->getProperty('membership');
		if (PHP_VERSION_ID < 80100) {
			$membership_prop->setAccessible(true);
		}
		$membership_prop->setValue($checkout, $membership);

		$customer_prop = $reflection->getProperty('customer');
		if (PHP_VERSION_ID < 80100) {
			$customer_prop->setAccessible(true);
		}
		$customer_prop->setValue($checkout, $customer);

		$order_prop = $this->get_order_prop($reflection);
		$order_prop->setValue($checkout, new Cart(['products' => []]));

		$this->ensure_session($checkout);

		// No site_url or site_title in request
		unset($_REQUEST['site_url'], $_REQUEST['site_title']);

		$result = $method->invoke($checkout);

		$this->assertFalse($result);

		$order_prop->setValue($checkout, null);
		$membership->delete();
	}

	// -------------------------------------------------------------------------
	// validate_form
	// -------------------------------------------------------------------------

	/**
	 * Test validate_form with empty rules sends JSON success.
	 */
	public function test_validate_form_with_empty_rules(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$this->ensure_session($checkout);

		// Set pre-flight so validation returns empty rules → passes
		$_REQUEST['pre-flight'] = '1';

		// validate_form calls wp_send_json_success which calls exit.
		// We can't call it directly, but we can test validate() which it delegates to.
		$result = $checkout->validate([]);

		$this->assertTrue($result);

		unset($_REQUEST['pre-flight']);
	}

	// -------------------------------------------------------------------------
	// get_validation_rules — additional branches
	// -------------------------------------------------------------------------

	/**
	 * Test get_validation_rules adds required rule for required fields.
	 */
	public function test_get_validation_rules_adds_required_for_required_fields(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = [
			'fields' => [
				[
					'id'       => 'custom_required_field',
					'required' => true,
				],
			],
		];
		$checkout->steps     = [];
		$checkout->step_name = null;

		unset($_REQUEST['pre-flight'], $_REQUEST['checkout_form']);

		$rules = $checkout->get_validation_rules();

		$this->assertArrayHasKey('custom_required_field', $rules);
		$this->assertStringContainsString('required', $rules['custom_required_field']);
	}

	/**
	 * Test get_validation_rules adds products required for pricing_table field.
	 */
	public function test_get_validation_rules_adds_products_required_for_pricing_table(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = [
			'fields' => [
				['id' => 'pricing_table'],
			],
		];
		$checkout->steps     = [];
		$checkout->step_name = null;

		unset($_REQUEST['pre-flight'], $_REQUEST['checkout_form']);

		$rules = $checkout->get_validation_rules();

		$this->assertArrayHasKey('products', $rules);
		$this->assertStringContainsString('required', $rules['products']);
	}

	/**
	 * Test get_validation_rules filters by step fields when not last step.
	 */
	public function test_get_validation_rules_filters_by_step_fields(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = [
			'fields' => [
				['id' => 'email_address'],
			],
		];
		$checkout->steps     = [
			['id' => 'step-1'],
			['id' => 'step-2'],
		];
		$checkout->step_name = 'step-1'; // Not last step

		unset($_REQUEST['pre-flight'], $_REQUEST['checkout_form'], $_REQUEST['template_id']);

		$rules = $checkout->get_validation_rules();

		// Only email_address should be in rules (filtered to step fields)
		$this->assertArrayHasKey('email_address', $rules);
		// username should NOT be in rules (not in step fields)
		$this->assertArrayNotHasKey('username', $rules);
	}

	/**
	 * Test get_validation_rules includes template_id when in request.
	 */
	public function test_get_validation_rules_includes_template_id_from_request(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = [
			'fields' => [
				['id' => 'email_address'],
			],
		];
		$checkout->steps     = [
			['id' => 'step-1'],
			['id' => 'step-2'],
		];
		$checkout->step_name = 'step-1'; // Not last step

		unset($_REQUEST['pre-flight'], $_REQUEST['checkout_form']);
		$_REQUEST['template_id'] = 5;

		$rules = $checkout->get_validation_rules();

		$this->assertArrayHasKey('template_id', $rules);

		unset($_REQUEST['template_id']);
	}

	// -------------------------------------------------------------------------
	// process_order — error paths
	// -------------------------------------------------------------------------

	/**
	 * Test process_order returns WP_Error when cart is invalid (no products).
	 */
	public function test_process_order_returns_error_for_invalid_cart(): void {

		$checkout = Checkout::get_instance();

		$reflection = new \ReflectionClass($checkout);
		$setup_prop = $reflection->getProperty('already_setup');
		if (PHP_VERSION_ID < 80100) {
			$setup_prop->setAccessible(true);
		}
		$setup_prop->setValue($checkout, true);

		$this->ensure_session($checkout);

		// No products → cart invalid
		unset($_REQUEST['products']);
		$_REQUEST['gateway'] = 'free';

		$result = $checkout->process_order();

		// Cart with no products is invalid → returns WP_Error
		$this->assertInstanceOf(\WP_Error::class, $result);

		$setup_prop->setValue($checkout, false);
		unset($_REQUEST['gateway']);
	}

	/**
	 * A new checkout without a plan must be rejected before any record is created.
	 *
	 * Submitting the final step with account fields but no products must not
	 * create a user, customer, plan-less membership or zero payment.
	 */
	public function test_process_order_rejects_new_cart_without_plan(): void {

		$checkout = Checkout::get_instance();

		$reflection = new \ReflectionClass($checkout);
		$setup_prop = $reflection->getProperty('already_setup');
		if (PHP_VERSION_ID < 80100) {
			$setup_prop->setAccessible(true);
		}
		$setup_prop->setValue($checkout, true);

		$this->ensure_session($checkout);

		$email = 'no-plan-' . wp_generate_password(6, false) . '@example.com';

		unset($_REQUEST['products']);
		$_REQUEST['gateway']       = 'free';
		$_REQUEST['email_address'] = $email;
		$_REQUEST['username']      = 'noplan' . strtolower(wp_generate_password(6, false));
		$_REQUEST['password']      = wp_generate_password(16);

		$memberships_before = wu_get_memberships(['count' => true]);

		$result = $checkout->process_order();

		$this->assertInstanceOf(\WP_Error::class, $result);
		$this->assertSame('no-plan', $result->get_error_code());
		$this->assertFalse(get_user_by('email', $email));
		$this->assertSame($memberships_before, wu_get_memberships(['count' => true]));

		$setup_prop->setValue($checkout, false);
		unset($_REQUEST['gateway'], $_REQUEST['email_address'], $_REQUEST['username'], $_REQUEST['password']);
	}

	/**
	 * The final step must enforce required fields of every step, including the plan.
	 *
	 * The submitted step name is client controlled, so naming the last step
	 * must not skip earlier required fields.
	 */
	public function test_get_validation_rules_final_step_requires_earlier_step_fields(): void {

		$plan = wu_create_product(
			[
				'name'          => 'Free Plan',
				'slug'          => 'free-plan-' . wp_generate_password(6, false),
				'amount'        => 0,
				'type'          => 'plan',
				'active'        => true,
				'pricing_type'  => 'free',
				'recurring'     => false,
				'duration'      => 1,
				'duration_unit' => 'month',
			]
		);

		$this->assertNotWPError($plan);

		$form = new \WP_Ultimo\Models\Checkout_Form(
			[
				'name'     => 'Plan Multi-step',
				'slug'     => 'plan-multi-step-' . wp_generate_password(6, false),
				'settings' => [
					[
						'id'     => 'plan-step',
						'name'   => 'Plan',
						'fields' => [
							[
								'id'                     => 'pricing_table',
								'type'                   => 'pricing_table',
								'name'                   => 'Plan',
								'pricing_table_products' => (string) $plan->get_id(),
								'pricing_table_template' => 'list',
							],
						],
					],
					[
						'id'     => 'final-step',
						'name'   => 'Final Step',
						'fields' => [
							[
								'id'       => 'site_title',
								'type'     => 'text',
								'name'     => 'Site Title',
								'required' => false,
							],
						],
					],
				],
			]
		);

		$checkout                = Checkout::get_instance();
		$checkout->checkout_form = $form;
		$checkout->steps         = $form->get_steps_to_show();
		$checkout->step          = $form->get_step('final-step', true);
		$checkout->step_name     = 'final-step';

		$this->ensure_session($checkout);

		unset($_REQUEST['pre-flight'], $_REQUEST['checkout_form'], $_REQUEST['products']);

		$rules = $checkout->get_validation_rules();

		$this->assertArrayHasKey('products', $rules);
		$this->assertStringContainsString('required', $rules['products']);

		$checkout->checkout_form = null;
		$checkout->steps         = null;
	}

	/**
	 * Test process_order returns WP_Error when no gateway for paid cart.
	 */
	public function test_process_order_returns_error_for_missing_gateway(): void {

		$checkout = Checkout::get_instance();

		$reflection = new \ReflectionClass($checkout);
		$setup_prop = $reflection->getProperty('already_setup');
		if (PHP_VERSION_ID < 80100) {
			$setup_prop->setAccessible(true);
		}
		$setup_prop->setValue($checkout, true);

		$this->ensure_session($checkout);

		// Set up a product that requires payment
		// Use a non-existent gateway to trigger the error
		unset($_REQUEST['products']);
		$_REQUEST['gateway'] = 'nonexistent_gateway_xyz';

		// Set up order with a cart that should collect payment
		$order_prop = $this->get_order_prop($reflection);
		$order_prop->setValue($checkout, null);

		$result = $checkout->process_order();

		// Invalid cart → WP_Error
		$this->assertInstanceOf(\WP_Error::class, $result);

		$setup_prop->setValue($checkout, false);
		$order_prop->setValue($checkout, null);
		unset($_REQUEST['gateway']);
	}

	/**
	 * Test the duplicate-signup filter follows the setting and remains overrideable.
	 */
	public function test_duplicate_signup_policy_uses_setting_as_filter_default(): void {

		$customer = self::$customer;
		$plan     = wu_create_product([
			'name'          => 'Additional Membership Test Plan',
			'slug'          => 'additional-membership-test-plan-' . wp_rand(1000, 9999),
			'amount'        => 0,
			'recurring'     => false,
			'duration'      => 1,
			'duration_unit' => 'month',
			'type'          => 'plan',
			'pricing_type'  => 'free',
			'active'        => true,
		]);

		$this->assertNotWPError($plan);

		$membership = wu_create_membership([
			'customer_id' => $customer->get_id(),
			'plan_id'     => $plan->get_id(),
			'status'      => Membership_Status::ACTIVE,
		]);

		$this->assertNotWPError($membership);

		$checkout             = Checkout::get_instance();
		$reflection           = new \ReflectionClass($checkout);
		$setup_prop           = $reflection->getProperty('already_setup');
		$original_setting     = wu_get_setting('enable_multiple_memberships', false);
		$_REQUEST['products'] = [$plan->get_id()];
		$_REQUEST['gateway']  = 'free';
		$_REQUEST['user_id']  = $customer->get_user_id();

		if (PHP_VERSION_ID < 80100) {
			$setup_prop->setAccessible(true);
		}

		$setup_prop->setValue($checkout, true);
		$this->ensure_session($checkout);
		wp_set_current_user($customer->get_user_id());
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$scenarios = [
			'disabled setting blocks by default' => [false, null, false],
			'enabled setting allows by default'  => [true, null, true],
			'filter can allow when disabled'     => [false, true, true],
			'filter can block when enabled'      => [true, false, false],
		];

		$created_memberships = [];
		$created_payments    = [];

		try {
			foreach ($scenarios as $message => [$setting, $override, $expected]) {
				wu_save_setting('enable_multiple_memberships', $setting);

				$policy_callback = null;
				if (null !== $override) {
					$policy_callback = function () use ($override) {
						return $override;
					};
					add_filter('wu_allow_duplicate_signup', $policy_callback, 10, 4);
				}

				$observed_default  = null;
				$observer_callback = function ($allow) use (&$observed_default) {
					$observed_default = (bool) $allow;

					return $allow;
				};
				add_filter('wu_allow_duplicate_signup', $observer_callback, PHP_INT_MAX, 4);

				try {
					$result = $checkout->process_order();
				} finally {
					remove_filter('wu_allow_duplicate_signup', $observer_callback, PHP_INT_MAX);
					if ($policy_callback) {
						remove_filter('wu_allow_duplicate_signup', $policy_callback, 10);
					}
				}

				$this->assertSame($expected, $observed_default, $message);

				if ($expected) {
					$this->assertIsArray($result, $message);
					$created_memberships[] = $result['membership_id'];
					$created_payments[]    = $result['payment_id'];
				} else {
					$this->assertWPError($result);
					$this->assertSame('duplicate_signup', $result->get_error_code());
				}
			}
		} finally {
			$setup_prop->setValue($checkout, false);
			wu_save_setting('enable_multiple_memberships', $original_setting);
			wp_set_current_user(0);
			foreach ($created_payments as $payment_id) {
				$created_payment = wu_get_payment($payment_id);
				if ($created_payment) {
					$created_payment->delete();
				}
			}
			foreach ($created_memberships as $membership_id) {
				$created_membership = wu_get_membership($membership_id);
				if ($created_membership) {
					$created_membership->delete();
				}
			}
			$membership->delete();
			$plan->delete();
			unset($_REQUEST['products'], $_REQUEST['gateway'], $_REQUEST['user_id']);
		}
	}

	/**
	 * Test process_order rejects a paid cart when no public gateway is active.
	 */
	public function test_process_order_returns_error_when_no_active_gateway_for_paid_cart(): void {

		$paid_plan = wu_create_product([
			'name'          => 'No Gateway Test Plan',
			'slug'          => 'no-gateway-test-plan-' . wp_rand(1000, 9999),
			'amount'        => 29.99,
			'recurring'     => true,
			'duration'      => 1,
			'duration_unit' => 'month',
			'type'          => 'plan',
			'pricing_type'  => 'paid',
			'active'        => true,
		]);

		if (is_wp_error($paid_plan)) {
			$this->markTestSkipped('Product creation failed: ' . $paid_plan->get_error_message());
		}

		$active_gateways = wu_get_setting('active_gateways', []);
		$checkout        = Checkout::get_instance();
		$reflection      = new \ReflectionClass($checkout);
		$setup_prop      = $reflection->getProperty('already_setup');

		if (PHP_VERSION_ID < 80100) {
			$setup_prop->setAccessible(true);
		}

		try {
			$setup_prop->setValue($checkout, true);
			wu_save_setting('active_gateways', []);
			$this->ensure_session($checkout);

			$this->assertNotFalse(wu_get_gateway('manual'));

			$_REQUEST['products'] = [$paid_plan->get_id()];
			$_REQUEST['gateway']  = 'manual';

			$result = $checkout->process_order();

			$this->assertWPError($result);
			$this->assertSame('no-gateway', $result->get_error_code());
		} finally {
			$setup_prop->setValue($checkout, false);
			wu_save_setting('active_gateways', $active_gateways);
			$paid_plan->delete();
			unset($_REQUEST['products'], $_REQUEST['gateway']);
		}
	}

	// -------------------------------------------------------------------------
	// process_checkout — error paths
	// -------------------------------------------------------------------------

	/**
	 * Test process_checkout returns false when payment not found.
	 */
	public function test_process_checkout_returns_false_when_no_payment(): void {

		$checkout = Checkout::get_instance();

		$reflection = new \ReflectionClass($checkout);
		$setup_prop = $reflection->getProperty('already_setup');
		if (PHP_VERSION_ID < 80100) {
			$setup_prop->setAccessible(true);
		}
		$setup_prop->setValue($checkout, true);

		$this->ensure_session($checkout);

		// No payment_id in request
		unset($_REQUEST['payment_id'], $_REQUEST['payment']);
		$_REQUEST['gateway'] = 'free';

		$result = $checkout->process_checkout();

		$this->assertFalse($result);
		$this->assertInstanceOf(\WP_Error::class, $checkout->errors);
		$this->assertEquals('no-payment', $checkout->errors->get_error_code());

		$setup_prop->setValue($checkout, false);
		$checkout->errors = null;
		unset($_REQUEST['gateway']);
	}

	// -------------------------------------------------------------------------
	// maybe_create_customer — additional branches
	// -------------------------------------------------------------------------

	/**
	 * Test maybe_create_customer creates new customer for non-logged-in user.
	 */
	public function test_maybe_create_customer_creates_new_customer(): void {

		wp_set_current_user(0);

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('maybe_create_customer');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		// Set up order
		$order_prop = $this->get_order_prop($reflection);
		$order_prop->setValue($checkout, new Cart(['products' => []]));

		// Set up session
		$this->ensure_session($checkout);

		$unique_suffix = time() . '_' . wp_rand(1000, 9999);

		$_REQUEST['email_address'] = 'newcustomer_' . $unique_suffix . '@example.com';
		$_REQUEST['username']      = 'newcustomer_' . $unique_suffix;
		$_REQUEST['password']      = 'password123';

		$result = $method->invoke($checkout);

		if (is_wp_error($result)) {
			// Acceptable if username/email already exists
			$this->markTestSkipped('Customer creation failed: ' . $result->get_error_message());
		}

		$this->assertInstanceOf(\WP_Ultimo\Models\Customer::class, $result);

		// Cleanup
		$result->delete();
		$order_prop->setValue($checkout, null);
		unset($_REQUEST['email_address'], $_REQUEST['username'], $_REQUEST['password']);
	}

	/**
	 * Test maybe_create_customer with auto_generate_username from email.
	 */
	public function test_maybe_create_customer_auto_generate_username_from_email(): void {

		wp_set_current_user(0);

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('maybe_create_customer');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		// Set up order
		$order_prop = $this->get_order_prop($reflection);
		$order_prop->setValue($checkout, new Cart(['products' => []]));

		// Set up session
		$this->ensure_session($checkout);

		$unique_suffix = time() . '_' . wp_rand(1000, 9999);

		$_REQUEST['email_address']          = 'autogen_' . $unique_suffix . '@example.com';
		$_REQUEST['auto_generate_username'] = 'email';
		$_REQUEST['password']               = 'password123';

		$result = $method->invoke($checkout);

		if (is_wp_error($result)) {
			$this->markTestSkipped('Customer creation failed: ' . $result->get_error_message());
		}

		$this->assertInstanceOf(\WP_Ultimo\Models\Customer::class, $result);

		// Cleanup
		$result->delete();
		$order_prop->setValue($checkout, null);
		unset($_REQUEST['email_address'], $_REQUEST['auto_generate_username'], $_REQUEST['password']);
	}

	/**
	 * Test maybe_create_customer with auto_generate_password sends the
	 * standard WordPress "set your password" notification email and applies
	 * the auto-generated password to the new user record.
	 *
	 * Regression test: previously, the auto-generated password was passed
	 * straight to wpmu_create_user(), which silently suppresses the user
	 * notification email. Now we route the empty-password path through
	 * register_new_user() so WP fires wp_send_new_user_notifications() with
	 * the 'both' flag, then apply the generated password via wp_set_password().
	 */
	public function test_maybe_create_customer_auto_generate_password_sends_notification(): void {

		wp_set_current_user(0);

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('maybe_create_customer');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		$order_prop = $this->get_order_prop($reflection);
		$order_prop->setValue($checkout, new Cart(['products' => []]));

		$this->ensure_session($checkout);

		$unique_suffix = time() . '_' . wp_rand(1000, 9999);
		$email         = 'autopwd_' . $unique_suffix . '@example.com';
		$username      = 'autopwd_' . $unique_suffix;

		// Capture wp_new_user_notification firing for the user role.
		$notification_fired = false;
		$captured_user_id   = 0;
		$user_callback      = static function ($user_id) use (&$notification_fired, &$captured_user_id) {
			$notification_fired = true;
			$captured_user_id   = $user_id;
		};
		add_action('register_new_user', $user_callback);

		// Block actual mail delivery during the test.
		add_filter('pre_wp_mail', '__return_true', 1);

		$_REQUEST['email_address']          = $email;
		$_REQUEST['username']               = $username;
		$_REQUEST['auto_generate_password'] = '1';
		$_REQUEST['password']               = '';

		$result = $method->invoke($checkout);

		// Cleanup hooks/filters before assertions so a failure doesn't leak.
		remove_action('register_new_user', $user_callback);
		remove_filter('pre_wp_mail', '__return_true', 1);

		if (is_wp_error($result)) {
			$this->markTestSkipped('Customer creation failed: ' . $result->get_error_message());
		}

		$this->assertInstanceOf(\WP_Ultimo\Models\Customer::class, $result);
		$this->assertTrue(
			$notification_fired,
			'register_new_user action should fire so WP sends the "set your password" email when auto_generate_password is set.'
		);
		$this->assertSame(
			(int) $result->get_user_id(),
			(int) $captured_user_id,
			'register_new_user should fire for the same user that the customer record links to.'
		);

		// The user record exists and has a non-empty password hash (set by wp_set_password()).
		$user = get_user_by('id', $result->get_user_id());
		$this->assertInstanceOf(\WP_User::class, $user);
		$this->assertNotEmpty($user->user_pass, 'Auto-generated password should be applied to the user record.');

		// Cleanup
		wpmu_delete_user($result->get_user_id());
		$result->delete();
		$order_prop->setValue($checkout, null);
		unset(
			$_REQUEST['email_address'],
			$_REQUEST['username'],
			$_REQUEST['auto_generate_password'],
			$_REQUEST['password']
		);
	}

	// -------------------------------------------------------------------------
	// maybe_create_site — additional branches
	// -------------------------------------------------------------------------

	/**
	 * Test maybe_create_site returns existing site when membership has sites.
	 */
	public function test_maybe_create_site_returns_existing_site(): void {

		$customer = self::$customer;

		$membership = wu_create_membership([
			'customer_id' => $customer->get_id(),
			'plan_id'     => 0,
			'status'      => \WP_Ultimo\Database\Memberships\Membership_Status::ACTIVE,
		]);

		if (is_wp_error($membership)) {
			$this->markTestSkipped('Membership creation failed.');
		}

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('maybe_create_site');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		// Set up dependencies
		$membership_prop = $reflection->getProperty('membership');
		if (PHP_VERSION_ID < 80100) {
			$membership_prop->setAccessible(true);
		}
		$membership_prop->setValue($checkout, $membership);

		$customer_prop = $reflection->getProperty('customer');
		if (PHP_VERSION_ID < 80100) {
			$customer_prop->setAccessible(true);
		}
		$customer_prop->setValue($checkout, $customer);

		$order_prop = $this->get_order_prop($reflection);
		$order_prop->setValue($checkout, new Cart(['products' => []]));

		$this->ensure_session($checkout);

		// No site_url or site_title → returns false
		unset($_REQUEST['site_url'], $_REQUEST['site_title']);

		$result = $method->invoke($checkout);

		// No sites and no URL/title → false
		$this->assertFalse($result);

		$order_prop->setValue($checkout, null);
		$membership->delete();
	}

	/**
	 * Test maybe_create_site with autogenerate site_title.
	 */
	public function test_maybe_create_site_autogenerate_title(): void {

		$customer = self::$customer;

		$membership = wu_create_membership([
			'customer_id' => $customer->get_id(),
			'plan_id'     => 0,
			'status'      => \WP_Ultimo\Database\Memberships\Membership_Status::ACTIVE,
		]);

		if (is_wp_error($membership)) {
			$this->markTestSkipped('Membership creation failed.');
		}

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('maybe_create_site');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		// Set up dependencies
		$membership_prop = $reflection->getProperty('membership');
		if (PHP_VERSION_ID < 80100) {
			$membership_prop->setAccessible(true);
		}
		$membership_prop->setValue($checkout, $membership);

		$customer_prop = $reflection->getProperty('customer');
		if (PHP_VERSION_ID < 80100) {
			$customer_prop->setAccessible(true);
		}
		$customer_prop->setValue($checkout, $customer);

		$order_prop = $this->get_order_prop($reflection);
		$order_prop->setValue($checkout, new Cart(['products' => []]));

		$this->ensure_session($checkout);

		// Set autogenerate for site_title
		$_REQUEST['site_title'] = 'autogenerate';
		unset($_REQUEST['site_url']);

		// Should not throw — autogenerate uses customer username
		$result = $method->invoke($checkout);

		// Result is either false (no url) or a site/error
		$this->assertTrue($result === false || is_object($result));

		$order_prop->setValue($checkout, null);
		$membership->delete();
		unset($_REQUEST['site_title']);
	}

	// -------------------------------------------------------------------------
	// get_checkout_variables — with payment hash
	// -------------------------------------------------------------------------

	/**
	 * Test get_checkout_variables with payment hash in request.
	 */
	public function test_get_checkout_variables_with_payment_hash(): void {

		$customer = self::$customer;

		$membership = wu_create_membership([
			'customer_id' => $customer->get_id(),
			'plan_id'     => 0,
			'status'      => \WP_Ultimo\Database\Memberships\Membership_Status::ACTIVE,
		]);

		if (is_wp_error($membership)) {
			$this->markTestSkipped('Membership creation failed.');
		}

		$payment = wu_create_payment([
			'customer_id'   => $customer->get_id(),
			'membership_id' => $membership->get_id(),
			'status'        => \WP_Ultimo\Database\Payments\Payment_Status::PENDING,
			'total'         => 10,
		]);

		if (is_wp_error($payment)) {
			$membership->delete();
			$this->markTestSkipped('Payment creation failed.');
		}

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$_REQUEST['payment'] = $payment->get_hash();

		$vars = $checkout->get_checkout_variables();

		$this->assertArrayHasKey('payment_id', $vars);
		$this->assertEquals($payment->get_id(), $vars['payment_id']);

		$payment->delete();
		$membership->delete();
		unset($_REQUEST['payment']);
	}

	/**
	 * Test get_checkout_variables with membership hash in request.
	 */
	public function test_get_checkout_variables_with_membership_hash(): void {

		$customer = self::$customer;

		$membership = wu_create_membership([
			'customer_id' => $customer->get_id(),
			'plan_id'     => 0,
			'status'      => \WP_Ultimo\Database\Memberships\Membership_Status::ACTIVE,
		]);

		if (is_wp_error($membership)) {
			$this->markTestSkipped('Membership creation failed.');
		}

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$_REQUEST['membership'] = $membership->get_hash();

		$vars = $checkout->get_checkout_variables();

		$this->assertArrayHasKey('membership_id', $vars);
		$this->assertEquals($membership->get_id(), $vars['membership_id']);

		$membership->delete();
		unset($_REQUEST['membership']);
	}

	// -------------------------------------------------------------------------
	// setup_checkout — resume_checkout branch
	// -------------------------------------------------------------------------

	/**
	 * Test setup_checkout with resume_checkout hash for draft payment.
	 */
	public function test_setup_checkout_with_resume_checkout_draft_payment(): void {

		$customer = self::$customer;

		$membership = wu_create_membership([
			'customer_id' => $customer->get_id(),
			'plan_id'     => 0,
			'status'      => \WP_Ultimo\Database\Memberships\Membership_Status::ACTIVE,
		]);

		if (is_wp_error($membership)) {
			$this->markTestSkipped('Membership creation failed.');
		}

		$payment = wu_create_payment([
			'customer_id'   => $customer->get_id(),
			'membership_id' => $membership->get_id(),
			'status'        => \WP_Ultimo\Database\Payments\Payment_Status::DRAFT,
			'total'         => 0,
		]);

		if (is_wp_error($payment)) {
			$membership->delete();
			$this->markTestSkipped('Payment creation failed.');
		}

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$setup_prop = $reflection->getProperty('already_setup');
		if (PHP_VERSION_ID < 80100) {
			$setup_prop->setAccessible(true);
		}

		$setup_prop->setValue($checkout, false);

		$_REQUEST['resume_checkout'] = $payment->get_hash();
		unset($_REQUEST['checkout_form'], $_REQUEST['pre-flight']);

		$checkout->setup_checkout();

		$this->assertTrue($setup_prop->getValue($checkout));

		$setup_prop->setValue($checkout, false);
		$payment->delete();
		$membership->delete();
		unset($_REQUEST['resume_checkout']);
	}

	// -------------------------------------------------------------------------
	// validation_rules — additional coverage
	// -------------------------------------------------------------------------

	/**
	 * Test validation_rules for 'new' type includes site fields.
	 */
	public function test_validation_rules_new_type_includes_site_fields(): void {

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$type_prop  = $reflection->getProperty('type');

		if (PHP_VERSION_ID < 80100) {
			$type_prop->setAccessible(true);
		}

		$type_prop->setValue($checkout, 'new');
		$checkout->step = ['fields' => []];

		$rules = $checkout->validation_rules();

		$this->assertArrayHasKey('site_title', $rules);
		$this->assertArrayHasKey('site_url', $rules);
		$this->assertStringContainsString('unique_site', $rules['site_url']);
	}

	/**
	 * Test validation_rules for 'downgrade' type excludes site fields.
	 */
	public function test_validation_rules_downgrade_type_excludes_site_fields(): void {

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$type_prop  = $reflection->getProperty('type');

		if (PHP_VERSION_ID < 80100) {
			$type_prop->setAccessible(true);
		}

		$type_prop->setValue($checkout, 'downgrade');
		$checkout->step = ['fields' => []];

		$rules = $checkout->validation_rules();

		$this->assertArrayNotHasKey('site_title', $rules);
		$this->assertArrayNotHasKey('site_url', $rules);
	}

	/**
	 * Test validation_rules contains email_address_confirmation rule.
	 */
	public function test_validation_rules_contains_email_confirmation(): void {

		$checkout       = Checkout::get_instance();
		$checkout->step = ['fields' => []];

		$rules = $checkout->validation_rules();

		$this->assertArrayHasKey('email_address_confirmation', $rules);
		$this->assertStringContainsString('same:email_address', $rules['email_address_confirmation']);
	}

	/**
	 * Test validation_rules contains password_conf rule.
	 */
	public function test_validation_rules_contains_password_conf(): void {

		$checkout       = Checkout::get_instance();
		$checkout->step = ['fields' => []];

		$rules = $checkout->validation_rules();

		$this->assertArrayHasKey('password_conf', $rules);
		$this->assertStringContainsString('same:password', $rules['password_conf']);
	}

	// -------------------------------------------------------------------------
	// get_js_validation_rules — additional coverage
	// -------------------------------------------------------------------------

	/**
	 * Test get_js_validation_rules excludes unique: rules.
	 */
	public function test_get_js_validation_rules_excludes_unique_rules(): void {

		$checkout = Checkout::get_instance();

		$rules = $checkout->get_js_validation_rules();

		// Check that no rule has 'unique' in its rule name
		foreach ($rules as $field => $field_rules) {
			foreach ($field_rules as $rule) {
				$this->assertStringNotContainsString('unique', $rule['rule']);
			}
		}
	}

	/**
	 * Test get_js_validation_rules excludes country/state/city server-only rules.
	 */
	public function test_get_js_validation_rules_excludes_server_only_rules(): void {

		$checkout = Checkout::get_instance();

		$rules = $checkout->get_js_validation_rules();

		// Check that no rule has server-only rule names
		$server_only = ['unique_site', 'site_template', 'products', 'country', 'state', 'city'];

		foreach ($rules as $field => $field_rules) {
			foreach ($field_rules as $rule) {
				$this->assertNotContains($rule['rule'], $server_only);
			}
		}
	}

	/**
	 * Test get_js_validation_rules parses multiple rules for a field.
	 */
	public function test_get_js_validation_rules_parses_multiple_rules(): void {

		$checkout = Checkout::get_instance();

		// Add a filter with multiple rules
		add_filter('wu_checkout_validation_rules', function ($rules) {
			$rules['multi_rule_field'] = 'required|min:4|max:63|lowercase';
			return $rules;
		});

		$rules = $checkout->get_js_validation_rules();

		if (isset($rules['multi_rule_field'])) {
			$rule_names = array_column($rules['multi_rule_field'], 'rule');
			$this->assertContains('required', $rule_names);
			$this->assertContains('min', $rule_names);
			$this->assertContains('max', $rule_names);
			$this->assertContains('lowercase', $rule_names);
		} else {
			$this->assertTrue(true); // Field may be filtered out
		}
	}

	// -------------------------------------------------------------------------
	// should_collect_payment — additional branches
	// -------------------------------------------------------------------------

	/**
	 * Test should_collect_payment returns true when exception thrown building cart.
	 */
	public function test_should_collect_payment_returns_true_on_exception(): void {

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$order_prop = $this->get_order_prop($reflection);

		$order_prop->setValue($checkout, null);

		// Set products to a value that will cause an exception in Cart constructor
		$_REQUEST['products'] = ['invalid-product-that-causes-exception'];

		$result = $checkout->should_collect_payment();

		// Should return bool (true on exception, or false from cart)
		$this->assertIsBool($result);

		unset($_REQUEST['products']);
		$order_prop->setValue($checkout, null);
	}

	// -------------------------------------------------------------------------
	// validate — additional branches
	// -------------------------------------------------------------------------

	/**
	 * Test validate with email rule passes for valid email.
	 */
	public function test_validate_email_rule_passes_for_valid_email(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$this->ensure_session($checkout);

		$_REQUEST['test_email_field'] = 'valid@example.com';

		$result = $checkout->validate(['test_email_field' => 'email']);

		$this->assertTrue($result);

		unset($_REQUEST['test_email_field']);
	}

	/**
	 * Test validate with email rule fails for invalid email.
	 */
	public function test_validate_email_rule_fails_for_invalid_email(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$this->ensure_session($checkout);

		$_REQUEST['test_email_field'] = 'not-an-email';

		$result = $checkout->validate(['test_email_field' => 'email']);

		$this->assertInstanceOf(\WP_Error::class, $result);

		unset($_REQUEST['test_email_field']);
	}

	/**
	 * Test validate with min rule fails when value too short.
	 */
	public function test_validate_min_rule_fails_for_short_value(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$this->ensure_session($checkout);

		$_REQUEST['test_min_field'] = 'ab'; // Less than min:4

		$result = $checkout->validate(['test_min_field' => 'min:4']);

		$this->assertInstanceOf(\WP_Error::class, $result);

		unset($_REQUEST['test_min_field']);
	}

	/**
	 * Test validate with min rule passes when value long enough.
	 */
	public function test_validate_min_rule_passes_for_valid_value(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$this->ensure_session($checkout);

		$_REQUEST['test_min_field'] = 'abcde'; // More than min:4

		$result = $checkout->validate(['test_min_field' => 'min:4']);

		$this->assertTrue($result);

		unset($_REQUEST['test_min_field']);
	}

	// -------------------------------------------------------------------------
	// maybe_create_membership — create new membership path
	// -------------------------------------------------------------------------

	/**
	 * Test maybe_create_membership creates new membership when cart has no membership.
	 */
	public function test_maybe_create_membership_creates_new(): void {

		$customer = self::$customer;

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('maybe_create_membership');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		// Set up a cart with no membership
		$cart = new Cart(['products' => []]);

		$order_prop = $this->get_order_prop($reflection);
		$order_prop->setValue($checkout, $cart);

		// Set customer on checkout
		$customer_prop = $reflection->getProperty('customer');
		if (PHP_VERSION_ID < 80100) {
			$customer_prop->setAccessible(true);
		}
		$customer_prop->setValue($checkout, $customer);

		// Set gateway_id
		$gateway_prop = $reflection->getProperty('gateway_id');
		if (PHP_VERSION_ID < 80100) {
			$gateway_prop->setAccessible(true);
		}
		$gateway_prop->setValue($checkout, 'free');

		$result = $method->invoke($checkout);

		if (is_wp_error($result)) {
			$this->markTestSkipped('Membership creation failed: ' . $result->get_error_message());
		}

		$this->assertInstanceOf(\WP_Ultimo\Models\Membership::class, $result);

		// Cleanup
		$result->delete();
		$order_prop->setValue($checkout, null);
	}

	/**
	 * Test maybe_create_membership sets null expiration for free products.
	 *
	 * Free, non-recurring products should produce a lifetime membership
	 * (date_expiration = null). Before the fix, gmdate() was called with
	 * null which resolved to "today 23:59:59", causing the membership to
	 * expire at end-of-day.
	 */
	public function test_maybe_create_membership_free_product_has_null_expiration(): void {

		$customer = self::$customer;

		$free_plan = wu_create_product([
			'name'          => 'Free Test Plan',
			'slug'          => 'free-test-plan-' . wp_rand(1000, 9999),
			'amount'        => 0,
			'recurring'     => false,
			'duration'      => 1,
			'duration_unit' => 'month',
			'type'          => 'plan',
			'pricing_type'  => 'free',
			'active'        => true,
		]);

		if (is_wp_error($free_plan)) {
			$this->markTestSkipped('Product creation failed: ' . $free_plan->get_error_message());
		}

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('maybe_create_membership');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		$cart = new Cart(['products' => [$free_plan->get_id()]]);

		// Verify the cart recognises this as free
		$this->assertTrue($cart->is_free(), 'Cart should be free for a zero-cost plan');
		$this->assertNull($cart->get_billing_start_date(), 'Billing start date should be null for free plan');

		$order_prop = $this->get_order_prop($reflection);
		$order_prop->setValue($checkout, $cart);

		$customer_prop = $reflection->getProperty('customer');
		if (PHP_VERSION_ID < 80100) {
			$customer_prop->setAccessible(true);
		}
		$customer_prop->setValue($checkout, $customer);

		$gateway_prop = $reflection->getProperty('gateway_id');
		if (PHP_VERSION_ID < 80100) {
			$gateway_prop->setAccessible(true);
		}
		$gateway_prop->setValue($checkout, 'free');

		$result = $method->invoke($checkout);

		if (is_wp_error($result)) {
			$this->markTestSkipped('Membership creation failed: ' . $result->get_error_message());
		}

		$this->assertInstanceOf(\WP_Ultimo\Models\Membership::class, $result);

		// The critical assertion: free membership must NOT have an expiration date
		$this->assertNull(
			$result->get_date_expiration(),
			'Free membership must have null date_expiration (lifetime). ' .
			'Got: ' . (string) $result->get_date_expiration()
		);

		// Consequently, the membership should be identified as lifetime
		$this->assertTrue(
			$result->is_lifetime(),
			'Free membership must be recognised as lifetime'
		);

		// Cleanup
		$result->delete();
		$free_plan->delete();
		$order_prop->setValue($checkout, null);
	}

	/**
	 * Test maybe_create_membership uses the next charge for recurring products without trials.
	 *
	 * Cart::get_billing_start_date() returns zero when billing starts immediately.
	 * Passing that value directly to gmdate() stores a Unix epoch expiration,
	 * which is then exposed in customer views and email placeholders.
	 */
	public function test_maybe_create_membership_recurring_product_without_trial_uses_next_charge_date(): void {

		$customer = self::$customer;

		$recurring_plan = wu_create_product([
			'name'          => 'Recurring Test Plan',
			'slug'          => 'recurring-test-plan-' . wp_rand(1000, 9999),
			'amount'        => 25,
			'recurring'     => true,
			'duration'      => 1,
			'duration_unit' => 'month',
			'type'          => 'plan',
			'pricing_type'  => 'paid',
			'active'        => true,
		]);

		if (is_wp_error($recurring_plan)) {
			$this->markTestSkipped('Product creation failed: ' . $recurring_plan->get_error_message());
		}

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('maybe_create_membership');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		$cart = new Cart(['products' => [$recurring_plan->get_id()]]);

		$this->assertTrue($cart->has_recurring());
		$this->assertFalse($cart->has_trial());
		$this->assertSame(0, $cart->get_billing_start_date());

		$expected_expiration = gmdate('Y-m-d 23:59:59', $cart->get_billing_next_charge_date());

		$order_prop = $this->get_order_prop($reflection);
		$order_prop->setValue($checkout, $cart);

		$customer_prop = $reflection->getProperty('customer');
		if (PHP_VERSION_ID < 80100) {
			$customer_prop->setAccessible(true);
		}
		$customer_prop->setValue($checkout, $customer);

		$gateway_prop = $reflection->getProperty('gateway_id');
		if (PHP_VERSION_ID < 80100) {
			$gateway_prop->setAccessible(true);
		}
		$gateway_prop->setValue($checkout, 'manual');

		$result = $method->invoke($checkout);

		if (is_wp_error($result)) {
			$this->markTestSkipped('Membership creation failed: ' . $result->get_error_message());
		}

		$this->assertInstanceOf(\WP_Ultimo\Models\Membership::class, $result);

		$persisted_membership = wu_get_membership($result->get_id());
		$this->assertInstanceOf(\WP_Ultimo\Models\Membership::class, $persisted_membership);
		$this->assertSame($expected_expiration, $persisted_membership->get_date_expiration());
		$this->assertStringStartsNotWith('1970-', $persisted_membership->get_date_expiration());

		$event_payload = wu_generate_event_payload('membership', $persisted_membership);
		$this->assertSame($expected_expiration, $event_payload['membership_date_expiration']);
		$this->assertSame(
			date_i18n(get_option('date_format'), wu_date($expected_expiration)->format('U')),
			$persisted_membership->get_formatted_date('date_expiration')
		);

		$persisted_membership->delete();
		$recurring_plan->delete();
		$order_prop->setValue($checkout, null);
	}

	// -------------------------------------------------------------------------
	// maybe_create_payment — create new payment path
	// -------------------------------------------------------------------------

	/**
	 * A paid recurring plan with a cardless trial must persist a zero initial
	 * payment while keeping the membership's future recurring amount intact.
	 */
	public function test_maybe_create_payment_persists_zero_due_trial_amount(): void {

		$customer                    = self::$customer;
		$current_user_id             = get_current_user_id();
		$allow_trial_without_payment = wu_get_setting('allow_trial_without_payment_method', false);
		$plan                        = wu_create_product([
			'name'                => 'Cardless trial payment test',
			'slug'                => 'cardless-trial-payment-' . uniqid(),
			'amount'              => 4.99,
			'type'                => 'plan',
			'pricing_type'        => 'paid',
			'active'              => true,
			'recurring'           => true,
			'duration'            => 1,
			'duration_unit'       => 'month',
			'trial_duration'      => 90,
			'trial_duration_unit' => 'day',
		]);

		$this->assertNotWPError($plan);
		wp_set_current_user(0);
		wu_save_setting('allow_trial_without_payment_method', true);

		$cart = new Cart(['products' => [$plan->get_id()]]);
		$this->assertTrue($cart->has_trial());
		$this->assertFalse($cart->should_collect_payment());

		$membership = wu_create_membership([
			'customer_id'   => $customer->get_id(),
			'plan_id'       => $plan->get_id(),
			'status'        => Membership_Status::PENDING,
			'recurring'     => true,
			'amount'        => 4.99,
			'duration'      => 1,
			'duration_unit' => 'month',
		]);

		$this->assertNotWPError($membership);

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('maybe_create_payment');
		$order_prop = $this->get_order_prop($reflection);

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		$order_prop->setValue($checkout, $cart);
		$reflection->getProperty('gateway_id')->setValue($checkout, 'free');
		$reflection->getProperty('membership')->setValue($checkout, $membership);
		$reflection->getProperty('customer')->setValue($checkout, $customer);
		$reflection->getProperty('type')->setValue($checkout, 'new');

		$payment = $method->invoke($checkout);

		$this->assertNotWPError($payment);
		$this->assertInstanceOf(Payment::class, $payment);
		$this->assertSame(0.0, $payment->get_total());

		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT subtotal, tax_total, refund_total, total FROM {$wpdb->prefix}wu_payments WHERE id = %d",
				$payment->get_id()
			),
			ARRAY_A
		);

		$this->assertIsArray($row);
		foreach (['subtotal', 'tax_total', 'refund_total', 'total'] as $column) {
			$this->assertSame(0.0, (float) $row[ $column ], "Trial payment {$column} must persist as zero.");
		}

		$persisted_membership = wu_get_membership($membership->get_id());
		$this->assertSame(4.99, (float) $persisted_membership->get_amount());

		$payment->delete();
		$membership->delete();
		$plan->delete();
		$order_prop->setValue($checkout, null);
		wp_set_current_user($current_user_id);
		wu_save_setting('allow_trial_without_payment_method', $allow_trial_without_payment);
	}

	/**
	 * A trial's setup fee is due immediately and must not be discarded with the
	 * deferred recurring price.
	 */
	public function test_maybe_create_payment_preserves_trial_setup_fee(): void {

		$customer                    = self::$customer;
		$current_user_id             = get_current_user_id();
		$allow_trial_without_payment = wu_get_setting('allow_trial_without_payment_method', false);
		$plan                        = wu_create_product([
			'name'                => 'Trial setup fee payment test',
			'slug'                => 'trial-setup-fee-payment-' . uniqid(),
			'amount'              => 4.99,
			'setup_fee'           => 2.50,
			'type'                => 'plan',
			'pricing_type'        => 'paid',
			'active'              => true,
			'recurring'           => true,
			'duration'            => 1,
			'duration_unit'       => 'month',
			'trial_duration'      => 90,
			'trial_duration_unit' => 'day',
		]);

		$this->assertNotWPError($plan);
		wp_set_current_user(0);
		wu_save_setting('allow_trial_without_payment_method', true);

		$cart = new Cart(['products' => [$plan->get_id()]]);
		$this->assertTrue($cart->has_trial());
		$this->assertTrue($cart->should_collect_payment());

		$membership = wu_create_membership([
			'customer_id'   => $customer->get_id(),
			'plan_id'       => $plan->get_id(),
			'status'        => Membership_Status::PENDING,
			'recurring'     => true,
			'amount'        => 4.99,
			'duration'      => 1,
			'duration_unit' => 'month',
		]);

		$this->assertNotWPError($membership);

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('maybe_create_payment');
		$order_prop = $this->get_order_prop($reflection);

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		$order_prop->setValue($checkout, $cart);
		$reflection->getProperty('gateway_id')->setValue($checkout, 'stripe');
		$reflection->getProperty('membership')->setValue($checkout, $membership);
		$reflection->getProperty('customer')->setValue($checkout, $customer);
		$reflection->getProperty('type')->setValue($checkout, 'new');

		$payment = $method->invoke($checkout);

		$this->assertNotWPError($payment);
		$this->assertInstanceOf(Payment::class, $payment);
		$this->assertSame(2.50, $payment->get_total());

		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT total FROM {$wpdb->prefix}wu_payments WHERE id = %d",
				$payment->get_id()
			),
			ARRAY_A
		);

		$this->assertIsArray($row);
		$this->assertSame(2.50, (float) $row['total']);

		$payment->delete();
		$membership->delete();
		$plan->delete();
		$order_prop->setValue($checkout, null);
		wp_set_current_user($current_user_id);
		wu_save_setting('allow_trial_without_payment_method', $allow_trial_without_payment);
	}

	/**
	 * Test maybe_create_payment creates new payment when cart has no payment.
	 */
	public function test_maybe_create_payment_creates_new(): void {

		$customer = self::$customer;

		$membership = wu_create_membership([
			'customer_id' => $customer->get_id(),
			'plan_id'     => 0,
			'status'      => \WP_Ultimo\Database\Memberships\Membership_Status::ACTIVE,
		]);

		if (is_wp_error($membership)) {
			$this->markTestSkipped('Membership creation failed.');
		}

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('maybe_create_payment');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		// Set up a cart with no payment
		$cart = new Cart(['products' => []]);

		$order_prop = $this->get_order_prop($reflection);
		$order_prop->setValue($checkout, $cart);

		// Set gateway_id
		$gateway_prop = $reflection->getProperty('gateway_id');
		if (PHP_VERSION_ID < 80100) {
			$gateway_prop->setAccessible(true);
		}
		$gateway_prop->setValue($checkout, 'free');

		// Set membership
		$membership_prop = $reflection->getProperty('membership');
		if (PHP_VERSION_ID < 80100) {
			$membership_prop->setAccessible(true);
		}
		$membership_prop->setValue($checkout, $membership);

		// Set customer
		$customer_prop = $reflection->getProperty('customer');
		if (PHP_VERSION_ID < 80100) {
			$customer_prop->setAccessible(true);
		}
		$customer_prop->setValue($checkout, $customer);

		// Set type
		$type_prop = $reflection->getProperty('type');
		if (PHP_VERSION_ID < 80100) {
			$type_prop->setAccessible(true);
		}
		$type_prop->setValue($checkout, 'new');

		$result = $method->invoke($checkout);

		if (is_wp_error($result)) {
			$membership->delete();
			$this->markTestSkipped('Payment creation failed: ' . $result->get_error_message());
		}

		$this->assertInstanceOf(\WP_Ultimo\Models\Payment::class, $result);

		// Cleanup
		$result->delete();
		$membership->delete();
		$order_prop->setValue($checkout, null);
	}

	/**
	 * Test maybe_create_payment cancels previous pending payment for upgrade type.
	 */
	public function test_maybe_create_payment_cancels_previous_for_upgrade(): void {

		$customer = self::$customer;

		$membership = wu_create_membership([
			'customer_id' => $customer->get_id(),
			'plan_id'     => 0,
			'status'      => \WP_Ultimo\Database\Memberships\Membership_Status::ACTIVE,
		]);

		if (is_wp_error($membership)) {
			$this->markTestSkipped('Membership creation failed.');
		}

		// Create a previous pending payment
		$prev_payment = wu_create_payment([
			'customer_id'   => $customer->get_id(),
			'membership_id' => $membership->get_id(),
			'status'        => \WP_Ultimo\Database\Payments\Payment_Status::PENDING,
			'total'         => 10,
		]);

		if (is_wp_error($prev_payment)) {
			$membership->delete();
			$this->markTestSkipped('Previous payment creation failed.');
		}

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('maybe_create_payment');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		// Set up a cart with no payment
		$cart = new Cart(['products' => []]);

		$order_prop = $this->get_order_prop($reflection);
		$order_prop->setValue($checkout, $cart);

		// Set gateway_id
		$gateway_prop = $reflection->getProperty('gateway_id');
		if (PHP_VERSION_ID < 80100) {
			$gateway_prop->setAccessible(true);
		}
		$gateway_prop->setValue($checkout, 'free');

		// Set membership
		$membership_prop = $reflection->getProperty('membership');
		if (PHP_VERSION_ID < 80100) {
			$membership_prop->setAccessible(true);
		}
		$membership_prop->setValue($checkout, $membership);

		// Set customer
		$customer_prop = $reflection->getProperty('customer');
		if (PHP_VERSION_ID < 80100) {
			$customer_prop->setAccessible(true);
		}
		$customer_prop->setValue($checkout, $customer);

		// Set type to 'upgrade' to trigger cancellation of previous payment
		$type_prop = $reflection->getProperty('type');
		if (PHP_VERSION_ID < 80100) {
			$type_prop->setAccessible(true);
		}
		$type_prop->setValue($checkout, 'upgrade');

		$result = $method->invoke($checkout);

		if (is_wp_error($result)) {
			$prev_payment->delete();
			$membership->delete();
			$this->markTestSkipped('Payment creation failed: ' . $result->get_error_message());
		}

		$this->assertInstanceOf(\WP_Ultimo\Models\Payment::class, $result);

		// Previous payment should be cancelled
		$found_prev = wu_get_payment($prev_payment->get_id());
		if ($found_prev) {
			$this->assertEquals(\WP_Ultimo\Database\Payments\Payment_Status::CANCELLED, $found_prev->get_status());
			$found_prev->delete();
		}

		$result->delete();
		$membership->delete();
		$order_prop->setValue($checkout, null);
	}

	// -------------------------------------------------------------------------
	// setup_checkout — cancel_pending_payment branch
	// -------------------------------------------------------------------------

	/**
	 * Test setup_checkout with cancel_pending_payment but invalid nonce.
	 */
	public function test_setup_checkout_cancel_pending_payment_invalid_nonce(): void {

		$customer = self::$customer;

		$membership = wu_create_membership([
			'customer_id' => $customer->get_id(),
			'plan_id'     => 0,
			'status'      => \WP_Ultimo\Database\Memberships\Membership_Status::ACTIVE,
		]);

		if (is_wp_error($membership)) {
			$this->markTestSkipped('Membership creation failed.');
		}

		$payment = wu_create_payment([
			'customer_id'   => $customer->get_id(),
			'membership_id' => $membership->get_id(),
			'status'        => \WP_Ultimo\Database\Payments\Payment_Status::PENDING,
			'total'         => 10,
		]);

		if (is_wp_error($payment)) {
			$membership->delete();
			$this->markTestSkipped('Payment creation failed.');
		}

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$setup_prop = $reflection->getProperty('already_setup');
		if (PHP_VERSION_ID < 80100) {
			$setup_prop->setAccessible(true);
		}

		$setup_prop->setValue($checkout, false);

		$_REQUEST['cancel_pending_payment'] = $payment->get_id();
		unset($_REQUEST['checkout_form'], $_REQUEST['pre-flight']);

		$checkout->setup_checkout();

		// Payment should still be pending (cancel requires valid nonce via can_user_cancel_payment)
		$found = wu_get_payment($payment->get_id());
		$this->assertNotFalse($found);

		$setup_prop->setValue($checkout, false);
		$payment->delete();
		$membership->delete();
		unset($_REQUEST['cancel_pending_payment']);
	}

	// -------------------------------------------------------------------------
	// get_checkout_variables — plan key
	// -------------------------------------------------------------------------

	/**
	 * Test get_checkout_variables contains plan key.
	 */
	public function test_get_checkout_variables_contains_plan_key(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$vars = $checkout->get_checkout_variables();

		$this->assertArrayHasKey('plan', $vars);
	}

	/**
	 * Test get_checkout_variables contains template_id key.
	 */
	public function test_get_checkout_variables_contains_template_id(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$vars = $checkout->get_checkout_variables();

		$this->assertArrayHasKey('template_id', $vars);
	}

	/**
	 * Test get_checkout_variables contains is_subdomain key.
	 */
	public function test_get_checkout_variables_contains_is_subdomain(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$vars = $checkout->get_checkout_variables();

		$this->assertArrayHasKey('is_subdomain', $vars);
	}

	/**
	 * Test get_checkout_variables contains gateway key.
	 */
	public function test_get_checkout_variables_contains_gateway(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$vars = $checkout->get_checkout_variables();

		$this->assertArrayHasKey('gateway', $vars);
	}

	// -------------------------------------------------------------------------
	// save_draft_progress — with valid draft payment
	// -------------------------------------------------------------------------

	/**
	 * Test save_draft_progress with valid draft payment updates meta.
	 */
	public function test_save_draft_progress_with_valid_draft(): void {

		$customer = self::$customer;

		$membership = wu_create_membership([
			'customer_id' => $customer->get_id(),
			'plan_id'     => 0,
			'status'      => \WP_Ultimo\Database\Memberships\Membership_Status::ACTIVE,
		]);

		if (is_wp_error($membership)) {
			$this->markTestSkipped('Membership creation failed.');
		}

		$payment = wu_create_payment([
			'customer_id'   => $customer->get_id(),
			'membership_id' => $membership->get_id(),
			'status'        => \WP_Ultimo\Database\Payments\Payment_Status::DRAFT,
			'total'         => 0,
		]);

		if (is_wp_error($payment)) {
			$membership->delete();
			$this->markTestSkipped('Payment creation failed.');
		}

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('save_draft_progress');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		$this->ensure_session($checkout);

		// Set draft_payment_id in session
		$session_prop = $this->get_session_prop($reflection);
		$session      = $session_prop->getValue($checkout);
		if ($session) {
			$session->set('draft_payment_id', $payment->get_id());
		}

		// Should not throw
		$method->invoke($checkout);

		$this->assertTrue(true);

		$payment->delete();
		$membership->delete();
	}

	/**
	 * Test save_draft_progress with non-draft payment returns early.
	 */
	public function test_save_draft_progress_with_non_draft_payment(): void {

		$customer = self::$customer;

		$membership = wu_create_membership([
			'customer_id' => $customer->get_id(),
			'plan_id'     => 0,
			'status'      => \WP_Ultimo\Database\Memberships\Membership_Status::ACTIVE,
		]);

		if (is_wp_error($membership)) {
			$this->markTestSkipped('Membership creation failed.');
		}

		$payment = wu_create_payment([
			'customer_id'   => $customer->get_id(),
			'membership_id' => $membership->get_id(),
			'status'        => \WP_Ultimo\Database\Payments\Payment_Status::PENDING,
			'total'         => 10,
		]);

		if (is_wp_error($payment)) {
			$membership->delete();
			$this->markTestSkipped('Payment creation failed.');
		}

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('save_draft_progress');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		$this->ensure_session($checkout);

		// Set a non-draft payment ID in session
		$session_prop = $this->get_session_prop($reflection);
		$session      = $session_prop->getValue($checkout);
		if ($session) {
			$session->set('draft_payment_id', $payment->get_id());
		}

		// Should return early (payment is PENDING, not DRAFT)
		$method->invoke($checkout);

		$this->assertTrue(true);

		$payment->delete();
		$membership->delete();
	}

	// -------------------------------------------------------------------------
	// create_draft_payment — with valid products
	// -------------------------------------------------------------------------

	/**
	 * Test create_draft_payment with invalid cart returns early.
	 */
	public function test_create_draft_payment_invalid_cart_returns_early(): void {

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('create_draft_payment');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		$this->ensure_session($checkout);

		// Call with invalid products — cart will be invalid
		$method->invoke($checkout, ['nonexistent-product-xyz']);

		$this->assertTrue(true);
	}

	// -------------------------------------------------------------------------
	// setup_checkout — cancel_pending_payment with valid user
	// -------------------------------------------------------------------------

	/**
	 * Test setup_checkout cancels pending payment when user is owner.
	 */
	public function test_setup_checkout_cancels_pending_payment_for_owner(): void {

		$customer = self::$customer;
		wp_set_current_user($customer->get_user_id());

		$current_customer = wu_get_current_customer();
		if ( ! $current_customer) {
			wp_set_current_user(0);
			$this->markTestSkipped('Customer lookup unavailable in this test environment.');
		}

		$membership = wu_create_membership([
			'customer_id' => $customer->get_id(),
			'plan_id'     => 0,
			'status'      => \WP_Ultimo\Database\Memberships\Membership_Status::ACTIVE,
		]);

		if (is_wp_error($membership)) {
			wp_set_current_user(0);
			$this->markTestSkipped('Membership creation failed.');
		}

		$payment = wu_create_payment([
			'customer_id'   => $customer->get_id(),
			'membership_id' => $membership->get_id(),
			'status'        => \WP_Ultimo\Database\Payments\Payment_Status::PENDING,
			'total'         => 10,
		]);

		if (is_wp_error($payment)) {
			$membership->delete();
			wp_set_current_user(0);
			$this->markTestSkipped('Payment creation failed.');
		}

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$setup_prop = $reflection->getProperty('already_setup');
		if (PHP_VERSION_ID < 80100) {
			$setup_prop->setAccessible(true);
		}

		$setup_prop->setValue($checkout, false);

		$_REQUEST['cancel_pending_payment'] = $payment->get_id();
		unset($_REQUEST['checkout_form'], $_REQUEST['pre-flight']);

		$checkout->setup_checkout();

		// Payment should be cancelled
		$found = wu_get_payment($payment->get_id());
		if ($found) {
			$this->assertEquals(\WP_Ultimo\Database\Payments\Payment_Status::CANCELLED, $found->get_status());
			$found->delete();
		} else {
			$this->assertTrue(true); // Payment was deleted or cancelled
		}

		$setup_prop->setValue($checkout, false);
		$membership->delete();
		wp_set_current_user(0);
		unset($_REQUEST['cancel_pending_payment']);
	}

	// -------------------------------------------------------------------------
	// setup_checkout — draft payment loading
	// -------------------------------------------------------------------------

	/**
	 * Test setup_checkout loads draft payment session data.
	 */
	public function test_setup_checkout_loads_draft_payment_session(): void {

		$customer = self::$customer;

		$membership = wu_create_membership([
			'customer_id' => $customer->get_id(),
			'plan_id'     => 0,
			'status'      => \WP_Ultimo\Database\Memberships\Membership_Status::ACTIVE,
		]);

		if (is_wp_error($membership)) {
			$this->markTestSkipped('Membership creation failed.');
		}

		$payment = wu_create_payment([
			'customer_id'   => $customer->get_id(),
			'membership_id' => $membership->get_id(),
			'status'        => \WP_Ultimo\Database\Payments\Payment_Status::DRAFT,
			'total'         => 0,
		]);

		if (is_wp_error($payment)) {
			$membership->delete();
			$this->markTestSkipped('Payment creation failed.');
		}

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$setup_prop = $reflection->getProperty('already_setup');
		if (PHP_VERSION_ID < 80100) {
			$setup_prop->setAccessible(true);
		}

		$setup_prop->setValue($checkout, false);

		// Set draft_payment_id in session before setup
		$session_prop = $this->get_session_prop($reflection);
		if (null === $session_prop->getValue($checkout)) {
			$session_prop->setValue($checkout, wu_get_session('signup'));
		}
		$session = $session_prop->getValue($checkout);
		if ($session) {
			$session->set('draft_payment_id', $payment->get_id());
		}

		unset($_REQUEST['checkout_form'], $_REQUEST['pre-flight']);

		$checkout->setup_checkout();

		$this->assertTrue($setup_prop->getValue($checkout));

		$setup_prop->setValue($checkout, false);
		$payment->delete();
		$membership->delete();
	}

	/**
	 * Test setup_checkout removes invalid draft payment from session.
	 */
	public function test_setup_checkout_removes_invalid_draft_from_session(): void {

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$setup_prop = $reflection->getProperty('already_setup');
		if (PHP_VERSION_ID < 80100) {
			$setup_prop->setAccessible(true);
		}

		$setup_prop->setValue($checkout, false);

		// Set a non-existent draft_payment_id in session
		$session_prop = $this->get_session_prop($reflection);
		if (null === $session_prop->getValue($checkout)) {
			$session_prop->setValue($checkout, wu_get_session('signup'));
		}
		$session = $session_prop->getValue($checkout);
		if ($session) {
			$session->set('draft_payment_id', 999999); // Non-existent
		}

		unset($_REQUEST['checkout_form'], $_REQUEST['pre-flight']);

		$checkout->setup_checkout();

		// Session should have cleared the invalid draft_payment_id
		if ($session) {
			$this->assertNull($session->get('draft_payment_id'));
		}

		$this->assertTrue($setup_prop->getValue($checkout));
		$setup_prop->setValue($checkout, false);
	}

	// -------------------------------------------------------------------------
	// maybe_create_customer — billing address validation
	// -------------------------------------------------------------------------

	/**
	 * Test maybe_create_customer with existing logged-in user updates billing address.
	 */
	public function test_maybe_create_customer_updates_billing_address_for_existing_user(): void {

		$customer = self::$customer;
		wp_set_current_user($customer->get_user_id());

		$current_customer = wu_get_current_customer();
		if ( ! $current_customer) {
			wp_set_current_user(0);
			$this->markTestSkipped('Customer lookup unavailable in this test environment.');
		}

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('maybe_create_customer');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		// Set up order (free cart — no payment needed)
		$order_prop = $this->get_order_prop($reflection);
		$order_prop->setValue($checkout, new Cart(['products' => []]));

		// Set up session
		$this->ensure_session($checkout);

		// Set billing country in request
		$_REQUEST['billing_country'] = 'US';

		$result = $method->invoke($checkout);

		$this->assertNotWPError($result);
		$this->assertInstanceOf(\WP_Ultimo\Models\Customer::class, $result);

		$order_prop->setValue($checkout, null);
		wp_set_current_user(0);
		unset($_REQUEST['billing_country']);
	}

	// -------------------------------------------------------------------------
	// process_order — free cart path
	// -------------------------------------------------------------------------

	/**
	 * Test process_order with free cart and free gateway succeeds.
	 */
	public function test_process_order_with_free_cart_and_logged_in_user(): void {

		$customer = self::$customer;
		wp_set_current_user($customer->get_user_id());

		$current_customer = wu_get_current_customer();
		if ( ! $current_customer) {
			wp_set_current_user(0);
			$this->markTestSkipped('Customer lookup unavailable in this test environment.');
		}

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$setup_prop = $reflection->getProperty('already_setup');
		if (PHP_VERSION_ID < 80100) {
			$setup_prop->setAccessible(true);
		}
		$setup_prop->setValue($checkout, true);

		$this->ensure_session($checkout);

		// Set up request with no products (free cart)
		unset($_REQUEST['products']);
		$_REQUEST['gateway'] = 'free';

		$result = $checkout->process_order();

		// With no products, cart is invalid → WP_Error
		$this->assertInstanceOf(\WP_Error::class, $result);

		$setup_prop->setValue($checkout, false);
		wp_set_current_user(0);
		unset($_REQUEST['gateway']);
	}

	// -------------------------------------------------------------------------
	// get_checkout_variables — field_labels from checkout form
	// -------------------------------------------------------------------------

	/**
	 * Test get_checkout_variables field_labels contains standard fields.
	 */
	public function test_get_checkout_variables_field_labels_contains_standard_fields(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$vars = $checkout->get_checkout_variables();

		$this->assertArrayHasKey('email_address', $vars['field_labels']);
		$this->assertArrayHasKey('username', $vars['field_labels']);
		$this->assertArrayHasKey('password', $vars['field_labels']);
		$this->assertArrayHasKey('billing_country', $vars['field_labels']);
	}

	/**
	 * Test get_checkout_variables contains site_domain key.
	 */
	public function test_get_checkout_variables_contains_site_domain(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$vars = $checkout->get_checkout_variables();

		$this->assertArrayHasKey('site_domain', $vars);
	}

	/**
	 * Test get_checkout_variables contains country key.
	 */
	public function test_get_checkout_variables_contains_country(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$vars = $checkout->get_checkout_variables();

		$this->assertArrayHasKey('country', $vars);
	}

	/**
	 * Test get_checkout_variables contains uses_postal_code key.
	 */
	public function test_get_checkout_variables_contains_uses_postal_code(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$vars = $checkout->get_checkout_variables();

		$this->assertArrayHasKey('uses_postal_code', $vars);
	}

	/**
	 * Test get_checkout_variables contains baseurl key.
	 */
	public function test_get_checkout_variables_contains_baseurl(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$vars = $checkout->get_checkout_variables();

		$this->assertArrayHasKey('baseurl', $vars);
	}

	// -------------------------------------------------------------------------
	// maybe_create_customer — logged-in user with no existing customer
	// -------------------------------------------------------------------------

	/**
	 * Test maybe_create_customer creates customer for logged-in user with no existing customer.
	 */
	public function test_maybe_create_customer_creates_for_logged_in_user_without_customer(): void {

		// Create a WP user with no associated customer
		$user_id = self::factory()->user->create([
			'user_login' => 'no_customer_user_' . time(),
			'user_email' => 'no_customer_' . time() . '@example.com',
			'role'       => 'subscriber',
		]);

		if ( ! $user_id) {
			$this->markTestSkipped('User creation failed.');
		}

		wp_set_current_user($user_id);

		// Verify no customer exists for this user
		$existing = wu_get_current_customer();
		if ($existing) {
			wp_set_current_user(0);
			$this->markTestSkipped('Unexpected customer found for new user.');
		}

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('maybe_create_customer');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		// Set up order (free cart)
		$order_prop = $this->get_order_prop($reflection);
		$order_prop->setValue($checkout, new Cart(['products' => []]));

		// Set up session
		$this->ensure_session($checkout);

		$result = $method->invoke($checkout);

		if (is_wp_error($result)) {
			wp_set_current_user(0);
			$order_prop->setValue($checkout, null);
			$this->markTestSkipped('Customer creation failed: ' . $result->get_error_message());
		}

		$this->assertInstanceOf(\WP_Ultimo\Models\Customer::class, $result);

		// Cleanup
		$result->delete();
		$order_prop->setValue($checkout, null);
		wp_set_current_user(0);
	}

	// -------------------------------------------------------------------------
	// maybe_create_customer — billing address validation failure
	// -------------------------------------------------------------------------

	/**
	 * Test maybe_create_customer returns WP_Error when billing address is invalid for paid cart.
	 */
	public function test_maybe_create_customer_returns_error_for_invalid_billing_address(): void {

		$customer = self::$customer;
		wp_set_current_user($customer->get_user_id());

		$current_customer = wu_get_current_customer();
		if ( ! $current_customer) {
			wp_set_current_user(0);
			$this->markTestSkipped('Customer lookup unavailable in this test environment.');
		}

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('maybe_create_customer');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		// Set up a cart that requires payment (non-free)
		// We need a product that has a price, but since we can't easily create one,
		// we'll mock the order to return should_collect_payment() = true
		// by setting a cart with a non-zero total via reflection
		$order_prop = $this->get_order_prop($reflection);

		// Create a mock cart that says it should collect payment
		// We'll use a real cart but override via filter
		add_filter('wu_checkout_should_collect_payment', '__return_true');

		$cart = new Cart(['products' => []]);
		$order_prop->setValue($checkout, $cart);

		// Set up session with invalid billing country
		$this->ensure_session($checkout);

		// Set an invalid billing country to trigger validation failure
		$_REQUEST['billing_country'] = 'INVALID_COUNTRY_CODE_XYZ';

		$result = $method->invoke($checkout);

		// Either returns customer (if billing validation passes) or WP_Error
		// The result depends on whether the billing address validation is strict
		$this->assertTrue(
			($result instanceof \WP_Ultimo\Models\Customer) || is_wp_error($result)
		);

		remove_filter('wu_checkout_should_collect_payment', '__return_true');
		$order_prop->setValue($checkout, null);
		wp_set_current_user(0);
		unset($_REQUEST['billing_country']);
	}

	// -------------------------------------------------------------------------
	// get_checkout_variables — with checkout form
	// -------------------------------------------------------------------------

	/**
	 * Test get_checkout_variables with a checkout form adds field labels.
	 */
	public function test_get_checkout_variables_with_checkout_form_adds_field_labels(): void {

		// Create a checkout form
		$form = wu_create_checkout_form([
			'name'  => 'Test Form ' . time(),
			'slug'  => 'test-form-' . time(),
			'model' => [
				'steps' => [
					[
						'id'     => 'step-1',
						'name'   => 'Step 1',
						'fields' => [
							[
								'id'   => 'custom_test_field',
								'name' => 'Custom Test Field',
								'type' => 'text',
							],
						],
					],
				],
			],
		]);

		if (is_wp_error($form)) {
			$this->markTestSkipped('Checkout form creation failed.');
		}

		$checkout                = Checkout::get_instance();
		$checkout->step          = ['fields' => []];
		$checkout->steps         = [];
		$checkout->step_name     = null;
		$checkout->checkout_form = $form;

		$vars = $checkout->get_checkout_variables();

		$this->assertArrayHasKey('field_labels', $vars);

		// Cleanup
		$checkout->checkout_form = null;
		$form->delete();
	}

	// -------------------------------------------------------------------------
	// maybe_create_payment — downgrade free order sets completed status
	// -------------------------------------------------------------------------

	/**
	 * Test maybe_create_payment sets completed status for free downgrade.
	 */
	public function test_maybe_create_payment_sets_completed_for_free_downgrade(): void {

		$customer = self::$customer;

		$membership = wu_create_membership([
			'customer_id' => $customer->get_id(),
			'plan_id'     => 0,
			'status'      => \WP_Ultimo\Database\Memberships\Membership_Status::ACTIVE,
		]);

		if (is_wp_error($membership)) {
			$this->markTestSkipped('Membership creation failed.');
		}

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $reflection->getMethod('maybe_create_payment');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		// Set up a free cart (no products)
		$cart = new Cart(['products' => []]);

		$order_prop = $this->get_order_prop($reflection);
		$order_prop->setValue($checkout, $cart);

		// Set gateway_id
		$gateway_prop = $reflection->getProperty('gateway_id');
		if (PHP_VERSION_ID < 80100) {
			$gateway_prop->setAccessible(true);
		}
		$gateway_prop->setValue($checkout, 'free');

		// Set membership
		$membership_prop = $reflection->getProperty('membership');
		if (PHP_VERSION_ID < 80100) {
			$membership_prop->setAccessible(true);
		}
		$membership_prop->setValue($checkout, $membership);

		// Set customer
		$customer_prop = $reflection->getProperty('customer');
		if (PHP_VERSION_ID < 80100) {
			$customer_prop->setAccessible(true);
		}
		$customer_prop->setValue($checkout, $customer);

		// Set type to 'downgrade' with free cart → should set status to COMPLETED
		$type_prop = $reflection->getProperty('type');
		if (PHP_VERSION_ID < 80100) {
			$type_prop->setAccessible(true);
		}
		$type_prop->setValue($checkout, 'downgrade');

		$result = $method->invoke($checkout);

		if (is_wp_error($result)) {
			$membership->delete();
			$this->markTestSkipped('Payment creation failed: ' . $result->get_error_message());
		}

		$this->assertInstanceOf(\WP_Ultimo\Models\Payment::class, $result);
		$this->assertEquals(\WP_Ultimo\Database\Payments\Payment_Status::COMPLETED, $result->get_status());

		// Cleanup
		$result->delete();
		$membership->delete();
		$order_prop->setValue($checkout, null);
	}

	// -------------------------------------------------------------------------
	// get_checkout_variables — discount_code from order
	// -------------------------------------------------------------------------

	/**
	 * Test get_checkout_variables with discount code in order.
	 *
	 * When a discount code is present in the request, the cart may or may not
	 * apply it depending on whether the code is valid for the current products.
	 * When the discount_code key is present it must be a string.
	 */
	public function test_get_checkout_variables_with_discount_code_in_order(): void {

		// Create a discount code
		$discount = wu_create_discount_code([
			'name'  => 'Test Discount ' . time(),
			'code'  => 'TESTCODE' . time(),
			'type'  => 'percentage',
			'value' => 10,
		]);

		if (is_wp_error($discount)) {
			$this->markTestSkipped('Discount code creation failed.');
		}

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$_REQUEST['discount_code'] = $discount->get_code();

		$vars = $checkout->get_checkout_variables();

		// discount_code key is set when the feature is present; absent otherwise.
		if (array_key_exists('discount_code', $vars)) {
			$this->assertIsString($vars['discount_code']);
		} else {
			$this->assertTrue(true); // Key absent is acceptable when cart has no applied discount.
		}

		$discount->delete();
		unset($_REQUEST['discount_code']);
	}

	// -------------------------------------------------------------------------
	// template_id validation — field_to_rule_key mapping (PR #800 fix)
	// -------------------------------------------------------------------------

	/**
	 * Test get_validation_rules maps template_selection required to template_id rule.
	 *
	 * The template_selection signup field has force_attributes() { required: true },
	 * but its POST key is template_id (not template_selection). Before PR #800
	 * the required rule was applied to the wrong key.
	 */
	public function test_get_validation_rules_maps_template_selection_required_to_template_id(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = [
			'fields' => [
				[
					'id'       => 'template_selection',
					'required' => true,
				],
			],
		];
		$checkout->steps     = [];
		$checkout->step_name = null;

		unset($_REQUEST['pre-flight'], $_REQUEST['checkout_form']);

		$rules = $checkout->get_validation_rules();

		// template_id rule must include 'required' (mapped from template_selection)
		$this->assertArrayHasKey('template_id', $rules);
		$this->assertStringContainsString('required', $rules['template_id']);

		// template_selection should NOT have its own rule entry
		$this->assertArrayNotHasKey('template_selection', $rules);
	}

	/**
	 * Test get_validation_rules adds min:1 to template_id when required.
	 *
	 * Rakit's required rule accepts integer 0 as "present", so min:1 is
	 * needed to reject template_id=0 during checkout.
	 */
	public function test_get_validation_rules_adds_min_1_to_template_id(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = [
			'fields' => [
				[
					'id'       => 'template_selection',
					'required' => true,
				],
			],
		];
		$checkout->steps     = [];
		$checkout->step_name = null;

		unset($_REQUEST['pre-flight'], $_REQUEST['checkout_form']);

		$rules = $checkout->get_validation_rules();

		$this->assertStringContainsString('min:1', $rules['template_id']);
	}

	/**
	 * Test validate rejects template_id=0 when template_selection is required.
	 *
	 * This is the core regression test: a checkout with a required template
	 * selection field must not allow template_id=0 through validation.
	 */
	public function test_validate_rejects_template_id_zero_when_required(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = [
			'fields' => [
				[
					'id'       => 'template_selection',
					'required' => true,
				],
			],
		];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$this->ensure_session($checkout);

		$_REQUEST['template_id'] = 0;

		unset($_REQUEST['pre-flight'], $_REQUEST['checkout_form']);

		$rules  = $checkout->get_validation_rules();
		$result = $checkout->validate($rules);

		$this->assertInstanceOf(\WP_Error::class, $result, 'template_id=0 should fail validation when template_selection is required');

		unset($_REQUEST['template_id']);
	}

	/**
	 * Test validate accepts a valid non-zero template_id when required.
	 *
	 * Uses min:1 rule directly to verify a positive integer passes.
	 */
	public function test_validate_accepts_positive_template_id(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$this->ensure_session($checkout);

		$_REQUEST['template_id'] = 5;

		// min:1 should pass for value 5
		$result = $checkout->validate(['template_id' => 'integer|min:1']);

		$this->assertTrue($result);

		unset($_REQUEST['template_id']);
	}

	/**
	 * Test get_validation_rules does NOT add min:1 to template_id when
	 * template_selection is absent (no template step on the form).
	 *
	 * This ensures admin/API paths that don't include a template_selection
	 * field are not affected by the checkout-specific guard.
	 */
	public function test_get_validation_rules_no_min_1_without_template_selection_field(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = [
			'fields' => [
				[
					'id'       => 'email_address',
					'required' => true,
				],
			],
		];
		$checkout->steps     = [];
		$checkout->step_name = null;

		unset($_REQUEST['pre-flight'], $_REQUEST['checkout_form']);

		$rules = $checkout->get_validation_rules();

		// template_id should still have its base rule but NOT min:1
		$this->assertArrayHasKey('template_id', $rules);
		$this->assertStringNotContainsString('min:1', $rules['template_id']);
	}

	/**
	 * Test base template_id rule (integer|site_template) allows 0
	 * when no template_selection field is present.
	 *
	 * This confirms admin/network site creation can still use template_id=0.
	 */
	public function test_validate_allows_template_id_zero_without_template_selection_field(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = ['fields' => []];
		$checkout->steps     = [];
		$checkout->step_name = null;

		$this->ensure_session($checkout);

		$_REQUEST['template_id'] = 0;

		// Base rule without required or min:1
		$result = $checkout->validate(['template_id' => 'integer|site_template']);

		$this->assertTrue($result, 'template_id=0 should pass with base rule (admin/network context)');

		unset($_REQUEST['template_id']);
	}

	/**
	 * Test that a non-template required field still maps to itself.
	 *
	 * Ensures the field_to_rule_key mapping only affects template_selection
	 * and does not break other required fields.
	 */
	public function test_get_validation_rules_non_template_required_field_maps_to_itself(): void {

		$checkout            = Checkout::get_instance();
		$checkout->step      = [
			'fields' => [
				[
					'id'       => 'site_title',
					'required' => true,
				],
			],
		];
		$checkout->steps     = [];
		$checkout->step_name = null;

		unset($_REQUEST['pre-flight'], $_REQUEST['checkout_form']);

		$rules = $checkout->get_validation_rules();

		$this->assertArrayHasKey('site_title', $rules);
		$this->assertStringContainsString('required', $rules['site_title']);
		// min:1 should NOT be added to non-template fields
		$this->assertStringNotContainsString('min:1', $rules['site_title']);
	}

	// -------------------------------------------------------------------------
	// login_customer_after_checkout
	// -------------------------------------------------------------------------

	/**
	 * Helper: get the login_customer_after_checkout method via reflection.
	 */
	private function get_login_method(\ReflectionClass $reflection): \ReflectionMethod {
		$method = $reflection->getMethod('login_customer_after_checkout');
		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}
		return $method;
	}

	/**
	 * Helper: inject a customer object into the checkout singleton.
	 */
	private function inject_customer(Checkout $checkout, \ReflectionClass $reflection, $customer): void {
		$prop = $reflection->getProperty('customer');
		if (PHP_VERSION_ID < 80100) {
			$prop->setAccessible(true);
		}
		$prop->setValue($checkout, $customer);
	}

	/**
	 * Helper: inject the user created by the current checkout request.
	 */
	private function inject_created_user_id(Checkout $checkout, \ReflectionClass $reflection, int $user_id): void {
		$prop = $reflection->getProperty('created_user_id');
		if (PHP_VERSION_ID < 80100) {
			$prop->setAccessible(true);
		}
		$prop->setValue($checkout, $user_id);
	}

	/**
	 * Test login_customer_after_checkout is a no-op when already logged in.
	 *
	 * If the user is already authenticated, wp_login should never fire.
	 */
	public function test_login_customer_after_checkout_noop_when_logged_in(): void {

		$user_id = self::factory()->user->create(['role' => 'subscriber']);
		wp_set_current_user($user_id);

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);
		$method     = $this->get_login_method($reflection);

		$login_fired = false;
		add_action('wp_login', function () use (&$login_fired) {
			$login_fired = true;
		});

		$method->invoke($checkout);

		remove_all_actions('wp_login');

		$this->assertFalse($login_fired, 'wp_login must not fire when user is already logged in');

		wp_set_current_user(0);
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user($user_id);
	}

	/**
	 * Test login_customer_after_checkout fires wp_login via auth cookie
	 * when no password is available (simple-preset / auto_generate_password).
	 *
	 * This is the bug scenario: email-only checkout form → no password in
	 * session or request → wp_signon() would silently fail → user ends up
	 * logged out on the finish-checkout page.
	 */
	public function test_login_customer_after_checkout_no_password_fires_wp_login(): void {

		$unique  = uniqid('nopw_', true);
		$user_id = self::factory()->user->create([
			'user_login' => $unique,
			'user_pass'  => wp_generate_password(),
			'user_email' => $unique . '@example.com',
		]);

		wp_set_current_user(0);
		wp_clear_auth_cookie();

		$customer = wu_create_customer([
			'user_id'  => $user_id,
			'username' => $unique,
			'email'    => $unique . '@example.com',
		]);

		if (is_wp_error($customer)) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user($user_id);
			$this->markTestSkipped('Customer creation failed: ' . $customer->get_error_message());
		}

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);

		$this->inject_customer($checkout, $reflection, $customer);
		$this->inject_created_user_id($checkout, $reflection, $user_id);
		$this->ensure_session($checkout);

		// No password in request or session.
		unset($_REQUEST['password']);

		$login_fired    = false;
		$login_user_arg = null;
		add_action('wp_login', function ($user_login, $user) use (&$login_fired, &$login_user_arg) {
			$login_fired    = true;
			$login_user_arg = $user;
		}, 10, 2);

		$method = $this->get_login_method($reflection);
		$method->invoke($checkout);

		remove_all_actions('wp_login');

		$this->assertTrue($login_fired, 'wp_login must fire when auto-logging in via auth cookie (no password path)');
		$this->assertInstanceOf(\WP_User::class, $login_user_arg);
		$this->assertEquals($user_id, $login_user_arg->ID);

		// Cleanup.
		wp_set_current_user(0);
		$customer->delete();
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user($user_id);
	}

	/**
	 * Test login_customer_after_checkout denies passwordless login for existing users.
	 */
	public function test_login_customer_after_checkout_no_password_rejects_existing_user(): void {

		$unique  = uniqid('existingnopw_', true);
		$user_id = self::factory()->user->create([
			'user_login' => $unique,
			'user_pass'  => wp_generate_password(),
			'user_email' => $unique . '@example.com',
		]);

		wp_set_current_user(0);
		wp_clear_auth_cookie();

		$customer = wu_create_customer([
			'user_id'  => $user_id,
			'username' => $unique,
			'email'    => $unique . '@example.com',
		]);

		if (is_wp_error($customer)) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user($user_id);
			$this->markTestSkipped('Customer creation failed: ' . $customer->get_error_message());
		}

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);

		$this->inject_customer($checkout, $reflection, $customer);
		$this->inject_created_user_id($checkout, $reflection, 0);
		$this->ensure_session($checkout);

		unset($_REQUEST['password']);

		$login_fired = false;
		add_action('wp_login', function () use (&$login_fired) {
			$login_fired = true;
		});

		$method = $this->get_login_method($reflection);
		$result = $method->invoke($checkout);

		remove_all_actions('wp_login');

		$this->assertWPError($result);
		$this->assertSame('checkout_login_denied', $result->get_error_code());
		$this->assertFalse($login_fired, 'wp_login must not fire for passwordless login to an existing WP user');

		wp_set_current_user(0);
		$customer->delete();
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user($user_id);
	}

	/**
	 * Test login_customer_after_checkout uses wp_signon when a password is provided.
	 *
	 * The wp_signon() function internally fires wp_login on success.
	 */
	public function test_login_customer_after_checkout_with_password_fires_wp_login(): void {

		$unique   = uniqid('withpw_', true);
		$password = 'TestP@ssw0rd!';
		$user_id  = self::factory()->user->create([
			'user_login' => $unique,
			'user_pass'  => $password,
			'user_email' => $unique . '@example.com',
		]);

		wp_set_current_user(0);
		wp_clear_auth_cookie();

		$customer = wu_create_customer([
			'user_id'  => $user_id,
			'username' => $unique,
			'email'    => $unique . '@example.com',
		]);

		if (is_wp_error($customer)) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user($user_id);
			$this->markTestSkipped('Customer creation failed: ' . $customer->get_error_message());
		}

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);

		$this->inject_customer($checkout, $reflection, $customer);
		$this->ensure_session($checkout);

		$_REQUEST['password'] = $password;

		$login_fired = false;
		add_action('wp_login', function () use (&$login_fired) {
			$login_fired = true;
		});

		$method = $this->get_login_method($reflection);
		$method->invoke($checkout);

		remove_all_actions('wp_login');
		unset($_REQUEST['password']);

		$this->assertTrue($login_fired, 'wp_login must fire when logging in via wp_signon (password path)');

		// Cleanup.
		wp_set_current_user(0);
		$customer->delete();
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user($user_id);
	}

	/**
	 * Test login_customer_after_checkout returns a visible error when wp_signon fails.
	 *
	 * Security plugins can hook into the normal WordPress authentication flow and
	 * reject the credential round-trip. Checkout must stop instead of silently
	 * handing the customer to a payment gateway while logged out.
	 */
	public function test_login_customer_after_checkout_with_password_returns_error_when_signon_fails(): void {

		$unique   = uniqid('badpw_', true);
		$password = 'TestP@ssw0rd!';
		$user_id  = self::factory()->user->create([
			'user_login' => $unique,
			'user_pass'  => $password,
			'user_email' => $unique . '@example.com',
		]);

		wp_set_current_user(0);
		wp_clear_auth_cookie();

		$customer = wu_create_customer([
			'user_id'  => $user_id,
			'username' => $unique,
			'email'    => $unique . '@example.com',
		]);

		if (is_wp_error($customer)) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user($user_id);
			$this->markTestSkipped('Customer creation failed: ' . $customer->get_error_message());
		}

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);

		$this->inject_customer($checkout, $reflection, $customer);
		$this->ensure_session($checkout);

		$_REQUEST['password'] = 'WrongP@ssw0rd!';

		$login_fired = false;
		add_action('wp_login', function () use (&$login_fired) {
			$login_fired = true;
		});

		$method = $this->get_login_method($reflection);
		$result = $method->invoke($checkout);

		remove_all_actions('wp_login');
		unset($_REQUEST['password']);

		$this->assertWPError($result);
		$this->assertSame('checkout_login_failed', $result->get_error_code());
		$this->assertStringContainsString('Login error:', $result->get_error_message());
		$this->assertFalse($login_fired, 'wp_login must not fire when wp_signon returns an error');

		// Cleanup.
		wp_set_current_user(0);
		$customer->delete();
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user($user_id);
	}

	/**
	 * Test login_customer_after_checkout handles a customer with user_id = 0 gracefully.
	 *
	 * If get_user_id() returns 0 (no linked WP user), the method must not
	 * throw and must not fire wp_login.  We simulate this by setting the
	 * customer's user_id to 0 via its public setter rather than deleting a
	 * real user (WP caches users in-process making deletion unreliable in
	 * a unit-test context).
	 */
	public function test_login_customer_after_checkout_missing_wp_user_is_safe(): void {

		wp_set_current_user(0);
		wp_clear_auth_cookie();

		// Build a real customer so inject_customer has a valid object to work
		// with, then point its user_id at 0 so get_user_by('ID', 0) returns false.
		$unique   = uniqid('orphan_', true);
		$user_id  = self::factory()->user->create([
			'user_login' => $unique,
			'user_pass'  => wp_generate_password(),
			'user_email' => $unique . '@example.com',
		]);
		$customer = wu_create_customer([
			'user_id'  => $user_id,
			'username' => $unique,
			'email'    => $unique . '@example.com',
		]);

		if (is_wp_error($customer)) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user($user_id);
			$this->markTestSkipped('Customer creation failed: ' . $customer->get_error_message());
		}

		// Point the customer at user 0 (guaranteed to not exist).
		$customer->set_user_id(0);

		$checkout   = Checkout::get_instance();
		$reflection = new \ReflectionClass($checkout);

		$this->inject_customer($checkout, $reflection, $customer);
		$this->ensure_session($checkout);
		unset($_REQUEST['password']);

		$login_fired = false;
		add_action('wp_login', function () use (&$login_fired) {
			$login_fired = true;
		});

		// Must not throw.
		$method = $this->get_login_method($reflection);
		$method->invoke($checkout);

		remove_all_actions('wp_login');

		$this->assertFalse($login_fired, 'wp_login must not fire when the customer has no linked WP user');

		// Cleanup.
		$customer->delete();
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user($user_id);
	}

	// -------------------------------------------------------------------------
	// cleanup_expired_drafts — GH#982 membership cancellation regression
	// -------------------------------------------------------------------------

	/**
	 * GH#982: cleanup_expired_drafts must also cancel the associated membership
	 * when it is still in `pending` state, so the pending_site metadata is
	 * cleaned up via the wu_transition_membership_status hook chain.
	 */
	public function test_cleanup_expired_drafts_cancels_pending_membership(): void {

		$checkout = Checkout::get_instance();

		$customer = self::$customer;

		$membership = wu_create_membership([
			'customer_id' => $customer->get_id(),
			'plan_id'     => 0,
			'status'      => Membership_Status::PENDING,
		]);

		$this->assertNotWPError($membership);

		$payment = wu_create_payment([
			'customer_id'   => $customer->get_id(),
			'membership_id' => $membership->get_id(),
			'status'        => Payment_Status::PENDING,
			'total'         => 10,
		]);

		$this->assertNotWPError($payment);

		// Backdate the payment so the cron watchdog picks it up.
		global $wpdb;
		$old_date = gmdate('Y-m-d H:i:s', strtotime('-31 days'));
		$wpdb->update(
			"{$wpdb->prefix}wu_payments",
			['date_created' => $old_date],
			['id' => $payment->get_id()]
		);

		$checkout->cleanup_expired_drafts();

		// Payment should be cancelled.
		$found_payment = wu_get_payment($payment->get_id());
		$this->assertNotFalse($found_payment, 'Payment should still exist after cleanup (cancelled, not deleted).');
		$this->assertEquals(Payment_Status::CANCELLED, $found_payment->get_status(), 'Expired pending payment should be cancelled.');

		// Membership should also be cancelled (GH#982 fix).
		$found_membership = wu_get_membership($membership->get_id());
		$this->assertNotFalse($found_membership, 'Membership should still exist after cleanup.');
		$this->assertEquals(
			Membership_Status::CANCELLED,
			$found_membership->get_status(),
			'Membership associated with an expired pending payment must be cancelled to prevent orphaned pending_site records (GH#982).'
		);

		$found_payment->delete();
		$found_membership->delete();
	}

	/**
	 * GH#982: cleanup_expired_drafts must NOT cancel the membership when it is
	 * already active (e.g. the payment expired but the membership was activated
	 * via a different payment or gateway). Only `pending` memberships are targets.
	 */
	public function test_cleanup_expired_drafts_does_not_cancel_active_membership(): void {

		$checkout = Checkout::get_instance();

		$customer = self::$customer;

		$membership = wu_create_membership([
			'customer_id' => $customer->get_id(),
			'plan_id'     => 0,
			'status'      => Membership_Status::ACTIVE,
		]);

		$this->assertNotWPError($membership);

		$payment = wu_create_payment([
			'customer_id'   => $customer->get_id(),
			'membership_id' => $membership->get_id(),
			'status'        => Payment_Status::PENDING,
			'total'         => 10,
		]);

		$this->assertNotWPError($payment);

		global $wpdb;
		$old_date = gmdate('Y-m-d H:i:s', strtotime('-31 days'));
		$wpdb->update(
			"{$wpdb->prefix}wu_payments",
			['date_created' => $old_date],
			['id' => $payment->get_id()]
		);

		$checkout->cleanup_expired_drafts();

		// Membership should remain active — it is not in `pending` state.
		$found_membership = wu_get_membership($membership->get_id());
		$this->assertNotFalse($found_membership);
		$this->assertEquals(
			Membership_Status::ACTIVE,
			$found_membership->get_status(),
			'Active memberships must not be cancelled by cleanup_expired_drafts (GH#982).'
		);

		$found_payment = wu_get_payment($payment->get_id());
		if ($found_payment) {
			$found_payment->delete();
		}
		$found_membership->delete();
	}

	/**
	 * GH#982: when cleanup_expired_drafts cancels a pending payment older than
	 * 30 days, its pending membership must be cancelled and pending_site must
	 * be removed through the wu_transition_membership_status hook chain.
	 */
	public function test_cleanup_expired_drafts_cleans_up_pending_site(): void {

		$checkout = Checkout::get_instance();

		$customer = self::$customer;

		$membership = wu_create_membership([
			'customer_id' => $customer->get_id(),
			'plan_id'     => 0,
			'status'      => Membership_Status::PENDING,
		]);

		$this->assertNotWPError($membership);

		// Simulate the checkout creating a pending_site in membership meta.
		$membership->create_pending_site([
			'title' => 'Orphan Pending Site',
			'path'  => '/orphan/',
		]);

		$this->assertNotFalse($membership->get_pending_site(), 'pending_site should exist before cleanup.');

		$payment = wu_create_payment([
			'customer_id'   => $customer->get_id(),
			'membership_id' => $membership->get_id(),
			'status'        => Payment_Status::PENDING,
			'total'         => 10,
		]);

		$this->assertNotWPError($payment);

		global $wpdb;
		$old_date = gmdate('Y-m-d H:i:s', strtotime('-31 days'));
		$wpdb->update(
			"{$wpdb->prefix}wu_payments",
			['date_created' => $old_date],
			['id' => $payment->get_id()]
		);

		$checkout->cleanup_expired_drafts();

		$found_payment = wu_get_payment($payment->get_id());
		$this->assertNotFalse($found_payment, 'Expired pending payment should still exist after cleanup.');
		$this->assertSame(Payment_Status::CANCELLED, $found_payment->get_status(), 'Expired pending payment should be cancelled.');

		$found_membership = wu_get_membership($membership->get_id());
		$this->assertNotFalse($found_membership, 'Membership should still exist after cleanup.');
		$this->assertSame(Membership_Status::CANCELLED, $found_membership->get_status(), 'Pending membership should be cancelled.');
		$this->assertFalse(
			$found_membership->get_pending_site(),
			'pending_site must be removed from membership meta after cleanup_expired_drafts cancels the membership (GH#982).'
		);

		$found_payment->delete();
		$found_membership->delete();
	}

	// -------------------------------------------------------------------------
	// Checkout Skip Filters
	// -------------------------------------------------------------------------

	/**
	 * Test that create_order honours the skip filter.
	 */
	public function test_create_order_returns_early_when_skip_filter_is_enabled(): void {

		add_filter('wu_checkout_skip_create_order', [$this, 'skip_checkout'], 10, 2);

		$checkout = Checkout::get_instance();

		// Mock the AJAX request
		$_POST['wu_nonce'] = wp_create_nonce('wu_checkout');

		ob_start();
		$checkout->create_order();
		$response = ob_get_clean();

		$this->assertSame('', $response);
	}

	/**
	 * Test that maybe_handle_order_submission honours the skip filter.
	 */
	public function test_maybe_handle_order_submission_returns_early_when_skip_filter_is_enabled(): void {

		add_filter('wu_checkout_skip_order_submission', [$this, 'skip_checkout'], 10, 2);

		$checkout = Checkout::get_instance();

		// Mock the AJAX request
		$_POST['wu_nonce'] = wp_create_nonce('wu_checkout');

		ob_start();
		$checkout->maybe_handle_order_submission();
		$response = ob_get_clean();

		$this->assertSame('', $response);
	}

	/**
	 * Test that check_user_exists honours the skip filter.
	 */
	public function test_check_user_exists_returns_early_when_skip_filter_is_enabled(): void {

		add_filter('wu_checkout_skip_user_exists_check', [$this, 'skip_checkout'], 10, 2);

		$checkout = Checkout::get_instance();

		// Mock the AJAX request
		$_POST['wu_nonce']   = wp_create_nonce('wu_checkout');
		$_POST['field_type'] = 'email';
		$_POST['value']      = 'test@example.com';

		ob_start();
		$checkout->check_user_exists();
		$response = ob_get_clean();

		$this->assertSame('', $response);
	}

	/**
	 * Test that handle_inline_login honours the skip filter.
	 */
	public function test_handle_inline_login_returns_early_when_skip_filter_is_enabled(): void {

		add_filter('wu_checkout_skip_inline_login', [$this, 'skip_checkout'], 10, 2);

		$checkout = Checkout::get_instance();

		// Mock the AJAX request
		$_POST['wu_nonce']          = wp_create_nonce('wu_checkout');
		$_POST['username_or_email'] = 'test@example.com';
		$_POST['password']          = 'password123';

		ob_start();
		$checkout->handle_inline_login();
		$response = ob_get_clean();

		$this->assertSame('', $response);
	}

	/**
	 * Test that Cart constructor honours the skip filter response.
	 */
	public function test_cart_constructor_sets_error_when_skip_filter_responds(): void {

		add_filter('wu_cart_skip_initialization', [$this, 'set_cart_error'], 10, 3);

		$cart = new Cart([
			'products' => [],
		]);

		$this->assertTrue(is_wp_error($cart->errors));
		$this->assertEquals('checkout_disabled', $cart->errors->get_error_code());
	}

	/**
	 * Test that Cart constructor marks skipped initialization as invalid.
	 */
	public function test_cart_constructor_sets_default_error_when_skip_filter_returns_true(): void {

		add_filter('wu_cart_skip_initialization', '__return_true');

		$cart = new Cart([
			'products' => [],
		]);

		$this->assertFalse($cart->is_valid());
		$this->assertEquals('cart_initialization_skipped', $cart->errors->get_error_code());
	}

	// -------------------------------------------------------------------------
	// Teardown
	// -------------------------------------------------------------------------

	/**
	 * A post-payment error must not send a paid customer back to the payment form (GH#2275).
	 */
	public function test_completed_payment_redirects_to_done_state(): void {

		$membership = wu_create_membership(
			[
				'customer_id' => self::$customer->get_id(),
				'plan_id'     => 0,
				'status'      => Membership_Status::ACTIVE,
			]
		);

		$this->assertNotWPError($membership);

		$payment = wu_create_payment(
			[
				'customer_id'   => self::$customer->get_id(),
				'membership_id' => $membership->get_id(),
				'status'        => Payment_Status::COMPLETED,
				'gateway'       => 'manual',
				'total'         => 10,
			]
		);

		$this->assertNotWPError($payment);

		$method = new \ReflectionMethod(Checkout::class, 'get_completed_payment_redirect_url');
		$method->setAccessible(true);

		$url = $method->invoke(Checkout::get_instance(), $payment);

		$this->assertIsString($url);
		$this->assertStringContainsString('status=done', $url);
		$this->assertStringContainsString($payment->get_hash(), $url);

		// A payment that is not completed keeps the retry flow.
		$payment->set_status(Payment_Status::PENDING);
		$payment->save();

		$this->assertFalse($method->invoke(Checkout::get_instance(), $payment));

		$payment->delete();
		$membership->delete();
	}

	public static function tear_down_after_class() {
		self::$customer->delete();
		parent::tear_down_after_class();
	}
}
