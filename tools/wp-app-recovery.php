<?php
/**
 * Plugin Name: WP Apps Site Health Recovery
 * Description: Optional independent Site Health controls for the shared WP Apps runtime.
 * Version: 1.0.0
 * Install this standalone file in wp-content/mu-plugins. Not included in package archives.
 */
// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local Composer metadata without executing provider code.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Discover only providers enabled by the request's filtered activation lists. */
function wp_app_recovery_providers() {
    $GLOBALS['wp_app_recovery_scanning'] = true;
    try {
        $network = is_multisite() ? (array) get_site_option( 'active_sitewide_plugins', [] ) : [];
        $site    = (array) get_option( 'active_plugins', [] );
    } finally {
        unset( $GLOBALS['wp_app_recovery_scanning'] );
    }
    ksort( $network );
    $active    = array_unique( array_merge( array_keys( $network ), $site ) );
    $paused    = wp_is_recovery_mode() ? wp_paused_plugins()->get_all() : [];
    $providers = [];
    foreach ( $active as $plugin ) {
        if ( ! is_string( $plugin ) || false !== strpos( $plugin, '..' ) || ! preg_match( '#^(?:[a-z0-9._-]+/)+[a-z0-9._-]+\.php$#i', $plugin ) || ! is_file( WP_PLUGIN_DIR . '/' . $plugin ) ) {
            continue;
        }
        $root     = WP_PLUGIN_DIR . '/' . dirname( $plugin );
        $metadata = is_readable( $root . '/composer.json' ) ? json_decode( file_get_contents( $root . '/composer.json' ), true ) : [];
        $vendor   = $metadata['config']['vendor-dir'] ?? 'vendor';
        if ( ! is_string( $vendor ) || false !== strpos( $vendor, '..' ) || ! preg_match( '#^[a-z0-9._-]+(?:/[a-z0-9._-]+)*$#i', $vendor ) ) {
            continue;
        }
        $path = $root . '/' . $vendor . '/akirk/wp-app';
        if ( ! is_dir( $path ) ) {
            continue;
        }
        $manifest = is_readable( $path . '/composer.json' ) ? json_decode( file_get_contents( $path . '/composer.json' ), true ) : [];
        $files    = $manifest['autoload']['files'] ?? [];
        $complete = is_array( $files ) && in_array( 'src/bootstrap.php', $files, true ) && in_array( 'src/class-registry.php', $files, true );
        foreach ( (array) $files as $file ) {
            if ( ! is_string( $file ) || ! preg_match( '#^src/(?:[a-z0-9_-]+/)*[a-z0-9_-]+\.php$#i', $file ) || ! is_readable( $path . '/' . $file ) ) {
                $complete = false;
            }
        }
        $source               = is_readable( $path . '/src/functions.php' ) ? file_get_contents( $path . '/src/functions.php' ) : '';
        $version              = preg_match( '/define\(\s*[\'"]WP_APP_VERSION[\'"]\s*,\s*[\'"]([^\'"]+)[\'"]\s*\)/', $source, $matches ) ? $matches[1] : '';
        $providers[ $plugin ] = [
            'path'    => $path,
            'version' => $version,
            'status'  => isset( $paused[ explode( '/', $plugin )[0] ] ) ? 'paused' : ( $complete ? 'available' : 'incomplete' ),
            'files'   => $files,
        ];
    }
    return $providers;
}

/** Isolation is explicit, never triggered just by an unauthenticated query parameter. */
function wp_app_recovery_isolated_request() {
    if ( ! is_admin() || ! ( wp_is_recovery_mode() || ( defined( 'WP_APP_RUNTIME_RECOVERY' ) && WP_APP_RUNTIME_RECOVERY ) ) ) {
        return false;
    }
    $script = isset( $_SERVER['SCRIPT_NAME'] ) ? basename( sanitize_text_field( wp_unslash( $_SERVER['SCRIPT_NAME'] ) ) ) : '';
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only route selection under explicit recovery mode; saving verifies capability and nonce.
    $action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
    return 'site-health.php' === $script || ( 'admin-post.php' === $script && 'wp_app_runtime_provider' === $action );
}

