<?php
/**
 * پرداخت کارت‌به‌کارت تا وقتی درگاه آنلاین وصل شود.
 * کاربر در میز کار شماره کارت را می‌بیند، واریز می‌کند و رسیدش را می‌فرستد؛
 * مدیر در پیشخوان تأیید می‌کند و پرو همان لحظه فعال می‌شود.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** پلن‌های خریدنی: کلید => [اسم، روز، کلید قیمت در تنظیمات، توضیح]. */
function sp_is_founder( $uid = 0 ) {
	$uid = $uid ? $uid : get_current_user_id();
	return $uid && get_user_meta( $uid, 'sp_founder', true );
}

/**
 * One-time approved pricing change. Keep the existing settings record and
 * historical price snapshot; never overwrite later admin edits.
 */
function sp_apply_subscription_price_revision() {
	sp_apply_subscription_prices_once( 'sp_subscription_prices_20261225',
		array( 'price_year' => 690000, 'price_month' => 99000, 'price_founder' => 390000 ),
		array( 'price_year' => 1990000, 'price_month' => 199000, 'price_founder' => 999000 ) );
}
function sp_apply_subscription_price_revision_20270101() {
	sp_apply_subscription_prices_once( 'sp_subscription_prices_20270101',
		array( 'price_year' => 1990000, 'price_month' => 199000, 'price_founder' => 999000 ),
		array( 'price_year' => 4990000, 'price_month' => 599000, 'price_founder' => 2990000 ) );
}
function sp_apply_subscription_prices_once( $key, $previous, $next ) {
	$state = get_option( $key, array() );
	if ( ! empty( $state['done'] ) ) { return; }
	if ( empty( $state['before'] ) ) {
		$raw = (array) get_option( 'sp_settings', array() );
		$state = array( 'at' => time(), 'before' => array(
			'price_year' => (int) ( $raw['price_year'] ?? $previous['price_year'] ),
			'price_month' => (int) ( $raw['price_month'] ?? $previous['price_month'] ),
			'price_founder' => (int) ( $raw['price_founder'] ?? $previous['price_founder'] ),
		), 'done' => false );
		if ( ! add_option( $key, $state, '', false ) ) {
			$state = get_option( $key, array() );
			if ( empty( $state['before'] ) || ! empty( $state['done'] ) ) { return; }
		}
	}
	update_option( 'sp_settings', array_replace( (array) get_option( 'sp_settings', array() ), $next ) );
	$saved = (array) get_option( 'sp_settings', array() );
	foreach ( $next as $k => $v ) { if ( (int) ( $saved[ $k ] ?? 0 ) !== $v ) { return; } }
	$state['done'] = true;
	update_option( $key, $state, false );
}
add_action( 'init', 'sp_apply_subscription_price_revision', 1 );
add_action( 'init', 'sp_apply_subscription_price_revision_20270101', 2 );

