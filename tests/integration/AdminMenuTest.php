<?php
/**
 * Admin menu: a top-level Goldseam menu with Issues first.
 *
 * @package Goldseam
 */

use Jeem\Goldseam\Admin_Page;
use PHPUnit\Framework\TestCase;

/**
 * Admin menu tests.
 */
final class AdminMenuTest extends TestCase {

	protected function setUp(): void {
		global $menu, $submenu;
		$menu    = array();
		$submenu = array();
		wp_set_current_user( 1 );
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		Admin_Page::menu();
	}

	public function test_top_level_menu_opens_issues() {
		global $menu;
		$slugs = array_column( $menu, 2 );
		$this->assertContains( 'goldseam', $slugs );
		$item  = array_values( $menu )[ array_search( 'goldseam', $slugs, true ) ];
		$this->assertSame( 'Goldseam', $item[0] );
		$this->assertStringStartsWith( 'data:image/svg+xml;base64,', $item[6] );
	}

	public function test_submenu_lists_issues_then_code_health() {
		global $submenu;
		$this->assertSame( array( 'goldseam', 'goldseam-code-health' ), array_column( $submenu['goldseam'], 2 ) );
		$this->assertSame( array( 'Issues', 'Code Health' ), array_column( $submenu['goldseam'], 0 ) );
	}

	public function test_urls_point_at_each_screen() {
		$this->assertSame( admin_url( 'admin.php?page=goldseam' ), Admin_Page::issues_url() );
		$this->assertSame( admin_url( 'admin.php?page=goldseam-code-health' ), Admin_Page::url() );
	}

	public function test_issues_shell_tells_the_script_which_screen_it_is() {
		ob_start();
		Admin_Page::render_issues();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'id="goldseam-app"', $html );
		$this->assertStringContainsString( 'data-screen="issues"', $html );
		$this->assertStringContainsString( '<h1', $html );
	}
}
