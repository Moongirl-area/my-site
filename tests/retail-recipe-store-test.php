<?php
/** B3 actual calculator REST handler, cost engine and review workflow in WP API stubs. */
ob_start();
require __DIR__ . '/retail-engine-integration-test.php';
ob_end_clean();
$n = 0;
$GLOBALS['meta'] = array();
$GLOBALS['uid'] = 1;
$GLOBALS['plan'] = 'pro';
function add_filter( $tag, $callback, ...$args ) { $GLOBALS['filters'][ $tag ][] = $callback; }
function apply_filters( $tag, $value, ...$args ) { foreach ( $GLOBALS['filters'][ $tag ] ?? array() as $fn ) { $value = $fn( $value, ...$args ); } return $value; }
function wp_json_encode( $data ) { return json_encode( $data ); }
function wp_slash( $data ) { return $data; } // no simulated WP escaping; real WP test in C1
function wp_cache_delete( ...$args ) {}
function metadata_exists( $type, $uid, $key ) { return array_key_exists( $key, $GLOBALS['meta'][ $uid ] ?? array() ); }
function get_user_meta( $uid, $key, $single = true ) { return $GLOBALS['meta'][ $uid ][ $key ] ?? ''; }
function add_user_meta( $uid, $key, $data, $unique = false ) {
	if ( $unique && metadata_exists( 'user', $uid, $key ) ) return false;
	$GLOBALS['meta'][ $uid ][ $key ] = $data; return true;
}
function update_user_meta( $uid, $key, $data, $prev = null ) {
	if ( ! empty( $GLOBALS['fail_meta'] ) && 'sp_calc_store' === $key ) return false;
	if ( null !== $prev && $prev !== get_user_meta( $uid, $key ) ) return false;
	$GLOBALS['meta'][ $uid ][ $key ] = $data; return true;
}
function delete_user_meta( $uid, $key ) { unset( $GLOBALS['meta'][ $uid ][ $key ] ); }
function user_can( $uid, $cap ) { return 'pro' === $GLOBALS['plan']; }
function is_user_logged_in() { return $GLOBALS['uid'] > 0; }
function get_current_user_id() { return $GLOBALS['uid']; }
function wp_generate_uuid4() { static $id = 0; return 'new-personal-quote-' . ++$id; }
function register_rest_route( $namespace, $path, $config ) { $GLOBALS['routes'][ $namespace . $path ] = $config; }
class WP_REST_Request {
	function __construct( private $body ) {}
	function get_json_params() { return $this->body; }
}
require_once __DIR__ . '/../theme/inc/phase-one.php';
require_once __DIR__ . '/../theme/inc/price-review.php';
require_once __DIR__ . '/../theme/inc/account.php';
foreach ( $GLOBALS['test_actions']['rest_api_init'] as $hook ) $hook();
$route = $GLOBALS['routes']['soodpaz/v1/store'];
check( is_callable( $route['callback'] ) && $route['permission_callback'](), 'actual authenticated route registered' );
$GLOBALS['uid'] = 0; check( ! $route['permission_callback'](), 'guest REST access refused' ); $GLOBALS['uid'] = 1;

function rec( $id, $q, $n = 2 ) {
	return array( 'id' => $id, 'name' => 'دستور ' . $id, 'kitchen' => 'sweet', 'items' => array( array( 'k' => 'egg', 'u' => 'عدد', 'q' => $q ) ), 'yq' => $n, 'yu' => 'عدد', 'margin' => 25, 'current' => 100000, 'updated' => 1798400000 );
}
function request_body( $uid, $overrides = array() ) {
	$old = sp_user_store( $uid );
	$body = array(
		'recipes' => $old['recipes'] ?? array(), 'prices' => $old['prices'] ?? array(), 'ings' => $old['ings'] ?? array(),
		'prefs' => $old['prefs'] ?? array(), 'last' => $old['last'] ?? array(), 'price_edits' => array(),
		'recipe_copies' => array(), 'price_mode' => 'per_recipe', 'store_version' => sp_review_store_version( $old ),
	);
	return array_replace( $body, $overrides );
}
function post_store( $body, $uid = 1 ) {
	$GLOBALS['uid'] = $uid;
	return ( $GLOBALS['routes']['soodpaz/v1/store']['callback'] )( new WP_REST_Request( $body ) );
}
function error_code( $r, $code ) { return is_wp_error( $r ) && $r->get_error_code() === $code; }
function cost( $uid, $id ) {
	list( , $s, $r, $i, $u ) = sp_v1_cost_context( $uid );
	return sp_v1_radar_cost( $s['recipes'][$id], $s, $r, $i, $u );
}
function quote( $id, $p, $snapshot ) { return array( 'p' => $p, 'u' => 'عدد', 'retail_choice' => array( 'id' => $id, 'version' => $snapshot['version'] ) ); }

