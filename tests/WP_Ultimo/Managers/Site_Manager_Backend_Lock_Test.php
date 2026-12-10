<?php
/**
 * Tests for the backend lock messages and context (GH#2196).
 *
 * @package WP_Ultimo
 * @subpackage Tests
 */

namespace WP_Ultimo\Tests\Managers;

use WP_Ultimo\Managers\Site_Manager;
use WP_Ultimo\UI\Site_Actions_Element;
use WP_UnitTestCase;

/**
 * Backend lock context, messages and account actions.
 */
class Site_Manager_Backend_Lock_Test extends WP_UnitTestCase {

	/**
	 * Site owner user ID.
	 *
	 * @var int
	 */
	private $owner_id;

	/**
	 * Membership of the site.
	 *
	 * @var \WP_Ultimo\Models\Membership
	 */
	private $membership;

	/**
	 * The customer site.
	 *
	 * @var \WP_Ultimo\Models\Site
	 */
	private $site;

	public function setUp(): void {
		parent::setUp();

		$this->owner_id = self::factory()->user->create([
			'user_email'   => 'owner-2196@example.com',
			'display_name' => 'Owner 2196',
		]);

		$customer = wu_create_customer(
			[
				'user_id'         => $this->owner_id,
				'skip_validation' => true,
			]
		);

		$product = wu_create_product(
			[
				'name'            => 'Plan 2196',
				'slug'            => 'plan-2196-' . wp_rand(),
				'type'            => 'plan',
				'amount'          => 10,
				'skip_validation' => true,
			]
		);

		$this->membership = wu_create_membership(
			[
				'customer_id'     => $customer->get_id(),
				'plan_id'         => $product->get_id(),
				'status'          => 'expired',
				'amount'          => 10,
				'recurring'       => true,
				'skip_validation' => true,
			]
		);

		$blog_id = self::factory()->blog->create();

		add_user_to_blog($blog_id, $this->owner_id, 'administrator');

		$this->site = wu_get_site($blog_id);
		$this->site->set_type('customer_owned');
		$this->site->set_customer_id($customer->get_id());
		$this->site->set_membership_id($this->membership->get_id());
		$this->site->save();
	}

	public function test_site_state_reasons_do_not_mention_the_membership() {

		$manager = Site_Manager::get_instance();

		foreach (['site_inactive', 'demo_not_live'] as $reason) {
			foreach ([true, false] as $is_owner) {
				$message = $manager->get_backend_lock_message($reason, [
					'is_owner'   => $is_owner,
					'site_title' => 'Shop',
				]);

				$this->assertStringNotContainsString('membership', strtolower($message), "$reason owner=" . ($is_owner ? 'yes' : 'no'));
				$this->assertStringContainsString('Shop', $message);
			}
		}
	}

	public function test_owner_contact_is_hidden_from_users_outside_the_site() {

		$outsider = self::factory()->user->create();
		wp_set_current_user($outsider);

		$context = Site_Manager::get_instance()->get_backend_lock_context($this->site, [
			'locked' => true,
			'reason' => 'membership_inactive',
		]);

		$this->assertSame('', $context['owner_email']);
		$this->assertSame('', $context['owner_name']);
	}

	public function test_owner_contact_is_shown_to_users_of_the_site() {

		$editor = self::factory()->user->create();
		add_user_to_blog($this->site->get_id(), $editor, 'editor');
		wp_set_current_user($editor);

		$context = Site_Manager::get_instance()->get_backend_lock_context($this->site, [
			'locked' => true,
			'reason' => 'membership_inactive',
		]);

		$this->assertSame('owner-2196@example.com', $context['owner_email']);
		$this->assertSame('Owner 2196', $context['owner_name']);
	}

	public function test_cancel_membership_stays_while_a_gateway_subscription_exists() {

		$element = Site_Actions_Element::get_instance();

		$element->membership = $this->membership;
		$element->site       = false;

		$this->assertArrayNotHasKey('cancel_membership', $element->get_danger_zone_actions(['redirect_after_delete' => 0]));

		$this->membership->set_gateway('stripe');
		$this->membership->set_gateway_subscription_id('sub_2196');

		$this->assertArrayHasKey('cancel_membership', $element->get_danger_zone_actions(['redirect_after_delete' => 0]));

		$this->membership->set_status('cancelled');

		$this->assertArrayNotHasKey('cancel_membership', $element->get_danger_zone_actions(['redirect_after_delete' => 0]));
	}

	public function test_paused_page_sends_lapsed_owners_to_the_account_page() {

		$context = [
			'reason'          => 'membership_inactive',
			'title'           => 'Your dashboard is paused',
			'is_owner'        => true,
			'site_title'      => 'Shop',
			'renew_url'       => 'https://example.org/direct-renew/',
			'renew_modal_url' => 'https://example.org/?modal=resubscribe',
			'renew_label'     => 'Renew your membership',
			'account_url'     => 'https://example.org/wp-admin/admin.php?page=account',
			'owner_name'      => '',
			'owner_email'     => '',
			'home_url'        => 'https://example.org/',
			'network_name'    => 'Network',
			'logout_url'      => 'https://example.org/logout',
		];

		$html = wu_get_template_contents('site-lock/backend-locked', $context);

		$this->assertStringContainsString('href="https://example.org/wp-admin/admin.php?page=account"', $html);
		$this->assertStringNotContainsString('direct-renew', $html);

		// Upgrades (no modal) keep the direct link.
		$context['renew_modal_url'] = '';

		$html = wu_get_template_contents('site-lock/backend-locked', $context);

		$this->assertStringContainsString('direct-renew', $html);
	}
}
