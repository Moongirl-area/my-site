<?php
/**
 * تست‌های خودکار و مستقل موتور تشخیص و یکسان‌سازی برند سودپز.
 *
 * اجرا بدون نیاز به دیتابیس وردپرس و بدون اتصال اینترنت:
 * php tests/price-brands-test.php
 *
 * @package Soodpaz
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

require_once __DIR__ . '/../theme/inc/price-brands.php';

$sp_brand_test_count = 0;

/**
 * ابزار بررسی برابری دقیق در تست‌ها.
 *
 * @param mixed  $actual   مقدار واقعی.
 * @param mixed  $expected مقدار مورد انتظار.
 * @param string $label    عنوان تست.
 * @return void
 * @throws RuntimeException در صورت عدم تطابق.
 */
function sp_assert_same( $actual, $expected, $label ) {
	global $sp_brand_test_count;
	$sp_brand_test_count++;

	if ( $actual === $expected ) {
		return;
	}

	throw new RuntimeException(
		sprintf(
			"Test #%d FAILED [%s]\nExpected: %s\nActual:   %s",
			$sp_brand_test_count,
			$label,
			var_export( $expected, true ),
			var_export( $actual, true )
		)
	);
}

/**
 * ابزار بررسی صحت ساختار استاندارد خروجی sp_brand_extract.
 *
 * @param mixed  $result خروجی تابع.
 * @param string $label  عنوان تست.
 * @return void
 * @throws RuntimeException در صورت نقض قرارداد خروجی.
 */
function sp_assert_valid_contract( $result, $label ) {
	$expected_keys = array(
		'brand_id',
		'brand_name',
		'raw_brand',
		'source',
		'method',
		'confidence',
		'needs_review',
	);

	sp_assert_same( is_array( $result ), true, $label . ' (is_array)' );
	sp_assert_same( array_keys( $result ), $expected_keys, $label . ' (exact schema keys)' );
	sp_assert_same(
		in_array( $result['method'], array( 'structured', 'title', 'unknown', 'conflict' ), true ),
		true,
		$label . ' (valid method enum)'
	);
	sp_assert_same(
		in_array( $result['confidence'], array( 'high', 'medium', 'low' ), true ),
		true,
		$label . ' (valid confidence enum)'
	);
	sp_assert_same( is_bool( $result['needs_review'] ), true, $label . ' (boolean needs_review)' );

	if ( null === $result['brand_id'] ) {
		sp_assert_same( $result['brand_name'], null, $label . ' (null brand_name when unknown)' );
		sp_assert_same( $result['confidence'], 'low', $label . ' (low confidence when unknown)' );
		sp_assert_same( $result['needs_review'], true, $label . ' (needs_review when unknown)' );
	}
}

// ۱. استخراج ساختاریافته برند فارسی از مسیر استاندارد دیجی‌کالا.
$res_1 = sp_brand_extract(
	array(
		'id'         => 101,
		'title_fa'   => 'شیر کم چرب کاله ۱ لیتر',
		'data_layer' => array( 'brand' => 'کاله' ),
	)
);
sp_assert_valid_contract( $res_1, 'Structured Persian brand' );
sp_assert_same(
	$res_1,
	array(
		'brand_id'     => 'kalleh',
		'brand_name'   => 'کاله',
		'raw_brand'    => 'کاله',
		'source'       => 'digikala_fresh',
		'method'       => 'structured',
		'confidence'   => 'high',
		'needs_review' => false,
	),
	'Case 01: Structured Persian brand Kalleh'
);

// ۲. استخراج ساختاریافته برند انگلیسی با حروف بزرگ و کوچک متفاوت.
$res_2 = sp_brand_extract(
	array(
		'id'         => 102,
		'title_fa'   => 'کره پاستوریزه ۱۰۰ گرمی',
		'data_layer' => array( 'brand' => 'Kalleh' ),
	)
);
sp_assert_same(
	$res_2,
	array(
		'brand_id'     => 'kalleh',
		'brand_name'   => 'کاله',
		'raw_brand'    => 'Kalleh',
		'source'       => 'digikala_fresh',
		'method'       => 'structured',
		'confidence'   => 'high',
		'needs_review' => false,
	),
	'Case 02: Structured English brand Kalleh matches standard schema'
);

