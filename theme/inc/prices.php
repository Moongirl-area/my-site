<?php
/**
 * قیمت مرجع مواد، دستورهای ماشین‌حساب رایگان، و صفحه‌ی تنظیمات در پیشخوان.
 * قیمت‌ها از پیشخوان وردپرس عوض می‌شوند: پیشخوان ← سودپز.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** منبع‌های قیمت مرجع. */
function sp_price_sources() {
	return array(
		'digikala_fresh' => 'سوپرمارکت دیجی‌کالا (بدون تخفیف)',
		'mayadin' => 'میادین میوه و تره‌بار تهران',
		'emalls'  => 'ایمالز (منبع قبلی)',
		'sci'     => 'مرکز آمار ایران',
		'manual'  => 'بررسی سودپز',
	);
}

/**
 * قیمت مرجع تأییدشده‌ی هر ماده: array( p => تومان برای هر واحد خرید، src => منبع، date => Y-m-d ).
 * نسخه‌ی قدیمی فقط عدد ذخیره می‌کرد؛ آن هم خوانده می‌شود.
 */
function sp_price_info() {
	$saved = get_option( 'sp_prices', array() );
	$s     = get_option( 'sp_settings', array() );
	$out   = array();
	foreach ( sp_ingredients() as $key => $ing ) {
		$v = isset( $saved[ $key ] ) ? $saved[ $key ] : 0;
		if ( is_array( $v ) ) {
			$out[ $key ] = wp_parse_args( $v, array( 'p' => 0, 'src' => 'manual', 'date' => '' ) );
			$out[ $key ]['p'] = (float) $out[ $key ]['p'];
		} else {
			$out[ $key ] = array( 'p' => (float) $v, 'src' => 'manual', 'date' => '' );
		}
	}
	return $out;
}

/** فقط عدد قیمت‌ها (برای کدهای قدیمی‌تر). */
function sp_current_prices() {
	return array_map( function ( $i ) { return $i['p']; }, sp_price_info() );
}

/** آیا قیمت همه‌ی مواد دستورهای آماده‌ی یک آشپزخونه وارد شده؟ بدون آرگومان: هر دو. */
function sp_prices_ready( $kitchen = '' ) {
	$prices = sp_current_prices();
	foreach ( sp_recipes() as $r ) {
		if ( $kitchen && $r['kitchen'] !== $kitchen ) {
			continue;
		}
		foreach ( array_keys( $r['items'] ) as $key ) {
			if ( empty( $prices[ $key ] ) ) {
				return false;
			}
		}
	}
	return true;
}

/** تازه‌ترین تاریخ قیمت مرجع (شمسی، برای نمایش)؛ خالی اگر هیچ. */
function sp_prices_latest_date() {
	$max = '';
	foreach ( sp_price_info() as $i ) {
		if ( $i['p'] && $i['date'] > $max ) {
			$max = $i['date'];
		}
	}
	return $max ? sp_jdate( strtotime( $max . ' 12:00:00' ) ) : '';
}

function sp_settings() {
	return wp_parse_args( get_option( 'sp_settings', array() ), array(
		'wage'          => 0,   // دستمزد ساعتی پیش‌فرض
		'oven'          => 0,   // هزینه‌ی گاز/برق هر ساعت فر
		'packaging'     => 0,   // جعبه و بسته‌بندی هر کیک
		'stove'         => 0,   // هزینه‌ی گاز هر ساعت اجاق (غذا)
		'container'     => 0,   // ظرف و بسته‌بندی هر پرس غذا
		'margin'        => 30,  // درصد سود هدف روی قیمت فروش
		'prices_date'   => '',  // (قدیمی) تاریخ دستی قیمت‌ها
		'founders_left' => '',  // تعداد واقعی جای خالی بنیان‌گذار؛ خالی = نمایش داده نشود
		'trial_days'    => 14,  // روزهای پرو رایگان بعد از عضویت
		'card_number'   => '',  // شماره کارت برای پرداخت کارت‌به‌کارت
		'card_name'     => '',  // اسم صاحب کارت
		'card_bank'     => '',  // اسم بانک
		'price_year'    => 4990000,
		'price_month'   => 599000,
		'price_founder' => 2990000,
		'mail_from'     => '',  // آدرس فرستنده‌ی ایمیل‌های سایت
		'mail_name'     => 'سودپز',
	) );
}

