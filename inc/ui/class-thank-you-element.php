<?php
/**
 * Adds the Thank_You_Element UI to the Admin Panel.
 *
 * @package WP_Ultimo
 * @subpackage UI
 * @since 2.0.0
 */

namespace WP_Ultimo\UI;

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Adds the Thank You Element UI to the Admin Panel.
 *
 * @since 2.0.0
 */
class Thank_You_Element extends Base_Element {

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
	public $id = 'thank-you';

	/**
	 * The payment object.
	 *
	 * @since 2.0.0
	 * @var \WP_Ultimo\Payment
	 */
	protected $payment;

	/**
	 * The membership object.
	 *
	 * @since 2.0.0
	 * @var \WP_Ultimo\Membership
	 */
	protected $membership;

	/**
	 * The customer object.
	 *
	 * @since 2.0.0
	 * @var \WP_Ultimo\Customer
	 */
	protected $customer;

	/**
	 * The checkout form which rendered this thank you page.
	 *
	 * @since 2.17.4
	 * @var \WP_Ultimo\Models\Checkout_Form|null
	 */
	protected $checkout_form;

	/**
	 * Sets the checkout form before thank-you scripts are registered.
	 *
	 * @since 2.17.4
	 * @param \WP_Ultimo\Models\Checkout_Form|false|null $checkout_form Checkout form context.
	 * @return void
	 */
	public function set_checkout_form($checkout_form): void {

		$this->checkout_form = $checkout_form instanceof \WP_Ultimo\Models\Checkout_Form ? $checkout_form : null;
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
	 * Replace the register page title with the Thank you title.
	 *
	 * @since 2.0.0
	 *
	 * @param array $title_parts The title parts.
	 * @return array
	 */
	public function replace_page_title($title_parts) {

		$title_parts['title'] = $this->get_title();

		return $title_parts;
	}

	/**
	 * Maybe clear the title at the content level.
	 *
	 * @since 2.0.0
	 *
	 * @param string $title The page title.
	 * @param int    $id The post/page id.
	 * @return string
	 */
	public function maybe_replace_page_title($title, $id) {

		global $post;

		if ($post && $post->ID === $id) {
			return '';
		}

		return $title;
	}

	/**
	 * Register additional scripts for the thank you page.
	 *
	 * @since 2.0.0
	 * @return void
	 */
	public function register_scripts() {

		$has_pending_site = $this->membership ? (bool) $this->membership->get_pending_site() : false;
		$is_publishing    = $has_pending_site ? $this->membership->get_pending_site()->is_publishing() : false;
		$checkout_handoff = $this->get_checkout_handoff_settings();

		$asset = $this->uses_provisioning_enhancement() ? 'checkout-provisioning.js' : 'thank-you.js';
		wp_register_script('wu-thank-you', wu_get_asset($asset, 'js'), ['wu-vue', 'wu-provisioning-progress'], wu_get_version(), true);

		wp_localize_script(
			'wu-thank-you',
			'wu_thank_you',
			[
				'creating'                        => $is_publishing,
				'has_pending_site'                => $has_pending_site,
				'next_queue'                      => wu_get_next_queue_run(),
				'ajaxurl'                         => admin_url('admin-ajax.php'),
				'wp_cron_url'                     => site_url('wp-cron.php?doing_wp_cron'),
				'resend_verification_email_nonce' => wp_create_nonce('wu_resend_verification_email_nonce'),
				'membership_hash'                 => $this->membership ? $this->membership->get_hash() : false,
				'payment_hash'                    => $this->payment ? $this->payment->get_hash() : false,
				'status_nonce'                    => $this->membership ? wp_create_nonce('wu_check_pending_site_created:' . $this->membership->get_hash()) : false,
				'checkout_handoff'                => $checkout_handoff,
				'login_url'                       => wp_login_url(wu_get_current_url()),
				'i18n'                            => [
					'resending_verification_email' => __('Resending verification email...', 'ultimate-multisite'),
					'email_sent'                   => __('Verification email sent!', 'ultimate-multisite'),
					'request_failed'               => __('Request failed. Please try again.', 'ultimate-multisite'),
					'pending'                      => __('Your site is being prepared.', 'ultimate-multisite'),
					'cloning'                      => __('Preparing your site content and storage.', 'ultimate-multisite'),
					'ready'                        => __('Your site is ready.', 'ultimate-multisite'),
					'failed'                       => __('Site setup could not finish. Your order is saved. Check again later or contact support; do not submit another order.', 'ultimate-multisite'),
					'waiting'                      => __('Setup is taking longer than expected, or the connection was interrupted. Check your saved order again.', 'ultimate-multisite'),
					'forbidden'                    => __('Your sign-in has expired or changed. Sign in to check this order.', 'ultimate-multisite'),
					'payment_pending'              => __('Waiting for payment confirmation. Your order is saved.', 'ultimate-multisite'),
					'verification_pending'         => __('Please verify your email address to continue site setup.', 'ultimate-multisite'),
					'admin_panel'                  => __('Admin Panel', 'ultimate-multisite'),
					'visit'                        => __('Visit', 'ultimate-multisite'),
				],
			]
		);

		wp_enqueue_script('wu-thank-you');
	}

	/**
	 * Builds the signed AJAX context for an opt-in post-checkout handoff.
	 *
	 * @since 2.17.4
	 * @return array
	 */
	protected function get_checkout_handoff_settings() {

		$settings = [
			'enabled'          => false,
			'checkout_form_id' => 0,
			'nonce'            => false,
		];

		if ( ! $this->checkout_form instanceof \WP_Ultimo\Models\Checkout_Form || ! $this->membership || ! $this->payment
			|| 'redirect_to_site' !== $this->checkout_form->get_after_checkout_action()) {
			return $settings;
		}

		$checkout_form_id = $this->checkout_form->get_id();

		if ( ! $checkout_form_id) {
			return $settings;
		}

		$settings['enabled']          = true;
		$settings['checkout_form_id'] = $checkout_form_id;
		$settings['nonce']            = wp_create_nonce(
			'wu_checkout_handoff:' . $checkout_form_id . ':' . $this->membership->get_hash() . ':' . $this->payment->get_hash()
		);

		return $settings;
	}

	/**
	 * Enables progressive enhancement only after the integrating site opts in.
	 *
	 * @since 2.17.3
	 * @return bool
	 */
	public function uses_provisioning_enhancement() {
		return (bool) apply_filters('wu_checkout_provisioning_enabled', false, $this->membership, $this->payment);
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

		return __('Thank You', 'ultimate-multisite');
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

		return __('Displays a confirmation message after successful checkout or registration.', 'ultimate-multisite');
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

		$fields['title'] = [
			'type'    => 'text',
			'title'   => __('Title', 'ultimate-multisite'),
			'value'   => __('Thank You', 'ultimate-multisite'),
			'desc'    => __('Leave blank to hide the title completely.', 'ultimate-multisite'),
			'tooltip' => '',
		];

		$fields['thank_you_message'] = [
			'type'      => 'textarea',
			'title'     => __('Thank You Message', 'ultimate-multisite'),
			'desc'      => __('Shortcodes are supported.', 'ultimate-multisite'),
			'value'     => __('Thank you for your payment! Your transaction has been completed and a receipt for your purchase has been emailed to you.', 'ultimate-multisite'),
			'tooltip'   => '',
			'html_attr' => [
				'rows' => 4,
			],
		];

		$fields['title_pending'] = [
			'type'    => 'text',
			'title'   => __('Title (Pending)', 'ultimate-multisite'),
			'value'   => __('Thank You', 'ultimate-multisite'),
			'desc'    => __('Leave blank to hide the title completely. This title is used when the payment was not yet confirmed.', 'ultimate-multisite'),
			'tooltip' => '',
		];

		$fields['thank_you_message_pending'] = [
			'type'      => 'textarea',
			'title'     => __('Thank You Message (Pending)', 'ultimate-multisite'),
			'desc'      => __('This content is used when the payment was not yet confirmed. Shortcodes are supported.', 'ultimate-multisite'),
			'value'     => __('Thank you for your order! We are waiting on the payment processor to confirm your payment, which can take up to 5 minutes. We will notify you via email when your site is ready.', 'ultimate-multisite'),
			'tooltip'   => '',
			'html_attr' => [
				'rows' => 4,
			],
		];

		$fields['no_sites_message'] = [
			'type'      => 'textarea',
			'title'     => __('No Sites Message', 'ultimate-multisite'),
			'desc'      => __('A message to show if membership has no sites. Shortcodes are supported.', 'ultimate-multisite'),
			'value'     => __('No sites found', 'ultimate-multisite'),
			'tooltip'   => '',
			'html_attr' => [
				'rows' => 4,
			],
		];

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
	 *  'Billing Information',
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
			'Thank You',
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
			'title'                     => __('Thank You', 'ultimate-multisite'),
			'thank_you_message'         => __('Thank you for your payment! Your transaction has been completed and a receipt for your purchase has been emailed to you.', 'ultimate-multisite'),
			'title_pending'             => __('Thank You', 'ultimate-multisite'),
			'thank_you_message_pending' => __('Thank you for your order! We are waiting on the payment processor to confirm your payment, which can take up to 5 minutes. We will notify you via email when your site is ready.', 'ultimate-multisite'),
			'no_sites_message'          => __('No sites found', 'ultimate-multisite'),
		];
	}

