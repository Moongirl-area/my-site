<?php
/**
 * Draft-only SQL and row preparation. No writes, hooks, migrations or installation.
 * Do not enable until source provenance, run locking and reader behavior are verified.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function sp_price_invalidation_draft_table( ?object $db = null, ?string $prefix = null ): string {
    if ( ! function_exists( 'sp_price_schema_tables' ) ) { throw new RuntimeException( 'Missing schema helper.' ); }
    $tables = sp_price_schema_tables( $db, $prefix );
    $suffix = 'sp_price_observations';
    $observation_table = $tables['observations'] ?? '';
    if ( ! is_string( $observation_table ) || ! str_ends_with( $observation_table, $suffix ) ) { throw new InvalidArgumentException( 'Invalid table name.' ); }
    $table = substr( $observation_table, 0, -strlen( $suffix ) ) . 'sp_price_invalidation_events';
    if ( strlen( $table ) > 64 || 1 !== preg_match( '/\A[A-Za-z0-9_]+\z/D', $table ) ) { throw new InvalidArgumentException( 'Invalid event table name.' ); }
    return $table;
}

function sp_price_invalidation_draft_sql( ?object $db = null, ?string $prefix = null, ?string $charset = null ): string {
    $table = sp_price_invalidation_draft_table( $db, $prefix );
    $collation = sp_price_schema_charset_collate( $db, $charset );
    return "CREATE TABLE `{$table}` (\n"
        . "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n"
        . "run_id bigint(20) unsigned NOT NULL,\n"
        . "source varchar(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,\n"
        . "product_id varchar(120) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,\n"
        . "ingredient_key varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,\n"
        . "event_type varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,\n"
        . "reason_code varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,\n"
        . "product_url varchar(512) NOT NULL,\n"
        . "audit_json longtext NOT NULL,\n"
        . "observed_at_utc datetime NOT NULL,\n"
        . "created_at_utc datetime NOT NULL,\n"
        . "PRIMARY KEY (id),\n"
        . "UNIQUE KEY uniq_event_identity (run_id,source,product_id,ingredient_key,observed_at_utc),\n"
        . "KEY run_ingredient (run_id,ingredient_key),\n"
        . "KEY product_time (source,product_id,observed_at_utc)\n"
        . ") ENGINE=InnoDB {$collation};";
}

/** Prepare an event row without touching a database. Provenance and run status remain unverified. */
function sp_price_invalidation_draft_row( int $run_id, array $event, array $audit, array $context ): array {
    if ( ! function_exists( 'sp_validate_price_invalidation_event' ) ) { return array( 'ok' => false, 'reason' => 'missing_validator' ); }
    $validated = sp_validate_price_invalidation_event( $run_id, $event, $audit, $context );
    if ( empty( $validated['ok'] ) ) { return $validated; }
    $observed = sp_agg_parse_timestamp( $event['observed_at'] );
    $created = sp_agg_parse_timestamp( $context['now'] );
    $url_length = preg_match_all( '/./us', $audit['product_url'] );
    if ( false === $url_length || $url_length > 512 ) { return array( 'ok' => false, 'reason' => 'product_url_too_long' ); }
    $category = $audit['extraction']['category'];
    if ( strlen( $category ) > 450 ) { return array( 'ok' => false, 'reason' => 'category_too_long' ); }
    // Preserve the actual, narrowly scoped evidence needed for a later review.
    $location = $audit['location'];
    foreach ( array( 'city', 'province', 'region' ) as $field ) {
        if ( ! array_key_exists( $field, $location ) || null !== $location[$field] ) { return array( 'ok' => false, 'reason' => 'scope_not_supported' ); }
    }
    if ( false !== ( $location['verified'] ?? null ) || 'unknown' !== ( $location['status'] ?? null ) ) { return array( 'ok' => false, 'reason' => 'scope_not_supported' ); }
    if ( strlen( $audit['raw_status'] ) > 32 || strlen( $audit['variant_status'] ) > 32 ) { return array( 'ok' => false, 'reason' => 'status_too_long' ); }
    $audit_evidence = array(
        'event_type' => 'price_unverified',
        'source' => $event['source'], 'product_id' => $event['product_id'],
        'ingredient_key' => $event['ingredient_key'], 'observed_at' => $event['observed_at'],
        'available' => true, 'regular_price_verified' => false,
        'rejection_reason' => $audit['rejection_reason'], 'category' => $category,
        'status' => $audit['status'], 'raw_status' => $audit['raw_status'], 'variant_status' => $audit['variant_status'],
        'location' => array( 'city' => $location['city'], 'province' => $location['province'], 'region' => $location['region'], 'verified' => $location['verified'], 'status' => $location['status'] ),
    );
    try { $json = json_encode( $audit_evidence, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); }
    catch ( JsonException $e ) { return array( 'ok' => false, 'reason' => 'invalid_audit_encoding' ); }
    return array( 'ok' => true, 'row' => array(
        'run_id' => $run_id, 'source' => $event['source'], 'product_id' => $event['product_id'],
        'ingredient_key' => $event['ingredient_key'], 'event_type' => 'price_unverified',
        'reason_code' => $audit['rejection_reason'], 'product_url' => $audit['product_url'],
        'audit_json' => $json, 'observed_at_utc' => gmdate( 'Y-m-d H:i:s', $observed['ts'] ),
        'created_at_utc' => gmdate( 'Y-m-d H:i:s', $created['ts'] ),
    ), 'warnings' => array( 'source_provenance_unverified', 'run_not_checked', 'scope_not_resolved', 'not_persisted' ) );
}
