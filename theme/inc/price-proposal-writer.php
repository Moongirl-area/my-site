<?php
/**
 * Soodpaz Phase 7.2B — Transactional Pending Price Proposal Writer.
 *
 * Target path: theme/inc/price-proposal-writer.php
 *
 * Atomically persists validated pending variant reference-price and per-brand price
 * proposals for completed collection runs without overwriting conflicting proposals,
 * altering reviewed records, or interfering with external caller transactions.
 *
 * @package Soodpaz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'sp_price_schema_tables' ) && file_exists( __DIR__ . '/price-schema.php' ) ) {
	require_once __DIR__ . '/price-schema.php';
}

if ( ! class_exists( 'SP_Price_Proposal_Validator' ) && file_exists( __DIR__ . '/price-proposal-validator.php' ) ) {
	require_once __DIR__ . '/price-proposal-validator.php';
}

final class SP_Price_Proposal_Writer {

	public const DEFAULT_BATCH_SIZE = 100;
	public const MAX_BATCH_SIZE     = 250;

	private const ALLOWED_SOURCES = array(
		'digikala_fresh' => true,
		'snapp_market'   => true,
	);

	private const SAFE_ERROR_FIELDS = array(
		'proposal'                => true,
		'run_id'                  => true,
		'proposal_hash'           => true,
		'proposal_scope'          => true,
		'ingredient_key'          => true,
		'brand_id'                => true,
		'brand_name'              => true,
		'variant_id'              => true,
		'compatibility_key'       => true,
		'compatibility_hash'      => true,
		'variant_name_fa'         => true,
		'geographic_scope'        => true,
		'unit'                    => true,
		'proposed_price'          => true,
		'exact_price'             => true,
		'min_price'               => true,
		'max_price'               => true,
		'previous_approved_price' => true,
		'change_ratio'            => true,
		'sample_count'            => true,
		'source_count'            => true,
		'recommended_rank'        => true,
		'confidence'              => true,
		'needs_review'            => true,
		'approval_status'         => true,
		'approved_price'          => true,
		'reviewed_by'             => true,
		'reviewed_at_utc'         => true,
		'oldest_observed_at_utc'  => true,
		'latest_observed_at_utc'  => true,
		'created_at_utc'          => true,
		'attributes_json'         => true,
		'review_reasons_json'     => true,
		'variants'                => true,
		'variant_count'           => true,
		'brands'                  => true,
		'context'                 => true,
		'ingredients'             => true,
		'aggregation'             => true,
		'schema'                  => true,
	);

	/**
	 * Schema-approved insertable columns of `sp_price_proposals` in exact DDL order.
	 *
	 * @var array<string,string>
	 */
	private const INSERT_COLUMNS = array(
		'run_id'                  => 'int_pos',
		'proposal_hash'           => 'hash',
		'proposal_scope'          => 'scope',
		'ingredient_key'          => 'string_req',
		'brand_id'                => 'string',
		'brand_name'              => 'string',
		'variant_id'              => 'string_req',
		'compatibility_key'       => 'string_req',
		'compatibility_hash'      => 'hash',
		'variant_name_fa'         => 'string_req',
		'geographic_scope'        => 'string_req',
		'unit'                    => 'string_req',
		'proposed_price'          => 'decimal_16_2',
		'exact_price'             => 'decimal_18_6',
		'min_price'               => 'nullable_decimal_18_6',
		'max_price'               => 'nullable_decimal_18_6',
		'previous_approved_price' => 'nullable_decimal_16_2',
		'change_ratio'            => 'nullable_signed_decimal_10_6',
		'sample_count'            => 'uint32_pos',
		'source_count'            => 'uint16_pos',
		'recommended_rank'        => 'nullable_rank',
		'confidence'              => 'confidence',
		'needs_review'            => 'flag',
		'approval_status'         => 'pending_only',
		'approved_price'          => 'must_be_null',
		'reviewed_by'             => 'must_be_null',
		'reviewed_at_utc'         => 'must_be_null',
		'oldest_observed_at_utc'  => 'nullable_datetime',
		'latest_observed_at_utc'  => 'nullable_datetime',
		'created_at_utc'          => 'datetime',
		'attributes_json'         => 'nullable_json_64k',
		'review_reasons_json'     => 'nullable_json_64k',
		'audit_json'              => 'nullable_json_256k',
	);

	private const SELECT_EXISTING_COLUMNS = 'id, run_id, proposal_hash, proposal_scope, ingredient_key, brand_id, brand_name, variant_id, compatibility_key, compatibility_hash, variant_name_fa, geographic_scope, unit, proposed_price, exact_price, min_price, max_price, previous_approved_price, change_ratio, sample_count, source_count, recommended_rank, confidence, needs_review, approval_status, approved_price, reviewed_by, reviewed_at_utc, oldest_observed_at_utc, latest_observed_at_utc, created_at_utc, attributes_json, review_reasons_json, audit_json';

	private object $db;
	private SP_Price_Proposal_Validator $validator;
	private ?string $prefix_override;
	private int $default_batch_size;
	private bool $in_local_tx  = false;
	private int $connection_id = 0;

	public function __construct(
		?object $db = null,
		?SP_Price_Proposal_Validator $validator = null,
		?string $prefix_override = null,
		int $default_batch_size = self::DEFAULT_BATCH_SIZE
	) {
		$resolved = $db ?? ( $GLOBALS['wpdb'] ?? null );
		if (
			! is_object( $resolved )
			|| ! method_exists( $resolved, 'prepare' )
			|| ! method_exists( $resolved, 'query' )
			|| ! method_exists( $resolved, 'get_var' )
			|| ! method_exists( $resolved, 'get_row' )
			|| ! method_exists( $resolved, 'get_results' )
		) {
			throw new InvalidArgumentException( 'A valid $wpdb-compatible database object is required.' );
		}
		if ( $default_batch_size < 1 || $default_batch_size > self::MAX_BATCH_SIZE ) {
			throw new InvalidArgumentException( 'default_batch_size must be between 1 and ' . self::MAX_BATCH_SIZE . '.' );
		}
		if ( null === $validator && ! class_exists( 'SP_Price_Proposal_Validator' ) ) {
			throw new RuntimeException( 'SP_Price_Proposal_Validator is required.' );
		}

		$this->db                 = $resolved;
		$this->validator          = $validator ?? new SP_Price_Proposal_Validator();
		$this->prefix_override    = $prefix_override;
		$this->default_batch_size = $default_batch_size;
	}

	/**
	 * Validate and persist one pending variant reference-price proposal for a completed run.
	 *
	 * @param int                 $run_id            Completed collection run ID.
	 * @param array<string,mixed> $aggregation       Output of `sp_aggregate_variant_prices()`.
	 * @param string              $compatibility_key Target variant compatibility key.
	 * @param array<string,mixed> $context           Validation context (requires `created_at_utc`, `created_at`, or `now`).
	 * @return array<string,mixed>
	 */
	public function insert_reference_proposal(
		int $run_id,
		array $aggregation,
		string $compatibility_key,
		array $context = array()
	): array {
		$options   = ! empty( $context['external_transaction'] ) ? array( 'external_transaction' => true ) : array();
		$clean_ctx = $this->strip_internal_ctx_keys( $context );
		$batch     = $this->execute_batch(
			$run_id,
			array( 0 => $aggregation ),
			$options,
			fn(): array => $this->validator->validate_reference_proposal( $run_id, $aggregation, $compatibility_key, $clean_ctx )
		);
		return $this->extract_single_result( $run_id, $batch );
	}

	/**
	 * Validate and persist one pending individual brand-price proposal for a completed run.
	 *
	 * @param int                 $run_id            Completed collection run ID.
	 * @param array<string,mixed> $aggregation       Output of `sp_aggregate_variant_prices()`.
	 * @param string              $compatibility_key Target variant compatibility key.
	 * @param string              $brand_id          Canonical brand identifier.
	 * @param array<string,mixed> $context           Validation context (requires `created_at_utc`, `created_at`, or `now`).
	 * @return array<string,mixed>
	 */
	public function insert_brand_proposal(
		int $run_id,
		array $aggregation,
		string $compatibility_key,
		string $brand_id,
		array $context = array()
	): array {
		$options   = ! empty( $context['external_transaction'] ) ? array( 'external_transaction' => true ) : array();
		$clean_ctx = $this->strip_internal_ctx_keys( $context );
		$batch     = $this->execute_batch(
			$run_id,
			array( 0 => $aggregation ),
			$options,
			fn(): array => $this->validator->validate_brand_proposal( $run_id, $aggregation, $compatibility_key, $brand_id, $clean_ctx )
		);
		return $this->extract_single_result( $run_id, $batch );
	}

	/**
	 * Unified single-proposal storage entrypoint matching `SP_Price_Proposal_Validator::validate()`.
	 *
	 * @param int                 $run_id                       Completed collection run ID.
	 * @param array<string,mixed> $aggregation_or_proposal      Aggregation output or single-variant proposal structure.
	 * @param string|array        $compatibility_key_or_context Compatibility key string or context array.
	 * @param string|null         $brand_id                     Brand ID for `'brand'` scope, or null for `'reference'`.
	 * @param array<string,mixed> $context                      Optional validation context.
	 * @return array<string,mixed>
	 */
	public function insert_proposal(
		int $run_id,
		array $aggregation_or_proposal,
		string|array $compatibility_key_or_context = array(),
		?string $brand_id = null,
		array $context = array()
	): array {
		$ext_tx = ( is_array( $compatibility_key_or_context ) && ! empty( $compatibility_key_or_context['external_transaction'] ) )
			|| ! empty( $context['external_transaction'] );
		$options = $ext_tx ? array( 'external_transaction' => true ) : array();

		$clean_third = is_array( $compatibility_key_or_context )
			? $this->strip_internal_ctx_keys( $compatibility_key_or_context )
			: $compatibility_key_or_context;
		$clean_ctx   = $this->strip_internal_ctx_keys( $context );

		$batch = $this->execute_batch(
			$run_id,
			array( 0 => $aggregation_or_proposal ),
			$options,
			fn(): array => $this->validator->validate( $run_id, $aggregation_or_proposal, $clean_third, $brand_id, $clean_ctx )
		);
		return $this->extract_single_result( $run_id, $batch );
	}

	/**
	 * Prevalidate and atomically persist a bounded batch of pending proposals for a completed run.
	 *
	 * Preserves original input indexes across `results` and `indexes`.
	 *
	 * @param int                     $run_id  Completed collection run ID.
	 * @param array<int|string,mixed> $items   Proposal descriptors or direct single-variant payloads.
	 * @param array<string,mixed>     $options Optional `batch_size` (1..250), `context`, `external_transaction`.
	 * @return array<string,mixed>
	 */
	public function insert_proposals_batch( int $run_id, array $items, array $options = array() ): array {
		return $this->execute_batch( $run_id, $items, $options, null );
	}

	/**
	 * @param int                     $run_id
	 * @param array<int|string,mixed> $items
	 * @param array<string,mixed>     $options
	 * @param Closure|null            $single_validator
	 * @return array<string,mixed>
	 */
	private function execute_batch(
		int $run_id,
		array $items,
		array $options,
		?Closure $single_validator
	): array {
		$total = count( $items );
		if ( $run_id <= 0 ) {
			return $this->batch_abort( $run_id, $items, 'rejected', 'invalid_run_id', 'run_id must be a positive integer.', false );
		}
		$tables = $this->resolve_tables();
		if ( null === $tables ) {
			return $this->batch_abort( $run_id, $items, 'failed', 'invalid_table_schema', 'Could not resolve validated price schema table names.', false );
		}
		$batch_limit = $this->resolve_batch_limit( $options );
		if ( null === $batch_limit ) {
			return $this->batch_abort( $run_id, $items, 'rejected', 'invalid_batch_size', 'batch_size must be an integer between 1 and ' . self::MAX_BATCH_SIZE . '.', false );
		}
		if ( 0 === $total ) {
			return $this->batch_abort( $run_id, $items, 'rejected', 'empty_batch', 'Proposal batch cannot be empty.', false );
		}
		if ( $total > $batch_limit ) {
			return $this->batch_abort( $run_id, $items, 'rejected', 'batch_size_exceeded', 'Proposal count exceeds allowed batch size limit.', false );
		}
		if ( isset( $options['context'] ) && ! is_array( $options['context'] ) ) {
			return $this->batch_abort( $run_id, $items, 'rejected', 'invalid_batch_options', 'Batch context option must be an array.', false );
		}

		// 1. Prevalidate all proposals in memory using SP_Price_Proposal_Validator before acquiring DB locks.
		$shared_ctx = $options['context'] ?? array();
		$results    = array();
		$staged     = array();

		foreach ( $items as $idx => $raw_item ) {
			$validated = null !== $single_validator
				? $single_validator()
				: $this->validate_batch_item( $run_id, $raw_item, $shared_ctx );

			if ( ! $validated['ok'] || ! is_array( $validated['row'] ) ) {
				$results[ $idx ] = $this->item_outcome(
					$idx,
					'rejected',
					$validated['code'] ?? 'validation_rejected',
					'Proposal failed validation.',
					null,
					null,
					null,
					null,
					null,
					null,
					$this->sanitize_validation_errors( $validated['errors'] ?? array(), $validated['code'] ?? 'validation_rejected' ),
					$validated['warnings'] ?? array()
				);
				continue;
			}

			$row     = $validated['row'];
			$sources = $this->extract_and_verify_row_sources( $row );
			if ( null === $sources || ! $this->verify_row_contract( $row, $run_id ) ) {
				$results[ $idx ] = $this->item_outcome(
					$idx,
					'rejected',
					'invalid_validated_row_contract',
					'Validated proposal row violated schema, DECIMAL, or pending-state contract.',
					null,
					null,
					null,
					null,
					null,
					null,
					array( array( 'code' => 'invalid_validated_row_contract', 'field' => 'proposal' ) ),
					$validated['warnings'] ?? array()
				);
				continue;
			}

			$public_projection = is_array( $validated['public_projection'] ?? null )
				? $validated['public_projection']
				: $this->validator->project_public( $row );

			$staged[ $idx ] = array(
				'row'               => $row,
				'sources'           => $sources,
				'public_projection' => $public_projection,
				'warnings'          => $validated['warnings'] ?? array(),
			);
		}

		if ( empty( $staged ) ) {
			return $this->finalize_batch_response( $run_id, $items, $results, false, 'rejected', 'all_proposals_rejected', 'All proposals failed prevalidation.' );
		}

		// 2. Reject active caller transactions so we never implicitly commit or roll back external work.
		if ( $this->in_local_tx || ! empty( $options['external_transaction'] ) || $this->has_declared_external_transaction() ) {
			$this->mark_entries_failed( $results, $staged, 'external_transaction', 'Use a separate transaction for proposal writes.' );
			return $this->finalize_batch_response( $run_id, $items, $results, false, 'failed', 'external_transaction', 'Use a separate transaction for proposal writes.' );
		}

		$committing        = false;
		$started           = false;
		$this->in_local_tx = true;

		try {
			$this->reset_db_error();
			$connection = $this->db->get_var( 'SELECT IF(@@SESSION.autocommit = 1, CONNECTION_ID(), 0)' );
			if ( '' === $this->last_db_error() && ( '0' === (string) $connection || 0 === $connection ) ) {
				$this->mark_entries_failed( $results, $staged, 'external_transaction', 'Use a separate transaction for proposal writes.' );
				return $this->finalize_batch_response( $run_id, $items, $results, false, 'failed', 'external_transaction', 'Use a separate transaction for proposal writes.' );
			}
			$this->connection_id = (int) $connection;
			// A one-shot isolation statement fails if a transaction is already open on the session,
			// preventing START TRANSACTION from implicitly committing another caller's work.
			if (
				$this->connection_id <= 0
				|| '' !== $this->last_db_error()
				|| ! $this->command( 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED' )
				|| ! $this->command( 'START TRANSACTION' )
			) {
				throw new RuntimeException();
			}
			$started = true;

			// 3. Lock the parent collection run row FOR UPDATE and require completed status.
			$locked_run = $this->lock_and_verify_completed_run( $tables['runs'], $run_id );
			if ( ! $locked_run['ok'] ) {
				$rolled  = $this->rollback();
				$code    = $rolled ? $locked_run['code'] : 'transaction_rollback_failed';
				$message = $rolled ? $locked_run['message'] : 'Rollback not confirmed.';
				$this->mark_entries_failed( $results, $staged, $code, $message );
				return $this->finalize_batch_response( $run_id, $items, $results, $rolled, 'failed', $code, $message );
			}

			// 4. Enforce locked run source & geographic constraints and detect in-batch duplicates or conflicts.
			$ing_scopes      = array();
			$conflicted_ings = array();
			$run_passed      = array();

			foreach ( $staged as $idx => $entry ) {
				$row        = $entry['row'];
				$run_filter = $this->check_run_constraints( $row, $entry['sources'], $locked_run['sources'], $locked_run['geographic_scope'] );
				if ( null !== $run_filter ) {
					$results[ $idx ] = $this->item_outcome(
						$idx,
						'rejected',
						$run_filter,
						'Proposal does not satisfy collection run source or geographic constraints.',
						null,
						null,
						$row['proposal_hash'],
						$row['proposal_scope'],
						null,
						null,
						array( array( 'code' => $run_filter, 'field' => 'source_not_in_run' === $run_filter ? 'source_count' : 'geographic_scope' ) ),
						$entry['warnings']
					);
					continue;
				}

				$ing = $row['ingredient_key'];
				if ( isset( $ing_scopes[ $ing ] ) && $ing_scopes[ $ing ] !== $row['geographic_scope'] ) {
					$conflicted_ings[ $ing ] = true;
				} else {
					$ing_scopes[ $ing ] = $row['geographic_scope'];
				}
				$run_passed[ $idx ] = $entry;
			}

			$seen_hashes       = array();
			$conflicted_hashes = array();
			$to_check          = array();

			foreach ( $run_passed as $idx => $entry ) {
				$row  = $entry['row'];
				$hash = $row['proposal_hash'];

				if ( isset( $conflicted_ings[ $row['ingredient_key'] ] ) ) {
					$results[ $idx ] = $this->item_outcome(
						$idx,
						'conflict',
						'geographic_scope_conflict',
						'Batch mixes different geographic scopes for the same ingredient.',
						null,
						null,
						$hash,
						$row['proposal_scope'],
						null,
						null,
						array( array( 'code' => 'geographic_scope_conflict', 'field' => 'geographic_scope' ) ),
						$entry['warnings']
					);
					continue;
				}

				if ( isset( $conflicted_hashes[ $hash ] ) ) {
					$results[ $idx ] = $this->item_outcome(
						$idx,
						'conflict',
						'conflicting_proposal_in_batch',
						'Conflicting proposal with identical proposal_hash in batch.',
						null,
						null,
						$hash,
						$row['proposal_scope'],
						null,
						null,
						array( array( 'code' => 'conflicting_proposal_in_batch', 'field' => 'proposal_hash' ) ),
						$entry['warnings']
					);
					continue;
				}

				if ( isset( $seen_hashes[ $hash ] ) ) {
					$first_idx   = $seen_hashes[ $hash ];
					$first_entry = $to_check[ $first_idx ];

					if ( $this->proposals_are_equivalent( $first_entry['row'], $row ) ) {
						$results[ $idx ] = $this->item_outcome(
							$idx,
							'duplicate',
							'duplicate_in_batch',
							'Identical pending proposal already present in batch.',
							null,
							'pending',
							$hash,
							$row['proposal_scope'],
							$row['proposed_price'],
							$entry['public_projection'],
							array(),
							$entry['warnings']
						);
						continue;
					}

					$conflicted_hashes[ $hash ] = true;
					unset( $to_check[ $first_idx ] );
					$this->mark_hash_conflict_in_batch( $results, $first_idx, $first_entry, $hash );
					$results[ $idx ] = $this->item_outcome(
						$idx,
						'conflict',
						'conflicting_proposal_in_batch',
						'Conflicting proposal with identical proposal_hash in batch.',
						null,
						null,
						$hash,
						$row['proposal_scope'],
						null,
						null,
						array( array( 'code' => 'conflicting_proposal_in_batch', 'field' => 'proposal_hash' ) ),
						$entry['warnings']
					);
					continue;
				}

				$seen_hashes[ $hash ] = $idx;
				$to_check[ $idx ]     = $entry;
			}

			if ( empty( $to_check ) ) {
				if ( ! $this->rollback() ) {
					$this->mark_entries_failed( $results, $staged, 'transaction_rollback_failed', 'Transaction cleanup failed.' );
					return $this->finalize_batch_response( $run_id, $items, $results, false, 'failed', 'transaction_rollback_failed', 'Transaction cleanup failed.' );
				}
				$has_conflict = $this->results_have_status( $results, 'conflict' );
				return $this->finalize_batch_response(
					$run_id,
					$items,
					$results,
					false,
					$has_conflict ? 'conflict' : 'rejected',
					$has_conflict ? 'conflicting_proposals' : 'all_proposals_rejected',
					$has_conflict ? 'No proposals persisted due to conflicts.' : 'No proposals satisfied run constraints.'
				);
			}

			// 5. Lock matching database proposals FOR UPDATE to deduplicate retries and block overwrites.
			$lookup_hashes = array();
			foreach ( $to_check as $entry ) {
				$lookup_hashes[] = $entry['row']['proposal_hash'];
			}

			$existing = $this->fetch_existing_proposals_for_update( $tables['proposals'], $lookup_hashes );
			if ( ! $existing['ok'] ) {
				throw new RuntimeException();
			}

			$to_insert = array();
			foreach ( $to_check as $idx => $entry ) {
				$row  = $entry['row'];
				$hash = $row['proposal_hash'];

				if ( array_key_exists( $hash, $existing['rows'] ) ) {
					$cmp = $this->compare_with_existing_proposal( $row, $existing['rows'][ $hash ] );
					if ( 'duplicate' === $cmp['status'] ) {
						$results[ $idx ] = $this->item_outcome(
							$idx,
							'duplicate',
							'duplicate_in_database',
							'Identical pending proposal already exists in database.',
							$cmp['proposal_id'],
							'pending',
							$hash,
							$row['proposal_scope'],
							$row['proposed_price'],
							$entry['public_projection'],
							array(),
							$entry['warnings']
						);
						$this->propagate_duplicate_id( $results, $hash, $cmp['proposal_id'] );
					} else {
						$results[ $idx ] = $this->item_outcome(
							$idx,
							'conflict',
							$cmp['code'],
							$cmp['message'],
							$cmp['proposal_id'],
							$cmp['approval_status'],
							$hash,
							$row['proposal_scope'],
							null,
							null,
							array( array( 'code' => $cmp['code'], 'field' => $cmp['field'] ) ),
							$entry['warnings']
						);
						$this->convert_batch_duplicates_to_conflict( $results, $hash, $cmp['code'], $cmp['message'], $cmp['proposal_id'], $cmp['approval_status'], $cmp['field'] );
					}
					continue;
				}

				$to_insert[ $idx ] = $entry;
			}

			if ( empty( $to_insert ) ) {
				if ( ! $this->rollback() ) {
					throw new RuntimeException();
				}
			} else {
				// 6. Insert novel pending proposals preserving SQL NULLs and exact DECIMAL strings.
				foreach ( $to_insert as $idx => $entry ) {
					$row = $entry['row'];
					$ins = $this->execute_row_insert( $tables['proposals'], $row );
					if ( ! $ins['ok'] ) {
						throw new RuntimeException();
					}
					$results[ $idx ] = $this->item_outcome(
						$idx,
						'inserted',
						null,
						'Pending price proposal inserted.',
						$ins['insert_id'],
						'pending',
						$row['proposal_hash'],
						$row['proposal_scope'],
						$row['proposed_price'],
						$entry['public_projection'],
						array(),
						$entry['warnings']
					);
					$this->propagate_duplicate_id( $results, $row['proposal_hash'], $ins['insert_id'] );
				}

				// 7. Commit transaction and verify connection continuity so lost commits never masquerade as durable.
				$committing = true;
				if ( ! $this->command( 'COMMIT' ) || ! $this->same_connection() ) {
					throw new RuntimeException();
				}
			}
		} catch ( Throwable $error ) {
			$clean  = $started && $this->rollback();
			$rolled = $clean && ! $committing;
			$code   = ! $started ? 'transaction_start_failed' : 'database_error';
			if ( $committing ) {
				$code = 'commit_outcome_unknown';
			} elseif ( $started && ! $clean ) {
				$code = 'transaction_rollback_failed';
			}
			$message = $rolled
				? 'Proposal writes rolled back.'
				: 'Proposal write not confirmed. Verify transaction state before retrying.';
			$failed_entries = $staged;
			foreach ( $failed_entries as $idx => $entry ) {
				if ( 'rejected' === ( $results[ $idx ]['status'] ?? '' ) ) {
					unset( $failed_entries[ $idx ] );
				}
			}
			$this->mark_entries_failed( $results, $failed_entries, $code, $message );
			return $this->finalize_batch_response( $run_id, $items, $results, $rolled, 'failed', $code, $message );
		} finally {
			$this->in_local_tx   = false;
			$this->connection_id = 0;
		}

		$has_persisted = $this->results_have_status( $results, 'inserted' ) || $this->results_have_status( $results, 'duplicate' );
		$has_conflict  = $this->results_have_status( $results, 'conflict' );
		$has_rejected  = $this->results_have_status( $results, 'rejected' );

		if ( ! $has_persisted ) {
			return $this->finalize_batch_response(
				$run_id,
				$items,
				$results,
				false,
				$has_conflict ? 'conflict' : 'rejected',
				$has_conflict ? 'conflicting_proposals' : 'all_proposals_rejected',
				$has_conflict ? 'Batch completed with proposal conflicts; no records inserted.' : 'All proposals were rejected.'
			);
		}

		$is_partial = $has_conflict || $has_rejected;
		return $this->finalize_batch_response(
			$run_id,
			$items,
			$results,
			false,
			$is_partial ? 'partial' : 'completed',
			null,
			$is_partial ? 'Batch processed with conflicts or validation rejections.' : 'Pending proposals stored.'
		);
	}
private function strip_internal_ctx_keys( array $context ): array {
		unset( $context['external_transaction'] );
		return $context;
	}

	private function resolve_tables(): ?array {
		if ( ! function_exists( 'sp_price_schema_tables' ) ) {
			return null;
		}
		try {
			$tables = sp_price_schema_tables( $this->db, $this->prefix_override );
		} catch ( Throwable $e ) {
			return null;
		}
		$runs      = $tables['runs'] ?? '';
		$proposals = $tables['proposals'] ?? '';
		return (
			is_string( $runs )
			&& is_string( $proposals )
			&& 1 === preg_match( '/^[A-Za-z0-9_]+$/D', $runs )
			&& 1 === preg_match( '/^[A-Za-z0-9_]+$/D', $proposals )
		)
			? array( 'runs' => $runs, 'proposals' => $proposals )
			: null;
	}

	private function resolve_batch_limit( array $options ): ?int {
		if ( ! array_key_exists( 'batch_size', $options ) || null === $options['batch_size'] ) {
			return $this->default_batch_size;
		}
		return ( is_int( $options['batch_size'] ) && $options['batch_size'] >= 1 && $options['batch_size'] <= self::MAX_BATCH_SIZE )
			? $options['batch_size']
			: null;
	}

	private function validate_batch_item( int $run_id, $raw_item, array $shared_ctx ): array {
		if ( ! is_array( $raw_item ) ) {
			return array(
				'ok'       => false,
				'code'     => 'invalid_proposal_item',
				'errors'   => array( array( 'code' => 'invalid_proposal_item', 'field' => 'proposal' ) ),
				'row'      => null,
				'warnings' => array(),
			);
		}

		$is_envelope = array_key_exists( 'aggregation', $raw_item ) || array_key_exists( 'proposal', $raw_item );
		if ( $is_envelope ) {
			if ( array_key_exists( 'aggregation', $raw_item ) && array_key_exists( 'proposal', $raw_item ) ) {
				return array(
					'ok'       => false,
					'code'     => 'ambiguous_proposal_item',
					'errors'   => array( array( 'code' => 'ambiguous_proposal_item', 'field' => 'proposal' ) ),
					'row'      => null,
					'warnings' => array(),
				);
			}
			$payload = $raw_item['aggregation'] ?? $raw_item['proposal'];
			if ( ! is_array( $payload ) ) {
				return array(
					'ok'       => false,
					'code'     => 'invalid_proposal_item',
					'errors'   => array( array( 'code' => 'invalid_proposal_item', 'field' => 'proposal' ) ),
					'row'      => null,
					'warnings' => array(),
				);
			}
			if ( isset( $raw_item['context'] ) && ! is_array( $raw_item['context'] ) ) {
				return array(
					'ok'       => false,
					'code'     => 'invalid_context_payload',
					'errors'   => array( array( 'code' => 'invalid_context_payload', 'field' => 'context' ) ),
					'row'      => null,
					'warnings' => array(),
				);
			}
			$item_ctx = array_merge( $shared_ctx, $raw_item['context'] ?? array() );
			foreach ( array( 'proposal_scope', 'compatibility_key', 'brand_id', 'brand_name', 'geographic_scope', 'expected_city', 'created_at_utc', 'created_at', 'now', 'previous_approved_price', 'previous_variant_prices', 'previous_variant_brand_prices', 'recommended_rank', 'audit' ) as $k ) {
				if ( array_key_exists( $k, $raw_item ) ) {
					if ( isset( $raw_item['context'] ) && array_key_exists( $k, $raw_item['context'] ) && $raw_item['context'][ $k ] !== $raw_item[ $k ] ) {
						return array(
							'ok'       => false,
							'code'     => 'conflicting_item_context',
							'errors'   => array( array( 'code' => 'conflicting_item_context', 'field' => 'context' ) ),
							'row'      => null,
							'warnings' => array(),
						);
					}
					$item_ctx[ $k ] = $raw_item[ $k ];
				}
			}
			$clean_ctx = $this->strip_internal_ctx_keys( $item_ctx );
			return $this->validator->validate( $run_id, $payload, $clean_ctx );
		}

		$clean_ctx = $this->strip_internal_ctx_keys( $shared_ctx );
		return $this->validator->validate( $run_id, $raw_item, $clean_ctx );
	}

	/**
	 * @param mixed $errors
	 * @return array<int,array{code:string, field:string}>
	 */
	private function sanitize_validation_errors( $errors, string $fallback_code ): array {
		$safe_fallback = 1 === preg_match( '/^[a-z0-9_]{1,96}$/D', $fallback_code )
			? $fallback_code
			: 'validation_rejected';

		if ( ! is_array( $errors ) || empty( $errors ) ) {
			return array( array( 'code' => $safe_fallback, 'field' => 'proposal' ) );
		}

		$sanitized = array();
		foreach ( $errors as $err ) {
			if ( ! is_array( $err ) ) {
				continue;
			}
			$code  = isset( $err['code'] ) && is_string( $err['code'] ) && 1 === preg_match( '/^[a-z0-9_]{1,96}$/D', $err['code'] )
				? $err['code']
				: $safe_fallback;
			$field = isset( $err['field'] ) && is_string( $err['field'] ) && isset( self::SAFE_ERROR_FIELDS[ $err['field'] ] )
				? $err['field']
				: 'proposal';
			$sanitized[] = array(
				'code'  => $code,
				'field' => $field,
			);
		}

		return ! empty( $sanitized )
			? $sanitized
			: array( array( 'code' => $safe_fallback, 'field' => 'proposal' ) );
	}

	/**
	 * Extract and verify the contributing retail source slugs from `audit_json` so run-level
	 * `sources_attempted` restrictions can be enforced strictly inside the run lock.
	 *
	 * @param array<string,mixed> $row
	 * @return array<int,string>|null
	 */
	private function extract_and_verify_row_sources( array $row ): ?array {
		$audit_json = $row['audit_json'] ?? null;
		if ( ! is_string( $audit_json ) || '' === trim( $audit_json ) || strlen( $audit_json ) > 262144 ) {
			return null;
		}
		try {
			$decoded = json_decode( $audit_json, true, 16, JSON_THROW_ON_ERROR );
		} catch ( JsonException $e ) {
			return null;
		}
		if ( ! is_array( $decoded ) || ! isset( $decoded['sources'] ) || ! is_array( $decoded['sources'] ) || empty( $decoded['sources'] ) ) {
			return null;
		}

		$unique = array();
		foreach ( $decoded['sources'] as $src ) {
			if ( ! is_string( $src ) || ! isset( self::ALLOWED_SOURCES[ $src ] ) ) {
				return null;
			}
			$unique[ $src ] = true;
		}

		$source_count = $row['source_count'] ?? null;
		if ( ! is_int( $source_count ) || count( $unique ) !== $source_count ) {
			return null;
		}

		$list = array_keys( $unique );
		sort( $list, SORT_STRING );
		return $list;
	}

	private function verify_row_contract( array $row, int $expected_run_id ): bool {
		if ( array_keys( $row ) !== array_keys( self::INSERT_COLUMNS ) || ( $row['run_id'] ?? null ) !== $expected_run_id ) {
			return false;
		}

		foreach ( self::INSERT_COLUMNS as $col => $rule ) {
			$val = $row[ $col ];
			$ok  = match ( $rule ) {
				'int_pos'                      => is_int( $val ) && $val > 0,
				'uint32_pos'                   => is_int( $val ) && $val >= 1 && $val <= 4294967295,
				'uint16_pos'                   => is_int( $val ) && $val >= 1 && $val <= 65535,
				'nullable_rank'                => null === $val || ( is_int( $val ) && $val >= 1 && $val <= 3 ),
				'flag'                         => 0 === $val || 1 === $val,
				'hash'                         => is_string( $val ) && 1 === preg_match( '/^[0-9a-f]{64}$/D', $val ),
				'scope'                        => 'reference' === $val || 'brand' === $val,
				'confidence'                   => in_array( $val, array( 'high', 'medium', 'low' ), true ),
				'pending_only'                 => 'pending' === $val,
				'must_be_null'                 => null === $val,
				'string_req'                   => is_string( $val ) && '' !== trim( $val ),
				'string'                       => is_string( $val ),
				'decimal_16_2'                 => is_string( $val ) && 1 === preg_match( '/^[0-9]{1,14}\.[0-9]{2}$/D', $val ) && 0 === preg_match( '/^0+\.0+$/D', $val ),
				'nullable_decimal_16_2'        => null === $val || ( is_string( $val ) && 1 === preg_match( '/^[0-9]{1,14}\.[0-9]{2}$/D', $val ) && 0 === preg_match( '/^0+\.0+$/D', $val ) ),
				'decimal_18_6'                 => is_string( $val ) && 1 === preg_match( '/^[0-9]{1,12}\.[0-9]{6}$/D', $val ) && 0 === preg_match( '/^0+\.0+$/D', $val ),
				'nullable_decimal_18_6'        => null === $val || ( is_string( $val ) && 1 === preg_match( '/^[0-9]{1,12}\.[0-9]{6}$/D', $val ) && 0 === preg_match( '/^0+\.0+$/D', $val ) ),
				'nullable_signed_decimal_10_6' => null === $val || ( is_string( $val ) && 1 === preg_match( '/^-?[0-9]{1,4}\.[0-9]{6}$/D', $val ) && 0 === preg_match( '/^-0+\.0+$/D', $val ) ),
				'datetime'                     => is_string( $val ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $val ),
				'nullable_datetime'            => null === $val || ( is_string( $val ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $val ) ),
				'nullable_json_64k'            => null === $val || ( is_string( $val ) && '' !== $val && strlen( $val ) <= 65535 && $this->is_valid_json_string( $val ) ),
				'nullable_json_256k'           => null === $val || ( is_string( $val ) && '' !== $val && strlen( $val ) <= 262144 && $this->is_valid_json_string( $val ) ),
				default                        => false,
			};
			if ( ! $ok ) {
				return false;
			}
		}

		if ( 'reference' === $row['proposal_scope'] ) {
			if ( '' !== $row['brand_id'] || '' !== $row['brand_name'] || null !== $row['recommended_rank'] ) {
				return false;
			}
		} elseif ( '' === $row['brand_id'] || '' === $row['brand_name'] ) {
			return false;
		}

		if ( $row['source_count'] > $row['sample_count'] ) {
			return false;
		}
		if ( null === $row['oldest_observed_at_utc'] || null === $row['latest_observed_at_utc'] ) {
			return false;
		}
		if ( strcmp( $row['oldest_observed_at_utc'], $row['latest_observed_at_utc'] ) > 0 ) {
			return false;
		}
		if ( ( null === $row['previous_approved_price'] ) !== ( null === $row['change_ratio'] ) ) {
			return false;
		}

		if ( function_exists( 'sp_price_compatibility_hash' ) && ! hash_equals( sp_price_compatibility_hash( $row['compatibility_key'] ), $row['compatibility_hash'] ) ) {
			return false;
		}
		if ( function_exists( 'sp_price_proposal_hash' ) ) {
			try {
				$expected_ph = sp_price_proposal_hash(
					$row['run_id'],
					$row['proposal_scope'],
					$row['ingredient_key'],
					$row['compatibility_key'],
					$row['brand_id'],
					$row['geographic_scope']
				);
			} catch ( Throwable $e ) {
				return false;
			}
			if ( ! hash_equals( $expected_ph, $row['proposal_hash'] ) ) {
				return false;
			}
		}

		return true;
	}

	private function is_valid_json_string( string $json ): bool {
		try {
			$decoded = json_decode( $json, true, 16, JSON_THROW_ON_ERROR );
		} catch ( JsonException $e ) {
			return false;
		}
		return is_array( $decoded );
	}

	private function has_declared_external_transaction(): bool {
		if ( method_exists( $this->db, 'in_transaction' ) && true === $this->db->in_transaction() ) {
			return true;
		}
		if ( method_exists( $this->db, 'inTransaction' ) && true === $this->db->inTransaction() ) {
			return true;
		}
		if ( ( property_exists( $this->db, 'in_transaction' ) || isset( $this->db->in_transaction ) ) && true === $this->db->in_transaction ) {
			return true;
		}
		return isset( $this->db->transaction_depth ) && (int) $this->db->transaction_depth > 0;
	}

	private function command( string $sql ): bool {
		$this->reset_db_error();
		return false !== $this->db->query( $sql ) && '' === $this->last_db_error();
	}

	private function same_connection(): bool {
		$this->reset_db_error();
		return (int) $this->db->get_var( 'SELECT CONNECTION_ID()' ) === $this->connection_id
			&& '' === $this->last_db_error();
	}

	private function rollback(): bool {
		try {
			return $this->same_connection() && $this->command( 'ROLLBACK' ) && $this->same_connection();
		} catch ( Throwable $error ) {
			return false;
		}
	}

	private function lock_and_verify_completed_run( string $runs_table, int $run_id ): array {
		$this->reset_db_error();
		$sql = $this->db->prepare(
			"SELECT id, status, geographic_scope, sources_attempted, started_at_utc, finished_at_utc FROM {$runs_table} WHERE id = %d LIMIT 1 FOR UPDATE",
			$run_id
		);
		if ( ! is_string( $sql ) || '' === trim( $sql ) ) {
			return array( 'ok' => false, 'code' => 'database_error', 'message' => 'Failed to prepare run lock query.' );
		}

		$row = $this->db->get_row( $sql, defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
		if ( false === $row || '' !== $this->last_db_error() ) {
			return array( 'ok' => false, 'code' => 'database_error', 'message' => 'Database error while locking collection run.' );
		}
		if ( is_object( $row ) ) {
			$row = get_object_vars( $row );
		}
		if ( ! is_array( $row ) || empty( $row ) || $this->parse_positive_db_int( $row['id'] ?? null ) !== $run_id ) {
			return array( 'ok' => false, 'code' => 'run_not_found', 'message' => 'Collection run does not exist.' );
		}

		$status = isset( $row['status'] ) && is_string( $row['status'] ) ? trim( $row['status'] ) : '';
		if ( 'completed' !== $status ) {
			return array( 'ok' => false, 'code' => 'run_not_completed', 'message' => 'Proposals can only be stored for completed collection runs.' );
		}

		$started_utc  = isset( $row['started_at_utc'] ) && is_string( $row['started_at_utc'] ) ? trim( $row['started_at_utc'] ) : '';
		$finished_utc = isset( $row['finished_at_utc'] ) && is_string( $row['finished_at_utc'] ) ? trim( $row['finished_at_utc'] ) : '';
		if (
			1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $started_utc )
			|| 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $finished_utc )
			|| strcmp( $finished_utc, $started_utc ) < 0
		) {
			return array( 'ok' => false, 'code' => 'invalid_run_metadata', 'message' => 'Completed collection run has missing or invalid UTC timestamps.' );
		}

		$scope = isset( $row['geographic_scope'] ) && is_string( $row['geographic_scope'] ) ? trim( $row['geographic_scope'] ) : '';
		if ( '' === $scope || ( 'unspecified' !== $scope && 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]{1,47}$/D', $scope ) ) ) {
			return array( 'ok' => false, 'code' => 'invalid_run_metadata', 'message' => 'Completed collection run has invalid geographic_scope metadata.' );
		}

		$sources = null;
		if ( isset( $row['sources_attempted'] ) && null !== $row['sources_attempted'] ) {
			if ( ! is_string( $row['sources_attempted'] ) || ! str_starts_with( ltrim( $row['sources_attempted'] ), '[' ) ) {
				return array( 'ok' => false, 'code' => 'invalid_run_metadata', 'message' => 'Completed collection run has malformed sources_attempted metadata.' );
			}
			try {
				$decoded = json_decode( $row['sources_attempted'], true, 16, JSON_THROW_ON_ERROR );
			} catch ( JsonException $e ) {
				return array( 'ok' => false, 'code' => 'invalid_run_metadata', 'message' => 'Completed collection run has corrupt sources_attempted JSON.' );
			}
			if ( ! is_array( $decoded ) ) {
				return array( 'ok' => false, 'code' => 'invalid_run_metadata', 'message' => 'Completed collection run sources_attempted must decode to a list.' );
			}
			$allow = array();
			foreach ( $decoded as $src ) {
				if ( ! is_string( $src ) || ! isset( self::ALLOWED_SOURCES[ $src ] ) ) {
					return array( 'ok' => false, 'code' => 'invalid_run_metadata', 'message' => 'Completed collection run contains an unsupported retail source.' );
				}
				$allow[ $src ] = true;
			}
			$sources = $allow;
		}

		return array(
			'ok'               => true,
			'geographic_scope' => $scope,
			'sources'          => $sources,
		);
	}

	/**
	 * @param array<string,mixed>     $row
	 * @param array<int,string>       $row_sources
	 * @param array<string,bool>|null $allowed_run_sources
	 */
	private function check_run_constraints(
		array $row,
		array $row_sources,
		?array $allowed_run_sources,
		string $run_scope
	): ?string {
		if ( null !== $allowed_run_sources ) {
			if ( empty( $allowed_run_sources ) ) {
				return 'source_not_in_run';
			}
			foreach ( $row_sources as $src ) {
				if ( ! isset( $allowed_run_sources[ $src ] ) ) {
					return 'source_not_in_run';
				}
			}
		}

		if ( 'unspecified' !== $run_scope ) {
			if ( 'unspecified' === $row['geographic_scope'] ) {
				return 'unverified_geographic_scope';
			}
			if ( $row['geographic_scope'] !== $run_scope ) {
				return 'geographic_scope_conflict';
			}
		}

		return null;
	}

	/**
	 * Compare two validated pending proposal rows for idempotent retry equivalence.
	 *
	 * Ignores retry ingestion timestamp (`created_at_utc`) while requiring every identity,
	 * financial DECIMAL, count, rank, confidence, review, observation window, and attribute
	 * field to match identically.
	 *
	 * @param array<string,mixed> $first
	 * @param array<string,mixed> $second
	 */
	private function proposals_are_equivalent( array $first, array $second ): bool {
		$business_fields = array(
			'run_id',
			'proposal_hash',
			'proposal_scope',
			'ingredient_key',
			'brand_id',
			'brand_name',
			'variant_id',
			'compatibility_key',
			'compatibility_hash',
			'variant_name_fa',
			'geographic_scope',
			'unit',
			'proposed_price',
			'exact_price',
			'min_price',
			'max_price',
			'previous_approved_price',
			'change_ratio',
			'sample_count',
			'source_count',
			'recommended_rank',
			'confidence',
			'needs_review',
			'approval_status',
			'approved_price',
			'reviewed_by',
			'reviewed_at_utc',
			'oldest_observed_at_utc',
			'latest_observed_at_utc',
		);

		foreach ( $business_fields as $field ) {
			if ( ( $first[ $field ] ?? null ) !== ( $second[ $field ] ?? null ) ) {
				return false;
			}
		}

		return $this->json_values_equivalent( $first['attributes_json'] ?? null, $second['attributes_json'] ?? null, false )
			&& $this->json_values_equivalent( $first['review_reasons_json'] ?? null, $second['review_reasons_json'] ?? null, true )
			&& $this->json_values_equivalent( $first['audit_json'] ?? null, $second['audit_json'] ?? null, false );
	}

	/**
	 * Lock existing database rows matching `$hashes` (`SELECT ... FOR UPDATE`) to prevent
	 * concurrent race overwrites or modification of reviewed proposals.
	 *
	 * @param array<int,string> $hashes
	 * @return array{ok:bool, rows?:array<string,array<string,mixed>>}
	 */
	private function fetch_existing_proposals_for_update( string $proposals_table, array $hashes ): array {
		if ( empty( $hashes ) ) {
			return array( 'ok' => true, 'rows' => array() );
		}

		$unique_hashes = array_values( array_unique( $hashes ) );
		$placeholders  = implode( ', ', array_fill( 0, count( $unique_hashes ), '%s' ) );
		$cols          = self::SELECT_EXISTING_COLUMNS;

		$this->reset_db_error();
		$sql = $this->db->prepare(
			"SELECT {$cols} FROM {$proposals_table} WHERE proposal_hash IN ({$placeholders}) FOR UPDATE",
			...$unique_hashes
		);
		if ( ! is_string( $sql ) || '' === trim( $sql ) ) {
			return array( 'ok' => false );
		}

		$raw_rows = $this->db->get_results( $sql, defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
		if ( ! is_array( $raw_rows ) || '' !== $this->last_db_error() ) {
			return array( 'ok' => false );
		}

		$by_hash = array();
		foreach ( $raw_rows as $r ) {
			if ( is_object( $r ) ) {
				$r = get_object_vars( $r );
			}
			if ( ! is_array( $r ) || ! isset( $r['proposal_hash'] ) || ! is_string( $r['proposal_hash'] ) ) {
				return array( 'ok' => false );
			}
			$by_hash[ $r['proposal_hash'] ] = $r;
		}

		return array( 'ok' => true, 'rows' => $by_hash );
	}

	/**
	 * Compare a candidate pending proposal row against an existing locked DB proposal row.
	 *
	 * Does not modify or overwrite reviewed proposals (`approval_status !== 'pending'` or
	 * non-null review fields) and does not overwrite pending proposals whose prices, counts,
	 * or metadata differ.
	 *
	 * @param array<string,mixed> $candidate
	 * @param array<string,mixed> $db_row
	 * @return array{status:string, proposal_id:?int, approval_status:string, code?:string, field?:string, message?:string}
	 */
	private function compare_with_existing_proposal( array $candidate, array $db_row ): array {
		$proposal_id     = $this->parse_positive_db_int( $db_row['id'] ?? null );
		$approval_status = isset( $db_row['approval_status'] ) && is_string( $db_row['approval_status'] ) && '' !== trim( $db_row['approval_status'] )
			? trim( $db_row['approval_status'] )
			: 'unknown';

		$has_review_decision = 'pending' !== $approval_status
			|| null !== ( $db_row['approved_price'] ?? null )
			|| null !== ( $db_row['reviewed_by'] ?? null )
			|| null !== ( $db_row['reviewed_at_utc'] ?? null );

		if ( $has_review_decision ) {
			return array(
				'status'          => 'conflict',
				'proposal_id'     => $proposal_id,
				'approval_status' => $approval_status,
				'code'            => 'proposal_already_reviewed',
				'field'           => 'approval_status',
				'message'         => 'Existing proposal has already been reviewed and cannot be overwritten.',
			);
		}

		$normalized_db = $this->normalize_existing_pending_db_row( $db_row );
		if ( null === $normalized_db || ! $this->proposals_are_equivalent( $candidate, $normalized_db ) ) {
			return array(
				'status'          => 'conflict',
				'proposal_id'     => $proposal_id,
				'approval_status' => $approval_status,
				'code'            => 'conflicting_existing_proposal',
				'field'           => 'proposed_price',
				'message'         => 'An existing pending proposal with the same identity carries different financial or statistical values.',
			);
		}

		return array(
			'status'          => 'duplicate',
			'proposal_id'     => $proposal_id,
			'approval_status' => 'pending',
		);
	}

	/**
	 * Normalize scalar types returned by `$wpdb` (which returns MySQL integers as numeric strings)
	 * into the canonical `INSERT_COLUMNS` representation without converting DECIMAL strings to float.
	 *
	 * @param array<string,mixed> $db_row
	 * @return array<string,mixed>|null
	 */
	private function normalize_existing_pending_db_row( array $db_row ): ?array {
		$run_id       = $this->parse_positive_db_int( $db_row['run_id'] ?? null );
		$sample_count = $this->parse_non_negative_db_int( $db_row['sample_count'] ?? null );
		$source_count = $this->parse_non_negative_db_int( $db_row['source_count'] ?? null );
		$needs_review = $this->parse_non_negative_db_int( $db_row['needs_review'] ?? null );

		if (
			null === $run_id
			|| null === $sample_count
			|| null === $source_count
			|| ( 0 !== $needs_review && 1 !== $needs_review )
		) {
			return null;
		}

		$rec_rank = null;
		if ( isset( $db_row['recommended_rank'] ) && null !== $db_row['recommended_rank'] && '' !== (string) $db_row['recommended_rank'] ) {
			$rec_rank = $this->parse_positive_db_int( $db_row['recommended_rank'] );
			if ( null === $rec_rank ) {
				return null;
			}
		}

		$norm = array();
		foreach ( array_keys( self::INSERT_COLUMNS ) as $col ) {
			if ( ! array_key_exists( $col, $db_row ) ) {
				return null;
			}
			$norm[ $col ] = $db_row[ $col ];
		}

		$norm['run_id']           = $run_id;
		$norm['sample_count']     = $sample_count;
		$norm['source_count']     = $source_count;
		$norm['recommended_rank'] = $rec_rank;
		$norm['needs_review']     = $needs_review;

		return $norm;
	}

	private function json_values_equivalent( ?string $json_a, ?string $json_b, bool $order_insensitive_list ): bool {
		if ( $json_a === $json_b ) {
			return true;
		}
		if ( null === $json_a || null === $json_b ) {
			return false;
		}
		try {
			$dec_a = json_decode( $json_a, true, 16, JSON_THROW_ON_ERROR );
			$dec_b = json_decode( $json_b, true, 16, JSON_THROW_ON_ERROR );
		} catch ( JsonException $e ) {
			return false;
		}
		if ( ! is_array( $dec_a ) || ! is_array( $dec_b ) ) {
			return false;
		}
		if ( $order_insensitive_list && array_is_list( $dec_a ) && array_is_list( $dec_b ) ) {
			sort( $dec_a );
			sort( $dec_b );
			return $dec_a === $dec_b;
		}
		$this->recursive_ksort( $dec_a );
		$this->recursive_ksort( $dec_b );
		return $dec_a === $dec_b;
	}

	private function recursive_ksort( array &$arr ): void {
		if ( ! array_is_list( $arr ) ) {
			ksort( $arr, SORT_STRING );
		}
		foreach ( $arr as &$v ) {
			if ( is_array( $v ) ) {
				$this->recursive_ksort( $v );
			}
		}
	}

	private function execute_row_insert( string $proposals_table, array $row ): array {
		$col_names    = array();
		$placeholders = array();
		$bind_values  = array();

		foreach ( self::INSERT_COLUMNS as $col => $rule ) {
			$col_names[] = $col;
			$val         = $row[ $col ];
			if ( null === $val ) {
				$placeholders[] = 'NULL';
			} elseif ( in_array( $rule, array( 'int_pos', 'uint32_pos', 'uint16_pos', 'nullable_rank', 'flag' ), true ) ) {
				$placeholders[] = '%d';
				$bind_values[]  = (int) $val;
			} else {
				// Bind strings and exact DECIMAL strings with %s to prevent IEEE-754 float conversion.
				$placeholders[] = '%s';
				$bind_values[]  = (string) $val;
			}
		}

		// Guard against silent wpdb reconnects executing outside our active transaction.
		$bind_values[] = $this->connection_id;
		$template      = sprintf(
			'INSERT INTO %s (%s) SELECT %s FROM DUAL WHERE CONNECTION_ID() = %%d',
			$proposals_table,
			implode( ', ', $col_names ),
			implode( ', ', $placeholders )
		);

		$this->reset_db_error();
		$sql = $this->db->prepare( $template, ...$bind_values );
		if ( ! is_string( $sql ) || '' === trim( $sql ) ) {
			return array( 'ok' => false );
		}

		$affected = $this->db->query( $sql );
		if ( 1 !== $affected || '' !== $this->last_db_error() ) {
			return array( 'ok' => false );
		}

		$insert_id = isset( $this->db->insert_id ) && (int) $this->db->insert_id > 0
			? (int) $this->db->insert_id
			: null;

		return array(
			'ok'        => null !== $insert_id,
			'insert_id' => $insert_id,
		);
	}

	private function mark_hash_conflict_in_batch(
		array &$results,
		$first_idx,
		array $first_entry,
		string $hash
	): void {
		$first_row             = $first_entry['row'];
		$results[ $first_idx ] = $this->item_outcome(
			$first_idx,
			'conflict',
			'conflicting_proposal_in_batch',
			'Conflicting proposal with identical proposal_hash in batch.',
			null,
			null,
			$hash,
			$first_row['proposal_scope'],
			null,
			null,
			array( array( 'code' => 'conflicting_proposal_in_batch', 'field' => 'proposal_hash' ) ),
			$first_entry['warnings']
		);

		$this->convert_batch_duplicates_to_conflict(
			$results,
			$hash,
			'conflicting_proposal_in_batch',
			'Conflicting proposal with identical proposal_hash in batch.',
			null,
			null,
			'proposal_hash'
		);
	}

	private function convert_batch_duplicates_to_conflict(
		array &$results,
		string $hash,
		string $code,
		string $message,
		?int $proposal_id,
		?string $approval_status,
		string $field
	): void {
		foreach ( $results as $idx => $entry ) {
			if ( 'duplicate' === $entry['status'] && 'duplicate_in_batch' === $entry['code'] && $hash === $entry['proposal_hash'] ) {
				$results[ $idx ] = $this->item_outcome(
					$idx,
					'conflict',
					$code,
					$message,
					$proposal_id,
					$approval_status,
					$hash,
					$entry['proposal_scope'],
					null,
					null,
					array( array( 'code' => $code, 'field' => $field ) ),
					$entry['warnings']
				);
			}
		}
	}

	private function propagate_duplicate_id( array &$results, string $hash, ?int $proposal_id ): void {
		if ( null === $proposal_id ) {
			return;
		}
		foreach ( $results as $idx => $entry ) {
			if ( 'duplicate' === $entry['status'] && $hash === $entry['proposal_hash'] && null === $entry['proposal_id'] ) {
				$results[ $idx ]['proposal_id'] = $proposal_id;
			}
		}
	}

	private function mark_entries_failed( array &$results, array $entries, string $code, string $message ): void {
		foreach ( $entries as $idx => $entry ) {
			$row             = $entry['row'] ?? array();
			$results[ $idx ] = $this->item_outcome(
				$idx,
				'failed',
				$code,
				$message,
				null,
				null,
				$row['proposal_hash'] ?? null,
				$row['proposal_scope'] ?? null,
				null,
				null,
				array(),
				$entry['warnings'] ?? array()
			);
		}
	}

	private function results_have_status( array $results, string $status ): bool {
		foreach ( $results as $entry ) {
			if ( ( $entry['status'] ?? '' ) === $status ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param int|string                      $index
	 * @param array<string,mixed>|null        $public_projection
	 * @param array<int,array<string,string>> $errors
	 * @param array<int,string>               $warnings
	 * @return array<string,mixed>
	 */
	private function item_outcome(
		$index,
		string $status,
		?string $code,
		string $message,
		?int $proposal_id = null,
		?string $approval_status = null,
		?string $proposal_hash = null,
		?string $proposal_scope = null,
		?string $proposed_price = null,
		?array $public_projection = null,
		array $errors = array(),
		array $warnings = array()
	): array {
		return array(
			'index'             => $index,
			'status'            => $status,
			'code'              => $code,
			'message'           => $message,
			'proposal_id'       => $proposal_id,
			'approval_status'   => $approval_status,
			'proposal_hash'     => $proposal_hash,
			'proposal_scope'    => $proposal_scope,
			'proposed_price'    => $proposed_price,
			'public_projection' => $public_projection,
			'errors'            => array_values( $errors ),
			'warnings'          => array_values( $warnings ),
		);
	}

	private function batch_abort(
		int $run_id,
		array $items,
		string $status,
		string $code,
		string $message,
		bool $rolled_back
	): array {
		$results   = array();
		$err_block = 'rejected' === $status
			? array( array( 'code' => $code, 'field' => 'proposal' ) )
			: array();
		foreach ( array_keys( $items ) as $idx ) {
			$results[ $idx ] = $this->item_outcome( $idx, $status, $code, $message, null, null, null, null, null, null, $err_block );
		}
		return $this->finalize_batch_response( $run_id, $items, $results, $rolled_back, $status, $code, $message );
	}

	private function finalize_batch_response(
		int $run_id,
		array $items,
		array $results,
		bool $rolled_back,
		string $batch_status,
		?string $code,
		string $message
	): array {
		$ordered_results = array();
		$indexes         = array(
			'inserted'  => array(),
			'duplicate' => array(),
			'conflict'  => array(),
			'rejected'  => array(),
			'failed'    => array(),
		);

		foreach ( array_keys( $items ) as $idx ) {
			$res                     = $results[ $idx ] ?? $this->item_outcome( $idx, 'failed', 'unprocessed_item', 'Proposal item was not processed.' );
			$ordered_results[ $idx ] = $res;
			$bucket                  = isset( $indexes[ $res['status'] ] ) ? $res['status'] : 'failed';
			$indexes[ $bucket ][]    = $idx;
		}

		$counts = array(
			'total'     => count( $items ),
			'inserted'  => count( $indexes['inserted'] ),
			'duplicate' => count( $indexes['duplicate'] ),
			'conflict'  => count( $indexes['conflict'] ),
			'rejected'  => count( $indexes['rejected'] ),
			'failed'    => count( $indexes['failed'] ),
		);

		$ok = in_array( $batch_status, array( 'completed', 'partial' ), true )
			&& 0 === $counts['failed']
			&& ( $counts['inserted'] > 0 || $counts['duplicate'] > 0 )
			&& ! $rolled_back;

		return array(
			'ok'          => $ok,
			'status'      => $batch_status,
			'code'        => $code,
			'message'     => $message,
			'run_id'      => $run_id,
			'rolled_back' => $rolled_back,
			'counts'      => $counts,
			'indexes'     => $indexes,
			'results'     => $ordered_results,
		);
	}

	private function extract_single_result( int $run_id, array $batch ): array {
		$item = $batch['results'][0] ?? null;
		if ( null === $item ) {
			return array(
				'ok'                => false,
				'status'            => 'failed',
				'code'              => $batch['code'] ?? 'write_failed',
				'message'           => $batch['message'],
				'run_id'            => $run_id,
				'rolled_back'       => $batch['rolled_back'],
				'proposal_id'       => null,
				'approval_status'   => null,
				'proposal_hash'     => null,
				'proposal_scope'    => null,
				'proposed_price'    => null,
				'public_projection' => null,
				'errors'            => array(),
				'warnings'          => array(),
				'counts'            => $batch['counts'],
			);
		}

		$ok = in_array( $item['status'], array( 'inserted', 'duplicate' ), true ) && $batch['ok'];
		return array(
			'ok'                => $ok,
			'status'            => $item['status'],
			'code'              => $item['code'],
			'message'           => $item['message'],
			'run_id'            => $run_id,
			'rolled_back'       => $batch['rolled_back'],
			'proposal_id'       => $item['proposal_id'],
			'approval_status'   => $item['approval_status'],
			'proposal_hash'     => $item['proposal_hash'],
			'proposal_scope'    => $item['proposal_scope'],
			'proposed_price'    => $ok ? $item['proposed_price'] : null,
			'public_projection' => $ok ? $item['public_projection'] : null,
			'errors'            => $item['errors'],
			'warnings'          => $item['warnings'],
			'counts'            => $batch['counts'],
		);
	}

	private function parse_positive_db_int( $val ): ?int {
		if ( is_int( $val ) ) {
			return $val > 0 ? $val : null;
		}
		if ( is_string( $val ) && 1 === preg_match( '/^[1-9][0-9]{0,18}$/D', $val ) ) {
			$int_val = (int) $val;
			return $int_val > 0 ? $int_val : null;
		}
		return null;
	}

	private function parse_non_negative_db_int( $val ): ?int {
		if ( 0 === $val || '0' === $val ) {
			return 0;
		}
		return $this->parse_positive_db_int( $val );
	}

	private function reset_db_error(): void {
		if ( property_exists( $this->db, 'last_error' ) || isset( $this->db->last_error ) ) {
			$this->db->last_error = '';
		}
	}

	private function last_db_error(): string {
		return isset( $this->db->last_error ) && is_string( $this->db->last_error ) ? trim( $this->db->last_error ) : '';
	}
}