<?php
/** Explicit adoption of market reference prices by saved recipe. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Leases bind full-snapshot saves to this account's actual persisted store. */
function sp_review_store_version( array $store ) {
	return hash( 'sha256', serialize( $store ) );
}

function sp_review_check_store_version( $body, array $old ) {
	if ( ! is_array( $body ) || 'per_recipe' !== ( $body['price_mode'] ?? '' ) || ! is_string( $body['store_version'] ?? null ) ) {
		return new WP_Error( 'price_editor_refresh', 'نسخهٔ ماشین‌حساب قدیمی است؛ صفحه را تازه کن.', array( 'status' => 409 ) );
	}
	if ( ! hash_equals( sp_review_store_version( $old ), $body['store_version'] ) ) {
		return new WP_Error( 'recipe_store_conflict', 'دستورها در جای دیگری تغییر کرده‌اند؛ این تب را نبند و نسخهٔ حساب را بررسی کن.', array( 'status' => 409 ) );
	}
	foreach ( array( 'recipes', 'prices', 'ings', 'prefs', 'last', 'price_edits', 'recipe_copies' ) as $key ) {
		if ( ! isset( $body[ $key ] ) || ! is_array( $body[ $key ] ) ) {
			return new WP_Error( 'recipe_store_invalid', 'درخواست ذخیره کامل نیست.', array( 'status' => 409 ) );
		}
	}
	return true;
}

/** Empty-store initialization needs an explicit lock: WP's empty previous
 * value is not a CAS condition. Re-read under the unique option lock.
 */
function sp_review_write_store( $uid, array $old, array $next ) {
	if ( $next === $old ) { return true; }
	if ( $old ) {
		if ( update_user_meta( $uid, 'sp_calc_store', wp_slash( $next ), $old ) ) { return true; }
		wp_cache_delete( $uid, 'user_meta' );
		return $next === sp_user_store( $uid );
	}
	$lock = 'sp_calc_init_lock_' . (int) $uid;
	if ( ! add_option( $lock, time(), '', false ) ) { return false; }
	try {
		wp_cache_delete( $uid, 'user_meta' );
		$current = sp_user_store( $uid );
		if ( $current !== $old ) { return $current === $next; }
		if ( metadata_exists( 'user', $uid, 'sp_calc_store' ) ) {
			if ( array() !== get_user_meta( $uid, 'sp_calc_store', true ) ) { return false; }
			$ok = update_user_meta( $uid, 'sp_calc_store', wp_slash( $next ) );
		} else {
			$ok = add_user_meta( $uid, 'sp_calc_store', wp_slash( $next ), true );
		}
		return $ok || $next === sp_user_store( $uid );
	} finally {
		delete_option( $lock );
	}
}

/** Copy only server-owned reference snapshots from an existing recipe in this account.
 * Arbitrary rates or a source ID in a different account are never accepted.
 */
function sp_review_copy_references( array $map, array $recipes, array $old_context, $copies ) {
	if ( ! is_array( $copies ) || count( $copies ) > 100 ) {
		return new WP_Error( 'recipe_copy_invalid', 'درخواست کپی معتبر نیست.', array( 'status' => 409 ) );
	}
	foreach ( $copies as $id => $source ) {
		if ( ! is_string( $source ) || ! isset( $old_context['recipes'][ $source ], $recipes[ $id ] )
			|| isset( $old_context['recipes'][ $id ] ) || (string) $id === $source ) {
			return new WP_Error( 'recipe_copy_invalid', 'دستور مبدأ کپی معتبر نیست؛ دوباره امتحان کن.', array( 'status' => 409 ) );
		}
		foreach ( $map[ $id ] ?? array() as $key => $line ) {
			$original = $old_context['recipe_reference'][ $source ][ $key ] ?? null;
			if ( is_array( $original ) && ( $original['u'] ?? null ) === $line['u'] ) {
				// Copy the pinned amount, not the source recipe's dismissed-offer flag.
				$map[ $id ][ $key ] = array( 'p' => $original['p'], 'u' => $original['u'] );
			}
		}
	}
	return $map;
}

/** Copy confirmed personal lines, including a historical approved-brand receipt.
 * The copy is not a new offer acceptance and must not emit a manual offer.
 */
function sp_review_copy_personal( array $old, array $copies ) {
	foreach ( $copies as $id => $source ) {
		if ( isset( $old['recipe_personal'][ $source ] ) && is_array( $old['recipe_personal'][ $source ] ) ) {
			$old['recipe_personal'][ $id ] = $old['recipe_personal'][ $source ];
		}
	}
	return $old;
}

