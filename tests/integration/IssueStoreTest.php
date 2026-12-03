<?php
/**
 * Storing events as issues in the WordPress database.
 *
 * @package Goldseam
 */

use Jeem\Goldseam\Installer;
use Jeem\Goldseam\Monitor\Issue_Store;
use PHPUnit\Framework\TestCase;

/**
 * Issue store tests (real WordPress database).
 */
final class IssueStoreTest extends TestCase {

	protected function setUp(): void {
		global $wpdb;
		Installer::install();
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Installer::table( 'issues' ) ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Installer::table( 'events' ) ) );
	}

	/**
	 * Minimal buffered event.
	 *
	 * @param string $fingerprint Fingerprint.
	 * @param int    $count       Count.
	 * @param string $level       Level.
	 * @return array
	 */
	private function event( $fingerprint = 'fp1', $count = 1, $level = 'warning' ) {
		return array(
			'source'      => 'php',
			'fingerprint' => str_pad( $fingerprint, 40, '0' ),
			'type'        => 'E_WARNING',
			'level'       => $level,
			'title'       => 'E_WARNING: Undefined variable $tax',
			'message'     => 'Undefined variable $tax',
			'culprit'     => 'shop_total in cart.php',
			'component'   => 'plugin:shop',
			'frames'      => array(),
			'handled'     => true,
			'count'       => $count,
		);
	}

	/**
	 * Request context.
	 *
	 * @param string $release Release of the component.
	 * @return array
	 */
	private function context( $release = 'shop@1.0.0' ) {
		return array(
			'releases' => array( 'plugin:shop' => $release ),
			'request'  => array(
				'method' => 'GET',
				'path'   => '/cart/',
			),
		);
	}

	public function test_new_fingerprint_creates_an_unresolved_issue() {
		( new Issue_Store() )->save( array( $this->event( 'a', 3 ) ), $this->context(), '2026-11-21 10:00:00' );
		$issue = ( new Issue_Store() )->find_by_fingerprint( str_pad( 'a', 40, '0' ) );
		$this->assertSame( 'unresolved', $issue['status'] );
		$this->assertSame( 3, (int) $issue['times_seen'] );
		$this->assertSame( 'plugin:shop', $issue['component'] );
		$this->assertSame( 'shop@1.0.0', $issue['last_release'] );
		$this->assertSame( '2026-11-21 10:00:00', $issue['first_seen'] );
	}

	public function test_same_fingerprint_again_updates_the_existing_issue() {
		$store = new Issue_Store();
		$store->save( array( $this->event( 'a', 2 ) ), $this->context(), '2026-11-21 10:00:00' );
		$store->save( array( $this->event( 'a', 5 ) ), $this->context(), '2026-11-21 11:30:00' );
		$issue = $store->find_by_fingerprint( str_pad( 'a', 40, '0' ) );
		$this->assertSame( 7, (int) $issue['times_seen'] );
		$this->assertSame( '2026-11-21 10:00:00', $issue['first_seen'] );
		$this->assertSame( '2026-11-21 11:30:00', $issue['last_seen'] );
		$this->assertSame( 1, $store->count( array() ) );
	}

	public function test_each_occurrence_keeps_a_sample_event_with_context() {
		$store = new Issue_Store();
		$store->save( array( $this->event( 'a' ) ), $this->context(), '2026-11-21 10:00:00' );
		$issue  = $store->find_by_fingerprint( str_pad( 'a', 40, '0' ) );
		$events = $store->events( (int) $issue['id'] );
		$this->assertCount( 1, $events );
		$this->assertSame( '/cart/', $events[0]['payload']['request']['path'] );
		$this->assertSame( 'shop@1.0.0', $events[0]['release'] );
	}

	public function test_only_the_latest_samples_are_kept_per_issue() {
		$store = new Issue_Store();
		for ( $i = 0; $i < Issue_Store::SAMPLES_PER_ISSUE + 5; $i++ ) {
			$store->save( array( $this->event( 'a' ) ), $this->context(), sprintf( '2026-11-21 10:%02d:00', $i ) );
		}
		$issue  = $store->find_by_fingerprint( str_pad( 'a', 40, '0' ) );
		$events = $store->events( (int) $issue['id'] );
		$this->assertCount( Issue_Store::SAMPLES_PER_ISSUE, $events );
		$this->assertSame( sprintf( '2026-11-21 10:%02d:00', Issue_Store::SAMPLES_PER_ISSUE + 4 ), $events[0]['created_at'] );
	}

	public function test_resolved_issue_that_comes_back_is_marked_regressed() {
		$store = new Issue_Store();
		$store->save( array( $this->event( 'a' ) ), $this->context( 'shop@1.0.0' ), '2026-11-21 10:00:00' );
		$issue = $store->find_by_fingerprint( str_pad( 'a', 40, '0' ) );
		$store->set_status( array( (int) $issue['id'] ), 'resolved' );

		$store->save( array( $this->event( 'a' ) ), $this->context( 'shop@1.1.0' ), '2026-11-22 09:00:00' );
		$issue = $store->find_by_fingerprint( str_pad( 'a', 40, '0' ) );
		$this->assertSame( 'unresolved', $issue['status'] );
		$this->assertSame( 1, (int) $issue['regressed'] );
		$this->assertSame( 'shop@1.1.0', $issue['last_release'] );
	}

	public function test_ignored_issue_stays_ignored_but_keeps_counting() {
		$store = new Issue_Store();
		$store->save( array( $this->event( 'a' ) ), $this->context(), '2026-11-21 10:00:00' );
		$issue = $store->find_by_fingerprint( str_pad( 'a', 40, '0' ) );
		$store->set_status( array( (int) $issue['id'] ), 'ignored' );
		$store->save( array( $this->event( 'a', 4 ) ), $this->context(), '2026-11-21 12:00:00' );
		$issue = $store->find_by_fingerprint( str_pad( 'a', 40, '0' ) );
		$this->assertSame( 'ignored', $issue['status'] );
		$this->assertSame( 5, (int) $issue['times_seen'] );
	}

	public function test_listing_filters_by_status_and_sorts_by_last_seen() {
		$store = new Issue_Store();
		$store->save( array( $this->event( 'a' ) ), $this->context(), '2026-11-21 10:00:00' );
		$store->save( array( $this->event( 'b', 1, 'fatal' ) ), $this->context(), '2026-11-21 11:00:00' );
		$store->save( array( $this->event( 'c' ) ), $this->context(), '2026-11-21 12:00:00' );
		$c = $store->find_by_fingerprint( str_pad( 'c', 40, '0' ) );
		$store->set_status( array( (int) $c['id'] ), 'resolved' );

		$open = $store->query( array( 'status' => 'unresolved' ) );
		$this->assertSame( array( str_pad( 'b', 40, '0' ), str_pad( 'a', 40, '0' ) ), array_column( $open, 'fingerprint' ) );
		$this->assertSame( 1, $store->count( array( 'level' => 'fatal' ) ) );
	}

	public function test_unknown_status_is_rejected() {
		$store = new Issue_Store();
		$store->save( array( $this->event( 'a' ) ), $this->context(), '2026-11-21 10:00:00' );
		$issue = $store->find_by_fingerprint( str_pad( 'a', 40, '0' ) );
		$this->assertSame( 0, $store->set_status( array( (int) $issue['id'] ), 'deleted; DROP TABLE x' ) );
	}
}
