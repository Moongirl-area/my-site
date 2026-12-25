<?php
/* صفحه‌ی عضو بنیان‌گذار (نامک: founders) */
get_header();
$sp_s     = sp_settings();
$sp_founder = sp_founder_price();
$sp_discount = sp_pay_founder_savings();
$sp_state = isset( $_GET['sp'] ) ? sanitize_key( wp_unslash( $_GET['sp'] ) ) : '';
?>

<section class="sp-section">
	<div class="sp-wrap sp-founders">
		<div class="sp-founders__text">
			<p class="sp-script">فقط ۵۰ نفر</p>
			<h1 class="sp-h1">عضو بنیان‌گذار سودپز شو</h1>
			<p class="sp-lead">پنجاه نفر اول، سودپز پرو رو سالی <b><?php echo esc_html( sp_fa( $sp_founder ) ); ?> تومان</b> می‌گیرن<?php if ( $sp_discount > 0 ) : ?>، <?php echo esc_html( sp_fa( $sp_discount ) ); ?>٪ کمتر از قیمت سالانهٔ <?php echo esc_html( sp_fa( $sp_s['price_year'] ) ); ?> تومان<?php endif; ?>. تا وقتی اشتراکت رو تمدید کنی، قیمت بنیان‌گذاریت ثابت می‌مونه. برای قنادهای خونگی و آشپزهای غذای خانگی.</p>
			<?php if ( '' !== $sp_s['founders_left'] ) : ?>
				<p class="sp-note"><?php echo esc_html( sp_fa( $sp_s['founders_left'] ) ); ?> جا از ۵۰ تا مونده.</p>
			<?php endif; ?>

			<div class="sp-perks">
				<div class="sp-perk"><span class="sp-feature__ico" style="--c:#E8673C"><?php echo sp_icon( 'spark', 22 ); ?></span><b>پرو کامل، قبل از همه</b><small>هر امکان تازه، اول دست شما می‌رسه.</small></div>
				<div class="sp-perk"><span class="sp-feature__ico" style="--c:#149C98"><?php echo sp_icon( 'book', 22 ); ?></span><b>دستورهات رو ما وارد می‌کنیم</b><small>کیک یا غذا؛ برای ۳۰ نفر اول، رایگان.</small></div>
				<div class="sp-perk"><span class="sp-feature__ico" style="--c:#8A4FBF"><?php echo sp_icon( 'users', 22 ); ?></span><b>گروه بنیان‌گذارها</b><small>بگو چی کم داری. اول برای شما ساخته می‌شه.</small></div>
				<div class="sp-perk"><span class="sp-feature__ico" style="--c:#E9A23B"><?php echo sp_icon( 'lock', 22 ); ?></span><b>قیمت قفل، برای همیشه</b><small>سالی <?php echo esc_html( sp_fa( $sp_founder ) ); ?> تومان، تا هر وقت که تمدید کنی.</small></div>
			</div>

			<h2 class="sp-h3">چطوری عضو بشم؟</h2>
			<ol class="sp-howto">
				<li>فرم کنار رو پر کن (یه دقیقه هم طول نمی‌کشه).</li>
				<li>تا ۲۴ ساعت بهت پیام می‌دیم و شماره‌کارت رو می‌فرستیم.</li>
				<li>رسید واریز رو بفرست. تا ۲۴ ساعت بعد، عضویتت فعاله.</li>
			</ol>
			<p class="sp-small">تا ۷ روز بعد از پرداخت، اگه پشیمون شدی، بدون هیچ سؤالی پولت برمی‌گرده.</p>
		</div>

		<div class="sp-founders__form" id="join">
			<?php if ( 'sent' === $sp_state ) : ?>
				<div class="sp-verdict sp-verdict--good" role="status">
					<b>رسید، مرسی!</b><br>جات نگه داشته شد. تا ۲۴ ساعت بهت پیام می‌دیم.<br>
					<a class="sp-btn sp-btn--coral sp-btn--sm" style="margin-top:12px" href="<?php echo esc_url( sp_buy_url( 'founder' ) ); ?>">یا همین الان پرداخت کن</a>
				</div>
			<?php else : ?>
				<?php if ( 'invalid' === $sp_state ) : ?>
					<div class="sp-verdict sp-verdict--bad" role="alert">اسم و شماره‌ی موبایلت رو کامل بنویس (مثل ۰۹۱۲۱۲۳۴۵۶۷).</div>
				<?php elseif ( 'expired' === $sp_state ) : ?>
					<div class="sp-verdict sp-verdict--warn" role="alert">صفحه خیلی وقت باز مونده بود. یه بار دیگه بفرست.</div>
				<?php endif; ?>
				<div class="sp-buynow">
					<b>همین الان بنیان‌گذار شو</b>
					<p>اگه تصمیمت رو گرفتی، لازم نیست منتظر بمونی: عضو شو، مبلغ رو کارت‌به‌کارت کن و رسیدش رو توی میز کارت بفرست. حداکثر تا ۲۴ ساعت پروت فعال می‌شه.</p>
					<a class="sp-btn sp-btn--coral sp-btn--block" href="<?php echo esc_url( sp_buy_url( 'founder' ) ); ?>"><?php echo sp_icon( 'spark', 18 ); ?>عضو شو و پرداخت کن</a>
				</div>
				<p class="sp-or"><span>یا فعلاً فقط جات رو نگه دار</span></p>
				<h2>جات رو نگه دار</h2>
				<form class="sp-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="sp_founder">
					<input type="hidden" name="sp_nonce" value="<?php echo esc_attr( wp_create_nonce( 'sp_founder' ) ); ?>">
					<div class="sp-hp" aria-hidden="true"><label>وبسایت <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>

					<div class="sp-field">
						<label for="f-name">اسمت</label>
						<input id="f-name" name="name" type="text" required autocomplete="name">
					</div>
					<div class="sp-field">
						<label for="f-mobile">موبایل</label>
						<input id="f-mobile" name="mobile" type="tel" required inputmode="tel" autocomplete="tel" placeholder="۰۹۱۲۱۲۳۴۵۶۷" dir="ltr">
					</div>
					<div class="sp-field">
						<label for="f-city">شهر</label>
						<input id="f-city" name="city" type="text" autocomplete="address-level2">
					</div>
					<div class="sp-field">
						<label for="f-insta">پیج اینستاگرام (اختیاری)</label>
						<input id="f-insta" name="instagram" type="text" dir="ltr" placeholder="@">
					</div>
					<div class="sp-field">
						<span class="sp-label" id="f-kitchen-l"><b>چی می‌پزی؟</b></span>
						<div class="sp-radios" role="radiogroup" aria-labelledby="f-kitchen-l">
							<label><input type="radio" name="kitchen" value="sweet"> کیک و شیرینی</label>
							<label><input type="radio" name="kitchen" value="food"> غذای خانگی</label>
							<label><input type="radio" name="kitchen" value="both"> هر دو</label>
						</div>
					</div>
					<div class="sp-field">
						<label for="f-note">بیشتر چی می‌پزی و هفته‌ای حدوداً چند تا سفارش داری؟ (اختیاری)</label>
						<textarea id="f-note" name="note" rows="3"></textarea>
					</div>
					<button class="sp-btn sp-btn--coral sp-btn--block" type="submit">جام رو نگه دار</button>
					<p class="sp-small">شماره‌ت فقط برای همین پیام استفاده می‌شه. تبلیغ نمی‌فرستیم.</p>
				</form>
			<?php endif; ?>
		</div>
	</div>
</section>

<script>
(function () {
	// انتخاب پیش‌فرض «چی می‌پزی؟» از سوئیچ شیرینی | غذا
	var k = document.documentElement.getAttribute('data-k');
	var r = document.querySelector('.sp-radios input[value="' + k + '"]');
	if (r && !document.querySelector('.sp-radios input:checked')) { r.checked = true; }
})();
</script>
<?php get_footer(); ?>