/** Honor a pin before legacy loaders; leave automatic selection to the bundled bootstrap. */
function wp_app_recovery_plugin_list( $plugins ) {
    if ( ! empty( $GLOBALS['wp_app_recovery_scanning'] ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
        return $plugins;
    }
    if ( wp_app_recovery_isolated_request() ) {
        // Only this Site Health request is isolated; saved activation lists are untouched.
        return [];
    }
    if ( defined( 'WP_APP_DIR' ) || ( ! is_multisite() && ! defined( 'LOGGED_IN_COOKIE' ) ) ) {
        return $plugins;
    }
    $settings = get_option( 'wp_app_masterbar_settings', [] );
    $selected = defined( 'WP_APP_RUNTIME_PROVIDER' ) ? WP_APP_RUNTIME_PROVIDER : ( $settings['provider'] ?? '' );
    if ( ! is_string( $selected ) || '' === $selected ) {
        return $plugins;
    }
    $providers = wp_app_recovery_providers();
    foreach ( $providers as $plugin => $provider ) {
        if ( 'available' !== $provider['status'] || ( 'first' !== $selected && $selected !== $plugin ) ) {
            continue;
        }
        $GLOBALS['wp_app_runtime'] = [
            'provider'  => $plugin,
            'version'   => $provider['version'],
            'path'      => $provider['path'],
            'reason'    => 'recovery companion: pinned provider',
            'requested' => $selected,
            'providers' => $providers,
        ];
        foreach ( $provider['files'] as $file ) {
            $GLOBALS['__composer_autoload_files'][ md5( 'akirk/wp-app:' . $file ) ] = true;
        }
        foreach ( $provider['files'] as $file ) {
            if ( 'src/bootstrap.php' !== $file ) {
                require_once $provider['path'] . '/' . $file;
            }
        }
        break;
    }
    return $plugins;
}
add_filter( 'option_active_plugins', 'wp_app_recovery_plugin_list', PHP_INT_MAX );
add_filter( 'site_option_active_sitewide_plugins', 'wp_app_recovery_plugin_list', PHP_INT_MAX );

/** Identify the actual loaded copy even when a legacy bootstrap supplied it. */
function wp_app_recovery_report() {
    $report = $GLOBALS['wp_app_runtime'] ?? [];
    if ( defined( 'WP_APP_DIR' ) ) {
        $report['path']    = WP_APP_DIR;
        $report['version'] = defined( 'WP_APP_VERSION' ) ? WP_APP_VERSION : '';
        foreach ( wp_app_recovery_providers() as $plugin => $provider ) {
            if ( realpath( $provider['path'] ) === realpath( WP_APP_DIR ) ) {
                $report['provider'] = $plugin;
                break;
            }
        }
    }
    $report['reason'] = $report['reason'] ?? 'legacy loader';
    return $report;
}

function wp_app_recovery_health_info( $info ) {
    $report = wp_app_recovery_report();
    $fields = [];
    foreach ( [ 'provider', 'version', 'path', 'reason', 'requested' ] as $key ) {
        $fields[ $key ] = [
			'label' => $key,
			'value' => $report[ $key ] ?? '',
		];
    }
    foreach ( wp_app_recovery_providers() as $plugin => $provider ) {
        $fields[ $plugin ] = [
			'label' => $plugin,
			'value' => $provider['version'] . ' — ' . $provider['status'],
		];
    }
    $info['wp-app-runtime'] = [
		'label'  => __( 'WP Apps runtime', 'wp-app' ),
		'fields' => $fields,
	];
    return $info;
}
add_filter( 'debug_information', 'wp_app_recovery_health_info' );
add_filter(
    'site_health_navigation_tabs',
    static function ( $tabs ) {
        $tabs['wp-app-runtime'] = __( 'WP Apps', 'wp-app' );
        return $tabs;
    }
);
add_filter(
    'site_status_tests',
    static function ( $tests ) {
        $tests['direct']['wp_app_runtime'] = [
            'label' => __( 'WP Apps shared runtime', 'wp-app' ),
            'test'  => static function () {
                return [
                    'label'       => __( 'Review the shared WP Apps runtime', 'wp-app' ),
                    'status'      => wp_app_recovery_isolated_request() ? 'recommended' : 'good',
                    'badge'       => [
						'label' => __( 'WP Apps', 'wp-app' ),
						'color' => 'blue',
					],
                    'description' => '<p>' . esc_html__( 'Choose the shared runtime in the WP Apps tab. Changes affect all apps and visitors.', 'wp-app' ) . '</p>',
                    'actions'     => '<a href="' . esc_url( admin_url( 'site-health.php?tab=wp-app-runtime' ) ) . '">' . esc_html__( 'Choose the shared runtime', 'wp-app' ) . '</a>',
                    'test'        => 'wp_app_runtime',
                ];
            },
        ];
        return $tests;
    }
);
add_action(
    'site_health_tab_content',
    static function ( $tab ) {
        if ( 'wp-app-runtime' !== $tab || ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $providers = wp_app_recovery_providers();
        $settings  = get_option( 'wp_app_masterbar_settings', [] );
        echo '<div class="health-check-body"><h2>' . esc_html__( 'WP Apps shared runtime', 'wp-app' ) . '</h2><p>' . esc_html__( 'Changing the provider affects every app and visitor on the next request.', 'wp-app' ) . '</p>';
        if ( wp_app_recovery_isolated_request() ) {
            echo '<p>' . esc_html__( 'Regular plugins are skipped on this Site Health request so a broken runtime cannot block these controls.', 'wp-app' ) . '</p>';
        } else {
            $report = wp_app_recovery_report();
            echo '<p>' . esc_html( ( $report['provider'] ?? '' ) . ' — ' . ( defined( 'WP_APP_VERSION' ) ? WP_APP_VERSION : '' ) . ' — ' . ( $report['reason'] ?? 'legacy loader' ) ) . '</p>';
        }
        echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Plugin', 'wp-app' ) . '</th><th>' . esc_html__( 'Version', 'wp-app' ) . '</th><th>' . esc_html__( 'Status', 'wp-app' ) . '</th></tr></thead><tbody>';
        foreach ( $providers as $plugin => $provider ) {
            echo '<tr><td>' . esc_html( $plugin ) . '</td><td>' . esc_html( $provider['version'] ) . '</td><td>' . esc_html( $provider['status'] ) . '</td></tr>';
        }
        echo '</tbody></table><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="wp_app_runtime_provider">';
        wp_nonce_field( 'wp_app_runtime_provider' );
        echo '<p><label for="wp-app-runtime-provider">' . esc_html__( 'Provider for this site', 'wp-app' ) . '</label> <select id="wp-app-runtime-provider" name="provider"><option value="">' . esc_html__( 'Automatic', 'wp-app' ) . '</option>';
        foreach ( $providers as $plugin => $provider ) {
            if ( 'available' === $provider['status'] ) {
                echo '<option value="' . esc_attr( $plugin ) . '" ' . selected( $settings['provider'] ?? '', $plugin, false ) . '>' . esc_html( $plugin . ' — ' . $provider['version'] ) . '</option>';
            }
        }
        echo '</select></p>';
        submit_button( __( 'Save provider for this site', 'wp-app' ) );
        echo '</form><p>' . esc_html__( 'WP_APP_RUNTIME_PROVIDER in wp-config.php takes precedence. Remove temporary recovery constants after restoring the site.', 'wp-app' ) . '</p></div>';
    }
);
add_action(
    'admin_post_wp_app_runtime_provider',
    static function () {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You cannot change the runtime provider.', 'wp-app' ), '', [ 'response' => 403 ] );
        }
        check_admin_referer( 'wp_app_runtime_provider' );
        $provider  = isset( $_POST['provider'] ) && is_string( $_POST['provider'] ) ? sanitize_text_field( wp_unslash( $_POST['provider'] ) ) : '';
        $available = wp_app_recovery_providers();
        if ( '' !== $provider && ( ! isset( $available[ $provider ] ) || 'available' !== $available[ $provider ]['status'] ) ) {
            wp_die( esc_html__( 'That provider is unavailable for this request.', 'wp-app' ), '', [ 'response' => 400 ] );
        }
        $settings             = get_option( 'wp_app_masterbar_settings', [] );
        $settings             = is_array( $settings ) ? $settings : [];
        $settings['provider'] = $provider;
        // A provider-only write must not run the bundled full-form sanitizer.
        $sanitizer = [ 'WpApp\\Settings', 'sanitize_settings' ];
        $removed   = remove_filter( 'sanitize_option_wp_app_masterbar_settings', $sanitizer );
        try {
            update_option( 'wp_app_masterbar_settings', $settings );
        } finally {
            if ( $removed ) {
                add_filter( 'sanitize_option_wp_app_masterbar_settings', $sanitizer );
            }
        }
        wp_safe_redirect( admin_url( 'site-health.php?tab=wp-app-runtime' ) );
        exit;
    }
);
