<?php
/**
 * میز کار کاربر (داشبورد): دستورهای ذخیره‌شده، مقاله‌های نشان‌شده، سود و وضعیت اشتراک.
 * داده‌ها از همان حساب کاربری می‌آید (inc/account.php) و هیچ چیز تازه‌ای جمع نمی‌شود.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** آدرس میز کار. */
function sp_dash_url() {
	return sp_url( 'dashboard' );
}

/* کاربر واردشده به‌جای صفحه‌ی ورود/عضویت، میز کارش را ببیند. */
add_action( 'template_redirect', function () {
	if ( is_user_logged_in() && is_page( array( 'login', 'register' ) ) && ! isset( $_GET['redirect_to'] ) ) {
		wp_safe_redirect( sp_dash_url() );
		exit;
	}
	if ( ! is_user_logged_in() && is_page( 'dashboard' ) ) {
		wp_safe_redirect( add_query_arg( 'redirect_to', rawurlencode( sp_dash_url() ), sp_url( 'login' ) ) );
		exit;
	}
}, 5 );

/** دستورهای کاربر، تازه‌ترین اول. */
function sp_dash_recipes( $uid ) {
	$r = sp_user_store( $uid )['recipes'] ?? array();
	if ( ! is_array( $r ) ) {
		return array();
	}
	uasort( $r, function ( $a, $b ) { return ( $b['updated'] ?? 0 ) <=> ( $a['updated'] ?? 0 ); } );
	return $r;
}

/** حذف یک دستور از حساب صاحب آن، بدون دست‌زدن به منوی فروش. */
function sp_dash_remove_recipe( $uid, $id ) {
	$old = sp_user_store( $uid );
	if ( ! isset( $old['recipes'][ $id ] ) ) {
		return false;
	}
	$next = $old;
	$recipe = $old['recipes'][ $id ];
	unset( $next['recipes'][ $id ], $next['price_baselines'][ $id ], $next['recipe_reference'][ $id ], $next['recipe_personal'][ $id ] );
	foreach ( (array) ( $next['manual_offers'] ?? array() ) as $key => $offer ) {
		if ( (string) ( $offer['recipe'] ?? '' ) === (string) $id ) {
			unset( $next['manual_offers'][ $key ], $next['ignored_manual'][ $key ] );
		}
	}
	foreach ( (array) ( $next['last'] ?? array() ) as $key => $ref ) {
		if ( 'my:' . $id === $ref ) {
			unset( $next['last'][ $key ] );
		}
	}
	// تب قدیمی ماشین‌حساب نتواند با همگام‌سازی، دستور حذف‌شده را برگرداند.
	$deleted = (array) ( $next['deleted_recipes'] ?? array() );
	$deleted[ $id ] = time();
	$next['deleted_recipes'] = array_slice( $deleted, -1000, null, true );
	if ( ! update_user_meta( $uid, 'sp_calc_store', $next, $old ) ) {
		return false;
	}
	delete_user_meta( $uid, 'sp_free_recipe', $id );
	if ( function_exists( 'soodpaz_ua_log_event' ) ) {
		soodpaz_ua_log_event( $uid, 'recipe_deleted', array( 'object_key' => $id, 'object_name' => $recipe['name'] ?? 'دستور بدون نام', 'page' => 'dashboard' ) );
	}
	return true;
}

