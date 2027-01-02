<?php
/**
 * موتور استخراج، تشخیص و یکسان‌سازی نام برند محصولات فروشگاهی.
 *
 * این ماژول مستقل است، هیچ درخواست شبکه‌ای یا تغییر دیتابیسی انجام نمی‌دهد
 * و خروجی استاندارد برای اتصال به موتور قیمت‌گذاری سودپز تولید می‌کند.
 *
 * @package Soodpaz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'sp_brand_supported_ingredients' ) ) {
	/**
	 * فهرست کلید مواد اولیه تحت پوشش نسخه اول انتخاب برند.
	 * کلیدها دقیقاً با sp_ingredients() و sp_retail_map() سازگار هستند.
	 *
	 * @return array<int, string>
	 */
	function sp_brand_supported_ingredients() {
		return array(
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
	}
}

if ( ! function_exists( 'sp_brand_is_supported_ingredient' ) ) {
	/**
	 * بررسی سریع پشتیبانی از انتخاب برند برای یک ماده اولیه.
	 *
	 * @param mixed $ingredient_key کلید ماده اولیه.
	 * @return bool
	 */
	function sp_brand_is_supported_ingredient( $ingredient_key ) {
		static $lookup = null;

		if ( null === $lookup ) {
			$lookup = array_fill_keys( sp_brand_supported_ingredients(), true );
		}

		return is_string( $ingredient_key ) && isset( $lookup[ $ingredient_key ] );
	}
}

