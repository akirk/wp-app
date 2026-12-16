<?php
/**
 * Verify bundled library catalogs with real WordPress in disposable CI.
 *
 * @package WpApp
 */

if ( '1' !== getenv( 'WPAPPS_ISOLATED_TESTS' ) ) {
    throw new RuntimeException( 'Requires WPAPPS_ISOLATED_TESTS=1 and a disposable WordPress installation.' );
}
require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';
require_once ABSPATH . WPINC . '/pomo/mo.php';

// Use a consumer with a different slug and a nested Composer package.
$consumer = WP_PLUGIN_DIR . '/catalog-consumer/vendor/akirk';
wp_mkdir_p( $consumer );
symlink( dirname( __DIR__, 2 ), $consumer . '/wp-app' );
wp_register_plugin_realpath( $consumer . '/wp-app/src/functions.php' );
$package   = dirname( __DIR__, 2 );
$languages = $package . '/languages';
$catalog   = $languages . '/wp-app-' . determine_locale() . '.mo';
$mo        = new MO();
$mo->set_header( 'Content-Type', 'text/plain; charset=UTF-8' );
$mo->set_header( 'Language', determine_locale() );
$mo->add_entry( new Translation_Entry( [ 'singular' => 'WP Apps', 'translations' => [ 'Framework catalog translation' ] ] ) );
$mo->add_entry( new Translation_Entry( [ 'singular' => 'Log In', 'translations' => [ 'Framework-only login translation' ] ] ) );

if ( ! $mo->export_to_file( $catalog ) ) {
    throw new RuntimeException( 'Could not write disposable framework catalog.' );
}
try {
    unload_textdomain( 'wp-app', true );
    wp_app_load_textdomain();
    if ( 'Framework catalog translation' !== __( 'WP Apps', 'wp-app' ) ) {
        throw new RuntimeException( 'The framework must load its own catalog from inside its package.' );
    }
    ob_start();
    WpApp\Settings::render_settings_page();
    $html = ob_get_clean();
    if ( false === strpos( $html, '<h1>Framework catalog translation</h1>' ) ) {
        throw new RuntimeException( 'The framework settings page must use its own catalog.' );
    }
    if ( 'WP Apps' !== __( 'WP Apps', 'consumer-test' ) || 'Log In' !== __( 'Log In', 'default' ) ) {
        throw new RuntimeException( 'Framework catalogs must not replace consumer or core translations.' );
    }
} finally {
    unload_textdomain( 'wp-app', true );
    unlink( $catalog );
    unlink( $consumer . '/wp-app' );
}
WP_CLI::success( 'Bundled framework catalog loads independently of consumer and core domains.' );
