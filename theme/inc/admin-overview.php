<?php
/**
 * داشبورد تحلیلی و اینفوگرافیک مدیریت سودپَز (مخصوص ادمین)
 * مسیر فایل: theme/inc/admin-overview.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * فرمت اعداد فارسی هماهنگ با هسته سودپَز
 */
function soodpaz_ov_fa( $num ) {
	if ( function_exists( 'sp_fa' ) ) {
		return sp_fa( $num );
	}
	$en = array( '0', '1', '2', '3', '4', '5', '6', '7', '8', '9' );
	$fa = array( '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹' );
	return str_replace( $en, $fa, number_format_i18n( (float) $num ) );
}

/**
 * شمارش سریع رسیدهای در انتظار تأیید برای بج کنار تب مدیریت
 */
function soodpaz_pending_receipts_count() {
	if ( ! is_user_logged_in() || ! current_user_can( 'manage_options' ) ) {
		return 0;
	}
	global $wpdb;
	$pay_ids =$wpdb->get_col(
		"SELECT DISTINCT pm.post_id
		 FROM {$wpdb->postmeta} pm
		 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
		 WHERE pm.meta_key = 'sp_amount' AND p.post_type = 'sp_pay' AND p.post_status != 'trash'
		 ORDER BY p.ID DESC LIMIT 200"
	);
	$wait = 0;
	foreach ( $pay_ids as$pid ) {
		$st = function_exists( 'sp_pay_status' ) ? sp_pay_status( (int) $pid ) : '';
		if ( in_array( $st, array( 'wait', 'pending', 'hold' ), true ) ) {$wait++;
		}
	}
	return $wait;
}

/**
 * استخراج کامل داده‌های تحلیلی سودپَز
 */
