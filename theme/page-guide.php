<?php
/**
 * مرکز راهنمای سودپز: آموزش استفاده از ماشین‌حساب، حساب کاربری و امکانات پرو.
 * نامک صفحه: guide
 */
get_header();

$sp_guide_account_url   = is_user_logged_in() ? sp_dash_url() : sp_url( 'register' );
$sp_guide_account_label = is_user_logged_in() ? 'رفتن به میز کار من' : 'ساخت حساب رایگان';

$sp_guide_faq = array(
	array(
		'q' => 'برای استفاده از ماشین‌حساب باید ثبت‌نام کنم؟',
		'a' => 'نه. محاسبه‌ی قیمت برای همه رایگانه و بدون ثبت‌نام انجام می‌شه. فقط برای اینکه دستورها و قیمت‌های اختصاصی‌ات توی حسابت ذخیره بشن و بعداً بهشون دسترسی داشته باشی، باید عضو بشی.',
	),
	array(
		'q' => 'می‌تونم قیمت غذای خونگی رو هم حساب کنم؟',
		'a' => 'بله. بالای ماشین‌حساب از سوئیچ «شیرینی» و «غذای خانگی»، غذای خانگی رو انتخاب کن. بعد تعداد پرس دیگ، مواد، زمان کار، گاز اجاق و ظرف هر پرس رو وارد کن.',
	),
	array(
		'q' => 'اگر دستورم توی فهرست دستورهای آماده نبود چی؟',
		'a' => 'گزینه‌ی «دستور خودم» رو انتخاب کن. اسم دستور، مقدار خروجی و مواد مصرفی رو وارد کن و هزینه‌های مربوط به همون دستور رو بنویس.',
	),
	array(
		'q' => 'قیمت هر ماده‌ی اولیه رو چطور وارد کنم؟',
		'a' => 'مقدار مصرفی رو در دستور وارد کن و قیمت رو بر اساس واحد خریدی که برای ماده نمایش داده شده بنویس؛ مثلاً قیمت هر کیلو، لیتر یا عدد. اگر قیمت پیشنهادی با قیمت خرید تو فرق داره، عدد خودت رو جایگزین کن.',
	),
	array(
		'q' => 'می‌تونم قیمت پیشنهادی مواد رو تغییر بدم؟',
		'a' => 'بله. قیمت خرید خودت رو وارد کن تا محاسبه بر اساس همون عدد انجام بشه. اگر وارد حسابت شده باشی، قیمت اختصاصی‌ات در حساب کاربری ذخیره می‌شه.',
	),
	array(
		'q' => 'چرا بعضی از دستورهای من فقط‌خواندنی شدن؟',
		'a' => 'بعد از پایان دوره‌ی آزمایشی، در پلن رایگان فقط یک دستور قابل ویرایش می‌مونه و بقیه‌ی دستورهای ذخیره‌شده فقط برای مشاهده در دسترسن. قیمت‌های ذخیره‌شده‌ی اون دستورها هم روی قیمت‌های زمان پایان دوره ثابت می‌مونن؛ می‌تونی قیمت امروز رو جداگانه ببینی یا پلن پرو رو فعال کنی.',
	),
	array(
		'q' => 'اگر ماده‌ای در فهرست نبود، چطور اضافه‌اش کنم؟',
		'a' => 'بعد از ورود به حساب، از بخش «پیشنهاد ماده به کتابخانه عمومی» در ماشین‌حساب، نام، دسته‌بندی و واحد خریدش رو بفرست. پیشنهاد بعد از بررسی و تأیید مدیر برای همه‌ی کاربران به کتابخانه اضافه می‌شه.',
	),
	array(
		'q' => 'دستورها و قیمت‌های من برای بقیه قابل مشاهده‌ست؟',
		'a' => 'نه. دستورها و قیمت‌های اختصاصی در حساب خودت ذخیره می‌شن و در صفحه‌ی عمومی کاربران دیگه نمایش داده نمی‌شن.',
	),
	array(
		'q' => 'از کجا بفهمم اشتراک پرو تا کی فعاله؟',
		'a' => 'وارد «میز کار من» شو و بخش «اشتراک من» رو باز کن. نوع پلن و در صورت زمان‌دار بودن، مدت باقی‌مونده یا تاریخ پایان اون‌جا نمایش داده می‌شه.',
	),
);

