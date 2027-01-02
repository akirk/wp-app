<?php

/**
 * Select one bundled runtime before a plugin can use framework declarations.
 *
 * An explicit active provider wins. Otherwise use the newest stable release
 * within the first copy's major version. Copies predating this protocol can
 * still win if their Composer loader runs first.
 */
( static function () {
    if ( ! function_exists( 'get_option' ) || ! defined( 'WP_PLUGIN_DIR' ) || defined( 'WP_APP_DIR' ) ) {
        return;
    }

    $plugin_root = rtrim( str_replace( '\\', '/', WP_PLUGIN_DIR ), '/' ) . '/';
    $current     = str_replace( '\\', '/', dirname( __DIR__ ) );
    if ( 0 !== strpos( $current, $plugin_root ) ) {
        return;
    }

    // Read metadata without executing another plugin or its Composer loader.
    $read_json    = static function ( $path ) {
        if ( ! is_readable( $path ) ) {
            return [];
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local Composer metadata.
        $data = json_decode( file_get_contents( $path ), true );
        return is_array( $data ) ? $data : [];
    };
    $read_version = static function ( $directory ) {
        $path = $directory . '/src/functions.php';
        if ( ! is_readable( $path ) ) {
            return '';
        }
        // Use the runtime's version, including path repositories with stale Composer metadata.
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading the local runtime version without loading its declarations.
        $source = file_get_contents( $path );
        return preg_match( '/define\(\s*[\'"]WP_APP_VERSION[\'"]\s*,\s*[\'"]([^\'"]+)[\'"]\s*\)/', $source, $matches ) ? $matches[1] : '';
    };
    $read_files   = static function ( $directory ) use ( $read_json ) {
        $metadata = $read_json( $directory . '/composer.json' );
        $files    = $metadata['autoload']['files'] ?? [];
        if ( ! is_array( $files ) || ! in_array( 'src/bootstrap.php', $files, true ) || ! in_array( 'src/class-registry.php', $files, true ) ) {
            return [];
        }
        foreach ( $files as $file ) {
            if ( ! is_string( $file ) || ! preg_match( '#^src/(?:[a-z0-9_-]+/)*[a-z0-9_-]+\.php$#i', $file ) || ! is_readable( $directory . '/' . $file ) ) {
                return [];
            }
        }
        return $files;
    };

    $settings = get_option( 'wp_app_masterbar_settings', [] );
    $selected = is_array( $settings ) && isset( $settings['provider'] ) && is_string( $settings['provider'] ) ? $settings['provider'] : '';
    if ( defined( 'WP_APP_RUNTIME_PROVIDER' ) && is_string( WP_APP_RUNTIME_PROVIDER ) ) {
        $selected = WP_APP_RUNTIME_PROVIDER;
    }
    $network = function_exists( 'get_site_option' ) && ( ! function_exists( 'is_multisite' ) || is_multisite() ) ? (array) get_site_option( 'active_sitewide_plugins', [] ) : [];
    // Network plugins load before site plugins; preserve that order for equal versions.
    $active    = array_unique( array_merge( array_keys( $network ), (array) get_option( 'active_plugins', [] ) ) );
    $winner    = $current;
    $version   = $read_version( $current );
    $major     = preg_match( '/^(\d+)\.\d+\.\d+$/', $version, $matches ) ? $matches[1] : '';
    $files     = [];
    $providers = [];
    $explicit  = false;
    $reason    = 'first loaded';
    $chosen    = '';
    $paused    = function_exists( 'wp_is_recovery_mode' ) && wp_is_recovery_mode() && function_exists( 'wp_paused_plugins' ) ? wp_paused_plugins()->get_all() : [];

    foreach ( $active as $plugin ) {
        if ( ! is_string( $plugin ) || false !== strpos( $plugin, '..' ) || ! preg_match( '#^(?:[a-z0-9._-]+/)+[a-z0-9._-]+\.php$#i', $plugin ) ) {
            continue;
        }
        $directory = $plugin_root . dirname( $plugin );
        $metadata  = $read_json( $directory . '/composer.json' );
        $vendor    = $metadata['config']['vendor-dir'] ?? 'vendor';
        if ( ! is_string( $vendor ) || ! preg_match( '#^[a-z0-9._-]+(?:/[a-z0-9._-]+)*$#i', $vendor ) || false !== strpos( $vendor, '..' ) ) {
            continue;
        }
        $candidate         = $directory . '/' . $vendor . '/akirk/wp-app';
        $candidate_files   = $read_files( $candidate );
        $candidate_version = $read_version( $candidate );
        if ( ! is_dir( $candidate ) || ! is_file( $plugin_root . $plugin ) ) {
            continue;
        }
        $status               = isset( $paused[ explode( '/', $plugin )[0] ] ) ? 'paused' : ( $candidate_files ? 'available' : 'incomplete' );
        $providers[ $plugin ] = [
			'path'    => $candidate,
			'version' => $candidate_version,
			'status'  => $status,
		];
        if ( realpath( $candidate ) === realpath( $current ) && '' === $chosen ) {
            $chosen = $plugin;
        }
        if ( 'available' !== $status ) {
            continue;
        }
        if ( $plugin === $selected ) {
            $winner   = $candidate;
            $version  = $candidate_version;
            $files    = $candidate_files;
            $explicit = true;
            $chosen   = $plugin;
            $reason   = defined( 'WP_APP_RUNTIME_PROVIDER' ) ? 'configuration override' : 'saved provider';
        }
        if ( $explicit || 'first' === $selected ) {
            continue;
        }
        // Development checkouts can retain a stable WP_APP_VERSION constant.
        // Composer's installed metadata distinguishes those from releases.
        $installed = $read_json( $directory . '/' . $vendor . '/composer/installed.json' );
        $packages  = isset( $installed['packages'] ) && is_array( $installed['packages'] ) ? $installed['packages'] : $installed;
        $stable    = true;
        foreach ( $packages as $package ) {
            if ( is_array( $package ) && 'akirk/wp-app' === ( $package['name'] ?? '' ) && isset( $package['version'] ) ) {
                $stable = is_string( $package['version'] ) && 1 === preg_match( '/^v?\d+\.\d+\.\d+$/', $package['version'] );
                break;
            }
        }
        if ( $stable && '' !== $major && preg_match( '/^' . $major . '\.\d+\.\d+$/', $candidate_version ) && version_compare( $candidate_version, $version, '>' ) ) {
            $winner  = $candidate;
            $version = $candidate_version;
            $files   = $candidate_files;
            $chosen  = $plugin;
            $reason  = 'newest stable release';
        }
    }

    $GLOBALS['wp_app_runtime'] = [
        'provider'  => $chosen,
        'version'   => $version,
        'path'      => $winner,
        'reason'    => 'first' === $selected ? 'configuration: first loaded' : $reason,
        'requested' => $selected,
        'providers' => $providers,
    ];

    if ( realpath( $winner ) === realpath( $current ) || ! $files ) {
        return;
    }
    // Composer shares these identifiers between plugins. Mark all files before
    // requiring any: the selected registry also loads its runtime eagerly.
    foreach ( array_unique( array_merge( $read_files( $current ), $files ) ) as $file ) {
        $GLOBALS['__composer_autoload_files'][ md5( 'akirk/wp-app:' . $file ) ] = true;
    }
    foreach ( $files as $file ) {
        if ( 'src/bootstrap.php' !== $file ) {
            require_once $winner . '/' . $file;
        }
    }
} )();
