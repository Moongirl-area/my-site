<?php
/* درباره‌ی سودپز (نامک: about) */
get_header();
?>
<section class="sp-about-hero">
	<div class="sp-wrap sp-about-hero__grid">
		<div class="sp-about-hero__copy">
			<span class="sp-help__eyebrow"><?php echo sp_icon( 'spark', 18 ); ?> داستان سودپز</span>
			<h1>بپز، بفروش،<br><em>ضرر نکن!</em></h1>
			<p class="sp-about-hero__lead">سودپز، دستیار هوشمند کسب‌وکارهای خانگیه؛ برای اینکه با خیال راحت قیمت بدی، از هر سفارش سودت رو بشناسی و وقت بیشتری برای پختن داشته باشی.</p>
			<div class="sp-about-hero__actions"><a class="sp-btn sp-btn--coral" href="<?php echo esc_url( sp_url( 'calculator' ) ); ?>"><?php echo sp_icon( 'calc', 20 ); ?> اولین محاسبه رایگان</a><a class="sp-about-hero__link" href="<?php echo esc_url( sp_url( 'guide' ) ); ?>">سودپز چطور کار می‌کنه؟ <?php echo sp_icon( 'arrow', 18 ); ?></a></div>
			<p class="sp-about-hero__note"><?php echo sp_icon( 'check', 17 ); ?> بدون نیاز به نصب یا ثبت‌نام برای محاسبه</p>
		</div>
		<figure class="sp-about-hero__visual">
			<img src="<?php echo esc_url( sp_img_url( 'baking-hands.webp' ) ); ?>" alt="آماده‌سازی کیک شکلاتی در آشپزخانه" width="960" height="600" fetchpriority="high">
			<figcaption><span class="sp-about-hero__visual-icon"><?php echo sp_icon( 'cake', 25 ); ?></span><span><b>پختن، هنر توئه.</b><small>حساب‌وکتابش با سودپز.</small></span></figcaption>
		</figure>
	</div>
</section>
<section class="sp-about-story">
	<div class="sp-wrap sp-about-story__grid">
		<div class="sp-about-story__image"><img src="<?php echo esc_url( sp_img_url( 'blog-hero.webp' ) ); ?>" alt="میز آشپزخانه با غذا، کیک و ابزار محاسبه هزینه" loading="lazy" width="960" height="600"></div>
		<div class="sp-about-story__copy">
			<span class="sp-about-kicker">از یه دغدغه واقعی شروع شد</span>
			<h2>سفارش زیاد،<br>ولی سود چقدر؟</h2>
			<p>آخر ماهه؛ سفارش‌ها خوب بودن، دایرکت‌ها پر بودن، ولی حساب بانکی اون چیزی نیست که انتظار داشتی. این حال خیلی از قنادها و آشپزهای خونگیه.</p>
			<p>قیمت مواد مدام تغییر می‌کنه و بین خرید، پختن، بسته‌بندی و تحویل سفارش، فرصتی برای حساب‌وکتاب همه‌ی دستورها نمی‌مونه.</p>
			<p class="sp-about-story__quote">مشکل، بلد نبودن حساب نیست؛ <strong>کمبود وقت و نداشتن یه ابزار درست برای قیمت‌گذاریه.</strong></p>
		</div>
	</div>
</section>
<section class="sp-about-flow">
	<div class="sp-wrap">
		<header class="sp-about-heading"><span class="sp-about-kicker">راه‌حل ما</span><h2>از مواد اولیه تا قیمت فروش،<br>بدون سردرگمی.</h2><p>سودپز برای همین ساخته شده؛ سه کار مهم رو برات ساده می‌کنه.</p></header>
		<div class="sp-about-flow__cards">
			<article><div class="sp-about-flow__top"><span class="sp-about-icon is-coral"><?php echo sp_icon( 'calc', 28 ); ?></span><span class="sp-about-flow__number">۰۱</span></div><h3>هزینه واقعی هر سفارش</h3><p>از مواد اولیه و بسته‌بندی تا دستمزد و هزینه‌های پخت؛ ببین هر کیک یا هر پرس واقعاً چقدر برات تموم می‌شه.</p></article>
			<article><div class="sp-about-flow__top"><span class="sp-about-icon is-teal"><?php echo sp_icon( 'refresh', 28 ); ?></span><span class="sp-about-flow__number">۰۲</span></div><h3>قیمت‌های به‌روز مواد</h3><p>پیشنهاد تغییر قیمت‌ها رو ببین و خودت انتخاب کن روی کدوم دستورها اعمال بشن؛ لازم نیست همه‌چیز رو دوباره حساب کنی.</p></article>
			<article><div class="sp-about-flow__top"><span class="sp-about-icon is-gold"><?php echo sp_icon( 'tag', 28 ); ?></span><span class="sp-about-flow__number">۰۳</span></div><h3>قیمت‌گذاری با خیال راحت</h3><p>با توجه به هزینه و سود دلخواهت، قیمت پیشنهادی بگیر و بفهم قیمت فروش خودت چقدر سود یا ضرر داره.</p></article>
		</div>
	</div>
