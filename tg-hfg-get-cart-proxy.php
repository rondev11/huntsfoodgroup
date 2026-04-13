<?php
add_action('rest_api_init', function () {
    register_rest_route('wc/store/v1', '/get-cart', [
        'methods'  => 'GET',
        'callback' => 'get_cart_data_with_metadata',
        'permission_callback' => '__return_true',
    ]);
});

function _safe_fetch($src, $key, $default = '') {
    if (is_array($src) && array_key_exists($key, $src)) return $src[$key];
    if (is_object($src) && isset($src->$key)) return $src->$key;
    return $default;
}

/** Normalize any mixed array/object structure to associative array */
function _toarray($value) {
    return json_decode(json_encode($value), true);
}

/**
 * GET /wc/store/v1/get-cart
 */
function get_cart_data_with_metadata(WP_REST_Request $request) {
    try {
        // -------- Cart token --------
        $cart_token = $request->get_header('cart-token') ?: $request->get_param('cart-token');

        // -------- Shipping address (headers/params -> base location fallback) --------
        $base_loc = wc_get_base_location(); // ['country' => '..', 'state' => '..']
        $shipping_address = [
            'country'   => strtoupper(sanitize_text_field($request->get_param('shipping_country')   ?: $request->get_header('shipping-country')   ?: ($base_loc['country'] ?? ''))),
            'state'     => strtoupper(sanitize_text_field($request->get_param('shipping_state')     ?: $request->get_header('shipping-state')     ?: ($base_loc['state'] ?? ''))),
            'postcode'  => sanitize_text_field($request->get_param('shipping_postcode') ?: $request->get_header('shipping-postcode') ?: ''),
            'city'      => sanitize_text_field($request->get_param('shipping_city')     ?: $request->get_header('shipping-city')     ?: ''),
            'address_1' => sanitize_text_field($request->get_param('shipping_address_1')?: $request->get_header('shipping-address-1')?: ''),
            'address_2' => sanitize_text_field($request->get_param('shipping_address_2')?: $request->get_header('shipping-address-2')?: ''),
        ];
        $requested_rate_id = sanitize_text_field($request->get_param('shipping_rate_id') ?: $request->get_header('shipping-rate-id'));

        // -------- Load current cart from Store API internally --------
        $store_request = new WP_REST_Request('GET', '/wc/store/v1/cart');
        if ($cart_token) {
            // Store API expects Cart-Token (case-insensitive), pass through
            $store_request->set_header('Cart-Token', $cart_token);
        }
        $response = rest_do_request($store_request);
        if (is_wp_error($response)) {
            return restrespond(false, 'Failed to load cart from Store API.', $response->get_error_message());
        }

        // Normalize response
        $server   = rest_get_server();
        $data_raw = $server->response_to_data($response, false);
        $data     = _toarray($data_raw);

        $items = isset($data['items']) && is_array($data['items']) ? $data['items'] : [];
        if (!$items) {
            return new WP_REST_Response([
			'success' => true, 
			'cart_items' => [], 
			'discounts' => [
				'total_discount' => 0, 
				'applied_rules' => []
			], 
			'shipping_rates' => [], 
			'tax_info' => [
				'prices_include_tax' => wc_prices_include_tax(), 
				'breakdown_by_rate' => [], 
				'total_tax' => 0
			], 
			'tax_lines' => [], 
			'totals' => [
				'subtotal' => 0, 
				'subtotal_after_discount' => 0, 
				'shipping_total' => 0, 
				'tax_total' => 0, 
				'grand_total' => 0
			]
			], 200);
        }

        // -------- Ensure customer/shipping context (affects rates/taxes) --------
        if (function_exists('WC') && WC()->customer) {
            $cust = WC()->customer;
            // Set shipping (and billing fallback) so shipping/tax lookups are correct
            $cust->set_shipping_country($shipping_address['country'] ?: ($base_loc['country'] ?? ''));
            $cust->set_shipping_state($shipping_address['state'] ?: ($base_loc['state'] ?? ''));
            $cust->set_shipping_postcode($shipping_address['postcode']);
            $cust->set_shipping_city($shipping_address['city']);
            $cust->set_shipping_address($shipping_address['address_1']);
            $cust->set_shipping_address_2($shipping_address['address_2']);

            // Billing fallback (some gateways/methods read billing)
            if (!$cust->get_billing_country()) {
                $cust->set_billing_country($cust->get_shipping_country());
                $cust->set_billing_state($cust->get_shipping_state());
                $cust->set_billing_postcode($cust->get_shipping_postcode());
                $cust->set_billing_city($cust->get_shipping_city());
                $cust->set_billing_address($cust->get_shipping_address());
                $cust->set_billing_address_2($cust->get_shipping_address_2());
            }
            $cust->save();
        }

        // -------- Discount calculation (existing logic kept) --------
        // Check if current user is allowed discounts (user-level ACF field)
        $user_allowed_discounts = function_exists('hfg_is_user_discount_allowed') ? hfg_is_user_discount_allowed() : true;

        // Only load YayPricing rules if user is allowed discounts
        // $rules = $user_allowed_discounts ? get_option('yaydp_product_pricing_rules', []) : [];
        $rules = []; // Currently disabled, but respects user exclusion when enabled
        $discount_results = [];
        $total_discount = 0.0;

        foreach ($rules as $rule) {
            if (empty($rule['is_enabled'])) continue;
            $rule_discount = calculate_rulediscount($rule, $items);
            if (!empty($rule_discount['applicable'])) {
                $discount_results[] = $rule_discount;
                $total_discount += (float) $rule_discount['discount_amount'];
            }
        }

        // Apply discounts (keeps items as arrays, augment them)
        $cart_items_with_discounts = apply_discounts_items($items, $discount_results);

        // -------- Normalize per-item monetary fields from Store API totals (authoritative) --------
        foreach ($cart_items_with_discounts as &$item) {
            $totals = isset($item['totals']) && is_array($item['totals']) ? $item['totals'] : [];
            // Store API provides line_subtotal/line_total and *_tax values in minor units already summed for qty
            $line_total      = (float) (_safe_fetch($totals, 'line_total', 0));        // excl discounts applied by WC coupons (but we’re doing our custom discounts)
            $line_total_tax  = (float) (_safe_fetch($totals, 'line_total_tax', 0));
            $qty             = (int)   (_safe_fetch($item, 'quantity', 1));
            $product_id      = (int)   (_safe_fetch($item, 'product_id', 0));
			$pid = $item['id'];

            // If Store API didn’t include totals for some reason, fall back safely
            if ($line_total <= 0 && isset($item['prices']) && is_array($item['prices'])) {
                $prices      = (array) $item['prices'];
                $unit_price  = (float) (_safe_fetch($prices, 'price', 0));
                $line_total  = round($unit_price * max(1, $qty), 2);
            }

            // Tax total per item (prefer explicit)
            $item_tax_total = $line_total_tax;
            if ($item_tax_total <= 0 && !empty($item['taxes']) && is_array($item['taxes'])) {
                $item_tax_total = array_sum(array_map('floatval', $item['taxes']));
            }

            $item['product_id']     = $product_id;
            $item['quantity']       = $qty;
            $item['line_total']     = round($line_total, 2);
            $item['tax_total']      = round($item_tax_total, 2);
            $item['total_with_tax'] = round($item['line_total'] + $item['tax_total'], 2);
			$is_weighted = function_exists('get_field') ? get_field('is_weighted', $pid) : get_post_meta($pid, 'is_weighted', true);
            $has_weighted = (!empty($is_weighted) || $is_weighted == 'y');
			
			
			$custom_meta = [
				'is_weighted' => $has_weighted, 
				'_sbw_min_weight' =>  get_post_meta($pid, '_sbw_min_weight', true),
				'_sbw_max_weight' => get_post_meta($pid, '_sbw_max_weight', true),
				'_sbw_increments' => get_post_meta($pid, '_sbw_increments', true),
			];

			// Ensure the 'extensions' key exists and is an array
			if (!isset($item['extensions']) || !is_array($item['extensions'])) {
				$item['extensions'] = [];
			}

			// Add your custom meta inside "extensions"
			$item['extensions']['product-meta']['meta_data'] = $custom_meta;
			
        }
        unset($item);

        // -------- Subtotals before & after custom discounts --------
        $cart_subtotal = 0.0;
        foreach ($cart_items_with_discounts as $it) {
            $cart_subtotal += (float) ($it['line_total'] ?? 0);
        }
        $discount_total = min((float)$total_discount, (float)$cart_subtotal);
        $subtotal_after_discount = max(0.0, $cart_subtotal - $discount_total);

        // -------- Build shipping packages & rates --------
        $shipping_rates_output = [];
        $shipping_cost_ex_tax  = 0.0;
        $shipping_tax_total    = 0.0;
        $prices_include_tax    = (bool) wc_prices_include_tax();

        if (function_exists('WC') && WC()->shipping()) {
            $shipping = WC()->shipping;

            // Single package mirroring cart contents
            $package = [
                'contents'       => [],
                'contents_cost'  => 0,
                'destination'    => [
                    'address_1' => $shipping_address['address_1'] ?? '',
                    'address_2' => $shipping_address['address_2'] ?? '',
                    'city'      => $shipping_address['city'] ?? '',
                    'state'     => $shipping_address['state'] ?? ($base_loc['state'] ?? ''),
                    'postcode'  => $shipping_address['postcode'] ?? '',
                    'country'   => $shipping_address['country'] ?? ($base_loc['country'] ?? ''),
                ],
            ];

            foreach ($cart_items_with_discounts as $key => $it) {
                $pid = (int) ($it['product_id'] ?? 0);
                if (!$pid) continue;
                $product = wc_get_product($pid);
                if (!$product instanceof WC_Product) continue;

                $qty        = max(1, (int)($it['quantity'] ?? 1));
                $line_total = (float)($it['line_total'] ?? 0);

                $package['contents'][$key] = [
                    'data'          => $product,
                    'quantity'      => $qty,
                    'line_total'    => $line_total,
                    'line_subtotal' => $line_total,
                ];
                $package['contents_cost'] += $line_total;
            }

            $packages = [$package];
            $shipping->calculate_shipping($packages);
            $packages_with_rates = $shipping->get_packages();

            if (!empty($packages_with_rates) && is_array($packages_with_rates)) {
                foreach ($packages_with_rates as $pkg_index => $pkg) {
                    $destination = isset($pkg['destination']) ? $pkg['destination'] : [];
                    $items_list  = [];
                    $items_label = [];

                    if (!empty($pkg['contents']) && is_array($pkg['contents'])) {
                        foreach ($pkg['contents'] as $key => $content_item) {
                            if (!isset($content_item['data'])) continue;
                            /** @var WC_Product $p */
                            $p   = $content_item['data'];
                            $qty = (int) ($content_item['quantity'] ?? 1);
                            $name = method_exists($p, 'get_name') ? $p->get_name() : ('#' . $p->get_id());
                            $items_list[] = ['key' => $key, 'name' => $name, 'quantity' => $qty];
                            $items_label[] = sprintf('%s × %d', $name, $qty);
                        }
                    }

                    $rates_list = [];
                    $rates = isset($pkg['rates']) && is_array($pkg['rates']) ? $pkg['rates'] : [];

                    foreach ($rates as $rate_id => $rate_obj) {
                        if (!($rate_obj instanceof WC_Shipping_Rate)) continue;

                        $taxes = (array) $rate_obj->get_taxes(); // array of strings
                        $tax_total = array_sum(array_map('floatval', $taxes));

                        $rates_list[] = [
                            'rate_id'                     => (string) $rate_id,                   // e.g., "flat_rate:3"
                            'name'                        => $rate_obj->get_label(),
                            'description'                 => '',
                            'delivery_time'               => '',
                            'price'                       => (string) round((float)$rate_obj->get_cost(), 2),
                            'taxes'                       => (string) round((float)$tax_total, 2),
                            'instance_id'                 => (int) $rate_obj->get_instance_id(),
                            'method_id'                   => $rate_obj->get_method_id(),
                            'meta_data'                   => [
                                ['key' => 'Items', 'value' => implode(', ', $items_label)]
                            ],
                            'selected'                    => false,
                            'currency_code'               => get_woocommerce_currency(),
                            'currency_symbol'             => get_woocommerce_currency_symbol(),
                            'currency_minor_unit'         => wc_get_price_decimals(),
                            'currency_decimal_separator'  => wc_get_price_decimal_separator(),
                            'currency_thousand_separator' => wc_get_price_thousand_separator(),
                            'currency_prefix'             => get_woocommerce_currency_symbol(),
                            'currency_suffix'             => '',
                        ];
                    }

                    // Select requested rate if present
                    if (!empty($requested_rate_id) && !empty($rates_list)) {
                        foreach ($rates_list as &$r) {
                            if ((string)$r['rate_id'] === (string)$requested_rate_id) {
                                $r['selected'] = true;
                                $shipping_cost_ex_tax = (float)$r['price'];
                                $shipping_tax_total   = (float)$r['taxes'];
                                break;
                            }
                        }
                        unset($r);
                    }

                    // Otherwise select first available
                    if (!empty($rates_list) && !array_filter($rates_list, fn($x) => !empty($x['selected']))) {
                        $rates_list[0]['selected'] = true;
                        $shipping_cost_ex_tax = (float)$rates_list[0]['price'];
                        $shipping_tax_total   = (float)$rates_list[0]['taxes'];
                    }

                    $shipping_rates_output[] = [
                        'package_id'     => $pkg_index,
                        'name'           => 'Shipment ' . ($pkg_index + 1),
                        'destination'    => $destination,
                        'items'          => $items_list,
                        'shipping_rates' => $rates_list,
                    ];
                }
            }
        }

        // -------- Tax totals (items + shipping) --------
        $items_tax_total = 0.0;
        foreach ($cart_items_with_discounts as $it) {
            $items_tax_total += (float) ($it['tax_total'] ?? 0.0);
        }
        $total_tax = round($items_tax_total + $shipping_tax_total, 2);

        // -------- Tax lines (try WC cart, fallback aggregate) --------
        $tax_lines = [];
        if (function_exists('WC') && WC()->cart && !WC()->cart->is_empty()) {
            WC()->cart->calculate_totals(); 
            $tax_totals = WC()->cart->get_tax_totals();
            if (!empty($tax_totals) && is_array($tax_totals)) {
                foreach ($tax_totals as $rate_code => $tax_obj) {
					
					$rate_id     = 0;
					$rate_label  = isset($tax_obj->label) ? $tax_obj->label : $rate_code;
					$tax_amount  = isset($tax_obj->amount) ? (float) $tax_obj->amount : 0;

					if (isset($tax_obj->rate_id)) {
						$rate_id = (int) $tax_obj->rate_id;
					} elseif (isset($tax_obj->tax_rate_id)) {
						$rate_id = (int) $tax_obj->tax_rate_id;
					} elseif (isset($tax_obj->id)) {
						$rate_id = (int) $tax_obj->id;
					}

					$rate_row = '';

					if ($rate_id > 0) {
						$rate_row = WC_Tax::get_rate_percent($rate_id);
					}

					if (empty($rate_row)) {
						if (isset($tax_obj->formatted_rate) && $tax_obj->formatted_rate !== '') {
							$rate_row = $tax_obj->formatted_rate;
						} elseif (isset($tax_obj->rate) && $tax_obj->rate !== '') {
							$rate_row = $tax_obj->rate;
						} elseif (isset($tax_obj->tax_rate) && $tax_obj->tax_rate !== '') {
							$rate_row = $tax_obj->tax_rate;
						}
					}

					if (empty($rate_row) && $rate_id > 0) {
						global $wpdb;
						$rate_row = $wpdb->get_var(
							$wpdb->prepare("SELECT tax_rate FROM {$wpdb->prefix}woocommerce_tax_rates WHERE tax_rate_id = %d", $rate_id)
						);
					}

					$rate_row = $rate_row !== '' ? number_format((float) $rate_row, 4, '.', '') : '0.0000';

					$name_prefix = (stripos($rate_label, 'tax') === false) ? 'VAT ' : '';
					$tax_name    = $name_prefix . $rate_label;

					$tax_lines[] = [
						'name'  => $tax_name,
						'rate'  => (string) $rate_row,
						'price' => wc_format_decimal($tax_amount, wc_get_price_decimals()),
					];
                }
            }
        }
        if (empty($tax_lines)) {
            $tax_lines[] = ['name' => 'Tax','rate' => '0', 'price' => '0'];
        }

        // -------- Tax breakdown by rate (best-effort from item taxes + shipping) --------
        $tax_breakdown_by_rate = [];
        foreach ($cart_items_with_discounts as $it) {
            if (!empty($it['taxes']) && is_array($it['taxes'])) {
                foreach ($it['taxes'] as $k => $v) {
                    $tax_breakdown_by_rate[$k] = ($tax_breakdown_by_rate[$k] ?? 0) + (float)$v;
                }
            } elseif (!empty($it['line_total_tax'])) {
                $tax_breakdown_by_rate['items'] = ($tax_breakdown_by_rate['items'] ?? 0) + (float)$it['line_total_tax'];
            }
        }
        if ($shipping_tax_total > 0) {
            $tax_breakdown_by_rate['shipping'] = ($tax_breakdown_by_rate['shipping'] ?? 0) + (float)$shipping_tax_total;
        }
        if (empty($tax_breakdown_by_rate)) {
            $tax_breakdown_by_rate = ['1' => round($total_tax, 2)];
        } else {
            foreach ($tax_breakdown_by_rate as $k => $v) {
                $tax_breakdown_by_rate[$k] = round((float)$v, 2);
            }
        }
        $tax_info = [
            'prices_include_tax' => (bool) $prices_include_tax,
            'breakdown_by_rate'  => $tax_breakdown_by_rate,
            'total_tax'          => round($total_tax, 2),
        ];

        // -------- Totals --------
        $shipping_total = round($shipping_cost_ex_tax + $shipping_tax_total, 2);
		
		$gateways = WC()->payment_gateways()->get_available_payment_gateways();
		$payment_methods = [];

		foreach ($gateways as $gateway_id => $gateway) {
			$payment_methods[] = $gateway_id; // "stripe", "cod", "bacs", etc.
		}

		$release		= WC()->session->get('u_order_release');
		if (empty($release) || $release === '0') {
			$release_status = 'hold';
		} else {
			$release_status = 'release';
		}

        return new WP_REST_Response([
            'success'       => true,
            'cart_items'    => $cart_items_with_discounts,
            'discounts'     => [
                'total_discount' => round($discount_total, 2),
                'applied_rules'  => $discount_results,
            ],
            '_payment_method' => $payment_methods,
            'u_order_release' => $release_status,
            'shipping_rates' => $shipping_rates_output,
            'tax_info'       => $tax_info,
            'tax_lines'      => $tax_lines,
            'totals'         => [
                'subtotal'                 => round($cart_subtotal, 2),
                'subtotal_after_discount'  => round($subtotal_after_discount, 2),
                'shipping_total'           => $shipping_total,
                'tax_total'                => round($total_tax, 2),
                'grand_total'              => round($subtotal_after_discount + $shipping_total + $total_tax, 2),
            ],
        ], 200);

    } catch (Throwable $e) {
        return new WP_REST_Response([
            'success' => false,
            'message' => 'Calculation failed.',
            'error'   => $e->getMessage(),
            'trace'   => defined('WP_DEBUG') && WP_DEBUG ? $e->getTraceAsString() : null,
        ], 200);
    }
}


