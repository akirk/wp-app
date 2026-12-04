<?php

namespace WpApp;

if ( class_exists( 'WpApp\Migration' ) ) {
	return;
}

/** Read-only checks for an app being converted to WpApp. */
class Migration {
	/**
	 * Inspect registration, templates, access, launchers, and saved rewrite rules.
	 *
	 * Does not render templates, make HTTP requests, or flush rewrite rules.
	 *
	 * @param string $app_path Registered app URL path.
	 * @return array Rows with app, check, status, and detail fields.
	 */
	public static function inspect( $app_path ) {
		$apps     = Registry::get_apps();
		$metadata = Registry::get_app_metadata();
		$rows     = [];
		$add      = static function ( $check, $status, $detail ) use ( &$rows, $app_path ) {
			$rows[] = [
				'app'    => $app_path,
				'check'  => $check,
				'status' => $status,
				'detail' => $detail,
			];
		};

		if ( ! isset( $apps[ $app_path ] ) ) {
			$detail = isset( $metadata[ $app_path ] )
				? 'Metadata only: create a WpApp instance and call init(); metadata does not register routes or launchers.'
				: 'No app is registered for this path. Check the URL path and whether the plugin is active.';
			$add( 'router', 'error', $detail );
			return $rows;
		}

		$router = $apps[ $app_path ];
		$routes = $router->get_routes();
		$add( 'router', 'pass', 'An app router is registered.' );
		if ( ! isset( $routes[''] ) ) {
			$add( 'home template', 'warning', 'No home route. Call WpApp::init() or explicitly register the intended home route.' );
		} else {
			$template = $router->locate_template( $routes['']['template'] );
			$add( 'home template', is_readable( $template ) ? 'pass' : 'error', $template );
		}

		$capability = $router->get_required_capability();
		$add( 'access', 'info', $capability ? 'App pages require capability: ' . $capability . '. Route capabilities and REST access must also be reviewed.' : 'App-level access is public. Route capabilities and REST access must also be reviewed.' );

		$app_metadata = $metadata[ $app_path ] ?? [];
		$launcher     = $app_metadata['launcher'] ?? true;
		if ( false === $launcher ) {
			$add( 'launcher', 'info', 'Launcher integration is explicitly disabled.' );
		} else {
			$launchers = apply_filters( 'my_apps_plugins', [] );
			$present   = isset( $launchers[ $app_path ] );
			$add( 'launcher', $present ? 'pass' : 'warning', $present ? 'A My Apps entry is registered (whether or not My Apps is installed).' : 'No My Apps entry. Call WpApp::init(); metadata alone is insufficient.' );
		}
		$icon     = ! empty( $app_metadata['dashicon'] ) ? $app_metadata['dashicon'] : ( $app_metadata['icon_url'] ?? '' );
		$settings = Settings::get_app_settings( $app_path );
		if ( '' !== trim( (string) $settings['icon'] ) ) {
			$icon = trim( (string) $settings['icon'] );
		}
		$add( 'icon', $icon ? 'pass' : 'warning', $icon ? 'Effective icon setting: ' . $icon . '. Verify the rendered icon and favicon in the browser.' : 'No app icon configured; launchers may use a letter badge and the favicon falls back to the site icon.' );

		if ( ! get_option( 'permalink_structure' ) ) {
			$add( 'rewrite rules', 'info', 'Pretty permalinks are disabled; no stored pretty-permalink rules were checked.' );
			return $rows;
		}

		$escaped  = preg_quote( $app_path, '/' );
		$expected = [
			'^' . $escaped . '/?$'         => 'index.php?wp_app_request=&wp_app_path=' . $app_path,
			'^' . $escaped . '/([^.]+)/?$' => 'index.php?wp_app_request=$matches[1]&wp_app_path=' . $app_path,
		];
		$pwa      = Pwa::get_config( $app_path );
		if ( $pwa ) {
			$paths = array_merge( $pwa['manifest_paths'], $pwa['service_worker_paths'] );
			if ( $pwa['offline_shell_path'] ) {
				$paths[] = $pwa['offline_shell_path'];
			}
			foreach ( $paths as $path ) {
				$expected[ '^' . $escaped . '/' . preg_quote( $path, '/' ) . '/?$' ] = 'index.php?wp_app_request=' . $path . '&wp_app_path=' . $app_path;
			}
		}
		$saved = get_option( 'rewrite_rules', [] );
		$stale = [];
		foreach ( $expected as $pattern => $query ) {
			if ( ! is_array( $saved ) || ! isset( $saved[ $pattern ] ) || $saved[ $pattern ] !== $query ) {
				$stale[] = $pattern;
			}
		}
		$add( 'rewrite rules', $stale ? 'warning' : 'pass', $stale ? 'Missing or stale rules: ' . implode( ', ', $stale ) . '. Run wp rewrite flush for this site after registering the app.' : 'Stored app and PWA endpoint rules match the registered paths.' );
		return $rows;
	}
}
