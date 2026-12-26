<?php
/**
 * Exercise recovery exclusions and Site Health against real WordPress in disposable CI.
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
        foreach ( array_merge( $manifest['autoload']['files'], [ 'src/class-cli.php' ] ) as $file ) {
            $content = file_get_contents( $repository . '/' . $file );
            if ( 'src/functions.php' === $file ) {
                $content = preg_replace( "/define\( 'WP_APP_VERSION', '[^']+' \)/", "define( 'WP_APP_VERSION', '" . $fixture_version . "' )", $content );
            }
            file_put_contents( $fixture_source . '/' . $file, $content );
        }
        $assets = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $repository . '/assets', FilesystemIterator::SKIP_DOTS ) );
        foreach ( $assets as $asset ) {
            $destination = $fixture_source . '/assets/' . substr( $asset->getPathname(), strlen( $repository . '/assets/' ) );
            wp_mkdir_p( dirname( $destination ) );
            copy( $asset->getPathname(), $destination );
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

$assert = static function ( $condition, $message ) {
    if ( ! $condition ) {
        throw new RuntimeException( $message );
    }
};

if ( 'legacy' === ( $args[0] ?? '' ) ) {
    $bootstrap = WP_PLUGIN_DIR . '/runtime-early/vendor/akirk/wp-app/src/bootstrap.php';
    $original  = file_get_contents( $bootstrap );
    $settings  = get_option( 'wp_app_masterbar_settings', [] );
    try {
        copy( $repository . '/tests/fixtures/legacy-provider-bootstrap.php', $bootstrap );
        update_option( 'wp_app_masterbar_settings', [ 'provider' => 'runtime-newer/runtime-newer.php' ] );
        require_once WP_PLUGIN_DIR . '/runtime-early/runtime-early.php';
        require_once WP_PLUGIN_DIR . '/runtime-newer/runtime-newer.php';
        $assert( '2.9.0' === WP_APP_VERSION && ! isset( $GLOBALS['wp_app_runtime'] ), 'The legacy fixture must load the newer runtime without its bootstrap report.' );
        $fields = WpApp\Settings::runtime_health_info( [] )['wp-app-runtime']['fields'];
        $assert( '2.9.0' === $fields['version']['value'], 'Site Health must identify the runtime loaded by a legacy bootstrap.' );
        $assert( 'runtime-newer/runtime-newer.php' === $fields['provider']['value'], 'Site Health must identify the provider loaded by the legacy bootstrap.' );
        $assert( isset( $fields['runtime-early/runtime-early.php'], $fields['runtime-newer/runtime-newer.php'] ), 'Legacy diagnostics must retain both metadata-backed provider choices.' );
        WP_CLI::success( 'Legacy bootstrap diagnostics retain the actual version, provider, and alternatives.' );
    } finally {
        file_put_contents( $bootstrap, $original );
        update_option( 'wp_app_masterbar_settings', $settings );
    }
    return;
}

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
$providers = wp_app_recovery_providers();
$assert( 'paused' === $providers['runtime-newer/runtime-newer.php']['status'], 'Recovery Mode must exclude the newer provider even though active_plugins still contains it.' );
update_option( 'wp_app_masterbar_settings', [ 'provider' => 'runtime-newer/runtime-newer.php' ] );
require_once WP_PLUGIN_DIR . '/runtime-early/vendor/autoload.php';
$assert( '2.0.0' === WP_APP_VERSION, 'The bundled bootstrap must not load an explicitly selected paused provider indirectly.' );
$info = WpApp\Settings::runtime_health_info( [] );
$assert( '2.0.0' === $info['wp-app-runtime']['fields']['version']['value'], 'Site Health must identify the runtime that actually loaded.' );
$assert( 'paused' === substr( $info['wp-app-runtime']['fields']['runtime-newer/runtime-newer.php']['value'], -6 ), 'Site Health must identify the excluded paused provider.' );
$assert( 'recommended' === WpApp\Settings::runtime_health_test()['status'], 'Site Health must flag an unavailable saved provider.' );
wp_paused_plugins()->delete( 'runtime-newer' );

$only_early = static function ( $plugins ) {
    return array_values( array_diff( $plugins, [ 'runtime-newer/runtime-newer.php' ] ) );
};
add_filter( 'option_active_plugins', $only_early );
$assert( ! isset( wp_app_recovery_providers()['runtime-newer/runtime-newer.php'] ), 'A troubleshooting-disabled provider must not be rediscovered.' );
remove_filter( 'option_active_plugins', $only_early );

// Provider changes must preserve unrelated site settings.
update_option(
    'wp_app_masterbar_settings',
    [
		'provider'         => '',
		'show_login_intro' => false,
	]
);
WP_CLI::success( 'Runtime recovery: paused providers, troubleshooting exclusions, and Site Health diagnostics passed.' );
