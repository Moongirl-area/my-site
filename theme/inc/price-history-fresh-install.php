<?php
/**
 * Soodpaz Phase 7.2C — Fresh-Install-Only Active-Price Uniqueness Schema for `sp_price_history`.
 *
 * Target path: theme/inc/price-history-fresh-install.php
 *
 * Explicitly invoked fresh-table installer for `{$prefix}sp_price_history` embedding
 * database-enforced single-active-price uniqueness from initial table creation:
 * - `identity_hash varchar(64) NOT NULL`
 * - `active_identity_key char(64) GENERATED ALWAYS AS (IF(is_current = 0, NULL, identity_hash)) STORED`
 * - `UNIQUE KEY uniq_active_identity_key (active_identity_key)`
 *
 * Fresh-Install Scope & Non-Destructive Guardrails:
 * - Checks explicitly whether `{$prefix}sp_price_history` already exists before executing DDL.
 * - If the table exists, stops immediately (`status => 'already_exists'`) without executing
 *   `ALTER`, `DROP`, `TRUNCATE`, backfill, migration, or overwrite statements.
 * - Executes plain `CREATE TABLE` (without `IF NOT EXISTS` and without `dbDelta()`, which cannot
 *   parse `GENERATED ALWAYS AS (...) STORED` expressions) on a demonstrably pinned, non-reconnecting
 *   database handle (`\mysqli` with `mysqli.reconnect` disabled, `pdo_mysql`, or
 *   `SP_Price_History_Pinned_Driver`), serialized with a session-pinned advisory mutex (`GET_LOCK`)
 *   and backed by MySQL/MariaDB's atomic `1050` (`ER_TABLE_EXISTS_ERROR`) guard against concurrent
 *   installers.
 * - Leaves legacy `sp_prices` options, schema options, and user recipe data (`sp_calc_store`)
 *   untouched, and registers no WordPress hooks.
 *
 * What the Database Enforces vs. What Depends on Application Digest Computation:
 * 1. Database-enforced invariants (enforced by InnoDB even against direct SQL writes):
 *    - `identity_hash` is `NOT NULL` with no `DEFAULT`, rejecting `NULL` digests (and rejecting
 *      omitted `identity_hash` inserts whenever strict SQL mode is active).
 *    - `active_identity_key` is a `STORED` generated column evaluating `IF(is_current = 0, NULL, identity_hash)`.
 *      MySQL and MariaDB reject any `INSERT` or `UPDATE` supplying an explicit non-`DEFAULT` value
 *      for a generated column. Active rows (`is_current != 0`) therefore cannot project `NULL` to
 *      bypass uniqueness, and inactive historical rows (`is_current = 0`) project `NULL` so they do
 *      not occupy the active slot.
 *    - `UNIQUE KEY uniq_active_identity_key (active_identity_key)` enforces inside InnoDB that at
 *      most one row with `is_current != 0` can exist per `identity_hash`, serializing concurrent
 *      approvals across different collection runs (`run_id`s).
 * 2. Application-level digest responsibility:
 *    - InnoDB enforces uniqueness over `identity_hash`, not that `identity_hash` equals the SHA-256
 *      digest of `(price_scope, ingredient_key, compatibility_key, brand_id, geographic_scope)`.
 *      All writers must compute `identity_hash` via `sp_price_history_identity_hash()` over the full
 *      untruncated `compatibility_key`, and readers/services must verify the digest on retrieval.
 *    - If an external SQL client disables `STRICT_TRANS_TABLES` / `STRICT_ALL_TABLES` and omits
 *      `identity_hash`, MySQL coerces an omitted `NOT NULL` string to `''` (still non-`NULL`,
 *      allowing at most one such active row table-wide before error `1062`).
 *
 * @package Soodpaz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'sp_price_schema_tables' ) && file_exists( __DIR__ . '/price-schema.php' ) ) {
	require_once __DIR__ . '/price-schema.php';
}

if ( ! interface_exists( 'SP_Price_History_Pinned_Driver' ) ) {
	/**
	 * Explicit contract for custom database drivers or test doubles that execute on one pinned
	 * session without transparent reconnection or automatic statement retries.
	 */
	interface SP_Price_History_Pinned_Driver {

		public function is_pinned_without_auto_reconnect(): bool;

		/**
		 * @param string $query SQL template with `%s`, `%d`, and `%%` placeholders.
		 * @param mixed  ...$args Placeholder values.
		 */
		public function prepare_pinned( string $query, ...$args ): ?string;

		/**
		 * Execute a SQL statement once on the pinned connection without reconnecting or retrying.
		 *
		 * @return array<string,mixed> `array{ok:bool, rows?:array<int,array<string,mixed>>, affected_rows?:int, errno?:int, error?:string}`
		 */
		public function execute_pinned( string $sql ): array;
	}
}

if ( ! function_exists( 'sp_price_history_identity_hash' ) ) {
	/**
	 * Compute the canonical 64-character lowercase hex SHA-256 digest for an exact 5-part
	 * price-history identity without truncating `compatibility_key`.
	 *
	 * @param string $price_scope       `'reference'` or `'brand'`.
	 * @param string $ingredient_key    Canonical Soodpaz ingredient key.
	 * @param string $compatibility_key Full untruncated variant compatibility key.
	 * @param string $brand_id          `''` for `'reference'`, canonical brand slug for `'brand'`.
	 * @param string $geographic_scope  `'unspecified'` or canonical city slug (or known Persian city name).
	 * @return string 64-character SHA-256 hex digest.
	 * @throws InvalidArgumentException If any identity coordinate is missing, malformed, or inconsistent with scope.
	 */
	function sp_price_history_identity_hash(
		string $price_scope,
		string $ingredient_key,
		string $compatibility_key,
		string $brand_id,
		string $geographic_scope
	): string {
		$unknown_brands = array( '', 'unknown', 'unbranded', 'none', 'null', 'other', 'misc', 'generic', 'n/a', 'na' );
		$invalid_geos   = array(
			'', 'unknown', 'unverified', 'any', 'all', '*', 'default', 'national', 'iran',
			'none', 'null', 'n/a', 'na', 'mixed', 'conflict', 'auto', 'city', 'other', 'misc',
		);
		$persian_cities = array(
			'تهران'    => 'tehran',
			'کرج'      => 'karaj',
			'اصفهان'   => 'isfahan',
			'مشهد'     => 'mashhad',
			'شیراز'    => 'shiraz',
			'تبریز'    => 'tabriz',
			'قم'       => 'qom',
			'اهواز'    => 'ahvaz',
			'رشت'      => 'rasht',
			'یزد'      => 'yazd',
			'کرمان'    => 'kerman',
			'همدان'    => 'hamedan',
			'ساری'     => 'sari',
			'ارومیه'   => 'urmia',
			'زاهدان'   => 'zahedan',
			'کرمانشاه' => 'kermanshah',
			'اردبیل'   => 'ardabil',
			'بندرعباس' => 'bandar_abbas',
			'اراک'     => 'arak',
			'زنجان'    => 'zanjan',
			'سنندج'    => 'sanandaj',
			'قزوین'    => 'qazvin',
			'خرم‌آباد' => 'khorramabad',
			'خرم اباد' => 'khorramabad',
			'گرگان'    => 'gorgan',
			'بجنورد'   => 'bojnurd',
			'بوشهر'    => 'bushehr',
			'بیرجند'   => 'birjand',
			'ایلام'    => 'ilam',
			'شهرکرد'   => 'shahrekord',
			'یاسوج'    => 'yasuj',
			'سمنان'    => 'semnan',
		);

		$norm_scope = strtolower( trim( $price_scope ) );
		if ( 'reference' !== $norm_scope && 'brand' !== $norm_scope ) {
			throw new InvalidArgumentException( 'Invalid price_scope for identity digest.' );
		}

		$norm_ing = trim( $ingredient_key );
		if ( '' === $norm_ing || strlen( $norm_ing ) > 64 || 1 !== preg_match( '/^[a-z0-9_]+$/D', $norm_ing ) ) {
			throw new InvalidArgumentException( 'Invalid ingredient_key for identity digest.' );
		}

		$norm_ck = trim( $compatibility_key );
		if (
			'' === $norm_ck
			|| strlen( $norm_ck ) > 65535
			|| 1 !== preg_match( '//u', $norm_ck )
			|| 1 === preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $norm_ck )
			|| 1 === preg_match( '~https?://|(?:digikala\.com|snapp\.market|torob\.com|emalls\.ir|digikala_fresh|snapp_market)~i', $norm_ck )
		) {
			throw new InvalidArgumentException( 'Invalid compatibility_key for identity digest.' );
		}
		$lead_variant = explode( '|', $norm_ck, 2 )[0];
		if (
			'' === $lead_variant
			|| strlen( $lead_variant ) > 96
			|| 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]*$/D', $lead_variant )
			|| in_array( $lead_variant, array( 'invalid_ingredient', 'unknown_ingredient' ), true )
			|| str_ends_with( $lead_variant, '_contradictory' )
			|| str_ends_with( $lead_variant, '_empty_title' )
		) {
			throw new InvalidArgumentException( 'compatibility_key must begin with a valid canonical variant_id.' );
		}

		$norm_bid = strtolower( trim( $brand_id ) );
		if ( 'reference' === $norm_scope ) {
			if ( '' !== $norm_bid ) {
				throw new InvalidArgumentException( 'Reference price identity must have an empty brand_id.' );
			}
		} elseif (
			strlen( $norm_bid ) > 64
			|| in_array( $norm_bid, $unknown_brands, true )
			|| 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]*$/D', $norm_bid )
		) {
			throw new InvalidArgumentException( 'Brand price identity requires a valid canonical brand_id.' );
		}

		$trimmed_geo = trim( $geographic_scope );
		$norm_fa_geo = trim(
			(string) preg_replace(
				'/\s+/u',
				' ',
				strtr(
					$trimmed_geo,
					array(
						'ي'        => 'ی',
						'ك'        => 'ک',
						"\u{200c}" => ' ',
						"\u{200f}" => '',
					)
				)
			)
		);
		if (
			'' === $norm_fa_geo
			|| in_array( strtolower( $norm_fa_geo ), $invalid_geos, true )
			|| in_array( $norm_fa_geo, array( 'ناشناس', 'نامشخص', 'همه', 'ایران', 'کشوری', 'سراسری' ), true )
		) {
			throw new InvalidArgumentException( 'Invalid or ambiguous geographic_scope for identity digest.' );
		}

		if ( 'unspecified' === strtolower( $norm_fa_geo ) ) {
			$norm_geo = 'unspecified';
		} elseif ( isset( $persian_cities[ $trimmed_geo ] ) ) {
			$norm_geo = $persian_cities[ $trimmed_geo ];
		} elseif ( isset( $persian_cities[ $norm_fa_geo ] ) ) {
			$norm_geo = $persian_cities[ $norm_fa_geo ];
		} else {
			$lower_geo = strtolower( $norm_fa_geo );
			if ( 'esfahan' === $lower_geo ) {
				$lower_geo = 'isfahan';
			}
			if ( strlen( $lower_geo ) > 48 || 1 !== preg_match( '/^[a-z][a-z0-9_-]{1,47}$/D', $lower_geo ) || in_array( $lower_geo, $invalid_geos, true ) ) {
				throw new InvalidArgumentException( 'Unrecognized geographic_scope for identity digest.' );
			}
			$norm_geo = $lower_geo;
		}

		try {
			$payload = json_encode(
				array( $norm_scope, $norm_ing, $norm_ck, $norm_bid, $norm_geo ),
				JSON_THROW_ON_ERROR
			);
		} catch ( JsonException $e ) {
			throw new InvalidArgumentException( 'Failed to encode price identity coordinates.', 0, $e );
		}

		return hash( 'sha256', $payload );
	}
}

