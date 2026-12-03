<?php
/**
 * The Goldseam admin screens: Issues and Code Health.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam;

defined( 'ABSPATH' ) || exit;

/**
 * Admin screen. The page itself is a shell; admin.js renders it from the REST API.
 */
final class Admin_Page {

	const SLUG = 'goldseam-code-health';

	const ISSUES_SLUG = 'goldseam';

	/**
	 * Menu icon: the mended bowl, one colour. WordPress repaints the fill to match the admin
	 * colour scheme.
	 */
	const ICON = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><path fill="black" fill-rule="evenodd" d="M60.0 17.6L59.5 16.8L58.2 15.9L56.5 15.2L53.9 14.5L47.6 13.4L39.4 12.6L39.1 14.9L45.6 15.3L50.5 16.0L53.7 16.9L54.6 17.4L54.8 17.9L54.5 18.4L53.6 18.8L50.1 19.7L44.7 20.4L38.2 20.8L37.6 24.9L39.8 31.5L34.4 43.3L34.8 51.5L40.3 51.5L40.3 47.6L44.0 46.0L47.6 43.7L50.8 40.9L53.6 37.6L56.4 33.2L58.4 28.3L59.6 23.2L59.9 20.1ZM33.6 12.5L22.6 12.8L13.2 13.8L9.5 14.6L6.7 15.5L4.8 16.5L4.0 17.6L4.2 21.7L5.0 26.1L6.4 30.5L8.3 34.5L11.3 38.7L14.8 42.4L18.8 45.3L21.3 46.6L23.7 47.6L23.7 51.5L28.9 51.5L28.6 42.2L33.6 31.2L31.6 25.4L32.3 21.0L23.3 20.7L15.6 20.0L10.6 18.9L9.5 18.4L9.2 17.7L9.8 17.1L11.2 16.6L16.7 15.5L24.3 14.9L33.2 14.7Z"/></svg>';

	/**
	 * Screen hook suffix.
	 *
	 * @var string
	 */
	private static $hook = '';

