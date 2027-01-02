<?php
/** قیمت خرده‌فروشی دیجی‌کالا. فقط پیشنهادهای پیشخوان را تغییر می‌دهد. */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * عبارت جست‌وجو یا @دسته، الگوی ابتدای نام، واژه‌های نامعتبر.
 * نتایج جست‌وجو ممکن است فقط در یک واژه با ماده مشترک باشند.
 */
function sp_retail_map() {
	$fresh = 'خشک|پودر|سرخ|شده|ترشی|کنسرو|شور|آماده|چیپس|منجمد|پوره|مربا|سس|کمپوت|کبابی|تفت|تنوری|حلقه|زیگزاگی|یخ زده';
	$beans = 'پخته|کنسرو|آماده|مخلوط|جوانه|آرد|پودر|پلو|برشته|سبز';
	$nuts  = 'شور|برشته|طعم|مخلوط|آرد|پودر|کره|روکش|شکلات';
	return array(
		'egg'         => array( '@birds-aggs', 'تخم ?مرغ', 'بلدرچین|اردک|غاز|شترمرغ|محلی|بومی|زینتی|پخته|مایع|پودر|سفیده|زرده|دو زرده|ارگانیک|غنی|امگا' ),
		'milk'        => array( 'شیر', 'شیر', 'شکلات|کاکائو|موز|عسل|قهوه|پودر|نارگیل|بادام|سویا|طعم|قند|خشک|توت|میوه|انبه|خرما|پسته|وانیل|کارامل|پروتئین|پروشیک|لاکتوز|شتر|بز|گاومیش|گوسفند|هدف|رژیمی' ),
		'butter'      => array( '@butter', 'کره', 'گیاهی|مارگارین|بادام|کنجد|پسته|نارگیل|کاکائو|ارده|فندق|گردو|سیر' ),
		'flour'       => array( 'آرد سفید', 'آرد (?:سفید|شیرینی|سه صفر|نول|گندم)', 'سوخاری|برنج|نخود|ذرت|جو|سبوس|سنگک|کیک|کامل|بادام|سویا|مخلوط' ),
		'sugar'       => array( '@sugar', 'شکر', 'قهوه|رژیمی|پودر|طعم|استویا|زرد|سرخ' ),
		'oil'         => array( 'روغن مایع', 'روغن', 'جامد|اسپری|زیتون|کنجد|بذر|کتان|حیوانی|کره|نارگیل|هسته|ماساژ|پوست|مو |بادام|برنج' ),
		'rice'        => array( '@rice', 'برنج(?=.*(?:ایران|طارم|هاشمی|دم ?سیاه|گیلان|فجر|عنبر ?بو|صدری|شمال|علی کاظمی))', 'هند|پاکستان|نیم ?دانه|شکسته|دودی|قهوه|مخلوط|خرد' ),
		'cream'       => array( 'خامه قنادی', 'خامه (?:مخصوص )?قنادی', 'اسپری|پودر' ),
		'freshcream'  => array( '@cream', 'خامه (?:صبحانه|پاستوریزه|ساده)', 'قنادی|عسل|کاکائو|شکلات|توت|طعم|پودر' ),
		'yogurt'      => array( '@yogurt', 'ماست', 'اسفناج|دلال|ذرت|قارچ|موسیر|خیار|بستنی|نوشیدنی|دوغ|خامه|میوه|چکیده|یونانی|طعم|پروتئین|بورانی|گیاهی|بادمجان' ),
		'kashk'       => array( 'کشک', 'کشک', 'خشک|بادمجان|پودر|بادنجان|تنقلات|طعم' ),
		'creamcheese' => array( 'پنیر خامه', 'پنیر خامه ?ای', 'پیتزا|ورقه|طعم|سبزی|گردو' ),
		'mascarpone'  => array( 'ماسکارپونه', '(?:پنیر )?ماسکارپونه', 'پودر' ),
		'cheese'      => array( 'پنیر پیتزا', 'پنیر (?:پیتزا|موزارلا|موتزارلا)', 'ورقه|سس|طعم' ),
		'whitecheese' => array( 'پنیر سفید', 'پنیر سفید', 'طعم|سبزی|گردو|خامه|پیتزا' ),
		'meat'        => array( 'گوشت خورشتی', '(?:گوشت )?خورش[ت]?ی(?=.*گوس)', 'مرغ|استخوان دار|با استخوان' ),
		'mince'       => array( 'چرخکرده', '(?:گوشت )?چرخ ?کرده(?=.*گوس)', 'مرغ|بوقلمون|سویا|کبابی' ),
		'lambbone'    => array( 'گوشت آبگوشتی', '(?:گوشت )?(?:آبگوشتی|گردن گوسفند)', 'مرغ|بدون استخوان' ),
		'chicken'     => array( 'مرغ کامل', 'مرغ (?:کامل|منجمد|تازه)', 'شکم|طعم|مزه|پخته|سوخاری|قطعه|ران|سینه|کباب' ),
		'chickbreast' => array( 'سینه مرغ', 'سینه (?:بدون استخوان )?مرغ', 'کباب|مزه|طعم|پخته|سوخاری|دودی' ),
		'fish'        => array( 'قزل آلا', '(?:ماهی )?قزل ?آلا', 'کنسرو|دودی|پخته|سوخاری|فیله' ),
		'sausage'     => array( 'سوسیس', 'سوسیس', 'خمیر|کنسرو|پیتزا' ),
		'pasta'       => array( 'اسپاگتی', 'اسپاگتی|ماکارونی', 'سس|آماده|طعم|رشته سوپ|سبزی' ),
		'bread'       => array( 'نان لواش', 'نان لواش', 'خشک|چیپس|سوخاری' ),
		'starch'      => array( 'نشاسته ذرت', '(?:پودر )?نشاسته ذرت' ),
		'breadcrumb'  => array( 'پودر سوخاری', 'پودر سوخاری' ),
		'biscuit'     => array( 'ساقه طلایی', 'بیسکوئ?یت .*ساقه ?طلایی', 'کرم|شکلات|روکش|شهد' ),
		'ladyfinger'  => array( 'لیدی فینگر', '(?:بیسکویت )?لیدی ?فینگر' ),
		'splitpea'    => array( 'لپه', 'لپه', $beans ),
		'lentil'      => array( 'عدس', 'عدس', $beans . '|قرمز' ),
		'kidneybean'  => array( 'لوبیا قرمز', 'لوبیا قرمز', $beans ),
		'whitebean'   => array( 'لوبیا سفید', 'لوبیا سفید', $beans ),
		'pintobean'   => array( 'لوبیا چیتی', 'لوبیا چیتی', $beans ),
		'chickpea'    => array( 'نخود', 'نخود', $beans . '|فرنگی|چی|شور' ),
		'mungbean'    => array( 'ماش', 'ماش', $beans ),
		'onion'       => array( '@vegetables', 'پیاز', $fresh ),
		'potato'      => array( '@vegetables', 'سیب ?زمینی', $fresh . '|خلال|نیمه' ),
		'tomato'      => array( '@vegetables', 'گوجه ?فرنگی', $fresh . '|گیلاسی|چری|مینی' ),
		'eggplant'    => array( '@vegetables', 'بادنجان|بادمجان', $fresh ),
		'carrot'      => array( '@vegetables', 'هویج', $fresh ),
		'garlic'      => array( '@vegetables', 'سیر', 'پودر|ترشی|سرخ|شور|سیاه|سس|پرک|گرانول' ),
		'herbs'       => array( '@vegetables', 'سبزی قورمه', $fresh ),
		'herbskuku'   => array( '@vegetables', 'سبزی کوکو', $fresh ),
		'herbspolo'   => array( '@vegetables', 'سبزی پلو(?:یی)?', $fresh ),
		'greenbean'   => array( '@vegetables', 'لوبیا سبز', $fresh ),
		'broadbean'   => array( 'باقالی', 'باقلا|باقالی', 'خشک|پخته|کنسرو|پلو|خوراک' ),
		'peas'        => array( 'نخود فرنگی', 'نخود ?فرنگی', 'خشک|پخته|کنسرو|خوراک|مخلوط' ),
		'bellpepper'  => array( '@vegetables', 'فلفل دلمه(?: ای)?', $fresh ),
		'mushroom'    => array( '@vegetables', 'قارچ', $fresh . '|صدفی|سوخاری|شیتاکه' ),
		'lemon'       => array( 'لیمو ترش', 'لیمو ?ترش', $fresh ),
		'banana'      => array( 'موز', 'موز', $fresh . '|شکلات|بستنی' ),
		'strawberry'  => array( 'توت فرنگی', 'توت ?فرنگی', $fresh . '|شکلات|بستنی' ),
		'pickle'      => array( 'خیارشور', 'خیار ?شور', 'سس|سالاد' ),
		'solidoil'    => array( 'روغن نیمه جامد', 'روغن (?:نیمه ?)?جامد', 'مایع|زیتون|حیوانی' ),
		'margarine'   => array( '@butter', 'کره گیاهی|مارگارین' ),
		'powdersugar' => array( 'پودر قند', 'پودر قند' ),
		'honey'       => array( 'عسل طبیعی', 'عسل', 'موم|شانه|ماسک|شامپو|کرم|صابون|آبنبات|ارده|شیر|سیاه دانه|طعم' ),
		'cocoa'       => array( 'پودر کاکائو', 'پودر کاکائو', 'شیر|نوشیدنی|هات|فوری|کیک|کره|شکلات' ),
		'bakingpowder'=> array( 'بیکینگ پودر', 'بیکینگ پودر|بکینگ پودر' ),
		'bakingsoda'  => array( 'جوش شیرین', 'جوش شیرین', 'اسپری|شوینده|نظافت' ),
		'vanilla'     => array( 'پودر وانیل', '(?:پودر )?وانیل', 'اسانس|مایع|عطر|شمع|بستنی|شکر' ),
		'gelatin'     => array( 'پودر ژلاتین', 'پودر ژلاتین', 'ژله|کلاژن|کپسول' ),
		'yeast'       => array( 'خمیر مایه', 'خمیر ?مایه|مایه خمیر' ),
		'foodcolor'   => array( 'رنگ خوراکی پودری', 'رنگ خوراکی پودری|پودر رنگ خوراکی' ),
		'fondant'     => array( 'فوندانت', '(?:خمیر )?فوندانت', 'قالب|ابزار|کاتر' ),
		'coconut'     => array( 'پودر نارگیل', 'پودر نارگیل', 'روغن|شیر|کره' ),
		'jam'         => array( '@jams-butter', 'مربا|مربای', 'رژیمی|بدون شکر' ),
		'coffee'      => array( 'قهوه فوری', '(?:پودر )?قهوه فوری', 'میکس|شیر|شکر|ساشه|کاپوچینو|هات چاکلت| در ' ),
		'rosewater'   => array( 'گلاب', 'گلاب', 'اسانس|اسپری|تونر|پاک|کرم|ماسک|عطر|شربت' ),
		'vinegar'     => array( 'سرکه سفید', 'سرکه سفید', 'سیب|بالزامیک|انگور قرمز' ),
		'chocolate'   => array( 'شکلات تلخ', 'شکلات (?:تخته ?ای )?تلخ', 'صبحانه|کیک|بیسکویت|کره|سس|ویفر|نوشیدنی|بستنی|طعم|مغز|بار ' ),
		'whitechoc'   => array( 'شکلات سفید', 'شکلات (?:تخته ?ای )?سفید', 'صبحانه|کیک|بیسکویت|سس|ویفر|طعم|مغز' ),
		'walnut'      => array( 'مغز گردو', 'مغز گردو', $nuts ),
		'pistachio'   => array( 'مغز پسته', 'مغز پسته', $nuts ),
		'almond'      => array( 'مغز بادام', 'مغز بادام', $nuts . '|زمینی|هندی|تلخ' ),
		'raisin'      => array( '@raisins', 'کشمش', $nuts ),
		'dates'       => array( 'خرما', 'خرما|خرمای|رطب', 'شیره|حبه|مغز|روکش|پودر|خشک|چیپس|شکلات' ),
		'barberry'    => array( '@barberries', 'زرشک', 'آبگیر|مربا|پودر' ),
		'saffron'     => array( '@saffron', 'زعفران', 'مایع|اسپری|عصاره|چاشنی|پودر|جوشان|مصنوعی|شربت|نبات|عطر' ),
		'spice'       => array( 'ادویه کاری', 'ادویه کاری' ),
		'salt'        => array( '@salt', 'نمک', 'صورتی|دریا|رژیمی|ظرف|سنگ|بدون ید|حمام|ماشین' ),
		'turmeric'    => array( 'زردچوبه', '(?:پودر )?زردچوبه' ),
		'blackpepper' => array( 'فلفل سیاه', '(?:پودر )?فلفل سیاه', 'آسیاب دار|دستگاه' ),
		'cinnamon'    => array( 'دارچین', '(?:پودر )?دارچین', 'چای|عطر|شمع|چوب' ),
		'cardamom'    => array( 'هل سبز', 'هل سبز', 'چای|عطر' ),
		'driedlime'   => array( 'لیمو عمانی', 'لیمو ?عمانی' ),
		'drymint'     => array( 'نعناع خشک', 'نعناع? خشک', 'عرق|اسانس|چای|خمیر' ),
		'drydill'     => array( 'شوید خشک', 'شوید خشک' ),
		'tomatopaste' => array( 'رب گوجه فرنگی', 'رب گوجه ?فرنگی' ),
		'pomegranate' => array( 'رب انار', 'رب انار', 'سس' ),
		'mayo'        => array( 'سس مایونز', 'سس مایونز', 'کم چرب|رژیمی|طعم|وگان|زیرو|چیلی|ژاپنی|کاهش' ),
		'lemonjuice'  => array( 'آبلیمو', 'آب ?لیمو(?: ?ترش|ی)?', 'اسانس|پودر|دستگاه|شربت' ),
	);
}