if ( ! function_exists( 'sp_price_history_fresh_install_sql' ) ) {
	/**
	 * Build the `CREATE TABLE` DDL for a fresh `{$prefix}sp_price_history` installation preserving
	 * all 24 existing history columns and indexes while adding `identity_hash NOT NULL`, `STORED`
	 * generated `active_identity_key`, and `UNIQUE KEY uniq_active_identity_key`.
	 *
	 * @param string|null $prefix_override          Optional validated table prefix override.
	 * @param string|null $charset_collate_override Optional validated `utf8mb4` charset/collate override.
	 * @param object|null $db                       Optional `$wpdb`-compatible database object.
	 * @return string SQL `CREATE TABLE` statement (without `IF NOT EXISTS`).
	 */
	function sp_price_history_fresh_install_sql(
		?string $prefix_override = null,
		?string $charset_collate_override = null,
		?object $db = null
	): string {
		if ( ! function_exists( 'sp_price_schema_tables' ) || ! function_exists( 'sp_price_schema_charset_collate' ) ) {
			throw new RuntimeException( 'Required price-schema.php helpers are not loaded.' );
		}

		$tables        = sp_price_schema_tables( $db, $prefix_override );
		$history_table = $tables['history'] ?? '';
		if ( ! is_string( $history_table ) || 1 !== preg_match( '/^[A-Za-z0-9_]+$/D', $history_table ) ) {
			throw new InvalidArgumentException( 'Invalid history table identifier.' );
		}

		$charset = sp_price_schema_charset_collate( $db, $charset_collate_override );

		return "CREATE TABLE `{$history_table}` (\n"
			. "\tid bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n"
			. "\tproposal_id bigint(20) unsigned NULL,\n"
			. "\trun_id bigint(20) unsigned NULL,\n"
			. "\tprice_scope varchar(16) NOT NULL DEFAULT 'reference',\n"
			. "\tingredient_key varchar(64) NOT NULL,\n"
			. "\tbrand_id varchar(64) NOT NULL DEFAULT '',\n"
			. "\tbrand_name varchar(120) NOT NULL DEFAULT '',\n"
			. "\tvariant_id varchar(96) NOT NULL,\n"
			. "\tcompatibility_key text NOT NULL,\n"
			. "\tcompatibility_hash char(64) NOT NULL,\n"
			. "\tidentity_hash varchar(64) COLLATE utf8mb4_bin NOT NULL,\n"
			. "\tactive_identity_key char(64) GENERATED ALWAYS AS (IF(`is_current` = 0, NULL, `identity_hash`)) STORED,\n"
			. "\tvariant_name_fa varchar(191) NOT NULL DEFAULT '',\n"
			. "\tgeographic_scope varchar(48) NOT NULL DEFAULT 'unspecified',\n"
			. "\tunit varchar(32) NOT NULL,\n"
			. "\tapproved_price decimal(16,2) NOT NULL,\n"
			. "\tapproval_source varchar(32) NOT NULL DEFAULT 'proposal_approved',\n"
			. "\tconfidence varchar(16) NOT NULL DEFAULT 'medium',\n"
			. "\tsample_count int(10) unsigned NOT NULL DEFAULT 0,\n"
			. "\tsource_count smallint(5) unsigned NOT NULL DEFAULT 0,\n"
			. "\tis_current tinyint(1) unsigned NOT NULL DEFAULT 1,\n"
			. "\tapproved_by bigint(20) unsigned NOT NULL DEFAULT 0,\n"
			. "\tobserved_at_utc datetime NULL,\n"
			. "\teffective_from_utc datetime NOT NULL,\n"
			. "\tsuperseded_at_utc datetime NULL,\n"
			. "\taudit_json longtext NULL,\n"
			. "\tCONSTRAINT chk_history_identity_format CHECK (is_current IN (0,1) AND CHAR_LENGTH(identity_hash) = 64 AND OCTET_LENGTH(identity_hash) = 64 AND UNHEX(identity_hash) IS NOT NULL AND BINARY identity_hash = BINARY LOWER(identity_hash)),\n"
			. "\tPRIMARY KEY (id),\n"
			. "\tUNIQUE KEY uniq_active_identity_key (active_identity_key),\n"
			. "\tKEY current_ing_compat (is_current,price_scope,ingredient_key,compatibility_hash),\n"
			. "\tKEY current_ing_brand (is_current,ingredient_key,brand_id,geographic_scope),\n"
			. "\tKEY ing_compat_hist (ingredient_key,compatibility_hash,effective_from_utc),\n"
			. "\tKEY ing_brand_hist (ingredient_key,brand_id,effective_from_utc),\n"
			. "\tKEY scope_effective (geographic_scope,effective_from_utc)\n"
			. ") ENGINE=InnoDB {$charset};";
	}
}

final class SP_Price_History_Fresh_Installer {

	public const DEFAULT_LOCK_TIMEOUT = 5;
	public const MAX_LOCK_TIMEOUT     = 30;

	private const ALLOWED_OPTIONS = array(
		'mode'                 => true,
		'dry_run'              => true,
		'charset_collate'      => true,
		'lock_timeout'         => true,
		'external_transaction' => true,
	);

	/** @var array<string,string> */
	private const EXPECTED_COLUMNS = array(
		'id'                  => 'bigint_pk',
		'proposal_id'         => 'bigint_nullable',
		'run_id'              => 'bigint_nullable',
		'price_scope'         => 'varchar:16',
		'ingredient_key'      => 'varchar:64',
		'brand_id'            => 'varchar:64',
		'brand_name'          => 'varchar:120',
		'variant_id'          => 'varchar:96',
		'compatibility_key'   => 'text_full',
		'compatibility_hash'  => 'char_not_null:64',
		'identity_hash'       => 'varchar:64',
		'active_identity_key' => 'generated_stored_char64',
		'variant_name_fa'     => 'varchar:191',
		'geographic_scope'    => 'varchar:48',
		'unit'                => 'varchar:32',
		'approved_price'      => 'decimal:16,2',
		'approval_source'     => 'varchar:32',
		'confidence'          => 'varchar:16',
		'sample_count'        => 'int_unsigned',
		'source_count'        => 'smallint_unsigned',
		'is_current'          => 'tinyint_flag',
		'approved_by'         => 'bigint_unsigned',
		'observed_at_utc'     => 'datetime_nullable',
		'effective_from_utc'  => 'datetime_not_null',
		'superseded_at_utc'   => 'datetime_nullable',
		'audit_json'          => 'longtext_nullable',
	);

	/** @var array<string,array{unique:bool, columns:array<int,string>}> */
	private const EXPECTED_INDEXES = array(
		'PRIMARY'                  => array( 'unique' => true, 'columns' => array( 'id' ) ),
		'uniq_active_identity_key' => array( 'unique' => true, 'columns' => array( 'active_identity_key' ) ),
		'current_ing_compat'       => array( 'unique' => false, 'columns' => array( 'is_current', 'price_scope', 'ingredient_key', 'compatibility_hash' ) ),
		'current_ing_brand'        => array( 'unique' => false, 'columns' => array( 'is_current', 'ingredient_key', 'brand_id', 'geographic_scope' ) ),
		'ing_compat_hist'          => array( 'unique' => false, 'columns' => array( 'ingredient_key', 'compatibility_hash', 'effective_from_utc' ) ),
		'ing_brand_hist'           => array( 'unique' => false, 'columns' => array( 'ingredient_key', 'brand_id', 'effective_from_utc' ) ),
		'scope_effective'          => array( 'unique' => false, 'columns' => array( 'geographic_scope', 'effective_from_utc' ) ),
	);

