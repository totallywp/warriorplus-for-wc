<?php
/**
 * Subscriptions and disputes for WarriorPlus for WC
 *
 * WarriorPlus collects the payments of a subscription. This class keeps an order
 * for every payment, and the subscription in WooCommerce Subscriptions in step
 * with what WarriorPlus reports. WooCommerce never asks for a payment itself.
 *
 * @package WarriorPlus_For_WC
 * @since   1.4.0
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
	exit;
}

class WarriorPlus_For_WC_Subscriptions {
	
	/**
	 * Marks the subscriptions this plugin made
	 */
	const META_KEY = '_warriorplus_subscription';
	
	/**
	 * Order instance
	 *
	 * @var WarriorPlus_For_WC_Order
	 */
	private $order;
	
	/**
	 * Why the last process_*() call failed, or a remark about its success
	 *
	 * @var string
	 */
	private $last_message = '';
	
	/**
	 * Constructor
	 *
	 * @param WarriorPlus_For_WC_Order $order Order instance
	 */
	public function __construct($order) {
		$this->order = $order;
		
		add_action('warriorplus_for_wc_order_ready', array($this, 'connect_order'), 10, 3);
		add_filter('woocommerce_subscription_calculated_next_payment_date', array($this, 'never_plan_a_payment'), 10, 2);
	}
	
	/**
	 * Why the last process_*() call failed, or a remark about its success
	 *
	 * @return string
	 */
	public function get_last_message() {
		return $this->last_message;
	}
	
	/**
	 * Process a payment of a subscription, the first or a later one
	 *
	 * WarriorPlus does not document whether the first payment is reported as a sale,
	 * as subscr_created, as subscr_completed, or as more than one of these. Any of
	 * them makes the order, and the others find that it already exists.
	 *
	 * @param int $wc_product_id WooCommerce product ID
	 * @param array $post_data IPN POST data
	 * @param int|null $variation_id Variation ID (optional)
	 * @return WC_Order|false Order object or false on failure
	 */
	public function process_payment($wc_product_id, $post_data, $variation_id = null) {
		$this->last_message = '';
		
		$action = WarriorPlus_For_WC_Order::get_field($post_data, 'WP_ACTION');
		$number = (int) WarriorPlus_For_WC_Order::get_field($post_data, 'WP_SUBSCR_PAYMENT_NUM');
		$transaction_id = WarriorPlus_For_WC_Order::get_field($post_data, 'WP_TXNID');
		$payment_id = WarriorPlus_For_WC_Order::get_payment_id($post_data);
		$first_order = $this->order->find_first_order($transaction_id, $post_data);
		
		$is_first = $number === 1 || ($number < 1 && ($action === 'subscr_created' || !$first_order || $this->order->has_payment_id($first_order, $payment_id)));
		
		// Payment 1 is the sale itself
		if ($is_first && $first_order && !$first_order->get_meta('_warriorplus_unfinished')) {
			$this->last_message = __('The order for this payment already existed. No new order was made.', 'warriorplus-for-wc');
			return $first_order;
		}
		
		if ($is_first && $transaction_id !== '') {
			$payment_id = $transaction_id;
		}
		
		if ($payment_id === '') {
			$this->last_message = __('The notification has no transaction ID.', 'warriorplus-for-wc');
			return false;
		}
		
		$post_data['WP_TXNID'] = wp_slash($payment_id);
		
		// A new subscription can have an amount that is only due later, so there the sale amount counts
		$has_sale_amount = WarriorPlus_For_WC_Order::get_field($post_data, 'WP_SALE_AMOUNT') !== '';
		if (WarriorPlus_For_WC_Order::get_field($post_data, 'WP_SUBSCR_PAYMENT_AMOUNT') !== '' && ($action !== 'subscr_created' || !$has_sale_amount)) {
			$post_data['WP_SALE_AMOUNT'] = $post_data['WP_SUBSCR_PAYMENT_AMOUNT'];
		}
		
		// The customer is known from the first order
		if ($first_order && WarriorPlus_For_WC_Order::get_field($post_data, 'WP_BUYER_EMAIL') === '') {
			$post_data['WP_BUYER_EMAIL'] = wp_slash($first_order->get_billing_email());
			$post_data['WP_BUYER_NAME'] = wp_slash(trim($first_order->get_billing_first_name() . ' ' . $first_order->get_billing_last_name()));
		}
		
		$order = $this->order->process_sale($wc_product_id, $post_data, $variation_id, !$is_first);
		$this->last_message = $this->order->get_last_message();
		
		return $order;
	}
	
	/**
	 * Process a payment that failed
	 *
	 * WarriorPlus tries again, and reports it when it suspends the subscription. So this is only noted.
	 *
	 * @param string $transaction_id Transaction ID
	 * @param array $post_data IPN POST data
	 * @return bool
	 */
	public function process_failed_payment($transaction_id, $post_data) {
		$order = $this->find_order_or_explain($transaction_id, $post_data);
		
		if (!$order) {
			return false;
		}
		
		$note = WarriorPlus_For_WC_Order::get_field($post_data, 'WP_ACTION') === 'subscr_failed_declined'
			? __('WarriorPlus could not collect a subscription payment: the card was declined.', 'warriorplus-for-wc')
			: __('WarriorPlus could not collect a subscription payment: the card could not be found.', 'warriorplus-for-wc');
		
		$order->add_order_note($note);
		foreach ($this->get_subscriptions($order) as $subscription) {
			$subscription->add_order_note($note);
		}
		
		$this->last_message = __('Noted. WarriorPlus reports it separately when it suspends the subscription.', 'warriorplus-for-wc');
		do_action('warriorplus_for_wc_subscription_payment_failed', $order, $transaction_id, $post_data);
		
		return true;
	}
	
	/**
	 * Process a subscription that WarriorPlus suspended or that came to its end
	 *
	 * @param string $transaction_id Transaction ID
	 * @param array $post_data IPN POST data
	 * @param string $status New status: on-hold or expired
	 * @return bool
	 */
	public function process_status($transaction_id, $post_data, $status) {
		if (!class_exists('WC_Subscriptions')) {
			$this->last_message = __('WooCommerce Subscriptions is not active, so there is no subscription to change.', 'warriorplus-for-wc');
			return false;
		}
		
		$order = $this->find_order_or_explain($transaction_id, $post_data);
		
		if (!$order) {
			return false;
		}
		
		$subscriptions = $this->get_subscriptions($order);
		$note = $status === 'expired'
			? __('WarriorPlus collected the last payment, so the subscription ended.', 'warriorplus-for-wc')
			: __('WarriorPlus suspended the subscription after failed payments.', 'warriorplus-for-wc');
		
		if (!$subscriptions) {
			$this->last_message = __('The order has no subscription, so nothing was changed.', 'warriorplus-for-wc');
		}
		
		foreach ($subscriptions as $subscription) {
			$this->change_status($subscription, $status, $note);
			do_action('warriorplus_for_wc_subscription_status_changed', $subscription, $status, $order, $transaction_id, $post_data);
		}
		
		return true;
	}
	
	/**
	 * Process a dispute (chargeback): put the order and its subscription on hold
	 *
	 * WarriorPlus documents no message for the outcome. When the dispute is lost a
	 * refund can follow; when it is won the shop manager sets the order back.
	 *
	 * @param string $transaction_id Transaction ID
	 * @param array $post_data IPN POST data
	 * @return bool
	 */
	public function process_dispute($transaction_id, $post_data) {
		$order = $this->find_order_or_explain($transaction_id, $post_data);
		
		if ($order && $this->order->is_other_payment($order, $post_data)) {
			$this->last_message = __('This is about another payment of the subscription, and there is no order for that payment. Nothing was changed.', 'warriorplus-for-wc');
			return false;
		}
		
		if (!$order) {
			return false;
		}
		
		// A repeated message must not undo what the shop manager did since
		if ($order->get_meta('_warriorplus_disputed')) {
			$this->last_message = __('This dispute was already handled. Nothing was changed.', 'warriorplus-for-wc');
			return true;
		}
		
		if ($order->has_status(array('refunded', 'cancelled', 'failed'))) {
			$this->last_message = __('The order was already refunded or cancelled. Nothing was changed.', 'warriorplus-for-wc');
			return true;
		}
		
		$note = __('The customer opened a dispute (chargeback) at WarriorPlus. If you win it, set this order back to its earlier status.', 'warriorplus-for-wc');
		
		foreach ($this->get_subscriptions($order) as $subscription) {
			$this->change_status($subscription, 'on-hold', $note);
		}
		
		$order->update_meta_data('_warriorplus_disputed', gmdate('Y-m-d H:i:s'));
		$order->update_status('on-hold', $note);
		
		$this->last_message = __('The order is on hold because of the dispute. If you win it, set the order back yourself: WarriorPlus does not report that.', 'warriorplus-for-wc');
		do_action('warriorplus_for_wc_dispute_opened', $order, $transaction_id, $post_data);
		
		return true;
	}
	
	/**
	 * Connect an order that is almost complete to its subscription
	 *
	 * A problem here never stops the order: the customer has paid.
	 *
	 * @param WC_Order $order Order
	 * @param WC_Product $product Product or variation
	 * @param array $post_data IPN POST data
	 */
	public function connect_order($order, $product, $post_data) {
		if (!class_exists('WC_Subscriptions')) {
			return;
		}
		
		try {
			if ($order->get_meta('_warriorplus_renewal')) {
				$this->connect_renewal($order, $post_data);
			} elseif (WC_Subscriptions_Product::is_subscription($product)) {
				$this->create_subscription($order, $product, $post_data);
			}
		} catch (Throwable $error) {
			$order->add_order_note(sprintf(
				/* translators: %s: error message */
				__('The WooCommerce subscription could not be made or updated: %s', 'warriorplus-for-wc'),
				$error->getMessage()
			));
		}
	}
	
	/**
	 * Keep WooCommerce Subscriptions from planning payments that WarriorPlus collects
	 *
	 * @param string|int $date Calculated date
	 * @param WC_Subscription $subscription Subscription
	 * @return string|int
	 */
	public function never_plan_a_payment($date, $subscription) {
		return is_object($subscription) && $subscription->get_meta(self::META_KEY) ? 0 : $date;
	}
	
	/**
	 * Make the subscription of a first order
	 *
	 * @param WC_Order $order Order
	 * @param WC_Product $product Product or variation
	 * @param array $post_data IPN POST data
	 * @throws Exception When WooCommerce Subscriptions refuses
	 */
	private function create_subscription($order, $product, $post_data) {
		if (!apply_filters('warriorplus_for_wc_create_subscription', true, $order, $product, $post_data)) {
			return;
		}
		
		// WooCommerce Subscriptions reads the order from the database
		$order->save();
		$subscriptions = wcs_get_subscriptions_for_order($order);
		
		// One that an earlier, interrupted attempt left halfway is finished below
		$subscription = reset($subscriptions);
		if ($subscription && !$subscription->has_status('pending')) {
			return;
		}
		
		if (!$subscription) {
			$subscription = wcs_create_subscription(array(
				'order_id' => $order->get_id(),
				'status' => 'pending',
				'billing_period' => WC_Subscriptions_Product::get_period($product),
				'billing_interval' => max(1, (int) WC_Subscriptions_Product::get_interval($product))
			));
			
			if (is_wp_error($subscription)) {
				throw new Exception($subscription->get_error_message());
			}
		}
		
		$subscription->update_meta_data(self::META_KEY, '1');
		$subscription->set_requires_manual_renewal(true);
		$subscription->set_payment_method_title('WarriorPlus');
		wcs_copy_order_address($order, $subscription);
		
		$subscription->remove_order_items();
		$subscription->add_product($product, 1);
		
		// After a trial the customer pays another amount than now, so there the product price is the best guess
		if ((float) $order->get_total() > 0 && !WC_Subscriptions_Product::get_trial_length($product)) {
			$paid_items = $order->get_items();
			$paid_item = reset($paid_items);
			foreach ($subscription->get_items() as $item) {
				$item->set_subtotal($paid_item->get_total());
				$item->set_total($paid_item->get_total());
			}
		}
		
		$subscription->calculate_totals();
		$this->change_status($subscription, 'active', __('Paid at WarriorPlus, which also collects the next payments.', 'warriorplus-for-wc'));
		
		do_action('warriorplus_for_wc_subscription_created', $subscription, $order, $post_data);
	}
	
	/**
	 * Connect the order of a later payment
	 *
	 * @param WC_Order $order Order
	 * @param array $post_data IPN POST data
	 */
	private function connect_renewal($order, $post_data) {
		$first_order = $this->order->find_first_order('', $post_data);
		
		if (!$first_order) {
			return;
		}
		
		foreach (wcs_get_subscriptions_for_order($first_order) as $subscription) {
			WCS_Related_Order_Store::instance()->add_relation($order, $subscription, 'renewal');
			
			// The customer paid after a suspension. A dispute is for the shop manager to settle.
			if ($subscription->has_status('on-hold') && !$this->has_open_dispute($subscription)) {
				$this->change_status($subscription, 'active', __('WarriorPlus collected a payment.', 'warriorplus-for-wc'));
			}
		}
	}
	
	/**
	 * Whether an order of a subscription is on hold because of a dispute
	 *
	 * @param WC_Subscription $subscription Subscription
	 * @return bool
	 */
	private function has_open_dispute($subscription) {
		foreach ($subscription->get_related_orders('all', array('parent', 'renewal')) as $order) {
			if ($order->has_status('on-hold') && $order->get_meta('_warriorplus_disputed')) {
				return true;
			}
		}
		
		return false;
	}
	
	/**
	 * Change the status of a subscription, unless that status makes no sense any more
	 *
	 * @param WC_Subscription $subscription Subscription
	 * @param string $status New status
	 * @param string $note Note for the subscription
	 */
	private function change_status($subscription, $status, $note) {
		if ($subscription->has_status($status) || $subscription->has_status(array('cancelled', 'expired', 'trash'))) {
			return;
		}
		
		$subscription->update_status($status, $note);
	}
	
	/**
	 * Get all subscriptions of an order
	 *
	 * @param WC_Order $order First order or the order of a later payment
	 * @return array
	 */
	private function get_subscriptions($order) {
		return function_exists('wcs_get_subscriptions_for_order') ? wcs_get_subscriptions_for_order($order, array('order_type' => array('parent', 'renewal'))) : array();
	}
	
	/**
	 * Find the order, and say so when there is none
	 *
	 * @param string $transaction_id Transaction ID
	 * @param array $post_data IPN POST data
	 * @return WC_Order|false
	 */
	private function find_order_or_explain($transaction_id, $post_data) {
		$order = $this->order->find_order($transaction_id, $post_data);
		$this->last_message = $order ? '' : __('No order was found for this transaction.', 'warriorplus-for-wc');
		
		return $order;
	}
}
