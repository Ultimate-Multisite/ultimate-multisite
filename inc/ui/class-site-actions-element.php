<?php
/**
 * Adds the Site_Actions_Element UI to the Admin Panel.
 *
 * @package WP_Ultimo
 * @subpackage UI
 * @since 2.0.0
 */

namespace WP_Ultimo\UI;

use WP_Ultimo\Database\Memberships\Membership_Status;
use WP_Ultimo\Limitations\Limit_Site_Templates;
use WP_Ultimo\Models\Site;
use WP_Ultimo\Models\Membership;

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Adds the Checkout Element UI to the Admin Panel.
 *
 * @since 2.0.0
 */
class Site_Actions_Element extends Base_Element {

	use \WP_Ultimo\Traits\Singleton;

	/**
	 * The id of the element.
	 *
	 * Something simple, without prefixes, like 'checkout', or 'pricing-tables'.
	 *
	 * This is used to construct shortcodes by prefixing the id with 'wu_'
	 * e.g. an id checkout becomes the shortcode 'wu_checkout' and
	 * to generate the Gutenberg block by prefixing it with 'wp-ultimo/'
	 * e.g. checkout would become the block 'wp-ultimo/checkout'.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	public $id = 'site-actions';

	/**
	 * Controls if this is a public element to be used in pages/shortcodes by user.
	 *
	 * @since 2.0.24
	 * @var boolean
	 */
	protected $public = true;

	/**
	 * The current site.
	 *
	 * @since 2.2.0
	 * @var Site
	 */
	public $site;

	/**
	 * The current membership.
	 *
	 * @since 2.2.0
	 * @var Membership
	 */
	public $membership;

	/**
	 * Loads the required scripts.
	 *
	 * @since 2.0.0
	 * @return void
	 */
	public function register_scripts() {

		add_wubox();
	}

	/**
	 * The icon of the UI element.
	 * e.g. return fa fa-search
	 *
	 * @since 2.0.0
	 * @param string $context One of the values: block, elementor or bb.
	 */
	public function get_icon($context = 'block'): string {

		if ('elementor' === $context) {
			return 'eicon-info-circle-o';
		}

		return 'fa fa-search';
	}

	/**
	 * The title of the UI element.
	 *
	 * This is used on the Blocks list of Gutenberg.
	 * You should return a string with the localized title.
	 * e.g. return __('My Element', 'ultimate-multisite').
	 *
	 * @since 2.0.0
	 * @return string
	 */
	public function get_title() {

		return __('Actions', 'ultimate-multisite');
	}

	/**
	 * The description of the UI element.
	 *
	 * This is also used on the Gutenberg block list
	 * to explain what this block is about.
	 * You should return a string with the localized title.
	 * e.g. return __('Adds a checkout form to the page', 'ultimate-multisite').
	 *
	 * @since 2.0.0
	 * @return string
	 */
	public function get_description() {

		return __('Displays action buttons for site management such as preview, publish, and delete.', 'ultimate-multisite');
	}

	/**
	 * The list of fields to be added to Gutenberg.
	 *
	 * If you plan to add Gutenberg controls to this block,
	 * you'll need to return an array of fields, following
	 * our fields interface (@see inc/ui/class-field.php).
	 *
	 * You can create new Gutenberg panels by adding fields
	 * with the type 'header'. See the Checkout Elements for reference.
	 *
	 * @see inc/ui/class-checkout-element.php
	 *
	 * Return an empty array if you don't have controls to add.
	 *
	 * @since 2.0.0
	 * @return array
	 */
	public function fields() {

		$fields = [];

		$fields['header'] = [
			'title' => __('General', 'ultimate-multisite'),
			'desc'  => __('General', 'ultimate-multisite'),
			'type'  => 'header',
		];

		$fields['show_change_password'] = [
			'type'    => 'toggle',
			'title'   => __('Show Change Password', 'ultimate-multisite'),
			'desc'    => __('Toggle to show/hide the password link.', 'ultimate-multisite'),
			'tooltip' => '',
			'value'   => 1,
		];

		$fields['show_change_email'] = [
			'type'    => 'toggle',
			'title'   => __('Show Change Email', 'ultimate-multisite'),
			'desc'    => __('Toggle to show/hide the change email link.', 'ultimate-multisite'),
			'tooltip' => '',
			'value'   => 1,
		];

		$fields['show_change_default_site'] = [
			'type'    => 'toggle',
			'title'   => __('Show Change Default Site', 'ultimate-multisite'),
			'desc'    => __('Toggle to show/hide the change default site link.', 'ultimate-multisite'),
			'tooltip' => '',
			'value'   => 1,
		];

		$fields['show_change_payment_method'] = [
			'type'    => 'toggle',
			'title'   => __('Show Change Payment Method', 'ultimate-multisite'),
			'desc'    => __('Toggle to show/hide the option to change the current payment method.', 'ultimate-multisite'),
			'tooltip' => '',
			'value'   => 1,
		];

		$fields['redirect_after_delete'] = $this->get_page_search_field(
			__('Default', 'ultimate-multisite'),
			[
				'title'   => __('Redirect After Delete', 'ultimate-multisite'),
				'desc'    => __('The page to redirect user after delete current site.', 'ultimate-multisite'),
				'tooltip' => '',
			]
		);

		return $fields;
	}

	/**
	 * The list of keywords for this element.
	 *
	 * Return an array of strings with keywords describing this
	 * element. Gutenberg uses this to help customers find blocks.
	 *
	 * e.g.:
	 * return array(
	 *  'Ultimate Multisite',
	 *  'Actions',
	 *  'Form',
	 *  'Cart',
	 * );
	 *
	 * @since 2.0.0
	 * @return array
	 */
	public function keywords() {

		return [
			'WP Ultimo',
			'Ultimate Multisite',
			'Actions',
			'Form',
			'Cart',
		];
	}