if ( ! function_exists( 'sp_brand_dictionary' ) ) {
	/**
	 * فرهنگ پایه برندها و نام‌های جایگزین معتبر.
	 *
	 * کلید آرایه همان brand_id پایدار است و با تغییر نام نمایشی یا فروشگاه عوض نمی‌شود.
	 * فیلد ambiguous مشخص می‌کند که آیا نام برند با واژه‌های عمومی فارسی هم‌پوشانی معنایی دارد یا خیر.
	 * ساختار خروجی از طریق فیلتر وردپرسی sp_brand_dictionary برای مدیریت آینده در پیشخوان قابل توسعه است.
	 *
	 * @return array<string, array{id: string, name: string, aliases: array<int, string>, ambiguous: bool, active: bool}>
	 */
	function sp_brand_dictionary() {
		$base = array(
			'kalleh'      => array(
				'id'        => 'kalleh',
				'name'      => 'کاله',
				'aliases'   => array( 'کاله', 'kalleh' ),
				'ambiguous' => false,
				'active'    => true,
			),
			'pegah'       => array(
				'id'        => 'pegah',
				'name'      => 'پگاه',
				'aliases'   => array( 'پگاه', 'pegah' ),
				'ambiguous' => false,
				'active'    => true,
			),
			'mihan'       => array(
				'id'        => 'mihan',
				'name'      => 'میهن',
				'aliases'   => array( 'میهن', 'mihan' ),
				'ambiguous' => false,
				'active'    => true,
			),
			'ramak'       => array(
				'id'        => 'ramak',
				'name'      => 'رامک',
				'aliases'   => array( 'رامک', 'ramak' ),
				'ambiguous' => false,
				'active'    => true,
			),
			'haraz'       => array(
				'id'        => 'haraz',
				'name'      => 'هراز',
				'aliases'   => array( 'هراز', 'haraz' ),
				'ambiguous' => false,
				'active'    => true,
			),
			'pak'         => array(
				'id'        => 'pak',
				'name'      => 'پاک',
				'aliases'   => array( 'پاک', 'pak' ),
				'ambiguous' => true,
				'active'    => true,
			),
			'domino'      => array(
				'id'        => 'domino',
				'name'      => 'دومینو',
				'aliases'   => array( 'دومینو', 'domino' ),
				'ambiguous' => false,
				'active'    => true,
			),
			'golestan'    => array(
				'id'        => 'golestan',
				'name'      => 'گلستان',
				'aliases'   => array( 'گلستان', 'golestan' ),
				'ambiguous' => false,
				'active'    => true,
			),
			'golha'       => array(
				'id'        => 'golha',
				'name'      => 'گلها',
				'aliases'   => array( 'گلها', 'گل‌ها', 'گل ها', 'golha' ),
				'ambiguous' => true,
				'active'    => true,
			),
			'tabiat'      => array(
				'id'        => 'tabiat',
				'name'      => 'طبیعت',
				'aliases'   => array( 'طبیعت', 'tabiat' ),
				'ambiguous' => true,
				'active'    => true,
			),
			'oila'        => array(
				'id'        => 'oila',
				'name'      => 'اویلا',
				'aliases'   => array( 'اویلا', 'oila' ),
				'ambiguous' => false,
				'active'    => true,
			),
			'ghoncheh'    => array(
				'id'        => 'ghoncheh',
				'name'      => 'غنچه',
				'aliases'   => array( 'غنچه', 'ghoncheh' ),
				'ambiguous' => true,
				'active'    => true,
			),
			'simorgh'     => array(
				'id'        => 'simorgh',
				'name'      => 'سیمرغ',
				'aliases'   => array( 'سیمرغ', 'سی‌مرغ', 'سی مرغ', 'simorgh' ),
				'ambiguous' => false,
				'active'    => true,
			),
			'zar_macaron' => array(
				'id'        => 'zar_macaron',
				'name'      => 'زر ماکارون',
				'aliases'   => array( 'زر ماکارون', 'زر‌ماکارون', 'زرماکارون', 'zar macaron', 'zarmacaron' ),
				'ambiguous' => false,
				'active'    => true,
			),
			'tak_macaron' => array(
				'id'        => 'tak_macaron',
				'name'      => 'تک ماکارون',
				'aliases'   => array( 'تک ماکارون', 'تک‌ماکارون', 'تکماکارون', 'tak macaron', 'tak makaron', 'takmacaron', 'takmakaron' ),
				'ambiguous' => false,
				'active'    => true,
			),
			'mana'        => array(
				'id'        => 'mana',
				'name'      => 'مانا',
				'aliases'   => array( 'مانا', 'mana' ),
				'ambiguous' => false,
				'active'    => true,
			),
			'farmand'     => array(
				'id'        => 'farmand',
				'name'      => 'فرمند',
				'aliases'   => array( 'فرمند', 'farmand' ),
				'ambiguous' => false,
				'active'    => true,
			),
			'shirin_asal' => array(
				'id'        => 'shirin_asal',
				'name'      => 'شیرین عسل',
				'aliases'   => array( 'شیرین عسل', 'شیرین‌عسل', 'shirin asal', 'shirinasal' ),
				'ambiguous' => false,
				'active'    => true,
			),
			'parmida'     => array(
				'id'        => 'parmida',
				'name'      => 'پارمیدا',
				'aliases'   => array( 'پارمیدا', 'parmida' ),
				'ambiguous' => false,
				'active'    => true,
			),
			'ladan'       => array(
				'id'        => 'ladan',
				'name'      => 'لادن',
				'aliases'   => array( 'لادن', 'ladan' ),
				'ambiguous' => false,
				'active'    => true,
			),
			'famila'      => array(
				'id'        => 'famila',
				'name'      => 'فامیلا',
				'aliases'   => array( 'فامیلا', 'famila' ),
				'ambiguous' => false,
				'active'    => true,
			),
			'rojin'       => array(
				'id'        => 'rojin',
				'name'      => 'روژین',
				'aliases'   => array( 'روژین', 'rojin' ),
				'ambiguous' => false,
				'active'    => true,
			),
			'chin_chin'   => array(
				'id'        => 'chin_chin',
				'name'      => 'چین چین',
				'aliases'   => array( 'چین چین', 'چین‌چین', 'chin chin', 'chinchin' ),
				'ambiguous' => false,
				'active'    => true,
			),
			'tabarok'     => array(
				'id'        => 'tabarok',
				'name'      => 'تبرک',
				'aliases'   => array( 'تبرک', 'tabarok' ),
				'ambiguous' => false,
				'active'    => true,
			),
			'telavang'    => array(
				'id'        => 'telavang',
				'name'      => 'تلاونگ',
				'aliases'   => array( 'تلاونگ', 'telavang' ),
				'ambiguous' => false,
				'active'    => true,
			),
			'damdaran'    => array(
				'id'        => 'damdaran',
				'name'      => 'دامداران',
				'aliases'   => array( 'دامداران', 'damdaran' ),
				'ambiguous' => false,
				'active'    => true,
			),
			'choopan'     => array(
				'id'        => 'choopan',
				'name'      => 'چوپان',
				'aliases'   => array( 'چوپان', 'choopan' ),
				'ambiguous' => true,
				'active'    => true,
			),
			'sabah'       => array(
				'id'        => 'sabah',
				'name'      => 'صباح',
				'aliases'   => array( 'صباح', 'sabah' ),
				'ambiguous' => false,
				'active'    => true,
			),
		);

		// نام‌های مشاهده‌شده در فیلد برند کالاهای فروشگاهی. واژه‌های عمومی فقط از فیلد برند پذیرفته می‌شوند.
		$observed = array(
			'azarbaijan'    => 'آذربایجان',
			'dehnad'        => 'دهناد',
			'calin'         => 'کالین',
			'dk_fresh'      => 'فرش',
			'shoniz'        => 'شونیز',
			'multi_coco'    => 'مولتی کوکو',
			'klassno'       => 'کلاسنو',
			'haily'         => 'هایلی',
			'haghighi_khah' => 'حقیقی خواه',
			'aghajanian'    => 'آقاجانیان',
			'raftari'       => 'رفتاری',
			'andia'         => 'آندیا',
			'kavish'        => 'کاویش',
			'bahar_almas'   => 'بهار الماس',
			'ghoncheh_plus' => 'غنچه پلاس',
			'saei'          => 'ساعی',
			'khoshbakht'    => 'خوشبخت',
			'makenzi'       => 'مکنزی',
			'dalya'         => 'دالیا',
			'motahar'       => 'مطهر',
			'roozaneh'      => 'روزانه',
		);
		foreach ( $observed as $id => $name ) {
			$base[ $id ] = array(
				'id' => $id, 'name' => $name, 'aliases' => array( $name ),
				'ambiguous' => true, 'active' => true,
			);
		}

		if ( ! function_exists( 'apply_filters' ) ) {
			return $base;
		}

		$filtered = apply_filters( 'sp_brand_dictionary', $base );
		if ( ! is_array( $filtered ) ) {
			return $base;
		}

		$clean = array();
		foreach ( $filtered as $key => $entry ) {
			if ( ! is_string( $key ) || ! preg_match( '/^[a-z0-9_]+$/', $key ) || ! is_array( $entry ) ) {
				continue;
			}
			$name = isset( $entry['name'] ) && is_string( $entry['name'] ) ? trim( $entry['name'] ) : '';
			if ( '' === $name ) {
				continue;
			}
			$aliases = array();
			if ( isset( $entry['aliases'] ) && is_array( $entry['aliases'] ) ) {
				foreach ( $entry['aliases'] as $alias ) {
					if ( is_string( $alias ) && '' !== trim( $alias ) ) {
						$aliases[] = trim( $alias );
					}
				}
			}
			if ( empty( $aliases ) ) {
				$aliases[] = $name;
			}
			$clean[ $key ] = array(
				'id'        => $key,
				'name'      => $name,
				'aliases'   => $aliases,
				'ambiguous' => ! empty( $entry['ambiguous'] ),
				'active'    => array_key_exists( 'active', $entry ) ? (bool) $entry['active'] : true,
			);
		}

		return $clean;
	}
}

