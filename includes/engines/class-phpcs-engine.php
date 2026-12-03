<?php
/**
 * PHP_CodeSniffer with WordPress Coding Standards, run in-process.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam\Engines;

use Jeem\Goldseam\File_Context;
use PHP_CodeSniffer\Config;
use PHP_CodeSniffer\Files\LocalFile;
use PHP_CodeSniffer\Ruleset;

defined( 'ABSPATH' ) || exit;

/**
 * Runs PHPCS the way Plugin Check does: no shell, no report classes, results read from the
 * file object. The scanned theme is untrusted input, so:
 * - only the bundled ruleset is used, never a phpcs.xml from the theme;
 * - --ignore-annotations is set, so `phpcs:ignore` comments in the theme cannot hide findings;
 * - no report is generated, which keeps PHPCS's VCS blame reports (and their shell calls) out.
 */
final class Phpcs_Engine implements Engine {

	/**
	 * Rulesets built in this request, keyed by settings hash. Building one takes about half a second.
	 *
	 * @var array<string,array{0:Config,1:Ruleset}>
	 */
	private static $rulesets = array();

	/**
	 * {@inheritDoc}
	 */
	public function id() {
		return 'phpcs';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $lang Language.
	 */
	public function supports( $lang ) {
		return 'PHP' === $lang;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param File_Context $file File.
	 */
	public function scan( File_Context $file ) {
		if ( false === $file->php_ast() ) {
			// PHPCS gives misleading results on files that do not parse; the syntax error is reported instead.
			return array();
		}

		list( $config, $ruleset ) = self::ruleset( $file->settings );

		$phpcs_file = new LocalFile( $file->abs, $ruleset, $config );
		$phpcs_file->process();

		$out = array();
		foreach ( array(
			'error'   => $phpcs_file->getErrors(),
			'warning' => $phpcs_file->getWarnings(),
		) as $type => $by_line ) {
			foreach ( $by_line as $line => $by_col ) {
				foreach ( $by_col as $col => $messages ) {
					foreach ( $messages as $message ) {
						$out[] = array(
							'line'    => (int) $line,
							'col'     => (int) $col,
							'rule'    => (string) $message['source'],
							'message' => (string) $message['message'],
							'type'    => $type,
							'fixable' => ! empty( $message['fixable'] ),
						);
					}
				}
			}
		}

		$phpcs_file->cleanUp();
		return $out;
	}

	/**
	 * Build or reuse a ruleset for the theme's text domain and prefixes.
	 *
	 * @param array<string,mixed> $settings Theme settings.
	 * @return array{0:Config,1:Ruleset}
	 */
	private static function ruleset( array $settings ) {
		$key = md5( wp_json_encode( $settings ) );
		if ( isset( self::$rulesets[ $key ] ) ) {
			return self::$rulesets[ $key ];
		}

		if ( ! defined( 'PHP_CODESNIFFER_CBF' ) ) {
			define( 'PHP_CODESNIFFER_CBF', false );
		}
		if ( ! defined( 'PHP_CODESNIFFER_VERBOSITY' ) ) {
			define( 'PHP_CODESNIFFER_VERBOSITY', 0 );
		}

		$vendor = \Jeem\Goldseam\Libraries::vendor_dir();
		$args   = array(
			'--standard=' . GOLDSEAM_DIR . 'config/theme-ruleset.xml',
			'--ignore-annotations',
			'--tab-width=4',
			'--encoding=utf-8',
			'-q',
		);

		// Temporary settings only: these are never written to a CodeSniffer.conf file.
		Config::setConfigData(
			'installed_paths',
			implode(
				',',
				array(
					$vendor . '/wp-coding-standards/wpcs',
					$vendor . '/phpcsstandards/phpcsutils',
					$vendor . '/phpcsstandards/phpcsextra',
				)
			),
			true
		);
		Config::setConfigData( 'minimum_wp_version', (string) $settings['wp_version'], true );

		$config  = new Config( $args, false );
		$ruleset = new Ruleset( $config );

		$text_domains = array_values( array_filter( (array) $settings['text_domains'] ) );
		if ( $text_domains ) {
			$ruleset->setSniffProperty(
				'WordPressCS\\WordPress\\Sniffs\\WP\\I18nSniff',
				'text_domain',
				array(
					'scope' => 'sniff',
					'value' => $text_domains,
				)
			);
		}

		$prefixes = array_values( array_filter( (array) $settings['prefixes'] ) );
		if ( $prefixes ) {
			$ruleset->setSniffProperty(
				'WordPressCS\\WordPress\\Sniffs\\NamingConventions\\PrefixAllGlobalsSniff',
				'prefixes',
				array(
					'scope' => 'sniff',
					'value' => $prefixes,
				)
			);
		}

		self::$rulesets[ $key ] = array( $config, $ruleset );
		return self::$rulesets[ $key ];
	}
}
