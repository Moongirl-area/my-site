<?php
/**
 * سودپز: تنظیمات اصلی پوسته
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SP_VERSION', '0.4.0' );
define( 'SP_DIR', get_template_directory() );
define( 'SP_URI', get_template_directory_uri() );

/* ---------- خطاهای PHP پایین صفحه ---------- */
/**
 * روی این هاست هم zlib.output_compression روشن است و هم display_errors؛
 * نتیجه‌اش Notice های «ob_end_flush(): Failed to send buffer of zlib output compression»
 * بود که پایین هر صفحه به بازدیدکننده نشان داده می‌شد.
 *
 * ۱) نمایش خطا در صفحه خاموش می‌شود (خطاها همچنان در لاگ هاست ثبت می‌شوند).
 * ۲) هندلر پیش‌فرض وردپرس برای بستن بافرهای خروجی با نسخه‌ی بی‌صدا عوض می‌شود،
 *    چون با فشرده‌سازی zlib همیشه این Notice را می‌دهد.
 *
 * توجه: در wp-config.php این سایت WP_DEBUG و WP_DEBUG_DISPLAY روشن‌اند، برای همین
 * شرطِ قبلی («اگر WP_DEBUG خاموش بود خطاها را پنهان کن») عملاً هیچ‌وقت اجرا نمی‌شد و
 * Notice/Deprecated ها بالای صفحه‌های پیشخوان و پایین صفحه‌های سایت دیده می‌شدند.
 * حالا نمایش خطا همیشه خاموش است؛ اگر خواستی موقتاً روی صفحه ببینی، در wp-config.php
 * این خط را اضافه کن:  define( 'SP_SHOW_ERRORS', true );
 */
if ( ! defined( 'SP_SHOW_ERRORS' ) || ! SP_SHOW_ERRORS ) {
	@ini_set( 'display_errors', '0' );
	@ini_set( 'display_startup_errors', '0' );
	@ini_set( 'log_errors', '1' );
}

/**
 * کلید اشکال‌زدایی: اگر مدیر سایت ‎?sp_errors=1‎ را به انتهای آدرس اضافه کند،
 * خطاهای PHP همان یک درخواست روی صفحه نشان داده می‌شوند. برای بقیه هیچ اثری ندارد.
 * (روی template_redirect اجرا می‌شود تا خطاهای داخل قالب‌های صفحه را هم بگیرد.)
 */
