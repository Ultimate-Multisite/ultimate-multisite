<?php
/**
 * PayPal REST Webhook Handler.
 *
 * Handles webhook notifications from PayPal REST API for subscriptions and payments.
 * Uses PayPal's webhook signature verification for security.
 *
 * @package WP_Ultimo
 * @subpackage Gateways
 * @since 2.0.0
 */

namespace WP_Ultimo\Gateways;

use Psr\Log\LogLevel;
use WP_Ultimo\Database\Payments\Payment_Status;
use WP_Ultimo\Database\Memberships\Membership_Status;

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * PayPal REST Webhook Handler class.
 *
 * @since 2.0.0
 */
class PayPal_Webhook_Handler {

	use \WP_Ultimo\Traits\Singleton;

	/**
	 * Membership meta set when the ACTIVATED webhook activates a membership
	 * before its first payment was confirmed.
	 *
	 * @since n.e.x.t
	 * @var string
	 */
	const INITIAL_ACTIVATION_META = 'wu_paypal_initial_activation';

	/**
	 * Holds if we are in test mode.
	 *
	 * @since 2.0.0
	 * @var bool
	 */
	protected $test_mode = true;

	/**
	 * Initialize the webhook handler.
	 *
	 * @since 2.0.0
	 * @return void
	 */
	public function init(): void {

		$this->test_mode = (bool) (int) wu_get_setting('paypal_rest_sandbox_mode', true);

		// Register webhook listener
		add_action('wu_paypal-rest_process_webhooks', [$this, 'process_webhook']);
	}

	/**
	 * Returns the PayPal API base URL based on test mode.
	 *
	 * @since 2.0.0
	 * @return string
	 */
	protected function get_api_base_url(): string {

		return $this->test_mode ? 'https://api-m.sandbox.paypal.com' : 'https://api-m.paypal.com';
	}

	/**
	 * Process incoming webhook.
	 *
	 * @since 2.0.0
	 * @return void
	 */
	public function process_webhook(): void {

		$raw_body = file_get_contents('php://input');

		if (empty($raw_body)) {
			$this->log('Webhook received with empty body', LogLevel::WARNING);
			status_header(400);
			exit;
		}

		$event = json_decode($raw_body, true);

		if (json_last_error() !== JSON_ERROR_NONE || empty($event['event_type'])) {
			$this->log('Webhook received with invalid JSON', LogLevel::WARNING);
			status_header(400);
			exit;
		}

		$this->log(sprintf('Webhook received: %s, ID: %s', $event['event_type'], $event['id'] ?? 'unknown'));

		// Verify webhook signature
		if (! $this->verify_webhook_signature($raw_body)) {
			$this->log('Webhook signature verification failed', LogLevel::ERROR);
			status_header(401);
			exit;
		}

		// Process based on event type
		$event_type = $event['event_type'];
		$resource   = $event['resource'] ?? [];

		switch ($event_type) {
			// Subscription events
			case 'BILLING.SUBSCRIPTION.CREATED':
				$this->handle_subscription_created($resource);
				break;

			case 'BILLING.SUBSCRIPTION.ACTIVATED':
				$this->handle_subscription_activated($resource);
				break;

			case 'BILLING.SUBSCRIPTION.UPDATED':
				$this->handle_subscription_updated($resource);
				break;

			case 'BILLING.SUBSCRIPTION.CANCELLED':
				$this->handle_subscription_cancelled($resource);
				break;

			case 'BILLING.SUBSCRIPTION.SUSPENDED':
				$this->handle_subscription_suspended($resource);
				break;

			case 'BILLING.SUBSCRIPTION.PAYMENT.FAILED':
				$this->handle_subscription_payment_failed($resource);
				break;

			// Payment events
			case 'PAYMENT.SALE.COMPLETED':
				$this->handle_payment_completed($resource);
				break;

			case 'PAYMENT.CAPTURE.COMPLETED':
				$this->handle_capture_completed($resource);
				break;

			case 'PAYMENT.CAPTURE.REFUNDED':
				$this->handle_capture_refunded($resource);
				break;

			default:
				$this->log(sprintf('Unhandled webhook event: %s', $event_type));
				break;
		}

		status_header(200);
		exit;
	}

