<?php
/**
 * The Membership model.
 *
 * @package WP_Ultimo
 * @subpackage Models
 * @since 2.0.0
 */

namespace WP_Ultimo\Models;

use Psr\Log\LogLevel;
use WP_Ultimo\Checkout\Cart;
use WP_Ultimo\Database\Memberships\Membership_Status;
use WP_Ultimo\Models\Interfaces\Billable;
use WP_Ultimo\Models\Interfaces\Limitable;
use WP_Ultimo\Models\Interfaces\Notable;

// Exit if accessed directly
defined('ABSPATH') || exit;

/**
 * Membership model class. Implements the Base Model.
 *
 * @since 2.0.0
 */
class Membership extends Base_Model implements Limitable, Billable, Notable {

	use Traits\Limitable;
	use Traits\Billable;
	use Traits\Notable;
	use \WP_Ultimo\Traits\WP_Ultimo_Subscription_Deprecated;

	/**
	 * Meta key for swap order.
	 */
	const META_SWAP_ORDER = 'wu_swap_order';

	/**
	 * Meta key for swap scheduled date.
	 */
	const META_SWAP_SCHEDULED_DATE = 'wu_swap_scheduled_date';

	/**
	 * Meta key for cancellation reason.
	 */
	const META_CANCELLATION_REASON = 'cancellation_reason';

	/**
	 * Meta key for discount code.
	 */
	const META_DISCOUNT_CODE = 'discount_code';

	/**
	 * Meta key for verified payment discount.
	 */
	const META_VERIFIED_PAYMENT_DISCOUNT = 'verified_payment_discount';

	/**
	 * Meta key for pending site.
	 */
	const META_PENDING_SITE = 'pending_site';

	/**
	 * Delay before the pending-site watchdog fallback runs.
	 *
	 * @since 2.5.x
	 */
	const PENDING_SITE_PUBLISH_WATCHDOG_DELAY = 5 * MINUTE_IN_SECONDS;

	/**
	 * Prefix for the connection-scoped pending-site publication lock.
	 *
	 * @since 2.16.2
	 */
	const PENDING_SITE_PUBLISH_LOCK_PREFIX = 'wu_pending_site_publish';

	/**
	 * ID of the customer attached to this membership.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	protected $customer_id;

	/**
	 * User ID attached to this membership.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	protected $user_id;

	/**
	 * Plan associated with the membership.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	protected $plan_id;

	/**
	 * Additional products. Services and Packages.
	 *
	 * @since 2.0.0
	 * @var array
	 */
	protected $addon_products = [];

	/**
	 * Currency for this membership. 3-letter currency code.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	protected $currency;

	/**
	 * Initial amount for the subscription. Includes the setup fee.
	 *
	 * @since 2.0.0
	 * @var float
	 */
	protected $initial_amount = 0;

	/**
	 * Is this product recurring?
	 *
	 * @since 2.0.0
	 * @var int|boolean
	 */
	protected $recurring = 1;

	/**
	 * Should auto-renew?
	 *
	 * @since 2.0.0
	 * @var int|boolean
	 */
	protected $auto_renew = 0;

	/**
	 * Time interval between charges.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	protected $duration = 1;

	/**
	 * Time interval unit between charges.
	 *
	 * - day
	 * - week
	 * - month
	 * - year
	 *
	 * @since 2.0.0
	 * @var string
	 */
	protected $duration_unit = 'month';

	/**
	 * Amount to charge recurrently.
	 *
	 * @since 2.0.0
	 * @var float
	 */
	protected $amount = 0;

	/**
	 * Date of creation of this membership.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	protected $date_created;

	/**
	 * Date of activation of this membership.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	protected $date_activated;

	/**
	 * Date of the end of the trial period.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	protected $date_trial_end;

	/**
	 * Date of the next renewal.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	protected $date_renewed;

	/**
	 * Date of the cancellation.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	protected $date_cancellation;

	/**
	 * Date of expiration.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	protected $date_expiration;

	/**
	 * Change of the payment completion for the plan value.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	protected $date_payment_plan_completed;

	/**
	 * Amount of times this membership got billed.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	protected $times_billed = 0;

	/**
	 * Maximum times we should charge this membership.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	protected $billing_cycles;

	/**
	 * Status of the membership.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	protected $status;

	/**
	 * ID of the customer on the payment gateway database.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	protected $gateway_customer_id;

	/**
	 * ID of the subscription on the payment gateway database.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	protected $gateway_subscription_id;

	/**
	 * ID of the gateway being used on this subscription.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	protected $gateway;

	/**
	 * Signup method used to create this membership.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	protected $signup_method;

	/**
	 * Plan that this membership upgraded from.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	protected $upgraded_from;

	/**
	 * Date this membership was last modified.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	protected $date_modified;

	/**
	 * If this membership is disabled.
	 *
	 * @since 2.0.0
	 * @var bool
	 */
	protected $disabled;


	/**
	 * The discount code applied to this membership
	 *
	 * @since 2.0.20
	 * @var \WP_Ultimo\Models\Discount_Code
	 */
	protected $discount_code;

	/**
	 * The reason for the cancellation of this membership
	 *
	 * @since 2.1.2
	 * @var string
	 */
	protected $cancellation_reason;

	/**
	 * Network ID for multinetwork support.
	 *
	 * @since 2.3.0
	 * @var int|null
	 */
	protected $network_id;

	/**
	 * Keep original list of products, compiled lazily during change detection.
	 *
	 * If the products are changed for some reason,
	 * we need to run additional code to handle updates
	 * in other parts of the code.
	 *
	 * For example, when products change, we
	 * might need to change the user role in every
	 * sub-site belonging to that membership.
	 *
	 * @since 2.0.10
	 * @var array|null Null until the original products have been resolved.
	 */
	protected $compiled_product_list;

	/**
	 * Keep original gateway info.
	 *
	 * If some gateway info change for some reason,
	 * we need to run additional code to handle updates
	 * in other parts of the code (eg: Cancel other gateways).
	 *
	 * @since 2.0.15
	 * @var array
	 */
	protected $gateway_info = [];

	/**
	 * Query Class to the static query methods.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	protected $query_class = \WP_Ultimo\Database\Memberships\Membership_Query::class;

	/**
	 * Constructs the object via the constructor arguments
	 *
	 * @since 2.0.0
	 *
	 * @param object $object_model Std object with model parameters.
	 */
	public function __construct($object_model = null) {

		parent::__construct($object_model);

		$this->gateway_info = [
			'gateway'                 => $this->get_gateway(),
			'gateway_customer_id'     => $this->get_gateway_customer_id(),
			'gateway_subscription_id' => $this->get_gateway_subscription_id(),
		];
	}

	/**
	 * Set the validation rules for this particular model.
	 *
	 * To see how to setup rules, check the documentation of the
	 * validation library we are using: https://github.com/rakit/validation
	 *
	 * @since 2.0.0
	 * @link https://github.com/rakit/validation
	 * @return array
	 */
	public function validation_rules() {

		$currency = wu_get_setting('currency_symbol', 'USD');

		$membership_status = new \WP_Ultimo\Database\Memberships\Membership_Status();

		$membership_status = $membership_status->get_allowed_list(true);

		return [
			'customer_id'         => 'required|integer|exists:\WP_Ultimo\Models\Customer,id',
			'user_id'             => 'integer',
			'plan_id'             => 'required|integer|exists:\WP_Ultimo\Models\Product,id',
			'currency'            => "default:{$currency}",
			'duration'            => 'numeric|default:1',
			'duration_unit'       => 'in:day,week,month,year',
			'initial_amount'      => 'numeric',
			'auto_renew'          => 'boolean|default:1',
			'status'              => "in:{$membership_status}|default:pending",
			'gateway_customer_id' => 'default:',
			'upgraded_from'       => 'default:',
			'amount'              => 'numeric|default:0',
			'billing_cycles'      => 'numeric|default:0',
			'times_billed'        => 'integer|default:0',
			'gateway'             => 'default:',
			'signup_method'       => 'default:',
			'disabled'            => 'default:0',
			'recurring'           => 'default:0',
			'network_id'          => 'integer|nullable',
		];
	}

	/**
	 * Gets the customer object associated with this membership.
	 *
	 * @since 2.0.0
	 * @return \WP_Ultimo\Models\Customer;
	 */
	public function get_customer() {

		return wu_get_customer($this->get_customer_id());
	}

	/**
	 * Get the value of customer_id.
	 *
	 * @since 2.0.0
	 * @return int
	 */
	public function get_customer_id() {

		return absint($this->customer_id);
	}

	/**
	 * Set the value of customer_id.
	 *
	 * @since 2.0.0
	 * @param int $customer_id The ID of the customer attached to this membership.
	 * @return void
	 */
	public function set_customer_id($customer_id): void {

		$this->customer_id = absint($customer_id);
	}

	/**
	 * Checks if a given customer should have access to this site options.
	 *
	 * @since 2.0.0
	 *
	 * @param int $customer_id The customer id to check.
	 * @return boolean
	 */
	public function is_customer_allowed($customer_id = false) {

		if (current_user_can('manage_network')) {
			return true;
		}

		if ( ! $customer_id) {
			/*
			 * Resolve the current customer.
			 *
			 * `WP_Ultimo()->currents->get_customer()` returns the
			 * customer cached on the Current singleton, populated
			 * by Current::load_currents() — a method hooked to the
			 * `init` and `wp` actions. The wu-ajax light-ajax
			 * pipeline dispatches `wu_ajax_*` handlers at
			 * `plugins_loaded` priority 20 and calls die() before
			 * `init` ever fires, so the cache is null even when
			 * the user IS logged in as a real customer. Without
			 * the fallback below, every membership-gated wu_form
			 * action (delete site, change payment method, change
			 * default site, etc.) returns a spurious "not allowed"
			 * for the rightful owner.
			 *
			 * `wu_get_current_customer()` derives the customer
			 * directly from `get_current_user_id()` and has no
			 * dependency on the Current singleton having loaded.
			 *
			 * Mirrors the equivalent fix in
			 * Site::is_customer_allowed().
			 */
			$customer = WP_Ultimo()->currents->get_customer();

			if ( ! $customer) {
				$customer = wu_get_current_customer();
			}

			$customer_id = $customer ? $customer->get_id() : 0;
		}

		$customer_id            = absint($customer_id);
		$membership_customer_id = absint($this->get_customer_id());

		$allowed = $customer_id && $membership_customer_id && $membership_customer_id === $customer_id;

		return apply_filters('wu_membership_is_customer_allowed', $allowed, $customer_id, $this);
	}

	/**
	 * Get the value of user_id.
	 *
	 * @since 2.0.0
	 * @return int
	 */
	public function get_user_id() {

		return $this->user_id;
	}

	/**
	 * Set the value of user_id.
	 *
	 * @since 2.0.0
	 * @param int $user_id The user ID attached to this membership.
	 * @return void
	 */
	public function set_user_id($user_id): void {

		$this->user_id = absint($user_id);
	}

