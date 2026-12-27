<?php
/**
 * Draft in-memory precheck only. A supplied run array is not proof of a DB lock, source
 * provenance, current run state, trusted clock or authority to write. No database access.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function sp_prepare_invalidation_for_run_draft( int $run_id, array $event, array $audit, array $context, array $run ): array {
    $blocked = static function ( string $reason ): array { return array( 'ok' => false, 'status' => 'blocked', 'reason' => $reason, 'write_allowed' => false ); };
    if ( ! function_exists( 'sp_price_invalidation_draft_row' ) || ! function_exists( 'sp_agg_parse_timestamp' ) ) { return $blocked( 'missing_dependencies' ); }
    if ( $run_id <= 0 ) { return $blocked( 'invalid_run_id' ); }
    if ( ! isset( $run['id'] ) || ( ! is_int( $run['id'] ) && ! is_string( $run['id'] ) )
        || (string) $run_id !== (string) $run['id'] ) { return $blocked( 'run_identity_mismatch' ); }
    if ( 'running' !== ( $run['status'] ?? null ) || ! array_key_exists( 'finished_at_utc', $run ) || null !== $run['finished_at_utc'] ) { return $blocked( 'run_not_running' ); }
    // Geographic isolation is not yet designed for the event table; reject all city-specific cases.
    if ( 'unspecified' !== ( $run['geographic_scope'] ?? null ) ) { return $blocked( 'run_scope_not_supported' ); }
    $location = $audit['location'] ?? null;
    if ( ! is_array( $location ) || false !== ( $location['verified'] ?? null ) || 'unknown' !== ( $location['status'] ?? null ) ) { return $blocked( 'event_scope_not_supported' ); }
    foreach ( array( 'city', 'province', 'region' ) as $field ) {
        if ( ! array_key_exists( $field, $location ) || null !== $location[$field] ) { return $blocked( 'event_scope_not_supported' ); }
    }
    if ( ! is_string( $run['sources_attempted'] ?? null ) ) { return $blocked( 'invalid_run_sources' ); }
    try { $sources = json_decode( $run['sources_attempted'], false, 16, JSON_THROW_ON_ERROR ); }
    catch ( JsonException $e ) { return $blocked( 'invalid_run_sources' ); }
    if ( ! is_array( $sources ) || ! array_is_list( $sources ) || empty( $sources ) ) { return $blocked( 'invalid_run_sources' ); }
    foreach ( $sources as $source ) {
        if ( ! is_string( $source ) || ! in_array( $source, array( 'digikala_fresh', 'snapp_market' ), true ) ) { return $blocked( 'invalid_run_sources' ); }
    }
    if ( ! in_array( $event['source'] ?? null, $sources, true ) ) { return $blocked( 'source_not_in_run' ); }
    $started = $run['started_at_utc'] ?? null;
    if ( ! is_string( $started ) || 1 !== preg_match( '/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/D', $started )
        || null === sp_agg_parse_timestamp( $started . 'Z' ) ) { return $blocked( 'invalid_run_start' ); }
    $prepared = sp_price_invalidation_draft_row( $run_id, $event, $audit, $context );
    if ( true !== ( $prepared['ok'] ?? false ) ) { return $blocked( $prepared['reason'] ?? 'invalid_event' ); }
    if ( strcmp( $prepared['row']['observed_at_utc'], $started ) < 0 ) { return $blocked( 'event_before_run_start' ); }
    return array(
        'ok' => true, 'status' => 'review_only', 'write_allowed' => false,
        'row' => $prepared['row'],
        'warnings' => array( 'run_snapshot_not_locked', 'source_provenance_unverified', 'clock_not_trusted', 'not_persisted' ),
    );
}