function calculate_rulediscount($rule, $cart_items) {
    $rule_type = $rule['type'] ?? '';
    switch ($rule_type) {
        case 'buy_x_get_y':
            return calculate_buy_xgety_discount($rule, $cart_items);
        case 'bulk_pricing':
            return function_exists('calculate_bulk_pricing_discount') ? calculate_bulk_pricing_discount($rule, $cart_items) : array('applicable' => false, 'discount_amount' => 0);
        case 'simple_adjustment':
            return function_exists('calculate_simple_adjustment_discount') ? calculate_simple_adjustment_discount($rule, $cart_items) : array('applicable' => false, 'discount_amount' => 0);
        default:
            return array('applicable' => false, 'discount_amount' => 0);
    }
}

function calculate_buy_xgety_discount($rule, $cart_items) {
    $buy_products = $rule['buy_products']['filters'][0]['value'] ?? array();
    $get_products = $rule['get_products']['filters'][0]['value'] ?? array();
    $pricing = $rule['pricing'] ?? array();
    $required_quantity = $rule['buy_products']['filters'][0]['quantity'] ?? 1;
    $get_quantity = $rule['get_products']['filters'][0]['quantity'] ?? 1;
    $discount_value = $pricing['value'] ?? 100;
    $discount_type = $pricing['type'] ?? 'percentage_discount';
    $repeat = $pricing['repeat'] ?? 1;
    $effect_type = $pricing['affected_items']['effect_type'] ?? 'lowest_price';
    $affected_items_type = $pricing['affected_items']['type'] ?? 'whole_bundle';

    $buy_product_ids = array_map(function($item) {
        return (int)(is_array($item) && isset($item['value']) ? $item['value'] : $item);
    }, $buy_products);

    $qualifying_quantity = 0;
    foreach ($cart_items as $item) {
        if (in_array($item['product_id'], $buy_product_ids)) {
            $qualifying_quantity += $item['quantity'];
        }
    }

    if ($qualifying_quantity < $required_quantity) {
        return array('applicable' => false, 'discount_amount' => 0);
    }

    $free_sets = floor($qualifying_quantity / $required_quantity);
    $total_free_items = $free_sets * $get_quantity;
    $discount_amount = 0;

    $discountable_items = [];
    foreach ($cart_items as $item) {
        $product = wc_get_product($item['product_id']);
        if ($product) {
            $discountable_items[] = [
                'product_id' => $item['product_id'],
                'price' => (float)$product->get_price(),
                'quantity' => (int)$item['quantity']
            ];
        }
    }

    usort($discountable_items, function($a, $b) {
        return $a['price'] <=> $b['price'];
    });

    $items_to_discount = min($total_free_items, array_sum(array_column($discountable_items, 'quantity')));
    foreach ($discountable_items as $item) {
        if ($items_to_discount <= 0) break;
        $discount_qty = min($items_to_discount, $item['quantity']);
        $discount_amount += $item['price'] * $discount_qty * ($discount_value / 100);
        $items_to_discount -= $discount_qty;
    }

    return [
        'applicable' => true,
        'rule_id' => $rule['rule_id'] ?? null,
        'rule_name' => $rule['name'] ?? null,
        'discount_amount' => $discount_amount,
        'free_items' => $total_free_items,
        'qualifying_quantity' => $qualifying_quantity,
        'pricing_details' => [
            'buy_quantity' => $required_quantity,
            'get_quantity' => $get_quantity,
            'discount_type' => $discount_type,
            'discount_value' => $discount_value,
            'effect_type' => $effect_type,
            'repeat' => $repeat,
        ],
    ];
}

function apply_discounts_items($cart_items, $discount_results) {
    foreach ($cart_items as &$item) {
        $product = function_exists('wc_get_product') ? wc_get_product($item['id']) : null; 
        $item['original_price'] = $product ? (float) $product->get_price() : (float) ($item['price'] ?? 0);
        $item['discounted_price'] = $item['original_price'];
        $item['discount_amount'] = 0;
        $item['applied_rules'] = [];

        foreach ($discount_results as $rule_result) {
            if (!empty($rule_result['applicable'])) {
                $item['applied_rules'][] = $rule_result['rule_name'] ?? '';
            }
        }
    }
    unset($item);
    return $cart_items;
}

/* ------- small helper - respond uniform error format ------- */
function restrespond($success, $message = '', $error = null) {
    $payload = ['success' => $success, 'message' => $message];
    if ($error) $payload['error'] = $error;
    return new WP_REST_Response($payload, 200);
}
