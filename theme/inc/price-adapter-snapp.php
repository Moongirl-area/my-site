<?php
/**
 * Soodpaz Phase 4B — Snapp Market Price Adapter (Authorized Intermediate Data Contract).
 *
 * Pure data-transformation adapter implementing `SP_Price_Source_Adapter_Interface`
 * for authorized Snapp Market single-vendor retail product records.
 *
 * IMPORTANT CONTRACT NOTICE:
 * This module consumes Soodpaz's documented intermediate input contract for authorized
 * single-store supermarket product feeds/extracts. It does NOT represent, reverse-engineer,
 * or claim to match Snapp Market's internal API, performs no network I/O, and is NOT
 * automatically activated in the default production registry.
 *
 * Documented Intermediate Input Contract (`$raw_product` associative array):
 * - product_id       (int|string, required): Positive catalog product identifier (e.g. 4484874).
 * - vendor_id        (string, required): Explicit single-store/branch identifier (e.g. '3eezkj').
 * - vendor_name      (string, optional): Store display title for audit records.
 * - title            (string, required when available): Full Persian retail product title (e.g. 'کره حیوانی کاله ۱۰۰ گرمی').
 * - available        (bool, required): Explicit boolean stock availability (`true` or `false`; never inferred).
 * - currency         (string, required when available=true): Explicit currency denomination:
 *       - Toman tokens: 'IRT', 'TOMAN', 'تومان', 'تومانء'
 *       - Rial tokens:  'IRR', 'RIAL', 'ریال'
 *       (Missing, ambiguous, or unrecognized currency tokens are rejected.)
 * - regular_price_verified (bool, required true for available offers): upstream evidence of regular price.
 * - regular_price    (int|float|string, required when available=true): Undiscounted consumer retail price
 *       in the declared `currency`. Strings containing marketplace floor prefixes such as 'از' are rejected.
 * - selling_price    (int|float|string, optional): Effective checkout price in `currency` (<= regular_price).
 * - price_label      (string, optional): Raw display label (checked to reject 'از ...', 'خرید اول', 'ویژه پرو').
 * - section_title    (string, optional): Shelf/carousel header (checked to reject 'ویژه خرید اول!').
 * - discount_percent (int|float|string, optional): Declared discount percentage (0..94).
 * - promotion_type   (string, optional): Promotion tag (rejects first-order, membership/Pro, marketplace floor).
 * - is_first_purchase / is_pro_exclusive / is_marketplace_min / is_wholesale / is_bulk (bool, optional):
 *       Explicit disqualifying flags; any truthy value causes rejection.
 * - min_order_qty / max_order_qty (int|string, optional): Order bounds (`min_order_qty > 1` rejected as wholesale).
 * - brand            (string|array, optional): Structured brand metadata passed through to `sp_brand_extract()`.
 * - category         (string, optional): Store category path/label.
 * - package_spec     (array, optional): Structured net package metadata (`net_weight_g`, `net_volume_ml`,
 *       `count`, or `quantity` + `unit`) cross-checked against parsed title quantity.
 * - url              (string, optional): Direct `snapp.market` product/store URL for audit evidence.
 * - location         (array, optional): `{city: string, province?: string, region?: string, verified?: bool}`
 *       (Missing location is kept unknown and unverified; cross-city mixing is blocked.)
 *
 * @package Soodpaz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! interface_exists( 'SP_Price_Source_Adapter_Interface' ) && file_exists( __DIR__ . '/price-adapters.php' ) ) {
	require_once __DIR__ . '/price-adapters.php';
}

/**
 * Normalize a city name or slug into a canonical lowercase identifier for cross-city isolation
 * without fabricating location data when empty.
 *
 * @param mixed $raw_city Raw city string (Persian or Latin).
 * @return string|null Canonical city token (e.g. 'tehran', 'isfahan') or null if empty/invalid.
 */
function sp_snapp_canonicalize_city( $raw_city ): ?string {
	if ( ! is_string( $raw_city ) ) {
		return null;
	}
	$norm = sp_adapter_norm_text( $raw_city );
	$norm = strtolower( trim( $norm ) );
	if ( '' === $norm ) {
		return null;
	}

	$known_cities = array(
		'تهران'      => 'tehran',
		'tehran'     => 'tehran',
		'کرج'        => 'karaj',
		'karaj'      => 'karaj',
		'اصفهان'     => 'isfahan',
		'isfahan'    => 'isfahan',
		'esfahan'    => 'isfahan',
		'مشهد'       => 'mashhad',
		'mashhad'    => 'mashhad',
		'شیراز'      => 'shiraz',
		'shiraz'     => 'shiraz',
		'تبریز'      => 'tabriz',
		'tabriz'     => 'tabriz',
		'قم'         => 'qom',
		'qom'        => 'qom',
		'اهواز'      => 'ahvaz',
		'ahvaz'      => 'ahvaz',
		'رشت'        => 'rasht',
		'rasht'      => 'rasht',
		'کرمانشاه'   => 'kermanshah',
		'kermanshah' => 'kermanshah',
		'ارومیه'     => 'urmia',
		'urmia'      => 'urmia',
		'یزد'        => 'yazd',
		'yazd'       => 'yazd',
		'کرمان'      => 'kerman',
		'kerman'     => 'kerman',
		'همدان'      => 'hamedan',
		'hamedan'    => 'hamedan',
		'قزوین'      => 'qazvin',
		'qazvin'     => 'qazvin',
		'ساری'       => 'sari',
		'sari'       => 'sari',
	);

	return $known_cities[ $norm ] ?? $norm;
}

/**
 * Parse an explicit currency identifier into a conversion multiplier to Tomans.
 *
 * Rejects missing, ambiguous, foreign, or unverified currency labels.
 *
 * @param mixed $currency Raw currency field.
 * @return array{code:string, factor:float}|null `'IRT'` (1.0) or `'IRR'` (0.1), or null if uncertain.
 */
function sp_snapp_parse_currency( $currency ): ?array {
	if ( ! is_string( $currency ) ) {
		return null;
	}
	$clean = sp_adapter_norm_text( $currency );
	$clean = strtolower( trim( str_replace( array( '.', 'ء' ), '', $clean ) ) );
	if ( '' === $clean ) {
		return null;
	}

	if ( in_array( $clean, array( 'irt', 'toman', 'tomans', 'tm', 'تومان', 'تومن' ), true ) ) {
		return array(
			'code'   => 'IRT',
			'factor' => 1.0,
		);
	}

	if ( in_array( $clean, array( 'irr', 'rial', 'rials', 'ریال' ), true ) ) {
		return array(
			'code'   => 'IRR',
			'factor' => 0.1,
		);
	}

	return null;
}

