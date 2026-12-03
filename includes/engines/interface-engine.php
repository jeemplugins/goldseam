<?php
/**
 * Contract for a scan engine.
 *
 * @package Goldseam
 */

namespace Jeem\Goldseam\Engines;

use Jeem\Goldseam\File_Context;

defined( 'ABSPATH' ) || exit;

/**
 * An engine reads one file and returns raw findings. Engines never write to disk.
 */
interface Engine {

	/**
	 * Short id stored with each finding.
	 *
	 * @return string
	 */
	public function id();

	/**
	 * Whether the engine handles a language.
	 *
	 * @param string $lang PHP, CSS or JS.
	 * @return bool
	 */
	public function supports( $lang );

	/**
	 * Scan a file.
	 *
	 * @param File_Context $file File.
	 * @return array<int,array{line:int,col:int,rule:string,message:string,type:string,fixable:bool}>
	 */
	public function scan( File_Context $file );
}