if ( ! function_exists( 'sp_brand_normalize_name' ) ) {
	/**
	 * یکسان‌سازی متن فارسی، عربی و انگلیسی برای تطبیق پایدار نام برند.
	 *
	 * @param mixed $name متن ورودی.
	 * @return string متن یکسان‌سازی‌شده یا رشته خالی برای ورودی نامعتبر.
	 */
	function sp_brand_normalize_name( $name ) {
		if ( ! is_string( $name ) || '' === $name ) {
			return '';
		}

		$s = $name;

		// محافظت در برابر بایت‌های نامعتبر UTF-8 تا توابع PCRE هشدار یا خروجی تهی ندهند.
		if ( 1 !== preg_match( '//u', $s ) ) {
			return '';
		}

		// تبدیل فرم‌های نمایشی یونیکد (مانند حروف عربی Presentation و لاتین تمام‌عرض) در صورت وجود ext-intl.
		if ( class_exists( 'Normalizer', false ) ) {
			$norm = \Normalizer::normalize( $s, \Normalizer::FORM_KC );
			if ( is_string( $norm ) && '' !== $norm ) {
				$s = $norm;
			}
		}

		// حذف کاراکترهای نامرئی جهت‌دهی، اتصال مجازی، کشیده (ـ) و BOM؛ تبدیل نیم‌فاصله به فاصله.
		$s = strtr(
			$s,
			array(
				"\u{0627}\u{0653}" => 'آ',
				"\u{200c}"         => ' ',
				"\u{200d}"         => '',
				"\u{200e}"         => '',
				"\u{200f}"         => '',
				"\u{202a}"         => '',
				"\u{202b}"         => '',
				"\u{202c}"         => '',
				"\u{202d}"         => '',
				"\u{202e}"         => '',
				"\u{2066}"         => '',
				"\u{2067}"         => '',
				"\u{2068}"         => '',
				"\u{2069}"         => '',
				"\u{feff}"         => '',
				"\u{00ad}"         => '',
				"\u{0640}"         => '',
				"\u{00a0}"         => ' ',
				"\u{202f}"         => ' ',
			)
		);

		// یکسان‌سازی حروف عربی/فارسی و ارقام فارسی/عربی به انگلیسی.
		$s = strtr(
			$s,
			array(
				'۰' => '0',
				'۱' => '1',
				'۲' => '2',
				'۳' => '3',
				'۴' => '4',
				'۵' => '5',
				'۶' => '6',
				'۷' => '7',
				'۸' => '8',
				'۹' => '9',
				'٠' => '0',
				'١' => '1',
				'٢' => '2',
				'٣' => '3',
				'٤' => '4',
				'٥' => '5',
				'٦' => '6',
				'٧' => '7',
				'٨' => '8',
				'٩' => '9',
				'ك' => 'ک',
				'ڪ' => 'ک',
				'ګ' => 'ک',
				'ي' => 'ی',
				'ى' => 'ی',
				'ے' => 'ی',
				'ۍ' => 'ی',
				'ې' => 'ی',
				'ة' => 'ه',
				'ۀ' => 'ه',
				'ھ' => 'ه',
				'ؤ' => 'و',
				'أ' => 'ا',
				'إ' => 'ا',
				'ٱ' => 'ا',
			)
		);

		// حذف اعراب، تنوین، تشدید و همزه بالای حروف.
		$stripped = preg_replace( '/[\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06ED}]+/u', '', $s );
		if ( is_string( $stripped ) ) {
			$s = $stripped;
		}

		// کوچک‌سازی حروف انگلیسی و لاتین.
		$s = function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );

		// جایگزینی علائم نگارشی و نمادهای اضافی با فاصله تا مرز واژه‌ها حفظ شود.
		$depunct = preg_replace( '/[^\p{L}\p{N}\s]+/u', ' ', $s );
		if ( is_string( $depunct ) ) {
			$s = $depunct;
		}

		// ادغام فاصله‌های تکراری.
		$collapsed = preg_replace( '/\s+/u', ' ', $s );
		if ( is_string( $collapsed ) ) {
			$s = $collapsed;
		}

		return trim( $s );
	}
}

