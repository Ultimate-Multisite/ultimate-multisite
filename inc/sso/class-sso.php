<?php
/**
 * Handles Single Sign-On.
 *
 * This implementation tries to be detached
 * from the domain mapping and to be as flexible
 * as possible, in order to properly work with
 * WordPress native domain mapping, as well as
 * our Domain Mapping implementation.
 *
 * @package WP_Ultimo
 * @subpackage SSO
 * @since 2.0.11
 */

namespace WP_Ultimo\SSO;

use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use WP_Ultimo\Helpers\Hash;
use WP_Ultimo\SSO\Jasny\Server\Server;
use WP_Ultimo\SSO\Jasny\Server\ServerException;
use WP_Ultimo\SSO\Jasny\Server\BrokerException;
use WP_Ultimo\SSO\Jasny\Broker\NotAttachedException;
use Nyholm\Psr7\Factory\Psr17Factory;
use WP_Ultimo\SSO\Exception\SSO_Exception;
use WP_Ultimo\SSO\Exception\SSO_Session_Exception;

defined('ABSPATH') || exit;

/**
 * Handles Sign-sign on.
 *
 * @since 2.0.11
 */
class SSO {

	use \WP_Ultimo\Traits\Singleton;

	const LOG_FILE_NAME = 'sso';

	/**
	 * Case-insensitive user-agent pattern for crawlers and link-preview fetchers.
	 *
	 * Shared by PHP (PCRE) and sso.js (JavaScript RegExp), so it must stay in
	 * syntax both engines accept. `(?:^|[^u])bot` matches Applebot, Googlebot,
	 * GPTBot and similar while leaving the "Cubot" phone brand alone. Headless
	 * browsers are deliberately not listed: automated QA relies on SSO.
	 *
	 * @since 2.19.0
	 * @var string
	 */
	const CRAWLER_USER_AGENT_PATTERN = '(?:^|[^u])bot|crawl|spider|slurp|facebookexternalhit|meta-externalagent|meta-webindexer|mediapartners-google|google-inspectiontool|chrome-lighthouse|bingpreview';

	/**
	 * The logger class to be used.
	 *
	 * @since 2.0.11
	 * @var \WP_Ultimo\Logger
	 */
	protected $logger;

	/**
	 * The broker to be used on the SSO flow.
	 *
	 * @var mixed
	 */
	protected $broker;

	/**
	 * The target of the SSO user id.
	 *
	 * @since 2.0.11
	 * @var int|null
	 */
	protected $target_user_id;

	/**
	 * Instantiate the necessary hooks.
	 *
	 * @since 2.0.11
	 * @return void
	 */
	public function init(): void {
		$this->is_enabled() && $this->startup();
	}

	/**
	 * Returns the status of SSO.
	 *
	 * @since 2.0.11
	 * @return boolean
	 */
	public function is_enabled() {

		$enabled = $this->get_setting('enable_sso');

		if (has_filter('mercator.sso.enabled')) {
			$enabled = apply_filters_deprecated('mercator.sso.enabled', $enabled, '2.0.0', 'wu_sso_enabled');
		}

		/**
		 * Enable/disable cross-domain single-sign-on capability.
		 *
		 * Filter this value to turn single-sign-on off completely, or conditionally
		 * enable it instead.
		 *
		 * @since 2.0.11
		 * @param bool $enabled Should SSO be enabled? True for on, false-ish for off.
		 * @return bool If SSO is enabled or not.
		 */
		return (bool) apply_filters('wu_sso_enabled', $enabled);
	}

	/**
	 * Encode a given string.
	 *
	 * @since 2.0.11
	 *
	 * @param string $content The content to be encoded.
	 * @param string $salt The salt string to be used.
	 * @return string The hashed content.
	 */
	public function encode($content, $salt) {
		return Hash::encode($content, $salt);
	}

	/**
	 * Decode a given string.
	 *
	 * @since 2.0.11
	 *
	 * @param string $hash Hashed content to be decoded.
	 * @param string $salt The salt string to be used.
	 * @return string|int The original content.
	 */
	public function decode($hash, $salt) {
		return Hash::decode($hash, $salt);
	}

	/**
	 * Get the current url.
	 *
	 * @since 2.0.11
	 * @return string
	 */
	public function get_current_url() {
		return wu_get_current_url();
	}

	/**
	 * Returns the content of a key inside the $_REQUEST array.
	 *
	 * @param string $key The key to retrieve.
	 * @param mixed  $default_content The default content.
	 *
	 * @return mixed
	 */
	public function input($key, $default_content = false) {
		/*
		 * URL parameters must not go through sanitize_text_field() (used by
		 * wu_request()), which strips every percent-encoded octet (%d8%b2…).
		 * That turned non-Latin return URLs such as /%d8%b2%d9%8a%d8%aa/ into
		 * /----/ on a visitor's first SSO round trip and ended on a 404.
		 * esc_url_raw() keeps valid percent-encoding and multibyte characters
		 * while still rejecting unsafe protocols.
		 */
		if (in_array($key, ['return_url', 'redirect_to'], true)) {
			// phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by esc_url_raw() below.
			$raw = isset($_REQUEST[ $key ]) ? wp_unslash($_REQUEST[ $key ]) : null;

			if (is_string($raw)) {
				return esc_url_raw($raw);
			}

			return $default_content;
		}

		$value = wu_request($key, $default_content);

		return is_array($value) ? $default_content : $value;
	}

	/**
	 * Returns the content of an array key, if it exists.
	 *
	 * @param array  $array_checked The array to check.
	 * @param string $key The key to test and return.
	 * @param mixed  $default_value The default content to return.
	 *
	 * @return mixed
	 */
	public function get_isset($array_checked, $key, $default_value = false) {
		return wu_get_isset($array_checked, $key, $default_value);
	}

	/**
	 * Get settings and preferences.
	 *
	 * @since 2.0.11
	 *
	 * @param string $key The setting to retrieve.
	 * @param mixed  $default_value The default value to return, if no setting is found.
	 * @return mixed
	 */
	public function get_setting($key, $default_value = false) {
		return wu_get_setting($key, $default_value);
	}

	/**
	 * Startup the SSO hooks and filters.
	 *
	 * @since 2.0.11
	 * @return void
	 */
	public function startup(): void {

		/**
		 * Loads the modified auth functions we need
		 * in order to make SSO work.
		 */
		require_once wu_path('inc/sso/auth-functions.php');

		/**
		 * Modifying default WordPress behavior.
		 *
		 * The filters below make some changes to WordPress
		 * default behaviors that allows us to make SSO work.
		 *
		 * Force the login in cookie to be secure, even if the
		 * url does is not https on the database, as WordPress does.
		 *
		 * Uses the modified version of the auth_redirect function
		 * to prevent the redirect if we are in the middle of a SSO
		 * authentication flow.
		 *
		 * @see https://developer.wordpress.org/reference/functions/auth_redirect/
		 * @see https://developer.wordpress.org/reference/functions/wp_set_auth_cookie/
		 */
		add_filter('secure_logged_in_cookie', [$this, 'force_secure_login_cookie']);

		add_filter('wu_auth_redirect', [$this, 'handle_auth_redirect']);

		/**
		 * Install the SSO listeners for the Server and the Broker.
		 *
		 * For SSO to work we rely on two major components, the SSO
		 * Server, which is usually the main site, and the broker,
		 * which is the target site.
		 *
		 * We add a listener to plugins loaded, where we can
		 * hook into to deal with the specifics.
		 *
		 * Then, we need to hook WordPress's default send_origin_headers
		 * into de the custom listener.
		 *
		 * @see https://developer.wordpress.org/reference/functions/send_origin_headers/
		 * @see https://developer.wordpress.org/reference/hooks/allowed_http_origins/
		 */
		add_action('wu_sso_handle', 'wu_no_cache');

		add_filter('wu_sso_handle', 'send_origin_headers', 10, 0);

		add_action('plugins_loaded', [$this, 'handle_requests'], 0);

		// Register both server and broker handlers.
		// The handle_requests() method will route to the correct one based on is_main_site().
		add_action('wu_sso_handle_sso_grant', [$this, 'handle_server']);

		add_action('wu_sso_handle_sso', [$this, 'handle_broker'], 20);

		add_action('wu_sso_handle_sso_logout_grant', [$this, 'handle_server_logout']);

		add_action('wu_sso_handle_sso_logout', [$this, 'handle_broker_logout']);

		add_filter('logout_redirect', [$this, 'handle_logout_redirect'], 10, 3);

		add_action('wp_login', [$this, 'clear_sso_denied_cookie'], 10, 0);

		add_filter('allowed_http_origins', [$this, 'add_additional_origins']);

		/*
		 * Domain_Mapping registers the network-owned redirect-host allow-list used
		 * by wp_safe_redirect(). SSO grant requests can run in contexts where domain
		 * mapping has not otherwise been instantiated, so load the singleton here
		 * instead of duplicating its redirect-host logic.
		 */
		if (class_exists('\WP_Ultimo\Domain_Mapping')) {
			\WP_Ultimo\Domain_Mapping::get_instance();
		}

		/**
		 * Authorize a user via a bearer, and converts it into a regular cookie
		 * authenticated user
		 *
		 * When the first connection happens after the flow finishes,
		 * we use the authentication bearer to determine the user.
		 *
		 * After that, we create a regular auth cookie and remove
		 * the other signs of the session.
		 *
		 * @see https://developer.wordpress.org/reference/hooks/determine_current_user/
		 */
		add_filter('determine_current_user', [$this, 'determine_current_user'], 90);

		add_action('init', [$this, 'handle_cookie_less_sso_token'], 4);

		add_action('init', [$this, 'handle_main_site_sso_logout_return'], 5);

		add_action('init', [$this, 'convert_bearer_into_auth_cookies']);

		add_filter('removable_query_args', [$this, 'add_sso_removable_query_args']);

		// Handle redirect after login to send user back to subsite.
		add_filter('login_redirect', [$this, 'handle_login_redirect'], 20, 3);
		add_filter('woocommerce_login_redirect', [$this, 'handle_woocommerce_login_redirect'], 20, 2);

		// Modify login form's hidden redirect_to field to point to subsite.
		add_filter('login_form_defaults', [$this, 'modify_login_form_defaults']);

		// If user is already logged in and visiting login page with SSO params, redirect to subsite.
		add_action('login_init', [$this, 'handle_already_logged_in_on_login_page']);

		// Custom login pages (e.g. /login/) do not fire login_init.
		add_action('template_redirect', [$this, 'handle_already_logged_in_on_login_page'], 1);

		/**
		 * Adds the SSO scripts to the head of the front-end
		 * and the login page to try to perform a SSO flow.
		 *
		 * @see assets/js/sso.js
		 */
		add_action('wp_head', [$this, 'enqueue_script']);

		add_action('login_head', [$this, 'enqueue_script']);

		/*
		 * GlotPress uses its own template system with gp_head()/gp_footer()
		 * instead of wp_head()/wp_footer(). Without this hook the SSO script
		 * never loads on GlotPress pages, breaking cross-domain login for
		 * translation sites.
		 *
		 * Registration is deferred to plugins_loaded so we can check whether
		 * GlotPress is actually active before adding the hook.
		 */
		add_action(
			'plugins_loaded',
			function (): void {

				if (defined('GP_VERSION')) {
					add_action('gp_head', [$this, 'enqueue_script']);
				}
			}
			);

		/**
		 * Allow plugin developers to add additional hooks, if needed.
		 *
		 * This needs to be delayed until the init as SSO is something that runs on sunrise.
		 *
		 * @param self $sso The SSO class.
		 * @since 2.0.0
		 */
		do_action('wu_sso_loaded', $this);

		/*
		 * Schedule another loaded hook to be triggered
		 * on init, so later functionality can also hook into it.
		 */
		add_action('init', [$this, 'loaded_on_init']);
	}

