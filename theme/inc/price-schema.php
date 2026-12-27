<?php
/**
 * Soodpaz Phase 7.1 — Variant-Aware Retail Price Database Schema & Migration Definitions.
 *
 * Defines normalized MySQL/MariaDB storage for the variant-aware retail pricing engine:
 * 1. `{$prefix}sp_price_runs`         — Collection run metadata, geographic scope, and execution status.
 * 2. `{$prefix}sp_price_observations` — Individual store observations, DECIMAL prices/quantities, and separated audit evidence.
 * 3. `{$prefix}sp_price_proposals`    — Staged (`pending`) variant reference & per-brand price proposals awaiting admin review.
 * 4. `{$prefix}sp_price_history`      — Versioned ledger of admin-approved historical and active prices.
 *
 * Architectural & safety constraints:
 * - WordPress `$wpdb` and `dbDelta()` compatible; respects dynamic table prefixes and `utf8mb4` collations.
 * - Uses fixed-point `DECIMAL` columns for monetary, quantity, and ratio values (no `FLOAT`/`DOUBLE` columns).
 * - Uses deterministic SHA-256 `char(64)` hashes for long `compatibility_key` strings and composite uniqueness
 *   constraints so index widths remain within 767-byte `utf8mb4` limits across MySQL and MariaDB hosts.
 * - Stores timestamps in UTC (`datetime`).
 * - Registers no automatic hooks, runs no destructive SQL, and leaves user-defined prices (`sp_calc_store`)
 *   and legacy `sp_prices` options untouched.
 * - Migrations run only when `sp_price_schema_migrate()` is called explicitly.
 *
 * @package Soodpaz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SP_PRICE_SCHEMA_VERSION', '1.0.0' );
define( 'SP_PRICE_SCHEMA_OPTION', 'sp_price_schema_version' );

/**
 * Resolve dynamic table names for the retail price engine using `$wpdb->prefix` or an explicit override.
 *
 * @param object|null $db              Optional `$wpdb`-compatible database object.
 * @param string|null $prefix_override Optional explicit table prefix (used in isolated SQL tests).
 * @return array{runs:string, observations:string, proposals:string, history:string}
 */
function sp_price_schema_tables( ?object $db = null, ?string $prefix_override = null ): array {
	if ( null !== $prefix_override ) {
		$prefix = $prefix_override;
	} else {
		if ( null === $db && isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) ) {
			$db = $GLOBALS['wpdb'];
		}
		$prefix = ( is_object( $db ) && isset( $db->prefix ) && is_string( $db->prefix ) )
			? $db->prefix
			: 'wp_';
	}

	if ( strlen( $prefix . 'sp_price_observations' ) > 64 || ! preg_match( '/^[A-Za-z0-9_]+$/D', $prefix ) ) {
		throw new InvalidArgumentException( 'Invalid database table prefix.' );
	}

	return array(
		'runs'         => $prefix . 'sp_price_runs',
		'observations' => $prefix . 'sp_price_observations',
		'proposals'    => $prefix . 'sp_price_proposals',
		'history'      => $prefix . 'sp_price_history',
	);
}

/**
 * Resolve the MySQL/MariaDB charset and collation clause (`utf8mb4` with Persian support).
 *
 * @param object|null $db                       Optional `$wpdb`-compatible database object.
 * @param string|null $charset_collate_override Optional explicit charset/collate clause.
 * @return string SQL charset/collate clause.
 */
function sp_price_schema_charset_collate( ?object $db = null, ?string $charset_collate_override = null ): string {
	if ( null !== $charset_collate_override && '' !== trim( $charset_collate_override ) ) {
		if ( ! preg_match( '/^DEFAULT CHARACTER SET utf8mb4(?: COLLATE utf8mb4_[a-z0-9_]+)?$/iD', trim( $charset_collate_override ) ) ) {
			throw new InvalidArgumentException( 'Invalid utf8mb4 clause.' );
		}
		return trim( $charset_collate_override );
	}
	if ( null === $db && isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) ) {
		$db = $GLOBALS['wpdb'];
	}
	if ( is_object( $db ) && method_exists( $db, 'get_charset_collate' ) ) {
		$clause = trim( (string) $db->get_charset_collate() );
		if ( preg_match( '/^DEFAULT CHARACTER SET utf8mb4(?: COLLATE utf8mb4_[a-z0-9_]+)?$/iD', $clause ) ) {
			return $clause;
		}
	}
	return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
}

