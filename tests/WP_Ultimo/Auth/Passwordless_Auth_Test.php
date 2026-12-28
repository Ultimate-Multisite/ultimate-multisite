<?php
/**
 * Tests for passwordless authentication services.
 *
 * @package WP_Ultimo
 * @subpackage Auth
 * @since 2.13.2
 */

namespace WP_Ultimo\Auth;

use WP_Ultimo\Database\Email_OTP_Attempts\Email_OTP_Attempts_Table;
use WP_Ultimo\Database\Passkey_Credentials\Passkey_Credentials_Table;
use WP_Ultimo\Database\WebAuthn_Challenges\WebAuthn_Challenges_Table;

defined('ABSPATH') || exit;

/**
 * Passwordless authentication service tests.
 */
class Passwordless_Auth_Test extends \WP_UnitTestCase {

	/**
	 * Installs tables before each test.
	 */
	public function set_up() {

		parent::set_up();

		wu_save_setting('use_passwordless_login', 1);

		$this->install_auth_tables();
		$this->truncate_auth_tables();
	}

	/**
	 * Cleans up filters and rows after each test.
	 */
	public function tear_down() {

		remove_all_filters('wu_passwordless_otp_code');
		remove_all_filters('wu_passwordless_should_send_otp');
		remove_all_filters('check_password');

		$this->truncate_auth_tables();
		wu_save_setting('use_passwordless_login', 0);

		parent::tear_down();
	}

	/**
	 * Tests OTPs are stored hashed and consumed once.
	 */
	public function test_otp_codes_are_hashed_and_single_use() {

		$user = self::factory()->user->create_and_get(
			[
				'user_email' => 'passwordless@example.test',
			]
		);

		add_filter(
			'wu_passwordless_otp_code',
			function () {
				return '123456';
			}
		);

		add_filter('wu_passwordless_should_send_otp', '__return_false');

		$service = new Email_OTP_Service();
		$created = $service->create_and_send($user, $user->user_email);

		$this->assertIsArray($created);
		$this->assertNotEmpty($created['token']);

		$row = $service->get_attempt_by_token($created['token']);

		$this->assertNotNull($row);
		$this->assertStringNotContainsString('123456', $row->code_hash);
		$this->assertTrue(wp_check_password('123456', $row->code_hash));

		$verified = $service->verify($created['token'], '123456');

		$this->assertInstanceOf(\WP_User::class, $verified);
		$this->assertSame($user->ID, $verified->ID);

		$second_try = $service->verify($created['token'], '123456');

		$this->assertWPError($second_try);
	}

	/**
	 * Tests an OTP attempt is counted before its code is compared.
	 */
	public function test_otp_attempt_is_counted_before_code_is_compared() {

		[$service, $created] = $this->create_otp_attempt('otp-counted-before-check@example.test');

		$compared = false;

		add_filter(
			'check_password',
			function ($check) use ($service, $created, &$compared) {

				$compared = true;

				$row = $service->get_attempt_by_token($created['token']);

				$this->assertSame(1, (int) $row->attempts);

				return $check;
			}
		);

		$result = $service->verify($created['token'], '000000');

		$this->assertTrue($compared, 'The code comparison must run so the count is checked.');
		$this->assertWPError($result);
		$this->assertSame('invalid_otp', $result->get_error_code());
	}

	/**
	 * Tests a code consumed by a parallel request is reported as no longer
	 * valid, not as too many attempts.
	 */
	public function test_otp_consumed_by_parallel_request_is_reported_as_invalid() {

		global $wpdb;

		[$service, $created] = $this->create_otp_attempt('otp-consumed-in-parallel@example.test');

		$row = $service->get_attempt_by_token($created['token']);

		/*
		 * Consume the row after verify() has read it and before it counts the
		 * attempt. The timestamp is in the past so it differs from the one
		 * verify() would write: a consume() without its unconsumed-row guard
		 * would then update the row and log the user in a second time.
		 */
		$consumed_at          = gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS);
		$consume_before_count = function ($query) use ($wpdb, $service, $row, $consumed_at, &$consume_before_count) {

			if (str_contains($query, 'SET attempts = attempts + 1')) {
				remove_filter('query', $consume_before_count);

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->update(
					$service->get_table_name(),
					['consumed_at' => $consumed_at],
					['id' => (int) $row->id],
					['%s'],
					['%d']
				);
			}

			return $query;
		};

