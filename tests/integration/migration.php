<?php
/**
 * Exercise migration diagnostics with real WordPress and WP-CLI in disposable CI.
 *
 * @package WpApp
 */

if ( '1' !== getenv( 'WPAPPS_ISOLATED_TESTS' ) ) {
	throw new RuntimeException( 'Requires WPAPPS_ISOLATED_TESTS=1 and a disposable WordPress database.' );
}
require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';

$app = new WpApp\WpApp(
	dirname( __DIR__ ) . '/fixtures/templates',
	'conversion',
	[ 'require_login' => false, 'app_icon' => 'https://example.org/icon.svg' ]
);
$app->init();
update_option( 'permalink_structure', '/%postname%/' );
$rules = [ '^conversion/?$' => 'index.php?legacy_app=true' ];
update_option( 'rewrite_rules', $rules );

$output = WP_CLI::runcommand( 'app doctor --app=conversion --migration --format=json', [ 'launch' => false, 'return' => true ] );
$rows   = array_column( json_decode( $output, true, 512, JSON_THROW_ON_ERROR ), null, 'check' );
if ( 'pass' !== $rows['router']['status'] || 'pass' !== $rows['launcher']['status'] || 'warning' !== $rows['rewrite rules']['status'] ) {
	throw new RuntimeException( 'CLI must report the initialized app and its stale legacy rewrites.' );
}
if ( 'App-level access is public. Route capabilities and REST access must also be reviewed.' !== $rows['access']['detail'] ) {
	throw new RuntimeException( 'CLI must describe the public app access policy.' );
}
if ( $rules !== get_option( 'rewrite_rules' ) ) {
	throw new RuntimeException( 'Read-only CLI diagnostics must not flush rewrite rules.' );
}
WpApp\Registry::register_app_metadata( 'metadata-only', [ 'name' => 'Metadata Only' ] );
foreach ( [ 'metadata-only', 'unknown-path' ] as $path ) {
	$output = WP_CLI::runcommand( 'app doctor --app=' . $path . ' --migration --format=json', [ 'launch' => false, 'return' => true ] );
	$rows   = json_decode( $output, true, 512, JSON_THROW_ON_ERROR );
	if ( 1 !== count( $rows ) || 'router' !== $rows[0]['check'] || 'error' !== $rows[0]['status'] ) {
		throw new RuntimeException( 'CLI must diagnose metadata-only and unknown paths rather than reporting success.' );
	}
}
WP_CLI::success( 'Migration diagnostics: real CLI JSON, public access, launcher registration, stale rewrites, and incomplete conversions passed.' );
