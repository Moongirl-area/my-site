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
							$value = in_array( $key, array( 'instagram','telegram','bale' ), true ) ? '@'.$contacts[$key] : $contacts[$key];
							?>
							<a class="sm-btn sm-contact-card<?php echo $first ? '' : ' sm-light'; ?>" rel="nofollow ugc noreferrer" data-event="seller_contact_clicked" href="<?php echo esc_url( $link['href'] ); ?>">
								<span class="sm-contact-icon" aria-hidden="true"><?php if ( 'instagram' === $key ) : ?><svg viewBox="0 0 24 24"><rect x="3" y="3" width="18" height="18" rx="5"/><circle cx="12" cy="12" r="4"/><path d="M17 7h.1"/></svg><?php elseif ( 'phone' === $key ) : echo sp_icon( 'phone', 19 ); elseif ( 'telegram' === $key ) : ?><svg viewBox="0 0 24 24" fill="currentColor" stroke="none"><path d="M21.5 3.2 2.8 10.4c-1.3.5-1.3 1.3-.2 1.7l4.8 1.5 1.9 5.7c.2.6.1.8.8.8.5 0 .8-.3 1.1-.6l2.4-2.3 5 3.7c.9.5 1.5.2 1.7-.9l3.2-15.1c.3-1.3-.5-2-2-1.7ZM9.1 13.2l10.1-6.4c.5-.3.9-.1.5.3l-8.3 7.5-.3 3.4z"/></svg><?php elseif ( 'bale' === $key ) : ?><svg viewBox="54 4 32 32" aria-hidden="true"><path fill="currentColor" d="M72.2139 4.1563C72.2051 4.15482 72.1962 4.15433 72.1878 4.15285C71.9482 4.12031 71.707 4.09171 71.464 4.06952C71.3821 4.06213 71.2993 4.0572 71.2169 4.05079C71.0409 4.03747 70.8649 4.02465 70.6869 4.01726C70.5631 4.01183 70.4383 4.01035 70.3141 4.00789C70.2091 4.00592 70.1055 4 70 4C69.9522 4 69.9043 4.00247 69.8565 4.00296C69.8235 4.00345 69.7909 4.00148 69.7579 4.00197C69.6864 4.00296 69.6159 4.0074 69.5449 4.00937C69.4423 4.01233 69.3393 4.01529 69.2367 4.01972C69.1253 4.02515 69.0148 4.03205 68.9039 4.03994C68.8018 4.04684 68.7002 4.05374 68.5987 4.06262C68.4882 4.07248 68.3787 4.08382 68.2688 4.09565C68.1687 4.1065 68.0681 4.11686 67.9685 4.12968C67.859 4.14348 67.7506 4.15975 67.6416 4.17553C67.5425 4.19032 67.4434 4.20413 67.3452 4.22089C67.2368 4.23914 67.1298 4.25935 67.0223 4.27957C66.9247 4.29781 66.827 4.31556 66.7304 4.33578C66.6229 4.35797 66.5169 4.38262 66.4104 4.40727C66.3147 4.42897 66.2191 4.45017 66.1244 4.47384C66.0174 4.50046 65.9119 4.52955 65.8059 4.55815C65.7127 4.5833 65.619 4.60795 65.5268 4.63458C65.4212 4.66515 65.3172 4.69818 65.2132 4.73122C65.1215 4.75982 65.0297 4.78792 64.9385 4.818C64.835 4.85251 64.7324 4.88998 64.6299 4.92647C64.5396 4.95852 64.4494 4.98958 64.3601 5.02311C64.2576 5.06206 64.156 5.10348 64.0539 5.14441C63.9671 5.17941 63.8794 5.21294 63.7931 5.24943C63.69 5.29282 63.589 5.33917 63.4874 5.38453C63.4036 5.422 63.3192 5.458 63.2359 5.49695C63.1343 5.54428 63.0342 5.59507 62.9337 5.64438C62.8528 5.68431 62.7709 5.72277 62.6906 5.76419C62.5895 5.81646 62.4899 5.87119 62.3903 5.92542C62.3124 5.96783 62.2335 6.00826 62.1566 6.05165C62.054 6.10934 61.9539 6.16998 61.8528 6.23014C61.7803 6.27304 61.7074 6.31445 61.6359 6.35834C61.5269 6.42539 61.4204 6.49541 61.3129 6.56493C61.2513 6.60487 60.6329 7.02743 60.6329 7.02743C60.6329 7.02743 57.7178 4.80616 56.5547 4.20018C55.3915 3.59421 54 4.43834 54 5.74989V8.70336V19.6933C54 19.7983 54 19.9014 54 20C54 28.4822 60.6014 35.4182 68.9463 35.9615C68.9946 35.965 69.0424 35.9694 69.0908 35.9724C69.251 35.9813 69.4127 35.9847 69.574 35.9892C69.6741 35.9921 69.7727 35.9985 69.8733 35.9995C69.8945 35.9995 69.9157 35.9985 69.9369 35.9985C69.9581 35.9985 69.9793 36 70.001 36C70.1213 36 70.2396 35.9936 70.3595 35.9911C70.4941 35.9882 70.6292 35.9872 70.7633 35.9808C70.9033 35.9744 71.0424 35.9625 71.1814 35.9522C71.3141 35.9423 71.4467 35.9349 71.5784 35.9221C71.7164 35.9088 71.853 35.8896 71.9901 35.8728C72.1207 35.8565 72.2524 35.8422 72.3826 35.823C72.5182 35.8028 72.6518 35.7771 72.7864 35.754C72.9156 35.7313 73.0448 35.7106 73.173 35.6849C73.3071 35.6578 73.4392 35.6258 73.5719 35.5957C73.6981 35.5671 73.8248 35.54 73.9496 35.5084C74.0812 35.4749 74.2109 35.4364 74.3411 35.3999C74.4649 35.3649 74.5891 35.3324 74.7114 35.2949C74.8406 35.255 74.9673 35.2106 75.095 35.1677C75.2158 35.1273 75.3381 35.0883 75.4574 35.0449C75.5837 34.9991 75.7074 34.9488 75.8322 34.9C75.9505 34.8536 76.0698 34.8092 76.1872 34.7599C76.3105 34.7082 76.4313 34.652 76.5526 34.5972C76.6679 34.5455 76.7843 34.4957 76.8982 34.4409C77.018 34.3837 77.1354 34.3216 77.2532 34.2614C77.3661 34.2038 77.48 34.1485 77.591 34.0884C77.7069 34.0258 77.8198 33.9587 77.9337 33.8936C78.0436 33.8305 78.1551 33.7694 78.2636 33.7038C78.3765 33.6357 78.4864 33.5633 78.5974 33.4923C78.7034 33.4247 78.8109 33.3586 78.9154 33.2886C79.0249 33.2152 79.1309 33.1373 79.2384 33.0608C79.3409 32.9884 79.4445 32.9173 79.5451 32.8429C79.6506 32.764 79.7531 32.6812 79.8567 32.6003C79.9553 32.5229 80.0549 32.448 80.1516 32.3686C80.2541 32.2843 80.3532 32.196 80.4533 32.1092C80.547 32.0284 80.6427 31.949 80.7344 31.8656C80.833 31.7764 80.9282 31.6827 81.0248 31.591C81.1141 31.5062 81.2053 31.4229 81.2925 31.3356C81.3867 31.2414 81.4775 31.1438 81.5692 31.0471C81.6545 30.9579 81.7413 30.8706 81.8246 30.7794C81.9143 30.6808 82.0001 30.5787 82.0874 30.4777C82.1683 30.3845 82.2511 30.2933 82.3295 30.1981C82.4143 30.096 82.4947 29.99 82.5765 29.8855C82.6535 29.7879 82.7323 29.6922 82.8068 29.5926C82.8862 29.4866 82.9611 29.3771 83.0381 29.2692C83.1105 29.1676 83.185 29.0675 83.2545 28.9644C83.3295 28.854 83.3995 28.7401 83.472 28.6277C83.539 28.5231 83.6081 28.4206 83.6727 28.3146C83.7422 28.2007 83.8068 28.0833 83.8738 27.967C83.936 27.859 84.0006 27.7525 84.0602 27.643C84.1248 27.5237 84.185 27.4019 84.2466 27.2806C84.3028 27.1712 84.361 27.0632 84.4147 26.9522C84.4749 26.828 84.5291 26.7008 84.5863 26.575C84.6366 26.4641 84.6894 26.3541 84.7367 26.2417C84.791 26.1135 84.8398 25.9824 84.8911 25.8527C84.9354 25.7398 84.9828 25.6284 85.0247 25.514C85.0735 25.3813 85.1164 25.2457 85.1618 25.1111C85.2002 24.9967 85.2416 24.8843 85.2776 24.7689C85.3205 24.6314 85.3575 24.4913 85.3965 24.3523C85.429 24.2374 85.4645 24.124 85.4941 24.0081C85.5311 23.8656 85.5612 23.7212 85.5942 23.5772C85.6203 23.4618 85.6499 23.3484 85.6736 23.232C85.7042 23.0841 85.7278 22.9342 85.754 22.7848C85.7742 22.6704 85.7973 22.5575 85.8151 22.4427C85.8393 22.2854 85.8565 22.1261 85.8757 21.9678C85.8891 21.8584 85.9063 21.7504 85.9172 21.6399C85.9354 21.4619 85.9463 21.2815 85.9581 21.1015C85.9645 21.0093 85.9744 20.9181 85.9793 20.8254C85.9926 20.5665 85.9985 20.3057 85.999 20.0434C85.999 20.0291 86 20.0148 86 20C86.001 11.9152 80.0026 5.23464 72.2139 4.1563ZM79.3404 17.9528L70.0503 27.2431C69.4404 27.8526 68.6416 28.1573 67.8423 28.1573C67.043 28.1573 66.2442 27.8526 65.6343 27.2431L60.6605 22.2691C59.4412 21.0497 59.4412 19.073 60.6605 17.8537C61.8799 16.6348 63.8567 16.6348 65.0761 17.8537L67.8428 20.6203L74.9254 13.5374C76.1448 12.3185 78.1215 12.3185 79.3409 13.5374C80.5598 14.7572 80.5598 16.7334 79.3404 17.9528Z"/></svg><?php elseif ( 'whatsapp' === $key ) : ?><svg viewBox="0 0 24 24" fill="currentColor" stroke="none"><path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2Zm0 1.8a8.2 8.2 0 0 1 0 16.4c-1.5 0-3-.4-4.3-1.2l-.4-.2-2.7.7.7-2.7-.2-.4A8.2 8.2 0 0 1 12 3.8ZM8.1 7c-.2 0-.5 0-.7.3-.3.3-.9.9-.9 2.1 0 1.4 1 2.7 1.2 2.9.1.2 2 3.1 4.9 4.3 2.4 1 2.9.8 3.4.7.5-.1 1.6-.7 1.9-1.4.2-.7.2-1.3.2-1.4-.1-.1-.3-.2-.6-.4l-2-1c-.2-.1-.4-.1-.6.2l-.9 1.1c-.2.2-.4.3-.7.1a7.3 7.3 0 0 1-3.6-3.2c-.2-.3 0-.5.1-.6l.5-.6.3-.5c0-.2 0-.4-.1-.5l-.9-2.1c-.2-.4-.4-.4-.6-.4z"/></svg><?php endif; ?></span>
								<span class="sm-contact-detail"><span class="sm-contact-label"><?php echo esc_html( $link['label'] ); ?></span><bdi class="sm-contact-value" dir="ltr"><?php echo esc_html( $value ); ?></bdi></span>
							</a>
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
