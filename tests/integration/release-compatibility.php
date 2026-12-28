<?php
/**
 * Prepare or exercise a release combination against real WordPress, without WordPress stand-ins.
 *
 * @package WpApp
 */
if ( '1' !== getenv( 'WPAPPS_ISOLATED_TESTS' ) ) {
    throw new RuntimeException( 'Requires WPAPPS_ISOLATED_TESTS=1 and disposable WordPress.' );
}
$preparing     = defined( 'WP_CLI' ) && WP_CLI;
$scenario_path = $preparing ? ( $args[0] ?? '' ) : ( $argv[1] ?? '' );
$scenario      = json_decode( file_get_contents( $scenario_path ), true, 512, JSON_THROW_ON_ERROR );

if ( $preparing ) {
    // --skip-plugins ensures an earlier scenario cannot choose the runtime for this one.
    if ( class_exists( 'WpApp\Registry', false ) ) {
        throw new RuntimeException( 'Preparation must run with --skip-plugins.' );
    }
    update_option(
        'active_plugins',
        array_map(
            static function ( $slot ) {
				return $slot . '/main.php';
			},
            $scenario['order']
        )
    );
    $settings = get_option( 'wp_app_masterbar_settings', [] );
    if ( 'verify' !== $scenario['phase'] ) {
        $settings        = [
            'only_show_active_app' => true,
            'show_login_intro'     => false,
            'apps'                 => [ 'compat-a' => [ 'title' => 'Saved before upgrade' ] ],
            'provider'             => '',
        ];
        $fixture_post_id = wp_insert_post(
            [
				'post_title'   => 'Release compatibility content',
				'post_content' => 'Content saved before upgrade.',
				'post_status'  => 'publish',
			],
			true
        );
        if ( is_wp_error( $fixture_post_id ) ) {
            throw new RuntimeException( $fixture_post_id->get_error_message() );
        }
        update_option( 'wp_app_release_content_id', $fixture_post_id );
    }
    if ( array_key_exists( 'selection', $scenario ) ) {
        $settings['provider'] = $scenario['selection'];
    }
    update_option( 'wp_app_masterbar_settings', $settings );
    update_option( 'wp_app_release_expected_settings', $settings );
    return;
}

// This is an ordinary WordPress bootstrap, not WP-CLI's plugin loader. Each
// invocation has fresh PHP declarations and loads the real generated autoloaders.
$_SERVER['REQUEST_METHOD']  = 'GET';
$_SERVER['HTTP_HOST']       = 'localhost:8889';
$_SERVER['REQUEST_URI']     = '/';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
$_SERVER['SCRIPT_NAME']     = '/index.php';
require $scenario['wordpress'] . '/wp-load.php';

$assert        = static function ( $condition, $message ) use ( $scenario ) {
    if ( ! $condition ) {
        throw new RuntimeException( $scenario['name'] . ': ' . $message );
    }
};
$expected_root = realpath( WP_PLUGIN_DIR . '/' . $scenario['expected'] . '/vendor/akirk/wp-app' );
$assert( WP_APP_VERSION === $scenario['expected_version'], 'Runtime version mismatch: ' . WP_APP_VERSION );
$assert( function_exists( 'opcache_get_status' ) && false !== opcache_get_status( false ), 'The request must run with opcache enabled.' );
foreach ( [ 'WpApp\Registry', 'WpApp\WpApp', 'WpApp\Router', 'WpApp\Masterbar', 'WpApp\BaseStorage' ] as $class ) {
    $origin = ( new ReflectionClass( $class ) )->getFileName();
    $assert( 0 === strpos( realpath( $origin ), $expected_root . '/' ), 'Runtime origin mismatch for ' . $class . ': ' . $origin );
}
foreach ( [ 'wp_app_head', 'wp_app_get_asset_url' ] as $function ) {
    $origin = ( new ReflectionFunction( $function ) )->getFileName();
    $assert( 0 === strpos( realpath( $origin ), $expected_root . '/' ), 'Runtime origin mismatch for ' . $function . ': ' . $origin );
}

