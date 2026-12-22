<?php
/**
 * Site Manager
 *
 * Handles processes related to sites.
 *
 * @package WP_Ultimo
 * @subpackage Managers/Site_Manager
 * @since 2.0.0
 */

namespace WP_Ultimo\Managers;

use WP_Ultimo\Helpers\Screenshot;
use WP_Ultimo\Database\Sites\Site_Type;
use WP_Ultimo\Database\Memberships\Membership_Status;
use WP_Ultimo\Models\Site;

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Handles processes related to sites.
 *
 * @since 2.0.0
 */
class Site_Manager extends Base_Manager {

	use \WP_Ultimo\Apis\WP_CLI;
	use \WP_Ultimo\Apis\MCP_Abilities;
	use \WP_Ultimo\Apis\Command_Palette;
	use \WP_Ultimo\Traits\Singleton;
	use \WP_Ultimo\Apis\Rest_Api {
		\WP_Ultimo\Apis\Rest_Api::get_collection_params as trait_get_collection_params;
	}

	/**
	 * The manager slug.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	protected $slug = 'site';

	/**
	 * The model class associated to this manager.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	protected $model_class = \WP_Ultimo\Models\Site::class;

	/**
	 * Instantiate the necessary hooks.
	 *
	 * @since 2.0.0
	 * @return void
	 */
	public function init(): void {

		$this->enable_rest_api();

		$this->enable_wp_cli();

		$this->enable_mcp_abilities();

		add_action('wu_mcp_abilities_registered', [$this, 'register_availability_diagnostic_ability'], 10, 3);

		$this->enable_command_palette();

		add_action('after_setup_theme', [$this, 'additional_thumbnail_sizes']);

		add_action('wp_ajax_wu_get_screenshot', [$this, 'get_site_screenshot']);

		add_action('wu_async_take_screenshot', [$this, 'async_get_site_screenshot']);

		add_action('wp', [$this, 'lock_site']);

		add_action('admin_init', [$this, 'lock_backend'], 5);

		/*
		 * WordPress refuses admin pages the user cannot access (such as the
		 * Account page for users who are not the site owner) before admin_init.
		 * Explain the lock there too, instead of a generic permission error.
		 */
		add_action('admin_page_access_denied', [$this, 'lock_backend']);

		add_filter('rest_pre_dispatch', [$this, 'lock_backend_rest'], 10, 3);

		add_action('admin_notices', [$this, 'backend_lock_notice']);

		add_action('wu_async_after_membership_update_products', [$this, 'handle_site_quota_downgrade']);

		add_action('admin_init', [$this, 'add_no_index_warning']);

		add_action('wp_head', [$this, 'prevent_site_template_indexing'], 0);

		add_action('login_enqueue_scripts', [$this, 'custom_login_logo']);

		add_filter('login_headerurl', [$this, 'login_header_url']);

		add_filter('login_headertext', [$this, 'login_header_text']);

		add_action('wu_pending_site_published', [$this, 'handle_site_published'], 10, 2);

		add_action('load-sites.php', [$this, 'add_notices_to_default_site_page']);

		add_action('load-site-new.php', [$this, 'add_notices_to_default_site_page']);

		add_filter('mucd_string_to_replace', [$this, 'search_and_replace_on_duplication'], 10, 3);

		add_action('wu_site_created', [$this, 'search_and_replace_for_new_site'], 10, 2);

		add_action('wu_handle_bulk_action_form_site_delete-pending', [$this, 'handle_delete_pending_sites'], 100, 3);

		add_filter('users_list_table_query_args', [$this, 'hide_super_admin_from_list'], 10, 1);

		add_action('wu_before_handle_order_submission', [$this, 'maybe_validate_add_new_site'], 15);

		add_action('wu_checkout_before_process_checkout', [$this, 'maybe_add_new_site'], 5);

		add_action('pre_get_blogs_of_user', [$this, 'hide_customer_sites_from_super_admin_list'], 999, 3);

		add_action('admin_bar_menu', [$this, 'add_lazy_my_sites_toolbar_controls'], 100);

		add_action('wp_enqueue_scripts', [$this, 'enqueue_my_sites_toolbar_script']);

		add_action('admin_enqueue_scripts', [$this, 'enqueue_my_sites_toolbar_script']);

		add_action('wp_ajax_wu_get_my_sites_toolbar_page', [$this, 'get_my_sites_toolbar_page']);

		add_filter('wpmu_validate_blog_signup', [$this, 'allow_hyphens_in_site_name'], 10, 1);

		add_action('wu_daily', [$this, 'delete_pending_sites']);

		// Demo site cleanup - runs hourly to check for expired demo sites.
		add_action('wu_hourly', [$this, 'check_expired_demo_sites']);

		// Demo site expiring notification - runs hourly to send warning emails.
		add_action('wu_hourly', [$this, 'check_expiring_demo_sites']);

		// Async handler for demo site deletion.
		add_action('wu_async_delete_demo_site', [$this, 'async_delete_demo_site'], 10, 1);

		// Background copy of a clone's offloaded media (wu_duplicate_media_async).
		add_action('wu_async_copy_offloaded_media', [$this, 'async_copy_offloaded_media'], 10, 2);

		// Admin bar notice for keep-until-live demo sites.
		add_action('admin_bar_menu', [$this, 'add_demo_admin_bar_menu'], 999);

		// Handle "go live" action requests from site admins.
		add_action('wp', [$this, 'handle_go_live_action']);
	}

	/**
	 * Register the authenticated site availability diagnostic ability.
	 *
	 * @since 2.15.0
	 * @param string $ability_prefix Ability prefix.
	 * @param string $model_name Model name.
	 * @param object $manager Entity manager.
	 * @return void
	 */
	public function register_availability_diagnostic_ability($ability_prefix, $model_name, $manager): void {

		unset($ability_prefix);

		if ('site' !== $model_name || $manager !== $this || wp_has_ability('multisite-ultimate/site-availability-diagnose')) {
			return;
		}

		wp_register_ability(
			'multisite-ultimate/site-availability-diagnose',
			[
				'label'               => __('Diagnose site availability', 'ultimate-multisite'),
				'description'         => __('Resolve a tenant site and report authenticated, read-only frontend availability diagnostics.', 'ultimate-multisite'),
				'category'            => 'ultimate-multisite',
				'execute_callback'    => [$this, 'mcp_diagnose_site_availability'],
				'permission_callback' => [$this, 'mcp_permission_callback'],
				'input_schema'        => [
					'type'                 => 'object',
					'properties'           => [
						'site_id'        => [
							'type'    => 'integer',
							'minimum' => 1,
						],
						'domain'         => ['type' => 'string'],
						'frontend_smoke' => [
							'type'                 => 'object',
							'properties'           => [
								'dns'            => ['type' => 'string'],
								'transport'      => ['type' => 'string'],
								'effective_url'  => ['type' => 'string'],
								'redirect_chain' => [
									'type'  => 'array',
									'items' => ['type' => 'string'],
								],
								'http_status'    => ['type' => 'integer'],
								'title'          => ['type' => 'string'],
								'body'           => ['type' => 'string'],
							],
							'additionalProperties' => false,
						],
					],
					'additionalProperties' => false,
				],
				'output_schema'       => [
					'type'       => 'object',
					'properties' => [
						'site'                => ['type' => 'object'],
						'targeting'           => ['type' => 'object'],
						'domain_mapping'      => ['type' => ['object', 'null']],
						'limitations'         => ['type' => 'object'],
						'public_availability' => ['type' => 'object'],
						'frontend_available'  => ['type' => 'boolean'],
						'lock_reason'         => ['type' => 'string'],
						'message'             => ['type' => 'string'],
					],
				],
				'meta'                => [
					'mcp'         => [
						'public' => true,
						'type'   => 'tool',
					],
					'annotations' => ['readonly' => true],
				],
			]
		);
	}

	/**
	 * Diagnose why a tenant frontend is or is not available.
	 *
	 * @since 2.15.0
	 * @param array $input_data Ability input data.
	 * @return array|\WP_Error
	 */
	public function mcp_diagnose_site_availability(array $input_data) {

		$site           = false;
		$mapped_domain  = false;
		$requested_host = '';
		$requested_path = '/';

		if ( ! empty($input_data['site_id'])) {
			$site = wu_get_site(absint($input_data['site_id']));
		} elseif ( ! empty($input_data['domain'])) {
			$requested_url  = 'https://' . preg_replace('#^https?://#i', '', sanitize_text_field($input_data['domain']));
			$requested_host = strtolower((string) wp_parse_url($requested_url, PHP_URL_HOST));
			$requested_path = (string) wp_parse_url($requested_url, PHP_URL_PATH) ?: '/';
			$requested_path = '/' . trim($requested_path, '/') . ('/' === $requested_path ? '' : '/');
			$mapped_domain  = wu_get_domain_by_domain($requested_host);
			$site           = $mapped_domain ? wu_get_site($mapped_domain->get_blog_id()) : false;

			if ( ! $site) {
				$blog_id = get_blog_id_from_url($requested_host, $requested_path);
				$site    = $blog_id ? wu_get_site($blog_id) : false;
			}
		} else {
			$site = wu_get_current_site();
		}

		if ( ! $site) {
			return new \WP_Error('wu_site_not_found', __('No site could be resolved from the supplied input.', 'ultimate-multisite'), ['status' => 404]);
		}

		if ( ! $mapped_domain && $requested_host) {
			$mapped_domain = wu_get_domain_by_domain($requested_host);
		}

		$primary_domain = $site->get_primary_mapped_domain();
		$domain         = $mapped_domain ?: $primary_domain;
		$visits         = Visits_Manager::get_instance()->get_visit_lock_status($site, true);
		$site_lock      = $this->evaluate_site_lock($site);
		$lock_reason    = 'none';

		if ($site->is_deleted()) {
			$lock_reason = 'site_deleted';
		} elseif ($site->is_spam()) {
			$lock_reason = 'site_spam';
		} elseif ($site->is_archived()) {
			$lock_reason = 'site_archived';
		} elseif ($mapped_domain && ! $mapped_domain->is_active()) {
			$lock_reason = 'domain_inactive';
		} elseif ($mapped_domain && ! $mapped_domain->is_primary_domain()) {
			$lock_reason = 'domain_not_primary';
		} elseif ($mapped_domain && 'done' !== $mapped_domain->get_stage()) {
			$lock_reason = 'domain_stage_not_done';
		} elseif ($site_lock['locked']) {
			$lock_reason = $site_lock['reason'];
		} elseif ($visits['locked']) {
			$lock_reason = 'visits_exceeded';
		}

		$available = 'none' === $lock_reason;

		return [
			'site'                => [
				'blog_id'       => (int) $site->get_id(),
				'domain'        => $site->get_domain(),
				'path'          => $site->get_path(),
				'public'        => (bool) $site->get_public(),
				'archived'      => (bool) $site->is_archived(),
				'spam'          => (bool) $site->is_spam(),
				'deleted'       => (bool) $site->is_deleted(),
				'mature'        => (bool) $site->is_mature(),
				'type'          => $site->get_type(),
				'customer_id'   => (int) $site->get_customer_id(),
				'membership_id' => (int) $site->get_membership_id(),
				'template_id'   => (int) $site->get_template_id(),
			],
			'domain_mapping'      => $domain ? [
				'domain'         => $domain->get_domain(),
				'active'         => $domain->is_active(),
				'primary_domain' => $domain->is_primary_domain(),
				'secure'         => $domain->is_secure(),
				'stage'          => $domain->get_stage(),
			] : null,
			'targeting'           => [
				'abspath'      => ABSPATH,
				'home_url'     => get_home_url($site->get_id()),
				'site_url'     => get_site_url($site->get_id()),
				'blog_id'      => (int) $site->get_id(),
				'request_host' => $requested_host ?: $site->get_domain(),
			],
			'limitations'         => ['visits' => $visits],
			'public_availability' => $this->fingerprint_frontend_smoke($input_data['frontend_smoke'] ?? []),
			'frontend_available'  => $available,
			'lock_reason'         => $lock_reason,
			'message'             => $available
				? __('The site frontend is available.', 'ultimate-multisite')
				: __('The site frontend is unavailable. Review the reported lock reason.', 'ultimate-multisite'),
		];
	}

