<?php
/**
 * Tests for the notification log and retry
 *
 * Run on the existing development site, from the plugin folder:
 *
 *     wp eval-file tests/run.php
 *
 * Uses made-up data, blocks all e-mail and HTTP requests, and removes every
 * product, order, user and log entry it made.
 *
 * @package WarriorPlus_For_WC
 */

if (!defined('WP_CLI') || !WP_CLI) {
	exit;
}

if (!function_exists('wp_get_environment_type') || !in_array(wp_get_environment_type(), array('local', 'development'), true)) {
	WP_CLI::error('These tests make and delete orders. They only run where WP_ENVIRONMENT_TYPE is "local" or "development".');
}

// phpcs:disable -- test code

class WarriorPlus_Log_Tests {
	
	private $run;
	private $key = 'test-key';
	private $plugin;
	private $log;
	private $product_id;
	private $first_log_id;
	private $users = array();
	private $passed = 0;
	private $failed = 0;
	private $rate_limit = 1000;
	private $cleaned = false;
	private $refused;
	
	public function __construct() {
		$this->run = 'T' . strtoupper(wp_generate_password(8, false));
		$this->plugin = warriorplus_for_wc();
		$this->log = $this->plugin->log;
	}
	
	public function run() {
		global $wpdb;
		
		add_filter('pre_wp_mail', '__return_true', PHP_INT_MAX);
		add_filter('pre_http_request', function() { return new WP_Error('blocked', 'No HTTP in tests'); }, PHP_INT_MAX);
		add_filter('pre_option_warriorplus_for_wc_security_key', function() { return $this->key; });
		add_filter('warriorplus_for_wc_ipn_rate_limit', function() { return $this->rate_limit; });
		add_filter('warriorplus_for_wc_lock_timeout', '__return_zero');
		add_filter('wp_die_handler', function() { return function($message, $title, $args) { throw new RuntimeException('wp_die'); }; }, PHP_INT_MAX);
		add_filter('wp_redirect', function() { throw new RuntimeException('redirect'); }, PHP_INT_MIN);
		
		$this->refused = get_option(WarriorPlus_For_WC_Log::REFUSED_OPTION);
		$this->first_log_id = (int) $wpdb->get_var('SELECT MAX(id) FROM ' . WarriorPlus_For_WC_Log::table());
		register_shutdown_function(array($this, 'clean_up'));
		
		$this->product_id = $this->make_product($this->run);
		
		foreach (get_class_methods($this) as $method) {
			if (strpos($method, 'test_') === 0) {
				WP_CLI::log(str_replace('_', ' ', substr($method, 5)));
				$this->key = 'test-key';
				$this->rate_limit = 1000;
				try {
					$this->$method();
				} catch (Throwable $error) {
					$this->check(false, 'unexpected ' . get_class($error) . ': ' . $error->getMessage() . ' (' . basename($error->getFile()) . ':' . $error->getLine() . ')');
				}
			}
		}
		
		$this->clean_up();
		
		if ($this->failed) {
			WP_CLI::error("{$this->failed} checks failed, {$this->passed} passed.");
		}
		WP_CLI::success("{$this->passed} checks passed.");
	}
	