	/**
	 * Get the value of plan_id.
	 *
	 * @since 2.0.0
	 * @return int
	 */
	public function get_plan_id() {

		return (int) $this->plan_id;
	}

	/**
	 * Returns the plan that created this membership.
	 *
	 * @since 2.0.0
	 * @return \WP_Ultimo\Models\Product|false
	 */
	public function get_plan() {

		$plan = wu_get_product($this->get_plan_id());

		// Get the correct variation if exists
		if ($plan && ($plan->get_duration() !== $this->get_duration() || $plan->get_duration_unit() !== $this->get_duration_unit())) {
			$variation = $plan->get_as_variation($this->get_duration(), $this->get_duration_unit());

			$plan = ($variation ?: null) ?? $plan;
		}

		return $plan;
	}

	/**
	 * Set plan associated with the membership.
	 *
	 * @since 2.0.0
	 * @param int $plan_id The plan ID associated with the membership.
	 * @return void
	 */
	public function set_plan_id($plan_id): void {

		$this->plan_id = absint($plan_id);
	}

	/**
	 * Checks if this membership has a plan.
	 *
	 * @since 2.0.0
	 * @return boolean
	 */
	public function has_plan() {

		return ! empty($this->get_plan());
	}

	/**
	 * Get additional product objects.
	 *
	 * @since 2.0.0
	 * @return \WP_Ultimo\Models\Product[] A list of the addon projects.
	 */
	public function get_addons(): array {

		$addons = array_map('wu_get_product', $this->get_addon_ids());

		return array_filter($addons);
	}

	/**
	 * Checks if the given membership has addon products.
	 *
	 * @since 2.0.0
	 * @return boolean
	 */
	public function has_addons() {

		return ! empty($this->get_addons());
	}

	/**
	 * Gets a list of product ids for addons.
	 *
	 * @since 2.0.0
	 */
	public function get_addon_ids(): array {

		return array_map('absint', array_keys((array) $this->addon_products));
	}

	/**
	 * Adds an an addon product from this membership.
	 *
	 * @since 2.0.0
	 *
	 * @param int     $product_id The product id.
	 * @param integer $quantity The quantity.
	 * @return void
	 */
	public function add_product($product_id, $quantity = 1): void {

		$has_product = wu_get_isset($this->addon_products, $product_id);

		if ($has_product && $this->addon_products[ $product_id ] >= 0) {
			$this->addon_products[ $product_id ] += $quantity;
		} else {
			$this->addon_products[ $product_id ] = $quantity;
		}

		if ($this->addon_products[ $product_id ] <= 0) {
			unset($this->addon_products[ $product_id ]);
		}
	}

	/**
	 * Removes a product from the membership.
	 *
	 * @since 2.0.0
	 *
	 * @param integer $product_id The product id.
	 * @param integer $quantity The quantity to remove.
	 * @return void
	 */
	public function remove_product($product_id, $quantity = 1): void {

		$has_product = wu_get_isset($this->addon_products, $product_id);

		if ($has_product && $this->addon_products[ $product_id ] >= 0) {
			$this->addon_products[ $product_id ] -= $quantity;
		}

		if ($this->addon_products[ $product_id ] <= 0) {
			unset($this->addon_products[ $product_id ]);
		}
	}

	/**
	 * Get additional products. Services and Packages.
	 *
	 * @since 2.0.0
	 * @return array
	 */
	public function get_addon_products() {

		$products = [];

		$this->addon_products = is_array($this->addon_products) ? $this->addon_products : [];

		foreach ($this->addon_products as $product_id => $quantity) {
			$product = wu_get_product($product_id);

			if ( ! $product) {
				continue;
			}

			$products[] = [
				'quantity' => $quantity,
				'product'  => $product,
			];
		}

		return $products;
	}

	/**
	 * Returns a list with all products, including the plan.
	 *
	 * @since 2.0.0
	 * @return array
	 */
	public function get_all_products() {
		$product  = $this->get_plan();
		$products = [];
		if ($product) {
			$products[] = [
				'quantity' => 1,
				'product'  => $product,
			];
		}

		return array_merge($products, $this->get_addon_products());
	}

	/**
	 * Set additional products. Services and Packages.
	 *
	 * @since 2.0.0
	 * @param mixed $addon_products Additional products related to this membership. Services, Packages or other types of products.
	 * @return void
	 */
	public function set_addon_products($addon_products): void {

		$this->addon_products = maybe_unserialize($addon_products);
	}

	/**
	 * Changes the membership products and totals.
	 *
	 * This is used when a upgrade, downgrade or addon
	 * checkout is processed.
	 *
	 * It takes a Cart object and uses that to construct
	 * the new membership parameters.
	 *
	 * Important: this method does not SAVE the changes
	 * you need to explicitly call save() after a swap
	 * to persist the changes.
	 *
	 * @since 2.0.0
	 *
	 * @param Cart $order The cart object.
	 * @return \WP_Ultimo\Models\Membership|\WP_Error
	 */
	public function swap($order) {

		if ( ! is_a($order, Cart::class)) {
			return new \WP_Error('invalid-date', __('Swap Cart is invalid.', 'ultimate-multisite'));
		}

		/*
		 * For addon-only carts, we merge new addons with existing ones.
		 * For plan changes (upgrade/downgrade), we replace all products.
		 *
		 * @since 2.0.12
		 */
		$is_addon_cart = 'addon' === $order->get_cart_type();

		$plan_changed = false;

		if ( ! $is_addon_cart) {
			// Clear the current addons for plan changes.
			$this->addon_products = [];
		}

		/*
		 * We'll do that based on the line items,
		 * we do it that way because it is the only
		 * place where we have quantity info, as well
		 * as product ID.
		 */
		foreach ($order->get_line_items() as $line_item) {
			$product = $line_item->get_product();

			/**
			 * We only care about products.
			 */
			if (empty($product)) {
				continue;
			}

			/*
			 * Checks if this is a plan.
			 *
			 * If that's the case, we need to replace the current
			 * plan id.
			 */
			if (wu_is_plan_type($product->get_type())) {
				if ($this->get_plan_id() && absint($product->get_id()) !== absint($this->get_plan_id())) {
					$plan_changed = true;
				}

				$this->set_plan_id($product->get_id());

				continue;
			}

			/*
			 * For other products,
			 * we add them as addons.
			 */
			$this->add_product($product->get_id(), $line_item->get_quantity());
		}

		/*
		 * Limitation overrides saved on the membership take precedence over
		 * the plan, so they would keep applying after an upgrade or downgrade.
		 * Clear them when the plan changes; they are persisted on save().
		 */
		if ($plan_changed) {
			$this->clear_limitation_overrides();
		}

		/*
		 * For addon carts, don't update the recurring amount/duration
		 * since we're not changing the plan, just adding products.
		 *
		 * @since 2.0.12
		 */
		if ( ! $is_addon_cart) {
			$this->set_amount($order->get_recurring_total());
			$this->set_initial_amount($order->get_total());
			$this->set_recurring($order->has_recurring());

			$this->set_duration($order->get_duration());
			$this->set_duration_unit($order->get_duration_unit());
		}

		/*
		 * Returns self for chaining.
		 */
		return $this;
	}

	/**
	 * Clears the limitation overrides saved on the membership.
	 *
	 * Overrides take precedence over the plan, so they must be cleared when
	 * the plan changes. The change is persisted on save().
	 *
	 * @since 2.22.0
	 * @return void
	 */
	public function clear_limitation_overrides() {

		$this->meta['wu_limitations'] = [];
		$this->limitations            = [];
	}

	/**
	 * Schedule a swap for the membership.
	 *
	 * @since 2.0.0
	 *
	 * @param Cart           $order The cart representing the change.
	 * @param string|boolean $schedule_date The date to schedule the change for.
	 * @return int|\WP_Error
	 */
	public function schedule_swap($order, $schedule_date = false) {

		if (empty($schedule_date)) {
			$schedule_date = $this->get_date_expiration();
		}

		if ( ! wu_validate_date($schedule_date)) {
			return new \WP_Error('invalid-date', __('Schedule date is invalid.', 'ultimate-multisite'));
		}

		if ( ! is_a($order, Cart::class)) {
			return new \WP_Error('invalid-date', __('Swap Cart is invalid.', 'ultimate-multisite'));
		}

		$date_instance = wu_date($schedule_date);

		/*
		 * Saves the order.
		 */
		$this->update_meta('wu_swap_order', $order);
		$this->update_meta('wu_swap_scheduled_date', $schedule_date);

		/*
		 * Remove the previous swaps.
		 */
		wu_unschedule_action(
			'wu_async_membership_swap',
			[
				'membership_id' => $this->get_id(),
			],
			'membership'
		);

		/*
		 * Schedule the swap.
		 */
		return wu_schedule_single_action(
			$date_instance->format('U'),
			'wu_async_membership_swap',
			[
				'membership_id' => $this->get_id(),
			],
			'membership'
		);
	}

	/**
	 * Returns the scheduled swap, if any.
	 *
	 * @since 2.0.0
	 * @return object|false
	 */
	public function get_scheduled_swap() {

		$order          = $this->get_meta(self::META_SWAP_ORDER);
		$scheduled_date = $this->get_meta(self::META_SWAP_SCHEDULED_DATE);

		// Do not clean up here: a read on another site must never drop a scheduled change.
		if ( ! $scheduled_date || ! is_a($order, Cart::class)) {
			return false;
		}

		return (object) [
			'order'          => $order,
			'scheduled_date' => $scheduled_date,
		];
	}

	/**
	 * Removes a schedule swap.
	 *
	 * @since 2.0.0
	 * @return void
	 */
	public function delete_scheduled_swap(): void {

		$this->delete_meta(self::META_SWAP_ORDER);

		$this->delete_meta(self::META_SWAP_SCHEDULED_DATE);

		wu_unschedule_action(
			'wu_async_membership_swap',
			[
				'membership_id' => $this->get_id(),
			],
			'membership'
		);

		do_action('wu_membership_delete_scheduled_swap', $this);
	}

	/**
	 * Cancels a scheduled swap and keeps the current products.
	 *
	 * The gateway subscription may already charge the scheduled price from the
	 * next billing date, so it is set back to the current products first.
	 *
	 * @since n.e.x.t
	 * @return true|\WP_Error
	 */
	public function cancel_scheduled_swap() {

		if ( ! $this->get_scheduled_swap()) {
			return new \WP_Error('no-scheduled-swap', __('There is no scheduled change to cancel.', 'ultimate-multisite'));
		}

		$gateway = wu_get_gateway($this->get_gateway());

		if ($gateway && $this->get_gateway_subscription_id()) {
			$updated = $gateway->process_membership_update($this, $this->get_customer());

			if (is_wp_error($updated)) {
				return $updated;
			}
		}

		$this->delete_scheduled_swap();

		return true;
	}