	/**
	 * Late loaded hook, triggered on init.
	 *
	 * @since 2.0.0
	 * @return void
	 */
	public function loaded_on_init(): void {
		do_action('wu_sso_loaded_on_init', $this);
	}

	/**
	 * Changes the default WordPress requirements for setting the logged in cookie
	 * as secure.
	 *
	 * @see https://developer.wordpress.org/reference/hooks/secure_logged_in_cookie/
	 *
	 * @since 2.0.11
	 * @return boolean
	 */
	public function force_secure_login_cookie() {
		return is_ssl();
	}

	/**
	 * Bypasses the auth redirect on the wp-admin side of things.
	 *
	 * When SSO reaches a wp-admin url, it gets redirected to
	 * the login page before the flow can be concluded.
	 * Here we need to hook in and prevent the login redirect
	 * from happening.
	 *
	 * @since 2.0.11
	 * @return null|true
	 */
	public function handle_auth_redirect() {

		global $pagenow;

		$broker = $this->get_broker();

		if ($broker->is_must_redirect_call()) {
			return null;
		}

		$sso_path = $this->get_url_path();

		/**
		 * If we are performing a SSO flow already
		 * we don't need to do anything, but we
		 * need to return true to short-circuit
		 * the auth redirect function and prevent the
		 * login redirect.
		 */
		if ($this->input($sso_path) && $this->input($sso_path) !== 'done') {
			return true;
		}

		/*
		 * A request that already carries a cookie-less SSO token must not kick
		 * off a new SSO round-trip: handle_cookie_less_sso_token() (init:4) is
		 * about to consume it and set the auth cookies. Without this
		 * short-circuit, wp-admin URLs like customize.php?wu_sso_token=... are
		 * redirected to the main /login/ BEFORE consumption, the main site mints
		 * yet another token and the browser loops forever between customize.php
		 * and /login/ (~2 rounds/sec observed in production access logs). This
		 * mirrors the $sso_path short-circuit right above.
		 */
		$wu_sso_token = $this->input('wu_sso_token', '');

		if (is_string($wu_sso_token) && ! empty($wu_sso_token)) {
			return true;
		}

		$should_skip_redirect = $this->get_isset($_COOKIE, 'wu_sso_denied', false);

		if ( ! $should_skip_redirect) {
			$should_skip_redirect = $this->should_skip_redirect_due_to_loop();
		}

		/**
		 * If we are on the wp-admin, we check for four criteria
		 * to decide if we need to try to perform a SSO redirect
		 * or not:
		 *
		 * 1. If the current site is the network's main site (the SSO server);
		 * 2. If the current domain is the same domain as the main site's;
		 * 3. If the user is logged in or not;
		 * 4. If we should skip the redirect, based on previous attempts.
		 *
		 * The main site is the SSO server, so it can never be a broker for
		 * itself. A main site served from a mapped domain (stored domain
		 * differs from the request host) fails the same-domain check, and
		 * would otherwise redirect to itself: the request is then routed to
		 * the server handler, which denies SSO and bounces the visitor to
		 * `?sso_verify=invalid`, leaving a blank page instead of the login form.
		 */
		if ( ! is_main_site() && ! wu_is_same_domain() && ! is_user_logged_in() && ! $should_skip_redirect) {
			nocache_headers();

			$redirect_after = 'index.php' === $pagenow ? '' : $this->get_current_url();

			$redirect_url = add_query_arg(
				[
					$sso_path     => 'login',
					'return_url'  => home_url(),
					'redirect_to' => $redirect_after ?: admin_url(),
				],
				wp_login_url()
			);

			wp_safe_redirect($redirect_url);

			exit;
		}

		/**
		 * Fix the redirect URL, just to be sure
		 * removing the sso parameter.
		 *
		 * @since 2.0.11
		 */
		$_SERVER['REQUEST_URI'] = str_replace(
			'https://a.com/',
			'',
			remove_query_arg('sso', 'https://a.com/' . wp_unslash($_SERVER['REQUEST_URI'] ?? '')) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		);
		return null;
	}

	/**
	 * Detect repeated SSO redirects and temporarily fall back to wp-login.php.
	 *
	 * Mapped-domain admin requests can get caught in a broker/server redirect
	 * loop when the target session cannot be attached (for example inside an
	 * iframe with blocked third-party cookies). Count redirect attempts in a
	 * short-lived cookie and stop initiating SSO once the threshold is reached;
	 * WordPress then renders the normal login form instead of looping forever.
	 *
	 * @since 2.0.11
	 * @return bool True when the SSO redirect should be skipped.
	 */
	private function should_skip_redirect_due_to_loop(): bool {

		$threshold = (int) apply_filters('wu_sso_redirect_loop_threshold', 3);
		$window    = (int) apply_filters('wu_sso_redirect_loop_window', 120);

		if ($threshold < 1 || $window < 1 || ! $this->is_sso_loop_request()) {
			return false;
		}

		$now     = time();
		$raw     = sanitize_text_field(wp_unslash($_COOKIE['wu_sso_redirect_attempts'] ?? ''));
		$parts   = array_map('absint', explode(':', $raw));
		$count   = $parts[0] ?? 0;
		$started = $parts[1] ?? 0;

		if ( ! $started || ($now - $started) > $window) {
			$count   = 0;
			$started = $now;
		}

		++$count;

		$value = sprintf('%d:%d', $count, $started);

		if ( ! headers_sent()) {
			setcookie('wu_sso_redirect_attempts', $value, $now + $window, COOKIEPATH, COOKIE_DOMAIN);
		}

		$_COOKIE['wu_sso_redirect_attempts'] = $value;

		return $count >= $threshold;
	}

	/**
	 * Check if the current request looks like an SSO loop hop.
	 *
	 * Plain logged-out visits to protected URLs can call auth_redirect()
	 * repeatedly without ever entering the SSO flow. Only requests carrying an
	 * SSO fingerprint should consume the redirect-loop budget.
	 *
	 * @since 2.0.11
	 * @return bool True when the request carries an SSO fingerprint.
	 */
	private function is_sso_loop_request(): bool {

		if ($this->input('wu_sso_token') || 'login' === $this->input('sso') || $this->input('return_url') || $this->input('_jsonp')) {
			return true;
		}

		$referer = wp_get_referer();

		if ( ! $referer) {
			return false;
		}

		$referer_path = (string) wp_parse_url($referer, PHP_URL_PATH);
		$sso_path     = '/' . ltrim($this->get_url_path(), '/');

		return 0 === strpos($referer_path, $sso_path);
	}

	/**
	 * Listens for SSO requests and route them to the correct handler.
	 *
	 * @since 2.0.11
	 * @return void
	 */
	public function handle_requests(): void {

		$action = $this->get_sso_action();

		if ( ! $action) {
			return;
		}

		/*
		 * A broker request that carries a token is the return leg of a
		 * handshake the server already completed. Leave it for
		 * handle_cookie_less_sso_token() on `init`; starting another
		 * handshake here would bounce between both sites forever.
		 */
		if ( ! is_main_site() && is_string($this->input('wu_sso_token', '')) && '' !== $this->input('wu_sso_token', '')) {
			return;
		}

		header('Access-Control-Allow-Headers: Content-Type');

		remove_filter('determine_current_user', [$this, 'determine_current_user'], 90);

		status_header(200);

		$return_type = wp_is_jsonp_request() ? 'jsonp' : 'redirect';

		$action = (string) preg_replace('/-grant\/?$/', '', $action);

		$action = str_replace($this->get_url_path(), 'sso', $action);

		$action = trim(wu_replace_dashes($action), '/');

		do_action('wu_sso_handle', $action, $return_type, $this);

		// Route to server or broker based on whether this is the main site.
		// Main site acts as SSO server; subsites act as brokers.
		if ( is_main_site() ) {
			do_action("wu_sso_handle_{$action}_grant", $return_type, $this);
		} else {
			do_action("wu_sso_handle_{$action}", $return_type, $this);
		}
	}

	/**
	 * Handles the SSO server side of the auth protocol.
	 *
	 * @since 2.0.11
	 *
	 * @param string $response_type Redirect or jsonp.
	 * @return void
	 */
	public function handle_server($response_type = 'redirect'): void {

		nocache_headers();

		$server = $this->get_server();

		// If user is already logged in on the main site, handle the SSO flow differently.
		// They don't need to go through the broker attach flow - just redirect back with credentials.
		if ( is_user_logged_in() ) {
			$this->handle_main_site_logged_in_user($response_type);
			return;
		}

		// If user is not logged in, we need to show the login page.
		// The SSO script is already enqueued via wp_head/login_head hooks on broker sites,
		// but not on the main site. We need to manually handle the redirect back
		// after login by modifying the login form's redirect_to field.

		if ('jsonp' === $response_type) {
			header('Content-Type: application/javascript; charset=utf-8');

			printf(
				'wu.sso(%s, %d);',
				wp_json_encode(
					[
						'code'       => 200,
						'verify'     => 'login-required',
						'return_url' => $this->input('return_url', ''),
					]
					),
				200
			);

			status_header(200);
			exit;
		}

		/*
		 * Not logged in on the main site. Anonymous visitors must not
		 * be forced through wp-login.php — the broker page they came
		 * from may be intentionally anonymous (free-checkout, landing
		 * pages, public marketing pages, etc.). The earlier "Just let
		 * WordPress show the login page - don't exit" comment that used
		 * to live here predated the must-redirect flow #1309 enabled
		 * and was incorrect: /sso-grant is not wp-login.php, so falling
		 * through has WordPress render its 404 template instead.
		 *
		 * Re-use the existing denial-signalling pattern already
		 * implemented in handle_broker() (see the `'invalid' ===
		 * $verify_code` branch a few hundred lines below): redirect
		 * back to the broker's /sso URL with sso_verify=invalid
		 * appended. handle_broker() recognises the signal, sets
		 * wu_sso_denied=1 on the broker domain for 5 minutes, and
		 * redirects the user to their original return_url. sso.js
		 * then sees the cookie (assets/js/sso.js:22) and skips the
		 * JSONP probe entirely, so the user browses anonymously
		 * without further SSO disruption.
		 *
		 * If the broker URL is missing (malformed grant request) we
		 * just exit; the request was malformed so an empty response
		 * is preferable to either a 404 or a forced login.
		 *
		 * The exception is a bounced denial (`?sso_verify=...` without a
		 * `return_url`) landing on this site: the visitor was sent here by a
		 * denial that nothing on this site can consume, so an empty response
		 * is a blank page. Send them to the regular login form instead,
		 * preserving an admin `redirect_to` target.
		 */
		$broker_url = $this->input('return_url', '');

		if (empty($broker_url)) {
			if ('' !== (string) $this->input('sso_verify', '')) {
				$bounced_redirect_to = (string) $this->input('redirect_to', '');

				if ('' === $bounced_redirect_to || ! $this->is_admin_redirect_url($bounced_redirect_to)) {
					$bounced_redirect_to = '';
				}

				wp_safe_redirect(wp_login_url($bounced_redirect_to), 302, 'WP-Ultimo-SSO');
			}

			exit;
		}

		$this->redirect_with_sso_denial($broker_url);
	}

