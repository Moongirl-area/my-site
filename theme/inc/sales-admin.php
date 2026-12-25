<?php
defined( 'ABSPATH' ) || exit;

/** Existing first-party activity table & 180-day retention. No payloads, visitor IDs or prices.
 * Keep conversion events outside the generic client-writable activity endpoint. */
function sp_sm_log( $uid, $event ) {
	global $wpdb;
	$wpdb->insert( $wpdb->prefix.'sp_user_activity', array(
		'user_id'=>(int) $uid, 'event_type'=>$event, 'page'=>'sales-menu', 'created_at'=>current_time( 'mysql' ),
	) );
}
add_action( 'user_register', function ( $uid ) {
	if ( 'off' !== sp_sm_config()['mode'] && 'sales_menu' === get_user_meta( $uid, 'sp_growth_source', true ) )
		sp_sm_log( $uid, 'sales_menu_attributed_signup' );
}, 25 );
add_action( 'sp_payment_approved', function ( $uid ) {
	if ( 'off' !== sp_sm_config()['mode'] && 'sales_menu' === get_user_meta( $uid, 'sp_growth_source', true ) )
		sp_sm_log( $uid, 'sales_menu_attributed_subscription' );
} );

function sp_sm_public_event( $request ) {
	global $wpdb;
	$b = $request->get_json_params();
	$slug = $b['slug'] ?? '';
	$type = $b['event'] ?? '';
	if ( ! in_array( $type, array( 'sales_menu_public_viewed','seller_contact_clicked','sales_menu_soodpaz_cta_clicked','sales_menu_link_copied','sales_menu_share_clicked','report' ), true ) ||
		! sp_sm_live( $slug ) ) return sp_sm_error( 'درخواست نامعتبره.', 400 );
	$agent = $_SERVER['HTTP_USER_AGENT'] ?? '';
	if ( ! $agent || preg_match( '/bot|spider|crawler|preview|facebookexternalhit|whatsapp|curl|wget/i', $agent ) ) return array( 'ok'=>true );
	$ip = $_SERVER['REMOTE_ADDR'] ?? '';
	if ( ! sp_sm_allow( 'public'.$ip, 90 ) ) return sp_sm_error( 'بعداً دوباره امتحان کن.', 429 );
	if ( 'report' === $type ) {
		if ( sp_sm_allow( 'report'.$ip.$slug, 1, DAY_IN_SECONDS ) )
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}sp_sales_menus SET reports=reports+1 WHERE slug=%s", $slug ) );
	} elseif ( 'sales_menu_public_viewed' !== $type || sp_sm_allow( 'view'.$slug.$ip.$agent, 1, 30*MINUTE_IN_SECONDS ) ) {
		sp_sm_log( 0, $type );
	}
	return array( 'ok'=>true );
}
add_action( 'rest_api_init', function () {
	register_rest_route( 'soodpaz/v1', '/menu-event', array(
		'methods'=>'POST', 'callback'=>'sp_sm_public_event',
		'permission_callback'=>function ( $r ) {
			$origin = $r->get_header( 'origin' );
			$home = wp_parse_url( home_url() );
			$expected = $home['scheme'].'://'.$home['host'].( isset( $home['port'] ) ? ':'.$home['port'] : '' );
			return $r->is_json_content_type() && $origin === $expected;
		},
	) );
} );

