<?php
/**
 * Standalone executable test suite for Phase 6A — Persian Ingredient Variant Classification Engine.
 *
 * Run command:
 *   php tests/price-variants-test.php
 *
 * Contains 89 independent test cases with realistic synthetic Persian/Arabic product titles,
 * including ambiguous, contradictory, and adversarial substring examples across all 10 groups.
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

require_once __DIR__ . '/../theme/inc/helpers.php';
require_once __DIR__ . '/../theme/inc/recipe-data.php';
require_once __DIR__ . '/../theme/inc/price-variants.php';

$sp_var_tests_passed = 0;

/**
 * Assert strict or floating-point equality.
 *
 * @param mixed  $actual   Actual value.
 * @param mixed  $expected Expected value.
 * @param string $label    Assertion message.
 */
function sp_var_assert_same( $actual, $expected, string $label ): void {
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
 * Assert boolean condition.
 *
 * @param bool   $condition Condition under test.
 * @param string $label     Assertion message.
 */
function sp_var_assert_true( bool $condition, string $label ): void {
	if ( ! $condition ) {
		throw new RuntimeException( sprintf( 'Assertion failed [%s]', $label ) );
	}
}

/**
 * Run and count an isolated test scenario.
 *
 * @param string   $name Scenario title.
 * @param callable $fn   Test closure.
 */
function sp_var_test( string $name, callable $fn ): void {
	global $sp_var_tests_passed;
	$fn();
	$sp_var_tests_passed++;
	echo "PASS [{$sp_var_tests_passed}] {$name}\n";
}

/* ==========================================================================
 * MILK (TESTS 01 - 10)
 * ========================================================================== */

sp_var_test( '01. Milk: full-fat with half-space and no fabricated fat percentage', function (): void {
	$res = sp_classify_ingredient_variant( 'milk', 'شیر پر‌چرب تازه کاله ۱ لیتری' );
	sp_var_assert_same( $res['variant_id'], 'milk_full_fat', 'variant_id' );
	sp_var_assert_same( $res['attributes']['fat_level'], 'full_fat', 'fat_level' );
	sp_var_assert_same( $res['attributes']['fat_percent'], null, 'fat_percent not fabricated' );
	sp_var_assert_same( $res['exclusion_reasons'], array(), 'no exclusions' );
	sp_var_assert_same( $res['needs_review'], false, 'clean classification' );
} );

sp_var_test( '02. Milk: low-fat with explicit Arabic-digit fat percentage', function (): void {
	$res = sp_classify_ingredient_variant( 'milk', 'شير كم چرب ١٫٥ درصد پگاه ٩٤٦ ميلي ليتري' );
	sp_var_assert_same( $res['variant_id'], 'milk_low_fat', 'variant_id' );
	sp_var_assert_same( $res['attributes']['fat_level'], 'low_fat', 'fat_level' );
	sp_var_assert_same( $res['attributes']['fat_percent'], 1.5, 'explicit fat_percent extracted' );
} );

sp_var_test( '03. Milk: semi-skimmed (نیم‌چرب) distinct from low-fat', function (): void {
	$res = sp_classify_ingredient_variant( 'milk', 'شیر نیم‌چرب استریل میهن ۲٫۵٪ حجم ۱ لیتر' );
	sp_var_assert_same( $res['variant_id'], 'milk_semi_skimmed', 'variant_id' );
	sp_var_assert_same( $res['attributes']['fat_level'], 'semi_skimmed', 'fat_level' );
	sp_var_assert_same( $res['attributes']['fat_percent'], 2.5, 'fat_percent 2.5' );
	sp_var_assert_same( $res['attributes']['processing'], 'uht_sterilized', 'uht processing' );
} );

sp_var_test( '04. Milk: skimmed (بدون چربی)', function (): void {
	$res = sp_classify_ingredient_variant( 'milk', 'شیر بدون چربی دامداران ۱۰۰۰ میلی‌لیتر' );
	sp_var_assert_same( $res['variant_id'], 'milk_skimmed', 'variant_id' );
	sp_var_assert_same( $res['attributes']['fat_level'], 'skimmed', 'fat_level' );
	sp_var_assert_same( $res['attributes']['fat_percent'], null, 'no fabricated 0.0 when numeric % absent' );
} );

sp_var_test( '05. Milk: flavored cocoa milk keeps independent fat_level and adds exclusion', function (): void {
	$res = sp_classify_ingredient_variant( 'milk', 'شیر کاکائو کم‌چرب کاله ۲۰۰ میلی‌لیتری' );
	sp_var_assert_same( $res['variant_id'], 'milk_flavored', 'variant_id' );
	sp_var_assert_same( $res['attributes']['flavored'], true, 'flavored true' );
	sp_var_assert_same( $res['attributes']['flavor'], 'cocoa', 'cocoa flavor' );
	sp_var_assert_same( $res['attributes']['fat_level'], 'low_fat', 'independent fat_level preserved' );
	sp_var_assert_true( in_array( 'flavored_milk_excluded', $res['exclusion_reasons'], true ), 'flavored milk excluded' );
} );

sp_var_test( '06. Milk: lactose-free milk keeps independent fat_level and adds specialty exclusion', function (): void {
	$res = sp_classify_ingredient_variant( 'milk', 'شیر کم چرب بدون لاکتوز کاله ۱ لیتری' );
	sp_var_assert_same( $res['variant_id'], 'milk_lactose_free', 'variant_id' );
	sp_var_assert_same( $res['attributes']['lactose_free'], true, 'lactose_free true' );
	sp_var_assert_same( $res['attributes']['fat_level'], 'low_fat', 'independent fat_level preserved' );
	sp_var_assert_true( in_array( 'lactose_free_milk_excluded', $res['exclusion_reasons'], true ), 'lactose-free excluded' );
} );

sp_var_test( '07. Milk adversarial: brand "شیرین عسل" on plain full-fat milk does not trigger honey flavor', function (): void {
	$res = sp_classify_ingredient_variant( 'milk', 'شیر پرچرب شیرین عسل ۱ لیتری' );
	sp_var_assert_same( $res['variant_id'], 'milk_full_fat', 'not misclassified as honey milk' );
	sp_var_assert_same( $res['attributes']['flavored'], false, 'flavored false' );
	sp_var_assert_same( $res['exclusion_reasons'], array(), 'no exclusion' );
} );

sp_var_test( '08. Milk adversarial: sweetened condensed milk ("شیر عسلی") excluded as condensed, not honey milk', function (): void {
	$res = sp_classify_ingredient_variant( 'milk', 'شیر عسلی تغلیظ شده الفجر ۳۹۷ گرم' );
	sp_var_assert_same( $res['variant_id'], 'milk_condensed', 'condensed milk detected' );
	sp_var_assert_true( in_array( 'condensed_milk_excluded', $res['exclusion_reasons'], true ), 'condensed exclusion' );
} );

sp_var_test( '09. Milk ambiguous: unspecified fat level preserved as unknown and flagged for review', function (): void {
	$res = sp_classify_ingredient_variant( 'milk', 'شیر تازه پاستوریزه هراز ۱ لیتر' );
	sp_var_assert_same( $res['variant_id'], 'milk_unspecified', 'unspecified variant' );
	sp_var_assert_same( $res['attributes']['fat_level'], 'unknown', 'unknown fat_level' );
	sp_var_assert_same( $res['needs_review'], true, 'needs_review true' );
} );

sp_var_test( '10. Milk contradiction: "شیر پرچرب بدون چربی" flagged as contradictory', function (): void {
	$res = sp_classify_ingredient_variant( 'milk', 'شیر پرچرب بدون چربی کاله ۱ لیتر' );
	sp_var_assert_same( $res['variant_id'], 'milk_contradictory', 'contradictory variant' );
	sp_var_assert_same( $res['confidence'], 'low', 'low confidence' );
	sp_var_assert_same( $res['needs_review'], true, 'needs_review true' );
	sp_var_assert_true( in_array( 'contradictory_attributes', $res['exclusion_reasons'], true ), 'contradiction exclusion' );
} );

/* ==========================================================================
 * BUTTER (TESTS 11 - 17)
 * ========================================================================== */

sp_var_test( '11. Butter: animal butter without salt claim keeps salt_level unknown', function (): void {
	$res = sp_classify_ingredient_variant( 'butter', 'کره حیوانی پاستوریزه کاله ۱۰۰ گرم' );
	sp_var_assert_same( $res['variant_id'], 'butter_animal', 'variant_id' );
	sp_var_assert_same( $res['attributes']['origin'], 'animal', 'origin animal' );
	sp_var_assert_same( $res['attributes']['salt_level'], 'unknown', 'salt_level unknown' );
	sp_var_assert_same( $res['exclusion_reasons'], array(), 'no exclusion for butter key' );
} );

sp_var_test( '12. Butter: unsalted animal butter ("بدون نمک") does not false-match salted ("نمک")', function (): void {
	$res = sp_classify_ingredient_variant( 'butter', 'کره حیوانی بدون نمک پگاه ۲۰۰ گرمی' );
	sp_var_assert_same( $res['variant_id'], 'butter_animal_unsalted', 'unsalted variant' );
	sp_var_assert_same( $res['attributes']['salt_level'], 'unsalted', 'unsalted attribute' );
} );

sp_var_test( '13. Butter: salted animal butter', function (): void {
	$res = sp_classify_ingredient_variant( 'butter', 'کره حیوانی نمکی میهن ۱۰۰ گرم' );
	sp_var_assert_same( $res['variant_id'], 'butter_animal_salted', 'salted variant' );
	sp_var_assert_same( $res['attributes']['salt_level'], 'salted', 'salted attribute' );
} );

sp_var_test( '14. Butter: reduced-fat animal butter separated as financially distinct', function (): void {
	$res = sp_classify_ingredient_variant( 'butter', 'کره حیوانی کم‌چرب ۴۰ درصد کاله ۱۵۰ گرم' );
	sp_var_assert_same( $res['variant_id'], 'butter_animal_reduced_fat', 'reduced fat variant' );
	sp_var_assert_same( $res['attributes']['fat_reduction'], 'reduced_fat', 'reduced_fat' );
	sp_var_assert_same( $res['attributes']['fat_percent'], 40.0, 'explicit 40% fat' );
	sp_var_assert_true( in_array( 'reduced_fat_butter_financially_distinct', $res['exclusion_reasons'], true ), 'reduced fat flagged' );
} );

sp_var_test( '15. Butter: plant margarine excluded under "butter" key but valid under "margarine" key', function (): void {
	$res_butter = sp_classify_ingredient_variant( 'butter', 'کره گیاهی مارگارین مهگل ۲۵۰ گرم' );
	sp_var_assert_same( $res_butter['variant_id'], 'butter_margarine', 'margarine variant' );
	sp_var_assert_true( in_array( 'margarine_excluded_for_animal_butter', $res_butter['exclusion_reasons'], true ), 'excluded for animal butter' );

	$res_marg = sp_classify_ingredient_variant( 'margarine', 'کره گیاهی مارگارین مهگل ۲۵۰ گرم' );
	sp_var_assert_same( $res_marg['variant_id'], 'butter_margarine', 'margarine variant' );
	sp_var_assert_same( $res_marg['exclusion_reasons'], array(), 'valid for margarine key' );
} );

sp_var_test( '16. Butter adversarial: peanut butter excluded as nut_or_cocoa', function (): void {
	$res = sp_classify_ingredient_variant( 'butter', 'کره بادام زمینی کرانچی ۳۰۰ گرم' );
	sp_var_assert_same( $res['variant_id'], 'butter_nut_or_cocoa', 'nut butter detected' );
	sp_var_assert_true( in_array( 'nut_or_cocoa_butter_excluded', $res['exclusion_reasons'], true ), 'excluded' );
} );

sp_var_test( '17. Butter contradiction: "کره حیوانی گیاهی" flagged as contradictory', function (): void {
	$res = sp_classify_ingredient_variant( 'butter', 'کره حیوانی گیاهی مارگارین ۱۰۰ گرم' );
	sp_var_assert_same( $res['variant_id'], 'butter_contradictory', 'contradictory butter' );
	sp_var_assert_same( $res['needs_review'], true, 'needs review' );
} );

/* ==========================================================================
 * CREAM (TESTS 18 - 24)
 * ========================================================================== */

sp_var_test( '18. Cream: pastry whipping cream (general)', function (): void {
	$res = sp_classify_ingredient_variant( 'cream', 'خامه قنادی فرم‌گیر سولیانو کاله ۴۵۰ گرمی' );
	sp_var_assert_same( $res['variant_id'], 'cream_pastry_whipping', 'pastry whipping variant' );
	sp_var_assert_same( $res['attributes']['usage_type'], 'pastry', 'usage pastry' );
	sp_var_assert_same( $res['attributes']['dairy_source'], 'unknown', 'unfabricated dairy_source' );
	sp_var_assert_same( $res['exclusion_reasons'], array(), 'valid for cream key' );
} );

sp_var_test( '19. Cream: non-dairy whipping pastry cream (مینارین / گیاهی)', function (): void {
	$res = sp_classify_ingredient_variant( 'cream', 'خامه قنادی گیاهی مینارین شیرین‌شده کولاک ۱ کیلوگرم' );
	sp_var_assert_same( $res['variant_id'], 'cream_pastry_non_dairy', 'non-dairy pastry cream' );
	sp_var_assert_same( $res['attributes']['dairy_source'], 'non_dairy', 'non_dairy' );
	sp_var_assert_same( $res['attributes']['sweetened'], 'sweetened', 'sweetened' );
} );

sp_var_test( '20. Cream: dairy whipping cream', function (): void {
	$res = sp_classify_ingredient_variant( 'cream', 'خامه لبنی فرم‌گیر بدون شکر ۳۵ درصد ۱ لیتر' );
	sp_var_assert_same( $res['variant_id'], 'cream_dairy_whipping', 'dairy whipping cream' );
	sp_var_assert_same( $res['attributes']['dairy_source'], 'dairy', 'dairy' );
	sp_var_assert_same( $res['attributes']['sweetened'], 'unsweetened', 'unsweetened' );
	sp_var_assert_same( $res['attributes']['fat_percent'], 35.0, '35% fat' );
} );

sp_var_test( '21. Cream: breakfast cream valid for freshcream, excluded for pastry cream', function (): void {
	$res_fresh = sp_classify_ingredient_variant( 'freshcream', 'خامه صبحانه ساده پگاه ۲۰۰ گرمی' );
	sp_var_assert_same( $res_fresh['variant_id'], 'cream_breakfast', 'breakfast cream' );
	sp_var_assert_same( $res_fresh['exclusion_reasons'], array(), 'valid for freshcream' );

	$res_pastry = sp_classify_ingredient_variant( 'cream', 'خامه صبحانه ساده پگاه ۲۰۰ گرمی' );
	sp_var_assert_true( in_array( 'breakfast_cream_excluded_for_pastry_cream', $res_pastry['exclusion_reasons'], true ), 'excluded for pastry cream' );
} );

sp_var_test( '22. Cream: honey breakfast cream excluded as flavored', function (): void {
	$res = sp_classify_ingredient_variant( 'freshcream', 'خامه صبحانه عسلی کاله ۱۰۰ گرم' );
	sp_var_assert_same( $res['variant_id'], 'cream_breakfast_flavored', 'flavored breakfast cream' );
	sp_var_assert_same( $res['attributes']['flavor'], 'honey', 'honey flavor' );
	sp_var_assert_true( in_array( 'flavored_cream_excluded', $res['exclusion_reasons'], true ), 'flavored excluded' );
} );

sp_var_test( '23. Cream adversarial: brand "شیرین عسل" on plain breakfast cream is not honey-flavored', function (): void {
	$res = sp_classify_ingredient_variant( 'freshcream', 'خامه صبحانه شیرین عسل ۲۰۰ گرم' );
	sp_var_assert_same( $res['variant_id'], 'cream_breakfast', 'plain breakfast cream' );
	sp_var_assert_same( $res['attributes']['flavored'], false, 'not flavored' );
	sp_var_assert_same( $res['exclusion_reasons'], array(), 'no exclusion' );
} );

sp_var_test( '24. Cream contradiction: "خامه قنادی صبحانه" flagged for review', function (): void {
	$res = sp_classify_ingredient_variant( 'cream', 'خامه قنادی صبحانه ۲۰۰ گرم' );
	sp_var_assert_same( $res['variant_id'], 'cream_contradictory', 'contradictory cream' );
	sp_var_assert_same( $res['needs_review'], true, 'needs review' );
} );

/* ==========================================================================
 * CHOCOLATE (TESTS 25 - 33)
 * ========================================================================== */

sp_var_test( '25. Chocolate: dark baking block with explicit cocoa percentage vs package weight', function (): void {
	$res = sp_classify_ingredient_variant( 'chocolate', 'شکلات تخته‌ای تلخ ۷۰ درصد کارات ۱ کیلوگرم' );
	sp_var_assert_same( $res['variant_id'], 'chocolate_dark_baking', 'dark baking variant' );
	sp_var_assert_same( $res['attributes']['chocolate_type'], 'dark', 'dark' );
	sp_var_assert_same( $res['attributes']['cocoa_percent'], 70, 'cocoa_percent = 70' );
	sp_var_assert_same( $res['attributes']['formulation'], 'unknown', 'unfabricated formulation' );
	sp_var_assert_same( $res['attributes']['application'], 'baking', 'baking' );
} );

sp_var_test( '26. Chocolate adversarial: package weight "۸۵ گرم" or "۱۰۰ گرمی" is not mistaken for cocoa percentage', function (): void {
	$res = sp_classify_ingredient_variant( 'chocolate', 'شکلات تخته‌ای تلخ شونیز ۱۰۰ گرمی' );
	sp_var_assert_same( $res['attributes']['cocoa_percent'], null, '100g weight not mistaken for 100% cocoa' );

	$res_both = sp_classify_ingredient_variant( 'chocolate', 'شکلات تلخ پارمیدا ۸۵٪ وزن ۸۵ گرم' );
	sp_var_assert_same( $res_both['attributes']['cocoa_percent'], 85, '85% extracted cleanly alongside 85g weight' );
} );

sp_var_test( '27. Chocolate adversarial: promotional discount "۲۰٪ تخفیف" is not mistaken for 20% cocoa', function (): void {
	$res = sp_classify_ingredient_variant( 'chocolate', '۲۰٪ تخفیف شکلات تخته‌ای تلخ ۷۲ درصد ۵۰۰ گرم' );
	sp_var_assert_same( $res['attributes']['cocoa_percent'], 72, '72% cocoa chosen, 20% discount ignored' );
} );

sp_var_test( '28. Chocolate: compound coin chocolate vs real couverture chocolate', function (): void {
	$comp = sp_classify_ingredient_variant( 'chocolate', 'شکلات سکه‌ای تلخ کامپاند ۵۵ درصد ۱ کیلو' );
	sp_var_assert_same( $comp['variant_id'], 'chocolate_dark_compound_baking', 'compound dark baking' );
	sp_var_assert_same( $comp['attributes']['formulation'], 'compound', 'compound' );
	sp_var_assert_same( $comp['attributes']['physical_form'], 'coin', 'coin form' );

	$real = sp_classify_ingredient_variant( 'chocolate', 'شکلات تخته‌ای تلخ کوورتور کره کاکائو خالص ۷۰٪ ۱ کیلو' );
	sp_var_assert_same( $real['variant_id'], 'chocolate_dark_real_baking', 'real couverture dark baking' );
	sp_var_assert_same( $real['attributes']['formulation'], 'real', 'real formulation' );
} );

sp_var_test( '29. Chocolate: milk chocolate excluded for dark "chocolate" key', function (): void {
	$res = sp_classify_ingredient_variant( 'chocolate', 'شکلات تخته‌ای شیری قنادی ۱ کیلوگرم' );
	sp_var_assert_same( $res['variant_id'], 'chocolate_milk_baking', 'milk baking chocolate' );
	sp_var_assert_true( in_array( 'non_dark_chocolate_excluded_for_dark_chocolate', $res['exclusion_reasons'], true ), 'excluded for dark key' );
} );

sp_var_test( '30. Chocolate: white baking chocolate valid for "whitechoc" key and excluded for "chocolate"', function (): void {
	$res_w = sp_classify_ingredient_variant( 'whitechoc', 'شکلات سکه‌ای سفید کامپاند کارات ۱ کیلوگرم' );
	sp_var_assert_same( $res_w['variant_id'], 'chocolate_white_compound_baking', 'white compound baking' );
	sp_var_assert_same( $res_w['exclusion_reasons'], array(), 'valid for whitechoc' );

	$res_d = sp_classify_ingredient_variant( 'chocolate', 'شکلات سکه‌ای سفید کامپاند کارات ۱ کیلوگرم' );
	sp_var_assert_true( in_array( 'non_dark_chocolate_excluded_for_dark_chocolate', $res_d['exclusion_reasons'], true ), 'excluded for dark chocolate' );
} );

sp_var_test( '31. Chocolate: gift / hazelnut confectionery excluded from baking chocolate', function (): void {
	$res = sp_classify_ingredient_variant( 'chocolate', 'شکلات تلخ مغزدار فندقی کادویی شیرین عسل ۲۵۰ گرم' );
	sp_var_assert_same( $res['variant_id'], 'chocolate_dark_confectionery', 'confectionery variant' );
	sp_var_assert_same( $res['attributes']['application'], 'confectionery', 'confectionery application' );
	sp_var_assert_true( in_array( 'confectionery_chocolate_excluded_for_baking', $res['exclusion_reasons'], true ), 'confectionery excluded' );
} );

sp_var_test( '32. Chocolate: breakfast chocolate spread excluded', function (): void {
	$res = sp_classify_ingredient_variant( 'chocolate', 'شکلات صبحانه فندقی فرمند ۳۰۰ گرم' );
	sp_var_assert_same( $res['variant_id'], 'chocolate_spread_or_syrup', 'spread detected' );
	sp_var_assert_true( in_array( 'chocolate_spread_or_beverage_excluded', $res['exclusion_reasons'], true ), 'spread excluded' );
} );

sp_var_test( '33. Chocolate contradiction: "شکلات سفید ۸۵ درصد" flagged as contradictory', function (): void {
	$res = sp_classify_ingredient_variant( 'whitechoc', 'شکلات سفید ۸۵ درصد ۱۰۰ گرم' );
	sp_var_assert_same( $res['variant_id'], 'chocolate_contradictory', 'contradictory white 85%' );
	sp_var_assert_same( $res['needs_review'], true, 'needs review' );
} );

/* ==========================================================================
 * FLOUR (TESTS 34 - 40)
 * ========================================================================== */

sp_var_test( '34. Flour: pastry flour ("سه صفر" / "نول" / "شیرینی‌پزی")', function (): void {
	$res = sp_classify_ingredient_variant( 'flour', 'آرد سفید شیرینی‌پزی سه صفر نول گلها ۱ کیلوگرم' );
	sp_var_assert_same( $res['variant_id'], 'flour_pastry', 'pastry flour' );
	sp_var_assert_same( $res['attributes']['extraction_grade'], '000_nol', '000_nol grade' );
	sp_var_assert_same( $res['exclusion_reasons'], array(), 'valid for flour' );
} );

sp_var_test( '35. Flour: all-purpose white wheat flour', function (): void {
	$res = sp_classify_ingredient_variant( 'flour', 'آرد سفید گندم همه‌منظوره رشد ۹۰۰ گرمی' );
	sp_var_assert_same( $res['variant_id'], 'flour_all_purpose', 'all-purpose flour' );
	sp_var_assert_same( $res['exclusion_reasons'], array(), 'valid for flour' );
} );

sp_var_test( '36. Flour adversarial: "۱۰۰۰ گرم" package weight does not false-match "000" pastry flour on bread flour', function (): void {
	$res = sp_classify_ingredient_variant( 'flour', 'آرد نانوایی سنگک ۱۰۰۰ گرم' );
	sp_var_assert_same( $res['variant_id'], 'flour_bread', 'bread flour, not 000 pastry' );
	sp_var_assert_same( $res['attributes']['extraction_grade'], 'unknown', '1000g did not trigger 000 grade' );
	sp_var_assert_true( in_array( 'bread_flour_excluded_for_pastry_flour', $res['exclusion_reasons'], true ), 'bread flour excluded' );
} );

sp_var_test( '37. Flour: whole-wheat (سبوس‌دار / کامل) excluded for white pastry flour', function (): void {
	$res = sp_classify_ingredient_variant( 'flour', 'آرد گندم کامل سبوس‌دار ۱ کیلوگرم' );
	sp_var_assert_same( $res['variant_id'], 'flour_whole_wheat', 'whole wheat' );
	sp_var_assert_true( in_array( 'whole_wheat_flour_excluded_for_white_flour', $res['exclusion_reasons'], true ), 'excluded' );
} );

sp_var_test( '38. Flour: self-raising / cake mix flour excluded for plain flour', function (): void {
	$res = sp_classify_ingredient_variant( 'flour', 'آرد کیک خودورآور با بیکینگ پودر ۵۰۰ گرم' );
	sp_var_assert_same( $res['variant_id'], 'flour_self_raising', 'self-raising' );
	sp_var_assert_true( in_array( 'self_raising_flour_excluded_for_plain_flour', $res['exclusion_reasons'], true ), 'excluded' );
} );

sp_var_test( '39. Flour: corn/rice/breadcrumb non-wheat flour excluded', function (): void {
	$res = sp_classify_ingredient_variant( 'flour', 'آرد برنج ممتاز گلها ۵۰۰ گرمی' );
	sp_var_assert_same( $res['variant_id'], 'flour_non_wheat', 'non-wheat flour' );
	sp_var_assert_true( in_array( 'non_wheat_or_breadcrumb_flour_excluded', $res['exclusion_reasons'], true ), 'excluded' );
} );

sp_var_test( '40. Flour contradiction: "آرد سه صفر سبوس‌دار کامل" flagged as contradictory', function (): void {
	$res = sp_classify_ingredient_variant( 'flour', 'آرد شیرینی‌پزی سه صفر سبوس‌دار کامل ۱ کیلو' );
	sp_var_assert_same( $res['variant_id'], 'flour_contradictory', 'contradictory flour' );
	sp_var_assert_same( $res['needs_review'], true, 'needs review' );
} );

/* ==========================================================================
 * OIL (TESTS 41 - 46)
 * ========================================================================== */

sp_var_test( '41. Oil: frying oil with sunflower source', function (): void {
	$res = sp_classify_ingredient_variant( 'oil', 'روغن مایع مخصوص سرخ‌کردنی آفتابگردان لادن ۱٫۵ لیتر' );
	sp_var_assert_same( $res['variant_id'], 'oil_frying', 'frying oil' );
	sp_var_assert_same( $res['attributes']['botanical_source'], 'sunflower', 'sunflower' );
	sp_var_assert_same( $res['exclusion_reasons'], array(), 'valid for oil' );
} );

sp_var_test( '42. Oil: cooking liquid oil (canola)', function (): void {
	$res = sp_classify_ingredient_variant( 'oil', 'روغن مایع پخت‌وپز کانولا اویلا ۸۱۰ گرم' );
	sp_var_assert_same( $res['variant_id'], 'oil_cooking', 'cooking oil' );
	sp_var_assert_same( $res['attributes']['botanical_source'], 'canola', 'canola' );
	sp_var_assert_same( $res['exclusion_reasons'], array(), 'valid for oil' );
} );

sp_var_test( '43. Oil: extra-virgin olive oil classified and excluded from standard cooking oil', function (): void {
	$res = sp_classify_ingredient_variant( 'oil', 'روغن زیتون فرابکر اتکا ۵۰۰ میلی‌لیتر' );
	sp_var_assert_same( $res['variant_id'], 'oil_olive', 'olive oil' );
	sp_var_assert_same( $res['attributes']['refinement'], 'extra_virgin', 'extra_virgin' );
	sp_var_assert_true( in_array( 'olive_oil_excluded_for_standard_liquid_oil', $res['exclusion_reasons'], true ), 'excluded from standard oil' );
} );

sp_var_test( '44. Oil: sesame oil classified and excluded from standard cooking oil', function (): void {
	$res = sp_classify_ingredient_variant( 'oil', 'روغن کنجد بکر سمن ۹۰۰ میلی‌لیتر' );
	sp_var_assert_same( $res['variant_id'], 'oil_sesame', 'sesame oil' );
	sp_var_assert_true( in_array( 'sesame_oil_excluded_for_standard_liquid_oil', $res['exclusion_reasons'], true ), 'excluded from standard oil' );
} );

sp_var_test( '45. Oil: solid shortening valid for "solidoil" and excluded for liquid "oil"', function (): void {
	$res_solid = sp_classify_ingredient_variant( 'solidoil', 'روغن نیمه‌جامد لادن طلایی ۵ کیلوگرم' );
	sp_var_assert_same( $res_solid['variant_id'], 'oil_solid_shortening', 'solid shortening' );
	sp_var_assert_same( $res_solid['exclusion_reasons'], array(), 'valid for solidoil' );

	$res_liq = sp_classify_ingredient_variant( 'oil', 'روغن نیمه‌جامد لادن طلایی ۵ کیلوگرم' );
	sp_var_assert_true( in_array( 'solid_shortening_excluded_for_liquid_oil', $res_liq['exclusion_reasons'], true ), 'excluded for liquid oil' );
} );

sp_var_test( '46. Oil contradiction: "روغن مایع جامد" flagged as contradictory', function (): void {
	$res = sp_classify_ingredient_variant( 'oil', 'روغن مایع جامد خوراکی ۱ کیلو' );
	sp_var_assert_same( $res['variant_id'], 'oil_contradictory', 'contradictory oil' );
	sp_var_assert_same( $res['needs_review'], true, 'needs review' );
} );

/* ==========================================================================
 * CHEESE (TESTS 47 - 53)
 * ========================================================================== */

sp_var_test( '47. Cheese: plain cream cheese valid for creamcheese, excluded for whitecheese', function (): void {
	$res_cc = sp_classify_ingredient_variant( 'creamcheese', 'پنیر خامه‌ای ویلی کاله ۲۰۰ گرمی' );
	sp_var_assert_same( $res_cc['variant_id'], 'cheese_cream', 'cream cheese' );
	sp_var_assert_same( $res_cc['exclusion_reasons'], array(), 'valid for creamcheese' );

	$res_wc = sp_classify_ingredient_variant( 'whitecheese', 'پنیر خامه‌ای ویلی کاله ۲۰۰ گرمی' );
	sp_var_assert_true( in_array( 'incompatible_with_standard_white_cheese', $res_wc['exclusion_reasons'], true ), 'excluded for whitecheese' );
} );

sp_var_test( '48. Cheese: standard Iranian white cheese', function (): void {
	$res = sp_classify_ingredient_variant( 'whitecheese', 'پنیر سفید ایرانی کم‌نمک پگاه ۴۰۰ گرم' );
	sp_var_assert_same( $res['variant_id'], 'cheese_white', 'white cheese' );
	sp_var_assert_same( $res['attributes']['salt_level'], 'low_salt', 'low_salt attribute' );
	sp_var_assert_same( $res['exclusion_reasons'], array(), 'valid for whitecheese' );
} );

sp_var_test( '49. Cheese: feta cheese classified distinctly and compatible with whitecheese', function (): void {
	$res = sp_classify_ingredient_variant( 'whitecheese', 'پنیر سفید فتا دوشه هراز ۴۰۰ گرمی' );
	sp_var_assert_same( $res['variant_id'], 'cheese_feta', 'feta variant' );
	sp_var_assert_same( $res['exclusion_reasons'], array(), 'feta compatible with whitecheese' );
} );

sp_var_test( '50. Cheese: shredded pizza cheese vs pure mozzarella', function (): void {
	$pizza = sp_classify_ingredient_variant( 'cheese', 'پنیر پیتزا پروسس رنده شده کاله ۵۰۰ گرم' );
	sp_var_assert_same( $pizza['variant_id'], 'cheese_pizza', 'pizza cheese' );
	sp_var_assert_same( $pizza['attributes']['form'], 'shredded', 'shredded form' );
	sp_var_assert_same( $pizza['exclusion_reasons'], array(), 'valid for cheese key' );

	$mozz = sp_classify_ingredient_variant( 'cheese', 'پنیر موتزارلا تازه کاله ۲۰۰ گرم' );
	sp_var_assert_same( $mozz['variant_id'], 'cheese_mozzarella', 'mozzarella variant' );
	sp_var_assert_same( $mozz['exclusion_reasons'], array(), 'mozzarella valid for cheese key' );
} );

sp_var_test( '51. Cheese: sheep milk Lighvan cheese separated from standard cow white cheese', function (): void {
	$res = sp_classify_ingredient_variant( 'whitecheese', 'پنیر سنتی گوسفندی لیقوان ۵۰۰ گرم' );
	sp_var_assert_same( $res['variant_id'], 'cheese_sheep_milk', 'sheep milk cheese' );
	sp_var_assert_same( $res['attributes']['milk_source'], 'sheep', 'sheep milk_source' );
	sp_var_assert_true( in_array( 'incompatible_with_standard_white_cheese', $res['exclusion_reasons'], true ), 'excluded from standard whitecheese' );
} );

sp_var_test( '52. Cheese: herb/walnut flavored cream cheese excluded', function (): void {
	$res = sp_classify_ingredient_variant( 'creamcheese', 'پنیر خامه‌ای سبزیجات کاله ۲۰۰ گرم' );
	sp_var_assert_same( $res['variant_id'], 'cheese_cream', 'cream cheese base' );
	sp_var_assert_same( $res['attributes']['flavored'], true, 'flavored true' );
	sp_var_assert_true( in_array( 'flavored_cheese_excluded', $res['exclusion_reasons'], true ), 'flavored cheese excluded' );
} );

sp_var_test( '53. Cheese: mascarpone valid for mascarpone key and excluded for pizza cheese', function (): void {
	$ok = sp_classify_ingredient_variant( 'mascarpone', 'پنیر ماسکارپونه کاله ۲۰۰ گرم' );
	sp_var_assert_same( $ok['variant_id'], 'cheese_mascarpone', 'mascarpone' );
	sp_var_assert_same( $ok['exclusion_reasons'], array(), 'valid for mascarpone' );

	$bad = sp_classify_ingredient_variant( 'cheese', 'پنیر ماسکارپونه کاله ۲۰۰ گرم' );
	sp_var_assert_true( in_array( 'incompatible_with_pizza_cheese', $bad['exclusion_reasons'], true ), 'excluded for pizza cheese' );
} );

/* ==========================================================================
 * RICE (TESTS 54 - 58)
 * ========================================================================== */

sp_var_test( '54. Rice: premium named Iranian variety (طارم هاشمی / دم‌سیاه)', function (): void {
	$res = sp_classify_ingredient_variant( 'rice', 'برنج ایرانی طارم هاشمی ممتاز طبیعت ۵ کیلوگرم' );
	sp_var_assert_same( $res['variant_id'], 'rice_iranian_premium', 'premium Iranian rice' );
	sp_var_assert_same( $res['attributes']['origin'], 'iranian', 'iranian origin' );
	sp_var_assert_same( $res['attributes']['variety'], 'hashemi', 'primary variety hashemi' );
	sp_var_assert_same( $res['attributes']['is_premium'], true, 'is_premium true' );
	sp_var_assert_same( $res['exclusion_reasons'], array(), 'no exclusions' );
} );

sp_var_test( '55. Rice: Indian 1121 rice excluded for Iranian rice', function (): void {
	$res = sp_classify_ingredient_variant( 'rice', 'برنج هندی دانه بلند ۱۱۲۱ محسن ۱۰ کیلوگرم' );
	sp_var_assert_same( $res['variant_id'], 'rice_indian', 'indian rice' );
	sp_var_assert_true( in_array( 'indian_rice_excluded_for_iranian_rice', $res['exclusion_reasons'], true ), 'indian rice excluded' );
} );

sp_var_test( '56. Rice: Pakistani basmati rice excluded for Iranian rice', function (): void {
	$res = sp_classify_ingredient_variant( 'rice', 'برنج باسمتی پاکستانی سوپر کرنل ۵ کیلوگرم' );
	sp_var_assert_same( $res['variant_id'], 'rice_pakistani', 'pakistani rice' );
	sp_var_assert_true( in_array( 'pakistani_rice_excluded_for_iranian_rice', $res['exclusion_reasons'], true ), 'pakistani rice excluded' );
} );

sp_var_test( '57. Rice: broken Iranian rice (نیم‌دانه) excluded from whole rice despite premium variety name', function (): void {
	$res = sp_classify_ingredient_variant( 'rice', 'برنج نیم‌دانه معطر طارم هاشمی گلستان ۱ کیلوگرم' );
	sp_var_assert_same( $res['variant_id'], 'rice_broken', 'broken rice variant' );
	sp_var_assert_same( $res['attributes']['origin'], 'iranian', 'origin iranian preserved' );
	sp_var_assert_same( $res['attributes']['grain_integrity'], 'broken', 'broken integrity' );
	sp_var_assert_true( in_array( 'broken_rice_excluded_for_standard_rice', $res['exclusion_reasons'], true ), 'broken rice excluded' );
} );

sp_var_test( '58. Rice contradiction: "برنج ایرانی هندی" flagged as contradictory', function (): void {
	$res = sp_classify_ingredient_variant( 'rice', 'برنج ایرانی هندی هاشمی ۱۱۲۱ کیسه ۱۰ کیلویی' );
	sp_var_assert_same( $res['variant_id'], 'rice_contradictory', 'contradictory rice origin' );
	sp_var_assert_same( $res['needs_review'], true, 'needs review' );
} );

/* ==========================================================================
 * EGGS (TESTS 59 - 63)
 * ========================================================================== */

sp_var_test( '59. Eggs: standard chicken eggs without size/grade keeps size and grade unknown', function (): void {
	$res = sp_classify_ingredient_variant( 'egg', 'تخم‌مرغ تازه تلاونگ بسته ۱۲ عددی' );
	sp_var_assert_same( $res['variant_id'], 'egg_chicken_standard', 'standard chicken egg' );
	sp_var_assert_same( $res['attributes']['size'], 'unknown', 'unfabricated size' );
	sp_var_assert_same( $res['attributes']['grade'], 'unknown', 'unfabricated grade' );
	sp_var_assert_same( $res['exclusion_reasons'], array(), 'valid for egg' );
} );

sp_var_test( '60. Eggs: explicit size ("سایز بزرگ") and grade ("گرید A") extracted independently from pack weight', function (): void {
	$res = sp_classify_ingredient_variant( 'egg', 'تخم مرغ تازه سایز بزرگ گرید A شانه ۳۰ تایی ۱۸۰۰ گرم' );
	sp_var_assert_same( $res['variant_id'], 'egg_chicken_standard', 'standard chicken egg' );
	sp_var_assert_same( $res['attributes']['size'], 'large', 'size large' );
	sp_var_assert_same( $res['attributes']['grade'], 'A', 'grade A' );
} );

sp_var_test( '61. Eggs: organic chicken eggs separated and excluded from standard eggs', function (): void {
	$res = sp_classify_ingredient_variant( 'egg', 'تخم مرغ ارگانیک بسته ۶ عددی' );
	sp_var_assert_same( $res['variant_id'], 'egg_organic', 'organic egg' );
	sp_var_assert_true( in_array( 'organic_egg_excluded_for_standard_egg', $res['exclusion_reasons'], true ), 'organic excluded' );
} );

sp_var_test( '62. Eggs: local/free-range ("محلی / بومی") and quail ("بلدرچین") eggs separated and excluded', function (): void {
	$local = sp_classify_ingredient_variant( 'egg', 'تخم مرغ محلی بومی بسته ۱۰ عددی' );
	sp_var_assert_same( $local['variant_id'], 'egg_local', 'local egg' );
	sp_var_assert_true( in_array( 'local_egg_excluded_for_standard_egg', $local['exclusion_reasons'], true ), 'local excluded' );

	$quail = sp_classify_ingredient_variant( 'egg', 'تخم بلدرچین تازه بسته ۱۲ عددی' );
	sp_var_assert_same( $quail['variant_id'], 'egg_quail', 'quail egg' );
	sp_var_assert_true( in_array( 'quail_egg_excluded_for_chicken_egg', $quail['exclusion_reasons'], true ), 'quail excluded' );
} );

sp_var_test( '63. Eggs adversarial: Kinder chocolate egg excluded as non-raw-egg', function (): void {
	$res = sp_classify_ingredient_variant( 'egg', 'تخم مرغ شکلاتی شانسی ۲۰ گرم' );
	sp_var_assert_same( $res['variant_id'], 'egg_other_bird_or_processed', 'chocolate egg caught' );
	sp_var_assert_true( in_array( 'non_whole_raw_egg_excluded', $res['exclusion_reasons'], true ), 'excluded' );
} );

/* ==========================================================================
 * YOGURT & SYSTEM CONTRACTS (TESTS 64 - 68)
 * ========================================================================== */

sp_var_test( '64. Yogurt: full-fat vs low-fat standard yogurt without fabricating missing fat percentage', function (): void {
	$full = sp_classify_ingredient_variant( 'yogurt', 'ماست سون پرچرب همزده کاله ۱٫۵ کیلوگرم' );
	sp_var_assert_same( $full['variant_id'], 'yogurt_full_fat', 'full-fat yogurt' );
	sp_var_assert_same( $full['attributes']['texture_style'], 'stirred', 'stirred style' );
	sp_var_assert_same( $full['attributes']['fat_percent'], null, 'no fabricated fat %' );
	sp_var_assert_same( $full['exclusion_reasons'], array(), 'valid' );

	$low = sp_classify_ingredient_variant( 'yogurt', 'ماست کم‌چرب ۱٫۵ درصد پگاه ۹۰۰ گرمی' );
	sp_var_assert_same( $low['variant_id'], 'yogurt_low_fat', 'low-fat yogurt' );
	sp_var_assert_same( $low['attributes']['fat_percent'], 1.5, 'explicit 1.5% fat' );
} );

sp_var_test( '65. Yogurt: Greek and strained (چکیده) yogurts separated and excluded from regular yogurt', function (): void {
	$greek = sp_classify_ingredient_variant( 'yogurt', 'ماست یونانی کم چرب کاله ۵۰۰ گرم' );
	sp_var_assert_same( $greek['variant_id'], 'yogurt_greek', 'greek yogurt' );
	sp_var_assert_same( $greek['attributes']['fat_level'], 'low_fat', 'independent fat_level preserved' );
	sp_var_assert_true( in_array( 'greek_yogurt_excluded_for_standard_yogurt', $greek['exclusion_reasons'], true ), 'greek excluded' );

	$strained = sp_classify_ingredient_variant( 'yogurt', 'ماست چکیده سنتی میهن ۶۰۰ گرم' );
	sp_var_assert_same( $strained['variant_id'], 'yogurt_strained', 'strained yogurt' );
	sp_var_assert_true( in_array( 'strained_yogurt_excluded_for_standard_yogurt', $strained['exclusion_reasons'], true ), 'strained excluded' );
} );

sp_var_test( '66. Yogurt: shallot ("موسیر") and fruit-flavored yogurts separated and excluded', function (): void {
	$shallot = sp_classify_ingredient_variant( 'yogurt', 'ماست موسیر پرچرب کاله ۵۰۰ گرم' );
	sp_var_assert_same( $shallot['variant_id'], 'yogurt_flavored', 'flavored yogurt' );
	sp_var_assert_same( $shallot['attributes']['flavor'], 'shallot', 'shallot flavor' );
	sp_var_assert_true( in_array( 'flavored_or_savory_yogurt_excluded', $shallot['exclusion_reasons'], true ), 'excluded' );

	$fruit = sp_classify_ingredient_variant( 'yogurt', 'ماست میوه‌ای توت فرنگی کاله ۱۲۵ گرم' );
	sp_var_assert_same( $fruit['variant_id'], 'yogurt_flavored', 'fruity yogurt' );
	sp_var_assert_same( $fruit['attributes']['flavor'], 'fruity', 'fruity flavor' );
} );

sp_var_test( '67. Substring guard: brand metadata and input immutability preserved', function (): void {
	$meta      = array( 'category' => 'لبنیات', 'brand_name' => 'شیرین عسل' );
	$meta_snap = serialize( $meta );
	$res       = sp_classify_ingredient_variant( 'milk', 'شیر کم‌چرب شیرین عسل ۱ لیتر', $meta );
	sp_var_assert_same( $res['variant_id'], 'milk_low_fat', 'plain low-fat milk' );
	sp_var_assert_same( serialize( $meta ), $meta_snap, 'metadata untouched' );
} );

sp_var_test( '68. Output contract completeness, deterministic repeatability, and invalid ingredient handling', function (): void {
	$r1 = sp_classify_ingredient_variant( 'chocolate', 'شکلات تخته‌ای تلخ کامپاند ۶۰٪ ۱ کیلو' );
	$r2 = sp_classify_ingredient_variant( 'chocolate', 'شکلات تخته‌ای تلخ کامپاند ۶۰٪ ۱ کیلو' );
	sp_var_assert_same( $r1, $r2, 'deterministic output' );

	$expected_keys = array(
		'ingredient_key', 'variant_id', 'variant_name_fa', 'attributes',
		'confidence', 'needs_review', 'exclusion_reasons', 'matched_evidence',
	);
	sp_var_assert_same( array_keys( $r1 ), $expected_keys, 'exact 8 required return keys' );
	sp_var_assert_true( count( $r1['matched_evidence'] ) >= 3, 'matched_evidence populated' );

	$bad = sp_classify_ingredient_variant( 'INVALID KEY!', 'کره ۱۰۰ گرم' );
	sp_var_assert_same( $bad['needs_review'], true, 'invalid key needs review' );
	sp_var_assert_true( in_array( 'invalid_ingredient_key', $bad['exclusion_reasons'], true ), 'invalid_ingredient_key reason' );
} );

// Additional regression cases for the public entry point.
$variant_cases = array(
	array( 'milk', 'شیر کامل پگاه - ۱ لیتر', array(), 'milk_full_fat', 'fat_percent', null ),
	array( 'milk', 'شیر کم‌چرب ۲۰٪ پروتئین', array(), 'milk_low_fat', 'fat_percent', null ),
	array( 'milk', 'شیر کم چرب', array( 'fat_percent' => '١٫٥٪' ), 'milk_low_fat', 'fat_percent', 1.5 ),
	array( 'milk', 'شیر کم چرب ۱ لیتری', array( 'description' => 'همچنین شیر پرچرب داریم' ), 'milk_low_fat', 'fat_percent', null ),
	array( 'milk', 'ماست پرچرب کاله', array(), 'ingredient_mismatch', null, null ),
	array( 'egg', 'تخم مرغ آب‌پز ۶ عددی', array(), 'egg_other_bird_or_processed', null, null ),
	array( 'egg', 'زرده تخم مرغ ۲۰۰ گرم', array(), 'egg_other_bird_or_processed', null, null ),
	array( 'egg', 'تخم مرغ خیلی درشت بسته ۱۲ عددی', array(), 'egg_chicken_standard', 'size', 'extra_large' ),
	array( 'egg', 'تخم مرغ درجه یک', array( 'grade' => '۱' ), 'egg_chicken_standard', 'grade', '1' ),
	array( 'oil', 'روغن مایع آفتابگردان ویتامینه لادن - ۸۱۰ گرم', array(), 'oil_unspecified', null, null ),
	array( 'flour', 'آرد سفید گلها - ۴۵۰ گرم', array(), 'flour_unspecified', null, null ),
	array( 'chocolate', 'شکلات تلخ ۸۴ درصد پارمیدا ۱ کیلوگرم', array( 'cocoa_percent' => '٨٤' ), 'chocolate_dark', 'cocoa_percent', 84 ),
	array( 'chocolate', 'شکلات تلخ ۶۰ درصد پارمیدا ۱ کیلوگرم', array(), 'chocolate_dark', 'cocoa_percent', 60 ),
);
foreach ( $variant_cases as list( $key, $title, $meta, $id, $attr, $expected ) ) {
	sp_var_test( $title, static function () use ( $key, $title, $meta, $id, $attr, $expected ): void {
		$r = sp_classify_ingredient_variant( $key, $title, $meta );
		sp_var_assert_same( $r['variant_id'], $id, $title );
		if ( $attr ) {
			sp_var_assert_same( $r['attributes'][ $attr ], $expected, $attr );
		}
		if ( 'ingredient_mismatch' === $id || str_ends_with( $id, '_unspecified' ) ) {
			sp_var_assert_true( $r['needs_review'], 'ambiguous identity or usage' );
		}
	} );
}

foreach ( array(
	array( 'milk', 'شیر پرچرب ۳/۲ درصد', array(), 'fat_percent' ),
	array( 'milk', 'شیر پرچرب ۳٪', array( 'fat_percent' => 1 ), 'fat_percent' ),
	array( 'chocolate', 'شکلات تلخ ۶۰ درصد و ۸۴ درصد', array(), 'cocoa_percent' ),
	array( 'chocolate', 'شکلات تلخ ۶۰ و ۸۴ درصد', array(), 'cocoa_percent' ),
	array( 'chocolate', 'شکلات تلخ ۷۰٪', array( 'cocoa_percent' => '۸۵' ), 'cocoa_percent' ),
	array( 'chocolate', 'شکلات تلخ ۱۱۰ درصد', array(), 'cocoa_percent' ),
	array( 'egg', 'تخم مرغ گرید A بسته ۲۰ عددی', array( 'grade' => 'B' ), 'grade' ),
) as list( $key, $title, $meta, $attr ) ) {
	sp_var_test( $title, static function () use ( $key, $title, $meta, $attr ): void {
		$r = sp_classify_ingredient_variant( $key, $title, $meta );
		sp_var_assert_true( $r['needs_review'] && ! empty( $r['exclusion_reasons'] ), 'ambiguous claim held' );
		sp_var_assert_same( $r['attributes'][ $attr ], 'grade' === $attr ? 'unknown' : null, 'no guessed value' );
	} );
}

sp_var_test( 'Non-dairy cream with a half-space', static function (): void {
	$r = sp_classify_ingredient_variant( 'cream', 'خامه قنادی غیر‌لبنی ۱ کیلو' );
	sp_var_assert_same( $r['attributes']['dairy_source'], 'non_dairy', 'negation' );
} );

echo "\nAll {$sp_var_tests_passed} Phase 6A ingredient variant classification test scenarios passed.\n";