	/**
	 * Sends the visitor back to the broker with the SSO denial signal.
	 *
	 * The broker sets the `wu_sso_denied` cookie and returns the visitor to
	 * the original page, so sso.js does not restart the SSO round trip.
	 *
	 * @since 2.19.0
	 *
	 * @param string $broker_url Broker URL to return to.
	 * @return void
	 */
	private function redirect_with_sso_denial(string $broker_url): void {
		/*
		 * Nothing on the SSO server consumes a denial. When the "broker" is
		 * this host (the main site served from a mapped domain, or a bounced
		 * denial landing back here), the redirect would be handled as a fresh
		 * server request and loop /sso <-> ?sso_verify=invalid forever (#2195).
		 * End the round trip here instead.
		 */
		if ($this->is_current_host_url($broker_url)) {
			$this->finish_local_sso_denial($broker_url);
		}

		$denial_args = [
			'sso_verify' => 'invalid',
		];

		$redirect_to = $this->input('redirect_to', '');

		if ( ! empty($redirect_to) && $this->is_admin_redirect_url($redirect_to)) {
			$denial_args['redirect_to'] = $redirect_to;
		}

		$denial_url = add_query_arg($denial_args, $broker_url);

		wp_safe_redirect($denial_url, 303, 'WP-Ultimo-SSO');
		exit;
	}

	/**
	 * Handle SSO request when user is already logged in on main site.
	 *
	 * @since 2.0.11
	 *
	 * @param string $response_type Redirect or jsonp.
	 * @return void
	 */
	private function handle_main_site_logged_in_user($response_type): void {

		$return_url  = $this->get_sso_return_url(get_home_url());
		$redirect_to = $this->get_sso_redirect_to($return_url);

		// If user is logged in, redirect back to the subsite with verification.
		$verification_code = wp_create_nonce('wu_sso_' . get_current_user_id());

		if ('jsonp' === $response_type) {
			header('Content-Type: application/javascript; charset=utf-8');

			printf(
				'wu.sso(%s, %d);',
				wp_json_encode(
					[
						'code'       => 200,
						'verify'     => $verification_code,
						'return_url' => $return_url,
					]
					),
				200
			);

			status_header(200);
			exit;
		}

		$url = $this->add_cookie_less_sso_token($return_url, get_current_user_id());

		/*
		 * No token was attached to a cross-domain target: the SSO policy
		 * refused this user on that host. A network admin heading to a customer
		 * dashboard is sent to the same dashboard on the network address, where
		 * the policy allows SSO. Otherwise deny like an anonymous visitor so
		 * the broker stops retrying, instead of looping back here.
		 */
		if ($url === $return_url && $this->is_cross_domain_url($return_url)) {
			$fallback_url = $this->get_network_address_admin_sso_url($redirect_to, get_current_user_id());

			if ('' !== $fallback_url) {
				wp_safe_redirect($fallback_url, 303, 'WP-Ultimo-SSO');
				exit;
			}

			$this->redirect_with_sso_denial((string) ($this->input('return_url', '') ?: $return_url));
		}

		$url = add_query_arg('redirect_to', $redirect_to, $url);

		wp_safe_redirect($url, 303, 'WP-Ultimo-SSO');
		exit;
	}

	/**
	 * Add a broker logout token to customer-site logout redirects.
	 *
	 * Customer-site logouts must also clear the main SSO server session. We keep
	 * the browser on the customer site, add a short-lived logout token to the
	 * redirect URL, and let the logged-out page call the main-site SSO logout
	 * endpoint in the background.
	 *
	 * @since 2.0.11
	 *
	 * @param string   $redirect_to The requested logout redirect URL.
	 * @param string   $requested_redirect_to The raw requested redirect URL.
	 * @param \WP_User $user The user being logged out.
	 * @return string
	 */
	public function handle_logout_redirect($redirect_to, $requested_redirect_to, $user) {

		if ( ! $user instanceof \WP_User || empty($user->ID)) {
			return $redirect_to;
		}

		if (is_main_site()) {
			/*
			 * The main site can be reached on several hosts (network domain and
			 * mapped domain), each holding its own session. Carry a logout token
			 * so the other host clears its session instead of re-issuing an SSO
			 * token that signs the user straight back in. See
			 * handle_main_site_sso_logout_return().
			 */
			if (empty($redirect_to)) {
				$redirect_to = wp_login_url();
			}

			return add_query_arg(
				[
					'loggedout'           => 'true',
					'wu_sso_logout'       => '1',
					'wu_sso_logout_token' => $this->generate_sso_logout_token((int) $user->ID),
				],
				$redirect_to
			);
		}

		$this->set_sso_denied_cookie();

		if (empty($redirect_to) || $this->is_admin_redirect_url($redirect_to)) {
			$redirect_to = home_url('/');
		}

		return add_query_arg(
			[
				'loggedout'           => 'true',
				'wu_sso_logout'       => '1',
				'wu_sso_logout_token' => $this->generate_sso_logout_token((int) $user->ID),
			],
			$redirect_to
		);
	}

	/**
	 * Handle background SSO logout requests on the main site.
	 *
	 * @since 2.0.11
	 *
	 * @param string $response_type Redirect, JSON, or JSONP.
	 * @return void
	 */
	public function handle_server_logout($response_type = 'redirect'): void {

		nocache_headers();

		$result = $this->validate_sso_logout_token($this->input('wu_sso_logout_token', ''));

		if (is_wp_error($result)) {
			$this->send_sso_logout_response($response_type, 403, $result->get_error_message());
		}

		$user_id         = (int) $result['user_id'];
		$current_user_id = get_current_user_id();

		if ($current_user_id && $current_user_id === $user_id) {
			wp_logout();
			delete_site_transient('wu_sso_logout_' . $result['jti']);
		}

		$this->set_sso_denied_cookie();
		$this->send_sso_logout_response($response_type, 200, 'logged-out');
	}

	/**
	 * Clear the main SSO session when a customer-site logout lands on the main site.
	 *
	 * Customer-site logouts carry a logout token to the logged-out page, where
	 * a script calls the main-site logout endpoint. When that page is on the
	 * main site itself (for example the network login page served from the
	 * main site's mapped domain), the script is never enqueued, so the main
	 * session would survive the logout. The main site is the SSO server, so
	 * it consumes the token directly instead.
	 *
	 * @since 2.21.0
	 * @return void
	 */
	public function handle_main_site_sso_logout_return(): void {

		if ( ! is_main_site() || ! $this->input('wu_sso_logout')) {
			return;
		}

		$token = $this->input('wu_sso_logout_token', '');

		if ( ! is_string($token) || '' === $token) {
			return;
		}

		$result = $this->validate_sso_logout_token($token);

		/*
		 * A valid token whose user is not signed in on this host is meant for
		 * the main site's other host (network domain vs mapped domain, GH#2202):
		 * the logout already cleared this host, and the page is about to
		 * redirect there. Leave the token in place so that host can consume it;
		 * stripping it here would let the other session sign the user back in.
		 */
		if ( ! is_wp_error($result) && get_current_user_id() !== (int) $result['user_id']) {
			return;
		}

		if ( ! is_wp_error($result)) {
			wp_logout();
			delete_site_transient('wu_sso_logout_' . $result['jti']);
		}

		nocache_headers();

		wp_safe_redirect(remove_query_arg(['wu_sso_logout', 'wu_sso_logout_token'], $this->get_current_url()), 302, 'WP-Ultimo-SSO');
		exit;
	}

	/**
	 * Check whether a logout redirect points back into a protected admin area.
	 *
	 * @since 2.0.11
	 *
	 * @param string $redirect_to Logout redirect URL.
	 * @return bool
	 */
	private function is_admin_redirect_url(string $redirect_to): bool {

		$path = (string) wp_parse_url($redirect_to, PHP_URL_PATH);

		return false !== strpos($path, '/wp-admin') || false !== strpos($path, 'wp-login.php');
	}

	/**
	 * Set the short SSO-denial cookie used to avoid immediate re-login loops.
	 *
	 * @since 2.0.11
	 * @return void
	 */
	private function set_sso_denied_cookie(): void {

		if ( ! headers_sent()) {
			setcookie('wu_sso_denied', '1', time() + 300, COOKIEPATH, COOKIE_DOMAIN);
		}

		$_COOKIE['wu_sso_denied'] = '1';
	}

	/**
	 * Clear the temporary SSO-denial cookie after an intentional login.
	 *
	 * @since 2.0.11
	 * @return void
	 */
	public function clear_sso_denied_cookie(): void {

		if ( ! headers_sent()) {
			setcookie('wu_sso_denied', '', 1, COOKIEPATH, COOKIE_DOMAIN);
		}

		unset($_COOKIE['wu_sso_denied']);
	}

	/**
	 * Generate a short-lived token for clearing the main SSO session.
	 *
	 * @since 2.0.11
	 *
	 * @param int $user_id User ID being logged out.
	 * @return string
	 */
	private function generate_sso_logout_token(int $user_id): string {

		$expiry = time() + 300;
		$jti    = wp_generate_uuid4();

		$payload = wp_json_encode(
			[
				'user_id' => $user_id,
				'exp'     => $expiry,
				'jti'     => $jti,
			]
		);

		set_site_transient('wu_sso_logout_' . $jti, $user_id, 300);

		$hmac = hash_hmac('sha256', $payload, wp_salt('auth'));

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encodes an HMAC-signed SSO logout token for URL transport.
		return rtrim(strtr(base64_encode($hmac . '::' . $payload), '+/', '-_'), '=');
	}