?>
<section class="sp-guide-hero">
	<div class="sp-wrap sp-guide-hero__grid">
		<div class="sp-guide-hero__copy">
			<p class="sp-script">راهنمای قدم‌به‌قدم سودپز</p>
			<h1 class="sp-h1">از دستور تا قیمت فروش؛ قدم‌به‌قدم با سودپز</h1>
			<p class="sp-sub">اینجا همه‌چیز رو با هم جلو می‌بریم؛ از انتخاب کیک یا غذای آماده تا وارد کردن مواد، حساب کردن هزینه‌ها، ذخیره‌ی دستورها و استفاده از امکانات پرو.</p>
			<div class="sp-guide-hero__actions">
				<a class="sp-btn sp-btn--coral" href="<?php echo esc_url( sp_url( 'calculator' ) ); ?>"><?php echo sp_icon( 'calc', 18 ); // phpcs:ignore ?>شروع محاسبه‌ی رایگان</a>
				<a class="sp-btn sp-btn--ghost" href="<?php echo esc_url( $sp_guide_account_url ); ?>"><?php echo sp_icon( 'user', 18 ); // phpcs:ignore ?><?php echo esc_html( $sp_guide_account_label ); ?></a>
			</div>
			<div class="sp-guide-hero__facts" aria-label="ویژگی‌های راهنما">
				<span><b><?php echo sp_icon( 'check', 15 ); // phpcs:ignore ?>بدون نیاز به حسابداری</b><small>عددها رو وارد کن؛ سودپز حساب می‌کنه.</small></span>
				<span><b><?php echo sp_icon( 'phone', 15 ); // phpcs:ignore ?>بدون نصب برنامه</b><small>با مرورگر گوشی یا کامپیوتر.</small></span>
			</div>
		</div>
		<div class="sp-guide-hero__visual" aria-label="نمایی از مراحل قیمت‌گذاری در سودپز">
			<div class="sp-guide-hero__visual-card">
				<div class="sp-guide-hero__visual-top"><span>حساب‌وکتاب یه دستور</span><span class="sp-guide-hero__live"><?php echo sp_icon( 'check', 13 ); // phpcs:ignore ?>مرحله‌به‌مرحله</span></div>
				<div class="sp-guide-hero__equation">
					<div><span>مواد اولیه</span><b><?php echo sp_icon( 'plus', 17 ); // phpcs:ignore ?></b></div>
					<div><span>دستمزد</span><b><?php echo sp_icon( 'plus', 17 ); // phpcs:ignore ?></b></div>
					<div><span>گاز و بسته‌بندی</span><b><?php echo sp_icon( 'plus', 17 ); // phpcs:ignore ?></b></div>
				</div>
				<div class="sp-guide-hero__total"><span>قیمت تمام‌شده</span><b><?php echo sp_icon( 'arrow', 18 ); // phpcs:ignore ?></b></div>
				<div class="sp-guide-hero__profit"><span><?php echo sp_icon( 'spark', 17 ); // phpcs:ignore ?>سود هدف تو</span><b>قیمت پیشنهادی فروش</b></div>
			</div>
			<span class="sp-guide-hero__orbit sp-guide-hero__orbit--one" aria-hidden="true"></span>
			<span class="sp-guide-hero__orbit sp-guide-hero__orbit--two" aria-hidden="true"></span>
		</div>
	</div>
</section>

