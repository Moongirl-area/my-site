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

/** Explicit deployment gate, off by default until the A2 source is verified. */
function sp_retail_engine_enabled() {
	return defined( 'SP_RETAIL_ENGINE_ENABLED' ) && true === SP_RETAIL_ENGINE_ENABLED && null !== sp_retail_engine_city();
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

function sp_retail_new_job() {
	$queue = array();
	foreach ( sp_retail_map() as $key => $rule ) {
		$queue[ $rule[0] ][] = $key;
	}
	return array(
		'version' => 1,
		'run_id' => bin2hex( random_bytes( 16 ) ),
		'city' => sp_retail_engine_city(),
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
		'available' => true,
		'regular_price_verified' => true,
	);
}

/**
 * Process a single freshly received response. No prior run is an input.
 * A conflicting duplicate (including available vs invalid/unavailable) never votes.
 * Compatible variants and verified reference city are isolated before aggregation.
 */
function sp_retail_build_candidate( $key, array $products, DateTimeInterface $observed, $city ) {
	sp_retail_engine_load();
	$diagnostic = array(
		'observed_at' => $observed->format( DATE_ATOM ), 'raw_count' => count( $products ),
		'counts' => array(), 'reasons' => array(), 'examples' => array(), 'variants' => array(),
		'status' => 'no_candidate',
	);
	$result = array( 'proposal' => null, 'diagnostic' => &$diagnostic );
	if ( ! isset( sp_ingredients()[ $key ] ) || null === $city || count( $products ) > 250 ) {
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
		if ( true !== ( $loc['verified'] ?? false ) || $city !== sp_vagg_canonicalize_city( $loc['city'] ?? null ) ) {
			sp_retail_record_reason( $diagnostic, 'unverified_or_different_city', $id );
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
		$p = $agg['reference_price'];
		$used = array();
		$brands = array();
		$reasons = $agg['review_reasons'];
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
	if ( count( $groups ) > 1 ) {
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
	if ( ! isset( $job['queue'][ $query ] ) || ! array_is_list( $items ) || count( $items ) > 250 ) {
		return false;
	}
	foreach ( $job['queue'][ $query ] as $key ) {
		$result = sp_retail_build_candidate( $key, $items, $observed, $job['city'] );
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
	if ( ! is_array( $log ) || ! is_array( $rows ) || 'complete' !== ( $log['status'] ?? '' )
		|| empty( $log['run_id'] ) || $city !== ( $log['city'] ?? null ) ) {
		return array();
	}
	$now = current_datetime()->getTimestamp();
	$catalog = sp_ingredients();
	$approved = get_option( 'sp_prices', array() );
	return array_filter( $rows, static function ( $row, $key ) use ( $log, $city, $now, $catalog, $approved ) {
		if ( ! isset( $catalog[ $key ] ) || ! is_array( $row ) || sp_retail_decided( $row, $approved[ $key ] ?? null ) || 'digikala_fresh' !== ( $row['src'] ?? '' )
			|| ( $row['run_id'] ?? null ) !== $log['run_id'] || $city !== ( $row['city'] ?? null )
			|| 'candidate' !== ( $log['diagnostics'][ $key ]['status'] ?? null )
			|| ! is_numeric( $row['p'] ?? null ) || ! is_finite( (float) $row['p'] ) || $row['p'] <= 0
			|| empty( $row['samples'] ) || ! is_array( $row['samples'] ) ) {
			return false;
		}
		foreach ( $row['samples'] as $sample ) {
			$ts = sp_agg_parse_timestamp( $sample['observed_at'] ?? null );
			if ( ! $ts || $ts['ts'] > $now || $now - $ts['ts'] > 7 * 86400
				|| true !== ( $sample['available'] ?? false ) || true !== ( $sample['regular_price_verified'] ?? false )
				|| true !== ( $sample['location']['verified'] ?? false )
				|| $city !== sp_vagg_canonicalize_city( $sample['location']['city'] ?? null ) ) {
				return false;
			}
		}
		return true;
	}, ARRAY_FILTER_USE_BOTH );
}