function sp_src_norm( $s ) {
	$s = strtr( sp_en_digits( $s ), array( 'ي' => 'ی', 'ك' => 'ک', "\u{200c}" => ' ', "\u{200f}" => '', '٫' => '.' ) );
	return trim( preg_replace( '/\s+/u', ' ', $s ) );
}

/** مقدار کل بسته به واحد خرید ماده. وزنِ شانه هرگز جای تعداد تخم‌مرغ را نمی‌گیرد. */
function sp_retail_quantity( $title, $ing ) {
	$t = sp_src_norm( $title );
	$b = sp_units()[ $ing['unit'] ] ?? null;
	if ( ! $b || preg_match( '~[+×*±]|[0-9]\s*(?:تا|الی|/|,|٬|-|x|و)\s*[0-9]|هدیه|رایگان|اشانتیون|به همراه|به اضافه|یک و نیم|نیمه? قیمت~iu', $t ) ) {
		return null;
	}
	$count = preg_match_all( '~(?<![\d.])(\d+)\s*(?:عدد[ی]?|تایی|تایى|تا|برگ[ی]?|pcs?)(?![\p{L}\d])~iu', $t, $numbers );
	if ( $count > 1 || preg_match( '~(?:\d+|دو|سه|چهار)\s*(?:بسته|پک|شانه|کارتن)|\d+\.\d+\s*(?:عدد|تا)|\d+\s*در\s*\d+~u', $t ) ) {
		return null;
	}
	$n = $count ? (int) $numbers[1][0] : 1;
	if ( $n < 1 || $n > 100 || preg_match( '~(?:پک|مجموعه|بسته)\s*\d+(?![\d.])\s*(?:$|[،)])~u', $t ) ) {
		return null;
	}
	if ( 'n' === $b['d'] ) {
		if ( 'تخم‌مرغ' === $ing['name'] && ( $n > 30 || preg_match( '~برگ|کارتن|عمده~u', $t ) ) ) {
			return null;
		}
		return $count ? $n / $b['f'] : null;
	}
	// «۱ لیتر بسته ۴ عددی» روشن است. «۴ عددی، وزن ۱ کیلو» ممکن است وزن کل باشد.
	if ( $count && ( ! preg_match( '~(?:بسته|پک|مجموعه)(?: ی)?\s*\d+\s*(?:عدد|تا)~u', $t ) || preg_match( '~وزن کل|حجم کل|مجموعا|جمعا|وزن مجموع~u', $t ) ) ) {
		return null;
	}
	$re = '~(?<![\p{L}\d.])(\d+(?:\.\d+)?|یک|نیم|ربع)\s*(کیلو ?گرم|کیلو|گرم|میلی ?لیتر|لیتر|سی ?سی|مثقال|میل|kg|gr|g|ml|cc|l)(?:یی|ی)?(?![\p{L}\d])~iu';
	if ( 1 !== preg_match_all( $re, $t, $m ) ) {
		return null;
	}
	$size = array( 'یک' => 1, 'نیم' => 0.5, 'ربع' => 0.25 )[ $m[1][0] ] ?? (float) $m[1][0];
	$unit = strtolower( str_replace( ' ', '', $m[2][0] ) );
	if ( $count && strpos( $t, $numbers[0][0] ) < strpos( $t, $m[0][0] )
		&& ! preg_match( '~هر (?:کدام|عدد|بسته)|\d\s*(?:گرمی|کیلویی|لیتری|میلی ?لیتری)(?!\p{L})~u', $t ) ) {
		return null;
	}
	if ( $size <= 0 ) {
		return null;
	}
	$factor = array( 'کیلوگرم' => 1000, 'کیلو' => 1000, 'kg' => 1000, 'لیتر' => 1000, 'l' => 1000, 'مثقال' => 4.608 );
	$qty    = $size * ( $factor[ $unit ] ?? 1 ) * $n;
	$volume = in_array( $unit, array( 'میلیلیتر', 'لیتر', 'سیسی', 'میل', 'ml', 'cc', 'l' ), true );
	if ( $volume !== ( 'v' === $b['d'] ) ) {
		if ( $ing['d'] <= 0 ) {
			return null;
		}
		$qty = $volume ? $qty * $ing['d'] : $qty / $ing['d'];
	}
	return $qty / $b['f'];
}