if ( ! function_exists( 'sp_brand_compiled_index' ) ) {
	/**
	 * ساخت و کش درون‌حافظه‌ای نمایه جست‌وجوی سریع برندها و الگوهای مرزی عنوان.
	 *
	 * در صورت تغییر نداشتن فرهنگ برندها، کامپایل الگوها فقط یک بار در هر درخواست انجام می‌شود.
	 *
	 * @return array{
	 *     by_id: array<string, array<string, mixed>>,
	 *     alias_map: array<string, string|null>,
	 *     fast_regex: string,
	 *     brand_regexes: array<string, string>
	 * }
	 */
	function sp_brand_compiled_index() {
		static $cached_hash  = null;
		static $cached_index = null;

		$can_skip   = ! function_exists( 'has_filter' ) || ! has_filter( 'sp_brand_dictionary' );

		if ( $can_skip && null !== $cached_index && 'base' === $cached_hash ) {
			return $cached_index;
		}

		$dictionary = sp_brand_dictionary();
		$current_hash = $can_skip ? 'base' : md5( serialize( $dictionary ) );
		if ( null !== $cached_index && $current_hash === $cached_hash ) {
			return $cached_index;
		}

		$by_id         = array();
		$alias_map     = array();
		$all_escaped   = array();
		$brand_regexes = array();

		foreach ( $dictionary as $brand_id => $entry ) {
			if ( empty( $entry['active'] ) ) {
				continue;
			}

			$by_id[ $brand_id ] = $entry;
			$raw_candidates     = array_merge( array( $entry['name'], $brand_id ), $entry['aliases'] );
			$norm_aliases       = array();

			foreach ( $raw_candidates as $candidate ) {
				if ( $candidate === $brand_id && false !== strpos( $brand_id, '_' ) ) {
					$alias_map[ $brand_id ] = $brand_id;
					continue;
				}

				$norm = sp_brand_normalize_name( $candidate );
				if ( '' === $norm ) {
					continue;
				}

				// نام مشترک بین دو شناسه نباید با ترتیب ثبت تعیین شود.
				$alias_map[ $norm ] = array_key_exists( $norm, $alias_map ) && $alias_map[ $norm ] !== $brand_id
					? null : $brand_id;
				$norm_aliases[ $norm ] = true;
			}

			if ( ! empty( $norm_aliases ) && ! in_array( $brand_id, array( 'dk_fresh', 'roozaneh', 'azarbaijan', 'raftari' ), true ) ) {
				$brand_terms = array_keys( $norm_aliases );
				usort(
					$brand_terms,
					function ( $a, $b ) {
						return strlen( $b ) <=> strlen( $a );
					}
				);

				$escaped_terms = array();
				foreach ( $brand_terms as $term ) {
					$esc                  = preg_quote( $term, '~' );
					$escaped_terms[]      = $esc;
					$all_escaped[ $term ] = $esc;
				}

				$brand_regexes[ $brand_id ] = '~(?<![\p{L}\p{N}])(' . implode( '|', $escaped_terms ) . ')(?![\p{L}\p{N}])~u';
			}
		}

		if ( ! empty( $all_escaped ) ) {
			$all_terms = array_keys( $all_escaped );
			usort(
				$all_terms,
				function ( $a, $b ) {
					return strlen( $b ) <=> strlen( $a );
				}
			);
			$ordered_esc = array();
			foreach ( $all_terms as $t ) {
				$ordered_esc[] = $all_escaped[ $t ];
			}
			$fast_regex = '~(?<![\p{L}\p{N}])(?:' . implode( '|', $ordered_esc ) . ')(?![\p{L}\p{N}])~u';
		} else {
			$fast_regex = '';
		}

		$cached_hash  = $current_hash;
		$cached_index = array(
			'by_id'         => $by_id,
			'alias_map'     => $alias_map,
			'fast_regex'    => $fast_regex,
			'brand_regexes' => $brand_regexes,
		);

		return $cached_index;
	}
}

if ( ! function_exists( 'sp_brand_resolve_alias' ) ) {
	/**
	 * تبدیل نام یا نام جایگزین برند به شناسه پایدار brand_id.
	 * برای برندهای ناشناخته هرگز شناسه جعلی تولید نمی‌کند.
	 *
	 * @param mixed $name نام خام برند.
	 * @return string|null شناسه پایدار برند یا null در صورت ناشناخته بودن.
	 */
	function sp_brand_resolve_alias( $name ) {
		if ( ! is_string( $name ) ) {
			return null;
		}

		$trimmed = trim( $name );
		if ( '' === $trimmed ) {
			return null;
		}

		$index = sp_brand_compiled_index();

		$lower_ascii = strtolower( $trimmed );
		if ( isset( $index['by_id'][ $lower_ascii ] ) && isset( $index['alias_map'][ $lower_ascii ] ) ) {
			return $lower_ascii;
		}

		$norm = sp_brand_normalize_name( $trimmed );
		if ( '' === $norm ) {
			return null;
		}

		return $index['alias_map'][ $norm ] ?? null;
	}
}

if ( ! function_exists( 'sp_brand_is_generic_placeholder' ) ) {
	/**
	 * تشخیص مقادیر عمومی و فاقد برند در داده‌های فروشگاهی (مانند «متفرقه» یا «بدون برند»).
	 *
	 * @param string $raw_brand مقدار خام فیلد برند.
	 * @return bool
	 */
	function sp_brand_is_generic_placeholder( $raw_brand ) {
		static $placeholders = array(
			'متفرقه'        => true,
			'سایر'          => true,
			'سایر برندها'   => true,
			'بدون برند'     => true,
			'فاقد برند'     => true,
			'بی نام'        => true,
			'نامشخص'        => true,
			'ناشناخته'      => true,
			'عمومی'         => true,
			'فله'           => true,
			'باز'           => true,
			'miscellaneous' => true,
			'misc'          => true,
			'other'         => true,
			'others'        => true,
			'other brands'  => true,
			'no brand'      => true,
			'nobrand'       => true,
			'unbranded'     => true,
			'generic'       => true,
			'unknown'       => true,
			'none'          => true,
			'null'          => true,
			'na'            => true,
			'n a'           => true,
		);

		$norm = sp_brand_normalize_name( $raw_brand );
		return '' === $norm || isset( $placeholders[ $norm ] );
	}
}