// Legacy first-loaded registries cannot suppress Composer files added after that
// release. Check every shared source file, and report these known supplemental
// declarations explicitly; candidate-selected cases permit none of them.
$supplemental = [];
foreach ( get_declared_classes() as $class ) {
    if ( 0 !== strpos( $class, 'WpApp\\' ) ) {
        continue;
    }
    $reflection = new ReflectionClass( $class );
    if ( $reflection->isAnonymous() ) {
        continue;
    }
    $origin = $reflection->getFileName();
    if ( 0 === strpos( realpath( $origin ), $expected_root . '/' ) ) {
        continue;
    }
    $relative = strstr( str_replace( '\\', '/', $origin ), '/src/' );
    $assert( ! $scenario['strict_origins'] && $relative && ! is_file( $expected_root . $relative ), 'Runtime origin mismatch for shared declaration ' . $class . ': ' . $origin );
    $supplemental[ $class ] = $origin;
}
$asset          = wp_app_get_asset_url( 'wp-app-encrypted-fields.js' );
$expected_asset = rtrim( WP_PLUGIN_URL, '/' ) . '/' . $scenario['expected'] . '/vendor/akirk/wp-app/assets/wp-app-encrypted-fields.js';
$assert( $asset === $expected_asset, 'Asset origin mismatch: ' . $asset );
$assert( get_option( 'wp_app_masterbar_settings' ) === get_option( 'wp_app_release_expected_settings' ), 'Loading the runtime changed existing app settings.' );

$store    = $GLOBALS['wp_app_release_stores'][ $scenario['order'][0] ];
$database = $store->get_wpdb();
$table    = $database->prefix . 'wp_app_release_rows';
$store->create_tables();
if ( 'verify' !== $scenario['phase'] ) {
    $assert(
        false !== $database->replace(
            $table,
            [
				'id'    => 1,
				'value' => 'Row saved before upgrade.',
			]
        ),
        'Could not seed the application table.'
    );
}
$row = $database->get_var( "SELECT value FROM {$table} WHERE id = 1" );
$assert( 'Row saved before upgrade.' === $row, 'Application storage lost its existing row.' );
$fixture_post = get_post( get_option( 'wp_app_release_content_id' ) );
$assert( $fixture_post && 'Content saved before upgrade.' === $fixture_post->post_content, 'Existing WordPress content changed.' );

// Exercise a real protected consumer request using the runtime's access policy.
add_action(
    'rest_api_init',
    static function () use ( $scenario, $fixture_post, $row ) {
		register_rest_route(
            'wp-app-release/v1',
            '/state',
            [
				'methods'             => 'GET',
				'permission_callback' => static function () use ( $scenario ) {
					return \WpApp\Registry::can_user_access_app( $scenario['order'][0] ) ? true : new WP_Error( 'release_forbidden', 'Administrator required.', [ 'status' => 403 ] );
				},
				'callback'            => static function () use ( $fixture_post, $row ) {
					return [
						'content' => $fixture_post->post_content,
						'row'     => $row,
					];
				},
            ]
		);
	}
);
wp_set_current_user( 0 );
$denied = rest_do_request( '/wp-app-release/v1/state' );
$assert( 403 === $denied->get_status(), 'An anonymous request gained access to protected app data.' );
wp_set_current_user( get_user_by( 'login', 'admin' )->ID );
$allowed = rest_do_request( '/wp-app-release/v1/state' );
$assert(
    200 === $allowed->get_status() && [
		'content' => 'Content saved before upgrade.',
		'row'     => 'Row saved before upgrade.',
	] === $allowed->get_data(),
	'The authorized consumer request failed or returned changed data.'
);
echo json_encode(
    [
		'name'                        => $scenario['name'],
		'runtime'                     => $scenario['expected'],
		'version'                     => WP_APP_VERSION,
		'legacy_supplemental_origins' => $supplemental,
	],
	JSON_THROW_ON_ERROR
) . "\n";
