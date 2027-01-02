<?php
/**
 * Soodpaz Phase 3 — Modular Supermarket Price Adapter Architecture & Digikala Fresh Adapter.
 *
 * Pure data-transformation layer converting raw supermarket product payloads into
 * standardized Phase 2 observations compatible with `sp_aggregate_ingredient_prices()`,
 * while keeping audit trails (product URLs, raw Rial price evidence, brand extraction
 * provenance, and unfabricated location metadata) strictly separated.
 *
 * Design principles:
 * - PHP 8.0+ and WordPress compatible.
 * - Pure transformation: no HTTP requests, no DB reads/writes, no cron jobs, no WordPress hooks, no input mutation.
 * - Reuses `sp_retail_offer()`, `sp_retail_map()`, `sp_retail_quantity()`, `sp_src_norm()`,
 *   `sp_ingredients()`, `sp_units()`, and `sp_brand_extract()` without redefining previous phases.
 * - Enforces retail-only policy: blocks price aggregators (Torob, Emalls), municipal markets (Mayadin),
 *   and wholesale sources.
 * - Preserves unavailable product observations (`available => false`) as tombstones so older in-stock
 *   prices cannot resurface during Phase 2 deduplication.
 *
 * @package Soodpaz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Contract for all retail supermarket source adapters in Soodpaz.
 */
interface SP_Price_Source_Adapter_Interface {

	/**
	 * Canonical lowercase identifier for the store source (e.g. 'digikala_fresh').
	 *
	 * @return string
	 */
	public function get_source_id(): string;

	/**
	 * Human-readable Persian store name.
	 *
	 * @return string
	 */
	public function get_source_label(): string;

	/**
	 * Priority tier (1 = primary online supermarkets, 2 = verified chain supermarkets, 3 = specialty baking stores).
	 *
	 * @return int
	 */
	public function get_source_tier(): int;

	/**
	 * Transform a single raw store product payload for a target ingredient.
	 *
	 * Return structure:
	 * - accepted: bool (true when an available or unavailable observation is emitted)
	 * - status: 'available'|'unavailable'|'rejected'
	 * - reason: string|null (stable English rejection reason code when rejected)
	 * - observation: array<string,mixed>|null (exact 15-field Phase 2 observation or null)
	 * - audit: array<string,mixed> (separate URL, raw price evidence, brand & location metadata)
	 *
	 * @param string              $ingredient_key Canonical Soodpaz ingredient key.
	 * @param mixed               $raw_product    Raw store product payload.
	 * @param array<string,mixed> $context        Requires observed_at. Location is optional.
	 * @return array<string,mixed>
	 */
	public function adapt_product( string $ingredient_key, $raw_product, array $context = array() ): array;

	/**
	 * Transform a list of raw store product payloads into Phase 2 observations and separated audit records.
	 *
	 * @param string              $ingredient_key Canonical Soodpaz ingredient key.
	 * @param array<int,mixed>    $raw_products   Raw store product list.
	 * @param array<string,mixed> $context        Requires observed_at. Location is optional.
	 * @return array{
	 *     source: string,
	 *     source_label: string,
	 *     source_tier: int,
	 *     ingredient_key: string,
	 *     observations: array<int,array<string,mixed>>,
	 *     audits: array<int,array<string,mixed>>,
	 *     rejected: array<int,array<string,mixed>>,
	 *     counts: array{total:int, available:int, unavailable:int, rejected:int}
	 * }
	 */
	public function adapt_products( string $ingredient_key, array $raw_products, array $context = array() ): array;
}

/**
 * Determine whether a source identifier or source metadata belongs to a prohibited category
 * (price comparison aggregators, municipal fruit/vegetable tariffs, or wholesale outlets).
 *
 * @param string              $source_id Canonical or candidate source identifier.
 * @param array<string,mixed> $metadata  Optional source metadata (e.g. url, source_type).
 * @return bool True when prohibited from automatic retail price calculation.
 */
function sp_adapter_is_prohibited_source( string $source_id, array $metadata = array() ): bool {
	$norm = strtolower( trim( $source_id ) );
	if ( '' === $norm ) {
		return true;
	}

	$blocked_patterns = array(
		'torob',
		'emalls',
		'mayadin',
		'meydan',
		'tarobar',
		'municipal',
		'wholesale',
		'omdeh',
		'b2b',
		'aggregator',
		'lowest_price',
	);
	foreach ( $blocked_patterns as $token ) {
		if ( false !== strpos( $norm, $token ) ) {
			return true;
		}
	}

	$source_type = isset( $metadata['source_type'] ) && is_string( $metadata['source_type'] )
		? strtolower( trim( $metadata['source_type'] ) )
		: '';
	if ( in_array( $source_type, array( 'aggregator', 'price_comparison', 'wholesale', 'municipal', 'tariff' ), true ) ) {
		return true;
	}

	$url = isset( $metadata['url'] ) && is_string( $metadata['url'] ) ? strtolower( trim( $metadata['url'] ) ) : '';
	if ( '' !== $url && preg_match( '~(?:^|[./])(torob\.com|emalls\.ir)(?:[/:]|$)~', $url ) ) {
		return true;
	}

	return false;
}

/**
 * Parse a strict positive integer from an int or pure ASCII/Persian/Arabic digit string without mutating input.
 *
 * Rejects booleans, floats, decimals, negative numbers, zero, arrays, objects, and alphanumeric strings.
 *
 * @param mixed $value Candidate integer value.
 * @return int|null Positive integer (> 0) or null if invalid.
 */
function sp_adapter_parse_positive_int( $value ): ?int {
	if ( is_bool( $value ) || null === $value || is_array( $value ) || is_object( $value ) || is_float( $value ) ) {
		return null;
	}
	if ( is_int( $value ) ) {
		return $value > 0 ? $value : null;
	}
	if ( ! is_string( $value ) ) {
		return null;
	}
	$trimmed = trim( $value );
	if ( '' === $trimmed ) {
		return null;
	}
	$ascii = function_exists( 'sp_en_digits' )
		? sp_en_digits( $trimmed )
		: strtr(
			$trimmed,
			array(
				'۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
				'۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
				'٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
				'٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
			)
		);
	if ( ! preg_match( '/^[0-9]{1,18}$/', $ascii ) ) {
		return null;
	}
	$stripped = ltrim( $ascii, '0' );
	if ( '' === $stripped ) {
		return null;
	}
	$int_val = (int) $stripped;
	return $int_val > 0 ? $int_val : null;
}

/**
 * Parse a non-negative integer (>= 0) from int or pure ASCII/Persian/Arabic digit string.
 *
 * @param mixed $value Candidate integer value.
 * @return int|null Non-negative integer or null if invalid.
 */
function sp_adapter_parse_non_negative_int( $value ): ?int {
	if ( 0 === $value || '0' === $value || '۰' === $value || '٠' === $value ) {
		return 0;
	}
	if ( is_string( $value ) ) {
		$trimmed = trim( $value );
		$ascii   = function_exists( 'sp_en_digits' ) ? sp_en_digits( $trimmed ) : $trimmed;
		if ( '' !== $ascii && preg_match( '/^0+$/', $ascii ) ) {
			return 0;
		}
	}
	return sp_adapter_parse_positive_int( $value );
}

/**
 * Validate and resolve the observation timestamp string in ISO-8601 format.
 *
 * @param array<string,mixed> $context Transformation context.
 * @return string|null Valid ISO-8601 timestamp string or null if an invalid timestamp was supplied.
 */
