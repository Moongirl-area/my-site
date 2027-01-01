<?php
defined( 'ABSPATH' ) || exit;

function sp_sm_live( $slug ) {
	global $wpdb;
	if ( 'off' === sp_sm_config()['mode'] || ! is_string( $slug ) || ! preg_match( '/^[a-z][a-z0-9-]{2,47}$/D', $slug ) ) return null;
	$r = $wpdb->get_row( $wpdb->prepare(
		"SELECT owner,snapshot,indexable FROM {$wpdb->prefix}sp_sales_menus WHERE slug=%s AND active=1 AND blocked=0", $slug
	), ARRAY_A );
	if ( ! $r || ! sp_sm_enabled( $r['owner'] ) ) return null;
	$m = json_decode( $r['snapshot'], true );
	return empty( $m['products'] ) ? null : $m + array( 'indexable'=>(bool) $r['indexable'] );
}
function sp_sm_missing() {
	status_header( 404 );
	header( 'X-Robots-Tag: noindex' );
	header( 'Content-Type: text/html; charset=UTF-8' );
	echo '<!doctype html><html lang="fa" dir="rtl"><meta name="viewport" content="width=device-width"><title>منو در دسترس نیست</title><p>این منو در دسترس نیست.</p></html>';
	exit;
}

// Virtual routes, outside the post API, feeds, search and core sitemaps.
// Handle the actual path before WP canonical/404 guessing; no rewrite flush on deploy.
add_action( 'template_redirect', function () {
	$path = wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH );
	$base = wp_parse_url( sp_sm_url(), PHP_URL_PATH );
	if ( 0 !== strpos( $path.'/', $base ) ) return;
	do_action( 'litespeed_control_set_nocache', 'sales menu' );
	nocache_headers();
	header( 'X-Content-Type-Options: nosniff' );
	header( 'Referrer-Policy: same-origin' );
	if ( 'off' === sp_sm_config()['mode'] || '1' !== get_option( 'sp_sm_schema' ) ) sp_sm_missing();
	$tail = substr( $path, strlen( $base ) );
	if ( preg_match( '~^image/([a-f0-9]{32})\.jpg$~D', $tail, $match ) ) sp_sm_serve_image( $match[1] );
	$slug = rtrim( $tail, '/' );
	$m = $slug ? sp_sm_live( $slug ) : null;
	if ( ! $m && '' !== $slug ) sp_sm_missing();
	$url = sp_sm_url( $slug );
	if ( $path !== wp_parse_url( $url, PHP_URL_PATH ) ) {
		wp_safe_redirect( $url, 301 );
		exit;
	}
	$index = get_option( 'blog_public' ) && ( ! $m || $m['indexable'] );
	$title = $m ? $m['name'].' | منوی فروش' : 'منوی فروش آنلاین رایگان برای قنادها و آشپزهای خانگی';
	$description = $m ? ( $m['bio'] ?: 'محصولات و قیمت‌های '.$m['name'].'، سفارش مستقیم از فروشنده' ) : 'از قیمت‌گذاری با هزینه واقعی تا ساخت منوی آنلاین و یک لینک برای بیوی اینستاگرام با سودپز.';
	$photo = $m ? ( $m['cover'] ?: $m['logo'] ) : '';
	$image = $photo ? sp_sm_image_url( $photo ) : SP_URI.'/assets/img/og-home.jpg';
	status_header( 200 );
	header( 'Content-Type: text/html; charset=UTF-8' );
	header( 'X-Robots-Tag: '. ( $index ? 'index, follow' : 'noindex, follow' ) );
	?>
	<!doctype html><html lang="fa-IR" dir="rtl"><head>
	<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
	<title><?php echo esc_html( $title ); ?></title>
	<meta name="description" content="<?php echo esc_attr( $description ); ?>">
	<meta name="robots" content="<?php echo $index ? 'index,follow' : 'noindex,follow'; ?>">
	<link rel="canonical" href="<?php echo esc_url( $url ); ?>">
	<?php foreach ( array( 'title'=>$title,'description'=>$description,'url'=>$url,'image'=>$image,'type'=>'website','locale'=>'fa_IR','site_name'=>'سودپز' ) as $k=>$v ) : ?>
	<meta property="og:<?php echo esc_attr( $k ); ?>" content="<?php echo esc_attr( $v ); ?>">
	<?php endforeach; ?>
	<link rel="icon" href="<?php echo esc_url( SP_URI.'/assets/img/logo/favicon-32.png' ); ?>">
	<link rel="stylesheet" href="<?php echo esc_url( SP_URI.'/assets/css/sales-menu.css?v='.filemtime( SP_DIR.'/assets/css/sales-menu.css' ) ); ?>">
	</head><body class="sm-page"><main class="sm" data-slug="<?php echo esc_attr( $slug ); ?>" data-api="<?php echo esc_url( rest_url( 'soodpaz/v1/menu-event' ) ); ?>">
	<?php if ( $m ) sp_sm_render( $m ); else sp_sm_landing(); ?>
	</main>
	<?php if ( ! $m && ! current_user_can( 'manage_options' ) ) : ?>
	<div class="sm-consent"></div>
	<script>window.SP_GROWTH=<?php echo wp_json_encode( array( 'url'=>rest_url( 'soodpaz/v1/growth-visit' ),'privacy'=>sp_url( 'privacy' ),'inline'=>true ), JSON_HEX_TAG ); ?>;</script>
	<script src="<?php echo esc_url( SP_URI.'/assets/js/growth.js?v='.filemtime( SP_DIR.'/assets/js/growth.js' ) ); ?>"></script>
	<?php endif; ?>
	<script src="<?php echo esc_url( SP_URI.'/assets/js/sales-public.js?v='.filemtime( SP_DIR.'/assets/js/sales-public.js' ) ); ?>"></script>
	</body></html>
	<?php
	exit;
}, -10 );