/**
 * Parse a monetary value while detecting marketplace minimum-price markers ("از ...")
 * and non-numeric formatting contamination.
 *
 * @param mixed $raw_price Candidate monetary value.
 * @param string $currency_code Declared currency, IRR or IRT.
 * @return array{ok:bool, value:?float, reason:?string}
 */
function sp_snapp_parse_money_amount( $raw_price, string $currency_code ): array {
	if ( is_bool( $raw_price ) || null === $raw_price || is_array( $raw_price ) || is_object( $raw_price ) ) {
		return array(
			'ok'     => false,
			'value'  => null,
			'reason' => 'invalid_price_value',
		);
	}

	if ( is_int( $raw_price ) || is_float( $raw_price ) ) {
		$val = (float) $raw_price;
		if ( ! is_finite( $val ) || $val <= 0.0 ) {
			return array(
				'ok'     => false,
				'value'  => null,
				'reason' => 'non_positive_price',
			);
		}
		return array(
			'ok'     => true,
			'value'  => $val,
			'reason' => null,
		);
	}

	if ( ! is_string( $raw_price ) ) {
		return array(
			'ok'     => false,
			'value'  => null,
			'reason' => 'invalid_price_value',
		);
	}

	$norm = sp_adapter_norm_text( $raw_price );
	if ( '' === $norm ) {
		return array(
			'ok'     => false,
			'value'  => null,
			'reason' => 'missing_price_value',
		);
	}

	// Reject marketplace minimum-price expressions such as "از 149,900 تومان" or range expressions.
	if ( preg_match( '~(?:^|\s)از(?:\s|\d)|(?:\bfrom\b)|(?:تا|الی|-|–)~iu', $norm ) ) {
		return array(
			'ok'     => false,
			'value'  => null,
			'reason' => 'marketplace_minimum_price_rejected',
		);
	}

	// Never silently change the denomination or repair malformed thousands groups.
	if ( preg_match( '~(تومانء|تومان|تومن|ریال|irt|irr|toman|rial)$~iu', $norm, $match ) ) {
		if ( sp_snapp_parse_currency( $match[1] )['code'] !== $currency_code ) {
			return array( 'ok' => false, 'value' => null, 'reason' => 'currency_mismatch' );
		}
		$norm = trim( substr( $norm, 0, -strlen( $match[1] ) ) );
	}
	$stripped = sp_agg_parse_float( $norm );
	if ( null === $stripped ) {
		return array(
			'ok'     => false,
			'value'  => null,
			'reason' => 'malformed_price_string',
		);
	}

	$val = (float) $stripped;
	if ( ! is_finite( $val ) || $val <= 0.0 ) {
		return array(
			'ok'     => false,
			'value'  => null,
			'reason' => 'non_positive_price',
		);
	}

	return array(
		'ok'     => true,
		'value'  => $val,
		'reason' => null,
	);
}

/**
 * Prepare a normalized Snapp Market product title for Soodpaz quantity extraction.
 *
 * Unwraps parenthesized single-measure quantities common in Snapp Market catalog titles
 * such as `برنج هاشمی برکت (یک کیلوگرم)` or `رب گوجه (۸۰۰ گرم)` while rejecting titles
 * containing multiple conflicting parenthesized or inline measurements.
 *
 * @param string $norm_title Already digit- and character-normalized product title.
 * @return string|null Clean title ready for `sp_retail_quantity()`, or null if conflicting quantities exist.
 */
function sp_snapp_prepare_quantity_title( string $norm_title ): ?string {
	// Reject approximations and gift bundles upfront.
	if ( preg_match( '~(?<![\p{L}])(?:حدود|تقریبا|تقریبی|متغیر|بسته به وزن|هدیه|اشانتیون|رایگان)(?![\p{L}])~u', $norm_title ) ) {
		return null;
	}

	// Unwrap parentheses that strictly wrap a quantity/count phrase so `sp_retail_quantity()` can parse cleanly,
	// e.g. "(5 کیلوگرم)" -> " 5 کیلوگرم ", "(یک کیلوگرم)" -> " یک کیلوگرم ", "(بسته 4 عددی)" -> " بسته 4 عددی ".
	$unwrapped = preg_replace(
		'~\(\s*((?:بسته\s*)?(?:\d+(?:\.\d+)?|یک|نیم|ربع)\s*(?:کیلو ?گرم|کیلو|گرم|میلی ?لیتر|لیتر|سی ?سی|مثقال|میل|عدد[ی]?|تایی|تا|kg|gr|g|ml|cc|l)(?:یی|ی)?)\s*\)~iu',
		' $1 ',
		$norm_title
	);
	$unwrapped = trim( (string) preg_replace( '/\s+/u', ' ', (string) $unwrapped ) );

	// Detect conflicting duplicate weight/volume tokens in the same title (e.g. "کره 100 گرمی 250 گرم").
	$measure_re = '~(?<![\p{L}\d.])(\d+(?:\.\d+)?|یک|نیم|ربع)\s*(کیلو ?گرم|کیلو|گرم|میلی ?لیتر|لیتر|سی ?سی|مثقال|میل|kg|gr|g|ml|cc|l)(?:یی|ی)?(?![\p{L}\d])~iu';
	if ( preg_match_all( $measure_re, $unwrapped, $matches ) > 1 ) {
		return null;
	}

	return $unwrapped;
}

/**
 * Modular Snapp Market Tier-1 Retail Price Adapter.
 *
 * Processes authorized single-store Snapp Market intermediate records into Phase 2
 * observations (`source => 'snapp_market'`) with vendor-scoped product identity
 * (`{vendor_id}:{product_id}`), strict regular-price enforcement, and city isolation.
 */
final class SP_Snapp_Market_Adapter implements SP_Price_Source_Adapter_Interface {

	public const SOURCE_ID    = 'snapp_market';
	public const SOURCE_LABEL = 'اسنپ‌مارکت';
	public const SOURCE_TIER  = 1;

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

		$staged = array();
		$cities = array();

