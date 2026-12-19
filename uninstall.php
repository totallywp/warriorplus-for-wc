<?php
/**
 * Remove the notification log when the plugin is deleted
 *
 * @package WarriorPlus_For_WC
 */

// Exit if not called by WordPress
if (!defined('WP_UNINSTALL_PLUGIN')) {
	exit;
}

require_once plugin_dir_path(__FILE__) . 'includes/class-warriorplus-for-wc-log.php';

if (is_multisite()) {
	foreach (get_sites(array('fields' => 'ids', 'number' => 0)) as $warriorplus_for_wc_site_id) {
		switch_to_blog($warriorplus_for_wc_site_id);
		WarriorPlus_For_WC_Log::uninstall();
		restore_current_blog();
	}
} else {
	WarriorPlus_For_WC_Log::uninstall();
}