/** Reject conflicting explicit package counts for items purchased by number. */
function sp_retail_count_evidence_is_consistent( $product, $ing, $qty ) {
    $units = sp_units();
    $unit = $units[ $ing['unit'] ?? '' ] ?? null;
    if ( ! is_array( $unit ) || 'n' !== ( $unit['d'] ?? null ) ) {
        return true;
    }
    $expected = $qty * $unit['f'];
    $sources = array( $product );
    if ( isset( $product['properties'] ) && is_array( $product['properties'] ) ) {
        $sources[] = $product['properties'];
    }
    foreach ( $sources as $fields ) {
        if ( ! array_key_exists( 'package_count', $fields ) ) {
            continue;
        }
        $raw = $fields['package_count'];
        if ( is_string( $raw ) ) {
            $raw = trim( sp_en_digits( $raw ) );
            if ( 1 !== preg_match( '/\A[0-9]{1,3}\z/D', $raw ) ) {
                return false;
            }
            $count = (int) $raw;
        } elseif ( is_int( $raw ) ) {
            $count = $raw;
        } elseif ( is_float( $raw ) && is_finite( $raw ) && floor( $raw ) === $raw && $raw <= 100 ) {
            $count = (int) $raw;
        } else {
            return false;
        }
        if ( $count < 1 || $count > 100 || (float) $count !== (float) $expected ) {
            return false;
        }
    }
    return true;
}

