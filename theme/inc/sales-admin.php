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
	?>
	<div class="wrap" dir="rtl"><h1>آزمایش منوی فروش</h1>
	<?php if ( isset( $_GET['saved'] ) ) echo '<p>تغییرات ثبت شد.</p>'; ?>
	<form method="post" action="<?php echo esc_url( $post ); ?>">
		<?php sp_sm_admin_fields(); ?>
		<label>دسترسی <select name="mode"><?php foreach ( array( 'off'=>'خاموش','pilot'=>'گروه آزمایشی','all'=>'همه' ) as $mode=>$label ) : ?>
			<option value="<?php echo esc_attr( $mode ); ?>" <?php selected( $mode, $c['mode'] ); ?>><?php echo esc_html( $label ); ?></option>
		<?php endforeach; ?></select></label>
		<label>شناسه کاربران گروه <input name="owners" dir="ltr" value="<?php echo esc_attr( implode( ',', $c['owners'] ) ); ?>"></label>
		<label>سقف محصول <input type="number" name="limit" min="1" max="100" required value="<?php echo (int) $c['limit']; ?>"></label>
		<button name="op" value="config" class="button button-primary">ذخیره</button>
		<p>خاموش کردن، همه لینک‌ها را از دسترس خارج می‌کند. کاهش سقف، محصول منتشرشده را حذف نمی‌کند و در ذخیره و انتشار بعدی اعمال می‌شود.</p>
	</form>
	<h2>شاخص‌ها</h2><p>تعداد منو و محصول بر اساس وضعیت فعلی است. رویدادها تا ۱۸۰ روز نگه‌داری می‌شوند. انتساب بر اساس اولین مسیر با رضایت کاربر است. بازگشت یعنی باز کردن تب منو در همان روز پس از ساخت.</p>
	<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:10px">
	<?php foreach ( sp_sm_metrics() as $label=>$value ) : ?><div class="card" style="margin:0;min-width:0"><?php echo esc_html( $label ); ?><h2><?php echo esc_html( sp_fa( $value ) ); ?></h2></div><?php endforeach; ?>
	</div>
	<h2>منوها، گزارش‌ها و بازخورد</h2><table class="widefat striped"><thead><tr><th>صاحب / لینک</th><th>وضعیت</th><th>گزارش</th><th>بازخورد</th><th>مدیریت</th></tr></thead><tbody>
	<?php foreach ( array_slice( $rows,0,50 ) as $r ) :
		$live = $r->active && ! $r->blocked && sp_sm_enabled( $r->owner ); ?>
		<tr><td><?php echo (int) $r->owner; ?> · <?php if ( $live ) : ?><a target="_blank" rel="noopener" href="<?php echo esc_url( sp_sm_url( $r->slug ) ); ?>"><?php echo esc_html( $r->slug ); ?></a><?php else : echo esc_html( $r->slug ); endif; ?></td>
		<td><?php echo $r->blocked ? 'مسدود' : ( $live ? 'فعال' : ( $r->published ? 'غیرفعال' : 'پیش‌نویس' ) ); ?></td>
		<td><?php echo (int) $r->reports; ?></td><td><?php echo $r->rating ? esc_html( sp_fa( $r->rating ).' از ۵ · '.$r->feedback ) : '—'; ?></td>
		<td><form method="post" action="<?php echo esc_url( $post ); ?>"><?php sp_sm_admin_fields(); ?>
		<input type="hidden" name="owner" value="<?php echo (int) $r->owner; ?>"><input type="hidden" name="revision" value="<?php echo (int) $r->revision; ?>">
		<button class="button" name="op" value="<?php echo $r->blocked ? 'release' : 'block'; ?>"><?php echo $r->blocked ? 'رفع مسدودی' : 'مسدود کن'; ?></button>
		<?php if ( $live ) : ?><button class="button" name="op" value="<?php echo $r->indexable ? 'hide' : 'index'; ?>"><?php echo $r->indexable ? 'لغو ایندکس' : 'تأیید ایندکس'; ?></button><?php endif; ?>
		<?php if ( $r->reports ) : ?><button class="button" name="op" value="review">گزارش‌ها بررسی شد</button><?php endif; ?>
		</form></td></tr>
	<?php endforeach; ?></tbody></table>
	<?php if ( $page > 1 ) echo '<a href="'.esc_url( add_query_arg( 'paged', $page-1 ) ).'">قبلی</a> ';
	if ( count( $rows ) > 50 ) echo '<a href="'.esc_url( add_query_arg( 'paged', $page+1 ) ).'">بعدی</a>'; ?>
	</div>
	<?php
}
