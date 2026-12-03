<?php
/**
 * Confines every file read to the active theme's folders.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam;

defined( 'ABSPATH' ) || exit;

/**
 * Path confinement. A path from a request is only ever resolved against a known theme root,
 * checked with realpath(), and limited to the extensions the scanner reads.
 */
final class File_Guard {

	/**
	 * Resolve a root id and a relative path to a readable file inside that root.
	 *
	 * @param string $root Root id, "theme" or "parent".
	 * @param string $path Path relative to the root.
	 * @return string Absolute path, or empty string if the path is not allowed.
	 */
	public static function resolve( $root, $path ) {
		$base = Theme_Inventory::root_dir( $root );
		if ( '' === $base || '' === $path ) {
			return '';
		}

		$path = wp_normalize_path( $path );
		if ( false !== strpos( $path, "\0" ) || 0 === strpos( $path, '/' ) || preg_match( '#(^|/)\.\.(/|$)#', $path ) ) {
			return '';
		}
		if ( '' === Theme_Inventory::lang_for( $path ) ) {
			return '';
		}

		$real_base = realpath( $base );
		$real_file = realpath( $base . '/' . $path );
		if ( false === $real_base || false === $real_file || ! is_file( $real_file ) ) {
			return '';
		}

		$real_base = trailingslashit( wp_normalize_path( $real_base ) );
		$real_file = wp_normalize_path( $real_file );
		if ( 0 !== strpos( $real_file, $real_base ) ) {
			return '';
		}
		return $real_file;
	}
}
