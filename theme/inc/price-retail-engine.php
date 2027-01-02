<?php
/**
 * B1: Retail observation -> compatible, auditable admin proposals.
 * No schema migration, publication, user metadata or recipe writes.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/price-retail-approval.php';

function sp_retail_engine_load() {
	foreach ( array( 'price-brands', 'price-aggregation', 'price-adapters', 'price-variants', 'price-variant-aggregation' ) as $module ) {
		require_once __DIR__ . '/' . $module . '.php';
	}
}

function sp_retail_engine_city() {
	if ( ! defined( 'SP_RETAIL_REFERENCE_CITY' ) || ! is_string( SP_RETAIL_REFERENCE_CITY ) ) {
		return null;
	}
	sp_retail_engine_load();
	return sp_vagg_canonicalize_city( SP_RETAIL_REFERENCE_CITY );
}

/** General scope is the default. A configured, invalid city must fail closed. */
function sp_retail_scope_config_valid() {
	if ( ! defined( 'SP_RETAIL_REFERENCE_CITY' ) || null === SP_RETAIL_REFERENCE_CITY || '' === SP_RETAIL_REFERENCE_CITY ) {
		return true;
	}
	return is_string( SP_RETAIL_REFERENCE_CITY ) && null !== sp_retail_engine_city();
}

/** Deployment constants take precedence. With neither constant set, the
 * administrator can explicitly activate a verified source in the price panel.
 * Missing, malformed or disabled state always fails closed.
 */
function sp_retail_activation_managed() {
	return ! defined( 'SP_RETAIL_ENGINE_ENABLED' ) && ! defined( 'SP_RETAIL_FRESH_IRR_CONFIRMED' );
}

function sp_retail_activation_id() {
	if ( ! sp_retail_activation_managed() ) { return null; }
	$state = get_option( 'sp_retail_activation', array() );
	return is_array( $state ) && 1 === ( $state['version'] ?? null )
		&& true === ( $state['enabled'] ?? null ) && 'digikala_fresh' === ( $state['source'] ?? null )
		&& true === ( $state['source_verified'] ?? null ) && true === ( $state['currency_verified'] ?? null )
		&& is_int( $state['by'] ?? null ) && $state['by'] > 0
		&& is_int( $state['at'] ?? null ) && $state['at'] > 0 && $state['at'] <= current_datetime()->getTimestamp()
		&& is_string( $state['id'] ?? null ) && preg_match( '/^[a-f0-9]{32}$/D', $state['id'] )
		? $state['id'] : null;
}

function sp_retail_activation_matches( $record ) {
	if ( defined( 'SP_RETAIL_ENGINE_ENABLED' ) ) { return true === SP_RETAIL_ENGINE_ENABLED; }
	$id = sp_retail_activation_id();
	return null !== $id && is_array( $record ) && ( $record['activation_id'] ?? null ) === $id;
}

function sp_retail_fresh_currency_confirmed() {
	return defined( 'SP_RETAIL_FRESH_IRR_CONFIRMED' ) ? true === SP_RETAIL_FRESH_IRR_CONFIRMED : null !== sp_retail_activation_id();
}

function sp_retail_engine_enabled() {
	$enabled = defined( 'SP_RETAIL_ENGINE_ENABLED' ) ? true === SP_RETAIL_ENGINE_ENABLED : null !== sp_retail_activation_id();
	if ( ! $enabled || ! sp_retail_scope_config_valid() ) { return false; }
	sp_retail_engine_load();
	return true;
}

/** State transition only. No fetching, price writes, or proposal approval.
 * Use the shared mutex so a worker cannot run across the transition.
 */