	private object $db;
	private ?string $prefix_override;
	private ?string $charset_override;
	private bool $in_local_op      = false;
	private int $connection_id     = 0;
	private string $transport_kind = '';
	private ?object $pinned_handle = null;
	private bool $uses_wrapper_dbh = false;

	public function __construct(
		?object $db = null,
		?string $prefix_override = null,
		?string $charset_collate_override = null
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

		$this->db               = $resolved;
		$this->prefix_override  = $prefix_override;
		$this->charset_override = $charset_collate_override;
	}

	/**
	 * Return the exact `CREATE TABLE` SQL statement for the configured table prefix and `utf8mb4` collation.
	 */
	public function get_create_table_sql( ?string $charset_collate_override = null ): string {
		return sp_price_history_fresh_install_sql(
			$this->prefix_override,
			$charset_collate_override ?? $this->charset_override,
			$this->db
		);
	}

	/**
	 * Read-only dry-run: checks whether `sp_price_history` already exists, inspects its structure
	 * if present, and returns the exact `CREATE TABLE` SQL without mutating schema, locks, or session state.
	 *
	 * @param array<string,mixed> $options Optional `charset_collate`.
	 * @return array<string,mixed>
	 */
	public function dry_run( array $options = array() ): array {
		if (
			( array_key_exists( 'dry_run', $options ) && true !== $options['dry_run'] )
			|| ( array_key_exists( 'mode', $options ) && 'dry_run' !== $options['mode'] )
		) {
			return $this->build_response(
				false, 'dry_run', 'invalid_options', 'conflicting_install_mode',
				'Conflicting mode options passed to dry_run().',
				'', null, false, false, false, null
			);
		}
		$opts            = $options;
		$opts['mode']    = 'dry_run';
		$opts['dry_run'] = true;
		return $this->run( $opts );
	}

	/**
	 * Explicitly create `{$prefix}sp_price_history` on a pinned non-reconnecting connection if and
	 * only if the table does not already exist, then inspect and certify the resulting structure.
	 *
	 * @param array<string,mixed> $options Optional `charset_collate`, `lock_timeout`.
	 * @return array<string,mixed>
	 */
	public function install( array $options = array() ): array {
		if (
			( array_key_exists( 'dry_run', $options ) && false !== $options['dry_run'] )
			|| ( array_key_exists( 'mode', $options ) && 'install' !== $options['mode'] )
		) {
			return $this->build_response(
				false, 'install', 'invalid_options', 'conflicting_install_mode',
				'Conflicting mode options passed to install().',
				'', null, false, false, false, null
			);
		}
		$opts            = $options;
		$opts['mode']    = 'install';
		$opts['dry_run'] = false;
		return $this->run( $opts );
	}

	/**
	 * Execute fresh-install check or table creation according to explicit `'dry_run'` or `'install'` mode.
	 *
	 * @param array<string,mixed> $options Execution options.
	 * @return array<string,mixed>
	 */
	public function run( array $options = array() ): array {
		$opt_res = $this->validate_options( $options );
		if ( ! $opt_res['ok'] ) {
			return $this->build_response(
				false, $opt_res['mode'], 'invalid_options', $opt_res['code'], $opt_res['message'],
				'', null, false, false, false, null
			);
		}
		$cfg  = $opt_res['config'];
		$mode = $cfg['mode'];

		if ( ! $this->schema_helpers_ready() ) {
			return $this->build_response(
				false, $mode, 'blocked', 'missing_schema_helpers',
				'Required price-schema.php helper functions are not loaded.',
				'', null, false, false, false, null
			);
		}

		try {
			$tables        = sp_price_schema_tables( $this->db, $this->prefix_override );
			$history_table = $tables['history'] ?? '';
			$create_sql    = $this->get_create_table_sql( $cfg['charset_collate'] );
		} catch ( Throwable $e ) {
			return $this->build_response(
				false, $mode, 'invalid_options', 'invalid_schema_configuration',
				'Invalid WordPress table prefix or utf8mb4 charset/collation configuration.',
				'', null, false, false, false, null
			);
		}

		// 1. Read-only dry-run mode: zero writes, zero locks, zero session mutations.
		if ( 'dry_run' === $mode ) {
			$exists = $this->check_table_exists_via_wrapper( $history_table );
			if ( ! $exists['ok'] ) {
				return $this->build_response(
					false, 'dry_run', 'database_error', 'table_existence_query_failed',
					'Database error while checking whether sp_price_history already exists.',
					$history_table, $create_sql, false, false, false, null
				);
			}

			if ( $exists['exists'] ) {
				$verify = $this->verify_table_structure_via_wrapper( $history_table );
				return $this->build_response(
					false, 'dry_run', 'already_exists', 'history_table_already_exists',
					'Target price-history table already exists; fresh installer stops without altering, backfilling, or overwriting existing tables.',
					$history_table, $create_sql, true, false, $verify['verified'], $verify['inspection']
				);
			}

			return $this->build_response(
				true, 'dry_run', 'dry_run_ready', null,
				'Target price-history table does not exist; CREATE TABLE DDL prepared for fresh installation (driver pinning and generated-column support are verified on install).',
				$history_table, $create_sql, false, false, false, null
			);
		}

		// The verifier cannot yet establish that CHECK constraints are enforced. Stop before any DDL.
		return $this->build_response(
			false, 'install', 'blocked', 'check_enforcement_unverified',
			'Installation is disabled until CHECK enforcement and installation coordination are verified.',
			$history_table, $create_sql, false, false, false, null
		);

		// 2. Explicit install mode: reject re-entrancy or active caller transactions (CREATE TABLE causes an implicit commit).
		if ( $this->in_local_op || $cfg['external_transaction'] || $this->has_declared_external_transaction() ) {
			return $this->build_response(
				false, 'install', 'blocked', 'external_transaction_active',
				'Refusing to run CREATE TABLE inside an active transaction because MySQL/MariaDB DDL causes an implicit commit.',
				$history_table, $create_sql, false, false, false, null
			);
		}

		$lock_name       = 'sp_phfi_' . substr( hash( 'sha256', $history_table ), 0, 48 );
		$mutex_acquired  = false;
		$ddl_transmitted = false;
		$this->in_local_op = true;

		try {
			// 3. Pin a verified non-reconnecting database handle before checking existence or running DDL.
			$pin = $this->establish_pinned_autocommit_session();
			if ( ! $pin['ok'] ) {
				return $this->build_response(
					false, 'install', $pin['status'], $pin['code'], $pin['message'],
					$history_table, $create_sql, false, false, false, null
				);
			}

			// 4. Pre-lock existence check on the pinned handle: stop immediately if table already exists.
			$pre_exists = $this->check_table_exists_on_pinned( $history_table );
			if ( ! $pre_exists['ok'] ) {
				return $this->build_response(
					false, 'install', 'database_error', 'table_existence_query_failed',
					'Failed to check whether sp_price_history exists on pinned connection.',
					$history_table, $create_sql, false, false, false, null
				);
			}
			if ( $pre_exists['exists'] ) {
				$verify = $this->verify_table_structure_on_pinned( $history_table );
				return $this->build_response(
					false, 'install', 'already_exists', 'history_table_already_exists',
					'Target price-history table already exists; fresh installer stopped without modifying or overwriting the table.',
					$history_table, $create_sql, true, false, $verify['verified'], $verify['inspection']
				);
			}

			// 5. Coordinate concurrent installers via session-pinned GET_LOCK (plus atomic error 1050 fallback).
			$mutex = $this->acquire_install_mutex( $lock_name, $cfg['lock_timeout'] );
			if ( ! $mutex['ok'] ) {
				return $this->build_response(
					false, 'install', $mutex['status'], $mutex['code'], $mutex['message'],
					$history_table, $create_sql, false, false, false, null
				);
			}
			$mutex_acquired = true;

			// Re-check table existence under the installer mutex in case another installer created it while we waited.
			$locked_exists = $this->check_table_exists_on_pinned( $history_table );
			$pre_ddl_coord = $this->verify_pinned_session_state( $lock_name );
			if ( ! $locked_exists['ok'] || ! $pre_ddl_coord['ok'] ) {
				return $this->build_response(
					false, 'install', 'database_error', 'connection_lost_before_ddl',
					'Pinned connection or installer coordination was lost before CREATE TABLE; DDL was not executed.',
					$history_table, $create_sql, false, false, false, null
				);
			}
			if ( $locked_exists['exists'] ) {
				$verify = $this->verify_table_structure_on_pinned( $history_table );
				return $this->build_response(
					false, 'install', 'already_exists', 'history_table_already_exists',
					'A concurrent installer already created sp_price_history; stopped without altering or overwriting it.',
					$history_table, $create_sql, true, false, $verify['verified'], $verify['inspection']
				);
			}

			// 6. Execute plain CREATE TABLE (without IF NOT EXISTS and without dbDelta) once on pinned handle.
			$ddl_transmitted = true;
			$create_res      = $this->pinned_execute( $create_sql );
			$post_ddl_coord  = $this->verify_pinned_session_state( $lock_name );

			if ( ! $create_res['ok'] ) {
				// Concurrent installer on a separate path won the race cleanly at the storage engine (ER_TABLE_EXISTS_ERROR = 1050).
				if ( 1050 === $create_res['errno'] && $post_ddl_coord['ok'] ) {
					$verify = $this->verify_table_structure_on_pinned( $history_table );
					return $this->build_response(
						false, 'install', 'already_exists', 'history_table_already_exists',
						'Target price-history table already exists (concurrent creation detected); existing table was left untouched.',
						$history_table, $create_sql, true, false, $verify['verified'], $verify['inspection']
					);
				}

				if ( $this->is_disconnect_error( $create_res['errno'], $create_res['error'] ) || ! $post_ddl_coord['ok'] ) {
					return $this->build_response(
						false, 'install', 'uncertain', 'create_table_outcome_uncertain',
						'Connection dropped during CREATE TABLE without retry; the server may have created sp_price_history. Run dry_run() to inspect actual database state.',
						$history_table, $create_sql, false, false, false, null
					);
				}

				$classified = $this->classify_create_error( $create_res['errno'], $create_res['error'] );
				return $this->build_response(
					false, 'install', $classified['status'], $classified['code'], $classified['message'],
					$history_table, $create_sql, false, false, false, null
				);
			}

			if ( ! $post_ddl_coord['ok'] ) {
				return $this->build_response(
					false, 'install', 'uncertain', 'create_table_outcome_uncertain',
					'Connection changed or dropped immediately after CREATE TABLE; inspect table structure before using sp_price_history.',
					$history_table, $create_sql, true, false, false, null
				);
			}

			// 7. Inspect and verify the newly created table's engine, collation, generated column expression, and unique index.
			$verify      = $this->verify_table_structure_on_pinned( $history_table );
			$final_coord = $this->verify_pinned_session_state( $lock_name );

			if ( ! $final_coord['ok'] || $verify['query_error'] ) {
				return $this->build_response(
					false, 'install', 'uncertain', 'post_create_verification_uncertain',
					'CREATE TABLE executed, but connection dropped or metadata inspection failed before structure could be certified.',
					$history_table, $create_sql, true, true, false, $verify['inspection']
				);
			}

			if ( ! $verify['verified'] ) {
				return $this->build_response(
					false, 'install', 'failed', 'created_structure_mismatch',
					'Table was created, but live catalog inspection did not confirm InnoDB, utf8mb4, STORED generated active_identity_key, or UNIQUE index.',
					$history_table, $create_sql, true, true, false, $verify['inspection']
				);
			}

			return $this->build_response(
				true, 'install', 'installed', null,
				'Fresh sp_price_history table created and verified with identity_hash NOT NULL, STORED generated active_identity_key, and UNIQUE active-key index.',
				$history_table, $create_sql, true, true, true, $verify['inspection']
			);
		} catch ( Throwable $unexpected ) {
			return $this->build_response(
				false, 'install', $ddl_transmitted ? 'uncertain' : 'failed',
				$ddl_transmitted ? 'create_table_outcome_uncertain' : 'unexpected_installer_exception',
				$ddl_transmitted
					? 'Unexpected exception after CREATE TABLE transmission; inspect actual table state before retrying.'
					: 'Installer halted before CREATE TABLE due to an unexpected runtime error.',
				$history_table, $create_sql, false, false, false, null
			);
		} finally {
			if ( $mutex_acquired ) {
				$this->release_install_mutex_safely( $lock_name );
			}
			$this->pinned_handle    = null;
			$this->transport_kind   = '';
			$this->uses_wrapper_dbh = false;
			$this->connection_id    = 0;
			$this->in_local_op      = false;
		}
	}

