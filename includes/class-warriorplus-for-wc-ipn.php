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
	 * User instance
	 *
	 * @var WarriorPlus_For_WC_User
	 */
	private $user;
	
	/**
	 * Constructor
	 *
	 * @param WarriorPlus_For_WC_Order $order Order instance
	 * @param WarriorPlus_For_WC_User $user User instance
	 */
	public function __construct($order, $user) {
		$this->order = $order;
		$this->user = $user;
	}
	
	/**
	 * Process IPN notification
	 *
	 * @param string $product_id Product ID from URL
	 * @param string|null $variation_id Variation ID from URL (optional)
	 */
	public function process_ipn($product_id, $variation_id = null) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- IPN endpoint doesn't use nonces
		
		// Hook: Before IPN processing begins
		do_action('warriorplus_for_wc_before_ipn_processing', $product_id, $_POST, $variation_id);
		
		// Verify the request is from WarriorPlus by checking for required fields
		if (!isset($_POST['WP_TXNID'])) {
			// Hook: IPN verification failed - missing transaction ID
			do_action('warriorplus_for_wc_ipn_verification_failed', $product_id, $_POST, $variation_id);
			wp_die('Access denied', 'Access denied', array('response' => 403));
		}
		
		// Get WooCommerce product ID from WarriorPlus item number
		$wp_item_number = isset($_POST['WP_ITEM_NUMBER']) ? sanitize_text_field(wp_unslash($_POST['WP_ITEM_NUMBER'])) : '';
		$wc_product_id = warriorplus_for_wc()->get_wc_product_by_warriorplus_id($wp_item_number);
		
		if (!$wc_product_id) {
			// Hook: Invalid product
			do_action('warriorplus_for_wc_invalid_product', $wp_item_number, $_POST, $variation_id);
			wp_die('Invalid product', 'Invalid product', array('response' => 400));
		}
		
		// Process transaction based on type
		$transaction_type = isset($_POST['WP_ACTION']) ? sanitize_text_field(wp_unslash($_POST['WP_ACTION'])) : '';
		
		// Hook: Allow filtering of transaction type
		$transaction_type = apply_filters('warriorplus_for_wc_transaction_type', $transaction_type, $_POST, $variation_id);
		
		switch ($transaction_type) {
			case 'sale':
				$this->process_sale($wc_product_id, $variation_id);
				break;
			
			case 'RFND':
				$this->process_refund($wc_product_id, $variation_id);
				break;
			
			case 'CANCEL-REBILL':
			case 'subscr_cancelled':
				$this->process_cancel_rebill($wc_product_id, $variation_id);
				break;
			
			case 'UNCANCEL-REBILL':
				$this->process_uncancel_rebill($wc_product_id, $variation_id);
				break;
			
			default:
				// Hook: Unknown transaction type
				do_action('warriorplus_for_wc_unknown_transaction_type', $transaction_type, $wc_product_id, $_POST, $variation_id);
				wp_die('Unknown transaction type', 'Unknown transaction type', array('response' => 400));
		}
		
		// Hook: After IPN processing completes
		do_action('warriorplus_for_wc_after_ipn_processing', $product_id, $transaction_type, $wc_product_id, $_POST, $variation_id);
		
		echo 'IPN processed successfully';
		exit;
		
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}
	
	/**
	 * Process sale transaction
	 *
	 * @param int $wc_product_id WooCommerce product ID
	 * @param string|null $variation_id Variation ID (optional)
	 */
	private function process_sale($wc_product_id, $variation_id = null) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- IPN endpoint doesn't use nonces
		
		$result = $this->order->process_sale($wc_product_id, $_POST, $variation_id);
		
		if (!$result) {
			wp_die('Sale processing failed', 'Sale processing failed', array('response' => 500));
		}
		
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}
	
	/**
	 * Process refund transaction
	 *
	 * @param int $wc_product_id WooCommerce product ID
	 * @param string|null $variation_id Variation ID (optional)
	 */
	private function process_refund($wc_product_id, $variation_id = null) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- IPN endpoint doesn't use nonces
		
		$transaction_id = isset($_POST['WP_TXNID']) ? sanitize_text_field(wp_unslash($_POST['WP_TXNID'])) : '';
		
		$result = $this->order->process_refund($transaction_id, $_POST, $variation_id);
		
		if (!$result) {
			wp_die('Refund processing failed', 'Refund processing failed', array('response' => 500));
		}
		
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}
	
	/**
	 * Process cancel rebill transaction
	 *
	 * @param int $wc_product_id WooCommerce product ID
	 * @param string|null $variation_id Variation ID (optional)
	 */
	private function process_cancel_rebill($wc_product_id, $variation_id = null) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- IPN endpoint doesn't use nonces
		
		$transaction_id = isset($_POST['WP_TXNID']) ? sanitize_text_field(wp_unslash($_POST['WP_TXNID'])) : '';
		
		$result = $this->order->process_cancel_rebill($transaction_id, $_POST, $variation_id);
		
		if (!$result) {
			wp_die('Cancel rebill processing failed', 'Cancel rebill processing failed', array('response' => 500));
		}
		
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}
	
	/**
	 * Process uncancel rebill transaction
	 *
	 * @param int $wc_product_id WooCommerce product ID
	 * @param string|null $variation_id Variation ID (optional)
	 */
	private function process_uncancel_rebill($wc_product_id, $variation_id = null) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- IPN endpoint doesn't use nonces
		
		$transaction_id = isset($_POST['WP_TXNID']) ? sanitize_text_field(wp_unslash($_POST['WP_TXNID'])) : '';
		
		$result = $this->order->process_uncancel_rebill($transaction_id, $_POST, $variation_id);
		
		if (!$result) {
			wp_die('Uncancel rebill processing failed', 'Uncancel rebill processing failed', array('response' => 500));
		}
		
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}
} 