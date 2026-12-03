<?php
/**
 * Wires the plugin into WordPress.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam;

defined( 'ABSPATH' ) || exit;

/**
 * Bootstrap and permission checks.
 */
final class Plugin {

	/**
	 * Hook everything up.
	 *
	 * @return void
	 */
	public static function boot() {
		Installer::maybe_upgrade();
		add_action( 'goldseam_daily', array( Installer::class, 'daily' ) );
		add_action( 'admin_init', array( Installer::class, 'schedule' ) );

		add_action( 'rest_api_init', array( Rest_Controller::class, 'register' ) );
		add_action( 'rest_api_init', array( Monitor\Browser_Ingest::class, 'register' ) );
		add_action( 'rest_api_init', array( Monitor\Issues_Api::class, 'register' ) );
		Monitor\Browser_Script::init();
		add_filter( 'site_status_tests', array( Site_Health::class, 'register' ) );

		if ( is_admin() ) {
			Admin_Page::init();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'goldseam', Cli_Command::class );
		}
	}

	/**
	 * Capability needed to scan and read results. Theme code is shared by every site on a
	 * network, so on multisite only network admins get access by default.
	 *
	 * @return string
	 */
	public static function capability() {
		$default = is_multisite() ? 'manage_network_themes' : 'manage_options';

		/**
		 * Filters the capability required to use Goldseam.
		 *
		 * @param string $capability Capability name.
		 */
		return (string) apply_filters( 'goldseam_capability', $default );
	}

	/**
	 * Whether the current user may use Goldseam.
	 *
	 * @return bool
	 */
	public static function user_can() {
		return current_user_can( self::capability() );
	}
}
