<?php
/**
 * Printing the browser capture script.
 *
 * @package Goldseam
 */

use PHPUnit\Framework\TestCase;

/**
 * Browser script tests.
 */
final class BrowserScriptTest extends TestCase {

	protected function tearDown(): void {
		delete_option( 'goldseam_monitor' );
	}

	/**
	 * Output of wp_head.
	 *
	 * @return string
	 */
	private function head() {
		ob_start();
		do_action( 'wp_head' );
		return (string) ob_get_clean();
	}

	public function test_script_and_config_are_printed_in_the_head() {
		$html = $this->head();
		$this->assertStringContainsString( 'goldseamBrowser', $html );
		$this->assertStringContainsString( str_replace( '/', '\\/', rest_url( 'goldseam/v1/browser' ) ), $html );
		$this->assertStringContainsString( "addEventListener( 'unhandledrejection'", $html );
	}

	public function test_script_comes_before_other_head_output() {
		add_action(
			'wp_head',
			static function () {
				echo '<!-- other-plugin -->';
			},
			1
		);
		$html = $this->head();
		$this->assertLessThan( strpos( $html, '<!-- other-plugin -->' ), strpos( $html, 'goldseamBrowser' ) );
	}

	public function test_nothing_is_printed_when_browser_capture_is_off() {
		update_option( 'goldseam_monitor', array( 'browser_errors' => false ) );
		$this->assertStringNotContainsString( 'goldseamBrowser', $this->head() );
	}

	public function test_consent_and_sample_settings_reach_the_script() {
		update_option(
			'goldseam_monitor',
			array(
				'require_consent' => true,
				'browser_sample'  => 0.25,
			)
		);
		$html = $this->head();
		$this->assertStringContainsString( '"consent":true', $html );
		$this->assertStringContainsString( '"sample":0.25', $html );
	}
}
