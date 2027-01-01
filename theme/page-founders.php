<?php
/* صفحه‌ی پرو ویژه (نامک: founders) */
get_header();
$sp_s       = sp_settings();
$sp_founder = sp_founder_price();
$sp_year    = (int) $sp_s['price_year'];
$sp_saving  = max( 0, $sp_year - $sp_founder );
$sp_discount = sp_pay_founder_savings();
$sp_month_discount = sp_pay_founder_month_discount();
$sp_renew   = (bool) sp_is_founder();
$sp_left    = '' === $sp_s['founders_left'] ? null : max( 0, min( 50, (int) $sp_s['founders_left'] ) );
$sp_sold_out = ! $sp_renew && null !== $sp_left && 0 === $sp_left;
?>

<section class="sp-section sp-founders-page sp-founders-page--premium">
	<div class="sp-wrap sp-founders sp-founders--purchase">
		<div class="sp-founders__text">
			<p class="sp-founder-kicker"><?php echo sp_icon( 'spark', 18 ); ?><?php echo $sp_renew ? 'ویژه‌ی اعضای پرو ویژه' : 'فرصت ویژه‌ی ۵۰ عضو اول'; ?></p>
			<h1 class="sp-h1"><?php if ( $sp_renew ) : ?>یک سال دیگه با سودپز، <span>با همون قیمت ثابت</span><?php else : ?>یک سال سودپز پرو، <span>با قیمت ویژه!</span><?php endif; ?></h1>
			<p class="sp-lead"><?php if ( $sp_renew ) : ?>قیمت اختصاصی تمدیدت محفوظ می‌مونه. یک سال دیگه از همه‌ی امکانات پرو استفاده کن.<?php else : ?>یک سال اشتراک پرو با قیمت اختصاصی و ثابت برای ۵۰ عضو اول. تا وقتی اشتراکت رو تمدید می‌کنی، همین قیمت ویژه برات محفوظ می‌مونه.<?php endif; ?></p>
			<?php if ( ! $sp_renew && $sp_saving > 0 ) : ?>
				<div class="sp-founder-value"><span class="sp-founder-value__ico"><?php echo sp_icon( 'lock', 24 ); ?></span><div><b><?php echo esc_html( sp_fa( $sp_saving ) ); ?> تومان کمتر پرداخت کن</b><small>نسبت به قیمت عادی پرو سالانه، با همان امکانات.</small><?php if ( $sp_month_discount > 0 ) : ?><small>حدود <?php echo esc_html( sp_fa( $sp_month_discount ) ); ?>٪ کمتر از ۱۲ پرداخت ماهانه.</small><?php endif; ?></div></div>
			<?php endif; ?>
			<div class="sp-founder-highlights">
				<span><?php echo sp_icon( 'spark', 19 ); ?> یک سال پرو کامل</span>
				<span><?php echo sp_icon( 'lock', 19 ); ?> قیمت ثابت تمدید</span>
			</div>
		</div>

		<div class="sp-founder-purchase" id="join" aria-labelledby="sp-founder-offer-title">
			<div class="sp-founder-purchase__head">
				<span class="sp-founder-purchase__icon"><?php echo sp_icon( 'spark', 28 ); ?></span>
				<div><p class="sp-founder-purchase__eyebrow"><?php echo $sp_renew ? 'عضویت اختصاصی شما' : 'پیشنهاد محدود اشتراک'; ?></p><h2 id="sp-founder-offer-title">پرو ویژه</h2></div>
				<?php if ( $sp_discount > 0 ) : ?><span class="sp-founder-purchase__discount"><?php echo esc_html( sp_fa( $sp_discount ) ); ?>٪ کمتر از سالانه</span><?php endif; ?>
			</div>
			<div class="sp-founder-price">
				<span class="sp-founder-price__old"><?php if ( $sp_saving > 0 ) : ?>قیمت عادی: <s><?php echo esc_html( sp_fa( $sp_year ) ); ?> تومان</s><?php else : ?>اشتراک یک‌ساله<?php endif; ?></span>
				<div class="sp-founder-price__total"><bdi dir="ltr"><?php echo esc_html( sp_fa( $sp_founder ) ); ?></bdi><span>تومان</span></div>
				<p>برای یک سال کامل · پرداخت یکجا</p>
			</div>
			<?php if ( ! $sp_renew ) : ?>
				<div class="sp-founder-capacity">
					<div class="sp-founder-capacity__row">
						<strong><?php if ( $sp_sold_out ) : ?>ظرفیت تکمیل شده<?php elseif ( null !== $sp_left ) : ?>فقط <?php echo esc_html( sp_fa( $sp_left ) ); ?> جای خالی باقی مونده<?php else : ?>ویژه‌ی ۵۰ نفر اول<?php endif; ?></strong>
						<?php if ( null !== $sp_left ) : ?><span><?php echo esc_html( sp_fa( 50 - $sp_left ) ); ?> از ۵۰</span><?php endif; ?>
					</div>
					<?php if ( null !== $sp_left ) : ?>
						<progress class="sp-founder-capacity__bar" value="<?php echo esc_attr( 50 - $sp_left ); ?>" max="50" aria-label="ظرفیت تکمیل‌شده پرو ویژه"></progress>
					<?php endif; ?>
					<p><?php echo $sp_sold_out ? 'می‌تونی سایر پلن‌های پرو رو ببینی.' : 'این قیمت ویژه تا تکمیل ظرفیت ۵۰ عضو اول در دسترسه.'; ?></p>
				</div>
			<?php endif; ?>
			<?php if ( $sp_sold_out ) : ?>
				<a class="sp-btn sp-btn--coral sp-btn--block" href="<?php echo esc_url( sp_url( 'pricing' ) ); ?>">دیدن پلن‌های پرو</a>
			<?php else : ?>
				<a class="sp-btn sp-pro-cta sp-btn--coral sp-btn--block" href="<?php echo esc_url( sp_buy_url( 'founder' ) ); ?>"><?php echo sp_icon( 'spark', 18 ); ?><?php echo $sp_renew ? 'تمدید پرو ویژه' : 'خرید پرو ویژه'; ?></a>
				<p class="sp-founder-purchase__hint">کارت‌به‌کارت و ارسال رسید از میز کار</p>
			<?php endif; ?>
			<div class="sp-founder-guarantee"><?php echo sp_icon( 'refund', 22 ); ?><div><b>۷ روز ضمانت بازگشت وجه</b><small>اگه راضی نبودی، هزینه‌ی پرداختی‌ت برمی‌گرده.</small></div></div>
		</div>

		<div class="sp-founders__details">
			<section class="sp-founder-benefits">
			<h2 class="sp-h3">با پرو ویژه چی به دست میاری؟</h2>
			<div class="sp-perks">
				<div class="sp-perk"><span class="sp-feature__ico" style="--c:#E8673C"><?php echo sp_icon( 'spark', 22 ); ?></span><b>پرو کامل، قبل از همه</b><small>هر امکان تازه، اول دست شما می‌رسه.</small></div>
				<div class="sp-perk"><span class="sp-feature__ico" style="--c:#149C98"><?php echo sp_icon( 'book', 22 ); ?></span><b>دستورهات رو ما وارد می‌کنیم</b><small>کیک یا غذا؛ برای ۳۰ نفر اول، رایگان.</small></div>
				<div class="sp-perk"><span class="sp-feature__ico" style="--c:#8A4FBF"><?php echo sp_icon( 'users', 22 ); ?></span><b>گروه اعضای پرو ویژه</b><small>بگو چی کم داری. اول برای شما ساخته می‌شه.</small></div>
				<div class="sp-perk"><span class="sp-feature__ico" style="--c:#E9A23B"><?php echo sp_icon( 'lock', 22 ); ?></span><b>قیمت قفل‌شده‌ی تمدید</b><small>سالی <?php echo esc_html( sp_fa( $sp_founder ) ); ?> تومان، تا هر وقت که تمدید کنی.</small></div>
			</div>
			</section>
			<?php if ( ! $sp_sold_out ) : ?>
			<section class="sp-founder-guide">
			<h2 class="sp-h3">فقط ۳ قدم تا یک سال سودپز پرو!</h2>
			<ol class="sp-howto sp-founder-steps">
				<li><div class="sp-founder-steps__head"><span class="sp-founder-steps__number" aria-hidden="true"></span><span class="sp-founder-steps__icon" aria-hidden="true"><?php echo sp_icon( 'users', 22 ); ?></span></div><div class="sp-founder-steps__content"><b>شروع کن:</b><span>پلن پرو ویژه رو انتخاب کن و وارد حساب سودپزت شو.</span></div></li>
				<li><div class="sp-founder-steps__head"><span class="sp-founder-steps__number" aria-hidden="true"></span><span class="sp-founder-steps__icon" aria-hidden="true"><?php echo sp_icon( 'lock', 22 ); ?></span></div><div class="sp-founder-steps__content"><b>پرداخت کن:</b><span>مبلغ اشتراک رو کارت‌به‌کارت کن و عکس رسیدت رو از میز کارت بفرست.</span></div></li>
				<li><div class="sp-founder-steps__head"><span class="sp-founder-steps__number" aria-hidden="true"></span><span class="sp-founder-steps__icon" aria-hidden="true"><?php echo sp_icon( 'spark', 22 ); ?></span></div><div class="sp-founder-steps__content"><b>پرو شو!</b><span>رسیدت حداکثر تا ۲۴ ساعت بررسی می‌شه و بعد از تأیید، یک سال به همه‌ی امکانات پرو دسترسی داری.</span></div></li>
			</ol>
			<div class="sp-founder-close">
				<div class="sp-founder-close__text"><span class="sp-founder-close__icon"><?php echo sp_icon( 'lock', 22 ); ?></span><p class="sp-small sp-founder-steps__note">با تأیید پرداخت، عضویتت قطعی می‌شه و قیمت ویژه‌ات تا وقتی اشتراکت رو تمدید کنی، ثابت می‌مونه.</p></div>
				<a class="sp-btn sp-pro-cta sp-btn--coral" href="<?php echo esc_url( sp_buy_url( 'founder' ) ); ?>"><?php echo sp_icon( 'spark', 18 ); ?><?php echo $sp_renew ? 'تمدید پرو ویژه' : 'خرید پرو ویژه'; ?></a>
			</div>
			</section>
			<?php endif; ?>
		</div>
	</div>
</section>
<?php get_footer(); ?>
