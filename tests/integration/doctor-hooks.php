<?php
/**
 * Exercise hook diagnostics with a real bundled provider in disposable WordPress.
 *
 * @package WpApp
 */

if ( '1' !== getenv( 'WPAPPS_ISOLATED_TESTS' ) || class_exists( 'WpApp\WpApp', false ) ) {
	throw new RuntimeException( 'Requires an isolated WordPress process with no framework loaded.' );
}
$source   = dirname( __DIR__, 2 );
$host     = WP_PLUGIN_DIR . '/doctor-host';
$other    = WP_PLUGIN_DIR . '/doctor-other';
$provider = $host . '/vendor/akirk/wp-app';
foreach ( [ 'src', 'assets' ] as $directory ) {
	$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $source . '/' . $directory, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST );
	foreach ( $iterator as $file ) {
		$target = $provider . '/' . $directory . '/' . $iterator->getSubPathName();
		if ( $file->isDir() ) {
			wp_mkdir_p( $target );
		} else {
			wp_mkdir_p( dirname( $target ) );
			copy( $file->getPathname(), $target );
		}
	}
}
copy( $source . '/composer.json', $provider . '/composer.json' );
require_once $provider . '/src/bootstrap.php';
require_once $provider . '/src/class-registry.php';

foreach ( [ $host, $other ] as $directory ) {
	wp_mkdir_p( $directory . '/templates' );
	copy( $source . '/tests/fixtures/templates/index.php', $directory . '/templates/index.php' );
	copy( $source . '/tests/fixtures/doctor-hook-callbacks.php', $directory . '/callbacks.php' );
	$app = new WpApp\WpApp( $directory . '/templates', basename( $directory ), [ 'require_login' => false ] );
	$app->init();
	$callbacks = require $directory . '/callbacks.php';
	add_action( 'wp_app_head', $callbacks[0], 10 );
	add_action( 'wp_app_head', $callbacks[1], 20 );
	if ( $directory === $host ) {
		add_action( 'wp_app_head', $callbacks[0], 30 );
		add_action( 'wp_app_body_open', $callbacks[1], 10 );
	}
}

$assert = static function ( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};
$inspect = static function ( $path = '' ) {
	$command = 'app doctor --format=json' . ( $path ? ' --app=' . $path : '' );
	$output  = WP_CLI::runcommand( $command, [ 'launch' => false, 'return' => true ] );
	$rows    = json_decode( $output, true, 512, JSON_THROW_ON_ERROR );
	return array_values( array_filter( $rows, static function ( $row ) {
		return 'runs on a global hook' === $row['problem'];
	} ) );
};
$rows = $inspect( 'doctor-host' );
$assert( 2 === count( $rows ), 'Repeated callbacks must produce only one finding per app, hook, and source file.' );
$assert( [ 'doctor-host', 'doctor-host' ] === array_column( $rows, 'app' ), 'An app filter must exclude other apps hook advisories.' );
$assert( 'wp_app_head fires for every app; check this acts only for its own (doctor-host/callbacks.php)' === $rows[0]['detail'], 'Grouped findings must retain the hook and source file.' );
$assert( 'wp_app_body_open fires for every app; check this acts only for its own (doctor-host/callbacks.php)' === $rows[1]['detail'], 'Distinct hooks in the same file must remain separate findings.' );
$rows = $inspect( 'doctor-other' );
$assert( 1 === count( $rows ) && 'doctor-other' === $rows[0]['app'], 'Filtering another app must retain its own advisory once.' );
$rows = $inspect();
$assert( 3 === count( $rows ), 'The full report must preserve all distinct app/hook/file groups without bundled framework advisories.' );
foreach ( $rows as $row ) {
	$assert( false === strpos( $row['detail'], 'vendor/akirk/wp-app' ), 'Shared framework callbacks must not be attributed to their host app.' );
}
WP_CLI::success( 'Doctor hook checks: grouped callbacks, distinct hooks and apps, app filtering, and bundled provider exclusion passed.' );