/**
 * Compute a deterministic 64-character SHA-256 hex hash for a variant compatibility key.
 *
 * @param string $compatibility_key Canonical variant compatibility key.
 * @return string Lowercase 64-char SHA-256 hex digest.
 */
function sp_price_compatibility_hash( string $compatibility_key ): string {
	$normalized = trim( $compatibility_key );
	return hash( 'sha256', $normalized );
}

/**
 * Compute a deterministic 64-character SHA-256 hex uniqueness hash for an individual observation within a run.
 *
 * @param int    $run_id          Collection run ID.
 * @param string $source          Canonical supermarket source slug.
 * @param string $product_id      Store or vendor-scoped product identifier.
 * @param string $ingredient_key  Canonical Soodpaz ingredient key.
 * @param array $facts Flat normalized business fields including availability, regular price, quantity, unit, brand, variant and city. Exclude ingestion metadata.
 * @param string $observed_at_utc Canonical UTC datetime (`Y-m-d H:i:s`).
 * @return string Lowercase 64-char SHA-256 hex digest.
 */
function sp_price_observation_hash(
	int $run_id,
	string $source,
	string $product_id,
	string $ingredient_key,
	string $observed_at_utc,
	array $facts
): string {
	if ( ! isset( $facts['available'] ) || ! is_bool( $facts['available'] ) ||
		( $facts['available'] && ! array_key_exists( 'package_price', $facts ) ) ) {
		throw new InvalidArgumentException( 'Observation requires normalized stock and price facts.' );
	}
	ksort( $facts, SORT_STRING );
	$payload = json_encode(
		array(
			$run_id,
			strtolower( trim( $source ) ),
			trim( $product_id ),
			trim( $ingredient_key ),
			trim( $observed_at_utc ),
			$facts,
		),
		JSON_THROW_ON_ERROR
	);
	return hash( 'sha256', $payload );
}

/**
 * Compute a deterministic 64-character SHA-256 hex uniqueness hash for a staged price proposal within a run.
 *
 * @param int    $run_id            Collection run ID.
 * @param string $proposal_scope    `'reference'` or `'brand'`.
 * @param string $ingredient_key    Canonical Soodpaz ingredient key.
 * @param string $compatibility_key Variant compatibility key.
 * @param string $brand_id          Canonical brand ID (`''` for `'reference'` scope).
 * @param string $geographic_scope  Canonical geographic scope (e.g. `'tehran'` or `'unspecified'`).
 * @return string Lowercase 64-char SHA-256 hex digest.
 */
function sp_price_proposal_hash(
	int $run_id,
	string $proposal_scope,
	string $ingredient_key,
	string $compatibility_key,
	string $brand_id,
	string $geographic_scope
): string {
	$payload = json_encode(
		array(
			$run_id,
			strtolower( trim( $proposal_scope ) ),
			trim( $ingredient_key ),
			trim( $compatibility_key ),
			strtolower( trim( $brand_id ) ),
			strtolower( trim( $geographic_scope ) ),
		),
		JSON_THROW_ON_ERROR
	);
	return hash( 'sha256', $payload );
}

/**
 * Convert an ISO-8601 timestamp string, Unix epoch integer, or `DateTimeInterface` into a canonical UTC
 * MySQL `DATETIME` string (`Y-m-d H:i:s`).
 *
 * Rejects malformed strings, calendar overflows (e.g. Feb 30), booleans, and non-date inputs.
 *
 * @param mixed $timestamp Input timestamp.
 * @return string|null Canonical UTC `Y-m-d H:i:s` string or null if invalid.
 */
