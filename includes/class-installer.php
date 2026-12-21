<?php
/**
 * Creates and upgrades the plugin's database tables.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam;

defined( 'ABSPATH' ) || exit;

/**
 * Table setup. Goldseam stores scans, findings, a per-file result cache and ignored findings.
 */
final class Installer {

	/**
	 * Table names, without the WordPress prefix.
	 *
	 * @var string[]
	 */
	const TABLES = array( 'goldseam_scans', 'goldseam_findings', 'goldseam_cache', 'goldseam_ignores', 'goldseam_issues', 'goldseam_events' );

	/**
	 * Full table name.
	 *
	 * @param string $short scans, findings, cache or ignores.
	 * @return string
	 */
	public static function table( $short ) {
		global $wpdb;
		return $wpdb->prefix . 'goldseam_' . $short;
	}

	/**
	 * Activation hook.
	 *
	 * @return void
	 */
	public static function activate() {
		self::install();
		self::schedule();
	}

	/**
	 * Make sure the daily clean-up is scheduled. Also runs on admin_init, because a plugin
	 * update does not run the activation hook.
	 *
	 * @return void
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( 'goldseam_daily' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'goldseam_daily' );
		}
	}

	/**
	 * Deactivation: stop the daily clean-up. Data stays until the plugin is deleted.
	 *
	 * @return void
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( 'goldseam_daily' );
	}

	/**
	 * Daily clean-up: drop issues not seen within the retention period.
	 *
	 * @return void
	 */
	public static function daily() {
		$settings = Monitor\Settings::get();
		( new Monitor\Issue_Store() )->purge( (int) $settings['retention_days'] );
	}

	/**
	 * Run dbDelta when the stored schema version is behind.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		if ( get_option( 'goldseam_db_version' ) !== GOLDSEAM_DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Create or update the tables.
	 *
	 * @return void
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset  = $wpdb->get_charset_collate();
		$scans    = self::table( 'scans' );
		$findings = self::table( 'findings' );
		$cache    = self::table( 'cache' );
		$ignores  = self::table( 'ignores' );
		$issues   = self::table( 'issues' );
		$events   = self::table( 'events' );

		dbDelta(
			"CREATE TABLE {$scans} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			status varchar(20) NOT NULL DEFAULT 'running',
			theme varchar(191) NOT NULL DEFAULT '',
			theme_version varchar(50) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			started_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			finished_at datetime DEFAULT NULL,
			files_total int(10) unsigned NOT NULL DEFAULT 0,
			files_done int(10) unsigned NOT NULL DEFAULT 0,
			summary longtext,
			PRIMARY KEY  (id),
			KEY status (status)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$findings} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			scan_id bigint(20) unsigned NOT NULL,
			fingerprint char(40) NOT NULL,
			root varchar(10) NOT NULL DEFAULT 'theme',
			path varchar(500) NOT NULL,
			line int(10) unsigned NOT NULL DEFAULT 0,
			col int(10) unsigned NOT NULL DEFAULT 0,
			lang varchar(5) NOT NULL,
			engine varchar(20) NOT NULL,
			rule varchar(191) NOT NULL,
			rule_group varchar(191) NOT NULL,
			severity varchar(10) NOT NULL,
			category varchar(20) NOT NULL,
			fix_type varchar(12) NOT NULL,
			message text NOT NULL,
			PRIMARY KEY  (id),
			KEY scan_group (scan_id,rule_group),
			KEY fingerprint (fingerprint)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$cache} (
			cache_key char(40) NOT NULL,
			findings longtext NOT NULL,
			last_used datetime NOT NULL,
			PRIMARY KEY  (cache_key),
			KEY last_used (last_used)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$ignores} (
			fingerprint char(40) NOT NULL,
			reason text NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			PRIMARY KEY  (fingerprint)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$issues} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			fingerprint char(40) NOT NULL,
			source varchar(10) NOT NULL DEFAULT 'php',
			type varchar(191) NOT NULL DEFAULT '',
			level varchar(12) NOT NULL DEFAULT 'error',
			title varchar(255) NOT NULL DEFAULT '',
			culprit varchar(255) NOT NULL DEFAULT '',
			component varchar(191) NOT NULL DEFAULT '',
			status varchar(12) NOT NULL DEFAULT 'unresolved',
			regressed tinyint(1) NOT NULL DEFAULT 0,
			times_seen bigint(20) unsigned NOT NULL DEFAULT 0,
			first_seen datetime NOT NULL,
			last_seen datetime NOT NULL,
			last_release varchar(191) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			UNIQUE KEY fingerprint (fingerprint),
			KEY status_seen (status,last_seen),
			KEY component (component)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$events} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			issue_id bigint(20) unsigned NOT NULL,
			created_at datetime NOT NULL,
			occurrences int(10) unsigned NOT NULL DEFAULT 1,
			release_tag varchar(191) NOT NULL DEFAULT '',
			payload longtext NOT NULL,
			PRIMARY KEY  (id),
			KEY issue_created (issue_id,created_at)
			) {$charset};"
		);

		// Both options are read on every request, so they are autoloaded; older versions stored
		// them with autoload off, which cost one extra query per page view.
		update_option( 'goldseam_db_version', GOLDSEAM_DB_VERSION, true );
		add_option( Monitor\Settings::OPTION, array(), '', true );
		if ( function_exists( 'wp_set_option_autoload_values' ) ) {
			wp_set_option_autoload_values(
				array(
					'goldseam_db_version'    => true,
					Monitor\Settings::OPTION => true,
				)
			);
		} else {
			// WordPress 6.3 predates wp_set_option_autoload_values(). Change only the autoload
			// column, preserving both existing option values.
			global $wpdb;
			foreach ( array( 'goldseam_db_version', Monitor\Settings::OPTION ) as $option_name ) {
				$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Compatibility migration for WordPress 6.3; option caches are cleared below.
					$wpdb->options,
					array( 'autoload' => 'yes' ),
					array( 'option_name' => $option_name ),
					array( '%s' ),
					array( '%s' )
				);
				wp_cache_delete( $option_name, 'options' );
			}
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
	}
}
