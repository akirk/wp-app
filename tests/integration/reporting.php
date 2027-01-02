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
wp_register_plugin_realpath( WP_PLUGIN_DIR . '/wp-app/composer.json' );
// Exercise the real network off-switch without permitting accidental live submissions.
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
require_once ABSPATH . 'wp-admin/includes/user.php';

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
    $profile_user     = wp_insert_user(
        [
			'user_login'   => 'private-login',
            'user_pass'    => 'isolated-profile-test-password',
			'user_email'   => 'private@example.test',
			'display_name' => 'Public Person',
			'role'         => 'administrator',
		]
    );
    $candidate        = WpApp\ReportingProfile::candidate( get_userdata( $profile_user ) );
    $snapshot         = WpApp\ReportingProfile::snapshot( $candidate, $profile_user );
    $profile_state    = WpApp\ReportingProfile::update_state( [ 'enabled' => true ], $profile_user, true, false, $snapshot );
    $profile_id       = $profile_state['profiles'][ $profile_user ]['id'];
    $expected_profile = [
		'id'         => $profile_id,
		'name'       => 'Public Person',
		'avatar_url' => get_avatar_url(
            $profile_user,
            [
				'size'    => 96,
				'default' => '404',
			]
        ),
		'site_url'   => '',
	];
    $assert( [ $expected_profile ] === WpApp\Reporting::payload( $profile_state )['profiles'], 'Submit exactly the previewed public fields, with no site link unless selected.' );
    wp_update_user(
        [
			'ID'           => $profile_user,
			'display_name' => 'Unreviewed new name',
		]
    );
    $assert( [ $expected_profile ] === WpApp\Reporting::payload( $profile_state )['profiles'], 'Later account changes must not silently replace the submitted preview.' );
    $linked_state                 = WpApp\ReportingProfile::update_state( $profile_state, $profile_user, true, true, $snapshot );
    $expected_profile['site_url'] = home_url( '/' );
    $assert( [ $expected_profile ] === WpApp\Reporting::payload( $linked_state )['profiles'], 'Link consent must add only the exact previewed site URL and preserve profile identity.' );
    $forged = WpApp\ReportingProfile::update_state( $profile_state, $profile_user, true, true, $snapshot . 'x' );
    $assert( is_wp_error( $forged ) && 'profile_preview' === $forged->get_error_code(), 'Tampered previews must not authorize public identities.' );
    $other_person = WpApp\ReportingProfile::update_state( $profile_state, get_current_user_id(), true, false, $snapshot );
    $assert( is_wp_error( $other_person ) && 'profile_preview' === $other_person->get_error_code(), 'A preview cannot authorize sharing on another person’s behalf.' );
    $withdrawn = WpApp\ReportingProfile::update_state( $profile_state, $profile_user, false, false, '' );
    $assert( ! isset( WpApp\Reporting::payload( $withdrawn )['profiles'] ), 'Withdrawing profile consent must omit the profile while preserving private installation reporting.' );
    wp_delete_user( $profile_user );

    $blocked_state = [
		'enabled' => true,
		'id'      => wp_generate_uuid4(),
		'token'   => str_repeat( 'a', 64 ),
	];
    update_option( WpApp\Reporting::OPTION, $blocked_state, false );
    wp_schedule_event( time(), 'hourly', WpApp\Reporting::HOOK );
    add_filter( 'wp_app_reporting_allowed', '__return_false' );
    try {
        WpApp\Reporting::schedule();
        WpApp\Reporting::send();
        ob_start();
        WpApp\Reporting::render_settings();
        $disabled_html = ob_get_clean();
        $assert( '' === $disabled_html && [] === WpApp\Reporting::providers() && [] === WpApp\Reporting::payload( $profile_state ), 'Site policy must suppress offers, profile data and contribution callbacks.' );
        $assert( false === wp_next_scheduled( WpApp\Reporting::HOOK ), 'Disabling reporting must cancel its scheduled task.' );
        $assert( $blocked_state === get_option( WpApp\Reporting::OPTION ), 'A disabled sender must not attempt a request or alter the saved reporting state.' );
    } finally {
        remove_filter( 'wp_app_reporting_allowed', '__return_false' );
        delete_option( WpApp\Reporting::OPTION );
    }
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
        $head .= '</head><body class="wp-admin wp-core-ui admin-color-modern">';
        $footer = '<script src="/wp-content/plugins/wp-app/assets/wp-app-settings.js"></script><script src="/wp-content/plugins/wp-app/assets/wp-app-reporting.js"></script></body></html>';
        file_put_contents( getenv( 'WPAPPS_PREVIEW_PATH' ), $head . $html . $footer );
        $_GET['tab'] = 'permissions';
        ob_start();
        WpApp\Settings::render_settings_page();
        $permissions = ob_get_clean();
        $hidden = new WpApp\WpApp( '', 'hidden-tools', [ 'admin_bar_app_link' => false ] );
        $hidden->init();
        $restricted = new WpApp\WpApp( '', 'restricted-tools', [ 'require_capability' => 'do_not_allow' ] );
        $restricted->init();
        $_GET['user_id'] = get_current_user_id();
        ob_start();
        WpApp\Settings::render_settings_page();
        $member = ob_get_clean();
        unset( $_GET['tab'], $_GET['user_id'] );
        file_put_contents( dirname( getenv( 'WPAPPS_PREVIEW_PATH' ) ) . '/member-preview.html', $head . $member . $footer );
        file_put_contents( dirname( getenv( 'WPAPPS_PREVIEW_PATH' ) ) . '/permissions-preview.html', $head . $permissions . $footer );
    }
} finally {
    remove_filter( 'wp_app_reporting_contributions', $register );
    wp_delete_post( $reporting_post, true );
}
WP_CLI::success( $checks . ' reporting contract checks passed.' );
