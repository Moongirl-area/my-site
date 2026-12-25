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
    $saved=(array)($store['recipe_reference'][$r['id']??'']??array());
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
            $p=sp_v1_num(array_key_exists($k,$personal)?$personal[$k]:($saved[$k]['p']??$reference[$k]??0));
        }
        if(function_exists('sp_review_effective_price') && is_array($ing))$p=sp_review_effective_price($store,$r['id']??'',$k,$ing,$reference);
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
    $steps=array(array($has,'اولین دستور رو ذخیره کن','یک دستور آماده انتخاب کن یا دستور خودت رو بساز.'),array($complete,'هزینه واقعی رو کامل کن','قیمت مواد و دستمزد خودت رو وارد کن؛ هزینه‌های جانبی رو هم بررسی کن.'),array($priced,'قیمت فروش خودت رو وارد کن','مبلغی که برای هر عدد، کیلو یا پرس از مشتری می‌گیری، نه تعداد سفارش؛ تا سودت معلوم بشه.'));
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
    $cutover=sp_review_cutover();
    if($plan==='free'){
        sp_free_setup($uid);$snap=get_user_meta($uid,'sp_price_snap',true);
        foreach((array)($snap['prices']??array()) as $k=>$p)$reference[$k]=$p;
    }
    $store['recipe_reference']=sp_review_rate_map((array)($store['recipes']??array()),$store,$reference,$ingredients,$cutover);
    return array($plan,$store,$reference,$ingredients,$units,$cutover);
}
function sp_v1_radar($uid,$recipes){
    list($plan,$store,$reference,$ingredients,$units)=sp_v1_cost_context($uid);
    $counts=array_fill_keys(array('loss','low','good','unset','incomplete'),0);
    $rows=array();
    foreach($recipes as $id=>$r){
        if(!is_array($r))continue;
        $s=sp_v1_radar_cost($r,$store,$reference,$ingredients,$units);
        $counts[$s['state']]++;
        $rows[]=array('id'=>$id,'name'=>($r['name']??'')?:'دستور بدون نام','data'=>$s);
    }
    $rank=array('loss'=>0,'low'=>1,'incomplete'=>2,'unset'=>3,'good'=>4);
    usort($rows,function($a,$b)use($rank){return $rank[$a['data']['state']]<=>$rank[$b['data']['state']];});
    $review=count($rows)-$counts['good'];
    ?>
    <section class="sp-dbox sp-v1-radar sp-radar" dir="rtl" aria-labelledby="sp-radar-title">
      <header class="sp-radar__head">
        <span class="sp-radar__icon" aria-hidden="true"><?php echo sp_icon('spark',22); ?></span>
        <div>
          <p>رادار سود و ضرر</p>
          <h2 id="sp-radar-title">با قیمت فعلی چقدر برات می‌مونه؟</h2>
        </div>
      </header>
      <p class="sp-radar__intro">مبلغی که برای هر عدد، کیلو یا پرس از مشتری می‌گیری رو با هزینه‌اش مقایسه می‌کنیم. عددها تخمینی‌ان و فروش واقعی رو نشون نمی‌دن.</p>
      <?php if(!$rows): ?>
        <div class="sp-radar__empty"><p>هنوز دستوری ذخیره نکردی. با اولین دستور، سود یا ضررت رو اینجا می‌بینی.</p><a class="sp-radar__action" href="<?php echo esc_url(sp_url('calculator')); ?>">ساخت اولین دستور <?php echo sp_icon('arrow',15); ?></a></div>
      <?php else: ?>
        <div class="sp-radar__summary">
          <div class="sp-radar__stat is-review">
            <span>برای بررسی</span><strong><?php echo esc_html(sp_fa($review)); ?> <small>دستور</small></strong>
            <p><?php if(!$review){echo 'فعلاً موردی برای بررسی نیست.';} else {
                $reasons=array();
                if($counts['loss'])$reasons[]=sp_fa($counts['loss']).' ضررده';
                if($counts['low'])$reasons[]=sp_fa($counts['low']).' زیر هدف';
                if($counts['incomplete'])$reasons[]=sp_fa($counts['incomplete']).' با هزینهٔ ناقص';
                if($counts['unset'])$reasons[]=sp_fa($counts['unset']).' بدون قیمت فروش';
                echo esc_html(implode(' · ',$reasons));
            } ?></p>
          </div>
          <div class="sp-radar__stat is-ok">
            <span>به هدف سود رسیده</span><strong><?php echo esc_html(sp_fa($counts['good'])); ?> <small>دستور</small></strong>
            <p>با قیمت فروش خودت</p>
          </div>
        </div>
        <h3 class="sp-radar__list-title">وضعیت دستورها</h3>
        <div class="sp-radar__grid">
        <?php foreach($rows as $row):
            $s=$row['data'];
            $state=$s['state'];
            $unit=(is_string($s['unit'])&&$s['unit']!=='')?$s['unit']:'واحد';
            $has_sale=$state!=='incomplete'&&$state!=='unset';
            $diff=$has_sale?$s['sale']-$s['cost']:null;
            $labels=array('loss'=>'ضررده','low'=>'کمتر از سود هدف','good'=>'به هدف رسیده','unset'=>'بدون قیمت فروش','incomplete'=>'هزینه نامشخص');
            $action=$state==='incomplete'?'تکمیل هزینه‌ها':($state==='unset'?'وارد کردن قیمت فروش خودت':($state==='good'?'دیدن دستور':'بررسی قیمت فروش'));
            $link=add_query_arg('r',$row['id'],sp_url('calculator'));
            if($state==='unset') $link.='#sp-sale-price';
            $show_suggestion=$s['recommended']>0&&in_array($state,array('loss','low','unset'),true);
        ?>
          <article class="sp-radar__card is-<?php echo esc_attr($state); ?>">
            <header><h4><?php echo esc_html($row['name']); ?></h4><span class="sp-radar__badge"><?php echo esc_html($labels[$state]); ?></span></header>
            <div class="sp-radar__result">
              <?php if($has_sale): ?>
                <span><?php echo esc_html($diff<0?'ضرر برآوردی':($diff>0?'سود برآوردی':'نه سود، نه ضرر')); ?></span>
                <div><strong><bdi><?php echo esc_html(abs($diff)>0&&abs($diff)<0.5?'کمتر از ۱':sp_v1_money(abs($diff))); ?></bdi></strong> <small><?php echo esc_html('تومان برای هر '.$unit); ?></small></div>
              <?php elseif($state==='unset'&&$show_suggestion): ?>
                <span>قیمت فروش پیشنهادی</span>
                <div><strong><bdi dir="ltr"><?php echo esc_html(sp_v1_money($s['recommended'])); ?></bdi></strong> <small><?php echo esc_html('تومان برای هر '.$unit); ?></small></div>
              <?php else: ?>
                <span><?php echo esc_html($state==='incomplete'?'هنوز نمی‌شه سود رو حساب کرد':'قیمت فروش خودت رو وارد کن'); ?></span>
                <p><?php echo esc_html($state==='incomplete'?($s['missing']?sp_fa($s['missing']).' ماده به بررسیِ مقدار یا قیمت نیاز داره.':'اول مواد و هزینه‌های این دستور رو وارد کن.'):'بعد از ثبت قیمت، سود یا ضرر هر '.$unit.' اینجا می‌آد.'); ?></p>
              <?php endif; ?>
            </div>
            <?php if($state!=='incomplete'): ?>
              <dl class="sp-radar__prices">
                <div><dt><?php echo esc_html('هزینهٔ هر '.$unit); ?></dt><dd><bdi dir="ltr"><?php echo esc_html(sp_v1_money($s['cost'])); ?></bdi> <small>تومان</small></dd></div>
                <?php if($has_sale): ?><div><dt>قیمت فروش خودت</dt><dd><bdi dir="ltr"><?php echo esc_html(sp_v1_money($s['sale'])); ?></bdi> <small>تومان</small></dd></div><?php else: ?><div><dt>قیمت فروش خودت</dt><dd>وارد نشده</dd></div><?php endif; ?>
              </dl>
              <?php if($has_sale&&$show_suggestion): ?><p class="sp-radar__suggestion"><span>قیمت فروش پیشنهادی</span> <b><bdi dir="ltr"><?php echo esc_html(sp_v1_money($s['recommended'])); ?></bdi> تومان</b></p><?php endif; ?>
            <?php endif; ?>
            <footer>
              <a class="sp-radar__action" href="<?php echo esc_url($link); ?>"><?php echo esc_html($action); ?> <?php echo sp_icon('arrow',15); ?></a>
              <?php if($state!=='incomplete'): ?>
                <details class="sp-radar__details">
                  <summary>جزئیات محاسبه</summary>
                  <dl>
                    <?php if($has_sale): ?><div><dt>سهم سود از قیمت فروش</dt><dd><bdi dir="ltr"><?php echo esc_html(($s['margin']<0?'−':'').sp_fa(round(abs($s['margin']),1),false).'٪'); ?></bdi></dd></div><?php endif; ?>
                    <div><dt>درصد سودی که انتخاب کردی</dt><dd><?php echo esc_html(sp_fa($s['target'],false).'٪'); ?></dd></div>
                    <?php if(!$show_suggestion&&$s['recommended']>0): ?><div><dt><?php echo esc_html('قیمت پیشنهادی هر '.$unit); ?></dt><dd><bdi dir="ltr"><?php echo esc_html(sp_v1_money($s['recommended'])); ?></bdi> تومان</dd></div><?php endif; ?>
                  </dl>
                </details>
              <?php endif; ?>
            </footer>
          </article>
        <?php endforeach; ?>
        </div>
        <?php if($plan==='free'): ?><p class="sp-radar__plan">قیمت‌هایی که خودت وارد کردی اولویت دارن. هزینهٔ دستورهای قابل‌ویرایش فقط با تأیید تو به‌روز می‌شه.</p><?php endif; ?>
      <?php endif; ?>
    </section>
    <?php
}
add_action('wp_enqueue_scripts',function(){
    if(!is_page('dashboard'))return;
    $f=SP_DIR.'/assets/css/phase-one.css';
    wp_enqueue_style('sp-v1',SP_URI.'/assets/css/phase-one.css',array(),filemtime($f));
});
