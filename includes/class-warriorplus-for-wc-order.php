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
	 * What happened in the last process_*() call, for the notification log.
	 * Empty when there is nothing special to say.
	 *
	 * @var string
	 */
	private $last_message = '';
	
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
		
		// Runs with the daily clean-up of the log
		add_action(WarriorPlus_For_WC_Log::CLEANUP_HOOK, array($this, 'remove_stored_security_keys'));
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
	 * Process sale transaction and create order
	 *
	 * @param int $wc_product_id WooCommerce product ID
	 * @param array $post_data IPN POST data
	 * @param string|null $variation_id Variation ID (optional)
	 * @param bool $is_renewal Whether this is a later payment of a subscription
	 * @return WC_Order|false Order object or false on failure
	 */
	public function process_sale($wc_product_id, $post_data, $variation_id = null, $is_renewal = false) {
		$this->last_message = '';
		$unfinished_order = null;

		// Extract and sanitize transaction ID once for reuse throughout the method
		$wp_txnid = isset($post_data['WP_TXNID']) ? sanitize_text_field(wp_unslash($post_data['WP_TXNID'])) : '';

		// Idempotency check: Prevent duplicate orders from IPN retries
		// Note: Empty transaction IDs cannot be deduplicated - WarriorPlus should always send WP_TXNID
		// Note: WarriorPlus_For_WC_IPN holds a lock on the transaction ID around this check and the creation below.
		if (!empty($wp_txnid)) {
			$existing_order = $this->get_order_by_transaction_id($wp_txnid);
			if (!$existing_order && self::get_field($post_data, 'WP_ACTION') === 'sale') {
				$existing_order = $this->find_order_made_by_subscription($post_data);
			}
			if ($existing_order && $existing_order->get_meta('_warriorplus_unfinished')) {
				// An earlier attempt stopped halfway: finish that order instead of making a second one
				$unfinished_order = $existing_order;
			} elseif ($existing_order) {
				$this->last_message = __('The order for this transaction already existed. No new order was made.', 'warriorplus-for-wc');
				// Order already exists for this transaction - return existing order
				do_action('warriorplus_for_wc_duplicate_ipn_detected', $existing_order, $wp_txnid, $post_data, $variation_id);
				return $existing_order;
			}
		}

		// Hook: Before sale processing begins
		do_action('warriorplus_for_wc_before_sale_processing', $wc_product_id, $post_data, $variation_id);
		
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
		), $post_data, $variation_id);
		
		// Create or get WordPress user
		$user_id = $this->user->create_or_get_user($customer_data['email'], $customer_data['first_name'], $customer_data['last_name']);
		
		if (!$user_id) {
			$this->last_message = $this->user->get_last_error();
			// Hook: User creation failed
			do_action('warriorplus_for_wc_user_creation_failed', $customer_data, $post_data, $variation_id);
			return false;
		}
		
		// Hook: Before order creation
		do_action('warriorplus_for_wc_before_order_creation', $user_id, $wc_product_id, $post_data, $variation_id);
		
		// Determine which product/variation to use and get configuration
		$product_for_order = null;
		$config_product_id = $wc_product_id; // Product ID to get configuration from
		
		if ($variation_id) {
			// Validate variation belongs to the parent product
			// Note: $variation_id is already validated as positive int by parse_request()
			$variation = wc_get_product($variation_id);
			if ($variation && $variation->get_parent_id() == $wc_product_id) {
				$product_for_order = $variation;
				$config_product_id = $variation_id; // Use variation for configuration
			} else {
				// Invalid variation, fall back to parent product
				$product_for_order = wc_get_product($wc_product_id);
				// Hook: Invalid variation specified
				do_action('warriorplus_for_wc_invalid_variation', $variation_id, $wc_product_id, $post_data);
			}
		} else {
			$product_for_order = wc_get_product($wc_product_id);
		}
		
		if (!$product_for_order) {
			$this->last_message = __('The WooCommerce product could not be loaded.', 'warriorplus-for-wc');
			// Hook: Product not found
			do_action('warriorplus_for_wc_product_not_found_for_order', $wc_product_id, $variation_id, $post_data);
			return false;
		}
		
		// Get the configured order status for this product/variation
		$order_status = get_post_meta($config_product_id, '_warriorplus_order_status', true);
		
		// Default to processing if not set
		if (empty($order_status) || !in_array($order_status, array('processing', 'completed'), true)) {
			$order_status = 'processing';
		}
		
		// Hook: Allow filtering of order status
		$order_status = apply_filters('warriorplus_for_wc_sale_order_status', $order_status, $wc_product_id, $product_for_order, $post_data, $variation_id);
		
		// Create WooCommerce order, or start again with the one an earlier attempt left unfinished
		if ($unfinished_order) {
			$order = $unfinished_order;
			$order->remove_order_items();
		} else {
			$order = $this->create_order($user_id, $order_status, $wp_txnid, $is_renewal);
		}
		
		if (is_wp_error($order)) {
			$this->last_message = $order->get_error_message();
			return false;
		}
		
		$order->add_product($product_for_order, 1);

		// Set order amount from WarriorPlus with validation
		$sale_amount = null;
		if ($this->is_free_sale($post_data)) {
			$sale_amount = 0.0;
		} elseif (isset($post_data['WP_SALE_AMOUNT']) && !empty($post_data['WP_SALE_AMOUNT'])) {
			$sale_amount = $this->parse_amount($post_data['WP_SALE_AMOUNT']);
			$product_price = floatval($product_for_order->get_price());

			// Validate the sale amount is positive
			if ($sale_amount <= 0) {
				do_action('warriorplus_for_wc_invalid_sale_amount', $sale_amount, $product_price, $order, $post_data, $variation_id);
				// Use product price as fallback for invalid amounts
				$sale_amount = null;
			}

			// Check for significant price discrepancy (more than 50% difference)
			// This allows for discounts, fees, and currency variations while catching obvious errors
			$tolerance = apply_filters('warriorplus_for_wc_price_tolerance', 0.50);
			if ($sale_amount !== null && $product_price > 0) {
				$price_ratio = $sale_amount / $product_price;
				if ($price_ratio < (1 - $tolerance) || $price_ratio > (1 + $tolerance)) {
					// Log the discrepancy for review but still process the order
					do_action('warriorplus_for_wc_price_mismatch', $sale_amount, $product_price, $order, $post_data, $variation_id);
				}
			}
		}

		$order->calculate_totals();
		if ($sale_amount !== null) {
			$this->apply_sale_amount($order, $sale_amount);
			$order->set_currency($this->get_sale_currency($post_data));
		} else {
			// The product price is in the currency of the shop
			$order->set_currency(get_woocommerce_currency());
		}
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
		do_action('warriorplus_for_wc_after_order_created', $order, $user_id, $wc_product_id, $post_data, $variation_id);
		
		// Add WarriorPlus transaction data as order meta
		// Collect all WP_ and IPN_ prefixed POST variables
		$wp_data = array();
		foreach ($post_data as $key => $value) {
			// Orders can be read by more people and plugins than the settings, so the security key stays out
			if ($key !== 'WP_SECURITYKEY' && (strpos($key, 'WP_') === 0 || strpos($key, 'IPN_') === 0)) {
				$wp_data[$key] = sanitize_text_field($value);
			}
		}
		
		// Add variation information if present
		if ($variation_id) {
			$wp_data['variation_id'] = $variation_id;
			$wp_data['variation_product_id'] = $product_for_order->get_id();
		}
		
		// Hook: Allow filtering of WarriorPlus data before storing
		$wp_data = apply_filters('warriorplus_for_wc_sale_warriorplus_data', $wp_data, $order, $post_data, $variation_id);
		
		// Store WarriorPlus data and transaction ID (reusing $wp_txnid from start of method)
		$order->update_meta_data('_warriorplus_data', $wp_data);
		$order->update_meta_data('_warriorplus_txn_id', $wp_txnid);
		
		// Add affiliate information if present
		$affiliate_key = warriorplus_for_wc()->settings->get_affiliate_key();
		if (isset($post_data[$affiliate_key]) && !empty($post_data[$affiliate_key])) {
			$affiliate_id = sanitize_text_field(wp_unslash($post_data[$affiliate_key]));

			// Validate affiliate ID format (alphanumeric, underscores, hyphens, max 100 chars)
			$max_length = apply_filters('warriorplus_for_wc_affiliate_id_max_length', 100);
			if (strlen($affiliate_id) > $max_length) {
				$affiliate_id = substr($affiliate_id, 0, $max_length);
				do_action('warriorplus_for_wc_affiliate_id_truncated', $affiliate_id, $order, $post_data, $variation_id);
			}

			// Validate format - only allow safe characters
			if (!preg_match('/^[a-zA-Z0-9_\-\.]+$/', $affiliate_id)) {
				do_action('warriorplus_for_wc_invalid_affiliate_id_format', $affiliate_id, $order, $post_data, $variation_id);
				$affiliate_id = ''; // Reject invalid format
			}

			if (!empty($affiliate_id)) {
				// Hook: Allow filtering of affiliate ID
				$affiliate_id = apply_filters('warriorplus_for_wc_affiliate_id', $affiliate_id, $order, $post_data, $variation_id);
				$order->update_meta_data('_warriorplus_affiliate_id', $affiliate_id);

				// Hook: After affiliate data is stored
				do_action('warriorplus_for_wc_affiliate_data_stored', $affiliate_id, $order, $post_data, $variation_id);
			}
		}
		
		// Hook: The order has everything but its final save. Used to connect it to a subscription.
		do_action('warriorplus_for_wc_order_ready', $order, $product_for_order, $post_data, $variation_id);
		
		// From here on the order is complete: a later attempt must leave it alone
		$order->delete_meta_data('_warriorplus_unfinished');
		$order->save();
		
		// Hook: Before payment completion
		do_action('warriorplus_for_wc_before_payment_complete', $order, $wp_txnid, $post_data, $variation_id);
		
		$order->payment_complete($wp_txnid);
		
		// Hook: After payment completion
		do_action('warriorplus_for_wc_after_payment_complete', $order, $wp_txnid, $post_data, $variation_id);
		
		// Trigger notifications
		$this->send_new_order_notifications($order->get_id());
		
		// Hook: After sale processing completes
		do_action('warriorplus_for_wc_after_sale_processing', $order, $user_id, $wp_data, $post_data, $variation_id);
		
		return $order;
	}
	
	/**
	 * Find the order when a subscription notification reported this same sale first
	 *
	 * @param array $post_data IPN POST data
	 * @return WC_Order|false
	 */
	private function find_order_made_by_subscription($post_data) {
		$order = $this->find_first_order('', $post_data);
		$data = $order ? $order->get_meta('_warriorplus_data') : array();
		
		return isset($data['WP_ACTION']) && strpos($data['WP_ACTION'], 'subscr_') === 0 ? $order : false;
	}
	
	/**
	 * Create the order, with its transaction ID in the very first save
	 *
	 * If processing stops before the order is complete, the next attempt finds it
	 * by its transaction ID and finishes it, rather than making a duplicate.
	 *
	 * @param int $user_id User ID
	 * @param string $order_status Order status
	 * @param string $wp_txnid WarriorPlus transaction ID
	 * @param bool $is_renewal Whether this is a later payment of a subscription
	 * @return WC_Order|WP_Error
	 */
	private function create_order($user_id, $order_status, $wp_txnid, $is_renewal) {
		$mark_order = function($order) use (&$mark_order, $wp_txnid, $is_renewal) {
			remove_action('woocommerce_before_order_object_save', $mark_order, 1);
			$order->update_meta_data('_warriorplus_txn_id', $wp_txnid);
			$order->update_meta_data('_warriorplus_unfinished', '1');
			if ($is_renewal) {
				$order->update_meta_data('_warriorplus_renewal', '1');
			}
		};
		
		add_action('woocommerce_before_order_object_save', $mark_order, 1);
		
		$order = wc_create_order(array(
			'customer_id' => $user_id,
			'status' => $order_status
		));
		
		remove_action('woocommerce_before_order_object_save', $mark_order, 1);
		
		return $order;
	}
	
	/**
	 * Read an amount sent by WarriorPlus
	 *
	 * @param mixed $value Amount as sent, such as "7.50" or "1,234.50"
	 * @return float The amount, or 0 when it is not a number
	 */
	private function parse_amount($value) {
		$value = trim(sanitize_text_field(wp_unslash($value)));
		
		if (preg_match('/^\d{1,3}(,\d{3})+(\.\d+)?$/', $value)) {
			$value = str_replace(',', '', $value);
		}
		
		return is_numeric($value) ? floatval($value) : 0.0;
	}
	
	/**
	 * Whether WarriorPlus reports a sale the customer paid nothing for
	 *
	 * @param array $post_data IPN POST data
	 * @return bool
	 */
	private function is_free_sale($post_data) {
		$amount = isset($post_data['WP_SALE_AMOUNT']) ? trim(sanitize_text_field(wp_unslash($post_data['WP_SALE_AMOUNT']))) : '';
		
		if ($amount !== '') {
			return is_numeric($amount) && floatval($amount) == 0;
		}
		
		return isset($post_data['WP_PAYMETHOD']) && strtolower(trim(sanitize_text_field(wp_unslash($post_data['WP_PAYMETHOD'])))) === 'free';
	}
	
	/**
	 * Get the currency of the amount WarriorPlus sent
	 *
	 * WarriorPlus documents WP_SALE_CURRENCY as "currently always USD", so that is
	 * also the currency when the field is missing or not a known currency.
	 *
	 * @param array $post_data IPN POST data
	 * @return string Currency code
	 */
	private function get_sale_currency($post_data) {
		$currency = isset($post_data['WP_SALE_CURRENCY']) ? strtoupper(trim(sanitize_text_field(wp_unslash($post_data['WP_SALE_CURRENCY'])))) : '';
		
		return array_key_exists($currency, get_woocommerce_currencies()) ? $currency : 'USD';
	}
	
	/**
	 * Make the order total what the customer paid at WarriorPlus
	 *
	 * The amount goes on the product line, because WooCommerce works out the total
	 * from the lines. If the shop charges tax, the amount includes that tax.
	 *
	 * @param WC_Order $order Order with one product, with its totals calculated
	 * @param float $sale_amount Amount paid
	 */
	private function apply_sale_amount($order, $sale_amount) {
		$sale_amount = round($sale_amount, wc_get_price_decimals());
		
		$rates = array();
		foreach ($order->get_taxes() as $tax) {
			$rates[$tax->get_rate_id()] = array(
				'rate' => floatval(WC_Tax::get_rate_percent($tax->get_rate_id())),
				'compound' => WC_Tax::is_compound($tax->get_rate_id()) ? 'yes' : 'no'
			);
		}
		$net_amount = $sale_amount - array_sum(WC_Tax::calc_inclusive_tax($sale_amount, $rates));
		
		foreach ($order->get_items() as $item) {
			$item->set_subtotal($net_amount);
			$item->set_total($net_amount);
		}
		
		$order->calculate_totals();
		
		// Rounding of the tax can leave a difference of a cent
		$order->set_total($sale_amount);
	}
	
	/**
	 * Process refund transaction
	 *
	 * @param string $transaction_id Transaction ID
	 * @param array $post_data IPN POST data
	 * @param string|null $variation_id Variation ID (optional)
	 * @return WC_Order_Refund|WP_Error|bool The refund, true when nothing was paid, false on failure
	 */
	public function process_refund($transaction_id, $post_data, $variation_id = null) {
		$this->last_message = '';

		// Hook: Before refund processing begins
		do_action('warriorplus_for_wc_before_refund_processing', $transaction_id, $post_data, $variation_id);
		
		// Hook: Allow filtering of transaction ID
		$transaction_id = apply_filters('warriorplus_for_wc_refund_transaction_id', $transaction_id, $post_data, $variation_id);

		// Find the order of the payment that was refunded
		$order = $this->find_order($transaction_id, $post_data);
		$this->last_message = __('No order was found for this transaction.', 'warriorplus-for-wc');

		if ($order && $this->is_other_payment($order, $post_data)) {
			$this->last_message = __('This is about another payment of the subscription, and there is no order for that payment. Nothing was changed.', 'warriorplus-for-wc');
			$order = false;
		}

		if (!$order) {
			// Hook: Order not found for refund
			do_action('warriorplus_for_wc_refund_order_not_found', $transaction_id, $post_data, $variation_id);
			return false;
		}

		$this->last_message = '';
		$order_id = $order->get_id();
		
		// Hook: Order found for refund
		do_action('warriorplus_for_wc_refund_order_found', $order, $transaction_id, $post_data, $variation_id);

		// Process refund - validate and sanitize the amount
		$order_total = floatval($order->get_total());
		$refund_amount = $order_total; // Default to full refund

		// Nothing was paid, so there is no amount to refund
		if ($order_total <= 0) {
			$order->update_status('refunded', 'WarriorPlus refund processed - Transaction: ' . $transaction_id);
			do_action('warriorplus_for_wc_after_refund_processing', null, $order, $transaction_id, $post_data, $variation_id);
			return true;
		}

		$amount_field = self::get_field($post_data, 'WP_ACTION') === 'subscr_refunded' && !empty($post_data['WP_SUBSCR_PAYMENT_AMOUNT']) ? 'WP_SUBSCR_PAYMENT_AMOUNT' : 'WP_SALE_AMOUNT';

		if (isset($post_data[$amount_field]) && !empty($post_data[$amount_field])) {
			// WarriorPlus does not document whether the amount of a refund is negative
			$requested_amount = abs($this->parse_amount($post_data[$amount_field]));

			// Validate refund amount is positive and doesn't exceed order total
			if ($requested_amount <= 0) {
				$this->last_message = __('The refund amount is not valid.', 'warriorplus-for-wc');
				do_action('warriorplus_for_wc_invalid_refund_amount', $requested_amount, $order, $post_data, $variation_id);
				return false;
			}

			if ($requested_amount > $order_total) {
				// Log the discrepancy but cap the refund at order total
				do_action('warriorplus_for_wc_refund_amount_exceeds_total', $requested_amount, $order_total, $order, $post_data, $variation_id);
				$refund_amount = $order_total;
			} else {
				$refund_amount = $requested_amount;
			}
		}

		// Hook: Allow filtering of refund amount
		$refund_amount = apply_filters('warriorplus_for_wc_refund_amount', $refund_amount, $order, $post_data, $variation_id);

		// Final validation after filter
		if ($refund_amount <= 0 || $refund_amount > $order_total) {
			$this->last_message = __('The refund amount is not valid.', 'warriorplus-for-wc');
			do_action('warriorplus_for_wc_refund_amount_invalid_after_filter', $refund_amount, $order_total, $order);
			return false;
		}
		
		$refund = wc_create_refund(array(
			'order_id' => $order_id,
			'amount' => $refund_amount,
			'reason' => 'WarriorPlus Refund - Transaction: ' . $transaction_id
		));
		
		// Hook: After refund created
		do_action('warriorplus_for_wc_after_refund_created', $refund, $order, $transaction_id, $post_data, $variation_id);
		
		$order->update_status('refunded', 'WarriorPlus refund processed - Transaction: ' . $transaction_id);
		
		// Hook: After refund processing completes
		do_action('warriorplus_for_wc_after_refund_processing', $refund, $order, $transaction_id, $post_data, $variation_id);
		
		return $refund;
	}
	
	/**
	 * Process cancel rebill transaction
	 *
	 * @param string $transaction_id Transaction ID
	 * @param array $post_data IPN POST data
	 * @param string|null $variation_id Variation ID (optional)
	 * @return bool Success status
	 */
	public function process_cancel_rebill($transaction_id, $post_data, $variation_id = null) {
		$this->last_message = '';

		// Hook: Before cancel rebill processing begins
		do_action('warriorplus_for_wc_before_cancel_rebill_processing', $transaction_id, $post_data, $variation_id);
		
		// Hook: Allow filtering of transaction ID
		$transaction_id = apply_filters('warriorplus_for_wc_cancel_rebill_transaction_id', $transaction_id, $post_data, $variation_id);
		
		// Find subscription with this transaction ID
		// Note: This assumes you're using WooCommerce Subscriptions
		if (class_exists('WC_Subscriptions_Manager')) {
			$order = $this->find_order($transaction_id, $post_data);

			if ($order) {
				// Hook: Order found for cancel rebill
				do_action('warriorplus_for_wc_cancel_rebill_order_found', $order, $transaction_id, $post_data, $variation_id);
				
				$subscriptions = wcs_get_subscriptions_for_order($order->get_id(), array('order_type' => array('parent', 'switch', 'renewal')));
				
				if (empty($subscriptions)) {
					$this->last_message = __('The order has no subscription, so nothing was changed.', 'warriorplus-for-wc');
				}
				
				foreach ($subscriptions as $subscription) {
					if ($subscription->has_status(array('cancelled', 'expired'))) {
						continue; // It has already ended
					}
					
					$subscription->update_status('cancelled', 'WarriorPlus subscription cancelled - Transaction: ' . $transaction_id);
					
					// Hook: After subscription cancelled
					do_action('warriorplus_for_wc_subscription_cancelled', $subscription, $order, $transaction_id, $post_data, $variation_id);
				}
				
				// Hook: After cancel rebill processing completes
				do_action('warriorplus_for_wc_after_cancel_rebill_processing', $order, $transaction_id, $post_data, $variation_id);
				
				return true;
			}
		}
		
		$this->last_message = class_exists('WC_Subscriptions_Manager')
			? __('No order was found for this transaction.', 'warriorplus-for-wc')
			: __('WooCommerce Subscriptions is not active, so there is no subscription to change.', 'warriorplus-for-wc');
		
		// Hook: Order not found for cancel rebill
		do_action('warriorplus_for_wc_cancel_rebill_order_not_found', $transaction_id, $post_data, $variation_id);
		
		return false;
	}
	
	/**
	 * Process uncancel rebill transaction
	 *
	 * @param string $transaction_id Transaction ID
	 * @param array $post_data IPN POST data
	 * @param string|null $variation_id Variation ID (optional)
	 * @return bool Success status
	 */
	public function process_uncancel_rebill($transaction_id, $post_data, $variation_id = null) {
		$this->last_message = '';

		// Hook: Before uncancel rebill processing begins
		do_action('warriorplus_for_wc_before_uncancel_rebill_processing', $transaction_id, $post_data, $variation_id);
		
		// Hook: Allow filtering of transaction ID
		$transaction_id = apply_filters('warriorplus_for_wc_uncancel_rebill_transaction_id', $transaction_id, $post_data, $variation_id);
		
		// Find subscription with this transaction ID
		if (class_exists('WC_Subscriptions_Manager')) {
			$order = $this->find_order($transaction_id, $post_data);

			if ($order) {
				// Hook: Order found for uncancel rebill
				do_action('warriorplus_for_wc_uncancel_rebill_order_found', $order, $transaction_id, $post_data, $variation_id);
				
				$subscriptions = wcs_get_subscriptions_for_order($order->get_id(), array('order_type' => array('parent', 'switch', 'renewal')));
				
				if (empty($subscriptions)) {
					$this->last_message = __('The order has no subscription, so nothing was changed.', 'warriorplus-for-wc');
				}
				
				foreach ($subscriptions as $subscription) {
					$subscription->update_status('active', 'WarriorPlus subscription reactivated - Transaction: ' . $transaction_id);
					
					// Hook: After subscription reactivated
					do_action('warriorplus_for_wc_subscription_reactivated', $subscription, $order, $transaction_id, $post_data, $variation_id);
				}
				
				// Hook: After uncancel rebill processing completes
				do_action('warriorplus_for_wc_after_uncancel_rebill_processing', $order, $transaction_id, $post_data, $variation_id);
				
				return true;
			}
		}
		
		$this->last_message = class_exists('WC_Subscriptions_Manager')
			? __('No order was found for this transaction.', 'warriorplus-for-wc')
			: __('WooCommerce Subscriptions is not active, so there is no subscription to change.', 'warriorplus-for-wc');
		
		// Hook: Order not found for uncancel rebill
		do_action('warriorplus_for_wc_uncancel_rebill_order_not_found', $transaction_id, $post_data, $variation_id);
		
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
	 * Get order by WarriorPlus transaction ID
	 *
	 * @param string $transaction_id WarriorPlus transaction ID
	 * @return WC_Order|false Order object or false if not found
	 */
	public function get_order_by_transaction_id($transaction_id) {
		// Without an ID the query would return some other order
		if ((string) $transaction_id === '') {
			return false;
		}

		$orders = wc_get_orders(array(
			'meta_key' => '_warriorplus_txn_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value' => $transaction_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'limit' => 1
		));

		return !empty($orders) ? reset($orders) : false;
	}

	/**
	 * Find the order a notification about an earlier payment belongs to
	 *
	 * @param string $transaction_id WarriorPlus transaction ID
	 * @param array $post_data IPN POST data
	 * @return WC_Order|false Order object or false if not found
	 */
	public function find_order($transaction_id, $post_data) {
		$order = $this->get_order_by_transaction_id(self::get_payment_id($post_data));
		
		if (!$order) {
			$order = $this->get_order_by_transaction_id($transaction_id);
		}
		
		return $order ? $order : $this->find_first_order('', $post_data);
	}

	/**
	 * Find the order of the sale itself, not of a later payment of a subscription
	 *
	 * WarriorPlus does not document which transaction ID its later notifications have,
	 * so its own IDs of the subscription and the sale are tried as well.
	 *
	 * @param string $transaction_id WarriorPlus transaction ID
	 * @param array $post_data IPN POST data
	 * @return WC_Order|false Order object or false if not found
	 */
	public function find_first_order($transaction_id, $post_data) {
		$order = $this->get_order_by_transaction_id($transaction_id);
		
		if ($order && !$order->get_meta('_warriorplus_renewal')) {
			return $order;
		}
		
		foreach (array('WP_SUBSCR_ID', 'WP_SALE', 'WP_SALEID') as $field) {
			$value = self::get_field($post_data, $field);
			
			if ($value === '') {
				continue;
			}
			
			// The ID is part of the stored notification, which is a serialized array.
			// Oldest first: the orders of later payments have the same IDs.
			$orders = wc_get_orders(array(
				'meta_key' => '_warriorplus_data', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => serialize($field) . serialize($value), // phpcs:ignore
				'meta_compare' => 'LIKE',
				'type' => 'shop_order',
				'orderby' => 'ID',
				'order' => 'ASC',
				'limit' => 5
			));
			
			foreach ($orders as $candidate) {
				$data = $candidate->get_meta('_warriorplus_data');
				if (is_array($data) && isset($data[$field]) && $data[$field] === $value && !$candidate->get_meta('_warriorplus_renewal')) {
					return $candidate;
				}
			}
		}
		
		return false;
	}

	/**
	 * Whether a notification is about another payment of a subscription than the one of this order
	 *
	 * @param WC_Order $order Order that was found
	 * @param array $post_data IPN POST data
	 * @return bool
	 */
	public function is_other_payment($order, $post_data) {
		$payment_txnid = self::get_field($post_data, 'WP_SUBSCR_PAYMENT_TXNID');
		$payment_number = (int) self::get_field($post_data, 'WP_SUBSCR_PAYMENT_NUM');
		
		if (($payment_txnid !== '' || $payment_number > 1) && $this->has_payment_id($order, self::get_payment_id($post_data))) {
			return false;
		}
		
		// Without a payment number a subscription refund could be for any payment
		return $payment_number > 1 || ($payment_number < 1 && self::get_field($post_data, 'WP_ACTION') === 'subscr_refunded');
	}

	/**
	 * Whether an order was made for a payment
	 *
	 * @param WC_Order $order Order
	 * @param string $payment_id ID of the payment
	 * @return bool
	 */
	public function has_payment_id($order, $payment_id) {
		$data = $order->get_meta('_warriorplus_data');
		
		return $payment_id !== '' && (
			$payment_id === (string) $order->get_meta('_warriorplus_txn_id')
			|| (is_array($data) && isset($data['WP_SUBSCR_PAYMENT_TXNID']) && $payment_id === $data['WP_SUBSCR_PAYMENT_TXNID'])
		);
	}

	/**
	 * Get the ID of the payment a notification is about
	 *
	 * @param array $post_data IPN POST data
	 * @return string Empty when the notification has no transaction ID
	 */
	public static function get_payment_id($post_data) {
		$payment_txnid = self::get_field($post_data, 'WP_SUBSCR_PAYMENT_TXNID');
		$transaction_id = self::get_field($post_data, 'WP_TXNID');
		$payment_number = (int) self::get_field($post_data, 'WP_SUBSCR_PAYMENT_NUM');
		
		if ($payment_txnid !== '') {
			return $payment_txnid;
		}
		
		return $transaction_id !== '' && $payment_number > 1 ? $transaction_id . '#' . $payment_number : $transaction_id;
	}

	/**
	 * Get a field of a notification
	 *
	 * @param array $post_data IPN POST data
	 * @param string $field Field name
	 * @return string Empty when it was not sent
	 */
	public static function get_field($post_data, $field) {
		return isset($post_data[$field]) ? sanitize_text_field(wp_unslash($post_data[$field])) : '';
	}

	/**
	 * Remove the security key from orders made by version 1.3.0 and older
	 *
	 * Works on the stored data directly, so that no order counts as changed
	 * and no webhooks or e-mails are sent.
	 */
	public function remove_stored_security_keys() {
		global $wpdb;
		
		if (get_option('warriorplus_for_wc_keys_removed')) {
			return;
		}
		
		$stop_at = time() + 20;
		$tables = array(
			array($wpdb->postmeta, 'meta_id', 'post_id'),
			array($wpdb->prefix . 'wc_orders_meta', 'id', 'order_id')
		);
		
		foreach ($tables as $columns) {
			list($table, $id, $order_id) = $columns;
			$last_id = 0;
			
			if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
				continue;
			}
			
			do {
				$rows = $wpdb->get_results($wpdb->prepare(
					"SELECT {$id} AS id, {$order_id} AS order_id, meta_value FROM {$table} WHERE meta_key = '_warriorplus_data' AND meta_value LIKE %s AND {$id} > %d ORDER BY {$id} LIMIT 200",
					'%' . $wpdb->esc_like('WP_SECURITYKEY') . '%',
					$last_id
				));
				
				foreach ($rows as $row) {
					$last_id = $row->id;
					$data = maybe_unserialize($row->meta_value);
					
					if (is_array($data) && array_key_exists('WP_SECURITYKEY', $data)) {
						unset($data['WP_SECURITYKEY']);
						$wpdb->update($table, array('meta_value' => maybe_serialize($data)), array($id => $row->id));
						wp_cache_delete($row->order_id, 'post_meta');
						$this->forget_cached_order((int) $row->order_id);
					}
				}
				
				if ($rows && time() >= $stop_at) {
					return; // The rest follows the next day
				}
			} while ($rows);
		}
		
		update_option('warriorplus_for_wc_keys_removed', '1', false);
	}

	/**
	 * Remove an order from WooCommerce's caches, after its data was changed directly
	 *
	 * @param int $order_id Order ID
	 */
	private function forget_cached_order($order_id) {
		if (is_callable(array('WC_Order', 'generate_meta_cache_key'))) {
			wp_cache_delete(WC_Order::generate_meta_cache_key($order_id, 'orders'), 'orders');
		}
		
		// The newer order storage can have a cache of its own
		$store = WC_Data_Store::load('order');
		if (method_exists($store, 'has_callable') && $store->has_callable('clear_cached_data')) {
			$store->clear_cached_data(array($order_id));
		}
		
		// Newer versions also cache whole orders
		if (function_exists('wc_get_container') && class_exists('Automattic\WooCommerce\Caches\OrderCache')) {
			wc_get_container()->get('Automattic\WooCommerce\Caches\OrderCache')->remove($order_id);
		}
	}

	/**
	 * Add WarriorPlus order note
	 *
	 * @param WC_Order $order Order object
	 * @param int $user_id User ID
	 * @param array $warriorplus_data WarriorPlus data
	 * @param array $post_data POST data
	 * @param string|null $variation_id Variation ID (optional)
	 */
	public function add_warriorplus_order_note($order, $user_id, $warriorplus_data, $post_data, $variation_id = null) {
		// Prepare order note
		$note = sprintf(
			/* translators: 1: WarriorPlus transaction ID, 2: WarriorPlus sale amount */
			__('WarriorPlus payment completed. Transaction ID: %1$s, Amount: %2$s', 'warriorplus-for-wc'),
			isset($post_data['WP_TXNID']) ? sanitize_text_field(wp_unslash($post_data['WP_TXNID'])) : 'N/A',
			isset($post_data['WP_SALE_AMOUNT']) ? sanitize_text_field(wp_unslash($post_data['WP_SALE_AMOUNT'])) : 'N/A'
		);
		
		// Add variation information to note if present
		if ($variation_id) {
			$variation = wc_get_product($variation_id);
			if ($variation) {
				$note .= sprintf(
					/* translators: 1: Variation ID, 2: Variation name */
					__(' - Variation: %1$s (%2$s)', 'warriorplus-for-wc'),
					$variation_id,
					$variation->get_name()
				);
			}
		}
		
		// Hook: Allow filtering of order note
		$note = apply_filters('warriorplus_for_wc_order_note', $note, $order, $user_id, $warriorplus_data, $post_data, $variation_id);
		
		// Add order note
		$order->add_order_note($note);
		
		// Hook: After order note added
		do_action('warriorplus_for_wc_after_order_note_added', $order, $note, $user_id, $warriorplus_data, $post_data, $variation_id);
	}
} 