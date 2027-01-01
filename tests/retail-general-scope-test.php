<?php
/** General retail reference regression: synthetic data, no network or WP DB. */
define( 'ABSPATH', __DIR__ );
define( 'SP_RETAIL_ENGINE_ENABLED', true );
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
check( sp_retail_engine_enabled() && null === sp_retail_engine_city(), 'general scope enabled without city' );
check( ! sp_retail_scope_matches( array( 'city' => null ), null ), 'missing scope is not general' );
check( sp_retail_scope_matches( array( 'city' => 'tehran' ), 'tehran' ), 'legacy named city readable' );
check( ! sp_retail_scope_matches( array( 'scope' => 'general', 'city' => 'tehran' ), 'tehran' ), 'contradictory scope rejected' );
$egg = product( 111, 'تخم مرغ تازه کاله بسته ۱۲ عددی', 5000000, 3600000, '', null );
$other = product( 112, 'تخم مرغ تازه تلاونگ بسته ۲۰ عددی', 7100000, 5325000, '', null );
$one = general_candidate( 'egg', array( $egg ) )['proposal'];
check( $one && 41667 === $one['p'] && 'general' === $one['scope'] && null === $one['city'], 'unknown-city proposal uses regular price and count' );
check( null === $one['samples'][0]['location']['city'] && false === $one['samples'][0]['location']['verified'], 'no invented city or verified flag' );
check( 'explicit_irr' === $one['samples'][0]['currency_basis'] && 3600000 === $one['samples'][0]['selling_price_rial'], 'independent raw price fields preserved' );
check( isset( $one['brands']['kalleh'] ), 'known brand found from title' );
$two = general_candidate( 'egg', array( $egg, $other ) )['proposal'];
check( $two && 38583 === $two['p'] && isset( $two['brands']['kalleh'], $two['brands']['telavang'] ), 'two title-based brands and median of normal unit prices' );
$located = $egg; $located['location'] = array( 'city' => 'karaj', 'verified' => true );
check( general_candidate( 'egg', array( $located ) )['proposal']['samples'][0]['location']['city'] === 'karaj', 'known geography retained, not required' );
check( null === sp_retail_build_candidate( 'egg', array( $located ), current_datetime(), 'tehran' )['proposal'], 'optional named city restriction still enforced' );
$bad = $egg; $bad['default_variant']['price']['currency'] = 'IRT';
check( null === general_candidate( 'egg', array( $bad ) )['proposal'], 'explicit Toman rejected instead of divided by ten' );
$bad = $egg; $bad['currency'] = 'USD';
check( null === general_candidate( 'egg', array( $bad ) )['proposal'], 'contradictory currency rejected' );
$bad = $egg; unset( $bad['default_variant']['price']['rrp_price'] );
check( null === general_candidate( 'egg', array( $bad ) )['proposal'], 'selling price cannot replace regular price' );
$bad = $egg; $bad['status'] = 'out_of_stock';
check( null === general_candidate( 'egg', array( $bad ) )['proposal'], 'out-of-stock rejected' );
$amb = $egg; unset( $amb['default_variant']['price']['currency'] );
$held = general_candidate( 'egg', array( $amb ) )['proposal'];
check( $held && 'source_convention_irr' === $held['samples'][0]['currency_basis'], 'missing currency remains provisional, not invented explicit evidence' );
$held['run_id'] = 'synthetic-held';
check( null === sp_retail_validate_candidate( 'egg', $held ), 'unconfirmed source currency cannot pass admin validation' );
$generic = product( 131, 'شکر سفید ۱ کیلوگرم', 800000, null, '', null );
$g = general_candidate( 'sugar', array( $generic ) )['proposal'];
check( $g && 80000 === $g['p'] && array() === $g['brands'], 'generic suggestion with no fabricated brand' );

