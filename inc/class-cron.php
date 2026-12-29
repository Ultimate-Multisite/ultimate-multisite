<?php
/**
 * Cron Checks
 *
 * Adds the recurring events we use to
 * check if memberships should be manually
 * renewed, marked as expired, etc.
 *
 * @package WP_Ultimo
 * @subpackage Managers/Membership_Manager
 * @since 2.0.0
 */

namespace WP_Ultimo;

use Psr\Log\LogLevel;
use WP_Ultimo\Database\Memberships\Membership_Status;
use WP_Ultimo\Database\Payments\Payment_Status;

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Adds the recurring events we use to
 * check if memberships should be manually
 * renewed, marked as expired, etc.
 *
 * @since 2.0.0
 */
class Cron implements \WP_Ultimo\Interfaces\Singleton {

	use \WP_Ultimo\Traits\Singleton;

	/**
	 * Instantiate the necessary hooks.
	 *
	 * @since 2.0.0
	 * @return void
	 */
	public function init(): void {
		/*
		 * Creates general schedules for general uses.
		 */
		add_action('init', [$this, 'create_schedules']);

		/*
		 * Deals with renewals for non-auto-renewing
		 * memberships.
		 *
		 * First hook registers the check schedule.
		 * The second hook adds the handler to be called on that schedule.
		 * The third one deals with each membership that needs to be manually renewed.
		 */
		add_action('init', [$this, 'schedule_membership_check']);

		/*
		 * Notify customers whose trial (or non-renewing membership)
		 * reaches the "Days to Expire" window. Runs before the trial
		 * check, which moves ended trials out of the trialing status.
		 */
		add_action('wu_membership_check', [$this, 'membership_expiring_check'], 5);

		add_action('wu_async_membership_expiring', [$this, 'async_membership_expiring'], 10);

		add_action('wu_membership_check', [$this, 'membership_renewal_check'], 10);

		add_action('wu_membership_check', [$this, 'membership_trial_check'], 10);

		add_action('wu_async_create_renewal_payment', [$this, 'async_create_renewal_payment'], 10, 2);

		/*
		 * On that same check, we'll
		 * search for expired memberships
		 * and mark them as such.
		 */
		add_action('wu_membership_check', [$this, 'membership_expired_check'], 20);

		add_action('wu_async_mark_membership_as_expired', [$this, 'async_mark_membership_as_expired'], 10);
	}

	/**
	 * Creates the recurring schedules for Ultimate Multisite.
	 *
	 * By default, we create a hourly, daily, and monthly schedules.
	 *
	 * @since 2.0.0
	 * @return void
	 */
	public function create_schedules(): void {
		/*
		 * Hourly check
		 */
		$next_hour = strtotime(gmdate('Y-m-d H:00:00', strtotime('+1 hour')));
		$this->schedule_recurring_hook_when_needed('wu_hourly', $next_hour, HOUR_IN_SECONDS);

		/*
		 * Daily check
		 */
		$this->schedule_recurring_hook_when_needed('wu_daily', strtotime('tomorrow'), DAY_IN_SECONDS);

		/*
		 * Monthly check
		 */
		$next_month = strtotime(gmdate('Y-m-01 00:00:00', strtotime('+1 month')));
		$this->schedule_recurring_hook_when_needed('wu_monthly', $next_month, MONTH_IN_SECONDS);
	}

	/**
	 * Schedule recurring hooks only when they have callbacks.
	 *
	 * Existing no-callback recurring actions are cleaned up so Action Scheduler
	 * does not keep retrying rows that cannot run any work.
	 *
	 * @since 2.5.2
	 * @param string $hook Action Scheduler hook name.
	 * @param int    $timestamp First run timestamp.
	 * @param int    $interval Interval in seconds.
	 * @return void
	 */
	private function schedule_recurring_hook_when_needed(string $hook, int $timestamp, int $interval): void {

		if (false === $this->has_recurring_hook_callback($hook)) {
			if (false !== wu_next_scheduled_action($hook, [], 'wu_cron')) {
				wu_unschedule_all_actions($hook, [], 'wu_cron');
			}

			return;
		}

		$this->ensure_single_recurring_action($hook, $timestamp, $interval);
	}

