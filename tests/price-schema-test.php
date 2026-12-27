<?php
/**
 * Focused test suite for Phase 7.1 — Variant-Aware Retail Price Database Schema.
 *
 * Offline SQL generation, precision, hashing & migration state-machine tests:
 *   php tests/price-schema-test.php
 *
 * Optional live database integration tests (only on a disposable localhost WP-CLI database
 * when `SP_RUN_LIVE_SCHEMA_DB_TESTS=1` is explicitly exported):
 *   SP_RUN_LIVE_SCHEMA_DB_TESTS=1 wp eval-file tests/price-schema-test.php
 */

declare( strict_types=1 );

$sp_is_live_wp_cli = defined( 'WP_CLI' ) && WP_CLI && function_exists( 'wp_get_environment_type' );

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

$sp_registered_hooks = array();

if ( ! $sp_is_live_wp_cli ) {
	$GLOBALS['sp_mock_options'] = array();

	if ( ! function_exists( 'add_action' ) ) {
		function add_action( string $hook, ...$args ): void {
			global $sp_registered_hooks;
			$sp_registered_hooks[] = $hook;
		}
	}
	if ( ! function_exists( 'add_filter' ) ) {
		function add_filter( string $hook, ...$args ): void {
			global $sp_registered_hooks;
			$sp_registered_hooks[] = $hook;
		}
	}
	if ( ! function_exists( 'get_option' ) ) {
		function get_option( string $key, $default = false ) {
			return array_key_exists( $key, $GLOBALS['sp_mock_options'] )
				? $GLOBALS['sp_mock_options'][ $key ]
				: $default;
		}
	}
	if ( ! function_exists( 'update_option' ) ) {
		function update_option( string $key, $value, $autoload = null ): bool {
			$GLOBALS['sp_mock_options'][ $key ] = $value;
			return true;
		}
	}
	if ( ! function_exists( 'delete_option' ) ) {
		function delete_option( string $key ): bool {
			unset( $GLOBALS['sp_mock_options'][ $key ] );
			return true;
		}
	}
}

require_once __DIR__ . '/../theme/inc/price-schema.php';

/**
 * Lightweight mock `$wpdb` object for offline migration & table-verification unit tests.
 */
final class SP_Mock_Schema_WPDB {

	public string $prefix;
	public string $charset_collate;

	/** @var array<string,string> */
	public array $created_tables = array();

	/** @var array<int,string> */
	public array $queries = array();

	public function __construct(
		string $prefix = 'wp_',
		string $charset_collate = 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci'
	) {
		$this->prefix          = $prefix;
		$this->charset_collate = $charset_collate;
	}

	public function get_charset_collate(): string {
		return $this->charset_collate;
	}

	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}

	public function prepare( string $query, ...$args ): string {
		$escaped = array_map(
			static function ( $v ): string {
				return "'" . addslashes( (string) $v ) . "'";
			},
			$args
		);
		return vsprintf( $query, $escaped );
	}

	public function get_var( string $query, int $column = 0 ): ?string {
		if ( 1 === $column && preg_match( '/SHOW CREATE TABLE `(\w+)`/', $query, $m ) ) {
			return $this->created_tables[ $m[1] ] ?? null;
		}
		$this->queries[] = $query;
		if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/i", $query, $m ) ) {
			$target = stripslashes( stripslashes( $m[1] ) );
			return isset( $this->created_tables[ $target ] ) ? $target : null;
		}
		return null;
	}
}

$sp_schema_unit_passed = 0;
$sp_schema_db_passed   = 0;

/**
 * Assert strict equality.
 *
 * @param mixed  $actual   Actual value.
 * @param mixed  $expected Expected value.
 * @param string $label    Assertion message.
 */
function sp_schema_assert_same( $actual, $expected, string $label ): void {
	if ( $actual === $expected ) {
		return;
	}
	throw new RuntimeException(
		sprintf(
			'Assertion failed [%s]: expected %s, got %s',
			$label,
			var_export( $expected, true ),
			var_export( $actual, true )
		)
	);
}

/**
 * Assert boolean truth.
 *
 * @param bool   $condition Condition under test.
 * @param string $label     Assertion message.
 */
function sp_schema_assert_true( bool $condition, string $label ): void {
	if ( ! $condition ) {
		throw new RuntimeException( sprintf( 'Assertion failed [%s]', $label ) );
	}
}

/**
 * Execute an offline SQL generation / contract unit test scenario.
 *
 * @param string   $name Scenario title.
 * @param callable $fn   Test closure.
 */
function sp_schema_unit_test( string $name, callable $fn ): void {
	global $sp_schema_unit_passed;
	$fn();
	$sp_schema_unit_passed++;
	echo "PASS [SQL-UNIT {$sp_schema_unit_passed}] {$name}\n";
}

/* ==========================================================================
 * PART 1 — OFFLINE SQL GENERATION, PRECISION & MIGRATION LOGIC TESTS
 * ========================================================================== */

// 1. Zero automatic hooks registered upon loading price-schema.php
sp_schema_unit_test( '01. Loading price-schema.php registers no automatic WordPress hooks', function () use ( $sp_is_live_wp_cli ): void {
	if ( ! $sp_is_live_wp_cli ) {
		global $sp_registered_hooks;
		sp_schema_assert_same( $sp_registered_hooks, array(), 'no automatic hooks registered' );
	}
	sp_schema_assert_same( SP_PRICE_SCHEMA_VERSION, '1.0.0', 'schema version constant defined' );
} );

