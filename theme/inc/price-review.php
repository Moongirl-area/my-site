<?php
/** Explicit adoption of market reference prices by saved recipe. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Capture a rollout reference for legacy recipes without a trustworthy saved rate. */
function sp_review_cutover() {
	$snapshot = get_option( 'sp_review_cutover_v1', false );
	if ( false === $snapshot ) {
		$snapshot = sp_current_prices();
		if ( ! add_option( 'sp_review_cutover_v1', $snapshot, '', false ) ) {
			$snapshot = get_option( 'sp_review_cutover_v1', $snapshot );
		}
	}
	return (array) $snapshot;
}
add_action( 'init', 'sp_review_cutover', 9 );

/** Server-owned rates. Existing recipes retain their saved reference even across plan changes. */
function sp_review_rate_map( $recipes, $old, $reference, $ingredients, $cutover ) {
	$out = array();
	foreach ( $recipes as $id => $r ) {
		if ( ! is_array( $r ) ) { continue; }
		$is_old = isset( $old['recipes'][ $id ] );
		foreach ( (array) ( $r['items'] ?? array() ) as $it ) {
			$k = $it['k'] ?? null;
			if ( ! is_string( $k ) || ! isset( $ingredients[ $k ]['unit'] ) ) { continue; }
			$u = $ingredients[ $k ]['unit'];
			$stored = $old['recipe_reference'][ $id ][ $k ] ?? null;
			if ( is_array( $stored ) && $u === ( $stored['u'] ?? null ) ) {
				$out[ $id ][ $k ] = $stored;
				continue;
			}
			$legacy = $old['price_baselines'][ $id ]['prices'][ $k ] ?? null;
			// A new ingredient added to an existing recipe starts at today's effective reference.
			$had = false;
			if ( $is_old ) {
				foreach ( (array) ( $old['recipes'][ $id ]['items'] ?? array() ) as $before ) {
					if ( $k === ( $before['k'] ?? null ) ) { $had = true; break; }
				}
			}
			$price = $had ? ( $cutover[ $k ] ?? 0 ) : ( $reference[ $k ] ?? 0 );
			if ( $had && ! $stored && is_array( $legacy ) && $u === ( $legacy['u'] ?? null ) ) {
				$price = $legacy['p'] ?? $price;
			} elseif ( $had && $stored ) {
				// Don't reinterpret a saved amount if the catalog's purchase unit changes.
				$price = 0;
			}
			$out[ $id ][ $k ] = array( 'p' => sp_v1_num( $price ), 'u' => $u );
		}
	}
	return $out;
}

function sp_review_dashboard_data( $uid, $store = null ) {
	$store = $store ?? sp_user_store( $uid );
	list( $plan, $store, , $ingredients, $units ) = sp_v1_cost_context( $uid, $store );
	$market = sp_current_prices();
	$out = array( 'groups' => array(), 'by_recipe' => array(), 'personal' => false, 'locked' => false );
	$editable = 'free' === $plan ? sp_free_setup( $uid ) : null;
	foreach ( (array) ( $store['recipes'] ?? array() ) as $id => $r ) {
		if ( ! is_array( $r ) ) { continue; }
		$qtys = array();
		foreach ( (array) ( $r['items'] ?? array() ) as $it ) {
			$k = $it['k'] ?? null;
			$q = sp_v1_num( $it['q'] ?? 0 );
			if ( ! is_string( $k ) || ! $q || empty( $market[ $k ] ) || ! isset( $ingredients[ $k ] ) ) { continue; }
			$b = sp_v1_buy( $ingredients[ $k ], $q, (string) ( $it['u'] ?? '' ), $units );
			if ( null === $b || $b <= 0 ) { continue; }
			$qtys[ $k ] = ( $qtys[ $k ] ?? 0 ) + $b;
		}
		foreach ( $qtys as $k => $buy_qty ) {
			$line = $store['recipe_reference'][ $id ][ $k ];
			$theirs = sp_v1_num( $market[ $k ] );
			$mine = sp_v1_num( $line['p'] );
			if ( $theirs <= 0 || abs( $mine - $theirs ) < 0.000001 ||
				( isset( $line['skip'] ) && abs( $line['skip'] - $theirs ) < 0.000001 ) ) { continue; }
			if ( array_key_exists( $k, (array) ( $store['prices'] ?? array() ) ) ) {
				$out['personal'] = true;
				continue;
			}
			if ( null !== $editable && (string) $id !== (string) $editable ) {
				$out['locked'] = true;
				continue;
			}
			if ( ! isset( $out['groups'][ $k ] ) ) {
				$out['groups'][ $k ] = array( 'id' => $k, 'name' => $ingredients[ $k ]['name'] ?? $k, 'unit' => $line['u'],
					'price' => $theirs, 'up' => false, 'rows' => array() );
			}
			$out['groups'][ $k ]['up'] = $out['groups'][ $k ]['up'] || ( $mine > 0 && $theirs > $mine );
			$d = $mine > 0 ? ( $theirs - $mine ) * $buy_qty / ( sp_v1_num( $r['yq'] ?? 0 ) ?: 1 ) : null;
			$out['groups'][ $k ]['rows'][ $id ] = array( 'name' => ( $r['name'] ?? '' ) ?: 'دستور بدون نام',
				'unit' => ( $r['yu'] ?? '' ) ?: 'واحد', 'old' => $mine, 'delta' => $d );
			$out['by_recipe'][ $id ] = ( $out['by_recipe'][ $id ] ?? 0 ) + 1;
		}
	}
	uasort( $out['groups'], function ( $a, $b ) {
		return ( $b['up'] <=> $a['up'] ) ?: ( count( $b['rows'] ) <=> count( $a['rows'] ) ) ?: strcmp( $a['name'], $b['name'] );
	} );
	return $out;
}

