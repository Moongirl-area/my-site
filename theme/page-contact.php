<?php
/* مرکز ارتباط و پشتیبانی (نامک: contact) */
get_header();
$sp_state = is_string( $_GET['sp'] ?? null ) ? sanitize_key( wp_unslash( $_GET['sp'] ) ) : '';
$sp_member = is_user_logged_in();
$sp_topics = sp_contact_topics();
$sp_icons = array( 'question' => 'book', 'technical' => 'refresh', 'founders' => 'tag', 'feature' => 'spark', 'teach' => 'users', 'other' => 'story' );
$sp_short = array( 'question' => 'سؤال درباره سودپز', 'technical' => 'مشکل فنی یا ورود', 'founders' => 'اشتراک و پرداخت', 'feature' => 'پیشنهاد و بازخورد', 'teach' => 'درخواست همکاری', 'other' => 'موضوع دیگه' );
?>
<section class="sp-help" aria-label="مرکز پشتیبانی">
	<div class="sp-wrap">
		<section class="sp-help__hero">
			<div>
				<span class="sp-help__eyebrow"><?php echo sp_icon( 'users', 18 ); ?> ارتباط با تیم سودپز</span>
				<h1>چطور می‌تونیم <span>کمکت کنیم؟</span></h1>
				<p>فرقی نمی‌کنه سوال داشته باشی، به مشکلی برخورده باشی یا بخوای با ما همکاری کنی. اینجا کنارتم.</p>
				<div class="sp-help__promises"><span><?php echo sp_icon( 'clock', 18 ); ?> معمولاً تا ۲۴ ساعت پاسخ می‌دیم</span><span><?php echo sp_icon( 'lock', 18 ); ?> پیام‌هات خصوصی می‌مونن</span></div>
			</div>
			<aside class="sp-help__member">
				<span class="sp-help__member-icon"><?php echo sp_icon( 'book', 28 ); ?></span>
				<div><small>پشتیبانی در میز کار</small><h2>جواب پیام‌هات همیشه دم دستته.</h2><p>اگه وارد حساب سودپزت باشی، می‌تونی سابقه پیام‌هات و جواب‌هامون رو یکجا ببینی.</p></div>
				<a class="sp-btn sp-btn--paper" href="<?php echo esc_url( $sp_member ? sp_dash_url() . '#support' : add_query_arg( 'redirect_to', rawurlencode( sp_url( 'contact' ) . '#form' ), sp_url( 'login' ) ) ); ?>"><?php echo $sp_member ? 'دیدن پیام‌های من' : 'ورود به حساب سودپز'; ?> <?php echo sp_icon( 'arrow', 17 ); ?></a>
			</aside>
		</section>
		<div class="sp-help__layout">
			<section id="form" class="sp-help__form">
				<div class="sp-help__form-head"><span><?php echo sp_icon( 'story', 23 ); ?></span><div><h2>یه پیام برامون بنویس</h2><p>موضوع رو انتخاب کن تا دقیق‌تر راهنماییت کنیم.</p></div></div>
				<?php if ( 'sent' === $sp_state ) : ?>
					<div class="sp-help__sent" role="status"><span><?php echo sp_icon( 'check', 30 ); ?></span><h3>پیامت به دستمون رسید!</h3><p><?php echo $sp_member ? 'جواب رو در بخش پشتیبانی میز کارت می‌بینی؛ وقتی جواب بدیم بهت اعلان می‌دیم.' : 'جواب رو به ایمیلی که وارد کردی می‌فرستیم. پوشه اسپم رو هم بررسی کن.'; ?></p>
						<?php if ( $sp_member ) : ?><a class="sp-btn sp-btn--coral" href="<?php echo esc_url( sp_dash_url() . '#support' ); ?>">پیگیری پیام</a><?php endif; ?>
						<a class="sp-help__again" href="<?php echo esc_url( sp_url( 'contact' ) . '#form' ); ?>">ارسال پیام جدید</a>
					</div>
				<?php else : ?>
					<?php $sp_errors = array( 'invalid' => 'لطفاً نام، ایمیل معتبر و پیام رو کامل وارد کن (پیام ۵ تا ۴۰۰۰ حرف).', 'mobile_invalid' => 'شماره موبایل رو درست وارد کن یا فیلد اختیاری موبایل رو خالی بذار.', 'expired' => 'صفحه خیلی وقت باز مونده بود؛ لطفاً دوباره پیام رو بفرست.', 'rate' => 'چند پیام پشت سر هم فرستادی. لطفاً چند دقیقه صبر کن.', 'error' => 'پیام ذخیره نشد. لطفاً دوباره تلاش کن.' ); ?>
					<?php if ( isset( $sp_errors[ $sp_state ] ) ) : ?><div class="sp-verdict sp-verdict--bad" role="alert"><?php echo esc_html( $sp_errors[ $sp_state ] ); ?></div><?php endif; ?>
					<form class="sp-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="sp_contact">
						<input type="hidden" name="sp_nonce" value="<?php echo esc_attr( wp_create_nonce( 'sp_contact' ) ); ?>">
						<div class="sp-hp" aria-hidden="true"><label>وبسایت <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
						<fieldset class="sp-help__topics"><legend>در چه موردی کمکت کنیم؟</legend><div>
							<?php foreach ( $sp_topics as $key => $label ) : ?>
								<label class="sp-help__topic"><input type="radio" name="topic" value="<?php echo esc_attr( $key ); ?>" <?php checked( 'question', $key ); ?> required><span><?php echo sp_icon( $sp_icons[ $key ], 20 ); ?><b><?php echo esc_html( $sp_short[ $key ] ); ?></b><i aria-hidden="true"></i></span></label>
							<?php endforeach; ?>
						</div></fieldset>
						<?php if ( $sp_member ) : ?>
							<div class="sp-help__identity"><?php echo sp_icon( 'check', 18 ); ?><span>در حال ارسال با حساب <b><?php echo esc_html( wp_get_current_user()->display_name ); ?></b></span></div>
						<?php else : ?>
							<div class="sp-field"><label for="c-name">اسمت</label><input id="c-name" name="name" type="text" required maxlength="120" autocomplete="name" placeholder="مثلاً مریم"></div>
							<div class="sp-field-row">
								<div class="sp-field"><label for="c-email">ایمیل <small>(ضروری)</small></label><input id="c-email" name="email" type="email" required maxlength="190" dir="ltr" placeholder="name@example.com" autocomplete="email"><small>جواب رو به این ایمیل می‌فرستیم.</small></div>
								<div class="sp-field"><label for="c-mobile">موبایل <small>(اختیاری)</small></label><input id="c-mobile" name="mobile" type="tel" maxlength="30" dir="ltr" placeholder="09xxxxxxxxx" autocomplete="tel"></div>
							</div>
						<?php endif; ?>
						<div class="sp-field"><label for="c-msg">پیامت</label><textarea id="c-msg" name="message" rows="5" minlength="5" maxlength="4000" required placeholder="هر چیزی که لازمه بدونیم، اینجا برامون بنویس…"></textarea></div>
						<div class="sp-help__send"><span><?php echo sp_icon( 'lock', 16 ); ?> <?php echo $sp_member ? 'پاسخ در میز کارت نمایش داده می‌شه.' : 'پاسخ از طریق ایمیل ارسال می‌شه.'; ?></span><button class="sp-btn sp-btn--coral" type="submit">ارسال پیام <?php echo sp_icon( 'arrow', 18 ); ?></button></div>
					</form>
				<?php endif; ?>
			</section>
			<aside class="sp-help__aside">
				<h2>شاید جوابت همین‌جا باشه</h2><p>قبل از ارسال پیام، این مسیرها رو ببین.</p>
				<a class="sp-help__shortcut" href="<?php echo esc_url( sp_url( 'faq' ) ); ?>"><span class="sp-help__shortcut-icon"><?php echo sp_icon( 'book', 23 ); ?></span><span><b>سؤال‌های رایج</b><small>جواب سؤال‌های پرتکرار کاربران</small></span><?php echo sp_icon( 'arrow', 18 ); ?></a>
				<a class="sp-help__shortcut" href="<?php echo esc_url( sp_url( 'guide' ) ); ?>"><span class="sp-help__shortcut-icon is-teal"><?php echo sp_icon( 'calc', 23 ); ?></span><span><b>راهنمای استفاده</b><small>قدم‌به‌قدم با امکانات سودپز</small></span><?php echo sp_icon( 'arrow', 18 ); ?></a>
				<a class="sp-help__shortcut" href="<?php echo esc_url( sp_url( 'pricing' ) ); ?>"><span class="sp-help__shortcut-icon is-gold"><?php echo sp_icon( 'tag', 23 ); ?></span><span><b>اشتراک و قیمت‌ها</b><small>مقایسه پلن‌ها و نحوه خرید</small></span><?php echo sp_icon( 'arrow', 18 ); ?></a>
				<div class="sp-help__partner"><?php echo sp_icon( 'users', 25 ); ?><h3>آموزشگاه یا مربی قنادی هستی؟</h3><p>برای همکاری و بسته‌های ویژه هنرجوها، موضوع «درخواست همکاری» رو در فرم انتخاب کن.</p></div>
				<?php while ( have_posts() ) : the_post(); the_content(); endwhile; ?>
			</aside>
		</div>
	</div>
</section>
<?php get_footer(); ?>
