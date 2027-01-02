<?php
/** Activation state regression: isolated options, no network or WordPress DB. */
define( 'ABSPATH', __DIR__ );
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
function general_candidate( $key, $items ) {
	return sp_retail_build_candidate( $key, $items, current_datetime(), null );
}

function activation_version() { return sp_retail_fingerprint( get_option( 'sp_retail_activation', array() ) ); }
check( sp_retail_activation_managed() && ! sp_retail_engine_enabled() && ! sp_retail_fresh_currency_confirmed(), 'off by default' );
sp_fetch_prices();
check( ! get_option( 'sp_retail_job' ) && 0 === $GLOBALS['calls'], 'disabled collection never calls source' );
check( ! sp_retail_set_activation( 'enable', true, false, 7, activation_version() ), 'currency confirmation required' );
check( ! sp_retail_set_activation( 'enable', false, true, 7, activation_version() ), 'source confirmation required' );
check( ! sp_retail_set_activation( 'enable', true, true, 0, activation_version() ), 'actor required' );
check( ! sp_retail_set_activation( 'enable', true, true, 7, 'stale' ), 'stale form rejected' );
$lock = sp_retail_engine_lock();
check( ! sp_retail_set_activation( 'enable', true, true, 7, activation_version() ), 'worker mutex respected' );
sp_retail_engine_unlock( $lock );
$prices = array( 'egg' => array( 'p' => 10000, 'src' => 'manual', 'date' => '2026-12-26' ) );
$legacy_props = array( 'egg' => array( 'p' => 12345 ) );
update_option( 'sp_prices', $prices );
update_option( 'sp_price_proposals', $legacy_props );
check( sp_retail_set_activation( 'enable', true, true, 7, activation_version() ), 'enable confirmed' );
$id = sp_retail_activation_id();
check( is_string( $id ) && sp_retail_engine_enabled() && sp_retail_fresh_currency_confirmed(), 'activation enables source convention' );
check( ! sp_retail_activation_matches( array() ) && sp_retail_activation_matches( array( 'activation_id' => $id ) ), 'old logs held' );
check( get_option( 'sp_prices' ) === $prices && get_option( 'sp_price_proposals' ) === $legacy_props && 0 === $GLOBALS['calls'], 'activation changes no prices and does not fetch' );
check( sp_retail_set_activation( 'enable', true, true, 7, activation_version() ) && $id === sp_retail_activation_id(), 'enable is idempotent' );
$job = sp_retail_new_job();
check( $id === $job['activation_id'], 'job bound to activation' );
update_option( 'sp_retail_job', $job );
check( sp_retail_set_activation( 'disable', false, false, 7, activation_version() ), 'pause succeeds' );
sp_retail_batch();
check( 0 === $GLOBALS['calls'] && $job === get_option( 'sp_retail_job' ), 'paused job does not fetch or disappear' );
check( ! sp_retail_engine_enabled() && ! sp_retail_fresh_currency_confirmed(), 'disable closes gates' );
check( sp_retail_set_activation( 'enable', true, true, 7, activation_version() ), 'reenable succeeds' );
check( $id !== sp_retail_activation_id() && ! sp_retail_activation_matches( $job ), 'new epoch invalidates old job' );
sp_retail_batch();
check( ! get_option( 'sp_retail_job' ) && 0 === $GLOBALS['calls'], 'old job retires without HTTP' );
check( 'incomplete' === get_option( 'sp_price_fetch_log' )['status'] && get_option( 'sp_price_proposals' ) === $legacy_props, 'old proposal retained but held' );
$job = sp_retail_new_job();
$egg = product( 111, 'تخم مرغ تازه کاله بسته ۱۲ عددی', 5000000, 3600000, '', null );
unset( $egg['default_variant']['price']['currency'] );
foreach ( array_keys( $job['queue'] ) as $query ) {
	check( sp_retail_record_query( $job, $query, in_array( 'egg', $job['queue'][$query], true ) ? array( $egg ) : array(), current_datetime() ), 'new query recorded' );
}
update_option( 'sp_retail_job', $job );
check( sp_retail_finish( $job ), 'new run completes' );
$log = get_option( 'sp_price_fetch_log' );
check( 'complete' === $log['status'] && sp_retail_activation_matches( $log ), 'new log bound' );
$reviewable = sp_retail_reviewable_proposals();
check( isset( $reviewable['egg'] ) && 41667 === $reviewable['egg']['p'], 'current valid regular-price candidate available' );
check( get_option( 'sp_prices' ) === $prices, 'collection cannot publish' );
$approved = sp_retail_approved_row( 'egg', $reviewable['egg'], array( 'kalleh' ), current_datetime()->format( DATE_ATOM ), 7 );
check( is_array( $approved ) && 'current' === sp_retail_public_snapshot( 'egg', $approved )['status'], 'approved row exposes brand only for current activation' );
check( sp_retail_set_activation( 'disable', false, false, 7, activation_version() ) && ! sp_retail_reviewable_proposals(), 'disable hides proposals' );
check( sp_retail_set_activation( 'enable', true, true, 7, activation_version() ) && ! sp_retail_reviewable_proposals(), 'previous completed log held after reenabling' );
$snapshot = sp_retail_public_snapshot( 'egg', $approved );
check( 'previous' === $snapshot['status'] && array() === $snapshot['options'], 'old brand offer cannot be freshly selected' );
$GLOBALS['fail_write'] = 'sp_retail_activation';
check( ! sp_retail_set_activation( 'disable', false, false, 7, activation_version() ) && sp_retail_engine_enabled(), 'failed option write does not report success' );
$GLOBALS['fail_write'] = '';
$bad = get_option( 'sp_retail_activation' );
$bad['currency_verified'] = '1';
update_option( 'sp_retail_activation', $bad );
check( ! sp_retail_engine_enabled() && ! sp_retail_fresh_currency_confirmed(), 'malformed option fails closed' );
check( get_option( 'sp_prices' ) === $prices, 'prices preserved throughout' );
echo "PASS: $n retail activation checks\n";
