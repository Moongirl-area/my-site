<?php
/** فرم تماس و صندوق پشتیبانی خصوصی سودپز؛ سازگار با پیام‌های قبلی. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

add_action( 'init', function () {
	$caps = array_fill_keys( array( 'edit_post', 'read_post', 'delete_post', 'edit_posts', 'edit_others_posts', 'publish_posts', 'read_private_posts', 'delete_posts', 'delete_private_posts', 'delete_published_posts', 'delete_others_posts', 'edit_private_posts', 'edit_published_posts' ), 'manage_options' );
	$caps['create_posts'] = 'do_not_allow';
	register_post_type( 'sp_msg', array(
		'labels' => array( 'name' => 'پیام‌های پشتیبانی', 'singular_name' => 'پیام', 'menu_name' => 'پشتیبانی', 'edit_item' => 'مدیریت پیام' ),
		'public' => false, 'show_ui' => true, 'show_in_menu' => 'soodpaz',
		'supports' => array( 'title', 'editor' ), 'capabilities' => $caps, 'map_meta_cap' => false,
	) );
} );

function sp_contact_topics() {
	return array(
		'question' => 'سؤال درباره‌ی سودپز',
		'technical' => 'مشکل فنی یا ورود به حساب',
		'founders' => 'اشتراک پرو و پرداخت',
		'feature' => 'پیشنهاد امکان جدید',
		'teach' => 'همکاری (آموزشگاه، مربی، فروشنده‌ی مواد)',
		'other' => 'موضوع دیگه',
	);
}

function sp_support_statuses() {
	return array( 'new' => 'جدید', 'pending' => 'در انتظار پاسخ', 'answered' => 'پاسخ داده شده' );
}
function sp_support_status( $id ) {
	$s = get_post_meta( $id, '_sp_support_status', true );
	return isset( sp_support_statuses()[ $s ] ) ? $s : 'new';
}
function sp_support_owner( $id ) {
	return (int) get_post_meta( $id, '_sp_support_owner', true );
}
function sp_support_replies( $id ) {
	return array_values( array_filter( get_post_meta( $id, '_sp_support_reply', false ), 'is_array' ) );
}
function sp_support_post_text( $key ) {
	return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : '';
}
function sp_support_mobile( $value ) {
	return preg_match( '/^[+0-9۰-۹٠-٩() .-]+$/u', $value ) ? sp_norm_mobile( $value ) : '';
}
/** پیام‌های قبلی ممکن است ایمیل را در فیلد قدیمی راه ارتباط داشته باشند. */
function sp_support_email( $id ) {
	$email = get_post_meta( $id, '_sp_email', true );
	if ( is_email( $email ) ) { return sanitize_email( $email ); }
	$legacy = get_post_meta( $id, '_sp_mobile', true );
	return is_email( $legacy ) ? sanitize_email( $legacy ) : '';
}
function sp_support_phone( $id ) {
	$legacy = get_post_meta( $id, '_sp_mobile', true );
	return is_email( $legacy ) ? '' : (string) $legacy;
}

add_action( 'template_redirect', function () {
	if ( ! is_page( 'contact' ) ) { return; }
	if ( ! defined( 'DONOTCACHEPAGE' ) ) { define( 'DONOTCACHEPAGE', true ); }
	do_action( 'litespeed_control_set_nocache', 'Soodpaz support form nonce' );
	nocache_headers();
}, 0 );

