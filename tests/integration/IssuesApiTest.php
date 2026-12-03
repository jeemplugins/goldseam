<?php
/**
 * REST API behind the Issues screen.
 *
 * @package Goldseam
 */

use Jeem\Goldseam\Installer;
use Jeem\Goldseam\Monitor\Issue_Store;
use PHPUnit\Framework\TestCase;

/**
 * Issues API tests.
 */
final class IssuesApiTest extends TestCase {

	protected function setUp(): void {
		global $wpdb;
		Installer::install();
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Installer::table( 'issues' ) ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Installer::table( 'events' ) ) );

		$store = new Issue_Store();
		foreach ( array( 'a' => 'warning', 'b' => 'fatal', 'c' => 'error' ) as $fp => $level ) {
			$store->save(
				array(
					array(
						'source'      => 'php',
						'fingerprint' => str_pad( $fp, 40, '0' ),
						'type'        => 'E_WARNING',
						'level'       => $level,
						'title'       => 'Issue ' . $fp,
						'message'     => 'Message ' . $fp,
						'culprit'     => 'fn in file.php',
						'component'   => 'plugin:shop',
						'frames'      => array(
							array(
								'file'      => 'file.php',
								'line'      => 3,
								'function'  => 'fn',
								'component' => 'plugin:shop',
								'in_app'    => true,
							),
						),
						'handled'     => true,
						'count'       => 1,
					),
				),
				array( 'releases' => array( 'plugin:shop' => 'shop@1.0' ) ),
				'2026-11-21 1' . ord( $fp ) % 10 . ':00:00'
			);
		}
		wp_set_current_user( 1 );
	}

	/**
	 * Call the API.
	 *
	 * @param string $method Method.
	 * @param string $route  Route under goldseam/v1.
	 * @param array  $params Params.
	 * @return WP_REST_Response
	 */
	private function api( $method, $route, array $params = array() ) {
		$request = new WP_REST_Request( $method, '/goldseam/v1' . $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_do_request( $request );
	}

	public function test_list_returns_issues_and_total() {
		$data = $this->api( 'GET', '/issues' )->get_data();
		$this->assertSame( 3, $data['total'] );
		$this->assertCount( 3, $data['items'] );
		$this->assertArrayHasKey( 'times_seen', $data['items'][0] );
	}

	public function test_list_filters_by_level() {
		$data = $this->api( 'GET', '/issues', array( 'level' => 'fatal' ) )->get_data();
		$this->assertSame( array( 'Issue b' ), array_column( $data['items'], 'title' ) );
	}

	public function test_detail_includes_sample_events_with_frames() {
		$id   = (int) $this->api( 'GET', '/issues' )->get_data()['items'][0]['id'];
		$data = $this->api( 'GET', '/issues/' . $id )->get_data();
		$this->assertSame( $id, (int) $data['issue']['id'] );
		$this->assertSame( 'fn', $data['events'][0]['payload']['frames'][0]['function'] );
	}

	public function test_status_can_be_changed_in_bulk() {
		$ids  = array_map( 'intval', array_column( $this->api( 'GET', '/issues' )->get_data()['items'], 'id' ) );
		$data = $this->api(
			'POST',
			'/issues/status',
			array(
				'ids'    => array_slice( $ids, 0, 2 ),
				'status' => 'resolved',
			)
		)->get_data();
		$this->assertSame( 2, $data['updated'] );
		$this->assertSame( 1, $this->api( 'GET', '/issues', array( 'status' => 'unresolved' ) )->get_data()['total'] );
	}

	public function test_invalid_status_is_rejected_by_validation() {
		$response = $this->api(
			'POST',
			'/issues/status',
			array(
				'ids'    => array( 1 ),
				'status' => 'deleted',
			)
		);
		$this->assertSame( 400, $response->get_status() );
	}

	public function test_summary_counts_open_issues_by_level() {
		$data = $this->api( 'GET', '/issues/summary' )->get_data();
		$this->assertSame( 3, $data['open'] );
		$this->assertSame( 1, $data['levels']['fatal'] );
	}

	public function test_list_filters_by_component() {
		$this->assertSame( 3, $this->api( 'GET', '/issues', array( 'component' => 'plugin:shop' ) )->get_data()['total'] );
		$this->assertSame( 0, $this->api( 'GET', '/issues', array( 'component' => 'theme:other' ) )->get_data()['total'] );
	}

	public function test_summary_groups_open_issues_by_source() {
		$data = $this->api( 'GET', '/issues/summary' )->get_data();
		$this->assertSame(
			array(
				array(
					'id'    => 'plugin:shop',
					'type'  => 'plugin',
					'name'  => 'shop',
					'count' => 3,
				),
			),
			$data['components']
		);
	}

	public function test_settings_can_be_saved() {
		$response = $this->api(
			'POST',
			'/issues/settings',
			array(
				'browser_errors'     => false,
				'require_consent'    => true,
				'include_deprecated' => true,
				'retention_days'     => 14,
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$saved = \Jeem\Goldseam\Monitor\Settings::get();
		$this->assertFalse( $saved['browser_errors'] );
		$this->assertTrue( $saved['require_consent'] );
		$this->assertSame( 14, $saved['retention_days'] );
		$this->assertSame( E_DEPRECATED, $saved['php_levels'] & E_DEPRECATED );
		$this->assertTrue( $response->get_data()['include_deprecated'] );
		delete_option( 'goldseam_monitor' );
	}

	public function test_settings_reject_out_of_range_values() {
		$this->assertSame( 400, $this->api( 'POST', '/issues/settings', array( 'browser_sample' => 2 ) )->get_status() );
		$this->assertSame( 400, $this->api( 'POST', '/issues/settings', array( 'retention_days' => 0 ) )->get_status() );
	}

	public function test_old_issues_are_purged_after_retention() {
		$removed = ( new Issue_Store() )->purge( 30, '2026-12-31 12:00:00' );
		$this->assertSame( 3, $removed );
		$this->assertSame( 0, $this->api( 'GET', '/issues' )->get_data()['total'] );
	}

	public function test_subscribers_and_visitors_cannot_read_issues() {
		$sub = wp_insert_user(
			array(
				'user_login' => 'mw_sub_' . wp_rand(),
				'user_pass'  => wp_generate_password(),
				'role'       => 'subscriber',
			)
		);
		foreach ( array( $sub, 0 ) as $user ) {
			wp_set_current_user( $user );
			$this->assertContains( $this->api( 'GET', '/issues' )->get_status(), array( 401, 403 ) );
			$this->assertContains( $this->api( 'POST', '/issues/status', array( 'ids' => array( 1 ), 'status' => 'resolved' ) )->get_status(), array( 401, 403 ) );
			$this->assertContains( $this->api( 'POST', '/issues/settings', array( 'browser_errors' => false ) )->get_status(), array( 401, 403 ) );
		}
		wp_delete_user( $sub );
	}
}
