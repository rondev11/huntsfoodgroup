<?php
if ( ! defined( 'ABSPATH' ) ) exit;

add_action( 'rest_api_init', function() {

    // Override multiple products endpoint
    register_rest_route( 'yith/wishlist/v1', '/products', [
        'methods'  => 'GET',
        'callback' => 'my_custom_yith_wishlist_products',
        'args'     => [
            'product_ids' => [
                'type'     => 'array',
                'required' => true,
            ],
        ],
        'permission_callback' => '__return_true',
    ]);

    // Override single product endpoint
    register_rest_route( 'yith/wishlist/v1', '/products/(?P<product_id>[\d]+)', [
        'methods'  => 'GET',
        'callback' => 'my_custom_yith_wishlist_product_single',
        'args'     => [
            'product_id' => [
                'type'     => 'integer',
                'required' => true,
            ],
        ],
        'permission_callback' => '__return_true',
    ]);

});


function my_custom_yith_product_payload( WC_Product $product ) {

    $product_id = $product->get_id();

    $is_added = YITH_WCWL_Wishlists()->is_product_in_wishlist( $product_id );

    $count = function_exists( 'YITH_WCWL_Count' )
        ? YITH_WCWL_Count()->count_product_in_wishlists( $product_id )
        : 0;

    $wishlists = [];
    $user_wishlists = YITH_WCWL_Wishlists()->get_current_user_wishlists();

    if ( ! empty( $user_wishlists ) ) {
        foreach ( $user_wishlists as $wl ) {
            $items = $wl->get_items();
            foreach ( $items as $item ) {

                $prod_id = $item->get_product_id();
                if ( (int) $prod_id === (int) $product_id ) {

                    $wishlists[] = [
                        'id'   => $wl->get_id(),
                        'name' => $wl->get_name(),
                        'url'  => $wl->get_url(),
                    ];
                }
            }
        }
    }

    $pid = $product_id;
    $pack        = function_exists('get_field') ? get_field('wc_pack_size', $pid) : get_post_meta($pid, 'wc_pack_size', true);
    $case        = function_exists('get_field') ? get_field('wc_case_size', $pid) : get_post_meta($pid, 'wc_case_size', true);
    $ingredients = function_exists('get_field') ? get_field('_ingredients', $pid) : get_post_meta($pid, '_ingredients', true);
    $is_weighted = function_exists('get_field') ? get_field('is_weighted', $pid) : get_post_meta($pid, 'is_weighted', true);

    $has_weighted = (!empty($is_weighted) || $is_weighted == 'y');

    $custom = [
        'wc_pack_size' => $pack ?: '',
        'wc_case_size' => $case ?: '',
        'ingredients'  => $ingredients ?: '',
        'allergens'    => [],
        'is_weighted'                  => $has_weighted,
        '_sbw_min_weight'              => get_post_meta($pid, '_sbw_min_weight', true),
        '_sbw_increments'              => get_post_meta($pid, '_sbw_increments', true),
        '_sbw_max_weight'              => get_post_meta($pid, '_sbw_max_weight', true),
        '_sbw_stock_weight'            => get_post_meta($pid, '_sbw_stock_weight', true),
        '_sbw_manage_stock_by_weight'  => get_post_meta($pid, '_sbw_manage_stock_by_weight', true),
    ];

    if ( class_exists( 'WC_Allergens_Product' ) ) {
        $allergen_display = new WC_Allergens_Product();
        $allergen_list = [ 'gluten','dairy','nuts','soy','eggs','fish','shellfish','celery','mustard','sesame','sulfites','peanuts','lupin','molluscs' ];
        foreach ( $allergen_list as $allergen ) {
            $status = $allergen_display->get_allergen_status( $pid, $allergen );
            $image_filename = $allergen_display->get_allergen_image_filename( $status ?: 'none', $allergen );
            $image_path = $allergen_display->verify_image_path( $image_filename );
            $custom['allergens'][] = [
                'name'   => $allergen,
                'status' => $status ?: 'none',
                'image'  => $image_path ? esc_url($image_path) : null,
                'alt'    => sprintf( __( '%s allergen status', 'wc-allergens' ), $allergen ),
            ];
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

    return [
		$product_id => [
			'name'        => $product->get_name(),
			'permalink'   => $product->get_permalink(),
			'image'       => wp_get_attachment_image_url( $product->get_image_id(), 'woocommerce_thumbnail' ),
			'price_html'  => $product->get_price_html(),
			'is_in_stock' => $product->is_in_stock(),

			'isAdded'   => (bool)$is_added,
			'count'     => (int)$count,
			'wishlists' => $wishlists,

			'extensions' => [
				'product-meta' => [
					'meta_data' => $custom,
				],
			],
        ]
    ];
}


function my_custom_yith_wishlist_products( WP_REST_Request $request ) {
    $product_ids = $request->get_param('product_ids');
    if ( ! is_array( $product_ids ) ) return rest_ensure_response([]);

    $response = [];

    foreach ( $product_ids as $product_id ) {
        $product = wc_get_product( $product_id );
        if ( $product ) {
            $response[] = my_custom_yith_product_payload( $product );
        }
    }
    return rest_ensure_response( $response );
}

function my_custom_yith_wishlist_product_single( WP_REST_Request $request ) {
    $product_id = $request->get_param('product_id');
    $product = wc_get_product( $product_id );

    if ( ! $product ) {
        return new WP_Error( 'no_product', 'Product not found', [ 'status' => 404 ] );
    }

    return rest_ensure_response( my_custom_yith_product_payload( $product ) );
}
