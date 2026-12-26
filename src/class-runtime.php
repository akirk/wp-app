<?php

/** Early runtime selection and recovery; deliberately independent of framework classes. */

namespace WpApp;

if ( ! class_exists( __NAMESPACE__ . '\Runtime', false ) ) {
    class Runtime {
        const COOKIE                = 'wp_app_runtime_trial';
        private static $registered  = false;
        private static $independent = false;
        private static $report      = [];
        private static $scanning    = false;

        /** Register diagnostics without loading a bundled runtime. */
        public static function register( $independent = false ) {
            self::$independent = self::$independent || $independent;
            if ( ! function_exists( 'add_action' ) || self::$registered ) {
                return;
            }
            self::$registered = true;
            add_filter( 'debug_information', [ __CLASS__, 'debug_information' ] );
            add_filter( 'site_status_tests', [ __CLASS__, 'health_tests' ] );
            add_action( 'admin_menu', [ __CLASS__, 'admin_menu' ] );
            add_action( 'admin_init', [ __CLASS__, 'arm_recovery' ] );
            add_action( 'init', [ __CLASS__, 'trial_cache' ], PHP_INT_MAX );
            add_action( 'admin_post_wp_app_runtime_trial', [ __CLASS__, 'save_trial' ] );
            add_action( 'admin_notices', [ __CLASS__, 'trial_notice' ] );
            add_action( 'wp_logout', [ __CLASS__, 'clear_trial' ] );
            add_filter( 'wp_php_error_message', [ __CLASS__, 'fatal_message' ], 10, 2 );
            if ( $independent ) {
                add_filter( 'option_active_plugins', [ __CLASS__, 'recovery_plugins' ], PHP_INT_MAX );
                add_filter( 'site_option_active_sitewide_plugins', [ __CLASS__, 'recovery_network_plugins' ], PHP_INT_MAX );
                // Select when WordPress reads its plugin lists, after troubleshooting
                // filters and (on single sites) Recovery Mode initialization.
                add_filter( 'option_active_plugins', [ __CLASS__, 'prepare_plugins' ], PHP_INT_MAX - 1 );
                add_filter( 'site_option_active_sitewide_plugins', [ __CLASS__, 'prepare_network_plugins' ], PHP_INT_MAX - 1 );
            }
        }

        private static function read_json( $path ) {
            if ( ! is_readable( $path ) ) {
                return [];
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local Composer metadata.
            $data = json_decode( file_get_contents( $path ), true );
            return is_array( $data ) ? $data : [];
        }

        public static function version( $directory ) {
            if ( ! is_readable( $directory . '/src/functions.php' ) ) {
                return '';
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the version without executing another runtime.
            $source = file_get_contents( $directory . '/src/functions.php' );
            return preg_match( '/define\(\s*[\'"]WP_APP_VERSION[\'"]\s*,\s*[\'"]([^\'"]+)[\'"]\s*\)/', $source, $matches ) ? $matches[1] : '';
        }

        private static function files( $directory ) {
            $metadata = self::read_json( $directory . '/composer.json' );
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
        }

        /** Discover through filtered options, never resurrecting a troubleshooting-disabled plugin. */
        public static function providers() {
            if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
                return [];
            }
            self::$scanning = true;
            try {
                $network = function_exists( 'get_site_option' ) && ( ! function_exists( 'is_multisite' ) || is_multisite() ) ? (array) get_site_option( 'active_sitewide_plugins', [] ) : [];
                $site    = (array) get_option( 'active_plugins', [] );
            } finally {
                self::$scanning = false;
            }
            ksort( $network );
            $active    = array_unique( array_merge( array_keys( $network ), $site ) );
            $paused    = function_exists( 'wp_is_recovery_mode' ) && wp_is_recovery_mode() && function_exists( 'wp_paused_plugins' ) ? wp_paused_plugins()->get_all() : [];
            $providers = [];
            foreach ( $active as $plugin ) {
                if ( ! is_string( $plugin ) || false !== strpos( $plugin, '..' ) || ! preg_match( '#^(?:[a-z0-9._-]+/)+[a-z0-9._-]+\.php$#i', $plugin ) ) {
                    continue;
                }
                if ( ! is_file( WP_PLUGIN_DIR . '/' . $plugin ) ) {
                    continue;
                }
                $directory = rtrim( WP_PLUGIN_DIR, '/\\' ) . '/' . dirname( $plugin );
                $metadata  = self::read_json( $directory . '/composer.json' );
                $vendor    = $metadata['config']['vendor-dir'] ?? 'vendor';
                if ( ! is_string( $vendor ) || ! preg_match( '#^[a-z0-9._-]+(?:/[a-z0-9._-]+)*$#i', $vendor ) || false !== strpos( $vendor, '..' ) ) {
                    continue;
                }
                $candidate = $directory . '/' . $vendor . '/akirk/wp-app';
                if ( ! is_dir( $candidate ) ) {
                    continue;
                }
                $installed = self::read_json( $directory . '/' . $vendor . '/composer/installed.json' );
                $packages  = isset( $installed['packages'] ) && is_array( $installed['packages'] ) ? $installed['packages'] : $installed;
                $stable    = true;
                foreach ( $packages as $package ) {
                    if ( is_array( $package ) && 'akirk/wp-app' === ( $package['name'] ?? '' ) && isset( $package['version'] ) ) {
                        $stable = is_string( $package['version'] ) && 1 === preg_match( '/^v?\d+\.\d+\.\d+$/', $package['version'] );
                        break;
                    }
                }
                $files                = self::files( $candidate );
                $slug                 = explode( '/', $plugin )[0];
                $status               = isset( $paused[ $slug ] ) ? 'paused' : ( $files ? 'available' : 'incomplete' );
                $providers[ $plugin ] = [
                    'path'    => $candidate,
                    'version' => self::version( $candidate ),
                    'stable'  => $stable,
                    'status'  => $status,
                    'files'   => $files,
                ];
            }
            return $providers;
        }

        private static function login_cookie_name() {
            if ( defined( 'LOGGED_IN_COOKIE' ) ) {
                return LOGGED_IN_COOKIE;
            }
            // Network plugins load before wp_cookie_constants(). Derive the same
            // default name without defining or changing WordPress's constants.
            $siteurl = get_site_option( 'siteurl' );
            $hash    = defined( 'COOKIEHASH' ) ? COOKIEHASH : ( $siteurl ? md5( $siteurl ) : '' );
            return 'wordpress_logged_in_' . $hash;
        }

        /** Validate an administrator-issued, short-lived grant before pluggable functions load. */
        public static function trial() {
            // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only cookie, bound to an existing WordPress login session; writes use a nonce below.
            $key = isset( $_COOKIE[ self::COOKIE ] ) && is_string( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';
            if ( ! preg_match( '/^[a-f0-9]{64}$/', $key ) ) {
                return [];
            }
            $cookie_name = self::login_cookie_name();
            if ( ! preg_match( '/^[a-f0-9]{64}$/', $key ) || empty( $_COOKIE[ $cookie_name ] ) || ! is_string( $_COOKIE[ $cookie_name ] ) ) {
                return [];
            }
            $grant = get_transient( 'wp_app_trial_' . hash( 'sha256', $key ) );
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compare the exact cookie to the authenticated grant, without rendering it.
            $cookie = wp_unslash( $_COOKIE[ $cookie_name ] );
            // phpcs:enable WordPress.Security.NonceVerification.Recommended
            $parts = explode( '|', $cookie );
            if ( ! is_array( $grant ) || count( $parts ) !== 4 || (int) $parts[1] < time() || ( $grant['expires'] ?? 0 ) < time() || ! hash_equals( $grant['cookie_hash'] ?? '', hash( 'sha256', $cookie ) ) ) {
                return [];
            }
            if ( ! class_exists( '\WP_Session_Tokens' ) || ! \WP_Session_Tokens::get_instance( $grant['user'] )->verify( $parts[2] ) ) {
                return [];
            }
            // Check stored roles directly: pluggable authentication and plugin capability
            // filters are not available yet during MU/Composer bootstrap.
            $user          = new \WP_User( $grant['user'] );
            $administrator = ! empty( $user->allcaps['manage_options'] );
            if ( is_multisite() && in_array( $user->user_login, get_super_admins(), true ) ) {
                $administrator = true;
            }
            return $administrator ? $grant : [];
        }

        /** Keep a session's alternative runtime out of shared page caches. */
        public static function trial_cache() {
            $trial = self::trial();
            if ( ! $trial || 'automatic' === $trial['provider'] ) {
                return;
            }
            if ( ! defined( 'DONOTCACHEPAGE' ) ) {
                define( 'DONOTCACHEPAGE', true );
            }
            if ( function_exists( 'nocache_headers' ) ) {
                nocache_headers();
            }
        }

        /** Configuration has precedence over session trials and saved settings. */
        public static function preference() {
            if ( defined( 'WP_APP_RUNTIME_PROVIDER' ) && is_string( WP_APP_RUNTIME_PROVIDER ) ) {
                return [ WP_APP_RUNTIME_PROVIDER, 'configuration' ];
            }
            $trial = self::trial();
            if ( isset( $trial['provider'] ) && 'automatic' !== $trial['provider'] ) {
                return [ $trial['provider'], 'session trial' ];
            }
            $settings = get_option( 'wp_app_masterbar_settings', [] );
            return [ is_array( $settings ) && is_string( $settings['provider'] ?? null ) ? $settings['provider'] : '', 'saved provider' ];
        }

        /** Choose before framework classes are declared; never attempt an in-request rollback. */
        public static function load( $current, $eager = false ) {
            if ( defined( 'WP_APP_DIR' ) || ! defined( 'WP_PLUGIN_DIR' ) || 0 !== strpos( str_replace( '\\', '/', $current ), rtrim( str_replace( '\\', '/', WP_PLUGIN_DIR ), '/' ) . '/' ) ) {
                return;
            }
            self::trial_cache();
            $providers                 = self::providers();
            list( $selected, $reason ) = self::preference();
            $winner                    = $current;
            $version                   = self::version( $current );
            $major                     = preg_match( '/^(\d+)\.\d+\.\d+$/', $version, $matches ) ? $matches[1] : '';
            $chosen                    = '';
            $why                       = 'first loaded';
            foreach ( $providers as $plugin => $provider ) {
                if ( realpath( $provider['path'] ) === realpath( $current ) ) {
                    $chosen = $plugin;
                }
            }
            if ( 'first' !== $selected ) {
                if ( isset( $providers[ $selected ] ) && 'available' === $providers[ $selected ]['status'] ) {
                    $chosen = $selected;
                    $winner = $providers[ $selected ]['path'];
                    $why    = $reason;
                } else {
                    foreach ( $providers as $plugin => $provider ) {
                        if ( 'available' === $provider['status'] && $provider['stable'] && '' !== $major && preg_match( '/^' . $major . '\.\d+\.\d+$/', $provider['version'] ) && version_compare( $provider['version'], $version, '>' ) ) {
                            $chosen  = $plugin;
                            $winner  = $provider['path'];
                            $version = $provider['version'];
                            $why     = 'newest stable release';
                        }
                    }
                }
            } else {
                $why = $reason . ': first loaded';
            }
            foreach ( $providers as &$provider ) {
                if ( 'available' === $provider['status'] && ( ! $provider['stable'] || ! preg_match( '/^\d+\.\d+\.\d+$/', $provider['version'] ) ) ) {
                    $provider['status'] = 'excluded from automatic selection: development or prerelease';
                } elseif ( 'available' === $provider['status'] && '' !== $major && 0 !== strpos( $provider['version'], $major . '.' ) ) {
                    $provider['status'] = 'excluded from automatic selection: different major';
                }
            }
            unset( $provider );
            self::$report = [
				'provider'  => $chosen,
				'path'      => $winner,
				'version'   => self::version( $winner ),
				'reason'    => $why,
				'requested' => $selected,
				'providers' => $providers,
			];
            register_shutdown_function( [ __CLASS__, 'capture_error' ] );
            if ( ! $eager && realpath( $winner ) === realpath( $current ) ) {
                return;
            }
            $files = self::files( $winner );
            if ( ! $files ) {
                return;
            }
            foreach ( array_unique( array_merge( self::files( $current ), $files ) ) as $file ) {
                $GLOBALS['__composer_autoload_files'][ md5( 'akirk/wp-app:' . $file ) ] = true;
            }
            foreach ( $files as $file ) {
                if ( 'src/bootstrap.php' !== $file ) {
                    require_once $winner . '/' . $file;
                }
            }
        }

        public static function report() {
            $report = self::$report;
            if ( ! $report ) {
                $report = [
					'reason'    => 'legacy or external loader',
					'providers' => self::providers(),
				];
            }
            if ( defined( 'WP_APP_DIR' ) ) {
                $report['path']    = WP_APP_DIR;
                $report['version'] = defined( 'WP_APP_VERSION' ) ? WP_APP_VERSION : self::version( WP_APP_DIR );
            }
            return $report;
        }

        /** Retain the actual error location alongside the selected provider, without changing global policy. */
        public static function fatal_message( $message, $error ) {
            self::capture_error( $error );
            return $message;
        }

        public static function capture_error( $error = null ) {
            $error = $error ?? error_get_last();
            $trial = self::trial();
            if ( ! $trial || ! $error || ! in_array( $error['type'], [ E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR ], true ) ) {
                return;
            }
            $error['runtime'] = self::report();
            set_transient( 'wp_app_runtime_error_' . $trial['user'], $error, HOUR_IN_SECONDS );
        }

        public static function debug_information( $info ) {
            $report = self::report();
            $fields = [];
            foreach ( [ 'provider', 'version', 'path', 'reason', 'requested' ] as $key ) {
                $fields[ $key ] = [
					'label' => $key,
					'value' => $report[ $key ] ?? '',
				];
            }
            foreach ( ( $report['providers'] ?? self::providers() ) as $plugin => $provider ) {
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

        public static function health_tests( $tests ) {
            $tests['direct']['wp_app_runtime'] = [
				'label' => __( 'WP Apps runtime selection', 'wp-app' ),
				'test'  => [ __CLASS__, 'health_test' ],
			];
            return $tests;
        }

        public static function health_test() {
            $trial       = self::trial();
            $report      = self::report();
            $requested   = $report['requested'] ?? '';
            $unavailable = '' !== $requested && 'first' !== $requested && $requested !== ( $report['provider'] ?? '' );
            return [
                'label'       => __( 'Review the shared WP Apps runtime and recovery options', 'wp-app' ),
                'status'      => $unavailable || ( $trial && 'automatic' !== $trial['provider'] ) ? 'recommended' : 'good',
                'badge'       => [
					'label' => __( 'WP Apps', 'wp-app' ),
					'color' => 'blue',
				],
                'description' => '<p>' . esc_html__( 'All apps share one runtime. Site Health Info lists the provider, selection reason, and alternatives. A trial affects only your current login session.', 'wp-app' ) . '</p>',
                'actions'     => '<a href="' . esc_url( admin_url( 'tools.php?page=wp-app-runtime' ) ) . '">' . esc_html__( 'WP Apps runtime recovery', 'wp-app' ) . '</a>',
                'test'        => 'wp_app_runtime',
            ];
        }

        public static function admin_menu() {
            add_management_page( __( 'WP Apps runtime recovery', 'wp-app' ), __( 'WP Apps runtime recovery', 'wp-app' ), 'manage_options', 'wp-app-runtime', [ __CLASS__, 'render_page' ] );
        }

        /** Issue a one-hour, login-bound grant after WordPress has authenticated an administrator. */
        public static function arm_recovery() {
            if ( ! current_user_can( 'manage_options' ) || self::trial() || headers_sent() || ! defined( 'LOGGED_IN_COOKIE' ) || empty( $_COOKIE[ LOGGED_IN_COOKIE ] ) || ! is_string( $_COOKIE[ LOGGED_IN_COOKIE ] ) ) {
                return;
            }
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Hash the exact authenticated cookie; never render or interpret it here.
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compare the exact cookie to the authenticated grant, without rendering it.
            $cookie = wp_unslash( $_COOKIE[ LOGGED_IN_COOKIE ] );
            $key    = bin2hex( random_bytes( 32 ) );
            $grant  = [
				'user'        => get_current_user_id(),
				'cookie_hash' => hash( 'sha256', $cookie ),
				'provider'    => 'automatic',
				'expires'     => time() + HOUR_IN_SECONDS,
			];
            set_transient( 'wp_app_trial_' . hash( 'sha256', $key ), $grant, HOUR_IN_SECONDS );
            setcookie(
                self::COOKIE,
                $key,
                [
					'expires'  => 0,
					'path'     => COOKIEPATH ? COOKIEPATH : '/',
					'domain'   => (string) COOKIE_DOMAIN,
					'secure'   => is_ssl(),
					'httponly' => true,
					'samesite' => 'Strict',
				]
            );
            $_COOKIE[ self::COOKIE ] = $key;
        }

        public static function clear_trial() {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Logout already authenticated by WordPress; deleting a grant cannot select a provider.
            $key = isset( $_COOKIE[ self::COOKIE ] ) && is_string( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';
            if ( preg_match( '/^[a-f0-9]{64}$/', $key ) ) {
                delete_transient( 'wp_app_trial_' . hash( 'sha256', $key ) );
            }
        }

        public static function save_trial() {
            if ( ! current_user_can( 'manage_options' ) ) {
                wp_die( esc_html__( 'You cannot change runtime trials.', 'wp-app' ), '', [ 'response' => 403 ] );
            }
            check_admin_referer( 'wp_app_runtime_trial' );
            $provider  = isset( $_POST['provider'] ) && is_string( $_POST['provider'] ) ? sanitize_text_field( wp_unslash( $_POST['provider'] ) ) : '';
            $providers = self::providers();
            if ( ! in_array( $provider, [ 'automatic', 'first' ], true ) && ( ! isset( $providers[ $provider ] ) || 'available' !== $providers[ $provider ]['status'] ) ) {
                wp_die( esc_html__( 'That provider is unavailable for this request.', 'wp-app' ), '', [ 'response' => 400 ] );
            }
            self::arm_recovery();
            $grant = self::trial();
            if ( ! $grant ) {
                wp_die( esc_html__( 'A valid administrator login cookie is required.', 'wp-app' ), '', [ 'response' => 403 ] );
            }
            $grant['provider'] = $provider;
            $key               = isset( $_COOKIE[ self::COOKIE ] ) && is_string( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';
            set_transient( 'wp_app_trial_' . hash( 'sha256', $key ), $grant, max( 1, $grant['expires'] - time() ) );
            wp_safe_redirect( admin_url( 'tools.php?page=wp-app-runtime' ) );
            exit;
        }

        public static function trial_notice() {
            $grant = self::trial();
            if ( $grant && 'automatic' !== $grant['provider'] && current_user_can( 'manage_options' ) ) {
                echo '<div class="notice notice-warning"><p>' . esc_html__( 'A WP Apps runtime trial is active only for your current login session.', 'wp-app' ) . ' <a href="' . esc_url( admin_url( 'tools.php?page=wp-app-runtime' ) ) . '">' . esc_html__( 'Manage or end trial', 'wp-app' ) . '</a></p></div>';
            }
        }

        public static function render_page() {
            if ( ! current_user_can( 'manage_options' ) ) {
                wp_die( esc_html__( 'You cannot access runtime recovery.', 'wp-app' ), '', [ 'response' => 403 ] );
            }
            $report    = self::report();
            $grant     = self::trial();
            $providers = self::providers();
            echo '<div class="wrap"><h1>' . esc_html__( 'WP Apps runtime recovery', 'wp-app' ) . '</h1><p>' . esc_html__( 'Try a provider for this login session only. Visitors and saved site settings are unaffected. Trials expire after one hour or when the login session ends.', 'wp-app' ) . '</p>';
            if ( self::$independent && self::recovery_request() ) {
                echo '<p>' . esc_html__( 'Bundled apps are skipped on this recovery screen. Use the dashboard link below to test your chosen provider.', 'wp-app' ) . '</p>';
            } else {
                echo '<p>' . esc_html( ( $report['provider'] ?? '' ) . ' — ' . ( $report['version'] ?? '' ) . ' — ' . ( $report['reason'] ?? '' ) ) . '</p>';
            }
            echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Plugin', 'wp-app' ) . '</th><th>' . esc_html__( 'Version', 'wp-app' ) . '</th><th>' . esc_html__( 'Status', 'wp-app' ) . '</th></tr></thead><tbody>';
            foreach ( $providers as $plugin => $provider ) {
                echo '<tr><td>' . esc_html( $plugin ) . '</td><td>' . esc_html( $provider['version'] ) . '</td><td>' . esc_html( $provider['status'] ) . '</td></tr>';
            }
            echo '</tbody></table><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="wp_app_runtime_trial">';
            wp_nonce_field( 'wp_app_runtime_trial' );
            echo '<p><label for="wp-app-trial">' . esc_html__( 'Provider for this session', 'wp-app' ) . '</label> <select id="wp-app-trial" name="provider">';
            foreach ( [
				'automatic' => __( 'Use saved site policy (end trial)', 'wp-app' ),
				'first'     => __( 'First-loaded copy', 'wp-app' ),
			] as $value => $label ) {
                echo '<option value="' . esc_attr( $value ) . '" ' . selected( $grant['provider'] ?? 'automatic', $value, false ) . '>' . esc_html( $label ) . '</option>';
            }
            foreach ( $providers as $plugin => $provider ) {
                if ( 'available' === $provider['status'] ) {
                    echo '<option value="' . esc_attr( $plugin ) . '" ' . selected( $grant['provider'] ?? '', $plugin, false ) . '>' . esc_html( $plugin . ' — ' . $provider['version'] ) . '</option>';
                }
            }
            echo '</select></p>';
            submit_button( __( 'Apply to my session', 'wp-app' ) );
            echo '</form><p><a href="' . esc_url( admin_url() ) . '">' . esc_html__( 'Test the dashboard with this provider', 'wp-app' ) . '</a></p>';
            $error = get_transient( 'wp_app_runtime_error_' . get_current_user_id() );
            if ( is_array( $error ) ) {
                echo '<h2>' . esc_html__( 'Last fatal error in your trial session', 'wp-app' ) . '</h2><p>' . esc_html( $error['message'] ) . '</p><p>' . esc_html( $error['file'] . ':' . $error['line'] ) . '</p><p>' . esc_html( ( $error['runtime']['provider'] ?? '' ) . ' — ' . ( $error['runtime']['version'] ?? '' ) ) . '</p>';
            }
            echo '<p>' . esc_html__( 'For an independent recovery screen, install the optional MU companion from the wp-app GitHub repository. To force the first copy from wp-config.php, set WP_APP_RUNTIME_PROVIDER to first.', 'wp-app' ) . '</p></div>';
        }

        private static function recovery_request() {
            if ( ! is_admin() ) {
                return false;
            }
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Select an isolated view only; a login-bound administrator grant or explicit configuration is also required.
            $page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The POST action verifies capabilities and a nonce after WordPress loads.
            $action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
            return ( 'wp-app-runtime' === $page || 'wp_app_runtime_trial' === $action ) && ( self::trial() || ( defined( 'WP_APP_RUNTIME_RECOVERY' ) && WP_APP_RUNTIME_RECOVERY ) );
        }

        /** Keep the independent screen usable when a bundled runtime fatals. */
        public static function recovery_plugins( $plugins ) {
            if ( self::$scanning || ! self::recovery_request() ) {
                return $plugins;
            }
            $providers = self::providers();
            return array_values( array_diff( $plugins, array_keys( $providers ) ) );
        }

        public static function recovery_network_plugins( $plugins ) {
            $allowed = self::recovery_plugins( array_keys( $plugins ) );
            return array_intersect_key( $plugins, array_flip( $allowed ) );
        }

        public static function prepare_plugins( $plugins ) {
            // Before this constant exists, a single site's Recovery Mode has not
            // initialized yet. Wait for core's actual active-plugin list read.
            if ( ! self::$scanning && defined( 'LOGGED_IN_COOKIE' ) ) {
                self::load_trial();
            }
            return $plugins;
        }

        public static function prepare_network_plugins( $plugins ) {
            if ( ! self::$scanning && is_multisite() ) {
                self::load_trial();
            }
            return $plugins;
        }

        public static function load_trial() {
            if ( defined( 'WP_APP_DIR' ) || ( defined( 'WP_CLI' ) && WP_CLI ) || self::recovery_request() ) {
                return;
            }
            foreach ( self::providers() as $provider ) {
                if ( 'available' === $provider['status'] ) {
                    self::load( $provider['path'], true );
                    break;
                }
            }
        }
    }
}