function sp_price_to_utc_datetime( $timestamp ): ?string {
	$utc = new DateTimeZone( 'UTC' );

	if ( $timestamp instanceof DateTimeInterface ) {
		$dt = DateTimeImmutable::createFromInterface( $timestamp )->setTimezone( $utc );
		return $dt->format( 'Y-m-d H:i:s' );
	}

	if ( is_int( $timestamp ) ) {
		if ( $timestamp <= 0 ) {
			return null;
		}
		return gmdate( 'Y-m-d H:i:s', $timestamp );
	}

	if ( ! is_string( $timestamp ) ) {
		return null;
	}

	$trimmed = trim( $timestamp );
	if ( '' === $trimmed ) {
		return null;
	}

	if ( function_exists( 'sp_agg_parse_timestamp' ) ) {
		$parsed = sp_agg_parse_timestamp( $trimmed );
		if ( null === $parsed ) {
			return null;
		}
		return gmdate( 'Y-m-d H:i:s', $parsed['ts'] );
	}

	$pattern = '/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?(Z|([+-])(\d{2}):?(\d{2}))?)?$/';
	if ( ! preg_match( $pattern, $trimmed, $m ) ) {
		return null;
	}
	if ( (int) $m[1] < 1970 || (int) $m[1] > 2100 || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
		return null;
	}
	$hour = isset( $m[4] ) && '' !== $m[4] ? (int) $m[4] : 0;
	$min  = isset( $m[5] ) && '' !== $m[5] ? (int) $m[5] : 0;
	$sec  = isset( $m[6] ) && '' !== $m[6] ? (int) $m[6] : 0;
	if ( $hour > 23 || $min > 59 || $sec > 59 ) {
		return null;
	}

	if ( isset( $m[9] ) && ( (int) $m[9] > 14 || (int) $m[10] > 59 || ( 14 === (int) $m[9] && (int) $m[10] > 0 ) ) ) {
		return null;
	}
	try {
		$dt = new DateTimeImmutable( $trimmed, $utc );
	} catch ( Exception $e ) {
		return null;
	}

	$errors = DateTimeImmutable::getLastErrors();
	if ( is_array( $errors ) && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 ) ) {
		return null;
	}

	return $dt->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
}

/**
 * Format a numeric financial or quantity value as an exact fixed-scale `DECIMAL` SQL literal string.
 *
 * Rejects booleans, `NaN`, `INF`, non-numeric strings, and negative numbers (unless `$allow_negative` is true).
 *
 * @param mixed $value          Candidate numeric value.
 * @param int   $scale          Decimal places (0..8).
 * @param bool  $allow_negative Whether negative decimals (e.g. negative `change_ratio`) are allowed.
 * @return string|null Fixed-point decimal string (e.g. `'41666.666667'`) or null if invalid.
 */
function sp_price_format_decimal( $value, int $scale = 6, bool $allow_negative = false ): ?string {
	if ( $scale < 0 || $scale > 8 ) {
		throw new InvalidArgumentException( 'Decimal scale must be between 0 and 8.' );
	}
	if ( is_float( $value ) ) {
		return is_finite( $value ) && ( $allow_negative || $value >= 0 )
			? number_format( $value, $scale, '.', '' ) : null;
	}
	if ( ! is_string( $value ) && ! is_int( $value ) ) {
		return null;
	}
	// Keep decimal strings exact even beyond IEEE-754 precision.
	if ( ! preg_match( '/^([+-]?)([0-9]+)(?:\.([0-9]+))?$/D', trim( (string) $value ), $m )
		|| ( '-' === $m[1] && ! $allow_negative ) ) {
		return null;
	}
	$fraction = str_pad( $m[3] ?? '', $scale + 1, '0' );
	$digits   = '0' . $m[2] . substr( $fraction, 0, $scale );
	if ( $fraction[ $scale ] >= '5' ) {
		for ( $i = strlen( $digits ) - 1; $i >= 0; --$i ) {
			if ( '9' !== $digits[ $i ] ) {
				$digits[ $i ] = (string) ( (int) $digits[ $i ] + 1 );
				break;
			}
			$digits[ $i ] = '0';
		}
	}
	$digits = ltrim( $digits, '0' );
	$sign   = '-' === $m[1] && '' !== $digits ? '-' : '';
	$digits = str_pad( $digits, $scale + 1, '0', STR_PAD_LEFT );
	return $sign . ( $scale ? substr( $digits, 0, -$scale ) . '.' . substr( $digits, -$scale ) : $digits );
}