// ۳. یکسان‌سازی کامل شکل‌های مختلف نوشتاری کاله (فارسی، عربی، انگلیسی بزرگ و کوچک، کشیده و علائم).
foreach ( array( 'کاله', 'كاله', 'Kalleh', 'KALLEH', 'kalleh', '  «کـالـه™»  ', 'کالۀ' ) as $variant ) {
	sp_assert_same( sp_brand_resolve_alias( $variant ), 'kalleh', 'Case 03: Alias resolution for ' . $variant );
}

// ۴. مدیریت حروف عربی (ي، ك، ة، أ) در نام برندهای مختلف.
$res_4 = sp_brand_extract(
	array(
		'title_fa'   => 'خامه صبحانه ۲۰۰ گرم',
		'data_layer' => array( 'brand' => 'ميهن' ),
	)
);
sp_assert_same( $res_4['brand_id'], 'mihan', 'Case 04a: Arabic Yeh in Mihan' );
sp_assert_same( $res_4['brand_name'], 'میهن', 'Case 04b: Canonical Persian display name for Mihan' );
sp_assert_same( sp_brand_resolve_alias( 'طبيعت' ), 'tabiat', 'Case 04c: Arabic Yeh in Tabiat' );
sp_assert_same( sp_brand_resolve_alias( 'غنچة' ), 'ghoncheh', 'Case 04d: Arabic Teh Marbuta in Ghoncheh' );

// ۵. مدیریت نیم‌فاصله (ZWNJ)، فاصله‌های تکراری و کاراکترهای جهت‌دهی نامرئی.
sp_assert_same( sp_brand_normalize_name( "  گل\u{200c}ها  " ), 'گل ها', 'Case 05a: ZWNJ normalized to single space' );
sp_assert_same( sp_brand_normalize_name( "گل   \t  ها\u{200f}" ), 'گل ها', 'Case 05b: Multiple spaces and RLM normalized' );
sp_assert_same( sp_brand_resolve_alias( "گل\u{200c}ها" ), 'golha', 'Case 05c: Golha with ZWNJ resolves to golha' );
sp_assert_same( sp_brand_resolve_alias( "تک\u{200c}ماکارون" ), 'tak_macaron', 'Case 05d: Tak Macaron with ZWNJ resolves' );
sp_assert_same( sp_brand_resolve_alias( "سی\u{200c}مرغ" ), 'simorgh', 'Case 05e: Simorgh with ZWNJ resolves' );

// ۶. تبدیل اعداد فارسی و عربی و حذف علائم نگارشی در تابع یکسان‌سازی متن.
sp_assert_same(
	sp_brand_normalize_name( 'برند (نمونه) - سال ۲۰۲۶ و ١٤٠٥!' ),
	'برند نمونه سال 2026 و 1405',
	'Case 06: Persian/Arabic digits and punctuation normalization'
);

// ۷. نام‌های جایگزین چندگانه و فیلد ساختاریافته دوزبانه هم‌معنی.
$res_7 = sp_brand_extract(
	array(
		'title_fa'   => 'ماکارونی اسپاگتی ۷۰۰ گرم',
		'data_layer' => array( 'brand' => 'زر ماکارون (Zar Macaron)' ),
	)
);
sp_assert_same( $res_7['brand_id'], 'zar_macaron', 'Case 07a: Bilingual structured brand resolves cleanly' );
sp_assert_same( $res_7['method'], 'structured', 'Case 07b: Bilingual structured method' );
sp_assert_same( $res_7['needs_review'], false, 'Case 07c: Bilingual structured needs_review false' );

// ۸. استخراج برند از عنوان محصول در نبود داده ساختاریافته (برند غیرمبهم با بافت کافی).
$res_8 = sp_brand_extract(
	array(
		'id'       => 108,
		'title_fa' => 'تخم مرغ بسته ۲۰ عددی سیمرغ',
	)
);
sp_assert_same(
	$res_8,
	array(
		'brand_id'     => 'simorgh',
		'brand_name'   => 'سیمرغ',
		'raw_brand'    => 'سیمرغ',
		'source'       => 'digikala_fresh',
		'method'       => 'title',
		'confidence'   => 'medium',
		'needs_review' => false,
	),
	'Case 08: Unambiguous brand extracted from title'
);

