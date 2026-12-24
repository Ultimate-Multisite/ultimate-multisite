<?php
/**
 * Tests for site-count downgrade limits.
 *
 * @package WP_Ultimo
 * @subpackage Tests
 */

namespace WP_Ultimo\Tests\Limits;

use WP_Ultimo\Limits\Site_Limits;
use WP_Ultimo\Managers\Site_Manager;
use WP_UnitTestCase;

/**
 * Site-count downgrade limit tests.
 */
class Site_Limits_Test extends WP_UnitTestCase {

	/**
	 * Original settings changed by these tests.
	 *
	 * @var array
	 */
	private $original_settings = [];

	public function setUp(): void {
		parent::setUp();

		foreach (['block_sites_on_downgrade', 'enable_multiple_sites'] as $setting) {
			$this->original_settings[ $setting ] = wu_get_setting($setting);
		}
	}

	public function tearDown(): void {

		foreach ($this->original_settings as $setting => $value) {
			wu_save_setting($setting, $value);
		}

		parent::tearDown();
	}

	public function test_hooks_register_for_product_updates_and_membership_checks() {

		$limits = Site_Limits::get_instance();

		$this->assertNotFalse(has_action('wu_async_after_membership_update_products', [$limits, 'handle_downgrade']));
		$this->assertNotFalse(has_action('wu_membership_check', [$limits, 're_evaluate_memberships']));
	}

	public function test_changed_blocking_mode_queues_a_reconciliation() {

		wu_unschedule_action('wu_async_re_evaluate_site_quotas', [], 'membership');

		$limits = Site_Limits::get_instance();

		$limits->maybe_schedule_re_evaluation(['block_sites_on_downgrade' => 'none'], [], []);
		$this->assertFalse(wu_next_scheduled_action('wu_async_re_evaluate_site_quotas'));

		$limits->maybe_schedule_re_evaluation(['block_sites_on_downgrade' => 'block-both'], [], ['block_sites_on_downgrade' => 'none']);
		$this->assertNotFalse(wu_next_scheduled_action('wu_async_re_evaluate_site_quotas'));

		wu_unschedule_action('wu_async_re_evaluate_site_quotas', [], 'membership');
	}

	public function test_primary_site_is_kept_before_older_sites_when_multiple_sites_are_disabled() {

		[$membership, $sites, $user_id] = $this->create_membership_with_sites(2, 3);

		update_user_option($user_id, 'primary_blog', $sites[2]->get_id(), true);
		wu_save_setting('enable_multiple_sites', 0);
		wu_save_setting('block_sites_on_downgrade', 'block-both');

		Site_Limits::get_instance()->handle_downgrade($membership->get_id());

		$this->assertFalse(Site_Limits::get_instance()->is_site_over_quota($sites[2]));
		$this->assertFalse(Site_Limits::get_instance()->is_site_over_quota($sites[0]));
		$this->assertTrue(Site_Limits::get_instance()->is_site_over_quota($sites[1]));

		$manager = Site_Manager::get_instance();

		$this->assertSame('downgrade_over_quota', $manager->evaluate_site_lock($sites[1])['reason']);
		$this->assertSame('downgrade_over_quota', $manager->evaluate_backend_lock($sites[1])['reason']);
	}

	public function test_upgrade_and_keep_sites_setting_clear_existing_flags() {

		[$membership, $sites, $user_id, $product] = $this->create_membership_with_sites(1, 3);

		update_user_option($user_id, 'primary_blog', $sites[0]->get_id(), true);
		wu_save_setting('block_sites_on_downgrade', 'block-both');

		$limits = Site_Limits::get_instance();
		$limits->handle_downgrade($membership->get_id());

		$this->assertTrue($limits->is_site_over_quota($sites[1]));
		$this->assertTrue($limits->is_site_over_quota($sites[2]));

		$product->update_meta('wu_limitations', [
			'sites' => [
				'enabled' => true,
				'limit'   => 3,
			],
		]);

		$limits->handle_downgrade($membership->get_id());

		$this->assertFalse($limits->is_site_over_quota($sites[1]));
		$this->assertFalse($limits->is_site_over_quota($sites[2]));

		$sites[1]->update_meta(Site_Limits::OVER_QUOTA_META, 1);
		wu_save_setting('block_sites_on_downgrade', 'none');
		$limits->handle_downgrade($membership->get_id());

		$this->assertFalse($limits->is_site_over_quota($sites[1]));
	}