// Build one real adapter-derived synthetic proposal, then explicit admin approval.
$GLOBALS['options'] = array( 'sp_prices' => array( 'egg' => 10000 ) );
$seed = array( 'recipes' => array( 'r1' => rec( 'r1', 4 ), 'r2' => rec( 'r2', 6 ) ), 'prices' => array(), 'recipe_reference' => array(
	'r1' => array( 'egg' => array( 'p' => 10000, 'u' => 'عدد' ) ), 'r2' => array( 'egg' => array( 'p' => 12000, 'u' => 'عدد' ) ),
) );
$GLOBALS['meta'][1]['sp_calc_store'] = $seed;
$GLOBALS['meta'][2]['sp_calc_store'] = array( 'recipes' => array( 'foreign' => rec( 'foreign', 7 ) ), 'recipe_reference' => array( 'foreign' => array( 'egg' => array( 'p' => 8000, 'u' => 'عدد' ) ) ) );
$other = sp_user_store( 2 );
$job = sp_retail_new_job();
foreach ( array_keys( $job['queue'] ) as $query ) {
	$items = in_array( 'egg', $job['queue'][$query], true ) ? array(
		product( 111, 'تخم مرغ تازه کاله بسته ۱۲ عددی', 5000000, 3600000 ),
		product( 112, 'تخم مرغ تازه تلاونگ بسته ۲۰ عددی', 7100000, 5325000, 'تلاونگ' ),
	) : array();
	sp_retail_record_query( $job, $query, $items, current_datetime() );
}
update_option( 'sp_retail_job', $job );
check( sp_retail_finish( $job ), 'completed collection' );
$props = sp_price_proposals();
check( sp_retail_save_admin_prices( array( 'approve' => array( 'egg' => '1' ), 'brand_approve' => array( 'egg' => array( 'kalleh' => '1', 'telavang' => '1' ) ),
	'price_version' => sp_retail_fingerprint( get_option( 'sp_prices' ) ), 'proposal_version' => sp_retail_fingerprint( $props ) ), 7 )['ok'], 'two brands explicitly approved' );
$public = sp_retail_public_snapshot( 'egg', sp_price_info()['egg'] );
check( cost( 1, 'r1' )['cost'] === 20000.0 && cost( 1, 'r2' )['cost'] === 36000.0, 'approved market cannot change pinned recipes' );
check( sp_user_store( 1 ) === $seed && sp_user_store( 2 ) === $other, 'admin approval does not write user stores' );

$old_tab = request_body( 1 );
$bad = $old_tab; unset( $bad['store_version'] );
check( error_code( post_store( $bad ), 'price_editor_refresh' ) && sp_user_store( 1 ) === $seed, 'unversioned editor rejected' );
$bad = $old_tab; unset( $bad['recipes'] );
check( error_code( post_store( $bad ), 'recipe_store_invalid' ) && sp_user_store( 1 ) === $seed, 'missing full-snapshot field cannot delete recipes' );
$chosen = quote( 'telavang', 35500, $public );
$result = post_store( request_body( 1, array( 'price_edits' => array( 'r1' => array( 'egg' => $chosen ) ) ) ) );
check( ! is_wp_error( $result ) && $result['ok'] && $result['store_version'] === sp_review_store_version( sp_user_store( 1 ) ), 'server receipt includes committed version' );
$selected = sp_user_store( 1 );
check( cost( 1, 'r1' )['cost'] === 71000.0 && cost( 1, 'r2' )['cost'] === 36000.0, 'exact 20-pack regular rate in one recipe, no propagation' );
check( cost( 1, 'r1' )['sale'] === 100000.0 && abs( cost( 1, 'r1' )['margin'] - 29 ) < 1e-8, 'sale and profit arithmetic preserved' );
check( $selected['recipe_personal']['r1']['egg']['retail_choice']['name'] === 'تلاونگ' && empty( $selected['manual_offers'] ), 'server receipt, not a broadcast personal offer' );
check( $result['recipe_reference']->r1['egg']['p'] === 10000 && $result['recipe_personal']->r1['egg']['p'] === 35500.0, 'UI receives canonical pinned and personal rates' );
check( error_code( post_store( $old_tab ), 'recipe_store_conflict' ) && sp_user_store( 1 ) === $selected, 'stale tab cannot overwrite adopted rate' );