// ۹. استخراج برند انگلیسی از عنوان محصول با حفظ املای خام در raw_brand.
$res_9 = sp_brand_extract(
	array(
		'title_fa' => 'روغن مایع آفتابگردان Oila حجم ۱ لیتر',
	)
);
sp_assert_same( $res_9['brand_id'], 'oila', 'Case 09a: English alias in Persian title' );
sp_assert_same( $res_9['brand_name'], 'اویلا', 'Case 09b: Canonical Persian name Oila' );
sp_assert_same( $res_9['raw_brand'], 'Oila', 'Case 09c: Preserves raw casing from title' );
sp_assert_same( $res_9['method'], 'title', 'Case 09d: Method is title' );

// ۱۰. برند ناشناخته در داده ساختاریافته (عدم تولید شناسه جعلی و علامت‌گذاری برای بررسی مدیر).
$res_10 = sp_brand_extract(
	array(
		'title_fa'   => 'پنیر محلی کوهسار زاگرس ۴۰۰ گرم',
		'data_layer' => array( 'brand' => 'کوهسار زاگرس' ),
	)
);
sp_assert_valid_contract( $res_10, 'Unknown structured brand' );
sp_assert_same(
	$res_10,
	array(
		'brand_id'     => null,
		'brand_name'   => null,
		'raw_brand'    => 'کوهسار زاگرس',
		'source'       => 'digikala_fresh',
		'method'       => 'unknown',
		'confidence'   => 'low',
		'needs_review' => true,
	),
	'Case 10: Unknown brand never generates fake slug'
);

// ۱۱. محصول بدون برند (فاقد فیلد ساختاریافته و فاقد برند در عنوان).
$res_11 = sp_brand_extract(
	array(
		'id'       => 111,
		'title_fa' => 'تخم مرغ تازه بسته ۱۲ عددی',
	)
);
sp_assert_same(
	$res_11,
	array(
		'brand_id'     => null,
		'brand_name'   => null,
		'raw_brand'    => null,
		'source'       => 'digikala_fresh',
		'method'       => 'unknown',
		'confidence'   => 'low',
		'needs_review' => true,
	),
	'Case 11: Unbranded product returns unknown and needs_review'
);

// ۱۲. محصول دارای مقدار عمومی «متفرقه» در دیجی‌کالا بدون نام برند در عنوان.
$res_12 = sp_brand_extract(
	array(
		'title_fa'   => 'برنج طارم محلی شمال ۵ کیلوگرم',
		'data_layer' => array( 'brand' => 'متفرقه' ),
	)
);
sp_assert_same( $res_12['brand_id'], null, 'Case 12a: Generic placeholder متفرقه is not treated as brand' );
sp_assert_same( $res_12['raw_brand'], 'متفرقه', 'Case 12b: Preserves raw_brand متفرقه for audit' );
sp_assert_same( $res_12['method'], 'unknown', 'Case 12c: Method is unknown' );
sp_assert_same( $res_12['needs_review'], true, 'Case 12d: Marked for review' );

// ۱۳. محصول دارای «متفرقه» در داده ساختاریافته ولی دارای برند معتبر در عنوان (محافظه‌کارانه: نیازمند بررسی مدیر).
$res_13 = sp_brand_extract(
	array(
		'title_fa'   => 'شیر پرچرب پگاه ۱ لیتر',
		'data_layer' => array( 'brand' => 'متفرقه' ),
	)
);
sp_assert_same( $res_13['brand_id'], 'pegah', 'Case 13a: Extracts Pegah from title when structured is متفرقه' );
sp_assert_same( $res_13['method'], 'title', 'Case 13b: Method is title' );
sp_assert_same( $res_13['confidence'], 'low', 'Case 13c: Low confidence due to متفرقه mismatch' );
sp_assert_same( $res_13['needs_review'], true, 'Case 13d: Needs admin review' );