/** Each founder retains the price locked at enrollment, including legacy members. */
function sp_founder_price( $uid = null ) {
	$uid = null === $uid ? get_current_user_id() : (int) $uid;
	$s = sp_settings();
	if ( ! $uid || ! sp_is_founder( $uid ) ) { return (int) $s['price_founder']; }
	$locked = (int) get_user_meta( $uid, 'sp_founder_locked_price', true );
	if ( $locked > 0 ) { return $locked; }
	$revision = get_option( 'sp_subscription_prices_20261225', array() );
	return (int) ( $revision['before']['price_founder'] ?? $s['price_founder'] );
}
function sp_mark_founder( $uid, $price = null ) {
	if ( ! get_user_meta( $uid, 'sp_founder_locked_price', true ) ) {
		$locked = sp_is_founder( $uid ) ? sp_founder_price( $uid ) : ( $price ?? sp_founder_price( 0 ) );
		if ( $locked > 0 ) { add_user_meta( $uid, 'sp_founder_locked_price', (int) $locked, true ); }
	}
	if ( ! sp_is_founder( $uid ) ) { update_user_meta( $uid, 'sp_founder', current_time( 'Y-m-d' ) ); }
}
function sp_pay_year_savings( $s = null ) {
	$s = $s ?? sp_settings();
	return max( 0, (int) $s['price_month'] * 12 - (int) $s['price_year'] );
}
function sp_pay_discount_percent( $baseline, $price ) {
	return $baseline > 0 ? max( 0, (int) round( 100 * ( $baseline - $price ) / $baseline ) ) : 0;
}
function sp_pay_year_discount( $s = null ) {
	$s = $s ?? sp_settings();
	return sp_pay_discount_percent( (int) $s['price_month'] * 12, (int) $s['price_year'] );
}
function sp_pay_year_note( $s = null ) {
	$s = $s ?? sp_settings();
	$save = sp_pay_year_savings( $s );
	return 'معادل ماهانه حدود ' . sp_fa( round( (int) $s['price_year'] / 12 / 1000 ) * 1000 ) . ' تومان' .
		( $save > 0 ? '؛ ' . sp_fa( $save ) . ' تومان کمتر از ۱۲ پرداخت ماهانه (حدود ' . sp_fa( sp_pay_year_discount( $s ) ) . '٪ صرفه‌جویی).' : '؛ پرداخت یکجا برای یک سال.' );
}
function sp_pay_founder_savings( $uid = null ) {
	return sp_pay_discount_percent( (int) sp_settings()['price_year'], sp_founder_price( $uid ) );
}
function sp_pay_founder_year_savings( $uid = null ) {
	return max( 0, (int) sp_settings()['price_year'] - sp_founder_price( $uid ) );
}
function sp_pay_founder_month_discount( $uid = null ) {
	return sp_pay_discount_percent( (int) sp_settings()['price_month'] * 12, sp_founder_price( $uid ) );
}
function sp_pay_founder_note( $uid = null ) {
	$save = sp_pay_founder_year_savings( $uid );
	$month_discount = sp_pay_founder_month_discount( $uid );
	return ( $save > 0 ? sp_fa( $save ) . ' تومان کمتر از سالانه. ' : '' ) .
		( $month_discount > 0 ? 'حدود ' . sp_fa( $month_discount ) . '٪ کمتر از ۱۲ پرداخت ماهانه. ' : '' );
}
function sp_pay_plans( $uid = null ) {
	$uid = null === $uid ? get_current_user_id() : (int) $uid;
	$s = sp_settings();
	$fdr = $uid && sp_is_founder( $uid );
	return array(
		'founder' => array(
			'name'  => $fdr ? 'تمدید پرو ویژه (یک‌ساله)' : 'پرو ویژه (یک‌ساله)',
			'days'  => 365,
			'price' => sp_founder_price( $uid ),
			'note'  => sp_pay_founder_note( $uid ) .
				( $fdr ? 'قیمت تمدید قبلی تو قفل شده.' : 'یک سال اشتراک پرو با قیمت اختصاصی و ثابت برای ۵۰ عضو اول؛ تا هر وقت تمدید کنی همین قیمت می‌مونه.' ),
		),
		'year' => array( 'name' => 'پرو، یک‌ساله', 'days' => 365, 'price' => (int) $s['price_year'], 'note' => sp_pay_year_note( $s ) ),
		'month' => array( 'name' => 'پرو، یک‌ماهه', 'days' => 30, 'price' => (int) $s['price_month'], 'note' => 'برای امتحان کردن؛ هر وقت خواستی قطعش کن.' ),
	);
}
function sp_pay_plan( $key, $uid = null ) {
	$p = sp_pay_plans( $uid );
	return $p[ $key ] ?? $p['year'];
}

