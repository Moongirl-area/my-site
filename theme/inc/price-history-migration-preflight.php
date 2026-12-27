<?php
/**
 * Soodpaz Phase 7.2C — Read-Only Price History Concurrency Migration Preflight Inspector.
 *
 * Target path: theme/inc/price-history-migration-preflight.php
 *
 * Read-only preflight inspector for the active-price-history uniqueness migration
 * (`identity_hash` + `STORED` generated `active_identity_key` + `UNIQUE KEY uniq_active_identity_key`).
 * Performs zero writes, DDL, option mutations, locks, transactions, or session changes.
 *
 * @package Soodpaz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'sp_price_schema_tables' ) && file_exists( __DIR__ . '/price-schema.php' ) ) {
	require_once __DIR__ . '/price-schema.php';
}

final class SP_Price_History_Migration_Preflight {

	public const DEFAULT_PAGE_SIZE    = 100;
	public const MAX_PAGE_SIZE        = 250;
	public const DEFAULT_SAFETY_LIMIT = 5000;
	public const MAX_SAFETY_LIMIT     = 50000;
	public const DEFAULT_MAX_ISSUES   = 100;
	public const HARD_MAX_ISSUES      = 500;

	private const ALLOWED_SCOPES     = array( 'reference', 'brand' );
	private const ALLOWED_CONFIDENCE = array( 'high', 'medium', 'low' );
	private const ALLOWED_OPTIONS    = array(
		'page_size' => true, 'limit' => true, 'safety_limit' => true,
		'max_rows' => true, 'max_reported_issues' => true, 'ingredients' => true,
	);

	private const UNKNOWN_BRAND_TOKENS = array( '', 'unknown', 'unbranded', 'none', 'null', 'other', 'misc', 'generic', 'n/a', 'na' );
	private const INVALID_GEO_TOKENS   = array(
		'', 'unknown', 'unverified', 'any', 'all', '*', 'default', 'national', 'iran',
		'none', 'null', 'n/a', 'na', 'mixed', 'conflict', 'auto', 'city', 'other', 'misc',
	);

	/** @var array<string,string> */
	private const HISTORY_REQUIRED_COLUMNS = array(
		'id' => 'bigint_pk', 'proposal_id' => 'bigint_nullable', 'run_id' => 'bigint_nullable',
		'price_scope' => 'varchar:16', 'ingredient_key' => 'varchar:64', 'brand_id' => 'varchar:64',
		'brand_name' => 'varchar:120', 'variant_id' => 'varchar:96', 'compatibility_key' => 'text_full',
		'compatibility_hash' => 'char:64', 'variant_name_fa' => 'varchar:191', 'geographic_scope' => 'varchar:48',
		'unit' => 'varchar:32', 'approved_price' => 'decimal:16,2', 'approval_source' => 'varchar:32',
		'confidence' => 'varchar:16', 'sample_count' => 'int_unsigned', 'source_count' => 'smallint_unsigned',
		'is_current' => 'tinyint_flag', 'approved_by' => 'bigint_unsigned', 'observed_at_utc' => 'datetime_nullable',
		'effective_from_utc' => 'datetime_not_null', 'superseded_at_utc' => 'datetime_nullable',
		'audit_json' => 'longtext_nullable',
	);

	/** @var array<string,string> */
	private const PROPOSALS_REQUIRED_COLUMNS = array(
		'id' => 'bigint_pk', 'run_id' => 'bigint_unsigned', 'proposal_hash' => 'char:64',
		'proposal_scope' => 'varchar:16', 'ingredient_key' => 'varchar:64', 'brand_id' => 'varchar:64',
		'brand_name' => 'varchar:120', 'variant_id' => 'varchar:96', 'compatibility_key' => 'text_full',
		'compatibility_hash' => 'char:64', 'variant_name_fa' => 'varchar:191', 'geographic_scope' => 'varchar:48',
		'unit' => 'varchar:32', 'proposed_price' => 'decimal:16,2', 'exact_price' => 'decimal:18,6',
		'approval_status' => 'varchar:20', 'approved_price' => 'decimal_nullable:16,2',
		'reviewed_by' => 'bigint_nullable', 'reviewed_at_utc' => 'datetime_nullable',
		'created_at_utc' => 'datetime_not_null', 'audit_json' => 'longtext_nullable',
	);

	/** @var array<int,string> */
	private const HISTORY_SCAN_BASE_COLUMNS = array(
		'id', 'proposal_id', 'run_id', 'price_scope', 'ingredient_key', 'brand_id', 'brand_name',
		'variant_id', 'compatibility_key', 'compatibility_hash', 'variant_name_fa', 'geographic_scope',
		'unit', 'approved_price', 'approval_source', 'confidence', 'sample_count', 'source_count',
		'is_current', 'approved_by', 'observed_at_utc', 'effective_from_utc', 'superseded_at_utc',
	);

	private object $db;
	private ?string $prefix_override;
	private int $default_page_size;
	private int $default_safety_limit;

	public function __construct(
		?object $db = null,
		?string $prefix_override = null,
		int $default_page_size = self::DEFAULT_PAGE_SIZE,
		int $default_safety_limit = self::DEFAULT_SAFETY_LIMIT
	) {
		$resolved = $db ?? ( $GLOBALS['wpdb'] ?? null );
		if (
			! is_object( $resolved )
			|| ! method_exists( $resolved, 'prepare' )
			|| ! method_exists( $resolved, 'get_var' )
			|| ! method_exists( $resolved, 'get_row' )
			|| ! method_exists( $resolved, 'get_results' )
		) {
			throw new InvalidArgumentException( 'A valid $wpdb-compatible database object is required.' );
		}
		if ( $default_page_size < 1 || $default_page_size > self::MAX_PAGE_SIZE ) {
			throw new InvalidArgumentException( 'default_page_size must be between 1 and ' . self::MAX_PAGE_SIZE . '.' );
		}
		if ( $default_safety_limit < 1 || $default_safety_limit > self::MAX_SAFETY_LIMIT ) {
			throw new InvalidArgumentException( 'default_safety_limit must be between 1 and ' . self::MAX_SAFETY_LIMIT . '.' );
		}

		$this->db                   = $resolved;
		$this->prefix_override      = $prefix_override;
		$this->default_page_size    = $default_page_size;
		$this->default_safety_limit = $default_safety_limit;
	}

	/**
	 * Execute a read-only preflight inspection of `sp_price_history` and `sp_price_proposals`.
	 *
	 * @param array<string,mixed> $options Optional `page_size`, `safety_limit`, `max_reported_issues`, `ingredients`.
	 * @return array<string,mixed>
	 */
	public function inspect( array $options = array() ): array {
		$state = $this->init_report_state();

		if ( ! $this->schema_helpers_ready() ) {
			$state['schema_blockers'][] = array(
				'code' => 'missing_schema_helpers', 'table' => '', 'target' => 'price-schema.php',
				'detail' => 'Required price-schema.php helper functions are not loaded.',
			);
			return $this->finalize_report( 'blocked', 'missing_schema_helpers', 'Required price-schema.php helper functions are not loaded.', $state );
		}

		$opt_res = $this->validate_options( $options );
		if ( ! $opt_res['ok'] ) {
			$state['schema_blockers'][] = array(
				'code' => $opt_res['code'], 'table' => '', 'target' => 'options', 'detail' => $opt_res['message'],
			);
			return $this->finalize_report( 'blocked', $opt_res['code'], $opt_res['message'], $state );
		}
		$cfg           = $opt_res['config'];
		$state['scan'] = $this->empty_scan_report( $cfg['page_size'], $cfg['safety_limit'] );
		if ( null === $cfg['catalog'] ) {
			$state['unverified'][] = 'ingredient_catalog_membership';
		}

		$tables = $this->resolve_target_tables();
		if ( null === $tables ) {
			$state['metadata_errors'][] = array(
				'step' => 'resolve_schema_tables', 'table' => null, 'code' => 'invalid_table_prefix',
				'message' => 'Could not resolve validated table names from sp_price_schema_tables().',
			);
			return $this->finalize_report( 'database_error', 'invalid_table_prefix', 'Could not resolve validated price schema table names.', $state );
		}

		// Catalog shape alone cannot establish that CHECK constraints are enforced.
		$state['unverified'][] = 'history_check_constraint_enforcement';

		$state['server']              = $this->observe_server( $state['metadata_errors'], $state['unverified'] );
		$history_meta                 = $this->inspect_table_metadata( $tables['history'], self::HISTORY_REQUIRED_COLUMNS, true, $state['metadata_errors'], $state['unsupported_reasons'], $state['schema_blockers'] );
		$proposals_meta               = $this->inspect_table_metadata( $tables['proposals'], self::PROPOSALS_REQUIRED_COLUMNS, false, $state['metadata_errors'], $state['unsupported_reasons'], $state['schema_blockers'] );
		$state['gen_col_capability']  = $this->evaluate_generated_column_capability( $state['server'], $history_meta, $state['unsupported_reasons'], $state['unverified'] );

		if ( $history_meta['exists'] && empty( $history_meta['missing_scan_columns'] ) && empty( $state['metadata_errors'] ) ) {
			$this->scan_history_rows( $tables['history'], $history_meta, $cfg, $state );
		}

		unset( $history_meta['missing_scan_columns'], $proposals_meta['missing_scan_columns'] );
		$state['tables'] = array( 'history' => $history_meta, 'proposals' => $proposals_meta );

		$state['already_migrated'] = $history_meta['migration_columns']['identity_hash']['valid']
			&& $history_meta['migration_columns']['active_identity_key']['valid']
			&& $history_meta['migration_columns']['active_identity_key']['expression_verified']
			&& $history_meta['target_unique_index_present'];

		// Strict status precedence: database_error > unsupported > blocked > incomplete > complete.
		if ( ! empty( $state['metadata_errors'] ) ) {
			return $this->finalize_report(
				'database_error',
				$state['metadata_errors'][0]['code'],
				'One or more database metadata or row-scan queries failed; preflight cannot certify migration safety.',
				$state
			);
		}

		if ( ! empty( $state['unsupported_reasons'] ) ) {
			return $this->finalize_report(
				'unsupported',
				$state['unsupported_reasons'][0]['code'],
				'Database engine, character set, or observed server version does not support the required active-history constraint.',
				$state
			);
		}

		$sc             = $state['scan_counts'];
		$has_row_blocks = ( $sc['duplicate_active_identities'] + $sc['malformed_current_flags'] + $sc['conflicting_rows'] + $sc['invalid_rows'] ) > 0;
		if ( ! empty( $state['schema_blockers'] ) || $has_row_blocks ) {
			$primary = ! empty( $state['schema_blockers'] )
				? $state['schema_blockers'][0]['code']
				: ( $sc['duplicate_active_identities'] > 0
					? 'duplicate_active_identities_detected'
					: ( $sc['malformed_current_flags'] > 0
						? 'malformed_current_flags_detected'
						: ( $sc['compatibility_hash_mismatches'] > 0
							? 'compatibility_hash_mismatch_detected'
							: ( $sc['conflicting_rows'] > 0 ? 'conflicting_history_rows_detected' : 'invalid_history_rows_detected' ) ) ) );

			return $this->finalize_report(
				'blocked',
				$primary,
				'Migration is blocked by existing schema or price-history data anomalies that must be resolved first.',
				$state
			);
		}

		if ( ! $state['scan']['started'] || ! $state['scan']['is_complete'] || $state['scan']['limit_reached'] ) {
			return $this->finalize_report(
				'incomplete',
				'safety_limit_reached',
				'History row scan reached safety_limit before examining all rows; refusing to certify migration on partial results.',
				$state
			);
		}

		$msg = $state['already_migrated']
			? 'Data scan completed; schema metadata was observed. Concurrent writes and migration coordination remain unverified.'
			: 'Data scan completed with no detected duplicates or invalid rows; migration prerequisites remain unverified.';

		return $this->finalize_report( 'complete', null, $msg, $state );
	}

	private function schema_helpers_ready(): bool {
		return function_exists( 'sp_price_schema_tables' )
			&& function_exists( 'sp_price_compatibility_hash' )
			&& function_exists( 'sp_price_format_decimal' )
			&& function_exists( 'sp_price_to_utc_datetime' );
	}

	/**
	 * @param array<string,mixed> $options
	 * @return array{ok:bool, code?:string, message?:string, config?:array<string,mixed>}
	 */
	private function validate_options( array $options ): array {
		foreach ( array_keys( $options ) as $k ) {
			if ( ! is_string( $k ) || ! isset( self::ALLOWED_OPTIONS[ $k ] ) ) {
				return array( 'ok' => false, 'code' => 'invalid_preflight_options', 'message' => 'Unsupported option supplied to preflight inspector.' );
			}
		}

		$has_page  = array_key_exists( 'page_size', $options ) && null !== $options['page_size'];
		$has_limit = array_key_exists( 'limit', $options ) && null !== $options['limit'];
		if ( $has_page && $has_limit && $options['page_size'] !== $options['limit'] ) {
			return array( 'ok' => false, 'code' => 'invalid_page_size', 'message' => 'Conflicting page_size and limit options.' );
		}
		$page_size = $has_page ? $options['page_size'] : ( $has_limit ? $options['limit'] : $this->default_page_size );
		if ( ! is_int( $page_size ) || $page_size < 1 || $page_size > self::MAX_PAGE_SIZE ) {
			return array( 'ok' => false, 'code' => 'invalid_page_size', 'message' => 'page_size must be an integer between 1 and ' . self::MAX_PAGE_SIZE . '.' );
		}

		$has_sl  = array_key_exists( 'safety_limit', $options ) && null !== $options['safety_limit'];
		$has_max = array_key_exists( 'max_rows', $options ) && null !== $options['max_rows'];
		if ( $has_sl && $has_max && $options['safety_limit'] !== $options['max_rows'] ) {
			return array( 'ok' => false, 'code' => 'invalid_safety_limit', 'message' => 'Conflicting safety_limit and max_rows options.' );
		}
		$safety_limit = $has_sl ? $options['safety_limit'] : ( $has_max ? $options['max_rows'] : $this->default_safety_limit );
		if ( ! is_int( $safety_limit ) || $safety_limit < 1 || $safety_limit > self::MAX_SAFETY_LIMIT ) {
			return array( 'ok' => false, 'code' => 'invalid_safety_limit', 'message' => 'safety_limit must be an integer between 1 and ' . self::MAX_SAFETY_LIMIT . '.' );
		}

		$max_issues = array_key_exists( 'max_reported_issues', $options ) && null !== $options['max_reported_issues']
			? $options['max_reported_issues']
			: self::DEFAULT_MAX_ISSUES;
		if ( ! is_int( $max_issues ) || $max_issues < 1 || $max_issues > self::HARD_MAX_ISSUES ) {
			return array( 'ok' => false, 'code' => 'invalid_max_reported_issues', 'message' => 'max_reported_issues must be an integer between 1 and ' . self::HARD_MAX_ISSUES . '.' );
		}

		$catalog = null;
		if ( array_key_exists( 'ingredients', $options ) && null !== $options['ingredients'] ) {
			if ( ! is_array( $options['ingredients'] ) ) {
				return array( 'ok' => false, 'code' => 'invalid_ingredients_catalog', 'message' => 'ingredients option must be an array.' );
			}
			$catalog = $options['ingredients'];
		} elseif ( function_exists( 'sp_ingredients' ) ) {
			$loaded  = sp_ingredients();
			$catalog = is_array( $loaded ) ? $loaded : null;
		}

		return array(
			'ok'     => true,
			'config' => array(
				'page_size'    => $page_size,
				'safety_limit' => $safety_limit,
				'max_issues'   => $max_issues,
				'catalog'      => $catalog,
			),
		);
	}

	/**
	 * @return array{history:string, proposals:string}|null
	 */
	private function resolve_target_tables(): ?array {
		try {
			$tables = sp_price_schema_tables( $this->db, $this->prefix_override );
		} catch ( Throwable $e ) {
			return null;
		}
		$history   = $tables['history'] ?? '';
		$proposals = $tables['proposals'] ?? '';
		return (
			is_string( $history )
			&& is_string( $proposals )
			&& 1 === preg_match( '/^[A-Za-z0-9_]+$/D', $history )
			&& 1 === preg_match( '/^[A-Za-z0-9_]+$/D', $proposals )
		)
			? array( 'history' => $history, 'proposals' => $proposals )
			: null;
	}

	/**
	 * @param array<int,array<string,mixed>> $metadata_errors
	 * @param array<int,string>              $unverified
	 * @return array{product:string, version:?string, version_comment:?string, strict_sql_mode:string}
	 */
	private function observe_server( array &$metadata_errors, array &$unverified ): array {
		$ver_res = $this->query_scalar( 'SELECT VERSION()' );
		if ( $ver_res['error'] ) {
			$metadata_errors[] = array( 'step' => 'observe_server_version', 'table' => null, 'code' => 'server_version_query_failed', 'message' => 'Failed to read database server VERSION().' );
		}
		$raw_version = is_string( $ver_res['value'] ) && '' !== trim( $ver_res['value'] )
			? $this->sanitize_server_banner( $ver_res['value'] )
			: null;
		if ( null === $raw_version ) {
			$unverified[] = 'server_version';
		}

		$comment_res = $this->query_scalar( 'SELECT @@version_comment' );
		if ( $comment_res['error'] ) {
			$metadata_errors[] = array( 'step' => 'observe_version_comment', 'table' => null, 'code' => 'version_comment_query_failed', 'message' => 'Failed to read database @@version_comment.' );
		}
		$raw_comment = is_string( $comment_res['value'] ) && '' !== trim( $comment_res['value'] )
			? $this->sanitize_server_banner( $comment_res['value'] )
			: null;

		$mode_res = $this->query_scalar( 'SELECT @@SESSION.sql_mode' );
		if ( $mode_res['error'] ) {
			$metadata_errors[] = array( 'step' => 'observe_sql_mode', 'table' => null, 'code' => 'sql_mode_query_failed', 'message' => 'Failed to read session sql_mode.' );
		}
		$strict_mode = 'unverified';
		if ( is_string( $mode_res['value'] ) ) {
			$upper       = strtoupper( $mode_res['value'] );
			$strict_mode = ( str_contains( $upper, 'STRICT_TRANS_TABLES' ) || str_contains( $upper, 'STRICT_ALL_TABLES' ) ) ? 'enabled' : 'disabled';
		} else {
			$unverified[] = 'strict_sql_mode';
		}

		$combined = strtolower( ( $raw_version ?? '' ) . ' ' . ( $raw_comment ?? '' ) );
		if ( str_contains( $combined, 'mariadb' ) ) {
			$product = 'mariadb';
		} elseif ( str_contains( $combined, 'percona' ) ) {
			$product = 'percona';
		} elseif ( str_contains( $combined, 'mysql' ) ) {
			$product = 'mysql';
		} else {
			$product      = 'unknown';
			$unverified[] = 'server_product_identity';
		}

		return array(
			'product'         => $product,
			'version'         => $raw_version,
			'version_comment' => $raw_comment,
			'strict_sql_mode' => $strict_mode,
		);
	}

	/**
	 * @param array<string,string>           $required_columns
	 * @param array<int,array<string,mixed>> $metadata_errors
	 * @param array<int,array<string,mixed>> $unsupported_reasons
	 * @param array<int,array<string,mixed>> $schema_blockers
	 * @return array<string,mixed>
	 */
	private function inspect_table_metadata(
		string $table_name,
		array $required_columns,
		bool $is_history,
		array &$metadata_errors,
		array &$unsupported_reasons,
		array &$schema_blockers
	): array {
		$report     = $this->empty_table_report( $table_name, $is_history );
		$like       = method_exists( $this->db, 'esc_like' ) ? $this->db->esc_like( $table_name ) : addcslashes( $table_name, '_%\\' );
		$exists_sql = $this->db->prepare( 'SHOW TABLES LIKE %s', $like );

		if ( ! is_string( $exists_sql ) || '' === trim( $exists_sql ) ) {
			$metadata_errors[] = array( 'step' => 'show_tables', 'table' => $table_name, 'code' => 'prepare_show_tables_failed', 'message' => 'Failed to prepare SHOW TABLES query.' );
			return $report;
		}

		$exists_res = $this->query_scalar( $exists_sql );
		if ( $exists_res['error'] ) {
			$metadata_errors[] = array( 'step' => 'show_tables', 'table' => $table_name, 'code' => 'show_tables_query_failed', 'message' => 'Database error while checking table existence.' );
			return $report;
		}
		if ( $exists_res['value'] !== $table_name ) {
			$schema_blockers[] = array( 'code' => 'missing_required_table', 'table' => $table_name, 'target' => $table_name, 'detail' => 'Required pricing table does not exist.' );
			return $report;
		}
		$report['exists'] = true;

		$status_sql = $this->db->prepare( 'SHOW TABLE STATUS LIKE %s', $like );
		if ( is_string( $status_sql ) && '' !== trim( $status_sql ) ) {
			$this->reset_db_error();
			$st_row = $this->db->get_row( $status_sql, defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
			if ( false === $st_row || '' !== $this->last_db_error() ) {
				$metadata_errors[] = array( 'step' => 'show_table_status', 'table' => $table_name, 'code' => 'show_table_status_failed', 'message' => 'Database error while reading SHOW TABLE STATUS.' );
			} elseif ( is_array( $st_row ) || is_object( $st_row ) ) {
				$nst                 = array_change_key_case( is_object( $st_row ) ? get_object_vars( $st_row ) : $st_row, CASE_LOWER );
				$report['engine']    = isset( $nst['engine'] ) && is_string( $nst['engine'] ) && '' !== trim( $nst['engine'] ) ? trim( $nst['engine'] ) : null;
				$report['collation'] = isset( $nst['collation'] ) && is_string( $nst['collation'] ) && '' !== trim( $nst['collation'] ) ? trim( $nst['collation'] ) : null;
			}
		}

		$create_ddl = null;
		$this->reset_db_error();
		$cr_row = $this->db->get_row( "SHOW CREATE TABLE `{$table_name}`", defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
		if ( false === $cr_row || '' !== $this->last_db_error() ) {
			$metadata_errors[] = array( 'step' => 'show_create_table', 'table' => $table_name, 'code' => 'show_create_table_failed', 'message' => 'Database error while reading SHOW CREATE TABLE.' );
		} elseif ( is_array( $cr_row ) || is_object( $cr_row ) ) {
			$ncr  = array_change_key_case( is_object( $cr_row ) ? get_object_vars( $cr_row ) : $cr_row, CASE_LOWER );
			$vals = array_values( $ncr );
			$create_ddl = isset( $ncr['create table'] ) && is_string( $ncr['create table'] )
				? $ncr['create table']
				: ( isset( $vals[1] ) && is_string( $vals[1] ) ? $vals[1] : null );
		}

		if ( null === $report['engine'] && is_string( $create_ddl ) && preg_match( '/\bENGINE\s*=\s*([A-Za-z0-9_]+)/i', $create_ddl, $em ) ) {
			$report['engine'] = $em[1];
		}
		if ( null === $report['collation'] && is_string( $create_ddl ) ) {
			if ( preg_match( '/\bCOLLATE\s*=\s*([A-Za-z0-9_]+)/i', $create_ddl, $cm ) ) {
				$report['collation'] = $cm[1];
			} elseif ( preg_match( '/\b(?:DEFAULT\s+)?(?:CHARACTER\s+SET|CHARSET)\s*=\s*([A-Za-z0-9_]+)/i', $create_ddl, $chm ) ) {
				$report['collation'] = strtolower( $chm[1] );
			}
		}

		if ( null === $report['engine'] ) {
			$metadata_errors[] = array( 'step' => 'verify_storage_engine', 'table' => $table_name, 'code' => 'storage_engine_unreadable', 'message' => 'Could not determine table storage engine.' );
		} elseif ( 'innodb' !== strtolower( $report['engine'] ) ) {
			$unsupported_reasons[] = array(
				'code' => 'unsupported_storage_engine', 'target' => $table_name,
				'detail' => 'InnoDB is required for transactional row locking and atomic active-key enforcement; observed ' . $report['engine'] . '.',
			);
		}

		if ( null !== $report['collation'] && ! str_starts_with( strtolower( $report['collation'] ), 'utf8mb4' ) ) {
			$unsupported_reasons[] = array(
				'code' => 'unsupported_table_charset', 'target' => $table_name,
				'detail' => 'utf8mb4 charset/collation is required for Persian text and hash fidelity; observed ' . $report['collation'] . '.',
			);
		}

		$this->reset_db_error();
		$col_rows = $this->db->get_results( "SHOW FULL COLUMNS FROM `{$table_name}`", defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
		if ( ! is_array( $col_rows ) || '' !== $this->last_db_error() || empty( $col_rows ) ) {
			$metadata_errors[] = array( 'step' => 'show_full_columns', 'table' => $table_name, 'code' => 'show_columns_failed', 'message' => 'Database error or empty result while reading table columns.' );
		} else {
			foreach ( $col_rows as $cr ) {
				$nc    = array_change_key_case( is_object( $cr ) ? get_object_vars( $cr ) : ( is_array( $cr ) ? $cr : array() ), CASE_LOWER );
				$fname = isset( $nc['field'] ) && is_string( $nc['field'] ) ? trim( $nc['field'] ) : '';
				if ( '' !== $fname ) {
					$report['columns'][ $fname ] = array(
						'type'     => isset( $nc['type'] ) && is_string( $nc['type'] ) ? strtolower( trim( $nc['type'] ) ) : '',
						'nullable' => 'YES' === strtoupper( trim( (string) ( $nc['null'] ?? '' ) ) ),
						'default'  => $nc['default'] ?? null,
						'extra'    => isset( $nc['extra'] ) && is_string( $nc['extra'] ) ? strtolower( trim( $nc['extra'] ) ) : '',
					);
				}
			}

			foreach ( $required_columns as $col_name => $rule ) {
				if ( ! isset( $report['columns'][ $col_name ] ) ) {
					$report['missing_columns'][] = $col_name;
					$schema_blockers[]           = array( 'code' => 'missing_required_column', 'table' => $table_name, 'target' => $col_name, 'detail' => 'Required base column is missing.' );
					continue;
				}
				$col_err = $this->check_column_rule( $report['columns'][ $col_name ], $rule );
				if ( null !== $col_err ) {
					$report['invalid_columns'][ $col_name ] = $col_err;
					$schema_blockers[]                      = array( 'code' => 'incompatible_column_definition', 'table' => $table_name, 'target' => $col_name, 'detail' => $col_err );
				}
			}

			if ( $is_history ) {
				foreach ( self::HISTORY_SCAN_BASE_COLUMNS as $scan_col ) {
					if ( ! isset( $report['columns'][ $scan_col ] ) ) {
						$report['missing_scan_columns'][] = $scan_col;
					}
				}
				$this->inspect_history_migration_columns( $report, $create_ddl, $table_name, $schema_blockers );
			}
		}

		$this->reset_db_error();
		$idx_rows = $this->db->get_results( "SHOW INDEX FROM `{$table_name}`", defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
		if ( ! is_array( $idx_rows ) || '' !== $this->last_db_error() ) {
			$metadata_errors[] = array( 'step' => 'show_index', 'table' => $table_name, 'code' => 'show_index_failed', 'message' => 'Database error while reading table indexes.' );
		} else {
			$grouped = array();
			foreach ( $idx_rows as $ir ) {
				$ni    = array_change_key_case( is_object( $ir ) ? get_object_vars( $ir ) : ( is_array( $ir ) ? $ir : array() ), CASE_LOWER );
				$kname = isset( $ni['key_name'] ) && is_string( $ni['key_name'] ) ? trim( $ni['key_name'] ) : '';
				$cname = isset( $ni['column_name'] ) && is_string( $ni['column_name'] ) ? trim( $ni['column_name'] ) : '';
				$seq   = isset( $ni['seq_in_index'] ) ? (int) $ni['seq_in_index'] : 0;
				if ( '' === $kname || '' === $cname || $seq <= 0 ) {
					continue;
				}
				if ( ! isset( $grouped[ $kname ] ) ) {
					$grouped[ $kname ] = array(
						'unique'     => 0 === (int) ( $ni['non_unique'] ?? 1 ),
						'seq_cols'   => array(),
						'seq_parts'  => array(),
						'index_type' => isset( $ni['index_type'] ) && is_string( $ni['index_type'] ) ? strtoupper( trim( $ni['index_type'] ) ) : '',
					);
				}
				$grouped[ $kname ]['seq_cols'][ $seq ]  = $cname;
				$grouped[ $kname ]['seq_parts'][ $seq ] = isset( $ni['sub_part'] ) && null !== $ni['sub_part'] && '' !== (string) $ni['sub_part']
					? (int) $ni['sub_part']
					: null;
			}
			foreach ( $grouped as $kname => $gdata ) {
				ksort( $gdata['seq_cols'], SORT_NUMERIC );
				ksort( $gdata['seq_parts'], SORT_NUMERIC );
				$report['indexes'][ $kname ] = array(
					'unique'     => $gdata['unique'],
					'columns'    => array_values( $gdata['seq_cols'] ),
					'sub_parts'  => array_values( $gdata['seq_parts'] ),
					'index_type' => $gdata['index_type'],
				);
			}
			$this->validate_table_indexes( $report, $is_history, $table_name, $schema_blockers );
		}

		return $report;
	}

	/**
	 * @param array<string,mixed>            $report
	 * @param array<int,array<string,mixed>> $schema_blockers
	 */
	private function inspect_history_migration_columns(
		array &$report,
		?string $create_ddl,
		string $table_name,
		array &$schema_blockers
	): void {
		if ( isset( $report['columns']['identity_hash'] ) ) {
			$ih = $report['columns']['identity_hash'];
			if ( ! in_array( $ih['type'], array( 'char(64)', 'varchar(64)' ), true ) ) {
				$report['migration_columns']['identity_hash'] = array(
					'present' => true, 'valid' => false,
					'detail'  => 'identity_hash exists with incompatible type ' . $ih['type'] . ' (expected char(64) or varchar(64)).',
				);
				$schema_blockers[] = array( 'code' => 'incompatible_migration_column', 'table' => $table_name, 'target' => 'identity_hash', 'detail' => 'Existing identity_hash column is not char(64) or varchar(64).' );
			} elseif ( $ih['nullable'] ) {
				$report['migration_columns']['identity_hash'] = array(
					'present' => true, 'valid' => false,
					'detail'  => 'identity_hash exists as nullable (partial migration stage awaiting backfill and NOT NULL promotion).',
				);
			} else {
				$report['migration_columns']['identity_hash'] = array( 'present' => true, 'valid' => true, 'detail' => $ih['type'] . ' NOT NULL present; format and enforcement are not certified.' );
			}
		}

		if ( isset( $report['columns']['active_identity_key'] ) ) {
			$ak           = $report['columns']['active_identity_key'];
			$is_stored    = str_contains( $ak['extra'], 'stored' ) || str_contains( $ak['extra'], 'persistent' );
			$expr_matches = false;
			if ( is_string( $create_ddl ) ) {
				$norm = (string) preg_replace( '/\s+/', ' ', str_replace( '`', '', $create_ddl ) );
				$rx = '/\bactive_identity_key\s+char\(64\)'
					. '(?:\s+character\s+set\s+utf8mb4)?'
					. '(?:\s+collate\s+utf8mb4_[a-z0-9_]+)?'
					. '(?:\s+generated\s+always)?\s+as\s*'
					. '\(\s*if\s*\(\s*\(*\s*is_current\s*=\s*0\s*\)*\s*,\s*\(*\s*null\s*\)*\s*,\s*\(*\s*identity_hash\s*\)*\s*\)\s*\)'
					. '\s+(?:stored|persistent)\b/i';
				$expr_matches = 1 === preg_match( $rx, $norm );
			}

			$valid = ( 'char(64)' === $ak['type'] ) && $ak['nullable'] && $is_stored;
			$report['migration_columns']['active_identity_key'] = array(
				'present'             => true,
				'valid'               => $valid,
				'expression_verified' => $valid && $expr_matches,
				'detail'              => $valid
					? ( $expr_matches ? 'STORED generated char(64) expression verified.' : 'STORED generated char(64) present; expression unverified.' )
					: 'Existing active_identity_key is not a nullable STORED generated char(64) column.',
			);

			if ( ! $valid || ( is_string( $create_ddl ) && ! $expr_matches ) ) {
				$schema_blockers[] = array(
					'code' => 'incompatible_migration_column', 'table' => $table_name, 'target' => 'active_identity_key',
					'detail' => 'Existing active_identity_key does not match GENERATED ALWAYS AS (IF(is_current = 0, NULL, identity_hash)) STORED.',
				);
			}
		}
	}

	/**
	 * @param array<string,mixed>            $report
	 * @param array<int,array<string,mixed>> $schema_blockers
	 */
	private function validate_table_indexes(
		array &$report,
		bool $is_history,
		string $table_name,
		array &$schema_blockers
	): void {
		if ( ! isset( $report['indexes']['PRIMARY'] ) || array( 'id' ) !== $report['indexes']['PRIMARY']['columns'] ) {
			$report['missing_indexes'][] = 'PRIMARY';
			$schema_blockers[]           = array( 'code' => 'missing_primary_key', 'table' => $table_name, 'target' => 'PRIMARY', 'detail' => 'Table is missing PRIMARY KEY (id).' );
		}

		if ( ! $is_history ) {
			if ( ! isset( $report['indexes']['uniq_proposal_hash'] ) ) {
				$report['missing_indexes'][] = 'uniq_proposal_hash';
				$schema_blockers[]           = array( 'code' => 'missing_required_index', 'table' => $table_name, 'target' => 'uniq_proposal_hash', 'detail' => 'Proposals table is missing UNIQUE KEY uniq_proposal_hash.' );
			} else {
				$up = $report['indexes']['uniq_proposal_hash'];
				if ( ! $up['unique'] || array( 'proposal_hash' ) !== $up['columns'] || array( null ) !== $up['sub_parts'] ) {
					$report['invalid_indexes']['uniq_proposal_hash'] = 'uniq_proposal_hash must be a non-truncated UNIQUE index on (proposal_hash).';
					$schema_blockers[]                               = array( 'code' => 'incompatible_index_definition', 'table' => $table_name, 'target' => 'uniq_proposal_hash', 'detail' => 'uniq_proposal_hash is non-unique, truncated, or covers wrong columns.' );
				}
			}
			return;
		}

		foreach ( array( 'current_ing_compat', 'current_ing_brand', 'ing_compat_hist', 'ing_brand_hist', 'scope_effective' ) as $base_idx ) {
			if ( ! isset( $report['indexes'][ $base_idx ] ) ) {
				$report['missing_indexes'][] = $base_idx;
			}
		}

		if ( isset( $report['indexes']['uniq_active_identity_key'] ) ) {
			$ua = $report['indexes']['uniq_active_identity_key'];
			if ( $ua['unique'] && array( 'active_identity_key' ) === $ua['columns'] && array( null ) === $ua['sub_parts'] ) {
				$report['target_unique_index_present'] = true;
			} else {
				$report['invalid_indexes']['uniq_active_identity_key'] = 'uniq_active_identity_key is non-unique, prefix-truncated, or covers unexpected columns.';
				$schema_blockers[]                                     = array( 'code' => 'incompatible_index_definition', 'table' => $table_name, 'target' => 'uniq_active_identity_key', 'detail' => 'Existing uniq_active_identity_key index does not match UNIQUE KEY (active_identity_key).' );
			}
		}
	}

	/**
	 * Never claim generated-column DDL support solely from version strings; report `'verified_on_table'`
	 * only when already present, `'unsupported'` when observed version is definitively too old, and
	 * `'unverified'` otherwise.
	 *
	 * @param array<string,mixed>            $server
	 * @param array<string,mixed>            $history_meta
	 * @param array<int,array<string,mixed>> $unsupported_reasons
	 * @param array<int,string>              $unverified
	 */
	private function evaluate_generated_column_capability(
		array $server,
		array $history_meta,
		array &$unsupported_reasons,
		array &$unverified
	): string {
		if (
			$history_meta['migration_columns']['active_identity_key']['present']
			&& $history_meta['migration_columns']['active_identity_key']['valid']
		) {
			return 'verified_on_table';
		}


		$unverified[] = 'generated_columns_ddl_execution';
		return 'unverified';
	}

	/**
	 * Bounded keyset scan over `sp_price_history` (`audit_json` excluded; full `compatibility_key` preserved).
	 *
	 * @param array<string,mixed> $history_meta
	 * @param array<string,mixed> $cfg
	 * @param array<string,mixed> $state
	 */
	private function scan_history_rows(
		string $history_table,
		array $history_meta,
		array $cfg,
		array &$state
	): void {
		$page_size    = $cfg['page_size'];
		$safety_limit = $cfg['safety_limit'];
		$max_issues   = $cfg['max_issues'];
		$catalog      = $cfg['catalog'];

		$select_cols = self::HISTORY_SCAN_BASE_COLUMNS;
		$has_id_hash = isset( $history_meta['columns']['identity_hash'] );
		$has_act_key = isset( $history_meta['columns']['active_identity_key'] );
		if ( $has_id_hash ) {
			$select_cols[] = 'identity_hash';
		}
		if ( $has_act_key ) {
			$select_cols[] = 'active_identity_key';
		}
		$col_list_sql = implode( ', ', $select_cols );

		$cursor                  = 0;
		$pages_read              = 0;
		$rows_scanned            = 0;
		$active_rows             = 0;
		$inactive_rows           = 0;
		$malformed_flag_rows     = 0;
		$last_seen_id            = null;
		$limit_reached           = false;
		$is_complete             = false;
		$active_buckets          = array();
		$duplicate_groups_by_key = array();
		$scan_bytes = 0;
		$memory_limit_reached = false;
		$seen_proposal_ids       = array();

		while ( true ) {
			$remaining   = $safety_limit - $rows_scanned;
			$step_size   = min( 10, $page_size, max( 1, $remaining ) );
			$fetch_limit = $step_size + 1;

			$sql = $this->db->prepare(
				"SELECT {$col_list_sql} FROM `{$history_table}` WHERE id > %d ORDER BY id ASC LIMIT %d",
				$cursor,
				$fetch_limit
			);
			if ( ! is_string( $sql ) || '' === trim( $sql ) ) {
				$state['metadata_errors'][] = array( 'step' => 'scan_history_rows', 'table' => $history_table, 'code' => 'prepare_history_scan_failed', 'message' => 'Failed to prepare bounded keyset scan query.' );
				break;
			}

			$this->reset_db_error();
			$raw_rows = $this->db->get_results( $sql, defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
			if ( ! is_array( $raw_rows ) || '' !== $this->last_db_error() ) {
				$state['metadata_errors'][] = array( 'step' => 'scan_history_rows', 'table' => $history_table, 'code' => 'history_scan_query_failed', 'message' => 'Database error during bounded keyset history scan.' );
				break;
			}

			$pages_read++;
			$has_more  = count( $raw_rows ) > $step_size;
			$page_rows = $has_more ? array_slice( $raw_rows, 0, $step_size ) : $raw_rows;
			unset( $raw_rows );

			foreach ( $page_rows as $raw_row ) {
				$row = is_object( $raw_row ) ? get_object_vars( $raw_row ) : $raw_row;
				if ( ! is_array( $row ) ) {
					$state['metadata_errors'][] = array( 'step' => 'scan_history_rows', 'table' => $history_table, 'code' => 'malformed_driver_row', 'message' => 'Database driver returned a non-array row during history scan.' );
					break 2;
				}

				$scan_bytes += strlen( serialize( $row ) );
				if ( $scan_bytes > 4194304 ) {
					$memory_limit_reached = true;
					$limit_reached = true;
					break 2;
				}

				$row_id = $this->parse_positive_db_int( $row['id'] ?? null );
				if ( null === $row_id || $row_id <= $cursor ) {
					$state['scan_counts']['invalid_rows']++;
					$this->push_bounded_finding( $state['invalid_rows'], array( 'id' => $row_id, 'reasons' => array( null === $row_id ? 'invalid_primary_key' : 'non_monotonic_primary_key' ) ), $max_issues, $state['truncated'] );
					if ( null === $row_id ) {
						$state['metadata_errors'][] = array( 'step' => 'scan_history_rows', 'table' => $history_table, 'code' => 'unusable_keyset_cursor', 'message' => 'Encountered non-integer primary key preventing deterministic keyset continuation.' );
						break 2;
					}
				} else {
					$cursor       = $row_id;
					$last_seen_id = $row_id;
				}

				$rows_scanned++;
				$eval = $this->evaluate_scanned_row( $row, $row_id, $catalog, $has_id_hash, $has_act_key, $seen_proposal_ids );

				if ( 'active' === $eval['flag_class'] ) {
					$active_rows++;
				} elseif ( 'inactive' === $eval['flag_class'] ) {
					$inactive_rows++;
				} else {
					$malformed_flag_rows++;
					$state['scan_counts']['malformed_current_flags']++;
					$this->push_bounded_finding(
						$state['malformed_current_flags'],
						array( 'id' => $row_id, 'observed_type' => gettype( $row['is_current'] ?? null ), 'observed_scalar' => $this->safe_scalar_preview( $row['is_current'] ?? null ) ),
						$max_issues,
						$state['truncated']
					);
				}

				if ( $eval['compat_hash_mismatch'] ) {
					$state['scan_counts']['compatibility_hash_mismatches']++;
				}
				if ( ! empty( $eval['conflict_reasons'] ) ) {
					$state['scan_counts']['conflicting_rows']++;
					$this->push_bounded_finding( $state['conflicting_rows'], array( 'id' => $row_id, 'reasons' => $eval['conflict_reasons'] ), $max_issues, $state['truncated'] );
				}
				if ( ! empty( $eval['invalid_reasons'] ) ) {
					$state['scan_counts']['invalid_rows']++;
					$this->push_bounded_finding( $state['invalid_rows'], array( 'id' => $row_id, 'reasons' => $eval['invalid_reasons'] ), $max_issues, $state['truncated'] );
				}

				if ( $eval['occupies_active_slot'] && null !== $eval['identity'] ) {
					$id_tuple = $eval['identity'];
					$id_hash  = $id_tuple['identity_hash'];
					$entry    = array(
						'id'                 => $row_id,
						'is_current'         => $eval['raw_flag_preview'],
						'approved_price'     => $eval['safe_approved_price'],
						'effective_from_utc' => $eval['safe_effective_from_utc'],
					);

					if ( ! isset( $active_buckets[ $id_hash ] ) ) {
						$active_buckets[ $id_hash ] = array( array( 'tuple' => $id_tuple, 'rows' => array( $entry ) ) );
					} else {
						$matched = false;
						foreach ( $active_buckets[ $id_hash ] as $b_idx => $bucket ) {
							if ( $this->identities_strictly_equal( $bucket['tuple'], $id_tuple ) ) {
								$active_buckets[ $id_hash ][ $b_idx ]['rows'][]  = $entry;
								$duplicate_groups_by_key[ $id_hash . '#' . $b_idx ] = array( 'hash' => $id_hash, 'index' => $b_idx );
								$matched = true;
								break;
							}
						}
						if ( ! $matched ) {
							$active_buckets[ $id_hash ][] = array( 'tuple' => $id_tuple, 'rows' => array( $entry ) );
							$state['scan_counts']['conflicting_rows']++;
							$this->push_bounded_finding( $state['conflicting_rows'], array( 'id' => $row_id, 'reasons' => array( 'identity_hash_collision_detected' ) ), $max_issues, $state['truncated'] );
						}
					}
				}
			}

			if ( $rows_scanned >= $safety_limit && $has_more ) {
				$limit_reached = true;
				$is_complete   = false;
				break;
			}
			if ( ! $has_more || empty( $page_rows ) ) {
				$is_complete = true;
				break;
			}
		}

		$distinct_active = 0;
		foreach ( $active_buckets as $bl ) {
			$distinct_active += count( $bl );
		}

		$dup_row_total = 0;
		foreach ( $duplicate_groups_by_key as $ptr ) {
			$bucket         = $active_buckets[ $ptr['hash'] ][ $ptr['index'] ];
			$dup_rows       = $bucket['rows'];
			$dup_row_total += count( $dup_rows );
			$t              = $bucket['tuple'];
			$this->push_bounded_finding(
				$state['duplicate_active_identities'],
				array(
					'price_scope'       => $t['price_scope'],
					'ingredient_key'    => $t['ingredient_key'],
					'variant_id'        => $t['variant_id'],
					'compatibility_key' => $t['compatibility_key'],
					'brand_id'          => $t['brand_id'],
					'geographic_scope'  => $t['geographic_scope'],
					'active_row_count'  => count( $dup_rows ),
					'rows'              => $dup_rows,
				),
				$max_issues,
				$state['truncated']
			);
		}

		$state['scan_counts']['duplicate_active_identities'] = count( $duplicate_groups_by_key );
		$state['scan_counts']['duplicate_active_rows']       = $dup_row_total;
		$state['scan'] = array(
			'started'                    => true,
			'is_complete'                => $is_complete && empty( $state['metadata_errors'] ),
			'limit_reached'              => $limit_reached,
			'memory_limit_reached'       => $memory_limit_reached,
			'page_size'                  => $page_size,
			'safety_limit'               => $safety_limit,
			'pages_read'                 => $pages_read,
			'rows_scanned'               => $rows_scanned,
			'active_rows'                => $active_rows,
			'inactive_rows'              => $inactive_rows,
			'malformed_flag_rows'        => $malformed_flag_rows,
			'distinct_active_identities' => $distinct_active,
			'last_seen_id'               => $last_seen_id,
		);
	}

	/**
	 * @param array<string,mixed>      $row
	 * @param array<string,mixed>|null $catalog
	 * @param array<int,int>           $seen_proposal_ids
	 * @return array<string,mixed>
	 */
	private function evaluate_scanned_row(
		array $row,
		?int $row_id,
		?array $catalog,
		bool $has_id_hash_col,
		bool $has_act_key_col,
		array &$seen_proposal_ids
	): array {
		$invalid_reasons      = array();
		$conflict_reasons     = array();
		$compat_hash_mismatch = false;

		$raw_cur = $row['is_current'] ?? null;
		if ( 1 === $raw_cur || '1' === $raw_cur ) {
			$flag_class           = 'active';
			$occupies_active_slot = true;
			$raw_flag_preview     = 1;
		} elseif ( 0 === $raw_cur || '0' === $raw_cur ) {
			$flag_class           = 'inactive';
			$occupies_active_slot = false;
			$raw_flag_preview     = 0;
		} else {
			$flag_class           = 'malformed';
			$occupies_active_slot = true;
			$raw_flag_preview     = $this->safe_scalar_preview( $raw_cur );
		}

		$scope = isset( $row['price_scope'] ) && is_string( $row['price_scope'] ) ? trim( $row['price_scope'] ) : '';
		if ( ! in_array( $scope, self::ALLOWED_SCOPES, true ) ) {
			$invalid_reasons[] = 'invalid_price_scope';
		}

		$ing = isset( $row['ingredient_key'] ) && is_string( $row['ingredient_key'] ) ? trim( $row['ingredient_key'] ) : '';
		if ( '' === $ing || strlen( $ing ) > 64 || 1 !== preg_match( '/^[a-z0-9_]+$/D', $ing ) ) {
			$invalid_reasons[] = 'invalid_ingredient_key';
		} elseif ( is_array( $catalog ) && ! isset( $catalog[ $ing ] ) ) {
			$invalid_reasons[] = 'unknown_ingredient_key';
		}

		$bid   = isset( $row['brand_id'] ) && is_string( $row['brand_id'] ) ? trim( $row['brand_id'] ) : null;
		$bname = isset( $row['brand_name'] ) && is_string( $row['brand_name'] ) ? trim( (string) preg_replace( '/\s+/u', ' ', $row['brand_name'] ) ) : null;
		if ( null === $bid || null === $bname ) {
			$invalid_reasons[] = 'invalid_brand_columns';
		} elseif ( 'reference' === $scope ) {
			if ( '' !== $bid || '' !== $bname ) {
				$conflict_reasons[] = 'brand_populated_on_reference_scope';
			}
		} elseif ( 'brand' === $scope ) {
			if ( strlen( $bid ) > 64 || in_array( strtolower( $bid ), self::UNKNOWN_BRAND_TOKENS, true ) || 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]*$/D', $bid ) ) {
				$invalid_reasons[] = 'invalid_brand_id';
			}
			if ( '' === $bname || in_array( strtolower( $bname ), self::UNKNOWN_BRAND_TOKENS, true ) || ! $this->is_clean_utf8( $bname ) || $this->utf8_length( $bname ) > 120 ) {
				$invalid_reasons[] = 'invalid_brand_name';
			} elseif ( $this->contains_internal_leak( $bname ) ) {
				$invalid_reasons[] = 'internal_leak_in_brand_name';
			}
		}

		$vid   = isset( $row['variant_id'] ) && is_string( $row['variant_id'] ) ? trim( $row['variant_id'] ) : '';
		$ck    = isset( $row['compatibility_key'] ) && is_string( $row['compatibility_key'] ) ? trim( $row['compatibility_key'] ) : '';
		$chash = isset( $row['compatibility_hash'] ) && is_string( $row['compatibility_hash'] ) ? trim( $row['compatibility_hash'] ) : '';

		if (
			'' === $vid || strlen( $vid ) > 96 || 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]*$/D', $vid )
			|| in_array( $vid, array( 'invalid_ingredient', 'unknown_ingredient' ), true )
			|| str_ends_with( $vid, '_contradictory' ) || str_ends_with( $vid, '_empty_title' )
		) {
			$invalid_reasons[] = 'invalid_variant_id';
		}

		$ck_safe = false;
		if ( '' === $ck || strlen( $ck ) > 65535 || ! $this->is_clean_utf8( $ck ) ) {
			$invalid_reasons[] = 'invalid_compatibility_key';
		} elseif ( $this->contains_internal_leak( $ck ) ) {
			$invalid_reasons[] = 'internal_leak_in_compatibility_key';
		} else {
			$ck_safe = true;
			if ( '' !== $vid && explode( '|', $ck, 2 )[0] !== $vid ) {
				$invalid_reasons[] = 'variant_id_compatibility_key_mismatch';
			}
		}

		if ( 1 !== preg_match( '/^[0-9a-f]{64}$/D', $chash ) ) {
			$invalid_reasons[]    = 'malformed_compatibility_hash';
			$compat_hash_mismatch = true;
		} elseif ( '' !== $ck && ! hash_equals( sp_price_compatibility_hash( $ck ), $chash ) ) {
			$invalid_reasons[]    = 'compatibility_hash_mismatch';
			$compat_hash_mismatch = true;
		}

		$geo      = isset( $row['geographic_scope'] ) && is_string( $row['geographic_scope'] ) ? trim( $row['geographic_scope'] ) : '';
		$geo_safe = false;
		if ( '' === $geo || in_array( strtolower( $geo ), self::INVALID_GEO_TOKENS, true ) ) {
			$invalid_reasons[] = 'invalid_geographic_scope';
		} elseif ( 'unspecified' !== $geo && ( strlen( $geo ) > 48 || 1 !== preg_match( '/^[a-z][a-z0-9_-]{1,47}$/D', $geo ) ) ) {
			$invalid_reasons[] = 'non_canonical_geographic_scope';
		} else {
			$geo_safe = true;
		}

		$vfa = isset( $row['variant_name_fa'] ) && is_string( $row['variant_name_fa'] ) ? trim( (string) preg_replace( '/\s+/u', ' ', $row['variant_name_fa'] ) ) : '';
		if ( '' === $vfa || ! $this->is_clean_utf8( $vfa ) || $this->utf8_length( $vfa ) > 191 ) {
			$invalid_reasons[] = 'invalid_variant_name_fa';
		} elseif ( $this->contains_internal_leak( $vfa ) ) {
			$invalid_reasons[] = 'internal_leak_in_variant_name_fa';
		}

		$unit = isset( $row['unit'] ) && is_string( $row['unit'] ) ? trim( $row['unit'] ) : '';
		if ( '' === $unit || ! $this->is_clean_utf8( $unit ) || $this->utf8_length( $unit ) > 32 || $this->contains_internal_leak( $unit ) ) {
			$invalid_reasons[] = 'invalid_unit';
		} elseif ( is_array( $catalog ) && isset( $catalog[ $ing ]['unit'] ) && $unit !== trim( (string) $catalog[ $ing ]['unit'] ) ) {
			$invalid_reasons[] = 'unit_catalog_mismatch';
		}

		$approved_price = $this->validate_exact_decimal( $row['approved_price'] ?? null, 16, 2 );
		if ( null === $approved_price ) {
			$invalid_reasons[] = 'invalid_approved_price';
		}

		$app_src = isset( $row['approval_source'] ) && is_string( $row['approval_source'] ) ? trim( $row['approval_source'] ) : '';
		if ( '' === $app_src || strlen( $app_src ) > 32 || 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]*$/D', $app_src ) ) {
			$invalid_reasons[] = 'invalid_approval_source';
		}

		$conf = isset( $row['confidence'] ) && is_string( $row['confidence'] ) ? strtolower( trim( $row['confidence'] ) ) : '';
		if ( ! in_array( $conf, self::ALLOWED_CONFIDENCE, true ) ) {
			$invalid_reasons[] = 'invalid_confidence';
		}

		$sample_c    = $this->parse_bounded_db_uint( $row['sample_count'] ?? null, 4294967295 );
		$source_c    = $this->parse_bounded_db_uint( $row['source_count'] ?? null, 65535 );
		$approved_by = $this->parse_bounded_db_uint( $row['approved_by'] ?? null, PHP_INT_MAX );
		if ( null === $sample_c || null === $source_c || null === $approved_by || ( $sample_c > 0 && $source_c > $sample_c ) || ( 0 === $sample_c && $source_c > 0 ) ) {
			$invalid_reasons[] = 'invalid_counts_or_reviewer';
		}

		if ( array_key_exists( 'proposal_id', $row ) && null !== $row['proposal_id'] && '' !== (string) $row['proposal_id'] ) {
			$pid = $this->parse_positive_db_int( $row['proposal_id'] );
			if ( null === $pid ) {
				$invalid_reasons[] = 'invalid_proposal_id';
			} elseif ( isset( $seen_proposal_ids[ $pid ] ) ) {
				$conflict_reasons[] = 'duplicate_proposal_id_in_history';
			} elseif ( null !== $row_id ) {
				$seen_proposal_ids[ $pid ] = $row_id;
			}
		}

		if ( array_key_exists( 'run_id', $row ) && null !== $row['run_id'] && '' !== (string) $row['run_id'] && null === $this->parse_positive_db_int( $row['run_id'] ) ) {
			$invalid_reasons[] = 'invalid_run_id';
		}

		$eff_utc = $this->validate_mysql_utc( $row['effective_from_utc'] ?? null );
		if ( null === $eff_utc ) {
			$invalid_reasons[] = 'invalid_effective_from_utc';
		}

		if ( array_key_exists( 'observed_at_utc', $row ) && null !== $row['observed_at_utc'] && null === $this->validate_mysql_utc( $row['observed_at_utc'] ) ) {
			$invalid_reasons[] = 'invalid_observed_at_utc';
		}

		if ( array_key_exists( 'superseded_at_utc', $row ) && null !== $row['superseded_at_utc'] ) {
			$sup_utc = $this->validate_mysql_utc( $row['superseded_at_utc'] );
			if ( null === $sup_utc ) {
				$invalid_reasons[] = 'invalid_superseded_at_utc';
			} else {
				if ( $occupies_active_slot ) {
					$conflict_reasons[] = 'active_row_has_superseded_timestamp';
				}
				if ( null !== $eff_utc && strcmp( $sup_utc, $eff_utc ) < 0 ) {
					$conflict_reasons[] = 'superseded_before_effective_from';
				}
			}
		}

		$identity_tuple = null;
		if (
			in_array( $scope, self::ALLOWED_SCOPES, true )
			&& '' !== $ing && $ck_safe && null !== $bid
			&& ( 'reference' === $scope ? '' === $bid : '' !== $bid )
			&& $geo_safe
		) {
			$norm_bid      = 'reference' === $scope ? '' : strtolower( $bid );
			$computed_hash = $this->compute_identity_hash( $scope, $ing, $ck, $norm_bid, $geo );
			if ( null !== $computed_hash ) {
				$identity_tuple = array(
					'identity_hash'     => $computed_hash,
					'price_scope'       => $scope,
					'ingredient_key'    => $ing,
					'variant_id'        => $vid,
					'compatibility_key' => $ck,
					'brand_id'          => $norm_bid,
					'geographic_scope'  => $geo,
				);

				if ( $has_id_hash_col ) {
					$stored_ih = $row['identity_hash'] ?? null;
					if ( null === $stored_ih || '' === $stored_ih ) {
						if ( $has_act_key_col ) {
							$invalid_reasons[] = 'missing_stored_identity_hash';
						}
					} elseif ( ! is_string( $stored_ih ) || ! hash_equals( $computed_hash, trim( $stored_ih ) ) ) {
						$conflict_reasons[] = 'stored_identity_hash_mismatch';
					}
				}

				if ( $has_act_key_col ) {
					$stored_ak = $row['active_identity_key'] ?? null;
					if ( ! $occupies_active_slot && null !== $stored_ak ) {
						$conflict_reasons[] = 'inactive_row_occupies_active_identity_key';
					} elseif ( $occupies_active_slot && ( ! is_string( $stored_ak ) || ! hash_equals( $computed_hash, trim( $stored_ak ) ) ) ) {
						$conflict_reasons[] = 'active_row_missing_or_mismatched_active_identity_key';
					}
				}
			}
		}

		return array(
			'flag_class'              => $flag_class,
			'occupies_active_slot'    => $occupies_active_slot,
			'raw_flag_preview'        => $raw_flag_preview,
			'identity'                => $identity_tuple,
			'compat_hash_mismatch'    => $compat_hash_mismatch,
			'conflict_reasons'        => array_values( array_unique( $conflict_reasons ) ),
			'invalid_reasons'         => array_values( array_unique( $invalid_reasons ) ),
			'safe_approved_price'     => $approved_price,
			'safe_effective_from_utc' => $eff_utc,
		);
	}

	private function compute_identity_hash(
		string $price_scope,
		string $ingredient_key,
		string $compatibility_key,
		string $brand_id,
		string $geographic_scope
	): ?string {
		try {
			$payload = json_encode(
				array( strtolower( trim( $price_scope ) ), trim( $ingredient_key ), trim( $compatibility_key ), strtolower( trim( $brand_id ) ), strtolower( trim( $geographic_scope ) ) ),
				JSON_THROW_ON_ERROR
			);
		} catch ( JsonException $e ) {
			return null;
		}
		return hash( 'sha256', $payload );
	}

	/**
	 * @param array<string,string> $a
	 * @param array<string,string> $b
	 */
	private function identities_strictly_equal( array $a, array $b ): bool {
		return $a['price_scope'] === $b['price_scope']
			&& $a['ingredient_key'] === $b['ingredient_key']
			&& $a['compatibility_key'] === $b['compatibility_key']
			&& $a['brand_id'] === $b['brand_id']
			&& $a['geographic_scope'] === $b['geographic_scope'];
	}

	/**
	 * @param array{type:string, nullable:bool, default:mixed, extra:string} $col
	 */
	private function check_column_rule( array $col, string $rule ): ?string {
		$type     = $col['type'];
		$nullable = $col['nullable'];

		if ( str_starts_with( $rule, 'varchar:' ) ) {
			$min_len = (int) substr( $rule, 8 );
			return ( preg_match( '/^varchar\((\d+)\)$/i', $type, $m ) && (int) $m[1] >= $min_len && ! $nullable )
				? null
				: "Expected non-null varchar(>={$min_len}), observed {$type}" . ( $nullable ? ' NULL' : ' NOT NULL' ) . '.';
		}
		if ( str_starts_with( $rule, 'char:' ) ) {
			$exact = (int) substr( $rule, 5 );
			return ( "char({$exact})" === $type && ! $nullable )
				? null
				: "Expected char({$exact}) NOT NULL, observed {$type}" . ( $nullable ? ' NULL' : ' NOT NULL' ) . '.';
		}
		if ( str_starts_with( $rule, 'decimal:' ) ) {
			$spec = substr( $rule, 8 );
			return ( "decimal({$spec})" === $type && ! $nullable )
				? null
				: "Expected decimal({$spec}) NOT NULL, observed {$type}" . ( $nullable ? ' NULL' : ' NOT NULL' ) . '.';
		}
		if ( str_starts_with( $rule, 'decimal_nullable:' ) ) {
			$spec = substr( $rule, 17 );
			return ( "decimal({$spec})" === $type && $nullable )
				? null
				: "Expected nullable decimal({$spec}), observed {$type}" . ( $nullable ? ' NULL' : ' NOT NULL' ) . '.';
		}

		return match ( $rule ) {
			'bigint_pk', 'bigint_unsigned' => ( 1 === preg_match( '/^bigint(?:\(\d+\))?\s+unsigned$/i', $type ) && ! $nullable ) ? null : "Expected bigint unsigned NOT NULL, observed {$type}.",
			'bigint_nullable'              => ( 1 === preg_match( '/^bigint(?:\(\d+\))?\s+unsigned$/i', $type ) && $nullable ) ? null : "Expected nullable bigint unsigned, observed {$type}.",
			'int_unsigned'                 => ( 1 === preg_match( '/^(?:int|bigint)(?:\(\d+\))?\s+unsigned$/i', $type ) && ! $nullable ) ? null : "Expected int unsigned NOT NULL, observed {$type}.",
			'smallint_unsigned'            => ( 1 === preg_match( '/^(?:smallint|int|bigint)(?:\(\d+\))?\s+unsigned$/i', $type ) && ! $nullable ) ? null : "Expected smallint unsigned NOT NULL, observed {$type}.",
			'tinyint_flag'                 => ( 1 === preg_match( '/^tinyint(?:\(\d+\))?(?:\s+unsigned)?$/i', $type ) && ! $nullable ) ? null : "Expected tinyint NOT NULL, observed {$type}.",
			'text_full'                    => ( in_array( $type, array( 'text', 'mediumtext', 'longtext' ), true ) && ! $nullable ) ? null : "Expected non-truncated TEXT NOT NULL, observed {$type}.",
			'longtext_nullable'            => ( in_array( $type, array( 'longtext', 'mediumtext', 'text' ), true ) && $nullable ) ? null : "Expected nullable LONGTEXT, observed {$type}.",
			'datetime_not_null'            => ( 'datetime' === $type && ! $nullable ) ? null : "Expected datetime NOT NULL, observed {$type}.",
			'datetime_nullable'            => ( 'datetime' === $type && $nullable ) ? null : "Expected nullable datetime, observed {$type}.",
			default                        => 'Unknown column rule.',
		};
	}

	/**
	 * @return array{value:mixed, error:bool}
	 */
	private function query_scalar( string $sql ): array {
		$this->reset_db_error();
		if ( method_exists( $this->db, 'get_var' ) ) {
			$val = $this->db->get_var( $sql );
			return array( 'value' => $val, 'error' => false === $val || '' !== $this->last_db_error() );
		}
		$row = $this->db->get_row( $sql, defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
		if ( false === $row || '' !== $this->last_db_error() ) {
			return array( 'value' => null, 'error' => true );
		}
		if ( is_object( $row ) ) {
			$row = get_object_vars( $row );
		}
		return ( is_array( $row ) && ! empty( $row ) )
			? array( 'value' => reset( $row ), 'error' => false )
			: array( 'value' => null, 'error' => false );
	}

	/**
	 * @param array<int,array<string,mixed>> $list
	 * @param array<string,mixed>            $item
	 */
	private function push_bounded_finding( array &$list, array $item, int $max_issues, bool &$truncated ): void {
		if ( count( $list ) < $max_issues ) {
			$list[] = $item;
		} else {
			$truncated = true;
		}
	}

	private function validate_exact_decimal( $raw, int $precision, int $scale ): ?string {
		if ( ! is_string( $raw ) && ! is_int( $raw ) ) {
			return null;
		}
		$str = trim( (string) $raw );
		if ( 1 !== preg_match( '/^([0-9]+)(?:\.([0-9]+))?$/D', $str, $m ) ) {
			return null;
		}
		if ( isset( $m[2] ) && strlen( $m[2] ) > $scale && '' !== ltrim( substr( $m[2], $scale ), '0' ) ) {
			return null;
		}
		$formatted = sp_price_format_decimal( $str, $scale, false );
		if ( null === $formatted || 1 === preg_match( '/^0(?:\.0+)?$/D', $formatted ) ) {
			return null;
		}
		$parts = explode( '.', $formatted, 2 );
		return strlen( $parts[0] ) <= ( $precision - $scale ) ? $formatted : null;
	}

	private function validate_mysql_utc( $raw_dt ): ?string {
		if ( ! is_string( $raw_dt ) ) {
			return null;
		}
		$trimmed = trim( $raw_dt );
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/D', $trimmed, $m ) ) {
			return null;
		}
		$yr = (int) $m[1];
		$mo = (int) $m[2];
		$dy = (int) $m[3];
		$hr = (int) $m[4];
		$mi = (int) $m[5];
		$sc = (int) $m[6];
		if ( $yr < 1970 || $yr > 2100 || ! checkdate( $mo, $dy, $yr ) || $hr > 23 || $mi > 59 || $sc > 59 ) {
			return null;
		}
		return sprintf( '%04d-%02d-%02d %02d:%02d:%02d', $yr, $mo, $dy, $hr, $mi, $sc );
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

	private function parse_bounded_db_uint( $val, int $max ): ?int {
		if ( 0 === $val || '0' === $val ) {
			return 0;
		}
		$pos = $this->parse_positive_db_int( $val );
		return ( null !== $pos && $pos <= $max ) ? $pos : null;
	}

	private function sanitize_server_banner( string $raw ): string {
		return substr( (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', trim( $raw ) ), 0, 128 );
	}

	/**
	 * @param mixed $raw
	 * @return int|string|null
	 */
	private function safe_scalar_preview( $raw ): int|string|null {
		if ( null === $raw || is_int( $raw ) ) {
			return $raw;
		}
		if ( is_bool( $raw ) ) {
			return $raw ? 'bool(true)' : 'bool(false)';
		}
		if ( is_string( $raw ) ) {
			$trim = trim( $raw );
			return 1 === preg_match( '/^-?[0-9]{1,6}$/D', $trim ) ? $trim : 'non_boolean_string(len:' . strlen( $raw ) . ')';
		}
		return 'non_scalar';
	}

	private function contains_internal_leak( string $text ): bool {
		return 1 === preg_match( '~https?://~i', $text )
			|| 1 === preg_match( '~(?:digikala\.com|snapp\.market|torob\.com|emalls\.ir|digikala_fresh|snapp_market)~i', $text );
	}

	private function is_clean_utf8( string $value ): bool {
		return '' === $value || ( 1 === preg_match( '//u', $value ) && 0 === preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value ) );
	}

	private function utf8_length( string $value ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : (int) preg_match_all( '/./us', $value );
	}

	/**
	 * @return array<string,mixed>
	 */
	private function init_report_state(): array {
		return array(
			'server'                      => array( 'product' => 'unknown', 'version' => null, 'version_comment' => null, 'strict_sql_mode' => 'unverified' ),
			'gen_col_capability'          => 'unverified',
			'unverified'                  => array( 'ddl_alter_index_privileges', 'concurrent_writes_during_scan', 'migration_coordination' ),
			'tables'                      => array( 'history' => $this->empty_table_report( '', true ), 'proposals' => $this->empty_table_report( '', false ) ),
			'scan'                        => $this->empty_scan_report( $this->default_page_size, $this->default_safety_limit ),
			'already_migrated'            => false,
			'metadata_errors'             => array(),
			'unsupported_reasons'         => array(),
			'schema_blockers'             => array(),
			'duplicate_active_identities' => array(),
			'malformed_current_flags'     => array(),
			'conflicting_rows'            => array(),
			'invalid_rows'                => array(),
			'truncated'                   => false,
			'scan_counts'                 => array(
				'duplicate_active_identities'   => 0,
				'duplicate_active_rows'         => 0,
				'malformed_current_flags'       => 0,
				'compatibility_hash_mismatches' => 0,
				'conflicting_rows'              => 0,
				'invalid_rows'                  => 0,
			),
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private function empty_table_report( string $table_name, bool $is_history ): array {
		$base = array(
			'table_name'           => $table_name,
			'exists'               => false,
			'engine'               => null,
			'collation'            => null,
			'columns'              => array(),
			'missing_columns'      => array(),
			'invalid_columns'      => array(),
			'missing_scan_columns' => array(),
			'indexes'              => array(),
			'missing_indexes'      => array(),
			'invalid_indexes'      => array(),
		);
		if ( $is_history ) {
			$base['migration_columns'] = array(
				'identity_hash'       => array( 'present' => false, 'valid' => false, 'detail' => 'Column not present yet.' ),
				'active_identity_key' => array( 'present' => false, 'valid' => false, 'expression_verified' => false, 'detail' => 'Column not present yet.' ),
			);
			$base['target_unique_index_present'] = false;
		}
		return $base;
	}

	/**
	 * @return array<string,mixed>
	 */
	private function empty_scan_report( int $page_size, int $safety_limit ): array {
		return array(
			'started'                    => false,
			'is_complete'                => false,
			'limit_reached'              => false,
			'page_size'                  => $page_size,
			'safety_limit'               => $safety_limit,
			'pages_read'                 => 0,
			'rows_scanned'               => 0,
			'active_rows'                => 0,
			'inactive_rows'              => 0,
			'malformed_flag_rows'        => 0,
			'distinct_active_identities' => 0,
			'last_seen_id'               => null,
		);
	}

	/**
	 * @param array<string,mixed> $state
	 * @return array<string,mixed>
	 */
	private function finalize_report( string $status, ?string $code, string $message, array $state ): array {
		$is_ready = 'complete' === $status;
		$sc       = $state['scan_counts'];

		return array(
			'ok'               => $is_ready,
			'status'           => $status,
			'code'             => $code,
			'message'          => $message,
			'migration_ready'  => false,
			'data_scan_clean'   => $is_ready,
			'already_migrated' => false,
			'target_structure_detected' => ! empty( $state['already_migrated'] ),
			'server'           => $state['server'],
			'capabilities'     => array(
				'generated_columns' => $state['gen_col_capability'],
				'ddl_privileges'    => 'unverified',
				'unverified'        => array_values( array_unique( $state['unverified'] ) ),
			),
			'tables'           => $state['tables'],
			'scan'             => $state['scan'],
			'counts'           => array(
				'metadata_errors'               => count( $state['metadata_errors'] ),
				'unsupported_reasons'           => count( $state['unsupported_reasons'] ),
				'schema_blockers'               => count( $state['schema_blockers'] ),
				'duplicate_active_identities'   => $sc['duplicate_active_identities'],
				'duplicate_active_rows'         => $sc['duplicate_active_rows'],
				'malformed_current_flags'       => $sc['malformed_current_flags'],
				'compatibility_hash_mismatches' => $sc['compatibility_hash_mismatches'],
				'conflicting_rows'              => $sc['conflicting_rows'],
				'invalid_rows'                  => $sc['invalid_rows'],
			),
			'findings'         => array(
				'metadata_errors'             => $state['metadata_errors'],
				'unsupported_reasons'         => $state['unsupported_reasons'],
				'schema_blockers'             => $state['schema_blockers'],
				'duplicate_active_identities' => $state['duplicate_active_identities'],
				'malformed_current_flags'     => $state['malformed_current_flags'],
				'conflicting_rows'            => $state['conflicting_rows'],
				'invalid_rows'                => $state['invalid_rows'],
				'truncated'                   => $state['truncated'],
			),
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