	/**
	 * Gets the pending payment message for the current gateway.
	 *
	 * The generic pending message remains available for asynchronous payment
	 * gateways and customer overrides. Manual payments use their own default
	 * because an administrator, rather than a payment processor, confirms them.
	 *
	 * @since 2.15.3
	 *
	 * @param \WP_Ultimo\Models\Payment $payment The payment being displayed.
	 * @param string                    $message The configured pending payment message.
	 * @return string
	 */
	public function get_pending_thank_you_message($payment, $message) {

		$default_message = __('Thank you for your order! We are waiting on the payment processor to confirm your payment, which can take up to 5 minutes. We will notify you via email when your site is ready.', 'ultimate-multisite');

		if ('manual' === $payment->get_gateway() && 'pending' === $payment->get_status() && $default_message === $message) {
			return __('Thank you for your order! Please follow the payment instructions below. An administrator will confirm your payment and notify you by email when your site is ready.', 'ultimate-multisite');
		}

		return $message;
	}

	/**
	 * Returns the completed message, without thanking for a payment when nothing was charged.
	 *
	 * Customized messages are kept.
	 *
	 * @since n.e.x.t
	 *
	 * @param \WP_Ultimo\Models\Payment $payment The payment being displayed.
	 * @param string                    $message The configured message.
	 * @return string
	 */
	public function get_completed_thank_you_message($payment, $message) {

		$default_message = __('Thank you for your payment! Your transaction has been completed and a receipt for your purchase has been emailed to you.', 'ultimate-multisite');

		if ($default_message === $message && (float) $payment->get_total() <= 0) {
			return __('Thank you for signing up! You were not charged today.', 'ultimate-multisite');
		}

		return $message;
	}