	/**
	 * Issues screen hook suffix.
	 *
	 * @var string
	 */
	private static $issues_hook = '';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		if ( is_multisite() ) {
			add_action( 'network_admin_menu', array( __CLASS__, 'network_menu' ) );
		}
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( GOLDSEAM_FILE ), array( __CLASS__, 'action_link' ) );
		add_filter( 'network_admin_plugin_action_links_' . plugin_basename( GOLDSEAM_FILE ), array( __CLASS__, 'action_link' ) );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );
	}

	/**
	 * Support link under the plugin description. WordPress already adds "Visit plugin site",
	 * which leads to the manual.
	 *
	 * @param string[] $links Links.
	 * @param string   $file  Plugin file.
	 * @return string[]
	 */
	public static function row_meta( $links, $file ) {
		if ( plugin_basename( GOLDSEAM_FILE ) === $file ) {
			$links[] = sprintf( '<a href="%s">%s</a>', esc_url( 'mailto:' . GOLDSEAM_SUPPORT_EMAIL ), esc_html__( 'Support', 'goldseam' ) );
		}
		return $links;
	}

	/**
	 * URL of the Code Health screen. On multisite it lives in the network admin, because
	 * themes are shared by every site.
	 *
	 * @return string
	 */
	public static function url() {
		return is_multisite()
			? network_admin_url( 'themes.php?page=' . self::SLUG )
			: admin_url( 'admin.php?page=' . self::SLUG );
	}

	/**
	 * URL of the Issues screen. Errors are recorded per site.
	 *
	 * @return string
	 */
	public static function issues_url() {
		return admin_url( 'admin.php?page=' . self::ISSUES_SLUG );
	}

	/**
	 * Top-level Goldseam menu: Issues first, then Code Health (single site only).
	 *
	 * @return void
	 */
	public static function menu() {
		$cap = Plugin::capability();
		add_menu_page(
			__( 'Issues', 'goldseam' ),
			__( 'Goldseam', 'goldseam' ),
			$cap,
			self::ISSUES_SLUG,
			array( __CLASS__, 'render_issues' ),
			'data:image/svg+xml;base64,' . base64_encode( self::ICON ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- WordPress takes SVG menu icons as base64 data URIs.
			81
		);
		self::$issues_hook = (string) add_submenu_page(
			self::ISSUES_SLUG,
			__( 'Issues', 'goldseam' ),
			__( 'Issues', 'goldseam' ),
			$cap,
			self::ISSUES_SLUG,
			array( __CLASS__, 'render_issues' )
		);
		if ( ! is_multisite() ) {
			self::$hook = (string) add_submenu_page(
				self::ISSUES_SLUG,
				__( 'Code Health', 'goldseam' ),
				__( 'Code Health', 'goldseam' ),
				$cap,
				self::SLUG,
				array( __CLASS__, 'render' )
			);
		}
	}

	/**
	 * Code Health under Themes in the network admin.
	 *
	 * @return void
	 */
	public static function network_menu() {
		self::$hook = (string) add_submenu_page(
			'themes.php',
			__( 'Code Health', 'goldseam' ),
			__( 'Code Health', 'goldseam' ),
			Plugin::capability(),
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Link from the Plugins screen.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public static function action_link( $links ) {
		if ( Plugin::user_can() ) {
			array_unshift( $links, sprintf( '<a href="%s">%s</a>', esc_url( self::url() ), esc_html__( 'Scan theme', 'goldseam' ) ) );
		}
		return $links;
	}

	/**
	 * Enqueue the screen's script and styles.
	 *
	 * @param string $hook Current screen hook.
	 * @return void
	 */
	public static function assets( $hook ) {
		if ( ! in_array( $hook, array_filter( array( self::$hook, self::$issues_hook ) ), true ) ) {
			return;
		}

		wp_enqueue_style( 'goldseam-admin', GOLDSEAM_URL . 'assets/admin.css', array(), GOLDSEAM_VERSION );
		wp_enqueue_script(
			'goldseam-admin',
			GOLDSEAM_URL . 'assets/admin.js',
			array( 'wp-api-fetch', 'wp-i18n' ),
			GOLDSEAM_VERSION,
			array( 'in_footer' => true )
		);
		wp_set_script_translations( 'goldseam-admin', 'goldseam', GOLDSEAM_DIR . 'languages' );
		wp_add_inline_script(
			'goldseam-admin',
			'window.goldseamConfig = ' . wp_json_encode(
				array(
					'siteHealthUrl' => admin_url( 'site-health.php' ),
					'themesUrl'     => admin_url( 'themes.php' ),
					'manualUrl'     => GOLDSEAM_HOME,
					'issuesUrl'     => self::issues_url(),
					'markUrl'       => GOLDSEAM_URL . 'assets/mark.svg',
					'codeHealthUrl' => self::url(),
					'supportEmail'  => GOLDSEAM_SUPPORT_EMAIL,
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Page shell.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! Plugin::user_can() ) {
			wp_die( esc_html__( 'You do not have permission to scan theme code.', 'goldseam' ) );
		}
		?>
		<div class="wrap gs-wrap">
			<h1 class="gs-title"><?php self::mark(); ?><?php esc_html_e( 'Code Health', 'goldseam' ); ?></h1>
			<p class="gs-lede"><?php esc_html_e( 'Goldseam reads your active theme\'s PHP, CSS and JavaScript and reports security holes, errors and code that breaks the WordPress Coding Standards. It never changes a file.', 'goldseam' ); ?></p>
			<div id="goldseam-app" class="gs-app" data-screen="code-health" aria-live="polite">
				<p class="gs-loading"><?php esc_html_e( 'Loading…', 'goldseam' ); ?></p>
			</div>
			<noscript><p><?php esc_html_e( 'This screen needs JavaScript. You can also run a scan with WP-CLI: wp goldseam scan', 'goldseam' ); ?></p></noscript>
		</div>
		<?php
	}

	/**
	 * Issues page shell.
	 *
	 * @return void
	 */
	public static function render_issues() {
		if ( ! Plugin::user_can() ) {
			wp_die( esc_html__( 'You do not have permission to view Goldseam issues.', 'goldseam' ) );
		}
		?>
		<div class="wrap gs-wrap">
			<h1 class="gs-title"><?php self::mark(); ?><?php esc_html_e( 'Issues', 'goldseam' ); ?></h1>
			<p class="gs-lede"><?php esc_html_e( 'PHP and browser errors on this site, grouped by what caused them. Each issue shows which plugin or theme raised it, where in the code, and how often.', 'goldseam' ); ?></p>
			<div id="goldseam-app" class="gs-app" data-screen="issues" aria-live="polite">
				<p class="gs-loading"><?php esc_html_e( 'Loading…', 'goldseam' ); ?></p>
			</div>
			<noscript><p><?php esc_html_e( 'This screen needs JavaScript.', 'goldseam' ); ?></p></noscript>
		</div>
		<?php
	}

	/**
	 * The brand mark beside the page title. Decorative.
	 *
	 * @return void
	 */
	private static function mark() {
		printf(
			'<img class="gs-mark" src="%s" alt="" width="28" height="28" />',
			esc_url( GOLDSEAM_URL . 'assets/mark.svg' )
		);
	}
}
