<?php
/**
 * Plugin Name: WarriorPlus for WC
 * Plugin URI: https://aronandsharon.com/plugins/warriorplus-for-woocommerce/
 * Description: Seamlessly integrate WarriorPlus with WooCommerce to process IPN notifications and automate order fulfillment.
 * Version: 1.4.0
 * Author: Aron & Sharon
 * Author URI: https://aronandsharon.com
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: warriorplus-for-wc
 * WC requires at least: 3.0.0
 * WC tested up to: 8.0.0
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
	exit;
}

// Declare HPOS compatibility
add_action('before_woocommerce_init', function() {
	if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
	}
});

// Plugin activation hook
register_activation_hook(__FILE__, 'warriorplus_for_wc_activate');

/**
 * Plugin activation: Check dependencies and flush rewrite rules
 */
function warriorplus_for_wc_activate() {
	// Include plugin.php for is_plugin_active() function
	if (!function_exists('is_plugin_active')) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	// Check if WooCommerce is active
	if (!is_plugin_active('woocommerce/woocommerce.php') && !is_plugin_active_for_network('woocommerce/woocommerce.php')) {
		deactivate_plugins(plugin_basename(__FILE__));
		wp_die(
			esc_html__('WarriorPlus for WC requires WooCommerce to be installed and active.', 'warriorplus-for-wc'),
			esc_html__('Plugin Activation Error', 'warriorplus-for-wc'),
			array('back_link' => true)
		);
	}

	// Register rewrite rules and flush (only on activation)
	warriorplus_for_wc_register_rewrite_rules();
	flush_rewrite_rules();
}

/**
 * Register rewrite rules for IPN endpoint
 * Centralized to avoid duplication between activation and init hooks
 */
function warriorplus_for_wc_register_rewrite_rules() {
	add_rewrite_rule('^warriorplus-ipn/([^/]*)/([^/]*)/?', 'index.php?warriorplus-ipn=$matches[1]&warriorplus-variation=$matches[2]', 'top');
	add_rewrite_rule('^warriorplus-ipn/([^/]*)/?', 'index.php?warriorplus-ipn=$matches[1]', 'top');
}

// Plugin deactivation hook
register_deactivation_hook(__FILE__, 'warriorplus_for_wc_deactivate');

/**
 * Plugin deactivation: Clean up rewrite rules
 *
 * We remove the init hook that registers our rules BEFORE flushing,
 * so the flush regenerates rules without ours included.
 */
function warriorplus_for_wc_deactivate() {
	// Remove the action that adds our rewrite rules so they won't be included in the flush
	// The core class may not be loaded during deactivation, but we try anyway
	if (class_exists('WarriorPlus_For_WC_Core')) {
		$instance = WarriorPlus_For_WC_Core::get_instance();
		remove_action('init', array($instance, 'add_endpoints'));
	}

	// Stop the daily clean-up of the notification log
	wp_clear_scheduled_hook('warriorplus_for_wc_log_cleanup');

	// Flush rules - since our rules aren't registered, they'll be removed
	flush_rewrite_rules();
}

// Check if WooCommerce is active before initializing
add_action('plugins_loaded', 'warriorplus_for_wc_init');

function warriorplus_for_wc_init() {
	// Check if WooCommerce is active
	if (!class_exists('WooCommerce')) {
		add_action('admin_notices', 'warriorplus_for_wc_woocommerce_missing_notice');
		return;
	}
	
	// Load the core class
	require_once plugin_dir_path(__FILE__) . 'includes/class-warriorplus-for-wc-core.php';
	
	// Initialize the plugin
	WarriorPlus_For_WC_Core::get_instance();
}

/**
 * Display admin notice if WooCommerce is not active
 */
function warriorplus_for_wc_woocommerce_missing_notice() {
	echo '<div class="error"><p><strong>' . 
		sprintf(
			/* translators: %s: WooCommerce download link */
			esc_html__('WarriorPlus for WC requires WooCommerce to be installed and active. You can download %s here.', 'warriorplus-for-wc'), 
			'<a href="https://woocommerce.com/" target="_blank">WooCommerce</a>'
		) . 
		'</strong></p></div>';
}

/**
 * Get the main plugin instance
 *
 * @return WarriorPlus_For_WC_Core
 */
function warriorplus_for_wc() {
	return WarriorPlus_For_WC_Core::get_instance();
} 
