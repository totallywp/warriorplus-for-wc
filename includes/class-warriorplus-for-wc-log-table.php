<?php
/**
 * List of notifications for the log screen
 *
 * @package WarriorPlus_For_WC
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
	exit;
}

if (!class_exists('WP_List_Table')) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class WarriorPlus_For_WC_Log_Table extends WP_List_Table {
	
	/**
	 * Notification log
	 *
	 * @var WarriorPlus_For_WC_Log
	 */
	private $log;
	
	/**
	 * Entries per status
	 *
	 * @var array
	 */
	private $counts;
	
	/**
	 * Constructor
	 *
	 * @param WarriorPlus_For_WC_Log $log Notification log
	 */
	public function __construct($log) {
		$this->log = $log;
		$this->counts = $log->count_by_status();
		
		parent::__construct(array(
			'singular' => 'warriorplus-notification',
			'plural' => 'warriorplus-notifications',
			'ajax' => false
		));
	}
	
	/**
	 * Names of the statuses
	 *
	 * @return array
	 */
	private function get_status_labels() {
		return array(
			WarriorPlus_For_WC_Log::FAILED => __('Failed', 'warriorplus-for-wc'),
			WarriorPlus_For_WC_Log::SUCCESS => __('Succeeded', 'warriorplus-for-wc'),
			WarriorPlus_For_WC_Log::CLOSED => __('Closed', 'warriorplus-for-wc'),
			WarriorPlus_For_WC_Log::PROCESSING => __('In progress', 'warriorplus-for-wc')
		);
	}
	
	/**
	 * The status the list is limited to
	 *
	 * @return string
	 */
	private function get_current_status() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only filters a list
		$status = isset($_GET['status']) ? sanitize_key(wp_unslash($_GET['status'])) : '';
		return array_key_exists($status, $this->get_status_labels()) ? $status : '';
	}
	
	/**
	 * Columns
	 *
	 * @return array
	 */
	public function get_columns() {
		return array(
			'result' => __('Result', 'warriorplus-for-wc'),
			'received' => __('Received', 'warriorplus-for-wc'),
			'type' => __('Type', 'warriorplus-for-wc'),
			'txn' => __('Transaction ID', 'warriorplus-for-wc'),
			'item' => __('WarriorPlus Product ID', 'warriorplus-for-wc'),
			'customer' => __('Customer', 'warriorplus-for-wc'),
			'order' => __('Order', 'warriorplus-for-wc')
		);
	}
	
	/**
	 * Load the entries
	 */
	public function prepare_items() {
		$per_page = 20;
		$status = $this->get_current_status();
		
		$this->_column_headers = array($this->get_columns(), array(), array(), 'result');
		$this->set_pagination_args(array(
			'total_items' => $status !== '' ? $this->counts[$status] : array_sum($this->counts),
			'per_page' => $per_page
		));
		$this->items = $this->log->get_entries($status, $per_page, ($this->get_pagenum() - 1) * $per_page);
	}
	
	/**
	 * Links to filter by status
	 *
	 * @return array
	 */
	protected function get_views() {
		$current = $this->get_current_status();
		$labels = array('' => __('All', 'warriorplus-for-wc')) + $this->get_status_labels();
		$views = array();
		
		foreach ($labels as $status => $label) {
			$count = $status === '' ? array_sum($this->counts) : $this->counts[$status];
			
			if ($status !== '' && $status !== $current && !$count) {
				continue;
			}
			
			$views[$status === '' ? 'all' : $status] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%s)</span></a>',
				esc_url(WarriorPlus_For_WC_Log_Screen::get_url($status !== '' ? array('status' => $status) : array())),
				$status === $current ? ' class="current" aria-current="page"' : '',
				esc_html($label),
				esc_html(number_format_i18n($count))
			);
		}
		
		return $views;
	}
	
	/**
	 * Text for an empty list
	 */
	public function no_items() {
		esc_html_e('No notifications here.', 'warriorplus-for-wc');
	}
	
	/**
	 * Result, reason and buttons
	 *
	 * @param object $entry Log entry
	 */
	public function column_result($entry) {
		$labels = $this->get_status_labels();
		
		printf(
			'<span class="warriorplus-status warriorplus-status-%s">%s</span>',
			esc_attr($entry->status),
			esc_html(isset($labels[$entry->status]) ? $labels[$entry->status] : $entry->status)
		);
		
		if ($entry->message !== '') {
			echo '<p>' . esc_html($entry->message) . '</p>';
		}
		
		if ($entry->attempts > 1) {
			echo '<p class="description">' . esc_html(sprintf(
				/* translators: %s: number of attempts */
				__('Attempts: %s', 'warriorplus-for-wc'),
				number_format_i18n($entry->attempts)
			)) . '</p>';
		}
		
		if ($entry->status !== WarriorPlus_For_WC_Log::FAILED) {
			return;
		}
		
		$refusal = $this->log->get_retry_refusal($entry);
		
		if ($refusal !== '') {
			echo '<p class="description">' . esc_html__('Cannot be retried:', 'warriorplus-for-wc') . ' ' . esc_html($refusal) . '</p>';
		}
		
		echo '<div class="warriorplus-buttons">';
		if ($refusal === '') {
			$this->button($entry, 'retry', __('Retry', 'warriorplus-for-wc'), 'button button-primary');
		}
		$this->button($entry, 'close', __('Mark as solved', 'warriorplus-for-wc'), 'button');
		echo '</div>';
	}
	
	/**
	 * A button with its own small form, so that nothing changes by following a link
	 *
	 * @param object $entry Log entry
	 * @param string $action retry or close
	 * @param string $label Button text
	 * @param string $class CSS class
	 */
	private function button($entry, $action, $label, $class) {
		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr('warriorplus_log_' . $action) . '">';
		echo '<input type="hidden" name="entry" value="' . esc_attr($entry->id) . '">';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce('warriorplus_log_' . $action . '_' . $entry->id)) . '">';
		echo '<button type="submit" class="' . esc_attr($class) . '" aria-label="' . esc_attr($label . ': ' . $entry->txn_id) . '">' . esc_html($label) . '</button>';
		echo '</form>';
	}
	
	/**
	 * Date and time in the site's time zone
	 *
	 * @param object $entry Log entry
	 * @return string
	 */
	public function column_received($entry) {
		return esc_html(get_date_from_gmt($entry->received_at, get_option('date_format') . ' ' . get_option('time_format')));
	}
	
	/**
	 * Type of notification
	 *
	 * @param object $entry Log entry
	 * @return string
	 */
	public function column_type($entry) {
		$labels = array(
			'sale' => __('Sale', 'warriorplus-for-wc'),
			'refund' => __('Refund', 'warriorplus-for-wc'),
			'RFND' => __('Refund', 'warriorplus-for-wc'),
			'subscr_refunded' => __('Subscription payment refunded', 'warriorplus-for-wc'),
			'CANCEL-REBILL' => __('Subscription cancelled', 'warriorplus-for-wc'),
			'subscr_cancelled' => __('Subscription cancelled', 'warriorplus-for-wc'),
			'UNCANCEL-REBILL' => __('Subscription reactivated', 'warriorplus-for-wc'),
			'subscr_reactivated' => __('Subscription reactivated', 'warriorplus-for-wc'),
			'subscr_created' => __('Subscription started', 'warriorplus-for-wc'),
			'subscr_completed' => __('Subscription payment', 'warriorplus-for-wc'),
			'subscr_failed_invalid' => __('Subscription payment failed', 'warriorplus-for-wc'),
			'subscr_failed_declined' => __('Subscription payment failed', 'warriorplus-for-wc'),
			'subscr_suspended' => __('Subscription suspended', 'warriorplus-for-wc'),
			'subscr_ended' => __('Subscription ended', 'warriorplus-for-wc'),
			'dispute' => __('Dispute', 'warriorplus-for-wc')
		);
		$type = isset($labels[$entry->type]) ? $labels[$entry->type] : $entry->type;
		$html = $type !== '' ? esc_html($type) : '—';
		
		if (!$entry->verified) {
			$html .= '<br><span class="description">' . esc_html__('not verified', 'warriorplus-for-wc') . '</span>';
		}
		
		return $html;
	}
	
	/**
	 * Transaction ID
	 *
	 * @param object $entry Log entry
	 * @return string
	 */
	public function column_txn($entry) {
		return $entry->txn_id !== '' ? '<code>' . esc_html($entry->txn_id) . '</code>' : '—';
	}
	
	/**
	 * WarriorPlus Product ID
	 *
	 * @param object $entry Log entry
	 * @return string
	 */
	public function column_item($entry) {
		return $entry->item_number !== '' ? esc_html($entry->item_number) : '—';
	}
	
	/**
	 * Customer, known only while the notification is unsolved
	 *
	 * @param object $entry Log entry
	 * @return string
	 */
	public function column_customer($entry) {
		return $entry->buyer_email !== '' ? esc_html($entry->buyer_email) : '—';
	}
	
	/**
	 * Link to the order
	 *
	 * @param object $entry Log entry
	 * @return string
	 */
	public function column_order($entry) {
		$order = $entry->order_id ? wc_get_order($entry->order_id) : false;
		
		if (!$order) {
			return '—';
		}
		
		// get_edit_order_url() exists since WooCommerce 3.3
		$url = is_callable(array($order, 'get_edit_order_url')) ? $order->get_edit_order_url() : admin_url('post.php?post=' . $order->get_id() . '&action=edit');
		
		return '<a href="' . esc_url($url) . '">#' . esc_html($order->get_order_number()) . '</a>';
	}
}