	/**
	 * Returns the amount recurring in a human-friendly way.
	 *
	 * @since 2.0.0
	 * @return string
	 */
	public function get_recurring_description() {

		$duration      = $this->get_duration();
		$duration_unit = wu_get_translatable_string($duration <= 1 ? $this->get_duration_unit() : $this->get_duration_unit() . 's');

		if ($duration <= 1) {
			return $duration_unit;
		}

		return sprintf(
			// translators: %1$s: the duration number, %2$s: the duration unit (days, weeks, months, etc).
			__('every %1$s %2$s', 'ultimate-multisite'),
			$duration,
			$duration_unit
		);
	}

	/**
	 * Returns the times billed in a human-friendly way.
	 *
	 * @since 2.0.0
	 */
	public function get_times_billed_description(): string {

		// translators: times billed / subscription duration in cycles. e.g. 1/12 cycles
		$description = __('%1$s / %2$s cycles', 'ultimate-multisite');

		if ($this->is_forever_recurring()) {

			// translators: the place holder is the number of times the membership was billed.
			$description = __('%1$s / until cancelled', 'ultimate-multisite');
		}

		return sprintf($description, $this->get_times_billed(), $this->get_billing_cycles());
	}

	/**
	 * Returns the membership price structure in a way human can understand it.
	 *
	 * @since 2.0.0
	 */
	public function get_price_description(): string {

		$pricing = [];

		if ($this->is_recurring()) {
			$duration = $this->get_duration();

			$formatted_price = wu_format_currency($this->get_amount(), $this->get_currency());
			$duration_unit   = wu_get_translatable_string($duration <= 1 ? $this->get_duration_unit() : $this->get_duration_unit() . 's');

			if ($duration <= 1) {
				$message = sprintf(
					// translators: %1$s: the formatted price, %2$s: the duration unit (day, week, month, etc).
					__('%1$s / %2$s', 'ultimate-multisite'),
					$formatted_price,
					$duration_unit
				);
			} else {
				$message = sprintf(
					// translators: %1$s: the formatted price, %2$s: the duration number, %3$s: the duration unit (days, weeks, months, etc).
					__('%1$s every %2$s %3$s', 'ultimate-multisite'),
					$formatted_price,
					$duration,
					$duration_unit
				);
			}

			$pricing['subscription'] = $message;

			if ( ! $this->is_forever_recurring()) {
				$billing_cycles_message = sprintf(
					// translators: %s is the number of billing cycles.
					_n('for %s cycle', 'for %s cycles', $this->get_billing_cycles(), 'ultimate-multisite'),
					$this->get_billing_cycles()
				);

				$pricing['subscription'] .= ' ' . $billing_cycles_message;
			}
		} else {
			$pricing['subscription'] = sprintf(
				// translators: %1$s is the formatted price of the product
				__('%1$s one time payment', 'ultimate-multisite'),
				wu_format_currency($this->get_initial_amount(), $this->get_currency())
			);
		}

		if ($this->is_free()) {
			$pricing['subscription'] = __('Free!', 'ultimate-multisite');
		}

		return implode(' + ', $pricing);
	}

	/**
	 * Get the value of currency.
	 *
	 * @since 2.0.0
	 * @return string
	 */
	public function get_currency() {

		if (! empty($this->currency)) {
			return $this->currency;
		}

		return wu_get_setting('currency_symbol', 'USD');
	}

	/**
	 * Set the value of currency.
	 *
	 * @since 2.0.0
	 * @param string $currency The currency that this membership. It's a 3-letter code. E.g. 'USD'.
	 * @return void
	 */
	public function set_currency($currency): void {

		$this->currency = $currency;
	}

	/**
	 * Get time interval between charges.
	 *
	 * @return int
	 */
	public function get_duration() {

		return absint($this->duration);
	}

	/**
	 * Set time interval between charges.
	 *
	 * @param int $duration The interval period between a charge. Only the interval amount, the unit will be defined in another property.
	 */
	public function set_duration($duration): void {

		$this->duration = absint($duration);
	}

	/**
	 * Get time interval unit between charges.
	 *
	 * @return string
	 */
	public function get_duration_unit() {

		return $this->duration_unit;
	}

	/**
	 * Set time interval unit between charges.
	 *
	 * @param string $duration_unit The duration amount type. Can be 'day', 'week', 'month' or 'year'.
	 */
	public function set_duration_unit($duration_unit): void {

		$this->duration_unit = $duration_unit;
	}

	/**
	 * Get the product amount.
	 *
	 * @return int
	 */
	public function get_amount() {

		return $this->amount;
	}

	/**
	 * Get normalized amount. This is used to calculate MRR>
	 *
	 * @since 2.0.0
	 * @return float
	 */
	public function get_normalized_amount() {

		$amount = $this->get_amount();

		if ($this->is_recurring()) {
			return $amount;
		}

		$duration = $this->get_duration();

		if ( ! $duration ) {
			return $amount;
		}

		$normalized_duration_unit = wu_convert_duration_unit_to_month($this->get_duration_unit());

		return $amount / $duration * $normalized_duration_unit;
	}

	/**
	 * Set the product amount.
	 *
	 * @param float $amount The product amount.
	 */
	public function set_amount($amount): void {

		$this->amount = wu_to_float($amount);
	}

	/**
	 * Get the product setup fee.
	 *
	 * @return int
	 */
	public function get_initial_amount() {

		return $this->initial_amount;
	}

	/**
	 * Set the product setup fee.
	 *
	 * @param float $initial_amount The initial amount charged for this membership, including the setup fee.
	 */
	public function set_initial_amount($initial_amount): void {

		$this->initial_amount = wu_to_float($initial_amount);
	}

	/**
	 * Get the value of date_created.
	 *
	 * @since 2.0.0
	 * @return string
	 */
	public function get_date_created() {

		return $this->date_created;
	}

	/**
	 * Set the value of date_created.
	 *
	 * @since 2.0.0
	 * @param string $date_created Date of creation of this membership.
	 * @return void
	 */
	public function set_date_created($date_created): void {

		$this->date_created = $date_created;
	}

	/**
	 * Get the value of date_activated.
	 *
	 * @since 2.0.0
	 * @return string
	 */
	public function get_date_activated() {

		return $this->date_activated;
	}

	/**
	 * Set the value of date_activated.
	 *
	 * @since 2.0.0
	 * @param string $date_activated Date when this membership was activated.
	 * @return void
	 */
	public function set_date_activated($date_activated): void {

		$this->date_activated = $date_activated;
	}

	/**
	 * Get the value of date_trial_end.
	 *
	 * @since 2.0.0
	 * @return string
	 */
	public function get_date_trial_end() {

		return $this->date_trial_end;
	}

	/**
	 * Set the value of date_trial_end.
	 *
	 * @since 2.0.0
	 * @param string $date_trial_end Date when the trial period ends, if this membership has or had a trial period.
	 * @return void
	 */
	public function set_date_trial_end($date_trial_end): void {

		$this->date_trial_end = $date_trial_end;
	}

	/**
	 * Get the value of date_renewed.
	 *
	 * @since 2.0.0
	 * @return string
	 */
	public function get_date_renewed() {

		return $this->date_renewed;
	}

	/**
	 * Set the value of date_renewed.
	 *
	 * @since 2.0.0
	 * @param string $date_renewed Date when the membership was renewed.
	 * @return void
	 */
	public function set_date_renewed($date_renewed): void {

		$this->date_renewed = $date_renewed;
	}

	/**
	 * Get the value of date_cancellation.
	 *
	 * @since 2.0.0
	 * @return string
	 */
	public function get_date_cancellation() {

		return $this->date_cancellation;
	}

	/**
	 * Set the value of date_cancellation.
	 *
	 * @since 2.0.0
	 * @param string $date_cancellation Date when the membership was cancelled.
	 * @return void
	 */
	public function set_date_cancellation($date_cancellation): void {

		$this->date_cancellation = $date_cancellation;
	}

	/**
	 * Get the cancellation reason
	 *
	 * @since 2.1.2
	 * @return string
	 */
	public function get_cancellation_reason() {

		if ($this->get_status() !== Membership_Status::CANCELLED) {
			return '';
		}

		if (null === $this->cancellation_reason) {
			$this->cancellation_reason = $this->get_meta(self::META_CANCELLATION_REASON);
		}

		return (string) $this->cancellation_reason;
	}

	/**
	 * Set the reason to cancel the membership.
	 *
	 * @since 2.1.2
	 * @param string $reason The reason to cancel the membership.
	 * @return void
	 */
	public function set_cancellation_reason($reason): void {

		$this->meta[ self::META_CANCELLATION_REASON ] = $reason;
		$this->cancellation_reason                    = $reason;
	}

	/**
	 * Get the value of date_expiration.
	 *
	 * @since 2.0.0
	 * @return string
	 */
	public function get_date_expiration() {

		return $this->date_expiration;
	}

	/**
	 * Set the value of date_expiration.
	 *
	 * @since 2.0.0
	 * @param string $date_expiration Date when the membership will expiry.
	 * @return void
	 */
	public function set_date_expiration($date_expiration): void {

		$this->date_expiration = $date_expiration;
	}

	/**
	 * Calculate a new expiration date.
	 *
	 * @since 2.0.0
	 *
	 * @param bool $from_today Whether to calculate from today (`true`), or extend the existing expiration date (`false`).
	 * @param bool $trial      Whether or not this is for a free trial.
	 * @return String Date in Y-m-d H:i:s format or null if is a lifetime membership.
	 */
	public function calculate_expiration($from_today = false, $trial = false) {

		// Get the member's current expiration date
		$expiration           = $this->get_date_expiration();
		$expiration_timestamp = 0;

		if ( ! $this->is_recurring()) {
			return null;
		}

		if ($expiration && wu_validate_date($expiration)) {
			$expiration_timestamp = wu_date($expiration)->format('U');
		}

		// Determine what date to use as the start for the new expiration calculation
		if (!$from_today && $expiration_timestamp > wu_get_current_time('timestamp', true)) { // phpcs:ignore

			$base_timestamp = $expiration_timestamp;
		} else {
			$base_timestamp = wu_get_current_time('timestamp', true); // phpcs:ignore
		}

		if ($this->get_duration() > 0) {
			$expire_timestamp = strtotime('+' . $this->get_duration() . ' ' . $this->get_duration_unit() . ' 23:59:59', $base_timestamp);

			$extension_days = ['29', '30', '31'];

			if (in_array(gmdate('j', $expire_timestamp), $extension_days, true) && 'month' === $this->get_duration_unit()) {
				$month = gmdate('n', $expire_timestamp);

				if ($month < 12) {
					++$month;

					$year = gmdate('Y', $expire_timestamp);
				} else {
					$month = 1;

					$year = gmdate('Y', $expire_timestamp) + 1;
				}

				$expire_timestamp = mktime(0, 0, 0, $month, 1, $year);
			}

			$expiration = gmdate('Y-m-d 23:59:59', $expire_timestamp);
		} else {
			$expiration = null; // tag as lifetime.

		}

		/**
		 * Filters the calculated expiration date.
		 *
		 * @param string         $expiration    Calculated expiration date in MySQL format.
		 * @param int            $membership_id ID of the membership.
		 * @param \WP_Ultimo\Models\Membership $membership Membership object.
		 *
		 * @since 2.0
		 */
		$expiration = apply_filters('wu_membership_calculated_date_expiration', $expiration, $this->get_id(), $this);

		return $expiration;
	}