		foreach ( array_values( $raw_products ) as $idx => $raw_product ) {
			$adapted  = $this->adapt_product( $clean_key, $raw_product, $context );
			$staged[] = array(
				'index'   => $idx,
				'adapted' => $adapted,
			);

			if ( $adapted['accepted'] ) {
				$canon_city            = $adapted['audit']['location']['canonical_city'] ?? null;
				$city_token            = is_string( $canon_city ) && '' !== $canon_city ? $canon_city : '__unknown__';
				$cities[ $city_token ] = true;
			}
		}

		// Prevent mixing prices across different cities (or mixing city-scoped and unscoped records) in a single batch.
		$has_batch_city_conflict = count( $cities ) > 1;

		foreach ( $staged as $entry ) {
			$idx                  = $entry['index'];
			$adapted              = $entry['adapted'];
			$audit_entry          = $adapted['audit'];
			$audit_entry['index'] = $idx;

			if ( $adapted['accepted'] && $has_batch_city_conflict ) {
				$audit_entry['status'] = 'rejected';
				$counts['rejected']++;
				$rejected[] = array(
					'index'      => $idx,
					'product_id' => $audit_entry['product_id'] ?? '',
					'reason'     => 'batch_location_city_conflict',
					'audit'      => $audit_entry,
				);
				continue;
			}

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
			return $this->reject( 'malformed_payload', $clean_key, array(), $observed_at );
		}

		if ( null === $observed_at ) {
			return $this->reject( 'invalid_observed_at', $clean_key, $raw_product, null );
		}

		// Block prohibited aggregator, wholesale, or municipal sources embedded in payloads.
		$embedded_source = isset( $raw_product['source'] ) && is_string( $raw_product['source'] )
			? trim( $raw_product['source'] )
			: self::SOURCE_ID;
		$raw_url         = isset( $raw_product['url'] ) && is_string( $raw_product['url'] ) ? trim( $raw_product['url'] ) : '';
		if (
			( array_key_exists( 'source', $raw_product ) && ( ! is_string( $raw_product['source'] ) || strtolower( $embedded_source ) !== self::SOURCE_ID ) )
			|| sp_adapter_is_prohibited_source(
				$embedded_source,
				array(
					'url'         => $raw_url,
					'source_type' => $raw_product['source_type'] ?? '',
				)
			)
		) {
			return $this->reject( 'prohibited_price_source', $clean_key, $raw_product, $observed_at );
		}

		// Resolve ingredient definition and matching rule from Soodpaz catalog.
		$ingredients = isset( $context['ingredients'] ) && is_array( $context['ingredients'] )
			? $context['ingredients']
			: ( function_exists( 'sp_ingredients' ) ? sp_ingredients() : array() );
		$retail_map  = isset( $context['retail_map'] ) && is_array( $context['retail_map'] )
			? $context['retail_map']
			: ( function_exists( 'sp_retail_map' ) ? sp_retail_map() : array() );

		$ing  = $ingredients[ $clean_key ] ?? null;
		$rule = $retail_map[ $clean_key ] ?? null;

		if ( ! is_array( $ing ) || empty( $ing['unit'] ) || ! is_string( $ing['unit'] ) ) {
			return $this->reject( 'unknown_ingredient', $clean_key, $raw_product, $observed_at );
		}
		if ( ! is_array( $rule ) || ! isset( $rule[0], $rule[1] ) ) {
			return $this->reject( 'unmapped_ingredient', $clean_key, $raw_product, $observed_at );
		}

		// 1. Require explicit single-store vendor identification (reject marketplace-wide unscoped floor listings).
		$vendor = $this->extract_vendor_identity( $raw_product );
		if ( null === $vendor ) {
			return $this->reject( 'missing_or_invalid_vendor_id', $clean_key, $raw_product, $observed_at );
		}

		// 2. Require valid catalog product identifier and compose vendor-scoped product_id (`{vendor_id}:{catalog_id}`).
		$catalog_id = $this->extract_catalog_product_id( $raw_product );
		if ( null === $catalog_id ) {
			return $this->reject( 'invalid_product_id', $clean_key, $raw_product, $observed_at, $vendor );
		}
		$scoped_product_id = $vendor['vendor_id'] . ':' . $catalog_id;

		// 3. Validate optional product URL (must belong to snapp.market if supplied).
		$product_url = $this->resolve_product_url( $raw_product, $catalog_id, $vendor['vendor_id'] );
		if ( false === $product_url ) {
			return $this->reject( 'invalid_product_url', $clean_key, $raw_product, $observed_at, $vendor, $scoped_product_id );
		}

		// 4. Location extraction & strict city conflict enforcement (never fabricate missing location).
		$loc_result = $this->extract_and_validate_location( $raw_product, $context );
		if ( ! $loc_result['ok'] ) {
			return $this->reject(
				$loc_result['reason'] ?? 'location_city_conflict',
				$clean_key,
				$raw_product,
				$observed_at,
				$vendor,
				$scoped_product_id,
				$product_url,
				$loc_result['location']
			);
		}
		$location_meta = $loc_result['location'];

		// 5. Explicit availability check (missing or non-boolean availability is strictly rejected).
		if ( ! array_key_exists( 'available', $raw_product ) || ! is_bool( $raw_product['available'] ) ) {
			return $this->reject( 'missing_explicit_availability', $clean_key, $raw_product, $observed_at, $vendor, $scoped_product_id, $product_url, $location_meta );
		}

