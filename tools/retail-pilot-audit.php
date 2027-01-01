<?php
/**
 * Read-only A2 live-payload replay, for PHP CLI outside WordPress.
 * Usage: php tools/retail-pilot-audit.php private-observations.json
 * No network, options, WP bootstrap, database writes, or publication.
 */
if ( PHP_SAPI !== 'cli' || defined( 'ABSPATH' ) ) {
	exit( 2 );
}
define( 'ABSPATH', __DIR__ );
function add_action( ...$args ) {} // Register nothing in this isolated process.

function pilot_fail( $reason ) {
	fwrite( STDERR, $reason . PHP_EOL );
	exit( 2 );
}
function pilot_summary( $proposal ) {
	if ( ! is_array( $proposal ) ) { return null; }
	return array(
		'price_toman' => $proposal['p'],
		'variant' => $proposal['variant_name'],
		'unit' => $proposal['samples'][0]['unit'],
		'samples' => array_map( static function ( $sample ) {
			return array_intersect_key( $sample, array_flip( array( 'id', 'title', 'qty', 'unit', 'brand_name', 'unit_price', 'currency_basis', 'rrp_price_rial', 'selling_price_rial' ) ) );
		}, $proposal['samples'] ),
		'brands' => array_map( static function ( $b ) {
			return array_intersect_key( $b, array_flip( array( 'brand_name', 'price', 'sample_count' ) ) );
		}, $proposal['brands'] ),
		'recommended_brand_ids' => $proposal['recommended_brand_ids'],
		'review_reasons' => $proposal['review_reasons'],
	);
}

