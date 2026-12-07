<?php
/** Distinct extension callbacks in one source file, registered on real WP hooks. */
return [
	static function () {
		return wp_app_get_current_app_path();
	},
	static function () {
		return wp_app_title( 'Doctor fixture' );
	},
];
