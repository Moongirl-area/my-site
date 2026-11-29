<?php
/**
 * Soodpaz Admin Analytics Overview (Kova-Inspired Infographic Dashboard)
 * Path: theme/inc/admin-overview.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * تبدیل اعداد انگلیسی به فارسی برای نمایش یکدست
 */
function soodpaz_fa_digits( $input ) {
    $en = array( '0', '1', '2', '3', '4', '5', '6', '7', '8', '9' );
    $fa = array( '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹' );
    return str_replace( $en, $fa, (string) $input );
}

/**
 * جمع‌آوری داده‌های تحلیلی سایت (فقط قابل اجرا برای ادمین)
 */
function soodpaz_get_admin_overview_data() {
    global $wpdb;

    // تنظیمات کلیدهای دیتابیس (در صورت تفاوت نام متاها در payments.php از اینجا قابل تنظیم است)
    $config = array(
        'monthly_target_subs' => 50, // هدف تعداد فروش اشتراک در ماه
        'plan_meta_keys'      => array( 'soodpaz_plan', 'sp_plan', 'user_plan', 'subscription_plan', 'plan_type' ),
        'expiry_meta_keys'    => array( 'soodpaz_plan_expires', 'sp_plan_expiry', 'subscription_expires', 'expires_at' ),
        'payment_tables'      => array(
            $wpdb->prefix . 'soodpaz_payments',
            $wpdb->prefix . 'sp_payments',
            $wpdb->prefix . 'payments',
        ),
        'leads_tables'        => array(
            $wpdb->prefix . 'soodpaz_leads',
            $wpdb->prefix . 'sp_leads',
        ),
    );

    $now              = current_time( 'timestamp' );
    $this_month_start = date( 'Y-m-01 00:00:00', $now );
    $last_month_start = date( 'Y-m-01 00:00:00', strtotime( '-1 month', $now ) );
    $next_7_days      = $now + ( 7 * DAY_IN_SECONDS );

    // ۱. آمار کاربران از جدول استاندارد وردپرس
    $total_users = (int) $wpdb->get_var( "SELECT COUNT(ID) FROM {$wpdb->users}" );
    $users_this_month = (int) $wpdb->get_var(
        $wpdb->prepare( "SELECT COUNT(ID) FROM {$wpdb->users} WHERE user_registered >= %s", $this_month_start )
    );
    $users_last_month = (int) $wpdb->get_var(
        $wpdb->prepare(
            "SELECT COUNT(ID) FROM {$wpdb->users} WHERE user_registered >= %s AND user_registered < %s",
            $last_month_start,
            $this_month_start
        )
    );

    $user_growth = $users_last_month > 0
        ? round( ( ( $users_this_month - $users_last_month ) / $users_last_month ) * 100 )
        : ( $users_this_month > 0 ? 100 : 0 );

    // ۲. تفکیک اشتراک‌ها از متای کاربران
    $plans = array(
        'monthly'  => array( 'label' => 'اشتراک ماهانه', 'count' => 0, 'revenue' => 0 ),
        'yearly'   => array( 'label' => 'اشتراک سالانه', 'count' => 0, 'revenue' => 0 ),
        'founders' => array( 'label' => 'هم‌بنیان‌گذاران', 'count' => 0, 'revenue' => 0 ),
    );

    $expiring_soon = 0;
    $placeholders  = implode( ',', array_fill( 0, count( $config['plan_meta_keys'] ), '%s' ) );
    $meta_rows     = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key IN ($placeholders) AND meta_value != '' AND meta_value != 'free'",
            $config['plan_meta_keys']
        )
    );

    foreach ( $meta_rows as $row ) {
        $val = strtolower( trim( $row->meta_value ) );
        if ( strpos( $val, 'founder' ) !== false || strpos( $val, 'lifetime' ) !== false ) {
            $plans['founders']['count']++;
        } elseif ( strpos( $val, 'year' ) !== false || strpos( $val, 'annual' ) !== false || strpos( $val, '12' ) !== false ) {
            $plans['yearly']['count']++;
        } elseif ( $val !== 'none' && $val !== '0' ) {
            $plans['monthly']['count']++;
        }
    }

    // بررسی اشتراک‌های در آستانه انقضا (۷ روز آینده)
    $exp_placeholders = implode( ',', array_fill( 0, count( $config['expiry_meta_keys'] ), '%s' ) );
    $exp_rows         = $wpdb->get_col(
        $wpdb->prepare(
            "SELECT meta_value FROM {$wpdb->usermeta} WHERE meta_key IN ($exp_placeholders) AND meta_value != ''",
            $config['expiry_meta_keys']
        )
    );
    foreach ( $exp_rows as $exp_val ) {
        $ts = is_numeric( $exp_val ) ? (int) $exp_val : strtotime( $exp_val );
        if ( $ts && $ts >= $now && $ts <= $next_7_days ) {
            $expiring_soon++;
        }
    }

    // ۳. بررسی خودکار جدول پرداخت‌ها (در صورت وجود در دیتابیس)
    $active_payment_table = '';
    foreach ( $config['payment_tables'] as $tbl ) {
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tbl ) ) === $tbl ) {
            $active_payment_table = $tbl;
            break;
        }
    }

    $total_revenue      = 0;
    $revenue_this_month = 0;
    $revenue_last_month = 0;
    $subs_this_month    = 0;
    $recent_payments    = array();
    $monthly_paid_map   = array();

    if ( $active_payment_table ) {
        $cols = $wpdb->get_col( "DESC {$active_payment_table}", 0 );
        $amount_col = in_array( 'amount', $cols, true ) ? 'amount' : ( in_array( 'price', $cols, true ) ? 'price' : '' );
        $status_col = in_array( 'status', $cols, true ) ? 'status' : '';
        $date_col   = in_array( 'created_at', $cols, true ) ? 'created_at' : ( in_array( 'paid_at', $cols, true ) ? 'paid_at' : '' );
        $plan_col   = in_array( 'plan', $cols, true ) ? 'plan' : ( in_array( 'plan_type', $cols, true ) ? 'plan_type' : '' );

        $where_paid = $status_col ? "WHERE {$status_col} IN ('paid', 'completed', 'success', 'verified', '1')" : 'WHERE 1=1';

        if ( $amount_col ) {
            $total_revenue = (int) $wpdb->get_var( "SELECT COALESCE(SUM({$amount_col}), 0) FROM {$active_payment_table} {$where_paid}" );
            if ( $date_col ) {
                $revenue_this_month = (int) $wpdb->get_var(
                    $wpdb->prepare( "SELECT COALESCE(SUM({$amount_col}), 0) FROM {$active_payment_table} {$where_paid} AND {$date_col} >= %s", $this_month_start )
                );
                $revenue_last_month = (int) $wpdb->get_var(
                    $wpdb->prepare( "SELECT COALESCE(SUM({$amount_col}), 0) FROM {$active_payment_table} {$where_paid} AND {$date_col} >= %s AND {$date_col} < %s", $last_month_start, $this_month_start )
                );
                $subs_this_month = (int) $wpdb->get_var(
                    $wpdb->prepare( "SELECT COUNT(*) FROM {$active_payment_table} {$where_paid} AND {$date_col} >= %s", $this_month_start )
                );

                // گروهبندی ماهانه پرداخت‌ها برای نمودار
                $paid_chart_rows = $wpdb->get_results(
                    "SELECT DATE_FORMAT({$date_col}, '%Y-%m') AS ym, COUNT(*) AS cnt
                     FROM {$active_payment_table} {$where_paid}
                     GROUP BY ym ORDER BY ym DESC LIMIT 8"
                );
                foreach ( $paid_chart_rows as $p_row ) {
                    $monthly_paid_map[ $p_row->ym ] = (int) $p_row->cnt;
                }
            }
        }

        // اگر از متای کاربر پلنی خوانده نشده بود، از جدول پرداخت تفکیک کن
        $total_from_meta = $plans['monthly']['count'] + $plans['yearly']['count'] + $plans['founders']['count'];
        if ( $total_from_meta === 0 && $plan_col ) {
            $plan_Summary = $wpdb->get_results( "SELECT {$plan_col} AS p_type, COUNT(*) AS cnt FROM {$active_payment_table} {$where_paid} GROUP BY {$plan_col}" );
            foreach ( $plan_Summary as $ps ) {
                $p_name = strtolower( (string) $ps->p_type );
                if ( strpos( $p_name, 'founder' ) !== false ) {
                    $plans['founders']['count'] += (int) $ps->cnt;
                } elseif ( strpos( $p_name, 'year' ) !== false || strpos( $p_name, 'annual' ) !== false ) {
                    $plans['yearly']['count'] += (int) $ps->cnt;
                } else {
                    $plans['monthly']['count'] += (int) $ps->cnt;
                }
            }
        }

        // آخرین تراکنش‌ها
        $order_by        = $date_col ? "ORDER BY {$date_col} DESC" : 'ORDER BY id DESC';
        $recent_payments = $wpdb->get_results( "SELECT * FROM {$active_payment_table} {$order_by} LIMIT 10", ARRAY_A );
    }

    $total_subs = $plans['monthly']['count'] + $plans['yearly']['count'] + $plans['founders']['count'];
    $rev_growth = $revenue_last_month > 0
        ? round( ( ( $revenue_this_month - $revenue_last_month ) / $revenue_last_month ) * 100 )
        : ( $revenue_this_month > 0 ? 100 : 0 );

    $conversion_rate = $total_users > 0 ? round( ( $total_subs / $total_users ) * 100, 1 ) : 0;

    // ۴. آمار تکمیلی سودپَز (رسپی‌ها، لیدها، بلاگ)
    $saved_recipes = (int) $wpdb->get_var(
        "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key LIKE '%recipe%' OR meta_key LIKE '%calc%'"
    );
    $leads_count = 0;
    foreach ( $config['leads_tables'] as $ltbl ) {
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $ltbl ) ) === $ltbl ) {
            $leads_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$ltbl}" );
            break;
        }
    }
    $published_posts = (int) wp_count_posts( 'post' )->publish;

    // ۵. ساخت داده‌های نمودار ۸ ماه گذشته
    $user_chart_rows = $wpdb->get_results(
        "SELECT DATE_FORMAT(user_registered, '%Y-%m') AS ym, COUNT(ID) AS cnt
         FROM {$wpdb->users}
         GROUP BY ym ORDER BY ym DESC LIMIT 8"
    );
    $monthly_user_map = array();
    foreach ( $user_chart_rows as $u_row ) {
        $monthly_user_map[ $u_row->ym ] = (int) $u_row->cnt;
    }

    $chart_series = array();
    for ( $i = 7; $i >= 0; $i-- ) {
        $ts    = strtotime( "-{$i} months", strtotime( date( 'Y-m-01', $now ) ) );
        $ym    = date( 'Y-m', $ts );
        $label = wp_date( 'M', $ts );
        $u_cnt = isset( $monthly_user_map[ $ym ] ) ? $monthly_user_map[ $ym ] : 0;
        $p_cnt = isset( $monthly_paid_map[ $ym ] ) ? $monthly_paid_map[ $ym ] : 0;
        $chart_series[] = array(
            'ym'    => $ym,
            'label' => $label,
            'users' => $u_cnt,
            'subs'  => $p_cnt,
        );
    }

    // ۶. ترکیب لیست آخرین فعالیت‌ها (تراکنش‌ها + ثبت‌نام‌های اخیر)
    $activities = array();

    foreach ( $recent_payments as $pmt ) {
        $uid   = isset( $pmt['user_id'] ) ? (int) $pmt['user_id'] : 0;
        $u_obj = $uid ? get_userdata( $uid ) : null;
        $amt   = isset( $pmt['amount'] ) ? $pmt['amount'] : ( isset( $pmt['price'] ) ? $pmt['price'] : 0 );
        $st    = isset( $pmt['status'] ) ? strtolower( $pmt['status'] ) : 'completed';
        $dt    = isset( $pmt['created_at'] ) ? strtotime( $pmt['created_at'] ) : $now;
        $ref   = isset( $pmt['ref_id'] ) && $pmt['ref_id'] ? $pmt['ref_id'] : 'ORD-' . ( isset( $pmt['id'] ) ? $pmt['id'] : rand( 1000, 9999 ) );

        $activities[] = array(
            'id'       => $ref,
            'type'     => 'payment',
            'title'    => 'خرید اشتراک ' . ( isset( $pmt['plan'] ) ? $pmt['plan'] : '' ) . ( $u_obj ? ' — ' . $u_obj->display_name : '' ),
            'amount'   => number_format_i18n( (int) $amt ) . ' تومان',
            'status'   => in_array( $st, array( 'paid', 'completed', 'success', 'verified', '1' ), true ) ? 'تکمیل شده' : 'در انتظار',
            'is_ok'    => in_array( $st, array( 'paid', 'completed', 'success', 'verified', '1' ), true ),
            'date_raw' => $dt,
            'date_str' => wp_date( 'j F Y، H:i', $dt ),
        );
    }

    $recent_users = get_users( array(
        'orderby' => 'registered',
        'order'   => 'DESC',
        'number'  => 10,
    ) );

    foreach ( $recent_users as $ru ) {
        $reg_ts = strtotime( $ru->user_registered );
        $activities[] = array(
            'id'       => 'USR-' . $ru->ID,
            'type'     => 'register',
            'title'    => 'عضویت کاربر جدید: ' . $ru->display_name . ' (' . $ru->user_email . ')',
            'amount'   => 'رایگان',
            'status'   => 'عضو فعال',
            'is_ok'    => true,
            'date_raw' => $reg_ts,
            'date_str' => wp_date( 'j F Y، H:i', $reg_ts ),
        );
    }

    usort( $activities, function( $a, $b ) {
        return $b['date_raw'] <=> $a['date_raw'];
    } );
    $activities = array_slice( $activities, 0, 12 );

    $data = array(
        'total_users'        => $total_users,
        'users_this_month'   => $users_this_month,
        'user_growth'        => $user_growth,
        'total_subs'         => $total_subs,
        'subs_this_month'    => $subs_this_month,
        'plans'              => $plans,
        'total_revenue'      => $total_revenue,
        'revenue_this_month' => $revenue_this_month,
        'rev_growth'         => $rev_growth,
        'conversion_rate'    => $conversion_rate,
        'expiring_soon'      => $expiring_soon,
        'saved_recipes'      => $saved_recipes,
        'leads_count'        => $leads_count,
        'published_posts'    => $published_posts,
        'monthly_target'     => $config['monthly_target_subs'],
        'chart_series'       => $chart_series,
        'activities'         => $activities,
    );

    return apply_filters( 'soodpaz_overview_stats', $data );
}

