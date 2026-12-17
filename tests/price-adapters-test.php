<?php
/**
 * Standalone executable test suite for Phase 3 — Supermarket Price Adapter Architecture & Digikala Fresh Adapter.
 *
 * Run command:
 *   php tests/price-adapters-test.php
 *
 * Offline suite. The second shop uses synthetic data only.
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

/**
 * Mock Tier-2 Supermarket Adapter demonstrating architectural extensibility
 * without modifying `SP_Digikala_Fresh_Adapter` or Phase 2 aggregation logic.
 *
 * Simulates a second retail chain store whose raw API reports prices in Tomans
 * and exposes explicit `in_stock` boolean + `regular_toman` fields.
 */
final class SP_Mock_Retail_Chain_Adapter implements SP_Price_Source_Adapter_Interface {

	public function get_source_id(): string {
		// Allowed source ID for an isolated mock only. No live Okala adapter.
		return 'okala';
	}

	public function get_source_label(): string {
		return 'هایپرمارکت آزمایشی';
	}

	public function get_source_tier(): int {
		return 2;
	}

	public function adapt_products( string $ingredient_key, array $raw_products, array $context = array() ): array {
		$observations = array();
		$audits       = array();
		$rejected     = array();
		$counts       = array(
			'total'       => count( $raw_products ),
			'available'   => 0,
			'unavailable' => 0,
			'rejected'    => 0,
		);

		foreach ( array_values( $raw_products ) as $idx => $raw ) {
			$res = $this->adapt_product( $ingredient_key, $raw, $context );
			if ( $res['accepted'] && is_array( $res['observation'] ) ) {
				$observations[] = $res['observation'];
				$audits[]       = $res['audit'];
				if ( 'available' === $res['status'] ) {
					$counts['available']++;
				} else {
					$counts['unavailable']++;
				}
			} else {
				$counts['rejected']++;
				$rejected[] = array(
					'index'      => $idx,
					'product_id' => $res['audit']['product_id'] ?? '',
					'reason'     => $res['reason'] ?? 'rejected',
					'audit'      => $res['audit'],
				);
			}
		}

		return array(
			'source'         => $this->get_source_id(),
			'source_label'   => $this->get_source_label(),
			'source_tier'    => $this->get_source_tier(),
			'ingredient_key' => $ingredient_key,
			'observations'   => $observations,
			'audits'         => $audits,
			'rejected'       => $rejected,
			'counts'         => $counts,
		);
	}

	public function adapt_product( string $ingredient_key, $raw_product, array $context = array() ): array {
		$observed_at = sp_adapter_resolve_observed_at( $context );
		$ing         = sp_ingredients()[ $ingredient_key ] ?? null;
		if ( ! is_array( $raw_product ) || null === $ing || null === $observed_at ) {
			return array(
				'accepted'    => false,
				'status'      => 'rejected',
				'reason'      => 'malformed_payload',
				'observation' => null,
				'audit'       => array( 'source' => $this->get_source_id(), 'product_id' => '' ),
			);
		}

		$sku = isset( $raw_product['sku'] ) && is_string( $raw_product['sku'] ) ? trim( $raw_product['sku'] ) : '';
		if ( '' === $sku || ! array_key_exists( 'in_stock', $raw_product ) || ! is_bool( $raw_product['in_stock'] ) ) {
			return array(
				'accepted'    => false,
				'status'      => 'rejected',
				'reason'      => 'invalid_sku_or_availability',
				'observation' => null,
				'audit'       => array( 'source' => $this->get_source_id(), 'product_id' => $sku ),
			);
		}

		$title = sp_adapter_norm_text( (string) ( $raw_product['name'] ?? '' ) );
		$brand = sp_adapter_extract_brand(
			array(
				'title_fa' => $title,
				'brand'    => $raw_product['brand_en'] ?? '',
			),
			$this->get_source_id()
		);

		if ( false === $raw_product['in_stock'] ) {
			return array(
				'accepted'    => true,
				'status'      => 'unavailable',
				'reason'      => null,
				'observation' => array(
					'product_id'             => $sku,
					'ingredient_key'         => $ingredient_key,
					'source'                 => $this->get_source_id(),
					'title'                  => $title,
					'package_price'          => null,
					'package_quantity'       => null,
					'unit'                   => $ing['unit'],
					'unit_price'             => null,
					'available'              => false,
					'regular_price_verified' => false,
					'brand_id'               => $brand['brand_id'],
					'brand_name'             => $brand['brand_name'],
					'brand_confidence'       => $brand['confidence'],
					'needs_review'           => $brand['needs_review'],
					'observed_at'            => $observed_at,
				),
				'audit'       => array(
					'source'      => $this->get_source_id(),
					'product_id'  => $sku,
					'product_url' => $raw_product['permalink'] ?? null,
					'location'    => sp_adapter_extract_location( $raw_product, $context ),
				),
			);
		}

		$reg_toman = isset( $raw_product['regular_toman'] ) && is_numeric( $raw_product['regular_toman'] )
			? (float) $raw_product['regular_toman']
			: 0.0;
		$qty       = sp_retail_quantity( $title, $ing );
		if ( $reg_toman <= 0.0 || null === $qty || $qty <= 0.0 ) {
			return array(
				'accepted'    => false,
				'status'      => 'rejected',
				'reason'      => 'invalid_price_or_quantity',
				'observation' => null,
				'audit'       => array( 'source' => $this->get_source_id(), 'product_id' => $sku ),
			);
		}

		return array(
			'accepted'    => true,
			'status'      => 'available',
			'reason'      => null,
			'observation' => array(
				'product_id'             => $sku,
				'ingredient_key'         => $ingredient_key,
				'source'                 => $this->get_source_id(),
				'title'                  => $title,
				'package_price'          => $reg_toman,
				'package_quantity'       => (float) $qty,
				'unit'                   => $ing['unit'],
				'unit_price'             => $reg_toman / (float) $qty,
				'available'              => true,
				'regular_price_verified' => true,
				'brand_id'               => $brand['brand_id'],
				'brand_name'             => $brand['brand_name'],
				'brand_confidence'       => $brand['confidence'],
				'needs_review'           => $brand['needs_review'],
				'observed_at'            => $observed_at,
			),
			'audit'       => array(
				'source'         => $this->get_source_id(),
				'product_id'     => $sku,
				'product_url'    => $raw_product['permalink'] ?? null,
				'price_evidence' => array(
					'currency_raw'        => 'IRT',
					'package_price_toman' => $reg_toman,
				),
				'location'       => sp_adapter_extract_location( $raw_product, $context ),
			),
		);
	}
}

