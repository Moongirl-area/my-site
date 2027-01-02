<?php
/**
 * Soodpaz Phase 2 — Brand Price Aggregation Engine.
 *
 * Pure, side-effect-free statistical engine for computing reliable per-brand
 * retail prices and unbiased Soodpaz reference prices from standardized store
 * observations.
 *
 * Architectural guarantees:
 * - Zero side effects: no HTTP requests, no DB reads/writes, no WordPress hooks, no input mutation.
 * - Three-stage hierarchical median aggregation:
 *     Stage 1: Exact median unit price per (brand_id, source) after intra-store outlier filtering.
 *     Stage 2: Exact median price per brand across distinct sources (equal store weighting).
 *     Stage 3: Exact median price across valid brands (equal brand weighting).
 * - Full floating-point precision throughout intermediate calculations; integer Toman rounding only at final output.
 * - Robust outlier handling:
 *     - Modified Z-Score (0.6745 * (x - median) / MAD) only when n >= 5 and MAD > 0.
 *     - Safe zero-MAD relative-deviation guard when n >= 5 and MAD == 0.
 *     - Non-MAD conservative ratio guard for small samples (3 <= n < 5) and independent store checks.
 *     - Uncertain conflicting pairs (n == 2) without peer consensus are quarantined for admin review.
 *     - Legitimate premium brands and market-wide inflationary shifts are preserved and never auto-capped.
 *
 * @package Soodpaz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Parse a scalar numeric value into a finite float without mutating external state.
 *
 * Rejects booleans, arrays, objects, empty strings, NaN, and Infinity.
 * Normalizes Persian and Arabic digits as well as common separators.
 *
 * @param mixed $value Raw candidate value.
 * @return float|null Finite float or null when invalid.
 */
function sp_agg_parse_float( $value ): ?float {
	if ( is_bool( $value ) || null === $value || is_array( $value ) || is_object( $value ) || is_resource( $value ) ) {
		return null;
	}
	if ( is_int( $value ) || is_float( $value ) ) {
		$num = (float) $value;
		return is_finite( $num ) ? $num : null;
	}
	if ( ! is_string( $value ) ) {
		return null;
	}
	$trimmed = trim( $value );
	if ( '' === $trimmed ) {
		return null;
	}
	$normalized = strtr(
		$trimmed,
		array(
			'۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
			'۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
			'٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
			'٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
			'٫' => '.', '٬' => ',',
		)
	);
	if ( ! preg_match( '/^(?:[0-9]+|[0-9]{1,3}(?:,[0-9]{3})+)(?:\.[0-9]+)?$/D', $normalized ) ) {
		return null;
	}
	$num = (float) str_replace( ',', '', $normalized );
	return is_finite( $num ) ? $num : null;
}

/**
 * Parse and strictly validate an ISO-8601 / calendar timestamp string.
 *
 * Enforces valid calendar dates via checkdate() (preventing silent overflow such as Feb 30 -> Mar 2)
 * and strict time/offset bounds across all PHP 8.x versions.
 *
 * @param mixed $raw Raw observed_at string.
 * @return array{ts:int, iso:string}|null Unix timestamp and trimmed string, or null if invalid.
 */
function sp_agg_parse_timestamp( $raw ): ?array {
	if ( ! is_string( $raw ) ) {
		return null;
	}
	$trimmed = trim( $raw );
	if ( '' === $trimmed ) {
		return null;
	}
	$pattern = '/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?(Z|([+-])(\d{2}):?(\d{2}))?)?$/';
	if ( ! preg_match( $pattern, $trimmed, $m ) ) {
		return null;
	}

	$year  = (int) $m[1];
	$month = (int) $m[2];
	$day   = (int) $m[3];
	if ( $year < 1970 || $year > 2100 || ! checkdate( $month, $day, $year ) ) {
		return null;
	}

	$hour = isset( $m[4] ) && '' !== $m[4] ? (int) $m[4] : 0;
	$min  = isset( $m[5] ) && '' !== $m[5] ? (int) $m[5] : 0;
	$sec  = isset( $m[6] ) && '' !== $m[6] ? (int) $m[6] : 0;
	if ( $hour > 23 || $min > 59 || $sec > 59 ) {
		return null;
	}

	if ( isset( $m[8] ) && '' !== $m[8] ) {
		$off_h = (int) $m[9];
		$off_m = (int) $m[10];
		if ( $off_h > 14 || $off_m > 59 || ( 14 === $off_h && $off_m > 0 ) ) {
			return null;
		}
	}

	try {
		$dt = new DateTimeImmutable( $trimmed, new DateTimeZone( 'UTC' ) );
	} catch ( Exception $e ) {
		return null;
	}

	$errors = DateTimeImmutable::getLastErrors();
	if ( is_array( $errors ) && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 ) ) {
		return null;
	}

	return array(
		'ts'  => $dt->getTimestamp(),
		'iso' => $trimmed,
	);
}

/**
 * Resolve reference "now" Unix timestamp from injected options or runtime clock.
 *
 * @param array<string,mixed> $options Engine options.
 * @return int Reference Unix timestamp.
 */
function sp_agg_resolve_now( array $options ): int {
	if ( array_key_exists( 'now', $options ) && null !== $options['now'] ) {
		if ( $options['now'] instanceof DateTimeInterface ) {
			return $options['now']->getTimestamp();
		}
		if ( is_int( $options['now'] ) ) {
			return $options['now'];
		}
		if ( is_string( $options['now'] ) ) {
			$parsed = sp_agg_parse_timestamp( $options['now'] );
			if ( null !== $parsed ) {
				return $parsed['ts'];
			}
		}
	}
	if ( function_exists( 'current_datetime' ) ) {
		$dt = current_datetime();
		if ( $dt instanceof DateTimeInterface ) {
			return $dt->getTimestamp();
		}
	}
	return time();
}

/**
 * Compute exact arithmetic median of numeric values without intermediate rounding.
 *
 * @param array<int,float> $values Non-empty numeric list.
 * @return float Exact median.
 */
function sp_agg_median( array $values ): float {
	$vals = array_values( $values );
	sort( $vals, SORT_NUMERIC );
	$count = count( $vals );
	if ( 0 === $count ) {
		return 0.0;
	}
	$low  = intdiv( $count - 1, 2 );
	$high = intdiv( $count, 2 );
	return ( (float) $vals[ $low ] + (float) $vals[ $high ] ) / 2.0;
}

/**
 * Compute exact Median Absolute Deviation (MAD) around the median.
 *
 * @param array<int,float> $values Numeric list.
 * @param float|null       $median Optional precomputed median.
 * @return float Exact MAD (>= 0.0).
 */
function sp_agg_mad( array $values, ?float $median = null ): float {
	if ( empty( $values ) ) {
		return 0.0;
	}
	$med  = null === $median ? sp_agg_median( $values ) : $median;
	$devs = array();
	foreach ( $values as $v ) {
		$devs[] = abs( (float) $v - $med );
	}
	return sp_agg_median( $devs );
}

/**
 * Normalize engine configuration parameters with production defaults.
 *
 * @param array<string,mixed> $options User-supplied options.
 * @return array<string,mixed> Normalized options.
 */