</section>
<section class="sp-about-audience">
	<div class="sp-wrap">
		<header class="sp-about-heading"><span class="sp-about-kicker">سودپز برای کیه؟</span><h2>هرچی می‌پزی، کسب‌وکارت ارزشمنده.</h2></header>
		<div class="sp-about-audience__grid">
			<article><img src="<?php echo esc_url( sp_img_url( 'cake-chocolate.webp' ) ); ?>" alt="کیک شکلاتی خانگی" width="440" height="440" loading="lazy"><div><span class="sp-about-kicker">از کیک تا شیرینی</span><h3>قنادهای خانگی</h3><p>کیک، کاپ‌کیک، دسر و شیرینی‌هات رو دقیق‌تر قیمت‌گذاری کن.</p></div></article>
			<article><img src="<?php echo esc_url( sp_img_url( 'food-zereshk.webp' ) ); ?>" alt="زرشک‌پلو با مرغ" width="440" height="440" loading="lazy"><div><span class="sp-about-kicker">از یه پرس تا چند سفارش</span><h3>آشپزهای خانگی</h3><p>هزینه هر دیگ، هر پرس و بسته‌بندی غذات رو حساب کن.</p></div></article>
		</div>
	</div>
</section>
<section class="sp-about-values">
	<div class="sp-wrap">
		<div class="sp-about-values__inner">
			<div class="sp-about-values__intro"><span class="sp-about-kicker">چیزی که برامون مهمه</span><h2>سودپز باید کار رو برات ساده‌تر کنه.</h2></div>
			<div class="sp-about-values__grid">
				<article><span class="sp-about-icon is-coral"><?php echo sp_icon( 'phone', 23 ); ?></span><h3>ساده، حتی روی گوشی</h3><p>نه اکسل لازمه، نه فرمول پیچیده. همه‌چیز از توی مرورگر در دسترسته.</p></article>
				<article><span class="sp-about-icon is-teal"><?php echo sp_icon( 'lock', 23 ); ?></span><h3>اختیار اطلاعات با توئه</h3><p>دستورها و قیمت‌های شخصی‌ات در حساب خودت می‌مونن و عمومی نمی‌شن.</p></article>
				<article><span class="sp-about-icon is-gold"><?php echo sp_icon( 'server', 23 ); ?></span><h3>ساخته‌شده برای ایران</h3><p>قیمت‌گذاری متناسب با کسب‌وکارهای خانگی ایران، با سرور داخل ایران.</p></article>
			</div>
		</div>
		<div class="sp-about-community">
			<div><span class="sp-about-kicker">با هم می‌سازیمش</span><h2>سودپز با نظر شما بهتر می‌شه.</h2><p>قناد یا آشپز خونگی هستی و جایی از کار حساب‌وکتاب برات سخت شده؟ تجربه و پیشنهادت رو برامون بنویس. برای ۵۰ عضو اول هم اشتراک یک‌ساله پرو ویژه با قیمت اختصاصی و ثابت در نظر گرفتیم.</p></div>
			<div class="sp-about-community__actions"><a class="sp-btn sp-btn--paper" href="<?php echo esc_url( sp_url( 'contact' ) ); ?>"><?php echo sp_icon( 'send', 19 ); ?> برامون بنویس</a><a class="sp-about-community__link" href="<?php echo esc_url( sp_url( 'founders' ) ); ?>">آشنایی با پرو ویژه <?php echo sp_icon( 'arrow', 17 ); ?></a></div>
		</div>
		<div class="sp-prose sp-about-extra"><?php while ( have_posts() ) : the_post(); the_content(); endwhile; ?></div>
		<?php sp_cta_box(); ?>
	</div>
</section>
<?php get_footer(); ?>
