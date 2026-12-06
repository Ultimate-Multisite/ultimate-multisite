<?php
/**
 * Adds the Blocked Site element.
 *
 * @package WP_Ultimo
 * @subpackage UI
 * @since n.e.x.t
 */

namespace WP_Ultimo\UI;

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Explains why a site is blocked, on the Site Blocked and Dashboard Blocked pages.
 *
 * Blocked sites send visitors and owners to those main site pages with a
 * `wu_blocked_site` query argument. The site owner gets a renew link, logged
 * out visitors get a login link, and everyone else gets a short notice.
 *
 * @since n.e.x.t
 */
class Blocked_Site_Element extends Base_Element {

	use \WP_Ultimo\Traits\Singleton;

	/**
	 * The id of the element.
	 *
	 * @since n.e.x.t
	 * @var string
	 */
	public $id = 'blocked-site';

	/**
	 * Controls if this is a public element to be used in pages/shortcodes by user.
	 *
	 * @since n.e.x.t
	 * @var boolean
	 */
	protected $public = true;

	/**
	 * The icon of the UI element.
	 *
	 * @since n.e.x.t
	 * @param string $context One of the values: block, elementor or bb.
	 * @return string
	 */
	public function get_icon($context = 'block') {

		if ('elementor' === $context) {
			return 'eicon-lock';
		}

		return 'fa fa-lock';
	}

	/**
	 * The title of the UI element.
	 *
	 * @since n.e.x.t
	 * @return string
	 */
	public function get_title() {

		return __('Blocked Site', 'ultimate-multisite');
	}

	/**
	 * The description of the UI element.
	 *
	 * @since n.e.x.t
	 * @return string
	 */
	public function get_description() {

		return __('Explains why a site is blocked and offers its owner a link to renew. Add it to the Site Blocked and Dashboard Blocked pages.', 'ultimate-multisite');
	}

	/**
	 * The list of fields to be added to Gutenberg.
	 *
	 * @since n.e.x.t
	 * @return array
	 */
	public function fields() {

		$fields = [];

		$fields['header'] = [
			'title' => __('General', 'ultimate-multisite'),
			'desc'  => __('General', 'ultimate-multisite'),
			'type'  => 'header',
		];

		$fields['title'] = [
			'type'    => 'text',
			'title'   => __('Title', 'ultimate-multisite'),
			'value'   => __('This site is paused', 'ultimate-multisite'),
			'desc'    => __('Shown to visitors. Site owners see a title about their own site.', 'ultimate-multisite'),
			'tooltip' => '',
		];

		$fields['visitor_message'] = [
			'type'      => 'textarea',
			'title'     => __('Visitor Message', 'ultimate-multisite'),
			'value'     => __('This site is not available right now. Please check back later.', 'ultimate-multisite'),
			'desc'      => __('Shown to visitors who do not own the site.', 'ultimate-multisite'),
			'tooltip'   => '',
			'html_attr' => [
				'rows' => 3,
			],
		];

		$fields['show_login_link'] = [
			'type'    => 'toggle',
			'title'   => __('Show Login Link?', 'ultimate-multisite'),
			'desc'    => __('Offer logged out visitors a link to log in, so site owners can renew.', 'ultimate-multisite'),
			'tooltip' => '',
			'value'   => 1,
		];

		return $fields;
	}

	/**
	 * Registers scripts and styles necessary to render this.
	 *
	 * @since n.e.x.t
	 * @return void
	 */
	public function register_scripts() {

		wp_enqueue_style('wu-styling');

		add_wubox();
	}

	/**
	 * The list of keywords for this element.
	 *
	 * @since n.e.x.t
	 * @return array
	 */
	public function keywords() {

		return [
			'WP Ultimo',
			'Ultimate Multisite',
			'blocked',
			'suspended',
			'expired',
			'renew',
		];
	}

	/**
	 * List of default parameters for the element.
	 *
	 * @since n.e.x.t
	 * @return array
	 */
	public function defaults() {

		return [
			'title'           => __('This site is paused', 'ultimate-multisite'),
			'visitor_message' => __('This site is not available right now. Please check back later.', 'ultimate-multisite'),
			'show_login_link' => 1,
		];
	}

	/**
	 * The content to be output on the screen.
	 *
	 * @since n.e.x.t
	 *
	 * @param array       $atts Parameters of the block/shortcode.
	 * @param string|null $content The content inside the shortcode.
	 * @return void
	 */
	public function output($atts, $content = null) {

		$site_id = absint(wu_request('wu_blocked_site', 0));
		$site    = $site_id ? wu_get_site($site_id) : false;
		$context = [];

		if ($site) {
			$site_manager = \WP_Ultimo\Managers\Site_Manager::get_instance();

			$lock = $site_manager->evaluate_backend_lock($site);

			if ( ! $lock['locked']) {
				$lock = $site_manager->evaluate_site_lock($site);
			}

			$context = $site_manager->get_backend_lock_context($site, $lock);
		}

		wu_get_template(
			'site-lock/blocked-site',
			[
				'atts'      => $atts,
				'context'   => $context,
				'login_url' => wp_login_url(wu_get_current_url()),
			]
		);
	}
}
