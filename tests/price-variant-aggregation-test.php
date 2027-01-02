<?php
/**
 * Standalone executable integration test suite for Phase 6B — Variant-Aware Price Aggregation Engine.
 *
 * Run command:
 *   php tests/price-variant-aggregation-test.php
 *
 * Exercises the actual `sp_classify_ingredient_variant()` (Phase 6A) and
 * `sp_aggregate_ingredient_prices()` (Phase 2) implementations across 45 independent
 * scenarios with realistic synthetic Persian product titles.
 * Requires no WordPress database, no external dependencies, and no network access.
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

if ( ! function_exists( 'add_action' ) ) {
	function add_action( ...$args ): void {}
}
if ( ! function_exists( 'get_option' ) ) {
	function get_option( string $key, $default = false ) {
		return $GLOBALS['sp_test_options'][ $key ] ?? $default;
	}
}
if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( string $key ): string {
		return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) );
	}
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( string $str ): string {
		return trim( strip_tags( $str ) );
	}
}
if ( ! function_exists( 'current_datetime' ) ) {
	function current_datetime(): DateTimeImmutable {
		return new DateTimeImmutable( '2026-12-17T12:00:00+03:30' );
	}
}

require_once __DIR__ . '/../theme/inc/helpers.php';
require_once __DIR__ . '/../theme/inc/recipe-data.php';
require_once __DIR__ . '/../theme/inc/price-aggregation.php';
require_once __DIR__ . '/../theme/inc/price-variants.php';
require_once __DIR__ . '/../theme/inc/price-variant-aggregation.php';

$sp_vagg_tests_passed = 0;
$sp_vagg_now          = '2026-12-17T12:00:00+03:30';

/**
 * Assert strict or floating-point equality.
 *
 * @param mixed  $actual   Actual value.
 * @param mixed  $expected Expected value.
 * @param string $label    Assertion message.
 */
function sp_vagg_assert_same( $actual, $expected, string $label ): void {
	if ( is_float( $actual ) && is_float( $expected ) && abs( $actual - $expected ) < 1e-6 ) {
		return;
	}
	if ( $actual === $expected ) {
		return;
	}
	throw new RuntimeException(
		sprintf(
			'Assertion failed [%s]: expected %s, got %s',
			$label,
			var_export( $expected, true ),
			var_export( $actual, true )
		)
	);
}

/**
 * Assert boolean truth.
 *
 * @param bool   $condition Condition under test.
 * @param string $label     Assertion message.
 */
function sp_vagg_assert_true( bool $condition, string $label ): void {
	if ( ! $condition ) {
		throw new RuntimeException( sprintf( 'Assertion failed [%s]', $label ) );
	}
}

/**
 * Run an isolated named integration test scenario.
 *
 * @param string   $name Scenario title.
 * @param callable $fn   Test callback.
 */
function sp_vagg_test( string $name, callable $fn ): void {
	global $sp_vagg_tests_passed;
	$fn();
	$sp_vagg_tests_passed++;
	echo "PASS [{$sp_vagg_tests_passed}] {$name}\n";
}

/**
 * Build a standardized synthetic observation fixture.
 *
 * @param array<string,mixed> $overrides Field overrides.
 * @return array<string,mixed>
 */
function sp_vagg_obs( array $overrides = array() ): array {
	$defaults = array(
		'product_id'             => '1001',
		'ingredient_key'         => 'butter',
		'brand_id'               => 'kalleh',
		'brand_name'             => 'کاله',
		'source'                 => 'digikala_fresh',
		'title'                  => 'کره حیوانی کاله ۱۰۰ گرم',
		'package_price'          => 150000,
		'package_quantity'       => 0.1,
		'unit'                   => 'کیلو',
		'unit_price'             => 1500000,
		'available'              => true,
		'regular_price_verified' => true,
		'brand_confidence'       => 'high',
		'needs_review'           => false,
		'observed_at'            => '2026-12-17T10:00:00+03:30',
	);
	return array_merge( $defaults, $overrides );
}

/* ==========================================================================
 * 45 INDEPENDENT INTEGRATION TEST SCENARIOS
 * ========================================================================== */

// 1. Milk: full-fat and low-fat milk from the same brand do not combine
sp_vagg_test( '01. Milk: full-fat and low-fat milk from the same brand stay in separate variant groups', function () use ( $sp_vagg_now ): void {
	$obs = array(
		sp_vagg_obs( array( 'product_id' => 'm1', 'ingredient_key' => 'milk', 'unit' => 'لیتر', 'title' => 'شیر پرچرب کاله ۱ لیتری', 'package_price' => 185000, 'package_quantity' => 1, 'unit_price' => 185000 ) ),
		sp_vagg_obs( array( 'product_id' => 'm2', 'ingredient_key' => 'milk', 'unit' => 'لیتر', 'title' => 'شیر پرچرب کاله ۲ لیتری', 'package_price' => 366000, 'package_quantity' => 2, 'unit_price' => 183000 ) ),
		sp_vagg_obs( array( 'product_id' => 'm3', 'ingredient_key' => 'milk', 'unit' => 'لیتر', 'source' => 'snapp_market', 'title' => 'شیر پرچرب کاله ۱ لیتری', 'package_price' => 184000, 'package_quantity' => 1, 'unit_price' => 184000 ) ),

		sp_vagg_obs( array( 'product_id' => 'm4', 'ingredient_key' => 'milk', 'unit' => 'لیتر', 'title' => 'شیر کم‌چرب کاله ۱ لیتری', 'package_price' => 150000, 'package_quantity' => 1, 'unit_price' => 150000 ) ),
		sp_vagg_obs( array( 'product_id' => 'm5', 'ingredient_key' => 'milk', 'unit' => 'لیتر', 'title' => 'شیر کم‌چرب کاله ۲ لیتری', 'package_price' => 296000, 'package_quantity' => 2, 'unit_price' => 148000 ) ),
		sp_vagg_obs( array( 'product_id' => 'm6', 'ingredient_key' => 'milk', 'unit' => 'لیتر', 'source' => 'snapp_market', 'title' => 'شیر کم‌چرب کاله ۱ لیتری', 'package_price' => 149000, 'package_quantity' => 1, 'unit_price' => 149000 ) ),
	);

	$res = sp_aggregate_variant_prices( 'milk', $obs, array( 'now' => $sp_vagg_now ) );
	sp_vagg_assert_same( $res['variant_count'], 2, 'two distinct milk variant groups' );
	sp_vagg_assert_same( $res['variants']['milk_full_fat|fat:full_fat']['reference_price'], 184000, 'full-fat milk price' );
	sp_vagg_assert_same( $res['variants']['milk_low_fat|fat:low_fat']['reference_price'], 149000, 'low-fat milk price' );
} );