if ( ! function_exists( 'sp_brand_parse_structured_value' ) ) {
	/**
	 * تحلیل مقدار فیلد ساختاریافته برند (شامل مقادیر دوزبانه مانند «کاله - Kalleh» یا مقادیر متناقض).
	 *
	 * @param string $raw_value مقدار خام فیلد برند.
	 * @return array{status: string, brand_id: string|null}
	 */
	function sp_brand_parse_structured_value( $raw_value ) {
		if ( sp_brand_is_generic_placeholder( $raw_value ) ) {
			return array(
				'status'   => 'placeholder',
				'brand_id' => null,
			);
		}

		$direct = sp_brand_resolve_alias( $raw_value );
		if ( null !== $direct ) {
			return array(
				'status'   => 'resolved',
				'brand_id' => $direct,
			);
		}

		// بررسی حالت‌های ترکیبی با جداکننده صریح (مانند «کاله (Kalleh)» یا تضاد «کاله / میهن»).
		if ( preg_match( '/[\-\/|()،,]+/u', $raw_value ) ) {
			$parts = preg_split( '/[\-\/|()،,]+/u', $raw_value );
			if ( is_array( $parts ) ) {
				$non_empty_count = 0;
				$resolved_parts  = 0;
				$found_ids       = array();

				foreach ( $parts as $part ) {
					$part_norm = sp_brand_normalize_name( $part );
					if ( '' === $part_norm ) {
						continue;
					}
					$non_empty_count++;
					$part_id = sp_brand_resolve_alias( $part );
					if ( null !== $part_id ) {
						$resolved_parts++;
						$found_ids[ $part_id ] = true;
					}
				}

				if ( count( $found_ids ) > 1 ) {
					return array(
						'status'   => 'conflict',
						'brand_id' => null,
					);
				}

				if ( 1 === count( $found_ids ) && $non_empty_count > 0 && $resolved_parts === $non_empty_count ) {
					return array(
						'status'   => 'resolved',
						'brand_id' => (string) array_key_first( $found_ids ),
					);
				}
			}
		}

		return array(
			'status'   => 'unknown',
			'brand_id' => null,
		);
	}
}

if ( ! function_exists( 'sp_brand_is_excluded_title_context' ) ) {
	/**
	 * فیلتر بافت زبانی برای جلوگیری از تشخیص اشتباه صفات، ترکیبات وصفی و نام‌های جغرافیایی به عنوان برند.
	 *
	 * @param string $brand_id      شناسه برند کاندید.
	 * @param string $norm_title    عنوان یکسان‌سازی‌شده محصول.
	 * @param string $matched_alias نام جایگزین تطبیق‌یافته.
	 * @param int    $byte_offset   موقعیت بایتی شروع تطبیق در $norm_title.
	 * @return bool true اگر تطبیق در بافت غیربرند رخ داده و باید نادیده گرفته شود.
	 */
	function sp_brand_is_excluded_title_context( $brand_id, $norm_title, $matched_alias, $byte_offset ) {
		$before = trim( substr( $norm_title, 0, $byte_offset ) );
		$after  = trim( substr( $norm_title, $byte_offset + strlen( $matched_alias ) ) );

		// واژه‌هایی که نشان می‌دهند عبارت بعدی طرح یا شباهت است نه برند واقعی محصول.
		if ( '' !== $before && preg_match( '/(?:^|\s)(?:طرح|مشابه|مدل|سبک|بدل|شبیه)$/u', $before ) ) {
			return true;
		}

		switch ( $brand_id ) {
			case 'pak':
				if ( '' !== $after && preg_match( '/^(?:شده|کرده|نشده|کن|کننده|سازی|پاکیزه)(?:\s|$)/u', $after ) ) {
					return true;
				}
				if ( '' !== $after && preg_match( '/^و\s+(?:سالم|تازه|تمیز|طبیعی|خالص|بهداشتی|ارگانیک|مطمئن)(?:\s|$)/u', $after ) ) {
					return true;
				}
				if ( '' !== $before && preg_match( '/(?:^|\s)(?:تمیز\s+و|سالم\s+و|تازه\s+و|کاملا|صددرصد|100|tetra)$/u', $before ) ) {
					return true;
				}
				break;

			case 'tabiat':
				if ( '' !== $before && preg_match( '/(?:^|\s)(?:دل|دامان|طعم|عطر|رایحه|حس|طراوت|رنگ|سالم|دوستدار|حامی|محافظ|سازگار\s+با|برگرفته\s+از|الهام\s+از|از|به|در)$/u', $before ) ) {
					return true;
				}
				if ( '' !== $after && preg_match( '/^(?:گردی|دوست)(?:\s|$)/u', $after ) ) {
					return true;
				}
				break;

			case 'golha':
				if ( '' !== $before && preg_match( '/(?:^|\s)(?:شهد|عطر|رایحه|عصاره|دمنوش|بوی|دسته|باغ|چند\s+گیاه\s+و|چهل\s+گیاه\s+و|گیاهان\s+و)$/u', $before ) ) {
					return true;
				}
				if ( '' !== $before && preg_match( '/(?:گیاه|عسل|شهد|گل|عطر).*\s+و$/u', $before ) ) {
					return true;
				}
				break;

			case 'ghoncheh':
				if ( '' !== $after && preg_match( '/^(?:گل|رز|محمدی|خشک|تازه|بهار|نارنج|چای)(?:\s|$)/u', $after ) ) {
					return true;
				}
				if ( '' === $before && 'غنچه' === $matched_alias && ! preg_match( '/^روغن(?:\s|$)/u', $after ) ) {
					return true;
				}
				break;

			case 'golestan':
				if ( '' !== $before && preg_match( '/(?:^|\s)(?:استان|کشت|شالیزار|شالیزارهای|منطقه|دشت|جنگل)$/u', $before ) ) {
					return true;
				}
				break;

			case 'haraz':
				if ( '' !== $before && preg_match( '/(?:^|\s)(?:جاده|منطقه|کوهپایه|رودخانه|دره)$/u', $before ) ) {
					return true;
				}
				break;

			case 'choopan':
				if ( '' !== $before && preg_match( '/(?:^|\s)سالاد$/u', $before ) ) {
					return true;
				}
				break;

			case 'mihan':
				if ( '' !== $before && preg_match( '/(?:^|\s)(?:ساخت|تولید)$/u', $before ) ) {
					return true;
				}
				break;
		}

		return false;
	}
}

