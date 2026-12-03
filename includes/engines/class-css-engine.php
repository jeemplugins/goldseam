<?php
/**
 * CSS checks with PHP-CSS-Parser plus line-based standards checks.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam\Engines;

use Jeem\Goldseam\File_Context;
use Sabberworm\CSS\OutputFormat;
use Sabberworm\CSS\Parser;
use Sabberworm\CSS\Parsing\SourceException;
use Sabberworm\CSS\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * A curated subset of the WordPress CSS Coding Standards that can be checked in pure PHP.
 * The official rule set needs stylelint and Node.js, which shared hosting does not have.
 */
final class Css_Engine implements Engine {

	/**
	 * Prefixed properties every supported browser now handles unprefixed.
	 *
	 * @var string[]
	 */
	const OBSOLETE_PREFIXES = array(
		'-webkit-border-radius',
		'-moz-border-radius',
		'-webkit-box-shadow',
		'-moz-box-shadow',
		'-webkit-box-sizing',
		'-moz-box-sizing',
		'-webkit-transition',
		'-moz-transition',
		'-o-transition',
		'-moz-transform',
		'-o-transform',
		'-ms-transform',
		'-moz-opacity',
		'-khtml-opacity',
		'-moz-animation',
		'-o-animation',
		'-moz-border-image',
		'-o-border-image',
		'-moz-background-size',
		'-o-background-size',
	);

	const IMPORTANT_LIMIT = 10;

	/**
	 * Findings for the current file.
	 *
	 * @var array
	 */
	private $out = array();

