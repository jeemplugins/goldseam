<?php
/**
 * Plugin Name: Goldseam test fixture
 * Version: 1.2.3
 *
 * Deliberately broken functions used by the end-to-end capture tests.
 *
 * @package Goldseam
 */

/** Triggers a warning: reading an undefined variable. */
function mw_fixture_warn() {
	return $mw_fixture_missing . 'x';
}

/** Triggers a fatal error: calling a function that does not exist. */
function mw_fixture_fatal() {
	mw_fixture_function_that_does_not_exist();
}

/** Throws an exception nothing catches. */
function mw_fixture_throw() {
	throw new DomainException( 'Shipping zone not configured' );
}

/**
 * Triggers distinct warnings from distinct functions.
 *
 * @param int $n How many.
 */
function mw_fixture_many_distinct( $n ) {
	for ( $i = 0; $i < $n; $i++ ) {
		$fn = function_exists( 'mw_fixture_d' . $i ) ? 'mw_fixture_d' . $i : null;
		if ( $fn ) {
			$fn();
		}
	}
}
function mw_fixture_d0() { trigger_error( 'd0', E_USER_WARNING ); }
function mw_fixture_d1() { trigger_error( 'd1', E_USER_WARNING ); }
function mw_fixture_d2() { trigger_error( 'd2', E_USER_WARNING ); }
function mw_fixture_d3() { trigger_error( 'd3', E_USER_WARNING ); }
function mw_fixture_d4() { trigger_error( 'd4', E_USER_WARNING ); }