function soodpaz_get_admin_overview_data( $force_refresh = false ) {
	if ( ! $force_refresh ) {
		$cached = get_transient( 'soodpaz_admin_ov_v3' );
		if ( false !== $cached && is_array( $cached ) ) {
			return $cached;
		}
	}

	global $wpdb;
	$now              = current_time( 'timestamp' );
	$this_month_start = date( 'Y-m-01 00:00:00', $now );
	$last_month_start = date( 'Y-m-01 00:00:00', strtotime( '-1 month', $now ) );
	$monthly_target   = 30; // هدف فروش ماهانه اشتراک (قابل تغییر)

	// ۱. واکشی کاربران و تحلیل وضعیت پلن‌ها و دستورهای ذخیره‌شده
	$all_users = get_users( array(
		'orderby' => 'registered',
		'order'   => 'DESC',
	) );

	$all_users = array_values( array_filter( $all_users, function( $u ) { return ! user_can( $u, 'manage_options' ); } ) );
	$total_users       = count( $all_users );
	$users_this_month  = 0;
	$users_last_month  = 0;
	$user_plan_counts  = array( 'free' => 0, 'trial' => 0, 'pro' => 0, 'founder' => 0 );
	$expiring_soon     = 0;
	$total_recipes     = 0;
	$sweet_recipes     = 0;
	$food_recipes      = 0;
	$monthly_user_map  = array();

	foreach ( $all_users as $u ) {
		$uid    = (int) $u->ID;
		$reg_ts = strtotime( $u->user_registered );
		$ym     = date( 'Y-m', $reg_ts );
		$monthly_user_map[ $ym ] = isset( $monthly_user_map[ $ym ] ) ? $monthly_user_map[ $ym ] + 1 : 1;

		if ( $u->user_registered >= $this_month_start ) {
			$users_this_month++;
		} elseif ( $u->user_registered >= $last_month_start ) {
			$users_last_month++;
		}

		// بررسی وضعیت پلن کاربر با توابع اصلی سودپَز
		$is_f = function_exists( 'sp_is_founder' ) && sp_is_founder( $uid );
		if ( $is_f ) {
			$user_plan_counts['founder']++;
		}

		if ( function_exists( 'sp_dash_plan' ) ) {
			$pl = sp_dash_plan( $uid );
			$p_type = $pl['plan'] ?? 'free';
			if ( isset( $user_plan_counts[ $p_type ] ) ) {
				$user_plan_counts[ $p_type ]++;
			}
			if ( 'pro' === $p_type && ! empty( $pl['days'] ) && $pl['days'] <= 7 ) {
				$expiring_soon++;
			}
		}

		// شمارش دستورهای کیک و غذا
		if ( function_exists( 'sp_dash_recipes' ) ) {
			$recs = sp_dash_recipes( $uid );
			if ( is_array( $recs ) ) {
				foreach ( $recs as $r ) {
					$total_recipes++;
					if ( ( $r['kitchen'] ?? 'sweet' ) === 'food' ) {
						$food_recipes++;
					} else {
						$sweet_recipes++;
					}
				}
			}
		}
	}

	$user_growth = $users_last_month > 0
		? round( ( ( $users_this_month - $users_last_month ) / $users_last_month ) * 100 )
		: ( $users_this_month > 0 ? 100 : 0 );

	// ۲. آماده‌سازی لیست پلن‌های فروش از sp_pay_plans()
	$plans_breakdown = array();
	if ( function_exists( 'sp_pay_plans' ) ) {
		foreach ( sp_pay_plans() as $pk => $pinfo ) {
			$plans_breakdown[ $pk ] = array(
				'key'     => $pk,
				'label'   => $pinfo['name'] ?? $pk,
				'price'   => (int) ( $pinfo['price'] ?? 0 ),
				'count'   => 0,
				'revenue' => 0,
			);
		}
	}
	if ( empty( $plans_breakdown ) ) {
		$plans_breakdown = array(
			'month'   => array( 'key' => 'month', 'label' => 'ماهانه', 'price' => 0, 'count' => 0, 'revenue' => 0 ),
			'year'    => array( 'key' => 'year', 'label' => 'سالانه', 'price' => 0, 'count' => 0, 'revenue' => 0 ),
			'founder' => array( 'key' => 'founder', 'label' => 'بنیان‌گذار', 'price' => 0, 'count' => 0, 'revenue' => 0 ),
		);
	}

	// ۳. واکشی تمام پرداخت‌ها و رسیدهای کارت‌به‌کارت سودپَز
	$pay_ids = $wpdb->get_col(
		"SELECT DISTINCT pm.post_id
		 FROM {$wpdb->postmeta} pm
		 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
		 WHERE pm.meta_key = 'sp_amount' AND p.post_status != 'trash'
		 ORDER BY p.post_date DESC"
	);

	$total_revenue      = 0;
	$revenue_this_month = 0;
	$revenue_last_month = 0;
	$total_paid_subs    = 0;
	$subs_this_month    = 0;
	$pending_pays       = 0;
	$rejected_pays      = 0;
	$monthly_paid_map   = array();
	$monthly_rev_map    = array();
	$activities         = array();

	foreach ( $pay_ids as $pid ) {
		$pid      = (int) $pid;
		$post_obj = get_post( $pid );
		if ( ! $post_obj ) {
			continue;
		}

		$st       = function_exists( 'sp_pay_status' ) ? sp_pay_status( $pid ) : 'ok';
		$st_label = function_exists( 'sp_pay_status_label' ) ? sp_pay_status_label( $st ) : $st;
		$amount   = (int) get_post_meta( $pid, 'sp_amount', true );
		$plan_key = (string) get_post_meta( $pid, 'sp_plan', true );
		$plan_inf = function_exists( 'sp_pay_plan' ) ? sp_pay_plan( $plan_key ) : array( 'name' => $plan_key );
		$plan_lbl = ! empty( $plan_inf['name'] ) ? $plan_inf['name'] : ( $plan_key ?: 'اشتراک پرو' );
		$ref_code = (string) ( get_post_meta( $pid, 'sp_ref', true ) ?: '#' . $pid );

		$uid   = (int) $post_obj->post_author ?: (int) get_post_meta( $pid, 'sp_uid', true ) ?: (int) get_post_meta( $pid, 'sp_user', true );
		$u_obj = $uid ? get_userdata( $uid ) : null;
		$u_str = $u_obj ? $u_obj->display_name : 'کاربر #' . $uid;

		$p_date = $post_obj->post_date;
		$p_ts   = strtotime( $p_date );
		$p_ym   = date( 'Y-m', $p_ts );
		$j_date = function_exists( 'sp_jdate' ) ? sp_jdate( get_the_date( 'Y-m-d', $post_obj ) ) : wp_date( 'Y/m/d', $p_ts );

		$is_wait = in_array( $st, array( 'wait', 'pending', 'hold' ), true );
		$is_no   = in_array( $st, array( 'no', 'bad', 'rejected', 'cancel' ), true );
		$is_ok   = ! $is_wait && ! $is_no;

		if ( $is_wait ) {
			$pending_pays++;
		} elseif ( $is_no ) {
			$rejected_pays++;
		} else {
			$total_paid_subs++;
			$total_revenue += $amount;
			$monthly_paid_map[ $p_ym ] = isset( $monthly_paid_map[ $p_ym ] ) ? $monthly_paid_map[ $p_ym ] + 1 : 1;
			$monthly_rev_map[ $p_ym ]  = isset( $monthly_rev_map[ $p_ym ] ) ? $monthly_rev_map[ $p_ym ] + $amount : $amount;

			if ( $p_date >= $this_month_start ) {
				$revenue_this_month += $amount;
				$subs_this_month++;
			} elseif ( $p_date >= $last_month_start ) {
				$revenue_last_month += $amount;
			}

			if ( ! isset( $plans_breakdown[ $plan_key ] ) ) {
				$plans_breakdown[ $plan_key ] = array(
					'key'     => $plan_key,
					'label'   => $plan_lbl,
					'price'   => $amount,
					'count'   => 0,
					'revenue' => 0,
				);
			}
			$plans_breakdown[ $plan_key ]['count']++;
			$plans_breakdown[ $plan_key ]['revenue'] += $amount;
		}

		if ( count( $activities ) < 20 ) {
			$activities[] = array(
				'id'         => 'PAY-' . $pid,
				'ref'        => $ref_code,
				'filter'     => $is_wait ? 'wait' : 'payment',
				'title'      => 'رسید ' . $plan_lbl . ' — ' . $u_str,
				'amount_str' => soodpaz_ov_fa( $amount ) . ' تومان',
				'status_lbl' => $st_label,
				'state'      => $is_ok ? 'ok' : ( $is_wait ? 'wait' : 'no' ),
				'date_raw'   => $p_ts,
				'date_str'   => $j_date,
			);
		}
	}

	// افزودن آخرین ثبت‌نام‌ها به جدول فعالیت‌ها
	foreach ( array_slice( $all_users, 0, 10 ) as $ru ) {
		$r_ts   = strtotime( $ru->user_registered );
		$r_jdat = function_exists( 'sp_jdate' ) ? sp_jdate( date( 'Y-m-d', $r_ts ) ) : wp_date( 'Y/m/d', $r_ts );
		$activities[] = array(
			'id'         => 'USR-' . $ru->ID,
			'ref'        => 'عضویت',
			'filter'     => 'register',
			'title'      => 'ثبت‌نام کاربر: ' . $ru->display_name . ' (' . $ru->user_email . ')',
			'amount_str' => 'پلن رایگان',
			'status_lbl' => 'عضو سایت',
			'state'      => 'ok',
			'date_raw'   => $r_ts,
			'date_str'   => $r_jdat,
		);
	}

	usort( $activities, function ( $a, $b ) {
		return $b['date_raw'] <=> $a['date_raw'];
	} );
	$activities = array_slice( $activities, 0, 15 );

	$rev_growth = $revenue_last_month > 0
		? round( ( ( $revenue_this_month - $revenue_last_month ) / $revenue_last_month ) * 100 )
		: ( $revenue_this_month > 0 ? 100 : 0 );

	$active_pro_total = $user_plan_counts['pro']; // unique accounts with active pro access, including manually granted access.
	$conversion_rate  = $total_users > 0 ? round( ( $active_pro_total / $total_users ) * 100, 1 ) : 0; // active pro share, not purchase conversion.
	$published_posts  = (int) ( wp_count_posts( 'post' )->publish ?? 0 );

	// ۴. داده‌های نمودار اینفوگرافیک ۸ ماه اخیر
	$chart_series = array();
	for ( $i = 7; $i >= 0; $i-- ) {
		$ts  = strtotime( "-{$i} months", strtotime( date( 'Y-m-01', $now ) ) );
		$ym  = date( 'Y-m', $ts );
		$lbl = function_exists( 'sp_jdate' ) ? sp_jdate( date( 'Y-m-15', $ts ), 'M' ) : wp_date( 'M', $ts );
		// اگر sp_jdate کل تاریخ را برگرداند، ماه و سال را خلاصه کن
		if ( mb_strlen( $lbl ) > 8 ) {$parts = explode( ' ', $lbl );$lbl   = isset( $parts[1] ) ?$parts[1] : mb_substr( $lbl, 0, 7 );
		}$chart_series[] = array(
			'ym'      => $ym,
			'label'   => $lbl,
			'users'   => $monthly_user_map[$ym ] ?? 0,
			'subs'    => $monthly_paid_map[$ym ] ?? 0,
			'revenue' => $monthly_rev_map[$ym ] ?? 0,
		);
	}

	$data = array(
		'total_users'        => $total_users,
		'users_this_month'   => $users_this_month,
		'user_growth'        => $user_growth,
		'user_plan_counts'   => $user_plan_counts,
		'plans_breakdown'    => $plans_breakdown,
		'total_paid_subs'    => $total_paid_subs,
		'active_pro_total'   => $active_pro_total,
		'subs_this_month'    => $subs_this_month,
		'pending_pays'       => $pending_pays,
		'rejected_pays'      => $rejected_pays,
		'total_revenue'      => $total_revenue,
		'revenue_this_month' => $revenue_this_month,
		'rev_growth'         => $rev_growth,
		'conversion_rate'    => $conversion_rate,
		'expiring_soon'      => $expiring_soon,
		'total_recipes'      => $total_recipes,
		'sweet_recipes'      => $sweet_recipes,
		'food_recipes'       => $food_recipes,
		'published_posts'    => $published_posts,
		'monthly_target'     => $monthly_target,
		'chart_series'       => $chart_series,
		'activities'         => $activities,
	);

	set_transient( 'soodpaz_admin_ov_v3', $data, 5 * MINUTE_IN_SECONDS );
	return $data;
}