<section class="sp-guide-start" id="guide-start">
	<div class="sp-wrap">
		<div class="sp-guide-heading">
			<p class="sp-script">شروع سریع</p>
			<h2>برای شروع فقط سه قدم فاصله داری</h2>
			<p>اگر عجله داری، همین مسیر کوتاه رو برو؛ جزئیات هر مرحله پایین‌تر توضیح داده شده.</p>
		</div>
		<div class="sp-guide-quick-grid">
			<article class="sp-guide-quick">
				<span class="sp-guide-quick__n">۱</span>
				<span class="sp-guide-quick__ico"><?php echo sp_icon( 'cake', 23 ); // phpcs:ignore ?></span>
				<h3>چی می‌پزی؟</h3>
				<p>شیرینی یا غذای خانگی رو انتخاب کن؛ بعد یک دستور آماده بردار یا دستور خودت رو بساز.</p>
			</article>
			<article class="sp-guide-quick">
				<span class="sp-guide-quick__n">۲</span>
				<span class="sp-guide-quick__ico"><?php echo sp_icon( 'list', 23 ); // phpcs:ignore ?></span>
				<h3>هزینه‌هات رو وارد کن</h3>
				<p>مقدار مواد، دستمزد، زمان پخت، گاز و بسته‌بندی رو بنویس تا هزینه‌ی واقعی مشخص بشه.</p>
			</article>
			<article class="sp-guide-quick">
				<span class="sp-guide-quick__n">۳</span>
				<span class="sp-guide-quick__ico"><?php echo sp_icon( 'spark', 23 ); // phpcs:ignore ?></span>
				<h3>قیمتت رو ببین</h3>
				<p>قیمت تمام‌شده و قیمت پیشنهادی رو ببین؛ بعد با قیمت فعلی فروشت مقایسه کن.</p>
			</article>
		</div>
	</div>
</section>

<nav class="sp-guide-toc" aria-label="فهرست راهنمای سودپز">
	<div class="sp-wrap">
		<span class="sp-guide-toc__label"><?php echo sp_icon( 'book', 17 ); // phpcs:ignore ?>توی این راهنما</span>
		<a href="#guide-calculator">محاسبه‌ی قیمت</a>
		<a href="#guide-ingredients">مواد اولیه</a>
		<a href="#guide-account">ذخیره و میز کار</a>
		<a href="#guide-plans">رایگان و پرو</a>
		<a href="#guide-faq">سؤالات رایج</a>
	</div>
</nav>

