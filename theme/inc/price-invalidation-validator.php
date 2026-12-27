<?php
/**
 * Draft in-memory validation for Digikala price-unverified events.
 * Does not establish event provenance, insert rows, check a run, or activate hooks.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function sp_validate_price_invalidation_event( int $run_id, array $event, array $audit, array $context ): array {
    $reject = static function ( string $reason ): array { return array( 'ok' => false, 'reason' => $reason ); };
    if ( $run_id <= 0 ) { return $reject( 'invalid_run_id' ); }
    if ( ! function_exists( 'sp_agg_parse_timestamp' ) ) { return $reject( 'missing_timestamp_parser' ); }
    $allowed_fields = array( 'source', 'product_id', 'ingredient_key', 'observed_at', 'available', 'regular_price_verified' );
    if ( count( $event ) !== count( $allowed_fields ) || array_diff( $allowed_fields, array_keys( $event ) ) || array_diff( array_keys( $event ), $allowed_fields ) ) {
        return $reject( 'invalid_event_fields' );
    }
    if ( 'digikala_fresh' !== $event['source'] ) { return $reject( 'unsupported_source' ); }
    if ( ! is_string( $event['product_id'] ) || 1 !== preg_match( '/\A[1-9][0-9]{0,17}\z/D', $event['product_id'] ) ) { return $reject( 'invalid_product_id' ); }
    if ( ! is_string( $event['ingredient_key'] ) || 1 !== preg_match( '/\A[a-z0-9_]{1,64}\z/D', $event['ingredient_key'] )
        || ! is_string( $context['ingredient_key'] ?? null ) || $event['ingredient_key'] !== $context['ingredient_key'] ) {
        return $reject( 'ingredient_mismatch' );
    }
    if ( true !== $event['available'] || false !== $event['regular_price_verified'] ) { return $reject( 'invalid_event_status' ); }
    if ( ! is_string( $event['observed_at'] ) || ! is_string( $context['now'] ?? null ) ) { return $reject( 'invalid_timestamp' ); }
    $observed = sp_agg_parse_timestamp( $event['observed_at'] );
    $now = sp_agg_parse_timestamp( $context['now'] );
    if ( null === $observed || null === $now ) { return $reject( 'invalid_timestamp' ); }
    if ( $observed['ts'] > $now['ts'] ) { return $reject( 'future_timestamp' ); }
    if ( $now['ts'] - $observed['ts'] > 7 * 86400 ) { return $reject( 'stale_event' ); }
    foreach ( array( 'source', 'product_id', 'ingredient_key', 'observed_at', 'available' ) as $field ) {
        if ( ! array_key_exists( $field, $audit ) || $audit[$field] !== $event[$field] ) { return $reject( 'audit_identity_mismatch' ); }
    }
    $reasons = array( 'missing_price_payload', 'membership_locked_price', 'invalid_order_limit', 'wholesale_min_order_limit',
        'invalid_selling_price', 'missing_regular_price', 'regular_price_below_selling_price', 'invalid_discount_percent',
        'unverified_discounted_regular_price', 'ambiguous_or_invalid_quantity', 'unrealistic_package_quantity',
        'inconsistent_package_size', 'unrealistic_unit_price' );
    if ( 'price_unverified' !== ( $audit['event_type'] ?? null ) || 'rejected' !== ( $audit['status'] ?? null )
        || ! is_string( $audit['rejection_reason'] ?? null ) || ! in_array( $audit['rejection_reason'], $reasons, true ) ) {
        return $reject( 'invalid_audit_event' );
    }
    if ( ! is_string( $audit['raw_status'] ?? null ) || ! is_string( $audit['variant_status'] ?? null )
        || 'marketable' !== strtolower( trim( $audit['raw_status'] ) )
        || 'marketable' !== strtolower( trim( $audit['variant_status'] ) )
        || ! is_array( $audit['location'] ?? null ) ) { return $reject( 'invalid_audit_status' ); }
    $url = $audit['product_url'] ?? null;
    $url_pattern = '~\Ahttps://(?:www\.)?digikala\.com/product/dkp-' . preg_quote( $event['product_id'], '~' ) . '(?:/[^?#]*)?\z~iD';
    if ( ! is_string( $url ) || 1 !== preg_match( $url_pattern, $url ) ) { return $reject( 'invalid_product_url' ); }
    $category = $audit['extraction']['category'] ?? null;
    if ( ! is_string( $category ) || 1 !== preg_match( '/\A\[(FF|DF),/', $category ) ) { return $reject( 'unverified_category' ); }
    return array( 'ok' => true, 'reason' => null, 'event' => $event, 'audit' => $audit, 'run_id' => $run_id );
}