	/**
	 * Verify the webhook signature.
	 *
	 * PayPal REST webhooks use RSA-SHA256 signatures for verification.
	 *
	 * @since 2.0.0
	 *
	 * @param string $raw_body The raw request body.
	 * @return bool
	 */
	protected function verify_webhook_signature(string $raw_body): bool {

		// Get webhook headers - these come from PayPal's webhook signature
		$auth_algo         = isset($_SERVER['HTTP_PAYPAL_AUTH_ALGO']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_PAYPAL_AUTH_ALGO'])) : '';
		$cert_url          = isset($_SERVER['HTTP_PAYPAL_CERT_URL']) ? sanitize_url(wp_unslash($_SERVER['HTTP_PAYPAL_CERT_URL'])) : '';
		$transmission_id   = isset($_SERVER['HTTP_PAYPAL_TRANSMISSION_ID']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_PAYPAL_TRANSMISSION_ID'])) : '';
		$transmission_sig  = isset($_SERVER['HTTP_PAYPAL_TRANSMISSION_SIG']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_PAYPAL_TRANSMISSION_SIG'])) : '';
		$transmission_time = isset($_SERVER['HTTP_PAYPAL_TRANSMISSION_TIME']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_PAYPAL_TRANSMISSION_TIME'])) : '';

		// If headers are missing, we can't verify
		if (empty($auth_algo) || empty($cert_url) || empty($transmission_id) || empty($transmission_sig) || empty($transmission_time)) {
			$this->log('Missing webhook signature headers', LogLevel::WARNING);

			/**
			 * Filters whether to skip webhook signature verification.
			 *
			 * Only use this for local development or testing environments.
			 *
			 * @since 2.0.0
			 *
			 * @param bool $skip Whether to skip verification. Default false.
			 */
			if (apply_filters('wu_paypal_skip_webhook_verification', false)) {
				$this->log('Skipping signature verification via filter');
				return true;
			}

			return false;
		}

		// Get webhook ID from settings
		$mode_prefix = $this->test_mode ? 'sandbox' : 'live';
		$webhook_id  = wu_get_setting("paypal_rest_{$mode_prefix}_webhook_id", '');

		if (empty($webhook_id)) {
			$this->log('Webhook ID not configured, cannot verify signature', LogLevel::WARNING);
			return false;
		}

		// Get access token for verification API call
		$gateway = wu_get_gateway('paypal-rest');
		if (! $gateway) {
			$this->log('PayPal REST gateway not available', LogLevel::ERROR);
			return false;
		}

		// Build verification request. The signature covers the exact bytes PayPal
		// sent, so the raw event must be embedded as-is. Decoding and re-encoding
		// it (empty objects become [], number formatting and key escaping change)
		// makes PayPal return FAILURE for genuine webhooks.
		$verify_data = [
			'auth_algo'         => $auth_algo,
			'cert_url'          => $cert_url,
			'transmission_id'   => $transmission_id,
			'transmission_sig'  => $transmission_sig,
			'transmission_time' => $transmission_time,
			'webhook_id'        => $webhook_id,
		];

		$verify_json = wp_json_encode($verify_data);

		if (! is_string($verify_json)) {
			$this->log('Failed to encode webhook verification request', LogLevel::ERROR);
			return false;
		}

		$verify_json = substr($verify_json, 0, -1) . ',"webhook_event":' . trim($raw_body) . '}';

		// Get client credentials
		$client_id     = wu_get_setting("paypal_rest_{$mode_prefix}_client_id", '');
		$client_secret = wu_get_setting("paypal_rest_{$mode_prefix}_client_secret", '');

		if (empty($client_id) || empty($client_secret)) {
			$this->log('Client credentials not configured for webhook verification', LogLevel::WARNING);
			return false;
		}

		// Get access token
		$token_response = wp_remote_post(
			$this->get_api_base_url() . '/v1/oauth2/token',
			[
				'headers' => [
					'Authorization' => 'Basic ' . base64_encode($client_id . ':' . $client_secret), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Required for PayPal API Basic auth
					'Content-Type'  => 'application/x-www-form-urlencoded',
				],
				'body'    => 'grant_type=client_credentials',
				'timeout' => 30,
			]
		);

		if (is_wp_error($token_response)) {
			$this->log('Failed to get token for webhook verification: ' . $token_response->get_error_message(), LogLevel::ERROR);
			return false;
		}

		$token_body   = json_decode(wp_remote_retrieve_body($token_response), true);
		$access_token = $token_body['access_token'] ?? '';

		if (empty($access_token)) {
			$this->log('Failed to get access token for webhook verification', LogLevel::ERROR);
			return false;
		}

		// Call verification endpoint
		$verify_response = wp_remote_post(
			$this->get_api_base_url() . '/v1/notifications/verify-webhook-signature',
			[
				'headers' => [
					'Authorization' => 'Bearer ' . $access_token,
					'Content-Type'  => 'application/json',
				],
				'body'    => $verify_json,
				'timeout' => 30,
			]
		);

		if (is_wp_error($verify_response)) {
			$this->log('Webhook verification request failed: ' . $verify_response->get_error_message(), LogLevel::ERROR);
			return false;
		}

		$verify_body = json_decode(wp_remote_retrieve_body($verify_response), true);

		if (($verify_body['verification_status'] ?? '') === 'SUCCESS') {
			$this->log('Webhook signature verified successfully');
			return true;
		}

		$this->log(sprintf('Webhook signature verification returned: %s', $verify_body['verification_status'] ?? 'unknown'), LogLevel::WARNING);

		return false;
	}

	/**
	 * Handle subscription created event.
	 *
	 * @since 2.0.0
	 *
	 * @param array $event_data The subscription event data.
	 * @return void
	 */
	protected function handle_subscription_created(array $event_data): void {

		$subscription_id = $event_data['id'] ?? '';
		$this->log(sprintf('Subscription created: %s', $subscription_id));

		// Subscription created is usually handled during checkout flow
		// This webhook is mainly for logging/verification
	}

	/**
	 * Handle subscription activated event.
	 *
	 * @since 2.0.0
	 *
	 * @param array $event_data The subscription event data.
	 * @return void
	 */
	protected function handle_subscription_activated(array $event_data): void {

		$subscription_id = $event_data['id'] ?? '';

		$membership = $this->get_membership_by_subscription($subscription_id);

		if (! $membership) {
			$this->log(sprintf('Subscription activated but no membership found: %s', $subscription_id), LogLevel::WARNING);
			return;
		}

		/*
		 * A never-billed pending membership is still in checkout and its first
		 * period is already set: activate it without renewing (which would add
		 * an extra period). The marker lets a later return-URL confirmation
		 * recognise the membership as still awaiting its first payment.
		 */
		if ($this->is_initial_membership_payment($membership)) {
			if (true !== $this->activate_initial_membership($membership)) {
				$this->log(sprintf('Membership %d activation via webhook failed', $membership->get_id()), LogLevel::ERROR);

				return;
			}

			$this->log(sprintf('Membership %d activated via webhook (first period)', $membership->get_id()));

			return;
		}

		// Update membership status if needed.
		if (Membership_Status::ACTIVE !== $membership->get_status()) {
			/*
			 * Use reactivate() when the membership is currently cancelled or expired
			 * so that wu_membership_pre_reactivate / wu_membership_post_reactivate
			 * hooks fire and cancellation metadata is cleared correctly.
			 *
			 * Check the transition result so PayPal retries on failure
			 * instead of silently losing the state change.
			 *
			 * @since 2.5.0
			 */
			if (Membership_Status::CANCELLED === $membership->get_status() || Membership_Status::EXPIRED === $membership->get_status()) {
				$result = $membership->reactivate(true);
			} else {
				$result = $membership->renew(true);
			}

			if (true !== $result) {
				$message = is_wp_error($result) ? $result->get_error_message() : 'Unknown membership activation error';

				$this->log(sprintf('Membership %d activation via webhook failed: %s', $membership->get_id(), $message), LogLevel::ERROR);

				return;
			}

			$this->log(sprintf('Membership %d activated via webhook', $membership->get_id()));
		}
	}

	/**
	 * Handle subscription updated event.
	 *
	 * @since 2.0.0
	 *
	 * @param array $event_data The subscription event data.
	 * @return void
	 */
	protected function handle_subscription_updated(array $event_data): void {

		$subscription_id = $event_data['id'] ?? '';
		$this->log(sprintf('Subscription updated: %s', $subscription_id));

		// Handle any subscription updates as needed
	}

	/**
	 * Handle subscription cancelled event.
	 *
	 * @since 2.0.0
	 *
	 * @param array $event_data The subscription event data.
	 * @return void
	 */
	protected function handle_subscription_cancelled(array $event_data): void {

		$subscription_id = $event_data['id'] ?? '';

		$membership = $this->get_membership_by_subscription($subscription_id);

		if (! $membership) {
			$this->log(sprintf('Subscription cancelled but no membership found: %s', $subscription_id), LogLevel::WARNING);
			return;
		}

		// Cancel at end of period
		$membership->set_auto_renew(false);
		$membership->save();

		$this->log(sprintf('Membership %d set to not auto-renew after cancellation', $membership->get_id()));
	}

	/**
	 * Handle subscription suspended event.
	 *
	 * @since 2.0.0
	 *
	 * @param array $event_data The subscription event data.
	 * @return void
	 */
	protected function handle_subscription_suspended(array $event_data): void {

		$subscription_id = $event_data['id'] ?? '';

		$membership = $this->get_membership_by_subscription($subscription_id);

		if (! $membership) {
			$this->log(sprintf('Subscription suspended but no membership found: %s', $subscription_id), LogLevel::WARNING);
			return;
		}

		$membership->set_status(Membership_Status::ON_HOLD);
		$membership->save();

		$this->log(sprintf('Membership %d suspended via webhook', $membership->get_id()));
	}

	/**
	 * Handle subscription payment failed event.
	 *
	 * @since 2.0.0
	 *
	 * @param array $event_data The subscription event data.
	 * @return void
	 */
	protected function handle_subscription_payment_failed(array $event_data): void {

		$subscription_id = $event_data['id'] ?? '';

		$membership = $this->get_membership_by_subscription($subscription_id);

		if (! $membership) {
			$this->log(sprintf('Subscription payment failed but no membership found: %s', $subscription_id), LogLevel::WARNING);
			return;
		}

		$this->log(sprintf('Payment failed for membership %d, subscription %s', $membership->get_id(), $subscription_id));

		// Optionally record a failed payment
		// The membership status might be updated by PayPal's retry logic
	}

	/**
	 * Handle payment sale completed event.
	 *
	 * This is triggered for subscription payments.
	 *
	 * @since 2.0.0
	 *
	 * @param array $event_data The sale event data.
	 * @throws \RuntimeException When another request holds the checkout payment lock.
	 * @return void
	 */
	protected function handle_payment_completed(array $event_data): void {

		$sale_id    = $event_data['id'] ?? '';
		$billing_id = $event_data['billing_agreement_id'] ?? '';
		$custom_id  = $event_data['custom'] ?? ($event_data['custom_id'] ?? '');
		$amount     = $event_data['amount']['total'] ?? ($event_data['amount']['value'] ?? 0);
		$currency   = $event_data['amount']['currency'] ?? ($event_data['amount']['currency_code'] ?? 'USD');

		$this->log(sprintf('Payment completed: %s, Amount: %s %s', $sale_id, $amount, $currency));

		// Try to find membership by billing agreement (subscription ID)
		$membership = null;
		if (! empty($billing_id)) {
			$membership = $this->get_membership_by_subscription($billing_id);
		}

		// Fallback to custom_id parsing
		if (! $membership && ! empty($custom_id)) {
			$custom_parts = explode('|', $custom_id);
			if (count($custom_parts) >= 2) {
				$membership = wu_get_membership((int) $custom_parts[1]);
			}
		}

		if (! $membership) {
			$this->log(sprintf('Payment completed but no membership found for sale: %s', $sale_id), LogLevel::WARNING);
			return;
		}

		$custom_parts        = explode('|', (string) $custom_id);
		$checkout_payment_id = absint($custom_parts[0]);

		if (! $checkout_payment_id) {
			$this->record_completed_sale($membership, (string) $sale_id, (string) $custom_id, $amount, $currency, (string) $billing_id);

			return;
		}

		/*
		 * Every sale of a subscription carries the checkout payment ID in its
		 * custom_id. Hold that payment's lock (shared with the return-URL
		 * confirmation) across the duplicate check, the checkout selection and
		 * the resulting write so concurrent deliveries cannot both record a sale.
		 */
		$membership_id = $membership->get_id();
		$lock          = PayPal_REST_Gateway::acquire_checkout_payment_lock($checkout_payment_id);

		if (is_wp_error($lock)) {
			$this->log($lock->get_error_message(), LogLevel::ERROR);
			throw new \RuntimeException(esc_html($lock->get_error_message()));
		}

		try {
			/*
			 * Discard objects loaded before the lock. The return-URL request may
			 * have transitioned them while this webhook was waiting.
			 */
			PayPal_REST_Gateway::clear_checkout_transition_cache($checkout_payment_id, $membership_id);

			$membership = wu_get_membership((int) $membership_id);

			if (! $membership) {
				$this->log(sprintf('Membership %d could not be reloaded for sale %s', $membership_id, $sale_id), LogLevel::ERROR);
				throw new \RuntimeException(esc_html(sprintf('Membership %d could not be reloaded.', $membership_id)));
			}

			$this->record_completed_sale($membership, (string) $sale_id, (string) $custom_id, $amount, $currency, (string) $billing_id);
		} finally {
			PayPal_REST_Gateway::release_checkout_payment_lock($lock);
		}
	}

	/**
	 * Record a completed sale against its checkout payment or as a renewal.
	 *
	 * Callers serialize this with the checkout payment lock when the sale
	 * references a checkout payment.
	 *
	 * @since n.e.x.t
	 *
	 * @param \WP_Ultimo\Models\Membership $membership The membership the sale belongs to.
	 * @param string                       $sale_id    The PayPal sale ID.
	 * @param string                       $custom_id  The sale custom_id.
	 * @param float|int|string             $amount     The sale amount.
	 * @param string                       $currency   The sale currency.
	 * @param string                       $billing_id The sale billing_agreement_id (PayPal subscription ID), if any.
	 * @throws \RuntimeException When the checkout membership transition fails, so PayPal retries.
	 * @return void
	 */
	protected function record_completed_sale($membership, string $sale_id, string $custom_id, $amount, $currency, string $billing_id = ''): void {

		// Check if we already recorded this exact payment
		$existing_payment = wu_get_payment_by('gateway_payment_id', $sale_id);

		if ($existing_payment) {
			$this->log(sprintf('Payment %s already recorded', $sale_id));
			return;
		}

		/*
		 * The first sale of a subscription pays for the checkout payment
		 * (its ID is the first part of custom_id). Link it instead of recording
		 * a second payment. The checkout payment's membership transition is
		 * applied exactly once: by the return-URL confirmation (which marks the
		 * payment) or, if the customer has not returned yet, here.
		 */
		$checkout_payment = $this->get_unlinked_checkout_payment($custom_id, $membership);

		if ($checkout_payment) {
			/*
			 * The return-URL confirmation may have yielded to this webhook
			 * without storing the subscription ID. Persist it so the membership
			 * can be managed through the gateway and matched by later webhooks.
			 */
			if ('' !== $billing_id && ! $membership->get_gateway_subscription_id()) {
				$membership->set_gateway_subscription_id($billing_id);

				if (true !== $membership->save()) {
					$this->log(sprintf('Could not store subscription %s on membership %d for sale %s', $billing_id, $membership->get_id(), $sale_id), LogLevel::ERROR);

					throw new \RuntimeException(esc_html(sprintf('Could not store the subscription ID on membership %d.', $membership->get_id())));
				}
			}

			$was_pending = Payment_Status::COMPLETED !== $checkout_payment->get_status();

			if ($was_pending && ! $checkout_payment->get_meta(PayPal_REST_Gateway::CONFIRMED_PERIOD_META)) {
				if (PayPal_REST_Gateway::is_checkout_transition_applied($checkout_payment, $membership)) {
					// An earlier attempt changed the membership but stopped before writing the marker.
					$result = true;
				} elseif (PayPal_REST_Gateway::begin_checkout_transition($checkout_payment, $membership, $this->is_initial_membership_payment($membership))) {
					$result = $this->transition_membership_for_checkout_payment($membership);

					if (true === $result && ! PayPal_REST_Gateway::is_checkout_transition_stored($checkout_payment->get_id(), $membership->get_id())) {
						$result = new \WP_Error('wu_paypal_checkout_transition', 'The membership transition was not saved');
					}
				} else {
					$result = new \WP_Error('wu_paypal_checkout_transition', 'Could not store the membership transition snapshot');
				}

				if (true !== $result) {
					$message = is_wp_error($result) ? $result->get_error_message() : 'Unknown membership transition error';

					// Leave the payment pending and unlinked so a PayPal retry or the confirmation can recover it.
					$this->log(sprintf('Membership %d transition for sale %s failed: %s', $membership->get_id(), $sale_id, $message), LogLevel::ERROR);

					throw new \RuntimeException(esc_html(sprintf('Membership %d transition for sale %s failed: %s', $membership->get_id(), $sale_id, $message)));
				}

				$checkout_payment->update_meta(PayPal_REST_Gateway::CONFIRMED_PERIOD_META, 1);
			}

			$checkout_payment->set_gateway_payment_id($sale_id);
			$checkout_payment->set_status(Payment_Status::COMPLETED);

			if (true !== $checkout_payment->save()) {
				$this->log(sprintf('Could not link sale %s to checkout payment %d', $sale_id, $checkout_payment->get_id()), LogLevel::ERROR);

				throw new \RuntimeException(esc_html(sprintf('Could not link sale %s to its checkout payment.', $sale_id)));
			}

			if ($was_pending) {
				if (! PayPal_REST_Gateway::is_checkout_payment_counted($checkout_payment, $membership)) {
					$membership->add_to_times_billed(1);
					$membership->save();
				}

				$membership->delete_meta(self::INITIAL_ACTIVATION_META);
			}

			$this->log(sprintf('Linked sale %s to checkout payment %d for membership %d', $sale_id, $checkout_payment->get_id(), $membership->get_id()));

			return;
		}

		// Check for another pending payment for this membership (e.g. a renewal invoice).
		$pending_payments = wu_get_payments(
			[
				'membership_id' => $membership->get_id(),
				'status'        => Payment_Status::PENDING,
				'number'        => 1,
			]
			);

		$payment = ! empty($pending_payments) ? $pending_payments[0] : null;

		if ($payment) {
			// Confirm the existing pending payment
			$payment->set_gateway_payment_id($sale_id);
			$payment->set_status(Payment_Status::COMPLETED);
			$payment->save();

			$this->log(sprintf('Confirmed pending payment %d for membership %d', $payment->get_id(), $membership->get_id()));
		} else {
			// No pending payment — create a renewal payment record
			$payment_data = [
				'customer_id'        => $membership->get_customer_id(),
				'membership_id'      => $membership->get_id(),
				'gateway'            => 'paypal-rest',
				'gateway_payment_id' => $sale_id,
				'currency'           => $currency,
				'subtotal'           => (float) $amount,
				'total'              => (float) $amount,
				'status'             => Payment_Status::COMPLETED,
				'product_id'         => $membership->get_plan_id(),
			];

			$payment = wu_create_payment($payment_data);

			if (is_wp_error($payment)) {
				$this->log(sprintf('Failed to create renewal payment: %s', $payment->get_error_message()), LogLevel::ERROR);
				return;
			}

			$this->log(sprintf('Renewal payment created: %d for membership %d', $payment->get_id(), $membership->get_id()));
		}

		// Update membership. Keep auto-renew as-is: this is a subscription renewal.
		$membership->add_to_times_billed(1);
		$membership->renew($membership->should_auto_renew());
	}

	/**
	 * Get the checkout payment referenced by a sale's custom_id if no sale is linked yet.
	 *
	 * @since n.e.x.t
	 *
	 * @param string                       $custom_id  The custom_id ("payment_id|membership_id|customer_id").
	 * @param \WP_Ultimo\Models\Membership $membership The membership the sale belongs to.
	 * @throws \RuntimeException When the payment could not be read, so PayPal retries.
	 * @return \WP_Ultimo\Models\Payment|null
	 */
	protected function get_unlinked_checkout_payment(string $custom_id, $membership) {

		global $wpdb;

		$parts = explode('|', $custom_id);

		if (count($parts) < 2 || empty($parts[0])) {
			return null;
		}

		$payment = wu_get_payment((int) $parts[0]);

		// A failed read is not a missing payment: treating it as one would record a renewal.
		if (! $payment && '' !== (string) $wpdb->last_error) {
			$this->log(sprintf('Checkout payment %d could not be read: %s', (int) $parts[0], $wpdb->last_error), LogLevel::ERROR);

			throw new \RuntimeException(esc_html(sprintf('Checkout payment %d could not be read.', (int) $parts[0])));
		}

		if (! $payment || (int) $payment->get_membership_id() !== (int) $membership->get_id()) {
			return null;
		}

		if ('' !== (string) $payment->get_gateway_payment_id()) {
			return null;
		}

		if (Payment_Status::PENDING === $payment->get_status()) {
			return $payment;
		}

		if (Payment_Status::COMPLETED !== $payment->get_status()) {
			return null;
		}

		/*
		 * A completed checkout payment only matches the subscription's first
		 * sale, so ignore it once it is older than PayPal's webhook retry
		 * window (3 days) or half a billing period, whichever is shorter;
		 * later sales are genuine renewals (e.g. on daily plans).
		 */
		$created = strtotime((string) $payment->get_date_created());
		$window  = 3 * DAY_IN_SECONDS;
		$period  = strtotime(sprintf('+%d %s', max(1, (int) $membership->get_duration()), $membership->get_duration_unit() ?: 'month'), 0);

		if ($period > 0) {
			$window = min($window, (int) floor($period / 2));
		}

		if (! $created || $created < time() - $window) {
			return null;
		}

		// Completed by this version's confirmation: it is this subscription's checkout payment.
		if ($payment->get_meta(PayPal_REST_Gateway::CONFIRMED_PERIOD_META)) {
			return $payment;
		}

		/*
		 * Unmarked (older installs left it unlinked forever): only adopt it
		 * while no sale has been recorded for the membership.
		 */
		$payments = wu_get_payments(
			[
				'membership_id' => $membership->get_id(),
				'number'        => 50,
			]
		);

		foreach ($payments as $other) {
			if ('' !== (string) $other->get_gateway_payment_id()) {
				return null;
			}
		}

		return $payment;
	}

	/**
	 * Whether the membership is still awaiting its first (checkout) payment.
	 *
	 * Mirrors PayPal_REST_Gateway::is_initial_membership_payment().
	 *
	 * @since n.e.x.t
	 *
	 * @param \WP_Ultimo\Models\Membership $membership The membership.
	 * @return bool
	 */
	protected function is_initial_membership_payment($membership): bool {

		if (0 !== (int) $membership->get_times_billed()) {
			return false;
		}

		return Membership_Status::PENDING === $membership->get_status()
			|| (Membership_Status::ACTIVE === $membership->get_status() && $membership->get_meta(self::INITIAL_ACTIVATION_META));
	}

	/**
	 * Activate a membership's first period (set at checkout) without renewing it.
	 *
	 * The marker is written before the status save so a concurrent return-URL
	 * confirmation that already sees ACTIVE still treats it as initial.
	 *
	 * @since n.e.x.t
	 *
	 * @param \WP_Ultimo\Models\Membership $membership The membership.
	 * @return bool|\WP_Error True on success.
	 */
	protected function activate_initial_membership($membership) {

		$membership->update_meta(self::INITIAL_ACTIVATION_META, 1);

		$membership->set_status(Membership_Status::ACTIVE);
		$membership->set_auto_renew(true);

		return $membership->save();
	}

	/**
	 * Apply a checkout payment's membership transition when the sale arrives before confirmation.
	 *
	 * Mirrors PayPal_REST_Gateway::transition_membership_after_subscription_payment().
	 *
	 * @since n.e.x.t
	 *
	 * @param \WP_Ultimo\Models\Membership $membership The membership.
	 * @return bool|\WP_Error True on success.
	 */
	protected function transition_membership_for_checkout_payment($membership) {

		if ($this->is_initial_membership_payment($membership)) {
			return $this->activate_initial_membership($membership);
		}

		if (in_array($membership->get_status(), [Membership_Status::CANCELLED, Membership_Status::EXPIRED], true)) {
			return $membership->reactivate(true);
		}

		return $membership->renew(true);
	}

	/**
	 * Handle capture completed event.
	 *
	 * This is triggered for one-time payments.
	 *
	 * @since 2.0.0
	 *
	 * @param array $event_data The capture event data.
	 * @return void
	 */
	protected function handle_capture_completed(array $event_data): void {

		$capture_id = $event_data['id'] ?? '';
		$this->log(sprintf('Capture completed: %s', $capture_id));

		// Capture completed is usually handled during the confirmation flow
		// This webhook is for verification/edge cases
	}

	/**
	 * Handle capture refunded event.
	 *
	 * @since 2.0.0
	 *
	 * @param array $event_data The refund event data.
	 * @return void
	 */
	protected function handle_capture_refunded(array $event_data): void {

		$refund_id  = $event_data['id'] ?? '';
		$capture_id = '';
		$amount     = $event_data['amount']['value'] ?? 0;

		// Find the original capture ID from links
		foreach ($event_data['links'] ?? [] as $link) {
			if ('up' === $link['rel']) {
				// Extract capture ID from the link
				preg_match('/captures\/([A-Z0-9]+)/', $link['href'], $matches);
				$capture_id = $matches[1] ?? '';
				break;
			}
		}

		$this->log(sprintf('Refund processed: %s for capture %s, Amount: %s', $refund_id, $capture_id, $amount));

		if (empty($capture_id)) {
			return;
		}

		// Find the payment
		$payment = wu_get_payment_by('gateway_payment_id', $capture_id);

		if (! $payment) {
			$this->log(sprintf('Refund webhook: payment not found for capture %s', $capture_id), LogLevel::WARNING);
			return;
		}

		// Update payment status if fully refunded
		if ($amount >= $payment->get_total()) {
			$payment->set_status(Payment_Status::REFUND);
			$payment->save();
			$this->log(sprintf('Payment %d marked as refunded', $payment->get_id()));
		}
	}

	/**
	 * Get membership by PayPal subscription ID.
	 *
	 * @since 2.0.0
	 *
	 * @param string $subscription_id The PayPal subscription ID.
	 * @return \WP_Ultimo\Models\Membership|null
	 */
	protected function get_membership_by_subscription(string $subscription_id) {

		if (empty($subscription_id)) {
			return null;
		}

		return wu_get_membership_by('gateway_subscription_id', $subscription_id);
	}

	/**
	 * Log a message.
	 *
	 * @since 2.0.0
	 *
	 * @param string $message The message to log.
	 * @param string $level   Log level.
	 * @return void
	 */
	protected function log(string $message, string $level = 'info'): void {

		wu_log_add('paypal', '[Webhook] ' . $message, $level);
	}
}
