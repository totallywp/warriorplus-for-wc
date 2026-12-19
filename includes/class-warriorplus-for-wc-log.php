<?php
/**
 * Notification log for WarriorPlus for WC
 *
 * Keeps one row per notification that passed the security key check. The
 * customer's details are kept only while a notification is unsolved, because
 * a retry needs them. They are removed as soon as it succeeds or is closed.
 *
 * @package WarriorPlus_For_WC
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
	exit;
}

class WarriorPlus_For_WC_Log {
	
	const PROCESSING = 'processing';
	const SUCCESS = 'success';
	const FAILED = 'failed';
	const CLOSED = 'closed';
	
	const DB_VERSION = '1';
	const DB_VERSION_OPTION = 'warriorplus_for_wc_log_db_version';
	const REFUSED_OPTION = 'warriorplus_for_wc_log_last_refused';
	const CLEANUP_HOOK = 'warriorplus_for_wc_log_cleanup';
	
	/**
	 * Without a security key anyone can send notifications, so only the newest are kept
	 */
	const MAX_UNVERIFIED = 500;
	
	/**
	 * Seconds after which a notification that is still "processing" counts as failed
	 */
	const STALE_AFTER = 900;
	
	/**
	 * Settings instance
	 *
	 * @var WarriorPlus_For_WC_Settings
	 */
	private $settings;
	
	/**
	 * The entry this request is working on, 0 when its result is known
	 *
	 * @var int
	 */
	private $open_id = 0;
	
	/**
	 * Whether the shutdown handler is registered
	 *
	 * @var bool
	 */
	private $watching = false;
	
	/**
	 * Constructor
	 *
	 * @param WarriorPlus_For_WC_Settings $settings Settings instance
	 */
	public function __construct($settings) {
		$this->settings = $settings;
		
		// On every request, so that an update needs no reactivation
		add_action('init', array($this, 'install'), 0);
		add_action(self::CLEANUP_HOOK, array($this, 'cleanup'));
		add_filter('wp_privacy_personal_data_exporters', array($this, 'register_exporter'));
		add_filter('wp_privacy_personal_data_erasers', array($this, 'register_eraser'));
	}
	
	/**
	 * Table name
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'warriorplus_ipn_log';
	}
	
	/**
	 * Create or update the table and schedule the daily clean-up
	 */
	public function install() {
		global $wpdb;
		
		if (!wp_next_scheduled(self::CLEANUP_HOOK)) {
			wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::CLEANUP_HOOK);
		}
		
		if ($this->is_installed() || get_transient('warriorplus_for_wc_log_install_failed')) {
			return;
		}
		
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		
		$table = self::table();
		$suppress = $wpdb->suppress_errors(true);
		
		dbDelta("CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			received_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			status varchar(20) NOT NULL,
			verified tinyint(1) NOT NULL DEFAULT 0,
			type varchar(50) NOT NULL DEFAULT '',
			txn_id varchar(191) NOT NULL DEFAULT '',
			item_number varchar(191) NOT NULL DEFAULT '',
			product_id bigint(20) unsigned NOT NULL DEFAULT 0,
			variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			attempts smallint(5) unsigned NOT NULL DEFAULT 1,
			message varchar(500) NOT NULL DEFAULT '',
			buyer_email varchar(191) NOT NULL DEFAULT '',
			payload longtext NULL,
			PRIMARY KEY  (id),
			KEY received_at (received_at),
			KEY status (status),
			KEY txn_id (txn_id),
			KEY buyer_email (buyer_email)
		) " . $wpdb->get_charset_collate() . ';');
		
		$exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table;
		$wpdb->suppress_errors($suppress);
		
		if ($exists) {
			update_option(self::DB_VERSION_OPTION, self::DB_VERSION);
		} else {
			// Orders still work without the log; don't try this again on every request
			set_transient('warriorplus_for_wc_log_install_failed', 1, HOUR_IN_SECONDS);
		}
	}
	
	/**
	 * Whether the table is there
	 *
	 * @return bool
	 */
	public function is_installed() {
		return get_option(self::DB_VERSION_OPTION) === self::DB_VERSION;
	}
	
	/**
	 * Days an entry is kept
	 *
	 * @return int
	 */
	public function get_retention_days() {
		return max(1, (int) apply_filters('warriorplus_for_wc_log_retention_days', 90));
	}
	
	/**
	 * Whether notifications are checked against a security key
	 *
	 * @return bool
	 */
	public function is_verified_source() {
		return $this->settings->get_security_key() !== '';
	}
	
	/**
	 * Log a notification that is about to be processed
	 *
	 * @param array $post_data Notification data, slashed like $_POST
	 * @param int $product_id Product ID from URL
	 * @param int|null $variation_id Variation ID from URL (optional)
	 * @return int Log entry ID, 0 if it could not be written
	 */
	public function start($post_data, $product_id, $variation_id = null) {
		global $wpdb;
		
		if (!$this->is_installed()) {
			return 0;
		}
		
		$payload = $this->pick_fields($post_data);
		$verified = $this->is_verified_source();
		$now = current_time('mysql', true);
		
		// Never let the log get in the way of an order, nor let WordPress write
		// a failing query (with the customer's details in it) to the debug log
		$suppress = $wpdb->suppress_errors(true);
		$written = $wpdb->insert(self::table(), array(
			'received_at' => $now,
			'updated_at' => $now,
			'status' => self::PROCESSING,
			'verified' => $verified ? 1 : 0,
			'type' => $this->shorten($payload, 'WP_ACTION', 50),
			'txn_id' => mb_substr($this->get_subject_id($payload), 0, 191),
			'item_number' => $this->shorten($payload, 'WP_ITEM_NUMBER', 191),
			'product_id' => absint($product_id),
			'variation_id' => absint($variation_id),
			'buyer_email' => $this->shorten($payload, 'WP_BUYER_EMAIL', 191),
			'payload' => wp_json_encode($payload)
		));
		$log_id = $written ? (int) $wpdb->insert_id : 0;
		
		if ($log_id && !$verified) {
			$this->trim_unverified();
		}
		
		$wpdb->suppress_errors($suppress);
		$this->watch($log_id);
		
		return $log_id;
	}
	
	/**
	 * Mark a failed entry as being processed again
	 *
	 * @param int $log_id Log entry ID
	 */
	public function restart($log_id) {
		global $wpdb;
		
		$wpdb->query($wpdb->prepare(
			'UPDATE ' . self::table() . " SET status = %s, attempts = attempts + 1, message = '', updated_at = %s WHERE id = %d",
			self::PROCESSING,
			current_time('mysql', true),
			$log_id
		));
		$this->watch($log_id);
	}
	
	/**
	 * Log a failure
	 *
	 * @param int $log_id Log entry ID
	 * @param string $message Reason
	 * @param int $order_id Order involved, if any
	 */
	public function fail($log_id, $message, $order_id = 0) {
		$message = trim(wp_strip_all_tags((string) $message));
		
		// The reason outlives the customer's details, so it must not repeat the address
		$message = preg_replace('/[^\s@<>"\']+@[^\s@<>"\']+/', '[email]', $message);
		
		$this->update($log_id, array(
			'status' => self::FAILED,
			'message' => $message !== '' ? $message : __('Processing failed, and no reason was given.', 'warriorplus-for-wc'),
			'order_id' => (int) $order_id
		));
	}
	
	/**
	 * Log a success and forget the customer's details
	 *
	 * @param int $log_id Log entry ID
	 * @param string $message Remark, if any
	 * @param int $order_id Order ID
	 */
	public function succeed($log_id, $message, $order_id) {
		$entry = $this->get($log_id);
		
		$this->update($log_id, array(
			'status' => self::SUCCESS,
			'message' => $message,
			'order_id' => (int) $order_id,
			'buyer_email' => '',
			'payload' => null
		));
		
		if ($entry) {
			$this->close_solved_by($entry, (int) $order_id);
		}
	}
	
	/**
	 * Close an entry that needs no more attention and forget the customer's details
	 *
	 * @param int $log_id Log entry ID
	 * @param string $message Why it was closed
	 * @param int|null $order_id Order that solved it, if any
	 */
	public function close($log_id, $message, $order_id = null) {
		$data = array(
			'status' => self::CLOSED,
			'message' => $message,
			'buyer_email' => '',
			'payload' => null
		);
		
		if ($order_id) {
			$data['order_id'] = $order_id;
		}
		
		$this->update($log_id, $data);
	}
	
	/**
	 * Get an entry
	 *
	 * @param int $log_id Log entry ID
	 * @return object|null
	 */
	public function get($log_id) {
		global $wpdb;
		
		if (!$log_id || !$this->is_installed()) {
			return null;
		}
		
		return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id = %d', $log_id));
	}
	
	/**
	 * Get entries, newest first
	 *
	 * @param string $status Only this status, empty for all
	 * @param int $limit Number of entries
	 * @param int $offset Entries to skip
	 * @return array
	 */
	public function get_entries($status = '', $limit = 20, $offset = 0) {
		global $wpdb;
		
		if (!$this->is_installed()) {
			return array();
		}
		
		$where = $status !== '' ? $wpdb->prepare('WHERE status = %s', $status) : '';
		
		return $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . self::table() . " {$where} ORDER BY id DESC LIMIT %d OFFSET %d", $limit, $offset));
	}
	
	/**
	 * Count entries per status
	 *
	 * @return array Status => number
	 */
	public function count_by_status() {
		global $wpdb;
		
		$counts = array(self::PROCESSING => 0, self::SUCCESS => 0, self::FAILED => 0, self::CLOSED => 0);
		
		if ($this->is_installed()) {
			foreach ($wpdb->get_results('SELECT status, COUNT(*) AS number FROM ' . self::table() . ' GROUP BY status') as $row) {
				$counts[$row->status] = (int) $row->number;
			}
		}
		
		return $counts;
	}
	
	/**
	 * Count the entries that need attention
	 *
	 * @return int
	 */
	public function count_failed() {
		global $wpdb;
		
		if (!$this->is_installed()) {
			return 0;
		}
		
		return (int) $wpdb->get_var($wpdb->prepare(
			'SELECT COUNT(*) FROM ' . self::table() . ' WHERE status = %s OR (status = %s AND updated_at < %s)',
			self::FAILED,
			self::PROCESSING,
			$this->stale_before()
		));
	}
	
	/**
	 * Get the stored notification data
	 *
	 * @param object $entry Log entry
	 * @return array Empty when it was removed
	 */
	public function get_payload($entry) {
		$payload = $entry->payload ? json_decode($entry->payload, true) : null;
		return is_array($payload) ? $payload : array();
	}
	
	/**
	 * Why an entry may not be retried
	 *
	 * @param object $entry Log entry
	 * @return string Empty when a retry is allowed
	 */
	public function get_retry_refusal($entry) {
		if ($entry->status !== self::FAILED) {
			return __('This notification is no longer marked as failed.', 'warriorplus-for-wc');
		}
		
		if (!$this->get_payload($entry)) {
			return __('The details needed for a retry are no longer stored.', 'warriorplus-for-wc');
		}
		
		// The duplicate check works on the transaction ID ("0" counts as empty there)
		if (empty($entry->txn_id)) {
			return __('Without a transaction ID the plugin cannot rule out a duplicate order.', 'warriorplus-for-wc');
		}
		
		if (!$entry->verified && $this->is_verified_source()) {
			return __('It arrived before a security key was set, so nothing proves that WarriorPlus sent it.', 'warriorplus-for-wc');
		}
		
		if ($entry->type === 'sale' && $this->has_other($entry, array('refund', 'RFND', 'dispute'), 0)) {
			return __('WarriorPlus has also reported a refund or dispute for this sale.', 'warriorplus-for-wc');
		}
		
		if ($this->is_subscription_change($entry->type) && $this->has_other($entry, $this->other_changes($entry->type), (int) $entry->id)) {
			return __('A newer notification has changed this subscription in another way.', 'warriorplus-for-wc');
		}
		
		return '';
	}
	
	/**
	 * Make sure only one request works on a transaction
	 *
	 * This is a lock in the database server: it disappears by itself when the
	 * request ends, also after a crash.
	 *
	 * @param array $post_data Notification data, slashed like $_POST
	 * @param int $seconds Seconds to wait for another request
	 * @return bool|null True: locked. False: somebody else has it. Null: not supported here.
	 */
	public function lock($post_data, $seconds) {
		global $wpdb;
		
		$name = $this->lock_name($post_data);
		
		if ($name === '') {
			return true;
		}
		
		$seconds = max(0, (int) apply_filters('warriorplus_for_wc_lock_timeout', $seconds));
		$suppress = $wpdb->suppress_errors(true);
		$result = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $name, $seconds));
		$wpdb->suppress_errors($suppress);
		
		return $result === null ? null : (int) $result === 1;
	}
	
	/**
	 * Release the lock
	 *
	 * @param array $post_data Notification data, slashed like $_POST
	 */
	public function unlock($post_data) {
		global $wpdb;
		
		$name = $this->lock_name($post_data);
		
		if ($name !== '') {
			$suppress = $wpdb->suppress_errors(true);
			$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
			$wpdb->suppress_errors($suppress);
		}
	}
	
	/**
	 * Remember that a notification failed the security key check
	 *
	 * Strangers can cause this, so it is one timestamp, written at most once in five minutes.
	 */
	public function note_refused() {
		if ($this->get_last_refused() < time() - 5 * MINUTE_IN_SECONDS) {
			update_option(self::REFUSED_OPTION, time(), false);
		}
	}
	
	/**
	 * When a notification last failed the security key check
	 *
	 * @return int Timestamp, or 0
	 */
	public function get_last_refused() {
		return (int) get_option(self::REFUSED_OPTION, 0);
	}
	
	/**
	 * Daily clean-up
	 */
	public function cleanup() {
		global $wpdb;
		
		if (!$this->is_installed()) {
			return;
		}
		
		$this->fail_interrupted();
		$wpdb->query($wpdb->prepare(
			'DELETE FROM ' . self::table() . ' WHERE received_at < %s',
			gmdate('Y-m-d H:i:s', time() - $this->get_retention_days() * DAY_IN_SECONDS)
		));
	}
	
	/**
	 * Mark entries as failed whose request was killed before it could say so
	 */
	public function fail_interrupted() {
		global $wpdb;
		
		if (!$this->is_installed()) {
			return;
		}
		
		$wpdb->query($wpdb->prepare(
			'UPDATE ' . self::table() . ' SET status = %s, message = %s WHERE status = %s AND updated_at < %s',
			self::FAILED,
			__('Processing stopped before it was finished.', 'warriorplus-for-wc'),
			self::PROCESSING,
			$this->stale_before()
		));
	}
	
	/**
	 * Log a fatal error or an early exit during processing
	 */
	public function on_shutdown() {
		if (!$this->open_id) {
			return;
		}
		
		$error = error_get_last();
		$message = __('Processing stopped before it was finished.', 'warriorplus-for-wc');
		
		if ($error && in_array($error['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR), true)) {
			// First line only: the lines after it can hold function arguments
			$message .= ' ' . strtok($error['message'], "\n");
		}
		
		$this->fail($this->open_id, $message);
	}
	
	/**
	 * Register the personal data exporter
	 *
	 * @param array $exporters Exporters
	 * @return array
	 */
	public function register_exporter($exporters) {
		$exporters['warriorplus-for-wc-log'] = array(
			'exporter_friendly_name' => __('WarriorPlus notification log', 'warriorplus-for-wc'),
			'callback' => array($this, 'export_personal_data')
		);
		return $exporters;
	}
	
	/**
	 * Register the personal data eraser
	 *
	 * @param array $erasers Erasers
	 * @return array
	 */
	public function register_eraser($erasers) {
		$erasers['warriorplus-for-wc-log'] = array(
			'eraser_friendly_name' => __('WarriorPlus notification log', 'warriorplus-for-wc'),
			'callback' => array($this, 'erase_personal_data')
		);
		return $erasers;
	}
	
	/**
	 * Export the stored details of a customer
	 *
	 * @param string $email Email address
	 * @param int $page Page number
	 * @return array
	 */
	public function export_personal_data($email, $page = 1) {
		$per_page = 100;
		$entries = $this->get_entries_by_email($email, $per_page, ($page - 1) * $per_page);
		$items = array();
		
		foreach ($entries as $entry) {
			$data = array(array('name' => __('Received (UTC)', 'warriorplus-for-wc'), 'value' => $entry->received_at));
			
			foreach ($this->get_payload($entry) as $name => $value) {
				$data[] = array('name' => $name, 'value' => $value);
			}
			
			$items[] = array(
				'group_id' => 'warriorplus-for-wc-log',
				'group_label' => __('Unprocessed WarriorPlus notifications', 'warriorplus-for-wc'),
				'item_id' => 'warriorplus-log-' . $entry->id,
				'data' => $data
			);
		}
		
		return array('data' => $items, 'done' => count($entries) < $per_page);
	}
	
	/**
	 * Erase the stored details of a customer
	 *
	 * @param string $email Email address
	 * @return array
	 */
	public function erase_personal_data($email) {
		$per_page = 100;
		$entries = $this->get_entries_by_email($email, $per_page, 0);
		
		foreach ($entries as $entry) {
			$this->close($entry->id, __('The customer\'s details were erased on request.', 'warriorplus-for-wc'));
		}
		
		return array(
			'items_removed' => count($entries) > 0,
			'items_retained' => false,
			'messages' => array(),
			'done' => count($entries) < $per_page
		);
	}
	
	/**
	 * Remove everything the log stored on the current site
	 */
	public static function uninstall() {
		global $wpdb;
		
		$wpdb->query('DROP TABLE IF EXISTS ' . self::table());
		delete_option(self::DB_VERSION_OPTION);
		delete_option(self::REFUSED_OPTION);
		delete_option('warriorplus_for_wc_keys_removed');
		delete_transient('warriorplus_for_wc_log_install_failed');
		wp_clear_scheduled_hook(self::CLEANUP_HOOK);
	}
	
	/**
	 * Get the entries that hold details of a customer
	 *
	 * @param string $email Email address
	 * @param int $limit Number of entries
	 * @param int $offset Entries to skip
	 * @return array
	 */
	private function get_entries_by_email($email, $limit, $offset) {
		global $wpdb;
		
		if ((string) $email === '' || !$this->is_installed()) {
			return array();
		}
		
		return $wpdb->get_results($wpdb->prepare(
			'SELECT * FROM ' . self::table() . ' WHERE buyer_email = %s ORDER BY id LIMIT %d OFFSET %d',
			$email,
			$limit,
			$offset
		));
	}
	
	/**
	 * Pick the fields a retry needs
	 *
	 * @param array $post_data Notification data, slashed like $_POST
	 * @return array
	 */
	private function pick_fields($post_data) {
		$fields = apply_filters('warriorplus_for_wc_log_fields', array(
			'WP_ACTION',
			'WP_TXNID',
			'WP_ITEM_NUMBER',
			'WP_SALE_AMOUNT',
			'WP_SALE_CURRENCY',
			'WP_SALE',
			'WP_SALEID',
			'WP_PAYMETHOD',
			'WP_SUBSCR_ID',
			'WP_SUBSCR_PAYMENT_NUM',
			'WP_SUBSCR_PAYMENT_AMOUNT',
			'WP_SUBSCR_PAYMENT_TXNID',
			'WP_BUYER_NAME',
			'WP_BUYER_EMAIL',
			'WP_BUYER_ADDRESS1',
			'WP_BUYER_ADDRESS2',
			$this->settings->get_affiliate_key()
		));
		$payload = array();
		
		foreach ($fields as $field) {
			// The security key never goes into the log, whatever the filter or settings say
			if ($field !== 'WP_SECURITYKEY' && isset($post_data[$field]) && is_scalar($post_data[$field])) {
				$payload[$field] = mb_substr(sanitize_text_field(wp_unslash($post_data[$field])), 0, 500);
			}
		}
		
		return $payload;
	}
	
	/**
	 * Get a field, cut to the size of its column
	 *
	 * @param array $payload Stored fields
	 * @param string $field Field name
	 * @param int $length Maximum length
	 * @return string
	 */
	private function shorten($payload, $field, $length) {
		return isset($payload[$field]) ? mb_substr($payload[$field], 0, $length) : '';
	}
	
	/**
	 * Update an entry
	 *
	 * @param int $log_id Log entry ID
	 * @param array $data Columns to change
	 */
	private function update($log_id, $data) {
		global $wpdb;
		
		if (!$log_id) {
			return;
		}
		
		$data['message'] = mb_substr($data['message'], 0, 500);
		$data['updated_at'] = current_time('mysql', true);
		
		$suppress = $wpdb->suppress_errors(true);
		$wpdb->update(self::table(), $data, array('id' => $log_id));
		$wpdb->suppress_errors($suppress);
		
		if ($this->open_id === (int) $log_id) {
			$this->open_id = 0;
		}
	}
	
	/**
	 * Close failed entries that a success has made pointless
	 *
	 * These are earlier or later copies of the same notification, and older
	 * changes to the same subscription.
	 *
	 * @param object $entry The entry that succeeded
	 * @param int $order_id Order ID
	 */
	private function close_solved_by($entry, $order_id) {
		global $wpdb;
		
		if ($entry->txn_id === '') {
			return;
		}
		
		$others = $wpdb->get_results($wpdb->prepare(
			'SELECT id, type, item_number FROM ' . self::table() . ' WHERE txn_id = %s AND status = %s AND verified <= %d AND id <> %d',
			$entry->txn_id,
			self::FAILED,
			$entry->verified,
			$entry->id
		));
		
		foreach ($others as $other) {
			$is_copy = $other->item_number === $entry->item_number
				&& ($other->type === $entry->type || ($this->is_subscription_change($other->type) && !in_array($other->type, $this->other_changes($entry->type), true)));
			$is_outdated = $this->is_subscription_change($other->type)
				&& $this->is_subscription_change($entry->type)
				&& (int) $other->id < (int) $entry->id;
			
			if ($is_copy || $is_outdated) {
				$this->close($other->id, __('Solved by another notification for this transaction.', 'warriorplus-for-wc'), $order_id);
			}
		}
	}
	
	/**
	 * Whether the log has another notification of these types for the same transaction
	 *
	 * @param object $entry Log entry
	 * @param array $types Types to look for
	 * @param int $after_id Only entries after this one
	 * @return bool
	 */
	private function has_other($entry, $types, $after_id) {
		global $wpdb;
		
		$found = $wpdb->get_col($wpdb->prepare(
			'SELECT DISTINCT type FROM ' . self::table() . ' WHERE txn_id = %s AND verified >= %d AND id > %d',
			$entry->txn_id,
			$entry->verified,
			$after_id
		));
		
		return (bool) array_intersect($types, $found);
	}
	
	/**
	 * Get the ID that tells apart what a notification is about: one payment, or the sale
	 *
	 * @param array $payload Stored fields
	 * @return string
	 */
	private function get_subject_id($payload) {
		$payload = wp_slash($payload);
		$type = WarriorPlus_For_WC_Order::get_field($payload, 'WP_ACTION');
		$id = WarriorPlus_For_WC_Order::get_field($payload, 'WP_TXNID');
		
		// Payments of one subscription can share a transaction ID
		if (in_array($type, array('subscr_completed', 'subscr_refunded', 'subscr_failed_invalid', 'subscr_failed_declined'), true)) {
			$id = WarriorPlus_For_WC_Order::get_payment_id($payload);
		}
		
		foreach (array('WP_SUBSCR_ID', 'WP_SALE', 'WP_SALEID') as $field) {
			$id = $id !== '' ? $id : WarriorPlus_For_WC_Order::get_field($payload, $field);
		}
		
		return $id;
	}
	
	/**
	 * Names of the notifications that change a subscription, per new status
	 *
	 * @return array
	 */
	private function subscription_changes() {
		return array(
			'cancelled' => array('CANCEL-REBILL', 'subscr_cancelled'),
			'active' => array('UNCANCEL-REBILL', 'subscr_reactivated'),
			'on-hold' => array('subscr_suspended'),
			'expired' => array('subscr_ended')
		);
	}
	
	/**
	 * Names of the notifications that give a subscription another status than this one
	 *
	 * @param string $type Notification type
	 * @return array
	 */
	private function other_changes($type) {
		$others = array();
		
		foreach ($this->subscription_changes() as $types) {
			if (!in_array($type, $types, true)) {
				$others = array_merge($others, $types);
			}
		}
		
		return $others;
	}
	
	/**
	 * Whether a type changes the status of a subscription
	 *
	 * @param string $type Notification type
	 * @return bool
	 */
	private function is_subscription_change($type) {
		return in_array($type, array_merge(...array_values($this->subscription_changes())), true);
	}
	
	/**
	 * Keep only the newest unverified entries
	 */
	private function trim_unverified() {
		global $wpdb;
		
		$last_id = $wpdb->get_var($wpdb->prepare(
			'SELECT id FROM ' . self::table() . ' WHERE verified = 0 ORDER BY id DESC LIMIT 1 OFFSET %d',
			self::MAX_UNVERIFIED
		));
		
		if ($last_id) {
			$wpdb->query($wpdb->prepare('DELETE FROM ' . self::table() . ' WHERE verified = 0 AND id <= %d', $last_id));
		}
	}
	
	/**
	 * Moment before which an unfinished entry counts as interrupted
	 *
	 * @return string
	 */
	private function stale_before() {
		return gmdate('Y-m-d H:i:s', time() - self::STALE_AFTER);
	}
	
	/**
	 * Follow an entry until its result is known
	 *
	 * @param int $log_id Log entry ID
	 */
	private function watch($log_id) {
		$this->open_id = (int) $log_id;
		
		if (!$this->watching) {
			$this->watching = true;
			register_shutdown_function(array($this, 'on_shutdown'));
		}
	}
	
	/**
	 * Name of the lock for a transaction
	 *
	 * @param array $post_data Notification data, slashed like $_POST
	 * @return string Empty without a transaction ID
	 */
	private function lock_name($post_data) {
		global $wpdb;
		
		// All notifications about one sale share its ID, while their transaction IDs can differ
		$transaction_id = '';
		foreach (array('WP_SALE', 'WP_SALEID', 'WP_TXNID', 'WP_SUBSCR_ID', 'WP_SUBSCR_PAYMENT_TXNID') as $field) {
			$transaction_id = $transaction_id !== '' ? $transaction_id : WarriorPlus_For_WC_Order::get_field($post_data, $field);
		}
		
		// The lock is shared by the whole database server, hence the database name and prefix
		return $transaction_id === '' ? '' : 'wpwc_' . md5(DB_NAME . '|' . $wpdb->prefix . '|' . strtolower($transaction_id));
	}
}