function sp_review_retail_error( $id, $k, $message ) {
	return new WP_Error( 'retail_offer_changed', $message, array( 'status' => 409, 'recipe_id' => (string) $id, 'ingredient_key' => $k ) );
}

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

/** Price inputs are private per recipe; legacy account-wide purchase prices remain fallbacks. */
function sp_review_personal_line( $store, $id, $k, $unit ) {
	$line = $store['recipe_personal'][ $id ][ $k ] ?? null;
	return is_array( $line ) && ($line['u'] ?? null) === $unit ? $line : null;
}

function sp_review_ingredient( $k, $store, $ingredients ) {
	if ( 0 !== strpos( $k, 'c:' ) ) { return $ingredients[ $k ] ?? null; }
	$ing = $store['ings'][ substr( $k, 2 ) ] ?? null;
	if ( ! is_array( $ing ) ) { return null; }
	$ing['d'] = 0;
	$ing['each'] = 0;
	return $ing;
}

function sp_review_effective_price( $store, $id, $k, $ing, $reference ) {
	$local = sp_review_personal_line( $store, $id, $k, $ing['unit'] ?? '' );
	if ( $local && null !== $local['p'] ) { return sp_v1_num( $local['p'] ); }
	if ( 0 === strpos( $k, 'c:' ) ) { return sp_v1_num( $ing['p'] ?? 0 ); }
	$prices = (array) ( $store['prices'] ?? array() );
	if ( ! $local && array_key_exists( $k, $prices ) ) { return sp_v1_num( $prices[ $k ] ); }
	$saved = $store['recipe_reference'][ $id ][ $k ] ?? null;
	if ( is_array( $saved ) ) {
		return ( $saved['u'] ?? null ) === ( $ing['unit'] ?? null ) ? sp_v1_num( $saved['p'] ?? 0 ) : 0.0;
	}
	return sp_v1_num( $reference[ $k ] ?? 0 );
}