/** مبلغ‌ها در پاسخ فروشگاه ریال‌اند. قیمت فروش فقط برای تشخیص تخفیف به کار می‌رود. */
function sp_retail_offer( $p, $rule, $ing ) {
	$v = $p['default_variant'] ?? array();
	$r = $v['price'] ?? array();
	if ( 'marketable' !== ( $p['status'] ?? '' ) || 'marketable' !== ( $v['status'] ?? '' )
		|| ! is_int( $p['id'] ?? null ) || $p['id'] <= 0 || ! is_string( $p['title_fa'] ?? null )
		|| ! is_array( $r ) || ! empty( $r['is_locked_for_digiplus'] ) || ( $r['order_limit'] ?? 1 ) < 1
		|| ( $r['min_order_limit'] ?? 1 ) > 1 || ! is_int( $r['selling_price'] ?? null ) || $r['selling_price'] <= 0
		|| ! is_int( $r['rrp_price'] ?? null ) || $r['rrp_price'] < $r['selling_price'] ) {
		return null;
	}
	if ( ( ! empty( $r['discount_percent'] ) || ! empty( $r['is_incredible'] ) || ! empty( $r['is_promotion'] ) )
		&& $r['rrp_price'] === $r['selling_price'] ) {
		return null;
	}
	$category = $p['data_layer']['category'] ?? '';
	if ( ! is_string( $category ) || ! preg_match( '/^\[(FF|DF),/', $category ) ) {
		return null;
	}
	if ( '@vegetables' === $rule[0] && '[FF,صیفی و سبزیجات]' !== $category ) {
		return null;
	}
	$t = sp_src_norm( $p['title_fa'] );
	if ( strlen( $t ) > 450 || ! preg_match( '~^(?:' . $rule[1] . ')(?!\p{L})~u', $t )
		|| ( ! empty( $rule[2] ) && preg_match( '~' . $rule[2] . '~u', $t ) ) ) {
		return null;
	}
	$qty = sp_retail_quantity( $t, $ing );
	if ( ! $qty || ! is_finite( $qty ) || ! sp_retail_count_evidence_is_consistent( $p, $ing, $qty ) ) {
		return null;
	}
	$total = $r['rrp_price'] / 10;
	return array( 'id' => $p['id'], 'title' => $t, 'total' => $total, 'qty' => $qty, 'unit_price' => $total / $qty );
}

