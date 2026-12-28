<?php
/**
 * Lists the active theme's files and works out who owns the theme.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam;

use WP_Theme;

defined( 'ABSPATH' ) || exit;

/**
 * Inventory of scannable files in the active theme and its parent.
 */
final class Theme_Inventory {

	/** Largest file that is scanned, in bytes. */
	const MAX_BYTES = 524288;

	/** Most files a single scan will queue. */
	const MAX_FILES = 3000;

	/**
	 * Folders that hold third-party or generated code.
	 *
	 * @var string[]
	 */
	const SKIP_DIRS = array( '.git', '.svn', '.github', 'node_modules', 'vendor', 'bower_components', '.cache' );

	/**
	 * Scannable file extensions, mapped to a language label.
	 *
	 * @var array<string,string>
	 */
	const LANGS = array(
		'php' => 'PHP',
		'css' => 'CSS',
		'js'  => 'JS',
		'mjs' => 'JS',
	);

	/**
	 * Theme roots to scan: the active theme and, for a child theme, its parent.
	 *
	 * @return array<string,array{dir:string,theme:WP_Theme}> Keyed by root id, "theme" or "parent".
	 */
	public static function roots() {
		$theme = wp_get_theme();
		$roots = array(
			'theme' => array(
				'dir'   => wp_normalize_path( $theme->get_stylesheet_directory() ),
				'theme' => $theme,
			),
		);

		$parent = $theme->parent();
		if ( $parent instanceof WP_Theme ) {
			$roots['parent'] = array(
				'dir'   => wp_normalize_path( $parent->get_stylesheet_directory() ),
				'theme' => $parent,
			);
		}
		return $roots;
	}

	/**
	 * Absolute directory of a root id, or empty string.
	 *
	 * @param string $root Root id.
	 * @return string
	 */
	public static function root_dir( $root ) {
		$roots = self::roots();
		return isset( $roots[ $root ] ) ? $roots[ $root ]['dir'] : '';
	}

	/**
	 * Language label for a path, or empty string if the file is not scanned.
	 *
	 * @param string $path File path.
	 * @return string
	 */
	public static function lang_for( $path ) {
		$ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		return isset( self::LANGS[ $ext ] ) ? self::LANGS[ $ext ] : '';
	}

	/**
	 * Walk the theme roots and sort files into "queue" and "skipped".
	 *
	 * @return array{queue:array<int,array{root:string,path:string,lang:string}>,skipped:array<int,array{root:string,path:string,reason:string}>,truncated:bool}
	 */
	public static function collect() {
		$queue     = array();
		$skipped   = array();
		$truncated = false;

		foreach ( self::roots() as $root => $info ) {
			$base = $info['dir'];
			if ( ! is_dir( $base ) ) {
				continue;
			}

			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveCallbackFilterIterator(
					new \RecursiveDirectoryIterator( $base, \FilesystemIterator::SKIP_DOTS ),
					static function ( \SplFileInfo $item ) {
						if ( $item->isLink() ) {
							return false;
						}
						return ! ( $item->isDir() && in_array( strtolower( $item->getFilename() ), self::SKIP_DIRS, true ) );
					}
				),
				\RecursiveIteratorIterator::LEAVES_ONLY,
				\RecursiveIteratorIterator::CATCH_GET_CHILD // Pass over folders PHP cannot open.
			);

			foreach ( $iterator as $file ) {
				if ( ! $file->isFile() ) {
					continue;
				}

				$abs  = wp_normalize_path( $file->getPathname() );
				$rel  = ltrim( substr( $abs, strlen( $base ) ), '/' );
				$lang = self::lang_for( $rel );
				if ( '' === $lang ) {
					continue;
				}

				$reason = self::skip_reason( $abs, $rel, $file->getSize() );
				if ( '' !== $reason ) {
					$skipped[] = array(
						'root'   => $root,
						'path'   => $rel,
						'reason' => $reason,
					);
					continue;
				}

				if ( count( $queue ) >= self::MAX_FILES ) {
					$truncated = true;
					break 2;
				}

				$queue[] = array(
					'root' => $root,
					'path' => $rel,
					'lang' => $lang,
				);
			}
		}

