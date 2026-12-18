<?php
/**
 * Soodpaz Phase 7.2A.3 — Atomic Price Observation Storage.
 *
 * Target path: theme/inc/price-observation-writer.php
 *
 * @package Soodpaz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'sp_price_schema_tables' ) && file_exists( __DIR__ . '/price-schema.php' ) ) {
	require_once __DIR__ . '/price-schema.php';
}

if ( ! class_exists( 'SP_Price_Observation_Validator' ) && file_exists( __DIR__ . '/price-observation-validator.php' ) ) {
	require_once __DIR__ . '/price-observation-validator.php';
}

final class SP_Price_Observation_Writer {

	public const DEFAULT_BATCH_SIZE = 100;
	public const MAX_BATCH_SIZE     = 250;

	/** @var array<string,string> */
	private const INSERT_COLUMNS = array(
		'run_id' => 'int', 'observation_hash' => 'hash', 'source' => 'string', 'product_id' => 'string',
		'ingredient_key' => 'string', 'brand_id' => 'string', 'brand_name' => 'string', 'variant_id' => 'string',
		'compatibility_key' => 'string', 'compatibility_hash' => 'hash', 'geographic_scope' => 'string',
		'title' => 'string', 'unit' => 'string', 'package_price' => 'decimal_16_4', 'package_quantity' => 'decimal_16_6',
		'unit_price' => 'decimal_18_6', 'available' => 'flag', 'regular_price_verified' => 'flag',
		'brand_confidence' => 'string', 'needs_review' => 'flag', 'observation_status' => 'string',
		'reason_code' => 'string', 'product_url' => 'nullable_string', 'audit_json' => 'nullable_string',
		'observed_at_utc' => 'datetime', 'created_at_utc' => 'datetime',
	);

	private object $db;
	private SP_Price_Observation_Validator $validator;
	private ?string $prefix_override;
	private int $default_batch_size;
	private bool $in_local_tx  = false;
	private int $connection_id = 0;

	public function __construct(
		?object $db = null,
		?SP_Price_Observation_Validator $validator = null,
		?string $prefix_override = null,
		int $default_batch_size = self::DEFAULT_BATCH_SIZE
	) {
		$resolved = $db ?? ( $GLOBALS['wpdb'] ?? null );
		if ( ! is_object( $resolved ) || ! method_exists( $resolved, 'prepare' ) || ! method_exists( $resolved, 'query' )
			|| ! method_exists( $resolved, 'get_var' ) || ! method_exists( $resolved, 'get_row' ) || ! method_exists( $resolved, 'get_results' ) ) {
			throw new InvalidArgumentException( 'A valid $wpdb-compatible database object is required.' );
		}
		if ( $default_batch_size < 1 || $default_batch_size > self::MAX_BATCH_SIZE ) {
			throw new InvalidArgumentException( 'default_batch_size must be between 1 and ' . self::MAX_BATCH_SIZE . '.' );
		}
		if ( null === $validator && ! class_exists( 'SP_Price_Observation_Validator' ) ) {
			throw new RuntimeException( 'SP_Price_Observation_Validator is required.' );
		}
		$this->db                 = $resolved;
		$this->validator          = $validator ?? new SP_Price_Observation_Validator();
		$this->prefix_override    = $prefix_override;
		$this->default_batch_size = $default_batch_size;
	}

	public function insert_observation(
		int $run_id,
		array $observation,
		?array $audit = null,
		array $context = array()
	): array {
		$options = ! empty( $context['external_transaction'] ) ? array( 'external_transaction' => true ) : array();
		$batch   = $this->insert_observations_batch(
			$run_id,
			array( 0 => array( 'observation' => $observation, 'audit' => $audit, 'context' => $context ) ),
			$options
		);
		$item = $batch['results'][0] ?? null;
		if ( null === $item ) {
			return array(
				'ok' => false, 'status' => 'failed', 'code' => $batch['code'] ?? 'write_failed',
				'message' => $batch['message'], 'run_id' => $run_id, 'rolled_back' => $batch['rolled_back'],
				'observation_id' => null, 'observation_hash' => null, 'observation_status' => null,
				'warnings' => array(), 'counts' => $batch['counts'],
			);
		}
		$ok = in_array( $item['status'], array( 'inserted', 'duplicate' ), true ) && $batch['ok'];
		return array(
			'ok' => $ok, 'status' => $item['status'], 'code' => $item['code'], 'message' => $item['message'],
			'run_id' => $run_id, 'rolled_back' => $batch['rolled_back'],
			'observation_id' => $ok ? $item['observation_id'] : null, 'observation_hash' => $item['observation_hash'],
			'observation_status' => $item['observation_status'], 'warnings' => $item['warnings'], 'counts' => $batch['counts'],
		);
	}

	public function insert_observations_batch( int $run_id, array $items, array $options = array() ): array {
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
			return $this->batch_abort( $run_id, $items, 'rejected', 'empty_batch', 'Observation batch cannot be empty.', false );
		}
		if ( $total > $batch_limit ) {
			return $this->batch_abort( $run_id, $items, 'rejected', 'batch_size_exceeded', 'Observation count exceeds allowed batch size limit.', false );
		}
		if ( ( isset( $options['context'] ) && ! is_array( $options['context'] ) ) || ( isset( $options['audits'] ) && ! is_array( $options['audits'] ) ) ) {
			return $this->batch_abort( $run_id, $items, 'rejected', 'invalid_batch_options', 'Batch context and audits options must be arrays.', false );
		}

		// 1. Prevalidate all observations in memory before acquiring any database transaction or row lock.
		if ( isset( $options['audits'] ) && array_diff_key( $options['audits'], $items ) ) {
			return $this->batch_abort( $run_id, $items, 'rejected', 'unmatched_audit', 'Audit index has no matching observation.', false );
		}
		$shared_ctx = $options['context'] ?? array();
		$audits_map = $options['audits'] ?? array();
		$results    = array();
		$staged     = array();

		foreach ( $items as $idx => $raw_item ) {
			$unpacked = $this->unpack_batch_item( $idx, $raw_item, $shared_ctx, $audits_map );
			if ( ! $unpacked['ok'] ) {
				$results[ $idx ] = $this->item_outcome( $idx, 'rejected', $unpacked['code'], $unpacked['message'] );
				continue;
			}
			$validated = $this->validator->validate( $run_id, $unpacked['observation'], $unpacked['audit'], $unpacked['context'] );
			if ( ! $validated['ok'] || ! is_array( $validated['row'] ) ) {
				$results[ $idx ] = $this->item_outcome( $idx, 'rejected', $validated['code'] ?? 'validation_rejected', 'Observation failed validation.', null, null, null, $validated['warnings'] ?? array() );
				continue;
			}
			if ( ! $this->verify_row_contract( $validated['row'], $run_id ) ) {
				$results[ $idx ] = $this->item_outcome( $idx, 'rejected', 'invalid_validated_row_contract', 'Validated row violated schema column or DECIMAL contract.' );
				continue;
			}
			$staged[ $idx ] = array( 'row' => $validated['row'], 'warnings' => $validated['warnings'] ?? array() );
		}

		if ( empty( $staged ) ) {
			return $this->finalize_batch_response( $run_id, $items, $results, false, 'rejected', 'all_observations_rejected', 'All observations failed prevalidation.' );
		}

		// 2. Start an independent batch and lock the run row.
		// Only own transactions can report durable inserts. Never commit a caller's work.
		if ( $this->in_local_tx || ! empty( $options['external_transaction'] ) ) {
			return $this->batch_abort( $run_id, $items, 'failed', 'external_transaction', 'Use a separate transaction for observation writes.', false );
		}
		$committing = false;
		$this->in_local_tx = true;
		$started = false;
		try {
			$this->reset_db_error();
			$connection = $this->db->get_var( 'SELECT IF(@@SESSION.autocommit = 1, CONNECTION_ID(), 0)' );
			$this->connection_id = (int) $connection;
			// A one-shot isolation statement fails inside an active transaction, even
			// when autocommit is enabled. START alone could implicitly commit it.
			if ( $this->connection_id <= 0 || '' !== $this->last_db_error()
				|| ! $this->command( 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED' )
				|| ! $this->command( 'START TRANSACTION' ) ) {
				throw new RuntimeException();
			}
			$started = true;
			$locked_run = $this->lock_and_verify_running_run( $tables['runs'], $run_id );
			if ( ! $locked_run['ok'] ) {
				$rolled = $this->rollback();
				$code = $rolled ? $locked_run['code'] : 'transaction_rollback_failed';
				$message = $rolled ? $locked_run['message'] : 'Rollback not confirmed.';
				$this->mark_entries_failed( $results, $staged, $code, $message );
				return $this->finalize_batch_response( $run_id, $items, $results, $rolled, 'failed', $code, $message );
			}

			$seen_hashes  = array();
			$to_check     = array();


			foreach ( $staged as $idx => $entry ) {
				$row        = $entry['row'];
				$run_filter = $this->check_run_constraints( $row, $locked_run['sources'], $locked_run['geographic_scope'] );
				if ( null !== $run_filter ) {
					$results[ $idx ] = $this->item_outcome( $idx, 'rejected', $run_filter, 'Observation does not match collection run constraints.', null, $row['observation_hash'], $row['observation_status'], $entry['warnings'] );
					continue;
				}

				$hash = $row['observation_hash'];
				if ( isset( $seen_hashes[ $hash ] ) ) {
					$results[ $idx ] = $this->item_outcome( $idx, 'duplicate', 'duplicate_in_batch', 'Duplicate observation in batch.', null, $hash, $row['observation_status'], $entry['warnings'] );
					continue;
				}
				$seen_hashes[ $hash ] = $idx;
				$to_check[ $idx ]     = $entry;
			}

			if ( empty( $to_check ) ) {
				if ( ! $this->rollback() ) {
					return $this->batch_abort( $run_id, $items, 'failed', 'transaction_rollback_failed', 'Transaction cleanup failed.', false );
				}
				return $this->finalize_batch_response( $run_id, $items, $results, false, 'rejected', 'all_observations_rejected', 'No observations satisfied run constraints.' );
			}

			// 4. Deduplicate against existing database rows by observation_hash.
			$existing = $this->fetch_existing_hashes( $tables['observations'], array_keys( $seen_hashes ) );
			if ( ! $existing['ok'] ) {
				throw new RuntimeException();
			}

			$to_insert = array();
			foreach ( $to_check as $idx => $entry ) {
				$hash = $entry['row']['observation_hash'];
				if ( array_key_exists( $hash, $existing['map'] ) ) {
					$existing_id     = $existing['map'][ $hash ];
					$results[ $idx ] = $this->item_outcome( $idx, 'duplicate', 'duplicate_in_database', 'Observation already exists in database.', $existing_id, $hash, $entry['row']['observation_status'], $entry['warnings'] );
					$this->propagate_duplicate_id( $results, $hash, $existing_id );
					continue;
				}
				$to_insert[ $idx ] = $entry;
			}

			// 5. Insert novel rows preserving SQL NULL values and exact DECIMAL strings.
			foreach ( $to_insert as $idx => $entry ) {
				$ins = $this->execute_row_insert( $tables['observations'], $entry['row'] );
				if ( ! $ins['ok'] ) {
					throw new RuntimeException();
				}
				$results[ $idx ] = $this->item_outcome( $idx, 'inserted', null, 'Observation inserted.', $ins['insert_id'], $entry['row']['observation_hash'], $entry['row']['observation_status'], $entry['warnings'] );
				$this->propagate_duplicate_id( $results, $entry['row']['observation_hash'], $ins['insert_id'] );
			}

			// 6. Commit atomic scope; roll back and clear tentative inserts if commit fails.
			$committing = true;
			if ( ! $this->command( 'COMMIT' ) || ! $this->same_connection() ) {
				throw new RuntimeException();
			}
		} catch ( Throwable $error ) {
			$clean = $started && $this->rollback();
			// A lost COMMIT response may mean the write succeeded. Retry by hash.
			$rolled = $clean && ! $committing;
			$code = ! $started ? 'transaction_start_failed' : 'database_error';
			if ( $committing ) {
				$code = 'commit_outcome_unknown';
			} elseif ( $started && ! $clean ) {
				$code = 'transaction_rollback_failed';
			}
			$message = $rolled ? 'Observation writes rolled back.' : 'Write not confirmed. Check transaction state before retrying.';
			foreach ( $staged as $idx => $entry ) {
				if ( 'rejected' === ( $results[ $idx ]['status'] ?? '' ) ) {
					unset( $staged[ $idx ] );
				}
			}
			$this->mark_entries_failed( $results, $staged, $code, $message );
			return $this->finalize_batch_response( $run_id, $items, $results, $rolled, 'failed', $code, $message );
		} finally {
			$this->in_local_tx = false;
			$this->connection_id = 0;
		}

		$has_rejected = false;
		foreach ( $results as $r ) {
			if ( 'rejected' === $r['status'] ) {
				$has_rejected = true;
				break;
			}
		}
		return $this->finalize_batch_response(
			$run_id,
			$items,
			$results,
			false,
			$has_rejected ? 'partial' : 'completed',
			null,
			$has_rejected ? 'Batch processed with validation rejections.' : 'Batch processed.'
		);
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
		$runs = $tables['runs'] ?? '';
		$obs  = $tables['observations'] ?? '';
		return ( is_string( $runs ) && is_string( $obs ) && preg_match( '/^[A-Za-z0-9_]+$/D', $runs ) && preg_match( '/^[A-Za-z0-9_]+$/D', $obs ) )
			? array( 'runs' => $runs, 'observations' => $obs )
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

	private function unpack_batch_item( $idx, $raw_item, array $shared_ctx, array $audits_map ): array {
		if ( ! is_array( $raw_item ) ) {
			return array( 'ok' => false, 'code' => 'invalid_observation_item', 'message' => 'Batch item must be an array.' );
		}
		if ( array_key_exists( 'observation', $raw_item ) ) {
			if ( ! is_array( $raw_item['observation'] ) ) {
				return array( 'ok' => false, 'code' => 'invalid_observation_item', 'message' => 'Item observation field must be an array.' );
			}
			if ( array_key_exists( 'audit', $raw_item ) && null !== $raw_item['audit'] && ! is_array( $raw_item['audit'] ) ) {
				return array( 'ok' => false, 'code' => 'invalid_audit_payload', 'message' => 'Item audit field must be an array or null.' );
			}
			if ( array_key_exists( 'context', $raw_item ) && null !== $raw_item['context'] && ! is_array( $raw_item['context'] ) ) {
				return array( 'ok' => false, 'code' => 'invalid_context_payload', 'message' => 'Item context field must be an array.' );
			}
			$obs   = $raw_item['observation'];
			if ( isset( $raw_item['audit'], $audits_map[ $idx ] ) && $raw_item['audit'] !== $audits_map[ $idx ] ) {
				return array( 'ok' => false, 'code' => 'conflicting_audit', 'message' => 'Conflicting audit payloads.' );
			}
			$audit = $raw_item['audit'] ?? ( $audits_map[ $idx ] ?? null );
			$ctx   = array_merge( $shared_ctx, $raw_item['context'] ?? array() );
		} else {
			$obs   = $raw_item;
			$audit = $audits_map[ $idx ] ?? null;
			$ctx   = $shared_ctx;
		}
		if ( null !== $audit && ! is_array( $audit ) ) {
			return array( 'ok' => false, 'code' => 'invalid_audit_payload', 'message' => 'Mapped audit metadata must be an array or null.' );
		}
		unset( $ctx['geographic_scope_verified'] );
		return array( 'ok' => true, 'observation' => $obs, 'audit' => $audit, 'context' => $ctx );
	}

	private function verify_row_contract( array $row, int $expected_run_id ): bool {
		if ( array_keys( $row ) !== array_keys( self::INSERT_COLUMNS ) || ( $row['run_id'] ?? null ) !== $expected_run_id ) {
			return false;
		}
		foreach ( self::INSERT_COLUMNS as $col => $type ) {
			$val = $row[ $col ];
			$ok  = match ( $type ) {
				'int'             => is_int( $val ) && $val > 0,
				'flag'            => 0 === $val || 1 === $val,
				'hash'            => is_string( $val ) && 1 === preg_match( '/^[0-9a-f]{64}$/D', $val ),
				'decimal_16_4'    => null === $val || ( is_string( $val ) && 1 === preg_match( '/^[0-9]{1,12}\.[0-9]{4}$/D', $val ) ),
				'decimal_16_6'    => null === $val || ( is_string( $val ) && 1 === preg_match( '/^[0-9]{1,10}\.[0-9]{6}$/D', $val ) ),
				'decimal_18_6'    => null === $val || ( is_string( $val ) && 1 === preg_match( '/^[0-9]{1,12}\.[0-9]{6}$/D', $val ) ),
				'nullable_string' => null === $val || is_string( $val ),
				'datetime'        => is_string( $val ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $val ),
				default           => is_string( $val ),
			};
			if ( ! $ok ) {
				return false;
			}
		}
		return true;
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

	private function lock_and_verify_running_run( string $runs_table, int $run_id ): array {
		$this->reset_db_error();
		$sql = $this->db->prepare( "SELECT id, status, geographic_scope, sources_attempted, finished_at_utc FROM {$runs_table} WHERE id = %d LIMIT 1 FOR UPDATE", $run_id );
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
		if ( ! is_array( $row ) || empty( $row ) || (int) ( $row['id'] ?? 0 ) !== $run_id ) {
			return array( 'ok' => false, 'code' => 'run_not_found', 'message' => 'Collection run does not exist.' );
		}
		if ( 'running' !== ( $row['status'] ?? '' ) || ! empty( $row['finished_at_utc'] ) ) {
			return array( 'ok' => false, 'code' => 'run_not_running', 'message' => 'Collection run is not in running state.' );
		}
		$scope = isset( $row['geographic_scope'] ) && is_string( $row['geographic_scope'] ) ? trim( $row['geographic_scope'] ) : '';
		if ( '' === $scope || ( 'unspecified' !== $scope && ! preg_match( '/^[a-z0-9][a-z0-9_-]{1,47}$/D', $scope ) ) ) {
			return array( 'ok' => false, 'code' => 'invalid_run_metadata', 'message' => 'Collection run has invalid geographic_scope metadata.' );
		}

		$sources = null;
		if ( isset( $row['sources_attempted'] ) ) {
			try {
				$decoded = json_decode( (string) $row['sources_attempted'], false, 16, JSON_THROW_ON_ERROR );
			} catch ( JsonException $e ) {
				return array( 'ok' => false, 'code' => 'invalid_run_metadata', 'message' => 'Collection run has corrupt sources_attempted metadata.' );
			}
			if ( ! is_array( $decoded ) ) {
				return array( 'ok' => false, 'code' => 'invalid_run_metadata', 'message' => 'Collection run sources_attempted must decode to a list.' );
			}
			$allow = array();
			foreach ( $decoded as $src ) {
				if ( ! is_string( $src ) || ! in_array( $src, array( 'digikala_fresh', 'snapp_market' ), true ) ) {
					return array( 'ok' => false, 'code' => 'invalid_run_metadata', 'message' => 'Collection run contains an unsupported retail source.' );
				}
				$allow[ $src ] = true;
			}
			$sources = $allow;
		}
		return array( 'ok' => true, 'geographic_scope' => $scope, 'sources' => $sources );
	}

	private function check_run_constraints( array $row, ?array $allowed_sources, string $run_scope ): ?string {
		if ( null !== $allowed_sources && ! isset( $allowed_sources[ $row['source'] ] ) ) {
			return 'source_not_in_run';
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

	private function fetch_existing_hashes( string $obs_table, array $hashes ): array {
		if ( empty( $hashes ) ) {
			return array( 'ok' => true, 'map' => array() );
		}
		$placeholders = implode( ', ', array_fill( 0, count( $hashes ), '%s' ) );
		$this->reset_db_error();
		$sql = $this->db->prepare( "SELECT id, observation_hash FROM {$obs_table} WHERE observation_hash IN ({$placeholders})", ...$hashes );
		if ( ! is_string( $sql ) || '' === trim( $sql ) ) {
			return array( 'ok' => false );
		}
		$rows = $this->db->get_results( $sql, defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
		if ( ! is_array( $rows ) || '' !== $this->last_db_error() ) {
			return array( 'ok' => false );
		}
		$map = array();
		foreach ( $rows as $r ) {
			if ( is_object( $r ) ) {
				$r = get_object_vars( $r );
			}
			if ( is_array( $r ) && isset( $r['observation_hash'] ) && is_string( $r['observation_hash'] ) ) {
				$map[ $r['observation_hash'] ] = isset( $r['id'] ) && (int) $r['id'] > 0 ? (int) $r['id'] : null;
			}
		}
		return array( 'ok' => true, 'map' => $map );
	}

	private function execute_row_insert( string $obs_table, array $row ): array {
		$col_names    = array();
		$placeholders = array();
		$bind_values  = array();
		foreach ( self::INSERT_COLUMNS as $col => $type ) {
			$col_names[] = $col;
			$val         = $row[ $col ];
			if ( null === $val ) {
				$placeholders[] = 'NULL';
			} elseif ( 'int' === $type || 'flag' === $type ) {
				$placeholders[] = '%d';
				$bind_values[]  = (int) $val;
			} else {
				$placeholders[] = '%s';
				$bind_values[]  = (string) $val;
			}
		}
		// wpdb may retry a query on a fresh autocommit connection after a disconnect.
		$bind_values[] = $this->connection_id;
		$template = sprintf( 'INSERT INTO %s (%s) SELECT %s FROM DUAL WHERE CONNECTION_ID() = %%d', $obs_table, implode( ', ', $col_names ), implode( ', ', $placeholders ) );
		$this->reset_db_error();
		$sql = $this->db->prepare( $template, ...$bind_values );
		if ( ! is_string( $sql ) || '' === trim( $sql ) ) {
			return array( 'ok' => false );
		}
		$affected = $this->db->query( $sql );
		if ( 1 !== $affected || '' !== $this->last_db_error() ) {
			return array( 'ok' => false );
		}
		$insert_id = isset( $this->db->insert_id ) && (int) $this->db->insert_id > 0 ? (int) $this->db->insert_id : null;
		return array( 'ok' => null !== $insert_id, 'insert_id' => $insert_id );
	}

	private function propagate_duplicate_id( array &$results, string $hash, ?int $obs_id ): void {
		if ( null === $obs_id ) {
			return;
		}
		foreach ( $results as $k => $entry ) {
			if ( 'duplicate' === $entry['status'] && $hash === $entry['observation_hash'] && null === $entry['observation_id'] ) {
				$results[ $k ]['observation_id'] = $obs_id;
			}
		}
	}

	private function mark_entries_failed( array &$results, array $entries, string $code, string $message ): void {
		foreach ( $entries as $idx => $entry ) {
			$results[ $idx ] = $this->item_outcome( $idx, 'failed', $code, $message, null, $entry['row']['observation_hash'] ?? null, $entry['row']['observation_status'] ?? null, $entry['warnings'] ?? array() );
		}
	}

	private function item_outcome(
		$index,
		string $status,
		?string $code,
		string $message,
		?int $observation_id = null,
		?string $observation_hash = null,
		?string $observation_status = null,
		array $warnings = array()
	): array {
		return array(
			'index' => $index, 'status' => $status, 'code' => $code, 'message' => $message,
			'observation_id' => $observation_id, 'observation_hash' => $observation_hash,
			'observation_status' => $observation_status, 'warnings' => array_values( $warnings ),
		);
	}

	private function batch_abort( int $run_id, array $items, string $status, string $code, string $message, bool $rolled_back ): array {
		$results = array();
		foreach ( array_keys( $items ) as $idx ) {
			$results[ $idx ] = $this->item_outcome( $idx, $status, $code, $message );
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
		$indexes         = array( 'inserted' => array(), 'duplicate' => array(), 'rejected' => array(), 'failed' => array() );
		foreach ( array_keys( $items ) as $idx ) {
			$res                     = $results[ $idx ] ?? $this->item_outcome( $idx, 'failed', 'unprocessed_item', 'Item was not processed.' );
			$ordered_results[ $idx ] = $res;
			$bucket                  = isset( $indexes[ $res['status'] ] ) ? $res['status'] : 'failed';
			$indexes[ $bucket ][]    = $idx;
		}
		$counts = array(
			'total' => count( $items ), 'inserted' => count( $indexes['inserted'] ),
			'duplicate' => count( $indexes['duplicate'] ), 'rejected' => count( $indexes['rejected'] ),
			'failed' => count( $indexes['failed'] ),
		);
		$ok = in_array( $batch_status, array( 'completed', 'partial' ), true ) && 0 === $counts['failed'] && ! $rolled_back;
		return array(
			'ok' => $ok, 'status' => $batch_status, 'code' => $code, 'message' => $message,
			'run_id' => $run_id, 'rolled_back' => $rolled_back, 'counts' => $counts,
			'indexes' => $indexes, 'results' => $ordered_results,
		);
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
