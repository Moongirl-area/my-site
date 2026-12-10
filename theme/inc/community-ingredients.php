<?php
/**
 * پیشنهادهای اعضا برای افزودن مواد به کتابخانه‌ی عمومی ماشین‌حساب.
 * فقط مواد تأییدشده توسط مدیر وارد sp_ingredients() می‌شوند.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function sp_community_ingredient_requests() {
	$items = get_option( 'sp_community_ingredient_requests', array() );
	return is_array( $items ) ? $items : array();
}

function sp_community_ingredient_approved() {
	$items = get_option( 'sp_community_ingredients', array() );
	return is_array( $items ) ? $items : array();
}

function sp_community_ingredient_normalize( $value ) {
	$value = trim( wp_strip_all_tags( (string) $value ) );
	$value = str_replace( array( 'ي', 'ك', '‌', '‏' ), array( 'ی', 'ک', ' ', '' ), $value );
	$value = preg_replace( '/\s+/u', ' ', $value );
	return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );
}

/** نام یا نام مستعار تکراری را در مواد عمومی تشخیص می‌دهد. */
function sp_community_ingredient_exists( $name ) {
	$needle = sp_community_ingredient_normalize( $name );
	foreach ( sp_ingredients() as $ingredient ) {
		$names = array_merge( array( $ingredient['name'] ?? '' ), explode( ',', (string) ( $ingredient['alias'] ?? '' ) ) );
		foreach ( $names as $candidate ) {
			if ( $needle && $needle === sp_community_ingredient_normalize( $candidate ) ) {
				return true;
			}
		}
	}
	return false;
}

/** ارسال پیشنهاد از حساب عضو؛ nonce وردپرس و محدودیت تعداد درخواست سمت سرور اعمال می‌شود. */
add_action( 'rest_api_init', function () {
	register_rest_route( 'soodpaz/v1', '/ingredient-suggestions', array(
		'methods'             => 'POST',
		'permission_callback' => function () { return is_user_logged_in(); },
		'callback'            => function ( WP_REST_Request $request ) {
			$user_id = get_current_user_id();
			$name    = sanitize_text_field( (string) $request->get_param( 'name' ) );
			$group   = sanitize_key( (string) $request->get_param( 'group' ) );
			$unit    = sanitize_text_field( (string) $request->get_param( 'unit' ) );

			if ( function_exists( 'mb_strlen' ) ? mb_strlen( $name, 'UTF-8' ) > 60 : strlen( $name ) > 180 ) {
				return new WP_Error( 'ingredient_name_long', 'نام ماده باید حداکثر ۶۰ حرف باشد.', array( 'status' => 400 ) );
			}
			if ( ! preg_match( '/[\p{L}\p{N}]/u', $name ) ) {
				return new WP_Error( 'ingredient_name_invalid', 'اسم ماده را درست وارد کن.', array( 'status' => 400 ) );
			}
			if ( ! isset( sp_ing_groups()[ $group ] ) ) {
				return new WP_Error( 'ingredient_group_invalid', 'دسته‌بندی انتخاب‌شده معتبر نیست.', array( 'status' => 400 ) );
			}
			if ( ! isset( sp_units()[ $unit ] ) ) {
				return new WP_Error( 'ingredient_unit_invalid', 'واحد خرید انتخاب‌شده معتبر نیست.', array( 'status' => 400 ) );
			}
			if ( sp_community_ingredient_exists( $name ) ) {
				return new WP_Error( 'ingredient_exists', 'این ماده از قبل در کتابخانه‌ی عمومی وجود دارد.', array( 'status' => 409 ) );
			}

			$rate_key = 'sp_ing_suggest_' . $user_id;
			$sent     = (int) get_transient( $rate_key );
			if ( $sent >= 5 ) {
				return new WP_Error( 'ingredient_rate_limit', 'در هر ۲۴ ساعت حداکثر ۵ پیشنهاد می‌تونی ثبت کنی.', array( 'status' => 429 ) );
			}

			$requests = sp_community_ingredient_requests();
			$needle   = sp_community_ingredient_normalize( $name );
			foreach ( $requests as $existing ) {
				if ( isset( $existing['name'] ) && $needle === sp_community_ingredient_normalize( $existing['name'] ) ) {
					return new WP_Error( 'ingredient_pending', 'این ماده قبلاً پیشنهاد شده و منتظر بررسی مدیر است.', array( 'status' => 409 ) );
				}
			}

			$request_id = str_replace( '-', '', wp_generate_uuid4() );
			$requests[ $request_id ] = array(
				'name'       => $name,
				'group'      => $group,
				'unit'       => $unit,
				'user_id'    => $user_id,
				'created_at' => current_time( 'mysql' ),
				'status'     => 'pending',
			);
			update_option( 'sp_community_ingredient_requests', $requests, false );
			set_transient( $rate_key, $sent + 1, DAY_IN_SECONDS );

			if ( function_exists( 'soodpaz_ua_log_event' ) ) {
				soodpaz_ua_log_event( $user_id, 'ingredient_suggested', array(
					'object_key'  => $request_id,
					'object_name' => $name,
					'page'        => 'calculator',
					'details'     => array( 'custom' => true ),
				) );
			}
			return new WP_REST_Response( array( 'ok' => true, 'message' => 'پیشنهادت برای بررسی مدیر فرستاده شد.' ), 201 );
		},
	) );
} );

