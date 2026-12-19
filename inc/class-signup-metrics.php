<?php
/**
 * Signup Flow Metrics
 *
 * Tracks the checkout/registration funnel from page view through to
 * successful membership creation. Events are stored in the wu_events
 * table and are queryable via the existing events infrastructure.
 *
 * @package WP_Ultimo
 * @subpackage Metrics
 * @since 2.5.0
 */

namespace WP_Ultimo;

use WP_Ultimo\Models\Event;

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Tracks signup funnel events.
 *
 * Hooks into the checkout lifecycle to record:
 *  - checkout_started      : user lands on a checkout page
 *  - checkout_step_completed: user advances past a step
 *  - checkout_completed    : payment/order processed successfully
 *  - checkout_failed       : checkout processing returned an error
 *
 * @since 2.5.0
 */
class Signup_Metrics {

	use \WP_Ultimo\Traits\Singleton;

	/**
	 * Option key used to store the daily signup-started counter.
	 *
	 * @since 2.5.0
	 * @var string
	 */
	const OPTION_DAILY_STARTS = 'wu_signup_daily_starts';

	/**
	 * Registers all hooks.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public function init(): void {

		// Track when a user lands on a checkout page.
		add_action('wu_checkout_element_render', [$this, 'track_checkout_started'], 10, 2);

		// Track when a checkout step is submitted successfully.
		add_action('wu_checkout_order_created', [$this, 'track_checkout_step_completed'], 10, 4);

		// Track successful checkout completion.
		add_action('wu_checkout_done', [$this, 'track_checkout_completed'], 10, 6);

		// Track checkout failures (wu_checkout_errors is an action, not a filter).
		add_action('wu_checkout_errors', [$this, 'track_checkout_failed'], 10, 1);

		// Register event types for webhooks/emails.
		add_action('wu_register_all_events', [$this, 'register_event_types']);
	}

	/**
	 * Fires when a checkout element is rendered (user views the checkout page).
	 *
	 * @since 2.5.0
	 *
	 * @param \WP_Ultimo\UI\Checkout_Element $element   The checkout element being rendered.
	 * @param string|null                    $form_slug The slug of the checkout form being rendered.
	 * @return void
	 */
	public function track_checkout_started($element, $form_slug = null): void {

		// Only track once per page load (avoid double-counting on AJAX refreshes).
		if (did_action('wu_checkout_element_render') > 1) {
			return;
		}

		// A re-render after a submitted step (e.g. validation errors) is not a new start.
		if ('wu_checkout' === wu_request('checkout_action')) {
			return;
		}

		// Later steps of a multi-step form belong to a checkout that was already started.
		$steps = isset($element->steps) && is_array($element->steps) ? array_values($element->steps) : [];

		$first_step = $steps[0]['id'] ?? '';

		if ('' !== $first_step && isset($element->step_name) && $element->step_name !== $first_step) {
			return;
		}

		if (empty($form_slug)) {
			$form_slug = method_exists($element, 'get_pre_loaded_attribute')
				? $element->get_pre_loaded_attribute('slug', 'unknown')
				: 'unknown';
		}

		wu_create_event(
			[
				'severity'    => Event::SEVERITY_INFO,
				'slug'        => 'checkout_started',
				'object_type' => 'network',
				'object_id'   => 0,
				'initiator'   => 'system',
				'payload'     => [
					'form_slug'  => sanitize_key((string) $form_slug),
					'user_id'    => get_current_user_id(),
					'ip_address' => $this->get_client_ip(),
					'referrer'   => isset($_SERVER['HTTP_REFERER']) ? esc_url_raw(wp_unslash($_SERVER['HTTP_REFERER'])) : '',
				],
			]
		);
	}

	/**
	 * Fires when a checkout order is fully assembled (step completed).
	 *
	 * @since 2.5.0
	 *
	 * @param \WP_Ultimo\Checkout\Cart     $order      The cart/order object.
	 * @param \WP_Ultimo\Models\Customer   $customer   The customer.
	 * @param \WP_Ultimo\Models\Membership $membership The primary membership.
	 * @param \WP_Ultimo\Models\Payment    $payment    The payment.
	 * @return void
	 */
	public function track_checkout_step_completed($order, $customer, $membership, $payment): void {
		unset($payment);

		$plan = $order->get_plan();

		wu_create_event(
			[
				'severity'    => Event::SEVERITY_INFO,
				'slug'        => 'checkout_step_completed',
				'object_type' => 'membership',
				'object_id'   => $membership ? $membership->get_id() : 0,
				'initiator'   => 'system',
				'payload'     => [
					'customer_id'   => $customer ? $customer->get_id() : 0,
					'membership_id' => $membership ? $membership->get_id() : 0,
					'plan_id'       => $plan ? $plan->get_id() : 0,
					'plan_slug'     => $plan ? $plan->get_slug() : '',
					'cart_type'     => $order->get_cart_type(),
					'is_free'       => $order->is_free(),
				],
			]
		);
	}

