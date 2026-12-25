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

/** گزارش خواندنی رفتار: داده‌های فعلی، رویدادهای بازه و زمان فعال روزانه جدا می‌مانند. */
function soodpaz_ua_filter_options() {
	return array(
		'period'  => array( '7'=>'۷ روز', '14'=>'۱۴ روز', '30'=>'۳۰ روز', '60'=>'۶۰ روز', '90'=>'۹۰ روز' ),
		'segment' => array( 'all'=>'همه کسب‌وکارها', 'sweet'=>'قناد خانگی', 'food'=>'آشپز خانگی', 'both'=>'هر دو', 'other'=>'سایر', 'unknown'=>'نامشخص' ),
		'plan'    => array( 'all'=>'همه اشتراک‌ها', 'free'=>'رایگان', 'trial'=>'آزمایشی', 'pro'=>'پرو' ),
		'status'  => array( 'all'=>'همه کاربران', 'active'=>'فعال در بازه', 'returning'=>'فعال در دو روز یا بیشتر', 'new'=>'عضو جدید در بازه', 'inactive'=>'بدون فعالیت در بازه', 'no_recipe'=>'بدون دستور ذخیره‌شده', 'has_recipe'=>'دارای دستور ذخیره‌شده', 'no_activity'=>'بدون سابقه فعالیت ثبت‌شده' ),
		'sort'    => array( 'registered'=>'جدیدترین عضویت', 'last_active'=>'آخرین فعالیت', 'seconds'=>'بیشترین زمان فعال', 'days'=>'بیشترین روز فعال', 'views'=>'بیشترین بازدید', 'saves'=>'بیشترین ذخیره در بازه', 'recipes'=>'بیشترین دستور فعلی' ),
	);
}
function soodpaz_ua_filters( $raw ) {
	$defaults = array( 'period'=>'30', 'segment'=>'all', 'plan'=>'all', 'status'=>'all', 'sort'=>'registered' );
	foreach ( soodpaz_ua_filter_options() as $key=>$options ) {
		$v = isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ? sanitize_key( (string) $raw[ $key ] ) : '';
		if ( isset( $options[ $v ] ) ) $defaults[ $key ] = $v;
	}
	$defaults['q'] = isset( $raw['q'] ) && is_string( $raw['q'] ) ? sanitize_text_field( wp_unslash( $raw['q'] ) ) : '';
	$defaults['q'] = function_exists( 'mb_substr' ) ? mb_substr( $defaults['q'], 0, 100 ) : substr( $defaults['q'], 0, 100 );
	$defaults['uapage'] = isset( $raw['uapage'] ) && is_scalar( $raw['uapage'] ) ? max( 1, absint( $raw['uapage'] ) ) : 1;
	return $defaults;
}
function soodpaz_ua_window( $days, $now ) {
	$days = in_array( (int) $days, array( 7,14,30,60,90 ), true ) ? (int) $days : 30;
	$today = $now->setTime( 0, 0, 0 );
	$start = $today->modify( '-'.( $days-1 ).' days' );
	$earlier = $start->modify( '-'.$days.' days' );
	return array(
		'start'=>$start->format( 'Y-m-d' ), 'previous'=>$earlier->format( 'Y-m-d' ),
		'end'=>$today->modify( '+1 day' )->format( 'Y-m-d' ), 'today'=>$today->format( 'Y-m-d' ), 'days'=>$days,
	);
}
/** همان طبقه‌بندی پلن موجود، بدون ایجاد یا تغییر متای شروع آزمایش. */
function soodpaz_ua_plan_readonly( $uid, $registered, $now ) {
	if ( (int) get_user_meta( $uid, 'sp_pro_until', true ) > $now ) return 'pro';
	if ( get_user_meta( $uid, 'sp_admin_force_free', true ) ) return 'free';
	$trial_start = (int) get_user_meta( $uid, 'sp_trial_start', true );
	if ( ! $trial_start ) $trial_start = max( $registered ?: $now, (int) get_option( 'sp_plans_since', $now ) );
	return $now < $trial_start + sp_trial_days() * DAY_IN_SECONDS ? 'trial' : 'free';
}
/** رویدادهایی که واقعاً رفتار کاربر هستند؛ تأیید پرداخت/ماده توسط مدیر را فعالیت کاربر نمی‌شماریم. */
function soodpaz_ua_report_event_days( $window, $user_id = 0 ) {
	global $wpdb;
	$table = $wpdb->prefix.'sp_user_activity';
	$scope = $user_id ? $wpdb->prepare( ' AND user_id=%d', (int) $user_id ) : '';
	// created_at و daily_seconds هر دو با تاریخ محلی وردپرس ثبت می‌شوند.
	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT user_id, DATE(created_at) AS day, COUNT(*) AS hits,
		SUM(event_type='page_view') AS views,
		SUM(event_type='recipe_saved') AS saves,
		SUM(event_type='recipe_updated') AS edits,
		SUM(event_type='page_view' AND page='calculator') AS calculator,
		SUM(event_type='dashboard_viewed' OR (event_type='page_view' AND page='dashboard')) AS dashboard,
		SUM(event_type='ingredient_added') AS ingredients,
		SUM(event_type='custom_ingredient_created') AS custom,
		SUM(event_type='bookmark_added') AS bookmarks,
		SUM(event_type='sales_menu_feature_viewed') AS menu
		FROM {$table} WHERE user_id>0{$scope} AND created_at >= %s AND created_at < %s
		AND event_type IN ('page_view','dashboard_viewed','recipe_saved','recipe_updated','recipe_deleted',
		'ingredient_added','ingredient_quantity_set','custom_ingredient_created','custom_ingredient_renamed',
		'bookmark_added','bookmark_removed','ingredient_suggested','sales_menu_feature_viewed','sales_menu_creation_started',
		'sales_menu_share_clicked','sales_menu_link_copied')
		GROUP BY user_id, DATE(created_at)", $window['previous'].' 00:00:00', $window['end'].' 00:00:00'
	), ARRAY_A );
	if ( ! is_array( $rows ) || $wpdb->last_error ) return null;
	$by_user = array();
	foreach ( $rows as $r ) $by_user[ (int) $r['user_id'] ][ $r['day'] ] = $r;
	return $by_user;
}
/** محورهای گزارش، هر حساب فقط یک‌بار در شمارش روزانه و کاربر فعال. */
function soodpaz_ua_zero_period() {
	return array( 'seconds'=>0, 'days'=>0, 'views'=>0, 'saves'=>0, 'edits'=>0, 'calculator'=>0, 'dashboard'=>0, 'ingredients'=>0, 'custom'=>0, 'bookmarks'=>0, 'menu'=>0 );
}
function soodpaz_ua_user_periods( $daily, $events, $window ) {
	$now = soodpaz_ua_zero_period(); $previous = soodpaz_ua_zero_period(); $active_days = array();
	foreach ( array_unique( array_merge( array_keys( (array) $daily ), array_keys( (array) $events ) ) ) as $d ) {
		if ( ! is_string( $d ) || $d < $window['previous'] || $d >= $window['end'] ) continue;
		$second = max( 0, (int) ( $daily[ $d ] ?? 0 ) );
		$ev = $events[ $d ] ?? array();
		if ( $d >= $window['start'] ) {
			$bucket =& $now;
		} else {
			$bucket =& $previous;
		}
		$bucket['seconds'] += $second;
		if ( $second || (int) ( $ev['hits'] ?? 0 ) ) {
			$bucket['days']++;
			if ( $d >= $window['start'] ) $active_days[$d] = true;
		}
		foreach ( array( 'views','saves','edits','calculator','dashboard','ingredients','custom','bookmarks','menu' ) as $metric ) $bucket[$metric] += max( 0, (int) ( $ev[$metric] ?? 0 ) );
		unset( $bucket );
	}
	return array( 'now'=>$now,'previous'=>$previous,'active_days'=>$active_days );
}
function soodpaz_ua_report( $filters ) {
	$now = current_datetime();
	$w = soodpaz_ua_window( $filters['period'], $now );
	$data = soodpaz_ua_report_event_days( $w );
	$available = is_array( $data );
	$data = $data ?? array();
	$trend = array();
	for ( $d = new DateTimeImmutable( $w['start'], wp_timezone() ); $d->format('Y-m-d') < $w['end']; $d = $d->modify('+1 day') ) $trend[$d->format('Y-m-d')] = array( 'active'=>0,'new'=>0 );
	$tot = array( 'members'=>0,'new'=>0,'active'=>0,'returning'=>0,'seconds'=>0,'timed'=>0,'views'=>0,'saves'=>0,'savers'=>0,'new_saved'=>0,'current_recipes'=>0,'current_recipe_users'=>0,'lifetime_seconds'=>0,'lifetime_views'=>0,'lifetime_timed'=>0,'previous_active'=>0,'previous_new'=>0,'previous_seconds'=>0,'previous_views'=>0,'previous_saves'=>0 );
	$features = array( 'calculator'=>0,'dashboard'=>0,'saves'=>0,'edits'=>0,'ingredients'=>0,'custom'=>0,'bookmarks'=>0,'menu'=>0 );
	$rows = array();
	// Bounded user queries and bulk metadata cache: no hard-coded limit of 100 accounts.
	for ( $offset=0;; $offset+=200 ) {
		$users = get_users( array( 'orderby'=>'ID','order'=>'ASC','number'=>200,'offset'=>$offset,'count_total'=>false ) );
		if ( ! $users ) break;
		update_meta_cache( 'user', wp_list_pluck( $users, 'ID' ) );
		foreach ( $users as $user ) {
			if ( user_can( $user, 'manage_options' ) ) continue;
			$uid = (int) $user->ID;
			$registered = (int) strtotime( $user->user_registered.' UTC' );
			$reg_day = $registered ? wp_date( 'Y-m-d', $registered ) : '';
			$segment = function_exists( 'sp_v1_segment' ) ? sp_v1_segment( $uid ) : 'unknown';
			$plan = soodpaz_ua_plan_readonly( $uid, $registered, $now->getTimestamp() );
			if ( 'all' !== $filters['segment'] && $filters['segment'] !== $segment ) continue;
			if ( 'all' !== $filters['plan'] && $filters['plan'] !== $plan ) continue;
			$daily = get_user_meta( $uid, '_sp_ua_daily_seconds', true );
			$daily = is_array( $daily ) ? $daily : array();
			$s = soodpaz_ua_user_summary( $uid );
			$p = soodpaz_ua_user_periods( $daily, $data[$uid] ?? array(), $w );
			$n = $p['now']; $pr = $p['previous'];
			$new = $reg_day >= $w['start'] && $reg_day < $w['end'];
			$tot['members']++;
			$tot['new'] += (int) $new;
			$tot['previous_new'] += (int) ( $reg_day >= $w['previous'] && $reg_day < $w['start'] );
			$tot['active'] += (int) ( $n['days'] > 0 );
			$tot['previous_active'] += (int) ( $pr['days'] > 0 );
			$tot['returning'] += (int) ( $n['days'] >= 2 );
			$tot['timed'] += (int) ( $n['seconds'] > 0 );
			$tot['savers'] += (int) ( $n['saves'] > 0 );
			$tot['new_saved'] += (int) ( $new && $n['saves'] > 0 );
			$tot['current_recipes'] += $s['recipes'];
			$tot['lifetime_seconds'] += $s['total_seconds'];
			$tot['lifetime_views'] += $s['page_views'];
			$tot['lifetime_timed'] += (int) ( $s['total_seconds'] > 0 );
			$tot['current_recipe_users'] += (int) ( $s['recipes'] > 0 );
			foreach ( array( 'seconds','views','saves' ) as $key ) {
				$tot[$key] += $n[$key]; $tot['previous_'.$key] += $pr[$key];
			}
			foreach ( $features as $key=>$value ) $features[$key] += (int) ( $n[$key] > 0 );
			if ( $new && isset( $trend[$reg_day] ) ) $trend[$reg_day]['new']++;
			foreach ( $p['active_days'] as $day=>$unused ) if ( isset( $trend[$day] ) ) $trend[$day]['active']++;
			$rows[] = array( 'id'=>$uid,'name'=>$user->display_name,'email'=>$user->user_email,'registered'=>$registered,'last_active'=>$s['last_active'],'segment'=>$segment,'plan'=>$plan,'new'=>$new,'recipes'=>$s['recipes'],'custom_ings'=>$s['custom_ings'],'lifetime_seconds'=>$s['total_seconds'],'lifetime_views'=>$s['page_views'] ) + $n;
		}
		if ( count( $users ) < 200 ) break;
	}
	return compact( 'w','available','trend','tot','features','rows' );
}
function soodpaz_ua_filtered_rows( $rows, $f ) {
	$rows = array_values( array_filter( $rows, function( $r ) use ( $f ) {
		if ( $f['q'] !== '' && false === stripos( $r['name'].' '.$r['email'].' '.$r['id'], $f['q'] ) ) return false;
		switch ( $f['status'] ) {
			case 'active': return $r['days'] > 0;
			case 'returning': return $r['days'] >= 2;
			case 'new': return $r['new'];
			case 'inactive': return $r['days'] === 0;
			case 'no_recipe': return $r['recipes'] === 0;
			case 'has_recipe': return $r['recipes'] > 0;
			case 'no_activity': return $r['last_active'] === 0 && $r['days'] === 0;
		}
		return true;
	} ) );
	$key = $f['sort'];
	usort( $rows, function( $a, $b ) use ( $key ) {
		return ( $b[$key] <=> $a[$key] ) ?: ( $b['id'] <=> $a['id'] );
	} );
	return $rows;
}
function soodpaz_ua_percent( $n, $d ) {
	return $d ? strtr( number_format( 100*$n/$d, 1, '٫', '' ), array( '0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹' ) ).'٪' : '—';
}
function soodpaz_ua_day_label( $d ) {
	return function_exists( 'sp_jdate' ) ? sp_jdate( $d ) : str_replace( '-', '/', $d );
}
function soodpaz_ua_delta( $value, $prev ) {
	$diff = $value - $prev;
	return ( $diff > 0 ? '+' : ( $diff < 0 ? '−' : '' ) ).sp_fa( abs( $diff ) );
}
function soodpaz_ua_select( $key, $value ) {
	foreach ( soodpaz_ua_filter_options()[$key] as $v=>$label ) {
		echo '<option value="'.esc_attr( $v ).'" '.selected( (string) $value, (string) $v, false ).'>'.esc_html( $label ).'</option>';
	}
}
/** خروجی تحلیلی فقط برای مدیر؛ شناسه و شمارش‌ها، بدون نام، ایمیل، متن دستور یا قیمت. */
add_action( 'admin_post_sp_ua_export', function() {
	if ( ! current_user_can( 'manage_options' ) ) wp_die( 'دسترسی غیرمجاز.', '', array( 'response'=>403 ) );
	check_admin_referer( 'sp_ua_export' );
	$f = soodpaz_ua_filters( $_POST );
	$report = soodpaz_ua_report( $f );
	if ( ! $report['available'] ) wp_die( 'رویدادها در دسترس نیستند؛ خروجی ناقص ارائه نمی‌شود.' );
	$kind = isset( $_POST['kind'] ) && 'daily' === $_POST['kind'] ? 'daily' : 'users';
	nocache_headers();
	header( 'Content-Type: text/csv; charset=UTF-8' );
	header( 'Content-Disposition: attachment; filename="soodpaz-usage-'.$kind.'-'.$report['w']['today'].'.csv"' );
	$out = fopen( 'php://output', 'w' );
	fwrite( $out, "\xEF\xBB\xBF" );
	if ( 'daily' === $kind ) {
		fputcsv( $out, array( 'date_local','active_users','new_registrations','segment_current','plan_current' ) );
		foreach ( $report['trend'] as $day=>$d ) fputcsv( $out, array( $day,$d['active'],$d['new'],$f['segment'],$f['plan'] ) );
	} else {
		fputcsv( $out, array( 'period_start_local','period_end_local_inclusive','user_id','registered_utc','last_active_utc','segment_current','plan_current','active_seconds','active_days','page_views','recipe_save_events','recipe_edit_events','recipes_current','custom_ingredients_current','lifetime_active_seconds','lifetime_page_views' ) );
		foreach ( soodpaz_ua_filtered_rows( $report['rows'], $f ) as $r ) fputcsv( $out, array( $report['w']['start'],$report['w']['today'],$r['id'],$r['registered'] ? gmdate( 'Y-m-d H:i:s', $r['registered'] ) : '',$r['last_active'] ? gmdate( 'Y-m-d H:i:s',$r['last_active'] ) : '',$r['segment'],$r['plan'],$r['seconds'],$r['days'],$r['views'],$r['saves'],$r['edits'],$r['recipes'],$r['custom_ings'],$r['lifetime_seconds'],$r['lifetime_views'] ) );
	}
	fclose( $out );
	exit;
} );

