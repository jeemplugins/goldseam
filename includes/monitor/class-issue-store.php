<?php
/**
 * Stores events as issues in the WordPress database.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam\Monitor;

use Jeem\Goldseam\Installer;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own tables; every query is prepared.

/**
 * Issue store.
 *
 * One row per issue (fingerprint) with running totals, plus a few sample events per issue for
 * the detail view. Totals are kept on the issue row so listing stays one indexed query however
 * many times an error has happened.
 */
final class Issue_Store {

	/** Sample events kept per issue; older samples are deleted. */
	const SAMPLES_PER_ISSUE = 20;

	/**
	 * Browser issues kept at most. Anyone can send browser reports, so without a cap a patient
	 * sender could grow the table without limit. Known issues keep counting past it.
	 */
	const MAX_BROWSER_ISSUES = 1000;

	const STATUSES = array( 'unresolved', 'resolved', 'ignored' );

	const LEVELS = array( 'fatal', 'error', 'warning', 'notice', 'deprecated' );

	/**
	 * Save buffered events.
	 *
	 * @param array[]     $events  Events from Event_Buffer::drain(), each with a count.
	 * @param array       $context Request context: releases (component => tag) and request data.
	 * @param string|null $now     UTC time, Y-m-d H:i:s. Defaults to now.
	 * @return void
	 */
	public function save( array $events, array $context, $now = null ) {
		global $wpdb;
		$now    = $now ? $now : gmdate( 'Y-m-d H:i:s' );
		$issues = Installer::table( 'issues' );

		foreach ( $events as $event ) {
			$release = isset( $context['releases'][ $event['component'] ] ) ? (string) $context['releases'][ $event['component'] ] : '';
			$count   = max( 1, (int) $event['count'] );
			$issue   = $this->find_by_fingerprint( $event['fingerprint'] );

			if ( ! $issue ) {
				$wpdb->insert(
					$issues,
					array(
						'fingerprint'  => $event['fingerprint'],
						'source'       => self::cut( $event['source'], 10 ),
						'type'         => self::cut( $event['type'], 191 ),
						'level'        => in_array( $event['level'], self::LEVELS, true ) ? $event['level'] : 'error',
						'title'        => self::cut( $event['title'], 255 ),
						'culprit'      => self::cut( $event['culprit'], 255 ),
						'component'    => self::cut( $event['component'], 191 ),
						'status'       => 'unresolved',
						'regressed'    => 0,
						'times_seen'   => $count,
						'first_seen'   => $now,
						'last_seen'    => $now,
						'last_release' => self::cut( $release, 191 ),
					)
				);
				$issue_id = (int) $wpdb->insert_id;
				if ( ! $issue_id ) {
					// Another request inserted the same fingerprint first; count against that row.
					$issue = $this->find_by_fingerprint( $event['fingerprint'] );
					if ( ! $issue ) {
						continue;
					}
					$this->bump( $issue, $count, $now, $release );
					$issue_id = (int) $issue['id'];
				}
			} else {
				$this->bump( $issue, $count, $now, $release );
				$issue_id = (int) $issue['id'];
			}

			$this->add_sample( $issue_id, $event, $context, $count, $release, $now );
		}
	}

