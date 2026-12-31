<?php
/* صفحه‌ی ماشین‌حساب رایگان (نامک: calculator): دستورهای آماده + «دستور خودم» */
get_header();
$sp_date = sp_prices_latest_date();
?>

<section class="sp-section sp-section--tight">
	<div class="sp-wrap">
		<div class="sp-calc-hero">
			<div>
				<p class="sp-script">ماشین‌حساب رایگان</p>
				<h1 class="sp-h1">ماشین‌حساب قیمت کیک و غذای خانگی ۱۴۰۵</h1>
				<p class="sp-sub">یه دستور آماده انتخاب کن یا <b>دستور خودت</b> رو بساز: مواد، مقدار، دستمزد، گاز و بسته‌بندی. همون لحظه می‌بینی چند برات تموم می‌شه و چند بفروشی که سود کنی.</p>
				<?php if ( $sp_date ) : ?>
					<p class="sp-note"><?php echo sp_icon( 'tag', 20 ); ?> قیمت پیشنهادی مواد به‌روز تا <?php echo esc_html( $sp_date ); ?>. اگه ارزون‌تر یا گرون‌تر خریدی، قیمت خودت رو بنویس؛ یادش می‌مونه.</p>
				<?php else : ?>
					<p class="sp-note sp-note--warn"><?php echo sp_icon( 'bell', 20 ); ?> قیمت پیشنهادی مواد این هفته هنوز نیومده. فعلاً قیمتی که خودت خریدی رو بنویس.</p>
				<?php endif; ?>
			</div>
			<div class="sp-plate" id="sp-hero-plate" hidden><img class="sp-plate__img" id="sp-hero-img" alt="" decoding="async"></div>
		</div>

		<noscript><p class="sp-note sp-note--warn">ماشین‌حساب برای کار کردن به جاوااسکریپت نیاز داره. لطفاً جاوااسکریپت مرورگرت رو روشن کن.</p></noscript>

		<div class="sp-calc-form" id="sp-calc">
			<?php sp_kitchen_switch( 'چی می‌پزی؟' ); ?>

			<div class="sp-picker">
				<div class="sp-picker__head">
					<h2 class="sp-picker__title"><span data-only="sweet">کدوم کیک یا شیرینی؟</span><span data-only="food">کدوم غذا؟</span></h2>
					<label class="sp-picker__search"><?php echo sp_icon( 'search', 18 ); ?><input type="search" id="sp-rsearch" placeholder="جست‌وجوی دستور…" aria-label="جست‌وجوی دستور"></label>
				</div>
				<div class="sp-rgrid" id="sp-rgrid" role="group" aria-label="انتخاب دستور"></div>
			</div>

			<div class="sp-calc">
				<div class="sp-calc__inputs">
					<div class="sp-ed-head">
						<div class="sp-ed-head__name">
							<label class="sp-sr" for="sp-name">اسم دستور</label>
							<input id="sp-name" type="text" maxlength="60" placeholder="اسم کیک یا غذات">
							<span class="sp-ed-badge" id="sp-badge"></span>
						</div>
						<div class="sp-ed-actions">
							<span class="sp-ed-status" id="sp-status" aria-live="polite"></span>
							<button type="button" class="sp-btn sp-btn--coral sp-btn--sm" id="sp-save"><?php echo sp_icon( 'save', 18 ); ?><span>ذخیره در دستورهای من</span></button>
							<button type="button" class="sp-iconbtn" id="sp-dup" title="یه کپی بساز" aria-label="یه کپی بساز"><?php echo sp_icon( 'copy', 18 ); ?></button>
							<button type="button" class="sp-iconbtn sp-iconbtn--danger" id="sp-del" title="حذف این دستور" aria-label="حذف این دستور" hidden><?php echo sp_icon( 'trash', 18 ); ?></button>
						</div>
					</div>
					<p class="sp-ed-hint" id="sp-hint"></p>
					<div class="sp-plan" id="sp-plan" hidden></div>

					<div class="sp-field-row sp-field-row--3">
						<div class="sp-field">
							<label for="sp-yq">این دستور برای چند؟</label>
							<div class="sp-qty">
								<input id="sp-yq" type="text" inputmode="decimal">
								<select id="sp-yu" aria-label="واحد"></select>
							</div>
							<small>مقدار مواد خودکار به همین نسبت عوض می‌شه.</small>
						</div>
						<div class="sp-field">
							<label for="sp-hours">ساعت کار خودت</label>
							<input id="sp-hours" type="text" inputmode="decimal">
							<small>خرید، پخت، تزئین و شستن.</small>
						</div>
						<div class="sp-field">
							<label for="sp-wage">دستمزد هر ساعتت (تومان)</label>
							<input id="sp-wage" type="text" inputmode="numeric" placeholder="مثلاً ۱۰۰٬۰۰۰">
							<small>اگه حسابش نکنی، یعنی مجانی کار کردی.</small>
						</div>
					</div>

					<div class="sp-ing">
						<div class="sp-ing__head">
							<h2>مواد</h2>
							<small>مقدار رو با هر واحدی بنویس (گرم، پیمانه، قاشق، عدد…). قیمت برای «واحد خرید» هر ماده‌ست.</small>
						</div>
						<div class="sp-ilist" id="sp-ilist"></div>
						<div class="sp-iadd">
							<div class="sp-combo" id="sp-combo">
								<span class="sp-combo__ico"><?php echo sp_icon( 'plus', 18 ); ?></span>
								<input id="sp-iadd" type="text" autocomplete="off" placeholder="افزودن ماده: اسمش رو بنویس، مثلاً «خامه» یا «گوشت»" role="combobox" aria-expanded="false" aria-controls="sp-ilist-pop" aria-autocomplete="list">
								<ul class="sp-combo__pop" id="sp-ilist-pop" role="listbox" hidden></ul>
							</div>
							<button type="button" class="sp-linkbtn sp-ing-suggest-toggle" id="sp-ing-suggest-toggle"><?php echo sp_icon( 'plus', 16 ); ?> پیشنهاد ماده به کتابخانه عمومی</button>
							<div class="sp-ing-suggest" id="sp-ing-suggest" hidden>
								<p class="sp-ing-suggest__intro">اگر ماده‌ای در فهرست نیست، پیشنهادش بده. بعد از بررسی و تأیید مدیر برای همه‌ی کاربران به کتابخانه اضافه می‌شه.</p>
								<div class="sp-field-row sp-field-row--3">
									<div class="sp-field">
										<label for="sp-ing-suggest-name">نام ماده</label>
										<input id="sp-ing-suggest-name" type="text" maxlength="60" placeholder="مثلاً پنیر پارمزان" required>
									</div>
									<div class="sp-field">
										<label for="sp-ing-suggest-group">دسته‌بندی</label>
										<select id="sp-ing-suggest-group">
											<?php foreach ( sp_ing_groups() as $key => $label ) : ?>
												<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></option>
											<?php endforeach; ?>
										</select>
									</div>
									<div class="sp-field">
										<label for="sp-ing-suggest-unit">واحد خرید</label>
										<select id="sp-ing-suggest-unit">
											<?php foreach ( sp_units() as $unit => $meta ) : ?>
												<option value="<?php echo esc_attr( $unit ); ?>"<?php selected( 'کیلو', $unit ); ?>><?php echo esc_html( $unit ); ?></option>
											<?php endforeach; ?>
										</select>
									</div>
								</div>
								<div class="sp-ing-suggest__actions">
									<button type="button" class="sp-btn sp-btn--coral sp-btn--sm" id="sp-ing-suggest-submit">ارسال برای بررسی</button>
									<button type="button" class="sp-linkbtn" id="sp-ing-suggest-cancel">انصراف</button>
								</div>
								<p class="sp-ing-suggest__message" id="sp-ing-suggest-message" role="status" aria-live="polite"></p>
							</div>
						</div>
					</div>

					<div class="sp-costs">
						<h2><?php echo sp_icon( 'flame', 20 ); ?> هزینه‌های جانبی و سود</h2>
						<div class="sp-field-row">
							<div class="sp-field">
								<label for="sp-oven"><span data-only="sweet">گاز و برق هر ساعت فر (تومان)</span><span data-only="food">گاز هر ساعت اجاق (تومان)</span></label>
								<input id="sp-oven" type="text" inputmode="numeric">
							</div>
							<div class="sp-field">
								<label for="sp-ovenh"><span data-only="sweet">ساعت روشن بودن فر</span><span data-only="food">ساعت پخت روی گاز</span></label>
								<input id="sp-ovenh" type="text" inputmode="decimal">
							</div>
						</div>
						<div class="sp-field">
							<label for="sp-pack">بسته‌بندی (جعبه، ظرف، روبان…)</label>
							<div class="sp-qty">
								<input id="sp-pack" type="text" inputmode="numeric" placeholder="تومان">
								<select id="sp-packper" aria-label="بسته‌بندی برای"></select>
							</div>
						</div>
						<div class="sp-extras" id="sp-extras"></div>
						<button type="button" class="sp-linkbtn" id="sp-xadd"><?php echo sp_icon( 'plus', 18 ); ?> هزینه‌ی دیگه (پیک، تبلیغ، اجاره‌ی وسیله، کمیسیون…)</button>

						<div class="sp-margin" id="sp-margin-box">
							<div class="sp-margin__head">
								<span class="sp-margin__ico"><?php echo sp_icon( 'spark', 20 ); ?></span>
								<div>
									<label class="sp-margin__title" for="sp-margin">سود هدف تو</label>
									<p class="sp-margin__note">همه‌ی عددهای بالا فقط هزینه‌ان؛ این‌ها پولی نیست که برای خودت می‌مونه. سود هدف یعنی بعد از مواد، دستمزد و بقیه‌ی هزینه‌ها، چند درصد قیمت فروش سود خودت باشه.</p>
								</div>
							</div>
							<div class="sp-margin__row">
								<div class="sp-margin__input">
									<input id="sp-margin" type="text" inputmode="decimal" aria-describedby="sp-margin-hint">
									<span>٪</span>
								</div>
								<div class="sp-margin__chips" role="group" aria-label="سود هدف پیشنهادی">
									<button type="button" data-margin="20">۲۰٪</button>
									<button type="button" data-margin="30">۳۰٪</button>
									<button type="button" data-margin="40">۴۰٪</button>
								</div>
							</div>
							<p class="sp-margin__hint" id="sp-margin-hint">عددش رو بنویس تا سودت رو حساب کنم.</p>
						</div>
					</div>
				</div>

				<aside class="sp-calc__result" id="sp-result" aria-live="polite">
					<div class="sp-result">
						<div class="sp-result__head">
							<div class="sp-plate" id="r-plate" hidden><img class="sp-plate__img" id="r-img" alt="" decoding="async"></div>
							<b id="r-name"></b>
						</div>
						<div class="sp-result__row"><span>هزینه‌ی مواد</span><b id="r-mat">—</b></div>
						<div class="sp-result__row"><span>دستمزد</span><b id="r-wage">—</b></div>
						<div class="sp-result__row"><span>گاز، بسته‌بندی و بقیه</span><b id="r-other">—</b></div>
						<div class="sp-result__row sp-result__row--total"><span>قیمت تمام‌شده‌ی کل</span><b id="r-cost">—</b></div>
						<div class="sp-result__row" id="r-cu-row"><span id="r-cu-label">تمام‌شده‌ی هر واحد</span><b id="r-cost-unit">—</b></div>
						<div class="sp-split" id="r-split" hidden>
							<div class="sp-split__donut" id="r-donut" role="img" aria-label="سهم هر بخش از قیمت فروش"><span id="r-donut-c"></span></div>
							<ul class="sp-split__legend">
								<li style="--c:#F2A33A"><i></i>مواد <b id="s-mat"></b></li>
								<li style="--c:#7FC8C4"><i></i>دستمزد <b id="s-wage"></b></li>
								<li style="--c:#B9A3D6"><i></i>گاز و بقیه <b id="s-other"></b></li>
								<li style="--c:#5FD08F"><i></i>سود <b id="s-profit"></b></li>
							</ul>
						</div>
						<div class="sp-result__big">
							<span id="r-price-label">قیمت پیشنهادی</span>
							<b id="r-price">—</b>
							<small id="r-perkg"></small>
						</div>
						<div class="sp-field sp-sale-price" id="sp-sale-price">
							<label for="sp-current" id="r-current-label">قیمت فروش خودت (تومان)</label>
							<small id="r-current-help">مبلغی که از مشتری برای هر واحد می‌گیری یا قصد داری بگیری؛ نه تعداد فروش. وارد کردن این مبلغ اختیاریه.</small>
							<input id="sp-current" type="text" inputmode="numeric" placeholder="مثلاً ۷۵۰٬۰۰۰ تومان" aria-describedby="r-current-help">
							<button type="button" class="sp-sale-price__pick" id="sp-use-suggested" hidden>انتخاب قیمت پیشنهادی سودپز</button>
						</div>
						<div id="r-verdict" class="sp-verdict" hidden></div>
						<div class="sp-quote" id="r-quote-box" hidden>
							<div class="sp-quote__head"><b>متن قیمت پیشنهادی برای مشتری</b><small>بدون هزینه‌ها و سودت</small></div>
							<textarea id="r-quote" rows="4" aria-label="متن قیمت برای فرستادن به مشتری"></textarea>
							<button class="sp-btn sp-btn--paper sp-btn--sm" type="button" id="r-copy"><?php echo sp_icon( 'story', 18 ); ?><span>کپی برای دایرکت</span></button>
						</div>
						<?php if ( sp_sm_enabled( get_current_user_id() ) ) :
							$dest = sp_dash_url().'#sales';
							if ( ! is_user_logged_in() ) $dest = add_query_arg( 'redirect_to', rawurlencode( $dest ), sp_url( 'register' ) ); ?>
						<div class="sp-sale-menu-cta">
							<b>از قیمت‌گذاری تا فروش آنلاین</b>
							<p>محصولت رو با قیمت دلخواهت به منوی آنلاین اضافه کن و لینک منوت رو برای مشتری‌ها بفرست. تا خودت تأیید نکنی، چیزی منتشر نمی‌شه.</p>
							<button type="button" class="sp-btn sp-btn--paper sp-btn--block" id="sm-transfer" data-url="<?php echo esc_url( $dest ); ?>">ساخت یا تکمیل منوی آنلاین <?php echo sp_icon( 'arrow', 16 ); ?></button>
						</div>
						<small id="sm-transfer-status" role="status"></small>
						<?php endif; ?>
						<div id="r-cta">
							<p class="sp-result__cta" id="r-cta-note">دستورت رو ذخیره کن تا هر وقت قیمت مرجع عوض شد، توی میز کار بررسی کنی و فقط روی دستورهای دلخواهت اعمال کنی.</p>
							<a class="sp-btn sp-pro-cta sp-btn--primary sp-btn--block" id="r-cta-btn" href="<?php echo esc_url( sp_url( 'founders' ) ); ?>">خرید پرو ویژه</a>
						</div>
					</div>
				</aside>
			</div>
		</div>
		<a class="sp-minibar" href="#sp-result" id="sp-minibar" hidden><span id="r-mini-label">قیمت نمونه</span><b id="r-mini">—</b><em>جزئیات ↓</em></a>
	</div>
