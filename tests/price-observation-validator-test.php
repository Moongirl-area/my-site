<?php
/** Run with php -n tests/price-observation-validator-test.php */
if ( 'cli' !== PHP_SAPI ) {
	exit;
}
define( 'ABSPATH', __DIR__ . '/' );
require_once __DIR__ . '/../theme/inc/price-observation-validator.php';

$validator = new SP_Price_Observation_Validator();
$context = array(
	'now' => '2026-12-17T13:00:00Z',
	'ingredients' => array( 'egg' => array( 'unit' => 'عدد' ), 'butter' => array( 'unit' => 'کیلو' ) ),
);
$egg = array(
	'product_id' => '123', 'ingredient_key' => 'egg', 'source' => 'digikala_fresh',
	'title' => 'تخم مرغ بسته ۱۲ عددی', 'available' => true, 'regular_price_verified' => true,
	'package_price' => 500000, 'package_quantity' => 12, 'unit' => 'عدد',
	'observed_at' => '2026-12-17T16:00:00+03:30', 'unit_price' => 500000 / 12,
	'brand_id' => 'test', 'brand_name' => 'نمونه', 'brand_confidence' => 'high', 'needs_review' => false,
);
$check = static function ( $changes = array(), $audit = null, $extra = array() ) use ( $validator, $context, $egg ) {
	return $validator->validate( 1, $changes + $egg, $audit, $extra + $context );
};
$count = 0;
$assert = static function ( $condition, $case ) use ( &$count ) {
	if ( ! $condition ) {
		throw new RuntimeException( $case );
	}
	++$count;
};
$r = $check()['row'];
$assert( '41666.666667' === $r['unit_price'], 'exact division' );
$assert( '2026-12-17 12:30:00' === $r['observed_at_utc'], 'UTC' );
$assert( 'unspecified' === $r['geographic_scope'], 'no invented city' );
$assert( 64 === strlen( $r['observation_hash'] ), 'hash' );
$assert( $r['observation_hash'] === $check( array( 'package_price' => '500000.0000' ), array( 'trace' => 3 ) )['row']['observation_hash'], 'retry ignores audit' );
$assert( $r['observation_hash'] !== $check( array( 'package_price' => 480000, 'unit_price' => 40000 ) )['row']['observation_hash'], 'conflicting prices' );
$empty = $validator->validate( 1, array( 'available' => false ) + array_intersect_key( $egg, array_flip( array( 'product_id', 'source', 'ingredient_key', 'observed_at' ) ) ), null, $context );
$assert( 'unavailable' === $empty['status'] && null === $empty['row']['package_price'], 'stock only' );
$assert( $r['observation_hash'] !== $empty['row']['observation_hash'], 'stock conflict' );
$assert( null === $check( array( 'available' => false ) )['row']['unit_price'], 'discard stale price' );
foreach ( array(
	array( 'source' => 'torob' ), array( 'source' => 'emalls' ), array( 'source' => 'other' ),
	array( 'source' => 'snapp_market' ), array( 'product_id' => '0' ), array( 'available' => 1 ),
	array( 'brand_confidence' => 'certain' ), array( 'package_price' => 0 ), array( 'package_price' => NAN ),
	array( 'package_price' => '1000000000000' ), array( 'package_quantity' => 0 ), array( 'package_quantity' => 1.5, 'unit_price' => null ),
	array( 'unit_price' => 20 ), array( 'regular_price_verified' => false ), array( 'unit' => 'گرم' ),
	array( 'ingredient_key' => 'missing' ), array( 'observed_at' => '2026-02-31' ), array( 'observed_at' => '2027-01-01' ),
	array( 'title' => str_repeat( 'ت', 451 ) ), array( 'variant_id' => 'alone' ),
) as $i => $changes ) {
	$assert( 'rejected' === $check( $changes )['status'], "invalid observation $i" );
}
$ev = array( 'price_evidence' => array( 'rrp_price_rial' => 7100000, 'selling_price_rial' => 5325000, 'discount_percent' => 25 ) );
$pack = array( 'package_price' => 710000, 'package_quantity' => 20, 'unit_price' => null );
$assert( '35500.000000' === $check( $pack, $ev )['row']['unit_price'], 'use full price' );
$assert( 'regular_price_mismatch' === $check( array( 'package_price' => 532500 ) + $pack, $ev )['code'], 'discount substitution' );
$snap = array( 'source' => 'snapp_market', 'product_id' => 'store:123', 'ingredient_key' => 'butter', 'title' => 'کره', 'unit' => 'کیلو', 'package_quantity' => '0.1', 'package_price' => 155000, 'unit_price' => null );
$assert( '1550000.000000' === $check( $snap, array( 'price_evidence' => array( 'regular_price_raw' => 1550000, 'currency_raw' => 'IRR' ) ) )['row']['unit_price'], 'no double conversion' );
$assert( ! $check( $snap, array( 'vendor' => array( 'vendor_id' => 'other' ) ) )['ok'], 'store mismatch' );
$assert( ! $check( array(), array( 'product_id' => '124' ) )['ok'], 'audit mismatch' );
$assert( ! $check( array(), array( 'trace' => INF ) )['ok'], 'bad JSON' );
$assert( ! $check( array(), array( 'product_url' => 'https://digikala.com.example.org/' ) )['ok'], 'wrong host' );
$assert( 1 === $check( array( 'brand_id' => '' ) )['row']['needs_review'], 'unknown brand' );
$assert( 'unspecified' === $check( array( 'geographic_scope' => 'tehran' ) )['row']['geographic_scope'], 'unverified city' );
$loc = array( 'location' => array( 'city' => 'تهران', 'verified' => true ) );
$assert( 'tehran' === $check( array(), $loc )['row']['geographic_scope'], 'verified city' );
$assert( ! $check( array(), $loc, array( 'geographic_scope' => 'karaj' ) )['ok'], 'city conflict' );
$key = 'egg|' . str_repeat( 'a', 650 );
$assert( $key === $check( array( 'variant_id' => 'egg', 'compatibility_key' => $key ) )['row']['compatibility_key'], 'long variant key' );
echo "Observation validator passed $count checks.\n";
