<?php
/**
 * Captures PHP errors, uncaught exceptions and fatal errors.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam\Monitor;

defined( 'ABSPATH' ) || exit;

/**
 * Error handler.
 *
 * Coexists with WordPress's own fatal error handler instead of replacing it: core registers its
 * shutdown handler before plugins load and calls wp_die() with exit => false, so this handler's
 * shutdown function still runs and recovery mode keeps working. Patterns follow sentry-php and
 * Query Monitor: chain to previous handlers, respect @ suppression, guard against recursion,
 * reserve memory for out-of-memory fatals, and never throw.
 */
final class Error_Handler {

	/** Levels PHP reports as fatal at shutdown. */
	const FATAL_LEVELS = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR;

	/** Memory freed at shutdown so an out-of-memory fatal can still be recorded. */
	const RESERVED_BYTES = 32768;

	/**
	 * Builder.
	 *
	 * @var Event_Builder
	 */
	private $builder;

	/**
	 * Buffer.
	 *
	 * @var Event_Buffer
	 */
	private $buffer;

	/**
	 * Levels to capture.
	 *
	 * @var int
	 */
	private $levels;

	/**
	 * Previous error handler.
	 *
	 * @var callable|null
	 */
	private $previous_error_handler = null;

	/**
	 * Previous exception handler.
	 *
	 * @var callable|null
	 */
	private $previous_exception_handler = null;

	/**
	 * True while an event is being recorded.
	 *
	 * @var bool
	 */
	private $busy = false;

	/**
	 * Fingerprint for each file:line:level already seen in this request.
	 *
	 * @var array<string,string>
	 */
	private $locations = array();

	/**
	 * Whether an uncaught exception was recorded in this request.
	 *
	 * @var bool
	 */
	private $recorded_uncaught = false;

	/**
	 * Whether this request's fatal error has been recorded.
	 *
	 * @var bool
	 */
	private $recorded_fatal = false;

	/**
	 * Called just before an event is buffered. Lets tests simulate failures while recording.
	 *
	 * @var callable|null
	 */
	private $before_record = null;

	/**
	 * Reserved memory.
	 *
	 * @var string|null
	 */
	private $reserved = null;

	/**
	 * Constructor.
	 *
	 * @param Event_Builder $builder Builder.
	 * @param Event_Buffer  $buffer  Buffer.
	 * @param int           $levels  PHP error levels to capture.
	 */
	public function __construct( Event_Builder $builder, Event_Buffer $buffer, $levels ) {
		$this->builder = $builder;
		$this->buffer  = $buffer;
		$this->levels  = (int) $levels;
	}

	/**
	 * Install all three handlers.
	 *
	 * @return void
	 */
	public function register() {
		$this->register_error_handler();
		$this->previous_exception_handler = set_exception_handler( array( $this, 'handle_exception' ) );
		$this->reserved                   = str_repeat( 'x', self::RESERVED_BYTES );
		register_shutdown_function( array( $this, 'handle_shutdown' ) );
	}

