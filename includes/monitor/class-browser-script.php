<?php
/**
 * Prints the browser capture script.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam\Monitor;

defined( 'ABSPATH' ) || exit;

/**
 * Browser script. Printed inline at priority 0 of wp_head and admin_head, so it starts listening
 * before other scripts load, without an extra HTTP request.
 */
final class Browser_Script {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'wp_head', array( __CLASS__, 'output' ), 0 );
		add_action( 'admin_head', array( __CLASS__, 'output' ), 0 );
	}

	/**
	 * Print the config and the script.
	 *
	 * @return void
	 */
	public static function output() {
		$settings = Settings::get();
		if ( empty( $settings['browser_errors'] ) ) {
			return;
		}

		$source = file_get_contents( GOLDSEAM_DIR . 'assets/browser.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Bundled plugin file, printed inline.
		if ( false === $source ) {
			return;
		}

		$config = array(
			'url'     => esc_url_raw( rest_url( 'goldseam/v1/' . Browser_Ingest::ROUTE ) ),
			'sample'  => max( 0, min( 1, (float) $settings['browser_sample'] ) ),
			'max'     => 10,
			'delay'   => 2000,
			'consent' => (bool) $settings['require_consent'],
		);

		wp_print_inline_script_tag(
			'window.goldseamBrowser = ' . wp_json_encode( $config ) . ";\n" . $source,
			array( 'id' => 'goldseam-browser' )
		);
	}
}
