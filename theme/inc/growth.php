<?php
/** First-party, opt-in growth measurement and subscription reporting. */
if (!defined('ABSPATH')) exit;
function sp_growth_table(){global $wpdb;return $wpdb->prefix.'sp_growth_visits';}
add_action('init',function(){
    if(get_option('sp_growth_schema')==='1')return;
    global $wpdb;$t=sp_growth_table();$collate=$wpdb->get_charset_collate();
    require_once ABSPATH.'wp-admin/includes/upgrade.php';
    dbDelta("CREATE TABLE {$t} (
      visitor char(32) NOT NULL,
      source varchar(40) NOT NULL DEFAULT 'direct',
      first_at datetime NOT NULL,
      calc_at datetime NULL,
      user_id bigint(20) unsigned NOT NULL DEFAULT 0,
      registered_at datetime NULL,
      PRIMARY KEY  (visitor),
      KEY first_at (first_at),
      KEY user_id (user_id)
    ) {$collate};");
    if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($t)))===$t){
        update_option('sp_growth_schema','1',false);add_option('sp_growth_started',time(),'','no');
    }
    if(!wp_next_scheduled('sp_growth_cleanup'))wp_schedule_event(time()+DAY_IN_SECONDS,'daily','sp_growth_cleanup');
},5);
add_action('sp_growth_cleanup',function(){
    global $wpdb;$t=sp_growth_table();
    $wpdb->query($wpdb->prepare("DELETE FROM {$t} WHERE first_at < %s",gmdate('Y-m-d H:i:s',time()-90*DAY_IN_SECONDS)));
});
add_action('delete_user',function($uid){global $wpdb;$wpdb->delete(sp_growth_table(),array('user_id'=>(int)$uid),array('%d'));});
function sp_growth_cookie(){
    $id=isset($_COOKIE['sp_growth_id'])&&is_string($_COOKIE['sp_growth_id'])?$_COOKIE['sp_growth_id']:'';
    return preg_match('/^[a-f0-9]{32}$/D',$id)?$id:'';
}
function sp_growth_source($raw){
    $s=sanitize_key(is_string($raw)?$raw:'');
    if(in_array($s,array('instagram','ig'),true))return 'instagram';
    if(in_array($s,array('telegram','tg'),true))return 'telegram';
    if(in_array($s,array('google','bing','search'),true))return 'search';
    return in_array($s,array('sales_menu','whatsapp','youtube','referral','partner','email','direct','other'),true)?$s:'other';
}
add_action('rest_api_init',function(){
    register_rest_route('soodpaz/v1','/growth-visit',array(
        'methods'=>'POST','permission_callback'=>'__return_true',
        'callback'=>function(WP_REST_Request $r){
            if(current_user_can('manage_options'))return array('ok'=>true);
            global $wpdb;$t=sp_growth_table();$id=sp_growth_cookie();
            $event=$r->get_param('event');
            if($event==='forget'){
                if($id&&get_option('sp_growth_schema')==='1')$wpdb->delete($t,array('visitor'=>$id));
                if(is_user_logged_in()){
                    $uid=get_current_user_id();
                    if(get_option('sp_growth_schema')==='1')$wpdb->delete($t,array('user_id'=>$uid));
                    delete_user_meta($uid,'sp_growth_source');
                }
                return array('ok'=>true);
            }
            if(!$id||get_option('sp_growth_schema')!=='1')return new WP_Error('missing','Invalid session',array('status'=>400));
            if(!in_array($event,array('visit','calculator'),true))return new WP_Error('invalid','Invalid event',array('status'=>400));
            $now=gmdate('Y-m-d H:i:s');$source=sp_growth_source($r->get_param('source')?:'direct');
            $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$t} (visitor,source,first_at) VALUES (%s,%s,%s)",$id,$source,$now));
            if($event==='calculator')$wpdb->query($wpdb->prepare("UPDATE {$t} SET calc_at=COALESCE(calc_at,%s) WHERE visitor=%s",$now,$id));
            return array('ok'=>true);
        }
    ));
});
add_action('user_register',function($uid){
    global $wpdb;$id=sp_growth_cookie();if(!$id||user_can($uid,'manage_options'))return;
    $t=sp_growth_table();$row=$wpdb->get_row($wpdb->prepare("SELECT source,user_id FROM {$t} WHERE visitor=%s",$id),ARRAY_A);
    if(!$row||$row['user_id'])return;
    $wpdb->query($wpdb->prepare("UPDATE {$t} SET user_id=%d,registered_at=%s WHERE visitor=%s AND user_id=0",$uid,gmdate('Y-m-d H:i:s'),$id));
    if($wpdb->rows_affected)update_user_meta($uid,'sp_growth_source',$row['source']);
},20);
add_action('wp_enqueue_scripts',function(){
    if(current_user_can('manage_options'))return;
    $file=SP_DIR.'/assets/js/growth.js';$css=SP_DIR.'/assets/css/phase-one.css';
    wp_enqueue_style('sp-v1',SP_URI.'/assets/css/phase-one.css',array(),filemtime($css));
    wp_enqueue_script('sp-growth',SP_URI.'/assets/js/growth.js',array(),filemtime($file),true);
    wp_localize_script('sp-growth','SP_GROWTH',array('url'=>rest_url('soodpaz/v1/growth-visit'),'calculator'=>is_page('calculator'),'privacy'=>sp_url('privacy'),'nonce'=>is_user_logged_in()?wp_create_nonce('wp_rest'):''));
},25);
function sp_growth_finance($users){
    $ids=get_posts(array('post_type'=>'sp_pay','post_status'=>array('private','publish','draft','pending'),'numberposts'=>-1,'fields'=>'ids','meta_key'=>'sp_status','meta_value'=>'ok'));
    $paid=array();$receipts=array();$revenue=0;$month=0;$missing_date=0;
    $since=wp_date('Y-m-01');$now=time();
    foreach($ids as $id){
        $p=get_post($id);$uid=(int)$p->post_author;
        $amount=max(0,(int)get_post_meta($id,'sp_amount',true));
        $done=(string)get_post_meta($id,'sp_done',true);
        $start=(int)get_post_meta($id,'sp_growth_period_start',true);$end=(int)get_post_meta($id,'sp_growth_period_end',true);
        $paid[$uid]=($paid[$uid]??0)+1;$revenue+=$amount;
        if(!$done)$missing_date++;elseif(substr($done,0,10)>=$since)$month+=$amount;
        $receipts[$uid][]=array('amount'=>$amount,'start'=>$start,'end'=>$end,'done'=>$done);
    }
    $active=0;$grants=0;$mrr=0;$covered=0;$unpriced=0;$renewed=0;$eligible=0;$lost=0;
    $repeat=count(array_filter($paid,function($n){return $n>1;}));
    foreach($users as $u){
        $uid=(int)$u->ID;if(user_can($u,'manage_options'))continue;
        $until=(int)get_user_meta($uid,'sp_pro_until',true);$rr=$receipts[$uid]??array();
        if($until>$now){
            $match=null;
            foreach($rr as $r)if($r['start']<=$now&&$r['end']>$now&&$r['end']>$r['start']&&(!$match||$r['start']>$match['start']))$match=$r;
            if($match){$active++;$covered++;$mrr+=$match['amount']*30*DAY_IN_SECONDS/($match['end']-$match['start']);}
            elseif(isset($paid[$uid])){$active++;$unpriced++;}
            else $grants++;
        }
        foreach($rr as $r){
            if(!$r['start']||$r['end']<$now-37*DAY_IN_SECONDS||$r['end']>$now-7*DAY_IN_SECONDS)continue;
            $eligible++;$found=false;
            foreach($rr as $next)if($next['start']>=$r['end']&&$next['start']<=$r['end']+7*DAY_IN_SECONDS&&$next['end']>$next['start']){$found=true;break;}
            if($found)$renewed++;else $lost++;
        }
    }
    return compact('paid','revenue','month','missing_date','active','grants','mrr','covered','unpriced','repeat','eligible','renewed','lost');
}
function sp_growth_segment_label($s){return sp_v1_segments()[$s]??'نامشخص';}
function sp_growth_channel_label($s){$labels=array('sales_menu'=>'منوی فروش','instagram'=>'اینستاگرام','telegram'=>'تلگرام','search'=>'جست‌وجو','direct'=>'مستقیم / بدون ارجاع','whatsapp'=>'واتساپ','youtube'=>'یوتیوب','referral'=>'معرفی','partner'=>'همکار','email'=>'ایمیل','other'=>'سایر','unknown'=>'نامشخص / بدون رضایت');return $labels[$s]??$labels['unknown'];}
function sp_growth_rate($n,$d){return $d?sp_fa(round(100*$n/$d,1),false).'٪':'—';}
function sp_growth_add(&$bucket,$active,$paid,$activation){
    if(!$bucket)$bucket=array('registered'=>0,'activated'=>0,'paid'=>0,'active'=>0);
    $bucket['registered']++;$bucket['activated']+=(int)$activation;$bucket['paid']+=(int)$paid;$bucket['active']+=(int)$active;
}
function sp_growth_stats($days){
    global $wpdb;$t=sp_growth_table();$a=$wpdb->prefix.'sp_user_activity';
    $users=array_values(array_filter(get_users(),function($u){return !user_can($u,'manage_options');}));
    $fin=sp_growth_finance($users);$cut=time()-$days*DAY_IN_SECONDS;$local=wp_date('Y-m-d H:i:s',$cut);$utc=gmdate('Y-m-d H:i:s',$cut);
    $saved=array_fill_keys(array_map('intval',$wpdb->get_col("SELECT DISTINCT user_id FROM {$a} WHERE event_type='recipe_saved'")?:array()),true);
    $recent=array_fill_keys(array_map('intval',$wpdb->get_col($wpdb->prepare("SELECT DISTINCT user_id FROM {$a} WHERE created_at >= %s",$local))?:array()),true);
    $segments=array();$channels=array();$userstats=array();$all=array('registered'=>0,'activated'=>0,'paid'=>0,'active'=>0);
    $trials_eligible=0;$trials_paid=0;
    foreach($users as $u){
        $uid=(int)$u->ID;$registered=strtotime($u->user_registered.' UTC');
        $activation=isset($saved[$uid])||!!sp_dash_recipes($uid);
        $paid=isset($fin['paid'][$uid]);$active=isset($recent[$uid]);
        $userstats[$uid]=array('activated'=>$activation,'paid'=>$paid,'active'=>$active);
        if($registered<$cut)continue;
        $s=sp_v1_segment($uid);$c=(string)get_user_meta($uid,'sp_growth_source',true)?:'unknown';
        sp_growth_add($all,$active,$paid,$activation);
        sp_growth_add($segments[$s],$active,$paid,$activation);
        sp_growth_add($channels[$c],$active,$paid,$activation);
        if($registered+sp_trial_days()*DAY_IN_SECONDS<time()){$trials_eligible++;$trials_paid+=(int)$paid;}
    }
    $visits=$wpdb->get_results($wpdb->prepare("SELECT visitor,calc_at,user_id,registered_at FROM {$t} WHERE first_at >= %s",$utc),ARRAY_A)?:array();
    $funnel=array(0,0,0,0,0);$any_signup=0;
    foreach($visits as $v){
        $funnel[0]++;if($v['registered_at'])$any_signup++;
        if(!$v['calc_at'])continue;$funnel[1]++;
        if(!$v['registered_at']||$v['registered_at']<$v['calc_at'])continue;
        $funnel[2]++;$s=$userstats[(int)$v['user_id']]??null;
        if(!$s||!$s['activated'])continue;$funnel[3]++;
        if($s['paid'])$funnel[4]++;
    }
    return compact('all','segments','channels','fin','funnel','any_signup','trials_eligible','trials_paid');
}
add_action('admin_menu',function(){add_submenu_page('soodpaz-overview','مرکز تحلیل رشد','مرکز تحلیل رشد','manage_options','sp-growth','sp_growth_page');},35);
function sp_growth_table_view($rows,$labeler){
    echo '<div class="sp-g-scroll"><table class="widefat striped"><thead><tr><th>گروه</th><th>ثبت‌نام</th><th>فعال‌سازی</th><th>خرید</th><th>نرخ خرید</th><th>فعال در بازه</th></tr></thead><tbody>';
    foreach($rows as $k=>$r)echo '<tr><td>'.esc_html($labeler($k)).'</td><td>'.esc_html(sp_fa($r['registered'])).'</td><td>'.esc_html(sp_fa($r['activated'])).'</td><td>'.esc_html(sp_fa($r['paid'])).'</td><td>'.esc_html(sp_growth_rate($r['paid'],$r['registered'])).'</td><td>'.esc_html(sp_fa($r['active'])).'</td></tr>';
    if(!$rows)echo '<tr><td colspan="6">داده کافی وجود ندارد.</td></tr>';
    echo '</tbody></table></div>';
}
function sp_growth_page(){
    if(!current_user_can('manage_options'))return;
    $days=absint($_GET['days']??30);if(!in_array($days,array(7,30,90),true))$days=30;
    $d=sp_growth_stats($days);$f=$d['fin'];$a=$d['all'];$funnel=$d['funnel'];
    $labels=array('مرورگرهای دارای رضایت','بازدید ماشین‌حساب','ثبت‌نام پس از بازدید ماشین‌حساب','ذخیره حداقل یک دستور','حداقل یک خرید تأییدشده');
    ?>
    <div class="wrap sp-growth" dir="rtl">
      <style>@font-face{font-family:spGrowthVazir;src:url('<?php echo esc_url(SP_URI.'/assets/fonts/Vazirmatn-var.woff2'); ?>') format('woff2');font-weight:100 900;font-display:swap}.sp-growth{font-family:spGrowthVazir,Tahoma,sans-serif;max-width:1280px;color:#3b2418}.sp-growth h1,.sp-growth h2,.sp-growth h3{font-family:inherit;color:inherit}.sp-g-hero{background:#3b2418;color:#fff7ec;padding:24px;border-radius:16px;margin:12px 0}.sp-g-hero h1{color:#fff7ec}.sp-g-panel{background:#fffaf4;border:1px solid #e8d9cb;border-radius:14px;padding:20px;margin:16px 0}.sp-g-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,180px),1fr));gap:12px}.sp-g-card{background:white;border:1px solid #e8d9cb;padding:15px;border-radius:12px}.sp-g-card b{display:block;color:#23704a;font-size:23px;margin-top:8px}.sp-g-bar{height:13px;border-radius:8px;background:#eee3d7;overflow:hidden;margin:6px 0 16px}.sp-g-bar i{display:block;background:#23704a;height:100%;border-radius:8px}.sp-g-scroll{overflow:auto}.sp-g-scroll table{min-width:570px}.sp-growth .widefat th,.sp-growth .widefat td{text-align:right;font-family:inherit}.sp-growth .button{font-family:inherit}</style>
      <div class="sp-g-hero"><h1>مرکز تحلیل رشد سودپز</h1><p>از ورود تا خرید؛ داده واقعی، بدون عددسازی.</p></div>
      <form method="get"><input type="hidden" name="page" value="sp-growth"><label>بازه ثبت‌نام و بازدید <select name="days"><?php foreach(array(7,30,90) as $n)echo '<option value="'.$n.'" '.selected($days,$n,false).'>'.esc_html(sp_fa($n).' روز').'</option>'; ?></select></label> <button class="button">نمایش</button></form>
      <section class="sp-g-panel"><h2>قیف رشد مرورگرهای اندازه‌گیری‌شده</h2><p>تنها بازدیدهای دارای رضایت از شروع قابلیت ثبت می‌شوند. مرورگر معادل شخص نیست. مسیرهای خارج از این ترتیب در قیف نیستند؛ ثبت‌نام همه مسیرهای اندازه‌گیری‌شده: <?php echo esc_html(sp_fa($d['any_signup'])); ?>.</p>
      <?php foreach($labels as $i=>$label): ?><b><?php echo esc_html($label.' — '.sp_fa($funnel[$i]).' ('.sp_growth_rate($funnel[$i],$funnel[0]).')'); ?></b><div class="sp-g-bar"><i style="width:<?php echo $funnel[0]?esc_attr(round(100*$funnel[$i]/$funnel[0],2)):'0'; ?>%"></i></div><?php endforeach; ?>
      </section>
      <section class="sp-g-panel"><h2>نتیجه ثبت‌نام‌های بازه انتخابی</h2><div class="sp-g-grid">
      <?php foreach(array('ثبت‌نام'=>$a['registered'],'فعال‌سازی (ذخیره دستور)'=>$a['activated'],'نرخ فعال‌سازی'=>sp_growth_rate($a['activated'],$a['registered']),'خریداران یکتا'=>$a['paid'],'تبدیل ثبت‌نام به خرید'=>sp_growth_rate($a['paid'],$a['registered']),'خرید بین دوره‌های آزمایشی تکمیل‌شده'=>sp_growth_rate($d['trials_paid'],$d['trials_eligible'])) as $label=>$value): ?><div class="sp-g-card"><?php echo esc_html($label); ?><b><?php echo esc_html(is_numeric($value)?sp_fa($value):$value); ?></b></div><?php endforeach; ?></div><p>فعال‌سازی از رویداد ذخیره دستور یا وجود دستور فعلی است. خرید بر اساس رسید تأییدشده است و نرخ دوره آزمایشی نشان‌دهنده خرید تا امروز میان ثبت‌نام‌های واجد مدت آزمایشی است، نه الزاماً خرید در خود دوره.</p></section>
      <section class="sp-g-panel"><h2>مقایسه قنادها و آشپزهای خانگی</h2><p>دسته‌بندی بر اساس انتخاب اختیاری کاربر در میز کار؛ کاربران بدون انتخاب در نامشخص می‌مانند.</p><?php sp_growth_table_view($d['segments'],'sp_growth_segment_label'); ?></section>
      <section class="sp-g-panel"><h2>کانال‌های جذب مشتری</h2><p>منبع اولین ورود ثبت‌شده با رضایت کاربر. داده‌های گذشته یا ورودهای بدون منبع حدس زده نمی‌شوند.</p><?php sp_growth_table_view($d['channels'],'sp_growth_channel_label'); ?></section>
      <section class="sp-g-panel"><h2>سلامت مالی و اشتراک (کل داده، مستقل از بازه بالا)</h2><div class="sp-g-grid">
      <?php $metrics=array('درآمد کل رسیدهای تأییدشده'=>sp_v1_money($f['revenue']).' تومان','رسیدهای تأییدشده این ماه'=>sp_v1_money($f['month']).' تومان','خریداران یکتا'=>count($f['paid']),'میانگین کل دریافتی از هر خریدار'=>count($f['paid'])?sp_v1_money($f['revenue']/count($f['paid'])).' تومان':'—','پرو فعال با سابقه پرداخت'=>$f['active'],'پرو فعال بدون رسید تأییدشده'=>$f['grants'],'معادل ماهانه دوره‌های دارای تاریخ دقیق'=>sp_v1_money($f['mrr']).' تومان','معادل سالانه همین دوره‌ها'=>sp_v1_money(12*$f['mrr']).' تومان','تمدید ثبت‌شده (۲ خرید یا بیشتر)'=>$f['repeat'],'نرخ تمدید دوره‌های قابل سنجش'=>sp_growth_rate($f['renewed'],$f['eligible']),'نرخ عدم تمدید دوره‌های قابل سنجش'=>sp_growth_rate($f['lost'],$f['eligible']),'فعال بدون تاریخ دقیق دوره'=>$f['unpriced']);foreach($metrics as $label=>$value): ?><div class="sp-g-card"><?php echo esc_html($label); ?><b><?php echo esc_html(is_numeric($value)?sp_fa($value):$value); ?></b></div><?php endforeach; ?>
      </div><p>معادل ماهانه و سالانه فقط برای <?php echo esc_html(sp_fa($f['covered'])); ?> دوره دارای مبلغ و تاریخ شروع/پایان دقیق محاسبه شده؛ ارقام کامل MRR/ARR نیستند. تمدید با مهلت ۷ روز و فقط برای دوره‌های ثبت‌شده محاسبه می‌شود. پرداخت‌های بدون تاریخ تأیید: <?php echo esc_html(sp_fa($f['missing_date'])); ?>. هزینه جذب و LTV تا ثبت داده کافی محاسبه نمی‌شوند.</p></section>
    </div><?php
}
