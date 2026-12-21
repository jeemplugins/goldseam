<?php
/**
 * Turning browser error reports into events.
 *
 * @package Goldseam
 */

use Jeem\Goldseam\Monitor\Browser_Event;
use Jeem\Goldseam\Monitor\Component_Resolver;
use PHPUnit\Framework\TestCase;

/**
 * Browser event tests.
 */
final class BrowserEventTest extends TestCase {

	/**
	 * Factory for a site at https://shop.example with content in /srv/www/wp-content.
	 *
	 * @return Browser_Event
	 */
	private function factory() {
		return new Browser_Event(
			new Component_Resolver(
				array(
					'abspath'    => '/srv/www/',
					'content'    => '/srv/www/wp-content',
					'plugins'    => '/srv/www/wp-content/plugins',
					'mu_plugins' => '/srv/www/wp-content/mu-plugins',
					'themes'     => array( '/srv/www/wp-content/themes' ),
					'self'       => '/srv/www/wp-content/plugins/goldseam',
				)
			),
			'https://shop.example/wp-content',
			'/srv/www/wp-content',
			'https://shop.example/'
		);
	}

	/**
	 * Chrome-style report.
	 *
	 * @return array
	 */
	private function chrome_payload() {
		return array(
			'type'    => 'TypeError',
			'message' => "Cannot read properties of undefined (reading 'post_title')",
			'stack'   => "TypeError: Cannot read properties of undefined (reading 'post_title')\n"
				. "    at renderRow (https://shop.example/wp-content/themes/harborline/assets/js/main.js?ver=2.4.1:77:31)\n"
				. "    at Array.forEach (<anonymous>)\n"
				. "    at https://shop.example/wp-content/themes/harborline/assets/js/main.js?ver=2.4.1:75:16\n"
				. '    at c (https://shop.example/wp-includes/js/jquery/jquery.min.js?ver=3.7.1:2:25266)',
			'page'    => 'https://shop.example/shop/?colour=red&email=a@b.c',
		);
	}

	public function test_chrome_stack_is_parsed_into_frames_innermost_first() {
		$event = $this->factory()->from_payload( $this->chrome_payload(), 'Mozilla/5.0' );
		$this->assertSame( 'renderRow', $event['frames'][0]['function'] );
		$this->assertSame( 'assets/js/main.js', $event['frames'][0]['file'] );
		$this->assertSame( 77, $event['frames'][0]['line'] );
		$this->assertSame( 31, $event['frames'][0]['col'] );
		$this->assertSame( 'theme:harborline', $event['frames'][0]['component'] );
	}

	public function test_error_is_blamed_on_the_theme_not_on_jquery() {
		$event = $this->factory()->from_payload( $this->chrome_payload(), 'Mozilla/5.0' );
		$this->assertSame( 'theme:harborline', $event['component'] );
		$this->assertSame( 'js', $event['source'] );
		$this->assertSame( 'TypeError', $event['type'] );
		$this->assertSame( 'renderRow in assets/js/main.js', $event['culprit'] );
	}

	public function test_firefox_and_safari_stacks_are_parsed() {
		$payload          = $this->chrome_payload();
		$payload['stack'] = "renderRow@https://shop.example/wp-content/plugins/shop/cart.js:12:9\n@https://shop.example/wp-content/plugins/shop/cart.js:40:3";
		$event            = $this->factory()->from_payload( $payload, 'Mozilla/5.0' );
		$this->assertSame( 'renderRow', $event['frames'][0]['function'] );
		$this->assertSame( 'plugin:shop', $event['frames'][0]['component'] );
		$this->assertSame( '', $event['frames'][1]['function'] );
		$this->assertSame( 40, $event['frames'][1]['line'] );
	}

	public function test_page_url_keeps_path_and_query_keys_but_never_values() {
		$event = $this->factory()->from_payload( $this->chrome_payload(), 'Mozilla/5.0' );
		$this->assertSame( '/shop/', $event['page']['path'] );
		$this->assertSame( array( 'colour', 'email' ), $event['page']['query_keys'] );
		$this->assertStringNotContainsString( 'a@b.c', wp_json_encode_for_test( $event ) );
	}

	public function test_scripts_from_other_sites_are_not_mapped_to_local_files() {
		$payload          = $this->chrome_payload();
		$payload['stack'] = 'TypeError: x' . "\n" . '    at track (https://cdn.tracker.example/t.js:1:200)';
		$event            = $this->factory()->from_payload( $payload, 'Mozilla/5.0' );
		$this->assertSame( 'external', $event['frames'][0]['component'] );
		$this->assertSame( 'cdn.tracker.example/t.js', $event['frames'][0]['file'] );
		$this->assertFalse( $event['frames'][0]['in_app'] );
	}

