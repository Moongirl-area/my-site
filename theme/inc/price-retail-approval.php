<?php
/** B2: one-option admin decisions, approved public offers, explicit adoption. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function sp_retail_fingerprint( $value ) {
	return hash( 'sha256', serialize( $value ) );
}

function sp_retail_decided( $row, $price_row ) {
	$mark = is_array( $price_row ) ? ( $price_row['retail_decision']['proposal_hash'] ?? null ) : null;
	return is_string( $mark ) && is_array( $row ) && hash_equals( $mark, sp_retail_fingerprint( $row ) );
}

function sp_retail_close_number( $a, $b ) {
	return abs( $a - $b ) <= max( 0.000001, abs( $b ) * 1e-10 );
}

/**
 * Re-derive the candidate from its retained voting samples. No POST price/name
 * is trusted. The B1 source is single-store; brand reference uses the median
 * of exact per-brand medians, with rounding only at the end.
 */
function sp_retail_validate_candidate( $key, $row ) {
	sp_retail_engine_load();
	$unit = sp_ingredients()[ $key ]['unit'] ?? null;
	if ( ! $unit || ! is_array( $row ) || 'digikala_fresh' !== ( $row['src'] ?? '' )
		|| ! sp_retail_scope_matches( $row, $row['city'] ?? null ) || ! is_string( $row['run_id'] ?? null ) || '' === $row['run_id']
		|| ! is_string( $row['compatibility_key'] ?? null ) || '' === $row['compatibility_key']
		|| ! is_string( $row['variant_name'] ?? null ) || '' === $row['variant_name']
		|| ! is_array( $row['samples'] ?? null ) || ! $row['samples'] || count( $row['samples'] ) > 30
		|| ! is_array( $row['brands'] ?? null ) || ! is_array( $row['recommended_brand_ids'] ?? null )
		|| ! is_numeric( $row['p'] ?? null ) || ! is_finite( (float) $row['p'] ) || $row['p'] <= 0 ) {
		return null;
	}
	$time = sp_agg_parse_timestamp( $row['observed_at'] ?? null );
	if ( ! $time || ( $row['date'] ?? '' ) !== substr( $row['observed_at'], 0, 10 ) ) { return null; }
	$seen = array();
	$prices = array();
	$by_brand = array();
	foreach ( $row['samples'] as $s ) {
		if ( ! is_array( $s ) || ! is_int( $s['id'] ?? null ) || $s['id'] <= 0 || isset( $seen[ $s['id'] ] )
			|| ! is_string( $s['title'] ?? null ) || '' === $s['title']
			|| $unit !== ( $s['unit'] ?? null ) || $row['observed_at'] !== ( $s['observed_at'] ?? null )
			|| true !== ( $s['available'] ?? null ) || true !== ( $s['regular_price_verified'] ?? null )
			|| ! sp_retail_location_matches( $s['location'] ?? null, $row['city'] )
			|| ! sp_retail_sample_currency_valid( $s, $row['city'] )
			|| ! is_int( $s['rrp_price_rial'] ?? null ) || ! is_int( $s['selling_price_rial'] ?? null )
			|| $s['selling_price_rial'] <= 0 || $s['rrp_price_rial'] < $s['selling_price_rial']
			|| ! is_string( $s['brand_id'] ?? null ) || ! is_string( $s['brand_name'] ?? null ) ) {
			return null;
		}
		foreach ( array( 'total', 'qty', 'unit_price' ) as $field ) {
			if ( ! is_numeric( $s[ $field ] ?? null ) || ! is_finite( (float) $s[ $field ] ) || $s[ $field ] <= 0 ) { return null; }
		}
		if ( ! sp_retail_close_number( $s['total'], $s['rrp_price_rial'] / 10 )
			|| ! sp_retail_close_number( $s['unit_price'], $s['total'] / $s['qty'] ) ) { return null; }
		$class = sp_classify_ingredient_variant( $key, $s['title'], array( 'brand_name' => $s['brand_name'] ) );
		if ( $class['exclusion_reasons'] || sp_vagg_build_compatibility_group( $key, $class )['compatibility_key'] !== $row['compatibility_key'] ) { return null; }
		$seen[ $s['id'] ] = true;
		$exact = (float) $s['total'] / $s['qty'];
		$prices[] = $exact;
		$id = $s['brand_id'];
		if ( '' !== $id ) {
			if ( $id !== sp_brand_resolve_alias( $s['brand_name'] ) || ! in_array( $s['brand_confidence'] ?? '', array( 'high', 'medium' ), true ) ) { return null; }
			$by_brand[ $id ][ $s['id'] ] = $exact;
		}
	}
	// The aggregate's used samples must be entirely branded or entirely generic.
	if ( $by_brand && count( $prices ) !== array_sum( array_map( 'count', $by_brand ) ) ) { return null; }
	if ( array_diff_key( $by_brand, $row['brands'] ) || array_diff_key( $row['brands'], $by_brand ) ) { return null; }
	$medians = array();
	foreach ( $by_brand as $id => $items ) {
		$b = $row['brands'][ $id ];
		$ids = (array) ( $b['product_ids'] ?? array() );
		if ( ! is_array( $b ) || ( $b['brand_id'] ?? null ) !== $id || ! is_string( $b['brand_name'] ?? null )
			|| $id !== sp_brand_resolve_alias( $b['brand_name'] )
			|| count( $items ) !== ( $b['sample_count'] ?? null ) || count( $ids ) !== count( $items )
			|| array_diff( array_keys( $items ), $ids ) || array_diff( $ids, array_keys( $items ) ) ) { return null; }
		$median = sp_agg_median( array_values( $items ) );
		if ( ! is_numeric( $b['price'] ?? null ) || (float) $b['price'] !== round( $median ) ) { return null; }
		$medians[ $id ] = $median;
	}
	if ( sp_retail_extreme_brands( $medians ) ) { return null; }
	$reference = round( sp_agg_median( $medians ?: $prices ) );
	if ( (float) $row['p'] !== $reference || count( $row['recommended_brand_ids'] ) > 3 ) { return null; }
	$brands = array();
	foreach ( $row['recommended_brand_ids'] as $id ) {
		if ( ! is_string( $id ) || isset( $brands[ $id ] ) || ! isset( $row['brands'][ $id ] ) ) { return null; }
		$brands[ $id ] = $row['brands'][ $id ];
	}
	return array( 'unit' => $unit, 'brands' => $brands );
}