/** Only update the stored rates for currently eligible, explicitly selected recipes. */
function sp_review_apply( $uid, $old, $group, $ids, $ignore ) {
	$next = $old;
	$count = 0;
	foreach ( array_unique( $ids ) as $id ) {
		$k = $group['id'];
		if ( ! isset( $group['rows'][ $id ], $old['recipes'][ $id ] ) ) { continue; }
		$line = array( 'p' => $ignore ? $group['rows'][ $id ]['old'] : $group['price'], 'u' => $group['unit'] );
		if ( $ignore ) { $line['skip'] = $group['price']; }
		$next['recipe_reference'][ $id ][ $k ] = $line;
		$count++;
	}
	if ( ! $count ) { return 0; }
	return update_user_meta( $uid, 'sp_calc_store', $next, $old ) ? $count : -1;
}

function sp_review_nonce_action( $group ) {
	return 'sp_price_review_' . hash( 'sha256', wp_json_encode( $group ) );
}

add_action( 'admin_post_sp_price_review', function () {
	if ( ! is_user_logged_in() || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		wp_die( 'اول وارد حساب شو.', '', array( 'response' => 403 ) );
	}
	$uid = get_current_user_id();
	$old = sp_user_store( $uid );
	$key = is_string( $_POST['ingredient'] ?? null ) ? wp_unslash( $_POST['ingredient'] ) : '';
	$mode = is_string( $_POST['mode'] ?? null ) ? wp_unslash( $_POST['mode'] ) : '';
	$nonce = is_string( $_POST['_wpnonce'] ?? null ) ? wp_unslash( $_POST['_wpnonce'] ) : '';
	$group = sp_review_dashboard_data( $uid, $old )['groups'][ $key ] ?? null;
	$result = 'stale';
	$count = 0;
	if ( $group && in_array( $mode, array( 'apply_all', 'apply_selected', 'ignore_all' ), true ) && wp_verify_nonce( $nonce, sp_review_nonce_action( $group ) ) ) {
		$ids = array_keys( $group['rows'] );
		if ( 'apply_selected' === $mode ) {
			$posted = is_array( $_POST['recipes'] ?? null ) ? wp_unslash( $_POST['recipes'] ) : array();
			$ids = array_intersect( $ids, array_filter( $posted, 'is_string' ) );
		}
		$count = sp_review_apply( $uid, $old, $group, $ids, 'ignore_all' === $mode );
		$result = $count < 0 ? 'stale' : ( $count === 0 ? 'empty' : ( 'ignore_all' === $mode ? 'ignored' : 'applied' ) );
	}
	wp_safe_redirect( add_query_arg( array( 'price_review' => $result, 'recipe_count' => max( 0, $count ) ), sp_dash_url() ) . '#price-changes', 303 );
	exit;
} );