		add_filter('query', $consume_before_count);

		$result = $service->verify($created['token'], '123456');

		remove_filter('query', $consume_before_count);

		$this->assertWPError($result);
		$this->assertSame('invalid_otp', $result->get_error_code());
		$this->assertSame($consumed_at, $service->get_attempt_by_token($created['token'])->consumed_at, 'The first consume must not be overwritten.');
	}

	/**
	 * Tests a concurrent attempt update is not overwritten after comparison.
	 */
	public function test_otp_attempt_does_not_overwrite_concurrent_update() {

		global $wpdb;

		[$service, $created] = $this->create_otp_attempt('otp-concurrent-update@example.test');

		add_filter(
			'check_password',
			function ($check) use ($wpdb, $service, $created) {

				$row = $service->get_attempt_by_token($created['token']);

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->update(
					$service->get_table_name(),
					['attempts' => 4],
					['id' => (int) $row->id],
					['%d'],
					['%d']
				);

				return $check;
			}
		);

		$result = $service->verify($created['token'], '000000');
		$row    = $service->get_attempt_by_token($created['token']);

		$this->assertWPError($result);
		$this->assertSame('invalid_otp', $result->get_error_code());
		$this->assertGreaterThanOrEqual(4, (int) $row->attempts);
	}

	/**
	 * Tests a code cannot be used after all verification attempts are spent.
	 */
	public function test_otp_rejects_correct_code_after_attempt_limit() {

		[$service, $created] = $this->create_otp_attempt('otp-attempt-limit@example.test');

		for ($attempt = 0; $attempt < Email_OTP_Service::MAX_ATTEMPTS; $attempt++) {
			$result = $service->verify($created['token'], '000000');

			$this->assertWPError($result);
			$this->assertSame('invalid_otp', $result->get_error_code());
		}

		$result = $service->verify($created['token'], '123456');
		$row    = $service->get_attempt_by_token($created['token']);

		$this->assertWPError($result);
		$this->assertSame('otp_attempts_exceeded', $result->get_error_code());
		$this->assertSame(Email_OTP_Service::MAX_ATTEMPTS, (int) $row->attempts);
	}

	/**
	 * Tests failed OTP email delivery returns an error and removes the stored attempt.
	 */
	public function test_failed_otp_email_delivery_cleans_up_attempt() {

		global $wpdb;

		$user = self::factory()->user->create_and_get(
			[
				'user_email' => 'otp-delivery-failed@example.test',
			]
		);

		$service = new class() extends Email_OTP_Service {

			/**
			 * Simulates a failed email send.
			 *
			 * @param \WP_User $user User object.
			 * @param string   $code OTP code.
			 * @return bool
			 */
			protected function send_email(\WP_User $user, $code) {

				return false;
			}
		};

		$result = $service->create_and_send($user, $user->user_email);

		$this->assertWPError($result);
		$this->assertSame('otp_email_failed', $result->get_error_code());

		$table = $service->get_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertSame('0', $wpdb->get_var("SELECT COUNT(*) FROM {$table}"));
	}

	/**
	 * Tests WebAuthn challenges are stored hashed and single-use.
	 */
	public function test_webauthn_challenges_are_hashed_and_single_use() {

		$store     = new WebAuthn_Challenge_Store();
		$challenge = $store->create('authentication', 123, 'example.test', 'https://example.test');

		$this->assertNotEmpty($challenge);

		$row = $store->get_valid($challenge, 'authentication');

		$this->assertNotNull($row);
		$this->assertSame(hash('sha256', $challenge), $row->challenge_hash);
		$this->assertStringNotContainsString($challenge, $row->challenge_hash);

		$this->assertTrue($store->mark_used((int) $row->id));

		$this->assertNull($store->get_valid($challenge, 'authentication'));
		$this->assertFalse($store->mark_used((int) $row->id));
	}

	/**
	 * Tests passkey credentials can be stored and usage counters updated.
	 */
	public function test_passkey_credentials_can_be_stored_and_updated() {

		$store = new Passkey_Credential_Store();

		$created = $store->create(
			123,
			'credential-id',
			"-----BEGIN PUBLIC KEY-----\ntest\n-----END PUBLIC KEY-----\n",
			1,
			str_repeat('a', 32),
			['internal']
		);

		$this->assertTrue($created);
		$this->assertTrue($store->user_has_credentials(123));

		$credential = $store->find_by_credential_id('credential-id');

		$this->assertNotNull($credential);
		$this->assertSame('credential-id', $credential->credential_id);
		$this->assertSame('internal', $credential->transports);

		$this->assertTrue($store->update_usage((int) $credential->id, 7));

		$updated = $store->find_by_credential_id('credential-id');

		$this->assertSame(7, (int) $updated->sign_count);
		$this->assertNotEmpty($updated->date_last_used);
	}

	/**
	 * Tests auth tables use the standard versioned table upgrade lifecycle.
	 */
	public function test_auth_tables_use_standard_upgrade_hooks() {

		$manager = Passwordless_Auth_Manager::get_instance();

		$this->assertFalse(method_exists($manager, 'maybe_install_tables'));

		$tables = [
			WP_Ultimo()->tables->passkey_credential_table,
			WP_Ultimo()->tables->webauthn_challenge_table,
			WP_Ultimo()->tables->email_otp_attempt_table,
		];

		foreach ($tables as $table) {
			$this->assertSame(10, has_action('admin_init', [$table, 'maybe_upgrade']));
		}
	}

	/**
	 * Tests passkey authentication fails closed when usage cannot be persisted.
	 */
	public function test_passkey_authentication_fails_when_usage_update_fails() {

		$user = self::factory()->user->create_and_get(
			[
				'user_email' => 'passkey-update-failure@example.test',
			]
		);

		$credential = (object) [
			'id'         => 789,
			'user_id'    => $user->ID,
			'sign_count' => 1,
			'public_key' => 'public-key',
		];

		$challenge = (object) [
			'id'      => 456,
			'user_id' => $user->ID,
			'rp_id'   => 'example.test',
			'origin'  => 'https://example.test',
		];

		$helper = $this->getMockBuilder(WebAuthn_Helper::class)
			->onlyMethods(['parse_client_data', 'is_origin_allowed', 'parse_assertion_authenticator_data', 'verify_assertion_signature'])
			->getMock();

		$helper->method('parse_client_data')->willReturn(
			[
				'challenge' => 'challenge',
				'origin'    => 'https://example.test',
				'_raw'      => 'client-data',
			]
		);

		$helper->method('is_origin_allowed')->willReturn(true);
		$helper->method('parse_assertion_authenticator_data')->willReturn(
			[
				'rp_id_hash' => hash('sha256', 'example.test', true),
				'sign_count' => 2,
			]
		);
		$helper->method('verify_assertion_signature')->willReturn(true);

		$credentials = $this->getMockBuilder(Passkey_Credential_Store::class)
			->onlyMethods(['find_by_credential_id', 'update_usage'])
			->getMock();

		$credentials->method('find_by_credential_id')->willReturn($credential);
		$credentials->expects($this->once())
			->method('update_usage')
			->with((int) $credential->id, 2)
			->willReturn(false);

		$challenges = $this->getMockBuilder(WebAuthn_Challenge_Store::class)
			->onlyMethods(['get_valid', 'mark_used'])
			->getMock();

		$challenges->method('get_valid')->willReturn($challenge);
		$challenges->expects($this->once())
			->method('mark_used')
			->with((int) $challenge->id)
			->willReturn(true);

		$service = new Passkey_Service();

		$this->set_protected_property($service, 'helper', $helper);
		$this->set_protected_property($service, 'credentials', $credentials);
		$this->set_protected_property($service, 'challenges', $challenges);

		$result = $service->verify_authentication(
			[
				'rawId'    => 'credential-id',
				'response' => [
					'authenticatorData' => 'authenticator-data',
					'clientDataJSON'    => 'client-data',
					'signature'         => 'signature',
				],
			]
		);

		$this->assertWPError($result);
		$this->assertSame('credential_update_failed', $result->get_error_code());
	}

	/**
	 * Tests usernameless options bind no user and list no credentials.
	 */
	public function test_discoverable_options_name_no_user_or_credentials() {

		$store = new Passkey_Credential_Store();
		$store->create(321, 'listed-credential', "-----BEGIN PUBLIC KEY-----\ntest\n-----END PUBLIC KEY-----\n", 1, str_repeat('a', 32), ['internal']);

		$options = (new Passkey_Service())->get_discoverable_authentication_options();

		$this->assertSame([], $options['publicKey']['allowCredentials']);
		$this->assertNotEmpty($options['publicKey']['challenge']);

		$row = (new WebAuthn_Challenge_Store())->get_valid($options['publicKey']['challenge'], 'authentication');

		$this->assertNotNull($row);
		$this->assertSame(0, (int) $row->user_id);
	}

	/**
	 * Tests an unbound (discoverable) challenge authenticates the credential owner.
	 */
	public function test_discoverable_challenge_authenticates_the_credential_owner() {

		$user    = self::factory()->user->create_and_get();
		$service = $this->passkey_service_for_assertion($user->ID, 0, true);
		$result  = $service->verify_authentication($this->assertion_payload((string) $user->ID));

		$this->assertInstanceOf(\WP_User::class, $result);
		$this->assertSame($user->ID, $result->ID);
	}

	/**
	 * Tests a challenge bound to a different user is still rejected.
	 */
	public function test_challenge_bound_to_another_user_is_rejected() {

		$user    = self::factory()->user->create_and_get();
		$service = $this->passkey_service_for_assertion($user->ID, $user->ID + 1000, false);
		$result  = $service->verify_authentication($this->assertion_payload(''));

		$this->assertWPError($result);
		$this->assertSame('invalid_challenge', $result->get_error_code());
	}

	/**
	 * Tests a user handle naming a different account is rejected.
	 */
	public function test_user_handle_for_another_account_is_rejected() {

		$user    = self::factory()->user->create_and_get();
		$service = $this->passkey_service_for_assertion($user->ID, 0, false);
		$result  = $service->verify_authentication($this->assertion_payload((string) ($user->ID + 1000)));

		$this->assertWPError($result);
		$this->assertSame('invalid_user_handle', $result->get_error_code());
	}

	/**
	 * Builds a passkey service whose cryptographic checks pass for one credential.
	 *
	 * @param int  $owner_id          Credential owner.
	 * @param int  $challenge_user_id User the challenge is bound to (0 = discoverable).
	 * @param bool $expect_success    Whether the challenge and usage must be persisted.
	 * @return Passkey_Service
	 */
	protected function passkey_service_for_assertion($owner_id, $challenge_user_id, $expect_success) {

		$credential = (object) [
			'id'         => 789,
			'user_id'    => $owner_id,
			'sign_count' => 1,
			'public_key' => 'public-key',
		];

		$challenge = (object) [
			'id'      => 456,
			'user_id' => $challenge_user_id,
			'rp_id'   => 'example.test',
			'origin'  => 'https://example.test',
		];

		$helper = $this->getMockBuilder(WebAuthn_Helper::class)
			->onlyMethods(['parse_client_data', 'is_origin_allowed', 'parse_assertion_authenticator_data', 'verify_assertion_signature'])
			->getMock();

		$helper->method('parse_client_data')->willReturn(
			[
				'challenge' => 'challenge',
				'origin'    => 'https://example.test',
				'_raw'      => 'client-data',
			]
		);
		$helper->method('is_origin_allowed')->willReturn(true);
		$helper->method('parse_assertion_authenticator_data')->willReturn(
			[
				'rp_id_hash' => hash('sha256', 'example.test', true),
				'sign_count' => 2,
			]
		);
		$helper->method('verify_assertion_signature')->willReturn(true);

		$credentials = $this->getMockBuilder(Passkey_Credential_Store::class)
			->onlyMethods(['find_by_credential_id', 'update_usage'])
			->getMock();

		$credentials->method('find_by_credential_id')->willReturn($credential);
		$credentials->expects($expect_success ? $this->once() : $this->never())->method('update_usage')->willReturn(true);

		$challenges = $this->getMockBuilder(WebAuthn_Challenge_Store::class)
			->onlyMethods(['get_valid', 'mark_used'])
			->getMock();

		$challenges->method('get_valid')->willReturn($challenge);
		$challenges->expects($expect_success ? $this->once() : $this->never())->method('mark_used')->willReturn(true);

		$service = new Passkey_Service();

		$this->set_protected_property($service, 'helper', $helper);
		$this->set_protected_property($service, 'credentials', $credentials);
		$this->set_protected_property($service, 'challenges', $challenges);

		return $service;
	}

	/**
	 * Builds an assertion payload, optionally with a user handle.
	 *
	 * @param string $user_id User ID to encode as the user handle ('' = none).
	 * @return array
	 */
	protected function assertion_payload($user_id) {

		$response = [
			'authenticatorData' => 'authenticator-data',
			'clientDataJSON'    => 'client-data',
			'signature'         => 'signature',
		];

		if ('' !== $user_id) {
			$response['userHandle'] = (new WebAuthn_Helper())->base64url_encode($user_id);
		}

		return [
			'rawId'    => 'credential-id',
			'response' => $response,
		];
	}

	/**
	 * Tests starting login always returns the generic OTP challenge first.
	 */
	public function test_ajax_start_does_not_expose_passkey_options_before_otp_verification() {

		$user = self::factory()->user->create_and_get(
			[
				'user_email' => 'passkey-holder@example.test',
				'user_login' => 'passkey_holder',
			]
		);

		$store = new Passkey_Credential_Store();

		$this->assertTrue(
			$store->create(
				$user->ID,
				'credential-id-start',
				"-----BEGIN PUBLIC KEY-----\ntest\n-----END PUBLIC KEY-----\n",
				1,
				str_repeat('b', 32),
				['internal']
			)
		);

		add_filter(
			'wu_passwordless_otp_code',
			function () {
				return '123456';
			}
		);

		add_filter('wu_passwordless_should_send_otp', '__return_false');

		$nonce      = wp_create_nonce('wu_passwordless_auth');
		$identifier = $user->user_email;

		$_POST['nonce']         = $nonce;
		$_POST['identifier']    = $identifier;
		$_REQUEST['nonce']      = $nonce;
		$_REQUEST['identifier'] = $identifier;

		$response = $this->capture_ajax_json([Passwordless_Auth_Manager::get_instance(), 'ajax_start']);

		$this->assertTrue($response['success']);
		$this->assertSame('otp', $response['data']['mode']);
		$this->assertNotEmpty($response['data']['token']);
		$this->assertArrayNotHasKey('options', $response['data']);
		$this->assertArrayNotHasKey('publicKey', $response['data']);

		unset($_POST['nonce'], $_POST['identifier'], $_REQUEST['nonce'], $_REQUEST['identifier']);
	}

	/**
	 * Tests passwordless AJAX endpoints fail closed when the setting is disabled.
	 */
	public function test_ajax_start_fails_when_passwordless_login_is_disabled() {

		wu_save_setting('use_passwordless_login', 0);

		$nonce = wp_create_nonce('wu_passwordless_auth');

		$_POST['nonce']    = $nonce;
		$_REQUEST['nonce'] = $nonce;

		$response = $this->capture_ajax_json([Passwordless_Auth_Manager::get_instance(), 'ajax_start']);

		$this->assertFalse($response['success']);
		$this->assertSame('passwordless_login_disabled', $response['data']['code']);

		unset($_POST['nonce'], $_REQUEST['nonce']);
	}

	/**
	 * Sets a protected property for dependency injection in tests.
	 *
	 * @param object $target   Object to modify.
	 * @param string $property Property name.
	 * @param mixed  $value Property value.
	 */
	protected function set_protected_property($target, $property, $value) {

		$reflection = new \ReflectionProperty($target, $property);
		$reflection->setAccessible(true);
		$reflection->setValue($target, $value);
	}

	/**
	 * Creates an OTP attempt with a known code and no email delivery.
	 *
	 * @param string $email User email address.
	 * @return array
	 */
	protected function create_otp_attempt($email) {

		$user = self::factory()->user->create_and_get(
			[
				'user_email' => $email,
			]
		);

		add_filter(
			'wu_passwordless_otp_code',
			function () {
				return '123456';
			}
		);
		add_filter('wu_passwordless_should_send_otp', '__return_false');

		$service = new Email_OTP_Service();
		$created = $service->create_and_send($user, $user->user_email);

		$this->assertIsArray($created);

		return [$service, $created];
	}

	/**
	 * Installs auth tables.
	 */
	protected function install_auth_tables() {

		$tables = [
			new Passkey_Credentials_Table(),
			new WebAuthn_Challenges_Table(),
			new Email_OTP_Attempts_Table(),
		];

		foreach ($tables as $table) {
			if ( ! $this->table_exists($table->table_name)) {
				$table->install();
			}
		}
	}

	/**
	 * Checks if a test table exists.
	 *
	 * @param string $table_name Table name.
	 * @return bool
	 */
	protected function table_exists($table_name) {

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$found = $wpdb->get_var(
			$wpdb->prepare('SHOW TABLES LIKE %s', sanitize_key($table_name))
		);

		return $found === $table_name;
	}

	/**
	 * Truncates auth tables.
	 */
	protected function truncate_auth_tables() {

		global $wpdb;

		$tables = [
			(new Passkey_Credential_Store())->get_table_name(),
			(new WebAuthn_Challenge_Store())->get_table_name(),
			(new Email_OTP_Service())->get_table_name(),
		];

		foreach ($tables as $table) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query("TRUNCATE TABLE {$table}");
		}
	}

	/**
	 * Captures a JSON AJAX response.
	 *
	 * @param callable $ajax_handler AJAX handler to run.
	 * @return array
	 */
	protected function capture_ajax_json(callable $ajax_handler) {

		$die_handler = function ($message) {
			throw new \WPAjaxDieContinueException(esc_html((string) $message));
		};

		add_filter('wp_doing_ajax', '__return_true');
		add_filter('wp_die_ajax_handler', $die_handler, 1);

		$did_die = false;

		ob_start();

		try {
			$ajax_handler();
		} catch (\WPAjaxDieContinueException $e) {
			$did_die = true;
		}

		$output = ob_get_clean();

		remove_filter('wp_die_ajax_handler', $die_handler, 1);
		remove_filter('wp_doing_ajax', '__return_true');

		$this->assertTrue($did_die, 'Expected wp_send_json() to terminate the AJAX request.');

		return json_decode($output, true);
	}
}
