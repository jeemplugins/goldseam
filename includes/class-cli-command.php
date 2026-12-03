<?php
/**
 * WP-CLI commands.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam;

use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Scan the active theme from the command line.
 */
final class Cli_Command {

	/**
	 * Scan the active theme and print a summary.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 * ---
	 *
	 * [--severity=<severity>]
	 * : Only show rule groups at or above this severity.
	 * ---
	 * default: low
	 * options:
	 *   - critical
	 *   - high
	 *   - medium
	 *   - low
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp goldseam scan
	 *     wp goldseam scan --severity=high --format=json
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 * @return void
	 */
	public function scan( $args, $assoc_args ) {
		unset( $args );
		$format   = isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table';
		$min      = isset( $assoc_args['severity'] ) ? $assoc_args['severity'] : 'low';
		$progress = null;
		$last     = 0;

		$scan_id = Scanner::run_all(
			0,
			static function ( $p ) use ( &$progress, &$last, $format ) {
				if ( 'table' !== $format ) {
					return;
				}
				if ( ! $progress ) {
					$progress = \WP_CLI\Utils\make_progress_bar( 'Scanning theme files', max( 1, $p['files_total'] ) );
				}
				$progress->tick( max( 0, $p['files_done'] - $last ) );
				$last = $p['files_done'];
			}
		);
		if ( $progress ) {
			$progress->finish();
		}
		if ( is_wp_error( $scan_id ) ) {
			WP_CLI::error( $scan_id->get_error_message() );
		}

		$this->print_groups( $scan_id, $min, $format );
	}

	/**
	 * Show results of the latest scan without scanning again.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 * ---
	 *
	 * [--severity=<severity>]
	 * : Only show rule groups at or above this severity.
	 * ---
	 * default: low
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 * @return void
	 */
	public function report( $args, $assoc_args ) {
		unset( $args );
		$scan_id = Scanner::latest_id();
		if ( ! $scan_id ) {
			WP_CLI::error( 'No completed scan yet. Run: wp goldseam scan' );
		}
		$this->print_groups(
			$scan_id,
			isset( $assoc_args['severity'] ) ? $assoc_args['severity'] : 'low',
			isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table'
		);
	}

	/**
	 * Print groups and totals.
	 *
	 * @param int    $scan_id Scan id.
	 * @param string $min     Lowest severity to show.
	 * @param string $format  Format.
	 * @return void
	 */
	private function print_groups( $scan_id, $min, $format ) {
		$rank   = array_flip( Rule_Catalog::SEVERITIES );
		$min    = isset( $rank[ $min ] ) ? $rank[ $min ] : 3;
		$groups = Findings_Store::groups( $scan_id );
		$totals = Findings_Store::totals( $groups );

		$rows = array();
		foreach ( $groups as $g ) {
			if ( $g['open'] < 1 || $rank[ $g['severity'] ] > $min ) {
				continue;
			}
			$rows[] = array(
				'severity' => $g['severity'],
				'category' => $g['category'],
				'issue'    => $g['title'],
				'count'    => $g['open'],
				'files'    => $g['files'],
				'first'    => $g['first'],
				'fix'      => $g['fix_type'],
				'rule'     => $g['group'],
			);
		}

		if ( 'json' === $format ) {
			WP_CLI::line(
				(string) wp_json_encode(
					array(
						'scan'   => $scan_id,
						'totals' => $totals,
						'groups' => $rows,
					),
					JSON_PRETTY_PRINT
				)
			);
			return;
		}

		WP_CLI\Utils\format_items( $format, $rows, array( 'severity', 'category', 'issue', 'count', 'files', 'first', 'fix' ) );
		if ( 'table' === $format ) {
			WP_CLI::line(
				sprintf(
					'Score %d/100. Open rule groups: %d critical, %d high, %d medium, %d low. %d findings ignored.',
					$totals['score'],
					$totals['groups']['critical'],
					$totals['groups']['high'],
					$totals['groups']['medium'],
					$totals['groups']['low'],
					$totals['ignored']
				)
			);
		}
	}
}
