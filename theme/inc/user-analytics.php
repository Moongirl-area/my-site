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
function soodpaz_ua_report_event_days( $window ) {
	global $wpdb;
	$table = $wpdb->prefix.'sp_user_activity';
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
		FROM {$table} WHERE user_id>0 AND created_at >= %s AND created_at < %s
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