// 2. Milk: semi-skimmed and skimmed milk also remain isolated from low-fat and full-fat
sp_vagg_test( '02. Milk: semi-skimmed and skimmed variants remain isolated', function () use ( $sp_vagg_now ): void {
	$obs = array(
		sp_vagg_obs( array( 'product_id' => 's1', 'ingredient_key' => 'milk', 'unit' => 'لیتر', 'title' => 'شیر نیم‌چرب میهن ۱ لیتری', 'brand_id' => 'mihan', 'brand_name' => 'میهن', 'package_price' => 165000, 'package_quantity' => 1, 'unit_price' => 165000 ) ),
		sp_vagg_obs( array( 'product_id' => 's2', 'ingredient_key' => 'milk', 'unit' => 'لیتر', 'title' => 'شیر بدون چربی دامداران ۱ لیتری', 'brand_id' => 'damdaran', 'brand_name' => 'دامداران', 'package_price' => 140000, 'package_quantity' => 1, 'unit_price' => 140000 ) ),
	);

	$res = sp_aggregate_variant_prices( 'milk', $obs, array( 'now' => $sp_vagg_now ) );
	sp_vagg_assert_true( isset( $res['variants']['milk_semi_skimmed|fat:semi_skimmed'] ), 'semi-skimmed group' );
	sp_vagg_assert_true( isset( $res['variants']['milk_skimmed|fat:skimmed'] ), 'skimmed group' );
	sp_vagg_assert_same( $res['variants']['milk_semi_skimmed|fat:semi_skimmed']['reference_price'], 165000, 'semi-skimmed price' );
	sp_vagg_assert_same( $res['variants']['milk_skimmed|fat:skimmed']['reference_price'], 140000, 'skimmed price' );
} );

// 3. Milk: flavored and lactose-free milks excluded and do not influence plain milk reference prices
sp_vagg_test( '03. Milk: flavored and lactose-free products are excluded and do not skew plain milk', function () use ( $sp_vagg_now ): void {
	$obs = array(
		sp_vagg_obs( array( 'product_id' => '1', 'ingredient_key' => 'milk', 'unit' => 'لیتر', 'title' => 'شیر پرچرب کاله ۱ لیتری', 'package_price' => 180000, 'package_quantity' => 1, 'unit_price' => 180000 ) ),
		sp_vagg_obs( array( 'product_id' => '2', 'ingredient_key' => 'milk', 'unit' => 'لیتر', 'title' => 'شیر کاکائو کاله ۲۰۰ میلی‌لیتری', 'package_price' => 65000, 'package_quantity' => 0.2, 'unit_price' => 325000 ) ),
		sp_vagg_obs( array( 'product_id' => '3', 'ingredient_key' => 'milk', 'unit' => 'لیتر', 'title' => 'شیر کم چرب بدون لاکتوز کاله ۱ لیتری', 'package_price' => 240000, 'package_quantity' => 1, 'unit_price' => 240000 ) ),
	);

	$res = sp_aggregate_variant_prices( 'milk', $obs, array( 'now' => $sp_vagg_now ) );
	sp_vagg_assert_same( $res['variant_count'], 1, 'only plain full-fat milk survives' );
	sp_vagg_assert_same( $res['variants']['milk_full_fat|fat:full_fat']['reference_price'], 180000, 'uncontaminated reference price' );
	sp_vagg_assert_same( count( $res['excluded_observations'] ), 2, '2 incompatible milks excluded' );
} );

// 4. Butter: dairy butter and margarine do not combine
sp_vagg_test( '04. Butter: margarine is excluded under animal butter and does not drag down dairy butter price', function () use ( $sp_vagg_now ): void {
	$obs = array(
		sp_vagg_obs( array( 'product_id' => 'b1', 'title' => 'کره حیوانی پاستوریزه کاله ۱۰۰ گرم', 'package_price' => 150000, 'package_quantity' => 0.1, 'unit_price' => 1500000 ) ),
		sp_vagg_obs( array( 'product_id' => 'b2', 'title' => 'کره حیوانی پگاه ۲۰۰ گرم', 'brand_id' => 'pegah', 'brand_name' => 'پگاه', 'package_price' => 296000, 'package_quantity' => 0.2, 'unit_price' => 1480000 ) ),
		sp_vagg_obs( array( 'product_id' => 'b3', 'title' => 'کره حیوانی میهن ۱۰۰ گرم', 'brand_id' => 'mihan', 'brand_name' => 'میهن', 'package_price' => 152000, 'package_quantity' => 0.1, 'unit_price' => 1520000 ) ),
		sp_vagg_obs( array( 'product_id' => 'm1', 'title' => 'کره گیاهی مارگارین مهگل ۲۵۰ گرم', 'brand_id' => 'mahgol', 'brand_name' => 'مهگل', 'package_price' => 80000, 'package_quantity' => 0.25, 'unit_price' => 320000 ) ),
	);

	$res = sp_aggregate_variant_prices( 'butter', $obs, array( 'now' => $sp_vagg_now ) );
	sp_vagg_assert_same( $res['variant_count'], 1, 'margarine excluded from butter variants' );
	$key = 'butter_animal|origin:animal|salt:unknown|fat_red:unknown';
	sp_vagg_assert_same( $res['variants'][ $key ]['reference_price'], 1500000, 'pure dairy butter median' );
	sp_vagg_assert_same( $res['excluded_observations'][0]['reason'], 'margarine_excluded_for_animal_butter', 'margarine exclusion code' );
} );

// 5. Butter: salted vs unsalted animal butter stay separate while different package sizes merge
sp_vagg_test( '05. Butter: salted and unsalted animal butter remain in distinct compatibility groups', function () use ( $sp_vagg_now ): void {
	$obs = array(
		sp_vagg_obs( array( 'product_id' => 'u1', 'title' => 'کره حیوانی بدون نمک کاله ۵۰ گرم', 'package_price' => 78000, 'package_quantity' => 0.05, 'unit_price' => 1560000 ) ),
		sp_vagg_obs( array( 'product_id' => 'u2', 'title' => 'کره حیوانی بدون نمک کاله ۲۵۰ گرم', 'package_price' => 380000, 'package_quantity' => 0.25, 'unit_price' => 1520000 ) ),
		sp_vagg_obs( array( 'product_id' => 's1', 'title' => 'کره حیوانی نمکی کاله ۱۰۰ گرم', 'package_price' => 162000, 'package_quantity' => 0.1, 'unit_price' => 1620000 ) ),
	);

	$res = sp_aggregate_variant_prices( 'butter', $obs, array( 'now' => $sp_vagg_now ) );
	sp_vagg_assert_same( $res['variant_count'], 2, 'unsalted and salted kept separate' );
	sp_vagg_assert_same( $res['variants']['butter_animal_unsalted|origin:animal|salt:unsalted|fat_red:unknown']['reference_price'], 1540000, '50g and 250g unsalted merged after normalization' );
	sp_vagg_assert_same( $res['variants']['butter_animal_salted|origin:animal|salt:salted|fat_red:unknown']['reference_price'], 1620000, 'salted price distinct' );
} );

