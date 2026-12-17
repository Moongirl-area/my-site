<?php
// Run with php tests/price-aggregation-test.php. All shop data here is synthetic.
define( 'ABSPATH', __DIR__ );
require_once __DIR__ . '/../theme/inc/price-aggregation.php';

const TEST_NOW = '2026-12-17T16:00:00+03:30';
$count = 0;
function check_quote( $actual, $expected, $label ) {
	global $count;
	++$count;
	if ( $actual !== $expected ) {
		throw new RuntimeException( $label . ' got ' . var_export( $actual, true ) );
	}
}

function offer_fixture( $id, $price = 100, $brand = 'alpha', $source = 'digikala_fresh' ) {
	return array(
		'ingredient_key' => 'egg', 'unit' => 'عدد', 'source' => $source, 'product_id' => $id,
		'brand_id' => $brand, 'brand_name' => ucfirst( $brand ), 'brand_confidence' => 'high',
		'needs_review' => false, 'available' => true, 'regular_price_verified' => true,
		'package_price' => $price * 12, 'package_quantity' => 12, 'unit_price' => $price,
		'observed_at' => TEST_NOW, 'title' => 'تخم مرغ بسته ۱۲ عددی',
	);
}

function quote_fixture( $rows, $options = array() ) {
	return sp_aggregate_ingredient_prices( 'egg', $rows, $options + array(
		'now' => TEST_NOW, 'ingredients' => array( 'egg' => array( 'unit' => 'عدد' ) ),
	) );
}

function batch_fixture( $prices ) {
	$rows = array();
	foreach ( $prices as $i => $price ) {
		$rows[] = offer_fixture( $i + 1, $price );
	}
	return $rows;
}