function sp_agg_normalize_options( array $options ): array {
	$max_age_days = isset( $options['max_age_days'] ) ? sp_agg_parse_float( $options['max_age_days'] ) : 7.0;
	if ( null === $max_age_days || $max_age_days <= 0.0 ) {
		$max_age_days = 7.0;
	}

	$future_skew = isset( $options['max_future_seconds'] ) && is_numeric( $options['max_future_seconds'] )
		? (int) $options['max_future_seconds']
		: 0;
	if ( $future_skew < 0 ) {
		$future_skew = 0;
	}

	$unit_tol = isset( $options['unit_price_tolerance'] ) ? sp_agg_parse_float( $options['unit_price_tolerance'] ) : 0.02;
	if ( null === $unit_tol || $unit_tol <= 0.0 ) {
		$unit_tol = 0.02;
	}

	$mod_z = isset( $options['modified_z_threshold'] ) ? sp_agg_parse_float( $options['modified_z_threshold'] ) : 3.5;
	if ( null === $mod_z || $mod_z <= 0.0 ) {
		$mod_z = 3.5;
	}

	$zero_mad_tol = isset( $options['zero_mad_relative_threshold'] ) ? sp_agg_parse_float( $options['zero_mad_relative_threshold'] ) : 0.35;
	if ( null === $zero_mad_tol || $zero_mad_tol <= 0.0 ) {
		$zero_mad_tol = 0.35;
	}

	$small_ratio = isset( $options['small_sample_max_ratio'] ) ? sp_agg_parse_float( $options['small_sample_max_ratio'] ) : 2.2;
	if ( null === $small_ratio || $small_ratio <= 1.1 ) {
		$small_ratio = 2.2;
	}

	$prev_price = null;
	if ( isset( $options['previous_price'] ) && null !== $options['previous_price'] && '' !== $options['previous_price'] ) {
		$parsed_prev = sp_agg_parse_float( $options['previous_price'] );
		if ( null !== $parsed_prev && $parsed_prev > 0.0 ) {
			$prev_price = $parsed_prev;
		}
	}

	$change_thresh = isset( $options['price_change_review_threshold'] ) ? sp_agg_parse_float( $options['price_change_review_threshold'] ) : 0.30;
	if ( null === $change_thresh || $change_thresh <= 0.0 ) {
		$change_thresh = 0.30;
	}

	$source_spread_thresh = isset( $options['source_spread_review_threshold'] ) ? sp_agg_parse_float( $options['source_spread_review_threshold'] ) : 0.35;
	if ( null === $source_spread_thresh || $source_spread_thresh <= 0.0 ) {
		$source_spread_thresh = 0.35;
	}

	$dispersion_thresh = isset( $options['dispersion_review_threshold'] ) ? sp_agg_parse_float( $options['dispersion_review_threshold'] ) : 0.35;
	if ( null === $dispersion_thresh || $dispersion_thresh <= 0.0 ) {
		$dispersion_thresh = 0.35;
	}

	$max_recommended = isset( $options['max_recommended_brands'] ) && is_numeric( $options['max_recommended_brands'] )
		? (int) $options['max_recommended_brands']
		: 3;
	if ( $max_recommended < 1 ) {
		$max_recommended = 3;
	}

	$max_recommended = min( 3, $max_recommended );
	$allowed_sources = array_fill_keys( array( 'digikala_fresh', 'snapp_market', 'okala' ), true );
	if ( array_key_exists( 'allowed_sources', $options ) ) {
		$selected = is_array( $options['allowed_sources'] ) ? array_filter( $options['allowed_sources'], 'is_string' ) : array();
		$allowed_sources = array_intersect_key( $allowed_sources, array_flip( $selected ) );
	}

	return array(
		'now_ts'                         => sp_agg_resolve_now( $options ),
		'max_age_seconds'                => (int) round( $max_age_days * 86400 ),
		'max_future_seconds'             => $future_skew,
		'unit_price_tolerance'           => $unit_tol,
		'modified_z_threshold'           => $mod_z,
		'min_mad_samples'                => 5,
		'zero_mad_relative_threshold'    => $zero_mad_tol,
		'small_sample_max_ratio'         => $small_ratio,
		'previous_price'                 => $prev_price,
		'price_change_review_threshold'  => $change_thresh,
		'source_spread_review_threshold' => $source_spread_thresh,
		'dispersion_review_threshold'    => $dispersion_thresh,
		'max_recommended_brands'         => $max_recommended,
		'allowed_sources'                => $allowed_sources,
	);
}

/**
 * Retrieve ingredient metadata from Soodpaz catalog (or injected test catalog).
 *
 * @param string              $ingredient_key Canonical ingredient key.
 * @param array<string,mixed> $options        Engine options.
 * @return array<string,mixed>|null Ingredient entry containing 'unit', or null if invalid.
 */
function sp_agg_get_ingredient( string $ingredient_key, array $options = array() ): ?array {
	if ( '' === $ingredient_key || ! preg_match( '/^[a-z0-9_]+$/', $ingredient_key ) ) {
		return null;
	}
	if ( isset( $options['ingredients'] ) && is_array( $options['ingredients'] ) ) {
		$catalog = $options['ingredients'];
	} elseif ( function_exists( 'sp_ingredients' ) ) {
		$catalog = sp_ingredients();
	} else {
		return null;
	}
	if ( ! isset( $catalog[ $ingredient_key ] ) || ! is_array( $catalog[ $ingredient_key ] ) ) {
		return null;
	}
	$ing = $catalog[ $ingredient_key ];
	if ( empty( $ing['unit'] ) || ! is_string( $ing['unit'] ) ) {
		return null;
	}
	if ( function_exists( 'sp_units' ) && ! isset( $options['ingredients'] ) ) {
		$units = sp_units();
		if ( is_array( $units ) && ! empty( $units ) && ! isset( $units[ $ing['unit'] ] ) ) {
			return null;
		}
	}
	return $ing;
}

/**
 * Build an immutable diagnostic entry for excluded or review-held observations.
 *
 * Uses stable English reason codes for downstream localization and admin UI filtering.
 *
 * @param mixed               $obs   Raw observation value.
 * @param int                 $index Input array index.
 * @param string              $code  Stable English reason identifier.
 * @param array<string,mixed> $meta  Optional structured diagnostic details.
 * @return array<string,mixed> Traceable diagnostic record.
 */
function sp_agg_flag_record( $obs, int $index, string $code, array $meta = array() ): array {
	$safe_obs = is_array( $obs ) ? $obs : array();
	$record   = array(
		'index'          => $index,
		'reason'         => $code,
		'product_id'     => isset( $safe_obs['product_id'] ) && ( is_string( $safe_obs['product_id'] ) || is_int( $safe_obs['product_id'] ) )
			? trim( (string) $safe_obs['product_id'] )
			: '',
		'source'         => isset( $safe_obs['source'] ) && is_string( $safe_obs['source'] ) ? strtolower( trim( $safe_obs['source'] ) ) : '',
		'ingredient_key' => isset( $safe_obs['ingredient_key'] ) && is_string( $safe_obs['ingredient_key'] ) ? trim( $safe_obs['ingredient_key'] ) : '',
		'brand_id'       => isset( $safe_obs['brand_id'] ) && is_string( $safe_obs['brand_id'] ) ? strtolower( trim( $safe_obs['brand_id'] ) ) : '',
		'brand_name'     => isset( $safe_obs['brand_name'] ) && is_string( $safe_obs['brand_name'] ) ? trim( $safe_obs['brand_name'] ) : '',
		'title'          => isset( $safe_obs['title'] ) && is_string( $safe_obs['title'] ) ? trim( $safe_obs['title'] ) : '',
		'unit_price'     => isset( $safe_obs['unit_price'] ) ? sp_agg_parse_float( $safe_obs['unit_price'] ) : null,
		'observed_at'    => isset( $safe_obs['observed_at'] ) && is_string( $safe_obs['observed_at'] ) ? trim( $safe_obs['observed_at'] ) : null,
	);
	if ( ! empty( $meta ) ) {
		$record['meta'] = $meta;
	}
	return $record;
}

