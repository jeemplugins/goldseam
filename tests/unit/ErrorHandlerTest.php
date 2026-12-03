<?php
/**
 * Capturing PHP errors, exceptions and fatals.
 *
 * @package Goldseam
 */

use Jeem\Goldseam\Monitor\Component_Resolver;
use Jeem\Goldseam\Monitor\Error_Handler;
use Jeem\Goldseam\Monitor\Event_Buffer;
use Jeem\Goldseam\Monitor\Event_Builder;
use PHPUnit\Framework\TestCase;

/**
 * Error handler tests.
 */
final class ErrorHandlerTest extends TestCase {

	/**
	 * Buffer under test.
	 *
	 * @var Event_Buffer
	 */
	private $buffer;

	/**
	 * Error reporting level before each test.
	 *
	 * @var int
	 */
	private $reporting;

	protected function setUp(): void {
		$this->buffer    = new Event_Buffer();
		$this->reporting = error_reporting();
		error_reporting( E_ALL );
	}

	protected function tearDown(): void {
		error_reporting( $this->reporting );
	}

	/**
	 * Handler under test.
	 *
	 * @param int $levels Levels to capture.
	 * @return Error_Handler
	 */
	private function handler( $levels = E_ALL ) {
		$root = dirname( __DIR__ );
		return new Error_Handler(
			new Event_Builder(
				new Component_Resolver(
					array(
						'abspath'    => '/srv/www/',
						'content'    => '/srv/www/wp-content',
						'plugins'    => $root,
						'mu_plugins' => '/srv/www/mu',
						'themes'     => array( '/srv/www/themes' ),
						'self'       => '/nonexistent',
					)
				)
			),
			$this->buffer,
			$levels
		);
	}

	public function test_warning_is_buffered_and_php_handling_continues() {
		$continue = $this->handler()->handle_error( E_WARNING, 'Undefined variable $tax', __FILE__, 10 );
		$events   = $this->buffer->drain();
		$this->assertCount( 1, $events );
		$this->assertSame( 'E_WARNING', $events[0]['type'] );
		$this->assertFalse( $continue, 'Returning false lets PHP log the error as usual.' );
	}

	public function test_levels_outside_the_capture_mask_are_ignored() {
		$this->handler( E_ALL & ~E_DEPRECATED )->handle_error( E_DEPRECATED, 'old', __FILE__, 10 );
		$this->assertTrue( $this->buffer->is_empty() );
	}

	public function test_silenced_errors_are_ignored() {
		error_reporting( E_ALL & ~E_WARNING );
		$this->handler()->handle_error( E_WARNING, 'silenced with @', __FILE__, 10 );
		$this->assertTrue( $this->buffer->is_empty() );
	}

	public function test_repeats_from_the_same_line_are_counted_without_rebuilding() {
		$handler = $this->handler();
		for ( $i = 0; $i < 1000; $i++ ) {
			$handler->handle_error( E_NOTICE, 'Undefined index ' . $i, __FILE__, 33 );
		}
		$events = $this->buffer->drain();
		$this->assertCount( 1, $events );
		$this->assertSame( 1000, $events[0]['count'] );
	}

	public function test_frames_start_at_the_failing_line_not_inside_the_handler() {
		$handler = $this->handler();
		$display = ini_set( 'display_errors', '0' ); // phpcs:ignore WordPress.PHP.IniSet.display_errors_Disallowed
		$log     = ini_set( 'log_errors', '0' );
		set_error_handler( array( $handler, 'handle_error' ) );
		try {
			trigger_error( 'from test', E_USER_WARNING ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
			$line = __LINE__ - 1;
		} finally {
			restore_error_handler();
			ini_set( 'display_errors', $display ); // phpcs:ignore WordPress.PHP.IniSet.display_errors_Disallowed
			ini_set( 'log_errors', $log );
		}
		$frame = $this->buffer->drain()[0]['frames'][0];
		$this->assertSame( $line, $frame['line'] );
		$this->assertSame( __CLASS__ . '::' . __FUNCTION__, $frame['function'] );
	}

	public function test_previous_error_handler_still_runs() {
		$calls = 0;
		set_error_handler(
			static function () use ( &$calls ) {
				++$calls;
				return true;
			}
		);
		$handler = $this->handler();
		$handler->register_error_handler();
		try {
			trigger_error( 'chained', E_USER_NOTICE ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
		} finally {
			restore_error_handler();
			restore_error_handler();
		}
		$this->assertSame( 1, $calls );
		$this->assertCount( 1, $this->buffer->drain() );
	}

	public function test_an_error_raised_while_recording_does_not_recurse() {
		$handler = $this->handler();
		$handler->set_before_record(
			static function () use ( $handler ) {
				$handler->handle_error( E_WARNING, 'nested', __FILE__, 99 );
			}
		);
		$handler->handle_error( E_WARNING, 'outer', __FILE__, 10 );
		$events = $this->buffer->drain();
		$this->assertCount( 1, $events );
		$this->assertStringContainsString( 'outer', $events[0]['message'] );
	}

	public function test_handler_never_throws_even_if_recording_fails() {
		$handler = $this->handler();
		$handler->set_before_record(
			static function () {
				throw new RuntimeException( 'storage down' );
			}
		);
		$this->assertFalse( $handler->handle_error( E_WARNING, 'x', __FILE__, 10 ) );
	}

	public function test_uncaught_exception_is_recorded_as_unhandled() {
		$this->handler()->record_exception( new LogicException( 'Order total is negative' ) );
		$event = $this->buffer->drain()[0];
		$this->assertSame( 'LogicException', $event['type'] );
		$this->assertFalse( $event['handled'] );
	}

	public function test_fatal_error_at_shutdown_is_recorded() {
		$this->handler()->handle_shutdown(
			array(
				'type'    => E_ERROR,
				'message' => 'Allowed memory size of 134217728 bytes exhausted',
				'file'    => __FILE__,
				'line'    => 5,
			)
		);
		$event = $this->buffer->drain()[0];
		$this->assertSame( 'fatal', $event['level'] );
	}

	public function test_non_fatal_last_error_is_not_recorded_again_at_shutdown() {
		$this->handler()->handle_shutdown(
			array(
				'type'    => E_WARNING,
				'message' => 'already handled',
				'file'    => __FILE__,
				'line'    => 5,
			)
		);
		$this->assertTrue( $this->buffer->is_empty() );
	}

	public function test_uncaught_exception_is_not_recorded_twice_when_php_reports_it_as_fatal() {
		$handler = $this->handler();
		$handler->record_exception( new LogicException( 'boom' ) );
		$handler->handle_shutdown(
			array(
				'type'    => E_ERROR,
				'message' => "Uncaught LogicException: boom in /x.php:3\nStack trace:\n#0 {main}",
				'file'    => __FILE__,
				'line'    => 3,
			)
		);
		$this->assertCount( 1, $this->buffer->drain() );
	}

	public function test_a_fatal_seen_by_both_wordpress_and_shutdown_is_recorded_once() {
		$handler = $this->handler();
		$fatal   = array(
			'type'    => E_ERROR,
			'message' => 'Call to undefined function x()',
			'file'    => __FILE__,
			'line'    => 4,
		);
		$handler->handle_shutdown( $fatal );
		$this->buffer->drain();
		$handler->handle_shutdown( $fatal );
		$this->assertTrue( $this->buffer->is_empty() );
	}
}
