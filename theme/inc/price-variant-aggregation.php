<?php
/**
 * Soodpaz Phase 6B — Variant-Aware Price Aggregation Engine.
 *
 * Connects the deterministic Persian food variant classifier (`sp_classify_ingredient_variant`)
 * to the three-stage statistical pricing engine (`sp_aggregate_ingredient_prices`) so financially
 * distinct product variants remain separated instead of blending into a single reference price.
 *
 * Architectural design:
 * - Pure deterministic PHP 8+: no database operations, no HTTP requests, no WordPress hooks,
 *   no external dependencies, and no input mutation.
 * - Global deduplication before variant grouping: observations for `(source, product_id)` resolve
 *   to their newest valid timestamp across the ingredient stream first, so out-of-stock tombstones
 *   (`available === false`), unverified promotional shifts, or reclassified titles suppress older
 *   prices instead of leaving stale observations in a previous variant bucket.
 * - Deterministic compatibility grouping: constructs `compatibility_key` from `variant_id` and
 *   financially relevant attributes while keeping package size and brand identity independent.
 * - Unknown-attribute isolation: unknown financially relevant attributes (such as unspecified cocoa %,
 *   unspecified chocolate formulation, unspecified milk/yogurt fat level, or unspecified butter/rice origin)
 *   stay isolated in review-flagged compatibility groups rather than merging into known variants.
 * - Geographic scope isolation: prevents blending prices across different cities or mixing city-verified
 *   observations with unverified/unknown geographic scopes.
 * - No automatic cheapest-variant or price-based default selection; internal audit trails stay separated.
 *
 * @package Soodpaz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'sp_aggregate_ingredient_prices' ) && file_exists( __DIR__ . '/price-aggregation.php' ) ) {
	require_once __DIR__ . '/price-aggregation.php';
}

if ( ! function_exists( 'sp_classify_ingredient_variant' ) && file_exists( __DIR__ . '/price-variants.php' ) ) {
	require_once __DIR__ . '/price-variants.php';
}

/**
 * Check whether a source identifier is prohibited from automatic retail pricing
 * (price comparison aggregators, municipal fruit/vegetable tariffs, or wholesale sources).
 *
 * @param string              $source_id Normalized source slug.
 * @param array<string,mixed> $raw_obs   Raw observation array.
 * @return bool True if prohibited.
 */
