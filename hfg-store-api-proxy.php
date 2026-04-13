<?php
/**
 * Plugin Name: HFG Store API Proxy
 * Description: Proxies requests to /wc/store/v1/products and appends ACF fields wc_pack_size, wc_case_size, ingredients, allergens, and delivery cutoff info.
 * Version: 2.7
 * Author: DorsetTech - HFG Helper
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
 
require plugin_dir_path( __FILE__ ) . 'hfg-checkout-filter.php'; 
require plugin_dir_path( __FILE__ ) . 'hfg-addto-cart-proxy.php'; 
require plugin_dir_path( __FILE__ ) . 'hfg-get-cart-proxy.php'; 
require plugin_dir_path( __FILE__ ) . 'hfg-cart-items-proxy.php'; 
require plugin_dir_path( __FILE__ ) . 'hfg-get-product-promotions.php'; 
require plugin_dir_path( __FILE__ ) . 'hfg-app-version.php'; 
//require plugin_dir_path( __FILE__ ) . 'hfg-yith-wishlist-proxy.php'; 

/**
 * Get delivery cutoff information for a product
 * 
 * @param int $product_id Product ID
 * @return array|false Array with cutoff data or false if none
 */
function hfg_get_product_cutoff_info($product_id) {
    global $wpdb;
    
    $table_name = $wpdb->prefix . 'hfg_product_cutoffs';
    $cutoff_data = $wpdb->get_row(
        $wpdb->prepare("SELECT * FROM {$table_name} WHERE product_id = %d", $product_id),
        ARRAY_A
    );
    
    if (!$cutoff_data || empty($cutoff_data['cutoff_times'])) {
        return false;
    }
    
    $cutoff_times = maybe_unserialize($cutoff_data['cutoff_times']);
    
    if (empty($cutoff_times)) {
        return false;
    }
    
    // Get current date and time in London timezone
    $today = new DateTime('now', new DateTimeZone('Europe/London'));
    $today_day = strtolower($today->format('l'));
    
    // Check if today has a cutoff
    if (!isset($cutoff_times[$today_day])) {
        return false;
    }
    
    $today_cutoff = $cutoff_times[$today_day];
    $cutoff_time = $today_cutoff['cutoff_time'] ?? '';
    $pre_cutoff_day = $today_cutoff['pre_cutoff_day'] ?? '';
    $post_cutoff_day = $today_cutoff['post_cutoff_day'] ?? '';
    
    if (empty($cutoff_time) || (empty($pre_cutoff_day) && empty($post_cutoff_day))) {
        return false;
    }
    
    // Parse cutoff time
    if (!preg_match('/^([0-1]?[0-9]|2[0-3]):([0-5][0-9])$/', $cutoff_time, $matches)) {
        return false;
    }
    
    // Create cutoff datetime for today
    $cutoff_datetime = clone $today;
    $cutoff_datetime->setTime((int)$matches[1], (int)$matches[2], 0);
    
    // Determine which delivery day applies
    $is_past_cutoff = $today >= $cutoff_datetime;
    $delivery_day = $is_past_cutoff && $post_cutoff_day ? $post_cutoff_day : $pre_cutoff_day;
    
    if (!$delivery_day) {
        return false;
    }
    
    // Calculate the next occurrence of the delivery day
    $delivery_date = clone $today;
    $iterations = 0;
    $target_day = strtolower($delivery_day);
    
    // If we're past cutoff and delivery day is today's day, move to next week
    if ($is_past_cutoff && $target_day === $today_day) {
        $delivery_date->modify('+1 day');
    }
    
    // Find the next occurrence of the delivery day
    while (strtolower($delivery_date->format('l')) !== $target_day && $iterations < 7) {
        $delivery_date->modify('+1 day');
        $iterations++;
    }
    
    return [
        'cutoff_time' => $cutoff_time,
        'cutoff_datetime' => $cutoff_datetime,
        'delivery_date' => $delivery_date,
        'is_past_cutoff' => $is_past_cutoff,
        'today' => $today
    ];
}

/**
 * Get simple listing entry for delivery cutoff
 * 
 * @param int $product_id Product ID
 * @return string Simple cutoff message or empty string
 */
function hfg_get_cutoff_listing_entry($product_id) {
    $cutoff_info = hfg_get_product_cutoff_info($product_id);
    
    if (!$cutoff_info) {
        return '';
    }
    
    // Format cutoff time for display (remove leading zero if present)
    $display_cutoff_time = date('g:i A', strtotime($cutoff_info['cutoff_time']));
    
    // Format delivery date as short format: DD/MM/YY
    $display_delivery_date = $cutoff_info['delivery_date']->format('d/m/y');
    
    return sprintf(
        'Cutoff time is %s for %s',
        $display_cutoff_time,
        $display_delivery_date
    );
}

/**
 * Get full HTML details for delivery cutoff
 * 
 * @param int $product_id Product ID
 * @return string Full HTML details or empty string
 */
