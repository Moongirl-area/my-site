<?php
/**
 * Soodpaz Phase 7.2B — Variant-Aware Pending Price Proposal Pipeline.
 *
 * Target path: theme/inc/price-proposal-pipeline.php
 *
 * Connects `SP_Price_Observation_Reader`, `sp_aggregate_variant_prices()`, and
 * `SP_Price_Proposal_Writer` for a single completed collection run and ingredient:
 * - Reads verified observations and aligned internal audits exclusively from the database reader.
 * - Rejects unfinished runs, incomplete retrievals, and caller-supplied observations, aggregations, or rows.
 * - Preserves the run's retail source constraints and verified geographic scope end-to-end.
 * - Stages variant reference-price and eligible per-brand price proposals strictly as `pending`,
 *   keeping variants and brands separated by full untruncated `compatibility_key`.
 * - Never approves, publishes, or modifies user-defined recipe prices or legacy price options.
 * - Reports partial processing, absent prices, insufficient evidence, conflicts, duplicates, and
 *   database failures explicitly without leaking internal store, URL, hash, or audit metadata.
 *
 * @package Soodpaz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'sp_price_schema_tables' ) && file_exists( __DIR__ . '/price-schema.php' ) ) {
	require_once __DIR__ . '/price-schema.php';
}

if ( ! function_exists( 'sp_aggregate_variant_prices' ) && file_exists( __DIR__ . '/price-variant-aggregation.php' ) ) {
	require_once __DIR__ . '/price-variant-aggregation.php';
}

if ( ! class_exists( 'SP_Price_Observation_Reader' ) && file_exists( __DIR__ . '/price-observation-reader.php' ) ) {
	require_once __DIR__ . '/price-observation-reader.php';
}

if ( ! class_exists( 'SP_Price_Proposal_Validator' ) && file_exists( __DIR__ . '/price-proposal-validator.php' ) ) {
	require_once __DIR__ . '/price-proposal-validator.php';
}

if ( ! class_exists( 'SP_Price_Proposal_Writer' ) && file_exists( __DIR__ . '/price-proposal-writer.php' ) ) {
	require_once __DIR__ . '/price-proposal-writer.php';
}

final class SP_Price_Proposal_Pipeline {

	public const DEFAULT_SAFETY_LIMIT      = SP_Price_Observation_Reader::DEFAULT_SAFETY_LIMIT;
	public const MAX_SAFETY_LIMIT          = SP_Price_Observation_Reader::MAX_SAFETY_LIMIT;
	public const DEFAULT_READER_PAGE_SIZE  = SP_Price_Observation_Reader::MAX_PAGE_SIZE;
	public const DEFAULT_WRITER_BATCH_SIZE = SP_Price_Proposal_Writer::MAX_BATCH_SIZE;
	public const DEFAULT_MAX_PROPOSALS     = 1000;
	public const HARD_MAX_PROPOSALS        = 2500;

	private const ALLOWED_SOURCES = array(
		'digikala_fresh' => true,
		'snapp_market'   => true,
	);

	private const ALLOWED_OPTIONS = array(
		'safety_limit'                  => true,
		'max_rows'                      => true,
		'page_size'                     => true,
		'batch_size'                    => true,
		'max_proposals'                 => true,
		'created_at_utc'                => true,
		'created_at'                    => true,
		'previous_variant_prices'       => true,
		'previous_variant_brand_prices' => true,
		'max_age_days'                  => true,
		'max_price_change_ratio'        => true,
		'ingredients'                   => true,
	);

	private const CALLER_DATA_KEYS = array(
		'aggregation'        => true,
		'aggregation_result' => true,
		'variants'           => true,
		'observations'       => true,
		'audits'             => true,
		'audit'              => true,
		'audit_json'         => true,
		'record_meta'        => true,
		'proposals'          => true,
		'proposal'           => true,
		'rows'               => true,
		'row'                => true,
		'items'              => true,
	);

	private const APPROVAL_OVERRIDE_KEYS = array(
		'approval_status'      => true,
		'approved_price'       => true,
		'reviewed_by'          => true,
		'reviewed_at_utc'      => true,
		'approve'              => true,
		'auto_approve'         => true,
		'publish'              => true,
		'auto_publish'         => true,
		'update_user_prices'   => true,
		'update_recipe_prices' => true,
		'update_legacy_prices' => true,
	);

	private const SCOPE_OVERRIDE_KEYS = array(
		'geographic_scope'          => true,
		'geographic_scope_verified' => true,
		'expected_city'             => true,
		'reference_city'            => true,
		'allowed_sources'           => true,
		'sources'                   => true,
		'now'                       => true,
	);

	private const FATAL_AGGREGATION_REASONS = array(
		'invalid_ingredient_key',
		'audit_mismatch',
		'geographic_scope_conflict',
		'unverified_geographic_scope',
		'mixed_verified_and_unknown_geographic_scope',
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

	private SP_Price_Observation_Reader $reader;
	private SP_Price_Proposal_Writer $writer;
	private int $default_max_proposals;

	public function __construct(
		?object $db = null,
		?SP_Price_Observation_Reader $reader = null,
		?SP_Price_Proposal_Writer $writer = null,
		?string $prefix_override = null,
		int $default_max_proposals = self::DEFAULT_MAX_PROPOSALS
	) {
		if ( ! function_exists( 'sp_aggregate_variant_prices' ) ) {
			throw new RuntimeException( 'sp_aggregate_variant_prices() is required.' );
		}
		if ( ! function_exists( 'sp_price_format_decimal' ) || ! function_exists( 'sp_price_to_utc_datetime' ) ) {
			throw new RuntimeException( 'price-schema.php helper functions are required.' );
		}
		if ( $default_max_proposals < 1 || $default_max_proposals > self::HARD_MAX_PROPOSALS ) {
			throw new InvalidArgumentException( 'default_max_proposals must be between 1 and ' . self::HARD_MAX_PROPOSALS . '.' );
		}

		$resolved_db = $db ?? ( $GLOBALS['wpdb'] ?? null );
		if ( null === $reader ) {
			if ( ! class_exists( 'SP_Price_Observation_Reader' ) ) {
				throw new RuntimeException( 'SP_Price_Observation_Reader is required.' );
			}
			$reader = new SP_Price_Observation_Reader( $resolved_db, $prefix_override );
		}
		if ( null === $writer ) {
			if ( ! class_exists( 'SP_Price_Proposal_Writer' ) ) {
				throw new RuntimeException( 'SP_Price_Proposal_Writer is required.' );
			}
			$writer = new SP_Price_Proposal_Writer( $resolved_db, null, $prefix_override );
		}

		$this->reader                = $reader;
		$this->writer                = $writer;
		$this->default_max_proposals = $default_max_proposals;
	}

	/**
	 * Convenience alias for `process_ingredient()`.
	 *
	 * @param int                 $run_id         Completed collection run ID (> 0).
	 * @param string              $ingredient_key Canonical Soodpaz ingredient key.
	 * @param array<string,mixed> $options        Bounded pipeline options.
	 * @return array<string,mixed>
	 */
	public function run( int $run_id, string $ingredient_key, array $options = array() ): array {
		return $this->process_ingredient( $run_id, $ingredient_key, $options );
	}

	/**
	 * Read all verified observations for a completed run and ingredient, compute variant and
	 * per-brand prices via `sp_aggregate_variant_prices()`, and stage eligible reference and
	 * brand proposals as `pending` via `SP_Price_Proposal_Writer`.
	 *
	 * @param int                 $run_id         Completed collection run ID (> 0).
	 * @param string              $ingredient_key Canonical Soodpaz ingredient key.
	 * @param array<string,mixed> $options        Bounded pipeline options (`safety_limit`, `page_size`, `batch_size`,
	 *                                            `max_proposals`, `created_at_utc`, `previous_variant_prices`,
	 *                                            `previous_variant_brand_prices`, `max_age_days`, `max_price_change_ratio`, `ingredients`).
	 * @return array<string,mixed> Public-safe structured execution report.
	 */
	public function process_ingredient( int $run_id, string $ingredient_key, array $options = array() ): array {
		$clean_key = trim( $ingredient_key );

		if ( $run_id <= 0 ) {
			return $this->abort_response( $run_id, null, $clean_key, '', 'unspecified', 'rejected', 'invalid_run_id', 'run_id must be a positive integer.' );
		}
		if ( '' === $clean_key || strlen( $clean_key ) > 64 || 1 !== preg_match( '/^[a-z0-9_]+$/D', $clean_key ) ) {
			return $this->abort_response( $run_id, null, $clean_key, '', 'unspecified', 'rejected', 'invalid_ingredient_key', 'Malformed ingredient_key.' );
		}

		// 1. Validate pipeline options and block caller-supplied aggregations, proposals, or approval/scope overrides.
		$opt_check = $this->validate_options( $options );
		if ( ! $opt_check['ok'] ) {
			return $this->abort_response( $run_id, null, $clean_key, '', 'unspecified', 'rejected', $opt_check['code'], $opt_check['message'] );
		}
		$cfg = $opt_check['config'];

		// 2. Retrieve complete observations and aligned internal audits for the completed run via reader.
		$reader_opts = array(
			'safety_limit' => $cfg['safety_limit'],
			'page_size'    => $cfg['page_size'],
		);
		if ( null !== $cfg['ingredients'] ) {
			$reader_opts['ingredients'] = $cfg['ingredients'];
		}

		$retrieval = $this->reader->get_observations_for_aggregation( $run_id, $clean_key, $reader_opts );
		$ret_info  = $this->build_retrieval_summary( $retrieval, $cfg['safety_limit'] );
		$run_st    = isset( $retrieval['run_status'] ) && is_string( $retrieval['run_status'] ) ? $retrieval['run_status'] : null;
		$run_scope = $this->normalize_run_scope_token( $retrieval['geographic_scope'] ?? null );

		if (
			empty( $retrieval['ok'] )
			|| empty( $retrieval['is_complete'] )
			|| 'complete' !== ( $retrieval['status'] ?? '' )
			|| 'completed' !== $run_st
		) {
			$r_code   = is_string( $retrieval['code'] ?? null ) && '' !== $retrieval['code'] ? $retrieval['code'] : 'incomplete_observation_retrieval';
			$r_status = $this->classify_retrieval_failure_status( $retrieval['status'] ?? 'error', $r_code );
			$r_msg    = $this->safe_retrieval_failure_message( $r_code );
			unset( $retrieval );
			return $this->abort_response( $run_id, $run_st, $clean_key, '', $run_scope, $r_status, $r_code, $r_msg, $ret_info );
		}

		$observations    = is_array( $retrieval['observations'] ?? null ) ? $retrieval['observations'] : array();
		$audits          = is_array( $retrieval['audits'] ?? null ) ? $retrieval['audits'] : array();
		$reader_agg_opts = is_array( $retrieval['aggregation_options'] ?? null ) ? $retrieval['aggregation_options'] : array();
		$obs_read_count  = count( $observations );

		if (
			count( $audits ) !== $obs_read_count
			|| ! isset( $reader_agg_opts['now'] )
			|| ! is_string( $reader_agg_opts['now'] )
			|| '' === trim( $reader_agg_opts['now'] )
		) {
			unset( $retrieval, $observations, $audits );
			return $this->abort_response( $run_id, 'completed', $clean_key, '', $run_scope, 'failed', 'corrupted_reader_contract', 'Observation reader returned misaligned audits or missing run finish timestamp.', $ret_info );
		}

		$run_finished_utc = $this->normalize_explicit_utc( $reader_agg_opts['now'] );
		if ( null === $run_finished_utc ) {
			unset( $retrieval, $observations, $audits );
			return $this->abort_response( $run_id, 'completed', $clean_key, '', $run_scope, 'failed', 'invalid_run_metadata', 'Completed collection run returned an invalid UTC finish timestamp.', $ret_info );
		}

		// Verify explicit caller created_at_utc (when provided) never precedes the run's completion timestamp.
		if ( null !== $cfg['created_at_utc'] && strcmp( $cfg['created_at_utc'], $run_finished_utc ) < 0 ) {
			unset( $retrieval, $observations, $audits );
			return $this->abort_response( $run_id, 'completed', $clean_key, '', $run_scope, 'rejected', 'created_at_before_run_finish', 'created_at_utc cannot precede the completed run finish timestamp.', $ret_info );
		}

		// Derive the run's verified source set strictly from the reader-verified observations.
		$allowed_sources = $this->derive_allowed_sources( $observations );
		if ( null === $allowed_sources ) {
			unset( $retrieval, $observations, $audits );
			return $this->abort_response( $run_id, 'completed', $clean_key, '', $run_scope, 'failed', 'corrupted_run_observations', 'Retrieved observations contain an unsupported retail source.', $ret_info );
		}

		// Free outer retrieval wrapper before running variant aggregation to bound peak memory.
		unset( $retrieval );

		// 3. Compute variant and per-brand prices exclusively via sp_aggregate_variant_prices().
		$agg_options = array(
			'now'             => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'audits'          => $audits,
			'allowed_sources' => $allowed_sources,
		);
		if ( 'unspecified' !== $run_scope ) {
			$agg_options['expected_city'] = $run_scope;
		}
		if ( null !== $cfg['ingredients'] ) {
			$agg_options['ingredients'] = $cfg['ingredients'];
		}
		if ( null !== $cfg['max_age_days'] ) {
			$agg_options['max_age_days'] = $cfg['max_age_days'];
		}
		if ( null !== $cfg['max_price_change_ratio'] ) {
			$agg_options['max_price_change_ratio'] = $cfg['max_price_change_ratio'];
		}
		if ( ! empty( $cfg['previous_variant_prices'] ) ) {
			$agg_options['previous_variant_prices'] = $cfg['previous_variant_prices'];
		}
		if ( ! empty( $cfg['previous_variant_brand_prices'] ) ) {
			$agg_options['previous_variant_brand_prices'] = $cfg['previous_variant_brand_prices'];
		}

		$aggregation = sp_aggregate_variant_prices( $clean_key, $observations, $agg_options );

		// Free raw observations and aligned audits immediately after aggregation completes.
		unset( $observations, $audits, $agg_options, $reader_agg_opts );

		$unit          = isset( $aggregation['unit'] ) && is_string( $aggregation['unit'] ) ? trim( $aggregation['unit'] ) : '';
		$effective_geo = $this->resolve_effective_geographic_scope( $run_scope, $aggregation['geographic_scope'] ?? null );
		if ( null === $effective_geo ) {
			$agg_summary = $this->build_aggregation_summary( $aggregation, 0, 0 );
			unset( $aggregation );
			return $this->abort_response( $run_id, 'completed', $clean_key, $unit, $run_scope, 'conflict', 'geographic_scope_conflict', 'Aggregation geographic scope conflicts with the completed collection run scope.', $ret_info, $agg_summary );
		}

		// Inspect top-level aggregation review reasons for fatal disqualification errors.
		$top_reasons = isset( $aggregation['review_reasons'] ) && is_array( $aggregation['review_reasons'] )
			? $aggregation['review_reasons']
			: array();
		foreach ( self::FATAL_AGGREGATION_REASONS as $fatal_code ) {
			if ( in_array( $fatal_code, $top_reasons, true ) ) {
				$f_status    = in_array( $fatal_code, array( 'geographic_scope_conflict', 'unverified_geographic_scope', 'mixed_verified_and_unknown_geographic_scope' ), true )
					? 'conflict'
					: 'rejected';
				$agg_summary = $this->build_aggregation_summary( $aggregation, 0, 0 );
				unset( $aggregation );
				return $this->abort_response( $run_id, 'completed', $clean_key, $unit, $effective_geo, $f_status, $fatal_code, 'Aggregation halted due to fatal integrity or geographic scope disqualification.', $ret_info, $agg_summary );
			}
		}

		// Resolve deterministic UTC proposal creation timestamp.
		$created_at_utc = $this->resolve_proposal_created_at_utc(
			$cfg['created_at_utc'],
			$run_finished_utc,
			$aggregation['latest_observation'] ?? null
		);
		if ( null === $created_at_utc ) {
			$agg_summary = $this->build_aggregation_summary( $aggregation, 0, 0 );
			unset( $aggregation );
			return $this->abort_response( $run_id, 'completed', $clean_key, $unit, $effective_geo, 'rejected', 'observation_after_created_at', 'Latest surviving observation timestamp exceeds explicit created_at_utc.', $ret_info, $agg_summary );
		}

		// 4. Plan eligible pending reference and brand proposals while isolating unpriced variants/brands.
		$plan        = $this->plan_proposals_from_aggregation( $aggregation, $effective_geo );
		$agg_summary = $this->build_aggregation_summary(
			$aggregation,
			$plan['priced_variant_count'],
			count( $plan['skipped_variants'] )
		);

		$eligible_count = count( $plan['descriptors'] );
		if ( 0 === $eligible_count ) {
			$empty_code = $this->determine_no_proposals_code( $obs_read_count, $aggregation, $plan['skipped_variants'] );
			$empty_msg  = $this->no_proposals_message( $empty_code );
			unset( $aggregation );
			return $this->build_final_response(
				false,
				'no_proposals',
				$empty_code,
				$empty_msg,
				false,
				$run_id,
				'completed',
				$clean_key,
				$unit,
				$effective_geo,
				$ret_info,
				$agg_summary,
				array(
					'eligible'         => 0,
					'inserted'         => 0,
					'duplicate'        => 0,
					'conflict'         => 0,
					'rejected'         => 0,
					'failed'           => 0,
					'skipped_variants' => count( $plan['skipped_variants'] ),
					'skipped_brands'   => $plan['skipped_brand_count'],
				),
				array(),
				$plan['variant_summaries'],
				$plan['skipped_variants']
			);
		}

		if ( $eligible_count > $cfg['max_proposals'] ) {
			unset( $aggregation );
			return $this->build_final_response(
				false,
				'incomplete',
				'proposal_safety_limit_exceeded',
				'Eligible proposal count exceeds configured max_proposals safety limit; no proposals were written.',
				false,
				$run_id,
				'completed',
				$clean_key,
				$unit,
				$effective_geo,
				$ret_info,
				$agg_summary,
				array(
					'eligible'         => $eligible_count,
					'inserted'         => 0,
					'duplicate'        => 0,
					'conflict'         => 0,
					'rejected'         => 0,
					'failed'           => 0,
					'skipped_variants' => count( $plan['skipped_variants'] ),
					'skipped_brands'   => $plan['skipped_brand_count'],
				),
				array(),
				$plan['variant_summaries'],
				$plan['skipped_variants']
			);
		}

		// 5. Persist computed proposals as pending via SP_Price_Proposal_Writer in bounded batches.
		$shared_writer_ctx = array(
			'created_at_utc'   => $created_at_utc,
			'geographic_scope' => $effective_geo,
		);
		if ( 'unspecified' !== $run_scope ) {
			$shared_writer_ctx['expected_city'] = $run_scope;
		}
		if ( null !== $cfg['ingredients'] ) {
			$shared_writer_ctx['ingredients'] = $cfg['ingredients'];
		}
		if ( null !== $cfg['max_price_change_ratio'] ) {
			$shared_writer_ctx['max_price_change_ratio'] = $cfg['max_price_change_ratio'];
		}
		if ( ! empty( $cfg['previous_variant_prices'] ) ) {
			$shared_writer_ctx['previous_variant_prices'] = $cfg['previous_variant_prices'];
		}
		if ( ! empty( $cfg['previous_variant_brand_prices'] ) ) {
			$shared_writer_ctx['previous_variant_brand_prices'] = $cfg['previous_variant_brand_prices'];
		}

		$write_outcome = $this->write_computed_proposals(
			$run_id,
			$aggregation,
			$plan['descriptors'],
			$shared_writer_ctx,
			$cfg['batch_size'],
			$plan['variant_summaries']
		);

		// Free full computed aggregation (and its internal samples/audits) before returning.
		unset( $aggregation );

		$counts = array(
			'eligible'         => $eligible_count,
			'inserted'         => $write_outcome['counts']['inserted'],
			'duplicate'        => $write_outcome['counts']['duplicate'],
			'conflict'         => $write_outcome['counts']['conflict'],
			'rejected'         => $write_outcome['counts']['rejected'],
			'failed'           => $write_outcome['counts']['failed'],
			'skipped_variants' => count( $plan['skipped_variants'] ),
			'skipped_brands'   => $plan['skipped_brand_count'],
		);

		$verdict = $this->resolve_pipeline_verdict( $counts, $write_outcome );

		return $this->build_final_response(
			$verdict['ok'],
			$verdict['status'],
			$verdict['code'],
			$verdict['message'],
			$verdict['is_complete'],
			$run_id,
			'completed',
			$clean_key,
			$unit,
			$effective_geo,
			$ret_info,
			$agg_summary,
			$counts,
			$write_outcome['proposals'],
			$write_outcome['variant_summaries'],
			$plan['skipped_variants']
		);
	}

	/**
	 * Validate pipeline options against a strict allowlist, blocking caller-supplied aggregation/proposal
	 * payloads and approval/publishing/scope overrides.
	 *
	 * @param array<string,mixed> $options
	 * @return array{ok:bool, code?:string, message?:string, config?:array<string,mixed>}
	 */
	private function validate_options( array $options ): array {
		foreach ( array_keys( $options ) as $opt_key ) {
			if ( ! is_string( $opt_key ) ) {
				return array( 'ok' => false, 'code' => 'unsupported_pipeline_option', 'message' => 'Pipeline option keys must be strings.' );
			}
			if ( isset( self::CALLER_DATA_KEYS[ $opt_key ] ) ) {
				return array( 'ok' => false, 'code' => 'caller_supplied_data_prohibited', 'message' => 'Caller-supplied observations, aggregation results, or proposal rows are not permitted.' );
			}
			if ( isset( self::APPROVAL_OVERRIDE_KEYS[ $opt_key ] ) ) {
				return array( 'ok' => false, 'code' => 'approval_override_prohibited', 'message' => 'Proposals are staged strictly as pending and cannot be approved or published by the pipeline.' );
			}
			if ( isset( self::SCOPE_OVERRIDE_KEYS[ $opt_key ] ) ) {
				return array( 'ok' => false, 'code' => 'scope_override_prohibited', 'message' => 'Run source and geographic scope cannot be overridden by caller options.' );
			}
			if ( ! isset( self::ALLOWED_OPTIONS[ $opt_key ] ) ) {
				return array( 'ok' => false, 'code' => 'unsupported_pipeline_option', 'message' => 'Unsupported pipeline option: ' . $opt_key );
			}
		}

		// safety_limit / max_rows
		$has_sl  = array_key_exists( 'safety_limit', $options ) && null !== $options['safety_limit'];
		$has_max = array_key_exists( 'max_rows', $options ) && null !== $options['max_rows'];
		if ( $has_sl && $has_max && $options['safety_limit'] !== $options['max_rows'] ) {
			return array( 'ok' => false, 'code' => 'invalid_safety_limit', 'message' => 'Conflicting safety_limit and max_rows options.' );
		}
		$safety_limit = $has_sl ? $options['safety_limit'] : ( $has_max ? $options['max_rows'] : self::DEFAULT_SAFETY_LIMIT );
		if ( ! is_int( $safety_limit ) || $safety_limit < 1 || $safety_limit > self::MAX_SAFETY_LIMIT ) {
			return array( 'ok' => false, 'code' => 'invalid_safety_limit', 'message' => 'safety_limit must be an integer between 1 and ' . self::MAX_SAFETY_LIMIT . '.' );
		}

		// reader page_size
		$page_size = array_key_exists( 'page_size', $options ) && null !== $options['page_size']
			? $options['page_size']
			: self::DEFAULT_READER_PAGE_SIZE;
		if ( ! is_int( $page_size ) || $page_size < 1 || $page_size > SP_Price_Observation_Reader::MAX_PAGE_SIZE ) {
			return array( 'ok' => false, 'code' => 'invalid_page_size', 'message' => 'page_size must be an integer between 1 and ' . SP_Price_Observation_Reader::MAX_PAGE_SIZE . '.' );
		}

		// writer batch_size
		$batch_size = array_key_exists( 'batch_size', $options ) && null !== $options['batch_size']
			? $options['batch_size']
			: self::DEFAULT_WRITER_BATCH_SIZE;
		if ( ! is_int( $batch_size ) || $batch_size < 1 || $batch_size > SP_Price_Proposal_Writer::MAX_BATCH_SIZE ) {
			return array( 'ok' => false, 'code' => 'invalid_batch_size', 'message' => 'batch_size must be an integer between 1 and ' . SP_Price_Proposal_Writer::MAX_BATCH_SIZE . '.' );
		}

		// bounded max_proposals ceiling
		$max_proposals = array_key_exists( 'max_proposals', $options ) && null !== $options['max_proposals']
			? $options['max_proposals']
			: $this->default_max_proposals;
		if ( ! is_int( $max_proposals ) || $max_proposals < 1 || $max_proposals > self::HARD_MAX_PROPOSALS ) {
			return array( 'ok' => false, 'code' => 'invalid_max_proposals', 'message' => 'max_proposals must be an integer between 1 and ' . self::HARD_MAX_PROPOSALS . '.' );
		}

		// optional explicit created_at_utc / created_at
		$has_c_utc = array_key_exists( 'created_at_utc', $options ) && null !== $options['created_at_utc'] && '' !== $options['created_at_utc'];
		$has_c_raw = array_key_exists( 'created_at', $options ) && null !== $options['created_at'] && '' !== $options['created_at'];
		$created_at_utc = null;
		if ( $has_c_utc || $has_c_raw ) {
			$u1 = $has_c_utc ? $this->normalize_explicit_utc( $options['created_at_utc'] ) : null;
			$u2 = $has_c_raw ? $this->normalize_explicit_utc( $options['created_at'] ) : null;
			if ( ( $has_c_utc && null === $u1 ) || ( $has_c_raw && null === $u2 ) ) {
				return array( 'ok' => false, 'code' => 'invalid_created_at_utc', 'message' => 'created_at_utc could not be normalized to an explicit UTC datetime.' );
			}
			if ( null !== $u1 && null !== $u2 && $u1 !== $u2 ) {
				return array( 'ok' => false, 'code' => 'conflicting_created_at_utc', 'message' => 'Conflicting created_at_utc and created_at options.' );
			}
			$created_at_utc = $u1 ?? $u2;
		}

		// optional ingredients catalog
		$ingredients = null;
		if ( array_key_exists( 'ingredients', $options ) && null !== $options['ingredients'] ) {
			if ( ! is_array( $options['ingredients'] ) ) {
				return array( 'ok' => false, 'code' => 'invalid_ingredients_catalog', 'message' => 'ingredients option must be an array.' );
			}
			$ingredients = $options['ingredients'];
		}

		// optional max_age_days
		$max_age_days = null;
		if ( array_key_exists( 'max_age_days', $options ) && null !== $options['max_age_days'] ) {
			if ( is_bool( $options['max_age_days'] ) || ! is_numeric( $options['max_age_days'] ) ) {
				return array( 'ok' => false, 'code' => 'invalid_max_age_days', 'message' => 'max_age_days must be a positive number.' );
			}
			$age_f = (float) $options['max_age_days'];
			if ( ! is_finite( $age_f ) || $age_f <= 0.0 || $age_f > 365.0 ) {
				return array( 'ok' => false, 'code' => 'invalid_max_age_days', 'message' => 'max_age_days must be between 0 and 365.' );
			}
			$max_age_days = $age_f;
		}

		// optional max_price_change_ratio
		$max_change_ratio = null;
		if ( array_key_exists( 'max_price_change_ratio', $options ) && null !== $options['max_price_change_ratio'] ) {
			if ( is_bool( $options['max_price_change_ratio'] ) || ! is_numeric( $options['max_price_change_ratio'] ) ) {
				return array( 'ok' => false, 'code' => 'invalid_max_price_change_ratio', 'message' => 'max_price_change_ratio must be a positive number.' );
			}
			$rat_f = (float) $options['max_price_change_ratio'];
			if ( ! is_finite( $rat_f ) || $rat_f <= 0.0 || $rat_f > 10.0 ) {
				return array( 'ok' => false, 'code' => 'invalid_max_price_change_ratio', 'message' => 'max_price_change_ratio must be in (0, 10].' );
			}
			$max_change_ratio = $rat_f;
		}

		// optional previous_variant_prices & previous_variant_brand_prices
		$prev_var = $this->validate_previous_variant_prices( $options['previous_variant_prices'] ?? null );
		if ( ! $prev_var['ok'] ) {
			return $prev_var;
		}
		$prev_brand = $this->validate_previous_variant_brand_prices( $options['previous_variant_brand_prices'] ?? null );
		if ( ! $prev_brand['ok'] ) {
			return $prev_brand;
		}

		return array(
			'ok'     => true,
			'config' => array(
				'safety_limit'                  => $safety_limit,
				'page_size'                     => $page_size,
				'batch_size'                    => $batch_size,
				'max_proposals'                 => $max_proposals,
				'created_at_utc'                => $created_at_utc,
				'ingredients'                   => $ingredients,
				'max_age_days'                  => $max_age_days,
				'max_price_change_ratio'        => $max_change_ratio,
				'previous_variant_prices'       => $prev_var['prices'],
				'previous_variant_brand_prices' => $prev_brand['prices'],
			),
		);
	}

	/**
	 * @param mixed $raw
	 * @return array{ok:bool, code?:string, message?:string, prices?:array<string,string>}
	 */
	private function validate_previous_variant_prices( $raw ): array {
		if ( null === $raw ) {
			return array( 'ok' => true, 'prices' => array() );
		}
		if ( ! is_array( $raw ) ) {
			return array( 'ok' => false, 'code' => 'invalid_previous_approved_price', 'message' => 'previous_variant_prices must be an array keyed by compatibility_key.' );
		}
		$normalized = array();
		foreach ( $raw as $comp_key => $price ) {
			if ( ! is_string( $comp_key ) || '' === trim( $comp_key ) || strlen( $comp_key ) > 65535 ) {
				return array( 'ok' => false, 'code' => 'invalid_previous_approved_price', 'message' => 'previous_variant_prices keys must be non-empty compatibility_key strings.' );
			}
			$dec = $this->format_positive_decimal_16_2( $price );
			if ( null === $dec ) {
				return array( 'ok' => false, 'code' => 'invalid_previous_approved_price', 'message' => 'previous_variant_prices values must be positive DECIMAL(16,2) amounts.' );
			}
			$normalized[ trim( $comp_key ) ] = $dec;
		}
		return array( 'ok' => true, 'prices' => $normalized );
	}

	/**
	 * @param mixed $raw
	 * @return array{ok:bool, code?:string, message?:string, prices?:array<string,array<string,string>>}
	 */
	private function validate_previous_variant_brand_prices( $raw ): array {
		if ( null === $raw ) {
			return array( 'ok' => true, 'prices' => array() );
		}
		if ( ! is_array( $raw ) ) {
			return array( 'ok' => false, 'code' => 'invalid_previous_approved_price', 'message' => 'previous_variant_brand_prices must be an array keyed by compatibility_key and brand_id.' );
		}
		$normalized = array();
		foreach ( $raw as $comp_key => $brands ) {
			if ( ! is_string( $comp_key ) || '' === trim( $comp_key ) || strlen( $comp_key ) > 65535 || ! is_array( $brands ) ) {
				return array( 'ok' => false, 'code' => 'invalid_previous_approved_price', 'message' => 'Each previous_variant_brand_prices entry must map a compatibility_key to a brand price array.' );
			}
			$ck = trim( $comp_key );
			foreach ( $brands as $bid => $price ) {
				if ( ! is_string( $bid ) ) {
					return array( 'ok' => false, 'code' => 'invalid_previous_approved_price', 'message' => 'Brand keys in previous_variant_brand_prices must be strings.' );
				}
				$clean_bid = strtolower( trim( $bid ) );
				if ( in_array( $clean_bid, self::UNKNOWN_BRAND_TOKENS, true ) || 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]{0,63}$/D', $clean_bid ) ) {
					return array( 'ok' => false, 'code' => 'invalid_previous_approved_price', 'message' => 'Invalid brand_id in previous_variant_brand_prices.' );
				}
				$dec = $this->format_positive_decimal_16_2( $price );
				if ( null === $dec ) {
					return array( 'ok' => false, 'code' => 'invalid_previous_approved_price', 'message' => 'previous_variant_brand_prices values must be positive DECIMAL(16,2) amounts.' );
				}
				$normalized[ $ck ][ $clean_bid ] = $dec;
			}
		}
		return array( 'ok' => true, 'prices' => $normalized );
	}

	/**
	 * @param array<int,array<string,mixed>> $observations
	 * @return array<int,string>|null
	 */
	private function derive_allowed_sources( array $observations ): ?array {
		if ( empty( $observations ) ) {
			return array_keys( self::ALLOWED_SOURCES );
		}
		$found = array();
		foreach ( $observations as $obs ) {
			$src = isset( $obs['source'] ) && is_string( $obs['source'] ) ? strtolower( trim( $obs['source'] ) ) : '';
			if ( ! isset( self::ALLOWED_SOURCES[ $src ] ) ) {
				return null;
			}
			$found[ $src ] = true;
		}
		$list = array_keys( $found );
		sort( $list, SORT_STRING );
		return $list;
	}

	private function normalize_run_scope_token( $raw_scope ): string {
		if ( ! is_string( $raw_scope ) || '' === trim( $raw_scope ) || 'unspecified' === strtolower( trim( $raw_scope ) ) ) {
			return 'unspecified';
		}
		$trimmed = strtolower( trim( $raw_scope ) );
		return 1 === preg_match( '/^[a-z0-9][a-z0-9_-]{1,47}$/D', $trimmed ) ? $trimmed : 'unspecified';
	}

	private function resolve_effective_geographic_scope( string $run_scope, $agg_scope ): ?string {
		$norm_agg = $this->normalize_run_scope_token( $agg_scope );
		if ( null !== $agg_scope && ( ! is_string( $agg_scope ) || ( 'unspecified' === $norm_agg && 'unspecified' !== strtolower( trim( $agg_scope ) ) ) ) ) {
			return null;
		}
		if ( 'unspecified' !== $run_scope ) {
			if ( 'unspecified' !== $norm_agg && $norm_agg !== $run_scope ) {
				return null;
			}
			return $run_scope;
		}
		return $norm_agg;
	}

	private function resolve_proposal_created_at_utc(
		?string $explicit_created_utc,
		string $run_finished_utc,
		$agg_latest_iso
	): ?string {
		$latest_utc = null;
		if ( is_string( $agg_latest_iso ) && '' !== trim( $agg_latest_iso ) ) {
			$latest_utc = $this->normalize_explicit_utc( $agg_latest_iso );
			if ( null === $latest_utc ) {
				return null;
			}
		}

		if ( null !== $explicit_created_utc ) {
			if ( null !== $latest_utc && strcmp( $latest_utc, $explicit_created_utc ) > 0 ) {
				return null;
			}
			return $explicit_created_utc;
		}

		if ( null !== $latest_utc && strcmp( $latest_utc, $run_finished_utc ) > 0 ) {
			return $latest_utc;
		}
		return $run_finished_utc;
	}

	/**
	 * Inspect computed variant groups in deterministic order, building reference and eligible
	 * brand proposal descriptors keyed by full untruncated `compatibility_key` while recording
	 * any unpriced / insufficient-evidence variant groups.
	 *
	 * @param array<string,mixed> $aggregation
	 * @return array{
	 *     descriptors: array<int,array<string,mixed>>,
	 *     variant_summaries: array<string,array<string,mixed>>,
	 *     skipped_variants: array<string,array<string,mixed>>,
	 *     priced_variant_count: int,
	 *     skipped_brand_count: int
	 * }
	 */
	private function plan_proposals_from_aggregation( array $aggregation, string $effective_geo ): array {
		$variants = isset( $aggregation['variants'] ) && is_array( $aggregation['variants'] )
			? $aggregation['variants']
			: array();
		ksort( $variants, SORT_STRING );

		$descriptors          = array();
		$variant_summaries    = array();
		$skipped_variants     = array();
		$priced_variant_count = 0;
		$skipped_brand_count  = 0;

		foreach ( $variants as $map_ck => $variant ) {
			if ( ! is_string( $map_ck ) || '' === trim( $map_ck ) || ! is_array( $variant ) ) {
				continue;
			}
			$comp_key        = isset( $variant['compatibility_key'] ) && is_string( $variant['compatibility_key'] ) && '' !== trim( $variant['compatibility_key'] )
				? trim( $variant['compatibility_key'] )
				: trim( $map_ck );
			$variant_id      = isset( $variant['variant_id'] ) && is_string( $variant['variant_id'] ) ? trim( $variant['variant_id'] ) : '';
			$variant_name_fa = isset( $variant['variant_name_fa'] ) && is_string( $variant['variant_name_fa'] ) ? trim( $variant['variant_name_fa'] ) : '';
			$confidence      = isset( $variant['confidence'] ) && is_string( $variant['confidence'] ) ? strtolower( trim( $variant['confidence'] ) ) : 'low';
			$needs_review    = ! empty( $variant['needs_review'] );
			$review_reasons  = $this->sanitize_reason_list( $variant['review_reasons'] ?? array() );
			$sample_count    = isset( $variant['valid_sample_count'] ) && is_int( $variant['valid_sample_count'] ) ? max( 0, $variant['valid_sample_count'] ) : 0;
			$source_count    = isset( $variant['source_count'] ) && is_int( $variant['source_count'] ) ? max( 0, $variant['source_count'] ) : 0;
			$rec_brands      = $this->sanitize_recommended_brand_ids( $variant['recommended_brand_ids'] ?? array() );
			$brands_map      = isset( $variant['brands'] ) && is_array( $variant['brands'] ) ? $variant['brands'] : array();
			ksort( $brands_map, SORT_STRING );

			$ref_price_dec = $this->format_positive_decimal_16_2( $variant['reference_price'] ?? null );
			$has_evidence  = null !== $ref_price_dec && $sample_count >= 1 && $source_count >= 1 && ! empty( $brands_map );

			if ( ! $has_evidence ) {
				$skip_reason                   = null === $ref_price_dec ? 'absent_reference_price' : 'insufficient_evidence';
				$skipped_variants[ $comp_key ] = array(
					'variant_id'         => $variant_id,
					'compatibility_key'  => $comp_key,
					'variant_name_fa'    => $variant_name_fa,
					'reason'             => $skip_reason,
					'confidence'         => $confidence,
					'needs_review'       => true,
					'review_reasons'     => $review_reasons,
					'valid_sample_count' => $sample_count,
					'source_count'       => $source_count,
				);
				$variant_summaries[ $comp_key ] = array(
					'variant_id'               => $variant_id,
					'compatibility_key'        => $comp_key,
					'variant_name_fa'          => $variant_name_fa,
					'geographic_scope'         => $effective_geo,
					'reference_status'         => 'skipped',
					'reference_proposal_id'    => null,
					'proposed_reference_price' => null,
					'confidence'               => $confidence,
					'needs_review'             => true,
					'review_reasons'           => $review_reasons,
					'valid_sample_count'       => $sample_count,
					'source_count'             => $source_count,
					'recommended_brand_ids'    => $rec_brands,
					'brand_statuses'           => array(),
					'skip_reason'              => $skip_reason,
				);
				continue;
			}

			$priced_variant_count++;
			$rec_ranks = array();
			foreach ( $rec_brands as $idx => $rb_id ) {
				$rec_ranks[ $rb_id ] = $idx + 1;
			}

			$descriptors[] = array(
				'proposal_scope'    => 'reference',
				'compatibility_key' => $comp_key,
				'variant_id'        => $variant_id,
				'variant_name_fa'   => $variant_name_fa,
				'brand_id'          => '',
				'brand_name'        => '',
				'geographic_scope'  => $effective_geo,
				'recommended_rank'  => null,
				'confidence'        => $confidence,
				'needs_review'      => $needs_review,
				'sample_count'      => $sample_count,
				'source_count'      => $source_count,
			);

			$brand_statuses = array();
			foreach ( $brands_map as $raw_bid => $b_entry ) {
				if ( ! is_string( $raw_bid ) || ! is_array( $b_entry ) ) {
					$skipped_brand_count++;
					continue;
				}
				$bid   = strtolower( trim( $raw_bid ) );
				$bname = isset( $b_entry['brand_name'] ) && is_string( $b_entry['brand_name'] ) ? trim( $b_entry['brand_name'] ) : '';
				$b_dec = $this->format_positive_decimal_16_2( $b_entry['price'] ?? null );
				$b_sc  = isset( $b_entry['sample_count'] ) && is_int( $b_entry['sample_count'] ) ? $b_entry['sample_count'] : 0;
				$b_src = isset( $b_entry['source_count'] ) && is_int( $b_entry['source_count'] ) ? $b_entry['source_count'] : 0;

				if (
					in_array( $bid, self::UNKNOWN_BRAND_TOKENS, true )
					|| '' === $bname
					|| in_array( strtolower( $bname ), self::UNKNOWN_BRAND_TOKENS, true )
					|| null === $b_dec
					|| $b_sc < 1
					|| $b_src < 1
				) {
					$skipped_brand_count++;
					if ( '' !== $bid ) {
						$brand_statuses[ $bid ] = array(
							'status'         => 'skipped',
							'code'           => null === $b_dec ? 'absent_brand_price' : 'ineligible_brand',
							'proposal_id'    => null,
							'proposed_price' => null,
						);
					}
					continue;
				}

				$b_conf   = isset( $b_entry['confidence'] ) && is_string( $b_entry['confidence'] ) ? strtolower( trim( $b_entry['confidence'] ) ) : 'low';
				$b_review = ! empty( $b_entry['needs_review'] ) || $needs_review;

				$descriptors[] = array(
					'proposal_scope'    => 'brand',
					'compatibility_key' => $comp_key,
					'variant_id'        => $variant_id,
					'variant_name_fa'   => $variant_name_fa,
					'brand_id'          => $bid,
					'brand_name'        => $bname,
					'geographic_scope'  => $effective_geo,
					'recommended_rank'  => $rec_ranks[ $bid ] ?? null,
					'confidence'        => $b_conf,
					'needs_review'      => $b_review,
					'sample_count'      => $b_sc,
					'source_count'      => $b_src,
				);

				$brand_statuses[ $bid ] = array(
					'status'         => 'queued',
					'code'           => null,
					'proposal_id'    => null,
					'proposed_price' => null,
				);
			}

			$variant_summaries[ $comp_key ] = array(
				'variant_id'               => $variant_id,
				'compatibility_key'        => $comp_key,
				'variant_name_fa'          => $variant_name_fa,
				'geographic_scope'         => $effective_geo,
				'reference_status'         => 'queued',
				'reference_proposal_id'    => null,
				'proposed_reference_price' => null,
				'confidence'               => $confidence,
				'needs_review'             => $needs_review,
				'review_reasons'           => $review_reasons,
				'valid_sample_count'       => $sample_count,
				'source_count'             => $source_count,
				'recommended_brand_ids'    => $rec_brands,
				'brand_statuses'           => $brand_statuses,
				'skip_reason'              => null,
			);
		}

		return array(
			'descriptors'          => $descriptors,
			'variant_summaries'    => $variant_summaries,
			'skipped_variants'     => $skipped_variants,
			'priced_variant_count' => $priced_variant_count,
			'skipped_brand_count'  => $skipped_brand_count,
		);
	}

	/**
	 * Send computed proposals to `SP_Price_Proposal_Writer::insert_proposals_batch()` in bounded
	 * chunks, stripping all internal hashes and audit details from the returned outcomes.
	 *
	 * @param int                                 $run_id
	 * @param array<string,mixed>                 $aggregation
	 * @param array<int,array<string,mixed>>      $descriptors
	 * @param array<string,mixed>                 $shared_writer_ctx
	 * @param int                                 $batch_size
	 * @param array<string,array<string,mixed>>   $variant_summaries
	 * @return array<string,mixed>
	 */
	private function write_computed_proposals(
		int $run_id,
		array $aggregation,
		array $descriptors,
		array $shared_writer_ctx,
		int $batch_size,
		array $variant_summaries
	): array {
		$counts = array(
			'inserted'  => 0,
			'duplicate' => 0,
			'conflict'  => 0,
			'rejected'  => 0,
			'failed'    => 0,
		);

		$proposals       = array();
		$any_rolled_back = false;
		$primary_code    = null;
		$chunks          = array_chunk( $descriptors, $batch_size, true );
		$aborted_code    = null;

		foreach ( $chunks as $chunk ) {
			if ( null !== $aborted_code ) {
				foreach ( $chunk as $orig_idx => $desc ) {
					$counts['failed']++;
					$sanitized               = $this->build_sanitized_proposal_outcome( $orig_idx, $desc, null, 'aborted_after_batch_failure', 'Skipped after preceding batch transaction failure.' );
					$proposals[ $orig_idx ]  = $sanitized;
					$this->apply_outcome_to_variant_summary( $variant_summaries, $desc, $sanitized );
				}
				continue;
			}

			$writer_items = array();
			foreach ( $chunk as $orig_idx => $desc ) {
				$item = array(
					'aggregation'       => $aggregation,
					'proposal_scope'    => $desc['proposal_scope'],
					'compatibility_key' => $desc['compatibility_key'],
				);
				if ( 'brand' === $desc['proposal_scope'] ) {
					$item['brand_id'] = $desc['brand_id'];
				}
				$writer_items[ $orig_idx ] = $item;
			}

			$batch_res = $this->writer->insert_proposals_batch(
				$run_id,
				$writer_items,
				array(
					'batch_size' => $batch_size,
					'context'    => $shared_writer_ctx,
				)
			);
			unset( $writer_items );

			if ( ! empty( $batch_res['rolled_back'] ) ) {
				$any_rolled_back = true;
			}
			$batch_code    = isset( $batch_res['code'] ) && is_string( $batch_res['code'] ) && '' !== $batch_res['code'] ? $batch_res['code'] : null;
			$batch_results = isset( $batch_res['results'] ) && is_array( $batch_res['results'] ) ? $batch_res['results'] : array();
			$chunk_failed  = false;

			foreach ( $chunk as $orig_idx => $desc ) {
				$raw_out   = isset( $batch_results[ $orig_idx ] ) && is_array( $batch_results[ $orig_idx ] ) ? $batch_results[ $orig_idx ] : null;
				$sanitized = $this->build_sanitized_proposal_outcome( $orig_idx, $desc, $raw_out, $batch_code ?? 'database_error', 'Proposal write failed.' );
				$st        = $sanitized['status'];

				if ( isset( $counts[ $st ] ) ) {
					$counts[ $st ]++;
				} else {
					$counts['failed']++;
				}
				if ( 'failed' === $st ) {
					$chunk_failed = true;
				}
				if ( null === $primary_code && null !== $sanitized['code'] && ! in_array( $st, array( 'inserted', 'duplicate' ), true ) ) {
					$primary_code = $sanitized['code'];
				}

				$proposals[ $orig_idx ] = $sanitized;
				$this->apply_outcome_to_variant_summary( $variant_summaries, $desc, $sanitized );
			}

			if ( null === $primary_code && null !== $batch_code && empty( $batch_res['ok'] ) ) {
				$primary_code = $batch_code;
			}

			if ( $chunk_failed || 'failed' === ( $batch_res['status'] ?? '' ) ) {
				$aborted_code = $primary_code ?? 'database_error';
			}
		}

		ksort( $proposals, SORT_NUMERIC );

		return array(
			'counts'            => $counts,
			'proposals'         => array_values( $proposals ),
			'variant_summaries' => $variant_summaries,
			'any_rolled_back'   => $any_rolled_back,
			'primary_code'      => $primary_code,
		);
	}

	/**
	 * Project a single writer item result into a public-safe proposal outcome record without
	 * `proposal_hash`, `compatibility_hash`, `audit_json`, `sources`, `samples`, or `product_url`.
	 *
	 * @param int                       $index
	 * @param array<string,mixed>       $desc
	 * @param array<string,mixed>|null  $writer_item
	 * @return array<string,mixed>
	 */
	private function build_sanitized_proposal_outcome(
		int $index,
		array $desc,
		?array $writer_item,
		string $fallback_code,
		string $fallback_message
	): array {
		if ( null === $writer_item ) {
			return array(
				'index'             => $index,
				'status'            => 'failed',
				'code'              => $fallback_code,
				'message'           => $fallback_message,
				'proposal_id'       => null,
				'approval_status'   => null,
				'proposal_scope'    => $desc['proposal_scope'],
				'compatibility_key' => $desc['compatibility_key'],
				'variant_id'        => $desc['variant_id'],
				'variant_name_fa'   => $desc['variant_name_fa'],
				'brand_id'          => $desc['brand_id'],
				'brand_name'        => $desc['brand_name'],
				'geographic_scope'  => $desc['geographic_scope'],
				'proposed_price'    => null,
				'recommended_rank'  => $desc['recommended_rank'],
				'confidence'        => $desc['confidence'],
				'needs_review'      => $desc['needs_review'],
				'sample_count'      => $desc['sample_count'],
				'source_count'      => $desc['source_count'],
				'public_projection' => null,
				'errors'            => array(),
				'warnings'          => array(),
			);
		}

		$allowed_statuses = array( 'inserted', 'duplicate', 'conflict', 'rejected', 'failed' );
		$status           = isset( $writer_item['status'] ) && is_string( $writer_item['status'] ) && in_array( $writer_item['status'], $allowed_statuses, true )
			? $writer_item['status']
			: 'failed';
		$is_staged        = in_array( $status, array( 'inserted', 'duplicate' ), true );

		// Enforce invariant: staged proposals MUST always carry pending approval_status.
		if ( $is_staged && 'pending' !== ( $writer_item['approval_status'] ?? null ) ) {
			$status    = 'failed';
			$is_staged = false;
			$code      = 'non_pending_proposal_blocked';
			$message   = 'Proposal writer returned a non-pending approval status.';
		} else {
			$code    = isset( $writer_item['code'] ) && is_string( $writer_item['code'] ) && '' !== $writer_item['code'] ? $writer_item['code'] : ( $is_staged ? null : $fallback_code );
			$message = $this->safe_writer_item_message( $status, $code );
		}

		$public_projection = null;
		if ( $is_staged && isset( $writer_item['public_projection'] ) && is_array( $writer_item['public_projection'] ) ) {
			$proj = $writer_item['public_projection'];
			unset( $proj['approved_price'], $proj['effective_from_utc'] );
			$public_projection = function_exists( 'sp_price_public_projection' )
				? sp_price_public_projection( $proj )
				: $proj;
		}

		$errors = array();
		if ( isset( $writer_item['errors'] ) && is_array( $writer_item['errors'] ) ) {
			foreach ( $writer_item['errors'] as $err ) {
				if ( is_array( $err ) && isset( $err['code'], $err['field'] ) && is_string( $err['code'] ) && is_string( $err['field'] ) ) {
					$errors[] = array(
						'code'  => $err['code'],
						'field' => $err['field'],
					);
				}
			}
		}

		$warnings = array();
		if ( isset( $writer_item['warnings'] ) && is_array( $writer_item['warnings'] ) ) {
			foreach ( $writer_item['warnings'] as $w ) {
				if ( is_string( $w ) && 1 === preg_match( '/^[a-z0-9_:-]{1,128}$/D', $w ) ) {
					$warnings[] = $w;
				}
			}
		}

		return array(
			'index'             => $index,
			'status'            => $status,
			'code'              => $code,
			'message'           => $message,
			'proposal_id'       => isset( $writer_item['proposal_id'] ) && is_int( $writer_item['proposal_id'] ) && $writer_item['proposal_id'] > 0 ? $writer_item['proposal_id'] : null,
			'approval_status'   => $is_staged ? 'pending' : ( isset( $writer_item['approval_status'] ) && is_string( $writer_item['approval_status'] ) ? $writer_item['approval_status'] : null ),
			'proposal_scope'    => $desc['proposal_scope'],
			'compatibility_key' => $desc['compatibility_key'],
			'variant_id'        => $desc['variant_id'],
			'variant_name_fa'   => $desc['variant_name_fa'],
			'brand_id'          => $desc['brand_id'],
			'brand_name'        => $desc['brand_name'],
			'geographic_scope'  => $desc['geographic_scope'],
			'proposed_price'    => $is_staged && isset( $writer_item['proposed_price'] ) && is_string( $writer_item['proposed_price'] ) ? $writer_item['proposed_price'] : null,
			'recommended_rank'  => $desc['recommended_rank'],
			'confidence'        => $desc['confidence'],
			'needs_review'      => $desc['needs_review'],
			'sample_count'      => $desc['sample_count'],
			'source_count'      => $desc['source_count'],
			'public_projection' => $public_projection,
			'errors'            => $errors,
			'warnings'          => array_values( array_unique( $warnings ) ),
		);
	}

	/**
	 * @param array<string,array<string,mixed>> $variant_summaries
	 * @param array<string,mixed>               $desc
	 * @param array<string,mixed>               $outcome
	 */
	private function apply_outcome_to_variant_summary(
		array &$variant_summaries,
		array $desc,
		array $outcome
	): void {
		$ck = $desc['compatibility_key'];
		if ( ! isset( $variant_summaries[ $ck ] ) ) {
			return;
		}
		if ( 'reference' === $desc['proposal_scope'] ) {
			$variant_summaries[ $ck ]['reference_status']         = $outcome['status'];
			$variant_summaries[ $ck ]['reference_proposal_id']    = $outcome['proposal_id'];
			$variant_summaries[ $ck ]['proposed_reference_price'] = $outcome['proposed_price'];
		} else {
			$bid = $desc['brand_id'];
			$variant_summaries[ $ck ]['brand_statuses'][ $bid ] = array(
				'status'         => $outcome['status'],
				'code'           => $outcome['code'],
				'proposal_id'    => $outcome['proposal_id'],
				'proposed_price' => $outcome['proposed_price'],
			);
		}
	}

	/**
	 * Determine overall pipeline completion state, ensuring partial processing is never reported as complete success.
	 *
	 * @param array<string,int>   $counts
	 * @param array<string,mixed> $write_outcome
	 * @return array{ok:bool, status:string, code:?string, message:string, is_complete:bool}
	 */
	private function resolve_pipeline_verdict( array $counts, array $write_outcome ): array {
		$staged_count  = $counts['inserted'] + $counts['duplicate'];
		$problem_count = $counts['failed'] + $counts['conflict'] + $counts['rejected'] + $counts['skipped_variants'] + $counts['skipped_brands'];
		$rolled_back   = ! empty( $write_outcome['any_rolled_back'] );
		$primary_code  = $write_outcome['primary_code'];

		if ( $staged_count > 0 && 0 === $problem_count && ! $rolled_back ) {
			$msg = ( 0 === $counts['inserted'] )
				? 'All eligible pending price proposals already existed identically.'
				: 'All eligible reference and brand price proposals were staged as pending.';
			return array(
				'ok'          => true,
				'status'      => 'completed',
				'code'        => null,
				'message'     => $msg,
				'is_complete' => true,
			);
		}

		if ( $staged_count > 0 ) {
			if ( $counts['failed'] > 0 || $rolled_back ) {
				$code = $primary_code ?? 'partial_database_failure';
			} elseif ( $counts['conflict'] > 0 ) {
				$code = $primary_code ?? 'partial_proposal_conflicts';
			} elseif ( $counts['rejected'] > 0 ) {
				$code = $primary_code ?? 'partial_proposals_rejected';
			} elseif ( $counts['skipped_variants'] > 0 ) {
				$code = 'partial_variants_unpriced';
			} else {
				$code = 'partial_brands_ineligible';
			}
			return array(
				'ok'          => false,
				'status'      => 'partial',
				'code'        => $code,
				'message'     => 'Pipeline processed only a subset of variants or proposals; partial results are not complete.',
				'is_complete' => false,
			);
		}

		if ( $counts['failed'] > 0 ) {
			$f_code   = $primary_code ?? 'database_error';
			$f_status = in_array( $f_code, array( 'run_not_completed', 'run_not_found' ), true ) ? 'rejected' : 'failed';
			return array(
				'ok'          => false,
				'status'      => $f_status,
				'code'        => $f_code,
				'message'     => 'Proposal storage failed; no proposals were persisted.',
				'is_complete' => false,
			);
		}

		if ( $counts['conflict'] > 0 ) {
			return array(
				'ok'          => false,
				'status'      => 'conflict',
				'code'        => $primary_code ?? 'conflicting_proposals',
				'message'     => 'Proposals conflicted with existing reviewed or non-identical database records.',
				'is_complete' => false,
			);
		}

		return array(
			'ok'          => false,
			'status'      => 'rejected',
			'code'        => $primary_code ?? 'all_proposals_rejected',
			'message'     => 'All candidate proposals were rejected during validation.',
			'is_complete' => false,
		);
	}

	/**
	 * @param array<string,mixed>               $aggregation
	 * @param array<string,array<string,mixed>> $skipped_variants
	 */
	private function determine_no_proposals_code(
		int $obs_read_count,
		array $aggregation,
		array $skipped_variants
	): string {
		if ( 0 === $obs_read_count ) {
			return 'no_observations';
		}
		$review_holds = isset( $aggregation['review_observations'] ) && is_array( $aggregation['review_observations'] )
			? count( $aggregation['review_observations'] )
			: 0;
		if ( ! empty( $skipped_variants ) || $review_holds > 0 ) {
			return 'insufficient_evidence';
		}
		return 'absent_valid_prices';
	}

	private function no_proposals_message( string $code ): string {
		return match ( $code ) {
			'no_observations'       => 'No stored observations were found for this completed run and ingredient.',
			'insufficient_evidence' => 'Observations were held for review or lacked sufficient brand evidence to form a reference price.',
			default                 => 'No valid available regular-priced observations survived to produce pending proposals.',
		};
	}

	private function classify_retrieval_failure_status( string $reader_status, string $code ): string {
		if ( 'incomplete' === $reader_status || 'safety_limit_exceeded' === $code ) {
			return 'incomplete';
		}
		if ( in_array( $code, array( 'run_not_completed', 'run_not_found', 'invalid_run_id', 'invalid_ingredient_key', 'unknown_ingredient_key', 'invalid_safety_limit', 'invalid_page_size', 'invalid_ingredients_catalog' ), true ) ) {
			return 'rejected';
		}
		return 'failed';
	}

	private function safe_retrieval_failure_message( string $code ): string {
		return match ( $code ) {
			'run_not_completed'           => 'Proposals can only be generated for completed collection runs.',
			'run_not_found'               => 'Collection run does not exist.',
			'safety_limit_exceeded'       => 'Observation count exceeds configured safety_limit; refusing to aggregate incomplete retrieval.',
			'concurrent_run_modification' => 'Collection run state changed during paginated observation retrieval.',
			'unknown_ingredient_key'      => 'ingredient_key does not exist in Soodpaz catalog.',
			'invalid_ingredient_key'      => 'Malformed ingredient_key.',
			'invalid_run_id'              => 'run_id must be a positive integer.',
			default                       => 'Observation retrieval failed before aggregation could run.',
		};
	}

	private function safe_writer_item_message( string $status, ?string $code ): string {
		return match ( $status ) {
			'inserted'  => 'Pending price proposal inserted.',
			'duplicate' => 'Identical pending proposal already exists.',
			'conflict'  => 'proposal_already_reviewed' === $code
				? 'Existing proposal has already been reviewed and was left untouched.'
				: 'Conflicting proposal detected; existing record was not overwritten.',
			'rejected'  => 'Proposal failed validation or run constraint check.',
			default     => 'Database or transaction error prevented proposal persistence.',
		};
	}

	/**
	 * @param array<string,mixed> $retrieval
	 * @return array{observations_read:int, pages_read:int, safety_limit:int, is_complete:bool}
	 */
	private function build_retrieval_summary( array $retrieval, int $fallback_safety_limit ): array {
		$pag = isset( $retrieval['pagination'] ) && is_array( $retrieval['pagination'] ) ? $retrieval['pagination'] : array();
		return array(
			'observations_read' => isset( $pag['returned'] ) && is_int( $pag['returned'] ) ? max( 0, $pag['returned'] ) : 0,
			'pages_read'        => isset( $pag['pages_read'] ) && is_int( $pag['pages_read'] ) ? max( 0, $pag['pages_read'] ) : 0,
			'safety_limit'      => isset( $pag['safety_limit'] ) && is_int( $pag['safety_limit'] ) ? $pag['safety_limit'] : $fallback_safety_limit,
			'is_complete'       => ! empty( $retrieval['is_complete'] ) && ! empty( $retrieval['ok'] ),
		);
	}

	/**
	 * Build a public-safe summary of `sp_aggregate_variant_prices()` output without exposing
	 * `audit`, `excluded_observations`, `review_observations`, `samples`, or `source_prices`.
	 *
	 * @param array<string,mixed> $aggregation
	 * @return array<string,mixed>
	 */
	private function build_aggregation_summary(
		array $aggregation,
		int $priced_variant_count,
		int $unpriced_variant_count
	): array {
		$conf = isset( $aggregation['confidence'] ) && is_string( $aggregation['confidence'] ) && in_array( $aggregation['confidence'], array( 'high', 'medium', 'low' ), true )
			? $aggregation['confidence']
			: 'low';

		return array(
			'variant_count'          => isset( $aggregation['variant_count'] ) && is_int( $aggregation['variant_count'] ) ? max( 0, $aggregation['variant_count'] ) : 0,
			'priced_variant_count'   => $priced_variant_count,
			'unpriced_variant_count' => $unpriced_variant_count,
			'valid_sample_count'     => isset( $aggregation['valid_sample_count'] ) && is_int( $aggregation['valid_sample_count'] ) ? max( 0, $aggregation['valid_sample_count'] ) : 0,
			'source_count'           => isset( $aggregation['source_count'] ) && is_int( $aggregation['source_count'] ) ? max( 0, $aggregation['source_count'] ) : 0,
			'excluded_count'         => isset( $aggregation['excluded_observations'] ) && is_array( $aggregation['excluded_observations'] ) ? count( $aggregation['excluded_observations'] ) : 0,
			'review_hold_count'      => isset( $aggregation['review_observations'] ) && is_array( $aggregation['review_observations'] ) ? count( $aggregation['review_observations'] ) : 0,
			'confidence'             => $conf,
			'needs_review'           => ! array_key_exists( 'needs_review', $aggregation ) || ! empty( $aggregation['needs_review'] ),
			'review_reasons'         => $this->sanitize_reason_list( $aggregation['review_reasons'] ?? array() ),
			'oldest_observation'     => isset( $aggregation['oldest_observation'] ) && is_string( $aggregation['oldest_observation'] ) ? $aggregation['oldest_observation'] : null,
			'latest_observation'     => isset( $aggregation['latest_observation'] ) && is_string( $aggregation['latest_observation'] ) ? $aggregation['latest_observation'] : null,
		);
	}

	/**
	 * @param mixed $reasons
	 * @return array<int,string>
	 */
	private function sanitize_reason_list( $reasons ): array {
		if ( ! is_array( $reasons ) ) {
			return array();
		}
		$clean = array();
		foreach ( $reasons as $r ) {
			if ( is_string( $r ) ) {
				$trim = trim( $r );
				if ( '' !== $trim && 1 === preg_match( '/^[a-z0-9][a-z0-9_:-]{0,127}$/D', $trim ) ) {
					$clean[ $trim ] = true;
				}
			}
		}
		return array_keys( $clean );
	}

	/**
	 * @param mixed $brand_ids
	 * @return array<int,string>
	 */
	private function sanitize_recommended_brand_ids( $brand_ids ): array {
		if ( ! is_array( $brand_ids ) ) {
			return array();
		}
		$out = array();
		foreach ( $brand_ids as $bid ) {
			if ( is_string( $bid ) ) {
				$clean = strtolower( trim( $bid ) );
				if ( '' !== $clean && 1 === preg_match( '/^[a-z0-9][a-z0-9_-]{0,63}$/D', $clean ) && ! isset( $out[ $clean ] ) ) {
					$out[ $clean ] = true;
					if ( count( $out ) >= 3 ) {
						break;
					}
				}
			}
		}
		return array_keys( $out );
	}

	private function format_positive_decimal_16_2( $raw_value ): ?string {
		if ( is_bool( $raw_value ) || null === $raw_value || is_array( $raw_value ) || is_object( $raw_value ) ) {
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
			if ( '' === $trim || 1 !== preg_match( '/^\+?[0-9]+(?:\.[0-9]+)?$/D', $trim ) ) {
				return null;
			}
		}
		$formatted = sp_price_format_decimal( $raw_value, 2, false );
		if ( null === $formatted || 1 === preg_match( '/^0(?:\.0+)?$/D', $formatted ) ) {
			return null;
		}
		$parts = explode( '.', $formatted, 2 );
		return strlen( $parts[0] ) <= 14 ? $formatted : null;
	}

	private function normalize_explicit_utc( $raw ): ?string {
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
		if ( null === $utc || 1 !== preg_match( '/^(19[7-9][0-9]|20[0-9]{2}|2100)-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $utc ) ) {
			return null;
		}
		return $utc;
	}

	/**
	 * @param array<string,mixed>|null $retrieval_summary
	 * @param array<string,mixed>|null $aggregation_summary
	 * @return array<string,mixed>
	 */
	private function abort_response(
		int $run_id,
		?string $run_status,
		string $ingredient_key,
		string $unit,
		string $geographic_scope,
		string $status,
		string $code,
		string $message,
		?array $retrieval_summary = null,
		?array $aggregation_summary = null
	): array {
		return $this->build_final_response(
			false,
			$status,
			$code,
			$message,
			false,
			$run_id,
			$run_status,
			$ingredient_key,
			$unit,
			$geographic_scope,
			$retrieval_summary ?? array(
				'observations_read' => 0,
				'pages_read'        => 0,
				'safety_limit'      => self::DEFAULT_SAFETY_LIMIT,
				'is_complete'       => false,
			),
			$aggregation_summary,
			array(
				'eligible'         => 0,
				'inserted'         => 0,
				'duplicate'        => 0,
				'conflict'         => 0,
				'rejected'         => 0,
				'failed'           => 0,
				'skipped_variants' => 0,
				'skipped_brands'   => 0,
			),
			array(),
			array(),
			array()
		);
	}

	/**
	 * @param array<string,mixed>               $retrieval_summary
	 * @param array<string,mixed>|null          $aggregation_summary
	 * @param array<string,int>                 $counts
	 * @param array<int,array<string,mixed>>    $proposals
	 * @param array<string,array<string,mixed>> $variants
	 * @param array<string,array<string,mixed>> $skipped_variants
	 * @return array<string,mixed>
	 */
	private function build_final_response(
		bool $ok,
		string $status,
		?string $code,
		string $message,
		bool $is_complete,
		int $run_id,
		?string $run_status,
		string $ingredient_key,
		string $unit,
		string $geographic_scope,
		array $retrieval_summary,
		?array $aggregation_summary,
		array $counts,
		array $proposals,
		array $variants,
		array $skipped_variants
	): array {
		return array(
			'ok'               => $ok,
			'status'           => $status,
			'code'             => $code,
			'message'          => $message,
			'is_complete'      => $is_complete,
			'run_id'           => $run_id,
			'run_status'       => $run_status,
			'ingredient_key'   => $ingredient_key,
			'unit'             => $unit,
			'geographic_scope' => $geographic_scope,
			'retrieval'        => $retrieval_summary,
			'aggregation'      => $aggregation_summary,
			'counts'           => $counts,
			'proposals'        => $proposals,
			'variants'         => $variants,
			'skipped_variants' => $skipped_variants,
		);
	}
}