if ( ! function_exists( 'sp_brand_capture_raw_from_title' ) ) {
	/**
	 * استخراج املای خام برند از عنوان اصلی محصول (مانند حفظ حروف بزرگ انگلیسی یا کاف عربی).
	 *
	 * @param string $raw_title     عنوان اصلی محصول.
	 * @param string $matched_alias نام جایگزین یکسان‌سازی‌شده.
	 * @return string
	 */
	function sp_brand_capture_raw_from_title( $raw_title, $matched_alias ) {
		if ( 1 !== preg_match( '//u', $raw_title ) ) {
			return $matched_alias;
		}

		$chars   = preg_split( '//u', $matched_alias, -1, PREG_SPLIT_NO_EMPTY );
		$pattern = '';

		if ( is_array( $chars ) ) {
			$filler = '[\x{0640}\x{064B}-\x{065F}\x{0670}\x{200d}\x{200e}\x{200f}]*';
			foreach ( $chars as $idx => $ch ) {
				if ( ' ' === $ch ) {
					$pattern .= '[\s\x{200c}\-_]+';
					continue;
				}
				if ( 'ک' === $ch ) {
					$piece = '[کكڪګ]';
				} elseif ( 'ی' === $ch ) {
					$piece = '[یيىےۍې]';
				} elseif ( 'ه' === $ch ) {
					$piece = '[هةۀھ]';
				} elseif ( 'ا' === $ch ) {
					$piece = '[اأإٱ]';
				} elseif ( 'و' === $ch ) {
					$piece = '[وؤ]';
				} else {
					$piece = preg_quote( $ch, '~' );
				}

				$pattern .= ( $idx > 0 ? $filler : '' ) . $piece;
			}
		}

		if ( '' !== $pattern ) {
			$regex = '~(?<![\p{L}\p{N}])(' . $pattern . ')(?![\p{L}\p{N}])~iu';
			if ( 1 === preg_match( $regex, $raw_title, $m ) && isset( $m[1] ) && '' !== trim( $m[1] ) ) {
				return trim( $m[1] );
			}
		}

		return $matched_alias;
	}
}

if ( ! function_exists( 'sp_brand_scan_title' ) ) {
	/**
	 * استخراج محافظه‌کارانه برندهای معتبر از یک عنوان محصول با رعایت مرز کامل واژه‌ها و فیلتر بافت.
	 *
	 * @param string               $raw_title عنوان اصلی محصول.
	 * @param array<string, mixed> $index     نمایه کامپایل‌شده فرهنگ برندها.
	 * @return array{matches: array<string, string>, has_context: bool}
	 */
	function sp_brand_scan_title( $raw_title, $index ) {
		$empty = array(
			'matches'     => array(),
			'has_context' => false,
		);

		if ( '' === $index['fast_regex'] ) {
			return $empty;
		}

		$norm_title = sp_brand_normalize_name( $raw_title );
		if ( '' === $norm_title || 1 !== preg_match( $index['fast_regex'], $norm_title ) ) {
			return $empty;
		}

		$spans = array();
		foreach ( $index['brand_regexes'] as $brand_id => $regex ) {
			$count = preg_match_all( $regex, $norm_title, $found, PREG_OFFSET_CAPTURE );
			if ( ! $count || empty( $found[1] ) ) {
				continue;
			}

			foreach ( $found[1] as $hit ) {
				$alias  = $hit[0];
				$offset = (int) $hit[1];

				if ( sp_brand_is_excluded_title_context( $brand_id, $norm_title, $alias, $offset ) ) {
					continue;
				}

				$spans[] = array(
					'brand_id' => $brand_id,
					'alias'    => $alias,
					'start'    => $offset,
					'end'      => $offset + strlen( $alias ),
				);
			}
		}

		if ( empty( $spans ) ) {
			return $empty;
		}

		// حذف بازه‌های کوتاه‌تری که کاملاً درون یک نام برند چندکلمه‌ای بلندتر قرار گرفته‌اند.
		$kept = array();
		foreach ( $spans as $i => $span ) {
			$subsumed = false;
			foreach ( $spans as $j => $other ) {
				if ( $i === $j ) {
					continue;
				}
				$other_longer = ( $other['end'] - $other['start'] ) > ( $span['end'] - $span['start'] );
				if ( $other_longer && $span['start'] >= $other['start'] && $span['end'] <= $other['end'] ) {
					$subsumed = true;
					break;
				}
			}
			if ( ! $subsumed ) {
				$kept[] = $span;
			}
		}

		$matches = array();
		foreach ( $kept as $span ) {
			$bid = $span['brand_id'];
			if ( ! isset( $matches[ $bid ] ) ) {
				$matches[ $bid ] = sp_brand_capture_raw_from_title( $raw_title, $span['alias'] );
			}
		}

		// بررسی وجود متن واقعی محصول علاوه بر نام برند تا عناوین تک‌کلمه‌ای ناقص به بازبینی مدیر بروند.
		$has_context = false;
		if ( 1 === count( $matches ) ) {
			$first_span = $kept[0];
			$remainder  = trim(
				substr( $norm_title, 0, $first_span['start'] ) . ' ' . substr( $norm_title, $first_span['end'] )
			);
			$has_context = 1 === preg_match( '/[\p{L}]{2,}/u', $remainder );
		}

		return array(
			'matches'     => $matches,
			'has_context' => $has_context,
		);
	}
}

