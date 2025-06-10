<?php
/**
 * Product class for WarriorPlus for WC
 *
 * @package WarriorPlus_For_WC
 * @since   1.0.0
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
	exit;
}

class WarriorPlus_For_WC_Product {
	
	/**
	 * Constructor
	 */
	public function __construct() {
		$this->init_hooks();
	}
	
	/**
	 * Initialize hooks
	 */
	private function init_hooks() {
		// Add product tab for WarriorPlus settings
		add_filter('woocommerce_product_data_tabs', array($this, 'add_product_data_tab'));
		add_action('woocommerce_product_data_panels', array($this, 'add_product_data_panel'));
		add_action('woocommerce_process_product_meta', array($this, 'save_product_data'));
	}
	
	/**
	 * Add product data tab
	 *
	 * @param array $tabs Product data tabs
	 * @return array
	 */
	public function add_product_data_tab($tabs) {
		$tabs['warriorplus'] = array(
			'label' => __('WarriorPlus', 'warriorplus-for-wc'),
			'target' => 'warriorplus_product_data',
			'class' => array('show_if_simple', 'show_if_subscription')
		);
		
		return $tabs;
	}
	
	/**
	 * Add product data panel
	 */
	public function add_product_data_panel() {
		global $post;
		
		// Hook: Before product data panel output
		do_action('warriorplus_for_wc_before_product_data_panel', $post);
		
		echo '<div id="warriorplus_product_data" class="panel woocommerce_options_panel">';
		
		// Hook: At start of product data panel
		do_action('warriorplus_for_wc_product_data_panel_start', $post);
		
		woocommerce_wp_text_input(array(
			'id' => '_warriorplus_product_id',
			'label' => __('WarriorPlus Product ID', 'warriorplus-for-wc'),
			'desc_tip' => true,
			'description' => __('Enter the WarriorPlus product ID for this product. This should match the Item Number in your WarriorPlus product settings.', 'warriorplus-for-wc')
		));
		
		// Hook: After WarriorPlus product ID field
		do_action('warriorplus_for_wc_after_product_id_field', $post);
		
		// Add order status selection
		woocommerce_wp_select(array(
			'id' => '_warriorplus_order_status',
			'label' => __('Order Status After Payment', 'warriorplus-for-wc'),
			'desc_tip' => true,
			'description' => __('Select the order status to set when WarriorPlus payment is confirmed. Processing = payment confirmed, awaiting fulfillment. Completed = payment confirmed and order fulfilled.', 'warriorplus-for-wc'),
			'options' => array(
				'processing' => __('Processing (Recommended)', 'warriorplus-for-wc'),
				'completed' => __('Completed', 'warriorplus-for-wc')
			),
			'value' => get_post_meta($post->ID, '_warriorplus_order_status', true) ?: 'processing'
		));
		
		// Display IPN URL if WarriorPlus Product ID is set
		$warriorplus_product_id = get_post_meta($post->ID, '_warriorplus_product_id', true);
		
		if (!empty($warriorplus_product_id)) {
			$ipn_url = home_url('/warriorplus-ipn/' . $post->ID);
			
			// Hook: Allow filtering of IPN URL
			$ipn_url = apply_filters('warriorplus_for_wc_ipn_url', $ipn_url, $post->ID, $warriorplus_product_id);
			
			echo '<div class="options_group">';
			echo '<p class="form-field">';
			echo '<label for="warriorplus_ipn_url">' . esc_html__('WarriorPlus IPN URL', 'warriorplus-for-wc') . '</label>';
			echo '<input type="text" id="warriorplus_ipn_url" class="regular-text" value="' . esc_url($ipn_url) . '" readonly style="width: 100%;">';
			echo '<span class="description">' . esc_html__('Copy this URL and add it to your WarriorPlus product IPN settings. This URL will be used to receive payment notifications from WarriorPlus.', 'warriorplus-for-wc') . '</span>';
			echo '</p>';
			echo '</div>';
		} else {
			echo '<div class="options_group">';
			echo '<p class="form-field">';
			echo '<em>' . esc_html__('Save the product with a WarriorPlus Product ID to generate the IPN URL.', 'warriorplus-for-wc') . '</em>';
			echo '</p>';
			echo '</div>';
		}
		
		// Hook: At end of product data panel
		do_action('warriorplus_for_wc_product_data_panel_end', $post);
		
		echo '</div>';
		
		// Hook: After product data panel output
		do_action('warriorplus_for_wc_after_product_data_panel', $post);
	}
	
	/**
	 * Save product data
	 *
	 * @param int $post_id Product ID
	 */
	public function save_product_data($post_id) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce handles nonce verification for product saves
		
		// Hook: Before product data save
		do_action('warriorplus_for_wc_before_product_save', $post_id, $_POST);
		
		if (isset($_POST['_warriorplus_product_id'])) {
			$warriorplus_product_id = sanitize_text_field(wp_unslash($_POST['_warriorplus_product_id']));
			
			// Hook: Allow filtering of WarriorPlus product ID before save
			$warriorplus_product_id = apply_filters('warriorplus_for_wc_product_id_before_save', $warriorplus_product_id, $post_id, $_POST);
			
			update_post_meta($post_id, '_warriorplus_product_id', $warriorplus_product_id);
			
			// Hook: After WarriorPlus product ID saved
			do_action('warriorplus_for_wc_product_id_saved', $warriorplus_product_id, $post_id, $_POST);
		}
		
		// Save order status setting
		if (isset($_POST['_warriorplus_order_status'])) {
			$order_status = sanitize_text_field(wp_unslash($_POST['_warriorplus_order_status']));
			
			// Validate the order status value
			if (in_array($order_status, array('processing', 'completed'), true)) {
				// Hook: Allow filtering of order status before save
				$order_status = apply_filters('warriorplus_for_wc_order_status_before_save', $order_status, $post_id, $_POST);
				
				update_post_meta($post_id, '_warriorplus_order_status', $order_status);
				
				// Hook: After order status saved
				do_action('warriorplus_for_wc_order_status_saved', $order_status, $post_id, $_POST);
			}
		}
		
		// Hook: After product data save
		do_action('warriorplus_for_wc_after_product_save', $post_id, $_POST);
		
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}
} 