// ۱۴. مدیریت مقدار null در تمامی توابع عمومی ماژول.
sp_assert_same( sp_brand_normalize_name( null ), '', 'Case 14a: Normalize null returns empty string' );
sp_assert_same( sp_brand_resolve_alias( null ), null, 'Case 14b: Resolve null returns null' );
$res_14 = sp_brand_extract( null );
sp_assert_valid_contract( $res_14, 'Extract null product' );
sp_assert_same( $res_14['brand_id'], null, 'Case 14c: Extract null returns null brand_id' );
sp_assert_same( $res_14['method'], 'unknown', 'Case 14d: Extract null returns unknown method' );

// ۱۵. مدیریت ورودی‌های ناقص (آرایه خالی، فیلدهای تهی، عنوان تک‌کلمه‌ای بدون بافت کالا).
sp_assert_same( sp_brand_extract( array() )['method'], 'unknown', 'Case 15a: Empty array product' );
sp_assert_same(
	sp_brand_extract( array( 'data_layer' => array( 'brand' => '   ' ), 'title_fa' => '' ) )['brand_id'],
	null,
	'Case 15b: Whitespace-only fields'
);
$res_15c = sp_brand_extract( array( 'title_fa' => 'کاله' ) );
sp_assert_same( $res_15c['brand_id'], 'kalleh', 'Case 15c: Bare brand title still resolves candidate' );
sp_assert_same( $res_15c['confidence'], 'low', 'Case 15d: Bare brand title lacks product context -> low confidence' );
sp_assert_same( $res_15c['needs_review'], true, 'Case 15e: Bare brand title flagged for review' );

// ۱۶. مدیریت ورودی‌های غیرمنتظره (عدد، بولین، شیء، آرایه تودرتو در فیلد رشته، منبع نامعتبر).
foreach ( array( 42, false, true, 'شیر کاله', new stdClass() ) as $idx => $weird_input ) {
	$w_res = sp_brand_extract( $weird_input, array( 'bad_source' ) );
	sp_assert_valid_contract( $w_res, 'Unexpected input #' . $idx );
	sp_assert_same( $w_res['source'], 'digikala_fresh', 'Case 16a: Fallback source on invalid $source #' . $idx );
	sp_assert_same( $w_res['brand_id'], null, 'Case 16b: Null brand_id on non-array product #' . $idx );
}
$res_16c = sp_brand_extract(
	array(
		'data_layer' => 'not_an_array',
		'brand'      => array( 'title_fa' => array( 'nested_invalid' ) ),
		'title_fa'   => 99999,
	)
);
sp_assert_valid_contract( $res_16c, 'Malformed nested product fields' );
sp_assert_same( $res_16c['method'], 'unknown', 'Case 16c: Malformed nested types safely handled' );

// ۱۷. برندهای دارای نام مبهم (پاک، طبیعت، گلها، غنچه) در حالت ساختاریافته قطعی هستند.
foreach ( array(
	'پاک'   => 'pak',
	'طبیعت' => 'tabiat',
	'گلها'  => 'golha',
	'غنچه'  => 'ghoncheh',
) as $fa_name => $expected_id ) {
	$amb_struct = sp_brand_extract(
		array(
			'title_fa'   => 'محصول غذایی ۱ کیلوگرم',
			'data_layer' => array( 'brand' => $fa_name ),
		)
	);
	sp_assert_same( $amb_struct['brand_id'], $expected_id, 'Case 17a: Structured ambiguous brand ' . $fa_name );
	sp_assert_same( $amb_struct['confidence'], 'high', 'Case 17b: Structured ambiguous confidence high ' . $fa_name );
	sp_assert_same( $amb_struct['needs_review'], false, 'Case 17c: Structured ambiguous needs_review false ' . $fa_name );
}

// ۱۸. برندهای دارای نام مبهم در حالت استخراج صرفاً از عنوان، محافظه‌کارانه علامت‌گذاری می‌شوند.
foreach ( array(
	'شیر پرچرب پاک ۱ لیتر'           => 'pak',
	'رب گوجه فرنگی طبیعت ۸۰۰ گرم'    => 'tabiat',
	'آرد سفید قنادی گل‌ها ۵۰۰ گرم'   => 'golha',
	'روغن مایع آفتابگردان غنچه ۱ لیتر' => 'ghoncheh',
) as $amb_title => $expected_id ) {
	$amb_res = sp_brand_extract( array( 'title_fa' => $amb_title ) );
	sp_assert_same( $amb_res['brand_id'], $expected_id, 'Case 18a: Title ambiguous candidate ' . $expected_id );
	sp_assert_same( $amb_res['method'], 'title', 'Case 18b: Title ambiguous method ' . $expected_id );
	sp_assert_same( $amb_res['confidence'], 'low', 'Case 18c: Title ambiguous conservative low confidence ' . $expected_id );
	sp_assert_same( $amb_res['needs_review'], true, 'Case 18d: Title ambiguous requires admin review ' . $expected_id );
}