// Server-owned historical copy with reference and brand receipt.
$recipes = $selected['recipes']; $recipes['copy'] = rec( 'copy', 4 );
$result = post_store( request_body( 1, array( 'recipes' => $recipes, 'recipe_copies' => array( 'copy' => 'r1' ) ) ) );
$copied = sp_user_store( 1 );
check( ! is_wp_error( $result ) && $copied['recipe_reference']['copy']['egg']['p'] === 10000, 'copy inherits pinned reference, not new market' );
check( $copied['recipe_personal']['copy']['egg'] === $copied['recipe_personal']['r1']['egg'] && cost( 1, 'copy' )['cost'] === 71000.0, 'original brand receipt and cost copied exactly' );
check( empty( $copied['manual_offers'] ) && sp_user_store( 2 ) === $other, 'copy has no propagation or cross-account write' );
$recipes['badcopy'] = rec( 'badcopy', 2 );
$bad = request_body( 1, array( 'recipes' => $recipes, 'recipe_copies' => array( 'badcopy' => 'foreign' ) ) );
check( error_code( post_store( $bad ), 'recipe_copy_invalid' ) && sp_user_store( 1 ) === $copied, 'foreign source ID blocked' );
$bad = request_body( 1, array( 'recipe_copies' => array( 'r2' => 'r1' ) ) );
check( error_code( post_store( $bad ), 'recipe_copy_invalid' ) && sp_user_store( 1 ) === $copied, 'copy cannot overwrite an existing recipe' );

// Expired brand choice returns only the target recipe/key, no partial write.
$GLOBALS['clock'] = $GLOBALS['clock']->modify( '+8 days' );
$bad = request_body( 1, array( 'price_edits' => array( 'r2' => array( 'egg' => quote( 'kalleh', 41667, $public ) ) ) ) );
$res = post_store( $bad );
check( error_code( $res, 'retail_offer_changed' ) && $res->get_error_data()['recipe_id'] === 'r2' && $res->get_error_data()['ingredient_key'] === 'egg', 'stale receipt error identifies precise affected row' );
check( sp_user_store( 1 ) === $copied && cost( 1, 'r1' )['cost'] === 71000.0, 'stale failure atomic, previously accepted price survives expiry' );
$bad['price_edits']['r2']['egg'] = array( 'p' => 41667, 'u' => 'عدد', 'quiet' => true );
$res = post_store( $bad );
check( ! is_wp_error( $res ) && cost( 1, 'r2' )['cost'] === 125001.0 && ! isset( sp_user_store( 1 )['recipe_personal']['r2']['egg']['retail_choice'] ), 'explicit retain amount as manual snapshot, not branded current price' );
check( empty( sp_user_store( 1 )['manual_offers'] ), 'expired recovery not broadcast' );
$res = post_store( request_body( 1, array( 'price_edits' => array( 'r2' => array( 'egg' => array( 'p' => null, 'u' => 'عدد' ) ) ) ) ) );
check( ! is_wp_error( $res ) && cost( 1, 'r2' )['cost'] === 36000.0, 'reset uses pinned reference, not new market' );

// Locked recipe and separate users.
$GLOBALS['plan'] = 'free'; $GLOBALS['meta'][1]['sp_admin_force_free'] = true; $GLOBALS['meta'][1]['sp_free_recipe'] = 'r1';
$before = sp_user_store( 1 ); $bad = request_body( 1 ); unset( $bad['recipes']['r2'] );
check( error_code( post_store( $bad ), 'recipe_store_conflict' ) && sp_user_store( 1 ) === $before, 'locked recipe cannot be deleted by omission' );
$bad = request_body( 1 ); $bad['recipes']['r2']['current'] = 1;
check( error_code( post_store( $bad ), 'recipe_store_conflict' ) && sp_user_store( 1 ) === $before, 'locked recipe cannot be edited' );
$res = post_store( request_body( 1, array( 'price_edits' => array( 'copy' => array( 'egg' => array( 'p' => 1, 'u' => 'عدد' ) ) ) ) ) );
check( ! is_wp_error( $res ) && sp_user_store( 1 )['recipe_personal']['copy']['egg'] === $before['recipe_personal']['copy']['egg'], 'locked price edit ignored server-side' );
check( cost( 1, 'r1' )['cost'] === 71000.0, 'subscription switch cannot alter chosen rates' );
$GLOBALS['plan'] = 'pro';

