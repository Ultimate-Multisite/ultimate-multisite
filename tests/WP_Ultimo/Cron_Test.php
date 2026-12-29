<?php
/**
 * Tests for Cron class.
 *
 * @package WP_Ultimo\Tests
 */

namespace WP_Ultimo;

use WP_UnitTestCase;

/**
 * Test class for Cron.
 */
class Cron_Test extends WP_UnitTestCase {

	/**
	 * @var Cron
	 */
	private Cron $cron;

	/**
	 * Set up test fixtures.
	 */
	public function set_up(): void {

		parent::set_up();
		$this->cron = Cron::get_instance();
		wu_unschedule_all_actions('wu_monthly', [], 'wu_cron');
		wu_unschedule_all_actions('wu_membership_check', [], 'wu_cron');
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tear_down(): void {

		remove_action('wu_monthly', [$this, 'dummy_cron_callback']);
		wu_unschedule_all_actions('wu_monthly', [], 'wu_cron');
		wu_unschedule_all_actions('wu_membership_check', [], 'wu_cron');

		parent::tear_down();
	}

	/**
	 * Test singleton returns correct instance.
	 */
	public function test_singleton_returns_correct_instance(): void {

		$this->assertInstanceOf(Cron::class, $this->cron);
	}

	/**
	 * Test singleton returns same instance.
	 */
	public function test_singleton_returns_same_instance(): void {

		$this->assertSame(Cron::get_instance(), Cron::get_instance());
	}

	/**
	 * Test init registers hooks.
	 */
	public function test_init_registers_hooks(): void {

		$this->cron->init();

		$this->assertGreaterThan(0, has_action('init', [$this->cron, 'create_schedules']));
		$this->assertGreaterThan(0, has_action('init', [$this->cron, 'schedule_membership_check']));
		$this->assertGreaterThan(0, has_action('wu_membership_check', [$this->cron, 'membership_renewal_check']));
		$this->assertGreaterThan(0, has_action('wu_membership_check', [$this->cron, 'membership_trial_check']));
		$this->assertGreaterThan(0, has_action('wu_membership_check', [$this->cron, 'membership_expired_check']));
	}

	/**
	 * Test membership_renewal_check runs without error.
	 */
	public function test_membership_renewal_check_no_memberships(): void {

		// Should not throw with no memberships.
		$this->cron->membership_renewal_check();

		$this->assertTrue(true); // No exception thrown.
	}

	/**
	 * Test membership_trial_check runs without error.
	 */
	public function test_membership_trial_check_no_memberships(): void {

		$this->cron->membership_trial_check();

		$this->assertTrue(true);
	}

	/**
	 * Test membership_expired_check runs without error.
	 */
	public function test_membership_expired_check_no_memberships(): void {

		$this->cron->membership_expired_check();

		$this->assertTrue(true);
	}

	/**
	 * Test async_create_renewal_payment with invalid membership.
	 */
	public function test_async_create_renewal_payment_invalid(): void {

		// Should return early with no error for nonexistent membership.
		$this->cron->async_create_renewal_payment(999999);

		$this->assertTrue(true);
	}

	/**
	 * Test duplicate renewal jobs create one pending payment.
	 */
	public function test_async_create_renewal_payment_only_once(): void {

		$membership   = $this->create_renewal_membership();
		$events_fired = did_action('wu_event_renewal_payment_created');

		$this->cron->async_create_renewal_payment($membership->get_id());
		$this->cron->async_create_renewal_payment($membership->get_id());

		$this->assertCount(1, wu_get_payments(['membership_id' => $membership->get_id()]));
		$this->assertSame($events_fired + 1, did_action('wu_event_renewal_payment_created'));
	}

	/**
	 * Test a membership can still be renewed after payment creation fails.
	 */
	public function test_async_create_renewal_payment_retries_after_failure(): void {

		global $wpdb;

		$membership   = $this->create_renewal_membership();
		$events_fired = did_action('wu_event_renewal_payment_created');

		$get_lock_name = new \ReflectionMethod($this->cron, 'get_lock_name');
		$get_lock_name->setAccessible(true);
		$lock = $get_lock_name->invoke($this->cron, 'renewal_payment_' . $membership->get_id());

		// An invalid status makes saving the payment return a WP_Error.
		$locked_during_run = null;
		$fail_payment      = function ($payment) use ($wpdb, $lock, &$locked_during_run) {
			$locked_during_run = '0' === (string) $wpdb->get_var($wpdb->prepare('SELECT IS_FREE_LOCK(%s)', $lock));
			$payment->set_status('not-a-status');
		};

		$original_logging_level = wu_get_setting('error_logging_level', 'default');

		wu_save_setting('error_logging_level', 'all');
		wu_log_clear('memberships');

		add_action('wu_membership_new_payment_pre_totals', $fail_payment);
		$this->cron->async_create_renewal_payment($membership->get_id());
		remove_action('wu_membership_new_payment_pre_totals', $fail_payment);

		wu_save_setting('error_logging_level', $original_logging_level);

		$log = implode("\n", (array) \WP_Ultimo\Logger::read_lines('memberships', 20));
		$this->assertSame(1, substr_count($log, 'Failed to create renewal payment for membership #' . $membership->get_id()));
		$this->assertMatchesRegularExpression('/error.*Failed to create renewal payment for membership #' . $membership->get_id() . ': \S+/i', $log);

		$this->assertTrue($locked_during_run);
		$this->assertCount(0, wu_get_payments(['membership_id' => $membership->get_id()]));
		$this->assertSame('active', wu_get_membership($membership->get_id())->get_status());
		$this->assertSame($events_fired, did_action('wu_event_renewal_payment_created'));

		// Check the lock itself: the same connection could take a leaked lock again.
		$this->assertSame('1', (string) $wpdb->get_var($wpdb->prepare('SELECT IS_FREE_LOCK(%s)', $lock)));

		$this->cron->async_create_renewal_payment($membership->get_id());

		$this->assertCount(1, wu_get_payments(['membership_id' => $membership->get_id()]));
		$this->assertSame('on-hold', wu_get_membership($membership->get_id())->get_status());
		$this->assertSame($events_fired + 1, did_action('wu_event_renewal_payment_created'));
	}

	/**
	 * Test different memberships each receive their own renewal payment.
	 */
	public function test_async_create_renewal_payment_for_different_memberships(): void {

		$memberships = [
			$this->create_renewal_membership(),
			$this->create_renewal_membership(),
			$this->create_renewal_membership(),
		];

		foreach ($memberships as $membership) {
			$this->cron->async_create_renewal_payment($membership->get_id());
			$this->assertCount(1, wu_get_payments(['membership_id' => $membership->get_id()]));
		}
	}

	/**
	 * Test async_mark_membership_as_expired with invalid membership.
	 */
	public function test_async_mark_membership_as_expired_invalid(): void {

		$this->cron->async_mark_membership_as_expired(999999);

		$this->assertTrue(true);
	}

	/**
	 * Test create_schedules removes stale no-callback recurring actions.
	 */
	public function test_create_schedules_unschedules_no_callback_recurring_action(): void {

		wu_schedule_recurring_action(time() + HOUR_IN_SECONDS, MONTH_IN_SECONDS, 'wu_monthly', [], 'wu_cron');

		$this->assertNotFalse(wu_next_scheduled_action('wu_monthly', [], 'wu_cron'));

		$this->cron->create_schedules();

		$this->assertFalse(wu_next_scheduled_action('wu_monthly', [], 'wu_cron'));
	}

	/**
	 * Test create_schedules keeps scheduling hooks that have callbacks.
	 */
	public function test_create_schedules_schedules_when_callback_exists(): void {

		add_action('wu_monthly', [$this, 'dummy_cron_callback']);

		$this->cron->create_schedules();

		$this->assertNotFalse(wu_next_scheduled_action('wu_monthly', [], 'wu_cron'));
	}

	/**
	 * Test duplicate general recurring chains are collapsed to one.
	 */
	public function test_create_schedules_removes_duplicate_recurring_actions(): void {

		add_action('wu_monthly', [$this, 'dummy_cron_callback']);
		wu_schedule_recurring_action(time() + DAY_IN_SECONDS, MONTH_IN_SECONDS, 'wu_monthly', [], 'wu_cron');
		$earliest = wu_schedule_recurring_action(time() + HOUR_IN_SECONDS, MONTH_IN_SECONDS, 'wu_monthly', [], 'wu_cron');
		wu_schedule_recurring_action(time() + 2 * DAY_IN_SECONDS, MONTH_IN_SECONDS, 'wu_monthly', [], 'wu_cron');

		$this->cron->create_schedules();
		$this->cron->create_schedules();

		$this->assertEquals([$earliest], array_values($this->get_pending_cron_actions('wu_monthly')));
	}

	/**
	 * Test duplicate membership check chains are collapsed to one.
	 */
	public function test_schedule_membership_check_removes_duplicates(): void {

		wu_schedule_recurring_action(time(), HOUR_IN_SECONDS, 'wu_membership_check', [], 'wu_cron');
		wu_schedule_recurring_action(time(), HOUR_IN_SECONDS, 'wu_membership_check', [], 'wu_cron');

		$this->cron->schedule_membership_check();
		$this->cron->schedule_membership_check();

		$this->assertCount(1, $this->get_pending_cron_actions('wu_membership_check'));
	}

	/**
	 * Dummy callback for recurring cron tests.
	 */
	public function dummy_cron_callback(): void {

		$this->assertTrue(true);
	}

	/**
	 * Create a membership that can receive a renewal payment.
	 *
	 * @return \WP_Ultimo\Models\Membership
	 */
	private function create_renewal_membership() {

		$customer = wu_create_customer(
			[
				'user_id'         => self::factory()->user->create(),
				'skip_validation' => true,
			]
		);

		$product = wu_create_product(
			[
				'name'            => 'Renewal Plan',
				'slug'            => 'renewal-plan-' . wp_rand(),
				'type'            => 'plan',
				'amount'          => 29.99,
				'recurring'       => true,
				'duration'        => 1,
				'duration_unit'   => 'month',
				'skip_validation' => true,
			]
		);

		$this->assertNotWPError($customer);
		$this->assertNotWPError($product);

		$membership = wu_create_membership(
			[
				'customer_id'     => $customer->get_id(),
				'plan_id'         => $product->get_id(),
				'status'          => 'active',
				'amount'          => 29.99,
				'initial_amount'  => 29.99,
				'currency'        => 'USD',
				'recurring'       => true,
				'duration'        => 1,
				'duration_unit'   => 'month',
				'skip_validation' => true,
			]
		);

		$this->assertNotWPError($membership);

		return $membership;
	}

	/**
	 * Get pending actions for a recurring cron hook.
	 *
	 * @param string $hook Hook name.
	 * @return array
	 */
	private function get_pending_cron_actions(string $hook): array {

		return wu_get_scheduled_actions(
			[
				'hook'     => $hook,
				'args'     => [],
				'group'    => 'wu_cron',
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
			],
			'ids'
		);
	}
}