	/**
	 * Get the value of date_payment_plan_completed.
	 *
	 * @since 2.0.0
	 * @return string
	 */
	public function get_date_payment_plan_completed() {

		return $this->date_payment_plan_completed;
	}

	/**
	 * Set the value of date_payment_plan_completed.
	 *
	 * @since 2.0.0
	 * @param string $date_payment_plan_completed Change of the payment completion for the plan value.
	 * @return void
	 */
	public function set_date_payment_plan_completed($date_payment_plan_completed): void {

		$this->date_payment_plan_completed = $date_payment_plan_completed;
	}

	/**
	 * Get the value of auto_renew.
	 *
	 * @since 2.0.0
	 * @return boolean
	 */
	public function should_auto_renew() {

		return (bool) $this->auto_renew;
	}

	/**
	 * Deprecated: get_auto_renew
	 *
	 * @since 2.0.0
	 * @return boolean
	 */
	public function get_auto_renew() {

		_deprecated_function(__METHOD__, '2.0.0', 'should_auto_renew()');

		return $this->should_auto_renew();
	}

	/**
	 * Set the value of auto_renew.
	 *
	 * @since 2.0.0
	 * @param bool $auto_renew If this membership should auto-renewal.
	 * @return void
	 */
	public function set_auto_renew($auto_renew): void {

		$this->auto_renew = (bool) $auto_renew;
	}

	/**
	 * Verify the active gateway has a usable renewal credential before this
	 * membership is persisted with `auto_renew=1`.
	 *
	 * Runs only when the membership claims to auto-renew (recurring + auto_renew
	 * + a real paid gateway). Gateway integrations answer via the
	 * `wu_membership_has_renewal_credential` filter:
	 *
	 *  - `true`  → credential verified; persist unchanged.
	 *  - `false` → no credential / known-broken signature; the membership is
	 *              still saved but `auto_renew` is forced off and a meta flag is
	 *              recorded so admin/support can recover the buyer before the
	 *              renewal cron fires (otherwise renewal would silently fail
	 *              weeks later and cancel the membership with a thin audit trail).
	 *  - `null`  → no opinion (default); behaviour unchanged.
	 *
	 * Free / manual / empty-gateway memberships and non-recurring memberships
	 * skip the check entirely.
	 *
	 * @since 2.5.2
	 * @return void
	 */
	protected function maybe_downgrade_auto_renew_without_credential() {

		if ( ! $this->should_auto_renew() || ! $this->is_recurring()) {
			return;
		}

		$gateway = (string) $this->get_gateway();

		if ('' === $gateway || 'free' === $gateway || 'manual' === $gateway) {
			return;
		}

		/*
		 * Already flagged on a prior save — keep auto_renew off but don't re-log
		 * or fire the event again. Admin/buyer recovery flow clears the meta
		 * explicitly when re-authorization succeeds.
		 */
		if ($this->get_meta('wu_renewal_credential_missing')) {
			$this->set_auto_renew(false);

			return;
		}

		/**
		 * Filters whether the active gateway has a usable renewal credential
		 * stored for this membership.
		 *
		 * Gateways should add a listener that returns `true` when they have
		 * persisted a renewable token / subscription id / billing agreement,
		 * and `false` when the checkout completed but the recurring credential
		 * was NOT saved (e.g. PPCP intent=CAPTURE on a recurring cart with no
		 * vault reference). Leave the default `null` to opt out.
		 *
		 * @since 2.5.2
		 *
		 * @param bool|null                    $verified   `true`, `false`, or `null` (unknown).
		 * @param \WP_Ultimo\Models\Membership $membership The membership being saved.
		 */
		$verified = apply_filters('wu_membership_has_renewal_credential', null, $this);

		if (false !== $verified) {
			return;
		}

		$id                      = $this->get_id();
		$gateway_subscription_id = (string) $this->get_gateway_subscription_id();

		wu_log_add(
			"membership-{$id}",
			sprintf(
				'Membership #%1$d: gateway "%2$s" reported no renewal credential at save time (gateway_subscription_id=%3$s). Forcing auto_renew=0; admin notification queued so the buyer can re-authorize before the renewal cron fires.',
				$id,
				$gateway,
				'' !== $gateway_subscription_id ? $gateway_subscription_id : '(empty)'
			),
			LogLevel::WARNING
		);

		$this->set_auto_renew(false);
		$this->update_meta('wu_renewal_credential_missing', gmdate('Y-m-d H:i:s'));

		/**
		 * Fires when a membership save was about to claim auto-renewal but the
		 * gateway integration could not confirm a renewal credential.
		 *
		 * @since 2.5.2
		 *
		 * @param \WP_Ultimo\Models\Membership $membership The membership.
		 */
		do_action('wu_membership_renewal_credential_missing', $this);
	}

	/**
	 * Get the discount code applied if exist.
	 *
	 * @since 2.0.20
	 * @return \WP_Ultimo\Models\Discount_Code|false
	 */
	public function get_discount_code() {

		if (null === $this->discount_code) {
			$this->discount_code = $this->get_meta(self::META_DISCOUNT_CODE);
		}

		// Get discount code from original payment for compatibility
		if (empty($this->discount_code) && ! $this->get_meta(self::META_VERIFIED_PAYMENT_DISCOUNT)) {
			$original_payment = wu_get_payments(
				[
					'number'        => 1,
					'membership_id' => $this->get_id(),
					'orderby'       => 'id',
					'order'         => 'ASC',
				]
			);

			if (isset($original_payment[0])) {
				$original_cart = $original_payment[0]->get_meta(Payment::META_ORIGINAL_CART);

				$this->discount_code = $original_cart ? $original_cart->get_discount_code() : false;

				if ($this->discount_code) {
					$this->update_meta(self::META_DISCOUNT_CODE, $this->discount_code);
				}
			}

			$this->update_meta(self::META_VERIFIED_PAYMENT_DISCOUNT, true);
		}

		return $this->discount_code;
	}

	/**
	 * Set the value of discount_code.
	 *
	 * @since 2.0.20
	 * @param string|\WP_Ultimo\Models\Discount_Code $discount_code Discount code object.
	 * @return void
	 */
	public function set_discount_code($discount_code): void {

		if (is_a($discount_code, '\WP_Ultimo\Models\Discount_Code')) {
			$this->meta[ self::META_DISCOUNT_CODE ] = $discount_code;
			$this->discount_code                    = $discount_code;

			return;
		}

		$discount_code = wu_get_discount_code_by_code($discount_code);

		if ( ! $discount_code) {
			return;
		}

		$this->meta[ self::META_DISCOUNT_CODE ] = $discount_code;
		$this->discount_code                    = $discount_code;
	}

	/**
	 * Get the value of times_billed.
	 *
	 * @since 2.0.0
	 * @return int
	 */
	public function get_times_billed() {

		return (int) $this->times_billed;
	}

	/**
	 * Set the value of times_billed.
	 *
	 * @since 2.0.0
	 * @param int $times_billed Amount of times this membership got billed.
	 * @return void
	 */
	public function set_times_billed($times_billed): void {

		$this->times_billed = $times_billed;
	}

	/**
	 * Increments times billed.
	 *
	 * @since 2.0.0
	 *
	 * @param integer $number Amount to increment by.
	 * @return \WP_Ultimo\Models\Membership
	 */
	public function add_to_times_billed($number = 1) {

		$times_billed = absint($this->get_times_billed());

		$this->set_times_billed(($times_billed + $number));

		return $this;
	}

	/**
	 * Get the value of billing_cycles.
	 *
	 * @since 2.0.0
	 * @return int
	 */
	public function get_billing_cycles() {

		return $this->billing_cycles;
	}

	/**
	 * Checks if this product recurs forever.
	 *
	 * @since 2.0.0
	 * @return boolean
	 */
	public function is_forever_recurring() {

		return empty($this->get_billing_cycles());
	}

	/**
	 * Checks if we are on the max renewals.
	 *
	 * @since 2.0.0
	 * @return boolean
	 */
	public function at_maximum_renewals() {

		if ( ! $this->is_forever_recurring()) {
			return false;
		}

		$times_billed = $this->get_times_billed() - 1; // Subtract 1 to exclude initial payment.
		$renew_times  = $this->get_billing_cycles();

		return $times_billed >= $renew_times;
	}

	/**
	 * Set the value of billing_cycles.
	 *
	 * @since 2.0.0
	 * @param int $billing_cycles Maximum times we should charge this membership.
	 * @return void
	 */
	public function set_billing_cycles($billing_cycles): void {

		$this->billing_cycles = $billing_cycles;
	}

	/**
	 * Returns the default billing address.
	 *
	 * Classes that implement this trait need to implement
	 * this method.
	 *
	 * @since 2.0.0
	 * @return \WP_Ultimo\Objects\Billing_Address
	 */
	public function get_default_billing_address() {

		$billing_address = new \WP_Ultimo\Objects\Billing_Address();

		$customer = $this->get_customer();

		if ($customer) {
			return $customer->get_billing_address();
		}

		return $billing_address;
	}

	/**
	 * Checks if the current membership has a active status.
	 *
	 * @since 2.0.0
	 * @return boolean
	 */
	public function is_active() {

		$active_statuses = [
			Membership_Status::ACTIVE,
			Membership_Status::ON_HOLD,
		];

		$active = in_array($this->status, $active_statuses, true);

		return apply_filters('wu_membership_is_active', $active, $this);
	}

	/**
	 * Get the value of status.
	 *
	 * @since 2.0.0
	 * @return string
	 */
	public function get_status() {

		return $this->status;
	}

	/**
	 * Set the value of status.
	 *
	 * @since 2.0.0
	 * @param string $status The membership status. Can be 'pending', 'active', 'on-hold', 'expired', 'cancelled' or other values added by third-party add-ons.
	 * @options \WP_Ultimo\Database\Memberships\Membership_Status
	 * @return void
	 */
	public function set_status($status): void {

		$this->status = $status;
	}

	/**
	 * Returns the Label for a given severity level.
	 *
	 * @since 2.0.0
	 * @return string
	 */
	public function get_status_label() {

		$status = new Membership_Status($this->get_status());

		return $status->get_label();
	}

	/**
	 * Gets the classes for a given class.
	 *
	 * @since 2.0.0
	 * @return string
	 */
	public function get_status_class() {

		$status = new Membership_Status($this->get_status());

		return $status->get_classes();
	}

