<?php
/**
 * Soodpaz Phase 7.2A.2 — Raw Price Observation Validator.
 *
 * Target path: theme/inc/price-observation-validator.php
 *
 * Pure validation and normalization of 15-field retail observations and internal
 * audit payloads into schema-exact `sp_price_observations` database rows.
 *
 * @package Soodpaz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'sp_price_format_decimal' ) && file_exists( __DIR__ . '/price-schema.php' ) ) {
	require_once __DIR__ . '/price-schema.php';
}

final class SP_Price_Observation_Validator {

	private const ALLOWED_SOURCES = array(
		'digikala_fresh' => 'digikala.com',
		'snapp_market'   => 'snapp.market',
	);

	private const PROHIBITED_TOKENS    = array( 'torob', 'emalls', 'mayadin', 'meydan', 'tarobar', 'municipal', 'wholesale', 'omdeh', 'b2b', 'aggregator', 'lowest_price' );
	private const UNKNOWN_BRAND_TOKENS = array( '', 'unknown', 'unbranded', 'none', 'null', 'n/a', 'na' );
	private const ALLOWED_CONFIDENCE   = array( 'high', 'medium', 'low' );
	private const DEFAULT_MAX_AUDIT    = 65536;
	private const HARD_MAX_AUDIT       = 262144;

	/** @var array<string,array<string,mixed>>|null */
	private static ?array $schema_columns = null;

	/**
	 * Validate and normalize a raw observation into an `sp_price_observations` database row.
	 *
	 * @param int                      $run_id      Collection run ID (> 0).
	 * @param array<string,mixed>      $observation Standardized 15-field observation record.
	 * @param array<string,mixed>|null $audit       Optional separated audit metadata and product URL.
	 * @param array<string,mixed>      $context     Optional pure validation context.
	 * @return array{ok:bool, status:string, code:?string, message:string, row:?array<string,mixed>, warnings:array<int,string>}
	 */
	public function validate(
		int $run_id,
		array $observation,
		?array $audit = null,
		array $context = array()
	): array {
		$warnings = array();

		if ( ! $this->schema_helpers_ready() ) {
			return $this->reject( 'missing_schema_helpers', 'Required price-schema.php helper functions are not loaded.', $warnings );
		}
		if ( $run_id <= 0 ) {
			return $this->reject( 'invalid_run_id', 'run_id must be a positive integer.', $warnings );
		}

		$cols = $this->resolve_schema_columns();

		$source_res = $this->validate_source( $observation['source'] ?? null, $observation, $audit );
		if ( ! $source_res['ok'] ) {
			return $this->reject( $source_res['code'], $source_res['message'], $warnings );
		}
		$source = $source_res['source'];

		$product_id = $this->validate_product_id( $observation['product_id'] ?? null, $cols['product_id']['max_chars'] ?? 120 );
		if ( null === $product_id ) {
			return $this->reject( 'invalid_product_id', 'product_id must be a valid non-empty store or vendor-scoped identifier within column bounds.', $warnings );
		}

		$ing_res = $this->validate_ingredient( $observation['ingredient_key'] ?? null, $cols['ingredient_key']['max_chars'] ?? 64, $context );
		if ( ! $ing_res['ok'] ) {
			return $this->reject( $ing_res['code'], $ing_res['message'], $warnings );
		}
		$ingredient_key = $ing_res['key'];
		$expected_unit  = $ing_res['unit'];

		if ( ! array_key_exists( 'available', $observation ) || ! is_bool( $observation['available'] ) ) {
			return $this->reject( 'invalid_availability_flag', 'available must be an explicit boolean.', $warnings );
		}
		$available = $observation['available'];

		$time_res = $this->validate_timestamps( $observation['observed_at'] ?? null, $context );
		if ( ! $time_res['ok'] ) {
			return $this->reject( $time_res['code'], $time_res['message'], $warnings );
		}
		if ( ( 'digikala_fresh' === $source && ! preg_match( '/^[1-9][0-9]*$/D', $product_id ) )
			|| ( 'snapp_market' === $source && ! preg_match( '/^[a-zA-Z0-9_.-]+:[a-zA-Z0-9_.-]+$/D', $product_id ) ) ) {
			return $this->reject( 'invalid_product_id', 'Expected a source-specific product ID.', $warnings );
		}
		if ( 'snapp_market' === $source && isset( $audit['vendor']['vendor_id'] ) && explode( ':', $product_id, 2 )[0] !== $audit['vendor']['vendor_id'] ) {
			return $this->reject( 'vendor_mismatch', 'Vendor differs from the product ID.', $warnings );
		}
		$identity = array( 'source' => $source, 'ingredient_key' => $ingredient_key, 'product_id' => $product_id, 'available' => $available );
		foreach ( $identity as $field => $expected ) {
			if ( null !== $audit && array_key_exists( $field, $audit ) ) {
				$value = $audit[ $field ];
				if ( 'product_id' === $field && is_int( $value ) ) {
					$value = (string) $value;
				}
				if ( $expected !== $value ) {
					return $this->reject( 'audit_identity_mismatch', 'Audit belongs to a different observation.', $warnings );
				}
			}
		}
		if ( isset( $audit['observed_at'] ) && sp_price_to_utc_datetime( $audit['observed_at'] ) !== $time_res['observed_at_utc'] ) {
			return $this->reject( 'audit_timestamp_mismatch', 'Audit time does not match.', $warnings );
		}
		$observed_at_utc = $time_res['observed_at_utc'];
		$created_at_utc  = $time_res['created_at_utc'];

		$title_res = $this->validate_title( $observation['title'] ?? null, $available, $cols['title']['max_chars'] ?? 450, $warnings );
		if ( ! $title_res['ok'] ) {
			return $this->reject( $title_res['code'], $title_res['message'], $warnings );
		}
		$title = $title_res['title'];

		$unit_res = $this->validate_unit( $observation['unit'] ?? null, $expected_unit, $available, $cols['unit']['max_chars'] ?? 32, $warnings );
		if ( ! $unit_res['ok'] ) {
			return $this->reject( $unit_res['code'], $unit_res['message'], $warnings );
		}
		$unit = $unit_res['unit'];

		$price_res = $this->validate_pricing_and_quantities( $observation, $audit, $available, $cols, $context, $warnings );
		if ( ! $price_res['ok'] ) {
			return $this->reject( $price_res['code'], $price_res['message'], $warnings );
		}
		$regular_verified     = $price_res['regular_price_verified'];
		$package_price_dec    = $price_res['package_price'];
		$package_quantity_dec = $price_res['package_quantity'];
		$unit_price_dec       = $price_res['unit_price'];

		$brand_res = $this->validate_brand_metadata( $observation, $cols, $warnings );
		if ( ! $brand_res['ok'] ) {
			return $this->reject( $brand_res['code'], $brand_res['message'], $warnings );
		}
		$brand_id         = $brand_res['brand_id'];
		$brand_name       = $brand_res['brand_name'];
		$brand_confidence = $brand_res['brand_confidence'];
		$needs_review     = $brand_res['needs_review'];
		$brand_reason     = $brand_res['reason_code'];

		$geo_res = $this->validate_geographic_scope( $observation, $audit, $context, $cols['geographic_scope']['max_chars'] ?? 48, $warnings );
		if ( ! $geo_res['ok'] ) {
			return $this->reject( $geo_res['code'], $geo_res['message'], $warnings );
		}
		$geographic_scope = $geo_res['scope'];

		$variant_res = $this->validate_variant_metadata( $observation, $context, $cols );
		if ( ! $variant_res['ok'] ) {
			return $this->reject( $variant_res['code'], $variant_res['message'], $warnings );
		}
		$variant_id         = $variant_res['variant_id'];
		$compatibility_key  = $variant_res['compatibility_key'];
		$compatibility_hash = $variant_res['compatibility_hash'];
		if ( $variant_res['needs_review'] ) {
			$needs_review = true;
		}

		$audit_res = $this->validate_internal_audit( $source, $observation, $audit, $cols['product_url']['max_chars'] ?? 512, $context, $warnings );
		if ( ! $audit_res['ok'] ) {
			return $this->reject( $audit_res['code'], $audit_res['message'], $warnings );
		}
		$product_url = $audit_res['product_url'];
		$audit_json  = $audit_res['audit_json'];

		$hash_facts = array(
			'available'              => $available,
			'regular_price_verified' => $regular_verified,
			'package_price'          => $package_price_dec,
			'package_quantity'       => $package_quantity_dec,
			'unit_price'             => $unit_price_dec,
			'unit'                   => $unit,
			'brand_id'               => $brand_id,
			'title'                  => $title,
			'brand_name'             => $brand_name,
			'brand_confidence'       => $brand_confidence,
			'needs_review'           => $needs_review,
			'variant_id'             => $variant_id,
			'compatibility_key'      => $compatibility_key,
			'geographic_scope'       => $geographic_scope,
		);

		$hash_res = $this->compute_observation_hash( $run_id, $source, $product_id, $ingredient_key, $observed_at_utc, $hash_facts );
		if ( ! $hash_res['ok'] ) {
			return $this->reject( $hash_res['code'], $hash_res['message'], $warnings );
		}

		$observation_status = $available ? 'valid' : 'unavailable';
		$reason_code        = $available ? $brand_reason : 'product_unavailable';

		$row = array(
			'run_id'                 => $run_id,
			'observation_hash'       => $hash_res['hash'],
			'source'                 => $source,
			'product_id'             => $product_id,
			'ingredient_key'         => $ingredient_key,
			'brand_id'               => $brand_id,
			'brand_name'             => $brand_name,
			'variant_id'             => $variant_id,
			'compatibility_key'      => $compatibility_key,
			'compatibility_hash'     => $compatibility_hash,
			'geographic_scope'       => $geographic_scope,
			'title'                  => $title,
			'unit'                   => $unit,
			'package_price'          => $package_price_dec,
			'package_quantity'       => $package_quantity_dec,
			'unit_price'             => $unit_price_dec,
			'available'              => $available ? 1 : 0,
			'regular_price_verified' => $regular_verified ? 1 : 0,
			'brand_confidence'       => $brand_confidence,
			'needs_review'           => $needs_review ? 1 : 0,
			'observation_status'     => $observation_status,
			'reason_code'            => $reason_code,
			'product_url'            => $product_url,
			'audit_json'             => $audit_json,
			'observed_at_utc'        => $observed_at_utc,
			'created_at_utc'         => $created_at_utc,
		);

		return array(
			'ok'       => true,
			'status'   => $observation_status,
			'code'     => null,
			'message'  => $available ? 'Observation validated.' : 'Unavailable product observation validated.',
			'row'      => $row,
			'warnings' => array_values( array_unique( $warnings ) ),
		);
	}

	private function schema_helpers_ready(): bool {
		return function_exists( 'sp_price_format_decimal' )
			&& function_exists( 'sp_price_to_utc_datetime' )
			&& function_exists( 'sp_price_compatibility_hash' )
			&& function_exists( 'sp_price_observation_hash' );
	}

	private function resolve_schema_columns(): array {
		if ( null !== self::$schema_columns ) {
			return self::$schema_columns;
		}

		$defaults = array(
			'source'            => array( 'type' => 'varchar', 'max_chars' => 48 ),
			'product_id'        => array( 'type' => 'varchar', 'max_chars' => 120 ),
			'ingredient_key'    => array( 'type' => 'varchar', 'max_chars' => 64 ),
			'brand_id'          => array( 'type' => 'varchar', 'max_chars' => 64 ),
			'brand_name'        => array( 'type' => 'varchar', 'max_chars' => 120 ),
			'variant_id'        => array( 'type' => 'varchar', 'max_chars' => 96 ),
			'compatibility_key' => array( 'type' => 'text', 'max_bytes' => 65535 ),
			'geographic_scope'  => array( 'type' => 'varchar', 'max_chars' => 48 ),
			'title'             => array( 'type' => 'varchar', 'max_chars' => 450 ),
			'unit'              => array( 'type' => 'varchar', 'max_chars' => 32 ),
			'package_price'     => array( 'type' => 'decimal', 'precision' => 16, 'scale' => 4 ),
			'package_quantity'  => array( 'type' => 'decimal', 'precision' => 16, 'scale' => 6 ),
			'unit_price'        => array( 'type' => 'decimal', 'precision' => 18, 'scale' => 6 ),
			'product_url'       => array( 'type' => 'varchar', 'max_chars' => 512 ),
		);

		if ( ! function_exists( 'sp_price_schema_sql' ) ) {
			self::$schema_columns = $defaults;
			return self::$schema_columns;
		}

		$sql_map = sp_price_schema_sql( 'wp_', 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci' );
		$obs_ddl = $sql_map['observations'] ?? '';
		if ( ! is_string( $obs_ddl ) || '' === $obs_ddl ) {
			self::$schema_columns = $defaults;
			return self::$schema_columns;
		}

		$parsed = $defaults;
		foreach ( explode( "\n", $obs_ddl ) as $line ) {
			$trim = trim( rtrim( trim( $line ), ',' ) );
			if ( preg_match( '/^([a-z0-9_]+)\s+(varchar|char|text|mediumtext|longtext|decimal)(?:\((\d+)(?:\s*,\s*(\d+))?\))?/i', $trim, $m ) ) {
				$col  = strtolower( $m[1] );
				$type = strtolower( $m[2] );
				if ( in_array( $col, array( 'primary', 'unique', 'key' ), true ) ) {
					continue;
				}
				if ( 'varchar' === $type || 'char' === $type ) {
					$parsed[ $col ] = array( 'type' => $type, 'max_chars' => isset( $m[3] ) ? (int) $m[3] : 255 );
				} elseif ( 'decimal' === $type && isset( $m[3], $m[4] ) ) {
					$parsed[ $col ] = array( 'type' => 'decimal', 'precision' => (int) $m[3], 'scale' => (int) $m[4] );
				} elseif ( in_array( $type, array( 'text', 'mediumtext', 'longtext' ), true ) ) {
					$max_b          = 'text' === $type ? 65535 : ( 'mediumtext' === $type ? 16777215 : 4294967295 );
					$parsed[ $col ] = array( 'type' => $type, 'max_bytes' => $max_b );
				}
			}
		}

		self::$schema_columns = $parsed;
		return self::$schema_columns;
	}

	private function validate_source( $raw_source, array $observation, ?array $audit ): array {
		if ( ! is_string( $raw_source ) || '' === trim( $raw_source ) ) {
			return array( 'ok' => false, 'code' => 'invalid_source', 'message' => 'source must be a non-empty string.' );
		}
		$source = strtolower( trim( $raw_source ) );

		foreach ( self::PROHIBITED_TOKENS as $token ) {
			if ( false !== strpos( $source, $token ) ) {
				return array( 'ok' => false, 'code' => 'prohibited_price_source', 'message' => 'Prohibited aggregator, municipal, or wholesale source: ' . $source );
			}
		}

		if ( function_exists( 'sp_adapter_is_prohibited_source' ) ) {
			$url = is_array( $audit ) && isset( $audit['product_url'] ) && is_string( $audit['product_url'] )
				? $audit['product_url']
				: ( isset( $observation['product_url'] ) && is_string( $observation['product_url'] ) ? $observation['product_url'] : '' );
			if ( sp_adapter_is_prohibited_source( $source, array( 'url' => $url ) ) ) {
				return array( 'ok' => false, 'code' => 'prohibited_price_source', 'message' => 'Observation references a prohibited price source.' );
			}
		}

		if ( ! isset( self::ALLOWED_SOURCES[ $source ] ) ) {
			return array( 'ok' => false, 'code' => 'unsupported_source', 'message' => 'Only digikala_fresh and snapp_market are accepted.' );
		}

		return array( 'ok' => true, 'source' => $source );
	}

	private function validate_product_id( $raw_pid, int $max_chars ): ?string {
		if ( is_bool( $raw_pid ) || null === $raw_pid || is_array( $raw_pid ) || is_object( $raw_pid ) || is_float( $raw_pid ) ) {
			return null;
		}
		if ( is_int( $raw_pid ) ) {
			if ( $raw_pid <= 0 ) {
				return null;
			}
			$str = (string) $raw_pid;
			return strlen( $str ) <= $max_chars ? $str : null;
		}
		if ( ! is_string( $raw_pid ) ) {
			return null;
		}
		$pid = trim( $raw_pid );
		if ( '' === $pid || strlen( $pid ) > $max_chars || ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9_.:-]*$/', $pid ) ) {
			return null;
		}
		if ( preg_match( '/^[0-9]+$/D', $pid ) && '' === ltrim( $pid, '0' ) ) {
			return null;
		}
		if ( false !== strpos( $pid, ':' ) ) {
			$parts = explode( ':', $pid );
			if ( 2 !== count( $parts ) || '' === $parts[0] || '' === $parts[1] || ( preg_match( '/^[0-9]+$/D', $parts[1] ) && '' === ltrim( $parts[1], '0' ) ) ) {
				return null;
			}
		}
		return $pid;
	}

	private function validate_ingredient( $raw_key, int $max_chars, array $context ): array {
		if ( ! is_string( $raw_key ) ) {
			return array( 'ok' => false, 'code' => 'invalid_ingredient_key', 'message' => 'ingredient_key must be a string.' );
		}
		$key = trim( $raw_key );
		if ( '' === $key || strlen( $key ) > $max_chars || ! preg_match( '/^[a-z0-9_]+$/', $key ) ) {
			return array( 'ok' => false, 'code' => 'invalid_ingredient_key', 'message' => 'Malformed ingredient_key.' );
		}

		$catalog = isset( $context['ingredients'] ) && is_array( $context['ingredients'] )
			? $context['ingredients']
			: ( function_exists( 'sp_ingredients' ) ? sp_ingredients() : null );

		if ( ! is_array( $catalog ) || ! isset( $catalog[ $key ] ) || ! is_array( $catalog[ $key ] ) ) {
			return array( 'ok' => false, 'code' => 'unknown_ingredient_key', 'message' => 'ingredient_key does not exist in Soodpaz catalog.' );
		}

		$unit = $catalog[ $key ]['unit'] ?? '';
		if ( ! is_string( $unit ) || '' === trim( $unit ) || ! $this->is_clean_utf8( $unit ) || $this->utf8_length( trim( $unit ) ) > 32 ) {
			return array( 'ok' => false, 'code' => 'invalid_catalog_unit', 'message' => 'Catalog ingredient has no valid purchase unit.' );
		}

		return array( 'ok' => true, 'key' => $key, 'unit' => trim( $unit ) );
	}

	private function validate_timestamps( $raw_observed_at, array $context ): array {
		if ( null === $raw_observed_at || '' === $raw_observed_at ) {
			return array( 'ok' => false, 'code' => 'missing_observed_at', 'message' => 'observed_at timestamp is required.' );
		}
		$observed_utc = sp_price_to_utc_datetime( $raw_observed_at );
		if ( null === $observed_utc || ! preg_match( '/^(19[7-9][0-9]|20[0-9]{2}|2100)-/', $observed_utc ) ) {
			return array( 'ok' => false, 'code' => 'invalid_observed_at', 'message' => 'observed_at could not be normalized to a valid UTC datetime.' );
		}

		$context['now'] ??= time();
		$now_utc = sp_price_to_utc_datetime( $context['now'] );
		if ( null === $now_utc ) {
			return array( 'ok' => false, 'code' => 'invalid_context_now', 'message' => 'Context now timestamp is invalid.' );
		}
		$obs_ts      = (int) strtotime( $observed_utc . ' UTC' );
		$now_ts      = (int) strtotime( $now_utc . ' UTC' );
		$future_skew = isset( $context['max_future_seconds'] ) && is_numeric( $context['max_future_seconds'] )
			? max( 0, (int) $context['max_future_seconds'] )
			: 300;
		if ( $obs_ts > ( $now_ts + $future_skew ) ) {
			return array( 'ok' => false, 'code' => 'future_observed_at', 'message' => 'observed_at cannot be in the future.' );
		}
		if ( isset( $context['max_age_days'] ) && is_numeric( $context['max_age_days'] ) && (float) $context['max_age_days'] > 0 ) {
			$max_age_sec = (int) round( (float) $context['max_age_days'] * 86400 );
			if ( ( $now_ts - $obs_ts ) > $max_age_sec ) {
				return array( 'ok' => false, 'code' => 'stale_observed_at', 'message' => 'observed_at exceeds maximum allowed age.' );
			}
		}

		if ( array_key_exists( 'created_at', $context ) && null !== $context['created_at'] ) {
			$created_utc = sp_price_to_utc_datetime( $context['created_at'] );
			if ( null === $created_utc ) {
				return array( 'ok' => false, 'code' => 'invalid_created_at', 'message' => 'Context created_at timestamp is invalid.' );
			}
		} else {
			$created_utc = $now_utc;
		}

		return array( 'ok' => true, 'observed_at_utc' => $observed_utc, 'created_at_utc' => $created_utc );
	}

	private function validate_title( $raw_title, bool $available, int $max_chars, array &$warnings ): array {
		if ( null === $raw_title || '' === $raw_title ) {
			if ( $available ) {
				return array( 'ok' => false, 'code' => 'missing_product_title', 'message' => 'title is required for available products.' );
			}
			$warnings[] = 'empty_title_on_unavailable_observation';
			return array( 'ok' => true, 'title' => '' );
		}
		if ( ! is_string( $raw_title ) ) {
			return array( 'ok' => false, 'code' => 'invalid_product_title', 'message' => 'title must be a string.' );
		}
		if ( ! $this->is_clean_utf8( $raw_title ) ) {
			return array( 'ok' => false, 'code' => 'invalid_title_encoding', 'message' => 'title contains invalid UTF-8 or control characters.' );
		}

		$clean = trim( (string) preg_replace( '/\s+/u', ' ', $raw_title ) );
		if ( '' === $clean && $available ) {
			return array( 'ok' => false, 'code' => 'missing_product_title', 'message' => 'title cannot be whitespace-only for available products.' );
		}
		if ( $this->utf8_length( $clean ) > $max_chars ) {
			return array( 'ok' => false, 'code' => 'product_title_too_long', 'message' => 'title exceeds schema varchar limit.' );
		}

		return array( 'ok' => true, 'title' => $clean );
	}

	private function validate_unit( $raw_unit, string $expected_unit, bool $available, int $max_chars, array &$warnings ): array {
		if ( null === $raw_unit || '' === $raw_unit ) {
			if ( $available ) {
				return array( 'ok' => false, 'code' => 'missing_unit', 'message' => 'unit is required for available observations.' );
			}
			$warnings[] = 'missing_unit_defaulted_on_unavailable';
			return array( 'ok' => true, 'unit' => $expected_unit );
		}
		if ( ! is_string( $raw_unit ) || ! $this->is_clean_utf8( $raw_unit ) ) {
			return array( 'ok' => false, 'code' => 'invalid_unit', 'message' => 'unit must be a valid UTF-8 string.' );
		}
		$unit = trim( $raw_unit );
		if ( $this->utf8_length( $unit ) > $max_chars ) {
			return array( 'ok' => false, 'code' => 'unit_too_long', 'message' => 'unit exceeds schema varchar limit.' );
		}
		if ( $unit !== $expected_unit ) {
			return array(
				'ok'      => false,
				'code'    => 'incompatible_unit',
				'message' => sprintf( 'Observation unit "%s" does not match ingredient purchase unit "%s".', $unit, $expected_unit ),
			);
		}
		return array( 'ok' => true, 'unit' => $unit );
	}

	private function validate_pricing_and_quantities(
		array $observation,
		?array $audit,
		bool $available,
		array $cols,
		array $context,
		array &$warnings
	): array {
		$pkg_p_spec = $cols['package_price'] ?? array( 'precision' => 16, 'scale' => 4 );
		$pkg_q_spec = $cols['package_quantity'] ?? array( 'precision' => 16, 'scale' => 6 );

		if ( array_key_exists( 'regular_price_verified', $observation ) && null !== $observation['regular_price_verified'] && ! is_bool( $observation['regular_price_verified'] ) ) {
			return array( 'ok' => false, 'code' => 'invalid_regular_price_verified_flag', 'message' => 'regular_price_verified must be a boolean.' );
		}
		$raw_verified = isset( $observation['regular_price_verified'] ) && true === $observation['regular_price_verified'];

		if ( ! $available ) {
			// A stock-only event supersedes an older offer even with stale price fields.
			return array(
				'ok' => true, 'regular_price_verified' => false,
				'package_price' => null, 'package_quantity' => null, 'unit_price' => null,
			);
		}

		if ( ! $raw_verified ) {
			return array( 'ok' => false, 'code' => 'unverified_regular_price', 'message' => 'Available products must have regular_price_verified === true.' );
		}
		if ( ! array_key_exists( 'package_price', $observation ) || null === $observation['package_price'] || '' === $observation['package_price'] ) {
			return array( 'ok' => false, 'code' => 'missing_package_price', 'message' => 'Regular package_price is required for available products.' );
		}
		if ( ! array_key_exists( 'package_quantity', $observation ) || null === $observation['package_quantity'] || '' === $observation['package_quantity'] ) {
			return array( 'ok' => false, 'code' => 'missing_package_quantity', 'message' => 'package_quantity is required for available products.' );
		}

		$pkg_p_res = $this->format_positive_decimal( $observation['package_price'], (int) $pkg_p_spec['precision'], (int) $pkg_p_spec['scale'] );
		if ( ! $pkg_p_res['ok'] ) {
			$p_code = 'decimal_overflow' === $pkg_p_res['code'] ? 'package_price_out_of_range' : 'invalid_package_price';
			return array( 'ok' => false, 'code' => $p_code, 'message' => 'package_price is invalid or exceeds DECIMAL column range.' );
		}

		$pkg_q_res = $this->format_positive_decimal( $observation['package_quantity'], (int) $pkg_q_spec['precision'], (int) $pkg_q_spec['scale'] );
		if ( ! $pkg_q_res['ok'] ) {
			$q_code = 'decimal_overflow' === $pkg_q_res['code'] ? 'package_quantity_out_of_range' : 'invalid_package_quantity';
			return array( 'ok' => false, 'code' => $q_code, 'message' => 'package_quantity is invalid, zero, or exceeds DECIMAL column range.' );
		}

		if ( 'عدد' === trim( $observation['unit'] ) && floor( $pkg_q_res['float'] ) !== $pkg_q_res['float'] ) {
			return array( 'ok' => false, 'code' => 'fractional_count', 'message' => 'Count must be a whole number.' );
		}
		$pkg_price_float = $pkg_p_res['float'];

		$discount_guard = $this->verify_no_discount_substitution( $pkg_price_float, $observation, $audit );
		if ( null !== $discount_guard ) {
			return array( 'ok' => false, 'code' => $discount_guard, 'message' => 'Regular price failed promotional/selling-price integrity verification.' );
		}

		$unit_price = $this->unit_decimal( $pkg_p_res['formatted'], $pkg_q_res['formatted'] );
		if ( null === $unit_price ) {
			return array( 'ok' => false, 'code' => 'unit_price_out_of_range', 'message' => 'Unit price outside DECIMAL(18,6).' );
		}
		$computed_unit_float = (float) $unit_price;

		if ( array_key_exists( 'unit_price', $observation ) && null !== $observation['unit_price'] && '' !== $observation['unit_price'] ) {
			$sup_res = $this->parse_strict_positive_float( $observation['unit_price'] );
			if ( null === $sup_res ) {
				return array( 'ok' => false, 'code' => 'invalid_unit_price', 'message' => 'Supplied unit_price must be a positive finite number.' );
			}
			$abs_diff = abs( $computed_unit_float - $sup_res );
			$rel_diff = $abs_diff / $computed_unit_float;
			$rel_tol  = isset( $context['unit_price_tolerance'] ) && is_numeric( $context['unit_price_tolerance'] ) && (float) $context['unit_price_tolerance'] > 0
				? (float) $context['unit_price_tolerance']
				: 0.005;

			$within_rounding = ( $rel_diff <= $rel_tol ) && ( $abs_diff <= 0.55 || $rel_diff <= 0.0005 );
			if ( ! $within_rounding ) {
				return array(
					'ok'      => false,
					'code'    => 'inconsistent_unit_price',
					'message' => 'Supplied unit_price is materially inconsistent with package_price / package_quantity.',
				);
			}
			if ( $abs_diff > 1e-5 ) {
				$warnings[] = 'supplied_unit_price_recalculated_to_exact_precision';
			}
		} else {
			$warnings[] = 'missing_unit_price_recalculated';
		}

		return array(
			'ok'                     => true,
			'regular_price_verified' => true,
			'package_price'          => $pkg_p_res['formatted'],
			'package_quantity'       => $pkg_q_res['formatted'],
			'unit_price'             => $unit_price,
		);
	}

	// Divide DECIMAL(16,4) by DECIMAL(16,6) using integer long division.
	// Eight zeroes align the two scales and retain six fractional digits.
	private function unit_decimal( string $price, string $quantity ): ?string {
		$divisor = (int) str_replace( '.', '', $quantity );
		$digits = str_replace( '.', '', $price ) . '00000000';
		$remainder = 0;
		$result = '';
		foreach ( str_split( $digits ) as $digit ) {
			$remainder = $remainder * 10 + (int) $digit;
			$result .= intdiv( $remainder, $divisor );
			$remainder %= $divisor;
		}
		$result = ltrim( $result, '0' );
		if ( strlen( $result ) > 18 ) {
			return null;
		}
		$rounded = (int) $result + (int) ( 2 * $remainder >= $divisor );
		if ( $rounded <= 0 || $rounded > 999999999999999999 ) {
			return null;
		}
		$text = str_pad( (string) $rounded, 7, '0', STR_PAD_LEFT );
		return substr( $text, 0, -6 ) . '.' . substr( $text, -6 );
	}

	private function verify_no_discount_substitution( float $package_price, array $observation, ?array $audit ): ?string {
		if ( isset( $observation['selling_price'] ) && null !== $observation['selling_price'] && '' !== $observation['selling_price'] ) {
			$sell = $this->parse_strict_positive_float( $observation['selling_price'] );
			if ( null === $sell ) {
				return 'invalid_selling_price';
			}
			if ( $package_price + 1e-6 < $sell ) {
				return 'regular_price_below_selling_price';
			}
			if ( ! empty( $observation['discount_percent'] ) && abs( $package_price - $sell ) < 1e-6 ) {
				return 'unverified_discounted_regular_price';
			}
		}

		if ( isset( $audit['price_evidence'] ) && ! is_array( $audit['price_evidence'] ) ) {
			return 'invalid_price_evidence';
		}
		if ( isset( $audit['price_evidence'] ) ) {
			$ev = $audit['price_evidence'];
			if ( isset( $ev['currency_normalized'] ) && 'IRT' !== $ev['currency_normalized'] ) {
				return 'invalid_currency';
			}
			foreach ( array( 'package_price_toman', 'rrp_price_rial', 'regular_price_raw' ) as $field ) {
				if ( ! isset( $ev[ $field ] ) ) {
					continue;
				}
				$currency = 'regular_price_raw' === $field ? ( $ev['currency_raw'] ?? null ) : ( 'rrp_price_rial' === $field ? 'IRR' : 'IRT' );
				$regular = $this->parse_strict_positive_float( $ev[ $field ] );
				if ( ! in_array( $currency, array( 'IRR', 'IRT' ), true ) || null === $regular
					|| abs( $package_price - $regular / ( 'IRR' === $currency ? 10 : 1 ) ) > 0.00005 ) {
					return 'regular_price_mismatch';
				}
			}
			if ( array_key_exists( 'regular_price_verified', $ev ) && true !== $ev['regular_price_verified'] ) {
				return 'unverified_regular_price';
			}
			if ( ! empty( $ev['is_locked_for_digiplus'] ) ) {
				return 'membership_locked_price';
			}
			if ( isset( $ev['selling_price_toman'] ) && is_numeric( $ev['selling_price_toman'] ) ) {
				$sell_toman = (float) $ev['selling_price_toman'];
				if ( $package_price + 1e-6 < $sell_toman ) {
					return 'regular_price_below_selling_price';
				}
				$has_promo = ! empty( $ev['discount_percent'] ) || ! empty( $ev['is_incredible'] ) || ! empty( $ev['is_promotion'] );
				if ( $has_promo && abs( $package_price - $sell_toman ) < 1e-6 ) {
					return 'unverified_discounted_regular_price';
				}
			}
			if ( isset( $ev['rrp_price_rial'], $ev['selling_price_rial'] ) && is_numeric( $ev['rrp_price_rial'] ) && is_numeric( $ev['selling_price_rial'] ) ) {
				$rrp_r  = (float) $ev['rrp_price_rial'];
				$sell_r = (float) $ev['selling_price_rial'];
				if ( $rrp_r + 1e-6 < $sell_r ) {
					return 'regular_price_below_selling_price';
				}
				$has_promo = ! empty( $ev['discount_percent'] ) || ! empty( $ev['is_incredible'] ) || ! empty( $ev['is_promotion'] );
				if ( $has_promo && abs( $rrp_r - $sell_r ) < 1e-6 ) {
					return 'unverified_discounted_regular_price';
				}
			}
		}

		return null;
	}

	private function format_positive_decimal( $raw_value, int $precision, int $scale ): array {
		$num = $this->parse_strict_positive_float( $raw_value );
		if ( null === $num ) {
			return array( 'ok' => false, 'code' => 'invalid_numeric_value' );
		}

		$formatted = sp_price_format_decimal( $raw_value, $scale, false );
		if ( null === $formatted ) {
			return array( 'ok' => false, 'code' => 'invalid_numeric_value' );
		}
		if ( preg_match( '/^0(?:\.0+)?$/', $formatted ) ) {
			return array( 'ok' => false, 'code' => 'decimal_underflow' );
		}

		$parts          = explode( '.', $formatted, 2 );
		$max_int_digits = max( 1, $precision - $scale );
		if ( strlen( $parts[0] ) > $max_int_digits ) {
			return array( 'ok' => false, 'code' => 'decimal_overflow' );
		}

		return array( 'ok' => true, 'float' => (float) $formatted, 'formatted' => $formatted );
	}

	private function parse_strict_positive_float( $value ): ?float {
		if ( is_bool( $value ) || null === $value || is_array( $value ) || is_object( $value ) || is_resource( $value ) ) {
			return null;
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			$num = (float) $value;
			return ( is_finite( $num ) && $num > 0.0 ) ? $num : null;
		}
		if ( ! is_string( $value ) ) {
			return null;
		}
		$trimmed = trim( $value );
		if ( '' === $trimmed || ! preg_match( '/^\+?(?:\d+(?:\.\d+)?|\.\d+)$/', $trimmed ) ) {
			return null;
		}
		$num = (float) $trimmed;
		return ( is_finite( $num ) && $num > 0.0 ) ? $num : null;
	}

	private function validate_brand_metadata( array $observation, array $cols, array &$warnings ): array {
		$max_bid_len   = $cols['brand_id']['max_chars'] ?? 64;
		$max_bname_len = $cols['brand_name']['max_chars'] ?? 120;

		$raw_bid   = $observation['brand_id'] ?? '';
		$raw_bname = $observation['brand_name'] ?? '';

		if ( null !== $raw_bid && ! is_string( $raw_bid ) ) {
			return array( 'ok' => false, 'code' => 'invalid_brand_id', 'message' => 'brand_id must be a string or null.' );
		}
		if ( null !== $raw_bname && ! is_string( $raw_bname ) ) {
			return array( 'ok' => false, 'code' => 'invalid_brand_name', 'message' => 'brand_name must be a string or null.' );
		}

		$brand_id   = strtolower( trim( (string) $raw_bid ) );
		$brand_name = trim( (string) $raw_bname );

		if ( '' !== $brand_name && ! $this->is_clean_utf8( $brand_name ) ) {
			return array( 'ok' => false, 'code' => 'invalid_brand_name', 'message' => 'brand_name contains invalid UTF-8 or control characters.' );
		}
		if ( $this->utf8_length( $brand_name ) > $max_bname_len ) {
			return array( 'ok' => false, 'code' => 'brand_name_too_long', 'message' => 'brand_name exceeds schema varchar limit.' );
		}

		if ( array_key_exists( 'needs_review', $observation ) && null !== $observation['needs_review'] && ! is_bool( $observation['needs_review'] ) ) {
			return array( 'ok' => false, 'code' => 'invalid_needs_review_flag', 'message' => 'needs_review must be a boolean.' );
		}
		$needs_review = isset( $observation['needs_review'] ) ? (bool) $observation['needs_review'] : false;

		if ( array_key_exists( 'brand_confidence', $observation ) && null !== $observation['brand_confidence'] && '' !== $observation['brand_confidence'] ) {
			if ( ! is_string( $observation['brand_confidence'] ) ) {
				return array( 'ok' => false, 'code' => 'invalid_brand_confidence', 'message' => 'brand_confidence must be a string.' );
			}
			$confidence = strtolower( trim( $observation['brand_confidence'] ) );
			if ( ! in_array( $confidence, self::ALLOWED_CONFIDENCE, true ) ) {
				return array( 'ok' => false, 'code' => 'invalid_brand_confidence', 'message' => 'brand_confidence must be high, medium, or low.' );
			}
		} else {
			$confidence = 'low';
			$warnings[] = 'missing_brand_confidence_defaulted_low';
		}

		$is_unknown_token = in_array( $brand_id, self::UNKNOWN_BRAND_TOKENS, true );

		if ( ! $is_unknown_token ) {
			if ( strlen( $brand_id ) > $max_bid_len || ! preg_match( '/^[a-z0-9][a-z0-9_-]*$/', $brand_id ) ) {
				return array( 'ok' => false, 'code' => 'invalid_brand_id', 'message' => 'brand_id must match [a-z0-9_-] within schema length.' );
			}
			if ( '' === $brand_name ) {
				return array( 'ok' => false, 'code' => 'missing_brand_name', 'message' => 'brand_name is required when a known brand_id is supplied.' );
			}
		}

		$reason_code = '';
		if ( $is_unknown_token ) {
			// Preserve unknown brand state without fabricating a brand_id; keep raw brand_name only if non-placeholder.
			$brand_id = '';
			if ( in_array( strtolower( $brand_name ), self::UNKNOWN_BRAND_TOKENS, true ) ) {
				$brand_name = '';
			}
			$confidence   = 'low';
			$needs_review = true;
			$reason_code  = 'unknown_brand';
			$warnings[]   = 'unknown_brand_preserved_for_review';
		} elseif ( 'low' === $confidence ) {
			$needs_review = true;
			$reason_code  = 'low_brand_confidence';
		} elseif ( $needs_review ) {
			$reason_code = 'brand_flagged_for_review';
		}

		return array(
			'ok'               => true,
			'brand_id'         => $brand_id,
			'brand_name'       => $brand_name,
			'brand_confidence' => $confidence,
			'needs_review'     => $needs_review,
			'reason_code'      => $reason_code,
		);
	}

	private function validate_geographic_scope(
		array $observation,
		?array $audit,
		array $context,
		int $max_chars,
		array &$warnings
	): array {
		$verified_scopes = array();

		if ( isset( $observation['geographic_scope'] ) && null !== $observation['geographic_scope'] && '' !== $observation['geographic_scope'] ) {
			if ( ! is_string( $observation['geographic_scope'] ) ) {
				return array( 'ok' => false, 'code' => 'invalid_geographic_scope', 'message' => 'geographic_scope must be a string.' );
			}
			$claim = $this->canonicalize_scope_token( $observation['geographic_scope'], $max_chars );
			if ( null === $claim ) {
				return array( 'ok' => false, 'code' => 'invalid_geographic_scope', 'message' => 'Invalid scope.' );
			}
			if ( 'unspecified' !== $claim && true === ( $observation['geographic_scope_verified'] ?? false ) ) {
				$verified_scopes[ $claim ] = true;
			}
		}

		$loc_sources = array(
			'observation' => $observation['location'] ?? null,
			'audit'       => is_array( $audit ) ? ( $audit['location'] ?? null ) : null,
			'context'     => $context['location'] ?? null,
		);
		foreach ( $loc_sources as $origin => $loc ) {
			if ( null === $loc ) {
				continue;
			}
			if ( ! is_array( $loc ) ) {
				return array( 'ok' => false, 'code' => 'invalid_location_metadata', 'message' => "Malformed location block in {$origin}." );
			}
			$raw_city = $loc['city'] ?? ( $loc['canonical_city'] ?? null );
			if ( null === $raw_city || '' === $raw_city ) {
				continue;
			}
			if ( ! is_string( $raw_city ) ) {
				return array( 'ok' => false, 'code' => 'invalid_location_metadata', 'message' => "Location city in {$origin} must be a string." );
			}
			$is_verified = array_key_exists( 'verified', $loc ) && true === $loc['verified'];
			if ( ! $is_verified ) {
				$warnings[] = "unverified_{$origin}_location_kept_unspecified";
				continue;
			}
			$canon = $this->canonicalize_scope_token( $raw_city, $max_chars );
			if ( null === $canon || 'unspecified' === $canon ) {
				return array( 'ok' => false, 'code' => 'invalid_geographic_scope', 'message' => "Invalid verified city in {$origin}." );
			}
			$verified_scopes[ $canon ] = true;
		}

		if ( isset( $context['geographic_scope'] ) && null !== $context['geographic_scope'] && '' !== $context['geographic_scope'] ) {
			if ( ! is_string( $context['geographic_scope'] ) ) {
				return array( 'ok' => false, 'code' => 'invalid_geographic_scope', 'message' => 'Context geographic_scope must be a string.' );
			}
			$ctx_canon = $this->canonicalize_scope_token( $context['geographic_scope'], $max_chars );
			if ( null === $ctx_canon ) {
				return array( 'ok' => false, 'code' => 'invalid_geographic_scope', 'message' => 'Malformed context geographic_scope.' );
			}
			if ( 'unspecified' !== $ctx_canon ) {
				if ( ! empty( $verified_scopes ) && ! isset( $verified_scopes[ $ctx_canon ] ) ) {
					return array( 'ok' => false, 'code' => 'geographic_scope_conflict', 'message' => 'Observation city conflicts with context geographic_scope.' );
				}
				if ( true === ( $context['geographic_scope_verified'] ?? false ) ) {
					$verified_scopes[ $ctx_canon ] = true;
				}
			}
		}

		if ( ! $verified_scopes && ! empty( $context['require_verified_location'] ) ) {
			return array( 'ok' => false, 'code' => 'unverified_geographic_scope', 'message' => 'Verified location required.' );
		}
		if ( count( $verified_scopes ) > 1 ) {
			return array( 'ok' => false, 'code' => 'geographic_scope_conflict', 'message' => 'Conflicting verified geographic scopes detected on observation.' );
		}

		$resolved = ! empty( $verified_scopes ) ? (string) array_key_first( $verified_scopes ) : 'unspecified';
		return array( 'ok' => true, 'scope' => $resolved );
	}

	private function canonicalize_scope_token( string $raw_scope, int $max_chars ): ?string {
		$trimmed = trim( $raw_scope );
		if ( '' === $trimmed || in_array( strtolower( $trimmed ), array( 'unspecified', 'unknown' ), true ) ) {
			return 'unspecified';
		}
		if ( function_exists( 'sp_vagg_canonicalize_city' ) ) {
			$canon = sp_vagg_canonicalize_city( $trimmed );
		} elseif ( function_exists( 'sp_snapp_canonicalize_city' ) ) {
			$canon = sp_snapp_canonicalize_city( $trimmed );
		} else {
			$cities = array( 'تهران' => 'tehran', 'کرج' => 'karaj', 'اصفهان' => 'isfahan', 'مشهد' => 'mashhad', 'شیراز' => 'shiraz', 'تبریز' => 'tabriz', 'قم' => 'qom', 'اهواز' => 'ahvaz', 'رشت' => 'rasht', 'یزد' => 'yazd' );
			$canon  = $cities[ $trimmed ] ?? strtolower( $trimmed );
		}

		if ( ! is_string( $canon ) || strlen( $canon ) > $max_chars || ! preg_match( '/^[a-z0-9][a-z0-9_-]{1,47}$/', $canon ) ) {
			return null;
		}
		return $canon;
	}

	private function validate_variant_metadata( array $observation, array $context, array $cols ): array {
		if ( isset( $context['variant'] ) && ! is_array( $context['variant'] ) ) {
			return array( 'ok' => false, 'code' => 'invalid_variant_metadata', 'message' => 'context[variant] must be an array when supplied.' );
		}
		$ctx_var = $context['variant'] ?? array();

		$obs_vid  = $observation['variant_id'] ?? null;
		$ctx_vid  = $ctx_var['variant_id'] ?? null;
		$obs_ckey = $observation['compatibility_key'] ?? null;
		$ctx_ckey = $ctx_var['compatibility_key'] ?? null;

		if ( null !== $obs_vid && null !== $ctx_vid && $obs_vid !== $ctx_vid ) {
			return array( 'ok' => false, 'code' => 'conflicting_variant_metadata', 'message' => 'Observation variant_id conflicts with context variant_id.' );
		}
		if ( null !== $obs_ckey && null !== $ctx_ckey && $obs_ckey !== $ctx_ckey ) {
			return array( 'ok' => false, 'code' => 'conflicting_variant_metadata', 'message' => 'Observation compatibility_key conflicts with context compatibility_key.' );
		}

		$raw_vid  = $obs_vid ?? $ctx_vid;
		$raw_ckey = $obs_ckey ?? $ctx_ckey;

		if ( ( null === $raw_vid || '' === $raw_vid ) && ( null === $raw_ckey || '' === $raw_ckey ) ) {
			return array(
				'ok'                 => true,
				'variant_id'         => '',
				'compatibility_key'  => '',
				'compatibility_hash' => sp_price_compatibility_hash( '' ),
				'needs_review'       => false,
			);
		}

		if ( ! is_string( $raw_vid ) || ! is_string( $raw_ckey ) || '' === trim( $raw_vid ) || '' === trim( $raw_ckey ) ) {
			return array(
				'ok'      => false,
				'code'    => 'incomplete_variant_metadata',
				'message' => 'Both variant_id and compatibility_key must be non-empty strings when variant metadata is supplied.',
			);
		}

		$max_vid_len = $cols['variant_id']['max_chars'] ?? 96;
		$variant_id  = trim( $raw_vid );
		if ( strlen( $variant_id ) > $max_vid_len || ! preg_match( '/^[a-z0-9][a-z0-9_-]*$/', $variant_id ) ) {
			return array( 'ok' => false, 'code' => 'invalid_variant_id', 'message' => 'variant_id must match lowercase [a-z0-9_-] within schema length.' );
		}

		$compatibility_key = trim( $raw_ckey );
		if ( ! $this->is_clean_utf8( $compatibility_key ) ) {
			return array( 'ok' => false, 'code' => 'invalid_compatibility_key', 'message' => 'compatibility_key contains invalid UTF-8 or control characters.' );
		}

		$ck_spec = $cols['compatibility_key'] ?? array( 'type' => 'text', 'max_bytes' => 65535 );
		if ( isset( $ck_spec['max_chars'] ) && $this->utf8_length( $compatibility_key ) > (int) $ck_spec['max_chars'] ) {
			return array( 'ok' => false, 'code' => 'compatibility_key_exceeds_schema_limit', 'message' => 'compatibility_key exceeds schema column limit; truncation is prohibited.' );
		}
		if ( isset( $ck_spec['max_bytes'] ) && strlen( $compatibility_key ) > (int) $ck_spec['max_bytes'] ) {
			return array( 'ok' => false, 'code' => 'compatibility_key_exceeds_schema_limit', 'message' => 'compatibility_key exceeds schema byte limit; truncation is prohibited.' );
		}

		if ( explode( '|', $compatibility_key, 2 )[0] !== $variant_id ) {
			return array( 'ok' => false, 'code' => 'inconsistent_compatibility_key', 'message' => 'compatibility_key leading segment must match variant_id.' );
		}

		if ( ! empty( $ctx_var['exclusion_reasons'] ) && is_array( $ctx_var['exclusion_reasons'] ) ) {
			return array( 'ok' => false, 'code' => 'excluded_variant', 'message' => 'Variant metadata indicates an excluded product variant.' );
		}

		return array(
			'ok'                 => true,
			'variant_id'         => $variant_id,
			'compatibility_key'  => $compatibility_key,
			'compatibility_hash' => sp_price_compatibility_hash( $compatibility_key ),
			'needs_review'       => ! empty( $ctx_var['needs_review'] ),
		);
	}

	private function validate_internal_audit(
		string $source,
		array $observation,
		?array $audit,
		int $max_url_chars,
		array $context,
		array &$warnings
	): array {
		$raw_url = null;
		if ( is_array( $audit ) && array_key_exists( 'product_url', $audit ) && null !== $audit['product_url'] ) {
			$raw_url = $audit['product_url'];
		} elseif ( array_key_exists( 'product_url', $observation ) && null !== $observation['product_url'] ) {
			$raw_url    = $observation['product_url'];
			$warnings[] = 'product_url_kept_internal';
		}

		$product_url = null;
		if ( null !== $raw_url && '' !== $raw_url ) {
			if ( ! is_string( $raw_url ) || ! $this->is_clean_utf8( $raw_url ) ) {
				return array( 'ok' => false, 'code' => 'invalid_product_url', 'message' => 'product_url must be a valid UTF-8 string.' );
			}
			$trimmed_url = trim( $raw_url );
			if ( strlen( $trimmed_url ) > $max_url_chars || preg_match( '/\s/', $trimmed_url ) ) {
				return array( 'ok' => false, 'code' => 'invalid_product_url', 'message' => 'product_url exceeds column length or contains whitespace.' );
			}
			$parts  = parse_url( $trimmed_url );
			$scheme = isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : '';
			$host   = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
			if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || ! in_array( $scheme, array( 'https', 'http' ), true ) || '' === $host ) {
				return array( 'ok' => false, 'code' => 'invalid_product_url', 'message' => 'product_url must be a valid HTTP/HTTPS URL.' );
			}
			$expected_domain = self::ALLOWED_SOURCES[ $source ];
			if ( $host !== $expected_domain && ! str_ends_with( $host, '.' . $expected_domain ) ) {
				return array( 'ok' => false, 'code' => 'product_url_domain_mismatch', 'message' => 'product_url host does not match observation source.' );
			}
			$product_url = $trimmed_url;
		}

		if ( null === $audit ) {
			return array( 'ok' => true, 'product_url' => $product_url, 'audit_json' => null );
		}

		$max_bytes = isset( $context['max_audit_bytes'] ) && is_numeric( $context['max_audit_bytes'] )
			? min( self::HARD_MAX_AUDIT, max( 1024, (int) $context['max_audit_bytes'] ) )
			: self::DEFAULT_MAX_AUDIT;

		$flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;
		try {
			$json = json_encode( $audit, $flags | JSON_THROW_ON_ERROR, 16 );
		} catch ( JsonException $e ) {
			return array( 'ok' => false, 'code' => 'invalid_audit_json', 'message' => 'Audit metadata could not be encoded as valid JSON.' );
		}

		if ( ! is_string( $json ) || strlen( $json ) > $max_bytes ) {
			return array( 'ok' => false, 'code' => 'audit_json_too_large', 'message' => 'Encoded audit_json exceeds maximum allowed byte size.' );
		}

		return array( 'ok' => true, 'product_url' => $product_url, 'audit_json' => $json );
	}

	private function compute_observation_hash(
		int $run_id,
		string $source,
		string $product_id,
		string $ingredient_key,
		string $observed_at_utc,
		array $facts
	): array {
		try {
			$hash = sp_price_observation_hash( $run_id, $source, $product_id, $ingredient_key, $observed_at_utc, $facts );
		} catch ( Throwable $e ) {
			return array( 'ok' => false, 'code' => 'observation_hash_failed', 'message' => 'Failed to compute observation_hash.' );
		}

		if ( ! is_string( $hash ) || ! preg_match( '/^[0-9a-f]{64}$/', $hash ) ) {
			return array( 'ok' => false, 'code' => 'invalid_observation_hash', 'message' => 'sp_price_observation_hash() did not return a 64-char SHA-256 hex digest.' );
		}

		return array( 'ok' => true, 'hash' => $hash );
	}

	private function is_clean_utf8( string $value ): bool {
		if ( '' === $value ) {
			return true;
		}
		if ( ! preg_match( '//u', $value ) ) {
			return false;
		}
		return ! preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value );
	}

	private function utf8_length( string $value ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : (int) preg_match_all( '/./us', $value );
	}

	private function reject( string $code, string $message, array $warnings ): array {
		return array(
			'ok'       => false,
			'status'   => 'rejected',
			'code'     => $code,
			'message'  => $message,
			'row'      => null,
			'warnings' => array_values( array_unique( $warnings ) ),
		);
	}
}
