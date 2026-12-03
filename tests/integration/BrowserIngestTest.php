<?php
/**
 * The public endpoint that receives browser error reports.
 *
 * @package Goldseam
 */

use Jeem\Goldseam\Installer;
use Jeem\Goldseam\Monitor\Issue_Store;
use PHPUnit\Framework\TestCase;

/**
 * Browser ingest tests (real WordPress REST server).
 */
final class BrowserIngestTest extends TestCase {

	protected function setUp(): void {
		global $wpdb;
		Installer::install();
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Installer::table( 'issues' ) ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Installer::table( 'events' ) ) );
		delete_option( 'goldseam_monitor' );
		delete_transient( 'goldseam_rate_window' );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, '%goldseam_visitor_%' ) );
		wp_cache_flush();
		$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
		wp_set_current_user( 0 );
	}

	protected function tearDown(): void {
		delete_option( 'goldseam_monitor' );
	}

	/**
	 * Send a report body.
	 *
	 * @param string $body    Raw body.
	 * @param array  $headers Headers.
	 * @return WP_REST_Response
	 */
	private function send( $body, array $headers = array() ) {
		$request = new WP_REST_Request( 'POST', '/goldseam/v1/browser' );
		$request->set_header( 'content-type', 'text/plain' );
		$request->set_header( 'origin', home_url() );
		$request->set_header( 'user-agent', 'Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0' );
		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}
		$request->set_body( $body );
		return rest_do_request( $request );
	}

	/**
	 * A report body from a theme script.
	 *
	 * @param int $n Reports.
	 * @return string
	 */
	private function body( $n = 1 ) {
		$reports = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$reports[] = array(
				'type'    => 'TypeError',
				'message' => 'Cannot read properties of undefined (reading x' . $i . ')',
				'stack'   => "TypeError: x\n    at renderRow" . $i . ' (' . content_url( 'themes/harborline/assets/js/main.js' ) . '?ver=2:77:31)',
				'page'    => home_url( '/shop/?q=secret' ),
			);
		}
		return (string) wp_json_encode( array( 'reports' => $reports ) );
	}

	/**
	 * All issues.
	 *
	 * @return array[]
	 */
	private function issues() {
		return ( new Issue_Store() )->query( array( 'limit' => 50 ) );
	}

	public function test_same_origin_report_is_stored_and_blamed_on_the_theme() {
		$response = $this->send( $this->body() );
		$this->assertSame( 202, $response->get_status() );
		$issues = $this->issues();
		$this->assertCount( 1, $issues );
		$this->assertSame( 'js', $issues[0]['source'] );
		$this->assertSame( 'theme:harborline', $issues[0]['component'] );
		$events = ( new Issue_Store() )->events( (int) $issues[0]['id'] );
		$this->assertSame( 'Firefox 133', $events[0]['payload']['browser']['browser'] );
		$this->assertStringNotContainsString( 'secret', wp_json_encode( $events[0]['payload'] ) );
		$this->assertStringNotContainsString( '203.0.113.7', wp_json_encode( $events[0]['payload'] ) );
	}

	public function test_reports_from_another_site_are_refused() {
		$response = $this->send( $this->body(), array( 'origin' => 'https://evil.example' ) );
		$this->assertSame( 403, $response->get_status() );
		$this->assertCount( 0, $this->issues() );
	}

	public function test_referer_is_accepted_when_origin_is_missing() {
		$request = new WP_REST_Request( 'POST', '/goldseam/v1/browser' );
		$request->set_header( 'referer', home_url( '/checkout/' ) );
		$request->set_body( $this->body() );
		$this->assertSame( 202, rest_do_request( $request )->get_status() );
	}

	public function test_reports_with_no_origin_or_referer_are_refused() {
		$request = new WP_REST_Request( 'POST', '/goldseam/v1/browser' );
		$request->set_body( $this->body() );
		$this->assertSame( 403, rest_do_request( $request )->get_status() );
	}

	public function test_oversized_body_is_refused() {
		$response = $this->send( str_repeat( 'x', 70000 ) );
		$this->assertSame( 413, $response->get_status() );
	}

	public function test_malformed_body_is_refused() {
		$this->assertSame( 400, $this->send( '{not json' )->get_status() );
	}

	public function test_only_the_first_ten_reports_in_a_batch_are_read() {
		$this->send( $this->body( 25 ) );
		$this->assertCount( 10, $this->issues() );
	}

	public function test_one_visitor_cannot_send_unlimited_reports() {
		for ( $i = 0; $i < 6; $i++ ) {
			$last = $this->send( $this->body( 5 ) );
		}
		$this->assertSame( 429, $last->get_status() );
		$this->assertLessThanOrEqual( 25, ( new Issue_Store() )->count( array() ) );
	}

	public function test_endpoint_is_off_when_browser_capture_is_off() {
		update_option( 'goldseam_monitor', array( 'browser_errors' => false ) );
		$this->assertSame( 404, $this->send( $this->body() )->get_status() );
	}
}
