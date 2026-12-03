<?php
/**
 * JavaScript checks with the Peast parser.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam\Engines;

use Jeem\Goldseam\File_Context;
use Peast\Peast;
use Peast\Syntax\Node;

defined( 'ABSPATH' ) || exit;

/**
 * Syntax errors, unsafe DOM writes, code built from strings, and a curated subset of the
 * WordPress JavaScript Coding Standards. The official ESLint rules need Node.js.
 */
final class Js_Engine implements Engine {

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
		return 'peast';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $lang Language.
	 */
	public function supports( $lang ) {
		return 'JS' === $lang;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param File_Context $file File.
	 */
	public function scan( File_Context $file ) {
		$this->out = array();
		$program   = $this->parse( $file->contents );

		if ( $program instanceof Node\Program ) {
			$program->traverse(
				function ( Node\Node $node ) {
					$this->visit( $node );
				}
			);
		}

		$this->check_indent( $file->contents );
		return $this->out;
	}

	/**
	 * Parse as a classic script, then as a module.
	 *
	 * @param string $source Source.
	 * @return Node\Program|null
	 */
	private function parse( $source ) {
		$error = null;
		foreach ( array( Peast::SOURCE_TYPE_SCRIPT, Peast::SOURCE_TYPE_MODULE ) as $type ) {
			try {
				return Peast::latest( $source, array( 'sourceType' => $type ) )->parse();
			} catch ( \Peast\Syntax\Exception $e ) {
				$error = $error ? $error : $e;
			}
		}

		if ( $error ) {
			$this->add( $error->getPosition()->getLine(), 'Goldseam.JS.SyntaxError', $error->getMessage() );
		}
		return null;
	}

	/**
	 * Record a finding.
	 *
	 * @param int    $line    Line.
	 * @param string $rule    Rule code.
	 * @param string $message Message.
	 * @param bool   $fixable Formatting-only fix.
	 * @return void
	 */
	private function add( $line, $rule, $message, $fixable = false ) {
		$this->out[] = array(
			'line'    => max( 1, (int) $line ),
			'col'     => 0,
			'rule'    => $rule,
			'message' => $message,
			'type'    => 'error',
			'fixable' => $fixable,
		);
	}

	/**
	 * Line of a node.
	 *
	 * @param Node\Node $node Node.
	 * @return int
	 */
	private static function line( Node\Node $node ) {
		return (int) $node->getLocation()->getStart()->getLine();
	}

	/**
	 * Whether an expression is fixed text with nothing inserted.
	 *
	 * @param Node\Node|null $node Node.
	 * @return bool
	 */
	private static function is_static( $node ) {
		if ( $node instanceof Node\StringLiteral || $node instanceof Node\NumericLiteral || $node instanceof Node\NullLiteral ) {
			return true;
		}
		if ( $node instanceof Node\TemplateLiteral ) {
			return 0 === count( $node->getExpressions() );
		}
		return false;
	}

	/**
	 * Property name of a non-computed member expression, or empty string.
	 *
	 * @param Node\Node $node Node.
	 * @return string
	 */
	private static function member_name( Node\Node $node ) {
		if ( $node instanceof Node\MemberExpression && ! $node->getComputed() && $node->getProperty() instanceof Node\Identifier ) {
			return $node->getProperty()->getName();
		}
		return '';
	}

	/**
	 * Check one node.
	 *
	 * @param Node\Node $node Node.
	 * @return void
	 */
	private function visit( Node\Node $node ) {
		if ( $node instanceof Node\DebuggerStatement ) {
			$this->add( self::line( $node ), 'Goldseam.JS.Debugger', __( 'debugger statement.', 'goldseam' ) );
			return;
		}

		if ( $node instanceof Node\AssignmentExpression ) {
			$prop = self::member_name( $node->getLeft() );
			if ( in_array( $prop, array( 'innerHTML', 'outerHTML' ), true ) && ! self::is_static( $node->getRight() ) ) {
				/* translators: %s: property name. */
				$this->add( self::line( $node ), 'Goldseam.JS.UnsafeHtml', sprintf( __( 'A computed value is assigned to %s.', 'goldseam' ), $prop ) );
			}
			return;
		}

		if ( $node instanceof Node\BinaryExpression && in_array( $node->getOperator(), array( '==', '!=' ), true ) ) {
			$left  = $node->getLeft();
			$right = $node->getRight();
			// "x == null" is a common, deliberate check for both null and undefined.
			if ( ! $left instanceof Node\NullLiteral && ! $right instanceof Node\NullLiteral ) {
				$this->add(
					self::line( $node ),
					'Goldseam.JS.LooseEquality',
					/* translators: 1: operator used, 2: strict operator. */
					sprintf( __( 'Uses %1$s; the standard requires %2$s.', 'goldseam' ), $node->getOperator(), $node->getOperator() . '=' )
				);
			}
			return;
		}

		if ( $node instanceof Node\NewExpression ) {
			$callee = $node->getCallee();
			if ( $callee instanceof Node\Identifier && 'Function' === $callee->getName() ) {
				$this->add( self::line( $node ), 'Goldseam.JS.Eval', __( 'new Function() builds code from text.', 'goldseam' ) );
			}
			return;
		}

		if ( $node instanceof Node\CallExpression ) {
			$this->visit_call( $node );
		}
	}

	/**
	 * Check a call expression.
	 *
	 * @param Node\CallExpression $node Call.
	 * @return void
	 */
	private function visit_call( Node\CallExpression $node ) {
		$callee = $node->getCallee();
		$args   = $node->getArguments();
		$first  = isset( $args[0] ) ? $args[0] : null;
		$line   = self::line( $node );

		$name = $callee instanceof Node\Identifier ? $callee->getName() : self::member_name( $callee );

		if ( 'eval' === $name && $callee instanceof Node\Identifier ) {
			$this->add( $line, 'Goldseam.JS.Eval', __( 'eval() runs text as code.', 'goldseam' ) );
			return;
		}

		if ( in_array( $name, array( 'setTimeout', 'setInterval' ), true ) && ( $first instanceof Node\StringLiteral || $first instanceof Node\TemplateLiteral ) ) {
			/* translators: %s: function name. */
			$this->add( $line, 'Goldseam.JS.Eval', sprintf( __( '%s() is given code as a string.', 'goldseam' ), $name ) );
			return;
		}

		if ( $callee instanceof Node\MemberExpression ) {
			$object = $callee->getObject();

			if ( $object instanceof Node\Identifier && 'console' === $object->getName() ) {
				/* translators: %s: console method. */
				$this->add( $line, 'Goldseam.JS.Console', sprintf( __( 'console.%s() call.', 'goldseam' ), $name ) );
				return;
			}

			if ( in_array( $name, array( 'write', 'writeln' ), true ) && $object instanceof Node\Identifier && 'document' === $object->getName() ) {
				$this->add( $line, 'Goldseam.JS.UnsafeHtml', __( 'document.write() inserts markup.', 'goldseam' ) );
				return;
			}

			if ( 'insertAdjacentHTML' === $name && isset( $args[1] ) && ! self::is_static( $args[1] ) ) {
				$this->add( $line, 'Goldseam.JS.UnsafeHtml', __( 'insertAdjacentHTML() is given a computed value.', 'goldseam' ) );
				return;
			}

			if ( 'html' === $name && $first && ! self::is_static( $first ) && ! $first instanceof Node\FunctionExpression && ! $first instanceof Node\ArrowFunctionExpression ) {
				$this->add( $line, 'Goldseam.JS.JqueryHtml', __( '.html() is given a computed value.', 'goldseam' ) );
			}
		}
	}

	/**
	 * Count lines indented with spaces outside comments.
	 *
	 * @param string $source Source.
	 * @return void
	 */
	private function check_indent( $source ) {
		$lines = preg_split( '/\r\n|\r|\n/', Css_Engine::strip_comments( $source ) );
		$first = 0;
		$count = 0;
		foreach ( $lines as $i => $text ) {
			if ( preg_match( '/^ {2,}\S/', $text ) ) {
				++$count;
				$first = $first ? $first : $i + 1;
			}
		}
		if ( $count ) {
			$this->add(
				$first,
				'Goldseam.JS.SpaceIndent',
				/* translators: %d: number of lines. */
				sprintf( _n( '%d line is indented with spaces.', '%d lines are indented with spaces.', $count, 'goldseam' ), $count ),
				true
			);
		}
	}
}
