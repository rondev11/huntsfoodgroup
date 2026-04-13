<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Ensure WooCommerce session/cart are initialized in REST.
 */
function sbw_bootstrap_cart_for_rest() {
	if ( function_exists( 'wc_load_cart' ) ) {
		wc_load_cart();
	}
	if ( null === WC()->session ) {
		if ( class_exists( 'WC_Session_Handler' ) ) {
			WC()->session = new WC_Session_Handler();
			if ( method_exists( WC()->session, 'init' ) ) {
				WC()->session->init();
			}
		}
	}
	if ( null === WC()->customer ) {
		WC()->customer = new WC_Customer( get_current_user_id(), true );
	}
	if ( null === WC()->cart ) {
		WC()->cart = new WC_Cart( WC()->session );
	}
}

/**
 * Persist + recalc + store cookies.
 */
function sbw_recalc_and_persist( WC_Cart $cart, array &$debug = null ) {
	$cart->calculate_totals( true );
	if ( method_exists( $cart, 'set_session' ) ) {
		$cart->set_session();
	}
	if ( method_exists( $cart, 'maybe_set_cart_cookies' ) ) {
		$cart->maybe_set_cart_cookies();
	}
	if ( is_array( $debug ) ) {
		$debug['cart_recalculated'] = true;
	}
}

/**
 * Update cart line weight in cart_item_data and mirror to runtime product.
 * (No post meta writes; cart-only.)
 */
function sbw_update_weight_on_cart_item( array $cart_item, float $new_weight, array &$did_update, array &$debug ) : array {
	$formatted = number_format( $new_weight, 3, '.', '' ); // 3dp if you sell by kg with grams, adjust if needed

	if ( ! isset( $cart_item['cart_item_data'] ) || ! is_array( $cart_item['cart_item_data'] ) ) {
		$cart_item['cart_item_data'] = [];
	}
	$cart_item['cart_item_data']['sbw_weight'] = $formatted;  // authoritative string
	$cart_item['sbw_weight'] = (float) $formatted;            // numeric helper

	$did_update['cart_item_data'] = true;
	$did_update['weight'] = true;

	// Ensure we have a stable "base unit price" snapshot (raw ex-tax, sale-aware) so we don't multiply twice.
	if ( ! isset( $cart_item['sbw_unit_price'] ) ) {
		if ( isset( $cart_item['data'] ) && is_object( $cart_item['data'] ) && method_exists( $cart_item['data'], 'get_price' ) ) {
			$cart_item['sbw_unit_price'] = (float) $cart_item['data']->get_price(); // raw price, sale-aware, ex-tax
		}
	}

	// Mirror weight onto the runtime product so shipping/rules that use weight see it.
	if ( isset( $cart_item['data'] ) && is_object( $cart_item['data'] ) && method_exists( $cart_item['data'], 'set_weight' ) ) {
		try {
			$cart_item['data']->set_weight( (string) $formatted );
			$debug['product_set_weight_in_memory'] = true;
		} catch ( Exception $e ) {
			$debug['errors'][] = 'product->set_weight failed: ' . $e->getMessage();
		}
	} else {
		$debug['errors'][] = 'Product object not available or does not support set_weight().';
	}

	return $cart_item;
}

