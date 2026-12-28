<?php
/**
 * Turns browser error reports into events.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam\Monitor;

defined( 'ABSPATH' ) || exit;

/**
 * Browser event factory.
 *
 * The browser script sends only the raw error type, message, stack string and page URL. All
 * parsing happens here, so the script stays tiny. Script URLs under wp-content are mapped back to
 * files, which lets a JavaScript error be blamed on the plugin or theme that shipped the script.
 */
final class Browser_Event {

	const MAX_FRAMES  = 50;
	const MAX_MESSAGE = 1000;
	const MAX_TYPE    = 64;
	const MAX_STACK   = 16000;
	const MAX_LINE    = 2000;
	const MAX_FILE    = 300;
	const MAX_AGENT   = 512;

	/**
	 * Resolver.
	 *
	 * @var Component_Resolver
	 */
	private $resolver;

	/**
	 * Content URL without trailing slash, scheme dropped.
	 *
	 * @var string
	 */
	private $content_url;

	/**
	 * Content directory without trailing slash.
	 *
	 * @var string
	 */
	private $content_dir;

	/**
	 * Site host.
	 *
	 * @var string
	 */
	private $host;

	/**
	 * Constructor.
	 *
	 * @param Component_Resolver $resolver    Resolver.
	 * @param string             $content_url content_url().
	 * @param string             $content_dir WP_CONTENT_DIR.
	 * @param string             $home_url    home_url().
	 */
	public function __construct( Component_Resolver $resolver, $content_url, $content_dir, $home_url ) {
		$this->resolver    = $resolver;
		$this->content_url = self::strip_scheme( rtrim( $content_url, '/' ) );
		$this->content_dir = rtrim( str_replace( '\\', '/', $content_dir ), '/' );
		$this->host        = strtolower( (string) self::url_part( $home_url, PHP_URL_HOST ) );
	}

	/**
	 * Event for a report, or null when the report carries nothing usable.
	 *
	 * @param array  $payload    type, message, stack, page.
	 * @param string $user_agent User-Agent header.
	 * @return array|null
	 */
	public function from_payload( array $payload, $user_agent ) {
		$message = isset( $payload['message'] ) && is_string( $payload['message'] ) ? trim( $payload['message'] ) : '';
		$stack   = isset( $payload['stack'] ) && is_string( $payload['stack'] ) ? $payload['stack'] : '';
		$type    = isset( $payload['type'] ) && is_string( $payload['type'] ) ? $payload['type'] : 'Error';
		$type    = substr( (string) preg_replace( '/[^\w.$]/', '', $type ), 0, self::MAX_TYPE );
		$type    = '' === $type ? 'Error' : $type;

		// Errors in scripts from other origins without CORS headers arrive with no details at all.
		if ( '' === $message || ( 'Script error.' === $message && '' === trim( $stack ) ) ) {
			return null;
		}
		$message = self::cut( Redactor::message( self::cut( $message, self::MAX_MESSAGE ) ), self::MAX_MESSAGE );

		$frames = $this->frames( $stack );
		if ( ! $frames ) {
			$frames[] = array(
				'file'      => '',
				'abs'       => '',
				'line'      => 0,
				'col'       => 0,
				'function'  => '',
				'component' => 'page',
				'in_app'    => false,
			);
		}

		$top = $frames[0];
		foreach ( $frames as $frame ) {
			if ( $frame['in_app'] ) {
				$top = $frame;
				break;
			}
		}

		$page = isset( $payload['page'] ) && is_string( $payload['page'] ) ? $payload['page'] : '';

		return array(
			'source'      => 'js',
			'type'        => $type,
			'level'       => 'error',
			'message'     => $message,
			'title'       => self::cut( $type . ': ' . strtok( $message, "\n" ), 200 ),
			'culprit'     => '' === $top['function'] ? $top['file'] : $top['function'] . ' in ' . $top['file'],
			'component'   => $top['component'],
			'frames'      => $frames,
			'handled'     => false,
			'fingerprint' => Fingerprint::compute( 'js:' . $type, $top['component'], $frames, $message ),
			'page'        => self::page( $page ),
			'browser'     => self::parse_user_agent( (string) $user_agent ),
		);
	}