/**
 * خروجی CSV از لیست کاربران و وضعیت اشتراک (مخصوص ادمین)
 */
add_action( 'admin_post_soodpaz_export_users_csv', function () {
    if ( ! is_user_logged_in() || ! current_user_can( 'manage_options' ) ) {
        wp_die( 'دسترسی غیرمجاز.' );
    }
    check_admin_referer( 'soodpaz_csv_export' );

    header( 'Content-Type: text/csv; charset=utf-8' );
    header( 'Content-Disposition: attachment; filename=soodpaz-users-' . date( 'Y-m-d' ) . '.csv' );

    $output = fopen( 'php://output', 'w' );
    fprintf( $output, chr( 0xEF ) . chr( 0xBB ) . chr( 0xBF ) ); // UTF-8 BOM برای باز شدن صحیح فارسی در اکسل
    fputcsv( $output, array( 'ID', 'نام نمایشی', 'ایمیل', 'تاریخ عضویت', 'نوع اشتراک' ) );

    $users = get_users( array( 'orderby' => 'ID', 'order' => 'DESC' ) );
    foreach ( $users as $u ) {
        $plan = get_user_meta( $u->ID, 'soodpaz_plan', true );
        if ( ! $plan ) {
            $plan = get_user_meta( $u->ID, 'sp_plan', true ) ?: 'free';
        }
        fputcsv( $output, array( $u->ID, $u->display_name, $u->user_email, $u->user_registered, $plan ) );
    }
    fclose( $output );
    exit;
} );

