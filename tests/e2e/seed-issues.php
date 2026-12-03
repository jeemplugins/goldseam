<?php
/**
 * Seeds issues for the Issues screen test. Run with: wp eval-file tests/e2e/seed-issues.php
 *
 * @package Goldseam
 */

use Jeem\Goldseam\Installer;
use Jeem\Goldseam\Monitor\Issue_Store;

global $wpdb;
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Installer::table( 'issues' ) ) );
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Installer::table( 'events' ) ) );

$store = new Issue_Store();
$ctx   = array(
	'releases' => array(
		'plugin:shop'          => 'shop@2.3.0',
		'theme:harborline'     => 'harborline@1.4.0',
		'plugin:contact-forms' => 'contact-forms@5.1',
	),
	'request'  => array(
		'method'     => 'get',
		'path'       => '/checkout/',
		'query_keys' => array( 'step' ),
		'type'       => 'front',
		'route'      => '',
		'role'       => 'guest',
	),
	'env'      => array(
		'php'         => '8.3.12',
		'wordpress'   => '7.1.4',
		'theme'       => 'harborline@1.4.0',
		'environment' => 'production',
		'multisite'   => false,
	),
);
$frame = static function ( $file, $line, $fn, $component, $in_app, $context = null ) {
	$f = array(
		'file'      => $file,
		'line'      => $line,
		'function'  => $fn,
		'component' => $component,
		'in_app'    => $in_app,
	);
	if ( $context ) {
		$f['context']    = $context;
		$f['context_at'] = $line - 2;
	}
	return $f;
};
$events = array(
	array( 'php', 'f1', 'Error', 'fatal', 'Call to undefined function wc_get_cart_total()', 'Shop_Cart::render in plugins/shop/includes/class-cart.php', 'plugin:shop', array( $frame( 'plugins/shop/includes/class-cart.php', 88, 'Shop_Cart::render', 'plugin:shop', true, array( "\t\$items = \$this->items();", "\tif ( \$items ) {", "\t\techo wc_get_cart_total();", "\t}", "\treturn \$items;" ) ), $frame( 'plugins/shop/shop.php', 40, 'shop_checkout', 'plugin:shop', true ), $frame( 'wp-includes/class-wp-hook.php', 324, 'WP_Hook::apply_filters', 'core', false ) ), 4, null ),
	array( 'php', 'f2', 'E_WARNING', 'warning', 'Undefined array key "image" in themes/harborline/inc/cards.php on line 52', 'harborline_card in themes/harborline/inc/cards.php', 'theme:harborline', array( $frame( 'themes/harborline/inc/cards.php', 52, 'harborline_card', 'theme:harborline', true ) ), 37, null ),
	array( 'js', 'f3', 'js:TypeError', 'error', "TypeError: Cannot read properties of null (reading 'addEventListener')", 'initForm in plugins/contact-forms/assets/form.js', 'plugin:contact-forms', array( $frame( 'plugins/contact-forms/assets/form.js', 14, 'initForm', 'plugin:contact-forms', true ) ), 9, array( 'browser' => 'Safari 18', 'os' => 'iOS 18', 'device' => 'mobile' ) ),
	array( 'php', 'f4', 'E_DEPRECATED', 'deprecated', 'Creation of dynamic property Shop_Item::$meta is deprecated', 'Shop_Item::__construct in plugins/shop/includes/class-item.php', 'plugin:shop', array( $frame( 'plugins/shop/includes/class-item.php', 21, 'Shop_Item::__construct', 'plugin:shop', true ) ), 120, null ),
	array( 'php', 'f5', 'E_NOTICE', 'notice', 'Function is_staging was called incorrectly', 'contact_forms_boot in plugins/contact-forms/boot.php', 'plugin:contact-forms', array( $frame( 'plugins/contact-forms/boot.php', 7, 'contact_forms_boot', 'plugin:contact-forms', true ) ), 2, null ),
);
$hours = 1;
foreach ( $events as $e ) {
	list( $source, $fp, $type, $level, $message, $culprit, $component, $frames, $count, $browser ) = $e;
	$event = array(
		'source'      => $source,
		'fingerprint' => str_pad( $fp, 40, '0' ),
		'type'        => $type,
		'level'       => $level,
		'title'       => $message,
		'message'     => $message,
		'culprit'     => $culprit,
		'component'   => $component,
		'frames'      => $frames,
		'handled'     => 'fatal' !== $level,
		'count'       => $count,
	);
	if ( $browser ) {
		$event['browser'] = $browser;
	}
	$store->save( array( $event ), $ctx, gmdate( 'Y-m-d H:i:s', time() - 3600 * $hours * 7 ) );
	$store->save( array( $event ), $ctx, gmdate( 'Y-m-d H:i:s', time() - 60 * $hours * 5 ) );
	++$hours;
}
echo "seeded\n";