// ۱۹. جلوگیری از تطبیق اشتباه زیررشته (Substring Matching) مانند «پاک» در «پاکتی» یا «رامک» در «سرامیک».
foreach ( array(
	'شیر پاکتی کم چرب ۱ لیتر',
	'خامه پاکتی صبحانه ۲۰۰ گرم',
	'ظرف سرامیکی نگهداری کره',
	'نان تست سمانا ۴۰۰ گرم',
) as $substring_trap ) {
	$trap_res = sp_brand_extract( array( 'title_fa' => $substring_trap ) );
	sp_assert_same( $trap_res['brand_id'], null, 'Case 19: Substring trap rejected: ' . $substring_trap );
	sp_assert_same( $trap_res['method'], 'unknown', 'Case 19b: Substring trap method unknown: ' . $substring_trap );
}

// ۲۰. جلوگیری از تشخیص اشتباه واژه «پاک» در نقش صفت یا فعل وصفی (پاک شده، تمیز و پاک، Tetra Pak).
foreach ( array(
	'سبزی قورمه پاک شده ۵۰۰ گرم',
	'لوبیا چیتی پاک کرده ۱ کیلوگرم',
	'تخم مرغ تمیز و پاک ۱۲ عددی',
	'شیر تازه پاک و سالم ۱ لیتر',
	'شیر استریل Tetra Pak یک لیتری',
) as $pak_trap ) {
	$pak_res = sp_brand_extract( array( 'title_fa' => $pak_trap ) );
	sp_assert_same( $pak_res['brand_id'], null, 'Case 20: Descriptive پاک rejected: ' . $pak_trap );
}

// ۲۱. جلوگیری از تشخیص اشتباه «طبیعت»، «گلها»، «غنچه»، «گلستان»، «هراز»، «چوپان» و «طرح ...» در بافت عمومی.
foreach ( array(
	'عسل طبیعی از دل طبیعت ۱ کیلوگرم',
	'تخم مرغ در بسته بندی دوستدار طبیعت ۲۰ عددی',
	'پنیر لبنه با طعم طبیعت ۳۰۰ گرم',
	'عسل چهل گیاه و شهد گلها ۵۰۰ گرم',
	'دمنوش گیاهی عطر گل‌ها ۱۰۰ گرم',
	'غنچه گل محمدی خشک ۱۰۰ گرم',
	'برنج طارم کشت استان گلستان ۵ کیلوگرم',
	'عسل کوهپایه جاده هراز ۹۰۰ گرم',
	'مواد سالاد چوپان تازه ۵۰۰ گرم',
	'کیک شکلاتی طرح دومینو ۵۰۰ گرم',
) as $context_trap ) {
	$ctx_res = sp_brand_extract( array( 'title_fa' => $context_trap ) );
	sp_assert_same( $ctx_res['brand_id'], null, 'Case 21: Non-brand linguistic context rejected: ' . $context_trap );
	sp_assert_same( $ctx_res['method'], 'unknown', 'Case 21b: Non-brand context method unknown: ' . $context_trap );
}

// ۲۲. عدم تداخل صفت «پاک شده» در عنوان با برند ساختاریافته معتبر دیگر.
$res_22 = sp_brand_extract(
	array(
		'title_fa'   => 'برنج طارم پاک شده گلستان ۵ کیلوگرم',
		'data_layer' => array( 'brand' => 'گلستان' ),
	)
);
sp_assert_same( $res_22['brand_id'], 'golestan', 'Case 22a: پاک شده does not trigger false conflict with Golestan' );
sp_assert_same( $res_22['method'], 'structured', 'Case 22b: Structured method preserved' );
sp_assert_same( $res_22['needs_review'], false, 'Case 22c: No false review needed' );