// 6. Cream: pastry whipping cream and breakfast cream do not combine, and dairy vs non-dairy pastry cream stay separate
sp_vagg_test( '06. Cream: breakfast cream excluded from pastry cream; dairy and non-dairy pastry creams kept separate', function () use ( $sp_vagg_now ): void {
	$obs = array(
		sp_vagg_obs( array( 'product_id' => 'c1', 'ingredient_key' => 'cream', 'title' => 'خامه قنادی گیاهی مینارین کولاک ۱ کیلوگرم', 'brand_id' => 'koolak', 'brand_name' => 'کولاک', 'package_price' => 380000, 'package_quantity' => 1, 'unit_price' => 380000 ) ),
		sp_vagg_obs( array( 'product_id' => 'c2', 'ingredient_key' => 'cream', 'title' => 'خامه قنادی لبنی کاله ۱ کیلوگرم', 'brand_id' => 'kalleh', 'brand_name' => 'کاله', 'package_price' => 760000, 'package_quantity' => 1, 'unit_price' => 760000 ) ),
		sp_vagg_obs( array( 'product_id' => 'c3', 'ingredient_key' => 'cream', 'title' => 'خامه صبحانه ساده پگاه ۲۰۰ گرم', 'brand_id' => 'pegah', 'brand_name' => 'پگاه', 'package_price' => 120000, 'package_quantity' => 0.2, 'unit_price' => 600000 ) ),
	);

	$res = sp_aggregate_variant_prices( 'cream', $obs, array( 'now' => $sp_vagg_now ) );
	sp_vagg_assert_same( $res['variant_count'], 2, 'dairy and non-dairy pastry creams isolated, breakfast cream excluded' );
	sp_vagg_assert_same( $res['variants']['cream_pastry_non_dairy|usage:pastry|dairy:non_dairy']['reference_price'], 380000, 'non-dairy pastry price' );
	sp_vagg_assert_same( $res['variants']['cream_pastry_dairy|usage:pastry|dairy:dairy']['reference_price'], 760000, 'dairy pastry price' );
	sp_vagg_assert_same( $res['excluded_observations'][0]['reason'], 'breakfast_cream_excluded_for_pastry_cream', 'breakfast cream excluded' );
} );

// 7. Chocolate: different explicit cocoa percentages (55%, 70%, 85%) do not combine
sp_vagg_test( '07. Chocolate: explicit 55%, 70%, and 85% dark baking chocolates form distinct groups', function () use ( $sp_vagg_now ): void {
	$obs = array(
		sp_vagg_obs( array( 'product_id' => 'ch55', 'ingredient_key' => 'chocolate', 'title' => 'شکلات تخته‌ای تلخ کامپاند ۵۵ درصد کارات ۱ کیلوگرم', 'brand_id' => 'carat', 'brand_name' => 'کارات', 'package_price' => 620000, 'package_quantity' => 1, 'unit_price' => 620000 ) ),
		sp_vagg_obs( array( 'product_id' => 'ch70', 'ingredient_key' => 'chocolate', 'title' => 'شکلات تخته‌ای تلخ کامپاند ۷۰ درصد کارات ۱ کیلوگرم', 'brand_id' => 'carat', 'brand_name' => 'کارات', 'package_price' => 740000, 'package_quantity' => 1, 'unit_price' => 740000 ) ),
		sp_vagg_obs( array( 'product_id' => 'ch85', 'ingredient_key' => 'chocolate', 'title' => 'شکلات تخته‌ای تلخ کامپاند ۸۵ درصد کارات ۵۰۰ گرم', 'brand_id' => 'carat', 'brand_name' => 'کارات', 'package_price' => 440000, 'package_quantity' => 0.5, 'unit_price' => 880000 ) ),
	);

	$res = sp_aggregate_variant_prices( 'chocolate', $obs, array( 'now' => $sp_vagg_now ) );
	sp_vagg_assert_same( $res['variant_count'], 3, 'three distinct cocoa % buckets' );
	sp_vagg_assert_same( $res['variants']['chocolate_dark_compound_baking|type:dark|formulation:compound|cocoa:55|app:baking']['reference_price'], 620000, '55% price' );
	sp_vagg_assert_same( $res['variants']['chocolate_dark_compound_baking|type:dark|formulation:compound|cocoa:70|app:baking']['reference_price'], 740000, '70% price' );
	sp_vagg_assert_same( $res['variants']['chocolate_dark_compound_baking|type:dark|formulation:compound|cocoa:85|app:baking']['reference_price'], 880000, '85% price' );
} );

// 8. Chocolate: compound vs explicitly real (couverture) vs unknown formulation at identical 70% cocoa do not combine
sp_vagg_test( '08. Chocolate: compound, real couverture, and unknown formulation at 70% cocoa do not merge', function () use ( $sp_vagg_now ): void {
	$obs = array(
		sp_vagg_obs( array( 'product_id' => 'cmp', 'ingredient_key' => 'chocolate', 'title' => 'شکلات سکه‌ای تلخ کامپاند ۷۰ درصد کارات ۱ کیلوگرم', 'brand_id' => 'carat', 'brand_name' => 'کارات', 'package_price' => 720000, 'package_quantity' => 1, 'unit_price' => 720000 ) ),
		sp_vagg_obs( array( 'product_id' => 'rel', 'ingredient_key' => 'chocolate', 'title' => 'شکلات سکه‌ای تلخ کوورتور کره کاکائو خالص ۷۰ درصد بلمکولاد ۱ کیلوگرم', 'brand_id' => 'belcolade', 'brand_name' => 'بلمکولاد', 'package_price' => 2400000, 'package_quantity' => 1, 'unit_price' => 2400000 ) ),
		sp_vagg_obs( array( 'product_id' => 'unk', 'ingredient_key' => 'chocolate', 'title' => 'شکلات تخته‌ای تلخ ۷۰ درصد شونیز ۱ کیلوگرم', 'brand_id' => 'shoniz', 'brand_name' => 'شونیز', 'package_price' => 1350000, 'package_quantity' => 1, 'unit_price' => 1350000 ) ),
	);

	$res = sp_aggregate_variant_prices( 'chocolate', $obs, array( 'now' => $sp_vagg_now ) );
	sp_vagg_assert_same( $res['variant_count'], 3, 'compound, real, and unknown formulation strictly separated' );
	sp_vagg_assert_same( $res['variants']['chocolate_dark_compound_baking|type:dark|formulation:compound|cocoa:70|app:baking']['reference_price'], 720000, 'compound 70%' );
	sp_vagg_assert_same( $res['variants']['chocolate_dark_real_baking|type:dark|formulation:real|cocoa:70|app:baking']['reference_price'], 2400000, 'real 70%' );
	$unk_group = $res['variants']['chocolate_dark_baking|type:dark|formulation:unknown|cocoa:70|app:baking'];
	sp_vagg_assert_same( $unk_group['reference_price'], 1350000, 'unknown formulation kept separate' );
	sp_vagg_assert_same( $unk_group['needs_review'], true, 'unknown formulation flagged for review' );
} );

