<?php
/**
 * Goldseam's own PHP rules, for theme risks the WordPress standards do not cover.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam\Engines;

use Jeem\Goldseam\File_Context;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;

defined( 'ABSPATH' ) || exit;

/**
 * Syntax-tree rules:
 * - functions removed from or deprecated in PHP, judged against the server's PHP version;
 * - include paths, unserialize() and output fed by request data (with simple in-function tracking);
 * - decoded text passed to eval() or assert();
 * - AJAX and admin-post handlers that change data without a nonce or permission check;
 * - very long functions.
 */
final class Php_Rules_Engine implements Engine {

	const SUPERGLOBALS = array( '_GET', '_POST', '_REQUEST', '_COOKIE', '_SERVER', '_FILES' );

	/**
	 * Calls that make a value safe to use as a file name or object source.
	 *
	 * @var string[]
	 */
	const PATH_CLEANERS = array( 'sanitize_key', 'sanitize_file_name', 'sanitize_title', 'basename', 'absint', 'intval' );

	/**
	 * Calls that make a value safe to print.
	 *
	 * @var string[]
	 */
	const OUTPUT_CLEANERS = array( 'esc_html', 'esc_attr', 'esc_url', 'esc_js', 'esc_textarea', 'esc_html__', 'esc_attr__', 'wp_kses', 'wp_kses_post', 'wp_kses_data', 'absint', 'intval', 'floatval', 'sanitize_text_field', 'sanitize_key', 'sanitize_title', 'sanitize_email', 'wp_json_encode', 'json_encode', 'number_format_i18n', 'count', 'isset', 'empty' );

	/**
	 * Calls that load a PHP file by name.
	 *
	 * @var string[]
	 */
	const INCLUDE_CALLS = array( 'get_template_part', 'locate_template', 'load_template' );

	/**
	 * Decoders that turn stored text back into code.
	 *
	 * @var string[]
	 */
	const DECODERS = array( 'base64_decode', 'gzinflate', 'gzuncompress', 'gzdecode', 'str_rot13', 'hex2bin', 'convert_uudecode', 'strrev', 'rawurldecode', 'urldecode' );

	/**
	 * Writes that only an administrator should be able to trigger.
	 *
	 * @var string[]
	 */
	const PRIVILEGED_WRITES = array( 'update_option', 'add_option', 'delete_option', 'update_site_option', 'set_theme_mod', 'remove_theme_mod', 'wp_insert_user', 'wp_update_user', 'wp_delete_user', 'wp_delete_post', 'wp_trash_post', 'wp_delete_term', 'unlink', 'file_put_contents', 'move_uploaded_file', 'wp_set_current_user', 'wp_set_auth_cookie' );

	/**
	 * Writes that can be legitimate for visitors (a contact form saving a post), if protected.
	 *
	 * @var string[]
	 */
	const CONTENT_WRITES = array( 'wp_insert_post', 'wp_update_post', 'update_post_meta', 'add_post_meta', 'delete_post_meta', 'update_user_meta', 'add_user_meta', 'delete_user_meta', 'update_term_meta', 'wp_insert_term', 'wp_set_object_terms', 'wp_insert_comment', 'wp_handle_upload', 'media_handle_upload', 'wp_insert_attachment' );

	const NONCE_CALLS = array( 'check_ajax_referer', 'wp_verify_nonce', 'check_admin_referer' );

	const CAPABILITY_CALLS = array( 'current_user_can', 'user_can', 'current_user_can_for_blog', 'is_super_admin' );

	const LONG_FUNCTION_LINES = 150;