	public function clean_up() {
		global $wpdb;
		
		if ($this->cleaned) {
			return;
		}
		$this->cleaned = true;
		
		foreach ($wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->users} WHERE user_email LIKE %s", strtolower($this->run) . '%@example.test')) as $user_id) {
			foreach (function_exists('wcs_get_users_subscriptions') ? wcs_get_users_subscriptions($user_id) : array() as $subscription) {
				try {
					$subscription->delete(true);
				} catch (Throwable $error) {
					// With HPOS, WooCommerce Subscriptions 7.5 stumbles over this after the deletion
				}
			}
			foreach (wc_get_orders(array('customer_id' => $user_id, 'limit' => -1, 'type' => 'shop_order')) as $order) {
				$order->delete(true);
			}
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user($user_id);
		}
		foreach (wc_get_products(array('limit' => -1, 'status' => array('publish', 'draft'), 'meta_key' => '_warriorplus_product_id', 'meta_value' => $this->run, 'meta_compare' => 'LIKE')) as $product) {
			$product->delete(true);
		}
		$wpdb->query($wpdb->prepare('DELETE FROM ' . WarriorPlus_For_WC_Log::table() . ' WHERE id > %d AND (txn_id LIKE %s OR item_number LIKE %s)', $this->first_log_id, $this->run . '%', $this->run . '%'));
		$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}wpwctest_warriorplus_ipn_log");
		$ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : 'unknown';
		delete_transient('wpwc_ipn_rate_' . md5($ip));
		$this->refused === false ? delete_option(WarriorPlus_For_WC_Log::REFUSED_OPTION) : update_option(WarriorPlus_For_WC_Log::REFUSED_OPTION, $this->refused, false);
	}
	
	// ---- Tests ----
	
	private function txn($name) {
		return $this->run . '-' . $name;
	}
	
	public function test_successful_sale() {
		$this->same(200, $this->send('sale', 'ok', array('WP_BUYER_NAME' => "Mary O'Made Up")), 'answers 200');
		$entry = $this->last();
		$orders = $this->orders('ok');
		$this->same(1, count($orders), 'makes one order');
		$this->same('success', $entry->status, 'is logged as a success');
		$this->same($orders[0]->get_id(), (int) $entry->order_id, 'with its order');
		$this->same('', (string) $entry->payload . $entry->buyer_email, 'without details of the customer');
		$this->same('', (string) $orders[0]->get_meta('_warriorplus_unfinished'), 'order is not left marked as unfinished');
		
		$this->same(200, $this->send('sale', 'ok'), 'a resent sale answers 200');
		$this->same(1, count($this->orders('ok')), 'and makes no second order');
		$this->check(strpos($this->last()->message, 'already existed') !== false, 'and the log says so');
	}
	
	public function test_sale_amount() {
		// name => amount sent, expected total (the product costs 10)
		$cases = array(
			'discount' => array('7.50', 7.5),
			'higher' => array('12.34', 12.34),
			'far-off' => array('2.00', 2.0),
			'same' => array('10.00', 10.0),
			'thousands' => array('1,234.50', 1234.5),
			'missing' => array(null, 10.0),
			'zero' => array('0.00', 0.0),
			'short-zero' => array('0', 0.0),
			'empty' => array('', 10.0),
			'negative' => array('-5', 10.0),
			'text' => array('free', 10.0)
		);
		foreach ($cases as $name => $case) {
			$this->same(200, $this->send('sale', "amount-$name", array('WP_SALE_AMOUNT' => $case[0])), "$name amount answers 200");
			$this->check_amount("amount-$name", $case[1], 0);
		}
		
		foreach (array('discount', 'thousands') as $name) {
			$this->send('RFND', "amount-$name", array('WP_SALE_AMOUNT' => $cases[$name][0]));
			$order = $this->orders("amount-$name")[0];
			$this->same($cases[$name][1], (float) $order->get_refunds()[0]->get_amount(), "$name: the same amount is refunded");
			$this->same('refunded', $order->get_status(), 'and the order is refunded');
		}
	}
	
	public function test_sale_currency() {
		$shop = function() { return 'EUR'; };
		add_filter('woocommerce_currency', $shop, PHP_INT_MAX);
		try {
			// name => changes to the notification, expected currency
			$cases = array(
				'none' => array(array(), 'USD'),
				'usd' => array(array('WP_SALE_CURRENCY' => 'USD'), 'USD'),
				'lowercase' => array(array('WP_SALE_CURRENCY' => 'gbp'), 'GBP'),
				'unknown' => array(array('WP_SALE_CURRENCY' => 'nonsense'), 'USD'),
				'no-amount' => array(array('WP_SALE_AMOUNT' => null, 'WP_SALE_CURRENCY' => 'USD'), 'EUR')
			);
			foreach ($cases as $name => $case) {
				$this->same(200, $this->send('sale', "currency-$name", $case[0]), "$name: answers 200");
				$this->same($case[1], $this->orders("currency-$name")[0]->get_currency(), "$name: the order is in {$case[1]}");
			}
			$this->same(10.0, (float) $this->orders('currency-usd')[0]->get_total(), 'the amount is not converted');
			
			$this->send('RFND', 'currency-usd');
			$this->same('USD', $this->orders('currency-usd')[0]->get_refunds()[0]->get_currency(), 'a refund is in the currency of the order');
			
			$this->send('sale', 'currency-retry', array('WP_ITEM_NUMBER' => $this->run . '-currency', 'WP_SALE_CURRENCY' => 'GBP'));
			$this->make_product($this->run . '-currency');
			$this->same(true, $this->plugin->ipn->retry($this->last()->id), 'a retry works');
			$this->same('GBP', $this->orders('currency-retry')[0]->get_currency(), 'and remembers the currency');
		} finally {
			remove_filter('woocommerce_currency', $shop, PHP_INT_MAX);
		}
	}
	
	public function test_sale_amount_with_tax() {
		$rate = array('rate' => 21.0, 'label' => 'Test tax', 'shipping' => 'no', 'compound' => 'no');
		$rates = array();
		$find = function() use (&$rates) { return $rates; };
		$percent = function($percent, $id) use (&$rates) { return isset($rates[$id]) ? $rates[$id]['rate'] . '%' : $percent; };
		$compound = function($is_compound, $id) use (&$rates) { return isset($rates[$id]) ? $rates[$id]['compound'] === 'yes' : $is_compound; };
		$yes = function() { return 'yes'; };
		$no = function() { return 'no'; };
		add_filter('pre_option_woocommerce_calc_taxes', $yes);
		add_filter('woocommerce_find_rates', $find);
		add_filter('woocommerce_rate_percent', $percent, 10, 2);
		add_filter('woocommerce_rate_compound', $compound, 10, 2);
		
		try {
			foreach (array('with' => $yes, 'without' => $no) as $name => $included) {
				add_filter('pre_option_woocommerce_prices_include_tax', $included);
				$rates = array(999991 => $rate);
				$this->send('sale', "tax-$name", array('WP_SALE_AMOUNT' => '7.50'));
				$this->check_amount("tax-$name", 7.5, 1.3);
				$rates = array(999991 => $rate, 999992 => array('rate' => 5.0, 'compound' => 'yes') + $rate);
				$this->send('sale', "two-taxes-$name", array('WP_SALE_AMOUNT' => '7.50'));
				$this->check_amount("two-taxes-$name", 7.5, 1.6);
				remove_filter('pre_option_woocommerce_prices_include_tax', $included);
			}
		} finally {
			remove_filter('pre_option_woocommerce_calc_taxes', $yes);
			remove_filter('woocommerce_find_rates', $find);
			remove_filter('woocommerce_rate_percent', $percent, 10);
			remove_filter('woocommerce_rate_compound', $compound, 10);
		}
	}
	
	private function check_amount($txn, $total, $tax) {
		$order = $this->orders($txn)[0];
		$items = $order->get_items();
		$item = reset($items);
		$this->same((float) $total, (float) $order->get_total(), "$txn: the total is $total");
		$this->same((float) $tax, round((float) $order->get_total_tax(), 2), "$txn: of which $tax tax");
		$this->check(abs($item->get_total() + $item->get_total_tax() - $total) < 0.011, "$txn: the product line adds up to it");
		$this->same(0.0, (float) $order->get_discount_total(), "$txn: without a made-up discount");
	}
	
	public function test_failed_sale_and_retry() {
		$this->same(400, $this->send('sale', 'retry', array('WP_ITEM_NUMBER' => $this->run . '-new', 'WP_BUYER_NAME' => "Mary O'Made Up", 'WP_AFFID' => 'aff1')), 'unknown product answers 400');
		$entry = $this->last();
		$this->same('failed', $entry->status, 'is logged as failed');
		$this->check(strpos($entry->message, 'Product ID') !== false, 'with the reason');
		$this->check(strpos($entry->payload, 'test-key') === false && strpos($entry->payload, 'SECURITY') === false, 'without the security key');
		$this->check(strpos($entry->payload, 'WP_SOMETHING_ELSE') === false, 'without fields a retry does not need');
		
		$this->check(is_wp_error($this->plugin->ipn->retry($entry->id)), 'retry fails while the cause remains');
		$this->same(0, count($this->orders('retry')), 'and makes no order');
		
		$this->make_product($this->run . '-new');
		$this->same(true, $this->plugin->ipn->retry($entry->id), 'retry works once the cause is solved');
		$entry = $this->log->get($entry->id);
		$orders = $this->orders('retry');
		$this->same(1, count($orders), 'and makes one order');
		$this->same("Mary O'Made Up", $orders[0]->get_billing_first_name() . ' ' . $orders[0]->get_billing_last_name(), 'with the name, without stray slashes');
		$this->same('aff1', $orders[0]->get_meta('_warriorplus_affiliate_id'), 'with the affiliate');
		$this->same('success', $entry->status, 'the entry is now a success');
		$this->same('3', (string) $entry->attempts, 'with three attempts');
		$this->same('', (string) $entry->payload . $entry->buyer_email, 'and without details of the customer');
		
		$this->check(is_wp_error($this->plugin->ipn->retry($entry->id)), 'a second retry is refused');
		$this->same(1, count($this->orders('retry')), 'and makes no second order');
	}
	
	public function test_new_notification_solves_the_failed_one() {
		$this->send('sale', 'resent', array('WP_ITEM_NUMBER' => $this->run . '-later'));
		$old = $this->last();
		$this->make_product($this->run . '-later');
		$this->send('sale', 'resent', array('WP_ITEM_NUMBER' => $this->run . '-later'));
		$old = $this->log->get($old->id);
		$this->same('closed', $old->status, 'the failed entry is closed');
		$this->same('', (string) $old->payload, 'and its details are removed');
		$this->check(is_wp_error($this->plugin->ipn->retry($old->id)), 'and it cannot be retried');
		$this->same(1, count($this->orders('resent')), 'one order in the end');
	}
	
	public function test_retry_and_new_notification_at_the_same_moment() {
		$this->send('sale', 'lock', array('WP_ITEM_NUMBER' => $this->run . '-lock'));
		$failed = $this->last();
		$this->make_product($this->run . '-lock');
		
		$other = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
		$method = new ReflectionMethod($this->log, 'lock_name');
		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}
		$name = $method->invoke($this->log, array('WP_TXNID' => $this->txn('lock')));
		$this->same($method->invoke($this->log, array('WP_SALE' => 's', 'WP_TXNID' => 'a')), $method->invoke($this->log, array('WP_SALE' => 's', 'WP_TXNID' => 'b')), 'messages about one sale share a lock');
		$this->same('1', $other->get_var($other->prepare('SELECT GET_LOCK(%s, 0)', $name)), 'another request works on the transaction');
		
		$this->same('warriorplus_busy', $this->code($this->plugin->ipn->retry($failed->id)), 'the retry is refused');
		$this->same('failed', $this->log->get($failed->id)->status, 'and the entry stays as it was');
		$this->same(500, $this->send('sale', 'lock', array('WP_ITEM_NUMBER' => $this->run . '-lock')), 'a new notification answers 500');
		$this->same('failed', $this->last()->status, 'and is logged as failed');
		$this->same(0, count($this->orders('lock')), 'no order is made next to the other request');
		
		$other->get_var($other->prepare('SELECT RELEASE_LOCK(%s)', $name));
		$this->same(true, $this->plugin->ipn->retry($failed->id), 'afterwards the retry works');
		$this->same('1', $other->get_var($other->prepare('SELECT IS_FREE_LOCK(%s)', $name)), 'and releases the lock');
		$this->same(1, count($this->orders('lock')), 'one order in the end');
	}
	
	public function test_sale_that_stops_halfway() {
		// After WooCommerce saved the order, before the plugin finished it
		$crash = function() { throw new Exception('Crash for ' . $this->email()); };
		add_action('warriorplus_for_wc_after_order_created', $crash);
		$thrown = false;
		try {
			$this->send('sale', 'crash', array('WP_SALE_AMOUNT' => '7.50'));
		} catch (Exception $error) {
			$thrown = true;
		}
		remove_action('warriorplus_for_wc_after_order_created', $crash);
		
		$entry = $this->last();
		$half = $this->orders('crash');
		$this->check($thrown, 'the error is passed on as before');
		$this->same('failed', $entry->status, 'and logged');
		$this->same('Crash for [email]', $entry->message, 'without the e-mail address');
		$this->same(1, count($half), 'the unfinished order can be found');
		$this->same($half[0]->get_id(), (int) $entry->order_id, 'and is linked in the log');
		
		$this->same(true, $this->plugin->ipn->retry($entry->id), 'the retry works');
		$orders = $this->orders('crash');
		$this->same(array($half[0]->get_id()), $this->ids($orders), 'and finishes that same order');
		$this->same(7.5, (float) $orders[0]->get_total(), 'with the amount paid');
		$this->same(1, count($orders[0]->get_items()), 'with one product');
		$this->same($this->email(), $orders[0]->get_billing_email(), 'and the customer');
		
		// After the order was complete
		add_action('warriorplus_for_wc_after_payment_complete', $crash);
		try {
			$this->send('sale', 'crash2');
		} catch (Exception $error) {}
		remove_action('warriorplus_for_wc_after_payment_complete', $crash);
		$this->same(true, $this->plugin->ipn->retry($this->last()->id), 'a retry after a late error works');
		$orders = $this->orders('crash2');
		$this->same(1, count($orders), 'without a second order');
		$this->same(1, count($orders[0]->get_items()), 'and leaves the complete order alone');
	}
	
	public function test_refund() {
		$this->same(500, $this->send('RFND', 'refund'), 'a refund without an order answers 500');
		$refund = $this->last();
		$this->same('failed', $refund->status, 'and is logged as failed');
		
		$this->send('sale', 'refund');
		$this->same(true, $this->plugin->ipn->retry($refund->id), 'once the order exists the retry works');
		$order = $this->orders('refund')[0];
		$this->same('refunded', $order->get_status(), 'and refunds the order');
		$refunds = count($order->get_refunds());
		
		$this->same(200, $this->send('RFND', 'refund'), 'a resent refund answers 200');
		$this->same('success', $this->last()->status, 'and counts as a success');
		$this->same($refunds, count(wc_get_order($order->get_id())->get_refunds()), 'without a second refund');
	}
	
	public function test_refund_names_and_matching() {
		$remaining = function($txn) { return (float) $this->orders($txn)[0]->get_remaining_refund_amount(); };
		
		$this->send('sale', 'rf-name');
		$this->same(200, $this->send('refund', 'rf-name'), 'the name "refund" answers 200');
		$this->same('refunded', $this->orders('rf-name')[0]->get_status(), 'and refunds the order');
		$this->same(0.0, $remaining('rf-name'), 'completely');
		
		$this->send('sale', 'rf-negative', array('WP_SALE_AMOUNT' => '7.50'));
		$this->same(200, $this->send('refund', 'rf-negative', array('WP_SALE_AMOUNT' => '-7.50')), 'a negative amount answers 200');
		$this->same(0.0, $remaining('rf-negative'), 'and refunds the order');
		
		foreach (array('WP_SALE', 'WP_SALEID') as $field) {
			$id = "sale_{$this->run}_$field";
			$this->send('sale', "rf-$field", array($field => $id));
			$this->send('sale', "rf-other-$field", array($field => $id . '2'));
			$this->same(500, $this->send('refund', "rf-x-$field", array($field => strtolower($id))), "$field in other letters does not match");
			$this->same(200, $this->send('refund', "rf-new-$field", array($field => $id)), "an unknown transaction ID with a known $field answers 200");
			$this->same('refunded', $this->orders("rf-$field")[0]->get_status(), 'and refunds that order');
			$this->same($this->orders("rf-$field")[0]->get_id(), (int) $this->last()->order_id, 'which is linked in the log');
			$this->same('processing', $this->orders("rf-other-$field")[0]->get_status(), 'and leaves another order alone');
			$this->same(200, $this->send('refund', "rf-new2-$field", array($field => $id)), 'a resent one answers 200');
			$this->same(1, count($this->orders("rf-$field")[0]->get_refunds()), 'without a second refund');
		}
		
		$refunds = count(wc_get_orders(array('type' => 'shop_order_refund', 'limit' => -1, 'return' => 'ids')));
		$this->same(500, $this->send('refund', 'x', array('WP_TXNID' => '')), 'a refund without any ID answers 500');
		$this->same($refunds, count(wc_get_orders(array('type' => 'shop_order_refund', 'limit' => -1, 'return' => 'ids'))), 'and refunds nothing');
		
		$this->send('sale', 'rf-refused', array('WP_ITEM_NUMBER' => $this->run . '-rf'));
		$sale = $this->last();
		$this->make_product($this->run . '-rf');
		$this->send('refund', 'rf-refused', array('WP_ITEM_NUMBER' => $this->run . '-rf'));
		$this->same('warriorplus_refused', $this->code($this->plugin->ipn->retry($sale->id)), 'a sale refunded since cannot be retried');
	}
	
	public function test_subscription_refunds() {
		$this->send('sale', 'sr');
		$status = function() { return $this->orders('sr')[0]->get_status(); };
		$this->same(500, $this->send('subscr_refunded', 'sr', array('WP_SUBSCR_PAYMENT_NUM' => '3', 'WP_SUBSCR_PAYMENT_TXNID' => $this->txn('sr-3'))), 'a refund of the third payment answers 500');
		$this->check(strpos($this->last()->message, 'another payment') !== false, 'with the reason in the log');
		$this->same('processing', $status(), 'and leaves the first order alone');
		$this->same(500, $this->send('subscr_refunded', 'sr'), 'also when the payment is not given');
		$this->same('processing', $status(), 'and leaves the first order alone');
		$this->same(200, $this->send('subscr_refunded', 'sr', array('WP_SUBSCR_PAYMENT_NUM' => '1', 'WP_SUBSCR_PAYMENT_AMOUNT' => '10.00', 'WP_SALE_AMOUNT' => '3.00')), 'a refund of the first payment answers 200');
		$this->same('refunded', $status(), 'and refunds the order');
		$this->same(10.0, (float) $this->orders('sr')[0]->get_refunds()[0]->get_amount(), 'with the amount of that payment');
		
		$this->send('sale', 'sr2');
		$this->same(200, $this->send('subscr_refunded', 'sr2-x', array('WP_SUBSCR_PAYMENT_TXNID' => $this->txn('sr2'))), 'the ID of the payment is enough');
		$this->same('refunded', $this->orders('sr2')[0]->get_status(), 'to refund its order');
	}
	
	public function test_subscription() {
		if (!class_exists('WC_Subscriptions')) {
			WP_CLI::log('  skipped: WooCommerce Subscriptions is not active');
			return;
		}
		$this->make_subscription_product();
		$sub = function() { $all = array_values(wcs_get_subscriptions_for_order($this->orders('sb')[0])); return isset($all[0]) ? $all[0] : null; };
		$ids = array('WP_ITEM_NUMBER' => $this->run . '-sub', 'WP_SUBSCR_ID' => 'sub-' . $this->run, 'WP_SALE' => 'sale_' . $this->run . '_sb');
		$payment = function($number) use ($ids) { return array('WP_SUBSCR_PAYMENT_NUM' => (string) $number, 'WP_SUBSCR_PAYMENT_TXNID' => $this->txn("sb-$number"), 'WP_SUBSCR_PAYMENT_AMOUNT' => '7.50', 'WP_SALE_AMOUNT' => '9.00') + $ids; };
		
		$this->same(200, $this->send('sale', 'sb', array('WP_SALE_AMOUNT' => '7.50') + $ids), 'a sale answers 200');
		$this->check((bool) $sub(), 'and makes a subscription');
		$this->same('active', $sub()->get_status(), 'which is active');
		$this->same(7.5, (float) $sub()->get_total(), 'with the amount paid');
		$this->same('USD', $sub()->get_currency(), 'in the currency of the sale');
		$this->same(0, (int) $sub()->get_time('next_payment'), 'and WooCommerce plans no payment');
		$this->same(false, as_next_scheduled_action('woocommerce_scheduled_subscription_payment', array('subscription_id' => $sub()->get_id())), 'nor in its schedule');
		$this->same('month', $sub()->get_billing_period(), 'with the period of the product');
		
		$this->same(200, $this->send('subscr_created', 'sb', $ids), 'the started message answers 200');
		$this->same(200, $this->send('subscr_completed', 'sb', $payment(1)), 'and payment 1 too');
		$this->same(1, count($this->orders('sb')) + count($this->orders('sb-1')), 'without a second order');
		$this->same(1, count(wcs_get_subscriptions_for_order($this->orders('sb')[0])), 'or a second subscription');
		
		$this->same(200, $this->send('subscr_completed', 'sb', array('WP_BUYER_EMAIL' => null, 'WP_BUYER_NAME' => null) + $payment(2)), 'payment 2 without customer answers 200');
		$this->same(200, $this->send('subscr_completed', 'sb', $payment(2)), 'a resent one too');
		$renewals = $this->orders('sb-2');
		$this->same(1, count($renewals), 'and there is one order for it');
		$this->same(7.5, (float) $renewals[0]->get_total(), 'with the amount of that payment');
		$this->same($this->email(), $renewals[0]->get_billing_email(), 'and the customer');
		$this->same(array($renewals[0]->get_id()), array_values(array_map('intval', $sub()->get_related_orders('ids', 'renewal'))), 'linked to the subscription');
		$this->same($renewals[0]->get_id(), (int) $this->last()->order_id, 'and in the log');
		$this->same(1, count(wcs_get_users_subscriptions($renewals[0]->get_customer_id())), 'without a second subscription');
		
		$this->same(200, $this->send('subscr_failed_declined', 'sb', $payment(3)), 'a declined card answers 200');
		$this->same('active', $sub()->get_status(), 'and is only noted');
		$this->same(200, $this->send('subscr_suspended', 'sb', $ids), 'a suspension answers 200');
		$this->same('on-hold', $sub()->get_status(), 'and puts the subscription on hold');
		$this->same(200, $this->send('subscr_reactivated', 'sb', $ids), 'a reactivation answers 200');
		$this->same('active', $sub()->get_status(), 'and makes it active again');
		$this->same(0, (int) $sub()->get_time('next_payment'), 'still without a planned payment');
		$this->send('subscr_suspended', 'sb', $ids);
		$this->send('subscr_completed', 'sb', $payment(3));
		$this->same('active', $sub()->get_status(), 'a payment also ends a suspension');
		
		$this->same(200, $this->send('subscr_refunded', 'sb', $payment(2)), 'a refund of payment 2 answers 200');
		$this->same('refunded', $this->orders('sb-2')[0]->get_status(), 'and refunds that order');
		$this->same('processing', $this->orders('sb')[0]->get_status(), 'not the first');
		$this->same('processing', $this->orders('sb-3')[0]->get_status(), 'nor the third');
		
		$this->same(200, $this->send('dispute', 'sb-3', array('WP_SUBSCR_PAYMENT_NUM' => '3') + $payment(3)), 'a dispute of payment 3 answers 200');
		$this->same('on-hold', $this->orders('sb-3')[0]->get_status(), 'and puts that order on hold');
		$this->same('on-hold', $sub()->get_status(), 'and the subscription');
		$this->send('subscr_completed', 'sb', $payment(4));
		$this->same('on-hold', $sub()->get_status(), 'a payment does not end that');
		$this->orders('sb-3')[0]->update_status('processing');
		$this->send('subscr_completed', 'sb', $payment(5));
		$this->same('active', $sub()->get_status(), 'but does once the dispute is settled');
		
		$this->same(200, $this->send('subscr_cancelled', 'sb', $ids), 'a cancellation answers 200');
		$this->same('cancelled', $sub()->get_status(), 'and cancels the subscription');
		$this->same(200, $this->send('subscr_cancelled', 'sb', $ids), 'also when resent');
		$this->same(200, $this->send('subscr_ended', 'sb', $ids), 'a late end message answers 200');
		$this->same('cancelled', $sub()->get_status(), 'and changes nothing');
	}
	
	public function test_subscription_in_another_order() {
		if (!class_exists('WC_Subscriptions')) {
			return;
		}
		$this->make_subscription_product();
		$ids = array('WP_ITEM_NUMBER' => $this->run . '-sub', 'WP_SUBSCR_ID' => 'sub2-' . $this->run, 'WP_SALE' => 'sale_' . $this->run . '_so');
		$count = function() { return count(wc_get_orders(array('customer' => $this->email(), 'limit' => -1, 'type' => 'shop_order', 'return' => 'ids'))); };
		
		$before = $count();
		$this->same(200, $this->send('subscr_created', 'so-a', $ids), 'a subscription without a sale message answers 200');
		$this->same($before + 1, $count(), 'and makes the order');
		$order = $this->orders('so-a')[0];
		$this->same(1, count(wcs_get_subscriptions_for_order($order)), 'and the subscription');
		$this->same(200, $this->send('sale', 'so-b', $ids), 'a sale message with another transaction ID answers 200');
		$this->same($before + 1, $count(), 'and makes no second order');
		$this->send('subscr_ended', 'so-a', array('WP_TXNID' => null) + $ids);
		$this->same('success', $this->last()->status, 'the end message works without a transaction ID');
		$this->same('expired', current(wcs_get_subscriptions_for_order($order))->get_status(), 'and ends the subscription');
		
		$before = $count();
		$late = array('WP_ITEM_NUMBER' => $this->run . '-sub', 'WP_SUBSCR_ID' => 'sub3-' . $this->run);
		$this->send('subscr_completed', 'so-c', array('WP_SUBSCR_PAYMENT_NUM' => '4') + $late);
		$this->send('subscr_completed', 'so-c', array('WP_SUBSCR_PAYMENT_NUM' => '5') + $late);
		$this->same($before + 2, $count(), 'payments of an unknown subscription with one transaction ID each get an order');
		$this->same(500, $this->send('dispute', 'so-x', array('WP_SUBSCR_PAYMENT_NUM' => '6') + $late), 'a dispute of an unknown payment answers 500');
		
		// Stops halfway, also in the subscription
		$crash = function() { throw new Error('Crash'); };
		$ids = array('WP_SALE' => 'sale_' . $this->run . '_sh', 'WP_SUBSCR_ID' => 'sub4-' . $this->run) + $ids;
		add_action('woocommerce_subscription_status_active', $crash);
		$this->same(200, $this->send('sale', 'sh', $ids), 'a problem with the subscription does not stop the sale');
		remove_action('woocommerce_subscription_status_active', $crash);
		$this->same('processing', $this->orders('sh')[0]->get_status(), 'the order is complete');
		
		$failed = function() { throw new Exception('Crash'); };
		add_action('warriorplus_for_wc_order_ready', $failed, 99);
		try { $this->send('subscr_completed', 'sh', array('WP_SUBSCR_PAYMENT_NUM' => '2') + $ids); } catch (Exception $error) {}
		remove_action('warriorplus_for_wc_order_ready', $failed, 99);
		$entry = $this->last();
		$this->send('subscr_completed', 'sh', array('WP_SUBSCR_PAYMENT_NUM' => '3') + $ids);
		$this->same('failed', $this->log->get($entry->id)->status, 'payment 3 does not close the failed payment 2');
		$this->same(true, $this->plugin->ipn->retry($entry->id), 'which can be retried');
		$renewal = wc_get_orders(array('meta_key' => '_warriorplus_txn_id', 'meta_value' => $this->txn('sh') . '#2'));
		$this->same(1, count($renewal), 'into one order');
		$this->same(1, count($renewal[0]->get_items()), 'with one product');
		$this->same('1', $renewal[0]->get_meta('_warriorplus_renewal'), 'still known as a later payment');
	}
	
	public function test_dispute() {
		$this->same(500, $this->send('dispute', 'dp'), 'a dispute without an order answers 500');
		$dispute = $this->last();
		$this->send('sale', 'dp');
		$this->same(true, $this->plugin->ipn->retry($dispute->id), 'once the order exists the retry works');
		$this->same('on-hold', $this->orders('dp')[0]->get_status(), 'and puts the order on hold');
		$this->orders('dp')[0]->update_status('completed');
		$this->same(200, $this->send('dispute', 'dp'), 'a resent dispute answers 200');
		$this->same('completed', $this->orders('dp')[0]->get_status(), 'and does not undo the decision of the shop manager');
		
		$this->send('sale', 'dp2');
		$this->send('dispute', 'dp2');
		$this->same(200, $this->send('refund', 'dp2'), 'a refund after a dispute answers 200');
		$this->same('refunded', $this->orders('dp2')[0]->get_status(), 'and refunds the order');
		$this->same(200, $this->send('dispute', 'dp2'), 'a late dispute answers 200');
		$this->same('refunded', $this->orders('dp2')[0]->get_status(), 'and leaves it refunded');
	}
	
	public function test_free_sale() {
		$this->same(200, $this->send('sale', 'free', array('WP_SALE_AMOUNT' => '', 'WP_PAYMETHOD' => 'free')), 'a free sale without amount answers 200');
		$this->same(0.0, (float) $this->orders('free')[0]->get_total(), 'and the order is 0');
		$this->same('processing', $this->orders('free')[0]->get_status(), 'with the normal status');
		$this->same(200, $this->send('refund', 'free', array('WP_SALE_AMOUNT' => '0.00')), 'a refund of it answers 200');
		$this->same('refunded', $this->orders('free')[0]->get_status(), 'and marks the order as refunded');
		$this->same('success', $this->last()->status, 'and is a success in the log');
		$this->send('sale', 'free-paid', array('WP_PAYMETHOD' => 'free'));
		$this->same(10.0, (float) $this->orders('free-paid')[0]->get_total(), 'an amount counts for more than the payment method');
	}
	
	public function test_security_key_is_not_in_orders() {
		$option = 'warriorplus_for_wc_keys_removed';
		$this->send('sale', 'key', array('WP_SALEID' => 'key-test'));
		$order = $this->orders('key')[0];
		$data = $order->get_meta('_warriorplus_data');
		$this->check(!isset($data['WP_SECURITYKEY']) && strpos(serialize($order->get_meta_data()), 'test-key') === false, 'a new order does not hold the key');
		$this->same('key-test', $data['WP_SALEID'], 'but still the other fields');
		
		// An order as older versions made it
		$order->update_meta_data('_warriorplus_data', array_merge(array('WP_SECURITYKEY' => 'test-key'), $data));
		$order->save();
		$modified = $this->orders('key')[0]->get_date_modified()->getTimestamp();
		$before = get_option($option);
		delete_option($option);
		$this->plugin->order->remove_stored_security_keys();
		$order = $this->orders('key')[0];
		$this->same($data, $order->get_meta('_warriorplus_data'), 'the clean-up removes only the key from an old order');
		$this->same($modified, $order->get_date_modified()->getTimestamp(), 'without changing its date');
		$this->same('1', get_option($option), 'and remembers that it is done');
		$before === false ? delete_option($option) : null;
		$this->check((bool) has_action(WarriorPlus_For_WC_Log::CLEANUP_HOOK, array($this->plugin->order, 'remove_stored_security_keys')), 'it runs with the daily clean-up');
	}
	
	public function test_refund_that_WooCommerce_refuses() {
		$this->send('sale', 'norefund');
		$refuse = function() { throw new Exception('Refused'); };
		add_action('woocommerce_create_refund', $refuse);
		$status = $this->send('RFND', 'norefund');
		remove_action('woocommerce_create_refund', $refuse);
		$this->same(200, $status, 'still answers 200, as before');
		$this->same('failed', $this->last()->status, 'but is logged as failed');
	}
	
	public function test_sale_that_was_refunded_afterwards() {
		$this->send('sale', 'gone', array('WP_ITEM_NUMBER' => $this->run . '-gone'));
		$sale = $this->last();
		$this->make_product($this->run . '-gone');
		$this->send('RFND', 'gone', array('WP_ITEM_NUMBER' => $this->run . '-gone'));
		$this->same('warriorplus_refused', $this->code($this->plugin->ipn->retry($sale->id)), 'the sale cannot be retried');
		$this->same(0, count($this->orders('gone')), 'and makes no order');
	}
	
	public function test_cancelled_and_reactivated_subscription() {
		$this->send('CANCEL-REBILL', 'sub');
		$cancel = $this->last();
		$this->same('failed', $cancel->status, 'a cancellation without an order fails');
		$this->same('', $this->log->get_retry_refusal($cancel), 'and can be retried');
		$this->send('UNCANCEL-REBILL', 'sub');
		$uncancel = $this->last();
		$this->check($this->log->get_retry_refusal($cancel) !== '', 'but not after a newer reactivation');
		$this->same('', $this->log->get_retry_refusal($uncancel), 'which itself can be retried');
		
		if (class_exists('WC_Subscriptions_Manager')) {
			$this->send('sale', 'sub');
			$this->same(true, $this->plugin->ipn->retry($uncancel->id), 'the reactivation works once the order exists');
			$this->same('closed', $this->log->get($cancel->id)->status, 'and closes the outdated cancellation');
		}
	}
	
	public function test_strangers() {
		$before = $this->count_rows();
		delete_option(WarriorPlus_For_WC_Log::REFUSED_OPTION);
		$this->same(403, $this->send('sale', 'evil', array('WP_SECURITYKEY' => 'wrong')), 'a wrong key answers 403');
		$this->same(403, $this->send('sale', 'evil', array('WP_SECURITYKEY' => null)), 'a missing key answers 403');
		$this->same($before, $this->count_rows(), 'nothing is added to the log');
		$this->check($this->log->get_last_refused() > 0, 'only the time is remembered');
		
		$this->rate_limit = 0;
		$this->same(429, $this->send('sale', 'evil', array('WP_SECURITYKEY' => 'wrong')), 'too many requests answer 429');
		$this->same($before, $this->count_rows(), 'and add nothing with a wrong key');
		$this->same(429, $this->send('sale', 'limited'), 'also with the right key');
		$this->same('failed', $this->last()->status, 'but that one is logged');
		$this->same(true, $this->plugin->ipn->retry($this->last()->id), 'and can be retried');
	}
	
	public function test_site_without_security_key() {
		$this->key = '';
		$this->send('sale', 'nokey', array('WP_ITEM_NUMBER' => $this->run . '-nokey'));
		$entry = $this->last();
		$this->same('0', (string) $entry->verified, 'the entry is marked as not verified');
		$this->same('', $this->log->get_retry_refusal($entry), 'and can be retried, like the plugin accepts it');
		$this->key = 'test-key';
		$this->check($this->log->get_retry_refusal($entry) !== '', 'but not once a key is set');
	}
	
	public function test_incomplete_notifications() {
		$this->same(400, $this->send('sale', 'x', array('WP_TXNID' => null)), 'no transaction ID answers 400');
		$this->check($this->log->get_retry_refusal($this->last()) !== '', 'and cannot be retried');
		$this->same(400, $this->send('nonsense', 'type'), 'an unknown type answers 400');
		$this->same('failed', $this->last()->status, 'and is logged');
		$this->same(500, $this->send('sale', 'nomail', array('WP_BUYER_EMAIL' => '', 'WP_BUYER_NAME' => '')), 'a sale without an e-mail address answers 500');
		$this->check(strpos($this->last()->message, 'account could not be created') !== false, 'with the reason in the log');
	}
	
	public function test_interrupted_request() {
		$id = $this->log->start(wp_slash($this->data('sale', 'killed')), $this->product_id);
		$this->log->on_shutdown();
		$this->same('failed', $this->log->get($id)->status, 'is logged as failed at the end of the request');
	}
	
	public function test_screen() {
		$this->send('sale', '<b>x', array('WP_ITEM_NUMBER' => $this->run . '"><script>alert(1)</script>', 'WP_TXNID' => $this->run . '"\'&amp;'));
		$entry = $this->last();
		$screen = $this->plugin->log_screen;
		
		$user_id = wp_insert_user(array('user_login' => $this->run . 'sub', 'user_pass' => wp_generate_password(), 'user_email' => strtolower($this->run) . '-sub@example.test', 'role' => 'customer'));
		wp_set_current_user($user_id);
		foreach (array('retry', 'close') as $action) {
			$_POST = $_REQUEST = array('entry' => $entry->id, '_wpnonce' => wp_create_nonce("warriorplus_log_{$action}_{$entry->id}"));
			$this->same('wp_die', $this->outcome(array($screen, "handle_$action")), "a customer may not $action");
		}
		$this->same('', $this->render($screen), 'a customer does not see the screen');
		
		get_user_by('id', $user_id)->set_role('shop_manager');
		wp_set_current_user(0);
		wp_set_current_user($user_id);
		foreach (array('retry', 'close') as $action) {
			$_POST = $_REQUEST = array('entry' => $entry->id, '_wpnonce' => 'wrong');
			$this->same('wp_die', $this->outcome(array($screen, "handle_$action")), "a shop manager needs a valid nonce to $action");
		}
		$this->same('1', (string) $this->log->get($entry->id)->attempts, 'nothing has happened so far');
		
		$html = $this->render($screen);
		$this->check(strpos($html, $this->run) !== false, 'a shop manager sees the notification');
		$this->check(strpos($html, '<script') === false, 'and what was sent is escaped');
		
		$_POST = $_REQUEST = array('entry' => $entry->id, '_wpnonce' => wp_create_nonce('warriorplus_log_close_' . $entry->id));
		$this->same('redirect', $this->outcome(array($screen, 'handle_close')), 'a shop manager may mark it as solved');
		$entry = $this->log->get($entry->id);
		$this->same('closed', $entry->status, 'which closes it');
		$this->same('', (string) $entry->payload . $entry->buyer_email, 'and removes the details of the customer');
		wp_set_current_user(0);
		delete_transient('warriorplus_log_notice_' . $user_id);
	}
	
	public function test_privacy_tools() {
		$this->send('sale', 'privacy', array('WP_ITEM_NUMBER' => $this->run . '-p', 'WP_BUYER_EMAIL' => strtolower($this->run) . '-privacy@example.test'));
		$entry = $this->last();
		$email = $entry->buyer_email;
		$export = $this->log->export_personal_data($email);
		$this->same(1, count($export['data']), 'the export holds the failed notification');
		$this->check(in_array('Made Up Person', array_column($export['data'][0]['data'], 'value'), true), 'with the name');
		$result = $this->log->erase_personal_data($email);
		$this->check($result['items_removed'] && $result['done'], 'the eraser reports it removed something');
		$this->same(0, count($this->log->export_personal_data($email)['data']), 'and nothing is left');
		$this->check(strpos(wp_json_encode($this->log->get($entry->id)), 'privacy@') === false, 'in the whole entry');
	}
	
	public function test_table_is_made_cleaned_and_removed() {
		global $wpdb;
		
		// On a table of its own, so that the real log is left alone
		$prefix = $wpdb->prefix;
		$wpdb->prefix = $prefix . 'wpwctest_';
		$hide = function() { return 'none'; };
		
		try {
			add_filter('pre_option_' . WarriorPlus_For_WC_Log::DB_VERSION_OPTION, $hide);
			$this->log->install();
			remove_filter('pre_option_' . WarriorPlus_For_WC_Log::DB_VERSION_OPTION, $hide);
			$table = WarriorPlus_For_WC_Log::table();
			$this->same($table, $wpdb->get_var("SHOW TABLES LIKE '$table'"), 'an update makes the table without reactivation');
			$this->check((bool) wp_next_scheduled(WarriorPlus_For_WC_Log::CLEANUP_HOOK), 'and plans the clean-up');
			
			$old = $this->log->start(array('WP_TXNID' => 'old'), 1);
			$new = $this->log->start(array('WP_TXNID' => 'new'), 1);
			$dead = $this->log->start(array('WP_TXNID' => 'dead'), 1);
			$this->log->fail($new, 'x');
			$wpdb->update($table, array('received_at' => gmdate('Y-m-d H:i:s', time() - 91 * DAY_IN_SECONDS)), array('id' => $old));
			$wpdb->update($table, array('updated_at' => gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS)), array('id' => $dead));
			$this->same(2, $this->log->count_failed(), 'a request that was killed counts as failed');
			$this->log->cleanup();
			$this->same(null, $this->log->get($old), 'entries older than 90 days are deleted');
			$this->check((bool) $this->log->get($new), 'newer ones are kept');
			$this->same('failed', $this->log->get($dead)->status, 'the killed one is marked as failed');
			
			$this->key = '';
			for ($i = 0; $i < WarriorPlus_For_WC_Log::MAX_UNVERIFIED + 5; $i++) {
				$this->log->start(array('WP_TXNID' => 'flood'), 1);
			}
			$this->same((string) WarriorPlus_For_WC_Log::MAX_UNVERIFIED, $wpdb->get_var("SELECT COUNT(*) FROM $table WHERE verified = 0"), 'without a key the log cannot grow without limit');
			$this->check((bool) $this->log->get($new), 'and verified entries stay');
			$this->log->succeed($this->log->start(array('WP_TXNID' => 'done'), 1), '', 0);
			
			WarriorPlus_For_WC_Log::uninstall();
			$this->same(null, $wpdb->get_var("SHOW TABLES LIKE '$table'"), 'uninstalling removes the table');
			$this->same(false, get_option(WarriorPlus_For_WC_Log::DB_VERSION_OPTION), 'and the option');
			$this->same(false, wp_next_scheduled(WarriorPlus_For_WC_Log::CLEANUP_HOOK), 'and the planned clean-up');
		} finally {
			$wpdb->prefix = $prefix;
			$this->log->install();
		}
		$this->check($this->log->is_installed(), 'the real log works again');
	}
	
	public function test_missing_table_does_not_stop_a_sale() {
		add_filter('pre_option_' . WarriorPlus_For_WC_Log::DB_VERSION_OPTION, '__return_zero');
		$this->same(200, $this->send('sale', 'nolog'), 'answers 200');
		remove_filter('pre_option_' . WarriorPlus_For_WC_Log::DB_VERSION_OPTION, '__return_zero');
		$this->same(1, count($this->orders('nolog')), 'and makes the order');
	}
	
	// ---- Helpers ----
	
	private function email() {
		return strtolower($this->run) . '-buyer@example.test';
	}
	
	private function data($type, $txn, $changes = array()) {
		return array_filter(array_merge(array(
			'WP_SECURITYKEY' => 'test-key',
			'WP_ACTION' => $type,
			'WP_TXNID' => $this->txn($txn),
			'WP_ITEM_NUMBER' => $this->run,
			'WP_SALE_AMOUNT' => '10.00',
			'WP_BUYER_NAME' => 'Made Up Person',
			'WP_BUYER_EMAIL' => $this->email(),
			'WP_SOMETHING_ELSE' => 'not needed'
		), $changes), function($value) { return $value !== null; });
	}
	
	private function send($type, $txn, $changes = array()) {
		$_POST = wp_slash($this->data($type, $txn, $changes));
		try {
			return $this->plugin->ipn->receive($this->product_id);
		} finally {
			$_POST = array();
		}
	}
	
	private function last() {
		return $this->log->get_entries('', 1)[0];
	}
	
	private function count_rows() {
		return array_sum($this->log->count_by_status());
	}
	
	private function orders($txn) {
		return wc_get_orders(array('meta_key' => '_warriorplus_txn_id', 'meta_value' => $this->txn($txn), 'limit' => -1, 'type' => 'shop_order'));
	}
	
	private function ids($orders) {
		return array_map(function($order) { return $order->get_id(); }, $orders);
	}
	
	private function make_product($item) {
		$product = new WC_Product_Simple();
		$product->set_name('Test ' . $item);
		$product->set_regular_price('10');
		$product->update_meta_data('_warriorplus_product_id', $item);
		return $product->save();
	}
	
	private function make_subscription_product() {
		static $made = false;
		if ($made) {
			return;
		}
		$made = true;
		$product = new WC_Product_Subscription();
		$product->set_name('Test ' . $this->run . '-sub');
		$product->set_regular_price('10');
		foreach (array('_subscription_price' => '10', '_subscription_period' => 'month', '_subscription_period_interval' => '1', '_subscription_length' => '0', '_warriorplus_product_id' => $this->run . '-sub') as $key => $value) {
			$product->update_meta_data($key, $value);
		}
		$product->save();
	}
	
	private function code($result) {
		return is_wp_error($result) ? $result->get_error_code() : $result;
	}
	
	private function outcome($callback) {
		try {
			call_user_func($callback);
		} catch (RuntimeException $error) {
			return $error->getMessage();
		}
		return 'nothing';
	}
	
	private function render($screen) {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		set_current_screen('woocommerce_page_warriorplus-ipn-log');
		ob_start();
		$screen->render();
		return ob_get_clean();
	}
	
	private function same($expected, $actual, $name) {
		$this->check($expected === $actual, $name . ($expected === $actual ? '' : ' (expected ' . wp_json_encode($expected) . ', got ' . wp_json_encode($actual) . ')'));
	}
	
	private function check($ok, $name) {
		$ok ? $this->passed++ : $this->failed++;
		WP_CLI::log(($ok ? '  ok    ' : '  FAIL  ') . $name);
	}
}

(new WarriorPlus_Log_Tests())->run();
