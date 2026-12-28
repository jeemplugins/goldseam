<?php
/**
 * One file being scanned, with lazily built views shared by the engines.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam;

defined( 'ABSPATH' ) || exit;

/**
 * File under scan.
 */
final class File_Context {

	/**
	 * Root id, "theme" or "parent".
	 *
	 * @var string
	 */
	public $root;

	/**
	 * Path relative to the root.
	 *
	 * @var string
	 */
	public $path;

	/**
	 * Absolute path.
	 *
	 * @var string
	 */
	public $abs;

	/**
	 * PHP, CSS or JS.
	 *
	 * @var string
	 */
	public $lang;

	/**
	 * File contents.
	 *
	 * @var string
	 */
	public $contents;

	/**
	 * Settings that depend on the theme: text_domain, prefixes, wp_version.
	 *
	 * @var array<string,mixed>
	 */
	public $settings;

	/**
	 * PHP syntax tree from PHP-Parser, built on first use.
	 *
	 * @var array|null|false False when the file does not parse.
	 */
	private $php_ast = null;

	/**
	 * Parse errors from PHP-Parser.
	 *
	 * @var \PhpParser\Error[]
	 */
	private $php_errors = array();

	/**
	 * Contents split into lines, built on first use.
	 *
	 * @var string[]|null
	 */
	private $lines = null;

	/**
	 * Constructor.
	 *
	 * @param string              $root     Root id.
	 * @param string              $path     Relative path.
	 * @param string              $abs      Absolute path.
	 * @param string              $lang     Language.
	 * @param string              $contents Contents.
	 * @param array<string,mixed> $settings Theme settings.
	 */
	public function __construct( $root, $path, $abs, $lang, $contents, array $settings ) {
		$this->root     = $root;
		$this->path     = $path;
		$this->abs      = $abs;
		$this->lang     = $lang;
		$this->contents = $contents;
		$this->settings = $settings;
	}

	/**
	 * PHP syntax tree, or false if the file has syntax errors.
	 *
	 * @return array|false
	 */
	public function php_ast() {
		if ( null === $this->php_ast ) {
			$parser  = ( new \PhpParser\ParserFactory() )->createForHostVersion();
			$handler = new \PhpParser\ErrorHandler\Collecting();
			$ast     = $parser->parse( $this->contents, $handler );

			$this->php_errors = $handler->getErrors();
			$this->php_ast    = ( $handler->hasErrors() || null === $ast ) ? false : $ast;
		}
		return $this->php_ast;
	}

	/**
	 * PHP parse errors.
	 *
	 * @return \PhpParser\Error[]
	 */
	public function php_errors() {
		$this->php_ast();
		return $this->php_errors;
	}

	/**
	 * Text of one source line, trimmed. Used to fingerprint findings so they survive line shifts.
	 *
	 * @param int $line 1-based line number.
	 * @return string
	 */
	public function line_text( $line ) {
		if ( null === $this->lines ) {
			$this->lines = (array) preg_split( '/\r\n|\r|\n/', $this->contents );
		}
		return isset( $this->lines[ $line - 1 ] ) ? trim( $this->lines[ $line - 1 ] ) : '';
	}
}
