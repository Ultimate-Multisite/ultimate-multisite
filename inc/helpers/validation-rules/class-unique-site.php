<?php
/**
 * Adds a validation rules that allows us to check if a given parameter is unique.
 *
 * @package WP_Ultimo
 * @subpackage Helpers/Validation_Rules
 * @since 2.0.0
 */

namespace WP_Ultimo\Helpers\Validation_Rules;

use Rakit\Validation\Rule;

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Adds a validation rules that allows us to check if a given parameter is unique.
 *
 * @since 2.0.0
 */
class Unique_Site extends Rule {

	/**
	 * Error message to be returned when this value has been used.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	protected $message = '';

	/**
	 * Parameters that this rule accepts.
	 *
	 * @since 2.0.0
	 * @var array
	 */
	protected $fillableParams = ['self_id']; // phpcs:ignore
	/**
	 * Performs the actual check.
	 *
	 * @since 2.0.0
	 *
	 * @param mixed $value Value being checked.
	 */
    public function check($value) : bool { // phpcs:ignore

		$this->requireParameters([]);

		$self_id = $this->parameter('self_id');

		$site_domain = $this->get_selected_domain();

		$results = wpmu_validate_blog_signup($value, 'Test Title');

		if (false === $site_domain) {
			if ($results['errors']->has_errors()) {
				$this->message = $this->first_message($results['errors']);

				return false;
			}

			return true;
		}

		/*
		 * A domain other than the network domain was selected. Core only checks
		 * availability on the network domain, so drop its "already exists" errors
		 * and check the selected domain instead. Name rules (length, reserved
		 * names, characters) still come from core.
		 */
		$errors = $this->without_availability_errors($results['errors']);

		if ($errors->has_errors()) {
			$this->message = $this->first_message($errors);

			return false;
		}

		// The checkout replaces this placeholder with a free name later.
		if ('autogenerate' === $value) {
			return true;
		}

		$d = wu_get_site_domain_and_path($value, $site_domain);

		if (domain_exists($d->domain, $d->path, get_current_network_id())) {
			$this->message = __('Sorry, that site already exists!'); // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- WordPress core text, already translated.

			return false;
		}

		if ($this->has_pending_signup($d->domain, $d->path)) {
			$this->message = __('That site is currently reserved but may be available in a couple days.'); // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- WordPress core text, already translated.

			return false;
		}

		return true;
	}

	/**
	 * Returns the selected base domain, when it is not the network domain.
	 *
	 * Whether the domain is one the form allows is verified by the checkout
	 * (Checkout::get_validated_site_domain()); this rule only scopes the
	 * availability check to it.
	 *
	 * @since n.e.x.t
	 * @return string|false The domain, or false to check the network domain.
	 */
	protected function get_selected_domain() {

		global $current_site;

		if ( ! $this->validation) {
			return false;
		}

		$domain = $this->validation->getValue('site_domain');

		if ( ! is_string($domain)) {
			return false;
		}

		$domain = strtolower(trim((string) preg_replace('#^https?://#i', '', trim($domain)), '/'));

		if ('' === $domain || (! empty($current_site->domain) && strtolower($current_site->domain) === $domain)) {
			return false;
		}

		return $domain;
	}

	/**
	 * Returns the first error message of a WP_Error.
	 *
	 * WP_Error::get_error_message() reads index 0 of a code's messages, which is
	 * missing when a filter (see Site_Manager::allow_hyphens_in_site_name()) has
	 * unset an earlier message without reindexing.
	 *
	 * @since n.e.x.t
	 *
	 * @param \WP_Error $errors The errors.
	 * @return string
	 */
	protected function first_message($errors) {

		$messages = $errors->get_error_messages();

		return (string) reset($messages);
	}

	/**
	 * Removes the network-domain availability errors from a core validation result.
	 *
	 * @since n.e.x.t
	 *
	 * @param \WP_Error $errors Errors returned by wpmu_validate_blog_signup().
	 * @return \WP_Error
	 */
	protected function without_availability_errors($errors) {

		$ignored = [
			__('Sorry, that site already exists!'), // phpcs:ignore WordPress.WP.I18n.MissingArgDomain
			__('Sorry, that site is already taken.'), // phpcs:ignore WordPress.WP.I18n.MissingArgDomain
			__('That site is currently reserved but may be available in a couple days.'), // phpcs:ignore WordPress.WP.I18n.MissingArgDomain
		];

		$filtered = new \WP_Error();

		foreach ($errors->get_error_codes() as $code) {
			foreach ($errors->get_error_messages($code) as $message) {
				if (! in_array($message, $ignored, true)) {
					$filtered->add($code, $message);
				}
			}
		}

		return $filtered;
	}

	/**
	 * Checks if a recent, still-pending signup holds the domain and path.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $domain Domain.
	 * @param string $path   Path.
	 * @return bool
	 */
	protected function has_pending_signup($domain, $path) {

		global $wpdb;

		if (empty($wpdb->signups)) {
			return false;
		}

		// Core stores signup paths with a trailing slash; subdirectory paths come in as "/slug".
		$path = trailingslashit($path);

		$signup = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->signups} WHERE domain = %s AND path = %s", $domain, $path)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( ! $signup || ! empty($signup->active)) {
			return false;
		}

		// Matches core: an unactivated signup holds the name for two days.
		return strtotime($signup->registered) > time() - (2 * DAY_IN_SECONDS);
	}
}