	public function test_browser_os_and_device_are_read_from_the_user_agent() {
		$cases = array(
			'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36' => array( 'Chrome 131', 'Windows', 'desktop' ),
			'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1' => array( 'Safari 18', 'iOS', 'mobile' ),
			'Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0' => array( 'Firefox 133', 'Linux', 'desktop' ),
			'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.2903.70' => array( 'Edge 131', 'Windows', 'desktop' ),
			'Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/26.0 Chrome/122.0.0.0 Mobile Safari/537.36' => array( 'Samsung Internet 26', 'Android', 'mobile' ),
			'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15' => array( 'Safari 18', 'macOS', 'desktop' ),
			'Mozilla/5.0 (iPad; CPU OS 17_6 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.6 Mobile/15E148 Safari/604.1' => array( 'Safari 17', 'iOS', 'tablet' ),
		);
		foreach ( $cases as $ua => $expected ) {
			$b = Browser_Event::parse_user_agent( $ua );
			$this->assertSame( $expected, array( $b['browser'], $b['os'], $b['device'] ), $ua );
		}
	}

	public function test_same_error_from_different_browsers_is_one_issue() {
		$a = $this->factory()->from_payload( $this->chrome_payload(), 'Chrome/131.0' );
		$b = $this->factory()->from_payload( $this->chrome_payload(), 'Firefox/133.0' );
		$this->assertSame( $a['fingerprint'], $b['fingerprint'] );
	}

	public function test_opaque_cross_origin_script_error_is_rejected() {
		$this->assertNull( $this->factory()->from_payload( array( 'type' => 'Error', 'message' => 'Script error.', 'stack' => '', 'page' => 'https://shop.example/' ), 'x' ) );
	}

	public function test_payload_without_a_message_is_rejected() {
		$this->assertNull( $this->factory()->from_payload( array( 'type' => 'Error', 'stack' => 'x' ), 'x' ) );
	}

	public function test_long_fields_are_cut() {
		$payload            = $this->chrome_payload();
		$payload['message'] = str_repeat( 'm', 9000 );
		$payload['type']    = str_repeat( 't', 500 );
		$event              = $this->factory()->from_payload( $payload, 'x' );
		$this->assertLessThanOrEqual( 1000, strlen( $event['message'] ) );
		$this->assertLessThanOrEqual( 64, strlen( $event['type'] ) );
	}

	public function test_a_normal_script_frame_keeps_its_file_path_for_source_lines() {
		$event = $this->factory()->from_payload( $this->chrome_payload(), 'x' );
		$this->assertSame( '/srv/www/wp-content/themes/harborline/assets/js/main.js', $event['frames'][0]['abs'] );
	}

	/**
	 * The endpoint is public, so a forged stack must not point the source reader at
	 * wp-config.php or any other file outside the script's folder.
	 *
	 * @dataProvider unsafe_stack_urls
	 *
	 * @param string $url Script URL in the forged stack.
	 */
	public function test_forged_stack_urls_never_yield_a_readable_path( $url ) {
		$payload = array(
			'type'    => 'Error',
			'message' => 'boom',
			'stack'   => "Error: boom\n    at evil (" . $url . ':1:1)',
		);
		$event   = $this->factory()->from_payload( $payload, 'x' );
		$this->assertNotNull( $event );
		foreach ( $event['frames'] as $frame ) {
			$this->assertSame( '', $frame['abs'], $url );
			if ( 'https://shop.example/wp-content/plugins/x/x.php' !== $url ) {
				$this->assertFalse( $frame['in_app'], $url );
			}
		}
	}

	public function test_script_attribution_is_separate_from_source_read_allowlist() {
		$payload = array(
			'type'    => 'Error',
			'message' => 'boom',
			'stack'   => "Error: boom\n"
				. "    at app (https://shop.example/wp-content/plugins/shop/app.JS:10:2)\n"
				. "    at track (https://shop.example/wp-content/plugins/shop/my%20script.js:20:3)\n"
				. "    at endpoint (https://shop.example/wp-content/plugins/shop/render.php:30:4)",
		);
		$event = $this->factory()->from_payload( $payload, 'x' );
		$this->assertTrue( $event['frames'][0]['in_app'] );
		$this->assertSame( '/srv/www/wp-content/plugins/shop/app.JS', $event['frames'][0]['abs'] );
		$this->assertTrue( $event['frames'][1]['in_app'] );
		$this->assertSame( '', $event['frames'][1]['abs'] );
		$this->assertTrue( $event['frames'][2]['in_app'] );
		$this->assertSame( '', $event['frames'][2]['abs'] );
		$this->assertSame( 'plugin:shop', $event['component'] );
		$this->assertSame( 'app in app.JS', $event['culprit'] );
	}

	/**
	 * Forged script URLs.
	 *
	 * @return array<string,array{0:string}>
	 */
	public function unsafe_stack_urls() {
		return array(
			'dot-dot to wp-config'  => array( 'https://shop.example/wp-content/plugins/x/../../../wp-config.php' ),
			'dot-dot ending in .js' => array( 'https://shop.example/wp-content/themes/t/../../../wp-includes/x.js' ),
			'php file'              => array( 'https://shop.example/wp-content/plugins/x/x.php' ),
			'encoded dot-dot'       => array( 'https://shop.example/wp-content/plugins/x/%2e%2e/%2e%2e/wp-config.js' ),
			'single dot segment'    => array( 'https://shop.example/wp-content/plugins/./x/y.js' ),
		);
	}
}

/**
 * JSON for assertions, without WordPress.
 *
 * @param mixed $data Data.
 * @return string
 */
function wp_json_encode_for_test( $data ) {
	return (string) json_encode( $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
}
