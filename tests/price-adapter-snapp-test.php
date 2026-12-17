<?php
/**
 * Standalone executable test suite for Phase 4B — Snapp Market Price Adapter.
 *
 * Run command:
 *   php tests/price-adapter-snapp-test.php
 *
 * All fixtures below are SYNTHETIC test fixtures matching Soodpaz's documented
 * intermediate input contract for authorized single-vendor data.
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
if ( ! function_exists( 'update_option' ) ) {
	function update_option( string $key, $value, $autoload = null ): bool {
		$GLOBALS['sp_test_options'][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( string $key ): bool {
		unset( $GLOBALS['sp_test_options'][ $key ] );
		return true;
	}
}
if ( ! function_exists( 'wp_parse_args' ) ) {
	function wp_parse_args( array $args, array $defaults = array() ): array {
		return array_merge( $defaults, $args );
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
if ( ! function_exists( 'current_time' ) ) {
	function current_time( string $format ): string {
		return current_datetime()->format( $format );
	}
}

require_once __DIR__ . '/../theme/inc/helpers.php';
require_once __DIR__ . '/../theme/inc/recipe-data.php';
require_once __DIR__ . '/../theme/inc/prices.php';
require_once __DIR__ . '/../theme/inc/price-fetch.php';

require_once __DIR__ . '/../theme/inc/price-brands.php';
require_once __DIR__ . '/../theme/inc/price-aggregation.php';
require_once __DIR__ . '/../theme/inc/price-adapters.php';
require_once __DIR__ . '/../theme/inc/price-adapter-snapp.php';

/* ==========================================================================
 * TEST HARNESS & SYNTHETIC FIXTURES
 * ========================================================================== */

$sp_snapp_tests_passed = 0;
$sp_snapp_test_now     = '2026-12-17T10:30:00+03:30';

/**
 * Assert strict or floating-point equality.
 *
 * @param mixed  $actual   Actual value.
 * @param mixed  $expected Expected value.
 * @param string $label    Assertion description.
 */