/** Historical receipts retain their quote; do not compare old receipts to today's price. */
function sp_payment_expected_amount( $id ) {
	$quoted = (int) get_post_meta( $id, 'sp_expected_amount', true );
	if ( $quoted > 0 ) { return $quoted; }
	$key = (string) get_post_meta( $id, 'sp_plan', true );
	$actual = (int) get_post_meta( $id, 'sp_amount', true );
	if ( 'ok' === sp_pay_status( $id ) && $actual > 0 ) { return $actual; }
	$p = get_post( $id );
	$date = $p ? (int) get_post_time( 'U', true, $p ) : 0;
	foreach ( array( 'sp_subscription_prices_20261225', 'sp_subscription_prices_20270101' ) as $revision_key ) {
		$revision = get_option( $revision_key, array() );
		if ( $date > 0 && $date < (int) ( $revision['at'] ?? 0 ) ) {
			$old = (int) ( $revision['before']['price_' . $key] ?? 0 );
			if ( $old > 0 ) { return $old; }
		}
	}
	return (int) sp_pay_plan( $key, $p ? (int) $p->post_author : 0 )['price'];
}

/* ---------- نوع محتوای «پرداخت» ---------- */
add_action( 'init', function () {
	register_post_type( 'sp_pay', array(
		'labels'          => array( 'name' => 'پرداخت‌ها', 'singular_name' => 'پرداخت' ),
		'public'          => false,
		'show_ui'         => false,
		'supports'        => array( 'title', 'author' ),
		'capability_type' => 'post',
	) );
} );

/** پرداخت‌های یک کاربر. */
function sp_user_pays( $uid ) {
	return get_posts( array(
		'post_type'   => 'sp_pay',
		'author'      => $uid,
		'numberposts' => 20,
		'post_status' => array( 'private', 'publish', 'draft', 'pending' ),
	) );
}

function sp_pay_status( $id ) {
	$s = get_post_meta( $id, 'sp_status', true );
	return $s ? $s : 'pending';
}

function sp_pay_status_label( $s ) {
	$m = array( 'pending' => 'در انتظار تأیید', 'ok' => 'تأیید شد', 'no' => 'تأیید نشد' );
	return $m[ $s ] ?? $s;
}

/** آیا کاربر رسید در انتظار تأیید دارد؟ */
function sp_has_pending_pay( $uid ) {
	foreach ( sp_user_pays( $uid ) as $p ) {
		if ( 'pending' === sp_pay_status( $p->ID ) ) {
			return $p;
		}
	}
	return null;
}

