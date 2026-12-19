# WarriorPlus for WooCommerce

Seamlessly integrate WarriorPlus payments with your WooCommerce store. Automatically create orders, users, and handle refunds when customers purchase through WarriorPlus.

## Features

- **Automatic Order Creation** - Orders are created in WooCommerce when WarriorPlus payments are received
- **User Management** - Automatically creates WordPress user accounts for new customers
- **Refund Processing** - Handles refunds from WarriorPlus and updates WooCommerce orders
- **Subscription Support** - Cancel and reactivate subscriptions via WooCommerce Subscriptions
- **Product Variations** - Support for variable products with unique IPN URLs per variation
- **Affiliate Tracking** - Captures and stores affiliate ID information on orders
- **Admin Dashboard** - View WarriorPlus transaction details, search orders by transaction ID
- **Notification Log** - See which WarriorPlus notifications succeeded or failed, and retry a failed one
- **Secure IPN Processing** - Security key verification, rate limiting, and input validation

## Requirements

- WordPress 5.0+
- WooCommerce 3.0.0 - 8.0+
- PHP 7.2+
- SSL certificate (recommended)

### Optional

- WooCommerce Subscriptions (for subscription management features)

## Installation

1. Download the plugin and upload to `/wp-content/plugins/warriorplus-for-wc/`
2. Activate the plugin through the WordPress admin
3. Navigate to **WooCommerce → Settings → WarriorPlus for WC**
4. Enter your Security Key from WarriorPlus

## Configuration

### Plugin Settings

Go to **WooCommerce → Settings → WarriorPlus for WC** to configure:

| Setting | Description |
|---------|-------------|
| Security Key | Your WarriorPlus security key for IPN verification |
| Send New Account Email | Email new customers their login credentials |
| Affiliate ID Parameter | POST parameter name for affiliate ID (default: `WP_AFFID`) |

### Product Setup

1. Edit a WooCommerce product
2. Go to the **WarriorPlus** tab
3. Enter your WarriorPlus Product ID
4. Select the order status to set after payment (Processing or Completed)
5. Copy the generated IPN URL

### WarriorPlus Setup

1. Log into your WarriorPlus account
2. Go to your product settings
3. Find the IPN/Webhook settings
4. Paste the IPN URL from your product settings
5. Enter your Security Key
6. Save

## How It Works

```
Customer purchases on WarriorPlus
        ↓
WarriorPlus sends IPN to your site
        ↓
Plugin verifies security key
        ↓
Creates WordPress user (if new)
        ↓
Creates WooCommerce order
        ↓
Marks payment complete
        ↓
Sends order confirmation email
```

## IPN Endpoint

The plugin creates a custom endpoint for receiving IPN notifications:

- **Simple products:** `https://yoursite.com/warriorplus-ipn/{product_id}`
- **Variations:** `https://yoursite.com/warriorplus-ipn/{product_id}/{variation_id}`

## Supported Transaction Types

| Type | Action |
|------|--------|
| `sale` | Creates WooCommerce order |
| `refund`, `RFND` | Processes refund |
| `subscr_refunded` | Refunds the order of that payment |
| `subscr_created` | Creates the order and subscription, if the sale did not do so yet |
| `subscr_completed` | Creates an order for a later payment |
| `subscr_failed_invalid`, `subscr_failed_declined` | Adds a note to the order and subscription |
| `subscr_suspended` | Puts the subscription on hold |
| `subscr_reactivated` | Reactivates subscription |
| `subscr_ended` | Expires the subscription |
| `dispute` | Puts the order and its subscription on hold |
| `CANCEL-REBILL` | Cancels subscription |
| `subscr_cancelled` | Cancels subscription |
| `UNCANCEL-REBILL` | Reactivates subscription |

### Subscriptions