	/**
	 * Validate a short-lived main SSO logout token.
	 *
	 * @since 2.0.11
	 *
	 * @param string $token Logout token.
	 * @return array|\WP_Error
	 */
	private function validate_sso_logout_token(string $token) {

		if (empty($token)) {
			return new \WP_Error('missing_token', __('Missing SSO logout token.', 'ultimate-multisite'));
		}

		$token   = strtr($token, '-_', '+/');
		$padding = strlen($token) % 4;

		if ($padding) {
			$token .= str_repeat('=', 4 - $padding);
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes the URL-safe HMAC-signed SSO logout token generated above.
		$decoded = base64_decode($token, true);

		if ( ! $decoded || false === strpos($decoded, '::')) {
			return new \WP_Error('invalid_token', __('Invalid SSO logout token format.', 'ultimate-multisite'));
		}

		[$expected_hmac, $payload_json] = explode('::', $decoded, 2);
		$hmac                           = hash_hmac('sha256', $payload_json, wp_salt('auth'));

		if ( ! hash_equals($hmac, $expected_hmac)) {
			return new \WP_Error('invalid_signature', __('Invalid SSO logout token signature.', 'ultimate-multisite'));
		}

		$payload = json_decode($payload_json, true);

		if (json_last_error() !== JSON_ERROR_NONE) {
			return new \WP_Error('invalid_payload', __('Invalid SSO logout token payload.', 'ultimate-multisite'));
		}

		if (empty($payload['exp']) || $payload['exp'] < time()) {
			return new \WP_Error('token_expired', __('SSO logout token has expired.', 'ultimate-multisite'));
		}

		$jti     = (string) ($payload['jti'] ?? '');
		$user_id = (int) ($payload['user_id'] ?? 0);

		if (empty($jti) || $user_id <= 0 || (int) get_site_transient('wu_sso_logout_' . $jti) !== $user_id) {
			return new \WP_Error('invalid_token', __('SSO logout token has already been used or is invalid.', 'ultimate-multisite'));
		}

		if ( ! get_user_by('id', $user_id)) {
			return new \WP_Error('user_not_found', __('User not found.', 'ultimate-multisite'));
		}

		return [
			'user_id' => $user_id,
			'jti'     => $jti,
		];
	}

	/**
	 * Send the background logout endpoint response.
	 *
	 * @since 2.0.11
	 *
	 * @param string $response_type Response transport.
	 * @param int    $status Response status code.
	 * @param string $message Response message.
	 * @return void
	 */
	private function send_sso_logout_response(string $response_type, int $status, string $message): void {

		status_header($status);

		$payload = [
			'code'    => $status,
			'message' => $message,
		];

		if ('jsonp' === $response_type) {
			header('Content-Type: application/javascript; charset=utf-8');

			printf(
				'window.wu&&window.wu.sso_logout&&window.wu.sso_logout(%s);',
				wp_json_encode($payload)
			);

			exit;
		}

		header('Content-Type: application/json; charset=utf-8');

		echo wp_json_encode($payload); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/**
	 * Handle customer-site SSO logout endpoint requests.
	 *
	 * @since 2.0.11
	 *
	 * @param string $response_type Redirect, JSON, or JSONP.
	 * @return void
	 */
	public function handle_broker_logout($response_type = 'redirect'): void {

		nocache_headers();

		$this->get_broker()->clearToken();
		$this->set_sso_denied_cookie();
		$this->send_sso_logout_response($response_type, 200, 'logged-out');
	}

	/**
	 * Build the main-site SSO logout endpoint URL.
	 *
	 * @since 2.0.11
	 *
	 * @param string $token Logout token.
	 * @return string
	 */
	private function get_sso_logout_url(string $token): string {

		return add_query_arg(
			[
				'_jsonp'              => 'wu_sso_logout',
				'wu_sso_logout_token' => $token,
			],
			get_home_url(get_main_site_id(), $this->get_url_path('logout'))
		);
	}

	/**
	 * Enqueue the logged-out page script that clears the main SSO session.
	 *
	 * @since 2.0.11
	 *
	 * @param string $token Logout token.
	 * @return void
	 */
	private function enqueue_sso_logout_script(string $token): void {

		if (empty($token)) {
			return;
		}

		$logout_url   = $this->get_sso_logout_url($token);
		$filtered_url = remove_query_arg(
			[
				'wu_sso_logout',
				'wu_sso_logout_token',
			],
			$this->get_current_url()
		);

		wp_register_script('wu-sso-logout', '', [], wu_get_version(), true);

		wp_add_inline_script(
			'wu-sso-logout',
			sprintf(
				'(function(){window.wu=window.wu||{};window.wu.sso_logout=function(){};var s=document.createElement("script");s.async=true;s.defer=true;s.src=%1$s;document.head.appendChild(s);if(window.history&&window.history.replaceState){window.history.replaceState(null,null,%2$s+window.location.hash);}}());',
				wp_json_encode($logout_url),
				wp_json_encode($filtered_url)
			)
		);

		wp_enqueue_script('wu-sso-logout');
	}

	/**
	 * Handle login redirect to send user back to subsite after SSO login.
	 *
	 * @since 2.0.11
	 *
	 * @param string  $redirect_to The default redirect URL.
	 * @param string  $requested_redirect_to The redirect URL requested by user.
	 * @param WP_User $user The user who logged in.
	 * @return string The redirect URL.
	 */
	public function handle_login_redirect($redirect_to, $requested_redirect_to, $user): string {

		// Check if user is valid (WP_Error means login failed)
		if ( ! $user || is_wp_error($user) ) {
			return $redirect_to;
		}

		$return_url  = $this->get_sso_return_url($redirect_to);
		$redirect_to = $this->get_sso_redirect_to($return_url);

		if ( ! empty($return_url) ) {
			$url = $this->add_cookie_less_sso_token($return_url, $user->ID);

			if ($return_url !== $url) {
				return add_query_arg('redirect_to', $redirect_to, $url);
			}
		}

		// Default: send to the subsite dashboard or main site admin.
		return $this->sign_in_on_main_site_first((string) $redirect_to, $user);
	}

	/**
	 * Signs a customer in on the main site too after a WooCommerce login on their store.
	 *
	 * @since 2.22.1
	 *
	 * @param string   $redirect_to The redirect URL.
	 * @param \WP_User $user        The user who logged in.
	 * @return string The redirect URL.
	 */
	public function handle_woocommerce_login_redirect($redirect_to, $user) {

		return $user instanceof \WP_User ? $this->sign_in_on_main_site_first((string) $redirect_to, $user) : $redirect_to;
	}

	/**
	 * Routes a login made on a customer site through the main site.
	 *
	 * Browsers do not share a session between domains, so a customer who logged
	 * in on their own site was asked to log in again on the main site, where
	 * their account pages are. The main site redeems a short-lived, single-use
	 * token and sends the customer back. Shoppers and other users who are not
	 * network customers, and network administrators, are never routed.
	 *
	 * @since 2.22.1
	 *
	 * @param string   $redirect_to Where the login ends.
	 * @param \WP_User $user        The user who logged in.
	 * @return string
	 */
	private function sign_in_on_main_site_first(string $redirect_to, \WP_User $user): string {

		if (is_main_site() || wp_doing_ajax() || $this->is_privileged_sso_user((int) $user->ID) || ! wu_get_customer_by_user_id($user->ID)) {
			return $redirect_to;
		}

		$return_url = wp_validate_redirect(wp_sanitize_redirect($redirect_to), admin_url());

		if (str_starts_with($return_url, '/')) {
			$return_url = set_url_scheme('http://' . wp_parse_url(home_url(), PHP_URL_HOST) . $return_url);
		}

		// The main site's primary domain when it has one, else the network address.
		$main_site = wu_get_site(get_main_site_id());
		$main_url  = trailingslashit($main_site ? $main_site->get_active_site_url() : network_home_url('/'));

		/**
		 * Filters whether a login on a customer site also signs the customer in on the main site.
		 *
		 * @since 2.22.1
		 *
		 * @param bool     $enabled     Whether to sign in on the main site.
		 * @param \WP_User $user        The user who logged in.
		 * @param string   $redirect_to Where the login ends.
		 */
		if ( ! apply_filters('wu_sso_sign_in_on_main_site', true, $user, $redirect_to)) {
			return $redirect_to;
		}

		$url = $this->add_cookie_less_sso_token($main_url, (int) $user->ID);

		return $url === $main_url ? $redirect_to : add_query_arg('redirect_to', rawurlencode($return_url), $url);
	}

	/**
	 * Generate a time-limited SSO token for cookie-less authentication.
	 *
	 * @since 2.0.11
	 *
	 * @param int    $user_id  User ID.
	 * @param string $audience Token audience URL.
	 * @return string The token.
	 */
	private function generate_sso_token(int $user_id, string $audience): string {
		$audience_host = strtolower((string) wp_parse_url($audience, PHP_URL_HOST));

		// Token expires in 5 minutes.
		$expiry = time() + 300;
		$jti    = wp_generate_uuid4();

		$payload = wp_json_encode(
			[
				'user_id' => $user_id,
				'exp'     => $expiry,
				'aud'     => $audience_host,
				'jti'     => $jti,
			]
			);

		set_site_transient('wu_sso_magic_' . $jti, 1, 300);

		// HMAC-signed token.
		$hmac = hash_hmac('sha256', $payload, wp_salt('auth'));

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encodes an HMAC-signed SSO token for URL transport.
		return rtrim(strtr(base64_encode($hmac . '::' . $payload), '+/', '-_'), '=');
	}

	/**
	 * Add a cookie-less SSO token to a cross-domain URL.
	 *
	 * @since 2.0.11
	 *
	 * @param string $url     URL to decorate.
	 * @param int    $user_id User ID.
	 * @return string
	 */
	private function add_cookie_less_sso_token(string $url, int $user_id): string {
		if ( ! $this->is_cross_domain_url($url) || $user_id <= 0 ) {
			return $url;
		}

		if ( ! $this->can_use_cookie_less_sso_token($user_id, (string) wp_parse_url($url, PHP_URL_HOST)) ) {
			return $url;
		}

		return add_query_arg('wu_sso_token', $this->generate_sso_token($user_id, $url), $url);
	}

	/**
	 * Checks whether a cookie-less SSO token may be issued to, or redeemed on, a host.
	 *
	 * A cookie-less token is a bearer for the user's network-wide WordPress
	 * session, carried in the URL. Hosts outside the network domain (custom
	 * domains mapped by customers) may have DNS controlled by the customer,
	 * who can then capture the token from the request and redeem it. On those
	 * hosts the token is restricted to members of the site the host belongs
	 * to, and never issued to network administrators: a crafted
	 * `/sso-grant?return_url=<customer domain>` link must not hand a customer
	 * a network admin session (GHSA-qh2w-5cww-9wxr).
	 *
	 * Hosts on the network domain, its subdomains, and the main site's own
	 * mapped domains are operated by the network owner, so a network
	 * administrator keeps the previous behaviour there. Everyone else is
	 * attached to a customer site on those hosts only when they belong to it:
	 * a session for a site the user has no role on is of no use to them, and a
	 * site that gates its pages on membership (a private preview) bounces such
	 * a visitor straight back into the SSO flow, which the freshly issued
	 * session would restart forever. The main site is the account hub for the
	 * whole network and stays open to every user.
	 *
	 * @since 2.19.0
	 *
	 * @param int    $user_id User ID the token is for.
	 * @param string $host    Token audience host.
	 * @return bool
	 */
	public function can_use_cookie_less_sso_token(int $user_id, string $host): bool {

		$host = strtolower(trim((string) preg_replace('/:\d+$/', '', $host)));

		if ($user_id <= 0 || '' === $host) {
			return false;
		}

		$site_id = $this->get_site_id_for_sso_host($host);
		$allowed = true;

		if ( ! $this->is_network_controlled_sso_host($host, $site_id)) {
			$allowed = $site_id > 0
				&& ! $this->is_privileged_sso_user($user_id)
				&& is_user_member_of_blog($user_id, $site_id);
		} elseif ($site_id > 0 && ! is_main_site($site_id)) {
			$allowed = $this->is_privileged_sso_user($user_id)
				|| is_user_member_of_blog($user_id, $site_id)
				|| $this->is_frontend_admin_dashboard_site($site_id);
		}

		/**
		 * Filters whether a cookie-less SSO token may be issued to, or redeemed on, a host.
		 *
		 * Security-sensitive: the token grants the user's network-wide session to
		 * whoever receives the URL. Only allow hosts whose DNS and web server the
		 * network owner controls.
		 *
		 * @since 2.19.0
		 *
		 * @param bool   $allowed Whether the token is allowed.
		 * @param int    $user_id User ID the token is for.
		 * @param string $host    Token audience host.
		 * @param int    $site_id Site the host resolves to, or 0 when unknown.
		 * @param SSO    $sso     The SSO instance.
		 */
		$allowed = (bool) apply_filters('wu_sso_allow_cookie_less_token', $allowed, $user_id, $host, $site_id, $this);

		if ( ! $allowed) {
			wu_log_add(self::LOG_FILE_NAME, sprintf('Cookie-less SSO token refused for user %d on host %s.', $user_id, $host), LogLevel::WARNING);
		}

		return $allowed;
	}

	/**
	 * Resolves the site a host belongs to, via domain mappings or site domains.
	 *
	 * @since 2.19.0
	 *
	 * @param string $host Lower-case host without port.
	 * @return int Site ID, or 0 when the host is unknown.
	 */
	private function get_site_id_for_sso_host(string $host): int {

		$candidates = str_starts_with($host, 'www.') ? [$host, substr($host, 4)] : [$host, 'www.' . $host];

		$mapping = \WP_Ultimo\Models\Domain::get_by_domain($candidates);

		if ($mapping instanceof \WP_Ultimo\Models\Domain) {
			return (int) $mapping->get_blog_id();
		}

		foreach ($candidates as $candidate) {
			$site = get_site_by_path($candidate, '/');

			if ($site instanceof \WP_Site && strtolower($site->domain) === $candidate) {
				return (int) $site->blog_id;
			}
		}

		return 0;
	}

	/**
	 * Checks whether a host is operated by the network owner rather than a customer.
	 *
	 * @since 2.19.0
	 *
	 * @param string $host    Lower-case host without port.
	 * @param int    $site_id Site the host resolves to, or 0 when unknown.
	 * @return bool
	 */
	private function is_network_controlled_sso_host(string $host, int $site_id): bool {

		if ($site_id > 0 && is_main_site($site_id)) {
			return true;
		}

		$network      = get_network();
		$network_host = $network ? strtolower((string) preg_replace('/:\d+$/', '', (string) $network->domain)) : '';

		if ('' === $network_host) {
			return false;
		}

		return $host === $network_host || str_ends_with($host, '.' . $network_host);
	}

	/**
	 * Checks whether a user holds network-wide administrative privileges.
	 *
	 * @since 2.19.0
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private function is_privileged_sso_user(int $user_id): bool {

		return is_super_admin($user_id) || user_can($user_id, 'manage_network');
	}

	/**
	 * Checks whether a site is the WP Frontend Admin global dashboard site.
	 *
	 * Users are signed in to that site without being members of it, by design,
	 * so the membership rule for customer sites does not apply to it.
	 *
	 * @since 2.22.0
	 *
	 * @param int $site_id Site ID.
	 * @return bool
	 */
	private function is_frontend_admin_dashboard_site(int $site_id): bool {

		return function_exists('WPFA_Global_Dashboard_Obj')
			&& (int) \WPFA_Global_Dashboard_Obj()->get_dashboard_site_id() === $site_id;
	}

	/**
	 * Return the SSO return URL from request params or a direct redirect_to URL.
	 *
	 * @since 2.0.11
	 *
	 * @param string $fallback Fallback URL.
	 * @return string
	 */
	private function get_sso_return_url(string $fallback = ''): string {
		$return_url  = $this->input('return_url', '');
		$redirect_to = $this->input('redirect_to', $fallback);
		$return_url  = $this->unwrap_sso_handoff_url($return_url);

		if ( ! empty($redirect_to) && $this->is_cross_domain_url($redirect_to) ) {
			return esc_url_raw($this->unwrap_sso_handoff_url($redirect_to));
		}

		if ( empty($return_url) && ! empty($redirect_to) ) {
			$parsed = wp_parse_url($redirect_to, PHP_URL_QUERY);

			if ( $parsed ) {
				parse_str($parsed, $query_params);

				if ( ! empty($query_params['return_url']) ) {
					$return_url = esc_url_raw($query_params['return_url']);
				}
			}
		}

		return esc_url_raw($return_url ?: $fallback);
	}

	/**
	 * Resolve the final URL after the target site consumes the SSO token.
	 *
	 * @since 2.0.11
	 *
	 * @param string $return_url Return URL.
	 * @return string
	 */
	private function get_sso_redirect_to(string $return_url): string {
		$redirect_to = $this->input('redirect_to', '');

		if ( ! empty($redirect_to) && $this->is_cross_domain_url($redirect_to) ) {
			return esc_url_raw($this->unwrap_sso_handoff_url($redirect_to));
		}

		$unwrapped_return_url = $this->unwrap_sso_handoff_url($return_url);

		if ($unwrapped_return_url !== $return_url) {
			return esc_url_raw($unwrapped_return_url);
		}

		$return_url = $unwrapped_return_url;

		if ( ! empty($return_url) && $this->is_cross_domain_url($return_url) ) {
			/*
			 * Send the user back to where they were (the return URL), not to a
			 * hard-coded '/wp/wp-admin/' suffix. The suffix assumed a Bedrock-style
			 * install; on standard installs it 404s, and the SSO snippet on the 404
			 * page restarts the flow, appending one more '/wp/wp-admin/' per round
			 * (site.com/wp/wp-admin/wp/wp-admin/...). A handful of fast 404s is
			 * enough for security plugins with a 404 lockout (e.g. Defender) to ban
			 * the customer's IP. Explicit admin intent still arrives through the
			 * redirect_to branch above. Suffixes already stacked by previous
			 * versions are collapsed so in-flight URLs self-heal.
			 */
			// Only the path is normalised; a query string (and its values) stays untouched.
			$query_start = strpos($return_url, '?');
			$suffix      = false === $query_start ? '' : substr($return_url, $query_start);
			$clean_url   = rtrim(false === $query_start ? $return_url : substr($return_url, 0, $query_start), '/');

			while ( preg_match('#/(wp/)?wp-admin$#', $clean_url) ) {
				$clean_url = rtrim(preg_replace('#/(wp/)?wp-admin$#', '', $clean_url), '/');
			}

			// A URL that has a query string is a page address: no slash appended.
			return esc_url_raw('' === $suffix ? trailingslashit($clean_url) : $clean_url . $suffix);
		}

		return esc_url_raw($redirect_to ?: admin_url());
	}

	/**
	 * Validate and consume a cookie-less SSO token on the target site.
	 *
	 * @since 2.0.11
	 * @return void
	 */
	public function handle_cookie_less_sso_token(): void {
		$token = $this->input('wu_sso_token', '');

		if ( ! is_string($token) || empty($token) ) {
			return;
		}

		$result = $this->validate_sso_token($token);

		if ( is_wp_error($result) ) {
			wu_log_add(self::LOG_FILE_NAME, $result->get_error_message(), LogLevel::ERROR);

			/*
			 * A refused token ends the exchange like a denial: remember it and
			 * land on the page without SSO arguments, never another round trip.
			 */
			if ( ! is_main_site() && ! is_user_logged_in()) {
				if ( ! headers_sent()) {
					setcookie('wu_sso_denied', '1', time() + 300, COOKIEPATH, COOKIE_DOMAIN);
				}

				$_COOKIE['wu_sso_denied'] = '1';

				$landing = (string) ($this->input('redirect_to', '') ?: $this->input('return_url', '') ?: $this->get_current_url());
				$landing = $this->strip_sso_arguments($this->unwrap_sso_handoff_url($landing));

				// Never land on the broker endpoint itself: it would start the handshake again.
				if (untrailingslashit((string) wp_parse_url($landing, PHP_URL_PATH)) === untrailingslashit('/' . $this->get_url_path())) {
					$landing = home_url('/');
				}

				wp_safe_redirect(wp_validate_redirect($landing, home_url('/')), 302, 'WP-Ultimo-SSO');
				exit;
			}

			return;
		}

		$user_id = (int) $result['user_id'];

		wp_set_auth_cookie($user_id, true);
		wp_set_current_user($user_id);
		$this->clear_sso_denied_cookie();

		$redirect_to = $this->strip_sso_arguments((string) $this->input('redirect_to', admin_url()));

		wp_safe_redirect(wp_validate_redirect($redirect_to, admin_url()), 302, 'WP-Ultimo-SSO');
		exit;
	}

	/**
	 * Remove the SSO handshake arguments from a URL.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $url URL to clean.
	 * @return string
	 */
	private function strip_sso_arguments(string $url): string {

		return remove_query_arg(['wu_sso_token', 'redirect_to', 'return_url', $this->get_url_path()], $url);
	}

	/**
	 * Validate a cookie-less SSO token.
	 *
	 * @since 2.0.11
	 *
	 * @param string $token Token to validate.
	 * @return array|\WP_Error
	 */
	private function validate_sso_token(string $token) {
		$token   = strtr($token, '-_', '+/');
		$padding = strlen($token) % 4;

		if ( $padding ) {
			$token .= str_repeat('=', 4 - $padding);
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes the URL-safe HMAC-signed SSO token generated above.
		$decoded = base64_decode($token, true);

		if ( ! $decoded || false === strpos($decoded, '::') ) {
			return new \WP_Error('invalid_token', __('Invalid SSO token format.', 'ultimate-multisite'));
		}

		[$expected_hmac, $payload_json] = explode('::', $decoded, 2);
		$hmac                           = hash_hmac('sha256', $payload_json, wp_salt('auth'));

		if ( ! hash_equals($hmac, $expected_hmac) ) {
			return new \WP_Error('invalid_signature', __('Invalid SSO token signature.', 'ultimate-multisite'));
		}

		$payload = json_decode($payload_json, true);

		if ( json_last_error() !== JSON_ERROR_NONE ) {
			return new \WP_Error('invalid_payload', __('Invalid SSO token payload.', 'ultimate-multisite'));
		}

		if ( empty($payload['exp']) || $payload['exp'] < time() ) {
			return new \WP_Error('token_expired', __('SSO token has expired.', 'ultimate-multisite'));
		}

		$current_host = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
		$audience     = strtolower((string) ($payload['aud'] ?? ''));

		if ( empty($audience) || $audience !== $current_host ) {
			return new \WP_Error('invalid_audience', __('Invalid SSO token audience.', 'ultimate-multisite'));
		}

		$jti = (string) ($payload['jti'] ?? '');

		if ( empty($jti) || ! get_site_transient('wu_sso_magic_' . $jti) ) {
			return new \WP_Error('invalid_token', __('SSO token has already been used or is invalid.', 'ultimate-multisite'));
		}

		delete_site_transient('wu_sso_magic_' . $jti);

		$user = get_user_by('id', (int) ($payload['user_id'] ?? 0));

		if ( ! $user ) {
			return new \WP_Error('user_not_found', __('User not found.', 'ultimate-multisite'));
		}

		/*
		 * Re-check the issuing policy on redemption, so tokens issued before
		 * the policy existed (or through another issuer) cannot sign a
		 * network admin, or a non-member, into a customer-controlled host.
		 */
		if ( ! $this->can_use_cookie_less_sso_token((int) $user->ID, $current_host) ) {
			return new \WP_Error('user_not_allowed', __('This account cannot use single sign-on on this domain.', 'ultimate-multisite'));
		}

		return [
			'user_id' => $user->ID,
		];
	}

	/**
	 * Check if a URL points to a different host from the main site.
	 *
	 * @since 2.0.11
	 *
	 * @param string $url URL to check.
	 * @return bool
	 */
	private function is_cross_domain_url(string $url): bool {
		$host      = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
		$main_host = strtolower((string) wp_parse_url(get_site_url(), PHP_URL_HOST));
		$scheme    = strtolower((string) wp_parse_url($url, PHP_URL_SCHEME));

		return ! empty($host) && ! empty($main_host) && $host !== $main_host && in_array($scheme, ['http', 'https'], true);
	}

	/**
	 * Extract the real target URL from a broker /sso handoff URL.
	 *
	 * The must-redirect flow navigates through the broker's /sso endpoint with
	 * the visitor's intended target nested in return_url/redirect_to. When the
	 * main SSO server is already authenticated, the cookie-less token must be
	 * attached to that intended target, not back to /sso, otherwise the target
	 * broker re-enters the attach flow before init can consume the token.
	 *
	 * @since 2.0.11
	 *
	 * @param string $url URL that may point to the broker SSO endpoint.
	 * @return string Unwrapped URL when available, otherwise the original URL.
	 */
	private function unwrap_sso_handoff_url(string $url): string {
		if (empty($url) || ! $this->is_sso_handoff_url($url)) {
			return $url;
		}

		$query = (string) wp_parse_url($url, PHP_URL_QUERY);

		if (empty($query)) {
			return $url;
		}

		parse_str($query, $query_params);

		foreach (['redirect_to', 'return_url'] as $param) {
			$nested_url = isset($query_params[ $param ]) ? esc_url_raw((string) $query_params[ $param ]) : '';

			if ( ! empty($nested_url) && $this->is_cross_domain_url($nested_url) && ! $this->is_sso_handoff_url($nested_url)) {
				return $nested_url;
			}
		}

		return $url;
	}

	/**
	 * Check whether a URL points at this SSO broker endpoint.
	 *
	 * @since 2.0.11
	 *
	 * @param string $url URL to inspect.
	 * @return bool True when the URL path ends at the SSO endpoint.
	 */
	private function is_sso_handoff_url(string $url): bool {
		$path     = trim((string) wp_parse_url($url, PHP_URL_PATH), '/');
		$sso_path = trim($this->get_url_path(), '/');

		if (empty($path) || empty($sso_path)) {
			return false;
		}

		return (bool) preg_match('/(?:^|\/)' . preg_quote($sso_path, '/') . '\/?$/', $path);
	}

	/**
	 * Handle case where user is already logged in on main site but visits login page.
	 *
	 * If visiting login page with SSO params and already logged in, redirect directly
	 * to the subsite with a verification token.
	 *
	 * @since 2.0.11
	 * @return void
	 */
	public function handle_already_logged_in_on_login_page(): void {
		// Only process if user is logged in and we have SSO params
		if ( ! is_user_logged_in() ) {
			return;
		}

		// Check if this is an SSO flow (sso param or return_url param present)
		$sso_action = $this->input($this->get_url_path(), '');
		$return_url = $this->get_sso_return_url();

		// Check for SSO flow - either sso param or return_url pointing to different domain
		if ( empty($sso_action) && empty($return_url) ) {
			return;
		}

		if ( ! $this->is_cross_domain_url($return_url) ) {
			return;
		}

		// Generate token and redirect to subsite.
		$redirect_to  = $this->get_sso_redirect_to($return_url);
		$redirect_url = $this->add_cookie_less_sso_token($return_url, get_current_user_id());

		/*
		 * The policy refused a token for this user on that host (a network
		 * admin on a customer domain, GHSA-qh2w-5cww-9wxr). Sending them back
		 * to a protected admin page would only bounce them here again, forever:
		 * the customer domain redirects to this login page, which redirects
		 * back. Use the network-address dashboard instead, or stop and explain.
		 */
		if ($redirect_url === $return_url && $this->is_admin_redirect_url($redirect_to)) {
			$fallback_url = $this->get_network_address_admin_sso_url($redirect_to, get_current_user_id());

			if ('' !== $fallback_url) {
				wp_safe_redirect($fallback_url, 302, 'WP-Ultimo-SSO');
				exit;
			}

			$this->die_sso_refused_for_host($redirect_to);
		}

		$redirect_url = add_query_arg('redirect_to', $redirect_to, $redirect_url);

		wp_safe_redirect($redirect_url, 302, 'WP-Ultimo-SSO');
		exit;
	}

	/**
	 * Build an SSO URL for a customer dashboard on the site's network address.
	 *
	 * Cookie-less SSO tokens are never issued to network administrators on
	 * customer-controlled mapped domains (GHSA-qh2w-5cww-9wxr). The same
	 * dashboard is reachable on the site's original network address, which the
	 * network owner controls, unless admin access is forced onto the mapped
	 * domain.
	 *
	 * @since 2.21.0
	 *
	 * @param string $admin_url Admin URL on the mapped domain.
	 * @param int    $user_id   User being signed in.
	 * @return string SSO URL on the network address, or an empty string when unavailable.
	 */
	private function get_network_address_admin_sso_url(string $admin_url, int $user_id): string {

		if ($user_id <= 0 || '' === $admin_url || ! $this->is_admin_redirect_url($admin_url)) {
			return '';
		}

		if ('force_map' === wu_get_setting('force_admin_redirect', 'both')) {
			return '';
		}

		$host    = strtolower((string) wp_parse_url($admin_url, PHP_URL_HOST));
		$site_id = '' !== $host ? $this->get_site_id_for_sso_host($host) : 0;

		$site = $site_id > 0 && ! is_main_site($site_id) ? get_site($site_id) : null;

		if ( ! $site instanceof \WP_Site) {
			return '';
		}

		/*
		 * Build the URL from the site's network domain and path, keeping the
		 * requested dashboard path and query. Mapped domains (primary,
		 * secondary or www) serve the site at their root, so the requested
		 * path is relative to the site's network path.
		 */
		$path  = ltrim((string) wp_parse_url($admin_url, PHP_URL_PATH), '/');
		$query = (string) wp_parse_url($admin_url, PHP_URL_QUERY);

		$network_url  = set_url_scheme('http://' . $site->domain . trailingslashit($site->path) . $path);
		$network_url .= '' !== $query ? '?' . $query : '';
		$network_host = strtolower((string) wp_parse_url($network_url, PHP_URL_HOST));

		if ('' === $network_host || $network_host === $host) {
			return '';
		}

		// Same host as the SSO server: the current session already applies there.
		if ( ! $this->is_cross_domain_url($network_url)) {
			return $network_url;
		}

		$sso_url = $this->add_cookie_less_sso_token($network_url, $user_id);

		if ($sso_url === $network_url) {
			return '';
		}

		return add_query_arg('redirect_to', $network_url, $sso_url);
	}

	/**
	 * Stop an SSO login that the cookie-less token policy refused.
	 *
	 * @since 2.21.0
	 *
	 * @param string $target_url URL the user was trying to reach.
	 * @return void
	 */
	private function die_sso_refused_for_host(string $target_url): void {

		$host        = (string) wp_parse_url($target_url, PHP_URL_HOST);
		$can_network = current_user_can('manage_network');

		wp_die(
			esc_html(
				sprintf(
					// translators: %s is the domain the user tried to sign in to.
					__('For security reasons, this account cannot sign in to %s with single sign-on.', 'ultimate-multisite'),
					$host
				)
			),
			esc_html__('Single sign-on not available', 'ultimate-multisite'),
			[
				'response'  => 403,
				'link_url'  => esc_url($can_network ? network_admin_url('sites.php') : home_url('/')),
				'link_text' => $can_network ? esc_html__('Go to Network Admin', 'ultimate-multisite') : esc_html__('Go back', 'ultimate-multisite'),
			]
		);
	}

	/**
	 * Check whether a URL points at the host serving the current request.
	 *
	 * @since 2.21.0
	 *
	 * @param string $url URL to check.
	 * @return bool
	 */
	private function is_current_host_url(string $url): bool {

		$host         = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
		$port         = (int) wp_parse_url($url, PHP_URL_PORT);
		$current_url  = $this->get_current_url();
		$current_host = strtolower((string) wp_parse_url($current_url, PHP_URL_HOST));
		$current_port = (int) wp_parse_url($current_url, PHP_URL_PORT);

		return '' !== $host && $host === $current_host && $port === $current_port;
	}

	/**
	 * End a denied SSO round trip on the SSO server's own host.
	 *
	 * Sets the denial cookie on this host, then sends the visitor once to the
	 * clean target page (or the login form for admin targets).
	 *
	 * @since 2.21.0
	 *
	 * @param string $return_url URL the denial would have bounced to.
	 * @return void
	 */
	private function finish_local_sso_denial(string $return_url): void {

		nocache_headers();
		$this->set_sso_denied_cookie();

		$sso_path    = $this->get_url_path();
		$redirect_to = (string) $this->input('redirect_to', '');

		if ('' !== $redirect_to && $this->is_admin_redirect_url($redirect_to)) {
			wp_safe_redirect(wp_login_url($redirect_to), 302, 'WP-Ultimo-SSO');
			exit;
		}

		// A local /sso handoff URL carries the real page in its return_url.
		if ($this->is_sso_handoff_url($return_url)) {
			$query = (string) wp_parse_url($return_url, PHP_URL_QUERY);
			$args  = [];

			parse_str($query, $args);

			$nested     = isset($args['return_url']) ? esc_url_raw((string) $args['return_url']) : '';
			$return_url = ('' !== $nested && ! $this->is_sso_handoff_url($nested)) ? $nested : home_url('/');
		}

		$return_url = remove_query_arg(
			[
				$sso_path,
				"{$sso_path}-grant",
				"{$sso_path}_verify",
				'return_url',
			],
			$return_url
		);

		wp_safe_redirect($return_url, 302, 'WP-Ultimo-SSO');
		exit;
	}

	/**
	 * Modify login form defaults to include return_url for SSO.
	 *
	 * @since 2.0.11
	 *
	 * @param array $defaults Default login form arguments.
	 * @return array Modified defaults.
	 */
	public function modify_login_form_defaults($defaults): array {

		// Check if this is part of an SSO flow.
		$return_url = $this->get_sso_return_url();

		if ( ! empty($return_url) ) {
			// Set redirect_to to the subsite URL.
			$defaults['redirect_to'] = $return_url;
		}

		return $defaults;
	}

	/**
	 * Handles the broker side of the SSO protocol.
	 *
	 * @since 2.0.11
	 *
	 * @param string $response_type Redirect or jsonp.
	 * @return void
	 */
	public function handle_broker($response_type = 'redirect'): void {

		if (is_main_site()) {
			return;
		}

		if (is_user_logged_in()) {
			return;
		}

		nocache_headers();

		$verify_code = $this->input('sso_verify');

		/*
		 * Crawlers never hold a main-site session, and most drop cookies, so
		 * the denial cookie cannot stop them from repeating the full
		 * broker -> server -> broker round trip on every page they render.
		 * Answer with the same denial the server would give, without the
		 * cross-domain hops: a JSONP probe gets a code-0 callback (no
		 * navigation), a top-level request goes straight back to its page.
		 * Explicit logins (`?sso=login`, from auth_redirect or with_sso()
		 * links) keep the normal attach redirect, so a misdetected visitor
		 * can still sign in.
		 */
		if ('login' !== $this->input($this->get_url_path()) && $this->is_crawler_request()) {
			if ('jsonp' === $response_type) {
				header('Content-Type: application/javascript; charset=utf-8');

				printf('wu.sso(%s, %d);', wp_json_encode(['code' => 0]), 200);

				exit;
			}

			$verify_code = 'invalid';
		}

		$broker = $this->get_broker();

		if ($verify_code) {
			if ('invalid' === $verify_code) {
				if ( ! headers_sent()) {
					setcookie('wu_sso_denied', '1', time() + 300, COOKIEPATH, COOKIE_DOMAIN);
				}

				$_COOKIE['wu_sso_denied'] = '1';

				$return_url  = $this->input('return_url', get_home_url());
				$redirect_to = $this->input('redirect_to', '');

				if ( ! empty($redirect_to) && $this->is_admin_redirect_url($redirect_to)) {
					$return_url = wp_login_url($redirect_to, true);
				}

				wp_safe_redirect($return_url, 302, 'WP-Ultimo-SSO');

				exit;
			}
			$broker->verify($verify_code);

			$url = $this->input('return_url', $this->get_current_url());

			$redirect_url = $this->get_final_return_url($url);

			wp_safe_redirect($redirect_url, 302, 'WP-Ultimo-SSO');

			exit;
		}

		// Attach through redirect if the client isn't attached yet.
		if ( ! $broker->isAttached()) {
			/*
			 * For JSONP requests (initiated by a <script> tag) we cannot
			 * 302 to HTML — the browser follows the redirect transparently
			 * but the final response is HTML, not JavaScript, so the
			 * wu.sso() callback never fires.
			 *
			 * Previously this branch returned `{code: 0, message: "Broker
			 * not attached"}`, which sso.js treats as a denial and uses
			 * to set the `wu_sso_denied` cookie for 5 minutes (see
			 * window.wu.sso() in assets/js/sso.js, lines 101-117). The
			 * effect was that the very first subsite front-end page-load
			 * silently disabled auto-SSO for the next 5 minutes, even
			 * though the user was in fact logged in on the main site and
			 * the only reason the broker wasn't attached was that this
			 * was the JSONP attach probe itself.
			 *
			 * Return `verify: must-redirect` instead so the already
			 * present sso.js branch (assets/js/sso.js, lines 93-95)
			 * performs a top-level navigation to
			 * `<broker>/sso?return_url=<original_page>`. That request
			 * re-enters handle_broker() as a regular page load (not
			 * JSONP) and falls through to the non-JSONP redirect below,
			 * which after #1301 reaches the cookie-less server handler
			 * via `getAttachUrl()` and completes the SSO round-trip.
			 */
			if ('jsonp' === $response_type) {
				header('Content-Type: application/javascript; charset=utf-8');

				printf(
					'wu.sso(%s, %d);',
					wp_json_encode(
						[
							'code'   => 200,
							'verify' => 'must-redirect',
						]
					),
					200
				);

				status_header(200);

				exit;
			}

			$return_url = $this->get_current_url();

			$attach_url = $broker->getAttachUrl(
				[
					'return_url' => $return_url,
				]
			);

			wp_safe_redirect($attach_url, 302, 'WP-Ultimo-SSO');

			exit();
		}

		if ('jsonp' === $response_type) {
			header('Content-Type: application/javascript; charset=utf-8');

			echo '// Nothing to see here.';

			exit;
		}
	}

	/**
	 * Filters the list of allowed origins to add
	 * mapped domains and the main site domain.
	 *
	 * @since 2.0.11
	 * @todo maybe move this to the domain mapping class.
	 *
	 * @param array $allowed_origins List of allowed origins.
	 * @return array The modified list of allowed origins.
	 */
	public function add_additional_origins($allowed_origins) {

		global $current_site;

		$additional_domains = [
			"http://{$current_site->domain}",
			"https://{$current_site->domain}",
		];

		$origin_url = wp_parse_url(get_http_origin());

		$sites = get_sites(
			[
				'network_id' => get_current_network_id(),
				'domain'     => $this->get_isset($origin_url, 'host', 'invalid'),
			]
		);

		if ($sites) {
			$additional_domains[] = sprintf('http://%s', $this->get_isset($origin_url, 'host', 'invalid'));
			$additional_domains[] = sprintf('https://%s', $this->get_isset($origin_url, 'host', 'invalid'));
		}

		$site = get_site_by_path($this->get_isset($origin_url, 'host', 'invalid'), $this->get_isset($origin_url, 'path', '/'));

		if ($site) {
			$domains = wu_get_domains(
				[
					'active'        => true,
					'blog_id'       => $site->blog_id,
					'stage__not_in' => \WP_Ultimo\Models\Domain::INACTIVE_STAGES,
					'fields'        => 'domain',
				]
			);

			foreach ($domains as $domain) {
				$additional_domains[] = "http://{$domain}";
				$additional_domains[] = "https://{$domain}";
			}
		}

		return array_merge($allowed_origins, $additional_domains);
	}

	/**
	 * Determines the current user based on the Bearer token received.
	 *
	 * @since 2.0.11
	 *
	 * @param int $current_user_id The current user id.
	 * @return int
	 */
	public function determine_current_user($current_user_id) {

		global $pagenow;

		$sso_path = $this->get_url_path();

		if ( ! $this->input($sso_path) || $this->input($sso_path) !== 'done') {
			return $current_user_id;
		}

		$broker = $this->get_broker();

		try {
			$bearer = $broker->getBearerToken();

			$server_request = $this->build_server_request('GET')->withHeader('Authorization', "Bearer $bearer");

			$this->get_server()->startBrokerSession($server_request);

			if ($this->get_target_user_id()) {
				wp_set_auth_cookie($this->get_target_user_id(), true);

				if ('wp-login.php' === $pagenow) {
					// Query Monitor will cause an infinite loop, so we remove our filter to avoid calling it again.
					remove_filter('determine_current_user', [$this, 'determine_current_user'], 90);
					wp_safe_redirect(wu_request('redirect_to', get_admin_url()));
					exit;
				}

				return $this->get_target_user_id();
			}
		} catch (\Throwable $exception) {
			/**
			 * We don't need to handle the exceptions here
			 * as we mostly just want to ignore this and move
			 * on if we are not able to validate the customer.
			 *
			 * @throws ServerException
			 * @throws SSO_Exception
			 * @throws BrokerException
			 * @throws NotAttachedException
			 */
			wu_log_add(self::LOG_FILE_NAME, $exception->__toString(), LogLevel::ERROR);
		}

		return $current_user_id;
	}

	/**
	 * Convert a user determined by a bearer into a cookie-based auth.
	 *
	 * @since 2.0.11
	 * @return void
	 */
	public function convert_bearer_into_auth_cookies(): void {
		/*
		 * Bail out early when $current_blog has not been fully populated yet.
		 *
		 * This callback runs on `init`, but on some multisite bootstraps
		 * (mapped domains, iframe'd admin requests, hosts that warm caches
		 * before sunrise.php finishes) `$GLOBALS['current_blog']` is present
		 * as an object but its properties -- including `registered` -- are
		 * still empty. `get_broker()` then calls
		 * `calculate_secret_from_date($current_blog->registered)` with an
		 * empty string, which throws SSO_Exception and breaks any admin UI
		 * loaded through an iframe via SSO.
		 *
		 * Skipping this request is safe: the next request in the same
		 * session re-runs this callback with a fully populated
		 * `$current_blog` and completes the conversion.
		 */
		if (empty($GLOBALS['current_blog']) || empty($GLOBALS['current_blog']->registered)) {
			return;
		}

		$broker = $this->get_broker();

		if (is_user_logged_in() && $broker && $broker->isAttached()) {
			$broker->clearToken();

			$id = $this->decode($broker->getBrokerId(), $this->salt());

			delete_site_transient(sprintf('sso-%s-%s', $broker->getBrokerId(), $id));
		}
	}

	/**
	 * Add the SSO tags to the removable query args.
	 *
	 * @since 2.0.11
	 *
	 * @param array $removable_query_args The list of removable query args.
	 * @return array
	 */
	public function add_sso_removable_query_args($removable_query_args) {

		$removable_query_args[] = $this->get_url_path();
		$removable_query_args[] = 'wu_sso_logout';
		$removable_query_args[] = 'wu_sso_logout_token';

		return $removable_query_args;
	}

	/**
	 * Adds the front-end script to trigger SSO flows
	 * specially when caching is enabled.
	 *
	 * @since 2.0.11
	 * @return void
	 */
	public function enqueue_script(): void {

		if (is_main_site()) {
			return;
		}

		if ($this->input('wu_sso_logout') && $this->input('wu_sso_logout_token')) {
			$this->enqueue_sso_logout_script($this->input('wu_sso_logout_token'));
			return;
		}

		if ($this->get_setting('restrict_sso_to_login_pages', false)) {
			if (wu_is_login_page() === false) {
				return;
			}
		}

		/*
		 * The visitor is actively trying to logout. Let them do it!
		 */
		if ($this->input('action', 'nothing') === 'logout' || $this->input('loggedout')) {
			return;
		}

		wp_register_script('wu-sso', wu_get_asset('sso.js', 'js'), ['wu-cookie-helpers'], wu_get_version(), true);

		$sso_path = $this->get_url_path();

		$home_site = get_home_url(get_current_blog_id(), $this->get_url_path());

		$removable_query_args = [
			$sso_path,
			"{$sso_path}-grant",
			'return_url',
		];

		$options = [
			'server_url'         => $home_site,
			'return_url'         => $this->get_current_url(),
			'is_user_logged_in'  => is_user_logged_in() || $this->get_isset($_COOKIE, 'wu_sso_denied'),
			'expiration_in_days' => 5 / (24 * 60), // cookie expires in 5 mins.
			'filtered_url'       => remove_query_arg($removable_query_args, $this->get_current_url()),
			'img_folder'         => dirname((string) wu_get_asset('img', 'img')),
			'use_overlay'        => $this->get_setting('enable_sso_loading_overlay', false),
			// Checked in the browser, not here: page caches do not vary by user agent.
			'crawler_pattern'    => $this->get_crawler_user_agent_pattern(),
		];

		wp_localize_script('wu-sso', 'wu_sso_config', $options);

		wp_enqueue_script('wu-sso');
	}

	/**
	 * Gets the user-agent pattern that identifies crawlers.
	 *
	 * The pattern is used without delimiters, case-insensitively, by both PHP
	 * and sso.js. Return an empty string to treat every visitor as a browser.
	 *
	 * @since 2.19.0
	 * @return string
	 */
	public function get_crawler_user_agent_pattern() {

		/**
		 * Filters the crawler user-agent pattern used to skip passive SSO.
		 *
		 * @since 2.19.0
		 * @param string $pattern Pattern without delimiters; must be valid in PCRE and JavaScript.
		 * @param SSO    $sso     The SSO instance.
		 */
		return (string) apply_filters('wu_sso_crawler_user_agent_pattern', self::CRAWLER_USER_AGENT_PATTERN, $this);
	}

	/**
	 * Checks whether the current request comes from a crawler.
	 *
	 * @since 2.19.0
	 * @return bool
	 */
	public function is_crawler_request() {

		$user_agent = isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])) : '';

		$pattern = $this->get_crawler_user_agent_pattern();

		$is_crawler = '' !== $user_agent && '' !== $pattern && 1 === preg_match('{' . $pattern . '}i', $user_agent);

		/**
		 * Filters whether the current request is treated as a crawler for SSO.
		 *
		 * Server-side only: it changes how the broker answers SSO requests,
		 * not the check sso.js runs in the browser. To change which visitors
		 * the browser skips, filter `wu_sso_crawler_user_agent_pattern`
		 * (an empty pattern disables both checks).
		 *
		 * @since 2.19.0
		 * @param bool   $is_crawler Whether the request matched the crawler pattern.
		 * @param string $user_agent The request user agent.
		 * @param SSO    $sso        The SSO instance.
		 */
		return (bool) apply_filters('wu_sso_is_crawler_request', $is_crawler, $user_agent, $this);
	}