	/**
	 * Normalize a caller-supplied frontend smoke result without making outbound requests.
	 *
	 * @since 2.15.0
	 * @param array $smoke Frontend smoke result.
	 * @return array
	 */
	public function fingerprint_frontend_smoke(array $smoke) {

		$redirects   = array_filter((array) ($smoke['redirect_chain'] ?? []), 'is_string');
		$body        = isset($smoke['body']) ? sanitize_textarea_field($smoke['body']) : '';
		$fingerprint = $body ? wp_html_excerpt(preg_replace('/\s+/', ' ', $body), 200, '&hellip;') : '';
		$known_lock  = str_contains($body, 'This site is not available at this time.');

		return [
			'dns'              => sanitize_text_field($smoke['dns'] ?? 'not_checked'),
			'transport'        => sanitize_text_field($smoke['transport'] ?? 'not_checked'),
			'redirect_chain'   => array_map('esc_url_raw', $redirects),
			'effective_url'    => esc_url_raw($smoke['effective_url'] ?? ''),
			'http_status'      => absint($smoke['http_status'] ?? 0),
			'title'            => sanitize_text_field($smoke['title'] ?? ''),
			'body_fingerprint' => $fingerprint,
			'known_lock'       => $known_lock ? 'visits_exceeded' : 'none',
		];
	}

	/**
	 * Evaluate site and membership states that block the public frontend.
	 *
	 * @since 2.15.0
	 * @param \WP_Ultimo\Models\Site $site Site to inspect.
	 * @return array{locked: bool, reason: string, use_block_page: bool}
	 */
	public function evaluate_site_lock($site) {

		if ($site->is_keep_until_live()) {
			return [
				'locked'         => true,
				'reason'         => 'demo_not_live',
				'use_block_page' => false,
			];
		}

		if ( ! $site->is_active()) {
			return [
				'locked'         => true,
				'reason'         => 'site_inactive',
				'use_block_page' => false,
			];
		}

		if (in_array(wu_get_setting('block_sites_on_downgrade', 'none'), ['block-frontend', 'block-both'], true) && $this->is_site_over_quota($site)) {
			return [
				'locked'         => true,
				'reason'         => 'downgrade_over_quota',
				'use_block_page' => false,
			];
		}

		$membership = $site->get_membership();
		$status     = $membership ? $membership->get_status() : false;
		$cancelled  = Membership_Status::CANCELLED === $status;
		$inactive   = $status && ! $membership->is_active() && Membership_Status::TRIALING !== $status;

		if ($cancelled || ($inactive && wu_get_setting('block_frontend', false))) {
			$grace_period = $cancelled ? 0 : (int) wu_get_setting('block_frontend_grace_period', 0);

			if ($this->has_membership_lapsed($membership, $grace_period)) {
				return [
					'locked'         => true,
					'reason'         => 'membership_inactive',
					'use_block_page' => (bool) wu_get_setting('block_frontend', false),
				];
			}
		}

		return [
			'locked'         => false,
			'reason'         => 'none',
			'use_block_page' => false,
		];
	}

	/**
	 * Checks if a membership expiration date, plus a grace period, is in the past.
	 *
	 * @since 2.21.0
	 *
	 * @param \WP_Ultimo\Models\Membership $membership   The membership to inspect.
	 * @param int                          $grace_period Number of days to wait after the expiration date.
	 * @return bool
	 */
	protected function has_membership_lapsed($membership, $grace_period = 0) {

		$expiration_time = wu_date($membership->get_date_expiration())->getTimestamp() + (int) $grace_period * DAY_IN_SECONDS;

		return $expiration_time < wu_date()->getTimestamp();
	}

	/**
	 * Evaluate site and membership states that restrict the site backend.
	 *
	 * The backend covers wp-admin, admin-ajax and the REST API. A backend is
	 * restricted when:
	 *
	 * - the "Block Backend Access" setting is on and the membership expired or
	 *   was cancelled (once its grace period is over), or
	 * - the site is above the plan quota after a downgrade and "Block Sites on
	 *   Downgrade" blocks the backend.
	 *
	 * @since 2.21.0
	 *
	 * @param \WP_Ultimo\Models\Site|false $site Site to inspect.
	 * @return array{locked: bool, reason: string}
	 */
	public function evaluate_backend_lock($site) {

		$result = [
			'locked' => false,
			'reason' => 'none',
		];

		if ( ! $site || ! $site->get_id()) {
			return $result;
		}

		if (in_array(wu_get_setting('block_sites_on_downgrade', 'none'), ['block-backend', 'block-both'], true) && $this->is_site_over_quota($site)) {
			$result = [
				'locked' => true,
				'reason' => 'downgrade_over_quota',
			];
		}

		if ( ! $result['locked'] && wu_get_setting('block_backend', false)) {
			$membership = $site->get_membership();
			$status     = $membership ? $membership->get_status() : false;

			if ($membership && in_array($status, [Membership_Status::EXPIRED, Membership_Status::CANCELLED], true) && ! $membership->is_active()) {
				$grace_period = Membership_Status::CANCELLED === $status ? 0 : (int) wu_get_setting('block_backend_grace_period', 0);

				if ($this->has_membership_lapsed($membership, $grace_period)) {
					$result = [
						'locked' => true,
						'reason' => 'membership_inactive',
					];
				}
			}
		}

		/**
		 * Filters the backend lock evaluation for a site.
		 *
		 * @since 2.21.0
		 *
		 * @param array{locked: bool, reason: string} $result The evaluation result.
		 * @param \WP_Ultimo\Models\Site              $site   The site being inspected.
		 */
		return apply_filters('wu_site_backend_lock', $result, $site);
	}

	/**
	 * Site meta key flagging a site that is above its membership site quota.
	 *
	 * @since 2.21.0
	 * @var string
	 */
	const OVER_QUOTA_META = 'wu_over_site_quota';

	/**
	 * Checks if a site was flagged as being above the membership site quota.
	 *
	 * @since 2.21.0
	 *
	 * @param \WP_Ultimo\Models\Site $site The site to inspect.
	 * @return bool
	 */
	public function is_site_over_quota($site) {

		return (bool) $site->get_meta(self::OVER_QUOTA_META, false);
	}

	/**
	 * Flags the sites of a membership that are above the site quota.
	 *
	 * The oldest sites (lowest site ID) stay within the quota; newer sites above
	 * it are flagged. Sites are un-flagged again once the quota allows them. The
	 * "Block Sites on Downgrade" setting decides what a flag does, so it is read
	 * when the lock is evaluated, not here.
	 *
	 * @since 2.21.0
	 *
	 * @param int $membership_id The membership that was updated.
	 * @return void
	 */
	public function handle_site_quota_downgrade($membership_id): void {

		$membership = wu_get_membership($membership_id);

		if ( ! $membership) {
			return;
		}

		$sites_limit = $membership->get_limitations()->sites;
		$quota       = $sites_limit->is_enabled() && wu_get_setting('enable_multiple_sites', false) ? (int) $sites_limit->get_limit() : 0;

		$sites = $membership->get_sites(false);

		usort($sites, fn($a, $b) => $a->get_id() <=> $b->get_id());

		foreach ($sites as $index => $site) {
			$over_quota = $quota > 0 && $index >= $quota;

			if ($over_quota === $this->is_site_over_quota($site)) {
				continue;
			}

			if ($over_quota) {
				$site->update_meta(self::OVER_QUOTA_META, 1);
			} else {
				$site->delete_meta(self::OVER_QUOTA_META);
			}

			/**
			 * Fires after a site is flagged, or un-flagged, as above the site quota.
			 *
			 * @since 2.21.0
			 *
			 * @param \WP_Ultimo\Models\Site       $site       The site.
			 * @param bool                         $over_quota Whether the site is now above the quota.
			 * @param \WP_Ultimo\Models\Membership $membership The membership.
			 */
			do_action('wu_site_over_quota_changed', $site, $over_quota, $membership);
		}
	}

	/**
	 * Restricts the admin dashboard of sites with a locked backend.
	 *
	 * Customers are sent to their Account page, the only screen left open, and
	 * can renew or change plans from there. Super admins are never restricted.
	 *
	 * @since 2.21.0
	 * @return void
	 */
	public function lock_backend(): void {

		if ( ! $this->should_check_backend_lock()) {
			return;
		}

		$lock = $this->evaluate_backend_lock(wu_get_current_site());

		if ( ! $lock['locked']) {
			return;
		}

		if (wp_doing_ajax()) {
			/**
			 * Filters the admin-ajax actions that stay open on a locked backend.
			 *
			 * @since 2.21.0
			 *
			 * @param string[] $actions Allowed admin-ajax action names.
			 */
			$allowed_actions = apply_filters('wu_backend_lock_allowed_ajax_actions', ['heartbeat', 'wu_form_display', 'wu_form_handler']);

			if (in_array(wu_request('action'), $allowed_actions, true)) {
				return;
			}

			$context = $this->get_backend_lock_context(wu_get_current_site(), $lock);

			wp_send_json_error(new \WP_Error('wu_backend_locked', wp_strip_all_tags($this->get_backend_lock_message($lock['reason'], $context))), 403);
		}

		$context = $this->get_backend_lock_context(wu_get_current_site(), $lock);

		/**
		 * Filters the admin pages (the `page` query arg) that stay open on a locked backend.
		 *
		 * The pages only stay open for the site owner, who renews from them.
		 *
		 * @since 2.21.0
		 *
		 * @param string[] $pages Allowed admin pages.
		 */
		$allowed_pages = apply_filters('wu_backend_lock_allowed_pages', ['account', 'wu-checkout']);

		global $pagenow;

		if ($context['is_owner'] && 'admin.php' === $pagenow && in_array(wu_request('page'), $allowed_pages, true)) {
			return;
		}

		$is_get_request = 'GET' === strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')));

		if ($is_get_request && $context['is_owner']) {
			$redirect_url = $this->get_backend_lock_redirect_url($context);

			if ($redirect_url) {
				wp_safe_redirect($redirect_url);

				exit;
			}
		}

		wp_die(
			wu_get_template_contents('site-lock/backend-locked', $context), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The view escapes its output.
			esc_html($context['title']),
			['response' => 403]
		);
	}