function hfg_get_cutoff_full_details($product_id) {
    $cutoff_info = hfg_get_product_cutoff_info($product_id);
    
    if (!$cutoff_info) {
        return '';
    }
    
    // Format cutoff time for display (remove leading zero if present)
    $display_cutoff_time = date('g:i A', strtotime($cutoff_info['cutoff_time']));
    
    // Format delivery day
    $display_delivery_day = $cutoff_info['delivery_date']->format('l, jS F Y');
    
    // Build output HTML
    $output = '<div class="hfg-product-cutoff-info">';
    $output .= '<p class="hfg-cutoff-message">';
    $output .= sprintf(
        'This product has a cutoff time of <strong>%s</strong>. Next available delivery day is <strong>%s</strong>.',
        esc_html($display_cutoff_time),
        esc_html($display_delivery_day)
    );
    $output .= '</p>';
    
    // Add countdown if before cutoff
    if (!$cutoff_info['is_past_cutoff']) {
        $time_remaining = $cutoff_info['cutoff_datetime']->diff($cutoff_info['today']);
        $hours = $time_remaining->h;
        $minutes = $time_remaining->i;
        
        if ($hours > 0 || $minutes > 0) {
            $output .= '<p class="hfg-cutoff-countdown">';
            $output .= sprintf(
                'Order within <strong>%s</strong> for delivery on %s.',
                ($hours > 0 ? $hours . 'h ' : '') . $minutes . 'm',
                esc_html($display_delivery_day)
            );
            $output .= '</p>';
        }
    } else {
        $output .= '<p class="hfg-cutoff-passed">';
        $output .= sprintf(
            'Today\'s cutoff has passed. Order now for delivery on %s.',
            esc_html($display_delivery_day)
        );
        $output .= '</p>';
    }
    
    $output .= '</div>';
    
    return $output;
}

add_action( 'rest_api_init', function() {
    // List route (accepts query params)
    register_rest_route( 'custom-api/v1', '/products', [
        'methods'  => WP_REST_Server::READABLE,
        'callback' => 'hfg_store_proxy_products_callback',
        'permission_callback' => '__return_true',
    ] );

    // Single product by ID path (like /products/255932)
    register_rest_route( 'custom-api/v1', '/products/(?P<id>\d+)', [
        'methods'  => WP_REST_Server::READABLE,
        'callback' => 'hfg_store_proxy_products_callback',
        'permission_callback' => '__return_true',
        'args' => [
            'id' => [
                'validate_callback' => function( $param ) {
                    return is_numeric( $param );
                }
            ],
        ],
    ] );
} );