/**
 * Strip internal store, reviewer, hash, and audit metadata from a schema row before any customer-facing projection.
 *
 * Uses an explicit allowlist of safe public fields so internal `audit_json`, `product_url`, `source`,
 * `product_id`, `reviewed_by`, `approved_by`, and internal hashes are not exposed to end users.
 *
 * @param array<string,mixed> $row Raw database or proposal/history associative array.
 * @return array<string,mixed> Sanitized public-safe record.
 */
function sp_price_public_projection( array $row ): array {
	$public_allowlist = array(
		'price_scope',
		'ingredient_key',
		'brand_id',
		'brand_name',
		'variant_id',
		'compatibility_key',
		'variant_name_fa',
		'geographic_scope',
		'unit',
		'approved_price',
		'confidence',
		'effective_from_utc',
	);

	$clean = array();
	foreach ( $public_allowlist as $field ) {
		if ( isset( $row[ $field ] ) && is_scalar( $row[ $field ] ) ) {
			$clean[ $field ] = $row[ $field ];
		}
	}
	return $clean;
}

/**
 * Generate `dbDelta()`-compliant `CREATE TABLE` DDL statements for all Phase 7.1 pricing tables.
 *
 * Composite indexes stay within 767 bytes in `utf8mb4` (4 bytes/char) for compatibility
 * across MySQL 5.7/8.0+ and MariaDB 10.3+ shared WordPress environments.
 *
 * @param string|null $prefix_override          Optional table prefix override.
 * @param string|null $charset_collate_override Optional charset/collate override.
 * @param object|null $db                       Optional `$wpdb`-compatible object.
 * @return array{runs:string, observations:string, proposals:string, history:string}
 */