function sp_retail_set_activation( $action, $source_verified, $currency_verified, $by, $expected ) {
	if ( ! sp_retail_activation_managed() || ! in_array( $action, array( 'enable', 'disable' ), true )
		|| ! is_int( $by ) || $by < 1 || ! is_string( $expected ) ) { return false; }
	if ( 'enable' === $action && ( true !== $source_verified || true !== $currency_verified
		|| ! sp_retail_scope_config_valid() || null === sp_retail_reference_policy() ) ) { return false; }
	$lock = sp_retail_engine_lock();
	if ( ! $lock ) { return false; }
	try {
		$old = get_option( 'sp_retail_activation', array() );
		if ( ! hash_equals( sp_retail_fingerprint( $old ), $expected ) ) { return false; }
		$enable = 'enable' === $action;
		// Idempotent enable must not invalidate an already active collection.
		if ( $enable && null !== sp_retail_activation_id() ) { return true; }
		$state = array( 'version' => 1, 'source' => 'digikala_fresh', 'enabled' => $enable,
			'source_verified' => $enable, 'currency_verified' => $enable,
			'id' => bin2hex( random_bytes( 16 ) ), 'by' => $by, 'at' => current_datetime()->getTimestamp() );
		return sp_retail_store_option( 'sp_retail_activation', $state );
	} finally {
		sp_retail_engine_unlock( $lock );
	}
}

/** A null city is not a verified city. Only an explicit general-scope record may use it.
 * Existing named-city records without the new scope field remain readable.
 */
function sp_retail_scope_matches( $record, $city ) {
	if ( ! is_array( $record ) || ! array_key_exists( 'city', $record ) || $record['city'] !== $city ) {
		return false;
	}
	if ( null === $city ) {
		return 'general' === ( $record['scope'] ?? null );
	}
	sp_retail_engine_load();
	return is_string( $city ) && '' !== $city && sp_vagg_canonicalize_city( $city ) === $city
		&& ( ! array_key_exists( 'scope', $record ) || 'city' === $record['scope'] );
}

/** Preserve actual geography in internal evidence; general references make no location claim. */
function sp_retail_location_matches( $location, $city ) {
	if ( ! is_array( $location ) || ! array_key_exists( 'city', $location ) || ! is_bool( $location['verified'] ?? null )
		|| ( null !== $location['city'] && ! is_string( $location['city'] ) ) ) {
		return false;
	}
	return null === $city || ( true === $location['verified'] && $city === sp_vagg_canonicalize_city( $location['city'] ) );
}

/** The current Fresh adapter calculates from IRR. Reject explicit conflicting/unknown
 * denominations instead of silently dividing them by ten. Missing currency is
 * a source-convention assumption, not direct evidence from the product payload.
 */
function sp_retail_fresh_currency_basis( $raw ) {
	if ( ! is_array( $raw ) ) {
		return null;
	}
	$variant = $raw['default_variant'] ?? null;
	$price = is_array( $variant ) ? ( $variant['price'] ?? null ) : null;
	$explicit = false;
	foreach ( array( $raw, $variant, $price ) as $part ) {
		if ( ! is_array( $part ) ) {
			continue;
		}
		foreach ( array( 'currency', 'currency_code', 'currency_unit' ) as $field ) {
			if ( ! array_key_exists( $field, $part ) ) {
				continue;
			}
			$value = $part[ $field ];
			if ( ! is_string( $value ) || ! in_array( strtoupper( trim( $value ) ), array( 'IRR', 'RIAL', 'ریال', '﷼' ), true ) ) {
				return null;
			}
			$explicit = true;
		}
	}
	return $explicit ? 'explicit_irr' : 'source_convention_irr';
}

/** General-scope approval must not accept assumed currency until the operator
 * independently verifies the source's IRR convention. Explicit IRR needs no
 * separate convention flag. Legacy named-city rows with no basis still require
 * source convention confirmation for fresh adoption.
 */
function sp_retail_sample_currency_valid( $sample, $city ) {
	if ( ! is_array( $sample ) || 'IRR' !== ( $sample['currency_raw'] ?? null ) ) {
		return false;
	}
	$basis = $sample['currency_basis'] ?? null;
	if ( 'explicit_irr' === $basis ) {
		return true;
	}
	if ( 'source_convention_irr' !== $basis && ! ( null !== $city && null === $basis ) ) {
		return false;
	}
	return sp_retail_fresh_currency_confirmed();
}

