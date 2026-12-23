<?php
/**
 * Ultimate Multisite class to hold current objects
 *
 * @package WP_Ultimo
 * @subpackage Current
 * @since 2.0.0
 */

namespace WP_Ultimo;

use WP_Ultimo\Database\Memberships\Membership_Status;

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Ultimate Multisite class to hold current objects
 *
 * @since 2.0.0
 */
class Current implements \WP_Ultimo\Interfaces\Singleton {

	use \WP_Ultimo\Traits\Singleton;

	/**
	 * The current site instance.
	 *
	 * @since 2.0.0
	 * @var \WP_Ultimo\Models\Site
	 */
	protected $site;

	/**
	 * The current customer instance.
	 *
	 * @since 2.0.0
	 * @var \WP_Ultimo\Models\Customer
	 */
	protected $customer;

	/**
	 * The current membership instance.
	 *
	 * @since 2.0.18
	 * @var \WP_Ultimo\Models\Membership
	 */
	protected $membership;

	/**
	 * Wether or not the site was set via request.
	 *
	 * @since 2.0.0
	 * @var boolean
	 */
	protected $site_set_via_request = false;

	/**
	 * Wether or not the customer was set via request.
	 *
	 * @since 2.0.0
	 * @var boolean
	 */
	protected $customer_set_via_request = false;

	/**
	 * Wether or not the membership was set via request.
	 *
	 * @since 2.0.18
	 * @var boolean
	 */
	protected $membership_set_via_request = false;

	/**
	 * Whether or not the current objects have been loaded.
	 *
	 * @since 2.5.3
	 * @var boolean
	 */
	protected $loaded = false;

	/**
	 * Called when the singleton is first initialized.
	 *
	 * @since 2.0.0
	 * @return void
	 */
	public function init(): void {
		/*
		 * Add rewrite rules
		 */
		add_action('init', [$this, 'add_rewrite_rules']);
		add_filter('query_vars', [$this, 'add_query_vars']);
		add_filter('request', [$this, 'preserve_static_front_page']);

		add_action('wu_after_save_settings', [$this, 'flush_rewrite_rules_on_update']);
		add_action('wu_core_update', [$this, 'flush_rewrite_rules_on_update']);

		/*
		 * Instantiate the currents.
		 */
		add_action('init', [$this, 'load_currents']);
		add_action('wp', [$this, 'load_currents']);
	}

	/**
	 * Flush rewrite rules to make sure any newly added ones get installed on update.
	 *
	 * @since 2.0.0
	 * @return void
	 */
	public function flush_rewrite_rules_on_update(): void {

		flush_rewrite_rules();
	}

	/**
	 * Adds a new rewrite rule to allow for pretty links.
	 *
	 * Managing a site would be done via /account/site/{$id}, for example.
	 *
	 * @since 2.0.0
	 * @return void
	 */
	public function add_rewrite_rules(): void {

		$site_url_param = self::param_key('site');

		add_rewrite_rule(
			"(.?.+?)/{$site_url_param}/([0-9a-zA-Z]+)/?$",
			'index.php?pagename=$matches[1]&site_hash=$matches[2]',
			'top'
		);

		if (is_subdomain_install() === false) {
			add_rewrite_rule(
				"blog/(.?.+?)/{$site_url_param}/([0-9a-zA-Z]+)/?$",
				'index.php?name=$matches[1]&site_hash=$matches[2]',
				'top'
			);
		}
	}

	/**
	 * Adds the necessary query vars to support pretty links.
	 *
	 * @since 2.0.0
	 *
	 * @param array $query_vars The WP_Query object.
	 * @return array
	 */
	public function add_query_vars($query_vars) {

		$query_vars[] = 'site_hash';
		$query_vars[] = 'products';
		$query_vars[] = 'duration';
		$query_vars[] = 'duration_unit';
		$query_vars[] = 'template_name';
		$query_vars[] = 'wu_preselected';

		return $query_vars;
	}

	/**
	 * Keep our checkout parameters from disqualifying WordPress's static front page.
	 *
	 * Public query variables are imported from GET and POST. WordPress only maps
	 * an otherwise unrouted request to page_on_front when its query contains a
	 * small allowlist of keys. Our parameters describe checkout state, not a
	 * different content route, and must remain available to the checkout.
	 *
	 * @param array $query_vars Parsed WordPress request variables.
	 * @return array
	 */
	public function preserve_static_front_page($query_vars) {

		if ('page' !== get_option('show_on_front') || ! get_option('page_on_front')) {
			return $query_vars;
		}

		$routing_vars = $query_vars;
		if (isset($routing_vars['pagename']) && '' === $routing_vars['pagename']) {
			unset($routing_vars['pagename']);
		}
		unset($routing_vars['embed']);

		$keys         = array_keys($routing_vars);
		$our_vars     = $this->add_query_vars([]);
		$allowed_keys = array_merge($our_vars, ['preview', 'page', 'paged', 'cpage']);
		if (! array_intersect($keys, $our_vars) || array_diff($keys, $allowed_keys)) {
			return $query_vars;
		}

		$query_vars['page_id'] = (int) get_option('page_on_front');
		// Match WordPress's handling of multipage static-front-page content.
		if (! empty($query_vars['paged'])) {
			$query_vars['page'] = $query_vars['paged'];
			// Keep paged until parse_query() has computed the is_paged flag.
		}

		return $query_vars;
	}

