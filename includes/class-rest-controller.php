<?php
/**
 * REST routes used by the admin screen.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam;

use WP_Error;
use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Routes under goldseam/v1. Every route requires the scanner capability, and requests from
 * the admin screen carry the standard wp_rest nonce, which protects them from CSRF.
 */
final class Rest_Controller {

	const NS = 'goldseam/v1';

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public static function register() {
		$auth = array( Plugin::class, 'user_can' );
		$id   = array(
			'id' => array(
				'type'     => 'integer',
				'minimum'  => 1,
				'required' => true,
			),
		);

		register_rest_route(
			self::NS,
			'/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'status' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			self::NS,
			'/scans',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'start' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			self::NS,
			'/scans/(?P<id>\d+)/step',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'step' ),
				'permission_callback' => $auth,
				'args'                => $id,
			)
		);

		register_rest_route(
			self::NS,
			'/scans/(?P<id>\d+)/groups',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'groups' ),
				'permission_callback' => $auth,
				'args'                => $id,
			)
		);

		register_rest_route(
			self::NS,
			'/scans/(?P<id>\d+)/locations',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'locations' ),
				'permission_callback' => $auth,
				'args'                => array_merge(
					$id,
					array(
						'group' => array(
							'type'     => 'string',
							'required' => true,
							'pattern'  => '^[A-Za-z0-9_.]+$',
						),
					)
				),
			)
		);

		register_rest_route(
			self::NS,
			'/scans/(?P<id>\d+)/export',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'export' ),
				'permission_callback' => $auth,
				'args'                => $id,
			)
		);

		register_rest_route(
			self::NS,
			'/findings/(?P<id>\d+)/source',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'source' ),
				'permission_callback' => $auth,
				'args'                => $id,
			)
		);

		$fingerprints = array(
			'fingerprints' => array(
				'type'     => 'array',
				'required' => true,
				'minItems' => 1,
				'maxItems' => 1000,
				'items'    => array(
					'type'    => 'string',
					'pattern' => '^[a-f0-9]{40}$',
				),
			),
		);

		register_rest_route(
			self::NS,
			'/ignores',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'ignore' ),
					'permission_callback' => $auth,
					'args'                => array_merge(
						$fingerprints,
						array(
							'reason' => array(
								'type'      => 'string',
								'required'  => true,
								'minLength' => 3,
								'maxLength' => 500,
							),
						)
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( __CLASS__, 'unignore' ),
					'permission_callback' => $auth,
					'args'                => $fingerprints,
				),
			)
		);
	}

	/**
	 * Current theme, environment and the latest scan.
	 *
	 * @return array
	 */
	public static function status() {
		$theme  = wp_get_theme();
		$latest = Scanner::latest_id() ? Scanner::get( Scanner::latest_id() ) : null;

		$out = array(
			'theme'       => array(
				'name'    => $theme->get( 'Name' ),
				'slug'    => $theme->get_stylesheet(),
				'version' => $theme->get( 'Version' ),
				'parent'  => $theme->parent() ? $theme->parent()->get( 'Name' ) : '',
			),
			'environment' => array(
				'php'        => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
				'wp'         => get_bloginfo( 'version' ),
				'missing'    => Libraries::missing_extensions(),
				'libraries'  => Libraries::versions(),
				'plugin'     => GOLDSEAM_VERSION,
				'cli_hint'   => 'wp goldseam scan',
				'step_limit' => Scanner::STEP_SECONDS,
			),
			'running'     => self::running(),
			'latest'      => null,
		);

		if ( $latest ) {
			$groups        = Findings_Store::groups( (int) $latest['id'] );
			$out['latest'] = array(
				'id'            => (int) $latest['id'],
				'theme'         => $latest['theme'],
				'theme_version' => $latest['theme_version'],
				'started_at'    => mysql_to_rfc3339( $latest['started_at'] ),
				'finished_at'   => $latest['finished_at'] ? mysql_to_rfc3339( $latest['finished_at'] ) : null,
				'files_total'   => (int) $latest['files_total'],
				'summary'       => $latest['summary'],
				'totals'        => Findings_Store::totals( $groups ),
				'top'           => array_slice(
					array_values(
						array_filter(
							$groups,
							static function ( $g ) {
								return $g['open'] > 0 && 'low' !== $g['severity'];
							}
						)
					),
					0,
					5
				),
				'stale'         => $latest['theme'] !== $theme->get_stylesheet() || $latest['theme_version'] !== (string) $theme->get( 'Version' ),
			);
		}

		return $out;
	}

	/**
	 * Progress of a running scan, or null.
	 *
	 * @return array|null
	 */
	private static function running() {
		global $wpdb;
		$table = Installer::table( 'scans' );
		$id    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE status = %s ORDER BY id DESC LIMIT 1', $table, 'running' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin table.
		$scan  = $id ? Scanner::get( $id ) : null;
		return $scan ? Scanner::progress( $scan ) : null;
	}

	/**
	 * Start a scan.
	 *
	 * @return array|WP_Error
	 */
	public static function start() {
		$missing = Libraries::missing_extensions();
		if ( $missing ) {
			return Libraries::load();
		}
		$id = Scanner::start( get_current_user_id() );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		return Scanner::progress( Scanner::get( $id ) );
	}

	/**
	 * Run the next batch.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public static function step( WP_REST_Request $request ) {
		return Scanner::step( (int) $request['id'] );
	}

	/**
	 * Grouped findings.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public static function groups( WP_REST_Request $request ) {
		if ( ! Scanner::get( (int) $request['id'] ) ) {
			return new WP_Error( 'goldseam_no_scan', __( 'That scan does not exist.', 'goldseam' ), array( 'status' => 404 ) );
		}
		return Findings_Store::groups( (int) $request['id'] );
	}

	/**
	 * Locations in one group.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array
	 */
	public static function locations( WP_REST_Request $request ) {
		return Findings_Store::locations( (int) $request['id'], (string) $request['group'] );
	}

	/**
	 * All findings, for CSV export in the browser.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array
	 */
	public static function export( WP_REST_Request $request ) {
		return Findings_Store::all( (int) $request['id'] );
	}

	/**
	 * Source lines around a finding. The path comes from the stored finding, never from the
	 * request, and is still confined to the theme folders.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public static function source( WP_REST_Request $request ) {
		$finding = Findings_Store::find( (int) $request['id'] );
		if ( ! $finding ) {
			return new WP_Error( 'goldseam_no_finding', __( 'That finding no longer exists. Scan again.', 'goldseam' ), array( 'status' => 404 ) );
		}

		$abs = File_Guard::resolve( $finding['root'], $finding['path'] );
		if ( '' === $abs ) {
			return new WP_Error( 'goldseam_no_file', __( 'The file is no longer in the theme. Scan again.', 'goldseam' ), array( 'status' => 404 ) );
		}

		$lines = preg_split( '/\r\n|\r|\n/', (string) file_get_contents( $abs ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local, read-only.
		$line  = max( 1, (int) $finding['line'] );
		$from  = max( 1, $line - 6 );
		$to    = min( count( $lines ), $line + 6 );

		$out = array();
		for ( $i = $from; $i <= $to; $i++ ) {
			$out[] = array(
				'n'    => $i,
				'text' => mb_substr( (string) $lines[ $i - 1 ], 0, 400 ),
			);
		}

		return array(
			'path'  => $finding['path'],
			'line'  => $line,
			'lines' => $out,
		);
	}

	/**
	 * Ignore findings.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array
	 */
	public static function ignore( WP_REST_Request $request ) {
		$count = Findings_Store::ignore(
			(array) $request['fingerprints'],
			sanitize_textarea_field( (string) $request['reason'] ),
			get_current_user_id()
		);
		return array( 'updated' => $count );
	}

	/**
	 * Reopen findings.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array
	 */
	public static function unignore( WP_REST_Request $request ) {
		return array( 'updated' => Findings_Store::unignore( (array) $request['fingerprints'] ) );
	}
}
