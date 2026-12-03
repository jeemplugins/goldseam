<?php
/**
 * Loads the bundled analysis libraries, only when a scan runs.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Lazy loader for PHP_CodeSniffer, WordPressCS, PHP-Parser, PHP-CSS-Parser and Peast.
 *
 * The libraries are not autoloaded on normal page loads. Another plugin (Plugin Check, for
 * example) may bundle a different version of the same library. Loading ours only inside scan
 * requests, with Composer's autoloader prepended, keeps the two from colliding. If a different
 * copy of a class has already been loaded in this request, the scan stops with a clear message
 * rather than running against the wrong version.
 */
final class Libraries {

	/**
	 * Classes that must come from our own vendor folder.
	 *
	 * @var string[]
	 */
	const OWNED_CLASSES = array(
		'PHP_CodeSniffer\\Config',
		'PhpParser\\ParserFactory',
		'Sabberworm\\CSS\\Parser',
		'Peast\\Peast',
	);

	/**
	 * PHP extensions the libraries need.
	 *
	 * @var string[]
	 */
	const EXTENSIONS = array( 'tokenizer', 'simplexml', 'xmlwriter', 'libxml', 'json', 'mbstring', 'iconv' );

	/**
	 * Result of the first load attempt in this request.
	 *
	 * @var true|WP_Error|null
	 */
	private static $state = null;

	/**
	 * Absolute path of the bundled vendor folder.
	 *
	 * @return string
	 */
	public static function vendor_dir() {
		return GOLDSEAM_DIR . 'vendor';
	}

	/**
	 * Load the libraries once per request.
	 *
	 * @return true|WP_Error
	 */
	public static function load() {
		if ( null !== self::$state ) {
			return self::$state;
		}

		$missing = self::missing_extensions();
		if ( $missing ) {
			self::$state = new WP_Error(
				'goldseam_missing_extensions',
				sprintf(
					/* translators: %s: comma-separated PHP extension names. */
					__( 'Your server is missing PHP extensions the scanner needs: %s. Ask your host to enable them.', 'goldseam' ),
					implode( ', ', $missing )
				)
			);
			return self::$state;
		}

		$conflict = self::foreign_class();
		if ( $conflict ) {
			self::$state = $conflict;
			return self::$state;
		}

		$vendor = self::vendor_dir();
		if ( ! is_readable( $vendor . '/autoload.php' ) ) {
			self::$state = new WP_Error( 'goldseam_no_vendor', __( 'The scanner libraries are missing from the plugin folder. Reinstall Goldseam.', 'goldseam' ) );
			return self::$state;
		}

		// Composer prepends its loader, so our copies win over any other plugin's during the scan.
		require_once $vendor . '/autoload.php';
		require_once $vendor . '/squizlabs/php_codesniffer/autoload.php';

		// Both libraries backfill token constants from newer PHP versions. PHP-Parser insists on
		// integer IDs and throws if it finds PHPCS's string placeholders; PHPCS only defines the
		// ones that are still missing. So PHP-Parser's lexer must load first, then PHPCS's token
		// file (which the PHPCS command-line runner normally loads, but an in-process run does not).
		class_exists( 'PhpParser\\Lexer' );
		class_exists( 'PHP_CodeSniffer\\Util\\Tokens' );

		self::$state = true;
		return self::$state;
	}

	/**
	 * PHP extensions that are not loaded.
	 *
	 * @return string[]
	 */
	public static function missing_extensions() {
		return array_values(
			array_filter(
				self::EXTENSIONS,
				static function ( $ext ) {
					return ! extension_loaded( $ext );
				}
			)
		);
	}

	/**
	 * Detect a library class already loaded from outside our vendor folder.
	 *
	 * @return WP_Error|null
	 */
	private static function foreign_class() {
		$vendor = wp_normalize_path( self::vendor_dir() );
		foreach ( self::OWNED_CLASSES as $class_name ) {
			if ( ! class_exists( $class_name, false ) ) {
				continue;
			}
			$file = wp_normalize_path( (string) ( new \ReflectionClass( $class_name ) )->getFileName() );
			if ( 0 !== strpos( $file, $vendor ) ) {
				return new WP_Error(
					'goldseam_library_conflict',
					sprintf(
						/* translators: 1: PHP class name, 2: file path. */
						__( 'Another plugin already loaded its own copy of %1$s (from %2$s), so the scan cannot run safely in this request. Try again, or deactivate the other code-checking plugin while you scan.', 'goldseam' ),
						$class_name,
						$file
					)
				);
			}
		}
		return null;
	}

	/**
	 * Versions of the bundled libraries, read from Composer's install record.
	 *
	 * @return array<string,string>
	 */
	public static function versions() {
		static $versions = null;
		if ( null !== $versions ) {
			return $versions;
		}

		$versions = array();
		$file     = self::vendor_dir() . '/composer/installed.php';
		if ( ! is_readable( $file ) ) {
			return $versions;
		}

		$installed = include $file;
		$wanted    = array(
			'squizlabs/php_codesniffer' => 'PHP_CodeSniffer',
			'wp-coding-standards/wpcs'  => 'WordPress Coding Standards',
			'nikic/php-parser'          => 'PHP-Parser',
			'sabberworm/php-css-parser' => 'PHP-CSS-Parser',
			'mck89/peast'               => 'Peast',
		);
		foreach ( $wanted as $package => $label ) {
			if ( isset( $installed['versions'][ $package ]['pretty_version'] ) ) {
				$versions[ $label ] = ltrim( $installed['versions'][ $package ]['pretty_version'], 'v' );
			}
		}
		return $versions;
	}
}