	/**
	 * Add occurrences to an existing issue. A resolved issue that happens again reopens and is
	 * flagged as a regression; an ignored issue stays ignored.
	 *
	 * @param array  $issue   Issue row.
	 * @param int    $count   Occurrences.
	 * @param string $now     Time.
	 * @param string $release Release tag.
	 * @return void
	 */
	private function bump( array $issue, $count, $now, $release ) {
		global $wpdb;
		$reopen = ( 'resolved' === $issue['status'] );
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET times_seen = times_seen + %d, last_seen = %s, last_release = %s, status = %s, regressed = %d WHERE id = %d',
				Installer::table( 'issues' ),
				$count,
				$now,
				'' !== $release ? self::cut( $release, 191 ) : $issue['last_release'],
				$reopen ? 'unresolved' : $issue['status'],
				$reopen ? 1 : (int) $issue['regressed'],
				(int) $issue['id']
			)
		);
	}

	/**
	 * Store a sample event and trim old samples.
	 *
	 * @param int    $issue_id Issue.
	 * @param array  $event    Event.
	 * @param array  $context  Context.
	 * @param int    $count    Occurrences in this request.
	 * @param string $release  Release tag.
	 * @param string $now      Time.
	 * @return void
	 */
	private function add_sample( $issue_id, array $event, array $context, $count, $release, $now ) {
		global $wpdb;
		$table = Installer::table( 'events' );

		$payload = array(
			'message' => $event['message'],
			'type'    => $event['type'],
			'handled' => ! empty( $event['handled'] ),
			'frames'  => $event['frames'],
			'request' => self::request_for( $event, $context ),
			'env'     => isset( $context['env'] ) ? $context['env'] : array(),
			'browser' => isset( $event['browser'] ) ? $event['browser'] : null,
		);

		$wpdb->insert(
			$table,
			array(
				'issue_id'    => $issue_id,
				'created_at'  => $now,
				'occurrences' => $count,
				'release_tag' => self::cut( $release, 191 ),
				'payload'     => (string) wp_json_encode( $payload ),
			)
		);

		$cutoff = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE issue_id = %d ORDER BY created_at DESC, id DESC LIMIT 1 OFFSET %d',
				$table,
				$issue_id,
				self::SAMPLES_PER_ISSUE - 1
			)
		);
		if ( $cutoff ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE issue_id = %d AND id < %d', $table, $issue_id, (int) $cutoff ) );
		}
	}

	/**
	 * The request behind an event. For a browser error that is the page the visitor was on, not
	 * the background request that delivered the report.
	 *
	 * @param array $event   Event.
	 * @param array $context Context.
	 * @return array
	 */
	private static function request_for( array $event, array $context ) {
		if ( isset( $event['page'] ) ) {
			return array(
				'method'     => '',
				'path'       => $event['page']['path'],
				'query_keys' => $event['page']['query_keys'],
				'type'       => 'browser',
				'route'      => '',
				'role'       => '',
			);
		}
		return isset( $context['request'] ) ? $context['request'] : array();
	}

	/**
	 * Issue by fingerprint.
	 *
	 * @param string $fingerprint Fingerprint.
	 * @return array|null
	 */
	public function find_by_fingerprint( $fingerprint ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE fingerprint = %s', Installer::table( 'issues' ), $fingerprint ), ARRAY_A );
		return $row ? $row : null;
	}

	/**
	 * Issue by id.
	 *
	 * @param int $id Issue id.
	 * @return array|null
	 */
	public function get( $id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Installer::table( 'issues' ), $id ), ARRAY_A );
		return $row ? $row : null;
	}

	/**
	 * Sample events for an issue, newest first.
	 *
	 * @param int $issue_id Issue.
	 * @return array[]
	 */
	public function events( $issue_id ) {
		global $wpdb;
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare( 'SELECT id, created_at, occurrences, release_tag, payload FROM %i WHERE issue_id = %d ORDER BY created_at DESC, id DESC', Installer::table( 'events' ), $issue_id ),
			ARRAY_A
		);
		return array_map(
			static function ( $row ) {
				$payload = json_decode( (string) $row['payload'], true );
				return array(
					'id'          => (int) $row['id'],
					'created_at'  => $row['created_at'],
					'occurrences' => (int) $row['occurrences'],
					'release'     => $row['release_tag'],
					'payload'     => is_array( $payload ) ? $payload : array(),
				);
			},
			$rows
		);
	}

	/**
	 * Change the status of issues.
	 *
	 * @param int[]  $ids    Issue ids.
	 * @param string $status unresolved, resolved or ignored.
	 * @return int Issues changed.
	 */
	public function set_status( array $ids, $status ) {
		global $wpdb;
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			return 0;
		}
		$changed = 0;
		foreach ( array_unique( array_map( 'absint', $ids ) ) as $id ) {
			$changed += (int) $wpdb->update(
				Installer::table( 'issues' ),
				array(
					'status'    => $status,
					'regressed' => 0,
				),
				array( 'id' => $id )
			);
		}
		return $changed;
	}

	/**
	 * Issues matching filters, most recently seen first.
	 *
	 * @param array $args status, level, source, component, search, limit, offset.
	 * @return array[]
	 */
	public function query( array $args ) {
		global $wpdb;
		$f      = $this->filter_values( $args );
		$limit  = isset( $args['limit'] ) ? max( 1, min( 200, (int) $args['limit'] ) ) : 50;
		$offset = isset( $args['offset'] ) ? max( 0, (int) $args['offset'] ) : 0;

		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE (%s = '' OR status = %s) AND (%s = '' OR level = %s) AND (%s = '' OR source = %s) AND (%s = '' OR component = %s) AND (%s = '' OR title LIKE %s OR culprit LIKE %s) ORDER BY last_seen DESC, id DESC LIMIT %d OFFSET %d",
				Installer::table( 'issues' ),
				$f['status'],
				$f['status'],
				$f['level'],
				$f['level'],
				$f['source'],
				$f['source'],
				$f['component'],
				$f['component'],
				$f['search'],
				$f['like'],
				$f['like'],
				$limit,
				$offset
			),
			ARRAY_A
		);
	}

	/**
	 * Number of issues matching filters.
	 *
	 * @param array $args Filters, as query().
	 * @return int
	 */
	public function count( array $args ) {
		global $wpdb;
		$f = $this->filter_values( $args );
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE (%s = '' OR status = %s) AND (%s = '' OR level = %s) AND (%s = '' OR source = %s) AND (%s = '' OR component = %s) AND (%s = '' OR title LIKE %s OR culprit LIKE %s)",
				Installer::table( 'issues' ),
				$f['status'],
				$f['status'],
				$f['level'],
				$f['level'],
				$f['source'],
				$f['source'],
				$f['component'],
				$f['component'],
				$f['search'],
				$f['like'],
				$f['like']
			)
		);
	}

	/**
	 * Open issues grouped by the plugin, theme or other source that raised them.
	 *
	 * @return array[] Each: id, type, name, count. Most issues first.
	 */
	public function components() {
		global $wpdb;
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare( 'SELECT component, COUNT(*) AS n FROM %i WHERE status = %s GROUP BY component ORDER BY n DESC, component ASC', Installer::table( 'issues' ), 'unresolved' ),
			ARRAY_A
		);
		return array_map(
			static function ( $row ) {
				$id    = (string) $row['component'];
				$parts = explode( ':', $id, 2 );
				return array(
					'id'    => $id,
					'type'  => $parts[0],
					'name'  => isset( $parts[1] ) ? $parts[1] : $parts[0],
					'count' => (int) $row['n'],
				);
			},
			$rows
		);
	}

	/**
	 * Delete issues not seen for a number of days, with their sample events.
	 *
	 * @param int         $days Days to keep.
	 * @param string|null $now  Current time (Y-m-d H:i:s, UTC). Defaults to now.
	 * @return int Issues removed.
	 */
	public function purge( $days, $now = null ) {
		global $wpdb;
		$now    = $now ? (string) $now : gmdate( 'Y-m-d H:i:s' );
		$cutoff = gmdate( 'Y-m-d H:i:s', strtotime( $now . ' UTC' ) - max( 1, (int) $days ) * DAY_IN_SECONDS );
		$issues = Installer::table( 'issues' );

		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE issue_id IN (SELECT id FROM %i WHERE last_seen < %s)', Installer::table( 'events' ), $issues, $cutoff ) );
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE last_seen < %s', $issues, $cutoff ) );
	}

	/**
	 * Values for the fixed filter clauses of query() and count(). Each clause is written
	 * "(%s = '' OR column = %s)", so an empty value switches that filter off. Unknown values
	 * switch a filter off.
	 *
	 * @param array $args Filters.
	 * @return array<string,string> status, level, source, component, search, like.
	 */
	private function filter_values( array $args ) {
		global $wpdb;
		$pick      = static function ( $key, ?array $allowed = null ) use ( $args ) {
			$value = isset( $args[ $key ] ) ? (string) $args[ $key ] : '';
			return ( null === $allowed || in_array( $value, $allowed, true ) ) ? $value : '';
		};
		$status    = $pick( 'status', self::STATUSES );
		$level     = $pick( 'level', self::LEVELS );
		$source    = $pick( 'source', array( 'php', 'js' ) );
		$component = $pick( 'component' );
		$search    = $pick( 'search' );
		$like      = '' === $search ? '' : '%' . $wpdb->esc_like( $search ) . '%';
		return compact( 'status', 'level', 'source', 'component', 'search', 'like' );
	}

	/**
	 * Cut a string to a column length.
	 *
	 * @param string $text  Text.
	 * @param int    $limit Characters.
	 * @return string
	 */
	private static function cut( $text, $limit ) {
		$text = (string) $text;
		// The database refuses a row with broken UTF-8, which would lose the error.
		$text = function_exists( 'mb_scrub' ) ? mb_scrub( $text, 'UTF-8' ) : wp_check_invalid_utf8( $text, true );
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $limit ) : substr( $text, 0, $limit );
	}
}
