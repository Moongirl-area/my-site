<?php
/* صفحه‌ی قیمت‌ها (نامک: pricing) */
get_header();
$sp_s = sp_settings();
$sp_plans = sp_pay_plans();
$sp_founder_price = sp_fa( $sp_plans['founder']['price'] );
$sp_discount = sp_pay_founder_savings();
?>

<style>
/* 
 * استایل‌های جدید و اختصاصی پلن‌های قیمت‌گذاری
 * با تغییر کلاس‌ها به sp-pricing-card، تداخل با کلاس ماشین‌حساب کاملاً برطرف شده
 * و طراحی به شدت مدرن، خوانا و جذاب‌تر شده است.
 */
.sp-pricing-cards { 
	display: grid; 
	grid-template-columns: 1fr 1fr; 
	gap: 32px; 
	max-width: 900px; 
	margin: 48px auto 64px; 
	align-items: start;
}

@media (max-width: 768px) {
	.sp-pricing-cards { grid-template-columns: 1fr; gap: 24px; margin-top: 32px; }
}

.sp-pricing-card { 
	position: relative; 
	background: #ffffff; 
	border: 1px solid var(--line); 
	border-radius: 32px; 
	padding: 40px 32px; 
	display: flex; 
	flex-direction: column; 
	box-shadow: 0 4px 16px rgba(35, 35, 38, 0.02);
	transition: transform 0.3s ease, box-shadow 0.3s ease;
}

.sp-pricing-card:hover {
	transform: translateY(-6px);
	box-shadow: 0 16px 40px rgba(35, 35, 38, 0.06);
}

.sp-pricing-card--pro { 
	background: var(--ink); 
	border: none; 
	box-shadow: 0 20px 40px rgba(35, 35, 38, 0.15); 
}

.sp-pricing-card--pro:hover {
	box-shadow: 0 24px 50px rgba(232, 103, 60, 0.2); 
}

.sp-pricing-card__head {
	display: flex;
	flex-direction: column;
	margin-bottom: 32px;
	border-bottom: 1px solid rgba(0,0,0,0.06);
	padding-bottom: 24px;
}

.sp-pricing-card--pro .sp-pricing-card__head {
	border-bottom: 1px solid rgba(255,255,255,0.08);
}

.sp-pricing-card__ico { 
	display: grid; 
	place-items: center; 
	width: 64px; 
	height: 64px; 
	border-radius: 20px; 
	background: var(--stone); 
	color: var(--ink); 
	margin-bottom: 24px; 
}

.sp-pricing-card--pro .sp-pricing-card__ico { 
	background: var(--coral); 
	color: #fff; 
	box-shadow: 0 8px 24px rgba(232, 103, 60, 0.25);
}

.sp-pricing-card h2 { 
	font-size: 32px; 
	margin: 0 0 8px; 
	color: var(--ink);
}

.sp-pricing-card--pro h2 { 
	color: #ffffff; 
}

.sp-pricing-card__for { 
	color: var(--muted); 
	margin: 0; 
	font-size: 15px;
}

.sp-pricing-card--pro .sp-pricing-card__for { 
	color: #A09C96; 
}

.sp-pricing-card__price { 
	font-size: 42px; 
	font-weight: 900; 
	font-family: var(--display);
	color: var(--ink);
	margin: 24px 0 0;
	line-height: 1.1;
}

.sp-pricing-card--pro .sp-pricing-card__price {
	color: #ffffff;
}

.sp-pricing-card__price small { 
	font-size: 16px; 
	font-weight: 600; 
	color: var(--muted); 
	display: block;
	margin-top: 8px;
	font-family: "Vazirmatn", sans-serif;
}

.sp-pricing-card--pro .sp-pricing-card__price small {
	color: #A09C96;
}

.sp-pricing-card .sp-badge { 
	position: absolute; 
	top: -18px; 
	right: 32px; 
	background: var(--coral);
	color: #fff;
	padding: 8px 20px;
	border-radius: 20px;
	font-weight: 800;
	font-size: 14px;
	box-shadow: 0 6px 16px rgba(232, 103, 60, 0.35);
	z-index: 2;
}

.sp-pricing-card ul { 
	list-style: none; 
	padding: 0; 
	margin: 0 0 32px; 
	flex: 1; 
}

.sp-pricing-card li { 
	padding: 12px 0; 
	padding-inline-start: 46px; 
	position: relative; 
	font-size: 15px;
	line-height: 1.6;
	color: var(--ink);
}

.sp-pricing-card--pro li {
	color: #E6E3DB;
}