	/**
	 * Parse a stack string (Chrome/Edge "at fn (url:line:col)", Firefox/Safari "fn@url:line:col").
	 *
	 * @param string $stack Stack.
	 * @return array[]
	 */
	private function frames( $stack ) {
		$frames = array();
		foreach ( preg_split( '/\r\n|\r|\n/', substr( $stack, 0, self::MAX_STACK ) ) as $line ) {
			if ( strlen( $line ) > self::MAX_LINE ) {
				continue; // No real frame is this long, and matching one is slow.
			}
			if ( count( $frames ) >= self::MAX_FRAMES ) {
				break;
			}
			if ( preg_match( '/^\s*at\s+(?:(.+?)\s+\()?(\S+?):(\d+):(\d+)\)?\s*$/', $line, $m ) ) {
				$frames[] = $this->frame( isset( $m[1] ) ? $m[1] : '', $m[2], (int) $m[3], (int) $m[4] );
			} elseif ( preg_match( '/^\s*([^@\s]*)@(\S+?):(\d+):(\d+)\s*$/', $line, $m ) ) {
				$frames[] = $this->frame( $m[1], $m[2], (int) $m[3], (int) $m[4] );
			}
		}
		return $frames;
	}

	/**
	 * One frame, with the script URL mapped to a component.
	 *
	 * @param string $name  Function name.
	 * @param string $url      Script URL.
	 * @param int    $line     Line.
	 * @param int    $col      Column.
	 * @return array
	 */
	private function frame( $name, $url, $line, $col ) {
		$url  = (string) preg_replace( '/[?#].*$/', '', $url );
		$bare = self::strip_scheme( $url );
		$host = strtolower( (string) self::url_part( $url, PHP_URL_HOST ) );
		$abs  = '';
		$name = self::cut( (string) $name, 191 );

		if ( '' !== $this->content_url && 0 === strpos( $bare, $this->content_url . '/' ) ) {
			$rest                  = substr( $bare, strlen( $this->content_url ) );
			$candidate             = $this->content_dir . $rest;
			$decoded               = rawurldecode( $rest );
			$attribution_candidate = $this->content_dir . ( ! preg_match( '#[\\\\\x00-\x1F\x7F]|%#', $decoded ) ? $decoded : $rest );
			$attribution_safe      = self::is_safe_attribution_path( $rest, $decoded );
			$component             = $this->resolver->resolve( $attribution_safe ? $attribution_candidate : $candidate );
			$file                  = $component['relative'];
			$id                    = $component['id'];
			$in_app                = $component['in_app'];
			// The report comes from an anonymous visitor, so the URL is untrusted. Source lines
			// are later read from $abs: only allow a plain path to a script file, never one with
			// dot segments ("/../wp-config.php") or encoded characters that could leave the folder.
			if ( self::is_safe_script_path( $rest ) ) {
				$abs = $candidate;
			}
			if ( ! $attribution_safe ) {
				$in_app = false;
			}
		} elseif ( '' !== $host && $host === $this->host ) {
			$path   = (string) self::url_part( $url, PHP_URL_PATH );
			$core   = (bool) preg_match( '#/wp-(includes|admin)/#', $path );
			$file   = $core ? ltrim( (string) preg_replace( '#^.*?/(wp-(?:includes|admin)/)#', '$1', $path ), '/' ) : ltrim( $path, '/' );
			$id     = $core ? 'core' : 'page';
			$in_app = ! $core;
		} else {
			$file   = self::cut( (string) preg_replace( '#^[a-z]+://#i', '', $url ), 191 );
			$id     = 'external';
			$in_app = false;
		}

		return array(
			'file'      => self::cut( $file, self::MAX_FILE ),
			'abs'       => $abs,
			'line'      => $line,
			'col'       => $col,
			'function'  => $name,
			'component' => $id,
			'in_app'    => $in_app,
		);
	}

	/**
	 * Whether a path under wp-content, taken from a browser report, may be used to read source
	 * lines: a .js or .mjs file, no dot segments, no percent-encoding, no backslashes or NUL.
	 *
	 * @param string $path Path below the content URL, starting with "/".
	 * @return bool
	 */
	private static function is_safe_script_path( $path ) {
		return (bool) preg_match( '#^(/[A-Za-z0-9_@+~-][A-Za-z0-9_@+~.-]*)+\.m?js$#i', $path )
			&& ! preg_match( '#(^|/)\.\.?(/|$)#', $path );
	}

