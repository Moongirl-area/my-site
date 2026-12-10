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

/** API صندوق اعلان کاربر. */
add_action( 'rest_api_init', function () {
	register_rest_route( 'soodpaz/v1', '/notifications', array(
		'methods' => 'GET',
		'permission_callback' => function () { return is_user_logged_in(); },
		'callback' => function () {
			global $wpdb;
			$uid = get_current_user_id();
			$table = sp_um_notifications_table();
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id,title,body,url,created_at,read_at FROM {$table} WHERE recipient_id = %d ORDER BY id DESC LIMIT 30", $uid ), ARRAY_A );
			$unread = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE recipient_id = %d AND read_at IS NULL", $uid ) );
			return rest_ensure_response( array( 'items' => $rows, 'unread' => $unread ) );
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

/** زنگوله اعلان در هدر تمام صفحات اعضا. */
add_action( 'wp_footer', function () {
	if ( ! is_user_logged_in() || is_admin() ) { return; }
	$endpoint = rest_url( 'soodpaz/v1/notifications' );
	$nonce = wp_create_nonce( 'wp_rest' );
	?>
	<div class="sp-notify" id="sp-notify" data-endpoint="<?php echo esc_url( $endpoint ); ?>" data-nonce="<?php echo esc_attr( $nonce ); ?>">
		<button class="sp-notify__bell" type="button" aria-label="اعلان‌ها" aria-expanded="false"><?php echo sp_icon( 'bell', 20 ); ?><i class="sp-notify__count" hidden>0</i></button>
		<section class="sp-notify__panel" hidden aria-label="اعلان‌های من">
			<header><b>اعلان‌های من</b><button type="button" class="sp-notify__all">همه خوانده شد</button></header>
			<div class="sp-notify__items"><p class="sp-notify__empty">در حال دریافت اعلان‌ها…</p></div>
		</section>
	</div>
	<?php
}, 99 );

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
	global $wpdb; $table = sp_um_notifications_table();
	$recent = $wpdb->get_results( "SELECT title,body,url,created_at,COUNT(*) AS recipients,SUM(read_at IS NOT NULL) AS readers FROM {$table} GROUP BY title,body,url,created_at ORDER BY MAX(id) DESC LIMIT 30", ARRAY_A );
	?>
	<div class="wrap sp-um-admin" dir="rtl"><?php if ( isset( $_GET['sp_error'] ) && '' !== (string) $_GET['sp_error'] ) : ?><div class="notice notice-error"><p><?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['sp_error'] ) ) ); ?></p></div><?php elseif ( isset( $_GET['sp_sent'] ) && absint( $_GET['sp_sent'] ) > 0 ) : ?><div class="notice notice-success"><p>اعلان برای <?php echo esc_html( sp_fa( absint( $_GET['sp_sent'] ) ) ); ?> کاربر ثبت شد.</p></div><?php endif; ?><h1>مرکز اعلان‌های سودپز</h1><p>اعلان‌ها داخل زنگوله‌ی حساب کاربری نمایش داده می‌شن؛ کاربر آفلاین هم دفعه بعد آن‌ها رو می‌بینه.</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sp-um-compose"><?php wp_nonce_field( 'sp_um_send_notification' ); ?><input type="hidden" name="action" value="sp_um_send_notification">
			<h2>ارسال اعلان جدید</h2><label>عنوان اعلان<input type="text" name="title" maxlength="190" required></label><label>متن اعلان<textarea name="body" rows="4" required></textarea></label><label>لینک (اختیاری)<input type="url" name="url" placeholder="https://soodpaz.com/..."></label>
			<label>مخاطبان<select name="segment" id="sp-um-segment"><option value="all">همه کاربران</option><option value="pro">فقط پرو</option><option value="free">فقط رایگان</option><option value="trial">فقط آزمایشی</option><option value="expires7">پرو با حداکثر ۷ روز تا انقضا</option><option value="expires30">پرو با حداکثر ۳۰ روز تا انقضا</option><option value="active30">فعال در ۳۰ روز اخیر</option><option value="inactive30">بدون فعالیت در ۳۰ روز اخیر</option><option value="new30">عضویت در ۳۰ روز اخیر</option><option value="selected">کاربران انتخابی (شناسه‌ها)</option></select></label>
			<div id="sp-um-selected" hidden><label>انتخاب کاربران</label><input type="search" id="sp-um-user-search" placeholder="جست‌وجوی کاربر در فهرست"><select name="user_ids[]" id="sp-um-user-ids" multiple size="8" style="min-height:180px"><?php foreach ( get_users( array( 'number' => 5000, 'orderby' => 'display_name', 'order' => 'ASC' ) ) as $recipient ) : if ( user_can( $recipient, 'manage_options' ) ) { continue; } ?><option value="<?php echo (int) $recipient->ID; ?>"><?php echo esc_html( $recipient->display_name . ' — ' . $recipient->user_email ); ?></option><?php endforeach; ?></select><small>برای انتخاب چند نفر، کلید Ctrl (در مک Cmd) رو نگه دار.</small></div>
			<p><button class="button button-primary button-hero">ارسال اعلان</button></p>
		</form>
		<h2>اعلان‌های ارسال‌شده</h2><table class="widefat striped"><thead><tr><th>عنوان</th><th>تاریخ</th><th>گیرندگان</th><th>خوانده‌شده</th></tr></thead><tbody><?php if ( ! $recent ) : ?><tr><td colspan="4">هنوز اعلانی ارسال نشده.</td></tr><?php endif; ?><?php foreach ( $recent as $r ) : ?><tr><td><b><?php echo esc_html( $r['title'] ); ?></b><br><small><?php echo esc_html( wp_trim_words( $r['body'], 18 ) ); ?></small></td><td><?php echo esc_html( $r['created_at'] ); ?></td><td><?php echo esc_html( sp_fa( $r['recipients'] ) ); ?></td><td><?php echo esc_html( sp_fa( $r['readers'] ) ); ?></td></tr><?php endforeach; ?></tbody></table>
	</div>
	<script>(function(){var s=document.getElementById('sp-um-segment'),u=document.getElementById('sp-um-selected'),q=document.getElementById('sp-um-user-search'),list=document.getElementById('sp-um-user-ids');if(s&&u){var f=function(){u.hidden=s.value!=='selected';};s.addEventListener('change',f);f();}if(q&&list){q.addEventListener('input',function(){var term=q.value.toLowerCase();Array.prototype.forEach.call(list.options,function(o){o.hidden=term!==''&&o.text.toLowerCase().indexOf(term)===-1;});});}})();</script>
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

/** استایل بخش مدیریت و فرم نمایش زنگوله. */
add_action( 'admin_head', function () {
	if ( empty( $_GET['page'] ) || ! in_array( sanitize_key( $_GET['page'] ), array( 'soodpaz-users', 'soodpaz-notifications' ), true ) ) { return; }
	echo '<style>
	.sp-um-admin{font-family:Vazirmatn,Tahoma,sans-serif;max-width:1450px}.sp-um-admin h1,.sp-um-admin h2{font-family:Vazirmatn,Tahoma,sans-serif;font-weight:800}.sp-um-stats{display:flex;gap:12px;flex-wrap:wrap;margin:20px 0}.sp-um-stats>div{background:#fff;border:1px solid #e8e2d9;border-radius:14px;padding:14px 22px;min-width:145px}.sp-um-stats b{display:block;font-size:23px}.sp-um-stats span{color:#777}.sp-um-filter{display:flex;gap:9px;flex-wrap:wrap;margin:16px 0}.sp-um-table td{vertical-align:top;padding:13px 10px}.sp-um-table small{color:#777}.sp-um-badge{display:inline-block;padding:5px 10px;border-radius:20px;background:#eee}.sp-um-badge--pro{background:#e8f5ed;color:#216b42}.sp-um-badge--trial{background:#fff3dc;color:#875b15}.sp-um-badge--free{background:#eee;color:#555}.sp-um-actions{min-width:210px}.sp-um-actions>summary{cursor:pointer;color:#a8492b;font-weight:700}.sp-um-actions form{display:grid;gap:8px;padding:12px;margin:10px 0;border:1px solid #eee;border-radius:10px;background:#fff}.sp-um-actions label,.sp-um-compose label{display:grid;gap:5px}.sp-um-actions input,.sp-um-compose input,.sp-um-compose textarea,.sp-um-compose select{max-width:100%;width:100%;box-sizing:border-box}.sp-um-actions details ul{padding-right:18px}.sp-um-compose{max-width:760px;background:#fff;border:1px solid #e8e2d9;border-radius:16px;padding:22px;margin:20px 0;display:grid;gap:14px}.sp-um-compose h2{margin:0}.sp-um-compose label{font-weight:700}.sp-um-compose input,.sp-um-compose textarea,.sp-um-compose select{padding:9px 11px;border:1px solid #d8d2c9;border-radius:9px;font:inherit}.sp-um-compose [hidden]{display:none!important}
	</style>';
} );

/** استایل پنل اعلان کاربر در فرانت‌اند. */
add_action( 'wp_head', function () {
	if ( ! is_user_logged_in() ) { return; }
	echo '<style>
	.sp-notify{position:fixed;right:22px;bottom:22px;display:inline-flex;z-index:99999}.sp-notify__bell{position:relative;width:50px;height:50px;border:1px solid #e8e0d6;border-radius:50%;background:#fff;color:#3b2418;display:grid;place-items:center;cursor:pointer;box-shadow:0 8px 26px #33251b30}.sp-notify__count{position:absolute;top:-3px;left:-3px;min-width:18px;height:18px;padding:0 4px;border-radius:20px;background:#e75f36;color:#fff;font:700 11px/18px Vazirmatn,Tahoma,sans-serif}.sp-notify__panel{position:absolute;top:50px;left:0;width:min(360px,calc(100vw - 28px));max-height:430px;overflow:auto;background:#fff;border:1px solid #e8e0d6;border-radius:16px;box-shadow:0 18px 50px #33251b24;color:#252525}.sp-notify__panel[hidden]{display:none}.sp-notify__panel header{position:sticky;top:0;background:#fff;padding:13px 15px;border-bottom:1px solid #eee;display:flex;justify-content:space-between}.sp-notify__all{border:0;background:none;color:#b24b2b;cursor:pointer;font:inherit;font-size:12px}.sp-notify__items{padding:8px}.sp-notify__item{padding:12px;border-radius:10px;border-bottom:1px solid #f0ece7}.sp-notify__item.is-unread{background:#fff7f1}.sp-notify__item b{display:block;font-size:13px}.sp-notify__item p{margin:5px 0;font-size:12.5px;line-height:1.8;color:#666;white-space:pre-line}.sp-notify__item a{font-size:12px;color:#c4512e;font-weight:700}.sp-notify__item time{display:block;font-size:10px;color:#999;margin-top:5px}.sp-notify__empty{padding:18px;text-align:center;color:#888;font-size:13px}
	</style>';
}, 50 );

/** اسکریپت زنگوله اعلان؛ داده‌ها فقط از API همان حساب کاربر خوانده می‌شود. */
add_action( 'wp_enqueue_scripts', function () {
	if ( ! is_user_logged_in() ) { return; }
	$path = SP_DIR . '/assets/js/notifications.js';
	wp_enqueue_script( 'sp-notifications', SP_URI . '/assets/js/notifications.js', array(), file_exists( $path ) ? filemtime( $path ) : SP_VERSION, true );
}, 40 );