	/**
	 * Install the error handler, keeping the previous one to chain to.
	 *
	 * @return void
	 */
	public function register_error_handler() {
		$this->previous_error_handler = set_error_handler( array( $this, 'handle_error' ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Recording errors is this plugin's purpose; the previous handler is chained.
	}

	/**
	 * Set a callback that runs before each event is buffered.
	 *
	 * @param callable|null $callback Callback.
	 * @return void
	 */
	public function set_before_record( $callback ) {
		$this->before_record = $callback;
	}

	/**
	 * PHP error handler.
	 *
	 * @param int    $level   Level.
	 * @param string $message Message.
	 * @param string $file    File.
	 * @param int    $line    Line.
	 * @return bool False lets PHP's standard handling (logging, display) continue.
	 */
	public function handle_error( $level, $message, $file = '', $line = 0 ) {
		// error_reporting() drops the level inside @ on both PHP 7 (returns 0) and PHP 8 (fatal levels only).
		if ( ( $this->levels & $level ) && ( error_reporting() & $level ) && ! $this->busy ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting, PluginCheck.CodeAnalysis.PHPErrorReporting.DirectErrorReportingCall -- Read only, to respect the @ operator; nothing is changed or printed.
			$this->busy = true;
			try {
				$key = $level . ':' . $file . ':' . $line;
				if ( isset( $this->locations[ $key ] ) && $this->buffer->seen( $this->locations[ $key ] ) ) {
					$this->buffer->repeat( $this->locations[ $key ] );
				} else {
					$trace = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Building the stack trace is the point.
					array_shift( $trace ); // This method.
					// A built-in function that raised the error (trigger_error, file_get_contents...) is
					// not the code to blame; start at the code that called it.
					if ( isset( $trace[0]['function'], $trace[0]['file'], $trace[0]['line'] ) && ! isset( $trace[0]['class'] )
						&& $trace[0]['file'] === $file && (int) $trace[0]['line'] === (int) $line && self::is_internal( $trace[0]['function'] ) ) {
						array_shift( $trace );
					}
					$event                   = $this->builder->from_error( $level, $message, $file, $line, $trace );
					$this->locations[ $key ] = $event['fingerprint'];
					$this->record( $event );
				}
			} catch ( \Throwable $e ) {
				unset( $e ); // Never let monitoring break the page.
			} finally {
				$this->busy = false;
			}
		}

		if ( $this->previous_error_handler ) {
			return false !== call_user_func( $this->previous_error_handler, $level, $message, $file, $line );
		}
		return false;
	}

	/**
	 * PHP exception handler for exceptions nothing caught.
	 *
	 * @param \Throwable $exception Exception.
	 * @return void
	 * @throws \Throwable When no previous handler exists, so PHP and WordPress still report it.
	 */
	public function handle_exception( $exception ) {
		$this->record_exception( $exception );

		$previous                         = $this->previous_exception_handler;
		$this->previous_exception_handler = null; // A previous handler that throws must not loop back here.
		if ( $previous ) {
			call_user_func( $previous, $exception );
			return;
		}
		throw $exception;
	}

	/**
	 * Record an uncaught exception.
	 *
	 * @param \Throwable $exception Exception.
	 * @return void
	 */
	public function record_exception( $exception ) {
		if ( $this->busy ) {
			return;
		}
		$this->busy = true;
		try {
			$this->record( $this->builder->from_throwable( $exception, false ) );
			$this->recorded_uncaught = true;
		} catch ( \Throwable $e ) {
			unset( $e );
		} finally {
			$this->busy = false;
		}
	}

	/**
	 * Record a fatal from WordPress's fatal error handler, which runs before this handler's
	 * shutdown function. Hooked to wp_php_error_message because whatever runs after it (a
	 * wp_die handler that exits, a php-error.php drop-in) can stop later shutdown functions.
	 *
	 * @param string $message Error page message, returned unchanged.
	 * @param array  $error   error_get_last() result.
	 * @return string
	 */
	public function on_wordpress_fatal( $message, $error ) {
		$this->handle_shutdown( is_array( $error ) ? $error : null );
		return $message;
	}

	/**
	 * Shutdown function: record a fatal error, if the request ended with one.
	 *
	 * @param array|null $error error_get_last() result; read automatically when null.
	 * @return void
	 */
	public function handle_shutdown( $error = null ) {
		$this->reserved = null;
		if ( null === $error ) {
			$error = error_get_last();
		}
		if ( ! is_array( $error ) || ! ( (int) $error['type'] & self::FATAL_LEVELS ) || $this->recorded_fatal ) {
			return;
		}
		// WordPress's fatal handler and the shutdown function can both report the same fatal.
		$this->recorded_fatal = true;
		// PHP reports an uncaught exception again as a fatal "Uncaught ..." error.
		if ( $this->recorded_uncaught && 0 === strpos( (string) $error['message'], 'Uncaught ' ) ) {
			return;
		}
		if ( $this->busy ) {
			return;
		}
		$this->busy = true;
		try {
			$this->record( $this->builder->from_fatal( $error ) );
		} catch ( \Throwable $e ) {
			unset( $e );
		} finally {
			$this->busy = false;
		}
	}

	/**
	 * Whether a function is built into PHP.
	 *
	 * @param string $name Function name.
	 * @return bool
	 */
	private static function is_internal( $name ) {
		static $internal = null;
		if ( null === $internal ) {
			$defined  = get_defined_functions();
			$internal = array_flip( $defined['internal'] );
		}
		return isset( $internal[ strtolower( $name ) ] );
	}

	/**
	 * Buffer an event.
	 *
	 * @param array $event Event.
	 * @return void
	 */
	private function record( array $event ) {
		if ( $this->before_record ) {
			call_user_func( $this->before_record, $event );
		}
		$this->buffer->add( $event );
	}
}