/** One shared mutex for start, collection, and the admin's price decision.
 * No automatic stale-lock stealing: a paused process must not race a second worker.
 */
function sp_retail_engine_lock() {
	$token = array( 'token' => bin2hex( random_bytes( 16 ) ), 'started' => time() );
	return add_option( 'sp_retail_lock', $token, '', false ) ? $token : null;
}

function sp_retail_engine_unlock( $token ) {
	if ( $token && get_option( 'sp_retail_lock' ) === $token ) {
		delete_option( 'sp_retail_lock' );
	}
}

function sp_retail_store_option( $key, $value ) {
	update_option( $key, $value, false );
	return get_option( $key ) === $value;
}

/** Exact compatible types. No prefix matching or automatic cheaper substitutes. */
function sp_retail_reference_options() {
	return array(
		'milk' => array( 'milk_full_fat|fat:full_fat' => 'شیر پرچرب معمولی', 'milk_low_fat|fat:low_fat' => 'شیر کم‌چرب معمولی', 'milk_low_fat|fat:low_fat|processing:uht_sterilized' => 'شیر کم‌چرب استریل' ),
		'butter' => array( 'butter_animal|origin:animal|salt:unknown|fat_red:unknown' => 'کره حیوانی (نمک مشخص نشده)', 'butter_animal_unsalted|origin:animal|salt:unsalted|fat_red:unknown' => 'کره حیوانی بدون نمک' ),
		'oil' => array( 'oil_cooking|cat:cooking|state:liquid' => 'روغن مایع پخت‌وپز', 'oil_cooking|cat:cooking|state:liquid|botanical_source:sunflower' => 'روغن آفتابگردان پخت‌وپز', 'oil_frying|cat:frying|state:liquid' => 'روغن مایع سرخ‌کردنی', 'oil_frying|cat:frying|state:liquid|botanical_source:sunflower' => 'روغن آفتابگردان سرخ‌کردنی' ),
		'rice' => array( 'rice_iranian|origin:iranian|tier:standard|grain:whole_or_unspecified' => 'برنج ایرانی معمولی', 'rice_iranian|origin:iranian|tier:standard|grain:whole_or_unspecified|variety:fajr|varieties:fajr' => 'برنج فجر ایرانی', 'rice_iranian_premium|origin:iranian|tier:premium|grain:whole_or_unspecified|variety:tarom|varieties:tarom' => 'برنج طارم ایرانی', 'rice_iranian_premium|origin:iranian|tier:premium|grain:whole_or_unspecified|variety:hashemi|varieties:hashemi' => 'برنج هاشمی ایرانی' ),
		'whitecheese' => array( 'cheese_white|type:white_cheese' => 'پنیر سفید معمولی', 'cheese_feta|type:feta' => 'پنیر فتا' ),
		'yogurt' => array( 'yogurt_full_fat|fat:full_fat|greek:false|strained:false' => 'ماست پرچرب ساده', 'yogurt_full_fat|fat:full_fat|greek:false|strained:false|texture_style:stirred' => 'ماست پرچرب هم‌زده', 'yogurt_full_fat|fat:full_fat|greek:false|strained:false|probiotic' => 'ماست پرچرب پروبیوتیک' ),
	);
}

function sp_retail_reference_defaults() {
	return array_map( 'array_key_first', sp_retail_reference_options() );
}

/** Return null for corrupt settings; never silently change the selected type. */
function sp_retail_reference_validate( $policy ) {
	$options = sp_retail_reference_options();
	if ( ! is_array( $policy ) || array_diff_key( $options, $policy ) || array_diff_key( $policy, $options ) ) { return null; }
	$out = array();
	foreach ( $options as $key => $choices ) {
		$choice = $policy[ $key ];
		if ( ! is_string( $choice ) || ! isset( $choices[ $choice ] ) ) { return null; }
		$out[ $key ] = $choice;
	}
	return $out;
}

function sp_retail_reference_policy() {
	return sp_retail_reference_validate( get_option( 'sp_retail_reference_policy', sp_retail_reference_defaults() ) );
}

