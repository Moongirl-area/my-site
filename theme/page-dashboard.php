<?php
/* میز کار من (نامک: dashboard) — فقط برای کاربر واردشده. چهار تب: خلاصه، دستورها، خوندنی‌ها، اشتراک. */
get_header();

$sp_u     = wp_get_current_user();
$sp_uid   = (int) $sp_u->ID;
$sp_recs  = sp_dash_recipes( $sp_uid );
$sp_st    = sp_dash_stats( $sp_recs, $sp_uid );
$sp_review = sp_review_dashboard_data( $sp_uid );
$sp_review_count = $sp_review['pending'];
$sp_plan  = sp_dash_plan( $sp_uid );
$sp_free  = 'free' === $sp_plan['plan'];
$sp_freei = (string) get_user_meta( $sp_uid, 'sp_free_recipe', true );
$sp_saved = sp_saved_posts( $sp_uid );
$sp_posts = $sp_saved ? get_posts( array( 'post__in' => $sp_saved, 'orderby' => 'post__in', 'numberposts' => 24, 'post_status' => 'publish' ) ) : array();
$sp_money = function ( $v ) { return sp_fa( round( $v ) ); };

/** کارت یک دستور. */
$sp_templates = sp_recipes();
$sp_render_recipe_card = function ( $id, $r ) use ( $sp_free, $sp_freei, $sp_st, $sp_templates, $sp_review ) {
	$sp_money = 'sp_v1_money';
	if ( ! is_array( $r ) ) { return; }
	$s = $sp_st['costs'][ $id ] ?? array();
	$ok = isset( $s['state'] ) && 'incomplete' !== $s['state'];
	$food = 'food' === ( $r['kitchen'] ?? 'sweet' );
	$lock = $sp_free && (string) $id !== $sp_freei;
	$name = ( $r['name'] ?? '' ) ?: 'دستور بدون نام';
	$unit = ( $s['unit'] ?? '' ) ?: 'واحد';
	$template = is_string( $r['from'] ?? null ) ? ( $sp_templates[ $r['from'] ] ?? array() ) : array();
	$image = ( $template['kitchen'] ?? null ) === ( $r['kitchen'] ?? 'sweet' ) && ! empty( $template['img'] ) ? sp_img_url( $template['img'] ) : '';
	$profit = $ok && $s['sale'] > 0 ? round( $s['sale'] - $s['cost'] ) : null;
	$status = ! $ok ? 'incomplete' : ( null === $profit ? 'unset' : ( $profit < 0 ? 'loss' : ( $profit > 0 ? 'gain' : 'even' ) ) );
	$labels = array( 'incomplete' => 'نیاز به تکمیل', 'unset' => 'قیمت فروش خودت رو وارد کن', 'loss' => 'زیان‌ده', 'gain' => 'سودآور', 'even' => 'سربه‌سر' );
	$change = $s['price_change'] ?? null;
	$rows = $change['rows'] ?? array();
	$delta = $change['delta'] ?? 0;
	$pending = $sp_review['by_recipe'][ $id ] ?? 0;
	$link = add_query_arg( 'r', $id, sp_url( 'calculator' ) );
	?>
	<article class="sp-recipecard" data-recipe-card data-kind="<?php echo $food ? 'food' : 'sweet'; ?>" data-name="<?php echo esc_attr( $name ); ?>" data-status="<?php echo esc_attr( $status ); ?>" data-changed="<?php echo $rows || $pending ? 'yes' : 'no'; ?>">
		<header class="sp-recipecard__head">
			<span class="sp-recipecard__media<?php echo $food ? ' is-food' : ''; ?>">
				<?php if ( $image ) : ?>
					<img src="<?php echo esc_url( $image ); ?>" loading="lazy" decoding="async" width="60" height="60" alt="">
				<?php else : ?>
					<?php echo sp_icon( $food ? 'pot' : 'cake', 24 ); // phpcs:ignore ?>
				<?php endif; ?>
			</span>
			<div class="sp-recipecard__title">
				<h3><a href="<?php echo esc_url( $link ); ?>"><?php echo esc_html( $name ); ?></a></h3>
				<p><?php echo esc_html( sp_fa( $r['yq'] ?? 1 ) . ' ' . ( $r['yu'] ?? '' ) ); ?> · <?php echo $food ? 'آشپزی' : 'قنادی'; ?><?php if ( $lock ) : ?> · فقط‌خواندنی<?php endif; ?></p>
			</div>
		</header>
		<div class="sp-recipecard__result is-<?php echo esc_attr( $status ); ?>">
			<span class="sp-recipecard__badge"><?php echo esc_html( $labels[ $status ] ); ?></span>
			<?php if ( null !== $profit ) : ?>
				<p><b><bdi dir="ltr"><?php echo esc_html( ( $profit < 0 ? '−' : ( $profit > 0 ? '+' : '' ) ) . $sp_money( abs( $profit ) ) ); ?></bdi></b> <span>تومان / هر <?php echo esc_html( $unit ); ?></span></p>
				<small>با قیمت فروش خودت</small>
			<?php elseif ( ! $ok ) : ?>
				<small>مقدار یا قیمت مواد رو بررسی کن.</small>
			<?php else : ?>
				<small>مبلغی که از مشتری برای هر <?php echo esc_html( $unit ); ?> می‌گیری رو وارد کن تا سودت معلوم شه.</small>
			<?php endif; ?>
		</div>
		<?php if ( $ok ) : ?>
			<dl class="sp-recipecard__values">
				<div><dt>هزینهٔ هر <?php echo esc_html( $unit ); ?></dt><dd><?php echo esc_html( $sp_money( $s['cost'] ) ); ?></dd></div>
				<div class="sp-recipecard__own-price"><dt>قیمت فروش خودت</dt><dd><?php echo $s['sale'] > 0 ? esc_html( $sp_money( $s['sale'] ) ) : 'وارد نشده'; ?></dd><?php if ( ! $lock ) : ?><a href="<?php echo esc_url( $link . '#sp-sale-price' ); ?>"><?php echo $s['sale'] > 0 ? 'ویرایش قیمت' : 'وارد کردن قیمت'; ?></a><?php endif; ?></div>
				<div><dt>قیمت پیشنهادی سودپز</dt><dd><?php echo $s['recommended'] > 0 ? esc_html( $sp_money( $s['recommended'] ) ) : '—'; ?></dd></div>
			</dl>
			<?php if ( $rows ) : ?>
				<details class="sp-recipecard__change<?php echo $delta > 0 ? ' is-up' : ( $delta < 0 ? ' is-down' : '' ); ?>">
					<summary><?php if ( $delta ) : ?>
						<b><bdi dir="ltr"><?php echo esc_html( ( $delta > 0 ? '+' : '−' ) . $sp_money( abs( $delta ) ) ); ?></bdi></b>
						<?php echo esc_html( 'تومان تغییر هزینهٔ مواد / هر ' . $unit ); ?>
					<?php else : ?>
						<?php echo esc_html( sp_fa( count( $rows ) ) . ' ماده با تغییر قیمت' ); ?>
					<?php endif; ?></summary>
					<ul><?php foreach ( $rows as $row ) : ?><li><span><?php echo esc_html( $row['name'] ); ?></span><b><bdi dir="ltr"><?php echo esc_html( ( $row['effect'] > 0 ? '+' : '−' ) . $sp_money( abs( $row['effect'] ) ) ); ?></bdi> تومان</b></li><?php endforeach; ?></ul>
					<small>نسبت به قیمت‌های ذخیره‌شده، با همین مقدار مواد.</small>
				</details>
			<?php endif; ?>
		<?php endif; ?>
		<?php if ( $pending ) : ?>
			<button class="sp-price-review__recipe-link" type="button" data-tab-go="price-changes"><?php echo esc_html( sp_fa( $pending ) ); ?> پیشنهاد تازه برای قیمت مواد · بررسی</button>
		<?php endif; ?>
		<footer class="sp-recipecard__actions">
			<a class="sp-recipecard__edit" href="<?php echo esc_url( $link ); ?>"><?php echo $lock ? 'دیدن دستور' : 'بررسی و ویرایش'; ?><?php echo sp_icon( 'arrow', 15 ); // phpcs:ignore ?></a>
			<?php if ( $ok && ! $lock && sp_sm_enabled( get_current_user_id() ) ) : ?>
				<button type="button" class="sp-btn sp-btn--paper sp-btn--sm" data-add-recipe="<?php echo esc_attr( $id ); ?>">افزودن به منوی آنلاین</button>
			<?php endif; ?>
			<button type="button" class="sp-recipecard__remove" data-recipe-delete aria-expanded="false" aria-label="<?php echo esc_attr( 'حذف ' . $name ); ?>" hidden><?php echo sp_icon( 'trash', 16 ); // phpcs:ignore ?> حذف</button>
		</footer>
		<form class="sp-recipecard__confirm" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" data-recipe-confirm hidden>
			<input type="hidden" name="action" value="sp_dash_remove_recipe">
			<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sp_dash_remove_recipe' ) ); ?>">
			<input type="hidden" name="recipe_id" value="<?php echo esc_attr( $id ); ?>">
			<p>«<?php echo esc_html( $name ); ?>» از دستورهای من حذف بشه؟ این کار قابل برگشت نیست و محصول منوی فروش رو حذف نمی‌کنه.</p>
			<div><button type="button" data-recipe-cancel>انصراف</button><button type="submit">حذف دستور</button></div>
		</form>
	</article>
	<?php
};