// ۲۳. عنوان دارای چند برند مختلف در نبود داده ساختاریافته (ثبت conflict و نیاز به بررسی مدیر).
$res_23 = sp_brand_extract(
	array(
		'title_fa' => 'بسته مقایسه‌ای شیر کاله و میهن ۱ لیتری',
	)
);
sp_assert_valid_contract( $res_23, 'Multiple brands in title' );
sp_assert_same( $res_23['brand_id'], null, 'Case 23a: Multi-brand title returns null brand_id' );
sp_assert_same( $res_23['method'], 'conflict', 'Case 23b: Multi-brand title sets method conflict' );
sp_assert_same( $res_23['confidence'], 'low', 'Case 23c: Multi-brand title sets low confidence' );
sp_assert_same( $res_23['needs_review'], true, 'Case 23d: Multi-brand title flagged for review' );

// ۲۴. تضاد میان برند ساختاریافته معتبر و نام برند متفاوت در عنوان محصول.
$res_24 = sp_brand_extract(
	array(
		'title_fa'   => 'شیر کم چرب پگاه ۱ لیتر',
		'data_layer' => array( 'brand' => 'کاله' ),
	)
);
sp_assert_valid_contract( $res_24, 'Structured vs title brand conflict' );
sp_assert_same( $res_24['brand_id'], null, 'Case 24a: Conflict nullifies brand_id' );
sp_assert_same( $res_24['raw_brand'], 'کاله', 'Case 24b: Conflict preserves primary raw_brand' );
sp_assert_same( $res_24['method'], 'conflict', 'Case 24c: Conflict sets method conflict' );
sp_assert_same( $res_24['needs_review'], true, 'Case 24d: Conflict requires admin review' );

// ۲۵. تضاد میان برند ساختاریافته ناشناخته و برند معتبر موجود در عنوان محصول.
$res_25 = sp_brand_extract(
	array(
		'title_fa'   => 'کره پاستوریزه کاله ۱۰۰ گرم',
		'data_layer' => array( 'brand' => 'لبنیات دشت سبز' ),
	)
);
sp_assert_same( $res_25['brand_id'], null, 'Case 25a: Unknown structured vs known title brand -> null' );
sp_assert_same( $res_25['method'], 'conflict', 'Case 25b: Method is conflict' );
sp_assert_same( $res_25['needs_review'], true, 'Case 25c: Flagged for review' );

// ۲۶. تضاد درون خود فیلدهای ساختاریافته محصول.
$res_26 = sp_brand_extract(
	array(
		'title_fa'   => 'ماست همزده ۹۰۰ گرم',
		'data_layer' => array( 'brand' => 'کاله / هراز' ),
	)
);
sp_assert_same( $res_26['method'], 'conflict', 'Case 26a: Multi-brand structured string triggers conflict' );
sp_assert_same( $res_26['needs_review'], true, 'Case 26b: Multi-brand structured string needs review' );

// ۲۷. یکسان بودن شناسه پایدار برند در فروشگاه‌های متفاوت با ساختار داده متفاوت.
$store_dk    = sp_brand_extract(
	array(
		'data_layer' => array( 'brand' => 'KALLEH' ),
		'title_fa'   => 'پنیر پیتزا کاله ۵۰۰ گرم',
	),
	'digikala_fresh'
);
$store_snapp = sp_brand_extract(
	array(
		'brand' => array( 'name' => 'كاله' ),
		'title' => 'پنیر پیتزا موزارلا ۵۰۰ گرمی',
	),
	'snapp_market'
);
$store_okala = sp_brand_extract(
	array(
		'brand_name' => '  کاله  ',
		'name'       => 'پنیر پیتزا کاله',
	),
	'okala'
);
sp_assert_same( $store_dk['brand_id'], 'kalleh', 'Case 27a: Digikala brand_id' );
sp_assert_same( $store_snapp['brand_id'], 'kalleh', 'Case 27b: SnappMarket brand_id matches Digikala' );
sp_assert_same( $store_okala['brand_id'], 'kalleh', 'Case 27c: Okala brand_id matches Digikala' );
sp_assert_same( $store_snapp['brand_name'], $store_dk['brand_name'], 'Case 27d: Canonical brand_name identical across stores' );
sp_assert_same( $store_snapp['source'], 'snapp_market', 'Case 27e: Source recorded accurately' );