function sp_adapter_resolve_observed_at( array $context ): ?string {
	// Replaying a cached response must never refresh its acquisition time.
	$time = $context['observed_at'] ?? null;
	if ( $time instanceof DateTimeInterface ) {
		return $time->format( DateTimeInterface::ATOM );
	}
	if ( ! is_string( $time ) || ! function_exists( 'sp_agg_parse_timestamp' ) ) {
		return null;
	}
	return sp_agg_parse_timestamp( trim( $time ) )['iso'] ?? null;
}

/**
 * Normalize text consistently using Soodpaz's existing `sp_src_norm()` when loaded.
 *
 * @param string $text Raw Persian/Arabic/English product text.
 * @return string Normalized single-spaced UTF-8 string with ASCII digits.
 */
function sp_adapter_norm_text( string $text ): string {
	if ( function_exists( 'sp_src_norm' ) ) {
		return sp_src_norm( $text );
	}
	$digits = function_exists( 'sp_en_digits' )
		? sp_en_digits( $text )
		: strtr(
			$text,
			array(
				'۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
				'۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
				'٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
				'٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
			)
		);
	$mapped = strtr(
		$digits,
		array(
			'ي'        => 'ی',
			'ك'        => 'ک',
			"\u{200c}" => ' ',
			"\u{200f}" => '',
			'٫'        => '.',
		)
	);
	return trim( (string) preg_replace( '/\s+/u', ' ', $mapped ) );
}

/**
 * Extract and normalize brand metadata via Phase 1 `sp_brand_extract()` without fabricating missing brands.
 *
 * @param array<string,mixed> $raw_product Raw store product payload.
 * @param string              $source_id   Canonical store source identifier.
 * @return array{
 *     brand_id: string,
 *     brand_name: string,
 *     raw_brand: string,
 *     method: string,
 *     confidence: string,
 *     needs_review: bool
 * }
 */
function sp_adapter_extract_brand( array $raw_product, string $source_id ): array {
	$fallback = array(
		'brand_id'     => '',
		'brand_name'   => '',
		'raw_brand'    => '',
		'method'       => 'unavailable',
		'confidence'   => 'low',
		'needs_review' => true,
	);

	if ( ! function_exists( 'sp_brand_extract' ) ) {
		return $fallback;
	}

	$extracted = sp_brand_extract( $raw_product, $source_id );
	if ( ! is_array( $extracted ) ) {
		return $fallback;
	}

	$brand_id   = isset( $extracted['brand_id'] ) && is_string( $extracted['brand_id'] )
		? strtolower( trim( $extracted['brand_id'] ) )
		: '';
	$brand_name = isset( $extracted['brand_name'] ) && is_string( $extracted['brand_name'] )
		? trim( $extracted['brand_name'] )
		: '';
	$raw_brand  = isset( $extracted['raw_brand'] ) && is_string( $extracted['raw_brand'] )
		? trim( $extracted['raw_brand'] )
		: '';
	$method     = isset( $extracted['method'] ) && is_string( $extracted['method'] ) && '' !== trim( $extracted['method'] )
		? trim( $extracted['method'] )
		: 'unknown';
	$confidence = isset( $extracted['confidence'] ) && is_string( $extracted['confidence'] )
		? strtolower( trim( $extracted['confidence'] ) )
		: 'low';

	if ( ! in_array( $confidence, array( 'high', 'medium', 'low' ), true ) ) {
		$confidence = 'low';
	}

	$unknown_tokens = array( '', 'unknown', 'unbranded', 'none', 'null', 'n/a', 'na' );
	$is_unknown     = in_array( $brand_id, $unknown_tokens, true ) || '' === $brand_name;

	if ( $is_unknown ) {
		// Never fabricate a brand name or ID when unknown.
		return array(
			'brand_id'     => '',
			'brand_name'   => '',
			'raw_brand'    => $raw_brand,
			'method'       => $method,
			'confidence'   => 'low',
			'needs_review' => true,
		);
	}

	$needs_review = ! empty( $extracted['needs_review'] ) || 'low' === $confidence;

	return array(
		'brand_id'     => $brand_id,
		'brand_name'   => $brand_name,
		'raw_brand'    => $raw_brand,
		'method'       => $method,
		'confidence'   => $confidence,
		'needs_review' => $needs_review,
	);
}

/**
 * Extract location metadata from raw payload or explicit verified context without fabricating defaults.
 *
 * If location cannot be confirmed from the payload or explicit context, fields remain `null`
 * and `verified` is `false` (status `unknown`).
 *
 * @param array<string,mixed> $raw_product Raw store product payload.
 * @param array<string,mixed> $context     Transformation context.
 * @return array{city:?string, province:?string, region:?string, status:string, verified:bool}
 */
function sp_adapter_extract_location( array $raw_product, array $context = array() ): array {
	$city     = null;
	$province = null;
	$region   = null;
	$verified = false;

	if ( isset( $raw_product['location'] ) && is_array( $raw_product['location'] ) ) {
		$loc = $raw_product['location'];
		if ( isset( $loc['city'] ) && is_string( $loc['city'] ) && '' !== trim( $loc['city'] ) ) {
			$city = trim( $loc['city'] );
		}
		if ( isset( $loc['province'] ) && is_string( $loc['province'] ) && '' !== trim( $loc['province'] ) ) {
			$province = trim( $loc['province'] );
		}
		if ( isset( $loc['region'] ) && is_string( $loc['region'] ) && '' !== trim( $loc['region'] ) ) {
			$region = trim( $loc['region'] );
		}
		if ( null !== $city || null !== $province || null !== $region ) {
			$verified = true === ( $loc['verified'] ?? false );
		}
	} elseif ( isset( $raw_product['city'] ) && is_string( $raw_product['city'] ) && '' !== trim( $raw_product['city'] ) ) {
		$city = trim( $raw_product['city'] );
	}

	if ( null === $city && null === $province && null === $region && isset( $context['location'] ) && is_array( $context['location'] ) ) {
		$ctx_loc = $context['location'];
		if ( isset( $ctx_loc['city'] ) && is_string( $ctx_loc['city'] ) && '' !== trim( $ctx_loc['city'] ) ) {
			$city = trim( $ctx_loc['city'] );
		}
		if ( isset( $ctx_loc['province'] ) && is_string( $ctx_loc['province'] ) && '' !== trim( $ctx_loc['province'] ) ) {
			$province = trim( $ctx_loc['province'] );
		}
		if ( isset( $ctx_loc['region'] ) && is_string( $ctx_loc['region'] ) && '' !== trim( $ctx_loc['region'] ) ) {
			$region = trim( $ctx_loc['region'] );
		}
		if ( ( null !== $city || null !== $province || null !== $region ) && true === ( $ctx_loc['verified'] ?? false ) ) {
			$verified = true;
		}
	}

	$has_any = null !== $city || null !== $province || null !== $region;

	return array(
		'city'     => $city,
		'province' => $province,
		'region'   => $region,
		'status'   => $has_any ? ( $verified ? 'verified' : 'unverified' ) : 'unknown',
		'verified' => $has_any && $verified,
	);
}