function sp_src_median( $values ) {
	sort( $values, SORT_NUMERIC );
	$n = count( $values );
	return ( $values[ intdiv( $n - 1, 2 ) ] + $values[ intdiv( $n, 2 ) ] ) / 2;
}

/** هر کالا یک رأی، صرف‌نظر از اندازه‌ی بسته. گرد کردن فقط در پایان. */
function sp_retail_quote( $key, $products ) {
	$ing  = sp_ingredients()[ $key ] ?? null;
	$rule = sp_retail_map()[ $key ] ?? null;
	if ( ! $ing || ! $rule ) {
		return null;
	}
	$rows = array();
	$seen = array();
	foreach ( $products as $p ) {
		$row = sp_retail_offer( $p, $rule, $ing );
		if ( ! $row || isset( $seen[ $row['title'] ] ) || isset( $rows[ $row['id'] ] ) ) {
			continue;
		}
		$seen[ $row['title'] ] = true;
		$rows[ $row['id'] ]   = $row;
	}
	if ( ! $rows ) {
		return null;
	}
	$all = array_column( $rows, 'unit_price' );
	if ( 2 === count( $all ) && max( $all ) > 2 * min( $all ) ) {
		return null;
	}
	$m = sp_src_median( $all );
	$rows = array_values( array_filter( $rows, function ( $row ) use ( $m ) {
		return $row['unit_price'] >= $m / 2 && $row['unit_price'] <= $m * 2;
	} ) );
	if ( ! $rows ) {
		return null;
	}
	$vals = array_column( $rows, 'unit_price' );
	// دو گروه ناسازگار، بدون شواهد کافی برای انتخاب یکی.
	if ( 2 === count( $vals ) && max( $vals ) > 2 * min( $vals ) ) {
		return null;
	}
	$price = round( sp_src_median( $vals ) );
	$warn  = count( $rows ) < 3 ? 'نمونه کم' : ( max( $vals ) > 2 * min( $vals ) ? 'اختلاف زیاد قیمت‌ها' : '' );
	return $price > 0 ? array(
		'p' => $price, 'src' => 'digikala_fresh', 'samples' => $rows,
		'review' => (bool) $warn,
		'note' => ( $warn ? $warn . '، بررسی جداگانه · ' : '' ) . 'میانهٔ قیمت عادی ' . count( $rows ) . ' کالا',
	) : null;
}