	/**
	 * Get the value of gateway_customer_id.
	 *
	 * @since 2.0.0
	 * @return string
	 */
	public function get_gateway_customer_id() {

		return $this->gateway_customer_id;
	}

	/**
	 * Set the value of gateway_customer_id.
	 *
	 * @since 2.0.0
	 * @param string $gateway_customer_id The ID of the customer on the payment gateway database.
	 * @return void
	 */
	public function set_gateway_customer_id($gateway_customer_id): void {

		$this->gateway_customer_id = $gateway_customer_id;
	}

	/**
	 * Get the value of gateway_subscription_id.
	 *
	 * @since 2.0.0
	 * @return string
	 */
	public function get_gateway_subscription_id() {

		return $this->gateway_subscription_id;
	}

	/**
	 * Set the value of gateway_subscription_id.
	 *
	 * @since 2.0.0
	 * @param string $gateway_subscription_id The ID of the subscription on the payment gateway database.
	 * @return void
	 */
	public function set_gateway_subscription_id($gateway_subscription_id): void {

		$this->gateway_subscription_id = $gateway_subscription_id;
	}

	/**
	 * Get the value of gateway.
	 *
	 * @since 2.0.0
	 * @return string
	 */
	public function get_gateway() {

		return $this->gateway;
	}

	/**
	 * Set the value of gateway.
	 *
	 * @since 2.0.0
	 * @param string $gateway ID of the gateway being used on this subscription.
	 * @return void
	 */
	public function set_gateway($gateway): void {

		$this->gateway = $gateway;
	}

	/**
	 * Get the value of signup_method.
	 *
	 * @since 2.0.0
	 * @return string
	 */
	public function get_signup_method() {

		return $this->signup_method;
	}

	/**
	 * Set the value of signup_method.
	 *
	 * @since 2.0.0
	 * @param string $signup_method Signup method used to create this membership.
	 * @return void
	 */
	public function set_signup_method($signup_method): void {

		$this->signup_method = $signup_method;
	}

	/**
	 * Get the value of upgraded_from.
	 *
	 * @since 2.0.0
	 * @return string
	 */
	public function get_upgraded_from() {

		return $this->upgraded_from;
	}

	/**
	 * Set the value of upgraded_from.
	 *
	 * @since 2.0.0
	 * @param int $upgraded_from Plan that this membership upgraded from.
	 * @return void
	 */
	public function set_upgraded_from($upgraded_from): void {

		$this->upgraded_from = $upgraded_from;
	}

	/**
	 * Get the value of date_modified.
	 *
	 * @since 2.0.0
	 * @return string
	 */
	public function get_date_modified() {

		return $this->date_modified;
	}

	/**
	 * Set the value of date_modified.
	 *
	 * @since 2.0.0
	 * @param string $date_modified Date this membership was last modified.
	 * @return void
	 */
	public function set_date_modified($date_modified): void {

		$this->date_modified = $date_modified;
	}

	/**
	 * Get the value of disabled.
	 *
	 * @since 2.0.0
	 * @return bool
	 */
	public function is_disabled() {

		return (bool) $this->disabled;
	}

	/**
	 * Set the value of disabled.
	 *
	 * @since 2.0.0
	 * @param bool $disabled If this membership is a disabled one.
	 * @return void
	 */
	public function set_disabled($disabled): void {

		$this->disabled = (bool) $disabled;
	}

	/**
	 * Returns a list of payments associated with this membership.
	 *
	 * @since 2.0.0
	 * @param array $query Query arguments.
	 * @return array
	 */
	public function get_payments($query = []) {

		$query = array_merge(
			$query,
			[
				'membership_id' => $this->get_id(),
			]
		);

		return wu_get_payments($query);
	}

	/**
	 * Returns the last pending payment for a membership.
	 *
	 * @since 2.0.0
	 * @return \WP_Ultimo\Models\Payment|false
	 */
	public function get_last_pending_payment() {

		$payments = wu_get_payments(
			[
				'membership_id'      => $this->get_id(),
				'status'             => 'pending',
				'number'             => 1,
				'orderby'            => 'id',
				'order'              => 'DESC',
				'gateway_payment_id' => '',
			]
		);

		return ! empty($payments) ? array_pop($payments) : false;
	}