	/**
	 * Collects what the backend lock screens need to explain the lock.
	 *
	 * The site owner (the customer of the site membership) gets renewal links.
	 * Other users of the site are pointed to the site owner instead.
	 *
	 * @since n.e.x.t
	 *
	 * @param \WP_Ultimo\Models\Site              $site The locked site.
	 * @param array{locked: bool, reason: string} $lock The lock evaluation.
	 * @return array
	 */
	public function get_backend_lock_context($site, $lock) {

		$membership = $site ? $site->get_membership() : false;
		$customer   = $membership ? $membership->get_customer() : false;
		$current    = wu_get_current_customer();
		$is_owner   = $customer && $current && $current->get_id() === $customer->get_id();
		$plan       = $membership ? $membership->get_plan() : false;
		$owner_user = $customer ? $customer->get_user() : false;
		$reason     = $lock['reason'] ?? 'none';

		$can_renew = $is_owner && $membership && ('downgrade_over_quota' === $reason || wu_membership_can_be_renewed($membership));

		/*
		 * The resubscribe modal preselects the previous plan before sending the
		 * customer to checkout. It is only usable where wubox is loaded.
		 */
		$renew_modal_url = '';

		if ($can_renew && 'downgrade_over_quota' !== $reason) {
			$renew_modal_url = wu_get_form_url(
				'resubscribe_membership',
				[
					'membership'   => $membership->get_hash(),
					'redirect_url' => rawurlencode(wu_get_current_url()),
				]
			);
		}

		/*
		 * Only users of the site get the owner's contact details. Any signed-in
		 * network user can reach a locked site's admin, and the owner's email
		 * must not be disclosed to them.
		 */
		$show_owner = $owner_user && $site && is_user_member_of_blog(get_current_user_id(), $site->get_id());

		$expiration_date = '';

		if ($membership && $membership->get_date_expiration()) {
			$expiration_date = date_i18n(get_option('date_format'), wu_date($membership->get_date_expiration())->getTimestamp());
		}

		$context = [
			'reason'          => $reason,
			'site'            => $site,
			'membership'      => $membership,
			'is_owner'        => (bool) $is_owner,
			'is_cancelled'    => $membership && Membership_Status::CANCELLED === $membership->get_status(),
			'title'           => $is_owner ? __('Your dashboard is paused', 'ultimate-multisite') : __('This dashboard is paused', 'ultimate-multisite'),
			'site_title'      => $site ? $site->get_title() : '',
			'site_url'        => $site ? $site->get_active_site_url() : '',
			'plan_name'       => $plan ? $plan->get_name() : '',
			'expiration_date' => $expiration_date,
			'renew_url'       => $can_renew ? wu_get_membership_update_url($membership) : '',
			'renew_modal_url' => $renew_modal_url,
			'renew_label'     => 'downgrade_over_quota' === $reason ? __('Upgrade your plan', 'ultimate-multisite') : __('Renew your membership', 'ultimate-multisite'),
			'account_url'     => $is_owner && $site ? add_query_arg('page', 'account', get_admin_url($site->get_id(), 'admin.php')) : '',
			'owner_name'      => $show_owner ? $owner_user->display_name : '',
			'owner_email'     => $show_owner ? $owner_user->user_email : '',
			'home_url'        => network_home_url('/'),
			'network_name'    => get_network() ? get_network()->site_name : '',
			'logout_url'      => wp_logout_url(network_home_url('/')),
		];

		/**
		 * Filters what the backend lock screens show.
		 *
		 * @since n.e.x.t
		 *
		 * @param array                               $context The lock context.
		 * @param \WP_Ultimo\Models\Site              $site    The locked site.
		 * @param array{locked: bool, reason: string} $lock    The lock evaluation.
		 */
		return apply_filters('wu_backend_lock_context', $context, $site, $lock);
	}

	/**
	 * Returns where site owners are sent when they open a locked dashboard.
	 *
	 * @since n.e.x.t
	 *
	 * @param array $context The lock context, see get_backend_lock_context().
	 * @return string
	 */
	protected function get_backend_lock_redirect_url($context) {

		$url = $context['account_url'];

		if ('page' === wu_get_setting('block_backend_redirect', 'account')) {
			$page_url = \WP_Ultimo\Checkout\Checkout_Pages::get_instance()->get_page_url('block_backend');

			if ($page_url && $context['site']) {
				$url = add_query_arg('wu_blocked_site', $context['site']->get_id(), $page_url);
			}
		}

		/**
		 * Filters where site owners are sent when they open a locked dashboard.
		 *
		 * Return an empty string to show the dashboard paused page instead.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $url     The redirect URL.
		 * @param array  $context The lock context.
		 */
		return (string) apply_filters('wu_backend_lock_redirect_url', $url, $context);
	}

	/**
	 * Refuses REST requests from logged-in users of sites with a locked backend.
	 *
	 * Anonymous requests are not affected, they are covered by the frontend
	 * lock. The Ultimate Multisite API (`wu/` namespace) is not affected either.
	 *
	 * @since 2.21.0
	 *
	 * @param mixed            $result  Response to replace the requested one. Null to dispatch normally.
	 * @param \WP_REST_Server  $server  The REST server.
	 * @param \WP_REST_Request $request The request.
	 * @return mixed
	 */
	public function lock_backend_rest($result, $server, $request) {

		if (null !== $result || ! $this->should_check_backend_lock()) {
			return $result;
		}

		/**
		 * Filters the REST route prefixes that stay open on a locked backend.
		 *
		 * @since 2.21.0
		 *
		 * @param string[] $prefixes Allowed route prefixes.
		 */
		$allowed_prefixes = apply_filters('wu_backend_lock_allowed_rest_routes', ['/wu/']);

		foreach ($allowed_prefixes as $prefix) {
			if (0 === strpos($request->get_route(), $prefix)) {
				return $result;
			}
		}

		$lock = $this->evaluate_backend_lock(wu_get_current_site());

		if ( ! $lock['locked']) {
			return $result;
		}

		$context = $this->get_backend_lock_context(wu_get_current_site(), $lock);

		return new \WP_Error('wu_backend_locked', wp_strip_all_tags($this->get_backend_lock_message($lock['reason'], $context)), ['status' => 403]);
	}

	/**
	 * Shows why the backend is restricted on the pages that stay open.
	 *
	 * The notice carries the `wu-admin-notice` class so it stays visible on
	 * Ultimate Multisite pages that hide third-party admin notices, such as
	 * the Account page.
	 *
	 * @since 2.21.0
	 * @return void
	 */
	public function backend_lock_notice(): void {

		if ( ! $this->should_check_backend_lock()) {
			return;
		}

		$lock = $this->evaluate_backend_lock(wu_get_current_site());

		if ( ! $lock['locked']) {
			return;
		}

		$context = $this->get_backend_lock_context(wu_get_current_site(), $lock);

		if ($context['renew_modal_url']) {
			add_wubox();
		}

		wu_get_template('site-lock/backend-notice', $context);
	}

	/**
	 * Checks if the current request can be subject to the backend lock.
	 *
	 * Only logged-in users of customer sites are restricted. The main site, the
	 * network admin and super admins are never restricted.
	 *
	 * @since 2.21.0
	 * @return bool
	 */
	protected function should_check_backend_lock() {

		if (is_main_site() || is_network_admin() || ! is_user_logged_in() || is_super_admin()) {
			return false;
		}

		if ( ! wu_get_setting('block_backend', false) && 'none' === wu_get_setting('block_sites_on_downgrade', 'none')) {
			return false;
		}

		return true;
	}

	/**
	 * Returns the message shown when the backend is restricted.
	 *
	 * Site owners are told why the dashboard is paused and how to unlock it;
	 * other users of the site are asked to contact the site owner. Network
	 * admins can replace the site owner message for lapsed memberships with
	 * the "Backend Block Message" setting.
	 *
	 * @since 2.21.0
	 *
	 * @param string $reason  The lock reason.
	 * @param array  $context The lock context, see get_backend_lock_context().
	 * @return string Message HTML, safe to print.
	 */
	public function get_backend_lock_message($reason, $context = []) {

		$is_owner   = ! empty($context['is_owner']);
		$site_title = '' !== ($context['site_title'] ?? '') ? $context['site_title'] : __('this site', 'ultimate-multisite');
		$site_title = '<strong>' . esc_html($site_title) . '</strong>';

		if ('site_inactive' === $reason) {
			// These reasons describe the site, not the membership, which can be active.
			$message = $is_owner
				// translators: %s: site title.
				? sprintf(__('%s is currently inactive. Please contact support to activate it.', 'ultimate-multisite'), $site_title)
				// translators: %s: site title.
				: sprintf(__('%s is currently inactive. Please contact the site owner.', 'ultimate-multisite'), $site_title);
		} elseif ('demo_not_live' === $reason) {
			$message = $is_owner
				// translators: %s: site title.
				? sprintf(__('%s is not live yet. Use Go Live in its dashboard to open it to visitors.', 'ultimate-multisite'), $site_title)
				// translators: %s: site title.
				: sprintf(__('%s is not live yet. Please check back later.', 'ultimate-multisite'), $site_title);
		} elseif ('downgrade_over_quota' === $reason) {
			$message = $is_owner
				// translators: %s: site title.
				? sprintf(__('%s is above the number of sites included in your current plan, so it is paused. Upgrade your plan to unlock it.', 'ultimate-multisite'), $site_title)
				// translators: %s: site title.
				: sprintf(__('%s is above the number of sites included in its plan, so its dashboard is paused. Please ask the site owner to upgrade the plan.', 'ultimate-multisite'), $site_title);
		} elseif ( ! $is_owner) {
			// translators: %s: site title.
			$message = sprintf(__('The membership for %s is no longer active, so its dashboard is paused. Please contact the site owner to renew it.', 'ultimate-multisite'), $site_title);
		} else {
			$message = $this->get_custom_backend_lock_message($context);

			if ('' === $message) {
				$plan_name       = esc_html($context['plan_name'] ?? '');
				$expiration_date = esc_html($context['expiration_date'] ?? '');

				if ( ! empty($context['is_cancelled'])) {
					// translators: %s: site title.
					$message = sprintf(__('Your membership was cancelled, so %s is paused. Resubscribe to unlock it.', 'ultimate-multisite'), $site_title);
				} elseif ($plan_name && $expiration_date) {
					// translators: %1$s: plan name, %2$s: expiration date, %3$s: site title.
					$message = sprintf(__('Your %1$s membership ended on %2$s, so %3$s is paused. Renew your membership to unlock it.', 'ultimate-multisite'), $plan_name, $expiration_date, $site_title);
				} else {
					// translators: %s: site title.
					$message = sprintf(__('Your membership is no longer active, so %s is paused. Renew your membership to unlock it.', 'ultimate-multisite'), $site_title);
				}
			}
		}

		/**
		 * Filters the message shown when a site backend is restricted.
		 *
		 * The message is printed through wp_kses_post(), and stripped of tags
		 * for AJAX and REST responses.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $message The message HTML.
		 * @param string $reason  The lock reason: membership_inactive, downgrade_over_quota, or (on the
		 *                        Site Blocked page) site_inactive or demo_not_live.
		 * @param array  $context The lock context.
		 */
		return (string) apply_filters('wu_backend_lock_message', $message, $reason, $context);
	}

	/**
	 * Returns the custom site owner message from the "Backend Block Message" setting.
	 *
	 * @since n.e.x.t
	 *
	 * @param array $context The lock context.
	 * @return string The message with its placeholders replaced, or an empty string.
	 */
	protected function get_custom_backend_lock_message($context) {

		$message = trim((string) wu_get_setting('block_backend_message', ''));

		if ('' === $message) {
			return '';
		}

		$replacements = [
			'{site_title}'      => esc_html($context['site_title'] ?? ''),
			'{site_url}'        => esc_url($context['site_url'] ?? ''),
			'{plan_name}'       => esc_html($context['plan_name'] ?? ''),
			'{expiration_date}' => esc_html($context['expiration_date'] ?? ''),
			'{renew_url}'       => esc_url($context['renew_url'] ?? ''),
			'{account_url}'     => esc_url($context['account_url'] ?? ''),
		];

		return wp_kses_post(strtr($message, $replacements));
	}