function sp_retail_decision_mark( $row, $outcome, $at, $by ) {
	return array(
		'proposal_hash' => sp_retail_fingerprint( $row ),
		'run_id' => $row['run_id'] ?? null,
		'outcome' => $outcome, 'at' => $at, 'by' => $by,
	);
}

/** Price, selected brands and decision marker persist together in sp_prices.
 * No second option write is needed to consume the proposal; raw evidence stays
 * for inspection until the next collection supersedes it.
 */
function sp_retail_approved_row( $key, $row, array $selected, $at, $by ) {
	$checked = sp_retail_validate_candidate( $key, $row );
	if ( ! $checked || count( $selected ) > 3 || array_diff( $selected, array_keys( $checked['brands'] ) ) ) { return null; }
	$mark = sp_retail_decision_mark( $row, 'approved', $at, $by );
	return array(
		'p' => (float) $row['p'], 'src' => $row['src'], 'date' => $row['date'],
		'retail_decision' => $mark,
		'retail_approval' => array(
			'proposal_hash' => $mark['proposal_hash'], 'run_id' => $row['run_id'],
			'source' => $row['src'], 'city' => $row['city'], 'scope' => $row['scope'] ?? 'city', 'unit' => $checked['unit'],
			'price' => (float) $row['p'], 'compatibility_key' => $row['compatibility_key'],
			'variant_name' => $row['variant_name'], 'observed_at' => $row['observed_at'],
			'approved_at' => $at, 'approved_by' => $by,
			'brands' => array_intersect_key( $checked['brands'], array_fill_keys( $selected, true ) ),
			'evidence' => $row['samples'],
		),
	);
}

