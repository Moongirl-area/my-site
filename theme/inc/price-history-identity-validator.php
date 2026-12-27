<?php
/** Read-only helper for a future history writer; no persistence or hooks. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
function sp_history_validate_identity( array $row ): array {
    $required = array( 'price_scope', 'ingredient_key', 'compatibility_key', 'brand_id', 'geographic_scope', 'identity_hash' );
    foreach ( $required as $name ) {
        if ( ! array_key_exists( $name, $row ) || ! is_string( $row[$name] ) ) {
            return array( 'valid' => false, 'reason' => 'missing_or_invalid_field', 'field' => $name );
        }
    }
    if ( 1 !== preg_match( '/\A[0-9a-f]{64}\z/D', $row['identity_hash'] ) ) {
        return array( 'valid' => false, 'reason' => 'invalid_hash_format' );
    }
    if ( ! function_exists( 'sp_price_history_identity_hash' ) ) {
        return array( 'valid' => false, 'reason' => 'missing_hash_helper' );
    }
    try {
        $expected = sp_price_history_identity_hash( $row['price_scope'], $row['ingredient_key'], $row['compatibility_key'], $row['brand_id'], $row['geographic_scope'] );
    } catch ( Throwable $e ) {
        return array( 'valid' => false, 'reason' => 'invalid_identity' );
    }
    // Require canonical stored identity: aliases such as esfahan/اصفهان must be
    // converted by the caller before writing, otherwise preflight hashes differ.
    if ( ! in_array( $row['price_scope'], array( 'reference', 'brand' ), true )
        || $row['ingredient_key'] !== trim( $row['ingredient_key'] )
        || $row['compatibility_key'] !== trim( $row['compatibility_key'] )
        || ( '' !== $row['brand_id'] && 1 !== preg_match( '/\A[a-z0-9][a-z0-9_-]*\z/D', $row['brand_id'] ) )
        || 1 !== preg_match( '/\A[a-z][a-z0-9_-]{1,47}\z/D', $row['geographic_scope'] ) ) {
        return array( 'valid' => false, 'reason' => 'noncanonical_identity' );
    }
    try {
        $canonical_json = json_encode( array( $row['price_scope'], $row['ingredient_key'], $row['compatibility_key'], $row['brand_id'], $row['geographic_scope'] ), JSON_THROW_ON_ERROR );
    } catch ( JsonException $e ) {
        return array( 'valid' => false, 'reason' => 'invalid_identity' );
    }
    if ( ! hash_equals( $expected, hash( 'sha256', $canonical_json ) ) ) {
        return array( 'valid' => false, 'reason' => 'noncanonical_identity' );
    }
    if ( ! hash_equals( $expected, $row['identity_hash'] ) ) {
        return array( 'valid' => false, 'reason' => 'identity_hash_mismatch' );
    }
    return array( 'valid' => true, 'reason' => null );
}