	private function schema_helpers_ready(): bool {
		return function_exists( 'sp_price_schema_tables' )
			&& function_exists( 'sp_price_schema_charset_collate' )
			&& function_exists( 'sp_price_history_identity_hash' )
			&& function_exists( 'sp_price_history_fresh_install_sql' );
	}

	/**
	 * @param array<string,mixed> $options
	 * @return array{ok:bool, mode:string, code?:string, message?:string, config?:array<string,mixed>}
	 */
	private function validate_options( array $options ): array {
		$has_mode = array_key_exists( 'mode', $options ) && null !== $options['mode'];
		$has_dry  = array_key_exists( 'dry_run', $options ) && null !== $options['dry_run'];

		$inferred = 'install';
		if ( $has_dry && is_bool( $options['dry_run'] ) ) {
			$inferred = $options['dry_run'] ? 'dry_run' : 'install';
		} elseif ( $has_mode && is_string( $options['mode'] ) && in_array( $options['mode'], array( 'dry_run', 'install' ), true ) ) {
			$inferred = $options['mode'];
		}

		foreach ( array_keys( $options ) as $k ) {
			if ( ! is_string( $k ) || ! isset( self::ALLOWED_OPTIONS[ $k ] ) ) {
				return array( 'ok' => false, 'mode' => $inferred, 'code' => 'unsupported_install_option', 'message' => 'Unsupported option supplied to fresh installer.' );
			}
		}

		if ( $has_dry && ! is_bool( $options['dry_run'] ) ) {
			return array( 'ok' => false, 'mode' => $inferred, 'code' => 'invalid_install_mode', 'message' => 'dry_run option must be a strict boolean.' );
		}
		if ( $has_mode && ( ! is_string( $options['mode'] ) || ! in_array( $options['mode'], array( 'dry_run', 'install' ), true ) ) ) {
			return array( 'ok' => false, 'mode' => $inferred, 'code' => 'invalid_install_mode', 'message' => 'mode option must be dry_run or install.' );
		}
		if ( $has_dry && $has_mode && $options['mode'] !== ( $options['dry_run'] ? 'dry_run' : 'install' ) ) {
			return array( 'ok' => false, 'mode' => $inferred, 'code' => 'conflicting_install_mode', 'message' => 'Conflicting mode and dry_run options supplied.' );
		}

		$charset = null;
		if ( array_key_exists( 'charset_collate', $options ) && null !== $options['charset_collate'] ) {
			if ( ! is_string( $options['charset_collate'] ) ) {
				return array( 'ok' => false, 'mode' => $inferred, 'code' => 'invalid_charset_collate', 'message' => 'charset_collate must be a string.' );
			}
			$charset = $options['charset_collate'];
		}

		$timeout = array_key_exists( 'lock_timeout', $options ) && null !== $options['lock_timeout']
			? $options['lock_timeout']
			: self::DEFAULT_LOCK_TIMEOUT;
		if ( ! is_int( $timeout ) || $timeout < 0 || $timeout > self::MAX_LOCK_TIMEOUT ) {
			return array( 'ok' => false, 'mode' => $inferred, 'code' => 'invalid_lock_timeout', 'message' => 'lock_timeout must be an integer between 0 and ' . self::MAX_LOCK_TIMEOUT . '.' );
		}

		return array(
			'ok'     => true,
			'mode'   => $inferred,
			'config' => array(
				'mode'                 => $inferred,
				'charset_collate'      => $charset,
				'lock_timeout'         => $timeout,
				'external_transaction' => ! empty( $options['external_transaction'] ),
			),
		);
	}

	/**
	 * Resolve and validate a non-reconnecting underlying connection handle (`\mysqli`, `pdo_mysql`,
	 * or `SP_Price_History_Pinned_Driver`). Fails closed on unsupported or auto-reconnecting drivers.
	 *
	 * @return array{ok:bool, status?:string, code?:string, message?:string}
	 */
	private function resolve_and_pin_transport(): array {
		if ( $this->db instanceof SP_Price_History_Pinned_Driver ) {
			if ( true !== $this->db->is_pinned_without_auto_reconnect() ) {
				return array(
					'ok'      => false,
					'status'  => 'unsupported',
					'code'    => 'driver_auto_reconnect_enabled',
					'message' => 'Supplied custom database driver allows automatic reconnection; refusing unpinned CREATE TABLE.',
				);
			}
			$this->transport_kind   = 'custom_driver';
			$this->pinned_handle    = $this->db;
			$this->uses_wrapper_dbh = false;
			return array( 'ok' => true );
		}

		$dbh = ( property_exists( $this->db, 'dbh' ) || isset( $this->db->dbh ) ) ? ( $this->db->dbh ?? null ) : null;
		if ( ! is_object( $dbh ) ) {
			return array(
				'ok'      => false,
				'status'  => 'unsupported',
				'code'    => 'unsupported_unpinned_db_driver',
				'message' => 'Database wrapper does not expose an underlying connection handle capable of non-reconnecting execution.',
			);
		}

		if ( $dbh instanceof SP_Price_History_Pinned_Driver ) {
			if ( true !== $dbh->is_pinned_without_auto_reconnect() ) {
				return array(
					'ok'      => false,
					'status'  => 'unsupported',
					'code'    => 'driver_auto_reconnect_enabled',
					'message' => 'Underlying custom database handle allows automatic reconnection; refusing unpinned CREATE TABLE.',
				);
			}
			$this->transport_kind   = 'custom_driver';
			$this->pinned_handle    = $dbh;
			$this->uses_wrapper_dbh = true;
			return array( 'ok' => true );
		}

		if ( class_exists( 'mysqli', false ) && $dbh instanceof mysqli ) {
			$reconnect_ini = ini_get( 'mysqli.reconnect' );
			if ( false !== $reconnect_ini && in_array( strtolower( trim( (string) $reconnect_ini ) ), array( '1', 'on', 'true', 'yes' ), true ) ) {
				return array(
					'ok'      => false,
					'status'  => 'unsupported',
					'code'    => 'mysqli_auto_reconnect_enabled',
					'message' => 'PHP mysqli.reconnect is enabled; library-level auto-reconnect cannot be safely suppressed for DDL.',
				);
			}
			$this->transport_kind   = 'mysqli';
			$this->pinned_handle    = $dbh;
			$this->uses_wrapper_dbh = true;
			return array( 'ok' => true );
		}

		if ( class_exists( 'PDO', false ) && $dbh instanceof PDO ) {
			try {
				$driver_name = strtolower( trim( (string) $dbh->getAttribute( PDO::ATTR_DRIVER_NAME ) ) );
			} catch ( Throwable $e ) {
				return array(
					'ok'      => false,
					'status'  => 'database_error',
					'code'    => 'pdo_driver_inspection_failed',
					'message' => 'Could not inspect PDO driver attributes on underlying database handle.',
				);
			}
			if ( 'mysql' !== $driver_name ) {
				return array(
					'ok'      => false,
					'status'  => 'unsupported',
					'code'    => 'unsupported_pdo_driver',
					'message' => 'Only MySQL/MariaDB PDO drivers are supported for sp_price_history installation.',
				);
			}
			$this->transport_kind   = 'pdo_mysql';
			$this->pinned_handle    = $dbh;
			$this->uses_wrapper_dbh = true;
			return array( 'ok' => true );
		}

		return array(
			'ok'      => false,
			'status'  => 'unsupported',
			'code'    => 'unsupported_unpinned_db_driver',
			'message' => 'Unsupported WordPress database driver; cannot verify pinned non-reconnecting DDL execution.',
		);
	}

