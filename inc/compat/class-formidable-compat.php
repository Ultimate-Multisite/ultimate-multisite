<?php
/**
 * Formidable Forms Compatibility Layer
 *
 * Keeps Formidable's per-site secrets out of cloned sites.
 *
 * @package WP_Ultimo
 * @subpackage Compat/Formidable_Compat
 * @since 2.22.1
 */

namespace WP_Ultimo\Compat;

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Keeps Formidable's per-site secrets out of cloned sites.
 *
 * @since 2.22.1
 */
class Formidable_Compat {

	use \WP_Ultimo\Traits\Singleton;

	/**
	 * Options holding secrets that Formidable generates once per site.
	 *
	 * Formidable creates a new value when the option is missing, so they must be
	 * deleted from the clone, not emptied. Deleting them from the template does not
	 * help: it recreates them the next time it displays a form.
	 *
	 * @since 2.22.1
	 * @var string[]
	 */
	const SECRET_OPTIONS = [
		'frm_antispam_secret_key',
		'frm_form_state_key',
		// Authorises the plugin install API; it is only valid together with the user who created it.
		'frm_connect_token',
		'frm_connect_user',
	];

	/**
	 * Instantiate the necessary hooks.
	 *
	 * Not conditional on Formidable being active here: it may be active only on
	 * the template, and deleting an absent option does nothing.
	 *
	 * @since 2.22.1
	 * @return void
	 */
	public function init(): void {

		add_filter('wu_site_clone_excluded_options', [$this, 'exclude_secret_options']);
	}

	/**
	 * Adds Formidable's secrets to the options deleted from a new clone.
	 *
	 * @since 2.22.1
	 *
	 * @param string[] $options Option names to delete from the clone.
	 * @return string[]
	 */
	public function exclude_secret_options($options) {

		return array_merge((array) $options, self::SECRET_OPTIONS);
	}
}