<section class="sp-guide-section" id="guide-calculator">
	<div class="sp-wrap">
		<div class="sp-guide-heading">
			<p class="sp-script">۱. ماشین‌حساب</p>
			<h2>چطور قیمت یک کیک یا غذا رو حساب کنی؟</h2>
			<p>ماشین‌حساب سودپز برای هر دو آشپزخونه طراحی شده. این مراحل رو به ترتیب انجام بده.</p>
		</div>

		<div class="sp-guide-step-grid">
			<article class="sp-guide-step" data-step="۰۱">
				<span class="sp-guide-step__ico"><?php echo sp_icon( 'cake', 22 ); // phpcs:ignore ?></span>
				<h3>نوع محصول رو انتخاب کن</h3>
				<p>بالای ماشین‌حساب، «شیرینی» یا «غذای خانگی» رو انتخاب کن. فهرست دستورهای آماده متناسب با انتخابت نمایش داده می‌شه.</p>
			</article>
			<article class="sp-guide-step" data-step="۰۲">
				<span class="sp-guide-step__ico"><?php echo sp_icon( 'book', 22 ); // phpcs:ignore ?></span>
				<h3>دستور آماده یا دستور خودت</h3>
				<p>برای شروع سریع، یکی از دستورهای آماده رو انتخاب کن. اگر محصولت توی فهرست نیست، «دستور خودم» رو بزن و از صفر بسازش.</p>
			</article>
			<article class="sp-guide-step" data-step="۰۳">
				<span class="sp-guide-step__ico"><?php echo sp_icon( 'box', 22 ); // phpcs:ignore ?></span>
				<h3>مقدار خروجی و زمان کارت</h3>
				<p>مشخص کن دستور برای چند کیلو، عدد یا پرس آماده می‌شه. بعد ساعت کار خودت و دستمزد هر ساعت رو وارد کن؛ زمان خرید، آماده‌سازی و شستن ظرف‌ها رو هم حساب کن.</p>
			</article>
			<article class="sp-guide-step" data-step="۰۴">
				<span class="sp-guide-step__ico"><?php echo sp_icon( 'list', 22 ); // phpcs:ignore ?></span>
				<h3>مواد و مقدار مصرفی</h3>
				<p>مواد دستور رو یکی‌یکی اضافه کن و مقدار مصرفی هرکدوم رو بنویس. قیمت هر ماده بر اساس واحد خریدش محاسبه می‌شه؛ مثلاً قیمت هر کیلو آرد یا هر عدد تخم‌مرغ.</p>
			</article>
			<article class="sp-guide-step" data-step="۰۵">
				<span class="sp-guide-step__ico"><?php echo sp_icon( 'flame', 22 ); // phpcs:ignore ?></span>
				<h3>هزینه‌های جانبی رو جا ننداز</h3>
				<p>هزینه‌ی هر ساعت فر یا اجاق و مدت روشن بودنش رو وارد کن. بسته‌بندی رو هم برای کل دستور یا هر واحد، متناسب با نوع محصول، مشخص کن. هزینه‌هایی مثل پیک، تبلیغ یا کمیسیون رو هم می‌تونی اضافه کنی.</p>
			</article>
			<article class="sp-guide-step" data-step="۰۶">
				<span class="sp-guide-step__ico"><?php echo sp_icon( 'tag', 22 ); // phpcs:ignore ?></span>
				<h3>سود هدفت رو تعیین کن</h3>
				<p>درصد سود موردنظرت رو بنویس یا یکی از پیشنهادهای ۲۰، ۳۰ و ۴۰ درصد رو انتخاب کن. سود هدف سهم سود از قیمت فروشه، نه صرفاً درصدی که روی هزینه می‌کشی.</p>
			</article>
		</div>

		<div class="sp-guide-result">
			<div class="sp-guide-result__copy">
				<p class="sp-guide-result__kicker"><?php echo sp_icon( 'check', 17 ); // phpcs:ignore ?>نتیجه‌ی محاسبه</p>
				<h3>فقط یک عدد نمی‌بینی؛ می‌فهمی پولت کجا می‌ره.</h3>
				<p>سودپز هزینه‌ی مواد، دستمزد و سایر هزینه‌ها رو جدا نشون می‌ده؛ بعد قیمت تمام‌شده و قیمت پیشنهادی رو نمایش می‌ده. در کادر «قیمت فروش خودت»، مبلغی که از مشتری برای هر عدد، کیلو یا پرس می‌گیری یا قصد داری بگیری رو به تومان وارد کن، نه تعداد سفارش. سودپز نشون می‌ده با اون قیمت سود می‌کنی یا ضرر.</p>
				<a class="sp-guide-text-link" href="<?php echo esc_url( sp_url( 'calculator' ) ); ?>">رفتن به ماشین‌حساب <?php echo sp_icon( 'arrow', 16 ); // phpcs:ignore ?></a>
			</div>
			<div class="sp-guide-result__list">
				<span><i><?php echo sp_icon( 'box', 17 ); // phpcs:ignore ?></i>هزینه‌ی مواد</span>
				<span><i><?php echo sp_icon( 'clock', 17 ); // phpcs:ignore ?></i>دستمزد</span>
				<span><i><?php echo sp_icon( 'flame', 17 ); // phpcs:ignore ?></i>گاز، بسته‌بندی و هزینه‌های دیگر</span>
				<strong><i><?php echo sp_icon( 'check', 17 ); // phpcs:ignore ?></i>قیمت تمام‌شده و قیمت پیشنهادی</strong>
			</div>
		</div>
		<div class="sp-guide-tip">
			<b><?php echo sp_icon( 'spark', 18 ); // phpcs:ignore ?>یه نکته‌ی حسابگرانه</b>
			<p>قیمت پیشنهادی رو با قیمت بازار مقایسه کن، اما فقط برای رقابت، از هزینه‌ی واقعی کارت پایین‌تر نیا. تصمیم نهایی قیمت فروش همیشه با خودته. <?php if ( sp_sm_enabled( get_current_user_id() ) ) : ?>بعد از انتخاب قیمت، می‌تونی محصول رو به منوی آنلاین اختصاصی اضافه کنی و لینک منو رو برای مشتری بفرستی.<?php endif; ?></p>
		</div>
	</div>
