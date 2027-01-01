<?php
/* سؤال‌های رایج (نامک: faq) */
get_header();
$sp_plans = sp_pay_plans();
$sp_faq = array(
	'درباره‌ی سودپز' => array(
		'سودپز چیه؟' => 'یه ابزار آنلاین که می‌گه هر کیک یا هر پرس غذات واقعاً چند برات تموم می‌شه و چند بفروشی که سود کنی. وقتی قیمت مواد تغییر می‌کنه، می‌تونی پیشنهادهای به‌روزرسانی رو بررسی و برای دستورهای دلخواهت اعمال کنی.',
		'باید حسابداری بلد باشم؟' => 'نه. تو مواد کیک یا غذات رو می‌دونی، بقیه‌ی حساب‌وکتاب با سودپز.',
		'روی گوشی کار می‌کنه؟' => 'آره. سودپز برای گوشی ساخته شده و لازم نیست چیزی نصب کنی.',
		'موقع قطعی اینترنت باز می‌شه؟' => 'سرور سودپز داخل ایرانه؛ اگه اینترنت داخلی برقرار باشه ممکنه به سایت دسترسی داشته باشی. بدون اتصال اینترنت، سایت قابل استفاده نیست.',
		'برای غذای خانگی هم هست؟' => 'آره. برای غذا، قیمت تمام‌شده و قیمت فروش هر پرس رو حساب می‌کنه؛ با ظرف، گاز اجاق و دستمزدت.',
		'کیترینگ بزرگ هم می‌تونه استفاده کنه؟' => 'فعلاً نه. سودپز برای آشپزهای تک‌نفره و کیترینگ‌های کوچیک (تا حدود ۵۰ پرس در روز) ساخته شده.',
	),
	'قیمت مواد و حساب‌ها' => array(
		'قیمت مواد از کجا میاد؟' => 'قیمت مواد پرمصرف هر هفته از گزارش‌های رسمی و قیمت فروشگاه‌ها به‌روز می‌شه. هر وقت خواستی، قیمت خرید خودت رو جاش بنویس.',
		'قیمت هر پرس رو چطور حساب می‌کنه؟' => 'هزینه‌ی کل دیگ (مواد، دستمزد، گاز) رو تقسیم بر تعداد پرس می‌کنه و پول ظرف هر پرس رو بهش اضافه می‌کنه. اندازه‌ی پرس رو خودت تعیین می‌کنی.',
		'دستمزد خودم رو چقدر بذارم؟' => 'از خودت بپرس: اگه یکی دیگه جای من کار می‌کرد، ساعتی چقدر بهش می‌دادم؟ همون عدد. وقت خرید، شستن ظرف و جواب دادن به مشتری هم جزو ساعت کارته.',
		'چرا قیمت پیشنهادی از قیمت بقیه بیشتره؟' => 'چون دستمزد، گاز فر یا اجاق و بسته‌بندی هم توش حساب شده. خیلی‌ها این‌ها رو حساب نمی‌کنن و بی‌خبر ضرر می‌کنن. قیمت آخر رو خودت تعیین می‌کنی؛ سودپز فقط نشون می‌ده هر قیمت چقدر سود یا ضرر داره.',
	),
	'عضویت و پرداخت' => array(
		'پرو ویژه یعنی چی؟' => 'یک سال اشتراک پرو با قیمت اختصاصی و ثابت برای ۵۰ عضو اول. قیمت یک سال پرو ویژه ' . sp_fa( $sp_plans['founder']['price'] ) . ' تومانه. ' . sp_pay_founder_note() . 'تا وقتی تمدید کنی، قیمت قفل‌شده‌ات ثابت می‌مونه.',
		'قیمت اشتراک پرو چقدره؟' => 'ماهانه ' . sp_fa( $sp_plans['month']['price'] ) . ' تومان و سالانه ' . sp_fa( $sp_plans['year']['price'] ) . ' تومان. ' . $sp_plans['year']['note'],
		'چطور پرداخت کنم؟' => 'پلن دلخواهت رو انتخاب کن، وارد حساب شو، مبلغ رو کارت‌به‌کارت کن و رسیدش رو از میز کارت بفرست. اشتراک بعد از تأیید رسید فعال می‌شه.',
		'اگه راضی نبودم؟' => 'تا ۷ روز بعد از پرداخت، بدون هیچ سؤالی پولت برمی‌گرده.',
	),
	'حریم خصوصی' => array(
		'کسی دستورهای من رو می‌بینه؟' => 'نه. ماشین‌حساب رایگان چیزی ذخیره نمی‌کنه. توی سودپز پرو هم دستورها و قیمت‌هات رو فقط خودت می‌بینی.',
		'شماره‌م رو برای تبلیغ استفاده می‌کنید؟' => 'نه. شماره‌ت فقط برای همون کاری که فرمش رو پر کردی استفاده می‌شه.',
	),
);
$sp_group_meta = array(
	'درباره‌ی سودپز' => array( 'about', 'spark', 'آشنایی با سودپز', 'coral' ),
	'قیمت مواد و حساب‌ها' => array( 'costs', 'calc', 'محاسبات و قیمت مواد', 'teal' ),
	'عضویت و پرداخت' => array( 'plans', 'tag', 'اشتراک و پرداخت', 'gold' ),
	'حریم خصوصی' => array( 'privacy', 'lock', 'حریم خصوصی', 'plum' ),
);
$sp_total = array_sum( array_map( 'count', $sp_faq ) );
?>
<section class="sp-faq-home" data-faq-root aria-label="مرکز راهنمای سودپز">
	<div class="sp-wrap">
		<div class="sp-faq-home__hero">
			<div class="sp-faq-home__intro">
				<span class="sp-help__eyebrow"><?php echo sp_icon( 'book', 18 ); ?> مرکز راهنمای سودپز</span>
				<h1>سؤالی داری؟ <span>جوابت اینجاست.</span></h1>
				<p>از قیمت‌گذاری اولین کیک تا اشتراک پرو؛ جواب سؤال‌های رایج رو یکجا پیدا کن.</p>
				<div class="sp-faq-home__search" data-faq-search-wrap hidden>
					<label for="sp-faq-search" class="screen-reader-text">جست‌وجو در سؤال‌ها و جواب‌ها</label>
					<?php echo sp_icon( 'search', 23 ); ?><input id="sp-faq-search" type="search" placeholder="مثلاً قیمت اشتراک، دستمزد یا مواد اولیه…" autocomplete="off" aria-controls="sp-faq-results"><button type="button" data-faq-clear hidden aria-label="پاک کردن جست‌وجو">×</button>
				</div>
			</div>
			<aside class="sp-faq-home__help">
				<span class="sp-faq-home__help-icon"><?php echo sp_icon( 'users', 27 ); ?></span>
				<div><small>پشتیبانی سودپز</small><h2>جوابت رو پیدا نکردی؟</h2><p>از تیم سودپز بپرس. معمولاً تا ۲۴ ساعت جواب می‌دیم.</p></div>
				<a class="sp-btn sp-btn--paper" href="<?php echo esc_url( sp_url( 'contact' ) ); ?>">ارتباط با پشتیبانی <?php echo sp_icon( 'arrow', 17 ); ?></a>
			</aside>
		</div>

		<nav class="sp-faq-home__categories" aria-label="دسته‌بندی سؤال‌ها">
			<a href="#sp-faq-results" data-faq-filter="all" class="sp-faq-home__category is-active" aria-current="true"><span class="sp-faq-home__icon is-neutral"><?php echo sp_icon( 'list', 23 ); ?></span><span><b>همه سؤال‌ها</b><small><?php echo esc_html( sp_fa( $sp_total ) ); ?> سؤال</small></span></a>
			<?php foreach ( $sp_faq as $sp_group => $sp_items ) : $sp_meta = $sp_group_meta[ $sp_group ]; ?>
				<a href="#faq-<?php echo esc_attr( $sp_meta[0] ); ?>" class="sp-faq-home__category" data-faq-filter="<?php echo esc_attr( $sp_meta[0] ); ?>"><span class="sp-faq-home__icon is-<?php echo esc_attr( $sp_meta[3] ); ?>"><?php echo sp_icon( $sp_meta[1], 23 ); ?></span><span><b><?php echo esc_html( $sp_meta[2] ); ?></b><small><?php echo esc_html( sp_fa( count( $sp_items ) ) ); ?> سؤال</small></span></a>
			<?php endforeach; ?>
		</nav>
		<div class="sp-faq-home__list" id="sp-faq-results">
			<div class="sp-faq-home__list-head"><h2>سؤال‌ها و جواب‌ها</h2><span data-faq-count role="status" aria-live="polite"><?php echo esc_html( sp_fa( $sp_total ) ); ?> سؤال</span></div>
			<div class="sp-faq-home__groups">
			<?php foreach ( $sp_faq as $sp_group => $sp_items ) : $sp_meta = $sp_group_meta[ $sp_group ]; ?>
				<section class="sp-faq-home__group" id="faq-<?php echo esc_attr( $sp_meta[0] ); ?>" data-faq-group="<?php echo esc_attr( $sp_meta[0] ); ?>">
					<header><span class="sp-faq-home__icon is-<?php echo esc_attr( $sp_meta[3] ); ?>"><?php echo sp_icon( $sp_meta[1], 21 ); ?></span><h3><?php echo esc_html( $sp_group ); ?></h3><span class="sp-faq-home__group-count" data-faq-group-count><?php echo esc_html( sp_fa( count( $sp_items ) ) ); ?> سؤال</span></header>
					<?php foreach ( $sp_items as $sp_qn => $sp_an ) : ?>
						<details class="sp-faq sp-faq-home__question" data-faq-question><summary><?php echo esc_html( $sp_qn ); ?><span class="sp-faq-home__toggle" aria-hidden="true"></span></summary><p><?php echo esc_html( $sp_an ); ?></p></details>
					<?php endforeach; ?>
				</section>
			<?php endforeach; ?>
			</div>
			<div class="sp-faq-home__empty" data-faq-empty hidden><span><?php echo sp_icon( 'search', 32 ); ?></span><h3>سؤالی با این عبارت پیدا نشد.</h3><p>با کلمات ساده‌تر امتحان کن یا مستقیماً از ما بپرس.</p><button type="button" class="sp-btn sp-btn--paper" data-faq-reset>نمایش همه سؤال‌ها</button></div>
		</div>
		<div class="sp-faq-home__bottom"><span class="sp-faq-home__icon is-coral"><?php echo sp_icon( 'send', 24 ); ?></span><div><h3>هنوز سؤالی داری؟</h3><p>هر سؤالی درباره‌ی سودپز داری، برامون بنویس.</p></div><a class="sp-btn sp-btn--coral" href="<?php echo esc_url( sp_url( 'contact' ) . '#form' ); ?>">ارسال پیام <?php echo sp_icon( 'arrow', 18 ); ?></a></div>
	</div>