	/**
	 * Returns the query params for the site collection endpoint.
	 *
	 * Extends the base pagination params with site-specific filters for
	 * meta-stored fields (type, customer_id, membership_id, template_id).
	 * These params are converted to meta_query clauses by Site_Query::query().
	 *
	 * @since 2.5.0
	 * @return array
	 */
	public function get_collection_params() {

		$params = $this->trait_get_collection_params();

		$params['type'] = [
			'description'       => __('Filter sites by type (e.g. customer_owned, site_template, pending, external).', 'ultimate-multisite'),
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
			'validate_callback' => 'rest_validate_request_arg',
		];

		$params['customer_id'] = [
			'description'       => __('Filter sites by the ID of the owning customer.', 'ultimate-multisite'),
			'type'              => 'integer',
			'sanitize_callback' => 'absint',
			'validate_callback' => 'rest_validate_request_arg',
			'minimum'           => 1,
		];

		$params['membership_id'] = [
			'description'       => __('Filter sites by the ID of the associated membership.', 'ultimate-multisite'),
			'type'              => 'integer',
			'sanitize_callback' => 'absint',
			'validate_callback' => 'rest_validate_request_arg',
			'minimum'           => 1,
		];

		$params['template_id'] = [
			'description'       => __('Filter sites by the ID of the template used to create them.', 'ultimate-multisite'),
			'type'              => 'integer',
			'sanitize_callback' => 'absint',
			'validate_callback' => 'rest_validate_request_arg',
			'minimum'           => 1,
		];

		return $params;
	}

	/**
	 * Allows for hyphens to be used, since WordPress supports it.
	 *
	 * @since 2.1.3
	 *
	 * @param array $result The wpmu_validate_blog_signup result.
	 * @return array
	 */
	public function allow_hyphens_in_site_name($result) {

		$errors = $result['errors'];

		$blogname_errors = $errors->get_error_messages('blogname');

		$message_to_ignore = __('Site names can only contain lowercase letters (a-z) and numbers.', 'ultimate-multisite');

		$error_key = array_search($message_to_ignore, $blogname_errors, true);

		/**
		 * Check if we have an error for only letters and numbers
		 * if so, we remove it and re-validate with our custom rule
		 * which is the same, but also allows for hyphens.
		 */
		if ( ! empty($blogname_errors) && false !== $error_key) {
			unset($result['errors']->errors['blogname'][ $error_key ]);

			if (empty($result['errors']->errors['blogname'])) {
				unset($result['errors']->errors['blogname']);
			} else {
				// Reindex so WP_Error::get_error_message() (index 0) still finds the remaining message.
				$result['errors']->errors['blogname'] = array_values($result['errors']->errors['blogname']);
			}

			if (preg_match('/[^a-z0-9-]+/', (string) $result['blogname'])) {
				$result['errors']->add('blogname', __('Site names can only contain lowercase letters (a-z), numbers, and hyphens.', 'ultimate-multisite'));
			}
		}

		return $result;
	}