// ۲۸. عدم تغییر داده ورودی (Immutability) برای آرایه‌های پیچیده و اشیاء.
$original_product = array(
	'id'              => 9001,
	'title_fa'        => "  کره حیوانی كاله\u{200c} ۱۰۰ گرم  ",
	'data_layer'      => array(
		'brand'    => '  Kalleh  ',
		'category' => '[FF,لبنیات]',
	),
	'default_variant' => array(
		'price' => array(
			'rrp_price'     => 450000,
			'selling_price' => 420000,
		),
	),
);
$snapshot_before  = serialize( $original_product );
sp_brand_extract( $original_product, 'digikala_fresh' );
sp_assert_same( serialize( $original_product ), $snapshot_before, 'Case 28a: Input product array is strictly unmodified' );

$obj_input        = new stdClass();
$obj_input->brand = 'Kalleh';
$obj_before       = serialize( $obj_input );
sp_brand_extract( $obj_input );
sp_assert_same( serialize( $obj_input ), $obj_before, 'Case 28b: Object input is strictly unmodified' );

// ۲۹. پایداری شناسه‌ها و وجود تمام ۱۳ برند الزامی نمونه در فرهنگ برندها.
$required_brands = array(
	'kalleh'   => 'کاله',
	'pegah'    => 'پگاه',
	'mihan'    => 'میهن',
	'ramak'    => 'رامک',
	'haraz'    => 'هراز',
	'pak'      => 'پاک',
	'domino'   => 'دومینو',
	'golestan' => 'گلستان',
	'golha'    => 'گلها',
	'tabiat'   => 'طبیعت',
	'oila'     => 'اویلا',
	'ghoncheh' => 'غنچه',
	'simorgh'  => 'سیمرغ',
);
$dictionary      = sp_brand_dictionary();
foreach ( $required_brands as $req_id => $req_fa ) {
	sp_assert_same( isset( $dictionary[ $req_id ] ), true, 'Case 29a: Dictionary contains ' . $req_id );
	sp_assert_same( $dictionary[ $req_id ]['id'], $req_id, 'Case 29b: Stable ID field matches key for ' . $req_id );
	sp_assert_same( $dictionary[ $req_id ]['name'], $req_fa, 'Case 29c: Canonical Persian name for ' . $req_id );
	sp_assert_same( sp_brand_resolve_alias( $req_fa ), $req_id, 'Case 29d: Persian name resolves to ' . $req_id );
}

// ۳۰. ایمنی در برابر بایت‌های نامعتبر UTF-8 بدون تولید Warning یا Fatal Error.
$invalid_utf8 = "کاله\xC3\x28";
$norm_invalid = sp_brand_normalize_name( $invalid_utf8 );
sp_assert_same( is_string( $norm_invalid ), true, 'Case 30a: Malformed UTF-8 returns string safely' );
$ext_invalid = sp_brand_extract( array( 'title_fa' => $invalid_utf8 ) );
sp_assert_valid_contract( $ext_invalid, 'Malformed UTF-8 extraction contract' );

// ۳۱. صحت فهرست ۱۵ ماده اولیه تحت پوشش و سازگاری کامل با کلیدهای واقعی مخزن.
$expected_ingredients = array(
	'butter',
	'milk',
	'cream',
	'freshcream',
	'flour',
	'egg',
	'chocolate',
	'cocoa',
	'rice',
	'oil',
	'tomatopaste',
	'cheese',
	'pasta',
	'yogurt',
	'whitecheese',
);
$supported            = sp_brand_supported_ingredients();
sp_assert_same( count( $supported ), 15, 'Case 31a: Exactly 15 supported ingredients' );
sp_assert_same( count( array_unique( $supported ) ), 15, 'Case 31b: No duplicate ingredient keys' );
sp_assert_same( $supported, $expected_ingredients, 'Case 31c: Exact match with specified 15 ingredient keys' );
sp_assert_same( sp_brand_is_supported_ingredient( 'butter' ), true, 'Case 31d: butter is supported' );
sp_assert_same( sp_brand_is_supported_ingredient( 'saffron' ), false, 'Case 31e: saffron is not in phase 1 brand list' );
sp_assert_same( sp_brand_is_supported_ingredient( null ), false, 'Case 31f: null ingredient key handled safely' );

