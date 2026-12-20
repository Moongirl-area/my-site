<?php
/**
 * Soodpaz Phase 7.2B.1 — Variant & Brand Price Proposal Validator.
 *
 * Target path: theme/inc/price-proposal-validator.php
 *
 * Pure validation and normalization of a single variant reference-price proposal
 * or a single per-brand price proposal produced by `sp_aggregate_variant_prices()`
 * into a schema-exact `sp_price_proposals` row.
 *
 * Architectural & financial guarantees:
 * - Pure deterministic PHP 8+: zero database queries, zero HTTP requests, zero WordPress hooks,
 *   zero external dependencies, and zero input mutation.
 * - Preserves ingredient, full untruncated `compatibility_key`, `variant_id`, brand identity,
 *   and `geographic_scope` without mixing distinct compatibility groups, brands, or cities.
 * - Reuses `sp_price_proposal_hash()`, `sp_price_compatibility_hash()`, `sp_price_format_decimal()`,
 *   `sp_price_to_utc_datetime()`, `sp_price_public_projection()`, and `sp_price_schema_sql()`.
 * - Never invents missing source data, brand metadata, prices, or timestamps.
 * - Marks every validated proposal strictly `pending` (`approved_price = null`, `reviewed_by = null`,
 *   `reviewed_at_utc = null`) and keeps internal store/source/audit evidence out of public projections.
 *
 * @package Soodpaz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'sp_price_proposal_hash' ) && file_exists( __DIR__ . '/price-schema.php' ) ) {
	require_once __DIR__ . '/price-schema.php';
}

final class SP_Price_Proposal_Validator {

	private const ALLOWED_SCOPES     = array( 'reference', 'brand' );
	private const ALLOWED_CONFIDENCE = array( 'high', 'medium', 'low' );
	private const ALLOWED_SOURCES    = array(
		'digikala_fresh' => true,
		'snapp_market'   => true,
	);

	private const PROHIBITED_SOURCE_TOKENS = array(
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

	private const UNKNOWN_BRAND_TOKENS = array(
		'',
		'unknown',
		'unbranded',
		'none',
		'null',
		'other',
		'misc',
		'generic',
		'n/a',
		'na',
	);

	private const FORBIDDEN_ATTRIBUTE_KEYS = array(
		'source',
		'sources',
		'source_prices',
		'samples',
		'product_url',
		'url',
		'uri',
		'vendor',
		'product_id',
		'audit',
		'audit_json',
		'excluded_observations',
		'review_observations',
	);

	private const FATAL_AGGREGATION_REASONS = array(
		'invalid_ingredient_key',
		'audit_mismatch',
		'geographic_scope_conflict',
		'unverified_geographic_scope',
		'mixed_verified_and_unknown_geographic_scope',
	);

	private const DEFAULT_MAX_AUDIT_BYTES = 65536;
	private const HARD_MAX_AUDIT_BYTES    = 262144;
	private const MAX_TEXT_COLUMN_BYTES   = 65535;
	private const MAX_UINT32              = 4294967295;
	private const MAX_UINT16              = 65535;
	private const MAX_RECOMMENDED_RANK    = 3;

	/** @var array<string,array<string,mixed>>|null */
	private static ?array $schema_columns = null;

	/**
	 * Validate and normalize one variant reference-price proposal from `sp_aggregate_variant_prices()`.
	 *
	 * @param int                 $run_id            Positive collection run ID.
	 * @param array<string,mixed> $aggregation       Output of `sp_aggregate_variant_prices()`.
	 * @param string              $compatibility_key Target variant compatibility key.
	 * @param array<string,mixed> $context           Validation context (requires `created_at_utc`, `created_at`, or `now`).
	 * @return array<string,mixed>
	 */
	public function validate_reference_proposal(
		int $run_id,
		array $aggregation,
		string $compatibility_key,
		array $context = array()
	): array {
		if ( isset( $context['proposal_scope'] ) && 'reference' !== $context['proposal_scope'] ) {
			return $this->single_error_result( 'conflicting_proposal_scope', 'proposal_scope', 'Context proposal_scope conflicts with reference proposal validation.' );
		}
		if ( isset( $context['brand_id'] ) && '' !== trim( (string) $context['brand_id'] ) ) {
			return $this->single_error_result( 'brand_not_allowed_for_reference_scope', 'brand_id', 'Reference proposals cannot target a specific brand_id.' );
		}
		$ctx                      = $context;
		$ctx['proposal_scope']    = 'reference';
		$ctx['compatibility_key'] = $compatibility_key;
		unset( $ctx['brand_id'] );

		return $this->validate_from_resolved_inputs( $run_id, $aggregation, $ctx );
	}

	/**
	 * Validate and normalize one individual brand-price proposal from `sp_aggregate_variant_prices()`.
	 *
	 * @param int                 $run_id            Positive collection run ID.
	 * @param array<string,mixed> $aggregation       Output of `sp_aggregate_variant_prices()`.
	 * @param string              $compatibility_key Target variant compatibility key.
	 * @param string              $brand_id          Target canonical brand identifier.
	 * @param array<string,mixed> $context           Validation context (requires `created_at_utc`, `created_at`, or `now`).
	 * @return array<string,mixed>
	 */
	public function validate_brand_proposal(
		int $run_id,
		array $aggregation,
		string $compatibility_key,
		string $brand_id,
		array $context = array()
	): array {
		if ( isset( $context['proposal_scope'] ) && 'brand' !== $context['proposal_scope'] ) {
			return $this->single_error_result( 'conflicting_proposal_scope', 'proposal_scope', 'Context proposal_scope conflicts with brand proposal validation.' );
		}
		if ( isset( $context['brand_id'] ) && is_string( $context['brand_id'] ) && trim( $context['brand_id'] ) !== trim( $brand_id ) ) {
			return $this->single_error_result( 'conflicting_brand_id', 'brand_id', 'Context brand_id conflicts with requested brand_id argument.' );
		}
		$ctx                      = $context;
		$ctx['proposal_scope']    = 'brand';
		$ctx['compatibility_key'] = $compatibility_key;
		$ctx['brand_id']          = $brand_id;

		return $this->validate_from_resolved_inputs( $run_id, $aggregation, $ctx );
	}

	/**
	 * Unified validation entrypoint for one variant reference-price proposal or one brand-price proposal.
	 *
	 * Supports either:
	 * - `validate($run_id, $aggregation, $compatibility_key, $brand_id, $context)`
	 * - `validate($run_id, $aggregation_or_variant, $context)`
	 *
	 * @param int                 $run_id                       Positive collection run ID.
	 * @param array<string,mixed> $aggregation_or_proposal      Full `sp_aggregate_variant_prices()` result or single variant group array.
	 * @param string|array        $compatibility_key_or_context Target compatibility key string, or context array.
	 * @param string|null         $brand_id                     Target brand ID for `'brand'` scope, or null for `'reference'` scope.
	 * @param array<string,mixed> $context                      Optional validation context when 3rd parameter is a compatibility key.
	 * @return array<string,mixed>
	 */
	public function validate(
		int $run_id,
		array $aggregation_or_proposal,
		string|array $compatibility_key_or_context = array(),
		?string $brand_id = null,
		array $context = array()
	): array {
		if ( is_array( $compatibility_key_or_context ) ) {
			if ( null !== $brand_id || ! empty( $context ) ) {
				return $this->single_error_result(
					'invalid_validation_arguments',
					'context',
					'Cannot combine context array in third parameter with trailing brand_id or context arguments.'
				);
			}
			return $this->validate_from_resolved_inputs( $run_id, $aggregation_or_proposal, $compatibility_key_or_context );
		}

		if ( isset( $context['compatibility_key'] ) && $context['compatibility_key'] !== $compatibility_key_or_context ) {
			return $this->single_error_result(
				'conflicting_compatibility_key',
				'compatibility_key',
				'Context compatibility_key conflicts with compatibility_key argument.'
			);
		}

		if ( null !== $brand_id ) {
			return $this->validate_brand_proposal( $run_id, $aggregation_or_proposal, $compatibility_key_or_context, $brand_id, $context );
		}

		if ( isset( $context['proposal_scope'] ) && 'brand' === $context['proposal_scope'] ) {
			$ctx_brand = isset( $context['brand_id'] ) && is_string( $context['brand_id'] ) ? $context['brand_id'] : '';
			return $this->validate_brand_proposal( $run_id, $aggregation_or_proposal, $compatibility_key_or_context, $ctx_brand, $context );
		}

		return $this->validate_reference_proposal( $run_id, $aggregation_or_proposal, $compatibility_key_or_context, $context );
	}

	/**
	 * Produce a customer-safe projection of a proposal row with internal store, source,
	 * reviewer, hash, audit, and unapproved price fields stripped.
	 *
	 * @param array<string,mixed> $proposal_row Normalized proposal row.
	 * @return array<string,mixed>
	 */
	public function project_public( array $proposal_row ): array {
		$input = $proposal_row;
		if ( isset( $input['proposal_scope'] ) && ! isset( $input['price_scope'] ) && is_string( $input['proposal_scope'] ) ) {
			$input['price_scope'] = $input['proposal_scope'];
		}

		// Pending or unapproved proposals must never expose any price as approved/published.
		if ( 'approved' !== ( $input['approval_status'] ?? 'pending' ) ) {
			unset( $input['approved_price'], $input['effective_from_utc'] );
		}
		unset(
			$input['proposed_price'],
			$input['exact_price'],
			$input['min_price'],
			$input['max_price'],
			$input['previous_approved_price'],
			$input['change_ratio'],
			$input['audit_json'],
			$input['review_reasons_json'],
			$input['attributes_json'],
			$input['proposal_hash'],
			$input['compatibility_hash'],
			$input['run_id'],
			$input['source'],
			$input['sources'],
			$input['source_prices'],
			$input['samples'],
			$input['product_url']
		);

		if ( function_exists( 'sp_price_public_projection' ) ) {
			return sp_price_public_projection( $input );
		}

		$allowlist = array(
			'price_scope',
			'ingredient_key',
			'brand_id',
			'brand_name',
			'variant_id',
			'compatibility_key',
			'variant_name_fa',
			'geographic_scope',
			'unit',
			'confidence',
		);
		$clean = array();
		foreach ( $allowlist as $field ) {
			if ( isset( $input[ $field ] ) && is_scalar( $input[ $field ] ) ) {
				$clean[ $field ] = $input[ $field ];
			}
		}
		return $clean;
	}

	private function validate_from_resolved_inputs( int $run_id, array $payload, array $context ): array {
		$errors   = array();
		$warnings = array();

		if ( ! $this->schema_helpers_ready() ) {
			return $this->single_error_result( 'missing_schema_helpers', 'schema', 'Required price-schema.php helper functions are not loaded.' );
		}

		if ( $run_id <= 0 ) {
			$this->add_error( $errors, 'invalid_run_id', 'run_id', 'run_id must be a positive integer.' );
		}

		// Block any attempt to pre-approve or publish a proposal.
		$override_err = $this->check_no_approval_override( $payload, $context );
		if ( null !== $override_err ) {
			$this->add_error( $errors, 'approval_override_prohibited', $override_err, 'Proposals must be staged as pending and cannot be pre-approved or published.' );
		}

		$cols = $this->resolve_schema_columns();

		// Resolve proposal_scope ('reference' or 'brand') and target brand_id.
		$scope_res = $this->resolve_scope_and_target_brand( $payload, $context );
		if ( ! $scope_res['ok'] ) {
			$this->add_error( $errors, $scope_res['code'], $scope_res['field'], $scope_res['message'] );
			return $this->build_rejected_result( $errors, $warnings );
		}
		$proposal_scope  = $scope_res['proposal_scope'];
		$target_brand_id = $scope_res['brand_id'];

		// Unpack full aggregation output vs direct single-variant structure without mixing groups.
		$extracted = $this->extract_variant_and_top_metadata( $payload, $context );
		if ( ! $extracted['ok'] ) {
			$this->add_error( $errors, $extracted['code'], $extracted['field'], $extracted['message'] );
			return $this->build_rejected_result( $errors, $warnings );
		}
		$variant         = $extracted['variant'];
		$raw_ing_key     = $extracted['ingredient_key'];
		$raw_unit        = $extracted['unit'];
		$raw_agg_geo     = $extracted['geographic_scope'];
		$has_agg_geo_key = $extracted['has_geographic_scope_key'];
		$top_reasons     = $extracted['top_review_reasons'];
		$top_audit       = $extracted['top_audit'];

		foreach ( self::FATAL_AGGREGATION_REASONS as $fatal_reason ) {
			if ( in_array( $fatal_reason, $top_reasons, true ) ) {
				$this->add_error( $errors, $fatal_reason, 'aggregation', 'Aggregation result carries fatal disqualification reason: ' . $fatal_reason );
			}
		}

		// Validate ingredient_key and purchase unit against catalog.
		$ing_res = $this->validate_ingredient_and_unit(
			$raw_ing_key,
			$raw_unit,
			$cols['ingredient_key']['max_chars'] ?? 64,
			$cols['unit']['max_chars'] ?? 32,
			$context
		);
		if ( ! $ing_res['ok'] ) {
			$this->add_error( $errors, $ing_res['code'], $ing_res['field'], $ing_res['message'] );
		}

		// Validate geographic_scope without mixing cities or inventing verification.
		$geo_res = $this->validate_geographic_scope(
			$raw_agg_geo,
			$has_agg_geo_key,
			$context,
			$cols['geographic_scope']['max_chars'] ?? 48
		);
		if ( ! $geo_res['ok'] ) {
			$this->add_error( $errors, $geo_res['code'], 'geographic_scope', $geo_res['message'] );
		}

		// Validate variant_id, full compatibility_key (no truncation), compatibility_hash, and variant_name_fa.
		$var_res = $this->validate_variant_identity( $variant, $context, $cols );
		if ( ! $var_res['ok'] ) {
			foreach ( $var_res['errors'] as $ve ) {
				$this->add_error( $errors, $ve['code'], $ve['field'], $ve['message'] );
			}
		}

		// Validate attributes_json ensuring clean UTF-8 and zero internal store/URL leakage.
		$attr_res = $this->validate_attributes_json(
			$variant['attributes'] ?? null,
			$cols['attributes_json']['max_bytes'] ?? self::MAX_TEXT_COLUMN_BYTES
		);
		if ( ! $attr_res['ok'] ) {
			$this->add_error( $errors, $attr_res['code'], 'attributes_json', $attr_res['message'] );
		}

		// Validate created_at_utc without inventing wall-clock timestamps.
		$created_res = $this->validate_created_at( $payload, $context );
		if ( ! $created_res['ok'] ) {
			$this->add_error( $errors, $created_res['code'], 'created_at_utc', $created_res['message'] );
		}

		if ( ! empty( $errors ) ) {
			return $this->build_rejected_result( $errors, $warnings );
		}

		$ingredient_key     = $ing_res['ingredient_key'];
		$unit               = $ing_res['unit'];
		$geographic_scope   = $geo_res['geographic_scope'];
		$variant_id         = $var_res['variant_id'];
		$compatibility_key  = $var_res['compatibility_key'];
		$compatibility_hash = $var_res['compatibility_hash'];
		$variant_name_fa    = $var_res['variant_name_fa'];
		$created_at_utc     = $created_res['created_at_utc'];

		// Validate all brands in the variant group so counts, sources, samples, and exact medians are verified.
		$brands_res = $this->validate_variant_brands(
			$variant,
			$ingredient_key,
			$unit,
			$geographic_scope,
			$cols
		);
		if ( ! $brands_res['ok'] ) {
			foreach ( $brands_res['errors'] as $be ) {
				$this->add_error( $errors, $be['code'], $be['field'], $be['message'] );
			}
			return $this->build_rejected_result( $errors, $warnings );
		}

		// Build scope-specific financial, count, rank, review, timestamp, and internal audit data.
		if ( 'reference' === $proposal_scope ) {
			$scoped = $this->extract_reference_proposal_metrics(
				$variant,
				$brands_res,
				$compatibility_key,
				$created_at_utc,
				$cols,
				$context,
				$top_audit,
				$warnings
			);
		} else {
			$scoped = $this->extract_brand_proposal_metrics(
				$variant,
				$brands_res,
				$target_brand_id,
				$compatibility_key,
				$created_at_utc,
				$cols,
				$context,
				$warnings
			);
		}

		if ( ! $scoped['ok'] ) {
			foreach ( $scoped['errors'] as $se ) {
				$this->add_error( $errors, $se['code'], $se['field'], $se['message'] );
			}
			return $this->build_rejected_result( $errors, $warnings );
		}

		try {
			$proposal_hash = sp_price_proposal_hash(
				$run_id,
				$proposal_scope,
				$ingredient_key,
				$compatibility_key,
				$scoped['brand_id'],
				$geographic_scope
			);
		} catch ( Throwable $e ) {
			return $this->single_error_result( 'proposal_hash_failed', 'proposal_hash', 'Failed to compute deterministic proposal_hash.' );
		}

		if ( ! is_string( $proposal_hash ) || ! preg_match( '/^[0-9a-f]{64}$/D', $proposal_hash ) ) {
			return $this->single_error_result( 'invalid_proposal_hash', 'proposal_hash', 'sp_price_proposal_hash() did not return a 64-character SHA-256 hex digest.' );
		}

		$row = array(
			'run_id'                  => $run_id,
			'proposal_hash'           => $proposal_hash,
			'proposal_scope'          => $proposal_scope,
			'ingredient_key'          => $ingredient_key,
			'brand_id'                => $scoped['brand_id'],
			'brand_name'              => $scoped['brand_name'],
			'variant_id'              => $variant_id,
			'compatibility_key'       => $compatibility_key,
			'compatibility_hash'      => $compatibility_hash,
			'variant_name_fa'         => $variant_name_fa,
			'geographic_scope'        => $geographic_scope,
			'unit'                    => $unit,
			'proposed_price'          => $scoped['proposed_price'],
			'exact_price'             => $scoped['exact_price'],
			'min_price'               => $scoped['min_price'],
			'max_price'               => $scoped['max_price'],
			'previous_approved_price' => $scoped['previous_approved_price'],
			'change_ratio'            => $scoped['change_ratio'],
			'sample_count'            => $scoped['sample_count'],
			'source_count'            => $scoped['source_count'],
			'recommended_rank'        => $scoped['recommended_rank'],
			'confidence'              => $scoped['confidence'],
			'needs_review'            => $scoped['needs_review'] ? 1 : 0,
			'approval_status'         => 'pending',
			'approved_price'          => null,
			'reviewed_by'             => null,
			'reviewed_at_utc'         => null,
			'oldest_observed_at_utc'  => $scoped['oldest_observed_at_utc'],
			'latest_observed_at_utc'  => $scoped['latest_observed_at_utc'],
			'created_at_utc'          => $created_at_utc,
			'attributes_json'         => $attr_res['json'],
			'review_reasons_json'     => $scoped['review_reasons_json'],
			'audit_json'              => $scoped['audit_json'],
		);

		return array(
			'ok'                => true,
			'status'            => 'pending',
			'code'              => null,
			'message'           => 'reference' === $proposal_scope
				? 'Variant reference price proposal validated and staged as pending.'
				: 'Brand price proposal validated and staged as pending.',
			'errors'            => array(),
			'row'               => $row,
			'public_projection' => $this->project_public( $row ),
			'warnings'          => array_values( array_unique( $warnings ) ),
		);
	}

	private function schema_helpers_ready(): bool {
		return function_exists( 'sp_price_format_decimal' )
			&& function_exists( 'sp_price_to_utc_datetime' )
			&& function_exists( 'sp_price_compatibility_hash' )
			&& function_exists( 'sp_price_proposal_hash' );
	}

	private function resolve_schema_columns(): array {
		if ( null !== self::$schema_columns ) {
			return self::$schema_columns;
		}

		$defaults = array(
			'proposal_scope'          => array( 'type' => 'varchar', 'max_chars' => 16 ),
			'ingredient_key'          => array( 'type' => 'varchar', 'max_chars' => 64 ),
			'brand_id'                => array( 'type' => 'varchar', 'max_chars' => 64 ),
			'brand_name'              => array( 'type' => 'varchar', 'max_chars' => 120 ),
			'variant_id'              => array( 'type' => 'varchar', 'max_chars' => 96 ),
			'compatibility_key'       => array( 'type' => 'text', 'max_bytes' => 65535 ),
			'variant_name_fa'         => array( 'type' => 'varchar', 'max_chars' => 191 ),
			'geographic_scope'        => array( 'type' => 'varchar', 'max_chars' => 48 ),
			'unit'                    => array( 'type' => 'varchar', 'max_chars' => 32 ),
			'proposed_price'          => array( 'type' => 'decimal', 'precision' => 16, 'scale' => 2 ),
			'exact_price'             => array( 'type' => 'decimal', 'precision' => 18, 'scale' => 6 ),
			'min_price'               => array( 'type' => 'decimal', 'precision' => 18, 'scale' => 6 ),
			'max_price'               => array( 'type' => 'decimal', 'precision' => 18, 'scale' => 6 ),
			'previous_approved_price' => array( 'type' => 'decimal', 'precision' => 16, 'scale' => 2 ),
			'change_ratio'            => array( 'type' => 'decimal', 'precision' => 10, 'scale' => 6 ),
			'confidence'              => array( 'type' => 'varchar', 'max_chars' => 16 ),
			'approval_status'         => array( 'type' => 'varchar', 'max_chars' => 20 ),
			'attributes_json'         => array( 'type' => 'text', 'max_bytes' => 65535 ),
			'review_reasons_json'     => array( 'type' => 'text', 'max_bytes' => 65535 ),
			'audit_json'              => array( 'type' => 'longtext', 'max_bytes' => 4294967295 ),
		);

		if ( ! function_exists( 'sp_price_schema_sql' ) ) {
			self::$schema_columns = $defaults;
			return self::$schema_columns;
		}

		$sql_map  = sp_price_schema_sql( 'wp_', 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci' );
		$prop_ddl = $sql_map['proposals'] ?? '';
		if ( ! is_string( $prop_ddl ) || '' === $prop_ddl ) {
			self::$schema_columns = $defaults;
			return self::$schema_columns;
		}

		$parsed = $defaults;
		foreach ( explode( "\n", $prop_ddl ) as $line ) {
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

	private function check_no_approval_override( array $payload, array $context ): ?string {
		foreach ( array( $payload, $context ) as $bag ) {
			if ( array_key_exists( 'approval_status', $bag ) && null !== $bag['approval_status'] && 'pending' !== $bag['approval_status'] ) {
				return 'approval_status';
			}
			foreach ( array( 'approved_price', 'reviewed_by', 'reviewed_at_utc' ) as $forbidden ) {
				if ( array_key_exists( $forbidden, $bag ) && null !== $bag[ $forbidden ] ) {
					return $forbidden;
				}
			}
		}
		return null;
	}

	private function resolve_scope_and_target_brand( array $payload, array $context ): array {
		$raw_scope = $context['proposal_scope'] ?? ( $payload['proposal_scope'] ?? null );
		$raw_brand = $context['brand_id'] ?? ( $payload['brand_id'] ?? null );

		if ( isset( $context['proposal_scope'], $payload['proposal_scope'] ) && $context['proposal_scope'] !== $payload['proposal_scope'] ) {
			return array( 'ok' => false, 'code' => 'conflicting_proposal_scope', 'field' => 'proposal_scope', 'message' => 'Payload and context specify conflicting proposal_scope values.' );
		}
		if ( isset( $context['brand_id'], $payload['brand_id'] ) && '' !== (string) $payload['brand_id'] && $context['brand_id'] !== $payload['brand_id'] ) {
			return array( 'ok' => false, 'code' => 'conflicting_brand_id', 'field' => 'brand_id', 'message' => 'Payload and context specify conflicting brand_id values.' );
		}

		if ( null !== $raw_brand && ! is_string( $raw_brand ) ) {
			return array( 'ok' => false, 'code' => 'invalid_brand_id', 'field' => 'brand_id', 'message' => 'brand_id must be a string when supplied.' );
		}
		$has_brand = is_string( $raw_brand ) && '' !== trim( $raw_brand );

		if ( null === $raw_scope ) {
			$scope = $has_brand ? 'brand' : 'reference';
		} else {
			if ( ! is_string( $raw_scope ) ) {
				return array( 'ok' => false, 'code' => 'invalid_proposal_scope', 'field' => 'proposal_scope', 'message' => 'proposal_scope must be a string.' );
			}
			$scope = strtolower( trim( $raw_scope ) );
			if ( ! in_array( $scope, self::ALLOWED_SCOPES, true ) ) {
				return array( 'ok' => false, 'code' => 'invalid_proposal_scope', 'field' => 'proposal_scope', 'message' => 'proposal_scope must be either reference or brand.' );
			}
		}

		if ( 'reference' === $scope ) {
			if ( $has_brand ) {
				return array( 'ok' => false, 'code' => 'brand_not_allowed_for_reference_scope', 'field' => 'brand_id', 'message' => 'Reference proposals must not carry a brand_id.' );
			}
			$raw_bname = $context['brand_name'] ?? ( $payload['brand_name'] ?? '' );
			if ( null !== $raw_bname && ( ! is_string( $raw_bname ) || '' !== trim( $raw_bname ) ) ) {
				return array( 'ok' => false, 'code' => 'brand_not_allowed_for_reference_scope', 'field' => 'brand_name', 'message' => 'Reference proposals must not carry a brand_name.' );
			}
			return array( 'ok' => true, 'proposal_scope' => 'reference', 'brand_id' => '' );
		}

		if ( ! $has_brand ) {
			return array( 'ok' => false, 'code' => 'missing_brand_id', 'field' => 'brand_id', 'message' => 'brand_id is required for brand-scope proposals.' );
		}

		$clean_bid = strtolower( trim( (string) $raw_brand ) );
		if ( in_array( $clean_bid, self::UNKNOWN_BRAND_TOKENS, true ) || ! preg_match( '/^[a-z0-9][a-z0-9_-]*$/D', $clean_bid ) ) {
			return array( 'ok' => false, 'code' => 'invalid_brand_id', 'field' => 'brand_id', 'message' => 'Brand-scope proposals require a known canonical brand_id.' );
		}

		return array( 'ok' => true, 'proposal_scope' => 'brand', 'brand_id' => $clean_bid );
	}

	private function extract_variant_and_top_metadata( array $payload, array $context ): array {
		if ( array_key_exists( 'variants', $payload ) ) {
			if ( ! is_array( $payload['variants'] ) ) {
				return array( 'ok' => false, 'code' => 'invalid_aggregation_variants', 'field' => 'variants', 'message' => 'Aggregation variants field must be an array.' );
			}
			if ( isset( $payload['variant_count'] ) && ( ! is_int( $payload['variant_count'] ) || $payload['variant_count'] !== count( $payload['variants'] ) ) ) {
				return array( 'ok' => false, 'code' => 'inconsistent_variant_count', 'field' => 'variant_count', 'message' => 'Aggregation variant_count does not match variants map count.' );
			}
			$target_ck = $context['compatibility_key'] ?? null;
			if ( ! is_string( $target_ck ) || '' === trim( $target_ck ) ) {
				return array( 'ok' => false, 'code' => 'missing_compatibility_key', 'field' => 'compatibility_key', 'message' => 'Target compatibility_key is required when validating from aggregation output.' );
			}
			$lookup_ck = trim( $target_ck );
			if ( ! array_key_exists( $lookup_ck, $payload['variants'] ) || ! is_array( $payload['variants'][ $lookup_ck ] ) ) {
				return array( 'ok' => false, 'code' => 'variant_group_not_found', 'field' => 'compatibility_key', 'message' => 'Requested compatibility_key does not exist in aggregation variants.' );
			}
			$variant = $payload['variants'][ $lookup_ck ];
			if ( ! isset( $variant['compatibility_key'] ) || ! is_string( $variant['compatibility_key'] ) || trim( $variant['compatibility_key'] ) !== $lookup_ck ) {
				return array( 'ok' => false, 'code' => 'compatibility_key_mismatch', 'field' => 'compatibility_key', 'message' => 'Variant record compatibility_key does not match its aggregation group key.' );
			}

			$top_reasons = array();
			if ( isset( $payload['review_reasons'] ) ) {
				if ( ! is_array( $payload['review_reasons'] ) ) {
					return array( 'ok' => false, 'code' => 'invalid_review_reasons', 'field' => 'review_reasons', 'message' => 'Top-level review_reasons must be an array.' );
				}
				foreach ( $payload['review_reasons'] as $r ) {
					if ( ! is_string( $r ) ) {
						return array( 'ok' => false, 'code' => 'invalid_review_reasons', 'field' => 'review_reasons', 'message' => 'Each top-level review reason must be a string.' );
					}
					$top_reasons[] = trim( $r );
				}
			}

			$top_audit = null;
			if ( isset( $payload['audit'] ) ) {
				if ( ! is_array( $payload['audit'] ) ) {
					return array( 'ok' => false, 'code' => 'invalid_aggregation_audit', 'field' => 'audit', 'message' => 'Aggregation audit block must be an array.' );
				}
				$top_audit = $payload['audit'];
			}

			return array(
				'ok'                       => true,
				'variant'                  => $variant,
				'ingredient_key'           => $payload['ingredient_key'] ?? null,
				'unit'                     => $payload['unit'] ?? null,
				'geographic_scope'         => $payload['geographic_scope'] ?? null,
				'has_geographic_scope_key' => array_key_exists( 'geographic_scope', $payload ),
				'top_review_reasons'       => $top_reasons,
				'top_audit'                => $top_audit,
			);
		}

		// Direct single-variant group record (e.g., $aggregation['variants'][$ck] + context metadata).
		$variant = isset( $payload['variant'] ) && is_array( $payload['variant'] ) ? $payload['variant'] : $payload;
		if ( isset( $payload['ingredient_key'], $variant['ingredient_key'] ) && $payload['ingredient_key'] !== $variant['ingredient_key'] ) {
			return array( 'ok' => false, 'code' => 'ingredient_mismatch', 'field' => 'ingredient_key', 'message' => 'Conflicting ingredient_key values in proposal input.' );
		}
		if ( isset( $payload['unit'], $variant['unit'] ) && $payload['unit'] !== $variant['unit'] ) {
			return array( 'ok' => false, 'code' => 'incompatible_unit', 'field' => 'unit', 'message' => 'Conflicting unit values in proposal input.' );
		}

		$has_geo = array_key_exists( 'geographic_scope', $payload ) || array_key_exists( 'geographic_scope', $variant );
		$raw_geo = array_key_exists( 'geographic_scope', $payload ) ? $payload['geographic_scope'] : ( $variant['geographic_scope'] ?? null );

		return array(
			'ok'                       => true,
			'variant'                  => $variant,
			'ingredient_key'           => $payload['ingredient_key'] ?? ( $variant['ingredient_key'] ?? ( $context['ingredient_key'] ?? null ) ),
			'unit'                     => $payload['unit'] ?? ( $variant['unit'] ?? ( $context['unit'] ?? null ) ),
			'geographic_scope'         => $raw_geo,
			'has_geographic_scope_key' => $has_geo,
			'top_review_reasons'       => array(),
			'top_audit'                => null,
		);
	}

	private function validate_ingredient_and_unit(
		$raw_ing_key,
		$raw_unit,
		int $max_ing_chars,
		int $max_unit_chars,
		array $context
	): array {
		if ( ! is_string( $raw_ing_key ) || '' === trim( $raw_ing_key ) ) {
			return array( 'ok' => false, 'code' => 'missing_ingredient_key', 'field' => 'ingredient_key', 'message' => 'ingredient_key is required.' );
		}
		$key = trim( $raw_ing_key );
		if ( strlen( $key ) > $max_ing_chars || ! preg_match( '/^[a-z0-9_]+$/D', $key ) ) {
			return array( 'ok' => false, 'code' => 'invalid_ingredient_key', 'field' => 'ingredient_key', 'message' => 'Malformed ingredient_key.' );
		}
		if ( isset( $context['ingredient_key'] ) ) {
			if ( ! is_string( $context['ingredient_key'] ) || trim( $context['ingredient_key'] ) !== $key ) {
				return array( 'ok' => false, 'code' => 'ingredient_mismatch', 'field' => 'ingredient_key', 'message' => 'Context ingredient_key does not match aggregation ingredient_key.' );
			}
		}

		$catalog = null;
		if ( array_key_exists( 'ingredients', $context ) && null !== $context['ingredients'] ) {
			if ( ! is_array( $context['ingredients'] ) ) {
				return array( 'ok' => false, 'code' => 'invalid_ingredients_catalog', 'field' => 'ingredients', 'message' => 'Context ingredients catalog must be an array.' );
			}
			$catalog = $context['ingredients'];
		} elseif ( function_exists( 'sp_ingredients' ) ) {
			$catalog = sp_ingredients();
		}

		$expected_unit = null;
		if ( is_array( $catalog ) ) {
			if ( ! isset( $catalog[ $key ] ) || ! is_array( $catalog[ $key ] ) ) {
				return array( 'ok' => false, 'code' => 'unknown_ingredient_key', 'field' => 'ingredient_key', 'message' => 'ingredient_key does not exist in Soodpaz catalog.' );
			}
			$cat_unit = $catalog[ $key ]['unit'] ?? '';
			if ( ! is_string( $cat_unit ) || '' === trim( $cat_unit ) || ! $this->is_clean_utf8( $cat_unit ) ) {
				return array( 'ok' => false, 'code' => 'invalid_catalog_unit', 'field' => 'unit', 'message' => 'Catalog ingredient has no valid purchase unit.' );
			}
			$expected_unit = trim( $cat_unit );
		}

		if ( ! is_string( $raw_unit ) || '' === trim( $raw_unit ) ) {
			return array( 'ok' => false, 'code' => 'missing_unit', 'field' => 'unit', 'message' => 'Purchase unit is required and cannot be invented.' );
		}
		if ( ! $this->is_clean_utf8( $raw_unit ) ) {
			return array( 'ok' => false, 'code' => 'invalid_unit', 'field' => 'unit', 'message' => 'unit must be a valid UTF-8 string.' );
		}
		$unit = trim( $raw_unit );
		if ( $this->utf8_length( $unit ) > $max_unit_chars ) {
			return array( 'ok' => false, 'code' => 'unit_too_long', 'field' => 'unit', 'message' => 'unit exceeds schema varchar limit.' );
		}
		if ( isset( $context['unit'] ) && ( ! is_string( $context['unit'] ) || trim( $context['unit'] ) !== $unit ) ) {
			return array( 'ok' => false, 'code' => 'incompatible_unit', 'field' => 'unit', 'message' => 'Context unit does not match aggregation unit.' );
		}
		if ( null !== $expected_unit && $unit !== $expected_unit ) {
			return array( 'ok' => false, 'code' => 'incompatible_unit', 'field' => 'unit', 'message' => 'Proposal unit does not match Soodpaz ingredient purchase unit.' );
		}

		return array( 'ok' => true, 'ingredient_key' => $key, 'unit' => $unit );
	}

	private function validate_geographic_scope(
		$raw_agg_scope,
		bool $has_agg_scope_key,
		array $context,
		int $max_chars
	): array {
		$agg_norm = null;
		if ( $has_agg_scope_key ) {
			$agg_norm = $this->normalize_scope_value( $raw_agg_scope, $max_chars );
			if ( null === $agg_norm ) {
				return array( 'ok' => false, 'code' => 'invalid_geographic_scope', 'message' => 'Aggregation geographic_scope is invalid.' );
			}
		}

		$ctx_norm = null;
		$has_ctx  = array_key_exists( 'geographic_scope', $context ) || array_key_exists( 'expected_city', $context );
		if ( array_key_exists( 'geographic_scope', $context ) ) {
			$ctx_norm = $this->normalize_scope_value( $context['geographic_scope'], $max_chars );
			if ( null === $ctx_norm ) {
				return array( 'ok' => false, 'code' => 'invalid_geographic_scope', 'message' => 'Context geographic_scope is invalid.' );
			}
		}
		if ( array_key_exists( 'expected_city', $context ) && null !== $context['expected_city'] && '' !== $context['expected_city'] ) {
			$exp_norm = $this->normalize_scope_value( $context['expected_city'], $max_chars );
			if ( null === $exp_norm || 'unspecified' === $exp_norm ) {
				return array( 'ok' => false, 'code' => 'invalid_geographic_scope', 'message' => 'Context expected_city is invalid.' );
			}
			if ( null !== $ctx_norm && $ctx_norm !== $exp_norm ) {
				return array( 'ok' => false, 'code' => 'geographic_scope_conflict', 'message' => 'Context geographic_scope conflicts with expected_city.' );
			}
			$ctx_norm = $exp_norm;
		}

		if ( null !== $agg_norm && null !== $ctx_norm && $agg_norm !== $ctx_norm ) {
			return array(
				'ok'      => false,
				'code'    => 'geographic_scope_conflict',
				'message' => 'Aggregation geographic_scope does not match run/context geographic_scope; refusing to mix scopes.',
			);
		}

		if ( ! $has_agg_scope_key && ! $has_ctx ) {
			return array( 'ok' => false, 'code' => 'missing_geographic_scope', 'message' => 'geographic_scope must be explicitly provided (null or city) without guessing.' );
		}

		$resolved = $agg_norm ?? $ctx_norm ?? 'unspecified';
		return array( 'ok' => true, 'geographic_scope' => $resolved );
	}

	private function normalize_scope_value( $raw, int $max_chars ): ?string {
		if ( null === $raw ) {
			return 'unspecified';
		}
		if ( ! is_string( $raw ) ) {
			return null;
		}
		$trimmed = trim( $raw );
		if ( '' === $trimmed ) {
			return null;
		}
		if ( 'unspecified' === strtolower( $trimmed ) ) {
			return 'unspecified';
		}
		if ( in_array( strtolower( $trimmed ), array( 'unknown', 'mixed', 'conflict' ), true ) ) {
			return null;
		}

		if ( function_exists( 'sp_vagg_canonicalize_city' ) ) {
			$canon = sp_vagg_canonicalize_city( $trimmed );
		} elseif ( function_exists( 'sp_snapp_canonicalize_city' ) ) {
			$canon = sp_snapp_canonicalize_city( $trimmed );
		} else {
			$cities = array(
				'تهران'   => 'tehran',
				'کرج'     => 'karaj',
				'اصفهان'  => 'isfahan',
				'مشهد'    => 'mashhad',
				'شیراز'   => 'shiraz',
				'تبریز'   => 'tabriz',
				'قم'      => 'qom',
				'اهواز'   => 'ahvaz',
				'رشت'     => 'rasht',
				'یزد'     => 'yazd',
				'کرمان'   => 'kerman',
				'همدان'   => 'hamedan',
				'ساری'    => 'sari',
			);
			$canon = $cities[ $trimmed ] ?? strtolower( $trimmed );
		}

		if ( ! is_string( $canon ) || strlen( $canon ) > $max_chars || ! preg_match( '/^[a-z0-9][a-z0-9_-]{1,47}$/D', $canon ) ) {
			return null;
		}
		return $canon;
	}

	private function validate_variant_identity( array $variant, array $context, array $cols ): array {
		$errors      = array();
		$max_vid_len = $cols['variant_id']['max_chars'] ?? 96;
		$max_vfa_len = $cols['variant_name_fa']['max_chars'] ?? 191;
		$max_ck_b    = $cols['compatibility_key']['max_bytes'] ?? self::MAX_TEXT_COLUMN_BYTES;

		$raw_vid = $variant['variant_id'] ?? null;
		if ( ! is_string( $raw_vid ) || '' === trim( $raw_vid ) ) {
			$this->add_error( $errors, 'missing_variant_id', 'variant_id', 'variant_id is required.' );
			$variant_id = '';
		} else {
			$variant_id = trim( $raw_vid );
			if (
				strlen( $variant_id ) > $max_vid_len
				|| ! preg_match( '/^[a-z0-9][a-z0-9_-]*$/D', $variant_id )
				|| in_array( $variant_id, array( 'invalid_ingredient', 'unknown_ingredient' ), true )
				|| str_ends_with( $variant_id, '_contradictory' )
				|| str_ends_with( $variant_id, '_empty_title' )
			) {
				$this->add_error( $errors, 'invalid_variant_id', 'variant_id', 'variant_id is malformed or represents an excluded/invalid classification.' );
			}
		}

		if ( isset( $context['variant_id'] ) && ( ! is_string( $context['variant_id'] ) || trim( $context['variant_id'] ) !== $variant_id ) ) {
			$this->add_error( $errors, 'variant_id_mismatch', 'variant_id', 'Context variant_id conflicts with variant group variant_id.' );
		}

		$raw_ck = $variant['compatibility_key'] ?? null;
		if ( ! is_string( $raw_ck ) || '' === trim( $raw_ck ) ) {
			$this->add_error( $errors, 'missing_compatibility_key', 'compatibility_key', 'compatibility_key is required.' );
			$compatibility_key = '';
		} else {
			$compatibility_key = trim( $raw_ck );
			if ( ! $this->is_clean_utf8( $compatibility_key ) || $this->contains_internal_leak( $compatibility_key ) ) {
				$this->add_error( $errors, 'invalid_compatibility_key', 'compatibility_key', 'compatibility_key contains invalid characters or internal store metadata.' );
			} elseif ( strlen( $compatibility_key ) > $max_ck_b ) {
				$this->add_error( $errors, 'compatibility_key_too_long', 'compatibility_key', 'compatibility_key exceeds schema byte limit; truncation is prohibited.' );
			} elseif ( '' !== $variant_id && explode( '|', $compatibility_key, 2 )[0] !== $variant_id ) {
				$this->add_error( $errors, 'inconsistent_compatibility_key', 'compatibility_key', 'compatibility_key leading segment must match variant_id.' );
			}
		}

		if ( isset( $context['compatibility_key'] ) && ( ! is_string( $context['compatibility_key'] ) || trim( $context['compatibility_key'] ) !== $compatibility_key ) ) {
			$this->add_error( $errors, 'compatibility_key_mismatch', 'compatibility_key', 'Context compatibility_key does not match variant compatibility_key.' );
		}

		$raw_vfa = $variant['variant_name_fa'] ?? null;
		if ( ! is_string( $raw_vfa ) || '' === trim( $raw_vfa ) ) {
			$this->add_error( $errors, 'missing_variant_name_fa', 'variant_name_fa', 'variant_name_fa is required.' );
			$variant_name_fa = '';
		} else {
			$variant_name_fa = trim( (string) preg_replace( '/\s+/u', ' ', $raw_vfa ) );
			if ( ! $this->is_clean_utf8( $variant_name_fa ) || $this->contains_internal_leak( $variant_name_fa ) ) {
				$this->add_error( $errors, 'invalid_variant_name_fa', 'variant_name_fa', 'variant_name_fa contains invalid UTF-8, control characters, or internal store references.' );
			} elseif ( $this->utf8_length( $variant_name_fa ) > $max_vfa_len ) {
				$this->add_error( $errors, 'variant_name_fa_too_long', 'variant_name_fa', 'variant_name_fa exceeds schema varchar(191) limit.' );
			}
		}

		if ( ! empty( $errors ) ) {
			return array( 'ok' => false, 'errors' => $errors );
		}

		$compatibility_hash = sp_price_compatibility_hash( $compatibility_key );
		if ( ! is_string( $compatibility_hash ) || ! preg_match( '/^[0-9a-f]{64}$/D', $compatibility_hash ) ) {
			$this->add_error( $errors, 'invalid_compatibility_hash', 'compatibility_hash', 'Failed to compute valid 64-character compatibility_hash.' );
			return array( 'ok' => false, 'errors' => $errors );
		}

		return array(
			'ok'                 => true,
			'variant_id'         => $variant_id,
			'compatibility_key'  => $compatibility_key,
			'compatibility_hash' => $compatibility_hash,
			'variant_name_fa'    => $variant_name_fa,
		);
	}

	private function validate_attributes_json( $raw_attrs, int $max_bytes ): array {
		if ( null === $raw_attrs || array() === $raw_attrs ) {
			return array( 'ok' => true, 'json' => null );
		}
		if ( ! is_array( $raw_attrs ) ) {
			return array( 'ok' => false, 'code' => 'invalid_variant_attributes', 'message' => 'Variant attributes must be an associative array or null.' );
		}
		if ( array_is_list( $raw_attrs ) ) {
			return array( 'ok' => false, 'code' => 'invalid_variant_attributes', 'message' => 'Variant attributes must be a key-value map, not a sequential list.' );
		}
		if ( ! $this->inspect_clean_attributes( $raw_attrs, 0 ) ) {
			return array( 'ok' => false, 'code' => 'forbidden_internal_data_in_attributes', 'message' => 'Variant attributes contain invalid UTF-8, excessive nesting, or internal store/URL metadata.' );
		}

		$sorted = $raw_attrs;
		ksort( $sorted, SORT_STRING );

		return $this->encode_bounded_json( $sorted, $max_bytes, 'invalid_attributes_json', 'attributes_json_too_large' );
	}

	private function inspect_clean_attributes( array $node, int $depth ): bool {
		if ( $depth > 5 ) {
			return false;
		}
		foreach ( $node as $k => $v ) {
			if ( is_string( $k ) ) {
				$lk = strtolower( trim( $k ) );
				if ( '' === $lk || ! $this->is_clean_utf8( $k ) || in_array( $lk, self::FORBIDDEN_ATTRIBUTE_KEYS, true ) ) {
					return false;
				}
			}
			if ( is_string( $v ) ) {
				if ( ! $this->is_clean_utf8( $v ) || $this->contains_internal_leak( $v ) ) {
					return false;
				}
			} elseif ( is_float( $v ) ) {
				if ( ! is_finite( $v ) ) {
					return false;
				}
			} elseif ( is_array( $v ) ) {
				if ( ! $this->inspect_clean_attributes( $v, $depth + 1 ) ) {
					return false;
				}
			} elseif ( null !== $v && ! is_int( $v ) && ! is_bool( $v ) ) {
				return false;
			}
		}
		return true;
	}

	private function validate_created_at( array $payload, array $context ): array {
		$candidates = array();
		foreach ( array( 'created_at_utc', 'created_at' ) as $k ) {
			if ( array_key_exists( $k, $context ) && null !== $context[ $k ] && '' !== $context[ $k ] ) {
				$candidates[ 'context.' . $k ] = $context[ $k ];
			}
			if ( array_key_exists( $k, $payload ) && null !== $payload[ $k ] && '' !== $payload[ $k ] ) {
				$candidates[ 'payload.' . $k ] = $payload[ $k ];
			}
		}
		if ( empty( $candidates ) && array_key_exists( 'now', $context ) && null !== $context['now'] && '' !== $context['now'] ) {
			$candidates['context.now'] = $context['now'];
		}

		if ( empty( $candidates ) ) {
			return array(
				'ok'      => false,
				'code'    => 'missing_created_at_utc',
				'message' => 'created_at_utc (or context created_at / now) is required and will not be invented.',
			);
		}

		$normalized = array();
		foreach ( $candidates as $raw_ts ) {
			$utc = $this->normalize_explicit_timestamp( $raw_ts );
			if ( null === $utc ) {
				return array( 'ok' => false, 'code' => 'invalid_created_at_utc', 'message' => 'created_at_utc could not be normalized to a valid UTC datetime.' );
			}
			$normalized[ $utc ] = true;
		}

		if ( count( $normalized ) > 1 ) {
			return array( 'ok' => false, 'code' => 'conflicting_created_at_utc', 'message' => 'Conflicting created_at timestamps supplied.' );
		}

		return array( 'ok' => true, 'created_at_utc' => (string) array_key_first( $normalized ) );
	}

	private function validate_variant_brands(
		array $variant,
		string $ingredient_key,
		string $unit,
		string $geographic_scope,
		array $cols
	): array {
		$errors        = array();
		$max_bid_len   = $cols['brand_id']['max_chars'] ?? 64;
		$max_bname_len = $cols['brand_name']['max_chars'] ?? 120;

		if ( ! isset( $variant['brands'] ) || ! is_array( $variant['brands'] ) || empty( $variant['brands'] ) ) {
			$this->add_error( $errors, 'missing_brand_aggregates', 'brands', 'Variant proposal requires at least one validated brand aggregate.' );
			return array( 'ok' => false, 'errors' => $errors );
		}

		$validated_brands = array();
		$total_samples    = 0;
		$global_sources   = array();
		$all_min_floats   = array();
		$all_max_floats   = array();
		$all_min_decs     = array();
		$all_max_decs     = array();
		$group_oldest_utc = null;
		$group_latest_utc = null;

		foreach ( $variant['brands'] as $map_bid => $brand ) {
			if ( ! is_string( $map_bid ) || ! is_array( $brand ) ) {
				$this->add_error( $errors, 'invalid_brand_record', 'brands', 'Each entry in variant brands must be an associative array keyed by brand_id.' );
				continue;
			}
			$bid = trim( $map_bid );
			if (
				'' === $bid
				|| strlen( $bid ) > $max_bid_len
				|| in_array( strtolower( $bid ), self::UNKNOWN_BRAND_TOKENS, true )
				|| ! preg_match( '/^[a-z0-9][a-z0-9_-]*$/D', $bid )
			) {
				$this->add_error( $errors, 'invalid_brand_id', 'brand_id', 'Unknown or malformed brand_id cannot enter price proposals: ' . $bid );
				continue;
			}
			if ( ! isset( $brand['brand_id'] ) || ! is_string( $brand['brand_id'] ) || trim( $brand['brand_id'] ) !== $bid ) {
				$this->add_error( $errors, 'brand_id_mismatch', 'brand_id', 'Brand entry key does not match inner brand_id for: ' . $bid );
				continue;
			}

			$raw_bname = $brand['brand_name'] ?? null;
			if ( ! is_string( $raw_bname ) || '' === trim( $raw_bname ) ) {
				$this->add_error( $errors, 'missing_brand_name', 'brand_name', 'brand_name is required and cannot be invented for: ' . $bid );
				continue;
			}
			$bname = trim( (string) preg_replace( '/\s+/u', ' ', $raw_bname ) );
			if (
				in_array( strtolower( $bname ), self::UNKNOWN_BRAND_TOKENS, true )
				|| ! $this->is_clean_utf8( $bname )
				|| $this->utf8_length( $bname ) > $max_bname_len
				|| $this->contains_internal_leak( $bname )
			) {
				$this->add_error( $errors, 'invalid_brand_name', 'brand_name', 'Invalid or unsafe brand_name for: ' . $bid );
				continue;
			}

			$b_sample_count = $this->parse_bounded_uint( $brand['sample_count'] ?? null, 1, self::MAX_UINT32 );
			$b_source_count = $this->parse_bounded_uint( $brand['source_count'] ?? null, 1, self::MAX_UINT16 );
			if ( null === $b_sample_count || null === $b_source_count || $b_source_count > $b_sample_count ) {
				$this->add_error( $errors, 'invalid_brand_counts', 'sample_count', 'Brand sample_count and source_count must be positive integers with source_count <= sample_count.' );
				continue;
			}

			if ( ! isset( $brand['source_prices'] ) || ! is_array( $brand['source_prices'] ) || count( $brand['source_prices'] ) !== $b_source_count ) {
				$this->add_error( $errors, 'inconsistent_brand_sources', 'source_count', 'Brand source_prices must exist and match source_count.' );
				continue;
			}

			$norm_source_prices = array();
			foreach ( $brand['source_prices'] as $src_slug => $src_price ) {
				if ( ! is_string( $src_slug ) || ! $this->is_allowed_retail_source( $src_slug ) ) {
					$this->add_error( $errors, 'prohibited_or_invalid_source', 'source_prices', 'Brand source_prices contains an invalid or prohibited retail source.' );
					continue 2;
				}
				$sp_dec = $this->format_positive_decimal( $src_price, 18, 6 );
				if ( null === $sp_dec ) {
					$this->add_error( $errors, 'invalid_source_price', 'source_prices', 'Brand source_prices contains an invalid monetary value.' );
					continue 2;
				}
				$clean_src                        = strtolower( trim( $src_slug ) );
				$norm_source_prices[ $clean_src ] = $sp_dec;
				$global_sources[ $clean_src ]     = true;
			}

			$b_prop_dec = $this->format_positive_decimal(
				$brand['price'] ?? null,
				(int) ( $cols['proposed_price']['precision'] ?? 16 ),
				(int) ( $cols['proposed_price']['scale'] ?? 2 )
			);
			if ( null === $b_prop_dec ) {
				$this->add_error( $errors, 'invalid_brand_price', 'proposed_price', 'Brand proposed price is missing, non-positive, or exceeds DECIMAL(16,2).' );
				continue;
			}

			$samples_check = $this->analyze_brand_samples(
				$brand,
				$bid,
				$bname,
				$ingredient_key,
				$unit,
				$geographic_scope,
				$b_sample_count,
				$norm_source_prices,
				$cols
			);
			if ( ! $samples_check['ok'] ) {
				$this->add_error( $errors, $samples_check['code'], $samples_check['field'], $samples_check['message'] );
				continue;
			}

			// Verify proposed_price matches rounded exact_price within half-Toman rounding boundary.
			if ( abs( (float) $b_prop_dec - (float) $samples_check['exact_price_dec'] ) > 0.500005 ) {
				$this->add_error( $errors, 'inconsistent_brand_exact_price', 'exact_price', 'Brand price is inconsistent with exact median unit price for: ' . $bid );
				continue;
			}

			$total_samples   += $b_sample_count;
			$all_min_floats[] = $samples_check['min_float'];
			$all_max_floats[] = $samples_check['max_float'];
			$all_min_decs[]   = $samples_check['min_price_dec'];
			$all_max_decs[]   = $samples_check['max_price_dec'];

			if ( null === $group_oldest_utc || strcmp( $samples_check['oldest_utc'], $group_oldest_utc ) < 0 ) {
				$group_oldest_utc = $samples_check['oldest_utc'];
			}
			if ( null === $group_latest_utc || strcmp( $samples_check['latest_utc'], $group_latest_utc ) > 0 ) {
				$group_latest_utc = $samples_check['latest_utc'];
			}

			$validated_brands[ $bid ] = array(
				'raw'            => $brand,
				'brand_id'       => $bid,
				'brand_name'     => $bname,
				'proposed_price' => $b_prop_dec,
				'exact_float'    => $samples_check['exact_float'],
				'exact_price'    => $samples_check['exact_price_dec'],
				'min_price'      => $samples_check['min_price_dec'],
				'max_price'      => $samples_check['max_price_dec'],
				'sample_count'   => $b_sample_count,
				'source_count'   => $b_source_count,
				'source_prices'  => $norm_source_prices,
				'sample_digests' => $samples_check['sample_digests'],
				'oldest_utc'     => $samples_check['oldest_utc'],
				'latest_utc'     => $samples_check['latest_utc'],
			);
		}

		if ( ! empty( $errors ) ) {
			return array( 'ok' => false, 'errors' => $errors );
		}

		// Validate recommended_brand_ids on the variant group (0..3 unique valid brand IDs).
		$recommended_ranks = array();
		$recommended_list  = array();
		if ( array_key_exists( 'recommended_brand_ids', $variant ) && null !== $variant['recommended_brand_ids'] ) {
			if ( ! is_array( $variant['recommended_brand_ids'] ) || count( $variant['recommended_brand_ids'] ) > self::MAX_RECOMMENDED_RANK ) {
				$this->add_error( $errors, 'invalid_recommended_brands', 'recommended_rank', 'recommended_brand_ids must be an array of at most 3 brand IDs.' );
				return array( 'ok' => false, 'errors' => $errors );
			}
			$rank = 1;
			foreach ( $variant['recommended_brand_ids'] as $rec_bid ) {
				if ( ! is_string( $rec_bid ) || ! isset( $validated_brands[ $rec_bid ] ) || isset( $recommended_ranks[ $rec_bid ] ) ) {
					$this->add_error( $errors, 'invalid_recommended_brands', 'recommended_rank', 'recommended_brand_ids contains an unknown or duplicate brand_id.' );
					return array( 'ok' => false, 'errors' => $errors );
				}
				$recommended_ranks[ $rec_bid ] = $rank++;
				$recommended_list[]            = $rec_bid;
			}
		}

		// Compute Stage-3 exact median across validated brands sorted deterministically by brand_id.
		ksort( $validated_brands, SORT_STRING );
		$brand_exact_floats = array();
		foreach ( $validated_brands as $vb ) {
			$brand_exact_floats[] = $vb['exact_float'];
		}
		$stage3_exact_float = $this->compute_median_float( $brand_exact_floats );

		$group_min_dec = $this->pick_extreme_decimal( $all_min_decs, false );
		$group_max_dec = $this->pick_extreme_decimal( $all_max_decs, true );

		return array(
			'ok'                 => true,
			'brands'             => $validated_brands,
			'total_samples'      => $total_samples,
			'distinct_sources'   => array_keys( $global_sources ),
			'recommended_ranks'  => $recommended_ranks,
			'recommended_list'   => $recommended_list,
			'stage3_exact_float' => $stage3_exact_float,
			'group_min_dec'      => $group_min_dec,
			'group_max_dec'      => $group_max_dec,
			'group_oldest_utc'   => $group_oldest_utc,
			'group_latest_utc'   => $group_latest_utc,
		);
	}

	private function analyze_brand_samples(
		array $brand,
		string $brand_id,
		string $brand_name,
		string $ingredient_key,
		string $unit,
		string $geographic_scope,
		int $expected_samples,
		array $norm_source_prices,
		array $cols
	): array {
		$exact_prec = (int) ( $cols['exact_price']['precision'] ?? 18 );
		$exact_scl  = (int) ( $cols['exact_price']['scale'] ?? 6 );
		$min_prec   = (int) ( $cols['min_price']['precision'] ?? 18 );
		$min_scl    = (int) ( $cols['min_price']['scale'] ?? 6 );
		$max_prec   = (int) ( $cols['max_price']['precision'] ?? 18 );
		$max_scl    = (int) ( $cols['max_price']['scale'] ?? 6 );

		$explicit_latest_utc = null;
		if ( isset( $brand['latest_observation'] ) && null !== $brand['latest_observation'] && '' !== $brand['latest_observation'] ) {
			$explicit_latest_utc = $this->normalize_explicit_timestamp( $brand['latest_observation'] );
			if ( null === $explicit_latest_utc ) {
				return array( 'ok' => false, 'code' => 'invalid_observation_timestamp', 'field' => 'latest_observed_at_utc', 'message' => 'Brand latest_observation timestamp is invalid.' );
			}
		}

		$explicit_oldest_utc = null;
		if ( isset( $brand['oldest_observation'] ) && null !== $brand['oldest_observation'] && '' !== $brand['oldest_observation'] ) {
			$explicit_oldest_utc = $this->normalize_explicit_timestamp( $brand['oldest_observation'] );
			if ( null === $explicit_oldest_utc ) {
				return array( 'ok' => false, 'code' => 'invalid_observation_timestamp', 'field' => 'oldest_observed_at_utc', 'message' => 'Brand oldest_observation timestamp is invalid.' );
			}
		}

		if ( array_key_exists( 'samples', $brand ) ) {
			if ( ! is_array( $brand['samples'] ) || count( $brand['samples'] ) !== $expected_samples ) {
				return array( 'ok' => false, 'code' => 'inconsistent_brand_sample_count', 'field' => 'sample_count', 'message' => 'Brand samples array count does not match sample_count.' );
			}

			$by_source      = array();
			$sample_floats  = array();
			$sample_decs    = array();
			$sample_digests = array();
			$oldest_utc     = null;
			$latest_utc     = null;

			foreach ( $brand['samples'] as $sample ) {
				if ( ! is_array( $sample ) ) {
					return array( 'ok' => false, 'code' => 'invalid_brand_sample', 'field' => 'samples', 'message' => 'Each brand sample must be an array.' );
				}
				$s_src = isset( $sample['source'] ) && is_string( $sample['source'] ) ? strtolower( trim( $sample['source'] ) ) : '';
				if ( '' === $s_src || ! $this->is_allowed_retail_source( $s_src ) || ! isset( $norm_source_prices[ $s_src ] ) ) {
					return array( 'ok' => false, 'code' => 'inconsistent_sample_source', 'field' => 'samples', 'message' => 'Sample source is invalid or missing from brand source_prices.' );
				}
				if ( isset( $sample['brand_id'] ) && ( ! is_string( $sample['brand_id'] ) || trim( $sample['brand_id'] ) !== $brand_id ) ) {
					return array( 'ok' => false, 'code' => 'mixed_brands_in_samples', 'field' => 'brand_id', 'message' => 'Brand samples contain mixed brand_id records.' );
				}
				if ( isset( $sample['brand_name'] ) && ( ! is_string( $sample['brand_name'] ) || trim( (string) preg_replace( '/\s+/u', ' ', $sample['brand_name'] ) ) !== $brand_name ) ) {
					return array( 'ok' => false, 'code' => 'mixed_brands_in_samples', 'field' => 'brand_name', 'message' => 'Brand samples contain conflicting brand_name values.' );
				}
				if ( isset( $sample['ingredient_key'] ) && ( ! is_string( $sample['ingredient_key'] ) || trim( $sample['ingredient_key'] ) !== $ingredient_key ) ) {
					return array( 'ok' => false, 'code' => 'mixed_ingredients_in_samples', 'field' => 'ingredient_key', 'message' => 'Brand samples contain mixed ingredient_key records.' );
				}
				if ( isset( $sample['unit'] ) && ( ! is_string( $sample['unit'] ) || trim( $sample['unit'] ) !== $unit ) ) {
					return array( 'ok' => false, 'code' => 'incompatible_sample_unit', 'field' => 'unit', 'message' => 'Sample unit conflicts with proposal unit.' );
				}
				if ( ! $this->sample_matches_geographic_scope( $sample, $geographic_scope ) ) {
					return array( 'ok' => false, 'code' => 'geographic_scope_conflict', 'field' => 'geographic_scope', 'message' => 'Sample location conflicts with proposal geographic_scope.' );
				}

				$raw_exact = $sample['exact_unit_price'] ?? ( $sample['unit_price'] ?? null );
				$s_dec     = $this->format_positive_decimal( $raw_exact, $exact_prec, $exact_scl );
				if ( null === $s_dec ) {
					return array( 'ok' => false, 'code' => 'invalid_sample_unit_price', 'field' => 'exact_price', 'message' => 'Sample unit price is missing, non-positive, or exceeds DECIMAL(18,6).' );
				}
				$s_float = is_float( $raw_exact ) || is_int( $raw_exact ) ? (float) $raw_exact : (float) $s_dec;

				$s_utc = $this->normalize_explicit_timestamp( $sample['observed_at'] ?? null );
				if ( null === $s_utc ) {
					return array( 'ok' => false, 'code' => 'invalid_sample_timestamp', 'field' => 'oldest_observed_at_utc', 'message' => 'Sample observed_at timestamp is missing or invalid.' );
				}

				$by_source[ $s_src ][] = $s_float;
				$sample_floats[]       = $s_float;
				$sample_decs[]         = $s_dec;

				if ( null === $oldest_utc || strcmp( $s_utc, $oldest_utc ) < 0 ) {
					$oldest_utc = $s_utc;
				}
				if ( null === $latest_utc || strcmp( $s_utc, $latest_utc ) > 0 ) {
					$latest_utc = $s_utc;
				}

				$sample_digests[] = array(
					'source'           => $s_src,
					'product_id'       => isset( $sample['product_id'] ) && ( is_string( $sample['product_id'] ) || is_int( $sample['product_id'] ) ) ? trim( (string) $sample['product_id'] ) : '',
					'exact_unit_price' => $s_dec,
					'observed_at_utc'  => $s_utc,
				);
			}

			if ( count( $by_source ) !== count( $norm_source_prices ) ) {
				return array( 'ok' => false, 'code' => 'inconsistent_brand_sources', 'field' => 'source_count', 'message' => 'Distinct sample sources do not match brand source_prices.' );
			}

			$source_medians = array();
			foreach ( $by_source as $s_slug => $vals ) {
				$s_med = $this->compute_median_float( $vals );
				if ( abs( (float) $norm_source_prices[ $s_slug ] - $s_med ) > 0.500005 ) {
					return array( 'ok' => false, 'code' => 'inconsistent_source_median', 'field' => 'source_prices', 'message' => 'Brand source_prices entry disagrees with sample median for source: ' . $s_slug );
				}
				$source_medians[] = $s_med;
			}

			$exact_float     = $this->compute_median_float( $source_medians );
			$exact_price_dec = $this->format_positive_decimal( $exact_float, $exact_prec, $exact_scl );
			$min_price_dec   = $this->pick_extreme_decimal( $sample_decs, false );
			$max_price_dec   = $this->pick_extreme_decimal( $sample_decs, true );

			if ( null === $exact_price_dec || null === $min_price_dec || null === $max_price_dec ) {
				return array( 'ok' => false, 'code' => 'decimal_out_of_range', 'field' => 'exact_price', 'message' => 'Computed brand exact/min/max prices exceed DECIMAL(18,6).' );
			}

			if ( isset( $brand['exact_price'] ) && null !== $brand['exact_price'] ) {
				$exp_ex = $this->format_positive_decimal( $brand['exact_price'], $exact_prec, $exact_scl );
				if ( null === $exp_ex || abs( (float) $exp_ex - (float) $exact_price_dec ) > 0.000005 ) {
					return array( 'ok' => false, 'code' => 'inconsistent_brand_exact_price', 'field' => 'exact_price', 'message' => 'Supplied brand exact_price disagrees with sample medians.' );
				}
				$exact_price_dec = $exp_ex;
			}

			if ( isset( $brand['min_price'] ) && null !== $brand['min_price'] ) {
				$exp_min = $this->format_positive_decimal( $brand['min_price'], $min_prec, $min_scl );
				if ( null === $exp_min || abs( (float) $exp_min - (float) $min_price_dec ) > 0.500005 ) {
					return array( 'ok' => false, 'code' => 'inconsistent_min_price', 'field' => 'min_price', 'message' => 'Brand min_price disagrees with sample minimum.' );
				}
			}
			if ( isset( $brand['max_price'] ) && null !== $brand['max_price'] ) {
				$exp_max = $this->format_positive_decimal( $brand['max_price'], $max_prec, $max_scl );
				if ( null === $exp_max || abs( (float) $exp_max - (float) $max_price_dec ) > 0.500005 ) {
					return array( 'ok' => false, 'code' => 'inconsistent_max_price', 'field' => 'max_price', 'message' => 'Brand max_price disagrees with sample maximum.' );
				}
			}

			if ( null !== $explicit_latest_utc && $explicit_latest_utc !== $latest_utc ) {
				return array( 'ok' => false, 'code' => 'inconsistent_observation_timestamps', 'field' => 'latest_observed_at_utc', 'message' => 'Brand latest_observation disagrees with sample timestamps.' );
			}
			if ( null !== $explicit_oldest_utc && $explicit_oldest_utc !== $oldest_utc ) {
				return array( 'ok' => false, 'code' => 'inconsistent_observation_timestamps', 'field' => 'oldest_observed_at_utc', 'message' => 'Brand oldest_observation disagrees with sample timestamps.' );
			}

			return array(
				'ok'              => true,
				'exact_float'     => $exact_float,
				'exact_price_dec' => $exact_price_dec,
				'min_float'       => min( $sample_floats ),
				'max_float'       => max( $sample_floats ),
				'min_price_dec'   => $min_price_dec,
				'max_price_dec'   => $max_price_dec,
				'oldest_utc'      => (string) $oldest_utc,
				'latest_utc'      => (string) $latest_utc,
				'sample_digests'  => $sample_digests,
			);
		}

		// When `samples` array is omitted in a compact fixture, require explicit exact_price and timestamps without inventing them.
		if ( ! isset( $brand['exact_price'] ) || null === $brand['exact_price'] ) {
			return array( 'ok' => false, 'code' => 'missing_exact_price', 'field' => 'exact_price', 'message' => 'Brand exact_price (or surviving samples) is required and will not be invented.' );
		}
		$exact_price_dec = $this->format_positive_decimal( $brand['exact_price'], $exact_prec, $exact_scl );
		if ( null === $exact_price_dec ) {
			return array( 'ok' => false, 'code' => 'invalid_exact_price', 'field' => 'exact_price', 'message' => 'Brand exact_price is invalid or exceeds DECIMAL(18,6).' );
		}

		$min_price_dec = isset( $brand['min_price'] ) && null !== $brand['min_price']
			? $this->format_positive_decimal( $brand['min_price'], $min_prec, $min_scl )
			: null;
		$max_price_dec = isset( $brand['max_price'] ) && null !== $brand['max_price']
			? $this->format_positive_decimal( $brand['max_price'], $max_prec, $max_scl )
			: null;

		if ( ( isset( $brand['min_price'] ) && null !== $brand['min_price'] && null === $min_price_dec )
			|| ( isset( $brand['max_price'] ) && null !== $brand['max_price'] && null === $max_price_dec ) ) {
			return array( 'ok' => false, 'code' => 'invalid_price_bounds', 'field' => 'min_price', 'message' => 'Brand min_price or max_price is invalid.' );
		}

		if ( null === $explicit_latest_utc ) {
			return array( 'ok' => false, 'code' => 'missing_observation_timestamps', 'field' => 'latest_observed_at_utc', 'message' => 'Brand observation timestamps are required and cannot be invented.' );
		}
		$oldest_utc = $explicit_oldest_utc ?? ( 1 === $expected_samples ? $explicit_latest_utc : null );
		if ( null === $oldest_utc ) {
			return array( 'ok' => false, 'code' => 'missing_observation_timestamps', 'field' => 'oldest_observed_at_utc', 'message' => 'Brand oldest_observation (or samples) is required when sample_count > 1.' );
		}
		if ( strcmp( $oldest_utc, $explicit_latest_utc ) > 0 ) {
			return array( 'ok' => false, 'code' => 'invalid_observation_timestamp_order', 'field' => 'oldest_observed_at_utc', 'message' => 'Brand oldest_observation cannot be after latest_observation.' );
		}

		return array(
			'ok'              => true,
			'exact_float'     => (float) $exact_price_dec,
			'exact_price_dec' => $exact_price_dec,
			'min_float'       => null !== $min_price_dec ? (float) $min_price_dec : (float) $exact_price_dec,
			'max_float'       => null !== $max_price_dec ? (float) $max_price_dec : (float) $exact_price_dec,
			'min_price_dec'   => $min_price_dec,
			'max_price_dec'   => $max_price_dec,
			'oldest_utc'      => $oldest_utc,
			'latest_utc'      => $explicit_latest_utc,
			'sample_digests'  => array(),
		);
	}

	private function extract_reference_proposal_metrics(
		array $variant,
		array $brands_res,
		string $compatibility_key,
		string $created_at_utc,
		array $cols,
		array $context,
		?array $top_audit,
		array &$warnings
	): array {
		$errors = array();

		$raw_ref = $variant['reference_price'] ?? ( $variant['proposed_price'] ?? null );
		if ( null === $raw_ref || '' === $raw_ref ) {
			$this->add_error( $errors, 'missing_reference_price', 'proposed_price', 'Variant group has no valid reference_price to propose.' );
			return array( 'ok' => false, 'errors' => $errors );
		}

		$proposed_dec = $this->format_positive_decimal(
			$raw_ref,
			(int) ( $cols['proposed_price']['precision'] ?? 16 ),
			(int) ( $cols['proposed_price']['scale'] ?? 2 )
		);
		if ( null === $proposed_dec ) {
			$this->add_error( $errors, 'invalid_proposed_price', 'proposed_price', 'Variant reference_price is invalid or exceeds DECIMAL(16,2).' );
			return array( 'ok' => false, 'errors' => $errors );
		}

		$exact_prec = (int) ( $cols['exact_price']['precision'] ?? 18 );
		$exact_scl  = (int) ( $cols['exact_price']['scale'] ?? 6 );
		$exact_dec  = $this->format_positive_decimal( $brands_res['stage3_exact_float'], $exact_prec, $exact_scl );
		if ( null === $exact_dec ) {
			$this->add_error( $errors, 'invalid_exact_price', 'exact_price', 'Computed Stage-3 exact reference price exceeds DECIMAL(18,6).' );
			return array( 'ok' => false, 'errors' => $errors );
		}

		$explicit_exact = $variant['exact_price'] ?? ( $variant['exact_reference_price'] ?? null );
		if ( null !== $explicit_exact && '' !== $explicit_exact ) {
			$exp_ex_dec = $this->format_positive_decimal( $explicit_exact, $exact_prec, $exact_scl );
			if ( null === $exp_ex_dec || abs( (float) $exp_ex_dec - (float) $exact_dec ) > 0.000005 ) {
				$this->add_error( $errors, 'inconsistent_exact_price', 'exact_price', 'Supplied variant exact_price disagrees with Stage-3 brand median.' );
				return array( 'ok' => false, 'errors' => $errors );
			}
			$exact_dec = $exp_ex_dec;
		}

		if ( abs( (float) $proposed_dec - (float) $exact_dec ) > 0.500005 ) {
			$this->add_error( $errors, 'inconsistent_proposed_price', 'proposed_price', 'Variant reference_price disagrees with rounded Stage-3 exact_price.' );
			return array( 'ok' => false, 'errors' => $errors );
		}

		$min_dec = $brands_res['group_min_dec'];
		$max_dec = $brands_res['group_max_dec'];
		if ( isset( $variant['min_price'] ) && null !== $variant['min_price'] ) {
			$v_min = $this->format_positive_decimal( $variant['min_price'], 18, 6 );
			if ( null === $v_min || ( null !== $min_dec && abs( (float) $v_min - (float) $min_dec ) > 0.500005 ) ) {
				$this->add_error( $errors, 'inconsistent_min_price', 'min_price', 'Variant min_price is invalid or disagrees with brand samples.' );
			} elseif ( null === $min_dec ) {
				$min_dec = $v_min;
			}
		}
		if ( isset( $variant['max_price'] ) && null !== $variant['max_price'] ) {
			$v_max = $this->format_positive_decimal( $variant['max_price'], 18, 6 );
			if ( null === $v_max || ( null !== $max_dec && abs( (float) $v_max - (float) $max_dec ) > 0.500005 ) ) {
				$this->add_error( $errors, 'inconsistent_max_price', 'max_price', 'Variant max_price is invalid or disagrees with brand samples.' );
			} elseif ( null === $max_dec ) {
				$max_dec = $v_max;
			}
		}

		if ( ! $this->verify_price_ordering( $min_dec, $exact_dec, $max_dec ) ) {
			$this->add_error( $errors, 'invalid_price_bounds', 'min_price', 'Price bounds must satisfy min_price <= exact_price <= max_price.' );
		}

		// Sample & source counts must match verified brand aggregates.
		$raw_sc   = $variant['valid_sample_count'] ?? ( $variant['sample_count'] ?? null );
		$sample_c = $this->parse_bounded_uint( $raw_sc, 1, self::MAX_UINT32 );
		$source_c = $this->parse_bounded_uint( $variant['source_count'] ?? null, 1, self::MAX_UINT16 );

		if ( null === $sample_c || $sample_c !== $brands_res['total_samples'] ) {
			$this->add_error( $errors, 'inconsistent_sample_count', 'sample_count', 'Variant valid_sample_count is missing or does not match sum of brand sample counts.' );
		}
		if ( null === $source_c || $source_c !== count( $brands_res['distinct_sources'] ) || ( null !== $sample_c && $source_c > $sample_c ) ) {
			$this->add_error( $errors, 'inconsistent_source_count', 'source_count', 'Variant source_count is missing or does not match distinct verified retail sources.' );
		}

		// Observation timestamp bounds.
		$oldest_utc = $this->normalize_explicit_timestamp( $variant['oldest_observation'] ?? null );
		$latest_utc = $this->normalize_explicit_timestamp( $variant['latest_observation'] ?? null );
		if ( null === $oldest_utc || null === $latest_utc ) {
			$this->add_error( $errors, 'missing_observation_timestamps', 'oldest_observed_at_utc', 'Variant oldest_observation and latest_observation are required.' );
		} else {
			if ( strcmp( $oldest_utc, $latest_utc ) > 0 ) {
				$this->add_error( $errors, 'invalid_observation_timestamp_order', 'oldest_observed_at_utc', 'oldest_observed_at_utc cannot exceed latest_observed_at_utc.' );
			}
			if ( $oldest_utc !== $brands_res['group_oldest_utc'] || $latest_utc !== $brands_res['group_latest_utc'] ) {
				$this->add_error( $errors, 'inconsistent_observation_timestamps', 'latest_observed_at_utc', 'Variant timestamp bounds disagree with surviving brand observations.' );
			}
			if ( ! $this->observation_not_after_created( $latest_utc, $created_at_utc, $context ) ) {
				$this->add_error( $errors, 'observation_after_created_at', 'latest_observed_at_utc', 'latest_observed_at_utc cannot be later than proposal created_at_utc.' );
			}
		}

		// Previous approved price & change ratio (strictly scoped to this compatibility_key).
		$prev_res = $this->resolve_and_validate_history_delta(
			'reference',
			$exact_dec,
			$proposed_dec,
			$variant,
			$compatibility_key,
			'',
			$cols,
			$context
		);
		if ( ! $prev_res['ok'] ) {
			$this->add_error( $errors, $prev_res['code'], $prev_res['field'], $prev_res['message'] );
		}

		// Confidence, review_reasons, and needs_review.
		$qual_res = $this->validate_quality_and_reasons(
			$variant,
			$sample_c ?? 0,
			$prev_res['ok'] ? $prev_res['large_change'] : false,
			'large_price_change_from_previous',
			$cols['review_reasons_json']['max_bytes'] ?? self::MAX_TEXT_COLUMN_BYTES,
			$warnings
		);
		if ( ! $qual_res['ok'] ) {
			$this->add_error( $errors, $qual_res['code'], $qual_res['field'], $qual_res['message'] );
		}

		if ( ! empty( $errors ) ) {
			return array( 'ok' => false, 'errors' => $errors );
		}

		$brand_summaries = array();
		foreach ( $brands_res['brands'] as $bid => $bdata ) {
			$brand_summaries[ $bid ] = array(
				'brand_name'     => $bdata['brand_name'],
				'proposed_price' => $bdata['proposed_price'],
				'exact_price'    => $bdata['exact_price'],
				'sample_count'   => $bdata['sample_count'],
				'source_count'   => $bdata['source_count'],
				'source_prices'  => $bdata['source_prices'],
			);
		}

		$internal_audit = array(
			'proposal_scope'             => 'reference',
			'brand_count'                => count( $brands_res['brands'] ),
			'recommended_brand_ids'      => $brands_res['recommended_list'],
			'sources'                    => $brands_res['distinct_sources'],
			'brands'                     => $brand_summaries,
			'excluded_observation_count' => isset( $variant['excluded_observations'] ) && is_array( $variant['excluded_observations'] ) ? count( $variant['excluded_observations'] ) : 0,
			'review_observation_count'   => isset( $variant['review_observations'] ) && is_array( $variant['review_observations'] ) ? count( $variant['review_observations'] ) : 0,
		);
		if ( null !== $top_audit ) {
			$internal_audit['aggregation_summary'] = array(
				'input_observation_count' => isset( $top_audit['input_observation_count'] ) && is_int( $top_audit['input_observation_count'] ) ? $top_audit['input_observation_count'] : null,
				'deduplicated_count'      => isset( $top_audit['deduplicated_count'] ) && is_int( $top_audit['deduplicated_count'] ) ? $top_audit['deduplicated_count'] : null,
			);
		}

		$audit_res = $this->encode_internal_audit_json( $internal_audit, $context );
		if ( ! $audit_res['ok'] ) {
			$this->add_error( $errors, $audit_res['code'], 'audit_json', $audit_res['message'] );
			return array( 'ok' => false, 'errors' => $errors );
		}

		return array(
			'ok'                      => true,
			'brand_id'                => '',
			'brand_name'              => '',
			'proposed_price'          => $proposed_dec,
			'exact_price'             => $exact_dec,
			'min_price'               => $min_dec,
			'max_price'               => $max_dec,
			'previous_approved_price' => $prev_res['previous_approved_price'],
			'change_ratio'            => $prev_res['change_ratio'],
			'sample_count'            => $sample_c,
			'source_count'            => $source_c,
			'recommended_rank'        => null,
			'confidence'              => $qual_res['confidence'],
			'needs_review'            => $qual_res['needs_review'],
			'oldest_observed_at_utc'  => $oldest_utc,
			'latest_observed_at_utc'  => $latest_utc,
			'review_reasons_json'     => $qual_res['review_reasons_json'],
			'audit_json'              => $audit_res['json'],
		);
	}

	private function extract_brand_proposal_metrics(
		array $variant,
		array $brands_res,
		string $target_brand_id,
		string $compatibility_key,
		string $created_at_utc,
		array $cols,
		array $context,
		array &$warnings
	): array {
		$errors = array();

		if ( ! isset( $brands_res['brands'][ $target_brand_id ] ) ) {
			$this->add_error( $errors, 'brand_not_found_in_variant', 'brand_id', 'Requested brand_id does not exist in the target variant compatibility group.' );
			return array( 'ok' => false, 'errors' => $errors );
		}

		$bdata     = $brands_res['brands'][ $target_brand_id ];
		$raw_brand = $bdata['raw'];

		if ( isset( $context['brand_name'] ) && ( ! is_string( $context['brand_name'] ) || trim( (string) preg_replace( '/\s+/u', ' ', $context['brand_name'] ) ) !== $bdata['brand_name'] ) ) {
			$this->add_error( $errors, 'brand_name_mismatch', 'brand_name', 'Context brand_name conflicts with aggregated brand_name.' );
		}

		if ( ! $this->verify_price_ordering( $bdata['min_price'], $bdata['exact_price'], $bdata['max_price'] ) ) {
			$this->add_error( $errors, 'invalid_price_bounds', 'min_price', 'Brand price bounds must satisfy min_price <= exact_price <= max_price.' );
		}

		// Verify brand timestamps stay within parent variant group window when parent timestamps are present.
		if ( isset( $variant['oldest_observation'] ) && null !== $variant['oldest_observation'] ) {
			$v_old = $this->normalize_explicit_timestamp( $variant['oldest_observation'] );
			if ( null === $v_old || strcmp( $bdata['oldest_utc'], $v_old ) < 0 ) {
				$this->add_error( $errors, 'inconsistent_observation_timestamps', 'oldest_observed_at_utc', 'Brand oldest observation precedes parent variant window.' );
			}
		}
		if ( isset( $variant['latest_observation'] ) && null !== $variant['latest_observation'] ) {
			$v_lat = $this->normalize_explicit_timestamp( $variant['latest_observation'] );
			if ( null === $v_lat || strcmp( $bdata['latest_utc'], $v_lat ) > 0 ) {
				$this->add_error( $errors, 'inconsistent_observation_timestamps', 'latest_observed_at_utc', 'Brand latest observation exceeds parent variant window.' );
			}
		}
		if ( ! $this->observation_not_after_created( $bdata['latest_utc'], $created_at_utc, $context ) ) {
			$this->add_error( $errors, 'observation_after_created_at', 'latest_observed_at_utc', 'Brand latest_observed_at_utc cannot be later than proposal created_at_utc.' );
		}

		$recommended_rank = $brands_res['recommended_ranks'][ $target_brand_id ] ?? null;
		if ( array_key_exists( 'recommended_rank', $context ) && $context['recommended_rank'] !== $recommended_rank ) {
			$this->add_error( $errors, 'inconsistent_recommended_rank', 'recommended_rank', 'Context recommended_rank conflicts with variant recommended_brand_ids.' );
		}

		$prev_res = $this->resolve_and_validate_history_delta(
			'brand',
			$bdata['exact_price'],
			$bdata['proposed_price'],
			$raw_brand,
			$compatibility_key,
			$target_brand_id,
			$cols,
			$context
		);
		if ( ! $prev_res['ok'] ) {
			$this->add_error( $errors, $prev_res['code'], $prev_res['field'], $prev_res['message'] );
		}

		// Preserve brand review reasons AND propagate any unknown-financial-attribute review flags from the parent variant group.
		$brand_for_quality = $raw_brand;
		if ( ! empty( $variant['needs_review'] ) && isset( $variant['review_reasons'] ) && is_array( $variant['review_reasons'] ) ) {
			$variant_attr_flags = array();
			foreach ( $variant['review_reasons'] as $vr ) {
				if ( is_string( $vr ) && ( str_starts_with( $vr, 'unknown_' ) || 'ambiguous_variant_classification' === $vr ) ) {
					$variant_attr_flags[] = $vr;
				}
			}
			if ( ! empty( $variant_attr_flags ) ) {
				$brand_for_quality['needs_review'] = true;
				$existing_br                       = isset( $raw_brand['review_reasons'] ) && is_array( $raw_brand['review_reasons'] ) ? $raw_brand['review_reasons'] : array();
				$brand_for_quality['review_reasons'] = array_values( array_unique( array_merge( $existing_br, $variant_attr_flags ) ) );
				if ( in_array( 'low_confidence', $variant['review_reasons'], true ) ) {
					$brand_for_quality['confidence'] = 'low';
					if ( ! in_array( 'low_confidence', $brand_for_quality['review_reasons'], true ) ) {
						$brand_for_quality['review_reasons'][] = 'low_confidence';
					}
				} elseif ( 'high' === ( $brand_for_quality['confidence'] ?? '' ) ) {
					$brand_for_quality['confidence'] = 'medium';
				}
			}
		}

		$qual_res = $this->validate_quality_and_reasons(
			$brand_for_quality,
			$bdata['sample_count'],
			$prev_res['ok'] ? $prev_res['large_change'] : false,
			'large_brand_price_change_from_previous',
			$cols['review_reasons_json']['max_bytes'] ?? self::MAX_TEXT_COLUMN_BYTES,
			$warnings
		);
		if ( ! $qual_res['ok'] ) {
			$this->add_error( $errors, $qual_res['code'], $qual_res['field'], $qual_res['message'] );
		}

		if ( ! empty( $errors ) ) {
			return array( 'ok' => false, 'errors' => $errors );
		}

		$internal_audit = array(
			'proposal_scope'   => 'brand',
			'brand_id'         => $bdata['brand_id'],
			'recommended_rank' => $recommended_rank,
			'sources'          => array_keys( $bdata['source_prices'] ),
			'source_prices'    => $bdata['source_prices'],
			'samples'          => $bdata['sample_digests'],
		);

		$audit_res = $this->encode_internal_audit_json( $internal_audit, $context );
		if ( ! $audit_res['ok'] ) {
			$this->add_error( $errors, $audit_res['code'], 'audit_json', $audit_res['message'] );
			return array( 'ok' => false, 'errors' => $errors );
		}

		return array(
			'ok'                      => true,
			'brand_id'                => $bdata['brand_id'],
			'brand_name'              => $bdata['brand_name'],
			'proposed_price'          => $bdata['proposed_price'],
			'exact_price'             => $bdata['exact_price'],
			'min_price'               => $bdata['min_price'],
			'max_price'               => $bdata['max_price'],
			'previous_approved_price' => $prev_res['previous_approved_price'],
			'change_ratio'            => $prev_res['change_ratio'],
			'sample_count'            => $bdata['sample_count'],
			'source_count'            => $bdata['source_count'],
			'recommended_rank'        => $recommended_rank,
			'confidence'              => $qual_res['confidence'],
			'needs_review'            => $qual_res['needs_review'],
			'oldest_observed_at_utc'  => $bdata['oldest_utc'],
			'latest_observed_at_utc'  => $bdata['latest_utc'],
			'review_reasons_json'     => $qual_res['review_reasons_json'],
			'audit_json'              => $audit_res['json'],
		);
	}

	private function resolve_and_validate_history_delta(
		string $scope,
		string $exact_price_dec,
		string $proposed_price_dec,
		array $target_record,
		string $compatibility_key,
		string $brand_id,
		array $cols,
		array $context
	): array {
		$prev_prec  = (int) ( $cols['previous_approved_price']['precision'] ?? 16 );
		$prev_scl   = (int) ( $cols['previous_approved_price']['scale'] ?? 2 );
		$ratio_prec = (int) ( $cols['change_ratio']['precision'] ?? 10 );
		$ratio_scl  = (int) ( $cols['change_ratio']['scale'] ?? 6 );

		$prev_candidates = array();
		if ( array_key_exists( 'previous_approved_price', $context ) && null !== $context['previous_approved_price'] && '' !== $context['previous_approved_price'] ) {
			$prev_candidates['context.previous_approved_price'] = $context['previous_approved_price'];
		}
		if ( array_key_exists( 'previous_approved_price', $target_record ) && null !== $target_record['previous_approved_price'] && '' !== $target_record['previous_approved_price'] ) {
			$prev_candidates['record.previous_approved_price'] = $target_record['previous_approved_price'];
		}
		if ( 'reference' === $scope && isset( $context['previous_variant_prices'] ) ) {
			if ( ! is_array( $context['previous_variant_prices'] ) ) {
				return array( 'ok' => false, 'code' => 'invalid_previous_approved_price', 'field' => 'previous_approved_price', 'message' => 'previous_variant_prices must be an array.' );
			}
			if ( isset( $context['previous_variant_prices'][ $compatibility_key ] ) && '' !== $context['previous_variant_prices'][ $compatibility_key ] ) {
				$prev_candidates['context.previous_variant_prices'] = $context['previous_variant_prices'][ $compatibility_key ];
			}
		}
		if ( 'brand' === $scope && isset( $context['previous_variant_brand_prices'] ) ) {
			if ( ! is_array( $context['previous_variant_brand_prices'] ) ) {
				return array( 'ok' => false, 'code' => 'invalid_previous_approved_price', 'field' => 'previous_approved_price', 'message' => 'previous_variant_brand_prices must be an array.' );
			}
			if ( isset( $context['previous_variant_brand_prices'][ $compatibility_key ] ) ) {
				if ( ! is_array( $context['previous_variant_brand_prices'][ $compatibility_key ] ) ) {
					return array( 'ok' => false, 'code' => 'invalid_previous_approved_price', 'field' => 'previous_approved_price', 'message' => 'Scoped previous_variant_brand_prices entry must be an array.' );
				}
				if ( isset( $context['previous_variant_brand_prices'][ $compatibility_key ][ $brand_id ] ) && '' !== $context['previous_variant_brand_prices'][ $compatibility_key ][ $brand_id ] ) {
					$prev_candidates['context.previous_variant_brand_prices'] = $context['previous_variant_brand_prices'][ $compatibility_key ][ $brand_id ];
				}
			}
		}

		$raw_ratio = $context['change_ratio'] ?? ( $target_record['change_ratio'] ?? null );

		if ( empty( $prev_candidates ) ) {
			if ( null !== $raw_ratio && '' !== $raw_ratio ) {
				return array( 'ok' => false, 'code' => 'orphan_change_ratio', 'field' => 'change_ratio', 'message' => 'change_ratio cannot be supplied without previous_approved_price.' );
			}
			return array(
				'ok'                      => true,
				'previous_approved_price' => null,
				'change_ratio'            => null,
				'large_change'            => false,
			);
		}

		$formatted_prevs = array();
		foreach ( $prev_candidates as $cand ) {
			$dec = $this->format_positive_decimal( $cand, $prev_prec, $prev_scl );
			if ( null === $dec ) {
				return array( 'ok' => false, 'code' => 'invalid_previous_approved_price', 'field' => 'previous_approved_price', 'message' => 'previous_approved_price must be a positive value within DECIMAL(16,2).' );
			}
			$formatted_prevs[ $dec ] = true;
		}
		if ( count( $formatted_prevs ) > 1 ) {
			return array( 'ok' => false, 'code' => 'conflicting_previous_approved_price', 'field' => 'previous_approved_price', 'message' => 'Conflicting previous_approved_price values supplied.' );
		}
		$prev_dec = (string) array_key_first( $formatted_prevs );

		$computed_ratio = $this->compute_exact_change_ratio( $exact_price_dec, $prev_dec, $ratio_prec, $ratio_scl );
		if ( null === $computed_ratio ) {
			return array( 'ok' => false, 'code' => 'change_ratio_out_of_range', 'field' => 'change_ratio', 'message' => 'Computed change_ratio exceeds DECIMAL(10,6) column limits.' );
		}

		if ( null !== $raw_ratio && '' !== $raw_ratio ) {
			$sup_ratio = $this->format_signed_decimal( $raw_ratio, $ratio_prec, $ratio_scl );
			if ( null === $sup_ratio ) {
				return array( 'ok' => false, 'code' => 'invalid_change_ratio', 'field' => 'change_ratio', 'message' => 'Supplied change_ratio is invalid or exceeds DECIMAL(10,6).' );
			}
			$proposed_ratio = $this->compute_exact_change_ratio( $proposed_price_dec . '0000', $prev_dec, $ratio_prec, $ratio_scl, true );
			$matches_exact  = abs( (float) $sup_ratio - (float) $computed_ratio ) <= 0.0005;
			$matches_prop   = null !== $proposed_ratio && abs( (float) $sup_ratio - (float) $proposed_ratio ) <= 0.0005;
			if ( ! $matches_exact && ! $matches_prop ) {
				return array( 'ok' => false, 'code' => 'inconsistent_change_ratio', 'field' => 'change_ratio', 'message' => 'Supplied change_ratio disagrees with previous_approved_price.' );
			}
		}

		$threshold    = isset( $context['max_price_change_ratio'] ) && is_numeric( $context['max_price_change_ratio'] ) && (float) $context['max_price_change_ratio'] > 0
			? (float) $context['max_price_change_ratio']
			: 0.30;
		$large_change = abs( (float) $computed_ratio ) > ( $threshold + 1e-9 );

		return array(
			'ok'                      => true,
			'previous_approved_price' => $prev_dec,
			'change_ratio'            => $computed_ratio,
			'large_change'            => $large_change,
		);
	}

	private function validate_quality_and_reasons(
		array $record,
		int $sample_count,
		bool $large_change,
		string $change_reason_code,
		int $max_reasons_bytes,
		array &$warnings
	): array {
		$raw_conf = $record['confidence'] ?? null;
		if ( ! is_string( $raw_conf ) ) {
			return array( 'ok' => false, 'code' => 'invalid_confidence', 'field' => 'confidence', 'message' => 'confidence must be high, medium, or low.' );
		}
		$confidence = strtolower( trim( $raw_conf ) );
		if ( ! in_array( $confidence, self::ALLOWED_CONFIDENCE, true ) ) {
			return array( 'ok' => false, 'code' => 'invalid_confidence', 'field' => 'confidence', 'message' => 'confidence must be high, medium, or low.' );
		}

		if ( ! array_key_exists( 'needs_review', $record ) || ! is_bool( $record['needs_review'] ) ) {
			return array( 'ok' => false, 'code' => 'invalid_needs_review_flag', 'field' => 'needs_review', 'message' => 'needs_review must be an explicit boolean.' );
		}
		$needs_review = $record['needs_review'];

		if ( ! isset( $record['review_reasons'] ) || ! is_array( $record['review_reasons'] ) ) {
			return array( 'ok' => false, 'code' => 'invalid_review_reasons', 'field' => 'review_reasons_json', 'message' => 'review_reasons must be an array of reason strings.' );
		}

		$reasons = array();
		foreach ( $record['review_reasons'] as $reason ) {
			if ( ! is_string( $reason ) ) {
				return array( 'ok' => false, 'code' => 'invalid_review_reasons', 'field' => 'review_reasons_json', 'message' => 'Each review reason must be a string.' );
			}
			$clean_r = trim( $reason );
			if ( '' === $clean_r || strlen( $clean_r ) > 128 || ! preg_match( '/^[a-z0-9][a-z0-9_:-]*$/D', $clean_r ) ) {
				return array( 'ok' => false, 'code' => 'invalid_review_reasons', 'field' => 'review_reasons_json', 'message' => 'Review reason code must match lowercase [a-z0-9_:-].' );
			}
			$reasons[ $clean_r ] = true;
		}

		if ( $sample_count < 3 && 'high' === $confidence ) {
			return array( 'ok' => false, 'code' => 'inconsistent_confidence', 'field' => 'confidence', 'message' => 'Proposal with fewer than 3 samples cannot claim high confidence.' );
		}

		if ( $large_change ) {
			$has_jump_flag = isset( $reasons['large_price_change_from_previous'] ) || isset( $reasons['large_brand_price_change_from_previous'] );
			if ( ! $has_jump_flag ) {
				$reasons[ $change_reason_code ] = true;
				$warnings[]                     = 'added_missing_large_price_change_review_reason';
			}
			if ( ! $needs_review ) {
				$needs_review = true;
				$warnings[]   = 'elevated_needs_review_for_large_price_change';
			}
		}

		if ( ( 'low' === $confidence || $sample_count < 3 || ! empty( $reasons ) ) && ! $needs_review ) {
			return array(
				'ok'      => false,
				'code'    => 'inconsistent_needs_review_flag',
				'field'   => 'needs_review',
				'message' => 'needs_review cannot be false when confidence is low, sample_count < 3, or review_reasons is non-empty.',
			);
		}

		$reason_list = array_keys( $reasons );
		$encoded     = $this->encode_bounded_json( $reason_list, $max_reasons_bytes, 'invalid_review_reasons_json', 'review_reasons_json_too_large' );
		if ( ! $encoded['ok'] ) {
			return array( 'ok' => false, 'code' => $encoded['code'], 'field' => 'review_reasons_json', 'message' => $encoded['message'] );
		}

		return array(
			'ok'                  => true,
			'confidence'          => $confidence,
			'needs_review'        => $needs_review,
			'review_reasons_json' => $encoded['json'],
		);
	}

	private function encode_internal_audit_json( array $internal_audit, array $context ): array {
		if ( array_key_exists( 'audit', $context ) && null !== $context['audit'] ) {
			if ( ! is_array( $context['audit'] ) ) {
				return array( 'ok' => false, 'code' => 'invalid_audit_metadata', 'message' => 'Context audit metadata must be an array.' );
			}
			$internal_audit['context_audit'] = $context['audit'];
		}

		$max_bytes = isset( $context['max_audit_bytes'] ) && is_int( $context['max_audit_bytes'] )
			? min( self::HARD_MAX_AUDIT_BYTES, max( 1024, $context['max_audit_bytes'] ) )
			: self::DEFAULT_MAX_AUDIT_BYTES;

		return $this->encode_bounded_json( $internal_audit, $max_bytes, 'invalid_audit_json', 'audit_json_too_large' );
	}

	private function encode_bounded_json( array $data, int $max_bytes, string $encode_err_code, string $size_err_code ): array {
		$flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;
		try {
			$json = json_encode( $data, $flags | JSON_THROW_ON_ERROR, 16 );
		} catch ( JsonException $e ) {
			return array( 'ok' => false, 'code' => $encode_err_code, 'message' => 'Metadata could not be encoded as valid UTF-8 JSON.' );
		}
		if ( ! is_string( $json ) || strlen( $json ) > $max_bytes ) {
			return array( 'ok' => false, 'code' => $size_err_code, 'message' => 'Encoded JSON metadata exceeds maximum allowed byte size.' );
		}
		return array( 'ok' => true, 'json' => $json );
	}

	private function format_positive_decimal( $raw_value, int $precision, int $scale ): ?string {
		if ( is_bool( $raw_value ) || null === $raw_value || is_array( $raw_value ) || is_object( $raw_value ) || is_resource( $raw_value ) ) {
			return null;
		}
		if ( is_float( $raw_value ) && ( ! is_finite( $raw_value ) || $raw_value <= 0.0 ) ) {
			return null;
		}
		if ( is_int( $raw_value ) && $raw_value <= 0 ) {
			return null;
		}
		if ( is_string( $raw_value ) ) {
			$trim = trim( $raw_value );
			if ( '' === $trim || ! preg_match( '/^\+?[0-9]+(?:\.[0-9]+)?$/D', $trim ) ) {
				return null;
			}
		}

		$formatted = sp_price_format_decimal( $raw_value, $scale, false );
		if ( null === $formatted || preg_match( '/^0(?:\.0+)?$/D', $formatted ) ) {
			return null;
		}

		$parts          = explode( '.', $formatted, 2 );
		$max_int_digits = max( 1, $precision - $scale );
		return strlen( $parts[0] ) <= $max_int_digits ? $formatted : null;
	}

	private function format_signed_decimal( $raw_value, int $precision, int $scale ): ?string {
		if ( is_bool( $raw_value ) || null === $raw_value || is_array( $raw_value ) || is_object( $raw_value ) || is_resource( $raw_value ) ) {
			return null;
		}
		if ( is_float( $raw_value ) && ! is_finite( $raw_value ) ) {
			return null;
		}
		if ( is_string( $raw_value ) ) {
			$trim = trim( $raw_value );
			if ( '' === $trim || ! preg_match( '/^[+-]?[0-9]+(?:\.[0-9]+)?$/D', $trim ) ) {
				return null;
			}
		}

		$formatted = sp_price_format_decimal( $raw_value, $scale, true );
		if ( null === $formatted ) {
			return null;
		}
		if ( preg_match( '/^-0(?:\.0+)?$/D', $formatted ) ) {
			$formatted = ltrim( $formatted, '-' );
		}

		$unsigned       = ltrim( $formatted, '-' );
		$parts          = explode( '.', $unsigned, 2 );
		$max_int_digits = max( 1, $precision - $scale );
		return strlen( $parts[0] ) <= $max_int_digits ? $formatted : null;
	}

	/**
	 * Compute exact `(exact_price - previous_approved_price) / previous_approved_price` to `DECIMAL(10,6)`
	 * using digit-by-digit integer long division without 64-bit integer overflow or float drift.
	 */
	private function compute_exact_change_ratio(
		string $current_scaled_6,
		string $prev_scaled_2,
		int $precision = 10,
		int $scale = 6,
		bool $already_stripped = false
	): ?string {
		$e_digits = ltrim( $already_stripped ? str_replace( '.', '', $current_scaled_6 ) : str_replace( '.', '', $current_scaled_6 ), '0' );
		$p_cents  = ltrim( str_replace( '.', '', $prev_scaled_2 ), '0' );
		if ( '' === $p_cents ) {
			return null;
		}
		$e_digits = '' === $e_digits ? '0' : $e_digits;
		$p_digits = $p_cents . '0000';

		if ( $e_digits === $p_digits ) {
			return '0.' . str_repeat( '0', $scale );
		}

		$cmp  = $this->compare_digit_strings( $e_digits, $p_digits );
		$sign = $cmp >= 0 ? '' : '-';
		$diff = $cmp >= 0
			? $this->subtract_digit_strings( $e_digits, $p_digits )
			: $this->subtract_digit_strings( $p_digits, $e_digits );

		// (diff * 10^6) / (p_cents * 10^4) = (diff * 10^(scale - 4)) / p_cents.
		$divisor  = (int) $p_cents;
		$dividend = $diff . str_repeat( '0', max( 0, $scale - 4 ) );
		$rem      = 0;
		$quo      = '';

		foreach ( str_split( $dividend ) as $ch ) {
			$rem  = ( $rem * 10 ) + (int) $ch;
			$quo .= intdiv( $rem, $divisor );
			$rem %= $divisor;
		}

		$quo        = ltrim( $quo, '0' );
		$max_digits = $precision;
		if ( strlen( $quo ) > $max_digits ) {
			return null;
		}

		$max_unscaled = (int) str_repeat( '9', $max_digits );
		$rounded      = ( '' === $quo ? 0 : (int) $quo ) + (int) ( ( 2 * $rem ) >= $divisor );
		if ( $rounded > $max_unscaled ) {
			return null;
		}
		if ( 0 === $rounded ) {
			return '0.' . str_repeat( '0', $scale );
		}

		$txt = str_pad( (string) $rounded, $scale + 1, '0', STR_PAD_LEFT );
		return $sign . substr( $txt, 0, -$scale ) . '.' . substr( $txt, -$scale );
	}

	private function compare_digit_strings( string $a, string $b ): int {
		$la = strlen( $a );
		$lb = strlen( $b );
		if ( $la !== $lb ) {
			return $la <=> $lb;
		}
		return strcmp( $a, $b );
	}

	private function subtract_digit_strings( string $larger, string $smaller ): string {
		$smaller = str_pad( $smaller, strlen( $larger ), '0', STR_PAD_LEFT );
		$out     = '';
		$borrow  = 0;
		for ( $i = strlen( $larger ) - 1; $i >= 0; --$i ) {
			$d = ( (int) $larger[ $i ] ) - ( (int) $smaller[ $i ] ) - $borrow;
			if ( $d < 0 ) {
				$d     += 10;
				$borrow = 1;
			} else {
				$borrow = 0;
			}
			$out .= (string) $d;
		}
		$rev = ltrim( strrev( $out ), '0' );
		return '' === $rev ? '0' : $rev;
	}

	/**
	 * @param array<int,string> $decimals_6
	 */
	private function pick_extreme_decimal( array $decimals_6, bool $pick_max ): ?string {
		if ( empty( $decimals_6 ) ) {
			return null;
		}
		$best   = $decimals_6[0];
		$best_d = ltrim( str_replace( '.', '', $best ), '0' ) ?: '0';
		$count  = count( $decimals_6 );
		for ( $i = 1; $i < $count; ++$i ) {
			$cur_d = ltrim( str_replace( '.', '', $decimals_6[ $i ] ), '0' ) ?: '0';
			$cmp   = $this->compare_digit_strings( $cur_d, $best_d );
			if ( ( $pick_max && $cmp > 0 ) || ( ! $pick_max && $cmp < 0 ) ) {
				$best   = $decimals_6[ $i ];
				$best_d = $cur_d;
			}
		}
		return $best;
	}

	private function verify_price_ordering( ?string $min_dec, string $exact_dec, ?string $max_dec ): bool {
		$ex_d = ltrim( str_replace( '.', '', $exact_dec ), '0' ) ?: '0';
		if ( null !== $min_dec ) {
			$min_d = ltrim( str_replace( '.', '', $min_dec ), '0' ) ?: '0';
			if ( $this->compare_digit_strings( $min_d, $ex_d ) > 0 ) {
				return false;
			}
		}
		if ( null !== $max_dec ) {
			$max_d = ltrim( str_replace( '.', '', $max_dec ), '0' ) ?: '0';
			if ( $this->compare_digit_strings( $ex_d, $max_d ) > 0 ) {
				return false;
			}
		}
		if ( null !== $min_dec && null !== $max_dec ) {
			$min_d = ltrim( str_replace( '.', '', $min_dec ), '0' ) ?: '0';
			$max_d = ltrim( str_replace( '.', '', $max_dec ), '0' ) ?: '0';
			if ( $this->compare_digit_strings( $min_d, $max_d ) > 0 ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param array<int,float> $values
	 */
	private function compute_median_float( array $values ): float {
		sort( $values, SORT_NUMERIC );
		$n = count( $values );
		return ( $values[ intdiv( $n - 1, 2 ) ] + $values[ intdiv( $n, 2 ) ] ) / 2.0;
	}

	private function normalize_explicit_timestamp( $raw ): ?string {
		if ( null === $raw || '' === $raw || is_bool( $raw ) ) {
			return null;
		}
		$candidate = $raw;
		if ( is_string( $raw ) ) {
			$trimmed = trim( $raw );
			if ( ! preg_match( '/\d{2}:\d{2}/', $trimmed ) || preg_match( '/-00:?00$/D', $trimmed ) ) {
				return null;
			}
			if ( preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?$/D', $trimmed ) ) {
				return null;
			}
			if ( preg_match( '/^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2})$/D', $trimmed, $m ) ) {
				$candidate = $m[1] . 'T' . $m[2] . 'Z';
			}
		}
		$utc = sp_price_to_utc_datetime( $candidate );
		if ( null === $utc || ! preg_match( '/^(19[7-9][0-9]|20[0-9]{2}|2100)-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $utc ) ) {
			return null;
		}
		return $utc;
	}

	private function observation_not_after_created( string $latest_utc, string $created_utc, array $context ): bool {
		$skew = isset( $context['max_future_seconds'] ) && is_int( $context['max_future_seconds'] ) && $context['max_future_seconds'] >= 0
			? $context['max_future_seconds']
			: 0;
		$lat_ts = (int) strtotime( $latest_utc . ' UTC' );
		$cre_ts = (int) strtotime( $created_utc . ' UTC' );
		return $lat_ts <= ( $cre_ts + $skew );
	}

	private function sample_matches_geographic_scope( array $sample, string $expected_scope ): bool {
		if ( function_exists( 'sp_vagg_extract_observation_location' ) ) {
			$loc = sp_vagg_extract_observation_location( $sample );
			if ( $loc['conflict'] ) {
				return false;
			}
			if ( null !== $loc['city'] ) {
				if ( 'unspecified' === $expected_scope ) {
					return false;
				}
				return $loc['verified'] && $loc['city'] === $expected_scope;
			}
			return true;
		}

		if ( isset( $sample['geographic_scope'] ) && is_string( $sample['geographic_scope'] ) && '' !== trim( $sample['geographic_scope'] ) ) {
			$norm = $this->normalize_scope_value( $sample['geographic_scope'], 48 );
			return null !== $norm && $norm === $expected_scope;
		}
		return true;
	}

	private function is_allowed_retail_source( string $source_id ): bool {
		$norm = strtolower( trim( $source_id ) );
		if ( ! isset( self::ALLOWED_SOURCES[ $norm ] ) ) {
			return false;
		}
		if ( function_exists( 'sp_vagg_is_prohibited_source' ) && sp_vagg_is_prohibited_source( $norm ) ) {
			return false;
		}
		foreach ( self::PROHIBITED_SOURCE_TOKENS as $banned ) {
			if ( false !== strpos( $norm, $banned ) ) {
				return false;
			}
		}
		return true;
	}

	private function contains_internal_leak( string $text ): bool {
		if ( preg_match( '~https?://~i', $text ) ) {
			return true;
		}
		if ( preg_match( '~(?:digikala\.com|snapp\.market|torob\.com|emalls\.ir|digikala_fresh|snapp_market)~i', $text ) ) {
			return true;
		}
		return false;
	}

	private function parse_bounded_uint( $value, int $min, int $max ): ?int {
		if ( ! is_int( $value ) ) {
			return null;
		}
		return ( $value >= $min && $value <= $max ) ? $value : null;
	}

	private function is_clean_utf8( string $value ): bool {
		return '' === $value || ( 1 === preg_match( '//u', $value ) && 0 === preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value ) );
	}

	private function utf8_length( string $value ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : (int) preg_match_all( '/./us', $value );
	}

	/**
	 * @param array<int,array{code:string, field:string, message:string}> $errors
	 */
	private function add_error( array &$errors, string $code, string $field, string $message ): void {
		$errors[] = array(
			'code'    => $code,
			'field'   => $field,
			'message' => $message,
		);
	}

	private function single_error_result( string $code, string $field, string $message ): array {
		$errors = array();
		$this->add_error( $errors, $code, $field, $message );
		return $this->build_rejected_result( $errors, array() );
	}

	/**
	 * @param array<int,array{code:string, field:string, message:string}> $errors
	 * @param array<int,string>                                           $warnings
	 * @return array<string,mixed>
	 */
	private function build_rejected_result( array $errors, array $warnings ): array {
		$primary = $errors[0] ?? array(
			'code'    => 'validation_rejected',
			'field'   => 'proposal',
			'message' => 'Proposal validation failed.',
		);

		return array(
			'ok'                => false,
			'status'            => 'rejected',
			'code'              => $primary['code'],
			'message'           => $primary['message'],
			'errors'            => array_values( $errors ),
			'row'               => null,
			'public_projection' => null,
			'warnings'          => array_values( array_unique( $warnings ) ),
		);
	}
}
