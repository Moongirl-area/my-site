<?php
/**
 * مدیریت کاربران و اعلان‌های داخلی سودپز.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'SP_UM_VERSION', '1.0.0' );

function sp_um_notifications_table() {
	global $wpdb;
	return $wpdb->prefix . 'sp_notifications';
}

function sp_um_install() {
	global $wpdb;
	$table = sp_um_notifications_table();
	$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	if ( get_option( 'sp_um_db_version' ) === SP_UM_VERSION && $exists === $table ) { return; }
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$charset = $wpdb->get_charset_collate();
	$sql = "CREATE TABLE {$table} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		recipient_id bigint(20) unsigned NOT NULL,
		title varchar(190) NOT NULL,
		body text NOT NULL,
		url varchar(500) NOT NULL DEFAULT '',
		created_by bigint(20) unsigned NOT NULL DEFAULT 0,
		created_at datetime NOT NULL,
		read_at datetime DEFAULT NULL,
		PRIMARY KEY  (id),
		KEY recipient_read (recipient_id,read_at),
		KEY created_at (created_at)
	) {$charset};";
	dbDelta( $sql );
	$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	if ( $exists === $table ) { update_option( 'sp_um_db_version', SP_UM_VERSION, false ); }
}
add_action( 'init', 'sp_um_install', 2 );

/** ثبت تغییر اشتراک توسط مدیر؛ تاریخچه در user meta نگهداری می‌شود. */
function sp_um_log_plan_change( $uid, $action, $days, $before, $after, $note = '' ) {
	$history = get_user_meta( $uid, '_sp_plan_admin_history', true );
	$history = is_array( $history ) ? $history : array();
	array_unshift( $history, array(
		'action' => sanitize_key( $action ),
		'days' => (int) $days,
		'before' => (int) $before,
		'after' => (int) $after,
		'note' => sanitize_text_field( $note ),
		'admin' => get_current_user_id(),
		'at' => current_time( 'mysql' ),
	) );
	update_user_meta( $uid, '_sp_plan_admin_history', array_slice( $history, 0, 50 ) );
}

/** اجرای عملیات اشتراک؛ پرو تمدید می‌شود و رایگان‌سازی، دوره آزمایشی را هم کنار می‌زند. */
function sp_um_apply_plan_action( $uid, $action, $days = 0, $note = '' ) {
	$uid = absint( $uid );
	$user = get_userdata( $uid );
	if ( ! $user || user_can( $uid, 'manage_options' ) ) { return new WP_Error( 'invalid_user', 'کاربر انتخاب‌شده معتبر نیست.' ); }
	$before = (int) get_user_meta( $uid, 'sp_pro_until', true );
	$now = time();
	if ( 'grant' === $action || 'extend' === $action ) {
		$days = min( 3650, max( 1, absint( $days ) ) );
		$from = max( $now, $before );
		$after = $from + ( $days * DAY_IN_SECONDS );
		update_user_meta( $uid, 'sp_pro_until', $after );
		delete_user_meta( $uid, 'sp_admin_force_free' );
		delete_user_meta( $uid, 'sp_price_snap' );
		sp_um_log_plan_change( $uid, 'grant', $days, $before, $after, $note );
		return array( 'until' => $after, 'message' => 'اشتراک پرو برای ' . $days . ' روز فعال/تمدید شد.' );
	}
	if ( 'free' === $action ) {
		delete_user_meta( $uid, 'sp_pro_until' );
		update_user_meta( $uid, 'sp_admin_force_free', 1 );
		delete_user_meta( $uid, 'sp_price_snap' );
		sp_free_setup( $uid );
		sp_um_log_plan_change( $uid, 'free', 0, $before, 0, $note );
		return array( 'until' => 0, 'message' => 'اشتراک پرو فوراً قطع شد و کاربر وارد پلن رایگان شد.' );
	}
	return new WP_Error( 'invalid_action', 'عملیات اشتراک معتبر نیست.' );
}

/** فهرست گیرندگان بر اساس بخش‌بندی اعلان. */
function sp_um_get_recipients( $segment, $ids = array() ) {
	$args = array( 'number' => 5000, 'orderby' => 'ID', 'order' => 'ASC' );
	$users = get_users( $args );
	$out = array();
	$now = time();
	foreach ( $users as $user ) {
		$uid = (int) $user->ID;
		if ( user_can( $uid, 'manage_options' ) ) { continue; }
		$plan = function_exists( 'sp_user_plan' ) ? sp_user_plan( $uid ) : 'free';
		$until = (int) get_user_meta( $uid, 'sp_pro_until', true );
		$days = $until > $now ? (int) ceil( ( $until - $now ) / DAY_IN_SECONDS ) : 0;
		$last = (int) get_user_meta( $uid, '_sp_ua_last_active', true );
		$registered = strtotime( $user->user_registered . ' UTC' );
		$include = false;
		switch ( $segment ) {
			case 'all': $include = true; break;
			case 'pro': $include = 'pro' === $plan; break;
			case 'free': $include = 'free' === $plan; break;
			case 'trial': $include = 'trial' === $plan; break;
			case 'expires7': $include = 'pro' === $plan && $until > $now && $days <= 7; break;
			case 'expires30': $include = 'pro' === $plan && $until > $now && $days <= 30; break;
			case 'active30': $include = $last >= $now - ( 30 * DAY_IN_SECONDS ); break;
			case 'inactive30': $include = ! $last || $last < $now - ( 30 * DAY_IN_SECONDS ); break;
			case 'new30': $include = $registered >= $now - ( 30 * DAY_IN_SECONDS ); break;
			case 'selected': $include = in_array( $uid, array_map( 'absint', $ids ), true ); break;
		}
		if ( $include ) { $out[] = $uid; }
	}
	return $out;
}

/** ارسال اعلان به snapshot گیرندگان؛ اعلان برای کاربر آفلاین هم در صندوق باقی می‌ماند. */
function sp_um_send_notification( $title, $body, $url, $segment, $ids = array() ) {
	global $wpdb;
	$title = sanitize_text_field( $title );
	$body = sanitize_textarea_field( $body );
	$url = $url ? esc_url_raw( $url ) : '';
	if ( '' === $title || '' === $body ) { return new WP_Error( 'empty_message', 'عنوان و متن اعلان الزامی است.' ); }
	$recipients = sp_um_get_recipients( $segment, $ids );
	if ( ! $recipients ) { return new WP_Error( 'no_recipients', 'با این شرایط کاربری پیدا نشد.' ); }
	$table = sp_um_notifications_table();
	$created = current_time( 'mysql' );
	$inserted = 0;
	foreach ( $recipients as $uid ) {
		$ok = $wpdb->insert( $table, array(
			'recipient_id' => $uid,
			'title' => $title,
			'body' => $body,
			'url' => $url,
			'created_by' => get_current_user_id(),
			'created_at' => $created,
			'read_at' => null,
		), array( '%d', '%s', '%s', '%s', '%d', '%s', '%s' ) );
		if ( false !== $ok ) { $inserted++; }
	}
	return array( 'sent' => $inserted, 'recipients' => count( $recipients ) );
}

/** وضعیت پیش‌نمایش جدا از وضعیت خوانده‌شدن اعلان و جدا از نشست احراز هویت است. */
function sp_um_notice_session_key() {
	$token = wp_get_session_token();
	return $token ? wp_hash( 'sp_notice_preview_v2|' . $token ) : '';
}

function sp_um_notice_seen_sessions( $uid ) {
	$seen = get_user_meta( $uid, 'sp_notice_preview_sessions', true );
	return is_array( $seen ) ? $seen : array();
}

function sp_um_notice_remember_preview( $uid, $key ) {
	$seen = sp_um_notice_seen_sessions( $uid );
	if ( ! $key || isset( $seen[ $key ] ) ) {
		return;
	}
	$seen[ $key ] = time();
	update_user_meta( $uid, 'sp_notice_preview_sessions', array_slice( $seen, -32, null, true ) );
}

/** اعلان همین کاربر در پاسخِ اولین صفحهٔ نشست آماده است؛ نیازی به درخواست دوم برای نمایش نیست. */
function sp_um_login_notice_data() {
	static $preview = null;
	if ( null !== $preview ) {
		return $preview;
	}
	$preview = array();
	$uid = get_current_user_id();
	$key = $uid ? sp_um_notice_session_key() : '';
	if ( ! $key || isset( sp_um_notice_seen_sessions( $uid )[ $key ] ) ) {
		return $preview;
	}
	global $wpdb;
	$table = sp_um_notifications_table();
	$unread = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE recipient_id = %d AND read_at IS NULL", $uid ) );
	if ( ! $unread ) {
		sp_um_notice_remember_preview( $uid, $key );
		return $preview;
	}
	$item = $wpdb->get_row( $wpdb->prepare( "SELECT title,body FROM {$table} WHERE recipient_id = %d AND read_at IS NULL ORDER BY id DESC LIMIT 1", $uid ), ARRAY_A );
	if ( $item ) {
		$preview = array( 'item' => $item, 'unread' => $unread, 'key' => $key );
	}
	return $preview;
}

/** API صندوق اعلان کاربر. */
add_action( 'rest_api_init', function () {
	register_rest_route( 'soodpaz/v1', '/notifications', array(
		'methods' => 'GET',
		'permission_callback' => function () { return is_user_logged_in(); },
		'callback' => function () {
			global $wpdb;
			$uid = get_current_user_id();
			$table = sp_um_notifications_table();
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id,title,body,url,created_at,read_at FROM {$table} WHERE recipient_id = %d ORDER BY (read_at IS NULL) DESC, id DESC LIMIT 30", $uid ), ARRAY_A );
			$unread = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE recipient_id = %d AND read_at IS NULL", $uid ) );
			return rest_ensure_response( array( 'items' => $rows, 'unread' => $unread ) );
		},
	) );
	register_rest_route( 'soodpaz/v1', '/notifications/login-preview', array(
		'methods' => 'POST',
		'permission_callback' => function () { return is_user_logged_in(); },
		'callback' => function () {
			sp_um_notice_remember_preview( get_current_user_id(), sp_um_notice_session_key() );
			return rest_ensure_response( array( 'ok' => true ) );
		},
	) );
	register_rest_route( 'soodpaz/v1', '/notifications/read', array(
		'methods' => 'POST',
		'permission_callback' => function () { return is_user_logged_in(); },
		'callback' => function ( WP_REST_Request $request ) {
			global $wpdb;
			$uid = get_current_user_id();
			$table = sp_um_notifications_table();
			$id = absint( $request->get_param( 'id' ) );
			if ( $id ) {
				$wpdb->update( $table, array( 'read_at' => current_time( 'mysql' ) ), array( 'id' => $id, 'recipient_id' => $uid, 'read_at' => null ), array( '%s' ), array( '%d', '%d', '%s' ) );
			} else {
				$wpdb->update( $table, array( 'read_at' => current_time( 'mysql' ) ), array( 'recipient_id' => $uid, 'read_at' => null ), array( '%s' ), array( '%d', '%s' ) );
			}
			return rest_ensure_response( array( 'ok' => true ) );
		},
	) );
} );