	/**
	 * List of URL keys to set the current objects.
	 *
	 * @since 2.0.0
	 * @param string $type The type of object to get.
	 * @return string
	 */
	public static function param_key($type = 'site') {

		$params = [
			'site'       => apply_filters('wu_current_get_site_param', 'site'),
			'customer'   => apply_filters('wu_current_get_customer_param', 'customer'),
			'membership' => apply_filters('wu_current_get_membership_param', 'membership'),
		];

		return wu_get_isset($params, $type, $type);
	}

	/**
	 * Returns the URL to manage a site/customer on the front-end or back end.
	 *
	 * @since 2.0.0
	 *
	 * @param int    $id The site ID.
	 * @param string $type The type. Can be either site or customer.
	 * @return string
	 */
	public static function get_manage_url($id, $type = 'site') {

		// Uses hash instead of the ID.
		$site_hash = \WP_Ultimo\Helpers\Hash::encode($id, $type);

		/**
		 * Allow developers to modify the manage site URL parameters.
		 *
		 * @since 2.0.9
		 *
		 * @param string $manage_site_url The manage site URL.
		 * @param int $id The site ID.
		 * @param string $site_hash The site hash.
		 * @return string The modified manage URL.
		 */
		return apply_filters("wu_current_{$type}_get_manage_url", self::get_context_url($id, $type), $id, $site_hash);
	}

	/**
	 * Returns the URL that selects a site/customer, before the manage URL filter.
	 *
	 * On the front-end this is the current page with the site/customer selected,
	 * so in-page selectors keep the customer where they are, whatever an
	 * integration does to get_manage_url(). In the admin it is the site's admin URL.
	 *
	 * @since 2.21.0
	 *
	 * @param int    $id The site ID.
	 * @param string $type The type. Can be either site or customer.
	 * @return string
	 */
	public static function get_context_url($id, $type = 'site') {

		// Uses hash instead of the ID.
		$site_hash = \WP_Ultimo\Helpers\Hash::encode($id, $type);

		if ( ! is_admin()) {
			$url_param = self::param_key($type);
			$remove    = 'site' === $type ? [$url_param, self::param_key('membership')] : [$url_param];
			$url       = remove_query_arg($remove, (string) wu_get_current_url());
			$parts     = wp_parse_url($url);
			$suffix    = empty($parts['query']) ? '' : '?' . $parts['query'];
			$fragment  = empty($parts['fragment']) ? '' : '#' . $parts['fragment'];
			$post      = get_post();

			// On combined account pages, land on the controls that actually changed.
			if ('site' === $type && $post) {
				if (has_shortcode($post->post_content, 'wu_current_site') || has_block('wp-ultimo/current-site', $post)) {
					$fragment = '#wu-site-' . $site_hash;
				} elseif (has_shortcode($post->post_content, 'wu_account_summary') || has_block('wp-ultimo/account-summary', $post)) {
					$fragment = '#wu-summary-' . $site_hash;
				}
			}

			/*
			 * Replace the trailing context in the path, not inside the query string.
			 * Site selection also clears membership context so the site's own
			 * membership is selected, rather than one left over from another site.
			 */
			$current_url = preg_replace('/[?#].*$/', '', $url);
			$current_url = preg_replace('/\/' . preg_quote($url_param, '/') . '\/[^\/]+\/?$/', '', $current_url);
			$current_url = rtrim($current_url, '/');

			$pretty_url = $current_url . '/' . $url_param . '/' . $site_hash . $suffix . $fragment;

			$plain_url = add_query_arg($url_param, $site_hash, preg_replace('/#.*$/', '', $url)) . $fragment;

			/*
			 * The pretty rewrite rule needs a page slug in front of the context, so
			 * on the home path (a static front page, or /?page_id=N) use the plain form.
			 */
			$home_path = untrailingslashit((string) wp_parse_url(home_url('/'), PHP_URL_PATH));
			$is_home   = untrailingslashit((string) ($parts['path'] ?? '')) === $home_path;

			$context_url = get_option('permalink_structure') && ! $is_home ? $pretty_url : $plain_url;
		} else {
			$context_url = get_admin_url($id);
		}

		return $context_url;
	}