// 2. Dynamic table prefix support (standard, custom, and multisite prefixes) + injection guard
sp_schema_unit_test( '02. Dynamic table prefixes respected and unsafe prefixes rejected', function (): void {
	$default_tables = sp_price_schema_tables( new SP_Mock_Schema_WPDB( 'wp_' ) );
	sp_schema_assert_same(
		$default_tables,
		array(
			'runs'         => 'wp_sp_price_runs',
			'observations' => 'wp_sp_price_observations',
			'proposals'    => 'wp_sp_price_proposals',
			'history'      => 'wp_sp_price_history',
		),
		'default wp_ prefix'
	);

	$multisite_tables = sp_price_schema_tables( new SP_Mock_Schema_WPDB( 'spprod_4_' ) );
	sp_schema_assert_same( $multisite_tables['observations'], 'spprod_4_sp_price_observations', 'multisite prefix' );

	$rejected = false;
	try {
		sp_price_schema_tables( null, 'bad-prefix; DROP ' );
	} catch ( InvalidArgumentException $e ) {
		$rejected = true;
	}
	sp_schema_assert_true( $rejected, 'malformed table prefix rejected' );
} );

// 3. Exactly 4 normalized tables generated without redundant bloat
sp_schema_unit_test( '03. Schema generates 4 normalized tables covering runs, observations, proposals, and history', function (): void {
	$sql = sp_price_schema_sql( 'wp_' );
	sp_schema_assert_same( array_keys( $sql ), array( 'runs', 'observations', 'proposals', 'history' ), 'exact 4 normalized tables' );
	foreach ( $sql as $key => $ddl ) {
		sp_schema_assert_true( 0 === strpos( $ddl, 'CREATE TABLE wp_sp_price_' ), "{$key} CREATE TABLE header" );
	}
} );

