<?php
/**
 * Admin class for WarriorPlus for WC
 *
 * @package WarriorPlus_For_WC
 * @since   1.0.0
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
	exit;
}

class WarriorPlus_For_WC_Admin {
	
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
		// Add WarriorPlus metadata display to order admin page
		add_action('add_meta_boxes', array($this, 'add_order_meta_boxes'));
		add_action('woocommerce_admin_order_data_after_billing_address', array($this, 'display_warriorplus_order_meta'));
		
		// Add WarriorPlus column to orders list
		add_filter('manage_edit-shop_order_columns', array($this, 'add_order_list_column'));
		add_action('manage_shop_order_posts_custom_column', array($this, 'populate_order_list_column'), 10, 2);
		
		// Make WarriorPlus column sortable and searchable
		add_filter('manage_edit-shop_order_sortable_columns', array($this, 'make_order_column_sortable'));
		add_action('pre_get_posts', array($this, 'handle_order_column_sorting'));
		add_filter('woocommerce_shop_order_search_fields', array($this, 'add_warriorplus_search_fields'));
		
		// Add dashboard widget
		add_action('wp_dashboard_setup', array($this, 'add_dashboard_widget'));
		
		// Add admin notices
		add_action('admin_notices', array($this, 'display_admin_notices'));
		
		// Add WarriorPlus user profile field (display and save)
		add_action('show_user_profile', array($this, 'render_user_profile_fields'));
		add_action('edit_user_profile', array($this, 'render_user_profile_fields'));
		add_action('personal_options_update', array($this, 'save_user_profile_fields'));
		add_action('edit_user_profile_update', array($this, 'save_user_profile_fields'));
	}
	
	/**
	 * Add WarriorPlus metadata display to order admin page
	 */
	public function add_order_meta_boxes() {
		add_meta_box(
			'warriorplus_order_meta',
			__('WarriorPlus Transaction Details', 'warriorplus-for-wc'),
			array($this, 'display_warriorplus_order_meta_box'),
			'shop_order',
			'side',
			'default'
		);
	}
	
	/**
	 * Display WarriorPlus metadata meta box on order admin page
	 *
	 * @param WP_Post $post Post object
	 */
	public function display_warriorplus_order_meta_box($post) {
		// Hook: Before WarriorPlus meta box display
		do_action('warriorplus_for_wc_before_meta_box_display', $post);
		
		$order = wc_get_order($post->ID);
		if (!$order) {
			echo '<p>' . esc_html__('Order not found.', 'warriorplus-for-wc') . '</p>';
			return;
		}
		
		$warriorplus_data = $order->get_meta('_warriorplus_data');
		$warriorplus_txn_id = $order->get_meta('_warriorplus_txn_id');
		$warriorplus_affiliate_id = $order->get_meta('_warriorplus_affiliate_id');
		
		if (empty($warriorplus_data) && empty($warriorplus_txn_id)) {
			echo '<p>' . esc_html__('No WarriorPlus transaction data found for this order.', 'warriorplus-for-wc') . '</p>';
			return;
		}
		
		echo '<div class="warriorplus-order-meta">';
		
		// Transaction ID
		if (!empty($warriorplus_txn_id)) {
			echo '<p><strong>' . esc_html__('Transaction ID:', 'warriorplus-for-wc') . '</strong><br>';
			echo '<code>' . esc_html($warriorplus_txn_id) . '</code></p>';
		}
		
		// Affiliate ID
		if (!empty($warriorplus_affiliate_id)) {
			echo '<p><strong>' . esc_html__('Affiliate ID:', 'warriorplus-for-wc') . '</strong><br>';
			echo '<code>' . esc_html($warriorplus_affiliate_id) . '</code></p>';
		}
		
		// WarriorPlus Data
		if (!empty($warriorplus_data) && is_array($warriorplus_data)) {
			echo '<div class="warriorplus-data-details">';
			echo '<h4>' . esc_html__('Transaction Details', 'warriorplus-for-wc') . '</h4>';
			
			$field_labels = array(
				'WP_ITEM_NUMBER' => __('WarriorPlus Product ID', 'warriorplus-for-wc'),
				'WP_BUYER_NAME' => __('Buyer Name', 'warriorplus-for-wc'),
				'WP_BUYER_EMAIL' => __('Buyer Email', 'warriorplus-for-wc'),
				'WP_SALE_AMOUNT' => __('Sale Amount', 'warriorplus-for-wc'),
				'WP_TXNID' => __('Transaction ID', 'warriorplus-for-wc'),
				'WP_ACTION' => __('Transaction Type', 'warriorplus-for-wc'),
				'WP_AFFID' => __('Affiliate ID', 'warriorplus-for-wc'),
				'WP_BUYER_ADDRESS1' => __('Address Line 1', 'warriorplus-for-wc'),
				'WP_BUYER_ADDRESS2' => __('Address Line 2', 'warriorplus-for-wc')
			);
			
			// Hook: Allow filtering of field labels
			$field_labels = apply_filters('warriorplus_for_wc_meta_box_field_labels', $field_labels);
			
			foreach ($field_labels as $key => $label) {
				if (!empty($warriorplus_data[$key])) {
					echo '<p><strong>' . esc_html($label) . ':</strong><br>';
					
					// Format specific fields
					if ($key === 'WP_SALE_AMOUNT') {
						echo '<span>$' . esc_html($warriorplus_data[$key]) . '</span>';
					} else {
						echo '<span>' . esc_html($warriorplus_data[$key]) . '</span>';
					}
					
					echo '</p>';
				}
			}
			
			// Show variation information if present
			if (!empty($warriorplus_data['variation_id'])) {
				echo '<p><strong>' . esc_html__('Product Variation:', 'warriorplus-for-wc') . '</strong><br>';
				$variation = wc_get_product($warriorplus_data['variation_id']);
				if ($variation) {
					echo '<span>' . esc_html($variation->get_name()) . ' (ID: ' . esc_html($warriorplus_data['variation_id']) . ')</span>';
				} else {
					echo '<span>' . esc_html__('Variation ID:', 'warriorplus-for-wc') . ' ' . esc_html($warriorplus_data['variation_id']) . '</span>';
				}
				echo '</p>';
			}
			
			echo '</div>';
		}
		
		// Show configured order status for this product's WarriorPlus transactions
		if (!empty($warriorplus_data['WP_ITEM_NUMBER'])) {
			$product_id = warriorplus_for_wc()->get_wc_product_by_warriorplus_id($warriorplus_data['WP_ITEM_NUMBER']);
			if ($product_id) {
				$configured_status = get_post_meta($product_id, '_warriorplus_order_status', true) ?: 'processing';
				echo '<div class="warriorplus-config-info" style="margin-top: 15px; padding: 10px; background: #f9f9f9; border-left: 4px solid #0073aa;">';
				echo '<h4>' . esc_html__('Product Configuration', 'warriorplus-for-wc') . '</h4>';
				echo '<p><strong>' . esc_html__('Order Status for New Transactions:', 'warriorplus-for-wc') . '</strong> ';
				echo '<span style="text-transform: capitalize;">' . esc_html($configured_status) . '</span></p>';
				echo '</div>';
			}
		}
		
		echo '</div>';
		
		// Add some basic styling
		echo '<style>
			.warriorplus-order-meta p { margin: 8px 0; }
			.warriorplus-order-meta code { background: #f1f1f1; padding: 2px 4px; border-radius: 3px; }
			.warriorplus-data-details { margin-top: 15px; }
			.warriorplus-data-details h4 { margin: 0 0 10px 0; color: #23282d; }
			.warriorplus-order-meta strong { color: #555; }
		</style>';
		
		// Hook: After WarriorPlus meta box display
		do_action('warriorplus_for_wc_after_meta_box_display', $post, $warriorplus_data);
	}
	
	/**
	 * Display WarriorPlus metadata inline on order admin page
	 *
	 * @param WC_Order|int $order Order object or ID
	 */
	public function display_warriorplus_order_meta($order) {
		// Hook: Before inline WarriorPlus meta display
		do_action('warriorplus_for_wc_before_inline_meta_display', $order);
		
		if (is_numeric($order)) {
			$order = wc_get_order($order);
		}
		
		if (!$order) {
			return;
		}
		
		$warriorplus_data = $order->get_meta('_warriorplus_data');
		$warriorplus_txn_id = $order->get_meta('_warriorplus_txn_id');
		
		if (empty($warriorplus_data) && empty($warriorplus_txn_id)) {
			return;
		}
		
		echo '<div class="address">';
		echo '<p><strong>' . esc_html__('WarriorPlus Transaction Details', 'warriorplus-for-wc') . '</strong></p>';
		
		if (!empty($warriorplus_txn_id)) {
			echo '<p><strong>' . esc_html__('Transaction ID:', 'warriorplus-for-wc') . '</strong> ' . esc_html($warriorplus_txn_id) . '</p>';
		}
		
		if (!empty($warriorplus_data['WP_SALE_AMOUNT'])) {
			echo '<p><strong>' . esc_html__('Sale Amount:', 'warriorplus-for-wc') . '</strong> $' . esc_html($warriorplus_data['WP_SALE_AMOUNT']) . '</p>';
		}
		
		echo '</div>';
		
		// Hook: After inline WarriorPlus meta display
		do_action('warriorplus_for_wc_after_inline_meta_display', $order, $warriorplus_data);
	}
	
	/**
	 * Add WarriorPlus column to orders list
	 *
	 * @param array $columns Existing columns
	 * @return array
	 */
	public function add_order_list_column($columns) {
		$columns['warriorplus_txn'] = __('WarriorPlus TXN', 'warriorplus-for-wc');
		return $columns;
	}
	
	/**
	 * Populate WarriorPlus column in orders list
	 *
	 * @param string $column Column name
	 * @param int $order_id Order ID
	 */
	public function populate_order_list_column($column, $order_id) {
		if ($column === 'warriorplus_txn') {
			$order = wc_get_order($order_id);
			if ($order) {
				$txn_id = $order->get_meta('_warriorplus_txn_id');
				if (!empty($txn_id)) {
					echo '<code>' . esc_html($txn_id) . '</code>';
				} else {
					echo '—';
				}
			}
		}
	}
	
	/**
	 * Make WarriorPlus column sortable
	 *
	 * @param array $columns Sortable columns
	 * @return array
	 */
	public function make_order_column_sortable($columns) {
		$columns['warriorplus_txn'] = 'warriorplus_txn';
		return $columns;
	}
	
	/**
	 * Handle WarriorPlus column sorting
	 *
	 * @param WP_Query $query Query object
	 */
	public function handle_order_column_sorting($query) {
		if (!is_admin() || !$query->is_main_query()) {
			return;
		}
		
		if ($query->get('orderby') === 'warriorplus_txn') {
			$query->set('meta_key', '_warriorplus_txn_id');
			$query->set('orderby', 'meta_value');
		}
	}
	
	/**
	 * Add WarriorPlus search fields
	 *
	 * @param array $search_fields Search fields
	 * @return array
	 */
	public function add_warriorplus_search_fields($search_fields) {
		$search_fields[] = '_warriorplus_txn_id';
		return $search_fields;
	}
	
	/**
	 * Add dashboard widget
	 */
	public function add_dashboard_widget() {
		wp_add_dashboard_widget(
			'warriorplus_for_wc_dashboard',
			__('WarriorPlus for WC - Recent Orders', 'warriorplus-for-wc'),
			array($this, 'display_dashboard_widget')
		);
	}
	
	/**
	 * Display dashboard widget content
	 */
	public function display_dashboard_widget() {
		// Hook: Before dashboard widget display
		do_action('warriorplus_for_wc_before_dashboard_widget');
		
		// Get recent WarriorPlus orders
		$orders = wc_get_orders(array(
			'meta_key' => '_warriorplus_txn_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_compare' => 'EXISTS',
			'limit' => 5,
			'orderby' => 'date',
			'order' => 'DESC'
		));
		
		if (empty($orders)) {
			echo '<p>' . esc_html__('No WarriorPlus orders found.', 'warriorplus-for-wc') . '</p>';
			return;
		}
		
		echo '<table class="widefat">';
		echo '<thead>';
		echo '<tr>';
		echo '<th>' . esc_html__('Order', 'warriorplus-for-wc') . '</th>';
		echo '<th>' . esc_html__('Customer', 'warriorplus-for-wc') . '</th>';
		echo '<th>' . esc_html__('Amount', 'warriorplus-for-wc') . '</th>';
		echo '<th>' . esc_html__('Status', 'warriorplus-for-wc') . '</th>';
		echo '</tr>';
		echo '</thead>';
		echo '<tbody>';
		
		foreach ($orders as $order) {
			$edit_url = admin_url('post.php?post=' . $order->get_id() . '&action=edit');
			echo '<tr>';
			echo '<td><a href="' . esc_url($edit_url) . '">#' . esc_html($order->get_order_number()) . '</a></td>';
			echo '<td>' . esc_html($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()) . '</td>';
			echo '<td>' . wp_kses_post($order->get_formatted_order_total()) . '</td>';
			echo '<td><span class="order-status order-status-' . esc_attr($order->get_status()) . '">' . esc_html(wc_get_order_status_name($order->get_status())) . '</span></td>';
			echo '</tr>';
		}
		
		echo '</tbody>';
		echo '</table>';
		
		echo '<p style="text-align: center; margin-top: 10px;">';
		echo '<a href="' . esc_url(admin_url('edit.php?post_type=shop_order&meta_key=_warriorplus_txn_id&meta_compare=EXISTS')) . '" class="button">';
		echo esc_html__('View All WarriorPlus Orders', 'warriorplus-for-wc');
		echo '</a>';
		echo '</p>';
		
		// Hook: After dashboard widget display
		do_action('warriorplus_for_wc_after_dashboard_widget', $orders);
	}
	
	/**
	 * Display admin notices
	 */
	public function display_admin_notices() {
		// Hook: Before admin notices display
		do_action('warriorplus_for_wc_before_admin_notices');
		
		// Check if we're on relevant admin pages
		$screen = get_current_screen();
		if (!$screen || !in_array($screen->id, array('edit-shop_order', 'shop_order', 'woocommerce_page_wc-settings'), true)) {
			return;
		}
		
		// Show notice if no WarriorPlus products are configured
		$products_with_warriorplus = wc_get_products(array(
			'meta_key' => '_warriorplus_product_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_compare' => 'EXISTS',
			'limit' => 1
		));
		
		if (empty($products_with_warriorplus)) {
			echo '<div class="notice notice-info is-dismissible">';
			echo '<p><strong>' . esc_html__('WarriorPlus for WC:', 'warriorplus-for-wc') . '</strong> ';
			echo esc_html__('No products have been configured with WarriorPlus Product IDs yet. ', 'warriorplus-for-wc');
			echo '<a href="' . esc_url(admin_url('edit.php?post_type=product')) . '">' . esc_html__('Configure your products', 'warriorplus-for-wc') . '</a>';
			echo esc_html__(' to start receiving WarriorPlus payments.', 'warriorplus-for-wc');
			echo '</p>';
			echo '</div>';
		}
		
		// Hook: After admin notices display
		do_action('warriorplus_for_wc_after_admin_notices');
	}

	/**
	 * Render WarriorPlus fields on user profile
	 *
	 * @param WP_User $user User object
	 */
	public function render_user_profile_fields($user) {
		$referred = get_user_meta($user->ID, '_warriorplus_referred', true);
		$checked_attr = checked($referred, '1', false);

		// Add nonce field for CSRF protection
		wp_nonce_field('warriorplus_save_user_profile_' . $user->ID, 'warriorplus_user_profile_nonce');

		echo '<h2>' . esc_html__('WarriorPlus', 'warriorplus-for-wc') . '</h2>';
		echo '<table class="form-table">';
		echo '<tr>';
		echo '<th><label for="warriorplus_referred">' . esc_html__('Referred via WarriorPlus', 'warriorplus-for-wc') . '</label></th>';
		echo '<td>';
		echo '<label for="warriorplus_referred">';
		echo '<input name="warriorplus_referred" type="checkbox" id="warriorplus_referred" value="1" ' . $checked_attr . ' /> ';
		echo esc_html__('Mark this user as referred/created via WarriorPlus', 'warriorplus-for-wc');
		echo '</label>';
		echo '<p class="description">' . esc_html__('Used for identifying users that came from WarriorPlus transactions.', 'warriorplus-for-wc') . '</p>';
		echo '</td>';
		echo '</tr>';
		echo '</table>';
	}

	/**
	 * Save WarriorPlus fields from user profile
	 *
	 * @param int $user_id User ID
	 */
	public function save_user_profile_fields($user_id) {
		// Verify nonce for CSRF protection
		if (!isset($_POST['warriorplus_user_profile_nonce']) ||
			!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['warriorplus_user_profile_nonce'])), 'warriorplus_save_user_profile_' . $user_id)) {
			return false;
		}

		if (!current_user_can('edit_user', $user_id)) {
			return false;
		}

		$referred = isset($_POST['warriorplus_referred']) ? '1' : '0';
		update_user_meta($user_id, '_warriorplus_referred', $referred);
	}
} 