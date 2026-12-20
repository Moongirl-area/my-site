<?php
/**
 * Soodpaz Phase 7.2A.4 — Price Observation Reader.
 *
 * Target path: theme/inc/price-observation-reader.php
 *
 * Internal read-only repository reconstructing standardized 15-field retail price
 * observations and aligned audit records using deterministic keyset pagination.
 *
 * @package Soodpaz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'sp_price_schema_tables' ) && file_exists( __DIR__ . '/price-schema.php' ) ) {
	require_once __DIR__ . '/price-schema.php';
}

final class SP_Price_Observation_Reader {

	public const DEFAULT_PAGE_SIZE    = 100;
	public const MAX_PAGE_SIZE        = 250;
	public const DEFAULT_SAFETY_LIMIT = 2500;
	public const MAX_SAFETY_LIMIT     = 10000;

	private const ALLOWED_SOURCES = array(
		'digikala_fresh' => 'digikala.com',
		'snapp_market'   => 'snapp.market',
	);

	private const ALLOWED_CONFIDENCE     = array( 'high', 'medium', 'low' );
	private const UNKNOWN_BRAND_TOKENS   = array( 'unknown', 'unbranded', 'none', 'null', 'n/a', 'na' );
	private const MAX_STORED_AUDIT_BYTES = 262144;

	private const SELECT_COLUMNS = 'id, run_id, observation_hash, source, product_id, ingredient_key, brand_id, brand_name, variant_id, compatibility_key, compatibility_hash, geographic_scope, title, unit, package_price, package_quantity, unit_price, available, regular_price_verified, brand_confidence, needs_review, observation_status, reason_code, product_url, audit_json, observed_at_utc, created_at_utc';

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
	 * Retrieve a deterministic keyset page of observations for a collection run ID.
	 *
	 * @param int                 $run_id Collection run ID (> 0).
	 * @param array<string,mixed> $args   Optional `after_id` (int >= 0), `limit` / `page_size` (1..250), `ingredients`.
	 * @return array<string,mixed>
	 */
	public function get_observations_by_run( int $run_id, array $args = array() ): array {
		if ( array_key_exists( 'ingredient_key', $args ) && null !== $args['ingredient_key'] ) {
			return $this->page_error( 'invalid_filter_arguments', 'Use get_observations_by_run_and_ingredient() when filtering by both run_id and ingredient_key.', $run_id, null );
		}
		$query           = $args;
		$query['run_id'] = $run_id;
		unset( $query['ingredient_key'] );
		return $this->get_observations( $query );
	}

	/**
	 * Retrieve a deterministic keyset page of observations for an ingredient key across runs.
	 *
	 * @param string              $ingredient_key Canonical Soodpaz ingredient key.
	 * @param array<string,mixed> $args           Optional `after_id` (int >= 0), `limit` / `page_size` (1..250), `ingredients`.
	 * @return array<string,mixed>
	 */
	public function get_observations_by_ingredient( string $ingredient_key, array $args = array() ): array {
		if ( array_key_exists( 'run_id', $args ) && null !== $args['run_id'] ) {
			return $this->page_error( 'invalid_filter_arguments', 'Use get_observations_by_run_and_ingredient() when filtering by both run_id and ingredient_key.', null, $ingredient_key );
		}
		$query                   = $args;
		$query['ingredient_key'] = $ingredient_key;
		unset( $query['run_id'] );
		return $this->get_observations( $query );
	}

	/**
	 * Retrieve a deterministic keyset page of observations filtered by both run ID and ingredient key.
	 *
	 * @param int                 $run_id         Collection run ID (> 0).
	 * @param string              $ingredient_key Canonical Soodpaz ingredient key.
	 * @param array<string,mixed> $args           Optional `after_id` (int >= 0), `limit` / `page_size` (1..250), `ingredients`.
	 * @return array<string,mixed>
	 */
	public function get_observations_by_run_and_ingredient(
		int $run_id,
		string $ingredient_key,
		array $args = array()
	): array {
		$query                   = $args;
		$query['run_id']         = $run_id;
		$query['ingredient_key'] = $ingredient_key;
		return $this->get_observations( $query );
	}

	/**
	 * Core keyset-paginated read method requiring `run_id`, `ingredient_key`, or both.
	 *
	 * Orders strictly by `id ASC` (`WHERE ... AND id > %d ORDER BY id ASC LIMIT %d`) without
	 * discarding unavailable events, conflicting prices, or unknown brands.
	 *
	 * @param array<string,mixed> $query Filter and pagination parameters.
	 * @return array<string,mixed>
	 */
	public function get_observations( array $query = array() ): array {
		if ( ! $this->schema_helpers_ready() ) {
			return $this->page_error( 'missing_schema_helpers', 'Required price-schema.php helper functions are not loaded.', null, null );
		}

		$tables = $this->resolve_tables();
		if ( null === $tables ) {
			return $this->page_error( 'invalid_table_schema', 'Could not resolve validated price schema table names.', null, null );
		}

		$has_run = array_key_exists( 'run_id', $query ) && null !== $query['run_id'];
		$has_ing = array_key_exists( 'ingredient_key', $query ) && null !== $query['ingredient_key'];

		if ( ! $has_run && ! $has_ing ) {
			return $this->page_error( 'missing_filter', 'At least one of run_id or ingredient_key must be provided.', null, null );
		}

		$run_id = null;
		if ( $has_run ) {
			if ( ! is_int( $query['run_id'] ) || $query['run_id'] <= 0 ) {
				return $this->page_error( 'invalid_run_id', 'run_id must be a positive integer.', null, null );
			}
			$run_id = $query['run_id'];
		}

		$catalog = $this->resolve_catalog( $query );
		if ( false === $catalog ) {
			return $this->page_error( 'invalid_ingredients_catalog', 'ingredients option must be an array when supplied.', $run_id, null );
		}

		$ingredient_key = null;
		if ( $has_ing ) {
			$ing_check = $this->validate_ingredient_filter( $query['ingredient_key'], $catalog );
			if ( ! $ing_check['ok'] ) {
				return $this->page_error( $ing_check['code'], $ing_check['message'], $run_id, null );
			}
			$ingredient_key = $ing_check['key'];
		}

		$after_id = $this->resolve_cursor( $query );
		if ( null === $after_id ) {
			return $this->page_error( 'invalid_cursor', 'after_id must be a non-negative integer.', $run_id, $ingredient_key );
		}

		$page_size = $this->resolve_page_size( $query );
		if ( null === $page_size ) {
			return $this->page_error( 'invalid_page_size', 'Page size must be an integer between 1 and ' . self::MAX_PAGE_SIZE . '.', $run_id, $ingredient_key, $after_id );
		}

		$fetch_limit = $page_size + 1;
		$sql         = $this->prepare_keyset_select( $tables['observations'], $run_id, $ingredient_key, $after_id, $fetch_limit );
		if ( null === $sql ) {
			return $this->page_error( 'database_error', 'Failed to prepare observation query.', $run_id, $ingredient_key, $after_id, $page_size );
		}

		$this->reset_db_error();
		$raw_rows = $this->db->get_results( $sql, defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
		if ( ! is_array( $raw_rows ) || '' !== $this->last_db_error() ) {
			return $this->page_error( 'database_error', 'Database error while retrieving observations.', $run_id, $ingredient_key, $after_id, $page_size );
		}

		$has_more  = count( $raw_rows ) > $page_size;
		$page_rows = $has_more ? array_slice( $raw_rows, 0, $page_size ) : $raw_rows;
		unset( $raw_rows );

		$observations = array();
		$audits       = array();
		$record_meta  = array();
		$prev_id      = $after_id;

		foreach ( $page_rows as $raw_row ) {
			if ( is_object( $raw_row ) ) {
				$raw_row = get_object_vars( $raw_row );
			}
			if ( ! is_array( $raw_row ) ) {
				return $this->page_error( 'malformed_stored_record', 'Database returned a non-array observation row.', $run_id, $ingredient_key, $after_id, $page_size );
			}

			$hydrated = $this->hydrate_observation_row( $raw_row, $run_id, $ingredient_key, $prev_id, $catalog );
			if ( ! $hydrated['ok'] ) {
				return $this->page_error( $hydrated['code'], $hydrated['message'], $run_id, $ingredient_key, $after_id, $page_size );
			}

			$prev_id        = $hydrated['meta']['id'];
			$observations[] = $hydrated['observation'];
			$audits[]       = $hydrated['audit'];
			$record_meta[]  = $hydrated['meta'];
		}

		$returned     = count( $observations );
		$last_seen_id = $returned > 0 ? $prev_id : null;
		$next_cursor  = ( $has_more && null !== $last_seen_id ) ? $last_seen_id : null;

		return array(
			'ok'           => true,
			'status'       => 'ok',
			'code'         => null,
			'message'      => 'Observations retrieved.',
			'is_complete'  => ! $has_more,
			'filters'      => array(
				'run_id'         => $run_id,
				'ingredient_key' => $ingredient_key,
			),
			'observations' => $observations,
			'audits'       => $audits,
			'record_meta'  => $record_meta,
			'pagination'   => array(
				'after_id'      => $after_id,
				'next_after_id' => $next_cursor,
				'last_seen_id'  => $last_seen_id,
				'page_size'     => $page_size,
				'returned'      => $returned,
				'has_more'      => $has_more,
				'is_complete'   => ! $has_more,
			),
		);
	}

	/**
	 * Internal aggregation-ready retrieval for a single ingredient within a COMPLETED collection run.
	 *
	 * Iterates keyset pages internally so callers never aggregate incomplete pages independently.
	 * If `safety_limit` (`max_rows`) is exceeded, returns `ok => false`, `status => 'incomplete'`,
	 * `code => 'safety_limit_exceeded'`, and empty arrays so partial data can never be aggregated.
	 *
	 * @param int                 $run_id         Completed collection run ID (> 0).
	 * @param string              $ingredient_key Canonical Soodpaz ingredient key.
	 * @param array<string,mixed> $options        Optional `safety_limit` / `max_rows` (1..10000), `page_size` (1..250), `ingredients`.
	 * @return array<string,mixed>
	 */
	public function get_observations_for_aggregation(
		int $run_id,
		string $ingredient_key,
		array $options = array()
	): array {
		if ( ! $this->schema_helpers_ready() ) {
			return $this->aggregation_error( 'missing_schema_helpers', 'Required price-schema.php helper functions are not loaded.', $run_id, $ingredient_key );
		}
		if ( $run_id <= 0 ) {
			return $this->aggregation_error( 'invalid_run_id', 'run_id must be a positive integer.', $run_id, $ingredient_key );
		}

		$tables = $this->resolve_tables();
		if ( null === $tables ) {
			return $this->aggregation_error( 'invalid_table_schema', 'Could not resolve validated price schema table names.', $run_id, $ingredient_key );
		}

		$catalog = $this->resolve_catalog( $options );
		if ( false === $catalog ) {
			return $this->aggregation_error( 'invalid_ingredients_catalog', 'ingredients option must be an array when supplied.', $run_id, $ingredient_key );
		}

		$ing_check = $this->validate_ingredient_filter( $ingredient_key, $catalog );
		if ( ! $ing_check['ok'] ) {
			return $this->aggregation_error( $ing_check['code'], $ing_check['message'], $run_id, $ingredient_key );
		}
		$clean_key = $ing_check['key'];

		$safety_limit = $this->resolve_safety_limit( $options );
		if ( null === $safety_limit ) {
			return $this->aggregation_error( 'invalid_safety_limit', 'safety_limit must be an integer between 1 and ' . self::MAX_SAFETY_LIMIT . '.', $run_id, $clean_key );
		}

		$chunk_size = array_key_exists( 'page_size', $options ) || array_key_exists( 'limit', $options )
			? $this->resolve_page_size( $options )
			: self::MAX_PAGE_SIZE;
		if ( null === $chunk_size ) {
			return $this->aggregation_error( 'invalid_page_size', 'page_size must be an integer between 1 and ' . self::MAX_PAGE_SIZE . '.', $run_id, $clean_key, $safety_limit );
		}

		$run_check = $this->fetch_and_verify_completed_run( $tables['runs'], $run_id );
		if ( ! $run_check['ok'] ) {
			return $this->aggregation_error( $run_check['code'], $run_check['message'], $run_id, $clean_key, $safety_limit, $chunk_size, $run_check['run_status'] ?? null );
		}
		$run = $run_check['run'];

		$all_observations = array();
		$all_audits       = array();
		$all_meta         = array();
		$cursor           = 0;
		$pages_read       = 0;
		$last_seen_id     = null;

		while ( true ) {
			$remaining = $safety_limit - count( $all_observations );
			$step_size = min( $chunk_size, max( 1, $remaining ) );

			$page_args = array(
				'after_id'  => $cursor,
				'page_size' => $step_size,
			);
			if ( null !== $catalog ) {
				$page_args['ingredients'] = $catalog;
			}

			$page = $this->get_observations_by_run_and_ingredient( $run_id, $clean_key, $page_args );
			if ( ! $page['ok'] ) {
				return $this->aggregation_error( $page['code'] ?? 'database_error', $page['message'], $run_id, $clean_key, $safety_limit, $chunk_size, 'completed', $pages_read );
			}

			$pages_read++;
			if ( null !== $page['pagination']['last_seen_id'] ) {
				$last_seen_id = $page['pagination']['last_seen_id'];
			}

			foreach ( $page['observations'] as $idx => $obs ) {
				$meta     = $page['record_meta'][ $idx ];
				$violated = $this->check_run_row_consistency( $obs, $meta, $run );
				if ( null !== $violated ) {
					return $this->aggregation_error( $violated, 'Stored observation violates parent collection run constraints.', $run_id, $clean_key, $safety_limit, $chunk_size, 'completed', $pages_read );
				}
				$all_observations[] = $obs;
				$all_audits[]       = $page['audits'][ $idx ];
				$all_meta[]         = $meta;
			}

			$accumulated = count( $all_observations );
			$has_more    = $page['pagination']['has_more'];
			unset( $page );

			if ( $accumulated > $safety_limit || ( $accumulated === $safety_limit && $has_more ) ) {
				return array(
					'ok'                  => false,
					'status'              => 'incomplete',
					'code'                => 'safety_limit_exceeded',
					'message'             => 'Observation count exceeds configured safety_limit; refusing to return partial aggregation data.',
					'is_complete'         => false,
					'run_id'              => $run_id,
					'run_status'          => 'completed',
					'ingredient_key'      => $clean_key,
					'geographic_scope'    => 'unspecified' === $run['geographic_scope'] ? null : $run['geographic_scope'],
					'observations'        => array(),
					'audits'              => array(),
					'record_meta'         => array(),
					'aggregation_options' => null,
					'pagination'          => array(
						'after_id'      => 0,
						'next_after_id' => $last_seen_id,
						'last_seen_id'  => $last_seen_id,
						'page_size'     => $chunk_size,
						'returned'      => 0,
						'pages_read'    => $pages_read,
						'safety_limit'  => $safety_limit,
						'has_more'      => true,
						'is_complete'   => false,
					),
				);
			}

			if ( ! $has_more || null === $last_seen_id ) {
				break;
			}
			$cursor = $last_seen_id;
		}

		// Re-verify run remained completed with identical finish timestamp throughout paginated retrieval.
		$post_check = $this->fetch_and_verify_completed_run( $tables['runs'], $run_id );
		if ( ! $post_check['ok'] || $post_check['run']['finished_at_iso'] !== $run['finished_at_iso'] ) {
			return $this->aggregation_error(
				$post_check['ok'] ? 'concurrent_run_modification' : $post_check['code'],
				'Collection run state changed during retrieval.',
				$run_id,
				$clean_key,
				$safety_limit,
				$chunk_size,
				$post_check['run_status'] ?? null,
				$pages_read
			);
		}

		$agg_options = array(
			'now'    => $run['finished_at_iso'],
			'audits' => $all_audits,
		);
		if ( 'unspecified' !== $run['geographic_scope'] ) {
			$agg_options['expected_city'] = $run['geographic_scope'];
		}

		return array(
			'ok'                  => true,
			'status'              => 'complete',
			'code'                => null,
			'message'             => 'Completed run observations retrieved for aggregation.',
			'is_complete'         => true,
			'run_id'              => $run_id,
			'run_status'          => 'completed',
			'ingredient_key'      => $clean_key,
			'geographic_scope'    => 'unspecified' === $run['geographic_scope'] ? null : $run['geographic_scope'],
			'observations'        => $all_observations,
			'audits'              => $all_audits,
			'record_meta'         => $all_meta,
			'aggregation_options' => $agg_options,
			'pagination'          => array(
				'after_id'      => 0,
				'next_after_id' => null,
				'last_seen_id'  => $last_seen_id,
				'page_size'     => $chunk_size,
				'returned'      => count( $all_observations ),
				'pages_read'    => $pages_read,
				'safety_limit'  => $safety_limit,
				'has_more'      => false,
				'is_complete'   => true,
			),
		);
	}

	private function schema_helpers_ready(): bool {
		return function_exists( 'sp_price_schema_tables' )
			&& function_exists( 'sp_price_format_decimal' )
			&& function_exists( 'sp_price_to_utc_datetime' )
			&& function_exists( 'sp_price_compatibility_hash' );
	}

	private function resolve_tables(): ?array {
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

	/**
	 * @param array<string,mixed> $args
	 * @return array<string,mixed>|null|false
	 */
	private function resolve_catalog( array $args ) {
		if ( array_key_exists( 'ingredients', $args ) && null !== $args['ingredients'] ) {
			return is_array( $args['ingredients'] ) ? $args['ingredients'] : false;
		}
		return function_exists( 'sp_ingredients' ) ? sp_ingredients() : null;
	}

	private function validate_ingredient_filter( $raw_key, ?array $catalog ): array {
		if ( ! is_string( $raw_key ) ) {
			return array( 'ok' => false, 'code' => 'invalid_ingredient_key', 'message' => 'ingredient_key must be a string.' );
		}
		$key = trim( $raw_key );
		if ( '' === $key || strlen( $key ) > 64 || ! preg_match( '/^[a-z0-9_]+$/D', $key ) ) {
			return array( 'ok' => false, 'code' => 'invalid_ingredient_key', 'message' => 'Malformed ingredient_key.' );
		}
		if ( is_array( $catalog ) && ! isset( $catalog[ $key ] ) ) {
			return array( 'ok' => false, 'code' => 'unknown_ingredient_key', 'message' => 'ingredient_key does not exist in Soodpaz catalog.' );
		}
		return array( 'ok' => true, 'key' => $key );
	}

	private function resolve_cursor( array $query ): ?int {
		if ( ! array_key_exists( 'after_id', $query ) || null === $query['after_id'] ) {
			return 0;
		}
		return ( is_int( $query['after_id'] ) && $query['after_id'] >= 0 ) ? $query['after_id'] : null;
	}

	private function resolve_page_size( array $query ): ?int {
		$has_limit = array_key_exists( 'limit', $query ) && null !== $query['limit'];
		$has_page  = array_key_exists( 'page_size', $query ) && null !== $query['page_size'];

		if ( $has_limit && $has_page && $query['limit'] !== $query['page_size'] ) {
			return null;
		}
		if ( ! $has_limit && ! $has_page ) {
			return $this->default_page_size;
		}
		$val = $has_page ? $query['page_size'] : $query['limit'];
		return ( is_int( $val ) && $val >= 1 && $val <= self::MAX_PAGE_SIZE ) ? $val : null;
	}

	private function resolve_safety_limit( array $options ): ?int {
		$has_sl  = array_key_exists( 'safety_limit', $options ) && null !== $options['safety_limit'];
		$has_max = array_key_exists( 'max_rows', $options ) && null !== $options['max_rows'];

		if ( $has_sl && $has_max && $options['safety_limit'] !== $options['max_rows'] ) {
			return null;
		}
		if ( ! $has_sl && ! $has_max ) {
			return $this->default_safety_limit;
		}
		$val = $has_sl ? $options['safety_limit'] : $options['max_rows'];
		return ( is_int( $val ) && $val >= 1 && $val <= self::MAX_SAFETY_LIMIT ) ? $val : null;
	}

	private function prepare_keyset_select(
		string $obs_table,
		?int $run_id,
		?string $ingredient_key,
		int $after_id,
		int $fetch_limit
	): ?string {
		$cols = self::SELECT_COLUMNS;
		if ( null !== $run_id && null !== $ingredient_key ) {
			$sql = $this->db->prepare(
				"SELECT {$cols} FROM {$obs_table} WHERE run_id = %d AND ingredient_key = %s AND id > %d ORDER BY id ASC LIMIT %d",
				$run_id,
				$ingredient_key,
				$after_id,
				$fetch_limit
			);
		} elseif ( null !== $run_id ) {
			$sql = $this->db->prepare(
				"SELECT {$cols} FROM {$obs_table} WHERE run_id = %d AND id > %d ORDER BY id ASC LIMIT %d",
				$run_id,
				$after_id,
				$fetch_limit
			);
		} else {
			$sql = $this->db->prepare(
				"SELECT {$cols} FROM {$obs_table} WHERE ingredient_key = %s AND id > %d ORDER BY id ASC LIMIT %d",
				(string) $ingredient_key,
				$after_id,
				$fetch_limit
			);
		}

		return ( is_string( $sql ) && '' !== trim( $sql ) ) ? $sql : null;
	}

	private function fetch_and_verify_completed_run( string $runs_table, int $run_id ): array {
		$this->reset_db_error();
		$sql = $this->db->prepare(
			"SELECT id, run_uuid, trigger_type, status, geographic_scope, sources_attempted, started_at_utc, finished_at_utc FROM {$runs_table} WHERE id = %d LIMIT 1",
			$run_id
		);
		if ( ! is_string( $sql ) || '' === trim( $sql ) ) {
			return array( 'ok' => false, 'code' => 'database_error', 'message' => 'Failed to prepare run lookup query.' );
		}

		$row = $this->db->get_row( $sql, defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
		if ( false === $row || '' !== $this->last_db_error() ) {
			return array( 'ok' => false, 'code' => 'database_error', 'message' => 'Database error while verifying collection run.' );
		}
		if ( is_object( $row ) ) {
			$row = get_object_vars( $row );
		}
		if ( ! is_array( $row ) || empty( $row ) || $this->parse_positive_db_int( $row['id'] ?? null ) !== $run_id ) {
			return array( 'ok' => false, 'code' => 'run_not_found', 'message' => 'Collection run not found.' );
		}

		$status = isset( $row['status'] ) && is_string( $row['status'] ) ? trim( $row['status'] ) : '';
		if ( 'completed' !== $status ) {
			return array(
				'ok'         => false,
				'code'       => 'run_not_completed',
				'message'    => 'Aggregation retrieval is restricted to completed collection runs.',
				'run_status' => '' !== $status ? $status : 'unknown',
			);
		}

		$started_iso  = $this->mysql_utc_to_iso8601( $row['started_at_utc'] ?? null );
		$finished_iso = $this->mysql_utc_to_iso8601( $row['finished_at_utc'] ?? null );
		if ( null === $started_iso || null === $finished_iso || strcmp( $finished_iso, $started_iso ) < 0 ) {
			return array(
				'ok'         => false,
				'code'       => 'invalid_run_metadata',
				'message'    => 'Completed collection run has missing or invalid UTC timestamps.',
				'run_status' => $status,
			);
		}

		$scope = isset( $row['geographic_scope'] ) && is_string( $row['geographic_scope'] ) ? trim( $row['geographic_scope'] ) : '';
		if ( '' === $scope || ( 'unspecified' !== $scope && ! preg_match( '/^[a-z0-9][a-z0-9_-]{1,47}$/D', $scope ) ) ) {
			return array(
				'ok'         => false,
				'code'       => 'invalid_run_metadata',
				'message'    => 'Completed collection run has invalid geographic_scope metadata.',
				'run_status' => $status,
			);
		}

		$sources = null;
		if ( isset( $row['sources_attempted'] ) && null !== $row['sources_attempted'] ) {
			if ( ! is_string( $row['sources_attempted'] ) || ! str_starts_with( ltrim( $row['sources_attempted'] ), '[' ) ) {
				return array( 'ok' => false, 'code' => 'invalid_run_metadata', 'message' => 'Completed run sources_attempted is malformed.', 'run_status' => $status );
			}
			try {
				$decoded = json_decode( $row['sources_attempted'], true, 16, JSON_THROW_ON_ERROR );
			} catch ( JsonException $e ) {
				return array( 'ok' => false, 'code' => 'invalid_run_metadata', 'message' => 'Completed run sources_attempted JSON could not be decoded.', 'run_status' => $status );
			}
			if ( ! is_array( $decoded ) ) {
				return array( 'ok' => false, 'code' => 'invalid_run_metadata', 'message' => 'Completed run sources_attempted must decode to a list.', 'run_status' => $status );
			}
			$allow = array();
			foreach ( $decoded as $src ) {
				if ( ! is_string( $src ) || ! isset( self::ALLOWED_SOURCES[ $src ] ) ) {
					return array( 'ok' => false, 'code' => 'invalid_run_metadata', 'message' => 'Completed run contains an unsupported retail source.', 'run_status' => $status );
				}
				$allow[ $src ] = true;
			}
			$sources = $allow;
		}

		return array(
			'ok'  => true,
			'run' => array(
				'id'               => $run_id,
				'status'           => 'completed',
				'geographic_scope' => $scope,
				'sources'          => $sources,
				'started_at_iso'   => $started_iso,
				'finished_at_iso'  => $finished_iso,
			),
		);
	}

	private function check_run_row_consistency( array $observation, array $meta, array $run ): ?string {
		if ( null !== $run['sources'] && ! isset( $run['sources'][ $observation['source'] ] ) ) {
			return 'corrupted_run_observations';
		}
		if ( 'unspecified' !== $run['geographic_scope'] && $meta['geographic_scope'] !== $run['geographic_scope'] ) {
			return 'corrupted_run_observations';
		}
		return null;
	}

	private function hydrate_observation_row(
		array $row,
		?int $expected_run_id,
		?string $expected_ingredient,
		int $prev_id,
		?array $catalog
	): array {
		$id     = $this->parse_positive_db_int( $row['id'] ?? null );
		$run_id = $this->parse_positive_db_int( $row['run_id'] ?? null );
		if ( null === $id || null === $run_id ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored observation has invalid primary key or run_id.' );
		}
		if ( $id <= $prev_id ) {
			return array( 'ok' => false, 'code' => 'non_monotonic_observation_id', 'message' => 'Observation IDs violated deterministic ascending keyset order.' );
		}
		if ( null !== $expected_run_id && $run_id !== $expected_run_id ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored observation run_id does not match query filter.' );
		}

		$obs_hash  = $row['observation_hash'] ?? null;
		$comp_hash = $row['compatibility_hash'] ?? null;
		if ( ! is_string( $obs_hash ) || ! preg_match( '/^[0-9a-f]{64}$/D', $obs_hash ) || ! is_string( $comp_hash ) || ! preg_match( '/^[0-9a-f]{64}$/D', $comp_hash ) ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored observation has invalid SHA-256 hash column.' );
		}

		$source = isset( $row['source'] ) && is_string( $row['source'] ) ? trim( $row['source'] ) : '';
		if ( ! isset( self::ALLOWED_SOURCES[ $source ] ) ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored observation contains an unsupported retail source.' );
		}

		$product_id = isset( $row['product_id'] ) && ( is_string( $row['product_id'] ) || is_int( $row['product_id'] ) )
			? trim( (string) $row['product_id'] )
			: '';
		if ( ! $this->is_valid_source_product_id( $source, $product_id ) ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored observation contains an invalid source product_id.' );
		}

		$ingredient_key = isset( $row['ingredient_key'] ) && is_string( $row['ingredient_key'] ) ? trim( $row['ingredient_key'] ) : '';
		if ( '' === $ingredient_key || strlen( $ingredient_key ) > 64 || ! preg_match( '/^[a-z0-9_]+$/D', $ingredient_key ) ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored observation contains an invalid ingredient_key.' );
		}
		if ( null !== $expected_ingredient && $ingredient_key !== $expected_ingredient ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored observation ingredient_key does not match query filter.' );
		}
		if ( is_array( $catalog ) && ! isset( $catalog[ $ingredient_key ] ) ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored observation references an unknown catalog ingredient.' );
		}

		$available        = $this->parse_db_bool( $row['available'] ?? null );
		$regular_verified = $this->parse_db_bool( $row['regular_price_verified'] ?? null );
		$needs_review     = $this->parse_db_bool( $row['needs_review'] ?? null );
		if ( null === $available || null === $regular_verified || null === $needs_review ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored observation has non-boolean integer flags.' );
		}

		$obs_status = isset( $row['observation_status'] ) && is_string( $row['observation_status'] ) ? trim( $row['observation_status'] ) : '';
		if ( ( $available && 'valid' !== $obs_status ) || ( ! $available && 'unavailable' !== $obs_status ) ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored observation_status contradicts availability flag.' );
		}

		$observed_utc = isset( $row['observed_at_utc'] ) && is_string( $row['observed_at_utc'] ) ? trim( $row['observed_at_utc'] ) : '';
		$created_utc  = isset( $row['created_at_utc'] ) && is_string( $row['created_at_utc'] ) ? trim( $row['created_at_utc'] ) : '';
		$observed_iso = $this->mysql_utc_to_iso8601( $observed_utc );
		$created_iso  = $this->mysql_utc_to_iso8601( $created_utc );
		if ( null === $observed_iso || null === $created_iso ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored observation has invalid UTC datetime values.' );
		}

		$title = $row['title'] ?? null;
		$unit  = $row['unit'] ?? null;
		if ( ! is_string( $title ) || ! $this->is_clean_utf8( $title ) || $this->utf8_length( $title ) > 450 || ( $available && '' === trim( $title ) ) ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored observation has invalid product title.' );
		}
		if ( ! is_string( $unit ) || ! $this->is_clean_utf8( $unit ) || $this->utf8_length( $unit ) > 32 || ( $available && '' === trim( $unit ) ) ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored observation has invalid purchase unit.' );
		}
		$title = trim( $title );
		$unit  = trim( $unit );
		if ( is_array( $catalog ) && '' !== $unit && isset( $catalog[ $ingredient_key ]['unit'] ) && $unit !== trim( (string) $catalog[ $ingredient_key ]['unit'] ) ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored observation unit conflicts with catalog purchase unit.' );
		}

		$decimals = $this->restore_decimals( $row, $available, $regular_verified, $unit );
		if ( ! $decimals['ok'] ) {
			return $decimals;
		}

		$brand_id         = isset( $row['brand_id'] ) && is_string( $row['brand_id'] ) ? trim( $row['brand_id'] ) : null;
		$brand_name       = isset( $row['brand_name'] ) && is_string( $row['brand_name'] ) ? trim( $row['brand_name'] ) : null;
		$brand_confidence = isset( $row['brand_confidence'] ) && is_string( $row['brand_confidence'] ) ? trim( $row['brand_confidence'] ) : '';
		if (
			null === $brand_id
			|| null === $brand_name
			|| ! $this->is_clean_utf8( $brand_name )
			|| $this->utf8_length( $brand_name ) > 120
			|| ! in_array( $brand_confidence, self::ALLOWED_CONFIDENCE, true )
		) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored observation has invalid brand metadata.' );
		}
		if ( '' === $brand_id ) {
			if ( 'low' !== $brand_confidence || ! $needs_review ) {
				return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Unknown brand record is missing mandatory review flags.' );
			}
		} else {
			if ( strlen( $brand_id ) > 64 || ! preg_match( '/^[a-z0-9][a-z0-9_-]*$/D', $brand_id ) || in_array( $brand_id, self::UNKNOWN_BRAND_TOKENS, true ) || '' === $brand_name ) {
				return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Known brand record has malformed brand_id or missing brand_name.' );
			}
			if ( 'low' === $brand_confidence && ! $needs_review ) {
				return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Low-confidence brand record must carry needs_review.' );
			}
		}

		$variant_id        = isset( $row['variant_id'] ) && is_string( $row['variant_id'] ) ? trim( $row['variant_id'] ) : null;
		$compatibility_key = isset( $row['compatibility_key'] ) && is_string( $row['compatibility_key'] ) ? trim( $row['compatibility_key'] ) : null;
		if ( null === $variant_id || null === $compatibility_key || ! $this->is_clean_utf8( $compatibility_key ) || strlen( $compatibility_key ) > 65535 ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored observation has invalid variant columns.' );
		}
		if ( ( '' === $variant_id ) !== ( '' === $compatibility_key ) ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored variant_id and compatibility_key are inconsistent.' );
		}
		if ( '' !== $variant_id && ( strlen( $variant_id ) > 96 || ! preg_match( '/^[a-z0-9][a-z0-9_-]*$/D', $variant_id ) || explode( '|', $compatibility_key, 2 )[0] !== $variant_id ) ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored variant_id does not match compatibility_key prefix.' );
		}

		if ( ! hash_equals( sp_price_compatibility_hash( $compatibility_key ), $comp_hash ) ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored compatibility key hash does not match.' );
		}

		$geo_scope = isset( $row['geographic_scope'] ) && is_string( $row['geographic_scope'] ) ? trim( $row['geographic_scope'] ) : '';
		if ( '' === $geo_scope || ( 'unspecified' !== $geo_scope && ! preg_match( '/^[a-z0-9][a-z0-9_-]{1,47}$/D', $geo_scope ) ) ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored observation has invalid geographic_scope.' );
		}

		$product_url = null;
		if ( array_key_exists( 'product_url', $row ) && null !== $row['product_url'] ) {
			if ( ! is_string( $row['product_url'] ) || '' === trim( $row['product_url'] ) || ! $this->is_valid_source_url( $source, $row['product_url'] ) ) {
				return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored observation has invalid product_url.' );
			}
			$product_url = trim( $row['product_url'] );
		}

		$reason_code = isset( $row['reason_code'] ) && is_string( $row['reason_code'] ) ? trim( $row['reason_code'] ) : '';
		if ( strlen( $reason_code ) > 64 || ( '' !== $reason_code && ! preg_match( '/^[a-z0-9_]+$/D', $reason_code ) ) ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored observation has invalid reason_code.' );
		}

		$observation = array(
			'product_id'             => $product_id,
			'ingredient_key'         => $ingredient_key,
			'brand_id'               => $brand_id,
			'brand_name'             => $brand_name,
			'source'                 => $source,
			'title'                  => $title,
			'package_price'          => $decimals['package_price'],
			'package_quantity'       => $decimals['package_quantity'],
			'unit'                   => $unit,
			'unit_price'             => $decimals['unit_price'],
			'available'              => $available,
			'regular_price_verified' => $regular_verified,
			'brand_confidence'       => $brand_confidence,
			'needs_review'           => $needs_review,
			'observed_at'            => $observed_iso,
		);

		$audit_res = $this->restore_internal_audit( $row['audit_json'] ?? null, $observation, $observed_utc, $geo_scope, $product_url );
		if ( ! $audit_res['ok'] ) {
			return $audit_res;
		}

		return array(
			'ok'          => true,
			'observation' => $observation,
			'audit'       => $audit_res['audit'],
			'meta'        => array(
				'id'                  => $id,
				'run_id'              => $run_id,
				'observation_hash'    => $obs_hash,
				'variant_id'          => $variant_id,
				'compatibility_key'   => $compatibility_key,
				'compatibility_hash'  => $comp_hash,
				'geographic_scope'    => $geo_scope,
				'geographic_verified' => 'unspecified' !== $geo_scope,
				'observation_status'  => $obs_status,
				'reason_code'         => $reason_code,
				'product_url'         => $product_url,
				'has_stored_audit'    => null !== ( $row['audit_json'] ?? null ),
				'created_at'          => $created_iso,
			),
		);
	}

	private function restore_decimals( array $row, bool $available, bool $regular_verified, string $unit ): array {
		$raw_p = $row['package_price'] ?? null;
		$raw_q = $row['package_quantity'] ?? null;
		$raw_u = $row['unit_price'] ?? null;

		if ( ! $available ) {
			if ( null === $raw_p && null === $raw_q && null === $raw_u ) {
				if ( $regular_verified ) {
					return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Unavailable observation without price cannot have regular_price_verified=1.' );
				}
				return array( 'ok' => true, 'package_price' => null, 'package_quantity' => null, 'unit_price' => null );
			}
			$p = null !== $raw_p ? $this->validate_exact_decimal( $raw_p, 16, 4 ) : null;
			$q = null !== $raw_q ? $this->validate_exact_decimal( $raw_q, 16, 6 ) : null;
			$u = null !== $raw_u ? $this->validate_exact_decimal( $raw_u, 18, 6 ) : null;
			if ( ( null !== $raw_p && null === $p ) || ( null !== $raw_q && null === $q ) || ( null !== $raw_u && null === $u ) || ( $regular_verified && null === $p ) ) {
				return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored unavailable observation has malformed DECIMAL values.' );
			}
			return array( 'ok' => true, 'package_price' => $p, 'package_quantity' => $q, 'unit_price' => $u );
		}

		if ( ! $regular_verified ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored available observation lacks verified regular price.' );
		}

		$p = $this->validate_exact_decimal( $raw_p, 16, 4 );
		$q = $this->validate_exact_decimal( $raw_q, 16, 6 );
		$u = $this->validate_exact_decimal( $raw_u, 18, 6 );
		if ( null === $p || null === $q || null === $u ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored available observation has missing or invalid DECIMAL prices/quantities.' );
		}
		if ( 'عدد' === $unit && ! str_ends_with( $q, '.000000' ) ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored count observation has fractional package_quantity.' );
		}

		$calc_u = $this->divide_exact_decimal( $p, $q );
		if ( null === $calc_u || ! $this->decimals_consistent( $u, $calc_u ) ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored unit_price is inconsistent with package_price / package_quantity.' );
		}

		return array( 'ok' => true, 'package_price' => $p, 'package_quantity' => $q, 'unit_price' => $u );
	}

	private function validate_exact_decimal( $raw, int $precision, int $scale ): ?string {
		if ( ! is_string( $raw ) && ! is_int( $raw ) ) {
			return null;
		}
		$str = trim( (string) $raw );
		if ( ! preg_match( '/^([0-9]+)(?:\.([0-9]+))?$/D', $str, $m ) ) {
			return null;
		}
		// Reject unexpected non-zero precision beyond column scale so retrieval never silently rounds.
		if ( isset( $m[2] ) && strlen( $m[2] ) > $scale && '' !== ltrim( substr( $m[2], $scale ), '0' ) ) {
			return null;
		}
		$formatted = sp_price_format_decimal( $str, $scale, false );
		if ( null === $formatted || preg_match( '/^0(?:\.0+)?$/D', $formatted ) ) {
			return null;
		}
		$parts = explode( '.', $formatted, 2 );
		return strlen( $parts[0] ) <= ( $precision - $scale ) ? $formatted : null;
	}

	private function divide_exact_decimal( string $price, string $quantity ): ?string {
		$divisor   = (int) str_replace( '.', '', $quantity );
		$digits    = str_replace( '.', '', $price ) . '00000000';
		$remainder = 0;
		$result    = '';
		foreach ( str_split( $digits ) as $digit ) {
			$remainder = ( $remainder * 10 ) + (int) $digit;
			$result   .= intdiv( $remainder, $divisor );
			$remainder %= $divisor;
		}
		$result = ltrim( $result, '0' );
		if ( strlen( $result ) > 18 ) {
			return null;
		}
		$rounded = (int) $result + (int) ( ( 2 * $remainder ) >= $divisor );
		if ( $rounded <= 0 || $rounded > 999999999999999999 ) {
			return null;
		}
		$text = str_pad( (string) $rounded, 7, '0', STR_PAD_LEFT );
		return substr( $text, 0, -6 ) . '.' . substr( $text, -6 );
	}

	private function decimals_consistent( string $stored_u, string $calc_u ): bool {
		$stored_micro = (int) str_replace( '.', '', $stored_u );
		$calc_micro   = (int) str_replace( '.', '', $calc_u );
		$diff_micro   = abs( $stored_micro - $calc_micro );
		if ( $diff_micro <= intdiv( $calc_micro, 2000 ) ) {
			return true;
		}
		return $diff_micro <= 550000 && $diff_micro <= intdiv( $calc_micro, 200 );
	}

	private function restore_internal_audit(
		$raw_audit_json,
		array $observation,
		string $observed_utc,
		string $geo_scope,
		?string $product_url
	): array {
		$decoded = array();
		if ( null !== $raw_audit_json ) {
			if ( ! is_string( $raw_audit_json ) || '' === trim( $raw_audit_json ) || strlen( $raw_audit_json ) > self::MAX_STORED_AUDIT_BYTES ) {
				return array( 'ok' => false, 'code' => 'invalid_stored_json', 'message' => 'Stored audit_json is empty, non-string, or exceeds byte bounds.' );
			}
			if ( ! str_starts_with( ltrim( $raw_audit_json ), '{' ) && '[]' !== trim( $raw_audit_json ) ) {
				return array( 'ok' => false, 'code' => 'invalid_stored_json', 'message' => 'Stored audit_json must decode to a JSON object.' );
			}
			try {
				$parsed = json_decode( $raw_audit_json, true, 32, JSON_THROW_ON_ERROR );
			} catch ( JsonException $e ) {
				return array( 'ok' => false, 'code' => 'invalid_stored_json', 'message' => 'Stored audit_json could not be decoded.' );
			}
			if ( ! is_array( $parsed ) ) {
				return array( 'ok' => false, 'code' => 'invalid_stored_json', 'message' => 'Stored audit_json did not decode to an array.' );
			}
			$decoded = $parsed;
		}

		// Verify stored audit identity never conflicts with the observation row.
		if ( isset( $decoded['source'] ) && ( ! is_string( $decoded['source'] ) || strtolower( trim( $decoded['source'] ) ) !== $observation['source'] ) ) {
			return array( 'ok' => false, 'code' => 'corrupted_stored_audit', 'message' => 'Stored audit source mismatches observation row.' );
		}
		if ( isset( $decoded['ingredient_key'] ) && ( ! is_string( $decoded['ingredient_key'] ) || trim( $decoded['ingredient_key'] ) !== $observation['ingredient_key'] ) ) {
			return array( 'ok' => false, 'code' => 'corrupted_stored_audit', 'message' => 'Stored audit ingredient_key mismatches observation row.' );
		}
		if ( isset( $decoded['product_id'] ) ) {
			$aud_pid = is_int( $decoded['product_id'] ) ? (string) $decoded['product_id'] : ( is_string( $decoded['product_id'] ) ? trim( $decoded['product_id'] ) : null );
			if ( null === $aud_pid || $aud_pid !== $observation['product_id'] ) {
				return array( 'ok' => false, 'code' => 'corrupted_stored_audit', 'message' => 'Stored audit product_id mismatches observation row.' );
			}
		}
		if ( array_key_exists( 'available', $decoded ) && $decoded['available'] !== $observation['available'] ) {
			return array( 'ok' => false, 'code' => 'corrupted_stored_audit', 'message' => 'Stored audit availability mismatches observation row.' );
		}
		if ( isset( $decoded['observed_at'] ) && sp_price_to_utc_datetime( $decoded['observed_at'] ) !== $observed_utc ) {
			return array( 'ok' => false, 'code' => 'corrupted_stored_audit', 'message' => 'Stored audit observed_at mismatches observation row.' );
		}
		if ( 'snapp_market' === $observation['source'] && isset( $decoded['vendor']['vendor_id'] ) ) {
			if ( ! is_string( $decoded['vendor']['vendor_id'] ) || explode( ':', $observation['product_id'], 2 )[0] !== $decoded['vendor']['vendor_id'] ) {
				return array( 'ok' => false, 'code' => 'corrupted_stored_audit', 'message' => 'Stored audit vendor_id mismatches Snapp product_id.' );
			}
		}
		if ( isset( $decoded['product_url'] ) && null !== $decoded['product_url'] && '' !== $decoded['product_url'] ) {
			if ( ! is_string( $decoded['product_url'] ) || ! $this->is_valid_source_url( $observation['source'], $decoded['product_url'] ) ) {
				return array( 'ok' => false, 'code' => 'corrupted_stored_audit', 'message' => 'Stored audit product_url is invalid.' );
			}
			if ( null !== $product_url && trim( $decoded['product_url'] ) !== $product_url ) {
				return array( 'ok' => false, 'code' => 'corrupted_stored_audit', 'message' => 'Stored audit product_url conflicts with column product_url.' );
			}
		}

		$loc_res = $this->reconcile_audit_location( $decoded['location'] ?? null, $geo_scope );
		if ( ! $loc_res['ok'] ) {
			return $loc_res;
		}

		$audit                   = $decoded;
		$audit['source']         = $observation['source'];
		$audit['ingredient_key'] = $observation['ingredient_key'];
		$audit['product_id']     = $observation['product_id'];
		$audit['available']      = $observation['available'];
		$audit['observed_at']    = $observation['observed_at'];
		$audit['location']       = $loc_res['location'];

		if ( null !== $product_url && ! array_key_exists( 'product_url', $audit ) ) {
			$audit['product_url'] = $product_url;
		}

		return array( 'ok' => true, 'audit' => $audit );
	}

	private function reconcile_audit_location( $raw_loc, string $geo_scope ): array {
		if ( null !== $raw_loc && ! is_array( $raw_loc ) ) {
			return array( 'ok' => false, 'code' => 'corrupted_stored_audit', 'message' => 'Stored audit location must be an array or null.' );
		}

		$loc_array    = is_array( $raw_loc ) ? $raw_loc : array();
		$raw_city     = $loc_array['city'] ?? ( $loc_array['canonical_city'] ?? null );
		$loc_verified = array_key_exists( 'verified', $loc_array ) && true === $loc_array['verified'];

		if ( null !== $raw_city && ! is_string( $raw_city ) ) {
			return array( 'ok' => false, 'code' => 'corrupted_stored_audit', 'message' => 'Stored audit location city must be a string or null.' );
		}
		$city_str   = is_string( $raw_city ) && '' !== trim( $raw_city ) ? trim( $raw_city ) : null;
		$canon_city = null !== $city_str ? $this->canonicalize_city( $city_str ) : null;

		if ( 'unspecified' === $geo_scope ) {
			// Never fabricate location verification; reject contradictory verified claims on unspecified rows.
			if ( $loc_verified && null !== $city_str ) {
				return array( 'ok' => false, 'code' => 'corrupted_stored_audit', 'message' => 'Stored audit claims verified city on an unspecified geographic_scope row.' );
			}
			$location             = $loc_array;
			$location['city']     = $city_str;
			$location['province'] = isset( $loc_array['province'] ) && is_string( $loc_array['province'] ) && '' !== trim( $loc_array['province'] ) ? trim( $loc_array['province'] ) : null;
			$location['region']   = isset( $loc_array['region'] ) && is_string( $loc_array['region'] ) && '' !== trim( $loc_array['region'] ) ? trim( $loc_array['region'] ) : null;
			$location['status']   = null !== $city_str ? 'unverified' : 'unknown';
			$location['verified'] = false;
			return array( 'ok' => true, 'location' => $location );
		}

		// Row carries verified geographic_scope in DB.
		if ( null !== $canon_city && $loc_verified && $canon_city !== $geo_scope ) {
			return array( 'ok' => false, 'code' => 'corrupted_stored_audit', 'message' => 'Stored audit verified city conflicts with row geographic_scope.' );
		}

		$preserved_city       = ( null !== $city_str && $canon_city === $geo_scope ) ? $city_str : $geo_scope;
		$location             = $loc_array;
		$location['city']     = $preserved_city;
		$location['province'] = isset( $loc_array['province'] ) && is_string( $loc_array['province'] ) && '' !== trim( $loc_array['province'] ) ? trim( $loc_array['province'] ) : null;
		$location['region']   = isset( $loc_array['region'] ) && is_string( $loc_array['region'] ) && '' !== trim( $loc_array['region'] ) ? trim( $loc_array['region'] ) : null;
		$location['status']   = 'verified';
		$location['verified'] = true;

		return array( 'ok' => true, 'location' => $location );
	}

	private function canonicalize_city( string $raw_city ): ?string {
		if ( function_exists( 'sp_vagg_canonicalize_city' ) ) {
			return sp_vagg_canonicalize_city( $raw_city );
		}
		if ( function_exists( 'sp_snapp_canonicalize_city' ) ) {
			return sp_snapp_canonicalize_city( $raw_city );
		}
		$cities = array( 'تهران' => 'tehran', 'کرج' => 'karaj', 'اصفهان' => 'isfahan', 'مشهد' => 'mashhad', 'شیراز' => 'shiraz', 'تبریز' => 'tabriz', 'قم' => 'qom', 'اهواز' => 'ahvaz', 'رشت' => 'rasht', 'یزد' => 'yazd' );
		$trim   = trim( $raw_city );
		return $cities[ $trim ] ?? strtolower( $trim );
	}

	private function is_valid_source_product_id( string $source, string $product_id ): bool {
		if ( '' === $product_id || strlen( $product_id ) > 120 ) {
			return false;
		}
		if ( 'digikala_fresh' === $source ) {
			return 1 === preg_match( '/^[1-9][0-9]*$/D', $product_id );
		}
		if ( 'snapp_market' === $source ) {
			if ( ! preg_match( '/^[a-zA-Z0-9_.-]+:[a-zA-Z0-9_.-]+$/D', $product_id ) ) {
				return false;
			}
			$parts = explode( ':', $product_id, 2 );
			return ! ( preg_match( '/^[0-9]+$/D', $parts[1] ) && '' === ltrim( $parts[1], '0' ) );
		}
		return false;
	}

	private function is_valid_source_url( string $source, string $raw_url ): bool {
		$trimmed = trim( $raw_url );
		if ( '' === $trimmed || strlen( $trimmed ) > 512 || preg_match( '/\s/', $trimmed ) || ! $this->is_clean_utf8( $trimmed ) ) {
			return false;
		}
		$parts  = parse_url( $trimmed );
		$scheme = isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : '';
		$host   = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || ! in_array( $scheme, array( 'https', 'http' ), true ) || '' === $host ) {
			return false;
		}
		$expected = self::ALLOWED_SOURCES[ $source ] ?? '';
		return '' !== $expected && ( $host === $expected || str_ends_with( $host, '.' . $expected ) );
	}

	private function parse_positive_db_int( $val ): ?int {
		if ( is_int( $val ) ) {
			return $val > 0 ? $val : null;
		}
		if ( is_string( $val ) && preg_match( '/^[1-9][0-9]{0,18}$/D', $val ) ) {
			$int_val = (int) $val;
			return $int_val > 0 ? $int_val : null;
		}
		return null;
	}

	private function parse_db_bool( $val ): ?bool {
		if ( 1 === $val || '1' === $val ) {
			return true;
		}
		if ( 0 === $val || '0' === $val ) {
			return false;
		}
		return null;
	}

	private function mysql_utc_to_iso8601( $raw_dt ): ?string {
		if ( ! is_string( $raw_dt ) ) {
			return null;
		}
		$trimmed = trim( $raw_dt );
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/D', $trimmed, $m ) ) {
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
		return sprintf( '%04d-%02d-%02dT%02d:%02d:%02dZ', $yr, $mo, $dy, $hr, $mi, $sc );
	}

	private function is_clean_utf8( string $value ): bool {
		return '' === $value || ( 1 === preg_match( '//u', $value ) && 0 === preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value ) );
	}

	private function utf8_length( string $value ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : (int) preg_match_all( '/./us', $value );
	}

	private function reset_db_error(): void {
		if ( property_exists( $this->db, 'last_error' ) || isset( $this->db->last_error ) ) {
			$this->db->last_error = '';
		}
	}

	private function last_db_error(): string {
		return isset( $this->db->last_error ) && is_string( $this->db->last_error ) ? trim( $this->db->last_error ) : '';
	}

	private function page_error(
		string $code,
		string $message,
		?int $run_id,
		?string $ingredient_key,
		int $after_id = 0,
		?int $page_size = null
	): array {
		return array(
			'ok'           => false,
			'status'       => 'error',
			'code'         => $code,
			'message'      => $message,
			'is_complete'  => false,
			'filters'      => array(
				'run_id'         => $run_id,
				'ingredient_key' => $ingredient_key,
			),
			'observations' => array(),
			'audits'       => array(),
			'record_meta'  => array(),
			'pagination'   => array(
				'after_id'      => $after_id,
				'next_after_id' => null,
				'last_seen_id'  => null,
				'page_size'     => $page_size ?? $this->default_page_size,
				'returned'      => 0,
				'has_more'      => false,
				'is_complete'   => false,
			),
		);
	}

	private function aggregation_error(
		string $code,
		string $message,
		int $run_id,
		string $ingredient_key,
		?int $safety_limit = null,
		?int $page_size = null,
		?string $run_status = null,
		int $pages_read = 0
	): array {
		return array(
			'ok'                  => false,
			'status'              => 'error',
			'code'                => $code,
			'message'             => $message,
			'is_complete'         => false,
			'run_id'              => $run_id,
			'run_status'          => $run_status,
			'ingredient_key'      => $ingredient_key,
			'geographic_scope'    => null,
			'observations'        => array(),
			'audits'              => array(),
			'record_meta'         => array(),
			'aggregation_options' => null,
			'pagination'          => array(
				'after_id'      => 0,
				'next_after_id' => null,
				'last_seen_id'  => null,
				'page_size'     => $page_size ?? self::MAX_PAGE_SIZE,
				'returned'      => 0,
				'pages_read'    => $pages_read,
				'safety_limit'  => $safety_limit ?? $this->default_safety_limit,
				'has_more'      => false,
				'is_complete'   => false,
			),
		);
	}
}
