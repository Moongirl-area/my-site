<?php
/**
 * Pure, test-only reconstruction of one draft event row. No database access,
 * no authorization, no provenance guarantee, and no aggregation integration.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function sp_hydrate_invalidation_row_draft( array $row, array $context ): array {
    $blocked = static function ( string $reason ): array { return array( 'ok' => false, 'reason' => $reason, 'production_ready' => false ); };
    if ( ! function_exists( 'sp_invalidation_retry_normalize_row' ) || ! function_exists( 'sp_validate_price_invalidation_event' ) ) {
        return $blocked( 'missing_dependencies' );
    }
    if ( null === sp_invalidation_retry_normalize_row( $row ) ) { return $blocked( 'invalid_stored_row' ); }
    // The draft uses at most 18 digits and must fit PHP's integer range.
    $run = (string) $row['run_id'];
    $limit = (string) PHP_INT_MAX;
    if ( strlen( $run ) > strlen( $limit ) || ( strlen( $run ) === strlen( $limit ) && strcmp( $run, $limit ) > 0 ) ) {
        return $blocked( 'run_id_out_of_range' );
    }
    try { $a = json_decode( $row['audit_json'], true, 16, JSON_THROW_ON_ERROR ); }
    catch ( JsonException $e ) { return $blocked( 'invalid_stored_row' ); }
    $event = array( 'source' => $a['source'], 'product_id' => $a['product_id'], 'ingredient_key' => $a['ingredient_key'],
        'observed_at' => $a['observed_at'], 'available' => $a['available'], 'regular_price_verified' => $a['regular_price_verified'] );
    $audit = array( 'source' => $a['source'], 'product_id' => $a['product_id'], 'ingredient_key' => $a['ingredient_key'],
        'observed_at' => $a['observed_at'], 'available' => $a['available'], 'event_type' => $a['event_type'],
        'status' => $a['status'], 'rejection_reason' => $a['rejection_reason'], 'raw_status' => $a['raw_status'],
        'variant_status' => $a['variant_status'], 'location' => $a['location'], 'product_url' => $row['product_url'],
        'extraction' => array( 'category' => $a['category'] ) );
    $validation = sp_validate_price_invalidation_event( (int) $run, $event, $audit, $context );
    if ( true !== ( $validation['ok'] ?? false ) ) { return $blocked( (string) ( $validation['reason'] ?? 'validation_failed' ) ); }
    return array( 'ok' => true, 'event' => $event, 'audit' => $audit, 'run_id' => (int) $run,
        'production_ready' => false, 'warnings' => array( 'row_provenance_unverified', 'run_not_checked', 'read_completeness_unverified', 'not_connected_to_pipeline' ) );
}