	/**
	 * Gets the strategy to be used by default.
	 *
	 * Two options are available:
	 *
	 * - Ajax, to deal with caching issues.
	 * - Redirect, when caching is not in place.
	 *
	 * @since 2.0.11
	 * @return string The strategy to be used - ajax or redirect.
	 */
	public function get_strategy() {

		$env = 'development';

		if (function_exists('wp_get_environment_type')) {
			$env = wp_get_environment_type();
		} else {
			$env = defined('WP_DEBUG') && WP_DEBUG ? 'development' : 'production';
		}

		return apply_filters('wu_sso_get_strategy', 'development' === $env ? 'redirect' : 'ajax', $env, $this);
	}

	/**
	 * Gets the final return URL.
	 *
	 * @since 2.0.11
	 *
	 * @param string $return_url The return url.
	 * @return string
	 */
	public function get_final_return_url($return_url) {

		$parsed_url = wp_parse_url($return_url);

		$query_values = [];

		if (isset($parsed_url['query'])) {
			parse_str($parsed_url['query'], $query_values);
		}

		$sso_path = $this->get_url_path();

		$parsed_url['path'] = preg_replace("/\/?{$sso_path}\/?$/", '', $parsed_url['path'] ?? '');

		$parsed_url['path'] = trim($parsed_url['path'], '/');

		$fragments = [
			$parsed_url['scheme'] . '://' . $parsed_url['host'],
			$parsed_url['path'],
		];

		$args = [
			$sso_path     => 'done',
			'redirect_to' => rawurlencode($query_values['redirect_to'] ?? implode('/', $fragments)),
		];

		// We should use the login URL to avoid cache issues.
		$login_url      = wp_login_url();
		$login_url_host = wp_parse_url($login_url, PHP_URL_HOST);

		$site_host = wp_parse_url(get_site_url(), PHP_URL_HOST);
		if ($login_url_host && strtolower($login_url_host) !== strtolower($site_host)) {
			// The login url is on a different domain, and this won't work for SSO.
			// Probably some plugin is changing it with login_url filter, so we get the default one.
			$login_url = site_url('wp-login.php', 'login');
		}

		return add_query_arg($args, $login_url);
	}

