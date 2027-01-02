<?php
/**
 * Plugin Name: Release compatibility consumer
 * Description: Common consumer contract exercised against unmodified historical packages in disposable CI.
 */
require_once __DIR__ . '/vendor/autoload.php';

// A consumer can extend the storage class as soon as its Composer loader returns.
$GLOBALS['wp_app_release_stores'][ basename( __DIR__ ) ] = new class() extends \WpApp\BaseStorage {
    protected function get_schema() {
        return [
            'wp_app_release_rows' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,\nvalue text NOT NULL,\nPRIMARY KEY  (id)",
        ];
    }
};
$app = new \WpApp\WpApp( __DIR__, basename( __DIR__ ), [ 'require_capability' => 'manage_options' ] );
$app->init();