/** صندوق اعلان عضو، در بخش‌های میز کار. */
function sp_um_render_inbox() {
	?>
	<section class="sp-inbox sp-dbox" id="sp-inbox" aria-labelledby="sp-inbox-title"
		data-endpoint="<?php echo esc_url( rest_url( 'soodpaz/v1/notifications' ) ); ?>"
		data-read="<?php echo esc_url( rest_url( 'soodpaz/v1/notifications/read' ) ); ?>"
		data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>">
		<header class="sp-inbox__head">
			<div>
				<h2 id="sp-inbox-title"><?php echo sp_icon( 'bell', 22 ); ?> اعلان‌ها</h2>
				<p data-inbox-summary aria-live="polite">در حال دریافت اعلان‌ها…</p>
			</div>
			<button type="button" class="sp-inbox__action" data-inbox-all hidden>خواندن همه</button>
			<button type="button" class="sp-inbox__action" data-inbox-retry hidden>تلاش دوباره</button>
		</header>
		<div class="sp-inbox__items"></div>
	</section>
	<?php
}

/** اعلان سبک روی اولین صفحهٔ پس از ورود. */
add_action( 'wp_footer', function () {
	$preview = sp_um_login_notice_data();
	if ( ! $preview ) { return; }
	?>
	<div class="sp-inbox-toast-live" id="sp-inbox-toast-live" role="status" aria-live="polite" aria-atomic="true"></div>
	<aside class="sp-inbox-toast" id="sp-inbox-login" hidden dir="rtl" aria-label="اعلان سودپز"
		data-preview-key="<?php echo esc_attr( $preview['key'] ); ?>"
		data-endpoint="<?php echo esc_url( rest_url( 'soodpaz/v1/notifications/login-preview' ) ); ?>"
		data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>">
		<span class="sp-inbox-toast__icon" aria-hidden="true"><?php echo sp_icon( 'bell', 17 ); ?></span>
		<div class="sp-inbox-toast__copy">
			<strong><?php echo esc_html( $preview['item']['title'] ); ?></strong>
			<p><?php echo esc_html( $preview['item']['body'] ); ?></p>
			<a href="<?php echo esc_url( sp_dash_url() . '#notifications' ); ?>">دیدن اعلان‌ها<?php if ( $preview['unread'] > 1 ) : ?> (<?php echo esc_html( sp_fa( $preview['unread'] ) ); ?>)<?php endif; ?></a>
		</div>
		<button type="button" class="sp-inbox-toast__close" aria-label="بستن اعلان">
			<svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg>
		</button>
	</aside>
	<?php
}, 8 );

