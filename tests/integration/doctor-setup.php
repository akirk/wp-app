<?php
/**
 * Exercise setup diagnostics with real WordPress and WP-CLI in disposable CI.
 *
 * @package WpApp
 */

if ( '1' !== getenv( 'WPAPPS_ISOLATED_TESTS' ) ) {
	throw new RuntimeException( 'Requires WPAPPS_ISOLATED_TESTS=1 and a disposable WordPress database.' );
}
require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';

$assert = static function ( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};
$inspect = static function ( $path ) use ( $assert ) {
	$before = [ get_option( 'rewrite_rules' ), get_option( WpApp\Settings::OPTION ) ];
	$output = WP_CLI::runcommand( 'app doctor --app=' . $path . ' --inspect-setup --format=json', [ 'launch' => false, 'return' => true ] );
	$assert( $before === [ get_option( 'rewrite_rules' ), get_option( WpApp\Settings::OPTION ) ], 'Setup diagnostics must not change rewrite rules or app settings.' );
	return array_column( json_decode( $output, true, 512, JSON_THROW_ON_ERROR ), null, 'check' );
};
$templates = dirname( __DIR__ ) . '/fixtures/templates';
$app       = new WpApp\WpApp( $templates, 'conversion', [ 'require_login' => false, 'app_icon' => 'https://example.org/icon.svg' ] );
$app->init();
update_option( 'permalink_structure', '/%postname%/' );
update_option( 'rewrite_rules', [ '^conversion/?$' => 'index.php?legacy_app=true' ] );

$rows = $inspect( 'conversion' );
$assert( 'pass' === $rows['router']['status'] && 'pass' === $rows['launcher']['status'] && 'pass' === $rows['home template']['status'], 'Initialized app must have a router, home template, and launcher entry.' );
$assert( 'warning' === $rows['rewrite rules']['status'], 'Stale legacy rewrite rules must be identified.' );
$assert( 'App-level access is public. Route capabilities and REST access must also be reviewed.' === $rows['access']['detail'], 'Public app access must be described explicitly.' );

WpApp\Registry::register_app_metadata( 'metadata-only', [ 'name' => 'Metadata Only' ] );
foreach ( [ 'metadata-only', 'unknown-path' ] as $path ) {
	$rows = $inspect( $path );
	$assert( 1 === count( $rows ) && 'error' === $rows['router']['status'], 'Metadata-only and unknown paths must not be reported as initialized apps.' );
}

$private = new WpApp\WpApp( $templates, 'privateapp' );
$private->init();
$rows = $inspect( 'privateapp' );
$assert( 'App pages require capability: read. Route capabilities and REST access must also be reviewed.' === $rows['access']['detail'], 'Private defaults must not be reported as public.' );
$private->router()->set_required_capability( 'edit_posts' );
$rows = $inspect( 'privateapp' );
$assert( 'App pages require capability: edit_posts. Route capabilities and REST access must also be reviewed.' === $rows['access']['detail'], 'Diagnostics must report the actual router capability, including direct overrides.' );

update_option( WpApp\Settings::OPTION, [ 'apps' => [ 'conversion' => [ 'icon' => 'https://example.org/custom-icon.svg' ] ] ] );
$rows = $inspect( 'conversion' );
$assert( 'Effective icon setting: https://example.org/custom-icon.svg. Verify the rendered icon and favicon in the browser.' === $rows['icon']['detail'], 'App settings overrides must take precedence over the configured icon.' );

$unfinished = new WpApp\WpApp( $templates, 'unfinished' );
$rows       = $inspect( 'unfinished' );
$assert( 'warning' === $rows['home template']['status'] && 'warning' === $rows['launcher']['status'], 'Constructing an app without init must not be reported as ready.' );
$unfinished->init();
$rows = $inspect( 'unfinished' );
$assert( 'pass' === $rows['home template']['status'] && 'pass' === $rows['launcher']['status'], 'Calling init must complete home route and launcher registration.' );
$unfinished->route( '', 'absent-template.php' );
$rows = $inspect( 'unfinished' );
$assert( 'error' === $rows['home template']['status'], 'A missing template must not be reported as readable.' );

$pwa = new WpApp\WpApp( $templates, 'offlineapp', [ 'pwa' => [ 'manifest_path' => 'manifest.webmanifest', 'service_worker_path' => 'service-worker.js' ] ] );
$pwa->init();
$rows = $inspect( 'offlineapp' );
$assert( false !== strpos( $rows['rewrite rules']['detail'], '^offlineapp/manifest\.webmanifest/?$' ) && false !== strpos( $rows['rewrite rules']['detail'], '^offlineapp/service\-worker\.js/?$' ), 'Missing dotted PWA endpoint rules must be identified.' );

WP_CLI::success( 'App setup diagnostics: real CLI JSON, public/private access, router overrides, icon overrides, incomplete initialization, missing templates, stale PWA rewrites, and read-only options passed.' );