	/**
	 * List of default parameters for the element.
	 *
	 * If you are planning to add controls using the fields,
	 * it might be a good idea to use this method to set defaults
	 * for the parameters you are expecting.
	 *
	 * These defaults will be used inside a 'wp_parse_args' call
	 * before passing the parameters down to the block render
	 * function and the shortcode render function.
	 *
	 * @since 2.0.0
	 * @return array
	 */
	public function defaults() {

		return [
			'show_change_password'       => 1,
			'show_change_email'          => 1,
			'show_change_default_site'   => 1,
			'show_change_payment_method' => 1,
			'redirect_after_delete'      => 0,
		];
	}

	/**
	 * Runs early on the request lifecycle as soon as we detect the shortcode is present.
	 *
	 * @since 2.0.0
	 * @return void
	 */
	public function setup() {

		$this->site = WP_Ultimo()->currents->get_site();

		if ( ! $this->site || ! $this->site->is_customer_allowed()) {
			$this->site = false;
		}

		$this->membership = WP_Ultimo()->currents->get_membership();

		if ( ! $this->membership) {
			$this->set_display(false);

			return;
		}
	}

	/**
	 * Allows the setup in the context of previews.
	 *
	 * @since 2.0.0
	 * @return void
	 */
	public function setup_preview() {

		$this->site = wu_mock_site();

		$this->membership = wu_mock_membership();
	}

	/**
	 * Overload the init to add site-related forms.
	 *
	 * @since 2.0.21
	 * @return void
	 */
	public function init() {

		parent::init();

		$this->register_forms();
	}

	/**
	 * Register forms
	 *
	 * @since 2.0.21
	 * @return void
	 */
	public function register_forms(): void {

		wu_register_form(
			'change_password',
			[
				'render'     => [$this, 'render_change_password'],
				'handler'    => [$this, 'handle_change_password'],
				'capability' => 'exist',
			]
		);

		wu_register_form(
			'change_email',
			[
				'render'     => [$this, 'render_change_email'],
				'handler'    => [$this, 'handle_change_email'],
				'capability' => 'exist',
			]
		);

		wu_register_form(
			'delete_site',
			[
				'render'     => [$this, 'render_delete_site'],
				'handler'    => [$this, 'handle_delete_site'],
				'capability' => 'exist',
			]
		);

		wu_register_form(
			'change_default_site',
			[
				'render'     => [$this, 'render_change_default_site'],
				'handler'    => [$this, 'handle_change_default_site'],
				'capability' => 'exist',
			]
		);

		wu_register_form(
			'change_payment_method',
			[
				'render'     => [$this, 'render_change_payment_method'],
				'handler'    => [$this, 'handle_change_payment_method'],
				'capability' => 'exist',
			]
		);

		wu_register_form(
			'cancel_membership',
			[
				'render'     => [$this, 'render_cancel_membership'],
				'handler'    => [$this, 'handle_cancel_membership'],
				'capability' => 'exist',
			]
		);

		wu_register_form(
			'resubscribe_membership',
			[
				'render'     => [$this, 'render_resubscribe_membership'],
				'handler'    => [$this, 'handle_resubscribe_membership'],
				'capability' => 'exist',
			]
		);
	}

	/**
	 * Returns the actions for the element. These can be filtered.
	 *
	 * @since 2.0.0
	 * @param array $atts Parameters of the block/shortcode.
	 * @return array
	 */
	public function get_actions($atts) {

		$actions = [];

		if (wu_membership_can_be_renewed($this->membership)) {
			$actions['resubscribe_membership'] = [
				'label'        => __('Resubscribe', 'ultimate-multisite'),
				'icon_classes' => 'dashicons-wu-refresh wu-align-middle',
				'classes'      => 'wubox wu-text-green-600',
				'href'         => wu_get_form_url(
					'resubscribe_membership',
					[
						'membership'   => $this->membership->get_hash(),
						'redirect_url' => $this->get_encoded_current_url(),
					]
				),
			];
		}

		$all_blogs = get_blogs_of_user(get_current_user_id());

		$is_template_switching_enabled = wu_get_setting('allow_template_switching', true);

		if ($is_template_switching_enabled &&
			$this->site && $this->site->has_limitations() &&
			Limit_Site_Templates::MODE_ASSIGN_TEMPLATE === $this->site->get_limitations()->site_templates->get_mode()) {
			$is_template_switching_enabled = false;
		}

		if ($is_template_switching_enabled && $this->site) {
			$actions['template_switching'] = [
				'label'        => __('Change Site Template', 'ultimate-multisite'),
				'icon_classes' => 'dashicons-wu-edit wu-align-middle',
				'href'         => add_query_arg(
					[
						'page' => 'wu-template-switching',
					],
					get_admin_url($this->site->get_id(), 'admin.php')
				),
			];
		}

		if (count($all_blogs) > 1 && wu_get_isset($atts, 'show_change_default_site')) {
			$actions['default_site'] = [
				'label'        => __('Change Default Site', 'ultimate-multisite'),
				'icon_classes' => 'dashicons-wu-edit wu-align-middle',
				'classes'      => 'wubox',
				'href'         => wu_get_form_url('change_default_site'),
			];
		}

		if (wu_get_isset($atts, 'show_change_password')) {
			$actions['change_password'] = [
				'label'        => __('Change Password', 'ultimate-multisite'),
				'icon_classes' => 'dashicons-wu-edit wu-align-middle',
				'classes'      => 'wubox',
				'href'         => wu_get_form_url('change_password'),
			];
		}

		if (wu_get_isset($atts, 'show_change_email')) {
			$actions['change_email'] = [
				'label'        => __('Change Email', 'ultimate-multisite'),
				'icon_classes' => 'dashicons-wu-edit wu-align-middle',
				'classes'      => 'wubox',
				'href'         => wu_get_form_url('change_email'),
			];
		}

		$payment_gateway = $this->membership ? $this->membership->get_gateway() : false;

		if (wu_get_isset($atts, 'show_change_payment_method') && $payment_gateway) {
			$gateway    = wu_get_gateway($payment_gateway);
			$change_url = $gateway ? $gateway->get_change_payment_method_url($this->membership) : null;

			if ($change_url) {
				$actions['change_payment_method'] = [
					'label'        => __('Change Payment Method', 'ultimate-multisite'),
					'icon_classes' => 'dashicons-wu-edit wu-align-middle',
					'classes'      => 'wubox',
					'href'         => wu_get_form_url(
						'change_payment_method',
						[
							'membership'   => $this->membership->get_hash(),
							'redirect_url' => $this->get_encoded_current_url(),
						]
					),
				];
			}
		}

		return apply_filters('wu_element_get_site_actions', $actions, $atts, $this->site, $this->membership);
	}