/** نشانی فقط از فهرست ثابت مواد ساخته می‌شود. هیچ داده‌ای از کاربران ارسال نمی‌شود. */
function sp_retail_products( $query ) {
	$path = '@' === $query[0] ? 'categories/' . rawurlencode( substr( $query, 1 ) ) . '/search/' : 'search/?q=' . rawurlencode( $query );
	$url  = 'https://api.digikala.com/fresh/v1/' . $path;
	$res = wp_remote_get( $url, array(
		'timeout' => 8, 'redirection' => 0, 'limit_response_size' => 1500000,
		'user-agent' => 'SoodpazPriceBot/2.0 (+https://soodpaz.com)',
		'headers' => array( 'Accept' => 'application/json', 'Accept-Language' => 'fa-IR' ),
	) );
	if ( is_wp_error( $res ) ) {
		return new WP_Error( 'network', 'خطای ارتباط با فروشگاه' );
	}
	$status = (int) wp_remote_retrieve_response_code( $res );
	if ( 200 !== $status ) {
		return new WP_Error( 'http_' . $status, 'پاسخ فروشگاه ' . $status );
	}
	$body = wp_remote_retrieve_body( $res );
	$json = json_decode( $body, true );
	$products = $json['data']['products'] ?? null;
	if ( strlen( $body ) > 1500000 || 200 !== ( $json['status'] ?? null ) || ! is_array( $products ) || ! array_is_list( $products ) || count( $products ) > 250 ) {
		return new WP_Error( 'format', 'ساختار پاسخ فروشگاه قابل خواندن نیست' );
	}
	return $products;
}

require_once __DIR__ . '/price-retail-engine.php';