</section>
<script>
(function () {
	var root = document.querySelector('[data-faq-root]');
	if (!root) return;
	var search = root.querySelector('#sp-faq-search'), clear = root.querySelector('[data-faq-clear]'), groups = Array.from(root.querySelectorAll('[data-faq-group]'));
	var buttons = Array.from(root.querySelectorAll('[data-faq-filter]')), active = 'all';
	var digits = '۰۱۲۳۴۵۶۷۸۹';
	function normalize(s) {
		return s.normalize('NFKC').toLowerCase().replace(/[يى]/g, 'ی').replace(/ك/g, 'ک').replace(/[۰-۹٠-٩]/g, function(c){ return String(c.charCodeAt(0) % 16); }).replace(/[\u064b-\u065f\u0670\u200c\u200d]/g, '').replace(/[^\p{L}\p{N}]+/gu, '');
	}
	function count(n) { return String(n).replace(/\d/g, function(d){return digits[Number(d)];}) + ' سؤال'; }
	function filter() {
		var terms = search.value.trim().split(/\s+/).map(normalize).filter(Boolean), total = 0, visibleGroups = 0;
		buttons.forEach(function(b){var on = b.dataset.faqFilter === active; b.classList.toggle('is-active', on); if(on) b.setAttribute('aria-current','true'); else b.removeAttribute('aria-current');});
		groups.forEach(function(group){
			var visible = 0;
			group.querySelectorAll('[data-faq-question]').forEach(function(q){
				var hay = normalize(q.textContent);
				var on = (active === 'all' || active === group.dataset.faqGroup) && terms.every(function(term){return hay.indexOf(term) !== -1;});
				q.hidden = !on; if(on) visible++;
			});
			group.hidden = !visible; if(visible) visibleGroups++; group.querySelector('[data-faq-group-count]').textContent = count(visible); total += visible;
		});
		root.querySelector('.sp-faq-home__groups').classList.toggle('is-single', visibleGroups === 1);
		root.querySelector('[data-faq-count]').textContent = count(total);
		root.querySelector('[data-faq-empty]').hidden = total !== 0;
		clear.hidden = !search.value;
	}
	buttons.forEach(function(b){b.addEventListener('click',function(e){e.preventDefault();active=b.dataset.faqFilter;filter();});});
	search.addEventListener('input',function(){active='all';filter();});
	clear.addEventListener('click',function(){search.value='';active='all';filter();search.focus();});
	root.querySelector('[data-faq-reset]').addEventListener('click',function(){search.value='';active='all';filter();search.focus();});
	root.querySelector('[data-faq-search-wrap]').hidden = false;
	filter();
})();
</script>
<?php
// داده‌ی ساختاریافته برای نمایش سؤال‌ها در نتایج گوگل
$sp_ld = array( '@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => array() );
foreach ( $sp_faq as $sp_items ) {
	foreach ( $sp_items as $sp_qn => $sp_an ) {
		$sp_ld['mainEntity'][] = array( '@type' => 'Question', 'name' => $sp_qn, 'acceptedAnswer' => array( '@type' => 'Answer', 'text' => $sp_an ) );
	}
}
echo '<script type="application/ld+json">' . wp_json_encode( $sp_ld, JSON_UNESCAPED_UNICODE ) . '</script>';
get_footer();
