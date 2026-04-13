<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Register REST API routes
 */
add_action('rest_api_init', function () {

    register_rest_route('api/v1', '/app/version/check', [
        'methods'             => 'GET',
        'callback'            => 'handle_app_version_check',
        'permission_callback' => '__return_true',
        'args'                => [
            'current_version' => [
                'required' => true,
                'type'     => 'string',
            ],
            'platform' => [
                'required' => true,
                'type'     => 'string',
                'enum'     => ['ios', 'android'],
            ],
        ],
    ]);

    register_rest_route('api/v1', '/admin/app/version/update', [
        'methods'             => 'POST',
        'callback'            => 'handle_app_version_update',
		'permission_callback' => function () {
			$user = wp_get_current_user();

			// JWT Auth may not set current_user automatically on some setups.
			if (empty($user) || $user->ID === 0) {
				return new WP_Error(
					'rest_forbidden',
					__('JWT authentication failed or user not logged in.', 'app-version-api'),
					['status' => 401]
				);
			}

			if (!current_user_can('manage_options')) {
				return new WP_Error(
					'rest_forbidden',
					__('Sorry, you do not have permission to perform this action.', 'app-version-api'),
					['status' => 403]
				);
			}

			return true;
		},

        'args' => [
            'platform' => [
                'required' => true,
                'type'     => 'string',
                'enum'     => ['ios', 'android'],
            ],
            'latest_version' => [
                'required' => true,
                'type'     => 'string',
            ],
        ],
    ]);
});

function clean_version( $version ) {
    if ( empty( $version ) ) return '0.0.0';
    $v = preg_replace('/\+.*/', '', $version);   // remove +metadata
    $v = str_replace(' ', '.', $v);              // replace spaces
    $v = preg_replace('/[^0-9.]/', '', $v);      // keep digits and dots only
    return trim($v);
}


function handle_app_version_check( WP_REST_Request $request ) {
    $current_version = $request->get_param('current_version');
    $platform        = strtolower( $request->get_param('platform') );

    // Fetch versions dynamically from wp_options
    $stored = get_option('app_latest_versions', []);

    // Set versions if database is empty
    $ios_version     = $stored['ios']     ?? '1.0.9+112';
    $android_version = $stored['android'] ?? '1.0.9+111';

    // Set URLs if database is empty
    $app_store_url  = get_option('app_store_url', 'https://apps.apple.com/app/id6753070821');
    $play_store_url = get_option('play_store_url', 'https://play.google.com/store/apps/details?id=uk.co.huntsfoodgroup.hfgorder');

    // Determine comparison target
    $latest_version = $platform === 'ios' ? $ios_version : $android_version;

    // If nothing set in DB, default to "no update"
    if ( empty($latest_version) ) {
        return new WP_REST_Response([
            'current_version'        => $current_version,
            'android_latest_version' => $android_version,
            'ios_latest_version'     => $ios_version,
            'force_update'           => false,
            'app_store_url'          => $app_store_url,
            'play_store_url'         => $play_store_url,
            'update_message'         => 'No version data found in database.',
        ], 200);
    }

    // Compare normalized version strings
    $force_update = version_compare(clean_version($current_version), clean_version($latest_version), '<');

    $update_message = $force_update
        ? 'A new version is available. Please update to continue.'
        : 'You are using the latest version.';

    return new WP_REST_Response([
        'current_version'        => $current_version,
        'android_latest_version' => $android_version,
        'ios_latest_version'     => $ios_version,
        'force_update'           => $force_update,
        'app_store_url'          => $app_store_url,
        'play_store_url'         => $play_store_url,
        'update_message'         => $update_message,
    ], 200);
}

/**
 * ✅ POST /api/v1/admin/app/version/update
 * Admin updates app version and saves to wp_options.
 */
function handle_app_version_update( WP_REST_Request $request ) {
    $platform       = strtolower( $request->get_param('platform') );
    $latest_version = $request->get_param('latest_version');

    // Fetch current stored versions
    $versions = get_option('app_latest_versions', [
        'ios' => '',
        'android' => '',
    ]);

    // Update specific platform
    $versions[$platform] = $latest_version;

    // Save back to database
    update_option('app_latest_versions', $versions);

    return new WP_REST_Response([
        'success'  => true,
        'message'  => ucfirst($platform) . ' version updated successfully.',
        'versions' => $versions,
    ], 200);
}