add_action( 'admin_post_sp_dash_remove_recipe', function () {
	if ( ! is_user_logged_in() || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		wp_die( 'ابتدا وارد حساب شو و از بخش دستورها دوباره امتحان کن.', '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'sp_dash_remove_recipe' );
	$id = is_string( $_POST['recipe_id'] ?? null ) ? wp_unslash( $_POST['recipe_id'] ) : '';
	$ok = preg_match( '/^[a-zA-Z0-9_-]{1,100}$/D', $id ) && sp_dash_remove_recipe( get_current_user_id(), $id );
	wp_safe_redirect( add_query_arg( 'recipe_removed', $ok ? '1' : '0', sp_dash_url() ) . '#recs' );
	exit;
} );

/** تصویر قیمت‌های مؤثر مواد؛ از اولین ذخیره پس از راه‌اندازی، نه تاریخچهٔ حدسی. */
function sp_dash_price_baselines( $uid, $store, $old_store ) {
	$baselines = array();
	if ( empty( $store['recipes'] ) ) {
		return $baselines;
	}
	list( , , $reference, $ingredients, $units ) = sp_v1_cost_context( $uid, $store );
	foreach ( $store['recipes'] as $id => $recipe ) {
		if ( ! is_array( $recipe ) ) {
			continue;
		}
		$previous = $old_store['price_baselines'][ $id ] ?? array();
		if ( $previous && ( $recipe['items'] ?? array() ) === ( $old_store['recipes'][ $id ]['items'] ?? array() ) && ( $store['ings'] ?? array() ) === ( $old_store['ings'] ?? array() ) ) {
			$baselines[ $id ] = $previous;
			continue;
		}
		$cost = sp_v1_radar_cost( $recipe, $store, $reference, $ingredients, $units );
		if ( 'incomplete' === $cost['state'] || count( $cost['materials'] ) > 80 ) {
			if ( $previous ) { $baselines[ $id ] = $previous; }
			continue;
		}
		$prices = array();
		foreach ( $cost['materials'] as $key => $line ) {
			$prices[ $key ] = array( 'p' => $line['price'], 'u' => $line['unit'] );
		}
		ksort( $prices );
		$old_prices = $previous['prices'] ?? array();
		$same_basis = array_keys( $prices ) === array_keys( $old_prices );
		if ( $same_basis ) {
			foreach ( $prices as $key => $line ) {
				if ( $line['u'] !== ( $old_prices[ $key ]['u'] ?? null ) ) {
					$same_basis = false;
					break;
				}
			}
		}
		$baselines[ $id ] = $same_basis ? $previous : array( 'prices' => $prices );
	}
	return $baselines;
}

/** اثر تغییر قیمت مواد، با مقدارهای یکسان و بر حسب یک واحد فروش. */
function sp_dash_price_delta( $current, $baseline ) {
	if ( 'incomplete' === $current['state'] || empty( $baseline['prices'] ) || count( $current['materials'] ) !== count( $baseline['prices'] ) ) {
		return null;
	}
	$rows = array();
	$delta = 0.0;
	foreach ( $current['materials'] as $key => $line ) {
		$was = $baseline['prices'][ $key ] ?? array();
		if ( empty( $was['p'] ) || $was['u'] !== $line['unit'] ) {
			return null;
		}
		$effect = ( $line['price'] - $was['p'] ) * ( $line['cost'] / $line['price'] ) / $current['n'];
		$delta += $effect;
		if ( round( $effect ) ) {
			$rows[] = array( 'name' => $line['name'], 'effect' => $effect );
		}
	}
	usort( $rows, function ( $a, $b ) { return abs( $b['effect'] ) <=> abs( $a['effect'] ); } );
	return array( 'delta' => round( $delta ), 'rows' => $rows );
}

/** جمع‌بندی عددی دستورها برای کارت‌ها و نمودار. */
function sp_dash_stats( $recipes, $uid = 0 ) {
	$uid = $uid ?: get_current_user_id();
	list( $plan, $store, $reference, $ingredients, $units ) = sp_v1_cost_context( $uid );
	$o = array( 'count' => 0, 'ready' => 0, 'priced' => 0, 'profit_batch' => 0, 'margin' => 0, 'target_margin' => 0, 'suggested_profit' => 0, 'saved' => 0, 'mat' => 0, 'wg' => 0, 'ot' => 0, 'pr' => 0, 'bars' => array(), 'costs' => array() );
	foreach ( $recipes as $id => $r ) {
		if ( ! is_array( $r ) ) continue;
		$o['count']++;
		$s = sp_v1_radar_cost( $r, $store, $reference, $ingredients, $units );
		$s['price_change'] = sp_dash_price_delta( $s, $store['price_baselines'][ $id ] ?? array() );
		$o['costs'][ $id ] = $s;
		if ( 'incomplete' === $s['state'] ) continue;
		$n = $s['n'];
		$o['priced']++;
		$o['target_margin'] += $s['target'];
		$o['suggested_profit'] += ( $s['recommended'] - $s['cost'] ) * $n;
		if ( $s['sale'] <= 0 ) continue;
		$profit = ( $s['sale'] - $s['cost'] ) * $n;
		$o['ready']++;
		$o['profit_batch'] += $profit;
		$o['margin'] += $s['margin'];
		$o['mat'] += $s['mat'];
		$o['wg'] += $s['wage'];
		$o['ot'] += $s['other'];
		$o['pr'] += $profit;
		$o['saved'] += max( 0, $s['recommended'] - $s['sale'] ) * $n;
		$o['bars'][] = array( 'name' => (string) ( $r['name'] ?? 'بدون اسم' ), 'profit' => $profit, 'food' => ( $r['kitchen'] ?? 'sweet' ) === 'food', 'id' => (string) $id );
	}
	if ( $o['ready'] ) $o['margin'] /= $o['ready'];
	if ( $o['priced'] ) $o['target_margin'] /= $o['priced'];
	usort( $o['bars'], function ( $a, $b ) { return $b['profit'] <=> $a['profit']; } );
	$o['bars'] = array_slice( $o['bars'], 0, 5 );
	return $o;
}

/** وضعیت اشتراک: برچسب، روز باقی‌مانده و درصد پیشرفت. */
function sp_dash_plan( $uid ) {
	$plan = sp_user_plan( $uid );
	$d    = array( 'plan' => $plan, 'days' => 0, 'total' => 0, 'label' => sp_plan_label( $uid ) );
	if ( 'trial' === $plan ) {
		$d['total'] = sp_trial_days();
		$d['days']  = max( 0, (int) ceil( ( sp_trial_start( $uid ) + $d['total'] * DAY_IN_SECONDS - time() ) / DAY_IN_SECONDS ) );
	} elseif ( 'pro' === $plan ) {
		$until = (int) get_user_meta( $uid, 'sp_pro_until', true );
		if ( $until ) {
			$d['days']  = max( 0, (int) ceil( ( $until - time() ) / DAY_IN_SECONDS ) );
			$d['total'] = 365;
			$d['until'] = function_exists( 'sp_jdate' ) ? sp_jdate( gmdate( 'Y-m-d', $until ) ) : '';
		}
	}
	return $d;
}

/* ---------- مقاله‌های نشان‌شده ---------- */
function sp_saved_posts( $uid ) {
	$ids = get_user_meta( $uid, 'sp_saved_posts', true );
	return is_array( $ids ) ? array_values( array_filter( array_map( 'intval', $ids ) ) ) : array();
}

add_action( 'rest_api_init', function () {
	register_rest_route( 'soodpaz/v1', '/bookmark', array(
		'methods'             => 'POST',
		'permission_callback' => function () { return is_user_logged_in(); },
		'callback'            => function ( WP_REST_Request $r ) {
			$uid = get_current_user_id();
			$id  = (int) $r->get_param( 'id' );
			$on  = (bool) $r->get_param( 'on' );
			if ( ! $id || 'publish' !== get_post_status( $id ) ) {
				return new WP_Error( 'bad_post', 'مطلب پیدا نشد.', array( 'status' => 404 ) );
			}
			$ids = sp_saved_posts( $uid );
			$ids = array_values( array_diff( $ids, array( $id ) ) );
			if ( $on ) {
				array_unshift( $ids, $id );
			}
			update_user_meta( $uid, 'sp_saved_posts', array_slice( $ids, 0, 200 ) );
			if ( function_exists( 'soodpaz_ua_log_event' ) ) {
				soodpaz_ua_log_event( $uid, $on ? 'bookmark_added' : 'bookmark_removed', array( 'object_key' => $id, 'object_name' => get_the_title( $id ), 'page' => 'blog' ) );
			}
			return array( 'ok' => true, 'on' => $on, 'count' => count( $ids ) );
		},
	) );
} );

/** دکمه‌ی «ذخیره برای بعد» روی مطلب‌های مجله. */
function sp_bookmark_btn( $post_id ) {
	$in  = is_user_logged_in();
	$on  = $in && in_array( (int) $post_id, sp_saved_posts( get_current_user_id() ), true );
	$cls = 'sp-bm' . ( $on ? ' is-on' : '' );
	printf(
		'<button type="button" class="%s" data-bm="%d" aria-pressed="%s"><span class="sp-bm__i">%s</span><span class="sp-bm__t">%s</span></button>',
		esc_attr( $cls ),
		(int) $post_id,
		$on ? 'true' : 'false',
		sp_icon( 'save', 17 ), // phpcs:ignore WordPress.Security.EscapeOutput
		esc_html( $on ? 'ذخیره شد' : 'ذخیره برای بعد' )
	);
}

/* اسکریپت کوچک دکمه‌ی ذخیره + آدرس‌ها */
add_action( 'wp_enqueue_scripts', function () {
	if ( ! is_singular( 'post' ) && ! is_page( 'dashboard' ) ) {
		return;
	}
	$path = SP_DIR . '/assets/js/account.js';
	wp_enqueue_script( 'sp-account', SP_URI . '/assets/js/account.js', array(), file_exists( $path ) ? filemtime( $path ) : null, true );
	wp_localize_script( 'sp-account', 'SP_ACC', array(
		'in'    => is_user_logged_in(),
		'rest'  => esc_url_raw( rest_url( 'soodpaz/v1/bookmark' ) ),
		'nonce' => wp_create_nonce( 'wp_rest' ),
		'login' => add_query_arg( 'redirect_to', rawurlencode( is_singular() ? get_permalink() : sp_dash_url() ), sp_url( 'login' ) ),
	) );
}, 20 );

add_action( 'wp_enqueue_scripts', function () {
	if ( ! is_page( 'dashboard' ) ) { return; }
	$css = '/assets/css/recipe-cards.css';
	wp_enqueue_style( 'sp-recipe-cards', SP_URI . $css, array( 'sp-main' ), filemtime( SP_DIR . $css ) );
	$js = '/assets/js/recipe-cards.js';
	wp_enqueue_script( 'sp-recipe-cards', SP_URI . $js, array(), filemtime( SP_DIR . $js ), true );
}, 30 );
