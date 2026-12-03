<?php
/**
 * Daily retention clean-up.
 *
 * @package Goldseam
 */

use Jeem\Goldseam\Installer;
use Jeem\Goldseam\Monitor\Issue_Store;
use PHPUnit\Framework\TestCase;

/**
 * Retention tests.
 */
final class RetentionTest extends TestCase {

	public function test_activation_schedules_a_daily_clean_up() {
		wp_clear_scheduled_hook( 'goldseam_daily' );
		Installer::activate();
		$this->assertNotFalse( wp_next_scheduled( 'goldseam_daily' ) );
	}

	public function test_daily_clean_up_removes_issues_older_than_the_retention_setting() {
		global $wpdb;
		Installer::install();
		$table = Installer::table( 'issues' );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $table ) );
		$store = new Issue_Store();
		foreach ( array( 'old' => '-40 days', 'new' => '-1 day' ) as $fp => $when ) {
			$store->save(
				array(
					array(
						'source'      => 'php',
						'fingerprint' => str_pad( $fp, 40, '0' ),
						'type'        => 'E_WARNING',
						'level'       => 'warning',
						'title'       => $fp,
						'message'     => $fp,
						'culprit'     => '',
						'component'   => 'core',
						'frames'      => array(),
						'handled'     => true,
						'count'       => 1,
					),
				),
				array(),
				gmdate( 'Y-m-d H:i:s', strtotime( $when ) )
			);
		}
		do_action( 'goldseam_daily' );
		$this->assertSame( array( 'new' ), $wpdb->get_col( $wpdb->prepare( 'SELECT title FROM %i', $table ) ) );
	}

	public function test_an_update_without_activation_still_gets_the_schedule() {
		wp_clear_scheduled_hook( 'goldseam_daily' );
		do_action( 'admin_init' );
		$this->assertNotFalse( wp_next_scheduled( 'goldseam_daily' ) );
	}

	public function test_deactivation_removes_the_schedule() {
		Installer::activate();
		Installer::deactivate();
		$this->assertFalse( wp_next_scheduled( 'goldseam_daily' ) );
	}
}
