<?php
/**
 * Test bootstrap.
 *
 * Unit tests run without WordPress. Integration tests load the real WordPress install
 * named by GOLDSEAM_WP_LOAD (path to wp-load.php) and are skipped when it is not set.
 *
 * @package Goldseam
 */

require '/home/claude/tools/phpunit/vendor/autoload.php';

$goldseam_wp_load = getenv( 'GOLDSEAM_WP_LOAD' );

if ( $goldseam_wp_load && in_array( 'integration', $GLOBALS['argv'], true ) ) {
	define( 'GOLDSEAM_TESTS_WITH_WP', true );
	require $goldseam_wp_load;
	return;
}

define( 'ABSPATH', '/srv/www/' );
define( 'GOLDSEAM_DIR', dirname( __DIR__ ) . '/' );

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = 'Jeem\\Goldseam\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$parts  = explode( '\\', substr( $class_name, strlen( $prefix ) ) );
		$name   = strtolower( str_replace( '_', '-', array_pop( $parts ) ) );
		$folder = $parts ? strtolower( implode( '/', $parts ) ) . '/' : '';
		$path   = GOLDSEAM_DIR . 'includes/' . $folder . 'class-' . $name . '.php';
		if ( is_readable( $path ) ) {
			require $path;
		}
	}
);
