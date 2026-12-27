<?php
/**
 * Draft-only comparison of validated invalidation rows. No database or transaction operations.
 * Call only after a trusted writer revalidates provenance and locks the run and existing row.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function sp_invalidation_retry_normalize_row( array $row ): ?array {
    if ( ! function_exists( 'sp_agg_parse_timestamp' ) ) { return null; }
    $required = array( 'run_id', 'source', 'product_id', 'ingredient_key', 'event_type', 'reason_code', 'product_url', 'audit_json', 'observed_at_utc' );
    foreach ( $required as $field ) { if ( ! array_key_exists( $field, $row ) ) { return null; } }
    if ( ! is_int( $row['run_id'] ) && ! is_string( $row['run_id'] ) ) { return null; }
    $run = (string) $row['run_id'];
    if ( 1 !== preg_match( '/\A[1-9][0-9]{0,17}\z/D', $run ) ) { return null; }
    foreach ( array_diff( $required, array( 'run_id' ) ) as $field ) { if ( ! is_string( $row[$field] ) ) { return null; } }
    if ( 'digikala_fresh' !== $row['source'] || 'price_unverified' !== $row['event_type']
        || 1 !== preg_match( '/\A[1-9][0-9]{0,17}\z/D', $row['product_id'] )
        || 1 !== preg_match( '/\A[a-z0-9_]{1,64}\z/D', $row['ingredient_key'] )
        || 1 !== preg_match( '/\A[a-z][a-z0-9_]{0,63}\z/D', $row['reason_code'] ) ) { return null; }
    $url_pattern = '~\Ahttps://(?:www\.)?digikala\.com/product/dkp-' . preg_quote( $row['product_id'], '~' ) . '(?:/[^?#]*)?\z~iD';
    $url_length = preg_match_all( '/./us', $row['product_url'] );
    if ( false === $url_length || $url_length > 512 || 1 !== preg_match( $url_pattern, $row['product_url'] ) ) { return null; }
    if ( 1 !== preg_match( '/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/D', $row['observed_at_utc'] )
        || null === sp_agg_parse_timestamp( $row['observed_at_utc'] . 'Z' ) || strlen( $row['audit_json'] ) > 4096 ) { return null; }
    try { $audit = json_decode( $row['audit_json'], true, 16, JSON_THROW_ON_ERROR ); }
    catch ( JsonException $e ) { return null; }
    // Reject duplicate keys and noncanonical encodings instead of overlooking hidden changes.
    try { $canonical = json_encode( $audit, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); }
    catch ( JsonException $e ) { return null; }
    if ( $canonical !== $row['audit_json'] ) { return null; }
    $audit_fields = array( 'event_type', 'source', 'product_id', 'ingredient_key', 'observed_at', 'available', 'regular_price_verified', 'rejection_reason', 'category', 'status', 'raw_status', 'variant_status', 'location' );
    if ( ! is_array( $audit ) || count( $audit ) !== count( $audit_fields ) || array_diff( $audit_fields, array_keys( $audit ) ) || array_diff( array_keys( $audit ), $audit_fields ) ) { return null; }
    foreach ( array( 'event_type', 'source', 'product_id', 'ingredient_key' ) as $field ) { if ( $audit[$field] !== $row[$field] ) { return null; } }
    if ( $audit['rejection_reason'] !== $row['reason_code'] || true !== $audit['available'] || false !== $audit['regular_price_verified']
        || ! is_string( $audit['category'] ) || strlen( $audit['category'] ) > 450 || 1 !== preg_match( '/\A\[(FF|DF),/', $audit['category'] )
        || ! is_string( $audit['observed_at'] ) ) { return null; }
    if ( 'rejected' !== $audit['status'] || ! is_string( $audit['raw_status'] ) || strlen( $audit['raw_status'] ) > 32
        || 'marketable' !== strtolower( trim( $audit['raw_status'] ) ) || ! is_string( $audit['variant_status'] )
        || strlen( $audit['variant_status'] ) > 32 || 'marketable' !== strtolower( trim( $audit['variant_status'] ) )
        || ! is_array( $audit['location'] ) ) { return null; }
    $loc = $audit['location']; $loc_fields = array( 'city', 'province', 'region', 'verified', 'status' );
    if ( count( $loc ) !== count( $loc_fields ) || array_diff( $loc_fields, array_keys( $loc ) )
        || null !== $loc['city'] || null !== $loc['province'] || null !== $loc['region']
        || false !== $loc['verified'] || 'unknown' !== $loc['status'] ) { return null; }
    $observed = sp_agg_parse_timestamp( $audit['observed_at'] );
    if ( null === $observed || gmdate( 'Y-m-d H:i:s', $observed['ts'] ) !== $row['observed_at_utc'] ) { return null; }
    return array(
        'identity' => array( $run, $row['source'], $row['product_id'], $row['ingredient_key'], $row['observed_at_utc'] ),
        'content' => array( $row['event_type'], $row['reason_code'], $row['product_url'], $audit['category'], $audit['status'], $audit['raw_status'], $audit['variant_status'] ),
    );
}

/** Comparison only. A matching result does not prove provenance, successful commit or run validity. */
function sp_compare_invalidation_retry_rows( array $existing, array $incoming ): array {
    $a = sp_invalidation_retry_normalize_row( $existing );
    $b = sp_invalidation_retry_normalize_row( $incoming );
    if ( null === $a || null === $b ) { return array( 'status' => 'invalid_input' ); }
    if ( $a['identity'] !== $b['identity'] ) { return array( 'status' => 'different_identity' ); }
    return array( 'status' => $a['content'] === $b['content'] ? 'matching_retry' : 'conflict' );
}
