<?php
/** Register a private app alongside WordPress's real site-wide login gate. */
require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';
add_action(
    'plugins_loaded',
    function () {
        new WpApp\WpApp( '', 'books', [ 'app_url' => 'https://example.org/books/', 'show_masterbar_for_anonymous' => false ] );
    }
);
add_action( 'template_redirect', 'auth_redirect', 10 );
add_action(
    'wp_app_login_landing_content',
    function ( $path ) {
        if ( 'books' === $path ) {
            echo '<p id="books-addition">Shared reading access</p>';
        }
    }
);