function complete_general_run( $items ) {
	$job = sp_retail_new_job();
	check( 'general' === $job['scope'] && null === $job['city'], 'job explicit general scope' );
	foreach ( array_keys( $job['queue'] ) as $query ) {
		check( sp_retail_record_query( $job, $query, in_array( 'egg', $job['queue'][$query], true ) ? $items : array(), current_datetime() ), 'query recorded' );
	}
	update_option( 'sp_retail_job', $job );
	check( sp_retail_finish( $job ), 'general run finished' );
	return sp_price_proposals();
}
update_option( 'sp_prices', array( 'egg' => 13000 ) );
$old = get_option( 'sp_prices' );
check( array() === complete_general_run( array( $amb ) ), 'assumed currency not reviewable before sign-off' );
check( get_option( 'sp_prices' ) === $old, 'collection does not write established prices' );
// Test-only switch: this simulates independent verification, not real source proof.
define( 'SP_RETAIL_FRESH_IRR_CONFIRMED', true );
check( isset( sp_price_proposals()['egg'] ), 'convention-confirmed assumed currency can be individually reviewed' );
$props = complete_general_run( array( $egg, $other ) );
check( isset( $props['egg'] ) && 38583 === $props['egg']['p'], 'general proposal reviewable' );
$wrong = $props['egg']; unset( $wrong['scope'] );
check( null === sp_retail_validate_candidate( 'egg', $wrong ), 'unmarked scope cannot be approved' );
$wrong = $props['egg']; $wrong['samples'][0]['total'] = 360000;
check( null === sp_retail_validate_candidate( 'egg', $wrong ), 'discount substitution cannot pass approval' );
$wrong = $props['egg']; $wrong['samples'][0]['currency_basis'] = 'invented';
check( null === sp_retail_validate_candidate( 'egg', $wrong ), 'unrecognized currency provenance blocked' );
check( sp_retail_public_snapshot( 'egg', sp_price_info()['egg'] )['options'] === array(), 'pending suggestions are not public' );
$post = array(
	'approve' => array( 'egg' => '1' ), 'brand_approve' => array( 'egg' => array( 'kalleh' => '1', 'telavang' => '1' ) ),
	'price_version' => sp_retail_fingerprint( get_option( 'sp_prices', array() ) ),
	'proposal_version' => sp_retail_fingerprint( $props ),
);
check( sp_retail_save_admin_prices( $post, 7 )['ok'], 'explicit administrator approval' );
$price = sp_price_info()['egg'];
$public = sp_retail_public_snapshot( 'egg', $price );
check( 'current' === $public['status'] && str_contains( $public['scope'], 'مرجع عمومی' ) && count( $public['options'] ) === 3, 'public generic plus two approved brands, truthful scope' );
$encoded = json_encode( $public );
check( ! preg_match( '/digikala|rrp_price_rial|product_url|currency_basis/i', $encoded ), 'retailer and internal proof private' );
$choice = sp_retail_resolve_user_choice( 'egg', array( 'p' => 41667, 'retail_choice' => array( 'id' => 'kalleh', 'version' => $public['version'] ) ), 'عدد' );
check( $choice && 41667.0 === $choice['p'], 'explicit user brand choice still works' );
$saved = get_option( 'sp_prices' );
$job = sp_retail_new_job(); $job['errors'][] = 'synthetic failure'; update_option( 'sp_retail_job', $job );
check( sp_retail_finish( $job ) && get_option( 'sp_prices' ) === $saved, 'incomplete refresh preserves prior prices' );
check( sp_retail_public_snapshot( 'egg', sp_price_info()['egg'] )['status'] === 'previous', 'stale reference retained but not a new offer' );
$policy = sp_retail_reference_defaults();
check( sp_retail_reference_validate( $policy ) === $policy, 'all default reference types valid' );
$bad_policy = $policy; $bad_policy['milk'] = 'arbitrary_group';
check( null === sp_retail_reference_validate( $bad_policy ), 'unrecognized type rejected' );
$milks = array(
	product( 201, 'شیر پرچرب کاله ۱ لیتری', 2000000, null, 'کاله', null ),
	product( 202, 'شیر پرچرب پگاه ۱ لیتری', 2200000, null, 'پگاه', null ),
	product( 203, 'شیر پرچرب میهن ۱ لیتری', 2400000, null, 'میهن', null ),
	product( 204, 'شیر پرچرب هراز ۱ لیتری', 26000000, null, 'هراز', null ),
	product( 205, 'شیر کم چرب دومینو ۱ لیتری', 1700000, null, 'دومینو', null ),
);
$selected = sp_retail_build_candidate( 'milk', $milks, current_datetime(), null, $policy['milk'] );
$proposal = $selected['proposal'];
check( is_array( $proposal ) && $proposal['compatibility_key'] === $policy['milk'] && $proposal['p'] === 220000, 'configured type selected without combining fat levels' );
check( count( $proposal['brands'] ) === 3 && isset( $selected['diagnostic']['reasons']['extreme_cross_brand_price_held'] ) && ! in_array( 204, array_column( $proposal['samples'], 'id' ), true ), 'extreme brand held and remaining median recomputed' );
$proposal['run_id'] = 'policy-test';
check( null !== sp_retail_validate_candidate( 'milk', $proposal ), 'selected candidate independently validated' );
$missing = sp_retail_build_candidate( 'milk', array( $milks[4] ), current_datetime(), null, $policy['milk'] );
check( null === $missing['proposal'] && 'configured_reference_type_held' === $missing['diagnostic']['status'], 'no substitution when default type missing' );
$pair = sp_retail_build_candidate( 'milk', array( $milks[0], $milks[3] ), current_datetime(), null, $policy['milk'] );
check( null === $pair['proposal'], 'two extremely different brands held without choosing cheapest' );
check( array( 'too_low' ) === sp_retail_extreme_brands( array( 'typical1' => 100, 'typical2' => 110, 'too_low' => 10 ) ), 'symmetric low-price outlier held' );
$props = complete_general_run( array( $egg, $other ) );
check( isset( $props['egg'] ), 'new policy run completed' );
$changed = $policy; $changed['milk'] = 'milk_low_fat|fat:low_fat';
update_option( 'sp_retail_reference_policy', $changed );
check( array() === sp_retail_reviewable_proposals(), 'policy change invalidates old proposals' );
$job = sp_retail_new_job();
update_option( 'sp_retail_reference_policy', $policy );
check( ! sp_retail_record_query( $job, array_key_first( $job['queue'] ), array(), current_datetime() ), 'policy change during job blocks collection' );
echo "PASS: $n checks (general scope synthetic integration, no network)\n";
