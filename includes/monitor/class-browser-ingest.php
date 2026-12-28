<?php
/**
 * Public endpoint that receives browser error reports.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam\Monitor;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Browser ingest endpoint: POST /wp-json/goldseam/v1/browser.
 *
 * It has to accept requests from logged-out visitors, and pages are often served from a page
 * cache, so a nonce cannot protect it. Instead:
 * - only reports whose Origin (or Referer) is this site are accepted;
 * - the body is capped at 64 KB and at 10 reports;
 * - each visitor gets VISITOR_LIMIT reports a minute, keyed by a salted hash of the IP address
 *   that rotates every hour (the address itself is never stored);
 *   an IPv6 visitor counts as one /64 network, because one device can use any address in it;
 * - all browser reports together have their own site-wide limit, separate from PHP errors, and
 *   at most Issue_Store::MAX_BROWSER_ISSUES different browser issues are kept.
 */
final class Browser_Ingest {

	const ROUTE         = 'browser';
	const MAX_BYTES     = 65536;
	const MAX_REPORTS   = 10;
	const VISITOR_LIMIT = 20;

	/**
	 * Register the route.
	 *
	 * @return void
	 */
	public static function register() {
		register_rest_route(
			'goldseam/v1',
			'/' . self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => '__return_true', // Public by design; see the class comment for the protections.
			)
		);
	}

	/**
	 * Handle a report.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle( WP_REST_Request $request ) {
		$settings = Settings::get();
		if ( empty( $settings['browser_errors'] ) ) {
			return new WP_Error( 'rest_no_route', __( 'Browser error reporting is switched off.', 'goldseam' ), array( 'status' => 404 ) );
		}

		if ( ! self::same_site( $request ) ) {
			return new WP_Error( 'goldseam_origin', __( 'Reports are accepted only from this site.', 'goldseam' ), array( 'status' => 403 ) );
		}

		$body = (string) $request->get_body();
		if ( strlen( $body ) > self::MAX_BYTES ) {
			return new WP_Error( 'goldseam_too_large', __( 'Report too large.', 'goldseam' ), array( 'status' => 413 ) );
		}

		$data = json_decode( $body, true );
		if ( ! is_array( $data ) || ! isset( $data['reports'] ) || ! is_array( $data['reports'] ) ) {
			return new WP_Error( 'goldseam_bad_report', __( 'Malformed report.', 'goldseam' ), array( 'status' => 400 ) );
		}
		$reports = array_slice( array_values( array_filter( $data['reports'], 'is_array' ) ), 0, self::MAX_REPORTS );

		$granted = self::visitor_limiter( $request )->take( count( $reports ) );
		if ( 0 === $granted ) {
			return new WP_Error( 'goldseam_rate', __( 'Too many reports.', 'goldseam' ), array( 'status' => 429 ) );
		}

		$factory = new Browser_Event(
			Component_Resolver::for_wordpress(),
			content_url(),
			WP_CONTENT_DIR,
			home_url()
		);
		$buffer  = new Event_Buffer();
		foreach ( array_slice( $reports, 0, $granted ) as $report ) {
			$event = $factory->from_payload( $report, (string) $request->get_header( 'user-agent' ) );
			if ( $event ) {
				$buffer->add( $event );
			}
		}

		$stored = Monitor::persist( $buffer->drain(), true );
		return new WP_REST_Response( array( 'accepted' => $stored ), 202 );
	}

	/**
	 * Whether the request comes from a page on this site.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool
	 */
	private static function same_site( WP_REST_Request $request ) {
		$source = (string) $request->get_header( 'origin' );
		if ( '' === $source || 'null' === $source ) {
			$source = (string) $request->get_header( 'referer' );
		}
		$host = strtolower( (string) wp_parse_url( $source, PHP_URL_HOST ) );
		// The admin area can live at a different address (WP_SITEURL) from the site itself.
		foreach ( array( home_url(), site_url() ) as $own ) {
			if ( '' !== $host && strtolower( (string) wp_parse_url( $own, PHP_URL_HOST ) ) === $host ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The part of an address that identifies one visitor: all of an IPv4 address, or the first
	 * 64 bits of an IPv6 address.
	 *
	 * @param string $ip Address.
	 * @return string
	 */
	private static function network( $ip ) {
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return $ip;
		}
		$packed = (string) inet_pton( $ip );
		if ( 0 === strpos( $packed, str_repeat( "\0", 10 ) . "\xFF\xFF" ) ) {
			return (string) inet_ntop( substr( $packed, 12 ) ); // IPv4 written as IPv6.
		}
		return bin2hex( substr( $packed, 0, 8 ) );
	}

	/**
	 * Rate limiter for this visitor.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return Rate_Limiter
	 */
	private static function visitor_limiter( WP_REST_Request $request ) {
		unset( $request );
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$key = 'goldseam_visitor_' . substr( hash_hmac( 'sha256', self::network( $ip ) . gmdate( 'YmdH' ), wp_salt( 'nonce' ) ), 0, 24 );

		return new Rate_Limiter(
			self::VISITOR_LIMIT,
			static function () use ( $key ) {
				return get_transient( $key );
			},
			static function ( $name, $value ) use ( $key ) {
				set_transient( $key, $value, 2 * MINUTE_IN_SECONDS );
			},
			'time'
		);
	}
}
