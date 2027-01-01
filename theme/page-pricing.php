<?php
/* صفحه‌ی قیمت‌ها (نامک: pricing). All prices and purchase links come from the payment system. */
get_header();
$sp_s = sp_settings();
$sp_plans = sp_pay_plans();
$sp_founder = $sp_plans['founder']['price'];
$sp_year = $sp_plans['year']['price'];
$sp_month = $sp_plans['month']['price'];
$sp_discount = sp_pay_founder_savings();
$sp_save = sp_pay_year_savings();
$sp_year_discount = sp_pay_year_discount();
$sp_founder_save = sp_pay_founder_year_savings();
$sp_founder_month_discount = sp_pay_founder_month_discount();
$sp_trial = sp_trial_days();
$sp_is_f = sp_is_founder();
$sp_founder_equiv = round( $sp_founder / 12 / 1000 ) * 1000;
$sp_year_equiv = round( $sp_year / 12 / 1000 ) * 1000;
$sp_features = array(
	array( 'calc', 'هزینهٔ واقعی هر محصول', 'مواد اولیه، دستمزد، گاز، بسته‌بندی و هزینه‌های جانبی رو یک‌جا حساب کن.', 'coral' ),
	array( 'book', 'دفتر دستورهای نامحدود', 'دستورهای کیک و غذا رو ذخیره کن و برای سفارش بعدی از اول شروع نکن.', 'amber' ),
	array( 'refresh', 'همراه قیمت‌های متغیر', 'تغییر قیمت مواد رو ببین و خودت انتخاب کن روی کدوم دستورها اعمال بشه.', 'teal' ),
	array( 'tag', 'رادار سود و ضرر', 'قبل از قیمت دادن، ببین از فروش هر عدد، کیلو یا پرس چقدر برات می‌مونه.', 'rose' ),
);
?>
<style>
.sp-prx{--px-ink:#35241d;--px-muted:#73665c;--px-line:#e8dcd0;--px-cream:#fff9f1;--px-coral:#d95029;--px-green:#286044;--px-radius:22px;isolation:isolate;color:var(--px-ink);padding:26px 0 76px}
.sp-prx h1,.sp-prx h2,.sp-prx h3,.sp-prx p{margin:0}
.sp-prx .sp-btn{padding:11px 16px;font-size:.89rem;white-space:normal;line-height:1.5;min-height:46px}
.sp-prx .sp-btn:focus-visible,.sp-prx a:focus-visible,.sp-prx summary:focus-visible{outline:3px solid #b54a23;outline-offset:4px}
.sp-prx-hero{display:grid;grid-template-columns:minmax(0,1.45fr) minmax(0,1fr);gap:30px;align-items:center;background:linear-gradient(125deg,#fdf8f1 5%,#f7e6d6 72%,#f0cdb7);border:1px solid #ead3bf;border-radius:28px;padding:30px 36px;overflow:hidden}
.sp-prx-kicker{display:inline-flex;align-items:center;gap:8px;color:#9b4025;font-weight:800;font-size:.8rem;letter-spacing:.01em}
.sp-prx-kicker .sp-ico{flex:none}
.sp-prx-hero h1{font-family:var(--display);font-size:clamp(25px,3.4vw,42px);line-height:1.55;margin:8px 0 8px;text-wrap:balance}
.sp-prx-hero p{font-size:clamp(.88rem,1.5vw,1rem);color:var(--px-muted);max-width:36em;line-height:1.85}
.sp-prx-hero .sp-prx-kinds{display:flex;flex-wrap:wrap;gap:7px;margin-top:15px}
.sp-prx-kinds span{display:inline-flex;align-items:center;gap:6px;border-radius:30px;background:#fff9f2;border:1px solid #e8d9c8;padding:5px 11px;font-size:.76rem;font-weight:700;color:#6c4a37}
.sp-prx-visual{min-height:200px;position:relative;display:grid;grid-template-columns:1fr .72fr;align-items:center;gap:0;padding:8px 0 24px;max-width:350px;width:100%;justify-self:center}
.sp-prx-visual img{width:100%;aspect-ratio:1;object-fit:cover;border:5px solid #fffdf9;box-shadow:0 12px 26px #4a281b30;border-radius:50%}
.sp-prx-visual img+img{margin-inline-start:-19%;margin-top:38%;z-index:1}
.sp-prx-visual__label{position:absolute;bottom:2px;inset-inline-end:0;z-index:2;display:flex;align-items:center;gap:7px;padding:7px 12px;border-radius:12px;background:#fffdf9;color:var(--px-green);font-size:.78rem;font-weight:800;box-shadow:0 5px 18px #3b24181b;border:1px solid #dfebd8}
.sp-prx-free{display:flex;align-items:center;justify-content:space-between;gap:14px;margin:18px 0 30px;padding:13px 17px;background:#fff;border:1px solid var(--px-line);border-radius:16px}
.sp-prx-free__body{display:flex;align-items:center;gap:12px;min-width:0}
.sp-prx-free__icon{flex:none;display:grid;place-items:center;width:44px;height:44px;border-radius:13px;background:#e7f1e7;color:var(--px-green)}
.sp-prx-free b{font-size:.94rem;display:block}
.sp-prx-free p{color:var(--px-muted);font-size:.78rem;line-height:1.7}
.sp-prx-head{margin-bottom:15px;display:flex;flex-wrap:wrap;justify-content:space-between;align-items:end;gap:6px 14px}
.sp-prx-head h2,.sp-prx-section h2{font-family:var(--display);font-size:clamp(20px,2.6vw,29px);line-height:1.55}
.sp-prx-head p,.sp-prx-section__sub{color:var(--px-muted);font-size:.88rem}
.sp-prx-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px;align-items:stretch}
.sp-prx-card{position:relative;min-width:0;display:flex;flex-direction:column;gap:9px;padding:20px;border:1px solid var(--px-line);background:#fff;border-radius:var(--px-radius);box-shadow:0 7px 22px #3b24180a}
.sp-prx-card--founder{background:linear-gradient(145deg,#231b1a,#502c21);color:#fff7ed;border:1px solid #593225;box-shadow:0 10px 28px #3620192e}
.sp-prx-card--year{background:#fffefa;border-color:#dfc9a7}
.sp-prx-card__top{display:flex;justify-content:space-between;gap:5px;align-items:center;min-height:40px}
.sp-prx-card__ico{display:grid;place-items:center;flex:none;width:40px;height:40px;border-radius:12px;background:#f3eee6;color:#815d42}
.sp-prx-card--founder .sp-prx-card__ico{background:#ffdbb8;color:#542b1d}
.sp-prx-card__chip{border-radius:30px;background:#e6f2e5;color:#24583c;font-size:.72rem;font-weight:800;padding:4px 8px;line-height:1.5;text-align:center}
.sp-prx-card--founder .sp-prx-card__chip{background:#ffd9a2;color:#532d1e}
.sp-prx-card h3{font-family:var(--display);font-size:1.05rem;line-height:1.5}
.sp-prx-card__for{font-size:.78rem;color:var(--px-muted);line-height:1.7;min-height:2.9em}
.sp-prx-card--founder .sp-prx-card__for{color:#e6d7c8}
.sp-prx-card__price{display:flex;align-items:baseline;flex-wrap:wrap;gap:3px 7px;padding-top:8px;border-top:1px solid var(--px-line)}
.sp-prx-card--founder .sp-prx-card__price{border-color:#ffffff26}
.sp-prx-card__price b{font:800 clamp(25px,3.1vw,34px)/1.4 "Vazirmatn",Tahoma,sans-serif;white-space:nowrap;font-variant-numeric:proportional-nums;font-feature-settings:normal;letter-spacing:0;word-spacing:0;font-kerning:normal;min-width:0}.sp-prx-card__price bdi{font:inherit;letter-spacing:0;word-spacing:0;direction:ltr;unicode-bidi:isolate;display:inline-block}
.sp-prx-card__price small{font-size:.78rem;font-weight:600}
.sp-prx-card__billing{font-size:.75rem;line-height:1.7;color:var(--px-muted)}
.sp-prx-card--founder .sp-prx-card__billing{color:#e6d7c8}
.sp-prx-card__saving{min-height:60px;background:#edf5e9;border-radius:12px;padding:9px 11px;color:#24563b;font-size:.78rem;line-height:1.7}
.sp-prx-card__saving b{display:block;font-weight:800}
.sp-prx-card--founder .sp-prx-card__saving{background:#ffffff15;color:#ffdfac;border:1px solid #ffffff22}
.sp-prx-card__saving s{color:#debaaa;font-size:.76rem}
.sp-prx-card--month .sp-prx-card__saving{background:#f6f2ed;color:#6e5d4e}
.sp-prx-card__lines{list-style:none;padding:0;margin:4px 0 6px;display:grid;gap:7px;font-size:.78rem;line-height:1.65}
.sp-prx-card__lines li{display:flex;gap:7px;align-items:flex-start}
.sp-prx-card__lines .sp-ico{flex:none;color:var(--px-green);margin-top:3px}
.sp-prx-card--founder .sp-prx-card__lines .sp-ico{color:#ffd18a}
.sp-prx-card .sp-btn{margin-top:auto;width:100%}
.sp-prx-card--founder .sp-btn{background:#ffbf82;color:#3d2117;border:1px solid #ffbf82;box-shadow:none}
.sp-prx-card--founder .sp-btn:hover{background:#ffce9e}
.sp-prx-card__note{font-size:.71rem;line-height:1.7;text-align:center;color:var(--px-muted)}
.sp-prx-card--founder .sp-prx-card__note{color:#e6d7c8}
.sp-prx-trust{display:flex;flex-wrap:wrap;justify-content:center;gap:8px 18px;margin:17px 0 0;padding:12px 6px;color:#685a4d;font-size:.78rem}
.sp-prx-trust span{display:inline-flex;gap:6px;align-items:center}
.sp-prx-trust .sp-ico{color:#33774f;flex:none}
.sp-prx-section{margin-top:38px}
.sp-prx-section__sub{margin:5px 0 15px!important}
.sp-prx-features{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px}
.sp-prx-feature{min-width:0;background:#fff;border:1px solid var(--px-line);border-radius:16px;padding:15px;display:flex;flex-direction:column;gap:8px}
.sp-prx-feature i{width:40px;height:40px;display:grid;place-items:center;border-radius:12px;background:#f8e6dc;color:#ab4927;font-style:normal}
.sp-prx-feature.is-amber i{background:#fff0d6;color:#a66414}.sp-prx-feature.is-teal i{background:#e2f1eb;color:#286d5b}.sp-prx-feature.is-rose i{background:#f8e8e7;color:#a23a38}
.sp-prx-feature h3{font-size:.91rem;font-weight:800;line-height:1.5}
.sp-prx-feature p{font-size:.77rem;color:var(--px-muted);line-height:1.75}
.sp-prx-menu{margin-top:12px;border:1px solid #cfe0c8;background:#edf4e7;border-radius:15px;padding:12px 15px;display:flex;gap:12px;align-items:center}
.sp-prx-menu .sp-ico{color:#286044;flex:none}
.sp-prx-menu b{font-size:.87rem;color:#27573b}
.sp-prx-menu p{font-size:.77rem;color:#45644c;line-height:1.7}
.sp-prx-examples{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;margin-top:15px}
.sp-prx-example{background:#fff;border:1px solid var(--px-line);padding:14px 15px;border-radius:16px;display:flex;align-items:center;gap:13px;min-width:0}
.sp-prx-example img{width:72px;height:72px;border-radius:14px;object-fit:cover;flex:none}
.sp-prx-example h3{font-size:.9rem}
.sp-prx-example p{font-size:.77rem;color:var(--px-muted);line-height:1.75;margin-top:3px}
.sp-prx-example strong{color:#963c31;font-weight:800}
.sp-prx-example-note{font-size:.74rem;color:var(--px-muted);margin-top:7px!important}
.sp-prx-faq{display:grid;grid-template-columns:1fr 1fr;gap:9px;align-items:start;margin-top:13px}
.sp-prx-faq details{border:1px solid var(--px-line);border-radius:13px;padding:11px 14px;background:#fff;min-width:0}
.sp-prx-faq summary{cursor:pointer;font-weight:800;font-size:.86rem;line-height:1.7}
.sp-prx-faq p{font-size:.78rem;color:var(--px-muted);line-height:1.8;margin-top:6px}
.sp-prx-final{display:flex;justify-content:space-between;align-items:center;gap:14px;border-radius:18px;background:#36251f;color:#fff4e8;padding:17px 20px;margin-top:25px}
.sp-prx-final b{font-size:.95rem}.sp-prx-final p{color:#e8d7c9;font-size:.77rem}
@media(max-width:900px){.sp-prx-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.sp-prx-card--founder{grid-column:1/-1}.sp-prx-card--founder .sp-prx-card__price b{font-size:clamp(28px,5vw,40px)}.sp-prx-features{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:600px){.sp-prx{padding:13px 0 45px}.sp-prx-hero{grid-template-columns:1fr;gap:7px;padding:19px;text-align:center;border-radius:20px;background:linear-gradient(155deg,#fdf8f1,#f7e6d6)}.sp-prx-hero p{font-size:.86rem}.sp-prx-hero .sp-prx-kinds{justify-content:center;margin-top:9px}.sp-prx-visual{display:none}.sp-prx-free{flex-direction:column;align-items:stretch;padding:12px;margin:13px 0 22px}.sp-prx-free .sp-btn{width:100%}.sp-prx-grid{grid-template-columns:1fr;gap:11px}.sp-prx-card{padding:15px;border-radius:18px;gap:7px}.sp-prx-card__for{min-height:0}.sp-prx-card__saving{min-height:0}.sp-prx-card--founder{grid-column:auto}.sp-prx-card__price b{font-size:31px}.sp-prx-card__lines{gap:5px}.sp-prx-head{gap:4px}.sp-prx-trust{gap:5px 10px;font-size:.73rem}.sp-prx-section{margin-top:27px}.sp-prx-feature{padding:12px}.sp-prx-feature h3{font-size:.82rem}.sp-prx-feature p{font-size:.73rem}.sp-prx-examples,.sp-prx-faq{grid-template-columns:1fr}.sp-prx-final{align-items:stretch;flex-direction:column}.sp-prx-final a{width:100%}}
@media(max-width:350px){.sp-prx-card__price b{font-size:27px}.sp-prx-hero h1{font-size:23px}.sp-prx-feature h3{font-size:.76rem}.sp-prx-wrap{padding-inline:12px}}
</style>

<div class="sp-prx">
	<div class="sp-wrap sp-prx-wrap">
		<section class="sp-prx-hero" aria-labelledby="sp-prx-title">
			<div>
				<span class="sp-prx-kicker"><?php echo sp_icon( 'spark', 18 ); ?> پلن‌های سودپز</span>
				<h1 id="sp-prx-title">با خیال راحت قیمت بده،<br> سودِ دستپختت رو بشناس.</h1>
				<p>از اولین محاسبه تا مدیریت همهٔ دستورها و تغییر قیمت مواد، پلنی رو انتخاب کن که مناسب کسب‌وکارته.</p>
				<div class="sp-prx-kinds"><span><?php echo sp_icon( 'cake', 16 ); ?> قنادی خانگی</span><span><?php echo sp_icon( 'pot', 16 ); ?> غذای خانگی</span></div>
			</div>
			<div class="sp-prx-visual" aria-hidden="true">
				<img src="<?php echo esc_url( sp_img_url( 'cake-cupcake' ) ); ?>" alt="" width="180" height="180" decoding="async">
				<img src="<?php echo esc_url( sp_img_url( 'food-adaspolo' ) ); ?>" alt="" width="140" height="140" decoding="async">
				<span class="sp-prx-visual__label"><?php echo sp_icon( 'check', 17 ); ?> قیمت‌گذاری با خیال راحت</span>
			</div>
		</section>

		<aside class="sp-prx-free">
			<div class="sp-prx-free__body"><span class="sp-prx-free__icon"><?php echo sp_icon( 'calc', 23 ); ?></span><div><b>اول رایگان امتحان کن</b><p>ماشین‌حساب عمومی بدون ثبت‌نام<?php if ( $sp_trial > 0 ) : ?> · <?php echo esc_html( sp_fa( $sp_trial ) ); ?> روز پرو رایگان برای اعضای جدید<?php endif; ?> · یک دستور قابل‌ویرایش بعد از دورهٔ آزمایشی</p></div></div>
			<a class="sp-btn sp-btn--line" href="<?php echo esc_url( sp_url( 'calculator' ) ); ?>">شروع محاسبه رایگان <?php echo sp_icon( 'arrow', 17 ); ?></a>
		</aside>

		<section aria-labelledby="sp-prx-plans">
			<div class="sp-prx-head"><h2 id="sp-prx-plans">پلن مناسب خودت رو انتخاب کن</h2><p>امکانات پرو یکسانه؛ تفاوت در مدت و هزینهٔ اشتراکه.</p></div>
			<div class="sp-prx-grid">
				<article class="sp-prx-card sp-prx-card--founder">
					<div class="sp-prx-card__top"><span class="sp-prx-card__ico"><?php echo sp_icon( 'spark', 23 ); ?></span><span class="sp-prx-card__chip"><?php echo $sp_discount > 0 ? esc_html( sp_fa( $sp_discount ) . '٪ کمتر از سالانه' ) : 'قیمت ثابت تمدید'; ?></span></div>
					<h3><?php echo $sp_is_f ? 'تمدید پرو ویژه' : 'پرو ویژه'; ?></h3>
					<p class="sp-prx-card__for"><?php echo $sp_is_f ? 'قیمت اختصاصی و قفل‌شدهٔ تو' : 'یک سال اشتراک پرو با قیمت اختصاصی و ثابت برای ۵۰ عضو اول'; ?></p>
					<div class="sp-prx-card__price"><b><bdi dir="ltr"><?php echo esc_html( sp_fa( $sp_founder ) ); ?></bdi></b><small>تومان</small></div>
					<p class="sp-prx-card__billing">برای یک سال کامل · پرداخت یکجا</p>
					<div class="sp-prx-card__saving"><?php if ( $sp_founder_save > 0 ) : ?><b><?php echo esc_html( sp_fa( $sp_founder_save ) ); ?> تومان کمتر از سالانه</b>قیمت عادی: <s><?php echo esc_html( sp_fa( $sp_year ) ); ?> تومان</s><br><?php endif; ?><?php if ( $sp_founder_month_discount > 0 ) : ?>حدود <?php echo esc_html( sp_fa( $sp_founder_month_discount ) ); ?>٪ کمتر از ۱۲ پرداخت ماهانه<br><?php endif; ?>معادل ماهانه حدود <?php echo esc_html( sp_fa( $sp_founder_equiv ) ); ?> تومان</div>
					<ul class="sp-prx-card__lines"><li><?php echo sp_icon( 'check', 15 ); ?> همهٔ امکانات پرو به مدت ۳۶۵ روز</li><li><?php echo sp_icon( 'lock', 15 ); ?> قیمت تمدیدت ثابت می‌مونه</li><li><?php echo sp_icon( 'users', 15 ); ?> <?php if ( $sp_is_f ) : ?>ویژه اعضای پرو ویژه<?php elseif ( '' !== $sp_s['founders_left'] ) : ?><?php echo esc_html( sp_fa( $sp_s['founders_left'] ) ); ?> جای باقی‌مانده از ۵۰ نفر<?php else : ?>ویژه ۵۰ عضو اول<?php endif; ?></li></ul>
					<a class="sp-btn sp-pro-cta sp-btn--block" href="<?php echo esc_url( sp_buy_url( 'founder' ) ); ?>"><?php echo $sp_is_f ? 'تمدید پرو ویژه' : 'خرید پرو ویژه'; ?> <?php echo sp_icon( 'arrow', 17 ); ?></a>
					<p class="sp-prx-card__note">یک سال کامل، نه پرداخت ماهانه</p>
				</article>
				<article class="sp-prx-card sp-prx-card--year">
					<div class="sp-prx-card__top"><span class="sp-prx-card__ico"><?php echo sp_icon( 'book', 23 ); ?></span><?php if ( $sp_save > 0 ) : ?><span class="sp-prx-card__chip">حدود <?php echo esc_html( sp_fa( $sp_year_discount ) ); ?>٪ کمتر از ماهانه</span><?php endif; ?></div>
					<h3>پرو سالانه</h3><p class="sp-prx-card__for">برای کسب‌وکاری که مرتب سفارش داره</p>
					<div class="sp-prx-card__price"><b><bdi dir="ltr"><?php echo esc_html( sp_fa( $sp_year ) ); ?></bdi></b><small>تومان</small></div>
					<p class="sp-prx-card__billing">برای یک سال کامل · پرداخت یکجا</p>
					<div class="sp-prx-card__saving"><?php if ( $sp_month > 0 && $sp_year === 10 * $sp_month ) : ?><b>۱۲ ماه پرو، به قیمت ۱۰ ماه!</b><span><?php echo esc_html( sp_fa( $sp_save ) ); ?> تومان کمتر پرداخت کن.</span><br><?php elseif ( $sp_save > 0 ) : ?><b><?php echo esc_html( sp_fa( $sp_save ) ); ?> تومان کمتر از ۱۲ پرداخت ماهانه</b><?php else : ?><b>اشتراک یک‌ساله</b><?php endif; ?>معادل ماهانه حدود <?php echo esc_html( sp_fa( $sp_year_equiv ) ); ?> تومان</div>
					<ul class="sp-prx-card__lines"><li><?php echo sp_icon( 'check', 15 ); ?> همهٔ امکانات پرو به مدت ۳۶۵ روز</li><li><?php echo sp_icon( 'check', 15 ); ?> یک بار پرداخت برای یک سال</li><li><?php echo sp_icon( 'check', 15 ); ?> دسترسی به امکانات پرو در طول اشتراک</li></ul>
					<a class="sp-btn sp-btn--coral sp-btn--block" href="<?php echo esc_url( sp_buy_url( 'year' ) ); ?>">انتخاب سالانه <?php echo sp_icon( 'arrow', 17 ); ?></a>
					<p class="sp-prx-card__note">بدون تمدید اجباری</p>
				</article>
				<article class="sp-prx-card sp-prx-card--month">
					<div class="sp-prx-card__top"><span class="sp-prx-card__ico"><?php echo sp_icon( 'clock', 23 ); ?></span><span class="sp-prx-card__chip">شروع منعطف</span></div>
					<h3>پرو ماهانه</h3><p class="sp-prx-card__for">برای شروع کوتاه‌مدت و امتحان کردن پرو</p>
					<div class="sp-prx-card__price"><b><bdi dir="ltr"><?php echo esc_html( sp_fa( $sp_month ) ); ?></bdi></b><small>تومان</small></div>
					<p class="sp-prx-card__billing">برای یک ماه · پرداخت یکجا</p>
					<div class="sp-prx-card__saving"><b>یک ماه دسترسی به پرو</b>هر ماه که خواستی تمدید کن.</div>
					<ul class="sp-prx-card__lines"><li><?php echo sp_icon( 'check', 15 ); ?> همهٔ امکانات پرو به مدت ۳۰ روز</li><li><?php echo sp_icon( 'check', 15 ); ?> هزینهٔ اولیه کمتر</li><li><?php echo sp_icon( 'check', 15 ); ?> تمدید فقط با انتخاب خودت</li></ul>
					<a class="sp-btn sp-btn--line sp-btn--block" href="<?php echo esc_url( sp_buy_url( 'month' ) ); ?>">انتخاب ماهانه <?php echo sp_icon( 'arrow', 17 ); ?></a>
					<p class="sp-prx-card__note">بدون تمدید اجباری</p>
				</article>
			</div>
			<div class="sp-prx-trust"><span><?php echo sp_icon( 'refund', 17 ); ?> فرصت بازگشت وجه تا ۷ روز</span><span><?php echo sp_icon( 'clock', 17 ); ?> فعال‌سازی پس از بررسی رسید، تا ۲۴ ساعت</span><span><?php echo sp_icon( 'phone', 17 ); ?> قابل استفاده با گوشی</span></div>
		</section>

		<section class="sp-prx-section" aria-labelledby="sp-prx-features">
			<h2 id="sp-prx-features">با هر پلن پرو چی به دست می‌آری؟</h2><p class="sp-prx-section__sub">ابزارهای اصلی برای مدیریت قیمت و هزینه‌های کسب‌وکارت.</p>
			<div class="sp-prx-features"><?php foreach ( $sp_features as $feature ) : ?><article class="sp-prx-feature is-<?php echo esc_attr( $feature[3] ); ?>"><i><?php echo sp_icon( $feature[0], 22 ); ?></i><h3><?php echo esc_html( $feature[1] ); ?></h3><p><?php echo esc_html( $feature[2] ); ?></p></article><?php endforeach; ?></div>
			<?php if ( sp_sm_enabled( get_current_user_id() ) ) : ?><div class="sp-prx-menu"><?php echo sp_icon( 'link', 24 ); ?><div><b>در حال حاضر منوی آنلاین اختصاصی رو هم رایگان بساز</b><p>محصولاتت رو با عکس و قیمت معرفی کن و لینک منو رو در بیو یا دایرکت برای مشتری بفرست.</p></div></div><?php endif; ?>
		</section>

		<section class="sp-prx-section" aria-labelledby="sp-prx-value">
			<h2 id="sp-prx-value">یک اشتباه کوچک در قیمت، چقدر هزینه داره؟</h2>
			<div class="sp-prx-examples">
				<article class="sp-prx-example"><img src="<?php echo esc_url( sp_img_url( 'cake-cupcake' ) ); ?>" width="72" height="72" alt="" loading="lazy"><div><h3>۱۲ سفارش کیک</h3><p>اگر از هر سفارش ۶۰ هزار تومان کمتر بگیری، مجموعاً <strong>۷۲۰ هزار تومان</strong> از درآمدت کم می‌شه.</p></div></article>
				<article class="sp-prx-example"><img src="<?php echo esc_url( sp_img_url( 'food-adaspolo' ) ); ?>" width="72" height="72" alt="" loading="lazy"><div><h3>۵۰ پرس غذا</h3><p>اگر قیمت هر پرس ۲۰ هزار تومان کمتر از هزینه‌ات باشه، <strong>۱ میلیون تومان</strong> ضرر می‌کنی.</p></div></article>
			</div>
			<p class="sp-prx-example-note">این‌ها مثال فرضی هستن؛ نتیجه واقعی به هزینه و قیمت فروش خودت بستگی داره.</p>
		</section>

		<section class="sp-prx-section" aria-labelledby="sp-prx-faq">
			<h2 id="sp-prx-faq">قبل از خرید بدون</h2>
			<div class="sp-prx-faq">
				<details><summary>فرق سه پلن پرو چیه؟</summary><p>امکانات اصلی پرو برای هر سه یکیه. تفاوت در مدت اشتراک، مبلغ و تثبیت قیمت تمدید برای اعضای پرو ویژه است.</p></details>
				<details><summary>می‌تونم اول رایگان امتحان کنم؟</summary><p>بله، ماشین‌حساب عمومی نیاز به ثبت‌نام نداره. <?php if ( $sp_trial > 0 ) : ?>عضوهای جدید <?php echo esc_html( sp_fa( $sp_trial ) ); ?> روز پرو رایگان دارن.<?php endif; ?> بعد از دوره آزمایشی، یک دستور قابل‌ویرایش رایگان می‌مونه.</p></details>
				<details><summary>پرداخت و فعال‌سازی چطوریه؟</summary><p>پلن رو انتخاب کن، در میز کارت مبلغ رو کارت‌به‌کارت کن و رسید بفرست. بعد از بررسی، حداکثر تا ۲۴ ساعت اشتراکت فعال می‌شه.</p></details>
				<details><summary>اگه از خرید پشیمون شدم؟</summary><p>تا ۷ روز پس از پرداخت، می‌تونی درخواست برگشت وجه بدی. <a href="<?php echo esc_url( sp_url( 'terms' ) ); ?>">شرایط استفاده</a> رو ببین.</p></details>
			</div>
			<div class="sp-prx-final"><div><b>هنوز مطمئن نیستی؟ با یکی از سفارش‌های خودت امتحان کن.</b><p>قیمت تمام‌شده رو رایگان حساب کن، بعد تصمیم بگیر.</p></div><a class="sp-btn sp-btn--coral" href="<?php echo esc_url( sp_url( 'calculator' ) ); ?>">محاسبه رایگان <?php echo sp_icon( 'arrow', 16 ); ?></a></div>
		</section>
	</div>
</div>
<?php get_footer(); ?>