/** داده‌ای که به ماشین‌حساب (جاوااسکریپت) داده می‌شود. */
function sp_calculator_data() {
	$s     = sp_settings();
	$info  = sp_price_info();
	$ings  = array();
	foreach ( sp_ingredients() as $key => $ing ) {
		$pi            = $info[ $key ];
		$ing['p']      = $pi['p'];
		$ing['src']    = ''; // Store identity is internal audit data, never a calculator label.
		$ing['retail'] = function_exists( 'sp_retail_public_snapshot' )
			? sp_retail_public_snapshot( $key, $pi )
			: array( 'status' => $pi['p'] > 0 ? 'legacy' : 'missing', 'scope' => '', 'variant' => '', 'options' => array(), 'version' => '', 'valid_until' => 0 );
		$ing['date']   = $pi['p'] && $pi['date'] ? sp_jdate( strtotime( $pi['date'] . ' 12:00:00' ) ) : '';
		$ings[ $key ]  = $ing;
	}
	$recipes = array();
	foreach ( sp_recipes() as $key => $r ) {
		$r['imgUrl']     = ! empty( $r['img'] ) ? sp_img_url( $r['img'] ) : '';
		$r['iconSvg']    = sp_icon( $r['icon'], 20 );
		$recipes[ $key ] = $r;
	}
	$icons = array();
	foreach ( array( 'plus', 'x', 'trash', 'search', 'check', 'refresh', 'calc', 'cake', 'pot', 'tag', 'info', 'arrow', 'clock', 'flame', 'box', 'list', 'copy', 'save', 'edit', 'user' ) as $ic ) {
		$icons[ $ic ] = sp_icon( $ic, 18 );
	}
	return array(
		'user'       => function_exists( 'sp_calc_user_data' ) ? sp_calc_user_data() : array( 'in' => false ),
		'units'       => sp_units(),
		'groups'      => sp_ing_groups(),
		'ingredients' => $ings,
		'recipes'     => $recipes,
		'kitchens'    => sp_kitchens(),
		'yieldUnits'  => sp_yield_units(),
		'icons'       => $icons,
		'defaults'    => array(
			'wage'      => (float) $s['wage'],
			'oven'      => (float) $s['oven'],
			'packaging' => (float) $s['packaging'],
			'stove'     => (float) $s['stove'],
			'container' => (float) $s['container'],
			'margin'    => (float) $s['margin'],
		),
		'pricesDate'  => sp_prices_latest_date(),
		'foundersUrl' => sp_url( 'founders' ),
	);
}

/* ---------- صفحه‌ی تنظیمات در پیشخوان ---------- */

/* منوی «سودپز». زیرمنوی اول خودِ صفحه‌ی قیمت‌هاست تا کلیک روی «سودپز» همیشه همین‌جا بیاید،
   نه به «درخواست‌ها»/«پیام‌ها» که وردپرس زیر همین منو اضافه می‌کند. اولویت ۹ = قبل از آن‌ها. */
add_action( 'admin_menu', function () {
	add_menu_page( 'سودپز', 'سودپز', 'manage_options', 'soodpaz', 'sp_admin_page', 'dashicons-chart-line', 3 );
	add_submenu_page( 'soodpaz', 'قیمت مواد و تنظیمات', 'قیمت مواد و تنظیمات', 'manage_options', 'soodpaz', 'sp_admin_page', 0 );
}, 9 );

/** پیشنهادهای قیمت این هفته (از منبع‌ها) که هنوز تأیید نشده‌اند. */
function sp_price_proposals() {
	return function_exists( 'sp_retail_reviewable_proposals' ) ? sp_retail_reviewable_proposals() : array();
}

/** تغییر بزرگ یا نمونه ضعیف فقط با تیک خود ردیف قابل تأیید است. */
function sp_retail_review( $row, $current ) {
	return ! empty( $row['review'] ) || count( $row['samples'] ) < 3
		|| ( $current > 0 && abs( $row['p'] - $current ) / $current > 0.30 );
}

function sp_retail_evidence( $row, $unit ) {
	?>
	<details>
		<summary style="cursor:pointer">بسته‌ها و محاسبهٔ هر <?php echo esc_html( $unit ); ?></summary>
		<ol>
			<?php foreach ( $row['samples'] as $sample ) :
				$qty = rtrim( rtrim( number_format( $sample['qty'], 6, '.', '' ), '0' ), '.' );
				?>
				<li><a target="_blank" rel="noopener" href="<?php echo esc_url( 'https://www.digikala.com/product/dkp-' . (int) $sample['id'] . '/' ); ?>"><?php echo esc_html( $sample['title'] ); ?></a>
					<br><?php echo esc_html( number_format( $sample['total'] ) . ' تومان تقسیم بر ' . $qty . ' ' . $unit . ' ≈ ' . number_format( $sample['unit_price'] ) . ' تومان برای هر ' . $unit ); ?>
				<?php if ( ! empty( $sample['observed_at'] ) ) : ?>
						<br><small><?php echo esc_html( ( $sample['brand_name'] ?: 'برند تأییدنشده' ) . ' · ' . ( $sample['location']['city'] ?? 'شهر نامشخص' ) . ' · ' . $sample['observed_at'] . ' · قیمت عادی خام: ' . $sample['rrp_price_rial'] . ' ' . $sample['currency_raw'] . ' · قیمت فروش خام: ' . $sample['selling_price_rial'] . ( 'source_convention_irr' === ( $sample['currency_basis'] ?? null ) ? ' · واحد ریال بر اساس قرارداد منبع (نه فیلد پاسخ)' : '' ) ); ?></small>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ol>
	</details>
	<?php
}

