<?php
/**
 * Notification log screen for WarriorPlus for WC
 *
 * @package WarriorPlus_For_WC
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
	exit;
}

class WarriorPlus_For_WC_Log_Screen {
	
	const PAGE = 'warriorplus-ipn-log';
	const CAPABILITY = 'manage_woocommerce';
	
	/**
	 * Notification log
	 *
	 * @var WarriorPlus_For_WC_Log
	 */
	private $log;
	
	/**
	 * IPN instance
	 *
	 * @var WarriorPlus_For_WC_IPN
	 */
	private $ipn;
	
	/**
	 * Constructor
	 *
	 * @param WarriorPlus_For_WC_Log $log Notification log
	 * @param WarriorPlus_For_WC_IPN $ipn IPN instance
	 */
	public function __construct($log, $ipn) {
		$this->log = $log;
		$this->ipn = $ipn;
		
		add_action('admin_menu', array($this, 'add_menu'), 60);
		add_action('admin_post_warriorplus_log_retry', array($this, 'handle_retry'));
		add_action('admin_post_warriorplus_log_close', array($this, 'handle_close'));
		add_action('warriorplus_for_wc_before_dashboard_widget', array($this, 'display_dashboard_warning'));
	}
	
	/**
	 * Address of the screen
	 *
	 * @param array $args Extra query arguments
	 * @return string
	 */
	public static function get_url($args = array()) {
		return add_query_arg(array('page' => self::PAGE) + $args, admin_url('admin.php'));
	}
	
	/**
	 * Add the screen to the WooCommerce menu, with the number of failed notifications
	 */
	public function add_menu() {
		if (!current_user_can(self::CAPABILITY)) {
			return;
		}
		
		$title = __('WarriorPlus log', 'warriorplus-for-wc');
		$failed = $this->log->count_failed();
		$bubble = $failed ? sprintf(' <span class="awaiting-mod update-plugins count-%d"><span class="processing-count">%s</span></span>', $failed, esc_html(number_format_i18n($failed))) : '';
		
		add_submenu_page('woocommerce', $title, esc_html($title) . $bubble, self::CAPABILITY, self::PAGE, array($this, 'render'));
	}
	
	/**
	 * Warn about failed notifications in the dashboard widget
	 */
	public function display_dashboard_warning() {
		$failed = current_user_can(self::CAPABILITY) ? $this->log->count_failed() : 0;
		
		if ($failed) {
			echo '<p><strong>' . esc_html(sprintf(
				/* translators: %s: number of notifications */
				_n('%s WarriorPlus notification failed.', '%s WarriorPlus notifications failed.', $failed, 'warriorplus-for-wc'),
				number_format_i18n($failed)
			)) . '</strong> <a href="' . esc_url(self::get_url(array('status' => WarriorPlus_For_WC_Log::FAILED))) . '">' . esc_html__('Open the log', 'warriorplus-for-wc') . '</a></p>';
		}
	}
	
	/**
	 * Retry a failed notification
	 */
	public function handle_retry() {
		$log_id = $this->check_request('retry');
		$result = $this->ipn->retry($log_id);
		
		if (!is_wp_error($result)) {
			$entry = $this->log->get($log_id);
			$this->go_back('success', __('The retry worked.', 'warriorplus-for-wc') . ($entry ? ' ' . $entry->message : ''));
		}
		
		$this->go_back('error', __('The retry did not work.', 'warriorplus-for-wc') . ' ' . $result->get_error_message());
	}
	
	/**
	 * Mark a failed notification as solved
	 */
	public function handle_close() {
		$log_id = $this->check_request('close');
		$entry = $this->log->get($log_id);
		
		if (!$entry || $entry->status !== WarriorPlus_For_WC_Log::FAILED) {
			$this->go_back('error', __('This notification is no longer marked as failed.', 'warriorplus-for-wc'));
		}
		
		$this->log->close($log_id, sprintf(
			/* translators: %s: reason of the failure */
			__('Marked as solved by hand. It had failed: %s', 'warriorplus-for-wc'),
			$entry->message
		));
		$this->go_back('success', __('The notification is marked as solved. The customer\'s details were removed from the log.', 'warriorplus-for-wc'));
	}
	
	/**
	 * Render the screen
	 */
	public function render() {
		if (!current_user_can(self::CAPABILITY)) {
			return;
		}
		
		require_once plugin_dir_path(__FILE__) . 'class-warriorplus-for-wc-log-table.php';
		
		$this->log->fail_interrupted();
		$table = new WarriorPlus_For_WC_Log_Table($this->log);
		$table->prepare_items();
		
		echo '<div class="wrap warriorplus-log">';
		echo '<style>
			.warriorplus-log .column-result { width: 34%; }
			.warriorplus-log td p { margin: 6px 0 0; }
			.warriorplus-log td { overflow-wrap: anywhere; }
			.warriorplus-log .warriorplus-buttons { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 8px; }
			.warriorplus-status { display: inline-block; padding: 2px 8px; border-radius: 3px; background: #e5e5e5; color: #2c3338; font-weight: 600; }
			.warriorplus-status-failed { background: #facfd2; color: #8a2424; }
			.warriorplus-status-success { background: #c6e1c6; color: #2c4700; }
		</style>';
		echo '<h1>' . esc_html__('WarriorPlus log', 'warriorplus-for-wc') . '</h1>';
		
		$this->render_notices();
		
		echo '<p>' . esc_html(sprintf(
			/* translators: %s: number of days */
			__('Every notification WarriorPlus sends about a sale, refund or subscription is listed here for %s days. If one failed, solve the cause and press Retry. A retry never makes a second order for the same transaction ID. If you have already made the order by hand, press "Mark as solved" instead.', 'warriorplus-for-wc'),
			number_format_i18n($this->log->get_retention_days())
		)) . '</p>';
		
		$table->views();
		$table->display();
		echo '</div>';
	}
	
	/**
	 * Notices above the list
	 */
	private function render_notices() {
		$notice = get_transient($this->get_notice_key());
		
		if (is_array($notice)) {
			delete_transient($this->get_notice_key());
			$this->render_notice($notice['type'], $notice['message']);
		}
		
		if (!$this->log->is_installed()) {
			$this->render_notice('error', __('The table for the log could not be created, so nothing is logged. Orders are still processed. Ask your host whether the database user may create tables.', 'warriorplus-for-wc'));
		}
		
		if (!$this->log->is_verified_source()) {
			$this->render_notice('warning', __('No security key is set, so anyone can send notifications to this site and they end up in this log as "not verified". Set the key under WooCommerce → Settings → WarriorPlus for WC.', 'warriorplus-for-wc'));
		}
		
		$refused = $this->log->get_last_refused();
		
		if ($refused > time() - WEEK_IN_SECONDS) {
			$this->render_notice('warning', sprintf(
				/* translators: %s: date and time */
				__('A notification with a wrong or missing security key was refused, most recently around %s. Such notifications are not stored. If you miss a sale, check that the security key in the settings is the same as in WarriorPlus.', 'warriorplus-for-wc'),
				get_date_from_gmt(gmdate('Y-m-d H:i:s', $refused), get_option('date_format') . ' ' . get_option('time_format'))
			));
		}
	}
	
	/**
	 * Render one notice
	 *
	 * @param string $type success, warning or error
	 * @param string $message Text
	 */
	private function render_notice($type, $message) {
		echo '<div class="notice notice-' . esc_attr($type) . '"><p>' . esc_html($message) . '</p></div>';
	}
	
	/**
	 * Check that the user may do this and meant to do it
	 *
	 * @param string $action retry or close
	 * @return int Log entry ID
	 */
	private function check_request($action) {
		$log_id = isset($_POST['entry']) ? absint($_POST['entry']) : 0;
		
		check_admin_referer('warriorplus_log_' . $action . '_' . $log_id);
		
		if (!current_user_can(self::CAPABILITY)) {
			wp_die(esc_html__('You are not allowed to do this.', 'warriorplus-for-wc'), '', array('response' => 403));
		}
		
		return $log_id;
	}
	
	/**
	 * Return to the screen with a message
	 *
	 * @param string $type success or error
	 * @param string $message Text
	 */
	private function go_back($type, $message) {
		set_transient($this->get_notice_key(), array('type' => $type, 'message' => $message), MINUTE_IN_SECONDS);
		wp_safe_redirect(self::get_url());
		exit;
	}
	
	/**
	 * Name of the transient with this user's message
	 *
	 * @return string
	 */
	private function get_notice_key() {
		return 'warriorplus_log_notice_' . get_current_user_id();
	}
}
