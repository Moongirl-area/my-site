<?php
/**
 * Soodpaz Phase 7.2A.1 — Collection Run Lifecycle Repository.
 *
 * Target path: theme/inc/price-run-repository.php
 *
 * @package Soodpaz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'sp_price_schema_tables' ) && file_exists( __DIR__ . '/price-schema.php' ) ) {
	require_once __DIR__ . '/price-schema.php';
}

final class SP_Price_Run_Repository {

	private const ALLOWED_TRIGGERS  = array( 'scheduled', 'manual', 'cli', 'retry', 'import' );
	private const PROHIBITED_TOKENS = array( 'torob', 'emalls', 'mayadin', 'meydan', 'tarobar', 'municipal', 'wholesale', 'omdeh', 'b2b', 'aggregator', 'lowest_price' );
	private const MAX_SOURCES_BYTES = 16384;
	private const MAX_SUMMARY_BYTES = 65536;

	private object $db;
	private ?string $prefix_override;

	public function __construct( ?object $db = null, ?string $prefix_override = null ) {
		$resolved = $db ?? ( $GLOBALS['wpdb'] ?? null );
		if ( ! is_object( $resolved ) || ! method_exists( $resolved, 'prepare' ) || ! method_exists( $resolved, 'query' ) || ! method_exists( $resolved, 'get_row' ) ) {
			throw new InvalidArgumentException( 'A valid $wpdb-compatible database object is required.' );
		}
		$this->db              = $resolved;
		$this->prefix_override = $prefix_override;
	}

	/**
	 * Create a collection run with UUID v4 generation, idempotent retries, and conflict rejection.
	 *
	 * @param array<string,mixed> $args Run attributes.
	 * @return array<string,mixed>
	 */
	public function create_run( array $args = array() ): array {
		$table = $this->runs_table();
		if ( null === $table ) {
			return $this->error( 'invalid_table_schema', 'Could not resolve validated price runs table name.' );
		}

		$has_uuid = array_key_exists( 'run_uuid', $args ) && null !== $args['run_uuid'];
		$run_uuid = $has_uuid ? $this->normalize_uuid_v4( $args['run_uuid'] ) : $this->generate_uuid_v4();
		if ( null === $run_uuid ) {
			return $this->error( 'invalid_run_uuid', 'run_uuid must be a valid RFC 4122 UUID v4 string.' );
		}

		$trigger = $this->normalize_trigger( $args['trigger_type'] ?? 'scheduled' );
		if ( null === $trigger ) {
			return $this->error( 'invalid_trigger_type', 'Unsupported trigger_type value.' );
		}

		$scope = $this->normalize_geographic_scope( $args['geographic_scope'] ?? 'unspecified' );
		if ( null === $scope ) {
			return $this->error( 'invalid_geographic_scope', 'Invalid geographic_scope value.' );
		}

		$sources = $this->normalize_sources( $args['sources_attempted'] ?? ( $args['sources'] ?? array() ) );
		if ( ! $sources['ok'] ) {
			return $this->error( $sources['code'], $sources['message'] );
		}

		$summary = $this->encode_bounded_json( $args['summary'] ?? null, self::MAX_SUMMARY_BYTES );
		if ( ! $summary['ok'] ) {
			return $this->error( $summary['code'], $summary['message'] );
		}

		$started_utc = array_key_exists( 'started_at_utc', $args ) && null !== $args['started_at_utc']
			? $this->normalize_utc_timestamp( $args['started_at_utc'] )
			: gmdate( 'Y-m-d H:i:s' );
		if ( null === $started_utc ) {
			return $this->error( 'invalid_started_at_utc', 'started_at_utc must be an explicit UTC timestamp.' );
		}

		if ( $has_uuid ) {
			$existing = $this->get_run_by_uuid( $run_uuid );
			if ( ! $existing['ok'] && 'run_not_found' !== $existing['code'] ) {
				return $existing;
			}
			if ( $existing['ok'] ) {
				return $this->resolve_uuid_reuse( $existing['run'], $trigger, $scope, $sources['list'], $summary['data'], isset( $args['started_at_utc'] ) ? $started_utc : null );
			}
		}

		$this->reset_db_error();
		$sql      = $this->prepare_insert_sql( $table, $run_uuid, $trigger, $scope, $sources['json'], $summary['json'], $started_utc );
		if ( ! is_string( $sql ) || '' === trim( $sql ) ) {
			return $this->error( 'database_error', 'Failed to prepare run write.' );
		}
		$affected = $this->db->query( $sql );
		$db_err   = $this->last_db_error();

		if ( 1 !== $affected || '' !== $db_err ) {
			if ( $has_uuid ) {
				$race = $this->get_run_by_uuid( $run_uuid );
				if ( $race['ok'] ) {
					return $this->resolve_uuid_reuse( $race['run'], $trigger, $scope, $sources['list'], $summary['data'], isset( $args['started_at_utc'] ) ? $started_utc : null );
				}
			}
			return $this->error( 'database_error', 'Failed to insert collection run.', array( 'run_uuid' => $run_uuid ) );
		}

		$insert_id = isset( $this->db->insert_id ) ? (int) $this->db->insert_id : 0;
		$created   = $insert_id > 0 ? $this->get_run( $insert_id ) : $this->get_run_by_uuid( $run_uuid );
		if ( ! $created['ok'] || $created['run']['run_uuid'] !== $run_uuid ) {
			return $this->error( 'database_error', 'Collection run could not be verified after insert.', array( 'cause' => $created['code'], 'run_uuid' => $run_uuid ) );
		}

		return array( 'ok' => true, 'status' => 'created', 'code' => null, 'run' => $created['run'] );
	}

	/**
	 * Fetch a collection run by numeric ID.
	 *
	 * @param int $run_id Primary key ID.
	 * @return array<string,mixed>
	 */
	public function get_run( int $run_id ): array {
		if ( $run_id <= 0 ) {
			return $this->error( 'invalid_run_id', 'run_id must be a positive integer.' );
		}
		return $this->read_run( 'id = %d', $run_id );
	}

	public function get_run_by_uuid( string $run_uuid ): array {
		$norm = $this->normalize_uuid_v4( $run_uuid );
		if ( null === $norm ) {
			return $this->error( 'invalid_run_uuid', 'Invalid run UUID v4.' );
		}
		return $this->read_run( 'run_uuid = %s', $norm );
	}

	// Only the two fixed predicates above are permitted.
	private function read_run( string $predicate, $value ): array {
		$table = $this->runs_table();
		if ( null === $table ) {
			return $this->error( 'invalid_table_schema', 'Could not resolve validated price runs table name.' );
		}

		$this->reset_db_error();
		$sql = $this->db->prepare(
			"SELECT id, run_uuid, trigger_type, status, geographic_scope, sources_attempted, summary_json, started_at_utc, finished_at_utc FROM {$table} WHERE {$predicate} LIMIT 1",
			$value
		);
		if ( ! is_string( $sql ) || '' === trim( $sql ) ) {
			return $this->error( 'database_error', 'Failed to prepare run lookup.' );
		}
		$row = $this->db->get_row( $sql, defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
		$err = $this->last_db_error();

		if ( false === $row || '' !== $err ) {
			return $this->error( 'database_error', 'Database error while reading collection run.' );
		}
		if ( is_object( $row ) ) {
			$row = get_object_vars( $row );
		}
		if ( ! is_array( $row ) || empty( $row ) ) {
			return $this->error( 'run_not_found', 'Collection run not found.' );
		}

		try {
			$run = $this->hydrate_row( $row );
		} catch ( JsonException $e ) {
			return $this->error( 'invalid_stored_metadata', 'Run metadata could not be decoded.' );
		}
		return array( 'ok' => true, 'status' => 'found', 'code' => null, 'run' => $run );
	}

	/**
	 * Atomically transition an active `running` run to `completed`.
	 *
	 * @param int                      $run_id          Run primary key.
	 * @param array<string,mixed>|null $summary         Optional completion summary.
	 * @param mixed                    $finished_at_utc Optional explicit UTC finish timestamp.
	 * @return array<string,mixed>
	 */
	public function finish_run( int $run_id, ?array $summary = null, $finished_at_utc = null ): array {
		return $this->transition_run( $run_id, 'completed', $summary, $finished_at_utc );
	}

	/**
	 * Atomically transition an active `running` run to `failed`.
	 *
	 * @param int                      $run_id          Run primary key.
	 * @param array<string,mixed>|null $summary         Optional failure summary.
	 * @param mixed                    $finished_at_utc Optional explicit UTC finish timestamp.
	 * @return array<string,mixed>
	 */
	public function fail_run( int $run_id, ?array $summary = null, $finished_at_utc = null ): array {
		return $this->transition_run( $run_id, 'failed', $summary, $finished_at_utc );
	}

	private function transition_run( int $run_id, string $target_status, ?array $summary, $finished_at_utc ): array {
		$current = $this->get_run( $run_id );
		if ( ! $current['ok'] ) {
			return $current;
		}
		$run = $current['run'];

		if ( 'running' !== $run['status'] ) {
			return $this->error(
				'invalid_status_transition',
				sprintf( 'Cannot modify run in terminal state %s.', $run['status'] ),
				array( 'current_status' => $run['status'], 'target_status' => $target_status )
			);
		}

		$finish_utc = null !== $finished_at_utc
			? $this->normalize_utc_timestamp( $finished_at_utc )
			: gmdate( 'Y-m-d H:i:s' );
		if ( null === $finish_utc ) {
			return $this->error( 'invalid_finished_at_utc', 'finished_at_utc must be an explicit UTC timestamp.' );
		}

		if ( strcmp( $finish_utc, (string) $run['started_at_utc'] ) < 0 ) {
			return $this->error(
				'finish_before_start',
				'finished_at_utc cannot precede started_at_utc.',
				array( 'started_at_utc' => $run['started_at_utc'], 'finished_at_utc' => $finish_utc )
			);
		}

		$encoded_summary = $this->encode_bounded_json( $summary, self::MAX_SUMMARY_BYTES );
		if ( ! $encoded_summary['ok'] ) {
			return $this->error( $encoded_summary['code'], $encoded_summary['message'] );
		}

		$table = $this->runs_table();
		if ( null === $table ) {
			return $this->error( 'invalid_table_schema', 'Could not resolve validated price runs table name.' );
		}

		$this->reset_db_error();
		if ( null === $encoded_summary['json'] ) {
			$sql = $this->db->prepare(
				"UPDATE {$table} SET status = %s, finished_at_utc = %s WHERE id = %d AND status = 'running'",
				$target_status,
				$finish_utc,
				$run_id
			);
		} else {
			$sql = $this->db->prepare(
				"UPDATE {$table} SET status = %s, summary_json = %s, finished_at_utc = %s WHERE id = %d AND status = 'running'",
				$target_status,
				$encoded_summary['json'],
				$finish_utc,
				$run_id
			);
		}

		if ( ! is_string( $sql ) || '' === trim( $sql ) ) {
			return $this->error( 'database_error', 'Failed to prepare run write.' );
		}
		$affected = $this->db->query( $sql );
		$err      = $this->last_db_error();
		if ( false === $affected || '' !== $err ) {
			return $this->error( 'database_error', 'Failed to update collection run status.' );
		}
		if ( 0 === (int) $affected ) {
			$latest = $this->get_run( $run_id );
			if ( ! $latest['ok'] ) {
				return $latest;
			}
			return $this->error(
				'invalid_status_transition',
				'Concurrent modification prevented status transition from running.',
				array( 'current_status' => $latest['run']['status'], 'target_status' => $target_status )
			);
		}

		$updated = $this->get_run( $run_id );
		if ( ! $updated['ok'] ) {
			return $updated;
		}

		if ( $updated['run']['status'] !== $target_status || $updated['run']['finished_at_utc'] !== $finish_utc ) {
			return $this->error( 'database_error', 'Run transition could not be verified.' );
		}
		return array( 'ok' => true, 'status' => $target_status, 'code' => null, 'run' => $updated['run'] );
	}

	private function resolve_uuid_reuse(
		array $existing,
		string $trigger,
		string $scope,
		array $sources,
		?array $summary,
		?string $started_utc
	): array {
		// An omitted start is server-generated. Terminal summaries replace creation metadata.
		$matches = $existing['trigger_type'] === $trigger
			&& $existing['geographic_scope'] === $scope
			&& $existing['sources_attempted'] === $sources
			&& ( null === $started_utc || $existing['started_at_utc'] === $started_utc )
			&& ( 'running' !== $existing['status'] || null === $summary || $existing['summary'] === $summary );

		if ( $matches ) {
			return array( 'ok' => true, 'status' => 'existing', 'code' => null, 'run' => $existing );
		}

		return $this->error(
			'uuid_conflict',
			'run_uuid is already assigned to a run with different attributes.',
			array( 'run_uuid' => $existing['run_uuid'] )
		);
	}

	private function prepare_insert_sql(
		string $table,
		string $uuid,
		string $trigger,
		string $scope,
		?string $sources_json,
		?string $summary_json,
		string $started_utc
	): string {
		$cols   = array( 'run_uuid', 'trigger_type', 'status', 'geographic_scope', 'started_at_utc' );
		$tokens = array( '%s', '%s', "'running'", '%s', '%s' );
		$vals   = array( $uuid, $trigger, $scope, $started_utc );

		if ( null !== $sources_json ) {
			$cols[]   = 'sources_attempted';
			$tokens[] = '%s';
			$vals[]   = $sources_json;
		}
		if ( null !== $summary_json ) {
			$cols[]   = 'summary_json';
			$tokens[] = '%s';
			$vals[]   = $summary_json;
		}

		$sql = sprintf( 'INSERT INTO %s (%s) VALUES (%s)', $table, implode( ', ', $cols ), implode( ', ', $tokens ) );
		return (string) $this->db->prepare( $sql, ...$vals );
	}

	private function runs_table(): ?string {
		if ( ! function_exists( 'sp_price_schema_tables' ) ) {
			return null;
		}
		try {
			$tables = sp_price_schema_tables( $this->db, $this->prefix_override );
		} catch ( Throwable $e ) {
			return null;
		}
		$name = $tables['runs'] ?? '';
		return ( is_string( $name ) && preg_match( '/^[A-Za-z0-9_]+$/', $name ) ) ? $name : null;
	}

	private function generate_uuid_v4(): string {
		$b    = random_bytes( 16 );
		$b[6] = chr( ( ord( $b[6] ) & 0x0f ) | 0x40 );
		$b[8] = chr( ( ord( $b[8] ) & 0x3f ) | 0x80 );
		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $b ), 4 ) );
	}

	private function normalize_uuid_v4( $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$norm = strtolower( trim( $value ) );
		return preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $norm ) ? $norm : null;
	}

	private function normalize_trigger( $trigger ): ?string {
		if ( ! is_string( $trigger ) ) {
			return null;
		}
		$norm = strtolower( trim( $trigger ) );
		return in_array( $norm, self::ALLOWED_TRIGGERS, true ) ? $norm : null;
	}

	private function normalize_geographic_scope( $scope ): ?string {
		if ( null === $scope || '' === $scope ) {
			return 'unspecified';
		}
		if ( ! is_string( $scope ) ) {
			return null;
		}
		$trimmed = trim( $scope );
		if ( '' === $trimmed || 'unspecified' === strtolower( $trimmed ) ) {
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
		return ( is_string( $canon ) && preg_match( '/^[a-z0-9][a-z0-9_-]{1,47}$/', $canon ) ) ? $canon : null;
	}

	private function normalize_sources( $sources ): array {
		if ( null === $sources || array() === $sources ) {
			return array( 'ok' => true, 'list' => array(), 'json' => null );
		}
		if ( ! is_array( $sources ) ) {
			return array( 'ok' => false, 'code' => 'invalid_sources', 'message' => 'sources_attempted must be an array.' );
		}

		$unique = array();
		foreach ( $sources as $src ) {
			if ( ! is_string( $src ) ) {
				return array( 'ok' => false, 'code' => 'invalid_source_identifier', 'message' => 'Source identifiers must be strings.' );
			}
			$slug = strtolower( trim( $src ) );
			if ( ! preg_match( '/^[a-z0-9][a-z0-9_-]{1,47}$/', $slug ) ) {
				return array( 'ok' => false, 'code' => 'invalid_source_identifier', 'message' => 'Malformed source identifier.' );
			}
			if ( $this->is_prohibited_source( $slug ) || ! in_array( $slug, array( 'digikala_fresh', 'snapp_market' ), true ) ) {
				return array( 'ok' => false, 'code' => 'prohibited_price_source', 'message' => 'Unsupported retail source: ' . $slug );
			}
			$unique[ $slug ] = true;
		}

		$list = array_keys( $unique );
		sort( $list, SORT_STRING );
		$encoded = $this->encode_bounded_json( $list, self::MAX_SOURCES_BYTES );
		if ( ! $encoded['ok'] ) {
			return $encoded;
		}
		return array( 'ok' => true, 'list' => $list, 'json' => $encoded['json'] );
	}

	private function is_prohibited_source( string $source_id ): bool {
		if ( function_exists( 'sp_adapter_is_prohibited_source' ) && sp_adapter_is_prohibited_source( $source_id ) ) {
			return true;
		}
		foreach ( self::PROHIBITED_TOKENS as $token ) {
			if ( false !== strpos( $source_id, $token ) ) {
				return true;
			}
		}
		return false;
	}

	private function normalize_utc_timestamp( $timestamp ): ?string {
		if ( $timestamp instanceof DateTimeInterface ) {
			return 0 === $timestamp->getOffset() ? $this->normalize_utc_timestamp( $timestamp->format( 'Y-m-d H:i:s' ) ) : null;
		}
		if ( ! is_string( $timestamp ) ) {
			return null;
		}
		$s = trim( $timestamp );
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})([T ])(\d{2}):(\d{2}):(\d{2})(Z|[+-]00:?00)?$/', $s, $m ) ) {
			return null;
		}
		if ( 'T' === $m[4] && empty( $m[8] ) ) {
			return null;
		}
		if ( in_array( $m[8] ?? '', array( '-00:00', '-0000' ), true ) ) {
			return null;
		}
		$yr = (int) $m[1];
		$mo = (int) $m[2];
		$dy = (int) $m[3];
		$hr = (int) $m[5];
		$mi = (int) $m[6];
		$sc = (int) $m[7];
		if ( $yr < 2020 || $yr > 2100 || ! checkdate( $mo, $dy, $yr ) || $hr > 23 || $mi > 59 || $sc > 59 ) {
			return null;
		}
		return sprintf( '%04d-%02d-%02d %02d:%02d:%02d', $yr, $mo, $dy, $hr, $mi, $sc );
	}

	private function encode_bounded_json( $data, int $max_bytes ): array {
		if ( null === $data ) {
			return array( 'ok' => true, 'json' => null, 'data' => null );
		}
		if ( ! is_array( $data ) ) {
			return array( 'ok' => false, 'code' => 'invalid_metadata_type', 'message' => 'Metadata must be an array or null.' );
		}
		$flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;
		try {
			$json = json_encode( $data, $flags | JSON_THROW_ON_ERROR, 16 );
		} catch ( JsonException $e ) {
			return array( 'ok' => false, 'code' => 'invalid_json_metadata', 'message' => 'Metadata could not be encoded to JSON.' );
		}
		if ( ! is_string( $json ) || strlen( $json ) > $max_bytes ) {
			return array( 'ok' => false, 'code' => 'metadata_too_large', 'message' => 'Metadata JSON exceeds byte limit.' );
		}
		return array( 'ok' => true, 'json' => $json, 'data' => json_decode( $json, true ) );
	}

	private function hydrate_row( array $row ): array {
		$sources = isset( $row['sources_attempted'] ) ? json_decode( $row['sources_attempted'], true, 32, JSON_THROW_ON_ERROR ) : array();
		$summary = isset( $row['summary_json'] ) ? json_decode( $row['summary_json'], true, 32, JSON_THROW_ON_ERROR ) : null;
		if ( ! is_array( $sources ) || array_values( array_filter( $sources, 'is_string' ) ) !== $sources
			|| ( isset( $row['summary_json'] ) && ! is_array( $summary ) ) ) {
			throw new JsonException( 'Invalid metadata shape.' );
		}
		return array(
			'id'                => isset( $row['id'] ) ? (int) $row['id'] : 0,
			'run_uuid'          => (string) ( $row['run_uuid'] ?? '' ),
			'trigger_type'      => (string) ( $row['trigger_type'] ?? '' ),
			'status'            => (string) ( $row['status'] ?? '' ),
			'geographic_scope'  => (string) ( $row['geographic_scope'] ?? 'unspecified' ),
			'sources_attempted' => $sources,
			'summary'           => $summary,
			'started_at_utc'    => (string) ( $row['started_at_utc'] ?? '' ),
			'finished_at_utc'   => ! empty( $row['finished_at_utc'] ) ? (string) $row['finished_at_utc'] : null,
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

	private function error( string $code, string $message, array $meta = array() ): array {
		$out = array( 'ok' => false, 'status' => 'error', 'code' => $code, 'message' => $message, 'run' => null );
		if ( ! empty( $meta ) ) {
			$out['meta'] = $meta;
		}
		return $out;
	}
}