/** Merge explicit editor changes only. A stale tab's normal save cannot overwrite an accepted offer. */
function sp_review_store_personal( $uid, $keep, $old, $edits, $reference, $ingredients ) {
	$rates = array();
	$offers = (array) ( $old['manual_offers'] ?? array() );
	$editable = 'free' === sp_user_plan( $uid ) ? sp_free_setup( $uid ) : null;
	if ( null !== $editable && ( ! $editable || ! isset( $keep['recipes'][ $editable ] ) ) ) {
		foreach ( $keep['recipes'] as $candidate => $unused ) {
			if ( ! isset( $old['recipes'][ $candidate ] ) ) { $editable = (string) $candidate; break; }
		}
	}
	foreach ( $keep['recipes'] as $id => $r ) {
		if ( ! is_array( $r ) ) { continue; }
		foreach ( (array) ( $r['items'] ?? array() ) as $it ) {
			$k = $it['k'] ?? null;
			if ( ! is_string( $k ) ) { continue; }
			$ing = sp_review_ingredient( $k, $keep, $ingredients );
			if ( ! isset( $ing['unit'] ) ) { continue; }
			$old_line = $old['recipe_personal'][ $id ][ $k ] ?? null;
			// Preserve the original value/unit even if an ingredient's purchase unit later changes.
			if ( is_array( $old_line ) ) { $rates[ $id ][ $k ] = $old_line; }
			$edit = $edits[ $id ][ $k ] ?? null;
			if ( null !== $editable && (string) $id !== (string) $editable ) { continue; }
			if ( ! is_array( $edit ) ) { continue; }
			if ( ! array_key_exists( 'p', $edit ) || $ing['unit'] !== ( $edit['u'] ?? null ) ) {
				if ( array_key_exists( 'retail_choice', $edit ) ) { return sp_review_retail_error( $id, $k, 'واحد قیمت پیشنهادی معتبر نیست.' ); }
				continue;
			}
			$p = $edit['p'];
			if ( null !== $p && ( ! is_numeric( $p ) || ! is_finite( (float) $p ) || $p <= 0 || $p > 1e12 ) ) {
				if ( array_key_exists( 'retail_choice', $edit ) ) { return sp_review_retail_error( $id, $k, 'مبلغ قیمت پیشنهادی معتبر نیست.' ); }
				continue;
			}
			$p = null === $p ? null : (float) $p;
			$line = array( 'p' => $p, 'u' => $ing['unit'] );
			if ( array_key_exists( 'retail_choice', $edit ) ) {
				$line = function_exists( 'sp_retail_resolve_user_choice' ) ? sp_retail_resolve_user_choice( $k, $edit, $ing['unit'] ) : null;
				if ( ! $line ) {
					return sp_review_retail_error( $id, $k, 'قیمت پیشنهادی تغییر کرده؛ مبلغ قبلی را خودت تأیید کن یا به قیمت ذخیره‌شده برگرد.' );
				}
			}
			$rates[ $id ][ $k ] = $line;
			if ( null === $p || isset( $line['retail_choice'] ) || ! empty( $edit['quiet'] ) ) {
				if ( (string) ( $offers[ $k ]['recipe'] ?? '' ) === (string) $id ) { unset( $offers[ $k ] ); }
			} elseif ( $line !== $old_line && empty( $edit['quiet'] ) ) {
				$offers[ $k ] = $line + array( 'recipe' => (string) $id, 'version' => wp_generate_uuid4() );
			}
		}
	}
	foreach ( $offers as $k => $offer ) {
		$id = $offer['recipe'] ?? '';
		if ( ! isset( $rates[ $id ][ $k ] ) ) { unset( $offers[ $k ] ); }
	}
	$keep['recipe_personal'] = $rates;
	$keep['manual_offers'] = array_slice( $offers, -500, null, true );
	$keep['ignored_manual'] = array_intersect_key( (array) ( $old['ignored_manual'] ?? array() ), $keep['manual_offers'] );
	return $keep;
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
			if ( ! is_string( $k ) || ! $q ) { continue; }
			$ing = sp_review_ingredient( $k, $store, $ingredients );
			if ( ! $ing ) { continue; }
			$b = sp_v1_buy( $ing, $q, (string) ( $it['u'] ?? '' ), $units );
			if ( null === $b || $b <= 0 ) { continue; }
			$qtys[ $k ] = ( $qtys[ $k ] ?? 0 ) + $b;
		}
		foreach ( $qtys as $k => $buy_qty ) {
			$ing = sp_review_ingredient( $k, $store, $ingredients );
			$unit = $ing['unit'];
			$line = $store['recipe_reference'][ $id ][ $k ] ?? array();
			$local = sp_review_personal_line( $store, $id, $k, $unit );
			$has_personal = $local ? null !== $local['p'] : array_key_exists( $k, (array) ( $store['prices'] ?? array() ) );
			$mine = sp_review_effective_price( $store, $id, $k, $ing, $market );
			$manual = $store['manual_offers'][ $k ] ?? array();
			$manual_p = sp_v1_num( $manual['p'] ?? 0 );
			$market_p = sp_v1_num( $market[ $k ] ?? 0 );
			$has_ref_change = $market_p > 0 && abs( $mine - $market_p ) >= 0.000001;
			$has_manual_change = $manual_p > 0 && $unit === ( $manual['u'] ?? null )
				&& (string) $id !== (string) ( $manual['recipe'] ?? '' )
				&& ( $store['ignored_manual'][ $k ] ?? null ) !== ( $manual['version'] ?? null )
				&& abs( $mine - $manual_p ) >= 0.000001;
			if ( $has_ref_change && $has_personal ) { $out['personal'] = true; }
			if ( $has_ref_change && isset( $line['skip'] ) && abs( $line['skip'] - $market_p ) < 0.000001 ) { $has_ref_change = false; }
			if ( ! $has_manual_change && ( ! $has_ref_change || $has_personal ) ) { continue; }
			if ( null !== $editable && (string) $id !== (string) $editable ) {
				$out['locked'] = true;
				continue;
			}
			$sources = array();
			if ( $has_ref_change && ! $has_personal ) { $sources['reference'] = $market_p; }
			if ( $has_manual_change ) { $sources['personal'] = $manual_p; }
			foreach ( $sources as $source => $theirs ) {
				$group_id = 'personal' === $source ? 'personal:' . $k : $k;
				if ( ! isset( $out['groups'][ $group_id ] ) ) {
					$out['groups'][ $group_id ] = array( 'id' => $k, 'key' => $group_id, 'source' => $source, 'name' => $ing['name'] ?? $k, 'unit' => $unit,
						'price' => $theirs, 'up' => false, 'rows' => array() );
					if ( 'personal' === $source ) {
						$out['groups'][ $group_id ]['version'] = $manual['version'];
						$out['groups'][ $group_id ]['from'] = $store['recipes'][ $manual['recipe'] ]['name'] ?? '';
					}
				}
				$out['groups'][ $group_id ]['up'] = $out['groups'][ $group_id ]['up'] || ( $mine > 0 && $theirs > $mine );
				$d = $mine > 0 ? ( $theirs - $mine ) * $buy_qty / ( sp_v1_num( $r['yq'] ?? 0 ) ?: 1 ) : null;
				$out['groups'][ $group_id ]['rows'][ $id ] = array( 'name' => ( $r['name'] ?? '' ) ?: 'دستور بدون نام',
					'unit' => ( $r['yu'] ?? '' ) ?: 'واحد', 'old' => $mine, 'delta' => $d );
				$out['by_recipe'][ $id ] = ( $out['by_recipe'][ $id ] ?? 0 ) + 1;
			}
		}
	}
	// Keep the newest personal quote visible even with no other eligible recipes, but don't count it as pending.
	foreach ( (array) ( $store['manual_offers'] ?? array() ) as $k => $manual ) {
		$key = 'personal:' . $k;
		if ( isset( $out['groups'][ $key ] ) || empty( $manual['p'] ) ||
			( $store['ignored_manual'][ $k ] ?? null ) === ( $manual['version'] ?? null ) ) { continue; }
		$ing = sp_review_ingredient( $k, $store, $ingredients );
		$origin = $store['recipes'][ $manual['recipe'] ] ?? null;
		if ( ! $origin || ( $ing['unit'] ?? null ) !== $manual['u'] ) { continue; }
		$out['groups'][ $key ] = array( 'id' => $k, 'key' => $key, 'source' => 'personal', 'name' => $ing['name'] ?? $k,
			'unit' => $manual['u'], 'price' => $manual['p'], 'up' => false, 'rows' => array(),
			'version' => $manual['version'], 'from' => $origin['name'] ?? '' );
	}
	$out['pending'] = count( array_filter( $out['groups'], function ( $g ) { return ! empty( $g['rows'] ); } ) );
	uasort( $out['groups'], function ( $a, $b ) {
		return ( (bool) $b['rows'] <=> (bool) $a['rows'] ) ?: ( $b['up'] <=> $a['up'] ) ?: ( count( $b['rows'] ) <=> count( $a['rows'] ) ) ?: strcmp( $a['name'], $b['name'] );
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
		if ( 'personal' === ( $group['source'] ?? 'reference' ) ) {
			if ( $ignore ) { $next['ignored_manual'][ $k ] = $group['version']; }
			else { $next['recipe_personal'][ $id ][ $k ] = array( 'p' => $group['price'], 'u' => $group['unit'] ); }
		} else {
			$line = array( 'p' => $ignore ? $group['rows'][ $id ]['old'] : $group['price'], 'u' => $group['unit'] );
			if ( $ignore ) { $line['skip'] = $group['price']; }
			$next['recipe_reference'][ $id ][ $k ] = $line;
		}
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
	wp_safe_redirect( add_query_arg( array( 'price_review' => $result, 'recipe_count' => max( 0, $count ), 'price_source' => sp_review_filter( $_POST['price_source'] ?? '' ) ), sp_dash_url() ) . '#price-changes', 303 );
	exit;
} );