function sp_retail_parse_manual_price( $raw ) {
	if ( ! is_string( $raw ) && ! is_int( $raw ) && ! is_float( $raw ) ) { return null; }
	$s = trim( str_replace( array( '٬', ',', '،' ), '', sp_en_digits( (string) $raw ) ) );
	$s = str_replace( '٫', '.', $s );
	if ( '' === $s ) { return 0.0; }
	if ( ! preg_match( '/^\d+(?:\.\d+)?$/D', $s ) || ! is_finite( (float) $s ) || (float) $s > 1e12 ) { return null; }
	return (float) $s;
}

/** Compute all decisions before writing anything. Reject stale or forged forms as a whole. */
function sp_retail_plan_admin_prices( array $post, array $stored, array $props, array $raw_props, $at, $by ) {
	$bad = static function ( $message ) { return array( 'ok' => false, 'error' => $message ); };
	$catalog = sp_ingredients();
	foreach ( array( 'price', 'approve', 'reject', 'brand_approve' ) as $f ) {
		if ( isset( $post[ $f ] ) && ( ! is_array( $post[ $f ] ) || array_diff_key( $post[ $f ], $catalog ) ) ) {
			return $bad( 'دادهٔ قیمت معتبر نیست؛ صفحه را تازه کن.' );
		}
	}
	$typed = $post['price'] ?? array();
	$approve = $post['approve'] ?? array();
	$reject = $post['reject'] ?? array();
	$brand_select = $post['brand_approve'] ?? array();
	if ( $typed && ( ! is_string( $post['price_version'] ?? null ) || ! hash_equals( sp_retail_fingerprint( $stored ), $post['price_version'] ) ) ) {
		return $bad( 'قیمت‌های مرجع عوض شده‌اند؛ صفحه را تازه کن.' );
	}
	if ( ! empty( $post['approve_all'] ) ) { return $bad( 'تأیید هر ماده باید جداگانه انجام شود.' ); }
	if ( array_intersect_key( $approve, $reject ) || array_intersect_key( $reject, $brand_select ) ) {
		return $bad( 'تأیید و رد یک پیشنهاد را هم‌زمان انتخاب نکن.' );
	}
	$decisions = $approve + $reject + $brand_select;
	if ( $decisions && ( ! $props || array_diff_key( $decisions, $props ) || ! is_string( $post['proposal_version'] ?? null )
		|| ! hash_equals( sp_retail_fingerprint( $props ), $post['proposal_version'] ) ) ) {
		return $bad( 'پیشنهادها دیگر قابل تأیید نیستند؛ صفحه را تازه کن.' );
	}
	foreach ( array( $approve, $reject ) as $actions ) {
		foreach ( $actions as $v ) { if ( '1' !== $v ) { return $bad( 'تصمیم نامعتبر است.' ); } }
	}
	$out = $stored;
	foreach ( $catalog as $key => $ing ) {
		$raw = $stored[ $key ] ?? 0;
		$cur = is_array( $raw ) ? $raw : array( 'p' => (float) $raw, 'src' => 'manual', 'date' => '' );
		$cur_price = (float) ( $cur['p'] ?? 0 );
		$manual = array_key_exists( $key, $typed ) ? sp_retail_parse_manual_price( $typed[ $key ] ) : $cur_price;
		if ( null === $manual ) { return $bad( 'عدد قیمت را درست وارد کن.' ); }
		$manual_changed = abs( $manual - $cur_price ) > 0.000001;
		$choice = $brand_select[ $key ] ?? array();
		if ( ! is_array( $choice ) || count( $choice ) > 3 ) { return $bad( 'انتخاب برند معتبر نیست.' ); }
		if ( $manual_changed && isset( $decisions[ $key ] ) ) { return $bad( 'قیمت دستی و تأیید یا رد پیشنهاد یک ماده را جداگانه ذخیره کن.' ); }
		if ( $manual_changed ) {
			$next = array( 'p' => $manual, 'src' => 'manual', 'date' => substr( $at, 0, 10 ) );
			if ( isset( $raw_props[ $key ] ) && is_array( $raw_props[ $key ] ) ) {
				$next['retail_decision'] = sp_retail_decision_mark( $raw_props[ $key ], 'manual_override', $at, $by );
			}
			$out[ $key ] = $next;
		} elseif ( isset( $reject[ $key ] ) ) {
			// Reject never changes the prior approved amount or approved brand proof.
			$cur['retail_decision'] = sp_retail_decision_mark( $props[ $key ], 'rejected', $at, $by );
			$out[ $key ] = $cur;
		} elseif ( isset( $approve[ $key ] ) ) {
			$ids = array();
			foreach ( $choice as $id => $v ) {
				if ( ! is_string( $id ) || '1' !== $v ) { return $bad( 'انتخاب برند معتبر نیست.' ); }
				$ids[] = $id;
			}
			$row = sp_retail_approved_row( $key, $props[ $key ], $ids, $at, $by );
			if ( ! $row ) { return $bad( 'شواهد قیمت یا برند معتبر نیست؛ پیشنهاد را دوباره بررسی کن.' ); }
			$out[ $key ] = $row;
		} elseif ( $choice ) {
			return $bad( 'برای ثبت برندها، قیمت عمومی همان ماده را هم تأیید کن.' );
		}
	}
	return array( 'ok' => true, 'prices' => $out );
}