	/**
	 * Returns the current page URL, encoded to travel inside a form link.
	 *
	 * Form links are built with add_query_arg(), which does not encode values.
	 * A page with its own query string would otherwise leak that string into
	 * the form link and lose everything after the first "&" on the way back.
	 *
	 * @since 2.20.0
	 * @return string
	 */
	private function get_encoded_current_url(): string {

		return rawurlencode(wu_get_current_url());
	}

	/**
	 * Returns the danger actions actions for the element. These can be filtered.
	 *
	 * @since 2.0.21
	 * @param array $atts Parameters of the block/shortcode.
	 * @return array
	 */
	public function get_danger_zone_actions($atts) {

		$actions = [];

		if ($this->site) {
			$actions = array_merge(
				[
					'delete_site' => [
						'label'        => __('Delete Site', 'ultimate-multisite'),
						'icon_classes' => 'dashicons-wu-edit wu-align-middle',
						'classes'      => 'wubox wu-text-red-500',
						'href'         => wu_get_form_url(
							'delete_site',
							[
								'site'         => $this->site->get_hash(),
								'redirect_url' => $atts['redirect_after_delete'] ? get_page_link($atts['redirect_after_delete']) : (is_admin() ? user_admin_url() : get_permalink()),
							]
						),
					],
				],
				$actions
			);
		}

		/*
		 * A lapsed membership without a gateway subscription has nothing left to
		 * cancel; its customer is offered to resubscribe instead. An expired
		 * membership can still have a live subscription (for example Stripe
		 * `past_due`, which keeps retrying payment), so cancellation stays
		 * available while a subscription exists. Cancelled memberships never
		 * show it.
		 */
		$has_gateway_subscription = $this->membership && '' !== (string) $this->membership->get_gateway_subscription_id();

		if ($this->membership && $this->membership->is_recurring() && Membership_Status::CANCELLED !== $this->membership->get_status()
			&& (! wu_membership_can_be_renewed($this->membership) || $has_gateway_subscription)) {
			$actions = array_merge(
				[
					'cancel_membership' => [
						'label'        => __('Cancel Membership', 'ultimate-multisite'),
						'icon_classes' => 'dashicons-wu-edit wu-align-middle',
						'classes'      => 'wubox wu-text-red-500',
						'href'         => wu_get_form_url(
							'cancel_membership',
							[
								'membership'   => $this->membership->get_hash(),
								'redirect_url' => $this->get_encoded_current_url(),
							]
						),
					],
				],
				$actions
			);
		}

		return apply_filters('wu_element_get_danger_zone_site_actions', $actions);
	}

	/**
	 * Renders the delete site modal.
	 *
	 * @since 2.0.21
	 * @return void
	 */
	public function render_delete_site(): void {

		$site = wu_get_site_by_hash(wu_request('site'));

		$error = '';

		if ( ! $site) {
			$error = __('Site not selected.', 'ultimate-multisite');
		}

		$customer = wu_get_current_customer();

		// A missing site has no owner to compare against.
		if ( ! $error && (! $customer || $customer->get_id() !== $site->get_customer_id())) {
			$error = __('You are not allowed to do this.', 'ultimate-multisite');
		}

		if ( ! empty($error)) {
			$error_field = [
				'error_message' => [
					'type' => 'note',
					'desc' => $error,
				],
			];

			$form = new \WP_Ultimo\UI\Form(
				'change_password',
				$error_field,
				[
					'views'                 => 'admin-pages/fields',
					'classes'               => 'wu-modal-form wu-widget-list wu-striped wu-m-0 wu-mt-0',
					'field_wrapper_classes' => 'wu-w-full wu-box-border wu-items-center wu-flex wu-justify-between wu-p-4 wu-m-0 wu-border-t wu-border-l-0 wu-border-r-0 wu-border-b-0 wu-border-gray-300 wu-border-solid',
				]
			);

			$form->render();

			return;
		}

		$fields = [
			'site'          => [
				'type'  => 'hidden',
				'value' => wu_request('site'),
			],
			'redirect_url'  => [
				'type'  => 'hidden',
				'value' => wu_request('redirect_url'),
			],
			'confirm'       => [
				'type'      => 'toggle',
				'title'     => __('Confirm Site Deletion', 'ultimate-multisite'),
				'desc'      => __('This action can not be undone.', 'ultimate-multisite'),
				'html_attr' => [
					'v-model' => 'confirmed',
				],
			],
			'submit_button' => [
				'type'            => 'submit',
				'title'           => __('Delete Site', 'ultimate-multisite'),
				'placeholder'     => __('Delete Site', 'ultimate-multisite'),
				'value'           => 'save',
				'classes'         => 'button button-primary wu-w-full',
				'wrapper_classes' => 'wu-items-end',
				'html_attr'       => [
					'v-bind:disabled' => '!confirmed',
				],
			],
		];

		$form = new \WP_Ultimo\UI\Form(
			'change_password',
			$fields,
			[
				'views'                 => 'admin-pages/fields',
				'classes'               => 'wu-modal-form wu-widget-list wu-striped wu-m-0 wu-mt-0',
				'field_wrapper_classes' => 'wu-w-full wu-box-border wu-items-center wu-flex wu-justify-between wu-p-4 wu-m-0 wu-border-t wu-border-l-0 wu-border-r-0 wu-border-b-0 wu-border-gray-300 wu-border-solid',
				'html_attr'             => [
					'data-wu-app' => 'change_password',
					'data-state'  => wu_convert_to_state(
						[
							'confirmed' => false,
						]
					),
				],
			]
		);

		$form->render();
	}

