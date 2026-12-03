<?php
/**
 * Adds a theme code test to Tools > Site Health.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam;

defined( 'ABSPATH' ) || exit;

/**
 * Site Health test. It reports the stored result of the last scan and never scans by itself.
 */
final class Site_Health {

	/**
	 * Register the test.
	 *
	 * @param array $tests Tests.
	 * @return array
	 */
	public static function register( $tests ) {
		$tests['direct']['goldseam_theme_code'] = array(
			'label' => __( 'Theme code health', 'goldseam' ),
			'test'  => array( __CLASS__, 'run' ),
		);
		return $tests;
	}

	/**
	 * Build the result.
	 *
	 * @return array
	 */
	public static function run() {
		$base = array(
			'label'       => '',
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Security', 'goldseam' ),
				'color' => 'blue',
			),
			'description' => '',
			'actions'     => sprintf(
				'<p><a href="%s">%s</a></p>',
				esc_url( Admin_Page::url() ),
				esc_html__( 'Open Code Health', 'goldseam' )
			),
			'test'        => 'goldseam_theme_code',
		);

		$scan_id = Scanner::latest_id();
		$scan    = $scan_id ? Scanner::get( $scan_id ) : null;
		$theme   = wp_get_theme();

		if ( ! $scan || $scan['theme'] !== $theme->get_stylesheet() ) {
			$base['status']      = 'recommended';
			$base['label']       = __( 'Your active theme has not been scanned', 'goldseam' );
			$base['description'] = '<p>' . esc_html__( 'Scan the theme to find security holes and errors in its code.', 'goldseam' ) . '</p>';
			return $base;
		}

		$totals = Findings_Store::totals( Findings_Store::groups( $scan_id ) );
		$crit   = $totals['groups']['critical'];
		$high   = $totals['groups']['high'];

		if ( $crit > 0 ) {
			$base['status'] = 'critical';
			/* translators: %d: number of issues. */
			$base['label'] = sprintf( _n( 'Your theme has %d critical code problem', 'Your theme has %d critical code problems', $crit, 'goldseam' ), $crit );
		} elseif ( $high > 0 ) {
			$base['status'] = 'recommended';
			/* translators: %d: number of issues. */
			$base['label'] = sprintf( _n( 'Your theme has %d high-severity code problem', 'Your theme has %d high-severity code problems', $high, 'goldseam' ), $high );
		} else {
			$base['label'] = __( 'No critical or high-severity problems in your theme code', 'goldseam' );
		}

		$base['description'] = '<p>' . esc_html(
			sprintf(
				/* translators: 1: score, 2: date. */
				__( 'Code health score %1$d out of 100, from the scan on %2$s.', 'goldseam' ),
				$totals['score'],
				wp_date( get_option( 'date_format' ), strtotime( $scan['started_at'] . ' UTC' ) )
			)
		) . '</p>';
		return $base;
	}
}
