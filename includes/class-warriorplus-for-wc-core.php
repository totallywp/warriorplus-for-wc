<?php
/**
 * Core plugin class for WarriorPlus for WC
 *
 * @package WarriorPlus_For_WC
 * @since   1.0.0
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
	exit;
}

class WarriorPlus_For_WC_Core {
	
	/**
	 * Plugin instance
	 *
	 * @var WarriorPlus_For_WC_Core
	 */
	private static $instance = null;
	
	/**
	 * Settings instance
	 *
	 * @var WarriorPlus_For_WC_Settings
	 */
	public $settings;
	
	/**
	 * Product instance
	 *
	 * @var WarriorPlus_For_WC_Product
	 */
	public $product;
	
	/**
	 * IPN instance
	 *
	 * @var WarriorPlus_For_WC_IPN
	 */
	public $ipn;
	
	/**
	 * Order instance
	 *
	 * @var WarriorPlus_For_WC_Order
	 */
	public $order;
	
	/**
	 * Subscriptions instance
	 *
	 * @var WarriorPlus_For_WC_Subscriptions
	 */
	public $subscriptions;
	
	/**
	 * User instance
	 *
	 * @var WarriorPlus_For_WC_User
	 */
	public $user;
	
	/**
	 * Admin instance
	 *
	 * @var WarriorPlus_For_WC_Admin
	 */
	public $admin;
	
	/**
	 * Notification log
	 *
	 * @var WarriorPlus_For_WC_Log
	 */
	public $log;
	
	/**
	 * Notification log screen
	 *
	 * @var WarriorPlus_For_WC_Log_Screen
	 */
	public $log_screen;
	
	/**
	 * Constructor
	 */
	public function __construct() {
		// Hook: Before plugin initialization
		do_action('warriorplus_for_wc_before_init');
		
		$this->init_classes();
		$this->init_hooks();
		
		// Hook: After plugin initialization
		do_action('warriorplus_for_wc_after_init', $this);
	}
	
	/**
	 * Get plugin instance
	 *
	 * @return WarriorPlus_For_WC_Core
	 */
	public static function get_instance() {
		if (null === self::$instance) {
			// Hook: Before plugin instance creation
			do_action('warriorplus_for_wc_before_instance_creation');
			
			self::$instance = new self();
			
			// Hook: After plugin instance creation
			do_action('warriorplus_for_wc_after_instance_creation', self::$instance);
		}
		
		return self::$instance;
	}
	
	/**
	 * Initialize plugin classes
	 */
	private function init_classes() {
		// Load dependencies
		$this->load_dependencies();
		
		// Initialize classes
		$this->settings = new WarriorPlus_For_WC_Settings();
		$this->product = new WarriorPlus_For_WC_Product();
		$this->user = new WarriorPlus_For_WC_User();
		$this->order = new WarriorPlus_For_WC_Order($this->user);
		$this->subscriptions = new WarriorPlus_For_WC_Subscriptions($this->order);
		$this->log = new WarriorPlus_For_WC_Log($this->settings);
		$this->ipn = new WarriorPlus_For_WC_IPN($this->order, $this->user, $this->log, $this->subscriptions);
		$this->admin = new WarriorPlus_For_WC_Admin();
		$this->log_screen = new WarriorPlus_For_WC_Log_Screen($this->log, $this->ipn);
	}
	
	/**
	 * Load class dependencies
	 */
	private function load_dependencies() {
		require_once plugin_dir_path(__FILE__) . 'class-warriorplus-for-wc-settings.php';
		require_once plugin_dir_path(__FILE__) . 'class-warriorplus-for-wc-product.php';
		require_once plugin_dir_path(__FILE__) . 'class-warriorplus-for-wc-user.php';
		require_once plugin_dir_path(__FILE__) . 'class-warriorplus-for-wc-order.php';
		require_once plugin_dir_path(__FILE__) . 'class-warriorplus-for-wc-subscriptions.php';
		require_once plugin_dir_path(__FILE__) . 'class-warriorplus-for-wc-log.php';
		require_once plugin_dir_path(__FILE__) . 'class-warriorplus-for-wc-ipn.php';
		require_once plugin_dir_path(__FILE__) . 'class-warriorplus-for-wc-admin.php';
		require_once plugin_dir_path(__FILE__) . 'class-warriorplus-for-wc-log-screen.php';
	}
	
	/**
	 * Initialize hooks
	 */
	private function init_hooks() {
		// Register IPN endpoint
		add_action('init', array($this, 'add_endpoints'));
		add_filter('query_vars', array($this, 'add_query_vars'));
		add_action('parse_request', array($this, 'parse_request'));
	}
	
	/**
	 * Add endpoints for IPN
	 */
	public function add_endpoints() {
		// Use centralized rewrite rules function (defined in main plugin file)
		// flush_rewrite_rules() is called on plugin activation only
		warriorplus_for_wc_register_rewrite_rules();
	}
	
	/**
	 * Add query vars
	 *
	 * @param array $vars Query vars
	 * @return array
	 */
	public function add_query_vars($vars) {
		$vars[] = 'warriorplus-ipn';
		$vars[] = 'warriorplus-variation';
		return $vars;
	}
	
	/**
	 * Parse request and process IPN
	 *
	 * @param WP $wp WordPress object
	 */
	public function parse_request($wp) {
		if (array_key_exists('warriorplus-ipn', $wp->query_vars)) {
			$product_id = absint($wp->query_vars['warriorplus-ipn']);

			// Validate product_id is a positive integer
			if ($product_id < 1) {
				wp_die('Invalid product ID', 'Invalid product ID', array('response' => 400));
			}

			$variation_id = isset($wp->query_vars['warriorplus-variation']) ? absint($wp->query_vars['warriorplus-variation']) : null;
			// Ensure variation_id is null if it was 0 (invalid)
			$variation_id = $variation_id > 0 ? $variation_id : null;

			$this->ipn->process_ipn($product_id, $variation_id);
			exit;
		}
	}
	
	/**
	 * Get WooCommerce product by WarriorPlus product ID
	 *
	 * @param string $warriorplus_product_id WarriorPlus product ID
	 * @return int|false
	 */
	public function get_wc_product_by_warriorplus_id($warriorplus_product_id) {
		// Hook: Before product lookup
		do_action('warriorplus_for_wc_before_product_lookup', $warriorplus_product_id);
		
		// Hook: Allow filtering of WarriorPlus product ID for lookup
		$warriorplus_product_id = apply_filters('warriorplus_for_wc_lookup_product_id', $warriorplus_product_id);
		
		// Lookup WooCommerce product by WarriorPlus product ID - limited to 1 result for performance
		$products = wc_get_products(array(
			'meta_key' => '_warriorplus_product_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value' => $warriorplus_product_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'limit' => 1
		));
		
		if (empty($products)) {
			// Hook: Product not found
			do_action('warriorplus_for_wc_product_not_found', $warriorplus_product_id);
			
			// Hook: Allow custom product lookup fallback
			$fallback_product_id = apply_filters('warriorplus_for_wc_product_lookup_fallback', false, $warriorplus_product_id);
			
			return $fallback_product_id;
		}
		
		$product = reset($products);
		$product_id = $product->get_id();
		
		// Hook: Product found
		do_action('warriorplus_for_wc_product_found', $product_id, $warriorplus_product_id, $product);
		
		// Hook: Allow filtering of found product ID
		$product_id = apply_filters('warriorplus_for_wc_found_product_id', $product_id, $warriorplus_product_id, $product);
		
		return $product_id;
	}
} 