if ( ! function_exists( 'sp_brand_format_result' ) ) {
	/**
	 * ساخت آرایه خروجی استاندارد مطابق قرارداد ماژول.
	 *
	 * @param string|null $brand_id     شناسه پایدار برند.
	 * @param string|null $brand_name   نام نمایشی فارسی برند.
	 * @param string|null $raw_brand    مقدار خام مشاهده‌شده.
	 * @param string      $source       شناسه منبع داده.
	 * @param string      $method       روش استخراج (structured|title|unknown|conflict).
	 * @param string      $confidence   سطح اطمینان (high|medium|low).
	 * @param bool        $needs_review نیاز به بررسی مدیر.
	 * @return array{
	 *     brand_id: string|null,
	 *     brand_name: string|null,
	 *     raw_brand: string|null,
	 *     source: string,
	 *     method: string,
	 *     confidence: string,
	 *     needs_review: bool
	 * }
	 */
	function sp_brand_format_result( $brand_id, $brand_name, $raw_brand, $source, $method, $confidence, $needs_review ) {
		return array(
			'brand_id'     => $brand_id,
			'brand_name'   => $brand_name,
			'raw_brand'    => $raw_brand,
			'source'       => $source,
			'method'       => $method,
			'confidence'   => $confidence,
			'needs_review' => (bool) $needs_review,
		);
	}
}

