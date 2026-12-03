<?php
/**
 * Grouping errors into issues.
 *
 * @package Goldseam
 */

use Jeem\Goldseam\Monitor\Fingerprint;
use PHPUnit\Framework\TestCase;

/**
 * Fingerprint tests.
 */
final class FingerprintTest extends TestCase {

	/**
	 * Frame helper.
	 *
	 * @param string $file     Path relative to its component.
	 * @param string $function Function name.
	 * @param int    $line     Line.
	 * @param bool   $in_app   In-app frame.
	 * @return array
	 */
	private function frame( $file, $function, $line = 10, $in_app = true ) {
		return array(
			'file'     => $file,
			'function' => $function,
			'line'     => $line,
			'in_app'   => $in_app,
		);
	}

	public function test_numbers_in_messages_become_placeholders() {
		$this->assertSame(
			'Undefined array key <n> in loop <n>',
			Fingerprint::normalize_message( 'Undefined array key 42 in loop 7' )
		);
	}

	public function test_quoted_values_become_placeholders() {
		$this->assertSame(
			'Undefined index: <s> and <s>',
			Fingerprint::normalize_message( "Undefined index: 'colour' and \"size\"" )
		);
	}

	public function test_paths_and_hex_addresses_become_placeholders() {
		$this->assertSame(
			'Cannot open <path> at <hex>',
			Fingerprint::normalize_message( 'Cannot open /var/www/html/wp-content/uploads/a.txt at 0x7ffd5e8c' )
		);
	}

	public function test_memory_limit_messages_group_together() {
		$a = Fingerprint::normalize_message( 'Allowed memory size of 134217728 bytes exhausted (tried to allocate 20480 bytes)' );
		$b = Fingerprint::normalize_message( 'Allowed memory size of 268435456 bytes exhausted (tried to allocate 65536 bytes)' );
		$this->assertSame( $a, $b );
	}

	public function test_same_code_path_on_different_lines_is_one_issue() {
		$a = Fingerprint::compute( 'E_WARNING', 'plugin:shop', array( $this->frame( 'cart.php', 'shop_total', 10 ) ), 'Undefined variable $tax' );
		$b = Fingerprint::compute( 'E_WARNING', 'plugin:shop', array( $this->frame( 'cart.php', 'shop_total', 99 ) ), 'Undefined variable $tax' );
		$this->assertSame( $a, $b );
	}

	public function test_different_functions_are_different_issues() {
		$a = Fingerprint::compute( 'E_WARNING', 'plugin:shop', array( $this->frame( 'cart.php', 'shop_total' ) ), 'x' );
		$b = Fingerprint::compute( 'E_WARNING', 'plugin:shop', array( $this->frame( 'cart.php', 'shop_tax' ) ), 'x' );
		$this->assertNotSame( $a, $b );
	}

	public function test_frames_outside_the_app_do_not_change_the_issue() {
		$app  = $this->frame( 'cart.php', 'shop_total' );
		$core = $this->frame( 'wp-includes/class-wp-hook.php', 'apply_filters', 308, false );
		$a    = Fingerprint::compute( 'E_WARNING', 'plugin:shop', array( $app ), 'x' );
		$b    = Fingerprint::compute( 'E_WARNING', 'plugin:shop', array( $app, $core ), 'x' );
		$this->assertSame( $a, $b );
	}

	public function test_without_frames_the_normalised_message_decides() {
		$a = Fingerprint::compute( 'E_ERROR', 'theme:harborline', array(), 'Call to undefined function foo() in file 3' );
		$b = Fingerprint::compute( 'E_ERROR', 'theme:harborline', array(), 'Call to undefined function foo() in file 9' );
		$c = Fingerprint::compute( 'E_ERROR', 'theme:harborline', array(), 'Call to undefined function bar()' );
		$this->assertSame( $a, $b );
		$this->assertNotSame( $a, $c );
	}

	public function test_closures_group_regardless_of_their_location_suffix() {
		$a = Fingerprint::compute( 'TypeError', 'plugin:shop', array( $this->frame( 'cart.php', '{closure:/srv/www/wp-content/plugins/shop/cart.php:12}' ) ), 'x' );
		$b = Fingerprint::compute( 'TypeError', 'plugin:shop', array( $this->frame( 'cart.php', '{closure:/srv/www/wp-content/plugins/shop/cart.php:40}' ) ), 'x' );
		$this->assertSame( $a, $b );
	}

	public function test_fingerprint_is_a_40_character_hash() {
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{40}$/', Fingerprint::compute( 'E_NOTICE', 'core', array(), 'x' ) );
	}
}
