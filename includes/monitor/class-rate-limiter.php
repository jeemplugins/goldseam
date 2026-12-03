<?php
/**
 * Limits how many events the site stores per minute.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam\Monitor;

defined( 'ABSPATH' ) || exit;

/**
 * Fixed-window rate limiter. Storage and clock are injected: in WordPress they are the object
 * cache or options table and time(); in tests, an array and a fake clock.
 */
final class Rate_Limiter {

	/**
	 * Events allowed per minute.
	 *
	 * @var int
	 */
	private $limit;

	/**
	 * Reads a stored value: fn( string $key ): mixed.
	 *
	 * @var callable
	 */
	private $get;

	/**
	 * Stores a value: fn( string $key, mixed $value ): void.
	 *
	 * @var callable
	 */
	private $set;

	/**
	 * Returns the current Unix time.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Constructor.
	 *
	 * @param int      $limit Events per minute.
	 * @param callable $get   Reader.
	 * @param callable $set   Writer.
	 * @param callable $clock Clock.
	 */
	public function __construct( $limit, callable $get, callable $set, callable $clock ) {
		$this->limit = (int) $limit;
		$this->get   = $get;
		$this->set   = $set;
		$this->clock = $clock;
	}

	/**
	 * Take up to $wanted slots in the current minute.
	 *
	 * @param int $wanted Slots wanted.
	 * @return int Slots granted, 0 to $wanted.
	 */
	public function take( $wanted ) {
		$minute = (int) floor( call_user_func( $this->clock ) / 60 );
		$state  = call_user_func( $this->get, 'window' );
		$used   = ( is_array( $state ) && isset( $state['minute'], $state['used'] ) && (int) $state['minute'] === $minute ) ? (int) $state['used'] : 0;

		$granted = max( 0, min( (int) $wanted, $this->limit - $used ) );
		if ( $granted > 0 ) {
			call_user_func(
				$this->set,
				'window',
				array(
					'minute' => $minute,
					'used'   => $used + $granted,
				)
			);
		}
		return $granted;
	}
}