// ۳۲. تطبیق مستقیم کلیدهای ۱۵ ماده اولیه با sp_ingredients() و sp_retail_map() مخزن.
$recipe_data_file = __DIR__ . '/../theme/inc/recipe-data.php';
$price_fetch_file = __DIR__ . '/../theme/inc/price-fetch.php';

if ( file_exists( $recipe_data_file ) ) {
	require_once $recipe_data_file;
	$repo_ingredients = sp_ingredients();
	sp_assert_same(
		array_values( array_diff( $supported, array_keys( $repo_ingredients ) ) ),
		array(),
		'Case 32a: All 15 supported keys exist in sp_ingredients()'
	);
}

if ( file_exists( $price_fetch_file ) ) {
	if ( ! function_exists( 'add_action' ) ) {
		function add_action( ...$args ) {}
	}
	require_once $price_fetch_file;
	$repo_retail_map = sp_retail_map();
	sp_assert_same(
		array_values( array_diff( $supported, array_keys( $repo_retail_map ) ) ),
		array(),
		'Case 32b: All 15 supported keys exist in sp_retail_map()'
	);
}

// نمونه‌های واقعی و حالت‌های مرزی برای اتصال به قیمت‌گذاری.
$oil = array( 'data_layer' => array( 'brand' => 'اویلا' ), 'title_fa' => 'روغن مایع اویلا', 'title_en' => 'Famila Family Sun Flower Oil' );
sp_assert_same( sp_brand_extract( $oil )['method'], 'conflict', 'Disagreeing translated titles' );
sp_assert_same( sp_brand_extract( $oil )['brand_id'], null, 'No price attribution on conflict' );
sp_assert_same( sp_brand_extract( array( 'brand' => 'غنچه پلاس', 'title_fa' => 'روغن غنچه پلاس' ) )['brand_id'], 'ghoncheh_plus', 'Distinct sub-brand' );
sp_assert_same( sp_brand_extract( array( 'brand' => 'غنچه' ) )['brand_id'], 'ghoncheh', 'Original brand stable' );
sp_assert_same( sp_brand_extract( array( 'title' => 'شیر تازه روزانه' ) )['brand_id'], null, 'Everyday adjective' );
sp_assert_same( sp_brand_extract( array( 'title_en' => 'Fresh milk' ) )['brand_id'], null, 'Fresh adjective' );
sp_assert_same( sp_brand_extract( array( 'data_layer' => array( 'brand' => 'فرش' ) ) )['brand_id'], 'dk_fresh', 'Retailer label from structured value' );
sp_assert_same( sp_brand_extract( array( 'brand' => 'فرش' ), 'other' )['brand_id'], null, 'Retailer label scoped' );
sp_assert_same( sp_brand_extract( array( 'brand' => 'کاله', 'brand_name' => 'ناشناخته دیگر' ) )['method'], 'conflict', 'Unknown secondary brand' );
sp_assert_same( sp_brand_extract( array( 'brand' => $invalid_utf8 ) )['brand_id'], null, 'Invalid bytes not repaired to known brand' );
sp_assert_same( sp_brand_extract( array( 'title' => str_repeat( 'کاله ', 2000 ) ) )['needs_review'], true, 'Length limit' );

// شبیه‌سازی تغییر فرهنگ برند در وردپرس.
if ( ! function_exists( 'apply_filters' ) && ! function_exists( 'has_filter' ) ) {
	function has_filter( $tag ) { return 'sp_brand_dictionary' === $tag; }
	function apply_filters( $tag, $base ) {
		if ( ! empty( $GLOBALS['empty_dictionary'] ) ) {
			return array();
		}
		$base['mihan']['aliases'][] = 'کاله';
		return $base;
	}
	sp_assert_same( sp_brand_resolve_alias( 'کاله' ), null, 'Collision never uses last registered brand' );
	$GLOBALS['empty_dictionary'] = true;
	sp_assert_same( sp_brand_resolve_alias( 'پگاه' ), null, 'Empty dictionary disables lookup' );
}

echo sprintf( "Brand extraction tests passed (%d assertions)\n", $sp_brand_test_count );