/**
 * Validate whether a normalized package quantity (in ingredient purchase units) falls within
 * realistic retail supermarket bounds (catching micro-typos like 0.2g butter and wholesale
 * drums/sacks like 50kg butter, 40L milk, or 1kg saffron).
 *
 * @param string              $ingredient_key Canonical ingredient key.
 * @param array<string,mixed> $ingredient     Ingredient definition from `sp_ingredients()`.
 * @param float               $quantity       Normalized package quantity in `$ingredient['unit']`.
 * @param string              $norm_title     Normalized title for multipack count verification.
 * @return array{valid:bool, reason:?string}
 */
function sp_adapter_validate_realistic_quantity(
	string $ingredient_key,
	array $ingredient,
	float $quantity,
	string $norm_title
): array {
	if ( ! is_finite( $quantity ) || $quantity <= 0.0 ) {
		return array( 'valid' => false, 'reason' => 'invalid_package_quantity' );
	}

	$unit  = $ingredient['unit'] ?? '';
	$group = $ingredient['group'] ?? '';

	// Guard against wholesale case multipacks (e.g., 24-pack cartons) on weight/volume items.
	if ( 'عدد' !== $unit && preg_match( '~(?:بسته|پک|مجموعه)(?: ی)?\s*(\d+)\s*(?:عدد|تا)~u', $norm_title, $pm ) ) {
		$pack_count = (int) $pm[1];
		if ( $pack_count > 12 ) {
			return array( 'valid' => false, 'reason' => 'wholesale_multipack_quantity' );
		}
	}

	if ( 'گرم' === $unit ) {
		// Saffron and gram-priced delicacies: 0.05g (50 soot) to 50g (~10.8 mesghal) retail range.
		if ( $quantity < 0.05 || $quantity > 50.0 ) {
			return array( 'valid' => false, 'reason' => 'unrealistic_package_quantity' );
		}
		return array( 'valid' => true, 'reason' => null );
	}

	if ( 'عدد' === $unit ) {
		$max_count = 'egg' === $ingredient_key ? 30.0 : 50.0;
		if ( $quantity < 1.0 || $quantity > $max_count || abs( $quantity - round( $quantity ) ) > 1e-6 ) {
			return array( 'valid' => false, 'reason' => 'unrealistic_package_quantity' );
		}
		return array( 'valid' => true, 'reason' => null );
	}

	if ( 'لیتر' === $unit ) {
		// Retail liquids (milk, oil, rosewater, vinegar, lemonjuice): 30 ml to 12 L.
		if ( $quantity < 0.03 || $quantity > 12.0 ) {
			return array( 'valid' => false, 'reason' => 'unrealistic_package_quantity' );
		}
		return array( 'valid' => true, 'reason' => null );
	}

	if ( 'کیلو' === $unit ) {
		// Small culinary additives/spices (vanilla, foodcolor, yeast, cardamom, etc.) can be sold in 2g+ sachets.
		$is_micro_additive = in_array( $group, array( 'sweet', 'spice' ), true )
			&& ! in_array( $ingredient_key, array( 'sugar', 'powdersugar', 'honey', 'jam', 'fondant', 'tomatopaste', 'pomegranate', 'mayo', 'salt' ), true );

		$min_kg = $is_micro_additive ? 0.002 : 0.010;
		$max_kg = in_array( $ingredient_key, array( 'rice', 'flour', 'sugar' ), true ) ? 20.0 : 10.0;

		if ( $quantity < $min_kg || $quantity > $max_kg ) {
			return array( 'valid' => false, 'reason' => 'unrealistic_package_quantity' );
		}
		return array( 'valid' => true, 'reason' => null );
	}

	return array( 'valid' => true, 'reason' => null );
}

/**
 * Cross-check parsed title package quantity against optional structured net package fields
 * in the raw payload to reject inconsistent package sizes (e.g., title claims 100g, structured net weight says 500g).
 *
 * Note: Shipping/gross weights (which include glass/carton tare) are intentionally ignored; only explicit
 * net content fields (`net_weight_g`, `net_volume_ml`, `package_count`, or `properties.net_weight_g` / `net_volume_ml`)
 * are compared.
 *
 * @param array<string,mixed> $raw_product Raw product payload.
 * @param array<string,mixed> $ingredient  Ingredient definition.
 * @param float               $title_qty   Quantity parsed from title in `$ingredient['unit']`.
 * @return bool True when consistent (or when no structured net content field is present); false on conflict.
 */
function sp_adapter_verify_structured_quantity_consistency(
	array $raw_product,
	array $ingredient,
	float $title_qty
): bool {
	$props = isset( $raw_product['properties'] ) && is_array( $raw_product['properties'] )
		? $raw_product['properties']
		: array();

	$unit = $ingredient['unit'] ?? '';
	$density = (float) ( $ingredient['d'] ?? 0 );
	// Compare every applicable field, even when both top-level and nested values exist.
	foreach ( array( $raw_product, $props ) as $fields ) {
		foreach ( array( 'package_count', 'net_weight_g', 'net_volume_ml' ) as $key ) {
			if ( ! isset( $fields[ $key ] ) ) {
				continue;
			}
			$value = sp_agg_parse_float( $fields[ $key ] );
			if ( null === $value || $value <= 0 ) {
				return false;
			}
			if ( 'package_count' === $key ) {
				if ( floor( $value ) !== $value || ( 'عدد' === $unit && $value !== $title_qty ) ) {
					return false;
				}
				continue;
			}
			if ( 'عدد' === $unit ) {
				continue;
			}
			$weight = 'net_weight_g' === $key;
			$convert = $weight === ( 'لیتر' === $unit );
			if ( $convert && $density <= 0 ) {
				return false;
			}
			$normalized = $convert ? ( $weight ? $value / $density : $value * $density ) : $value;
			if ( 'گرم' !== $unit ) {
				$normalized /= 1000;
			}
			// Only density conversions need allowance for measurement variation.
			if ( abs( $normalized - $title_qty ) > $title_qty * ( $convert ? 0.05 : 1e-6 ) ) {
				return false;
			}
		}
	}
	return true;
}

/**
 * Digikala Fresh (Supermarket) Tier-1 Source Adapter.
 *
 * Converts raw Digikala Fresh API product records into standardized Phase 2 observations
 * using verified regular prices (`rrp_price`), exact single Rial-to-Toman conversion,
 * `sp_retail_offer()`, and `sp_brand_extract()`.
 */
final class SP_Digikala_Fresh_Adapter implements SP_Price_Source_Adapter_Interface {

	public const SOURCE_ID    = 'digikala_fresh';
	public const SOURCE_LABEL = 'سوپرمارکت دیجی‌کالا';
	public const SOURCE_TIER  = 1;

	/**
	 * Explicit Digikala product/variant statuses representing an out-of-stock / unpurchasable item.
	 *
	 * @var array<int,string>
	 */
	private const UNAVAILABLE_STATUSES = array(
		'out_of_stock',
		'in_supply',
		'stop_production',
		'unavailable',
		'not_marketable',
		'inactive',
	);

