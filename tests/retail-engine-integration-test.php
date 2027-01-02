<?php
/** Synthetic integration of the actual collector, adapter and admin proposal reader; no network or WP DB. */
define( 'ABSPATH', __DIR__ );
define( 'SP_RETAIL_ENGINE_ENABLED', true );
define( 'SP_RETAIL_REFERENCE_CITY', 'tehran' );
define( 'DAY_IN_SECONDS', 86400 );
$GLOBALS['clock'] = new DateTimeImmutable( '2026-12-27T14:00:00+03:30' );
$GLOBALS['options'] = array();
$GLOBALS['calls'] = 0;
function add_action( ...$args ) { $GLOBALS['test_actions'][ $args[0] ][] = $args[1]; }
function get_option( $key, $default = false ) { return $GLOBALS['options'][ $key ] ?? $default; }
function add_option( $key, $value, ...$args ) { if ( array_key_exists( $key, $GLOBALS['options'] ) ) { return false; } $GLOBALS['options'][ $key ] = $value; return true; }
function update_option( $key, $value, ...$args ) { if ( ( $GLOBALS['fail_write'] ?? '' ) === $key ) { return false; } $GLOBALS['options'][ $key ] = $value; return true; }
function delete_option( $key ) { unset( $GLOBALS['options'][ $key ] ); return true; }
function current_datetime() { return $GLOBALS['clock']; }
function current_time( $format ) { return current_datetime()->format( $format ); }
function wp_parse_args( $data, $defaults ) { return array_merge( $defaults, $data ); }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $value ) { return esc_html( $value ); }
function esc_url( $value ) { return esc_html( $value ); }
function admin_url( $path ) { return 'https://example.test/wp-admin/' . $path; }
function wp_nonce_field( $action ) {}
function wp_nonce_url( $url, $action ) { return $url; }
function submit_button( $text ) {}
function sp_jdate( $stamp ) { return gmdate( 'Y-m-d', $stamp ); }
class WP_Error {
	private $code; private $message; private $data;
	function __construct( $code, $message, $data = null ) { $this->code = $code; $this->message = $message; $this->data = $data; }
	function get_error_data() { return $this->data; }
	function get_error_code() { return $this->code; }
	function get_error_message() { return $this->message; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function wp_remote_get( $url, $args ) { $GLOBALS['calls']++; return $GLOBALS['http'] ?? new WP_Error( 'timeout', 'synthetic timeout' ); }
function wp_remote_retrieve_response_code( $r ) { return $r['status']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }
function wp_schedule_single_event( ...$args ) { return true; }

foreach ( array( 'helpers', 'recipe-data', 'prices', 'price-fetch' ) as $module ) {
	require_once __DIR__ . '/../theme/inc/' . $module . '.php';
}
$n = 0;
function check( $ok, $label ) {
	global $n;
	if ( ! $ok ) { throw new RuntimeException( 'FAIL: ' . $label ); }
	$n++;
}
function product( $id, $title, $rrp, $selling = null, $brand = 'کاله', $city = 'tehran' ) {
	$row = array(
		'id' => $id, 'title_fa' => $title, 'status' => 'marketable',
		'data_layer' => array( 'category' => '[FF,لبنیات]' ),
		'default_variant' => array( 'id' => $id + 100, 'status' => 'marketable', 'price' => array( 'rrp_price' => $rrp, 'selling_price' => $selling ?? $rrp, 'currency' => 'IRR' ) ),
	);
	if ( $brand ) { $row['brand'] = array( 'title_fa' => $brand ); }
	if ( $city ) { $row['location'] = array( 'city' => $city, 'verified' => true ); }
	return $row;
}
function candidate( $key, $items ) { return sp_retail_build_candidate( $key, $items, current_datetime(), 'tehran' ); }
$egg = product( 111, 'تخم مرغ تازه کاله بسته ۱۲ عددی', 5000000, 3600000 );
$one = candidate( 'egg', array( $egg ) );
check( $one['proposal']['p'] === 41667, '12-pack regular price rounded once' );
check( abs( $one['proposal']['samples'][0]['unit_price'] - 500000 / 12 ) < 1e-8, 'full precision retained' );
check( $one['proposal']['samples'][0]['selling_price_rial'] === 3600000, 'raw sale evidence retained, not used' );
check( $one['proposal']['samples'][0]['rrp_price_rial'] === 5000000 && $one['proposal']['samples'][0]['currency_raw'] === 'IRR', 'raw regular currency evidence' );
check( $one['proposal']['review'] && $one['proposal']['brands']['kalleh']['price'] === 41667, 'brand candidate with explicit review' );
$two = candidate( 'egg', array( $egg, product( 112, 'تخم مرغ تازه تلاونگ بسته ۲۰ عددی', 7100000, 5325000, 'تلاونگ' ) ) );
check( count( $two['proposal']['brands'] ) === 2, 'two real distinct brand candidates' );
check( $two['proposal']['brands']['telavang']['price'] === 35500, '20-pack non-discount price' );
$unknown = $egg; unset( $unknown['location'] );
check( null === candidate( 'egg', array( $unknown ) )['proposal'], 'unknown geography blocked' );
$other = $egg; $other['location']['city'] = 'karaj';
check( null === candidate( 'egg', array( $other ) )['proposal'], 'wrong city blocked' );
$bad = $egg; unset( $bad['default_variant']['price']['rrp_price'] );
check( null === candidate( 'egg', array( $bad ) )['proposal'], 'missing regular price rejected' );
$out = $egg; $out['default_variant']['status'] = 'out_of_stock';
check( null === candidate( 'egg', array( $out ) )['proposal'], 'unavailable never supplies price' );
check( null === candidate( 'egg', array( $egg, $bad ) )['proposal'], 'same ID invalid variant suppresses available' );
check( null === candidate( 'egg', array( $egg, $out ) )['proposal'], 'same ID unavailable suppresses available' );
check( count( candidate( 'egg', array( $egg, $egg ) )['proposal']['samples'] ) === 1, 'identical duplicate does not vote twice' );
$diff = $egg; $diff['id'] = 113; $diff['default_variant']['price']['rrp_price'] = 9000000;
check( null === candidate( 'egg', array( $egg, $diff ) )['proposal'], 'same title with conflicting price blocked' );
$multi = candidate( 'milk', array(
	product( 121, 'شیر پرچرب کاله ۱ لیتری', 1799000 ),
	product( 122, 'شیر کم چرب پگاه ۱ لیتری', 1599000, null, 'پگاه' ),
) );
check( null === $multi['proposal'] && $multi['diagnostic']['status'] === 'multiple_variants_held', 'different variants never blended or chosen by price' );
check( count( $multi['diagnostic']['variant_candidates'] ) === 2, 'separate priced variants retained for review' );
$generic = candidate( 'sugar', array( product( 131, 'شکر سفید ۱ کیلوگرم', 800000, null, '' ) ) );
check( 80000 === $generic['proposal']['p'] && ! $generic['proposal']['brands'] && $generic['proposal']['review'], 'generic price without fabricated brand' );
$pair = candidate( 'sugar', array( product( 131, 'شکر سفید ۱ کیلوگرم', 800000, null, '' ), product( 132, 'شکر سفید ۲ کیلوگرم', 9000000, null, '' ) ) );
check( null === $pair['proposal'], 'unbranded conflicting pair blocked' );
check( null === candidate( 'egg', array() )['proposal'], 'no candidate from empty response' );

$many = array();
for ( $i = 1; $i <= 31; $i++ ) {
	$many[] = product( 200 + $i, 'شکر سفید مدل ' . $i . ' وزن ۱ کیلوگرم', 800000, null, '' );
}
$limit = candidate( 'sugar', $many );
check( null === $limit['proposal'] && isset( $limit['diagnostic']['reasons']['sample_limit_requires_review'] ), 'oversized eligible evidence held without biased truncation' );
update_option( 'sp_prices', array( 'egg' => array( 'p' => 13000, 'src' => 'manual', 'date' => '2026-12-20' ) ) );
$approved = get_option( 'sp_prices' );
$old = array( 'milk' => array( 'p' => 140000, 'src' => 'digikala_fresh', 'run_id' => 'old' ) );
update_option( 'sp_price_proposals', $old );
$job = sp_retail_new_job();
check( sp_retail_engine_enabled(), 'explicit test-only release gate' );
check( $job['total'] > 12 && $job['city'] === 'tehran', 'whole catalog mapped, verified city configuration' );
foreach ( array_keys( $job['queue'] ) as $query ) {
	$items = in_array( 'egg', $job['queue'][ $query ], true ) ? array( $egg ) : array();
	check( sp_retail_record_query( $job, $query, $items, current_datetime() ), 'one query accepted' );
}
update_option( 'sp_retail_job', $job );
check( array() === sp_price_proposals(), 'active run blocks approvals' );
check( sp_retail_finish( $job ), 'completed collection persisted' );
check( get_option( 'sp_price_fetch_log' )['status'] === 'complete', 'complete status' );
check( get_option( 'sp_price_proposals' )['milk'] === $old['milk'], 'old missing ingredient evidence retained' );
check( array_keys( sp_price_proposals() ) === array( 'egg' ), 'only this run is reviewable' );
check( sp_price_proposals()['egg']['p'] === 41667, 'existing admin reader receives candidate' );
check( get_option( 'sp_prices' ) === $approved, 'collector never changes approved prices' );
ob_start();
sp_admin_page();
$html = ob_get_clean();
check( str_contains( $html, 'name="approve[egg]"' ) && ! str_contains( $html, 'name="approve[milk]"' ), 'actual admin HTML exposes only current reviewable row' );
check( str_contains( $html, '5000000 IRR' ) && str_contains( $html, '3600000' ) && str_contains( $html, 'غیرقابل تأیید' ), 'admin HTML displays raw price proof and held rows' );
$snapshot = get_option( 'sp_price_proposals' );
$job = sp_retail_new_job();
sp_retail_record_query( $job, array_key_first( $job['queue'] ), array( product( 141, 'تخم مرغ کاله بسته ۱۲ عددی', 6000000 ) ), current_datetime() );
update_option( 'sp_retail_job', $job );
$GLOBALS['http'] = new WP_Error( 'timeout', 'synthetic timeout' );
sp_retail_batch();
check( $GLOBALS['calls'] === 1, 'actual batch stops after one failed HTTP request' );
check( get_option( 'sp_price_fetch_log' )['status'] === 'incomplete', 'partial run logged separately' );
check( get_option( 'sp_price_proposals' ) === $snapshot, 'incomplete run does not replace pending rows' );
check( array() === sp_price_proposals(), 'old unverified proposals cannot be approved after failure' );
check( get_option( 'sp_prices' ) === $approved, 'reference price unchanged after failure' );

$job = sp_retail_new_job();
foreach ( array_keys( $job['queue'] ) as $query ) {
	$items = in_array( 'egg', $job['queue'][ $query ], true ) ? array( product( 151, 'تخم مرغ کاله بسته ۱۲ عددی', 7200000 ) ) : array();
	sp_retail_record_query( $job, $query, $items, current_datetime() );
}
update_option( 'sp_retail_job', $job );
$GLOBALS['fail_write'] = 'sp_price_fetch_log';
check( ! sp_retail_finish( $job ) && get_option( 'sp_price_proposals' ) === $snapshot, 'terminal log failure cannot replace previous rows even with a newer candidate' );
$GLOBALS['fail_write'] = 'sp_price_proposals';
check( sp_retail_finish( $job ), 'proposal write failure closes as incomplete' );
check( get_option( 'sp_price_fetch_log' )['status'] === 'incomplete' && get_option( 'sp_price_proposals' ) === $snapshot, 'failed proposal write preserves previous rows' );
check( array() === sp_price_proposals(), 'failed persistence cannot expose stale rows' );
$GLOBALS['fail_write'] = '';
$job = sp_retail_new_job();
foreach ( array_keys( $job['queue'] ) as $query ) {
	sp_retail_record_query( $job, $query, in_array( 'egg', $job['queue'][ $query ], true ) ? array( $egg ) : array(), current_datetime() );
}
update_option( 'sp_retail_job', $job );
check( sp_retail_finish( $job ) && isset( sp_price_proposals()['egg'] ), 'fresh successful run becomes reviewable again' );
$clock = $GLOBALS['clock'];
$GLOBALS['clock'] = $clock->modify( '+8 days' );
check( array() === sp_price_proposals(), 'sample older than seven days cannot be approved' );
$GLOBALS['clock'] = $clock;
$snapshot = get_option( 'sp_price_proposals' );
$job = sp_retail_new_job();
foreach ( array_keys( $job['queue'] ) as $query ) {
	sp_retail_record_query( $job, $query, array(), current_datetime() );
}
update_option( 'sp_retail_job', $job );
$GLOBALS['fail_write'] = 'sp_price_fetch_log';
check( ! sp_retail_finish( $job ) && get_option( 'sp_retail_job' ), 'log write failure retains blocking job' );
check( array() === sp_price_proposals(), 'no approval on terminal storage failure' );
$GLOBALS['fail_write'] = '';
check( sp_retail_finish( $job ), 'terminal persistence retry works' );
check( array() === sp_price_proposals() && get_option( 'sp_price_proposals' ) === $snapshot, 'fresh empty run preserves historical evidence only' );
$lock = sp_retail_engine_lock();
check( $lock && ! sp_retail_engine_lock(), 'shared start/worker/admin lock excludes another owner' );
sp_retail_engine_unlock( array( 'token' => 'not-owner' ) );
check( get_option( 'sp_retail_lock' ) === $lock, 'non-owner cannot unlock' );
sp_retail_engine_unlock( $lock );
check( ! get_option( 'sp_retail_lock' ), 'owner releases lock' );
$GLOBALS['http'] = array( 'status' => 429, 'body' => '' );
check( sp_retail_products( '@birds-aggs' )->get_error_code() === 'http_429', '429 retained as failure' );
$GLOBALS['http'] = array( 'status' => 200, 'body' => '{"status":200,"data":{"products":{"unexpected":"shape"}}}' );
check( sp_retail_products( '@birds-aggs' )->get_error_code() === 'format', 'non-list response rejected' );
echo "PASS: $n checks (synthetic integration, no network)\n";