function sp_price_schema_sql(
	?string $prefix_override = null,
	?string $charset_collate_override = null,
	?object $db = null
): array {
	$tables  = sp_price_schema_tables( $db, $prefix_override );
	$charset = sp_price_schema_charset_collate( $db, $charset_collate_override );

	$runs_sql = "CREATE TABLE {$tables['runs']} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		run_uuid char(36) NOT NULL,
		trigger_type varchar(20) NOT NULL DEFAULT 'scheduled',
		status varchar(20) NOT NULL DEFAULT 'running',
		geographic_scope varchar(48) NOT NULL DEFAULT 'unspecified',
		sources_attempted text NULL,
		summary_json longtext NULL,
		started_at_utc datetime NOT NULL,
		finished_at_utc datetime NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY uniq_run_uuid (run_uuid),
		KEY status_started (status,started_at_utc),
		KEY scope_started (geographic_scope,started_at_utc)
	) ENGINE=InnoDB {$charset};";

	$observations_sql = "CREATE TABLE {$tables['observations']} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		run_id bigint(20) unsigned NOT NULL,
		observation_hash char(64) NOT NULL,
		source varchar(48) NOT NULL,
		product_id varchar(120) NOT NULL,
		ingredient_key varchar(64) NOT NULL,
		brand_id varchar(64) NOT NULL DEFAULT '',
		brand_name varchar(120) NOT NULL DEFAULT '',
		variant_id varchar(96) NOT NULL DEFAULT '',
		compatibility_key text NOT NULL,
		compatibility_hash char(64) NOT NULL,
		geographic_scope varchar(48) NOT NULL DEFAULT 'unspecified',
		title varchar(450) NOT NULL DEFAULT '',
		unit varchar(32) NOT NULL DEFAULT '',
		package_price decimal(16,4) NULL,
		package_quantity decimal(16,6) NULL,
		unit_price decimal(18,6) NULL,
		available tinyint(1) unsigned NOT NULL DEFAULT 0,
		regular_price_verified tinyint(1) unsigned NOT NULL DEFAULT 0,
		brand_confidence varchar(16) NOT NULL DEFAULT 'low',
		needs_review tinyint(1) unsigned NOT NULL DEFAULT 1,
		observation_status varchar(32) NOT NULL DEFAULT 'valid',
		reason_code varchar(64) NOT NULL DEFAULT '',
		product_url varchar(512) NULL,
		audit_json longtext NULL,
		observed_at_utc datetime NOT NULL,
		created_at_utc datetime NOT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY uniq_observation_hash (observation_hash),
		KEY run_ing_obs (run_id,ingredient_key),
		KEY ing_compat_obs (ingredient_key,compatibility_hash,observed_at_utc),
		KEY ing_brand_obs (ingredient_key,brand_id,observed_at_utc),
		KEY source_prod_obs (source,product_id,observed_at_utc),
		KEY scope_status_obs (geographic_scope,observation_status,observed_at_utc)
	) ENGINE=InnoDB {$charset};";

	$proposals_sql = "CREATE TABLE {$tables['proposals']} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		run_id bigint(20) unsigned NOT NULL,
		proposal_hash char(64) NOT NULL,
		proposal_scope varchar(16) NOT NULL DEFAULT 'reference',
		ingredient_key varchar(64) NOT NULL,
		brand_id varchar(64) NOT NULL DEFAULT '',
		brand_name varchar(120) NOT NULL DEFAULT '',
		variant_id varchar(96) NOT NULL,
		compatibility_key text NOT NULL,
		compatibility_hash char(64) NOT NULL,
		variant_name_fa varchar(191) NOT NULL DEFAULT '',
		geographic_scope varchar(48) NOT NULL DEFAULT 'unspecified',
		unit varchar(32) NOT NULL,
		proposed_price decimal(16,2) NOT NULL,
		exact_price decimal(18,6) NOT NULL,
		min_price decimal(18,6) NULL,
		max_price decimal(18,6) NULL,
		previous_approved_price decimal(16,2) NULL,
		change_ratio decimal(10,6) NULL,
		sample_count int(10) unsigned NOT NULL DEFAULT 0,
		source_count smallint(5) unsigned NOT NULL DEFAULT 0,
		recommended_rank tinyint(3) unsigned NULL,
		confidence varchar(16) NOT NULL DEFAULT 'low',
		needs_review tinyint(1) unsigned NOT NULL DEFAULT 1,
		approval_status varchar(20) NOT NULL DEFAULT 'pending',
		approved_price decimal(16,2) NULL,
		reviewed_by bigint(20) unsigned NULL,
		reviewed_at_utc datetime NULL,
		oldest_observed_at_utc datetime NULL,
		latest_observed_at_utc datetime NULL,
		created_at_utc datetime NOT NULL,
		attributes_json text NULL,
		review_reasons_json text NULL,
		audit_json longtext NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY uniq_proposal_hash (proposal_hash),
		KEY run_status_prop (run_id,approval_status),
		KEY status_ing_prop (approval_status,ingredient_key,compatibility_hash),
		KEY ing_brand_prop (ingredient_key,brand_id,approval_status),
		KEY scope_created_prop (geographic_scope,approval_status,created_at_utc)
	) ENGINE=InnoDB {$charset};";

	$history_sql = "CREATE TABLE {$tables['history']} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		proposal_id bigint(20) unsigned NULL,
		run_id bigint(20) unsigned NULL,
		price_scope varchar(16) NOT NULL DEFAULT 'reference',
		ingredient_key varchar(64) NOT NULL,
		brand_id varchar(64) NOT NULL DEFAULT '',
		brand_name varchar(120) NOT NULL DEFAULT '',
		variant_id varchar(96) NOT NULL,
		compatibility_key text NOT NULL,
		compatibility_hash char(64) NOT NULL,
		variant_name_fa varchar(191) NOT NULL DEFAULT '',
		geographic_scope varchar(48) NOT NULL DEFAULT 'unspecified',
		unit varchar(32) NOT NULL,
		approved_price decimal(16,2) NOT NULL,
		approval_source varchar(32) NOT NULL DEFAULT 'proposal_approved',
		confidence varchar(16) NOT NULL DEFAULT 'medium',
		sample_count int(10) unsigned NOT NULL DEFAULT 0,
		source_count smallint(5) unsigned NOT NULL DEFAULT 0,
		is_current tinyint(1) unsigned NOT NULL DEFAULT 1,
		approved_by bigint(20) unsigned NOT NULL DEFAULT 0,
		observed_at_utc datetime NULL,
		effective_from_utc datetime NOT NULL,
		superseded_at_utc datetime NULL,
		audit_json longtext NULL,
		PRIMARY KEY  (id),
		KEY current_ing_compat (is_current,price_scope,ingredient_key,compatibility_hash),
		KEY current_ing_brand (is_current,ingredient_key,brand_id,geographic_scope),
		KEY ing_compat_hist (ingredient_key,compatibility_hash,effective_from_utc),
		KEY ing_brand_hist (ingredient_key,brand_id,effective_from_utc),
		KEY scope_effective (geographic_scope,effective_from_utc)
	) ENGINE=InnoDB {$charset};";

	return array(
		'runs'         => $runs_sql,
		'observations' => $observations_sql,
		'proposals'    => $proposals_sql,
		'history'      => $history_sql,
	);
}