With [WooCommerce Subscriptions](https://woocommerce.com/products/woocommerce-subscriptions/), the sale of a subscription product also creates a subscription. WarriorPlus collects the payments: the subscription never plans or asks for a payment itself, and cancelling it in WooCommerce does not cancel it at WarriorPlus.

- Every payment gets its own order, linked to the subscription. The customer and shop manager get the usual e-mails for it.
- Without WooCommerce Subscriptions, or for other products, later payments still get an order. Messages that change the status of a subscription then have nothing to change.
- Orders from before version 1.4.0 do not get a subscription afterwards.
- Return `false` from the filter `warriorplus_for_wc_create_subscription` if you create subscriptions in another way.

### Disputes

A dispute (chargeback) puts the order on hold, once. WarriorPlus documents no message for the outcome: if you win, set the order back to its earlier status yourself; if WarriorPlus sends a refund, the order is refunded.

## Admin Features

### Orders

- WarriorPlus transaction details displayed on order pages
- Sortable "WarriorPlus Transaction" column in orders list
- Search orders by transaction ID

### Notification log

**WooCommerce → WarriorPlus log** lists the notifications WarriorPlus sent, with the result and the reason of a failure. The menu shows how many failed.

- **Retry** processes a failed notification again, after you solved the cause (for example a missing WarriorPlus Product ID). It uses the same code and duplicate check as a new notification, so a transaction that already has an order does not get a second one.
- **Mark as solved** closes a failed notification you handled in another way.
- A retry is refused when it could do harm: no transaction ID, a sale that WarriorPlus has refunded since, or a subscription change that a newer notification has reversed.
- Entries are deleted after 90 days. The customer's name, e-mail address and address are kept only while a notification is failed; they are removed when it succeeds or is closed. The security key is never stored.
- Notifications with a wrong or missing security key are not stored. The screen only shows when the last one arrived.
- Without a security key in the settings, anyone can send notifications. The log then keeps the newest 500 and marks them as "not verified".
- The log is part of WordPress's personal data export and erase tools, and is removed when you delete the plugin.

### Dashboard Widget

- Warns about failed notifications
- Shows recent WarriorPlus orders
- Quick access to filtered orders list

### User Profiles

- Flag users as "Referred via WarriorPlus"
- Track customer acquisition source

## Hooks & Filters

The plugin provides extensive hooks for customization:

### Actions

```php
// Before/after IPN processing
do_action('warriorplus_for_wc_before_ipn_processing', $post_data, $product_id);
do_action('warriorplus_for_wc_after_ipn_processing', $result, $post_data);

// Before/after order creation
do_action('warriorplus_for_wc_before_order_creation', $user_id, $product, $post_data);
do_action('warriorplus_for_wc_after_order_creation', $order, $post_data);

// Before/after user creation
do_action('warriorplus_for_wc_before_user_creation', $email, $name);
do_action('warriorplus_for_wc_after_user_creation', $user_id, $email);
```

### Filters

```php
// Modify customer data before order creation
add_filter('warriorplus_for_wc_customer_data', function($data, $post_data) {
    // Modify $data array
    return $data;
}, 10, 2);

// Change order status
add_filter('warriorplus_for_wc_sale_order_status', function($status, $product) {
    return 'completed';
}, 10, 2);

// Customize rate limiting
add_filter('warriorplus_for_wc_ipn_rate_limit', function($limit) {
    return 60; // requests per window
});

add_filter('warriorplus_for_wc_ipn_rate_window', function($seconds) {
    return 120; // window in seconds
});
```

```php
// Keep log entries for another number of days (default 90)
add_filter('warriorplus_for_wc_log_retention_days', function($days) {
    return 30;
});

// Store an extra field for retries (default: only the fields the plugin itself uses)
add_filter('warriorplus_for_wc_log_fields', function($fields) {
    $fields[] = 'WP_EXAMPLE';
    return $fields;
});

// Seconds to wait when another request is handling the same transaction
add_filter('warriorplus_for_wc_lock_timeout', function($seconds) {
    return 20;
});
```

## Troubleshooting

### Orders not being created

Look at **WooCommerce → WarriorPlus log** first: it gives the reason. Then:

1. Verify your Security Key matches in both plugin settings and WarriorPlus
2. Check that the WarriorPlus Product ID is set on your WooCommerce product
3. Enable `WP_DEBUG` and check `wp-content/debug.log` for IPN processing logs

### IPN URL returns 404

1. Go to **Settings → Permalinks**
2. Click "Save Changes" to flush rewrite rules

### Price mismatch warnings

The plugin validates that the sale amount is within 50% of the product price. Ensure your WarriorPlus and WooCommerce prices align.

The order total is the amount WarriorPlus sent (`WP_SALE_AMOUNT`), including any tax your shop charges. The order is saved in the currency WarriorPlus sent (`WP_SALE_CURRENCY`), or in US dollars if it sent none. Nothing is converted, so if your shop uses another currency, keep in mind that WooCommerce's sales reports add up the amounts of all orders without looking at their currency. A free sale (amount 0) becomes an order of 0. If the amount is missing, negative or not a number, the WooCommerce product price is used, in your shop's currency.

### Rate limiting

By default, the plugin limits IPN requests to 30 per minute per IP. If you're receiving many legitimate requests, increase the limit using the `warriorplus_for_wc_ipn_rate_limit` filter.

## Security

- **Security Key Verification** - Timing-safe comparison prevents timing attacks
- **Rate Limiting** - Protects against IPN flooding (configurable)
- **Input Validation** - All inputs are sanitized and validated
- **CSRF Protection** - Nonce verification on all admin forms
- **Idempotency** - Prevents duplicate orders from IPN retries
- **PII Redaction** - Sensitive data is redacted in debug logs

## Tests

The tests for the notification log run on your existing local development site, from the plugin folder, with [WP-CLI](https://wp-cli.org/):

```
wp eval-file tests/run.php
```

They use made-up data, block all e-mail and HTTP requests, and remove what they create. They refuse to run unless the environment type is `local` or `development`.

## Changelog

### 1.4.0
- Subscriptions: creates them, makes an order for every payment, and follows suspensions, reactivations, cancellations and endings
- Disputes put the order and its subscription on hold
- A refund of a later subscription payment refunds the order of that payment

### 1.3.1
- Refunds work with the names WarriorPlus documents: `refund` and `subscr_refunded`
- A refund is also matched by WarriorPlus's sale ID, and never without any ID
- Free sales become an order of 0 instead of the product price
- The security key is no longer saved with orders, and is removed from existing orders within a few days

### 1.3.0
- Added a log of WarriorPlus notifications, with retry (WooCommerce → WarriorPlus log)
- Notifications for the same transaction that arrive at the same moment no longer make two orders
- Orders now get the amount paid at WarriorPlus, instead of the WooCommerce product price
- Orders are saved in the currency of the WarriorPlus sale (US dollars), also when the shop uses another currency

### 1.2.2
- Version bump

### 1.2.1
- Added comprehensive security fixes
- Timing-safe security key comparison
- Rate limiting for IPN requests
- CSRF protection improvements
- Enhanced input validation

### 1.2.0
- Added debug logging with PII redaction
- HPOS (High-Performance Order Storage) compatibility
- Improved error handling

### 1.1.0
- Added product variations support
- Per-variation IPN URLs and settings

### 1.0.0
- Initial release

## License

GPL v2 or later

## Support

For bug reports and feature requests, please [open an issue](../../issues) on GitHub.
