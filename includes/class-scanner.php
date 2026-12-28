<?php
/**
 * Runs scans in small batches so they finish on shared hosting.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Scan orchestrator.
 *
 * A scan is a queue of theme files stored in an option. Each step request takes files off the
 * queue until it has used about eight seconds, so no request comes near a typical 30-second
 * limit. Results for each file are cached by content hash, so unchanged files are not
 * re-analysed on the next scan. Nothing in this class writes to the theme.
 *
 * A theme file can crash PHP while it is analysed (out of memory, time limit). The file being
 * worked on is noted in an option first, so the next batch can skip it instead of crashing on
 * it again for ever.
 */
final class Scanner {

	const STEP_SECONDS   = 8;
	const STEP_MAX_FILES = 40;
	const STALE_SECONDS  = 120;
	const KEEP_SCANS     = 3;
	const CACHE_DAYS     = 30;

	/**
	 * Engines in run order. The syntax engine runs first so the others can skip broken files.
	 *
	 * @return Engines\Engine[]
	 */
	public static function engines() {
		return array(
			new Engines\Php_Syntax_Engine(),
			new Engines\Php_Rules_Engine(),
			new Engines\Phpcs_Engine(),
			new Engines\Css_Engine(),
			new Engines\Js_Engine(),
		);
	}