</section>

<section class="sp-guide-section sp-guide-section--tint" id="guide-ingredients">
	<div class="sp-wrap">
		<div class="sp-guide-heading">
			<p class="sp-script">۲. مواد اولیه</p>
			<h2>قیمت مواد رو یک‌بار درست تنظیم کن</h2>
			<p>قیمت مواد می‌تونه عوض بشه؛ برای همین مهمه بدونی سودپز چطور با قیمت پیشنهادی و قیمت خرید خودت کار می‌کنه.</p>
		</div>
		<div class="sp-guide-columns">
			<article class="sp-guide-info">
				<span class="sp-guide-info__ico"><?php echo sp_icon( 'tag', 23 ); // phpcs:ignore ?></span>
				<h3>قیمت پیشنهادی مواد</h3>
				<p>برای مواد موجود در کتابخانه، قیمت مرجع پیشنهادی نمایش داده می‌شه. تاریخ به‌روزرسانی قیمت‌ها رو بالای ماشین‌حساب ببین؛ قیمت مرجع رو با قیمت خرید واقعی خودت مقایسه کن.</p>
			</article>
			<article class="sp-guide-info">
				<span class="sp-guide-info__ico"><?php echo sp_icon( 'refresh', 23 ); // phpcs:ignore ?></span>
				<h3>قیمت خرید خودت</h3>
				<p>اگر ماده‌ای رو ارزون‌تر یا گرون‌تر خریدی، قیمت خودت رو وارد کن. این عدد مبنای محاسبه‌ی تو می‌شه و برای اعضای واردشده در حساب ذخیره می‌شه.</p>
			</article>
			<article class="sp-guide-info">
				<span class="sp-guide-info__ico"><?php echo sp_icon( 'plus', 23 ); // phpcs:ignore ?></span>
				<h3>ماده‌ای که توی فهرست نیست</h3>
				<p>بعد از ورود به حساب، از بخش «پیشنهاد ماده به کتابخانه عمومی» نام، دسته‌بندی و واحد خرید رو بفرست. بعد از بررسی و تأیید مدیر، ماده به کتابخانه‌ی مشترک اضافه می‌شه.</p>
			</article>
		</div>
		<div class="sp-guide-tip sp-guide-tip--warm">
			<b><?php echo sp_icon( 'info', 18 ); // phpcs:ignore ?>فرق مقدار مصرف با واحد خرید</b>
			<p>ممکنه برای یک کیک ۲۰۰ گرم خامه مصرف کنی، اما قیمت خامه به‌صورت کیلویی نمایش داده بشه. مقدار مصرف رو با واحد مناسب وارد کن و قیمت رو برای واحد خرید بنویس تا هزینه‌ی مصرف‌شده حساب بشه.</p>
		</div>
	</div>
</section>

