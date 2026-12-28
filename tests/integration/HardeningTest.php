<?php
/**
 * Regression tests for the 0.2.1 security and reliability fixes.
 *
 * @package Goldseam
 */

use Jeem\Goldseam\File_Context;
use Jeem\Goldseam\Installer;
use Jeem\Goldseam\Monitor\Context;
use Jeem\Goldseam\Monitor\Issue_Store;
use Jeem\Goldseam\Monitor\Monitor;
use Jeem\Goldseam\Scanner;
use Jeem\Goldseam\Theme_Inventory;
use PHPUnit\Framework\TestCase;

/**
 * Hardening tests (real WordPress).
 */
final class HardeningTest extends TestCase {

	/**
	 * Folder of the throwaway theme.
	 *
	 * @var string
	 */
	private $theme_dir = '';

	/**
	 * Theme active before the test.
	 *
	 * @var string
	 */
	private $old_theme = '';

	protected function setUp(): void {
		global $wpdb;
		Installer::install();
		foreach ( array( 'issues', 'events', 'scans', 'findings', 'cache' ) as $table ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Installer::table( $table ) ) );
		}
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, '%goldseam_%' ) );
		wp_cache_flush();
		Installer::install();
		$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
		wp_set_current_user( 0 );
	}

	protected function tearDown(): void {
		if ( '' !== $this->theme_dir ) {
			switch_theme( $this->old_theme );
			foreach ( (array) glob( $this->theme_dir . '/{,locked/}*.*', GLOB_BRACE ) as $file ) {
				if ( is_file( $file ) ) {
					unlink( $file );
				}
			}
			if ( is_dir( $this->theme_dir . '/locked' ) ) {
				chmod( $this->theme_dir . '/locked', 0755 );
				rmdir( $this->theme_dir . '/locked' );
			}
			rmdir( $this->theme_dir );
			wp_clean_themes_cache();
		}
		delete_option( 'goldseam_monitor' );
	}

	/**
	 * Create and activate a small theme.
	 *
	 * @param array<string,string> $files Name => contents.
	 * @return void
	 */
	private function use_theme( array $files ) {
		$this->old_theme = get_stylesheet();
		$this->theme_dir = get_theme_root() . '/mw-hardening';
		wp_mkdir_p( $this->theme_dir );
		$files += array(
			'style.css' => "/*\nTheme Name: MW Hardening\nVersion: 1.0\n*/\n",
			'index.php' => "<?php\n",
		);
		foreach ( $files as $name => $contents ) {
			file_put_contents( $this->theme_dir . '/' . $name, $contents );
		}
		wp_clean_themes_cache();
		switch_theme( 'mw-hardening' );
	}

	/**
	 * Send browser reports.
	 *
	 * @param array[] $reports Reports.
	 * @param string  $origin  Origin header.
	 * @return WP_REST_Response
	 */
	private function send( array $reports, $origin = '' ) {
		$request = new WP_REST_Request( 'POST', '/goldseam/v1/browser' );
		$request->set_header( 'origin', '' === $origin ? home_url() : $origin );
		$request->set_body( (string) wp_json_encode( array( 'reports' => $reports ) ) );
		return rest_do_request( $request );
	}

	/**
	 * One browser report with its own fingerprint.
	 *
	 * @param string $id      Makes the report distinct.
	 * @param string $message Message.
	 * @return array
	 */
	private function report( $id, $message = 'x is undefined' ) {
		return array(
			'type'    => 'TypeError',
			'message' => $message,
			'stack'   => 'at fn_' . $id . ' (' . content_url( 'themes/harborline/main.js' ) . ':1:1)',
			'page'    => home_url( '/checkout/?email=a@b.example' ),
		);
	}

	/**
	 * A PHP event as Event_Builder makes it.
	 *
	 * @param string $id      Makes the event distinct.
	 * @param string $message Message.
	 * @return array
	 */
	private function php_event( $id, $message = 'Undefined variable' ) {
		return array(
			'source'      => 'php',
			'type'        => 'E_WARNING',
			'level'       => 'warning',
			'message'     => $message,
			'title'       => 'E_WARNING: ' . $message,
			'culprit'     => 'x.php',
			'component'   => 'plugin:shop',
			'frames'      => array(
				array(
					'file'      => 'x.php',
					'abs'       => '',
					'line'      => 1,
					'function'  => '',
					'component' => 'plugin:shop',
					'in_app'    => true,
				),
			),
			'handled'     => true,
			'fingerprint' => sha1( $id ),
			'count'       => 1,
		);
	}

	public function test_anonymous_browser_reports_cannot_use_up_the_php_error_budget() {
		for ( $ip = 1; $ip <= 40; $ip++ ) {
			$_SERVER['REMOTE_ADDR'] = '198.51.100.' . $ip;
			$reports                = array();
			for ( $i = 0; $i < 10; $i++ ) {
				$reports[] = $this->report( $ip . '_' . $i );
			}
			$this->send( $reports );
		}
		$this->assertSame( 1, Monitor::persist( array( $this->php_event( 'real error' ) ) ) );
	}

	public function test_ipv6_visitor_cannot_get_a_new_allowance_by_changing_address() {
		for ( $i = 1; $i <= 6; $i++ ) {
			$_SERVER['REMOTE_ADDR'] = '2001:db8:1:2::' . $i;
			$reports                = array();
			for ( $n = 0; $n < 5; $n++ ) {
				$reports[] = $this->report( $i . '_' . $n );
			}
			$last = $this->send( $reports );
		}
		$this->assertSame( 429, $last->get_status() );
	}

	public function test_browser_issues_stop_at_the_storage_cap_but_known_ones_still_count() {
		global $wpdb;
		$now  = gmdate( 'Y-m-d H:i:s' );
		$rows = array();
		for ( $i = 0; $i < 1000; $i++ ) {
			$rows[] = $wpdb->prepare( "(%s,'js','x','x','x','theme:x',%s,%s)", sha1( 'cap' . $i ), $now, $now );
		}
		$this->send( array( $this->report( 'known' ) ) );
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (fingerprint,source,type,title,culprit,component,first_seen,last_seen) VALUES ', Installer::table( 'issues' ) ) . implode( ',', $rows ) );

		$this->send( array( $this->report( 'known' ), $this->report( 'new' ) ) );
		$store = new Issue_Store();
		$this->assertSame( 1001, $store->count( array( 'source' => 'js' ) ) );
		$this->assertSame( '2', $store->query( array( 'search' => 'fn_known' ) )[0]['times_seen'] );
		$this->assertSame( 1, Monitor::persist( array( $this->php_event( 'still recorded' ) ) ) );
	}

	public function test_browser_report_keeps_the_page_the_visitor_was_on() {
		$this->send( array( $this->report( 'a' ) ) );
		$store   = new Issue_Store();
		$payload = $store->events( (int) $store->query( array() )[0]['id'] )[0]['payload'];
		$this->assertSame( wp_parse_url( home_url( '/checkout/' ), PHP_URL_PATH ), $payload['request']['path'] );
		$this->assertSame( array( 'email' ), $payload['request']['query_keys'] );
		$this->assertSame( 'browser', $payload['request']['type'] );
	}

	public function test_long_message_in_a_non_latin_script_is_stored() {
		$this->send( array( $this->report( 'a', 'a' . str_repeat( 'خطأ في السلة ', 100 ) ) ) );
		$this->assertSame( 1, ( new Issue_Store() )->count( array() ) );
	}

	public function test_php_message_with_invalid_utf8_is_stored() {
		Monitor::persist( array( $this->php_event( 'latin1', "Caf\xE9 not found" ) ) );
		$this->assertSame( 1, ( new Issue_Store() )->count( array() ) );
	}

	public function test_report_from_the_admin_address_is_accepted_when_it_differs_from_the_home_address() {
		$filter = static function () {
			return 'https://admin.example.test';
		};
		add_filter( 'site_url', $filter );
		$status = $this->send( array( $this->report( 'a' ) ), 'https://admin.example.test' )->get_status();
		remove_filter( 'site_url', $filter );
		$this->assertSame( 202, $status );
	}

	public function test_component_name_from_a_visitor_never_becomes_a_file_pattern() {
		$this->assertSame( '*', Context::release( 'plugin:*' ) );
		$this->assertSame( '..', Context::release( 'plugin:..' ) );
		$this->assertStringStartsWith( 'goldseam@', Context::release( 'plugin:goldseam' ) );
	}

	public function test_credentials_in_source_lines_are_hidden() {
		$file = WP_CONTENT_DIR . '/mw-secret-fixture.php';
		file_put_contents( $file, "<?php\n\$api_key = 'sk_live_abc123';\ndefine( 'SHOP_SECRET', \"hunter2\" );\n\$opts = array( 'password' => 'pa\\'ss' );\n\$title = 'Shop';\n" );
		$event                     = $this->php_event( 'secret' );
		$event['frames'][0]['abs'] = $file;
		$event                     = Context::add_source( $event );
		unlink( $file );
		$text = implode( "\n", $event['frames'][0]['context'] );
		$this->assertStringNotContainsString( 'sk_live_abc123', $text );
		$this->assertStringNotContainsString( 'hunter2', $text );
		$this->assertStringNotContainsString( "ss'", $text );
		$this->assertStringContainsString( "\$title = 'Shop';", $text );
	}

	public function test_a_folder_php_cannot_read_does_not_stop_the_scan() {
		$this->use_theme( array() );
		mkdir( $this->theme_dir . '/locked' );
		chmod( $this->theme_dir . '/locked', 0000 );
		if ( is_readable( $this->theme_dir . '/locked' ) ) {
			$this->markTestSkipped( 'Runs as root, which can read everything.' );
		}
		$this->assertCount( 2, Theme_Inventory::collect()['queue'] );
	}

	public function test_a_file_that_crashed_the_scanner_is_skipped_next_time() {
		$this->use_theme( array( 'boom.php' => "<?php\neval( \$x );\n" ) );
		$scan_id = Scanner::start( 0 );
		// What a request killed half way through boom.php leaves behind.
		update_option( 'goldseam_current_' . $scan_id, 'theme/boom.php', false );

		$progress = Scanner::step( $scan_id );
		$this->assertSame( 'complete', $progress['status'] );
		$summary = Scanner::get( $scan_id )['summary'];
		$this->assertSame( 'boom.php', $summary['engine_errors'][0]['path'] );
		$this->assertFalse( get_option( 'goldseam_current_' . $scan_id ) );
	}

	public function test_a_crashed_file_is_also_skipped_when_a_new_scan_replaces_the_old_one() {
		global $wpdb;
		$this->use_theme( array( 'boom.php' => "<?php\n" ) );
		$old = Scanner::start( 0 );
		update_option( 'goldseam_current_' . $old, 'theme/boom.php', false );
		$wpdb->update( Installer::table( 'scans' ), array( 'updated_at' => '2020-01-01 00:00:00' ), array( 'id' => $old ) );

		$new = Scanner::start( 0 );
		$this->assertNotSame( $old, $new );
		$this->assertNotContains( 'boom.php', array_column( get_option( 'goldseam_queue_' . $new ), 'path' ) );
		$this->assertSame( 'boom.php', Scanner::get( $new )['summary']['engine_errors'][0]['path'] );
		$this->assertFalse( get_option( 'goldseam_current_' . $old ) );
	}

	public function test_line_text_never_comes_from_a_file_scanned_earlier() {
		$a = new File_Context( 'theme', 'a.php', '/a.php', 'PHP', 'from a', array() );
		$this->assertSame( 'from a', $a->line_text( 1 ) );
		unset( $a );
		$b = new File_Context( 'theme', 'b.php', '/b.php', 'PHP', 'from b', array() );
		$this->assertSame( 'from b', $b->line_text( 1 ) );
	}
}
