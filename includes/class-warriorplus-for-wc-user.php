<?php
/**
 * User class for WarriorPlus for WC
 *
 * @package WarriorPlus_For_WC
 * @since   1.0.0
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
	exit;
}

class WarriorPlus_For_WC_User {
	
	/**
	 * Why the last create_or_get_user() call failed, for the notification log
	 *
	 * @var string
	 */
	private $last_error = '';
	
	/**
	 * Get the reason the last create_or_get_user() call failed
	 *
	 * @return string
	 */
	public function get_last_error() {
		return $this->last_error;
	}
	
	/**
	 * Create or get WordPress user
	 *
	 * @param string $email Email address
	 * @param string $first_name First name
	 * @param string $last_name Last name
	 * @return int|false User ID or false on failure
	 */
	public function create_or_get_user($email, $first_name, $last_name) {
		$this->last_error = '';
		
		// Hook: Before user creation/retrieval process
		do_action('warriorplus_for_wc_before_user_process', $email, $first_name, $last_name);
		
		// Check if user exists
		$user = get_user_by('email', $email);
		
		if ($user) {
			// Hook: User already exists
			do_action('warriorplus_for_wc_user_exists', $user, $email, $first_name, $last_name);
			
			// Hook: Allow filtering of existing user ID
			$user_id = apply_filters('warriorplus_for_wc_existing_user_id', $user->ID, $user, $email, $first_name, $last_name);
			
			return $user_id;
		}
		
		// Hook: Before new user creation
		do_action('warriorplus_for_wc_before_user_creation', $email, $first_name, $last_name);
		
		// Generate username from email
		$username = sanitize_user(current(explode('@', $email)), true);
		$counter = 1;
		$username_check = $username;
		
		while (username_exists($username_check)) {
			$username_check = $username . $counter;
			$counter++;
		}
		
		$username = $username_check;
		
		// Hook: Allow filtering of username
		$username = apply_filters('warriorplus_for_wc_new_username', $username, $email, $first_name, $last_name);
		
		// Generate random password
		$password = wp_generate_password(12, true);
		
		// Hook: Allow filtering of password
		$password = apply_filters('warriorplus_for_wc_new_user_password', $password, $username, $email, $first_name, $last_name);
		
		// Create user
		$user_id = wp_create_user($username, $password, $email);
		
		if (is_wp_error($user_id)) {
			$this->last_error = sprintf(
				/* translators: %s: reason given by WordPress */
				__('The customer account could not be created: %s', 'warriorplus-for-wc'),
				$user_id->get_error_message()
			);
			// Hook: User creation failed
			do_action('warriorplus_for_wc_user_creation_error', $user_id, $username, $email, $first_name, $last_name);
			return false;
		}
		
		// Hook: After user created but before user data update
		do_action('warriorplus_for_wc_user_created', $user_id, $username, $email, $first_name, $last_name);

		// Mark user as referred/created via WarriorPlus
		update_user_meta($user_id, '_warriorplus_referred', '1');
		
		// Prepare user data for update
		$user_data = array(
			'ID' => $user_id,
			'first_name' => $first_name,
			'last_name' => $last_name,
			'display_name' => $first_name . ' ' . $last_name
		);
		
		// Hook: Allow filtering of user data before update
		$user_data = apply_filters('warriorplus_for_wc_user_data', $user_data, $user_id, $email, $first_name, $last_name);
		
		// Update user data
		wp_update_user($user_data);
		
		// Hook: After user data updated
		do_action('warriorplus_for_wc_user_data_updated', $user_id, $user_data, $email, $first_name, $last_name);
		
		// Send account details to new user
		$send_email = warriorplus_for_wc()->settings->send_new_account_email();
		
		// Hook: Allow filtering of whether to send new account email
		$send_email = apply_filters('warriorplus_for_wc_send_new_account_email', $send_email, $user_id, $email, $first_name, $last_name);
		
		if ($send_email) {
			// Hook: Before sending new account email
			do_action('warriorplus_for_wc_before_new_account_email', $user_id, $email, $first_name, $last_name);
			
			wp_new_user_notification($user_id, null, 'user');
			
			// Hook: After sending new account email
			do_action('warriorplus_for_wc_after_new_account_email', $user_id, $email, $first_name, $last_name);
		}
		
		// Hook: After user creation process completes
		do_action('warriorplus_for_wc_after_user_creation', $user_id, $username, $email, $first_name, $last_name);
		
		return $user_id;
	}
} 