/**
 * Core pricing hook: on each totals calc, convert unit price to price-per-weight.
 * Uses the saved raw base unit price to avoid compounding.
 */
 /*
 
 Breaks HFG code
add_action( 'woocommerce_before_calculate_totals', function( $cart ) {
	if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
		return;
	}
	if ( ! $cart instanceof WC_Cart ) {
		return;
	}

	foreach ( $cart->get_cart() as $key => $cart_item ) {
		if ( empty( $cart_item['data'] ) || ! is_object( $cart_item['data'] ) ) {
			continue;
		}

		$product = $cart_item['data'];

		// Determine the applicable weight for this line
		$w = null;
		if ( isset( $cart_item['cart_item_data']['sbw_weight'] ) && $cart_item['cart_item_data']['sbw_weight'] !== '' ) {
			$w = (float) $cart_item['cart_item_data']['sbw_weight'];
		} elseif ( isset( $cart_item['sbw_weight'] ) ) {
			$w = (float) $cart_item['sbw_weight'];
		}
		if ( $w === null ) {
			// Not weighted — ensure any stored base is cleared so normal pricing resumes.
			if ( isset( $cart->cart_contents[ $key ]['sbw_unit_price'] ) ) {
				unset( $cart->cart_contents[ $key ]['sbw_unit_price'] );
			}
			continue;
		}
		if ( $w < 0 ) { $w = 0.0; }

		// Capture base unit price once (raw ex-tax, sale-aware)
		if ( ! isset( $cart->cart_contents[ $key ]['sbw_unit_price'] ) ) {
			$cart->cart_contents[ $key ]['sbw_unit_price'] = (float) $product->get_price();
		}
		$unit = (float) $cart->cart_contents[ $key ]['sbw_unit_price'];

		// Weighted price (raw ex-tax)
		$weighted_price = round( $unit * $w, wc_get_price_decimals() );

		// Apply to runtime product
		if ( method_exists( $product, 'set_weight' ) ) {
			$product->set_weight( number_format( $w, 3, '.', '' ) );
		}
		if ( method_exists( $product, 'set_price' ) ) {
			$product->set_price( $weighted_price );
		}
	}
}, 20 );

*/

/* ---------- Response augmentation (inject custom meta) ---------- */
add_filter( 'rest_post_dispatch', function( $response, $server, $request ) {
	$route = $request->get_route();

	$is_collection = (bool) preg_match( '#^/wc/store/v1/cart/items/?$#', $route );
	$is_single     = (bool) preg_match( '#^/wc/store/v1/cart/items/[\w%-]+/?$#', $route );

	if ( ! $is_collection && ! $is_single ) {
		return $response;
	}

	sbw_bootstrap_cart_for_rest();

	$data = $response->get_data();
	if ( empty( $data ) ) {
		return $response;
	}

	$response->set_data( sbw_inject_custom_meta_per_item( $data ) );
	$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
	return $response;
}, 10, 3 );

