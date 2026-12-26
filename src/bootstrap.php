<?php

/** Select the shared runtime before any framework declarations. */
if ( ! class_exists( 'WpApp\Runtime', false ) ) {
    require_once __DIR__ . '/class-runtime.php';
}
\WpApp\Runtime::register();
if ( function_exists( 'get_option' ) ) {
    \WpApp\Runtime::load( dirname( __DIR__ ) );
}