	/**
	 * Handles the delete site modal.
	 *
	 * @since 2.0.21
	 *
	 * @return void|\WP_Error Void or WP_Error.
	 */
	public function handle_delete_site() {

		if ( ! wu_request('confirm')) {
			return new \WP_Error('not-confirmed', __('Please confirm the site deletion.', 'ultimate-multisite'));
		}

		global $wpdb;

		$site = wu_get_site_by_hash(wu_request('site'));

		if ( ! $site || ! $site->is_customer_allowed()) {
			return new \WP_Error('error', __('An unexpected error happened.', 'ultimate-multisite'));
		}

		$customer = wu_get_current_customer();

		if ( ! $customer || $customer->get_id() !== $site->get_customer_id()) {
			return new \WP_Error('error', __('You are not allowed to do this.', 'ultimate-multisite'));
		}

		$wpdb->query('START TRANSACTION'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		try {
			$saved = $site->delete();

			if (is_wp_error($saved)) {
				return $saved;
			}
		} catch (\Throwable $e) {
			$wpdb->query('ROLLBACK'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

			return new \WP_Error('exception', $e->getMessage());
		}

		$wpdb->query('COMMIT'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$redirect_url = wu_request('redirect_url');

		$redirect_url = add_query_arg(
			[
				'site_deleted' => true,
			],
			wu_request('redirect_url') ?? user_admin_url()
		);

		wp_send_json_success(
			[
				'redirect_url' => $redirect_url,
			]
		);
	}

	/**
	 * Renders the change password modal.
	 *
	 * @since 2.0.21
	 * @return void
	 */
	public function render_change_password(): void {

		$fields = [
			'password'          => [
				'type'        => 'password',
				'title'       => __('Current Password', 'ultimate-multisite'),
				'placeholder' => __('******', 'ultimate-multisite'),
			],
			'new_password'      => [
				'type'        => 'password',
				'title'       => __('New Password', 'ultimate-multisite'),
				'placeholder' => __('******', 'ultimate-multisite'),
				'meter'       => true,
			],
			'new_password_conf' => [
				'type'        => 'password',
				'placeholder' => __('******', 'ultimate-multisite'),
				'title'       => __('Confirm New Password', 'ultimate-multisite'),
			],
			'submit_button'     => [
				'type'            => 'submit',
				'title'           => __('Reset Password', 'ultimate-multisite'),
				'value'           => 'save',
				'classes'         => 'button button-primary wu-w-full',
				'wrapper_classes' => 'wu-items-end',
				'html_attr'       => [],
			],
		];

		$form = new \WP_Ultimo\UI\Form(
			'change_password',
			$fields,
			[
				'views'                 => 'admin-pages/fields',
				'classes'               => 'wu-modal-form wu-widget-list wu-striped wu-m-0 wu-mt-0',
				'field_wrapper_classes' => 'wu-w-full wu-box-border wu-items-center wu-flex wu-justify-between wu-p-4 wu-m-0 wu-border-t wu-border-l-0 wu-border-r-0 wu-border-b-0 wu-border-gray-300 wu-border-solid',
				'html_attr'             => [
					'data-wu-app' => 'change_password',
					'data-state'  => wu_convert_to_state(),
				],
			]
		);

		$form->render();
	}

	/**
	 * Handles the password reset form.
	 *
	 * @since 2.0.21
	 * @return void
	 */
	public function handle_change_password(): void {

		$user = wp_get_current_user();

		if ( ! $user) {
			$error = new \WP_Error('user-dont-exist', __('Something went wrong.', 'ultimate-multisite'));

			wp_send_json_error($error);
		}

		$current_password = wu_request('password');

		if ( ! wp_check_password($current_password, $user->user_pass, $user->ID)) {
			$error = new \WP_Error('wrong-password', __('Your current password is wrong.', 'ultimate-multisite'));

			wp_send_json_error($error);
		}

		$new_password      = wu_request('new_password');
		$new_password_conf = wu_request('new_password_conf');

		if ( ! $new_password || strlen((string) $new_password) < 6) {
			$error = new \WP_Error('password-min-length', __('The new password must be at least 6 characters long.', 'ultimate-multisite'));

			wp_send_json_error($error);
		}

		if ($new_password !== $new_password_conf) {
			$error = new \WP_Error('passwords-dont-match', __('New passwords do not match.', 'ultimate-multisite'));

			wp_send_json_error($error);
		}

		reset_password($user, $new_password);

		// Log-in again.
		wp_set_auth_cookie($user->ID);
		wp_set_current_user($user->ID);
		do_action('wp_login', $user->user_login, $user); // PHPCS:ignore WordPress.NamingConventions
		$referer = isset($_SERVER['HTTP_REFERER']) ? sanitize_url(wp_unslash($_SERVER['HTTP_REFERER'])) : '';

		wp_send_json_success(
			[
				'redirect_url' => add_query_arg('updated', 1, $referer),
			]
		);
	}

	/**
	 * Renders the change email modal.
	 *
	 * @since 2.3.0
	 * @return void
	 */
	public function render_change_email(): void {

		$user = wp_get_current_user();

		$fields = [
			'current_email'  => [
				'type'      => 'text',
				'title'     => __('Current Email', 'ultimate-multisite'),
				'value'     => $user->user_email,
				'html_attr' => [
					'disabled' => 'disabled',
				],
			],
			'password'       => [
				'type'        => 'password',
				'title'       => __('Current Password', 'ultimate-multisite'),
				'placeholder' => __('******', 'ultimate-multisite'),
				'desc'        => __('Enter your password to confirm this change.', 'ultimate-multisite'),
			],
			'new_email'      => [
				'type'        => 'email',
				'title'       => __('New Email', 'ultimate-multisite'),
				'placeholder' => __('newemail@example.com', 'ultimate-multisite'),
			],
			'new_email_conf' => [
				'type'        => 'email',
				'placeholder' => __('newemail@example.com', 'ultimate-multisite'),
				'title'       => __('Confirm New Email', 'ultimate-multisite'),
			],
			'submit_button'  => [
				'type'            => 'submit',
				'title'           => __('Change Email', 'ultimate-multisite'),
				'value'           => 'save',
				'classes'         => 'button button-primary wu-w-full',
				'wrapper_classes' => 'wu-items-end',
				'html_attr'       => [],
			],
		];

		$form = new \WP_Ultimo\UI\Form(
			'change_email',
			$fields,
			[
				'views'                 => 'admin-pages/fields',
				'classes'               => 'wu-modal-form wu-widget-list wu-striped wu-m-0 wu-mt-0',
				'field_wrapper_classes' => 'wu-w-full wu-box-border wu-items-center wu-flex wu-justify-between wu-p-4 wu-m-0 wu-border-t wu-border-l-0 wu-border-r-0 wu-border-b-0 wu-border-gray-300 wu-border-solid',
				'html_attr'             => [
					'data-wu-app' => 'change_email',
					'data-state'  => wu_convert_to_state(),
				],
			]
		);

		$form->render();
	}

	/**
	 * Handles the email change form.
	 *
	 * @since 2.3.0
	 * @return void
	 */
	public function handle_change_email(): void {

		$user = wp_get_current_user();

		if ( ! $user) {
			$error = new \WP_Error('user-dont-exist', __('Something went wrong.', 'ultimate-multisite'));

			wp_send_json_error($error);
		}

		$current_password = wu_request('password');

		if ( ! wp_check_password($current_password, $user->user_pass, $user->ID)) {
			$error = new \WP_Error('wrong-password', __('Your current password is wrong.', 'ultimate-multisite'));

			wp_send_json_error($error);
		}

		$new_email      = wu_request('new_email');
		$new_email_conf = wu_request('new_email_conf');

		if ( ! $new_email || ! is_email($new_email)) {
			$error = new \WP_Error('invalid-email', __('Please enter a valid email address.', 'ultimate-multisite'));

			wp_send_json_error($error);
		}

		if ($new_email !== $new_email_conf) {
			$error = new \WP_Error('emails-dont-match', __('Email addresses do not match.', 'ultimate-multisite'));

			wp_send_json_error($error);
		}

		if (strtolower($new_email) === strtolower($user->user_email)) {
			$error = new \WP_Error('same-email', __('The new email address is the same as your current email.', 'ultimate-multisite'));

			wp_send_json_error($error);
		}

		// Check if email is already in use by another user.
		$existing_user = get_user_by('email', $new_email);

		if ($existing_user && $existing_user->ID !== $user->ID) {
			$error = new \WP_Error('email-exists', __('This email address is already in use.', 'ultimate-multisite'));

			wp_send_json_error($error);
		}

		// Update WordPress user email.
		$user_id = wp_update_user(
			[
				'ID'         => $user->ID,
				'user_email' => $new_email,
			]
		);

		if (is_wp_error($user_id)) {
			wp_send_json_error($user_id);
		}

		// Customer::get_email_address() reads the linked WordPress user's email.

		$referer = isset($_SERVER['HTTP_REFERER']) ? sanitize_url(wp_unslash($_SERVER['HTTP_REFERER'])) : '';

		wp_send_json_success(
			[
				'redirect_url' => add_query_arg('updated', 1, $referer),
			]
		);
	}

	/**
	 * Renders the change current site modal.
	 *
	 * @since 2.0.21
	 * @return void
	 */
	public function render_change_default_site(): void {

		$all_blogs = get_blogs_of_user(get_current_user_id());

		$option_blogs = [];

		foreach ($all_blogs as $key => $blog) {
			$option_blogs[ $blog->userblog_id ] = get_home_url($blog->userblog_id);
		}

		$primary_blog = get_user_meta(get_current_user_id(), 'primary_blog', true);

		$fields = [
			'new_primary_site' => [
				'type'      => 'select',
				'title'     => __('Primary Site', 'ultimate-multisite'),
				'desc'      => __('Change the primary site of your network.', 'ultimate-multisite'),
				'options'   => $option_blogs,
				'value'     => $primary_blog,
				'html_attr' => [
					'v-model' => 'new_primary_site',
				],
			],
			'submit_button'    => [
				'type'            => 'submit',
				'title'           => __('Change Default Site', 'ultimate-multisite'),
				'value'           => 'save',
				'classes'         => 'button button-primary wu-w-full',
				'wrapper_classes' => 'wu-items-end',
				'html_attr'       => [
					'v-bind:disabled' => 'new_primary_site === "' . $primary_blog . '"',
				],
			],
		];

		$form = new \WP_Ultimo\UI\Form(
			'change_default_site',
			$fields,
			[
				'views'                 => 'admin-pages/fields',
				'classes'               => 'wu-modal-form wu-widget-list wu-striped wu-m-0 wu-mt-0',
				'field_wrapper_classes' => 'wu-w-full wu-box-border wu-items-center wu-flex wu-justify-between wu-p-4 wu-m-0 wu-border-t wu-border-l-0 wu-border-r-0 wu-border-b-0 wu-border-gray-300 wu-border-solid',
				'html_attr'             => [
					'data-wu-app' => 'change_default_site',
					'data-state'  => wu_convert_to_state(
						[
							'new_primary_site' => $primary_blog,
						]
					),
				],
			]
		);

		$form->render();
	}

	/**
	 * Handles the change default site form.
	 *
	 * @since 2.0.21
	 * @return void
	 */
	public function handle_change_default_site(): void {

		$new_primary_site = wu_request('new_primary_site');

		if ( ! is_scalar($new_primary_site) || ! ctype_digit((string) $new_primary_site) || ! isset(get_blogs_of_user(get_current_user_id())[ (int) $new_primary_site ])) {
			wp_send_json_error(new \WP_Error('invalid-site', __('Please select a site from your account.', 'ultimate-multisite')));

			return;
		}

		if ($new_primary_site) {
			update_user_meta(get_current_user_id(), 'primary_blog', $new_primary_site);
			$referer = isset($_SERVER['HTTP_REFERER']) ? sanitize_url(wp_unslash($_SERVER['HTTP_REFERER'])) : '';

			wp_send_json_success(
				[
					'redirect_url' => add_query_arg('updated', 1, $referer),
				]
			);
		}

		$error = new \WP_Error('no-site-selected', __('You need to select a new primary site.', 'ultimate-multisite'));

		wp_send_json_error($error);
	}

	/**
	 * Renders the change payment method modal.
	 *
	 * Shows a description and a button that redirects the customer
	 * to the gateway's payment method update page.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public function render_change_payment_method(): void {

		$membership = wu_get_membership_by_hash(wu_request('membership'));

		$error = '';

		if ( ! $membership) {
			$error = __('Membership not selected.', 'ultimate-multisite');
		}

		$customer = wu_get_current_customer();

		if ( ! $error && ! is_super_admin() && (! $customer || $customer->get_id() !== $membership->get_customer_id())) {
			$error = __('You are not allowed to do this.', 'ultimate-multisite');
		}

		$gateway_id = $membership ? $membership->get_gateway() : '';
		$gateway    = ! empty($gateway_id) ? wu_get_gateway($gateway_id) : null;
		$change_url = $gateway ? $gateway->get_change_payment_method_url($membership) : null;

		if ( ! $error && ! $change_url) {
			$error = __('This payment method does not support online changes.', 'ultimate-multisite');
		}

		// Store redirect URL so gateways can redirect back after payment method change.
		$redirect_url = wu_request('redirect_url', '');

		if ($redirect_url) {
			update_user_meta(get_current_user_id(), '_wu_change_payment_redirect', esc_url_raw($redirect_url));
		}

		if ( ! empty($error)) {
			$error_field = [
				'error_message' => [
					'type' => 'note',
					'desc' => $error,
				],
			];

			$form = new \WP_Ultimo\UI\Form(
				'change_payment_method',
				$error_field,
				[
					'views'                 => 'admin-pages/fields',
					'classes'               => 'wu-modal-form wu-widget-list wu-striped wu-m-0 wu-mt-0',
					'field_wrapper_classes' => 'wu-w-full wu-box-border wu-items-center wu-flex wu-justify-between wu-p-4 wu-m-0 wu-border-t wu-border-l-0 wu-border-r-0 wu-border-b-0 wu-border-gray-300 wu-border-solid',
				]
			);

			$form->render();

			return;
		}

		$payment_info = $gateway->get_payment_method_display($membership);

		$description = __('You will be redirected to update your payment details.', 'ultimate-multisite');

		if ($payment_info) {
			$description = sprintf(
				/* translators: 1: card brand (e.g. Visa), 2: last 4 digits */
				__('Your current payment method is %1$s ending in %2$s.<br />', 'ultimate-multisite'),
				'<strong>' . esc_html($payment_info['brand']) . '</strong>',
				'<strong>' . esc_html($payment_info['last4']) . '</strong>'
			) . $description;
		}

		$fields = [
			'description'   => [
				'type' => 'note',
				'desc' => $description,
			],
			'submit_button' => [
				'type'            => 'link',
				'display_value'   => __('Change Payment Method', 'ultimate-multisite'),
				'classes'         => 'button button-primary wu-w-full wu-text-center',
				'wrapper_classes' => 'wu-items-end',
				'html_attr'       => [
					'href'   => $change_url,
					'target' => '_top',
				],
			],
		];

		$form = new \WP_Ultimo\UI\Form(
			'change_payment_method',
			$fields,
			[
				'views'                 => 'admin-pages/fields',
				'classes'               => 'wu-modal-form wu-widget-list wu-striped wu-m-0 wu-mt-0',
				'field_wrapper_classes' => 'wu-w-full wu-box-border wu-items-center wu-flex wu-justify-between wu-p-4 wu-m-0 wu-border-t wu-border-l-0 wu-border-r-0 wu-border-b-0 wu-border-gray-300 wu-border-solid',
			]
		);

		$form->render();
	}