	/**
	 * Start a scan, or return the one already running.
	 *
	 * @param int $user_id User starting the scan.
	 * @return int|WP_Error Scan id.
	 */
	public static function start( $user_id ) {
		global $wpdb;
		$scans = Installer::table( 'scans' );

		$crashed = '';
		$running = $wpdb->get_row( $wpdb->prepare( 'SELECT id, updated_at FROM %i WHERE status = %s ORDER BY id DESC LIMIT 1', $scans, 'running' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin table.
		if ( $running ) {
			if ( time() - strtotime( $running->updated_at . ' UTC' ) < self::STALE_SECONDS ) {
				return (int) $running->id;
			}
			$wpdb->update( $scans, array( 'status' => 'abandoned' ), array( 'id' => (int) $running->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin table.
			$crashed = (string) get_option( 'goldseam_current_' . (int) $running->id, '' );
			delete_option( 'goldseam_queue_' . (int) $running->id );
			delete_option( 'goldseam_current_' . (int) $running->id );
			delete_option( 'goldseam_lock_' . (int) $running->id );
		}

		$inventory = Theme_Inventory::collect();
		$errors    = array();
		if ( '' !== $crashed ) {
			foreach ( $inventory['queue'] as $i => $item ) {
				if ( $item['root'] . '/' . $item['path'] === $crashed ) {
					$errors[] = self::crash_error( $item['path'] );
					unset( $inventory['queue'][ $i ] );
				}
			}
			$inventory['queue'] = array_values( $inventory['queue'] );
		}
		$theme = wp_get_theme();
		$now   = gmdate( 'Y-m-d H:i:s' );

		$ownership = array();
		foreach ( Theme_Inventory::roots() as $root => $info ) {
			$ownership[ $root ] = array_merge(
				array(
					'name'    => $info['theme']->get( 'Name' ),
					'slug'    => $info['theme']->get_stylesheet(),
					'version' => $info['theme']->get( 'Version' ),
				),
				Theme_Inventory::ownership( $info['theme'] )
			);
		}

		$files_by_lang = array(
			'PHP' => 0,
			'CSS' => 0,
			'JS'  => 0,
		);
		foreach ( $inventory['queue'] as $item ) {
			++$files_by_lang[ $item['lang'] ];
		}

		$summary = array(
			'themes'        => $ownership,
			'files_by_lang' => $files_by_lang,
			'skipped'       => array_slice( $inventory['skipped'], 0, 200 ),
			'skipped_count' => count( $inventory['skipped'] ),
			'truncated'     => $inventory['truncated'],
			'engine_errors' => $errors,
			'cache_hits'    => 0,
			'libraries'     => Libraries::versions(),
			'php_version'   => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
			'wp_version'    => self::wp_version(),
		);

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin table.
			$scans,
			array(
				'status'        => 'running',
				'theme'         => $theme->get_stylesheet(),
				'theme_version' => (string) $theme->get( 'Version' ),
				'user_id'       => (int) $user_id,
				'started_at'    => $now,
				'updated_at'    => $now,
				'files_total'   => count( $inventory['queue'] ),
				'files_done'    => 0,
				'summary'       => wp_json_encode( $summary ),
			)
		);
		$scan_id = (int) $wpdb->insert_id;
		if ( ! $scan_id ) {
			return new WP_Error( 'goldseam_db', __( 'Could not record the scan in the database.', 'goldseam' ) );
		}

		update_option( 'goldseam_queue_' . $scan_id, $inventory['queue'], false );

		if ( ! $inventory['queue'] ) {
			self::finish( $scan_id );
		}
		return $scan_id;
	}

	/**
	 * Process the next batch of files.
	 *
	 * @param int $scan_id Scan id.
	 * @return array|WP_Error Progress.
	 */
	public static function step( $scan_id ) {
		$scan = self::get( $scan_id );
		if ( ! $scan ) {
			return new WP_Error( 'goldseam_no_scan', __( 'That scan does not exist.', 'goldseam' ), array( 'status' => 404 ) );
		}
		if ( 'running' !== $scan['status'] ) {
			return self::progress( $scan );
		}

		$loaded = Libraries::load();
		if ( is_wp_error( $loaded ) ) {
			return $loaded;
		}

		$lock = 'goldseam_lock_' . $scan_id;
		if ( ! add_option( $lock, time(), '', false ) ) {
			if ( time() - (int) get_option( $lock ) < 60 ) {
				return self::progress( $scan );
			}
			update_option( $lock, time(), false );
		}

		// A fatal error skips "finally", so free the lock at shutdown too.
		$held = true;
		register_shutdown_function(
			static function () use ( &$held, $lock ) {
				if ( $held ) {
					delete_option( $lock );
				}
			}
		);

		wp_raise_memory_limit( 'admin' );
		try {
			// Read again: another request may have finished a batch before this one got the lock.
			$scan = self::get( $scan_id );
			if ( $scan && 'running' === $scan['status'] ) {
				self::run_batch( $scan_id, $scan );
			}
		} finally {
			delete_option( $lock );
			$held = false;
		}

		$scan = self::get( $scan_id );
		if ( ! $scan ) {
			return new WP_Error( 'goldseam_no_scan', __( 'That scan does not exist.', 'goldseam' ), array( 'status' => 404 ) );
		}

		return self::progress( $scan );
	}

	/**
	 * Run a whole scan in one go. Used by WP-CLI, where there is no request time limit.
	 *
	 * @param int           $user_id  User id.
	 * @param callable|null $on_step  Called with progress after each batch.
	 * @return int|WP_Error Scan id.
	 */
	public static function run_all( $user_id, $on_step = null ) {
		$scan_id = self::start( $user_id );
		if ( is_wp_error( $scan_id ) ) {
			return $scan_id;
		}
		do {
			$progress = self::step( $scan_id );
			if ( is_wp_error( $progress ) ) {
				return $progress;
			}
			if ( $on_step ) {
				call_user_func( $on_step, $progress );
			}
		} while ( 'running' === $progress['status'] );
		return $scan_id;
	}

	/**
	 * Take files off the queue until the time or file budget runs out.
	 *
	 * @param int   $scan_id Scan id.
	 * @param array $scan    Scan row.
	 * @return void
	 */
	private static function run_batch( $scan_id, array $scan ) {
		global $wpdb;

		$queue   = (array) get_option( 'goldseam_queue_' . $scan_id, array() );
		$summary = $scan['summary'];
		$started = microtime( true );
		$done    = 0;
		$sign    = self::signature();
		$engines = self::engines();
		$roots   = Theme_Inventory::roots();
		$rows    = array();
		$current = 'goldseam_current_' . $scan_id;
		$crashed = (string) get_option( $current, '' );

		while ( $queue && $done < self::STEP_MAX_FILES && ( microtime( true ) - $started ) < self::STEP_SECONDS ) {
			$item = array_shift( $queue );
			++$done;

			if ( '' !== $crashed && $item['root'] . '/' . $item['path'] === $crashed ) {
				$summary['engine_errors'][] = self::crash_error( $item['path'] );
				continue;
			}

			$abs = File_Guard::resolve( $item['root'], $item['path'] );
			if ( '' === $abs || ! isset( $roots[ $item['root'] ] ) ) {
				continue;
			}
			$contents = file_get_contents( $abs ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local, read-only.
			if ( false === $contents ) {
				continue;
			}

			$settings = self::settings_for( $roots[ $item['root'] ]['theme'] );
			$file     = new File_Context( $item['root'], $item['path'], $abs, $item['lang'], $contents, $settings );
			$key      = sha1( $sign . wp_json_encode( $settings ) . $item['lang'] . sha1( $contents ) );
			$raw      = self::cache_get( $key );

			if ( null === $raw ) {
				$raw    = array();
				$failed = false;
				update_option( $current, $item['root'] . '/' . $item['path'], false );
				foreach ( $engines as $engine ) {
					if ( ! $engine->supports( $item['lang'] ) ) {
						continue;
					}
					try {
						$raw = array_merge( $raw, $engine->scan( $file ) );
					} catch ( \Throwable $e ) {
						$failed                     = true;
						$summary['engine_errors'][] = array(
							'path'    => $item['path'],
							'engine'  => $engine->id(),
							'message' => wp_strip_all_tags( $e->getMessage() ),
						);
					}
				}
				if ( ! $failed ) {
					self::cache_set( $key, $raw );
				}
			} else {
				++$summary['cache_hits'];
			}

			$rows = array_merge( $rows, self::to_rows( $scan_id, $file, $roots[ $item['root'] ]['theme']->get_stylesheet(), $raw ) );
		}

		delete_option( $current );
		self::insert_rows( $rows );
		update_option( 'goldseam_queue_' . $scan_id, $queue, false );

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin table.
			Installer::table( 'scans' ),
			array(
				'files_done' => (int) $scan['files_done'] + $done,
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
				'summary'    => wp_json_encode( $summary ),
			),
			array( 'id' => $scan_id )
		);

		if ( ! $queue ) {
			self::finish( $scan_id );
		}
	}

	/**
	 * Note for a file that stopped PHP while it was being analysed.
	 *
	 * @param string $path Path inside the theme.
	 * @return array{path:string,engine:string,message:string}
	 */
	private static function crash_error( $path ) {
		return array(
			'path'    => $path,
			'engine'  => 'php',
			'message' => __( 'The server ran out of memory or time on this file, so it was skipped.', 'goldseam' ),
		);
	}

	/**
	 * Turn raw engine findings into table rows.
	 *
	 * @param int          $scan_id Scan id.
	 * @param File_Context $file    File.
	 * @param string       $slug    Theme slug, used in the fingerprint.
	 * @param array        $raw     Raw findings.
	 * @return array
	 */
	private static function to_rows( $scan_id, File_Context $file, $slug, array $raw ) {
		$rows = array();
		$seen = array();
		foreach ( $raw as $finding ) {
			$class = Rule_Catalog::classify( $finding['rule'], $finding['type'], $finding['fixable'] );
			$text  = $file->line_text( $finding['line'] );
			$base  = $slug . '/' . $file->path . '|' . $finding['rule'] . '|' . $text;
			$n     = isset( $seen[ $base ] ) ? $seen[ $base ] + 1 : 0;

			$seen[ $base ] = $n;
			$is_ours       = ( 0 === strpos( $finding['rule'], 'Goldseam.' ) );

			$rows[] = array(
				$scan_id,
				sha1( $base . '|' . $n ),
				$file->root,
				$file->path,
				(int) $finding['line'],
				(int) $finding['col'],
				$file->lang,
				$is_ours ? 'goldseam' : 'phpcs',
				substr( $finding['rule'], 0, 191 ),
				substr( $class['group'], 0, 191 ),
				$class['severity'],
				$class['category'],
				$class['fix_type'],
				$finding['message'],
			);
		}
		return $rows;
	}

	/**
	 * Insert finding rows in chunks.
	 *
	 * @param array $rows Rows from to_rows().
	 * @return void
	 */
	private static function insert_rows( array $rows ) {
		global $wpdb;
		$table = Installer::table( 'findings' );
		foreach ( array_chunk( $rows, 200 ) as $chunk ) {
			$values = array();
			foreach ( $chunk as $row ) {
				$values[] = $wpdb->prepare( '(%d,%s,%s,%s,%d,%d,%s,%s,%s,%s,%s,%s,%s,%s)', $row ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $row holds exactly these 14 values.
			}
			$insert = $wpdb->prepare( 'INSERT INTO %i (scan_id,fingerprint,root,path,line,col,lang,engine,rule,rule_group,severity,category,fix_type,message) VALUES ', $table );
			$wpdb->query( $insert . implode( ',', $values ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table; the statement and every value tuple are prepared above.
		}
	}

	/**
	 * Mark a scan complete and prune old data.
	 *
	 * @param int $scan_id Scan id.
	 * @return void
	 */
	private static function finish( $scan_id ) {
		global $wpdb;
		$scans    = Installer::table( 'scans' );
		$findings = Installer::table( 'findings' );
		$cache    = Installer::table( 'cache' );

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin table.
			$scans,
			array(
				'status'      => 'complete',
				'finished_at' => gmdate( 'Y-m-d H:i:s' ),
				'updated_at'  => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $scan_id )
		);
		delete_option( 'goldseam_queue_' . $scan_id );
		update_option( 'goldseam_latest_scan', $scan_id, false );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin tables.
		// Scan ids only grow, so everything below the oldest kept scan is out of date.
		$oldest_kept = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(id) FROM (SELECT id FROM %i WHERE status = %s ORDER BY id DESC LIMIT %d) AS kept', $scans, 'complete', self::KEEP_SCANS ) );
		if ( $oldest_kept ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE scan_id < %d', $findings, $oldest_kept ) );
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id < %d AND status <> %s', $scans, $oldest_kept, 'running' ) );
		}
		// Abandoned scans never complete; drop their partial results whatever their age.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE scan_id IN (SELECT id FROM %i WHERE status = %s)', $findings, $scans, 'abandoned' ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE status = %s', $scans, 'abandoned' ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE last_used < %s', $cache, gmdate( 'Y-m-d H:i:s', time() - self::CACHE_DAYS * DAY_IN_SECONDS ) ) );
		// phpcs:enable

		/**
		 * Fires when a scan completes.
		 *
		 * @param int $scan_id Scan id.
		 */
		do_action( 'goldseam_scan_complete', $scan_id );
	}

	/**
	 * Scan row with decoded summary.
	 *
	 * @param int $scan_id Scan id.
	 * @return array|null
	 */
	public static function get( $scan_id ) {
		global $wpdb;
		$table = Installer::table( 'scans' );
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $scan_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin table.
		if ( ! $row ) {
			return null;
		}
		$row['summary'] = json_decode( (string) $row['summary'], true );
		if ( ! is_array( $row['summary'] ) ) {
			$row['summary'] = array();
		}
		return $row;
	}

	/**
	 * Most recent completed scan id, or 0.
	 *
	 * @return int
	 */
	public static function latest_id() {
		return (int) get_option( 'goldseam_latest_scan', 0 );
	}

	/**
	 * Progress payload for the admin screen.
	 *
	 * @param array $scan Scan row.
	 * @return array
	 */
	public static function progress( array $scan ) {
		$total = max( 1, (int) $scan['files_total'] );
		return array(
			'id'          => (int) $scan['id'],
			'status'      => $scan['status'],
			'files_total' => (int) $scan['files_total'],
			'files_done'  => min( (int) $scan['files_done'], (int) $scan['files_total'] ),
			'percent'     => 'complete' === $scan['status'] ? 100 : (int) floor( 100 * (int) $scan['files_done'] / $total ),
		);
	}

	/**
	 * Settings that change what the engines report for a theme.
	 *
	 * @param \WP_Theme $theme Theme.
	 * @return array{text_domains:string[],prefixes:string[],wp_version:string}
	 */
	public static function settings_for( \WP_Theme $theme ) {
		$domains = array( (string) $theme->get( 'TextDomain' ), $theme->get_stylesheet() );
		if ( $theme->parent() ) {
			// Child themes often translate strings with the parent's text domain.
			$domains[] = (string) $theme->parent()->get( 'TextDomain' );
		}
		$domains = array_values( array_unique( array_filter( $domains ) ) );

		$prefixes = array();
		foreach ( array_merge( $domains, array( $theme->get_stylesheet(), (string) $theme->get( 'Name' ) ) ) as $name ) {
			$prefix = trim( (string) preg_replace( '/[^a-z0-9_]+/', '_', strtolower( $name ) ), '_' );
			if ( preg_match( '/^[a-z][a-z0-9_]{2,}$/', $prefix ) && ! in_array( $prefix, array( 'wordpress', 'theme', 'wp' ), true ) ) {
				$prefixes[] = $prefix;
			}
		}

		return array(
			'text_domains' => $domains,
			'prefixes'     => array_values( array_unique( $prefixes ) ),
			'wp_version'   => self::wp_version(),
		);
	}

	/**
	 * WordPress major.minor version.
	 *
	 * @return string
	 */
	private static function wp_version() {
		return implode( '.', array_slice( explode( '.', get_bloginfo( 'version' ) ), 0, 2 ) );
	}

	/**
	 * Hash of everything that changes engine output, so the cache empties itself on upgrade.
	 *
	 * @return string
	 */
	private static function signature() {
		$engine_files = glob( GOLDSEAM_DIR . 'includes/engines/*.php' );
		$engine_times = array_map( 'filemtime', $engine_files ? $engine_files : array() );

		return sha1(
			GOLDSEAM_VERSION . wp_json_encode( Libraries::versions() )
			. md5_file( GOLDSEAM_DIR . 'config/theme-ruleset.xml' )
			. implode( ',', $engine_times )
			. PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION
		);
	}

	/**
	 * Cached raw findings, or null.
	 *
	 * @param string $key Cache key.
	 * @return array|null
	 */
	private static function cache_get( $key ) {
		global $wpdb;
		$table = Installer::table( 'cache' );
		$json  = $wpdb->get_var( $wpdb->prepare( 'SELECT findings FROM %i WHERE cache_key = %s', $table, $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin table.
		if ( null === $json ) {
			return null;
		}
		$wpdb->update( $table, array( 'last_used' => gmdate( 'Y-m-d H:i:s' ) ), array( 'cache_key' => $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin table.
		$data = json_decode( $json, true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Store raw findings for a file.
	 *
	 * @param string $key Cache key.
	 * @param array  $raw Raw findings.
	 * @return void
	 */
	private static function cache_set( $key, array $raw ) {
		global $wpdb;
		$wpdb->replace( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin table.
			Installer::table( 'cache' ),
			array(
				'cache_key' => $key,
				'findings'  => wp_json_encode( $raw ),
				'last_used' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
	}
}