/** One explicit job; no requests when the A2 release gate is closed. */
function sp_fetch_prices() {
	if ( ! sp_retail_engine_enabled() || null === sp_retail_reference_policy() ) {
		return;
	}
	$lock = sp_retail_engine_lock();
	if ( ! $lock ) {
		return;
	}
	$started = false;
	try {
		if ( sp_retail_engine_enabled() && ! get_option( 'sp_retail_job' ) ) {
			$started = add_option( 'sp_retail_job', sp_retail_new_job(), '', false );
			if ( $started ) {
				update_option( 'sp_retail_active', 1, false );
			}
		}
	} finally {
		sp_retail_engine_unlock( $lock );
	}
	if ( $started ) {
		sp_retail_batch();
	}
}

/** Finish under the collection mutex; a partial run never replaces proposals.
 * Old rows for missing ingredients remain held, not approvable as fresh data.
 */
function sp_retail_finish( $job ) {
	$stored = get_option( 'sp_retail_job' );
	if ( ! is_array( $stored ) || $stored !== $job ) {
		return false;
	}
	$info = sp_price_info();
	$diagnostics = is_array( $job['diagnostics'] ?? null ) ? $job['diagnostics'] : array();
	$found = is_array( $job['found'] ?? null ) ? $job['found'] : array();
	$errors = is_array( $job['errors'] ?? null ) ? $job['errors'] : array( 'invalid_job' );
	$run_id = $job['run_id'] ?? '';
	$city = $job['city'] ?? null;
	$complete = sp_retail_engine_enabled() && 1 === ( $job['version'] ?? null ) && is_string( $run_id ) && '' !== $run_id
		&& null !== sp_retail_reference_policy() && ( $job['reference_policy'] ?? null ) === sp_retail_reference_policy()
		&& sp_retail_activation_matches( $job ) && sp_retail_scope_matches( $job, sp_retail_engine_city() ) && ! $errors && empty( $job['queue'] )
		&& ( $job['processed'] ?? -1 ) === ( $job['total'] ?? null )
		&& ( $job['total'] ?? null ) === count( array_unique( array_column( sp_retail_map(), 0 ) ) )
		&& ! array_diff_key( sp_retail_map(), $diagnostics ) && ! array_diff_key( $diagnostics, sp_retail_map() );
	$previous = get_option( 'sp_price_proposals', array() );
	$previous = is_array( $previous ) ? $previous : array();
	$next = $previous;
	if ( $complete ) {
		foreach ( $found as $key => $row ) {
			if ( ! isset( $info[ $key ] ) || ! sp_retail_scope_matches( $row, $city ) || $run_id !== ( $row['run_id'] ?? null ) || 'candidate' !== ( $diagnostics[ $key ]['status'] ?? null ) ) {
				$complete = false;
				$errors[] = 'invalid_candidate';
				break;
			}
			$next[ $key ] = $row;
		}
	}
	if ( ! $complete && ! $errors ) {
		$errors[] = 'دریافت کامل و معتبر نبود.';
	}
	$log = array(
		'source' => 'digikala_fresh', 'status' => $complete ? 'complete' : 'incomplete',
		'run_id' => $run_id, 'activation_id' => $job['activation_id'] ?? null, 'city' => $city, 'scope' => $job['scope'] ?? ( is_string( $city ) ? 'city' : null ), 'started' => $job['started'] ?? null,
		'reference_policy' => $job['reference_policy'] ?? null,
		'time' => current_time( 'Y-m-d H:i' ),
		'processed' => $job['processed'] ?? 0, 'total' => $job['total'] ?? 0,
		'summary' => ( $complete ? 'دریافت کامل' : 'دریافت ناقص؛ پیشنهادهای قبلی متوقف شدند' ) . ' · ' . count( $found ) . ' ماده از ' . count( $info ),
		'missing' => array_values( array_diff( array_keys( $info ), array_keys( $found ) ) ),
		'errors' => $errors, 'diagnostics' => $diagnostics,
		'held_previous' => $complete ? count( array_diff_key( $previous, $found ) ) : count( $previous ),
	);
	// The review reader requires both a matching complete log and no job.
	// Write the terminal log FIRST, while the job blocks all approvals. If it
	// fails, no pending proposal has been replaced. If proposals fail to save,
	// downgrade the log before removing the blocking job.
	if ( ! sp_retail_store_option( 'sp_price_fetch_log', $log ) ) {
		return false;
	}
	if ( $complete && ! sp_retail_store_option( 'sp_price_proposals', $next ) ) {
		$log['status'] = 'incomplete';
		$log['errors'][] = 'ذخیره پیشنهادها ناموفق بود.';
		$log['summary'] = 'ذخیره ناموفق؛ پیشنهادهای قبلی متوقف شدند.';
		$log['held_previous'] = count( $previous );
		if ( ! sp_retail_store_option( 'sp_price_fetch_log', $log ) ) {
			return false;
		}
	}
	delete_option( 'sp_retail_job' );
	delete_option( 'sp_retail_active' );
	return ! get_option( 'sp_retail_job' );
}