	/**
	 * Functions removed from PHP: name => [version removed, replacement].
	 *
	 * @var array<string,array{0:string,1:string}>
	 */
	const REMOVED = array(
		'create_function'          => array( '8.0', 'an anonymous function' ),
		'each'                     => array( '8.0', 'a foreach loop' ),
		'money_format'             => array( '8.0', 'NumberFormatter or number_format_i18n()' ),
		'get_magic_quotes_gpc'     => array( '8.0', 'nothing; it always returned false' ),
		'get_magic_quotes_runtime' => array( '8.0', 'nothing; it always returned false' ),
		'restore_include_path'     => array( '8.0', 'ini_restore()' ),
		'image2wbmp'               => array( '8.0', 'imagewbmp()' ),
		'ereg'                     => array( '7.0', 'preg_match()' ),
		'eregi'                    => array( '7.0', 'preg_match() with the i flag' ),
		'ereg_replace'             => array( '7.0', 'preg_replace()' ),
		'eregi_replace'            => array( '7.0', 'preg_replace() with the i flag' ),
		'split'                    => array( '7.0', 'explode() or preg_split()' ),
		'spliti'                   => array( '7.0', 'preg_split() with the i flag' ),
		'call_user_method'         => array( '7.0', 'call_user_func()' ),
		'call_user_method_array'   => array( '7.0', 'call_user_func_array()' ),
		'utf8_encode'              => array( '9.0', 'mb_convert_encoding()' ),
		'utf8_decode'              => array( '9.0', 'mb_convert_encoding()' ),
		'strftime'                 => array( '9.0', 'wp_date()' ),
		'gmstrftime'               => array( '9.0', 'wp_date()' ),
		'date_sunrise'             => array( '9.0', 'date_sun_info()' ),
		'date_sunset'              => array( '9.0', 'date_sun_info()' ),
	);

	/**
	 * Finder shared across rules.
	 *
	 * @var NodeFinder
	 */
	private $finder;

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
		return 'goldseam';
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
		$ast = $file->php_ast();
		if ( false === $ast ) {
			return array();
		}

		$this->finder = new NodeFinder();
		$this->out    = array();

		$this->check_php_versions( $ast );
		$this->check_input_sinks( $ast );
		$this->check_encoded_eval( $ast );
		$this->check_handlers( $ast );
		$this->check_long_functions( $ast );