/* ==========================================================================
 * TEST HARNESS & SYNTHETIC FIXTURE BUILDER
 * ========================================================================== */

$sp_adapter_tests_passed = 0;
$sp_test_now             = '2026-12-17T10:00:00+03:30';

/**
 * Assert strict or floating-point equality.
 *
 * @param mixed  $actual   Actual value.
 * @param mixed  $expected Expected value.
 * @param string $label    Assertion message.
 */
function sp_adapter_assert_same( $actual, $expected, string $label ): void {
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
 * @param string $label     Assertion message.
 */
function sp_adapter_assert_true( bool $condition, string $label ): void {
	if ( ! $condition ) {
		throw new RuntimeException( sprintf( 'Assertion failed [%s]', $label ) );
	}
}

/**
 * Run an isolated named test scenario.
 *
 * @param string   $title Test scenario title.
 * @param callable $fn    Test closure.
 */
function sp_adapter_test( string $title, callable $fn ): void {
	global $sp_adapter_tests_passed;
	$fn();
	$sp_adapter_tests_passed++;
	echo "PASS [{$sp_adapter_tests_passed}] {$title}\n";
}

/**
 * Build a realistic synthetic Digikala Fresh raw product fixture.
 *
 * @param array<string,mixed> $overrides Top-level overrides.
 * @return array<string,mixed>
 */
function sp_dk_fixture( array $overrides = array() ): array {
	$base = array(
		'id'              => 12345,
		'title_fa'        => 'کره حیوانی پاستوریزه کاله ۱۰۰ گرم',
		'status'          => 'marketable',
		'url'             => array(
			'uri' => '/product/dkp-12345/کره-حیوانی-کاله-100-گرم/',
		),
		'brand'           => array(
			'code'     => 'kalleh',
			'title_fa' => 'کاله',
			'title_en' => 'Kalleh',
		),
		'data_layer'      => array(
			'brand'    => 'کاله',
			'category' => '[FF,لبنیات]',
		),
		'default_variant' => array(
			'id'     => 98765,
			'status' => 'marketable',
			'price'  => array(
				'rrp_price'              => 1500000, // 1,500,000 Rials = 150,000 Tomans
				'selling_price'          => 1500000,
				'discount_percent'       => 0,
				'is_incredible'          => false,
				'is_promotion'           => false,
				'is_locked_for_digiplus' => false,
				'order_limit'            => 5,
				'min_order_limit'        => 1,
			),
		),
	);

	if ( array_key_exists( 'brand', $overrides ) ) {
		$base['brand'] = array();
		$base['data_layer']['brand'] = '';
	}
	foreach ( $overrides as $field => $value ) {
		if ( array() === $value ) {
			unset( $base[ $field ] );
		}
	}
	return array_replace_recursive( $base, $overrides );
}

/* ==========================================================================
 * SCENARIO TESTS
 * ========================================================================== */

// 1. Normal product adaptation, exact 15-field contract, single Rial-to-Toman conversion, and audit separation
sp_adapter_test( '01. Normal Digikala Fresh product converts Rial to Toman once and emits exact 15-field observation', function () use ( $sp_test_now ): void {
	$adapter = new SP_Digikala_Fresh_Adapter();
	$raw     = sp_dk_fixture();
	$res     = $adapter->adapt_product( 'butter', $raw, array( 'observed_at' => $sp_test_now ) );

	sp_adapter_assert_same( $res['accepted'], true, 'accepted' );
	sp_adapter_assert_same( $res['status'], 'available', 'available status' );
	sp_adapter_assert_same( $res['reason'], null, 'no rejection reason' );

	$obs           = $res['observation'];
	$expected_keys = array(
		'product_id', 'ingredient_key', 'source', 'title',
		'package_price', 'package_quantity', 'unit', 'unit_price',
		'available', 'regular_price_verified', 'brand_id', 'brand_name',
		'brand_confidence', 'needs_review', 'observed_at',
	);
	sp_adapter_assert_same( array_keys( $obs ), $expected_keys, 'exact 15 required observation keys' );
	sp_adapter_assert_same( $obs['product_id'], '12345', 'string product_id' );
	sp_adapter_assert_same( $obs['ingredient_key'], 'butter', 'ingredient_key' );
	sp_adapter_assert_same( $obs['source'], 'digikala_fresh', 'source identifier' );
	sp_adapter_assert_same( $obs['package_price'], 150000.0, '1,500,000 Rials -> 150,000 Tomans once' );
	sp_adapter_assert_same( $obs['package_quantity'], 0.1, '100g -> 0.1 kg' );
	sp_adapter_assert_same( $obs['unit'], 'کیلو', 'purchase unit' );
	sp_adapter_assert_same( $obs['unit_price'], 1500000.0, '1,500,000 Tomans per kg' );
	sp_adapter_assert_same( $obs['available'], true, 'available true' );
	sp_adapter_assert_same( $obs['regular_price_verified'], true, 'regular_price_verified true' );
	sp_adapter_assert_same( $obs['brand_id'], 'kalleh', 'brand_id kalleh' );
	sp_adapter_assert_same( $obs['brand_name'], 'کاله', 'brand_name' );
	sp_adapter_assert_same( $obs['observed_at'], $sp_test_now, 'observed_at preserved' );

	// Audit metadata is strictly separated from observation
	sp_adapter_assert_true( ! isset( $obs['product_url'] ) && ! isset( $obs['price_evidence'] ), 'audit fields not leaked into observation' );
	sp_adapter_assert_same( $res['audit']['product_url'], 'https://www.digikala.com/product/dkp-12345/کره-حیوانی-کاله-100-گرم/', 'product URL preserved in audit' );
	sp_adapter_assert_same( $res['audit']['price_evidence']['rrp_price_rial'], 1500000, 'raw Rial evidence preserved' );
	sp_adapter_assert_same( $res['audit']['price_evidence']['package_price_toman'], 150000.0, 'converted Toman evidence preserved' );
} );

// 2. Discounted product uses verified regular price (rrp_price), never discounted selling_price, preserving full float precision
sp_adapter_test( '02. Discounted product uses verified regular price (rrp_price) and preserves full floating-point precision', function () use ( $sp_test_now ): void {
	$adapter = new SP_Digikala_Fresh_Adapter();
	$raw     = sp_dk_fixture(
		array(
			'id'              => 22201,
			'url'             => null,
			'title_fa'        => 'تخم‌مرغ تازه کاله بسته ۱۲ عددی',
			'data_layer'      => array( 'category' => '[FF,لبنیات]' ),
			'default_variant' => array(
				'price' => array(
					'rrp_price'        => 5000000, // 500,000 Toman regular price
					'selling_price'    => 3600000, // 360,000 Toman promotional price
					'discount_percent' => 28,
					'is_incredible'    => true,
				),
			),
		)
	);

	$res = $adapter->adapt_product( 'egg', $raw, array( 'observed_at' => $sp_test_now ) );
	sp_adapter_assert_same( $res['accepted'], true, 'discounted product with valid rrp accepted' );
	sp_adapter_assert_same( $res['observation']['package_price'], 500000.0, 'uses regular 500,000 Toman, not 360,000' );
	sp_adapter_assert_same( $res['observation']['package_quantity'], 12.0, '12 eggs' );
	// 500,000 / 12 = 41666.666666666664 (must NOT be prematurely rounded to 41667 in adapter)
	sp_adapter_assert_true( abs( $res['observation']['unit_price'] - ( 500000.0 / 12.0 ) ) < 1e-9, 'exact float unit_price preserved' );
	sp_adapter_assert_true( floor( $res['observation']['unit_price'] ) !== $res['observation']['unit_price'], 'not prematurely integer-rounded' );
	sp_adapter_assert_same( $res['audit']['price_evidence']['selling_price_rial'], 3600000, 'selling_price_rial recorded in audit' );
	sp_adapter_assert_same( $res['audit']['product_url'], 'https://www.digikala.com/product/dkp-22201/', 'canonical dkp URL fallback' );
} );

// 3. Missing regular prices and unverified discounts are strictly rejected (never substituted with selling_price)
sp_adapter_test( '03. Missing regular prices, rrp < selling, promo with rrp == selling, and Digiplus-locked prices rejected', function () use ( $sp_test_now ): void {
	$adapter = new SP_Digikala_Fresh_Adapter();

	// Case A: rrp_price is null
	$null_rrp = sp_dk_fixture();
	$null_rrp['default_variant']['price']['rrp_price'] = null;
	$res_a = $adapter->adapt_product( 'butter', $null_rrp, array( 'observed_at' => $sp_test_now ) );
	sp_adapter_assert_same( $res_a['accepted'], false, 'null rrp rejected' );
	sp_adapter_assert_same( $res_a['reason'], 'missing_regular_price', 'missing_regular_price code' );

	// Case B: rrp_price < selling_price
	$low_rrp = sp_dk_fixture();
	$low_rrp['default_variant']['price']['rrp_price']     = 1200000;
	$low_rrp['default_variant']['price']['selling_price'] = 1500000;
	$res_b = $adapter->adapt_product( 'butter', $low_rrp, array( 'observed_at' => $sp_test_now ) );
	sp_adapter_assert_same( $res_b['accepted'], false, 'rrp < selling rejected' );
	sp_adapter_assert_same( $res_b['reason'], 'regular_price_below_selling_price', 'regular_price_below_selling_price code' );

	// Case C: Promotion flag set but rrp_price == selling_price (true regular price hidden)
	$hidden_rrp = sp_dk_fixture();
	$hidden_rrp['default_variant']['price']['is_incredible'] = true;
	$res_c = $adapter->adapt_product( 'butter', $hidden_rrp, array( 'observed_at' => $sp_test_now ) );
	sp_adapter_assert_same( $res_c['accepted'], false, 'hidden promo rrp rejected' );
	sp_adapter_assert_same( $res_c['reason'], 'unverified_discounted_regular_price', 'unverified_discounted_regular_price code' );

	// Case D: Locked for Digiplus members
	$digiplus = sp_dk_fixture();
	$digiplus['default_variant']['price']['is_locked_for_digiplus'] = true;
	$res_d = $adapter->adapt_product( 'butter', $digiplus, array( 'observed_at' => $sp_test_now ) );
	sp_adapter_assert_same( $res_d['accepted'], false, 'digiplus locked rejected' );
	sp_adapter_assert_same( $res_d['reason'], 'membership_locked_price', 'membership_locked_price code' );
} );

// 4. Unavailable products preserved as unavailable observations; missing availability NEVER assumed available
sp_adapter_test( '04. Unavailable products emit tombstones while missing availability status is rejected', function () use ( $sp_test_now ): void {
	$adapter = new SP_Digikala_Fresh_Adapter();

	// Product-level out_of_stock (even with empty default_variant as returned by Digikala API)
	$oos_product                    = sp_dk_fixture( array( 'status' => 'out_of_stock' ) );
	$oos_product['default_variant'] = array();
	$res_oos                        = $adapter->adapt_product( 'butter', $oos_product, array( 'observed_at' => $sp_test_now ) );
	sp_adapter_assert_same( $res_oos['accepted'], true, 'explicit out_of_stock accepted as tombstone' );
	sp_adapter_assert_same( $res_oos['status'], 'unavailable', 'unavailable status' );
	sp_adapter_assert_same( $res_oos['observation']['available'], false, 'available === false' );
	sp_adapter_assert_same( $res_oos['observation']['regular_price_verified'], false, 'regular_price_verified === false' );
	sp_adapter_assert_same( $res_oos['observation']['package_price'], null, 'null package_price on unavailable' );
	sp_adapter_assert_same( $res_oos['observation']['brand_id'], 'kalleh', 'brand still preserved on tombstone' );

	// Variant-level out_of_stock
	$oos_variant                              = sp_dk_fixture();
	$oos_variant['default_variant']['status'] = 'out_of_stock';
	$res_var                                  = $adapter->adapt_product( 'butter', $oos_variant, array( 'observed_at' => $sp_test_now ) );
	sp_adapter_assert_same( $res_var['accepted'], true, 'variant out_of_stock accepted as tombstone' );
	sp_adapter_assert_same( $res_var['observation']['available'], false, 'variant available === false' );

	// Missing product status -> rejected (never assumed available)
	$no_status = sp_dk_fixture();
	unset( $no_status['status'] );
	$res_missing = $adapter->adapt_product( 'butter', $no_status, array( 'observed_at' => $sp_test_now ) );
	sp_adapter_assert_same( $res_missing['accepted'], false, 'missing status rejected' );
	sp_adapter_assert_same( $res_missing['reason'], 'missing_availability_status', 'missing_availability_status code' );

	// Marketable product but missing variant status -> rejected (never assumed available)
	$no_var_status = sp_dk_fixture();
	unset( $no_var_status['default_variant']['status'] );
	$res_missing_v = $adapter->adapt_product( 'butter', $no_var_status, array( 'observed_at' => $sp_test_now ) );
	sp_adapter_assert_same( $res_missing_v['accepted'], false, 'missing variant status rejected' );
	sp_adapter_assert_same( $res_missing_v['reason'], 'missing_variant_availability', 'missing_variant_availability code' );
} );

// 5. Persian & Arabic digits in product title, decimal quantities, ID, and Rial price fields
sp_adapter_test( '05. Persian and Arabic digits in titles, decimals, IDs, and Rial prices normalized accurately', function () use ( $sp_test_now ): void {
	$adapter = new SP_Digikala_Fresh_Adapter();
	$raw     = sp_dk_fixture(
		array(
			'id'              => '٥٤٣٢١',
			'url'             => null,
			'title_fa'        => 'شیر کم‌چرب کاله ١٫٥ لیتر',
			'default_variant' => array(
				'price' => array(
					'rrp_price'     => '٢٥٥٠٠٠٠', // 2,550,000 Rials = 255,000 Tomans
					'selling_price' => '٢٥٥٠٠٠٠',
				),
			),
		)
	);

	$res = $adapter->adapt_product( 'milk', $raw, array( 'observed_at' => $sp_test_now ) );
	sp_adapter_assert_same( $res['accepted'], true, 'Persian/Arabic digits accepted' );
	sp_adapter_assert_same( $res['observation']['product_id'], '54321', 'normalized ASCII product_id' );
	sp_adapter_assert_same( $res['observation']['package_quantity'], 1.5, '1.5 L parsed from ١٫٥' );
	sp_adapter_assert_same( $res['observation']['package_price'], 255000.0, '255,000 Tomans' );
	sp_adapter_assert_same( $res['observation']['unit_price'], 170000.0, '170,000 Tomans per liter' );
} );

// 6. Multipacks: valid multipacks normalized accurately; ambiguous or wholesale multipacks rejected
sp_adapter_test( '06. Multipacks normalized accurately and ambiguous or wholesale multipacks rejected', function () use ( $sp_test_now ): void {
	$adapter = new SP_Digikala_Fresh_Adapter();

	// Valid 4 x 1L milk multipack = 600,000 Tomans -> 150,000 Tomans/L
	$valid_mp = sp_dk_fixture(
		array(
			'id'              => 3001,
			'url'             => null,
			'title_fa'        => 'شیر پرچرب کاله ۱ لیتری بسته ۴ عددی',
			'default_variant' => array(
				'price' => array(
					'rrp_price'     => 6000000,
					'selling_price' => 6000000,
				),
			),
		)
	);
	$res_ok = $adapter->adapt_product( 'milk', $valid_mp, array( 'observed_at' => $sp_test_now ) );
	sp_adapter_assert_same( $res_ok['accepted'], true, '4x1L multipack accepted' );
	sp_adapter_assert_same( $res_ok['observation']['package_quantity'], 4.0, '4 liters total' );
	sp_adapter_assert_same( $res_ok['observation']['unit_price'], 150000.0, '150,000 Toman/L' );

	// Ambiguous multipack ("بسته ۴ عددی وزن ۱ کیلوگرم" - unclear if 1kg each or 1kg total)
	$ambig_mp = sp_dk_fixture(
		array(
			'id'         => 3002,
			'url'        => null,
			'title_fa'   => 'آرد سفید گلها بسته ۴ عددی وزن ۱ کیلوگرم',
			'data_layer' => array( 'category' => '[FF,خواربار]' ),
		)
	);
	$res_ambig = $adapter->adapt_product( 'flour', $ambig_mp, array( 'observed_at' => $sp_test_now ) );
	sp_adapter_assert_same( $res_ambig['accepted'], false, 'ambiguous multipack rejected' );

	// Wholesale case multipack (24-pack milk)
	$wholesale_mp = sp_dk_fixture(
		array(
			'id'       => 3003,
			'url'      => null,
			'title_fa' => 'شیر کاله ۲۰۰ میلی لیتر بسته ۲۴ عددی',
		)
	);
	$res_ws = $adapter->adapt_product( 'milk', $wholesale_mp, array( 'observed_at' => $sp_test_now ) );
	sp_adapter_assert_same( $res_ws['accepted'], false, '24-pack wholesale carton rejected' );
	sp_adapter_assert_same( $res_ws['reason'], 'wholesale_multipack_quantity', 'wholesale_multipack_quantity code' );
} );

// 7. Unit conversions (grams, milliliters, mesghal, density-validated weight<->volume, and invalid cross-dimension rejection)
sp_adapter_test( '07. Unit conversions across gram, ml, mesghal, and validated density work accurately', function () use ( $sp_test_now ): void {
	$adapter = new SP_Digikala_Fresh_Adapter();

	// Milk 900 ml @ 153,000 Tomans -> 0.9 L -> 170,000 Tomans/L
	$milk_900 = sp_dk_fixture(
		array(
			'id'              => 4001,
			'url'             => null,
			'title_fa'        => 'شیر تازه پگاه ۹۰۰ میلی‌لیتر',
			'brand'           => array( 'code' => 'pegah', 'title_fa' => 'پگاه', 'title_en' => 'Pegah' ),
			'default_variant' => array( 'price' => array( 'rrp_price' => 1530000, 'selling_price' => 1530000 ) ),
		)
	);
	$res_m900 = $adapter->adapt_product( 'milk', $milk_900, array( 'observed_at' => $sp_test_now ) );
	sp_adapter_assert_same( $res_m900['observation']['package_quantity'], 0.9, '900ml -> 0.9L' );
	sp_adapter_assert_same( $res_m900['observation']['unit_price'], 170000.0, '170,000 Toman/L' );

	// Oil sold by weight: 920g with oil density 0.92 g/ml -> 1.0 L!
	$oil_920g = sp_dk_fixture(
		array(
			'id'              => 4002,
			'url'             => null,
			'title_fa'        => 'روغن مایع آفتابگردان لادن ۹۲۰ گرم',
			'brand'           => array( 'code' => 'ladan', 'title_fa' => 'لادن', 'title_en' => 'Ladan' ),
			'data_layer'      => array( 'category' => '[FF,روغن]' ),
			'default_variant' => array( 'price' => array( 'rrp_price' => 950000, 'selling_price' => 950000 ) ),
		)
	);
	$res_oil = $adapter->adapt_product( 'oil', $oil_920g, array( 'observed_at' => $sp_test_now ) );
	sp_adapter_assert_same( $res_oil['accepted'], true, 'density-backed mass->volume accepted' );
	sp_adapter_assert_same( $res_oil['observation']['package_quantity'], 1.0, '920g / 0.92 = 1.0 L' );
	sp_adapter_assert_same( $res_oil['observation']['unit'], 'لیتر', 'oil unit is liter' );

	// Saffron: نیم مثقال -> 2.304 گرم
	$saffron = sp_dk_fixture(
		array(
			'id'              => 4003,
			'url'             => null,
			'title_fa'        => 'زعفران سرگل نیم مثقال',
			'brand'           => array(),
			'data_layer'      => array( 'brand' => '', 'category' => '[FF,ادویه]' ),
			'default_variant' => array( 'price' => array( 'rrp_price' => 4608000, 'selling_price' => 4608000 ) ),
		)
	);
	$res_saf = $adapter->adapt_product( 'saffron', $saffron, array( 'observed_at' => $sp_test_now ) );
	sp_adapter_assert_same( $res_saf['accepted'], true, 'saffron mesghal accepted' );
	sp_adapter_assert_same( $res_saf['observation']['package_quantity'], 2.304, '0.5 mesghal = 2.304 g' );
	sp_adapter_assert_same( $res_saf['observation']['unit_price'], 200000.0, '460,800 / 2.304 = 200,000 Toman/g' );

	// Meat has density = 0 -> volume "۲ لیتر" must be rejected
	$meat_vol = sp_dk_fixture(
		array(
			'id'         => 4004,
			'url'        => null,
			'title_fa'   => 'گوشت خورشتی گوساله ۲ لیتر',
			'data_layer' => array( 'category' => '[FF,پروتئینی]' ),
		)
	);
	$res_meat = $adapter->adapt_product( 'meat', $meat_vol, array( 'observed_at' => $sp_test_now ) );
	sp_adapter_assert_same( $res_meat['accepted'], false, 'volume rejected when ingredient density is 0' );
} );

// 8. Suspicious, unrealistic, approximate, and inconsistent package quantities rejected
sp_adapter_test( '08. Unrealistic weights/volumes, approximate titles, and structured size mismatches rejected', function () use ( $sp_test_now ): void {
	$adapter = new SP_Digikala_Fresh_Adapter();

	// Micro-typo: 1g butter (0.001 kg < 0.010 kg retail floor)
	$tiny_butter = sp_dk_fixture( array( 'id' => 5001, 'url' => null, 'title_fa' => 'کره حیوانی کاله ۱ گرم' ) );
	$res_tiny    = $adapter->adapt_product( 'butter', $tiny_butter, array( 'observed_at' => $sp_test_now ) );
	sp_adapter_assert_same( $res_tiny['accepted'], false, '1g butter rejected' );
	sp_adapter_assert_same( $res_tiny['reason'], 'unrealistic_package_quantity', 'unrealistic_package_quantity code' );

	// Bulk wholesale drum: 25kg butter (> 10kg ceiling)
	$huge_butter = sp_dk_fixture( array( 'id' => 5002, 'url' => null, 'title_fa' => 'کره حیوانی کاله ۲۵ کیلوگرم' ) );
	$res_huge    = $adapter->adapt_product( 'butter', $huge_butter, array( 'observed_at' => $sp_test_now ) );
	sp_adapter_assert_same( $res_huge['accepted'], false, '25kg butter rejected' );
	sp_adapter_assert_same( $res_huge['reason'], 'unrealistic_package_quantity', '25kg butter unrealistic' );

	// Unrealistic liquid: 5ml milk (< 30ml floor)
	$tiny_milk = sp_dk_fixture( array( 'id' => 5003, 'url' => null, 'title_fa' => 'شیر کاله ۵ میلی لیتر' ) );
	$res_tm    = $adapter->adapt_product( 'milk', $tiny_milk, array( 'observed_at' => $sp_test_now ) );
	sp_adapter_assert_same( $res_tm['accepted'], false, '5ml milk rejected' );
	sp_adapter_assert_same( $res_tm['reason'], 'unrealistic_package_quantity', '5ml milk unrealistic' );

	// Approximate quantity descriptor: "حدود ۱۰۰ گرم"
	$approx = sp_dk_fixture( array( 'id' => 5004, 'url' => null, 'title_fa' => 'کره حیوانی کاله حدود ۱۰۰ گرم' ) );
	$res_ap = $adapter->adapt_product( 'butter', $approx, array( 'observed_at' => $sp_test_now ) );
	sp_adapter_assert_same( $res_ap['accepted'], false, 'approximate weight rejected' );
	sp_adapter_assert_same( $res_ap['reason'], 'ambiguous_package_quantity', 'ambiguous_package_quantity code' );

	// Structured net_weight_g (500g) conflicts with title (100g)
	$mismatch = sp_dk_fixture(
		array(
			'id'         => 5005,
			'url'        => null,
			'title_fa'   => 'کره حیوانی کاله ۱۰۰ گرم',
			'properties' => array( 'net_weight_g' => 500 ),
		)
	);
	$res_mm = $adapter->adapt_product( 'butter', $mismatch, array( 'observed_at' => $sp_test_now ) );
	sp_adapter_assert_same( $res_mm['accepted'], false, 'title vs structured net_weight_g mismatch rejected' );
	sp_adapter_assert_same( $res_mm['reason'], 'inconsistent_package_size', 'inconsistent_package_size code' );
} );

// 9. Domain distinction rules (margarine vs butter, breakfast cream vs pastry cream, flavored milk vs plain milk)
sp_adapter_test( '09. Similar but distinct product types (margarine, flavored milk, breakfast cream) excluded', function () use ( $sp_test_now ): void {
	$adapter = new SP_Digikala_Fresh_Adapter();

	$margarine = sp_dk_fixture( array( 'id' => 6001, 'url' => null, 'title_fa' => 'کره گیاهی ۱۰۰ گرم' ) );
	sp_adapter_assert_same( $adapter->adapt_product( 'butter', $margarine, array( 'observed_at' => $sp_test_now ) )['accepted'], false, 'margarine rejected for butter' );

	$choco_milk = sp_dk_fixture( array( 'id' => 6002, 'url' => null, 'title_fa' => 'شیر کاکائو کاله ۱ لیتر' ) );
	sp_adapter_assert_same( $adapter->adapt_product( 'milk', $choco_milk, array( 'observed_at' => $sp_test_now ) )['accepted'], false, 'chocolate milk rejected for plain milk' );

	$bf_cream = sp_dk_fixture( array( 'id' => 6003, 'url' => null, 'title_fa' => 'خامه صبحانه کاله ۲۰۰ گرم' ) );
	sp_adapter_assert_same( $adapter->adapt_product( 'cream', $bf_cream, array( 'observed_at' => $sp_test_now ) )['accepted'], false, 'breakfast cream rejected for pastry cream' );
	sp_adapter_assert_same( $adapter->adapt_product( 'freshcream', $bf_cream, array( 'observed_at' => $sp_test_now ) )['accepted'], true, 'breakfast cream accepted for freshcream' );
} );

// 10. Malformed payloads & prohibited sources (Torob, Emalls, Mayadin, Wholesale) rejected cleanly
sp_adapter_test( '10. Malformed payloads and prohibited sources (Torob, Emalls, Mayadin, Wholesale) blocked', function () use ( $sp_test_now ): void {
	$adapter  = new SP_Digikala_Fresh_Adapter();
	$registry = sp_make_default_price_adapter_registry();

	$malformed_batch = array(
		'not_an_array',
		null,
		123,
		array(),
		array( 'id' => -10, 'title_fa' => 'کره ۱۰۰ گرم' ),
		array( 'id' => true, 'title_fa' => 'کره ۱۰۰ گرم' ),
		sp_dk_fixture( array( 'url' => 'https://torob.com/p/12345/' ) ),
		sp_dk_fixture( array( 'source' => 'emalls' ) ),
		sp_dk_fixture( array( 'default_variant' => array( 'price' => array( 'min_order_limit' => 6 ) ) ) ),
	);

	$batch_res = $adapter->adapt_products( 'butter', $malformed_batch, array( 'observed_at' => $sp_test_now ) );
	sp_adapter_assert_same( $batch_res['counts']['available'], 0, 'zero malformed items accepted' );
	sp_adapter_assert_same( $batch_res['counts']['rejected'], count( $malformed_batch ), 'all malformed items rejected' );

	// Registry-level block on prohibited adapters
	foreach ( array( 'torob', 'emalls', 'mayadin_tehran', 'wholesale_bazaar' ) as $banned_id ) {
		$blocked = false;
		try {
			$registry->adapt( $banned_id, 'butter', array() );
		} catch ( InvalidArgumentException $e ) {
			$blocked = true;
		}
		sp_adapter_assert_true( $blocked, "prohibited source {$banned_id} blocked by registry" );
	}
} );

// 11. Unknown brands and missing location metadata are NEVER fabricated
sp_adapter_test( '11. Unknown brand and missing location metadata are never fabricated', function () use ( $sp_test_now ): void {
	$adapter = new SP_Digikala_Fresh_Adapter();
	$raw     = sp_dk_fixture(
		array(
			'id'         => 7001,
			'url'        => null,
			'title_fa'   => 'کره حیوانی محلی زاگرس ۱۰۰ گرم',
			'brand'      => array(),
			'data_layer' => array( 'brand' => '', 'category' => '[FF,لبنیات]' ),
		)
	);

	$res = $adapter->adapt_product( 'butter', $raw, array( 'observed_at' => $sp_test_now ) );
	sp_adapter_assert_same( $res['accepted'], true, 'observation emitted for Phase 2 review quarantine' );
	sp_adapter_assert_same( $res['observation']['brand_id'], '', 'empty brand_id, not fabricated' );
	sp_adapter_assert_same( $res['observation']['brand_name'], '', 'empty brand_name, not fabricated' );
	sp_adapter_assert_same( $res['observation']['brand_confidence'], 'low', 'low brand confidence' );
	sp_adapter_assert_same( $res['observation']['needs_review'], true, 'needs_review true' );

	// Missing location must remain unknown / unverified (never default to Tehran without verification)
	sp_adapter_assert_same( $res['audit']['location']['city'], null, 'null city when absent' );
	sp_adapter_assert_same( $res['audit']['location']['status'], 'unknown', 'status unknown when absent' );
	sp_adapter_assert_same( $res['audit']['location']['verified'], false, 'verified false when absent' );

	// Explicit verified location in context or payload IS preserved
	$res_loc = $adapter->adapt_product(
		'butter',
		$raw,
		array(
			'observed_at' => $sp_test_now,
			'location'    => array( 'city' => 'tehran', 'province' => 'tehran', 'verified' => true ),
		)
	);
	sp_adapter_assert_same( $res_loc['audit']['location']['city'], 'tehran', 'verified city preserved' );
	sp_adapter_assert_same( $res_loc['audit']['location']['verified'], true, 'verified flag true' );
} );

// 12. Input immutability check
sp_adapter_test( '12. Raw input payloads and context are never mutated during adaptation', function () use ( $sp_test_now ): void {
	$adapter       = new SP_Digikala_Fresh_Adapter();
	$raw_products  = array(
		sp_dk_fixture( array( 'id' => '١٢٣٤٥' ) ),
		sp_dk_fixture( array( 'id' => 12346, 'status' => 'out_of_stock' ) ),
		array( 'malformed' => true ),
	);
	$context       = array( 'observed_at' => $sp_test_now );
	$snap_products = serialize( $raw_products );
	$snap_context  = serialize( $context );

	$adapter->adapt_products( 'butter', $raw_products, $context );

	sp_adapter_assert_same( serialize( $raw_products ), $snap_products, 'raw_products untouched' );
	sp_adapter_assert_same( serialize( $context ), $snap_context, 'context untouched' );
} );

// 13. Unavailable tombstone integration with Phase 2: newer out-of-stock observation suppresses older price
sp_adapter_test( '13. Unavailable Digikala observation prevents older available price from reappearing in Phase 2', function (): void {
	$adapter = new SP_Digikala_Fresh_Adapter();

	$older_available = $adapter->adapt_product(
		'butter',
		sp_dk_fixture( array( 'id' => 8801, 'url' => null, 'default_variant' => array( 'price' => array( 'rrp_price' => 1100000, 'selling_price' => 1100000 ) ) ) ),
		array( 'observed_at' => '2026-12-15T10:00:00+03:30' )
	);
	$newer_unavailable = $adapter->adapt_product(
		'butter',
		sp_dk_fixture( array( 'id' => 8801, 'url' => null, 'status' => 'out_of_stock', 'default_variant' => array() ) ),
		array( 'observed_at' => '2026-12-17T10:00:00+03:30' )
	);

	// Three current available products at 1,500,000..1,540,000 Toman/kg
	$current_batch = $adapter->adapt_products(
		'butter',
		array(
			sp_dk_fixture( array( 'id' => 8802, 'url' => null, 'default_variant' => array( 'price' => array( 'rrp_price' => 1500000, 'selling_price' => 1500000 ) ) ) ),
			sp_dk_fixture( array( 'id' => 8803, 'url' => null, 'default_variant' => array( 'price' => array( 'rrp_price' => 1520000, 'selling_price' => 1520000 ) ) ) ),
			sp_dk_fixture( array( 'id' => 8804, 'url' => null, 'default_variant' => array( 'price' => array( 'rrp_price' => 1540000, 'selling_price' => 1540000 ) ) ) ),
		),
		array( 'observed_at' => '2026-12-17T10:00:00+03:30' )
	);

	$all_observations = array_merge(
		array( $older_available['observation'], $newer_unavailable['observation'] ),
		$current_batch['observations']
	);

	$agg = sp_aggregate_ingredient_prices(
		'butter',
		$all_observations,
		array( 'now' => '2026-12-17T12:00:00+03:30' )
	);

	sp_adapter_assert_same( $agg['valid_sample_count'], 3, 'stale out-of-stock item 8801 suppressed' );
	sp_adapter_assert_same( $agg['reference_price'], 1520000, 'old 1.1M price did not reappear' );
} );

// 14. End-to-end Phase 1 + Phase 3 (Digikala Fresh + Mock Second Supermarket Adapter) + Phase 2 Integration
sp_adapter_test( '14. Multi-adapter extensibility and full Phase 1 -> Phase 3 -> Phase 2 integration', function () use ( $sp_test_now ): void {
	$registry = sp_make_default_price_adapter_registry();
	sp_adapter_assert_same( array_keys( $registry->all() ), array( 'digikala_fresh' ), 'default registry has only digikala_fresh' );

	// Register mock second supermarket adapter without modifying existing code
	$registry->register( new SP_Mock_Retail_Chain_Adapter() );
	sp_adapter_assert_true( $registry->has( 'okala' ), 'second adapter registered cleanly' );

	$digikala_payloads = array(
		// Kalleh in Digikala: 1.4M, 1.5M, 1.6M -> median 1,500,000
		sp_dk_fixture( array( 'id' => 9101, 'url' => null, 'title_fa' => 'کره حیوانی کاله ۱۰۰ گرم', 'default_variant' => array( 'price' => array( 'rrp_price' => 1400000, 'selling_price' => 1300000, 'discount_percent' => 7 ) ) ) ),
		sp_dk_fixture( array( 'id' => 9102, 'url' => null, 'title_fa' => 'کره حیوانی کاله ۲۰۰ گرم', 'default_variant' => array( 'price' => array( 'rrp_price' => 3000000, 'selling_price' => 3000000 ) ) ) ),
		sp_dk_fixture( array( 'id' => 9103, 'url' => null, 'title_fa' => 'کره حیوانی کاله ۵۰ گرم', 'default_variant' => array( 'price' => array( 'rrp_price' => 800000, 'selling_price' => 800000 ) ) ) ),
		// Pegah in Digikala: 1.4M
		sp_dk_fixture( array( 'id' => 9201, 'url' => null, 'title_fa' => 'کره حیوانی پگاه ۱۰۰ گرم', 'brand' => array( 'code' => 'pegah', 'title_fa' => 'پگاه', 'title_en' => 'Pegah' ), 'default_variant' => array( 'price' => array( 'rrp_price' => 1400000, 'selling_price' => 1400000 ) ) ) ),
		sp_dk_fixture( array( 'id' => 9202, 'url' => null, 'title_fa' => 'کره حیوانی پگاه ۲۰۰ گرم', 'brand' => array( 'code' => 'pegah', 'title_fa' => 'پگاه', 'title_en' => 'Pegah' ), 'default_variant' => array( 'price' => array( 'rrp_price' => 2800000, 'selling_price' => 2800000 ) ) ) ),
		// Unknown brand item (should flow to Phase 2 review_observations, not auto-brands)
		sp_dk_fixture( array( 'id' => 9301, 'url' => null, 'title_fa' => 'کره حیوانی سنتی کوهستان ۱۰۰ گرم', 'brand' => array(), 'data_layer' => array( 'brand' => '', 'category' => '[FF,لبنیات]' ), 'default_variant' => array( 'price' => array( 'rrp_price' => 1450000, 'selling_price' => 1450000 ) ) ) ),
	);

	$mock_chain_payloads = array(
		// Kalleh in Mock Chain: 1.55M, 1.65M -> median 1,600,000 => Kalleh cross-store median = 1,550,000
		array( 'sku' => 'MHC-1', 'name' => 'کره حیوانی کاله ۱۰۰ گرم', 'brand_en' => 'Kalleh', 'in_stock' => true, 'regular_toman' => 155000, 'permalink' => 'https://chain.example/p/1' ),
		array( 'sku' => 'MHC-2', 'name' => 'کره حیوانی کاله ۲۰۰ گرم', 'brand_en' => 'Kalleh', 'in_stock' => true, 'regular_toman' => 330000, 'permalink' => 'https://chain.example/p/2' ),
		// Pegah in Mock Chain: 1.4M => Pegah cross-store median = 1,400,000
		array( 'sku' => 'MHC-3', 'name' => 'کره حیوانی پگاه ۱۰۰ گرم', 'brand_en' => 'Pegah', 'in_stock' => true, 'regular_toman' => 140000, 'permalink' => 'https://chain.example/p/3' ),
		// Mihan in Mock Chain (3 items): 1.5M => Mihan median = 1,500,000
		array( 'sku' => 'MHC-4', 'name' => 'کره حیوانی میهن ۱۰۰ گرم', 'brand_en' => 'Mihan', 'in_stock' => true, 'regular_toman' => 149000, 'permalink' => 'https://chain.example/p/4' ),
		array( 'sku' => 'MHC-5', 'name' => 'کره حیوانی میهن ۲۰۰ گرم', 'brand_en' => 'Mihan', 'in_stock' => true, 'regular_toman' => 300000, 'permalink' => 'https://chain.example/p/5' ),
		array( 'sku' => 'MHC-6', 'name' => 'کره حیوانی میهن ۲۵۰ گرم', 'brand_en' => 'Mihan', 'in_stock' => true, 'regular_toman' => 377500, 'permalink' => 'https://chain.example/p/6' ),
	);

	$multi = sp_adapt_multi_source_products(
		'butter',
		array(
			'digikala_fresh'   => $digikala_payloads,
			'okala' => $mock_chain_payloads,
		),
		array( 'observed_at' => $sp_test_now ),
		$registry
	);

	sp_adapter_assert_same( count( $multi['observations'] ), 12, '12 valid observations across 2 adapters' );
	sp_adapter_assert_same( count( $multi['audits'] ), 12, '12 separated audit records' );

	$aggregated = sp_aggregate_ingredient_prices(
		'butter',
		$multi['observations'],
		array( 'now' => '2026-12-17T12:00:00+03:30' )
	);

	sp_adapter_assert_same( $aggregated['brands']['kalleh']['price'], 1550000, 'Kalleh 2-store median = 1,550,000' );
	sp_adapter_assert_same( $aggregated['brands']['pegah']['price'], 1400000, 'Pegah 2-store median = 1,400,000' );
	sp_adapter_assert_same( $aggregated['brands']['mihan']['price'], 1500000, 'Mihan median = 1,500,000' );
	sp_adapter_assert_same( $aggregated['reference_price'], 1500000, 'Soodpaz reference median across [1.4M, 1.5M, 1.55M] = 1,500,000' );
	sp_adapter_assert_same( $aggregated['confidence'], 'high', 'high confidence multi-store result' );
	sp_adapter_assert_same( count( $aggregated['review_observations'] ), 1, 'unknown brand item 9301 routed to review_observations' );
} );

sp_adapter_test( '15. Reject untraceable offers and keep location verification explicit', function () use ( $sp_test_now ): void {
	$d = new SP_Digikala_Fresh_Adapter();
	$ctx = array( 'observed_at' => $sp_test_now );
	sp_adapter_assert_same( $d->adapt_product( 'butter', sp_dk_fixture() )['accepted'], false, 'missing observation time' );
	foreach ( array(
		array( 'source' => 'okala' ),
		array( 'data_layer' => array( 'category' => '' ) ),
		array( 'net_weight_g' => 100, 'properties' => array( 'net_weight_g' => 105 ) ),
	) as $patch ) {
		sp_adapter_assert_same( $d->adapt_product( 'butter', sp_dk_fixture( $patch ), $ctx )['accepted'], false, 'reject ' . key( $patch ) );
	}
	$row = $d->adapt_product( 'butter', sp_dk_fixture( array( 'location' => array( 'city' => 'تهران' ) ) ), $ctx );
	sp_adapter_assert_same( $row['audit']['location']['verified'], false, 'city alone does not verify a location' );
} );

sp_adapter_test( '16. Stock-only events suppress older products even without a title', function () use ( $sp_test_now ): void {
	$d = new SP_Digikala_Fresh_Adapter();
	$old = $d->adapt_product( 'butter', sp_dk_fixture(), array( 'observed_at' => '2026-12-16T10:00:00+03:30' ) );
	$new = $d->adapt_product( 'butter', array( 'id' => 12345, 'status' => 'out_of_stock' ), array( 'observed_at' => $sp_test_now ) );
	sp_adapter_assert_same( $new['observation']['available'], false, 'unavailable' );
	$q = sp_aggregate_ingredient_prices( 'butter', array( $new['observation'], $old['observation'] ), array( 'now' => $sp_test_now ) );
	sp_adapter_assert_same( $q['reference_price'], null, 'old price suppressed' );
} );

sp_adapter_test( '17. Egg count must match exactly and discount must never replace regular price', function () use ( $sp_test_now ): void {
	$d = new SP_Digikala_Fresh_Adapter();
	$ctx = array( 'observed_at' => $sp_test_now );
	$raw = sp_dk_fixture( array(
		'title_fa' => 'تخم مرغ گرید A سیمرغ بسته ۲۰ عددی',
		'brand' => array( 'title_fa' => 'سیمرغ' ),
		'data_layer' => array( 'brand' => 'سیمرغ' ),
		'package_count' => 20,
		'default_variant' => array( 'price' => array( 'rrp_price' => 7100000, 'selling_price' => 5325000, 'discount_percent' => 25 ) ),
	) );
	$res = $d->adapt_product( 'egg', $raw, $ctx );
	sp_adapter_assert_same( $res['observation']['unit_price'], 35500.0, 'regular price per egg' );
	$raw['package_count'] = 19;
	sp_adapter_assert_same( $d->adapt_product( 'egg', $raw, $ctx )['accepted'], false, 'conflicting egg counts' );
} );

echo "\nAll {$sp_adapter_tests_passed} Phase 3 price adapter test scenarios passed.\n";