// 9. Chocolate: unknown cocoa percentage does not merge into known 70% dark chocolate
sp_vagg_test( '09. Chocolate: unknown cocoa percentage stays separate from known 70% group', function () use ( $sp_vagg_now ): void {
	$obs = array(
		sp_vagg_obs( array( 'product_id' => '1', 'ingredient_key' => 'chocolate', 'title' => 'شکلات تخته‌ای تلخ کامپاند ۷۰ درصد کارات ۱ کیلو', 'brand_id' => 'carat', 'brand_name' => 'کارات', 'package_price' => 740000, 'package_quantity' => 1, 'unit_price' => 740000 ) ),
		sp_vagg_obs( array( 'product_id' => '2', 'ingredient_key' => 'chocolate', 'title' => 'شکلات تخته‌ای تلخ کامپاند کارات ۵۰۰ گرم', 'brand_id' => 'carat', 'brand_name' => 'کارات', 'package_price' => 310000, 'package_quantity' => 0.5, 'unit_price' => 620000 ) ),
	);

	$res = sp_aggregate_variant_prices( 'chocolate', $obs, array( 'now' => $sp_vagg_now ) );
	sp_vagg_assert_same( $res['variant_count'], 2, 'cocoa:70 and cocoa:unknown isolated' );
	sp_vagg_assert_true( isset( $res['variants']['chocolate_dark_compound_baking|type:dark|formulation:compound|cocoa:unknown|app:baking'] ), 'cocoa:unknown bucket exists' );
	sp_vagg_assert_same( $res['variants']['chocolate_dark_compound_baking|type:dark|formulation:compound|cocoa:unknown|app:baking']['needs_review'], true, 'unknown cocoa % flagged' );
} );

// 10. Oil: frying oil and cooking oil stay separate; olive and sesame oils excluded from standard 'oil'
sp_vagg_test( '10. Oil: frying oil and cooking oil stay separate while olive and sesame oils are excluded', function () use ( $sp_vagg_now ): void {
	$obs = array(
		sp_vagg_obs( array( 'product_id' => 'o1', 'ingredient_key' => 'oil', 'unit' => 'لیتر', 'title' => 'روغن مایع مخصوص سرخ‌کردنی لادن ۱٫۵ لیتر', 'brand_id' => 'ladan', 'brand_name' => 'لادن', 'package_price' => 180000, 'package_quantity' => 1.5, 'unit_price' => 120000 ) ),
		sp_vagg_obs( array( 'product_id' => 'o2', 'ingredient_key' => 'oil', 'unit' => 'لیتر', 'title' => 'روغن مایع پخت‌وپز آفتابگردان لادن ۱ لیتر', 'brand_id' => 'ladan', 'brand_name' => 'لادن', 'package_price' => 105000, 'package_quantity' => 1, 'unit_price' => 105000 ) ),
		sp_vagg_obs( array( 'product_id' => 'o3', 'ingredient_key' => 'oil', 'unit' => 'لیتر', 'title' => 'روغن زیتون فرابکر اتکا ۰٫۵ لیتر', 'brand_id' => 'etka', 'brand_name' => 'اتکا', 'package_price' => 450000, 'package_quantity' => 0.5, 'unit_price' => 900000 ) ),
		sp_vagg_obs( array( 'product_id' => 'o4', 'ingredient_key' => 'oil', 'unit' => 'لیتر', 'title' => 'روغن کنجد بکر سمن ۱ لیتر', 'brand_id' => 'saman', 'brand_name' => 'سمن', 'package_price' => 780000, 'package_quantity' => 1, 'unit_price' => 780000 ) ),
	);

	$res = sp_aggregate_variant_prices( 'oil', $obs, array( 'now' => $sp_vagg_now ) );
	sp_vagg_assert_same( $res['variant_count'], 2, 'only frying and cooking oil groups formed' );
	sp_vagg_assert_same( $res['variants']['oil_frying|cat:frying|state:liquid']['reference_price'], 120000, 'frying oil price' );
	sp_vagg_assert_same( $res['variants']['oil_cooking|cat:cooking|state:liquid|botanical_source:sunflower']['reference_price'], 105000, 'cooking oil price' );
	sp_vagg_assert_same( count( $res['excluded_observations'] ), 2, 'olive and sesame excluded' );
} );

// 11. Cheese: white cheese, feta, cream cheese, and sheep cheese kept financially distinct
sp_vagg_test( '11. Cheese: white cheese and feta stay distinct while cream cheese and sheep Lighvan are excluded under whitecheese', function () use ( $sp_vagg_now ): void {
	$obs = array(
		sp_vagg_obs( array( 'product_id' => 'w1', 'ingredient_key' => 'whitecheese', 'title' => 'پنیر سفید ایرانی پگاه ۴۰۰ گرم', 'brand_id' => 'pegah', 'brand_name' => 'پگاه', 'package_price' => 112000, 'package_quantity' => 0.4, 'unit_price' => 280000 ) ),
		sp_vagg_obs( array( 'product_id' => 'f1', 'ingredient_key' => 'whitecheese', 'title' => 'پنیر سفید فتا هراز ۴۰۰ گرم', 'brand_id' => 'haraz', 'brand_name' => 'هراز', 'package_price' => 136000, 'package_quantity' => 0.4, 'unit_price' => 340000 ) ),
		sp_vagg_obs( array( 'product_id' => 'cr1', 'ingredient_key' => 'whitecheese', 'title' => 'پنیر خامه‌ای ویلی کاله ۲۰۰ گرم', 'brand_id' => 'kalleh', 'brand_name' => 'کاله', 'package_price' => 110000, 'package_quantity' => 0.2, 'unit_price' => 550000 ) ),
		sp_vagg_obs( array( 'product_id' => 'sh1', 'ingredient_key' => 'whitecheese', 'title' => 'پنیر گوسفندی لیقوان ۵۰۰ گرم', 'brand_id' => 'lighvan', 'brand_name' => 'لیقوان', 'package_price' => 475000, 'package_quantity' => 0.5, 'unit_price' => 950000 ) ),
	);

	$res = sp_aggregate_variant_prices( 'whitecheese', $obs, array( 'now' => $sp_vagg_now ) );
	sp_vagg_assert_same( $res['variant_count'], 2, 'white_cheese and feta separated, cream and sheep excluded' );
	sp_vagg_assert_same( $res['variants']['cheese_white|type:white_cheese']['reference_price'], 280000, 'white cheese price' );
	sp_vagg_assert_same( $res['variants']['cheese_feta|type:feta']['reference_price'], 340000, 'feta price' );
	sp_vagg_assert_same( count( $res['excluded_observations'] ), 2, 'cream and sheep cheeses excluded' );
} );