	/**
	 * Loads the current site and makes it available.
	 *
	 * @since 2.0.0
	 * @return void
	 */
	public function load_currents(): void {

		$this->loaded = true;

		// On the wp hook, only re-run if we're on the frontend
		// (query var overrides from pretty URLs only work there).
		// On admin or AJAX, the init run already set everything.
		if (did_action('init') && $this->site && (is_admin() || wp_doing_ajax())) {
			return;
		}

		// Never retain an earlier context when a later URL override is rejected.
		$this->site                       = false;
		$this->customer                   = false;
		$this->membership                 = false;
		$this->site_set_via_request       = false;
		$this->customer_set_via_request   = false;
		$this->membership_set_via_request = false;
		$site_set_via_request             = false;
		$customer_set_via_request         = false;
		$membership_set_via_request       = false;

		/*
		 * `get_query_var()` reads from the global `$wp_query`, which
		 * WordPress only populates during `parse_query` (just before
		 * `wp` fires). The lazy-load entry path added in PR #1118 can
		 * call `load_currents()` from `Site::is_customer_allowed()` /
		 * `Membership::is_customer_allowed()` while still on
		 * `plugins_loaded` — for example when the wu-ajax pipeline
		 * (`Light_Ajax::process_light_ajax`) dispatches
		 * `wu_ajax_wu_switch_template` at `plugins_loaded` priority 20
		 * and the handler reads `is_customer_allowed()`. At that point
		 * `$wp_query` is still null and `get_query_var()` fatals with
		 * `Call to a member function get() on null` on PHP 8+, which
		 * crashes the AJAX handler with a 500 — surfacing in the
		 * customer-panel template-switching UI as a generic
		 * "A network error occurred. Please check your connection and
		 * try again." banner.
		 *
		 * Skip the pretty-URL hash overrides when we know the query
		 * cannot have been parsed yet. The wu-ajax pipeline is a flat
		 * `?wu-ajax=1` POST with no rewrite-driven `site_hash` /
		 * `membership_hash` query vars, so there is nothing to lose
		 * by skipping them here. Frontend pretty-URL requests still
		 * hit `load_currents()` via the `wp` action where `$wp_query`
		 * is populated and these reads succeed normally.
		 */
		$query_vars_ready = did_action('parse_query') && isset($GLOBALS['wp_query']) && $GLOBALS['wp_query'] instanceof \WP_Query;

		$site = false;

		/**
		 * On the front-end, we need to check for url overrides.
		 */
		if ( ! is_admin()) {
			/*
			 * By default, we'll use the `site` parameter.
			 */
			$site_url_param = self::param_key('site');

			$site_hash_default = $query_vars_ready ? get_query_var('site_hash') : '';

			$site_hash = wu_request($site_url_param, $site_hash_default);

			if ($site_hash) {
				if ( ! is_string($site_hash)) {
					return;
				}

				$site = wu_get_site_by_hash($site_hash);

				if ( ! $this->can_access_context($site)) {
					return;
				}

				$site_set_via_request = true;
			}
		} else {
			$site = wu_get_current_site();
		}

		$customer = wu_get_current_customer();

		/**
		 * On the front-end, we need to check for url overrides.
		 */
		if ( ! is_admin()) {
			/*
			 * By default, we'll use the `site` parameter.
			 */
			$customer_url_param = self::param_key('customer');

			$customer_id = wu_request($customer_url_param, 0);

			if ($customer_id) {
				if ( ! is_scalar($customer_id) || ! ctype_digit((string) $customer_id)) {
					return;
				}

				$customer = wu_get_customer($customer_id);

				if ( ! $this->can_access_context($customer)) {
					return;
				}

				$customer_set_via_request = true;
			}
		}

		$membership = false;

		/*
		 * By default, we'll use the `membership` parameter.
		 */
		$membership_url_param = self::param_key('membership');

		$membership_hash_default = $query_vars_ready ? get_query_var('membership_hash') : '';

		$membership_hash = wu_request($membership_url_param, $membership_hash_default);

		if ($membership_hash) {
			if ( ! is_string($membership_hash)) {
				return;
			}

			$membership = wu_get_membership_by_hash($membership_hash);

			if ( ! $this->can_access_context($membership)) {
				return;
			}

			$membership_set_via_request = true;
		} elseif ($site) {
			$membership = $site->get_membership();
		}

		if ($customer && ! $membership) {
			$membership = $this->get_default_membership((array) $customer->get_memberships());
		}

		if ($membership && ! $this->can_access_context($membership)) {
			return;
		}

		$this->site_set_via_request       = $site_set_via_request;
		$this->customer_set_via_request   = $customer_set_via_request;
		$this->membership_set_via_request = $membership_set_via_request;

		$this->set_site($site);
		$this->set_customer($customer);
		$this->set_membership($membership);
	}

