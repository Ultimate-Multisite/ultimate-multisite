<?php
/**
 * Formidable Forms Compatibility Layer
 *
 * Keeps Formidable's per-site secrets out of cloned sites.
 *
 * @package WP_Ultimo
 * @subpackage Compat/Formidable_Compat
 * @since n.e.x.t
 */

namespace WP_Ultimo\Compat;

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Keeps Formidable's per-site secrets out of cloned sites.
 *
 * @since n.e.x.t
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
	 * @since n.e.x.t
	 * @var string[]
	 */
	const SECRET_OPTIONS = [
		'frm_antispam_secret_key',
		'frm_form_state_key',
	];

	/**
	 * Instantiate the necessary hooks.
	 *
	 * Not conditional on Formidable being active here: it may be active only on
	 * the template, and deleting an absent option does nothing.
	 *
	 * @since n.e.x.t
	 * @return void
	 */
	public function init(): void {

		add_filter('wu_site_clone_excluded_options', [$this, 'exclude_secret_options']);
	}

	/**
	 * Adds Formidable's secrets to the options deleted from a new clone.
	 *
	 * @since n.e.x.t
	 *
	 * @param string[] $options Option names to delete from the clone.
	 * @return string[]
	 */
	public function exclude_secret_options($options) {

		return array_merge((array) $options, self::SECRET_OPTIONS);
	}
}