// 12. Cheese: processed pizza cheese and pure mozzarella remain separate under 'cheese'
sp_vagg_test( '12. Cheese: processed pizza cheese and pure mozzarella stay separate under cheese key', function () use ( $sp_vagg_now ): void {
	$obs = array(
		sp_vagg_obs( array( 'product_id' => 'pz1', 'ingredient_key' => 'cheese', 'title' => 'پنیر پیتزا پروسس رنده شده کاله ۵۰۰ گرم', 'package_price' => 230000, 'package_quantity' => 0.5, 'unit_price' => 460000 ) ),
		sp_vagg_obs( array( 'product_id' => 'mz1', 'ingredient_key' => 'cheese', 'title' => 'پنیر موتزارلا تازه کاله ۲۰۰ گرم', 'package_price' => 150000, 'package_quantity' => 0.2, 'unit_price' => 750000 ) ),
	);

	$res = sp_aggregate_variant_prices( 'cheese', $obs, array( 'now' => $sp_vagg_now ) );
	sp_vagg_assert_same( $res['variant_count'], 2, 'pizza cheese and pure mozzarella distinct' );
	sp_vagg_assert_same( $res['variants']['cheese_pizza|type:pizza_cheese|form:shredded']['reference_price'], 460000, 'pizza cheese' );
	sp_vagg_assert_same( $res['variants']['cheese_mozzarella|type:mozzarella|has_mozzarella']['reference_price'], 750000, 'pure mozzarella' );
} );

// 13. Rice: Iranian premium vs Iranian standard vs excluded Indian, Pakistani, and broken rice
sp_vagg_test( '13. Rice: imported Indian/Pakistani and broken rice excluded; premium Hashemi/Tarom separated from standard Fajr', function () use ( $sp_vagg_now ): void {
	$obs = array(
		sp_vagg_obs( array( 'product_id' => 'r1', 'ingredient_key' => 'rice', 'title' => 'برنج ایرانی طارم هاشمی گلستان ۵ کیلوگرم', 'brand_id' => 'golestan', 'brand_name' => 'گلستان', 'package_price' => 3400000, 'package_quantity' => 5, 'unit_price' => 680000 ) ),
		sp_vagg_obs( array( 'product_id' => 'r2', 'ingredient_key' => 'rice', 'title' => 'برنج ایرانی دم‌سیاه طبیعت ۵ کیلوگرم', 'brand_id' => 'tabiat', 'brand_name' => 'طبیعت', 'package_price' => 3500000, 'package_quantity' => 5, 'unit_price' => 700000 ) ),
		sp_vagg_obs( array( 'product_id' => 'r3', 'ingredient_key' => 'rice', 'title' => 'برنج ایرانی فجر طبیعت ۵ کیلوگرم', 'brand_id' => 'tabiat', 'brand_name' => 'طبیعت', 'package_price' => 2350000, 'package_quantity' => 5, 'unit_price' => 470000 ) ),
		sp_vagg_obs( array( 'product_id' => 'r4', 'ingredient_key' => 'rice', 'title' => 'برنج هندی ۱۱۲۱ محسن ۱۰ کیلوگرم', 'brand_id' => 'mohsen', 'brand_name' => 'محسن', 'package_price' => 1900000, 'package_quantity' => 10, 'unit_price' => 190000 ) ),
		sp_vagg_obs( array( 'product_id' => 'r5', 'ingredient_key' => 'rice', 'title' => 'برنج پاکستانی باسمتی ۵ کیلوگرم', 'brand_id' => 'mohsen', 'brand_name' => 'محسن', 'package_price' => 1200000, 'package_quantity' => 5, 'unit_price' => 240000 ) ),
		sp_vagg_obs( array( 'product_id' => 'r6', 'ingredient_key' => 'rice', 'title' => 'برنج نیم‌دانه طارم گلستان ۱ کیلوگرم', 'brand_id' => 'golestan', 'brand_name' => 'گلستان', 'package_price' => 310000, 'package_quantity' => 1, 'unit_price' => 310000 ) ),
	);

	$res = sp_aggregate_variant_prices( 'rice', $obs, array( 'now' => $sp_vagg_now ) );
	sp_vagg_assert_same( $res['variant_count'], 3, 'three rice varieties' );
	$prices = array_column( $res["variants"], "reference_price" );
	sort( $prices );
	sp_vagg_assert_same( $prices, array( 470000, 680000, 700000 ), "separate prices by rice variety" );
	sp_vagg_assert_same( count( $res['excluded_observations'] ), 3, 'Indian, Pakistani, and broken rice excluded' );
} );

// 14. Eggs: standard chicken eggs separated from excluded organic, local, and quail eggs
sp_vagg_test( '14. Eggs: organic, local, and quail eggs excluded and do not skew standard chicken eggs', function () use ( $sp_vagg_now ): void {
	$obs = array(
		sp_vagg_obs( array( 'product_id' => 'e1', 'ingredient_key' => 'egg', 'unit' => 'عدد', 'title' => 'تخم‌مرغ تازه تلاونگ بسته ۱۲ عددی', 'brand_id' => 'telavang', 'brand_name' => 'تلاونگ', 'package_price' => 360000, 'package_quantity' => 12, 'unit_price' => 30000 ) ),
		sp_vagg_obs( array( 'product_id' => 'e2', 'ingredient_key' => 'egg', 'unit' => 'عدد', 'title' => 'تخم مرغ تازه مروارید بسته ۲۰ عددی', 'brand_id' => 'morvarid', 'brand_name' => 'مروارید', 'package_price' => 620000, 'package_quantity' => 20, 'unit_price' => 31000 ) ),
		sp_vagg_obs( array( 'product_id' => 'e3', 'ingredient_key' => 'egg', 'unit' => 'عدد', 'title' => 'تخم مرغ تازه سیمرغ شانه ۳۰ تایی', 'brand_id' => 'simorgh', 'brand_name' => 'سیمرغ', 'package_price' => 870000, 'package_quantity' => 30, 'unit_price' => 29000 ) ),
		sp_vagg_obs( array( 'product_id' => 'e4', 'ingredient_key' => 'egg', 'unit' => 'عدد', 'title' => 'تخم مرغ ارگانیک بسته ۶ عددی', 'brand_id' => 'telavang', 'brand_name' => 'تلاونگ', 'package_price' => 390000, 'package_quantity' => 6, 'unit_price' => 65000 ) ),
		sp_vagg_obs( array( 'product_id' => 'e5', 'ingredient_key' => 'egg', 'unit' => 'عدد', 'title' => 'تخم مرغ محلی بومی بسته ۱۰ عددی', 'brand_id' => 'telavang', 'brand_name' => 'تلاونگ', 'package_price' => 550000, 'package_quantity' => 10, 'unit_price' => 55000 ) ),
		sp_vagg_obs( array( 'product_id' => 'e6', 'ingredient_key' => 'egg', 'unit' => 'عدد', 'title' => 'تخم بلدرچین بسته ۱۲ عددی', 'brand_id' => 'telavang', 'brand_name' => 'تلاونگ', 'package_price' => 120000, 'package_quantity' => 12, 'unit_price' => 10000 ) ),
	);

	$res = sp_aggregate_variant_prices( 'egg', $obs, array( 'now' => $sp_vagg_now ) );
	sp_vagg_assert_same( $res['variant_count'], 1, 'only standard chicken egg group' );
	sp_vagg_assert_same( $res['variants']['egg_chicken_standard|species:chicken|prod:standard|size:unknown']['reference_price'], 30000, 'unskewed standard egg median' );
	sp_vagg_assert_same( count( $res['excluded_observations'] ), 3, 'organic, local, and quail excluded' );
} );

