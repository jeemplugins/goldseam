<?php
/**
 * PHP syntax check with PHP-Parser, so no `php -l` shell call is needed.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam\Engines;

use Jeem\Goldseam\File_Context;

defined( 'ABSPATH' ) || exit;

/**
 * Reports parse errors for the PHP version the server runs.
 */
final class Php_Syntax_Engine implements Engine {

	/**
	 * {@inheritDoc}
	 */
	public function id() {
		return 'php-parser';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $lang Language.
	 */
	public function supports( $lang ) {
		return 'PHP' === $lang;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param File_Context $file File.
	 */
	public function scan( File_Context $file ) {
		$out = array();
		foreach ( $file->php_errors() as $error ) {
			$out[] = array(
				'line'    => max( 1, (int) $error->getStartLine() ),
				'col'     => 0,
				'rule'    => 'Goldseam.PHP.SyntaxError',
				'message' => sprintf(
					/* translators: 1: parser message, 2: PHP version. */
					__( '%1$s (checked against PHP %2$s)', 'goldseam' ),
					$error->getRawMessage(),
					PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION
				),
				'type'    => 'error',
				'fixable' => false,
			);
		}
		return $out;
	}
}