/**
 * خروجی اکسل (CSV) از کاربران، وضعیت اشتراک و تعداد دستورها (فقط ادمین)
 */
add_action( 'admin_post_soodpaz_export_users_csv', function () {
	if ( ! is_user_logged_in() || ! current_user_can( 'manage_options' ) ) {
		wp_die( 'دسترسی غیرمجاز.' );
	}
	check_admin_referer( 'soodpaz_csv_export' );

	header( 'Content-Type: text/csv; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename=soodpaz-users-' . date( 'Y-m-d' ) . '.csv' );

	$out = fopen( 'php://output', 'w' );
	fprintf( $out, chr( 0xEF ) . chr( 0xBB ) . chr( 0xBF ) );
	fputcsv( $out, array( 'ID', 'نام نمایشی', 'ایمیل', 'تاریخ عضویت', 'وضعیت اشتراک', 'بنیان‌گذار', 'تعداد دستورها' ) );

	$users = get_users( array( 'orderby' => 'ID', 'order' => 'DESC' ) );
	foreach ( $users as $u ) {
		$uid     = (int) $u->ID;
		$pl      = function_exists( 'sp_dash_plan' ) ? sp_dash_plan( $uid ) : array( 'label' => 'نامشخص' );
		$founder = ( function_exists( 'sp_is_founder' ) && sp_is_founder( $uid ) ) ? 'بله' : 'خیر';
		$recs    = function_exists( 'sp_dash_recipes' ) ? count( sp_dash_recipes( $uid ) ) : 0;
		fputcsv( $out, array( $uid, $u->display_name, $u->user_email, $u->user_registered, $pl['label'] ?? '', $founder, $recs ) );
	}
	fclose( $out );
	exit;
} );

/**
 * رندر رابط کاربری اینفوگرافیک نمای کلی سایت (Kova Style)
 */