// 15. Eggs: explicit size ("جامبو") does not silently merge with unspecified size
sp_vagg_test( '15. Eggs: explicit jumbo size stays separate from unspecified-size standard eggs', function () use ( $sp_vagg_now ): void {
	$obs = array(
		sp_vagg_obs( array( 'product_id' => 'e1', 'ingredient_key' => 'egg', 'unit' => 'عدد', 'title' => 'تخم مرغ تازه تلاونگ بسته ۱۲ عددی', 'brand_id' => 'telavang', 'brand_name' => 'تلاونگ', 'package_price' => 360000, 'package_quantity' => 12, 'unit_price' => 30000 ) ),
		sp_vagg_obs( array( 'product_id' => 'e2', 'ingredient_key' => 'egg', 'unit' => 'عدد', 'title' => 'تخم مرغ تازه جامبو تلاونگ بسته ۱۲ عددی', 'brand_id' => 'telavang', 'brand_name' => 'تلاونگ', 'package_price' => 456000, 'package_quantity' => 12, 'unit_price' => 38000 ) ),
	);

	$res = sp_aggregate_variant_prices( 'egg', $obs, array( 'now' => $sp_vagg_now ) );
	sp_vagg_assert_same( $res['variant_count'], 2, 'size:unknown and size:extra_large kept separate' );
} );

// 16. Yogurt: Greek, strained, and flavored excluded while full-fat and low-fat stay separate
sp_vagg_test( '16. Yogurt: Greek, strained, and flavored excluded; full-fat and low-fat stay separate', function () use ( $sp_vagg_now ): void {
	$obs = array(
		sp_vagg_obs( array( 'product_id' => 'y1', 'ingredient_key' => 'yogurt', 'title' => 'ماست پرچرب کاله ۹۰۰ گرم', 'package_price' => 162000, 'package_quantity' => 0.9, 'unit_price' => 180000 ) ),
		sp_vagg_obs( array( 'product_id' => 'y2', 'ingredient_key' => 'yogurt', 'title' => 'ماست کم‌چرب کاله ۹۰۰ گرم', 'package_price' => 135000, 'package_quantity' => 0.9, 'unit_price' => 150000 ) ),
		sp_vagg_obs( array( 'product_id' => 'y3', 'ingredient_key' => 'yogurt', 'title' => 'ماست یونانی کاله ۵۰۰ گرم', 'package_price' => 175000, 'package_quantity' => 0.5, 'unit_price' => 350000 ) ),
		sp_vagg_obs( array( 'product_id' => 'y4', 'ingredient_key' => 'yogurt', 'title' => 'ماست چکیده میهن ۵۰۰ گرم', 'brand_id' => 'mihan', 'brand_name' => 'میهن', 'package_price' => 160000, 'package_quantity' => 0.5, 'unit_price' => 320000 ) ),
		sp_vagg_obs( array( 'product_id' => 'y5', 'ingredient_key' => 'yogurt', 'title' => 'ماست موسیر پرچرب کاله ۵۰۰ گرم', 'package_price' => 150000, 'package_quantity' => 0.5, 'unit_price' => 300000 ) ),
	);

	$res = sp_aggregate_variant_prices( 'yogurt', $obs, array( 'now' => $sp_vagg_now ) );
	sp_vagg_assert_same( $res['variant_count'], 2, 'only full-fat and low-fat standard yogurts remain' );
	sp_vagg_assert_same( $res['variants']['yogurt_full_fat|fat:full_fat|greek:false|strained:false']['reference_price'], 180000, 'full-fat yogurt' );
	sp_vagg_assert_same( $res['variants']['yogurt_low_fat|fat:low_fat|greek:false|strained:false']['reference_price'], 150000, 'low-fat yogurt' );
	sp_vagg_assert_same( count( $res['excluded_observations'] ), 3, 'Greek, strained, and shallot excluded' );
} );

// 17. Flour: pastry flour ("سه صفر / شیرینی‌پزی") separated from all-purpose flour; whole-wheat & bread excluded
sp_vagg_test( '17. Flour: pastry flour and all-purpose flour stay separate; whole-wheat and bread flour excluded', function () use ( $sp_vagg_now ): void {
	$obs = array(
		sp_vagg_obs( array( 'product_id' => 'f1', 'ingredient_key' => 'flour', 'title' => 'آرد سفید شیرینی‌پزی سه صفر گلها ۱ کیلوگرم', 'brand_id' => 'golha', 'brand_name' => 'گلها', 'package_price' => 220000, 'package_quantity' => 1, 'unit_price' => 220000 ) ),
		sp_vagg_obs( array( 'product_id' => 'f2', 'ingredient_key' => 'flour', 'title' => 'آرد سفید گندم همه‌منظوره رشد ۹۰۰ گرم', 'brand_id' => 'roshd', 'brand_name' => 'رشد', 'package_price' => 171000, 'package_quantity' => 0.9, 'unit_price' => 190000 ) ),
		sp_vagg_obs( array( 'product_id' => 'f3', 'ingredient_key' => 'flour', 'title' => 'آرد گندم کامل سبوس‌دار ۱ کیلوگرم', 'brand_id' => 'golha', 'brand_name' => 'گلها', 'package_price' => 160000, 'package_quantity' => 1, 'unit_price' => 160000 ) ),
		sp_vagg_obs( array( 'product_id' => 'f4', 'ingredient_key' => 'flour', 'title' => 'آرد نانوایی سنگک ۱۰۰۰ گرم', 'brand_id' => 'golha', 'brand_name' => 'گلها', 'package_price' => 130000, 'package_quantity' => 1, 'unit_price' => 130000 ) ),
	);

	$res = sp_aggregate_variant_prices( 'flour', $obs, array( 'now' => $sp_vagg_now ) );
	sp_vagg_assert_same( $res['variant_count'], 2, 'pastry and all-purpose separated' );
	sp_vagg_assert_same( $res['variants']['flour_pastry|type:pastry|bran:refined_white|extraction_grade:000_nol']['reference_price'], 220000, 'pastry flour' );
	sp_vagg_assert_same( $res['variants']['flour_all_purpose|type:all_purpose|bran:refined_white']['reference_price'], 190000, 'all-purpose flour' );
	sp_vagg_assert_same( count( $res['excluded_observations'] ), 2, 'whole-wheat and bread flour excluded' );
} );

