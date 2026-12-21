<?php
/**
 * REST API behind the Issues screen.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam\Monitor;

use Jeem\Goldseam\Plugin;
use WP_Error;
use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Issues API under goldseam/v1. Administrators only.
 */
final class Issues_Api {

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public static function register() {
		$auth = array( Plugin::class, 'user_can' );

		register_rest_route(
			'goldseam/v1',
			'/issues',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'index' ),
				'permission_callback' => $auth,
				'args'                => array(
					'status'    => array(
						'type' => 'string',
						'enum' => array_merge( array( '' ), Issue_Store::STATUSES ),
					),
					'level'     => array(
						'type' => 'string',
						'enum' => array_merge( array( '' ), Issue_Store::LEVELS ),
					),
					'source'    => array(
						'type' => 'string',
						'enum' => array( '', 'php', 'js' ),
					),
					'component' => array(
						'type'      => 'string',
						'maxLength' => 191,
					),
					'search'    => array(
						'type'      => 'string',
						'maxLength' => 100,
					),
					'page'      => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
				),
			)
		);

		register_rest_route(
			'goldseam/v1',
			'/issues/summary',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'summary' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			'goldseam/v1',
			'/issues/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'show' ),
				'permission_callback' => $auth,
				'args'                => array(
					'id' => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			'goldseam/v1',
			'/issues/status',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'status' ),
				'permission_callback' => $auth,
				'args'                => array(
					'ids'    => array(
						'type'     => 'array',
						'required' => true,
						'minItems' => 1,
						'maxItems' => 200,
						'items'    => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					'status' => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => Issue_Store::STATUSES,
					),
				),
			)
		);

		register_rest_route(
			'goldseam/v1',
			'/issues/settings',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'save_settings' ),
				'permission_callback' => $auth,
				'args'                => array(
					'browser_errors'     => array( 'type' => 'boolean' ),
					'require_consent'    => array( 'type' => 'boolean' ),
					'include_deprecated' => array( 'type' => 'boolean' ),
					'browser_sample'     => array(
						'type'    => 'number',
						'minimum' => 0,
						'maximum' => 1,
					),
					'retention_days'     => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 365,
					),
				),
			)
		);
	}

	/**
	 * List issues.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array
	 */
	public static function index( WP_REST_Request $request ) {
		$store = new Issue_Store();
		$args  = array(
			'status'    => (string) $request['status'],
			'level'     => (string) $request['level'],
			'source'    => (string) $request['source'],
			'component' => (string) $request['component'],
			'search'    => (string) $request['search'],
		);
		$per   = 50;
		return array(
			'items'    => $store->query(
				array_merge(
					$args,
					array(
						'limit'  => $per,
						'offset' => ( max( 1, (int) $request['page'] ) - 1 ) * $per,
					)
				)
			),
			'total'    => $store->count( $args ),
			'per_page' => $per,
		);
	}

	/**
	 * Counts for the header of the Issues screen.
	 *
	 * @return array
	 */
	public static function summary() {
		$store  = new Issue_Store();
		$levels = array();
		foreach ( Issue_Store::LEVELS as $level ) {
			$levels[ $level ] = $store->count(
				array(
					'status' => 'unresolved',
					'level'  => $level,
				)
			);
		}
		return array(
			'open'       => $store->count( array( 'status' => 'unresolved' ) ),
			'resolved'   => $store->count( array( 'status' => 'resolved' ) ),
			'ignored'    => $store->count( array( 'status' => 'ignored' ) ),
			'levels'     => $levels,
			'components' => $store->components(),
			'settings'   => self::public_settings(),
		);
	}

	/**
	 * One issue with its sample events.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public static function show( WP_REST_Request $request ) {
		$store = new Issue_Store();
		$issue = $store->get( (int) $request['id'] );
		if ( ! $issue ) {
			return new WP_Error( 'goldseam_no_issue', __( 'That issue no longer exists.', 'goldseam' ), array( 'status' => 404 ) );
		}
		return array(
			'issue'  => $issue,
			'events' => $store->events( (int) $issue['id'] ),
		);
	}

	/**
	 * Change status.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array
	 */
	public static function status( WP_REST_Request $request ) {
		return array( 'updated' => ( new Issue_Store() )->set_status( (array) $request['ids'], (string) $request['status'] ) );
	}

	/**
	 * Save monitoring settings. Only keys sent are changed; validation is done by the route args.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array Saved settings.
	 */
	public static function save_settings( WP_REST_Request $request ) {
		$settings = Settings::get();
		foreach ( array( 'browser_errors', 'require_consent' ) as $key ) {
			if ( null !== $request[ $key ] ) {
				$settings[ $key ] = (bool) $request[ $key ];
			}
		}
		if ( null !== $request['browser_sample'] ) {
			$settings['browser_sample'] = (float) $request['browser_sample'];
		}
		if ( null !== $request['retention_days'] ) {
			$settings['retention_days'] = (int) $request['retention_days'];
		}
		if ( null !== $request['include_deprecated'] ) {
			$deprecated             = E_DEPRECATED | E_USER_DEPRECATED;
			$settings['php_levels'] = $request['include_deprecated']
				? ( (int) $settings['php_levels'] | $deprecated )
				: ( (int) $settings['php_levels'] & ~$deprecated );
		}
		// Autoloaded: the monitor reads it on every request, before plugins_loaded.
		update_option( Settings::OPTION, $settings, true );
		return self::public_settings();
	}

	/**
	 * Settings as the screen shows them.
	 *
	 * @return array
	 */
	private static function public_settings() {
		$settings                       = Settings::get();
		$settings['include_deprecated'] = (bool) ( (int) $settings['php_levels'] & E_DEPRECATED );
		return $settings;
	}
}
