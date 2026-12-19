<?php
/**
 * IPN class for WarriorPlus for WC
 *
 * @package WarriorPlus_For_WC
 * @since   1.0.0
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
	exit;
}

class WarriorPlus_For_WC_IPN {
	
	/**
	 * Order instance
	 *
	 * @var WarriorPlus_For_WC_Order
	 */
	private $order;
	
	/**
	 * Subscriptions instance
	 *
	 * @var WarriorPlus_For_WC_Subscriptions
	 */
	private $subscriptions;
	
	/**
	 * User instance
	 *
	 * @var WarriorPlus_For_WC_User
	 */
	private $user;
	
	/**
	 * Notification log
	 *
	 * @var WarriorPlus_For_WC_Log
	 */
	private $log;
	
	/**
	 * Constructor
	 *
	 * @param WarriorPlus_For_WC_Order $order Order instance
	 * @param WarriorPlus_For_WC_User $user User instance
	 * @param WarriorPlus_For_WC_Log $log Notification log
	 * @param WarriorPlus_For_WC_Subscriptions $subscriptions Subscriptions instance
	 */
	public function __construct($order, $user, $log, $subscriptions) {
		$this->order = $order;
		$this->subscriptions = $subscriptions;
		$this->user = $user;
		$this->log = $log;
	}
	
	/**
	 * Sensitive keys that should be redacted from logs
	 *
	 * @var array
	 */
	private $sensitive_keys = array(
		'WP_BUYER_EMAIL',
		'WP_BUYER_NAME',
		'WP_BUYER_ADDRESS1',
		'WP_BUYER_ADDRESS2',
		'WP_SECURITYKEY',
		'post_data'
	);

	/**
	 * Log debug information when WP_DEBUG is true
	 * Automatically redacts sensitive PII data
	 *
	 * @param string $message Message to log
	 * @param mixed $data Optional data to include in log
	 */
	private function log_debug($message, $data = null) {
		if (defined('WP_DEBUG') && WP_DEBUG) {
			$log_message = '[WarriorPlus IPN] ' . $message;

			if ($data !== null) {
				$safe_data = $this->redact_sensitive_data($data);
				$log_message .= ': ' . print_r($safe_data, true);
			}

			error_log($log_message);
		}
	}

	/**
	 * Redact sensitive data from arrays before logging
	 *
	 * @param mixed $data Data to redact
	 * @return mixed Redacted data
	 */
	private function redact_sensitive_data($data) {
		if (!is_array($data)) {
			return $data;
		}

		$redacted = array();
		foreach ($data as $key => $value) {
			if (in_array($key, $this->sensitive_keys, true)) {
				$redacted[$key] = '[REDACTED]';
			} elseif (is_array($value)) {
				$redacted[$key] = $this->redact_sensitive_data($value);
			} else {
				$redacted[$key] = $value;
			}
		}

		return $redacted;
	}

	/**
	 * Check if the IPN request is rate limited
	 *
	 * @return bool True if rate limited, false otherwise
	 */
	private function is_rate_limited() {
		$ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : 'unknown';
		$transient_key = 'wpwc_ipn_rate_' . md5($ip);
		$request_count = get_transient($transient_key);

		// Allow 30 requests per minute per IP
		$max_requests = apply_filters('warriorplus_for_wc_ipn_rate_limit', 30);
		$window_seconds = apply_filters('warriorplus_for_wc_ipn_rate_window', 60);

		if ($request_count === false) {
			set_transient($transient_key, 1, $window_seconds);
			return false;
		}

		if ($request_count >= $max_requests) {
			return true;
		}

		set_transient($transient_key, $request_count + 1, $window_seconds);
		return false;
	}

	/**
	 * Verify the IPN security key
	 *
	 * @return bool True if valid or no key configured, false if invalid
	 */
	private function verify_security_key() {
		$stored_key = warriorplus_for_wc()->settings->get_security_key();

		// If no security key is configured, allow the request (but log a warning)
		if (empty($stored_key)) {
			$this->log_debug('Warning: No security key configured - IPN requests are not verified');
			return true;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- IPN endpoint doesn't use nonces
		$received_key = isset($_POST['WP_SECURITYKEY']) ? sanitize_text_field(wp_unslash($_POST['WP_SECURITYKEY'])) : '';

		if (empty($received_key)) {
			$this->log_debug('Security key verification failed - no key received');
			return false;
		}

		// Use hash_equals for timing-safe comparison
		if (!hash_equals($stored_key, $received_key)) {
			$this->log_debug('Security key verification failed - key mismatch');
			return false;
		}

		return true;
	}
	
	/**
	 * Process IPN notification and send the answer
	 *
	 * @param string $product_id Product ID from URL
	 * @param string|null $variation_id Variation ID from URL (optional)
	 */
	public function process_ipn($product_id, $variation_id = null) {
		$status = $this->receive($product_id, $variation_id);
		
		switch ($status) {
			case 200:
				echo 'IPN processed successfully';
				exit;
			
			case 400:
				wp_die('Bad Request', 'Bad Request', array('response' => 400));
				break;
			
			case 403:
				wp_die('Forbidden', 'Forbidden', array('response' => 403));
				break;
			
			case 429:
				wp_die('Rate limit exceeded', 'Too Many Requests', array('response' => 429));
				break;
			
			default:
				wp_die('Processing failed', 'Error', array('response' => 500));
		}
	}
	
	/**
	 * Check the incoming request, write it to the log and process it
	 *
	 * @param string $product_id Product ID from URL
	 * @param string|null $variation_id Variation ID from URL (optional)
	 * @return int HTTP status to answer with
	 */
	public function receive($product_id, $variation_id = null) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- IPN endpoint doesn't use nonces
		
		// Check rate limiting first
		if ($this->is_rate_limited()) {
			$this->log_debug('IPN request rate limited');
			do_action('warriorplus_for_wc_ipn_rate_limited', $product_id);
			
			// A genuine notification that is turned away must not get lost unseen
			if ($this->log->is_verified_source() && $this->verify_security_key()) {
				$log_id = $this->log->start($_POST, $product_id, $variation_id);
				$this->log->fail($log_id, __('Too many notifications arrived within a short time, so this one was turned away (rate limit).', 'warriorplus-for-wc'));
			}
			
			return 429;
		}
		
		$this->log_debug('IPN request received', array(
			'product_id' => $product_id,
			'variation_id' => $variation_id,
			'post_data' => $_POST
		));
		
		// Hook: Before IPN processing begins
		do_action('warriorplus_for_wc_before_ipn_processing', $product_id, $_POST, $variation_id);
		
		// Verify security key (Critical security check)
		if (!$this->verify_security_key()) {
			// Anyone can send this: remember only that it happened, never what was sent
			$this->log->note_refused();
			do_action('warriorplus_for_wc_ipn_security_key_failed', $product_id, $_POST, $variation_id);
			return 403;
		}
		
		$log_id = $this->log->start($_POST, $product_id, $variation_id);
		$locked = $this->log->lock($_POST, 10);
		
		// false: another request is handling this transaction right now.
		// null: this database has no locks; go on, as the plugin always did.
		if ($locked === false) {
			$this->log_debug('Transaction is already being processed');
			$this->log->fail($log_id, __('Another request was still handling this transaction.', 'warriorplus-for-wc'));
			return 500;
		}
		
		try {
			return $this->handle($log_id, $product_id, $_POST, $variation_id);
		} finally {
			$this->log->unlock($_POST);
		}
		
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}
	
	/**
	 * Process a failed notification from the log again
	 *
	 * Takes the same road as a new notification, under the same lock.
	 *
	 * @param int $log_id Log entry ID
	 * @return true|WP_Error
	 */
	public function retry($log_id) {
		$entry = $this->log->get($log_id);
		
		if (!$entry) {
			return new WP_Error('warriorplus_gone', __('This notification is no longer in the log.', 'warriorplus-for-wc'));
		}
		
		$post_data = wp_slash($this->log->get_payload($entry));
		
		if ($this->log->lock($post_data, 5) !== true) {
			return new WP_Error('warriorplus_busy', __('This transaction is being handled right now, or the database cannot lock it. Nothing was done. Try again in a minute.', 'warriorplus-for-wc'));
		}
		
		try {
			// Look again now that nobody else can be working on it
			$entry = $this->log->get($log_id);
			$refusal = $entry ? $this->log->get_retry_refusal($entry) : __('This notification is no longer in the log.', 'warriorplus-for-wc');
			
			if ($refusal !== '') {
				return new WP_Error('warriorplus_refused', $refusal);
			}
			
			$variation_id = $entry->variation_id ? (int) $entry->variation_id : null;
			
			$this->log->restart($log_id);
			do_action('warriorplus_for_wc_before_ipn_processing', (int) $entry->product_id, $post_data, $variation_id);
			$this->handle($log_id, (int) $entry->product_id, $post_data, $variation_id);
		} catch (Throwable $error) {
			// handle() has logged its own errors; this covers the hook above
			$this->log->fail($log_id, $error->getMessage());
		} finally {
			$this->log->unlock($post_data);
		}
		
		$entry = $this->log->get($log_id);
		
		if (!$entry || $entry->status !== WarriorPlus_For_WC_Log::SUCCESS) {
			return new WP_Error('warriorplus_failed', $entry ? $entry->message : '');
		}
		
		return true;
	}
	
	/**
	 * Process a verified notification and log the result
	 *
	 * @param int $log_id Log entry ID
	 * @param int $product_id Product ID from URL
	 * @param array $post_data Notification data, slashed like $_POST
	 * @param int|null $variation_id Variation ID from URL (optional)
	 * @return int HTTP status to answer with
	 * @throws Throwable Whatever the processing threw, after logging it
	 */
	private function handle($log_id, $product_id, $post_data, $variation_id) {
		try {
			return $this->process($log_id, $product_id, $post_data, $variation_id);
		} catch (Throwable $error) {
			$this->log->fail($log_id, $error->getMessage(), $this->find_order_id($post_data));
			throw $error;
		}
	}
	
	/**
	 * Process a verified notification
	 *
	 * @param int $log_id Log entry ID
	 * @param int $product_id Product ID from URL
	 * @param array $post_data Notification data, slashed like $_POST
	 * @param int|null $variation_id Variation ID from URL (optional)
	 * @return int HTTP status to answer with
	 */
	private function process($log_id, $product_id, $post_data, $variation_id) {
		// Verify the request has required fields
		$type = WarriorPlus_For_WC_Order::get_field($post_data, 'WP_ACTION');
		if (!isset($post_data['WP_TXNID']) && (strpos($type, 'subscr_') !== 0 || !$this->has_subscription_id($post_data))) {
			$this->log_debug('IPN verification failed - missing transaction ID');
			$this->log->fail($log_id, __('The notification has no transaction ID.', 'warriorplus-for-wc'));
			// Hook: IPN verification failed - missing transaction ID
			do_action('warriorplus_for_wc_ipn_verification_failed', $product_id, $post_data, $variation_id);
			return 400;
		}
		
		// Get WooCommerce product ID from WarriorPlus item number
		$wp_item_number = isset($post_data['WP_ITEM_NUMBER']) ? sanitize_text_field(wp_unslash($post_data['WP_ITEM_NUMBER'])) : '';
		$wc_product_id = warriorplus_for_wc()->get_wc_product_by_warriorplus_id($wp_item_number);
		
		$this->log_debug('Looking up WC product', array(
			'wp_item_number' => $wp_item_number,
			'wc_product_id' => $wc_product_id
		));
		
		if (!$wc_product_id) {
			$this->log_debug('Invalid product', $wp_item_number);
			$this->log->fail($log_id, __('No WooCommerce product has this WarriorPlus Product ID. Set it on the product and retry.', 'warriorplus-for-wc'));
			// Hook: Invalid product
			do_action('warriorplus_for_wc_invalid_product', $wp_item_number, $post_data, $variation_id);
			return 400;
		}
		
		// Process transaction based on type
		$transaction_type = isset($post_data['WP_ACTION']) ? sanitize_text_field(wp_unslash($post_data['WP_ACTION'])) : '';
		
		// Hook: Allow filtering of transaction type
		$transaction_type = apply_filters('warriorplus_for_wc_transaction_type', $transaction_type, $post_data, $variation_id);
		
		$transaction_id = WarriorPlus_For_WC_Order::get_field($post_data, 'WP_TXNID');
		$handler = $this->order; // Has the message about the result
		
		$this->log_debug('Processing transaction', array(
			'transaction_type' => $transaction_type,
			'transaction_id' => $transaction_id,
			'wc_product_id' => $wc_product_id,
			'variation_id' => $variation_id
		));
		
		switch ($transaction_type) {
			case 'sale':
				if ((int) WarriorPlus_For_WC_Order::get_field($post_data, 'WP_SUBSCR_PAYMENT_NUM') > 1) {
					$handler = $this->subscriptions;
					$result = $handler->process_payment($wc_product_id, $post_data, $variation_id);
				} else {
					$result = $this->order->process_sale($wc_product_id, $post_data, $variation_id);
				}
				break;
			
			case 'subscr_created':
			case 'subscr_completed':
				$handler = $this->subscriptions;
				$result = $handler->process_payment($wc_product_id, $post_data, $variation_id);
				break;
			
			case 'subscr_failed_invalid':
			case 'subscr_failed_declined':
				$handler = $this->subscriptions;
				$result = $handler->process_failed_payment($transaction_id, $post_data);
				break;
			
			case 'subscr_suspended':
			case 'subscr_ended':
				$handler = $this->subscriptions;
				$result = $handler->process_status($transaction_id, $post_data, $transaction_type === 'subscr_ended' ? 'expired' : 'on-hold');
				break;
			
			case 'dispute':
				$handler = $this->subscriptions;
				$result = $handler->process_dispute($transaction_id, $post_data);
				break;
			
			case 'refund':
			case 'subscr_refunded':
			case 'RFND':
				$result = $this->order->process_refund($transaction_id, $post_data, $variation_id);
				break;
			
			case 'CANCEL-REBILL':
			case 'subscr_cancelled':
				$result = $this->order->process_cancel_rebill($transaction_id, $post_data, $variation_id);
				break;
			
			case 'UNCANCEL-REBILL':
			case 'subscr_reactivated':
				$result = $this->order->process_uncancel_rebill($transaction_id, $post_data, $variation_id);
				break;
			
			default:
				$this->log_debug('Unknown transaction type', $transaction_type);
				$this->log->fail($log_id, __('The plugin does not know this type of notification.', 'warriorplus-for-wc'));
				// Hook: Unknown transaction type
				do_action('warriorplus_for_wc_unknown_transaction_type', $transaction_type, $wc_product_id, $post_data, $variation_id);
				return 400;
		}
		
		if (!$result) {
			$this->log_debug('Processing failed', $transaction_type);
			$this->log->fail($log_id, $handler->get_last_message(), $this->find_order_id($post_data));
			return 500;
		}
		
		// Hook: After IPN processing completes
		do_action('warriorplus_for_wc_after_ipn_processing', $product_id, $transaction_type, $wc_product_id, $post_data, $variation_id);
		
		$this->log_result($log_id, $result, $post_data, $handler->get_last_message());
		$this->log_debug('IPN processed successfully');
		
		return 200;
	}
	
	/**
	 * Write the result to the log
	 *
	 * The order class also returns something "true" when WooCommerce could not
	 * make the refund or save the order. The answer to WarriorPlus follows that
	 * result, but the log must not call it a success.
	 *
	 * @param int $log_id Log entry ID
	 * @param mixed $result Result from the order or subscription class
	 * @param array $post_data Notification data
	 * @param string $message Remark, if any
	 */
	private function log_result($log_id, $result, $post_data, $message) {
		$is_payment = $result instanceof WC_Order;
		$order_id = $is_payment ? $result->get_id() : $this->find_order_id($post_data);
		
		if ($is_payment && !$order_id) {
			$this->log->fail($log_id, __('WooCommerce could not save the order.', 'warriorplus-for-wc'));
			return;
		}
		
		if (is_wp_error($result)) {
			$order = wc_get_order($order_id);
			
			if (!$order || $order->get_remaining_refund_amount() > 0) {
				$this->log->fail($log_id, $result->get_error_message(), $order_id);
				return;
			}
			
			$message = __('The order was already refunded.', 'warriorplus-for-wc');
		}
		
		$this->log->succeed($log_id, $message, $order_id);
	}
	
	/**
	 * Whether a notification without transaction ID can still be matched
	 *
	 * @param array $post_data Notification data
	 * @return bool
	 */
	private function has_subscription_id($post_data) {
		foreach (array('WP_SUBSCR_PAYMENT_TXNID', 'WP_SUBSCR_ID', 'WP_SALE', 'WP_SALEID') as $field) {
			if (WarriorPlus_For_WC_Order::get_field($post_data, $field) !== '') {
				return true;
			}
		}
		
		return false;
	}
	
	/**
	 * Find the order of a notification
	 *
	 * @param array $post_data Notification data
	 * @return int Order ID, or 0
	 */
	private function find_order_id($post_data) {
		$transaction_id = isset($post_data['WP_TXNID']) ? sanitize_text_field(wp_unslash($post_data['WP_TXNID'])) : '';
		$is_sale = isset($post_data['WP_ACTION']) && $post_data['WP_ACTION'] === 'sale';
		$order = $is_sale ? $this->order->get_order_by_transaction_id($transaction_id) : $this->order->find_order($transaction_id, $post_data);
		
		return $order ? $order->get_id() : 0;
	}
}