.sp-pricing-card li::before { 
	content: "✓"; 
	position: absolute; 
	inset-inline-start: 0; 
	top: 14px; 
	width: 28px; 
	height: 28px; 
	border-radius: 50%; 
	display: grid; 
	place-items: center; 
	font-size: 14px; 
	font-weight: 900; 
	background: #E1F2E9; 
	color: var(--good); 
	line-height: 1; 
}

.sp-pricing-card--pro li::before { 
	background: rgba(232, 103, 60, 0.15); 
	color: var(--coral); 
}

.sp-pricing-card .sp-btn {
	padding: 16px;
	font-size: 16px;
	border-radius: 16px;
	margin-top: auto;
}

.sp-pricing-card--pro .sp-small {
	font-size: 13px;
	line-height: 1.7;
	color: #A09C96;
	margin-top: 16px;
	text-align: center;
}
.sp-pricing-card__compare{margin:8px 0 0;color:#e8cba9;font-size:14px}
.sp-pricing-alternatives{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px;max-width:900px;margin:20px auto 36px}
.sp-pricing-alternatives article{display:flex;flex-direction:column;gap:8px;border:1px solid var(--line);border-radius:20px;padding:20px;background:#fff;min-width:0}
.sp-pricing-alternatives article.is-year{background:#fff7ec;border-color:#deb795}
.sp-pricing-alternatives h3,.sp-pricing-alternatives p{margin:0}.sp-pricing-alternatives b{font-size:clamp(20px,4vw,27px);line-height:1.6}.sp-pricing-alternatives b small{font-size:.75rem;font-weight:600}.sp-pricing-alternatives p{font-size:.85rem;color:var(--muted);margin-bottom:10px}.sp-pricing-alternatives a{margin-top:auto}
.sp-pricing-save{font-size:.78rem;color:#24563c;background:#e6f4e8;padding:5px 9px;border-radius:8px;align-self:start;font-weight:700}
@media(max-width:600px){.sp-pricing-alternatives{grid-template-columns:1fr}}
</style>

<div class="sp-banner">
	<div class="sp-wrap">
		فقط برای ۵۰ نفر: یک سال پرو با قیمت ثابت بنیان‌گذار.
		<?php if ( '' !== $sp_s['founders_left'] ) : ?>
			<?php echo esc_html( sp_fa( $sp_s['founders_left'] ) ); ?> جا مونده.
		<?php endif; ?>
		<a href="<?php echo esc_url( sp_url( 'founders' ) ); ?>">جات رو بگیر ←</a>
	</div>
</div>

<section class="sp-section">
	<div class="sp-wrap">
		<p class="sp-script sp-center">قیمت‌ها</p>
		<h1 class="sp-h1 sp-center">با خیال راحت قیمت بده، سودت رو بشناس.</h1>
		<p class="sp-sub sp-center">یه قیمت ساده، چه کیک بپزی چه غذای خانگی.</p>

		<div class="sp-pricing-cards">
			<div class="sp-pricing-card">
				<div class="sp-pricing-card__head">
					<span class="sp-pricing-card__ico"><?php echo sp_icon( 'calc', 32 ); ?></span>
					<h2>رایگان</h2>
					<p class="sp-pricing-card__for">برای اینکه ببینی به کارت میاد</p>
					<p class="sp-pricing-card__price">مجانی <small>برای همیشه</small></p>
				</div>
				<ul>
					<li>ماشین‌حساب عمومی قیمت کیک و غذا</li>
					<li><?php echo esc_html( sp_fa( function_exists( 'sp_trial_days' ) ? sp_trial_days() : 14 ) ); ?> روز پرو رایگان بعد از عضویت</li>
					<li>بعدش یه دستور ذخیره‌شده، برای همیشه رایگان</li>
				</ul>
				<a class="sp-btn sp-btn--line sp-btn--block" href="<?php echo esc_url( sp_url( 'calculator' ) ); ?>">همین الان حساب کن</a>
			</div>

			<div class="sp-pricing-card sp-pricing-card--pro">
				<span class="sp-badge"><?php echo $sp_discount > 0 ? esc_html( sp_fa( $sp_discount ) . '٪ کمتر از سالانه' ) : 'پیشنهاد ما'; ?></span>
				<div class="sp-pricing-card__head">
					<span class="sp-pricing-card__ico"><?php echo sp_icon( 'cake', 32 ); ?></span>
					<h2>پرو بنیان‌گذار</h2>
					<p class="sp-pricing-card__for">برای وقتی هر هفته سفارش داری</p>
					<p class="sp-pricing-card__price"><?php echo esc_html( $sp_founder_price ); ?> <small>تومان برای یک سال · پرداخت یکجا</small></p>
					<?php if ( $sp_plans['founder']['price'] < $sp_plans['year']['price'] ) : ?><p class="sp-pricing-card__compare">قیمت عادی سالانه: <s><?php echo esc_html( sp_fa( $sp_plans['year']['price'] ) ); ?> تومان</s></p><?php endif; ?>
				</div>
				<ul>
					<li>هر چند تا کیک و غذا که بخوای</li>
					<li>قیمت مرجع هفتگی حدود ۴۰ ماده، از خامه تا گوشت و برنج</li>
					<li>یه ماده گرون شد؟ انتخاب کن هزینهٔ کدوم دستورها به‌روز بشه</li>
					<li>قیمت هر کیلو، هر عدد یا هر پرس</li>
					<li>هشدار وقتی زیر قیمت تمام‌شده می‌فروشی</li>
					<li>دستورهای آماده‌ی کیک و غذای خونگی، با مقدار مواد</li>
					<li>عکس لیست قیمت و منوی هفتگی برای استوری (به‌زودی)</li>
				</ul>
				<a class="sp-btn sp-btn--coral sp-btn--block" href="<?php echo esc_url( sp_buy_url( 'founder' ) ); ?>">انتخاب اشتراک یک‌سالهٔ بنیان‌گذار</a>
				<p class="sp-small">عضو می‌شی، کارت‌به‌کارت می‌کنی و رسیدت رو توی میز کارت می‌فرستی. تا ۲۴ ساعت پروت فعال می‌شه.<br>قیمت بنیان‌گذار برای تمدید هم ثابت می‌مونه.</p>
			</div>
		</div>

		<h2 class="sp-h3 sp-center">پلن‌های عادی پرو</h2>
		<div class="sp-pricing-alternatives">
			<article><h3>پرو ماهانه</h3><b><?php echo esc_html( sp_fa( $sp_plans['month']['price'] ) ); ?> <small>تومان / ماه</small></b><p>برای شروع و استفاده منعطف.</p><a class="sp-btn sp-btn--line sp-btn--block" href="<?php echo esc_url( sp_buy_url( 'month' ) ); ?>">انتخاب ماهانه</a></article>
			<article class="is-year"><h3>پرو سالانه</h3><?php if ( sp_pay_year_savings() > 0 ) : ?><span class="sp-pricing-save"><?php echo esc_html( sp_fa( sp_pay_year_savings() ) ); ?> تومان صرفه‌جویی نسبت به ۱۲ پرداخت ماهانه</span><?php endif; ?><b><?php echo esc_html( sp_fa( $sp_plans['year']['price'] ) ); ?> <small>تومان / سال</small></b><p>معادل ماهانه حدود <?php echo esc_html( sp_fa( round( $sp_plans['year']['price'] / 12 / 1000 ) * 1000 ) ); ?> تومان؛ پرداخت یکجا.</p><a class="sp-btn sp-btn--coral sp-btn--block" href="<?php echo esc_url( sp_buy_url( 'year' ) ); ?>">انتخاب سالانه</a></article>
		</div>
		<div class="sp-worth">
			<div class="sp-worth__card"><span class="sp-feature__ico" style="--c:#E8673C"><?php echo sp_icon( 'cake', 22 ); ?></span><p><b>اگه کیک می‌پزی:</b> هر کیک ۶۰ هزار تومان زیر قیمت تمام‌شده؟ با ۱۲ سفارش، ۷۲۰ هزار تومان ضرر می‌کنی.</p></div>
			<div class="sp-worth__card"><span class="sp-feature__ico" style="--c:#3F8A4E"><?php echo sp_icon( 'pot', 22 ); ?></span><p><b>اگه غذا می‌پزی:</b> هر پرس فقط ۲۰ هزار تومان کم؟ با ۵۰ پرس در هفته، هر هفته ۱ میلیون تومان از جیبت می‌ره.</p></div>
		</div>
		<p class="sp-small sp-center">عددها نمونه‌ان. عدد واقعی خودت رو با ماشین‌حساب رایگان ببین.</p>

		<p class="sp-refund"><?php echo sp_icon( 'refund', 22 ); ?>تا ۷ روز بعد از پرداخت، بدون هیچ سؤالی پولت برمی‌گرده.</p>
	</div>
</section>

<?php get_footer(); ?>
