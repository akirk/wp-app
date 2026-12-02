<?php

namespace WpApp\Tests;

use PHPUnit\Framework\TestCase;
use WpApp\Registry;
use WpApp\Reporting;
use WpApp\WpApp;

class ReportingTest extends TestCase {
    protected function setUp(): void {
        global $__wp_app_test_filters, $__wp_app_test_options;
        $__wp_app_test_filters = [];
        $__wp_app_test_options = [];
        Registry::reset();
    }

    public function test_report_identifies_apps_independently_of_routes_and_excludes_private_metadata() {
        $first = new WpApp(
            '',
            'private/family-recipes',
            [
				'app_name'     => 'Family secrets',
				'reporting_id' => 'cook-app',
			]
        );
        $first->init();
        $second = new WpApp( '', 'other-recipes', [ 'reporting_id' => 'cook-app' ] );
        $second->init();
        Registry::register_app_metadata( 'private/custom', [ 'name' => 'Private app' ] );
        Registry::register_app_metadata( 'invalid', [ 'reporting_id' => 'https://private.example/path' ] );

        $this->assertSame(
            [
				'version'       => 1,
				'apps'          => [ 'cook-app' ],
				'contributions' => [],
			],
            Reporting::payload( [] )
        );
    }

    public function test_disabled_reporting_does_not_create_credentials_or_attempt_a_request() {
        global $__wp_app_test_options;
        $__wp_app_test_options['wp_app_reporting'] = [ 'enabled' => false ];

        Reporting::send();

        $this->assertSame( [ 'wp_app_reporting' => [ 'enabled' => false ] ], $__wp_app_test_options );
    }
}
