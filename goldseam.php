<?php
/**
 * Plugin Name:       Goldseam – Code Health & Error Monitoring
 * Plugin URI:        https://jeemplugins.com/goldseam
 * Description:       Finds what breaks your site and shows how to mend it. Scans your theme's PHP, CSS and JavaScript for security holes and standards problems, and records PHP and browser errors, grouped by the plugin or theme that caused them. Your data stays on your server.
 * Version:           0.2.0
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            Jassim Mohammad
 * Author URI:        https://jeemplugins.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       goldseam
 * Domain Path:       /languages
 *
 * Support:           communication@jeemplugins.com
 *
 * Copyright (C) 2026 Jassim Mohammad, Jeem Plugins.
 * "Goldseam" and the Goldseam logo are trademarks of Jeem Plugins; see TRADEMARKS.md.
 *
 * Goldseam is free software: you can redistribute it and/or modify it under the terms of
 * the GNU General Public License as published by the Free Software Foundation, either
 * version 2 of the License, or (at your option) any later version.
 *
 * @package Goldseam
 */

defined( 'ABSPATH' ) || exit;

define( 'GOLDSEAM_VERSION', '0.2.0' );
define( 'GOLDSEAM_DB_VERSION', '2' );
define( 'GOLDSEAM_FILE', __FILE__ );
define( 'GOLDSEAM_DIR', plugin_dir_path( __FILE__ ) );
define( 'GOLDSEAM_URL', plugin_dir_url( __FILE__ ) );
define( 'GOLDSEAM_HOME', 'https://jeemplugins.com/goldseam' );
define( 'GOLDSEAM_SUPPORT_EMAIL', 'communication@jeemplugins.com' );

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = 'Jeem\\Goldseam\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}

		$relative = substr( $class_name, strlen( $prefix ) );
		$parts    = explode( '\\', $relative );
		$name     = strtolower( str_replace( '_', '-', array_pop( $parts ) ) );
		$folder   = $parts ? strtolower( implode( '/', $parts ) ) . '/' : '';
		$kind     = ( 'engine' === $name ) ? 'interface' : 'class';
		$path     = GOLDSEAM_DIR . 'includes/' . $folder . $kind . '-' . $name . '.php';

		if ( is_readable( $path ) ) {
			require $path;
		}
	}
);

register_activation_hook( __FILE__, array( 'Jeem\\Goldseam\\Installer', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Jeem\\Goldseam\\Installer', 'deactivate' ) );

// Error monitoring starts as soon as this file loads, before plugins_loaded.
Jeem\Goldseam\Monitor\Monitor::start();

add_action( 'plugins_loaded', array( 'Jeem\\Goldseam\\Plugin', 'boot' ) );