	/**
	 * Get the return type we need to use.
	 *
	 * @since 2.0.11
	 * @return string One of two values - redirect or jsonp.
	 */
	public function get_return_type() {

		$allowed_return_types = [
			'jsonp',
			'json',
			'redirect',
		];

		$received_type = $this->input('return_type', 'redirect');

		return in_array($received_type, $allowed_return_types, true) ? $received_type : 'redirect';
	}

	/**
	 * Parses the request and gets the SSO action to perform.
	 *
	 * @since 2.0.11
	 * @return string
	 */
	protected function get_sso_action() {

		$sso_path = $this->get_url_path();

		$pattern = "/\/?{$sso_path}(-grant|-logout)?\/?$/";

		$m = [];

		$path = wp_parse_url($this->get_current_url(), PHP_URL_PATH);

		preg_match($pattern, $path ?? '', $m);

		$action = $this->get_isset($m, 0, '');

		if ( ! $action) {
			$action = $this->input($sso_path, 'done') !== 'done' ? $sso_path : '';
		}

		if ( ! $action) {
			$action = $this->input("$sso_path-grant", 'done') !== 'done' ? "$sso_path-grant" : '';
		}

		if ( ! $action) {
			$action = $this->input("$sso_path-logout", 'done') !== 'done' ? "$sso_path-logout" : '';
		}

		if ( ! $action) {
			$action = $this->input("{$sso_path}_verify", '') !== '' ? $sso_path : '';
		}

		return $action;
	}