if ( ! function_exists( 'sp_brand_extract' ) ) {
	/**
	 * استخراج، تشخیص و یکسان‌سازی برند یک محصول فروشگاهی.
	 *
	 * اولویت با اطلاعات ساختاریافته محصول ($product['data_layer']['brand'] و مسیرهای معادل) است.
	 * در صورت نبود داده ساختاریافته، با رویکرد محافظه‌کارانه از عنوان محصول و فرهنگ برندها استفاده می‌شود.
	 *
	 * @param mixed $product داده محصول فروشگاهی (بدون هیچ‌گونه تغییر در ورودی).
	 * @param mixed $source  نام منبع فروشگاهی (پیش‌فرض: digikala_fresh).
	 * @return array{
	 *     brand_id: string|null,
	 *     brand_name: string|null,
	 *     raw_brand: string|null,
	 *     source: string,
	 *     method: string,
	 *     confidence: string,
	 *     needs_review: bool
	 * }
	 */
	function sp_brand_extract( $product, $source = 'digikala_fresh' ) {
		$clean_source = ( is_string( $source ) && '' !== trim( $source ) ) ? trim( $source ) : 'digikala_fresh';

		if ( ! is_array( $product ) || empty( $product ) ) {
			return sp_brand_format_result( null, null, null, $clean_source, 'unknown', 'low', true );
		}

		$index = sp_brand_compiled_index();
		$by_id = $index['by_id'];

		// ۱. جمع‌آوری نام‌های برند از فیلدهای ساختاریافته به ترتیب اولویت (ابتدا data_layer.brand).
		$structured_raws = array();

		if ( isset( $product['data_layer'] ) && is_array( $product['data_layer'] ) && isset( $product['data_layer']['brand'] ) && is_string( $product['data_layer']['brand'] ) ) {
			$val = trim( $product['data_layer']['brand'] );
			if ( '' !== $val ) {
				$structured_raws[] = $val;
			}
		}

		if ( isset( $product['brand'] ) ) {
			if ( is_string( $product['brand'] ) ) {
				$val = trim( $product['brand'] );
				if ( '' !== $val ) {
					$structured_raws[] = $val;
				}
			} elseif ( is_array( $product['brand'] ) ) {
				foreach ( array( 'title_fa', 'name', 'title', 'title_en' ) as $subkey ) {
					if ( isset( $product['brand'][ $subkey ] ) && is_string( $product['brand'][ $subkey ] ) ) {
						$val = trim( $product['brand'][ $subkey ] );
						if ( '' !== $val ) {
							$structured_raws[] = $val;
						}
					}
				}
			}
		}

		if ( isset( $product['brand_name'] ) && is_string( $product['brand_name'] ) ) {
			$val = trim( $product['brand_name'] );
			if ( '' !== $val ) {
				$structured_raws[] = $val;
			}
		}

		$primary_raw             = ! empty( $structured_raws ) ? $structured_raws[0] : null;
		$primary_status          = null;
		$structured_ids          = array();
		$has_structured_conflict = false;
		$has_unknown_structured  = false;
		$has_generic_placeholder = false;
		$unknown_structured_raw  = null;

		foreach ( $structured_raws as $idx => $s_raw ) {
			if ( strlen( $s_raw ) > 512 || ! preg_match( '//u', $s_raw ) ) {
				return sp_brand_format_result( null, null, null, $clean_source, 'unknown', 'low', true );
			}
			$parsed = sp_brand_parse_structured_value( $s_raw );
			if ( 'dk_fresh' === $parsed['brand_id'] && 'digikala_fresh' !== $clean_source ) {
				$parsed['status'] = 'unknown';
			}
			if ( 0 === $idx ) {
				$primary_status = $parsed['status'];
			}

			if ( 'conflict' === $parsed['status'] ) {
				$has_structured_conflict = true;
			} elseif ( 'resolved' === $parsed['status'] && null !== $parsed['brand_id'] ) {
				$structured_ids[ $parsed['brand_id'] ] = true;
			} elseif ( 'placeholder' === $parsed['status'] ) {
				$has_generic_placeholder = true;
			} elseif ( 'unknown' === $parsed['status'] ) {
				$has_unknown_structured = true;
				if ( null === $unknown_structured_raw ) {
					$unknown_structured_raw = $s_raw;
				}
			}
		}

		if ( count( $structured_ids ) > 1 ) {
			$has_structured_conflict = true;
		}

		// تعارض بین نام ناشناخته و شناخته‌شده مستقل از ترتیب فیلدهاست.
		if ( $has_unknown_structured && ! empty( $structured_ids ) ) {
			$has_structured_conflict = true;
		}

		// ۲. بررسی عنوان‌های محصول برای کشف تناقض یا استخراج جایگزین در نبود داده ساختاریافته.
		$titles = array();
		foreach ( array( 'title_fa', 'title', 'name', 'title_en' ) as $t_key ) {
			if ( isset( $product[ $t_key ] ) && is_string( $product[ $t_key ] ) ) {
				$t_val = trim( $product[ $t_key ] );
				if ( '' !== $t_val && ! in_array( $t_val, $titles, true ) ) {
					$titles[] = $t_val;
				}
			}
		}

		$title_matches     = array();
		$title_has_context = false;

		foreach ( $titles as $t_str ) {
			if ( strlen( $t_str ) > 2048 || ! preg_match( '//u', $t_str ) ) {
				return sp_brand_format_result( null, null, null, $clean_source, 'unknown', 'low', true );
			}
			$scan = sp_brand_scan_title( $t_str, $index );
			if ( $scan['has_context'] ) {
				$title_has_context = true;
			}
			foreach ( $scan['matches'] as $bid => $raw_tok ) {
				if ( ! isset( $title_matches[ $bid ] ) ) {
					$title_matches[ $bid ] = $raw_tok;
				}
			}
		}

		// ۳. تصمیم‌گیری نهایی بر پایه شواهد ساختاریافته و عنوان.
		if ( $has_structured_conflict ) {
			return sp_brand_format_result( null, null, $primary_raw, $clean_source, 'conflict', 'low', true );
		}

		if ( 1 === count( $structured_ids ) ) {
			$resolved_id           = (string) array_key_first( $structured_ids );
			$conflicting_title_ids = array_diff( array_keys( $title_matches ), array( $resolved_id ) );

			if ( ! empty( $conflicting_title_ids ) ) {
				return sp_brand_format_result( null, null, $primary_raw, $clean_source, 'conflict', 'low', true );
			}

			// اگر فیلد اول «متفرقه» بود و برند از فیلد ساختاریافته فرعی آمد، نیازمند بررسی مدیر باشد.
			$review_needed = ( 'placeholder' === $primary_status );
			$conf_level    = $review_needed ? 'medium' : 'high';

			return sp_brand_format_result(
				$resolved_id,
				$by_id[ $resolved_id ]['name'],
				$primary_raw,
				$clean_source,
				'structured',
				$conf_level,
				$review_needed
			);
		}

		// فیلد ساختاریافته دارای یک نام برند ناشناخته است (نه خالی و نه «متفرقه»).
		if ( $has_unknown_structured ) {
			$raw_out = $unknown_structured_raw ?? $primary_raw;

			if ( ! empty( $title_matches ) ) {
				return sp_brand_format_result( null, null, $raw_out, $clean_source, 'conflict', 'low', true );
			}

			return sp_brand_format_result( null, null, $raw_out, $clean_source, 'unknown', 'low', true );
		}

		// هیچ برند ساختاریافته معتبری وجود ندارد (فیلد خالی یا مقدار عمومی مانند «متفرقه»).
		$title_brand_count = count( $title_matches );

		if ( 0 === $title_brand_count ) {
			$raw_empty = ( null !== $primary_raw && '' !== sp_brand_normalize_name( $primary_raw ) ) ? $primary_raw : null;
			return sp_brand_format_result( null, null, $raw_empty, $clean_source, 'unknown', 'low', true );
		}

		if ( $title_brand_count > 1 ) {
			$conflict_raw = $primary_raw ?? implode( ' | ', array_values( $title_matches ) );
			return sp_brand_format_result( null, null, $conflict_raw, $clean_source, 'conflict', 'low', true );
		}

		$matched_id   = (string) array_key_first( $title_matches );
		$matched_raw  = $title_matches[ $matched_id ];
		$brand_meta   = $by_id[ $matched_id ];
		$is_ambiguous = ! empty( $brand_meta['ambiguous'] );

		if ( $is_ambiguous || $has_generic_placeholder || ! $title_has_context ) {
			return sp_brand_format_result(
				$matched_id,
				$brand_meta['name'],
				$matched_raw,
				$clean_source,
				'title',
				'low',
				true
			);
		}

		return sp_brand_format_result(
			$matched_id,
			$brand_meta['name'],
			$matched_raw,
			$clean_source,
			'title',
			'medium',
			false
		);
	}
}