function soodpaz_render_admin_overview() {
	if ( ! is_user_logged_in() || ! current_user_can( 'manage_options' ) ) {
		return '';
	}

	$force        = isset( $_GET['sp_refresh'] ) && '1' === $_GET['sp_refresh'];
	$stats        = soodpaz_get_admin_overview_data( $force );
	$current_user = wp_get_current_user();
	$export_url   = wp_nonce_url( admin_url( 'admin-post.php?action=soodpaz_export_users_csv' ), 'soodpaz_csv_export' );
	$refresh_url  = add_query_arg( array( 'tab' => 'overview', 'sp_refresh' => '1' ), get_permalink() );

	$target_base = max( 1, $stats['monthly_target'] );
	$goal_val    = $stats['subs_this_month'] > 0 ? $stats['subs_this_month'] : $stats['total_paid_subs'];
	$goal_pct    = min( 100, round( ( $goal_val / $target_base ) * 100 ) );

	$max_bar = 1;
	foreach ( $stats['chart_series'] as $pt ) {
		$sum = $pt['users'] + $pt['subs'];
		if ( $sum > $max_bar ) {
			$max_bar = $sum;
		}
	}

	$rec_tot   = max( 1, $stats['total_recipes'] );
	$sweet_pct = round( ( $stats['sweet_recipes'] / $rec_tot ) * 100 );
	$food_pct  = 100 - $sweet_pct;

	ob_start();
	?>
	<style>
		@font-face{font-family:Vazirmatn;src:url('<?php echo esc_url( SP_URI . '/assets/fonts/Vazirmatn-var.woff2' ); ?>') format('woff2');font-weight:100 900;font-display:swap}
		@font-face{font-family:SPDisplay;src:url('<?php echo esc_url( SP_URI . '/assets/fonts/Estedad-800.woff2' ); ?>') format('woff2');font-weight:800 900;font-display:swap}
		.sp-kova,.sp-kova button,.sp-kova input,.sp-kova select{font-family:Vazirmatn,Tahoma,sans-serif}
		.sp-kova h1,.sp-kova h2,.sp-kova h3,.sp-kv-balance,.sp-kv-tile__big{font-family:SPDisplay,Vazirmatn,sans-serif}
		.sp-kova{font-family:Vazirmatn,Tahoma,sans-serif;line-height:1.85}
		.sp-kova__hi,.sp-kova h2,.sp-kova h3{letter-spacing:0;line-height:1.55}
		.sp-kova__sub{line-height:1.9}
		.sp-kv-card{border:1px solid var(--kv-border);box-shadow:0 6px 24px rgba(35,35,38,.045)}
		.sp-kv-tbl,.sp-kv-tbl th,.sp-kv-tbl td{font-family:Vazirmatn,Tahoma,sans-serif;line-height:1.8}
		.sp-kv-tbl th{font-weight:800;padding:12px 11px}
		.sp-kv-tbl td{padding:13px 11px}
		.sp-kv-in{font-family:Vazirmatn,Tahoma,sans-serif;min-height:40px}
		.sp-kova {
			--kv-bg: #F3F2EE;
			--kv-card: #FFFFFF;
			--kv-soft: #F7F7F5;
			--kv-ink: #18181B;
			--kv-muted: #71717A;
			--kv-orange: #EB5A28;
			--kv-orange-lt: #F57B51;
			--kv-green-bg: #DCFCE7;
			--kv-green-ink: #15803D;
			--kv-amber-bg: #FEF3C7;
			--kv-amber-ink: #B45309;
			--kv-red-ink: #DC2626;
			--kv-border: #E5E5E0;
			background: var(--kv-bg);
			border-radius: 24px;
			padding: 24px;
			color: var(--kv-ink);
			direction: rtl;
			text-align: right;
		}
		.sp-kova * { box-sizing: border-box; }
		.sp-kova__top {
			display: flex;
			justify-content: space-between;
			align-items: center;
			flex-wrap: wrap;
			gap: 12px;
			margin-bottom: 22px;
		}
		.sp-kova__hi {
			font-size: 23px;
			font-weight: 800;
			margin: 0 0 4px;
			color: var(--kv-ink);
		}
		.sp-kova__sub {
			font-size: 13px;
			color: var(--kv-muted);
			margin: 0;
		}
		.sp-kova__badges {
			display: flex;
			align-items: center;
			gap: 8px;
			flex-wrap: wrap;
		}
		.sp-kv-pill {
			background: var(--kv-ink);
			color: #fff;
			font-size: 12px;
			font-weight: 700;
			padding: 7px 14px;
			border-radius: 999px;
			display: inline-flex;
			align-items: center;
			gap: 6px;
			text-decoration: none !important;
		}
		.sp-kv-pill i {
			width: 8px;
			height: 8px;
			border-radius: 50%;
			background: var(--kv-orange);
			display: inline-block;
		}
		.sp-kv-pill--warn {
			background: var(--kv-orange);
			color: #fff !important;
		}

		/* گرید اصلی ۳ ستونه مشابه طرح Kova */
		.sp-kova__grid {
			display: grid;
			grid-template-columns: 1.15fr 1fr 1.1fr;
			gap: 16px;
			margin-bottom: 16px;
		}
		.sp-kv-card {
			background: var(--kv-card);
			border-radius: 22px;
			padding: 20px;
			box-shadow: 0 2px 10px rgba(0,0,0,0.025);
		}
		.sp-kv-lbl {
			font-size: 12.5px;
			color: var(--kv-muted);
			font-weight: 600;
			display: flex;
			justify-content: space-between;
			align-items: center;
		}
		.sp-kv-balance {
			font-size: 30px;
			font-weight: 800;
			margin: 10px 0 8px;
			line-height: 1.15;
			color: var(--kv-ink);
		}
		.sp-kv-balance small {
			font-size: 13px;
			font-weight: 600;
			color: var(--kv-muted);
		}
		.sp-kv-growth {
			display: inline-flex;
			align-items: center;
			background: var(--kv-green-bg);
			color: var(--kv-green-ink);
			font-size: 11.5px;
			font-weight: 700;
			padding: 3px 9px;
			border-radius: 999px;
		}
		.sp-kv-btns {
			display: grid;
			grid-template-columns: 1fr 1fr;
			gap: 8px;
			margin: 16px 0;
		}
		.sp-kv-btn {
			display: inline-flex;
			align-items: center;
			justify-content: center;
			gap: 5px;
			padding: 10px 12px;
			border-radius: 999px;
			font-size: 12px;
			font-weight: 700;
			text-decoration: none !important;
			cursor: pointer;
			transition: opacity 0.15s ease, transform 0.15s ease;
		}
		.sp-kv-btn:hover { opacity: 0.9; transform: translateY(-1px); }
		.sp-kv-btn--dark { background: var(--kv-ink); color: #fff !important; }
		.sp-kv-btn--soft { background: var(--kv-soft); color: var(--kv-ink) !important; border: 1px solid var(--kv-border); }

		/* باکس تفکیک انواع اشتراک (مشابه Wallets در عکس) */
		.sp-kv-wallets {
			background: var(--kv-soft);
			border-radius: 16px;
			padding: 13px;
		}
		.sp-kv-wallets__hd {
			display: flex;
			justify-content: space-between;
			font-size: 12px;
			font-weight: 700;
			margin-bottom: 10px;
		}
		.sp-kv-wallets__list {
			display: grid;
			grid-template-columns: repeat(auto-fit, minmax(92px, 1fr));
			gap: 8px;
		}
		.sp-kv-witem {
			background: #fff;
			border-radius: 12px;
			padding: 10px;
			border: 1px solid rgba(0,0,0,0.04);
		}
		.sp-kv-witem__t {
			font-size: 11px;
			color: var(--kv-muted);
			font-weight: 600;
			margin-bottom: 4px;
			white-space: nowrap;
			overflow: hidden;
			text-overflow: ellipsis;
		}
		.sp-kv-witem__n {
			font-size: 17px;
			font-weight: 800;
			color: var(--kv-ink);
		}
		.sp-kv-witem__s {
			font-size: 10px;
			color: var(--kv-green-ink);
			font-weight: 700;
			margin-top: 3px;
		}

		/* بلوک ۴تایی وسط */
		.sp-kv-bento4 {
			background: var(--kv-card);
			border-radius: 22px;
			padding: 12px;
			display: grid;
			grid-template-columns: 1fr 1fr;
			grid-template-rows: 1fr 1fr;
			gap: 10px;
		}
		.sp-kv-tile {
			background: var(--kv-soft);
			border-radius: 17px;
			padding: 16px;
			display: flex;
			flex-direction: column;
			justify-content: space-between;
			min-height: 142px;
		}
		.sp-kv-tile--accent {
			background: var(--kv-orange);
			color: #fff;
		}
		.sp-kv-tile--accent .sp-kv-lbl { color: rgba(255,255,255,0.9); }
		.sp-kv-tile--accent .sp-kv-tile__big { color: #fff; }
		.sp-kv-tile__ico {
			width: 28px;
			height: 28px;
			border-radius: 8px;
			display: inline-flex;
			align-items: center;
			justify-content: center;
			background: #fff;
			border: 1px solid var(--kv-border);
			font-size: 13px;
		}
		.sp-kv-tile--accent .sp-kv-tile__ico {
			background: rgba(255,255,255,0.2);
			border: none;
			color: #fff;
		}
		.sp-kv-tile__big {
			font-size: 26px;
			font-weight: 800;
			color: var(--kv-ink);
			margin: 12px 0 6px;
			line-height: 1.1;
		}
		.sp-kv-tile__ft {
			font-size: 11px;
			color: var(--kv-muted);
			font-weight: 600;
		}
		.sp-kv-tile--accent .sp-kv-tile__ft {
			color: #fff;
			background: rgba(255,255,255,0.2);
			padding: 3px 8px;
			border-radius: 999px;
			width: fit-content;
		}

		/* نمودار کپسولی هاشوردار ۸ ماهه */
		.sp-kv-chart {
			background: var(--kv-soft);
			border-radius: 16px;
			padding: 14px;
			margin-top: 12px;
		}
		.sp-kv-chart__hd {
			display: flex;
			justify-content: space-between;
			align-items: center;
			font-size: 11.5px;
			margin-bottom: 12px;
		}
		.sp-kv-legend {
			display: flex;
			gap: 10px;
			color: var(--kv-muted);
			font-size: 11px;
		}
		.sp-kv-legend i {
			display: inline-block;
			width: 8px;
			height: 8px;
			border-radius: 50%;
			margin-left: 4px;
		}
		.sp-kv-bars {
			display: grid;
			grid-template-columns: repeat(8, 1fr);
			gap: 8px;
			height: 165px;
			align-items: end;
			padding-top: 18px;
		}
		.sp-kv-bcol {
			display: flex;
			flex-direction: column;
			align-items: center;
			justify-content: flex-end;
			height: 100%;
			position: relative;
		}
		.sp-kv-bstack {
			width: 100%;
			max-width: 24px;
			height: 128px;
			display: flex;
			flex-direction: column;
			justify-content: flex-end;
			gap: 4px;
		}
		.sp-kv-btop {
			width: 100%;
			border-radius: 7px;
			min-height: 8px;
			background: repeating-linear-gradient(
				-45deg,
				var(--kv-orange),
				var(--kv-orange) 5px,
				var(--kv-orange-lt) 5px,
				var(--kv-orange-lt) 10px
			);
		}
		.sp-kv-bbot {
			width: 100%;
			border-radius: 7px;
			min-height: 10px;
			background: var(--kv-ink);
		}
		.sp-kv-blbl {
			font-size: 10px;
			color: var(--kv-muted);
			margin-top: 6px;
			white-space: nowrap;
		}
		.sp-kv-btip {
			position: absolute;
			top: -8px;
			background: var(--kv-ink);
			color: #fff;
			font-size: 10px;
			padding: 4px 7px;
			border-radius: 6px;
			white-space: nowrap;
			opacity: 0;
			pointer-events: none;
			transition: opacity 0.15s ease;
			z-index: 10;
		}
		.sp-kv-bcol:hover .sp-kv-btip { opacity: 1; }

		/* نوار تفکیک کیک و غذا زیر نمودار */
		.sp-kv-kitchen {
			margin-top: 12px;
			font-size: 11.5px;
		}
		.sp-kv-kitchen__bar {
			height: 8px;
			border-radius: 999px;
			background: #E4E4E7;
			overflow: hidden;
			display: flex;
			margin: 6px 0;
		}

		/* ردیف پایین: هدف ماهانه + جدول فعالیت‌های زنده */
		.sp-kova__bot {
			display: grid;
			grid-template-columns: 0.95fr 2.05fr;
			gap: 16px;
		}
		.sp-kv-track {
			height: 15px;
			border-radius: 999px;
			background: repeating-linear-gradient(-45deg, #E4E4E7, #E4E4E7 6px, #F4F4F5 6px, #F4F4F5 12px);
			overflow: hidden;
			margin: 14px 0 10px;
		}
		.sp-kv-fill {
			height: 100%;
			border-radius: 999px;
			background: repeating-linear-gradient(-45deg, var(--kv-orange), var(--kv-orange) 6px, var(--kv-orange-lt) 6px, var(--kv-orange-lt) 12px);
		}
		.sp-kv-mini3 {
			display: grid;
			grid-template-columns: repeat(3, 1fr);
			gap: 8px;
			margin-top: 18px;
			padding-top: 14px;
			border-top: 1px solid var(--kv-border);
		}
		.sp-kv-mini3 div {
			background: var(--kv-soft);
			border-radius: 12px;
			padding: 10px 6px;
			text-align: center;
		}
		.sp-kv-mini3 b { display: block; font-size: 16px; font-weight: 800; }
		.sp-kv-mini3 small { font-size: 10.5px; color: var(--kv-muted); }

		/* جدول فعالیت‌ها */
		.sp-kv-thd {
			display: flex;
			justify-content: space-between;
			align-items: center;
			flex-wrap: wrap;
			gap: 10px;
			margin-bottom: 12px;
		}
		.sp-kv-ctrls { display: flex; gap: 8px; flex-wrap: wrap; }
		.sp-kv-in {
			background: var(--kv-soft);
			border: 1px solid var(--kv-border);
			border-radius: 999px;
			padding: 6px 12px;
			font-size: 12px;
			font-family: inherit;
			color: var(--kv-ink);
			outline: none;
		}
		.sp-kv-twrap { overflow-x: auto; }
		.sp-kv-tbl { width: 100%; border-collapse: collapse; font-size: 12.5px; }
		.sp-kv-tbl th {
			background: var(--kv-soft);
			color: var(--kv-muted);
			font-weight: 700;
			font-size: 11.5px;
			padding: 9px 10px;
			text-align: right;
		}
		.sp-kv-tbl th:first-child { border-radius: 0 10px 10px 0; }
		.sp-kv-tbl th:last-child { border-radius: 10px 0 0 10px; }
		.sp-kv-tbl td {
			padding: 11px 10px;
			border-bottom: 1px solid #F4F4F5;
			vertical-align: middle;
		}
		.sp-kv-st {
			display: inline-flex;
			align-items: center;
			gap: 5px;
			font-weight: 700;
			font-size: 11.5px;
		}
		.sp-kv-st::before {
			content: '';
			width: 7px;
			height: 7px;
			border-radius: 50%;
		}
		.sp-kv-st.is-ok { color: var(--kv-green-ink); }
		.sp-kv-st.is-ok::before { background: var(--kv-green-ink); }
		.sp-kv-st.is-wait { color: var(--kv-amber-ink); }
		.sp-kv-st.is-wait::before { background: #F59E0B; }
		.sp-kv-st.is-no { color: var(--kv-red-ink); }
		.sp-kv-st.is-no::before { background: var(--kv-red-ink); }

		@media (max-width: 1180px) {
			.sp-kova__grid { grid-template-columns: 1fr; }
			.sp-kova__bot { grid-template-columns: 1fr; }
		}
		@media (max-width: 600px) {
			.sp-kova { padding: 14px; border-radius: 18px; }
			.sp-kv-bento4 { grid-template-columns: 1fr; }
		}
	</style>

	<div class="sp-kova">
		<!-- هدر داشبورد مدیریت -->
		<div class="sp-kova__top">
			<div>
				<h2 class="sp-kova__hi">نمای کلی سودپَز — سلام <?php echo esc_html( $current_user->display_name ); ?></h2>
				<p class="sp-kova__sub">گزارش لحظه‌ای کاربران، تفکیک اشتراک‌های فروخته‌شده، جریان درآمد و دستورهای سایت</p>
			</div>
			<div class="sp-kova__badges">
				<?php if ( $stats['pending_pays'] > 0 ) : ?>
					<a href="<?php echo esc_url( admin_url() ); ?>" class="sp-kv-pill sp-kv-pill--warn">
						<?php echo esc_html( soodpaz_ov_fa( $stats['pending_pays'] ) ); ?> رسید منتظر تأیید در پیشخوان ↰
					</a>
				<?php endif; ?>
				<span class="sp-kv-pill"><i></i>فقط قابل مشاهده برای مدیر</span>
			</div>
		</div>

		<!-- ردیف اول: ۳ ستون اصلی -->
		<div class="sp-kova__grid">

			<!-- ۱. کارت درآمد کل و تفکیک اشتراک‌ها -->
			<div class="sp-kv-card">
				<div class="sp-kv-lbl">
					<span>مجموع درآمد تأییدشده</span>
					<span style="background:var(--kv-soft);padding:3px 9px;border-radius:999px;font-size:11px;">کارت‌به‌کارت</span>
				</div>
				<div class="sp-kv-balance">
					<?php echo esc_html( soodpaz_ov_fa( $stats['total_revenue'] ) ); ?>
					<small>تومان</small>
				</div>
				<div>
					<span class="sp-kv-growth">
						<?php echo ( $stats['rev_growth'] >= 0 ? '↑ ' : '↓ ' ) . esc_html( soodpaz_ov_fa( abs( $stats['rev_growth'] ) ) ) . '٪'; ?>
					</span>
					<span style="font-size:11.5px;color:var(--kv-muted);margin-right:5px;">نسبت به ماه قبل (این ماه: <?php echo esc_html( soodpaz_ov_fa( $stats['revenue_this_month'] ) ); ?> ت)</span>
				</div>

				<div class="sp-kv-btns">
					<a href="<?php echo esc_url( $export_url ); ?>" class="sp-kv-btn sp-kv-btn--dark">⬇ خروجی اکسل کاربران</a>
					<a href="<?php echo esc_url( $refresh_url ); ?>" class="sp-kv-btn sp-kv-btn--soft">↻ بروزرسانی آمار</a>
				</div>

				<div class="sp-kv-wallets">
					<div class="sp-kv-wallets__hd">
						<span>اشتراک‌های خریداری‌شده به تفکیک</span>
						<span style="color:var(--kv-muted);">جمع: <?php echo esc_html( soodpaz_ov_fa( $stats['total_paid_subs'] ) ); ?></span>
					</div>
					<div class="sp-kv-wallets__list">
						<?php foreach ( $stats['plans_breakdown'] as $pl_item ) : ?>
							<div class="sp-kv-witem">
								<div class="sp-kv-witem__t" title="<?php echo esc_attr( $pl_item['label'] ); ?>"><?php echo esc_html( $pl_item['label'] ); ?></div>
								<div class="sp-kv-witem__n"><?php echo esc_html( soodpaz_ov_fa( $pl_item['count'] ) ); ?></div>
								<div class="sp-kv-witem__s"><?php echo esc_html( soodpaz_ov_fa( $pl_item['revenue'] ) ); ?> ت</div>
							</div>
						<?php endforeach; ?>
					</div>
				</div>
			</div>

			<!-- ۲. شبکه ۴تایی شاخص‌های کلیدی (Bento KPIs) -->
			<div class="sp-kv-bento4">
				<!-- کارت نارنجی شاخص: اشتراک‌ها -->
				<div class="sp-kv-tile sp-kv-tile--accent">
					<div class="sp-kv-lbl">
						<span>حساب‌های پرو فعال</span>
						<span class="sp-kv-tile__ico">★</span>
					</div>
					<div>
						<div class="sp-kv-tile__big"><?php echo esc_html( soodpaz_ov_fa( $stats['active_pro_total'] ) ); ?></div>
						<div class="sp-kv-tile__ft">+<?php echo esc_html( soodpaz_ov_fa( $stats['subs_this_month'] ) ); ?> خرید در این ماه</div>
					</div>
				</div>

				<!-- کل کاربران -->
				<div class="sp-kv-tile">
					<div class="sp-kv-lbl">
						<span>کل کاربران سایت</span>
						<span class="sp-kv-tile__ico">👥</span>
					</div>
					<div>
						<div class="sp-kv-tile__big"><?php echo esc_html( soodpaz_ov_fa( $stats['total_users'] ) ); ?></div>
						<div class="sp-kv-tile__ft">
							<b style="color:var(--kv-green-ink);">+<?php echo esc_html( soodpaz_ov_fa( $stats['users_this_month'] ) ); ?></b> این ماه · <?php echo esc_html( soodpaz_ov_fa( $stats['user_plan_counts']['trial'] ) ); ?> آزمایشی
						</div>
					</div>
				</div>

				<!-- سهم پرو فعال و بنیان‌گذاران -->
				<div class="sp-kv-tile">
					<div class="sp-kv-lbl">
						<span>سهم پرو فعال به پرو</span>
						<span class="sp-kv-tile__ico">⚡</span>
					</div>
					<div>
						<div class="sp-kv-tile__big"><?php echo esc_html( soodpaz_ov_fa( $stats['conversion_rate'] ) ); ?>٪</div>
						<div class="sp-kv-tile__ft">★ <?php echo esc_html( soodpaz_ov_fa( $stats['user_plan_counts']['founder'] ) ); ?> عضو بنیان‌گذار</div>
					</div>
				</div>

				<!-- رسیدهای منتظر و انقضا -->
				<div class="sp-kv-tile">
					<div class="sp-kv-lbl">
						<span>رسید منتظر بررسی</span>
						<span class="sp-kv-tile__ico">⏳</span>
					</div>
					<div>
						<div class="sp-kv-tile__big"><?php echo esc_html( soodpaz_ov_fa( $stats['pending_pays'] ) ); ?></div>
						<div class="sp-kv-tile__ft"><?php echo esc_html( soodpaz_ov_fa( $stats['expiring_soon'] ) ); ?> اشتراک رو به اتمام (۷ روز)</div>
					</div>
				</div>
			</div>

			<!-- ۳. نمودار اینفوگرافیک ۸ ماه اخیر + گرایش دستورها -->
			<div class="sp-kv-card">
				<div class="sp-kv-lbl">
					<span style="font-size:14.5px;font-weight:800;color:var(--kv-ink);">روند جذب و فروش ۸ ماه اخیر</span>
				</div>

				<div class="sp-kv-chart">
					<div class="sp-kv-chart__hd">
						<b>مقایسه ماهانه</b>
						<div class="sp-kv-legend">
							<span><i style="background:var(--kv-orange);"></i>خرید اشتراک</span>
							<span><i style="background:var(--kv-ink);"></i>ثبت‌نام</span>
						</div>
					</div>

					<div class="sp-kv-bars">
						<?php foreach ( $stats['chart_series'] as $bar ) :
							$u_h = max( 10, round( ( $bar['users'] / $max_bar ) * 90 ) );
							$s_h = $bar['subs'] > 0 ? max( 14, round( ( $bar['subs'] / $max_bar ) * 90 ) ) : 7;
							?>
							<div class="sp-kv-bcol">
								<div class="sp-kv-btip">
									<?php echo esc_html( soodpaz_ov_fa( $bar['users'] ) ); ?> عضو | <?php echo esc_html( soodpaz_ov_fa( $bar['subs'] ) ); ?> خرید
								</div>
								<div class="sp-kv-bstack">
									<div class="sp-kv-btop" style="height:<?php echo esc_attr( $s_h ); ?>px;"></div>
									<div class="sp-kv-bbot" style="height:<?php echo esc_attr( $u_h ); ?>px;"></div>
								</div>
								<span class="sp-kv-blbl"><?php echo esc_html( $bar['label'] ); ?></span>
							</div>
						<?php endforeach; ?>
					</div>
				</div>

				<div class="sp-kv-kitchen">
					<div style="display:flex;justify-content:space-between;color:var(--kv-muted);">
						<span>🎂 قنادی و کیک: <b><?php echo esc_html( soodpaz_ov_fa( $sweet_pct ) ); ?>٪</b></span>
						<span>🍲 غذای خانگی: <b><?php echo esc_html( soodpaz_ov_fa( $food_pct ) ); ?>٪</b></span>
					</div>
					<div class="sp-kv-kitchen__bar">
						<span style="width:<?php echo esc_attr( $sweet_pct ); ?>%;background:var(--kv-orange);"></span>
						<span style="width:<?php echo esc_attr( $food_pct ); ?>%;background:var(--kv-ink);"></span>
					</div>
				</div>
			</div>

		</div>

		<!-- ردیف دوم: هدف فروش ماهانه + جدول آخرین فعالیت‌ها -->
		<div class="sp-kova__bot">

			<!-- نوار هاشوردار هدف ماهانه + آمار محتوا -->
			<div class="sp-kv-card">
				<div class="sp-kv-lbl">
					<span style="font-size:14.5px;font-weight:800;color:var(--kv-ink);">هدف فروش اشتراک ماهانه</span>
					<b style="color:var(--kv-orange);"><?php echo esc_html( soodpaz_ov_fa( $goal_pct ) ); ?>٪</b>
				</div>

				<div class="sp-kv-track">
					<div class="sp-kv-fill" style="width:<?php echo esc_attr( max( 6, $goal_pct ) ); ?>%;"></div>
				</div>

				<div style="display:flex;justify-content:space-between;font-size:12px;font-weight:700;">
					<span><?php echo esc_html( soodpaz_ov_fa( $goal_val ) ); ?> اشتراک فروخته‌شده</span>
					<span style="color:var(--kv-muted);">هدف: <?php echo esc_html( soodpaz_ov_fa( $stats['monthly_target'] ) ); ?></span>
				</div>

				<div class="sp-kv-mini3">
					<div>
						<b><?php echo esc_html( soodpaz_ov_fa( $stats['total_recipes'] ) ); ?></b>
						<small>کل دستورهای کاربران</small>
					</div>
					<div>
						<b><?php echo esc_html( soodpaz_ov_fa( $stats['user_plan_counts']['free'] ) ); ?></b>
						<small>کاربران رایگان</small>
					</div>
					<div>
						<b><?php echo esc_html( soodpaz_ov_fa( $stats['published_posts'] ) ); ?></b>
						<small>مقالات مجله</small>
					</div>
				</div>
			</div>

			<!-- جدول زنده آخرین پرداخت‌ها و ثبت‌نام‌ها -->
			<div class="sp-kv-card">
				<div class="sp-kv-thd">
					<b style="font-size:15px;">آخرین رسیدها و فعالیت‌های کاربران</b>
					<div class="sp-kv-ctrls">
						<input type="text" id="spKvSearch" class="sp-kv-in" placeholder="جستجوی نام، ایمیل یا پیگیری...">
						<select id="spKvFilter" class="sp-kv-in">
							<option value="all">همه رویدادها</option>
							<option value="payment">خریدهای اشتراک</option>
							<option value="wait">رسیدهای منتظر تأیید</option>
							<option value="register">ثبت‌نام کاربران</option>
						</select>
					</div>
				</div>

				<div class="sp-kv-twrap">
					<table class="sp-kv-tbl" id="spKvTable">
						<thead>
							<tr>
								<th>کد / پیگیری</th>
								<th>شرح رویداد</th>
								<th>مبلغ / پلن</th>
								<th>وضعیت</th>
								<th>تاریخ</th>
							</tr>
						</thead>
						<tbody>
							<?php if ( empty( $stats['activities'] ) ) : ?>
								<tr><td colspan="5" style="text-align:center;color:var(--kv-muted);">هنوز رویدادی ثبت نشده است.</td></tr>
							<?php else : ?>
								<?php foreach ( $stats['activities'] as $act ) : ?>
									<tr data-filter="<?php echo esc_attr( $act['filter'] ); ?>">
										<td style="font-weight:700;direction:ltr;text-align:right;"><?php echo esc_html( $act['ref'] ); ?></td>
										<td><?php echo esc_html( $act['title'] ); ?></td>
										<td style="font-weight:700;"><?php echo esc_html( $act['amount_str'] ); ?></td>
										<td>
											<span class="sp-kv-st is-<?php echo esc_attr( $act['state'] ); ?>">
												<?php echo esc_html( $act['status_lbl'] ); ?>
											</span>
										</td>
										<td style="color:var(--kv-muted);font-size:11.5px;"><?php echo esc_html( $act['date_str'] ); ?></td>
									</tr>
								<?php endforeach; ?>
							<?php endif; ?>
						</tbody>
					</table>
				</div>
			</div>

		</div>
	</div>

	<script>
	(function() {
		// جستجو و فیلتر آنی جدول
		var sIn = document.getElementById('spKvSearch');
		var fSel = document.getElementById('spKvFilter');
		var tbl = document.getElementById('spKvTable');
		if (sIn && fSel && tbl) {
			function applyFilter() {
				var q = sIn.value.toLowerCase().trim();
				var f = fSel.value;
				tbl.querySelectorAll('tbody tr[data-filter]').forEach(function(tr) {
					var tf = tr.getAttribute('data-filter');
					var matchF = (f === 'all' || tf === f || (f === 'payment' && tf === 'wait'));
					var matchQ = (!q || tr.textContent.toLowerCase().indexOf(q) !== -1);
					tr.style.display = (matchF && matchQ) ? '' : 'none';
				});
			}
			sIn.addEventListener('input', applyFilter);
			fSel.addEventListener('change', applyFilter);
		}

		// باز ماندن خودکار تب نمای کلی هنگام زدن دکمه بروزرسانی آمار
		if (window.location.search.indexOf('tab=overview') !== -1) {
			var btn = document.querySelector('.sp-rail__b[data-tab="overview"]');
			if (btn) {
				setTimeout(function() { btn.click(); }, 50);
			}
		}
	})();
	</script>
	<?php
	return ob_get_clean();
}

/**
 * افزودن منوی «نمای کلی سودپَز» در پیشخوان وردپرس (/wp-admin)
 */
add_action( 'admin_menu', function () {
	add_menu_page(
		'نمای کلی سودپَز',
		'نمای کلی سودپَز',
		'manage_options',
		'soodpaz-overview',
		function () {
			$overview = soodpaz_render_admin_overview();
			if ( function_exists( 'soodpaz_ua_render_admin_section' ) ) {
				$overview .= soodpaz_ua_render_admin_section();
			}
			echo '<div class="wrap">' . $overview . '</div>';
		},
		'dashicons-chart-area',
		2
	);
} );

/**
 * شورت‌کد [soodpaz_admin_overview] — برای وقتی که نمای کلی روی یک برگه‌ی سایت نشان داده می‌شود.
 */
add_shortcode( 'soodpaz_admin_overview', 'soodpaz_render_admin_overview' );