// 4. utf8mb4 and Persian collation propagation
sp_schema_unit_test( '04. utf8mb4 and Persian collation clauses propagated to all tables', function (): void {
	$mock_db = new SP_Mock_Schema_WPDB( 'wp_', 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci' );
	$sql     = sp_price_schema_sql( null, null, $mock_db );
	foreach ( $sql as $key => $ddl ) {
		sp_schema_assert_true(
			false !== strpos( $ddl, 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci;' ),
			"{$key} includes utf8mb4_persian_ci"
		);
	}
} );

// 5. Financial & quantity columns use DECIMAL and avoid FLOAT/DOUBLE/REAL
sp_schema_unit_test( '05. All monetary, quantity, and ratio columns use DECIMAL without FLOAT/DOUBLE types', function (): void {
	$sql = sp_price_schema_sql( 'wp_' );
	foreach ( $sql as $key => $ddl ) {
		sp_schema_assert_true( ! preg_match( '/\b(?:float|double|real)\b/i', $ddl ), "{$key} contains no FLOAT/DOUBLE columns" );
		sp_schema_assert_true( ! preg_match( '/\bdecimal\s*\([^)]+\)\s+unsigned\b/i', $ddl ), "{$key} avoids MySQL 8 deprecated DECIMAL UNSIGNED" );
	}

	sp_schema_assert_true( false !== strpos( $sql['observations'], 'package_price decimal(16,4)' ), 'observations.package_price decimal(16,4)' );
	sp_schema_assert_true( false !== strpos( $sql['observations'], 'package_quantity decimal(16,6)' ), 'observations.package_quantity decimal(16,6)' );
	sp_schema_assert_true( false !== strpos( $sql['observations'], 'unit_price decimal(18,6)' ), 'observations.unit_price decimal(18,6)' );
	sp_schema_assert_true( false !== strpos( $sql['proposals'], 'proposed_price decimal(16,2) NOT NULL' ), 'proposals.proposed_price decimal(16,2)' );
	sp_schema_assert_true( false !== strpos( $sql['proposals'], 'exact_price decimal(18,6) NOT NULL' ), 'proposals.exact_price decimal(18,6)' );
	sp_schema_assert_true( false !== strpos( $sql['history'], 'approved_price decimal(16,2) NOT NULL' ), 'history.approved_price decimal(16,2)' );
} );

// 6. WordPress dbDelta() formatting compliance
sp_schema_unit_test( '06. DDL obeys WordPress dbDelta() formatting conventions', function (): void {
	$sql = sp_price_schema_sql( 'wp_' );
	foreach ( $sql as $key => $ddl ) {
		sp_schema_assert_true( false !== strpos( $ddl, 'PRIMARY KEY  (id)' ), "{$key} has two-space PRIMARY KEY  (id)" );
		sp_schema_assert_true( ! preg_match( '/\bINDEX\b/i', $ddl ), "{$key} uses KEY instead of INDEX" );
	}
} );

// 7. Non-destructive DDL verification
sp_schema_unit_test( '07. Schema SQL contains no destructive commands', function (): void {
	$combined = implode( "\n", sp_price_schema_sql( 'wp_' ) );
	foreach ( array( 'DROP ', 'TRUNCATE ', 'DELETE ', 'REPLACE ' ) as $forbidden ) {
		sp_schema_assert_true( false === stripos( $combined, $forbidden ), "no {$forbidden} in DDL" );
	}
} );

// 8. Required indexes for ingredient, brand, variant compatibility hash, location, status, and UTC timestamps
sp_schema_unit_test( '08. Composite indexes exist for ingredient, brand, variant, location, status, and timestamps', function (): void {
	$sql = sp_price_schema_sql( 'wp_' );

	sp_schema_assert_true( false !== strpos( $sql['runs'], 'KEY status_started (status,started_at_utc)' ), 'runs status+timestamp index' );
	sp_schema_assert_true( false !== strpos( $sql['runs'], 'KEY scope_started (geographic_scope,started_at_utc)' ), 'runs location+timestamp index' );

	sp_schema_assert_true( false !== strpos( $sql['observations'], 'KEY ing_compat_obs (ingredient_key,compatibility_hash,observed_at_utc)' ), 'obs ingredient+variant+timestamp index' );
	sp_schema_assert_true( false !== strpos( $sql['observations'], 'KEY ing_brand_obs (ingredient_key,brand_id,observed_at_utc)' ), 'obs ingredient+brand+timestamp index' );
	sp_schema_assert_true( false !== strpos( $sql['observations'], 'KEY source_prod_obs (source,product_id,observed_at_utc)' ), 'obs store+product+timestamp index' );
	sp_schema_assert_true( false !== strpos( $sql['observations'], 'KEY scope_status_obs (geographic_scope,observation_status,observed_at_utc)' ), 'obs location+status+timestamp index' );

	sp_schema_assert_true( false !== strpos( $sql['proposals'], 'KEY status_ing_prop (approval_status,ingredient_key,compatibility_hash)' ), 'proposals status+ingredient+variant index' );
	sp_schema_assert_true( false !== strpos( $sql['proposals'], 'KEY ing_brand_prop (ingredient_key,brand_id,approval_status)' ), 'proposals ingredient+brand+status index' );
	sp_schema_assert_true( false !== strpos( $sql['proposals'], 'KEY scope_created_prop (geographic_scope,approval_status,created_at_utc)' ), 'proposals location+status+timestamp index' );

	sp_schema_assert_true( false !== strpos( $sql['history'], 'KEY current_ing_compat (is_current,price_scope,ingredient_key,compatibility_hash)' ), 'history active variant lookup index' );
	sp_schema_assert_true( false !== strpos( $sql['history'], 'KEY current_ing_brand (is_current,ingredient_key,brand_id,geographic_scope)' ), 'history active brand+location lookup index' );
} );

// 9. Every index fits within the conservative 767-byte utf8mb4 MySQL/MariaDB shared-host limit
sp_schema_unit_test( '09. Every index across all 4 tables stays <= 767 bytes under 4-byte utf8mb4 encoding', function (): void {
	$sql = sp_price_schema_sql( 'wp_' );

	foreach ( $sql as $table_key => $ddl ) {
		$col_bytes = array();
		foreach ( explode( "\n", $ddl ) as $line ) {
			$trim = trim( rtrim( trim( $line ), ',' ) );
			if ( preg_match( '/^([a-z0-9_]+)\s+([a-z]+)(?:\((\d+)(?:,\d+)?\))?/i', $trim, $cm ) ) {
				$col  = $cm[1];
				$type = strtolower( $cm[2] );
				$len  = isset( $cm[3] ) ? (int) $cm[3] : 0;
				if ( in_array( $col, array( 'primary', 'unique', 'key' ), true ) ) {
					continue;
				}
				if ( 'varchar' === $type ) {
					$col_bytes[ $col ] = ( $len * 4 ) + 2;
				} elseif ( 'char' === $type ) {
					$col_bytes[ $col ] = $len * 4;
				} elseif ( 'bigint' === $type || 'datetime' === $type ) {
					$col_bytes[ $col ] = 8;
				} elseif ( 'int' === $type ) {
					$col_bytes[ $col ] = 4;
				} elseif ( 'smallint' === $type ) {
					$col_bytes[ $col ] = 2;
				} elseif ( 'tinyint' === $type ) {
					$col_bytes[ $col ] = 1;
				}
			}
		}

		if ( preg_match_all( '/^\s*(?:UNIQUE\s+KEY|KEY)\s+([a-z0-9_]+)\s*\(([^)]+)\)/im', $ddl, $km, PREG_SET_ORDER ) ) {
			foreach ( $km as $idx_match ) {
				$idx_name = $idx_match[1];
				$cols     = array_map( 'trim', explode( ',', $idx_match[2] ) );
				$bytes    = 0;
				foreach ( $cols as $c ) {
					sp_schema_assert_true( isset( $col_bytes[ $c ] ), "{$table_key}.{$c} byte width known" );
					$bytes += $col_bytes[ $c ];
				}
				sp_schema_assert_true(
					$bytes <= 767,
					"{$table_key}.{$idx_name} is {$bytes} bytes (must be <= 767 bytes)"
				);
			}
		}
	}
} );

// 10. Long compatibility_key (> 400 UTF-8 characters) hashes deterministically to 64-char SHA-256
sp_schema_unit_test( '10. Long compatibility keys produce stable 64-char SHA-256 hashes without collision', function (): void {
	$long_key_a = 'chocolate_dark_compound_baking|type:dark|formulation:compound|cocoa:70|app:baking|' . str_repeat( 'attr:segment_', 30 ) . 'a';
	$long_key_b = 'chocolate_dark_compound_baking|type:dark|formulation:compound|cocoa:85|app:baking|' . str_repeat( 'attr:segment_', 30 ) . 'b';

	$hash_a1 = sp_price_compatibility_hash( $long_key_a );
	$hash_a2 = sp_price_compatibility_hash( '  ' . $long_key_a . '  ' );
	$hash_b  = sp_price_compatibility_hash( $long_key_b );

	sp_schema_assert_same( strlen( $hash_a1 ), 64, '64-char SHA-256 hex length' );
	sp_schema_assert_same( $hash_a1, $hash_a2, 'deterministic across whitespace trim' );
	sp_schema_assert_true( $hash_a1 !== $hash_b, 'distinct compatibility keys yield distinct hashes' );
} );

// 11. Duplicate observation prevention via observation_hash & UNIQUE KEY uniq_observation_hash
sp_schema_unit_test( '11. Observation uniqueness hash prevents duplicates while distinguishing stores, timestamps, and future supermarkets', function (): void {
	$sql = sp_price_schema_sql( 'wp_' );
	sp_schema_assert_true( false !== strpos( $sql['observations'], 'UNIQUE KEY uniq_observation_hash (observation_hash)' ), 'unique observation hash constraint' );

	$h1   = sp_price_observation_hash( 42, 'digikala_fresh', '12345', 'butter', '2026-12-17 06:30:00', array( 'available' => true, 'package_price' => '500000.0000' ) );
	$h1_d = sp_price_observation_hash( 42, 'DIGIKALA_FRESH', '12345', 'butter', '2026-12-17 06:30:00', array( 'available' => true, 'package_price' => '500000.0000' ) );
	$h2   = sp_price_observation_hash( 42, 'shahrvand_online', '12345', 'butter', '2026-12-17 06:30:00', array( 'available' => true, 'package_price' => '500000.0000' ) );
	$h3   = sp_price_observation_hash( 42, 'snapp_market', 'v3eezkj:12345', 'butter', '2026-12-17 06:30:00', array( 'available' => true, 'package_price' => '500000.0000' ) );
	$h4   = sp_price_observation_hash( 42, 'digikala_fresh', '12345', 'butter', '2026-12-17 08:00:00', array( 'available' => true, 'package_price' => '500000.0000' ) );

	sp_schema_assert_same( $h1, $h1_d, 'identical observation produces identical hash' );
	sp_schema_assert_true( $h1 !== $h2, 'different supermarket produces distinct hash' );
	sp_schema_assert_true( $h1 !== $h3, 'vendor-scoped product ID produces distinct hash' );
	sp_schema_assert_true( $h1 !== $h4, 'different UTC observation timestamp produces distinct hash' );
} );

// 12. Proposal uniqueness hash separates general reference proposals from per-brand proposals and geographic scopes
sp_schema_unit_test( '12. Proposal uniqueness hash separates reference vs per-brand proposals and geographic scopes', function (): void {
	$compat = 'butter_animal|origin:animal|salt:unknown|fat_red:unknown';
	$ref_h  = sp_price_proposal_hash( 7, 'reference', 'butter', $compat, '', 'tehran' );
	$kal_h  = sp_price_proposal_hash( 7, 'brand', 'butter', $compat, 'kalleh', 'tehran' );
	$peg_h  = sp_price_proposal_hash( 7, 'brand', 'butter', $compat, 'pegah', 'tehran' );
	$isf_h  = sp_price_proposal_hash( 7, 'brand', 'butter', $compat, 'kalleh', 'isfahan' );

	sp_schema_assert_true( count( array_unique( array( $ref_h, $kal_h, $peg_h, $isf_h ) ) ) === 4, 'all 4 proposal scopes/brands/cities unique' );
} );

// 13. Proposals default to pending approval and do not auto-publish
sp_schema_unit_test( '13. Suggested prices default to pending approval status and needs_review=1', function (): void {
	$sql = sp_price_schema_sql( 'wp_' );
	sp_schema_assert_true( false !== strpos( $sql['proposals'], "approval_status varchar(20) NOT NULL DEFAULT 'pending'" ), 'default pending status' );
	sp_schema_assert_true( false !== strpos( $sql['proposals'], 'needs_review tinyint(1) unsigned NOT NULL DEFAULT 1' ), 'default needs_review=1' );
	sp_schema_assert_true( false !== strpos( $sql['proposals'], 'approved_price decimal(16,2) NULL' ), 'approved_price NULL until admin decision' );
} );

// 14. Separation of raw observations, staged proposals, and historical approved prices
sp_schema_unit_test( '14. Historical approved prices table preserves effective_from_utc, superseded_at_utc, and is_current lineage', function (): void {
	$sql = sp_price_schema_sql( 'wp_' );
	sp_schema_assert_true( false !== strpos( $sql['history'], 'is_current tinyint(1) unsigned NOT NULL DEFAULT 1' ), 'history.is_current' );
	sp_schema_assert_true( false !== strpos( $sql['history'], 'effective_from_utc datetime NOT NULL' ), 'history.effective_from_utc' );
	sp_schema_assert_true( false !== strpos( $sql['history'], 'superseded_at_utc datetime NULL' ), 'history.superseded_at_utc' );
	sp_schema_assert_true( false === strpos( $sql['history'], 'UNIQUE KEY' ), 'history allows multiple historical approved rows over time' );
} );

// 15. UTC timestamp normalization from Tehran (+03:30), UTC, Unix epoch, DateTimeImmutable, and invalid date rejection
sp_schema_unit_test( '15. Timestamps normalize to UTC and reject calendar-overflow or malformed dates', function (): void {
	sp_schema_assert_same(
		sp_price_to_utc_datetime( '2026-12-17T10:00:00+03:30' ),
		'2026-12-17 06:30:00',
		'+03:30 converted to exact UTC'
	);
	sp_schema_assert_same(
		sp_price_to_utc_datetime( new DateTimeImmutable( '2026-12-17T23:30:00+03:30' ) ),
		'2026-12-17 20:00:00',
		'DateTimeImmutable converted to UTC'
	);
	sp_schema_assert_same(
		sp_price_to_utc_datetime( 1797489000 ),
		'2026-12-17 06:30:00',
		'Unix integer converted to UTC'
	);
	sp_schema_assert_same( sp_price_to_utc_datetime( '2026-02-30T10:00:00Z' ), null, 'Feb 30 overflow rejected' );
	sp_schema_assert_same( sp_price_to_utc_datetime( 'not-a-timestamp' ), null, 'garbage string rejected' );
	sp_schema_assert_same( sp_price_to_utc_datetime( -50 ), null, 'negative epoch rejected' );
} );

// 16. Exact DECIMAL formatting preserves calculation precision and rejects NaN, INF, booleans, and negative prices
sp_schema_unit_test( '16. Decimal formatter preserves 6-decimal unit_price precision and rejects invalid values', function (): void {
	sp_schema_assert_same( sp_price_format_decimal( 500000 / 12, 6 ), '41666.666667', '12-egg pack exact 6-decimal precision' );
	sp_schema_assert_same( sp_price_format_decimal( 1500000, 2 ), '1500000.00', '2-decimal Toman proposal' );
	sp_schema_assert_same( sp_price_format_decimal( -0.125, 6, true ), '-0.125000', 'signed change_ratio supported when opted in' );
	sp_schema_assert_same( sp_price_format_decimal( -150000, 2, false ), null, 'negative monetary price rejected' );
	sp_schema_assert_same( sp_price_format_decimal( NAN, 6 ), null, 'NaN rejected' );
	sp_schema_assert_same( sp_price_format_decimal( INF, 6 ), null, 'INF rejected' );
	sp_schema_assert_same( sp_price_format_decimal( true, 2 ), null, 'boolean rejected' );
} );

// 17. Customer-facing projection strips internal store, URL, reviewer, hash, and audit metadata
sp_schema_unit_test( '17. Public projection strips internal store, audit_json, product_url, reviewer IDs, and hashes', function (): void {
	$internal_row = array(
		'id'                 => 91,
		'proposal_id'        => 44,
		'run_id'             => 12,
		'price_scope'        => 'brand',
		'ingredient_key'     => 'butter',
		'brand_id'           => 'kalleh',
		'brand_name'         => 'کاله',
		'variant_id'         => 'butter_animal',
		'compatibility_key'  => 'butter_animal|origin:animal|salt:unknown|fat_red:unknown',
		'compatibility_hash' => str_repeat( 'a', 64 ),
		'variant_name_fa'    => 'کره حیوانی',
		'geographic_scope'   => 'tehran',
		'unit'               => 'کیلو',
		'approved_price'     => '1550000.00',
		'confidence'         => 'high',
		'approved_by'        => 1,
		'reviewed_by'        => 1,
		'source'             => 'digikala_fresh',
		'product_url'        => 'https://www.digikala.com/product/dkp-12345/',
		'audit_json'         => '{"rrp_price_rial":1550000}',
		'effective_from_utc' => '2026-12-17 08:00:00',
	);

	$public = sp_price_public_projection( $internal_row );
	foreach ( array( 'id', 'proposal_id', 'run_id', 'compatibility_hash', 'approved_by', 'reviewed_by', 'source', 'product_url', 'audit_json' ) as $secret ) {
		sp_schema_assert_true( ! array_key_exists( $secret, $public ), "{$secret} stripped from public projection" );
	}
	sp_schema_assert_same( $public['approved_price'], '1550000.00', 'approved_price preserved' );
	sp_schema_assert_same( $public['brand_name'], 'کاله', 'brand_name preserved' );
} );

// 18. Dry-run migration returns full SQL plan without executing dbDelta or mutating schema option
sp_schema_unit_test( '18. Dry-run migration inspects tables and returns DDL without executing writes', function () use ( $sp_is_live_wp_cli ): void {
	if ( $sp_is_live_wp_cli ) {
		return;
	}
	delete_option( SP_PRICE_SCHEMA_OPTION );
	$mock_db      = new SP_Mock_Schema_WPDB( 'wptest_' );
	$runner_calls = 0;

	$report = sp_price_schema_migrate(
		array(
			'db'      => $mock_db,
			'dry_run' => true,
			'dbdelta' => static function () use ( &$runner_calls ): void {
				$runner_calls++;
			},
		)
	);

	sp_schema_assert_same( $report['status'], 'dry_run', 'dry_run status' );
	sp_schema_assert_same( $runner_calls, 0, 'dbDelta not called during dry_run' );
	sp_schema_assert_same( get_option( SP_PRICE_SCHEMA_OPTION, '' ), '', 'version option untouched' );
} );

// 19. Explicit migration installation + idempotency on repeated execution
sp_schema_unit_test( '19. Explicit migration installs 4 tables once and is idempotent on subsequent calls', function () use ( $sp_is_live_wp_cli ): void {
	if ( $sp_is_live_wp_cli ) {
		return;
	}
	delete_option( SP_PRICE_SCHEMA_OPTION );
	$mock_db      = new SP_Mock_Schema_WPDB( 'wp_' );
	$executed_sql = array();

	$mock_dbdelta = static function ( string $ddl ) use ( $mock_db, &$executed_sql ): array {
		$executed_sql[] = $ddl;
		if ( preg_match( '/CREATE TABLE\s+([A-Za-z0-9_]+)/', $ddl, $m ) ) {
			$mock_db->created_tables[ $m[1] ] = $ddl;
		}
		return array();
	};

	$first = sp_price_schema_migrate( array( 'db' => $mock_db, 'dbdelta' => $mock_dbdelta ) );
	sp_schema_assert_same( $first['status'], 'installed', 'first run status installed' );
	sp_schema_assert_same( $first['executed_count'], 4, '4 CREATE TABLE statements executed' );
	sp_schema_assert_same( get_option( SP_PRICE_SCHEMA_OPTION ), SP_PRICE_SCHEMA_VERSION, 'schema version stored' );

	$second = sp_price_schema_migrate( array( 'db' => $mock_db, 'dbdelta' => $mock_dbdelta ) );
	sp_schema_assert_same( $second['status'], 'up_to_date', 'second run status up_to_date' );
	sp_schema_assert_same( $second['executed_count'], 0, 'no redundant dbDelta calls' );
	sp_schema_assert_same( count( $executed_sql ), 4, 'total dbDelta calls stayed at 4' );
} );

// 20. Self-healing migration when version option is set but one table is missing, and partial failure safety
sp_schema_unit_test( '20. Migration detects missing table despite stored version option and refuses to mark complete if table creation fails', function () use ( $sp_is_live_wp_cli ): void {
	if ( $sp_is_live_wp_cli ) {
		return;
	}
	update_option( SP_PRICE_SCHEMA_OPTION, SP_PRICE_SCHEMA_VERSION );
	$mock_db = new SP_Mock_Schema_WPDB( 'wp_' );
	$mock_db->created_tables['wp_sp_price_runs']         = 'ok';
	$mock_db->created_tables['wp_sp_price_observations'] = 'ok';
	$mock_db->created_tables['wp_sp_price_proposals']    = 'ok';

	$failed = sp_price_schema_migrate(
		array(
			'db'      => $mock_db,
			'dbdelta' => static function (): array {
				return array();
			},
		)
	);
	sp_schema_assert_same( $failed['status'], 'incomplete_verification', 'incomplete table verification caught' );
	sp_schema_assert_same( $failed['verified']['history'], false, 'missing history table identified' );

	$repaired = sp_price_schema_migrate(
		array(
			'db'      => $mock_db,
			'dbdelta' => static function ( string $ddl ) use ( $mock_db ): array {
				if ( preg_match( '/CREATE TABLE\s+([A-Za-z0-9_]+)/', $ddl, $m ) ) {
					$mock_db->created_tables[ $m[1] ] = $ddl;
				}
				return array();
			},
		)
	);
	sp_schema_assert_same( $repaired['status'], 'migrated', 'missing table repaired cleanly' );
	sp_schema_assert_same( $repaired['verified']['history'], true, 'history table verified' );
} );

// 21. Version upgrade path (0.9.0 -> 1.0.0) updates version option non-destructively
sp_schema_unit_test( '21. Version upgrade from older schema version updates option only after all tables verify', function () use ( $sp_is_live_wp_cli ): void {
	if ( $sp_is_live_wp_cli ) {
		return;
	}
	update_option( SP_PRICE_SCHEMA_OPTION, '0.9.0' );
	$mock_db = new SP_Mock_Schema_WPDB( 'wp_' );

	$upgraded = sp_price_schema_migrate(
		array(
			'db'      => $mock_db,
			'dbdelta' => static function ( string $ddl ) use ( $mock_db ): array {
				if ( preg_match( '/CREATE TABLE\s+([A-Za-z0-9_]+)/', $ddl, $m ) ) {
					$mock_db->created_tables[ $m[1] ] = $ddl;
				}
				return array();
			},
		)
	);

	sp_schema_assert_same( $upgraded['from_version'], '0.9.0', 'from_version tracked' );
	sp_schema_assert_same( $upgraded['target_version'], '1.0.0', 'target_version tracked' );
	sp_schema_assert_same( $upgraded['status'], 'migrated', 'migrated status' );
	sp_schema_assert_same( get_option( SP_PRICE_SCHEMA_OPTION ), '1.0.0', 'option upgraded to 1.0.0' );
} );

// 22. Backward compatibility: legacy `sp_prices`, `sp_price_proposals` option, and user personal prices remain untouched
sp_schema_unit_test( '22. Legacy sp_prices, sp_price_proposals option, and user personal prices remain untouched', function () use ( $sp_is_live_wp_cli ): void {
	if ( $sp_is_live_wp_cli ) {
		return;
	}
	$legacy_prices    = array( 'butter' => array( 'p' => 1500000, 'src' => 'manual', 'date' => '2026-12-10' ) );
	$legacy_proposals = array( 'egg' => array( 'p' => 35000, 'src' => 'digikala_fresh', 'date' => '2026-12-16' ) );
	$user_calc_store  = array( 'prices' => array( 'butter' => 1420000 ), 'recipes' => array( 'r1' => array( 'name' => 'کیک شکلاتی' ) ) );

	update_option( 'sp_prices', $legacy_prices );
	update_option( 'sp_price_proposals', $legacy_proposals );
	update_option( '_test_user_sp_calc_store', $user_calc_store );
	delete_option( SP_PRICE_SCHEMA_OPTION );

	$mock_db = new SP_Mock_Schema_WPDB( 'wp_' );
	sp_price_schema_migrate(
		array(
			'db'      => $mock_db,
			'dbdelta' => static function ( string $ddl ) use ( $mock_db ): array {
				if ( preg_match( '/CREATE TABLE\s+([A-Za-z0-9_]+)/', $ddl, $m ) ) {
					$mock_db->created_tables[ $m[1] ] = $ddl;
				}
				return array();
			},
		)
	);

	sp_schema_assert_same( get_option( 'sp_prices' ), $legacy_prices, 'legacy sp_prices untouched' );
	sp_schema_assert_same( get_option( 'sp_price_proposals' ), $legacy_proposals, 'legacy sp_price_proposals option untouched' );
	sp_schema_assert_same( get_option( '_test_user_sp_calc_store' ), $user_calc_store, 'user-defined prices untouched' );
} );

sp_schema_unit_test( '23. Equal-time conflicts survive and identical retries deduplicate', function (): void {
	$hash = static function ( array $facts ): string {
		return sp_price_observation_hash( 2, 'digikala_fresh', '123', 'egg', '2026-12-17 06:30:00', $facts );
	};
	$facts = array( 'available' => true, 'package_price' => '500000.0000' );
	sp_schema_assert_same( $hash( $facts ), $hash( array_reverse( $facts, true ) ), 'field order ignored' );
	sp_schema_assert_true( $hash( $facts ) !== $hash( array( 'available' => false ) ), 'stock conflict' );
	sp_schema_assert_true( $hash( $facts ) !== $hash( array_merge( $facts, array( 'package_price' => '510000.0000' ) ) ), 'price conflict' );
} );

sp_schema_unit_test( '24. Long decimal strings preserve cents and carry correctly', function (): void {
	sp_schema_assert_same( sp_price_format_decimal( '999999999999.123456' ), '999999999999.123456', 'precision' );
	sp_schema_assert_same( sp_price_format_decimal( '99.995', 2 ), '100.00', 'carry' );
	sp_schema_assert_same( sp_price_format_decimal( '-0.0001', 2, true ), '0.00', 'negative zero' );
} );

sp_schema_unit_test( '25. InnoDB, long keys and strict utf8mb4 clauses', function (): void {
	foreach ( sp_price_schema_sql( 'wp_' ) as $name => $sql ) {
		sp_schema_assert_true( str_contains( $sql, 'ENGINE=InnoDB' ), 'transactional tables' );
		if ( 'runs' !== $name ) {
			sp_schema_assert_true( str_contains( $sql, 'compatibility_key text' ), 'untruncated keys' );
		}
	}
	try {
		sp_price_schema_sql( 'wp_', 'DEFAULT CHARACTER SET utf8mb4; SELECT 1' );
		throw new RuntimeException( 'Unsafe clause accepted' );
	} catch ( InvalidArgumentException $expected ) {
	}
} );

sp_schema_unit_test( '26. Reject impossible offsets and nested public metadata', function (): void {
	sp_schema_assert_same( sp_price_to_utc_datetime( '2026-12-17T10:00:00+14:30' ), null, 'invalid offset' );
	sp_schema_assert_same( sp_price_public_projection( array( 'brand_name' => array( 'source' => 'internal' ) ) ), array(), 'nested leak' );
} );

sp_schema_unit_test( '27. Missing unique index prevents certification', function (): void {
	$db = new SP_Mock_Schema_WPDB();
	foreach ( sp_price_schema_sql( 'wp_' ) as $name => $sql ) {
		$db->created_tables[ sp_price_schema_tables( $db )[ $name ] ] = str_replace( 'UNIQUE KEY uniq_observation_hash', 'KEY uniq_observation_hash', $sql );
	}
	$result = sp_price_schema_verify_tables( $db );
	sp_schema_assert_same( $result['existing']['observations'], false, 'missing uniqueness' );
	sp_schema_assert_same( $result['existing']['runs'], true, 'valid runs' );
} );

sp_schema_unit_test( '28. Sandbox version isolation and downgrade protection', function () use ( $sp_is_live_wp_cli ): void {
	if ( $sp_is_live_wp_cli ) {
		return;
	}
	$db = new SP_Mock_Schema_WPDB();
	update_option( SP_PRICE_SCHEMA_OPTION, '2.0.0' );
	$args = array( 'db' => $db, 'force' => true, 'dbdelta' => static function ( $ddl ) use ( $db ) {
		preg_match( '/CREATE TABLE (\w+)/', $ddl, $m );
		$db->created_tables[ $m[1] ] = $ddl;
	} );
	$result = sp_price_schema_migrate( $args + array( 'prefix' => 'sandbox_' ) );
	sp_schema_assert_same( $result['status'], 'installed', 'sandbox install' );
	sp_schema_assert_same( get_option( SP_PRICE_SCHEMA_OPTION ), '2.0.0', 'version untouched' );
	$refused = false;
	try {
		sp_price_schema_migrate( $args );
	} catch ( RuntimeException $e ) {
		$refused = true;
	}
	sp_schema_assert_true( $refused, 'downgrade refused' );
} );

echo "\nOffline SQL generation & migration unit tests passed: {$sp_schema_unit_passed}\n";

/* ==========================================================================
 * PART 2 — OPTIONAL LIVE DATABASE INTEGRATION TESTS (LOCAL DISPOSABLE DB ONLY)
 * ========================================================================== */

if ( '1' === getenv( 'SP_RUN_LIVE_SCHEMA_DB_TESTS' ) && $sp_is_live_wp_cli ) {
	$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
	if ( 'local' !== wp_get_environment_type() || ! in_array( $host, array( 'localhost', '127.0.0.1' ), true ) ) {
		throw new RuntimeException( 'Refusing to run live schema integration tests outside a disposable localhost database.' );
	}

	global $wpdb;
	$sandbox_prefix = $wpdb->prefix . 'sptest_' . substr( bin2hex( random_bytes( 4 ) ), 0, 8 ) . '_';

	try {
		$live_install = sp_price_schema_migrate(
			array(
				'db'     => $wpdb,
				'prefix' => $sandbox_prefix,
				'force'  => true,
			)
		);
		sp_schema_assert_true( in_array( $live_install['status'], array( 'installed', 'migrated' ), true ), 'live dbDelta creation succeeded' );
		$sp_schema_db_passed++;
		echo "PASS [DB-INTEGRATION {$sp_schema_db_passed}] Live MySQL/MariaDB dbDelta created all 4 sandboxed tables\n";

		$obs_table = $live_install['tables']['observations'];
		$obs_hash  = sp_price_observation_hash( 1, 'digikala_fresh', '12345', 'egg', '2026-12-17 06:30:00', array( 'available' => true, 'package_price' => '500000.0000' ) );
		$comp_hash = sp_price_compatibility_hash( 'egg_chicken_standard|species:chicken|prod:standard|size:unknown' );

		$inserted = $wpdb->insert(
			$obs_table,
			array(
				'run_id'                 => 1,
				'observation_hash'       => $obs_hash,
				'source'                 => 'digikala_fresh',
				'product_id'             => '12345',
				'ingredient_key'         => 'egg',
				'brand_id'               => 'telavang',
				'brand_name'             => 'تلاونگ',
				'variant_id'             => 'egg_chicken_standard',
				'compatibility_key'      => 'egg_chicken_standard|species:chicken|prod:standard|size:unknown',
				'compatibility_hash'     => $comp_hash,
				'geographic_scope'       => 'tehran',
				'title'                  => 'تخم‌مرغ تازه تلاونگ بسته ۱۲ عددی',
				'unit'                   => 'عدد',
				'package_price'          => sp_price_format_decimal( 500000, 4 ),
				'package_quantity'       => sp_price_format_decimal( 12, 6 ),
				'unit_price'             => sp_price_format_decimal( 500000 / 12, 6 ),
				'available'              => 1,
				'regular_price_verified' => 1,
				'brand_confidence'       => 'high',
				'needs_review'           => 0,
				'observation_status'     => 'valid',
				'observed_at_utc'        => '2026-12-17 06:30:00',
				'created_at_utc'         => '2026-12-17 06:31:00',
			)
		);
		sp_schema_assert_same( $inserted, 1, 'live row insert succeeded' );

		$stored_unit_price = $wpdb->get_var( $wpdb->prepare( "SELECT unit_price FROM {$obs_table} WHERE observation_hash = %s", $obs_hash ) );
		sp_schema_assert_same( $stored_unit_price, '41666.666667', 'exact 6-decimal DECIMAL round-trip in MySQL/MariaDB' );

		$wpdb->suppress_errors( true );
		$dup_insert = $wpdb->insert(
			$obs_table,
			array(
				'run_id'             => 1,
				'observation_hash'   => $obs_hash,
				'source'             => 'digikala_fresh',
				'product_id'         => '12345',
				'ingredient_key'     => 'egg',
				'compatibility_hash' => $comp_hash,
				'compatibility_key'  => 'egg_chicken_standard|species:chicken|prod:standard|size:unknown',
				'observed_at_utc'    => '2026-12-17 06:30:00',
				'created_at_utc'     => '2026-12-17 06:31:00',
			)
		);
		$wpdb->suppress_errors( false );
		sp_schema_assert_same( $dup_insert, false, 'duplicate observation_hash rejected by live UNIQUE KEY' );
		$sp_schema_db_passed++;
		echo "PASS [DB-INTEGRATION {$sp_schema_db_passed}] Live DECIMAL precision round-trip and UNIQUE constraint verified\n";
	} finally {
		foreach ( sp_price_schema_tables( $wpdb, $sandbox_prefix ) as $sandbox_table ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$sandbox_table}" );
		}
	}

	echo "Live database integration tests passed: {$sp_schema_db_passed}\n";
} else {
	echo "SKIP [DB-INTEGRATION] Live MySQL/MariaDB integration tests were not executed (no disposable local WP-CLI DB active).\n";
}
