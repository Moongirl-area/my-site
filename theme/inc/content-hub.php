<?php
/**
 * Soodpaz content hub: Telegram publishing with explicit approval by default.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function sp_tg_config() {
    return wp_parse_args( get_option( 'sp_tg_config', array() ), array(
        'enabled' => 0, 'mode' => 'review', 'channel' => '@soodpazapp',
    ) );
}
function sp_tg_token() {
    return defined( 'SP_TELEGRAM_BOT_TOKEN' ) ? trim( (string) SP_TELEGRAM_BOT_TOKEN ) : trim( (string) get_option( 'sp_tg_token', '' ) );
}
function sp_tg_api( $method, $body = array() ) {
    $token = sp_tg_token();
    if ( ! preg_match( '/^\d+:[A-Za-z0-9_-]+$/D', $token ) ) {
        return new WP_Error( 'config', 'توکن ربات تنظیم نشده یا نامعتبر است.' );
    }
    $r = wp_remote_post( 'https://api.telegram.org/bot' . $token . '/' . $method, array(
        'timeout' => 25, 'redirection' => 0,
        'headers' => array( 'Content-Type' => 'application/json' ),
        'body' => wp_json_encode( $body ),
    ) );
    // Never log remote transport error details: they may contain the token.
    if ( is_wp_error( $r ) ) {
        return new WP_Error( 'uncertain', 'ارتباط با تلگرام قطع شد؛ قبل از ارسال مجدد کانال را بررسی کن.' );
    }
    $data = json_decode( wp_remote_retrieve_body( $r ), true );
    if ( ! is_array( $data ) || ! isset( $data['ok'] ) ) {
        return new WP_Error( 'uncertain', 'پاسخ تلگرام نامشخص است؛ کانال را بررسی کن.' );
    }
    if ( ! $data['ok'] ) {
        return new WP_Error( 'rejected', 'تلگرام درخواست را نپذیرفت. کد: ' . absint( $data['error_code'] ?? 0 ) );
    }
    return $data['result'] ?? array();
}
function sp_tg_plain( $s ) {
    return trim( preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( strip_shortcodes( (string) $s ), true ), ENT_QUOTES, 'UTF-8' ) ) );
}
function sp_tg_cut( $s, $n ) {
    if ( function_exists( 'mb_substr' ) ) { return mb_substr( $s, 0, $n, 'UTF-8' ); }
    preg_match_all( '/./us', $s, $m );
    return implode( '', array_slice( $m[0], 0, $n ) );
}
function sp_tg_caption( $id ) {
    $p = get_post( $id );
    if ( ! $p ) { return ''; }
    $summary = sp_tg_plain( $p->post_excerpt );
    if ( ! $summary ) {
        $parts = (array) get_post_meta( $id, '_sp_summary', true );
        $summary = sp_tg_plain( implode( ' ', array_filter( $parts, 'is_string' ) ) );
    }
    if ( ! $summary ) { $summary = sp_tg_plain( $p->post_content ); }
    return sp_tg_cut( sp_tg_plain( $p->post_title ), 140 ) . "\n\n" .
        sp_tg_cut( $summary, 290 ) . "\n\nمطالعه کامل مقاله در سایت سودپز 👇\n" .
        "بپز، بفروش، ضرر نکن ❤️";
}
function sp_tg_link( $id ) {
    return add_query_arg( array( 'utm_source'=>'telegram', 'utm_medium'=>'social', 'utm_campaign'=>'blog' ), get_permalink( $id ) );
}
function sp_tg_state( $id ) {
    return (string) get_post_meta( $id, '_sp_tg_state', true );
}
function sp_tg_enqueue( $new, $old, $post ) {
    $cfg = sp_tg_config();
    if ( 'post' !== $post->post_type || 'publish' !== $new || 'publish' === $old || ! $cfg['enabled'] || 'manual' === $cfg['mode'] || sp_tg_state( $post->ID ) ) { return; }
    // Importer assigns the image and metadata AFTER the status transition.
    // Wait for a later request before preparing or sending.
    add_post_meta( $post->ID, '_sp_tg_state', 'pending', true );
    if ( 'auto' === $cfg['mode'] && ! wp_next_scheduled( 'sp_tg_dispatch', array( $post->ID ) ) ) {
        wp_schedule_single_event( time() + 120, 'sp_tg_dispatch', array( $post->ID ) );
    }
}
add_action( 'transition_post_status', 'sp_tg_enqueue', 10, 3 );
add_action( 'sp_tg_dispatch', function( $id ) {
    $cfg = sp_tg_config();
    if ( $cfg['enabled'] && 'auto' === $cfg['mode'] && 'pending' === sp_tg_state( $id ) ) {
        sp_tg_send( $id );
    }
} );
function sp_tg_send( $id ) {
    $id = absint( $id );
    $cfg = sp_tg_config();
    $post = get_post( $id );
    if ( ! $cfg['enabled'] || ! $post || 'post' !== $post->post_type || 'publish' !== $post->post_status ) {
        return new WP_Error( 'invalid', 'اتصال غیرفعال است یا مقاله منتشر نشده است.' );
    }
    if ( in_array( sp_tg_state( $id ), array( 'sent', 'sending', 'uncertain' ), true ) || get_post_meta( $id, '_sp_tg_message_id', true ) ) {
        return new WP_Error( 'duplicate', 'این مقاله قبلاً ارسال شده یا وضعیت ارسال آن نیاز به بررسی دارد.' );
    }
    // Atomic option lock prevents concurrent sends across requests.
    $lock = 'sp_tg_lock_' . $id;
    if ( ! add_option( $lock, time(), '', 'no' ) ) { return new WP_Error( 'locked', 'ارسال در حال انجام است؛ کانال را بررسی کن.' ); }
    try {
        if ( in_array( sp_tg_state( $id ), array( 'sent', 'sending', 'uncertain' ), true ) || get_post_meta( $id, '_sp_tg_message_id', true ) ) {
            return new WP_Error( 'duplicate', 'ارسال تکراری متوقف شد.' );
        }
        $caption = get_post_meta( $id, '_sp_tg_caption', true );
        if ( '' === $caption ) { $caption = sp_tg_caption( $id ); }
        $image = get_the_post_thumbnail_url( $id, 'full' );
        if ( ! $image ) {
            update_post_meta( $id, '_sp_tg_state', 'failed' );
            update_post_meta( $id, '_sp_tg_error', 'عکس شاخص موجود نیست.' );
            return new WP_Error( 'image', 'عکس شاخص موجود نیست.' );
        }
        $body = array( 'chat_id' => $cfg['channel'], 'photo' => $image,
            'caption' => sp_tg_cut( $caption, 480 ),
            'reply_markup' => array( 'inline_keyboard' => array( array( array(
                'text' => 'مطالعه کامل مقاله', 'url' => sp_tg_link( $id ),
            ) ) ) ),
        );
        update_post_meta( $id, '_sp_tg_state', 'sending' );
        $result = sp_tg_api( 'sendPhoto', $body );
        if ( is_wp_error( $result ) ) {
            update_post_meta( $id, '_sp_tg_state', 'uncertain' === $result->get_error_code() ? 'uncertain' : 'failed' );
            update_post_meta( $id, '_sp_tg_error', $result->get_error_message() );
            return $result;
        }
        if ( empty( $result['message_id'] ) ) {
            update_post_meta( $id, '_sp_tg_state', 'uncertain' );
            return new WP_Error( 'uncertain', 'شناسه پیام دریافت نشد؛ کانال را بررسی کن.' );
        }
        update_post_meta( $id, '_sp_tg_message_id', absint( $result['message_id'] ) );
        update_post_meta( $id, '_sp_tg_sent_at', time() );
        update_post_meta( $id, '_sp_tg_state', 'sent' );
        delete_post_meta( $id, '_sp_tg_error' );
        return $result;
    } finally { delete_option( $lock ); }
}
add_action( 'admin_menu', function() {
    add_submenu_page( 'soodpaz', 'مرکز انتشار محتوا', 'مرکز انتشار محتوا', 'manage_options', 'soodpaz-content-hub', 'sp_tg_page' );
}, 30 );
add_action( 'admin_post_sp_tg_action', function() {
    if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'دسترسی غیرمجاز' ); }
    check_admin_referer( 'sp_tg_action' );
    $action = sanitize_key( $_POST['operation'] ?? '' );
    $id = absint( $_POST['post_id'] ?? 0 );
    $message = 'تنظیمات ذخیره شد.';
    if ( 'settings' === $action ) {
        $channel = sanitize_text_field( wp_unslash( $_POST['channel'] ?? '' ) );
        $mode = sanitize_key( $_POST['mode'] ?? 'review' );
        $token = trim( sanitize_text_field( wp_unslash( $_POST['token'] ?? '' ) ) );
        if ( ! preg_match( '/^@[A-Za-z0-9_]{5,32}$/D', $channel ) || ( $token && ! preg_match( '/^\d+:[A-Za-z0-9_-]+$/D', $token ) ) ) {
            $message = 'نام کانال یا توکن نامعتبر است.';
        } else {
            update_option( 'sp_tg_config', array( 'channel'=>$channel, 'mode'=>in_array( $mode, array('review','auto','manual'), true ) ? $mode : 'review', 'enabled'=>empty( $_POST['enabled'] ) ? 0 : 1 ), false );
            if ( $token && ! defined( 'SP_TELEGRAM_BOT_TOKEN' ) ) { update_option( 'sp_tg_token', $token, false ); }
        }
    } elseif ( 'test' === $action ) {
        $bot = sp_tg_api( 'getMe' );
        $chat = is_wp_error( $bot ) ? $bot : sp_tg_api( 'getChatMember', array( 'chat_id'=>sp_tg_config()['channel'], 'user_id'=>$bot['id'] ?? 0 ) );
        $message = is_wp_error( $chat ) ? $chat->get_error_message() : ( ! empty( $chat['can_post_messages'] ) && 'administrator' === ( $chat['status'] ?? '' ) ? 'اتصال و مجوز انتشار تأیید شد؛ پیامی ارسال نشد.' : 'ربات مجوز انتشار در کانال را ندارد.' );
    } elseif ( $id && 'post' === get_post_type( $id ) && 'publish' === get_post_status( $id ) ) {
        if ( in_array( $action, array('save','send'), true ) && ! in_array( sp_tg_state( $id ), array('sent','sending','uncertain'), true ) ) {
            $caption = sanitize_textarea_field( wp_unslash( $_POST['caption'] ?? '' ) );
            if ( $caption ) { update_post_meta( $id, '_sp_tg_caption', sp_tg_cut( $caption, 480 ) ); }
            else { delete_post_meta( $id, '_sp_tg_caption' ); }
            if ( 'send' === $action ) {
                $r = sp_tg_send( $id );
                $message = is_wp_error( $r ) ? $r->get_error_message() : 'پست در تلگرام منتشر شد.';
            } else {
                update_post_meta( $id, '_sp_tg_state', 'pending' );
                $message = 'پیش‌نویس ذخیره شد.';
            }
        } elseif ( 'reset' === $action && in_array( sp_tg_state( $id ), array('uncertain','sending'), true ) && ! get_post_meta( $id, '_sp_tg_message_id', true ) ) {
            $lock = (int) get_option( 'sp_tg_lock_' . $id );
            if ( $lock && time() - $lock < 300 ) { $message = 'ارسال هنوز ممکن است در حال اجرا باشد.'; }
            else {
                delete_option( 'sp_tg_lock_' . $id );
                update_post_meta( $id, '_sp_tg_state', 'pending' );
                $message = 'پس از بررسی کانال، آماده ارسال دستی شد.';
            }
        }
    }
    set_transient( 'sp_tg_notice_' . get_current_user_id(), $message, 60 );
    wp_safe_redirect( admin_url( 'admin.php?page=soodpaz-content-hub' ) );
    exit;
} );
function sp_tg_form( $operation, $id = 0 ) {
    echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
    wp_nonce_field( 'sp_tg_action' );
    echo '<input type="hidden" name="action" value="sp_tg_action"><input type="hidden" name="operation" value="' . esc_attr( $operation ) . '"><input type="hidden" name="post_id" value="' . absint( $id ) . '">';
}
function sp_tg_page() {
    if ( ! current_user_can( 'manage_options' ) ) { return; }
    $cfg = sp_tg_config();
    $notice = get_transient( 'sp_tg_notice_' . get_current_user_id() );
    delete_transient( 'sp_tg_notice_' . get_current_user_id() );
    $labels = array( 'pending'=>'در انتظار تأیید', 'sent'=>'منتشر شده', 'failed'=>'خطای ارسال', 'sending'=>'در حال ارسال', 'uncertain'=>'نیازمند بررسی کانال' );
    $filter = sanitize_key( $_GET['status'] ?? 'all' );
    $page = max( 1, absint( $_GET['paged'] ?? 1 ) );
    $args = array( 'post_type'=>'post', 'post_status'=>'publish', 'posts_per_page'=>12, 'paged'=>$page, 'orderby'=>'date', 'order'=>'DESC' );
    if ( isset( $labels[$filter] ) ) { $args['meta_query'] = array( array( 'key'=>'_sp_tg_state', 'value'=>$filter ) ); }
    $query = new WP_Query( $args );
    ?>
    <div class="wrap sp-tg" dir="rtl">
      <style>
      .sp-tg{max-width:1180px;color:#3b2418}.sp-tg h1,.sp-tg h2{color:#3b2418}.sp-tg .tg-hero{background:#3b2418;color:#fff7ec;padding:24px;border-radius:16px;margin:16px 0}.sp-tg .tg-hero h1{color:#fff7ec;margin:0 0 8px}.sp-tg .tg-panel{background:#fffaf4;border:1px solid #e8d9cb;border-radius:14px;padding:20px;margin:16px 0}.sp-tg .tg-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,320px),1fr));gap:16px}.sp-tg .tg-post{background:white;border:1px solid #e8d9cb;border-radius:14px;padding:16px;min-width:0}.sp-tg .tg-post img{width:100%;height:auto;aspect-ratio:16/9;object-fit:cover;border-radius:9px}.sp-tg textarea,.sp-tg input[type=text],.sp-tg input[type=password]{width:100%;max-width:540px}.sp-tg textarea{min-height:145px}.sp-tg .tg-status{display:inline-block;background:#fff0d6;padding:5px 10px;border-radius:18px;margin:8px 0}.sp-tg .button-primary{background:#23704a;border-color:#23704a}.sp-tg .tg-actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:12px}.sp-tg .tg-actions form{margin:0}.sp-tg .tg-url{overflow-wrap:anywhere;direction:ltr;display:block}.sp-tg .tg-kpis{display:flex;flex-wrap:wrap;gap:12px}.sp-tg .tg-kpis a{background:#fff;border:1px solid #e8d9cb;border-radius:10px;padding:12px;color:#3b2418;text-decoration:none}.sp-tg .tg-kpis strong{display:block;font-size:21px;margin-top:5px}
      </style>
      <div class="tg-hero"><h1>مرکز انتشار محتوا</h1><p>از مجله سودپز تا کانال تلگرام؛ با کنترل کامل انتشار.</p></div>
      <?php if ( $notice ) { echo '<div class="notice notice-info"><p>' . esc_html( $notice ) . '</p></div>'; } ?>
      <div class="tg-panel"><h2>اتصال تلگرام</h2>
      <p><?php echo sp_tg_token() ? 'توکن ثبت شده است (برای تأیید اتصال، آزمایش را بزن).' : 'هنوز توکن ثبت نشده است.'; ?></p>
      <?php sp_tg_form('settings'); ?>
      <p><label>نام کاربری کانال<br><input type="text" dir="ltr" name="channel" required value="<?php echo esc_attr($cfg['channel']); ?>"></label></p>
      <?php if ( ! defined('SP_TELEGRAM_BOT_TOKEN') ) : ?>
      <p><label>توکن BotFather (برای حفظ توکن قبلی خالی بگذار)<br><input type="password" dir="ltr" name="token" autocomplete="new-password"></label></p>
      <p class="description">توکن فقط سمت سرور در تنظیمات وردپرس ذخیره می‌شود؛ در مخزن یا صفحه عمومی قرار نمی‌گیرد. برای نگهداری خارج از پایگاه داده از ثابت SP_TELEGRAM_BOT_TOKEN در wp-config.php استفاده کن.</p>
      <?php endif; ?>
      <p><label><input type="checkbox" name="enabled" value="1" <?php checked($cfg['enabled'],1); ?>> فعال‌سازی ارسال تلگرام</label></p>
      <p><label>روش انتشار <select name="mode">
      <?php foreach ( array('review'=>'پس از تأیید مدیر','auto'=>'کاملاً خودکار','manual'=>'فقط دستی') as $v=>$label ) { echo '<option value="' . esc_attr($v) . '" ' . selected($cfg['mode'],$v,false) . '>' . esc_html($label) . '</option>'; } ?>
      </select></label></p>
      <p>حالت خودکار فقط برای انتشارهای جدید پس از فعال‌سازی است. ارسال خودکار به اجرای WP-Cron وابسته است.</p>
      <?php submit_button('ذخیره تنظیمات'); ?></form>
      <?php sp_tg_form('test'); ?><button class="button">آزمایش اتصال بدون ارسال پیام</button></form></div>
      <div class="tg-kpis"><a href="<?php echo esc_url(admin_url('admin.php?page=soodpaz-content-hub')); ?>">همه مقالات</a>
      <?php foreach($labels as $key=>$label) { $count = new WP_Query(array('post_type'=>'post','post_status'=>'publish','posts_per_page'=>1,'fields'=>'ids','meta_key'=>'_sp_tg_state','meta_value'=>$key)); echo '<a href="' . esc_url(add_query_arg(array('page'=>'soodpaz-content-hub','status'=>$key),admin_url('admin.php'))) . '">' . esc_html($label) . '<strong>' . esc_html($count->found_posts) . '</strong></a>'; } ?></div>
      <h2>پیش‌نمایش و تاریخچه مقالات</h2><div class="tg-grid">
      <?php foreach($query->posts as $p) : $id=$p->ID; $state=sp_tg_state($id); $caption=get_post_meta($id,'_sp_tg_caption',true) ?: sp_tg_caption($id); ?>
      <article class="tg-post"><?php echo get_the_post_thumbnail($id,'medium_large'); ?>
      <h3><?php echo esc_html(get_the_title($id)); ?></h3>
      <span class="tg-status"><?php echo esc_html($labels[$state] ?? 'ارسال نشده'); ?></span>
      <?php if ($err=get_post_meta($id,'_sp_tg_error',true)) { echo '<p>' . esc_html($err) . '</p>'; } ?>
      <?php if ('sent'===$state) : ?>
      <p>شناسه پیام: <?php echo esc_html(get_post_meta($id,'_sp_tg_message_id',true)); ?> | <?php echo esc_html(wp_date('Y-m-d H:i',(int)get_post_meta($id,'_sp_tg_sent_at',true))); ?></p>
      <?php elseif (in_array($state,array('uncertain','sending'),true)) : ?>
      <p>قبل از بازنشانی، کانال را بررسی کن تا پست تکراری منتشر نشود.</p>
      <?php sp_tg_form('reset',$id); ?><button class="button">کانال را بررسی کردم؛ بازنشانی وضعیت</button></form>
      <?php else : ?>
      <?php sp_tg_form('save',$id); ?>
      <label>متن پست (حداکثر ۴۸۰ نویسه)<textarea name="caption" maxlength="480"><?php echo esc_textarea($caption); ?></textarea></label>
      <div class="tg-actions"><button class="button" type="submit">ذخیره پیش‌نویس</button><button class="button button-primary" type="submit" name="operation" value="send" <?php disabled(!$cfg['enabled'] || !sp_tg_token()); ?>>تأیید و انتشار در تلگرام</button></div></form>
      <?php endif; ?>
      <p><a class="tg-url" href="<?php echo esc_url(sp_tg_link($id)); ?>" target="_blank" rel="noopener">مشاهده لینک مقاله</a></p>
      </article>
      <?php endforeach; ?>
      </div><?php if (!$query->posts) { echo '<p>مقاله‌ای در این وضعیت وجود ندارد.</p>'; } ?>
      <p><?php echo wp_kses_post(paginate_links(array('base'=>add_query_arg('paged','%#%'),'format'=>'','current'=>$page,'total'=>$query->max_num_pages))); ?></p>
    </div>
    <?php
}