add_action( 'admin_post_sp_save_settings', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'دسترسی ندارید.' );
	}
	check_admin_referer( 'sp_save_settings' );

	$num = function ( $raw ) {
		return max( 0, (float) preg_replace( '/[^0-9.]/', '', sp_en_digits( (string) $raw ) ) );
	};

	// Price, brand portfolio and consumption marker are persisted together.
	$price_result = sp_retail_save_admin_prices( wp_unslash( $_POST ), get_current_user_id() );
	if ( ! $price_result['ok'] ) {
		wp_die( esc_html( $price_result['error'] ) );
	}

	$left_raw = isset( $_POST['founders_left'] ) ? trim( sp_en_digits( wp_unslash( $_POST['founders_left'] ) ) ) : '';
	$old      = sp_settings();
	update_option( 'sp_settings', array(
		'wage'          => $num( wp_unslash( $_POST['wage'] ?? '' ) ),
		'oven'          => $num( wp_unslash( $_POST['oven'] ?? '' ) ),
		'packaging'     => $num( wp_unslash( $_POST['packaging'] ?? '' ) ),
		'stove'         => $num( wp_unslash( $_POST['stove'] ?? '' ) ),
		'container'     => $num( wp_unslash( $_POST['container'] ?? '' ) ),
		'margin'        => min( 90, $num( wp_unslash( $_POST['margin'] ?? '' ) ) ),
		'prices_date'   => $old['prices_date'],
		'founders_left' => '' === $left_raw ? '' : (int) $left_raw,
		'trial_days'    => min( 90, (int) $num( wp_unslash( $_POST['trial_days'] ?? '14' ) ) ),
		'card_number'   => preg_replace( '/[^0-9]/', '', sp_en_digits( wp_unslash( $_POST['card_number'] ?? '' ) ) ),
		'card_name'     => sanitize_text_field( wp_unslash( $_POST['card_name'] ?? '' ) ),
		'card_bank'     => sanitize_text_field( wp_unslash( $_POST['card_bank'] ?? '' ) ),
		'price_year'    => (int) $num( wp_unslash( $_POST['price_year'] ?? '4990000' ) ),
		'price_month'   => (int) $num( wp_unslash( $_POST['price_month'] ?? '599000' ) ),
		'price_founder' => (int) $num( wp_unslash( $_POST['price_founder'] ?? '2990000' ) ),
		'mail_from'     => sanitize_email( wp_unslash( $_POST['mail_from'] ?? '' ) ),
		'mail_name'     => sanitize_text_field( wp_unslash( $_POST['mail_name'] ?? 'سودپز' ) ),
	) );

	wp_safe_redirect( admin_url( 'admin.php?page=soodpaz&saved=1' ) );
	exit;
} );

/** Separate nonce/lock: changing the reference type cannot also approve prices
 * from a previous policy or modify unrelated settings. */
add_action( 'admin_post_sp_save_reference_types', function () {
	if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'دسترسی ندارید.' ); }
	check_admin_referer( 'sp_save_reference_types' );
	$policy = sp_retail_reference_validate( wp_unslash( $_POST['reference_type'] ?? array() ) );
	if ( null === $policy ) { wp_die( 'نوع مرجع معتبر نیست.' ); }
	$lock = sp_retail_engine_lock();
	if ( ! $lock ) { wp_die( 'بررسی قیمت در حال اجرا است. دوباره تلاش کن.' ); }
	$ok = false;
	try {
		if ( ! get_option( 'sp_retail_job' ) ) {
			$ok = sp_retail_store_option( 'sp_retail_reference_policy', $policy );
		}
	} finally {
		sp_retail_engine_unlock( $lock );
	}
	if ( ! $ok ) { wp_die( 'ذخیره انجام نشد یا یک بررسی در حال اجرا است.' ); }
	if ( function_exists( 'sp_flush_all_caches' ) ) { sp_flush_all_caches(); }
	wp_safe_redirect( admin_url( 'admin.php?page=soodpaz&saved=1' ) );
	exit;
} );