/** Actual write under the shared collector/admin mutex, one atomic option write. */
function sp_retail_save_admin_prices( array $post, $by ) {
	$lock = sp_retail_engine_lock();
	if ( ! $lock ) { return array( 'ok' => false, 'error' => 'بررسی قیمت در حال انجام است؛ چند لحظه بعد دوباره ذخیره کن.' ); }
	try {
		$stored = get_option( 'sp_prices', array() );
		$raw = get_option( 'sp_price_proposals', array() );
		if ( ! is_array( $stored ) || ! is_array( $raw ) ) { return array( 'ok' => false, 'error' => 'دادهٔ قیمت نیاز به بررسی فنی دارد.' ); }
		$plan = sp_retail_plan_admin_prices( $post, $stored, sp_price_proposals(), $raw, current_datetime()->format( DATE_ATOM ), $by );
		if ( ! $plan['ok'] ) { return $plan; }
		if ( $plan['prices'] !== $stored && ! sp_retail_store_option( 'sp_prices', $plan['prices'] ) ) {
			return array( 'ok' => false, 'error' => 'ذخیره قیمت و برندها ناموفق بود. دوباره امتحان کن.' );
		}
		return array( 'ok' => true );
	} finally {
		sp_retail_engine_unlock( $lock );
	}
}

function sp_retail_city_label( $city ) {
	if ( null === $city ) {
		return 'مرجع عمومی (بدون محدودهٔ شهری تأییدشده)';
	}
	$names = array( 'tehran' => 'تهران', 'karaj' => 'کرج', 'isfahan' => 'اصفهان', 'mashhad' => 'مشهد', 'shiraz' => 'شیراز', 'tabriz' => 'تبریز', 'qom' => 'قم', 'rasht' => 'رشت', 'ahvaz' => 'اهواز', 'yazd' => 'یزد', 'kerman' => 'کرمان', 'sari' => 'ساری' );
	return $names[ $city ] ?? $city;
}

/** Public allowlist; never expose raw retailer identity, evidence or admin IDs.
 * Prior approved prices remain usable as historical references but cannot be
 * freshly selected when a newer collection is pending, incomplete, or expired.
 */
