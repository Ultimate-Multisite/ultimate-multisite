<?php
/**
 * Adds the Transactional Senders Element UI to the account page.
 *
 * Lets site owners manage the email addresses their mapped domains may send
 * transactional email from.
 *
 * @package WP_Ultimo
 * @subpackage UI
 * @since n.e.x.t
 */

namespace WP_Ultimo\UI;

use WP_Ultimo\Models\Site;

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Adds the Transactional Senders Element UI to the account page.
 *
 * @since n.e.x.t
 */
class Transactional_Senders_Element extends Base_Element {

	use \WP_Ultimo\Traits\Singleton;

	/**
	 * The id of the element.
	 *
	 * @since n.e.x.t
	 * @var string
	 */
	public $id = 'transactional-senders';

	/**
	 * Only available as an account page widget.
	 *
	 * @since n.e.x.t
	 * @var boolean
	 */
	protected $public = false;

	/**
	 * The current site.
	 *
	 * @since n.e.x.t
	 * @var Site|null
	 */
	protected $site;

	/**
	 * The icon of the UI element.
	 *
	 * @since n.e.x.t
	 * @param string $context One of the values: block, elementor or bb.
	 */
	public function get_icon($context = 'block'): string {

		return 'elementor' === $context ? 'eicon-email-field' : 'fa fa-envelope';
	}

	/**
	 * The title of the UI element.
	 *
	 * @since n.e.x.t
	 * @return string
	 */
	public function get_title() {

		return __('Email Senders', 'ultimate-multisite');
	}

	/**
	 * The description of the UI element.
	 *
	 * @since n.e.x.t
	 * @return string
	 */
	public function get_description() {

		return __('Allows customers to manage the addresses their mapped domains can send transactional email from.', 'ultimate-multisite');
	}

