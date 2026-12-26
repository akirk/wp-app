<?php
/**
 * Plugin Name: Runtime recovery test consumer
 * Description: Used only in disposable CI.
 */
require_once __DIR__ . '/vendor/autoload.php';
WpApp\Settings::init();
if ( get_option( 'wp_app_runtime_break_newer' ) && '2.9.0' === WP_APP_VERSION ) {
    trigger_error( 'Intentional runtime recovery fixture failure', E_USER_ERROR );
}
add_action(
    'rest_api_init',
    static function () {
        register_rest_route(
            'runtime-test/v1',
            '/report',
            [
                'methods'             => 'GET',
                'permission_callback' => '__return_true',
                'callback'            => static function () {
                    return [
						'version'         => WP_APP_VERSION,
                        'configured'      => defined( 'WP_APP_RUNTIME_PROVIDER' ) ? WP_APP_RUNTIME_PROVIDER : null,
                        'opcache_enabled' => function_exists( 'opcache_get_status' ) && false !== opcache_get_status( false ),
						'report'          => $GLOBALS['wp_app_runtime'] ?? [],
					];
                },
            ]
        );
    }
);