/** داشبورد تحلیل رفتار کاربران؛ داده‌ها فقط برای مدیر سایت و بدون تغییر در ثبت رویداد. */
function soodpaz_ua_render_admin_section() {
	if ( ! current_user_can( 'manage_options' ) ) return '';
	$f = soodpaz_ua_filters( $_GET );
	$r = soodpaz_ua_report( $f );
	$w = $r['w']; $t = $r['tot'];
	$rows = soodpaz_ua_filtered_rows( $r['rows'], $f );
	$per_page = 40;
	$pages = max( 1, (int) ceil( count($rows)/$per_page ) );
	$page = min( $f['uapage'], $pages );
	$shown = array_slice( $rows, ( $page-1 )*$per_page, $per_page );
	$options = soodpaz_ua_filter_options();
	$feature_labels = array( 'calculator'=>'مشاهده ماشین‌حساب','dashboard'=>'مشاهده داشبورد','saves'=>'ذخیره دستور','edits'=>'ویرایش دستور','ingredients'=>'افزودن ماده به دستور','custom'=>'ساخت ماده اختصاصی','bookmarks'=>'ذخیره مطلب مجله','menu'=>'مشاهده قابلیت منوی فروش' );
	$max_chart = 1;
	foreach ( $r['trend'] as $point ) $max_chart = max( $max_chart, $point['active'], $point['new'] );
	$base_url = admin_url( 'admin.php?page=soodpaz-usage' );
	$args = $f; unset( $args['uapage'] );
	$kpis = array(
		array( 'label'=>'کاربران فعال','value'=>sp_fa( $t['active'] ),'desc'=>sp_fa( $t['members'] ).' حساب واجد فیلتر · '.soodpaz_ua_percent( $t['active'],$t['members'] ).' فعال','delta'=>soodpaz_ua_delta( $t['active'],$t['previous_active'] ),'tone'=>'green' ),
		array( 'label'=>'عضویت‌های جدید','value'=>sp_fa( $t['new'] ),'desc'=>'ثبت‌نام در همین بازه','delta'=>soodpaz_ua_delta( $t['new'],$t['previous_new'] ),'tone'=>'orange' ),
		array( 'label'=>'فعال در چند روز','value'=>sp_fa( $t['returning'] ),'desc'=>soodpaz_ua_percent( $t['returning'],$t['active'] ).' از فعال‌ها؛ حداقل ۲ روز','tone'=>'blue' ),
		array( 'label'=>'بازدید صفحات','value'=>sp_fa( $t['views'] ),'desc'=>'تعداد بازدید ثبت‌شده، نه بازدیدکننده یکتا','delta'=>soodpaz_ua_delta( $t['views'],$t['previous_views'] ),'tone'=>'blue' ),
		array( 'label'=>'مجموع زمان فعال','value'=>soodpaz_ua_duration( $t['seconds'] ),'desc'=>sp_fa( $t['timed'] ).' کاربر با زمان ثبت‌شده','tone'=>'purple','long'=>true ),
		array( 'label'=>'میانگین زمان فعال','value'=>$t['timed'] ? soodpaz_ua_duration( (int) round($t['seconds']/$t['timed']) ) : '—','desc'=>'به ازای کاربر دارای زمان ثبت‌شده','tone'=>'purple','long'=>true ),
		array( 'label'=>'رویداد ذخیره دستور','value'=>sp_fa( $t['saves'] ),'desc'=>sp_fa( $t['savers'] ).' کاربر ذخیره‌کننده در بازه','delta'=>soodpaz_ua_delta( $t['saves'],$t['previous_saves'] ),'tone'=>'orange' ),
		array( 'label'=>'فعال‌سازی اعضای تازه','value'=>soodpaz_ua_percent( $t['new_saved'],$t['new'] ),'desc'=>sp_fa( $t['new_saved'] ).' از '.sp_fa( $t['new'] ).' عضو تازه با رویداد ذخیره در بازه','tone'=>'green' ),
	);
	ob_start();
	echo soodpaz_ua_admin_styles(); // phpcs:ignore WordPress.Security.EscapeOutput
	?>
	<style>
	.sp-ua-report{--ua-bg:#f5f4f1;--ua-paper:#fff;--ua-text:#27333d;--ua-muted:#687786;--ua-line:#e4e9ed;--ua-orange:#bd4d2c;--ua-green:#197c53;background:var(--ua-bg);border:1px solid #e8e4de;border-radius:20px;padding:20px;margin-block:18px;color:var(--ua-text);direction:rtl;text-align:right;font-size:13px;max-width:1650px}
	.sp-ua-report *{box-sizing:border-box}
	.sp-ua-report h2,.sp-ua-report h3,.sp-ua-report p{margin:0;color:inherit}
	.sp-ua-report .ua-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;margin-block-end:16px}
	.sp-ua-report .ua-overline{display:flex;align-items:center;gap:6px;color:var(--ua-orange);font-weight:750;margin-block-end:5px;font-size:12px}
	.sp-ua-report .ua-head h2{font-size:23px;margin-block-end:6px;line-height:1.55}
	.sp-ua-report .ua-muted{font-size:12px;color:var(--ua-muted);line-height:1.8}
	.sp-ua-report .ua-panel{background:var(--ua-paper);border:1px solid var(--ua-line);border-radius:14px;padding:17px;min-width:0;box-shadow:0 2px 6px rgba(27,39,51,.035)}
	.sp-ua-report .ua-title{font-size:16px;font-weight:800;line-height:1.6;margin-block-end:5px}
	.sp-ua-report .ua-head-actions{display:flex;gap:7px;flex-wrap:wrap}
	.sp-ua-report .ua-chip{border-radius:20px;display:inline-flex;align-items:center;padding:5px 10px;background:#eef1f4;color:#566576;font-size:11px;font-weight:650;line-height:1.65}
	.sp-ua-report .ua-button{min-height:37px;display:inline-flex;align-items:center;justify-content:center;gap:6px;padding:7px 12px;border-radius:8px;border:1px solid #cfd7dd;background:#fff;color:#35495b;cursor:pointer;text-decoration:none;font-size:12px;font-weight:700;white-space:nowrap;line-height:1.5}
	.sp-ua-report .ua-button--primary{background:var(--ua-orange);color:#fff;border-color:var(--ua-orange)}
	.sp-ua-report .ua-button:hover{filter:brightness(.96);color:inherit}.sp-ua-report .ua-button--primary:hover{color:#fff}
	.sp-ua-report .ua-filters{display:flex;align-items:flex-end;gap:10px;flex-wrap:wrap;margin-block:10px}
	.sp-ua-report .ua-field{display:flex;flex-direction:column;gap:6px;min-width:125px;flex:1}
	.sp-ua-report .ua-field label{font-size:12px;font-weight:700}
	.sp-ua-report .ua-field input,.sp-ua-report .ua-field select{font:inherit;width:100%;max-width:none;min-height:38px;border:1px solid #cdd6df;background:#fff;border-radius:8px;padding-inline:9px;margin:0;color:var(--ua-text)}
	.sp-ua-report .ua-section{margin-block:14px}
	.sp-ua-report .ua-section-head{display:flex;align-items:baseline;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-block-end:9px}
	.sp-ua-report .ua-section-head h3{font-size:17px}
	.sp-ua-report .ua-kpis{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px}
	.sp-ua-report .ua-kpi{--tone:#bd4d2c;background:#fff;border:1px solid var(--ua-line);border-block-start:3px solid var(--tone);border-radius:12px;padding:14px;min-width:0}
	.sp-ua-report .ua-kpi--green{--tone:#23835a}.sp-ua-report .ua-kpi--blue{--tone:#397caa}.sp-ua-report .ua-kpi--purple{--tone:#8060a5}
	.sp-ua-report .ua-kpi-label{font-size:12px;font-weight:700;color:#566576;line-height:1.7}
	.sp-ua-report .ua-kpi-value{display:block;font-size:28px;line-height:1.5;margin:4px 0;color:var(--ua-text);font-weight:850;font-variant-numeric:tabular-nums;overflow-wrap:anywhere}
	.sp-ua-report .ua-kpi-value--long{font-size:20px}
	.sp-ua-report .ua-kpi-desc{font-size:11px;color:var(--ua-muted);line-height:1.75;min-height:32px}
	.sp-ua-report .ua-delta{font-size:11px;color:#526174;display:block;margin-block-start:7px;line-height:1.6}
	.sp-ua-report .ua-delta b{color:var(--tone);font-size:12px;direction:ltr;unicode-bidi:isolate;display:inline-block}
	.sp-ua-report .ua-charts{display:grid;grid-template-columns:minmax(0,1.35fr) minmax(0,1fr);gap:12px}
	.sp-ua-report .ua-legend{display:flex;gap:13px;flex-wrap:wrap;font-size:11px;color:#536172;margin-block:11px}
	.sp-ua-report .ua-legend span{display:inline-flex;align-items:center;gap:6px}.sp-ua-report .ua-legend i{width:9px;height:9px;border-radius:3px;background:#23835a}.sp-ua-report .ua-legend i.ua-orange{background:#e58b50}
	.sp-ua-report .ua-chart-scroll{overflow:auto;max-width:100%;padding-block:3px}
	.sp-ua-report .ua-chart{display:flex;gap:4px;align-items:end;min-height:158px;direction:rtl;border-bottom:1px solid #e0e6ea;background:repeating-linear-gradient(to top,#fff 0,#fff 39px,#edf0f2 39px,#edf0f2 40px);padding:8px 0 0}
	.sp-ua-report .ua-day{flex:1;min-width:16px;display:flex;flex-direction:column;align-items:center;gap:3px}
	.sp-ua-report .ua-bars{width:100%;height:130px;display:flex;align-items:end;justify-content:center;gap:2px}
	.sp-ua-report .ua-bar{width:40%;max-width:12px;background:#23835a;border-radius:4px 4px 0 0;min-height:0}
	.sp-ua-report .ua-bar--new{background:#e58b50}
	.sp-ua-report .ua-day-label{color:var(--ua-muted);font-size:9px;height:22px;white-space:nowrap;direction:rtl}
	.sp-ua-report .ua-feature{display:grid;grid-template-columns:minmax(115px,1fr) minmax(60px,.8fr) auto;gap:8px;align-items:center;margin-block:11px;font-size:12px}
	.sp-ua-report .ua-feature b{font-size:12px;color:var(--ua-text);white-space:nowrap}
	.sp-ua-report .ua-track{height:8px;background:#edf1f3;border-radius:9px;overflow:hidden}
	.sp-ua-report .ua-fill{height:100%;border-radius:9px;background:#347e90}
	.sp-ua-report .ua-summary{display:flex;gap:10px;flex-wrap:wrap;margin-block-end:12px}
	.sp-ua-report .ua-summary>div{flex:1;min-width:140px;padding:10px 12px;background:#f6f8f9;border-radius:9px;color:#536172;font-size:12px;line-height:1.8}
	.sp-ua-report .ua-summary b{display:block;color:var(--ua-text);font-size:18px}
	.sp-ua-report .ua-table-panel{padding:0;overflow:hidden}
	.sp-ua-report .ua-table-head{padding:17px}
	.sp-ua-report .ua-table-scroll{overflow:auto;max-width:100%;border-block-start:1px solid var(--ua-line)}
	.sp-ua-report .ua-table{min-width:1060px;width:100%;border-collapse:collapse;font-size:12px;text-align:right}
	.sp-ua-report .ua-table th{padding:12px 10px;background:#f4f7f9;font-weight:750;color:#526174;white-space:nowrap;border-bottom:1px solid var(--ua-line)}
	.sp-ua-report .ua-table td{padding:12px 10px;border-bottom:1px solid #eef0f3;vertical-align:middle;line-height:1.7}
	.sp-ua-report .ua-table tr:nth-child(even) td{background:#fafbfc}.sp-ua-report .ua-table tr:hover td{background:#fffaf6}
	.sp-ua-report .ua-user{max-width:220px;overflow-wrap:anywhere}
	.sp-ua-report .ua-user b{display:block;font-size:13px;overflow-wrap:anywhere}
	.sp-ua-report .ua-user small{display:block;color:var(--ua-muted);font-size:10px}
	.sp-ua-report .ua-status{display:inline-flex;font-size:10px;font-weight:700;border-radius:16px;padding:4px 7px;background:#eef1f4;color:#657281;white-space:nowrap}
	.sp-ua-report .ua-status--active{background:#e7f5eb;color:#1e724c}.sp-ua-report .ua-status--returning{background:#e5f1fb;color:#2e6596}
	.sp-ua-report .ua-profile{color:var(--ua-orange);font-size:12px;font-weight:800;text-decoration:none;white-space:nowrap}
	.sp-ua-report .ua-page{padding:12px 17px;display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;background:#f8fafb}
	.sp-ua-report .ua-export{display:flex;gap:7px;flex-wrap:wrap;margin-block:10px 0}
	.sp-ua-report .ua-empty{padding:24px;text-align:center;color:#6b7988;background:#fafbfc}
	.sp-ua-report .ua-note{padding:10px 12px;border-radius:8px;background:#fff6e8;color:#825827;font-size:12px;line-height:1.8;margin-block:10px}
	@media(max-width:1100px){.sp-ua-report .ua-kpis{grid-template-columns:repeat(2,minmax(0,1fr))}}
	@media(max-width:900px){.sp-ua-report .ua-charts{grid-template-columns:1fr}}
	@media(max-width:560px){.sp-ua-report{padding:11px}.sp-ua-report .ua-head h2{font-size:20px}.sp-ua-report .ua-kpi{padding:10px}.sp-ua-report .ua-kpi-value{font-size:23px}.sp-ua-report .ua-kpi-value--long{font-size:16px}.sp-ua-report .ua-field{min-width:100%}.sp-ua-report .ua-kpi-desc{min-height:0}.sp-ua-report .ua-panel{padding:12px}.sp-ua-report .ua-table-panel{padding:0}.sp-ua-report .ua-feature{grid-template-columns:minmax(100px,1.2fr) minmax(42px,.6fr) auto}}
	</style>
	<div class="sp-kova"><section class="sp-ua-report" dir="rtl" aria-label="تحلیل رفتار کاربران">
		<header class="ua-head">
			<div><div class="ua-overline"><span class="dashicons dashicons-chart-area" aria-hidden="true"></span> تحلیل محصول / سودپز</div>
			<h2>رفتار و میزان استفاده کاربران</h2><p class="ua-muted">ببین چه کسانی وارد می‌شوند، از کدام امکانات استفاده می‌کنند و چه تعداد دوباره برمی‌گردند.</p></div>
			<div class="ua-head-actions"><span class="ua-chip">فقط مدیر سایت</span><a class="ua-button" href="<?php echo esc_url( admin_url( 'admin.php?page=sp-community-ingredients' ) ); ?>">بررسی پیشنهاد مواد</a></div>
		</header>
		<div class="ua-panel">
			<h3 class="ua-title">بازه و گروه تحلیلی</h3>
			<form class="ua-filters" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
				<input type="hidden" name="page" value="soodpaz-usage">
				<div class="ua-field"><label for="ua-period">بازه زمانی</label><select id="ua-period" name="period"><?php soodpaz_ua_select( 'period',$f['period'] ); ?></select></div>
				<div class="ua-field"><label for="ua-segment">نوع کسب‌وکار فعلی</label><select id="ua-segment" name="segment"><?php soodpaz_ua_select( 'segment',$f['segment'] ); ?></select></div>
				<div class="ua-field"><label for="ua-plan">اشتراک فعلی</label><select id="ua-plan" name="plan"><?php soodpaz_ua_select( 'plan',$f['plan'] ); ?></select></div>
				<button class="ua-button ua-button--primary" type="submit">اعمال فیلتر</button><a class="ua-button" href="<?php echo esc_url( $base_url ); ?>">پاک کردن فیلترها</a>
			</form>
			<p class="ua-muted"><?php echo esc_html( soodpaz_ua_day_label( $w['start'] ).' تا '.soodpaz_ua_day_label( $w['today'] ) ); ?>، شامل امروز (ممکن است ناقص باشد). مقایسه با بازه هم‌اندازه قبلی است. فیلتر نوع کسب‌وکار و اشتراک بر اساس وضعیت امروز است.</p>
		</div>
		<?php if ( ! $r['available'] ) : ?>
			<p class="ua-note" role="alert">دریافت رویدادها کامل نشد. برای جلوگیری از نمایش آمار ناقص، گزارش را پنهان کردیم؛ دوباره صفحه را تازه کنید.</p>
		<?php else : ?>
		<div class="ua-section">
			<div class="ua-section-head"><h3>شاخص‌های کلیدی</h3><span class="ua-muted">مدیران سایت در آمار اعضا لحاظ نمی‌شوند.</span></div>
			<div class="ua-kpis">
				<?php foreach ( $kpis as $k ) : ?><div class="ua-kpi ua-kpi--<?php echo esc_attr($k['tone']); ?>"><div class="ua-kpi-label"><?php echo esc_html($k['label']); ?></div><strong class="ua-kpi-value<?php echo ! empty($k['long']) ? ' ua-kpi-value--long' : ''; ?>"><?php echo esc_html($k['value']); ?></strong><p class="ua-kpi-desc"><?php echo esc_html($k['desc']); ?></p><?php if ( isset($k['delta']) ) : ?><span class="ua-delta"><b><?php echo esc_html($k['delta']); ?></b> نسبت به آمار ثبت‌شده بازه قبل</span><?php endif; ?></div><?php endforeach; ?>
			</div>
			<p class="ua-note">«فعال» یعنی حداقل یک رویداد استفاده یا زمان فعال ثبت‌شده؛ «فعال در چند روز» نرخ بازگشت رسمی D7/D30 نیست. اطلاعات رویداد و زمان روزانه تا حدود ۱۸۰ روز نگه‌داری می‌شوند؛ در صورت شروع دیرتر ثبت آمار، نبود داده به معنی نبود فعالیت نیست.</p>
		</div>
		<div class="ua-charts ua-section">
			<div class="ua-panel">
				<h3 class="ua-title">روند روزانه استفاده و جذب</h3><p class="ua-muted">تعداد کاربران یکتای فعال و تعداد عضویت در هر روز</p>
				<div class="ua-legend"><span><i></i> کاربران فعال</span><span><i class="ua-orange"></i> اعضای تازه</span><span>بیشینه محور: <?php echo esc_html(sp_fa($max_chart)); ?></span></div>
				<?php if ( $max_chart === 1 && ! $t['active'] && ! $t['new'] ) : ?><p class="ua-empty">هنوز داده‌ای برای نمودار این بازه ثبت نشده.</p><?php else : ?>
				<div class="ua-chart-scroll"><div class="ua-chart" role="img" aria-label="نمودار روزانه کاربران فعال و عضویت‌ها">
				<?php $ix = 0; $interval = max( 1, (int) ceil( $w['days']/7 ) ); foreach ( $r['trend'] as $date=>$point ) : $label = soodpaz_ua_day_label($date); $desc = $label.'، '.sp_fa($point['active']).' فعال، '.sp_fa($point['new']).' عضو تازه'; ?>
					<div class="ua-day" title="<?php echo esc_attr($desc); ?>"><div class="ua-bars"><i class="ua-bar" style="height:<?php echo (int) round(100*$point['active']/$max_chart); ?>%" aria-hidden="true"></i><i class="ua-bar ua-bar--new" style="height:<?php echo (int) round(100*$point['new']/$max_chart); ?>%" aria-hidden="true"></i></div><span class="ua-day-label"><?php echo $ix % $interval === 0 || $date === $w['today'] ? esc_html( function_exists('sp_jdate') ? explode(' ', $label)[0] : sp_fa((int)substr($date,-2)) ) : ''; ?></span></div>
				<?php $ix++; endforeach; ?>
				</div></div><p class="ua-muted">برای تاریخ و مقدار دقیق هر ستون، نشانگر را روی آن نگه دار؛ خروجی CSV روزانه نیز در دسترس است. تاریخ کامل در توضیح هر ستون و خروجی روزانه مشخص است.</p>
				<?php endif; ?>
			</div>
			<div class="ua-panel"><h3 class="ua-title">استفاده از امکانات</h3><p class="ua-muted">کاربران یکتای هر قابلیت، از میان کاربران فعال بازه. یک کاربر ممکن است در چند ردیف شمرده شود.</p>
			<?php foreach ( $feature_labels as $key=>$label ) : $value = $r['features'][$key]; ?>
				<div class="ua-feature"><span><?php echo esc_html($label); ?></span><div class="ua-track" role="img" aria-label="<?php echo esc_attr(soodpaz_ua_percent($value,$t['active'])); ?>"><div class="ua-fill" style="width:<?php echo $t['active'] ? (int) min(100,round(100*$value/$t['active'])) : 0; ?>%"></div></div><b><?php echo esc_html( sp_fa($value).' / '.soodpaz_ua_percent($value,$t['active']) ); ?></b></div>
			<?php endforeach; ?></div>
		</div>
		<div class="ua-summary"><div><b><?php echo esc_html(sp_fa($t['current_recipe_users'])); ?></b> کاربران دارای دستور ذخیره‌شده (اکنون)</div><div><b><?php echo esc_html(sp_fa($t['current_recipes'])); ?></b> مجموع دستورهای فعلی</div><div><b><?php echo esc_html(sp_fa($t['members']-$t['active'])); ?></b> حساب‌های بدون فعالیت ثبت‌شده در بازه</div><div><b><?php echo esc_html(soodpaz_ua_duration($t['lifetime_seconds'])); ?></b> مجموع زمان فعال ثبت‌شده از ابتدا</div><div><b><?php echo esc_html(sp_fa($t['lifetime_views'])); ?></b> بازدید صفحه از ابتدا</div></div>
		<section class="ua-panel ua-table-panel">
			<div class="ua-table-head"><div class="ua-section-head"><div><h3>تحلیل و فهرست کاربران</h3><p class="ua-muted">زمان، روز فعال و بازدید مربوط به بازه است؛ تعداد دستور و مواد اختصاصی وضعیت فعلی را نشان می‌دهد.</p></div><span class="ua-chip"><?php echo esc_html( sp_fa(count($rows)).' حساب مطابق فیلتر' ); ?></span></div>
				<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="ua-filters">
					<input type="hidden" name="page" value="soodpaz-usage"><?php foreach ( array('period','segment','plan') as $key ) : ?><input type="hidden" name="<?php echo esc_attr($key); ?>" value="<?php echo esc_attr($f[$key]); ?>"><?php endforeach; ?>
					<div class="ua-field"><label for="ua-q">جست‌وجوی کاربر</label><input id="ua-q" type="search" name="q" value="<?php echo esc_attr($f['q']); ?>" placeholder="نام، ایمیل یا شناسه"></div>
					<div class="ua-field"><label for="ua-status">وضعیت استفاده</label><select id="ua-status" name="status"><?php soodpaz_ua_select('status',$f['status']); ?></select></div>
					<div class="ua-field"><label for="ua-sort">ترتیب نمایش</label><select id="ua-sort" name="sort"><?php soodpaz_ua_select('sort',$f['sort']); ?></select></div>
					<button type="submit" class="ua-button ua-button--primary">جست‌وجو / مرتب‌سازی</button>
				</form>
				<form class="ua-export" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="sp_ua_export"><?php wp_nonce_field( 'sp_ua_export' ); ?>
					<?php foreach ( $args as $k=>$v ) : ?><input type="hidden" name="<?php echo esc_attr($k); ?>" value="<?php echo esc_attr($v); ?>"><?php endforeach; ?>
					<button name="kind" value="users" class="ua-button" type="submit"><span class="dashicons dashicons-download" aria-hidden="true"></span> CSV کاربران منتخب</button>
					<button name="kind" value="daily" class="ua-button" type="submit"><span class="dashicons dashicons-download" aria-hidden="true"></span> CSV روند روزانه</button>
				</form><p class="ua-muted" style="margin-block-start:7px">خروجی CSV شامل شناسه کاربر و اعداد تحلیلی است، بدون نام، ایمیل یا دستورهای خصوصی. خروجی روند روزانه بر اساس فیلترهای بازه و گروه است.</p>
			</div>
			<?php if ( ! $shown ) : ?><div class="ua-empty">کاربری مطابق این فیلترها پیدا نشد.</div><?php else : ?>
			<div class="ua-table-scroll"><table class="ua-table"><thead><tr><th scope="col">کاربر</th><th scope="col">نوع کسب‌وکار / اشتراک</th><th scope="col">عضویت</th><th scope="col">آخرین فعالیت کلی</th><th scope="col">وضعیت در بازه</th><th scope="col">زمان فعال</th><th scope="col">روزهای فعال</th><th scope="col">بازدید</th><th scope="col">ذخیره‌ها در بازه</th><th scope="col">دستورهای فعلی</th><th scope="col">مواد اختصاصی</th><th scope="col">جزئیات</th></tr></thead><tbody>
				<?php foreach ( $shown as $u ) : $status = $u['days'] >= 2 ? 'چندروزه' : ( $u['days'] ? 'فعال' : 'بدون فعالیت' ); ?>
					<tr><td class="ua-user"><b><?php echo esc_html($u['name']); ?></b><small dir="ltr"><?php echo esc_html($u['email']); ?></small><small>شناسه <?php echo esc_html(sp_fa($u['id'])); ?></small></td>
					<td><?php echo esc_html($options['segment'][$u['segment']] ?? 'نامشخص'); ?><br><span class="ua-chip"><?php echo esc_html($options['plan'][$u['plan']] ?? 'نامشخص'); ?></span></td>
					<td><?php echo esc_html(soodpaz_ua_date($u['registered'])); ?></td><td><?php echo esc_html($u['last_active'] ? soodpaz_ua_date($u['last_active']) : 'ثبت نشده'); ?></td>
					<td><span class="ua-status<?php echo $u['days'] >= 2 ? ' ua-status--returning' : ( $u['days'] ? ' ua-status--active' : '' ); ?>"><?php echo esc_html($status); ?></span></td>
					<td><?php echo esc_html(soodpaz_ua_duration($u['seconds'])); ?></td><td><?php echo esc_html(sp_fa($u['days'])); ?></td><td><?php echo esc_html(sp_fa($u['views'])); ?></td><td><?php echo esc_html(sp_fa($u['saves'])); ?></td><td><?php echo esc_html(sp_fa($u['recipes'])); ?></td><td><?php echo esc_html(sp_fa($u['custom_ings'])); ?></td>
					<td><a class="ua-profile" href="<?php echo esc_url( add_query_arg( 'sp_user',$u['id'],$base_url ) ); ?>">مشاهده پروفایل ←</a></td></tr>
				<?php endforeach; ?>
			</tbody></table></div><?php endif; ?>
			<div class="ua-page"><span class="ua-muted">صفحه <?php echo esc_html(sp_fa($page).' از '.sp_fa($pages)); ?> · <?php echo esc_html(sp_fa(count($shown))); ?> کاربر</span>
			<div class="ua-head-actions"><?php if ( $page > 1 ) : ?><a class="ua-button" href="<?php echo esc_url(add_query_arg($args+array('uapage'=>$page-1),$base_url)); ?>">قبلی</a><?php endif; ?><?php if ( $page < $pages ) : ?><a class="ua-button" href="<?php echo esc_url(add_query_arg($args+array('uapage'=>$page+1),$base_url)); ?>">بعدی</a><?php endif; ?></div></div>
		</section>
		<?php endif; ?>
	</section></div>
	<?php
	return ob_get_clean();
}

/** جزئیات و پیش‌نمایش فقط‌خواندنی داشبورد یک عضو. */
function soodpaz_ua_render_user_detail( $user_id ) {
	if ( ! current_user_can( 'manage_options' ) ) return '';
	$user = get_userdata( (int) $user_id );
	if ( ! $user ) return '<div class="notice notice-error"><p>کاربر پیدا نشد.</p></div>';
	$user_id = (int) $user->ID;
	$summary = soodpaz_ua_user_summary( $user_id );
	$store = function_exists( 'sp_user_store' ) ? sp_user_store( $user_id ) : array();
	$recipes = isset( $store['recipes'] ) && is_array( $store['recipes'] ) ? $store['recipes'] : array();
	$custom = isset( $store['ings'] ) && is_array( $store['ings'] ) ? $store['ings'] : array();
	$price_overrides = isset( $store['prices'] ) && is_array( $store['prices'] ) ? $store['prices'] : array();
	$builtins = function_exists( 'sp_ingredients' ) ? sp_ingredients() : array();
	$saved_posts = function_exists( 'sp_saved_posts' ) ? sp_saved_posts( $user_id ) : array();
	$now = current_datetime();
	$registered = (int) strtotime( $user->user_registered.' UTC' );
	$plan = soodpaz_ua_plan_readonly( $user_id, $registered, $now->getTimestamp() );
	$options = soodpaz_ua_filter_options();
	$segment = function_exists( 'sp_v1_segment' ) ? sp_v1_segment( $user_id ) : 'unknown';
	$period_options = $options['period'] + array( '180'=>'همه داده‌های ۱۸۰ روز اخیر' );
	$period = isset( $_GET['period'] ) && is_scalar( $_GET['period'] ) ? sanitize_key( (string) $_GET['period'] ) : '30';
	if ( ! isset( $period_options[$period] ) ) $period = '30';
	$w = soodpaz_ua_window( min( 90, (int) $period ), $now );
	if ( '180' === $period ) {
		$w['start'] = $now->setTime(0,0,0)->modify('-179 days')->format('Y-m-d');
		$w['days'] = 180;
	}
	$w['previous'] = $w['start'];
	$data = soodpaz_ua_report_event_days( $w, $user_id );
	$daily = get_user_meta( $user_id, '_sp_ua_daily_seconds', true );
	$daily = is_array( $daily ) ? $daily : array();
	$days = $data[$user_id] ?? array();
	$period_stats = soodpaz_ua_user_periods( $daily, $days, $w );
	$n = $period_stats['now'];
	global $wpdb;
	$table = $wpdb->prefix.'sp_user_activity';
	$from = $w['start'].' 00:00:00'; $to = $w['end'].' 00:00:00';
	$counts = $wpdb->get_results( $wpdb->prepare( "SELECT event_type, COUNT(*) total FROM {$table} WHERE user_id=%d AND created_at >= %s AND created_at < %s GROUP BY event_type", $user_id,$from,$to ), OBJECT_K );
	$available = is_array( $data ) && is_array( $counts ) && ! $wpdb->last_error;
	$counts = (array) $counts;
	$top = $wpdb->get_results( $wpdb->prepare( "SELECT object_name, COUNT(*) total FROM {$table} WHERE user_id=%d AND created_at >= %s AND created_at < %s AND event_type='ingredient_added' AND object_name<>'' GROUP BY object_name ORDER BY total DESC LIMIT 8", $user_id,$from,$to ) );
	$available = $available && is_array( $top ) && ! $wpdb->last_error;
	$labels = array(
		'page_view'=>'بازدید صفحه','dashboard_viewed'=>'مشاهده داشبورد','recipe_saved'=>'ذخیره دستور','recipe_updated'=>'ویرایش دستور','recipe_deleted'=>'حذف دستور',
		'ingredient_added'=>'افزودن ماده به دستور','ingredient_quantity_set'=>'ثبت مقدار ماده','custom_ingredient_created'=>'ساخت ماده اختصاصی','custom_ingredient_renamed'=>'تغییر نام ماده اختصاصی',
		'bookmark_added'=>'ذخیره مطلب','bookmark_removed'=>'برداشتن مطلب از ذخیره‌ها','ingredient_suggested'=>'پیشنهاد ماده برای کتابخانه','ingredient_suggestion_approved'=>'تأیید ماده پیشنهادی',
		'sales_menu_feature_viewed'=>'مشاهده منوی فروش','sales_menu_creation_started'=>'شروع ساخت منوی فروش','sales_menu_share_clicked'=>'اشتراک‌گذاری منو','sales_menu_link_copied'=>'کپی لینک منو',
		'sales_menu_attributed_signup'=>'ثبت‌نام منتسب به منو','sales_menu_attributed_subscription'=>'خرید منتسب به منو',
	);
	$type = isset($_GET['event_type']) && is_scalar($_GET['event_type']) ? sanitize_key((string)$_GET['event_type']) : 'all';
	if ( ! isset($labels[$type]) ) $type = 'all';
	$filter = $type === 'all' ? '' : $wpdb->prepare(' AND event_type=%s',$type);
	// The WHERE restriction and bounds stay private to the selected account.
	$total = $wpdb->get_var( $wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE user_id=%d AND created_at >= %s AND created_at < %s{$filter}",$user_id,$from,$to) );
	$available = $available && null !== $total && ! $wpdb->last_error;
	$total = (int) $total;
	$pages = max(1,(int)ceil($total/30));
	$page = isset($_GET['event_page']) && is_scalar($_GET['event_page']) ? min($pages,max(1,absint($_GET['event_page']))) : 1;
	$events = $wpdb->get_results( $wpdb->prepare("SELECT * FROM {$table} WHERE user_id=%d AND created_at >= %s AND created_at < %s{$filter} ORDER BY created_at DESC,id DESC LIMIT 30 OFFSET %d",$user_id,$from,$to,30*($page-1)) );
	$available = $available && is_array($events) && ! $wpdb->last_error;
	$trend = array(); $max = 1;
	for ( $d = new DateTimeImmutable($w['start'],wp_timezone()); $d->format('Y-m-d') < $w['end']; $d = $d->modify('+1 day') ) {
		$key = $d->format('Y-m-d');
		$trend[$key] = max(0,(int)($daily[$key]??0));
		$max = max($max,$trend[$key]);
	}
	$has_sale = 0; $has_cost = 0;
	foreach ( $recipes as $recipe ) {
		if ( ! is_array($recipe) ) continue;
		if ( is_numeric($recipe['current']??null) && (float)$recipe['current']>0 ) $has_sale++;
		if ( is_numeric($recipe['sum']['c']??null) && (float)$recipe['sum']['c']>0 ) $has_cost++;
	}
	$base = admin_url('admin.php?page=soodpaz-usage');
	$profile = add_query_arg(array('sp_user'=>$user_id,'period'=>$period),$base);
	$feature_labels = array('recipe_saved'=>'ذخیره دستور','recipe_updated'=>'ویرایش دستور','ingredient_added'=>'افزودن ماده به دستور','ingredient_quantity_set'=>'ثبت مقدار مواد','custom_ingredient_created'=>'ساخت ماده اختصاصی','bookmark_added'=>'ذخیره مطلب مجله','ingredient_suggested'=>'پیشنهاد ماده','ingredient_suggestion_approved'=>'تأیید ماده پیشنهادی','sales_menu_feature_viewed'=>'مشاهده منوی فروش');
	$feature_max = 1;
	foreach ($feature_labels as $k=>$label) $feature_max=max($feature_max,(int)($counts[$k]->total??0));
	ob_start();
	echo soodpaz_ua_admin_styles(); // phpcs:ignore WordPress.Security.EscapeOutput
	?>
	<style>
	.sp-up{--up-bg:#f5f4f1;--up-white:#fff;--up-text:#28343d;--up-muted:#697786;--up-line:#e3e8ec;--up-orange:#b84b26;--up-green:#197c53;background:var(--up-bg);border-radius:20px;border:1px solid #e8e4de;padding:20px;color:var(--up-text);direction:rtl;text-align:right;font-size:13px;max-width:1650px}
	.sp-up *{box-sizing:border-box}.sp-up h1,.sp-up h2,.sp-up h3,.sp-up p{margin:0;color:inherit}
	.sp-up .up-muted{color:var(--up-muted);font-size:12px;line-height:1.85}
	.sp-up .up-back{display:inline-flex;align-items:center;color:var(--up-orange);text-decoration:none;font-weight:700;margin-block-end:13px}
	.sp-up .up-head{display:flex;align-items:center;justify-content:space-between;gap:15px;flex-wrap:wrap;background:var(--up-white);border:1px solid var(--up-line);padding:19px;border-radius:14px}
	.sp-up .up-person{display:flex;align-items:center;gap:13px;min-width:0}.sp-up .up-avatar{display:grid;place-items:center;width:54px;height:54px;flex:none;border-radius:14px;background:#fbece3;color:var(--up-orange)}
	.sp-up .up-avatar .dashicons{font-size:31px;width:31px;height:31px}
	.sp-up .up-person h1{font-size:21px;line-height:1.6;padding:0;overflow-wrap:anywhere}
	.sp-up .up-person small{display:block;color:var(--up-muted);overflow-wrap:anywhere;font-size:11px}
	.sp-up .up-tags{display:flex;flex-wrap:wrap;gap:6px;max-width:100%}.sp-up .up-tag{display:inline-flex;align-items:center;padding:5px 10px;border-radius:20px;font-size:11px;font-weight:700;background:#eef1f4;color:#536172;line-height:1.7}
	.sp-up .up-tag--green{background:#e5f5ec;color:#19734e}.sp-up .up-tag--orange{background:#fff1dd;color:#94601a}
	.sp-up .up-section{margin-block:18px}.sp-up .up-section-head{display:flex;justify-content:space-between;align-items:baseline;gap:8px;flex-wrap:wrap;margin-block-end:10px}.sp-up .up-section-head h2{font-size:18px;font-weight:800}
	.sp-up .up-panel{background:var(--up-white);border:1px solid var(--up-line);border-radius:13px;padding:16px;min-width:0;box-shadow:0 2px 6px rgba(27,39,51,.035)}
	.sp-up .up-panel h3{font-size:15px;font-weight:800;line-height:1.6;margin-block-end:6px}
	.sp-up .up-snapshot{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;margin-block-start:12px}
	.sp-up .up-stat{background:#fff;border:1px solid var(--up-line);border-radius:12px;padding:13px;min-width:0}
	.sp-up .up-stat span{display:block;font-size:11.5px;font-weight:650;color:#637282;line-height:1.7}
	.sp-up .up-stat b{display:block;font-size:23px;margin-block-start:5px;line-height:1.5;overflow-wrap:anywhere;font-variant-numeric:tabular-nums}
	.sp-up .up-stat--long b{font-size:17px}
	.sp-up .up-stat--accent{border-block-start:3px solid #218055}.sp-up .up-stat--blue{border-block-start:3px solid #397da3}.sp-up .up-stat--orange{border-block-start:3px solid #c76535}.sp-up .up-stat--purple{border-block-start:3px solid #8060a5}
	.sp-up .up-filter{display:flex;align-items:flex-end;gap:9px;flex-wrap:wrap;margin-block:8px}
	.sp-up .up-field{display:flex;flex-direction:column;gap:4px;min-width:150px}.sp-up .up-field label{font-size:12px;font-weight:700}
	.sp-up .up-field select{font:inherit;width:100%;min-height:37px;max-width:none;border:1px solid #cdd6df;border-radius:8px;background:#fff;color:var(--up-text);padding-inline:8px}
	.sp-up .up-button{display:inline-flex;justify-content:center;align-items:center;min-height:37px;padding:7px 12px;border:1px solid #cdd6df;border-radius:8px;background:#fff;color:#35495b;cursor:pointer;text-decoration:none;font-size:12px;font-weight:700;line-height:1.5;white-space:nowrap}
	.sp-up .up-button--primary{background:var(--up-orange);border-color:var(--up-orange);color:#fff}
	.sp-up .up-grid{display:grid;grid-template-columns:minmax(0,1.15fr) minmax(0,1fr);gap:12px;margin-block-start:12px}
	.sp-up .up-chart-wrap{max-width:100%;overflow:auto;margin-block:12px}
	.sp-up .up-chart{display:flex;align-items:flex-end;gap:3px;min-height:136px;padding-block-start:6px;border-bottom:1px solid var(--up-line);background:repeating-linear-gradient(to top,#fff 0,#fff 31px,#edf0f2 31px,#edf0f2 32px)}
	.sp-up .up-day{flex:1;min-width:13px;display:flex;align-items:center;flex-direction:column;gap:3px}.sp-up .up-day-bars{display:flex;align-items:end;justify-content:center;width:100%;height:100px}
	.sp-up .up-bar{width:72%;max-width:14px;background:#23835a;border-radius:4px 4px 0 0}.sp-up .up-day-label{color:var(--up-muted);font-size:9px;min-height:20px;white-space:nowrap}
	.sp-up .up-feature{display:grid;grid-template-columns:minmax(100px,1fr) minmax(40px,1fr) auto;align-items:center;gap:8px;margin-block:10px;font-size:12px}
	.sp-up .up-track{height:8px;background:#edf1f3;border-radius:8px;overflow:hidden}.sp-up .up-fill{height:100%;background:#c96c3e;border-radius:8px}
	.sp-up .up-stages{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px}.sp-up .up-stage{padding:12px;background:#f7f8f9;border:1px solid var(--up-line);border-radius:10px}
	.sp-up .up-stage b{display:block;font-size:21px;margin-block-start:5px}.sp-up .up-stage p{color:var(--up-muted);font-size:12px}
	.sp-up .up-recipe-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}
	.sp-up .up-recipe{padding:13px;border:1px solid var(--up-line);border-radius:11px;background:#fcfcfc;min-width:0}
	.sp-up .up-recipe-title{display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;margin-block-end:7px}
	.sp-up .up-recipe-title b{font-size:14px;overflow-wrap:anywhere}.sp-up .up-recipe-amounts{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:5px;margin-block:9px}.sp-up .up-recipe-amounts div{background:#f1f3f5;border-radius:7px;padding:8px;min-width:0}.sp-up .up-recipe-amounts small{font-size:10px;color:#657281;display:block}.sp-up .up-recipe-amounts b{font-size:13px;overflow-wrap:anywhere}
	.sp-up details{margin-block-start:8px}.sp-up details summary{color:var(--up-orange);font-weight:700;cursor:pointer;font-size:12px}
	.sp-up .up-list{list-style:none;padding:0;margin:6px 0;display:grid;gap:6px}.sp-up .up-list li{padding:8px 10px;background:#f5f6f7;border-radius:8px;display:flex;align-items:center;justify-content:space-between;gap:9px;font-size:12px;overflow-wrap:anywhere}
	.sp-up .up-table-panel{padding:0;overflow:hidden}.sp-up .up-table-head{padding:15px}
	.sp-up .up-table-scroll{max-width:100%;overflow:auto;border-block-start:1px solid var(--up-line)}
	.sp-up .up-table{width:100%;min-width:750px;border-collapse:collapse;font-size:12px;text-align:right}.sp-up .up-table th{background:#f4f7f9;color:#526174;white-space:nowrap;font-weight:750;padding:11px 12px;border-bottom:1px solid var(--up-line)}.sp-up .up-table td{padding:11px 12px;border-bottom:1px solid #edf0f2;vertical-align:middle;line-height:1.7;overflow-wrap:anywhere}.sp-up .up-table tr:nth-child(even) td{background:#fafbfc}
	.sp-up .up-pager{display:flex;align-items:center;justify-content:space-between;gap:9px;padding:12px 16px;flex-wrap:wrap;background:#f8fafb}
	.sp-up .up-empty{padding:18px;background:#f7f8f9;border-radius:9px;text-align:center;color:var(--up-muted);font-size:12px}
	.sp-up .up-note{padding:10px 12px;border-radius:8px;background:#fff7e9;color:#825827;font-size:12px;line-height:1.8;margin-block:10px}
	@media(max-width:1100px){.sp-up .up-snapshot{grid-template-columns:repeat(2,minmax(0,1fr))}}
	@media(max-width:900px){.sp-up .up-grid,.sp-up .up-recipe-grid{grid-template-columns:1fr}}
	@media(max-width:560px){.sp-up{padding:10px}.sp-up .up-head{padding:12px}.sp-up .up-panel{padding:12px}.sp-up .up-person h1{font-size:18px}.sp-up .up-stat{padding:10px}.sp-up .up-stat b{font-size:19px}.sp-up .up-stat--long b{font-size:14px}.sp-up .up-stages{grid-template-columns:1fr}.sp-up .up-recipe-amounts{grid-template-columns:1fr}.sp-up .up-table-panel{padding:0}.sp-up .up-field{width:100%}}
	</style>
	<div class="sp-kova"><div class="sp-up" dir="rtl">
		<a class="up-back" href="<?php echo esc_url($base); ?>">← بازگشت به تحلیل کاربران</a>
		<header class="up-head">
			<div class="up-person"><span class="up-avatar"><span class="dashicons dashicons-admin-users" aria-hidden="true"></span></span><div><h1><?php echo esc_html($user->display_name); ?></h1><small dir="ltr"><?php echo esc_html($user->user_email); ?></small><small>پروفایل فعالیت · شناسه <?php echo esc_html(sp_fa($user_id)); ?></small></div></div>
			<div class="up-tags"><span class="up-tag up-tag--green"><?php echo esc_html($options['plan'][$plan]??'نامشخص'); ?></span><span class="up-tag"><?php echo esc_html($options['segment'][$segment]??'نامشخص'); ?></span><span class="up-tag">فقط‌خواندنی · مدیر سایت</span></div>
		</header>
		<div class="up-snapshot">
			<div class="up-stat up-stat--long"><span>تاریخ عضویت</span><b><?php echo esc_html(soodpaz_ua_date($registered)); ?></b></div>
			<div class="up-stat up-stat--long"><span>آخرین فعالیت ثبت‌شده</span><b><?php echo esc_html(soodpaz_ua_date($summary['last_active'])); ?></b></div>
			<div class="up-stat up-stat--long"><span>زمان فعال ثبت‌شده از ابتدا</span><b><?php echo esc_html(soodpaz_ua_duration($summary['total_seconds'])); ?></b></div>
			<div class="up-stat"><span>بازدید صفحات از ابتدا</span><b><?php echo esc_html(sp_fa($summary['page_views'])); ?></b></div>
		</div>
		<section class="up-section">
			<div class="up-section-head"><h2>تعامل در بازه انتخابی</h2><span class="up-muted">فعالیت ثبت‌شده، نه حضور واقعی تمام‌وقت</span></div>
			<div class="up-panel"><form method="get" class="up-filter" action="<?php echo esc_url(admin_url('admin.php')); ?>"><input type="hidden" name="page" value="soodpaz-usage"><input type="hidden" name="sp_user" value="<?php echo (int)$user_id; ?>"><div class="up-field"><label for="up-period">بازه فعالیت</label><select id="up-period" name="period"><?php foreach($period_options as $k=>$label) : ?><option value="<?php echo esc_attr($k); ?>" <?php selected((string)$period,(string)$k); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?></select></div><button class="up-button up-button--primary" type="submit">اعمال بازه</button></form>
				<p class="up-muted"><?php echo esc_html(soodpaz_ua_day_label($w['start']).' تا '.soodpaz_ua_day_label($w['today'])); ?>، شامل امروز. سوابق رویداد و زمان روزانه تا حدود ۱۸۰ روز نگه‌داری می‌شوند.</p></div>
			<?php if ( ! $available ) : ?><p class="up-note" role="alert">دریافت تاریخچه کامل نشد. برای جلوگیری از نمایش آمار نادرست، شاخص‌های بازه پنهان شدند.</p><?php else : ?>
			<div class="up-snapshot">
				<div class="up-stat up-stat--purple up-stat--long"><span>زمان فعال در بازه</span><b><?php echo esc_html(soodpaz_ua_duration($n['seconds'])); ?></b></div>
				<div class="up-stat up-stat--accent"><span>روزهای فعال در بازه</span><b><?php echo esc_html(sp_fa($n['days'])); ?></b></div>
				<div class="up-stat up-stat--blue"><span>بازدید صفحه در بازه</span><b><?php echo esc_html(sp_fa($n['views'])); ?></b></div>
				<div class="up-stat up-stat--orange"><span>رویداد ذخیره دستور در بازه</span><b><?php echo esc_html(sp_fa($n['saves'])); ?></b></div>
			</div>
			<div class="up-grid">
				<div class="up-panel"><h3>روند روزانه زمان فعال</h3><p class="up-muted">بیشترین زمان یک روز: <?php echo esc_html(soodpaz_ua_duration($max === 1 && !$n['seconds'] ? 0 : $max)); ?>. روز بدون زمان ثبت‌شده الزاماً به معنی عدم استفاده نیست.</p>
				<?php if(!$n['seconds']) : ?><div class="up-empty">در این بازه زمان فعال ثبت نشده است.</div><?php else : ?><div class="up-chart-wrap"><div class="up-chart">
					<?php $ix=0;$interval=max(1,(int)ceil($w['days']/7));foreach($trend as $d=>$seconds) : $label=soodpaz_ua_day_label($d); ?><div class="up-day" title="<?php echo esc_attr($label.'، '.soodpaz_ua_duration($seconds)); ?>"><div class="up-day-bars"><i class="up-bar" style="height:<?php echo (int)round(100*$seconds/$max); ?>%"></i></div><span class="up-day-label"><?php echo $ix%$interval===0||$d===$w['today']?esc_html(function_exists('sp_jdate')?explode(' ',$label)[0]:sp_fa((int)substr($d,-2))):''; ?></span></div><?php $ix++; endforeach; ?>
				</div></div><?php endif; ?>
				<h3>مواد پرتکرار در همین بازه</h3><?php if($top) : ?><ul class="up-list"><?php foreach($top as $ing) : ?><li><span><?php echo esc_html($ing->object_name); ?></span><b><?php echo esc_html(sp_fa($ing->total).' بار'); ?></b></li><?php endforeach; ?></ul><?php else : ?><p class="up-muted">رویداد افزودن ماده ثبت نشده است.</p><?php endif; ?></div>
				<div class="up-panel"><h3>استفاده از امکانات</h3><p class="up-muted">تعداد دفعات ثبت‌شده در همین بازه؛ ذخیره دستور لزوماً به معنی تعداد دستور فعلی نیست.</p><?php foreach($feature_labels as $k=>$label) : $v=(int)($counts[$k]->total??0); ?><div class="up-feature"><span><?php echo esc_html($label); ?></span><div class="up-track"><div class="up-fill" style="width:<?php echo (int)round(100*$v/$feature_max); ?>%"></div></div><b><?php echo esc_html(sp_fa($v)); ?></b></div><?php endforeach; ?></div>
			</div><?php endif; ?>
		</section>
		<section class="up-section"><div class="up-section-head"><h2>وضعیت فعلی قیمت‌گذاری</h2><span class="up-muted">بر اساس داده‌های ذخیره‌شده، نه محاسبه مجدد قیمت روز</span></div>
			<div class="up-panel"><div class="up-stages"><div class="up-stage"><p>دستورهای ذخیره‌شده</p><b><?php echo esc_html(sp_fa(count($recipes))); ?></b></div><div class="up-stage"><p>دارای هزینه محاسبه‌شده ذخیره‌شده</p><b><?php echo esc_html(sp_fa($has_cost).' از '.sp_fa(count($recipes))); ?></b></div><div class="up-stage"><p>دارای قیمت فروش تعیین‌شده توسط کاربر</p><b><?php echo esc_html(sp_fa($has_sale).' از '.sp_fa(count($recipes))); ?></b></div></div></div>
		</section>
		<section class="up-section">
			<div class="up-section-head"><h2>دستورها و اطلاعات ذخیره‌شده کاربر</h2><span class="up-muted">خصوصی · فقط مدیر سایت</span></div>
			<div class="up-panel"><h3>دستورهای ذخیره‌شده (<?php echo esc_html(sp_fa(count($recipes))); ?>)</h3>
			<?php if($recipes) : ?><div class="up-recipe-grid"><?php foreach($recipes as $recipe_id=>$recipe) :
				if(!is_array($recipe)) continue;
				$items=isset($recipe['items'])&&is_array($recipe['items'])?$recipe['items']:array(); $names=array();
				foreach($items as $item) {
					if(!is_array($item)) continue;
					$key=(string)($item['k']??'');
					$ing=0===strpos($key,'c:')?($custom[substr($key,2)]??array()):($builtins[$key]??array());
					$quantity=isset($item['q'])&&''!==(string)$item['q']?' ('.sp_fa((float)$item['q'],false).' '.($item['u']??'').')':'';
					$names[]=($ing['name']??$key).$quantity;
				}
				$cost=$recipe['sum']['c']??0; $suggested=$recipe['sum']['p']??0; $sale=$recipe['current']??0; ?>
				<article class="up-recipe"><div class="up-recipe-title"><b><?php echo esc_html($recipe['name']??'بدون نام'); ?></b><span class="up-tag"><?php echo ($recipe['kitchen']??'sweet')==='food'?'غذای خانگی':'کیک و شیرینی'; ?></span></div><p class="up-muted"><?php echo esc_html(sp_fa(count($items)).' ماده'); ?></p>
					<div class="up-recipe-amounts"><div><small>هزینه هر <?php echo esc_html($recipe['yu']??'واحد'); ?></small><b><?php echo esc_html(is_numeric($cost)&&$cost>0?sp_fa($cost).' تومان':'—'); ?></b></div><div><small>قیمت پیشنهادی سودپز / هر <?php echo esc_html($recipe['yu']??'واحد'); ?></small><b><?php echo esc_html(is_numeric($suggested)&&$suggested>0?sp_fa($suggested).' تومان':'—'); ?></b></div><div><small>قیمت فروش کاربر / هر <?php echo esc_html($recipe['yu']??'واحد'); ?></small><b><?php echo esc_html(is_numeric($sale)&&$sale>0?sp_fa($sale).' تومان':'وارد نشده'); ?></b></div></div>
					<details><summary>مشاهده مواد و مقدارها</summary><?php if($names) : ?><ul class="up-list"><?php foreach($names as $name) : ?><li><?php echo esc_html($name); ?></li><?php endforeach; ?></ul><?php else : ?><p class="up-muted">ماده‌ای ثبت نشده است.</p><?php endif; ?></details>
				</article><?php endforeach; ?></div><?php else : ?><p class="up-empty">هنوز دستوری ذخیره نشده است.</p><?php endif; ?>
			</div>
			<div class="up-grid">
				<div class="up-panel"><h3>مواد اختصاصی (<?php echo esc_html(sp_fa(count($custom))); ?>)</h3><?php if($custom) : ?><ul class="up-list"><?php foreach($custom as $id=>$ing) : ?><li><b><?php echo esc_html($ing['name']??'بدون نام'); ?></b><span><?php echo esc_html($ing['unit']??'واحد نامشخص'); ?></span></li><?php endforeach; ?></ul><?php else : ?><p class="up-empty">ماده اختصاصی ثبت نکرده است.</p><?php endif; ?></div>
				<div class="up-panel"><h3>قیمت‌های شخصی (<?php echo esc_html(sp_fa(count($price_overrides))); ?>)</h3><?php if($price_overrides) : ?><ul class="up-list"><?php foreach($price_overrides as $key=>$price) : $ing=$builtins[$key]??array(); ?><li><b><?php echo esc_html($ing['name']??$key); ?></b><span><?php echo esc_html(sp_fa((float)$price).' تومان'); ?></span></li><?php endforeach; ?></ul><?php else : ?><p class="up-empty">قیمت شخصی جداگانه‌ای ثبت نکرده است.</p><?php endif; ?></div>
			</div>
			<div class="up-panel" style="margin-block-start:12px"><h3>سایر اطلاعات داشبورد</h3><ul class="up-list"><li>مطالب ذخیره‌شده <b><?php echo esc_html(sp_fa(count($saved_posts))); ?></b></li><li>آخرین صفحه ثبت‌شده <b><?php echo esc_html($summary['last_page']?:'—'); ?></b></li><li>اشتراک فعلی <b><?php echo esc_html($options['plan'][$plan]??'نامشخص'); ?></b></li></ul></div>
		</section>
		<?php if($available) : ?><section class="up-section up-panel up-table-panel">
			<div class="up-table-head"><div class="up-section-head"><div><h2>تاریخچه رویدادهای کاربر</h2><p class="up-muted">جزئیات ثبت‌شده در بازه انتخابی، مرتب از جدید به قدیم</p></div><span class="up-tag"><?php echo esc_html(sp_fa($total).' رویداد مطابق فیلتر'); ?></span></div>
			<form class="up-filter" method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>"><input type="hidden" name="page" value="soodpaz-usage"><input type="hidden" name="sp_user" value="<?php echo $user_id; ?>"><input type="hidden" name="period" value="<?php echo esc_attr($period); ?>"><div class="up-field"><label for="up-event-type">نوع رویداد</label><select id="up-event-type" name="event_type"><option value="all">همه رویدادها</option><?php foreach($labels as $key=>$label) : ?><option value="<?php echo esc_attr($key); ?>" <?php selected($type,$key); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?></select></div><button class="up-button" type="submit">فیلتر تاریخچه</button></form></div>
			<?php if($events) : ?><div class="up-table-scroll"><table class="up-table"><thead><tr><th scope="col">رویداد</th><th scope="col">شرح</th><th scope="col">جزئیات</th><th scope="col">صفحه</th><th scope="col">زمان</th></tr></thead><tbody>
			<?php foreach($events as $event) :
				$details=json_decode((string)$event->details,true);$details=is_array($details)?$details:array();
				$desc=$event->object_name?:($event->page?:'—');$extra=array();
				if(!empty($details['recipe_name']))$extra[]='دستور: '.$details['recipe_name'];
				if(isset($details['quantity'])&&$details['quantity']>0)$extra[]='مقدار: '.sp_fa($details['quantity'],false).' '.($details['unit']??'');
				if(!empty($details['custom']))$extra[]='ماده اختصاصی';
				$event_date=substr((string)$event->created_at,0,10);$event_time=substr((string)$event->created_at,11,5); ?>
				<tr><td><span class="up-tag"><?php echo esc_html($labels[$event->event_type]??$event->event_type); ?></span></td><td><?php echo esc_html($desc); ?></td><td><?php echo esc_html(implode(' · ',$extra)?:'—'); ?></td><td><?php echo esc_html($event->page?:'—'); ?></td><td><?php echo esc_html(soodpaz_ua_day_label($event_date).' '.$event_time); ?></td></tr>
			<?php endforeach; ?></tbody></table></div><?php else : ?><div class="up-empty">رویدادی برای فیلتر و بازه انتخابی ثبت نشده است.</div><?php endif; ?>
			<div class="up-pager"><span class="up-muted">صفحه <?php echo esc_html(sp_fa($page).' از '.sp_fa($pages)); ?></span><div class="up-tags"><?php if($page>1) : ?><a class="up-button" href="<?php echo esc_url(add_query_arg(array('event_type'=>$type,'event_page'=>$page-1),$profile)); ?>">قبلی</a><?php endif; ?><?php if($page<$pages) : ?><a class="up-button" href="<?php echo esc_url(add_query_arg(array('event_type'=>$type,'event_page'=>$page+1),$profile)); ?>">بعدی</a><?php endif; ?></div></div>
		</section><?php endif; ?>
	</div></div>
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