	/**
	 * Handles the change payment method form.
	 *
	 * This is a no-op since the modal just redirects via a link button.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public function handle_change_payment_method(): void {}

	/**
	 * Renders the cancel payment method modal.
	 *
	 * @since 2.1.2
	 * @return void
	 */
	public function render_cancel_membership(): void {

		$membership = wu_get_membership_by_hash(wu_request('membership'));

		$error = '';

		if ( ! $membership) {
			$error = __('Membership not selected.', 'ultimate-multisite');
		}

		$customer = wu_get_current_customer();

		// A missing membership has no owner to compare against.
		if ( ! $error && ! is_super_admin() && (! $customer || $customer->get_id() !== $membership->get_customer_id())) {
			$error = __('You are not allowed to do this.', 'ultimate-multisite');
		}

		if ( ! empty($error)) {
			$error_field = [
				'error_message' => [
					'type' => 'note',
					'desc' => $error,
				],
			];

			$form = new \WP_Ultimo\UI\Form(
				'cancel_membership',
				$error_field,
				[
					'views'                 => 'admin-pages/fields',
					'classes'               => 'wu-modal-form wu-widget-list wu-striped wu-m-0 wu-mt-0',
					'field_wrapper_classes' => 'wu-w-full wu-box-border wu-items-center wu-flex wu-justify-between wu-p-4 wu-m-0 wu-border-t wu-border-l-0 wu-border-r-0 wu-border-b-0 wu-border-gray-300 wu-border-solid',
				]
			);

			$form->render();

			return;
		}

		$fields = [
			'membership'               => [
				'type'  => 'hidden',
				'value' => wu_request('membership'),
			],
			'redirect_url'             => [
				'type'  => 'hidden',
				'value' => wu_request('redirect_url'),
			],
			'cancellation_reason'      => [
				'type'      => 'select',
				'title'     => __('Please tell us why you are cancelling.', 'ultimate-multisite'),
				'desc'      => __('We would love your feedback.', 'ultimate-multisite'),
				'html_attr' => [
					'v-model' => 'cancellation_reason',
				],
				'default'   => '',
				'options'   => [
					''                 => __('Select a reason', 'ultimate-multisite'),
					'unused'           => __('I no longer need it', 'ultimate-multisite'),
					'too_expensive'    => __('It\'s too expensive', 'ultimate-multisite'),
					'missing_features' => __('I need more features', 'ultimate-multisite'),
					'switched_service' => __('Switched to another service', 'ultimate-multisite'),
					'customer_service' => __('Customer support is less than expected', 'ultimate-multisite'),
					'too_complex'      => __('Too complex', 'ultimate-multisite'),
					'other'            => __('Other', 'ultimate-multisite'),
				],
			],
			'cancellation_explanation' => [
				'type'              => 'textarea',
				'title'             => __('Please provide additional details.', 'ultimate-multisite'),
				'wrapper_html_attr' => [
					'v-show' => 'cancellation_reason === "other"',
				],
			],
			'wu-when'                  => [
				'type'  => 'hidden',
				'value' => base64_encode('init'), // phpcs:ignore
			],
			'confirm'                  => [
				'type'      => 'text',
				'title'     => __('Type <code class="wu-text-red-600">CANCEL</code> to confirm this membership cancellation.', 'ultimate-multisite'),
				'html_attr' => [
					'v-model' => 'confirmation',
				],
			],
		];

		$next_charge = false;

		if ($membership->is_recurring() && ($membership->is_active() || $membership->get_status() === Membership_Status::TRIALING)) {
			$next_charge = strtotime($membership->get_date_expiration());
		}

		if ($next_charge && $next_charge > time()) {
			$fields['next_charge'] = [
				'type' => 'note',
				// translators: %s: Next charge date.
				'desc' => sprintf(__('Your sites will stay working until %s.', 'ultimate-multisite'), date_i18n(get_option('date_format'), $next_charge)),
			];
		}

		$fields['submit_button'] = [
			'type'            => 'submit',
			'title'           => __('Cancel Membership', 'ultimate-multisite'),
			'placeholder'     => __('Cancel Membership', 'ultimate-multisite'),
			'value'           => 'save',
			'classes'         => 'button button-primary wu-w-full',
			'wrapper_classes' => 'wu-items-end',
			'html_attr'       => [
				'v-bind:disabled' => 'confirmation !== "' . __('CANCEL', 'ultimate-multisite') . '" || cancellation_reason === ""',
			],
		];

		$form = new \WP_Ultimo\UI\Form(
			'cancel_membership',
			$fields,
			[
				'views'                 => 'admin-pages/fields',
				'classes'               => 'wu-modal-form wu-widget-list wu-striped wu-m-0 wu-mt-0',
				'field_wrapper_classes' => 'wu-w-full wu-box-border wu-items-center wu-flex wu-justify-between wu-p-4 wu-m-0 wu-border-t wu-border-l-0 wu-border-r-0 wu-border-b-0 wu-border-gray-300 wu-border-solid',
				'html_attr'             => [
					'data-wu-app' => 'cancel_membership',
					'data-state'  => wu_convert_to_state(
						[
							'confirmation'        => '',
							'cancellation_reason' => '',
						]
					),
				],
			]
		);

		$form->render();
	}

