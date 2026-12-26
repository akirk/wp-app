<?php
/**
 * Exercise runtime recovery against real WordPress sessions in disposable CI.
 *
 * @package WpApp
 */
if ( '1' !== getenv( 'WPAPPS_ISOLATED_TESTS' ) ) {
    throw new RuntimeException( 'Requires WPAPPS_ISOLATED_TESTS=1 and a disposable WordPress installation.' );
}

$repository = dirname( __DIR__, 2 );
if ( 'setup' === ( $args[0] ?? '' ) ) {
    $manifest = json_decode( file_get_contents( $repository . '/composer.json' ), true );
    foreach ( [
		'early' => '2.0.0',
		'newer' => '2.9.0',
	] as $fixture_name => $fixture_version ) {
        $fixture_source = sys_get_temp_dir() . '/wp-app-runtime-sources/' . $fixture_name;
        wp_mkdir_p( $fixture_source . '/src/rest' );
        foreach ( array_merge( $manifest['autoload']['files'], [ 'src/class-runtime.php', 'src/class-cli.php' ] ) as $file ) {
            $content = file_get_contents( $repository . '/' . $file );
            if ( 'src/bootstrap.php' === $file && 'early' === $fixture_name ) {
                // The actual previous bootstrap proves the MU companion can precede an old loader.
                $content = file_get_contents( $repository . '/tests/fixtures/legacy-provider-bootstrap.php' );
            }
            if ( 'src/functions.php' === $file ) {
                $content = preg_replace( "/define\( 'WP_APP_VERSION', '[^']+' \)/", "define( 'WP_APP_VERSION', '" . $fixture_version . "' )", $content );
            }
            file_put_contents( $fixture_source . '/' . $file, $content );
        }
        $manifest['version'] = $fixture_version;
        file_put_contents( $fixture_source . '/composer.json', wp_json_encode( $manifest ) );
        $fixture_plugin = WP_PLUGIN_DIR . '/runtime-' . $fixture_name;
        wp_mkdir_p( $fixture_plugin );
        file_put_contents(
            $fixture_plugin . '/composer.json',
            wp_json_encode(
                [
                    'name'         => 'test/runtime-' . $fixture_name,
                    'require'      => [ 'akirk/wp-app' => $fixture_version ],
                    'repositories' => [
						[
							'type'    => 'path',
							'url'     => $fixture_source,
							'options' => [ 'symlink' => false ],
						],
					],
                ]
            )
        );
        file_put_contents( $fixture_plugin . '/runtime-' . $fixture_name . '.php', file_get_contents( $repository . '/tests/fixtures/runtime-consumer.php' ) );
    }
    wp_mkdir_p( WPMU_PLUGIN_DIR );
    copy( $repository . '/tools/wp-app-recovery.php', WPMU_PLUGIN_DIR . '/wp-app-recovery.php' );
    wp_insert_user(
        [
			'user_login' => 'runtime-subscriber',
			'user_pass'  => 'isolated-test-password',
			'role'       => 'subscriber',
		]
    );
    // Composer is run by CI before activation; no plugin bootstrap executes during setup.
    update_option( 'active_plugins', [ 'runtime-early/runtime-early.php', 'runtime-newer/runtime-newer.php' ] );
    WP_CLI::success( 'Runtime fixtures prepared.' );
    return;
}

require_once $repository . '/src/class-runtime.php';
$assert = static function ( $condition, $message ) {
    if ( ! $condition ) {
        throw new RuntimeException( $message );
    }
};

// A real recovery session stores a paused provider separately from active_plugins.
define( 'WP_RECOVERY_MODE_SESSION_ID', 'wp-app-runtime-integration' );
wp_recovery_mode()->initialize();
$pause_error = [
	'type'    => E_ERROR,
	'file'    => WP_PLUGIN_DIR . '/runtime-newer/runtime-newer.php',
	'line'    => 1,
	'message' => 'Fixture pause',
];
wp_paused_plugins()->set( 'runtime-newer', $pause_error );
$providers = WpApp\Runtime::providers();
$assert( 'paused' === $providers['runtime-newer/runtime-newer.php']['status'], 'Recovery Mode must exclude the newer provider even though active_plugins still contains it.' );
update_option( 'wp_app_masterbar_settings', [ 'provider' => 'runtime-newer/runtime-newer.php' ] );
WpApp\Runtime::load( WP_PLUGIN_DIR . '/runtime-early/vendor/akirk/wp-app', true );
$assert( '2.0.0' === WP_APP_VERSION, 'An explicitly selected paused provider must not be loaded indirectly.' );
$info = WpApp\Runtime::debug_information( [] );
$assert( 'paused' === substr( $info['wp-app-runtime']['fields']['runtime-newer/runtime-newer.php']['value'], -6 ), 'Site Health must identify the excluded paused provider.' );
wp_paused_plugins()->delete( 'runtime-newer' );