function sp_snapp_assert_same( $actual, $expected, string $label ): void {
	if ( ( is_float( $actual ) || is_int( $actual ) ) && ( is_float( $expected ) || is_int( $expected ) ) ) {
		if ( is_float( $actual ) || is_float( $expected ) ) {
			if ( abs( (float) $actual - (float) $expected ) < 1e-6 ) {
				return;
			}
		} elseif ( $actual === $expected ) {
			return;
		}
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
 * @param string $label     Assertion description.
 */
function sp_snapp_assert_true( bool $condition, string $label ): void {
	if ( ! $condition ) {
		throw new RuntimeException( sprintf( 'Assertion failed [%s]', $label ) );
	}
}

/**
 * Run an isolated test scenario.
 *
 * @param string   $name Scenario title.
 * @param callable $fn   Test callback.
 */
function sp_snapp_test( string $name, callable $fn ): void {
	global $sp_snapp_tests_passed;
	$fn();
	$sp_snapp_tests_passed++;
	echo "PASS [{$sp_snapp_tests_passed}] {$name}\n";
}

/**
 * Build a SYNTHETIC intermediate Snapp Market single-vendor product fixture.
 *
 * @param array<string,mixed> $overrides Field overrides.
 * @return array<string,mixed>
 */
function sp_snapp_synthetic_fixture( array $overrides = array() ): array {
	$base = array(
		'product_id'    => 4484874,
		'vendor_id'     => 'syn_v3eezkj',
		'vendor_name'   => 'سوپرمارکت آزمایشی ظفر (داده مصنوعی تست)',
		'title'         => 'کره حیوانی پاستوریزه کاله ۱۰۰ گرمی',
		'available'     => true,
		'currency'      => 'IRT',
		'regular_price_verified' => true,
		'regular_price' => 155000,
		'selling_price' => 155000,
		'brand'         => array(
			'code'     => 'kalleh',
			'title_fa' => 'کاله',
			'title_en' => 'Kalleh',
		),
		'category'      => 'لبنیات > کره',
		'url'           => 'https://snapp.market/product/synthetic-kalleh-butter-100g/4484874',
		'location'      => array(
			'city'     => 'تهران',
			'province' => 'تهران',
			'region'   => 'ظفر',
			'verified' => true,
		),
	);

	return array_replace( $base, $overrides );
}

/* ==========================================================================
 * INDEPENDENT EXECUTABLE TEST SCENARIOS
 * ========================================================================== */

// 1. Default registry non-activation check + manual registration contract check
sp_snapp_test( '01. Adapter implements SP_Price_Source_Adapter_Interface and is NOT auto-activated in default registry', function (): void {
	$default_registry = sp_make_default_price_adapter_registry();
	sp_snapp_assert_same( $default_registry->has( 'snapp_market' ), false, 'snapp_market not auto-activated' );

	$adapter = new SP_Snapp_Market_Adapter();
	sp_snapp_assert_true( $adapter instanceof SP_Price_Source_Adapter_Interface, 'implements interface' );
	sp_snapp_assert_same( $adapter->get_source_id(), 'snapp_market', 'source_id' );
	sp_snapp_assert_same( $adapter->get_source_tier(), 1, 'tier 1' );

	$default_registry->register( $adapter );
	sp_snapp_assert_same( $default_registry->has( 'snapp_market' ), true, 'opt-in registration works' );
} );

// 2. Normal retail product transformation & strict 15-field observation vs separated audit trail
sp_snapp_test( '02. Normal retail product produces exact 15-field Phase 2 observation and separated audit metadata', function () use ( $sp_snapp_test_now ): void {
	$adapter = new SP_Snapp_Market_Adapter();
	$raw     = sp_snapp_synthetic_fixture();
	$res     = $adapter->adapt_product( 'butter', $raw, array( 'observed_at' => $sp_snapp_test_now ) );

	sp_snapp_assert_same( $res['accepted'], true, 'accepted' );
	sp_snapp_assert_same( $res['status'], 'available', 'available status' );

	$obs           = $res['observation'];
	$expected_keys = array(
		'product_id', 'ingredient_key', 'source', 'title',
		'package_price', 'package_quantity', 'unit', 'unit_price',
		'available', 'regular_price_verified', 'brand_id', 'brand_name',
		'brand_confidence', 'needs_review', 'observed_at',
	);
	sp_snapp_assert_same( array_keys( $obs ), $expected_keys, 'exact 15 observation fields' );
	sp_snapp_assert_same( $obs['product_id'], 'syn_v3eezkj:4484874', 'vendor-scoped product_id' );
	sp_snapp_assert_same( $obs['source'], 'snapp_market', 'source snapp_market' );
	sp_snapp_assert_same( $obs['package_price'], 155000.0, 'Toman package_price unchanged' );
	sp_snapp_assert_same( $obs['package_quantity'], 0.1, '100g -> 0.1 kg' );
	sp_snapp_assert_same( $obs['unit'], 'کیلو', 'butter unit' );
	sp_snapp_assert_same( $obs['unit_price'], 1550000.0, '1,550,000 Toman/kg' );
	sp_snapp_assert_same( $obs['brand_id'], 'kalleh', 'brand_id kalleh' );

	// Audit separation check
	sp_snapp_assert_true( ! isset( $obs['vendor'] ) && ! isset( $obs['product_url'] ) && ! isset( $obs['location'] ), 'audit fields separated' );
	sp_snapp_assert_same( $res['audit']['vendor']['vendor_id'], 'syn_v3eezkj', 'vendor_id in audit' );
	sp_snapp_assert_same( $res['audit']['catalog_product_id'], '4484874', 'catalog_product_id in audit' );
	sp_snapp_assert_same( $res['audit']['product_url'], 'https://snapp.market/product/synthetic-kalleh-butter-100g/4484874', 'product_url in audit' );
} );

// 3. Discounted product uses verified regular_price before discount, never discounted selling_price
sp_snapp_test( '03. Discounted retail product uses verified regular_price and ignores discounted selling_price', function () use ( $sp_snapp_test_now ): void {
	$adapter = new SP_Snapp_Market_Adapter();
	$raw     = sp_snapp_synthetic_fixture(
		array(
			'title'            => 'شیر پرچرب کاله ۱ لیتری',
			'regular_price'    => 165000,
			'selling_price'    => 140250,
			'discount_percent' => 15,
		)
	);

	$res = $adapter->adapt_product( 'milk', $raw, array( 'observed_at' => $sp_snapp_test_now ) );
	sp_snapp_assert_same( $res['accepted'], true, 'discounted item with verified regular_price accepted' );
	sp_snapp_assert_same( $res['observation']['package_price'], 165000.0, 'regular price 165,000 used' );
	sp_snapp_assert_same( $res['observation']['unit_price'], 165000.0, '165,000 Toman/L' );
	sp_snapp_assert_same( $res['audit']['price_evidence']['selling_price_toman'], 140250.0, 'discounted selling price recorded in audit' );
} );

// 4. Missing regular_price or unverified discount (discount claimed while regular == selling) is rejected
sp_snapp_test( '04. Missing regular_price or unverified discount is strictly rejected without selling_price substitution', function () use ( $sp_snapp_test_now ): void {
	$adapter = new SP_Snapp_Market_Adapter();

	$missing_reg = sp_snapp_synthetic_fixture(
		array(
			'regular_price' => null,
			'selling_price' => 135000,
		)
	);
	$res_a = $adapter->adapt_product( 'butter', $missing_reg, array( 'observed_at' => $sp_snapp_test_now ) );
	sp_snapp_assert_same( $res_a['accepted'], false, 'missing regular_price rejected' );
	sp_snapp_assert_same( $res_a['reason'], 'missing_regular_price', 'missing_regular_price reason' );

	$fake_reg = sp_snapp_synthetic_fixture(
		array(
			'regular_price'    => 135000,
			'selling_price'    => 135000,
			'discount_percent' => 15,
		)
	);
	$res_b = $adapter->adapt_product( 'butter', $fake_reg, array( 'observed_at' => $sp_snapp_test_now ) );
	sp_snapp_assert_same( $res_b['accepted'], false, 'unverified discounted regular price rejected' );
	sp_snapp_assert_same( $res_b['reason'], 'unverified_discounted_regular_price', 'unverified_discounted_regular_price reason' );
} );

// 5. Egg packages of 6, 12, 15, 20, and 30 counts with full floating-point precision
sp_snapp_test( '05. Egg packages of 6, 12, 15, 20, and 30 counts normalize to exact per-egg unit price', function () use ( $sp_snapp_test_now ): void {
	$adapter = new SP_Snapp_Market_Adapter();
	$packs   = array(
		6  => array( 'تخم مرغ تازه مروارید بسته ۶ عددی', 250000 ),
		12 => array( 'تخم مرغ تازه مروارید ۱۲ عددی', 500000 ),
		15 => array( 'تخم مرغ تازه مروارید ۱۵ تایی', 615000 ),
		20 => array( 'تخم مرغ تازه مروارید بسته ۲۰ عددی', 810000 ),
		30 => array( 'تخم مرغ تازه مروارید شانه ۳۰ تایی ۱۸۰۰ گرم', 1200000 ),
	);

	foreach ( $packs as $expected_count => $spec ) {
		$raw = sp_snapp_synthetic_fixture(
			array(
				'product_id'    => 5000 + $expected_count,
				'url'           => null,
				'title'         => $spec[0],
				'brand'         => 'مروارید',
				'regular_price' => $spec[1],
				'selling_price' => $spec[1],
			)
		);
		$res = $adapter->adapt_product( 'egg', $raw, array( 'observed_at' => $sp_snapp_test_now ) );
		sp_snapp_assert_same( $res['accepted'], true, "egg {$expected_count}-pack accepted" );
		sp_snapp_assert_same( $res['observation']['package_quantity'], (float) $expected_count, "egg {$expected_count}-pack quantity" );
		sp_snapp_assert_same( $res['observation']['unit'], 'عدد', 'egg purchase unit' );
		sp_snapp_assert_same( $res['observation']['unit_price'], (float) $spec[1] / (float) $expected_count, "egg {$expected_count}-pack exact unit_price" );
	}
} );

// 6. Multipacks (valid multipacks accepted, ambiguous or wholesale 24-pack cartons rejected)
sp_snapp_test( '06. Valid multipacks compute total volume/weight while ambiguous or wholesale multipacks are rejected', function () use ( $sp_snapp_test_now ): void {
	$adapter = new SP_Snapp_Market_Adapter();

	$valid = sp_snapp_synthetic_fixture(
		array(
			'url'           => null,
			'title'         => 'شیر کم چرب پگاه ۱ لیتری بسته ۴ عددی',
			'brand'         => 'پگاه',
			'regular_price' => 620000,
			'selling_price' => 620000,
		)
	);
	$res_ok = $adapter->adapt_product( 'milk', $valid, array( 'observed_at' => $sp_snapp_test_now ) );
	sp_snapp_assert_same( $res_ok['accepted'], true, '4x1L multipack accepted' );
	sp_snapp_assert_same( $res_ok['observation']['package_quantity'], 4.0, '4.0 L total' );
	sp_snapp_assert_same( $res_ok['observation']['unit_price'], 155000.0, '155,000 Toman/L' );

	$ambiguous = sp_snapp_synthetic_fixture(
		array(
			'url'   => null,
			'title' => 'آرد سفید بسته ۴ عددی وزن ۱ کیلوگرم',
		)
	);
	sp_snapp_assert_same( $adapter->adapt_product( 'flour', $ambiguous, array( 'observed_at' => $sp_snapp_test_now ) )['accepted'], false, 'ambiguous multipack rejected' );

	$wholesale_case = sp_snapp_synthetic_fixture(
		array(
			'url'   => null,
			'title' => 'شیر کاله ۲۰۰ میلی لیتری بسته ۲۴ عددی',
		)
	);
	$res_ws = $adapter->adapt_product( 'milk', $wholesale_case, array( 'observed_at' => $sp_snapp_test_now ) );
	sp_snapp_assert_same( $res_ws['accepted'], false, '24-pack carton rejected' );
	sp_snapp_assert_same( $res_ws['reason'], 'wholesale_multipack_quantity', 'wholesale_multipack_quantity code' );
} );

// 7. Currency conversion: Rial (IRR) converted to Toman ONCE; Toman (IRT) kept as-is; uncertain currency rejected
sp_snapp_test( '07. Rial converts to Toman once, Toman stays unchanged, and uncertain currency denominations are rejected', function () use ( $sp_snapp_test_now ): void {
	$adapter = new SP_Snapp_Market_Adapter();

	// IRR -> IRT once (1,550,000 Rials -> 155,000 Tomans)
	$rial_item = sp_snapp_synthetic_fixture(
		array(
			'currency'      => 'IRR',
			'regular_price' => 1550000,
			'selling_price' => 1400000,
		)
	);
	$res_irr = $adapter->adapt_product( 'butter', $rial_item, array( 'observed_at' => $sp_snapp_test_now ) );
	sp_snapp_assert_same( $res_irr['accepted'], true, 'IRR accepted' );
	sp_snapp_assert_same( $res_irr['observation']['package_price'], 155000.0, '1,550,000 IRR -> 155,000 IRT once' );
	sp_snapp_assert_same( $res_irr['observation']['unit_price'], 1550000.0, '1,550,000 IRT/kg' );

	// Persian currency label 'تومانء' -> IRT factor 1.0
	$toman_item = sp_snapp_synthetic_fixture(
		array(
			'currency'      => 'تومانء',
			'regular_price' => '۱۵۵,۰۰۰',
			'selling_price' => '۱۵۵,۰۰۰',
		)
	);
	$res_irt = $adapter->adapt_product( 'butter', $toman_item, array( 'observed_at' => $sp_snapp_test_now ) );
	sp_snapp_assert_same( $res_irt['accepted'], true, 'Persian تومانء accepted' );
	sp_snapp_assert_same( $res_irt['observation']['package_price'], 155000.0, '155,000 IRT not divided by 10' );

	// Missing / uncertain currency -> strictly rejected
	foreach ( array( null, '', 'USD', 'unknown', 'ریال یا تومان' ) as $bad_curr ) {
		$uncertain = sp_snapp_synthetic_fixture( array( 'currency' => $bad_curr ) );
		$res_bad   = $adapter->adapt_product( 'butter', $uncertain, array( 'observed_at' => $sp_snapp_test_now ) );
		sp_snapp_assert_same( $res_bad['accepted'], false, 'uncertain currency rejected' );
		sp_snapp_assert_same( $res_bad['reason'], 'uncertain_currency_denomination', 'uncertain_currency_denomination code' );
	}
} );

// 8. Marketplace minimum prices ("از ...") rejected across price string, price_label, and flag
sp_snapp_test( '08. Marketplace minimum prices containing "از" are strictly rejected', function () use ( $sp_snapp_test_now ): void {
	$adapter = new SP_Snapp_Market_Adapter();

	$in_price = sp_snapp_synthetic_fixture( array( 'regular_price' => 'از ۱۴۹,۹۰۰ تومانء' ) );
	$res_a    = $adapter->adapt_product( 'butter', $in_price, array( 'observed_at' => $sp_snapp_test_now ) );
	sp_snapp_assert_same( $res_a['accepted'], false, 'از in regular_price rejected' );
	sp_snapp_assert_same( $res_a['reason'], 'marketplace_minimum_price_rejected', 'marketplace_minimum_price_rejected code' );

	$in_label = sp_snapp_synthetic_fixture( array( 'price_label' => 'از 149,900 تومانء' ) );
	$res_b    = $adapter->adapt_product( 'butter', $in_label, array( 'observed_at' => $sp_snapp_test_now ) );
	sp_snapp_assert_same( $res_b['accepted'], false, 'از in price_label rejected' );
	sp_snapp_assert_same( $res_b['reason'], 'marketplace_minimum_price_rejected', 'label marketplace min code' );

	$by_flag = sp_snapp_synthetic_fixture( array( 'is_marketplace_min' => true ) );
	$res_c   = $adapter->adapt_product( 'butter', $by_flag, array( 'observed_at' => $sp_snapp_test_now ) );
	sp_snapp_assert_same( $res_c['accepted'], false, 'is_marketplace_min flag rejected' );
} );

// 9. First-purchase promotions ("ویژه خرید اول!") rejected
sp_snapp_test( '09. First-purchase promotions rejected via flag, promotion_type, or section banner', function () use ( $sp_snapp_test_now ): void {
	$adapter = new SP_Snapp_Market_Adapter();

	$flag_item = sp_snapp_synthetic_fixture( array( 'is_first_purchase' => true ) );
	sp_snapp_assert_same( $adapter->adapt_product( 'butter', $flag_item, array( 'observed_at' => $sp_snapp_test_now ) )['reason'], 'first_purchase_promotion_rejected', 'flag rejected' );

	$banner_item = sp_snapp_synthetic_fixture( array( 'section_title' => 'ویژه خرید اول!' ) );
	sp_snapp_assert_same( $adapter->adapt_product( 'butter', $banner_item, array( 'observed_at' => $sp_snapp_test_now ) )['reason'], 'first_purchase_promotion_rejected', 'section_title ویژه خرید اول rejected' );

	$type_item = sp_snapp_synthetic_fixture( array( 'promotion_type' => 'first_order_discount' ) );
	sp_snapp_assert_same( $adapter->adapt_product( 'butter', $type_item, array( 'observed_at' => $sp_snapp_test_now ) )['reason'], 'first_purchase_promotion_rejected', 'promotion_type first_order rejected' );
} );

// 10. Membership-exclusive ("ویژه پرو") prices rejected
sp_snapp_test( '10. Membership-exclusive and Snapp Pro prices rejected', function () use ( $sp_snapp_test_now ): void {
	$adapter = new SP_Snapp_Market_Adapter();

	$pro_flag = sp_snapp_synthetic_fixture( array( 'is_pro_exclusive' => true ) );
	sp_snapp_assert_same( $adapter->adapt_product( 'butter', $pro_flag, array( 'observed_at' => $sp_snapp_test_now ) )['reason'], 'membership_exclusive_price_rejected', 'is_pro_exclusive rejected' );

	$pro_label = sp_snapp_synthetic_fixture( array( 'price_label' => 'ویژه پرو' ) );
	sp_snapp_assert_same( $adapter->adapt_product( 'butter', $pro_label, array( 'observed_at' => $sp_snapp_test_now ) )['reason'], 'membership_exclusive_price_rejected', 'ویژه پرو label rejected' );
} );

// 11. Wholesale and bulk ("فله") commodity offers rejected
sp_snapp_test( '11. Wholesale, min_order_qty > 1, and bulk ("فله") commodities rejected', function () use ( $sp_snapp_test_now ): void {
	$adapter = new SP_Snapp_Market_Adapter();

	$bulk_rice = sp_snapp_synthetic_fixture(
		array(
			'url'   => null,
			'title' => 'برنج ایرانی طارم فله (۱۰ کیلوگرم)',
		)
	);
	$res_bulk = $adapter->adapt_product( 'rice', $bulk_rice, array( 'observed_at' => $sp_snapp_test_now ) );
	sp_snapp_assert_same( $res_bulk['accepted'], false, 'فله rice rejected' );
	sp_snapp_assert_same( $res_bulk['reason'], 'wholesale_or_bulk_excluded', 'wholesale_or_bulk_excluded code' );

	$min_qty = sp_snapp_synthetic_fixture( array( 'min_order_qty' => 3 ) );
	$res_min = $adapter->adapt_product( 'butter', $min_qty, array( 'observed_at' => $sp_snapp_test_now ) );
	sp_snapp_assert_same( $res_min['accepted'], false, 'min_order_qty > 1 rejected' );
	sp_snapp_assert_same( $res_min['reason'], 'wholesale_min_order_limit', 'wholesale_min_order_limit code' );
} );

// 12. Parenthesized weights/volumes and gram/kg/ml/L conversions (e.g. "(۵ کیلوگرم)", "۹۴۶ میلی لیتری")
sp_snapp_test( '12. Parenthesized weights, grams, kilograms, liters, and milliliters convert accurately', function () use ( $sp_snapp_test_now ): void {
	$adapter = new SP_Snapp_Market_Adapter();

	$rice_5kg = sp_snapp_synthetic_fixture(
		array(
			'url'           => null,
			'title'         => 'برنج ایرانی هاشمی گلستان (۵ کیلوگرم)',
			'brand'         => 'گلستان',
			'regular_price' => 3250000,
			'selling_price' => 3250000,
		)
	);
	$res_rice = $adapter->adapt_product( 'rice', $rice_5kg, array( 'observed_at' => $sp_snapp_test_now ) );
	sp_snapp_assert_same( $res_rice['accepted'], true, 'parenthesized (۵ کیلوگرم) accepted' );
	sp_snapp_assert_same( $res_rice['observation']['package_quantity'], 5.0, '5.0 kg' );
	sp_snapp_assert_same( $res_rice['observation']['unit_price'], 650000.0, '650,000 Toman/kg' );

	$milk_946ml = sp_snapp_synthetic_fixture(
		array(
			'url'           => null,
			'title'         => 'شیر کم چرب تازه پگاه ۹۴۶ میلی لیتری',
			'brand'         => 'پگاه',
			'regular_price' => 141900,
			'selling_price' => 141900,
		)
	);
	$res_milk = $adapter->adapt_product( 'milk', $milk_946ml, array( 'observed_at' => $sp_snapp_test_now ) );
	sp_snapp_assert_same( $res_milk['accepted'], true, '946 ml milk accepted' );
	sp_snapp_assert_same( $res_milk['observation']['package_quantity'], 0.946, '0.946 L' );
	sp_snapp_assert_same( $res_milk['observation']['unit_price'], 150000.0, '150,000 Toman/L' );
} );

// 13. Conflicting and unrealistic package quantities rejected
sp_snapp_test( '13. Conflicting package_spec vs title quantities, dual-size titles, and unrealistic quantities rejected', function () use ( $sp_snapp_test_now ): void {
	$adapter = new SP_Snapp_Market_Adapter();

	// Title says 100g, structured package_spec says 250g
	$spec_conflict = sp_snapp_synthetic_fixture(
		array(
			'title'        => 'کره حیوانی کاله ۱۰۰ گرمی',
			'package_spec' => array( 'net_weight_g' => 250 ),
		)
	);
	$res_sc = $adapter->adapt_product( 'butter', $spec_conflict, array( 'observed_at' => $sp_snapp_test_now ) );
	sp_snapp_assert_same( $res_sc['accepted'], false, 'package_spec conflict rejected' );
	sp_snapp_assert_same( $res_sc['reason'], 'inconsistent_package_size', 'inconsistent_package_size code' );

	// Dual conflicting weights inside title
	$dual_title = sp_snapp_synthetic_fixture(
		array(
			'url'   => null,
			'title' => 'کره حیوانی کاله ۱۰۰ گرمی (۵۰۰ گرم)',
		)
	);
	$res_dt = $adapter->adapt_product( 'butter', $dual_title, array( 'observed_at' => $sp_snapp_test_now ) );
	sp_snapp_assert_same( $res_dt['accepted'], false, 'dual conflicting weights in title rejected' );
	sp_snapp_assert_same( $res_dt['reason'], 'ambiguous_or_conflicting_quantity', 'ambiguous_or_conflicting_quantity code' );

	// Unrealistic 50kg butter drum
	$unrealistic = sp_snapp_synthetic_fixture(
		array(
			'url'   => null,
			'title' => 'کره حیوانی کاله ۵۰ کیلوگرمی',
		)
	);
	$res_un = $adapter->adapt_product( 'butter', $unrealistic, array( 'observed_at' => $sp_snapp_test_now ) );
	sp_snapp_assert_same( $res_un['accepted'], false, '50kg butter rejected' );
	sp_snapp_assert_same( $res_un['reason'], 'unrealistic_package_quantity', 'unrealistic_package_quantity code' );
} );

// 14. Missing vendor identification rejected
sp_snapp_test( '14. Missing or generic marketplace vendor identification is strictly rejected', function () use ( $sp_snapp_test_now ): void {
	$adapter = new SP_Snapp_Market_Adapter();

	$no_vendor = sp_snapp_synthetic_fixture( array( 'vendor_id' => '' ) );
	sp_snapp_assert_same( $adapter->adapt_product( 'butter', $no_vendor, array( 'observed_at' => $sp_snapp_test_now ) )['reason'], 'missing_or_invalid_vendor_id', 'empty vendor_id rejected' );

	$global_vendor = sp_snapp_synthetic_fixture( array( 'vendor_id' => 'marketplace' ) );
	sp_snapp_assert_same( $adapter->adapt_product( 'butter', $global_vendor, array( 'observed_at' => $sp_snapp_test_now ) )['reason'], 'missing_or_invalid_vendor_id', 'generic marketplace vendor token rejected' );
} );

// 15. Same catalog product across two distinct vendors kept distinct; duplicate within same vendor deduplicated in Phase 2
sp_snapp_test( '15. Same catalog product_id across distinct Snapp vendors stays distinct while same-vendor duplicate deduplicates', function () use ( $sp_snapp_test_now ): void {
	$adapter = new SP_Snapp_Market_Adapter();

	$batch = $adapter->adapt_products(
		'butter',
		array(
			sp_snapp_synthetic_fixture( array( 'vendor_id' => 'syn_va1', 'product_id' => 4484874, 'regular_price' => 140000, 'selling_price' => 140000 ) ),
			sp_snapp_synthetic_fixture( array( 'vendor_id' => 'syn_vb2', 'product_id' => 4484874, 'regular_price' => 150000, 'selling_price' => 150000 ) ),
			sp_snapp_synthetic_fixture( array( 'vendor_id' => 'syn_vc3', 'product_id' => 4484874, 'regular_price' => 160000, 'selling_price' => 160000 ) ),
		),
		array( 'observed_at' => $sp_snapp_test_now )
	);

	sp_snapp_assert_same( $batch['observations'][0]['product_id'], 'syn_va1:4484874', 'vendor A scoped ID' );
	sp_snapp_assert_same( $batch['observations'][1]['product_id'], 'syn_vb2:4484874', 'vendor B scoped ID' );
	sp_snapp_assert_same( $batch['observations'][2]['product_id'], 'syn_vc3:4484874', 'vendor C scoped ID' );

	// Add a newer duplicate for Vendor A (`syn_va1:4484874`) and run Phase 2 aggregation
	$newer_va1 = $adapter->adapt_product(
		'butter',
		sp_snapp_synthetic_fixture( array( 'vendor_id' => 'syn_va1', 'product_id' => 4484874, 'regular_price' => 155000, 'selling_price' => 155000 ) ),
		array( 'observed_at' => '2026-12-17T11:30:00+03:30' )
	);

	$agg = sp_aggregate_ingredient_prices(
		'butter',
		array_merge( $batch['observations'], array( $newer_va1['observation'] ) ),
		array( 'now' => '2026-12-17T12:00:00+03:30' )
	);

	sp_snapp_assert_same( $agg['valid_sample_count'], 3, '3 distinct vendor products after deduplicating syn_va1' );
	sp_snapp_assert_same( $agg['reference_price'], 1550000, 'median of [1.55M, 1.50M, 1.60M] = 1,550,000' );
} );

// 16. Explicit availability requirement & unavailable product tombstone preservation
sp_snapp_test( '16. Missing availability is rejected while available=false emits tombstone suppressing older vendor price', function () use ( $sp_snapp_test_now ): void {
	$adapter = new SP_Snapp_Market_Adapter();

	// Missing availability -> rejected
	$missing_avail = sp_snapp_synthetic_fixture();
	unset( $missing_avail['available'] );
	$res_miss = $adapter->adapt_product( 'butter', $missing_avail, array( 'observed_at' => $sp_snapp_test_now ) );
	sp_snapp_assert_same( $res_miss['accepted'], false, 'missing available key rejected' );
	sp_snapp_assert_same( $res_miss['reason'], 'missing_explicit_availability', 'missing_explicit_availability code' );

	// Non-boolean availability (1) -> rejected
	$int_avail = sp_snapp_synthetic_fixture( array( 'available' => 1 ) );
	sp_snapp_assert_same( $adapter->adapt_product( 'butter', $int_avail, array( 'observed_at' => $sp_snapp_test_now ) )['accepted'], false, 'non-bool available rejected' );

	// Tombstone suppression in Phase 2 for the exact vendor+product (`syn_v3eezkj:4484874`)
	$old_avail = $adapter->adapt_product(
		'butter',
		sp_snapp_synthetic_fixture( array( 'regular_price' => 110000, 'selling_price' => 110000 ) ),
		array( 'observed_at' => '2026-12-15T09:00:00+03:30' )
	);
	$new_oos = $adapter->adapt_product(
		'butter',
		sp_snapp_synthetic_fixture( array( 'available' => false, 'regular_price' => null, 'selling_price' => null, 'currency' => null ) ),
		array( 'observed_at' => '2026-12-17T11:00:00+03:30' )
	);
	sp_snapp_assert_same( $new_oos['accepted'], true, 'unavailable tombstone accepted' );
	sp_snapp_assert_same( $new_oos['observation']['available'], false, 'available === false' );

	$agg = sp_aggregate_ingredient_prices(
		'butter',
		array( $old_avail['observation'], $new_oos['observation'] ),
		array( 'now' => '2026-12-17T12:00:00+03:30' )
	);
	sp_snapp_assert_same( $agg['reference_price'], null, 'stale price suppressed by newer unavailable observation' );
} );

// 17. Location conflicts: cross-city mixing blocked in expected_city mode, payload conflict, and batch mode
sp_snapp_test( '17. Cross-city price mixing prevented across expected_city, payload conflicts, and multi-city batches', function () use ( $sp_snapp_test_now ): void {
	$adapter = new SP_Snapp_Market_Adapter();

	// A. expected_city = 'tehran' rejects Shiraz vendor
	$shiraz_item = sp_snapp_synthetic_fixture(
		array(
			'vendor_id' => 'syn_shiraz1',
			'location'  => array( 'city' => 'شیراز', 'province' => 'فارس', 'verified' => true ),
		)
	);
	$res_city = $adapter->adapt_product(
		'butter',
		$shiraz_item,
		array( 'observed_at' => $sp_snapp_test_now, 'expected_city' => 'tehran' )
	);
	sp_snapp_assert_same( $res_city['accepted'], false, 'Shiraz rejected under Tehran scope' );
	sp_snapp_assert_same( $res_city['reason'], 'location_city_conflict', 'location_city_conflict code' );

	// B. Internal conflict between vendor.city and location.city
	$internal_conflict = sp_snapp_synthetic_fixture(
		array(
			'vendor'   => array( 'id' => 'syn_v3eezkj', 'city' => 'مشهد' ),
			'location' => array( 'city' => 'تهران', 'verified' => true ),
		)
	);
	$res_ic = $adapter->adapt_product( 'butter', $internal_conflict, array( 'observed_at' => $sp_snapp_test_now ) );
	sp_snapp_assert_same( $res_ic['accepted'], false, 'internal vendor/location city conflict rejected' );
	sp_snapp_assert_same( $res_ic['reason'], 'location_city_conflict', 'internal conflict code' );

	// C. Unscoped batch mixing Tehran and Isfahan items rejects mixed batch without blending cities
	$tehran_item  = sp_snapp_synthetic_fixture( array( 'vendor_id' => 'syn_teh1' ) );
	$isfahan_item = sp_snapp_synthetic_fixture(
		array(
			'vendor_id' => 'syn_isf1',
			'location'  => array( 'city' => 'اصفهان', 'verified' => true ),
		)
	);
	$mixed_batch = $adapter->adapt_products(
		'butter',
		array( $tehran_item, $isfahan_item ),
		array( 'observed_at' => $sp_snapp_test_now )
	);
	sp_snapp_assert_same( count( $mixed_batch['observations'] ), 0, 'mixed-city batch prevented from emitting blended observations' );
	sp_snapp_assert_same( $mixed_batch['rejected'][0]['reason'], 'batch_location_city_conflict', 'batch_location_city_conflict code' );
} );

// 18. Missing location is NEVER fabricated; expected_city scope rejects unverified/missing location
sp_snapp_test( '18. Missing location metadata remains unknown/null and is rejected when expected_city is enforced', function () use ( $sp_snapp_test_now ): void {
	$adapter = new SP_Snapp_Market_Adapter();
	$no_loc  = sp_snapp_synthetic_fixture( array( 'location' => null ) );

	$res_unscoped = $adapter->adapt_product( 'butter', $no_loc, array( 'observed_at' => $sp_snapp_test_now ) );
	sp_snapp_assert_same( $res_unscoped['accepted'], true, 'accepted when no city scope enforced' );
	sp_snapp_assert_same( $res_unscoped['audit']['location']['city'], null, 'city is null, never fabricated as Tehran' );
	sp_snapp_assert_same( $res_unscoped['audit']['location']['status'], 'unknown', 'location status unknown' );
	sp_snapp_assert_same( $res_unscoped['audit']['location']['verified'], false, 'location verified false' );

	$res_scoped = $adapter->adapt_product(
		'butter',
		$no_loc,
		array( 'observed_at' => $sp_snapp_test_now, 'expected_city' => 'تهران' )
	);
	sp_snapp_assert_same( $res_scoped['accepted'], false, 'unverified location rejected when expected_city is set' );
	sp_snapp_assert_same( $res_scoped['reason'], 'unverified_location_for_city_scope', 'unverified_location_for_city_scope code' );
} );

// 19. Unknown brand handling: never fabricated, flagged for review, quarantined in Phase 2 review_observations
sp_snapp_test( '19. Unknown brand is never fabricated and routes cleanly to Phase 2 review_observations', function () use ( $sp_snapp_test_now ): void {
	$adapter = new SP_Snapp_Market_Adapter();
	$unknown = sp_snapp_synthetic_fixture(
		array(
			'url'   => null,
			'title' => 'کره حیوانی محلی سبلان ۱۰۰ گرمی',
			'brand' => '',
		)
	);

	$res = $adapter->adapt_product( 'butter', $unknown, array( 'observed_at' => $sp_snapp_test_now ) );
	sp_snapp_assert_same( $res['accepted'], true, 'observation emitted for Phase 2 quarantine' );
	sp_snapp_assert_same( $res['observation']['brand_id'], '', 'brand_id not fabricated' );
	sp_snapp_assert_same( $res['observation']['brand_name'], '', 'brand_name not fabricated' );
	sp_snapp_assert_same( $res['observation']['brand_confidence'], 'low', 'low brand_confidence' );
	sp_snapp_assert_same( $res['observation']['needs_review'], true, 'needs_review true' );

	$agg = sp_aggregate_ingredient_prices( 'butter', array( $res['observation'] ), array( 'now' => '2026-12-17T12:00:00+03:30' ) );
	sp_snapp_assert_same( $agg['reference_price'], null, 'unknown brand not auto-aggregated' );
	sp_snapp_assert_same( count( $agg['review_observations'] ), 1, 'held in review_observations' );
} );

// 20. Persian and Arabic digit normalization across IDs, titles, decimals, and price strings
sp_snapp_test( '20. Persian and Arabic digits in product_id, vendor_id, title quantities, and prices normalize cleanly', function () use ( $sp_snapp_test_now ): void {
	$adapter = new SP_Snapp_Market_Adapter();
	$raw     = sp_snapp_synthetic_fixture(
		array(
			'product_id'       => '٤٠٧٩٦٥٧',
			'vendor_id'        => 'syn_v٠١٢',
			'url'              => null,
			'title'            => 'شیر پرچرب میهن ١٫٥ لیتری',
			'brand'            => 'میهن',
			'currency'         => 'تومان',
			'regular_price'    => '٢٥٥٬٠٠٠',
			'selling_price'    => '٢٤٠٬٠٠٠',
			'discount_percent' => '٦٪',
		)
	);

	$res = $adapter->adapt_product( 'milk', $raw, array( 'observed_at' => $sp_snapp_test_now ) );
	sp_snapp_assert_same( $res['accepted'], true, 'Persian/Arabic digits accepted' );
	sp_snapp_assert_same( $res['observation']['product_id'], 'syn_v012:4079657', 'ASCII normalized scoped ID' );
	sp_snapp_assert_same( $res['observation']['package_quantity'], 1.5, '1.5 L parsed' );
	sp_snapp_assert_same( $res['observation']['package_price'], 255000.0, '255,000 Toman regular price' );
	sp_snapp_assert_same( $res['observation']['unit_price'], 170000.0, '170,000 Toman/L' );
} );

// 21. Domain product distinction (margarine vs butter, flavored milk vs plain milk, breakfast cream vs pastry cream)
sp_snapp_test( '21. Distinct product variants (margarine, chocolate milk, breakfast cream) rejected for mismatched ingredient', function () use ( $sp_snapp_test_now ): void {
	$adapter = new SP_Snapp_Market_Adapter();

	$margarine = sp_snapp_synthetic_fixture( array( 'url' => null, 'title' => 'کره گیاهی لادن ۱۰۰ گرمی' ) );
	sp_snapp_assert_same( $adapter->adapt_product( 'butter', $margarine, array( 'observed_at' => $sp_snapp_test_now ) )['accepted'], false, 'margarine rejected for butter' );

	$flavored_milk = sp_snapp_synthetic_fixture( array( 'url' => null, 'title' => 'شیر موز کم چرب کاله ۲۰۰ میلی لیتری' ) );
	sp_snapp_assert_same( $adapter->adapt_product( 'milk', $flavored_milk, array( 'observed_at' => $sp_snapp_test_now ) )['accepted'], false, 'banana milk rejected for plain milk' );

	$breakfast_cream = sp_snapp_synthetic_fixture( array( 'url' => null, 'title' => 'خامه صبحانه پگاه ۲۰۰ گرمی' ) );
	sp_snapp_assert_same( $adapter->adapt_product( 'cream', $breakfast_cream, array( 'observed_at' => $sp_snapp_test_now ) )['accepted'], false, 'breakfast cream rejected for pastry cream' );
	sp_snapp_assert_same( $adapter->adapt_product( 'freshcream', $breakfast_cream, array( 'observed_at' => $sp_snapp_test_now ) )['accepted'], true, 'breakfast cream accepted for freshcream' );
} );

// 22. URL domain and ID integrity validation (blocks external/Torob/Emalls or mismatched product IDs)
sp_snapp_test( '22. External URLs, prohibited aggregators, and mismatched product permalink IDs rejected', function () use ( $sp_snapp_test_now ): void {
	$adapter = new SP_Snapp_Market_Adapter();

	$torob_url = sp_snapp_synthetic_fixture( array( 'url' => 'https://torob.com/p/4484874/' ) );
	sp_snapp_assert_same( $adapter->adapt_product( 'butter', $torob_url, array( 'observed_at' => $sp_snapp_test_now ) )['reason'], 'prohibited_price_source', 'torob URL blocked' );

	$wrong_id_url = sp_snapp_synthetic_fixture( array( 'product_id' => 4484874, 'url' => 'https://snapp.market/product/butter/9999999' ) );
	sp_snapp_assert_same( $adapter->adapt_product( 'butter', $wrong_id_url, array( 'observed_at' => $sp_snapp_test_now ) )['reason'], 'invalid_product_url', 'mismatched permalink product ID rejected' );

	$wrong_vendor_url = sp_snapp_synthetic_fixture( array( 'vendor_id' => 'syn_v3eezkj', 'url' => 'https://snapp.market/supermarket/store/other_vendor' ) );
	sp_snapp_assert_same( $adapter->adapt_product( 'butter', $wrong_vendor_url, array( 'observed_at' => $sp_snapp_test_now ) )['reason'], 'invalid_product_url', 'mismatched permalink vendor code rejected' );
} );

// 23. Input immutability guarantee
sp_snapp_test( '23. Raw input arrays and context options are never mutated', function () use ( $sp_snapp_test_now ): void {
	$adapter  = new SP_Snapp_Market_Adapter();
	$products = array(
		sp_snapp_synthetic_fixture( array( 'product_id' => '٤٤٨٤٨٧٤', 'regular_price' => '۱۵۵,۰۰۰' ) ),
		sp_snapp_synthetic_fixture( array( 'available' => false ) ),
		'invalid_scalar_entry',
	);
	$context       = array( 'observed_at' => $sp_snapp_test_now, 'expected_city' => 'تهران' );
	$snap_products = serialize( $products );
	$snap_context  = serialize( $context );

	$adapter->adapt_products( 'butter', $products, $context );

	sp_snapp_assert_same( serialize( $products ), $snap_products, 'products array untouched' );
	sp_snapp_assert_same( serialize( $context ), $snap_context, 'context array untouched' );
} );

// 24. Full end-to-end integration: Phase 1 + Phase 3 (Digikala Fresh) + Phase 4B (Snapp Market) + Phase 2 (3-stage aggregation)
sp_snapp_test( '24. Full multi-store integration across Digikala Fresh and Snapp Market into Phase 2 3-stage aggregation', function () use ( $sp_snapp_test_now ): void {
	$registry = sp_make_default_price_adapter_registry();
	$registry->register( new SP_Snapp_Market_Adapter() );

	// Synthetic Digikala Fresh payloads (in Rials):
	// - Kalleh: 1,400,000; 1,500,000; 1,600,000 Toman/kg -> Digikala median = 1,500,000
	// - Pegah:  1,400,000 Toman/kg
	// - Mihan:  1,500,000 Toman/kg
	$dk_make = static function ( int $id, string $title, string $brand_code, string $brand_fa, int $rrp_rial ): array {
		return array(
			'id'              => $id,
			'title_fa'        => $title,
			'status'          => 'marketable',
			'brand'           => array( 'code' => $brand_code, 'title_fa' => $brand_fa, 'title_en' => ucfirst( $brand_code ) ),
			'data_layer'      => array( 'brand' => $brand_fa, 'category' => '[FF,لبنیات]' ),
			'default_variant' => array(
				'status' => 'marketable',
				'price'  => array(
					'rrp_price'     => $rrp_rial,
					'selling_price' => $rrp_rial,
				),
			),
		);
	};

	$digikala_raw = array(
		$dk_make( 101, 'کره حیوانی کاله ۱۰۰ گرم', 'kalleh', 'کاله', 1400000 ),
		$dk_make( 102, 'کره حیوانی کاله ۲۰۰ گرم', 'kalleh', 'کاله', 3000000 ),
		$dk_make( 103, 'کره حیوانی کاله ۵۰ گرم', 'kalleh', 'کاله', 800000 ),
		$dk_make( 104, 'کره حیوانی پگاه ۱۰۰ گرم', 'pegah', 'پگاه', 1400000 ),
		$dk_make( 105, 'کره حیوانی پگاه ۲۰۰ گرم', 'pegah', 'پگاه', 2800000 ),
		$dk_make( 106, 'کره حیوانی میهن ۱۰۰ گرم', 'mihan', 'میهن', 1500000 ),
		$dk_make( 107, 'کره حیوانی میهن ۲۰۰ گرم', 'mihan', 'میهن', 3000000 ),
	);

	// Synthetic Snapp Market payloads (in Tomans, Tehran reference scope):
	// - Kalleh across 2 Tehran vendors: 1,550,000 and 1,650,000 Toman/kg -> Snapp median = 1,600,000 => Kalleh final = 1,550,000
	// - Pegah: 1,400,000 Toman/kg => Pegah final = 1,400,000
	// - Mihan: 1,500,000 Toman/kg => Mihan final = 1,500,000
	// - Disqualified Snapp rows (first-purchase promo + marketplace "از" floor + Shiraz vendor) -> automatically rejected
	$snapp_raw = array(
		sp_snapp_synthetic_fixture( array( 'vendor_id' => 'syn_teh_a', 'product_id' => 2001, 'url' => null, 'title' => 'کره حیوانی کاله ۱۰۰ گرمی', 'brand' => 'کاله', 'regular_price' => 155000, 'selling_price' => 145000, 'discount_percent' => 6 ) ),
		sp_snapp_synthetic_fixture( array( 'vendor_id' => 'syn_teh_b', 'product_id' => 2001, 'url' => null, 'title' => 'کره حیوانی کاله ۲۰۰ گرمی', 'brand' => 'کاله', 'regular_price' => 330000, 'selling_price' => 330000 ) ),
		sp_snapp_synthetic_fixture( array( 'vendor_id' => 'syn_teh_a', 'product_id' => 2002, 'url' => null, 'title' => 'کره حیوانی پگاه ۱۰۰ گرمی', 'brand' => 'پگاه', 'regular_price' => 140000, 'selling_price' => 140000 ) ),
		sp_snapp_synthetic_fixture( array( 'vendor_id' => 'syn_teh_a', 'product_id' => 2003, 'url' => null, 'title' => 'کره حیوانی میهن ۱۰۰ گرمی', 'brand' => 'میهن', 'regular_price' => 150000, 'selling_price' => 150000 ) ),
		// Disqualified synthetic noise:
		sp_snapp_synthetic_fixture( array( 'vendor_id' => 'syn_teh_a', 'product_id' => 2004, 'url' => null, 'regular_price' => 60000, 'selling_price' => 60000, 'section_title' => 'ویژه خرید اول!' ) ),
		sp_snapp_synthetic_fixture( array( 'vendor_id' => 'syn_teh_a', 'product_id' => 2005, 'url' => null, 'regular_price' => 'از 119,900 تومانء' ) ),
		sp_snapp_synthetic_fixture( array( 'vendor_id' => 'syn_shz_a', 'product_id' => 2006, 'url' => null, 'regular_price' => 90000, 'selling_price' => 90000, 'location' => array( 'city' => 'شیراز', 'verified' => true ) ) ),
	);

	$multi = sp_adapt_multi_source_products(
		'butter',
		array(
			'digikala_fresh' => $digikala_raw,
			'snapp_market'   => $snapp_raw,
		),
		array(
			'observed_at'     => $sp_snapp_test_now,
			'source_contexts' => array(
				'snapp_market' => array( 'expected_city' => 'tehran' ),
			),
		),
		$registry
	);

	sp_snapp_assert_same( $multi['sources']['digikala_fresh']['available'], 7, '7 Digikala products adapted' );
	sp_snapp_assert_same( $multi['sources']['snapp_market']['available'], 4, '4 valid Tehran Snapp products adapted' );
	sp_snapp_assert_same( $multi['sources']['snapp_market']['rejected'], 3, '3 invalid/cross-city Snapp products rejected' );

	$agg = sp_aggregate_ingredient_prices(
		'butter',
		$multi['observations'],
		array( 'now' => '2026-12-17T12:00:00+03:30' )
	);

	sp_snapp_assert_same( $agg['source_count'], 2, '2 distinct retail sources' );
	sp_snapp_assert_same( $agg['brands']['kalleh']['source_prices']['digikala_fresh'], 1500000, 'Kalleh Digikala median' );
	sp_snapp_assert_same( $agg['brands']['kalleh']['source_prices']['snapp_market'], 1600000, 'Kalleh Snapp median' );
	sp_snapp_assert_same( $agg['brands']['kalleh']['price'], 1550000, 'Kalleh cross-store median' );
	sp_snapp_assert_same( $agg['brands']['pegah']['price'], 1400000, 'Pegah cross-store median' );
	sp_snapp_assert_same( $agg['brands']['mihan']['price'], 1500000, 'Mihan cross-store median' );
	sp_snapp_assert_same( $agg['reference_price'], 1500000, 'Soodpaz general reference median across 3 brands' );
	sp_snapp_assert_same( $agg['confidence'], 'high', 'high confidence multi-store multi-brand aggregation' );
	sp_snapp_assert_same( $agg['needs_review'], false, 'clean multi-store proposal' );
} );

sp_snapp_test( '25. Explicit regular price proof and consistent currency required', function () use ( $sp_snapp_test_now ): void {
	$adapter = new SP_Snapp_Market_Adapter();
	$ctx = array( 'observed_at' => $sp_snapp_test_now );
	$missing = sp_snapp_synthetic_fixture();
	unset( $missing['regular_price_verified'] );
	sp_snapp_assert_same( $adapter->adapt_product( 'butter', $missing, $ctx )['accepted'], false, 'no proof' );
	foreach ( array(
		array( 'regular_price_verified' => 'true' ),
		array( 'regular_price' => '۱۵۵۰۰۰۰ ریال' ),
		array( 'selling_price' => '۱۵۵۰۰۰ ریال' ),
		array( 'regular_price' => '15,5000' ),
		array( 'discount_percent' => 80, 'selling_price' => 150000 ),
		array( 'section_title' => 'قیمت از: ۱۵۵٬۰۰۰ تومان' ),
		array( 'price_label' => 'from 155000' ),
		array( 'price_label' => '155000 تا 190000' ),
	) as $patch ) {
		$res = $adapter->adapt_product( 'butter', sp_snapp_synthetic_fixture( $patch ), $ctx );
		sp_snapp_assert_same( $res['accepted'], false, 'reject ' . key( $patch ) );
	}
} );

sp_snapp_test( '26. Reject identity and URL conflicts', function () use ( $sp_snapp_test_now ): void {
	$adapter = new SP_Snapp_Market_Adapter();
	foreach ( array(
		array( 'source' => 'okala' ),
		array( 'vendor' => array( 'id' => 'other_shop' ) ),
		array( 'vendor_id' => '000' ),
		array( 'url' => '/shopping-list/dairy/butter' ),
		array( 'url' => '/product/test/invalid' ),
	) as $patch ) {
		$res = $adapter->adapt_product( 'butter', sp_snapp_synthetic_fixture( $patch ), array( 'observed_at' => $sp_snapp_test_now ) );
		sp_snapp_assert_same( $res['accepted'], false, 'identity ' . key( $patch ) );
	}
} );

sp_snapp_test( '27. A vendor city is not proof of location', function () use ( $sp_snapp_test_now ): void {
	$adapter = new SP_Snapp_Market_Adapter();
	$ctx = array( 'observed_at' => $sp_snapp_test_now );
	$row = sp_snapp_synthetic_fixture( array( 'location' => null, 'vendor' => array( 'city' => 'تهران' ) ) );
	$res = $adapter->adapt_product( 'butter', $row, $ctx );
	sp_snapp_assert_same( $res['observation']['needs_review'], true, 'quarantined' );
	$q = sp_aggregate_ingredient_prices( 'butter', array( $res['observation'] ), array( 'now' => $sp_snapp_test_now ) );
	sp_snapp_assert_same( $q['reference_price'], null, 'no unverified reference' );
	$ctx['expected_city'] = 'tehran';
	sp_snapp_assert_same( $adapter->adapt_product( 'butter', $row, $ctx )['accepted'], false, 'no verified city' );
} );

sp_snapp_test( '28. Minimal unavailable event invalidates only its own vendor offer', function () use ( $sp_snapp_test_now ): void {
	$adapter = new SP_Snapp_Market_Adapter();
	$old = $adapter->adapt_products( 'butter', array(
		sp_snapp_synthetic_fixture(),
		sp_snapp_synthetic_fixture( array( 'vendor_id' => 'second_shop', 'regular_price' => 170000, 'selling_price' => 170000 ) ),
	), array( 'observed_at' => '2026-12-16T11:00:00+03:30' ) );
	$event = $adapter->adapt_product( 'butter', array(
		'vendor_id' => 'syn_v3eezkj', 'product_id' => 4484874, 'available' => false,
	), array( 'observed_at' => $sp_snapp_test_now ) );
	sp_snapp_assert_same( $event['accepted'], true, 'stock update' );
	$rows = $old['observations'];
	$rows[] = $event['observation'];
	$q = sp_aggregate_ingredient_prices( 'butter', $rows, array( 'now' => $sp_snapp_test_now ) );
	sp_snapp_assert_same( $q['valid_sample_count'], 1, 'other vendor survives' );
	sp_snapp_assert_same( $q['reference_price'], 1700000, 'correct vendor price per kg' );
} );

sp_snapp_test( '29. Exact counts and regular per-egg prices in either currency', function () use ( $sp_snapp_test_now ): void {
	$adapter = new SP_Snapp_Market_Adapter();
	$ctx = array( 'observed_at' => $sp_snapp_test_now );
	$row = sp_snapp_synthetic_fixture( array(
		'title' => 'تخم مرغ سیمرغ بسته ۲۰ عددی', 'brand' => 'سیمرغ', 'category' => 'تخم مرغ',
		'currency' => 'IRR', 'regular_price' => '۷٬۱۰۰٬۰۰۰ ریال', 'selling_price' => 5325000,
		'discount_percent' => 25, 'package_spec' => array( 'quantity' => 20, 'unit' => 'عدد' ),
	) );
	$res = $adapter->adapt_product( 'egg', $row, $ctx );
	sp_snapp_assert_same( $res['observation']['unit_price'], 35500.0, 'IRR regular per egg' );
	$row['currency'] = 'IRT';
	$row['regular_price'] = '۷۱۰٬۰۰۰ تومان';
	$row['selling_price'] = 532500;
	$res = $adapter->adapt_product( 'egg', $row, $ctx );
	sp_snapp_assert_same( $res['observation']['unit_price'], 35500.0, 'IRT regular per egg' );
	foreach ( array(
		array( 'quantity' => 19, 'unit' => 'عدد' ),
		array( 'quantity' => 20, 'unit' => 'unknown' ),
		array( 'quantity' => 20 ),
		array( 'count' => 19, 'package_count' => 20 ),
	) as $spec ) {
		$row['package_spec'] = $spec;
		sp_snapp_assert_same( $adapter->adapt_product( 'egg', $row, $ctx )['accepted'], false, 'bad package spec' );
	}
} );

echo "\nAll {$sp_snapp_tests_passed} Phase 4B Snapp Market adapter test scenarios passed.\n";