/** Severe symmetric cross-brand outliers; with only two very different
 * brands there is no majority, so hold both rather than choose the cheaper. */
function sp_retail_extreme_brands( array $prices ) {
	if ( count( $prices ) < 2 ) { return array(); }
	$values = array_values( $prices );
	if ( min( $values ) <= 0 ) { return array_keys( $prices ); }
	if ( count( $values ) === 2 ) { return max( $values ) > 3 * min( $values ) ? array_keys( $prices ) : array(); }
	$median = sp_agg_median( $values );
	return array_keys( array_filter( $prices, static function ( $p ) use ( $median ) {
		return $p > 3 * $median || $p < $median / 3;
	} ) );
}

function sp_retail_new_job() {
	$queue = array();
	foreach ( sp_retail_map() as $key => $rule ) {
		$queue[ $rule[0] ][] = $key;
	}
	return array(
		'version' => 1,
		'run_id' => bin2hex( random_bytes( 16 ) ),
		'activation_id' => sp_retail_activation_id(),
		'city' => sp_retail_engine_city(),
		'scope' => null === sp_retail_engine_city() ? 'general' : 'city',
		'reference_policy' => sp_retail_reference_policy(),
		'started' => current_datetime()->getTimestamp(),
		'queue' => $queue,
		'total' => count( $queue ),
		'processed' => 0,
		'found' => array(),
		'diagnostics' => array(),
		'errors' => array(),
	);
}

/** Record concise rejection evidence without storing entire remote payloads. */
function sp_retail_record_reason( &$diagnostic, $reason, $product_id = '' ) {
	$diagnostic['reasons'][ $reason ] = ( $diagnostic['reasons'][ $reason ] ?? 0 ) + 1;
	if ( count( $diagnostic['examples'] ) < 12 ) {
		$diagnostic['examples'][] = array( 'reason' => $reason, 'product_id' => (string) $product_id );
	}
}

/** Internal legacy-shaped sample plus exact adapter and price evidence. */
function sp_retail_bridge_sample( $obs, $audit ) {
	return array(
		'id' => (int) $obs['product_id'],
		'title' => $obs['title'],
		'total' => $obs['package_price'],
		'qty' => $obs['package_quantity'],
		'unit_price' => $obs['unit_price'],
		'unit' => $obs['unit'],
		'observed_at' => $obs['observed_at'],
		'brand_id' => $obs['brand_id'],
		'brand_name' => $obs['brand_name'],
		'brand_confidence' => $obs['brand_confidence'],
		'variant_id' => is_string( $audit['extraction']['variant_id'] ) && strlen( $audit['extraction']['variant_id'] ) <= 64 ? $audit['extraction']['variant_id'] : null,
		'product_url' => 'https://www.digikala.com/product/dkp-' . (int) $obs['product_id'] . '/',
		'location' => array(
			'city' => sp_vagg_canonicalize_city( $audit['location']['city'] ),
			'verified' => $audit['location']['verified'],
			'province' => is_string( $audit['location']['province'] ) && strlen( $audit['location']['province'] ) <= 128 ? $audit['location']['province'] : null,
			'region' => is_string( $audit['location']['region'] ) && strlen( $audit['location']['region'] ) <= 128 ? $audit['location']['region'] : null,
		),
		'rrp_price_rial' => $audit['price_evidence']['rrp_price_rial'],
		'selling_price_rial' => $audit['price_evidence']['selling_price_rial'],
		'currency_raw' => $audit['price_evidence']['currency_raw'],
		'currency_basis' => $audit['price_evidence']['currency_basis'],
		'available' => true,
		'regular_price_verified' => true,
	);
}

/**
 * Process a single freshly received response. No prior run is an input.
 * A conflicting duplicate (including available vs invalid/unavailable) never votes.
 * Compatible variants are isolated; an explicitly requested city is still enforced.
 */
