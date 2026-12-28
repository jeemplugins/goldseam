<?php
/**
 * Turns PHP errors, exceptions and fatals into events.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam\Monitor;

defined( 'ABSPATH' ) || exit;

/**
 * Event builder. Frames are ordered innermost first: frame 0 is the line that failed. Function
 * arguments are never read, so values such as passwords passed to a function cannot be stored.
 */
final class Event_Builder {

	const MAX_FRAMES  = 50;
	const MAX_MESSAGE = 1000;
	const MAX_TITLE   = 200;

	/**
	 * Resolver.
	 *
	 * @var Component_Resolver
	 */
	private $resolver;

	/**
	 * Constructor.
	 *
	 * @param Component_Resolver $resolver Resolver.
	 */
	public function __construct( Component_Resolver $resolver ) {
		$this->resolver = $resolver;
	}

	/**
	 * Event for a PHP error.
	 *
	 * @param int    $level   Error level.
	 * @param string $message Message.
	 * @param string $file    File where the error happened.
	 * @param int    $line    Line where the error happened.
	 * @param array  $trace   Backtrace in getTrace() form: entry 0 is the function the error
	 *                        happened in, with the file and line it was called from.
	 * @return array
	 */
	public function from_error( $level, $message, $file, $line, array $trace ) {
		$level = (int) $level;
		return $this->build(
			self::level_name( $level ),
			self::severity( $level ),
			(string) $message,
			$this->frames( (string) $file, (int) $line, $trace ),
			true
		);
	}

	/**
	 * Event for an exception.
	 *
	 * @param \Throwable $e       Exception or error.
	 * @param bool       $handled False when nothing caught it.
	 * @return array
	 */
	public function from_throwable( $e, $handled ) {
		return $this->build(
			Redactor::class_name( get_class( $e ) ),
			$handled ? 'error' : 'fatal',
			(string) $e->getMessage(),
			$this->frames( (string) $e->getFile(), (int) $e->getLine(), $e->getTrace() ),
			(bool) $handled
		);
	}

	/**
	 * Event for a fatal error. PHP gives no backtrace for fatals, only file and line.
	 *
	 * @param array $error From error_get_last().
	 * @return array
	 */
	public function from_fatal( array $error ) {
		$message = (string) $error['message'];
		// Uncaught exceptions arrive as "Uncaught X: message in /path:12\nStack trace: ...".
		$message = (string) preg_replace( '/\s+in\s+\S+:\d+\s*Stack trace:.*$/s', '', $message );
		$message = (string) preg_replace( '/\s*Stack trace:.*$/s', '', $message );

		return $this->build(
			self::level_name( (int) $error['type'] ),
			'fatal',
			$message,
			$this->frames( (string) $error['file'], (int) $error['line'], array() ),
			false
		);
	}

