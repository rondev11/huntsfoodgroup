<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

function mpa_register_mobile_promotions_route() {
    register_rest_route(
        'custom/v1',
        '/promotions',
        array(
            'methods'             => 'GET',
            'callback'            => 'mpa_get_mobile_promotions',
            'permission_callback' => '__return_true',
            'args'                => array(
                'id' => array(
                    'description'       => 'ID of a single mobile-promotion post.',
                    'type'              => 'integer',
                    'required'          => false,
                    'sanitize_callback' => 'absint',
                    'minimum'           => 1,
                ),
                'page' => array(
                    'description'       => 'Product page for each promotion.',
                    'type'              => 'integer',
                    'default'           => 1,
                    'sanitize_callback' => 'absint',
                    'minimum'           => 1,
                ),
                'products_per_page' => array(
                    'description'       => 'Number of products per promotion (0 = all).',
                    'type'              => 'integer',
                    'default'           => 10,
                    'sanitize_callback' => 'absint',
                    'minimum'           => 0,
                ),
            ),
        )
    );
}
add_action( 'rest_api_init', 'mpa_register_mobile_promotions_route' );

function mpa_get_mobile_promotions( WP_REST_Request $request ) {

    // Optional single promotion ID
    $promotion_id = (int) $request->get_param('id');

    $products_page     = max( 1, (int) $request->get_param('page') );
    $products_per_page = (int) $request->get_param('products_per_page');
    if ( $products_per_page < 0 ) {
        $products_per_page = 0;
    }

    $args = array(
        'post_type'      => 'mobile-promotion', 
        'post_status'    => 'publish',
        'posts_per_page' => -1,
        'orderby'        => 'menu_order',
        'order'          => 'ASC',
    );

    if ( $promotion_id > 0 ) {
        $args['p'] = $promotion_id;
    }

    $query = new WP_Query($args);

    // If single ID requested but not found → 404
    if ( $promotion_id > 0 && ! $query->have_posts() ) {
        return new WP_Error(
            'not_found',
            'Mobile promotion not found.',
            array('status' => 404)
        );
    }

    $items = array();

    if ( $query->have_posts() ) {
        while ( $query->have_posts() ) {
            $query->the_post();

            $post_id = get_the_ID();

            $sub_header       = function_exists('get_field') ? get_field('sub_header', $post_id) : '';
            $promotion_expiry = function_exists('get_field') ? get_field('_promotion_expiry', $post_id) : null;
            $products_field   = function_exists('get_field') ? get_field('_promotion_products', $post_id) : array();
            $header_image     = function_exists('get_field') ? get_field('_header_image', $post_id) : '';
            $button           = function_exists('get_field') ? get_field('_button', $post_id) : '';

            if (is_array($header_image) && isset($header_image['url'])) {
                $header_image = $header_image['url'];
            }
            if (is_array($button) && isset($button['url'])) {
                $button = $button['url'];
            }

            if (!is_array($products_field)) {
                $products_field = array();
            }

            $total_products = count($products_field);

            // Product pagination
            if ($products_per_page > 0 && $total_products > 0) {
                $offset         = ($products_page - 1) * $products_per_page;
                $products_slice = array_slice($products_field, $offset, $products_per_page);
            } else {
                $products_slice = $products_field; // all products
            }

            $promotion_products = array();

            foreach ( $products_slice as $product_item ) {

                if ( is_object($product_item) && isset($product_item->ID) ) {
                    $product_id = $product_item->ID;
                } elseif ( is_array($product_item) && isset($product_item['product']) ) {
                    $product_id = is_object($product_item['product'])
                        ? $product_item['product']->ID
                        : (int) $product_item['product'];
                } else {
                    $product_id = (int) $product_item;
                }

                if (!$product_id) continue;

                $promotion_products[] = array(
                    'id'    => $product_id,
                    'title' => get_the_title($product_id),
                    'image' => get_the_post_thumbnail_url($product_id, 'full'),
                );
            }

            if ( $promotion_id > 0 ) {
                wp_reset_postdata();
                return rest_ensure_response( $promotion_products );
            }

            $total_pages = $products_per_page > 0
                ? ceil($total_products / $products_per_page)
                : 1;

            $items[] = array(
                'id'    => $post_id,
                'title' => array(
                    'rendered' => get_the_title($post_id),
                ),
                'acf'   => array(
                    'sub_header'          => $sub_header ?: '',
                    '_promotion_expiry'   => $promotion_expiry ?: null,
                    '_promotion_products' => $promotion_products,
                    '_header_image'       => $header_image,
                    '_button'             => $button,
                    '_products_pagination' => array(
                        'page'           => $products_page,
                        'per_page'       => $products_per_page,
                        'total_products' => $total_products,
                        'total_pages'    => $total_pages,
                    ),
                ),
            );
        }

        wp_reset_postdata();
    }

    return rest_ensure_response($items);
}