function sp_retail_build_candidate( $key, array $products, DateTimeInterface $observed, $city, $reference = null ) {
	sp_retail_engine_load();
	$diagnostic = array(
		'observed_at' => $observed->format( DATE_ATOM ), 'raw_count' => count( $products ),
		'counts' => array(), 'reasons' => array(), 'examples' => array(), 'variants' => array(),
		'status' => 'no_candidate',
	);
	$result = array( 'proposal' => null, 'diagnostic' => &$diagnostic );
	if ( null !== $reference && ! isset( sp_retail_reference_options()[ $key ][ $reference ] ) ) {
		sp_retail_record_reason( $diagnostic, 'invalid_reference_type' );
		return $result;
	}
	if ( ! isset( sp_ingredients()[ $key ] ) || ( null !== $city && ( ! is_string( $city ) || sp_vagg_canonicalize_city( $city ) !== $city ) ) || count( $products ) > 250 ) {
		sp_retail_record_reason( $diagnostic, 'invalid_collection_scope' );
		return $result;
	}
	// Reject contradictory same-ID entries *before* adapting. Identical repeated
	// rows count once; even an invalid newer/parallel row suppresses that ID.
	$by_id = array();
	$conflicts = array();
	$unidentified = array();
	foreach ( $products as $raw ) {
		$id = is_array( $raw ) ? sp_adapter_parse_positive_int( $raw['id'] ?? null ) : null;
		if ( null === $id ) {
			$unidentified[] = $raw;
			continue;
		}
		if ( isset( $by_id[ $id ] ) ) {
			if ( $by_id[ $id ] !== $raw ) {
				$conflicts[ $id ] = true;
			} else {
				sp_retail_record_reason( $diagnostic, 'duplicate_identical_id', $id );
			}
			continue;
		}
		$by_id[ $id ] = $raw;
	}
	foreach ( $conflicts as $id => $unused ) {
		unset( $by_id[ $id ] );
		sp_retail_record_reason( $diagnostic, 'conflicting_product_id', $id );
	}
	ksort( $by_id, SORT_NUMERIC );
	$currency_by_id = array();
	foreach ( $by_id as $id => $raw ) {
		$basis = sp_retail_fresh_currency_basis( $raw );
		if ( null === $basis ) {
			unset( $by_id[ $id ] );
			sp_retail_record_reason( $diagnostic, 'conflicting_or_unknown_currency', $id );
		} else {
			$currency_by_id[ $id ] = $basis;
		}
	}
	$adapter = new SP_Digikala_Fresh_Adapter();
	$adapted = $adapter->adapt_products( $key, array_merge( array_values( $by_id ), $unidentified ), array( 'observed_at' => $observed ) );
	$diagnostic['counts'] = $adapted['counts'];
	foreach ( $adapted['rejected'] as $rejected ) {
		sp_retail_record_reason( $diagnostic, $rejected['reason'], $rejected['product_id'] );
	}
	$options = array( 'now' => $observed, 'allowed_sources' => array( 'digikala_fresh' ), 'max_recommended_brands' => 3 );
	$config = sp_agg_normalize_options( $options );
	$unit = sp_ingredients()[ $key ]['unit'];
	$groups = array();
	$seen_titles = array();
	$blocked_titles = array();
	foreach ( $adapted['observations'] as $i => $obs ) {
		$audit = $adapted['audits'][ $i ];
		$id = $obs['product_id'];
		if ( ! $obs['available'] ) {
			sp_retail_record_reason( $diagnostic, 'product_unavailable', $id );
			continue;
		}
		$loc = $audit['location'];
		if ( ! sp_retail_location_matches( $loc, $city ) ) {
			sp_retail_record_reason( $diagnostic, 'unverified_or_different_city', $id );
			continue;
		}
		$audit['price_evidence']['currency_basis'] = $currency_by_id[ $id ] ?? null;
		if ( null === $audit['price_evidence']['currency_basis'] ) {
			sp_retail_record_reason( $diagnostic, 'unknown_currency_basis', $id );
			continue;
		}
		$checked = sp_agg_validate_observation( $obs, $i, $key, $unit, $config );
		if ( 'valid' !== $checked['status'] ) {
			sp_retail_record_reason( $diagnostic, $checked['record']['reason'] ?? 'invalid_observation', $id );
			continue;
		}
		$class = sp_classify_ingredient_variant( $key, $obs['title'], array( 'brand_name' => $obs['brand_name'] ) );
		if ( $class['exclusion_reasons'] ) {
			foreach ( $class['exclusion_reasons'] as $reason ) {
				sp_retail_record_reason( $diagnostic, $reason, $id );
			}
			continue;
		}
		$desc = sp_vagg_build_compatibility_group( $key, $class );
		$compat = $desc['compatibility_key'];
		$title = sp_src_norm( $obs['title'] );
		$signature = array( $compat, $obs['package_price'], $obs['package_quantity'], $obs['brand_id'], $obs['brand_name'] );
		if ( isset( $seen_titles[ $title ] ) ) {
			if ( $seen_titles[ $title ] !== $signature ) {
				$blocked_titles[ $title ] = true;
				sp_retail_record_reason( $diagnostic, 'conflicting_duplicate_title', $id );
			} else {
				sp_retail_record_reason( $diagnostic, 'duplicate_title', $id );
			}
			continue;
		}
		$seen_titles[ $title ] = $signature;
		$groups[ $compat ]['desc'] = $desc;
		$groups[ $compat ]['rows'][ $title ] = array( 'obs' => $obs, 'audit' => $audit, 'normalized' => $checked['normalized'], 'review' => $class['needs_review'] || $desc['unknown_financial_attribute'] );
	}
	foreach ( $groups as $compat => &$group ) {
		$group['rows'] = array_diff_key( $group['rows'], $blocked_titles );
		if ( ! $group['rows'] ) {
			unset( $groups[ $compat ] );
		}
	}
	unset( $group );
	// Keep full evidence for every voting product; never silently truncate the
	// set of samples to meet shared-host option size constraints.
	$sample_count = array_sum( array_map( static function ( $g ) { return count( $g['rows'] ); }, $groups ) );
	if ( $sample_count > 30 ) {
		sp_retail_record_reason( $diagnostic, 'sample_limit_requires_review' );
		return $result;
	}
	ksort( $groups, SORT_STRING );
	$candidates = array();
	foreach ( $groups as $compat => $group ) {
		$rows = array_values( $group['rows'] );
		$agg = sp_aggregate_ingredient_prices( $key, array_column( $rows, 'obs' ), $options );
		$extreme = sp_retail_extreme_brands( array_column( $agg['brands'], 'price', 'brand_id' ) );
		if ( $extreme ) {
			foreach ( $rows as $record ) {
				if ( in_array( $record['obs']['brand_id'], $extreme, true ) ) {
					sp_retail_record_reason( $diagnostic, 'extreme_cross_brand_price_held', $record['obs']['product_id'] );
				}
			}
			// Need at least two agreeing branded price estimates after exclusion.
			if ( count( $agg['brands'] ) - count( $extreme ) < 2 ) {
				$diagnostic['variants'][ $compat ] = array( 'name' => $group['desc']['variant_name_fa'], 'price' => null, 'count' => 0, 'reasons' => array( 'unresolved_cross_brand_dispersion' ) );
				continue;
			}
			$rows = array_values( array_filter( $rows, static function ( $record ) use ( $extreme ) {
				return ! in_array( $record['obs']['brand_id'], $extreme, true );
			} ) );
			$agg = sp_aggregate_ingredient_prices( $key, array_column( $rows, 'obs' ), $options );
			if ( sp_retail_extreme_brands( array_column( $agg['brands'], 'price', 'brand_id' ) ) ) { continue; }
		}
		$p = $agg['reference_price'];
		$used = array();
		$brands = array();
		$reasons = $agg['review_reasons'];
		if ( $extreme ) { $reasons[] = 'extreme_cross_brand_price_held'; }
		$has_brand = false;
		foreach ( $rows as $record ) {
			$has_brand = $has_brand || '' !== $record['obs']['brand_id'];
		}
		foreach ( array_merge( $agg['excluded_observations'], $agg['review_observations'] ) as $flag ) {
			sp_retail_record_reason( $diagnostic, $flag['reason'], $flag['product_id'] ?? '' );
		}
		if ( null !== $p ) {
			foreach ( $agg['brands'] as $id => $brand ) {
				$ids = array_column( $brand['samples'], 'product_id' );
				foreach ( $ids as $pid ) {
					$used[ $pid ] = true;
				}
				$brands[ $id ] = array_intersect_key( $brand, array_flip( array( 'brand_id', 'brand_name', 'price', 'confidence', 'needs_review', 'review_reasons', 'sample_count', 'source_count', 'latest_observation' ) ) );
				$brands[ $id ]['product_ids'] = $ids;
			}
		} elseif ( ! $has_brand ) {
			// A generic suggestion without a recognized brand is permitted only
			// within ONE compatible group, with explicit individual review.
			// Never relabel a product to obtain a brand or bypass a brand conflict.
			$generic = sp_agg_filter_store_outliers( array_column( $rows, 'normalized' ), $config );
			foreach ( $generic['excluded'] as $flag ) {
				sp_retail_record_reason( $diagnostic, $flag['reason'], $flag['product_id'] ?? '' );
			}
			$values = array_column( $generic['kept'], 'unit_price' );
			if ( $values && ! ( count( $values ) === 2 && max( $values ) > 2 * min( $values ) ) ) {
				$p = (int) round( sp_agg_median( $values ) );
				foreach ( $generic['kept'] as $sample ) {
					$used[ $sample['product_id'] ] = true;
				}
				$reasons[] = 'generic_unbranded_requires_review';
			} else {
				$reasons[] = 'conflicting_or_missing_generic_price';
			}
		}
		$samples = array();
		foreach ( $rows as $record ) {
			if ( isset( $used[ $record['obs']['product_id'] ] ) ) {
				$samples[] = sp_retail_bridge_sample( $record['obs'], $record['audit'] );
				if ( 'source_convention_irr' === $record['audit']['price_evidence']['currency_basis'] ) {
					$reasons[] = 'currency_from_source_convention_not_payload';
				}
				if ( $record['review'] ) {
					$reasons[] = 'variant_attributes_need_review';
				}
			}
		}
		if ( count( $samples ) !== count( $rows ) ) {
			$reasons[] = 'some_observations_excluded';
		}
		$diagnostic['variants'][ $compat ] = array(
			'name' => $group['desc']['variant_name_fa'], 'price' => $p,
			'count' => count( $samples ), 'reasons' => array_values( array_unique( $reasons ) ),
		);
		if ( null === $p || $p <= 0 || ! $samples ) {
			continue;
		}
		$candidates[ $compat ] = array(
			'p' => $p, 'src' => 'digikala_fresh', 'date' => $observed->format( 'Y-m-d' ),
			'observed_at' => $observed->format( DATE_ATOM ), 'city' => $city,
			'scope' => null === $city ? 'general' : 'city',
			'compatibility_key' => $compat, 'variant_name' => $group['desc']['variant_name_fa'],
			'samples' => $samples, 'brands' => $brands,
			'recommended_brand_ids' => $agg['recommended_brand_ids'],
			'review' => true, // single verified retailer: explicit row approval for B1
			'review_reasons' => array_values( array_unique( $reasons ) ),
			'note' => 'قیمت عادیِ ' . count( $samples ) . ' کالای هم‌نوع؛ نیازمند تأیید مدیر',
		);
	}
	// The catalog has one generic price today. Never choose a competing
	// variant solely by price, popularity or presence of a known brand.
	if ( null !== $reference ) {
		$diagnostic['reference_type'] = $reference;
		$diagnostic['variant_candidates'] = $candidates;
		if ( isset( $candidates[ $reference ] ) ) {
			$result['proposal'] = $candidates[ $reference ];
			$diagnostic['status'] = 'candidate';
		} else {
			$diagnostic['status'] = 'configured_reference_type_held';
		}
	} elseif ( count( $groups ) > 1 ) {
		$diagnostic['status'] = 'multiple_variants_held';
		$diagnostic['variant_candidates'] = $candidates;
	} elseif ( count( $candidates ) === 1 ) {
		$result['proposal'] = reset( $candidates );
		$diagnostic['status'] = 'candidate';
	}
	return $result;
}