function hfg_store_proxy_products_callback( WP_REST_Request $request ) {
    $id           = $request->get_param( 'id' );
    $include      = $request->get_param( 'include' );
    $orderby      = $request->get_param( 'orderby' );
    $order        = $request->get_param( 'order' );
    $start_page   = $request->get_param( 'page' );
    $target_count = $request->get_param( 'per_page' );
    $new_filter   = $request->get_param( 'new' );
    $category     = $request->get_param( 'category' );

    $new_only = (
        $new_filter === true ||
        $new_filter === 1 ||
        $new_filter === '1' ||
        $new_filter === 'true' ||
        $new_filter === 'yes'
    );

    if ( is_string( $category ) ) {
        $category = array_filter( array_map( 'trim', explode( ',', $category ) ) );
    }

    // ------------------ helpers ------------------
    $minor_int = function( $v ) {
        if ( $v === null ) return 0;
        if ( is_int( $v ) ) return $v;
        if ( is_float( $v ) ) return (int) round( $v );
        if ( is_string( $v ) ) {
            $digits = preg_replace( '/[^\d\-]/', '', $v );
            return $digits === '' ? 0 : (int) $digits;
        }
        return 0;
    };

    $placeholder_id = get_option( 'woocommerce_placeholder_image', 0 );

    $product_cache = array();

    $get_product = function( $id ) use ( &$product_cache ) {
        $id = (int) $id;
        if ( isset( $product_cache[ $id ] ) ) {
            return $product_cache[ $id ];
        }
        $product_cache[ $id ] = wc_get_product( $id );
        return $product_cache[ $id ];
    };

    $has_valid_image = function( $item ) use ( $placeholder_id, $get_product ) {
        if ( ! is_array( $item ) ) return false;
        if ( empty( $item['id'] ) ) return false;

        $product = $get_product( $item['id'] );
        if ( ! $product ) return false;

        $image_id = $product->get_image_id();

        if ( empty( $image_id ) ) return false;

        // Matches placeholder
        if ( $placeholder_id && $image_id == $placeholder_id ) return false;

        return true;
    };

    // Keep a product only if its effective price is > 0.
    $has_positive_price = function( $item ) use ( $minor_int, $get_product ) {
        if ( ! is_array( $item ) ) return false;

        if ( ! empty( $item['id'] ) ) {
            $product = $get_product( $item['id'] );
            if ( $product ) {
                $price = (float) $product->get_price(); // major units
                if ( $price > 0 ) return true;
                return false;
            }
        }

        // Fallback to Store API payload (minor units)
        if ( empty( $item['prices'] ) || ! is_array( $item['prices'] ) ) return false;
        $prices = $item['prices'];

        $cands = array();
        if ( array_key_exists( 'price',         $prices ) ) $cands[] = $prices['price'];
        if ( array_key_exists( 'sale_price',    $prices ) ) $cands[] = $prices['sale_price'];
        if ( array_key_exists( 'regular_price', $prices ) ) $cands[] = $prices['regular_price'];

        if ( empty( $cands ) ) return false;
        foreach ( $cands as $v ) {
            if ( $minor_int( $v ) > 0 ) return true;
        }
        return false;
    };

    $is_valid_product = function( $item ) use ( $has_positive_price, $has_valid_image ) {
        return $has_positive_price( $item ) && $has_valid_image( $item );
    };

    $append_acf_and_allergens = function( array &$item ) {
        if ( empty( $item['id'] ) ) return;
        $pid = (int) $item['id'];
		$product = wc_get_product( $pid );
    
        // Add upsell and cross-sell IDs
        $item['upsell_ids'] = $product ? $product->get_upsell_ids() : array();
        $item['cross_sell_ids'] = $product ? $product->get_cross_sell_ids() : array();

        $pack        = function_exists( 'get_field' ) ? get_field( 'wc_pack_size',  $pid ) : get_post_meta( $pid, 'wc_pack_size',  true );
        $case        = function_exists( 'get_field' ) ? get_field( 'wc_case_size',  $pid ) : get_post_meta( $pid, 'wc_case_size',  true );
        $ingredients = function_exists( 'get_field' ) ? get_field( '_ingredients',  $pid ) : get_post_meta( $pid, '_ingredients',  true );
        $is_weighted = function_exists( 'get_field' ) ? get_field( 'is_weighted',   $pid ) : get_post_meta( $pid, 'is_weighted',   true );

        //$has_weighted = ( ! empty( $is_weighted ) || $is_weighted == 'y' ) ? true : false;
		$has_weighted = ( $is_weighted === 'y' );



        $custom = array(
            'wc_pack_size' => ( $pack === null ) ? '' : $pack,
            'wc_case_size' => ( $case === null ) ? '' : $case,
            'ingredients'  => ( $ingredients === null ) ? '' : $ingredients,
            'allergens'    => array(),

            'is_weighted'                  => $has_weighted,
            '_sbw_min_weight'              => get_post_meta( $pid, '_sbw_min_weight', true ),
            '_sbw_increments'              => get_post_meta( $pid, '_sbw_increments', true ),
            '_sbw_max_weight'              => get_post_meta( $pid, '_sbw_max_weight', true ),
            '_sbw_stock_weight'            => get_post_meta( $pid, '_sbw_stock_weight', true ),
            '_sbw_manage_stock_by_weight'  => get_post_meta( $pid, '_sbw_manage_stock_by_weight', true ),
            'wc_new_in'                    => get_post_meta( $pid, 'wc_new_in', true ),
            
            // Add delivery cutoff information
            'delivery_cutoff' => array(
                'listing_entry' => hfg_get_cutoff_listing_entry($pid),
                'full_details'  => hfg_get_cutoff_full_details($pid)
            ),
        );

        if ( class_exists( 'WC_Allergens_Product' ) ) {
            $allergen_display = new WC_Allergens_Product();
            $allergen_list    = array( 'gluten','dairy','nuts','soy','eggs','fish','shellfish','celery','mustard','sesame','sulfites','peanuts','lupin','molluscs' );
            foreach ( $allergen_list as $allergen ) {
                $status         = $allergen_display->get_allergen_status( $pid, $allergen );
                $image_filename = $allergen_display->get_allergen_image_filename( $status ? $status : 'none', $allergen );
                $image_path     = $allergen_display->verify_image_path( $image_filename );
                $custom['allergens'][] = array(
                    'name'   => $allergen,
                    'status' => $status ? $status : 'none',
                    'image'  => $image_path ? esc_url( $image_path ) : null,
                    'alt'    => sprintf( __( '%s allergen status', 'wc-allergens' ), $allergen ),
                );
            }
        }

        $custom['custom_fields'] = array(
            array( 'label' => 'Energy (kcal)',          'value' => function_exists( 'get_field' ) ? get_field( '_energy_kcal',         $pid ) : ( get_post_meta( $pid, '_energy_kcal',        true ) ?: '' ) ),
            array( 'label' => 'Energy (kj)',            'value' => function_exists( 'get_field' ) ? get_field( '_energy_kj',           $pid ) : ( get_post_meta( $pid, '_energy_kj',          true ) ?: '' ) ),
            array( 'label' => 'Protein (g)',            'value' => function_exists( 'get_field' ) ? get_field( '_protein',             $pid ) : ( get_post_meta( $pid, '_protein',            true ) ?: '' ) ),
            array( 'label' => 'Carbohydrates (g)',      'value' => function_exists( 'get_field' ) ? get_field( '_carbohydrates',       $pid ) : ( get_post_meta( $pid, '_carbohydrates',      true ) ?: '' ) ),
            array( 'label' => 'Of which sugars (g)',    'value' => function_exists( 'get_field' ) ? get_field( '_carbohydrates_sugar', $pid ) : ( get_post_meta( $pid, '_carbohydrates_sugar', true ) ?: '' ) ),
            array( 'label' => 'Fat (g)',                'value' => function_exists( 'get_field' ) ? get_field( '_fat',                 $pid ) : ( get_post_meta( $pid, '_fat',                true ) ?: '' ) ),
            array( 'label' => 'Of which saturates (g)', 'value' => function_exists( 'get_field' ) ? get_field( '_fat_saturates',       $pid ) : ( get_post_meta( $pid, '_fat_saturates',      true ) ?: '' ) ),
            array( 'label' => 'Fibre (g)',              'value' => function_exists( 'get_field' ) ? get_field( '_fibre',               $pid ) : ( get_post_meta( $pid, '_fibre',              true ) ?: '' ) ),
            array( 'label' => 'Salt (g)',               'value' => function_exists( 'get_field' ) ? get_field( '_salt',                $pid ) : ( get_post_meta( $pid, '_salt',               true ) ?: '' ) ),
        );

        $custom['nutrition_table'] =
            '<table class="nutrition-table" style="border-collapse:collapse;width:100%;max-width:300px;margin:10px 0;">' .
            '<thead><tr><th style="border:1px solid #ddd;padding:8px;text-align:left;">Nutrient</th><th style="border:1px solid #ddd;padding:8px;text-align:left;">per 100g</th></tr></thead><tbody>' .
            '<tr><td style="border:1px solid #ddd;padding:8px;">Energy (kcal)</td><td style="border:1px solid #ddd;padding:8px;">' . esc_html( function_exists( 'get_field' ) ? get_field( '_energy_kcal', $pid ) : ( get_post_meta( $pid, '_energy_kcal', true ) ?: '' ) ) . '</td></tr>' .
            '<tr><td style="border:1px solid #ddd;padding:8px;">Energy (kj)</td><td style="border:1px solid #ddd;padding:8px;">'   . esc_html( function_exists( 'get_field' ) ? get_field( '_energy_kj',   $pid ) : ( get_post_meta( $pid, '_energy_kj',   true ) ?: '' ) ) . '</td></tr>' .
            '<tr><td style="border:1px solid #ddd;padding:8px;">Protein (g)</td><td style="border:1px solid #ddd;padding:8px;">'   . esc_html( function_exists( 'get_field' ) ? get_field( '_protein',     $pid ) : ( get_post_meta( $pid, '_protein',     true ) ?: '' ) ) . '</td></tr>' .
            '<tr><td style="border:1px solid #ddd;padding:8px;">Carbohydrates (g)</td><td style="border:1px solid #ddd;padding:8px;">' . esc_html( function_exists( 'get_field' ) ? get_field( '_carbohydrates', $pid ) : ( get_post_meta( $pid, '_carbohydrates', true ) ?: '' ) ) . '</td></tr>' .
            '<tr><td style="border:1px solid #ddd;padding:8px;">Of which sugars (g)</td><td style="border:1px solid #ddd;padding:8px;">' . esc_html( function_exists( 'get_field' ) ? get_field( '_carbohydrates_sugar', $pid ) : ( get_post_meta( $pid, '_carbohydrates_sugar', true ) ?: '' ) ) . '</td></tr>' .
            '<tr><td style="border:1px solid #ddd;padding:8px;">Fat (g)</td><td style="border:1px solid #ddd;padding:8px;">'       . esc_html( function_exists( 'get_field' ) ? get_field( '_fat',         $pid ) : ( get_post_meta( $pid, '_fat',         true ) ?: '' ) ) . '</td></tr>' .
            '<tr><td style="border:1px solid #ddd;padding:8px;">Of which saturates (g)</td><td style="border:1px solid #ddd;padding:8px;">' . esc_html( function_exists( 'get_field' ) ? get_field( '_fat_saturates', $pid ) : ( get_post_meta( $pid, '_fat_saturates', true ) ?: '' ) ) . '</td></tr>' .
            '<tr><td style="border:1px solid #ddd;padding:8px;">Fibre (g)</td><td style="border:1px solid #ddd;padding:8px;">'     . esc_html( function_exists( 'get_field' ) ? get_field( '_fibre',       $pid ) : ( get_post_meta( $pid, '_fibre',       true ) ?: '' ) ) . '</td></tr>' .
            '<tr><td style="border:1px solid #ddd;padding:8px;">Salt (g)</td><td style="border:1px solid #ddd;padding:8px;">'      . esc_html( function_exists( 'get_field' ) ? get_field( '_salt',        $pid ) : ( get_post_meta( $pid, '_salt',        true ) ?: '' ) ) . '</td></tr>' .
            '</tbody></table>';

        if ( ! isset( $item['extensions'] ) || ! is_array( $item['extensions'] ) ) {
            $item['extensions'] = array();
        }
        if ( ! isset( $item['extensions']['product-meta'] ) || ! is_array( $item['extensions']['product-meta'] ) ) {
            $item['extensions']['product-meta'] = array();
        }
        $item['extensions']['product-meta']['meta_data'] = $custom;

        if ( function_exists( 'get_product_yaypricing_info' ) ) {
            $info = get_product_yaypricing_info( $pid );
            $item['extensions']['yayprice'] = ( is_array( $info ) && ! empty( $info ) ) ? $info : array(
                'has_discount' => false,
                'rules' => array(),
                'discount_percentages' => array(),
                'discounted_prices' => array(),
                'promotion_badges' => array(),
                'offer_descriptions' => array( 'buy_description' => '', 'get_description' => '' ),
                'schedule_info' => array( 'has_schedule' => false, 'start_date' => '', 'end_date' => '' ),
                'usage_limits' => array( 'has_limit' => false, 'max_uses' => 0, 'current_uses' => 0 ),
            );
        } else {
            $item['extensions']['yayprice'] = array(
                'has_discount' => false,
                'rules' => array(),
                'discount_percentages' => array(),
                'discounted_prices' => array(),
                'promotion_badges' => array(),
                'offer_descriptions' => array( 'buy_description' => '', 'get_description' => '' ),
                'schedule_info' => array( 'has_schedule' => false, 'start_date' => '', 'end_date' => '' ),
                'usage_limits' => array( 'has_limit' => false, 'max_uses' => 0, 'current_uses' => 0 ),
            );
        }
    };
    // ---------------- /helpers --------------------

    // If single product or include=..., keep previous behavior
    if ( ! empty( $id ) || ! empty( $include ) ) {
        if ( ! empty( $include ) && ! $id ) {
            $include_ids = array_filter( array_map( 'absint', explode( ',', $include ) ) );
            $internal    = new WP_REST_Request( 'GET', '/wc/store/v1/products' );
            $params      = $request->get_query_params();
            $params['include']  = $include_ids;
            $params['per_page'] = ! empty( $params['per_page'] ) 
    ? min( (int) $params['per_page'], 100 ) 
    : min( count( $include_ids ), 100 );
            $internal->set_query_params( $params );
        } else {
            $internal_path = '/wc/store/v1/products' . ( $id ? '/' . (int) $id : '' );
            $internal      = new WP_REST_Request( 'GET', $internal_path );
            $internal->set_query_params( $request->get_query_params() );
        }

        $response = rest_do_request( $internal );
        if ( is_wp_error( $response ) ) return $response;
        if ( ! ( $response instanceof WP_REST_Response ) ) return rest_ensure_response( $response );

        $data = $response->get_data();

        if ( empty( $id ) && is_array( $data ) && array_values( $data ) === $data ) {
            $data = array_values( array_filter( $data, $is_valid_product ) );
        }

        if ( is_array( $data ) && array_values( $data ) === $data ) {
            foreach ( $data as &$it ) if ( is_array( $it ) ) $append_acf_and_allergens( $it );
            unset( $it );
        } elseif ( is_array( $data ) && isset( $data['id'] ) ) {
            $append_acf_and_allergens( $data );
        }

        $response->set_data( $data );
        return $response;
    }

    $base_params  = $request->get_query_params();

    $category_raw = $request->get_param( 'category' );
    if ( is_string( $category_raw ) ) {
        $category_values = array_filter( array_map( 'trim', explode( ',', $category_raw ) ) );
    } elseif ( is_array( $category_raw ) ) {
        $category_values = array_filter( array_map( 'trim', $category_raw ) );
    } else {
        $category_values = array();
    }

    $resolve_category_slugs = function( $vals ) {
        if ( empty( $vals ) ) return null;

        $resolved = array();

        foreach ( $vals as $v ) {
            if ( $v === '' ) continue;

            if ( is_numeric( $v ) ) {
                $term = get_term( (int) $v, 'product_cat' );
                if ( $term && ! is_wp_error( $term ) ) {
                    $resolved[] = $term->slug;
                    continue;
                }
            }

            $term = get_term_by( 'slug', sanitize_title( $v ), 'product_cat' );
            if ( $term && ! is_wp_error( $term ) ) {
                $resolved[] = $term->slug;
                continue;
            }

            $term = get_term_by( 'name', $v, 'product_cat' );
            if ( $term && ! is_wp_error( $term ) ) {
                $resolved[] = $term->slug;
                continue;
            }

            $search = get_terms( array(
                'taxonomy'   => 'product_cat',
                'name__like' => $v,
                'fields'     => 'all',
                'hide_empty' => false,
            ) );

            if ( ! empty( $search ) && ! is_wp_error( $search ) ) {
                $resolved[] = $search[0]->slug;
                continue;
            }
        }

        if ( empty( $resolved ) ) return null;
        return implode( ',', array_unique( $resolved ) );
    };

    // Apply resolved category to Store API request parameters
    $resolved_slugs = $resolve_category_slugs( $category_values );

    if ( $resolved_slugs ) {
        $base_params['category']   = $resolved_slugs;
        $base_params['categories'] = $resolved_slugs;
    }

    if ( empty( $target_count ) ) {
        $target_count = isset( $base_params['per_page'] ) ? max( 1, (int) $base_params['per_page'] ) : 10;
    }
    if ( empty( $start_page ) ) {
        $start_page   = isset( $base_params['page'] ) ? max( 1, (int) $base_params['page'] ) : 1;
    }

    // -------- new_only branch (unchanged) --------
    if ( $new_only ) {

        $meta_query = array(
            'relation' => 'AND',
            array(
                'key'     => 'wc_new_in',
                'value'   => array( 'yes', '1' ),
                'compare' => 'IN',
            ),
            array(
                'key'     => '_price',
                'value'   => 0,
                'type'    => 'NUMERIC',
                'compare' => '>',
            ),
        );

        $tax_query = array();
		if ( ! empty( $resolved_slugs ) ) {
			$tax_query[] = array(
				'taxonomy' => 'product_cat',
				'field'    => 'slug',
				'terms'    => array_map( 'trim', explode( ',', $resolved_slugs ) ),
			);
		}


        $q_args = array(
            'post_type'      => 'product',
            'post_status'    => 'publish',
            'fields'         => 'ids',
            'posts_per_page' => $target_count,
            'paged'          => $start_page,
            'meta_query'     => $meta_query,
        );

        switch ( $orderby ) {
            case 'price':
                $q_args['meta_key'] = '_price';
                $q_args['orderby']  = 'meta_value_num';
                break;
            case 'title':
            case 'name':
                $q_args['orderby'] = 'title';
                break;
            case 'date':
            default:
                $q_args['orderby'] = 'date';
                break;
        }
        $q_args['order'] = ( strtolower( $order ) === 'asc' ) ? 'ASC' : 'DESC';

        $new_query = new WP_Query( $q_args );
        $ids       = $new_query->posts;

        if ( empty( $ids ) ) {
            return rest_ensure_response( array() );
        }

        $internal = new WP_REST_Request( 'GET', '/wc/store/v1/products' );
        $params   = $base_params;

        unset( $params['page'], $params['per_page'] );

        $params['include']  = $ids;
        $params['per_page'] = count( $ids );

        $internal->set_query_params( $params );
        $resp = rest_do_request( $internal );

        if ( is_wp_error( $resp ) ) {
            return $resp;
        }
        if ( ! ( $resp instanceof WP_REST_Response ) ) {
            return rest_ensure_response( $resp );
        }

        $data = $resp->get_data();
        if ( ! is_array( $data ) ) {
            $data = array();
        }

        $filtered = array();
        foreach ( $data as $item ) {
            if ( is_array( $item ) && $is_valid_product( $item ) ) {
                $filtered[] = $item;
            }
        }

        if ( ! empty( $orderby ) ) {

            usort( $filtered, function( $a, $b ) use ( $orderby, $order ) {

                $direction = ( strtolower( $order ) === 'desc' ) ? -1 : 1;

                switch ( $orderby ) {

                    case 'price':
                        $pa = isset( $a['prices']['price'] ) ? (int) $a['prices']['price'] : 0;
                        $pb = isset( $b['prices']['price'] ) ? (int) $b['prices']['price'] : 0;
                        return ( $pa <=> $pb ) * $direction;

                    case 'title':
                    case 'name':
                        $na = isset( $a['name'] ) ? strtolower( $a['name'] ) : '';
                        $nb = isset( $b['name'] ) ? strtolower( $b['name'] ) : '';
                        return ( $na <=> $nb ) * $direction;

                    case 'date':
                        $da = isset( $a['date_created'] ) ? strtotime( $a['date_created'] ) : 0;
                        $db = isset( $b['date_created'] ) ? strtotime( $b['date_created'] ) : 0;
                        return ( $da <=> $db ) * $direction;
                }

                return 0;
            } );
        }

        foreach ( $filtered as &$p ) {
            if ( is_array( $p ) ) {
                $append_acf_and_allergens( $p );
            }
        }
        unset( $p );

        return rest_ensure_response( $filtered );
    }

    // -------- DEFAULT LIST BRANCH (FILTERED PAGINATION) --------

    // We paginate AFTER filtering.
    $per_page = max( 1, (int) $target_count );
    $page_req = max( 1, (int) $start_page );

    $offset       = ( $page_req - 1 ) * $per_page;
    $needed_total = $offset + $per_page;

    $valid_items = array();
    $up_page     = 1;
    $max_hops    = 100;

    while ( count( $valid_items ) < $needed_total && $max_hops-- > 0 ) {

        $internal = new WP_REST_Request( 'GET', '/wc/store/v1/products' );
        $params   = $base_params;

        $params['page']     = $up_page;
        $params['per_page'] = isset( $base_params['per_page'] )
            ? (int) $base_params['per_page']
            : $per_page;

        $internal->set_query_params( $params );
        $resp = rest_do_request( $internal );

        if ( is_wp_error( $resp ) || ! ( $resp instanceof WP_REST_Response ) ) {
            break;
        }

        $chunk = $resp->get_data();
        if ( ! is_array( $chunk ) || empty( $chunk ) ) {
            break; // no more products upstream
        }

        foreach ( $chunk as $item ) {
            if ( is_array( $item ) && $is_valid_product( $item ) ) {
                $valid_items[] = $item;
                if ( count( $valid_items ) >= $needed_total ) {
                    break;
                }
            }
        }

        $up_page++;
    }

    // Take only the window for the requested page
    $page_items = array_slice( $valid_items, $offset, $per_page );

    if ( ! empty( $orderby ) ) {

        usort( $page_items, function( $a, $b ) use ( $orderby, $order ) {

            $direction = ( strtolower( $order ) === 'desc' ) ? -1 : 1;

            switch ( $orderby ) {

                case 'price':
                    $pa = isset( $a['prices']['price'] ) ? (int) $a['prices']['price'] : 0;
                    $pb = isset( $b['prices']['price'] ) ? (int) $b['prices']['price'] : 0;
                    return ( $pa <=> $pb ) * $direction;

                case 'title':
                case 'name':
                    $na = isset( $a['name'] ) ? strtolower( $a['name'] ) : '';
                    $nb = isset( $b['name'] ) ? strtolower( $b['name'] ) : '';
                    return ( $na <=> $nb ) * $direction;

                case 'date':
                    $da = isset( $a['date_created'] ) ? strtotime( $a['date_created'] ) : 0;
                    $db = isset( $b['date_created'] ) ? strtotime( $b['date_created'] ) : 0;
                    return ( $da <=> $db ) * $direction;
            }

            return 0;
        } );
    }

    foreach ( $page_items as &$p ) {
        if ( is_array( $p ) ) {
            $append_acf_and_allergens( $p );
        }
    }
    unset( $p );

    return rest_ensure_response( $page_items );
}



