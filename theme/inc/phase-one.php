<?php
/** Cost radar and onboarding. */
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
function sp_v1_margin($sale,$cost) {
    return $sale>0 ? 100*($sale-$cost)/$sale : null;
}
/** Same price precedence, unit conversions and overheads as calculator.js. No write to recipes. */
function sp_v1_radar_cost($r,$store,$reference,$ingredients,$units) {
    $n=sp_v1_num($r['yq']??0)?:1;
    $items=(array)($r['items']??array()); $mat=0; $miss=0; $used=0; $materials=array();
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
        $line=$b*$p; $mat+=$line;
        if(!isset($materials[$k]))$materials[$k]=array('name'=>$ing['name']??($ing['n']??$k),'unit'=>$ing['unit']??'','price'=>$p,'cost'=>0.0);
        $materials[$k]['cost']+=$line;
    }
    $wage=sp_v1_num($r['wage']??0)*sp_v1_num($r['hours']??0);
    $other=sp_v1_num($r['oven']??0)*sp_v1_num($r['ovenh']??0);
    $other+=sp_v1_num($r['pack']??0)*(($r['packPer']??'')==='unit'?$n:1);
    foreach((array)($r['extras']??array()) as $x) if(is_array($x)) $other+=sp_v1_num($x['a']??0)*(($x['per']??'')==='unit'?$n:1);
    $cost=($mat+$wage+$other)/$n;
    $target=min(90,sp_v1_num($r['margin']??0)); $sale=sp_v1_num($r['current']??0);
    $raw=$cost/(1-$target/100); $step=$raw>=1000000?10000:($raw>=200000?5000:($raw>=20000?1000:500));
    $recommended=round($raw/$step)*$step; // same rounding as the calculator
    $margin=sp_v1_margin($sale,$cost);
    $state=(!$used||$miss||$cost<=0)?'incomplete':($sale<=0?'unset':($sale<$cost?'loss':($margin<$target?'low':'good')));
    return array('cost'=>$cost,'sale'=>$sale,'margin'=>$margin,'target'=>$target,'recommended'=>$recommended,'state'=>$state,'unit'=>$r['yu']??'عدد','missing'=>$miss,'n'=>$n,'mat'=>$mat,'materials'=>$materials,'wage'=>$wage,'other'=>$other);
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
    list($plan,$store,$reference,$ingredients,$units)=sp_v1_cost_context($uid);
    foreach($recipes as $r){if(!is_array($r))continue;$s=sp_v1_radar_cost($r,$store,$reference,$ingredients,$units);if($s['state']!=='incomplete' && sp_v1_num($r['hours']??0)>0 && sp_v1_num($r['wage']??0)>0)$complete=true;if($s['sale']>0)$priced=true;}
    $hidden=get_user_meta($uid,'sp_v1_onboard_hidden',true);
    $steps=array(array($has,'اولین دستور رو ذخیره کن','یک دستور آماده انتخاب کن یا دستور خودت رو بساز.'),array($complete,'هزینه واقعی رو کامل کن','قیمت مواد و دستمزد خودت رو وارد کن؛ هزینه‌های جانبی رو هم بررسی کن.'),array($priced,'قیمت فروشت رو ثبت کن','تا رادار سود بتونه وضعیت محصولت رو نشون بده.'));
    $done=count(array_filter($steps,function($s){return $s[0];}));
    if($done===3 && $segment!=='unknown' && !$hidden)return;
    ?>
    <section class="sp-dbox sp-v1-onboard" dir="rtl" aria-labelledby="sp-v1-onboard-title">
      <div class="sp-v1-onboard__head">
        <span class="sp-v1-onboard__icon" aria-hidden="true"><?php echo sp_icon( $done === 3 ? 'check' : 'list', 21 ); // phpcs:ignore ?></span>
        <div class="sp-v1-onboard__title"><small>راهنمای میز کار</small><h2 id="sp-v1-onboard-title">از اینجا شروع کن</h2></div>
        <span class="sp-v1-onboard__status<?php echo $done === 3 ? ' is-complete' : ''; ?>"><?php echo esc_html( sp_fa( $done ).' از ۳ مرحله' ); ?></span>
      </div>
      <progress value="<?php echo (int)$done; ?>" max="3" aria-label="پیشرفت شروع کار"></progress>
      <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="sp-v1-onboard__form">
        <?php wp_nonce_field('sp_v1_onboard'); ?><input type="hidden" name="action" value="sp_v1_onboard">
        <label class="sp-v1-onboard__field"><span>نوع کسب‌وکار</span><select name="segment"><option value="">انتخاب اختیاری</option><?php foreach(sp_v1_segments() as $key=>$label){echo '<option value="'.esc_attr($key).'" '.selected($segment,$key,false).'>'.esc_html($label).'</option>';} ?></select></label>
        <button class="sp-v1-onboard__save" type="submit">ذخیره</button>
        <button class="sp-v1-onboard__help" name="<?php echo $hidden?'show':'dismiss'; ?>" value="1" type="submit"><?php echo $hidden?'نمایش راهنما':'جمع کردن راهنما'; ?></button>
      </form>
      <?php if(!$hidden): ?>
      <div class="sp-v1-steps"><?php foreach($steps as $index=>$s): ?><a href="<?php echo esc_url(sp_url('calculator')); ?>" class="sp-v1-step<?php echo $s[0] ? ' is-done' : ''; ?>"><span aria-label="<?php echo esc_attr( $s[0] ? 'انجام شده' : 'مرحله '.sp_fa($index+1) ); ?>"><?php echo $s[0]?'✓':esc_html(sp_fa($index+1)); ?></span><div><b><?php echo esc_html($s[1]); ?></b><small><?php echo esc_html($s[2]); ?></small></div></a><?php endforeach; ?></div>
      <?php endif; ?>
    </section>
    <?php
}
function sp_v1_cost_context($uid,$store=null){
    $plan=sp_user_plan($uid);$store=$store??sp_user_store($uid);
    $reference=sp_current_prices();$ingredients=sp_ingredients();$units=sp_units();
    if($plan==='free'){
        sp_free_setup($uid);$snap=get_user_meta($uid,'sp_price_snap',true);
        foreach((array)($snap['prices']??array()) as $k=>$p)$reference[$k]=$p;
    }
    return array($plan,$store,$reference,$ingredients,$units);
}
function sp_v1_radar($uid,$recipes){
    list($plan,$store,$reference,$ingredients,$units)=sp_v1_cost_context($uid);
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
       <?php else: ?><dl><dt>هزینه هر <?php echo esc_html($s['unit']); ?></dt><dd><?php echo esc_html(sp_v1_money($s['cost']).' تومان'); ?></dd><dt>قیمت فروش فعلی</dt><dd><?php echo $s['sale']?esc_html(sp_v1_money($s['sale']).' تومان'):'—'; ?></dd><dt>سود / زیان هر واحد</dt><dd><?php echo $s['sale']?'<bdi dir="ltr">'.esc_html(($s['sale']<$s['cost']?'−':'').sp_v1_money(abs($s['sale']-$s['cost']))).'</bdi> تومان':'—'; ?></dd><dt>حاشیه سود فعلی / هدف</dt><dd><?php echo $s['margin']!==null?esc_html(sp_fa(round($s['margin'],1),false).'٪ / '.sp_fa($s['target']).'٪'):'—'; ?></dd><dt>قیمت پیشنهادی برای حفظ سود هدف</dt><dd><?php echo esc_html(sp_v1_money($s['recommended']).' تومان'); ?></dd></dl><?php endif; ?>
       <a class="sp-btn sp-btn--paper sp-btn--sm" href="<?php echo esc_url(add_query_arg('r',$row['id'],sp_url('calculator'))); ?>">بررسی دستور</a>
      </article><?php endforeach; ?></div>
    </section>
    <?php
}
add_action('wp_enqueue_scripts',function(){
    if(!is_page('dashboard'))return;
    $f=SP_DIR.'/assets/css/phase-one.css';
    wp_enqueue_style('sp-v1',SP_URI.'/assets/css/phase-one.css',array(),filemtime($f));
});