/** One successfully parsed query contributes exactly once to this run. */
function sp_retail_record_query( &$job, $query, array $items, DateTimeInterface $observed ) {
	$policy = sp_retail_reference_policy();
	if ( null === $policy || ( $job['reference_policy'] ?? null ) !== $policy || ! sp_retail_scope_matches( $job, sp_retail_engine_city() ) || ! isset( $job['queue'][ $query ] ) || ! array_is_list( $items ) || count( $items ) > 250 ) {
		return false;
	}
	foreach ( $job['queue'][ $query ] as $key ) {
		$result = sp_retail_build_candidate( $key, $items, $observed, $job['city'], $policy[ $key ] ?? null );
		$job['diagnostics'][ $key ] = $result['diagnostic'];
		if ( null !== $result['proposal'] ) {
			$result['proposal']['run_id'] = $job['run_id'];
			$job['found'][ $key ] = $result['proposal'];
		}
	}
	unset( $job['queue'][ $query ] );
	$job['processed']++;
	return true;
}

/** Only proposals from the latest completed, same-scope run can be approved.
 * Older rows remain stored as held evidence, including after a failed run.
 */
function sp_retail_reviewable_proposals() {
	if ( ! sp_retail_engine_enabled() || get_option( 'sp_retail_job' ) ) {
		return array();
	}
	$log = get_option( 'sp_price_fetch_log', array() );
	$rows = get_option( 'sp_price_proposals', array() );
	$city = sp_retail_engine_city();
	$policy = sp_retail_reference_policy();
	if ( ! is_array( $log ) || ! is_array( $rows ) || 'complete' !== ( $log['status'] ?? '' )
		|| ! sp_retail_activation_matches( $log ) || null === $policy || ( $log['reference_policy'] ?? null ) !== $policy || empty( $log['run_id'] ) || ! sp_retail_scope_matches( $log, $city ) ) {
		return array();
	}
	$now = current_datetime()->getTimestamp();
	$catalog = sp_ingredients();
	$approved = get_option( 'sp_prices', array() );
	return array_filter( $rows, static function ( $row, $key ) use ( $log, $city, $now, $catalog, $approved, $policy ) {
		if ( ! isset( $catalog[ $key ] ) || ! is_array( $row ) || sp_retail_decided( $row, $approved[ $key ] ?? null ) || 'digikala_fresh' !== ( $row['src'] ?? '' )
			|| ( $row['run_id'] ?? null ) !== $log['run_id'] || ! sp_retail_scope_matches( $row, $city )
			|| 'candidate' !== ( $log['diagnostics'][ $key ]['status'] ?? null )
			|| ( isset( $policy[ $key ] ) && ( $row['compatibility_key'] ?? null ) !== $policy[ $key ] )
			|| ! is_numeric( $row['p'] ?? null ) || ! is_finite( (float) $row['p'] ) || $row['p'] <= 0
			|| empty( $row['samples'] ) || ! is_array( $row['samples'] ) ) {
			return false;
		}
		foreach ( $row['samples'] as $sample ) {
			$ts = sp_agg_parse_timestamp( $sample['observed_at'] ?? null );
			if ( ! $ts || $ts['ts'] > $now || $now - $ts['ts'] > 7 * 86400
				|| true !== ( $sample['available'] ?? false ) || true !== ( $sample['regular_price_verified'] ?? false )
				|| ! sp_retail_location_matches( $sample['location'] ?? null, $city )
				|| ! sp_retail_sample_currency_valid( $sample, $city ) ) {
				return false;
			}
		}
		return true;
	}, ARRAY_FILTER_USE_BOTH );
}
