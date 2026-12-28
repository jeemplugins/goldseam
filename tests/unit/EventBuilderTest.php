<?php
/**
 * Building events from PHP errors, exceptions and fatals.
 *
 * @package Goldseam
 */

use Jeem\Goldseam\Monitor\Component_Resolver;
use Jeem\Goldseam\Monitor\Event_Builder;
use PHPUnit\Framework\TestCase;

/**
 * Throws from a known line.
 *
 * @param string $message Message.
 * @throws RuntimeException Always.
 */
function goldseam_test_throw_from_helper( $message ) {
	throw new RuntimeException( $message ); // Line referenced by GOLDSEAM_THROW_LINE.
}
define( 'GOLDSEAM_THROW_LINE', __LINE__ - 2 );

/**
 * Event builder tests.
 */
final class EventBuilderTest extends TestCase {

	/**
	 * Builder whose "plugins" folder is this tests folder, so test files count as plugin:unit.
	 *
	 * @return Event_Builder
	 */
	private function builder() {
		$root = dirname( __DIR__ );
		return new Event_Builder(
			new Component_Resolver(
				array(
					'abspath'    => '/srv/www/',
					'content'    => '/srv/www/wp-content',
					'plugins'    => $root,
					'mu_plugins' => '/srv/www/wp-content/mu-plugins',
					'themes'     => array( '/srv/www/wp-content/themes' ),
					'self'       => '/nonexistent/goldseam',
				)
			)
		);
	}

	public function test_html_in_messages_is_stored_as_plain_text() {
		$event = $this->builder()->from_error( E_USER_WARNING, 'Something may be wrong with this server&#8217;s configuration. Please try the <a href="https://wordpress.org/support/forums/">support forums</a>.', '/var/www/wp-content/plugins/shop/shop.php', 5, array() );
		$this->assertSame( 'Something may be wrong with this server’s configuration. Please try the support forums.', $event['message'] );
		$this->assertStringNotContainsString( '<', $event['title'] );
	}

	public function test_warning_records_type_level_component_and_line() {
		$event = $this->builder()->from_error( E_WARNING, 'Undefined variable $tax', __FILE__, 120, array() );
		$this->assertSame( 'E_WARNING', $event['type'] );
		$this->assertSame( 'warning', $event['level'] );
		$this->assertSame( 'plugin:unit', $event['component'] );
		$this->assertSame( 120, $event['frames'][0]['line'] );
		$this->assertSame( 'EventBuilderTest.php', $event['frames'][0]['file'] );
		$this->assertTrue( $event['handled'] );
	}

	public function test_exception_frames_start_where_it_was_thrown() {
		try {
			goldseam_test_throw_from_helper( 'Payment gateway timed out' );
		} catch ( RuntimeException $e ) {
			$event = $this->builder()->from_throwable( $e, false );
		}
		$this->assertSame( 'RuntimeException', $event['type'] );
		$this->assertSame( 'fatal', $event['level'], 'An exception nothing caught ends the request.' );
		$this->assertSame( GOLDSEAM_THROW_LINE, $event['frames'][0]['line'] );
		$this->assertSame( 'goldseam_test_throw_from_helper', $event['frames'][0]['function'] );
		$this->assertSame( __CLASS__ . '::' . __FUNCTION__, $event['frames'][1]['function'] );
		$this->assertFalse( $event['handled'] );
		$this->assertSame( 'RuntimeException: Payment gateway timed out', $event['title'] );
	}

	public function test_function_arguments_are_never_stored() {
		try {
			goldseam_test_throw_from_helper( 'secret-password-123' );
		} catch ( RuntimeException $e ) {
			$event = $this->builder()->from_throwable( $e, true );
		}
		foreach ( $event['frames'] as $frame ) {
			$this->assertArrayNotHasKey( 'args', $frame );
		}
	}

	public function test_fatal_error_becomes_fatal_event_with_one_frame() {
		$event = $this->builder()->from_fatal(
			array(
				'type'    => E_ERROR,
				'message' => 'Uncaught Error: Call to undefined function harborline_x()',
				'file'    => __FILE__,
				'line'    => 7,
			)
		);
		$this->assertSame( 'E_ERROR', $event['type'] );
		$this->assertSame( 'fatal', $event['level'] );
		$this->assertCount( 1, $event['frames'] );
		$this->assertSame( 7, $event['frames'][0]['line'] );
		$this->assertFalse( $event['handled'] );
	}

	public function test_culprit_names_function_and_file_of_top_app_frame() {
		try {
			goldseam_test_throw_from_helper( 'x' );
		} catch ( RuntimeException $e ) {
			$event = $this->builder()->from_throwable( $e, true );
		}
		$this->assertSame( 'goldseam_test_throw_from_helper in EventBuilderTest.php', $event['culprit'] );
	}

	public function test_long_messages_are_truncated() {
		$event = $this->builder()->from_error( E_NOTICE, str_repeat( 'a', 5000 ), __FILE__, 1, array() );
		$this->assertSame( 1000, mb_strlen( $event['message'] ) );
		$this->assertLessThanOrEqual( 200, mb_strlen( $event['title'] ) );
	}

	public function test_frames_are_capped() {
		$trace = array();
		for ( $i = 0; $i < 120; $i++ ) {
			$trace[] = array(
				'file'     => __FILE__,
				'line'     => $i,
				'function' => 'f' . $i,
			);
		}
		$event = $this->builder()->from_error( E_WARNING, 'x', __FILE__, 1, $trace );
		$this->assertCount( Event_Builder::MAX_FRAMES, $event['frames'] );
	}

	public function test_deprecations_and_user_errors_get_their_own_levels() {
		$this->assertSame( 'deprecated', $this->builder()->from_error( E_DEPRECATED, 'x', __FILE__, 1, array() )['level'] );
		$this->assertSame( 'deprecated', $this->builder()->from_error( E_USER_DEPRECATED, 'x', __FILE__, 1, array() )['level'] );
		$this->assertSame( 'error', $this->builder()->from_error( E_USER_ERROR, 'x', __FILE__, 1, array() )['level'] );
		$this->assertSame( 'notice', $this->builder()->from_error( E_USER_NOTICE, 'x', __FILE__, 1, array() )['level'] );
	}

	public function test_same_error_twice_has_same_fingerprint() {
		$a = $this->builder()->from_error( E_WARNING, 'Undefined index 4', __FILE__, 30, array() );
		$b = $this->builder()->from_error( E_WARNING, 'Undefined index 9', __FILE__, 30, array() );
		$this->assertSame( $a['fingerprint'], $b['fingerprint'] );
	}

	public function test_caught_exception_reported_on_purpose_is_an_error() {
		$event = $this->builder()->from_throwable( new RuntimeException( 'x' ), true );
		$this->assertSame( 'error', $event['level'] );
	}

	public function test_values_in_web_addresses_and_emails_are_removed_from_messages() {
		$text = Event_Builder::plain( 'file_get_contents(https://bob:pw1@api.example/v1?key=SECRET&page=2): failed for jo@shop.example' );
		$this->assertSame( 'file_get_contents(https://[hidden]@api.example/v1?key=[hidden]&page=[hidden]): failed for [email]', $text );
	}

	public function test_anonymous_class_names_lose_their_path_and_counter() {
		$e     = new class( 'x' ) extends RuntimeException {};
		$event = $this->builder()->from_throwable( $e, false );
		$this->assertStringNotContainsString( "\0", $event['type'] . $event['title'] . $event['culprit'] );
		$this->assertStringEndsWith( '@anonymous', $event['type'] );
	}
}
