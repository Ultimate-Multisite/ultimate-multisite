<?php
/**
 * SSO unit tests.
 *
 * @package WP_Ultimo\SSO
 */

namespace WP_Ultimo\SSO;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Tests inspect local source files.

/**
 * Unit tests for SSO class.
 *
 * Covers utility methods, filter integrations, early return guards,
 * and the JSONP Content-Type header fix.
 */
class SSO_Test extends \WP_UnitTestCase {

	/**
	 * Set up test fixtures.
	 */
	protected function setUp(): void {
		parent::setUp();

		add_filter('wu_sso_enabled', '__return_true');

		add_filter(
			'wu_sso_salt',
			function () {
				return 'test-salt';
			}
		);
	}

	/**
	 * Tear down test fixtures.
	 */
	protected function tearDown(): void {
		remove_all_filters('wu_sso_enabled');
		remove_all_filters('wu_sso_salt');
		remove_all_filters('wu_sso_get_strategy');
		remove_all_filters('wu_sso_get_url_path');
		remove_all_filters('mercator.sso.enabled');

		unset($_REQUEST['return_type']);
		unset($_REQUEST['broker']);
		unset($_REQUEST['sso_verify']);
		unset($_REQUEST['wu_sso_token']);
		unset($_REQUEST['sso']);
		unset($_REQUEST['return_url']);
		unset($_REQUEST['redirect_to']);
		unset($_REQUEST['_jsonp']);
		unset($_COOKIE['wu_sso_denied']);
		unset($_COOKIE['wu_sso_redirect_attempts']);
		unset($_SERVER['HTTP_REFERER']);

		remove_all_filters('wu_sso_redirect_loop_threshold');
		remove_all_filters('wu_sso_redirect_loop_window');

		parent::tearDown();
	}

	// ------------------------------------------------------------------
	// is_enabled
	// ------------------------------------------------------------------

	/**
	 * Test is_enabled returns true when the filter returns true.
	 */
	public function test_is_enabled_returns_true_when_filter_returns_true(): void {
		$sso = SSO::get_instance();

		$this->assertTrue($sso->is_enabled());
	}

	/**
	 * Test is_enabled returns false when the filter returns false.
	 */
	public function test_is_enabled_returns_false_when_filter_returns_false(): void {
		remove_all_filters('wu_sso_enabled');
		add_filter('wu_sso_enabled', '__return_false');

		$sso = SSO::get_instance();

		$this->assertFalse($sso->is_enabled());
	}

	// ------------------------------------------------------------------
	// force_secure_login_cookie
	// ------------------------------------------------------------------

	/**
	 * Test force_secure_login_cookie returns a boolean value.
	 */
	public function test_force_secure_login_cookie_returns_boolean(): void {
		$sso    = SSO::get_instance();
		$result = $sso->force_secure_login_cookie();

		$this->assertIsBool($result);
	}

	// ------------------------------------------------------------------
	// get_url_path
	// ------------------------------------------------------------------

	/**
	 * Test get_url_path defaults to 'sso'.
	 */
	public function test_get_url_path_defaults_to_sso(): void {
		$sso = SSO::get_instance();

		$this->assertSame('sso', $sso->get_url_path());
	}

	/**
	 * Test get_url_path appends the action suffix.
	 */
	public function test_get_url_path_appends_action(): void {
		$sso = SSO::get_instance();

		$this->assertSame('sso-grant', $sso->get_url_path('grant'));
		$this->assertSame('sso-login', $sso->get_url_path('login'));
		$this->assertSame('sso-logout', $sso->get_url_path('logout'));
	}

	/**
	 * Test SSO logout token validates for the issuing user.
	 */
	public function test_sso_logout_token_validates_for_user(): void {
		$user_id = self::factory()->user->create();
		$sso     = SSO::get_instance();

		$generate = new \ReflectionMethod($sso, 'generate_sso_logout_token');
		$generate->setAccessible(true);

		$validate = new \ReflectionMethod($sso, 'validate_sso_logout_token');
		$validate->setAccessible(true);

		$result = $validate->invoke($sso, $generate->invoke($sso, $user_id));

		$this->assertIsArray($result);
		$this->assertSame($user_id, $result['user_id']);
		$this->assertNotEmpty($result['jti']);

		delete_site_transient('wu_sso_logout_' . $result['jti']);
	}

	/**
	 * Test SSO logout endpoint URL targets the main-site logout handoff.
	 */
	public function test_sso_logout_url_uses_logout_endpoint_and_jsonp(): void {
		$sso = SSO::get_instance();

		$method = new \ReflectionMethod($sso, 'get_sso_logout_url');
		$method->setAccessible(true);

		$url = $method->invoke($sso, 'token-value');

		$this->assertStringContainsString('/sso-logout', $url);
		$this->assertStringContainsString('_jsonp=wu_sso_logout', $url);
		$this->assertStringContainsString('wu_sso_logout_token=token-value', $url);
	}

	/**
	 * Test source registers the background SSO logout handlers.
	 */
	public function test_sso_source_registers_logout_handlers(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source inspection keeps this test lightweight.
		$source = file_get_contents(
			dirname(__DIR__, 3) . '/inc/sso/class-sso.php'
		);

		$this->assertStringContainsString('wu_sso_handle_sso_logout_grant', $source);
		$this->assertStringContainsString('wu_sso_handle_sso_logout', $source);
		$this->assertStringContainsString('logout_redirect', $source);
		$this->assertStringContainsString('wp_login', $source);
		$this->assertStringContainsString('clear_sso_denied_cookie', $source);
	}

	/**
	 * Test get_url_path respects the wu_sso_get_url_path filter.
	 */
	public function test_get_url_path_respects_filter(): void {
		add_filter(
			'wu_sso_get_url_path',
			function () {
				return 'mysso';
			}
		);

		$sso = SSO::get_instance();

		$this->assertSame('mysso', $sso->get_url_path());
		$this->assertSame('mysso-grant', $sso->get_url_path('grant'));
	}

	/**
	 * Test nested return_url values are extracted from redirect_to.
	 */
	public function test_get_sso_return_url_extracts_nested_return_url_from_redirect_to(): void {
		$sso        = SSO::get_instance();
		$return_url = 'https://customer.example.com/wp/wp-admin/';

		$_REQUEST['redirect_to'] = add_query_arg(
			'return_url',
			$return_url,
			home_url('/wp-login.php')
		);

		$method = new \ReflectionMethod($sso, 'get_sso_return_url');
		$method->setAccessible(true);

		$this->assertSame($return_url, $method->invoke($sso));
	}

	/**
	 * Test broker /sso handoff URLs are unwrapped before token minting.
	 */
	public function test_get_sso_return_url_unwraps_broker_sso_handoff_return_url(): void {
		$sso        = SSO::get_instance();
		$return_url = 'https://customer.example.com/wp/wp-admin/';

		$_REQUEST['return_url'] = add_query_arg(
			'return_url',
			$return_url,
			'https://customer.example.com/sso'
		);

		$method = new \ReflectionMethod($sso, 'get_sso_return_url');
		$method->setAccessible(true);

		$this->assertSame($return_url, $method->invoke($sso));
	}

	/**
	 * Test nested return_url values are sanitized when extracted from redirect_to.
	 */
	public function test_get_sso_return_url_sanitizes_nested_return_url_from_redirect_to(): void {
		$sso = SSO::get_instance();

		$_REQUEST['redirect_to'] = add_query_arg(
			'return_url',
			'javascript:alert(1)',
			home_url('/wp-login.php')
		);

		$method = new \ReflectionMethod($sso, 'get_sso_return_url');
		$method->setAccessible(true);

		$this->assertSame('', $method->invoke($sso));
	}

	/**
	 * Test cookie-less SSO tokens are one-time tokens for the target audience host.
	 */
	public function test_cookie_less_sso_token_validates_once_for_target_audience(): void {
		$user_id = self::factory()->user->create();
		$sso     = SSO::get_instance();

		$generate = new \ReflectionMethod($sso, 'generate_sso_token');
		$generate->setAccessible(true);

		$validate = new \ReflectionMethod($sso, 'validate_sso_token');
		$validate->setAccessible(true);

		$token = $generate->invoke($sso, $user_id, home_url('/wp-admin/'));

		$this->assertSame(['user_id' => $user_id], $validate->invoke($sso, $token));

		$second_result = $validate->invoke($sso, $token);

		$this->assertWPError($second_result);
		$this->assertSame('invalid_token', $second_result->get_error_code());
	}

	/**
	 * Test cookie-less SSO tokens are rejected when replayed on the wrong host.
	 */
	public function test_cookie_less_sso_token_rejects_wrong_audience(): void {
		$user_id = self::factory()->user->create();
		$sso     = SSO::get_instance();

		$generate = new \ReflectionMethod($sso, 'generate_sso_token');
		$generate->setAccessible(true);

		$validate = new \ReflectionMethod($sso, 'validate_sso_token');
		$validate->setAccessible(true);

		$token  = $generate->invoke($sso, $user_id, 'https://customer.example.com/wp-admin/');
		$result = $validate->invoke($sso, $token);

		$this->assertWPError($result);
		$this->assertSame('invalid_audience', $result->get_error_code());
	}

