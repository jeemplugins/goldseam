<?php
/**
 * Removes personal data and credentials from text before it is stored.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam\Monitor;

defined( 'ABSPATH' ) || exit;

/**
 * Redactor. Error messages often quote the web address or value that failed, and source lines
 * can hold hard-coded keys. Neither should be copied into the database. This works on patterns,
 * so it lowers the risk; it cannot recognise every secret.
 */
final class Redactor {

	const MASK = '[hidden]';

	/**
	 * Clean an error message: values in query strings, names and passwords in web addresses, and
	 * email addresses.
	 *
	 * @param string $message Message.
	 * @return string
	 */
	public static function message( $message ) {
		$clean = preg_replace(
			array(
				'#(://)[^/\s@:]+(?::[^/\s@]*)?@#',
				'/([?&][\w.\-\[\]%]+=)[^&\s"\'<>)\#]+/',
				'/[A-Z0-9._%+\-]+@[A-Z0-9\-]+(?:\.[A-Z0-9\-]+)*\.[A-Z]{2,}/i',
			),
			array( '$1' . self::MASK . '@', '$1' . self::MASK, '[email]' ),
			(string) $message
		);
		return null === $clean ? '' : $clean;
	}

	/**
	 * Clean a source line: quoted text given to a name such as password, secret, token or api_key.
	 *
	 * @param string $line Line of PHP or JavaScript.
	 * @return string
	 */
	public static function source_line( $line ) {
		$clean = preg_replace(
			'/((?:passw(?:or)?d|passphrase|secret|token|salt|credential|(?:api|auth|access|private|license|licence)[_\-]?key)\w*[\'"\]]*\s*(?:=>|={1,3}|,|:)\s*)([\'"])(?:\\\\.|(?!\2).)*\2/i',
			'$1$2' . self::MASK . '$2',
			(string) $line
		);
		return null === $clean ? '' : $clean;
	}

	/**
	 * Name of an anonymous class or its method without the file path and counter PHP adds to it.
	 * The counter can differ between requests, which would split one error into many issues.
	 *
	 * @param string $name Class or function name.
	 * @return string
	 */
	public static function class_name( $name ) {
		return (string) preg_replace( '/@anonymous\x00.*?\$[0-9a-f]+/s', '@anonymous', (string) $name );
	}
}