function sp_sm_render( $m, $preview = false ) {
	$groups = array();
	foreach ( $m['products'] as $p ) $groups[ $p['category'] ?: 'محصولات' ][] = $p;
	$landing = add_query_arg( 'via','menu', sp_sm_url() );
	$theme = sp_sm_themes()[ sp_sm_theme_key( $m['theme'] ?? null ) ];
	$style = '--sm-ink:'.$theme['ink'].';--sm-wash:'.$theme['wash'].';--sm-accent:'.$theme['accent'];
	$available = count( array_filter( $m['products'], function ( $p ) { return ! empty( $p['available'] ) && ( $p['stock'] ?? null ) !== 0; } ) );
	?>
	<div class="sm-book sm-store<?php echo ! empty( $theme['dark'] ) ? ' sm-dark' : ''; ?>" style="<?php echo esc_attr( $style ); ?>">
		<header>
			<div class="sm-cover">
				<?php if ( $m['cover'] ) : ?><img alt="" fetchpriority="high" src="<?php echo esc_url( sp_sm_image_url( $m['cover'] ) ); ?>"><?php endif; ?>
				<?php if ( ! $preview ) : ?>
				<div class="sm-tools">
					<button data-copy aria-label="کپی لینک منو"><svg viewBox="0 0 24 24"><rect x="8" y="8" width="13" height="13" rx="3"/><path d="M16 5a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2"/></svg></button>
					<button data-share aria-label="اشتراک‌گذاری منو" hidden><svg viewBox="0 0 24 24"><circle cx="5" cy="12" r="3"/><circle cx="18" cy="5" r="3"/><circle cx="18" cy="19" r="3"/><path d="m8 11 7-5M8 13l7 5"/></svg></button>
					<small role="status"></small>
				</div>
				<?php endif; ?>
			</div>
			<div class="sm-profile">
				<div class="sm-logo"><?php if ( $m['logo'] ) : ?><img alt="" src="<?php echo esc_url( sp_sm_image_url( $m['logo'] ) ); ?>"><?php else : echo esc_html( mb_substr( $m['name'], 0, 1 ) ); endif; ?></div>
				<?php if ( $m['city'] ) : ?><span class="sm-city"><svg viewBox="0 0 24 24"><path d="M20 10q0 5-8 12Q4 15 4 10a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg><?php echo esc_html( $m['city'] ); ?></span><?php endif; ?>
				<div class="sm-intro">
					<div><span class="sm-overline">منوی فروش</span><h1><?php echo esc_html( $m['name'] ); ?></h1><p><?php echo esc_html( $m['bio'] ); ?></p></div>
					<div class="sm-contact" aria-label="راه‌های سفارش">
						<?php
						$contacts = sp_sm_public_contacts( $m );
						$links = array(
							'instagram'=>array( 'label'=>'سفارش در اینستاگرام', 'href'=>'https://www.instagram.com/'.rawurlencode( $contacts['instagram'] ).'/' ),
							'phone'=>array( 'label'=>'تماس برای سفارش', 'href'=>'tel:'.$contacts['phone'] ),
							'telegram'=>array( 'label'=>'سفارش در تلگرام', 'href'=>'https://t.me/'.rawurlencode( $contacts['telegram'] ) ),
							'bale'=>array( 'label'=>'سفارش در بله', 'href'=>'https://ble.ir/'.rawurlencode( $contacts['bale'] ) ),
							'whatsapp'=>array( 'label'=>'سفارش در واتساپ', 'href'=>'https://wa.me/98'.substr( $contacts['whatsapp'], 1 ) ),
						);
						$first = true;
						foreach ( $links as $key=>$link ) :
							if ( ! $contacts[$key] ) continue;
							?>
							<a class="sm-btn<?php echo $first ? '' : ' sm-light'; ?>" rel="nofollow ugc noreferrer" data-event="seller_contact_clicked" href="<?php echo esc_url( $link['href'] ); ?>"><?php if ( 'instagram' === $key ) : ?><svg viewBox="0 0 24 24"><rect x="3" y="3" width="18" height="18" rx="5"/><circle cx="12" cy="12" r="4"/><path d="M17 7h.1"/></svg><?php elseif ( 'phone' === $key ) : echo sp_icon( 'phone', 19 ); endif; echo esc_html( $link['label'] ); ?></a>
							<?php $first = false;
						endforeach;
						if ( $contacts['others'] ) : ?>
							<div class="sm-contact-other"><strong>راه‌های دیگر سفارش:</strong>
								<ul><?php foreach ( $contacts['others'] as $method ) : ?><li><?php echo esc_html( $method ); ?></li><?php endforeach; ?></ul>
							</div>
						<?php endif; ?>
					</div>
				</div>
			</div>
		</header>
		<?php if ( count( $groups ) > 1 ) : ?>
		<nav class="sm-cats" aria-label="دسته‌بندی محصولات"><?php foreach ( array_keys( $groups ) as $i=>$name ) : ?><a href="#menu-<?php echo (int) $i; ?>"><?php echo esc_html( $name ); ?></a><?php endforeach; ?></nav>
		<?php endif; ?>
		<div class="sm-list">
			<div class="sm-store-bar"><div><h2>محصولات</h2><p><?php echo esc_html( sp_fa( count( $m['products'] ) ) ); ?> محصول · <?php echo esc_html( sp_fa( $available ) ); ?> موجود</p></div><?php if ( ! $preview ) : ?><button type="button" class="sm-stock-filter" data-stock-filter aria-pressed="false">فقط موجودها</button><?php endif; ?></div>
			<p class="sm-no-stock" data-no-stock hidden>در حال حاضر محصول آماده فروش نداریم.</p>
			<?php $i=0; foreach ( $groups as $name=>$items ) : ?>
			<section id="menu-<?php echo $i++; ?>">
				<h2><?php echo esc_html( $name ); ?></h2>
				<div class="sm-items">
				<?php foreach ( $items as $p ) : ?>
					<?php $in_stock = ! empty( $p['available'] ) && ( $p['stock'] ?? null ) !== 0; ?>
					<article class="sm-card <?php echo $in_stock ? '' : 'sm-out'; ?><?php echo empty( $p['image'] ) ? ' sm-no-image' : ''; ?>" data-in-stock="<?php echo $in_stock ? '1' : '0'; ?>">
						<?php if ( $p['image'] ) : ?><img loading="lazy" width="112" height="112" alt="<?php echo esc_attr( $p['name'] ); ?>" src="<?php echo esc_url( sp_sm_image_url( $p['image'] ) ); ?>"><?php endif; ?>
						<div class="sm-card-body">
							<span class="sm-stock-badge <?php echo $in_stock ? 'is-available' : 'is-out'; ?>"><?php if ( ! $in_stock ) : ?>ناموجود<?php elseif ( isset( $p['stock'] ) ) : ?><?php echo esc_html( sp_fa( $p['stock'] ) ); ?> <?php echo esc_html( 'قیمت توافقی' === $p['unit'] ? 'عدد' : $p['unit'] ); ?> موجود<?php else : ?>موجود<?php endif; ?></span>
							<h3><?php echo esc_html( $p['name'] ); ?></h3>
							<p><?php echo esc_html( $p['description'] ); ?></p>
							<b><?php echo $p['price'] ? esc_html( sp_fa( $p['price'] ) ) . ' <span>تومان</span>' : 'قیمت توافقی'; ?></b>
							<?php if ( $p['price'] ) : ?><span> / هر <?php echo esc_html( $p['unit'] ); ?></span><?php endif; ?>
						</div>
					</article>
				<?php endforeach; ?>
				</div>
			</section>
			<?php endforeach; ?>
			<aside class="sm-terms">
				<strong><?php echo sp_icon( 'clock', 18 ); ?> شرایط سفارش</strong>
				<p><?php echo esc_html( $m['terms'] ); ?></p>
				<small>سفارش و هماهنگی خرید مستقیماً با فروشنده انجام می‌شود.</small>
			</aside>
		</div>
	</div>
	<div class="sm-promo">
		<strong>تو هم کیک، شیرینی یا غذای خونگی می‌فروشی؟</strong>
		<p>با سودپز قیمت محصولت رو حساب کن و منوی فروش اختصاصی خودت رو رایگان بساز.</p>
		<a href="<?php echo esc_url( $landing ); ?>" data-event="sales_menu_soodpaz_cta_clicked">منوی فروش خودم رو بسازم <?php echo sp_icon( 'arrow', 17 ); ?></a>
	</div>
	<footer class="sm-foot"><a href="<?php echo esc_url( $landing ); ?>" data-event="sales_menu_soodpaz_cta_clicked">ساخته‌شده با سودپز</a>
	<?php if ( ! $preview ) : ?><button data-report>گزارش محتوای نامناسب</button><?php endif; ?></footer>
	<?php
}