	/**
	 * @return array{ok:bool, status?:string, code?:string, message?:string}
	 */
	private function establish_pinned_autocommit_session(): array {
		$pin = $this->resolve_and_pin_transport();
		if ( ! $pin['ok'] ) {
			return $pin;
		}

		$row = $this->pinned_get_row( 'SELECT CONNECTION_ID() AS cid, @@SESSION.autocommit AS ac' );
		if ( ! $row['ok'] || ! is_array( $row['row'] ) ) {
			return array(
				'ok'      => false,
				'status'  => 'database_error',
				'code'    => 'session_verification_failed',
				'message' => 'Could not read CONNECTION_ID() and autocommit state on pinned database handle.',
			);
		}

		$ac = trim( (string) ( $row['row']['ac'] ?? '' ) );
		if ( '0' === $ac ) {
			return array(
				'ok'      => false,
				'status'  => 'blocked',
				'code'    => 'external_transaction_active',
				'message' => 'Session autocommit is disabled; refusing to run CREATE TABLE inside an active caller transaction.',
			);
		}

		$cid = $this->parse_positive_db_int( $row['row']['cid'] ?? null );
		if ( '1' !== $ac || null === $cid ) {
			return array(
				'ok'      => false,
				'status'  => 'database_error',
				'code'    => 'session_verification_failed',
				'message' => 'Pinned database handle returned an invalid autocommit or CONNECTION_ID() value.',
			);
		}

		if ( 'mysqli' === $this->transport_kind && $this->pinned_handle instanceof mysqli ) {
			$tid = (int) $this->pinned_handle->thread_id;
			if ( $tid > 0 && $tid !== $cid ) {
				return array(
					'ok'      => false,
					'status'  => 'database_error',
					'code'    => 'session_thread_id_mismatch',
					'message' => 'mysqli client thread_id disagreed with server CONNECTION_ID(); refusing unverified proxy session.',
				);
			}
		}

		$this->reset_wrapper_db_error();
		$wrapper_cid = $this->db->get_var( 'SELECT CONNECTION_ID()' );
		if (
			'' !== $this->last_wrapper_db_error()
			|| $this->parse_positive_db_int( $wrapper_cid ) !== $cid
			|| ! $this->is_wrapper_aligned()
		) {
			return array(
				'ok'      => false,
				'status'  => 'unsupported',
				'code'    => 'unaligned_db_router_connection',
				'message' => 'Database wrapper routes queries across multiple connections or swaps handles; refusing DDL execution.',
			);
		}

		$this->connection_id = $cid;
		return array( 'ok' => true );
	}

	/**
	 * @return array{ok:bool}
	 */
	private function verify_pinned_session_state( ?string $lock_name ): array {
		if ( $this->connection_id <= 0 || null === $this->pinned_handle || ! $this->is_wrapper_aligned() ) {
			return array( 'ok' => false );
		}
		if ( 'mysqli' === $this->transport_kind && $this->pinned_handle instanceof mysqli ) {
			$tid = (int) $this->pinned_handle->thread_id;
			if ( $tid > 0 && $tid !== $this->connection_id ) {
				return array( 'ok' => false );
			}
		}

		$sql = null !== $lock_name
			? $this->prepare_pinned_sql( 'SELECT CONNECTION_ID() AS cid, @@SESSION.autocommit AS ac, IS_USED_LOCK(%s) AS lock_owner', $lock_name )
			: 'SELECT CONNECTION_ID() AS cid, @@SESSION.autocommit AS ac';
		if ( null === $sql ) {
			return array( 'ok' => false );
		}

		$res = $this->pinned_get_row( $sql );
		if ( ! $res['ok'] || ! is_array( $res['row'] ) ) {
			return array( 'ok' => false );
		}
		if ( $this->parse_positive_db_int( $res['row']['cid'] ?? null ) !== $this->connection_id ) {
			return array( 'ok' => false );
		}
		if ( '1' !== trim( (string) ( $res['row']['ac'] ?? '' ) ) ) {
			return array( 'ok' => false );
		}
		if ( null !== $lock_name && $this->parse_positive_db_int( $res['row']['lock_owner'] ?? null ) !== $this->connection_id ) {
			return array( 'ok' => false );
		}

		return array( 'ok' => true );
	}

	/**
	 * @return array{ok:bool, status?:string, code?:string, message?:string}
	 */
	private function acquire_install_mutex( string $lock_name, int $timeout ): array {
		$sql = $this->prepare_pinned_sql( 'SELECT GET_LOCK(%s, %d)', $lock_name, $timeout );
		if ( null === $sql ) {
			return array(
				'ok'      => false,
				'status'  => 'database_error',
				'code'    => 'installer_mutex_unavailable',
				'message' => 'Failed to prepare installer coordination query.',
			);
		}

		$res = $this->pinned_get_var( $sql );
		if ( ! $res['ok'] || null === $res['value'] ) {
			$disc = ! $res['ok'] && $this->is_disconnect_error( $res['errno'], $res['error'] );
			return array(
				'ok'      => false,
				'status'  => $disc ? 'database_error' : 'blocked',
				'code'    => $disc ? 'connection_lost_before_ddl' : 'installer_mutex_unavailable',
				'message' => 'Database engine did not grant session-pinned GET_LOCK for fresh-install coordination.',
			);
		}
		if ( '0' === (string) $res['value'] || 0 === $res['value'] ) {
			return array(
				'ok'      => false,
				'status'  => 'blocked',
				'code'    => 'concurrent_install_in_progress',
				'message' => 'Another sp_price_history installation is currently in progress.',
			);
		}
		if ( '1' !== (string) $res['value'] && 1 !== $res['value'] ) {
			return array(
				'ok'      => false,
				'status'  => 'blocked',
				'code'    => 'installer_mutex_unavailable',
				'message' => 'Unexpected GET_LOCK response; refusing uncoordinated table installation.',
			);
		}

		$owned = $this->verify_pinned_session_state( $lock_name );
		if ( ! $owned['ok'] ) {
			$this->release_install_mutex_safely( $lock_name );
			return array(
				'ok'      => false,
				'status'  => 'database_error',
				'code'    => 'installer_mutex_unavailable',
				'message' => 'Could not verify ownership of session-pinned GET_LOCK on pinned connection.',
			);
		}

		return array( 'ok' => true );
	}

	private function release_install_mutex_safely( string $lock_name ): void {
		try {
			if ( null !== $this->pinned_handle && '' !== $this->transport_kind ) {
				$sql = $this->prepare_pinned_sql( 'SELECT RELEASE_LOCK(%s)', $lock_name );
				if ( null !== $sql ) {
					$this->execute_on_raw_handle( $this->transport_kind, $this->pinned_handle, $sql );
				}
			}
		} catch ( Throwable $ignored ) {
			// Session-scoped GET_LOCK is automatically released by MySQL/MariaDB if the socket closed.
		}
	}

	/**
	 * @return array{ok:bool, exists:bool}
	 */
	private function check_table_exists_via_wrapper( string $table_name ): array {
		$like = method_exists( $this->db, 'esc_like' ) ? $this->db->esc_like( $table_name ) : addcslashes( $table_name, '_%\\' );
		$sql  = $this->db->prepare( 'SHOW TABLES LIKE %s', $like );
		if ( ! is_string( $sql ) || '' === trim( $sql ) ) {
			return array( 'ok' => false, 'exists' => false );
		}
		$this->reset_wrapper_db_error();
		$val = $this->db->get_var( $sql );
		if ( false === $val || '' !== $this->last_wrapper_db_error() ) {
			return array( 'ok' => false, 'exists' => false );
		}
		return array( 'ok' => true, 'exists' => $val === $table_name );
	}

	/**
	 * @return array{ok:bool, exists:bool}
	 */
	private function check_table_exists_on_pinned( string $table_name ): array {
		$like = addcslashes( $table_name, '_%\\' );
		$sql  = $this->prepare_pinned_sql( 'SHOW TABLES LIKE %s', $like );
		if ( null === $sql ) {
			return array( 'ok' => false, 'exists' => false );
		}
		$res = $this->pinned_get_var( $sql );
		if ( ! $res['ok'] ) {
			return array( 'ok' => false, 'exists' => false );
		}
		return array( 'ok' => true, 'exists' => $res['value'] === $table_name );
	}