/** Source activation is independent of price/settings writes. */
add_action( 'admin_post_sp_retail_activation', function () {
	if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'دسترسی ندارید.' ); }
	check_admin_referer( 'sp_retail_activation' );
	$post = wp_unslash( $_POST );
	if ( ! sp_retail_set_activation( $post['retail_action'] ?? '', '1' === ( $post['source_verified'] ?? '' ),
		'1' === ( $post['currency_verified'] ?? '' ), (int) get_current_user_id(), $post['activation_version'] ?? '' ) ) {
		wp_die( 'تغییر وضعیت انجام نشد. تأییدها یا وضعیت بررسی را کنترل کن و صفحه را تازه کن.' );
	}
	if ( function_exists( 'sp_flush_all_caches' ) ) { sp_flush_all_caches(); }
	wp_safe_redirect( admin_url( 'admin.php?page=soodpaz&saved=1' ) );
	exit;
} );

function sp_admin_page() {
	$info  = sp_price_info();
	$props = sp_price_proposals();
	$srcs  = sp_price_sources();
	$s     = sp_settings();
	$fmt   = function ( $n ) { return $n ? number_format( $n ) : '—'; };
	$jd    = function ( $d ) { return $d ? sp_jdate( strtotime( $d . ' 12:00:00' ) ) : ''; };
	$last  = get_option( 'sp_price_fetch_log', array() );
	$job   = get_option( 'sp_retail_job' );
	$enabled = sp_retail_engine_enabled();
	$stored_props = get_option( 'sp_price_proposals', array() );
	$held_rows = is_array( $stored_props ) ? array_diff_key( $stored_props, $props ) : array();
	$held_rows = array_filter( $held_rows, static function ( $row, $key ) use ( $info ) {
		return ! sp_retail_decided( $row, $info[ $key ] ?? null );
	}, ARRAY_FILTER_USE_BOTH );
	$held_count = count( $held_rows );
	$worker_lock = get_option( 'sp_retail_lock' );
	if ( $job ) {
		$props = array();
	}
	?>
	<div class="wrap" dir="rtl">
		<h1>سودپز: قیمت مواد و تنظیمات</h1>
		<?php if ( isset( $_GET['saved'] ) ) : ?>
			<div class="notice notice-success"><p>ذخیره شد.</p></div>
		<?php endif; ?>
		<?php if ( ! $enabled ) : ?>
			<div class="notice notice-warning"><p>دریافت قیمت فروشگاهی تا اعتبارسنجی و فعال‌سازی منبع غیرفعال است. قیمت دستی همچنان قابل تغییر است.</p></div>
		<?php elseif ( $job ) : ?>
			<div class="notice notice-info"><p>دریافت قیمت از سوپرمارکت دیجی‌کالا در حال انجام است. <?php echo (int) ( $job['processed'] ?? 0 ); ?> از <?php echo (int) ( $job['total'] ?? 0 ); ?> جست‌وجو انجام شده. با بازدیدهای سایت ادامه پیدا می‌کند. <a href="<?php echo esc_url( admin_url( 'admin.php?page=soodpaz' ) ); ?>">بررسی پیشرفت</a></p></div>
		<?php elseif ( isset( $_GET['fetched'] ) && empty( $last['errors'] ) ) : ?>
			<div class="notice notice-info"><p>بررسی فروشگاه تمام شد.</p></div>
		<?php endif; ?>
		<?php if ( $enabled && ! sp_retail_fresh_currency_confirmed() ) : ?>
			<div class="notice notice-info"><p>قیمت‌های بدون واحد پول صریح، تا تأیید مستقل قرارداد ریالی منبع برای تصویب مدیر نگه داشته می‌شوند. قیمت‌های قبلی تغییر نمی‌کنند.</p></div>
		<?php endif; ?>
		<?php if ( $worker_lock && ( is_array( $worker_lock ) ? ( $worker_lock['started'] ?? time() ) : (int) $worker_lock ) < time() - 90 ) : ?>
			<div class="notice notice-warning"><p>قفل بررسی قیمت طولانی شده است؛ برای جلوگیری از اجرای هم‌زمان، نیاز به بررسی مدیر فنی دارد.</p></div>
		<?php endif; ?>
		<?php if ( ! empty( $last['errors'] ) ) : ?>
			<div class="notice notice-warning"><p>خطای آخرین بررسی فروشگاه · <?php echo esc_html( implode( '، ', $last['errors'] ) ); ?></p></div>
		<?php endif; ?>

		<h2>وضعیت دریافت قیمت فروشگاهی</h2>
		<?php if ( sp_retail_activation_managed() ) : ?>
			<p>وضعیت: <strong><?php echo $enabled ? 'فعال' : 'غیرفعال'; ?></strong>. فعال‌سازی فقط اجازهٔ دریافت و ساخت پیشنهاد می‌دهد؛ قیمت سایت بدون تأیید جداگانه عوض نمی‌شود.</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="sp_retail_activation">
				<input type="hidden" name="activation_version" value="<?php echo esc_attr( sp_retail_fingerprint( get_option( 'sp_retail_activation', array() ) ) ); ?>">
				<?php wp_nonce_field( 'sp_retail_activation' ); ?>
				<?php if ( $enabled ) : ?>
					<button class="button button-secondary" name="retail_action" value="disable">توقف دریافت خودکار</button>
				<?php else : ?>
					<p><label><input type="checkbox" name="source_verified" value="1" required> دسترسی پایدار و مجاز به منبع فروشگاهی را بررسی کرده‌ام.</label></p>
					<p><label><input type="checkbox" name="currency_verified" value="1" required> قیمت عادی در دادهٔ منبع به ریال و نمایش فروشگاه به تومان را تطبیق داده‌ام.</label></p>
					<p><button class="button button-primary" name="retail_action" value="enable">فعال‌سازی دریافت قیمت</button></p>
				<?php endif; ?>
			</form>
		<?php else : ?>
			<p>وضعیت دریافت از تنظیمات فنی هاست کنترل می‌شود.</p>
		<?php endif; ?>

		<h2>نوع مرجع مواد</h2>
		<p>برای هر ماده فقط برندهای نوع انتخاب‌شده مقایسه می‌شوند. اگر نمونه معتبر نباشد، قیمت قبلی حفظ می‌شود. تغییر نوع مرجع، پیشنهادهای قبلی را تا بررسی دوباره غیرفعال می‌کند.</p>
		<?php $reference_policy = sp_retail_reference_policy(); ?>
		<?php if ( null === $reference_policy ) : ?><p>پیکربندی نوع مرجع معتبر نیست؛ دوباره نوع‌ها را انتخاب و ذخیره کن.</p><?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="sp_save_reference_types">
			<?php wp_nonce_field( 'sp_save_reference_types' ); ?>
			<table class="form-table" role="presentation">
				<?php foreach ( sp_retail_reference_options() as $key => $choices ) : ?>
					<tr><th><?php echo esc_html( sp_ingredients()[ $key ]['name'] ); ?></th><td>
						<select name="reference_type[<?php echo esc_attr( $key ); ?>]" <?php echo $job ? 'disabled' : ''; ?>>
							<?php foreach ( $choices as $id => $label ) : ?>
								<option value="<?php echo esc_attr( $id ); ?>" <?php echo ( $reference_policy[ $key ] ?? '' ) === $id ? 'selected' : ''; ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</td></tr>
				<?php endforeach; ?>
			</table>
			<?php if ( ! $job ) : ?><button class="button button-secondary">ذخیره نوع مرجع</button><?php endif; ?>
		</form>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="sp_save_settings">
			<?php wp_nonce_field( 'sp_save_settings' ); ?>
			<input type="hidden" name="price_version" value="<?php echo esc_attr( sp_retail_fingerprint( get_option( 'sp_prices', array() ) ) ); ?>">

			<h2>پیشنهادهای قیمت این هفته (<?php echo (int) count( $props ); ?>)</h2>
			<p>
				پس از فعال‌سازی، قیمت عادی بسته‌های موجود در سوپرمارکت دیجی‌کالا به تومان برای هر واحد خرید تبدیل می‌شود. قیمت عمومی، قیمت قطعی شهر خاص نیست. کالاهای ناهم‌نوع با هم ترکیب نمی‌شوند و هر پیشنهاد باید جداگانه تأیید شود.
				<?php if ( ! empty( $last['time'] ) && 'digikala_fresh' === ( $last['source'] ?? '' ) ) : ?>
					<br><small>آخرین گرفتن قیمت: <?php echo esc_html( $jd( substr( $last['time'], 0, 10 ) ) . ' ' . substr( $last['time'], 11, 5 ) ); ?> · <?php echo esc_html( $last['summary'] ?? '' ); ?></small>
					<?php
					if ( ! empty( $last['missing'] ) ) {
						$ings = sp_ingredients();
						$miss = array_map( function ( $k ) use ( $ings ) { return isset( $ings[ $k ] ) ? $ings[ $k ]['name'] : $k; }, $last['missing'] );
						echo '<br><small style="color:#777">نمونهٔ قابل اتکا پیدا نشد. قیمت قبلی حفظ شده و می‌توانی دستی عوضش کنی.  ' . esc_html( implode( '، ', $miss ) ) . '</small>';
					}
					?>
				<?php endif; ?>
			</p>
			<?php if ( $enabled && ! $job ) : ?><p><a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sp_fetch_prices' ), 'sp_fetch_prices' ) ); ?>">دریافت قیمت عادی از دیجی‌کالا</a></p><?php endif; ?>
			<?php if ( $held_count ) : ?>
				<details><summary><?php echo (int) $held_count; ?> پیشنهاد قبلی (فقط مشاهده؛ غیرقابل تأیید)</summary>
					<ul>
					<?php foreach ( $held_rows as $key => $held ) : if ( ! is_array( $held ) || ! isset( $info[ $key ] ) || ! is_numeric( $held['p'] ?? null ) ) { continue; } ?>
						<li><?php echo esc_html( sp_ingredients()[ $key ]['name'] . ' · ' . number_format( (float) $held['p'] ) . ' تومان · ' . ( $held['date'] ?? 'تاریخ نامشخص' ) ); ?></li>
					<?php endforeach; ?>
					</ul>
				</details>
			<?php endif; ?>
			<?php if ( ! empty( $last['diagnostics'] ) ) : ?>
				<details><summary>جزئیات بررسی و علت نبود پیشنهاد</summary>
					<ul>
					<?php foreach ( $last['diagnostics'] as $key => $diag ) : ?>
						<li><?php echo esc_html( ( sp_ingredients()[ $key ]['name'] ?? $key ) . ' — ' . ( $diag['status'] ?? '' ) . ' · ' . ( $diag['observed_at'] ?? '' ) ); ?>
							<?php foreach ( $diag['variants'] ?? array() as $variant ) : ?><br><small><?php echo esc_html( $variant['name'] . ': ' . ( null === $variant['price'] ? 'بدون قیمت معتبر' : number_format( $variant['price'] ) . ' تومان' ) . ' · ' . $variant['count'] . ' نمونه' ); ?></small><?php endforeach; ?>
							<?php if ( ! empty( $diag['reasons'] ) ) : ?><br><small><?php foreach ( $diag['reasons'] as $reason => $count ) { echo esc_html( $reason . ' (' . $count . ') ' ); } ?></small><?php endif; ?>
						</li>
					<?php endforeach; ?>
					</ul>
				</details>
			<?php endif; ?>
			<?php if ( $props ) : ?>
				<input type="hidden" name="proposal_version" value="<?php echo esc_attr( hash( 'sha256', serialize( $props ) ) ); ?>">
				<table class="widefat striped" style="max-width:980px">
					<thead><tr><th style="width:30px">تأیید</th><th>ماده</th><th>قیمت فعلی</th><th>پیشنهاد</th><th>تغییر</th><th>منبع</th><th>رد کن</th></tr></thead>
					<tbody>
					<?php foreach ( $props as $key => $pr ) : if ( ! isset( $info[ $key ] ) ) { continue; } $ing = sp_ingredients()[ $key ]; $cur = $info[ $key ]['p']; $review = sp_retail_review( $pr, $cur ); $chg = $cur ? ( $pr['p'] - $cur ) / $cur * 100 : null; ?>
						<tr<?php echo $review ? ' style="background:#fff4e5"' : ''; ?>>
							<td><input class="<?php echo $review ? 'sp-review' : 'sp-ap'; ?>" type="checkbox" name="approve[<?php echo esc_attr( $key ); ?>]" value="1"></td>
							<td><b><?php echo esc_html( $ing['name'] ); ?></b> <small>(هر <?php echo esc_html( $ing['unit'] ); ?>)</small></td>
							<td><?php echo esc_html( $fmt( $cur ) ); ?></td>
							<td><b><?php echo esc_html( $fmt( $pr['p'] ) ); ?></b></td>
							<td><?php echo null === $chg ? 'جدید' : esc_html( ( $chg > 0 ? '+' : '' ) . round( $chg ) . '٪' ); ?><?php echo $review ? ' ⚠️' : ''; ?></td>
							<td><?php echo esc_html( $srcs[ $pr['src'] ] ?? $pr['src'] ); ?> · <?php echo esc_html( $jd( $pr['date'] ) ); ?><?php if ( ! empty( $pr['note'] ) ) : ?><br><small><?php echo esc_html( $pr['note'] ); ?></small><?php endif; ?><?php sp_retail_evidence( $pr, $ing['unit'] ); ?>
								<?php $verified = sp_retail_validate_candidate( $key, $pr ); ?>
								<?php if ( $verified && $verified['brands'] ) : ?>
									<fieldset style="margin-top:8px"><legend>برندهای قابل ارائه (اختیاری)</legend>
									<?php foreach ( $verified['brands'] as $brand_id => $brand ) : ?>
										<label style="display:block"><input type="checkbox" name="brand_approve[<?php echo esc_attr( $key ); ?>][<?php echo esc_attr( $brand_id ); ?>]" value="1"> <?php echo esc_html( $brand['brand_name'] . ' · ' . number_format( $brand['price'] ) . ' تومان · ' . $brand['sample_count'] . ' نمونه' ); ?></label>
									<?php endforeach; ?>
									</fieldset>
								<?php elseif ( ! $verified ) : ?><small style="color:#b32d2e">شواهد این پیشنهاد نیاز به بررسی فنی دارد.</small>
								<?php else : ?><small>قیمت عمومی؛ برند معتبر برای انتخاب پیدا نشد.</small><?php endif; ?>
							</td>
							<td><input type="checkbox" name="reject[<?php echo esc_attr( $key ); ?>]" value="1"></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<p><small>برای هر ماده جداگانه قیمت عمومی را تأیید کن و در صورت تمایل برندهای تأییدشده را هم تیک بزن. اگر برندی را انتخاب نکنی، فقط قیمت عمومی ثبت می‌شود. رد کردن بر تأیید اولویت دارد.</small></p>
				<p><button class="button button-primary">ذخیرهٔ تصمیم‌های تیک‌خورده</button></p>
			<?php elseif ( ! $job ) : ?>
				<p><i>پیشنهاد تازه‌ای نیست.</i></p>
			<?php endif; ?>

			<h2>قیمت مرجع مواد (تومان، برای هر واحد خرید)</h2>
			<p><small>اگر عددی را دستی عوض کنی، منبعش «بررسی سودپز» و تاریخش امروز ثبت می‌شود.</small></p>
			<table class="widefat striped" style="max-width:820px">
				<thead><tr><th>ماده</th><th>واحد</th><th>قیمت (تومان)</th><th>منبع و تاریخ</th></tr></thead>
				<tbody>
				<?php foreach ( sp_ing_groups() as $sp_g => $sp_label ) : ?>
					<tr><th colspan="4" style="background:#f0f0f1"><?php echo esc_html( $sp_label ); ?></th></tr>
					<?php foreach ( sp_ingredients() as $key => $ing ) : if ( $ing['group'] !== $sp_g ) { continue; } $pi = $info[ $key ]; ?>
					<tr>
						<td><?php echo esc_html( $ing['name'] ); ?></td>
						<td>هر <?php echo esc_html( $ing['unit'] ); ?></td>
						<td><input type="text" inputmode="numeric" name="price[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $pi['p'] ? $pi['p'] : '' ); ?>" style="width:150px;direction:ltr"></td>
						<td><small><?php echo $pi['p'] ? esc_html( ( $srcs[ $pi['src'] ] ?? $pi['src'] ) . ( $pi['date'] ? ' · ' . $jd( $pi['date'] ) : '' ) ) : '<span style="color:#b32d2e">قیمت ندارد</span>'; ?></small>
							<?php if ( ! empty( $pi['retail_approval'] ) ) : $a = $pi['retail_approval']; ?>
								<details><summary>شواهد قیمت تأییدشده</summary>
									<small><?php echo esc_html( ( $a['variant_name'] ?? '' ) . ' · ' . sp_retail_city_label( $a['city'] ?? null ) . ' · ' . ( $a['observed_at'] ?? '' ) ); ?></small>
									<?php foreach ( $a['brands'] ?? array() as $brand ) : ?><br><small><?php echo esc_html( $brand['brand_name'] . ' · ' . number_format( $brand['price'] ) . ' تومان' ); ?></small><?php endforeach; ?>
									<?php if ( ! empty( $a['evidence'] ) ) : sp_retail_evidence( array( 'samples' => $a['evidence'] ), $ing['unit'] ); endif; ?>
								</details>
							<?php endif; ?>
						</td>
					</tr>
					<?php endforeach; ?>
				<?php endforeach; ?>
				</tbody>
			</table>

			<h2>پیش‌فرض‌های ماشین‌حساب</h2>
			<table class="form-table" role="presentation">
				<tr><th>دستمزد ساعتی (تومان)</th><td><input type="text" name="wage" value="<?php echo esc_attr( $s['wage'] ? $s['wage'] : '' ); ?>" style="direction:ltr"></td></tr>
				<tr><th>هزینه‌ی گاز و برق هر ساعت فر (تومان)</th><td><input type="text" name="oven" value="<?php echo esc_attr( $s['oven'] ? $s['oven'] : '' ); ?>" style="direction:ltr"></td></tr>
				<tr><th>جعبه و بسته‌بندی هر کیک (تومان)</th><td><input type="text" name="packaging" value="<?php echo esc_attr( $s['packaging'] ? $s['packaging'] : '' ); ?>" style="direction:ltr"></td></tr>
				<tr><th>غذا: هزینه‌ی گاز هر ساعت اجاق (تومان)</th><td><input type="text" name="stove" value="<?php echo esc_attr( $s['stove'] ? $s['stove'] : '' ); ?>" style="direction:ltr"></td></tr>
				<tr><th>غذا: ظرف و بسته‌بندی هر پرس (تومان)</th><td><input type="text" name="container" value="<?php echo esc_attr( $s['container'] ? $s['container'] : '' ); ?>" style="direction:ltr"></td></tr>
				<tr><th>درصد سود هدف (روی قیمت فروش)</th><td><input type="text" name="margin" value="<?php echo esc_attr( $s['margin'] ); ?>" style="direction:ltr"></td></tr>
			</table>

			<h2>عضویت و پلن‌ها</h2>
			<table class="form-table" role="presentation">
				<tr><th>روزهای پرو رایگان بعد از عضویت</th><td><input type="text" name="trial_days" value="<?php echo esc_attr( $s['trial_days'] ); ?>" style="width:80px;direction:ltr"> روز
				<p class="description">بعد از این مدت، کاربر رایگان فقط یک دستور قابل ویرایش دارد و قیمت دستورهای ذخیره‌شده‌اش دیگر خودکار به‌روز نمی‌شود. برای پرو کردن یک کاربر: کاربران ← ویرایش کاربر ← «اضافه کردن پرو».</p></td></tr>
			</table>

			<h2>پرداخت کارت‌به‌کارت</h2>
			<p class="description">تا وقتی درگاه آنلاین وصل نشده، کاربر این شماره کارت را در میز کارش می‌بیند و رسیدش را همان‌جا می‌فرستد. رسیدها در «سودپز ← پرداخت‌ها» می‌آیند.</p>
			<table class="form-table" role="presentation">
				<tr><th>شماره کارت</th><td><input type="text" name="card_number" value="<?php echo esc_attr( $s['card_number'] ); ?>" style="width:220px;direction:ltr" placeholder="۱۶ رقم، بدون خط فاصله"></td></tr>
				<tr><th>به نام</th><td><input type="text" name="card_name" value="<?php echo esc_attr( $s['card_name'] ); ?>" style="width:220px"></td></tr>
				<tr><th>بانک</th><td><input type="text" name="card_bank" value="<?php echo esc_attr( $s['card_bank'] ); ?>" style="width:220px" placeholder="مثلاً ملت"></td></tr>
				<tr><th>قیمت پرو سالانه</th><td><input type="text" name="price_year" value="<?php echo esc_attr( $s['price_year'] ); ?>" style="width:140px;direction:ltr"> تومان</td></tr>
				<tr><th>قیمت پرو ماهانه</th><td><input type="text" name="price_month" value="<?php echo esc_attr( $s['price_month'] ); ?>" style="width:140px;direction:ltr"> تومان</td></tr>
				<tr><th>قیمت پرو ویژه</th><td><input type="text" name="price_founder" value="<?php echo esc_attr( $s['price_founder'] ); ?>" style="width:140px;direction:ltr"> تومان</td></tr>
			</table>

			<h2>ایمیل‌های سایت</h2>
			<p class="description">ایمیل‌های سایت (بازیابی رمز، تأیید پرداخت) باید از یک آدرس روی دامنه‌ی خودت فرستاده شوند، وگرنه جیمیل آن‌ها را اسپم می‌کند. آدرسی را بنویس که واقعاً در سی‌پنل ساخته‌ای.</p>
			<table class="form-table" role="presentation">
				<tr><th>آدرس فرستنده</th><td><input type="email" name="mail_from" value="<?php echo esc_attr( $s['mail_from'] ); ?>" style="width:280px;direction:ltr" placeholder="no-reply@soodpaz.com">
				<p class="description">خالی بگذاری، وردپرس از آدرس سیستمی هاست استفاده می‌کند که به اسپم می‌خورد.</p></td></tr>
				<tr><th>نام فرستنده</th><td><input type="text" name="mail_name" value="<?php echo esc_attr( $s['mail_name'] ); ?>" style="width:200px"></td></tr>
			</table>

			<h2>ظرفیت پرو ویژه</h2>
			<p><label>تعداد واقعی جای خالی (از ۵۰): <input type="text" name="founders_left" value="<?php echo esc_attr( $s['founders_left'] ); ?>" style="width:80px;direction:ltr"></label>
			<br><small>خالی بگذاری، عددی روی سایت نشان داده نمی‌شود. فقط عدد واقعی بگذار.</small></p>

			<?php submit_button( 'ذخیره' ); ?>
		</form>
	</div>
	<?php
}

/* هر وقت قیمت‌ها تأیید یا عوض شد، کش صفحه‌ها پاک شود تا صفحه‌ی اول و ماشین‌حساب همان لحظه قیمت تازه را نشان دهند. */
add_action( 'update_option_sp_prices', 'sp_flush_all_caches' );
add_action( 'add_option_sp_prices', 'sp_flush_all_caches' );
add_action( 'update_option_sp_settings', 'sp_flush_all_caches' );
