<?php
/** Cost radar, onboarding and public reference price history. */
if (!defined('ABSPATH')) exit;

function sp_v1_num($v) {
    if (!is_scalar($v)) return 0.0;
    if (is_int($v)||is_float($v)) return is_finite((float)$v)?abs((float)$v):0.0;
    $s = strtr((string)$v, array_combine(preg_split('//u','۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩',-1,PREG_SPLIT_NO_EMPTY),str_split('01234567890123456789')));
    $s = str_replace(array('٫','/'),'.',$s);
    $s = preg_replace('/[^0-9.]/','',$s);
    $n = (float)$s;
    return is_finite($n) ? max(0,$n) : 0.0;
}
function sp_v1_buy($ing,$qty,$unit,$units) {
    $a=$units[$unit]??null; $b=$units[$ing['unit']??'']??null;
    if (!$a || !$b) return $unit===($ing['unit']??'') ? $qty : null;
    if ($a['d']===$b['d']) return $qty*$a['f']/$b['f'];
    $d=sp_v1_num($ing['d']??0); $each=sp_v1_num($ing['each']??0);
    $g=$a['d']==='m' ? $qty*$a['f'] : ($a['d']==='v' ? ($d>0?$qty*$a['f']*$d:null) : ($each>0?$qty*$each:null));
    if ($g===null) return null;
    if ($b['d']==='m') return $g/$b['f'];
    if ($b['d']==='v') return $d>0?$g/$d/$b['f']:null;
    return $each>0?$g/$each:null;
}
/** Same price precedence, unit conversions and overheads as calculator.js. No write to recipes. */
function sp_v1_radar_cost($r,$store,$reference,$ingredients,$units) {
    $n=sp_v1_num($r['yq']??0)?:1;
    $items=(array)($r['items']??array()); $mat=0; $miss=0; $used=0;
    $personal=(array)($store['prices']??array()); $custom=(array)($store['ings']??array());
    foreach($items as $it){
        if(!is_array($it)){$miss++;continue;}
        $q=sp_v1_num($it['q']??0); if(!$q)continue;
        $used++; $k=(string)($it['k']??'');
        if(strpos($k,'c:')===0){
            $ing=$custom[substr($k,2)]??null;
            $p=sp_v1_num($ing['p']??0);
            if(is_array($ing)){$ing['d']=0;$ing['each']=0;}
        }else{
            $ing=$ingredients[$k]??null;
            $p=sp_v1_num(array_key_exists($k,$personal)?$personal[$k]:($reference[$k]??0));
        }
        $b=is_array($ing)?sp_v1_buy($ing,$q,(string)($it['u']??''),$units):null;
        if($b===null||$p<=0){$miss++;continue;}
        $mat+=$b*$p;
    }
    $wage=sp_v1_num($r['wage']??0)*sp_v1_num($r['hours']??0);
    $other=sp_v1_num($r['oven']??0)*sp_v1_num($r['ovenh']??0);
    $other+=sp_v1_num($r['pack']??0)*(($r['packPer']??'')==='unit'?$n:1);
    foreach((array)($r['extras']??array()) as $x) if(is_array($x)) $other+=sp_v1_num($x['a']??0)*(($x['per']??'')==='unit'?$n:1);
    $cost=($mat+$wage+$other)/$n;
    $target=min(90,sp_v1_num($r['margin']??0)); $sale=sp_v1_num($r['current']??0);
    $raw=$cost/(1-$target/100); $step=$raw>=1000000?10000:($raw>=200000?5000:($raw>=20000?1000:500));
    $recommended=ceil($raw/$step)*$step; // upward rounding preserves the target margin
    $margin=$sale>0?100*($sale-$cost)/$sale:null;
    $state=(!$used||$miss||$cost<=0)?'incomplete':($sale<=0?'unset':($sale<$cost?'loss':($margin<$target?'low':'good')));
    return array('cost'=>$cost,'sale'=>$sale,'margin'=>$margin,'target'=>$target,'recommended'=>$recommended,'state'=>$state,'unit'=>$r['yu']??'عدد','missing'=>$miss);
}
function sp_v1_money($n){return sp_fa(number_format((float)$n,0,'.',','));}
function sp_v1_segments(){return array('sweet'=>'قناد خانگی','food'=>'آشپز خانگی','both'=>'هر دو','other'=>'سایر / در حال بررسی');}
function sp_v1_segment($uid){$s=(string)get_user_meta($uid,'sp_v1_segment',true);return isset(sp_v1_segments()[$s])?$s:'unknown';}
add_action('admin_post_sp_v1_onboard',function(){
    if(!is_user_logged_in())wp_die('ابتدا وارد حساب شو.');
    check_admin_referer('sp_v1_onboard');
    $uid=get_current_user_id();$s=sanitize_key($_POST['segment']??'');
    if(isset(sp_v1_segments()[$s]))update_user_meta($uid,'sp_v1_segment',$s);
    if(isset($_POST['dismiss']))update_user_meta($uid,'sp_v1_onboard_hidden',1);
    if(isset($_POST['show']))delete_user_meta($uid,'sp_v1_onboard_hidden');
    wp_safe_redirect(sp_dash_url().'#home');exit;
});
function sp_v1_onboarding($uid,$recipes){
    $segment=sp_v1_segment($uid);$has=!!$recipes;$complete=false;$priced=false;
    foreach($recipes as $r){$s=$r['sum']??array();if(!empty($s['c'])&&empty($s['miss']))$complete=true;if(sp_v1_num($r['current']??0)>0)$priced=true;}
    $hidden=get_user_meta($uid,'sp_v1_onboard_hidden',true);
    $steps=array(array($has,'اولین دستور رو ذخیره کن','یک دستور آماده انتخاب کن یا دستور خودت رو بساز.'),array($complete,'هزینه واقعی رو کامل کن','قیمت مواد، دستمزد و بسته‌بندی رو بررسی کن.'),array($priced,'قیمت فروشت رو ثبت کن','تا رادار سود بتونه وضعیت محصولت رو نشون بده.'));
    $done=count(array_filter($steps,function($s){return $s[0];}));
    ?>
    <section class="sp-dbox sp-v1-onboard" dir="rtl">
      <div class="sp-v1-flex"><h2>از اینجا شروع کن</h2><span><?php echo esc_html(sp_fa($done).' از ۳'); ?></span></div>
      <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="sp-v1-flex">
        <?php wp_nonce_field('sp_v1_onboard'); ?><input type="hidden" name="action" value="sp_v1_onboard">
        <label>کسب‌وکار تو: <select name="segment"><option value="">انتخاب اختیاری</option><?php foreach(sp_v1_segments() as $key=>$label){echo '<option value="'.esc_attr($key).'" '.selected($segment,$key,false).'>'.esc_html($label).'</option>';} ?></select></label>
        <button class="sp-btn sp-btn--paper sp-btn--sm" type="submit">ذخیره</button>
        <button class="sp-btn sp-btn--paper sp-btn--sm" name="<?php echo $hidden?'show':'dismiss'; ?>" value="1" type="submit"><?php echo $hidden?'نمایش راهنما':'جمع کردن راهنما'; ?></button>
      </form>
      <?php if(!$hidden): ?>
      <progress value="<?php echo (int)$done; ?>" max="3" aria-label="پیشرفت شروع کار"></progress>
      <div class="sp-v1-steps"><?php foreach($steps as $s): ?><a href="<?php echo esc_url(sp_url('calculator')); ?>" class="sp-v1-step"><span><?php echo $s[0]?'✓':'○'; ?></span><div><b><?php echo esc_html($s[1]); ?></b><small><?php echo esc_html($s[2]); ?></small></div></a><?php endforeach; ?></div>
      <?php endif; ?>
    </section>
    <?php
}
function sp_v1_radar($uid,$recipes){
    $plan=sp_user_plan($uid);$store=sp_user_store($uid);
    $reference=sp_current_prices();$ingredients=sp_ingredients();$units=sp_units();
    if($plan==='free'){
        sp_free_setup($uid);$snap=get_user_meta($uid,'sp_price_snap',true);
        foreach((array)($snap['prices']??array()) as $k=>$p)$reference[$k]=$p;
    }
    $labels=array('loss'=>'زیان‌ده','low'=>'کمتر از سود هدف','good'=>'سودآور','unset'=>'قیمت فروش ثبت نشده','incomplete'=>'نیازمند تکمیل');
    $counts=array_fill_keys(array_keys($labels),0);$rows=array();
    foreach($recipes as $id=>$r){if(!is_array($r))continue;$s=sp_v1_radar_cost($r,$store,$reference,$ingredients,$units);$counts[$s['state']]++;$rows[]=array('id'=>$id,'name'=>$r['name']??'دستور بدون نام','data'=>$s);}
    $rank=array('loss'=>0,'low'=>1,'incomplete'=>2,'unset'=>3,'good'=>4);
    usort($rows,function($a,$b)use($rank){return $rank[$a['data']['state']]<=>$rank[$b['data']['state']];});
    ?>
    <section class="sp-dbox sp-v1-radar" dir="rtl">
      <h2>رادار سود و ضرر</h2><p class="sp-dbox__note">وضعیت هر دستور با قیمت فروش ثبت‌شده و هزینه محاسباتی آن؛ نه سود فروش واقعی. <?php echo $plan==='free'?'پلن رایگان: قیمت مرجع مطابق شرایط پلن و نسخه ثبت‌شده محاسبه می‌شود.':'قیمت مرجع به‌روز یا قیمت اختصاصی تو، هرکدام که برای ماده تنظیم شده است.'; ?></p>
      <div class="sp-v1-kpis"><?php foreach($labels as $key=>$label): ?><div class="sp-v1-tile sp-v1-<?php echo esc_attr($key); ?>"><span><?php echo esc_html($label); ?></span><b><?php echo esc_html(sp_fa($counts[$key])); ?></b></div><?php endforeach; ?></div>
      <?php if(!$rows): ?><p>هنوز دستوری نداری. <a href="<?php echo esc_url(sp_url('calculator')); ?>">اولین دستور رو بساز</a>.</p><?php endif; ?>
      <div class="sp-v1-grid"><?php foreach($rows as $row): $s=$row['data']; ?>
      <article class="sp-v1-tile sp-v1-<?php echo esc_attr($s['state']); ?>">
       <div class="sp-v1-flex"><b><?php echo esc_html($row['name']); ?></b><span class="sp-v1-state"><?php echo esc_html($labels[$s['state']]); ?></span></div>
       <?php if($s['state']==='incomplete'): ?><p>مواد، مقدار یا قیمت‌ها رو کامل کن. <?php if($s['missing'])echo esc_html(sp_fa($s['missing']).' ماده نیازمند بررسی'); ?></p>
       <?php else: ?><dl><dt>هزینه هر <?php echo esc_html($s['unit']); ?></dt><dd><?php echo esc_html(sp_v1_money($s['cost']).' تومان'); ?></dd><dt>قیمت فروش فعلی</dt><dd><?php echo $s['sale']?esc_html(sp_v1_money($s['sale']).' تومان'):'—'; ?></dd><dt>سود / زیان هر واحد</dt><dd><?php echo $s['sale']?esc_html(($s['sale']<$s['cost']?'−':'').sp_v1_money(abs($s['sale']-$s['cost'])).' تومان'):'—'; ?></dd><dt>حاشیه سود فعلی / هدف</dt><dd><?php echo $s['margin']!==null?esc_html(sp_fa(round($s['margin'],1),false).'٪ / '.sp_fa($s['target']).'٪'):'—'; ?></dd><dt>قیمت پیشنهادی برای حفظ سود هدف</dt><dd><?php echo esc_html(sp_v1_money($s['recommended']).' تومان'); ?></dd></dl><?php endif; ?>
       <a class="sp-btn sp-btn--paper sp-btn--sm" href="<?php echo esc_url(add_query_arg('r',$row['id'],sp_url('calculator'))); ?>">بررسی دستور</a>
      </article><?php endforeach; ?></div>
    </section>
    <?php
}
/** Record only actual approved reference prices from activation onward. */
function sp_v1_history_record($value){
    $history=get_option('sp_v1_price_history',array());if(!is_array($history))$history=array();
    $day=wp_date('Y-m-d');$allowed=sp_ingredients();
    foreach((array)$value as $key=>$entry){
        if(!isset($allowed[$key]))continue;
        $p=sp_v1_num(is_array($entry)?($entry['p']??0):$entry);if($p<=0)continue;
        $points=(array)($history[$key]??array());$last=end($points);
        if($last&&abs((float)$last['p']-$p)<0.00001)continue;
        $points[]=array('day'=>$day,'p'=>$p,'src'=>sanitize_key(is_array($entry)?($entry['src']??'manual'):'manual'));
        $history[$key]=array_slice($points,-120);
    }
    update_option('sp_v1_price_history',$history,false);
}
add_action('update_option_sp_prices',function($old,$new){sp_v1_history_record($new);},20,2);
add_action('add_option_sp_prices',function($option,$value){sp_v1_history_record($value);},20,2);
add_action('init',function(){
    if(get_option('sp_v1_prices_started'))return;
    if(!add_option('sp_v1_prices_started',time(),'','no'))return;
    sp_v1_history_record(get_option('sp_prices',array()));
},40);
function sp_v1_spark($points){
    if(count($points)<2)return '';
    $values=array_column($points,'p');$min=min($values);$max=max($values);$range=max(1,$max-$min);$n=count($values);$xy=array();
    foreach($values as $i=>$v)$xy[]=round(8+($i/($n-1))*224,1).','.round(48-($v-$min)/$range*40,1);
    return '<svg viewBox="0 0 240 56" role="img" aria-label="روند قیمت‌های ثبت‌شده، فاصله نقاط بر اساس ترتیب ثبت"><polyline fill="none" stroke="#23704A" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" points="'.esc_attr(implode(' ',$xy)).'"/></svg>';
}
add_action('wp_enqueue_scripts',function(){
    if(!is_page(array('dashboard','price-pulse')))return;
    $f=SP_DIR.'/assets/css/phase-one.css';
    wp_enqueue_style('sp-v1',SP_URI.'/assets/css/phase-one.css',array(),filemtime($f));
});
