<?php
/**
 * Handles site-count limits after membership changes.
 *
 * @package WP_Ultimo
 * @subpackage Limits
 * @since 2.22.0
 */

namespace WP_Ultimo\Limits;

use WP_Ultimo\Models\Site;
use WP_Ultimo\Objects\Limitations;

defined('ABSPATH') || exit;

/**
 * Keeps membership sites in sync with their current plan quota.
 *
 * @since 2.22.0
 */
class Site_Limits {

	use \WP_Ultimo\Traits\Singleton;

	/**
	 * Site meta key flagging a site that is above its membership site quota.
	 *
	 * @since 2.22.0
	 * @var string
	 */
	const OVER_QUOTA_META = 'wu_over_site_quota';

	/**
	 * Registers site-limit reconciliation hooks.
	 *
	 * @since 2.22.0
	 * @return void
	 */
	public function init(): void {

		add_action('wu_membership_post_save', [$this, 'handle_membership_saved'], 20, 2);
		add_action('wu_async_after_membership_update_products', [$this, 'handle_downgrade']);
		add_action('wu_membership_check', [$this, 're_evaluate_memberships'], 30);
		add_action('wu_async_re_evaluate_site_quotas', [$this, 're_evaluate_memberships']);
		add_action('wu_after_save_settings', [$this, 'maybe_schedule_re_evaluation'], 10, 3);
		add_action('wu_product_post_save', [$this, 'schedule_re_evaluation'], 20, 0);
	}

	/**
	 * Blocks and unblocks sites as part of saving the membership.
	 *
	 * Covers a new plan as well as a site limit changed on the membership itself. It does not wait
	 * for a background job, so a customer who upgrades gets the blocked sites back at once.
	 *
	 * @since n.e.x.t
	 *
	 * @param array                        $data       Stored membership data.
	 * @param \WP_Ultimo\Models\Membership $membership The membership.
	 * @return void
	 */
	public function handle_membership_saved($data, $membership): void {

		// Nothing is blocked in this mode; changing the mode reconciles every membership.
		if ('none' === wu_get_setting('block_sites_on_downgrade', 'none')) {
			return;
		}

		$this->handle_downgrade($membership->get_id());
	}

	/**
	 * Flags the sites of a membership that are above its current site quota.
	 *
	 * The customer's primary site is kept first, followed by the oldest sites.
	 * A saved blocking mode remains effective even when creating multiple sites
	 * has subsequently been disabled at the network level.
	 *
	 * @since 2.22.0
	 *
	 * @param int $membership_id Membership to reconcile.
	 * @return void
	 */
	public function handle_downgrade($membership_id): void {

		$membership = wu_get_membership($membership_id);

		if ( ! $membership) {
			return;
		}

		// A queue worker runs many actions in one process: read the plan's current limits.
		foreach ($membership->get_all_products() as $item) {
			if ( ! empty($item['product'])) {
				Limitations::flush_limitations_cache('product', $item['product']->get_id());
			}
		}

		Limitations::flush_limitations_cache('membership', $membership->get_id());

		$sites_limit = $membership->get_limitations()->sites;
		$quota       = $sites_limit->is_enabled() ? (int) $sites_limit->get_limit() : 0;

		// An empty or zero limit means unlimited sites, so nothing is above it.
		$should_block = $quota > 0 && 'none' !== wu_get_setting('block_sites_on_downgrade', 'none');
		// Membership::get_sites() stops at 100 sites.
		$sites      = Site::query(
			[
				'number'     => 0,
				'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					[
						'key'   => 'wu_membership_id',
						'value' => $membership->get_id(),
					],
				],
			]
		);
		$customer   = $membership->get_customer();
		$primary_id = $customer ? (int) $customer->get_primary_site_id() : 0;

		usort(
			$sites,
			static function ($site_a, $site_b) use ($primary_id) {
				$site_a_primary = $primary_id === (int) $site_a->get_id();
				$site_b_primary = $primary_id === (int) $site_b->get_id();

				if ($site_a_primary !== $site_b_primary) {
					return $site_a_primary ? -1 : 1;
				}

				return $site_a->get_id() <=> $site_b->get_id();
			}
		);

		foreach ($sites as $index => $site) {
			$over_quota = $should_block && $index >= $quota;

			if ($over_quota === $this->is_site_over_quota($site)) {
				continue;
			}

			if ($over_quota) {
				$site->update_meta(self::OVER_QUOTA_META, 1);
			} else {
				$site->delete_meta(self::OVER_QUOTA_META);
			}

			/**
			 * Fires after a site is flagged, or unflagged, as above its site quota.
			 *
			 * @since 2.22.0
			 *
			 * @param \WP_Ultimo\Models\Site       $site       The site.
			 * @param bool                          $over_quota Whether the site is now above the quota.
			 * @param \WP_Ultimo\Models\Membership $membership The membership.
			 */
			do_action('wu_site_over_quota_changed', $site, $over_quota, $membership);
		}
	}

	/**
	 * Applies a changed blocking mode without waiting for the hourly check.
	 *
	 * @since 2.22.1
	 *
	 * @param array $settings         Saved settings.
	 * @param array $settings_to_save Settings sent by the form.
	 * @param array $saved_settings   Previous settings.
	 * @return void
	 */
	public function maybe_schedule_re_evaluation($settings, $settings_to_save, $saved_settings): void {

		$key = 'block_sites_on_downgrade';

		if (($settings[ $key ] ?? 'none') !== ($saved_settings[ $key ] ?? 'none')) {
			$this->schedule_re_evaluation();
		}
	}

	/**
	 * Queues a reconciliation of every membership.
	 *
	 * @since 2.22.1
	 * @return void
	 */
	public function schedule_re_evaluation(): void {

		if ( ! wu_next_scheduled_action('wu_async_re_evaluate_site_quotas')) {
			wu_enqueue_async_action('wu_async_re_evaluate_site_quotas', [], 'membership');
		}
	}

	/**
	 * Reconciles every membership during the recurring membership check.
	 *
	 * @since 2.22.0
	 * @return void
	 */
	public function re_evaluate_memberships(): void {

		foreach (wu_get_memberships(['number' => 0]) as $membership) {
			$this->handle_downgrade($membership->get_id());
		}
	}

	/**
	 * Checks whether a site is currently above its membership quota.
	 *
	 * @since 2.22.0
	 *
	 * @param \WP_Ultimo\Models\Site $site Site to inspect.
	 * @return bool
	 */
	public function is_site_over_quota($site) {

		return (bool) $site->get_meta(self::OVER_QUOTA_META, false);
	}
}