	/**
	 * Handles the request to add a new site, if that's the case.
	 *
	 * @since 2.0.11
	 *
	 * @param \WP_Ultimo\Checkout\Checkout $checkout The current checkout object.
	 * @return void
	 */
	public function maybe_validate_add_new_site($checkout): void {

		global $wpdb;

		if (wu_request('create-new-site') && wp_verify_nonce(wu_request('create-new-site'), 'create-new-site')) {
			$errors = new \WP_Error();

			$rules = [
				'site_title' => 'min:4',
				'site_url'   => 'required|lowercase|unique_site',
			];

			if ($checkout->is_last_step()) {
				$membership = WP_Ultimo()->currents->get_membership();

				$customer = WP_Ultimo()->currents->get_customer();

				/*
				 * Fallback for the wu-ajax light-ajax pipeline.
				 * Current::load_currents() — which populates the
				 * Current singleton's membership cache — is hooked to
				 * `init`, but light-ajax handlers dispatch at
				 * `plugins_loaded` priority 20 and call die() before
				 * init runs. Without the fallback below, every
				 * customer-panel "add new site" submission would emit
				 * a spurious "not-owner" error for the rightful
				 * customer because $membership is null.
				 *
				 * Mirrors the heuristic used by Current::load_currents
				 * itself (first membership of the current customer) so
				 * the cached and uncached paths agree.
				 */
				if ( ! $membership && $customer) {
					$memberships = (array) $customer->get_memberships();
					$membership  = wu_get_isset($memberships, 0, false);
				}

				if ( ! $customer || ! $membership || $customer->get_id() !== $membership->get_customer_id()) {
					$errors->add('not-owner', __('You do not have the necessary permissions to add a site to this membership', 'ultimate-multisite'));
				}

				if ( ! $errors->has_errors() && ! $membership->has_remaining_sites()) {
					$errors->add('site-limit-reached', __('You have reached the maximum number of sites for your plan.', 'ultimate-multisite'));
				}

				$site_domain = $errors->has_errors() ? false : $checkout->get_validated_site_domain();

				if (is_wp_error($site_domain)) {
					$errors->add($site_domain->get_error_code(), $site_domain->get_error_message());
				}

				if ($errors->has_errors() === false) {
					$d = wu_get_site_domain_and_path(wu_request('site_url', ''), $site_domain);

					/*
					 * Apply the wu_checkout_template_id filter so that
					 * "Assign Site Template" mode is honoured when adding
					 * a new site to an existing membership.
					 *
					 * @since 2.5.0
					 */
					$template_id = apply_filters(
						'wu_checkout_template_id',
						(int) $checkout->request_or_session('template_id'),
						$membership,
						$checkout
					);

					$pending_site = $membership->create_pending_site(
						[
							'domain'        => $d->domain,
							'path'          => $d->path,
							'template_id'   => $template_id,
							'title'         => $checkout->request_or_session('site_title'),
							'customer_id'   => $customer->get_id(),
							'membership_id' => $membership->get_id(),
						]
					);

					if (is_wp_error($pending_site)) {
						wp_send_json_error($pending_site);

						exit;
					}

					$results = $membership->publish_pending_site();

					if (is_wp_error($results)) {
						wp_send_json_error($results);
					}
				} else {
					wp_send_json_error($errors);
				}

				// Do not leak add-new-site data into later signups.
				$signup_session = wu_get_session('signup');
				$signup_session->set('signup', []);
				$signup_session->set('draft_payment_id', null);
				$signup_session->set('signup_form_slug', null);
				$signup_session->commit();

				wp_send_json_success([]);
			} else {
				$validation = $checkout->validate($rules);

				if (is_wp_error($validation)) {
					wp_send_json_error($validation);
				}

				$wpdb->query('COMMIT'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

				wp_send_json_success([]);
			}
		}
	}

	/**
	 * Checks if the current request is a add new site request.
	 *
	 * @since 2.0.11
	 * @return void
	 */
	public function maybe_add_new_site(): void {

		if (wu_request('create-new-site') && wp_verify_nonce(wu_request('create-new-site'), 'create-new-site')) {
			$redirect_url = wu_request('redirect_url', admin_url('admin.php?page=sites'));

			$redirect_url = add_query_arg(
				[
					'new_site_created' => true,
				],
				$redirect_url
			);

			wp_safe_redirect($redirect_url);

			exit;
		}
	}

	/**
	 * Triggers the do_event of the site publish successful.
	 *
	 * @since 2.0.0
	 *
	 * @param \WP_Ultimo\Models\Site       $site The site.
	 * @param \WP_Ultimo\Models\Membership $membership The payment.
	 * @return void
	 */
	public function handle_site_published($site, $membership): void {
		/*
		 * If this is a demo site, set the expiration time.
		 * Skip if the demo product is configured to keep until the customer goes live.
		 */
		if ($site->is_demo()) {
			if ($site->is_keep_until_live()) {
				wu_log_add(
					'demo-sites',
					sprintf(
						// translators: %d is the site ID.
						__('Demo site #%d created in keep-until-live mode (no expiration set).', 'ultimate-multisite'),
						$site->get_id()
					)
				);
			} else {
				$expires_at = $site->calculate_demo_expiration();
				$site->set_demo_expires_at($expires_at);

				wu_log_add(
					'demo-sites',
					sprintf(
						// translators: %1$d is site ID, %2$s is expiration datetime.
						__('Demo site #%1$d created, expires at %2$s', 'ultimate-multisite'),
						$site->get_id(),
						$expires_at
					)
				);
			}
		}

		$payload = array_merge(
			wu_generate_event_payload('site', $site),
			wu_generate_event_payload('membership', $membership),
			wu_generate_event_payload('customer', $membership->get_customer())
		);

		wu_do_event('site_published', $payload);
	}

	/**
	 * Locks the site front-end if the site is not public.
	 *
	 * @todo Let the admin chose the behavior. Maybe redirect to main site?
	 *
	 * @since 2.0.0
	 * @return void
	 */
	public function lock_site(): void {

		if (is_main_site() || is_admin() || wu_is_login_page() || wp_doing_ajax() || wu_request('wu-ajax') || (function_exists('wp_is_rest_endpoint') && wp_is_rest_endpoint())) {
			return;
		}

		$site       = wu_get_current_site();
		$site_lock  = $this->evaluate_site_lock($site);
		$membership = $site->get_membership();

		/*
		 * Block frontend for keep-until-live demo sites.
		 *
		 * These sites remain accessible in wp-admin (the admin can still build
		 * their site) but the public-facing frontend is blocked until the customer
		 * explicitly activates the site. Site administrators are allowed through
		 * so they can preview their work.
		 */
		if ('demo_not_live' === $site_lock['reason']) {
			if (current_user_can('manage_options') || is_super_admin()) {
				// Site admins can see the frontend — let them through.
				return;
			}

			wp_die(
				wp_kses_post(
					sprintf(
						// translators: %s: link to the login page
						__('This site is currently in demo mode and is not yet available to the public.<br><small>If you are the site owner, <a href="%s">log in</a> to access your dashboard.</small>', 'ultimate-multisite'),
						esc_url(wp_login_url(get_permalink()))
					)
				),
				esc_html__('Site in Demo Mode', 'ultimate-multisite'),
				['response' => 403]
			);
		}

		if ($site_lock['locked']) {
			/*
			 * Allow plugins to provide a reactivation URL for blocked sites.
			 *
			 * This filter fires for ALL inactive membership states (cancelled,
			 * expired, on-hold, suspended) so that a custom reactivation page
			 * can intercept the user before they see the generic "site not
			 * available" message.
			 *
			 * @since 2.5.0
			 *
			 * @param string|null $reactivation_url URL to redirect to, or null to skip.
			 * @param object|null $membership       The membership object, or null if not found.
			 * @param object      $site             The site object.
			 */
			$reactivation_url = apply_filters('wu_blocked_site_reactivation_url', null, $membership, $site);

			if ($reactivation_url) {
				wp_safe_redirect($reactivation_url);

				exit;
			}

			if ($site_lock['use_block_page']) {
				$checkout_pages = \WP_Ultimo\Checkout\Checkout_Pages::get_instance();
				$redirect_url   = $checkout_pages->get_page_url('block_frontend');

				if ($redirect_url) {
					/*
					 * Pass the blocked site along, so the "Blocked Site" block on
					 * that page can offer its owner the right renew link.
					 */
					wp_safe_redirect(add_query_arg('wu_blocked_site', $site->get_id(), $redirect_url));

					exit;
				}
			}

			wp_die(
				// translators: %s: link to the login page
				sprintf(wp_kses_post(__('This site is not available at the moment.<br><small>If you are the site admin, click <a href="%s">here</a> to login.</small>', 'ultimate-multisite')), esc_attr(wp_login_url())),
				esc_html__('Site not available', 'ultimate-multisite'),
				['response' => 403]
			);
		}
	}

	/**
	 * Takes screenshots asynchronously.
	 *
	 * @since 2.0.0
	 *
	 * @param int $site_id The site ID.
	 * @return void
	 */
	public function async_get_site_screenshot($site_id) {

		$site = wu_get_site($site_id);

		if ( ! $site) {
			return;
		}

		$domain = $site->get_active_site_url();

		$attachment_id = Screenshot::take_screenshot($domain);

		if ( ! $attachment_id) {
			return;
		}

		$site->set_featured_image_id($attachment_id);

		$site->save();
	}

	/**
	 * Listens for the ajax endpoint and generate the screenshot.
	 *
	 * @since 2.0.0
	 * @return void
	 */
	public function get_site_screenshot(): void {

		if ( ! current_user_can('manage_network')) {
			wp_send_json_error(new \WP_Error('unauthorized', __('You do not have permission to perform this action.', 'ultimate-multisite')), 403);
		}

		if ( ! check_ajax_referer('wu_get_screenshot', false, false)) {
			wp_send_json_error(new \WP_Error('invalid_nonce', __('Security check failed. Please try again.', 'ultimate-multisite')), 403);
		}

		$site_id = wu_request('site_id');

		$site = wu_get_site($site_id);

		if ( ! $site) {
			wp_send_json_error(
				new \WP_Error('missing-site', __('Site not found.', 'ultimate-multisite'))
			);
		}

		$domain = $site->get_active_site_url();

		$attachment_id = Screenshot::take_screenshot($domain);

		if ( ! $attachment_id) {
			wp_send_json_error(
				new \WP_Error('error', __('We were not able to fetch the screenshot.', 'ultimate-multisite'))
			);
		}

		$attachment_url = wp_get_attachment_image_src($attachment_id, 'wu-thumb-medium');

		wp_send_json_success(
			[
				'attachment_id'  => $attachment_id,
				'attachment_url' => $attachment_url[0],
			]
		);
	}

	/**
	 * Add the additional sizes required by Ultimate Multisite.
	 *
	 * Add for the main site only.
	 *
	 * @since 2.0.0
	 * @return void
	 */
	public function additional_thumbnail_sizes(): void {

		if (is_main_site()) {
			add_image_size('wu-thumb-large', 900, 675, ['center', 'top']); // cropped
			add_image_size('wu-thumb-medium', 400, 300, ['center', 'top']); // cropped
		}
	}

	/**
	 * Adds a notification if the no-index setting is active.
	 *
	 * @since 1.9.8
	 * @return void
	 */
	public function add_no_index_warning(): void {

		if (wu_get_setting('stop_template_indexing', false)) {
			add_meta_box('wu-warnings', __('Ultimate Multisite - Search Engines', 'ultimate-multisite'), [$this, 'render_no_index_warning'], 'dashboard-network', 'normal', 'high');
		}
	}

	/**
	 * Renders the no indexing warning.
	 *
	 * @since 2.0.0
	 * @return void
	 */
	public function render_no_index_warning(): void {
		?>

		<div class="wu-styling">

			<div class="wu-border-l-4 wu-border-yellow-500 wu-border-solid wu-border-0 wu-px-4 wu-py-2 wu--m-3">

				<p><?php echo wp_kses_post(__('Your Ultimate Multisite settings are configured to <strong>prevent search engines such as Google from indexing your template sites</strong>.', 'ultimate-multisite')); ?></p>

				<?php // translators: %s: link to the settings page ?>
				<p><?php echo wp_kses_post(sprintf(__('If you are experiencing negative SEO impacts on other sites in your network, consider disabling this setting <a href="%s">here</a>.', 'ultimate-multisite'), wu_network_admin_url('wp-ultimo-settings', ['tab' => 'sites']))); ?></p>

			</div>

		</div>

		<?php
	}

	/**
	 * Prevents Search Engines from indexing Site Templates.
	 *
	 * @since 1.6.0
	 * @return void
	 */
	public function prevent_site_template_indexing(): void {

		if ( ! wu_get_setting('stop_template_indexing', false)) {
			return;
		}

		$site = wu_get_current_site();

		if ($site && $site->get_type() === Site_Type::SITE_TEMPLATE) {
			if (function_exists('wp_robots_no_robots')) {
				add_filter('wp_robots', 'wp_robots_no_robots'); // WordPress 5.7+

			} else {
				wp_no_robots(); // phpcs:ignore WordPress.WP.DeprecatedFunctions.wp_no_robotsFound
			}
		}
	}

	/**
	 * Check if sub-site has a custom logo and change login logo.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function custom_login_logo(): void {

		if ( ! wu_get_setting('subsite_custom_login_logo', false) || ! has_custom_logo()) {
			$logo = wu_get_network_logo();
		} else {
			$logo = wp_get_attachment_image_src(get_theme_mod('custom_logo'), 'full');

			$logo = wu_get_isset($logo, 0, false);
		}

		if (empty($logo)) {
			return;
		}

		wp_add_inline_style(
			'login',
			sprintf(
				'#login h1 a, .login h1 a {
                    background-image: url(%s);
                    background-position: center center;
                    background-size: contain;
                }',
				esc_url($logo)
			)
		);
	}

	/**
	 * Replaces the WordPress url with the site url.
	 *
	 * @since 2.0.0
	 * @return string
	 */
	public function login_header_url() {

		return get_site_url();
	}

	/**
	 * Replaces the WordPress text with the site name.
	 *
	 * @since 2.0.0
	 * @return string
	 */
	public function login_header_text() {

		return get_bloginfo('name');
	}

	/**
	 * Add notices to default site page, recommending the Ultimate Multisite option.
	 *
	 * @since 2.0.0
	 * @return void
	 */
	public function add_notices_to_default_site_page(): void {

		$notice = __('Hey there! We highly recommend managing your network sites using the Ultimate Multisite &rarr; Sites page. <br>If you want to avoid confusion, you can also hide this page from the admin panel completely on the Ultimate Multisite &rarr; Settings &rarr; Whitelabel options.', 'ultimate-multisite');

		WP_Ultimo()->notices->add(
			$notice,
			'info',
			'network-admin',
			'wu-sites-use-wp-ultimo',
			[
				[
					'title' => __('Go to the Ultimate Multisite Sites page &rarr;', 'ultimate-multisite'),
					'url'   => wu_network_admin_url('wp-ultimo-sites'),
				],
				[
					'title' => __('Go to the Whitelabel Settings &rarr;', 'ultimate-multisite'),
					'url'   => wu_network_admin_url(
						'wp-ultimo-settings',
						[
							'tab' => 'whitelabel',
						]
					),
				],
			]
		);
	}

	/**
	 * Add search and replace filter to be used on site duplication.
	 *
	 * @since 1.6.2
	 * @param array $search_and_replace List to search and replace.
	 * @param int   $from_site_id original site id.
	 * @param int   $to_site_id New site id.
	 * @return array
	 */
	public function search_and_replace_on_duplication($search_and_replace, $from_site_id, $to_site_id) {

		$search_and_replace_settings = $this->get_search_and_replace_settings();

		$additional_duplication = apply_filters('wu_search_and_replace_on_duplication', $search_and_replace_settings, $from_site_id, $to_site_id);

		$final_list = array_merge($search_and_replace, $additional_duplication);

		return $this->filter_illegal_search_keys($final_list);
	}

	/**
	 * Get search and replace settings
	 *
	 * @since 1.7.0
	 * @return array
	 */
	public function get_search_and_replace_settings() {

		$search_and_replace = wu_get_setting('search_and_replace', []);

		$pairs = [];

		foreach ($search_and_replace as $item) {
			if ((isset($item['search']) && ! empty($item['search'])) && isset($item['replace'])) {
				$pairs[ $item['search'] ] = $item['replace'];
			}
		}

		return $pairs;
	}

	/**
	 * Handles search and replace for new blogs from WordPress.
	 *
	 * @since 1.7.0
	 * @param array $data The date being saved.
	 * @param Site  $site The site object.
	 * @return void
	 */
	public static function search_and_replace_for_new_site($data, $site): void {

		$to_site_id = $site->get_id();

		if ( ! $to_site_id) {
			return;
		}

		/**
		 * In order to be backwards compatible here, we'll have to do some crazy stuff,
		 * like overload the form session with the meta data saved on the pending site.
		 */
		$transient = wu_get_site($to_site_id)->get_meta('wu_form_data', []);

		wu_get_session('signup')->set('form', $transient);

		global $wpdb;

		$to_blog_prefix = $wpdb->get_blog_prefix($to_site_id);

		$string_to_replace = apply_filters('mucd_string_to_replace', [], false, $to_site_id); // phpcs:ignore

		$tables = [];

		$to_blog_prefix_like = $wpdb->esc_like($to_blog_prefix);

		$results = \MUCD_Data::do_sql_query('SHOW TABLES LIKE \'' . $to_blog_prefix_like . '%\'', 'col', false);

		foreach ($results as $k => $v) {
			$tables[ str_replace($to_blog_prefix, '', (string) $v) ] = [];
		}

		foreach ( $tables as $table => $col) {
			$results = \MUCD_Data::do_sql_query('SHOW COLUMNS FROM `' . $to_blog_prefix . $table . '`', 'col', false);

			$columns = [];

			foreach ($results as $k => $v) {
				$columns[] = $v;
			}

			$tables[ $table ] = $columns;
		}

		$default_tables = \MUCD_Option::get_fields_to_update();

		foreach ($default_tables as $table => $field) {
			$tables[ $table ] = $field;
		}

		foreach ($tables as $table => $field) {
			foreach ($string_to_replace as $from_string => $to_string) {
				\MUCD_Data::update($to_blog_prefix . $table, $field, $from_string, $to_string);
			}
		}
	}
	/**
	 * Makes sure the search and replace array have no illegal values, such as null, false, etc
	 *
	 * @since 1.7.3
	 * @param array $search_and_replace The search and replace list.
	 */
	public function filter_illegal_search_keys($search_and_replace): array {

		return array_filter($search_and_replace, fn($k) => ! is_null($k) && false !== $k && ! empty($k), ARRAY_FILTER_USE_KEY);
	}

	/**
	 * Handle the deletion of pending sites.
	 *
	 * @since 2.0.0
	 *
	 * @param string $action The action.
	 * @param string $model The model.
	 * @param array  $ids The ids list.
	 * @return void
	 */
	public function handle_delete_pending_sites($action, $model, $ids): void {

		foreach ($ids as $membership_id) {
			$membership = wu_get_membership($membership_id);

			if (empty($membership)) {
				/*
				 * Make sure we are able to delete pending
				 * sites even when memberships no longer exist.
				 */
				delete_metadata('wu_membership', $membership_id, 'pending_site');

				continue;
			}

			$membership->delete_pending_site();
		}

		wp_send_json_success(
			[
				'redirect_url' => add_query_arg('deleted', count($ids), wu_get_current_url()),
			]
		);
	}

	/**
	 * Hide the super admin user from the sub-site table list.
	 *
	 * @since 2.0.0
	 *
	 * @param array $args List table user search arguments.
	 * @return array
	 */
	public function hide_super_admin_from_list($args) {

		if ( ! is_super_admin()) {
			$args['login__not_in'] = get_super_admins();
		}

		return $args;
	}

	/**
	 * Hides customer sites from the super admin user on listing.
	 *
	 * @since 2.0.11
	 *
	 * @param null|object[] $sites   An array of site objects of which the user is a member.
	 * @param int           $user_id User ID.
	 * @param bool          $all     Whether the returned array should contain all sites, including
	 *                               those marked 'deleted', 'archived', or 'spam'. Default false.
	 */
	public function hide_customer_sites_from_super_admin_list($sites, $user_id, $all) {

		global $wpdb;

		if ($this->is_frontend_my_sites_toolbar_request()) {
			$sites = $this->get_current_site_for_frontend_my_sites_toolbar($user_id, $all);

			/*
			 * WordPress hides My Sites when this list is empty. A user viewing a
			 * site they do not belong to still needs the menu and its lazy list,
			 * so supply one authorized membership instead.
			 */
			if (empty($sites) && ! $all) {
				$sites = $this->get_primary_site_for_my_sites_toolbar($user_id);
			}

			return apply_filters('get_blogs_of_user', $sites, $user_id, $all); // phpcs:ignore
		}

		if ( ! $all && $this->is_my_sites_toolbar_active_blog_request()) {
			$primary_sites = $this->get_primary_site_for_my_sites_toolbar($user_id, true);

			if ( ! empty($primary_sites)) {
				$primary_sites = apply_filters('get_blogs_of_user', $primary_sites, $user_id, $all); // phpcs:ignore

				if ( ! empty($primary_sites)) {
					return $primary_sites;
				}
			}
		}

		if ( ! is_super_admin()) {
			return $sites;
		}

		$keys = get_user_meta($user_id);

		if (empty($keys)) {
			return $sites;
		}

		// List the main site at beginning of array.
		if (isset($keys[ $wpdb->base_prefix . 'capabilities' ]) && defined('MULTISITE')) {
			$site_ids[] = 1;

			unset($keys[ $wpdb->base_prefix . 'capabilities' ]);
		}

		$keys = array_keys($keys);

		foreach ($keys as $key) {
			if (! str_ends_with($key, 'capabilities')) {
				continue;
			}

			if ($wpdb->base_prefix && ! str_starts_with($key, (string) $wpdb->base_prefix)) {
				continue;
			}

			$site_id = str_replace([$wpdb->base_prefix, '_capabilities'], '', $key);

			if ( ! is_numeric($site_id)) {
				continue;
			}

			$site_ids[] = (int) $site_id;
		}

		$sites = [];

		if ( ! empty($site_ids)) {

			/**
			 * Here we change the default WP behavior to filter
			 * sites with wu_type meta value different than
			 * Site_Type::CUSTOMER_OWNED or without this meta
			 */
			$args = [
				'site__in'               => $site_ids,
				'update_site_meta_cache' => false,
				'number'                 => 40,
				'meta_query'             => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					'relation' => 'OR',
					[
						'key'     => 'wu_type',
						'compare' => 'NOT EXISTS',
					],
					[
						'key'     => 'wu_type',
						'compare' => 'NOT LIKE',
						'value'   => Site_Type::CUSTOMER_OWNED,
					],
				],
			];

			if ( ! $all) {
				$args['archived'] = 0;
				$args['spam']     = 0;
				$args['deleted']  = 0;
			}

			$_sites = array_merge(
				[
					get_site(wu_get_main_site_id()),
				],
				get_sites($args),
			);

			foreach ($_sites as $site) {
				if ( ! $site) {
					continue;
				}

				$sites[ $site->id ] = (object) [
					'userblog_id' => $site->id,
					'blogname'    => $site->blogname,
					'domain'      => $site->domain,
					'path'        => $site->path,
					'site_id'     => $site->network_id,
					'siteurl'     => $site->siteurl,
					'archived'    => $site->archived,
					'mature'      => $site->mature,
					'spam'        => $site->spam,
					'deleted'     => $site->deleted,
				];
			}
		}

		/**
		 * Replicates the original WP Filter here, for good measure.
		 *
		 * Filters the list of sites a user belongs to.
		 *
		 * @since 2.0.11
		 *
		 * @param object[] $sites   An array of site objects belonging to the user.
		 * @param int      $user_id User ID.
		 * @param bool     $all     Whether the returned sites array should contain all sites, including
		 *                          those marked 'deleted', 'archived', or 'spam'. Default false.
		 */
		return apply_filters('get_blogs_of_user', $sites, $user_id, $all); // phpcs:ignore
	}