// 18. Different package sizes (50g, 100g, 200g, 500g) of the same variant merge into one group
sp_vagg_test( '18. Different package sizes of identical variant merge cleanly without creating size-based variants', function () use ( $sp_vagg_now ): void {
	$obs = array(
		sp_vagg_obs( array( 'product_id' => 'p50', 'title' => 'کره حیوانی کاله ۵۰ گرم', 'package_price' => 80000, 'package_quantity' => 0.05, 'unit_price' => 1600000 ) ),
		sp_vagg_obs( array( 'product_id' => 'p100', 'title' => 'کره حیوانی کاله ۱۰۰ گرم', 'package_price' => 150000, 'package_quantity' => 0.10, 'unit_price' => 1500000 ) ),
		sp_vagg_obs( array( 'product_id' => 'p200', 'title' => 'کره حیوانی کاله ۲۰۰ گرم', 'package_price' => 296000, 'package_quantity' => 0.20, 'unit_price' => 1480000 ) ),
		sp_vagg_obs( array( 'product_id' => 'p500', 'title' => 'کره حیوانی کاله ۵۰۰ گرم', 'package_price' => 720000, 'package_quantity' => 0.50, 'unit_price' => 1440000 ) ),
	);

	$res = sp_aggregate_variant_prices( 'butter', $obs, array( 'now' => $sp_vagg_now ) );
	sp_vagg_assert_same( $res['variant_count'], 1, 'single variant group regardless of 4 package sizes' );
	$group = reset( $res['variants'] );
	sp_vagg_assert_same( $group['valid_sample_count'], 4, 'all 4 package sizes included' );
	sp_vagg_assert_same( $group['reference_price'], 1490000, 'median of [1.44M, 1.48M, 1.50M, 1.60M]' );
	sp_vagg_assert_true( ! isset( $group['attributes']['detected_package_tokens'] ), 'package tokens stripped from group attributes' );
} );

// 19. Different brands with identical variant aggregate together with equal brand weighting and max 3 recommended brands
sp_vagg_test( '19. Four distinct brands sharing identical variant aggregate into one group with max 3 recommended brands', function () use ( $sp_vagg_now ): void {
	$brands = array(
		'kalleh' => array( 'کاله', 1550000 ),
		'pegah'  => array( 'پگاه', 1420000 ),
		'mihan'  => array( 'میهن', 1500000 ),
		'haraz'  => array( 'هراز', 1580000 ),
	);
	$obs = array();
	$id  = 1;
	foreach ( $brands as $bid => $binfo ) {
		foreach ( array( 'digikala_fresh', 'snapp_market', 'okala' ) as $src ) {
			$obs[] = sp_vagg_obs(
				array(
					'product_id'    => 'p' . ( $id++ ),
					'brand_id'      => $bid,
					'brand_name'    => $binfo[0],
					'source'        => $src,
					'title'         => 'کره حیوانی ' . $binfo[0] . ' ۱۰۰ گرم',
					'package_price' => $binfo[1] / 10,
					'unit_price'    => $binfo[1],
				)
			);
		}
	}

	$res   = sp_aggregate_variant_prices( 'butter', $obs, array( 'now' => $sp_vagg_now ) );
	$group = reset( $res['variants'] );
	sp_vagg_assert_same( count( $group['brands'] ), 4, 'all 4 brands retained in brands map' );
	sp_vagg_assert_same( count( $group['recommended_brand_ids'] ), 3, 'recommended_brand_ids capped at 3' );
	sp_vagg_assert_same( $group['recommended_brand_ids'], array( 'haraz', 'kalleh', 'mihan' ), 'alphabetical tie-break, not cheapest-first (pegah is cheapest)' );
	sp_vagg_assert_same( $group['reference_price'], 1525000, 'median of [1.42M, 1.50M, 1.55M, 1.58M]' );
} );

// Run the remaining cases with the actual brand dictionary and adapters loaded.
require_once __DIR__ . "/../theme/inc/prices.php";
require_once __DIR__ . "/../theme/inc/price-fetch.php";
require_once __DIR__ . '/../theme/inc/price-brands.php';
require_once __DIR__ . '/../theme/inc/price-adapters.php';
require_once __DIR__ . '/../theme/inc/price-adapter-snapp.php';

function sp_vagg_run( array $rows, array $opts = array() ): array {
	global $sp_vagg_now;
	return sp_aggregate_variant_prices( 'butter', $rows, $opts + array( 'now' => $sp_vagg_now ) );
}

foreach ( array(
	'unknown vs known fat' => array( 'milk', 'شیر کاله', 'شیر پرچرب کاله' ),
	'known fat percentages' => array( 'milk', 'شیر پرچرب ۳٪', 'شیر پرچرب ۳٫۵٪' ),
	'fat vs no percent' => array( 'milk', 'شیر پرچرب', 'شیر پرچرب ۳٪' ),
	'egg grade' => array( 'egg', 'تخم مرغ گرید A', 'تخم مرغ گرید B' ),
	'unspecified grade' => array( 'egg', 'تخم مرغ گرید A', 'تخم مرغ' ),
	'cream sugar' => array( 'cream', 'خامه قنادی لبنی بدون شکر', 'خامه قنادی لبنی شیرین شده' ),
	'cheese fat' => array( 'whitecheese', 'پنیر سفید کم چرب', 'پنیر سفید پرچرب' ),
	'cocoa precision' => array( 'chocolate', 'شکلات تلخ ۶۰٫۰۰۱٪', 'شکلات تلخ ۶۰٫۰۰۲٪' ),
) as $name => $case ) {
	sp_vagg_test( $name, static function () use ( $case, $sp_vagg_now ): void {
		list( $key, $left, $right ) = $case;
		$rows = array();
		foreach ( array( $left, $right ) as $i => $title ) {
			$rows[] = sp_vagg_obs( array(
				'ingredient_key' => $key, 'product_id' => $i + 1, 'title' => $title,
				'unit' => sp_ingredients()[ $key ]['unit'], 'package_quantity' => 1,
				'package_price' => 150000, 'unit_price' => 150000,
			) );
		}
		$q = sp_aggregate_variant_prices( $key, $rows, array( 'now' => $sp_vagg_now ) );
		sp_vagg_assert_same( $q['variant_count'], 2, 'distinct groups' );
		sp_vagg_assert_same( $q['valid_sample_count'], 2, 'each group has a price' );
		if ( 'شیر کاله' === $left ) {
			sp_vagg_assert_true( $q['variants']['milk_unspecified|fat:unknown']['needs_review'], 'unknown isolated' );
		}
	} );
}