/* ---------- Routes ---------- */
add_action( 'rest_api_init', function () {

	// Redirect-only passthrough to Woo Store API (unchanged)
	register_rest_route( 'sbw/wc/v1', '/cart/items', [
		[
			'methods'             => [ 'GET', 'POST', 'DELETE' ],
			'callback'            => function( WP_REST_Request $request ) {
				return sbw_redirect_preserving_method( rest_url( 'wc/store/v1/cart/items' ), $request );
			},
			'permission_callback' => '__return_true',
		],
	] );

	// Single-item route
	register_rest_route( 'sbw/wc/v1', '/cart/items/(?P<key>[\w%-]+)', [
		[
			'methods'             => [ 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' ],
			'callback'            => 'sbw_cart_item_update_by_path',
			'permission_callback' => '__return_true',
		],
	] );

	// Collection update endpoint (body carries the key)
	register_rest_route( 'sbw/wc/v1', '/cart/items/update', [
		[
			'methods'             => [ 'POST' ],
			'callback'            => 'sbw_cart_item_update_by_body',
			'permission_callback' => '__return_true',
		],
	] );

	// Optional: list keys for current session
	register_rest_route( 'sbw/wc/v1', '/cart/debug', [
		[
			'methods'  => [ 'GET' ],
			'callback' => function() {
				sbw_bootstrap_cart_for_rest();
				$out = [ 'keys' => [], 'items' => [] ];
				if ( WC()->cart ) {
					foreach ( WC()->cart->get_cart() as $k => $ci ) {
						$out['keys'][] = $k;
						$out['items'][] = [
							'key'            => $k,
							'product_id'     => $ci['product_id'] ?? null,
							'variation_id'   => $ci['variation_id'] ?? null,
							'qty'            => $ci['quantity'] ?? null,
							'sbw_weight_num' => isset( $ci['sbw_weight'] ) ? (float) $ci['sbw_weight'] : null,
							'cart_item_data' => $ci['cart_item_data'] ?? [],
							'sbw_unit_price' => isset( $ci['sbw_unit_price'] ) ? (float) $ci['sbw_unit_price'] : null,
						];
					}
				}
				return new WP_REST_Response( $out, 200 );
			},
			'permission_callback' => '__return_true',
		],
	] );
});

/**
 * Shared updater used by both routes.
 */
function sbw_do_update( WP_REST_Request $request, string $key, array $params ) {
	sbw_bootstrap_cart_for_rest();

	$did_update = [
		'weight'           => false,
		'quantity'         => false,
		'cart_item_data'   => false,
	];
	$debug = [
		'params' => $params,
		'key'    => $key,
		'errors' => [],
	];

	// Only mutate on POST/PATCH/PUT
	if ( in_array( $request->get_method(), [ 'PUT', 'PATCH', 'POST' ], true ) ) {
		$cart = WC()->cart ?? null;

		if ( ! $cart ) {
			$debug['errors'][] = 'No cart available (WC()->cart is null).';
		} else {
			// Try direct lookup
			$cart_item = $cart->get_cart_item( $key );

			// Fallback: scan
			if ( ! $cart_item ) {
				foreach ( $cart->get_cart() as $k => $ci ) {
					if ( $k === $key ) {
						$cart_item = $ci;
						$key = $k;
						break;
					}
				}
			}

			if ( ! $cart_item ) {
				$debug['errors'][] = 'Cart item not found for key (after scan): ' . $key;
			} else {
				// Quantity
				if ( array_key_exists( 'quantity', $params ) ) {
					$quantity = wc_stock_amount( $params['quantity'] );
					try {
						$set_qty_result = $cart->set_quantity( $key, $quantity, true );
						$did_update['quantity'] = true;
						$debug['quantity_result'] = $set_qty_result;
					} catch ( Exception $e ) {
						$debug['errors'][] = 'set_quantity threw exception: ' . $e->getMessage();
					}
				}

				// Weight (authoritative: cart_item_data['sbw_weight'])
				if ( array_key_exists( 'sbw_weight', $params ) ) {
					$new_weight = (float) $params['sbw_weight'];

					// Fetch product ID
					$product_id = $cart_item['product_id'] ?? ( isset( $cart_item['data'] ) && is_object( $cart_item['data'] ) ? $cart_item['data']->get_id() : 0 );

					// Get increment value
					$increment_raw = get_post_meta( $product_id, '_sbw_increments', true );
					$increment = (float) ( $increment_raw ?: 0 );

					// If increment > 0, enforce divisibility
					if ( $increment > 0 ) {
						// Compute ratio as float division
						$ratio = $new_weight / $increment;

						// Check if ratio is an integer (within floating tolerance)
						$is_multiple = abs( $ratio - round( $ratio ) ) < 0.00001;

						if ( ! $is_multiple ) {
							$debug['errors'][] = sprintf(
								'Weight %.3f is not a valid multiple of increment %.3f.',
								$new_weight,
								$increment
							);

							if ( isset( $params['sbw_debug'] ) && in_array( $params['sbw_debug'], [ '1', 1, true, 'true' ], true ) ) {
								return new WP_REST_Response( $debug, 400 );
							}

							return new WP_REST_Response( [ 'error' => 'Invalid weight increment.' ], 400 );
						}
					}

					// Apply weight update
					$cart_item = sbw_update_weight_on_cart_item( $cart_item, $new_weight, $did_update, $debug );

					// Snapshot the base unit price if not already present (raw ex-tax, sale-aware)
					if ( ! isset( $cart_item['sbw_unit_price'] ) && isset( $cart_item['data'] ) && is_object( $cart_item['data'] ) && method_exists( $cart_item['data'], 'get_price' ) ) {
						$cart_item['sbw_unit_price'] = (float) $cart_item['data']->get_price();
					}

					// Write back
					$cart->cart_contents[ $key ] = $cart_item;
				}


				// Persist + recalc
				if ( $did_update['weight'] || $did_update['quantity'] || $did_update['cart_item_data'] ) {
					try {
						sbw_recalc_and_persist( $cart, $debug );
					} catch ( Exception $e ) {
						$debug['errors'][] = 'calculate_totals failed: ' . $e->getMessage();
					}
				}
			}
		}
	}

	// Debug mode
	$sbw_debug = ( isset( $params['sbw_debug'] ) && in_array( $params['sbw_debug'], [ '1', 1, true, 'true' ], true ) );
	if ( $sbw_debug ) {
		$debug['did_update'] = $did_update;

		sbw_bootstrap_cart_for_rest();
		if ( WC()->cart ) {
			$cart_for_return = WC()->cart->get_cart();
			$debug['cart_contents_snapshot'] = array_map( function( $ci ) {
				return [
					'key'            => $ci['key'] ?? null,
					'product_id'     => $ci['product_id'] ?? ( isset( $ci['data'] ) && is_object( $ci['data'] ) ? $ci['data']->get_id() : null ),
					'variation_id'   => $ci['variation_id'] ?? null,
					'sbw_weight_num' => isset( $ci['sbw_weight'] ) ? (float) $ci['sbw_weight'] : null,
					'cart_item_data' => $ci['cart_item_data'] ?? [],
					'sbw_unit_price' => isset( $ci['sbw_unit_price'] ) ? (float) $ci['sbw_unit_price'] : null,
					'quantity'       => $ci['quantity'] ?? null,
				];
			}, $cart_for_return );
		}

		return new WP_REST_Response( $debug, 200 );
	}

	// Default: redirect to official Store API so response shape stays the same
	return sbw_redirect_preserving_method( rest_url( "wc/store/v1/cart/items/{$key}" ), $request );
}

/**
 * Route callbacks
 */
function sbw_cart_item_update_by_path( WP_REST_Request $request ) {
	$key = $request->get_param( 'key' );

	// Parse params robustly
	$params = $request->get_json_params();
	if ( empty( $params ) || ! is_array( $params ) ) {
		$params = $request->get_body_params();
	}
	if ( empty( $params ) || ! is_array( $params ) ) {
		$params = $request->get_params();
	}

	return sbw_do_update( $request, $key, $params );
}

function sbw_cart_item_update_by_body( WP_REST_Request $request ) {
	$params = $request->get_json_params();
	if ( empty( $params ) || ! is_array( $params ) ) {
		$params = $request->get_body_params();
	}
	if ( empty( $params ) || ! is_array( $params ) ) {
		$params = $request->get_params();
	}
	$key = isset( $params['key'] ) ? (string) $params['key'] : '';

	if ( $key === '' ) {
		return new WP_REST_Response( [ 'error' => 'Missing required "key" in body.' ], 400 );
	}

	return sbw_do_update( $request, $key, $params );
}

/* ---------- Session round-trip persistence ---------- */
add_filter( 'woocommerce_cart_item_data_to_session', function( $cart_item, $values ) {
	if ( isset( $values['cart_item_data'] ) && is_array( $values['cart_item_data'] ) ) {
		$cart_item['cart_item_data'] = $values['cart_item_data'];
	}
	if ( isset( $values['sbw_weight'] ) ) {
		$cart_item['sbw_weight'] = (float) $values['sbw_weight'];
	}
	if ( isset( $values['sbw_unit_price'] ) ) {
		$cart_item['sbw_unit_price'] = (float) $values['sbw_unit_price'];
	}
	return $cart_item;
}, 10, 2 );

add_filter( 'woocommerce_get_cart_item_from_session', function( $cart_item, $values ) {
	if ( isset( $values['cart_item_data'] ) && is_array( $values['cart_item_data'] ) ) {
		$cart_item['cart_item_data'] = $values['cart_item_data'];
	}
	if ( isset( $cart_item['cart_item_data']['sbw_weight'] ) ) {
		$cart_item['sbw_weight'] = (float) $cart_item['cart_item_data']['sbw_weight'];
	} elseif ( isset( $values['sbw_weight'] ) ) {
		$cart_item['sbw_weight'] = (float) $values['sbw_weight'];
	}

	// Restore base unit price snapshot (raw ex-tax, sale-aware)
	if ( isset( $values['sbw_unit_price'] ) ) {
		$cart_item['sbw_unit_price'] = (float) $values['sbw_unit_price'];
	}

	// Mirror weight to runtime product so shipping rules see it after session restore
	if ( isset( $cart_item['sbw_weight'] ) && isset( $cart_item['data'] ) && is_object( $cart_item['data'] ) && method_exists( $cart_item['data'], 'set_weight' ) ) {
		$cart_item['data']->set_weight( (string) number_format( (float) $cart_item['sbw_weight'], 3, '.', '' ) );
	}

	return $cart_item;
}, 10, 2 );

/* ---------- Injector (no post meta reads; cart-only) ---------- */
function sbw_inject_custom_meta_per_item( $data ) {
	$inject = static function( array $item ) : array {
		if ( ! isset( $item['extensions'] ) || ! is_array( $item['extensions'] ) ) {
			$item['extensions'] = [];
		}
		if ( ! isset( $item['extensions']['product-meta'] ) || ! is_array( $item['extensions']['product-meta'] ) ) {
			$item['extensions']['product-meta'] = [];
		}
		
		$product_id = isset( $item['id'] ) ? (int) $item['id'] : 0; 
		if ( $product_id > 0 ) { 
			$is_weighted = function_exists('get_field') ? get_field('is_weighted', $product_id) : get_post_meta($product_id, 'is_weighted', true); 
			$has_weighted = ( $is_weighted == 'y');
			$item['extensions']['product-meta']['custom_meta'] = [ 
				'is_weighted' => $has_weighted, 
				'_sbw_min_weight' => get_post_meta($product_id, '_sbw_min_weight', true), 
				'_sbw_max_weight' => get_post_meta($product_id, '_sbw_max_weight', true), 
				'_sbw_increments' => get_post_meta($product_id, '_sbw_increments', true),
			];
		} else {
			$item['extensions']['product-meta']['custom_meta'] = [];
		}

		// Prefer current cart snapshot value
		$cart_items = ( isset( WC()->cart ) && WC()->cart ) ? WC()->cart->get_cart() : [];
		if ( isset( $item['key'] ) && isset( $cart_items[ $item['key'] ] ) ) {
			$ci = $cart_items[ $item['key'] ];
			$item['extensions']['product-meta']['custom_meta'] = [
				'sbw_weight'     => isset( $ci['cart_item_data']['sbw_weight'] ) ? $ci['cart_item_data']['sbw_weight']
					: ( isset( $ci['sbw_weight'] ) ? (string) number_format( (float) $ci['sbw_weight'], 3, '.', '' ) : '' ),
				'sbw_unit_price' => isset( $ci['sbw_unit_price'] ) ? (string) $ci['sbw_unit_price'] : '',
			];
			return $item;
		}

		$item['extensions']['product-meta']['custom_meta'] = [];
		return $item;
	};

	// Collection
	if ( is_array( $data ) && isset( $data[0] ) && is_array( $data[0] ) && isset( $data[0]['key'] ) ) {
		return array_map( $inject, $data );
	}

	// Single
	if ( is_array( $data ) && isset( $data['key'] ) ) {
		return $inject( $data );
	}

	// Wrapped shapes
	if ( is_array( $data ) ) {
		foreach ( $data as $k => $v ) {
			if ( is_array( $v ) && isset( $v[0] ) && is_array( $v[0] ) && isset( $v[0]['key'] ) ) {
				$data[ $k ] = array_map( $inject, $v );
			}
		}
	}

	return $data;
}

/* ---------- redirect helper ---------- */
function sbw_redirect_preserving_method( string $target, WP_REST_Request $request ) : WP_REST_Response {
	$resp = new WP_REST_Response( null, 307 );
	$resp->header( 'Location', $target );
	$resp->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
	return $resp;
}