function sp_vagg_is_prohibited_source( string $source_id, array $raw_obs = array() ): bool {
	if ( function_exists( 'sp_adapter_is_prohibited_source' ) ) {
		return sp_adapter_is_prohibited_source(
			$source_id,
			array(
				'url'         => isset( $raw_obs['url'] ) && is_string( $raw_obs['url'] ) ? $raw_obs['url'] : '',
				'source_type' => isset( $raw_obs['source_type'] ) && is_string( $raw_obs['source_type'] ) ? $raw_obs['source_type'] : '',
			)
		);
	}

	$norm = strtolower( trim( $source_id ) );
	if ( '' === $norm ) {
		return true;
	}

	foreach ( array( 'torob', 'emalls', 'mayadin', 'meydan', 'tarobar', 'municipal', 'wholesale', 'omdeh', 'b2b', 'aggregator', 'lowest_price' ) as $banned ) {
		if ( false !== strpos( $norm, $banned ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Canonicalize a city name (Persian or Latin) for geographic scope comparison without fabricating defaults.
 *
 * @param mixed $raw_city Candidate city string.
 * @return string|null Canonical lowercase city identifier or null when empty/non-string.
 */
function sp_vagg_canonicalize_city( $raw_city ): ?string {
	if ( ! is_string( $raw_city ) ) {
		return null;
	}
	if ( function_exists( 'sp_snapp_canonicalize_city' ) ) {
		return sp_snapp_canonicalize_city( $raw_city );
	}

	$norm = function_exists( 'sp_var_normalize_text' )
		? strtolower( sp_var_normalize_text( $raw_city ) )
		: strtolower( trim( $raw_city ) );
	if ( '' === $norm ) {
		return null;
	}

	$map = array(
		'تهران'   => 'tehran',
		'tehran'  => 'tehran',
		'کرج'     => 'karaj',
		'karaj'   => 'karaj',
		'اصفهان'  => 'isfahan',
		'isfahan' => 'isfahan',
		'esfahan' => 'isfahan',
		'مشهد'    => 'mashhad',
		'mashhad' => 'mashhad',
		'شیراز'   => 'shiraz',
		'shiraz'  => 'shiraz',
		'تبریز'   => 'tabriz',
		'tabriz'  => 'tabriz',
		'قم'      => 'qom',
		'qom'     => 'qom',
		'اهواز'   => 'ahvaz',
		'ahvaz'   => 'ahvaz',
		'رشت'     => 'rasht',
		'rasht'   => 'rasht',
		'یزد'     => 'yazd',
		'yazd'    => 'yazd',
		'کرمان'   => 'kerman',
		'kerman'  => 'kerman',
		'همدان'   => 'hamedan',
		'hamedan' => 'hamedan',
		'ساری'    => 'sari',
		'sari'    => 'sari',
	);

	return $map[ $norm ] ?? $norm;
}

/**
 * Extract geographic scope metadata from a raw observation without fabricating missing locations.
 *
 * Inspects optional `location` (`['city' => ..., 'verified' => ...]`), `city`, or `geographic_scope` fields.
 *
 * @param array<string,mixed> $raw_obs Raw observation record.
 * @return array{city:?string, raw_city:?string, verified:bool, conflict:bool}
 */
function sp_vagg_extract_observation_location( array $raw_obs ): array {
	$cities   = array();
	$raw_city = null;
	$verified = false;

	if ( isset( $raw_obs['location'] ) && is_array( $raw_obs['location'] ) ) {
		$loc = $raw_obs['location'];
		if ( isset( $loc['city'] ) && is_string( $loc['city'] ) && '' !== trim( $loc['city'] ) ) {
			$c = sp_vagg_canonicalize_city( $loc['city'] );
			if ( null !== $c ) {
				$cities[ $c ] = true;
				$raw_city     = trim( $loc['city'] );
				$verified     = true === ( $loc['verified'] ?? false );
			}
		}
	}

	if ( isset( $raw_obs['city'] ) && is_string( $raw_obs['city'] ) && '' !== trim( $raw_obs['city'] ) ) {
		$c = sp_vagg_canonicalize_city( $raw_obs['city'] );
		if ( null !== $c ) {
			$cities[ $c ] = true;
			if ( null === $raw_city ) {
				$raw_city = trim( $raw_obs['city'] );
				$verified = false;
			}
		}
	}

	if ( isset( $raw_obs['geographic_scope'] ) && is_string( $raw_obs['geographic_scope'] ) && '' !== trim( $raw_obs['geographic_scope'] ) ) {
		$c = sp_vagg_canonicalize_city( $raw_obs['geographic_scope'] );
		if ( null !== $c ) {
			$cities[ $c ] = true;
			if ( null === $raw_city ) {
				$raw_city = trim( $raw_obs['geographic_scope'] );
				$verified = false;
			}
		}
	}

	if ( count( $cities ) > 1 ) {
		return array(
			'city'     => null,
			'raw_city' => $raw_city,
			'verified' => false,
			'conflict' => true,
		);
	}

	$only_city = ! empty( $cities ) ? (string) array_key_first( $cities ) : null;

	return array(
		'city'     => $only_city,
		'raw_city' => $raw_city,
		'verified' => null !== $only_city && $verified,
		'conflict' => false,
	);
}

/**
 * Validate product identity and temporal bounds of an observation before global deduplication.
 *
 * Performing identity + timestamp validation prior to global `(source, product_id)` deduplication
 * ensures that a newer observation of an existing product — even when that newer observation is
 * out of stock, unverified on promotion, invalid in price/unit, or reclassified to an excluded variant —
 * supersedes older observations of the same `(source, product_id)` instead of reviving stale prices.
 *
 * @param mixed               $obs          Raw observation candidate.
 * @param int                 $index        Original input index.
 * @param string              $expected_key Target ingredient key.
 * @param array<string,mixed> $config       Normalized Phase 2 engine configuration.
 * @return array{status:string, record?:array<string,mixed>, envelope?:array<string,mixed>}
 */
function sp_vagg_validate_identity_and_time(
	$obs,
	int $index,
	string $expected_key,
	array $config
): array {
	if ( ! is_array( $obs ) ) {
		return array(
			'status' => 'excluded',
			'record' => sp_agg_flag_record( $obs, $index, 'invalid_observation_format' ),
		);
	}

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

	$source = isset( $obs['source'] ) && is_string( $obs['source'] ) ? strtolower( trim( $obs['source'] ) ) : '';
	if ( '' === $source || ! preg_match( '/^[a-z0-9][a-z0-9_-]{1,63}$/', $source ) ) {
		return array(
			'status' => 'excluded',
			'record' => sp_agg_flag_record( $obs, $index, 'invalid_source' ),
		);
	}
	if ( sp_vagg_is_prohibited_source( $source, $obs ) ) {
		return array(
			'status' => 'excluded',
			'record' => sp_agg_flag_record( $obs, $index, 'prohibited_price_source' ),
		);
	}
	if ( is_array( $config['allowed_sources'] ) && ! isset( $config['allowed_sources'][ $source ] ) ) {
		return array(
			'status' => 'excluded',
			'record' => sp_agg_flag_record( $obs, $index, 'disallowed_source' ),
		);
	}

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
		|| ( preg_match( '/^(?:0+|-[0-9]+)$/D', $product_id ) )
	) {
		return array(
			'status' => 'excluded',
			'record' => sp_agg_flag_record( $obs, $index, 'invalid_product_id' ),
		);
	}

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

	// Validate stock after deduplication so an invalid newer record blocks stale prices.

	return array(
		'status'   => 'candidate',
		'envelope' => array(
			'index'       => $index,
			'dedup_key'   => $source . '::' . $product_id,
			'source'      => $source,
			'product_id'  => $product_id,
			'available'   => is_bool( $obs['available'] ?? null ) ? $obs['available'] : null,
			'observed_ts' => $parsed_ts['ts'],
			'observed_at' => $parsed_ts['iso'],
			'raw'         => $obs,
		),
	);
}

/**
 * Globally deduplicate identity-validated envelopes by `(source, product_id)` before variant classification.
 *
 * Rules:
 * 1. Resolves each `(source, product_id)` to the observation with the latest `observed_ts`
 *    (ties broken conservatively in favor of unavailability, conflicting available offers held for review).
 * 2. If the latest observation is unavailable (`available === false`), all older in-stock observations of
 *    that product are suppressed (`superseded_by_unavailable_observation`) and the tombstone is excluded.
 * 3. If a product changed title/variant or became an unverified discount at a newer timestamp, the older
 *    observation is superseded here and cannot revive its stale price in an old variant group.
 *
 * @param array<int,array<string,mixed>> $envelopes Identity-validated observation envelopes.
 * @param array<int,array<string,mixed>> $excluded  Reference to global excluded_observations list.
 * @return array<int,array<string,mixed>> Surviving latest available envelopes.
 */
function sp_vagg_deduplicate_globally( array $envelopes, array &$excluded, array &$review ): array {
	$by_product = array();
	foreach ( $envelopes as $env ) {
		$by_product[ $env['dedup_key'] ][] = $env;
	}

	ksort( $by_product, SORT_STRING );
	$survivors = array();
	foreach ( $by_product as $group ) {
		usort(
			$group,
			static function ( array $a, array $b ): int {
				if ( $a['observed_ts'] !== $b['observed_ts'] ) {
					return $b['observed_ts'] <=> $a['observed_ts'];
				}
				if ( $a['available'] !== $b['available'] ) {
					return ( $a['available'] === false ? 0 : ( null === $a['available'] ? 1 : 2 ) ) <=> ( $b['available'] === false ? 0 : ( null === $b['available'] ? 1 : 2 ) );
				}
				return $b['index'] <=> $a['index'];
			}
		);

		$winner = $group[0];
		// Equal timestamps cannot establish which price or classification is current.
		if ( $winner['available'] ) {
			$first = $winner['raw'];
			ksort( $first );
			foreach ( $group as $candidate ) {
				if ( $candidate['observed_ts'] !== $winner['observed_ts'] ) {
					break;
				}
				$other = $candidate['raw'];
				ksort( $other );
				if ( $first !== $other ) {
					foreach ( $group as $row ) {
						if ( $row['observed_ts'] === $winner['observed_ts'] ) {
							$review[] = sp_agg_flag_record( $row['raw'], $row['index'], 'conflicting_timestamp' );
						} else {
							$excluded[] = sp_agg_flag_record( $row['raw'], $row['index'], 'duplicate_product_older_observation' );
						}
					}
					continue 2;
				}
			}
		}
		$count  = count( $group );
		for ( $i = 1; $i < $count; $i++ ) {
			$older      = $group[ $i ];
			$reason     = ( false === $winner['available'] )
				? 'superseded_by_unavailable_observation'
				: 'duplicate_product_older_observation';
			$excluded[] = sp_agg_flag_record(
				$older['raw'],
				$older['index'],
				$reason,
				array( 'latest_observed_at' => $winner['observed_at'] )
			);
		}

		if ( null === $winner['available'] ) {
			$excluded[] = sp_agg_flag_record( $winner['raw'], $winner['index'], 'invalid_availability_flag' );
			continue;
		}
		if ( false === $winner['available'] ) {
			$excluded[] = sp_agg_flag_record( $winner['raw'], $winner['index'], 'product_unavailable' );
			continue;
		}

		$survivors[] = $winner;
	}

	return $survivors;
}

/**
 * Enforce geographic scope consistency across surviving observations.
 *
 * Prevents blending prices across different cities or mixing city-verified observations
 * with observations of unknown geographic scope.
 *
 * @param array<int,array<string,mixed>> $envelopes      Surviving available envelopes.
 * @param array<string,mixed>            $options        Caller options (`expected_city` / `reference_city`).
 * @param array<int,array<string,mixed>> $excluded       Reference to global excluded_observations list.
 * @param array<int,string>              $global_reasons Reference to top-level review_reasons.
 * @return array{survivors:array<int,array<string,mixed>>, scope:?string}
 */
function sp_vagg_filter_geographic_scope(
	array $envelopes,
	array $options,
	array &$excluded,
	array &$global_reasons
): array {
	$expected_raw  = $options['expected_city'] ?? ( $options['reference_city'] ?? null );
	$expected_city = sp_vagg_canonicalize_city( $expected_raw );

	// Mode A: Explicit reference city requested by caller.
	if ( null !== $expected_city ) {
		$kept = array();
		foreach ( $envelopes as $env ) {
			$loc = sp_vagg_extract_observation_location( $env['raw'] );
			if ( $loc['conflict'] ) {
				$excluded[]       = sp_agg_flag_record( $env['raw'], $env['index'], 'geographic_scope_conflict' );
				$global_reasons[] = 'geographic_scope_conflict';
				continue;
			}
			if ( null === $loc['city'] || ! $loc['verified'] ) {
				$excluded[]       = sp_agg_flag_record(
					$env['raw'],
					$env['index'],
					'unverified_geographic_scope',
					array( 'expected_city' => $expected_city )
				);
				$global_reasons[] = 'unverified_geographic_scope';
				continue;
			}
			if ( $loc['city'] !== $expected_city ) {
				$excluded[]       = sp_agg_flag_record(
					$env['raw'],
					$env['index'],
					'geographic_scope_conflict',
					array(
						'expected_city' => $expected_city,
						'actual_city'   => $loc['city'],
					)
				);
				$global_reasons[] = 'geographic_scope_conflict';
				continue;
			}
			$env['geographic_scope'] = $expected_city;
			$kept[]                  = $env;
		}
		return array(
			'survivors' => $kept,
			'scope'     => $expected_city,
		);
	}

	// Mode B: No explicit reference city passed — verify the dataset does not mix distinct geographic scopes.
	$annotated       = array();
	$distinct_cities = array();
	$has_unspecified = false;
	$has_unverified  = false;

	foreach ( $envelopes as $env ) {
		$loc = sp_vagg_extract_observation_location( $env['raw'] );
		if ( $loc['conflict'] ) {
			$excluded[]       = sp_agg_flag_record( $env['raw'], $env['index'], 'geographic_scope_conflict' );
			$global_reasons[] = 'geographic_scope_conflict';
			continue;
		}
		if ( null === $loc['city'] ) {
			$has_unspecified = true;
		} else {
			$distinct_cities[ $loc['city'] ] = true;
			if ( ! $loc['verified'] ) {
				$has_unverified = true;
			}
		}
		$env['_loc'] = $loc;
		$annotated[] = $env;
	}

	if ( empty( $annotated ) ) {
		return array(
			'survivors' => array(),
			'scope'     => null,
		);
	}

	// Standard 15-field observations with no location tags share a uniform unspecified scope.
	if ( empty( $distinct_cities ) ) {
		foreach ( $annotated as &$env ) {
			unset( $env['_loc'] );
			$env['geographic_scope'] = null;
		}
		unset( $env );
		return array(
			'survivors' => $annotated,
			'scope'     => null,
		);
	}

	// Multiple distinct cities or mixing city-tagged and untagged/unverified observations in one run is blocked.
	if ( count( $distinct_cities ) > 1 || $has_unspecified || $has_unverified ) {
		$global_reasons[] = 'geographic_scope_conflict';
		foreach ( $annotated as $env ) {
			$loc        = $env['_loc'];
			$reason     = ( count( $distinct_cities ) > 1 )
				? 'geographic_scope_conflict'
				: 'mixed_verified_and_unknown_geographic_scope';
			$excluded[] = sp_agg_flag_record(
				$env['raw'],
				$env['index'],
				$reason,
				array(
					'detected_cities'  => array_keys( $distinct_cities ),
					'observation_city' => $loc['city'],
				)
			);
		}
		return array(
			'survivors' => array(),
			'scope'     => null,
		);
	}

	$single_city = (string) array_key_first( $distinct_cities );
	foreach ( $annotated as &$env ) {
		unset( $env['_loc'] );
		$env['geographic_scope'] = $single_city;
	}
	unset( $env );

	return array(
		'survivors' => $annotated,
		'scope'     => $single_city,
	);
}

/**
 * Extract clean structured metadata from a raw observation to pass into `sp_classify_ingredient_variant()`.
 *
 * @param array<string,mixed> $raw_obs Raw observation record.
 * @return array<string,mixed>
 */
function sp_vagg_extract_classifier_metadata( array $raw_obs ): array {
	$meta = array();
	if ( isset( $raw_obs['variant_metadata'] ) && is_array( $raw_obs['variant_metadata'] ) ) {
		$meta = $raw_obs['variant_metadata'];
	}
	foreach ( array( 'brand_name', 'category', 'subcategory', 'type', 'description', 'tags', 'fat_percent', 'cocoa_percent', 'grade' ) as $key ) {
		if ( ! array_key_exists( $key, $meta ) && array_key_exists( $key, $raw_obs ) && null !== $raw_obs[ $key ] ) {
			$meta[ $key ] = $raw_obs[ $key ];
		}
	}
	return $meta;
}

/**
 * Build a deterministic compatibility group descriptor from a Phase 6A variant classification result.
 *
 * Design rules:
 * - Package size tokens (`detected_package_tokens`) are removed so 100g, 250g, and 1kg packages of the
 *   same variant merge after unit normalization.
 * - Brand identity is excluded from `compatibility_key`, keeping brand and variant independent.
 * - Financially relevant attributes (`cocoa_percent`, `formulation`, `application`, `fat_level`,
 *   `origin`, `salt_level`, `dairy_source`, `usage_type`, `oil_category`, `refinement`, `cheese_type`,
 *   `milk_source`, `is_premium`, `production_type`, `size`, `texture_style`) are encoded explicitly.
 * - Unknown financially relevant attributes encode as `'unknown'` in `compatibility_key` so they do not
 *   merge into known variants, and flag `unknown_financial_attribute => true`.
 *
 * @param string              $ingredient_key Canonical Soodpaz ingredient key.
 * @param array<string,mixed> $classification Output of `sp_classify_ingredient_variant()`.
 * @return array{
 *     compatibility_key: string,
 *     variant_id: string,
 *     variant_name_fa: string,
 *     attributes: array<string,mixed>,
 *     unknown_financial_attribute: bool,
 *     unknown_attribute_reasons: array<int,string>
 * }
 */
function sp_vagg_build_compatibility_group( string $ingredient_key, array $classification ): array {
	$variant_id      = (string) ( $classification['variant_id'] ?? ( $ingredient_key . '_unspecified' ) );
	$variant_name_fa = (string) ( $classification['variant_name_fa'] ?? $variant_id );
	$attrs           = isset( $classification['attributes'] ) && is_array( $classification['attributes'] )
		? $classification['attributes']
		: array();

	// Strip per-package size tokens from group-level variant attributes so package size never splits variants.
	unset( $attrs['detected_package_tokens'] );

	$fmt_token = static function ( $val ): string {
		if ( null === $val || '' === $val ) {
			return 'unknown';
		}
		if ( is_bool( $val ) ) {
			return $val ? 'true' : 'false';
		}
		if ( is_int( $val ) || is_float( $val ) ) {
			return (string) $val;
		}
		if ( is_string( $val ) ) {
			$clean = strtolower( trim( $val ) );
			return '' === $clean ? 'unknown' : $clean;
		}
		return 'unknown';
	};

	$segments        = array( $variant_id );
	$unknown_reasons = array();
	$label_extras    = array();

	switch ( $ingredient_key ) {
		case 'milk':
			$fat        = $fmt_token( $attrs['fat_level'] ?? 'unknown' );
			$segments[] = 'fat:' . $fat;
			if ( 'unknown' === $fat ) {
				$unknown_reasons[] = 'unknown_milk_fat_level';
			}
			$attrs['fat_level'] = $fat;
			break;

		case 'butter':
		case 'margarine':
			$origin     = $fmt_token( $attrs['origin'] ?? 'unknown' );
			$salt       = $fmt_token( $attrs['salt_level'] ?? 'unknown' );
			$fat_r      = $fmt_token( $attrs['fat_reduction'] ?? 'unknown' );
			$segments[] = 'origin:' . $origin;
			$segments[] = 'salt:' . $salt;
			$segments[] = 'fat_red:' . $fat_r;
			if ( 'unknown' === $origin ) {
				$unknown_reasons[] = 'unknown_butter_origin';
			}
			break;

		case 'cream':
		case 'freshcream':
			$usage      = $fmt_token( $attrs['usage_type'] ?? 'unknown' );
			$dairy      = $fmt_token( $attrs['dairy_source'] ?? 'unknown' );
			$segments[] = 'usage:' . $usage;
			$segments[] = 'dairy:' . $dairy;
			if ( 'unknown' === $usage ) {
				$unknown_reasons[] = 'unknown_cream_usage_type';
			}
			if ( 'pastry' === $usage && 'unknown' === $dairy ) {
				$unknown_reasons[] = 'unknown_pastry_cream_dairy_source';
			}
			break;

		case 'chocolate':
		case 'whitechoc':
			$ch_type = $fmt_token( $attrs['chocolate_type'] ?? 'unknown' );
			$form    = $fmt_token( $attrs['formulation'] ?? 'unknown' );
			$app     = $fmt_token( $attrs['application'] ?? 'unknown' );
			$cocoa   = $fmt_token( $attrs['cocoa_percent'] ?? null );

			$segments[] = 'type:' . $ch_type;
			$segments[] = 'formulation:' . $form;
			$segments[] = 'cocoa:' . $cocoa;
			$segments[] = 'app:' . $app;

			if ( 'unknown' === $ch_type ) {
				$unknown_reasons[] = 'unknown_chocolate_type';
			}
			if ( 'unknown' === $form ) {
				$unknown_reasons[] = 'unknown_chocolate_formulation';
			}
			if ( 'dark' === $ch_type && 'unknown' === $cocoa ) {
				$unknown_reasons[] = 'unknown_dark_chocolate_cocoa_percent';
			}
			if ( 'unknown' !== $cocoa ) {
				$label_extras[] = $cocoa . '%';
			}
			break;

		case 'flour':
			$fl_type    = $fmt_token( $attrs['flour_type'] ?? 'unknown' );
			$bran       = $fmt_token( $attrs['bran_status'] ?? 'unknown' );
			$segments[] = 'type:' . $fl_type;
			$segments[] = 'bran:' . $bran;
			if ( 'unknown' === $fl_type ) {
				$unknown_reasons[] = 'unknown_flour_type';
			}
			break;

		case 'oil':
		case 'solidoil':
			$cat        = $fmt_token( $attrs['oil_category'] ?? 'unknown' );
			$state      = $fmt_token( $attrs['physical_state'] ?? 'unknown' );
			$ref        = $fmt_token( $attrs['refinement'] ?? 'unknown' );
			$segments[] = 'cat:' . $cat;
			$segments[] = 'state:' . $state;
			if ( 'olive' === $cat ) {
				$segments[] = 'ref:' . $ref;
			}
			if ( 'unknown' === $cat ) {
				$unknown_reasons[] = 'unknown_oil_category';
			}
			break;

		case 'cheese':
		case 'whitecheese':
		case 'creamcheese':
		case 'mascarpone':
			$ch_t       = $fmt_token( $attrs['cheese_type'] ?? 'unknown' );
			$m_src      = $fmt_token( $attrs['milk_source'] ?? 'unknown' );
			$segments[] = 'type:' . $ch_t;
			if ( 'sheep' === $m_src || 'goat' === $m_src ) {
				$segments[] = 'milk:' . $m_src;
			}
			if ( 'unknown' === $ch_t ) {
				$unknown_reasons[] = 'unknown_cheese_type';
			}
			break;

		case 'rice':
			$orig       = $fmt_token( $attrs['origin'] ?? 'unknown' );
			$integ      = $fmt_token( $attrs['grain_integrity'] ?? 'unknown' );
			$premium    = ! empty( $attrs['is_premium'] ) ? 'premium' : 'standard';
			$segments[] = 'origin:' . $orig;
			$segments[] = 'tier:' . $premium;
			$segments[] = 'grain:' . ( 'broken' === $integ ? 'broken' : 'whole_or_unspecified' );
			if ( 'unknown' === $orig ) {
				$unknown_reasons[] = 'unknown_rice_origin';
			}
			break;

		case 'egg':
			$species    = $fmt_token( $attrs['bird_species'] ?? 'unknown' );
			$prod       = $fmt_token( $attrs['production_type'] ?? 'unknown' );
			$size       = $fmt_token( $attrs['size'] ?? 'unknown' );
			$segments[] = 'species:' . $species;
			$segments[] = 'prod:' . $prod;
			$segments[] = 'size:' . $size;
			if ( 'unknown' === $species ) {
				$unknown_reasons[] = 'unknown_egg_species';
			}
			if ( 'unknown' !== $size ) {
				$label_extras[] = 'سایز ' . $size;
			}
			break;

		case 'yogurt':
			$y_fat      = $fmt_token( $attrs['fat_level'] ?? 'unknown' );
			$style      = $fmt_token( $attrs['texture_style'] ?? 'unknown' );
			$greek      = ! empty( $attrs['is_greek'] ) ? 'true' : 'false';
			$strn       = ! empty( $attrs['is_strained'] ) ? 'true' : 'false';
			$segments[] = 'fat:' . $y_fat;
			$segments[] = 'greek:' . $greek;
			$segments[] = 'strained:' . $strn;
			if ( 'unknown' === $y_fat && 'false' === $greek && 'false' === $strn && 'creamy' !== $style ) {
				$unknown_reasons[] = 'unknown_yogurt_fat_level';
			}
			break;
	}

	// Missing optional details keep their own group. Never merge an explicit
	// grade, recipe or percentage with a different value or an unspecified one.
	$fields = array( 'fat_percent', 'grade', 'sweetened', 'botanical_source', 'texture_style', 'extraction_grade', 'processing', 'variety' );
	if ( in_array( $ingredient_key, array( 'cheese', 'creamcheese', 'whitecheese', 'mascarpone' ), true ) ) {
		$fields = array_merge( $fields, array( 'fat_level', 'salt_level', 'milk_source', 'form' ) );
	}
	foreach ( $fields as $field ) {
		$value = $fmt_token( $attrs[ $field ] ?? null );
		if ( 'unknown' !== $value ) {
			$segments[] = $field . ':' . $value;
			if ( 'fat_percent' === $field ) {
				$label_extras[] = $value . '% چربی';
			} elseif ( 'grade' === $field ) {
				$label_extras[] = 'گرید ' . strtoupper( $value );
			}
		}
	}
	foreach ( array( 'probiotic', 'smoked', 'has_mozzarella' ) as $flag ) {
		if ( true === ( $attrs[ $flag ] ?? false ) ) {
			$segments[] = $flag;
		}
	}
	if ( ! empty( $attrs['all_varieties'] ) ) {
		$names = $attrs['all_varieties'];
		sort( $names, SORT_STRING );
		$segments[] = 'varieties:' . implode( ',', $names );
	}

	if ( ! empty( $classification['needs_review'] ) && empty( $unknown_reasons ) ) {
		$unknown_reasons[] = 'ambiguous_variant_classification';
	}

	if ( ! empty( $label_extras ) ) {
		$variant_name_fa .= ' (' . implode( '، ', $label_extras ) . ')';
	}

	if ( 'rice' === $ingredient_key && 'rice_iranian_premium' === $variant_id ) {
		$variant_name_fa = 'برنج ایرانی ممتاز';
	}

	return array(
		'compatibility_key'           => implode( '|', $segments ),
		'variant_id'                  => $variant_id,
		'variant_name_fa'             => $variant_name_fa,
		'attributes'                  => $attrs,
		'unknown_financial_attribute' => ! empty( $unknown_reasons ),
		'unknown_attribute_reasons'   => array_values( array_unique( $unknown_reasons ) ),
	);
}

/**
 * Project a raw observation to the clean 15-field contract expected by `sp_aggregate_ingredient_prices()`
 * without mutating the original input array.
 *
 * @param array<string,mixed> $raw_obs Raw observation array.
 * @return array<string,mixed> Clean 15-field observation array.
 */
function sp_vagg_to_standard_observation( array $raw_obs ): array {
	$keys  = array(
		'product_id',
		'ingredient_key',
		'brand_id',
		'brand_name',
		'source',
		'title',
		'package_price',
		'package_quantity',
		'unit',
		'unit_price',
		'available',
		'regular_price_verified',
		'brand_confidence',
		'needs_review',
		'observed_at',
	);
	$clean = array();
	foreach ( $keys as $k ) {
		if ( array_key_exists( $k, $raw_obs ) ) {
			$clean[ $k ] = $raw_obs[ $k ];
		}
	}
	return $clean;
}

/**
 * Harmonize merged group-level attributes across compatible observations in the same bucket
 * so SKU-specific non-grouping fields do not misrepresent the group as a whole.
 *
 * @param array<int,array<string,mixed>> $attr_list List of per-observation attribute arrays in the group.
 * @return array<string,mixed> Canonical group attribute map.
 */
function sp_vagg_merge_group_attributes( array $attr_list ): array {
	if ( empty( $attr_list ) ) {
		return array();
	}
	$merged = $attr_list[0];
	$count  = count( $attr_list );
	for ( $i = 1; $i < $count; $i++ ) {
		foreach ( $merged as $k => $v ) {
			$other = $attr_list[ $i ][ $k ] ?? null;
			if ( 'all_varieties' === $k && is_array( $v ) && is_array( $other ) ) {
				$union = array_values( array_unique( array_merge( $v, $other ) ) );
				sort( $union, SORT_STRING );
				$merged[ $k ] = $union;
				continue;
			}
			if ( $v !== $other ) {
				$merged[ $k ] = is_numeric( $v ) || null === $v ? null : 'mixed';
			}
		}
	}
	return $merged;
}

/**
 * Aggregate standardized retail observations for an ingredient into isolated, financially compatible
 * variant groups using `sp_classify_ingredient_variant()` and `sp_aggregate_ingredient_prices()`.
 *
 * @param string              $ingredient_key Canonical Soodpaz ingredient key (e.g. 'milk', 'butter', 'chocolate').
 * @param array<int,mixed>    $observations   List of standardized store product observations.
 * @param array<string,mixed> $options        Optional configuration (`now`, `max_age_days`, `expected_city`,
 *                                            `previous_variant_prices`, `previous_variant_brand_prices`, etc.).
 * @return array<string,mixed> Variant-aware aggregation output contract.
 */
function sp_aggregate_variant_prices(
	string $ingredient_key,
	array $observations,
	array $options = array()
): array {
	$clean_key  = trim( $ingredient_key );
	$config     = sp_agg_normalize_options( $options );
	$ingredient = sp_agg_get_ingredient( $clean_key, $options );

	$base_output = array(
		'ingredient_key'        => $clean_key,
		'unit'                  => $ingredient ? $ingredient['unit'] : '',
		'variants'              => array(),
		'variant_count'         => 0,
		'confidence'            => 'low',
		'needs_review'          => true,
		'review_reasons'        => array(),
		'valid_sample_count'    => 0,
		'source_count'          => 0,
		'excluded_observations' => array(),
		'review_observations'   => array(),
		'oldest_observation'    => null,
		'latest_observation'    => null,
		'geographic_scope'      => null,
		'audit'                 => array(
			'input_observation_count' => count( $observations ),
			'deduplicated_count'      => 0,
			'variant_evidence'        => array(),
		),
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
	$global_review_reasons = array();
	$identity_envelopes    = array();

	// Adapters return location separately. Accept their aligned audits only
	// when every identity matches. Never copy prices or URLs from the audit.
	if ( array_key_exists( 'audits', $options ) ) {
		$audits = $options['audits'];
		if ( ! is_array( $audits ) || array_keys( $audits ) !== array_keys( $observations ) ) {
			$base_output['review_reasons'][] = 'audit_mismatch';
			return $base_output;
		}
		foreach ( $observations as $index => $row ) {
			$audit = $audits[ $index ];
			if ( ! is_array( $audit ) || ! is_array( $row ) || ! is_array( $audit['location'] ?? null )
				|| ( isset( $row['location'] ) && $row['location'] !== $audit['location'] ) ) {
				$base_output['review_reasons'][] = 'audit_mismatch';
				return $base_output;
			}
			foreach ( array( 'source', 'ingredient_key', 'product_id', 'observed_at', 'available' ) as $field ) {
				if ( ! isset( $audit[ $field ] ) || $audit[ $field ] !== ( $row[ $field ] ?? null ) ) {
					$base_output['review_reasons'][] = 'audit_mismatch';
					return $base_output;
				}
			}
			$observations[ $index ]['location'] = $audit['location'];
		}
		unset( $options['audits'] );
	}

	// Step 1: Validate identity, source permissions and timestamp bounds.
	foreach ( array_values( $observations ) as $idx => $obs ) {
		$id_check = sp_vagg_validate_identity_and_time( $obs, $idx, $clean_key, $config );
		if ( 'excluded' === $id_check['status'] ) {
			$excluded_observations[] = $id_check['record'];
		} else {
			$identity_envelopes[] = $id_check['envelope'];
		}
	}

	// Step 2: Global deduplication by (source + product_id) before variant classification or price checks.
	$deduplicated                               = sp_vagg_deduplicate_globally( $identity_envelopes, $excluded_observations, $review_observations );
	$base_output['audit']['deduplicated_count'] = count( $deduplicated );

	// Step 3: Geographic scope validation & cross-city isolation.
	$geo_filtered = sp_vagg_filter_geographic_scope(
		$deduplicated,
		$options,
		$excluded_observations,
		$global_review_reasons
	);
	$base_output['geographic_scope'] = $geo_filtered['scope'];
	$scoped_survivors                = $geo_filtered['survivors'];

	if ( ! empty( $review_observations ) ) {
		$global_review_reasons[] = 'conflicting_observations';
	}
	if ( empty( $scoped_survivors ) ) {
		$reasons = array_merge( $global_review_reasons, array( 'no_valid_observations', 'insufficient_samples', 'low_confidence' ) );
		$base_output['review_reasons']        = array_values( array_unique( $reasons ) );
		$base_output['excluded_observations'] = $excluded_observations;
		$base_output['review_observations']   = $review_observations;
		return $base_output;
	}

	// Step 4: Validate price/unit arithmetic via Phase 2 validator, then classify variants via Phase 6A.
	$groups           = array();
	$variant_evidence = array();

	foreach ( $scoped_survivors as $env ) {
		$raw_obs = $env['raw'];
		$idx     = $env['index'];

		$price_check = sp_agg_validate_observation( $raw_obs, $idx, $clean_key, $expected_unit, $config );
		if ( 'excluded' === $price_check['status'] ) {
			$excluded_observations[] = $price_check['record'];
			continue;
		}
		if ( 'review_only' === $price_check['status'] ) {
			$review_observations[]   = $price_check['record'];
			$global_review_reasons[] = 'contradictory_observations_detected';
			continue;
		}

		$raw_title = isset( $raw_obs['title'] ) && is_string( $raw_obs['title'] ) ? trim( $raw_obs['title'] ) : '';
		if ( '' === $raw_title ) {
			$excluded_observations[] = sp_agg_flag_record( $raw_obs, $idx, 'empty_product_title' );
			continue;
		}

		$cls_meta       = sp_vagg_extract_classifier_metadata( $raw_obs );
		$classification = sp_classify_ingredient_variant( $clean_key, $raw_title, $cls_meta );

		$variant_evidence[] = array(
			'index'             => $idx,
			'source'            => $env['source'],
			'product_id'        => $env['product_id'],
			'variant_id'        => $classification['variant_id'],
			'confidence'        => $classification['confidence'],
			'needs_review'      => $classification['needs_review'],
			'exclusion_reasons' => $classification['exclusion_reasons'],
			'matched_evidence'  => $classification['matched_evidence'],
		);

		// Excluded or contradictory variants must not influence reference prices for this ingredient.
		if ( ! empty( $classification['exclusion_reasons'] ) ) {
			if ( $classification['needs_review'] ) {
				$global_review_reasons[] = 'excluded_variant_requires_review';
			}
			$primary_reason = (string) $classification['exclusion_reasons'][0];
			$flag_meta      = array(
				'variant_id'        => $classification['variant_id'],
				'variant_name_fa'   => $classification['variant_name_fa'],
				'exclusion_reasons' => $classification['exclusion_reasons'],
				'matched_evidence'  => $classification['matched_evidence'],
			);
			if ( isset( $classification['attributes']['contradictions'] ) ) {
				$flag_meta['contradictions'] = $classification['attributes']['contradictions'];
				$global_review_reasons[]     = 'contradictory_variant_evidence';
			}
			$excluded_observations[] = sp_agg_flag_record( $raw_obs, $idx, $primary_reason, $flag_meta );
			continue;
		}

		$group_desc = sp_vagg_build_compatibility_group( $clean_key, $classification );
		$comp_key   = $group_desc['compatibility_key'];

		if ( ! isset( $groups[ $comp_key ] ) ) {
			$groups[ $comp_key ] = array(
				'descriptor'       => $group_desc,
				'attr_list'        => array(),
				'observations'     => array(),
				'orig_indices'     => array(),
				'cls_needs_review' => false,
				'cls_low_conf'     => false,
			);
		}

		$groups[ $comp_key ]['attr_list'][]    = $group_desc['attributes'];
		$groups[ $comp_key ]['observations'][] = sp_vagg_to_standard_observation( $raw_obs );
		$groups[ $comp_key ]['orig_indices'][] = $idx;

		if ( ! empty( $classification['needs_review'] ) || $group_desc['unknown_financial_attribute'] ) {
			$groups[ $comp_key ]['cls_needs_review'] = true;
		}
		if ( 'low' === ( $classification['confidence'] ?? 'low' ) ) {
			$groups[ $comp_key ]['cls_low_conf'] = true;
		}
	}

	$base_output['audit']['variant_evidence'] = $variant_evidence;

	if ( empty( $groups ) ) {
		$reasons = array_merge( $global_review_reasons, array( 'no_valid_observations', 'insufficient_samples', 'low_confidence' ) );
		if ( ! empty( $review_observations ) ) {
			$reasons[] = 'observations_held_for_review';
		}
		$base_output['review_reasons']        = array_values( array_unique( $reasons ) );
		$base_output['excluded_observations'] = $excluded_observations;
		$base_output['review_observations']   = $review_observations;
		return $base_output;
	}

	// Deterministic, price-independent ordering of compatibility groups.
	ksort( $groups, SORT_STRING );

	// Step 5: Run Phase 2 three-stage statistical aggregation independently within each compatible group.
	$variants_output     = array();
	$total_valid_samples = 0;
	$global_sources      = array();
	$global_oldest_ts    = PHP_INT_MAX;
	$global_oldest_iso   = null;
	$global_latest_ts    = PHP_INT_MIN;
	$global_latest_iso   = null;
	$conf_weights        = array( 'high' => 3, 'medium' => 2, 'low' => 1 );
	$min_variant_conf_w  = 3;
	$any_variant_review  = false;
	$priced_group_count  = 0;

	foreach ( $groups as $comp_key => $group_data ) {
		$desc       = $group_data['descriptor'];
		$group_opts = $options;
		// History must be scoped by the caller to this ingredient and city.
		$group_opts['now'] = $config['now_ts'];
		$group_opts['previous_price'] = $options['previous_variant_prices'][ $comp_key ] ?? null;
		$group_opts['previous_brand_prices'] = $options['previous_variant_brand_prices'][ $comp_key ] ?? array();

		$agg = sp_aggregate_ingredient_prices( $clean_key, $group_data['observations'], $group_opts );

		// Remap group-local indices in excluded/review records back to original input observation indices.
		$group_excluded = array();
		foreach ( $agg['excluded_observations'] as $ex_rec ) {
			$local_i = $ex_rec['index'] ?? 0;
			if ( isset( $group_data['orig_indices'][ $local_i ] ) ) {
				$ex_rec['index'] = $group_data['orig_indices'][ $local_i ];
			}
			$ex_rec['compatibility_key'] = $comp_key;
			$ex_rec['variant_id']        = $desc['variant_id'];
			$group_excluded[]            = $ex_rec;
			$excluded_observations[]     = $ex_rec;
		}

		$group_reviews = array();
		foreach ( $agg['review_observations'] as $rev_rec ) {
			$local_i = $rev_rec['index'] ?? 0;
			if ( isset( $group_data['orig_indices'][ $local_i ] ) ) {
				$rev_rec['index'] = $group_data['orig_indices'][ $local_i ];
			}
			$rev_rec['compatibility_key'] = $comp_key;
			$rev_rec['variant_id']        = $desc['variant_id'];
			$group_reviews[]             = $rev_rec;
			$review_observations[]       = $rev_rec;
		}

		$v_confidence     = $agg['confidence'];
		$v_needs_review   = $agg['needs_review'];
		$v_review_reasons = $agg['review_reasons'];

		// Propagate unknown financial attribute / classifier review flags onto the variant group.
		if ( $desc['unknown_financial_attribute'] || $group_data['cls_needs_review'] ) {
			$v_needs_review     = true;
			$v_review_reasons[] = 'unknown_financially_relevant_attribute';
			foreach ( $desc['unknown_attribute_reasons'] as $u_reason ) {
				$v_review_reasons[] = $u_reason;
			}
			if ( $group_data['cls_low_conf'] || 'high' === $v_confidence ) {
				$v_confidence = $group_data['cls_low_conf'] ? 'low' : 'medium';
			}
			if ( 'low' === $v_confidence && ! in_array( 'low_confidence', $v_review_reasons, true ) ) {
				$v_review_reasons[] = 'low_confidence';
			}
		}

		$v_review_reasons = array_values( array_unique( $v_review_reasons ) );

		$total_valid_samples += (int) $agg['valid_sample_count'];
		foreach ( $agg['brands'] as $brand_entry ) {
			foreach ( array_keys( $brand_entry['source_prices'] ?? array() ) as $src_slug ) {
				$global_sources[ $src_slug ] = true;
			}
		}

		if ( null !== $agg['oldest_observation'] ) {
			$p_old = sp_agg_parse_timestamp( $agg['oldest_observation'] );
			if ( null !== $p_old && $p_old['ts'] < $global_oldest_ts ) {
				$global_oldest_ts  = $p_old['ts'];
				$global_oldest_iso = $agg['oldest_observation'];
			}
		}
		if ( null !== $agg['latest_observation'] ) {
			$p_lat = sp_agg_parse_timestamp( $agg['latest_observation'] );
			if ( null !== $p_lat && $p_lat['ts'] > $global_latest_ts ) {
				$global_latest_ts  = $p_lat['ts'];
				$global_latest_iso = $agg['latest_observation'];
			}
		}

		if ( null !== $agg['reference_price'] ) {
			$priced_group_count++;
		}
		if ( $v_needs_review ) {
			$any_variant_review = true;
		}
		$cw = $conf_weights[ $v_confidence ] ?? 1;
		if ( $cw < $min_variant_conf_w ) {
			$min_variant_conf_w = $cw;
		}

		// Internal group results retain review evidence.
		$variants_output[ $comp_key ] = array(
			'variant_id'            => $desc['variant_id'],
			'compatibility_key'     => $comp_key,
			'variant_name_fa'       => $desc['variant_name_fa'],
			'attributes'            => sp_vagg_merge_group_attributes( $group_data['attr_list'] ),
			'reference_price'       => $agg['reference_price'],
			'confidence'            => $v_confidence,
			'needs_review'          => $v_needs_review,
			'review_reasons'        => $v_review_reasons,
			'brands'                => $agg['brands'],
			'recommended_brand_ids' => $agg['recommended_brand_ids'],
			'valid_sample_count'    => $agg['valid_sample_count'],
			'source_count'          => $agg['source_count'],
			'excluded_observations' => $group_excluded,
			'review_observations'   => $group_reviews,
			'oldest_observation'    => $agg['oldest_observation'],
			'latest_observation'    => $agg['latest_observation'],
		);
	}

	if ( 0 === $priced_group_count || $total_valid_samples < 3 ) {
		$overall_confidence = 'low';
		if ( 0 === $priced_group_count ) {
			$global_review_reasons[] = 'no_valid_observations';
		}
		if ( $total_valid_samples < 3 ) {
			$global_review_reasons[] = 'insufficient_samples';
		}
		$global_review_reasons[] = 'low_confidence';
	} else {
		$overall_confidence = 3 === $min_variant_conf_w ? 'high' : ( 2 === $min_variant_conf_w ? 'medium' : 'low' );
		if ( 'low' === $overall_confidence ) {
			$global_review_reasons[] = 'low_confidence';
		}
	}

	if ( count( $variants_output ) > 1 ) {
		$global_review_reasons[] = 'multiple_compatible_variants_present';
	}
	if ( $any_variant_review ) {
		$global_review_reasons[] = 'variant_group_requires_review';
	}
	if ( ! empty( $review_observations ) ) {
		$global_review_reasons[] = 'observations_held_for_review';
	}

	$global_review_reasons = array_values( array_unique( $global_review_reasons ) );
	$overall_needs_review  = $any_variant_review || ! empty( $global_review_reasons );

	$base_output['variants']              = $variants_output;
	$base_output['variant_count']         = count( $variants_output );
	$base_output['confidence']            = $overall_confidence;
	$base_output['needs_review']          = $overall_needs_review;
	$base_output['review_reasons']        = $global_review_reasons;
	$base_output['valid_sample_count']    = $total_valid_samples;
	$base_output['source_count']          = count( $global_sources );
	$base_output['excluded_observations'] = $excluded_observations;
	$base_output['review_observations']   = $review_observations;
	$base_output['oldest_observation']    = $global_oldest_iso;
	$base_output['latest_observation']    = $global_latest_iso;

	return $base_output;
}