/**
 * Validate structural, temporal, availability, unit, and arithmetic integrity of one observation.
 *
 * Note: Structurally and temporally valid observations with `available === false` return status
 * `unavailable_observation` so deduplication can ensure a newer out-of-stock observation supersedes
 * any older in-stock observation of the same `(source, product_id)`.
 *
 * @param mixed               $obs           Raw observation item.
 * @param int                 $index         Position in input array.
 * @param string              $expected_key  Target ingredient key.
 * @param string              $expected_unit Expected purchase unit for ingredient.
 * @param array<string,mixed> $config        Normalized configuration.
 * @return array<string,mixed> Validation outcome.
 */
function sp_agg_validate_observation(
	$obs,
	int $index,
	string $expected_key,
	string $expected_unit,
	array $config
): array {
	if ( ! is_array( $obs ) ) {
		return array(
			'status' => 'excluded',
			'record' => sp_agg_flag_record( $obs, $index, 'invalid_observation_format' ),
		);
	}

	// 1. Ingredient key validation (never mix distinct ingredients).
	$ing_key = isset( $obs['ingredient_key'] ) && is_string( $obs['ingredient_key'] ) ? trim( $obs['ingredient_key'] ) : '';
	if ( '' === $ing_key ) {
		return array(
			'status' => 'excluded',
			'record' => sp_agg_flag_record( $obs, $index, 'missing_ingredient_key' ),
		);
	}
	if ( $ing_key !== $expected_key ) {
		return array(
			'status' => 'excluded',
			'record' => sp_agg_flag_record(
				$obs,
				$index,
				'ingredient_mismatch',
				array( 'expected' => $expected_key, 'actual' => $ing_key )
			),
		);
	}

	// 2. Store source identifier validation.
	$source = isset( $obs['source'] ) && is_string( $obs['source'] ) ? strtolower( trim( $obs['source'] ) ) : '';
	if ( '' === $source || ! preg_match( '/^[a-z0-9][a-z0-9_-]{1,63}$/', $source ) ) {
		return array(
			'status' => 'excluded',
			'record' => sp_agg_flag_record( $obs, $index, 'invalid_source' ),
		);
	}
	if ( is_array( $config['allowed_sources'] ) && ! isset( $config['allowed_sources'][ $source ] ) ) {
		return array(
			'status' => 'excluded',
			'record' => sp_agg_flag_record( $obs, $index, 'disallowed_source' ),
		);
	}

	// 3. Product identifier validation.
	$raw_pid = $obs['product_id'] ?? null;
	if ( is_bool( $raw_pid ) || ( ! is_string( $raw_pid ) && ! is_int( $raw_pid ) ) ) {
		return array(
			'status' => 'excluded',
			'record' => sp_agg_flag_record( $obs, $index, 'invalid_product_id' ),
		);
	}
	if ( is_int( $raw_pid ) && $raw_pid <= 0 ) {
		return array(
			'status' => 'excluded',
			'record' => sp_agg_flag_record( $obs, $index, 'invalid_product_id' ),
		);
	}
	$product_id = trim( (string) $raw_pid );
	if (
		'' === $product_id
		|| strlen( $product_id ) > 128
		|| ! preg_match( '/^[A-Za-z0-9_.:-]+$/', $product_id )
		|| ( preg_match( '/^(?:-?[0]+|-[0-9]+)$/D', $product_id ) )
	) {
		return array(
			'status' => 'excluded',
			'record' => sp_agg_flag_record( $obs, $index, 'invalid_product_id' ),
		);
	}

	// 4. Timestamp parsing, future rejection, and staleness check.
	$parsed_ts = sp_agg_parse_timestamp( $obs['observed_at'] ?? null );
	if ( null === $parsed_ts ) {
		return array(
			'status' => 'excluded',
			'record' => sp_agg_flag_record( $obs, $index, 'invalid_timestamp' ),
		);
	}
	if ( $parsed_ts['ts'] > ( $config['now_ts'] + $config['max_future_seconds'] ) ) {
		return array(
			'status' => 'excluded',
			'record' => sp_agg_flag_record( $obs, $index, 'future_timestamp' ),
		);
	}
	if ( ( $config['now_ts'] - $parsed_ts['ts'] ) > $config['max_age_seconds'] ) {
		return array(
			'status' => 'excluded',
			'record' => sp_agg_flag_record( $obs, $index, 'stale_observation' ),
		);
	}

	// 5. Availability check (passed to deduplication if false so newer out-of-stock eclipses older in-stock).
	if ( ! array_key_exists( 'available', $obs ) || ! is_bool( $obs['available'] ) ) {
		return array(
			'status' => 'excluded',
			'record' => sp_agg_flag_record( $obs, $index, 'invalid_availability_flag' ),
		);
	}
	if ( false === $obs['available'] ) {
		return array(
			'status'     => 'unavailable_observation',
			'normalized' => array(
				'index'          => $index,
				'dedup_key'      => $source . '::' . $product_id,
				'product_id'     => $product_id,
				'source'         => $source,
				'ingredient_key' => $ing_key,
				'available'      => false,
				'observed_ts'    => $parsed_ts['ts'],
				'observed_at'    => $parsed_ts['iso'],
				'raw'            => $obs,
			),
		);
	}

	// 6. Regular price verification check (reject unverified / discounted-only prices).
	if ( ! isset( $obs['regular_price_verified'] ) || true !== $obs['regular_price_verified'] ) {
		return array(
			'status' => 'excluded',
			'record' => sp_agg_flag_record( $obs, $index, 'unverified_regular_price' ),
		);
	}

	// 7. Purchase unit compatibility check.
	$unit = isset( $obs['unit'] ) && is_string( $obs['unit'] ) ? trim( $obs['unit'] ) : '';
	if ( '' === $unit || $unit !== $expected_unit ) {
		return array(
			'status' => 'excluded',
			'record' => sp_agg_flag_record(
				$obs,
				$index,
				'incompatible_unit',
				array( 'expected' => $expected_unit, 'actual' => $unit )
			),
		);
	}

	// 8. Numeric & division-by-zero safety for package_price, package_quantity, and unit_price.
	$package_price    = sp_agg_parse_float( $obs['package_price'] ?? null );
	$package_quantity = sp_agg_parse_float( $obs['package_quantity'] ?? null );
	$reported_unit_p  = sp_agg_parse_float( $obs['unit_price'] ?? null );

	if ( null === $package_price || $package_price <= 0.0 ) {
		return array(
			'status' => 'excluded',
			'record' => sp_agg_flag_record( $obs, $index, 'invalid_package_price' ),
		);
	}
	if ( null === $package_quantity || $package_quantity <= 0.0 || ( 'عدد' === $unit && floor( $package_quantity ) !== $package_quantity ) ) {
		return array(
			'status' => 'excluded',
			'record' => sp_agg_flag_record( $obs, $index, 'invalid_package_quantity' ),
		);
	}

	$computed_unit_p = $package_price / $package_quantity;
	if ( ! is_finite( $computed_unit_p ) || $computed_unit_p < 0.5 || $computed_unit_p >= PHP_INT_MAX ) {
		return array(
			'status' => 'excluded',
			'record' => sp_agg_flag_record( $obs, $index, 'invalid_computed_unit_price' ),
		);
	}

	if ( null === $reported_unit_p || $reported_unit_p <= 0.0 ) {
		return array(
			'status' => 'excluded',
			'record' => sp_agg_flag_record( $obs, $index, 'invalid_unit_price' ),
		);
	}

	// 9. Re-verify unit_price against package_price / package_quantity.
	$abs_diff = abs( $computed_unit_p - $reported_unit_p );
	$rel_diff = $abs_diff / $computed_unit_p;
	if ( $rel_diff > $config['unit_price_tolerance'] && $abs_diff > 2.0 ) {
		return array(
			'status' => 'review_only',
			'record' => sp_agg_flag_record(
				$obs,
				$index,
				'unit_price_mismatch',
				array(
					'computed_unit_price' => $computed_unit_p,
					'reported_unit_price' => $reported_unit_p,
					'relative_difference' => $rel_diff,
				)
			),
		);
	}

	$brand_id   = isset( $obs['brand_id'] ) && is_string( $obs['brand_id'] ) ? strtolower( trim( $obs['brand_id'] ) ) : '';
	$brand_name = isset( $obs['brand_name'] ) && is_string( $obs['brand_name'] ) ? trim( $obs['brand_name'] ) : '';

	$brand_confidence = 'invalid';
	if ( array_key_exists( 'brand_confidence', $obs ) && null !== $obs['brand_confidence'] ) {
		$brand_confidence = is_string( $obs['brand_confidence'] ) ? strtolower( trim( $obs['brand_confidence'] ) ) : 'invalid';
	}

	$obs_needs_review = false !== ( $obs['needs_review'] ?? null );
	$title            = isset( $obs['title'] ) && is_string( $obs['title'] ) ? trim( $obs['title'] ) : '';

	return array(
		'status'     => 'valid',
		'normalized' => array(
			'index'            => $index,
			'dedup_key'        => $source . '::' . $product_id,
			'product_id'       => $product_id,
			'ingredient_key'   => $ing_key,
			'brand_id'         => $brand_id,
			'brand_name'       => $brand_name,
			'source'           => $source,
			'title'            => $title,
			'package_price'    => $package_price,
			'package_quantity' => $package_quantity,
			'unit'             => $unit,
			'unit_price'       => $computed_unit_p,
			'reported_unit_p'  => $reported_unit_p,
			'available'        => true,
			'brand_confidence' => $brand_confidence,
			'needs_review'     => $obs_needs_review,
			'observed_ts'      => $parsed_ts['ts'],
			'observed_at'      => $parsed_ts['iso'],
			'raw'              => $obs,
		),
	);
}

