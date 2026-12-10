<?php
/**
 * آمار استفاده‌ی اعضای سودپز؛ فقط برای مدیران سایت قابل مشاهده است.
 * زمان حضور به‌صورت فعال (تب قابل‌مشاهده + تعامل اخیر) محاسبه می‌شود.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SP_UA_VERSION', '1.0.1' );

/** ساخت جدول رویدادها و پاک‌سازی دوره‌ای. */
function soodpaz_ua_install() {
	global $wpdb;
	$table   = $wpdb->prefix . 'sp_user_activity';
	$exists  = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	if ( get_option( 'sp_ua_db_version' ) === SP_UA_VERSION && $exists === $table ) {
		return;
	}
	$charset = $wpdb->get_charset_collate();
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$sql = "CREATE TABLE {$table} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		user_id bigint(20) unsigned NOT NULL,
		event_type varchar(40) NOT NULL,
		object_key varchar(100) NOT NULL DEFAULT '',
		object_name varchar(191) NOT NULL DEFAULT '',
		page varchar(191) NOT NULL DEFAULT '',
		details longtext NULL,
		created_at datetime NOT NULL,
		PRIMARY KEY  (id),
		KEY user_time (user_id,created_at),
		KEY type_time (event_type,created_at)
	) {$charset};";
	dbDelta( $sql );
	$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	if ( $exists === $table ) {
		update_option( 'sp_ua_db_version', SP_UA_VERSION, false );
	}
	if ( ! wp_next_scheduled( 'soodpaz_ua_cleanup' ) ) {
		wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'soodpaz_ua_cleanup' );
	}
}
add_action( 'init', 'soodpaz_ua_install', 1 );