function sp_maybe_show_errors() {
	if ( ! isset( $_GET['sp_errors'] ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	@ini_set( 'display_errors', '1' );
	@ini_set( 'display_startup_errors', '1' );
	error_reporting( E_ALL );
}
add_action( 'template_redirect', 'sp_maybe_show_errors', 0 );
add_action( 'admin_init', 'sp_maybe_show_errors', 0 );

remove_action( 'shutdown', 'wp_ob_end_flush_all', 1 );
add_action( 'shutdown', function () {
	$levels = ob_get_level();
	for ( $i = 0; $i < $levels; $i++ ) {
		@ob_end_flush();
	}
}, 1 );

require_once SP_DIR . '/inc/helpers.php';
require_once SP_DIR . '/inc/recipe-data.php';
require_once SP_DIR . '/inc/community-ingredients.php';
require_once SP_DIR . '/inc/prices.php';
require_once SP_DIR . '/inc/price-fetch.php';
require_once SP_DIR . '/inc/account.php';
require_once SP_DIR . '/inc/user-analytics.php';
require_once SP_DIR . '/inc/user-management.php';
require_once SP_DIR . '/inc/dashboard.php';
require_once SP_DIR . '/inc/payments.php';
require_once SP_DIR . '/inc/leads.php';
require_once SP_DIR . '/inc/contact.php';
require_once SP_DIR . '/inc/content.php';
require_once SP_DIR . '/inc/blog.php';
require_once SP_DIR . '/inc/blog-import.php';
require_once SP_DIR . '/inc/blog-seo.php';
require_once SP_DIR . '/inc/content-hub.php';
require_once SP_DIR . '/inc/phase-one.php';
require_once SP_DIR . '/inc/price-review.php';
require_once SP_DIR . '/inc/growth.php';
require_once SP_DIR . '/inc/sales-menu.php';
require_once get_template_directory() . '/inc/admin-overview.php';
require_once SP_DIR . '/inc/admin-updates.php';

/** ثبت بازدید و زمان حضور فعال اعضا؛ مدیران از شمارش کنار گذاشته می‌شوند. */
add_action( 'wp_enqueue_scripts', function () {
	if ( ! is_user_logged_in() || current_user_can( 'manage_options' ) ) {
		return;
	}
	$path = SP_DIR . '/assets/js/user-analytics.js';
	wp_enqueue_script( 'sp-user-analytics', SP_URI . '/assets/js/user-analytics.js', array(), file_exists( $path ) ? filemtime( $path ) : SP_VERSION, true );
	wp_localize_script( 'sp-user-analytics', 'SP_UA', array(
		'endpoint' => esc_url_raw( rest_url( 'soodpaz/v1/analytics' ) ),
		'nonce'    => wp_create_nonce( 'wp_rest' ),
		'page'     => is_page() ? get_post_field( 'post_name', get_queried_object_id() ) : ( is_singular() ? get_post_type() : 'other' ),
	) );
}, 30 );

/** سازگاری با لینک‌های کوتاه قدیمی پنل؛ آدرس استاندارد وردپرس admin.php?page=... است. */
add_action( 'template_redirect', function () {
	if ( is_admin() || empty( $_SERVER['REQUEST_URI'] ) ) {
		return;
	}
	$request_path = untrailingslashit( (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ) );
	$admin_path   = trailingslashit( (string) wp_parse_url( admin_url(), PHP_URL_PATH ) );
	$aliases      = array(
		untrailingslashit( $admin_path . 'sp-community-ingredients' ) => admin_url( 'admin.php?page=sp-community-ingredients' ),
		untrailingslashit( $admin_path . 'soodpaz-usage' )             => admin_url( 'admin.php?page=soodpaz-usage' ),
	);
	if ( ! isset( $aliases[ $request_path ] ) ) {
		return;
	}
	if ( ! is_user_logged_in() ) {
		auth_redirect();
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'دسترسی غیرمجاز.', 'دسترسی غیرمجاز', array( 'response' => 403 ) );
	}
	wp_safe_redirect( $aliases[ $request_path ], 302 );
	exit;
}, 0 );

/* ---------- راه‌اندازی پوسته ---------- */
add_action( 'after_setup_theme', function () {
	add_theme_support( 'title-tag' );
	add_theme_support( 'html5', array( 'search-form', 'gallery', 'caption', 'style', 'script' ) );
	add_theme_support( 'post-thumbnails' );
} );

/* ---------- استایل و اسکریپت ---------- */
add_action( 'wp_enqueue_scripts', function () {
	$css = SP_DIR . '/assets/css/main.css';
	wp_enqueue_style( 'sp-main', SP_URI . '/assets/css/main.css', array(), file_exists( $css ) ? filemtime( $css ) : SP_VERSION );

	if ( is_front_page() ) {
		$mjs = SP_DIR . '/assets/js/motion.js';
		wp_enqueue_script( 'sp-motion', SP_URI . '/assets/js/motion.js', array(), file_exists( $mjs ) ? filemtime( $mjs ) : SP_VERSION, true );
	}

	if ( is_page( 'calculator' ) ) {
		$retail_css = SP_DIR . '/assets/css/retail-choice.css';
		if ( file_exists( $retail_css ) ) {
			wp_enqueue_style( 'sp-retail-choice', SP_URI . '/assets/css/retail-choice.css', array( 'sp-main' ), filemtime( $retail_css ) );
		}
		$js = SP_DIR . '/assets/js/calculator.js';
		wp_enqueue_script( 'sp-calc', SP_URI . '/assets/js/calculator.js', array(), file_exists( $js ) ? filemtime( $js ) : SP_VERSION, true );
		wp_localize_script( 'sp-calc', 'SP_DATA', sp_calculator_data() );
	}

	// اسکریپت‌های اضافه‌ی وردپرس که لازم نداریم (سبک‌تر و بدون منبع خارجی)
	wp_dequeue_style( 'wp-block-library' );
	wp_dequeue_style( 'global-styles' );
	wp_dequeue_style( 'classic-theme-styles' );
}, 20 );

// ایموجی وردپرس از سرور خارجی لود می‌شود؛ در قطعی اینترنت سایت را کند می‌کند.
remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
remove_action( 'wp_print_styles', 'print_emoji_styles' );

/* ---------- ساختن خودکار صفحه‌ها و آموزش‌ها (inc/content.php) ---------- */
add_action( 'after_switch_theme', function () {
	sp_create_pages();
	sp_create_starter_posts();
} );

/**
 * بعد از هر آپلود، کش صفحه‌ها پاک شود تا بازدیدکننده‌ها نسخه‌ی قدیمی نبینند.
 * گیت‌هاب شناسه‌ی آخرین کامیت را در deploy.txt می‌نویسد؛ اولین درخواستی که PHP را اجرا کند
 * (درخواست ‎?sp_deploy=… در پایان آپلود، یا باز کردن پیشخوان) اگر شناسه عوض شده باشد همه‌ی کش‌ها را پاک می‌کند.
 */
function sp_flush_all_caches() {
	// Purge All LSCache also needs to remove the combined/minified CSS and JS assets.
	if ( class_exists( '\LiteSpeed\Purge' ) && is_callable( array( '\LiteSpeed\Purge', 'purge_all' ) ) ) {
		\LiteSpeed\Purge::purge_all( 'Soodpaz theme deployment' );
	} else {
		do_action( 'litespeed_purge_all' );
	}
	if ( function_exists( 'rocket_clean_domain' ) ) { rocket_clean_domain(); }       // WP Rocket
	if ( function_exists( 'w3tc_flush_all' ) ) { w3tc_flush_all(); }                 // W3 Total Cache
	if ( function_exists( 'wp_cache_clear_cache' ) ) { wp_cache_clear_cache(); }     // WP Super Cache
	if ( class_exists( 'WpFastestCache' ) ) { do_action( 'wpfc_clear_all_cache' ); } // WP Fastest Cache
	if ( function_exists( 'sg_cachepress_purge_cache' ) ) { sg_cachepress_purge_cache(); }
	do_action( 'breeze_clear_all_cache' );                                          // Breeze
	do_action( 'cache_enabler_clear_complete_cache' );                              // Cache Enabler
	wp_cache_flush();
}
add_action( 'init', function () {
	$f = SP_DIR . '/deploy.txt';
	if ( ! file_exists( $f ) ) {
		return;
	}
	$stamp = trim( (string) file_get_contents( $f ) );
	if ( '' === $stamp || get_option( 'sp_deploy_stamp' ) === $stamp ) {
		return;
	}
	update_option( 'sp_deploy_stamp', $stamp, false );
	sp_flush_all_caches();
}, 1 );

/**
 * عکس پروفایل مدیرهای سایت (نوار بالای وردپرس، پیشخوان، دیدگاه‌ها) = لوگوی سودپز،
 * به‌جای عکس Gravatar ایمیل‌شان.
 */
add_filter( 'pre_get_avatar_data', function ( $args, $id_or_email ) {
	$user = false;
	if ( is_numeric( $id_or_email ) ) {
		$user = get_user_by( 'id', (int) $id_or_email );
	} elseif ( $id_or_email instanceof WP_User ) {
		$user = $id_or_email;
	} elseif ( $id_or_email instanceof WP_Post ) {
		$user = get_user_by( 'id', (int) $id_or_email->post_author );
	} elseif ( $id_or_email instanceof WP_Comment ) {
		$user = $id_or_email->user_id ? get_user_by( 'id', (int) $id_or_email->user_id ) : false;
	} elseif ( is_string( $id_or_email ) && is_email( $id_or_email ) ) {
		$user = get_user_by( 'email', $id_or_email );
	}
	if ( $user && user_can( $user, 'manage_options' ) ) {
		$args['url']          = SP_URI . '/assets/img/logo/apple-touch-icon.png';
		$args['found_avatar'] = true;
	}
	return $args;
}, 10, 2 );

/* ---------- صفحه‌ی اول: زبان، سئو، آیکون ---------- */

// زبان صفحه فارسی است (وردپرس هنوز روی انگلیسی تنظیم است).
add_filter( 'language_attributes', function () {
	return 'lang="fa-IR"';
} );

// آیکون سایت همیشه لوگوی سودپز (آیکون قدیمی «کافه‌چی» در تنظیمات وردپرس جایگزین می‌شود).
add_filter( 'get_site_icon_url', function ( $url, $size ) {
	if ( $size && $size <= 32 ) {
		return SP_URI . '/assets/img/logo/favicon-32.png';
	}
	if ( $size && $size <= 192 ) {
		return SP_URI . '/assets/img/logo/apple-touch-icon.png';
	}
	return SP_URI . '/assets/img/logo/icon-512.png';
}, 10, 2 );

/**
 * گوگل آنالیتیکس ۴.
 * async است و هیچ‌جا منتظرش نمی‌مانیم؛ اگر googletagmanager باز نشد (قطعی اینترنت
 * بین‌الملل) صفحه هیچ گیری نمی‌کند. بازدید مدیر شمرده نمی‌شود تا آمار مجله تمیز بماند.
 */
define( 'SP_GA4_ID', 'G-WVPL9D0JCT' );

add_action( 'wp_head', function () {
	if ( is_admin() || is_user_logged_in() && current_user_can( 'manage_options' ) ) {
		return;
	}
	$id = SP_GA4_ID;
	if ( ! $id ) {
		return;
	}
	?>
<script async src="https://www.googletagmanager.com/gtag/js?id=<?php echo rawurlencode( $id ); ?>"></script>
<script>
window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}
gtag('js',new Date());gtag('config',<?php echo wp_json_encode( $id ); ?>);
</script>
	<?php
}, 1 );