/**
 * رندر رابط کاربری داشبورد (فقط برای مدیر کل سایت)
 */
function soodpaz_render_admin_overview() {
    if ( ! is_user_logged_in() || ! current_user_can( 'manage_options' ) ) {
        return '';
    }

    $stats        = soodpaz_get_admin_overview_data();
    $current_user = wp_get_current_user();
    $export_url   = wp_nonce_url( admin_url( 'admin-post.php?action=soodpaz_export_users_csv' ), 'soodpaz_csv_export' );

    $target_base = max( 1, $stats['monthly_target'] );
    $goal_count  = $stats['subs_this_month'] > 0 ? $stats['subs_this_month'] : $stats['total_subs'];
    $goal_pct    = min( 100, round( ( $goal_count / $target_base ) * 100 ) );

    $max_chart_val = 1;
    foreach ( $stats['chart_series'] as $pt ) {
        $sum = $pt['users'] + $pt['subs'];
        if ( $sum > $max_chart_val ) {
            $max_chart_val = $sum;
        }
    }

    ob_start();
    ?>
    <style>
        .sp-kova-wrap {
            --sp-bg: #F4F3EF;
            --sp-card: #FFFFFF;
            --sp-subtle: #F7F7F5;
            --sp-ink: #18181B;
            --sp-muted: #71717A;
            --sp-orange: #EB5A28;
            --sp-orange-light: #F4784D;
            --sp-green-bg: #DCFCE7;
            --sp-green-ink: #15803D;
            --sp-border: #E4E4E7;
            direction: rtl;
            text-align: right;
            background: var(--sp-bg);
            border-radius: 26px;
            padding: 28px;
            font-family: 'Vazirmatn', 'Estedad', Tahoma, sans-serif;
            color: var(--sp-ink);
            box-sizing: border-box;
            margin: 16px 0;
        }
        .sp-kova-wrap * { box-sizing: border-box; }
        .sp-kova-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
            flex-wrap: wrap;
            gap: 16px;
            margin-bottom: 24px;
        }
        .sp-kova-title {
            font-size: 26px;
            font-weight: 800;
            margin: 0 0 6px 0;
            color: var(--sp-ink);
            letter-spacing: -0.3px;
        }
        .sp-kova-sub {
            font-size: 13.5px;
            color: var(--sp-muted);
            margin: 0;
        }
        .sp-admin-badge {
            background: var(--sp-ink);
            color: #fff;
            padding: 7px 14px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .sp-admin-badge span {
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background: var(--sp-orange);
            display: inline-block;
        }

        /* شبکه ۳ ستونه اصلی */
        .sp-kova-grid {
            display: grid;
            grid-template-columns: 1.15fr 1fr 1.15fr;
            gap: 18px;
            margin-bottom: 18px;
        }
        .sp-card {
            background: var(--sp-card);
            border-radius: 22px;
            padding: 22px;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.025);
        }
        .sp-card-label {
            font-size: 13px;
            color: var(--sp-muted);
            font-weight: 500;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .sp-hero-num {
            font-size: 32px;
            font-weight: 800;
            margin: 10px 0 8px;
            line-height: 1.15;
            color: var(--sp-ink);
        }
        .sp-hero-num small {
            font-size: 14px;
            font-weight: 500;
            color: var(--sp-muted);
        }
        .sp-growth-pill {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            background: var(--sp-green-bg);
            color: var(--sp-green-ink);
            font-size: 12px;
            font-weight: 700;
            padding: 3px 9px;
            border-radius: 999px;
        }
        .sp-actions-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 10px;
            margin: 18px 0;
        }
        .sp-btn {
            display: inline-flex;
            justify-content: center;
            align-items: center;
            gap: 6px;
            padding: 11px 14px;
            border-radius: 999px;
            font-size: 12.5px;
            font-weight: 700;
            text-decoration: none !important;
            cursor: pointer;
            border: none;
            transition: transform 0.15s ease, opacity 0.15s ease;
        }
        .sp-btn:hover { transform: translateY(-1px); opacity: 0.92; }
        .sp-btn-dark { background: var(--sp-ink); color: #fff !important; }
        .sp-btn-light { background: var(--sp-subtle); color: var(--sp-ink) !important; border: 1px solid var(--sp-border); }

        /* باکس تفکیک پلن‌ها */
        .sp-plans-box {
            background: var(--sp-subtle);
            border-radius: 16px;
            padding: 14px;
        }
        .sp-plans-box-head {
            font-size: 12px;
            font-weight: 700;
            color: var(--sp-ink);
            margin-bottom: 10px;
            display: flex;
            justify-content: space-between;
        }
        .sp-plans-mini-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 8px;
        }
        .sp-plan-mini {
            background: #fff;
            border-radius: 12px;
            padding: 10px;
            border: 1px solid rgba(0,0,0,0.04);
        }
        .sp-plan-mini-title {
            font-size: 11px;
            color: var(--sp-muted);
            margin-bottom: 4px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .sp-plan-mini-val {
            font-size: 17px;
            font-weight: 800;
            color: var(--sp-ink);
        }
        .sp-plan-mini-status {
            font-size: 10.5px;
            color: var(--sp-green-ink);
            margin-top: 3px;
            font-weight: 600;
        }

        /* شبکه ۴تایی وسط */
        .sp-bento-mid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            grid-template-rows: 1fr 1fr;
            gap: 12px;
            background: var(--sp-card);
            padding: 14px;
            border-radius: 22px;
        }
        .sp-kpi-tile {
            background: var(--sp-subtle);
            border-radius: 18px;
            padding: 18px;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            min-height: 148px;
        }
        .sp-kpi-tile.is-accent {
            background: var(--sp-orange);
            color: #fff;
        }
        .sp-kpi-tile.is-accent .sp-card-label { color: rgba(255,255,255,0.88); }
        .sp-kpi-tile.is-accent .sp-kpi-num { color: #fff; }
        .sp-kpi-icon {
            width: 30px;
            height: 30px;
            border-radius: 9px;
            background: rgba(255,255,255,0.22);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 14px;
        }
        .sp-kpi-tile:not(.is-accent) .sp-kpi-icon {
            background: #fff;
            border: 1px solid var(--sp-border);
        }
        .sp-kpi-num {
            font-size: 27px;
            font-weight: 800;
            color: var(--sp-ink);
            margin: 14px 0 6px;
            line-height: 1.1;
        }
        .sp-kpi-foot {
            font-size: 11.5px;
            color: var(--sp-muted);
            display: flex;
            align-items: center;
            gap: 5px;
        }
        .sp-kpi-tile.is-accent .sp-kpi-foot {
            color: #fff;
            background: rgba(255,255,255,0.18);
            padding: 3px 9px;
            border-radius: 999px;
            width: fit-content;
        }

        /* نمودار میله‌ای کپسولی هاشوردار */
        .sp-chart-box {
            background: var(--sp-subtle);
            border-radius: 16px;
            padding: 16px;
            margin-top: 14px;
        }
        .sp-chart-head {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 16px;
            font-size: 12px;
        }
        .sp-legend {
            display: flex;
            gap: 12px;
            font-size: 11.5px;
            color: var(--sp-muted);
        }
        .sp-legend i {
            display: inline-block;
            width: 9px;
            height: 9px;
            border-radius: 50%;
            margin-left: 4px;
        }
        .sp-bars-wrap {
            display: grid;
            grid-template-columns: repeat(8, 1fr);
            gap: 10px;
            align-items: end;
            height: 185px;
            padding-top: 16px;
        }
        .sp-bar-col {
            display: flex;
            flex-direction: column;
            align-items: center;
            height: 100%;
            justify-content: flex-end;
            position: relative;
        }
        .sp-bar-stack {
            width: 100%;
            max-width: 28px;
            display: flex;
            flex-direction: column;
            gap: 4px;
            justify-content: flex-end;
            height: 145px;
        }
        .sp-bar-top {
            width: 100%;
            border-radius: 8px;
            background: repeating-linear-gradient(
                -45deg,
                var(--sp-orange),
                var(--sp-orange) 5px,
                var(--sp-orange-light) 5px,
                var(--sp-orange-light) 10px
            );
            min-height: 8px;
            transition: height 0.3s ease;
        }
        .sp-bar-bottom {
            width: 100%;
            border-radius: 8px;
            background: var(--sp-ink);
            min-height: 10px;
            transition: height 0.3s ease;
        }
        .sp-bar-lbl {
            font-size: 11px;
            color: var(--sp-muted);
            margin-top: 8px;
            font-weight: 500;
        }
        .sp-bar-col:hover .sp-bar-tip { opacity: 1; transform: translateY(-4px); }
        .sp-bar-tip {
            position: absolute;
            top: -10px;
            background: var(--sp-ink);
            color: #fff;
            font-size: 10.5px;
            padding: 4px 8px;
            border-radius: 7px;
            white-space: nowrap;
            opacity: 0;
            pointer-events: none;
            transition: all 0.15s ease;
            z-index: 5;
        }

        /* ردیف پایین: هدف ماهانه + جدول فعالیت‌ها */
        .sp-kova-bottom {
            display: grid;
            grid-template-columns: 0.9fr 2.1fr;
            gap: 18px;
        }
        .sp-goal-track {
            height: 16px;
            border-radius: 999px;
            background: repeating-linear-gradient(
                -45deg,
                #E4E4E7,
                #E4E4E7 6px,
                #F4F4F5 6px,
                #F4F4F5 12px
            );
            overflow: hidden;
            margin: 16px 0 12px;
        }
        .sp-goal-fill {
            height: 100%;
            border-radius: 999px;
            background: repeating-linear-gradient(
                -45deg,
                var(--sp-orange),
                var(--sp-orange) 6px,
                var(--sp-orange-light) 6px,
                var(--sp-orange-light) 12px
            );
        }
        .sp-goal-meta {
            display: flex;
            justify-content: space-between;
            font-size: 12.5px;
            font-weight: 700;
        }
        .sp-product-pills {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 8px;
            margin-top: 20px;
            padding-top: 16px;
            border-top: 1px solid var(--sp-border);
        }
        .sp-prod-stat {
            background: var(--sp-subtle);
            padding: 10px;
            border-radius: 12px;
            text-align: center;
        }
        .sp-prod-stat strong {
            display: block;
            font-size: 16px;
            font-weight: 800;
            color: var(--sp-ink);
        }
        .sp-prod-stat span {
            font-size: 11px;
            color: var(--sp-muted);
        }

        /* جدول فعالیت‌های اخیر */
        .sp-table-head {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 14px;
        }
        .sp-table-controls {
            display: flex;
            gap: 8px;
        }
        .sp-input, .sp-select {
            background: var(--sp-subtle);
            border: 1px solid var(--sp-border);
            border-radius: 999px;
            padding: 7px 14px;
            font-size: 12.5px;
            font-family: inherit;
            color: var(--sp-ink);
            outline: none;
        }
        .sp-table-wrap { overflow-x: auto; }
        .sp-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13px;
        }
        .sp-table th {
            text-align: right;
            color: var(--sp-muted);
            font-weight: 600;
            font-size: 12px;
            padding: 10px 12px;
            background: var(--sp-subtle);
        }
        .sp-table th:first-child { border-radius: 0 10px 10px 0; }
        .sp-table th:last-child { border-radius: 10px 0 0 10px; }
        .sp-table td {
            padding: 12px;
            border-bottom: 1px solid #F4F4F5;
            vertical-align: middle;
        }
        .sp-status-dot {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            font-weight: 700;
            font-size: 12px;
            color: var(--sp-green-ink);
        }
        .sp-status-dot::before {
            content: '';
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: var(--sp-green-ink);
        }
        .sp-status-dot.is-pending { color: #B45309; }
        .sp-status-dot.is-pending::before { background: #F59E0B; }

        @media (max-width: 1100px) {
            .sp-kova-grid { grid-template-columns: 1fr; }
            .sp-kova-bottom { grid-template-columns: 1fr; }
        }
    </style>

    <div class="sp-kova-wrap">
        <!-- هدر خوش‌آمدگویی -->
        <div class="sp-kova-header">
            <div>
                <h2 class="sp-kova-title">سلام <?php echo esc_html( $current_user->display_name ); ?>، نمای کلی سودپَز</h2>
                <p class="sp-kova-sub">گزارش لحظه‌ای وضعیت کاربران، تفکیک اشتراک‌ها، جریان درآمد و تعامل با ابزارهای سایت</p>
            </div>
            <div class="sp-admin-badge">
                <span></span> پنل محرمانه مدیریت
            </div>
        </div>

        <!-- ردیف اول: ۳ بلوک اصلی -->
        <div class="sp-kova-grid">

            <!-- ستون اول: درآمد کل + تفکیک اشتراک‌ها -->
            <div class="sp-card">
                <div class="sp-card-label">
                    <span>مجموع درآمد اشتراک‌ها</span>
                    <span style="background:var(--sp-subtle);padding:3px 10px;border-radius:999px;font-size:11px;">تومان</span>
                </div>
                <div class="sp-hero-num">
                    <?php echo esc_html( soodpaz_fa_digits( number_format_i18n( $stats['total_revenue'] ) ) ); ?>
                    <small>تومان</small>
                </div>
                <div>
                    <span class="sp-growth-pill">
                        <?php echo ( $stats['rev_growth'] >= 0 ? '↑ ' : '↓ ' ) . esc_html( soodpaz_fa_digits( abs( $stats['rev_growth'] ) ) ) . '٪'; ?>
                    </span>
                    <span style="font-size:12px;color:var(--sp-muted);margin-right:6px;">نسبت به ماه گذشته</span>
                </div>

                <div class="sp-actions-row">
                    <a href="<?php echo esc_url( $export_url ); ?>" class="sp-btn sp-btn-dark">⬇ خروجی اکسل کاربران</a>
                    <button type="button" onclick="window.location.reload();" class="sp-btn sp-btn-light">↻ بروزرسانی زنده</button>
                </div>

                <div class="sp-plans-box">
                    <div class="sp-plans-box-head">
                        <span>اشتراک‌ها به تفکیک نوع</span>
                        <span style="color:var(--sp-muted);">مجموع: <?php echo esc_html( soodpaz_fa_digits( $stats['total_subs'] ) ); ?></span>
                    </div>
                    <div class="sp-plans-mini-grid">
                        <?php foreach ( $stats['plans'] as $plan_item ) : ?>
                            <div class="sp-plan-mini">
                                <div class="sp-plan-mini-title"><?php echo esc_html( $plan_item['label'] ); ?></div>
                                <div class="sp-plan-mini-val"><?php echo esc_html( soodpaz_fa_digits( $plan_item['count'] ) ); ?></div>
                                <div class="sp-plan-mini-status">فعال</div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <!-- ستون دوم: شبکه ۴تایی شاخص‌ها -->
            <div class="sp-bento-mid">
                <!-- کارت نارنجی شاخص -->
                <div class="sp-kpi-tile is-accent">
                    <div class="sp-card-label">
                        <span>کل اشتراک‌های فعال</span>
                        <span class="sp-kpi-icon">★</span>
                    </div>
                    <div>
                        <div class="sp-kpi-num"><?php echo esc_html( soodpaz_fa_digits( number_format_i18n( $stats['total_subs'] ) ) ); ?></div>
                        <div class="sp-kpi-foot">
                            +<?php echo esc_html( soodpaz_fa_digits( $stats['subs_this_month'] ) ); ?> خرید در این ماه
                        </div>
                    </div>
                </div>

                <!-- کل کاربران -->
                <div class="sp-kpi-tile">
                    <div class="sp-card-label">
                        <span>کل کاربران سایت</span>
                        <span class="sp-kpi-icon">👥</span>
                    </div>
                    <div>
                        <div class="sp-kpi-num"><?php echo esc_html( soodpaz_fa_digits( number_format_i18n( $stats['total_users'] ) ) ); ?></div>
                        <div class="sp-kpi-foot">
                            <strong style="color:var(--sp-green-ink);">+<?php echo esc_html( soodpaz_fa_digits( $stats['users_this_month'] ) ); ?></strong> عضو جدید این ماه
                        </div>
                    </div>
                </div>

                <!-- نرخ تبدیل -->
                <div class="sp-kpi-tile">
                    <div class="sp-card-label">
                        <span>نرخ تبدیل به اشتراک</span>
                        <span class="sp-kpi-icon">⚡</span>
                    </div>
                    <div>
                        <div class="sp-kpi-num"><?php echo esc_html( soodpaz_fa_digits( $stats['conversion_rate'] ) ); ?>٪</div>
                        <div class="sp-kpi-foot">از عضو رایگان به خریدار</div>
                    </div>
                </div>

                <!-- تمدید و انقضا -->
                <div class="sp-kpi-tile">
                    <div class="sp-card-label">
                        <span>در آستانه انقضا</span>
                        <span class="sp-kpi-icon">⏳</span>
                    </div>
                    <div>
                        <div class="sp-kpi-num"><?php echo esc_html( soodpaz_fa_digits( $stats['expiring_soon'] ) ); ?></div>
                        <div class="sp-kpi-foot">نیازمند تمدید در ۷ روز آینده</div>
                    </div>
                </div>
            </div>

            <!-- ستون سوم: نمودار اینفوگرافیک ماهانه -->
            <div class="sp-card">
                <div class="sp-card-label">
                    <span style="font-size:15px;font-weight:800;color:var(--sp-ink);">روند رشد ماهانه</span>
                </div>
                <p style="font-size:12px;color:var(--sp-muted);margin:4px 0 0;">مقایسه جذب کاربر و فروش اشتراک در ۸ ماه اخیر</p>

                <div class="sp-chart-box">
                    <div class="sp-chart-head">
                        <strong style="font-size:12px;">کاربر و اشتراک</strong>
                        <div class="sp-legend">
                            <span><i style="background:var(--sp-orange);"></i>اشتراک</span>
                            <span><i style="background:var(--sp-ink);"></i>کاربران</span>
                        </div>
                    </div>

                    <div class="sp-bars-wrap">
                        <?php foreach ( $stats['chart_series'] as $bar ) :
                            $u_h = max( 12, round( ( $bar['users'] / $max_chart_val ) * 95 ) );
                            $s_h = $bar['subs'] > 0 ? max( 14, round( ( $bar['subs'] / $max_chart_val ) * 95 ) ) : 8;
                        ?>
                            <div class="sp-bar-col">
                                <div class="sp-bar-tip">
                                    <?php echo esc_html( soodpaz_fa_digits( $bar['users'] ) ); ?> کاربر | <?php echo esc_html( soodpaz_fa_digits( $bar['subs'] ) ); ?> اشتراک
                                </div>
                                <div class="sp-bar-stack">
                                    <div class="sp-bar-top" style="height: <?php echo esc_attr( $s_h ); ?>px;"></div>
                                    <div class="sp-bar-bottom" style="height: <?php echo esc_attr( $u_h ); ?>px;"></div>
                                </div>
                                <span class="sp-bar-lbl"><?php echo esc_html( $bar['label'] ); ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- ردیف دوم: هدف ماهانه + جدول فعالیت‌های اخیر -->
        <div class="sp-kova-bottom">

            <!-- کارت هدف ماهانه و ابزارهای سودپَز -->
            <div class="sp-card">
                <div class="sp-card-label">
                    <span style="font-size:15px;font-weight:800;color:var(--sp-ink);">هدف فروش اشتراک ماهانه</span>
                    <span style="font-weight:700;color:var(--sp-orange);"><?php echo esc_html( soodpaz_fa_digits( $goal_pct ) ); ?>٪</span>
                </div>

                <div class="sp-goal-track">
                    <div class="sp-goal-fill" style="width: <?php echo esc_attr( max( 6, $goal_pct ) ); ?>%;"></div>
                </div>

                <div class="sp-goal-meta">
                    <span><?php echo esc_html( soodpaz_fa_digits( $goal_count ) ); ?> محقق‌شده</span>
                    <span style="color:var(--sp-muted);">هدف: <?php echo esc_html( soodpaz_fa_digits( $stats['monthly_target'] ) ); ?> اشتراک</span>
                </div>

                <div class="sp-product-pills">
                    <div class="sp-prod-stat">
                        <strong><?php echo esc_html( soodpaz_fa_digits( $stats['saved_recipes'] ) ); ?></strong>
                        <span>محاسبه و رسپی</span>
                    </div>
                    <div class="sp-prod-stat">
                        <strong><?php echo esc_html( soodpaz_fa_digits( $stats['leads_count'] ) ); ?></strong>
                        <span>لیدهای جذب‌شده</span>
                    </div>
                    <div class="sp-prod-stat">
                        <strong><?php echo esc_html( soodpaz_fa_digits( $stats['published_posts'] ) ); ?></strong>
                        <span>مقالات بلاگ</span>
                    </div>
                </div>
            </div>

            <!-- جدول آخرین تراکنش‌ها و ثبت‌نام‌ها -->
            <div class="sp-card">
                <div class="sp-table-head">
                    <strong style="font-size:16px;">آخرین فعالیت‌ها و خریدها</strong>
                    <div class="sp-table-controls">
                        <input type="text" id="spActivitySearch" class="sp-input" placeholder="جستجوی نام، ایمیل یا کد...">
                        <select id="spActivityFilter" class="sp-select">
                            <option value="all">همه رویدادها</option>
                            <option value="payment">فقط خرید اشتراک</option>
                            <option value="register">فقط عضویت جدید</option>
                        </select>
                    </div>
                </div>

                <div class="sp-table-wrap">
                    <table class="sp-table" id="spActivityTable">
                        <thead>
                            <tr>
                                <th>شناسه</th>
                                <th>شرح فعالیت</th>
                                <th>مبلغ / پلن</th>
                                <th>وضعیت</th>
                                <th>تاریخ</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ( empty( $stats['activities'] ) ) : ?>
                                <tr><td colspan="5" style="text-align:center;color:var(--sp-muted);">هنوز فعالیتی ثبت نشده است.</td></tr>
                            <?php else : ?>
                                <?php foreach ( $stats['activities'] as $act ) : ?>
                                    <tr data-type="<?php echo esc_attr( $act['type'] ); ?>">
                                        <td style="font-weight:700;font-family:monospace;"><?php echo esc_html( $act['id'] ); ?></td>
                                        <td><?php echo esc_html( $act['title'] ); ?></td>
                                        <td style="font-weight:700;"><?php echo esc_html( soodpaz_fa_digits( $act['amount'] ) ); ?></td>
                                        <td>
                                            <span class="sp-status-dot <?php echo $act['is_ok'] ? '' : 'is-pending'; ?>">
                                                <?php echo esc_html( $act['status'] ); ?>
                                            </span>
                                        </td>
                                        <td style="color:var(--sp-muted);font-size:12px;"><?php echo esc_html( soodpaz_fa_digits( $act['date_str'] ) ); ?></td>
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
        var searchInput = document.getElementById('spActivitySearch');
        var filterSelect = document.getElementById('spActivityFilter');
        var table = document.getElementById('spActivityTable');
        if (!searchInput || !filterSelect || !table) return;

        function filterRows() {
            var q = searchInput.value.toLowerCase().trim();
            var type = filterSelect.value;
            var rows = table.querySelectorAll('tbody tr[data-type]');
            rows.forEach(function(row) {
                var rowType = row.getAttribute('data-type');
                var text = row.textContent.toLowerCase();
                var matchType = (type === 'all' || rowType === type);
                var matchText = (!q || text.indexOf(q) !== -1);
                row.style.display = (matchType && matchText) ? '' : 'none';
            });
        }
        searchInput.addEventListener('input', filterRows);
        filterSelect.addEventListener('change', filterRows);
    })();
    </script>
    <?php
    return ob_get_clean();
}

/**
 * شورت‌کد جهت استفاده در برگه‌ها یا تب‌های دلخواه: [soodpaz_admin_overview]
 */
add_shortcode( 'soodpaz_admin_overview', 'soodpaz_render_admin_overview' );

/**
 * افزودن منوی اختصاصی در پیشخوان وردپرس (/wp-admin) فقط برای مدیر کل
 */
add_action( 'admin_menu', function () {
    add_menu_page(
        'نمای کلی سودپَز',
        'نمای کلی سودپَز',
        'manage_options',
        'soodpaz-overview',
        function () {
            echo '<div class="wrap">' . soodpaz_render_admin_overview() . '</div>';
        },
        'dashicons-chart-bar',
        2
    );
} );
