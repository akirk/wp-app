<?php
/** Exercise a real app's additions to the theme-rendered snippet page. */
if ( '1' !== getenv( 'WPAPPS_ISOLATED_TESTS' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
    throw new RuntimeException( 'This test requires an isolated WordPress site.' );
}
require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';
$app = new WpApp\WpApp( '', 'books', [ 'app_url' => 'https://example.org/books/' ] );
$paths = [];
add_action(
    'wp_app_login_landing_content',
    function ( $path ) use ( &$paths ) {
        $paths[] = $path;
        echo '<p id="books-addition">Shared reading access</p>';
    }
);
ob_start();
$app->render_login_landing( 'https://example.org/wp-login.php' );
$html = ob_get_clean();
if ( [ 'books' ] !== $paths || false === strpos( $html, '<p id="books-addition">Shared reading access</p>' ) ) {
    throw new RuntimeException( 'The snippet page must render action output and identify its app.' );
}
echo "App snippet action output passed.\n";