		// Stock-only events must supersede older offers even without listing details.
		$raw_title = $raw_product['title'] ?? ( $raw_product['title_fa'] ?? '' );
		$norm_title = is_string( $raw_title ) ? sp_adapter_norm_text( $raw_title ) : '';
		if ( $raw_product['available'] ) {
			// 6. Title validation, digit normalization, and domain keyword filtering.
			if ( ! is_string( $raw_title ) || '' === trim( $raw_title ) ) {
				return $this->reject( 'missing_product_title', $clean_key, $raw_product, $observed_at, $vendor, $scoped_product_id, $product_url, $location_meta );
			}
			if ( '' === $norm_title || strlen( $norm_title ) > 450 ) {
				return $this->reject( 'invalid_product_title', $clean_key, $raw_product, $observed_at, $vendor, $scoped_product_id, $product_url, $location_meta );
			}

			if ( ! preg_match( '~^(?:' . $rule[1] . ')(?!\p{L})~u', $norm_title ) ) {
				return $this->reject( 'title_prefix_mismatch', $clean_key, $raw_product, $observed_at, $vendor, $scoped_product_id, $product_url, $location_meta );
			}
			if ( ! empty( $rule[2] ) && preg_match( '~' . $rule[2] . '~u', $norm_title ) ) {
				return $this->reject( 'excluded_product_keyword', $clean_key, $raw_product, $observed_at, $vendor, $scoped_product_id, $product_url, $location_meta );
			}

			// Reject wholesale, bulk ("فله"), first-purchase, membership/Pro, and economy bundle markers in title or flags.
			if (
				! empty( $raw_product['is_wholesale'] )
				|| ! empty( $raw_product['is_bulk'] )
				|| preg_match( '~(?<![\p{L}])(?:عمده|فله|فله ای|بارکد ویژه فله|کارتنی|فروش عمده|صنعتی|حلب|گالن)(?![\p{L}])~u', $norm_title )
			) {
				return $this->reject( 'wholesale_or_bulk_excluded', $clean_key, $raw_product, $observed_at, $vendor, $scoped_product_id, $product_url, $location_meta );
			}

			$disqualifying_promo = $this->detect_disqualifying_promotion( $raw_product, $norm_title );
			if ( null !== $disqualifying_promo ) {
				return $this->reject( $disqualifying_promo, $clean_key, $raw_product, $observed_at, $vendor, $scoped_product_id, $product_url, $location_meta );
			}
		}

		// Reuse Phase 1 brand extraction without fabricating missing brand data.
		$brand_payload             = $raw_product;
		$brand_payload['title_fa'] = $raw_title;
		$brand_meta                = sp_adapter_extract_brand( $brand_payload, self::SOURCE_ID );