	/**
	 * Ensure that a recurring cron hook has exactly one pending action.
	 *
	 * Action Scheduler does not apply uniqueness when a recurring action creates
	 * its next occurrence, so old duplicate chains also need to be collapsed.
	 *
	 * @since n.e.x.t
	 * @param string $hook Action Scheduler hook name.
	 * @param int    $timestamp First run timestamp.
	 * @param int    $interval Interval in seconds.
	 * @return void
	 */
	private function ensure_single_recurring_action(string $hook, int $timestamp, int $interval): void {

		if (false === wu_next_scheduled_action($hook, [], 'wu_cron')) {
			wu_schedule_recurring_action($timestamp, $interval, $hook, [], 'wu_cron', true);
		}

		if (count($this->get_pending_recurring_action_ids($hook)) > 1) {
			$this->cancel_duplicate_recurring_actions($hook);
		}
	}

	/**
	 * Cancel every pending action for a recurring hook except the earliest.
	 *
	 * @since n.e.x.t
	 * @param string $hook Action Scheduler hook name.
	 * @return void
	 */
	private function cancel_duplicate_recurring_actions(string $hook): void {

		global $wpdb;

		$lock = $this->get_lock_name($hook);

		// Another request is already removing the duplicates: do not wait for it.
		if ('1' !== (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock))) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Named locks are connection-scoped and never cached.
			return;
		}

		try {
			// Read again under the lock: another request may have just removed them.
			$duplicates = array_slice($this->get_pending_recurring_action_ids($hook), 1);

			wu_switch_blog_and_run(
				function () use ($duplicates) {
					foreach ($duplicates as $action_id) {
						try {
							\ActionScheduler::store()->cancel_action($action_id);
						} catch (\Exception $exception) {
							// The action no longer exists, so there is nothing to cancel.
							continue;
						}
					}
				}
			);
		} finally {
			$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Named locks are connection-scoped and never cached.
		}
	}

	/**
	 * Get the pending action IDs for a recurring hook, earliest first.
	 *
	 * @since n.e.x.t
	 * @param string $hook Action Scheduler hook name.
	 * @return array
	 */
	private function get_pending_recurring_action_ids(string $hook): array {

		return wu_get_scheduled_actions(
			[
				'hook'     => $hook,
				'args'     => [],
				'group'    => 'wu_cron',
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
				'orderby'  => 'date',
				'order'    => 'ASC',
			],
			'ids'
		);
	}

	/**
	 * Get a MySQL named lock unique to this installation and network.
	 *
	 * Named locks are shared by the whole database server. The hash keeps the
	 * name within MySQL's 64-character limit.
	 *
	 * @since n.e.x.t
	 * @param string $name What the lock protects.
	 * @return string
	 */
	private function get_lock_name(string $name): string {

		global $wpdb;

		return 'wu_cron_' . md5(implode('|', [DB_NAME, $wpdb->base_prefix, get_current_network_id(), $name]));
	}

	/**
	 * Check whether a recurring schedule hook has a registered callback.
	 *
	 * Action Scheduler marks no-callback recurring actions as failed once due.
	 * These general extension hooks should only be scheduled when Ultimate
	 * Multisite or an add-on has registered work for the hook in the current
	 * bootstrap context.
	 *
	 * @since 2.5.2
	 * @param string $hook Action Scheduler hook name.
	 * @return bool
	 */
	private function has_recurring_hook_callback(string $hook): bool {

		return false !== has_action($hook);
	}

	/**
	 * Creates the default membership checking schedule.
	 *
	 * By default, checks every hour.
	 *
	 * @see wu_schedule_membership_check_interval
	 *
	 * @since 2.0.0
	 * @return void
	 */
	public function schedule_membership_check(): void {

		$interval = apply_filters('wu_schedule_membership_check_interval', 1 * HOUR_IN_SECONDS);

		$this->ensure_single_recurring_action('wu_membership_check', time(), $interval);
	}

	/**
	 * Meta key recording the end date a membership was already notified about.
	 *
	 * @since 2.18.0
	 * @var string
	 */
	const EXPIRING_NOTICE_META = 'wu_expiring_notice_sent_for';

	/**
	 * Days before the end of a trial or membership to fire membership_expiring.
	 *
	 * @since 2.18.0
	 * @return int
	 */
	public function get_expiring_days(): int {

		$days = wu_get_setting('expiring_days', 3);

		$days = ('' === $days || null === $days) ? 3 : absint($days);

		/**
		 * Filters how many days before the end of a trial or membership customers are notified.
		 *
		 * @since 2.18.0
		 * @param int $days Days before the end. Zero notifies when it ends.
		 */
		return absint(apply_filters('wu_membership_expiring_days', $days));
	}

	/**
	 * Finds trials and non-renewing memberships entering the expiring window.
	 *
	 * @since 2.18.0
	 * @return void
	 */
	public function membership_expiring_check(): void {

		$days = $this->get_expiring_days();

		$window = [
			'before'    => "+{$days} days",
			'after'     => '-1 day',
			'inclusive' => true,
		];

		$queries = [
			[
				'status__in' => [Membership_Status::TRIALING],
				'date_query' => array_merge(['column' => 'date_trial_end'], $window),
			],
			[
				'auto_renew'              => false,
				'status__in'              => [Membership_Status::ACTIVE, Membership_Status::ON_HOLD],
				'date_expiration__not_in' => [null, '0000-00-00 00:00:00'],
				'date_query'              => array_merge(['column' => 'date_expiration'], $window),
			],
		];

		foreach ($queries as $query) {
			$query_params = apply_filters('wu_membership_expiring_check_query_params', $query, $days);

			foreach (wu_get_memberships($query_params) as $membership) {
				if ($this->get_expiring_date($membership) === $membership->get_meta(self::EXPIRING_NOTICE_META)) {
					continue;
				}

				wu_enqueue_async_action(
					'wu_async_membership_expiring',
					[
						'membership_id' => $membership->get_id(),
					],
					'wu_cron_check'
				);
			}
		}
	}

	/**
	 * Returns the date a membership's trial or term ends.
	 *
	 * @since 2.18.0
	 *
	 * @param \WP_Ultimo\Models\Membership $membership The membership.
	 * @return string MySQL date, or an empty string when it never ends.
	 */
	public function get_expiring_date($membership): string {
		/*
		 * Use the status rather than is_trialing(): is_trialing() is false
		 * for trials ending today, which is exactly when a 0-day notice fires.
		 */
		if (Membership_Status::TRIALING === $membership->get_status()) {
			$date = (string) $membership->get_date_trial_end();
		} elseif ($membership->should_auto_renew() || $membership->is_lifetime()) {
			return '';
		} else {
			$date = (string) $membership->get_date_expiration();
		}

		return ('' === $date || str_starts_with($date, '0000-00-00')) ? '' : $date;
	}

	/**
	 * Builds the expiring_* payload fields for a membership's current trial or term.
	 *
	 * Used both when the event fires and when a delayed email for it is due,
	 * so both paths describe the same term.
	 *
	 * @since 2.18.0
	 *
	 * @param \WP_Ultimo\Models\Membership $membership The membership.
	 * @return array|null The fields, or null when the membership does not end.
	 */
	public function get_expiring_fields($membership): ?array {

		$end_date = $this->get_expiring_date($membership);
		$end      = $end_date ? strtotime($end_date . ' UTC') : false;

		if ( ! $end) {
			return null;
		}

		$is_trial   = Membership_Status::TRIALING === $membership->get_status();
		$will_renew = $is_trial && $membership->should_auto_renew();
		$now        = wu_get_current_time('timestamp', true);

		return [
			'expiring_is_trial'      => $is_trial,
			'expiring_is_membership' => ! $is_trial,
			'expiring_will_renew'    => $will_renew,
			'expiring_needs_action'  => ! $will_renew,
			'expiring_end_date'      => $end_date,
			'expiring_date'          => wp_date(get_option('date_format'), $end),
			'expiring_days_left'     => max(0, (int) ceil(($end - $now) / DAY_IN_SECONDS)),
		];
	}

	/**
	 * Fires membership_expiring once per trial or membership term.
	 *
	 * @since 2.18.0
	 *
	 * @param int $membership_id The membership ID.
	 * @return void
	 */
	public function async_membership_expiring($membership_id): void {

		$membership = wu_get_membership($membership_id);

		if ( ! $membership) {
			return;
		}

		$fields = $this->get_expiring_fields($membership);

		if (null === $fields) {
			return;
		}

		$end = strtotime($fields['expiring_end_date'] . ' UTC');
		$now = wu_get_current_time('timestamp', true);

		if ($end > $now + $this->get_expiring_days() * DAY_IN_SECONDS || $end < $now - DAY_IN_SECONDS) {
			return;
		}

		if ($membership->get_meta(self::EXPIRING_NOTICE_META) === $fields['expiring_end_date']) {
			return;
		}

		$customer = $membership->get_customer();

		if ( ! $customer) {
			return;
		}

		// Record the notice first so a concurrent runner cannot fire it twice.
		$membership->update_meta(self::EXPIRING_NOTICE_META, $fields['expiring_end_date']);

		$payload = array_merge(
			wu_generate_event_payload('membership', $membership),
			wu_generate_event_payload('customer', $customer),
			$fields
		);

		wu_do_event('membership_expiring', $payload);
	}

	/**
	 * Checks if non-auto-renewable memberships need work.
	 *
	 * This creates pending payments, emails the link to pay
	 * and marks the membership as on-hold.
	 *
	 * @since 2.0.0
	 * @return void
	 */
	public function membership_renewal_check(): void {
		/*
		 * Define how many days before we need to
		 * create pending payments.
		 */
		$days_before_expiring = apply_filters('wu_membership_renewal_days_before_expiring', 3);

		$query_params = apply_filters(
			'wu_membership_renewal_check_query_params',
			[
				'auto_renew' => false,
				'status__in' => [
					Membership_Status::ACTIVE,
				],
				'date_query' => [
					'column'    => 'date_expiration',
					'before'    => "+{$days_before_expiring} days",
					'after'     => 'yesterday',
					'inclusive' => true,
				],
			],
			$days_before_expiring
		);

		$memberships = wu_get_memberships($query_params);

		/*
		 * Loop our memberships, triggering
		 * a new async call for each one.
		 */
		foreach ($memberships as $membership) {
			wu_enqueue_async_action(
				'wu_async_create_renewal_payment',
				[
					'membership_id' => $membership->get_id(),
				],
				'wu_cron_check'
			);
		}
	}

	/**
	 * Checks if trialing memberships need work.
	 *
	 * This creates pending payments, emails the link to pay
	 * and marks the membership as on-hold.
	 *
	 * @since 2.0.0
	 * @return void
	 */
	public function membership_trial_check(): void {

		$query_params = apply_filters(
			'wu_membership_trial_check_query_params',
			[
				'auto_renew' => false,
				'status__in' => [
					Membership_Status::TRIALING,
				],
				'date_query' => [
					'column'    => 'date_trial_end',
					'before'    => '-3 hours',
					'inclusive' => true,
				],
			]
		);

		$memberships = wu_get_memberships($query_params);

		/*
		 * Loop our memberships, triggering
		 * a new async call for each one.
		 */
		foreach ($memberships as $membership) {
			wu_enqueue_async_action(
				'wu_async_create_renewal_payment',
				[
					'membership_id' => $membership->get_id(),
					'trial'         => true,
				],
				'wu_cron_check'
			);
		}
	}

	/**
	 * Creates the pending payment for a renewing membership.
	 *
	 * @since 2.0.0
	 *
	 * @param int  $membership_id The membership id.
	 * @param bool $trial If the membership was in a trial state before.
	 * @return void
	 */
	public function async_create_renewal_payment($membership_id, $trial = false) {

		global $wpdb;

		$membership_id = absint($membership_id);
		$lock          = $this->get_lock_name('renewal_payment_' . $membership_id);

		if ( ! $membership_id || '1' !== (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock))) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Named locks are connection-scoped and expire when the connection closes.
			return;
		}

		try {
			$membership = wu_get_membership($membership_id);

			if (empty($membership) || $membership->get_last_pending_payment()) {
				return;
			}

			$new_payment = wu_membership_create_new_payment($membership, false, ! $trial);

			if (is_wp_error($new_payment)) {
				wu_log_add(
					\WP_Ultimo\Managers\Membership_Manager::LOG_FILE_NAME,
					sprintf(
						/* translators: 1: membership ID, 2: error message. */
						__('Failed to create renewal payment for membership #%1$d: %2$s', 'ultimate-multisite'),
						$membership->get_id(),
						$new_payment->get_error_message()
					),
					LogLevel::ERROR
				);

				return;
			}

			/*
			 * Update the membership status.
			 */
			$membership->set_status(Membership_Status::ON_HOLD);
			$membership->save();

			$payment_url = add_query_arg(
				[
					'payment' => $new_payment->get_hash(),
				],
				wu_get_registration_url()
			);

			$payload = array_merge(
				[
					'default_payment_url' => $payment_url,
				],
				wu_generate_event_payload('payment', $new_payment),
				wu_generate_event_payload('membership', $membership),
				wu_generate_event_payload('customer', $membership->get_customer())
			);

			wu_do_event('renewal_payment_created', $payload);
		} finally {
			$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Named locks are connection-scoped and never cached.
		}
	}

	/**
	 * Checks if any memberships need to be marked as expired.
	 *
	 * @since 2.0.0
	 * @return void
	 */
	public function membership_expired_check(): void {
		/*
		 * Define how many grace period
		 * days we allow for our customers.
		 */
		$grace_period_days = apply_filters('wu_membership_grace_period_days', 3);

		$query_params = apply_filters(
			'wu_membership_expired_check_query_params',
			[
				'auto_renew'              => false,
				'status__in'              => [
					Membership_Status::ACTIVE,
					Membership_Status::ON_HOLD,
				],
				'date_expiration__not_in' => [null, '0000-00-00 00:00:00'],
				'date_query'              => [
					'column'    => 'date_expiration',
					'before'    => "-{$grace_period_days} days",
					'inclusive' => true,
				],
			],
			$grace_period_days
		);

		$memberships = wu_get_memberships($query_params);

		/*
		 * Loop our memberships, triggering
		 * a new async call for each one.
		 */
		foreach ($memberships as $membership) {
			wu_enqueue_async_action(
				'wu_async_mark_membership_as_expired',
				[
					'membership_id' => $membership->get_id(),
				],
				'wu_cron_check'
			);
		}
	}

	/**
	 * Marks expired memberships as such.
	 *
	 * @since 2.0.0
	 *
	 * @param int $membership_id The membership ID.
	 * @return void
	 */
	public function async_mark_membership_as_expired($membership_id) {

		$membership = wu_get_membership($membership_id);

		if (empty($membership)) {
			return;
		}

		/*
		 * Update the membership status.
		 */
		$membership->set_status(Membership_Status::EXPIRED);

		/*
		 * Old memberships can be linked to plans
		 * that no longer exist and other such things,
		 * so we need to bypass validation.
		 */
		$membership->set_skip_validation(true);

		$result = $membership->save();

		if ( ! is_wp_error($result) && $result) {
			$customer = $membership->get_customer();

			if ($customer) {
				$payload = array_merge(
					wu_generate_event_payload('membership', $membership),
					wu_generate_event_payload('customer', $customer)
				);

				wu_do_event('membership_expired', $payload);
			}
		}
	}
}