	/**
	 * Determines whether get_blogs_of_user is preparing the My Sites toolbar.
	 *
	 * The pre_get_blogs_of_user filter is also used by REST requests and application
	 * code. Checking that WP_Admin_Bar::initialize() directly calls get_blogs_of_user()
	 * keeps the optimization away from nested calls such as
	 * get_active_blog_for_user(), which may update the user's primary site.
	 *
	 * @since 2.15.0
	 * @param array|null $backtrace Call stack override used by tests.
	 * @return bool
	 */
	protected function is_frontend_my_sites_toolbar_request($backtrace = null) {

		if ( ! $this->is_my_sites_toolbar_render_context()) {
			return false;
		}

		$backtrace = $backtrace ?? debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 12); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace

		foreach ($backtrace as $index => $call) {
			if ('get_blogs_of_user' !== ($call['function'] ?? '')) {
				continue;
			}

			return $this->is_admin_bar_initialize_frame($backtrace[ $index + 1 ] ?? []);
		}

		return false;
	}

	/**
	 * Determines whether get_active_blog_for_user() is resolving the toolbar's primary site.
	 *
	 * WP_Admin_Bar::initialize() calls get_active_blog_for_user(), which calls
	 * get_blogs_of_user() for the complete list only to confirm the primary site.
	 * When that site is a valid, active membership, the primary site alone gives the
	 * same result without enumerating every site.
	 *
	 * @since 2.20.0
	 * @param array|null $backtrace Call stack override used by tests.
	 * @return bool
	 */
	protected function is_my_sites_toolbar_active_blog_request($backtrace = null) {

		if ( ! $this->is_my_sites_toolbar_render_context()) {
			return false;
		}

		$backtrace = $backtrace ?? debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 12); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace

		foreach ($backtrace as $index => $call) {
			if ('get_blogs_of_user' !== ($call['function'] ?? '')) {
				continue;
			}

			return 'get_active_blog_for_user' === ($backtrace[ $index + 1 ]['function'] ?? '')
				&& $this->is_admin_bar_initialize_frame($backtrace[ $index + 2 ] ?? []);
		}

		return false;
	}

	/**
	 * Checks whether the request can render an authenticated toolbar.
	 *
	 * @since 2.20.0
	 * @return bool
	 */
	protected function is_my_sites_toolbar_render_context() {

		return ! (
			wp_doing_ajax()
			|| wp_doing_cron()
			|| (defined('REST_REQUEST') && REST_REQUEST)
			|| (defined('WP_CLI') && WP_CLI)
			|| ! is_user_logged_in()
			|| ! is_admin_bar_showing()
		);
	}

	/**
	 * Checks whether a backtrace frame is WP_Admin_Bar::initialize().
	 *
	 * @since 2.20.0
	 * @param array $frame Backtrace frame.
	 * @return bool
	 */
	protected function is_admin_bar_initialize_frame($frame) {

		$frame_class = $frame['class'] ?? '';

		return 'initialize' === ($frame['function'] ?? '')
			&& $frame_class
			&& (
				\WP_Admin_Bar::class === $frame_class
				|| is_subclass_of($frame_class, \WP_Admin_Bar::class, true)
			);
	}

	/**
	 * Returns one authorized, active membership for the toolbar.
	 *
	 * Prefers the user's primary site. With $primary_only, returns an empty list
	 * unless the primary site is a valid, active membership, so WordPress can still
	 * repair an invalid primary_blog value from the complete list.
	 *
	 * @since 2.20.0
	 * @param int  $user_id User ID.
	 * @param bool $primary_only Whether to use only the primary site.
	 * @return object[]
	 */
	protected function get_primary_site_for_my_sites_toolbar($user_id, $primary_only = false) {

		$primary_id = (int) get_user_meta($user_id, 'primary_blog', true);

		if ($primary_id && is_user_member_of_blog($user_id, $primary_id)) {
			$primary = get_site($primary_id);

			if ($primary && ! $primary->archived && ! $primary->spam && ! $primary->deleted) {
				return [$primary->id => $this->get_my_sites_toolbar_site_entry($primary)];
			}
		}

		if ($primary_only) {
			return [];
		}

		$site_ids = $this->get_my_sites_toolbar_site_ids($user_id);

		if (empty($site_ids)) {
			return [];
		}

		$sites = get_sites(
			[
				'site__in'               => $site_ids,
				'number'                 => 1,
				'orderby'                => 'id',
				'order'                  => 'ASC',
				'update_site_meta_cache' => false,
				'archived'               => 0,
				'spam'                   => 0,
				'deleted'                => 0,
			]
		);

		if (empty($sites)) {
			return [];
		}

		return [$sites[0]->id => $this->get_my_sites_toolbar_site_entry($sites[0])];
	}

	/**
	 * Formats a site like an entry returned by get_blogs_of_user().
	 *
	 * @since 2.20.0
	 * @param \WP_Site $site Site object.
	 * @return object
	 */
	protected function get_my_sites_toolbar_site_entry($site) {

		return (object) [
			'userblog_id' => $site->id,
			'blogname'    => $site->blogname,
			'domain'      => $site->domain,
			'path'        => $site->path,
			'site_id'     => $site->network_id,
			'siteurl'     => $site->siteurl,
			'archived'    => $site->archived,
			'mature'      => $site->mature,
			'spam'        => $site->spam,
			'deleted'     => $site->deleted,
		];
	}

	/**
	 * Adds the progressive-enhancement controls after WordPress adds My Sites.
	 *
	 * WordPress receives only the current site during direct toolbar initialization.
	 * This retains its current-site navigation while the controller fetches bounded
	 * pages only after the user opens the menu.
	 *
	 * @since 2.20.0
	 * @param \WP_Admin_Bar $wp_admin_bar The admin bar instance.
	 * @return void
	 */
	public function add_lazy_my_sites_toolbar_controls(\WP_Admin_Bar $wp_admin_bar): void {

		$my_sites      = $wp_admin_bar->get_node('my-sites');
		$my_sites_list = $wp_admin_bar->get_node('my-sites-list');

		if ( ! $my_sites || ! $my_sites_list) {
			return;
		}

		$wp_admin_bar->add_node(
			[
				'parent' => 'my-sites-list',
				'id'     => 'wu-my-sites-toolbar-all',
				'title'  => esc_html__('All My Sites', 'ultimate-multisite'),
				'href'   => $my_sites->href,
				'meta'   => [
					'class' => 'wu-my-sites-toolbar-all',
				],
			]
		);
	}

	/**
	 * Enqueue the controller only on requests which render an authenticated toolbar.
	 *
	 * @since 2.20.0
	 * @return void
	 */
	public function enqueue_my_sites_toolbar_script(): void {

		if ( ! is_multisite() || ! is_user_logged_in() || ! is_admin_bar_showing()) {
			return;
		}

		wp_enqueue_script(
			'wu-my-sites-toolbar',
			wu_get_asset('my-sites-toolbar.js', 'js'),
			[],
			\WP_Ultimo::VERSION,
			true
		);

		wp_localize_script(
			'wu-my-sites-toolbar',
			'wu_my_sites_toolbar',
			[
				'ajax_url' => admin_url('admin-ajax.php'),
				'action'   => 'wu_get_my_sites_toolbar_page',
				'nonce'    => wp_create_nonce('wu_my_sites_toolbar'),
				'labels'   => [
					'dashboard' => __('Dashboard', 'ultimate-multisite'),
					'new_post'  => get_post_type_object('post')->labels->new_item,
					'comments'  => __('Manage Comments', 'ultimate-multisite'),
					'visit'     => __('Visit Site', 'ultimate-multisite'),
					'loading'   => __('Loading sites…', 'ultimate-multisite'),
					'empty'     => __('No additional sites are available.', 'ultimate-multisite'),
					'load_more' => __('Load more sites', 'ultimate-multisite'),
					'retry'     => __('Retry loading sites', 'ultimate-multisite'),
					'failed'    => __('Sites could not be loaded.', 'ultimate-multisite'),
				],
			]
		);
	}

	/**
	 * Returns a bounded, authorized page of My Sites toolbar entries.
	 *
	 * @since 2.20.0
	 * @return void
	 */
	public function get_my_sites_toolbar_page(): void {

		if ( ! is_multisite() || ! is_user_logged_in()) {
			wp_send_json_error(new \WP_Error('unauthorized', __('You do not have permission to perform this action.', 'ultimate-multisite')), 403);
		}

		if ( ! check_ajax_referer('wu_my_sites_toolbar', 'nonce', false)) {
			wp_send_json_error(new \WP_Error('invalid_nonce', __('Security check failed. Please try again.', 'ultimate-multisite')), 403);
		}

		$page = max(1, absint(wu_request('page', 1)));

		wp_send_json_success($this->get_my_sites_toolbar_page_data(get_current_user_id(), $page));
	}

	/**
	 * Gets a bounded page of sites and the toolbar links allowed for each site.
	 *
	 * @since 2.20.0
	 * @param int $user_id The authenticated user ID.
	 * @param int $page The one-based page number.
	 * @return array{sites: array<int, array<string, mixed>>, has_more: bool, next_page: int}
	 */
	protected function get_my_sites_toolbar_page_data($user_id, $page) {

		$per_page = 20;
		$site_ids = array_diff($this->get_my_sites_toolbar_site_ids($user_id), [get_current_blog_id()]);

		if (empty($site_ids)) {
			return [
				'sites'     => [],
				'has_more'  => false,
				'next_page' => 0,
			];
		}

		$args = [
			'site__in'               => $site_ids,
			'number'                 => $per_page + 1,
			'offset'                 => ($page - 1) * $per_page,
			'orderby'                => 'id',
			'order'                  => 'ASC',
			'update_site_meta_cache' => false,
			'archived'               => 0,
			'spam'                   => 0,
			'deleted'                => 0,
		];

		if (is_super_admin($user_id)) {
			$args['meta_query'] = [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'relation' => 'OR',
				[
					'key'     => 'wu_type',
					'compare' => 'NOT EXISTS',
				],
				[
					'key'     => 'wu_type',
					'compare' => 'NOT LIKE',
					'value'   => Site_Type::CUSTOMER_OWNED,
				],
			];
		}

		$queried_sites = get_sites($args);
		$has_more      = $per_page < count($queried_sites);
		$sites         = [];

		foreach (array_slice($queried_sites, 0, $per_page) as $site) {
			$sites[ $site->id ] = $this->get_my_sites_toolbar_site_entry($site);
		}

		$sites = apply_filters('get_blogs_of_user', $sites, $user_id, false); // phpcs:ignore
		$items = [];

		foreach ($sites as $site) {
			if ( ! is_object($site) || empty($site->userblog_id)) {
				continue;
			}

			$item = $this->get_my_sites_toolbar_item(
				(int) $site->userblog_id,
				(string) ($site->blogname ?? '')
			);

			if ($item) {
				$items[] = $item;
			}
		}

		return [
			'sites'     => $items,
			'has_more'  => $has_more,
			'next_page' => $has_more ? $page + 1 : 0,
		];
	}

	/**
	 * Extracts the site IDs from the user's multisite capability metadata.
	 *
	 * @since 2.20.0
	 * @param int $user_id User ID.
	 * @return int[]
	 */
	protected function get_my_sites_toolbar_site_ids($user_id) {

		global $wpdb;

		$site_ids = [];
		$keys     = get_user_meta($user_id);

		foreach (array_keys($keys) as $key) {
			if ($wpdb->base_prefix . 'capabilities' === $key && defined('MULTISITE')) {
				$site_ids[] = 1;

				continue;
			}

			if (
				! str_ends_with($key, 'capabilities')
				|| ($wpdb->base_prefix && ! str_starts_with($key, (string) $wpdb->base_prefix))
			) {
				continue;
			}

			$site_id = str_replace([$wpdb->base_prefix, '_capabilities'], '', $key);

			if (is_numeric($site_id)) {
				$site_ids[] = (int) $site_id;
			}
		}

		return array_values(array_unique($site_ids));
	}

	/**
	 * Builds the links which WordPress normally creates after switching to a site.
	 *
	 * @since 2.20.0
	 * @param int    $site_id Site ID.
	 * @param string $blogname Filtered site name.
	 * @return array<string, mixed>|false
	 */
	protected function get_my_sites_toolbar_item($site_id, $blogname = '') {

		$site = get_site($site_id);

		if ( ! $site || $site->archived || $site->spam || $site->deleted) {
			return false;
		}

		switch_to_blog($site_id);

		try {
			$can_read = current_user_can('read');

			if ( ! $blogname) {
				$blogname = get_bloginfo('name');
			}

			if ( ! $blogname) {
				$blogname = preg_replace('#^(https?://)?(www\\.)?#', '', get_home_url());
			}

			$item = [
				'id'            => $site_id,
				'name'          => $blogname,
				'url'           => $can_read ? admin_url() : home_url(),
				'dashboard_url' => '',
				'new_post_url'  => '',
				'comments_url'  => '',
				'visit_url'     => home_url('/'),
			];

			$post_type = get_post_type_object('post');

			if ($post_type && current_user_can($post_type->cap->create_posts)) {
				$item['new_post_url'] = admin_url('post-new.php');
			}

			if (current_user_can('edit_posts')) {
				$item['comments_url'] = admin_url('edit-comments.php');
			}
		} finally {
			restore_current_blog();
		}

		/*
		 * Build the magic-link action URL on the authenticated origin, after
		 * restoring the original blog. While switched, admin_url() would point
		 * at the destination domain, where the user may have no session yet.
		 */
		if ($can_read) {
			$item['dashboard_url'] = \WP_Ultimo\SSO\Admin_Bar_Magic_Links::get_instance()->get_admin_bar_action_url($site_id);
		}

		return $item;
	}

	/**
	 * Returns the current site in the format expected by the My Sites toolbar.
	 *
	 * @since 2.15.0
	 * @param int  $user_id User ID whose toolbar is being prepared.
	 * @param bool $all Whether to include archived, spam, and deleted sites.
	 * @return object[]
	 */
	protected function get_current_site_for_frontend_my_sites_toolbar($user_id, $all = false) {

		$site = get_site(get_current_blog_id());

		if (
			! $site
			|| (! is_super_admin($user_id) && ! is_user_member_of_blog($user_id, $site->id))
			|| (! $all && ($site->archived || $site->spam || $site->deleted))
		) {
			return [];
		}

		return [
			$site->id => (object) [
				'userblog_id' => $site->id,
				'blogname'    => $site->blogname,
				'domain'      => $site->domain,
				'path'        => $site->path,
				'site_id'     => $site->network_id,
				'siteurl'     => $site->siteurl,
				'archived'    => $site->archived,
				'mature'      => $site->mature,
				'spam'        => $site->spam,
				'deleted'     => $site->deleted,
			],
		];
	}

	/**
	 * Delete pending sites from non-pending memberships
	 *
	 * Runs daily via `wu_daily`. Cleans up stale `pending_site` records in two
	 * scenarios:
	 *
	 * 1. Active/trialing membership with a pending_site older than 1 day: the
	 *    site was supposed to be published but the async job never ran or was
	 *    lost. Remove the stale record so the membership does not remain stuck.
	 *
	 * 2. Membership still in `pending` state with a pending_site older than
	 *    1 day: the customer never completed payment. `cleanup_expired_drafts`
	 *    (primary fix, GH#982) cancels the membership after 30 days, which
	 *    triggers `handle_pending_site_on_cancellation()` automatically. This
	 *    branch acts as a safety net for records that slip through — for
	 *    example if the cron payment cleanup ran before the hook was in place,
	 *    or if the membership was put into `pending` state via a code path
	 *    that did not call `cancel()`. In this case we directly delete the
	 *    pending_site from membership meta; no site was ever created, so
	 *    there is nothing to reclaim. GH#982.
	 *
	 * @since 2.1.3
	 */
	public function delete_pending_sites(): void {

		$pending_sites = \WP_Ultimo\Models\Site::get_all_by_type('pending');

		$one_day_ago = gmdate('Y-m-d H:i:s', strtotime('-1 days'));

		foreach ($pending_sites as $site) {
			if ($site->is_publishing()) {
				continue;
			}

			$membership = $site->get_membership();

			// Guard against pending_site objects that lack a valid membership_id
			// (e.g. created without one in an unusual code path, or serialised
			// before GH#982 normalised the data).
			if ( ! $membership) {
				/*
				 * The membership no longer exists (deleted or never created).
				 * Silently skipping leaves the orphaned pending_site record
				 * in place permanently, undermining the safety-net cleanup path.
				 * Instead, clean up both the pending_site meta and the site
				 * itself so the record is not left dangling. GH#1037.
				 */
				$membership_id = (int) $site->get_membership_id();

				if (0 < $membership_id) {
					delete_metadata('wu_membership', $membership_id, 'pending_site');
				}

				$site->delete();

				continue;
			}

			if ($membership->is_active() || $membership->is_trialing()) {

				// Check if the last modify has more than some time, to avoid the deletion of sites on creation process
				if ($membership->get_date_modified() < $one_day_ago) {
					$membership->delete_pending_site();
				}
			} elseif (Membership_Status::PENDING === $membership->get_status()) {
				/*
				 * Safety net for orphaned pending_sites on `pending` memberships.
				 *
				 * The primary fix (cleanup_expired_drafts) cancels the membership
				 * after 30 days, which triggers handle_pending_site_on_cancellation.
				 * This branch catches records that predate that fix or were created
				 * via a code path that skipped the payment watchdog (e.g. manual
				 * gateway, admin-created memberships without a payment). We wait at
				 * least 1 day before deleting to avoid removing sites that are in
				 * the process of being published. GH#982.
				 */
				if ($membership->get_date_modified() < $one_day_ago) {
					$membership->delete_pending_site();
				}
			}
		}
	}

	/**
	 * Check for expired demo sites and schedule their deletion.
	 *
	 * This method runs hourly via the wu_hourly cron hook.
	 * It finds all demo sites that have passed their expiration time
	 * and schedules async deletion for each one.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public function check_expired_demo_sites(): void {

		$demo_sites = Site::get_all_by_type(Site_Type::DEMO);

		if (empty($demo_sites)) {
			return;
		}

		$current_time = wu_get_current_time('mysql', true);

		foreach ($demo_sites as $site) {
			// Skip keep-until-live sites — they never auto-expire.
			if ($site->is_keep_until_live()) {
				continue;
			}

			$expires_at = $site->get_meta('wu_demo_expires_at');

			// Skip sites without expiration set.
			if (empty($expires_at)) {
				continue;
			}

			// Check if the demo has expired.
			if ($expires_at <= $current_time) {
				wu_enqueue_async_action(
					'wu_async_delete_demo_site',
					['site_id' => $site->get_id()],
					'wu_demo_cleanup'
				);
			}
		}
	}

	/**
	 * Check for demo sites that are about to expire and send notification emails.
	 *
	 * This method runs hourly via the wu_hourly cron hook.
	 * It finds all demo sites that will expire within the configured warning window
	 * and fires the demo_site_expiring event for each one.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public function check_expiring_demo_sites(): void {

		// Check if expiration notifications are enabled.
		if ( ! wu_get_setting('demo_expiring_notification', false)) {
			return;
		}

		$demo_sites = Site::get_all_by_type(Site_Type::DEMO);

		if (empty($demo_sites)) {
			return;
		}

		// Get the warning time in hours.
		$warning_hours = (int) wu_get_setting('demo_expiring_warning_time', 24);

		// Calculate warning threshold based on current time.
		$current_time    = wu_get_current_time('timestamp', true);
		$warning_seconds = $warning_hours * HOUR_IN_SECONDS;

		foreach ($demo_sites as $site) {
			// Skip keep-until-live sites — they don't have an expiration.
			if ($site->is_keep_until_live()) {
				continue;
			}

			$expires_at = $site->get_meta('wu_demo_expires_at');

			// Skip sites without expiration set.
			if (empty($expires_at)) {
				continue;
			}

			// Skip sites already notified.
			if ($site->get_meta('wu_demo_expiring_notified')) {
				continue;
			}

			// Convert expiration to timestamp for comparison.
			$expires_timestamp = strtotime($expires_at);

			// Skip if already expired (handled by check_expired_demo_sites).
			if ($expires_timestamp <= $current_time) {
				continue;
			}

			// Calculate time remaining until expiration.
			$time_remaining = $expires_timestamp - $current_time;

			// Check if site is within the warning window.
			if ($time_remaining > $warning_seconds) {
				continue;
			}

			// Get associated data for the event payload.
			$membership = $site->get_membership();
			$customer   = $membership ? $membership->get_customer() : null;

			// Skip if no customer to notify.
			if (empty($customer)) {
				continue;
			}

			// Build human-readable time remaining.
			$time_remaining_human = human_time_diff($current_time, $expires_timestamp);

			// Build the event payload.
			$payload = [
				'site'                => $site->to_array(),
				'membership'          => $membership ? $membership->to_array() : [],
				'customer'            => $customer->to_array(),
				'demo_expires_at'     => $expires_at,
				'demo_time_remaining' => $time_remaining_human,
				'site_admin_url'      => get_admin_url($site->get_blog_id()),
				'site_url'            => $site->get_active_site_url(),
			];

			// Fire the demo_site_expiring event.
			wu_do_event('demo_site_expiring', $payload);

			// Mark the site as notified to prevent duplicate emails.
			$site->update_meta('wu_demo_expiring_notified', 1);
		}
	}

	/**
	 * Async handler for one pass of a clone's background media copy.
	 *
	 * @since n.e.x.t
	 *
	 * @param int $from_site_id Template site ID.
	 * @param int $to_site_id   Clone site ID.
	 * @return void
	 */
	public function async_copy_offloaded_media($from_site_id, $to_site_id): void {

		\WP_Ultimo\Duplication\Media_Offload_Copier::get_instance()->run_async_pass($from_site_id, $to_site_id);
	}

	/**
	 * Async handler to delete a demo site.
	 *
	 * This method handles the actual deletion of a demo site,
	 * including the WordPress blog and associated membership/customer
	 * data if configured to do so.
	 *
	 * @since 2.5.0
	 *
	 * @param int $site_id The site ID to delete.
	 * @return void
	 */
	public function async_delete_demo_site($site_id): void {

		$site = wu_get_site($site_id);

		if (empty($site)) {
			return;
		}

		// Verify it's still a demo site (could have been converted).
		if ($site->get_type() !== Site_Type::DEMO) {
			return;
		}

		// Get associated data before deletion.
		$membership = $site->get_membership();
		$customer   = $site->get_customer();
		$blog_id    = $site->get_blog_id();

		// Fire pre-deletion hook for extensibility.
		do_action('wu_before_demo_site_deleted', $site, $membership, $customer);

		// Delete the site record (wp_delete_site handles the underlying blog removal).
		$result = $site->delete();

		if (true !== $result) {
			wu_log_add(
				'demo-cleanup',
				sprintf(
					// translators: %d is the site ID.
					__('Failed to delete demo site #%d; skipping related cleanup.', 'ultimate-multisite'),
					$site_id
				)
			);

			return;
		}

		// Optionally delete the membership if it only has this demo site.
		$delete_membership = apply_filters('wu_demo_site_delete_membership', true, $membership, $site);

		if ($delete_membership && $membership) {
			$membership_sites = $membership->get_sites();

			// Only delete if this was the only site on the membership.
			if (empty($membership_sites) || count($membership_sites) === 0) {
				$membership->delete();
			}
		}

		// Optionally delete the customer if they only had this demo.
		$delete_customer = apply_filters('wu_demo_site_delete_customer', wu_get_setting('demo_delete_customer', false), $customer, $site);

		if ($delete_customer && $customer) {
			$customer_memberships = $customer->get_memberships();

			// Only delete if this was their only membership.
			if (empty($customer_memberships) || count($customer_memberships) === 0) {
				$user_id = $customer->get_user_id();

				$customer->delete();

				// Delete the WordPress user as well.
				if ($user_id && apply_filters('wu_demo_site_delete_user', true, $user_id)) {
					require_once ABSPATH . 'wp-admin/includes/user.php';
					wpmu_delete_user($user_id);
				}
			}
		}

		// Fire post-deletion hook.
		do_action('wu_after_demo_site_deleted', $site_id, $blog_id, $membership, $customer);

		// Log the deletion.
		wu_log_add(
			'demo-cleanup',
			sprintf(
				// translators: %1$d is site ID, %2$d is blog ID.
				__('Deleted expired demo site #%1$d (blog_id: %2$d)', 'ultimate-multisite'),
				$site_id,
				$blog_id ?: 0
			)
		);
	}

	/**
	 * Add an admin bar notice for keep-until-live demo sites.
	 *
	 * When a site administrator views the frontend of a site that is in
	 * "keep until live" demo mode, this adds an admin bar item informing
	 * them that the site is in demo mode and providing a "Go Live" link.
	 *
	 * @since 2.5.0
	 *
	 * @param \WP_Admin_Bar $wp_admin_bar The WP_Admin_Bar instance.
	 * @return void
	 */
	public function add_demo_admin_bar_menu(\WP_Admin_Bar $wp_admin_bar): void {

		if (is_admin()) {
			return;
		}

		$site = wu_get_current_site();

		if ( ! $site || ! $site->is_keep_until_live()) {
			return;
		}

		// Only show to users who have admin access to this site.
		if ( ! current_user_can('manage_options') && ! is_super_admin()) {
			return;
		}

		$go_live_url = wu_get_setting('demo_go_live_url', '');

		if (empty($go_live_url)) {
			// Fall back to the direct go-live action URL.
			$go_live_url = wp_nonce_url(
				add_query_arg(
					[
						'wu_go_live' => $site->get_id(),
					],
					get_home_url(null, '/')
				),
				'wu_go_live_' . $site->get_id()
			);
		}

		$go_live_url = apply_filters('wu_demo_go_live_url', $go_live_url, $site);

		// Parent node: "Demo Mode" label.
		$wp_admin_bar->add_node(
			[
				'id'    => 'wu-demo-mode',
				'title' => '<span style="color: #f0b849; font-weight: 600;">&#9733; ' . esc_html__('Demo Mode', 'ultimate-multisite') . '</span>',
				'href'  => false,
				'meta'  => [
					'title' => __('This site is in demo mode. The frontend is not visible to visitors.', 'ultimate-multisite'),
				],
			]
		);

		// Child node: "Go Live" link.
		$wp_admin_bar->add_node(
			[
				'parent' => 'wu-demo-mode',
				'id'     => 'wu-demo-go-live',
				'title'  => esc_html__('Go Live &rarr;', 'ultimate-multisite'),
				'href'   => esc_url($go_live_url),
				'meta'   => [
					'title' => __('Activate your site and make it visible to visitors.', 'ultimate-multisite'),
				],
			]
		);

		// Child node: informational note.
		$wp_admin_bar->add_node(
			[
				'parent' => 'wu-demo-mode',
				'id'     => 'wu-demo-mode-info',
				'title'  => esc_html__('Visitors cannot see this site yet.', 'ultimate-multisite'),
				'href'   => false,
			]
		);
	}

	/**
	 * Handle the "go live" direct action when no external URL is configured.
	 *
	 * Listens for `?wu_go_live=SITE_ID` on the frontend. Verifies the nonce,
	 * checks permissions, and converts the demo site to a customer-owned site.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public function handle_go_live_action(): void {

		$site_id = wu_request('wu_go_live');

		if ( ! $site_id) {
			return;
		}

		$site_id = absint($site_id);

		if ( ! wp_verify_nonce(wu_request('_wpnonce'), 'wu_go_live_' . $site_id)) {
			wp_die(esc_html__('Security check failed. Please try again.', 'ultimate-multisite'));
		}

		if ( ! current_user_can('manage_options') && ! is_super_admin()) {
			wp_die(esc_html__('You do not have permission to activate this site.', 'ultimate-multisite'));
		}

		$result = $this->convert_demo_to_live($site_id);

		if (is_wp_error($result)) {
			wp_die(esc_html($result->get_error_message()));
		}

		// Redirect back to the home page without the query arg.
		wp_safe_redirect(remove_query_arg(['wu_go_live', '_wpnonce']));

		exit;
	}

	/**
	 * Convert a keep-until-live demo site to a fully live customer-owned site.
	 *
	 * Changes the site type from DEMO to CUSTOMER_OWNED, clears demo meta,
	 * and fires before/after hooks for extensibility.
	 *
	 * @since 2.5.0
	 *
	 * @param int $site_id The WP Ultimo site ID.
	 * @return true|\WP_Error True on success, WP_Error on failure.
	 */
	public function convert_demo_to_live(int $site_id) {

		$site = wu_get_site($site_id);

		if ( ! $site) {
			return new \WP_Error('site_not_found', __('Demo site not found.', 'ultimate-multisite'));
		}

		if ( ! $site->is_keep_until_live()) {
			return new \WP_Error('not_demo_site', __('This site is not a keep-until-live demo site.', 'ultimate-multisite'));
		}

		/**
		 * Fires before a keep-until-live demo site is converted to live.
		 *
		 * @since 2.5.0
		 *
		 * @param \WP_Ultimo\Models\Site $site The site being converted.
		 */
		do_action('wu_before_demo_site_converted', $site);

		// Convert site type from demo to customer-owned.
		$site->set_type(Site_Type::CUSTOMER_OWNED);

		// Clear demo-specific meta.
		$site->delete_meta(Site::META_DEMO_EXPIRES_AT);
		$site->delete_meta('wu_demo_expiring_notified');

		$saved = $site->save();

		if ( ! $saved) {
			return new \WP_Error('save_failed', __('Failed to activate the demo site. Please try again.', 'ultimate-multisite'));
		}

		wu_log_add(
			'demo-sites',
			sprintf(
				// translators: %d is the site ID.
				__('Demo site #%d converted to live (customer-owned).', 'ultimate-multisite'),
				$site_id
			)
		);

		/**
		 * Fires after a keep-until-live demo site has been successfully converted to live.
		 *
		 * @since 2.5.0
		 *
		 * @param \WP_Ultimo\Models\Site $site The site that was converted.
		 */
		do_action('wu_after_demo_site_converted', $site);

		return true;
	}
}