/** درخواست‌های در انتظارِ حساب حذف‌شده پاک می‌شوند؛ ماده‌ی تأییدشده عمومی باقی می‌ماند. */
add_action( 'delete_user', function ( $user_id ) {
	$requests = sp_community_ingredient_requests();
	foreach ( $requests as $request_id => $item ) {
		if ( (int) ( $item['user_id'] ?? 0 ) === (int) $user_id ) {
			unset( $requests[ $request_id ] );
		}
	}
	update_option( 'sp_community_ingredient_requests', $requests, false );

	$approved = sp_community_ingredient_approved();
	$changed  = false;
	foreach ( $approved as $key => $item ) {
		if ( (int) ( $item['submitted_by'] ?? 0 ) === (int) $user_id ) {
			unset( $approved[ $key ]['submitted_by'] );
			$changed = true;
		}
	}
	if ( $changed ) {
		update_option( 'sp_community_ingredients', $approved, false );
	}
}, 10, 1 );

/** بررسی و تأیید یا رد پیشنهاد توسط مدیر سایت. */
add_action( 'admin_post_sp_community_ingredient_review', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'دسترسی غیرمجاز.' );
	}
	$request_id = isset( $_POST['request_id'] ) ? sanitize_key( wp_unslash( $_POST['request_id'] ) ) : '';
	$decision   = isset( $_POST['decision'] ) ? sanitize_key( wp_unslash( $_POST['decision'] ) ) : '';
	check_admin_referer( 'sp_community_ingredient_review_' . $request_id );

	$requests = sp_community_ingredient_requests();
	if ( ! isset( $requests[ $request_id ] ) || 'pending' !== ( $requests[ $request_id ]['status'] ?? '' ) ) {
		wp_safe_redirect( add_query_arg( array( 'page' => 'sp-community-ingredients', 'reviewed' => 'missing' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	$item = $requests[ $request_id ];
	$result = 'rejected';
	if ( 'approve' === $decision ) {
		if ( sp_community_ingredient_exists( $item['name'] ) ) {
			$result = 'duplicate';
		} else {
			$approved = sp_community_ingredient_approved();
			$key      = 'community_' . substr( md5( $request_id ), 0, 12 );
			$approved[ $key ] = array(
				'name'       => sanitize_text_field( $item['name'] ),
				'group'      => sanitize_key( $item['group'] ),
				'unit'       => sanitize_text_field( $item['unit'] ),
				'd'          => 0,
				'each'       => 0,
				'alias'      => '',
				'submitted_by' => (int) $item['user_id'],
				'approved_at'  => current_time( 'mysql' ),
			);
			update_option( 'sp_community_ingredients', $approved, false );
			$result = 'approved';
			if ( function_exists( 'soodpaz_ua_log_event' ) ) {
				soodpaz_ua_log_event( (int) $item['user_id'], 'ingredient_suggestion_approved', array( 'object_key' => $key, 'object_name' => $item['name'], 'page' => 'calculator' ) );
			}
		}
	}
	unset( $requests[ $request_id ] );
	update_option( 'sp_community_ingredient_requests', $requests, false );

	if ( function_exists( 'sp_flush_all_caches' ) ) {
		sp_flush_all_caches();
	}
	wp_safe_redirect( add_query_arg( array( 'page' => 'sp-community-ingredients', 'reviewed' => $result ), admin_url( 'admin.php' ) ) );
	exit;
} );

/** صفحه‌ی مدیریت پیشنهادها زیر منوی اصلی سودپز. */
function sp_community_ingredient_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'دسترسی غیرمجاز.' );
	}
	$requests = sp_community_ingredient_requests();
	$approved = sp_community_ingredient_approved();
	$groups   = sp_ing_groups();
	$prices   = function_exists( 'sp_price_info' ) ? sp_price_info() : array();
	?>
	<div class="wrap" dir="rtl">
		<h1>پیشنهاد مواد غذایی کاربران</h1>
		<?php
		$messages = array(
			'approved'  => 'ماده تأیید شد و به کتابخانه عمومی اضافه شد. حالا می‌تونی قیمت مرجعش رو در «سودپز ← قیمت مواد و تنظیمات» ثبت کنی.',
			'rejected'  => 'پیشنهاد رد شد.',
			'duplicate' => 'این ماده از قبل در کتابخانه عمومی بود؛ پیشنهاد تکراری اضافه نشد.',
			'missing'   => 'این پیشنهاد قبلاً بررسی شده یا وجود ندارد.',
		);
		$reviewed = isset( $_GET['reviewed'] ) ? sanitize_key( $_GET['reviewed'] ) : '';
		if ( isset( $messages[ $reviewed ] ) ) {
			echo '<div class="notice notice-' . ( 'approved' === $reviewed ? 'success' : 'info' ) . '"><p>' . esc_html( $messages[ $reviewed ] ) . '</p></div>';
		}
		?>
		<p>پیشنهادها تا زمان تأیید مدیر فقط در همین صفحه دیده می‌شوند و در ماشین‌حساب کاربران نمایش داده نمی‌شوند. بعد از تأیید، ماده در کتابخانه عمومی و جدول قیمت‌ها قرار می‌گیرد.</p>
		<p><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=soodpaz' ) ); ?>">رفتن به قیمت مواد و ثبت قیمت مرجع</a></p>
		<h2>در انتظار بررسی (<?php echo esc_html( number_format_i18n( count( $requests ) ) ); ?>)</h2>
		<?php if ( $requests ) : ?>
			<table class="widefat striped" style="max-width:1100px">
				<thead><tr><th>نام ماده</th><th>دسته‌بندی</th><th>واحد خرید</th><th>پیشنهاددهنده</th><th>تاریخ</th><th>تصمیم</th></tr></thead>
				<tbody>
				<?php foreach ( $requests as $id => $item ) :
					$user = get_userdata( (int) ( $item['user_id'] ?? 0 ) );
					?>
					<tr>
						<td><b><?php echo esc_html( $item['name'] ?? '' ); ?></b></td>
						<td><?php echo esc_html( $groups[ $item['group'] ] ?? ( $item['group'] ?? '—' ) ); ?></td>
						<td><?php echo esc_html( $item['unit'] ?? '—' ); ?></td>
						<td><?php echo esc_html( $user ? $user->display_name . ' · ' . $user->user_email : 'حساب حذف‌شده' ); ?></td>
						<td><?php echo esc_html( $item['created_at'] ?? '—' ); ?></td>
						<td>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-flex;gap:6px;align-items:center">
								<input type="hidden" name="action" value="sp_community_ingredient_review">
								<input type="hidden" name="request_id" value="<?php echo esc_attr( $id ); ?>">
								<?php wp_nonce_field( 'sp_community_ingredient_review_' . $id ); ?>
								<button class="button button-primary" name="decision" value="approve">تأیید و انتشار</button>
								<button class="button" name="decision" value="reject" onclick="return confirm('این پیشنهاد رد شود؟')">رد پیشنهاد</button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php else : ?>
			<p><i>فعلاً پیشنهادی برای بررسی وجود ندارد.</i></p>
		<?php endif; ?>

		<h2 style="margin-top:28px">مواد اضافه‌شده به کتابخانه عمومی (<?php echo esc_html( number_format_i18n( count( $approved ) ) ); ?>)</h2>
		<?php if ( $approved ) : ?>
			<table class="widefat striped" style="max-width:900px">
				<thead><tr><th>نام ماده</th><th>دسته‌بندی</th><th>واحد خرید</th><th>قیمت مرجع</th><th>تأیید در</th></tr></thead>
				<tbody>
				<?php foreach ( $approved as $key => $item ) : ?>
					<tr>
						<td><?php echo esc_html( $item['name'] ?? '' ); ?></td>
						<td><?php echo esc_html( $groups[ $item['group'] ] ?? ( $item['group'] ?? '—' ) ); ?></td>
						<td><?php echo esc_html( $item['unit'] ?? '—' ); ?></td>
						<td><?php echo ! empty( $prices[ $key ]['p'] ) ? esc_html( sp_fa( $prices[ $key ]['p'] ) . ' تومان' ) : '<span style="color:#b45309">ثبت نشده</span>'; ?></td>
						<td><?php echo esc_html( $item['approved_at'] ?? '—' ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php else : ?>
			<p><i>هنوز ماده‌ای از پیشنهادهای کاربران تأیید نشده است.</i></p>
		<?php endif; ?>
	</div>
	<?php
}

add_action( 'admin_menu', function () {
	add_submenu_page( 'soodpaz-overview', 'پیشنهاد مواد کاربران', 'پیشنهاد مواد', 'manage_options', 'sp-community-ingredients', 'sp_community_ingredient_admin_page' );
}, 99 );