/* ---------- فرستادن رسید ---------- */
add_action( 'admin_post_sp_pay_submit', 'sp_pay_submit' );
function sp_pay_submit() {
	if ( ! is_user_logged_in() ) {
		wp_safe_redirect( sp_url( 'login' ) );
		exit;
	}
	check_admin_referer( 'sp_pay_submit' );
	$uid  = get_current_user_id();
	$back = sp_dash_url();
	$key  = sanitize_key( wp_unslash( $_POST['plan'] ?? 'year' ) );
	$plan = sp_pay_plan( $key, $uid );
	$ref  = sanitize_text_field( sp_en_digits( wp_unslash( $_POST['ref'] ?? '' ) ) );
	$amt  = (int) preg_replace( '/[^0-9]/', '', sp_en_digits( wp_unslash( $_POST['amount'] ?? '' ) ) );

	$fail = function ( $why ) use ( $back ) {
		wp_safe_redirect( add_query_arg( 'payerr', rawurlencode( $why ), $back ) . '#pay' );
		exit;
	};
	if ( $amt < 1000 ) {
		$fail( 'مبلغ واریزی رو درست بنویس.' );
	}
	if ( mb_strlen( $ref ) < 4 ) {
		$fail( 'شماره پیگیری یا ۴ رقم آخر کارتت رو بنویس.' );
	}

	// فایل رسید: عکس یا PDF، حداکثر ۵ مگابایت، با اسم تصادفی تا لینکش حدس‌زدنی نباشد.
	$file = $_FILES['receipt'] ?? null;
	if ( empty( $file['name'] ) || ! empty( $file['error'] ) ) {
		$fail( 'عکس رسید رو هم بفرست.' );
	}
	if ( (int) $file['size'] > 5 * MB_IN_BYTES ) {
		$fail( 'حجم فایل باید کمتر از ۵ مگابایت باشه.' );
	}
	$type = wp_check_filetype( $file['name'] );
	if ( ! in_array( strtolower( (string) $type['ext'] ), array( 'jpg', 'jpeg', 'png', 'webp', 'pdf' ), true ) ) {
		$fail( 'فقط عکس (JPG، PNG) یا PDF قبول می‌شه.' );
	}
	require_once ABSPATH . 'wp-admin/includes/file.php';
	$up = wp_handle_upload( $file, array(
		'test_form'                => false,
		'unique_filename_callback' => function ( $dir, $name, $ext ) {
			return 'rcpt-' . wp_generate_password( 20, false, false ) . $ext;
		},
	) );
	if ( ! empty( $up['error'] ) ) {
		$fail( 'فایل آپلود نشد؛ دوباره امتحان کن.' );
	}

	$u  = get_userdata( $uid );
	$id = wp_insert_post( array(
		'post_type'   => 'sp_pay',
		'post_status' => 'private',
		'post_author' => $uid,
		'post_title'  => $u->display_name . ' — ' . $plan['name'],
	) );
	if ( is_wp_error( $id ) || ! $id ) {
		$fail( 'ثبت نشد؛ دوباره امتحان کن.' );
	}
	update_post_meta( $id, 'sp_plan', $key );
	update_post_meta( $id, 'sp_amount', $amt );
	update_post_meta( $id, 'sp_expected_amount', (int) $plan['price'] );
	update_post_meta( $id, 'sp_ref', $ref );
	update_post_meta( $id, 'sp_file', esc_url_raw( $up['url'] ) );
	update_post_meta( $id, 'sp_path', $up['file'] );
	update_post_meta( $id, 'sp_status', 'pending' );

	$admin = get_option( 'admin_email' );
	if ( $admin ) {
		wp_mail(
			$admin,
			'سودپز: رسید تازه از ' . $u->display_name,
			$u->display_name . ' برای «' . $plan['name'] . '» مبلغ ' . number_format( $amt ) . " تومان واریز کرده.\n" .
			'شماره پیگیری: ' . $ref . "\n" .
			'تأیید: ' . admin_url( 'admin.php?page=soodpaz-pays' )
		);
	}
	wp_safe_redirect( add_query_arg( 'paid', '1', $back ) . '#pay' );
	exit;
}

/* ---------- تأیید یا رد در پیشخوان ---------- */
add_action( 'admin_post_sp_pay_act', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'دسترسی ندارید.' );
	}
	check_admin_referer( 'sp_pay_act' );
	$id  = (int) ( $_POST['id'] ?? 0 );
	$act = sanitize_key( wp_unslash( $_POST['act'] ?? '' ) );
	$p   = $id ? get_post( $id ) : null;
	if ( ! $p || 'sp_pay' !== $p->post_type ) {
		wp_die( 'پیدا نشد.' );
	}
	if ( 'ok' === $act ) {
		if ( 'ok' === sp_pay_status( $id ) ) { wp_safe_redirect( admin_url( 'admin.php?page=soodpaz-pays' ) ); exit; }
		$plan = sp_pay_plan( (string) get_post_meta( $id, 'sp_plan', true ), (int) $p->post_author );
		$quoted = sp_payment_expected_amount( $id );
		if ( ! get_post_meta( $id, 'sp_expected_amount', true ) ) { update_post_meta( $id, 'sp_expected_amount', $quoted ); }
		$days = isset( $_POST['days'] ) && (int) $_POST['days'] > 0 ? (int) $_POST['days'] : (int) $plan['days'];
		$uid  = (int) $p->post_author;
		$from = max( time(), (int) get_user_meta( $uid, 'sp_pro_until', true ) );
		update_user_meta( $uid, 'sp_pro_until', $from + $days * DAY_IN_SECONDS );
		update_post_meta( $id, 'sp_growth_period_start', $from );
		update_post_meta( $id, 'sp_growth_period_end', $from + $days * DAY_IN_SECONDS );
		delete_user_meta( $uid, 'sp_admin_force_free' );
		delete_user_meta( $uid, 'sp_price_snap' );
		if ( 'founder' === (string) get_post_meta( $id, 'sp_plan', true ) ) {
			sp_mark_founder( $uid, $quoted );
		}
		update_post_meta( $id, 'sp_status', 'ok' );
		do_action( 'sp_payment_approved', $uid );
		update_post_meta( $id, 'sp_done', current_time( 'Y-m-d H:i' ) );
		$u = get_userdata( $uid );
		if ( $u && $u->user_email && false === strpos( $u->user_email, '@users.soodpaz.com' ) ) {
			wp_mail( $u->user_email, 'سودپز: پرو فعال شد', 'سلام ' . $u->display_name . "،\nپرداختت تأیید شد و حساب پروت فعال شد. خوش اومدی!\n" . sp_dash_url() );
		}
	} elseif ( 'no' === $act ) {
		update_post_meta( $id, 'sp_status', 'no' );
		update_post_meta( $id, 'sp_why', sanitize_text_field( wp_unslash( $_POST['why'] ?? '' ) ) );
		update_post_meta( $id, 'sp_done', current_time( 'Y-m-d H:i' ) );
	} elseif ( 'del' === $act ) {
		$path = (string) get_post_meta( $id, 'sp_path', true );
		if ( $path && file_exists( $path ) ) {
			wp_delete_file( $path );
		}
		wp_delete_post( $id, true );
	}
	wp_safe_redirect( admin_url( 'admin.php?page=soodpaz-pays' ) );
	exit;
} );