</section>

<section class="sp-calc-lessons" aria-label="راهنمای کوتاه قیمت‌گذاری">
	<div class="sp-wrap">
		<header class="sp-calc-lessons__heading"><div><span class="sp-help__eyebrow"><?php echo sp_icon( 'book', 17 ); ?> نکته‌های قیمت‌گذاری</span><h2>چطور قیمت درست رو حساب کنیم؟</h2><p>فقط مواد اولیه نیست؛ دستمزد، انرژی و بسته‌بندی رو هم حساب کن.</p></div><a href="<?php echo esc_url( sp_url( 'guide' ) ); ?>">راهنمای کامل سودپز <?php echo sp_icon( 'arrow', 17 ); ?></a></header>
		<div class="sp-calc-lessons__types">
			<article><div class="sp-calc-lessons__title"><span class="sp-calc-lessons__icon is-coral"><?php echo sp_icon( 'cake', 25 ); ?></span><h3>قیمت کیک خانگی</h3></div><p>هزینه مواد، وقت خودت، فر و جعبه رو جمع کن تا بفهمی کیکت واقعاً چند برات تموم شده.</p><details><summary>فرمول محاسبه قیمت کیک</summary><p>تمام‌شده = مواد + (دستمزد ساعتی × ساعت کار) + (هزینه فر × ساعت فر) + بسته‌بندی.</p></details></article>
			<article><div class="sp-calc-lessons__title"><span class="sp-calc-lessons__icon is-teal"><?php echo sp_icon( 'pot', 25 ); ?></span><h3>قیمت هر پرس غذای خانگی</h3></div><p>هزینه کل دیگ رو حساب کن، تقسیم بر تعداد پرس و بعد هزینه ظرف هر پرس رو اضافه کن.</p><details><summary>فرمول محاسبه هر پرس غذا</summary><p>تمام‌شده هر پرس = (مواد + دستمزد × ساعت کار + گاز × ساعت پخت) ÷ تعداد پرس + ظرف هر پرس.</p></details></article>
		</div>
		<div class="sp-calc-lessons__margin">
			<div><span class="sp-calc-lessons__example">مثال آموزشی</span><h3>۳۰٪ روی قیمت، لزوماً ۳۰٪ سود نیست!</h3><p>فرض کن هزینه کیکت <b>۷۰۰ هزار تومان</b> شده. فرق این دو قیمت رو ببین:</p></div>
			<div class="sp-calc-lessons__compare">
				<div class="sp-calc-lessons__case is-low"><small>۳۰٪ اضافه به هزینه</small><strong>۹۱۰٬۰۰۰ <small>تومان</small></strong><div><span>سود واقعی</span><b>حدود ۲۳٪</b></div></div>
				<div class="sp-calc-lessons__case is-good"><small>با حاشیه سود ۳۰٪</small><strong>۱٬۰۰۰٬۰۰۰ <small>تومان</small></strong><div><span>سود واقعی</span><b>۳۰٪</b></div></div>
			</div>
			<details class="sp-calc-lessons__formula"><summary>فرمول قیمت فروش با حاشیه سود دلخواه</summary><p>قیمت پیشنهادی = قیمت تمام‌شده ÷ (۱ − درصد سود). عدد نهایی در ماشین‌حساب با توجه به مبلغ گرد می‌شه.</p></details>
		</div>
		<div class="sp-calc-lessons__tips">
			<div><?php echo sp_icon( 'clock', 21 ); ?><span><b>دستمزدت رو فراموش نکن.</b><small>خرید مواد و زمانی که کار می‌کنی هم هزینه دارن.</small></span></div>
			<div><?php echo sp_icon( 'refresh', 21 ); ?><span><b>قیمت‌ها رو به‌روز نگه دار.</b><small>وقتی مواد گرون می‌شن، قیمت سفارشت رو دوباره بررسی کن.</small></span></div>
			<div><?php echo sp_icon( 'bowl', 21 ); ?><span><b>اندازه پرس رو ثابت نگه دار.</b><small>هزینه خودت رو حساب کن، نه قیمت رستوران بغلی.</small></span></div>
		</div>
		<div class="sp-calc-lessons__faq">
			<div class="sp-calc-lessons__faq-head"><h2>هنوز سؤالی داری؟</h2><a href="<?php echo esc_url( sp_url( 'faq' ) ); ?>">همه سؤال‌های رایج <?php echo sp_icon( 'arrow', 17 ); ?></a></div>
			<div class="sp-calc-lessons__faq-grid">
				<details><summary>باید حسابداری بلد باشم؟</summary><p>نه. مواد کیک یا غذات رو وارد کن؛ بقیه حساب‌وکتاب با سودپز.</p></details>
				<details><summary>برای غذای خانگی هم کار می‌کنه؟</summary><p>آره؛ نوع «غذای خانگی» و تعداد پرس رو انتخاب کن.</p></details>
				<details><summary>قیمت پیشنهادی مواد از کجا میاد؟</summary><p>قیمت‌های مرجع از بسته‌های قابل مقایسه فروشگاهی بررسی می‌شن و هر زمان بخوای می‌تونی قیمت خرید خودت رو جایگزین کنی. پیشنهادها بدون انتخاب تو روی دستورها اعمال نمی‌شن.</p></details>
				<details><summary>می‌تونم ماده جدید اضافه کنم؟</summary><p>آره؛ ماده اختصاصی اضافه کن یا برای کتابخانه عمومی پیشنهاد بده.</p></details>
				<details><summary>دستورهام کجا ذخیره می‌شن؟</summary><p>محاسبه رایگانه و ثبت‌نام نمی‌خواد. برای ذخیره دستورها، <a href="<?php echo esc_url( sp_url( 'register' ) ); ?>">رایگان عضو شو</a>.</p></details>
				<details><summary>کسی دستور من رو می‌بینه؟</summary><p>دستورها و قیمت‌های شخصی در حساب خودت می‌مونن و عمومی نمی‌شن.</p></details>
				<details><summary>موقع قطعی اینترنت کار می‌کنه؟</summary><p>سرور داخل ایرانه؛ اگه اینترنت داخلی برقرار باشه ممکنه دسترسی داشته باشی. بدون اتصال اینترنت قابل استفاده نیست.</p></details>
			</div>
		</div>
	</div>
</section>

<?php get_footer(); ?>