// New and explicitly empty legacy accounts plus failed writes.
$body3 = request_body( 3, array( 'recipes' => array( 'fresh' => rec( 'fresh', 2 ) ) ) );
$res = post_store( $body3, 3 );
check( ! is_wp_error( $res ) && isset( sp_user_store( 3 )['recipes']['fresh'] ), 'new account initializes uniquely' );
check( error_code( post_store( $body3, 3 ), 'recipe_store_conflict' ), 'lost first-save response cannot replay stale lease' );
$GLOBALS['meta'][4]['sp_calc_store'] = array();
$res = post_store( request_body( 4, array( 'recipes' => array( 'oldempty' => rec( 'oldempty', 2 ) ) ) ), 4 );
check( ! is_wp_error( $res ) && isset( sp_user_store( 4 )['recipes']['oldempty'] ), 'existing empty account safely initializes' );
check( ! get_option( 'sp_calc_init_lock_3' ) && ! get_option( 'sp_calc_init_lock_4' ), 'initialization mutex released' );
$GLOBALS['options']['sp_calc_init_lock_5'] = time();
$res = post_store( request_body( 5, array( 'recipes' => array( 'locked' => rec( 'locked', 2 ) ) ) ), 5 );
check( error_code( $res, 'recipe_store_conflict' ) && ! sp_user_store( 5 ), 'concurrent first-write lock fail-closed' );
$GLOBALS['fail_meta'] = true; $before = sp_user_store( 1 );
$bad = request_body( 1 ); $bad['recipes']['r1']['current'] = 222000;
check( error_code( post_store( $bad ), 'recipe_store_conflict' ) && sp_user_store( 1 ) === $before, 'failed CAS leaves saved sale and rates untouched' );
$GLOBALS['fail_meta'] = false;
check( sp_user_store( 2 ) === $other, 'other account unchanged throughout' );

// A user who starts on the free plan may still explicitly select a price in their one recipe.
$GLOBALS['plan'] = 'free'; $GLOBALS['meta'][6]['sp_admin_force_free'] = true;
$GLOBALS['clock'] = $GLOBALS['clock']->modify( '-8 days' );
$res = post_store( request_body( 6, array( 'recipes' => array( 'firstfree' => rec( 'firstfree', 2 ) ),
	'price_edits' => array( 'firstfree' => array( 'egg' => quote( 'telavang', 35500, $public ) ) ) ) ), 6 );
check( ! is_wp_error( $res ) && get_user_meta( 6, 'sp_free_recipe' ) === 'firstfree' && cost( 6, 'firstfree' )['cost'] === 35500.0, 'first free recipe receives explicitly chosen approved price' );
$GLOBALS['plan'] = 'pro';
// Real dashboard review changes only the chosen reference, and invalidates a pre-existing store lease.
$GLOBALS['meta'][7]['sp_calc_store'] = $seed;
$old_tab = request_body( 7 );
$group = sp_review_dashboard_data( 7 )['groups']['egg'];
check( sp_review_apply( 7, sp_user_store( 7 ), $group, array( 'r2', 'foreign' ), false ) === 1, 'dashboard explicit selection affects one eligible recipe' );
check( cost( 7, 'r1' )['cost'] === 20000.0 && cost( 7, 'r2' )['cost'] === 115749.0, 'dashboard reference updates only selected recipe' );
check( error_code( post_store( $old_tab, 7 ), 'recipe_store_conflict' ) && cost( 7, 'r2' )['cost'] === 115749.0, 'dashboard acceptance survives stale calculator tab' );
$GLOBALS['meta'][8]['sp_calc_store'] = 'malformed-existing-value';
$res = post_store( request_body( 8, array( 'recipes' => array( 'bad' => rec( 'bad', 2 ) ) ) ), 8 );
check( error_code( $res, 'recipe_store_conflict' ) && get_user_meta( 8, 'sp_calc_store' ) === 'malformed-existing-value', 'corrupted historical store held for review, not overwritten' );

// Unit mismatch must not reinterpret a saved amount as a different purchase unit.
$test_store = array( 'recipe_reference' => array( 'r1' => array( 'egg' => array( 'p' => 10000, 'u' => 'کیلو' ) ) ) );
check( sp_review_effective_price( $test_store, 'r1', 'egg', sp_ingredients()['egg'], sp_current_prices() ) === 0.0, 'mismatched pin produces missing price rather than wrong conversion' );
echo "PASS: $n B3 actual route and costing checks\n";