		// 7. Unavailable product observation (preserved as tombstone for Phase 2 deduplication).
		if ( false === $raw_product['available'] ) {
			$prep_title = sp_snapp_prepare_quantity_title( $norm_title );
			$parsed_qty = ( null !== $prep_title && function_exists( 'sp_retail_quantity' ) )
				? sp_retail_quantity( $prep_title, $ing )
				: null;

			if ( null !== $parsed_qty ) {
				$qty_valid = sp_adapter_validate_realistic_quantity( $clean_key, $ing, (float) $parsed_qty, $prep_title );
				if ( ! $qty_valid['valid'] || ! $this->verify_package_spec_consistency( $raw_product, $ing, (float) $parsed_qty ) ) {
					$parsed_qty = null;
				}
			}

			$observation = array(
				'product_id'             => $scoped_product_id,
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
				'needs_review'           => $brand_meta['needs_review'] || ! $location_meta['verified'],
				'observed_at'            => $observed_at,
			);

			$audit = $this->build_audit_record(
				$clean_key,
				$scoped_product_id,
				$catalog_id,
				$vendor,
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

		// 8. Order quantity limits check on available offers.
		if ( array_key_exists( 'min_order_qty', $raw_product ) && null !== $raw_product['min_order_qty'] && '' !== $raw_product['min_order_qty'] ) {
			$min_order = sp_adapter_parse_non_negative_int( $raw_product['min_order_qty'] );
			if ( null === $min_order || $min_order > 1 ) {
				return $this->reject( 'wholesale_min_order_limit', $clean_key, $raw_product, $observed_at, $vendor, $scoped_product_id, $product_url, $location_meta );
			}
		}
		if ( array_key_exists( 'max_order_qty', $raw_product ) && null !== $raw_product['max_order_qty'] && '' !== $raw_product['max_order_qty'] ) {
			$max_order = sp_adapter_parse_non_negative_int( $raw_product['max_order_qty'] );
			if ( null === $max_order || $max_order < 1 ) {
				return $this->reject( 'invalid_order_limit', $clean_key, $raw_product, $observed_at, $vendor, $scoped_product_id, $product_url, $location_meta );
			}
		}

		// 9. Explicit currency denomination check (reject missing or uncertain denominations).
		$currency = sp_snapp_parse_currency( $raw_product['currency'] ?? null );
		if ( null === $currency ) {
			return $this->reject( 'uncertain_currency_denomination', $clean_key, $raw_product, $observed_at, $vendor, $scoped_product_id, $product_url, $location_meta );
		}

		// 10. Regular & selling price validation (never substitute discounted selling_price for missing regular_price).
		if ( ! array_key_exists( 'regular_price', $raw_product ) || null === $raw_product['regular_price'] || '' === $raw_product['regular_price'] ) {
			return $this->reject( 'missing_regular_price', $clean_key, $raw_product, $observed_at, $vendor, $scoped_product_id, $product_url, $location_meta );
		}

		$reg_parsed = sp_snapp_parse_money_amount( $raw_product['regular_price'], $currency['code'] );
		if ( ! $reg_parsed['ok'] || null === $reg_parsed['value'] ) {
			return $this->reject(
				$reg_parsed['reason'] ?? 'invalid_regular_price',
				$clean_key,
				$raw_product,
				$observed_at,
				$vendor,
				$scoped_product_id,
				$product_url,
				$location_meta
			);
		}
		$regular_raw = $reg_parsed['value'];

		$selling_raw = $regular_raw;
		$has_sale_price = false;
		if ( array_key_exists( 'selling_price', $raw_product ) && null !== $raw_product['selling_price'] && '' !== $raw_product['selling_price'] ) {
			$sell_parsed = sp_snapp_parse_money_amount( $raw_product['selling_price'], $currency['code'] );
			if ( ! $sell_parsed['ok'] || null === $sell_parsed['value'] ) {
				return $this->reject(
					$sell_parsed['reason'] ?? 'invalid_selling_price',
					$clean_key,
					$raw_product,
					$observed_at,
					$vendor,
					$scoped_product_id,
					$product_url,
					$location_meta
				);
			}
			$selling_raw = $sell_parsed['value'];
			$has_sale_price = true;
		}

		if ( $regular_raw + 1e-9 < $selling_raw ) {
			return $this->reject( 'regular_price_below_selling_price', $clean_key, $raw_product, $observed_at, $vendor, $scoped_product_id, $product_url, $location_meta );
		}

		$discount_pct = 0.0;
		if ( isset( $raw_product['discount_percent'] ) && null !== $raw_product['discount_percent'] && '' !== $raw_product['discount_percent'] ) {
			$disc_str = is_string( $raw_product['discount_percent'] )
				? trim( str_replace( array( '%', '٪' ), '', sp_adapter_norm_text( $raw_product['discount_percent'] ) ) )
				: $raw_product['discount_percent'];
			if ( ! is_numeric( $disc_str ) ) {
				return $this->reject( 'invalid_discount_percent', $clean_key, $raw_product, $observed_at, $vendor, $scoped_product_id, $product_url, $location_meta );
			}
			$discount_pct = (float) $disc_str;
			if ( ! is_finite( $discount_pct ) || $discount_pct < 0.0 || $discount_pct >= 95.0 ) {
				return $this->reject( 'invalid_discount_percent', $clean_key, $raw_product, $observed_at, $vendor, $scoped_product_id, $product_url, $location_meta );
			}
		}

		// If a discount is declared, regular_price must exceed selling_price (otherwise regular_price is unverified).
		$has_discount_claim = $discount_pct > 0.0 || ! empty( $raw_product['has_discount'] );
		if ( $has_discount_claim && abs( $regular_raw - $selling_raw ) < 1e-6 ) {
			return $this->reject( 'unverified_discounted_regular_price', $clean_key, $raw_product, $observed_at, $vendor, $scoped_product_id, $product_url, $location_meta );
		}

		if ( $discount_pct > 0 && abs( 100 * ( 1 - $selling_raw / $regular_raw ) - $discount_pct ) > 1.0 ) {
			return $this->reject( 'inconsistent_discount', $clean_key, $raw_product, $observed_at, $vendor, $scoped_product_id, $product_url, $location_meta );
		}

		if ( true !== ( $raw_product['regular_price_verified'] ?? null ) ) {
			return $this->reject( 'unverified_regular_price', $clean_key, $raw_product, $observed_at, $vendor, $scoped_product_id, $product_url, $location_meta );
		}

		// 11. Convert Rial to Toman ONCE when currency === 'IRR' (factor 0.1), or keep exact Toman when 'IRT' (factor 1.0).
		if ( 'IRR' === $currency['code'] && ( $regular_raw !== round( $regular_raw ) || $selling_raw !== round( $selling_raw ) ) ) {
			return $this->reject( 'invalid_fractional_rial_amount', $clean_key, $raw_product, $observed_at, $vendor, $scoped_product_id, $product_url, $location_meta );
		}

		$package_price_toman = $regular_raw * $currency['factor'];
		$selling_price_toman = $selling_raw * $currency['factor'];

		// 12. Package quantity extraction, multipack handling, realistic retail bounds, and conflict detection.
		$prepared_title = sp_snapp_prepare_quantity_title( $norm_title );
		if ( null === $prepared_title || ! function_exists( 'sp_retail_quantity' ) ) {
			return $this->reject( 'ambiguous_or_conflicting_quantity', $clean_key, $raw_product, $observed_at, $vendor, $scoped_product_id, $product_url, $location_meta );
		}

		$parsed_qty = sp_retail_quantity( $prepared_title, $ing );
		if ( null === $parsed_qty || ! is_finite( (float) $parsed_qty ) || (float) $parsed_qty <= 0.0 ) {
			return $this->reject( 'ambiguous_or_invalid_quantity', $clean_key, $raw_product, $observed_at, $vendor, $scoped_product_id, $product_url, $location_meta );
		}
		$package_quantity = (float) $parsed_qty;

		$realistic_check = sp_adapter_validate_realistic_quantity( $clean_key, $ing, $package_quantity, $prepared_title );
		if ( ! $realistic_check['valid'] ) {
			return $this->reject(
				$realistic_check['reason'] ?? 'unrealistic_package_quantity',
				$clean_key,
				$raw_product,
				$observed_at,
				$vendor,
				$scoped_product_id,
				$product_url,
				$location_meta
			);
		}

		if ( ! $this->verify_package_spec_consistency( $raw_product, $ing, $package_quantity ) ) {
			return $this->reject( 'inconsistent_package_size', $clean_key, $raw_product, $observed_at, $vendor, $scoped_product_id, $product_url, $location_meta );
		}

		// Preserve full floating-point precision until Phase 2 final aggregation rounding.
		$unit_price_toman = $package_price_toman / $package_quantity;
		if ( ! is_finite( $unit_price_toman ) || $unit_price_toman < 100.0 || $unit_price_toman > 500000000.0 ) {
			return $this->reject( 'unrealistic_unit_price', $clean_key, $raw_product, $observed_at, $vendor, $scoped_product_id, $product_url, $location_meta );
		}

		$observation = array(
			'product_id'             => $scoped_product_id,
			'ingredient_key'         => $clean_key,
			'source'                 => self::SOURCE_ID,
			'title'                  => $norm_title,
			'package_price'          => $package_price_toman,
			'package_quantity'       => $package_quantity,
			'unit'                   => $ing['unit'],
			'unit_price'             => $unit_price_toman,
			'available'              => true,
			'regular_price_verified' => true,
			'brand_id'               => $brand_meta['brand_id'],
			'brand_name'             => $brand_meta['brand_name'],
			'brand_confidence'       => $brand_meta['confidence'],
			'needs_review'           => $brand_meta['needs_review'] || ! $location_meta['verified'],
			'observed_at'            => $observed_at,
		);

		$price_evidence = array(
			'currency_raw'           => $raw_product['currency'],
			'currency_normalized'    => 'IRT',
			'conversion_factor'      => $currency['factor'],
			'regular_price_raw'      => $raw_product['regular_price'],
			'selling_price_raw'      => $has_sale_price ? $raw_product['selling_price'] : null,
			'package_price_toman'    => $package_price_toman,
			'selling_price_toman'    => $has_sale_price ? $selling_price_toman : null,
			'unit_price_toman'       => $unit_price_toman,
			'discount_percent'       => $discount_pct,
			'regular_price_verified' => true,
		);

		$audit = $this->build_audit_record(
			$clean_key,
			$scoped_product_id,
			$catalog_id,
			$vendor,
			$product_url,
			$raw_product,
			$norm_title,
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
	 * Extract and validate single-store vendor identification.
	 *
	 * @param array<string,mixed> $raw_product Raw intermediate product record.
	 * @return array{vendor_id:string, vendor_name:?string}|null
	 */
	private function extract_vendor_identity( array $raw_product ): ?array {
		$raw_vid     = $raw_product['vendor_id'] ?? ( $raw_product['vendor_code'] ?? null );
		$vendor_name = null;

		if ( isset( $raw_product['vendor'] ) && is_array( $raw_product['vendor'] ) ) {
			if ( null === $raw_vid ) {
				$raw_vid = $raw_product['vendor']['id'] ?? ( $raw_product['vendor']['code'] ?? null );
			}
			if ( isset( $raw_product['vendor']['name'] ) && is_string( $raw_product['vendor']['name'] ) && '' !== trim( $raw_product['vendor']['name'] ) ) {
				$vendor_name = trim( $raw_product['vendor']['name'] );
			}
		}

		if ( null === $vendor_name && isset( $raw_product['vendor_name'] ) && is_string( $raw_product['vendor_name'] ) && '' !== trim( $raw_product['vendor_name'] ) ) {
			$vendor_name = trim( $raw_product['vendor_name'] );
		}

		if ( is_bool( $raw_vid ) || ( ! is_string( $raw_vid ) && ! is_int( $raw_vid ) ) ) {
			return null;
		}

		$vid = strtolower( trim( sp_adapter_norm_text( (string) $raw_vid ) ) );
		if ( '' === $vid || strlen( $vid ) > 48 || ! preg_match( '/^[a-z0-9][a-z0-9_-]{1,47}$/', $vid ) ) {
			return null;
		}

		// Reject generic / multi-vendor placeholder tokens.
		foreach ( array( $raw_product['vendor_code'] ?? null, $raw_product['vendor']['id'] ?? null, $raw_product['vendor']['code'] ?? null ) as $alias ) {
			if ( null !== $alias && ( ( ! is_string( $alias ) && ! is_int( $alias ) ) || strtolower( sp_adapter_norm_text( (string) $alias ) ) !== $vid ) ) {
				return null;
			}
		}
		if ( preg_match( '/^0+$/', $vid ) || in_array( $vid, array( 'all', 'any', 'marketplace', 'global', 'unknown', 'none', 'null', 'default' ), true ) ) {
			return null;
		}

		return array(
			'vendor_id'   => $vid,
			'vendor_name' => $vendor_name,
		);
	}

	/**
	 * Extract and normalize the catalog product ID.
	 *
	 * @param array<string,mixed> $raw_product Raw intermediate record.
	 * @return string|null Normalized positive integer or alphanumeric product ID.
	 */
	private function extract_catalog_product_id( array $raw_product ): ?string {
		$raw_pid = $raw_product['product_id'] ?? ( $raw_product['id'] ?? null );
		if ( is_bool( $raw_pid ) || ( ! is_int( $raw_pid ) && ! is_string( $raw_pid ) ) ) {
			return null;
		}

		$as_int = sp_adapter_parse_positive_int( $raw_pid );
		if ( null !== $as_int ) {
			return (string) $as_int;
		}

		if ( is_string( $raw_pid ) ) {
			$norm = trim( sp_adapter_norm_text( $raw_pid ) );
			if ( '' !== $norm && strlen( $norm ) <= 64 && preg_match( '/^[A-Za-z0-9][A-Za-z0-9_-]{1,63}$/', $norm ) && ! preg_match( '/^[0-9]+$/D', $norm ) ) {
				return $norm;
			}
		}

		return null;
	}

	/**
	 * Detect disqualifying marketplace floor prices, first-purchase promos, and membership-exclusive offers.
	 *
	 * @param array<string,mixed> $raw_product Raw intermediate record.
	 * @param string              $norm_title  Normalized title.
	 * @return string|null Rejection reason code or null when clean.
	 */
	private function detect_disqualifying_promotion( array $raw_product, string $norm_title ): ?string {
		if ( ! empty( $raw_product['is_marketplace_min'] ) ) {
			return 'marketplace_minimum_price_rejected';
		}

		if ( ! empty( $raw_product['is_first_purchase'] ) ) {
			return 'first_purchase_promotion_rejected';
		}

		if ( ! empty( $raw_product['is_pro_exclusive'] ) || ! empty( $raw_product['is_member_price'] ) ) {
			return 'membership_exclusive_price_rejected';
		}

		$promo_type = isset( $raw_product['promotion_type'] ) && is_string( $raw_product['promotion_type'] )
			? strtolower( sp_adapter_norm_text( $raw_product['promotion_type'] ) )
			: '';
		if ( '' !== $promo_type ) {
			if ( preg_match( '~(?:first_purchase|first_order|welcome|خرید اول)~u', $promo_type ) ) {
				return 'first_purchase_promotion_rejected';
			}
			if ( preg_match( '~(?:pro|vip|member|club|loyalty|ویژه پرو|اعضا)~u', $promo_type ) ) {
				return 'membership_exclusive_price_rejected';
			}
			if ( preg_match( '~(?:marketplace_min|from_price|minimum)~u', $promo_type ) ) {
				return 'marketplace_minimum_price_rejected';
			}
		}

		$label = isset( $raw_product['price_label'] ) && is_string( $raw_product['price_label'] )
			? sp_adapter_norm_text( $raw_product['price_label'] )
			: '';
		$badge = isset( $raw_product['section_title'] ) && is_string( $raw_product['section_title'] )
			? sp_adapter_norm_text( $raw_product['section_title'] )
			: '';

		foreach ( array( $label, $badge, $norm_title ) as $surface ) {
			if ( '' === $surface ) {
				continue;
			}
			if ( preg_match( '~(?:ویژه\s*خرید\s*اول|خرید\s*اول)~u', $surface ) ) {
				return 'first_purchase_promotion_rejected';
			}
			if ( preg_match( '~(?:ویژه\s*پرو|مخصوص\s*اعضا|ویژه\s*اعضا|کالابرگ)~u', $surface ) ) {
				return 'membership_exclusive_price_rejected';
			}
		}

		if ( preg_match( '~(?<!\p{L})(?:از\s*[:：]?\s*[0-9]|from\b)|[0-9]\s*(?:تا|الی|–|-)\s*[0-9]~iu', "$label $badge $norm_title" ) ) {
			return 'marketplace_minimum_price_rejected';
		}

		return null;
	}

	/**
	 * Extract location metadata from payload/vendor/context without fabricating defaults,
	 * and reject conflicting city declarations.
	 *
	 * @param array<string,mixed> $raw_product Raw intermediate record.
	 * @param array<string,mixed> $context     Adapter context (`expected_city`, `location`).
	 * @return array{ok:bool, reason:?string, location:array<string,mixed>}
	 */
	private function extract_and_validate_location( array $raw_product, array $context ): array {
		$vendor_city = null;
		if ( isset( $raw_product['vendor'] ) && is_array( $raw_product['vendor'] ) && isset( $raw_product['vendor']['city'] ) && is_string( $raw_product['vendor']['city'] ) ) {
			$trimmed_vc = trim( $raw_product['vendor']['city'] );
			if ( '' !== $trimmed_vc ) {
				$vendor_city = $trimmed_vc;
			}
		}

		$payload_loc = sp_adapter_extract_location( $raw_product, array() );
		$context_loc = sp_adapter_extract_location( array(), $context );

		$canon_vendor  = sp_snapp_canonicalize_city( $vendor_city );
		$canon_payload = sp_snapp_canonicalize_city( $payload_loc['city'] );
		$canon_context = sp_snapp_canonicalize_city( $context_loc['city'] );

		$expected_raw   = $context['expected_city'] ?? ( $context['reference_city'] ?? null );
		$canon_expected = sp_snapp_canonicalize_city( $expected_raw );

		// Reject internal payload conflicts (e.g. vendor.city = Shiraz while location.city = Tehran).
		if ( null !== $canon_vendor && null !== $canon_payload && $canon_vendor !== $canon_payload ) {
			return array(
				'ok'       => false,
				'reason'   => 'location_city_conflict',
				'location' => array_merge( $payload_loc, array( 'canonical_city' => null ) ),
			);
		}

		$effective_raw_city = $payload_loc['city'] ?? $vendor_city;
		$effective_canon    = $canon_payload ?? $canon_vendor;
		$effective_province = $payload_loc['province'] ?? null;
		$effective_region   = $payload_loc['region'] ?? null;
		$effective_verified = ( null !== $canon_payload && $payload_loc['verified'] )
			|| ( null !== $canon_vendor && true === ( $raw_product['vendor']['verified'] ?? false ) );

		// Check against context.location if supplied.
		if ( null !== $canon_context ) {
			if ( null !== $effective_canon && $effective_canon !== $canon_context ) {
				return array(
					'ok'       => false,
					'reason'   => 'location_city_conflict',
					'location' => array(
						'city'           => $effective_raw_city,
						'canonical_city' => $effective_canon,
						'province'       => $effective_province,
						'region'         => $effective_region,
						'status'         => 'conflict',
						'verified'       => false,
					),
				);
			}
			if ( $context_loc['verified'] && ( null === $effective_canon || $canon_context === $effective_canon ) ) {
				$effective_raw_city = $context_loc['city'];
				$effective_canon    = $canon_context;
				$effective_province = $effective_province ?? $context_loc['province'];
				$effective_region   = $effective_region ?? $context_loc['region'];
				$effective_verified = true;
			}
		}

		$has_any  = null !== $effective_raw_city || null !== $effective_province || null !== $effective_region;
		$location = array(
			'city'           => $effective_raw_city,
			'canonical_city' => $effective_canon,
			'province'       => $effective_province,
			'region'         => $effective_region,
			'status'         => $has_any ? ( $effective_verified ? 'verified' : 'unverified' ) : 'unknown',
			'verified'       => $has_any && $effective_verified,
		);

		// Enforce explicit expected_city / reference_city scope when configured by caller.
		if ( null !== $canon_expected ) {
			if ( null === $effective_canon || ! $location['verified'] ) {
				return array(
					'ok'       => false,
					'reason'   => 'unverified_location_for_city_scope',
					'location' => $location,
				);
			}
			if ( $effective_canon !== $canon_expected ) {
				return array(
					'ok'       => false,
					'reason'   => 'location_city_conflict',
					'location' => $location,
				);
			}
		}

		return array(
			'ok'       => true,
			'reason'   => null,
			'location' => $location,
		);
	}

	/**
	 * Cross-check parsed title package quantity against optional structured `package_spec` / `properties`
	 * to reject conflicting package quantities (e.g. title says 100g, `package_spec.net_weight_g` says 250g).
	 *
	 * @param array<string,mixed> $raw_product Raw intermediate record.
	 * @param array<string,mixed> $ingredient  Ingredient catalog entry.
	 * @param float               $title_qty   Normalized title quantity in `$ingredient['unit']`.
	 * @return bool
	 */
	private function verify_package_spec_consistency(
		array $raw_product,
		array $ingredient,
		float $title_qty
	): bool {
		if ( ! sp_adapter_verify_structured_quantity_consistency( $raw_product, $ingredient, $title_qty ) ) {
			return false;
		}
		$spec = $raw_product['package_spec'] ?? array();
		if ( ! is_array( $spec ) || ! sp_adapter_verify_structured_quantity_consistency( $spec, $ingredient, $title_qty ) ) {
			return false;
		}
		if ( isset( $spec['count'] ) && ! sp_adapter_verify_structured_quantity_consistency( array( 'package_count' => $spec['count'] ), $ingredient, $title_qty ) ) {
			return false;
		}
		if ( ! isset( $spec['quantity'] ) && ! isset( $spec['unit'] ) ) {
			return true;
		}
		$value = sp_agg_parse_float( $spec['quantity'] ?? null );
		if ( ! is_string( $spec['unit'] ?? null ) || $value <= 0 ) {
			return false;
		}
		$unit = sp_adapter_norm_text( $spec['unit'] );
		if ( ! preg_match( '/^[\p{L} ]+$/uD', $unit ) ) {
			return false;
		}
		$qty = sp_retail_quantity( $ingredient['name'] . ' ' . $value . ' ' . $unit, $ingredient );
		return null !== $qty && abs( $qty - $title_qty ) <= 1e-6 * $title_qty;
	}

	/**
	 * Validate and normalize an optional Snapp Market product URL without fabricating paths.
	 *
	 * @param array<string,mixed> $raw_product Raw intermediate record.
	 * @param string              $catalog_id  Normalized catalog product ID.
	 * @param string              $vendor_id   Normalized vendor code.
	 * @return string|null|false Preserved URL, null when omitted, or false when domain/ID is invalid.
	 */
	private function resolve_product_url( array $raw_product, string $catalog_id, string $vendor_id ) {
		if ( ! array_key_exists( 'url', $raw_product ) || null === $raw_product['url'] || '' === $raw_product['url'] ) {
			return null;
		}
		if ( ! is_string( $raw_product['url'] ) ) {
			return false;
		}

		$raw_uri = trim( $raw_product['url'] );
		if ( '' === $raw_uri ) {
			return null;
		}

		if ( 0 === strpos( $raw_uri, '/' ) ) {
			$full = 'https://snapp.market' . $raw_uri;
		} elseif ( preg_match( '~^https?://(?:pro\.|www\.)?snapp\.market(/.*)$~i', $raw_uri ) ) {
			$full = preg_replace( '~^http://~i', 'https://', $raw_uri );
		} else {
			return false;
		}

		$path = parse_url( $full, PHP_URL_PATH );
		if ( ! is_string( $path ) || ! preg_match( '~^/(product|supermarket)/[^/]+/([A-Za-z0-9_-]+)/?$~D', $path, $parts ) ) {
			return false;
		}
		if ( 'product' === $parts[1] ? $parts[2] !== $catalog_id : strtolower( $parts[2] ) !== $vendor_id ) {
			return false;
		}

		return (string) $full;
	}

	/**
	 * Build a separated internal audit metadata record containing vendor identity, raw prices,
	 * product URL, unfabricated location, and brand extraction evidence.
	 *
	 * @param string                                           $ingredient_key    Canonical ingredient key.
	 * @param string                                           $scoped_product_id Vendor-scoped ID (`vendor:product`).
	 * @param string                                           $catalog_id        Catalog product ID.
	 * @param array{vendor_id:string,vendor_name:?string}|null $vendor            Vendor identity block.
	 * @param string|null                                      $product_url       Direct product URL or null.
	 * @param array<string,mixed>                              $raw_product       Raw input payload.
	 * @param string                                           $norm_title        Normalized title.
	 * @param array<string,mixed>|null                         $price_evidence    Raw & converted price evidence.
	 * @param array<string,mixed>                              $brand_meta        Brand extraction evidence.
	 * @param array<string,mixed>                              $location_meta     Location metadata.
	 * @param string|null                                      $observed_at       ISO-8601 observation timestamp.
	 * @param bool                                             $available         Stock availability flag.
	 * @return array<string,mixed>
	 */
	private function build_audit_record(
		string $ingredient_key,
		string $scoped_product_id,
		string $catalog_id,
		?array $vendor,
		?string $product_url,
		array $raw_product,
		string $norm_title,
		?array $price_evidence,
		array $brand_meta,
		array $location_meta,
		?string $observed_at,
		bool $available
	): array {
		if ( null === $price_evidence ) {
			$price_evidence = array(
				'currency_raw'           => isset( $raw_product['currency'] ) && is_string( $raw_product['currency'] ) ? $raw_product['currency'] : null,
				'currency_normalized'    => 'IRT',
				'conversion_factor'      => null,
				'regular_price_raw'      => $raw_product['regular_price'] ?? null,
				'selling_price_raw'      => $raw_product['selling_price'] ?? null,
				'package_price_toman'    => null,
				'selling_price_toman'    => null,
				'unit_price_toman'       => null,
				'discount_percent'       => $raw_product['discount_percent'] ?? null,
				'regular_price_verified' => false,
			);
		}

		$raw_title = $raw_product['title'] ?? ( $raw_product['title_fa'] ?? '' );

		return array(
			'source'             => self::SOURCE_ID,
			'source_tier'        => self::SOURCE_TIER,
			'ingredient_key'     => $ingredient_key,
			'product_id'         => $scoped_product_id,
			'catalog_product_id' => $catalog_id,
			'vendor'             => array(
				'vendor_id'   => $vendor['vendor_id'] ?? null,
				'vendor_name' => $vendor['vendor_name'] ?? null,
			),
			'product_url'        => $product_url,
			'raw_title'          => is_string( $raw_title ) ? $raw_title : '',
			'normalized_title'   => $norm_title,
			'available'          => $available,
			'price_evidence'     => $price_evidence,
			'extraction'         => array(
				'quantity_extractor' => 'sp_retail_quantity',
				'brand_extractor'    => function_exists( 'sp_brand_extract' ) ? 'sp_brand_extract' : 'unavailable',
				'brand_method'       => $brand_meta['method'],
				'raw_brand'          => $brand_meta['raw_brand'],
				'category'           => isset( $raw_product['category'] ) && is_string( $raw_product['category'] )
					? trim( $raw_product['category'] )
					: '',
			),
			'location'           => $location_meta,
			'observed_at'        => $observed_at,
		);
	}

	/**
	 * Build a standardized rejection envelope with full diagnostic audit metadata.
	 *
	 * @param string                   $reason            Stable English rejection reason code.
	 * @param string                   $ingredient_key    Target ingredient key.
	 * @param array<string,mixed>      $raw_product       Raw record.
	 * @param string|null              $observed_at       Observation timestamp.
	 * @param array<string,mixed>|null $vendor            Optional vendor block.
	 * @param string                   $scoped_product_id Optional scoped product ID.
	 * @param string|null              $product_url       Optional product URL.
	 * @param array<string,mixed>|null $location_meta     Optional pre-extracted location block.
	 * @return array<string,mixed>
	 */
	private function reject(
		string $reason,
		string $ingredient_key,
		array $raw_product,
		?string $observed_at,
		?array $vendor = null,
		string $scoped_product_id = '',
		?string $product_url = null,
		?array $location_meta = null
	): array {
		$raw_title   = $raw_product['title'] ?? ( $raw_product['title_fa'] ?? '' );
		$norm_title  = is_string( $raw_title ) && '' !== $raw_title ? sp_adapter_norm_text( $raw_title ) : '';
		$loc         = $location_meta ?? array(
			'city'           => null,
			'canonical_city' => null,
			'province'       => null,
			'region'         => null,
			'status'         => 'unknown',
			'verified'       => false,
		);
		$empty_brand = array(
			'brand_id'     => '',
			'brand_name'   => '',
			'raw_brand'    => '',
			'method'       => 'skipped',
			'confidence'   => 'low',
			'needs_review' => true,
		);

		$catalog_id = '';
		if ( '' !== $scoped_product_id && false !== strpos( $scoped_product_id, ':' ) ) {
			$parts      = explode( ':', $scoped_product_id, 2 );
			$catalog_id = $parts[1];
		}

		return array(
			'accepted'    => false,
			'status'      => 'rejected',
			'reason'      => $reason,
			'observation' => null,
			'audit'       => $this->build_audit_record(
				$ingredient_key,
				$scoped_product_id,
				$catalog_id,
				$vendor,
				$product_url,
				$raw_product,
				$norm_title,
				null,
				$empty_brand,
				$loc,
				$observed_at,
				false
			),
		);
	}
}