	/**
	 * Handles the payment method cancellation.
	 *
	 * @since 2.1.2
	 * @return void
	 */
	public function handle_cancel_membership(): void {

		$membership = wu_get_membership_by_hash(wu_request('membership'));

		if ( ! $membership) {
			$error = new \WP_Error('error', __('An unexpected error happened.', 'ultimate-multisite'));

			wp_send_json_error($error);

			return;
		}

		$customer = wu_get_current_customer();

		if ( ! is_super_admin() && (! $customer || $customer->get_id() !== $membership->get_customer_id())) {
			$error = new \WP_Error('error', __('You are not allowed to do this.', 'ultimate-multisite'));

			wp_send_json_error($error);

			return;
		}

		$cancellation_options = [
			'unused'           => __('I no longer need it', 'ultimate-multisite'),
			'too_expensive'    => __('It\'s too expensive', 'ultimate-multisite'),
			'missing_features' => __('I need more features', 'ultimate-multisite'),
			'switched_service' => __('Switched to another service', 'ultimate-multisite'),
			'customer_service' => __('Customer support is less than expected', 'ultimate-multisite'),
			'too_complex'      => __('Too complex', 'ultimate-multisite'),
			'other'            => wu_request('cancellation_explanation'),
		];

		if (__('CANCEL', 'ultimate-multisite') !== wu_request('confirm')) {
			wp_send_json_error(new \WP_Error('not-confirmed', __('Please type CANCEL to confirm the membership cancellation.', 'ultimate-multisite')));

			return;
		}

		$reason_key = wu_request('cancellation_reason', '');

		if ( ! is_string($reason_key) || ! array_key_exists($reason_key, $cancellation_options)) {
			wp_send_json_error(new \WP_Error('invalid-reason', __('Please select a cancellation reason.', 'ultimate-multisite')));

			return;
		}

		$reason = $cancellation_options[ $reason_key ];
		try {
			/*
			 * Cancel the subscription on the payment gateway before
			 * cancelling the membership. This ensures the external
			 * subscription (e.g., WooCommerce Subscriptions, Stripe)
			 * is properly cancelled and won't continue to charge.
			 */
			$gateway_id = $membership->get_gateway();

			if ( ! empty($gateway_id)) {
				$gateway = wu_get_gateway($gateway_id);

				if ($gateway) {
					$gateway->process_cancellation($membership, $customer);
				}
			}

			$membership->cancel($reason);
		} catch (\Exception $e) {
			wp_send_json_error(
				array(
					'code'    => 'error',
					'message' => $e->getMessage(),
				)
			);
		}

		$redirect_url = wu_request('redirect_url');

		$redirect_url = add_query_arg(
			[
				'payment_gateway_cancelled' => true,
			],
			! empty($redirect_url) ? $redirect_url : user_admin_url()
		);

		wp_send_json_success(
			[
				'redirect_url' => $redirect_url,
			]
		);
	}