/* ---------- صفحه‌ی «پرداخت‌ها» در پیشخوان ---------- */
add_action( 'admin_menu', function () {
	$pend  = count( get_posts( array( 'post_type' => 'sp_pay', 'post_status' => array( 'private', 'publish' ), 'numberposts' => 50, 'meta_key' => 'sp_status', 'meta_value' => 'pending' ) ) );
	$label = 'پرداخت‌ها' . ( $pend ? ' <span class="awaiting-mod">' . sp_fa( $pend ) . '</span>' : '' );
	add_submenu_page( 'soodpaz', 'پرداخت‌ها', $label, 'manage_options', 'soodpaz-pays', 'sp_pays_page', 1 );
}, 11 );

function sp_pays_page() {
	$pays = get_posts( array( 'post_type' => 'sp_pay', 'post_status' => array( 'private', 'publish' ), 'numberposts' => 200 ) );
	?>
	<div class="wrap">
		<h1>پرداخت‌های کارت‌به‌کارت</h1>
		<p>رسید را باز کن، با حساب بانکی خودت چک کن و بعد «تأیید و فعال‌سازی» را بزن. با تأیید، پرو همان لحظه برای کاربر فعال می‌شود.</p>
		<table class="widefat striped">
			<thead><tr><th>کاربر</th><th>پلن</th><th>مبلغ</th><th>پیگیری</th><th>رسید</th><th>تاریخ</th><th>وضعیت</th><th>کار</th></tr></thead>
			<tbody>
			<?php if ( ! $pays ) : ?>
				<tr><td colspan="8">هنوز رسیدی نیامده.</td></tr>
			<?php endif; ?>
			<?php
			foreach ( $pays as $p ) :
				$st   = sp_pay_status( $p->ID );
				$u    = get_userdata( $p->post_author );
				$plan = sp_pay_plan( (string) get_post_meta( $p->ID, 'sp_plan', true ), (int) $p->post_author );
				?>
				<tr<?php echo 'pending' === $st ? ' style="background:#FFF8E5"' : ''; ?>>
					<td>
						<b><?php echo esc_html( $u ? $u->display_name : '—' ); ?></b><br>
						<small><?php echo esc_html( (string) get_user_meta( $p->post_author, 'sp_mobile', true ) ); ?></small><br>
						<small><a href="<?php echo esc_url( get_edit_user_link( $p->post_author ) ); ?>">پرونده‌ی کاربر</a> · <?php echo esc_html( sp_plan_label( (int) $p->post_author ) ); ?></small>
						<?php if ( sp_is_founder( (int) $p->post_author ) ) : ?>
							<br><span style="display:inline-block;margin-top:4px;padding:1px 8px;border-radius:999px;background:#FFF1E2;color:#9A5A18;font-size:11px">پرو ویژه · قیمت ثابت</span>
						<?php endif; ?>
					</td>
					<td><?php echo esc_html( $plan['name'] ); ?></td>
					<td><?php echo esc_html( number_format( (int) get_post_meta( $p->ID, 'sp_amount', true ) ) ); ?> تومان<br>
						<small>انتظار: <?php echo esc_html( number_format( sp_payment_expected_amount( $p->ID ) ) ); ?></small></td>
					<td style="direction:ltr"><?php echo esc_html( (string) get_post_meta( $p->ID, 'sp_ref', true ) ); ?></td>
					<td><a href="<?php echo esc_url( (string) get_post_meta( $p->ID, 'sp_file', true ) ); ?>" target="_blank" rel="noopener">دیدن رسید</a></td>
					<td><?php echo esc_html( sp_jdate( get_the_date( 'Y-m-d', $p ) ) . ' ' . get_the_date( 'H:i', $p ) ); ?></td>
					<td>
						<b><?php echo esc_html( sp_pay_status_label( $st ) ); ?></b>
						<?php if ( 'no' === $st && get_post_meta( $p->ID, 'sp_why', true ) ) : ?>
							<br><small><?php echo esc_html( (string) get_post_meta( $p->ID, 'sp_why', true ) ); ?></small>
						<?php endif; ?>
					</td>
					<td>
						<?php if ( 'pending' === $st ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom:6px">
								<?php wp_nonce_field( 'sp_pay_act' ); ?>
								<input type="hidden" name="action" value="sp_pay_act">
								<input type="hidden" name="id" value="<?php echo (int) $p->ID; ?>">
								<input type="hidden" name="act" value="ok">
								<input type="number" name="days" value="<?php echo (int) $plan['days']; ?>" style="width:70px"> روز
								<button class="button button-primary">تأیید و فعال‌سازی</button>
							</form>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<?php wp_nonce_field( 'sp_pay_act' ); ?>
								<input type="hidden" name="action" value="sp_pay_act">
								<input type="hidden" name="id" value="<?php echo (int) $p->ID; ?>">
								<input type="hidden" name="act" value="no">
								<input type="text" name="why" placeholder="دلیل (به کاربر نشان داده می‌شود)" style="width:180px">
								<button class="button">رد کن</button>
							</form>
						<?php else : ?>
							<small><?php echo esc_html( (string) get_post_meta( $p->ID, 'sp_done', true ) ); ?></small>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('حذف شود؟')">
								<?php wp_nonce_field( 'sp_pay_act' ); ?>
								<input type="hidden" name="action" value="sp_pay_act">
								<input type="hidden" name="id" value="<?php echo (int) $p->ID; ?>">
								<input type="hidden" name="act" value="del">
								<button class="button-link delete">حذف</button>
							</form>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	</div>
	<?php
}

/** آدرس خرید: عضو → میز کار (تب پرداخت)، مهمان → عضویت و بعد همان‌جا. */
function sp_buy_url( $plan = 'year' ) {
	$to = add_query_arg( 'plan', $plan, sp_dash_url() ) . '#pay';
	return is_user_logged_in() ? $to : add_query_arg( 'redirect_to', rawurlencode( $to ), sp_url( 'register' ) );
}

/** شماره کارت را ۴رقمی و با رقم فارسی نشان می‌دهد. */
function sp_fa_digits_group( $num ) {
	$n = preg_replace( '/[^0-9]/', '', sp_en_digits( (string) $num ) );
	return sp_fa_num( implode( ' ', str_split( $n, 4 ) ) );
}

/** رقم‌های یک رشته را فارسی می‌کند (بدون جداکننده‌ی هزارگان). */
function sp_fa_num( $s ) {
	return str_replace( range( 0, 9 ), array( '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹' ), (string) $s );
}