	/**
	 * @return array{verified:bool, query_error:bool, inspection:array<string,mixed>}
	 */
	private function verify_table_structure_via_wrapper( string $table_name ): array {
		$like       = method_exists( $this->db, 'esc_like' ) ? $this->db->esc_like( $table_name ) : addcslashes( $table_name, '_%\\' );
		$status_sql = $this->db->prepare( 'SHOW TABLE STATUS LIKE %s', $like );
		if ( ! is_string( $status_sql ) || '' === trim( $status_sql ) ) {
			return array( 'verified' => false, 'query_error' => true, 'inspection' => array() );
		}

		$this->reset_wrapper_db_error();
		$st_row = $this->db->get_row( $status_sql, defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
		if ( false === $st_row || '' !== $this->last_wrapper_db_error() ) {
			return array( 'verified' => false, 'query_error' => true, 'inspection' => array() );
		}

		$this->reset_wrapper_db_error();
		$cr_row = $this->db->get_row( "SHOW CREATE TABLE `{$table_name}`", defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
		if ( false === $cr_row || '' !== $this->last_wrapper_db_error() ) {
			return array( 'verified' => false, 'query_error' => true, 'inspection' => array() );
		}

		$this->reset_wrapper_db_error();
		$col_rows = $this->db->get_results( "SHOW FULL COLUMNS FROM `{$table_name}`", defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
		if ( ! is_array( $col_rows ) || empty( $col_rows ) || '' !== $this->last_wrapper_db_error() ) {
			return array( 'verified' => false, 'query_error' => true, 'inspection' => array() );
		}

		$this->reset_wrapper_db_error();
		$idx_rows = $this->db->get_results( "SHOW INDEX FROM `{$table_name}`", defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
		if ( ! is_array( $idx_rows ) || '' !== $this->last_wrapper_db_error() ) {
			return array( 'verified' => false, 'query_error' => true, 'inspection' => array() );
		}

		return $this->evaluate_table_catalog_metadata(
			is_object( $st_row ) ? get_object_vars( $st_row ) : ( is_array( $st_row ) ? $st_row : array() ),
			is_object( $cr_row ) ? get_object_vars( $cr_row ) : ( is_array( $cr_row ) ? $cr_row : array() ),
			$col_rows,
			$idx_rows
		);
	}

	/**
	 * @return array{verified:bool, query_error:bool, inspection:array<string,mixed>}
	 */
	private function verify_table_structure_on_pinned( string $table_name ): array {
		$like       = addcslashes( $table_name, '_%\\' );
		$status_sql = $this->prepare_pinned_sql( 'SHOW TABLE STATUS LIKE %s', $like );
		if ( null === $status_sql ) {
			return array( 'verified' => false, 'query_error' => true, 'inspection' => array() );
		}

		$st_res  = $this->pinned_get_row( $status_sql );
		$cr_res  = $this->pinned_get_row( "SHOW CREATE TABLE `{$table_name}`" );
		$col_res = $this->pinned_get_results( "SHOW FULL COLUMNS FROM `{$table_name}`" );
		$idx_res = $this->pinned_get_results( "SHOW INDEX FROM `{$table_name}`" );

		if ( ! $st_res['ok'] || ! $cr_res['ok'] || ! $col_res['ok'] || empty( $col_res['rows'] ) || ! $idx_res['ok'] ) {
			return array( 'verified' => false, 'query_error' => true, 'inspection' => array() );
		}

		return $this->evaluate_table_catalog_metadata(
			$st_res['row'] ?? array(),
			$cr_res['row'] ?? array(),
			$col_res['rows'],
			$idx_res['rows']
		);
	}

	/**
	 * Verify observed `InnoDB` engine, `utf8mb4` collation, all 26 columns (including `identity_hash NOT NULL`
	 * and `STORED` generated `active_identity_key`), and all 7 indexes (including non-truncated
	 * `UNIQUE KEY uniq_active_identity_key`).
	 *
	 * @param array<string,mixed> $status_row
	 * @param array<string,mixed> $create_row
	 * @param array<int,mixed>    $col_rows
	 * @param array<int,mixed>    $idx_rows
	 * @return array{verified:bool, query_error:bool, inspection:array<string,mixed>}
	 */
	private function evaluate_table_catalog_metadata(
		array $status_row,
		array $create_row,
		array $col_rows,
		array $idx_rows
	): array {
		$nst     = array_change_key_case( $status_row, CASE_LOWER );
		$ncr     = array_change_key_case( $create_row, CASE_LOWER );
		$cr_vals = array_values( $ncr );
		$ddl     = isset( $ncr['create table'] ) && is_string( $ncr['create table'] )
			? $ncr['create table']
			: ( isset( $cr_vals[1] ) && is_string( $cr_vals[1] ) ? $cr_vals[1] : null );

		$engine    = isset( $nst['engine'] ) && is_string( $nst['engine'] ) && '' !== trim( $nst['engine'] ) ? trim( $nst['engine'] ) : null;
		$collation = isset( $nst['collation'] ) && is_string( $nst['collation'] ) && '' !== trim( $nst['collation'] ) ? trim( $nst['collation'] ) : null;

		if ( null === $engine && is_string( $ddl ) && preg_match( '/\bENGINE\s*=\s*([A-Za-z0-9_]+)/i', $ddl, $em ) ) {
			$engine = $em[1];
		}
		if ( null === $collation && is_string( $ddl ) ) {
			if ( preg_match( '/\bCOLLATE\s*=\s*([A-Za-z0-9_]+)/i', $ddl, $cm ) ) {
				$collation = $cm[1];
			} elseif ( preg_match( '/\b(?:DEFAULT\s+)?(?:CHARACTER\s+SET|CHARSET)\s*=\s*([A-Za-z0-9_]+)/i', $ddl, $chm ) ) {
				$collation = strtolower( $chm[1] );
			}
		}

		$engine_ok    = is_string( $engine ) && 'innodb' === strtolower( $engine );
		$collation_ok = is_string( $collation ) && str_starts_with( strtolower( $collation ), 'utf8mb4' );

		$columns = array();
		foreach ( $col_rows as $cr ) {
			$nc    = array_change_key_case( is_object( $cr ) ? get_object_vars( $cr ) : ( is_array( $cr ) ? $cr : array() ), CASE_LOWER );
			$fname = isset( $nc['field'] ) && is_string( $nc['field'] ) ? trim( $nc['field'] ) : '';
			if ( '' !== $fname ) {
				$columns[ $fname ] = array(
					'type'     => isset( $nc['type'] ) && is_string( $nc['type'] ) ? strtolower( trim( $nc['type'] ) ) : '',
					'nullable' => 'YES' === strtoupper( trim( (string) ( $nc['null'] ?? '' ) ) ),
					'extra'    => isset( $nc['extra'] ) && is_string( $nc['extra'] ) ? strtolower( trim( $nc['extra'] ) ) : '',
				);
			}
		}

		$missing_columns = array();
		$invalid_columns = array();
		foreach ( self::EXPECTED_COLUMNS as $col_name => $rule ) {
			if ( ! isset( $columns[ $col_name ] ) ) {
				$missing_columns[] = $col_name;
				continue;
			}
			$err = $this->check_expected_column( $columns[ $col_name ], $rule );
			if ( null !== $err ) {
				$invalid_columns[ $col_name ] = $err;
			}
		}

		$expr_verified = is_string( $ddl ) && $this->matches_generated_active_key_ddl( $ddl );
		if ( ! $expr_verified && ! isset( $invalid_columns['active_identity_key'] ) && ! in_array( 'active_identity_key', $missing_columns, true ) ) {
			$invalid_columns['active_identity_key'] = 'Could not verify GENERATED ALWAYS AS (IF(is_current = 0, NULL, identity_hash)) STORED expression in SHOW CREATE TABLE.';
		}

		$grouped_idx = array();
		foreach ( $idx_rows as $ir ) {
			$ni    = array_change_key_case( is_object( $ir ) ? get_object_vars( $ir ) : ( is_array( $ir ) ? $ir : array() ), CASE_LOWER );
			$kname = isset( $ni['key_name'] ) && is_string( $ni['key_name'] ) ? trim( $ni['key_name'] ) : '';
			$cname = isset( $ni['column_name'] ) && is_string( $ni['column_name'] ) ? trim( $ni['column_name'] ) : '';
			$seq   = isset( $ni['seq_in_index'] ) ? (int) $ni['seq_in_index'] : 0;
			if ( '' === $kname || '' === $cname || $seq <= 0 ) {
				continue;
			}
			if ( ! isset( $grouped_idx[ $kname ] ) ) {
				$grouped_idx[ $kname ] = array(
					'unique'    => 0 === (int) ( $ni['non_unique'] ?? 1 ),
					'seq_cols'  => array(),
					'seq_parts' => array(),
				);
			}
			$grouped_idx[ $kname ]['seq_cols'][ $seq ]  = $cname;
			$grouped_idx[ $kname ]['seq_parts'][ $seq ] = isset( $ni['sub_part'] ) && null !== $ni['sub_part'] && '' !== (string) $ni['sub_part']
				? (int) $ni['sub_part']
				: null;
		}

		$indexes = array();
		foreach ( $grouped_idx as $kname => $g ) {
			ksort( $g['seq_cols'], SORT_NUMERIC );
			ksort( $g['seq_parts'], SORT_NUMERIC );
			$indexes[ $kname ] = array(
				'unique'    => $g['unique'],
				'columns'   => array_values( $g['seq_cols'] ),
				'sub_parts' => array_values( $g['seq_parts'] ),
			);
		}

		$missing_indexes = array();
		$invalid_indexes = array();
		foreach ( self::EXPECTED_INDEXES as $idx_name => $spec ) {
			if ( ! isset( $indexes[ $idx_name ] ) ) {
				$missing_indexes[] = $idx_name;
				continue;
			}
			$obs          = $indexes[ $idx_name ];
			$has_sub_part = false;
			foreach ( $obs['sub_parts'] as $sp ) {
				if ( null !== $sp ) {
					$has_sub_part = true;
					break;
				}
			}
			if ( $obs['unique'] !== $spec['unique'] || $obs['columns'] !== $spec['columns'] || $has_sub_part ) {
				$invalid_indexes[ $idx_name ] = 'Index uniqueness, column sequence, or non-truncated prefix check did not match specification.';
			}
		}

		// Fail closed: catalog presence alone cannot prove CHECK enforcement on this session.
		// Until a safe, engine-specific verification exists, never certify the structure.
		$check_enforcement_verified = false;
		$verified = $check_enforcement_verified
			&& $engine_ok
			&& $collation_ok
			&& empty( $missing_columns )
			&& empty( $invalid_columns )
			&& $expr_verified
			&& empty( $missing_indexes )
			&& empty( $invalid_indexes );

		return array(
			'verified'    => $verified,
			'query_error' => false,
			'inspection'  => array(
				'check_enforcement_verified'    => $check_enforcement_verified,
				'engine'                        => $engine,
				'collation'                     => $collation,
				'engine_verified'               => $engine_ok,
				'collation_verified'            => $collation_ok,
				'generated_expression_verified' => $expr_verified,
				'unique_active_index_verified'  => isset( $indexes['uniq_active_identity_key'] ) && ! isset( $invalid_indexes['uniq_active_identity_key'] ),
				'missing_columns'               => $missing_columns,
				'invalid_columns'               => $invalid_columns,
				'missing_indexes'               => $missing_indexes,
				'invalid_indexes'               => $invalid_indexes,
			),
		);
	}

	/**
	 * Match MySQL 5.7/8.0/8.4 and MariaDB 10.2+/11.x `SHOW CREATE TABLE` renderings of
	 * `active_identity_key char(64) GENERATED ALWAYS AS (IF(is_current = 0, NULL, identity_hash)) STORED`
	 * (including MySQL 8.0 optional `CHARACTER SET`/`COLLATE` clauses and extra operand parentheses).
	 */
	private function matches_generated_active_key_ddl( string $create_ddl ): bool {
		$norm = (string) preg_replace( '/\s+/', ' ', str_replace( '`', '', $create_ddl ) );
		$rx   = '/\bactive_identity_key\s+char\(64\)'
			. '(?:\s+character\s+set\s+utf8mb4)?'
			. '(?:\s+collate\s+utf8mb4_[a-z0-9_]+)?'
			. '(?:\s+generated\s+always)?\s+as\s*'
			. '\(\s*if\s*\(\s*\(*\s*is_current\s*=\s*0\s*\)*\s*,\s*\(*\s*null\s*\)*\s*,\s*\(*\s*identity_hash\s*\)*\s*\)\s*\)'
			. '\s+(?:stored|persistent)\b/i';
		return 1 === preg_match( $rx, $norm );
	}

	/**
	 * @param array{type:string, nullable:bool, extra:string} $col
	 */
	private function check_expected_column( array $col, string $rule ): ?string {
		$type     = $col['type'];
		$nullable = $col['nullable'];

		if ( str_starts_with( $rule, 'varchar:' ) ) {
			$len = (int) substr( $rule, 8 );
			return ( "varchar({$len})" === $type && ! $nullable ) ? null : "Expected varchar({$len}) NOT NULL, observed {$type}.";
		}
		if ( str_starts_with( $rule, 'char_not_null:' ) ) {
			$len = (int) substr( $rule, 14 );
			return ( "char({$len})" === $type && ! $nullable ) ? null : "Expected char({$len}) NOT NULL, observed {$type}.";
		}
		if ( str_starts_with( $rule, 'decimal:' ) ) {
			$spec = substr( $rule, 8 );
			return ( "decimal({$spec})" === $type && ! $nullable ) ? null : "Expected decimal({$spec}) NOT NULL, observed {$type}.";
		}

		return match ( $rule ) {
			'bigint_pk'               => ( 1 === preg_match( '/^bigint(?:\(\d+\))?\s+unsigned$/i', $type ) && ! $nullable && str_contains( $col['extra'], 'auto_increment' ) ) ? null : "Expected bigint unsigned NOT NULL auto_increment, observed {$type}.",
			'bigint_unsigned'         => ( 1 === preg_match( '/^bigint(?:\(\d+\))?\s+unsigned$/i', $type ) && ! $nullable ) ? null : "Expected bigint unsigned NOT NULL, observed {$type}.",
			'bigint_nullable'         => ( 1 === preg_match( '/^bigint(?:\(\d+\))?\s+unsigned$/i', $type ) && $nullable ) ? null : "Expected nullable bigint unsigned, observed {$type}.",
			'int_unsigned'            => ( 1 === preg_match( '/^int(?:\(\d+\))?\s+unsigned$/i', $type ) && ! $nullable ) ? null : "Expected int unsigned NOT NULL, observed {$type}.",
			'smallint_unsigned'       => ( 1 === preg_match( '/^smallint(?:\(\d+\))?\s+unsigned$/i', $type ) && ! $nullable ) ? null : "Expected smallint unsigned NOT NULL, observed {$type}.",
			'tinyint_flag'            => ( 1 === preg_match( '/^tinyint(?:\(\d+\))?\s+unsigned$/i', $type ) && ! $nullable ) ? null : "Expected tinyint unsigned NOT NULL, observed {$type}.",
			'text_full'               => ( 'text' === $type && ! $nullable ) ? null : "Expected text NOT NULL, observed {$type}.",
			'longtext_nullable'       => ( 'longtext' === $type && $nullable ) ? null : "Expected nullable longtext, observed {$type}.",
			'datetime_not_null'       => ( 'datetime' === $type && ! $nullable ) ? null : "Expected datetime NOT NULL, observed {$type}.",
			'datetime_nullable'       => ( 'datetime' === $type && $nullable ) ? null : "Expected nullable datetime, observed {$type}.",
			'generated_stored_char64' => ( 'char(64)' === $type && $nullable && ( str_contains( $col['extra'], 'stored' ) || str_contains( $col['extra'], 'persistent' ) ) )
				? null
				: "Expected nullable STORED generated char(64), observed {$type} ({$col['extra']}).",
			default                   => 'Unknown column rule.',
		};
	}

	/**
	 * @return array{status:string, code:string, message:string}
	 */
	private function classify_create_error( int $errno, string $raw_error ): array {
		if ( in_array( $errno, array( 1044, 1045, 1142, 1143, 1227 ), true ) || false !== stripos( $raw_error, 'command denied' ) || false !== stripos( $raw_error, 'access denied' ) ) {
			return array(
				'status'  => 'unsupported',
				'code'    => 'insufficient_create_privileges',
				'message' => 'Database user lacks CREATE or INDEX privileges required to install sp_price_history.',
			);
		}
		if (
			in_array( $errno, array( 1064, 1286, 1478, 1901, 3105, 3106, 3107, 3108, 3109 ), true )
			|| false !== stripos( $raw_error, 'generated column' )
			|| false !== stripos( $raw_error, 'virtual column' )
			|| false !== stripos( $raw_error, 'storage engine' )
			|| false !== stripos( $raw_error, 'syntax' )
		) {
			return array(
				'status'  => 'unsupported',
				'code'    => 'unsupported_generated_column_or_engine',
				'message' => 'Database server rejected InnoDB STORED generated column or UNIQUE index on generated column.',
			);
		}
		return array(
			'status'  => 'failed',
			'code'    => 'create_table_failed',
			'message' => 'Database engine rejected the CREATE TABLE statement for sp_price_history.',
		);
	}

	private function is_wrapper_aligned(): bool {
		if ( ! $this->uses_wrapper_dbh ) {
			return null !== $this->pinned_handle;
		}
		$current = ( property_exists( $this->db, 'dbh' ) || isset( $this->db->dbh ) ) ? ( $this->db->dbh ?? null ) : null;
		return is_object( $current ) && $current === $this->pinned_handle;
	}

	/**
	 * @param mixed ...$args
	 */
	private function prepare_pinned_sql( string $query, ...$args ): ?string {
		if ( null === $this->pinned_handle || '' === $this->transport_kind ) {
			return null;
		}
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = array_values( $args[0] );
		}
		if ( 'custom_driver' === $this->transport_kind && $this->pinned_handle instanceof SP_Price_History_Pinned_Driver ) {
			return $this->pinned_handle->prepare_pinned( $query, ...$args );
		}

		$idx    = 0;
		$total  = count( $args );
		$failed = false;

		$prepared = preg_replace_callback(
			'/%(?:%|d|s|[^%ds]?)/',
			function ( array $m ) use ( $args, $total, &$idx, &$failed ): string {
				$tok = $m[0];
				if ( '%%' === $tok ) {
					return '%';
				}
				if ( ( '%d' !== $tok && '%s' !== $tok ) || $idx >= $total ) {
					$failed = true;
					return '';
				}
				$val = $args[ $idx++ ];
				if ( is_array( $val ) || is_object( $val ) || null === $val ) {
					$failed = true;
					return '';
				}
				if ( '%d' === $tok ) {
					if ( is_bool( $val ) || ( ! is_int( $val ) && ( ! is_string( $val ) || 1 !== preg_match( '/^-?[0-9]+$/D', trim( $val ) ) ) ) ) {
						$failed = true;
						return '';
					}
					return sprintf( '%d', (int) $val );
				}
				$quoted = $this->quote_pinned_string( (string) $val );
				if ( null === $quoted ) {
					$failed = true;
					return '';
				}
				return $quoted;
			},
			$query
		);

		return ( ! $failed && is_string( $prepared ) && $idx === $total ) ? $prepared : null;
	}

	private function quote_pinned_string( string $raw ): ?string {
		try {
			if ( 'mysqli' === $this->transport_kind && $this->pinned_handle instanceof mysqli ) {
				return "'" . $this->pinned_handle->real_escape_string( $raw ) . "'";
			}
			if ( 'pdo_mysql' === $this->transport_kind && $this->pinned_handle instanceof PDO ) {
				$quoted = $this->pinned_handle->quote( $raw, PDO::PARAM_STR );
				return is_string( $quoted ) ? $quoted : null;
			}
		} catch ( Throwable $e ) {
			return null;
		}
		return null;
	}

	/**
	 * @return array{ok:bool, rows:array<int,array<string,mixed>>, affected_rows:int, errno:int, error:string}
	 */
	private function pinned_execute( string $sql ): array {
		if ( null === $this->pinned_handle || '' === $this->transport_kind ) {
			return array( 'ok' => false, 'rows' => array(), 'affected_rows' => 0, 'errno' => 2006, 'error' => 'Pinned handle not initialized.' );
		}
		$this->reset_wrapper_db_error();
		return $this->execute_on_raw_handle( $this->transport_kind, $this->pinned_handle, $sql );
	}

	/**
	 * @return array{ok:bool, rows:array<int,array<string,mixed>>, affected_rows:int, errno:int, error:string}
	 */
	private function execute_on_raw_handle( string $kind, object $handle, string $sql ): array {
		if ( 'custom_driver' === $kind && $handle instanceof SP_Price_History_Pinned_Driver ) {
			try {
				$raw = $handle->execute_pinned( $sql );
			} catch ( Throwable $e ) {
				return array( 'ok' => false, 'rows' => array(), 'affected_rows' => 0, 'errno' => (int) $e->getCode(), 'error' => 'Pinned driver exception.' );
			}
			$rows = array();
			if ( isset( $raw['rows'] ) && is_array( $raw['rows'] ) ) {
				foreach ( $raw['rows'] as $r ) {
					$rows[] = is_object( $r ) ? get_object_vars( $r ) : ( is_array( $r ) ? $r : array() );
				}
			}
			return array(
				'ok'            => ! empty( $raw['ok'] ),
				'rows'          => $rows,
				'affected_rows' => isset( $raw['affected_rows'] ) ? (int) $raw['affected_rows'] : count( $rows ),
				'errno'         => isset( $raw['errno'] ) ? (int) $raw['errno'] : 0,
				'error'         => isset( $raw['error'] ) && is_string( $raw['error'] ) ? $raw['error'] : '',
			);
		}

		if ( 'mysqli' === $kind && $handle instanceof mysqli ) {
			try {
				$res = $handle->query( $sql, MYSQLI_STORE_RESULT );
			} catch ( Throwable $e ) {
				$errno = 0 !== (int) $e->getCode() ? (int) $e->getCode() : (int) $handle->errno;
				return array( 'ok' => false, 'rows' => array(), 'affected_rows' => 0, 'errno' => 0 !== $errno ? $errno : 2006, 'error' => $e->getMessage() );
			}

			if ( false === $res ) {
				$errno = (int) $handle->errno;
				$err   = (string) $handle->error;
				return array(
					'ok'            => false,
					'rows'          => array(),
					'affected_rows' => 0,
					'errno'         => ( 0 === $errno && '' === trim( $err ) ) ? 2006 : $errno,
					'error'         => '' !== trim( $err ) ? $err : 'MySQL connection closed or query failed.',
				);
			}

			$rows = array();
			if ( $res instanceof mysqli_result ) {
				$fetched = $res->fetch_all( MYSQLI_ASSOC );
				$res->free();
				$rows     = is_array( $fetched ) ? $fetched : array();
				$affected = count( $rows );
			} else {
				$affected = (int) $handle->affected_rows;
			}

			while ( $handle->more_results() ) {
				$handle->next_result();
				$extra = $handle->store_result();
				if ( $extra instanceof mysqli_result ) {
					$extra->free();
				}
			}

			return array( 'ok' => true, 'rows' => $rows, 'affected_rows' => $affected, 'errno' => 0, 'error' => '' );
		}

		if ( 'pdo_mysql' === $kind && $handle instanceof PDO ) {
			$is_row_query = 1 === preg_match( '/^\s*(?:SELECT|SHOW|DESCRIBE|DESC|EXPLAIN)\b/i', $sql );
			try {
				if ( $is_row_query ) {
					$stmt = $handle->query( $sql );
					if ( false === $stmt ) {
						$info = $handle->errorInfo();
						return array( 'ok' => false, 'rows' => array(), 'affected_rows' => 0, 'errno' => isset( $info[1] ) ? (int) $info[1] : 2006, 'error' => isset( $info[2] ) && is_string( $info[2] ) ? $info[2] : 'PDO query failed.' );
					}
					$fetched = $stmt->fetchAll( PDO::FETCH_ASSOC );
					$stmt->closeCursor();
					$rows = is_array( $fetched ) ? $fetched : array();
					return array( 'ok' => true, 'rows' => $rows, 'affected_rows' => count( $rows ), 'errno' => 0, 'error' => '' );
				}

				$affected = $handle->exec( $sql );
				if ( false === $affected ) {
					$info = $handle->errorInfo();
					return array( 'ok' => false, 'rows' => array(), 'affected_rows' => 0, 'errno' => isset( $info[1] ) ? (int) $info[1] : 2006, 'error' => isset( $info[2] ) && is_string( $info[2] ) ? $info[2] : 'PDO exec failed.' );
				}
				return array( 'ok' => true, 'rows' => array(), 'affected_rows' => (int) $affected, 'errno' => 0, 'error' => '' );
			} catch ( Throwable $e ) {
				$errno = ( $e instanceof PDOException && is_array( $e->errorInfo ) && isset( $e->errorInfo[1] ) )
					? (int) $e->errorInfo[1]
					: (int) $e->getCode();
				return array( 'ok' => false, 'rows' => array(), 'affected_rows' => 0, 'errno' => 0 !== $errno ? $errno : 2006, 'error' => $e->getMessage() );
			}
		}

		return array( 'ok' => false, 'rows' => array(), 'affected_rows' => 0, 'errno' => 2006, 'error' => 'Unsupported pinned handle.' );
	}

	/**
	 * @return array{ok:bool, value:mixed, errno:int, error:string}
	 */
	private function pinned_get_var( string $sql ): array {
		$res = $this->pinned_execute( $sql );
		if ( ! $res['ok'] ) {
			return array( 'ok' => false, 'value' => null, 'errno' => $res['errno'], 'error' => $res['error'] );
		}
		if ( empty( $res['rows'] ) || empty( $res['rows'][0] ) ) {
			return array( 'ok' => true, 'value' => null, 'errno' => 0, 'error' => '' );
		}
		$first = $res['rows'][0];
		return array( 'ok' => true, 'value' => reset( $first ), 'errno' => 0, 'error' => '' );
	}

	/**
	 * @return array{ok:bool, row:?array<string,mixed>, errno:int, error:string}
	 */
	private function pinned_get_row( string $sql ): array {
		$res = $this->pinned_execute( $sql );
		return array( 'ok' => $res['ok'], 'row' => $res['ok'] ? ( $res['rows'][0] ?? null ) : null, 'errno' => $res['errno'], 'error' => $res['error'] );
	}

	/**
	 * @return array{ok:bool, rows:array<int,array<string,mixed>>, errno:int, error:string}
	 */
	private function pinned_get_results( string $sql ): array {
		$res = $this->pinned_execute( $sql );
		return array( 'ok' => $res['ok'], 'rows' => $res['ok'] ? $res['rows'] : array(), 'errno' => $res['errno'], 'error' => $res['error'] );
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

	private function is_disconnect_error( int $errno, string $raw_error ): bool {
		if ( in_array( $errno, array( 2002, 2003, 2006, 2013, 2026, 2055, 4031 ), true ) ) {
			return true;
		}
		return false !== stripos( $raw_error, 'server has gone away' )
			|| false !== stripos( $raw_error, 'lost connection' )
			|| false !== stripos( $raw_error, 'connection was killed' )
			|| false !== stripos( $raw_error, 'broken pipe' )
			|| false !== stripos( $raw_error, 'connection closed' )
			|| false !== stripos( $raw_error, 'already closed' );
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

	private function reset_wrapper_db_error(): void {
		if ( property_exists( $this->db, 'last_error' ) || isset( $this->db->last_error ) ) {
			$this->db->last_error = '';
		}
	}

	private function last_wrapper_db_error(): string {
		return isset( $this->db->last_error ) && is_string( $this->db->last_error ) ? trim( $this->db->last_error ) : '';
	}

	/**
	 * @param array<string,mixed>|null $inspection
	 * @return array<string,mixed>
	 */
	private function build_response(
		bool $ok,
		string $mode,
		string $status,
		?string $code,
		string $message,
		string $table_name,
		?string $sql,
		bool $table_exists,
		bool $created_table,
		bool $structure_verified,
		?array $inspection
	): array {
		return array(
			'ok'                 => $ok,
			'mode'               => $mode,
			'status'             => $status,
			'code'               => $code,
			'message'            => $message,
			'table_name'         => $table_name,
			'table_exists'       => $table_exists,
			'created_table'      => $created_table,
			'structure_verified' => $structure_verified,
			'pinned_driver'      => '' !== $this->transport_kind ? $this->transport_kind : null,
			'sql'                => $sql,
			'inspection'         => $inspection,
		);
	}
}

if ( ! function_exists( 'sp_price_history_fresh_install' ) ) {
	/**
	 * Explicit functional entrypoint for `SP_Price_History_Fresh_Installer::run()`.
	 *
	 * @param array<string,mixed> $args Optional `db`, `prefix`, `charset_collate`, `mode` (`'dry_run'|'install'`), `dry_run` (`bool`), `lock_timeout`.
	 * @return array<string,mixed>
	 */
	function sp_price_history_fresh_install( array $args = array() ): array {
		$db      = isset( $args['db'] ) && is_object( $args['db'] ) ? $args['db'] : null;
		$prefix  = isset( $args['prefix'] ) && is_string( $args['prefix'] ) ? $args['prefix'] : null;
		$charset = isset( $args['charset_collate'] ) && is_string( $args['charset_collate'] ) ? $args['charset_collate'] : null;

		$options = $args;
		unset( $options['db'], $options['prefix'] );

		$installer = new SP_Price_History_Fresh_Installer( $db, $prefix, $charset );
		return $installer->run( $options );
	}
}