	public function test_saving_a_membership_limit_or_plan_blocks_and_unblocks_at_once() {

		[$membership, $sites, $user_id] = $this->create_membership_with_sites(3, 3);

		update_user_option($user_id, 'primary_blog', $sites[0]->get_id(), true);
		wu_save_setting('block_sites_on_downgrade', 'block-both');

		$limits    = Site_Limits::get_instance();
		$set_limit = static function ($limit) use ($membership) {
			$fresh       = wu_get_membership($membership->get_id());
			$fresh->meta = [
				'wu_limitations' => [
					'sites' => [
						'enabled' => true,
						'limit'   => $limit,
					],
				],
			];
			$fresh->save();
		};

		$set_limit(1);
		$this->assertFalse($limits->is_site_over_quota($sites[0]));
		$this->assertTrue($limits->is_site_over_quota($sites[1]));
		$this->assertTrue($limits->is_site_over_quota($sites[2]));

		$set_limit(3);
		$this->assertFalse($limits->is_site_over_quota($sites[1]));
		$this->assertFalse($limits->is_site_over_quota($sites[2]));

		$small = wu_create_product([
			'name'            => 'Small plan ' . wp_rand(),
			'slug'            => 'small-plan-' . wp_rand(),
			'type'            => 'plan',
			'amount'          => 5,
			'skip_validation' => true,
		]);
		$small->update_meta('wu_limitations', [
			'sites' => [
				'enabled' => true,
				'limit'   => 1,
			],
		]);

		$fresh = wu_get_membership($membership->get_id());
		$fresh->clear_limitation_overrides();
		$fresh->set_plan_id($small->get_id());
		$fresh->save();
		$this->assertTrue($limits->is_site_over_quota($sites[1]));

		$fresh = wu_get_membership($membership->get_id());
		$fresh->set_plan_id($membership->get_plan_id());
		$fresh->save();
		$this->assertFalse($limits->is_site_over_quota($sites[1]));
	}

	public function test_zero_limit_means_unlimited_and_blocks_nothing() {

		[$membership, $sites] = $this->create_membership_with_sites(0, 2);

		wu_save_setting('block_sites_on_downgrade', 'block-both');

		$limits = Site_Limits::get_instance();
		$limits->handle_downgrade($membership->get_id());

		$this->assertFalse($limits->is_site_over_quota($sites[0]));
		$this->assertFalse($limits->is_site_over_quota($sites[1]));
	}

	/**
	 * Creates a membership with a site limit and attached customer sites.
	 *
	 * @param int $limit Site limit.
	 * @param int $count Site count.
	 * @return array
	 */
	private function create_membership_with_sites($limit, $count) {

		$user_id  = self::factory()->user->create();
		$customer = wu_create_customer([
			'user_id'         => $user_id,
			'skip_validation' => true,
		]);
		$product  = wu_create_product([
			'name'            => 'Site limit plan ' . wp_rand(),
			'slug'            => 'site-limit-plan-' . wp_rand(),
			'type'            => 'plan',
			'amount'          => 10,
			'skip_validation' => true,
		]);

		$product->update_meta('wu_limitations', [
			'sites' => [
				'enabled' => true,
				'limit'   => $limit,
			],
		]);

		$membership = wu_create_membership([
			'customer_id'     => $customer->get_id(),
			'plan_id'         => $product->get_id(),
			'status'          => 'active',
			'skip_validation' => true,
		]);
		$sites      = [];

		for ($index = 0; $index < $count; $index++) {
			$site = wu_get_site(self::factory()->blog->create());
			$site->set_type('customer_owned');
			$site->set_customer_id($customer->get_id());
			$site->set_membership_id($membership->get_id());
			$site->save();
			$sites[] = $site;
		}

		return [$membership, $sites, $user_id, $product];
	}
}