	/**
	 * Messages are stored and shown as plain text. WordPress adds links and HTML entities to
	 * some of its own messages (wp_trigger_error), which would otherwise show as raw markup.
	 * Personal data and credentials in web addresses are removed.
	 *
	 * @param string $message Message.
	 * @return string
	 */
	public static function plain( $message ) {
		$text = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $message ) : strip_tags( $message ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Fallback for when WordPress is not loaded yet.
		return Redactor::message( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * Assemble the event.
	 *
	 * @param string $type    Type.
	 * @param string $level   Severity.
	 * @param string $message Message.
	 * @param array  $frames  Frames.
	 * @param bool   $handled Handled.
	 * @return array
	 */
	private function build( $type, $level, $message, array $frames, $handled ) {
		$message = self::cut( trim( self::plain( $message ) ), self::MAX_MESSAGE );

		$top = $frames[0];
		foreach ( $frames as $frame ) {
			if ( $frame['in_app'] ) {
				$top = $frame;
				break;
			}
		}

		$first_line = strtok( $message, "\n" );
		$culprit    = '' === $top['function'] ? $top['file'] : $top['function'] . ' in ' . $top['file'];

		return array(
			'source'      => 'php',
			'type'        => $type,
			'level'       => $level,
			'message'     => $message,
			'title'       => self::cut( $type . ': ' . ( false === $first_line ? '' : $first_line ), self::MAX_TITLE ),
			'culprit'     => $culprit,
			'component'   => $top['component'],
			'frames'      => $frames,
			'handled'     => $handled,
			'fingerprint' => Fingerprint::compute( $type, $top['component'], $frames, $message ),
		);
	}

	/**
	 * Convert a failing location plus a getTrace()-style backtrace into frames.
	 *
	 * @param string $file  File that failed.
	 * @param int    $line  Line that failed.
	 * @param array  $trace Backtrace.
	 * @return array
	 */
	private function frames( $file, $line, array $trace ) {
		$frames   = array();
		$location = array( $file, $line );

		foreach ( array_merge( $trace, array( array() ) ) as $entry ) {
			if ( count( $frames ) >= self::MAX_FRAMES ) {
				break;
			}
			$function = '';
			if ( isset( $entry['function'] ) ) {
				$function = Redactor::class_name( ( isset( $entry['class'] ) ? $entry['class'] . '::' : '' ) . $entry['function'] );
			}

			if ( '' !== $location[0] ) {
				$component = $this->resolver->resolve( $location[0] );
				$frames[]  = array(
					'file'      => $component['relative'],
					'abs'       => str_replace( '\\', '/', $location[0] ),
					'line'      => (int) $location[1],
					'function'  => $function,
					'component' => $component['id'],
					'in_app'    => $component['in_app'],
				);
			}

			$location = array(
				isset( $entry['file'] ) ? (string) $entry['file'] : '',
				isset( $entry['line'] ) ? (int) $entry['line'] : 0,
			);
		}

		if ( ! $frames ) {
			$frames[] = array(
				'file'      => '',
				'abs'       => '',
				'line'      => 0,
				'function'  => '',
				'component' => 'unknown',
				'in_app'    => false,
			);
		}
		return $frames;
	}

	/**
	 * Name of a PHP error level.
	 *
	 * @param int $level Level.
	 * @return string
	 */
	public static function level_name( $level ) {
		$names = array(
			E_ERROR             => 'E_ERROR',
			E_WARNING           => 'E_WARNING',
			E_PARSE             => 'E_PARSE',
			E_NOTICE            => 'E_NOTICE',
			E_CORE_ERROR        => 'E_CORE_ERROR',
			E_CORE_WARNING      => 'E_CORE_WARNING',
			E_COMPILE_ERROR     => 'E_COMPILE_ERROR',
			E_COMPILE_WARNING   => 'E_COMPILE_WARNING',
			E_USER_ERROR        => 'E_USER_ERROR',
			E_USER_WARNING      => 'E_USER_WARNING',
			E_USER_NOTICE       => 'E_USER_NOTICE',
			E_RECOVERABLE_ERROR => 'E_RECOVERABLE_ERROR',
			E_DEPRECATED        => 'E_DEPRECATED',
			E_USER_DEPRECATED   => 'E_USER_DEPRECATED',
		);
		return isset( $names[ $level ] ) ? $names[ $level ] : 'E_UNKNOWN';
	}

	/**
	 * Severity bucket for a PHP error level.
	 *
	 * @param int $level Level.
	 * @return string fatal, error, warning, notice or deprecated.
	 */
	public static function severity( $level ) {
		if ( $level & ( E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR ) ) {
			return 'fatal';
		}
		if ( $level & ( E_USER_ERROR | E_RECOVERABLE_ERROR ) ) {
			return 'error';
		}
		if ( $level & ( E_WARNING | E_CORE_WARNING | E_COMPILE_WARNING | E_USER_WARNING ) ) {
			return 'warning';
		}
		if ( $level & ( E_DEPRECATED | E_USER_DEPRECATED ) ) {
			return 'deprecated';
		}
		return 'notice';
	}

	/**
	 * Cut a string to a number of characters.
	 *
	 * @param string $text  Text.
	 * @param int    $limit Characters.
	 * @return string
	 */
	private static function cut( $text, $limit ) {
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $limit ) : substr( $text, 0, $limit );
	}
}