function sp_sm_landing() {
	$dest = sp_dash_url().'#sales';
	$join = is_user_logged_in() ? $dest : add_query_arg( 'redirect_to', rawurlencode( $dest ), sp_url( 'register' ) );
	?>
	<div class="sm-landing">
		<a class="sm-brand" href="<?php echo esc_url( home_url( '/' ) ); ?>"><img width="38" height="38" alt="" src="<?php echo esc_url( SP_URI.'/assets/img/logo/apple-touch-icon.png' ); ?>">سودپز</a>
		<section>
			<div>
				<small>منوی فروش من</small>
				<h1>منوی فروش آنلاین رایگان برای قنادها و آشپزهای خانگی</h1>
				<p>هزینهٔ مواد، دستمزد و بسته‌بندی رو در ماشین‌حساب سودپز حساب کن. قیمت پیشنهادی رو با حاشیه سود دلخواهت ببین و محصول رو مستقیم به منوت ببر.</p>
				<?php if ( sp_sm_enabled( get_current_user_id() ) ) : ?><a class="sm-btn" href="<?php echo esc_url( $join ); ?>">ساخت رایگان منوی فروش <?php echo sp_icon( 'arrow', 19 ); ?></a>
				<?php else : ?><p>فعلاً ساخت منو برای گروه محدودی فعاله. با حساب دعوت‌شده وارد شو.</p><a class="sm-btn" href="<?php echo esc_url( sp_url( 'login' ) ); ?>">ورود به حساب</a><?php endif; ?>
				<a class="sm-btn sm-light" href="<?php echo esc_url( sp_url( 'calculator' ) ); ?>">ماشین‌حساب رایگان</a>
			</div>
			<img src="<?php echo esc_url( SP_URI.'/assets/img/baking-hands.webp' ); ?>" alt="آماده‌سازی شیرینی خانگی">
		</section>
		<div class="sm-how">
			<div><h2>۱. کسب‌وکارت رو معرفی کن</h2>نام، لینک و راه تماس عمومی رو خودت انتخاب کن.</div>
			<div><h2>۲. قیمت رو زیر نظر بگیر</h2>محصول دستی یا دستور ذخیره‌شده اضافه کن. اگر هزینهٔ دستور متصل بالا بره، هشدار سود رو در میز کارت می‌بینی. قیمت فقط با تأیید تو عوض می‌شه.</div>
			<div><h2>۳. لینک رو بفرست</h2>پیش‌نمایش رو ببین و لینک منتشرشده رو توی بیوی اینستاگرام بذار. مشتری بدون عضویت مستقیم با خودت هماهنگ می‌کنه.</div>
		</div>
	</div>
	<?php
}
