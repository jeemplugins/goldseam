<?php
/**
 * Reads findings for the admin screen, WP-CLI and Site Health, and records ignored findings.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- All queries target the plugin's own tables and are prepared.

/**
 * Findings queries.
 */
final class Findings_Store {

	/**
	 * Findings grouped by rule, worst first.
	 *
	 * @param int $scan_id Scan id.
	 * @return array<int,array<string,mixed>>
	 */
	public static function groups( $scan_id ) {
		global $wpdb;
		$findings = Installer::table( 'findings' );
		$ignores  = Installer::table( 'ignores' );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT f.rule_group, f.severity, f.category, f.fix_type, f.lang, f.root, f.path,
					COUNT(*) AS total, SUM(CASE WHEN i.fingerprint IS NULL THEN 0 ELSE 1 END) AS ignored,
					MIN(f.line) AS first_line
				FROM %i f
				LEFT JOIN %i i ON i.fingerprint = f.fingerprint
				WHERE f.scan_id = %d
				GROUP BY f.rule_group, f.severity, f.category, f.fix_type, f.lang, f.root, f.path',
				$findings,
				$ignores,
				$scan_id
			),
			ARRAY_A
		);

		$rank   = array_flip( Rule_Catalog::SEVERITIES );
		$groups = array();

		foreach ( (array) $rows as $row ) {
			$key = $row['rule_group'];
			if ( ! isset( $groups[ $key ] ) ) {
				$info           = Rule_Catalog::classify( $key, 'error', 'format' === $row['fix_type'] );
				$groups[ $key ] = array(
					'group'    => $key,
					'title'    => $info['title'],
					'why'      => $info['why'],
					'category' => $row['category'],
					'fix_type' => $row['fix_type'],
					'severity' => $row['severity'],
					'open_sev' => '',
					'langs'    => array(),
					'files'    => array(),
					'total'    => 0,
					'ignored'  => 0,
					'first'    => ( 'parent' === $row['root'] ? __( 'parent theme', 'goldseam' ) . ' / ' : '' ) . $row['path'] . ':' . $row['first_line'],
				);
			}
			$g = &$groups[ $key ];

			if ( $rank[ $row['severity'] ] < $rank[ $g['severity'] ] ) {
				$g['severity'] = $row['severity'];
			}
			$open = (int) $row['total'] - (int) $row['ignored'];
			if ( $open > 0 && ( '' === $g['open_sev'] || $rank[ $row['severity'] ] < $rank[ $g['open_sev'] ] ) ) {
				$g['open_sev'] = $row['severity'];
			}
			$g['langs'][ $row['lang'] ]                      = true;
			$g['files'][ $row['root'] . '/' . $row['path'] ] = true;
			$g['total']                                     += (int) $row['total'];
			$g['ignored']                                   += (int) $row['ignored'];
			unset( $g );
		}

		$out = array();
		foreach ( $groups as $g ) {
			$g['open']  = $g['total'] - $g['ignored'];
			$g['langs'] = array_keys( $g['langs'] );
			$g['files'] = count( $g['files'] );
			if ( $g['open'] > 0 ) {
				$g['severity'] = $g['open_sev'];
			}
			unset( $g['open_sev'] );
			$out[] = $g;
		}

		usort(
			$out,
			static function ( $a, $b ) use ( $rank ) {
				$open = ( $b['open'] > 0 ) <=> ( $a['open'] > 0 );
				if ( 0 !== $open ) {
					return $open;
				}
				$sev = $rank[ $a['severity'] ] <=> $rank[ $b['severity'] ];
				return 0 !== $sev ? $sev : $b['total'] <=> $a['total'];
			}
		);
		return $out;
	}

	/**
	 * Totals for the overview: open groups and occurrences per severity, and the score.
	 *
	 * @param array $groups Output of groups().
	 * @return array{score:int,groups:array<string,int>,occurrences:array<string,int>,open:int,ignored:int}
	 */
	public static function totals( array $groups ) {
		$by_groups = array_fill_keys( Rule_Catalog::SEVERITIES, 0 );
		$by_count  = $by_groups;
		$open      = array();
		$ignored   = 0;

		foreach ( $groups as $g ) {
			$ignored += $g['ignored'];
			if ( $g['open'] < 1 ) {
				continue;
			}
			$open[] = $g;
			++$by_groups[ $g['severity'] ];
			$by_count[ $g['severity'] ] += $g['open'];
		}

		return array(
			'score'       => Rule_Catalog::score( $open ),
			'groups'      => $by_groups,
			'occurrences' => $by_count,
			'open'        => array_sum( $by_count ),
			'ignored'     => $ignored,
		);
	}

	/**
	 * Every location for one rule group.
	 *
	 * @param int    $scan_id Scan id.
	 * @param string $group   Rule group.
	 * @param int    $limit   Most rows to return.
	 * @return array<int,array<string,mixed>>
	 */
	public static function locations( $scan_id, $group, $limit = 500 ) {
		global $wpdb;
		$findings = Installer::table( 'findings' );
		$ignores  = Installer::table( 'ignores' );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT f.id, f.fingerprint, f.root, f.path, f.line, f.col, f.lang, f.rule, f.severity, f.message,
					i.reason AS ignore_reason, i.created_at AS ignored_at
				FROM %i f
				LEFT JOIN %i i ON i.fingerprint = f.fingerprint
				WHERE f.scan_id = %d AND f.rule_group = %s
				ORDER BY f.root DESC, f.path ASC, f.line ASC
				LIMIT %d',
				$findings,
				$ignores,
				$scan_id,
				$group,
				$limit
			),
			ARRAY_A
		);

		return array_map(
			static function ( $row ) {
				$row['id']      = (int) $row['id'];
				$row['line']    = (int) $row['line'];
				$row['col']     = (int) $row['col'];
				$row['ignored'] = null !== $row['ignore_reason'];
				return $row;
			},
			(array) $rows
		);
	}

	/**
	 * One finding row.
	 *
	 * @param int $id Finding id.
	 * @return array|null
	 */
	public static function find( $id ) {
		global $wpdb;
		$findings = Installer::table( 'findings' );
		$row      = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $findings, $id ), ARRAY_A );
		return $row ? $row : null;
	}

	/**
	 * Every finding in a scan, for export.
	 *
	 * @param int $scan_id Scan id.
	 * @return array<int,array<string,mixed>>
	 */
	public static function all( $scan_id ) {
		global $wpdb;
		$findings = Installer::table( 'findings' );
		$ignores  = Installer::table( 'ignores' );
		$rows     = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT f.severity, f.category, f.lang, f.root, f.path, f.line, f.rule, f.message, f.fix_type,
					CASE WHEN i.fingerprint IS NULL THEN 'open' ELSE 'ignored' END AS status, i.reason AS ignore_reason
				FROM %i f
				LEFT JOIN %i i ON i.fingerprint = f.fingerprint
				WHERE f.scan_id = %d
				ORDER BY f.path, f.line",
				$findings,
				$ignores,
				$scan_id
			),
			ARRAY_A
		);

		$rank = array_flip( Rule_Catalog::SEVERITIES );
		usort(
			$rows,
			static function ( $a, $b ) use ( $rank ) {
				return $rank[ $a['severity'] ] <=> $rank[ $b['severity'] ];
			}
		);
		return $rows;
	}

	/**
	 * Ignore findings, keeping the reason.
	 *
	 * @param string[] $fingerprints Fingerprints.
	 * @param string   $reason       Why the owner ignores them.
	 * @param int      $user_id      User.
	 * @return int Rows written.
	 */
	public static function ignore( array $fingerprints, $reason, $user_id ) {
		global $wpdb;
		$table = Installer::table( 'ignores' );
		$count = 0;
		foreach ( array_unique( $fingerprints ) as $fingerprint ) {
			if ( ! preg_match( '/^[a-f0-9]{40}$/', $fingerprint ) ) {
				continue;
			}
			$count += (int) $wpdb->replace(
				$table,
				array(
					'fingerprint' => $fingerprint,
					'reason'      => $reason,
					'user_id'     => (int) $user_id,
					'created_at'  => gmdate( 'Y-m-d H:i:s' ),
				)
			);
		}
		return $count;
	}

	/**
	 * Reopen ignored findings.
	 *
	 * @param string[] $fingerprints Fingerprints.
	 * @return int Rows removed.
	 */
	public static function unignore( array $fingerprints ) {
		global $wpdb;
		$table = Installer::table( 'ignores' );
		$count = 0;
		foreach ( array_unique( $fingerprints ) as $fingerprint ) {
			if ( preg_match( '/^[a-f0-9]{40}$/', $fingerprint ) ) {
				$count += (int) $wpdb->delete( $table, array( 'fingerprint' => $fingerprint ) );
			}
		}
		return $count;
	}
}