add_filter( 'manage_sp_msg_posts_columns', function () {
	return array( 'cb' => '<input type="checkbox">', 'title' => 'نام', 'mobile' => 'ایمیل / موبایل', 'topic' => 'موضوع', 'sp_status' => 'وضعیت', 'date' => 'تاریخ' );
} );
add_action( 'manage_sp_msg_posts_custom_column', function ( $col, $id ) {
	if ( 'sp_status' === $col ) {
		$s = sp_support_status( $id );
		$colors = array( 'new' => '#a34825', 'pending' => '#795500', 'answered' => '#146343' );
		echo '<strong style="color:' . esc_attr( $colors[ $s ] ) . '">' . esc_html( sp_support_statuses()[ $s ] ) . '</strong>';
	} elseif ( 'mobile' === $col && sp_support_owner( $id ) ) {
		echo 'میز کار کاربر';
	} elseif ( 'mobile' === $col ) {
		$email = sp_support_email( $id ); $phone = sp_support_phone( $id );
		echo esc_html( $email ?: 'بدون ایمیل (پیام قدیمی)' );
		if ( $phone ) { echo '<br><small dir="ltr">' . esc_html( $phone ) . '</small>'; }
	} elseif ( 'topic' === $col ) {
		echo esc_html( get_post_meta( $id, '_sp_topic', true ) );
	}
}, 10, 2 );
add_action( 'restrict_manage_posts', function ( $type ) {
	if ( 'sp_msg' !== $type || ! current_user_can( 'manage_options' ) ) { return; }
	$selected = is_string( $_GET['sp_support_status'] ?? null ) ? sanitize_key( wp_unslash( $_GET['sp_support_status'] ) ) : '';
	echo '<select name="sp_support_status" aria-label="وضعیت پیام"><option value="">همه وضعیت‌ها</option>';
	foreach ( sp_support_statuses() as $key => $label ) {
		echo '<option value="' . esc_attr( $key ) . '"' . selected( $selected, $key, false ) . '>' . esc_html( $label ) . '</option>';
	}
	echo '</select>';
} );
add_action( 'pre_get_posts', function ( $query ) {
	if ( ! is_admin() || ! $query->is_main_query() || 'sp_msg' !== $query->get( 'post_type' ) || ! current_user_can( 'manage_options' ) ) { return; }
	$s = is_string( $_GET['sp_support_status'] ?? null ) ? sanitize_key( wp_unslash( $_GET['sp_support_status'] ) ) : '';
	if ( ! isset( sp_support_statuses()[ $s ] ) ) { return; }
	$clause = array( 'key' => '_sp_support_status', 'value' => $s );
	$query->set( 'meta_query', 'new' === $s ? array( 'relation' => 'OR', $clause, array( 'key' => '_sp_support_status', 'compare' => 'NOT EXISTS' ) ) : array( $clause ) );
} );

add_action( 'admin_post_nopriv_sp_contact', 'sp_handle_contact_form' );
add_action( 'admin_post_sp_contact', 'sp_handle_contact_form' );
function sp_support_redirect( $state ) {
	wp_safe_redirect( add_query_arg( 'sp', $state, sp_url( 'contact' ) ) . '#form', 303 );
	exit;
}
function sp_handle_contact_form() {
	if ( ! wp_verify_nonce( sanitize_text_field( sp_support_post_text( 'sp_nonce' ) ), 'sp_contact' ) ) { sp_support_redirect( 'expired' ); }
	if ( '' !== sp_support_post_text( 'website' ) ) { sp_support_redirect( 'sent' ); }

	$uid = get_current_user_id(); // فقط هویت نشست؛ ایمیل/موبایل مهمان هرگز به حساب وصل نمی‌شود.
	$name = $uid ? wp_get_current_user()->display_name : sanitize_text_field( sp_support_post_text( 'name' ) );
	$email_raw = $uid ? '' : trim( sp_support_post_text( 'email' ) );
	// فرم قدیمی فقط اگر راه ارتباط یک ایمیل معتبر باشد پذیرفته می‌شود.
	if ( ! $uid && ! isset( $_POST['email'] ) ) { $email_raw = trim( sp_support_post_text( 'reach' ) ); }
	$email = is_email( $email_raw ) && strlen( $email_raw ) <= 190 ? sanitize_email( $email_raw ) : '';
	$phone_raw = $uid ? '' : trim( sp_support_post_text( 'mobile' ) );
	$phone = $phone_raw ? sp_support_mobile( $phone_raw ) : '';
	$topic = sanitize_key( sp_support_post_text( 'topic' ) );
	$message = sanitize_textarea_field( sp_support_post_text( 'message' ) );
	$topics = sp_contact_topics();
	$topic_l = $topics[ $topic ] ?? $topics['other'];
	if ( '' === $name || mb_strlen( $name ) > 120 || ( ! $uid && ! $email ) || mb_strlen( $message ) < 5 || mb_strlen( $message ) > 4000 ) { sp_support_redirect( 'invalid' ); }
	if ( ! $uid && $phone_raw && ! $phone ) { sp_support_redirect( 'mobile_invalid' ); }

	$key = 'sp_support_rate_' . substr( wp_hash( $uid ? 'user:' . $uid : 'ip:' . ( $_SERVER['REMOTE_ADDR'] ?? '' ) ), 0, 32 );
	$count = (int) get_transient( $key );
	if ( $count >= 5 ) { sp_support_redirect( 'rate' ); }

	$id = wp_insert_post( array( 'post_type' => 'sp_msg', 'post_status' => 'private', 'post_title' => wp_slash( $name ), 'post_content' => wp_slash( $message ), 'post_author' => 0 ), true );
	if ( ! $id || is_wp_error( $id ) ) { sp_support_redirect( 'error' ); }
	$ok = update_post_meta( $id, '_sp_support_owner', $uid );
	if ( false === $ok ) { wp_delete_post( $id, true ); sp_support_redirect( 'error' ); }
	if ( false === update_post_meta( $id, '_sp_email', $email ) || false === update_post_meta( $id, '_sp_mobile', $phone ) || false === update_post_meta( $id, '_sp_topic', $topic_l ) || false === update_post_meta( $id, '_sp_support_status', 'new' ) ) {
		wp_delete_post( $id, true );
		sp_support_redirect( 'error' );
	}
	set_transient( $key, $count + 1, 10 * MINUTE_IN_SECONDS );
	wp_mail( get_option( 'admin_email' ), 'پیام جدید از سودپز: ' . $topic_l, 'پیام جدید در صندوق پشتیبانی ثبت شد:' . "\n" . admin_url( 'post.php?post=' . $id . '&action=edit' ) );
	sp_support_redirect( 'sent' );
}