	/**
	 * GHSA-qh2w-5cww-9wxr: a captured network admin token cannot be redeemed
	 * on a customer-controlled mapped domain, even with a valid signature.
	 */
	public function test_cookie_less_sso_token_redemption_rejects_super_admin_on_customer_domain(): void {
		$user_id     = self::factory()->user->create();
		$blog_id     = self::factory()->blog->create();
		$domain_name = 'sso-redeem-customer.example.net';
		$domain      = wu_create_domain(
			[
				'blog_id'        => $blog_id,
				'domain'         => $domain_name,
				'active'         => true,
				'primary_domain' => true,
				'secure'         => true,
				'stage'          => \WP_Ultimo\Database\Domains\Domain_Stage::DONE,
			]
		);

		if (is_wp_error($domain) || ! $domain instanceof \WP_Ultimo\Models\Domain) {
			$this->markTestSkipped('Could not create mapped domain fixture.');
		}

		wp_cache_delete('domain:' . $domain_name, 'domain_mappings');
		wp_cache_delete('domain:www.' . $domain_name, 'domain_mappings');

		grant_super_admin($user_id);
		add_user_to_blog($blog_id, $user_id, 'subscriber');

		$sso = SSO::get_instance();

		$generate = new \ReflectionMethod($sso, 'generate_sso_token');
		$generate->setAccessible(true);

		$validate = new \ReflectionMethod($sso, 'validate_sso_token');
		$validate->setAccessible(true);

		$home_url = function () use ($domain_name) {
			return 'https://' . $domain_name;
		};

		add_filter('home_url', $home_url);

		try {
			// Minted directly, as a pre-fix issuer would have done.
			$signed = $generate->invoke($sso, $user_id, 'https://' . $domain_name . '/capture');
			$result = $validate->invoke($sso, $signed);
		} finally {
			remove_filter('home_url', $home_url);
			revoke_super_admin($user_id);
			$domain->delete();
			wp_cache_delete('domain:' . $domain_name, 'domain_mappings');
			wp_cache_delete('domain:www.' . $domain_name, 'domain_mappings');
		}

		$this->assertWPError($result);
		$this->assertSame('user_not_allowed', $result->get_error_code());
	}

	/**
	 * Test cross-domain redirect targets survive the token handoff.
	 */
	public function test_get_sso_redirect_to_preserves_cross_domain_redirect_to(): void {
		$sso         = SSO::get_instance();
		$return_url  = 'https://customer.example.com/';
		$redirect_to = 'https://customer.example.com/wp-admin/edit.php';

		$_REQUEST['redirect_to'] = $redirect_to;

		$method = new \ReflectionMethod($sso, 'get_sso_redirect_to');
		$method->setAccessible(true);

		$this->assertSame($redirect_to, $method->invoke($sso, $return_url));
	}

	/**
	 * Test percent-encoded (non-Latin) URL parameters are not stripped.
	 *
	 * The sanitize_text_field() function removes %xx octets, which turned an
	 * Arabic slug into /----/ on the first SSO round trip.
	 */
	public function test_input_preserves_percent_encoded_url_parameters(): void {
		$sso         = SSO::get_instance();
		$return_url  = 'https://customer.example.com/%d8%b2%d9%8a%d8%aa-%d8%b2%d9%8a%d8%aa/?a=1&b=2';
		$redirect_to = 'https://customer.example.com/%D9%85%D8%B1%D8%AD%D8%A8%D8%A7/';

		$_REQUEST['return_url']  = $return_url;
		$_REQUEST['redirect_to'] = $redirect_to;

		$this->assertSame($return_url, $sso->input('return_url'));
		$this->assertSame($redirect_to, $sso->input('redirect_to'));
		$this->assertSame('fallback', $sso->input('missing_key', 'fallback'));

		unset($_REQUEST['return_url'], $_REQUEST['redirect_to']);

		$this->assertSame('fallback', $sso->input('return_url', 'fallback'));
	}

	/**
	 * Test same-domain SSO login redirects honour the requested admin URL directly.
	 */
	public function test_handle_login_redirect_uses_redirect_to_when_return_url_is_same_domain(): void {
		$sso         = SSO::get_instance();
		$user_id     = self::factory()->user->create();
		$user        = get_user_by('id', $user_id);
		$return_url  = home_url('/');
		$redirect_to = admin_url();

		$_REQUEST['return_url']  = $return_url;
		$_REQUEST['redirect_to'] = $redirect_to;

		$this->assertSame(
			$redirect_to,
			$sso->handle_login_redirect($redirect_to, $redirect_to, $user)
		);
	}

	/**
	 * Test a customer login on a customer site passes through the main site; other logins do not.
	 */
	public function test_customer_login_on_subsite_also_signs_in_on_main_site(): void {
		$sso     = SSO::get_instance();
		$user_id = self::factory()->user->create();
		$other   = self::factory()->user->create();
		$blog_id = self::factory()->blog->create([
			'domain' => 'store-sso.example.com',
			'path'   => '/',
		]);

		$customer = wu_create_customer([
			'user_id'         => $user_id,
			'skip_validation' => true,
		]);
		$this->assertNotWPError($customer);

		unset($_REQUEST['return_url'], $_REQUEST['redirect_to']);

		// The main site's primary domain, which another test may have mapped.
		$main_host = wp_parse_url(wu_get_site(get_main_site_id())->get_active_site_url(), PHP_URL_HOST);

		$this->assertSame('/account/', $sso->handle_woocommerce_login_redirect('/account/', get_user_by('id', $user_id)));

		switch_to_blog($blog_id);

		$target = home_url('/my-account/');
		$url    = $sso->handle_woocommerce_login_redirect($target, get_user_by('id', $user_id));

		$this->assertSame($main_host, wp_parse_url($url, PHP_URL_HOST));
		parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $query);
		$this->assertNotEmpty($query['wu_sso_token']);
		$this->assertSame($target, $query['redirect_to']);

		$this->assertSame($target, $sso->handle_woocommerce_login_redirect($target, get_user_by('id', $other)));