	/**
	 * Returns the salt to be used on the hashing functions.
	 *
	 * @since 2.0.11
	 * @return string
	 */
	public function salt() {
		return apply_filters('wu_sso_salt', wp_salt(), $this);
	}

	/**
	 * Creates a PSR7 Server Request object.
	 *
	 * @since 2.0.11
	 *
	 * @param string $url The URL to call.
	 * @return ServerRequestInterface
	 */
	public function build_server_request($url = '') {

		$psr7_server_request_builder = new Psr17Factory();

		$request = $psr7_server_request_builder->createServerRequest('GET', $url);

		return apply_filters('wu_sso_server_request', $request, $url, $this);
	}

	/**
	 * Returns a PSR3 logger interface that we can use to log SSO results.
	 *
	 * @since 2.0.11
	 * @return LoggerInterface
	 */
	public function logger() {

		if (null === $this->logger) {
			return apply_filters('wu_sso_logger', $this->logger, $this);
		}
		return $this->logger;
	}

	/**
	 * Creates a secret based on the date of registration of a sub-site.
	 *
	 * @since 2.0.11
	 *
	 * @param string $date The date to use.
	 * @return string The hashed secret.
	 * @throws SSO_Exception Failure.
	 */
	public function calculate_secret_from_date($date) {
		/*
		 * Fall back to the main site's registration date when $date is
		 * empty.
		 *
		 * This guards against the same multisite bootstrap race that
		 * `convert_bearer_into_auth_cookies()` skips: a caller can still
		 * reach this method with an empty $date (for example, custom code
		 * that builds an SSO secret from `$current_blog->registered` before
		 * sunrise.php finishes populating it). Throwing SSO_Exception here
		 * breaks the parent request, which on iframe'd admin pages renders
		 * the whole panel blank.
		 *
		 * Using the main site's registration date as a fallback keeps the
		 * secret stable across requests for the same network and avoids
		 * cascading failures during early boot.
		 */
		if (empty($date)) {
			$main_site = function_exists('get_site') ? get_site(function_exists('get_main_site_id') ? get_main_site_id() : 1) : null;
			$date      = ($main_site && ! empty($main_site->registered)) ? $main_site->registered : '2024-01-01 00:00:00';
		}

		$tz = new \DateTimeZone('GMT');

		try {
			$int_version = (int) \DateTime::createFromFormat('Y-m-d H:i:s', $date, $tz)->format('mdisY');
		} catch (\Throwable $exception) {
			throw new SSO_Exception(esc_html__('SSO secret creation failed.', 'ultimate-multisite'), 500);
		}

		return wp_hash($int_version);
	}