	/**
	 * Fires after a checkout is fully processed (payment gateway returned success).
	 *
	 * @since 2.5.0
	 *
	 * @param \WP_Ultimo\Models\Payment    $payment    The payment.
	 * @param \WP_Ultimo\Models\Membership $membership The membership.
	 * @param \WP_Ultimo\Models\Customer   $customer   The customer.
	 * @param \WP_Ultimo\Checkout\Cart     $order      The cart.
	 * @param string                       $type       Cart type.
	 * @param \WP_Ultimo\Checkout\Checkout $checkout   The checkout instance.
	 * @return void
	 */
	public function track_checkout_completed($payment, $membership, $customer, $order, $type, $checkout): void {
		unset($checkout);

		$plan = $order ? $order->get_plan() : null;

		/*
		 * Dispatch through wu_do_event() so system emails and webhooks
		 * assigned to this event fire. Unlike payment_received, it does not
		 * fire for renewal payments, so it suits signup email sequences.
		 */
		$payload = array_merge(
			$payment ? wu_generate_event_payload('payment', $payment) : [],
			$membership ? wu_generate_event_payload('membership', $membership) : [],
			$customer ? wu_generate_event_payload('customer', $customer) : [],
			[
				'plan_id'     => $plan ? $plan->get_id() : 0,
				'plan_slug'   => $plan ? $plan->get_slug() : '',
				'cart_type'   => $order ? $order->get_cart_type() : $type,
				'gateway'     => $payment ? $payment->get_gateway() : '',
				'is_free'     => $order ? $order->is_free() : false,
				'object_type' => 'membership',
				'object_id'   => $membership ? $membership->get_id() : 0,
				'type'        => Event::SEVERITY_SUCCESS,
			]
		);

		wu_do_event('checkout_completed', $payload);
	}

	/**
	 * Fires when the checkout returns errors (checkout failed).
	 *
	 * Observes checkout errors without modifying the action flow.
	 *
	 * wu_checkout_errors is an action (not a filter). It fires with the
	 * checkout form name as the first argument. We only record an event
	 * when the current request has checkout validation errors.
	 *
	 * @since 2.5.0
	 *
	 * @param string $checkout_form_name The checkout form slug/name.
	 * @return void
	 */
	public function track_checkout_failed($checkout_form_name): void {

		// Only record if there are actual checkout errors in the current request.
		$checkout = \WP_Ultimo\Checkout\Checkout::get_instance();

		if ( ! $checkout || ! $checkout->errors || ! $checkout->errors->has_errors()) {
			return;
		}

		$error_codes    = $checkout->errors->get_error_codes();
		$error_messages = [];

		foreach ($error_codes as $code) {
			$error_messages[ $code ] = $checkout->errors->get_error_message($code);
		}

		wu_create_event(
			[
				'severity'    => Event::SEVERITY_WARNING,
				'slug'        => 'checkout_failed',
				'object_type' => 'network',
				'object_id'   => 0,
				'initiator'   => 'system',
				'payload'     => [
					'checkout_form'  => sanitize_key((string) $checkout_form_name),
					'error_codes'    => $error_codes,
					'error_messages' => $error_messages,
					'user_id'        => get_current_user_id(),
				],
			]
		);
	}

	/**
	 * Registers signup funnel event types for webhooks and emails.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public function register_event_types(): void {

		wu_register_event_type(
			'checkout_started',
			[
				'name'            => __('Checkout Started', 'ultimate-multisite'),
				'desc'            => __('Fired when a visitor lands on a checkout page.', 'ultimate-multisite'),
				'payload'         => [
					'form_slug'  => 'default-checkout',
					'user_id'    => 0,
					'ip_address' => '127.0.0.1',
					'referrer'   => '',
				],
				'deprecated_args' => [],
			]
		);

		wu_register_event_type(
			'checkout_step_completed',
			[
				'name'            => __('Checkout Step Completed', 'ultimate-multisite'),
				'desc'            => __('Fired when a checkout step is submitted and the order is assembled.', 'ultimate-multisite'),
				'payload'         => fn() => array_merge(
					wu_generate_event_payload('membership'),
					wu_generate_event_payload('customer'),
					[
						'cart_type' => 'new',
						'is_free'   => false,
					]
				),
				'deprecated_args' => [],
			]
		);

		wu_register_event_type(
			'checkout_completed',
			[
				'name'            => __('Checkout Completed', 'ultimate-multisite'),
				'desc'            => __('Fired when a checkout (a new signup, upgrade or downgrade) is fully processed and the payment gateway returns success. Unlike Payment Received, it does not fire for renewal payments, so use it for signup email sequences.', 'ultimate-multisite'),
				'payload'         => fn() => array_merge(
					wu_generate_event_payload('payment'),
					wu_generate_event_payload('membership'),
					wu_generate_event_payload('customer'),
					[
						'plan_id'   => 1,
						'plan_slug' => 'example-plan',
						'cart_type' => 'new',
						'gateway'   => 'free',
						'is_free'   => true,
					]
				),
				'deprecated_args' => [],
			]
		);

		wu_register_event_type(
			'checkout_failed',
			[
				'name'            => __('Checkout Failed', 'ultimate-multisite'),
				'desc'            => __('Fired when a checkout attempt returns validation or gateway errors.', 'ultimate-multisite'),
				'payload'         => [
					'error_codes'    => ['example_error'],
					'error_messages' => ['example_error' => 'Example error message'],
					'user_id'        => 0,
				],
				'deprecated_args' => [],
			]
		);
	}

	/**
	 * Returns the client IP address.
	 *
	 * Forwarding headers are only honoured from trusted proxies; see
	 * \WP_Ultimo\Geolocation::get_ip_address().
	 *
	 * @since 2.5.0
	 * @return string
	 */
	protected function get_client_ip(): string {

		if (function_exists('wu_get_ip')) {
			return (string) wu_get_ip();
		}

		return \WP_Ultimo\Geolocation::get_ip_address();
	}
}