/**
 * Deduplicate observations by `(source + product_id)`.
 *
 * Rules:
 * - Same `product_id` across two different stores is NOT a duplicate.
 * - Multiple observations of the same `(source, product_id)` resolve to the newest timestamp
 *   (unavailable wins ties, conflicting prices go to review).
 * - If the newest observation is unavailable (`available === false`), the product is excluded
 *   and older available observations of that product are suppressed.
 *
 * @param array<int,array<string,mixed>> $candidates Valid and unavailable_observation records.
 * @param array<int,array<string,mixed>> $excluded   Reference to excluded observations list.
 * @return array<int,array<string,mixed>> Deduplicated available observations.
 */
function sp_agg_deduplicate_observations( array $candidates, array &$excluded, array &$review ): array {
	$grouped = array();
	foreach ( $candidates as $item ) {
		$grouped[ $item['dedup_key'] ][] = $item;
	}

	$survivors = array();
	foreach ( $grouped as $items ) {
		usort(
			$items,
			static function ( array $a, array $b ): int {
				if ( $a['observed_ts'] !== $b['observed_ts'] ) {
					return $b['observed_ts'] <=> $a['observed_ts'];
				}
				return $a['available'] <=> $b['available'] ?: $b['index'] <=> $a['index'];
			}
		);

		$winner = $items[0];
		if ( $winner['available'] ) {
			foreach ( $items as $other ) {
				if ( $other['observed_ts'] !== $winner['observed_ts'] ) {
					break;
				}
				foreach ( array( 'brand_id', 'brand_name', 'brand_confidence', 'needs_review', 'package_price', 'package_quantity' ) as $field ) {
					if ( $winner[ $field ] !== $other[ $field ] ) {
						foreach ( $items as $row ) {
							$review[] = sp_agg_flag_record( $row['raw'], $row['index'], 'conflicting_timestamp' );
						}
						continue 3;
					}
				}
			}
		}
		$count  = count( $items );
		for ( $i = 1; $i < $count; $i++ ) {
			$loser      = $items[ $i ];
			$reason     = ! empty( $winner['invalid_blocker'] ) ? 'superseded_by_invalid_observation' : ( false === $winner['available'] ? 'superseded_by_unavailable_observation' : 'duplicate_product_older_observation' );
			$excluded[] = sp_agg_flag_record(
				$loser['raw'],
				$loser['index'],
				$reason,
				array( 'latest_observed_at' => $winner['observed_at'] )
			);
		}

		if ( false === $winner['available'] ) {
			$excluded[] = sp_agg_flag_record( $winner['raw'], $winner['index'], ! empty( $winner['invalid_blocker'] ) ? 'invalid_newer_observation' : 'product_unavailable' );
			continue;
		}

		$survivors[] = $winner;
	}

	return $survivors;
}

/**
 * Separate brand-eligible observations from unknown, low-confidence, review-flagged, or conflicting brand records.
 *
 * @param array<int,array<string,mixed>> $observations Deduplicated available observations.
 * @param array<int,array<string,mixed>> $review_list  Reference to review_observations list.
 * @return array<int,array<string,mixed>> Observations eligible for brand price aggregation.
 */
function sp_agg_filter_brand_eligibility( array $observations, array &$review_list ): array {
	$unknown_tokens = array( '', 'unknown', 'unbranded', 'none', 'null', 'other', 'misc', 'generic', 'n/a', 'na' );
	$preliminary    = array();

	foreach ( $observations as $item ) {
		if ( in_array( $item['brand_id'], $unknown_tokens, true ) || ! preg_match( '/^[a-z0-9][a-z0-9_-]{0,63}$/', $item['brand_id'] ) ) {
			$review_list[] = sp_agg_flag_record( $item['raw'], $item['index'], 'unknown_brand' );
			continue;
		}
		if ( '' === $item['brand_name'] ) {
			$review_list[] = sp_agg_flag_record( $item['raw'], $item['index'], 'missing_brand_name' );
			continue;
		}
		if ( $item['needs_review'] ) {
			$review_list[] = sp_agg_flag_record( $item['raw'], $item['index'], 'brand_flagged_for_review' );
			continue;
		}
		if ( ! in_array( $item['brand_confidence'], array( 'high', 'medium', 'low' ), true ) ) {
			$review_list[] = sp_agg_flag_record( $item['raw'], $item['index'], 'invalid_brand_confidence' );
			continue;
		}
		if ( 'low' === $item['brand_confidence'] ) {
			$review_list[] = sp_agg_flag_record( $item['raw'], $item['index'], 'low_brand_confidence' );
			continue;
		}
		if ( function_exists( 'sp_brand_resolve_alias' ) && sp_brand_resolve_alias( $item['brand_name'] ) !== $item['brand_id'] ) {
			$review_list[] = sp_agg_flag_record( $item['raw'], $item['index'], 'brand_name_conflict' );
			continue;
		}
		$preliminary[] = $item;
	}

	// Detect conflicting canonical brand_name values mapped to the same brand_id.
	$names_by_brand = array();
	foreach ( $preliminary as $item ) {
		$norm_name = strtr( $item['brand_name'], array( 'ي' => 'ی', 'ك' => 'ک', "\u{200c}" => ' ', "\u{200f}" => '' ) );
		$norm_name = trim( (string) preg_replace( '/\s+/u', ' ', $norm_name ) );
		$names_by_brand[ $item['brand_id'] ][ $norm_name ] = $item['brand_name'];
	}

	$eligible = array();
	foreach ( $preliminary as $item ) {
		if ( count( $names_by_brand[ $item['brand_id'] ] ) > 1 ) {
			$review_list[] = sp_agg_flag_record(
				$item['raw'],
				$item['index'],
				'brand_name_conflict',
				array( 'conflicting_names' => array_values( $names_by_brand[ $item['brand_id'] ] ) )
			);
			continue;
		}
		$eligible[] = $item;
	}

	return $eligible;
}

