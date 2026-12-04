<?php

namespace WpApp\Tests;

use PHPUnit\Framework\TestCase;
use WpApp\Migration;
use WpApp\Registry;
use WpApp\Settings;
use WpApp\WpApp;

require_once __DIR__ . '/../src/class-migration.php';

class MigrationTest extends TestCase {
	protected function setUp(): void {
		$GLOBALS['__wp_app_test_actions']       = [];
		$GLOBALS['__wp_app_test_action_counts'] = [];
		$GLOBALS['__wp_app_test_filters']       = [];
		$GLOBALS['__wp_app_test_options']       = [];
		Registry::reset();
	}

	/** @dataProvider access_modes */
	public function test_initialized_app_reports_its_effective_access_and_registration( $require_login, $expected_access, $icon_override ) {
		$app = new WpApp(
			__DIR__ . '/fixtures/templates',
			'migration-app',
			[
				'require_login' => $require_login,
				'app_icon'      => 'https://example.org/icon.svg',
			]
		);
		$app->init();
		update_option( 'permalink_structure', '/%postname%/' );
		update_option(
			'rewrite_rules',
			[
				'^migration\-app/?$'         => 'index.php?wp_app_request=&wp_app_path=migration-app',
				'^migration\-app/([^.]+)/?$' => 'index.php?wp_app_request=$matches[1]&wp_app_path=migration-app',
			]
		);
		if ( $icon_override ) {
			update_option( Settings::OPTION, [ 'apps' => [ 'migration-app' => [ 'icon' => $icon_override ] ] ] );
		}
		$before = $GLOBALS['__wp_app_test_options'];
		$rows   = Migration::inspect( 'migration-app' );

		$this->assertSame(
			[
				'router'        => 'pass',
				'home template' => 'pass',
				'access'        => 'info',
				'launcher'      => 'pass',
				'icon'          => 'pass',
				'rewrite rules' => 'pass',
			],
			array_column( $rows, 'status', 'check' )
		);
		$this->assertSame( $expected_access, array_column( $rows, 'detail', 'check' )['access'] );
		$this->assertSame( 'Effective icon setting: ' . ( $icon_override ?: 'https://example.org/icon.svg' ) . '. Verify the rendered icon and favicon in the browser.', array_column( $rows, 'detail', 'check' )['icon'] );
		$this->assertSame( $before, $GLOBALS['__wp_app_test_options'], 'Diagnostics do not update options or flush rewrites.' );
	}

	public static function access_modes() {
		return [
			'public app'  => [ false, 'App-level access is public. Route capabilities and REST access must also be reviewed.', 'https://example.org/custom-icon.svg' ],
			'private app' => [ true, 'App pages require capability: read. Route capabilities and REST access must also be reviewed.', null ],
		];
	}

	public function test_metadata_only_registration_is_not_reported_as_a_converted_app() {
		Registry::register_app_metadata( 'legacy-app', [ 'name' => 'Legacy App' ] );

		$this->assertSame(
			[
				[
					'app'    => 'legacy-app',
					'check'    => 'router',
					'status'   => 'error',
					'detail'   => 'Metadata only: create a WpApp instance and call init(); metadata does not register routes or launchers.',
				],
			],
			Migration::inspect( 'legacy-app' )
		);
	}

	public function test_constructor_without_init_is_not_reported_as_ready() {
		$app  = new WpApp( __DIR__ . '/fixtures/templates', 'not-initialized' );
		$rows = array_column( Migration::inspect( 'not-initialized' ), 'status', 'check' );

		$this->assertSame( 'warning', $rows['home template'] );
		$this->assertSame( 'warning', $rows['launcher'] );

		$app->init();
		$rows = array_column( Migration::inspect( 'not-initialized' ), 'status', 'check' );
		$this->assertSame( 'pass', $rows['home template'] );
		$this->assertSame( 'pass', $rows['launcher'] );
	}

	public function test_old_plugin_rewrites_and_missing_pwa_endpoints_are_reported_without_flushing() {
		$app = new WpApp(
			__DIR__ . '/fixtures/templates',
			'converted',
			[
				'pwa' => [ 'manifest_path' => 'manifest.webmanifest', 'service_worker_path' => 'service-worker.js' ],
			]
		);
		$app->init();
		update_option( 'permalink_structure', '/%postname%/' );
		$rules = [
			'^converted/?$'         => 'index.php?legacy_app=true',
			'^converted/([^.]+)/?$' => 'index.php?wp_app_request=$matches[1]&wp_app_path=converted',
		];
		update_option( 'rewrite_rules', $rules );
		$rows = array_column( Migration::inspect( 'converted' ), null, 'check' );

		$this->assertSame( 'warning', $rows['rewrite rules']['status'] );
		$this->assertSame( 'Missing or stale rules: ^converted/?$, ^converted/manifest\.webmanifest/?$, ^converted/service\-worker\.js/?$. Run wp rewrite flush for this site after registering the app.', $rows['rewrite rules']['detail'] );
		$this->assertSame( $rules, get_option( 'rewrite_rules' ) );
	}
}