<section class="sp-guide-section" id="guide-account">
	<div class="sp-wrap">
		<div class="sp-guide-heading">
			<p class="sp-script">۳. حساب کاربری و میز کار</p>
			<h2>دستورهایی که ساختی، همیشه دم دستت باشن</h2>
			<p>محاسبه رایگانه؛ اما با ساخت حساب، می‌تونی دستورها و تنظیمات اختصاصی‌ات رو ذخیره کنی و از دستگاه‌های دیگه هم بهشون دسترسی داشته باشی.</p>
		</div>
		<div class="sp-guide-account-grid">
			<div class="sp-guide-account-card">
				<div class="sp-guide-account-card__top"><span><?php echo sp_icon( 'save', 22 ); // phpcs:ignore ?></span><b>ذخیره‌ی دستور</b></div>
				<p>بعد از ورود یا عضویت، روی «ذخیره در دستورهای من» بزن. دستورهای ذخیره‌شده در حساب تو نگهداری می‌شن. برای اعمال قیمت‌های مرجع تازه، از بخش «تغییر قیمت مواد» میز کار استفاده کن.</p>
				<a class="sp-guide-text-link" href="<?php echo esc_url( $sp_guide_account_url ); ?>"><?php echo esc_html( $sp_guide_account_label ); ?> <?php echo sp_icon( 'arrow', 16 ); // phpcs:ignore ?></a>
			</div>
			<div class="sp-guide-account-card">
				<div class="sp-guide-account-card__top"><span><?php echo sp_icon( 'copy', 22 ); // phpcs:ignore ?></span><b>کپی و مدیریت دستور</b></div>
				<p>از دکمه‌ی کپی برای ساخت نسخه‌ی جداگانه از یک دستور استفاده کن. اگر دستوری دیگه لازم نداری، می‌تونی حذفش کنی؛ قبل از حذف، مطمئن شو نسخه‌ی موردنیازت رو نگه داشتی.</p>
				<a class="sp-guide-text-link" href="<?php echo esc_url( sp_url( 'calculator' ) ); ?>">رفتن به دستورها <?php echo sp_icon( 'arrow', 16 ); // phpcs:ignore ?></a>
			</div>
		</div>

		<div class="sp-guide-dashboard">
			<div class="sp-guide-dashboard__head">
				<span><?php echo sp_icon( 'user', 22 ); // phpcs:ignore ?></span>
				<div><b>میز کار من چه بخش‌هایی داره؟</b><small>بعد از ورود، از منوی بالای سایت وارد میز کارت شو.</small></div>
			</div>
			<div class="sp-guide-dashboard__items">
				<div><b>خلاصه</b><p>تعداد دستورها، برآورد سود و نمای کلی وضعیتت.</p></div>
				<div><b>دستورهای من</b><p>فهرست دستورهای ذخیره‌شده و دسترسی به ویرایش هرکدوم.</p></div>
				<div><b>برای بعد ذخیره کردم</b><p>مطالب مجله‌ای که برای مطالعه‌ی بعدی نشان کرده‌ای.</p></div>
				<div><b>اشتراک من</b><p>نوع پلن، مدت باقی‌مانده و امکانات فعال حسابت.</p></div>
				<div><b>ارتقا به پرو</b><p>دیدن پلن‌ها و پیگیری مسیر فعال‌سازی اشتراک.</p></div>
			</div>
		</div>
	</div>
</section>

