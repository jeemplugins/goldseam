<?php
/**
 * Attributing files to plugins, themes and core.
 *
 * @package Goldseam
 */

use Jeem\Goldseam\Monitor\Component_Resolver;
use PHPUnit\Framework\TestCase;

/**
 * Component resolver tests.
 */
final class ComponentResolverTest extends TestCase {

	/**
	 * Resolver for a typical install.
	 *
	 * @return Component_Resolver
	 */
	private function resolver() {
		return new Component_Resolver(
			array(
				'abspath'    => '/srv/www/',
				'content'    => '/srv/www/wp-content',
				'plugins'    => '/srv/www/wp-content/plugins',
				'mu_plugins' => '/srv/www/wp-content/mu-plugins',
				'themes'     => array( '/srv/www/wp-content/themes' ),
				'self'       => '/srv/www/wp-content/plugins/goldseam',
			)
		);
	}

	public function test_plugin_file_belongs_to_its_plugin() {
		$c = $this->resolver()->resolve( '/srv/www/wp-content/plugins/shop/includes/cart.php' );
		$this->assertSame( 'plugin:shop', $c['id'] );
		$this->assertSame( 'plugin', $c['type'] );
		$this->assertSame( 'shop', $c['slug'] );
		$this->assertSame( 'includes/cart.php', $c['relative'] );
		$this->assertTrue( $c['in_app'] );
	}

	public function test_single_file_plugin_uses_file_name_as_slug() {
		$c = $this->resolver()->resolve( '/srv/www/wp-content/plugins/hello.php' );
		$this->assertSame( 'plugin:hello', $c['id'] );
		$this->assertSame( 'hello.php', $c['relative'] );
	}

	public function test_theme_file_belongs_to_its_theme() {
		$c = $this->resolver()->resolve( '/srv/www/wp-content/themes/harborline/inc/ajax.php' );
		$this->assertSame( 'theme:harborline', $c['id'] );
		$this->assertSame( 'inc/ajax.php', $c['relative'] );
		$this->assertTrue( $c['in_app'] );
	}

	public function test_mu_plugin_and_drop_in_are_recognised() {
		$this->assertSame( 'mu-plugin:cache-tweaks', $this->resolver()->resolve( '/srv/www/wp-content/mu-plugins/cache-tweaks.php' )['id'] );
		$this->assertSame( 'dropin:object-cache.php', $this->resolver()->resolve( '/srv/www/wp-content/object-cache.php' )['id'] );
	}

	public function test_core_files_are_not_in_app() {
		$c = $this->resolver()->resolve( '/srv/www/wp-includes/class-wp-hook.php' );
		$this->assertSame( 'core', $c['id'] );
		$this->assertSame( 'wp-includes/class-wp-hook.php', $c['relative'] );
		$this->assertFalse( $c['in_app'] );
	}

	public function test_bundled_vendor_code_is_attributed_but_not_in_app() {
		$c = $this->resolver()->resolve( '/srv/www/wp-content/plugins/shop/vendor/guzzle/src/Client.php' );
		$this->assertSame( 'plugin:shop', $c['id'] );
		$this->assertFalse( $c['in_app'] );
	}

	public function test_goldseam_itself_is_never_in_app() {
		$c = $this->resolver()->resolve( '/srv/www/wp-content/plugins/goldseam/includes/monitor/class-error-handler.php' );
		$this->assertSame( 'plugin:goldseam', $c['id'] );
		$this->assertFalse( $c['in_app'] );
	}

	public function test_windows_paths_are_normalised() {
		$r = new Component_Resolver(
			array(
				'abspath'    => 'C:\\www\\',
				'content'    => 'C:\\www\\wp-content',
				'plugins'    => 'C:\\www\\wp-content\\plugins',
				'mu_plugins' => 'C:\\www\\wp-content\\mu-plugins',
				'themes'     => array( 'C:\\www\\wp-content\\themes' ),
				'self'       => 'C:\\www\\wp-content\\plugins\\goldseam',
			)
		);
		$this->assertSame( 'plugin:shop', $r->resolve( 'C:\\www\\wp-content\\plugins\\shop\\cart.php' )['id'] );
	}

	public function test_files_outside_wordpress_are_unknown() {
		$c = $this->resolver()->resolve( '/usr/share/php/Foo.php' );
		$this->assertSame( 'unknown', $c['id'] );
		$this->assertSame( 'Foo.php', $c['relative'] );
		$this->assertFalse( $c['in_app'] );
	}
}