	/**
	 * Returns the confirmation of a scheduled plan change, if the payment made one.
	 *
	 * Nothing is charged on that day, so thanking for a payment is misleading.
	 *
	 * @since n.e.x.t
	 *
	 * @param \WP_Ultimo\Models\Payment    $payment    The payment being displayed.
	 * @param \WP_Ultimo\Models\Membership $membership The membership of the payment.
	 * @return string Empty when the payment did not schedule the pending change.
	 */
	public function get_scheduled_change_message($payment, $membership) {

		$cart = $payment->get_meta('wu_original_cart');
		$swap = $membership->get_scheduled_swap();

		if ( ! $swap || ! is_a($cart, \WP_Ultimo\Checkout\Cart::class) || 'downgrade' !== $cart->get_cart_type() || $cart->get_plan_id() !== $swap->order->get_plan_id()) {
			return '';
		}

		$new_plan     = wu_get_product($cart->get_plan_id());
		$current_plan = $membership->get_plan();

		if ( ! $new_plan || ! $current_plan) {
			return '';
		}

		return sprintf(
			// translators: %1$s is the new plan name, %2$s is a date, %3$s is the current plan name.
			esc_html__('Your plan will change to %1$s on %2$s. You were not charged today, and you keep %3$s until then. You can cancel this change from your account page.', 'ultimate-multisite'),
			'<strong>' . esc_html($new_plan->get_name()) . '</strong>',
			'<strong>' . esc_html(date_i18n(get_option('date_format'), strtotime($swap->scheduled_date))) . '</strong>',
			esc_html($current_plan->get_name())
		);
	}