/** Bounded batches; no network calls in front-end visit handlers. */
function sp_retail_batch() {
	if ( ! sp_retail_engine_enabled() ) {
		return;
	}
	$lock = sp_retail_engine_lock();
	if ( ! $lock ) {
		return;
	}
	try {
		$job = get_option( 'sp_retail_job' );
		if ( ! sp_retail_engine_enabled() || ! is_array( $job ) || ! $job ) {
			return;
		}
		$start = time();
		if ( 1 !== ( $job['version'] ?? null ) || ! sp_retail_activation_matches( $job ) || ! sp_retail_scope_matches( $job, sp_retail_engine_city() )
			|| null === sp_retail_reference_policy() || ( $job['reference_policy'] ?? null ) !== sp_retail_reference_policy()
			|| ( $job['started'] ?? 0 ) < current_datetime()->getTimestamp() - DAY_IN_SECONDS ) {
			$job['errors'][] = 'اجرای قبلی منقضی یا ناسازگار است.';
		}
		for ( $i = 0; $i < 5 && empty( $job['errors'] ) && ! empty( $job['queue'] ) && time() - $start < 12; $i++ ) {
			if ( $i ) {
				usleep( 1100000 );
			}
			$query = array_key_first( $job['queue'] );
			$items = sp_retail_products( $query );
			if ( is_wp_error( $items ) ) {
				$job['errors'][] = $items->get_error_code() . ': ' . $items->get_error_message() . ' (' . $query . ')';
				break; // Stop on any failure, including 403, 429, 307 and malformed response.
			}
			try {
				if ( ! sp_retail_record_query( $job, $query, $items, current_datetime() ) ) {
					$job['errors'][] = 'invalid_response';
				}
			} catch ( Throwable $e ) {
				$job['errors'][] = 'adapter_error (' . $query . ')';
			}
		}
		if ( ! sp_retail_store_option( 'sp_retail_job', $job ) ) {
			return; // Existing job blocks approval; no partial commit.
		}
		if ( ! empty( $job['errors'] ) || empty( $job['queue'] ) ) {
			sp_retail_finish( $job );
		} else {
			wp_schedule_single_event( time() + 10, 'sp_retail_batch' );
		}
	} finally {
		sp_retail_engine_unlock( $lock );
	}
}

add_action( 'init', function () {
	if ( ! sp_retail_engine_enabled() ) {
		return;
	}
	if ( ! get_option( 'sp_retail_installed' ) && wp_schedule_single_event( time() + 5, 'sp_retail_first_run' ) ) {
		add_option( 'sp_retail_installed', 1, '', true );
	}
	if ( ! wp_next_scheduled( 'sp_weekly_prices' ) ) {
		$next = strtotime( 'next saturday 06:30', current_time( 'timestamp' ) ) - (int) ( get_option( 'gmt_offset' ) * HOUR_IN_SECONDS );
		wp_schedule_event( $next, 'weekly', 'sp_weekly_prices' );
	}
	if ( get_option( 'sp_retail_job' ) && ! wp_next_scheduled( 'sp_retail_batch' ) && ! get_option( 'sp_retail_lock' ) ) {
		wp_schedule_single_event( time() + 1, 'sp_retail_batch' );
	}
} );
add_action( 'sp_retail_batch', 'sp_retail_batch' );
add_action( 'sp_weekly_prices', 'sp_fetch_prices' );
add_action( 'sp_retail_first_run', 'sp_fetch_prices' );

add_action( 'admin_post_sp_fetch_prices', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'دسترسی ندارید.' );
	}
	check_admin_referer( 'sp_fetch_prices' );
	if ( ! sp_retail_engine_enabled() ) {
		wp_die( 'دریافت خودکار تا تأیید منبع خرده‌فروشی غیرفعال است.' );
	}
	sp_fetch_prices();
	wp_safe_redirect( admin_url( 'admin.php?page=soodpaz&fetched=1' ) );
	exit;
} );
