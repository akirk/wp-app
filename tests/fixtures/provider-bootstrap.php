<?php

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed -- Isolated fixture defines WordPress stubs and a dependent plugin class.

// Run in a fresh process so the main test bootstrap cannot pre-load wp-app.
$scenario = $argv[1] ?? 'override';
$root     = sys_get_temp_dir() . '/wp-app-provider-' . uniqid();
$source   = dirname( __DIR__, 2 );
$manifest = json_decode( file_get_contents( $source . '/composer.json' ), true );
$versions = [
	'early'    => '2.0.0',
	'selected' => '2.9.0',
];
$expected = 'selected';
$provider = '';
$network  = [];
$active   = [ 'early/early.php', 'selected/selected.php' ];
$vendor   = 'custom-vendor' === $scenario ? 'lib/dependencies' : 'vendor';

switch ( $scenario ) {
    case 'configuration':
        define( 'WP_APP_RUNTIME_PROVIDER', 'first' );
        $provider = 'selected/selected.php';
        $expected = 'early';
        break;
    case 'override':
        $provider = 'early/early.php';
        $expected = 'early';
        break;
    case 'inactive':
        $active   = [ 'early/early.php' ];
        $provider = 'selected/selected.php';
        $expected = 'early';
        break;
    case 'major':
        $versions['selected'] = '3.0.0';
        $expected             = 'early';
        break;
    case 'prerelease':
        $versions['selected'] = '2.10.0-beta.1';
        $expected             = 'early';
        break;
    case 'equal':
        $versions['selected'] = '2.0.0';
        $expected             = 'early';
        break;
    case 'network':
        $active  = [ 'early/early.php' ];
        $network = [ 'selected/selected.php' => 123 ];
        break;
    case 'missing':
        $provider = 'missing/missing.php';
        $active[] = $provider;
        break;
    case 'development':
        $expected = 'early';
        break;
    case 'incomplete':
        $expected = 'early';
        break;
    case 'selected-later':
        $provider = 'selected/selected.php';
        break;
}

$packages = [];
foreach ( $versions as $provider_slug => $version ) {
    $vendor_dir                 = 'selected' === $provider_slug ? $vendor : 'vendor';
    $package                    = $root . '/' . $provider_slug . '/' . $vendor_dir . '/akirk/wp-app';
    $packages[ $provider_slug ] = $package;
    mkdir( $package . '/src/rest', 0777, true );
    file_put_contents( $root . '/' . $provider_slug . '/' . $provider_slug . '.php', '<?php' );
    file_put_contents( $root . '/' . $provider_slug . '/composer.json', json_encode( [ 'config' => [ 'vendor-dir' => $vendor_dir ] ] ) );
    foreach ( array_merge( $manifest['autoload']['files'], [ 'src/class-runtime.php' ] ) as $file ) {
        $contents = file_get_contents( $source . '/' . $file );
        if ( 'src/functions.php' === $file ) {
            $contents = preg_replace( "/define\( 'WP_APP_VERSION', '[^']+' \)/", "define( 'WP_APP_VERSION', '" . $version . "' )", $contents );
        }
        file_put_contents( $package . '/' . $file, $contents );
    }
    $package_manifest = $manifest;
    // A selected newer copy supplies its own file list, including new files.
    $package_manifest['autoload']['files'][] = 'src/provider-extra.php';
    file_put_contents( $package . '/src/provider-extra.php', '<?php $GLOBALS["provider_extra"] = "' . $provider_slug . '";' );
    file_put_contents( $package . '/composer.json', json_encode( $package_manifest ) );
}
if ( 'development' === $scenario ) {
    mkdir( $root . '/selected/vendor/composer', 0777, true );
    file_put_contents(
        $root . '/selected/vendor/composer/installed.json',
        json_encode(
            [
				'packages' => [
					[
						'name'    => 'akirk/wp-app',
						'version' => 'dev-main',
					],
				],
			]
        )
    );
}
if ( 'incomplete' === $scenario ) {
    unlink( $packages['selected'] . '/src/BaseStorage.php' );
}

define( 'WP_PLUGIN_DIR', $root );
function get_option( $name, $default = false ) {
    global $provider, $active;
    if ( 'wp_app_masterbar_settings' === $name ) {
        return [ 'provider' => $provider ];
    }
    if ( 'active_plugins' === $name ) {
        return $active;
    }
    return $default;
}
function get_site_option( $name, $default = false ) {
    global $network;
    return 'active_sitewide_plugins' === $name ? $network : $default;
}

try {
    // Reproduce Composer's shared files registry across two plugin loaders.
    foreach ( $packages as $package ) {
        $files = json_decode( file_get_contents( $package . '/composer.json' ), true )['autoload']['files'];
        foreach ( $files as $file ) {
            $file_id = md5( 'akirk/wp-app:' . $file );
            if ( empty( $GLOBALS['__composer_autoload_files'][ $file_id ] ) ) {
                $GLOBALS['__composer_autoload_files'][ $file_id ] = true;
                require $package . '/' . $file;
            }
        }
        // A plugin can declare this immediately after its autoloader returns.
        if ( ! class_exists( 'ProviderStorage', false ) ) {
            class ProviderStorage extends \WpApp\BaseStorage {
                protected function get_schema() {
                    return [];
                }
            }
        }
        if ( realpath( $packages[ $expected ] ) !== realpath( WP_APP_DIR ) || $versions[ $expected ] !== WP_APP_VERSION || $expected !== $GLOBALS['provider_extra'] ) {
            throw new RuntimeException( 'Wrong provider loaded: ' . WP_APP_DIR . ' (' . WP_APP_VERSION . ')' );
        }
        // Inactive and incomplete plugins would not execute their autoloaders.
        if ( in_array( $scenario, [ 'inactive', 'incomplete' ], true ) ) {
            break;
        }
    }
    echo "correct provider loaded\n";
} finally {
    $iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
    foreach ( $iterator as $entry ) {
        if ( $entry->isDir() ) {
            rmdir( $entry->getPathname() );
        } else {
            unlink( $entry->getPathname() );
        }
    }
    rmdir( $root );
}
