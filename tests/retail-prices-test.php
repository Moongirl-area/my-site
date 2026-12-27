<?php
// php tests/retail-prices-test.php — no network or production WordPress data.
define( 'ABSPATH', __DIR__ );
function add_action( ...$args ) {}
function get_option( $key, $default = false ) { return $GLOBALS['options'][ $key ] ?? $default; }
function update_option( $key, $value, $autoload = null ) { $GLOBALS['options'][ $key ] = $value; }
function delete_option( $key ) { unset( $GLOBALS['options'][ $key ] ); }
function current_datetime() { return new DateTimeImmutable( '2026-12-17' ); }
function current_time( $format ) { return current_datetime()->format( $format ); }
function wp_parse_args( $data, $defaults ) { return array_merge( $defaults, $data ); }

require __DIR__ . '/../theme/inc/helpers.php';
require __DIR__ . '/../theme/inc/recipe-data.php';
require __DIR__ . '/../theme/inc/prices.php';
require __DIR__ . '/../theme/inc/price-fetch.php';

function check_price( $actual, $expected, $label ) {
	if ( $actual === $expected || ( is_numeric( $actual ) && is_numeric( $expected ) && abs( $actual - $expected ) < 0.00001 ) ) {
		return;
	}
	throw new RuntimeException( $label . ' got ' . var_export( $actual, true ) );
}
function product( $id, $name, $rrp, $selling = null ) {
	return array(
		'id' => $id, 'title_fa' => $name, 'status' => 'marketable',
		'data_layer' => array( 'category' => '[FF,لبنیات]' ),
		'default_variant' => array(
			'status' => 'marketable',
			'price' => array( 'rrp_price' => $rrp, 'selling_price' => $selling ?? $rrp ),
		),
	);
}

$ings = sp_ingredients();
check_price( array_diff_key( $ings, sp_retail_map() ), array(), 'catalog' );
foreach ( sp_retail_map() as $key => $rule ) {
	sp_retail_quote( $key, array( product( 1, 'کالای نامرتبط ۱۰۰ گرم', 100000 ) ) );
}
$cases = array(
	array( 'egg', 'تخم‌مرغ بسته ۱۲ عددی', 12 ),
	array( 'egg', 'تخم مرغ شانه ۳۰ تایی ۱۸۰۰ گرم', 30 ),
	array( 'egg', 'تخم مرغ بسته ١٥ عددی', 15 ),
	array( 'egg', 'تخم مرغ ۷۵۰ گرم', null ),
	array( 'egg', 'تخم مرغ ۲ بسته ۱۲ عددی', null ),
	array( 'egg', 'تخم مرغ گرید A بسته ۰ عددی', null ),
	array( 'egg', 'تخم مرغ ۱۰ تا ۱۲ عددی', null ),
	array( 'egg', 'تخم مرغ ۱۲ عددی + ۲ عدد هدیه', null ),
	array( 'egg', 'تخم مرغ ۲ × ۱۲ عدد', null ),
	array( 'milk', 'شیر ۱ لیتری بسته ۴ عددی', 4 ),
	array( 'milk', 'شیر ۹۵۰ میلی‌لیتر', 0.95 ),
	array( 'milk', 'شیر ١٫٥ لیتر', 1.5 ),
	array( 'milk', 'شیر ۱۰۳۰ گرم', 1 ),
	array( 'oil', 'روغن ۹۲۰ گرم', 1 ),
	array( 'butter', 'کره ۱۰۰ گرمی', 0.1 ),
	array( 'flour', 'آرد ۴۵۰ گرم', 0.45 ),
	array( 'flour', 'آرد بسته ۴ عددی وزن ۱ کیلوگرم', null ),
	array( 'flour', 'آرد ۲۵۰ گرم بسته ۴ عددی وزن کل ۱ کیلو', null ),
	array( 'flour', 'آرد ۲۵۰ گرم یا ۱ کیلوگرم', null ),
	array( 'flour', 'آرد نیم کیلو', 0.5 ),
	array( 'meat', 'گوشت ۲ لیتر', null ),
	array( 'saffron', 'زعفران نیم مثقال', 2.304 ),
);
foreach ( $cases as list( $key, $text, $wanted ) ) {
	check_price( sp_retail_quantity( $text, $ings[ $key ] ), $wanted, $text );
}