$sp_tabs = array(
	'home'  => array( 'خلاصه', 'spark' ),
	'recs'  => array( 'دستورهای من', 'cake', count( $sp_recs ) ),
	'price-changes' => array( 'تغییر قیمت مواد', 'refresh', $sp_review_count ),
	'radar' => array( 'رادار سود و ضرر', 'tag' ),
	'reads' => array( 'خوندنی‌ها', 'book', count( $sp_posts ) ),
	'plan'  => array( 'اشتراک', 'clock' ),
	'notifications' => array( 'اعلان‌ها', 'bell' ),
	'support' => array( 'پشتیبانی', 'book' ),
	'pay'   => array( 'ارتقا به پرو', 'spark' ),
);
$sp_sales = sp_sm_enabled( $sp_uid );
if ( $sp_sales ) {
	list( $sp_menu, $sp_warnings ) = sp_sm_dashboard( $sp_uid );
	$sp_tabs = array_slice( $sp_tabs, 0, 2, true ) + array( 'sales'=>array( 'منوی فروش من', 'book', 'آزمایشی' ) ) + $sp_tabs;
}
$sp_pays    = sp_user_pays( $sp_uid );
$sp_pending = sp_has_pending_pay( $sp_uid );
$sp_card    = sp_settings();
$sp_options = sp_pay_plans( $sp_uid );
$sp_pick    = is_string( $_GET['plan'] ?? null ) ? sanitize_key( wp_unslash( $_GET['plan'] ) ) : ( 'free' === $sp_plan['plan'] ? 'year' : 'founder' );
$sp_pick    = isset( $sp_options[ $sp_pick ] ) ? $sp_pick : 'year';
$sp_selected_plan = $sp_options[ $sp_pick ];
?>
<section class="sp-dash" id="sp-dash">
	<div class="sp-wrap sp-dash__shell">

		<!-- ستون تب‌ها -->
		<nav class="sp-rail" aria-label="بخش‌های میز کار" data-current-tab="home">
			<div class="sp-rail__me">
				<span class="sp-rail__av"><?php echo esc_html( mb_substr( $sp_u->display_name, 0, 1 ) ); ?></span>
				<span class="sp-rail__name"><b><?php echo esc_html( $sp_u->display_name ); ?></b><small><?php echo sp_is_founder( $sp_uid ) ? '★ پرو ویژه' : esc_html( $sp_plan['label'] ); ?></small></span>
			</div>
			<ul class="sp-rail__list">
				<?php foreach ( $sp_tabs as $k => $t ) : ?>
					<li><button type="button" class="sp-rail__b<?php echo 'home' === $k ? ' is-on' : ''; ?>" data-tab="<?php echo esc_attr( $k ); ?>" aria-selected="<?php echo 'home' === $k ? 'true' : 'false'; ?>">
						<?php echo sp_icon( $t[1], 18 ); // phpcs:ignore ?><span><?php echo esc_html( $t[0] ); ?></span>
						<?php if ( 'notifications' === $k ) : ?><i id="sp-inbox-badge" hidden aria-hidden="true"></i><?php elseif ( isset( $t[2] ) && $t[2] ) : ?><i><?php echo esc_html( sp_fa( $t[2] ) ); ?></i><?php endif; ?>
					</button></li>
				<?php endforeach; ?>
			</ul>
			<div class="sp-rail__foot">
				<a class="sp-rail__new" href="<?php echo esc_url( add_query_arg( 'new', '1', sp_url( 'calculator' ) ) ); ?>"><?php echo sp_icon( 'plus', 17 ); // phpcs:ignore ?>دستور تازه</a>
				<a class="sp-rail__out" href="<?php echo esc_url( wp_logout_url( home_url( '/' ) ) ); ?>">خروج از حساب</a>
			</div>
		</nav>

		<div class="sp-dmain">
			<div class="sp-dpanel" data-panel="notifications" hidden>
				<?php sp_um_render_inbox(); ?>
			</div>

			<div class="sp-dpanel" data-panel="support" hidden>
				<?php sp_support_render_inbox(); ?>
			</div>

			<!-- ===== تب خلاصه ===== -->
			<?php if ( $sp_sales ) : ?>
			<div class="sp-dpanel" data-panel="sales" hidden>
				<script type="application/json" id="sm-state"><?php echo wp_json_encode( $sp_menu, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?></script>
				<div class="sm sm-editor" id="sm-editor"><p>در حال بارگذاری منو…</p></div>
			</div>
			<?php endif; ?>
			<div class="sp-dpanel is-on" data-panel="home">
				<?php if ( $sp_review_count ) : ?>
					<section class="sp-price-review__banner">
						<div><b><?php echo esc_html( sp_fa( $sp_review_count ) ); ?> پیشنهاد تغییر قیمت</b><p>پیشنهادهای قیمت مرجع و قیمت خرید خودت رو بررسی کن.</p></div>
						<button class="sp-btn sp-btn--primary sp-btn--sm" type="button" data-tab-go="price-changes">بررسی تغییر قیمت‌ها</button>
					</section>
				<?php endif; ?>
				<?php if ( ! empty( $sp_warnings ) ) : ?>
				<section class="sp-dbox sm-warning"><b>سود فروش کاهش پیدا کرده</b>
					<p><?php echo esc_html( implode( '، ', $sp_warnings ) ); ?> · هزینه بیشتر شده. قیمت فروش رو دوباره بررسی کن.</p>
					<button class="sp-btn sp-btn--paper" data-tab-go="sales">بررسی قیمت منو</button></section>
				<?php endif; ?>
				<?php
				$sp_has_result = ! empty( $sp_st['ready'] );
				$sp_result = round( $sp_st['profit_batch'] );
				$sp_result_state = ! $sp_has_result ? 'empty' : ( $sp_result > 0 ? 'profit' : ( $sp_result < 0 ? 'loss' : 'even' ) );
				$sp_result_labels = array( 'profit' => 'سود برآوردی', 'loss' => 'زیان برآوردی', 'even' => 'سربه‌سر', 'empty' => 'در انتظار قیمت فروش' );
				$sp_result_symbols = array( 'profit' => '+', 'loss' => '−', 'even' => '=', 'empty' => '…' );
				?>
				<section class="sp-result sp-result--<?php echo esc_attr( $sp_result_state ); ?>" aria-labelledby="sp-result-title">
					<div class="sp-result__head">
						<div class="sp-result__title">
							<p>سلام <bdi><?php echo esc_html( $sp_u->display_name ); ?></bdi></p>
							<h2 id="sp-result-title">نتیجهٔ فروش</h2>
						</div>
						<span class="sp-result__badge"><i aria-hidden="true"><?php echo esc_html( $sp_result_symbols[ $sp_result_state ] ); ?></i><?php echo esc_html( $sp_result_labels[ $sp_result_state ] ); ?></span>
					</div>
					<?php if ( $sp_has_result ) : ?>
						<p class="sp-result__amount"><bdi dir="ltr"><?php echo esc_html( $sp_money( $sp_result ) ); ?></bdi><span>تومان</span></p>
						<p class="sp-result__note">بر اساس قیمت‌های فروش خودت</p>
					<?php else : ?>
						<p class="sp-result__note sp-result__note--empty"><?php echo $sp_st['count'] ? 'هزینه‌ها و قیمت فروش رو وارد کن تا سود یا زیان اینجا نمایش داده بشه.' : 'هزینهٔ اولین دستور رو حساب کن و قیمت فروشش رو ثبت کن.'; ?></p>
					<?php endif; ?>
					<a class="sp-result__link" href="<?php echo esc_url( sp_url( 'calculator' ) ); ?>"><?php echo sp_icon( 'calc', 17 ); // phpcs:ignore ?>ماشین‌حساب</a>
				</section>

				<?php sp_v1_onboarding( $sp_uid, $sp_recs ); ?>
				<div class="sp-dstats">
					<?php
					$sp_tiles = array(
						array( 'cake', 'cake', sp_fa( $sp_st['count'] ), 'دستور ذخیره‌شده' ),
						array( 'profit', 'spark', $sp_st['ready'] ? $sp_money( $sp_st['profit_batch'] ) : '—', 'تومان سود / زیان برآوردی با قیمت فروش خودت' ),
						array( 'margin', 'tag', $sp_st['ready'] ? sp_fa( round( $sp_st['margin'] ) ) . '٪' : '—', 'میانگین حاشیه سود با قیمت فروش خودت' ),
						array( 'margin', 'tag', $sp_st['priced'] ? sp_fa( round( $sp_st['target_margin'] ) ) . '٪' : '—', 'میانگین سود هدف' ),
						array( 'profit', 'spark', $sp_st['priced'] ? $sp_money( $sp_st['suggested_profit'] ) : '—', 'تومان سود برآوردی با قیمت پیشنهادی' ),
						array( 'save', 'refund', $sp_st['ready'] ? $sp_money( $sp_st['saved'] ) : '—', 'تومان کسری قیمت‌های فروش نسبت به پیشنهاد' ),
					);
					foreach ( $sp_tiles as $t ) :
						?>
						<div class="sp-dstat sp-dstat--<?php echo esc_attr( $t[0] ); ?>">
							<span class="sp-dstat__i"><?php echo sp_icon( $t[1], 20 ); // phpcs:ignore ?></span>
							<b><bdi dir="ltr"><?php echo esc_html( $t[2] ); ?></bdi></b>
							<small><?php echo esc_html( $t[3] ); ?></small>
						</div>
					<?php endforeach; ?>
				</div>

				<div class="sp-dduo">
					<section class="sp-dbox">
						<h2><?php echo sp_icon( 'calc', 20 ); // phpcs:ignore ?>سود هر دستور</h2>
						<?php if ( $sp_st['bars'] ) : ?>
							<p class="sp-dbox__note">۵ دستور با بیشترین سود برآوردی بر اساس قیمت فروش خودت؛ برای یک بار پخت کامل.</p>
							<?php
							$sp_max = max( 1, max( array_map( function ( $b ) { return abs( $b['profit'] ); }, $sp_st['bars'] ) ) );
							?>
							<div class="sp-cols">
								<?php foreach ( array_values( $sp_st['bars'] ) as $sp_i => $b ) : ?>
									<div class="sp-col<?php echo $b['food'] ? ' is-food' : ''; ?><?php echo $b['profit'] < 0 ? ' is-loss' : ''; ?>" style="--i:<?php echo (int) $sp_i; ?>;--h:<?php echo esc_attr( max( 8, round( abs( $b['profit'] ) / $sp_max * 100 ) ) ); ?>%">
										<span class="sp-col__v"><bdi dir="ltr"><?php echo esc_html( $sp_money( $b['profit'] ) ); ?></bdi></span>
										<span class="sp-col__t"><i></i></span>
										<span class="sp-col__n" title="<?php echo esc_attr( $b['name'] ); ?>"><?php echo esc_html( $b['name'] ); ?></span>
									</div>
								<?php endforeach; ?>
							</div>
						<?php else : ?>
							<p class="sp-dempty">وقتی هزینه و قیمت فروش دستورات کامل باشه، نمودار سود این‌جا می‌آد.</p>
						<?php endif; ?>
					</section>

					<section class="sp-dbox">
						<h2><?php echo sp_icon( 'tag', 20 ); // phpcs:ignore ?>پول کجا می‌ره؟</h2>
						<?php if ( $sp_st['ready'] && $sp_st['pr'] >= 0 ) : ?>
							<?php
							$sp_tot = max( 1, $sp_st['mat'] + $sp_st['wg'] + $sp_st['ot'] + $sp_st['pr'] );
							$sp_pie = array(
								array( 'مواد', $sp_st['mat'] / $sp_tot * 100, '#F2A33A' ),
								array( 'دستمزد تو', $sp_st['wg'] / $sp_tot * 100, '#7FC8C4' ),
								array( 'گاز و بسته‌بندی', $sp_st['ot'] / $sp_tot * 100, '#B9A3D6' ),
								array( 'سود تو', $sp_st['pr'] / $sp_tot * 100, '#5FD08F' ),
							);
							$sp_c   = 301.59; // محیط دایره‌ی r=48
							$sp_acc = 0;
							?>
							<div class="sp-dpie">
								<div class="sp-dpie__wrap">
									<svg class="sp-ring" viewBox="0 0 120 120" role="img" aria-label="سهم هزینه‌ها و سود از قیمت فروش">
										<circle class="sp-ring__bg" cx="60" cy="60" r="48"></circle>
										<?php
										foreach ( $sp_pie as $sp_i => $p ) :
											$len = $p[1] / 100 * $sp_c;
											?>
											<circle class="sp-ring__s" cx="60" cy="60" r="48"
												style="--c:<?php echo esc_attr( $p[2] ); ?>;--len:<?php echo esc_attr( round( $len, 2 ) ); ?>;--gap:<?php echo esc_attr( round( $sp_c - $len, 2 ) ); ?>;--rot:<?php echo esc_attr( round( $sp_acc / 100 * 360 - 90, 2 ) ); ?>deg;--i:<?php echo (int) $sp_i; ?>"></circle>
											<?php
											$sp_acc += $p[1];
										endforeach;
										?>
									</svg>
									<span class="sp-ring__c"><b><?php echo esc_html( sp_fa( round( $sp_st['pr'] / $sp_tot * 100 ) ) ); ?>٪</b><small>سهم تو</small></span>
								</div>
								<ul class="sp-dpie__key">
									<?php foreach ( $sp_pie as $sp_i => $p ) : ?>
										<li style="--i:<?php echo (int) $sp_i; ?>"><i style="background:<?php echo esc_attr( $p[2] ); ?>"></i><?php echo esc_html( $p[0] ); ?><b><?php echo esc_html( sp_fa( round( $p[1] ) ) ); ?>٪</b></li>
									<?php endforeach; ?>
								</ul>
							</div>
						<?php else : ?>
							<p class="sp-dempty"><?php echo $sp_st['ready'] && $sp_st['pr'] < 0 ? 'با قیمت‌های فروش خودت، هزینه‌ها از درآمد بیشتره. مقدار زیان رو در بخش سود و رادار ببین.' : 'بعد از ثبت هزینه و قیمت فروش، سهم هزینه‌ها و سود اینجا می‌آد.'; ?></p>
						<?php endif; ?>
					</section>
				</div>
			</div>

			<div class="sp-dpanel" data-panel="price-changes" hidden><?php sp_review_panel( $sp_review ); ?></div>
			<div class="sp-dpanel" data-panel="radar" hidden><?php sp_v1_radar( $sp_uid, $sp_recs ); ?></div>
			<!-- ===== تب دستورها ===== -->
			<div class="sp-dpanel sp-recipe-library" data-panel="recs" data-recipe-library hidden>
				<div class="sp-dhead">
					<h2><?php echo sp_icon( 'cake', 22 ); // phpcs:ignore ?>دستورهای من</h2>
					<a class="sp-btn sp-btn--coral sp-btn--sm" href="<?php echo esc_url( add_query_arg( 'new', '1', sp_url( 'calculator' ) ) ); ?>"><?php echo sp_icon( 'plus', 16 ); // phpcs:ignore ?>دستور تازه</a>
				</div>
				<?php $recipe_removed = is_string( $_GET['recipe_removed'] ?? null ) ? wp_unslash( $_GET['recipe_removed'] ) : ''; ?>
				<?php if ( in_array( $recipe_removed, array( '0', '1' ), true ) ) : ?>
					<p class="sp-recipe-library__feedback<?php echo '0' === $recipe_removed ? ' is-error' : ''; ?>" role="status"><?php echo '1' === $recipe_removed ? 'دستور حذف شد.' : 'دستور حذف نشد. اگر هنوز در فهرسته، دوباره امتحان کن.'; ?></p>
				<?php endif; ?>
				<?php if ( $sp_recs ) : ?>
					<p class="sp-recipe-library__intro">سود یا ضرر هر محصول، با قیمت فروش خودت و هزینهٔ هر واحد مقایسه شده. همهٔ مبلغ‌ها به تومانه.</p>
					<p class="sp-recipe-library__intro sp-recipe-library__explain"><b>قیمت فروش خودت</b> یعنی مبلغی که بابت هر عدد، کیلو یا پرس از مشتری می‌گیری؛ نه تعداد فروش. قیمت پیشنهادی سودپز جداگانه محاسبه می‌شه.</p>
					<?php if ( $sp_sales ) : ?><div class="sp-recipe-library__menu"><div><b>محصولاتت رو آنلاین معرفی کن</b><p>منوی اختصاصی با عکس و قیمت دلخواه بساز؛ لینک رو در بیو یا دایرکت برای مشتری بفرست.</p></div><button class="sp-btn sp-btn--coral sp-btn--sm" type="button" data-tab-go="sales">منوی آنلاین من</button></div><?php endif; ?>
					<div class="sp-recipe-library__kinds" role="group" aria-label="دسته‌بندی دستورها" data-recipe-kinds hidden>
						<button type="button" data-recipe-kind="" aria-pressed="true">همه</button>
						<button type="button" data-recipe-kind="sweet" aria-pressed="false">قنادی</button>
						<button type="button" data-recipe-kind="food" aria-pressed="false">آشپزی</button>
					</div>
					<div class="sp-recipe-library__tools" data-recipe-tools hidden>
						<label><span>جست‌وجوی دستور</span><input type="search" data-recipe-search placeholder="مثلاً چیزکیک"></label>
						<label><span>نمایش</span><select data-recipe-filter><option value="">همهٔ دستورها</option><option value="changed">تغییر قیمت مواد</option><option value="loss">زیان‌ده‌ها</option><option value="incomplete">نیاز به تکمیل</option><option value="unset">بدون قیمت فروش خودم</option></select></label>
					</div>
					<p class="sp-recipe-library__empty" data-recipe-empty role="status" hidden>دستوری با این فیلتر پیدا نشد.</p>
					<div class="sp-recipe-library__grid">
						<?php foreach ( $sp_recs as $sp_id => $sp_r ) { $sp_render_recipe_card( $sp_id, $sp_r ); } ?>
					</div>
					<p class="sp-recipe-library__note">مقایسهٔ قیمت مواد برای دستورهای قدیمی از اولین ذخیرهٔ بعدی شروع می‌شه.</p>
				<?php else : ?>
					<div class="sp-dbox sp-dbox--empty">
						<p class="sp-dempty">هنوز دستوری ذخیره نکردی.</p>
						<a class="sp-btn sp-btn--coral sp-btn--sm" href="<?php echo esc_url( sp_url( 'calculator' ) ); ?>">اولین دستورت رو بساز</a>
					</div>
				<?php endif; ?>
			</div>

			<!-- ===== تب خوندنی‌ها ===== -->
			<div class="sp-dpanel" data-panel="reads" hidden>
				<div class="sp-dhead">
					<h2><?php echo sp_icon( 'book', 22 ); // phpcs:ignore ?>برای بعد ذخیره کردم</h2>
					<a class="sp-btn sp-btn--paper sp-btn--sm" href="<?php echo esc_url( sp_blog_url() ); ?>">مجله</a>
				</div>
				<?php if ( $sp_posts ) : ?>
					<div class="sp-dreads">
						<?php foreach ( $sp_posts as $sp_p ) : ?>
							<article class="sp-dread">
								<a href="<?php echo esc_url( get_permalink( $sp_p ) ); ?>">
									<?php echo sp_post_img( $sp_p->ID, 'sp-dread__img', false, '120px' ); // phpcs:ignore ?>
									<span><b><?php echo esc_html( get_the_title( $sp_p ) ); ?></b><small><?php echo sp_icon( 'clock', 14 ); // phpcs:ignore ?><?php echo esc_html( sp_fa( sp_read_minutes( $sp_p->ID ) ) ); ?> دقیقه</small></span>
								</a>
								<button type="button" class="sp-bm is-on sp-dread__rm" data-bm="<?php echo (int) $sp_p->ID; ?>" data-row="1" aria-pressed="true" title="برداشتن از این فهرست"><?php echo sp_icon( 'x', 15 ); // phpcs:ignore ?></button>
							</article>
						<?php endforeach; ?>
					</div>
				<?php else : ?>
					<div class="sp-dbox sp-dbox--empty">
						<p class="sp-dempty">هر مطلبی از مجله رو که خواستی بعداً بخونی، با دکمه‌ی «ذخیره برای بعد» این‌جا نگه دار.</p>
						<a class="sp-btn sp-btn--coral sp-btn--sm" href="<?php echo esc_url( sp_blog_url() ); ?>">برو به مجله</a>
					</div>
				<?php endif; ?>
			</div>

			<!-- ===== تب اشتراک ===== -->
			<div class="sp-dpanel" data-panel="plan" hidden>
				<div class="sp-dhead"><h2><?php echo sp_icon( 'clock', 22 ); // phpcs:ignore ?>اشتراک من</h2></div>
				<div class="sp-dplan">
					<div class="sp-dplan__card sp-dplan__card--<?php echo esc_attr( $sp_plan['plan'] ); ?>">
						<?php
						$sp_endless = 'pro' === $sp_plan['plan'] && ! $sp_plan['days'];
						$sp_pct     = $sp_endless ? 100 : ( ( 'free' !== $sp_plan['plan'] && $sp_plan['total'] ) ? max( 4, min( 100, round( $sp_plan['days'] / $sp_plan['total'] * 100 ) ) ) : 0 );
						?>
						<div class="sp-dring" style="--p:<?php echo esc_attr( $sp_pct ); ?>">
							<span>
								<b><?php echo $sp_endless ? '∞' : ( 'free' === $sp_plan['plan'] ? '—' : esc_html( sp_fa( $sp_plan['days'] ) ) ); ?></b>
								<small><?php echo $sp_endless ? 'همیشه فعال' : ( 'free' === $sp_plan['plan'] ? 'رایگان' : 'روز مونده' ); ?></small>
							</span>
						</div>
						<div class="sp-dplan__txt">
							<p class="sp-dplan__name"><?php echo esc_html( $sp_plan['label'] ); ?><?php if ( sp_is_founder( $sp_uid ) ) : ?><span class="sp-fbadge">★ پرو ویژه</span><?php endif; ?></p>
							<?php if ( sp_is_founder( $sp_uid ) ) : ?>
								<p class="sp-dplan__note">تو جزو ۵۰ نفر اولی؛ قیمت تمدیدت همیشه <?php echo esc_html( sp_fa( sp_founder_price( $sp_uid ) ) ); ?> تومان می‌مونه، حتی وقتی قیمت پرو بالا بره.</p>
							<?php endif; ?>
							<p class="sp-dplan__note">
								<?php
								if ( 'free' === $sp_plan['plan'] ) {
									echo 'یه دستور قابل ویرایش داری؛ اعمال قیمت مرجع برای دستورهای فقط‌خواندنی ممکن نیست.';
								} elseif ( 'trial' === $sp_plan['plan'] ) {
									echo 'پرو رایگانته. بعدش یه دستور برات رایگان می‌مونه.';
								} elseif ( ! empty( $sp_plan['until'] ) ) {
									echo 'پرو تا ' . esc_html( $sp_plan['until'] ) . ' فعاله.';
								} else {
									echo 'پروی تو همیشه فعاله.';
								}
								?>
							</p>
							<?php if ( 'pro' !== $sp_plan['plan'] ) : ?>
								<button type="button" class="sp-btn sp-pro-cta sp-btn--coral sp-btn--sm" data-tab-go="pay"><?php echo 'free' === $sp_plan['plan'] ? 'پرو رو بگیر' : 'خرید پرو ویژه'; ?></button>
							<?php endif; ?>
						</div>
					</div>
					<ul class="sp-dfeat">
						<?php
						$sp_rows = array(
							array( 'ماشین‌حساب با قیمت روز مواد', true ),
							array( 'ذخیره‌ی دستور', true ),
							array( 'هر چند تا دستور که بخوای', ! $sp_free ),
							array( 'اعمال انتخابی قیمت مرجع روی دستورهای قابل‌ویرایش', true ),
							array( 'هشدار وقتی زیر قیمت تمام‌شده می‌فروشی', ! $sp_free ),
						);
						foreach ( $sp_rows as $r ) :
							?>
							<li class="<?php echo $r[1] ? '' : 'is-off'; ?>"><?php echo sp_icon( $r[1] ? 'check' : 'lock', 16 ); // phpcs:ignore ?><?php echo esc_html( $r[0] ); ?></li>
						<?php endforeach; ?>
					</ul>
				</div>
			</div>

			<!-- ===== تب ارتقا به پرو (کارت‌به‌کارت) ===== -->
			<div class="sp-dpanel" data-panel="pay" hidden>
				<div class="sp-dhead"><h2><?php echo sp_icon( 'spark', 22 ); // phpcs:ignore ?>ارتقا به پرو</h2></div>

				<?php if ( isset( $_GET['paid'] ) ) : ?>
					<div class="sp-note sp-note--ok">
						<b>رسیدت رسید، ممنون!</b>
						<p>حداکثر تا ۲۴ ساعت آینده پرداختت چک می‌شه و حساب پروت فعال می‌شه. لازم نیست کار دیگه‌ای بکنی؛ همین‌جا وضعیتش رو می‌بینی.</p>
					</div>
				<?php endif; ?>
				<?php if ( isset( $_GET['payerr'] ) ) : ?>
					<div class="sp-note sp-note--bad"><b>فرستاده نشد:</b> <?php echo esc_html( wp_unslash( $_GET['payerr'] ) ); ?></div>
				<?php endif; ?>

				<?php if ( $sp_pending ) : ?>
					<div class="sp-note sp-note--wait">
						<b>یه رسید در انتظار تأییده.</b>
						<p>رسیدی که <?php echo esc_html( sp_jdate( get_the_date( 'Y-m-d', $sp_pending ) ) ); ?> فرستادی داره بررسی می‌شه. حداکثر تا ۲۴ ساعت بعد از ارسال، حسابت فعال می‌شه. اگه عجله داری، به پشتیبانی پیام بده.</p>
					</div>
				<?php endif; ?>

				<?php if ( ! $sp_card['card_number'] ) : ?>
					<div class="sp-dbox"><p class="sp-dempty">فعلاً راه پرداخت باز نیست. کمی بعد دوباره سر بزن.</p></div>
				<?php else : ?>
					<form class="sp-pay" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
						<?php wp_nonce_field( 'sp_pay_submit' ); ?>
						<input type="hidden" name="action" value="sp_pay_submit">

						<section class="sp-dbox">
							<h2><span class="sp-pay__n">۱</span>پلنت رو انتخاب کن</h2>
							<div class="sp-plans">
								<?php foreach ( $sp_options as $sp_k => $sp_pl ) : ?>
									<label class="sp-planpick">
										<input type="radio" name="plan" value="<?php echo esc_attr( $sp_k ); ?>" data-price="<?php echo (int) $sp_pl['price']; ?>" data-plan-name="<?php echo esc_attr( $sp_pl['name'] ); ?>" <?php checked( $sp_k, $sp_pick ); ?>>
										<span class="sp-planpick__box">
											<b><?php echo esc_html( $sp_pl['name'] ); ?></b>
											<?php if ( 'founder' === $sp_k && sp_pay_founder_savings( $sp_uid ) > 0 ) : ?><span class="sp-planpick__deal"><?php echo esc_html( sp_fa( sp_pay_founder_savings( $sp_uid ) ) ); ?>٪ کمتر از سالانه</span><?php elseif ( 'year' === $sp_k && sp_pay_year_savings() > 0 ) : ?><span class="sp-planpick__deal"><?php echo esc_html( sp_fa( sp_pay_year_savings() ) ); ?> تومان صرفه‌جویی</span><?php endif; ?>
											<span class="sp-planpick__p"><?php echo esc_html( sp_fa( $sp_pl['price'] ) ); ?><small>تومان</small></span>
											<small><?php echo esc_html( $sp_pl['note'] ); ?></small>
										</span>
									</label>
								<?php endforeach; ?>
							</div>
						</section>

						<section class="sp-dbox sp-pay-destination">
							<h2><span class="sp-pay__n">۲</span>مبلغ پلن رو واریز کن</h2>
							<div class="sp-pay-destination__summary" aria-live="polite">
								<div><small>پلن انتخابی</small><b id="sp-pay-plan-name"><?php echo esc_html( $sp_selected_plan['name'] ); ?></b></div>
								<div><small>مبلغ واریز</small><b><bdi dir="ltr" id="sp-pay-plan-total"><?php echo esc_html( sp_fa( $sp_selected_plan['price'] ) ); ?></bdi> <span>تومان</span></b></div>
							</div>
							<div class="sp-cardbox">
								<div class="sp-cardbox__top">
									<b><?php echo esc_html( $sp_card['card_bank'] ? $sp_card['card_bank'] : 'کارت بانکی' ); ?></b>
									<span>کارت مقصد</span>
								</div>
								<p class="sp-cardbox__num" id="sp-card-num" dir="ltr"><?php echo esc_html( sp_fa_digits_group( $sp_card['card_number'] ) ); ?></p>
								<div class="sp-cardbox__bot">
									<div class="sp-cardbox__owner"><small>به نام</small><b><?php echo esc_html( $sp_card['card_name'] ); ?></b></div>
									<button type="button" class="sp-btn sp-cardbox__copy" data-copy="<?php echo esc_attr( $sp_card['card_number'] ); ?>"><?php echo sp_icon( 'copy', 16 ); // phpcs:ignore ?><span data-copy-label>کپی شماره کارت</span></button>
								</div>
								<p class="sp-cardbox__status" id="sp-card-copy-status" role="status" hidden></p>
							</div>
							<div class="sp-pay-destination__next">
								<p>شماره رو در اپ بانکی وارد کن و بعد از واریز، رسیدش رو بفرست.</p>
								<a data-receipt-jump href="#sp-pay-receipt">واریز کردم؛ ارسال رسید <?php echo sp_icon( 'arrow', 15 ); // phpcs:ignore ?></a>
							</div>
						</section>

						<section class="sp-dbox sp-pay-receipt" id="sp-pay-receipt">
							<h2 tabindex="-1"><span class="sp-pay__n">۳</span>رسیدت رو بفرست</h2>
							<div class="sp-payf">
								<label>مبلغی که واریز کردی (تومان)
									<input type="text" name="amount" id="sp-pay-amount" inputmode="numeric" value="<?php echo esc_attr( sp_fa( $sp_selected_plan['price'] ) ); ?>" required>
								</label>
								<label>شماره پیگیری یا ۴ رقم آخر کارتت
									<input type="text" name="ref" inputmode="numeric" dir="ltr" placeholder="مثلاً ۱۲۳۴۵۶" required>
								</label>
								<label class="sp-payf__file">عکس رسید (JPG، PNG یا PDF، کمتر از ۵ مگابایت)
									<input type="file" name="receipt" accept=".jpg,.jpeg,.png,.webp,.pdf,image/*,application/pdf" required>
								</label>
							</div>
							<button class="sp-btn sp-btn--coral sp-btn--block" type="submit">فرستادن رسید</button>
							<p class="sp-dbox__note">بعد از فرستادن، حداکثر تا ۲۴ ساعت حسابت پرو می‌شه. اگه مشکلی بود، همین‌جا بهت می‌گیم.</p>
						</section>
					</form>
				<?php endif; ?>

				<?php if ( $sp_pays ) : ?>
					<section class="sp-dbox">
						<h2><?php echo sp_icon( 'clock', 20 ); // phpcs:ignore ?>پرداخت‌های من</h2>
						<ul class="sp-paylist">
							<?php foreach ( $sp_pays as $sp_p ) : $sp_s = sp_pay_status( $sp_p->ID ); ?>
								<li class="is-<?php echo esc_attr( $sp_s ); ?>">
									<b><?php echo esc_html( sp_pay_plan( (string) get_post_meta( $sp_p->ID, 'sp_plan', true ) )['name'] ); ?></b>
									<span><?php echo esc_html( sp_fa( (int) get_post_meta( $sp_p->ID, 'sp_amount', true ) ) ); ?> تومان · <?php echo esc_html( sp_jdate( get_the_date( 'Y-m-d', $sp_p ) ) ); ?></span>
									<i><?php echo esc_html( sp_pay_status_label( $sp_s ) ); ?></i>
									<?php if ( 'no' === $sp_s && get_post_meta( $sp_p->ID, 'sp_why', true ) ) : ?>
										<small><?php echo esc_html( (string) get_post_meta( $sp_p->ID, 'sp_why', true ) ); ?></small>
									<?php endif; ?>
								</li>
							<?php endforeach; ?>
						</ul>
					</section>
				<?php endif; ?>
			</div>

		</div>
	</div>
</section>
<?php
get_footer();
