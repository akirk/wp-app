<?php

namespace WpApp\Tests;

use PHPUnit\Framework\TestCase;

class ProviderBootstrapTest extends TestCase {
    /**
     * Load the chosen runtime before a dependent plugin declares its classes.
     *
     * @dataProvider provider_scenarios
     */
    public function test_provider_loads_before_first_plugin_extends_storage( $scenario ) {
        $command = escapeshellarg( PHP_BINARY ) . ' -d opcache.enable_cli=1 '
            . escapeshellarg( __DIR__ . '/fixtures/provider-bootstrap.php' ) . ' ' . escapeshellarg( $scenario );
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Bootstrap isolation requires a fresh PHP process.
        exec( $command . ' 2>&1', $output, $status );

        $this->assertSame( 0, $status, implode( "\n", $output ) );
        $this->assertSame( [ 'correct provider loaded' ], $output );
    }

    public function provider_scenarios() {
        return [
            'configuration overrides saved provider' => [ 'configuration' ],
            'newest stable release'                  => [ 'automatic' ],
            'explicit older release'                 => [ 'override' ],
            'explicit later plugin'                  => [ 'selected-later' ],
            'inactive selection'                     => [ 'inactive' ],
            'missing selection fallback'             => [ 'missing' ],
            'different major excluded'               => [ 'major' ],
            'development copy excluded'              => [ 'development' ],
            'prerelease excluded'                    => [ 'prerelease' ],
            'equal versions keep first'              => [ 'equal' ],
            'network provider discovered'            => [ 'network' ],
            'custom vendor directory'                => [ 'custom-vendor' ],
            'incomplete copy excluded'               => [ 'incomplete' ],
        ];
    }
}
