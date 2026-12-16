<?php
/**
 * Exercise rewrite flushing with real nonce checks in disposable WordPress.
 *
 * @package WpApp
 */

if ( '1' !== getenv( 'WPAPPS_ISOLATED_TESTS' ) ) {
    throw new RuntimeException( 'Requires WPAPPS_ISOLATED_TESTS=1 and a disposable WordPress installation.' );
}
require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';

if ( isset( $args[0] ) ) {
    $_SERVER['REQUEST_URI'] = '/?wp_app_flush=1';
    $_GET['wp_app_flush']   = '1';
    $_REQUEST['_wpnonce']   = 'valid' === $args[0] ? wp_create_nonce( 'wp_app_flush' ) : 'invalid';
    $app = new WpApp\WpApp( '', 'nonce-flush-test' );
    $app->on_wp_loaded();
    throw new RuntimeException( 'Manual flush must terminate after its redirect.' );
}

foreach ( [ 'invalid' => 1, 'valid' => 0 ] as $scenario => $expected ) {
    $result = WP_CLI::runcommand(
        'eval-file ' . escapeshellarg( __FILE__ ) . ' ' . $scenario . ' --user=admin',
        [ 'launch' => true, 'return' => 'all', 'exit_error' => false ]
    );
    if ( $expected !== $result->return_code ) {
        throw new RuntimeException( 'Unexpected manual flush result for ' . $scenario . ': ' . $result->stderr );
    }
}
WP_CLI::success( 'Manual rewrite flushing rejects an invalid nonce and accepts a valid nonce.' );