	/**
	 * The list of fields to be added to Gutenberg.
	 *
	 * @since n.e.x.t
	 * @return array
	 */
	public function fields() {

		return [
			'header' => [
				'title' => __('General', 'ultimate-multisite'),
				'desc'  => __('General', 'ultimate-multisite'),
				'type'  => 'header',
			],
			'title'  => [
				'type'  => 'text',
				'title' => __('Title', 'ultimate-multisite'),
				'value' => __('Email Senders', 'ultimate-multisite'),
				'desc'  => __('Leave blank to hide the title completely.', 'ultimate-multisite'),
			],
		];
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
			'Email',
			'Sender',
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
			'title' => __('Email Senders', 'ultimate-multisite'),
		];
	}

	/**
	 * Initializes the singleton.
	 *
	 * @since n.e.x.t
	 * @return void
	 */
	public function init() {

		parent::init();

		add_action('plugins_loaded', [$this, 'register_forms']);
	}

	/**
	 * Registers the ajax forms.
	 *
	 * Capability is 'exist' (any logged-in user) because authorization is
	 * enforced per site by current_user_can_manage_senders().
	 *
	 * @since n.e.x.t
	 * @return void
	 */
	public function register_forms(): void {

		wu_register_form(
			'user_add_transactional_sender',
			[
				'render'     => [$this, 'render_add_sender_modal'],
				'handler'    => [$this, 'handle_add_sender_modal'],
				'capability' => 'exist',
			]
		);

		wu_register_form(
			'user_remove_transactional_sender',
			[
				'render'     => [$this, 'render_remove_sender_modal'],
				'handler'    => [$this, 'handle_remove_sender_modal'],
				'capability' => 'exist',
			]
		);

		wu_register_form(
			'user_default_transactional_sender',
			[
				'render'     => [$this, 'render_default_sender_modal'],
				'handler'    => [$this, 'handle_default_sender_modal'],
				'capability' => 'exist',
			]
		);
	}

	/**
	 * Checks whether the current user may manage the senders of a site.
	 *
	 * Network admins, the site's customer and administrators of that site are allowed.
	 *
	 * @since n.e.x.t
	 *
	 * @param int $site_id The site ID.
	 * @return bool
	 */
	protected function current_user_can_manage_senders($site_id): bool {

		$site_id = (int) $site_id;

		if ($site_id <= 0 || ! wu_transactional_senders_enabled()) {
			return false;
		}

		if (current_user_can('manage_network')) {
			return true;
		}

		$site = wu_get_site($site_id);

		if ($site && $site->is_customer_allowed()) {
			return true;
		}

		return (bool) wu_switch_blog_and_run(fn() => current_user_can('manage_options'), $site_id);
	}

	/**
	 * Sends a JSON error when the current user can not manage the site's senders.
	 *
	 * @since n.e.x.t
	 *
	 * @param int $site_id The site ID.
	 * @return void
	 */
	protected function ensure_can_manage_senders($site_id): void {

		if ( ! $this->current_user_can_manage_senders($site_id)) {
			wp_send_json_error(new \WP_Error('no-permissions', __('You do not have permissions to perform this action.', 'ultimate-multisite')));
		}
	}

	/**
	 * Returns the active mapped domains of a site as select options.
	 *
	 * @since n.e.x.t
	 *
	 * @param int $site_id The site ID.
	 * @return array<int, string> Domain ID => domain name.
	 */
	protected function get_domain_options($site_id): array {

		$options = [];

		foreach ((array) wu_get_domains(
			[
				'blog_id' => (int) $site_id,
				'number'  => -1,
			]
			) as $domain) {
			if ($domain->is_active()) {
				$options[ $domain->get_id() ] = strtolower($domain->get_domain());
			}
		}

		return $options;
	}

	/**
	 * Renders the modal used to add a sender.
	 *
	 * @since n.e.x.t
	 * @return void
	 */
	public function render_add_sender_modal(): void {

		$site_id = (int) wu_request('current_site');

		$this->ensure_can_manage_senders($site_id);

		$domains = $this->get_domain_options($site_id);

		$fields = [
			'current_site'  => [
				'type'  => 'hidden',
				'value' => $site_id,
			],
			'local_part'    => [
				'type'        => 'text',
				'title'       => __('Sender Name', 'ultimate-multisite'),
				'desc'        => __('The part before the @, for example "office" or "support".', 'ultimate-multisite'),
				'placeholder' => wu_get_transactional_sender_suggested_local_part(),
			],
			'domain_id'     => [
				'type'        => 'select',
				'title'       => __('Domain', 'ultimate-multisite'),
				'placeholder' => __('Select a domain', 'ultimate-multisite'),
				'options'     => $domains,
			],
			'submit_button' => [
				'type'            => 'submit',
				'title'           => __('Add Sender', 'ultimate-multisite'),
				'value'           => 'save',
				'classes'         => 'button button-primary wu-w-full',
				'wrapper_classes' => 'wu-items-end',
			],
		];

		$this->render_form('add_transactional_sender', $fields);
	}

	/**
	 * Handles the add sender modal.
	 *
	 * @since n.e.x.t
	 * @return void
	 */
	public function handle_add_sender_modal(): void {

		$site_id = (int) wu_request('current_site');

		$this->ensure_can_manage_senders($site_id);

		$result = wu_request_transactional_sender($site_id, (string) wu_request('local_part'), (int) wu_request('domain_id'));

		if (is_wp_error($result)) {
			wp_send_json_error($result);
		}

		wp_send_json_success(['redirect_url' => wu_get_current_url()]);
	}

	/**
	 * Renders the confirmation modal used to remove a sender.
	 *
	 * @since n.e.x.t
	 * @return void
	 */
	public function render_remove_sender_modal(): void {

		$site_id = (int) wu_request('current_site');

		$this->ensure_can_manage_senders($site_id);

		$this->render_confirm_form(
			'remove_transactional_sender',
			$site_id,
			__('Remove Sender', 'ultimate-multisite'),
			__('The address will no longer be usable for sending email.', 'ultimate-multisite')
		);
	}

	/**
	 * Handles removing a sender.
	 *
	 * @since n.e.x.t
	 * @return void
	 */
	public function handle_remove_sender_modal(): void {

		$site_id = (int) wu_request('current_site');

		$this->ensure_can_manage_senders($site_id);

		if ( ! wu_request('confirm')) {
			wp_send_json_error(new \WP_Error('not-confirmed', __('Please confirm the action.', 'ultimate-multisite')));
		}

		$result = wu_remove_transactional_sender($site_id, (string) wu_request('address'));

		if (is_wp_error($result)) {
			wp_send_json_error($result);
		}

		wp_send_json_success(['redirect_url' => wu_get_current_url()]);
	}

	/**
	 * Renders the confirmation modal used to change the default sender.
	 *
	 * @since n.e.x.t
	 * @return void
	 */
	public function render_default_sender_modal(): void {

		$site_id = (int) wu_request('current_site');

		$this->ensure_can_manage_senders($site_id);

		$this->render_confirm_form(
			'default_transactional_sender',
			$site_id,
			__('Make Default', 'ultimate-multisite'),
			__('Email will be sent from this address unless another one is chosen.', 'ultimate-multisite')
		);
	}

	/**
	 * Handles changing the default sender.
	 *
	 * @since n.e.x.t
	 * @return void
	 */
	public function handle_default_sender_modal(): void {

		$site_id = (int) wu_request('current_site');

		$this->ensure_can_manage_senders($site_id);

		if ( ! wu_request('confirm')) {
			wp_send_json_error(new \WP_Error('not-confirmed', __('Please confirm the action.', 'ultimate-multisite')));
		}

		$result = wu_set_default_transactional_sender($site_id, (string) wu_request('address'));

		if (is_wp_error($result)) {
			wp_send_json_error($result);
		}

		wp_send_json_success(['redirect_url' => wu_get_current_url()]);
	}

	/**
	 * Renders a confirmation form that targets one sender address.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $form_id      The form identifier.
	 * @param int    $site_id      The site ID.
	 * @param string $button_label The submit button label.
	 * @param string $description  The confirmation description.
	 * @return void
	 */
	protected function render_confirm_form($form_id, $site_id, $button_label, $description): void {

		$fields = [
			'confirm'       => [
				'type'      => 'toggle',
				'title'     => __('Confirm Action', 'ultimate-multisite'),
				'desc'      => $description,
				'html_attr' => [
					'v-model' => 'confirmed',
				],
			],
			'current_site'  => [
				'type'  => 'hidden',
				'value' => (int) $site_id,
			],
			'address'       => [
				'type'  => 'hidden',
				'value' => sanitize_email((string) wu_request('address')),
			],
			'submit_button' => [
				'type'            => 'submit',
				'title'           => $button_label,
				'value'           => 'save',
				'classes'         => 'button button-primary wu-w-full',
				'wrapper_classes' => 'wu-items-end',
				'html_attr'       => [
					'v-bind:disabled' => '!confirmed',
				],
			],
		];

		$this->render_form($form_id, $fields, ['confirmed' => false]);
	}

	/**
	 * Renders a modal form using the shared modal styling.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $form_id The form identifier.
	 * @param array  $fields  The form fields.
	 * @param array  $state   The initial Vue state.
	 * @return void
	 */
	protected function render_form($form_id, array $fields, array $state = []): void {

		$form = new \WP_Ultimo\UI\Form(
			$form_id,
			$fields,
			[
				'views'                 => 'admin-pages/fields',
				'classes'               => 'wu-modal-form wu-widget-list wu-striped wu-m-0 wu-mt-0',
				'field_wrapper_classes' => 'wu-w-full wu-box-border wu-items-center wu-flex wu-justify-between wu-p-4 wu-m-0 wu-border-t wu-border-l-0 wu-border-r-0 wu-border-b-0 wu-border-gray-300 wu-border-solid',
				'html_attr'             => [
					'data-wu-app' => $form_id,
					'data-state'  => wp_json_encode((object) $state),
				],
			]
		);

		$form->render();
	}

	/**
	 * Loads the required scripts.
	 *
	 * @since n.e.x.t
	 * @return void
	 */
	public function register_scripts() {

		add_wubox();
	}

	/**
	 * Runs early on the request lifecycle as soon as we detect the element is present.
	 *
	 * @since n.e.x.t
	 * @return void
	 */
	public function setup() {

		if ( ! wu_transactional_senders_enabled()) {
			$this->set_display(false);

			return;
		}

		$this->site = WP_Ultimo()->currents->get_site();

		if ( ! $this->site || ! $this->current_user_can_manage_senders($this->site->get_id())) {
			$this->set_display(false);

			return;
		}

		require_once wu_path('inc/functions/admin.php');
	}

	/**
	 * Allows the setup in the context of previews.
	 *
	 * @since n.e.x.t
	 * @return void
	 */
	public function setup_preview() {

		$this->site = wu_mock_site();
	}

	/**
	 * The content to be output on the screen.
	 *
	 * @since n.e.x.t
	 *
	 * @param array       $atts    Parameters of the block/shortcode.
	 * @param string|null $content The content inside the shortcode.
	 * @return void
	 */
	public function output($atts, $content = null) {

		$site_id = (int) $this->site->get_id();

		$senders = [];

		foreach (wu_get_site_transactional_senders($site_id) as $record) {
			$url_atts = [
				'current_site' => $site_id,
				'address'      => $record['address'],
			];

			$record['default_link'] = wu_get_form_url('user_default_transactional_sender', $url_atts);
			$record['remove_link']  = wu_get_form_url('user_remove_transactional_sender', $url_atts);

			$senders[] = $record;
		}

		// The effective default is the one reported to hosts.
		$effective_default = '';

		foreach (wu_get_verified_transactional_senders($site_id) as $verified) {
			if ($verified['default']) {
				$effective_default = $verified['address'];
			}
		}

		$other_atts = [
			'senders'           => $senders,
			'effective_default' => $effective_default,
			'limit'             => wu_get_transactional_sender_limit($site_id),
			'modal'             => [
				'label'   => __('Add Sender', 'ultimate-multisite'),
				'classes' => 'wubox',
				'url'     => wu_get_form_url('user_add_transactional_sender', ['current_site' => $site_id]),
			],
		];

		wu_get_template('dashboard-widgets/transactional-senders', array_merge($other_atts, $atts));
	}
}