$egg = product( 1, 'تخم‌مرغ بسته ۱۲ عددی', 5000000, 3600000 );
$q   = sp_retail_quote( 'egg', array( $egg ) );
check_price( $q['p'], 41667, '500000 toman / 12, before discount' );
check_price( sp_retail_review( $q, 41000 ), true, 'single offer held' );
$bad = $egg;
$bad['default_variant']['price']['rrp_price'] = null;
check_price( sp_retail_quote( 'egg', array( $bad ) ), null, 'never substitute discounted price' );
$bad = $egg;
$bad['default_variant']['status'] = 'out_of_stock';
check_price( sp_retail_quote( 'egg', array( $bad ) ), null, 'unavailable variant' );
$bad = $egg;
$bad['status'] = 'in_supply';
check_price( sp_retail_quote( 'egg', array( $bad ) ), null, 'unavailable item' );
$bad = $egg;
$bad['default_variant']['price']['is_locked_for_digiplus'] = true;
check_price( sp_retail_quote( 'egg', array( $bad ) ), null, 'membership only' );
foreach ( array(
	'egg' => 'تخم بلدرچین ۱۲ عددی', 'butter' => 'کره گیاهی ۱۰۰ گرم',
	'milk' => 'شیر کاکائو یک لیتر', 'sugar' => 'شکر قهوه‌ای ۱ کیلو',
	'potato' => 'سیب زمینی تنوری ۱ کیلو', 'cream' => 'خامه صبحانه ۲۰۰ گرم',
) as $key => $text ) {
	check_price( sp_retail_quote( $key, array( product( 11, $text, 1000000 ) ) ), null, $text );
}
$two = array( product( 2, 'تخم مرغ الف ۱۵ عددی', 4770000 ), product( 3, 'تخم مرغ ب ۲۰ عددی', 7100000, 5325000 ) );
$pair = sp_retail_quote( 'egg', $two );
check_price( $pair['p'], 33650, 'median of unit prices' );
$q = sp_retail_quote( 'egg', array_merge( $two, array( $egg, $egg, product( 4, 'تخم مرغ ج ۱۲ عددی', 100000 ) ) ) );
check_price( $q['p'], 35500, 'outlier and duplicate' );
check_price( count( $q['samples'] ), 3, 'evidence' );
check_price( sp_retail_review( $q, 35000 ), false, 'regular review' );
check_price( sp_retail_review( $q, 16000 ), true, 'large change' );
check_price( sp_retail_quote( 'egg', array( $egg, product( 5, 'تخم مرغ د ۱۲ عددی', 200000 ) ) ), null, 'conflicting pair' );
update_option( 'sp_prices', array( 'egg' => array( 'p' => 13000, 'src' => 'mayadin' ) ) );
update_option( 'sp_price_proposals', array( 'egg' => array( 'src' => 'mayadin', 'p' => 11000 ) ) );
check_price( sp_price_proposals(), array(), 'no legacy approvals' );
// The legacy quote calculator still works, but legacy rows and unversioned
// runs can no longer become reviewable retail proposals in B1.
check_price( sp_retail_engine_enabled(), false, 'A2 gate disabled by default' );
sp_fetch_prices(); // no WP/network calls permitted with gate disabled
check_price( get_option( 'sp_retail_job' ), false, 'disabled gate creates no queue' );
$pair['date'] = '2026-12-17';
update_option( 'sp_price_proposals', array( 'egg' => $pair ) );
check_price( sp_price_proposals(), array(), 'legacy suggestions held until verified engine run' );
check_price( sp_retail_finish( array( 'found' => array( 'egg' => $pair ), 'errors' => array() ) ), false, 'unowned run not staged' );
check_price( get_option( 'sp_price_proposals' )['egg']['p'], 33650, 'legacy evidence retained' );
check_price( sp_current_prices()['egg'], 13000, 'approved price unchanged' );
echo "Retail price checks passed\n";
