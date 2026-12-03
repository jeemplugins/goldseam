<?php
/**
 * End to end: real PHP errors in a separate WordPress process become issues.
 *
 * @package Goldseam
 */

use Jeem\Goldseam\Installer;
use Jeem\Goldseam\Monitor\Issue_Store;
use PHPUnit\Framework\TestCase;

/**
 * Capture tests. Each test runs WP-CLI in a child process, so handlers, shutdown and the
 * fatal path behave exactly as in a real request.
 */
final class CaptureEndToEndTest extends TestCase {

	const FIXTURE_SLUG = 'mw-fixture';

	protected function setUp(): void {
		global $wpdb;
		Installer::install();
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Installer::table( 'issues' ) ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Installer::table( 'events' ) ) );
		delete_option( 'goldseam_monitor' );
		delete_transient( 'goldseam_rate_window' );

		$dir = WP_PLUGIN_DIR . '/' . self::FIXTURE_SLUG;
		if ( ! is_dir( $dir ) ) {
			mkdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
		}
		copy( __DIR__ . '/fixtures/fixture-plugin.php', $dir . '/fixture.php' );
	}

	protected function tearDown(): void {
		delete_option( 'goldseam_monitor' );
	}

	/**
	 * Run PHP inside WordPress in a child process.
	 *
	 * @param string $code PHP code.
	 * @return string Output.
	 */
	private function wp( $code ) {
		// WP-CLI command: set GOLDSEAM_WP_CLI (for example "php /path/to/wp-cli.phar"); defaults to "wp".
		$wp_cli = getenv( 'GOLDSEAM_WP_CLI' ) ? getenv( 'GOLDSEAM_WP_CLI' ) : 'wp';
		$cmd    = sprintf(
			'%s --allow-root --path=%s eval %s 2>&1',
			$wp_cli,
			escapeshellarg( ABSPATH ),
			escapeshellarg( 'require WP_PLUGIN_DIR . "/' . self::FIXTURE_SLUG . '/fixture.php"; ' . $code )
		);
		return (string) shell_exec( $cmd ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec
	}

	/**
	 * All issues.
	 *
	 * @return array[]
	 */
	private function issues() {
		wp_cache_flush();
		return ( new Issue_Store() )->query( array( 'limit' => 50 ) );
	}

	public function test_warning_in_a_plugin_becomes_an_issue_blaming_that_plugin() {
		$this->wp( 'mw_fixture_warn(); mw_fixture_warn(); mw_fixture_warn();' );
		$issues = $this->issues();
		$this->assertCount( 1, $issues );
		$this->assertSame( 'plugin:mw-fixture', $issues[0]['component'] );
		$this->assertSame( 'warning', $issues[0]['level'] );
		$this->assertSame( 'mw_fixture_warn in fixture.php', $issues[0]['culprit'] );
		$this->assertSame( 3, (int) $issues[0]['times_seen'] );
		$this->assertSame( 'mw-fixture@1.2.3', $issues[0]['last_release'] );
	}

	public function test_fatal_error_is_recorded_even_though_the_request_dies() {
		$this->wp( 'mw_fixture_fatal();' );
		$issues = $this->issues();
		$this->assertCount( 1, $issues );
		$this->assertSame( 'fatal', $issues[0]['level'] );
		$this->assertSame( 'plugin:mw-fixture', $issues[0]['component'] );
	}

	public function test_uncaught_exception_is_recorded_once() {
		$this->wp( 'mw_fixture_throw();' );
		$issues = $this->issues();
		$this->assertCount( 1, $issues );
		$this->assertSame( 'DomainException', $issues[0]['type'] );
	}

	public function test_sample_event_carries_environment_without_personal_data() {
		$this->wp( 'mw_fixture_warn();' );
		$issue  = $this->issues()[0];
		$events = ( new Issue_Store() )->events( (int) $issue['id'] );
		$env    = $events[0]['payload']['env'];
		$this->assertSame( PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, $env['php'] );
		$this->assertSame( get_bloginfo( 'version' ), $env['wordpress'] );
		$this->assertArrayHasKey( 'theme', $env );
		$this->assertStringNotContainsString( 'admin@example.com', wp_json_encode( $events[0]['payload'] ) );
	}

	public function test_source_lines_around_the_failing_line_are_stored_for_new_issues() {
		$this->wp( 'mw_fixture_warn();' );
		$issue  = $this->issues()[0];
		$events = ( new Issue_Store() )->events( (int) $issue['id'] );
		$frame  = $events[0]['payload']['frames'][0];
		$this->assertArrayHasKey( 'context', $frame );
		$this->assertStringContainsString( 'mw_fixture_missing', implode( "\n", $frame['context'] ) );
	}

	public function test_rate_limit_caps_events_stored_per_minute() {
		update_option( 'goldseam_monitor', array( 'rate_per_minute' => 2 ) );
		$this->wp( 'mw_fixture_many_distinct( 5 );' );
		$this->assertCount( 2, $this->issues() );
	}

	public function test_php_error_capture_can_be_switched_off() {
		update_option( 'goldseam_monitor', array( 'php_errors' => false ) );
		$this->wp( 'mw_fixture_warn();' );
		$this->assertCount( 0, $this->issues() );
	}
}
