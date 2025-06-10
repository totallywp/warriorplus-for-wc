<?php
/**
 * Order class for WarriorPlus for WC
 *
 * @package WarriorPlus_For_WC
 * @since   1.0.0
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
	exit;
}

class WarriorPlus_For_WC_Order {
	
	/**
	 * User instance
	 *
	 * @var WarriorPlus_For_WC_User
	 */
	private $user;
	
	/**
	 * Constructor
	 *
	 * @param WarriorPlus_For_WC_User $user User instance
	 */
	public function __construct($user) {
		$this->user = $user;
		$this->init_hooks();
	}
	
	/**
	 * Initialize hooks
	 */
	private function init_hooks() {
		// Add WarriorPlus order notes
		add_action('warriorplus_for_wc_after_sale_processing', array($this, 'add_warriorplus_order_note'), 10, 4);
	}
	
	/**
	 * Process sale transaction and create order
	 *
	 * @param int $wc_product_id WooCommerce product ID
	 * @param array $post_data IPN POST data
	 * @return WC_Order|false Order object or false on failure
	 */
	public function process_sale($wc_product_id, $post_data) {
		// Hook: Before sale processing begins
		do_action('warriorplus_for_wc_before_sale_processing', $wc_product_id, $post_data);
		
		// Get customer information
		$email = isset($post_data['WP_BUYER_EMAIL']) ? sanitize_email(wp_unslash($post_data['WP_BUYER_EMAIL'])) : '';
		$fullname = isset($post_data['WP_BUYER_NAME']) ? sanitize_text_field(wp_unslash($post_data['WP_BUYER_NAME'])) : '';
		
		$name_parts = explode(' ', $fullname);
		$last_name = array_pop($name_parts);
		$first_name = implode(' ', $name_parts);
		
		// Get additional customer information if available
		$address1 = isset($post_data['WP_BUYER_ADDRESS1']) ? sanitize_text_field(wp_unslash($post_data['WP_BUYER_ADDRESS1'])) : '';
		$address2 = isset($post_data['WP_BUYER_ADDRESS2']) ? sanitize_text_field(wp_unslash($post_data['WP_BUYER_ADDRESS2'])) : '';
		
		// Hook: Allow filtering of customer data
		$customer_data = apply_filters('warriorplus_for_wc_customer_data', array(
			'email' => $email,
			'first_name' => $first_name,
			'last_name' => $last_name,
			'full_name' => $fullname,
			'address1' => $address1,
			'address2' => $address2
		), $post_data);
		
		// Create or get WordPress user
		$user_id = $this->user->create_or_get_user($customer_data['email'], $customer_data['first_name'], $customer_data['last_name']);
		
		if (!$user_id) {
			// Hook: User creation failed
			do_action('warriorplus_for_wc_user_creation_failed', $customer_data, $post_data);
			return false;
		}
		
		// Hook: Before order creation
		do_action('warriorplus_for_wc_before_order_creation', $user_id, $wc_product_id, $post_data);
		
		// Get the configured order status for this product
		$product = wc_get_product($wc_product_id);
		$order_status = get_post_meta($wc_product_id, '_warriorplus_order_status', true);
		
		// Default to processing if not set
		if (empty($order_status) || !in_array($order_status, array('processing', 'completed'), true)) {
			$order_status = 'processing';
		}
		
		// Hook: Allow filtering of order status
		$order_status = apply_filters('warriorplus_for_wc_sale_order_status', $order_status, $wc_product_id, $product, $post_data);
		
		// Create WooCommerce order
		$order = wc_create_order(array(
			'customer_id' => $user_id,
			'status' => $order_status
		));
		
		$order->add_product($product, 1);
		
		// Set order amount from WarriorPlus
		if (isset($post_data['WP_SALE_AMOUNT']) && !empty($post_data['WP_SALE_AMOUNT'])) {
			$order->set_total(floatval($post_data['WP_SALE_AMOUNT']));
		}
		
		$order->calculate_totals();
		$order->set_payment_method('warriorplus');
		$order->set_payment_method_title('WarriorPlus');
		$order->set_billing_first_name($customer_data['first_name']);
		$order->set_billing_last_name($customer_data['last_name']);
		$order->set_billing_email($customer_data['email']);
		
		// Set billing address if available
		if (!empty($customer_data['address1'])) {
			$order->set_billing_address_1($customer_data['address1']);
		}
		if (!empty($customer_data['address2'])) {
			$order->set_billing_address_2($customer_data['address2']);
		}
		
		// Hook: After order created but before meta data is added
		do_action('warriorplus_for_wc_after_order_created', $order, $user_id, $wc_product_id, $post_data);
		
		// Add WarriorPlus transaction data as order meta
		// Collect all WP_ and IPN_ prefixed POST variables
		$wp_data = array();
		foreach ($post_data as $key => $value) {
			if (strpos($key, 'WP_') === 0 || strpos($key, 'IPN_') === 0) {
				$wp_data[$key] = sanitize_text_field($value);
			}
		}
		
		// Hook: Allow filtering of WarriorPlus data before storing
		$wp_data = apply_filters('warriorplus_for_wc_sale_warriorplus_data', $wp_data, $order, $post_data);
		
		// Store WarriorPlus data and transaction ID
		$order->update_meta_data('_warriorplus_data', $wp_data);
		$wp_txnid = isset($post_data['WP_TXNID']) ? sanitize_text_field(wp_unslash($post_data['WP_TXNID'])) : '';
		$order->update_meta_data('_warriorplus_txn_id', $wp_txnid);
		
		// Add affiliate information if present
		$affiliate_key = warriorplus_for_wc()->settings->get_affiliate_key();
		if (isset($post_data[$affiliate_key]) && !empty($post_data[$affiliate_key])) {
			$affiliate_id = sanitize_text_field(wp_unslash($post_data[$affiliate_key]));
			// Hook: Allow filtering of affiliate ID
			$affiliate_id = apply_filters('warriorplus_for_wc_affiliate_id', $affiliate_id, $order, $post_data);
			$order->update_meta_data('_warriorplus_affiliate_id', $affiliate_id);
			
			// Hook: After affiliate data is stored
			do_action('warriorplus_for_wc_affiliate_data_stored', $affiliate_id, $order, $post_data);
		}
		
		$order->save();
		
		// Hook: Before payment completion
		do_action('warriorplus_for_wc_before_payment_complete', $order, $wp_txnid, $post_data);
		
		$order->payment_complete($wp_txnid);
		
		// Hook: After payment completion
		do_action('warriorplus_for_wc_after_payment_complete', $order, $wp_txnid, $post_data);
		
		// Trigger notifications
		$this->send_new_order_notifications($order->get_id());
		
		// Hook: After sale processing completes
		do_action('warriorplus_for_wc_after_sale_processing', $order, $user_id, $wp_data, $post_data);
		
		return $order;
	}
	
	/**
	 * Process refund transaction
	 *
	 * @param string $transaction_id Transaction ID
	 * @param array $post_data IPN POST data
	 * @return WC_Order_Refund|false
	 */
	public function process_refund($transaction_id, $post_data) {
		// Hook: Before refund processing begins
		do_action('warriorplus_for_wc_before_refund_processing', $transaction_id, $post_data);
		
		// Hook: Allow filtering of transaction ID
		$transaction_id = apply_filters('warriorplus_for_wc_refund_transaction_id', $transaction_id, $post_data);
		
		// Find order with this transaction ID
		$orders = wc_get_orders(array(
			'meta_key' => '_warriorplus_txn_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value' => $transaction_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'limit' => 1
		));
		
		if (empty($orders)) {
			// Hook: Order not found for refund
			do_action('warriorplus_for_wc_refund_order_not_found', $transaction_id, $post_data);
			return false;
		}
		
		$order = reset($orders);
		$order_id = $order->get_id();
		
		// Hook: Order found for refund
		do_action('warriorplus_for_wc_refund_order_found', $order, $transaction_id, $post_data);
		
		// Process refund
		$refund_amount = isset($post_data['WP_SALE_AMOUNT']) ? sanitize_text_field(wp_unslash($post_data['WP_SALE_AMOUNT'])) : $order->get_total();
		
		// Hook: Allow filtering of refund amount
		$refund_amount = apply_filters('warriorplus_for_wc_refund_amount', $refund_amount, $order, $post_data);
		
		$refund = wc_create_refund(array(
			'order_id' => $order_id,
			'amount' => $refund_amount,
			'reason' => 'WarriorPlus Refund - Transaction: ' . $transaction_id
		));
		
		// Hook: After refund created
		do_action('warriorplus_for_wc_after_refund_created', $refund, $order, $transaction_id, $post_data);
		
		$order->update_status('refunded', 'WarriorPlus refund processed - Transaction: ' . $transaction_id);
		
		// Hook: After refund processing completes
		do_action('warriorplus_for_wc_after_refund_processing', $refund, $order, $transaction_id, $post_data);
		
		return $refund;
	}
	
	/**
	 * Process cancel rebill transaction
	 *
	 * @param string $transaction_id Transaction ID
	 * @param array $post_data IPN POST data
	 * @return bool Success status
	 */
	public function process_cancel_rebill($transaction_id, $post_data) {
		// Hook: Before cancel rebill processing begins
		do_action('warriorplus_for_wc_before_cancel_rebill_processing', $transaction_id, $post_data);
		
		// Hook: Allow filtering of transaction ID
		$transaction_id = apply_filters('warriorplus_for_wc_cancel_rebill_transaction_id', $transaction_id, $post_data);
		
		// Find subscription with this transaction ID
		// Note: This assumes you're using WooCommerce Subscriptions
		if (class_exists('WC_Subscriptions_Manager')) {
			$orders = wc_get_orders(array(
				'meta_key' => '_warriorplus_txn_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $transaction_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'limit' => 1
			));
			
			if (!empty($orders)) {
				$order = reset($orders);
				
				// Hook: Order found for cancel rebill
				do_action('warriorplus_for_wc_cancel_rebill_order_found', $order, $transaction_id, $post_data);
				
				$subscriptions = wcs_get_subscriptions_for_order($order->get_id());
				
				foreach ($subscriptions as $subscription) {
					$subscription->update_status('cancelled', 'WarriorPlus subscription cancelled - Transaction: ' . $transaction_id);
					
					// Hook: After subscription cancelled
					do_action('warriorplus_for_wc_subscription_cancelled', $subscription, $order, $transaction_id, $post_data);
				}
				
				// Hook: After cancel rebill processing completes
				do_action('warriorplus_for_wc_after_cancel_rebill_processing', $order, $transaction_id, $post_data);
				
				return true;
			}
		}
		
		// Hook: Order not found for cancel rebill
		do_action('warriorplus_for_wc_cancel_rebill_order_not_found', $transaction_id, $post_data);
		
		return false;
	}
	
	/**
	 * Process uncancel rebill transaction
	 *
	 * @param string $transaction_id Transaction ID
	 * @param array $post_data IPN POST data
	 * @return bool Success status
	 */
	public function process_uncancel_rebill($transaction_id, $post_data) {
		// Hook: Before uncancel rebill processing begins
		do_action('warriorplus_for_wc_before_uncancel_rebill_processing', $transaction_id, $post_data);
		
		// Hook: Allow filtering of transaction ID
		$transaction_id = apply_filters('warriorplus_for_wc_uncancel_rebill_transaction_id', $transaction_id, $post_data);
		
		// Find subscription with this transaction ID
		if (class_exists('WC_Subscriptions_Manager')) {
			$orders = wc_get_orders(array(
				'meta_key' => '_warriorplus_txn_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $transaction_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'limit' => 1
			));
			
			if (!empty($orders)) {
				$order = reset($orders);
				
				// Hook: Order found for uncancel rebill
				do_action('warriorplus_for_wc_uncancel_rebill_order_found', $order, $transaction_id, $post_data);
				
				$subscriptions = wcs_get_subscriptions_for_order($order->get_id());
				
				foreach ($subscriptions as $subscription) {
					$subscription->update_status('active', 'WarriorPlus subscription reactivated - Transaction: ' . $transaction_id);
					
					// Hook: After subscription reactivated
					do_action('warriorplus_for_wc_subscription_reactivated', $subscription, $order, $transaction_id, $post_data);
				}
				
				// Hook: After uncancel rebill processing completes
				do_action('warriorplus_for_wc_after_uncancel_rebill_processing', $order, $transaction_id, $post_data);
				
				return true;
			}
		}
		
		// Hook: Order not found for uncancel rebill
		do_action('warriorplus_for_wc_uncancel_rebill_order_not_found', $transaction_id, $post_data);
		
		return false;
	}
	
	/**
	 * Send new order notifications
	 *
	 * @param int $order_id Order ID
	 */
	private function send_new_order_notifications($order_id) {
		// Hook: Before sending new order notifications
		do_action('warriorplus_for_wc_before_new_order_notifications', $order_id);
		
		// Let WooCommerce handle the customer and admin emails
		WC()->mailer()->customer_invoice($order_id);
		WC()->mailer()->emails['WC_Email_New_Order']->trigger($order_id);
		
		// Hook: After sending new order notifications
		do_action('warriorplus_for_wc_after_new_order_notifications', $order_id);
	}
	
	/**
	 * Add WarriorPlus order note
	 *
	 * @param WC_Order $order Order object
	 * @param int $user_id User ID
	 * @param array $warriorplus_data WarriorPlus data
	 * @param array $post_data POST data
	 */
	public function add_warriorplus_order_note($order, $user_id, $warriorplus_data, $post_data) {
		// Prepare order note
		$note = sprintf(
			/* translators: 1: WarriorPlus transaction ID, 2: WarriorPlus sale amount */
			__('WarriorPlus payment completed. Transaction ID: %1$s, Amount: %2$s', 'warriorplus-for-wc'),
			isset($post_data['WP_TXNID']) ? sanitize_text_field(wp_unslash($post_data['WP_TXNID'])) : 'N/A',
			isset($post_data['WP_SALE_AMOUNT']) ? sanitize_text_field(wp_unslash($post_data['WP_SALE_AMOUNT'])) : 'N/A'
		);
		
		// Hook: Allow filtering of order note
		$note = apply_filters('warriorplus_for_wc_order_note', $note, $order, $user_id, $warriorplus_data, $post_data);
		
		// Add order note
		$order->add_order_note($note);
		
		// Hook: After order note added
		do_action('warriorplus_for_wc_after_order_note_added', $order, $note, $user_id, $warriorplus_data, $post_data);
	}
} 