// توضیح، پیش‌نمایش اشتراک (OG) و داده‌ی ساختاریافته‌ی صفحه‌ی اول.
add_action( 'wp_head', function () {
	if ( ! is_front_page() || sp_seo_plugin_active() ) {
		return;
	}
	$desc = 'ماشین‌حساب قیمت کیک و غذای خانگی: قیمت تمام‌شده و قیمت فروش هر کیک و هر پرس غذا رو با قیمت روز مواد، دستمزد و گاز حساب کن؛ رایگان و بدون ثبت‌نام.';
	$img  = SP_URI . '/assets/img/og-home.jpg';
	echo '<meta name="description" content="' . esc_attr( $desc ) . '">' . "\n";
	$og = array(
		'og:locale'      => 'fa_IR',
		'og:site_name'   => 'سودپز',
		'og:type'        => 'website',
		'og:title'       => 'سودپز | قیمت کیک و غذای خانگیت رو درست حساب کن',
		'og:description' => $desc,
		'og:url'         => home_url( '/' ),
		'og:image'       => $img,
		'og:image:width' => '1200',
		'og:image:height' => '630',
	);
	foreach ( $og as $k => $v ) {
		echo '<meta property="' . esc_attr( $k ) . '" content="' . esc_attr( $v ) . '">' . "\n";
	}
	echo '<meta name="twitter:card" content="summary_large_image">' . "\n";
	$ld = array(
		'@context' => 'https://schema.org',
		'@graph'   => array(
			array(
				'@type' => 'Organization',
				'@id'   => home_url( '/#org' ),
				'name'  => 'سودپز',
				'url'   => home_url( '/' ),
				'logo'  => SP_URI . '/assets/img/logo/icon-512.png',
			),
			array(
				'@type'      => 'WebSite',
				'@id'        => home_url( '/#site' ),
				'name'       => 'سودپز',
				'url'        => home_url( '/' ),
				'inLanguage' => 'fa-IR',
				'publisher'  => array( '@id' => home_url( '/#org' ) ),
			),
			array(
				'@type'               => 'SoftwareApplication',
				'name'                => 'ماشین‌حساب قیمت کیک و غذای خانگی سودپز',
				'applicationCategory' => 'BusinessApplication',
				'operatingSystem'     => 'Web',
				'url'                 => sp_url( 'calculator' ),
				'offers'              => array( '@type' => 'Offer', 'price' => '0', 'priceCurrency' => 'IRR' ),
			),
		),
	);
	echo '<script type="application/ld+json">' . wp_json_encode( $ld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . '</script>' . "\n";
}, 2 );

// توضیح اختصاصی صفحه‌های اصلی؛ اگر افزونه‌ی سئو فعال است، متا را به آن می‌سپاریم.
add_action( 'wp_head', function () {
	if ( is_front_page() || ! is_page() || sp_seo_plugin_active() ) {
		return;
	}
	$descriptions = array(
		'calculator' => 'رایگان و بدون ثبت‌نام، هزینهٔ مواد، دستمزد و بسته‌بندی کیک یا غذای خانگی را حساب کن و قیمت فروش هر کیلو، عدد یا پرس را ببین.',
		'guide'      => 'راهنمای قدم‌به‌قدم سودپز: از انتخاب دستور و وارد کردن قیمت مواد تا محاسبهٔ قیمت فروش، ذخیرهٔ دستورها و پاسخ به سؤال‌های رایج.',
		'pricing'    => 'امکانات رایگان و اشتراک پرو سودپز را مقایسه کن و قیمت و شرایط اشتراک یک‌سالهٔ پرو ویژه را ببین.',
		'faq'        => 'پاسخ سؤال‌های رایج درباره‌ی ماشین‌حساب سودپز، قیمت‌گذاری کیک و غذای خانگی، ذخیره‌ی دستورها و اشتراک پرو.',
		'contact'    => 'برای پرسش، پیشنهاد یا همکاری با سودپز پیام بفرست؛ پیام تو در پیشخوان ثبت می‌شود و پیگیری می‌کنیم.',
		'founders'   => 'پرو ویژه سودپز: یک سال اشتراک پرو با قیمت اختصاصی و ثابت برای ۵۰ عضو اول. قیمت تمدید برای اعضای این پلن ثابت می‌ماند.',
		'privacy'    => 'سیاست حریم خصوصی سودپز: اطلاعات حساب، دستورها، داده‌های استفاده و شیوه‌ی نگهداری و حفاظت از آن‌ها.',
		'terms'      => 'قوانین و شرایط استفاده از سودپز، ماشین‌حساب قیمت‌گذاری، حساب کاربری و اشتراک پرو را بخوان.',
	);
	foreach ( $descriptions as $slug => $description ) {
		if ( is_page( $slug ) ) {
			echo '<meta name="description" content="' . esc_attr( $description ) . '">' . "\n";
			break;
		}
	}
}, 2 );
