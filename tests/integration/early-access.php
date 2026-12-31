<?php
/** Exercise anonymous app policy before a site-wide login gate in real HTTP requests. */
if ( '1' !== getenv( 'WPAPPS_ISOLATED_TESTS' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
    throw new RuntimeException( 'This test requires an isolated WordPress site.' );
}
require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';
$settings = get_option( WpApp\Settings::OPTION, [] );
$permalinks = get_option( 'permalink_structure' );
$fixture = WPMU_PLUGIN_DIR . '/wp-app-early-access-test.php';
if ( file_exists( $fixture ) ) {
    throw new RuntimeException( 'The app access fixture must not overwrite an existing plugin.' );
}
wp_mkdir_p( WPMU_PLUGIN_DIR );
file_put_contents( $fixture, '<?php require ' . var_export( dirname( __DIR__ ) . '/fixtures/early-access-app.php', true ) . ';' );
new WpApp\WpApp( '', 'books', [ 'app_url' => 'https://example.org/books/' ] );
$GLOBALS['wp_rewrite']->set_permalink_structure( '/%postname%/' );
flush_rewrite_rules( false );
if ( ! isset( get_option( 'rewrite_rules' )['^books/?$'] ) ) {
    throw new RuntimeException( 'The disposable site must resolve the app rewrite rule.' );
}
$log = tempnam( sys_get_temp_dir(), 'wp-app-early-access-' );
$server = null;
try {
    $server = proc_open(
        [ PHP_BINARY, '-S', 'localhost:8888', '-t', ABSPATH ],
        [ 0 => [ 'pipe', 'r' ], 1 => [ 'file', $log, 'a' ], 2 => [ 'file', $log, 'a' ] ],
        $pipes,
        ABSPATH
    );
    if ( ! is_resource( $server ) ) {
        throw new RuntimeException( 'Could not start the disposable WordPress HTTP server.' );
    }
    fclose( $pipes[0] );
    $base = 'http://localhost:8888';
    for ( $attempt = 0; $attempt < 50; ++$attempt ) {
        $response = wp_remote_get( $base . '/', [ 'redirection' => 0, 'timeout' => 2 ] );
        if ( ! is_wp_error( $response ) ) {
            break;
        }
        usleep( 100000 );
    }
    $request = function ( $path ) use ( $base ) {
        $response = wp_remote_get( $base . $path, [ 'redirection' => 0, 'timeout' => 10 ] );
        if ( is_wp_error( $response ) ) {
            throw new RuntimeException( $response->get_error_message() );
        }
        return $response;
    };
    foreach ( [ 'landing', 'redirect', 'redirect_plain', '404' ] as $choice ) {
        update_option( WpApp\Settings::OPTION, WpApp\Settings::sanitize_settings( [ 'login_behavior' => $choice ] ) );
        foreach ( [ '/books/', '/books/deep/link/' ] as $path ) {
            $response = $request( $path );
            $status = wp_remote_retrieve_response_code( $response );
            $body = wp_remote_retrieve_body( $response );
            $location = wp_remote_retrieve_header( $response, 'location' );
            if ( 'landing' === $choice ) {
                if ( 200 !== $status || false === strpos( $body, 'id="books-addition"' ) || false === strpos( $body, 'wp-app-landing-intro' ) || false !== strpos( $body, 'id="wpadminbar"' ) ) {
                    throw new RuntimeException( 'The app snippet and its additions must render before the site login gate: ' . $path . ' (' . $status . ', ' . $location . ').' );
                }
            } elseif ( '404' === $choice ) {
                if ( 404 !== $status || $location || false !== strpos( $body, 'wp-login.php' ) || false !== strpos( $body, 'books-addition' ) ) {
                    throw new RuntimeException( 'Anonymous 404 must hide login links and app additions.' );
                }
            } elseif ( 302 !== $status || false === strpos( $location, 'redirect_to=' ) || ( 'redirect' === $choice ) !== ( false !== strpos( $location, 'wp_app=books' ) ) ) {
                throw new RuntimeException( 'The app login policy must preserve its destination and optional context: ' . $choice . '.' );
            }
        }
    }
    foreach ( [ '/', '/books-other/' ] as $path ) {
        $response = $request( $path );
        if ( 302 !== wp_remote_retrieve_response_code( $response ) || false === strpos( wp_remote_retrieve_header( $response, 'location' ), 'wp-login.php' ) ) {
            throw new RuntimeException( 'Non-app requests must still reach the site-wide login gate.' );
        }
    }
    // Exercise the real admin form, nonce, redirect and signed-in router together.
    $admin_id = get_user_by( 'login', 'admin' )->ID;
    $expires = time() + 300;
    $sessions = WP_Session_Tokens::get_instance( $admin_id );
    $token = $sessions->create( $expires );
    $cookies = [
        AUTH_COOKIE => wp_generate_auth_cookie( $admin_id, $expires, 'auth', $token ),
        LOGGED_IN_COOKIE => wp_generate_auth_cookie( $admin_id, $expires, 'logged_in', $token ),
    ];
    $options = [ 'cookies' => $cookies, 'redirection' => 0, 'timeout' => 10 ];
    $editor = wp_remote_get( admin_url( 'options-general.php?page=wp-apps&tab=permissions&user_id=' . $admin_id ), $options );
    $html = wp_remote_retrieve_body( $editor );
    $fields = new WP_HTML_Tag_Processor( $html );
    while ( $fields->next_tag( 'input' ) ) {
        if ( '_wpnonce' === $fields->get_attribute( 'name' ) ) {
            $nonce = $fields->get_attribute( 'value' );
            break;
        }
    }
    if ( false === strpos( $html, 'name="permissions[books]"' ) || empty( $nonce ) ) {
        throw new RuntimeException( 'The permissions tab must render a nonce and an app selector.' );
    }
    foreach ( [ 'deny' => 403, 'default' => 404 ] as $decision => $expected ) {
        $inline = 'deny' === $decision;
        $save = wp_remote_post( admin_url( $inline ? 'admin-ajax.php' : 'admin-post.php' ), $options + [
            'body' => [
                'action' => 'wp_app_permissions',
                'user_id' => $admin_id,
                '_wpnonce' => $nonce,
                'permission_app' => 'books',
                'permissions' => [ 'books' => $decision ],
            ],
        ] );
        if ( $inline ) {
            $result = json_decode( wp_remote_retrieve_body( $save ), true );
            if ( empty( $result['success'] ) || false !== $result['data']['allowed'] ) {
                throw new RuntimeException( 'An inline denial must report that the user no longer has access.' );
            }
        } elseif ( 302 !== wp_remote_retrieve_response_code( $save ) || false === strpos( wp_remote_retrieve_header( $save, 'location' ), 'permissions_saved=1' ) ) {
            throw new RuntimeException( 'Saving permissions must return to the user editor.' );
        }
        $status = wp_remote_retrieve_response_code( wp_remote_get( $base . '/books/missing/', $options ) );
        if ( $expected !== $status ) {
            throw new RuntimeException( 'Expected ' . $expected . ' for ' . $decision . ', got ' . $status );
        }
    }
    WP_CLI::success( 'App snippet, contextual/plain login redirects and 404 resolve before the site login gate; non-app requests remain protected.' );
} finally {
    if ( isset( $token ) ) {
        $sessions->destroy( $token );
        delete_user_option( $admin_id, WpApp\Settings::PERMISSIONS );
    }
    if ( is_resource( $server ) ) {
        proc_terminate( $server );
        proc_close( $server );
    }
    unlink( $fixture );
    unlink( $log );
    update_option( WpApp\Settings::OPTION, $settings );
    $GLOBALS['wp_rewrite']->set_permalink_structure( $permalinks );
    flush_rewrite_rules( false );
}