<section class="sp-guide-section sp-guide-section--tint" id="guide-plans">
	<div class="sp-wrap">
		<div class="sp-guide-heading">
			<p class="sp-script">۴. امکانات اشتراک</p>
			<h2>رایگان یا پرو؟ تفاوتشون چیه؟</h2>
			<p>برای حساب کردن قیمت می‌تونی رایگان شروع کنی. پرو برای وقتیه که می‌خوای چندین دستور رو نگه داری و تغییر قیمت مواد رو راحت‌تر مدیریت کنی.</p>
		</div>
		<div class="sp-guide-plan-grid">
			<article class="sp-guide-plan">
				<span class="sp-guide-plan__label">برای شروع</span>
				<h3>رایگان</h3>
				<ul>
					<li><?php echo sp_icon( 'check', 16 ); // phpcs:ignore ?>استفاده از ماشین‌حساب قیمت</li>
					<li><?php echo sp_icon( 'check', 16 ); // phpcs:ignore ?>ساخت حساب و ذخیره‌ی دستور</li>
					<li><?php echo sp_icon( 'check', 16 ); // phpcs:ignore ?>پس از دوره‌ی آزمایشی، یک دستور قابل ویرایش</li>
					<li><?php echo sp_icon( 'check', 16 ); // phpcs:ignore ?>مشاهده‌ی دستورهای دیگر به‌صورت فقط‌خواندنی</li>
				</ul>
				<p>بعد از پایان دوره‌ی آزمایشی، قیمت دستورهای ذخیره‌شده روی قیمت‌های زمان پایان دوره ثابت می‌مونه؛ امکان دیدن قیمت امروز هم وجود داره.</p>
			</article>
			<article class="sp-guide-plan sp-guide-plan--pro">
				<span class="sp-guide-plan__label"><?php echo sp_icon( 'spark', 14 ); // phpcs:ignore ?>برای کار جدی‌تر</span>
				<h3>پرو</h3>
				<ul>
					<li><?php echo sp_icon( 'check', 16 ); // phpcs:ignore ?>ذخیره و ویرایش هر تعداد دستور</li>
					<li><?php echo sp_icon( 'check', 16 ); // phpcs:ignore ?>بررسی تغییر قیمت مواد و اعمال روی دستورهای دلخواه</li>
					<li><?php echo sp_icon( 'check', 16 ); // phpcs:ignore ?>هشدار وقتی قیمت فروش از تمام‌شده کمتره</li>
					<li><?php echo sp_icon( 'check', 16 ); // phpcs:ignore ?>مدیریت راحت‌تر چند محصول در یک حساب</li>
				</ul>
				<a class="sp-btn sp-btn--coral sp-btn--block" href="<?php echo esc_url( sp_url( 'pricing' ) ); ?>">دیدن پلن‌ها و قیمت‌ها</a>
			</article>
		</div>
		<p class="sp-guide-plan-note">اگر دوره‌ی آزمایشی روی حسابت فعاله، وضعیت و روزهای باقی‌مونده رو در بخش «اشتراک من» ببین.</p>
	</div>
</section>

<section class="sp-guide-section" id="guide-faq">
	<div class="sp-wrap sp-guide-faq-wrap">
		<div class="sp-guide-heading">
			<p class="sp-script">۵. اگر هنوز سؤالی داری</p>
			<h2>سؤالات پرتکرار درباره‌ی استفاده از سودپز</h2>
			<p>جوابت رو این‌جا پیدا نکردی؟ <a href="<?php echo esc_url( sp_url( 'contact' ) ); ?>">با ما در تماس باش</a>.</p>
		</div>
		<div class="sp-guide-faq-list">
			<?php foreach ( $sp_guide_faq as $sp_item ) : ?>
				<details class="sp-faq">
					<summary><?php echo esc_html( $sp_item['q'] ); ?></summary>
					<p><?php echo esc_html( $sp_item['a'] ); ?></p>
				</details>
			<?php endforeach; ?>
		</div>
	</div>
</section>

<section class="sp-guide-final">
	<div class="sp-wrap">
		<div class="sp-guide-final__inner">
			<div>
				<p class="sp-script sp-script--light">خب، آماده‌ای؟</p>
				<h2>حالا نوبت حساب‌وکتاب اولین دستورته.</h2>
				<p>یه دستور انتخاب کن، هزینه‌هاش رو وارد کن و با خیال راحت‌تر قیمت بده.</p>
			</div>
			<a class="sp-btn sp-btn--paper" href="<?php echo esc_url( sp_url( 'calculator' ) ); ?>"><?php echo sp_icon( 'calc', 18 ); // phpcs:ignore ?>رفتن به ماشین‌حساب رایگان</a>
		</div>
	</div>
</section>

<?php
$sp_guide_schema = array(
	'@context'   => 'https://schema.org',
	'@type'      => 'FAQPage',
	'inLanguage' => 'fa-IR',
	'mainEntity' => array(),
);
foreach ( $sp_guide_faq as $sp_item ) {
	$sp_guide_schema['mainEntity'][] = array(
		'@type'          => 'Question',
		'name'           => $sp_item['q'],
		'acceptedAnswer' => array(
			'@type' => 'Answer',
			'text'  => $sp_item['a'],
		),
	);
}
echo '<script type="application/ld+json">' . wp_json_encode( $sp_guide_schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . '</script>';
get_footer();
