<?php
/**
 * Monitoring settings.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam\Monitor;

defined( 'ABSPATH' ) || exit;

/**
 * Settings stored in the goldseam_monitor option, merged over defaults.
 */
final class Settings {

	const OPTION = 'goldseam_monitor';

	/**
	 * Defaults. Deprecation notices are off by default: on PHP 8.1+ many plugins emit them on
	 * every request, and they are rarely what a site owner needs to act on.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'php_errors'      => true,
			'php_levels'      => E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED,
			'browser_errors'  => true,
			'browser_sample'  => 1.0,
			'require_consent' => false,
			'rate_per_minute' => 300,
			'browser_rate'    => 60,
			'retention_days'  => 30,
		);
	}

	/**
	 * Current settings.
	 *
	 * @return array
	 */
	public static function get() {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
	}
}