	/**
	 * Runs early on the request lifecycle as soon as we detect the shortcode is present.
	 *
	 * @since 2.0.0
	 * @return void
	 */
	public function setup() {

		$this->payment = wu_get_payment_by_hash(wu_request('payment'));

		if ( ! $this->payment) {
			$this->set_display(false);

			return;
		}

		$this->membership = $this->payment->get_membership();

		if ( ! $this->membership || ! $this->membership->is_customer_allowed()) {
			$this->set_display(false);

			return;
		}

		$this->customer = $this->membership->get_customer();
		nocache_headers();
		if ( ! headers_sent()) {
			header('Cache-Control: private, no-store, max-age=0');
		}

		add_filter('document_title_parts', [$this, 'replace_page_title']);

		add_filter('the_title', [$this, 'maybe_replace_page_title'], 10, 2);
	}

	/**
	 * Allows the setup in the context of previews.
	 *
	 * @since 2.0.0
	 * @return void
	 */
	public function setup_preview() {

		$this->payment = wu_mock_payment();

		$this->membership = wu_mock_membership();

		$this->customer = wu_mock_customer();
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

		if (isset($atts['checkout_form'])) {
			$this->set_checkout_form($atts['checkout_form']);
		}

		$atts['payment'] = $this->payment;

		$atts['membership'] = $this->membership;

		$atts['customer'] = $this->customer;

		$atts = wp_parse_args($atts, $this->defaults());

		$atts['thank_you_message_pending'] = $this->get_pending_thank_you_message($this->payment, $atts['thank_you_message_pending']);

		$atts['thank_you_message'] = $this->get_completed_thank_you_message($this->payment, $atts['thank_you_message']);

		$scheduled_change_message = $this->get_scheduled_change_message($this->payment, $this->membership);

		if ($scheduled_change_message) {
			$atts['thank_you_message'] = $scheduled_change_message;
		}

		/*
		 * Deal with conversion tracking
		 */
		$conversion_snippets = $atts['checkout_form'] ? $atts['checkout_form']->get_conversion_snippets() : false;

		if ( ! empty($conversion_snippets)) {
			$product_ids = [];

			foreach ($this->payment->get_line_items() as $line_item) {
				if ($line_item->get_product_id()) {
					$product_ids[] = (string) $line_item->get_product_id();
				}
			}

			$conversion_placeholders = apply_filters(
				'wu_conversion_placeholders',
				[
					'CUSTOMER_ID'         => $this->customer->get_id(),
					'CUSTOMER_EMAIL'      => $this->customer->get_email_address(),
					'MEMBERSHIP_DURATION' => $this->membership->get_recurring_description(),
					'MEMBERSHIP_PLAN'     => $this->membership->get_plan_id(),
					'MEMBERSHIP_AMOUNT'   => $this->membership->get_amount(),
					'ORDER_ID'            => $this->payment->get_hash(),
					'ORDER_CURRENCY'      => $this->payment->get_currency(),
					'ORDER_PRODUCTS'      => array_values($product_ids),
					'ORDER_AMOUNT'        => $this->payment->get_total(),
				]
			);

			foreach ($conversion_placeholders as $placeholder => $value) {
				$conversion_snippets = preg_replace('/\%\%\s?' . $placeholder . '\s?\%\%/', wp_json_encode($value), (string) $conversion_snippets);
			}

			add_action(
				'wp_print_footer_scripts',
				function () use ($conversion_snippets) {

					echo $conversion_snippets; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
			);
		}

		/*
		 * Account for the 'className' Gutenberg attribute.
		 */
		$atts['className'] = trim('wu-' . $this->id . ' ' . wu_get_isset($atts, 'className', ''));

		$atts['provisioning_enabled'] = $this->uses_provisioning_enhancement();
		wu_get_template('dashboard-widgets/thank-you', $atts);
	}
}