function get_product_yaypricing_info($product_id_or_object)
{

    $product = is_numeric($product_id_or_object) ? wc_get_product($product_id_or_object) : $product_id_or_object;

    // Initialize variables to avoid undefined variable errors
    $rules = [];
    $discount_percentages = [];
    $discounted_prices = [];
    $promotion_badges = [];
    $schedule_info = ['has_schedule' => false, 'start_date' => '', 'end_date' => ''];
    $usage_limits = ['has_limit' => false, 'max_uses' => 0, 'current_uses' => 0];

    if (!$product) {
        return [
            'has_discount' => false,
            'rules' => [],
            'discount_percentages' => [],
            'discounted_prices' => []
        ];
    }

    $function_name = 'get_product_yaypricing_info';


    try {
        error_log("[{$function_name}] Starting YAYDP product ID lookup");
        error_log("Product ID:  [{$product->get_id()}]");

        // Get running rules with error handling
        try {
            $running_rules = yaydp_get_running_product_pricing_rules();
        } catch (Exception $e) {
            error_log("[{$function_name}] Error getting running rules: " . $e->getMessage());
        }

        if (empty($running_rules)) {
            error_log("[{$function_name}] No running pricing rules found");
        }

        error_log("[{$function_name}] Found " . count($running_rules) . " running pricing rules");

        foreach ($running_rules as $rule_index => $rule) {
            try {
                // Validate rule object
                if (!is_object($rule)) {
                    error_log("[{$function_name}] Warning: Invalid rule object at index {$rule_index}");
                    continue;
                }

                // Get rule ID for logging
                $rule_id = method_exists($rule, 'get_id') ? $rule->get_id() : "index_{$rule_index}";
                $rule_name = method_exists($rule, 'get_name') ? $rule->get_name() : 'Unknown';
                $rule_type = method_exists($rule, 'get_type') ? $rule->get_type() : 'Unknown';

                // Check if get_data method exists
                if (!method_exists($rule, 'get_data')) {
                    error_log("[{$function_name}] Warning: Rule {$rule_id} missing get_data method - skipping");
                    continue;
                }

                try {
                    $rule_data = $rule->get_data();
                } catch (Exception $e) {
                    error_log("[{$function_name}] Error getting data for rule {$rule_id}: " . $e->getMessage());
                    continue;
                }

                if (empty($rule_data) || !is_array($rule_data)) {
                    error_log("[{$function_name}] Warning: Rule {$rule_id} returned empty or invalid data");
                    continue;
                }


                // Initialize additional data arrays
                $promotion_badges = [];
                $offer_descriptions = ['buy_description' => '', 'get_description' => ''];
                $schedule_info = ['has_schedule' => false, 'start_date' => '', 'end_date' => ''];
                $usage_limits = ['has_limit' => false, 'max_uses' => 0, 'current_uses' => 0];

                // Extract additional rule data
                $offer_desc_data = $rule_data['offer_description'] ?? [];
                $schedule_data = $rule_data['schedule'] ?? [];
                $usage_data = $rule_data['maximum_uses'] ?? [];

                // Process offer descriptions
                if (!empty($offer_desc_data['enable']) && $offer_desc_data['enable'] == 1) {
                    if (!empty($offer_desc_data['buy_product_description'])) {
                        $offer_descriptions['buy_description'] = strip_tags(str_replace('</p>', "\n", $offer_desc_data['buy_product_description']));
                    }
                    if (!empty($offer_desc_data['get_product_description'])) {
                        $offer_descriptions['get_description'] = strip_tags(str_replace('</p>', "\n", $offer_desc_data['get_product_description']));
                    }
                }

                // Process schedule information
                if (!empty($schedule_data['enable'])) {
                    $schedule_info = [
                        'has_schedule' => true,
                        'start_date' => $schedule_data['start'] ?? '',
                        'end_date' => $schedule_data['end'] ?? '',
                    ];
                }

                // Process usage limits
                if (!empty($usage_data['enable'])) {
                    $usage_limits = [
                        'has_limit' => true,
                        'max_uses' => $usage_data['value'] ?? 0,
                        'current_uses' => $rule_data['use_time'] ?? 0,
                    ];
                }

                // Generate promotion badges based on rule type and discount
                if ($rule->get_type() === 'bulk_pricing') {
                    $promotion_badges[] = 'Bulk Discount';
                } elseif ($rule->get_type() === 'buy_x_get_y') {
                    $promotion_badges[] = 'Buy X Get Y';
                } elseif ($rule->get_type() === 'buy_x_get_x') {
                    $promotion_badges[] = 'Volume Discount';
                }

                error_log("[{$function_name}] Processing rule {$rule_id} ('{$rule_name}') of type '{$rule_type}' with buy description '{$offer_descriptions['buy_description']}' and get description '{$offer_descriptions['get_description']}'");


                if (!empty($rule_data['buy_products']['filters'])) {
                    error_log("[{$function_name}] Rule {$rule_id}: Processing buy_products filters (" .
                        count($rule_data['buy_products']['filters']) . " filters found)");

                    foreach ($rule_data['buy_products']['filters'] as $filter_index => $filter) {
                        try {
                            if (!is_array($filter)) {
                                error_log("[{$function_name}] Rule {$rule_id}: Invalid filter at index {$filter_index}");
                                continue;
                            }

                            if ($filter['type'] === 'product' && !empty($filter['value'])) {
                                error_log("[{$function_name}] Rule {$rule_id}: Found product filter with " .
                                    count($filter['value']) . " product entries");

                                foreach ($filter['value'] as $product_index => $product_data) {
                                    if (!is_array($product_data)) {
                                        error_log("[{$function_name}] Rule {$rule_id}: Invalid product data at index {$product_index}");
                                        continue;
                                    }

                                    if (!empty($product_data['value'])) {
                                        $product_id = (int) $product_data['value'];
                                        if ($product_id == $product->get_id()) { // this product matches a rule
                                            error_log("[{$function_name}] Rule {$rule_id}: Matches product ID {$product_id} from buy_products");
                                            error_log("[{$function_name}] Offer description: {$rule_id}: {$offer_descriptions['buy_description']}");

                                            // Create a product sale object
                                            $product_sale = new \YAYDP\Core\Sale_Display\YAYDP_Product_Sale($product);
                                            // Get min/max discount percentages
                                            $discount_percentages = $product_sale->get_min_max_discounts_percent();                                            
                                            // Get min/max discounted prices
                                            $discounted_prices = $product_sale->get_min_max_discounted_price();
                                            
                                            $rules[] = [
                                                'id' => $rule->get_id(),
                                                'name' => $rule->get_name(),
                                                'type' => $rule->get_type(),
                                                'description' => $offer_descriptions['buy_description'],
                                                'min_discount' => $rule->get_min_discount($product),
                                                'max_discount' => $rule->get_max_discount($product)
                                            ];
                                        }
                                    }
                                }
                            }
                        } catch (Exception $e) {
                            error_log("[{$function_name}] Error processing buy_products filter in rule {$rule_id}: " .
                                $e->getMessage());
                        }
                    }
                } else {
                    error_log("[{$function_name}] Rule {$rule_id}: No buy_products filters found");
                }

                // Extract product IDs from get_products (for Buy X Get Y rules)
                if (!empty($rule_data['get_products']['filters'])) {
                    error_log("[{$function_name}] Rule {$rule_id}: Processing get_products filters (" .
                        count($rule_data['get_products']['filters']) . " filters found)");

                    foreach ($rule_data['get_products']['filters'] as $filter_index => $filter) {
                        try {
                            if (!is_array($filter)) {
                                error_log("[{$function_name}] Rule {$rule_id}: Invalid get_products filter at index {$filter_index}");
                                continue;
                            }

                            if ($filter['type'] === 'product' && !empty($filter['value'])) {
                                error_log("[{$function_name}] Rule {$rule_id}: Found get_products filter with " .
                                    count($filter['value']) . " product entries");

                                foreach ($filter['value'] as $product_index => $product_data) {
                                    if (!is_array($product_data)) {
                                        error_log("[{$function_name}] Rule {$rule_id}: Invalid get_products data at index {$product_index}");
                                        continue;
                                    }

                                    if (!empty($product_data['value'])) {
                                        $product_id = (int) $product_data['value'];
                                        if ($product_id == $product->get_id()) {
                                            error_log("[{$function_name}] Rule {$rule_id}: Matches product ID {$product_id} from get_products");
                                            error_log("[{$function_name}] Get description: {$rule_id}: {$offer_descriptions['get_description']}");

                                            // Create a product sale object
                                            $product_sale = new \YAYDP\Core\Sale_Display\YAYDP_Product_Sale($product);
                                            // Get min/max discount percentages
                                            $discount_percentages = $product_sale->get_min_max_discounts_percent();                                            
                                            // Get min/max discounted prices
                                            $discounted_prices = $product_sale->get_min_max_discounted_price();

                                            $rules[] = [
                                                'id' => $rule->get_id(),
                                                'name' => $rule->get_name(),
                                                'type' => $rule->get_type(),
                                                'description' => $offer_descriptions['buy_description'],
                                                'min_discount' => $rule->get_min_discount($product),
                                                'max_discount' => $rule->get_max_discount($product)
                                            ];
                                        }
                                    }
                                }
                            }
                        } catch (Exception $e) {
                            error_log("[{$function_name}] Error processing get_products filter in rule {$rule_id}: " .
                                $e->getMessage());
                        }
                    }
                } else {
                    error_log("[{$function_name}] Rule {$rule_id}: No get_products filters found");
                }
            } catch (Exception $e) {
                $rule_id = isset($rule_id) ? $rule_id : "index_{$rule_index}";
                error_log("[{$function_name}] Error processing rule {$rule_id}: " . $e->getMessage() .
                    " in " . $e->getFile() . " on line " . $e->getLine());
                continue;
            }
        }


        return [
            'has_discount' => (!empty($rules) && has_active_rules($rules)), // this is used to tell the app this is a promo product and to display the message in rules > description
            'rules' => $rules,
            'discount_percentages' => $discount_percentages,
            'discounted_prices' => $discounted_prices,
            'promotion_badges' => array_unique($promotion_badges),
            'schedule_info' => $schedule_info,
            'usage_limits' => $usage_limits,
        ];

    } catch (Exception $e) {
        error_log("[{$function_name}] Unexpected error: " . $e->getMessage() .
            " in " . $e->getFile() . " on line " . $e->getLine());
        return [];
    }
}

/**
 * Check if any rules in the array are currently active/running
 */
function has_active_rules($rules) {
    if (empty($rules)) {
        return false;
    }
    
    $running_rules = yaydp_get_running_product_pricing_rules();
    $running_rule_ids = array_map(function($rule) {
        return $rule->get_id();
    }, $running_rules);
    
    foreach ($rules as $rule) {
        if (in_array($rule['id'], $running_rule_ids)) {
            return true;
        }
    }
    
    return false;
}