	/**
	 * {@inheritDoc}
	 */
	public function id() {
		return 'css';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $lang Language.
	 */
	public function supports( $lang ) {
		return 'CSS' === $lang;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param File_Context $file File.
	 */
	public function scan( File_Context $file ) {
		$this->out = array();
		$css       = $file->contents;

		try {
			( new Parser( $css, Settings::create()->beStrict() ) )->parse();
		} catch ( SourceException $e ) {
			$this->add( (int) $e->getLineNumber(), 'Goldseam.CSS.SyntaxError', preg_replace( '/\s*\[line no: \d+\]\s*$/', '', $e->getMessage() ) );
		}

		try {
			$document = ( new Parser( $css ) )->parse();
			$this->check_blocks( $document );
		} catch ( \Exception $e ) {
			// The lenient parser gave up too; the strict error above already reports the file.
			unset( $e );
		}

		$this->check_text( self::strip_comments( $css ) );
		return $this->out;
	}

	/**
	 * Record a finding.
	 *
	 * @param int    $line    Line.
	 * @param string $rule    Rule code.
	 * @param string $message Message.
	 * @return void
	 */
	private function add( $line, $rule, $message ) {
		$this->out[] = array(
			'line'    => max( 1, (int) $line ),
			'col'     => 0,
			'rule'    => $rule,
			'message' => $message,
			'type'    => 'error',
			'fixable' => true,
		);
	}

	/**
	 * Duplicate properties, obsolete prefixes and empty rules.
	 *
	 * @param \Sabberworm\CSS\CSSList\Document $document Parsed stylesheet.
	 * @return void
	 */
	private function check_blocks( $document ) {
		$format = OutputFormat::createCompact();

		foreach ( $document->getAllDeclarationBlocks() as $block ) {
			$declarations = $block->getDeclarations();
			if ( ! $declarations ) {
				$this->add( (int) $block->getLineNumber(), 'Goldseam.CSS.EmptyRule', __( 'This rule has no declarations.', 'goldseam' ) );
				continue;
			}

			$seen = array();
			foreach ( $declarations as $declaration ) {
				$name  = strtolower( $declaration->getPropertyName() );
				$value = $declaration->getValue();
				$value = is_object( $value ) ? $value->render( $format ) : (string) $value;
				$key   = $name . ':' . strtolower( $value ) . ( $declaration->getIsImportant() ? '!' : '' );
				$line  = (int) $declaration->getLineNumber();

				if ( isset( $seen[ $key ] ) ) {
					$this->add(
						$line,
						'Goldseam.CSS.DuplicateProperty',
						/* translators: 1: CSS property, 2: line number. */
						sprintf( __( '%1$s is already set to the same value on line %2$d.', 'goldseam' ), $name, $seen[ $key ] )
					);
				}
				$seen[ $key ] = $line;

				if ( in_array( $name, self::OBSOLETE_PREFIXES, true ) ) {
					$this->add(
						$line,
						'Goldseam.CSS.ObsoletePrefix',
						/* translators: 1: prefixed property, 2: standard property. */
						sprintf( __( '%1$s can be removed; browsers use %2$s.', 'goldseam' ), $name, preg_replace( '/^-[a-z]+-/', '', $name ) )
					);
				}
			}
		}
	}

	/**
	 * Line-based checks: indentation, hex colours, !important and @import.
	 *
	 * @param string $css Stylesheet with comments blanked out.
	 * @return void
	 */
	private function check_text( $css ) {
		$lines     = preg_split( '/\r\n|\r|\n/', $css );
		$important = array();
		$spaces    = array();

		foreach ( $lines as $i => $text ) {
			$line = $i + 1;

			if ( preg_match( '/^ {2,}\S/', $text ) ) {
				$spaces[] = $line;
			}

			if ( preg_match( '/^\s*@import\b/i', $text ) ) {
				$this->add( $line, 'Goldseam.CSS.ImportRule', __( 'Stylesheet loaded with @import.', 'goldseam' ) );
			}

			if ( preg_match_all( '/!\s*important/i', $text, $m ) ) {
				$important = array_merge( $important, array_fill( 0, count( $m[0] ), $line ) );
			}

			foreach ( self::declaration_values( $text ) as $value ) {
				if ( ! preg_match_all( '/#([0-9a-fA-F]{6}|[0-9a-fA-F]{3})\b/', $value, $hexes ) ) {
					continue;
				}
				foreach ( $hexes[1] as $hex ) {
					$better = strtolower( $hex );
					if ( 6 === strlen( $better ) && $better[0] === $better[1] && $better[2] === $better[3] && $better[4] === $better[5] ) {
						$better = $better[0] . $better[2] . $better[4];
					}
					if ( $better !== $hex ) {
						/* translators: 1: colour as written, 2: preferred form. */
						$this->add( $line, 'Goldseam.CSS.HexFormat', sprintf( __( '#%1$s should be written #%2$s.', 'goldseam' ), $hex, $better ) );
					}
				}
			}
		}

		if ( $spaces ) {
			$this->add(
				$spaces[0],
				'Goldseam.CSS.SpaceIndent',
				/* translators: %d: number of lines. */
				sprintf( _n( '%d line is indented with spaces.', '%d lines are indented with spaces.', count( $spaces ), 'goldseam' ), count( $spaces ) )
			);
		}

		if ( count( $important ) > self::IMPORTANT_LIMIT ) {
			$this->out[] = array(
				'line'    => $important[0],
				'col'     => 0,
				'rule'    => 'Goldseam.CSS.ImportantOveruse',
				/* translators: %d: count. */
				'message' => sprintf( __( '!important is used %d times in this file.', 'goldseam' ), count( $important ) ),
				'type'    => 'warning',
				'fixable' => false,
			);
		}
	}

	/**
	 * Declaration values on one line, so "#abc" in a selector is never read as a colour.
	 *
	 * @param string $text One line of CSS.
	 * @return string[]
	 */
	private static function declaration_values( $text ) {
		$values = array();
		foreach ( preg_split( '/[;}]/', $text ) as $segment ) {
			$brace = strrpos( $segment, '{' );
			if ( false !== $brace ) {
				$segment = substr( $segment, $brace + 1 );
			}
			$colon = strpos( $segment, ':' );
			if ( false !== $colon ) {
				$values[] = substr( $segment, $colon + 1 );
			}
		}
		return $values;
	}

	/**
	 * Replace comments with spaces, keeping line breaks so line numbers stay correct.
	 *
	 * @param string $css Stylesheet.
	 * @return string
	 */
	public static function strip_comments( $css ) {
		return (string) preg_replace_callback(
			'#/\*.*?\*/#s',
			static function ( $m ) {
				return preg_replace( '/[^\n]/', ' ', $m[0] );
			},
			$css
		);
	}
}