	/**
	 * Picks the membership to use when nothing selects one.
	 *
	 * Prefers an active or trialing membership that has a plan, so a pending
	 * add-on membership does not hide the customer's real plan. Falls back to
	 * the first membership so customers with only pending, cancelled or expired
	 * memberships still get one.
	 *
	 * @since n.e.x.t
	 *
	 * @param \WP_Ultimo\Models\Membership[] $memberships The customer memberships.
	 * @return \WP_Ultimo\Models\Membership|false
	 */
	protected function get_default_membership(array $memberships) {

		foreach ($memberships as $candidate) {
			if ($candidate->get_plan_id() && in_array($candidate->get_status(), [Membership_Status::ACTIVE, Membership_Status::TRIALING], true)) {
				return $candidate;
			}
		}

		return wu_get_isset($memberships, 0, false);
	}

	/**
	 * Authorizes account context against the authenticated user, never URL state.
	 *
	 * Hashes select objects; they are not access credentials. Pass an explicit
	 * customer ID to the model checks to avoid resolving this singleton again.
	 *
	 * @param \WP_Ultimo\Models\Customer|\WP_Ultimo\Models\Site|\WP_Ultimo\Models\Membership|false $context Requested object.
	 * @return bool
	 */
	private function can_access_context($context): bool {

		if ( ! $context || ! is_user_logged_in()) {
			return false;
		}

		if (current_user_can('manage_network')) {
			return true;
		}

		if ($context instanceof \WP_Ultimo\Models\Customer) {
			return (int) $context->get_user_id() === get_current_user_id();
		}

		$customer = wu_get_current_customer();

		return $customer && $context->is_customer_allowed($customer->get_id());
	}

	/**
	 * Get the current site instance.
	 *
	 * @since 2.0.0
	 * @return \WP_Ultimo\Models\Site
	 */
	public function get_site() {

		if ( ! $this->loaded && null === $this->site) {
			$this->load_currents();
		}

		return $this->site;
	}

	/**
	 * Set the current site instance.
	 *
	 * @since 2.0.0
	 * @param \WP_Ultimo\Models\Site $site The current site instance.
	 * @return void
	 */
	public function set_site($site): void {

		/**
		 * Allow developers to modify the default behavior and set
		 * the current site differently.
		 *
		 * @since 2.0.9
		 *
		 * @param \WP_Ultimo\Models\Site $site The current site to set.
		 * @param self $current The Current class instance.
		 * @return \WP_Ultimo\Models\Site
		 */
		$site = apply_filters('wu_current_set_site', $site, $this);

		$this->site = $site;
	}

	/**
	 * Get wether or not the site was set via request.
	 *
	 * @since 2.0.0
	 * @return boolean
	 */
	public function is_site_set_via_request() {

		return $this->site_set_via_request;
	}

	/**
	 * Get the current customer instance.
	 *
	 * @since 2.0.0
	 * @return \WP_Ultimo\Models\Customer
	 */
	public function get_customer() {

		if ( ! $this->loaded && null === $this->customer) {
			$this->load_currents();
		}

		return $this->customer;
	}

	/**
	 * Set the current customer instance.
	 *
	 * @since 2.0.0
	 * @param \WP_Ultimo\Models\Customer $customer The current customer instance.
	 * @return void
	 */
	public function set_customer($customer): void {

		/**
		 * Allow developers to modify the default behavior and set
		 * the current customer differently.
		 *
		 * @since 2.0.9
		 *
		 * @param \WP_Ultimo\Models\Customer $customer The current customer to set.
		 * @param self $current The Current class instance.
		 * @return \WP_Ultimo\Models\Customer
		 */
		$customer = apply_filters('wu_current_set_customer', $customer, $this);

		$this->customer = $customer;
	}

	/**
	 * Get the current membership instance.
	 *
	 * @since 2.0.18
	 * @return \WP_Ultimo\Models\Membership
	 */
	public function get_membership() {

		if ( ! $this->loaded && null === $this->membership) {
			$this->load_currents();
		}

		return $this->membership;
	}

	/**
	 * Set the current membership instance.
	 *
	 * @since 2.0.18
	 * @param \WP_Ultimo\Models\Membership $membership The current membership instance.
	 * @return void
	 */
	public function set_membership($membership): void {

		/**
		 * Allow developers to modify the default behavior and set
		 * the current membership differently.
		 *
		 * @since 2.0.18
		 *
		 * @param \WP_Ultimo\Models\Membership $membership The current membership to set.
		 * @param self $current The Current class instance.
		 * @return \WP_Ultimo\Models\Membership
		 */
		$membership = apply_filters('wu_current_set_membership', $membership, $this);

		$this->membership = $membership;
	}

	/**
	 * Get wether or not the membership was set via request.
	 *
	 * @since 2.0.18
	 * @return boolean
	 */
	public function is_membership_set_via_request() {

		return $this->membership_set_via_request;
	}
}
