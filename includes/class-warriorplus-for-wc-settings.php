<?php
/**
 * Settings class for WarriorPlus for WC
 *
 * @package WarriorPlus_For_WC
 * @since   1.0.0
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
	exit;
}

class WarriorPlus_For_WC_Settings {
	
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
		// Add settings page to WooCommerce
		add_filter('woocommerce_settings_tabs_array', array($this, 'add_settings_tab'), 50);
		add_action('woocommerce_settings_tabs_warriorplus_settings', array($this, 'settings_tab'));
		add_action('woocommerce_update_options_warriorplus_settings', array($this, 'update_settings'));
	}
	
	/**
	 * Add settings tab
	 *
	 * @param array $tabs Settings tabs
	 * @return array
	 */
	public function add_settings_tab($tabs) {
		$tabs['warriorplus_settings'] = __('WarriorPlus for WC', 'warriorplus-for-wc');
		return $tabs;
	}
	
	/**
	 * Settings tab content
	 */
	public function settings_tab() {
		woocommerce_admin_fields($this->get_settings());
	}
	
	/**
	 * Update settings
	 */
	public function update_settings() {
		// Hook: Before settings update
		do_action('warriorplus_for_wc_before_settings_update');
		
		woocommerce_update_options($this->get_settings());
		
		// Hook: After settings update
		do_action('warriorplus_for_wc_after_settings_update');
	}
	
	/**
	 * Define settings
	 *
	 * @return array
	 */
	public function get_settings() {
		$settings = array(
			'section_title' => array(
				'name' => __('WarriorPlus Integration Settings', 'warriorplus-for-wc'),
				'type' => 'title',
				'desc' => __('Configure your WarriorPlus integration settings.', 'warriorplus-for-wc'),
				'id' => 'warriorplus_for_wc_section_title'
			),
			'security_key' => array(
				'name' => __('Security Key', 'warriorplus-for-wc'),
				'type' => 'password',
				'desc' => __('Enter your WarriorPlus Security Key to verify IPN requests. Find this in your WarriorPlus Account → Security Key. <strong>Highly recommended for security.</strong>', 'warriorplus-for-wc'),
				'id' => 'warriorplus_for_wc_security_key',
				'default' => '',
				'placeholder' => __('Enter your WarriorPlus Security Key', 'warriorplus-for-wc')
			),
			'send_new_account_email' => array(
				'name' => __('Send New Account Email', 'warriorplus-for-wc'),
				'type' => 'checkbox',
				'desc' => __('Send WordPress new account email to customers who are created through WarriorPlus IPN', 'warriorplus-for-wc'),
				'id' => 'warriorplus_for_wc_send_new_account_email',
				'default' => 'yes'
			),
			'affiliate_key' => array(
				'name' => __('Affiliate ID Parameter', 'warriorplus-for-wc'),
				'type' => 'text',
				'desc' => __('The parameter name that contains the affiliate ID in WarriorPlus IPN notifications. Default is "WP_AFFID".', 'warriorplus-for-wc'),
				'id' => 'warriorplus_for_wc_affiliate_key',
				'default' => 'WP_AFFID',
				'placeholder' => __('WP_AFFID', 'warriorplus-for-wc')
			),
			'section_end' => array(
				'type' => 'sectionend',
				'id' => 'warriorplus_for_wc_section_end'
			)
		);
		
		// Hook: Allow filtering of settings array
		$settings = apply_filters('warriorplus_for_wc_settings', $settings);
		
		return $settings;
	}
	
	/**
	 * Check if new account emails should be sent
	 *
	 * @return bool
	 */
	public function send_new_account_email() {
		return get_option('warriorplus_for_wc_send_new_account_email', 'yes') === 'yes';
	}
	
	/**
	 * Get the affiliate ID parameter name
	 *
	 * @return string
	 */
	public function get_affiliate_key() {
		return get_option('warriorplus_for_wc_affiliate_key', 'WP_AFFID');
	}

	/**
	 * Get the security key for IPN verification
	 *
	 * @return string
	 */
	public function get_security_key() {
		return get_option('warriorplus_for_wc_security_key', '');
	}
} 