add_action( 'admin_menu', function () {
	add_submenu_page( 'soodpaz-overview', 'آزمایش منوی فروش', 'آزمایش منوی فروش', 'manage_options', 'sp-sales-menu', 'sp_sm_admin' );
}, 36 );
add_action( 'admin_post_sp_sm_admin', function () {
	global $wpdb;
	if ( ! current_user_can( 'manage_options' ) ) wp_die( 'دسترسی غیرمجاز.', '', array( 'response'=>403 ) );
	check_admin_referer( 'sp_sm_admin' );
	$op = $_POST['op'] ?? '';
	if ( 'config' === $op ) {
		$mode = $_POST['mode'] ?? '';
		if ( ! in_array( $mode, array( 'off','pilot','all' ), true ) ) wp_die( 'حالت نامعتبر' );
		$ids = preg_split( '/[^0-9]+/', sp_en_digits( sanitize_text_field( wp_unslash( $_POST['owners'] ?? '' ) ) ) );
		update_option( 'sp_sm_config', array(
			'mode'=>$mode, 'owners'=>array_values( array_filter( array_map( 'absint', $ids ) ) ),
			'limit'=>min( 100, max( 1, (int) $_POST['limit'] ) ),
		), false );
		do_action( 'litespeed_purge_url', sp_url( 'calculator' ) );
	} else {
		$ops = array( 'block'=>array( 'blocked'=>1,'active'=>0,'indexable'=>0 ), 'release'=>array( 'blocked'=>0 ),
			'index'=>array( 'indexable'=>1 ), 'hide'=>array( 'indexable'=>0 ), 'review'=>array( 'reports'=>0 ) );
		if ( ! isset( $ops[ $op ] ) ) wp_die( 'درخواست نامعتبر' );
		$where = array( 'owner'=>absint( $_POST['owner'] ), 'revision'=>absint( $_POST['revision'] ) );
		if ( 'index' === $op ) $where += array( 'active'=>1, 'blocked'=>0 );
		$changes = $ops[ $op ] + array( 'revision'=>$where['revision']+1 );
		if ( ! $wpdb->update( $wpdb->prefix.'sp_sales_menus', $changes, $where ) ) wp_die( 'نسخه عوض شده. صفحه را تازه کنید.' );
	}
	wp_safe_redirect( admin_url( 'admin.php?page=sp-sales-menu&saved=1' ) );
	exit;
} );
function sp_sm_admin_fields() {
	wp_nonce_field( 'sp_sm_admin' );
	echo '<input type="hidden" name="action" value="sp_sm_admin">';
}
function sp_sm_metrics() {
	global $wpdb;
	$events = $wpdb->prefix.'sp_user_activity';
	$menus = $wpdb->prefix.'sp_sales_menus';
	$counts = $wpdb->get_results( "SELECT event_type,COUNT(*) hits,COUNT(DISTINCT user_id) people FROM $events WHERE page='sales-menu' GROUP BY event_type", OBJECT_K );
	$stats = array(
		'مشاهده‌کنندگان قابلیت'=>$counts['sales_menu_feature_viewed']->people ?? 0,
		'شروع‌کنندگان ساخت'=>$counts['sales_menu_creation_started']->people ?? 0,
		'منوهای ساخته‌شده'=>0,'حداقل یک‌بار منتشرشده'=>0,'منوهای فعال'=>0,'محصولات عمومی فعال'=>0,
	);
	$counts_now = $wpdb->get_row( "SELECT COUNT(*) total, COUNT(snapshot) published FROM $menus" );
	$stats['منوهای ساخته‌شده'] = $counts_now->total;
	$stats['حداقل یک‌بار منتشرشده'] = $counts_now->published;
	$cursor = 0;
	do {
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT owner,snapshot FROM $menus WHERE active=1 AND blocked=0 AND owner>%d ORDER BY owner LIMIT 100", $cursor ) );
		foreach ( $rows as $r ) {
			$cursor = $r->owner;
			if ( ! sp_sm_enabled( $cursor ) ) continue;
			$stats['منوهای فعال']++;
			$stats['محصولات عمومی فعال'] += count( json_decode( $r->snapshot, true )['products'] );
		}
	} while ( count( $rows ) === 100 );
	foreach ( array( 'sales_menu_public_viewed'=>'بازدید تقریبی', 'sales_menu_link_copied'=>'کلیک کپی', 'sales_menu_share_clicked'=>'کلیک اشتراک‌گذاری', 'seller_contact_clicked'=>'تماس', 'sales_menu_soodpaz_cta_clicked'=>'معرفی سودپز', 'sales_menu_attributed_signup'=>'ثبت‌نام منتسب', 'sales_menu_attributed_subscription'=>'خرید تأییدشده منتسب' ) as $key=>$label ) {
		$stats[ $label ] = $counts[ $key ]->hits ?? 0;
	}
	foreach ( array( 7,30 ) as $day ) {
		// Only fully observed day windows, within the activity retention period.
		$now = current_time( 'mysql' );
		$r = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(DISTINCT m.owner) eligible, COUNT(DISTINCT e.user_id) retained
			FROM $menus m LEFT JOIN $events e ON e.user_id=m.owner AND e.event_type='sales_menu_feature_viewed'
			AND e.created_at >= DATE_ADD(m.created,INTERVAL %d DAY) AND e.created_at < DATE_ADD(m.created,INTERVAL %d DAY)
			WHERE m.created BETWEEN DATE_SUB(%s,INTERVAL 179 DAY) AND DATE_SUB(%s,INTERVAL %d DAY)", $day, $day+1, $now,$now,$day+1 ) );
		$stats[ 'بازگشت روز '.sp_fa( $day ) ] = $r->retained.' از '.$r->eligible.' ('.sp_growth_rate( $r->retained,$r->eligible ).')';
	}
	return $stats;
}
function sp_sm_admin() {
	global $wpdb;
	if ( ! current_user_can( 'manage_options' ) ) wp_die( 'دسترسی غیرمجاز' );
	$c = sp_sm_config();
	$post = admin_url( 'admin-post.php' );
	$page = max( 1, absint( $_GET['paged'] ?? 1 ) );
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT owner,slug,active,blocked,indexable,reports,rating,feedback,revision,snapshot IS NOT NULL AS published FROM {$wpdb->prefix}sp_sales_menus ORDER BY reports DESC,created DESC LIMIT 51 OFFSET %d", 50*( $page-1 ) ) );
	$metrics = sp_sm_metrics();
	$modes = array( 'off'=>'خاموش', 'pilot'=>'گروه آزمایشی', 'all'=>'همه کاربران' );
	$groups = array(
		array( 'title'=>'شروع و انتشار', 'desc'=>'از آشنایی با قابلیت تا ساخت و انتشار منو', 'tone'=>'orange', 'items'=>array(
			'مشاهده‌کنندگان قابلیت'=>'مشاهده‌کنندگان قابلیت', 'شروع‌کنندگان ساخت'=>'شروع ساخت منو', 'منوهای ساخته‌شده'=>'منوهای ساخته‌شده', 'حداقل یک‌بار منتشرشده'=>'حداقل یک‌بار منتشرشده',
		) ),
		array( 'title'=>'وضعیت فعلی منوها', 'desc'=>'تعداد منو و محصولی که اکنون در دسترس عموم است', 'tone'=>'green', 'items'=>array(
			'منوهای فعال'=>'منوهای فعال', 'محصولات عمومی فعال'=>'محصولات عمومی فعال',
		) ),
		array( 'title'=>'بازدید و تعامل', 'desc'=>'تعداد رویدادهای ثبت‌شده، نه تعداد افراد یا سفارش‌ها', 'tone'=>'blue', 'items'=>array(
			'بازدید تقریبی'=>'بازدید تقریبی', 'کلیک کپی'=>'کپی لینک', 'کلیک اشتراک‌گذاری'=>'اشتراک‌گذاری', 'تماس'=>'کلیک تماس', 'معرفی سودپز'=>'کلیک معرفی سودپز',
		) ),
		array( 'title'=>'جذب و بازگشت کاربران', 'desc'=>'ثبت‌نام و خرید منتسب، و بازگشت به بخش منو پس از ساخت', 'tone'=>'purple', 'items'=>array(
			'ثبت‌نام منتسب'=>'ثبت‌نام منتسب', 'خرید تأییدشده منتسب'=>'خرید تأییدشده منتسب', 'بازگشت روز '.sp_fa( 7 )=>'بازگشت روز '.sp_fa( 7 ), 'بازگشت روز '.sp_fa( 30 )=>'بازگشت روز '.sp_fa( 30 ),
		) ),
	);
	?>
	<style>
	.sp-sm-admin{--sm-ink:#262f39;--sm-muted:#677586;--sm-line:#e4e9ef;--sm-accent:#c34d29;--sm-paper:#fff;color:var(--sm-ink);max-width:1600px;margin-block-start:22px}
	.sp-sm-admin *{box-sizing:border-box}
	.sp-sm-admin h1,.sp-sm-admin h2,.sp-sm-admin h3,.sp-sm-admin p{margin:0;color:inherit}
	.sp-sm-admin .sm-header{display:flex;align-items:flex-start;justify-content:space-between;gap:16px;margin-block-end:20px;flex-wrap:wrap}
	.sp-sm-admin .sm-kicker{display:flex;align-items:center;gap:7px;color:var(--sm-accent);font-weight:700;font-size:12px;margin-block-end:6px}
	.sp-sm-admin .sm-header h1{font-size:26px;font-weight:750;line-height:1.55;padding:0}
	.sp-sm-admin .sm-muted{font-size:13px;color:var(--sm-muted);line-height:1.8}
	.sp-sm-admin .sm-panel{background:var(--sm-paper);border:1px solid var(--sm-line);border-radius:14px;padding:20px;box-shadow:0 2px 6px rgba(27,39,51,.035);min-width:0}
	.sp-sm-admin .sm-panel-head{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;margin-block-end:15px;flex-wrap:wrap}
	.sp-sm-admin .sm-panel-head h2{font-size:17px;font-weight:700;margin-block-end:4px}
	.sp-sm-admin .sm-badge{display:inline-flex;align-items:center;gap:6px;border-radius:20px;padding:6px 11px;font-size:12px;font-weight:650;white-space:nowrap;line-height:1.6;background:#eef1f4;color:#536172}
	.sp-sm-admin .sm-badge:before{content:"";width:7px;height:7px;border-radius:50%;background:currentColor;flex:none}
	.sp-sm-admin .sm-badge--all,.sp-sm-admin .sm-badge--live{color:#14734b;background:#e5f5ec}
	.sp-sm-admin .sm-badge--pilot{color:#895a13;background:#fff2d6}
	.sp-sm-admin .sm-badge--off,.sp-sm-admin .sm-badge--blocked{color:#a1272b;background:#fce9e9}
	.sp-sm-admin .sm-config{margin-block-end:25px}
	.sp-sm-admin .sm-fields{display:grid;grid-template-columns:minmax(160px,1fr) minmax(200px,1.35fr) minmax(115px,.65fr) auto;align-items:start;gap:14px}
	.sp-sm-admin .sm-field{display:flex;flex-direction:column;gap:7px;min-width:0}
	.sp-sm-admin .sm-field>span{font-size:13px;font-weight:700}
	.sp-sm-admin .sm-field small{font-size:11.5px;color:var(--sm-muted);line-height:1.65}
	.sp-sm-admin .sm-field input,.sp-sm-admin .sm-field select{width:100%;max-width:none;min-height:40px;padding-inline:10px;border:1px solid #cdd6df;border-radius:8px;margin:0;background:#fff}
	.sp-sm-admin .sm-save{align-self:start;margin-block-start:25px}
	.sp-sm-admin .sm-save .button{min-height:40px;border-radius:8px;background:var(--sm-accent);border-color:var(--sm-accent);color:#fff;font-weight:700;padding-inline:18px;white-space:nowrap}
	.sp-sm-admin .sm-save .button:hover{background:#a53d20;border-color:#a53d20}
	.sp-sm-admin .sm-note{border:1px solid #f1e2d6;background:#fff8f1;border-radius:9px;padding:11px 13px;color:#805131;font-size:12px;line-height:1.85;margin-block-start:17px;display:flex;align-items:flex-start;gap:8px}
	.sp-sm-admin .sm-note .dashicons{flex:none;font-size:18px;width:18px;height:18px;margin-block-start:2px}
	.sp-sm-admin .sm-section-title{display:flex;align-items:baseline;gap:10px;justify-content:space-between;margin-block:0 12px;flex-wrap:wrap}
	.sp-sm-admin .sm-section-title h2{font-size:19px;font-weight:750}
	.sp-sm-admin .sm-groups{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px;margin-block-end:25px}
	.sp-sm-admin .sm-group{--sm-tone:#b45532;--sm-wash:#fff8f4;border-block-start:3px solid var(--sm-tone)}
	.sp-sm-admin .sm-group--green{--sm-tone:#218055;--sm-wash:#f1faf5}
	.sp-sm-admin .sm-group--blue{--sm-tone:#347da3;--sm-wash:#f1f8fb}
	.sp-sm-admin .sm-group--purple{--sm-tone:#7860a9;--sm-wash:#f7f4fc}
	.sp-sm-admin .sm-group h3{font-size:15px;color:var(--sm-tone);font-weight:750;line-height:1.6}
	.sp-sm-admin .sm-group .sm-muted{font-size:12px;margin-block-end:11px}
	.sp-sm-admin .sm-metrics{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:9px}
	.sp-sm-admin .sm-metric{display:flex;flex-direction:column;justify-content:space-between;min-width:0;min-height:80px;padding:12px 13px;border:1px solid var(--sm-line);border-radius:10px;background:var(--sm-wash)}
	.sp-sm-admin .sm-metric-label{font-size:12px;color:#526174;line-height:1.65;font-weight:500;overflow-wrap:anywhere}
	.sp-sm-admin .sm-metric-value{font-size:25px;line-height:1.4;font-weight:800;letter-spacing:-.3px;font-variant-numeric:tabular-nums;color:var(--sm-ink);margin-block-start:5px;overflow-wrap:anywhere}
	.sp-sm-admin .sm-metric-value--long{font-size:16px;line-height:1.7;letter-spacing:normal}
	.sp-sm-admin .sm-reports{padding:0;overflow:hidden}
	.sp-sm-admin .sm-reports .sm-panel-head{padding:20px;margin-block-end:0}
	.sp-sm-admin .sm-table-scroll{max-width:100%;overflow-x:auto;border-block-start:1px solid var(--sm-line)}
	.sp-sm-admin .sm-table{border:0;box-shadow:none;border-collapse:collapse;min-width:790px;table-layout:auto}
	.sp-sm-admin .sm-table th{color:#536172;font-weight:700;padding:12px 16px;background:#f6f8fa;white-space:nowrap;border-bottom:1px solid var(--sm-line)}
	.sp-sm-admin .sm-table td{padding:14px 16px;border-bottom:1px solid #eef0f3;vertical-align:middle;line-height:1.75;overflow-wrap:anywhere}
	.sp-sm-admin .sm-owner{display:flex;flex-direction:column;gap:2px;max-width:240px}
	.sp-sm-admin .sm-owner-id{font-size:11px;color:var(--sm-muted)}
	.sp-sm-admin .sm-slug{font-size:13px;font-weight:650;overflow-wrap:anywhere}
	.sp-sm-admin .sm-actions{display:flex;flex-wrap:wrap;gap:5px;max-width:300px}
	.sp-sm-admin .sm-actions .button{border-radius:7px;font-size:12px;min-height:32px}
	.sp-sm-admin .sm-actions .sm-danger{color:#ad292e;border-color:#e4afb1;background:#fff7f7}
	.sp-sm-admin .sm-report-num{display:inline-flex;justify-content:center;min-width:31px;background:#eef1f4;border-radius:8px;padding:3px 8px;font-weight:750}
	.sp-sm-admin .sm-report-num--flag{background:#fce9e9;color:#a1272b}
	.sp-sm-admin .sm-empty{text-align:center;padding:35px 20px}
	.sp-sm-admin .sm-empty-icon{display:inline-grid;place-items:center;width:45px;height:45px;background:#f1f4f7;color:#788696;border-radius:12px;margin-block-end:9px}
	.sp-sm-admin .sm-empty strong{display:block;font-size:15px;margin-block-end:6px}
	.sp-sm-admin .sm-pager{display:flex;justify-content:space-between;align-items:center;gap:8px;padding:13px 20px;background:#f9fafb;border-block-start:1px solid var(--sm-line)}
	.sp-sm-admin .sm-pager-links{display:flex;gap:6px}
	.sp-sm-admin .sm-pager-links .button{border-radius:7px}
	.sp-sm-admin .sm-saved{border:1px solid #aed9be;background:#eaf7ed;color:#176741;padding:11px 15px;border-radius:9px;margin-block-end:16px;font-weight:650}
	@media(max-width:1100px){.sp-sm-admin .sm-fields{grid-template-columns:repeat(2,minmax(0,1fr))}}
	@media(max-width:850px){.sp-sm-admin .sm-groups{grid-template-columns:1fr}}
	@media(max-width:560px){.sp-sm-admin{margin-block-start:12px}.sp-sm-admin .sm-panel{padding:15px}.sp-sm-admin .sm-header h1{font-size:22px}.sp-sm-admin .sm-fields{grid-template-columns:1fr}.sp-sm-admin .sm-save{margin:0}.sp-sm-admin .sm-save button{width:100%}.sp-sm-admin .sm-metric{padding:10px;min-height:75px}.sp-sm-admin .sm-metric-value{font-size:22px}.sp-sm-admin .sm-metric-value--long{font-size:14px}.sp-sm-admin .sm-reports{padding:0}.sp-sm-admin .sm-reports .sm-panel-head{padding:15px}}
	</style>
	<div class="wrap sp-sm-admin" dir="rtl">
		<header class="sm-header">
			<div><div class="sm-kicker"><span class="dashicons dashicons-chart-bar" aria-hidden="true"></span> پنل مدیریت سودپز</div>
			<h1>آزمایش منوی فروش</h1>
			<p class="sm-muted">دسترسی کاربران، عملکرد قابلیت و مدیریت منوهای فروش در یک نگاه.</p></div>
			<span class="sm-badge sm-badge--<?php echo esc_attr( $c['mode'] ); ?>">دسترسی: <?php echo esc_html( $modes[ $c['mode'] ] ?? 'نامشخص' ); ?></span>
		</header>
		<?php if ( isset( $_GET['saved'] ) ) : ?><div class="sm-saved" role="status">✓ تغییرات با موفقیت ثبت شد.</div><?php endif; ?>
		<section class="sm-panel sm-config" aria-label="تنظیمات دسترسی">
			<div class="sm-panel-head"><div><h2>تنظیمات دسترسی</h2><p class="sm-muted">تعیین کنید چه کسانی بتوانند منوی فروش بسازند و چند محصول داشته باشند.</p></div></div>
			<form method="post" action="<?php echo esc_url( $post ); ?>">
				<?php sp_sm_admin_fields(); ?>
				<div class="sm-fields">
					<label class="sm-field"><span>دسترسی به قابلیت</span><select name="mode"><?php foreach ( $modes as $mode=>$label ) : ?>
						<option value="<?php echo esc_attr( $mode ); ?>" <?php selected( $mode, $c['mode'] ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?></select><small>خاموش، گروه آزمایشی یا همه کاربران</small></label>
					<label class="sm-field"><span>شناسه کاربران گروه آزمایشی</span><input name="owners" dir="ltr" value="<?php echo esc_attr( implode( ',', $c['owners'] ) ); ?>"><small>فقط در حالت گروه آزمایشی؛ با ویرگول جدا کنید.</small></label>
					<label class="sm-field"><span>سقف محصول هر منو</span><input type="number" name="limit" min="1" max="100" required value="<?php echo (int) $c['limit']; ?>"><small>از ۱ تا ۱۰۰ محصول</small></label>
					<div class="sm-save"><button name="op" value="config" class="button button-primary">ذخیره تنظیمات</button></div>
				</div>
				<p class="sm-note"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span><span>خاموش کردن، همه لینک‌ها را از دسترس خارج می‌کند. کاهش سقف، محصول منتشرشده را حذف نمی‌کند و در ذخیره و انتشار بعدی اعمال می‌شود.</span></p>
			</form>
		</section>
		<div class="sm-section-title"><h2>شاخص‌های عملکرد</h2><span class="sm-muted">وضعیت فعلی و رویدادهای نگه‌داری‌شده تا ۱۸۰ روز</span></div>
		<p class="sm-muted" style="margin-block-end:12px">تعداد منو و محصول بر اساس وضعیت فعلی است. انتساب بر اساس اولین مسیر با رضایت کاربر است. بازگشت یعنی باز کردن تب منو در روز هفتم یا سی‌ام پس از ساخت؛ فقط بازه‌های کامل‌شده محاسبه می‌شوند.</p>
		<div class="sm-groups">
			<?php foreach ( $groups as $g ) : ?>
			<section class="sm-panel sm-group sm-group--<?php echo esc_attr( $g['tone'] ); ?>">
				<h3><?php echo esc_html( $g['title'] ); ?></h3><p class="sm-muted"><?php echo esc_html( $g['desc'] ); ?></p>
				<div class="sm-metrics"><?php foreach ( $g['items'] as $key=>$label ) : $value = $metrics[ $key ] ?? '—'; ?>
					<div class="sm-metric"><span class="sm-metric-label"><?php echo esc_html( $label ); ?></span><strong class="sm-metric-value<?php echo is_numeric( $value ) ? '' : ' sm-metric-value--long'; ?>"><?php echo esc_html( sp_fa( $value ) ); ?></strong></div>
				<?php endforeach; ?></div>
			</section>
			<?php endforeach; ?>
		</div>
		<section class="sm-panel sm-reports" aria-label="منوها، گزارش‌ها و بازخورد">
			<div class="sm-panel-head"><div><h2>منوها، گزارش‌ها و بازخورد</h2><p class="sm-muted">منوهای دارای گزارش بیشتر در ابتدای فهرست قرار می‌گیرند.</p></div><?php if ( $rows ) : ?><span class="sm-badge"><?php echo esc_html( sp_fa( count( array_slice( $rows, 0, 50 ) ) ) ); ?> منو در این صفحه</span><?php endif; ?></div>
			<?php if ( ! $rows ) : ?>
				<div class="sm-empty"><span class="sm-empty-icon"><span class="dashicons dashicons-store" aria-hidden="true"></span></span><strong><?php echo 1 === $page ? 'هنوز منویی در فهرست نیست.' : 'در این صفحه منویی وجود ندارد.'; ?></strong><p class="sm-muted">پس از ساخت منو، وضعیت، بازخورد و گزینه‌های مدیریت همین‌جا نمایش داده می‌شوند.</p></div>
			<?php else : ?>
			<div class="sm-table-scroll"><table class="widefat striped sm-table"><thead><tr><th scope="col">صاحب / لینک</th><th scope="col">وضعیت</th><th scope="col">گزارش</th><th scope="col">بازخورد</th><th scope="col">مدیریت</th></tr></thead><tbody>
			<?php foreach ( array_slice( $rows,0,50 ) as $r ) :
				$live = $r->active && ! $r->blocked && sp_sm_enabled( $r->owner );
				$state = $r->blocked ? 'مسدود' : ( $live ? 'فعال' : ( $r->published ? 'غیرفعال' : 'پیش‌نویس' ) );
				$tone = $r->blocked ? 'blocked' : ( $live ? 'live' : 'inactive' ); ?>
				<tr>
					<td><div class="sm-owner"><span class="sm-owner-id">شناسه کاربر: <?php echo esc_html( sp_fa( (int) $r->owner ) ); ?></span><span class="sm-slug" dir="ltr"><?php if ( $live ) : ?><a target="_blank" rel="noopener" href="<?php echo esc_url( sp_sm_url( $r->slug ) ); ?>"><?php echo esc_html( $r->slug ); ?></a><?php else : echo esc_html( $r->slug ); endif; ?></span></div></td>
					<td><span class="sm-badge sm-badge--<?php echo esc_attr( $tone ); ?>"><?php echo esc_html( $state ); ?></span><?php if ( $live ) : ?><span class="sm-owner-id" style="display:block;margin-block-start:4px"><?php echo $r->indexable ? 'ایندکس تأیید شده' : 'ایندکس نشده'; ?></span><?php endif; ?></td>
					<td><span class="sm-report-num<?php echo $r->reports ? ' sm-report-num--flag' : ''; ?>"><?php echo esc_html( sp_fa( (int) $r->reports ) ); ?></span></td>
					<td><?php if ( $r->rating ) : ?><strong><?php echo esc_html( sp_fa( $r->rating ).' از ۵' ); ?></strong><?php if ( $r->feedback ) : ?><div class="sm-muted"><?php echo esc_html( $r->feedback ); ?></div><?php endif; ?><?php else : ?><span class="sm-muted">هنوز ثبت نشده</span><?php endif; ?></td>
					<td><form class="sm-actions" method="post" action="<?php echo esc_url( $post ); ?>"><?php sp_sm_admin_fields(); ?>
						<input type="hidden" name="owner" value="<?php echo (int) $r->owner; ?>"><input type="hidden" name="revision" value="<?php echo (int) $r->revision; ?>">
						<button class="button<?php echo $r->blocked ? '' : ' sm-danger'; ?>" name="op" value="<?php echo $r->blocked ? 'release' : 'block'; ?>"><?php echo $r->blocked ? 'رفع مسدودی' : 'مسدود کن'; ?></button>
						<?php if ( $live ) : ?><button class="button" name="op" value="<?php echo $r->indexable ? 'hide' : 'index'; ?>"><?php echo $r->indexable ? 'لغو ایندکس' : 'تأیید ایندکس'; ?></button><?php endif; ?>
						<?php if ( $r->reports ) : ?><button class="button" name="op" value="review">گزارش‌ها بررسی شد</button><?php endif; ?>
					</form></td>
				</tr>
			<?php endforeach; ?></tbody></table></div>
			<?php endif; ?>
			<?php if ( $page > 1 || count( $rows ) > 50 ) : ?><div class="sm-pager"><span class="sm-muted">صفحه <?php echo esc_html( sp_fa( $page ) ); ?></span><div class="sm-pager-links"><?php if ( $page > 1 ) echo '<a class="button" href="'.esc_url( add_query_arg( 'paged', $page-1 ) ).'">قبلی</a> '; if ( count( $rows ) > 50 ) echo '<a class="button" href="'.esc_url( add_query_arg( 'paged', $page+1 ) ).'">بعدی</a>'; ?></div></div><?php endif; ?>
		</section>
	</div>
	<?php
}