if ( $argc !== 2 || ! is_file( $argv[1] ) || filesize( $argv[1] ) > 2 * 1024 * 1024 ) {
	pilot_fail( 'Missing, oversize or invalid input' );
}
try {
	$raw = file_get_contents( $argv[1] );
	$input = json_decode( $raw, true, 128, JSON_THROW_ON_ERROR );
} catch ( Throwable $e ) {
	pilot_fail( 'Invalid JSON' );
}
$keys = array( 'egg', 'milk', 'butter', 'cream', 'flour', 'sugar', 'oil', 'rice', 'whitecheese', 'yogurt', 'chicken', 'tomatopaste' );
if ( ! is_array( $input ) || 'digikala_fresh' !== ( $input['source'] ?? null ) || ! is_array( $input['samples'] ?? null )
	|| array_diff( $keys, array_keys( $input['samples'] ) ) || array_diff( array_keys( $input['samples'] ), $keys ) ) {
	pilot_fail( 'Unexpected source or ingredient scope' );
}
$stamp = $input['captured_at'] ?? '';
if ( ! is_string( $stamp ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $stamp ) ) {
	pilot_fail( 'Explicit timed capture required' );
}
try { $observed = new DateTimeImmutable( $stamp ); } catch ( Throwable $e ) { pilot_fail( 'Invalid capture time' ); }
if ( $observed->getTimestamp() > time() + 300 || $observed->getTimestamp() < time() - 7 * 86400 ) {
	pilot_fail( 'Stale or future capture' );
}
// Independently observed UI comparisons are supplied by the operator. The
// script checks arithmetic consistency, not authenticity or data-use permission.
$matches = $input['currency_reconciliation'] ?? array();
$ids = array();
$has_discount = false;
if ( ! is_array( $matches ) ) { pilot_fail( 'Invalid reconciliation' ); }
foreach ( $matches as $m ) {
	if ( ! is_array( $m ) || ! is_int( $m['id'] ?? null ) || $m['id'] <= 0 || isset( $ids[ $m['id'] ] )
		|| ! is_int( $m['raw_regular'] ?? null ) || ! is_int( $m['raw_selling'] ?? null )
		|| ! is_int( $m['ui_regular_toman'] ?? null ) || ! is_int( $m['ui_selling_toman'] ?? null )
		|| $m['raw_selling'] < 1 || $m['raw_regular'] < $m['raw_selling']
		|| $m['raw_regular'] !== 10 * $m['ui_regular_toman'] || $m['raw_selling'] !== 10 * $m['ui_selling_toman'] ) {
		pilot_fail( 'Currency comparison failed' );
	}
	$ids[ $m['id'] ] = true;
	$has_discount = $has_discount || $m['raw_regular'] > $m['raw_selling'];
}
if ( count( $ids ) < 2 || ! $has_discount ) { pilot_fail( 'Need two distinct reconciliations including a discounted SKU' ); }
// This is isolated validation against a captured input only. No production
// configuration is read or modified.
define( 'SP_RETAIL_FRESH_IRR_CONFIRMED', true );
foreach ( array( 'helpers', 'recipe-data', 'price-fetch' ) as $module ) {
	require_once __DIR__ . '/../theme/inc/' . $module . '.php';
}
$conflicts = $input['availability_mismatch'] ?? array();
if ( ! is_array( $conflicts ) ) { pilot_fail( 'Invalid conflict list' ); }
foreach ( $conflicts as $id ) {
	if ( ! is_int( $id ) || $id < 1 ) { pilot_fail( 'Invalid conflicted ID' ); }
}
$report = array(
	'capture_sha256' => hash( 'sha256', $raw ),
	'captured_at' => $observed->format( DATE_ATOM ),
	'php_version' => PHP_VERSION,
	'input_ingredients' => count( $keys ),
	'currency_reconciliation_count' => count( $ids ),
	'discount_compared' => $has_discount,
	'publication_allowed' => false,
	'data_use_permission_verified' => false,
	'freshness_and_seller_coverage_verified' => false,
	'availability_conflicts_held' => $conflicts,
	'rows' => array(),
);
$map = sp_retail_map();
$policy = sp_retail_reference_defaults();
$report['reference_policy'] = $policy;
foreach ( $keys as $key ) {
	$entry = $input['samples'][ $key ];
	if ( ! is_array( $entry ) || ( $entry['query'] ?? null ) !== $map[ $key ][0] || 200 !== ( $entry['status'] ?? null )
		|| ! is_array( $entry['products'] ?? null ) || ! array_is_list( $entry['products'] ) || count( $entry['products'] ) > 250 ) {
		pilot_fail( 'Invalid query or response: ' . $key );
	}
	$products = $entry['products'];
	$raw_result = sp_retail_build_candidate( $key, $products, $observed, null );
	// The original raw record is never modified to fabricate stock status.
	$usable = array_values( array_filter( $products, static function ( $p ) use ( $conflicts ) {
		return ! is_array( $p ) || ! in_array( $p['id'] ?? null, $conflicts, true );
	} ) );
	$result = sp_retail_build_candidate( $key, $usable, $observed, null, $policy[ $key ] ?? null );
	$proposal = $result['proposal'];
	$validation = null;
	if ( is_array( $proposal ) ) {
		$proposal['run_id'] = 'isolated-live-pilot';
		$validation = sp_retail_validate_candidate( $key, $proposal );
	}
	$variants = array_map( 'pilot_summary', $result['diagnostic']['variant_candidates'] ?? array() );
	$report['rows'][ $key ] = array(
		'raw_count' => count( $products ),
		'raw_marketable_count' => count( array_filter( $products, static function ( $p ) {
			return is_array( $p ) && 'marketable' === ( $p['status'] ?? null ) && ( $p['default_variant']['price']['rrp_price'] ?? 0 ) > 0;
		} ) ),
		'excluded_known_conflicts' => count( $products ) - count( $usable ),
		'raw_engine_status' => $raw_result['diagnostic']['status'],
		'engine_status' => $result['diagnostic']['status'],
		'adapter_counts' => $result['diagnostic']['counts'],
		'reasons' => $result['diagnostic']['reasons'],
		'proposal' => pilot_summary( $proposal ),
		'passes_isolated_candidate_validation' => is_array( $validation ),
		'held_variant_candidates' => $variants,
	);
}
$report['validated_candidates'] = count( array_filter( $report['rows'], static function ( $r ) { return $r['passes_isolated_candidate_validation']; } ) );
$report['status'] = $report['validated_candidates'] === count( $keys ) ? 'structural_pilot_complete_not_release_ready' : 'held_partial_pilot';
echo json_encode( $report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR ) . PHP_EOL;
exit( 0 ); // A completed audit is not a release-ready result.