/**
 * Check whether all 4 Phase 7.1 pricing tables exist in the active database.
 *
 * @param object|null $db              Optional `$wpdb`-compatible database instance.
 * @param string|null $prefix_override Optional table prefix override.
 * @return array{all_exist:bool, existing:array<string,bool>, tables:array<string,string>}
 */
function sp_price_schema_verify_tables( ?object $db = null, ?string $prefix_override = null ): array {
	if ( null === $db && isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) ) {
		$db = $GLOBALS['wpdb'];
	}
	$tables   = sp_price_schema_tables( $db, $prefix_override );
	$expected = sp_price_schema_sql( $prefix_override, null, $db );
	$existing = array();
	$all_ok   = true;

	foreach ( $tables as $logical => $table_name ) {
		$found = false;
		if ( is_object( $db ) && method_exists( $db, 'get_var' ) && method_exists( $db, 'prepare' ) ) {
			$like  = method_exists( $db, 'esc_like' ) ? $db->esc_like( $table_name ) : addcslashes( $table_name, '_%\\' );
			$res   = $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $like ) );
			if ( $res === $table_name ) {
				// dbDelta can partially succeed. Never certify a missing column or index.
				$actual = strtolower( str_replace( '`', '', (string) $db->get_var( "SHOW CREATE TABLE `{$table_name}`", 1 ) ) );
				$actual = preg_replace( '/\s+/', ' ', str_replace( ', ', ',', $actual ) );
				$found  = str_contains( $actual, 'engine=innodb' ) && str_contains( $actual, 'utf8mb4' );
				foreach ( explode( "\n", $expected[ $logical ] ) as $line ) {
					$line = strtolower( trim( $line, " \t," ) );
					if ( preg_match( '/^(primary key|(?:unique )?key \w+)\s+(\([^)]+\))/', $line, $m ) ) {
						$found = $found && str_contains( $actual, $m[1] . ' ' . $m[2] );
					} elseif ( preg_match( '/^(\w+) (decimal\(\d+,\d+\)|varchar\(\d+\)|char\(\d+\)|[a-z]+)/', $line, $m ) && 'create' !== $m[1] ) {
						$found = $found && str_contains( $actual, $m[1] . ' ' . $m[2] );
					}
				}
			}
		}
		$existing[ $logical ] = $found;
		if ( ! $found ) {
			$all_ok = false;
		}
	}

	return array(
		'all_exist' => $all_ok,
		'existing'  => $existing,
		'tables'    => $tables,
	);
}

/**
 * Execute an explicit, idempotent, non-destructive schema installation or migration.
 *
 * Not hooked automatically in Phase 7.1. Does not delete tables, drop columns, overwrite
 * user-defined personal prices (`sp_calc_store`), or modify legacy `sp_prices` options.
 *
 * Supported `$args`:
 * - `db` (object|null): Custom `$wpdb`-compatible instance (defaults to global `$wpdb`).
 * - `prefix` (string|null): Optional table prefix override.
 * - `charset_collate` (string|null): Optional charset/collate override.
 * - `dbdelta` (callable|null): Optional `dbDelta` runner injection for dry/mocked testing.
 * - `force` (bool): Re-run `dbDelta()` even when stored schema version matches `SP_PRICE_SCHEMA_VERSION`.
 * - `dry_run` (bool): Return generated SQL and current status without executing `dbDelta()` or updating options.
 *
 * @param array<string,mixed> $args Migration arguments.
 * @return array{
 *     status: string,
 *     from_version: string,
 *     target_version: string,
 *     tables: array<string,string>,
 *     verified: array<string,bool>,
 *     executed_count: int,
 *     sql: array<string,string>
 * }
 */