	/**
	 * Whether a frame under wp-content is safe to use for component attribution.
	 *
	 * Attribution may retain normal encoded filenames and PHP endpoints, but it must still
	 * reject traversal, backslashes and control characters.
	 *
	 * @param string $raw     Raw path below the content URL.
	 * @param string $decoded Decoded path below the content URL.
	 * @return bool
	 */
	private static function is_safe_attribution_path( $raw, $decoded ) {
		if ( '' === $raw || preg_match( '#[\\\\\x00-\x1F\x7F]#', $raw ) || preg_match( '#(^|/)\.\.?(/|$)#', $raw ) ) {
			return false;
		}
		if ( preg_match( '#(^|/)\.\.?(/|$)#', $decoded ) || preg_match( '#[\\\\\x00-\x1F\x7F]#', $decoded ) ) {
			return false;
		}
		if ( preg_match( '#%(?![0-9A-Fa-f]{2})#', $raw ) ) {
			return false;
		}
		if ( preg_match( '#%(?:2f|5c|00)#i', $raw ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Page path and query keys. Query values are dropped: they can hold emails or tokens.
	 *
	 * @param string $url Page URL.
	 * @return array{path:string,query_keys:string[]}
	 */
	private static function page( $url ) {
		$path  = (string) self::url_part( $url, PHP_URL_PATH );
		$query = (string) self::url_part( $url, PHP_URL_QUERY );
		$keys  = array();
		foreach ( explode( '&', $query ) as $pair ) {
			$key = strtolower( (string) preg_replace( '/[^A-Za-z0-9_\-\[\]]/', '', urldecode( (string) strtok( $pair, '=' ) ) ) );
			if ( '' !== $key ) {
				$keys[] = $key;
			}
		}
		return array(
			'path'       => self::cut( '' === $path ? '/' : $path, 500 ),
			'query_keys' => array_slice( array_values( array_unique( $keys ) ), 0, 30 ),
		);
	}

	/**
	 * Browser, operating system and device class from a User-Agent string.
	 *
	 * @param string $ua User-Agent.
	 * @return array{browser:string,os:string,device:string}
	 */
	public static function parse_user_agent( $ua ) {
		$ua       = substr( (string) $ua, 0, self::MAX_AGENT );
		$browsers = array(
			'Edge'             => '/Edg(?:e|A|iOS)?\/(\d+)/',
			'Samsung Internet' => '/SamsungBrowser\/(\d+)/',
			'Opera'            => '/(?:OPR|Opera)\/(\d+)/',
			'Firefox'          => '/(?:Firefox|FxiOS)\/(\d+)/',
			'Chrome'           => '/(?:Chrome|CriOS)\/(\d+)/',
			'Safari'           => '/Version\/(\d+)(?:[.\d]*)\s.*Safari\//',
		);
		$browser  = 'Other';
		foreach ( $browsers as $name => $pattern ) {
			if ( preg_match( $pattern, $ua, $m ) ) {
				$browser = $name . ' ' . $m[1];
				break;
			}
		}

		$os = 'Other';
		if ( preg_match( '/iPhone|iPad|iPod/', $ua ) ) {
			$os = 'iOS';
		} elseif ( false !== strpos( $ua, 'Android' ) ) {
			$os = 'Android';
		} elseif ( false !== strpos( $ua, 'Windows' ) ) {
			$os = 'Windows';
		} elseif ( false !== strpos( $ua, 'CrOS' ) ) {
			$os = 'ChromeOS';
		} elseif ( false !== strpos( $ua, 'Mac OS X' ) ) {
			$os = 'macOS';
		} elseif ( false !== strpos( $ua, 'Linux' ) ) {
			$os = 'Linux';
		}

		if ( preg_match( '/iPad|Tablet/', $ua ) || ( 'Android' === $os && false === strpos( $ua, 'Mobile' ) ) ) {
			$device = 'tablet';
		} elseif ( preg_match( '/Mobile|iPhone|iPod/', $ua ) ) {
			$device = 'mobile';
		} else {
			$device = 'desktop';
		}

		return array(
			'browser' => $browser,
			'os'      => $os,
			'device'  => $device,
		);
	}

	/**
	 * Cut to a number of characters, never through the middle of one.
	 *
	 * @param string $text  Text.
	 * @param int    $limit Characters.
	 * @return string
	 */
	private static function cut( $text, $limit ) {
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $limit, 'UTF-8' ) : substr( $text, 0, $limit );
	}

	/**
	 * URL without its scheme, lowercased host kept as is.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function strip_scheme( $url ) {
		return (string) preg_replace( '#^[a-z]+:#i', '', $url );
	}

	/**
	 * One part of a URL.
	 *
	 * @param string $url       URL.
	 * @param int    $component PHP_URL_* constant.
	 * @return mixed
	 */
	private static function url_part( $url, $component ) {
		return function_exists( 'wp_parse_url' ) ? wp_parse_url( $url, $component ) : parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Fallback for unit tests without WordPress.
	}
}