/**
 * Run robust outlier detection on a comparable `(brand, source)` group of size >= 3.
 *
 * - `n >= 5`:
 *     - `MAD > 0`: Modified Z-Score (`0.6745 * (x - median) / MAD`). Points with `|Z| > modified_z_threshold`
 *       and `|x - median| / median > 0.25` are excluded.
 *     - `MAD == 0`: Zero-MAD relative deviation guard (`|x - median| / median > zero_mad_relative_threshold`).
 * - `3 <= n < 5`:
 *     - MAD is strictly NOT used. Conservative ratio guard (`max(x/median, median/x) > small_sample_max_ratio`).
 *
 * @param array<int,array<string,mixed>> $items  Observations of one brand within one store (count >= 3).
 * @param array<string,mixed>            $config Engine configuration.
 * @return array{kept:array<int,array<string,mixed>>, excluded:array<int,array<string,mixed>>}
 */
function sp_agg_filter_store_outliers( array $items, array $config ): array {
	$count    = count( $items );
	$kept     = array();
	$excluded = array();

	if ( $count < 3 ) {
		return array( 'kept' => $items, 'excluded' => array() );
	}

	$prices = array_column( $items, 'unit_price' );
	$median = sp_agg_median( $prices );

	// Small sample (3 <= n < 5): do NOT apply MAD.
	if ( $count < $config['min_mad_samples'] ) {
		$max_ratio = $config['small_sample_max_ratio'];
		foreach ( $items as $it ) {
			$p     = $it['unit_price'];
			$ratio = $p >= $median ? ( $p / $median ) : ( $median / $p );
			if ( $ratio > $max_ratio ) {
				$code       = $p < $median ? 'outlier_extremely_low' : 'outlier_extremely_high';
				$excluded[] = sp_agg_flag_record(
					$it['raw'],
					$it['index'],
					$code,
					array(
						'method'     => 'small_sample_ratio',
						'median'     => $median,
						'unit_price' => $p,
						'ratio'      => $ratio,
					)
				);
			} else {
				$kept[] = $it;
			}
		}
		return array( 'kept' => $kept, 'excluded' => $excluded );
	}

	// Sufficient sample size (n >= 5): apply MAD / Modified Z-Score.
	$mad = sp_agg_mad( $prices, $median );

	if ( $mad <= 1e-9 ) {
		$rel_thresh = $config['zero_mad_relative_threshold'];
		foreach ( $items as $it ) {
			$p       = $it['unit_price'];
			$rel_dev = $median > 0.0 ? abs( $p - $median ) / $median : 0.0;
			if ( $rel_dev > $rel_thresh ) {
				$code       = $p < $median ? 'outlier_extremely_low' : 'outlier_extremely_high';
				$excluded[] = sp_agg_flag_record(
					$it['raw'],
					$it['index'],
					$code,
					array(
						'method'             => 'zero_mad_relative_deviation',
						'median'             => $median,
						'mad'                => 0.0,
						'relative_deviation' => $rel_dev,
					)
				);
			} else {
				$kept[] = $it;
			}
		}
		return array( 'kept' => $kept, 'excluded' => $excluded );
	}

	$z_thresh = $config['modified_z_threshold'];
	foreach ( $items as $it ) {
		$p       = $it['unit_price'];
		$mod_z   = 0.6745 * ( $p - $median ) / $mad;
		$rel_dev = $median > 0.0 ? abs( $p - $median ) / $median : 0.0;
		if ( abs( $mod_z ) > $z_thresh && $rel_dev > 0.25 ) {
			$code       = $mod_z < 0.0 ? 'outlier_extremely_low' : 'outlier_extremely_high';
			$excluded[] = sp_agg_flag_record(
				$it['raw'],
				$it['index'],
				$code,
				array(
					'method'     => 'modified_z_score',
					'median'     => $median,
					'mad'        => $mad,
					'modified_z' => $mod_z,
				)
			);
		} else {
			$kept[] = $it;
		}
	}

	return array( 'kept' => $kept, 'excluded' => $excluded );
}

/**
 * Filter outliers for all observations of a single brand across stores without letting high-SKU stores
 * bias or suppress legitimate prices from low-SKU stores.
 *
 * @param array<int,array<string,mixed>> $brand_items Eligible observations for one brand.
 * @param array<string,mixed>            $config      Engine configuration.
 * @return array{
 *     by_source: array<string,array<int,array<string,mixed>>>,
 *     excluded: array<int,array<string,mixed>>,
 *     review_items: array<int,array<string,mixed>>,
 *     group_flags: array<int,string>
 * }
 */
function sp_agg_process_brand_observations( array $brand_items, array $config ): array {
	$raw_by_source = array();
	foreach ( $brand_items as $it ) {
		$raw_by_source[ $it['source'] ][] = $it;
	}
	ksort( $raw_by_source, SORT_STRING );

	$final_by_source = array();
	$excluded        = array();
	$review_items    = array();
	$group_flags     = array();
	$max_ratio       = $config['small_sample_max_ratio'];

	foreach ( $raw_by_source as $src => $items ) {
		$prices = array_column( $items, 'unit_price' );
		sort( $prices, SORT_NUMERIC );
		$n = count( $prices );
		$mid = intdiv( $n, 2 );
		$filtered = sp_agg_filter_store_outliers( $items, $config );
		// Avoid selecting one side of an even split or a minority of packages.
		if ( ( 0 === $n % 2 && $prices[ $mid ] / $prices[ $mid - 1 ] > $max_ratio )
			|| 2 * count( $filtered['kept'] ) <= $n ) {
			foreach ( $items as $item ) {
				$review_items[] = sp_agg_flag_record( $item['raw'], $item['index'], 'conflicting_store_prices' );
			}
			$group_flags[] = 'conflicting_observations';
			continue;
		}
		$excluded = array_merge( $excluded, $filtered['excluded'] );
		$final_by_source[ $src ] = $filtered['kept'];
	}

	// One vote per supermarket. Two incompatible prices have no majority.
	$medians = array();
	foreach ( $final_by_source as $src => $items ) {
		$medians[ $src ] = sp_agg_median( array_column( $items, 'unit_price' ) );
	}
	if ( count( $medians ) >= 2 && max( $medians ) / min( $medians ) > $max_ratio ) {
		$consensus = sp_agg_median( array_values( $medians ) );
		$agree = array_filter( $medians, static function ( $price ) use ( $consensus, $max_ratio ) {
			return max( $price, $consensus ) / min( $price, $consensus ) <= $max_ratio;
		} );
		if ( count( $agree ) < 2 || max( $agree ) / min( $agree ) > $max_ratio ) {
			$agree = array();
		}
		foreach ( array_diff_key( $final_by_source, $agree ) as $src => $items ) {
			foreach ( $items as $item ) {
				$review_items[] = sp_agg_flag_record( $item['raw'], $item['index'], 'conflicting_store_prices' );
			}
			unset( $final_by_source[ $src ] );
		}
		$group_flags[] = 'conflicting_observations';
	}

	ksort( $final_by_source, SORT_STRING );

	return array(
		'by_source'    => $final_by_source,
		'excluded'     => $excluded,
		'review_items' => $review_items,
		'group_flags'  => array_values( array_unique( $group_flags ) ),
	);
}

