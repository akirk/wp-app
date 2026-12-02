<?php
/**
 * Real WordPress reporting contract checks. Uses only a disposable CI database.
 *
 * @package WpApp
 */

if ( '1' !== getenv( 'WPAPPS_ISOLATED_TESTS' ) ) {
    throw new RuntimeException( 'Requires WPAPPS_ISOLATED_TESTS=1 and a disposable WordPress database.' );
}
require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';

$checks = 0;
$assert = static function ( $condition, $message ) use ( &$checks ) {
    ++$checks;
    if ( ! $condition ) {
        throw new RuntimeException( $message );
    }
};
$app    = new WpApp\WpApp( '', 'private-tools', [ 'reporting_id' => 'example-app' ] );
$app->init();
$reporting_post = wp_insert_post(
    [
		'post_type'   => 'page',
		'post_status' => 'publish',
		'post_title'  => 'Public example',
	]
);
// A real extension fixture projects a published WordPress page, using the same API apps use.
$register = static function ( $providers ) use ( $reporting_post ) {
    $providers['example-links'] = [
        'app'         => 'example-app',
        'label'       => 'Contribute public examples',
        'description' => 'Publish public page titles and links after catalog review.',
        'version'     => '1',
        'callback'    => static function () use ( $reporting_post ) {
            return [
				[
					'title'         => get_the_title( $reporting_post ),
					'url'           => get_permalink( $reporting_post ),
					'private_notes' => 'NEVER REPORT',
				],
			];
        },
    ];
    return $providers;
};
add_filter( 'wp_app_reporting_contributions', $register );
try {
    $assert(
        [
			'version'       => 1,
			'apps'          => [ 'example-app' ],
			'contributions' => [],
		] === WpApp\Reporting::payload( [] ),
		'App contributions must require their own consent.'
    );
    $assert( [] === WpApp\Reporting::payload( [ 'contributions' => [ 'example-links' => 'old-contract' ] ] )['contributions'], 'Changing the contribution contract must require fresh consent.' );
    $expected = [
		'example-links' => [
			'app'   => 'example-app',
			'links' => [
				[
					'title' => 'Public example',
					'url'   => get_permalink( $reporting_post ),
				],
			],
		],
	];
    $assert( $expected === WpApp\Reporting::payload( [ 'contributions' => [ 'example-links' => '1' ] ] )['contributions'], 'Consented contributions must contain only public title and URL fields.' );
    $assert( false === get_option( WpApp\Reporting::OPTION ), 'Preparing previews must not enable reporting or create credentials.' );
    // Missing credentials intentionally prevent transmission while exercising the real option lock.
    update_option( WpApp\Reporting::OPTION, [ 'enabled' => true ], false );
    $active_lock = ( time() + 300 ) . ':another-worker';
    add_option( 'wp_app_reporting_lock', $active_lock, '', false );
    WpApp\Reporting::send();
    $assert( $active_lock === get_option( 'wp_app_reporting_lock' ), 'A simultaneous worker must retain its lock.' );
    update_option( 'wp_app_reporting_lock', ( time() - 1 ) . ':terminated-worker', false );
    WpApp\Reporting::send();
    $assert( false === get_option( 'wp_app_reporting_lock' ), 'An expired worker lock must be recovered and released after the attempt.' );
    delete_option( WpApp\Reporting::OPTION );
    ob_start();
    WpApp\Settings::render_settings_page();
    $html = ob_get_clean();
    $assert( 2 === substr_count( $html, '<form ' ) && 2 === substr_count( $html, '</form>' ), 'Reporting must have a separate form from automatic navigation saves.' );
    $assert( false === strpos( $html, 'NEVER REPORT' ) && false !== strpos( $html, 'Public example' ), 'The preview must show public fields without private extension data.' );
    if ( getenv( 'WPAPPS_PREVIEW_PATH' ) ) {
        $head = '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
        foreach ( [ '/wp-includes/css/dashicons.min.css', '/wp-includes/css/dist/base-styles/admin-schemes.min.css', '/wp-admin/css/common.min.css', '/wp-admin/css/forms.min.css', '/wp-includes/css/buttons.min.css', '/wp-content/plugins/wp-app/assets/wp-app-settings.css' ] as $css ) {
            $head .= '<link rel="stylesheet" href="' . esc_url( $css ) . '">';
        }
        file_put_contents( getenv( 'WPAPPS_PREVIEW_PATH' ), $head . '</head><body class="wp-admin wp-core-ui admin-color-modern">' . $html . '<script src="/wp-content/plugins/wp-app/assets/wp-app-settings.js"></script></body></html>' );
    }
} finally {
    remove_filter( 'wp_app_reporting_contributions', $register );
    wp_delete_post( $reporting_post, true );
}
WP_CLI::success( $checks . ' reporting contract checks passed.' );
