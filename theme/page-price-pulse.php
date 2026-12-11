<?php
/** Public reference prices, no private user prices. */
get_header();
$prices=sp_price_info();$history=get_option('sp_v1_price_history',array());$groups=sp_ing_groups();$sources=sp_price_sources();
?>
<section class="sp-v1-pulse"><div class="sp-wrap">
<h1>نبض قیمت مواد اولیه</h1>
<p>قیمت‌های مرجع سودپز، برای حساب‌وکتاب بهتر آشپزخونه. قیمت‌ها برآورد مرجع‌اند و ممکنه با فروشگاه یا شهر تو فرق داشته باشن.</p>
<p>تاریخچه از زمان فعال شدن این بخش ثبت می‌شه؛ نمودارها فقط تغییرات ثبت‌شده واقعی رو نشون می‌دن، نه داده تخمینی.</p>
<div class="sp-v1-flex"><label>جست‌وجوی ماده <input id="sp-v1-search" type="search" placeholder="مثلاً خامه یا برنج"></label><label>دسته‌بندی <select id="sp-v1-group"><option value="">همه مواد</option><?php foreach($groups as $k=>$label)echo '<option value="'.esc_attr($k).'">'.esc_html($label).'</option>'; ?></select></label><a class="sp-btn sp-btn--coral" href="<?php echo esc_url(sp_url('calculator')); ?>">هزینه دستورت رو حساب کن</a></div>
<p id="sp-v1-empty" hidden>ماده‌ای با این مشخصات پیدا نشد.</p>
<div class="sp-v1-grid" id="sp-v1-prices">
<?php foreach(sp_ingredients() as $key=>$ing):$pi=$prices[$key]??array();$p=(float)($pi['p']??0);$points=(array)($history[$key]??array());$last=end($points);$prev=count($points)>1?$points[count($points)-2]:null;$delta=$prev&&$last&&$prev['p']>0?100*($last['p']-$prev['p'])/$prev['p']:null; ?>
<article class="sp-v1-tile" data-group="<?php echo esc_attr($ing['group']??''); ?>" data-search="<?php echo esc_attr($ing['name'].' '.($ing['alias']??'')); ?>">
<div class="sp-v1-flex"><b><?php echo esc_html($ing['name']); ?></b><span><?php echo esc_html($groups[$ing['group']]??''); ?></span></div>
<strong class="sp-v1-price"><?php echo $p>0?esc_html(sp_v1_money($p).' تومان / '.$ing['unit']):'قیمت مرجع ثبت نشده'; ?></strong>
<p><?php echo esc_html('منبع: '.($p?($sources[$pi['src']??'']??'بررسی سودپز'):'—').' | تاریخ قیمت: '.(!empty($pi['date'])?sp_jdate(strtotime($pi['date'].' 12:00:00')):'ثبت نشده')); ?></p>
<?php if($p>0&&$delta!==null): ?><p>تغییر نسبت به ثبت قبلی: <?php echo esc_html(($delta>0?'+':'').sp_fa(round($delta,1),false).'٪'); ?></p><?php echo sp_v1_spark($points); // escaped points in renderer ?>
<details><summary>تاریخچه قیمت</summary><ul><?php foreach(array_reverse(array_slice($points,-12)) as $pt): ?><li><?php echo esc_html(sp_jdate(strtotime($pt['day'].' 12:00:00')).' — '.sp_v1_money($pt['p']).' تومان'); ?></li><?php endforeach; ?></ul></details>
<?php else: ?><p>هنوز برای رسم روند، دو قیمت متفاوت ثبت نشده.</p><?php endif; ?>
</article><?php endforeach; ?>
</div></div></section>
<script>
(function(){var q=document.getElementById('sp-v1-search'),g=document.getElementById('sp-v1-group'),cards=Array.from(document.querySelectorAll('#sp-v1-prices article'));function norm(s){return s.replace(/ي/g,'ی').replace(/ك/g,'ک').trim().toLowerCase();}function filter(){var n=0;cards.forEach(function(c){c.hidden=!(norm(c.dataset.search).includes(norm(q.value))&&(!g.value||g.value===c.dataset.group));if(!c.hidden)n++;});document.getElementById('sp-v1-empty').hidden=!!n;}q.addEventListener('input',filter);g.addEventListener('change',filter);})();
</script>
<?php get_footer(); ?>