/**
 * Evaluate confidence tier and review flags for a single brand's aggregated price.
 *
 * @param float                          $exact_price   Unrounded Stage-2 brand price.
 * @param array<string,float>            $source_prices Exact Stage-1 median per store.
 * @param array<int,array<string,mixed>> $samples       Surviving valid samples for this brand.
 * @param array<int,string>              $group_flags   Diagnostic flags from outlier stage.
 * @param array<string,mixed>            $config        Normalized options.
 * @return array{confidence:string, needs_review:bool, review_reasons:array<int,string>}
 */
function sp_agg_evaluate_brand_quality(
	float $exact_price,
	array $source_prices,
	array $samples,
	array $group_flags,
	array $config
): array {
	$reasons      = array();
	$sample_count = count( $samples );
	$source_count = count( $source_prices );

	if ( $sample_count < 3 ) {
		$reasons[] = 'insufficient_samples';
	}

	if ( $source_count >= 2 && $exact_price > 0.0 ) {
		$src_vals   = array_values( $source_prices );
		$src_spread = ( max( $src_vals ) - min( $src_vals ) ) / $exact_price;
		if ( $src_spread > $config['source_spread_review_threshold'] ) {
			$reasons[] = 'high_inter_source_spread';
		}
	}

	$unit_prices = array_column( $samples, 'unit_price' );
	$min_p       = min( $unit_prices );
	$max_p       = max( $unit_prices );
	$rel_range   = $exact_price > 0.0 ? ( $max_p - $min_p ) / $exact_price : 0.0;
	$rel_mad     = $sample_count >= 5 && $exact_price > 0.0 ? sp_agg_mad( $unit_prices, $exact_price ) / $exact_price : 0.0;

	if (
		$rel_mad > ( $config['dispersion_review_threshold'] * 0.5 )
		|| $rel_range > ( $config['dispersion_review_threshold'] * 1.5 )
	) {
		$reasons[] = 'high_price_dispersion';
	}

	if ( in_array( 'conflicting_observations', $group_flags, true ) ) {
		$reasons[] = 'conflicting_observations';
	}

	$has_medium_brand_conf = false;
	$latest_ts             = 0;
	foreach ( $samples as $s ) {
		if ( 'high' !== $s['brand_confidence'] ) {
			$has_medium_brand_conf = true;
		}
		if ( $s['observed_ts'] > $latest_ts ) {
			$latest_ts = $s['observed_ts'];
		}
	}
	$age_ratio = $config['max_age_seconds'] > 0 ? ( $config['now_ts'] - $latest_ts ) / $config['max_age_seconds'] : 0.0;

	if (
		$sample_count < 3
		|| in_array( 'high_inter_source_spread', $reasons, true )
		|| in_array( 'high_price_dispersion', $reasons, true )
		|| in_array( 'conflicting_observations', $reasons, true )
	) {
		$confidence = 'low';
	} elseif (
		$source_count >= 2
		&& ! $has_medium_brand_conf
		&& $rel_range <= $config['dispersion_review_threshold']
		&& $age_ratio <= 0.75
	) {
		$confidence = 'high';
	} else {
		$confidence = 'medium';
	}

	if ( 'low' === $confidence && ! in_array( 'low_confidence', $reasons, true ) ) {
		$reasons[] = 'low_confidence';
	}

	$reasons = array_values( array_unique( $reasons ) );
	return array(
		'confidence'     => $confidence,
		'needs_review'   => ! empty( $reasons ),
		'review_reasons' => $reasons,
	);
}

/**
 * Format a surviving sample record for transparent auditability in brand output.
 *
 * @param array<string,mixed> $sample Internal normalized sample.
 * @return array<string,mixed> Public sample structure.
 */
function sp_agg_format_sample( array $sample ): array {
	return array(
		'product_id'       => $sample['product_id'],
		'source'           => $sample['source'],
		'brand_id'         => $sample['brand_id'],
		'brand_name'       => $sample['brand_name'],
		'title'            => $sample['title'],
		'package_price'    => (int) round( $sample['package_price'] ),
		'package_quantity' => $sample['package_quantity'],
		'unit'             => $sample['unit'],
		'unit_price'       => (int) round( $sample['unit_price'] ),
		'exact_unit_price' => $sample['unit_price'],
		'brand_confidence' => $sample['brand_confidence'],
		'observed_at'      => $sample['observed_at'],
	);
}

/**
 * Rank valid brands to select up to `$limit` (default 3) recommended brands for user display.
 *
 * Ranking order (strictly independent of price — cheapest-first is forbidden):
 * 1. Review-free data quality (`needs_review === false` > `needs_review === true`)
 * 2. Confidence level (`high` > `medium` > `low`)
 * 3. Distinct valid store count (`source_count` DESC)
 * 4. Independent valid product count (`sample_count` DESC)
 * 5. Data freshness (`_latest_ts` DESC)
 * 6. Deterministic tie-breaker (`brand_id` ASC)
 *
 * @param array<string,array<string,mixed>> $brands_internal Map of aggregated brand records.
 * @param int                               $limit           Maximum recommended brands (default 3).
 * @return array<int,string> Ordered list of recommended `brand_id` strings.
 */
function sp_agg_rank_brands( array $brands_internal, int $limit = 3 ): array {
	$conf_weight = array(
		'high'   => 3,
		'medium' => 2,
		'low'    => 1,
	);

	$candidates = array();
	foreach ( $brands_internal as $b ) {
		if ( null === $b['price'] || $b['price'] <= 0 || $b['sample_count'] < 1 ) {
			continue;
		}
		$candidates[] = $b;
	}

	usort(
		$candidates,
		static function ( array $a, array $b ) use ( $conf_weight ): int {
			$clean_a = $a['needs_review'] ? 0 : 1;
			$clean_b = $b['needs_review'] ? 0 : 1;
			if ( $clean_a !== $clean_b ) {
				return $clean_b <=> $clean_a;
			}

			$ca = $conf_weight[ $a['confidence'] ] ?? 0;
			$cb = $conf_weight[ $b['confidence'] ] ?? 0;
			if ( $ca !== $cb ) {
				return $cb <=> $ca;
			}

			if ( $a['source_count'] !== $b['source_count'] ) {
				return $b['source_count'] <=> $a['source_count'];
			}

			if ( $a['sample_count'] !== $b['sample_count'] ) {
				return $b['sample_count'] <=> $a['sample_count'];
			}

			if ( $a['_latest_ts'] !== $b['_latest_ts'] ) {
				return $b['_latest_ts'] <=> $a['_latest_ts'];
			}

			return strcmp( $a['brand_id'], $b['brand_id'] );
		}
	);

	$recommended = array();
	foreach ( array_slice( $candidates, 0, $limit ) as $item ) {
		$recommended[] = $item['brand_id'];
	}
	return $recommended;
}

/**
 * Aggregate standardized product observations for a single ingredient into brand prices
 * and a general Soodpaz reference price proposal.
 *
 * @param string              $ingredient_key Canonical Soodpaz ingredient identifier (e.g. 'butter').
 * @param array<int,mixed>    $observations   Standardized store observations.
 * @param array<string,mixed> $options        Optional engine parameters (now, max_age_days, previous_price, etc.).
 * @return array<string,mixed> Output contract structure.
 */