/** پنل مدیریت کاربران و اشتراک‌ها. */
function sp_um_users_page() {
	if ( ! current_user_can( 'manage_options' ) ) { return; }

	$search   = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
	$filter   = isset( $_GET['plan'] ) ? sanitize_key( $_GET['plan'] ) : 'all';
	$allowed  = array( 'all', 'pro', 'trial', 'free' );
	if ( ! in_array( $filter, $allowed, true ) ) { $filter = 'all'; }
	$page     = max( 1, absint( $_GET['paged'] ?? 1 ) );
	$per_page = 20;

	// آمار همیشه از کل اعضا محاسبه می‌شود، نه فقط نتایج جست‌وجو یا صفحه‌ی فعلی.
	$members = get_users( array( 'number' => 5000, 'orderby' => 'registered', 'order' => 'DESC' ) );
	$members = array_values( array_filter( $members, function ( $user ) { return ! user_can( $user, 'manage_options' ); } ) );
	$counts  = array( 'all' => count( $members ), 'pro' => 0, 'trial' => 0, 'free' => 0 );

	foreach ( $members as $member ) {
		$member_plan = sp_user_plan( $member->ID );
		if ( isset( $counts[ $member_plan ] ) ) { $counts[ $member_plan ]++; }
	}

	$filtered = array_values( array_filter( $members, function ( $user ) use ( $search, $filter ) {
		$uid  = (int) $user->ID;
		$plan = sp_user_plan( $uid );
		if ( 'all' !== $filter && $filter !== $plan ) { return false; }
		if ( '' === $search ) { return true; }
		$haystack = implode( ' ', array(
			$user->display_name,
			$user->user_login,
			$user->user_email,
			get_user_meta( $uid, 'sp_mobile', true ),
		) );
		return function_exists( 'mb_stripos' ) ? false !== mb_stripos( $haystack, $search ) : false !== stripos( $haystack, $search );
	} ) );

	$total      = count( $filtered );
	$pages      = max( 1, (int) ceil( $total / $per_page ) );
	$page       = min( $page, $pages );
	$users      = array_slice( $filtered, ( $page - 1 ) * $per_page, $per_page );
	$base       = admin_url( 'admin.php?page=soodpaz-users' );
	$first_item = $total ? ( ( $page - 1 ) * $per_page ) + 1 : 0;
	$last_item  = min( $page * $per_page, $total );
	?>
	<div class="wrap sp-um-admin" dir="rtl">
		<?php if ( isset( $_GET['sp_result'] ) ) : ?>
			<div class="notice notice-<?php echo 'ok' === sanitize_key( $_GET['sp_result'] ) ? 'success' : 'error'; ?> is-dismissible"><p><?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['sp_msg'] ?? '' ) ) ); ?></p></div>
		<?php endif; ?>

		<header class="sp-um-hero">
			<div class="sp-um-hero__copy">
				<span class="sp-um-eyebrow"><i></i> پنل مدیریت سودپز</span>
				<h1>مدیریت کاربران</h1>
				<p>اعضا، اشتراک‌ها و وضعیت حساب‌ها رو از یک‌جا مدیریت کن.</p>
			</div>
			<a class="sp-um-primary-link" href="<?php echo esc_url( admin_url( 'admin.php?page=soodpaz-notifications' ) ); ?>">
				<?php echo sp_icon( 'bell', 18 ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
				<span>رفتن به مرکز اعلان‌ها</span>
				<?php echo sp_icon( 'arrow', 15 ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
			</a>
		</header>

		<section class="sp-um-stats" aria-label="آمار کاربران">
			<article class="sp-um-stat sp-um-stat--all">
				<span class="sp-um-stat__icon"><?php echo sp_icon( 'users', 21 ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
				<span class="sp-um-stat__label">کل کاربران</span>
				<strong><?php echo esc_html( sp_fa( $counts['all'] ) ); ?></strong>
				<small>اعضای ثبت‌نام‌شده‌ی سودپز</small>
			</article>
			<article class="sp-um-stat sp-um-stat--pro">
				<span class="sp-um-stat__icon"><?php echo sp_icon( 'spark', 21 ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
				<span class="sp-um-stat__label">اشتراک پرو</span>
				<strong><?php echo esc_html( sp_fa( $counts['pro'] ) ); ?></strong>
				<small>کاربران دارای دسترسی پرو</small>
			</article>
			<article class="sp-um-stat sp-um-stat--trial">
				<span class="sp-um-stat__icon"><?php echo sp_icon( 'clock', 21 ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
				<span class="sp-um-stat__label">دوره‌ی آزمایشی</span>
				<strong><?php echo esc_html( sp_fa( $counts['trial'] ) ); ?></strong>
				<small>در حال استفاده از فرصت آزمایشی</small>
			</article>
			<article class="sp-um-stat sp-um-stat--free">
				<span class="sp-um-stat__icon"><?php echo sp_icon( 'user', 21 ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
				<span class="sp-um-stat__label">پلن رایگان</span>
				<strong><?php echo esc_html( sp_fa( $counts['free'] ) ); ?></strong>
				<small>حساب‌های فعال در پلن رایگان</small>
			</article>
		</section>

		<section class="sp-um-directory">
			<div class="sp-um-directory__head">
				<div>
					<h2>فهرست اعضا</h2>
					<p>اطلاعات و سطح دسترسی هر کاربر رو بررسی و مدیریت کن.</p>
				</div>
				<span class="sp-um-total-pill"><?php echo esc_html( sp_fa( $total ) ); ?> کاربر</span>
			</div>

			<form method="get" class="sp-um-toolbar">
				<input type="hidden" name="page" value="soodpaz-users">
				<label class="sp-um-search">
					<?php echo sp_icon( 'search', 19 ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
					<input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="جست‌وجوی نام، ایمیل، موبایل یا نام کاربری..." autocomplete="off">
					<?php if ( $search ) : ?><a href="<?php echo esc_url( add_query_arg( 'plan', $filter, $base ) ); ?>" aria-label="پاک کردن جست‌وجو">×</a><?php endif; ?>
				</label>
				<div class="sp-um-toolbar__right">
					<label class="sp-um-select">
						<span>نمایش بر اساس</span>
						<select name="plan">
							<option value="all" <?php selected( $filter, 'all' ); ?>>همه‌ی پلن‌ها</option>
							<option value="pro" <?php selected( $filter, 'pro' ); ?>>پرو</option>
							<option value="trial" <?php selected( $filter, 'trial' ); ?>>آزمایشی</option>
							<option value="free" <?php selected( $filter, 'free' ); ?>>رایگان</option>
						</select>
					</label>
					<button type="submit" class="sp-um-filter-btn">اعمال فیلتر</button>
					<?php if ( $search || 'all' !== $filter ) : ?><a class="sp-um-reset" href="<?php echo esc_url( $base ); ?>">حذف فیلترها</a><?php endif; ?>
				</div>
			</form>

			<div class="sp-um-table-wrap">
				<table class="sp-um-table">
					<thead><tr><th class="sp-um-col-user">کاربر</th><th>تاریخ عضویت</th><th>وضعیت اشتراک</th><th>اعتبار پرو</th><th class="sp-um-col-actions">مدیریت</th></tr></thead>
					<tbody>
					<?php if ( ! $users ) : ?>
						<tr><td colspan="5"><div class="sp-um-empty"><?php echo sp_icon( 'search', 25 ); // phpcs:ignore WordPress.Security.EscapeOutput ?><b>کاربری پیدا نشد</b><span>عبارت جست‌وجو یا فیلتر انتخابی رو تغییر بده.</span><a href="<?php echo esc_url( $base ); ?>">نمایش همه‌ی کاربران</a></div></td></tr>
					<?php endif; ?>

					<?php foreach ( $users as $u ) :
						$uid       = (int) $u->ID;
						$plan      = sp_user_plan( $uid );
						$until     = (int) get_user_meta( $uid, 'sp_pro_until', true );
						$history   = get_user_meta( $uid, '_sp_plan_admin_history', true );
						$history   = is_array( $history ) ? $history : array();
						$mobile    = get_user_meta( $uid, 'sp_mobile', true );
						$initial   = function_exists( 'mb_substr' ) ? mb_substr( $u->display_name, 0, 1 ) : substr( $u->display_name, 0, 1 );
						$joined    = function_exists( 'sp_jdate' ) ? sp_jdate( substr( $u->user_registered, 0, 10 ) ) : $u->user_registered;
						$forced    = ! empty( get_user_meta( $uid, 'sp_admin_force_free', true ) );
						?>
						<tr>
							<td class="sp-um-user-cell">
								<div class="sp-um-user">
									<span class="sp-um-avatar"><?php echo esc_html( $initial ); ?></span>
									<span class="sp-um-user__meta">
										<strong><?php echo esc_html( $u->display_name ); ?></strong>
										<small><?php echo esc_html( $u->user_email ); ?><?php if ( $mobile ) : ?><i>·</i><?php echo esc_html( $mobile ); ?><?php endif; ?></small>
										<a href="<?php echo esc_url( get_edit_user_link( $uid ) ); ?>">مشاهده‌ی پروفایل کاربر</a>
									</span>
								</div>
							</td>
							<td><span class="sp-um-joined"><?php echo esc_html( $joined ); ?></span></td>
							<td>
								<span class="sp-um-badge sp-um-badge--<?php echo esc_attr( $plan ); ?>"><i></i><?php echo esc_html( sp_plan_label( $uid ) ); ?></span>
								<?php if ( $forced ) : ?><small class="sp-um-forced-note">تغییر داده‌شده توسط مدیر</small><?php endif; ?>
							</td>
							<td>
								<?php if ( 'pro' === $plan && $until > time() ) : ?>
									<span class="sp-um-expiry"><?php echo esc_html( function_exists( 'sp_jdate' ) ? sp_jdate( gmdate( 'Y-m-d', $until ) ) : gmdate( 'Y-m-d', $until ) ); ?></span>
									<small class="sp-um-expiry-note"><?php echo esc_html( sp_fa( (int) ceil( ( $until - time() ) / DAY_IN_SECONDS ) ) ); ?> روز باقی‌مانده</small>
								<?php elseif ( 'trial' === $plan ) : ?>
									<span class="sp-um-expiry sp-um-expiry--trial">دوره‌ی آزمایشی</span>
									<small class="sp-um-expiry-note">بدون تاریخ انقضای پرو</small>
								<?php else : ?>
									<span class="sp-um-no-expiry">—</span>
									<small class="sp-um-expiry-note">اشتراک پرو ندارد</small>
								<?php endif; ?>
							</td>
							<td class="sp-um-action-cell">
								<details class="sp-um-actions">
									<summary><span><?php echo sp_icon( 'edit', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput ?>مدیریت اشتراک</span><?php echo sp_icon( 'down', 14 ); // phpcs:ignore WordPress.Security.EscapeOutput ?></summary>
									<div class="sp-um-actions__panel">
										<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sp-um-grant-form">
											<?php wp_nonce_field( 'sp_um_plan_' . $uid ); ?>
											<input type="hidden" name="action" value="sp_um_plan"><input type="hidden" name="uid" value="<?php echo esc_attr( $uid ); ?>"><input type="hidden" name="plan_action" value="grant">
											<b>فعال‌سازی یا تمدید پرو</b>
											<label>مدت اشتراک <span><input type="number" min="1" max="3650" name="days" value="30" required> روز</span></label>
											<input type="text" name="note" maxlength="190" placeholder="یادداشت مدیر (اختیاری)">
											<button type="submit">ثبت و فعال‌سازی پرو</button>
										</form>
										<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sp-um-free-form" onsubmit="return confirm('اشتراک پرو فوراً قطع و کاربر وارد پلن رایگان شود؟');">
											<?php wp_nonce_field( 'sp_um_plan_' . $uid ); ?>
											<input type="hidden" name="action" value="sp_um_plan"><input type="hidden" name="uid" value="<?php echo esc_attr( $uid ); ?>"><input type="hidden" name="plan_action" value="free">
											<b>تبدیل به پلن رایگان</b>
											<input type="text" name="note" maxlength="190" placeholder="دلیل یا یادداشت (اختیاری)">
											<button type="submit">قطع پرو و رایگان‌کردن کاربر</button>
										</form>
										<?php if ( $history ) : ?>
											<details class="sp-um-history"><summary>مشاهده‌ی تاریخچه‌ی تغییرات (<?php echo esc_html( sp_fa( count( $history ) ) ); ?>)</summary><ul>
												<?php foreach ( array_slice( $history, 0, 8 ) as $entry ) : $admin = get_userdata( (int) ( $entry['admin'] ?? 0 ) ); ?>
													<li><b><?php echo esc_html( ( $entry['action'] ?? '' ) === 'free' ? 'تبدیل به رایگان' : 'افزودن ' . (int) ( $entry['days'] ?? 0 ) . ' روز پرو' ); ?></b><span><?php echo esc_html( $entry['at'] ?? '' ); ?> · <?php echo esc_html( $admin ? $admin->display_name : 'مدیر' ); ?></span><?php if ( ! empty( $entry['note'] ) ) : ?><small><?php echo esc_html( $entry['note'] ); ?></small><?php endif; ?></li>
												<?php endforeach; ?>
											</ul></details>
										<?php else : ?>
											<p class="sp-um-no-history">هنوز تغییری برای اشتراک این کاربر ثبت نشده.</p>
										<?php endif; ?>
									</div>
								</details>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>

			<footer class="sp-um-table-footer">
				<span>نمایش <?php echo esc_html( sp_fa( $first_item ) ); ?> تا <?php echo esc_html( sp_fa( $last_item ) ); ?> از <?php echo esc_html( sp_fa( $total ) ); ?> کاربر</span>
				<?php if ( $pages > 1 ) : ?><nav class="sp-um-pagination" aria-label="صفحه‌بندی کاربران">
					<?php if ( $page > 1 ) : ?><a href="<?php echo esc_url( add_query_arg( array( 'page' => 'soodpaz-users', 'paged' => $page - 1, 's' => $search, 'plan' => $filter ), admin_url( 'admin.php' ) ) ); ?>">قبلی</a><?php endif; ?>
					<?php for ( $i = max( 1, $page - 2 ); $i <= min( $pages, $page + 2 ); $i++ ) : ?><a class="<?php echo $i === $page ? 'is-current' : ''; ?>" href="<?php echo esc_url( add_query_arg( array( 'page' => 'soodpaz-users', 'paged' => $i, 's' => $search, 'plan' => $filter ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html( sp_fa( $i ) ); ?></a><?php endfor; ?>
					<?php if ( $page < $pages ) : ?><a href="<?php echo esc_url( add_query_arg( array( 'page' => 'soodpaz-users', 'paged' => $page + 1, 's' => $search, 'plan' => $filter ), admin_url( 'admin.php' ) ) ); ?>">بعدی</a><?php endif; ?>
				</nav><?php endif; ?>
			</footer>
		</section>
	</div>
	<?php
}

/** ذخیره عملیات اشتراک. */
add_action( 'admin_post_sp_um_plan', function () {
	if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'دسترسی غیرمجاز.' ); }
	$uid = absint( $_POST['uid'] ?? 0 );
	check_admin_referer( 'sp_um_plan_' . $uid );
	$action = sanitize_key( wp_unslash( $_POST['plan_action'] ?? '' ) );
	$days = absint( $_POST['days'] ?? 0 );
	$note = sanitize_text_field( wp_unslash( $_POST['note'] ?? '' ) );
	$result = sp_um_apply_plan_action( $uid, $action, $days, $note );
	$redirect = add_query_arg( array( 'page' => 'soodpaz-users', 'sp_result' => is_wp_error( $result ) ? 'error' : 'ok', 'sp_msg' => rawurlencode( is_wp_error( $result ) ? $result->get_error_message() : $result['message'] ) ), admin_url( 'admin.php' ) );
	wp_safe_redirect( $redirect ); exit;
} );

/** صفحه‌ی مدیریت ارسال اعلان. */
function sp_um_notifications_page() {
	if ( ! current_user_can( 'manage_options' ) ) { return; }
	global $wpdb;
	$table   = sp_um_notifications_table();
	$recent  = $wpdb->get_results( "SELECT title,body,url,created_at,COUNT(*) AS recipients,SUM(read_at IS NOT NULL) AS readers FROM {$table} GROUP BY title,body,url,created_at ORDER BY MAX(id) DESC LIMIT 30", ARRAY_A );
	$summary = $wpdb->get_row( "SELECT COUNT(*) AS deliveries,COALESCE(SUM(read_at IS NOT NULL),0) AS readers FROM {$table}", ARRAY_A );
	$deliveries = (int) ( $summary['deliveries'] ?? 0 );
	$readers    = (int) ( $summary['readers'] ?? 0 );
	$unread     = max( 0, $deliveries - $readers );
	?>
	<div class="wrap sp-um-admin sp-um-notifications" dir="rtl">
		<?php if ( isset( $_GET['sp_error'] ) && '' !== (string) $_GET['sp_error'] ) : ?>
			<div class="sp-notice-flash sp-notice-flash--error" role="alert"><?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['sp_error'] ) ) ); ?></div>
		<?php elseif ( isset( $_GET['sp_sent'] ) && absint( $_GET['sp_sent'] ) > 0 ) : ?>
			<div class="sp-notice-flash sp-notice-flash--success" role="status">اعلان با موفقیت برای <?php echo esc_html( sp_fa( absint( $_GET['sp_sent'] ) ) ); ?> کاربر ثبت شد.</div>
		<?php endif; ?>

		<header class="sp-notify-hero">
			<div class="sp-notify-hero__copy">
				<span class="sp-notify-eyebrow"><i></i> ارتباط مستقیم با اعضای سودپز</span>
				<h1>مرکز اعلان‌ها</h1>
				<p>پیام‌هات رو هدفمند بفرست؛ کاربران حتی اگر آنلاین نباشن، دفعه‌ی بعد می‌بیننش.</p>
			</div>
			<a class="sp-notify-hero__link" href="<?php echo esc_url( admin_url( 'admin.php?page=soodpaz-users' ) ); ?>">
				<?php echo sp_icon( 'users', 18 ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
				<span>مدیریت کاربران</span>
				<?php echo sp_icon( 'arrow', 15 ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
			</a>
		</header>

		<section class="sp-notify-stats" aria-label="آمار اعلان‌ها">
			<article class="sp-notify-stat">
				<span class="sp-notify-stat__icon sp-notify-stat__icon--all"><?php echo sp_icon( 'bell', 20 ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
				<span class="sp-notify-stat__label">تحویل ثبت‌شده</span>
				<strong><?php echo esc_html( sp_fa( $deliveries ) ); ?></strong>
				<small>مجموع اعلان‌های ثبت‌شده برای کاربران</small>
			</article>
			<article class="sp-notify-stat">
				<span class="sp-notify-stat__icon sp-notify-stat__icon--read"><?php echo sp_icon( 'check', 20 ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
				<span class="sp-notify-stat__label">خوانده‌شده</span>
				<strong><?php echo esc_html( sp_fa( $readers ) ); ?></strong>
				<small>اعلان‌هایی که کاربران دیده‌اند</small>
			</article>
			<article class="sp-notify-stat">
				<span class="sp-notify-stat__icon sp-notify-stat__icon--unread"><?php echo sp_icon( 'clock', 20 ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
				<span class="sp-notify-stat__label">در انتظار مشاهده</span>
				<strong><?php echo esc_html( sp_fa( $unread ) ); ?></strong>
				<small>اعلان‌هایی که هنوز خوانده نشده‌اند</small>
			</article>
			<article class="sp-notify-stat">
				<span class="sp-notify-stat__icon sp-notify-stat__icon--recent"><?php echo sp_icon( 'list', 20 ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
				<span class="sp-notify-stat__label">ارسال‌های اخیر</span>
				<strong><?php echo esc_html( sp_fa( count( $recent ) ) ); ?></strong>
				<small>آخرین گروه‌های اعلان ارسالی</small>
			</article>
		</section>

		<section class="sp-notify-compose-card">
			<div class="sp-notify-section-head">
				<div>
					<span class="sp-notify-section-kicker">پیام تازه</span>
					<h2>ارسال اعلان جدید</h2>
					<p>متن پیام رو بنویس و مشخص کن به دست چه کسانی برسه.</p>
				</div>
				<span class="sp-notify-section-mark"><?php echo sp_icon( 'bell', 22 ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
			</div>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sp-notify-form">
				<?php wp_nonce_field( 'sp_um_send_notification' ); ?>
				<input type="hidden" name="action" value="sp_um_send_notification">

				<div class="sp-notify-form-grid">
					<div class="sp-notify-field">
						<label for="sp-um-title">عنوان اعلان <span>ضروری</span></label>
						<input type="text" id="sp-um-title" name="title" maxlength="190" placeholder="مثلاً: یه خبر خوب برای اعضای سودپز!" required>
						<small>یک عنوان کوتاه و روشن انتخاب کن.</small>
					</div>

					<div class="sp-notify-field">
						<label for="sp-um-url">لینک همراه اعلان <em>اختیاری</em></label>
						<input type="url" id="sp-um-url" name="url" placeholder="https://soodpaz.com/...">
						<small>اگر صفحه‌ای برای مشاهده‌ی بیشتر داری، آدرسش رو اینجا بذار.</small>
					</div>

					<div class="sp-notify-field sp-notify-field--full">
						<label for="sp-um-body">متن اعلان <span>ضروری</span></label>
						<textarea id="sp-um-body" name="body" rows="5" placeholder="پیامت رو اینجا بنویس..." required></textarea>
						<small>پیام داخل زنگوله‌ی حساب کاربری نمایش داده می‌شه.</small>
					</div>

					<div class="sp-notify-field sp-notify-field--full">
						<label for="sp-um-segment">مخاطبان اعلان</label>
						<select name="segment" id="sp-um-segment">
							<option value="all">همه‌ی کاربران</option>
							<option value="pro">فقط کاربران پرو</option>
							<option value="free">فقط کاربران رایگان</option>
							<option value="trial">فقط کاربران آزمایشی</option>
							<option value="expires7">کاربران پرو با حداکثر ۷ روز تا انقضا</option>
							<option value="expires30">کاربران پرو با حداکثر ۳۰ روز تا انقضا</option>
							<option value="active30">کاربران فعال در ۳۰ روز اخیر</option>
							<option value="inactive30">کاربران بدون فعالیت در ۳۰ روز اخیر</option>
							<option value="new30">کاربران عضو‌شده در ۳۰ روز اخیر</option>
							<option value="selected">کاربران انتخابی</option>
						</select>
						<small>می‌تونی پیام رو برای همه یا فقط یک گروه مشخص بفرستی.</small>
					</div>

					<div class="sp-notify-selected" id="sp-um-selected" hidden>
						<div class="sp-notify-selected__head">
							<label for="sp-um-user-ids">انتخاب کاربران</label>
							<span>یک یا چند نفر رو انتخاب کن</span>
						</div>
						<input type="search" id="sp-um-user-search" placeholder="جست‌وجو با نام یا ایمیل کاربر...">
						<select name="user_ids[]" id="sp-um-user-ids" multiple size="7" style="min-height:180px">
							<?php foreach ( get_users( array( 'number' => 5000, 'orderby' => 'display_name', 'order' => 'ASC' ) ) as $recipient ) : if ( user_can( $recipient, 'manage_options' ) ) { continue; } ?>
								<option value="<?php echo (int) $recipient->ID; ?>"><?php echo esc_html( $recipient->display_name . ' — ' . $recipient->user_email ); ?></option>
							<?php endforeach; ?>
						</select>
						<small>برای انتخاب چند نفر، در ویندوز Ctrl و در مک Cmd رو نگه دار.</small>
					</div>
				</div>

				<div class="sp-notify-form-footer">
					<p><?php echo sp_icon( 'info', 17 ); // phpcs:ignore WordPress.Security.EscapeOutput ?> قبل از ارسال، گروه مخاطبان رو یک بار بررسی کن.</p>
					<button type="submit" class="sp-notify-submit">
						<?php echo sp_icon( 'bell', 17 ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
						<span>ارسال اعلان</span>
						<?php echo sp_icon( 'arrow', 15 ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
					</button>
				</div>
			</form>
		</section>

		<section class="sp-notify-history">
			<div class="sp-notify-section-head sp-notify-section-head--history">
				<div>
					<span class="sp-notify-section-kicker">گزارش پیام‌ها</span>
					<h2>اعلان‌های ارسال‌شده</h2>
					<p>وضعیت مشاهده‌ی آخرین اعلان‌هایی که فرستادی.</p>
				</div>
				<span class="sp-notify-history-count"><?php echo esc_html( sp_fa( count( $recent ) ) ); ?> مورد اخیر</span>
			</div>

			<?php if ( $recent ) : ?>
				<div class="sp-notify-table-wrap">
					<table class="sp-notify-table">
						<thead><tr><th>اعلان</th><th>زمان ارسال</th><th>مخاطبان</th><th>وضعیت مشاهده</th></tr></thead>
						<tbody>
							<?php foreach ( $recent as $r ) :
								$recipient_count = (int) $r['recipients'];
								$reader_count    = (int) $r['readers'];
								$read_percent    = $recipient_count > 0 ? min( 100, (int) round( $reader_count / $recipient_count * 100 ) ) : 0;
							?>
								<tr>
									<td class="sp-notify-message-cell">
										<strong><?php echo esc_html( $r['title'] ); ?></strong>
										<small><?php echo esc_html( wp_trim_words( $r['body'], 18 ) ); ?></small>
										<?php if ( ! empty( $r['url'] ) ) : ?><a href="<?php echo esc_url( $r['url'] ); ?>" target="_blank" rel="noopener noreferrer">دارای لینک</a><?php endif; ?>
									</td>
									<td><span class="sp-notify-date"><?php echo esc_html( mysql2date( 'j F Y', $r['created_at'] ) ); ?></span><small class="sp-notify-time"><?php echo esc_html( mysql2date( 'H:i', $r['created_at'] ) ); ?></small></td>
									<td><strong class="sp-notify-number"><?php echo esc_html( sp_fa( $recipient_count ) ); ?></strong><small class="sp-notify-muted">کاربر</small></td>
									<td>
										<div class="sp-notify-readline"><strong><?php echo esc_html( sp_fa( $reader_count ) ); ?> از <?php echo esc_html( sp_fa( $recipient_count ) ); ?></strong><span><?php echo esc_html( sp_fa( $read_percent ) ); ?>٪</span></div>
										<div class="sp-notify-progress" role="progressbar" aria-valuenow="<?php echo esc_attr( $read_percent ); ?>" aria-valuemin="0" aria-valuemax="100"><i style="width:<?php echo esc_attr( $read_percent ); ?>%"></i></div>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php else : ?>
				<div class="sp-notify-empty">
					<span><?php echo sp_icon( 'bell', 25 ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
					<strong>هنوز اعلانی ارسال نکردی</strong>
					<p>اولین پیامت رو از فرم بالا بفرست؛ گزارشش بعداً همین‌جا نمایش داده می‌شه.</p>
				</div>
			<?php endif; ?>
		</section>
	</div>

	<script>
	(function(){
		var segment=document.getElementById('sp-um-segment');
		var selected=document.getElementById('sp-um-selected');
		var search=document.getElementById('sp-um-user-search');
		var list=document.getElementById('sp-um-user-ids');
		if(segment&&selected){
			var toggle=function(){selected.hidden=segment.value!=='selected';};
			segment.addEventListener('change',toggle);
			toggle();
		}
		if(search&&list){
			search.addEventListener('input',function(){
				var term=search.value.toLowerCase().trim();
				Array.prototype.forEach.call(list.options,function(option){
					option.hidden=term!==''&&option.text.toLowerCase().indexOf(term)===-1;
				});
			});
		}
	})();
	</script>
	<?php
}
add_action( 'admin_menu', function () {
	add_submenu_page( 'soodpaz-overview', 'مدیریت کاربران', 'مدیریت کاربران', 'manage_options', 'soodpaz-users', 'sp_um_users_page' );
	add_submenu_page( 'soodpaz-overview', 'مرکز اعلان‌ها', 'مرکز اعلان‌ها', 'manage_options', 'soodpaz-notifications', 'sp_um_notifications_page' );
}, 99 );

/** ارسال فرم اعلان با کنترل سطح دسترسی و nonce. */
add_action( 'admin_post_sp_um_send_notification', function () {
	if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'دسترسی غیرمجاز.' ); }
	check_admin_referer( 'sp_um_send_notification' );
	$segment = sanitize_key( wp_unslash( $_POST['segment'] ?? 'all' ) );
	$ids_raw = isset( $_POST['user_ids'] ) ? (array) wp_unslash( $_POST['user_ids'] ) : array();
	$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids_raw ) ) ) );
	$result = sp_um_send_notification( wp_unslash( $_POST['title'] ?? '' ), wp_unslash( $_POST['body'] ?? '' ), wp_unslash( $_POST['url'] ?? '' ), $segment, $ids );
	$redirect = add_query_arg( array( 'page' => 'soodpaz-notifications', 'sp_sent' => is_wp_error( $result ) ? 0 : $result['sent'], 'sp_error' => is_wp_error( $result ) ? rawurlencode( $result->get_error_message() ) : '' ), admin_url( 'admin.php' ) );
	wp_safe_redirect( $redirect ); exit;
} );

/** بارگذاری فونت‌های واقعی برند در پیشخوان؛ استایل اصلی سایت فقط در فرانت‌اند لود می‌شود. */
add_action( 'admin_head', function () {
	if ( empty( $_GET['page'] ) || ! in_array( sanitize_key( $_GET['page'] ), array( 'soodpaz-users', 'soodpaz-notifications' ), true ) ) { return; }
	$vazir       = esc_url( SP_URI . '/assets/fonts/Vazirmatn-var.woff2' );
	$estedad_700 = esc_url( SP_URI . '/assets/fonts/Estedad-700.woff2' );
	$estedad_800 = esc_url( SP_URI . '/assets/fonts/Estedad-800.woff2' );
	echo '<style id="sp-um-brand-fonts">
		@font-face{font-family:"Vazirmatn";src:url("' . $vazir . '") format("woff2");font-style:normal;font-weight:100 900;font-display:swap}
		@font-face{font-family:"SP Display";src:url("' . $estedad_700 . '") format("woff2");font-style:normal;font-weight:500 700;font-display:swap}
		@font-face{font-family:"SP Display";src:url("' . $estedad_800 . '") format("woff2");font-style:normal;font-weight:800 900;font-display:swap}
		.sp-um-admin,.sp-um-admin *{font-family:"Vazirmatn",Tahoma,sans-serif!important;font-kerning:normal;-webkit-font-smoothing:antialiased;text-rendering:optimizeLegibility}
		.sp-um-admin h1,.sp-um-admin h2{font-family:"SP Display","Vazirmatn",Tahoma,sans-serif!important;font-weight:800}
	</style>';
}, 98 );

/** استایل بخش مدیریت و فرم نمایش زنگوله. */
add_action( 'admin_head', function () {
	if ( empty( $_GET['page'] ) || ! in_array( sanitize_key( $_GET['page'] ), array( 'soodpaz-users', 'soodpaz-notifications' ), true ) ) { return; }
	echo '<style>
	.sp-um-admin{font-family:Vazirmatn,Tahoma,sans-serif;max-width:1450px}.sp-um-admin h1,.sp-um-admin h2{font-family:Vazirmatn,Tahoma,sans-serif;font-weight:800}.sp-um-stats{display:flex;gap:12px;flex-wrap:wrap;margin:20px 0}.sp-um-stats>div{background:#fff;border:1px solid #e8e2d9;border-radius:14px;padding:14px 22px;min-width:145px}.sp-um-stats b{display:block;font-size:23px}.sp-um-stats span{color:#777}.sp-um-filter{display:flex;gap:9px;flex-wrap:wrap;margin:16px 0}.sp-um-table td{vertical-align:top;padding:13px 10px}.sp-um-table small{color:#777}.sp-um-badge{display:inline-block;padding:5px 10px;border-radius:20px;background:#eee}.sp-um-badge--pro{background:#e8f5ed;color:#216b42}.sp-um-badge--trial{background:#fff3dc;color:#875b15}.sp-um-badge--free{background:#eee;color:#555}.sp-um-actions{min-width:210px}.sp-um-actions>summary{cursor:pointer;color:#a8492b;font-weight:700}.sp-um-actions form{display:grid;gap:8px;padding:12px;margin:10px 0;border:1px solid #eee;border-radius:10px;background:#fff}.sp-um-actions label,.sp-um-compose label{display:grid;gap:5px}.sp-um-actions input,.sp-um-compose input,.sp-um-compose textarea,.sp-um-compose select{max-width:100%;width:100%;box-sizing:border-box}.sp-um-actions details ul{padding-right:18px}.sp-um-compose{max-width:760px;background:#fff;border:1px solid #e8e2d9;border-radius:16px;padding:22px;margin:20px 0;display:grid;gap:14px}.sp-um-compose h2{margin:0}.sp-um-compose label{font-weight:700}.sp-um-compose input,.sp-um-compose textarea,.sp-um-compose select{padding:9px 11px;border:1px solid #d8d2c9;border-radius:9px;font:inherit}.sp-um-compose [hidden]{display:none!important}
	</style>';
} );

/** طراحی اختصاصی مرکز اعلان‌ها در پیشخوان، هماهنگ با هویت بصری سودپز. */
add_action( 'admin_head', function () {
	if ( empty( $_GET['page'] ) || 'soodpaz-notifications' !== sanitize_key( $_GET['page'] ) ) { return; }
	echo '<style id="sp-notifications-admin-style">
		.sp-um-notifications{--n-ink:#3B2418;--n-muted:#897C72;--n-line:#EEE6DD;--n-paper:#FFF7EC;--n-saffron:#F2A33A;--n-green:#23704A;--n-red:#9E2F28;width:calc(100% - 48px);max-width:1450px;margin:28px auto 56px;color:var(--n-ink);font-family:"Vazirmatn",Tahoma,sans-serif}
		.sp-um-notifications *{box-sizing:border-box;font-family:"Vazirmatn",Tahoma,sans-serif}
		.sp-um-notifications h1,.sp-um-notifications h2,.sp-um-notifications h3{font-family:"SP Display","Vazirmatn",Tahoma,sans-serif;font-weight:800;letter-spacing:0}
		.sp-notify-hero{position:relative;isolation:isolate;display:flex;align-items:center;justify-content:space-between;gap:24px;min-height:174px;padding:30px 34px;margin:0 0 22px;overflow:hidden;border:1px solid #4d3428;border-radius:24px;background:linear-gradient(115deg,#3B2418 0%,#503326 64%,#6A402C 100%);box-shadow:0 14px 34px #3b24181c}
		.sp-notify-hero:before,.sp-notify-hero:after{position:absolute;z-index:-1;content:"";border-radius:50%;pointer-events:none}
		.sp-notify-hero:before{width:300px;height:300px;left:8%;top:-190px;border:1px solid #ffffff19;box-shadow:0 0 0 28px #ffffff08,0 0 0 58px #ffffff05}
		.sp-notify-hero:after{width:180px;height:180px;left:28%;bottom:-145px;background:#F2A33A12}
		.sp-notify-hero__copy{min-width:0}
		.sp-notify-eyebrow{display:inline-flex;align-items:center;gap:9px;color:#F5C47F;font-size:11px;font-weight:800}
		.sp-notify-eyebrow i{width:7px;height:7px;border-radius:50%;background:#F2A33A;box-shadow:0 0 0 4px #F2A33A20}
		.sp-notify-hero h1{margin:9px 0 7px;padding:0;color:#fff;font-size:30px;line-height:1.45;font-weight:900}
		.sp-notify-hero p{margin:0;color:#E9DCD1;font-size:13px;line-height:1.9}
		.sp-notify-hero__link{display:inline-flex;align-items:center;justify-content:center;gap:10px;flex-shrink:0;min-height:46px;padding:0 17px;border:1px solid #F7E5D2;border-radius:13px;background:#FFF7EC;color:#3B2418;text-decoration:none;font-size:12px;font-weight:800;transition:transform .18s,background .18s,box-shadow .18s}
		.sp-notify-hero__link:hover{transform:translateY(-2px);background:#fff;box-shadow:0 8px 22px #140b061c;color:#3B2418}
		.sp-notify-hero__link svg{width:18px;height:18px}
		.sp-notify-stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:15px;margin:0 0 22px}
		.sp-notify-stat{display:grid;grid-template-columns:42px 1fr;grid-template-rows:auto auto 1fr;align-items:center;column-gap:12px;min-height:126px;padding:18px 19px;border:1px solid #EDE5DC;border-radius:18px;background:#fff;box-shadow:0 5px 18px #3b241809}
		.sp-notify-stat__icon{grid-column:1;grid-row:1/4;display:grid;place-items:center;width:42px;height:42px;border-radius:14px}
		.sp-notify-stat__icon svg{width:20px;height:20px}
		.sp-notify-stat__icon--all{background:#F7F1E9;color:#805333}
		.sp-notify-stat__icon--read{background:#EAF4ED;color:#23704A}
		.sp-notify-stat__icon--unread{background:#FFF3DF;color:#A66A18}
		.sp-notify-stat__icon--recent{background:#F8ECEA;color:#9E2F28}
		.sp-notify-stat__label{grid-column:2;grid-row:1;color:#75675D;font-size:12px;font-weight:700}
		.sp-notify-stat strong{grid-column:2;grid-row:2;margin-top:3px;color:#3B2418;font-size:27px;font-weight:900;line-height:1.35;font-variant-numeric:tabular-nums}
		.sp-notify-stat small{grid-column:2;grid-row:3;align-self:end;margin-top:4px;color:#A09489;font-size:10px;line-height:1.7}
		.sp-notify-compose-card,.sp-notify-history{margin:0 0 22px;border:1px solid #EAE2D9;border-radius:20px;background:#fff;box-shadow:0 8px 28px #3b24180a}
		.sp-notify-section-head{display:flex;align-items:center;justify-content:space-between;gap:18px;padding:24px 26px 19px;border-bottom:1px solid #F1EBE5}
		.sp-notify-section-kicker{display:block;margin-bottom:5px;color:#B17A3B;font-size:10px;font-weight:850}
		.sp-notify-section-head h2{margin:0;color:#3B2418;font-size:20px;line-height:1.5}
		.sp-notify-section-head p{margin:5px 0 0;color:#93877D;font-size:11px}
		.sp-notify-section-mark{display:grid;place-items:center;width:44px;height:44px;border-radius:14px;background:#FFF3DF;color:#9B6427}
		.sp-notify-section-mark svg{width:22px;height:22px}
		.sp-notify-form{padding:24px 26px 22px}
		.sp-notify-form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:20px 18px}
		.sp-notify-field{display:grid;align-content:start;gap:8px;min-width:0}
		.sp-notify-field--full{grid-column:1/-1}
		.sp-notify-field>label,.sp-notify-selected__head label{display:flex;align-items:center;gap:8px;margin:0;color:#574538;font-size:12px;font-weight:800}
		.sp-notify-field>label span{padding:2px 7px;border-radius:20px;background:#FCEDE7;color:#A74732;font-size:9px;font-weight:800}
		.sp-notify-field>label em{color:#A09489;font-size:10px;font-style:normal;font-weight:500}
		.sp-notify-field input,.sp-notify-field textarea,.sp-notify-field select,.sp-notify-selected input,.sp-notify-selected select{width:100%;max-width:none;min-width:0;margin:0;padding:11px 13px;border:1px solid #E6DED5;border-radius:11px;background:#FCFAF7;color:#3B2418;font-size:12px;line-height:1.8;box-shadow:none;outline:0;transition:border-color .18s,box-shadow .18s}
		.sp-notify-field input,.sp-notify-field select{height:46px}
		.sp-notify-field textarea{min-height:132px;resize:vertical}
		.sp-notify-field input:focus,.sp-notify-field textarea:focus,.sp-notify-field select:focus,.sp-notify-selected input:focus,.sp-notify-selected select:focus{border-color:#D89A4B;box-shadow:0 0 0 3px #F2A33A20;outline:0}
		.sp-notify-field input::placeholder,.sp-notify-field textarea::placeholder,.sp-notify-selected input::placeholder{color:#B0A398}
		.sp-notify-field small,.sp-notify-selected>small{color:#A09489;font-size:10px;line-height:1.8}
		.sp-notify-selected{grid-column:1/-1;display:grid;gap:10px;padding:17px;border:1px solid #F0E3D3;border-radius:14px;background:#FFFCF7}
		.sp-notify-selected[hidden]{display:none!important}
		.sp-notify-selected__head{display:flex;align-items:center;justify-content:space-between;gap:12px}
		.sp-notify-selected__head>span{color:#9A8D82;font-size:10px}
		.sp-notify-selected select{height:auto;min-height:180px;background:#fff}
		.sp-notify-selected select option{padding:6px 8px}
		.sp-notify-form-footer{display:flex;align-items:center;justify-content:space-between;gap:18px;margin-top:22px;padding-top:18px;border-top:1px solid #F1EBE5}
		.sp-notify-form-footer p{display:flex;align-items:center;gap:7px;margin:0;color:#978A7F;font-size:10px}
		.sp-notify-form-footer p svg{flex:none;color:#B17A3B}
		.sp-notify-submit{display:inline-flex;align-items:center;justify-content:center;gap:9px;min-height:46px;padding:0 19px;border:1px solid #3B2418;border-radius:11px;background:#3B2418;color:#FFF7EC;font-size:12px;font-weight:800;cursor:pointer;transition:transform .18s,background .18s,box-shadow .18s}
		.sp-notify-submit:hover{transform:translateY(-1px);background:#563827;box-shadow:0 8px 18px #3b241822;color:#fff}
		.sp-notify-submit svg{width:17px;height:17px}
		.sp-notify-history{overflow:hidden}
		.sp-notify-section-head--history{border-bottom:0}
		.sp-notify-history-count{display:inline-flex;align-items:center;justify-content:center;min-height:31px;padding:0 12px;border:1px solid #F0E4D6;border-radius:30px;background:#FFF8EF;color:#8A5A2D;font-size:10px;font-weight:800;white-space:nowrap}
		.sp-notify-table-wrap{width:100%;overflow-x:auto;border-top:1px solid #F0EAE3}
		.sp-notify-table{width:100%;min-width:760px;margin:0;border:0;border-collapse:separate;border-spacing:0;background:#fff;box-shadow:none}
		.sp-notify-table thead th{height:48px;padding:0 20px;border:0;border-bottom:1px solid #EEE7DF;background:#FCFAF7;color:#8C7E73;text-align:right;font-size:10px;font-weight:800;white-space:nowrap}
		.sp-notify-table tbody td{padding:15px 20px;border:0;border-bottom:1px solid #F1ECE6;background:#fff;color:#51443A;vertical-align:middle;font-size:11px}
		.sp-notify-table tbody tr:last-child td{border-bottom:0}
		.sp-notify-table tbody tr:hover td{background:#FFFCF8}
		.sp-notify-message-cell{min-width:260px}
		.sp-notify-message-cell strong{display:block;margin-bottom:4px;color:#3B2418;font-size:12px;font-weight:850}
		.sp-notify-message-cell small,.sp-notify-table td small{display:block;color:#93877D;font-size:10px;line-height:1.8}
		.sp-notify-message-cell a{display:inline-block;margin-top:4px;color:#A65B36;text-decoration:none;font-size:9px;font-weight:800}
		.sp-notify-date{display:block;color:#5D4C3F;font-size:11px;font-weight:700;white-space:nowrap}
		.sp-notify-time{margin-top:3px}
		.sp-notify-number{color:#3B2418;font-size:13px;font-weight:850}
		.sp-notify-muted{display:inline!important;margin-right:4px}
		.sp-notify-readline{display:flex;justify-content:space-between;gap:10px;margin-bottom:7px;color:#796B60;font-size:10px;white-space:nowrap}
		.sp-notify-readline strong{color:#514236;font-weight:800}
		.sp-notify-progress{height:6px;overflow:hidden;border-radius:20px;background:#F0EBE5}
		.sp-notify-progress i{display:block;height:100%;border-radius:20px;background:linear-gradient(90deg,#23704A,#69A77D)}
		.sp-notify-empty{display:grid;justify-items:center;gap:8px;padding:42px 20px;text-align:center}
		.sp-notify-empty>span{display:grid;place-items:center;width:50px;height:50px;border-radius:16px;background:#FFF3DF;color:#A66A18}
		.sp-notify-empty strong{color:#4A382B;font-size:13px}
		.sp-notify-empty p{margin:0;color:#9B8D82;font-size:10px}
		.sp-notice-flash{margin:0 0 18px;padding:13px 16px;border:1px solid;border-radius:12px;font-size:12px;font-weight:700}
		.sp-notice-flash--success{border-color:#D5E9DA;background:#EFF8F1;color:#23704A}
		.sp-notice-flash--error{border-color:#F0D8D4;background:#FFF4F2;color:#9E2F28}
		@media(max-width:1200px){.sp-notify-stats{grid-template-columns:repeat(2,minmax(0,1fr))}}
		@media(max-width:782px){.sp-um-notifications{width:calc(100% - 24px);margin:16px auto 36px}.sp-notify-hero{align-items:flex-start;flex-direction:column;padding:23px;border-radius:18px}.sp-notify-hero h1{font-size:25px}.sp-notify-hero__link{width:100%}.sp-notify-section-head{padding:19px 17px 15px}.sp-notify-form{padding:18px 17px}.sp-notify-form-grid{grid-template-columns:1fr;gap:16px}.sp-notify-field--full,.sp-notify-selected{grid-column:1}.sp-notify-form-footer{align-items:stretch;flex-direction:column}.sp-notify-submit{width:100%}.sp-notify-history{border-radius:16px}}
		@media(max-width:420px){.sp-notify-stats{grid-template-columns:1fr 1fr;gap:9px}.sp-notify-stat{grid-template-columns:1fr;grid-template-rows:auto auto auto;gap:2px;min-height:112px;padding:13px}.sp-notify-stat__icon{grid-column:1;grid-row:1;width:32px;height:32px;margin-bottom:5px;border-radius:11px}.sp-notify-stat__label{grid-column:1;grid-row:2}.sp-notify-stat strong{grid-column:1;grid-row:3;font-size:23px}.sp-notify-stat small{display:none}.sp-notify-section-mark{width:38px;height:38px}.sp-notify-section-head h2{font-size:17px}.sp-notify-selected__head{align-items:flex-start;flex-direction:column}}
	</style>';
}, 99 );

/** استایل و اسکریپت فرانت‌اند صندوق اعلان. */
add_action( 'wp_enqueue_scripts', function () {
	if ( ! is_user_logged_in() || ( ! is_page( 'dashboard' ) && ! sp_um_login_notice_data() ) ) { return; }
	$js  = '/assets/js/notifications.js';
	wp_add_inline_style( 'sp-main', <<<'SP_INBOX_CSS'
.sp-inbox,.sp-inbox-toast{--inbox-ink:#3b2418;--inbox-muted:#6b5445;--inbox-accent:#913a22;--inbox-line:#e9dfd4;color:var(--inbox-ink)}
#sp-inbox-badge[hidden],.sp-inbox__action[hidden]{display:none!important}
.sp-rail .sp-rail__b #sp-inbox-badge{direction:ltr;flex:none;min-width:20px;padding-inline:5px;background:#9a3f26;color:#fff;font-weight:800}
.sp-inbox__head{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;margin-bottom:16px}
.sp-inbox__head h2{margin:0;display:flex;align-items:center;gap:8px}
.sp-inbox__head p{color:var(--inbox-muted);margin:4px 0 0;font-size:.9rem}
.sp-inbox__items{display:grid;gap:10px}
.sp-inbox__item{padding:14px;border:1px solid var(--inbox-line);border-radius:14px;background:#fff;min-width:0}
.sp-inbox__item.is-unread{background:#fff5ed;border-inline-start:3px solid #b95633}
.sp-inbox__item h3{font-size:1rem;line-height:1.65;margin:0;overflow-wrap:anywhere}
.sp-inbox__new{display:inline-block;margin-inline-start:8px;padding:1px 7px;border-radius:999px;background:#f7dfd0;color:var(--inbox-accent);font-size:.73rem}
.sp-inbox__body{color:var(--inbox-muted);white-space:pre-wrap;overflow-wrap:anywhere;margin:6px 0 12px;line-height:1.85}
.sp-inbox__meta{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.sp-inbox__meta time{margin-inline-end:auto;color:var(--inbox-muted);font-size:.78rem}
.sp-inbox__empty{text-align:center;margin:0;padding:20px 8px;color:var(--inbox-muted)}
.sp-inbox__action{display:inline-flex;justify-content:center;align-items:center;text-align:center;min-height:44px;padding:6px 12px;border:1px solid var(--inbox-line);border-radius:11px;background:#fff;color:var(--inbox-accent);font:inherit;font-size:.85rem;font-weight:700;line-height:1.45;text-decoration:none;cursor:pointer}
.sp-inbox__action--primary{background:var(--inbox-accent);border-color:var(--inbox-accent);color:#fff}
.sp-inbox__action:focus-visible{outline:2px solid var(--inbox-accent);outline-offset:3px}
.sp-inbox-toast[hidden]{display:none!important}
.sp-inbox-toast{position:fixed;top:calc(12px + env(safe-area-inset-top,0px));right:calc(12px + env(safe-area-inset-right,0px));z-index:1200;width:min(310px,calc(100% - 24px - env(safe-area-inset-right,0px)));box-sizing:border-box;display:grid;grid-template-columns:32px minmax(0,1fr) 44px;align-items:start;gap:9px;padding:11px 11px 11px 5px;background:#fffcf8;border:1px solid var(--inbox-line);border-inline-start:3px solid #b95633;border-radius:15px;box-shadow:0 7px 26px #39271924;text-align:start;animation:sp-inbox-toast-in .24s ease-out both}
.sp-inbox-toast.is-leaving{animation:sp-inbox-toast-out .18s ease-in both;pointer-events:none}
.sp-inbox-toast__icon{width:32px;height:32px;display:grid;place-items:center;background:#fae9de;color:var(--inbox-accent);border-radius:10px}
.sp-inbox-toast__copy{min-width:0;padding-block-start:1px}
.sp-inbox-toast__copy strong,.sp-inbox-toast__copy p{display:-webkit-box;-webkit-box-orient:vertical;overflow:hidden;overflow-wrap:anywhere}
.sp-inbox-toast__copy strong{-webkit-line-clamp:2;font-size:.88rem;line-height:1.5}
.sp-inbox-toast__copy p{-webkit-line-clamp:2;margin:3px 0 4px;color:var(--inbox-muted);font-size:.79rem;line-height:1.6}
.sp-inbox-toast__copy a{display:inline-block;color:var(--inbox-accent);text-decoration:underline;text-underline-offset:2px;font-size:.77rem;line-height:1.7;font-weight:750}
.sp-inbox-toast__close{width:44px;height:44px;display:grid;place-items:center;border:0;border-radius:9px;margin-block-start:-5px;background:transparent;color:var(--inbox-muted);cursor:pointer}
.sp-inbox-toast__close:hover{background:#f8ebe2;color:var(--inbox-ink)}
.sp-inbox-toast :focus-visible{outline:2px solid var(--inbox-accent);outline-offset:2px}
.sp-inbox-toast-live{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%);white-space:nowrap}
@keyframes sp-inbox-toast-in{from{transform:translateX(calc(100% + 20px));opacity:0}to{transform:translateX(0);opacity:1}}
@keyframes sp-inbox-toast-out{to{transform:translateX(calc(100% + 20px));opacity:0}}
@media(prefers-reduced-motion:reduce){.sp-inbox-toast,.sp-inbox-toast.is-leaving{animation:none}}
SP_INBOX_CSS
	);
	wp_enqueue_script( 'sp-notifications', SP_URI . $js, array(), filemtime( SP_DIR . $js ), true );
}, 40 );

add_action( 'admin_head', function () {
	if ( empty( $_GET['page'] ) || 'soodpaz-users' !== sanitize_key( $_GET['page'] ) ) { return; }
	echo '<style>
	.sp-um-admin{--um-ink:#3B2418;--um-muted:#897C72;--um-line:#EEE6DD;--um-paper:#FFF7EC;--um-saffron:#F2A33A;--um-green:#23704A;--um-red:#9E2F28;max-width:none;width:calc(100% - 48px);margin:28px auto 56px;color:var(--um-ink);font-family:Vazirmatn,Tahoma,sans-serif}
	.sp-um-admin *{box-sizing:border-box;font-family:"Vazirmatn",Tahoma,sans-serif!important;font-kerning:normal;-webkit-font-smoothing:antialiased;text-rendering:optimizeLegibility}
	.sp-um-admin h1,.sp-um-admin h2{font-family:"SP Display","Vazirmatn",Tahoma,sans-serif!important;font-weight:800;letter-spacing:0}
	.sp-um-admin h3,.sp-um-admin p{font-family:"Vazirmatn",Tahoma,sans-serif!important}
	.sp-um-admin h1{margin:8px 0 7px;padding:0;color:#fff;font-size:30px;line-height:1.45;font-weight:900;letter-spacing:-.7px}
	.sp-um-admin h2{margin:0;color:var(--um-ink);font-size:19px;font-weight:850}
	.sp-um-admin button,.sp-um-admin input,.sp-um-admin select{font-family:Vazirmatn,Tahoma,sans-serif}
	.sp-um-admin .notice{margin:0 0 18px;border-radius:12px;border-top:0;border-right:4px solid #23704A;box-shadow:0 4px 16px #3b24180a}
	.sp-um-admin .notice-error{border-right-color:#9E2F28}
	.sp-um-hero{position:relative;isolation:isolate;display:flex;align-items:center;justify-content:space-between;gap:24px;min-height:174px;padding:30px 34px;margin-bottom:22px;overflow:hidden;border:1px solid #4d3428;border-radius:24px;background:linear-gradient(115deg,#3B2418 0%,#503326 64%,#6A402C 100%);box-shadow:0 14px 34px #3b24181c}
	.sp-um-hero:before,.sp-um-hero:after{position:absolute;z-index:-1;content:"";border-radius:50%;pointer-events:none}
	.sp-um-hero:before{width:300px;height:300px;left:8%;top:-190px;border:1px solid #ffffff19;box-shadow:0 0 0 28px #ffffff08,0 0 0 58px #ffffff05}
	.sp-um-hero:after{width:180px;height:180px;left:28%;bottom:-145px;background:#F2A33A12}
	.sp-um-hero__copy{min-width:0}
	.sp-um-eyebrow{display:inline-flex;align-items:center;gap:8px;color:#F5C47F;font-size:11px;font-weight:800;letter-spacing:.3px}
	.sp-um-eyebrow i{width:7px;height:7px;border-radius:50%;background:#F2A33A;box-shadow:0 0 0 4px #F2A33A20}
	.sp-um-hero__copy p{margin:0;color:#E9DCD1;font-size:13px;line-height:1.9}
	.sp-um-primary-link{display:inline-flex;align-items:center;justify-content:center;gap:10px;flex-shrink:0;min-height:46px;padding:0 17px;border:1px solid #F7E5D2;border-radius:13px;background:#FFF7EC;color:#3B2418;text-decoration:none;font-size:12px;font-weight:800;transition:transform .18s,background .18s,box-shadow .18s}
	.sp-um-primary-link:hover{transform:translateY(-2px);background:#fff;box-shadow:0 8px 22px #140b061c;color:#3B2418}
	.sp-um-primary-link svg{width:18px;height:18px}
	.sp-um-stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:15px;margin:0 0 22px}
	.sp-um-stat{position:relative;display:grid;grid-template-columns:42px 1fr;grid-template-rows:auto auto 1fr;align-items:center;column-gap:12px;min-height:132px;padding:19px 20px;border:1px solid #EDE5DC;border-radius:18px;background:#fff;box-shadow:0 5px 18px #3b241809;transition:transform .18s,box-shadow .18s}
	.sp-um-stat:hover{transform:translateY(-2px);box-shadow:0 10px 24px #3b241812}
	.sp-um-stat__icon{grid-column:1;grid-row:1/4;display:grid;place-items:center;width:42px;height:42px;border-radius:14px;background:#F7F1E9;color:#6D4B35}
	.sp-um-stat__icon svg{width:21px;height:21px}
	.sp-um-stat__label{grid-column:2;grid-row:1;color:#75675D;font-size:12px;font-weight:700}
	.sp-um-stat strong{grid-column:2;grid-row:2;margin-top:3px;color:#3B2418;font-family:Vazirmatn,Tahoma,sans-serif;font-size:28px;font-weight:900;line-height:1.35;font-variant-numeric:tabular-nums}
	.sp-um-stat small{grid-column:2;grid-row:3;align-self:end;margin-top:4px;color:#A09489;font-size:10px}
	.sp-um-stat--pro .sp-um-stat__icon{background:#EAF4ED;color:#23704A}
	.sp-um-stat--trial .sp-um-stat__icon{background:#FFF3DF;color:#A66A18}
	.sp-um-stat--free .sp-um-stat__icon{background:#F2EFEC;color:#78685C}
	.sp-um-directory{overflow:visible;border:1px solid #EAE2D9;border-radius:20px;background:#fff;box-shadow:0 8px 28px #3b24180a}
	.sp-um-directory__head{display:flex;align-items:center;justify-content:space-between;gap:18px;padding:24px 25px 18px}
	.sp-um-directory__head p{margin:5px 0 0;color:#93877D;font-size:11px}
	.sp-um-total-pill{display:inline-flex;align-items:center;justify-content:center;min-height:31px;padding:0 12px;border:1px solid #F0E4D6;border-radius:30px;background:#FFF8EF;color:#8A5A2D;font-size:11px;font-weight:800;white-space:nowrap}
	.sp-um-toolbar{display:flex;align-items:center;justify-content:space-between;gap:14px;padding:0 25px 20px}
	.sp-um-search{display:flex;align-items:center;gap:10px;flex:1;max-width:560px;min-height:46px;padding:0 13px;border:1px solid #E8E0D7;border-radius:12px;background:#FCFAF7;color:#9B8B7D;transition:border-color .18s,box-shadow .18s}
	.sp-um-search:focus-within{border-color:#D89A4B;box-shadow:0 0 0 3px #F2A33A20}
	.sp-um-search svg{flex-shrink:0}
	.sp-um-search input{width:100%;min-width:0;height:42px;margin:0;padding:0;border:0!important;outline:0!important;box-shadow:none!important;background:transparent!important;color:#3B2418;font-size:12px}
	.sp-um-search input::placeholder{color:#A89C91}
	.sp-um-search>a{display:grid;place-items:center;width:24px;height:24px;border-radius:50%;background:#EEE6DD;color:#79695D;text-decoration:none;font-size:18px;line-height:1}
	.sp-um-toolbar__right{display:flex;align-items:center;gap:9px;flex-wrap:wrap}
	.sp-um-select{display:flex;align-items:center;gap:8px;color:#8B7D72;font-size:11px}
	.sp-um-select select{height:44px;min-width:140px;margin:0;padding:0 12px;border:1px solid #E8E0D7;border-radius:11px;background:#fff;color:#3B2418;font-size:12px}
	.sp-um-filter-btn{height:44px;padding:0 19px;border:1px solid #3B2418;border-radius:11px;background:#3B2418;color:#FFF7EC;font-size:12px;font-weight:800;cursor:pointer;transition:background .18s,transform .18s}
	.sp-um-filter-btn:hover{transform:translateY(-1px);background:#583827;color:#fff}
	.sp-um-reset{color:#9E2F28;text-decoration:none;font-size:11px;font-weight:700}
	.sp-um-reset:hover{color:#72231F}
	.sp-um-table-wrap{width:100%;overflow-x:auto;border-top:1px solid #F0EAE3}
	.sp-um-table{width:100%;min-width:990px;margin:0;border:0;border-collapse:separate;border-spacing:0;background:#fff;box-shadow:none}
	.sp-um-table thead th{height:50px;padding:0 20px;border:0;border-bottom:1px solid #EEE7DF;background:#FCFAF7;color:#8C7E73;text-align:right;font-size:10px;font-weight:800;white-space:nowrap}
	.sp-um-table thead th:first-child{padding-right:25px}
	.sp-um-table tbody td{padding:16px 20px;border:0;border-bottom:1px solid #F1ECE6;background:#fff;color:#51443A;vertical-align:middle;font-size:12px}
	.sp-um-table tbody tr:last-child td{border-bottom:0}
	.sp-um-table tbody tr{transition:background .16s}
	.sp-um-table tbody tr:hover td{background:#FFFCF8}
	.sp-um-table .sp-um-col-user{width:34%}
	.sp-um-table .sp-um-col-actions{width:170px}
	.sp-um-user{display:flex;align-items:center;gap:12px;min-width:250px}
	.sp-um-avatar{display:grid;place-items:center;flex-shrink:0;width:42px;height:42px;border:1px solid #F0D8B8;border-radius:14px;background:linear-gradient(145deg,#F9DDAF,#F4C6C2);color:#603A27;font-size:17px;font-weight:900}
	.sp-um-user__meta{display:grid;gap:3px;min-width:0}
	.sp-um-user__meta strong{overflow:hidden;color:#3B2418;font-size:12px;font-weight:850;text-overflow:ellipsis;white-space:nowrap}
	.sp-um-user__meta small{overflow:hidden;color:#8D8178;font-size:10px;text-overflow:ellipsis;white-space:nowrap;direction:ltr;text-align:right}
	.sp-um-user__meta small i{padding:0 5px;color:#C2B5A9;font-style:normal}
	.sp-um-user__meta>a{width:max-content;color:#A65B36;text-decoration:none;font-size:10px;font-weight:700}
	.sp-um-user__meta>a:hover{text-decoration:underline}
	.sp-um-joined{color:#76695F;font-size:11px;white-space:nowrap}
	.sp-um-badge{display:inline-flex;align-items:center;gap:7px;max-width:190px;padding:7px 11px;border:1px solid transparent;border-radius:30px;font-size:10px;font-weight:800;line-height:1.5;white-space:nowrap}
	.sp-um-badge i{width:6px;height:6px;border-radius:50%;background:currentColor}
	.sp-um-badge--pro{border-color:#D5E9DA;background:#EFF8F1;color:#23704A}
	.sp-um-badge--trial{border-color:#F3E2C2;background:#FFF7E9;color:#98651C}
	.sp-um-badge--free{border-color:#E9E3DD;background:#F7F5F2;color:#786B61}
	.sp-um-forced-note{display:block;margin-top:5px;color:#A18D7B;font-size:9px}
	.sp-um-expiry{display:block;color:#4E4137;font-size:11px;font-weight:800;white-space:nowrap}
	.sp-um-expiry--trial{color:#98651C}
	.sp-um-expiry-note{display:block;margin-top:4px;color:#9A8D82;font-size:10px}
	.sp-um-no-expiry{color:#B4AAA1;font-size:16px}
	.sp-um-action-cell{position:relative}
	.sp-um-actions{position:relative;min-width:145px}
	.sp-um-actions>summary{display:flex;align-items:center;justify-content:space-between;gap:8px;width:max-content;min-width:135px;padding:9px 11px;border:1px solid #F0D8B8;border-radius:10px;background:#FFF8EF;color:#80502E;cursor:pointer;list-style:none;font-size:10px;font-weight:800;transition:background .16s,border-color .16s}
	.sp-um-actions>summary::-webkit-details-marker{display:none}
	.sp-um-actions>summary:hover,.sp-um-actions[open]>summary{border-color:#E7B76E;background:#FFF0D9}
	.sp-um-actions>summary span{display:inline-flex;align-items:center;gap:6px}
	.sp-um-actions>summary>svg{transition:transform .16s}
	.sp-um-actions[open]>summary>svg{transform:rotate(180deg)}
	.sp-um-actions__panel{display:grid;gap:12px;width:310px;max-width:calc(100vw - 80px);margin-top:9px;padding:14px;border:1px solid #EAE1D8;border-radius:14px;background:#fff;box-shadow:0 12px 30px #3b24181c}
	.sp-um-actions__panel form{display:grid;gap:9px;margin:0;padding:13px;border:1px solid #EDE5DC;border-radius:11px;background:#FCFAF7}
	.sp-um-actions__panel form>b{color:#3B2418;font-size:11px;font-weight:850}
	.sp-um-actions__panel label{display:flex;align-items:center;justify-content:space-between;gap:8px;color:#76685E;font-size:10px;font-weight:700}
	.sp-um-actions__panel label span{display:flex;align-items:center;gap:6px}
	.sp-um-actions__panel input{width:100%;height:37px;min-width:0;margin:0;padding:0 10px;border:1px solid #E4DBD1;border-radius:8px;background:#fff;color:#3B2418;font-size:11px}
	.sp-um-actions__panel label input{width:78px;text-align:center}
	.sp-um-actions__panel input:focus{border-color:#D89A4B;outline:2px solid #F2A33A22;box-shadow:none}
	.sp-um-actions__panel button{min-height:37px;padding:0 12px;border:0;border-radius:8px;background:#23704A;color:#fff;font-size:10px;font-weight:800;cursor:pointer}
	.sp-um-actions__panel button:hover{background:#185B39}
	.sp-um-actions__panel .sp-um-free-form{border-color:#F0DAD5;background:#FFF9F7}
	.sp-um-actions__panel .sp-um-free-form>b{color:#8D3930}
	.sp-um-actions__panel .sp-um-free-form button{background:#9E2F28}
	.sp-um-actions__panel .sp-um-free-form button:hover{background:#7F251F}
	.sp-um-history{padding-top:2px}
	.sp-um-history>summary{color:#8C5C37;cursor:pointer;font-size:10px;font-weight:800}
	.sp-um-history ul{display:grid;gap:8px;margin:10px 0 0;padding:0;list-style:none}
	.sp-um-history li{display:grid;gap:3px;padding:9px;border-radius:8px;background:#F8F5F1}
	.sp-um-history li b{color:#4E3A2C;font-size:10px}
	.sp-um-history li span,.sp-um-history li small{color:#93877D;font-size:9px}
	.sp-um-no-history{margin:0;color:#9B8D82;font-size:10px}
	.sp-um-empty{display:grid;justify-items:center;gap:8px;padding:52px 20px;color:#9B8D82}
	.sp-um-empty svg{color:#D0B99F}
	.sp-um-empty b{color:#4A382B;font-size:14px}
	.sp-um-empty span{font-size:11px}
	.sp-um-empty a{margin-top:5px;color:#A65B36;text-decoration:none;font-size:11px;font-weight:800}
	.sp-um-table-footer{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:16px 24px;border-top:1px solid #F0EAE3;background:#FFFEFC;border-radius:0 0 20px 20px}
	.sp-um-table-footer>span{color:#978A7F;font-size:10px}
	.sp-um-pagination{display:flex;align-items:center;gap:5px}
	.sp-um-pagination a{display:grid;place-items:center;min-width:31px;height:31px;padding:0 8px;border:1px solid #EAE2D9;border-radius:8px;background:#fff;color:#715B49;text-decoration:none;font-size:10px;font-weight:700}
	.sp-um-pagination a:hover,.sp-um-pagination a.is-current{border-color:#3B2418;background:#3B2418;color:#FFF7EC}
	@media(max-width:1200px){.sp-um-stats{grid-template-columns:repeat(2,minmax(0,1fr))}.sp-um-toolbar{align-items:stretch;flex-direction:column}.sp-um-search{max-width:none}.sp-um-toolbar__right{justify-content:flex-start}}
	@media(max-width:782px){.sp-um-admin{width:calc(100% - 24px);margin:16px auto 36px}.sp-um-hero{align-items:flex-start;flex-direction:column;padding:23px;border-radius:18px}.sp-um-hero h1{font-size:25px}.sp-um-primary-link{width:100%}.sp-um-stats{gap:9px}.sp-um-stat{min-height:115px;padding:13px;grid-template-columns:34px 1fr;column-gap:9px}.sp-um-stat__icon{width:34px;height:34px;border-radius:11px}.sp-um-stat strong{font-size:23px}.sp-um-stat small{font-size:9px}.sp-um-directory{border-radius:16px}.sp-um-directory__head{padding:18px 16px 14px}.sp-um-toolbar{padding:0 16px 16px}.sp-um-toolbar__right{align-items:stretch}.sp-um-select{flex:1;justify-content:space-between}.sp-um-select select{flex:1;min-width:0}.sp-um-filter-btn{flex:0 0 auto}.sp-um-table-footer{align-items:flex-start;flex-direction:column;padding:14px 16px}.sp-um-table{min-width:900px}}
	@media(max-width:420px){.sp-um-stats{grid-template-columns:1fr 1fr}.sp-um-stat{grid-template-columns:1fr;grid-template-rows:auto auto auto;gap:2px}.sp-um-stat__icon{grid-column:1;grid-row:1;width:30px;height:30px;margin-bottom:5px}.sp-um-stat__label{grid-column:1;grid-row:2}.sp-um-stat strong{grid-column:1;grid-row:3}.sp-um-stat small{display:none}.sp-um-select{align-items:flex-start;flex-direction:column}.sp-um-select select{width:100%}}
</style>';
}, 99 );