/** اعلان مستقیم، بدون جست‌وجوی همه کاربران و بدون قراردادن محتوای خصوصی در پیش‌نمایش. */
function sp_support_notify( $uid ) {
	if ( ! $uid || ! get_userdata( $uid ) ) { return false; }
	global $wpdb;
	return false !== $wpdb->insert( sp_um_notifications_table(), array(
		'recipient_id' => $uid, 'title' => 'پشتیبانی سودپز پاسخ داد',
		'body' => 'پاسخ پیام خودت رو در میز کار، بخش پشتیبانی بخون.',
		'url' => sp_dash_url() . '#support', 'created_by' => get_current_user_id(),
		'created_at' => current_time( 'mysql' ), 'read_at' => null,
	), array( '%d', '%s', '%s', '%s', '%d', '%s', '%s' ) );
}

add_action( 'add_meta_boxes_sp_msg', function () {
	add_meta_box( 'sp_support_reply_box', 'پاسخ و پیگیری', 'sp_support_admin_box', 'sp_msg', 'normal', 'high' );
} );
function sp_support_admin_box( $post ) {
	if ( ! current_user_can( 'manage_options' ) ) { return; }
	$id = $post->ID;
	$uid = sp_support_owner( $id );
	$reach = sp_support_email( $id );
	wp_nonce_field( 'sp_support_reply_' . $id, 'sp_support_reply_nonce' );
	?>
	<p><strong>موضوع:</strong> <?php echo esc_html( get_post_meta( $id, '_sp_topic', true ) ); ?> · <strong>شماره پیام:</strong> <?php echo esc_html( sp_fa( $id ) ); ?></p>
	<p><strong>مسیر پاسخ:</strong> <?php echo $uid ? 'میز کار عضو + اعلان' : esc_html( $reach ?: 'بدون ایمیل (پیام قدیمی)' ); ?><?php if ( ! $uid && sp_support_phone( $id ) ) : ?> · موبایل: <bdi dir="ltr"><?php echo esc_html( sp_support_phone( $id ) ); ?></bdi><?php endif; ?></p>
	<div style="background:#f6f3ee;padding:12px;border-radius:8px;white-space:pre-wrap;overflow-wrap:anywhere"><?php echo esc_html( $post->post_content ); ?></div>
	<?php foreach ( sp_support_replies( $id ) as $reply ) : ?>
		<div style="border-inline-start:3px solid #149c98;padding:8px 12px;margin:12px 0;background:#f5faf8">
			<b><?php echo esc_html( $reply['at'] ?? '' ); ?> · <?php echo esc_html( $reply['channel'] ?? '' ); ?></b>
			<p style="white-space:pre-wrap;overflow-wrap:anywhere"><?php echo esc_html( $reply['body'] ?? '' ); ?></p>
		</div>
	<?php endforeach; ?>
	<p><label for="sp-support-status"><b>وضعیت</b></label><br><select id="sp-support-status" name="sp_support_status"><?php foreach ( sp_support_statuses() as $key => $label ) : ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( sp_support_status( $id ), $key ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select></p>
	<p><label for="sp-support-reply"><b>پاسخ جدید</b></label><textarea id="sp-support-reply" name="sp_support_reply" rows="5" maxlength="4000" class="widefat" placeholder="پاسخت رو بنویس…"></textarea></p>
	<?php if ( $uid ) : ?>
		<p>با دکمه زیر پاسخ در میز کار همین عضو ذخیره و اعلان ارسال می‌شود.</p>
	<?php elseif ( is_email( $reach ) ) : ?>
		<p>دکمه ارسال، پاسخ را به ایمیل ثبت‌شده می‌فرستد. قبول پیام توسط سرویس ایمیل به معنی تضمین تحویل نیست.</p>
	<?php else : ?>
		<p>این پیام قدیمی ایمیل ندارد؛ فعلاً امکان ارسال پاسخ از سایت نیست. فقط اگر قبلاً خارج از سایت پاسخ داده‌ای، متن را به‌عنوان سابقه ثبت کن.</p>
	<?php endif; ?>
	<p><button type="submit" class="button button-primary" name="sp_support_send" value="1"><?php echo $uid || is_email( $reach ) ? 'ارسال پاسخ' : 'ثبت پاسخ ارسال‌شده'; ?></button> <span class="description">برای تغییر وضعیت بدون ارسال، دکمه به‌روزرسانی وردپرس را بزن.</span></p>
	<?php
}

add_action( 'save_post_sp_msg', function ( $id, $post ) {
	if ( wp_is_post_revision( $id ) || wp_is_post_autosave( $id ) || ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( sanitize_text_field( sp_support_post_text( 'sp_support_reply_nonce' ) ), 'sp_support_reply_' . $id ) ) { return; }
	$status = sanitize_key( sp_support_post_text( 'sp_support_status' ) );
	if ( ! isset( sp_support_statuses()[ $status ] ) ) { return; }
	if ( '1' !== sp_support_post_text( 'sp_support_send' ) ) { update_post_meta( $id, '_sp_support_status', $status ); return; }
	$body = sanitize_textarea_field( sp_support_post_text( 'sp_support_reply' ) );
	$result = 'invalid';
	if ( mb_strlen( $body ) > 0 && mb_strlen( $body ) <= 4000 ) {
		$uid = sp_support_owner( $id );
		$reach = sp_support_email( $id );
		// جلوگیری از ارسال تکراری همان پاسخ در بازفرستادن فرم.
		$hash = hash( 'sha256', $id . '|' . sp_support_post_text( 'sp_support_reply_nonce' ) . '|' . $body );
		$prior = get_post_meta( $id, '_sp_support_reply_key', true );
		if ( $hash === $prior ) { $result = 'duplicate'; }
		elseif ( $uid && ! get_userdata( $uid ) ) { $result = 'failed'; }
		else {
			$channel = $uid ? 'میز کار' : ( is_email( $reach ) ? 'ایمیل' : 'پاسخ دستی' );
			$entry = array( 'body' => $body, 'at' => current_time( 'mysql' ), 'channel' => $channel );
			$record = add_post_meta( $id, '_sp_support_reply', wp_slash( $entry ) );
			if ( ! $record ) { $result = 'failed'; }
			elseif ( ! $uid && is_email( $reach ) && ! wp_mail( $reach, 'پاسخ پشتیبانی سودپز', $body ) ) {
				delete_metadata_by_mid( 'post', $record );
				$result = 'failed';
			} else {
				update_post_meta( $id, '_sp_support_reply_key', $hash );
				update_post_meta( $id, '_sp_support_status', 'answered' );
				$result = $uid && ! sp_support_notify( $uid ) ? 'notice_failed' : 'sent';
			}
		}
	}
	add_filter( 'redirect_post_location', function ( $url ) use ( $result ) { return add_query_arg( 'sp_reply', $result, $url ); } );
}, 10, 2 );

add_action( 'admin_notices', function () {
	if ( ! current_user_can( 'manage_options' ) || ! is_string( $_GET['sp_reply'] ?? null ) ) { return; }
	$messages = array( 'invalid' => 'متن پاسخ را کامل وارد کن.', 'failed' => 'ارسال یا ذخیره پاسخ موفق نبود. دوباره امتحان کن.', 'duplicate' => 'این پاسخ قبلاً ثبت شده است.', 'notice_failed' => 'پاسخ ذخیره شد، اما اعلان ارسال نشد.', 'sent' => 'پاسخ ثبت شد.' );
	$s = sanitize_key( wp_unslash( $_GET['sp_reply'] ) );
	if ( isset( $messages[ $s ] ) ) { echo '<div class="notice notice-' . ( 'sent' === $s ? 'success' : 'warning' ) . ' is-dismissible"><p>' . esc_html( $messages[ $s ] ) . '</p></div>'; }
} );

/** محتوای خصوصی فقط در میز کار صاحب پیام. */
function sp_support_render_inbox() {
	$uid = get_current_user_id();
	if ( ! $uid ) { return; }
	$page = max( 1, min( 10000, is_scalar( $_GET['support_page'] ?? null ) ? absint( $_GET['support_page'] ) : 1 ) );
	$q = new WP_Query( array( 'post_type' => 'sp_msg', 'post_status' => 'private', 'posts_per_page' => 15, 'paged' => $page, 'meta_key' => '_sp_support_owner', 'meta_value' => $uid, 'orderby' => 'date', 'order' => 'DESC' ) );
	?>
	<div class="sp-support-inbox">
		<header><div><h2>پشتیبانی سودپز</h2><p>پیام‌ها و جواب‌های تیم سودپز، فقط برای خودت.</p></div><a class="sp-btn sp-btn--coral sp-btn--sm" href="<?php echo esc_url( sp_url( 'contact' ) . '#form' ); ?>">پیام جدید</a></header>
		<?php if ( ! $q->posts ) : ?><div class="sp-support-empty"><?php echo sp_icon( 'book', 32 ); ?><h3>هنوز پیامی نداری</h3><p>اگه سوالی داشتی، همین‌جا کنارتم.</p><a href="<?php echo esc_url( sp_url( 'contact' ) . '#form' ); ?>">ارسال اولین پیام ←</a></div><?php endif; ?>
		<?php foreach ( $q->posts as $ticket ) : if ( sp_support_owner( $ticket->ID ) !== $uid ) { continue; } $s = sp_support_status( $ticket->ID ); ?>
			<article class="sp-support-ticket">
				<div class="sp-support-ticket__head"><b><?php echo esc_html( get_post_meta( $ticket->ID, '_sp_topic', true ) ?: 'پیام پشتیبانی' ); ?></b><span class="sp-support-status is-<?php echo esc_attr( $s ); ?>"><?php echo esc_html( 'new' === $s ? 'در انتظار بررسی' : sp_support_statuses()[ $s ] ); ?></span></div>
				<small>پیام <?php echo esc_html( sp_fa( $ticket->ID ) ); ?> · <?php echo esc_html( get_the_date( '', $ticket ) ); ?></small>
				<p class="sp-support-text"><?php echo esc_html( $ticket->post_content ); ?></p>
				<?php foreach ( sp_support_replies( $ticket->ID ) as $reply ) : ?><div class="sp-support-answer"><b><?php echo sp_icon( 'check', 17 ); ?> پاسخ سودپز</b><p class="sp-support-text"><?php echo esc_html( $reply['body'] ?? '' ); ?></p></div><?php endforeach; ?>
			</article>
		<?php endforeach; ?>
		<?php if ( $q->max_num_pages > 1 ) : ?><nav aria-label="صفحات پیام‌ها" class="sp-support-pages"><?php if ( $page > 1 ) : ?><a href="<?php echo esc_url( add_query_arg( 'support_page', $page - 1, sp_dash_url() ) . '#support' ); ?>">صفحه قبل</a><?php endif; ?><?php if ( $page < $q->max_num_pages ) : ?><a href="<?php echo esc_url( add_query_arg( 'support_page', $page + 1, sp_dash_url() ) . '#support' ); ?>">صفحه بعد</a><?php endif; ?></nav><?php endif; ?>
	</div>
	<?php
}
