<?php
/**
 * Request and environment context attached to events.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam\Monitor;

defined( 'ABSPATH' ) || exit;

/**
 * Context collector. Collected once per request, at shutdown, and only when there is something
 * to record. Personal data is left out by design: no IP address, no user name or email, no
 * query-string or form values. The user is described by role only.
 */
final class Context {

	/** Lines of source kept on each side of a failing line. */
	const SOURCE_LINES = 5;

	/** Frames per event that get source lines. */
	const SOURCE_FRAMES = 5;

	/**
	 * Context for a set of events.
	 *
	 * @param array[] $events Events.
	 * @return array{request:array,env:array,releases:array}
	 */
	public static function collect( array $events ) {
		$releases = array();
		foreach ( $events as $event ) {
			if ( ! isset( $releases[ $event['component'] ] ) ) {
				$releases[ $event['component'] ] = self::release( $event['component'] );
			}
		}

		return array(
			'request'  => self::request(),
			'env'      => self::env(),
			'releases' => $releases,
		);
	}

	/**
	 * What the request was, without values that could identify a person.
	 *
	 * @return array
	 */
	public static function request() {
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only the parsed path and query keys are kept, sanitized below.
		$path   = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$query  = (string) wp_parse_url( $uri, PHP_URL_QUERY );
		$keys   = array();
		$params = array();
		if ( '' !== $query ) {
			parse_str( $query, $params );
			$keys = array_map( 'sanitize_key', array_keys( $params ) );
		}

		$type  = 'front';
		$route = '';
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			$type = 'cli';
		} elseif ( wp_doing_cron() ) {
			$type = 'cron';
		} elseif ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			$type  = 'rest';
			$route = isset( $GLOBALS['wp']->query_vars['rest_route'] ) ? (string) $GLOBALS['wp']->query_vars['rest_route'] : '';
		} elseif ( wp_doing_ajax() ) {
			$type  = 'ajax';
			$route = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, for labelling the event.
		} elseif ( is_admin() ) {
			$type = 'admin';
		}

		$role = '';
		if ( did_action( 'set_current_user' ) && is_user_logged_in() ) {
			$user  = wp_get_current_user();
			$roles = (array) $user->roles;
			$role  = $roles ? (string) reset( $roles ) : 'none';
		}

		return array(
			'method'     => isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '',
			'path'       => substr( sanitize_text_field( $path ), 0, 500 ),
			'query_keys' => array_slice( $keys, 0, 30 ),
			'type'       => $type,
			'route'      => substr( sanitize_text_field( $route ), 0, 191 ),
			'role'       => $role,
		);
	}

	/**
	 * Software environment.
	 *
	 * @return array
	 */
	public static function env() {
		$theme = wp_get_theme();
		return array(
			'php'         => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
			'wordpress'   => get_bloginfo( 'version' ),
			'theme'       => $theme->get_stylesheet() . '@' . $theme->get( 'Version' ),
			'environment' => wp_get_environment_type(),
			'multisite'   => is_multisite(),
		);
	}

	/**
	 * Release tag (slug@version) of a component.
	 *
	 * @param string $component Component id.
	 * @return string
	 */
	public static function release( $component ) {
		list( $type, $slug ) = array_pad( explode( ':', $component, 2 ), 2, '' );

		// Browser reports are anonymous, so the name can be anything a visitor sends. Never build a
		// path or a glob() pattern from one that is not a plain folder name.
		if ( '' !== $slug && ( '' === trim( $slug, '.' ) || preg_match( '#[*?\[\]{}/\\\\\x00-\x1F]#', $slug ) ) ) {
			return $slug;
		}

		if ( 'core' === $component ) {
			return 'wordpress@' . get_bloginfo( 'version' );
		}

		if ( 'theme' === $type && '' !== $slug ) {
			$theme = wp_get_theme( $slug );
			return $theme->exists() ? $slug . '@' . $theme->get( 'Version' ) : $slug;
		}

		$file = '';
		if ( 'plugin' === $type ) {
			$file = self::plugin_main_file( $slug );
		} elseif ( 'mu-plugin' === $type ) {
			$file = WPMU_PLUGIN_DIR . '/' . $slug . '.php';
		}

		if ( '' !== $file && is_readable( $file ) ) {
			$data = get_file_data( $file, array( 'Version' => 'Version' ) );
			return '' !== $data['Version'] ? $slug . '@' . $data['Version'] : $slug;
		}
		return $slug;
	}

	/**
	 * Main file of a plugin folder: the active plugin entry if there is one, otherwise the first
	 * PHP file in the folder with a Plugin Name header.
	 *
	 * @param string $slug Plugin folder or single-file plugin name.
	 * @return string
	 */
	private static function plugin_main_file( $slug ) {
		foreach ( (array) get_option( 'active_plugins', array() ) as $entry ) {
			if ( 0 === strpos( $entry, $slug . '/' ) || $entry === $slug . '.php' ) {
				return WP_PLUGIN_DIR . '/' . $entry;
			}
		}
		if ( is_readable( WP_PLUGIN_DIR . '/' . $slug . '.php' ) ) {
			return WP_PLUGIN_DIR . '/' . $slug . '.php';
		}
		foreach ( (array) glob( WP_PLUGIN_DIR . '/' . $slug . '/*.php' ) as $file ) {
			$data = get_file_data( $file, array( 'Name' => 'Plugin Name' ) );
			if ( '' !== $data['Name'] ) {
				return $file;
			}
		}
		return '';
	}

	/**
	 * Add source lines around the failing line of the top frames, and drop absolute paths.
	 *
	 * @param array $event Event.
	 * @return array
	 */
	public static function add_source( array $event ) {
		$done = 0;
		foreach ( $event['frames'] as $i => $frame ) {
			if ( $done < self::SOURCE_FRAMES && ( $frame['in_app'] || 0 === $i ) && '' !== $frame['abs'] && $frame['line'] > 0 ) {
				$lines = self::lines( $frame['abs'], $frame['line'] );
				if ( $lines ) {
					$event['frames'][ $i ]['context']    = $lines;
					$event['frames'][ $i ]['context_at'] = max( 1, $frame['line'] - self::SOURCE_LINES );
					++$done;
				}
			}
			unset( $event['frames'][ $i ]['abs'] );
		}
		return $event;
	}

	/**
	 * Files whose lines must never be copied into the database: they hold database passwords,
	 * salts and API keys. Errors are still recorded, just without source lines.
	 *
	 * @param string $file Normalised absolute path.
	 * @return bool
	 */
	public static function is_secret_file( $file ) {
		$name = strtolower( basename( (string) $file ) );
		return in_array( $name, array( 'wp-config.php', 'wp-config-local.php', 'wp-config-sample.php', '.env.php', 'local-config.php' ), true )
			|| (bool) preg_match( '/^wp-config[-.]/', $name );
	}

	/**
	 * Lines around a line of a PHP or JS file inside the WordPress install.
	 *
	 * @param string $file File.
	 * @param int    $line Line.
	 * @return string[]
	 */
	private static function lines( $file, $line ) {
		$real = realpath( $file );
		$root = realpath( ABSPATH );
		if ( false === $real || false === $root ) {
			return array();
		}
		$real = wp_normalize_path( $real );
		$root = trailingslashit( wp_normalize_path( $root ) );
		if ( 0 !== strpos( $real, $root ) || ! preg_match( '/\.(php|js|mjs)$/i', $real ) || self::is_secret_file( $real ) || filesize( $real ) > 2097152 ) {
			return array();
		}
		$root_config_paths = array(
			rtrim( $root, '/' ) . '/wp-config.php',
			rtrim( dirname( rtrim( $root, '/' ) ), '/' ) . '/wp-config.php',
		);
		foreach ( $root_config_paths as $config_path ) {
			$config_real = realpath( $config_path );
			if ( false !== $config_real && wp_normalize_path( $config_real ) === $real ) {
				return array();
			}
		}
		$out = array();
		try {
			$spl  = new \SplFileObject( $real );
			$from = max( 1, $line - self::SOURCE_LINES );
			$spl->seek( $from - 1 );
			$last = $line + self::SOURCE_LINES;
			while ( $from <= $last && ! $spl->eof() ) {
				$out[] = substr( Redactor::source_line( rtrim( (string) $spl->current(), "\r\n" ) ), 0, 300 );
				$spl->next();
				++$from;
			}
		} catch ( \Exception $e ) {
			return array();
		}
		return $out;
	}
}