		return $this->out;
	}

	/**
	 * Record a finding.
	 *
	 * @param Node   $node    Node.
	 * @param string $rule    Rule code.
	 * @param string $message Message.
	 * @return void
	 */
	private function add( Node $node, $rule, $message ) {
		$this->out[] = array(
			'line'    => max( 1, (int) $node->getStartLine() ),
			'col'     => 0,
			'rule'    => $rule,
			'message' => $message,
			'type'    => 'error',
			'fixable' => false,
		);
	}

	/**
	 * Lowercase name of a plain function call, or empty string for dynamic calls.
	 *
	 * @param Node $node Node.
	 * @return string
	 */
	private static function call_name( Node $node ) {
		if ( $node instanceof Expr\FuncCall && $node->name instanceof Node\Name ) {
			return $node->name->toLowerString();
		}
		return '';
	}

	/**
	 * Removed and deprecated PHP functions.
	 *
	 * @param Node[] $ast Tree.
	 * @return void
	 */
	private function check_php_versions( array $ast ) {
		$server = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
		foreach ( $this->finder->findInstanceOf( $ast, Expr\FuncCall::class ) as $call ) {
			$name = self::call_name( $call );
			if ( '' === $name ) {
				continue;
			}

			if ( 0 === strpos( $name, 'mysql_' ) ) {
				$info = array( '7.0', '$wpdb' );
			} elseif ( isset( self::REMOVED[ $name ] ) ) {
				$info = self::REMOVED[ $name ];
			} else {
				continue;
			}

			if ( version_compare( $server, $info[0], '>=' ) ) {
				$this->add(
					$call,
					'Goldseam.PHP.RemovedFunction',
					sprintf(
						/* translators: 1: function name, 2: PHP version it was removed in, 3: server PHP version, 4: replacement. */
						__( '%1$s() was removed in PHP %2$s. This server runs PHP %3$s. Use %4$s.', 'goldseam' ),
						$name,
						$info[0],
						$server,
						$info[1]
					)
				);
			} else {
				$this->add(
					$call,
					'Goldseam.PHP.DeprecatedPhpFunction',
					sprintf(
						/* translators: 1: function name, 2: replacement. */
						__( '%1$s() is deprecated in current PHP versions. Use %2$s.', 'goldseam' ),
						$name,
						$info[1]
					)
				);
			}
		}
	}

	/**
	 * Include paths and unserialize() fed by request data.
	 *
	 * Tracks simple assignments inside each function: `$view = $_GET['view']; include $view;`.
	 * A value counts as clean once it passes through sanitize_key(), basename() and similar.
	 *
	 * @param Node[] $ast Tree.
	 * @return void
	 */
	private function check_input_sinks( array $ast ) {
		$scopes   = $this->finder->findInstanceOf( $ast, Node\FunctionLike::class );
		$scopes[] = null; // File scope.

		$seen = array();
		foreach ( $scopes as $scope ) {
			$stmts   = null === $scope ? $ast : (array) $scope->getStmts();
			$tainted = $this->tainted_vars( $stmts );

			foreach ( $this->finder->find(
				$stmts,
				static function ( Node $n ) {
					return $n instanceof Expr\Include_ || $n instanceof Expr\FuncCall || $n instanceof Node\Stmt\Echo_ || $n instanceof Expr\Print_;
				}
			) as $node ) {
				$id = spl_object_id( $node );
				if ( isset( $seen[ $id ] ) ) {
					continue;
				}

				if ( $node instanceof Node\Stmt\Echo_ || $node instanceof Expr\Print_ ) {
					$seen[ $id ] = true;
					$exprs       = $node instanceof Node\Stmt\Echo_ ? $node->exprs : array( $node->expr );
					foreach ( $exprs as $expr ) {
						if ( $this->is_tainted( $expr, $tainted, self::OUTPUT_CLEANERS ) ) {
							$this->add( $node, 'Goldseam.Security.ReflectedInput', __( 'Request data is printed without escaping.', 'goldseam' ) );
							break;
						}
					}
					continue;
				}

				if ( $node instanceof Expr\Include_ ) {
					$seen[ $id ] = true;
					if ( $this->is_tainted( $node->expr, $tainted ) ) {
						$this->add( $node, 'Goldseam.Security.DynamicInclude', __( 'The path given to include or require is built from request data.', 'goldseam' ) );
					}
					continue;
				}

				$name = self::call_name( $node );
				$args = $node->getRawArgs();
				if ( ! $args || ! $args[0] instanceof Node\Arg ) {
					continue;
				}

				if ( in_array( $name, self::INCLUDE_CALLS, true ) ) {
					$seen[ $id ] = true;
					foreach ( $args as $arg ) {
						if ( $arg instanceof Node\Arg && $this->is_tainted( $arg->value, $tainted ) ) {
							$this->add(
								$node,
								'Goldseam.Security.DynamicInclude',
								/* translators: %s: function name. */
								sprintf( __( 'The template name given to %s() is built from request data.', 'goldseam' ), $name )
							);
							break;
						}
					}
				} elseif ( in_array( $name, array( 'printf', 'vprintf' ), true ) ) {
					$seen[ $id ] = true;
					foreach ( $args as $arg ) {
						if ( $arg instanceof Node\Arg && $this->is_tainted( $arg->value, $tainted, self::OUTPUT_CLEANERS ) ) {
							$this->add( $node, 'Goldseam.Security.ReflectedInput', __( 'Request data is printed without escaping.', 'goldseam' ) );
							break;
						}
					}
				} elseif ( 'unserialize' === $name || 'maybe_unserialize' === $name ) {
					$seen[ $id ] = true;
					if ( $this->is_tainted( $args[0]->value, $tainted ) ) {
						/* translators: %s: function name. */
						$this->add( $node, 'Goldseam.Security.UnserializeInput', sprintf( __( '%s() receives request data.', 'goldseam' ), $name ) );
					}
				}
			}
		}
	}

	/**
	 * Variables assigned from request data within a list of statements.
	 *
	 * @param Node[] $stmts Statements.
	 * @return array<string,bool>
	 */
	private function tainted_vars( array $stmts ) {
		$tainted = array();
		// Two passes catch one level of copying: $a = $_GET['x']; $b = 'views/' . $a;.
		for ( $pass = 0; $pass < 2; $pass++ ) {
			foreach ( $this->finder->findInstanceOf( $stmts, Expr\Assign::class ) as $assign ) {
				if ( $assign->var instanceof Expr\Variable && is_string( $assign->var->name )
					&& $this->is_tainted( $assign->expr, $tainted ) ) {
					$tainted[ $assign->var->name ] = true;
				}
			}
		}
		return $tainted;
	}

	/**
	 * Whether an expression carries request data that has not been cleaned for path use.
	 *
	 * @param Node               $expr     Expression.
	 * @param array<string,bool> $tainted  Tainted variable names.
	 * @param string[]           $cleaners Calls whose result counts as clean.
	 * @return bool
	 */
	private function is_tainted( Node $expr, array $tainted, array $cleaners = self::PATH_CLEANERS ) {
		if ( $expr instanceof Expr\FuncCall && in_array( self::call_name( $expr ), $cleaners, true ) ) {
			return false;
		}
		// These produce booleans or integers, never the request value itself.
		if ( $expr instanceof Expr\Cast\Int_ || $expr instanceof Expr\Cast\Bool_ || $expr instanceof Expr\Isset_
			|| $expr instanceof Expr\Empty_ || $expr instanceof Expr\BinaryOp\Identical || $expr instanceof Expr\BinaryOp\NotIdentical
			|| $expr instanceof Expr\BinaryOp\Equal || $expr instanceof Expr\BinaryOp\NotEqual ) {
			return false;
		}
		// In "isset( $_GET['x'] ) ? clean( $_GET['x'] ) : 'default'" only the branches matter.
		if ( $expr instanceof Expr\Ternary ) {
			return ( $expr->if && $this->is_tainted( $expr->if, $tainted, $cleaners ) ) || $this->is_tainted( $expr->else, $tainted, $cleaners );
		}
		if ( $expr instanceof Expr\Variable && is_string( $expr->name ) ) {
			return in_array( $expr->name, self::SUPERGLOBALS, true ) || isset( $tainted[ $expr->name ] );
		}
		foreach ( $expr->getSubNodeNames() as $sub ) {
			$child = $expr->$sub;
			foreach ( is_array( $child ) ? $child : array( $child ) as $item ) {
				if ( $item instanceof Node && $this->is_tainted( $item, $tainted, $cleaners ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Decoded text passed to eval(), assert() or create_function().
	 *
	 * @param Node[] $ast Tree.
	 * @return void
	 */
	private function check_encoded_eval( array $ast ) {
		$runners = $this->finder->find(
			$ast,
			static function ( Node $n ) {
				return $n instanceof Expr\Eval_
					|| in_array( self::call_name( $n ), array( 'assert', 'create_function' ), true );
			}
		);

		foreach ( $runners as $runner ) {
			$decoder = $this->finder->findFirst(
				$runner,
				static function ( Node $n ) {
					return in_array( self::call_name( $n ), self::DECODERS, true );
				}
			);
			if ( $decoder ) {
				$this->add(
					$runner,
					'Goldseam.Security.EncodedEval',
					/* translators: %s: decoder function name. */
					sprintf( __( 'Text decoded with %s() is executed as PHP.', 'goldseam' ), self::call_name( $decoder ) )
				);
			}
		}
	}

	/**
	 * AJAX and admin-post handlers registered in this file.
	 *
	 * @param Node[] $ast Tree.
	 * @return void
	 */
	private function check_handlers( array $ast ) {
		$handlers = array();

		foreach ( $this->finder->findInstanceOf( $ast, Expr\FuncCall::class ) as $call ) {
			if ( 'add_action' !== self::call_name( $call ) ) {
				continue;
			}
			$args = $call->getRawArgs();
			if ( count( $args ) < 2 || ! $args[0] instanceof Node\Arg || ! $args[0]->value instanceof Node\Scalar\String_ ) {
				continue;
			}

			$hook = $args[0]->value->value;
			if ( ! preg_match( '/^(wp_ajax_|admin_post_)(nopriv_)?/', $hook, $match ) ) {
				continue;
			}

			$body = $this->resolve_callback( $args[1]->value, $ast );
			if ( ! $body ) {
				continue;
			}

			$key = spl_object_id( $body );
			if ( ! isset( $handlers[ $key ] ) ) {
				$handlers[ $key ] = array(
					'node'   => $body,
					'public' => false,
					'hooks'  => array(),
				);
			}
			$handlers[ $key ]['hooks'][] = $hook;
			if ( ! empty( $match[2] ) ) {
				$handlers[ $key ]['public'] = true;
			}
		}

		foreach ( $handlers as $handler ) {
			$this->judge_handler( $handler['node'], $handler['public'], $handler['hooks'] );
		}
	}

	/**
	 * Find the function body a callback refers to, if it is defined in this file.
	 *
	 * @param Node   $callback Callback expression.
	 * @param Node[] $ast      Tree.
	 * @return Node\FunctionLike|null
	 */
	private function resolve_callback( Node $callback, array $ast ) {
		if ( $callback instanceof Expr\Closure || $callback instanceof Expr\ArrowFunction ) {
			return $callback;
		}

		$name = '';
		$kind = Node\Stmt\Function_::class;
		if ( $callback instanceof Node\Scalar\String_ ) {
			$name = $callback->value;
			if ( false !== strpos( $name, '::' ) ) {
				$name = substr( $name, strrpos( $name, ':' ) + 1 );
				$kind = Node\Stmt\ClassMethod::class;
			}
		} elseif ( $callback instanceof Expr\Array_ && 2 === count( $callback->items ) && $callback->items[1]
			&& $callback->items[1]->value instanceof Node\Scalar\String_ ) {
			$name = $callback->items[1]->value->value;
			$kind = Node\Stmt\ClassMethod::class;
		}

		if ( '' === $name ) {
			return null;
		}

		$name = strtolower( ltrim( $name, '\\' ) );
		foreach ( $this->finder->findInstanceOf( $ast, $kind ) as $fn ) {
			if ( $fn->name->toLowerString() === $name ) {
				return $fn;
			}
		}
		return null;
	}

	/**
	 * Report a handler that changes data without the right checks.
	 *
	 * @param Node\FunctionLike $handler   Handler.
	 * @param bool              $is_public Registered for logged-out visitors.
	 * @param string[]          $hooks     Hook names.
	 * @return void
	 */
	private function judge_handler( Node\FunctionLike $handler, $is_public, array $hooks ) {
		$calls = array();
		foreach ( $this->finder->find(
			(array) $handler->getStmts(),
			static function ( Node $n ) {
				return $n instanceof Expr\FuncCall || $n instanceof Expr\MethodCall;
			}
		) as $call ) {
			if ( $call instanceof Expr\MethodCall ) {
				if ( $call->var instanceof Expr\Variable && 'wpdb' === $call->var->name && $call->name instanceof Node\Identifier
					&& in_array( $call->name->toLowerString(), array( 'insert', 'update', 'delete', 'replace', 'query' ), true ) ) {
					$calls[] = '$wpdb->' . $call->name->toLowerString();
				}
				continue;
			}
			$calls[] = self::call_name( $call );
		}

		$has_nonce  = (bool) array_intersect( $calls, self::NONCE_CALLS );
		$has_cap    = (bool) array_intersect( $calls, self::CAPABILITY_CALLS );
		$privileged = array_values(
			array_filter(
				$calls,
				static function ( $c ) {
					return in_array( $c, Php_Rules_Engine::PRIVILEGED_WRITES, true ) || 0 === strpos( $c, '$wpdb->' );
				}
			)
		);
		$content    = array_values( array_intersect( $calls, self::CONTENT_WRITES ) );
		$writes     = array_merge( $privileged, $content );
		$hook_list  = implode( ', ', array_unique( $hooks ) );

		if ( ! $writes ) {
			return;
		}

		if ( $is_public && $privileged && ! $has_cap ) {
			$this->add(
				$handler,
				'Goldseam.Security.AjaxPublicWrite',
				/* translators: 1: hook names, 2: function name. */
				sprintf( __( 'Hooked to %1$s and calls %2$s() with no permission check.', 'goldseam' ), $hook_list, $privileged[0] )
			);
			return;
		}

		if ( ! $is_public && ! $has_cap ) {
			$this->add(
				$handler,
				'Goldseam.Security.AjaxNoCapability',
				/* translators: 1: hook names, 2: function name. */
				sprintf( __( 'Hooked to %1$s and calls %2$s() without current_user_can().', 'goldseam' ), $hook_list, $writes[0] )
			);
		}

		if ( ! $has_nonce ) {
			$this->add(
				$handler,
				'Goldseam.Security.AjaxNoNonce',
				/* translators: 1: hook names, 2: function name. */
				sprintf( __( 'Hooked to %1$s and calls %2$s() without verifying a nonce.', 'goldseam' ), $hook_list, $writes[0] )
			);
		}
	}

	/**
	 * Functions longer than LONG_FUNCTION_LINES.
	 *
	 * @param Node[] $ast Tree.
	 * @return void
	 */
	private function check_long_functions( array $ast ) {
		foreach ( $this->finder->find(
			$ast,
			static function ( Node $n ) {
				return $n instanceof Node\Stmt\Function_ || $n instanceof Node\Stmt\ClassMethod;
			}
		) as $fn ) {
			$length = (int) $fn->getEndLine() - (int) $fn->getStartLine() + 1;
			if ( $length > self::LONG_FUNCTION_LINES ) {
				$this->add(
					$fn,
					'Goldseam.Structure.LongFunction',
					/* translators: 1: function name, 2: line count. */
					sprintf( __( '%1$s() is %2$d lines long.', 'goldseam' ), $fn->name->toString(), $length )
				);
			}
		}
	}
}
