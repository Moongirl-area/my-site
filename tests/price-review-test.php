<?php
/** Standalone review and costing regression checks. */
define( 'ABSPATH', __DIR__ );
function add_action( ...$args ) {}
function get_option( $k, $d = false ) { return $GLOBALS['opts'][$k] ?? $d; }
function add_option( $k, $v, ...$args ) { if ( isset( $GLOBALS['opts'][$k] ) ) return false; $GLOBALS['opts'][$k] = $v; return true; }
function sp_user_store( $uid ) { return $GLOBALS['db'][$uid] ?? array(); }
function sp_user_plan( $uid ) { return $GLOBALS['plan'] ?? 'pro'; }
function sp_free_setup( $uid ) { return 'r1'; }
function get_user_meta( $u, $k, $s ) { return array( 'prices' => array( 'egg' => 80 ) ); }
function update_user_meta( $u, $k, $v, $before ) { if ( $before !== sp_user_store( $u ) ) return false; $GLOBALS['db'][$u] = $v; return true; }
function sp_current_prices() { return $GLOBALS['market']; }
function sp_ingredients() { return array( 'egg' => array( 'name' => 'تخم‌مرغ', 'unit' => 'عدد' ), 'flour' => array( 'name' => 'آرد', 'unit' => 'کیلو' ) ); }
function sp_units() { return array( 'عدد' => array( 'f' => 1, 'd' => 'n' ), 'کیلو' => array( 'f' => 1000, 'd' => 'm' ), 'گرم' => array( 'f' => 1, 'd' => 'm' ) ); }
function sp_fa( $n ) { return (string) $n; }
function esc_html( $s ) { return htmlspecialchars( $s, ENT_QUOTES ); }
function esc_attr( $s ) { return esc_html( $s ); }
function esc_url( $s ) { return esc_html( $s ); }
function admin_url( $s ) { return '/wp-admin/' . $s; }
function wp_nonce_field( $a, $n, $referer = false ) { echo '<input type="hidden" name="' . $n . '" value="' . hash( 'sha256', $a ) . '">'; }
function wp_json_encode( $v ) { return json_encode( $v ); }

require __DIR__ . '/../theme/inc/phase-one.php';
require __DIR__ . '/../theme/inc/price-review.php';

function eq( $label, $actual, $wanted ) {
	if ( $actual === $wanted || ( is_numeric( $actual ) && is_numeric( $wanted ) && abs( $actual - $wanted ) < 0.00001 ) ) return;
	fwrite( STDERR, $label . ': ' . var_export( $actual, true ) . ' expected ' . var_export( $wanted, true ) . PHP_EOL ); exit( 1 );
}
function rr( $id, $q, $n ) {
	return array( 'id' => $id, 'name' => 'نمونه ' . $id, 'items' => array( array( 'k' => 'egg', 'u' => 'عدد', 'q' => $q ) ),
		'yq' => $n, 'yu' => 'پرس', 'current' => 340, 'margin' => 25 );
}
function price_cost( $u, $id ) {
	list( , $store, $refs, $ings, $units ) = sp_v1_cost_context( $u );
	return sp_v1_radar_cost( $store['recipes'][$id], $store, $refs, $ings, $units )['cost'];
}
$market = array( 'egg' => 100, 'flour' => 0 );
sp_review_cutover();
$db[1] = array( 'recipes' => array( 'r1' => rr( 'r1', 4, 2 ), 'r2' => rr( 'r2', 6, 2 ) ),
	'price_baselines' => array( 'r2' => array( 'prices' => array( 'egg' => array( 'u' => 'عدد', 'p' => 90 ) ) ) ) );
$db[2] = array( 'recipes' => array( 'foreign' => rr( 'foreign', 7, 2 ) ) );
$market['egg'] = 150;
eq( 'old recipe cutover does not drift', price_cost( 1, 'r1' ), 200 );
eq( 'legacy saved basis respected', price_cost( 1, 'r2' ), 270 );
$group = sp_review_dashboard_data( 1 )['groups']['egg'];
eq( 'affected recipes', array_keys( $group['rows'] ), array( 'r1', 'r2' ) );
eq( 'per portion preview', $group['rows']['r1']['delta'], 100 );
eq( 'apply only selected and ignore foreign id', sp_review_apply( 1, $db[1], $group, array( 'r1', 'foreign' ), false ), 1 );
eq( 'selected recipe updated', price_cost( 1, 'r1' ), 300 );
eq( 'unselected recipe unchanged', price_cost( 1, 'r2' ), 270 );
eq( 'sale untouched', $db[1]['recipes']['r1']['current'], 340 );
eq( 'foreign account untouched', price_cost( 2, 'foreign' ), 350 );
$stale = $db[1];
$group = sp_review_dashboard_data( 1 )['groups']['egg'];
eq( 'second recipe remains eligible', array_keys( $group['rows'] ), array( 'r2' ) );
eq( 'dismiss without applying', sp_review_apply( 1, $db[1], $group, array_keys( $group['rows'] ), true ), 1 );
eq( 'dismiss keeps cost', price_cost( 1, 'r2' ), 270 );
eq( 'stale write fails', sp_review_apply( 1, $stale, $group, array( 'r2' ), false ), -1 );
eq( 'dismiss removes this quote', sp_review_dashboard_data( 1 )['groups'], array() );
$market['egg'] = 175;
$group = sp_review_dashboard_data( 1 )['groups']['egg'];
eq( 'new quote reappears for both', array_keys( $group['rows'] ), array( 'r1', 'r2' ) );
eq( 'apply all exactly two', sp_review_apply( 1, $db[1], $group, array_keys( $group['rows'] ), false ), 2 );
eq( 'all keeps recorded sale', $db[1]['recipes']['r2']['current'], 340 );
eq( 'applied changes survive future quote', price_cost( 1, 'r2' ), 525 );
$market['egg'] = 110;
$group = sp_review_dashboard_data( 1 )['groups']['egg'];
eq( 'falling prices offered too', $group['rows']['r1']['delta'], -130 );
$old = $db[1]; $next = $old['recipes']; $next['r3'] = rr( 'r3', 2, 1 );
$map = sp_review_rate_map( $next, $old, $market, sp_ingredients(), sp_review_cutover() );
eq( 'calculator autosave preserves accepted rate', $map['r1']['egg']['p'], 175 );
eq( 'new saved recipe starts at current rate', $map['r3']['egg']['p'], 110 );
$db[1]['prices']['egg'] = 85;
eq( 'personal purchase rate still wins', price_cost( 1, 'r1' ), 170 );
eq( 'personal price never offered for overwrite', sp_review_dashboard_data( 1 )['groups'], array() );
unset( $db[1]['prices'] );
$plan = 'free';
eq( 'read-only prescriptions excluded by plan', array_keys( sp_review_dashboard_data( 1 )['groups']['egg']['rows'] ), array( 'r1' ) );
eq( 'plan switch does not overwrite confirmed rate', price_cost( 1, 'r2' ), 525 );
$plan = 'pro';
if ( getenv( 'SP_REVIEW_RENDER' ) ) {
	echo '<!doctype html><html dir="rtl" lang="fa"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><main style="margin:12px">';
	sp_review_panel( sp_review_dashboard_data( 1 ) );
	echo '</main></html>';
} else {
	echo "Price review regression checks passed\n";
}