function sp_price_schema_migrate( array $args = array() ): array {
	$db      = isset( $args['db'] ) && is_object( $args['db'] )
		? $args['db']
		: ( isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null );
	$prefix  = isset( $args['prefix'] ) && is_string( $args['prefix'] ) ? $args['prefix'] : null;
	$charset = isset( $args['charset_collate'] ) && is_string( $args['charset_collate'] ) ? $args['charset_collate'] : null;
	$force   = ! empty( $args['force'] );
	$dry_run = ! empty( $args['dry_run'] );

	// A sandbox prefix must never mark the live site's migration complete.
	$site_scope = null === $prefix || $prefix === ( $db->prefix ?? null );
	$current_version = $site_scope && function_exists( 'get_option' )
		? (string) get_option( SP_PRICE_SCHEMA_OPTION, '' )
		: '';

	$sql_map = sp_price_schema_sql( $prefix, $charset, $db );
	$check   = sp_price_schema_verify_tables( $db, $prefix );

	if ( $dry_run ) {
		return array(
			'status'         => 'dry_run',
			'from_version'   => $current_version,
			'target_version' => SP_PRICE_SCHEMA_VERSION,
			'tables'         => $check['tables'],
			'verified'       => $check['existing'],
			'executed_count' => 0,
			'sql'            => $sql_map,
		);
	}

	if ( '' !== $current_version && version_compare( $current_version, SP_PRICE_SCHEMA_VERSION, '>' ) ) {
		throw new RuntimeException( 'Refusing to downgrade the price schema.' );
	}
	if ( ! $force && SP_PRICE_SCHEMA_VERSION === $current_version && $check['all_exist'] ) {
		return array(
			'status'         => 'up_to_date',
			'from_version'   => $current_version,
			'target_version' => SP_PRICE_SCHEMA_VERSION,
			'tables'         => $check['tables'],
			'verified'       => $check['existing'],
			'executed_count' => 0,
			'sql'            => $sql_map,
		);
	}

	$runner = null;
	if ( isset( $args['dbdelta'] ) && is_callable( $args['dbdelta'] ) ) {
		$runner = $args['dbdelta'];
	} else {
		if ( ! function_exists( 'dbDelta' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		if ( function_exists( 'dbDelta' ) ) {
			$runner = 'dbDelta';
		}
	}

	if ( null === $runner ) {
		return array(
			'status'         => 'missing_dbdelta_runner',
			'from_version'   => $current_version,
			'target_version' => SP_PRICE_SCHEMA_VERSION,
			'tables'         => $check['tables'],
			'verified'       => $check['existing'],
			'executed_count' => 0,
			'sql'            => $sql_map,
		);
	}

	$executed_count = 0;
	foreach ( $sql_map as $ddl ) {
		if ( false === call_user_func( $runner, $ddl ) || ! empty( $db->last_error ) ) {
			throw new RuntimeException( 'Price schema DDL failed.' );
		}
		$executed_count++;
	}

	$post_check = sp_price_schema_verify_tables( $db, $prefix );
	if ( $post_check['all_exist'] ) {
		if ( $site_scope && SP_PRICE_SCHEMA_VERSION !== $current_version ) {
			if ( ! function_exists( 'update_option' ) || ! function_exists( 'get_option' ) ) {
				throw new RuntimeException( 'Missing schema version store.' );
			}
			update_option( SP_PRICE_SCHEMA_OPTION, SP_PRICE_SCHEMA_VERSION, false );
			if ( SP_PRICE_SCHEMA_VERSION !== get_option( SP_PRICE_SCHEMA_OPTION ) ) {
				throw new RuntimeException( 'Could not save schema version.' );
			}
		}
		$status = '' === $current_version ? 'installed' : 'migrated';
	} else {
		$status = 'incomplete_verification';
	}

	return array(
		'status'         => $status,
		'from_version'   => $current_version,
		'target_version' => SP_PRICE_SCHEMA_VERSION,
		'tables'         => $post_check['tables'],
		'verified'       => $post_check['existing'],
		'executed_count' => $executed_count,
		'sql'            => $sql_map,
	);
}