	/**
	 * Returns the server object to be used on the SSO protocol.
	 *
	 * @since 2.0.11
	 * @return Server
	 */
	public function get_server() {

		$session_handler = new SSO_Session_Handler($this);

		$server = (new Server([$this, 'get_broker_by_id']))->withSession($session_handler);

		return apply_filters('wu_sso_get_server', $server, $this);
	}

	/**
	 * Gets a sub-site based on the broker id passed.
	 *
	 * @since 2.0.11
	 *
	 * @param string $id The broker id.
	 * @return array The broker domain list and secret.
	 */
	public function get_broker_by_id($id) {

		global $current_site;

		$site_id = $this->decode($id, $this->salt());

		$site = get_site($site_id ?: 'non-existent');

		if ( ! $site) {
			return null;
		}

		$main_domain = wp_parse_url(get_home_url($site_id), PHP_URL_HOST);

		$domain_list = [
			$current_site->domain,
			$main_domain,
		];

		if (is_subdomain_install()) {
			$domain_list[] = $site->domain;
		}

		$domain_list = apply_filters('wu_sso_site_allowed_domains', $domain_list, $site_id, $site, $this);

		return [
			'secret'  => $this->calculate_secret_from_date($site->registered),
			'domains' => $domain_list,
		];
	}

	/**
	 * Returns a broker instance.
	 *
	 * @since 2.0.11
	 * @return SSO_Broker
	 */
	public function get_broker() {

		global $current_blog;

		$secret = $this->calculate_secret_from_date($current_blog->registered);

		$home_sso_url = get_home_url(wu_get_main_site_id(), $this->get_url_path('grant'));

		$broker_id = $this->encode($current_blog->blog_id, $this->salt());

		$this->broker = new SSO_Broker($home_sso_url, $broker_id, $secret);

		return apply_filters('wu_sso_get_broker', $this->broker, $this);
	}

	/**
	 * Set the target user after the bearer is passed.
	 *
	 * @since 2.0.11
	 *
	 * @param int $target_user_id The target user id to set.
	 * @return void
	 */
	public function set_target_user_id($target_user_id): void {
		$this->target_user_id = $target_user_id;
	}

	/**
	 * Returns the target user id.
	 *
	 * @since 2.0.11
	 * @return int
	 */
	public function get_target_user_id() {
		return $this->target_user_id;
	}

	/**
	 * Get the url path for SSO.
	 *
	 * By default, it is set to "sso",
	 * but this can be changed via the "wu_sso_get_url_path" filter.
	 *
	 * @see wu_sso_get_url_path
	 * @since 2.0.11
	 *
	 * @param string $action The sub-action being get.
	 */
	public function get_url_path($action = ''): string {

		$fragments = [
			apply_filters('wu_sso_get_url_path', 'sso', $action, $this),
		];

		if ($action) {
			$fragments[] = $action;
		}

		return implode('-', $fragments);
	}

	/**
	 * Helper function to generate a sso url.
	 *
	 * @since 2.0.11
	 *
	 * @param string $url The url to add sso attributes to.
	 * @return string
	 */
	public static function with_sso($url) {

		$sso = self::get_instance();

		if ($sso->is_enabled() === false) {
			return $url;
		}

		$sso_path = $sso->get_url_path();

		$sso_params = [
			$sso_path => 'login',
		];

		return add_query_arg($sso_params, $url);
	}
}