	/**
	 * Renders the resubscribe membership modal.
	 *
	 * Shown when a customer's membership is cancelled and they want to rejoin.
	 * Displays the previous plan details and a confirmation button that redirects
	 * to the registration/checkout page pre-filled with the same plan.
	 *
	 * @since 2.0.0
	 * @return void
	 */
	public function render_resubscribe_membership(): void {

		$membership = wu_get_membership_by_hash(wu_request('membership'));

		$error = '';

		if ( ! $membership) {
			$error = __('Membership not selected.', 'ultimate-multisite');
		}

		$customer = wu_get_current_customer();

		// A missing membership has no owner to compare against.
		if ( ! $error && ! is_super_admin() && (! $customer || $customer->get_id() !== $membership->get_customer_id())) {
			$error = __('You are not allowed to do this.', 'ultimate-multisite');
		}

		if ( ! empty($error)) {
			$error_field = [
				'error_message' => [
					'type' => 'note',
					'desc' => $error,
				],
			];

			$form = new \WP_Ultimo\UI\Form(
				'resubscribe_membership',
				$error_field,
				[
					'views'                 => 'admin-pages/fields',
					'classes'               => 'wu-modal-form wu-widget-list wu-striped wu-m-0 wu-mt-0',
					'field_wrapper_classes' => 'wu-w-full wu-box-border wu-items-center wu-flex wu-justify-between wu-p-4 wu-m-0 wu-border-t wu-border-l-0 wu-border-r-0 wu-border-b-0 wu-border-gray-300 wu-border-solid',
				]
			);

			$form->render();

			return;
		}

		$plan      = wu_get_product($membership->get_plan_id());
		$plan_name = $plan ? $plan->get_name() : __('your previous plan', 'ultimate-multisite');

		$fields = [
			'membership'   => [
				'type'  => 'hidden',
				'value' => wu_request('membership'),
			],
			'redirect_url' => [
				'type'  => 'hidden',
				'value' => wu_request('redirect_url'),
			],
			'plan_info'    => [
				'type' => 'note',
				// translators: %s: Plan name.
				'desc' => sprintf(__('You are about to resubscribe to <strong>%s</strong>. You will be taken to the checkout page to complete your subscription.', 'ultimate-multisite'), esc_html($plan_name)),
			],
		];

		$fields['submit_button'] = [
			'type'            => 'submit',
			'title'           => __('Resubscribe', 'ultimate-multisite'),
			'placeholder'     => __('Resubscribe', 'ultimate-multisite'),
			'value'           => 'save',
			'classes'         => 'button button-primary wu-w-full',
			'wrapper_classes' => 'wu-items-end',
		];

		$form = new \WP_Ultimo\UI\Form(
			'resubscribe_membership',
			$fields,
			[
				'views'                 => 'admin-pages/fields',
				'classes'               => 'wu-modal-form wu-widget-list wu-striped wu-m-0 wu-mt-0',
				'field_wrapper_classes' => 'wu-w-full wu-box-border wu-items-center wu-flex wu-justify-between wu-p-4 wu-m-0 wu-border-t wu-border-l-0 wu-border-r-0 wu-border-b-0 wu-border-gray-300 wu-border-solid',
			]
		);

		$form->render();
	}

