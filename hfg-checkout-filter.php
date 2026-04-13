<?php
 
add_action('woocommerce_payment_complete', function ($order_id) {

    $order = wc_get_order($order_id);
    if (!$order || $order->get_payment_method() !== 'stripe') {
        return;
    }

    $payment_intent = $order->get_meta('_stripe_intent_id') ?: $order->get_transaction_id();

    //    These keys cover common Woo Stripe gateway versions.
    $stripe_customer_id = $order->get_meta('_stripe_customer_id');
    $stripe_pm_id       = $order->get_meta('_stripe_payment_method_id')         // new meta we’ll standardize on
                         ?: $order->get_meta('_stripe_payment_method')          // sometimes used
                         ?: $order->get_meta('_stripe_source_id');              // legacy "source" id


    if ((!$stripe_customer_id || !$stripe_pm_id) && $payment_intent) {
        try {
            if (!class_exists('\Stripe\Stripe')) {
                // Adjust the path to your Composer autoloader if needed
                require_once WP_CONTENT_DIR . '/mu-plugins/vendor/autoload.php';
            }

            // ⚠️ Put your secret in wp-config.php or env; avoid hardcoding in code.
            $stripe_secret = defined('STRIPE_SECRET_KEY') ? STRIPE_SECRET_KEY : 'sk_live_xxx';
            \Stripe\Stripe::setApiKey($stripe_secret);

            // Retrieve the PaymentIntent and pull ids
            $pi = \Stripe\PaymentIntent::retrieve($payment_intent);
            if (!$stripe_pm_id && !empty($pi->payment_method)) {
                // In most cases this is already a string like "pm_xxx"
                $stripe_pm_id = is_string($pi->payment_method) ? $pi->payment_method : ($pi->payment_method->id ?? null);
            }
            if (!$stripe_customer_id && !empty($pi->customer)) {
                $stripe_customer_id = is_string($pi->customer) ? $pi->customer : ($pi->customer->id ?? null);
            }

            // Fallback via latest charge if still missing
            if ((!$stripe_pm_id || !$stripe_customer_id) && !empty($pi->latest_charge)) {
                $ch = \Stripe\Charge::retrieve($pi->latest_charge);
                if (!$stripe_pm_id && !empty($ch->payment_method)) {
                    $stripe_pm_id = $ch->payment_method; // "pm_xxx" when available
                }
                if (!$stripe_customer_id && !empty($ch->customer)) {
                    $stripe_customer_id = $ch->customer; // "cus_xxx"
                }
            }
        } catch (\Throwable $e) {
            // Optional: log for debugging
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->warning('Stripe enrichment error: ' . $e->getMessage(), ['source' => 'myapp']);
            }
        }
    }

    if ($payment_intent) {
        $order->update_meta_data('_stripe_intent_id', $payment_intent);
    }
    if ($stripe_pm_id) {
        $order->update_meta_data('_stripe_payment_method_id', $stripe_pm_id);
    }
    if ($stripe_customer_id) {
        $order->update_meta_data('_stripe_customer_id', $stripe_customer_id);
    }

    // Optional extras that mirror your payload naming
    $order->update_meta_data('_payment_method', 'stripe');       // your own copy
    $order->update_meta_data('_payment_request_type', 'cc');     // your own copy
	$order->update_meta_data('_order_payment_method', 'bacs_card');
    // Save once after all updates
    $order->save();

    $payload = [
        'order_id'       => $order->get_id(),
        'status'         => $order->get_status(),        // processing/completed
        'payment_method' => 'stripe',
        'payment_data'   => [
            ['key' => 'payment_intent_id',     'value' => $payment_intent],
            ['key' => 'billing_email',         'value' => $order->get_billing_email()],
            ['key' => 'billing_first_name',    'value' => $order->get_billing_first_name()],
            ['key' => 'billing_last_name',     'value' => $order->get_billing_last_name()],
            ['key' => 'payment_method',        'value' => 'stripe'],
            ['key' => 'payment_request_type',  'value' => 'cc'],
            ['key' => 'payment_method_id',     'value' => $stripe_pm_id ?: null],
            ['key' => 'customer_id',           'value' => $stripe_customer_id ?: null],
        ],
        'meta_data'      => [
            ['key' => '_customer_username', 'value' => $order->get_meta('_customer_username')],
            ['key' => '_order_source',      'value' => $order->get_meta('_order_source')],
        ],
    ];

    $note_bits = [];
    if ($payment_intent)     $note_bits[] = "PI: $payment_intent";
    if ($stripe_pm_id)       $note_bits[] = "PM: $stripe_pm_id";
    if ($stripe_customer_id) $note_bits[] = "CUS: $stripe_customer_id";
    if ($note_bits) {
        $order->add_order_note('Stripe enrichment saved → ' . implode(' | ', $note_bits));
    }
});