	/**
	 * {@inheritDoc}
	 */
	public function get_source_id(): string {
		return self::SOURCE_ID;
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_source_label(): string {
		return self::SOURCE_LABEL;
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_source_tier(): int {
		return self::SOURCE_TIER;
	}

	/**
	 * {@inheritDoc}
	 */
	public function adapt_products( string $ingredient_key, array $raw_products, array $context = array() ): array {
		$clean_key    = trim( $ingredient_key );
		$observations = array();
		$audits       = array();
		$rejected     = array();
		$counts       = array(
			'total'       => count( $raw_products ),
			'available'   => 0,
			'unavailable' => 0,
			'rejected'    => 0,
		);

		$invalidation_events = array();
		$invalidation_audits = array();

		foreach ( array_values( $raw_products ) as $idx => $raw_product ) {
			$adapted               = $this->adapt_product( $clean_key, $raw_product, $context );
			$audit_entry           = $adapted['audit'];
			$audit_entry['index']  = $idx;
			$audit_entry['status'] = $adapted['status'];

			if ( $adapted['accepted'] && is_array( $adapted['observation'] ) ) {
				$observations[] = $adapted['observation'];
				$audits[]       = $audit_entry;
				if ( 'available' === $adapted['status'] ) {
					$counts['available']++;
				} else {
					$counts['unavailable']++;
				}
			} else {
				$counts['rejected']++;
				if ( is_array( $adapted['invalidation_event'] ?? null ) ) {
					$invalidation_events[] = $adapted['invalidation_event'];
					$event_audit = $audit_entry;
					$event_audit['available'] = true; // Validated marketable; price remains unverified.
					$event_audit['event_type'] = 'price_unverified';
					$event_audit['rejection_reason'] = $adapted['reason'];
					$invalidation_audits[] = $event_audit;
				}
				$rejected[] = array(
					'index'      => $idx,
					'product_id' => $audit_entry['product_id'] ?? '',
					'reason'     => $adapted['reason'] ?? 'rejected',
					'audit'      => $audit_entry,
				);
			}
		}

		return array(
			'source'         => self::SOURCE_ID,
			'source_label'   => self::SOURCE_LABEL,
			'source_tier'    => self::SOURCE_TIER,
			'ingredient_key' => $clean_key,
			'observations'   => $observations,
			'audits'         => $audits,
			'rejected'       => $rejected,
			'invalidation_events' => $invalidation_events, // In-memory only; not persisted by the current pipeline.
			'invalidation_audits' => $invalidation_audits,
			'counts'         => $counts,
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function adapt_product( string $ingredient_key, $raw_product, array $context = array() ): array {
		$clean_key   = trim( $ingredient_key );
		$observed_at = sp_adapter_resolve_observed_at( $context );

		if ( ! is_array( $raw_product ) ) {
			return $this->reject( 'malformed_payload', $clean_key, array(), $observed_at, $context );
		}

		if ( null === $observed_at ) {
			return $this->reject( 'invalid_observed_at', $clean_key, $raw_product, null, $context );
		}

		// Guard against prohibited aggregator / wholesale / municipal data injected into payload.
		$embedded_source = isset( $raw_product['source'] ) && is_string( $raw_product['source'] )
			? trim( $raw_product['source'] )
			: self::SOURCE_ID;
		if ( array_key_exists( 'source', $raw_product ) && ( ! is_string( $raw_product['source'] ) || self::SOURCE_ID !== strtolower( $embedded_source ) ) ) {
			return $this->reject( 'prohibited_price_source', $clean_key, $raw_product, $observed_at, $context );
		}
		$raw_url_check   = $this->extract_raw_url_string( $raw_product );
		if (
			sp_adapter_is_prohibited_source(
				$embedded_source,
				array(
					'url'         => $raw_url_check ?? '',
					'source_type' => $raw_product['source_type'] ?? '',
				)
			)
		) {
			return $this->reject( 'prohibited_price_source', $clean_key, $raw_product, $observed_at, $context );
		}

		// Resolve ingredient catalog definition and retail matching rule.
		$ingredients = isset( $context['ingredients'] ) && is_array( $context['ingredients'] )
			? $context['ingredients']
			: ( function_exists( 'sp_ingredients' ) ? sp_ingredients() : array() );
		$retail_map  = isset( $context['retail_map'] ) && is_array( $context['retail_map'] )
			? $context['retail_map']
			: ( function_exists( 'sp_retail_map' ) ? sp_retail_map() : array() );

		$ing  = $ingredients[ $clean_key ] ?? null;
		$rule = $retail_map[ $clean_key ] ?? null;

		if ( ! is_array( $ing ) || empty( $ing['unit'] ) || ! is_string( $ing['unit'] ) ) {
			return $this->reject( 'unknown_ingredient', $clean_key, $raw_product, $observed_at, $context );
		}
		if ( ! is_array( $rule ) || ! isset( $rule[0], $rule[1] ) ) {
			return $this->reject( 'unmapped_ingredient', $clean_key, $raw_product, $observed_at, $context );
		}

		// 1. Product ID & Persian/Arabic digit normalization (on local values only; input is never mutated).
		$product_id = sp_adapter_parse_positive_int( $raw_product['id'] ?? null );
		if ( null === $product_id ) {
			return $this->reject( 'invalid_product_id', $clean_key, $raw_product, $observed_at, $context );
		}

		$product_url = $this->resolve_product_url( $raw_product, $product_id );
		if ( false === $product_url ) {
			return $this->reject( 'invalid_product_url', $clean_key, $raw_product, $observed_at, $context, (string) $product_id );
		}

		// Explicit availability check — missing availability status is NEVER assumed available.
		if ( ! isset( $raw_product['status'] ) || ! is_string( $raw_product['status'] ) || '' === trim( $raw_product['status'] ) ) {
			return $this->reject( 'missing_availability_status', $clean_key, $raw_product, $observed_at, $context, (string) $product_id, $product_url );
		}
		$product_status = strtolower( trim( $raw_product['status'] ) );

		$is_explicitly_unavailable = false;
		$variant                   = array();

		if ( in_array( $product_status, self::UNAVAILABLE_STATUSES, true ) ) {
			$is_explicitly_unavailable = true;
			if ( isset( $raw_product['default_variant'] ) && is_array( $raw_product['default_variant'] ) ) {
				$variant = $raw_product['default_variant'];
			}
		} elseif ( 'marketable' === $product_status ) {
			if ( ! array_key_exists( 'default_variant', $raw_product ) || ! is_array( $raw_product['default_variant'] ) ) {
				return $this->reject( 'missing_variant_availability', $clean_key, $raw_product, $observed_at, $context, (string) $product_id, $product_url );
			}
			$variant = $raw_product['default_variant'];
			if ( ! isset( $variant['status'] ) || ! is_string( $variant['status'] ) || '' === trim( $variant['status'] ) ) {
				return $this->reject( 'missing_variant_availability', $clean_key, $raw_product, $observed_at, $context, (string) $product_id, $product_url );
			}
			$variant_status = strtolower( trim( $variant['status'] ) );
			if ( in_array( $variant_status, self::UNAVAILABLE_STATUSES, true ) ) {
				$is_explicitly_unavailable = true;
			} elseif ( 'marketable' !== $variant_status ) {
				return $this->reject( 'unknown_variant_availability_status', $clean_key, $raw_product, $observed_at, $context, (string) $product_id, $product_url );
			}
		} else {
			return $this->reject( 'unknown_availability_status', $clean_key, $raw_product, $observed_at, $context, (string) $product_id, $product_url );
		}

		// A stock-only update can invalidate an old offer but cannot supply a price.
		$norm_title = '';
		if ( ! $is_explicitly_unavailable ) {
			// 2. Title validation & normalization.
			if ( ! isset( $raw_product['title_fa'] ) || ! is_string( $raw_product['title_fa'] ) ) {
				return $this->reject( 'missing_product_title', $clean_key, $raw_product, $observed_at, $context, (string) $product_id, $product_url );
			}
			$norm_title = sp_adapter_norm_text( $raw_product['title_fa'] );
			if ( '' === $norm_title || strlen( $norm_title ) > 450 ) {
				return $this->reject( 'invalid_product_title', $clean_key, $raw_product, $observed_at, $context, (string) $product_id, $product_url );
			}

			// 3. Category & ingredient title matching (executed prior to availability branching so out-of-stock
			// items are verified to belong to this ingredient before emitting an unavailability tombstone).
			if ( isset( $raw_product['data_layer'] ) && ! is_array( $raw_product['data_layer'] ) ) {
				return $this->reject( 'malformed_data_layer', $clean_key, $raw_product, $observed_at, $context, (string) $product_id, $product_url );
			}
			$category = $raw_product['data_layer']['category'] ?? '';
			if ( ! is_string( $category ) ) {
				return $this->reject( 'malformed_category', $clean_key, $raw_product, $observed_at, $context, (string) $product_id, $product_url );
			}
			if ( ! preg_match( '/^\[(FF|DF),/', $category ) ) {
				return $this->reject( 'non_supermarket_category', $clean_key, $raw_product, $observed_at, $context, (string) $product_id, $product_url );
			}
			if ( '@vegetables' === $rule[0] && '[FF,صیفی و سبزیجات]' !== $category ) {
				return $this->reject( 'vegetable_category_mismatch', $clean_key, $raw_product, $observed_at, $context, (string) $product_id, $product_url );
			}

			if ( ! preg_match( '~^(?:' . $rule[1] . ')(?!\p{L})~u', $norm_title ) ) {
				return $this->reject( 'title_prefix_mismatch', $clean_key, $raw_product, $observed_at, $context, (string) $product_id, $product_url );
			}
			if ( ! empty( $rule[2] ) && preg_match( '~' . $rule[2] . '~u', $norm_title ) ) {
				return $this->reject( 'excluded_product_keyword', $clean_key, $raw_product, $observed_at, $context, (string) $product_id, $product_url );
			}
			if ( preg_match( '~(?<![\p{L}])(?:عمده|فله|کارتنی|فروش عمده|صنعتی|حلب)(?![\p{L}])~u', $norm_title ) ) {
				return $this->reject( 'wholesale_product_excluded', $clean_key, $raw_product, $observed_at, $context, (string) $product_id, $product_url );
			}
			if ( preg_match( '~(?<![\p{L}])(?:حدود|تقریبا|تقریبی|متغیر|بسته به وزن)(?![\p{L}])~u', $norm_title ) ) {
				return $this->reject( 'ambiguous_package_quantity', $clean_key, $raw_product, $observed_at, $context, (string) $product_id, $product_url );
			}
		} elseif ( is_string( $raw_product['title_fa'] ?? null ) ) {
			$norm_title = sp_adapter_norm_text( $raw_product['title_fa'] );
		}

		// Extract brand and location without fabricating missing metadata.
		$brand_meta    = sp_adapter_extract_brand( $raw_product, self::SOURCE_ID );
		$location_meta = sp_adapter_extract_location( $raw_product, $context );

		// 5. Unavailable observation path: emit tombstone observation so older available prices cannot reappear.
		if ( $is_explicitly_unavailable ) {
			$parsed_qty = function_exists( 'sp_retail_quantity' ) ? sp_retail_quantity( $norm_title, $ing ) : null;
			if ( null !== $parsed_qty ) {
				$qty_check = sp_adapter_validate_realistic_quantity( $clean_key, $ing, (float) $parsed_qty, $norm_title );
				if ( ! $qty_check['valid'] || ! sp_adapter_verify_structured_quantity_consistency( $raw_product, $ing, (float) $parsed_qty ) ) {
					$parsed_qty = null;
				}
			}

			$observation = array(
				'product_id'             => (string) $product_id,
				'ingredient_key'         => $clean_key,
				'source'                 => self::SOURCE_ID,
				'title'                  => $norm_title,
				'package_price'          => null,
				'package_quantity'       => null !== $parsed_qty ? (float) $parsed_qty : null,
				'unit'                   => $ing['unit'],
				'unit_price'             => null,
				'available'              => false,
				'regular_price_verified' => false,
				'brand_id'               => $brand_meta['brand_id'],
				'brand_name'             => $brand_meta['brand_name'],
				'brand_confidence'       => $brand_meta['confidence'],
				'needs_review'           => $brand_meta['needs_review'],
				'observed_at'            => $observed_at,
			);

			$audit = $this->build_audit_record(
				$clean_key,
				(string) $product_id,
				$product_url,
				$raw_product,
				$norm_title,
				null,
				$brand_meta,
				$location_meta,
				$observed_at,
				false
			);

			return array(
				'accepted'    => true,
				'status'      => 'unavailable',
				'reason'      => null,
				'observation' => $observation,
				'audit'       => $audit,
			);
		}

		// 6. Available product price & quantity verification.
		if ( ! isset( $variant['price'] ) || ! is_array( $variant['price'] ) ) {
			return $this->reject( 'missing_price_payload', $clean_key, $raw_product, $observed_at, $context, (string) $product_id, $product_url );
		}
		$raw_price = $variant['price'];

		if ( ! empty( $raw_price['is_locked_for_digiplus'] ) ) {
			return $this->reject( 'membership_locked_price', $clean_key, $raw_product, $observed_at, $context, (string) $product_id, $product_url );
		}

		$order_limit = array_key_exists( 'order_limit', $raw_price )
			? sp_adapter_parse_non_negative_int( $raw_price['order_limit'] )
			: 1;
		if ( null === $order_limit || $order_limit < 1 ) {
			return $this->reject( 'invalid_order_limit', $clean_key, $raw_product, $observed_at, $context, (string) $product_id, $product_url );
		}

		$min_order_limit = array_key_exists( 'min_order_limit', $raw_price )
			? sp_adapter_parse_non_negative_int( $raw_price['min_order_limit'] )
			: 1;
		if ( null === $min_order_limit || $min_order_limit > 1 ) {
			return $this->reject( 'wholesale_min_order_limit', $clean_key, $raw_product, $observed_at, $context, (string) $product_id, $product_url );
		}

		$selling_rial = sp_adapter_parse_positive_int( $raw_price['selling_price'] ?? null );
		if ( null === $selling_rial ) {
			return $this->reject( 'invalid_selling_price', $clean_key, $raw_product, $observed_at, $context, (string) $product_id, $product_url );
		}

		// Verified regular price check: NEVER substitute selling_price when rrp_price is missing or invalid.
		$rrp_rial = sp_adapter_parse_positive_int( $raw_price['rrp_price'] ?? null );
		if ( null === $rrp_rial ) {
			return $this->reject( 'missing_regular_price', $clean_key, $raw_product, $observed_at, $context, (string) $product_id, $product_url );
		}
		if ( $rrp_rial < $selling_rial ) {
			return $this->reject( 'regular_price_below_selling_price', $clean_key, $raw_product, $observed_at, $context, (string) $product_id, $product_url );
		}

		$discount_pct = 0;
		if ( isset( $raw_price['discount_percent'] ) && null !== $raw_price['discount_percent'] && '' !== $raw_price['discount_percent'] ) {
			$parsed_disc = sp_adapter_parse_non_negative_int( $raw_price['discount_percent'] );
			if ( null === $parsed_disc || $parsed_disc >= 95 ) {
				return $this->reject( 'invalid_discount_percent', $clean_key, $raw_product, $observed_at, $context, (string) $product_id, $product_url );
			}
			$discount_pct = $parsed_disc;
		}

		$has_promo_flag = $discount_pct > 0 || ! empty( $raw_price['is_incredible'] ) || ! empty( $raw_price['is_promotion'] );
		if ( $has_promo_flag && $rrp_rial === $selling_rial ) {
			return $this->reject( 'unverified_discounted_regular_price', $clean_key, $raw_product, $observed_at, $context, (string) $product_id, $product_url );
		}

		// Prepare a local normalized copy for `sp_retail_offer()` without mutating `$raw_product`.
		$offer_input                                                = $raw_product;
		$offer_input['id']                                          = $product_id;
		$offer_input['status']                                      = 'marketable';
		$offer_input['default_variant']                             = $variant;
		$offer_input['default_variant']['status']                   = 'marketable';
		$offer_input['default_variant']['price']                    = $raw_price;
		$offer_input['default_variant']['price']['rrp_price']       = $rrp_rial;
		$offer_input['default_variant']['price']['selling_price']   = $selling_rial;
		$offer_input['default_variant']['price']['order_limit']     = $order_limit;
		$offer_input['default_variant']['price']['min_order_limit'] = $min_order_limit;
		if ( $discount_pct > 0 ) {
			$offer_input['default_variant']['price']['discount_percent'] = $discount_pct;
		}

		if ( ! function_exists( 'sp_retail_offer' ) ) {
			return $this->reject( 'missing_retail_offer_dependency', $clean_key, $raw_product, $observed_at, $context, (string) $product_id, $product_url );
		}

		// Delegate core offer calculation (including single Rial -> Toman `/ 10` conversion and `sp_retail_quantity`) to `sp_retail_offer()`.
		$offer = sp_retail_offer( $offer_input, $rule, $ing );
		if ( ! is_array( $offer ) || empty( $offer['qty'] ) || ! is_finite( (float) $offer['qty'] ) ) {
			return $this->reject( 'ambiguous_or_invalid_quantity', $clean_key, $raw_product, $observed_at, $context, (string) $product_id, $product_url );
		}

		$package_quantity = (float) $offer['qty'];

		// Validate realistic retail quantity bounds and structured package consistency.
		$realistic_check = sp_adapter_validate_realistic_quantity( $clean_key, $ing, $package_quantity, $norm_title );
		if ( ! $realistic_check['valid'] ) {
			return $this->reject(
				$realistic_check['reason'] ?? 'unrealistic_package_quantity',
				$clean_key,
				$raw_product,
				$observed_at,
				$context,
				(string) $product_id,
				$product_url
			);
		}

		if ( ! sp_adapter_verify_structured_quantity_consistency( $raw_product, $ing, $package_quantity ) ) {
			return $this->reject( 'inconsistent_package_size', $clean_key, $raw_product, $observed_at, $context, (string) $product_id, $product_url );
		}

		// `sp_retail_offer()` converts Rial to Toman ONCE (`$offer['total'] = $rrp_rial / 10`).
		// Preserve full floating-point precision without premature rounding or double conversion.
		$package_price_toman = (float) $offer['total'];
		$unit_price_toman    = $package_price_toman / $package_quantity;

		if ( ! is_finite( $package_price_toman ) || $package_price_toman <= 0.0 || ! is_finite( $unit_price_toman ) || $unit_price_toman < 100.0 || $unit_price_toman > 500000000.0 ) {
			return $this->reject( 'unrealistic_unit_price', $clean_key, $raw_product, $observed_at, $context, (string) $product_id, $product_url );
		}

		$observation = array(
			'product_id'             => (string) $product_id,
			'ingredient_key'         => $clean_key,
			'source'                 => self::SOURCE_ID,
			'title'                  => $offer['title'],
			'package_price'          => $package_price_toman,
			'package_quantity'       => $package_quantity,
			'unit'                   => $ing['unit'],
			'unit_price'             => $unit_price_toman,
			'available'              => true,
			'regular_price_verified' => true,
			'brand_id'               => $brand_meta['brand_id'],
			'brand_name'             => $brand_meta['brand_name'],
			'brand_confidence'       => $brand_meta['confidence'],
			'needs_review'           => $brand_meta['needs_review'],
			'observed_at'            => $observed_at,
		);

		$price_evidence = array(
			'currency_raw'           => 'IRR',
			'currency_normalized'    => 'IRT',
			'rial_to_toman_factor'   => 0.1,
			'rrp_price_rial'         => $rrp_rial,
			'selling_price_rial'     => $selling_rial,
			'package_price_toman'    => $package_price_toman,
			'unit_price_toman'       => $unit_price_toman,
			'discount_percent'       => $discount_pct,
			'is_incredible'          => ! empty( $raw_price['is_incredible'] ),
			'is_promotion'           => ! empty( $raw_price['is_promotion'] ),
			'is_locked_for_digiplus' => false,
			'regular_price_verified' => true,
		);

		$audit = $this->build_audit_record(
			$clean_key,
			(string) $product_id,
			$product_url,
			$raw_product,
			$offer['title'],
			$price_evidence,
			$brand_meta,
			$location_meta,
			$observed_at,
			true
		);

		return array(
			'accepted'    => true,
			'status'      => 'available',
			'reason'      => null,
			'observation' => $observation,
			'audit'       => $audit,
		);
	}

	/**
	 * Extract raw URL string from Digikala product payload if present.
	 *
	 * @param array<string,mixed> $raw_product Raw product payload.
	 * @return string|null
	 */
	private function extract_raw_url_string( array $raw_product ): ?string {
		if ( isset( $raw_product['url'] ) && is_string( $raw_product['url'] ) ) {
			return trim( $raw_product['url'] );
		}
		if ( isset( $raw_product['url'] ) && is_array( $raw_product['url'] ) && isset( $raw_product['url']['uri'] ) && is_string( $raw_product['url']['uri'] ) ) {
			return trim( $raw_product['url']['uri'] );
		}
		return null;
	}

	/**
	 * Resolve and validate the direct Digikala product URL.
	 *
	 * Returns canonical `https://www.digikala.com/product/dkp-{id}/` when payload omits `url`,
	 * normalizes relative Digikala URIs (`/product/dkp-{id}/...`), and returns `false` if a non-Digikala
	 * or mismatched product ID URL is supplied.
	 *
	 * @param array<string,mixed> $raw_product Raw product payload.
	 * @param int                 $product_id  Validated positive product ID.
	 * @return string|false Direct product URL string, or false if malformed/mismatched.
	 */
	private function resolve_product_url( array $raw_product, int $product_id ) {
		$canonical = 'https://www.digikala.com/product/dkp-' . $product_id . '/';
		if ( ! array_key_exists( 'url', $raw_product ) || null === $raw_product['url'] ) {
			return $canonical;
		}

		$raw_uri = $this->extract_raw_url_string( $raw_product );
		if ( null === $raw_uri ) {
			return false;
		}
		if ( '' === $raw_uri ) {
			return $canonical;
		}

		if ( 0 === strpos( $raw_uri, '/' ) ) {
			if ( ! preg_match( '~^/product/dkp-' . $product_id . '(?:/|$)~', $raw_uri ) ) {
				return false;
			}
			return 'https://www.digikala.com' . $raw_uri;
		}

		if ( preg_match( '~^https?://(?:www\.)?digikala\.com(/product/dkp-' . $product_id . '(?:/.*)?)$~i', $raw_uri, $m ) ) {
			return 'https://www.digikala.com' . $m[1];
		}

		return false;
	}

	/**
	 * Build a separated audit record preserving URL, raw price evidence, brand extraction provenance,
	 * and unfabricated location metadata.
	 *
	 * @param string                   $ingredient_key Canonical ingredient key.
	 * @param string                   $product_id     Validated product ID or empty string.
	 * @param string|null              $product_url    Direct product URL or null.
	 * @param array<string,mixed>      $raw_product    Raw payload.
	 * @param string                   $norm_title     Normalized title.
	 * @param array<string,mixed>|null $price_evidence Raw and converted price audit block.
	 * @param array<string,mixed>      $brand_meta     Normalized brand extraction block.
	 * @param array<string,mixed>      $location_meta  Location metadata block.
	 * @param string|null              $observed_at    ISO-8601 observation timestamp.
	 * @param bool                     $available      Availability flag.
	 * @return array<string,mixed>
	 */
	private function build_audit_record(
		string $ingredient_key,
		string $product_id,
		?string $product_url,
		array $raw_product,
		string $norm_title,
		?array $price_evidence,
		array $brand_meta,
		array $location_meta,
		?string $observed_at,
		bool $available
	): array {
		$variant = isset( $raw_product['default_variant'] ) && is_array( $raw_product['default_variant'] )
			? $raw_product['default_variant']
			: array();

		if ( null === $price_evidence ) {
			$raw_p          = isset( $variant['price'] ) && is_array( $variant['price'] ) ? $variant['price'] : array();
			$price_evidence = array(
				'currency_raw'           => 'IRR',
				'currency_normalized'    => 'IRT',
				'rial_to_toman_factor'   => 0.1,
				'rrp_price_rial'         => $raw_p['rrp_price'] ?? null,
				'selling_price_rial'     => $raw_p['selling_price'] ?? null,
				'package_price_toman'    => null,
				'unit_price_toman'       => null,
				'discount_percent'       => $raw_p['discount_percent'] ?? null,
				'is_incredible'          => ! empty( $raw_p['is_incredible'] ),
				'is_promotion'           => ! empty( $raw_p['is_promotion'] ),
				'is_locked_for_digiplus' => ! empty( $raw_p['is_locked_for_digiplus'] ),
				'regular_price_verified' => false,
			);
		}

		return array(
			'source'           => self::SOURCE_ID,
			'source_tier'      => self::SOURCE_TIER,
			'ingredient_key'   => $ingredient_key,
			'product_id'       => $product_id,
			'product_url'      => $product_url,
			'raw_title'        => isset( $raw_product['title_fa'] ) && is_string( $raw_product['title_fa'] ) ? $raw_product['title_fa'] : '',
			'normalized_title' => $norm_title,
			'available'        => $available,
			'raw_status'       => isset( $raw_product['status'] ) && is_string( $raw_product['status'] ) ? $raw_product['status'] : null,
			'variant_status'   => isset( $variant['status'] ) && is_string( $variant['status'] ) ? $variant['status'] : null,
			'price_evidence'   => $price_evidence,
			'extraction'       => array(
				'offer_extractor' => 'sp_retail_offer',
				'brand_extractor' => function_exists( 'sp_brand_extract' ) ? 'sp_brand_extract' : 'unavailable',
				'brand_method'    => $brand_meta['method'],
				'raw_brand'       => $brand_meta['raw_brand'],
				'category'        => isset( $raw_product['data_layer']['category'] ) && is_string( $raw_product['data_layer']['category'] )
					? $raw_product['data_layer']['category']
					: '',
				'variant_id'      => isset( $variant['id'] ) && ( is_int( $variant['id'] ) || is_string( $variant['id'] ) )
					? (string) $variant['id']
					: null,
			),
			'location'         => $location_meta,
			'observed_at'      => $observed_at,
		);
	}

	/**
	 * Build a standardized rejection response with diagnostic audit trail.
	 *
	 * @param string              $reason         Stable English rejection reason code.
	 * @param string              $ingredient_key Target ingredient key.
	 * @param array<string,mixed> $raw_product    Raw payload (empty array if non-array input).
	 * @param string|null         $observed_at    Observation timestamp.
	 * @param array<string,mixed> $context        Transformation context.
	 * @param string              $product_id     Optional validated product ID.
	 * @param string|null         $product_url    Optional validated product URL.
	 * @return array<string,mixed>
	 */
	private function reject(
		string $reason,
		string $ingredient_key,
		array $raw_product,
		?string $observed_at,
		array $context,
		string $product_id = '',
		?string $product_url = null
	): array {
		$raw_title     = isset( $raw_product['title_fa'] ) && is_string( $raw_product['title_fa'] ) ? $raw_product['title_fa'] : '';
		$norm_title    = '' !== $raw_title ? sp_adapter_norm_text( $raw_title ) : '';
		$location_meta = sp_adapter_extract_location( $raw_product, $context );
		$empty_brand   = array(
			'brand_id'     => '',
			'brand_name'   => '',
			'raw_brand'    => '',
			'method'       => 'skipped',
			'confidence'   => 'low',
			'needs_review' => true,
		);

		// These reasons occur only after source, ingredient, product ID, URL,
		// availability, title and supermarket category have been validated.
		// This separate in-memory event means price unverified, not out of stock.
		$eligible_reasons = array(
			'missing_price_payload', 'membership_locked_price', 'invalid_order_limit',
			'wholesale_min_order_limit', 'invalid_selling_price', 'missing_regular_price',
			'regular_price_below_selling_price', 'invalid_discount_percent',
			'unverified_discounted_regular_price', 'ambiguous_or_invalid_quantity',
			'unrealistic_package_quantity', 'inconsistent_package_size', 'unrealistic_unit_price',
		);
		$event = null;
		if ( in_array( $reason, $eligible_reasons, true ) && '' !== $product_id && null !== $product_url && null !== $observed_at ) {
			$event = array(
				'source' => self::SOURCE_ID, 'product_id' => $product_id,
				'ingredient_key' => $ingredient_key, 'observed_at' => $observed_at,
				'available' => true, 'regular_price_verified' => false,
			);
		}

		return array(
			'invalidation_event' => $event,
			'accepted'    => false,
			'status'      => 'rejected',
			'reason'      => $reason,
			'observation' => null,
			'audit'       => $this->build_audit_record(
				$ingredient_key,
				$product_id,
				$product_url,
				$raw_product,
				$norm_title,
				null,
				$empty_brand,
				$location_meta,
				$observed_at,
				false
			),
		);
	}
}

/**
 * Pure, modular registry for retail supermarket price adapters.
 *
 * Allows registering additional retail store adapters (e.g. Tier 1/2/3 supermarkets)
 * without modifying core aggregation or existing adapters, while strictly rejecting
 * prohibited aggregator/wholesale/municipal sources.
 */
final class SP_Price_Adapter_Registry {

	/**
	 * Registered adapters keyed by canonical source_id.
	 *
	 * @var array<string,SP_Price_Source_Adapter_Interface>
	 */
	private array $adapters = array();

	/**
	 * Register a retail source adapter.
	 *
	 * @param SP_Price_Source_Adapter_Interface $adapter Adapter instance.
	 * @throws InvalidArgumentException If source ID is invalid, prohibited, or tier is out of bounds.
	 */
	public function register( SP_Price_Source_Adapter_Interface $adapter ): void {
		$source_id = strtolower( trim( $adapter->get_source_id() ) );
		if ( '' === $source_id || ! preg_match( '/^[a-z0-9][a-z0-9_-]{1,63}$/', $source_id ) ) {
			throw new InvalidArgumentException( 'Invalid price adapter source identifier: ' . $source_id );
		}
		if ( ! in_array( $source_id, array( 'digikala_fresh', 'snapp_market', 'okala' ), true ) || sp_adapter_is_prohibited_source( $source_id ) ) {
			throw new InvalidArgumentException( 'Prohibited non-retail or aggregator price source: ' . $source_id );
		}
		if ( isset( $this->adapters[ $source_id ] ) ) {
			throw new InvalidArgumentException( 'Duplicate adapter: ' . $source_id );
		}
		$tier = $adapter->get_source_tier();
		if ( $tier < 1 || $tier > 3 ) {
			throw new InvalidArgumentException( 'Adapter tier must be between 1 and 3 for source: ' . $source_id );
		}
		$this->adapters[ $source_id ] = $adapter;
	}

	/**
	 * Check whether an adapter is registered for a source ID.
	 *
	 * @param string $source_id Source identifier.
	 * @return bool
	 */
	public function has( string $source_id ): bool {
		$key = strtolower( trim( $source_id ) );
		return isset( $this->adapters[ $key ] );
	}

	/**
	 * Retrieve a registered adapter by source ID.
	 *
	 * @param string $source_id Source identifier.
	 * @return SP_Price_Source_Adapter_Interface|null
	 */
	public function get( string $source_id ): ?SP_Price_Source_Adapter_Interface {
		$key = strtolower( trim( $source_id ) );
		return $this->adapters[ $key ] ?? null;
	}

	/**
	 * Return all registered adapters keyed by source ID.
	 *
	 * @return array<string,SP_Price_Source_Adapter_Interface>
	 */
	public function all(): array {
		return $this->adapters;
	}

	/**
	 * Adapt raw products for an ingredient using a specific registered source adapter.
	 *
	 * @param string              $source_id      Registered store source ID.
	 * @param string              $ingredient_key Canonical Soodpaz ingredient key.
	 * @param array<int,mixed>    $raw_products   Raw store product payloads.
	 * @param array<string,mixed> $context        Requires observed_at. Location is optional.
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException If source is prohibited or unregistered.
	 */
	public function adapt(
		string $source_id,
		string $ingredient_key,
		array $raw_products,
		array $context = array()
	): array {
		$key = strtolower( trim( $source_id ) );
		if ( sp_adapter_is_prohibited_source( $key ) ) {
			throw new InvalidArgumentException( 'Prohibited price source cannot be adapted: ' . $source_id );
		}
		$adapter = $this->get( $key );
		if ( null === $adapter ) {
			throw new InvalidArgumentException( 'Unregistered price source adapter: ' . $source_id );
		}
		return $adapter->adapt_products( $ingredient_key, $raw_products, $context );
	}
}

/**
 * Create a fresh default adapter registry containing active Phase 3 adapters (Digikala Fresh only).
 *
 * @return SP_Price_Adapter_Registry
 */
function sp_make_default_price_adapter_registry(): SP_Price_Adapter_Registry {
	$registry = new SP_Price_Adapter_Registry();
	$registry->register( new SP_Digikala_Fresh_Adapter() );
	return $registry;
}

/**
 * Pure convenience entrypoint to adapt raw products from one or more registered sources
 * into unified Phase 2 observations and separated audit trails.
 *
 * @param string                         $ingredient_key     Canonical Soodpaz ingredient key.
 * @param array<string,array<int,mixed>> $products_by_source Map of `[source_id => raw_products_array]`.
 * @param array<string,mixed>            $context            Shared or per-source transformation context.
 * @param SP_Price_Adapter_Registry|null $registry           Optional custom registry (defaults to Phase 3 registry).
 * @return array{
 *     ingredient_key: string,
 *     observations: array<int,array<string,mixed>>,
 *     audits: array<int,array<string,mixed>>,
 *     rejected: array<int,array<string,mixed>>,
 *     sources: array<string,array{total:int, available:int, unavailable:int, rejected:int}>
 * }
 */
function sp_adapt_multi_source_products(
	string $ingredient_key,
	array $products_by_source,
	array $context = array(),
	?SP_Price_Adapter_Registry $registry = null
): array {
	$reg          = $registry ?? sp_make_default_price_adapter_registry();
	$clean_key    = trim( $ingredient_key );
	$observations = array();
	$audits       = array();
	$rejected     = array();
	$invalidation_events = array();
	$invalidation_audits = array();
	$sources      = array();

	foreach ( $products_by_source as $source_id => $raw_products ) {
		if ( ! is_string( $source_id ) || ! is_array( $raw_products ) ) {
			continue;
		}
		$source_ctx = $context;
		if ( isset( $context['source_contexts'][ $source_id ] ) && is_array( $context['source_contexts'][ $source_id ] ) ) {
			$source_ctx = array_merge( $context, $context['source_contexts'][ $source_id ] );
		}
		$batch = $reg->adapt( $source_id, $clean_key, $raw_products, $source_ctx );
		foreach ( $batch['observations'] as $obs ) {
			$observations[] = $obs;
		}
		foreach ( $batch['audits'] as $audit ) {
			$audits[] = $audit;
		}
		$events = $batch['invalidation_events'] ?? array();
		$event_audits = $batch['invalidation_audits'] ?? array();
		if ( ! is_array( $events ) || ! is_array( $event_audits ) || array_keys( $events ) !== array_keys( $event_audits ) ) {
			throw new UnexpectedValueException( 'Invalid invalidation event audit alignment.' );
		}
		foreach ( $events as $idx => $event ) {
			$audit = $event_audits[ $idx ];
			if ( ! is_array( $event ) || ! is_array( $audit ) ) {
				throw new UnexpectedValueException( 'Invalid invalidation event.' );
			}
			if ( ( $event['source'] ?? null ) !== strtolower( trim( $source_id ) )
				|| ( $batch['source'] ?? null ) !== $event['source']
				|| ( $event['ingredient_key'] ?? null ) !== $clean_key
				|| true !== ( $event['available'] ?? null )
				|| false !== ( $event['regular_price_verified'] ?? null )
				|| 'price_unverified' !== ( $audit['event_type'] ?? null )
				|| ! is_array( $audit['location'] ?? null ) ) {
				throw new UnexpectedValueException( 'Invalid invalidation event source or status.' );
			}
			foreach ( array( 'source', 'ingredient_key', 'product_id', 'observed_at', 'available' ) as $field ) {
				if ( ! isset( $event[ $field ], $audit[ $field ] ) || $event[ $field ] !== $audit[ $field ] ) {
					throw new UnexpectedValueException( 'Invalid invalidation event audit identity.' );
				}
			}
			$invalidation_events[] = $event;
			$invalidation_audits[] = $audit;
		}
		foreach ( $batch['rejected'] as $rej ) {
			$rejected[] = $rej;
		}
		$sources[ $batch['source'] ] = $batch['counts'];
	}

	return array(
		'ingredient_key' => $clean_key,
		'observations'   => $observations,
		'audits'         => $audits,
		'rejected'       => $rejected,
		'invalidation_events' => $invalidation_events,
		'invalidation_audits' => $invalidation_audits,
		'sources'        => $sources,
	);
}
