<?php
/**
 * Works out which plugin, theme or core file an error belongs to.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam\Monitor;

defined( 'ABSPATH' ) || exit;

/**
 * Component resolver. The component (a plugin, a theme, core) is the most useful thing to tell
 * a WordPress site owner about an error, because it says who can fix it.
 */
final class Component_Resolver {

	/**
	 * Normalised directories, each with a trailing slash.
	 *
	 * @var array{abspath:string,content:string,plugins:string,mu_plugins:string,themes:string[],self:string}
	 */
	private $dirs;

	/**
	 * Constructor.
	 *
	 * @param array $dirs abspath, content, plugins, mu_plugins, themes (list) and self.
	 */
	public function __construct( array $dirs ) {
		$this->dirs = array(
			'abspath'    => self::dir( $dirs['abspath'] ),
			'content'    => self::dir( $dirs['content'] ),
			'plugins'    => self::dir( $dirs['plugins'] ),
			'mu_plugins' => self::dir( $dirs['mu_plugins'] ),
			'themes'     => array_map( array( __CLASS__, 'dir' ), (array) $dirs['themes'] ),
			'self'       => self::dir( $dirs['self'] ),
		);
	}

	/**
	 * Resolver for the running WordPress install.
	 *
	 * @return self
	 */
	public static function for_wordpress() {
		$themes = array( defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR . '/themes' : ABSPATH . 'wp-content/themes' );
		if ( ! empty( $GLOBALS['wp_theme_directories'] ) ) {
			$themes = array_merge( $themes, (array) $GLOBALS['wp_theme_directories'] );
		}
		$content = defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : ABSPATH . 'wp-content';
		return new self(
			array(
				'abspath'    => ABSPATH,
				'content'    => $content,
				'plugins'    => defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : $content . '/plugins',
				'mu_plugins' => defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : $content . '/mu-plugins',
				'themes'     => array_unique( $themes ),
				'self'       => dirname( __DIR__, 2 ),
			)
		);
	}

	/**
	 * Component for a file.
	 *
	 * @param string $file Absolute path.
	 * @return array{id:string,type:string,slug:string,relative:string,in_app:bool}
	 */
	public function resolve( $file ) {
		$file = self::path( $file );

		if ( 0 === strpos( $file, $this->dirs['self'] ) ) {
			return self::make( 'plugin', basename( $this->dirs['self'] ), substr( $file, strlen( $this->dirs['self'] ) ), false );
		}

		foreach ( array(
			'plugin'    => $this->dirs['plugins'],
			'mu-plugin' => $this->dirs['mu_plugins'],
		) as $type => $base ) {
			if ( 0 === strpos( $file, $base ) ) {
				$rest = substr( $file, strlen( $base ) );
				$cut  = strpos( $rest, '/' );
				if ( false === $cut ) {
					return self::make( $type, preg_replace( '/\.php$/', '', $rest ), $rest, true );
				}
				return self::make( $type, substr( $rest, 0, $cut ), substr( $rest, $cut + 1 ), true );
			}
		}

		foreach ( $this->dirs['themes'] as $base ) {
			if ( 0 === strpos( $file, $base ) ) {
				$rest = substr( $file, strlen( $base ) );
				$cut  = strpos( $rest, '/' );
				if ( false !== $cut ) {
					return self::make( 'theme', substr( $rest, 0, $cut ), substr( $rest, $cut + 1 ), true );
				}
			}
		}

		if ( 0 === strpos( $file, $this->dirs['content'] ) ) {
			$rest = substr( $file, strlen( $this->dirs['content'] ) );
			if ( false === strpos( $rest, '/' ) ) {
				return self::make( 'dropin', $rest, $rest, true );
			}
		}

		if ( 0 === strpos( $file, $this->dirs['abspath'] ) ) {
			$c         = self::make( 'core', '', substr( $file, strlen( $this->dirs['abspath'] ) ), false );
			$c['id']   = 'core';
			$c['slug'] = 'wordpress'; // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- A lowercase identifier, not prose.
			return $c;
		}

		$c       = self::make( 'unknown', '', basename( $file ), false );
		$c['id'] = 'unknown';
		return $c;
	}

	/**
	 * Build a component record.
	 *
	 * @param string $type     Type.
	 * @param string $slug     Slug.
	 * @param string $relative Path inside the component.
	 * @param bool   $in_app   Whether the file is the component's own code.
	 * @return array
	 */
	private static function make( $type, $slug, $relative, $in_app ) {
		$relative = ltrim( $relative, '/' );
		if ( $in_app && preg_match( '#(^|/)(vendor|node_modules)/#', $relative ) ) {
			$in_app = false;
		}
		return array(
			'id'       => $type . ':' . $slug,
			'type'     => $type,
			'slug'     => $slug,
			'relative' => $relative,
			'in_app'   => $in_app,
		);
	}

	/**
	 * Forward slashes.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	private static function path( $path ) {
		return str_replace( '\\', '/', (string) $path );
	}

	/**
	 * Forward slashes and exactly one trailing slash.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	private static function dir( $path ) {
		return rtrim( self::path( $path ), '/' ) . '/';
	}
}
