<?php
/**
 * Context helpers that need no WordPress.
 *
 * @package Goldseam
 */

use Jeem\Goldseam\Monitor\Context;
use PHPUnit\Framework\TestCase;

/**
 * Context tests.
 */
final class ContextTest extends TestCase {

	/**
	 * Configuration files hold database passwords and salts: their lines are never stored.
	 *
	 * @dataProvider secret_files
	 *
	 * @param string $file Path.
	 */
	public function test_configuration_files_are_secret( $file ) {
		$this->assertTrue( Context::is_secret_file( $file ) );
	}

	/**
	 * Secret files.
	 *
	 * @return array<string,array{0:string}>
	 */
	public function secret_files() {
		return array(
			'wp-config'        => array( '/srv/www/wp-config.php' ),
			'upper case'       => array( '/srv/www/WP-CONFIG.PHP' ),
			'environment copy' => array( '/srv/www/wp-config-staging.php' ),
			'local config'     => array( '/srv/www/wp-config-local.php' ),
		);
	}

	public function test_ordinary_code_is_not_secret() {
		$this->assertFalse( Context::is_secret_file( '/srv/www/wp-content/plugins/shop/config.php' ) );
		$this->assertFalse( Context::is_secret_file( '/srv/www/wp-includes/functions.php' ) );
	}
}