function sp_review_panel( $data ) {
	$result = is_string( $_GET['price_review'] ?? null ) ? wp_unslash( $_GET['price_review'] ) : '';
	$count = is_scalar( $_GET['recipe_count'] ?? null ) ? max( 0, (int) $_GET['recipe_count'] ) : 0;
	$messages = array( 'applied' => 'هزینهٔ ' . sp_fa( $count ) . ' دستور به‌روز شد. قیمت فروش ثبت‌شده تغییر نکرد.',
		'ignored' => 'این پیشنهاد کنار گذاشته شد. قیمت تازهٔ بعدی باز بهت نمایش داده می‌شه.',
		'empty' => 'برای اعمال، دست‌کم یک دستور رو انتخاب کن.',
		'stale' => 'قیمت مرجع یا دستورها عوض شده‌ن. پیشنهاد تازه رو دوباره بررسی کن.' );
	?>
	<section class="sp-price-review" aria-labelledby="sp-price-review-title">
		<header class="sp-price-review__intro">
			<span>میز کار · قیمت مواد اولیه</span>
			<h2 id="sp-price-review-title">تغییر قیمت مواد</h2>
			<p>سودپز فرق قیمت مرجع و قیمت فعلی دستورات رو نشون می‌ده. فقط با تأیید تو، هزینه و قیمت فروش پیشنهادی همون دستورها دوباره حساب می‌شن. قیمت فروش ثبت‌شده و منوی فروش دست نمی‌خورن.</p>
		</header>
		<?php if ( isset( $messages[ $result ] ) ) : ?><p class="sp-price-review__notice" role="status"><?php echo esc_html( $messages[ $result ] ); ?></p><?php endif; ?>
		<?php if ( ! $data['groups'] ) : ?><p class="sp-price-review__notice">فعلاً پیشنهاد تازه‌ای برای دستورهای قابل‌ویرایش نیست.</p><?php endif; ?>
		<?php if ( $data['personal'] ) : ?><p class="sp-price-review__hint">موادِ دارای قیمت خرید شخصی در این فهرست نیستن؛ قیمت خودت اولویت داره.</p><?php endif; ?>
		<?php if ( $data['locked'] ) : ?><p class="sp-price-review__hint">قیمت دستورهای فقط‌خواندنیِ پلن رایگان تغییر نمی‌کنه.</p><?php endif; ?>
		<?php foreach ( $data['groups'] as $g ) : ?>
			<?php
				$old = array_unique( array_column( $g['rows'], 'old' ), SORT_REGULAR );
				$first = reset( $old );
				$direction = count( $old ) === 1 ? ( $first <= 0 ? 'قیمت جدید' : ( $g['price'] > $first ? 'افزایش قیمت' : 'کاهش قیمت' ) ) : 'قیمت‌های ذخیره‌شده متفاوت‌ان';
			?>
			<article class="sp-price-review__card">
				<div class="sp-price-review__head"><h3><?php echo esc_html( $g['name'] ); ?></h3>
					<span class="<?php echo $g['up'] ? 'is-up' : ''; ?>"><?php echo esc_html( $direction ); ?></span></div>
				<p><strong><?php echo esc_html( sp_v1_money( $g['price'] ) ); ?> تومان</strong> قیمت مرجع هر <?php echo esc_html( $g['unit'] ); ?> · <?php echo esc_html( sp_fa( count( $g['rows'] ) ) ); ?> دستور
					<?php if ( count( $old ) === 1 && $first > 0 ) : ?><small>قیمت فعلی: <?php echo esc_html( sp_v1_money( $first ) ); ?> تومان</small><?php endif; ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="sp_price_review">
					<input type="hidden" name="ingredient" value="<?php echo esc_attr( $g['id'] ); ?>">
					<?php wp_nonce_field( sp_review_nonce_action( $g ), '_wpnonce', false ); ?>
					<details>
						<summary>انتخاب دستورها و دیدن اثر روی هزینه</summary>
						<?php foreach ( $g['rows'] as $id => $r ) : ?>
							<label><input type="checkbox" name="recipes[]" value="<?php echo esc_attr( $id ); ?>"><span><b><?php echo esc_html( $r['name'] ); ?></b>
								<small><?php echo $r['old'] > 0 ? esc_html( 'نرخ فعلی: ' . sp_v1_money( $r['old'] ) . ' تومان' ) : 'قیمت قبلی ثبت نشده'; ?>
								<?php if ( null !== $r['delta'] ) : ?>
									· <?php echo esc_html( $r['delta'] < 0 ? 'کاهش هزینه: ' : 'افزایش هزینه: ' ); ?><?php echo esc_html( sp_v1_money( abs( $r['delta'] ) ) . ' تومان برای هر ' . $r['unit'] ); ?>
								<?php endif; ?></small></span></label>
						<?php endforeach; ?>
						<button class="sp-btn sp-btn--paper sp-btn--sm" type="submit" name="mode" value="apply_selected">اعمال روی دستورهای انتخابی</button>
					</details>
					<div class="sp-price-review__actions">
						<button class="sp-btn sp-btn--primary sp-btn--sm" type="submit" name="mode" value="apply_all">اعمال روی همهٔ <?php echo esc_html( sp_fa( count( $g['rows'] ) ) ); ?> دستور</button>
						<button class="sp-btn sp-btn--paper sp-btn--sm" type="submit" name="mode" value="ignore_all">این پیشنهاد رو اعمال نکن</button>
					</div>
				</form>
			</article>
		<?php endforeach; ?>
	</section>
	<?php
}