	/**
	 * Handles the resubscribe membership form submission.
	 *
	 * Redirects the customer to the registration/checkout page pre-filled with
	 * their previous plan so they can complete a new subscription.
	 *
	 * @since 2.0.0
	 * @return void
	 */
	public function handle_resubscribe_membership(): void {

		$membership = wu_get_membership_by_hash(wu_request('membership'));

		if ( ! $membership) {
			$error = new \WP_Error('error', __('An unexpected error happened.', 'ultimate-multisite'));

			wp_send_json_error($error);

			return;
		}

		$customer = wu_get_current_customer();

		if ( ! is_super_admin() && (! $customer || $customer->get_id() !== $membership->get_customer_id())) {
			$error = new \WP_Error('error', __('You are not allowed to do this.', 'ultimate-multisite'));

			wp_send_json_error($error);

			return;
		}

		$plan = wu_get_product($membership->get_plan_id());

		if ( ! $plan) {
			$error = new \WP_Error('error', __('The plan associated with this membership could not be found.', 'ultimate-multisite'));

			wp_send_json_error($error);

			return;
		}

		/*
		 * Reuse the existing membership, rather than starting a new site signup.
		 * Reactivation carts restore the original products themselves. Passing
		 * product slugs in GET conflicts with the form's product IDs in POST.
		 */
		$checkout_url = wu_get_membership_update_url($membership);

		// Preselect the required product field without conflicting GET products.
		$session            = wu_get_session('signup');
		$signup             = (array) $session->get('signup');
		$signup['products'] = [$plan->get_id()];
		$session->set('signup', $signup);
		$session->commit();

		$checkout_url = add_query_arg(
			[
				'wu_resubscribe' => $membership->get_hash(),
			],
			$checkout_url
		);

		/**
		 * Filters the resubscription checkout URL.
		 *
		 * Allows third-party code to modify the URL the customer is redirected to
		 * when resubscribing after a cancellation.
		 *
		 * @since 2.0.0
		 *
		 * @param string                       $checkout_url The checkout URL.
		 * @param \WP_Ultimo\Models\Membership $membership   The cancelled membership.
		 * @param \WP_Ultimo\Models\Product    $plan         The plan to resubscribe to.
		 */
		$checkout_url = apply_filters('wu_resubscribe_checkout_url', $checkout_url, $membership, $plan);

		wp_send_json_success(
			[
				'redirect_url' => $checkout_url,
			]
		);
	}

	/**
	 * The content to be output on the screen.
	 *
	 * Should return HTML markup to be used to display the block.
	 * This method is shared between the block render method and
	 * the shortcode implementation.
	 *
	 * @since 2.0.0
	 *
	 * @param array       $atts Parameters of the block/shortcode.
	 * @param string|null $content The content inside the shortcode.
	 * @return void
	 */
	public function output($atts, $content = null) {

		$atts['actions'] = $this->get_actions($atts);

		$atts['danger_zone_actions'] = $this->get_danger_zone_actions($atts);

		wu_get_template('dashboard-widgets/site-actions', $atts);
	}
}