$a = offer_fixture( 1 );
$pack = array( 'package_price' => '۵۰۰٬۰۰۰', 'package_quantity' => '۱۲', 'unit_price' => 41667 ) + $a;
check_quote( quote_fixture( array( $pack ) )['reference_price'], 41667, '12 eggs' );
$pack = array( 'package_price' => 710000, 'package_quantity' => 20, 'unit_price' => 35500, 'selling_price' => 532500 ) + $a;
check_quote( quote_fixture( array( $pack ) )['reference_price'], 35500, 'ignore sale' );
foreach ( array_keys( $a ) as $key ) {
	if ( 'title' === $key ) {
		continue;
	}
	$row = $a;
	unset( $row[ $key ] );
	check_quote( quote_fixture( array( $row ) )['reference_price'], null, 'missing ' . $key );
}
foreach ( array(
	array( 'source' => 'torob' ), array( 'source' => 'emalls' ), array( 'source' => 'mayadin' ),
	array( 'source' => 'untrusted' ), array( 'product_id' => '-1' ), array( 'product_id' => '0' ),
	array( 'regular_price_verified' => 1 ), array( 'regular_price_verified' => false ),
	array( 'unit' => 'kg' ), array( 'ingredient_key' => 'milk' ), array( 'unit_price' => 70 ),
	array( 'package_price' => INF ), array( 'package_quantity' => 0 ), array( 'package_quantity' => '1,2' ),
	array( 'package_quantity' => 1.5, 'package_price' => 150 ), array( 'brand_confidence' => 'low' ),
	array( 'needs_review' => true ), array( 'brand_id' => 'unknown' ), array( 'available' => false ),
	array( 'observed_at' => '2026-12-17T16:00:01+03:30' ), array( 'observed_at' => '2026-12-10T15:59:59+03:30' ),
	array( 'observed_at' => '2026-02-30T12:00:00Z' ),
) as $patch ) {
	check_quote( quote_fixture( array( $patch + $a ) )['reference_price'], null, 'invalid ' . key( $patch ) );
}
check_quote( quote_fixture( array( $a ), array( 'allowed_sources' => array() ) )['reference_price'], null, 'empty allowlist' );
check_quote( quote_fixture( array( array( 'source' => 'torob' ) + $a ), array( 'allowed_sources' => array( 'torob' ) ) )['reference_price'], null, 'forbidden source' );
$old = array( 'observed_at' => '2026-12-10T16:00:00+03:30' ) + $a;
check_quote( quote_fixture( array( $old ) )['reference_price'], 100, 'seven day boundary' );
check_quote( quote_fixture( array( $old, offer_fixture( 1, 200 ) ) )['reference_price'], 200, 'latest' );
check_quote( quote_fixture( array( $a, $a ) )['valid_sample_count'], 1, 'unique product' );
foreach ( array( array( 'available' => false ) + $a, offer_fixture( 1, 200 ) ) as $conflict ) {
	foreach ( array( array( $a, $conflict ), array( $conflict, $a ) ) as $rows ) {
		check_quote( quote_fixture( $rows )['reference_price'], null, 'tie independent of order' );
	}
}
check_quote( quote_fixture( array( $old, array( 'available' => false ) + $a ) )['reference_price'], null, 'no revival' );
$rows = batch_fixture( array( 90, 100, 110 ) );
$rows[] = offer_fixture( 1, 120, 'alpha', 'okala' );
$rows[] = offer_fixture( 4, 140, 'beta' );
$q = quote_fixture( $rows );
check_quote( $q['brands']['alpha']['price'], 110, 'equal store weight' );
check_quote( $q['reference_price'], 125, 'equal brand weight' );
check_quote( $q['valid_sample_count'], 5, 'same id across shops' );
check_quote( quote_fixture( array_reverse( $rows ) )['reference_price'], 125, 'permutation' );
check_quote( quote_fixture( array( offer_fixture( 1, 100.5 ), offer_fixture( 2, 101.5, 'beta' ) ) )['reference_price'], 101, 'round once' );
foreach ( array( array( 100, 900 ), array( 100, 100, 900, 900 ) ) as $split ) {
	check_quote( quote_fixture( batch_fixture( $split ) )['reference_price'], null, 'split' );
}
foreach ( array( array( 100, 100, 900 ), array( 100, 100, 100, 100, 900 ), array( 98, 99, 100, 101, 900 ) ) as $prices ) {
	check_quote( quote_fixture( batch_fixture( $prices ) )['valid_sample_count'], count( $prices ) - 1, 'outlier' );
}
$rows = batch_fixture( array( 100, 100, 100 ) );
check_quote( quote_fixture( $rows )['needs_review'], false, 'consistent' );
check_quote( quote_fixture( $rows, array( 'previous_price' => 70 ) )['needs_review'], true, 'inflation' );
check_quote( quote_fixture( $rows, array( 'previous_brand_prices' => array( 'alpha' => 70 ) ) )['brands']['alpha']['needs_review'], true, 'brand change' );
$rows[] = offer_fixture( 1, 900, 'alpha', 'snapp_market' );
check_quote( quote_fixture( $rows )['reference_price'], null, 'no single store majority' );
$rows[] = offer_fixture( 1, 110, 'alpha', 'okala' );
check_quote( quote_fixture( $rows )['reference_price'], 105, 'two stores agree' );
$rows = array( $a, offer_fixture( 2, 90, 'beta' ), offer_fixture( 3, 80, 'gamma' ), offer_fixture( 4, 70, 'delta' ) );
check_quote( quote_fixture( $rows, array( 'max_recommended_brands' => 9 ) )['recommended_brand_ids'], array( 'alpha', 'beta', 'delta' ), 'three by reliability then id' );

require_once __DIR__ . '/../theme/inc/price-brands.php';
check_quote( quote_fixture( array( $a ) )['reference_price'], null, 'unknown dictionary id' );
$real = array( 'brand_id' => 'simorgh', 'brand_name' => 'سیمرغ' ) + $pack;
check_quote( quote_fixture( array( $real ) )['reference_price'], 35500, 'phase one integration' );
echo "Aggregation tests passed ($count assertions)\n";