		usort(
			$queue,
			static function ( $a, $b ) {
				return strcmp( $a['root'] . $a['path'], $b['root'] . $b['path'] );
			}
		);

		return array(
			'queue'     => $queue,
			'skipped'   => $skipped,
			'truncated' => $truncated,
		);
	}

	/**
	 * Why a file is not scanned, or empty string if it should be.
	 *
	 * @param string $abs  Absolute path.
	 * @param string $rel  Path relative to the theme root.
	 * @param int    $size File size in bytes.
	 * @return string
	 */
	private static function skip_reason( $abs, $rel, $size ) {
		if ( preg_match( '/\.min\.(js|css)$/i', $rel ) ) {
			return 'minified';
		}
		if ( $size > self::MAX_BYTES ) {
			return 'too_large';
		}
		if ( ! is_readable( $abs ) ) {
			return 'unreadable';
		}
		if ( 'PHP' !== self::lang_for( $rel ) && self::looks_minified( $abs ) ) {
			return 'minified';
		}
		return '';
	}

	/**
	 * Detect bundled, minified CSS or JS that lacks a .min suffix.
	 *
	 * @param string $abs Absolute path.
	 * @return bool
	 */
	private static function looks_minified( $abs ) {
		$sample = (string) file_get_contents( $abs, false, null, 0, 20000 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local, read-only.
		if ( strlen( $sample ) < 2000 ) {
			return false;
		}
		$lines = substr_count( $sample, "\n" ) + 1;
		return ( strlen( $sample ) / $lines ) > 300;
	}

	/**
	 * Describe a theme's origin. This decides how later fixes must be written.
	 *
	 * @param WP_Theme $theme Theme.
	 * @return array{kind:string,label:string,note:string}
	 */
	public static function ownership( WP_Theme $theme ) {
		$slug   = $theme->get_stylesheet();
		$update = get_site_transient( 'update_themes' );

		$on_org = false;
		if ( is_object( $update ) ) {
			$on_org = isset( $update->response[ $slug ] ) || isset( $update->no_update[ $slug ] );
		}

		$update_uri = trim( (string) $theme->get( 'UpdateURI' ) );
		if ( '' === $update_uri ) {
			$headers    = get_file_data( $theme->get_stylesheet_directory() . '/style.css', array( 'UpdateURI' => 'Update URI' ) );
			$update_uri = trim( (string) $headers['UpdateURI'] );
		}

		if ( $theme->parent() ) {
			return array(
				'kind'  => 'child',
				'label' => __( 'Child theme', 'goldseam' ),
				'note'  => __( 'Your own layer on top of the parent theme. Changes here survive parent theme updates.', 'goldseam' ),
			);
		}

		if ( $on_org && '' === $update_uri ) {
			return array(
				'kind'  => 'directory',
				'label' => __( 'From WordPress.org', 'goldseam' ),
				'note'  => __( 'Updates replace every file. Report problems to the theme author, and keep your own changes in a child theme.', 'goldseam' ),
			);
		}

		if ( '' !== $update_uri && false === stripos( $update_uri, 'wordpress.org' ) ) {
			return array(
				'kind'  => 'commercial',
				'label' => __( 'Updated by its vendor', 'goldseam' ),
				'note'  => __( 'This theme updates from its own server. Updates replace every file, so report problems to the vendor and keep your own changes in a child theme.', 'goldseam' ),
			);
		}

		if ( ! is_object( $update ) ) {
			return array(
				'kind'  => 'unknown',
				'label' => __( 'Origin not checked yet', 'goldseam' ),
				'note'  => __( 'WordPress has not checked for theme updates yet, so Goldseam cannot tell where this theme came from.', 'goldseam' ),
			);
		}

		return array(
			'kind'  => 'custom',
			'label' => __( 'Custom or bought elsewhere', 'goldseam' ),
			'note'  => __( 'Not listed on WordPress.org. If it was built for this site, you own the code. If you bought it, the vendor\'s updates will replace every file.', 'goldseam' ),
		);
	}
}
