<?php
/**
 * Collects events during one request.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam\Monitor;

defined( 'ABSPATH' ) || exit;

/**
 * Per-request buffer. Events are written once, at shutdown. Repeats of the same error (a
 * notice inside a loop is common) become one event with a count, and a request can record
 * only MAX_DISTINCT different errors, so a broken page cannot flood the database.
 */
final class Event_Buffer {

	const MAX_DISTINCT = 30;

	/**
	 * Events keyed by fingerprint, in first-seen order.
	 *
	 * @var array<string,array>
	 */
	private $events = array();

	/**
	 * Distinct events dropped because the cap was reached.
	 *
	 * @var int
	 */
	private $dropped = 0;

	/**
	 * Add an event, or count a repeat.
	 *
	 * @param array $event Event with a fingerprint.
	 * @return void
	 */
	public function add( array $event ) {
		$key = $event['fingerprint'];
		if ( isset( $this->events[ $key ] ) ) {
			++$this->events[ $key ]['count'];
			return;
		}
		if ( count( $this->events ) >= self::MAX_DISTINCT ) {
			++$this->dropped;
			return;
		}
		$event['count']       = 1;
		$this->events[ $key ] = $event;
	}

	/**
	 * Whether a fingerprint is already buffered. Lets the handler skip building a repeat.
	 *
	 * @param string $fingerprint Fingerprint.
	 * @return bool
	 */
	public function seen( $fingerprint ) {
		return isset( $this->events[ $fingerprint ] );
	}

	/**
	 * Count a repeat of a buffered fingerprint without rebuilding the event.
	 *
	 * @param string $fingerprint Fingerprint.
	 * @return void
	 */
	public function repeat( $fingerprint ) {
		if ( isset( $this->events[ $fingerprint ] ) ) {
			++$this->events[ $fingerprint ]['count'];
		}
	}

	/**
	 * Take all events and empty the buffer.
	 *
	 * @return array[]
	 */
	public function drain() {
		$events       = array_values( $this->events );
		$this->events = array();
		return $events;
	}

	/**
	 * Whether the buffer holds nothing.
	 *
	 * @return bool
	 */
	public function is_empty() {
		return ! $this->events;
	}

	/**
	 * Distinct events dropped in this request.
	 *
	 * @return int
	 */
	public function dropped() {
		return $this->dropped;
	}
}