function sp_review_filter( $raw ) {
	return is_string( $raw ) && in_array( $raw, array( 'personal', 'reference' ), true ) ? $raw : 'all';
}

function sp_review_panel( $data ) {
	$filter = sp_review_filter( $_GET['price_source'] ?? '' );
	$filtered = array_filter( $data['groups'], function ( $g ) use ( $filter ) { return 'all' === $filter || $filter === $g['source']; } );
	$counts = array_count_values( array_column( $data['groups'], 'source' ) );
	$result = is_string( $_GET['price_review'] ?? null ) ? wp_unslash( $_GET['price_review'] ) : '';
	$count = is_scalar( $_GET['recipe_count'] ?? null ) ? max( 0, (int) $_GET['recipe_count'] ) : 0;
	$messages = array( 'applied' => 'هزینهٔ ' . sp_fa( $count ) . ' دستور به‌روز شد. قیمت فروش خودت تغییر نکرد.',
		'ignored' => 'این پیشنهاد کنار گذاشته شد. قیمت تازهٔ بعدی باز بهت نمایش داده می‌شه.',
		'empty' => 'برای اعمال، دست‌کم یک دستور رو انتخاب کن.',
		'stale' => 'قیمت مرجع یا دستورها عوض شده‌ن. پیشنهاد تازه رو دوباره بررسی کن.' );
	?>
	<section class="sp-price-review" aria-labelledby="sp-price-review-title">
		<header class="sp-price-review__intro">
			<span>میز کار · قیمت مواد اولیه</span>
			<h2 id="sp-price-review-title">تغییر قیمت مواد</h2>
			<p>قیمت مرجع تازه و قیمت خریدی که خودت وارد کردی اینجا جدا هستن. انتخاب کن کدوم قیمت روی کدوم دستور اعمال بشه. قیمت فروش خودت و منوی آنلاین تغییر نمی‌کنن.</p>
		</header>
		<?php if ( isset( $messages[ $result ] ) ) : ?><p class="sp-price-review__notice" role="status"><?php echo esc_html( $messages[ $result ] ); ?></p><?php endif; ?>
		<nav class="sp-price-review__filters" aria-label="فیلتر بر اساس منبع قیمت">
			<?php foreach ( array( 'all' => 'همه', 'personal' => 'قیمت خودم', 'reference' => 'قیمت مرجع' ) as $key => $label ) : ?>
				<a href="<?php echo esc_url( add_query_arg( 'price_source', $key, sp_dash_url() ) . '#price-changes' ); ?>"<?php if ( $filter === $key ) : ?> aria-current="true"<?php endif; ?>><?php echo esc_html( $label ); ?> <small><?php echo esc_html( sp_fa( 'all' === $key ? count( $data['groups'] ) : ( $counts[ $key ] ?? 0 ) ) ); ?></small></a>
			<?php endforeach; ?>
		</nav>
		<?php if ( ! $filtered ) : ?><p class="sp-price-review__notice"><?php echo $data['groups'] ? 'برای این نوع قیمت، پیشنهادی نداری.' : 'فعلاً پیشنهاد تازه‌ای برای دستورهای قابل‌ویرایش نیست.'; ?></p><?php endif; ?>
		<?php if ( $data['personal'] ) : ?><p class="sp-price-review__hint">پیشنهاد مرجع جای قیمت خرید شخصی همون دستور رو نمی‌گیره.</p><?php endif; ?>
		<?php if ( $data['locked'] ) : ?><p class="sp-price-review__hint">قیمت دستورهای فقط‌خواندنیِ پلن رایگان تغییر نمی‌کنه.</p><?php endif; ?>
		<?php foreach ( $filtered as $g ) : ?>
			<?php
				$old = array_unique( array_column( $g['rows'], 'old' ), SORT_REGULAR );
				$first = reset( $old );
				$direction = ! $g['rows'] ? 'ثبت‌شده' : ( count( $old ) === 1 ? ( $first <= 0 ? 'قیمت جدید' : ( $g['price'] > $first ? 'افزایش قیمت' : 'کاهش قیمت' ) ) : 'قیمت‌های ذخیره‌شده متفاوت‌ان' );
			?>
			<article class="sp-price-review__card">
				<div class="sp-price-review__head"><h3><?php echo esc_html( $g['name'] ); ?></h3>
					<span class="<?php echo $g['up'] ? 'is-up' : ''; ?>"><?php echo esc_html( $direction ); ?></span></div>
				<p class="sp-price-review__source <?php echo 'personal' === $g['source'] ? 'is-personal' : ''; ?>"><b><?php echo 'personal' === $g['source'] ? 'قیمت خودم' : 'قیمت مرجع'; ?></b>
					<?php if ( ! empty( $g['from'] ) ) : ?><span><?php echo esc_html( 'ثبت‌شده در «' . $g['from'] . '»' ); ?></span><?php endif; ?></p>
				<p><strong><?php echo esc_html( sp_v1_money( $g['price'] ) ); ?> تومان</strong> برای هر <?php echo esc_html( $g['unit'] ); ?><?php if ( $g['rows'] ) : ?> · <?php echo esc_html( sp_fa( count( $g['rows'] ) ) ); ?> دستور<?php endif; ?>
					<?php if ( count( $old ) === 1 && $first > 0 ) : ?><small>قیمت فعلی: <?php echo esc_html( sp_v1_money( $first ) ); ?> تومان</small><?php endif; ?></p>
				<?php if ( ! $g['rows'] ) : ?>
					<p class="sp-price-review__hint">فعلاً دستور قابل‌ویرایش دیگه‌ای نیست که این قیمت رو لازم داشته باشه.</p>
				<?php else : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="sp_price_review">
					<input type="hidden" name="ingredient" value="<?php echo esc_attr( $g['key'] ); ?>">
					<input type="hidden" name="price_source" value="<?php echo esc_attr( $filter ); ?>">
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
				<?php endif; ?>
			</article>
		<?php endforeach; ?>
	</section>
	<?php
}