// The same filtered active list used by Health Check must control our discovery.
$only_early = static function ( $plugins ) {
    return array_values( array_diff( $plugins, [ 'runtime-newer/runtime-newer.php' ] ) );
};
add_filter( 'option_active_plugins', $only_early );
$assert( ! isset( WpApp\Runtime::providers()['runtime-newer/runtime-newer.php'] ), 'A troubleshooting-disabled provider must not be rediscovered.' );
remove_filter( 'option_active_plugins', $only_early );

// A trial grant belongs to one real WordPress login, and revoked sessions stop working.
$admin                            = get_user_by( 'login', 'admin' );
$session                          = WP_Session_Tokens::get_instance( $admin->ID );
$token                            = $session->create( time() + HOUR_IN_SECONDS );
$cookie                           = wp_generate_auth_cookie( $admin->ID, time() + HOUR_IN_SECONDS, 'logged_in', $token );
$key                              = bin2hex( random_bytes( 32 ) );
$_COOKIE[ LOGGED_IN_COOKIE ]      = $cookie;
$_COOKIE[ WpApp\Runtime::COOKIE ] = $key;
$grant                            = [
	'user'        => $admin->ID,
	'cookie_hash' => hash( 'sha256', $cookie ),
	'provider'    => 'first',
	'expires'     => time() + HOUR_IN_SECONDS,
];
set_transient( 'wp_app_trial_' . hash( 'sha256', $key ), $grant, HOUR_IN_SECONDS );
$assert( [ 'first', 'session trial' ] === WpApp\Runtime::preference(), 'A valid login-bound trial must override saved policy.' );
$_COOKIE[ LOGGED_IN_COOKIE ] .= 'tampered';
$assert( [] === WpApp\Runtime::trial(), 'A trial must not work with another or altered login cookie.' );
$_COOKIE[ LOGGED_IN_COOKIE ] = $cookie;
$session->destroy( $token );
$assert( [] === WpApp\Runtime::trial(), 'Revoking the WordPress session must revoke the trial immediately.' );

$revoked_id = wp_insert_user(
    [
		'user_login' => 'runtime-revoked',
		'user_pass'  => 'isolated-test-password',
		'role'       => 'administrator',
	]
);
if ( is_wp_error( $revoked_id ) ) {
    $revoked_id = get_user_by( 'login', 'runtime-revoked' )->ID;
}
$revoked_user = new WP_User( $revoked_id );
$revoked_user->set_role( 'administrator' );
$revoked_token               = WP_Session_Tokens::get_instance( $revoked_id )->create( time() + HOUR_IN_SECONDS );
$revoked_cookie              = wp_generate_auth_cookie( $revoked_id, time() + HOUR_IN_SECONDS, 'logged_in', $revoked_token );
$_COOKIE[ LOGGED_IN_COOKIE ] = $revoked_cookie;
$grant['user']               = $revoked_id;
$grant['cookie_hash']        = hash( 'sha256', $revoked_cookie );
set_transient( 'wp_app_trial_' . hash( 'sha256', $key ), $grant, HOUR_IN_SECONDS );
$assert( 'first' === ( WpApp\Runtime::trial()['provider'] ?? '' ), 'The administrator grant must be valid before role revocation.' );
$revoked_user->set_role( 'subscriber' );
$assert( [] === WpApp\Runtime::trial(), 'Removing administrator capabilities must revoke the trial without waiting for its expiry.' );

update_option( 'wp_app_masterbar_settings', [] );
WP_CLI::success( 'Runtime recovery: paused providers, troubleshooting exclusions, Site Health diagnostics, login binding, and session revocation passed.' );
