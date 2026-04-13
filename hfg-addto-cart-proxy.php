<?php

use Automattic\WooCommerce\StoreApi\Utilities\CartController;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema;

add_action('rest_api_init', function () {
	register_rest_route('sbw/v1', '/add-to-cart', [
		'methods'             => 'POST',
		'callback'            => 'sbw_api_add_to_cart',
		'permission_callback' => '__return_true',
	]);
});

/**
 * Force WooCommerce session, customer, and cart objects to exist.
 */
function sbw_force_wc_session() {
	if ( ! defined('WOOCOMMERCE_CART') ) {
		define('WOOCOMMERCE_CART', true);
	}

	// Load Woo environment
	if ( function_exists('wc') ) {
		wc()->initialize_session();
	}

	// Make sure session handler exists
	if ( ! WC()->session ) {
		WC()->session = new \WC_Session_Handler();
		WC()->session->init();
	}

	// Ensure customer exists
	if ( ! WC()->customer ) {
		WC()->customer = new \WC_Customer( get_current_user_id(), true );
	}

	// Ensure cart exists
	if ( ! WC()->cart ) {
		WC()->cart = new \WC_Cart();
	}

	// Tie cart + session to ensure persistence
	if ( method_exists(WC()->cart, 'get_cart') ) {
		WC()->cart->get_cart();
	}
}

/**
 * Normalize number helper
 */
function sbw_api__normalize_number($v) {
	if ($v === null) return null;
	if (is_string($v)) {
		$v = trim(str_replace(',', '.', $v));
	}
	return is_numeric($v) ? (float)$v : null;
}

/**
 * Read sbw_weight from request body
 */
function sbw_api_read_weight_from_request(\WP_REST_Request $request) {
	foreach (['sbw_weight', 'sbwWeight', 'weight'] as $k) {
		$v = $request->get_param($k);
		if ($v !== null) {
			$n = sbw_api__normalize_number($v);
			if ($n !== null) return $n;
		}
	}
	return null;
}

/**
 * Validate sbw_weight against product meta
 */
function sbw_api_validate_weight_data($product_id, $variation_id, $weight_raw) {
	$weight = floatval($weight_raw);
	if ($weight <= 0) {
		return ['error' => 'Invalid weight.'];
	}

	$min = get_post_meta($product_id, '_sbw_min_weight', true);
	$max = get_post_meta($product_id, '_sbw_max_weight', true);
	$inc = get_post_meta($product_id, '_sbw_increments', true);

	if ($variation_id) {
		foreach (['_sbw_min_weight' => 'min', '_sbw_max_weight' => 'max', '_sbw_increments' => 'inc'] as $meta => $var) {
			$val = get_post_meta($variation_id, $meta, true);
			if ($val !== '') $$var = $val;
		}
	}

	if ($min !== '' && $weight < floatval($min)) {
		return ['error' => "Minimum weight is $min"];
	}
	if ($max !== '' && $weight > floatval($max)) {
		return ['error' => "Maximum weight is $max"];
	}
	if ($inc !== '' && floatval($inc) > 0) {
		$step = floatval($inc);
		$min_val = floatval($min ?: 0);
		$remainder = fmod($weight - $min_val, $step);
		if ($remainder > 0.0001 && abs($remainder - $step) > 0.0001) {
			return ['error' => "Weight must increase in increments of $step"];
		}
	}

	return ['sbw_weight' => $weight];
}

/**
 * Main Add to Cart Endpoint
 */
function sbw_api_add_to_cart(\WP_REST_Request $request) {
	sbw_force_wc_session();

	$product_id   = intval($request->get_param('product_id'));
	$variation_id = intval($request->get_param('variation_id'));
	$quantity     = intval($request->get_param('quantity')) ?: 1;

	$product = wc_get_product($variation_id ?: $product_id);
	if (!$product) {
		return new \WP_REST_Response(['error' => 'Invalid product ID'], 400);
	}

	$stock_qty = $product->get_stock_quantity();
	if (
		$product->get_stock_status() === 'outofstock' ||
		($stock_qty !== null && floatval($stock_qty) <= 0)
	) {
		return new \WP_REST_Response([
			'code'    => 'out_of_stock',
			'message' => 'This product is out of stock.',
		], 400);
	}

	if ($product->managing_stock() && !$product->backorders_allowed()) {
		$available_stock = floatval($product->get_stock_quantity());
		$existing_in_cart = 0;

		foreach (WC()->cart->get_cart() as $line) {
			$line_product_id = isset($line['product_id']) ? (int) $line['product_id'] : 0;
			$line_variation_id = isset($line['variation_id']) ? (int) $line['variation_id'] : 0;

			if ($line_product_id === $product_id && $line_variation_id === $variation_id) {
				$existing_in_cart += isset($line['quantity']) ? floatval($line['quantity']) : 0;
			}
		}

		if (($existing_in_cart + $quantity) > $available_stock) {
			return new \WP_REST_Response([
				'code'               => 'insufficient_stock',
				'message'            => 'Requested quantity exceeds available stock.',
				'available_stock'    => $available_stock,
				'requested_quantity' => ($existing_in_cart + $quantity),
			], 400);
		}
	}

	// Handle weight
	$weight_param = sbw_api_read_weight_from_request($request);
	$cart_item_data = [];

	if ($weight_param !== null && $weight_param > 0) {
		$validated = sbw_api_validate_weight_data($product_id, $variation_id, $weight_param);
		if (isset($validated['error'])) {
			return new \WP_REST_Response(['error' => $validated['error']], 400);
		}
		$cart_item_data['sbw_weight'] = (float)$validated['sbw_weight'];
		$cart_item_data['unique_key'] = md5(microtime(true) . wp_rand());
	}

	// Attempt add to cart
	$cart_item_key = WC()->cart->add_to_cart($product_id, $quantity, $variation_id, [], $cart_item_data);
	if (!$cart_item_key) {
		return new \WP_REST_Response([
			'code'    => 'add_to_cart_failed',
			'message' => 'Failed to add product to cart (invalid variation or session).',
		], 500);
	}

	// Persist session
	WC()->session->save_data();
	WC()->cart->calculate_totals();

	// Return cart data
	$items = [];
	foreach (WC()->cart->get_cart() as $key => $line) {
		$prod = $line['data'];
		$items[] = [
			'key'         => $key,
			'product_id'  => $line['product_id'],
			'name'        => $prod ? $prod->get_name() : '',
			'quantity'    => $line['quantity'],
			'sbw_weight'  => isset($line['sbw_weight']) ? (float)$line['sbw_weight'] : null,
			'price'       => $prod ? (float)wc_get_price_to_display($prod) : 0,
		];
	}

	return new \WP_REST_Response([
		'success' => true,
		'cart'    => [
			'items'  => $items,
			'totals' => WC()->cart->get_totals(),
		],
	]);
}