	/**
	 * Returns the published sites attached to this membership.
	 *
	 * @since 2.0.18
	 * @return array
	 */
	public function get_published_sites() {

		$sites = Site::query(
			[
				'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					'customer_id' => [
						'key'   => 'wu_membership_id',
						'value' => $this->get_id(),
					],
				],
			]
		);

		return $sites;
	}

	/**
	 * Returns the sites attached to this membership.
	 *
	 * @since 2.0.0
	 * @param bool $include_pending If we should include the pending site if exist.
	 * @return array
	 */
	public function get_sites($include_pending = true) {

		$sites = Site::query(
			[
				'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					'customer_id' => [
						'key'   => 'wu_membership_id',
						'value' => $this->get_id(),
					],
				],
			]
		);

		$pending_site = $include_pending ? $this->get_pending_site() : false;

		if ($pending_site) {
			/*
			 * Skip the pending site if a real site already exists for this
			 * membership. This avoids a race condition where the async
			 * publish job has created the real blog but hasn't yet deleted
			 * the pending_site metadata, causing duplicates on the Thank
			 * You page.
			 */
			if (empty($sites)) {
				$pending_site->set_type('pending');

				$sites[] = $pending_site;
			}
		}

		return $sites;
	}

	/**
	 * Adds a pending site to the membership meta data.
	 *
	 * @since 2.0.0
	 *
	 * @param array $site_info Site info.
	 * @return Site
	 */
	public function create_pending_site($site_info): Site {

		global $current_site;

		$site_info = wp_parse_args(
			$site_info,
			[
				'title'         => '',
				'domain'        => $current_site->domain,
				'path'          => '',
				'transient'     => [],
				'is_publishing' => false,
			]
		);

		$site = new Site($site_info);

		$this->update_meta('pending_site', $site);
		return $site;
	}

	/**
	 * Updates a pending site to the membership meta-data.
	 *
	 * @param Site $site Site info.
	 * @return bool
	 */
	public function update_pending_site($site) {

		return $this->update_meta(self::META_PENDING_SITE, $site);
	}

	/**
	 * Returns the pending site, if any.
	 *
	 * @return Site|false
	 * @since 2.0.0
	 */
	public function get_pending_site() {

		return $this->get_meta(self::META_PENDING_SITE);
	}

	/**
	 * Published a pending site, but via job queue.
	 *
	 * @since 2.0.0
	 * @return void
	 */
	public function publish_pending_site_async(): void {

		$this->start_pending_site_progress();

		/*
		 * If the force sync setting is on, fallback to the sync version.
		 */
		if ((bool) wu_get_setting('force_publish_sites_sync', false)) {
			$this->publish_pending_site();

			return;
		}

		/**
		 * Filter whether pending-site publish should try the admin-ajax loopback fast-path.
		 *
		 * Integrations that require a specific execution context for site creation can return
		 * false to rely solely on the Action Scheduler fallback enqueued below.
		 *
		 * @since 2.5.x
		 *
		 * @param bool       $use_loopback Whether to trigger the loopback request.
		 * @param Membership $membership   The membership publishing its pending site.
		 */
		$use_loopback       = (bool) apply_filters('wu_publish_pending_site_use_loopback', true, $this);
		$can_finish_request = function_exists('litespeed_finish_request')
			|| function_exists('fastcgi_finish_request');
		$server_software    = isset($_SERVER['SERVER_SOFTWARE']) ? sanitize_text_field(wp_unslash($_SERVER['SERVER_SOFTWARE'])) : '';
		$is_frankenphp      = 'frankenphp' === PHP_SAPI || false !== stripos($server_software, 'frankenphp');

		if ($is_frankenphp) {
			$can_finish_request = false;
		}

		$can_finish_request = (bool) apply_filters('wu_publish_pending_site_can_finish_request', $can_finish_request, $this);
		$loopback_started   = false;
		$args               = ['membership_id' => $this->get_id()];

		if ($use_loopback && ! $can_finish_request) {
			/*
			 * Runtimes such as FrankenPHP do not expose a finish_request()
			 * primitive. A 0.01s non-blocking admin-ajax loopback can outlive
			 * or abort independently from the checkout request, leaving customers
			 * waiting for the 5-minute watchdog. In that environment, rely on the
			 * immediate Action Scheduler path and dispatch the queue now.
			 */
			wu_enqueue_async_action('wu_async_publish_pending_site', $args, 'membership');
			$this->dispatch_pending_site_async_queue();

			return;
		}

		if ($use_loopback) {
			$this->schedule_pending_site_async_watchdog($args);

			// We first try to generate the site through request to start earlier as possible.
			// Generate a short-lived HMAC token for the loopback request.
			$expires   = time() + 60;
			$token     = hash_hmac('sha256', $this->get_id() . '|' . $expires, wp_salt('auth'));
			$rest_path = add_query_arg(
				[
					'action'        => 'wu_publish_pending_site',
					'membership_id' => $this->get_id(),
					'wu_token'      => $token,
					'wu_expires'    => $expires,
				],
				admin_url('admin-ajax.php')
			);
			$headers   = array(
				'Cache-Control' => 'no-cache',
			);

			$request_args = [
				'blocking'  => $can_finish_request,
				'timeout'   => $can_finish_request ? 10 : 0.01,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify' => apply_filters('https_local_ssl_verify', false),
				'headers'   => $headers,
			];

			$result = wp_remote_request(
				$rest_path,
				$request_args
			);

			if (is_wp_error($result)) {
				// translators: %s full error message.
				wu_log_add("membership-{$this->get_id()}", sprintf(__('Failed to trigger async site creation. The site will not be created until the next cron run which is much slower: %s', 'ultimate-multisite'), $result->get_error_message()));
			} else {
				$code = (int) wp_remote_retrieve_response_code($result);
				if ($code < 200 || $code >= 300) {
					wu_log_add(
						"membership-{$this->get_id()}",
						// translators: %d HTTP status code.
						sprintf(__('Loopback fast-path returned HTTP %d — falling back to Action Scheduler.', 'ultimate-multisite'), $code)
					);
				} else {
					$loopback_started = true;
				}
			}
		}

		if ($loopback_started && $can_finish_request) {
			return;
		}

		wu_enqueue_async_action('wu_async_publish_pending_site', $args, 'membership');

		if ( ! $loopback_started) {
			$this->dispatch_pending_site_async_queue();
		}
	}

	/**
	 * Schedules a delayed Action Scheduler watchdog for a loopback publish attempt.
	 *
	 * A blocking 2xx loopback only proves the HMAC-gated AJAX handler started and
	 * flushed its response; the long-running site publish can still be killed after
	 * that response. Keep a delayed fallback so the site is still published without
	 * creating the immediate duplicate AS race fixed by GH#1305.
	 *
	 * @since 2.5.x
	 *
	 * @param array $args Action Scheduler arguments.
	 * @return void
	 */
	protected function schedule_pending_site_async_watchdog($args) {

		if (false !== wu_next_scheduled_action('wu_async_publish_pending_site', $args, 'membership')) {
			return;
		}

		/**
		 * Filters the delayed fallback window for pending-site loopback publishing.
		 *
		 * @since 2.5.x
		 *
		 * @param int        $delay      Delay in seconds before the watchdog fallback runs.
		 * @param Membership $membership The membership publishing its pending site.
		 */
		$delay = (int) apply_filters('wu_publish_pending_site_watchdog_delay', self::PENDING_SITE_PUBLISH_WATCHDOG_DELAY, $this);

		wu_schedule_single_action(time() + max(1, $delay), 'wu_async_publish_pending_site', $args, 'membership');
	}

	/**
	 * Dispatches the Action Scheduler async runner immediately.
	 *
	 * @since 2.5.x
	 * @return void
	 */
	protected function dispatch_pending_site_async_queue() {

		if ( ! class_exists('\ActionScheduler') || ! class_exists('\ActionScheduler_AsyncRequest_QueueRunner')) {
			return;
		}

		$runner = new \ActionScheduler_AsyncRequest_QueueRunner(\ActionScheduler::store());
		$runner->maybe_dispatch();
	}

	/**
	 * Publishes a pending site.
	 *
	 * @since 2.0.0
	 * @return true|\WP_Error
	 */
	public function publish_pending_site() {

		$lock_name = $this->acquire_pending_site_publish_lock();

		if (is_wp_error($lock_name)) {
			wu_log_add("membership-{$this->get_id()}", $lock_name->get_error_message());

			return $lock_name;
		}

		if (false === $lock_name) {
			$this->schedule_pending_site_async_watchdog(['membership_id' => $this->get_id()]);

			return true;
		}

		try {
			/*
			 * A previous worker can delete pending_site while another process still
			 * holds its serialized value in persistent object cache. Re-read the
			 * authoritative row after acquiring the lock so a late watchdog cannot
			 * publish that stale object as a second site.
			 */
			wp_cache_delete($this->get_id(), 'wu_membership_meta');

			return $this->publish_pending_site_locked();
		} finally {
			$this->release_pending_site_publish_lock($lock_name);
		}
	}

	/**
	 * Publish a pending site while holding the membership publication lock.
	 *
	 * @since 2.16.2
	 * @return true|\WP_Error
	 */
	private function publish_pending_site_locked() {

		$profile_total = microtime(true);

		/*
		 * Trigger event before the publication of a site.
		 */
		do_action('wu_before_pending_site_published', $this);

		$pending_site = $this->get_pending_site();

		if ( ! $pending_site) {
			return true;
		}

		$is_publishing = $pending_site->is_publishing();

		if ($is_publishing) {
			/*
			 * If is_publishing has been true for longer than the stale
			 * timeout (default 5 minutes), the PHP process that set the
			 * flag is presumed dead (OOM, max_execution_time, fatal,
			 * server restart). The poller resets the flag in that case,
			 * but if a competing call (e.g. a duplicate checkout order)
			 * lands here while the flag is still set we would otherwise
			 * silently bail and the "Creating your site" overlay would
			 * hang until the next Action Scheduler retry — which often
			 * never fires because the duplicate caller never reschedules.
			 *
			 * Detect the stale flag here and fall through to the publish
			 * path so the second caller can finish the job the first
			 * caller never completed. Site::is_publishing_stale() was
			 * added in 2.5.3; method_exists() keeps this safe for any
			 * pre-2.5.3 serialized Site objects deserialized from meta.
			 *
			 * @since 2.5.4
			 */
			$is_stale = method_exists($pending_site, 'is_publishing_stale')
				? $pending_site->is_publishing_stale()
				: false;

			if ( ! $is_stale) {
				return true;
			}

			wu_log_add(
				"membership-{$this->get_id()}",
				sprintf(
					// translators: %d: membership ID.
					__('Detected stale is_publishing flag on pending site for membership %d during publish_pending_site(); the previous publish attempt appears to have been killed before completing. Proceeding with retry.', 'ultimate-multisite'),
					$this->get_id()
				)
			);
		}

		$pending_site->set_publishing(true);

		$this->update_pending_site($pending_site);

		$pending_site->set_type('customer_owned');

		/*
		 * Ensure the template ID is set when the product uses
		 * "Assign Site Template" mode. During checkout the
		 * wu_checkout_template_id filter sets this on the pending
		 * site data, but if the checkout form has no template
		 * selection field the value may still be empty. Re-apply
		 * the filter here as a safety net so the assigned template
		 * is always honoured.
		 *
		 * @since 2.5.0
		 */
		$template_id = apply_filters('wu_checkout_template_id', (int) $pending_site->get_template_id(), $this, null);

		if ($template_id && $template_id !== (int) $pending_site->get_template_id()) {
			$pending_site->set_template_id($template_id);
		}

		$this->start_pending_site_progress($pending_site);
		wu_provisioning_progress_step($this, 'creating');

		try {
			$profile_stage = microtime(true);
			$saved         = wu_with_provisioning_progress($this, fn() => $pending_site->save());

			if ( ! is_wp_error($saved) && is_numeric($saved) && class_exists('\Ultimate_Multisite_Multi_Tenancy\Providers\Local_Provider')) {
				\Ultimate_Multisite_Multi_Tenancy\Providers\Local_Provider::profile_stage(
					(int) $saved,
					'um_membership.publish_pending_site_save',
					microtime(true) - $profile_stage,
					array(
						'ok'            => true,
						'membership_id' => (int) $this->get_id(),
					)
				);
			}
		} catch (\Throwable $e) {
			/*
			 * Reset is_publishing when Site::save() or a downstream hook throws,
			 * so the cron/manual retry path is not stuck in "Creating" state.
			 *
			 * @since 2.4.13
			 */
			$pending_site->set_publishing(false);

			$this->update_pending_site($pending_site);

			wu_provisioning_progress_step($this, 'creating', ['retrying' => true]);

			return new \WP_Error('pending_site_publish_failed', $e->getMessage());
		}

		if (is_wp_error($saved)) {
			if (in_array($saved->get_error_code(), ['site_taken', 'blog_taken'], true)) {
				/*
				 * If the site is already taken, we just delete the pending site.
				 * This is a workaround for cases where the publish is called twice
				 * even with is_publishing value as true.
				 */
				$this->delete_pending_site();

				wu_provisioning_progress_complete($this);

				return true;
			}

			/*
			 * Reset is_publishing on failure so the retry mechanism
			 * (cron / manual) can try again instead of staying stuck
			 * in a "Creating" state forever.
			 *
			 * @since 2.4.13-beta.12
			 */
			$pending_site->set_publishing(false);

			$this->update_pending_site($pending_site);

			wu_provisioning_progress_step($this, 'creating', ['retrying' => true]);

			return $saved;
		}

		$profile_stage = microtime(true);
		$this->delete_pending_site();
		wu_unschedule_action('wu_async_publish_pending_site', ['membership_id' => $this->get_id()], 'membership');

		if (is_numeric($saved) && class_exists('\Ultimate_Multisite_Multi_Tenancy\Providers\Local_Provider')) {
			\Ultimate_Multisite_Multi_Tenancy\Providers\Local_Provider::profile_stage(
				(int) $saved,
				'um_membership.delete_pending_site',
				microtime(true) - $profile_stage,
				array('membership_id' => (int) $this->get_id())
			);
		}

		/*
		 * Trigger event that marks the publication of a site.
		 */
		$profile_stage = microtime(true);
		do_action('wu_pending_site_published', $pending_site, $this);
		if (is_numeric($saved) && class_exists('\Ultimate_Multisite_Multi_Tenancy\Providers\Local_Provider')) {
			\Ultimate_Multisite_Multi_Tenancy\Providers\Local_Provider::profile_stage(
				(int) $saved,
				'um_membership.pending_site_published_hooks',
				microtime(true) - $profile_stage,
				array('membership_id' => (int) $this->get_id())
			);

			\Ultimate_Multisite_Multi_Tenancy\Providers\Local_Provider::profile_stage(
				(int) $saved,
				'um_membership.publish_pending_site_total',
				microtime(true) - $profile_total,
				array('membership_id' => (int) $this->get_id())
			);
		}

		wu_provisioning_progress_complete($this);

		return true;
	}

	/**
	 * Starts the customer-facing "site" progress run for the pending site.
	 *
	 * Safe to call repeatedly: a run already in progress is kept.
	 *
	 * @since 2.18.0
	 *
	 * @param Site|false|null $pending_site Pending site, read from meta when omitted.
	 * @return void
	 */
	protected function start_pending_site_progress($pending_site = null) {

		$pending_site = $pending_site ?: $this->get_pending_site();

		if ( ! $pending_site instanceof Site) {
			return;
		}

		$template_id = (int) $pending_site->get_template_id();

		wu_provisioning_progress_start(
			$this,
			'site',
			['template' => $template_id ? (string) $template_id : 'blank']
		);
	}

	/**
	 * Acquire the connection-scoped publication lock for this membership.
	 *
	 * MySQL releases named locks when the connection closes, so an interrupted
	 * clone cannot leave a permanent lock behind. The non-blocking acquisition
	 * lets a competing loopback or Action Scheduler worker defer to the winner's
	 * watchdog without holding another database connection open.
	 *
	 * @since 2.16.2
	 * @return string|false|\WP_Error Lock name when acquired, false when busy, or an error when locking fails.
	 */
	private function acquire_pending_site_publish_lock() {

		global $wpdb;

		$installation_id = substr(md5(DB_NAME . '|' . $wpdb->base_prefix), 0, 12);
		$lock_name       = sprintf(
			'%s_%s_%d_%d',
			self::PENDING_SITE_PUBLISH_LOCK_PREFIX,
			$installation_id,
			get_current_network_id(),
			$this->get_id()
		);
		$lock_result     = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock_name)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Named locks are connection-scoped.

		if (null === $lock_result) {
			return new \WP_Error(
				'pending_site_publish_lock_failed',
				__('Unable to acquire the pending-site publication lock.', 'ultimate-multisite')
			);
		}

		if (1 !== (int) $lock_result) {
			return false;
		}

		return $lock_name;
	}

	/**
	 * Release the connection-scoped publication lock.
	 *
	 * @since 2.16.2
	 * @param string $lock_name Lock name to release.
	 * @return void
	 */
	private function release_pending_site_publish_lock($lock_name) {

		global $wpdb;

		$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Named locks are connection-scoped.
	}

	/**
	 * Removes a pending site of a membership.
	 *
	 * Explicitly clears the membership meta cache after the delete attempt so
	 * cross-process pending-site pollers cannot keep reading a stale
	 * `pending_site` value from persistent object cache when the meta row was
	 * already removed by another worker.
	 *
	 * @since 2.0.0
	 * @return bool
	 */
	public function delete_pending_site() {

		$result = $this->delete_meta(self::META_PENDING_SITE);

		wp_cache_delete($this->get_id(), 'wu_membership_meta');

		return $result;
	}

	/**
	 * Get is this product recurring?
	 *
	 * @since 2.0.0
	 * @return boolean
	 */
	public function is_recurring() {

		return (bool) $this->recurring && (float) $this->get_amount() > 0;
	}

	/**
	 * Checks if this is a lifetime membership.
	 *
	 * @since 2.0.0
	 * @return boolean
	 */
	public function is_lifetime() {

		return ! $this->is_recurring() && (empty($this->get_date_expiration()) || $this->get_date_expiration() === '0000-00-00 00:00:00');
	}

	/**
	 * Checks if this plan is free or not.
	 *
	 * @since 2.0.0
	 * @return boolean
	 */
	public function is_free() {

		return $this->is_recurring() === false && empty($this->get_initial_amount());
	}

	/**
	 * Set is this product recurring?
	 *
	 * @since 2.0.0
	 * @param boolean $recurring If this membership is recurring (true), which means the customer paid a defined amount each period of time, or not recurring (false).
	 * @return void
	 */
	public function set_recurring($recurring): void {

		$this->recurring = (bool) $recurring;
	}

	/**
	 * Gets the total grossed by the membership so far.
	 *
	 * @since 2.0.0
	 * @return float
	 */
	public function get_total_grossed() {

		global $wpdb;

		static $sum;

		if (null === $sum) {
			$sum = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					"SELECT SUM(total) FROM {$wpdb->base_prefix}wu_payments WHERE parent_id = 0 AND membership_id = %d",
					$this->get_id()
				)
			);
		}

		return $sum;
	}

	/**
	 * Serialize model to array, ensuring meta-stored fields are loaded.
	 *
	 * @since 2.0.0
	 * @return array
	 */
	public function to_array() {

		if ($this->get_id()) {
			$this->get_cancellation_reason();
			$this->get_discount_code();
		}

		return parent::to_array();
	}

	/**
	 * By default, we just use the to_array method, but you can rewrite this.
	 *
	 * @since 2.0.0
	 * @return array
	 */
	public function to_search_results() {

		$search_result = $this->to_array();

		$search_result['customer'] = null;

		$search_result['display_name'] = '';

		if ($this->get_customer()) {
			$search_result['customer'] = $this->get_customer()->to_search_results();

			$search_result['display_name'] = $search_result['customer']['display_name'];
		}

		$search_result['formatted_price'] = $this->get_price_description();

		$search_result['reference_code'] = $this->get_hash();

		return $search_result;
	}

	/**
	 * Renews the membership by updating status and expiration date.
	 *
	 * Does NOT handle payment processing for the renewal. This should be called after receiving a renewal payment.
	 *
	 * @since  2.0.0
	 *
	 * @param bool   $auto_renew  Whether or not the membership is recurring.
	 * @param string $status     Membership status.
	 * @param string $expiration Membership expiration date in MySQL format.
	 * @return bool|\WP_Error Whether the renewal was successful, or WP_Error on failure.
	 */
	public function renew($auto_renew = false, $status = 'active', $expiration = '') {

		$id = $this->get_id();

		$plan_id = $this->get_plan_id();

		wu_log_add("membership-{$id}", sprintf('Starting membership renewal for membership #%d. Membership Level ID: %d; Current Expiration Date: %s', $id, $plan_id, $this->get_date_expiration()));

		if (empty($plan_id)) {
			return false;
		}

		// Bail if this has a payment plan and it's completed - prevents renewals from running after the fact.
		if ( ! $this->is_forever_recurring() && $this->at_maximum_renewals()) {
			return false;
		}

		$plan = wu_get_product($plan_id);

		if ( ! $expiration) {
			$expiration = $this->calculate_expiration(! $this->is_recurring());

			/**
			 * Filters the calculated expiration date to be set after the renewal.
			 *
			 * @param string     $expiration       Calculated expiration date.
			 * @param Product    $plan Membership level object.
			 * @param int        $membership_id    The ID of the membership.
			 * @param Membership $membership       Membership object.
			 *
			 * @since 2.0.0
			 */
			$expiration = apply_filters('wu_membership_renewal_expiration_date', $expiration, $plan, $this->get_id(), $this);
		} elseif ($this->is_recurring() && ! $this->is_free()) {
			/*
			 * Defensive guard against a non-advancing expiration on a recurring
			 * renewal.
			 *
			 * Callers (e.g. payment gateway integrations) may pass an explicit
			 * $expiration derived from a subscription's "next payment" date. If
			 * that source date has not been advanced yet at the time renew() is
			 * called, the passed expiration can be earlier than the membership's
			 * current expiration. Accepting it verbatim "renews" the
			 * membership to an already-due date, so it expires immediately even
			 * though a payment just succeeded.
			 *
			 * When the passed expiration moves the current expiration backward,
			 * fall back to the plan-derived expiration so a paid renewal always
			 * extends access. An equal gateway expiration is idempotent: it can
			 * represent the first invoice after checkout already set that date.
			 * Non-recurring/free memberships and explicit future dates are left
			 * untouched.
			 *
			 * @since 2.5.1
			 */
			$current_expiration = $this->get_date_expiration();

			if ( ! empty($current_expiration) && '0000-00-00 00:00:00' !== $current_expiration) {
				$passed_ts  = strtotime($expiration);
				$current_ts = strtotime($current_expiration);

				if ($passed_ts && $current_ts && $passed_ts < $current_ts) {
					$fallback = $this->calculate_expiration(! $this->is_recurring());

					if ($fallback && strtotime($fallback) > $current_ts) {
						wu_log_add(
							"membership-{$id}",
							sprintf(
								'Renewal received an earlier expiration (%s < current %s) for membership #%d; using plan-derived expiration %s instead.',
								$expiration,
								$current_expiration,
								$id,
								$fallback
							)
						);

						$expiration = $fallback;
					}
				}
			}
		}

		/**
		 * Triggers before the membership renewal.
		 *
		 * @param string     $expiration    New expiration date to be set.
		 * @param int        $membership_id The ID of the membership.
		 * @param Membership $membership    Membership object.
		 *
		 * @since 2.0
		 */
		do_action('wu_membership_pre_renew', $expiration, $this->get_id(), $this);

		/*
		 * Capture the current status BEFORE calling set_status() so the
		 * cancellation-clear guard below can compare against the previous
		 * state. After set_status() runs, get_status() returns the new value
		 * and the CANCELLED check would never be true.
		 *
		 * @since 2.5.0
		 */
		$previous_status = $this->get_status();

		$this->set_date_expiration($expiration);

		if ( ! empty($status)) {
			$this->set_status($status);
		}

		/*
		 * Clear the cancellation date only when reactivating a previously
		 * cancelled membership. Uses $previous_status (captured before the
		 * set_status() call above) to avoid clearing historical cancellation
		 * data on regular recurring renewals where the membership was never
		 * in a cancelled state.
		 *
		 * @since 2.5.0
		 */
		if (Membership_Status::ACTIVE === $status && Membership_Status::CANCELLED === $previous_status && ! empty($this->get_date_cancellation())) {
			$this->set_date_cancellation(null);
		}

		$this->set_auto_renew($auto_renew);

		$this->set_date_renewed(wu_get_current_time('mysql')); // Current time.

		if ($this->get_user_id()) {
			delete_user_meta($this->get_user_id(), 'wu_expired_email_sent');
		}

		$status = $this->save();

		if (is_wp_error($status)) {
			return $status;
		}

		/**
		 * Triggers after the membership renewal.
		 *
		 * @param string     $expiration    New expiration date to be set.
		 * @param int        $membership_id The ID of the membership.
		 * @param Membership $membership          Membership object.
		 *
		 * @since 2.0
		 */
		do_action('wu_membership_post_renew', $expiration, $this->get_id(), $this);

		wu_log_add("membership-{$id}", sprintf('Completed membership renewal for membership #%d. Membership Level ID: %d; New Expiration Date: %s; New Status: %s', $id, $plan_id, $expiration, $this->get_status()));

		return true;
	}

	/**
	 * Reactivate a cancelled or expired membership.
	 *
	 * Clears the cancellation date BEFORE calling renew() so the membership
	 * is saved in a single pass, avoiding race conditions where listeners
	 * on the first save see stale "cancelled" state.
	 *
	 * @since 2.5.0
	 *
	 * @param bool   $auto_renew Whether to auto-renew.
	 * @param string $expiration Optional expiration date in MySQL format.
	 * @return bool|\WP_Error True on success, WP_Error if renew()/save() fails.
	 */
	public function reactivate($auto_renew = false, $expiration = '') {

		$id = $this->get_id();

		wu_log_add("membership-{$id}", sprintf('Starting membership reactivation for membership #%d. Current status: %s', $id, $this->get_status()));

		/*
		 * Clear the cancellation date BEFORE renew() saves.
		 * This ensures a single save path (M3 fix) and prevents
		 * listeners from seeing stale "cancelled" state.
		 */
		$old_cancel_date = $this->get_date_cancellation();

		if (! empty($old_cancel_date)) {
			$this->set_date_cancellation(null);
		}

		/**
		 * Fires before a membership is reactivated.
		 *
		 * @since 2.5.0
		 *
		 * @param int        $membership_id The membership ID.
		 * @param Membership $membership    The membership object.
		 */
		do_action('wu_membership_pre_reactivate', $this->get_id(), $this);

		$result = $this->renew($auto_renew, 'active', $expiration);

		if (true === $result) {
			wu_log_add("membership-{$id}", sprintf('Membership #%d reactivated successfully. Old cancel date: %s', $id, $old_cancel_date ?: 'none'));

			/**
			 * Fires after a membership is successfully reactivated.
			 *
			 * @since 2.5.0
			 *
			 * @param int        $membership_id The membership ID.
			 * @param Membership $membership    The membership object.
			 */
			do_action('wu_membership_post_reactivate', $this->get_id(), $this);
		}

		return $result;
	}

	/**
	 * Changes the membership status to "cancelled".
	 *
	 * Does NOT handle actual cancellation of subscription payments, that is done in rcp_process_member_cancellation().
	 * This should be called after a member is successfully cancelled.
	 *
	 * @since  2.0.0
	 * @param string $reason Reason for cancellation.
	 * @return void
	 */
	public function cancel($reason = ''): void {

		if ($this->get_status() === Membership_Status::CANCELLED) {
			return; // Already cancelled

		}

		/**
		 * Triggers before the membership is cancelled.
		 *
		 * @param int            $membership_id The ID of the membership.
		 * @param \WP_Ultimo\Models\Membership $membership Membership object.
		 *
		 * @since 2.0
		 */
		do_action('wu_membership_pre_cancel', $this->get_id(), $this);

		// Change status.
		$this->set_status(Membership_Status::CANCELLED);

		$this->set_date_cancellation(wu_get_current_time('mysql'));

		if ( ! empty($reason)) {
			$this->set_cancellation_reason($reason);
		}

		$this->save();

		/**
		 * Triggers after the membership is cancelled.
		 *
		 * This triggers the cancellation email.
		 *
		 * @param int            $membership_id The ID of the membership.
		 * @param \WP_Ultimo\Models\Membership $membership Membership object.
		 *
		 * @since 2.0
		 */
		do_action('wu_membership_post_cancel', $this->get_id(), $this);
	}

	/**
	 * Returns the number of days still left in the cycle.
	 *
	 * @since 2.0.0
	 * @return int
	 */
	public function get_remaining_days_in_cycle() {
		/*
		 * If this is a lifetime membership, we have unlimited days. Large number.
		 */
		if ( ! $this->is_recurring()) {
			return 10000;
		}

		/*
		 * We need to have a valid expiration date.
		 */
		if (empty($this->get_date_expiration()) || ! wu_validate_date($this->get_date_expiration())) {
			return 0;
		}

		/*
		 * Otherwise, we need to check based on the
		 * expiration date.
		 */
		$expiration_date = wu_date($this->get_date_expiration());
		$today           = wu_date();

		/*
		 * If today is larger than the expiration date,
		 * it means that the customer used all the membership time.
		 * There's nothing to pro-rate in that case.
		 */
		if ($today > $expiration_date) {
			return 0;
		}

		return floor($today->diff($expiration_date)->days);
	}

	/**
	 * List of limitations that need to be merged.
	 *
	 * Every model that is limitable (imports this trait)
	 * needs to declare explicitly the limitations that need to be
	 * merged. This allows us to chain the merges, and gives us
	 * a final list of limitations at the end of the process.
	 *
	 * In the case of membership, we need to mash up
	 * all the limitations associated with the membership
	 * plan and additional packages.
	 *
	 * @see \WP_Ultimo\Models\Traits\Trait_Limitable
	 * @since 2.0.0
	 * @return array
	 */
	public function limitations_to_merge() {

		$limitations_to_merge = [];

		$product_ids = array_merge([$this->get_plan_id()], $this->get_addon_ids());

		foreach ($product_ids as $product_id) {
			$amount = 1;

			if (is_array($this->addon_products) && isset($this->addon_products[ $product_id ])) {
				$amount = $this->addon_products[ $product_id ];
			}

			$limitation = \WP_Ultimo\Objects\Limitations::early_get_limitations('product', $product_id);

			for ($i = 0; $i < $amount; $i++) {
				$limitations_to_merge[] = $limitation;
			}
		}

		return $limitations_to_merge;
	}

	/**
	 * Returns the limitations submitted values are compared against on save.
	 *
	 * When the plan is changed in the same request, the submitted form usually
	 * reflects the previous plan's limits. Scheduled-swap previews are rendered
	 * after the swap, however, so those values use the new plan as their baseline.
	 *
	 * @since 2.21.0
	 * @return \WP_Ultimo\Objects\Limitations
	 */
	protected function get_limitations_diff_baseline() {

		$original = $this->get_id() ? $this->_get_original() : [];

		if (wu_request('preview-swap') || empty($original) || ! isset($original['plan_id'])) {
			return $this->normalize_limitations_baseline($this->get_limitations(true, true));
		}

		$original_addons = array_key_exists('addon_products', $original) ? maybe_unserialize($original['addon_products']) : $this->addon_products;

		$addons_changed = (array) $original_addons != (array) $this->addon_products; // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual

		if (absint($original['plan_id']) === absint($this->get_plan_id()) && ! $addons_changed) {
			return $this->normalize_limitations_baseline($this->get_limitations(true, true));
		}

		$previous = clone $this;

		$previous->plan_id        = absint($original['plan_id']);
		$previous->addon_products = $original_addons; // Restore removed add-ons in the baseline.
		$previous->limitations    = [];

		return $this->normalize_limitations_baseline($previous->get_limitations(true, true));
	}

	/**
	 * Checks if the membership has product changes.
	 *
	 * @since 2.0.10
	 * @return boolean
	 */
	protected function has_product_changes() {

		if (null === $this->compiled_product_list) {
			if ( ! did_action('plugins_loaded')) {
				return false;
			}

			$original = $this->_get_original();

			$this->compiled_product_list = [];

			if ($original) {
				// Resolve the original products, not the already-mutated membership.
				// Cloning avoids construction and preserves overridden product getters.
				$original_membership = clone $this;

				foreach (['plan_id', 'addon_products', 'duration', 'duration_unit'] as $key) {
					$original_membership->$key = $original[ $key ];
				}

				$this->compiled_product_list = $original_membership->get_all_products();
			}
		}

		if (empty($this->compiled_product_list)) {
			return false;
		}

		$old_products = $this->compiled_product_list;
		$new_products = $this->get_all_products();

		if (count($old_products) !== count($new_products)) {
			return true;
		}

		$compiled_old = array_map(fn($product) => $product['product']->get_id() . '|' . $product['quantity'], $old_products);

		$compiled_new = array_map(fn($product) => $product['product']->get_id() . '|' . $product['quantity'], $new_products);

		return array_diff($compiled_old, $compiled_new) || array_diff($compiled_new, $compiled_old);
	}

	/**
	 * Checks if the membership has gateway changes.
	 *
	 * @since 2.0.15
	 * @return boolean
	 */
	protected function has_gateway_changes() {

		$has_change = false;

		// Only compare gateway and gateway_subscription_id — these identify
		// whether an old external subscription needs to be cancelled.
		// gateway_customer_id is excluded because it may be populated for the
		// first time on return from PayPal (empty → payer_id) and should NOT
		// trigger cancellation of the subscription we just confirmed.
		$keys_to_compare = ['gateway', 'gateway_subscription_id'];

		foreach ($keys_to_compare as $key) {
			$current_value  = 'gateway' === $key ? $this->get_gateway() : $this->get_gateway_subscription_id();
			$snapshot_value = $this->gateway_info[ $key ] ?? null;

			if ($current_value !== $snapshot_value) {
				$has_change = true;

				break;
			}
		}

		return $has_change;
	}

	/**
	 * Get the number of remaining sites available to this membership.
	 *
	 * This means sites that can be still added.
	 *
	 * @since 2.0.11
	 * @return int
	 */
	public function get_remaining_sites() {

		$limit = $this->get_limitations()->sites->get_limit();

		if ( ! $this->get_limitations()->sites->is_enabled()) {
			return PHP_INT_MAX;
		}

		$limit = '' === $limit ? 1 : $limit;

		return $limit - count($this->get_sites());
	}

	/**
	 * Checks if the current membership has remaining sites available.
	 *
	 * @since 2.0.11
	 * @return boolean
	 */
	public function has_remaining_sites() {

		return $this->get_remaining_sites() >= 1;
	}

	/**
	 * Checks if the current membership is current trialing.
	 *
	 * @since 2.0.18
	 * @return boolean
	 */
	public function is_trialing() {

		return $this->get_date_trial_end() > gmdate('Y-m-d 23:59:59');
	}

	/**
	 * Save (create or update) the model on the database.
	 *
	 * @since 2.0.0
	 */
	public function save() {

		// Set trial status if needed
		if ($this->get_status() === Membership_Status::PENDING && $this->is_trialing() && ! $this->get_last_pending_payment()) {
			if ($this->get_customer()->get_email_verification() !== 'pending') {
				$this->set_status(Membership_Status::TRIALING);
			}
		}

		$has_product_changes = $this->has_product_changes();

		// If membership is cancelled, we need to cancel the subscription on the gateway.
		if ($this->get_status() === Membership_Status::CANCELLED) {
			/**
			 * Here we just need to change the used gateway,
			 * this will trigger the cancellation process if needed.
			 */
			$this->set_gateway('');
			$this->set_gateway_customer_id('');
			$this->set_gateway_subscription_id('');
			$this->set_auto_renew(false);
		}

		if ($this->has_gateway_changes() && $this->gateway_info['gateway']) {
			/**
			 * Lets deal with gateway change processing
			 * the cancelation of the original one
			 */

			$gateway = wu_get_gateway($this->gateway_info['gateway']);

			if ($gateway) {
				$membership_old = clone $this;
				$membership_old->set_gateway($this->gateway_info['gateway']);
				$membership_old->set_gateway_customer_id($this->gateway_info['gateway_customer_id']);
				$membership_old->set_gateway_subscription_id($this->gateway_info['gateway_subscription_id']);

				$gateway->process_cancellation($membership_old, $this->get_customer());
			}
		}

		// Run it for existing memberships without gateway changes only.
		if ($this->get_id() && ! $this->has_gateway_changes()) {
			$original = $this->_get_original();

			$has_amount_change = (float) $this->get_amount() !== (float) wu_get_isset($original, 'amount');

			$has_duration_change = $this->get_duration() !== absint(wu_get_isset($original, 'duration')) || $this->get_duration_unit() !== wu_get_isset($original, 'duration_unit');

			if ($this->has_product_changes() || $has_amount_change || $has_duration_change) {
				/**
				 * If the membership has product changes, amount changes or duration changes
				 * we need to reflect those changes on the gateway.
				 */
				$gateway = wu_get_gateway($this->get_gateway());

				if ($gateway) {
					$gateway_update = $gateway->process_membership_update($this, $this->get_customer());

					if (is_wp_error($gateway_update)) {
						return $gateway_update;
					}
				}
			}
		}

		$this->maybe_downgrade_auto_renew_without_credential();

		$saved = parent::save();

		if ($this->get_id()) {
			\WP_Ultimo\Objects\Limitations::flush_limitations_cache('membership', $this->get_id());

			$this->limitations = [];
		}

		/*
		 * Queue this only once the new products are stored. A queue worker can
		 * run the action immediately, and would read the previous products.
		 */
		if ($has_product_changes && ! is_wp_error($saved)) {
			wu_enqueue_async_action(
				'wu_async_after_membership_update_products',
				[
					'membership_id' => $this->get_id(),
				],
				'membership'
			);
		}

		return $saved;
	}

	/**
	 * Delete the model from the database.
	 *
	 * Here we also need to cancel the subscription on the gateway.
	 *
	 * @since 2.1.2
	 * @return \WP_Error|bool
	 */
	public function delete() {

		$gateway = wu_get_gateway($this->get_gateway());

		if ($gateway) {
			$gateway->process_cancellation($this, $this->get_customer());
		}

		return parent::delete();
	}

	/**
	 * Get the network ID for multinetwork support.
	 *
	 * @since 2.3.0
	 * @return int|null
	 */
	public function get_network_id() {

		return $this->network_id ? absint($this->network_id) : null;
	}

	/**
	 * Set the network ID for multinetwork support.
	 *
	 * @since 2.3.0
	 * @param int|null $network_id Network ID.
	 * @return void
	 */
	public function set_network_id($network_id): void {

		$this->network_id = $network_id ? absint($network_id) : null;
	}
}