		restore_current_blog();
	}

	/**
	 * Test broker /sso handoff URLs are not used as the post-token redirect target.
	 */
	public function test_get_sso_redirect_to_unwraps_broker_sso_handoff_redirect_to(): void {
		$sso         = SSO::get_instance();
		$return_url  = 'https://customer.example.com/';
		$redirect_to = 'https://customer.example.com/wp/wp-admin/';

		$_REQUEST['redirect_to'] = add_query_arg(
			'return_url',
			$redirect_to,
			'https://customer.example.com/sso'
		);

		$method = new \ReflectionMethod($sso, 'get_sso_redirect_to');
		$method->setAccessible(true);

		$this->assertSame($redirect_to, $method->invoke($sso, $return_url));
	}

	/**
	 * Test unwrapped broker /sso return URLs are used directly as the redirect target.
	 */
	public function test_get_sso_redirect_to_uses_unwrapped_broker_sso_return_url_directly(): void {
		$sso         = SSO::get_instance();
		$redirect_to = 'https://customer.example.com/wp/wp-admin/';
		$return_url  = add_query_arg(
			'return_url',
			$redirect_to,
			'https://customer.example.com/sso'
		);

		$method = new \ReflectionMethod($sso, 'get_sso_redirect_to');
		$method->setAccessible(true);

		$this->assertSame($redirect_to, $method->invoke($sso, $return_url));
	}

	/**
	 * Test cross-domain return URLs default to the customer root URL.
	 */
	public function test_get_sso_redirect_to_defaults_cross_domain_return_url_to_root(): void {
		$sso        = SSO::get_instance();
		$return_url = 'https://customer.example.com/';

		$method = new \ReflectionMethod($sso, 'get_sso_redirect_to');
		$method->setAccessible(true);

		$this->assertSame(
			'https://customer.example.com/',
			$method->invoke($sso, $return_url)
		);
	}

	/**
	 * Test repeated mapped-domain SSO redirects are capped to avoid loops.
	 */
	public function test_sso_redirect_loop_counter_skips_at_threshold(): void {
		$sso = SSO::get_instance();

		$_REQUEST['sso'] = 'login';

		add_filter(
			'wu_sso_redirect_loop_threshold',
			function () {
				return 2;
			}
		);

		$method = new \ReflectionMethod($sso, 'should_skip_redirect_due_to_loop');
		$method->setAccessible(true);

		$this->assertFalse($method->invoke($sso));
		$this->assertSame(1, $this->get_sso_redirect_attempt_count());

		$this->assertTrue($method->invoke($sso));
		$this->assertSame(2, $this->get_sso_redirect_attempt_count());
	}

	/**
	 * Test the redirect-loop counter restarts after its window expires.
	 */
	public function test_sso_redirect_loop_counter_resets_after_window(): void {
		$sso = SSO::get_instance();

		$_REQUEST['sso'] = 'login';

		add_filter(
			'wu_sso_redirect_loop_threshold',
			function () {
				return 2;
			}
		);

		add_filter(
			'wu_sso_redirect_loop_window',
			function () {
				return 60;
			}
		);

		$_COOKIE['wu_sso_redirect_attempts'] = '1:' . (time() - 120);

		$method = new \ReflectionMethod($sso, 'should_skip_redirect_due_to_loop');
		$method->setAccessible(true);

		$this->assertFalse($method->invoke($sso));
		$this->assertSame(1, $this->get_sso_redirect_attempt_count());
	}

	/**
	 * Test plain protected URL visits do not consume the SSO loop budget.
	 */
	public function test_sso_redirect_loop_counter_ignores_non_sso_requests(): void {
		$sso = SSO::get_instance();

		$method = new \ReflectionMethod($sso, 'should_skip_redirect_due_to_loop');
		$method->setAccessible(true);

		$this->assertFalse($method->invoke($sso));
		$this->assertSame(0, $this->get_sso_redirect_attempt_count());
	}

	/**
	 * Test SSO referers consume the redirect-loop budget.
	 */
	public function test_sso_redirect_loop_counter_counts_sso_referer(): void {
		$sso = SSO::get_instance();

		$_SERVER['HTTP_REFERER'] = home_url('/sso');

		$method = new \ReflectionMethod($sso, 'should_skip_redirect_due_to_loop');
		$method->setAccessible(true);

		$this->assertFalse($method->invoke($sso));
		$this->assertSame(1, $this->get_sso_redirect_attempt_count());
	}

	/**
	 * Get the redirect-attempt count from the test cookie.
	 *
	 * @return int
	 */
	private function get_sso_redirect_attempt_count(): int {

		$cookie = isset($_COOKIE['wu_sso_redirect_attempts']) ? sanitize_text_field(wp_unslash($_COOKIE['wu_sso_redirect_attempts'])) : '';

		return absint(strtok($cookie, ':'));
	}

	// ------------------------------------------------------------------
	// encode / decode
	// ------------------------------------------------------------------

	/**
	 * Test encode returns a non-numeric string.
	 */
	public function test_encode_returns_non_numeric_string(): void {
		$sso     = SSO::get_instance();
		$encoded = $sso->encode(42, $sso->salt());

		$this->assertIsString($encoded);
		$this->assertNotSame('42', $encoded);
	}

	/**
	 * Test decode returns the original value after encoding.
	 */
	public function test_decode_returns_original_value(): void {
		$sso     = SSO::get_instance();
		$salt    = $sso->salt();
		$encoded = $sso->encode(999, $salt);
		$decoded = $sso->decode($encoded, $salt);

		$this->assertSame(999, $decoded);
	}

	/**
	 * Test different salts produce different encoded values.
	 */
	public function test_different_salts_produce_different_encodings(): void {
		$sso = SSO::get_instance();

		$enc_a = $sso->encode(1, 'salt-a');
		$enc_b = $sso->encode(1, 'salt-b');

		$this->assertNotSame($enc_a, $enc_b);
	}

	// ------------------------------------------------------------------
	// get_strategy
	// ------------------------------------------------------------------

	/**
	 * Test get_strategy returns a valid strategy string.
	 */
	public function test_get_strategy_returns_string(): void {
		$sso = SSO::get_instance();

		$strategy = $sso->get_strategy();

		$this->assertContains($strategy, ['ajax', 'redirect']);
	}

	/**
	 * Test get_strategy respects the wu_sso_get_strategy filter.
	 */
	public function test_get_strategy_respects_filter(): void {
		add_filter(
			'wu_sso_get_strategy',
			function () {
				return 'ajax';
			}
		);

		$sso = SSO::get_instance();

		$this->assertSame('ajax', $sso->get_strategy());
	}

	// ------------------------------------------------------------------
	// get_return_type
	// ------------------------------------------------------------------

	/**
	 * Test get_return_type defaults to 'redirect' when no request param is set.
	 */
	public function test_get_return_type_defaults_to_redirect(): void {
		unset($_REQUEST['return_type']);

		$sso = SSO::get_instance();

		$this->assertSame('redirect', $sso->get_return_type());
	}

	/**
	 * Test get_return_type accepts 'jsonp' as a valid return type.
	 */
	public function test_get_return_type_accepts_jsonp(): void {
		$_REQUEST['return_type'] = 'jsonp';

		$sso = SSO::get_instance();

		$this->assertSame('jsonp', $sso->get_return_type());
	}

	/**
	 * Test get_return_type accepts 'json' as a valid return type.
	 */
	public function test_get_return_type_accepts_json(): void {
		$_REQUEST['return_type'] = 'json';

		$sso = SSO::get_instance();

		$this->assertSame('json', $sso->get_return_type());
	}

	/**
	 * Test get_return_type rejects invalid values and defaults to 'redirect'.
	 */
	public function test_get_return_type_rejects_invalid_and_defaults_to_redirect(): void {
		$_REQUEST['return_type'] = 'xml';

		$sso = SSO::get_instance();

		$this->assertSame('redirect', $sso->get_return_type());
	}

	// ------------------------------------------------------------------
	// add_sso_removable_query_args
	// ------------------------------------------------------------------

	/**
	 * Test add_sso_removable_query_args adds the SSO path to the list.
	 */
	public function test_add_sso_removable_query_args_adds_sso_path(): void {
		$sso  = SSO::get_instance();
		$args = $sso->add_sso_removable_query_args([]);

		$this->assertContains('sso', $args);
	}

	/**
	 * Test add_sso_removable_query_args preserves existing arguments.
	 */
	public function test_add_sso_removable_query_args_preserves_existing(): void {
		$sso  = SSO::get_instance();
		$args = $sso->add_sso_removable_query_args(['existing_arg']);

		$this->assertContains('existing_arg', $args);
		$this->assertContains('sso', $args);
	}

	// ------------------------------------------------------------------
	// target_user_id
	// ------------------------------------------------------------------

	/**
	 * Test set_target_user_id and get_target_user_id round-trip.
	 */
	public function test_set_and_get_target_user_id(): void {
		$sso = SSO::get_instance();

		$this->assertNull($sso->get_target_user_id());

		$sso->set_target_user_id(42);
		$this->assertSame(42, $sso->get_target_user_id());

		// Reset for other tests.
		$sso->set_target_user_id(null);
	}

	// ------------------------------------------------------------------
	// calculate_secret_from_date
	// ------------------------------------------------------------------

	/**
	 * Test calculate_secret_from_date produces consistent hashes.
	 */
	public function test_calculate_secret_produces_consistent_hash(): void {
		$sso = SSO::get_instance();

		$secret_a = $sso->calculate_secret_from_date('2024-06-15 12:30:00');
		$secret_b = $sso->calculate_secret_from_date('2024-06-15 12:30:00');

		$this->assertSame($secret_a, $secret_b);
	}

	/**
	 * Test calculate_secret_from_date differs for different dates.
	 */
	public function test_calculate_secret_differs_for_different_dates(): void {
		$sso = SSO::get_instance();

		$secret_a = $sso->calculate_secret_from_date('2024-01-01 00:00:00');
		$secret_b = $sso->calculate_secret_from_date('2024-12-31 23:59:59');

		$this->assertNotSame($secret_a, $secret_b);
	}

	/**
	 * Test calculate_secret_from_date throws on invalid date input.
	 */
	public function test_calculate_secret_throws_on_invalid_date(): void {
		$sso = SSO::get_instance();

		$this->expectException(\WP_Ultimo\SSO\Exception\SSO_Exception::class);

		$sso->calculate_secret_from_date('garbage');
	}

	// ------------------------------------------------------------------
	// with_sso (static)
	// ------------------------------------------------------------------

	/**
	 * Test with_sso adds the sso=login query parameter.
	 */
	public function test_with_sso_adds_sso_login_param(): void {
		$url    = 'https://example.com/checkout';
		$result = SSO::with_sso($url);

		$this->assertStringContainsString('sso=login', $result);
	}

	/**
	 * Test with_sso preserves existing query parameters.
	 */
	public function test_with_sso_preserves_existing_query_params(): void {
		$url    = 'https://example.com/checkout?plan=pro';
		$result = SSO::with_sso($url);

		$this->assertStringContainsString('plan=pro', $result);
		$this->assertStringContainsString('sso=login', $result);
	}

	/**
	 * Test with_sso returns the original URL when SSO is disabled.
	 */
	public function test_with_sso_returns_original_url_when_disabled(): void {
		remove_all_filters('wu_sso_enabled');
		add_filter('wu_sso_enabled', '__return_false');

		$url    = 'https://example.com/checkout';
		$result = SSO::with_sso($url);

		$this->assertSame($url, $result);
	}

	// ------------------------------------------------------------------
	// get_final_return_url
	// ------------------------------------------------------------------

	/**
	 * Test get_final_return_url includes sso=done and wp-login.php.
	 */
	public function test_get_final_return_url_includes_done_and_wp_login(): void {
		$sso = SSO::get_instance();
		$url = 'https://example.com/sso?redirect_to=https%3A%2F%2Fexample.com%2Fdashboard';

		$final = $sso->get_final_return_url($url);

		$this->assertStringContainsString('sso=done', $final);
		$this->assertStringContainsString('wp-login.php', $final);
		$this->assertStringContainsString('redirect_to=', $final);
	}

	/**
	 * Test get_final_return_url strips the SSO path from the URL.
	 */
	public function test_get_final_return_url_strips_sso_path_from_url_path(): void {
		$sso   = SSO::get_instance();
		$url   = 'https://sub.example.com/sso';
		$final = $sso->get_final_return_url($url);

		// The path portion should not end with /sso/.
		$parsed_path = wp_parse_url($final, PHP_URL_PATH);
		$this->assertStringNotContainsString('/sso/', $parsed_path);
	}

	// ------------------------------------------------------------------
	// get_broker_by_id
	// ------------------------------------------------------------------

	/**
	 * Test get_broker_by_id returns null for an invalid ID.
	 */
	public function test_get_broker_by_id_returns_null_for_invalid_id(): void {
		$sso = SSO::get_instance();

		$this->assertNull($sso->get_broker_by_id('completely-invalid'));
	}

	/**
	 * Test get_broker_by_id returns an array for a valid site.
	 */
	public function test_get_broker_by_id_returns_array_for_valid_site(): void {
		$blog_id = get_current_blog_id();

		$sso    = SSO::get_instance();
		$coded  = $sso->encode($blog_id, $sso->salt());
		$result = $sso->get_broker_by_id($coded);

		$this->assertIsArray($result);
		$this->assertArrayHasKey('secret', $result);
		$this->assertArrayHasKey('domains', $result);
		$this->assertIsArray($result['domains']);
		$this->assertNotEmpty($result['domains']);
	}

	// ------------------------------------------------------------------
	// handle_broker early returns
	// ------------------------------------------------------------------

	/**
	 * Test handle_broker returns early on the main site.
	 */
	public function test_handle_broker_returns_early_on_main_site(): void {
		// On the main site, handle_broker should return without doing anything.
		$this->assertTrue(is_main_site(), 'Test expects to run on main site');

		$sso = SSO::get_instance();

		// Should return without exit — no exception, no redirect.
		$sso->handle_broker('redirect');

		// If we reach here, the early return worked.
		$this->assertTrue(true);
	}

	// ------------------------------------------------------------------
	// handle_broker sets wu_sso_denied cookie on failure
	// ------------------------------------------------------------------

	/**
	 * Verify that the source code sets the wu_sso_denied cookie
	 * when sso_verify is 'invalid', preventing redirect loops.
	 */
	public function test_handle_broker_source_sets_denied_cookie_on_invalid_verify(): void {
		$source = file_get_contents(
			dirname(__DIR__, 3) . '/inc/sso/class-sso.php'
		);

		// The 'invalid' === $verify_code branch must setcookie('wu_sso_denied', ...)
		$pattern = "/'invalid'\s*===\s*\\\$verify_code.*?setcookie\(\s*'wu_sso_denied'/s";
		$this->assertMatchesRegularExpression(
			$pattern,
			$source,
			'handle_broker must set wu_sso_denied cookie when sso_verify is invalid'
		);
	}

	/**
	 * Verify that $_COOKIE['wu_sso_denied'] is also set for the current request,
	 * so that later code (handle_auth_redirect, enqueue_script) sees it immediately.
	 */
	public function test_handle_broker_source_sets_cookie_superglobal_on_invalid_verify(): void {
		$source = file_get_contents(
			dirname(__DIR__, 3) . '/inc/sso/class-sso.php'
		);

		$pattern = "/'invalid'\s*===\s*\\\$verify_code.*?\\\$_COOKIE\s*\[\s*'wu_sso_denied'\s*\]/s";
		$this->assertMatchesRegularExpression(
			$pattern,
			$source,
			'handle_broker must set $_COOKIE[wu_sso_denied] for the current request'
		);
	}

	/**
	 * Verify that the invalid verify branch redirects to return_url
	 * instead of leaving the user on the /sso 404 page.
	 */
	public function test_handle_broker_source_redirects_to_return_url_on_invalid_verify(): void {
		$source = file_get_contents(
			dirname(__DIR__, 3) . '/inc/sso/class-sso.php'
		);

		$pattern = "/'invalid'\s*===\s*\\\$verify_code.*?wp_safe_redirect\s*\(\s*\\\$return_url/s";
		$this->assertMatchesRegularExpression(
			$pattern,
			$source,
			'handle_broker must redirect to return_url when sso_verify is invalid'
		);
	}

	// ------------------------------------------------------------------
	// handle_broker JSONP returns error instead of redirect for unattached broker
	// ------------------------------------------------------------------

	/**
	 * Verify that when the broker is not attached and the response type is JSONP,
	 * handle_broker returns a JSONP error response instead of redirecting.
	 * Redirecting a script tag request breaks the wu.sso() callback and
	 * causes an infinite redirect loop.
	 */
	public function test_handle_broker_source_returns_jsonp_error_for_unattached_broker(): void {
		$source = file_get_contents(
			dirname(__DIR__, 3) . '/inc/sso/class-sso.php'
		);

		// The unattached broker JSONP branch must call wu.sso() with an error, not wp_safe_redirect.
		$pattern = "/isAttached\(\).*?'jsonp'\s*===\s*\\\$response_type.*?wu\.sso\(/s";
		$this->assertMatchesRegularExpression(
			$pattern,
			$source,
			'handle_broker must return JSONP error (not redirect) when broker is unattached and response type is jsonp'
		);
	}

	/**
	 * Verify the unattached-broker JSONP payload requests a top-level
	 * navigation via `verify: must-redirect` rather than the legacy
	 * `code: 0, message: "Broker not attached"` denial.
	 *
	 * The legacy payload tripped sso.js into setting the wu_sso_denied
	 * cookie for 5 minutes on the very first subsite front-end page-load,
	 * which silently disabled auto-SSO before it could complete a single
	 * round-trip. The must-redirect payload makes sso.js navigate the top
	 * frame to <broker>/sso?return_url=..., which re-enters handle_broker
	 * as a non-JSONP request and falls through to the redirect branch.
	 */
	public function test_handle_broker_source_jsonp_unattached_returns_must_redirect(): void {
		$source = file_get_contents(
			dirname(__DIR__, 3) . '/inc/sso/class-sso.php'
		);

		$unattached_section = '';

		if (preg_match('/isAttached\(\).*?wp_safe_redirect/s', $source, $matches)) {
			$unattached_section = $matches[0];
		}

		$this->assertNotEmpty(
			$unattached_section,
			'Could not locate the unattached broker section in handle_broker'
		);

		$this->assertStringContainsString(
			"'verify' => 'must-redirect'",
			$unattached_section,
			'Unattached-broker JSONP response must request a top-level redirect via verify: must-redirect'
		);

		$this->assertStringNotContainsString(
			"'message' => 'Broker not attached'",
			$unattached_section,
			'Unattached-broker JSONP response must NOT use the legacy denial payload that triggers wu_sso_denied on first hit'
		);
	}

	/**
	 * Verify sso.js still recognises the `must-redirect` verify value
	 * and performs a top-level navigation. Without this branch the PHP
	 * fix above would have no effect on the browser side.
	 */
	public function test_sso_js_handles_must_redirect_verify(): void {
		$source = file_get_contents(
			dirname(__DIR__, 3) . '/assets/js/sso.js'
		);

		$this->assertStringContainsString(
			"payload.verify === 'must-redirect'",
			$source,
			'sso.js must keep handling the must-redirect verify value with a top-level navigation'
		);
	}

	/**
	 * Verify sso.js exits embedded browsing contexts before initializing SSO.
	 *
	 * Gutenberg renders previews in about:srcdoc iframes where URL cleanup via
	 * history.replaceState throws a SecurityError.
	 */
	public function test_sso_js_exits_before_initializing_inside_iframes(): void {
		$source = file_get_contents(
			dirname(__DIR__, 3) . '/assets/js/sso.js'
		);

		$guard_position = strpos($source, 'if (window.self !== window.top)');
		$setup_position = strpos($source, 'window.wu = window.wu || {};');

		$this->assertNotFalse($guard_position, 'sso.js must detect embedded browsing contexts');
		$this->assertNotFalse($setup_position, 'sso.js must initialize its namespace');
		$this->assertTrue(
			$guard_position < $setup_position,
			'sso.js must exit iframe contexts before initializing redirects or URL cleanup'
		);
	}

	/**
	 * Verify that the SSO JS does not redirect in incognito mode.
	 * The incognito redirect caused an infinite loop:
	 * redirect -> sso_verify=invalid -> redirect -> repeat.
	 */
	public function test_sso_js_does_not_contain_incognito_redirect(): void {
		$source = file_get_contents(
			dirname(__DIR__, 3) . '/assets/js/sso.js'
		);

		$this->assertStringNotContainsString(
			'is_incognito',
			$source,
			'SSO JS should not contain incognito detection — the incognito redirect path caused infinite loops'
		);
	}

	// ------------------------------------------------------------------
	// handle_requests early return
	// ------------------------------------------------------------------

	/**
	 * Test handle_requests returns early without SSO action params.
	 */
	public function test_handle_requests_returns_early_without_sso_action(): void {
		// With no SSO-related request params, handle_requests should return immediately.
		$sso = SSO::get_instance();

		$sso->handle_requests();

		// If we reach here without exit, the early return worked.
		$this->assertTrue(true);
	}

	/**
	 * Run a callback as a request for a given host, URI and request params.
	 *
	 * Redirects are intercepted and returned as [url, status]; [ '', 0 ] means
	 * the callback returned without redirecting.
	 */
	private function run_as_request(string $host, string $request_uri, array $request, callable $callback): array {
		$sso = SSO::get_instance();

		// phpcs:disable WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification -- Superglobals are saved and restored verbatim.
		$original_host        = $_SERVER['HTTP_HOST'] ?? null;
		$original_request_uri = $_SERVER['REQUEST_URI'] ?? null;
		$original_request     = $_REQUEST;
		$original_get         = $_GET;
		// phpcs:enable
		$determine_priority = has_filter('determine_current_user', [$sso, 'determine_current_user']);

		$_SERVER['HTTP_HOST']   = $host;
		$_SERVER['REQUEST_URI'] = $request_uri;
		$_REQUEST               = $request;
		$_GET                   = $request;

		$redirect_url    = '';
		$redirect_status = 0;
		$redirect_filter = static function ($location, $status) use (&$redirect_url, &$redirect_status) {
			$redirect_url    = $location;
			$redirect_status = (int) $status;
			throw new \RuntimeException('Redirect intercepted.');
		};

		add_filter('wp_redirect', $redirect_filter, 10, 2);
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- The WP test bootstrap sends output before these header-path tests run.
		set_error_handler(
			static function (int $severity, string $message): bool {
				return E_WARNING === $severity && str_contains($message, 'Cannot modify header information');
			}
		);

		try {
			$callback($sso);
		} catch (\RuntimeException $exception) {
			$this->assertSame('Redirect intercepted.', $exception->getMessage());
		} finally {
			restore_error_handler();
			remove_filter('wp_redirect', $redirect_filter, 10);

			if (false !== $determine_priority) {
				add_filter('determine_current_user', [$sso, 'determine_current_user'], $determine_priority);
			}

			$_REQUEST = $original_request;
			$_GET     = $original_get;

			if (null === $original_host) {
				unset($_SERVER['HTTP_HOST']);
			} else {
				$_SERVER['HTTP_HOST'] = $original_host;
			}

			if (null === $original_request_uri) {
				unset($_SERVER['REQUEST_URI']);
			} else {
				$_SERVER['REQUEST_URI'] = $original_request_uri;
			}
		}

		return [$redirect_url, $redirect_status];
	}

	/**
	 * GH#2195: grant and logout requests on a main site served from a mapped
	 * domain must still reach the SSO server handlers. Subsite brokers build
	 * their grant and logout URLs on the main site's primary mapped domain.
	 *
	 * @dataProvider mapped_main_site_server_route_provider
	 */
	public function test_handle_requests_routes_mapped_main_site_server_actions(string $request_uri, string $hook): void {
		global $current_site;

		$this->assertTrue(is_main_site(), 'Test expects to run on the main site');

		$reached = false;
		$probe   = static function () use (&$reached) {
			$reached = true;
			throw new \RuntimeException('Redirect intercepted.');
		};

		add_action($hook, $probe, 1);

		try {
			$this->run_as_request(
				'mapped-' . $current_site->domain,
				$request_uri,
				[],
				static function (SSO $sso) {
					$sso->handle_requests();
				}
			);
		} finally {
			remove_action($hook, $probe, 1);
		}

		$this->assertTrue($reached, "{$request_uri} on a mapped main-site host must reach {$hook}.");
	}

	/**
	 * Provide server routes that brokers send to the main site's mapped domain.
	 */
	public function mapped_main_site_server_route_provider(): array {
		return [
			'grant'  => ['/sso-grant', 'wu_sso_handle_sso_grant'],
			'logout' => ['/sso-logout', 'wu_sso_handle_sso_logout_grant'],
		];
	}

	/**
	 * GH#2195: a denial addressed to the SSO server's own host ends there with
	 * the denial cookie and a clean URL, instead of looping through
	 * /sso <-> ?sso_verify=invalid.
	 *
	 * @dataProvider local_denial_target_provider
	 */
	public function test_redirect_with_sso_denial_ends_round_trip_on_current_host(string $broker_path, string $expected_path): void {
		global $current_site;

		$host = 'mapped-' . $current_site->domain;

		unset($_COOKIE['wu_sso_denied']);

		$allow_host = static function ($hosts) use ($host) {
			$hosts[] = $host;
			return $hosts;
		};

		add_filter('allowed_redirect_hosts', $allow_host);

		try {
			[$redirect_url, $status] = $this->run_as_request(
				$host,
				'/sso',
				[],
				static function (SSO $sso) use ($host, $broker_path) {
					$method = new \ReflectionMethod($sso, 'redirect_with_sso_denial');
					$method->setAccessible(true);
					$method->invoke($sso, 'http://' . $host . $broker_path);
				}
			);
		} finally {
			remove_filter('allowed_redirect_hosts', $allow_host);
		}

		$this->assertSame(302, $status);
		$this->assertSame('1', isset($_COOKIE['wu_sso_denied']) ? sanitize_text_field(wp_unslash($_COOKIE['wu_sso_denied'])) : '');
		$this->assertSame($host, wp_parse_url($redirect_url, PHP_URL_HOST));
		$this->assertSame($expected_path, (string) wp_parse_url($redirect_url, PHP_URL_PATH));
		$this->assertStringNotContainsString('sso_verify', $redirect_url);
		$this->assertStringNotContainsString('return_url', $redirect_url);
	}

	/**
	 * Provide same-host denial targets and the clean path they must end on.
	 */
	public function local_denial_target_provider(): array {
		global $current_site;

		$nested = rawurlencode('http://mapped-' . $current_site->domain . '/pricing/');

		return [
			'page'           => ['/pricing/', '/pricing/'],
			'sso handoff'    => ['/sso?return_url=' . $nested, '/pricing/'],
			'bounced denial' => ['/?sso_verify=invalid', '/'],
		];
	}

	/**
	 * A denial for a broker on another host still uses the sso_verify signal,
	 * so the broker sets its own denial cookie.
	 */
	public function test_redirect_with_sso_denial_bounces_to_other_host_broker(): void {
		global $current_site;

		$allow_host = static function ($hosts) {
			$hosts[] = 'customer-broker.example.net';
			return $hosts;
		};

		add_filter('allowed_redirect_hosts', $allow_host);

		try {
			[$redirect_url, $status] = $this->run_as_request(
				$current_site->domain,
				'/sso-grant',
				[],
				static function (SSO $sso) {
					$method = new \ReflectionMethod($sso, 'redirect_with_sso_denial');
					$method->setAccessible(true);
					$method->invoke($sso, 'https://customer-broker.example.net/sso');
				}
			);
		} finally {
			remove_filter('allowed_redirect_hosts', $allow_host);
		}

		$this->assertSame(303, $status);
		$this->assertSame('customer-broker.example.net', wp_parse_url($redirect_url, PHP_URL_HOST));
		$this->assertStringContainsString('sso_verify=invalid', $redirect_url);
	}

	/**
	 * Create a customer site with an active primary mapped domain.
	 *
	 * @return array{0: int, 1: \WP_Ultimo\Models\Domain}
	 */
	private function create_customer_mapped_site(string $domain_name): array {
		$blog_id = self::factory()->blog->create();
		$domain  = wu_create_domain(
			[
				'blog_id'        => $blog_id,
				'domain'         => $domain_name,
				'active'         => true,
				'primary_domain' => true,
				'secure'         => true,
				'stage'          => \WP_Ultimo\Database\Domains\Domain_Stage::DONE,
			]
		);

		if (is_wp_error($domain) || ! $domain instanceof \WP_Ultimo\Models\Domain) {
			$this->markTestSkipped('Could not create mapped domain fixture.');
		}

		wp_cache_delete('domain:' . $domain_name, 'domain_mappings');
		wp_cache_delete('domain:www.' . $domain_name, 'domain_mappings');

		return [$blog_id, $domain];
	}

	/**
	 * A network admin refused on a customer domain is offered the same
	 * dashboard on the site's network address instead.
	 */
	public function test_network_address_admin_sso_url_for_super_admin_on_customer_domain(): void {
		$domain_name        = 'sso-fallback-customer.example.net';
		[$blog_id, $domain] = $this->create_customer_mapped_site($domain_name);
		$user_id            = self::factory()->user->create();
		$sso                = SSO::get_instance();
		$method             = new \ReflectionMethod($sso, 'get_network_address_admin_sso_url');

		$secondary_name = 'sso-fallback-alias.example.net';
		$secondary      = wu_create_domain(
			[
				'blog_id'        => $blog_id,
				'domain'         => $secondary_name,
				'active'         => true,
				'primary_domain' => false,
				'secure'         => true,
				'stage'          => \WP_Ultimo\Database\Domains\Domain_Stage::DONE,
			]
		);

		if (is_wp_error($secondary)) {
			$this->markTestSkipped('Could not create secondary mapped domain fixture.');
		}

		wp_cache_delete('domain:' . $secondary_name, 'domain_mappings');
		wp_cache_delete('domain:www.' . $secondary_name, 'domain_mappings');

		$method->setAccessible(true);
		grant_super_admin($user_id);

		try {
			$targets   = [
				'primary'   => $method->invoke($sso, 'https://' . $domain_name . '/wp-admin/edit.php?post_type=page', $user_id),
				'secondary' => $method->invoke($sso, 'https://' . $secondary_name . '/wp-admin/edit.php?post_type=page', $user_id),
				'www'       => $method->invoke($sso, 'https://www.' . $domain_name . '/wp-admin/edit.php?post_type=page', $user_id),
			];
			$front_end = $method->invoke($sso, 'https://' . $domain_name . '/about/', $user_id);
		} finally {
			revoke_super_admin($user_id);
			$secondary->delete();
			$domain->delete();
			wp_cache_delete('domain:' . $domain_name, 'domain_mappings');
			wp_cache_delete('domain:' . $secondary_name, 'domain_mappings');
		}

		$site     = get_site($blog_id);
		$expected = untrailingslashit($site->path) . '/wp-admin/edit.php';

		foreach ($targets as $kind => $fallback) {
			$this->assertNotSame('', $fallback, "{$kind} mapped target must get a fallback.");
			$this->assertSame($site->domain, wp_parse_url($fallback, PHP_URL_HOST), "{$kind} fallback must use the network domain.");
			$this->assertSame($expected, wp_parse_url($fallback, PHP_URL_PATH), "{$kind} fallback must keep the dashboard path.");
			$this->assertSame('post_type=page', wp_parse_url($fallback, PHP_URL_QUERY), "{$kind} fallback must keep the query.");
		}

		$this->assertSame('', $front_end, 'Only admin targets get the network-address fallback.');
	}

	/**
	 * With admin access forced onto mapped domains, the network address would
	 * redirect straight back, so no fallback is offered.
	 */
	public function test_network_address_admin_sso_url_respects_force_map(): void {
		$domain_name        = 'sso-fallback-forcemap.example.net';
		[$blog_id, $domain] = $this->create_customer_mapped_site($domain_name);
		$user_id            = self::factory()->user->create();
		$sso                = SSO::get_instance();
		$method             = new \ReflectionMethod($sso, 'get_network_address_admin_sso_url');
		$original           = wu_get_setting('force_admin_redirect', 'both');

		$method->setAccessible(true);
		grant_super_admin($user_id);
		wu_save_setting('force_admin_redirect', 'force_map');

		try {
			$fallback = $method->invoke($sso, 'https://' . $domain_name . '/wp-admin/', $user_id);
		} finally {
			wu_save_setting('force_admin_redirect', $original);
			revoke_super_admin($user_id);
			$domain->delete();
			wp_cache_delete('domain:' . $domain_name, 'domain_mappings');
		}

		$this->assertSame('', $fallback);
	}

	/**
	 * A logged-in network admin sent to the login page for a customer-domain
	 * dashboard must not be redirected straight back (the redirect loop):
	 * the login page stops with an explanation when no fallback exists.
	 */
	public function test_already_logged_in_login_page_stops_refused_admin_loop(): void {
		$domain_name        = 'sso-loop-customer.example.net';
		[$blog_id, $domain] = $this->create_customer_mapped_site($domain_name);
		$user_id            = self::factory()->user->create();
		$original           = wu_get_setting('force_admin_redirect', 'both');
		$died               = '';

		grant_super_admin($user_id);
		wp_set_current_user($user_id);
		wu_save_setting('force_admin_redirect', 'force_map');

		$die_handler = static function () use (&$died) {
			return static function ($message) use (&$died) {
				$died = (string) $message;
				throw new \RuntimeException('Redirect intercepted.');
			};
		};

		add_filter('wp_die_handler', $die_handler);

		try {
			[$redirect_url] = $this->run_as_request(
				wp_parse_url(home_url(), PHP_URL_HOST),
				'/wp-login.php',
				[
					'redirect_to' => 'https://' . $domain_name . '/wp-admin/',
					'reauth'      => '1',
				],
				static function (SSO $sso) {
					$sso->handle_already_logged_in_on_login_page();
				}
			);
		} finally {
			remove_filter('wp_die_handler', $die_handler);
			wu_save_setting('force_admin_redirect', $original);
			wp_set_current_user(0);
			revoke_super_admin($user_id);
			$domain->delete();
			wp_cache_delete('domain:' . $domain_name, 'domain_mappings');
		}

		$this->assertSame('', $redirect_url, 'The login page must not bounce a refused admin back to the customer domain.');
		$this->assertStringContainsString($domain_name, $died);
	}

	/**
	 * A customer-site logout that lands on a main-site page clears the main
	 * SSO session there, since no logout script runs on the main site.
	 */
	public function test_main_site_logout_return_clears_main_session(): void {
		$user_id  = self::factory()->user->create();
		$sso      = SSO::get_instance();
		$generate = new \ReflectionMethod($sso, 'generate_sso_logout_token');

		$generate->setAccessible(true);
		wp_set_current_user($user_id);

		$token = $generate->invoke($sso, $user_id);

		[$redirect_url] = $this->run_as_request(
			wp_parse_url(home_url(), PHP_URL_HOST),
			'/login/?loggedout=true&wu_sso_logout=1&wu_sso_logout_token=' . $token,
			[
				'loggedout'           => 'true',
				'wu_sso_logout'       => '1',
				'wu_sso_logout_token' => $token,
			],
			static function (SSO $sso) {
				$sso->handle_main_site_sso_logout_return();
			}
		);

		$this->assertSame(0, get_current_user_id(), 'The main-site session must be cleared.');
		$this->assertNotSame('', $redirect_url);
		$this->assertStringNotContainsString('wu_sso_logout_token', $redirect_url);
	}

	/**
	 * GH#2202: a main-site logout carries a logout token, so the main site's
	 * other host (network domain vs mapped domain) can clear its own session.
	 */
	public function test_main_site_logout_redirect_carries_logout_token(): void {
		$this->assertTrue(is_main_site(), 'Test expects to run on the main site');

		$user_id  = self::factory()->user->create();
		$sso      = SSO::get_instance();
		$validate = new \ReflectionMethod($sso, 'validate_sso_logout_token');

		$validate->setAccessible(true);

		$redirect = $sso->handle_logout_redirect(home_url('/login/'), '', get_user_by('id', $user_id));
		$query    = [];

		parse_str((string) wp_parse_url($redirect, PHP_URL_QUERY), $query);

		$this->assertSame('/login/', wp_parse_url($redirect, PHP_URL_PATH));
		$this->assertSame('true', $query['loggedout'] ?? '');
		$this->assertSame('1', $query['wu_sso_logout'] ?? '');

		$result = $validate->invoke($sso, (string) ($query['wu_sso_logout_token'] ?? ''));

		$this->assertIsArray($result, 'The logout token must validate.');
		$this->assertSame($user_id, (int) $result['user_id']);

		$fallback = $sso->handle_logout_redirect('', '', get_user_by('id', $user_id));

		$this->assertStringContainsString('wu_sso_logout_token=', $fallback, 'An empty redirect falls back to the login URL with a token.');
	}

	/**
	 * GH#2202: on the host where the user is already logged out, a valid
	 * logout token is left in place for the main site's other host instead of
	 * being stripped, which used to let that host's session sign the user back in.
	 */
	public function test_main_site_logout_return_keeps_token_for_other_host(): void {
		$user_id  = self::factory()->user->create();
		$sso      = SSO::get_instance();
		$generate = new \ReflectionMethod($sso, 'generate_sso_logout_token');
		$validate = new \ReflectionMethod($sso, 'validate_sso_logout_token');

		$generate->setAccessible(true);
		$validate->setAccessible(true);
		wp_set_current_user(0);

		$token = $generate->invoke($sso, $user_id);

		[$redirect_url] = $this->run_as_request(
			wp_parse_url(home_url(), PHP_URL_HOST),
			'/login/?loggedout=true&wu_sso_logout=1&wu_sso_logout_token=' . $token,
			[
				'loggedout'           => 'true',
				'wu_sso_logout'       => '1',
				'wu_sso_logout_token' => $token,
			],
			static function (SSO $sso) {
				$sso->handle_main_site_sso_logout_return();
			}
		);

		$this->assertSame('', $redirect_url, 'The token must not be stripped by a host that cannot use it.');
		$this->assertIsArray($validate->invoke($sso, $token), 'The token must stay valid for the other host.');
	}

	/**
	 * Test handle_requests normalizes sso-grant URLs before dispatching.
	 */
	public function test_handle_requests_source_normalizes_sso_grant_to_server_action(): void {
		$source = file_get_contents(
			dirname(__DIR__, 3) . '/inc/sso/class-sso.php'
		);

		$this->assertStringContainsString(
			"preg_replace('/-grant\\/?$/', '', \$action)",
			$source,
			'handle_requests() must normalize sso-grant requests to the sso server action'
		);
	}

	// ------------------------------------------------------------------
	// Session handler
	// ------------------------------------------------------------------

	/**
	 * Test broker session array access reads stored values and returns null for missing keys.
	 */
	public function test_broker_session_array_access_reads_values_and_missing_keys(): void {
		$session = new Jasny\Broker\Session();

		$session['wu_sso_test_token'] = 'test-token';

		$this->assertSame('test-token', $session['wu_sso_test_token']);
		$this->assertNull($session['wu_sso_missing_token']);

		unset($session['wu_sso_test_token']);
	}

	/**
	 * Test session handler isActive returns false by default.
	 */
	public function test_session_handler_is_active_returns_false(): void {
		$sso     = SSO::get_instance();
		$handler = new SSO_Session_Handler($sso);

		$this->assertFalse($handler->isActive());
	}

	/**
	 * Test session handler getId reads the broker request parameter.
	 */
	public function test_session_handler_get_id_reads_broker_param(): void {
		$_REQUEST['broker'] = 'test-broker-id';

		$sso     = SSO::get_instance();
		$handler = new SSO_Session_Handler($sso);

		$this->assertSame('test-broker-id', $handler->getId());
	}

	/**
	 * Test session handler start throws when user is not logged in.
	 */
	public function test_session_handler_start_throws_when_not_logged_in(): void {
		wp_set_current_user(0);

		$this->expectException(\WP_Ultimo\SSO\Exception\SSO_Session_Exception::class);
		$this->expectExceptionCode(401);

		$sso     = SSO::get_instance();
		$handler = new SSO_Session_Handler($sso);

		$handler->start();
	}

	/**
	 * Test session handler resume sets target user ID from transient.
	 */
	public function test_session_handler_resume_sets_target_user_id_from_transient(): void {
		$user_id = self::factory()->user->create();
		$site_id = get_current_blog_id();

		$sso    = SSO::get_instance();
		$salt   = $sso->salt();
		$broker = $sso->encode($site_id, $salt);

		set_site_transient("sso-{$broker}-{$site_id}", $user_id, 180);

		$handler = new SSO_Session_Handler($sso);
		$handler->resume($broker);

		$this->assertSame($user_id, $sso->get_target_user_id());

		// Clean up.
		$sso->set_target_user_id(null);
		delete_site_transient("sso-{$broker}-{$site_id}");
	}

	/**
	 * Test session handler resume does not set user when transient is missing.
	 */
	public function test_session_handler_resume_does_not_set_user_when_transient_missing(): void {
		$sso  = SSO::get_instance();
		$salt = $sso->salt();

		// Reset target.
		$sso->set_target_user_id(null);

		$broker = $sso->encode(9999, $salt);

		$handler = new SSO_Session_Handler($sso);
		$handler->resume($broker);

		$this->assertNull($sso->get_target_user_id());
	}

	// ------------------------------------------------------------------
	// SSO Broker
	// ------------------------------------------------------------------

	/**
	 * Test broker getAttachUrl includes required parameters.
	 */
	public function test_broker_get_attach_url_includes_required_params(): void {
		$sso = SSO::get_instance();

		$blog_id   = get_current_blog_id();
		$blog      = get_blog_details($blog_id);
		$date      = $blog ? $blog->registered : '2024-01-01 00:00:00';
		$secret    = $sso->calculate_secret_from_date($date);
		$url       = trailingslashit(network_home_url()) . $sso->get_url_path('grant');
		$broker_id = $sso->encode($blog_id, $sso->salt());
		$broker    = new SSO_Broker($url, $broker_id, $secret);
		$broker    = $broker->withTokenIn(new \ArrayObject());

		$attach_url = $broker->getAttachUrl(['return_url' => 'https://example.com/page']);

		$parts = wp_parse_url($attach_url);
		parse_str($parts['query'] ?? '', $query);

		$this->assertArrayHasKey('broker', $query);
		$this->assertArrayHasKey('token', $query);
		$this->assertArrayHasKey('checksum', $query);
		$this->assertSame('https://example.com/page', $query['return_url']);
	}

	/**
	 * Test broker is_must_redirect_call returns false initially.
	 */
	public function test_broker_is_must_redirect_call_returns_false_initially(): void {
		$sso = SSO::get_instance();

		$blog_id   = get_current_blog_id();
		$blog      = get_blog_details($blog_id);
		$date      = $blog ? $blog->registered : '2024-01-01 00:00:00';
		$secret    = $sso->calculate_secret_from_date($date);
		$url       = trailingslashit(network_home_url()) . $sso->get_url_path('grant');
		$broker_id = $sso->encode($blog_id, $sso->salt());
		$broker    = new SSO_Broker($url, $broker_id, $secret);
		$broker    = $broker->withTokenIn(new \ArrayObject());

		$this->assertFalse($broker->is_must_redirect_call());
	}

	// ------------------------------------------------------------------
	// JSONP Content-Type header (the bug fix we are validating)
	// ------------------------------------------------------------------

	/**
	 * Verify that the JSONP branch in handle_server sets the
	 * Content-Type: application/javascript header in the source code.
	 *
	 * Since handle_server calls exit(), we cannot run it directly in
	 * a unit test. Instead we verify the source contains the header
	 * call before the printf to guard against regressions.
	 */
	public function test_handle_server_source_sets_javascript_content_type_for_jsonp(): void {
		$source = file_get_contents(
			dirname(__DIR__, 3) . '/inc/sso/class-sso.php'
		);

		// Find the handle_server JSONP branch.
		$pattern = "/if\s*\(\s*'jsonp'\s*===\s*\\\$response_type\s*\)\s*\{.*?header\(\s*'Content-Type:\s*application\/javascript/s";
		$this->assertMatchesRegularExpression(
			$pattern,
			$source,
			'handle_server JSONP branch must set Content-Type: application/javascript header'
		);
	}

	/**
	 * Regression guard for the /sso-grant 404 introduced when #1309
	 * enabled the `verify: must-redirect` top-level navigation from
	 * the unattached JSONP probe.
	 *
	 * Flow that exposed the bug: anonymous user on a broker subsite ->
	 * sso.js JSONP probe -> handle_broker returns must-redirect ->
	 * browser top-navigates to <broker>/sso?return_url=... ->
	 * handle_broker non-JSONP redirect via getAttachUrl() ->
	 * <main>/sso-grant -> handle_server() with not-logged-in user and
	 * response_type=redirect. Before this guard, that branch fell
	 * through with the comment "Just let WordPress show the login page
	 * - don't exit", but /sso-grant is not wp-login.php, so WordPress
	 * rendered its 404 template and Sidekick subsequently cached it,
	 * leaving the cross-domain SSO entry permanently broken for new
	 * anonymous visitors.
	 *
	 * The correct behaviour for anonymous visitors is: do not force a
	 * redirect to wp-login.php (the broker page may be intentionally
	 * anonymous — free-checkout, landing, marketing). Instead, re-use
	 * the existing denial-signalling pattern in handle_broker() (the
	 * `'invalid' === $verify_code` branch): redirect back to the
	 * broker's /sso URL with sso_verify=invalid appended. handle_broker
	 * recognises the signal, sets wu_sso_denied=1 on the broker domain
	 * for 5 minutes, and redirects to the original return_url. sso.js
	 * (line 22) then sees the cookie and skips the JSONP probe so the
	 * user browses anonymously without further SSO disruption.
	 *
	 * Since handle_server() calls exit, we lock the behaviour in via a
	 * source-pattern match (matching the project convention used by
	 * test_handle_server_source_sets_javascript_content_type_for_jsonp
	 * and its peers in this file).
	 */
	public function test_handle_server_source_signals_denial_when_not_logged_in_non_jsonp(): void {
		$source = file_get_contents(
			dirname(__DIR__, 3) . '/inc/sso/class-sso.php'
		);

		$start = strpos( $source, 'public function handle_server(' );
		$end   = strpos( $source, 'private function handle_main_site_logged_in_user' );

		$this->assertNotFalse( $start, 'handle_server() must be present for inspection' );
		$this->assertNotFalse( $end, 'handle_main_site_logged_in_user() must be present for inspection' );

		$body = substr( $source, $start, $end - $start );

		// The non-JSONP not-logged-in branch must redirect back to the
		// broker's /sso URL with sso_verify=invalid appended, so
		// handle_broker can set wu_sso_denied on the broker domain
		// and bounce the user back to their original page.
		$this->assertMatchesRegularExpression(
			'/\$denial_args\s*=\s*\[.*?[\'"]sso_verify[\'"]\s*=>\s*[\'"]invalid[\'"].*?add_query_arg\s*\(\s*\$denial_args\s*,\s*\$broker_url\s*\)/s',
			$body,
			'handle_server() not-logged-in non-JSONP branch must append sso_verify=invalid to the broker URL so handle_broker can set wu_sso_denied and bounce the user back to the original page anonymously (instead of forcing wp-login.php).'
		);

		$this->assertMatchesRegularExpression(
			'/wp_safe_redirect\s*\(\s*\$denial_url\s*,\s*303\s*,\s*[\'"]WP-Ultimo-SSO[\'"]\s*\)\s*;\s*exit\s*;/s',
			$body,
			'handle_server() not-logged-in non-JSONP branch must call wp_safe_redirect( $denial_url, 303, \'WP-Ultimo-SSO\' ); exit; after building the denial URL.'
		);

		// Must NOT force wp-login.php on anonymous broker visitors — broker
		// pages may legitimately be anonymous (free-checkout, landing).
		// Scope the check to the ordinary denial branch (from $denial_args
		// onwards). The earlier empty-return_url branch is deliberately
		// excluded: it redirects bounced ?sso_verify= requests that carry no
		// return_url to the login form instead of returning a blank page.
		$denial_start = strpos( $body, '$denial_args' );

		$this->assertNotFalse( $denial_start, 'handle_server() must build $denial_args for the ordinary denial branch' );

		$denial_branch = substr( $body, $denial_start );

		$this->assertDoesNotMatchRegularExpression(
			'/wp_safe_redirect\s*\(\s*wp_login_url\s*\(/s',
			$denial_branch,
			'handle_server() must NOT redirect anonymous visitors to wp_login_url() — that would break free-checkout and other intentionally-anonymous broker pages. Use the sso_verify=invalid denial signal instead.'
		);

		// The stale pre-#1309 comment that misled callers into thinking
		// WP would render wp-login.php must be gone.
		$this->assertStringNotContainsString(
			"Just let WordPress show the login page - don't exit",
			$body,
			'Stale comment must be removed: /sso-grant is not wp-login.php, so falling through has WP render its 404 template (pre-#1309 misconception).'
		);
	}

	/**
	 * Verify that all JSONP branches set the
	 * Content-Type: application/javascript header.
	 *
	 * There are six JSONP response paths:
	 * 1. handle_server JSONP success/error response
	 * 2. handle_broker JSONP denial for crawlers
	 * 3. handle_broker JSONP error for unattached broker
	 * 4. handle_broker JSONP "nothing to see here" for attached broker
	 * 5. handle_main_site_logged_in_user JSONP success response
	 * 6. send_sso_logout_response background logout response
	 */
	public function test_handle_broker_source_sets_javascript_content_type_for_jsonp(): void {
		$source = file_get_contents(
			dirname(__DIR__, 3) . '/inc/sso/class-sso.php'
		);

		// There should be six JSONP blocks with the header.
		$count = preg_match_all(
			"/header\(\s*'Content-Type:\s*application\/javascript;\s*charset=utf-8'\s*\)/",
			$source
		);

		$this->assertSame(
			6,
			$count,
			'All six JSONP response paths must set the Content-Type header'
		);
	}

	// ------------------------------------------------------------------
	// build_server_request
	// ------------------------------------------------------------------

	/**
	 * Test build_server_request returns a PSR-7 instance.
	 */
	public function test_build_server_request_returns_psr7_instance(): void {
		$sso     = SSO::get_instance();
		$request = $sso->build_server_request('GET');

		$this->assertInstanceOf(\Psr\Http\Message\ServerRequestInterface::class, $request);
	}

	// ------------------------------------------------------------------
	// get_server
	// ------------------------------------------------------------------

	/**
	 * Test get_server returns a vendored SSO Server instance.
	 */
	public function test_get_server_returns_server_instance(): void {
		$sso    = SSO::get_instance();
		$server = $sso->get_server();

		$this->assertInstanceOf(\WP_Ultimo\SSO\Jasny\Server\Server::class, $server);
	}

	// ------------------------------------------------------------------
	// add_additional_origins
	// ------------------------------------------------------------------

	/**
	 * Test add_additional_origins includes the main site domain.
	 */
	public function test_add_additional_origins_includes_main_site_domain(): void {
		global $current_site;

		$sso     = SSO::get_instance();
		$origins = $sso->add_additional_origins([]);

		$this->assertContains("http://{$current_site->domain}", $origins);
		$this->assertContains("https://{$current_site->domain}", $origins);
	}

	/**
	 * Test add_additional_origins preserves existing origins.
	 */
	public function test_add_additional_origins_preserves_existing_origins(): void {
		$sso     = SSO::get_instance();
		$origins = $sso->add_additional_origins(['https://existing.com']);

		$this->assertContains('https://existing.com', $origins);
	}

	// ------------------------------------------------------------------
	// Non-members on network subdomain sites.
	// ------------------------------------------------------------------

	/**
	 * Create a customer site on a network subdomain and allow redirects to it.
	 *
	 * @return array{0: int, 1: string} Blog ID and host.
	 */
	private function create_subdomain_site(string $label): array {
		global $current_site;

		$host    = $label . '.' . $current_site->domain;
		$blog_id = self::factory()->blog->create(
			[
				'domain' => $host,
				'path'   => '/',
			]
		);

		add_filter(
			'allowed_redirect_hosts',
			static function ($hosts) use ($host) {
				$hosts[] = $host;
				return $hosts;
			}
		);

		return [$blog_id, $host];
	}

	/**
	 * Run the SSO server for a logged-in user, with a broker on a customer site.
	 *
	 * @return array{0: string, 1: int} Redirect URL and status.
	 */
	private function run_server_for_broker_on(string $host): array {
		global $current_site;

		$return_url = 'https://' . $host . '/sso?return_url=' . rawurlencode('https://' . $host . '/');

		return $this->run_as_request(
			$current_site->domain,
			'/sso-grant?return_url=' . rawurlencode($return_url),
			['return_url' => $return_url],
			static function (SSO $sso) {
				$sso->handle_server('redirect');
			}
		);
	}

	/**
	 * A logged-in user who does not belong to a customer's site is denied like
	 * an anonymous visitor, not signed in to it.
	 *
	 * A signed-in non-member used to get a session on the other customer's
	 * subdomain site. A site gated on membership (a private preview) sent them
	 * straight back to the SSO broker, which signed them in again: too many
	 * redirects. The denial sets the denial cookie on the site, which ends it.
	 */
	public function test_server_denies_logged_in_non_member_on_network_subdomain_site(): void {
		[$own_blog_id]  = $this->create_subdomain_site('own-site');
		[, $other_host] = $this->create_subdomain_site('other-site');

		$user_id = self::factory()->user->create();
		add_user_to_blog($own_blog_id, $user_id, 'administrator');
		wp_set_current_user($user_id);

		[$redirect_url, $status] = $this->run_server_for_broker_on($other_host);

		$this->assertSame(303, $status);
		$this->assertSame($other_host, wp_parse_url($redirect_url, PHP_URL_HOST));
		$this->assertStringContainsString('sso_verify=invalid', $redirect_url);
		$this->assertStringNotContainsString('wu_sso_token=', $redirect_url);
	}

	/**
	 * Members of the site, and network admins, are still signed in to it.
	 */
	public function test_server_signs_members_and_network_admins_in_to_network_subdomain_site(): void {
		[$blog_id, $host] = $this->create_subdomain_site('member-site');

		$member_id = self::factory()->user->create();
		add_user_to_blog($blog_id, $member_id, 'subscriber');

		$admin_id = self::factory()->user->create();
		grant_super_admin($admin_id);

		try {
			foreach ([$member_id, $admin_id] as $user_id) {
				wp_set_current_user($user_id);

				[$redirect_url] = $this->run_server_for_broker_on($host);

				$this->assertStringContainsString('wu_sso_token=', $redirect_url, "User {$user_id} should get a token.");
				$this->assertStringNotContainsString('sso_verify=invalid', $redirect_url);
			}
		} finally {
			revoke_super_admin($admin_id);
		}
	}

	/**
	 * A token minted before the policy applied cannot sign a non-member in
	 * on a network subdomain site either.
	 */
	public function test_token_redemption_rejects_non_member_on_network_subdomain_site(): void {
		[, $host] = $this->create_subdomain_site('redeem-site');

		$user_id = self::factory()->user->create();
		$sso     = SSO::get_instance();

		$generate = new \ReflectionMethod($sso, 'generate_sso_token');
		$generate->setAccessible(true);

		$validate = new \ReflectionMethod($sso, 'validate_sso_token');
		$validate->setAccessible(true);

		$home_url = static function () use ($host) {
			return 'https://' . $host;
		};

		add_filter('home_url', $home_url);

		try {
			$result = $validate->invoke($sso, $generate->invoke($sso, $user_id, 'https://' . $host . '/'));
		} finally {
			remove_filter('home_url', $home_url);
		}

		$this->assertWPError($result);
		$this->assertSame('user_not_allowed', $result->get_error_code());
	}

	/**
	 * The main site is the account hub: every user may be signed in to it.
	 */
	public function test_cookie_less_token_still_allowed_for_any_user_on_main_site_host(): void {
		global $current_site;

		$user_id = self::factory()->user->create();

		$this->assertTrue(SSO::get_instance()->can_use_cookie_less_sso_token($user_id, $current_site->domain));
	}
}
