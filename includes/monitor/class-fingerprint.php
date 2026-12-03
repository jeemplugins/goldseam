<?php
/**
 * Groups errors into issues.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam\Monitor;

defined( 'ABSPATH' ) || exit;

/**
 * Fingerprinting, modelled on Sentry's order of preference: stack trace first (in-app frames
 * only, no line numbers, so the issue survives edits above the failing line), then the
 * normalised message when there is no usable trace (PHP fatals carry only file and line).
 */
final class Fingerprint {

	/** In-app frames that take part in the fingerprint, from the top of the stack. */
	const MAX_FRAMES = 6;

	/**
	 * Replace the parts of a message that vary between occurrences.
	 *
	 * @param string $message Message.
	 * @return string
	 */
	public static function normalize_message( $message ) {
		$patterns = array(
			'/Allowed memory size of \d+ bytes exhausted.*$/s' => 'Allowed memory size exhausted',
			'/"[^"]*"|\'[^\']*\'/'                     => '<s>',
			'#(?:[A-Za-z]:)?(?:[\\\\/][\w.\-@]+){2,}#' => '<path>',
			'/\b0x[0-9a-fA-F]+\b/'                     => '<hex>',
			'/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i' => '<uuid>',
			'/\b\d+(\.\d+)?\b/'                        => '<n>',
		);
		return trim( (string) preg_replace( array_keys( $patterns ), array_values( $patterns ), (string) $message ) );
	}

	/**
	 * Fingerprint for an error.
	 *
	 * @param string $type      Exception class or PHP error level name.
	 * @param string $component Component id, e.g. plugin:woocommerce.
	 * @param array  $frames    Frames with file, function, line, in_app.
	 * @param string $message   Message.
	 * @return string
	 */
	public static function compute( $type, $component, array $frames, $message ) {
		$parts = array();
		foreach ( $frames as $frame ) {
			if ( empty( $frame['in_app'] ) ) {
				continue;
			}
			$function = isset( $frame['function'] ) ? (string) $frame['function'] : '';
			// PHP 8.4 names closures after their file and line; keep only "{closure}".
			$function = (string) preg_replace( '/^\{closure[^}]*\}$/', '{closure}', $function );
			$parts[]  = ( isset( $frame['file'] ) ? $frame['file'] : '' ) . ':' . $function;
			if ( count( $parts ) >= self::MAX_FRAMES ) {
				break;
			}
		}

		$basis = $parts ? implode( '|', $parts ) : self::normalize_message( $message );
		return sha1( $type . "\n" . $component . "\n" . $basis );
	}
}