function sp_retail_public_snapshot( $key, $info ) {
	$blank = array( 'status' => ! empty( $info['p'] ) ? 'legacy' : 'missing', 'scope' => '', 'variant' => '', 'date' => is_string( $info['date'] ?? null ) ? $info['date'] : '', 'options' => array(), 'valid_until' => 0, 'version' => '' );
	$a = $info['retail_approval'] ?? null;
	$unit = sp_ingredients()[ $key ]['unit'] ?? null;
	if ( ! is_array( $a ) || ! $unit || $unit !== ( $a['unit'] ?? null ) || 'digikala_fresh' !== ( $a['source'] ?? null )
		|| (float) ( $a['price'] ?? 0 ) !== (float) ( $info['p'] ?? 0 ) || $info['p'] <= 0
		|| ! sp_retail_scope_matches( $a, $a['city'] ?? null ) || ! is_string( $a['observed_at'] ?? null )
		|| ! is_string( $a['proposal_hash'] ?? null ) || ! is_array( $a['brands'] ?? null ) ) { return $blank; }
	$blank['status'] = 'previous';
	$blank['scope'] = sp_retail_city_label( $a['city'] );
	$blank['variant'] = is_string( $a['variant_name'] ?? null ) ? $a['variant_name'] : '';
	$ts = strtotime( $a['observed_at'] );
	$now = current_datetime()->getTimestamp();
	$log = get_option( 'sp_price_fetch_log', array() );
	$policy = sp_retail_reference_policy();
	if ( ! sp_retail_engine_enabled() || get_option( 'sp_retail_job' ) || ! $ts || $ts > $now || $now - $ts > 7 * 86400
		|| ! sp_retail_activation_matches( $log ) || null === $policy || ( $log['reference_policy'] ?? null ) !== $policy
		|| ( isset( $policy[ $key ] ) && ( $a['compatibility_key'] ?? null ) !== $policy[ $key ] )
		|| 'complete' !== ( $log['status'] ?? null ) || ( $a['run_id'] ?? null ) !== ( $log['run_id'] ?? null )
		|| ! sp_retail_scope_matches( $a, sp_retail_engine_city() ) || ! sp_retail_scope_matches( $log, $a['city'] )
		|| count( $a['brands'] ) > 3 ) { return $blank; }
	if ( ! is_array( $a['evidence'] ?? null ) || ! $a['evidence'] ) {
		return $blank;
	}
	foreach ( $a['evidence'] as $sample ) {
		if ( ! sp_retail_sample_currency_valid( $sample, $a['city'] ) ) {
			return $blank;
		}
	}
	$blank['status'] = 'current';
	$blank['version'] = sp_retail_fingerprint( array( $a['proposal_hash'], $a['approved_at'], $a['brands'], $a['price'], $a['unit'] ) );
	$blank['valid_until'] = $ts + 7 * 86400;
	$blank['options'][] = array( 'id' => 'general', 'name' => 'قیمت عمومی سودپز', 'p' => (float) $info['p'] );
	foreach ( $a['brands'] as $id => $b ) {
		if ( ! is_array( $b ) || $id === 'general' || $id !== ( $b['brand_id'] ?? null ) || ! is_string( $b['brand_name'] ?? null )
			|| ! is_numeric( $b['price'] ?? null ) || ! is_finite( (float) $b['price'] ) || $b['price'] <= 0 ) { continue; }
		$blank['options'][] = array( 'id' => $id, 'name' => $b['brand_name'], 'p' => (float) $b['price'] );
	}
	return $blank;
}

/** Resolve an explicit client selection against the current approved public
 * version. A brand name, rate or source from the client is never authoritative.
 */
function sp_retail_resolve_user_choice( $key, $edit, $unit ) {
	$choice = $edit['retail_choice'] ?? null;
	$info = sp_price_info()[ $key ] ?? null;
	if ( ! is_array( $choice ) || ! is_string( $choice['id'] ?? null ) || ! is_string( $choice['version'] ?? null )
		|| ! is_array( $info ) || sp_ingredients()[ $key ]['unit'] !== $unit ) { return null; }
	$snapshot = sp_retail_public_snapshot( $key, $info );
	if ( 'current' !== $snapshot['status'] || ! hash_equals( $snapshot['version'], $choice['version'] ) ) { return null; }
	foreach ( $snapshot['options'] as $offer ) {
		if ( $offer['id'] !== $choice['id'] ) { continue; }
		if ( ! is_numeric( $edit['p'] ?? null ) || ! is_finite( (float) $edit['p'] ) || (float) $edit['p'] !== $offer['p'] ) { return null; }
		return array( 'p' => $offer['p'], 'u' => $unit, 'retail_choice' => array(
			'id' => $offer['id'], 'name' => $offer['name'], 'version' => $snapshot['version'],
			'date' => $info['date'], 'scope' => $snapshot['scope'], 'variant' => $snapshot['variant'],
		) );
	}
	return null;
}
