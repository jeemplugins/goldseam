<?php
/**
 * Starts error monitoring as early as the plugin loads.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam\Monitor;

defined( 'ABSPATH' ) || exit;

/**
 * Monitor bootstrap.
 */
final class Monitor {

	/**
	 * Buffer for this request.
	 *
	 * @var Event_Buffer|null
	 */
	private static $buffer = null;

	/**
	 * Install handlers. Runs when the plugin file is loaded, before plugins_loaded, so errors
	 * from plugins that load after Goldseam and from the theme are seen. Fatal errors from
	 * any plugin are caught at shutdown whatever the load order.
	 *
	 * @return void
	 */
	public static function start() {
		if ( null !== self::$buffer || ( defined( 'GOLDSEAM_DISABLE_MONITOR' ) && GOLDSEAM_DISABLE_MONITOR ) ) {
			return;
		}
		$settings = Settings::get();
		if ( empty( $settings['php_errors'] ) ) {
			return;
		}

		self::$buffer = new Event_Buffer();
		$handler      = new Error_Handler(
			new Event_Builder( Component_Resolver::for_wordpress() ),
			self::$buffer,
			(int) $settings['php_levels']
		);
		$handler->register();

		// Registered after the handler's own shutdown function, so a fatal is buffered first.
		register_shutdown_function( array( __CLASS__, 'flush' ) );

		// WordPress's fatal handler runs before any plugin's shutdown function and may end the
		// process (a wp_die handler that exits, a php-error.php drop-in), so record and write the
		// fatal from inside it as well.
		add_filter(
			'wp_php_error_message',
			static function ( $message, $error ) use ( $handler ) {
				$message = $handler->on_wordpress_fatal( $message, $error );
				Monitor::flush();
				return $message;
			},
			1,
			2
		);
	}

	/**
	 * Add events from elsewhere (the browser endpoint) to this request's buffer.
	 *
	 * @param array $event Event.
	 * @return void
	 */
	public static function add( array $event ) {
		if ( null === self::$buffer ) {
			self::$buffer = new Event_Buffer();
			register_shutdown_function( array( __CLASS__, 'flush' ) );
		}
		self::$buffer->add( $event );
	}

	/**
	 * Store events, subject to the site-wide rate limits. Adds source lines for issues seen
	 * for the first time. Browser reports have their own, smaller allowance: they come from
	 * anonymous visitors, who must not be able to use up the room for PHP errors.
	 *
	 * @param array[] $events  Events with counts.
	 * @param bool    $browser Whether the events are browser reports.
	 * @return int Events stored.
	 */
	public static function persist( array $events, $browser = false ) {
		$settings = Settings::get();
		$window   = $browser ? 'goldseam_browser_window' : 'goldseam_rate_window';
		$limiter  = new Rate_Limiter(
			(int) $settings[ $browser ? 'browser_rate' : 'rate_per_minute' ],
			static function () use ( $window ) {
				return get_transient( $window );
			},
			static function ( $key, $value ) use ( $window ) {
				set_transient( $window, $value, 2 * MINUTE_IN_SECONDS );
			},
			'time'
		);
		$events   = array_slice( $events, 0, $limiter->take( count( $events ) ) );
		if ( ! $events ) {
			return 0;
		}

		$store = new Issue_Store();
		$room  = $browser ? Issue_Store::MAX_BROWSER_ISSUES - $store->count( array( 'source' => 'js' ) ) : PHP_INT_MAX;
		foreach ( $events as $i => $event ) {
			if ( ! $store->find_by_fingerprint( $event['fingerprint'] ) ) {
				if ( $room < 1 ) {
					unset( $events[ $i ] );
					continue;
				}
				--$room;
				$events[ $i ] = Context::add_source( $event );
			} else {
				foreach ( $event['frames'] as $f => $frame ) {
					unset( $events[ $i ]['frames'][ $f ]['abs'] );
				}
			}
		}
		if ( ! $events ) {
			return 0;
		}
		$store->save( $events, Context::collect( $events ) );
		return count( $events );
	}

	/**
	 * Write buffered events. Runs at shutdown.
	 *
	 * @return void
	 */
	public static function flush() {
		if ( null === self::$buffer || self::$buffer->is_empty() ) {
			return;
		}
		$events = self::$buffer->drain();

		// The theme and plugin file editors load code on purpose to test it; those errors are expected.
		if ( defined( 'WP_SANDBOX_SCRAPING' ) && WP_SANDBOX_SCRAPING ) {
			return;
		}
		if ( ! function_exists( 'get_option' ) || empty( $GLOBALS['wpdb'] ) ) {
			return;
		}

		try {
			self::persist( $events );
		} catch ( \Throwable $e ) {
			unset( $e ); // Monitoring must never break the site.
		}
	}
}