function sp_aggregate_ingredient_prices(
	string $ingredient_key,
	array $observations,
	array $options = array()
): array {
	$clean_key  = trim( $ingredient_key );
	$config     = sp_agg_normalize_options( $options );
	$ingredient = sp_agg_get_ingredient( $clean_key, $options );

	$base_output = array(
		'ingredient_key'         => $clean_key,
		'unit'                   => $ingredient ? $ingredient['unit'] : '',
		'reference_price'        => null,
		'confidence'             => 'low',
		'needs_review'           => true,
		'review_reasons'         => array(),
		'brands'                 => array(),
		'recommended_brand_ids'  => array(),
		'valid_sample_count'     => 0,
		'source_count'           => 0,
		'excluded_observations'  => array(),
		'review_observations'    => array(),
		'oldest_observation'     => null,
		'latest_observation'     => null,
	);

	if ( null === $ingredient ) {
		foreach ( array_values( $observations ) as $idx => $obs ) {
			$base_output['excluded_observations'][] = sp_agg_flag_record( $obs, $idx, 'invalid_ingredient_key' );
		}
		$base_output['review_reasons'] = array( 'invalid_ingredient_key', 'no_valid_observations', 'low_confidence' );
		return $base_output;
	}

	$expected_unit         = $ingredient['unit'];
	$excluded_observations = array();
	$review_observations   = array();
	$dedup_candidates      = array();

	// 1. Validate individual observations.
	foreach ( array_values( $observations ) as $idx => $obs ) {
		$validated = sp_agg_validate_observation( $obs, $idx, $clean_key, $expected_unit, $config );
		if ( 'excluded' === $validated['status'] ) {
			$excluded_observations[] = $validated['record'];
		} elseif ( 'review_only' === $validated['status'] ) {
			$review_observations[] = $validated['record'];
		} else {
			$dedup_candidates[] = $validated['normalized'];
		}

		// Failed checks after trusted identity and timestamp validation still indicate a newer
		// observation; keep a blocking event so an older price cannot silently reappear.
		$blocking_reasons = array( 'invalid_availability_flag', 'unverified_regular_price', 'incompatible_unit', 'invalid_package_price', 'invalid_package_quantity', 'invalid_computed_unit_price', 'invalid_unit_price', 'unit_price_mismatch' );
		$reason = $validated['record']['reason'] ?? '';
		if ( in_array( $validated['status'], array( 'excluded', 'review_only' ), true ) && in_array( $reason, $blocking_reasons, true ) ) {
			$ts = sp_agg_parse_timestamp( $obs['observed_at'] );
			$source = strtolower( trim( $obs['source'] ) );
			$pid = trim( (string) $obs['product_id'] );
			$dedup_candidates[] = array(
				'index' => $idx, 'dedup_key' => $source . '::' . $pid,
				'product_id' => $pid, 'source' => $source, 'ingredient_key' => $clean_key,
				'available' => false, 'observed_ts' => $ts['ts'], 'observed_at' => $ts['iso'],
				'raw' => $obs, 'invalid_blocker' => true,
			);
		}
	}

	// 2. Deduplicate by (source + product_id) respecting latest timestamp and unavailability tombstones.
	$deduplicated = sp_agg_deduplicate_observations( $dedup_candidates, $excluded_observations, $review_observations );

	// 3. Filter out unknown, unverified, or conflicting brand mappings into review_observations.
	$brand_eligible = sp_agg_filter_brand_eligibility( $deduplicated, $review_observations );

	if ( empty( $brand_eligible ) ) {
		$reasons = array( 'no_valid_observations', 'insufficient_samples', 'low_confidence' );
		if ( ! empty( $review_observations ) ) {
			$reasons[] = 'observations_held_for_review';
		}
		$base_output['review_reasons']        = array_values( array_unique( $reasons ) );
		$base_output['excluded_observations'] = $excluded_observations;
		$base_output['review_observations']   = $review_observations;
		return $base_output;
	}

	// Group eligible observations by canonical brand_id.
	$grouped_by_brand = array();
	foreach ( $brand_eligible as $item ) {
		$grouped_by_brand[ $item['brand_id'] ][] = $item;
	}
	ksort( $grouped_by_brand, SORT_STRING );

	$brands_internal    = array();
	$all_kept_samples   = array();
	$global_sources_map = array();
	$had_conflict_pair  = false;

	// 4. Per-brand outlier filtering + Stage 1 (per-store median) + Stage 2 (cross-store brand median).
	foreach ( $grouped_by_brand as $brand_id => $brand_items ) {
		$processed = sp_agg_process_brand_observations( $brand_items, $config );

		foreach ( $processed['excluded'] as $ex_rec ) {
			$excluded_observations[] = $ex_rec;
		}
		foreach ( $processed['review_items'] as $rev_rec ) {
			$review_observations[] = $rev_rec;
		}
		if ( in_array( 'conflicting_observations', $processed['group_flags'], true ) ) {
			$had_conflict_pair = true;
		}

		if ( empty( $processed['by_source'] ) ) {
			continue;
		}

		$surviving              = array();
		$exact_source_medians   = array();
		$rounded_source_medians = array();

		foreach ( $processed['by_source'] as $src => $src_items ) {
			usort(
				$src_items,
				static function ( array $a, array $b ): int {
					return strcmp( $a['product_id'], $b['product_id'] );
				}
			);
			$src_prices = array();
			foreach ( $src_items as $s_it ) {
				$src_prices[]       = $s_it['unit_price'];
				$surviving[]        = $s_it;
				$all_kept_samples[] = $s_it;
			}
			$global_sources_map[ $src ]     = true;
			$med                            = sp_agg_median( $src_prices );
			$exact_source_medians[ $src ]   = $med;
			$rounded_source_medians[ $src ] = (int) round( $med );
		}

		// Stage 2: Exact median across distinct stores for this brand.
		$exact_brand_price = sp_agg_median( array_values( $exact_source_medians ) );

		$quality = sp_agg_evaluate_brand_quality(
			$exact_brand_price,
			$exact_source_medians,
			$surviving,
			$processed['group_flags'],
			$config
		);

		$previous = sp_agg_parse_float( $options['previous_brand_prices'][ $brand_id ] ?? null );
		if ( $previous > 0 && abs( $exact_brand_price - $previous ) / $previous > $config['price_change_review_threshold'] ) {
			$quality['needs_review'] = true;
			$quality['review_reasons'][] = 'large_price_change_from_previous';
		}

		$unit_prices = array_column( $surviving, 'unit_price' );
		$latest_ts   = PHP_INT_MIN;
		$latest_iso  = null;
		foreach ( $surviving as $s ) {
			if ( $s['observed_ts'] > $latest_ts ) {
				$latest_ts  = $s['observed_ts'];
				$latest_iso = $s['observed_at'];
			}
		}

		$brands_internal[ $brand_id ] = array(
			'brand_id'           => $brand_id,
			'brand_name'         => $surviving[0]['brand_name'],
			'price'              => (int) round( $exact_brand_price ),
			'confidence'         => $quality['confidence'],
			'needs_review'       => $quality['needs_review'],
			'review_reasons'     => $quality['review_reasons'],
			'sample_count'       => count( $surviving ),
			'source_count'       => count( $exact_source_medians ),
			'source_prices'      => $rounded_source_medians,
			'samples'            => array_map( 'sp_agg_format_sample', $surviving ),
			'min_price'          => (int) round( min( $unit_prices ) ),
			'max_price'          => (int) round( max( $unit_prices ) ),
			'latest_observation' => $latest_iso,
			'_exact_price'       => $exact_brand_price,
			'_exact_src_prices'  => $exact_source_medians,
			'_latest_ts'         => $latest_ts,
		);
	}

	if ( empty( $brands_internal ) || empty( $all_kept_samples ) ) {
		$reasons = array( 'no_valid_observations', 'insufficient_samples', 'low_confidence' );
		if ( $had_conflict_pair ) {
			$reasons[] = 'conflicting_observations';
		}
		if ( ! empty( $review_observations ) ) {
			$reasons[] = 'observations_held_for_review';
		}
		$base_output['review_reasons']        = array_values( array_unique( $reasons ) );
		$base_output['excluded_observations'] = $excluded_observations;
		$base_output['review_observations']   = $review_observations;
		return $base_output;
	}

	// 5. Stage 3: Exact median across valid brands (equal brand weight), rounded only at final output.
	$exact_brand_prices = array();
	foreach ( $brands_internal as $b ) {
		$exact_brand_prices[] = $b['_exact_price'];
	}
	$exact_reference_price = sp_agg_median( $exact_brand_prices );
	$rounded_reference     = (int) round( $exact_reference_price );

	$oldest_ts  = PHP_INT_MAX;
	$oldest_iso = null;
	$latest_ts  = PHP_INT_MIN;
	$latest_iso = null;
	foreach ( $all_kept_samples as $s ) {
		if ( $s['observed_ts'] < $oldest_ts ) {
			$oldest_ts  = $s['observed_ts'];
			$oldest_iso = $s['observed_at'];
		}
		if ( $s['observed_ts'] > $latest_ts ) {
			$latest_ts  = $s['observed_ts'];
			$latest_iso = $s['observed_at'];
		}
	}

	$valid_sample_count = count( $all_kept_samples );
	$total_source_count = count( $global_sources_map );

	// 6. Overall reference confidence and mandatory admin review flags.
	$ref_review_reasons = array();
	foreach ( $brands_internal as $brand ) {
		foreach ( array( 'high_price_dispersion', 'high_inter_source_spread' ) as $reason ) {
			if ( in_array( $reason, $brand['review_reasons'], true ) ) {
				$ref_review_reasons[] = $reason;
			}
		}
	}

	if ( $valid_sample_count < 3 ) {
		$ref_review_reasons[] = 'insufficient_samples';
	}

	if ( null !== $config['previous_price'] && $config['previous_price'] > 0.0 ) {
		$change_ratio = abs( $exact_reference_price - $config['previous_price'] ) / $config['previous_price'];
		if ( $change_ratio > $config['price_change_review_threshold'] ) {
			$ref_review_reasons[] = 'large_price_change_from_previous';
		}
	}

	if ( $total_source_count >= 2 && $exact_reference_price > 0.0 ) {
		$source_brand_medians = array();
		foreach ( $brands_internal as $b ) {
			foreach ( $b['_exact_src_prices'] as $src => $sp ) {
				$source_brand_medians[ $src ][] = $sp;
			}
		}
		$source_level_medians = array();
		foreach ( $source_brand_medians as $src => $vals ) {
			$source_level_medians[ $src ] = sp_agg_median( $vals );
		}
		if ( count( $source_level_medians ) >= 2 ) {
			$inter_store_spread = ( max( $source_level_medians ) - min( $source_level_medians ) ) / $exact_reference_price;
			if ( $inter_store_spread > $config['source_spread_review_threshold'] ) {
				$ref_review_reasons[] = 'high_inter_source_spread';
			}
		}
	}

	if ( count( $exact_brand_prices ) >= 2 && $exact_reference_price > 0.0 ) {
		$brand_range_ratio = ( max( $exact_brand_prices ) - min( $exact_brand_prices ) ) / $exact_reference_price;
		if ( $brand_range_ratio > ( $config['dispersion_review_threshold'] * 1.6 ) ) {
			$ref_review_reasons[] = 'high_brand_price_dispersion';
		}
	} elseif ( 1 === count( $brands_internal ) ) {
		$only_brand = reset( $brands_internal );
		if ( in_array( 'high_price_dispersion', $only_brand['review_reasons'], true ) ) {
			$ref_review_reasons[] = 'high_price_dispersion';
		}
	}

	if ( $had_conflict_pair ) {
		$ref_review_reasons[] = 'conflicting_observations';
	}

	foreach ( $review_observations as $ro ) {
		if ( in_array( $ro['reason'], array( 'conflicting_timestamp', 'conflicting_store_prices', 'unit_price_mismatch', 'brand_name_conflict', 'conflicting_pair_uncertain' ), true ) ) {
			$ref_review_reasons[] = 'contradictory_observations_detected';
			break;
		}
	}

	$any_medium_brand_conf = false;
	foreach ( $all_kept_samples as $s ) {
		if ( 'high' !== $s['brand_confidence'] ) {
			$any_medium_brand_conf = true;
			break;
		}
	}
	$age_ratio = $config['max_age_seconds'] > 0 ? ( $config['now_ts'] - $latest_ts ) / $config['max_age_seconds'] : 0.0;

	if (
		$valid_sample_count < 3
		|| in_array( 'high_inter_source_spread', $ref_review_reasons, true )
		|| in_array( 'high_brand_price_dispersion', $ref_review_reasons, true )
		|| in_array( 'high_price_dispersion', $ref_review_reasons, true )
		|| in_array( 'contradictory_observations_detected', $ref_review_reasons, true )
		|| in_array( 'conflicting_observations', $ref_review_reasons, true )
	) {
		$ref_confidence = 'low';
	} elseif (
		$total_source_count >= 2
		&& $valid_sample_count >= 3
		&& ! $any_medium_brand_conf
		&& $age_ratio <= 0.75
	) {
		$ref_confidence = 'high';
	} else {
		// Single store or medium brand confidence or older data -> capped at 'medium'.
		$ref_confidence = 'medium';
	}

	if ( 'low' === $ref_confidence && ! in_array( 'low_confidence', $ref_review_reasons, true ) ) {
		$ref_review_reasons[] = 'low_confidence';
	}

	$ref_review_reasons = array_values( array_unique( $ref_review_reasons ) );
	$ref_needs_review   = ! empty( $ref_review_reasons );

	// 7. Brand ranking (top 3 valid brands, never by cheapest price) and cleanup of internal fields.
	$recommended_brand_ids = sp_agg_rank_brands( $brands_internal, $config['max_recommended_brands'] );

	$public_brands = array();
	foreach ( $brands_internal as $brand_id => $b ) {
		unset( $b['_exact_price'], $b['_exact_src_prices'], $b['_latest_ts'] );
		$public_brands[ $brand_id ] = $b;
	}

	return array(
		'ingredient_key'         => $clean_key,
		'unit'                   => $expected_unit,
		'reference_price'        => $rounded_reference > 0 ? $rounded_reference : null,
		'confidence'             => $ref_confidence,
		'needs_review'           => $ref_needs_review,
		'review_reasons'         => $ref_review_reasons,
		'brands'                 => $public_brands,
		'recommended_brand_ids'  => $recommended_brand_ids,
		'valid_sample_count'     => $valid_sample_count,
		'source_count'           => $total_source_count,
		'excluded_observations'  => $excluded_observations,
		'review_observations'    => $review_observations,
		'oldest_observation'     => $oldest_iso,
		'latest_observation'     => $latest_iso,
	);
}