/** رویدادهای قدیمی‌تر از ۱۸۰ روز پاک می‌شوند؛ جمع زمان حضور به‌صورت خلاصه باقی می‌ماند. */
function soodpaz_ua_cleanup() {
	global $wpdb;
	$table  = $wpdb->prefix . 'sp_user_activity';
	$cutoff = wp_date( 'Y-m-d H:i:s', current_time( 'timestamp', true ) - ( 180 * DAY_IN_SECONDS ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", $cutoff ) );
}
add_action( 'soodpaz_ua_cleanup', 'soodpaz_ua_cleanup' );

add_action( 'delete_user', function ( $user_id ) {
	global $wpdb;
	$table = $wpdb->prefix . 'sp_user_activity';
	$wpdb->delete( $table, array( 'user_id' => (int) $user_id ), array( '%d' ) );
}, 10, 1 );

/** جزئیات محدود و بی‌خطر رویداد؛ هیچ URL دارای query string یا اطلاعات حساس ذخیره نمی‌شود. */
function soodpaz_ua_clean_details( $details ) {
	if ( ! is_array( $details ) ) {
		return array();
	}
	$clean = array();
	foreach ( array( 'kitchen', 'custom', 'quantity', 'unit', 'recipe_name', 'ingredients_count' ) as $key ) {
		if ( ! array_key_exists( $key, $details ) ) {
			continue;
		}
		if ( 'custom' === $key ) {
			$clean[ $key ] = (bool) $details[ $key ];
		} elseif ( 'quantity' === $key ) {
			$clean[ $key ] = max( 0, (float) $details[ $key ] );
		} elseif ( 'ingredients_count' === $key ) {
			$clean[ $key ] = max( 0, (int) $details[ $key ] );
		} else {
			$clean[ $key ] = sanitize_text_field( (string) $details[ $key ] );
		}
	}
	return $clean;
}

/** ثبت یک رویداد برای یک عضو. */
function soodpaz_ua_log_event( $user_id, $event_type, $args = array() ) {
	global $wpdb;
	$allowed = array(
		'page_view', 'dashboard_viewed', 'recipe_saved', 'recipe_updated', 'recipe_deleted',
		'ingredient_added', 'ingredient_quantity_set', 'custom_ingredient_created',
		'custom_ingredient_renamed', 'bookmark_added', 'bookmark_removed', 'ingredient_suggested', 'ingredient_suggestion_approved',
	);
	if ( ! in_array( $event_type, $allowed, true ) ) {
		return false;
	}
	$table = $wpdb->prefix . 'sp_user_activity';
	$page  = isset( $args['page'] ) ? sanitize_text_field( (string) $args['page'] ) : '';
	$page  = substr( preg_replace( '/[^a-zA-Z0-9_\/-]/', '', $page ), 0, 191 );
	$wpdb->insert(
		$table,
		array(
			'user_id'     => (int) $user_id,
			'event_type'  => $event_type,
			'object_key'  => isset( $args['object_key'] ) ? substr( sanitize_text_field( (string) $args['object_key'] ), 0, 100 ) : '',
			'object_name' => isset( $args['object_name'] ) ? substr( sanitize_text_field( (string) $args['object_name'] ), 0, 191 ) : '',
			'page'        => $page,
			'details'     => wp_json_encode( soodpaz_ua_clean_details( $args['details'] ?? array() ), JSON_UNESCAPED_UNICODE ),
			'created_at'  => current_time( 'mysql' ),
		),
		array( '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
	);
	if ( 'page_view' === $event_type ) {
		update_user_meta( $user_id, '_sp_ua_page_views', (int) get_user_meta( $user_id, '_sp_ua_page_views', true ) + 1 );
		update_user_meta( $user_id, '_sp_ua_last_page', $page );
	}
	update_user_meta( $user_id, '_sp_ua_last_active', time() );
	return (bool) $wpdb->insert_id;
}

/** REST API داخلی؛ فقط کاربر واردشده و nonce معتبر می‌تواند برای حساب خودش ثبت کند. */
/** شناسه‌ی نشست فقط برای محدود کردن محاسبه‌ی زمان سمت سرور استفاده می‌شود. */
function soodpaz_ua_session_key( $user_id, $session_id ) {
	return 'sp_ua_hb_' . md5( (int) $user_id . '|' . $session_id );
}

function soodpaz_ua_valid_session_id( $session_id ) {
	return is_string( $session_id ) && (bool) preg_match( '/^[a-zA-Z0-9_-]{16,64}$/', $session_id );
}

/** REST API داخلی؛ nonce وردپرس و نشست سروری برای ثبت امن‌تر رویداد و زمان. */
add_action( 'rest_api_init', function () {
	register_rest_route( 'soodpaz/v1', '/analytics/event', array(
		'methods'             => 'POST',
		'permission_callback' => function () { return is_user_logged_in(); },
		'callback'            => function ( WP_REST_Request $request ) {
			$user_id = get_current_user_id();
			$type    = sanitize_key( (string) $request->get_param( 'event_type' ) );
			$session = (string) $request->get_param( 'session_id' );
			if ( 'page_view' === $type && soodpaz_ua_valid_session_id( $session ) ) {
				set_transient( soodpaz_ua_session_key( $user_id, $session ), time(), 2 * MINUTE_IN_SECONDS );
			}
			soodpaz_ua_log_event( $user_id, $type, array(
				'object_key'  => $request->get_param( 'object_key' ),
				'object_name' => $request->get_param( 'object_name' ),
				'page'        => $request->get_param( 'page' ),
				'details'     => $request->get_param( 'details' ),
			) );
			return array( 'ok' => true );
		},
	) );

	register_rest_route( 'soodpaz/v1', '/analytics/heartbeat', array(
		'methods'             => 'POST',
		'permission_callback' => function () { return is_user_logged_in(); },
		'callback'            => function ( WP_REST_Request $request ) {
			$user_id    = get_current_user_id();
			$session    = (string) $request->get_param( 'session_id' );
			$requested  = min( 30, max( 0, (int) $request->get_param( 'seconds' ) ) );
			$page       = isset( $request['page'] ) ? sanitize_text_field( (string) $request['page'] ) : '';
			$page       = substr( preg_replace( '/[^a-zA-Z0-9_\/-]/', '', $page ), 0, 191 );
			if ( ! soodpaz_ua_valid_session_id( $session ) ) {
				return array( 'ok' => true, 'counted' => 0 );
			}

			$key  = soodpaz_ua_session_key( $user_id, $session );
			$now  = time();
			$last = (int) get_transient( $key );
			// حتی heartbeat بدون فعالیت هم مبدأ زمانی را تازه می‌کند؛ زمان بیکاری شمرده نمی‌شود.
			set_transient( $key, $now, 2 * MINUTE_IN_SECONDS );
			$seconds = $last ? min( $requested, max( 0, min( 30, $now - $last ) ) ) : 0;

			if ( $seconds > 0 ) {
				$total = (int) get_user_meta( $user_id, '_sp_ua_total_seconds', true );
				update_user_meta( $user_id, '_sp_ua_total_seconds', $total + $seconds );
				$daily = get_user_meta( $user_id, '_sp_ua_daily_seconds', true );
				$daily = is_array( $daily ) ? $daily : array();
				$day   = wp_date( 'Y-m-d', $now );
				$daily[ $day ] = (int) ( $daily[ $day ] ?? 0 ) + $seconds;
				$cutoff = wp_date( 'Y-m-d', $now - ( 180 * DAY_IN_SECONDS ) );
				foreach ( $daily as $date => $value ) {
					if ( $date < $cutoff ) {
						unset( $daily[ $date ] );
					}
				}
				update_user_meta( $user_id, '_sp_ua_daily_seconds', $daily );
				update_user_meta( $user_id, '_sp_ua_last_active', $now );
				if ( $page ) {
					update_user_meta( $user_id, '_sp_ua_last_page', $page );
				}
			}
			return array( 'ok' => true, 'counted' => $seconds );
		},
	) );
} );

/** اطلاعات خلاصه برای فهرست کاربران. */
function soodpaz_ua_user_summary( $user_id ) {
	$daily = get_user_meta( $user_id, '_sp_ua_daily_seconds', true );
	$daily = is_array( $daily ) ? $daily : array();
	$store = function_exists( 'sp_user_store' ) ? sp_user_store( $user_id ) : array();
	return array(
		'total_seconds' => (int) get_user_meta( $user_id, '_sp_ua_total_seconds', true ),
		'days_active'   => count( array_filter( $daily ) ),
		'page_views'    => (int) get_user_meta( $user_id, '_sp_ua_page_views', true ),
		'last_active'   => (int) get_user_meta( $user_id, '_sp_ua_last_active', true ),
		'last_page'     => (string) get_user_meta( $user_id, '_sp_ua_last_page', true ),
		'recipes'       => isset( $store['recipes'] ) && is_array( $store['recipes'] ) ? count( $store['recipes'] ) : 0,
		'custom_ings'   => isset( $store['ings'] ) && is_array( $store['ings'] ) ? count( $store['ings'] ) : 0,
	);
}

/** شمارش رویدادهای مهم یک کاربر و مواد پرتکرار انتخاب‌شده. */
function soodpaz_ua_event_counts( $user_id ) {
	global $wpdb;
	$table = $wpdb->prefix . 'sp_user_activity';
	$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT event_type, COUNT(*) AS total FROM {$table} WHERE user_id = %d GROUP BY event_type", $user_id ), OBJECT_K );
	$counts = array();
	foreach ( (array) $rows as $type => $row ) {
		$counts[ $type ] = (int) $row->total;
	}
	$top = $wpdb->get_results( $wpdb->prepare( "SELECT object_name, COUNT(*) AS total FROM {$table} WHERE user_id = %d AND event_type = 'ingredient_added' AND object_name <> '' GROUP BY object_name ORDER BY total DESC LIMIT 8", $user_id ) );
	return array( 'counts' => $counts, 'top_ingredients' => $top );
}

/** نمایش زمان به شکل خوانا. */
function soodpaz_ua_duration( $seconds ) {
	$seconds = max( 0, (int) $seconds );
	$hours   = (int) floor( $seconds / HOUR_IN_SECONDS );
	$minutes = (int) floor( ( $seconds % HOUR_IN_SECONDS ) / MINUTE_IN_SECONDS );
	return function_exists( 'sp_fa' ) ? sp_fa( $hours ) . ' ساعت و ' . sp_fa( $minutes ) . ' دقیقه' : $hours . 'h ' . $minutes . 'm';
}

function soodpaz_ua_date( $timestamp ) {
	if ( ! $timestamp ) {
		return '—';
	}
	$date = wp_date( 'Y-m-d', (int) $timestamp );
	return function_exists( 'sp_jdate' ) ? sp_jdate( $date ) : wp_date( 'Y/m/d', (int) $timestamp );
}

/** استایل پنل کاربران؛ فونت‌های محلی خود سودپز. */
function soodpaz_ua_admin_styles() {
	$vazir   = esc_url( SP_URI . '/assets/fonts/Vazirmatn-var.woff2' );
	$estedad = esc_url( SP_URI . '/assets/fonts/Estedad-800.woff2' );
	return '<style>
		@font-face{font-family:Vazirmatn;src:url(' . $vazir . ') format("woff2");font-weight:100 900;font-display:swap}
		@font-face{font-family:"SP Display";src:url(' . $estedad . ') format("woff2");font-weight:800 900;font-display:swap}
		.sp-kova,.sp-kova button,.sp-kova input,.sp-kova select{font-family:Vazirmatn,Tahoma,sans-serif}
		.sp-kova h1,.sp-kova h2,.sp-kova h3,.sp-kova b.sp-ua-title{font-family:"SP Display",Vazirmatn,sans-serif}
		.sp-ua{margin-top:18px}.sp-ua__head{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:14px}
		.sp-ua__head h2{margin:0;font-size:17px}.sp-ua__muted{color:#77736c;font-size:12px}
		.sp-ua__stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;margin:12px 0}
		.sp-ua__stat{background:#f8f7f4;border:1px solid #ebe8e2;border-radius:15px;padding:13px}
		.sp-ua__stat b{display:block;font-size:20px;margin-bottom:3px}.sp-ua__stat small{color:#77736c;font-size:11px}
		.sp-ua__tools{display:flex;gap:8px;flex-wrap:wrap}.sp-ua__input{border:1px solid #e4e1da;background:#fff;border-radius:10px;padding:9px 12px;font:inherit;min-width:180px}
		.sp-ua__tablewrap{overflow:auto}.sp-ua__table{width:100%;border-collapse:collapse;font-size:12px;min-width:760px}
		.sp-ua__table th{background:#f5f4f1;color:#6b6964;text-align:right;font-size:11px;padding:11px 9px;white-space:nowrap}
		.sp-ua__table td{padding:11px 9px;border-bottom:1px solid #efede8;vertical-align:middle}
		.sp-ua__table a{color:#b84b26;font-weight:800;text-decoration:none}.sp-ua__table a:hover{text-decoration:underline}
		.sp-ua__pill{display:inline-block;padding:3px 8px;border-radius:999px;background:#f1eee8;color:#555;font-size:10px}
		.sp-ua__cards{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}
		.sp-ua__card{background:#fff;border:1px solid #ebe8e2;border-radius:16px;padding:14px;min-width:0}
		.sp-ua__card h3{font-size:14px;margin:0 0 8px}.sp-ua__card p{margin:0;color:#77736c;font-size:12px}
		.sp-ua__list{margin:0;padding:0;list-style:none;display:grid;gap:7px}.sp-ua__list li{padding:9px 10px;background:#f8f7f4;border-radius:10px;font-size:12px}
		.sp-ua__back{display:inline-flex;margin-bottom:12px;color:#b84b26;text-decoration:none;font-weight:800}
		.sp-ua__event{font-size:11px;color:#77736c}.sp-ua__section{margin-top:16px}
		@media(max-width:900px){.sp-ua__stats{grid-template-columns:repeat(2,minmax(0,1fr))}.sp-ua__cards{grid-template-columns:1fr}}
	</style>';
}

/** جدول کاربران در پایین نمای کلی. */
function soodpaz_ua_render_admin_section() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return '';
	}
	$users = get_users( array( 'orderby' => 'registered', 'order' => 'DESC', 'number' => 150 ) );
	$users = array_values( array_filter( $users, function ( $user ) { return ! user_can( $user, 'manage_options' ); } ) );
	$users = array_slice( $users, 0, 100 );
	$active = 0;
	$total_seconds = 0;
	foreach ( $users as $user ) {
		$s = soodpaz_ua_user_summary( $user->ID );
		if ( $s['total_seconds'] > 0 ) {
			$active++;
			$total_seconds += $s['total_seconds'];
		}
	}
	ob_start();
	echo soodpaz_ua_admin_styles(); // phpcs:ignore WordPress.Security.EscapeOutput
	?>
	<div class="sp-kova"><section class="sp-kv-card sp-ua">
		<div class="sp-ua__head">
			<div><h2>رفتار و میزان استفاده کاربران</h2><p class="sp-ua__muted">آمار از زمان فعال شدن این سیستم ثبت می‌شود؛ سابقه‌ی قبل از آن در دسترس نیست.</p></div>
			<div class="sp-ua__tools"><input class="sp-ua__input" type="search" id="spUaSearch" placeholder="جست‌وجوی نام یا ایمیل"><a class="sp-kv-btn sp-kv-btn--dark" href="<?php echo esc_url( admin_url( 'admin.php?page=sp-community-ingredients' ) ); ?>">بررسی پیشنهاد مواد</a><span class="sp-kv-pill">فقط مدیر سایت</span></div>
		</div>
		<div class="sp-ua__stats">
			<div class="sp-ua__stat"><b><?php echo esc_html( sp_fa( $active ) ); ?></b><small>کاربران دارای زمان فعالیت ثبت‌شده</small></div>
			<div class="sp-ua__stat"><b><?php echo esc_html( sp_fa( count( $users ) ) ); ?></b><small>کاربران نمایش‌داده‌شده (حداکثر ۱۰۰ نفر)</small></div>
			<div class="sp-ua__stat"><b><?php echo esc_html( soodpaz_ua_duration( $total_seconds ) ); ?></b><small>مجموع زمان فعال کاربران این فهرست</small></div>
			<div class="sp-ua__stat"><b><?php echo esc_html( sp_fa( array_sum( array_map( function ( $u ) { return soodpaz_ua_user_summary( $u->ID )['page_views']; }, $users ) ) ) ); ?></b><small>بازدید صفحات ثبت‌شده</small></div>
		</div>
		<div class="sp-ua__tablewrap">
			<table class="sp-ua__table" id="spUaTable">
				<thead><tr><th>کاربر</th><th>عضویت</th><th>آخرین فعالیت</th><th>زمان حضور فعال</th><th>روزهای فعال</th><th>بازدید صفحه</th><th>دستورها</th><th>مواد اختصاصی</th><th>جزئیات</th></tr></thead>
				<tbody>
				<?php foreach ( $users as $user ) : $s = soodpaz_ua_user_summary( $user->ID ); ?>
					<tr data-search="<?php echo esc_attr( strtolower( $user->display_name . ' ' . $user->user_email ) ); ?>">
						<td><b><?php echo esc_html( $user->display_name ); ?></b><br><span class="sp-ua__muted"><?php echo esc_html( $user->user_email ); ?></span></td>
						<td><?php echo esc_html( soodpaz_ua_date( strtotime( $user->user_registered ) ) ); ?></td>
						<td><?php echo esc_html( $s['last_active'] ? soodpaz_ua_date( $s['last_active'] ) : 'هنوز ثبت نشده' ); ?></td>
						<td><?php echo esc_html( soodpaz_ua_duration( $s['total_seconds'] ) ); ?></td>
						<td><?php echo esc_html( sp_fa( $s['days_active'] ) ); ?></td>
						<td><?php echo esc_html( sp_fa( $s['page_views'] ) ); ?></td>
						<td><?php echo esc_html( sp_fa( $s['recipes'] ) ); ?></td>
						<td><?php echo esc_html( sp_fa( $s['custom_ings'] ) ); ?></td>
						<td><a href="<?php echo esc_url( admin_url( 'admin.php?page=soodpaz-usage&sp_user=' . (int) $user->ID ) ); ?>">مشاهده پروفایل ←</a></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
	</section></div>
	<script>
	(function(){var i=document.getElementById('spUaSearch'),t=document.getElementById('spUaTable');if(!i||!t)return;i.addEventListener('input',function(){var q=i.value.toLowerCase().trim();t.querySelectorAll('tbody tr').forEach(function(r){r.style.display=!q||r.getAttribute('data-search').indexOf(q)!==-1?'':'none';});});})();
	</script>
	<?php
	return ob_get_clean();
}

/** جزئیات و پیش‌نمایش فقط‌خواندنی داشبورد یک عضو. */
function soodpaz_ua_render_user_detail( $user_id ) {
	if ( ! current_user_can( 'manage_options' ) ) {
		return '';
	}
	$user = get_userdata( (int) $user_id );
	if ( ! $user ) {
		return '<div class="notice notice-error"><p>کاربر پیدا نشد.</p></div>';
	}
	$summary = soodpaz_ua_user_summary( $user_id );
	$event_stats = soodpaz_ua_event_counts( $user_id );
	$event_counts = $event_stats['counts'];
	$store   = function_exists( 'sp_user_store' ) ? sp_user_store( $user_id ) : array();
	$recipes = isset( $store['recipes'] ) && is_array( $store['recipes'] ) ? $store['recipes'] : array();
	$custom  = isset( $store['ings'] ) && is_array( $store['ings'] ) ? $store['ings'] : array();
	$price_overrides = isset( $store['prices'] ) && is_array( $store['prices'] ) ? $store['prices'] : array();
	$builtins = function_exists( 'sp_ingredients' ) ? sp_ingredients() : array();
	global $wpdb;
	$events_table = $wpdb->prefix . 'sp_user_activity';
	$events = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$events_table} WHERE user_id = %d ORDER BY created_at DESC LIMIT 100", $user_id ) );
	$event_labels = array(
		'page_view' => 'بازدید صفحه', 'dashboard_viewed' => 'مشاهده داشبورد',
		'recipe_saved' => 'ذخیره دستور', 'recipe_updated' => 'ویرایش دستور', 'recipe_deleted' => 'حذف دستور',
		'ingredient_added' => 'افزودن ماده به دستور', 'ingredient_quantity_set' => 'ثبت مقدار ماده',
		'custom_ingredient_created' => 'ساخت ماده اختصاصی', 'custom_ingredient_renamed' => 'تغییر نام ماده اختصاصی',
		'bookmark_added' => 'ذخیره مطلب', 'bookmark_removed' => 'برداشتن مطلب از ذخیره‌ها',
		'ingredient_suggested' => 'پیشنهاد ماده برای کتابخانه', 'ingredient_suggestion_approved' => 'تأیید ماده پیشنهادی',
	);
	$plan = function_exists( 'sp_dash_plan' ) ? sp_dash_plan( $user_id ) : array( 'label' => 'نامشخص' );
	$saved_posts = function_exists( 'sp_saved_posts' ) ? sp_saved_posts( $user_id ) : array();
	ob_start();
	echo soodpaz_ua_admin_styles(); // phpcs:ignore WordPress.Security.EscapeOutput
	?>
	<div class="sp-kova" style="background:#f3f2ee;padding:22px;border-radius:22px;direction:rtl;text-align:right">
		<a class="sp-ua__back" href="<?php echo esc_url( admin_url( 'admin.php?page=soodpaz-usage' ) ); ?>">← بازگشت به نمای کلی</a>
		<div class="sp-ua__head"><div><h1 style="font-size:22px;margin:0 0 5px">پروفایل فعالیت کاربر</h1><p class="sp-ua__muted"><?php echo esc_html( $user->display_name . ' · ' . $user->user_email ); ?></p></div><span class="sp-kv-pill">نمای فقط‌خواندنی</span></div>
		<div class="sp-ua__stats">
			<div class="sp-ua__stat"><b><?php echo esc_html( soodpaz_ua_duration( $summary['total_seconds'] ) ); ?></b><small>زمان حضور فعال</small></div>
			<div class="sp-ua__stat"><b><?php echo esc_html( sp_fa( $summary['days_active'] ) ); ?></b><small>روزهای فعال</small></div>
			<div class="sp-ua__stat"><b><?php echo esc_html( sp_fa( $summary['page_views'] ) ); ?></b><small>بازدید صفحه</small></div>
			<div class="sp-ua__stat"><b><?php echo esc_html( soodpaz_ua_date( $summary['last_active'] ) ); ?></b><small>آخرین فعالیت</small></div>
			<div class="sp-ua__stat"><b><?php echo esc_html( sp_fa( count( $recipes ) ) ); ?></b><small>دستورهای ذخیره‌شده</small></div>
			<div class="sp-ua__stat"><b><?php echo esc_html( sp_fa( count( $custom ) ) ); ?></b><small>مواد اختصاصی فعلی</small></div>
			<div class="sp-ua__stat"><b><?php echo esc_html( $plan['label'] ?? 'نامشخص' ); ?></b><small>وضعیت اشتراک</small></div>
			<div class="sp-ua__stat"><b><?php echo esc_html( soodpaz_ua_date( strtotime( $user->user_registered ) ) ); ?></b><small>تاریخ عضویت</small></div>
		</div>

		<section class="sp-ua__section">
			<div class="sp-ua__head"><h2>میزان استفاده از امکانات</h2><span class="sp-ua__muted">رویدادهای ثبت‌شده از زمان فعال‌سازی</span></div>
			<div class="sp-ua__stats">
				<div class="sp-ua__stat"><b><?php echo esc_html( sp_fa( $event_counts['recipe_saved'] ?? 0 ) ); ?></b><small>دستورهای ذخیره‌شده</small></div>
				<div class="sp-ua__stat"><b><?php echo esc_html( sp_fa( $event_counts['recipe_updated'] ?? 0 ) ); ?></b><small>ویرایش دستور</small></div>
				<div class="sp-ua__stat"><b><?php echo esc_html( sp_fa( $event_counts['ingredient_added'] ?? 0 ) ); ?></b><small>افزودن ماده به دستور</small></div>
				<div class="sp-ua__stat"><b><?php echo esc_html( sp_fa( $event_counts['ingredient_quantity_set'] ?? 0 ) ); ?></b><small>ثبت مقدار مواد</small></div>
				<div class="sp-ua__stat"><b><?php echo esc_html( sp_fa( $event_counts['custom_ingredient_created'] ?? 0 ) ); ?></b><small>ساخت ماده اختصاصی</small></div>
				<div class="sp-ua__stat"><b><?php echo esc_html( sp_fa( $event_counts['bookmark_added'] ?? 0 ) ); ?></b><small>ذخیره مطلب مجله</small></div>
				<div class="sp-ua__stat"><b><?php echo esc_html( sp_fa( $event_counts['ingredient_suggested'] ?? 0 ) ); ?></b><small>پیشنهاد ماده به کتابخانه</small></div>
				<div class="sp-ua__stat"><b><?php echo esc_html( sp_fa( $event_counts['ingredient_suggestion_approved'] ?? 0 ) ); ?></b><small>پیشنهادهای تأییدشده</small></div>
			</div>
			<div class="sp-ua__cards">
				<div class="sp-ua__card"><h3>مواد پرتکرار اضافه‌شده به دستورها</h3>
					<?php if ( $event_stats['top_ingredients'] ) : ?><ul class="sp-ua__list"><?php foreach ( $event_stats['top_ingredients'] as $ing ) : ?><li><?php echo esc_html( $ing->object_name ); ?> <b>· <?php echo esc_html( sp_fa( $ing->total ) ); ?> بار</b></li><?php endforeach; ?></ul><?php else : ?><p>هنوز ماده‌ای به‌صورت رویداد ثبت نشده است.</p><?php endif; ?>
				</div>
			</div>
		</section>

		<section class="sp-ua__section">
			<div class="sp-ua__head"><h2>پیش‌نمایش داشبورد و دستورهای کاربر</h2><span class="sp-ua__muted">اطلاعات خصوصی؛ فقط مدیر سایت</span></div>
			<div class="sp-ua__cards">
				<div class="sp-ua__card"><h3>دستورهای ذخیره‌شده</h3>
					<?php if ( $recipes ) : ?><ul class="sp-ua__list">
						<?php foreach ( $recipes as $recipe_id => $recipe ) :
							$items = isset( $recipe['items'] ) && is_array( $recipe['items'] ) ? $recipe['items'] : array();
							$names = array();
							foreach ( $items as $item ) {
								$key = (string) ( $item['k'] ?? '' );
								if ( 0 === strpos( $key, 'c:' ) ) {
									$ing = $custom[ substr( $key, 2 ) ] ?? array();
								} else {
									$ing = $builtins[ $key ] ?? array();
								}
								$quantity = isset( $item['q'] ) && '' !== (string) $item['q'] ? ' (' . sp_fa( (float) $item['q'], false ) . ' ' . ( $item['u'] ?? '' ) . ')' : '';
								$names[] = ( $ing['name'] ?? $key ) . $quantity;
							}
							?>
							<li><b><?php echo esc_html( $recipe['name'] ?? 'بدون نام' ); ?></b> <span class="sp-ua__pill"><?php echo esc_html( ( $recipe['kitchen'] ?? 'sweet' ) === 'food' ? 'غذای خانگی' : 'کیک و شیرینی' ); ?></span><br><span class="sp-ua__muted"><?php echo esc_html( implode( '، ', $names ) ); ?></span><?php if ( ! empty( $recipe['sum']['c'] ) ) : ?><br><span class="sp-ua__muted">تمام‌شده: <?php echo esc_html( sp_fa( $recipe['sum']['c'] ) ); ?> تومان · قیمت پیشنهادی: <?php echo esc_html( sp_fa( $recipe['sum']['p'] ?? 0 ) ); ?> تومان</span><?php endif; ?></li>
						<?php endforeach; ?>
					</ul><?php else : ?><p>هنوز دستوری ذخیره نشده است.</p><?php endif; ?>
				</div>
				<div class="sp-ua__card"><h3>مواد غذایی اختصاصی که کاربر ساخته</h3>
					<?php if ( $custom ) : ?><ul class="sp-ua__list"><?php foreach ( $custom as $id => $ing ) : ?><li><b><?php echo esc_html( $ing['name'] ?? 'بدون نام' ); ?></b><span class="sp-ua__muted"> · <?php echo esc_html( $ing['unit'] ?? 'واحد نامشخص' ); ?></span></li><?php endforeach; ?></ul><?php else : ?><p>ماده اختصاصی ثبت نکرده است.</p><?php endif; ?>
				</div>
				<div class="sp-ua__card"><h3>قیمت‌های شخصی ثبت‌شده</h3>
					<?php if ( $price_overrides ) : ?><ul class="sp-ua__list"><?php foreach ( $price_overrides as $key => $price ) : $ing = $builtins[ $key ] ?? array(); ?><li><b><?php echo esc_html( $ing['name'] ?? $key ); ?></b><span class="sp-ua__muted"> · <?php echo esc_html( sp_fa( (float) $price ) ); ?> تومان</span></li><?php endforeach; ?></ul><?php else : ?><p>قیمت شخصی جداگانه‌ای ثبت نکرده است.</p><?php endif; ?>
				</div>
				<div class="sp-ua__card"><h3>فعالیت‌های داشبورد</h3><ul class="sp-ua__list">
					<li>مطالب ذخیره‌شده: <b><?php echo esc_html( sp_fa( count( $saved_posts ) ) ); ?></b></li>
					<li>آخرین صفحه: <b><?php echo esc_html( $summary['last_page'] ?: '—' ); ?></b></li>
					<li>وضعیت اشتراک: <b><?php echo esc_html( $plan['label'] ?? 'نامشخص' ); ?></b></li>
				</ul></div>
			</div>
		</section>

		<section class="sp-ua__section">
			<div class="sp-ua__head"><h2>تاریخچه رویدادها</h2><span class="sp-ua__muted">آخرین ۱۰۰ رویداد · نگهداری رویدادها تا ۱۸۰ روز</span></div>
			<div class="sp-ua__tablewrap"><table class="sp-ua__table"><thead><tr><th>رویداد</th><th>شرح</th><th>جزئیات</th><th>صفحه</th><th>زمان</th></tr></thead><tbody>
			<?php if ( $events ) : foreach ( $events as $event ) :
				$details = json_decode( (string) $event->details, true );
				$details = is_array( $details ) ? $details : array();
				$desc = $event->object_name ?: ( $event->page ?: '—' );
				$extra = array();
				if ( isset( $details['recipe_name'] ) && $details['recipe_name'] ) $extra[] = 'دستور: ' . $details['recipe_name'];
				if ( isset( $details['quantity'] ) && $details['quantity'] > 0 ) $extra[] = 'مقدار: ' . sp_fa( $details['quantity'], false ) . ' ' . ( $details['unit'] ?? '' );
				if ( ! empty( $details['custom'] ) ) $extra[] = 'ماده اختصاصی';
				?>
				<tr><td><span class="sp-ua__pill"><?php echo esc_html( $event_labels[ $event->event_type ] ?? $event->event_type ); ?></span></td><td><?php echo esc_html( $desc ); ?></td><td><?php echo esc_html( implode( ' · ', $extra ) ?: '—' ); ?></td><td><?php echo esc_html( $event->page ?: '—' ); ?></td><td><?php $event_date = substr( (string) $event->created_at, 0, 10 ); $event_time = substr( (string) $event->created_at, 11, 5 ); echo esc_html( function_exists( 'sp_jdate' ) ? sp_jdate( $event_date ) . ' ' . $event_time : $event->created_at ); ?></td></tr>
			<?php endforeach; else : ?><tr><td colspan="5">هنوز رویدادی ثبت نشده است.</td></tr><?php endif; ?>
			</tbody></table></div>
		</section>
	</div>
	<?php
	return ob_get_clean();
}


/** زیرمنوی مستقل برای فهرست و پروفایل جزئیات کاربران. */
add_action( 'admin_menu', function () {
	add_submenu_page(
		'soodpaz-overview',
		'رفتار کاربران سودپز',
		'رفتار کاربران',
		'manage_options',
		'soodpaz-usage',
		function () {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( 'دسترسی غیرمجاز.' );
			}
			$user_id = isset( $_GET['sp_user'] ) ? absint( $_GET['sp_user'] ) : 0;
			echo '<div class="wrap">' . ( $user_id ? soodpaz_ua_render_user_detail( $user_id ) : soodpaz_ua_render_admin_section() ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
	);
}, 99 );