foreach ( array(
	'out of stock' => array( 'available' => false ),
	'bad stock' => array( 'available' => 'yes' ),
	'unverified sale' => array( 'regular_price_verified' => false ),
	'incompatible unit' => array( 'unit' => 'عدد' ),
	'no price' => array( 'package_price' => null ),
	'false unit price' => array( 'unit_price' => 500 ),
	'newly excluded' => array( 'title' => 'کره گیاهی مارگارین' ),
	'contradiction' => array( 'title' => 'کره گیاهی حیوانی' ),
	'unrecognized brand' => array( 'brand_id' => 'unknown' ),
) as $label => $patch ) {
	sp_vagg_test( $label, static function () use ( $patch ): void {
		$rows = array( sp_vagg_obs(), sp_vagg_obs( $patch + array( 'observed_at' => '2026-12-17T11:00:00+03:30' ) ) );
		foreach ( array( $rows, array_reverse( $rows ) ) as $pair ) {
			$q = sp_vagg_run( $pair );
			sp_vagg_assert_same( $q['valid_sample_count'], 0, 'old price never revived' );
			sp_vagg_assert_true( $q['needs_review'], 'no trusted quote' );
		}
	} );
}

foreach ( array(
	'equal time different price' => array( 'package_price' => 120000, 'unit_price' => 1200000 ),
	'equal time different type' => array( 'title' => 'کره حیوانی بدون نمک' ),
	'equal time unavailable' => array( 'available' => false ),
) as $label => $patch ) {
	sp_vagg_test( $label, static function () use ( $patch ): void {
		$rows = array( sp_vagg_obs(), sp_vagg_obs( $patch ) );
		foreach ( array( $rows, array_reverse( $rows ) ) as $pair ) {
			$q = sp_vagg_run( $pair );
			sp_vagg_assert_same( $q['valid_sample_count'], 0, 'tie cannot choose a price' );
			sp_vagg_assert_same( count( $q['review_observations'] ) + count( $q['excluded_observations'] ), 2, 'both accounted for' );
		}
	} );
}

sp_vagg_test( 'Reclassification replaces old variant', static function (): void {
	$new = sp_vagg_obs( array( 'title' => 'کره حیوانی بدون نمک کاله', 'observed_at' => '2026-12-17T11:00:00+03:30' ) );
	$q = sp_vagg_run( array( sp_vagg_obs(), $new, $new ) );
	sp_vagg_assert_same( $q['valid_sample_count'], 1, 'duplicate' );
	sp_vagg_assert_same( array_column( $q['variants'], 'variant_id' ), array( 'butter_animal_unsalted' ), 'only new variant' );
} );

sp_vagg_test( 'Source restrictions and timestamps', static function (): void {
	foreach ( array( array( 'source' => 'torob' ), array( 'source' => 'emalls' ), array( 'source' => 'mayadin' ), array( 'observed_at' => '2026-12-01' ), array( 'observed_at' => '2026-12-21' ) ) as $patch ) {
		sp_vagg_assert_same( sp_vagg_run( array( sp_vagg_obs( $patch ) ) )['valid_sample_count'], 0, 'blocked' );
	}
} );

sp_vagg_test( 'Only explicit location proof can satisfy a scoped request', static function (): void {
	$opts = array( 'expected_city' => 'tehran' );
	foreach ( array( array(), array( 'city' => 'تهران' ), array( 'location' => array( 'city' => 'تهران' ) ) ) as $patch ) {
		sp_vagg_assert_same( sp_vagg_run( array( sp_vagg_obs( $patch ) ), $opts )['valid_sample_count'], 0, 'unverified' );
	}
} );

sp_vagg_test( 'Separate adapter audits prevent city mixing', static function (): void {
	global $sp_vagg_now;
	$adapter = new SP_Snapp_Market_Adapter();
	$rows = $audits = array();
	foreach ( array( 'تهران', 'شیراز' ) as $i => $city ) {
		$raw = array( 'product_id' => 12, 'vendor_id' => 'shop' . $i, 'brand' => 'کاله', 'title' => 'کره حیوانی کاله ۱۰۰ گرم',
			'available' => true, 'regular_price_verified' => true, 'currency' => 'IRT', 'regular_price' => 150000,
			'location' => array( 'city' => $city, 'verified' => true ) );
		$res = $adapter->adapt_product( 'butter', $raw, array( 'observed_at' => $sp_vagg_now ) );
		$rows[] = $res['observation'];
		$audits[] = $res['audit'];
	}
	sp_vagg_assert_same( sp_vagg_run( $rows, compact( 'audits' ) )['valid_sample_count'], 0, 'mixed cities' );
	sp_vagg_assert_same( sp_vagg_run( $rows, array( 'audits' => $audits, 'expected_city' => 'tehran' ) )['valid_sample_count'], 1, 'one city' );
	sp_vagg_assert_same( sp_vagg_run( $rows, array( 'audits' => array_reverse( $audits ) ) )['review_reasons'], array( 'audit_mismatch' ), 'unaligned' );
} );

sp_vagg_test( 'Outlier rejection and permutation stability', static function (): void {
	$rows = array();
	foreach ( array( 149000, 150000, 151000, 152000, 1500000 ) as $i => $price ) {
		$rows[] = sp_vagg_obs( array( 'product_id' => $i + 1, 'package_price' => $price, 'unit_price' => $price * 10 ) );
	}
	foreach ( array( $rows, array_reverse( $rows ) ) as $list ) {
		$q = sp_vagg_run( $list );
		sp_vagg_assert_same( $q['valid_sample_count'], 4, 'one outlier' );
		sp_vagg_assert_same( reset( $q['variants'] )['reference_price'], 1505000, 'median' );
	}
} );

sp_vagg_test( 'Previous prices must match exact group', static function (): void {
	$rows = array( sp_vagg_obs(), sp_vagg_obs( array( 'product_id' => '2', 'title' => 'کره حیوانی بدون نمک' ) ) );
	$key = array_key_first( sp_vagg_run( $rows )['variants'] );
	$q = sp_vagg_run( $rows, array(
		'previous_variant_prices' => array( $key => 900000 ),
		'previous_variant_brand_prices' => array( $key => array( 'kalleh' => 900000 ) ),
	) );
	foreach ( $q['variants'] as $id => $group ) {
		foreach ( array( $group, $group['brands']['kalleh'] ) as $item ) {
			sp_vagg_assert_same( in_array( 'large_price_change_from_previous', $item['review_reasons'], true ), $id === $key, 'history isolation' );
		}
	}
} );

echo "\nAll {$sp_vagg_tests_passed} variant pricing scenarios passed.\n";
