<?php
/**
 * Soodpaz Phase 7.2C — Read-Only Approved Price History Repository.
 *
 * Target path: theme/inc/price-history-reader.php
 *
 * Read-only repository for `sp_price_history` providing:
 * - Exact-identity lookup of the current approved variant reference price or per-brand price,
 *   reporting an explicit conflict if multiple current rows exist for the same identity.
 * - Deterministic bounded keyset pagination over approved price history filtered by
 *   ingredient, full untruncated `compatibility_key`, `price_scope`, brand, and `geographic_scope`.
 * - Strict separation between reference and brand scopes and between geographic scopes,
 *   never inferring or falling back from unknown or omitted cities.
 * - Exact `DECIMAL(16,2)` and UTC `DATETIME` preservation without float conversion.
 * - Customer-safe public projections free of store, source, URL, reviewer, hash, or audit details.
 *
 * @package Soodpaz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'sp_price_schema_tables' ) && file_exists( __DIR__ . '/price-schema.php' ) ) {
	require_once __DIR__ . '/price-schema.php';
}

final class SP_Price_History_Reader {

	public const DEFAULT_PAGE_SIZE = 50;
	public const MAX_PAGE_SIZE     = 250;

	private const ALLOWED_SCOPES     = array( 'reference', 'brand' );
	private const ALLOWED_CONFIDENCE = array( 'high', 'medium', 'low' );
	private const MAX_AUDIT_BYTES    = 262144;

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

	private const INVALID_GEO_TOKENS = array(
		'',
		'unknown',
		'unverified',
		'any',
		'all',
		'*',
		'default',
		'national',
		'iran',
		'none',
		'null',
		'n/a',
		'na',
		'mixed',
		'conflict',
		'auto',
		'city',
		'other',
		'misc',
	);

	/**
	 * Known Persian city names mapped deterministically to canonical lowercase city slugs.
	 * Unrecognized non-ASCII or placeholder city strings are rejected rather than inferred.
	 *
	 * @var array<string,string>
	 */
	private const PERSIAN_CITY_MAP = array(
		'تهران'      => 'tehran',
		'کرج'        => 'karaj',
		'اصفهان'     => 'isfahan',
		'مشهد'       => 'mashhad',
		'شیراز'      => 'shiraz',
		'تبریز'      => 'tabriz',
		'قم'         => 'qom',
		'اهواز'      => 'ahvaz',
		'رشت'        => 'rasht',
		'یزد'        => 'yazd',
		'کرمان'      => 'kerman',
		'همدان'      => 'hamedan',
		'ساری'       => 'sari',
		'ارومیه'     => 'urmia',
		'زاهدان'     => 'zahedan',
		'کرمانشاه'   => 'kermanshah',
		'اردبیل'     => 'ardabil',
		'بندرعباس'   => 'bandar_abbas',
		'اراک'       => 'arak',
		'زنجان'      => 'zanjan',
		'سنندج'      => 'sanandaj',
		'قزوین'      => 'qazvin',
		'خرم‌آباد'   => 'khorramabad',
		'خرم اباد'   => 'khorramabad',
		'گرگان'      => 'gorgan',
		'بجنورد'     => 'bojnurd',
		'بوشهر'      => 'bushehr',
		'بیرجند'     => 'birjand',
		'ایلام'      => 'ilam',
		'شهرکرد'     => 'shahrekord',
		'یاسوج'      => 'yasuj',
		'سمنان'      => 'semnan',
	);

	private const SELECT_COLUMNS = 'id, proposal_id, run_id, price_scope, ingredient_key, brand_id, brand_name, variant_id, compatibility_key, compatibility_hash, variant_name_fa, geographic_scope, unit, approved_price, approval_source, confidence, sample_count, source_count, is_current, approved_by, observed_at_utc, effective_from_utc, superseded_at_utc, audit_json';

	private object $db;
	private ?string $prefix_override;
	private int $default_page_size;

	public function __construct(
		?object $db = null,
		?string $prefix_override = null,
		int $default_page_size = self::DEFAULT_PAGE_SIZE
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

		$this->db                = $resolved;
		$this->prefix_override   = $prefix_override;
		$this->default_page_size = $default_page_size;
	}

	/**
	 * Retrieve the single current approved variant reference price for an exact identity.
	 *
	 * @param string              $ingredient_key    Canonical Soodpaz ingredient key.
	 * @param string              $compatibility_key Full untruncated variant compatibility key.
	 * @param string              $geographic_scope  Explicit `'unspecified'` or canonical city.
	 * @param array<string,mixed> $options           Optional `ingredients` catalog override.
	 * @return array<string,mixed>
	 */
	public function get_current_reference_price(
		string $ingredient_key,
		string $compatibility_key,
		string $geographic_scope,
		array $options = array()
	): array {
		if ( isset( $options['price_scope'] ) && 'reference' !== $options['price_scope'] ) {
			return $this->current_error( 'conflicting_price_scope', 'Options price_scope conflicts with reference lookup.', null );
		}
		if ( isset( $options['brand_id'] ) && '' !== trim( (string) $options['brand_id'] ) ) {
			return $this->current_error( 'brand_not_allowed_for_reference_scope', 'Reference price lookups cannot specify a brand_id.', null );
		}

		return $this->get_current_price(
			array(
				'price_scope'       => 'reference',
				'ingredient_key'    => $ingredient_key,
				'compatibility_key' => $compatibility_key,
				'brand_id'          => '',
				'geographic_scope'  => $geographic_scope,
			),
			$options
		);
	}

	/**
	 * Retrieve the single current approved brand price for an exact identity.
	 *
	 * @param string              $ingredient_key    Canonical Soodpaz ingredient key.
	 * @param string              $compatibility_key Full untruncated variant compatibility key.
	 * @param string              $brand_id          Canonical brand identifier.
	 * @param string              $geographic_scope  Explicit `'unspecified'` or canonical city.
	 * @param array<string,mixed> $options           Optional `ingredients` catalog override.
	 * @return array<string,mixed>
	 */
	public function get_current_brand_price(
		string $ingredient_key,
		string $compatibility_key,
		string $brand_id,
		string $geographic_scope,
		array $options = array()
	): array {
		if ( isset( $options['price_scope'] ) && 'brand' !== $options['price_scope'] ) {
			return $this->current_error( 'conflicting_price_scope', 'Options price_scope conflicts with brand lookup.', null );
		}

		return $this->get_current_price(
			array(
				'price_scope'       => 'brand',
				'ingredient_key'    => $ingredient_key,
				'compatibility_key' => $compatibility_key,
				'brand_id'          => $brand_id,
				'geographic_scope'  => $geographic_scope,
			),
			$options
		);
	}

	/**
	 * Retrieve the current approved price (`is_current = 1`) for an exact 5-part identity:
	 * `(price_scope, ingredient_key, compatibility_key, brand_id, geographic_scope)`.
	 *
	 * Reports `status => 'conflict'` (`code => 'multiple_current_prices_conflict'`) if more than
	 * one current row exists for the same identity rather than choosing one silently.
	 *
	 * @param array<string,mixed> $identity Exact identity filter map.
	 * @param array<string,mixed> $options  Optional `ingredients` catalog override.
	 * @return array<string,mixed>
	 */
	public function get_current_price( array $identity, array $options = array() ): array {
		if ( ! $this->schema_helpers_ready() ) {
			return $this->current_error( 'missing_schema_helpers', 'Required price-schema.php helper functions are not loaded.', null );
		}

		$history_table = $this->resolve_history_table();
		if ( null === $history_table ) {
			return $this->current_error( 'invalid_table_schema', 'Could not resolve validated price history table name.', null );
		}

		$opt_check = $this->validate_reader_options( $options, false );
		if ( ! $opt_check['ok'] ) {
			return $this->current_error( $opt_check['code'], $opt_check['message'], null );
		}
		$catalog = $opt_check['catalog'];

		$id_check = $this->validate_exact_identity( $identity, $catalog );
		if ( ! $id_check['ok'] ) {
			return $this->current_error( $id_check['code'], $id_check['message'], null );
		}
		$norm_id = $id_check['identity'];

		$cols = self::SELECT_COLUMNS;
		$this->reset_db_error();
		$sql = $this->db->prepare(
			"SELECT {$cols} FROM {$history_table} WHERE is_current = 1 AND price_scope = %s AND ingredient_key = %s AND compatibility_hash = %s AND compatibility_key = %s AND brand_id = %s AND geographic_scope = %s ORDER BY effective_from_utc DESC, id DESC LIMIT 2",
			$norm_id['price_scope'],
			$norm_id['ingredient_key'],
			$norm_id['compatibility_hash'],
			$norm_id['compatibility_key'],
			$norm_id['brand_id'],
			$norm_id['geographic_scope']
		);
		if ( ! is_string( $sql ) || '' === trim( $sql ) ) {
			return $this->current_error( 'database_error', 'Failed to prepare current approved price query.', $this->public_identity_filter( $norm_id ) );
		}

		$raw_rows = $this->db->get_results( $sql, defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
		if ( ! is_array( $raw_rows ) || '' !== $this->last_db_error() ) {
			return $this->current_error( 'database_error', 'Database error while reading current approved price.', $this->public_identity_filter( $norm_id ) );
		}

		$public_filter = $this->public_identity_filter( $norm_id );

		if ( empty( $raw_rows ) ) {
			return array(
				'ok'                => false,
				'status'            => 'not_found',
				'code'              => 'current_price_not_found',
				'message'           => 'No current approved price exists for the requested identity.',
				'identity'          => $public_filter,
				'record'            => null,
				'public_projection' => null,
			);
		}

		$hydrated_records = array();
		foreach ( $raw_rows as $raw_row ) {
			if ( is_object( $raw_row ) ) {
				$raw_row = get_object_vars( $raw_row );
			}
			if ( ! is_array( $raw_row ) ) {
				return $this->current_error( 'malformed_stored_record', 'Database returned a non-array price history row.', $public_filter );
			}
			$hydrated = $this->hydrate_history_row( $raw_row, $norm_id, true, $catalog );
			if ( ! $hydrated['ok'] ) {
				return $this->current_error( $hydrated['code'], $hydrated['message'], $public_filter );
			}
			$hydrated_records[] = $hydrated;
		}

		if ( count( $hydrated_records ) > 1 ) {
			return array(
				'ok'                => false,
				'status'            => 'conflict',
				'code'              => 'multiple_current_prices_conflict',
				'message'           => 'Multiple current approved prices exist for the same identity; refusing to select one silently.',
				'identity'          => $public_filter,
				'record'            => null,
				'public_projection' => null,
			);
		}

		$only = $hydrated_records[0];

		return array(
			'ok'                => true,
			'status'            => 'found',
			'code'              => null,
			'message'           => 'Current approved price retrieved.',
			'identity'          => $public_filter,
			'record'            => $only['record'],
			'public_projection' => $only['public_projection'],
		);
	}

	/**
	 * Retrieve deterministically paginated approved reference-price history for an exact variant and geographic scope.
	 *
	 * @param string              $ingredient_key    Canonical Soodpaz ingredient key.
	 * @param string              $compatibility_key Full untruncated variant compatibility key.
	 * @param string              $geographic_scope  Explicit `'unspecified'` or canonical city.
	 * @param array<string,mixed> $args              Optional pagination & filter options (`page_size`/`limit`, `order`, `cursor`, `after_id`, `before_id`, `is_current`, `ingredients`).
	 * @return array<string,mixed>
	 */
	public function get_reference_history(
		string $ingredient_key,
		string $compatibility_key,
		string $geographic_scope,
		array $args = array()
	): array {
		if ( isset( $args['price_scope'] ) && 'reference' !== $args['price_scope'] ) {
			return $this->history_error( 'conflicting_price_scope', 'Arguments price_scope conflicts with reference history query.', null );
		}
		if ( isset( $args['brand_id'] ) && '' !== trim( (string) $args['brand_id'] ) ) {
			return $this->history_error( 'brand_not_allowed_for_reference_scope', 'Reference price history cannot filter by brand_id.', null );
		}

		$query                      = $args;
		$query['price_scope']       = 'reference';
		$query['ingredient_key']    = $ingredient_key;
		$query['compatibility_key'] = $compatibility_key;
		$query['brand_id']          = '';
		$query['geographic_scope']  = $geographic_scope;

		return $this->get_history( $query );
	}

	/**
	 * Retrieve deterministically paginated approved brand-price history for an exact variant, brand, and geographic scope.
	 *
	 * @param string              $ingredient_key    Canonical Soodpaz ingredient key.
	 * @param string              $compatibility_key Full untruncated variant compatibility key.
	 * @param string              $brand_id          Canonical brand identifier.
	 * @param string              $geographic_scope  Explicit `'unspecified'` or canonical city.
	 * @param array<string,mixed> $args              Optional pagination & filter options (`page_size`/`limit`, `order`, `cursor`, `after_id`, `before_id`, `is_current`, `ingredients`).
	 * @return array<string,mixed>
	 */
	public function get_brand_history(
		string $ingredient_key,
		string $compatibility_key,
		string $brand_id,
		string $geographic_scope,
		array $args = array()
	): array {
		if ( isset( $args['price_scope'] ) && 'brand' !== $args['price_scope'] ) {
			return $this->history_error( 'conflicting_price_scope', 'Arguments price_scope conflicts with brand history query.', null );
		}
		if ( isset( $args['brand_id'] ) && is_string( $args['brand_id'] ) && trim( $args['brand_id'] ) !== trim( $brand_id ) ) {
			return $this->history_error( 'conflicting_brand_id', 'Arguments brand_id conflicts with brand_id parameter.', null );
		}

		$query                      = $args;
		$query['price_scope']       = 'brand';
		$query['ingredient_key']    = $ingredient_key;
		$query['compatibility_key'] = $compatibility_key;
		$query['brand_id']          = $brand_id;
		$query['geographic_scope']  = $geographic_scope;

		return $this->get_history( $query );
	}

	/**
	 * Retrieve approved price history for an exact `(price_scope, ingredient_key, compatibility_key, brand_id, geographic_scope)`
	 * identity using deterministic bounded keyset pagination.
	 *
	 * Supports:
	 * - Composite timeline keyset pagination (`ORDER BY effective_from_utc DESC, id DESC` by default, or `ASC, id ASC` when `'order' => 'asc'`)
	 *   via `'cursor' => ['effective_from_utc' => 'YYYY-MM-DD HH:MM:SS', 'id' => int]`.
	 * - Primary-key ID keyset pagination via `'after_id' => int` (`ORDER BY id ASC`) or `'before_id' => int` (`ORDER BY id DESC`).
	 * - Optional boolean `'is_current'` filter (`true` or `false`).
	 * - Automatic detection of conflicting multiple `is_current = 1` rows on the queried identity.
	 *
	 * @param array<string,mixed> $query Identity and pagination parameters.
	 * @return array<string,mixed>
	 */
	public function get_history( array $query ): array {
		if ( ! $this->schema_helpers_ready() ) {
			return $this->history_error( 'missing_schema_helpers', 'Required price-schema.php helper functions are not loaded.', null );
		}

		$history_table = $this->resolve_history_table();
		if ( null === $history_table ) {
			return $this->history_error( 'invalid_table_schema', 'Could not resolve validated price history table name.', null );
		}

		$opt_check = $this->validate_reader_options( $query, true );
		if ( ! $opt_check['ok'] ) {
			return $this->history_error( $opt_check['code'], $opt_check['message'], null );
		}
		$catalog = $opt_check['catalog'];

		$id_check = $this->validate_exact_identity( $query, $catalog );
		if ( ! $id_check['ok'] ) {
			return $this->history_error( $id_check['code'], $id_check['message'], null );
		}
		$norm_id       = $id_check['identity'];
		$public_filter = $this->public_identity_filter( $norm_id );

		$is_current_filter = null;
		if ( array_key_exists( 'is_current', $query ) && null !== $query['is_current'] ) {
			if ( ! is_bool( $query['is_current'] ) ) {
				return $this->history_error( 'invalid_is_current_filter', 'is_current filter must be an explicit boolean when supplied.', $public_filter );
			}
			$is_current_filter = $query['is_current'];
			$public_filter['is_current'] = $is_current_filter;
		}

		$page_size = $this->resolve_page_size( $query );
		if ( null === $page_size ) {
			return $this->history_error( 'invalid_page_size', 'Page size must be an integer between 1 and ' . self::MAX_PAGE_SIZE . '.', $public_filter );
		}

		$keyset = $this->resolve_keyset_plan( $query );
		if ( ! $keyset['ok'] ) {
			return $this->history_error( $keyset['code'], $keyset['message'], $public_filter, $page_size );
		}

		$fetch_limit = $page_size + 1;
		$sql         = $this->prepare_history_select( $history_table, $norm_id, $is_current_filter, $keyset, $fetch_limit );
		if ( null === $sql ) {
			return $this->history_error( 'database_error', 'Failed to prepare price history query.', $public_filter, $page_size );
		}

		$this->reset_db_error();
		$raw_rows = $this->db->get_results( $sql, defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
		if ( ! is_array( $raw_rows ) || '' !== $this->last_db_error() ) {
			return $this->history_error( 'database_error', 'Database error while retrieving price history.', $public_filter, $page_size );
		}

		$has_more  = count( $raw_rows ) > $page_size;
		$page_rows = $has_more ? array_slice( $raw_rows, 0, $page_size ) : $raw_rows;
		unset( $raw_rows );

		$records            = array();
		$public_projections = array();
		$prev_id            = $keyset['cursor_id'];
		$prev_eff           = $keyset['cursor_effective_from_utc'];
		$current_seen_count = 0;

		foreach ( $page_rows as $raw_row ) {
			if ( is_object( $raw_row ) ) {
				$raw_row = get_object_vars( $raw_row );
			}
			if ( ! is_array( $raw_row ) ) {
				return $this->history_error( 'malformed_stored_record', 'Database returned a non-array price history row.', $public_filter, $page_size );
			}

			$hydrated = $this->hydrate_history_row( $raw_row, $norm_id, $is_current_filter, $catalog );
			if ( ! $hydrated['ok'] ) {
				return $this->history_error( $hydrated['code'], $hydrated['message'], $public_filter, $page_size );
			}

			$rec = $hydrated['record'];
			if ( ! $this->verify_keyset_monotonicity( $keyset['mode'], $rec['effective_from_utc'], $rec['id'], $prev_eff, $prev_id ) ) {
				return $this->history_error( 'non_monotonic_keyset_order', 'Database rows violated deterministic keyset pagination ordering.', $public_filter, $page_size );
			}

			if ( $rec['is_current'] ) {
				$current_seen_count++;
				if ( $current_seen_count > 1 ) {
					return array(
						'ok'                 => false,
						'status'             => 'conflict',
						'code'               => 'multiple_current_prices_conflict',
						'message'            => 'Multiple current approved prices exist for the same identity; refusing to return conflicted state.',
						'is_complete'        => false,
						'filters'            => $public_filter,
						'records'            => array(),
						'public_projections' => array(),
						'pagination'         => $this->build_pagination_block( $keyset, $page_size, 0, false, null, null ),
					);
				}
			}

			$prev_id              = $rec['id'];
			$prev_eff             = $rec['effective_from_utc'];
			$records[]            = $rec;
			$public_projections[] = $hydrated['public_projection'];
		}

		// When exactly 1 current row appeared on this page, verify no second current row exists outside the page slice.
		if ( 1 === $current_seen_count && ( $has_more || null !== $keyset['cursor_id'] ) ) {
			$conflict = $this->has_conflicting_current_rows_in_db( $history_table, $norm_id );
			if ( null === $conflict ) {
				return $this->history_error( 'database_error', 'Could not verify current prices.', $public_filter, $page_size );
			}
			if ( $conflict ) {
				return array(
					'ok'                 => false,
					'status'             => 'conflict',
					'code'               => 'multiple_current_prices_conflict',
					'message'            => 'Multiple current approved prices exist for the same identity; refusing to return conflicted state.',
					'is_complete'        => false,
					'filters'            => $public_filter,
					'records'            => array(),
					'public_projections' => array(),
					'pagination'         => $this->build_pagination_block( $keyset, $page_size, 0, false, null, null ),
				);
			}
		}

		$returned = count( $records );
		$last_id  = $returned > 0 ? $prev_id : null;
		$last_eff = $returned > 0 ? $prev_eff : null;

		return array(
			'ok'                 => true,
			'status'             => 'ok',
			'code'               => null,
			'message'            => 'Approved price history retrieved.',
			'is_complete'        => ! $has_more,
			'filters'            => $public_filter,
			'records'            => $records,
			'public_projections' => $public_projections,
			'pagination'         => $this->build_pagination_block( $keyset, $page_size, $returned, $has_more, $last_id, $last_eff ),
		);
	}

	/**
	 * Produce a validated public projection of an approved history row with all store, source,
	 * URL, reviewer, hash, run, proposal, and audit metadata excluded.
	 *
	 * @param array<string,mixed> $row Hydrated or raw history row.
	 * @return array<string,mixed>|null Public projection array, or null if required public fields are invalid/unsafe.
	 */
	public function project_public( array $row ): ?array {
		$scope = isset( $row['price_scope'] ) && is_string( $row['price_scope'] ) ? strtolower( trim( $row['price_scope'] ) ) : '';
		if ( ! in_array( $scope, self::ALLOWED_SCOPES, true ) ) {
			return null;
		}

		$ing = isset( $row['ingredient_key'] ) && is_string( $row['ingredient_key'] ) ? trim( $row['ingredient_key'] ) : '';
		if ( '' === $ing || strlen( $ing ) > 64 || 1 !== preg_match( '/^[a-z0-9_]+$/D', $ing ) ) {
			return null;
		}

		$bid   = isset( $row['brand_id'] ) && is_string( $row['brand_id'] ) ? trim( $row['brand_id'] ) : '';
		$bname = isset( $row['brand_name'] ) && is_string( $row['brand_name'] ) ? trim( (string) preg_replace( '/\s+/u', ' ', $row['brand_name'] ) ) : '';
		if ( 'reference' === $scope ) {
			if ( '' !== $bid || '' !== $bname ) {
				return null;
			}
		} else {
			if (
				in_array( strtolower( $bid ), self::UNKNOWN_BRAND_TOKENS, true )
				|| 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]{0,63}$/D', $bid )
				|| '' === $bname
				|| in_array( strtolower( $bname ), self::UNKNOWN_BRAND_TOKENS, true )
				|| ! $this->is_clean_utf8( $bname )
				|| $this->utf8_length( $bname ) > 120
				|| $this->contains_internal_leak( $bname )
			) {
				return null;
			}
		}

		$vid = isset( $row['variant_id'] ) && is_string( $row['variant_id'] ) ? trim( $row['variant_id'] ) : '';
		$ck  = isset( $row['compatibility_key'] ) && is_string( $row['compatibility_key'] ) ? trim( $row['compatibility_key'] ) : '';
		if (
			'' === $vid
			|| strlen( $vid ) > 96
			|| 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]*$/D', $vid )
			|| '' === $ck
			|| strlen( $ck ) > 65535
			|| ! $this->is_clean_utf8( $ck )
			|| $this->contains_internal_leak( $ck )
			|| explode( '|', $ck, 2 )[0] !== $vid
		) {
			return null;
		}

		$vfa = isset( $row['variant_name_fa'] ) && is_string( $row['variant_name_fa'] ) ? trim( (string) preg_replace( '/\s+/u', ' ', $row['variant_name_fa'] ) ) : '';
		if ( '' === $vfa || ! $this->is_clean_utf8( $vfa ) || $this->utf8_length( $vfa ) > 191 || $this->contains_internal_leak( $vfa ) ) {
			return null;
		}

		$geo = $this->validate_geographic_scope( $row['geographic_scope'] ?? null );
		if ( ! $geo['ok'] ) {
			return null;
		}

		$unit = isset( $row['unit'] ) && is_string( $row['unit'] ) ? trim( $row['unit'] ) : '';
		if ( '' === $unit || ! $this->is_clean_utf8( $unit ) || $this->utf8_length( $unit ) > 32 || $this->contains_internal_leak( $unit ) ) {
			return null;
		}

		$price = $this->validate_exact_decimal( $row['approved_price'] ?? null, 16, 2 );
		if ( null === $price ) {
			return null;
		}

		$conf = isset( $row['confidence'] ) && is_string( $row['confidence'] ) ? strtolower( trim( $row['confidence'] ) ) : '';
		if ( ! in_array( $conf, self::ALLOWED_CONFIDENCE, true ) ) {
			return null;
		}

		$eff_utc = $this->validate_mysql_utc_datetime( $row['effective_from_utc'] ?? null );
		if ( null === $eff_utc ) {
			return null;
		}

		$candidate = array(
			'price_scope'        => $scope,
			'ingredient_key'     => $ing,
			'brand_id'           => $bid,
			'brand_name'         => $bname,
			'variant_id'         => $vid,
			'compatibility_key'  => $ck,
			'variant_name_fa'    => $vfa,
			'geographic_scope'   => $geo['scope'],
			'unit'               => $unit,
			'approved_price'     => $price,
			'confidence'         => $conf,
			'effective_from_utc' => $eff_utc,
		);

		return function_exists( 'sp_price_public_projection' )
			? sp_price_public_projection( $candidate )
			: $candidate;
	}

	private function schema_helpers_ready(): bool {
		return function_exists( 'sp_price_schema_tables' )
			&& function_exists( 'sp_price_compatibility_hash' )
			&& function_exists( 'sp_price_format_decimal' )
			&& function_exists( 'sp_price_to_utc_datetime' );
	}

	private function resolve_history_table(): ?string {
		try {
			$tables = sp_price_schema_tables( $this->db, $this->prefix_override );
		} catch ( Throwable $e ) {
			return null;
		}
		$history = $tables['history'] ?? '';
		return ( is_string( $history ) && 1 === preg_match( '/^[A-Za-z0-9_]+$/D', $history ) ) ? $history : null;
	}

	/**
	 * @param array<string,mixed> $options
	 * @return array{ok:bool, code?:string, message?:string, catalog?:array<string,mixed>|null}
	 */
	private function validate_reader_options( array $options, bool $is_history_query ): array {
		$allowed_keys = $is_history_query
			? array(
				'price_scope'               => true,
				'ingredient_key'            => true,
				'compatibility_key'         => true,
				'brand_id'                  => true,
				'geographic_scope'          => true,
				'is_current'                => true,
				'page_size'                 => true,
				'limit'                     => true,
				'order'                     => true,
				'cursor'                    => true,
				'cursor_effective_from_utc' => true,
				'cursor_id'                 => true,
				'after_id'                  => true,
				'before_id'                 => true,
				'ingredients'               => true,
			)
			: array(
				'ingredients' => true,
			);

		foreach ( array_keys( $options ) as $k ) {
			if ( ! is_string( $k ) || ! isset( $allowed_keys[ $k ] ) ) {
				return array( 'ok' => false, 'code' => 'unsupported_query_argument', 'message' => 'Unsupported query argument supplied to price history reader.' );
			}
		}

		if ( array_key_exists( 'ingredients', $options ) && null !== $options['ingredients'] ) {
			if ( ! is_array( $options['ingredients'] ) ) {
				return array( 'ok' => false, 'code' => 'invalid_ingredients_catalog', 'message' => 'ingredients option must be an array when supplied.' );
			}
			return array( 'ok' => true, 'catalog' => $options['ingredients'] );
		}

		$catalog = function_exists( 'sp_ingredients' ) ? sp_ingredients() : null;
		return array( 'ok' => true, 'catalog' => is_array( $catalog ) ? $catalog : null );
	}

	/**
	 * Validate an exact 5-coordinate price history identity:
	 * `(price_scope, ingredient_key, compatibility_key, brand_id, geographic_scope)`.
	 *
	 * @param array<string,mixed>      $input
	 * @param array<string,mixed>|null $catalog
	 * @return array{ok:bool, code?:string, message?:string, identity?:array<string,string>}
	 */
	private function validate_exact_identity( array $input, ?array $catalog ): array {
		$allowed_identity_keys = array(
			'price_scope'               => true,
			'ingredient_key'            => true,
			'compatibility_key'         => true,
			'brand_id'                  => true,
			'geographic_scope'          => true,
			'is_current'                => true,
			'page_size'                 => true,
			'limit'                     => true,
			'order'                     => true,
			'cursor'                    => true,
			'cursor_effective_from_utc' => true,
			'cursor_id'                 => true,
			'after_id'                  => true,
			'before_id'                 => true,
			'ingredients'               => true,
		);
		foreach ( array_keys( $input ) as $k ) {
			if ( ! is_string( $k ) || ! isset( $allowed_identity_keys[ $k ] ) ) {
				return array( 'ok' => false, 'code' => 'unsupported_query_argument', 'message' => 'Unsupported identity parameter supplied.' );
			}
		}

		// 1. price_scope ('reference' or 'brand' — never mixed).
		if ( ! array_key_exists( 'price_scope', $input ) || null === $input['price_scope'] || '' === $input['price_scope'] ) {
			return array( 'ok' => false, 'code' => 'missing_price_scope', 'message' => 'price_scope is required (reference or brand).' );
		}
		if ( ! is_string( $input['price_scope'] ) ) {
			return array( 'ok' => false, 'code' => 'invalid_price_scope', 'message' => 'price_scope must be a string.' );
		}
		$price_scope = strtolower( trim( $input['price_scope'] ) );
		if ( ! in_array( $price_scope, self::ALLOWED_SCOPES, true ) ) {
			return array( 'ok' => false, 'code' => 'invalid_price_scope', 'message' => 'price_scope must be either reference or brand.' );
		}

		// 2. ingredient_key.
		if ( ! array_key_exists( 'ingredient_key', $input ) || null === $input['ingredient_key'] || '' === $input['ingredient_key'] ) {
			return array( 'ok' => false, 'code' => 'missing_ingredient_key', 'message' => 'ingredient_key is required.' );
		}
		if ( ! is_string( $input['ingredient_key'] ) ) {
			return array( 'ok' => false, 'code' => 'invalid_ingredient_key', 'message' => 'ingredient_key must be a string.' );
		}
		$ingredient_key = trim( $input['ingredient_key'] );
		if ( '' === $ingredient_key || strlen( $ingredient_key ) > 64 || 1 !== preg_match( '/^[a-z0-9_]+$/D', $ingredient_key ) ) {
			return array( 'ok' => false, 'code' => 'invalid_ingredient_key', 'message' => 'Malformed ingredient_key.' );
		}
		if ( is_array( $catalog ) && ! isset( $catalog[ $ingredient_key ] ) ) {
			return array( 'ok' => false, 'code' => 'unknown_ingredient_key', 'message' => 'ingredient_key does not exist in Soodpaz catalog.' );
		}

		// 3. Full untruncated compatibility_key + compatibility_hash.
		if ( ! array_key_exists( 'compatibility_key', $input ) || null === $input['compatibility_key'] || '' === $input['compatibility_key'] ) {
			return array( 'ok' => false, 'code' => 'missing_compatibility_key', 'message' => 'Full compatibility_key is required.' );
		}
		if ( ! is_string( $input['compatibility_key'] ) ) {
			return array( 'ok' => false, 'code' => 'invalid_compatibility_key', 'message' => 'compatibility_key must be a string.' );
		}
		$compatibility_key = trim( $input['compatibility_key'] );
		if (
			'' === $compatibility_key
			|| strlen( $compatibility_key ) > 65535
			|| ! $this->is_clean_utf8( $compatibility_key )
			|| $this->contains_internal_leak( $compatibility_key )
		) {
			return array( 'ok' => false, 'code' => 'invalid_compatibility_key', 'message' => 'compatibility_key is empty, exceeds TEXT bounds, or contains invalid characters.' );
		}
		$lead_variant = explode( '|', $compatibility_key, 2 )[0];
		if ( '' === $lead_variant || strlen( $lead_variant ) > 96 || 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]*$/D', $lead_variant ) ) {
			return array( 'ok' => false, 'code' => 'invalid_compatibility_key', 'message' => 'compatibility_key must start with a valid canonical variant_id.' );
		}
		$compatibility_hash = sp_price_compatibility_hash( $compatibility_key );
		if ( ! is_string( $compatibility_hash ) || 1 !== preg_match( '/^[0-9a-f]{64}$/D', $compatibility_hash ) ) {
			return array( 'ok' => false, 'code' => 'invalid_compatibility_hash', 'message' => 'Failed to compute 64-character compatibility_hash.' );
		}

		// 4. brand_id strictly separated by price_scope.
		$raw_brand = $input['brand_id'] ?? null;
		if ( null !== $raw_brand && ! is_string( $raw_brand ) ) {
			return array( 'ok' => false, 'code' => 'invalid_brand_id', 'message' => 'brand_id must be a string.' );
		}
		$trimmed_brand = null !== $raw_brand ? trim( $raw_brand ) : '';

		if ( 'reference' === $price_scope ) {
			if ( '' !== $trimmed_brand ) {
				return array( 'ok' => false, 'code' => 'brand_not_allowed_for_reference_scope', 'message' => 'Reference price queries must not specify a brand_id.' );
			}
			$brand_id = '';
		} else {
			if ( '' === $trimmed_brand ) {
				return array( 'ok' => false, 'code' => 'missing_brand_id', 'message' => 'brand_id is required when price_scope is brand.' );
			}
			$brand_id = strtolower( $trimmed_brand );
			if (
				strlen( $brand_id ) > 64
				|| in_array( $brand_id, self::UNKNOWN_BRAND_TOKENS, true )
				|| 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]*$/D', $brand_id )
			) {
				return array( 'ok' => false, 'code' => 'invalid_brand_id', 'message' => 'brand_id must be a valid canonical brand identifier.' );
			}
		}

		// 5. geographic_scope (explicitly required; cities kept separate and unknown cities never inferred).
		if ( ! array_key_exists( 'geographic_scope', $input ) || null === $input['geographic_scope'] || ( is_string( $input['geographic_scope'] ) && '' === trim( $input['geographic_scope'] ) ) ) {
			return array( 'ok' => false, 'code' => 'missing_geographic_scope', 'message' => 'Explicit geographic_scope is required and will not be inferred.' );
		}
		$geo_res = $this->validate_geographic_scope( $input['geographic_scope'] );
		if ( ! $geo_res['ok'] ) {
			return $geo_res;
		}

		return array(
			'ok'       => true,
			'identity' => array(
				'price_scope'        => $price_scope,
				'ingredient_key'     => $ingredient_key,
				'compatibility_key'  => $compatibility_key,
				'compatibility_hash' => $compatibility_hash,
				'variant_id'         => $lead_variant,
				'brand_id'           => $brand_id,
				'geographic_scope'   => $geo_res['scope'],
			),
		);
	}

	/**
	 * Validate an explicit geographic_scope without ever inferring or falling back from unknown cities.
	 *
	 * Accepts `'unspecified'` or an explicit valid canonical city slug (or known Persian city name).
	 * Rejects `null`, `''`, `'unknown'`, `'unverified'`, `'any'`, `'all'`, wildcards, or unknown non-ASCII strings.
	 *
	 * @param mixed $raw_scope
	 * @return array{ok:bool, code?:string, message?:string, scope?:string}
	 */
	private function validate_geographic_scope( $raw_scope ): array {
		if ( ! is_string( $raw_scope ) ) {
			return array( 'ok' => false, 'code' => 'invalid_geographic_scope', 'message' => 'geographic_scope must be an explicit string.' );
		}

		$trimmed = trim( $raw_scope );
		$norm_fa = strtr(
			$trimmed,
			array(
				'ي'        => 'ی',
				'ك'        => 'ک',
				"\u{200c}" => ' ',
				"\u{200f}" => '',
			)
		);
		$norm_fa = trim( (string) preg_replace( '/\s+/u', ' ', $norm_fa ) );

		if ( '' === $norm_fa || in_array( strtolower( $norm_fa ), self::INVALID_GEO_TOKENS, true ) ) {
			return array( 'ok' => false, 'code' => 'invalid_geographic_scope', 'message' => 'Unknown, wildcard, or empty geographic_scope cannot be inferred.' );
		}

		if ( in_array( $norm_fa, array( 'ناشناس', 'نامشخص', 'همه', 'ایران', 'کشوری', 'سراسری' ), true ) ) {
			return array( 'ok' => false, 'code' => 'invalid_geographic_scope', 'message' => 'Unknown or ambiguous Persian geographic_scope cannot be inferred.' );
		}

		if ( 'unspecified' === strtolower( $norm_fa ) ) {
			return array( 'ok' => true, 'scope' => 'unspecified' );
		}

		if ( isset( self::PERSIAN_CITY_MAP[ $trimmed ] ) ) {
			return array( 'ok' => true, 'scope' => self::PERSIAN_CITY_MAP[ $trimmed ] );
		}
		if ( isset( self::PERSIAN_CITY_MAP[ $norm_fa ] ) ) {
			return array( 'ok' => true, 'scope' => self::PERSIAN_CITY_MAP[ $norm_fa ] );
		}

		$lower = strtolower( $norm_fa );
		if ( 'esfahan' === $lower ) {
			$lower = 'isfahan';
		}

		// Any remaining non-ASCII string is an unrecognized city — reject rather than guessing or mapping to unspecified.
		if ( strlen( $lower ) > 48 || 1 !== preg_match( '/^[a-z][a-z0-9_-]{1,47}$/D', $lower ) || in_array( $lower, self::INVALID_GEO_TOKENS, true ) ) {
			return array( 'ok' => false, 'code' => 'unknown_geographic_scope', 'message' => 'Unrecognized city in geographic_scope; refusing to infer unknown city.' );
		}

		return array( 'ok' => true, 'scope' => $lower );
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

	/**
	 * Resolve deterministic keyset ordering and cursor bounds.
	 *
	 * @param array<string,mixed> $query
	 * @return array<string,mixed>
	 */
	private function resolve_keyset_plan( array $query ): array {
		$order = 'desc';
		if ( array_key_exists( 'order', $query ) && null !== $query['order'] ) {
			if ( ! is_string( $query['order'] ) ) {
				return array( 'ok' => false, 'code' => 'invalid_order', 'message' => 'order must be asc or desc.' );
			}
			$order = strtolower( trim( $query['order'] ) );
			if ( ! in_array( $order, array( 'asc', 'desc' ), true ) ) {
				return array( 'ok' => false, 'code' => 'invalid_order', 'message' => 'order must be asc or desc.' );
			}
		}

		$has_composite = ( array_key_exists( 'cursor', $query ) && null !== $query['cursor'] )
			|| ( array_key_exists( 'cursor_effective_from_utc', $query ) && null !== $query['cursor_effective_from_utc'] )
			|| ( array_key_exists( 'cursor_id', $query ) && null !== $query['cursor_id'] );
		$has_after_id  = array_key_exists( 'after_id', $query ) && null !== $query['after_id'];
		$has_before_id = array_key_exists( 'before_id', $query ) && null !== $query['before_id'];

		if ( ( (int) $has_composite + (int) $has_after_id + (int) $has_before_id ) > 1 ) {
			return array( 'ok' => false, 'code' => 'conflicting_pagination_cursors', 'message' => 'Supply at most one cursor style (cursor, after_id, or before_id).' );
		}

		if ( $has_after_id ) {
			if ( array_key_exists( 'order', $query ) && 'desc' === $order ) {
				return array( 'ok' => false, 'code' => 'conflicting_pagination_cursors', 'message' => 'after_id requires ascending order.' );
			}
			if ( ! is_int( $query['after_id'] ) || $query['after_id'] < 0 ) {
				return array( 'ok' => false, 'code' => 'invalid_cursor', 'message' => 'after_id must be a non-negative integer.' );
			}
			return array(
				'ok'                        => true,
				'mode'                      => 'id_asc',
				'order'                     => 'asc',
				'cursor_id'                 => $query['after_id'],
				'cursor_effective_from_utc' => null,
			);
		}

		if ( $has_before_id ) {
			if ( array_key_exists( 'order', $query ) && 'asc' === $order ) {
				return array( 'ok' => false, 'code' => 'conflicting_pagination_cursors', 'message' => 'before_id requires descending order.' );
			}
			if ( ! is_int( $query['before_id'] ) || $query['before_id'] <= 0 ) {
				return array( 'ok' => false, 'code' => 'invalid_cursor', 'message' => 'before_id must be a positive integer.' );
			}
			return array(
				'ok'                        => true,
				'mode'                      => 'id_desc',
				'order'                     => 'desc',
				'cursor_id'                 => $query['before_id'],
				'cursor_effective_from_utc' => null,
			);
		}

		$mode       = 'asc' === $order ? 'effective_asc' : 'effective_desc';
		$cursor_eff = null;
		$cursor_id  = null;

		if ( $has_composite ) {
			if ( array_key_exists( 'cursor', $query ) && null !== $query['cursor'] ) {
				if (
					! is_array( $query['cursor'] )
					|| ( array_key_exists( 'cursor_effective_from_utc', $query ) && null !== $query['cursor_effective_from_utc'] )
					|| ( array_key_exists( 'cursor_id', $query ) && null !== $query['cursor_id'] )
				) {
					return array( 'ok' => false, 'code' => 'invalid_cursor', 'message' => 'cursor must be an array with effective_from_utc and id.' );
				}
				$raw_eff = $query['cursor']['effective_from_utc'] ?? null;
				$raw_cid = $query['cursor']['id'] ?? null;
			} else {
				$raw_eff = $query['cursor_effective_from_utc'] ?? null;
				$raw_cid = $query['cursor_id'] ?? null;
			}

			$cursor_eff = $this->normalize_cursor_utc( $raw_eff );
			if ( null === $cursor_eff || ! is_int( $raw_cid ) || $raw_cid <= 0 ) {
				return array( 'ok' => false, 'code' => 'invalid_cursor', 'message' => 'Composite cursor requires a valid UTC effective_from_utc timestamp and positive integer id.' );
			}
			$cursor_id = $raw_cid;
		}

		return array(
			'ok'                        => true,
			'mode'                      => $mode,
			'order'                     => $order,
			'cursor_id'                 => $cursor_id,
			'cursor_effective_from_utc' => $cursor_eff,
		);
	}

	/**
	 * @param array<string,string> $identity
	 * @param array<string,mixed>  $keyset
	 */
	private function prepare_history_select(
		string $history_table,
		array $identity,
		?bool $is_current_filter,
		array $keyset,
		int $fetch_limit
	): ?string {
		$cols    = self::SELECT_COLUMNS;
		$clauses = array(
			'ingredient_key = %s',
			'compatibility_hash = %s',
			'compatibility_key = %s',
			'price_scope = %s',
			'brand_id = %s',
			'geographic_scope = %s',
		);
		$params  = array(
			$identity['ingredient_key'],
			$identity['compatibility_hash'],
			$identity['compatibility_key'],
			$identity['price_scope'],
			$identity['brand_id'],
			$identity['geographic_scope'],
		);

		if ( null !== $is_current_filter ) {
			$clauses[] = 'is_current = %d';
			$params[]  = $is_current_filter ? 1 : 0;
		}

		switch ( $keyset['mode'] ) {
			case 'id_asc':
				$clauses[] = 'id > %d';
				$params[]  = (int) $keyset['cursor_id'];
				$order_sql = 'ORDER BY id ASC';
				break;

			case 'id_desc':
				$clauses[] = 'id < %d';
				$params[]  = (int) $keyset['cursor_id'];
				$order_sql = 'ORDER BY id DESC';
				break;

			case 'effective_asc':
				if ( null !== $keyset['cursor_effective_from_utc'] && null !== $keyset['cursor_id'] ) {
					$clauses[] = '(effective_from_utc > %s OR (effective_from_utc = %s AND id > %d))';
					$params[]  = $keyset['cursor_effective_from_utc'];
					$params[]  = $keyset['cursor_effective_from_utc'];
					$params[]  = (int) $keyset['cursor_id'];
				}
				$order_sql = 'ORDER BY effective_from_utc ASC, id ASC';
				break;

			default:
				if ( null !== $keyset['cursor_effective_from_utc'] && null !== $keyset['cursor_id'] ) {
					$clauses[] = '(effective_from_utc < %s OR (effective_from_utc = %s AND id < %d))';
					$params[]  = $keyset['cursor_effective_from_utc'];
					$params[]  = $keyset['cursor_effective_from_utc'];
					$params[]  = (int) $keyset['cursor_id'];
				}
				$order_sql = 'ORDER BY effective_from_utc DESC, id DESC';
				break;
		}

		$params[] = $fetch_limit;
		$where    = implode( ' AND ', $clauses );
		$sql      = $this->db->prepare(
			"SELECT {$cols} FROM {$history_table} WHERE {$where} {$order_sql} LIMIT %d",
			...$params
		);

		return ( is_string( $sql ) && '' !== trim( $sql ) ) ? $sql : null;
	}

	/**
	 * @param array<string,string> $identity
	 */
	private function has_conflicting_current_rows_in_db( string $history_table, array $identity ): ?bool {
		$this->reset_db_error();
		$sql = $this->db->prepare(
			"SELECT id FROM {$history_table} WHERE is_current = 1 AND price_scope = %s AND ingredient_key = %s AND compatibility_hash = %s AND compatibility_key = %s AND brand_id = %s AND geographic_scope = %s ORDER BY id DESC LIMIT 2",
			$identity['price_scope'],
			$identity['ingredient_key'],
			$identity['compatibility_hash'],
			$identity['compatibility_key'],
			$identity['brand_id'],
			$identity['geographic_scope']
		);
		if ( ! is_string( $sql ) || '' === trim( $sql ) ) {
			return null;
		}
		$rows = $this->db->get_results( $sql, defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
		if ( ! is_array( $rows ) || '' !== $this->last_db_error() ) {
			return null;
		}
		return count( $rows ) > 1;
	}

	private function verify_keyset_monotonicity(
		string $mode,
		string $cur_eff,
		int $cur_id,
		?string $prev_eff,
		?int $prev_id
	): bool {
		if ( null === $prev_id ) {
			return true;
		}
		if ( 'id_asc' === $mode ) {
			return $cur_id > $prev_id;
		}
		if ( 'id_desc' === $mode ) {
			return $cur_id < $prev_id;
		}
		if ( null === $prev_eff ) {
			return true;
		}
		$cmp = strcmp( $cur_eff, $prev_eff );
		if ( 'effective_asc' === $mode ) {
			return $cmp > 0 || ( 0 === $cmp && $cur_id > $prev_id );
		}
		return $cmp < 0 || ( 0 === $cmp && $cur_id < $prev_id );
	}

	/**
	 * Validate all 24 columns of a stored `sp_price_history` row against the schema contract
	 * and expected query identity, preserving exact `DECIMAL(16,2)` strings and UTC timestamps.
	 *
	 * @param array<string,mixed>      $row
	 * @param array<string,string>     $expected_identity
	 * @param array<string,mixed>|null $catalog
	 * @return array<string,mixed>
	 */
	private function hydrate_history_row(
		array $row,
		array $expected_identity,
		?bool $expected_is_current,
		?array $catalog
	): array {
		$id = $this->parse_positive_db_int( $row['id'] ?? null );
		if ( null === $id ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored price history row has invalid primary key.' );
		}

		$proposal_id = null;
		if ( array_key_exists( 'proposal_id', $row ) && null !== $row['proposal_id'] && '' !== (string) $row['proposal_id'] ) {
			$proposal_id = $this->parse_positive_db_int( $row['proposal_id'] );
			if ( null === $proposal_id ) {
				return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored price history row has invalid proposal_id.' );
			}
		}

		$run_id = null;
		if ( array_key_exists( 'run_id', $row ) && null !== $row['run_id'] && '' !== (string) $row['run_id'] ) {
			$run_id = $this->parse_positive_db_int( $row['run_id'] );
			if ( null === $run_id ) {
				return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored price history row has invalid run_id.' );
			}
		}

		$price_scope = isset( $row['price_scope'] ) && is_string( $row['price_scope'] ) ? trim( $row['price_scope'] ) : '';
		if ( $price_scope !== $expected_identity['price_scope'] ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored price_scope does not match queried scope.' );
		}

		$ingredient_key = isset( $row['ingredient_key'] ) && is_string( $row['ingredient_key'] ) ? trim( $row['ingredient_key'] ) : '';
		if ( $ingredient_key !== $expected_identity['ingredient_key'] ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored ingredient_key does not match queried ingredient.' );
		}

		$brand_id   = isset( $row['brand_id'] ) && is_string( $row['brand_id'] ) ? trim( $row['brand_id'] ) : null;
		$brand_name = isset( $row['brand_name'] ) && is_string( $row['brand_name'] ) ? trim( (string) preg_replace( '/\s+/u', ' ', $row['brand_name'] ) ) : null;
		if ( null === $brand_id || null === $brand_name || $brand_id !== $expected_identity['brand_id'] ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored brand_id does not match queried brand identity.' );
		}
		if ( 'reference' === $price_scope ) {
			if ( '' !== $brand_name ) {
				return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Reference price history row must not carry a brand_name.' );
			}
		} else {
			if (
				'' === $brand_name
				|| in_array( strtolower( $brand_name ), self::UNKNOWN_BRAND_TOKENS, true )
				|| ! $this->is_clean_utf8( $brand_name )
				|| $this->utf8_length( $brand_name ) > 120
				|| $this->contains_internal_leak( $brand_name )
			) {
				return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Brand price history row has missing or invalid brand_name.' );
			}
		}

		$variant_id        = isset( $row['variant_id'] ) && is_string( $row['variant_id'] ) ? trim( $row['variant_id'] ) : '';
		$compatibility_key = isset( $row['compatibility_key'] ) && is_string( $row['compatibility_key'] ) ? trim( $row['compatibility_key'] ) : '';
		$comp_hash         = isset( $row['compatibility_hash'] ) && is_string( $row['compatibility_hash'] ) ? trim( $row['compatibility_hash'] ) : '';

		if (
			$variant_id !== $expected_identity['variant_id']
			|| $compatibility_key !== $expected_identity['compatibility_key']
			|| 1 !== preg_match( '/^[0-9a-f]{64}$/D', $comp_hash )
			|| ! hash_equals( $expected_identity['compatibility_hash'], $comp_hash )
		) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored variant or compatibility_key/hash does not match queried variant identity.' );
		}

		$variant_name_fa = isset( $row['variant_name_fa'] ) && is_string( $row['variant_name_fa'] )
			? trim( (string) preg_replace( '/\s+/u', ' ', $row['variant_name_fa'] ) )
			: '';
		if ( '' === $variant_name_fa || ! $this->is_clean_utf8( $variant_name_fa ) || $this->utf8_length( $variant_name_fa ) > 191 || $this->contains_internal_leak( $variant_name_fa ) ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored price history row has invalid variant_name_fa.' );
		}

		$geo_scope = isset( $row['geographic_scope'] ) && is_string( $row['geographic_scope'] ) ? trim( $row['geographic_scope'] ) : '';
		if ( $geo_scope !== $expected_identity['geographic_scope'] ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored geographic_scope does not match queried geographic_scope.' );
		}

		$unit = isset( $row['unit'] ) && is_string( $row['unit'] ) ? trim( $row['unit'] ) : '';
		if ( '' === $unit || ! $this->is_clean_utf8( $unit ) || $this->utf8_length( $unit ) > 32 || $this->contains_internal_leak( $unit ) ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored price history row has invalid purchase unit.' );
		}
		if ( is_array( $catalog ) && isset( $catalog[ $ingredient_key ]['unit'] ) && $unit !== trim( (string) $catalog[ $ingredient_key ]['unit'] ) ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored unit conflicts with catalog ingredient purchase unit.' );
		}

		$approved_price = $this->validate_exact_decimal( $row['approved_price'] ?? null, 16, 2 );
		if ( null === $approved_price ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored approved_price is missing, non-positive, or violates DECIMAL(16,2).' );
		}

		$approval_source = isset( $row['approval_source'] ) && is_string( $row['approval_source'] ) ? trim( $row['approval_source'] ) : '';
		if ( '' === $approval_source || strlen( $approval_source ) > 32 || 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]*$/D', $approval_source ) ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored approval_source is invalid.' );
		}

		$confidence = isset( $row['confidence'] ) && is_string( $row['confidence'] ) ? strtolower( trim( $row['confidence'] ) ) : '';
		if ( ! in_array( $confidence, self::ALLOWED_CONFIDENCE, true ) ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored confidence must be high, medium, or low.' );
		}

		$sample_count = $this->parse_bounded_db_uint( $row['sample_count'] ?? null, 4294967295 );
		$source_count = $this->parse_bounded_db_uint( $row['source_count'] ?? null, 65535 );
		$approved_by  = $this->parse_bounded_db_uint( $row['approved_by'] ?? null, PHP_INT_MAX );
		if ( null === $sample_count || null === $source_count || null === $approved_by || ( $sample_count > 0 && $source_count > $sample_count ) || ( 0 === $sample_count && $source_count > 0 ) ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored sample_count, source_count, or approved_by is invalid.' );
		}

		$is_current = $this->parse_db_bool( $row['is_current'] ?? null );
		if ( null === $is_current || ( null !== $expected_is_current && $is_current !== $expected_is_current ) ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored is_current flag is invalid or mismatches query filter.' );
		}

		$effective_from_utc = $this->validate_mysql_utc_datetime( $row['effective_from_utc'] ?? null );
		if ( null === $effective_from_utc ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored effective_from_utc is missing or invalid.' );
		}

		$observed_at_utc = null;
		if ( array_key_exists( 'observed_at_utc', $row ) && null !== $row['observed_at_utc'] ) {
			$observed_at_utc = $this->validate_mysql_utc_datetime( $row['observed_at_utc'] );
			if ( null === $observed_at_utc ) {
				return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored observed_at_utc is invalid.' );
			}
		}

		$superseded_at_utc = null;
		if ( array_key_exists( 'superseded_at_utc', $row ) && null !== $row['superseded_at_utc'] ) {
			$superseded_at_utc = $this->validate_mysql_utc_datetime( $row['superseded_at_utc'] );
			if ( null === $superseded_at_utc ) {
				return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored superseded_at_utc is invalid.' );
			}
			if ( $is_current || strcmp( $superseded_at_utc, $effective_from_utc ) < 0 ) {
				return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored superseded_at_utc conflicts with is_current or effective_from_utc.' );
			}
		}

		if ( ! $this->validate_stored_audit_json( $row['audit_json'] ?? null ) ) {
			return array( 'ok' => false, 'code' => 'invalid_stored_json', 'message' => 'Stored audit_json is malformed or exceeds allowed byte bounds.' );
		}

		$record = array(
			'id'                 => $id,
			'proposal_id'        => $proposal_id,
			'run_id'             => $run_id,
			'price_scope'        => $price_scope,
			'ingredient_key'     => $ingredient_key,
			'brand_id'           => $brand_id,
			'brand_name'         => $brand_name,
			'variant_id'         => $variant_id,
			'compatibility_key'  => $compatibility_key,
			'compatibility_hash' => $comp_hash,
			'variant_name_fa'    => $variant_name_fa,
			'geographic_scope'   => $geo_scope,
			'unit'               => $unit,
			'approved_price'     => $approved_price,
			'approval_source'    => $approval_source,
			'confidence'         => $confidence,
			'sample_count'       => $sample_count,
			'source_count'       => $source_count,
			'is_current'         => $is_current,
			'approved_by'        => $approved_by,
			'observed_at_utc'    => $observed_at_utc,
			'effective_from_utc' => $effective_from_utc,
			'superseded_at_utc'  => $superseded_at_utc,
		);

		$public_projection = $this->project_public( $record );
		if ( null === $public_projection ) {
			return array( 'ok' => false, 'code' => 'malformed_stored_record', 'message' => 'Stored price history row failed public projection safety validation.' );
		}

		return array(
			'ok'                => true,
			'record'            => $record,
			'public_projection' => $public_projection,
		);
	}

	private function validate_stored_audit_json( $raw_audit_json ): bool {
		if ( null === $raw_audit_json ) {
			return true;
		}
		if ( ! is_string( $raw_audit_json ) || '' === trim( $raw_audit_json ) || strlen( $raw_audit_json ) > self::MAX_AUDIT_BYTES ) {
			return false;
		}
		$lead = ltrim( $raw_audit_json );
		if ( ! str_starts_with( $lead, '{' ) && '[]' !== trim( $raw_audit_json ) ) {
			return false;
		}
		try {
			$decoded = json_decode( $raw_audit_json, true, 32, JSON_THROW_ON_ERROR );
		} catch ( JsonException $e ) {
			return false;
		}
		return is_array( $decoded );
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

	private function validate_mysql_utc_datetime( $raw_dt ): ?string {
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

	private function normalize_cursor_utc( $raw ): ?string {
		if ( null === $raw || '' === $raw || is_bool( $raw ) ) {
			return null;
		}
		if ( is_string( $raw ) ) {
			$trimmed = trim( $raw );
			$direct  = $this->validate_mysql_utc_datetime( $trimmed );
			if ( null !== $direct ) {
				return $direct;
			}
			if ( ! preg_match( '/\d{2}:\d{2}/', $trimmed ) || preg_match( '/-00:?00$/D', $trimmed ) ) {
				return null;
			}
			if ( preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?$/D', $trimmed ) ) {
				return null;
			}
		}
		$utc = sp_price_to_utc_datetime( $raw );
		return null !== $utc ? $this->validate_mysql_utc_datetime( $utc ) : null;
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

	private function parse_db_bool( $val ): ?bool {
		if ( 1 === $val || '1' === $val ) {
			return true;
		}
		if ( 0 === $val || '0' === $val ) {
			return false;
		}
		return null;
	}

	private function contains_internal_leak( string $text ): bool {
		if ( preg_match( '~https?://~i', $text ) ) {
			return true;
		}
		return 1 === preg_match( '~(?:digikala\.com|snapp\.market|torob\.com|emalls\.ir|digikala_fresh|snapp_market)~i', $text );
	}

	private function is_clean_utf8( string $value ): bool {
		return '' === $value || ( 1 === preg_match( '//u', $value ) && 0 === preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value ) );
	}

	private function utf8_length( string $value ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : (int) preg_match_all( '/./us', $value );
	}

	/**
	 * @param array<string,string> $identity
	 * @return array<string,mixed>
	 */
	private function public_identity_filter( array $identity ): array {
		return array(
			'price_scope'       => $identity['price_scope'],
			'ingredient_key'    => $identity['ingredient_key'],
			'compatibility_key' => $identity['compatibility_key'],
			'variant_id'        => $identity['variant_id'],
			'brand_id'          => $identity['brand_id'],
			'geographic_scope'  => $identity['geographic_scope'],
		);
	}

	/**
	 * @param array<string,mixed> $keyset
	 * @return array<string,mixed>
	 */
	private function build_pagination_block(
		array $keyset,
		int $page_size,
		int $returned,
		bool $has_more,
		?int $last_id,
		?string $last_eff
	): array {
		$mode        = $keyset['mode'];
		$next_cursor = null;
		$next_after  = null;
		$next_before = null;

		if ( $has_more && null !== $last_id ) {
			if ( 'id_asc' === $mode ) {
				$next_after = $last_id;
			} elseif ( 'id_desc' === $mode ) {
				$next_before = $last_id;
			} elseif ( null !== $last_eff ) {
				$next_cursor = array(
					'effective_from_utc' => $last_eff,
					'id'                 => $last_id,
				);
			}
		}

		$input_cursor = null;
		if ( null !== $keyset['cursor_effective_from_utc'] && null !== $keyset['cursor_id'] ) {
			$input_cursor = array(
				'effective_from_utc' => $keyset['cursor_effective_from_utc'],
				'id'                 => $keyset['cursor_id'],
			);
		}

		return array(
			'mode'                    => $mode,
			'order'                   => $keyset['order'],
			'page_size'               => $page_size,
			'returned'                => $returned,
			'has_more'                => $has_more,
			'is_complete'             => ! $has_more,
			'cursor'                  => $input_cursor,
			'next_cursor'             => $next_cursor,
			'after_id'                => 'id_asc' === $mode ? $keyset['cursor_id'] : null,
			'next_after_id'           => $next_after,
			'before_id'               => 'id_desc' === $mode ? $keyset['cursor_id'] : null,
			'next_before_id'          => $next_before,
			'last_seen_id'            => $last_id,
			'last_effective_from_utc' => $last_eff,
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

	/**
	 * @param array<string,mixed>|null $identity
	 * @return array<string,mixed>
	 */
	private function current_error( string $code, string $message, ?array $identity ): array {
		return array(
			'ok'                => false,
			'status'            => 'error',
			'code'              => $code,
			'message'           => $message,
			'identity'          => $identity,
			'record'            => null,
			'public_projection' => null,
		);
	}

	/**
	 * @param array<string,mixed>|null $filters
	 * @return array<string,mixed>
	 */
	private function history_error( string $code, string $message, ?array $filters, ?int $page_size = null ): array {
		return array(
			'ok'                 => false,
			'status'             => 'error',
			'code'               => $code,
			'message'            => $message,
			'is_complete'        => false,
			'filters'            => $filters,
			'records'            => array(),
			'public_projections' => array(),
			'pagination'         => array(
				'mode'                    => 'effective_desc',
				'order'                   => 'desc',
				'page_size'               => $page_size ?? $this->default_page_size,
				'returned'                => 0,
				'has_more'                => false,
				'is_complete'             => false,
				'cursor'                  => null,
				'next_cursor'             => null,
				'after_id'                => null,
				'next_after_id'           => null,
				'before_id'               => null,
				'next_before_id'          => null,
				'last_seen_id'            => null,
				'last_effective_from_utc' => null,
			),
		);
	}
}
