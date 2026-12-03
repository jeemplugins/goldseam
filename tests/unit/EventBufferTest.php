<?php
/**
 * De-duplicating and capping events within one request, and across requests per minute.
 *
 * @package Goldseam
 */

use Jeem\Goldseam\Monitor\Event_Buffer;
use Jeem\Goldseam\Monitor\Rate_Limiter;
use PHPUnit\Framework\TestCase;

/**
 * Buffer and rate limiter tests.
 */
final class EventBufferTest extends TestCase {

	/**
	 * Minimal event.
	 *
	 * @param string $fingerprint Fingerprint.
	 * @return array
	 */
	private function event( $fingerprint ) {
		return array(
			'fingerprint' => $fingerprint,
			'title'       => 'E_WARNING: x',
		);
	}

	public function test_repeats_of_one_error_become_one_event_with_a_count() {
		$buffer = new Event_Buffer();
		for ( $i = 0; $i < 500; $i++ ) {
			$buffer->add( $this->event( 'aaa' ) );
		}
		$events = $buffer->drain();
		$this->assertCount( 1, $events );
		$this->assertSame( 500, $events[0]['count'] );
	}

	public function test_distinct_errors_are_kept_separately_in_order() {
		$buffer = new Event_Buffer();
		$buffer->add( $this->event( 'aaa' ) );
		$buffer->add( $this->event( 'bbb' ) );
		$buffer->add( $this->event( 'aaa' ) );
		$events = $buffer->drain();
		$this->assertSame( array( 'aaa', 'bbb' ), array_column( $events, 'fingerprint' ) );
		$this->assertSame( array( 2, 1 ), array_column( $events, 'count' ) );
	}

	public function test_one_request_cannot_record_unlimited_distinct_errors() {
		$buffer = new Event_Buffer();
		for ( $i = 0; $i < Event_Buffer::MAX_DISTINCT + 25; $i++ ) {
			$buffer->add( $this->event( 'fp' . $i ) );
		}
		$this->assertCount( Event_Buffer::MAX_DISTINCT, $buffer->drain() );
		$this->assertSame( 25, $buffer->dropped() );
	}

	public function test_drain_empties_the_buffer() {
		$buffer = new Event_Buffer();
		$buffer->add( $this->event( 'aaa' ) );
		$buffer->drain();
		$this->assertSame( array(), $buffer->drain() );
		$this->assertTrue( $buffer->is_empty() );
	}

	public function test_seen_tells_whether_a_fingerprint_is_already_buffered() {
		$buffer = new Event_Buffer();
		$this->assertFalse( $buffer->seen( 'aaa' ) );
		$buffer->add( $this->event( 'aaa' ) );
		$this->assertTrue( $buffer->seen( 'aaa' ) );
	}

	public function test_rate_limiter_allows_up_to_the_limit_per_minute() {
		$store   = array();
		$limiter = new Rate_Limiter(
			3,
			static function ( $key ) use ( &$store ) {
				return isset( $store[ $key ] ) ? $store[ $key ] : null;
			},
			static function ( $key, $value ) use ( &$store ) {
				$store[ $key ] = $value;
			},
			static function () {
				return 1000 * 60 + 5;
			}
		);
		$this->assertSame( 3, $limiter->take( 2 ) + $limiter->take( 1 ) );
		$this->assertSame( 0, $limiter->take( 1 ) );
	}

	public function test_rate_limiter_grants_part_of_a_request_when_little_is_left() {
		$store   = array();
		$limiter = new Rate_Limiter(
			10,
			static function ( $key ) use ( &$store ) {
				return isset( $store[ $key ] ) ? $store[ $key ] : null;
			},
			static function ( $key, $value ) use ( &$store ) {
				$store[ $key ] = $value;
			},
			static function () {
				return 120;
			}
		);
		$limiter->take( 8 );
		$this->assertSame( 2, $limiter->take( 5 ) );
	}

	public function test_rate_limiter_resets_in_the_next_minute() {
		$store   = array();
		$now     = 60;
		$limiter = new Rate_Limiter(
			2,
			static function ( $key ) use ( &$store ) {
				return isset( $store[ $key ] ) ? $store[ $key ] : null;
			},
			static function ( $key, $value ) use ( &$store ) {
				$store[ $key ] = $value;
			},
			static function () use ( &$now ) {
				return $now;
			}
		);
		$limiter->take( 2 );
		$this->assertSame( 0, $limiter->take( 1 ) );
		$now = 125;
		$this->assertSame( 1, $limiter->take( 1 ) );
	}
}
