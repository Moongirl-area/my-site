<?php
/** B2 regression using B1's actual adapter, option stubs, and synthetic products. */
ob_start();
require __DIR__ . '/retail-engine-integration-test.php';
ob_end_clean();
$n = 0;
define( 'SP_DIR', __DIR__ . '/../theme' );
define( 'SP_URI', 'https://example.test/theme' );
function get_page_by_path( $slug ) { return null; }
function home_url( $path ) { return 'https://example.test' . $path; }
function sp_user_plan( $uid ) { return $GLOBALS['plan'] ?? 'pro'; }
function sp_free_setup( $uid ) { return 'r1'; }
function wp_generate_uuid4() { return 'synthetic-manual-id'; }
require_once __DIR__ . '/../theme/inc/price-review.php';

function run_collection( $egg_items, $sugar_items = array() ) {
	$job = sp_retail_new_job();
	foreach ( array_keys( $job['queue'] ) as $query ) {
		$keys = $job['queue'][ $query ];
		$items = in_array( 'egg', $keys, true ) ? $egg_items : ( in_array( 'sugar', $keys, true ) ? $sugar_items : array() );
		sp_retail_record_query( $job, $query, $items, current_datetime() );
	}
	update_option( 'sp_retail_job', $job );
	check( sp_retail_finish( $job ), 'completed synthetic collection' );
	return sp_price_proposals();
}
function form( $props, $extra ) {
	return $extra + array( 'proposal_version' => sp_retail_fingerprint( $props ), 'price_version' => sp_retail_fingerprint( get_option( 'sp_prices', array() ) ) );
}
$GLOBALS['options'] = array(
	'sp_prices' => array( 'egg' => 13000, 'milk' => array( 'p' => 140000, 'src' => 'manual', 'date' => '2026-12-20' ), 'old_catalog_key' => 123 ),
);
$GLOBALS['fail_write'] = '';
$egg_a = product( 111, 'تخم مرغ تازه کاله بسته ۱۲ عددی', 5000000, 3600000 );
$egg_b = product( 112, 'تخم مرغ تازه تلاونگ بسته ۲۰ عددی', 7100000, 5325000, 'تلاونگ' );
$sugar = product( 131, 'شکر سفید ۱ کیلوگرم', 800000, null, '' );
$props = run_collection( array( $egg_a, $egg_b ), array( $sugar ) );
check( isset( $props['egg'], $props['sugar'] ), 'reference proposals available in same completed run' );
check( $props['egg']['p'] === 38583 && $props['sugar']['p'] === 80000, 'precise hierarchical reference and generic price' );
$validated = sp_retail_validate_candidate( 'egg', $props['egg'] );
check( $validated && count( $validated['brands'] ) === 2, 'brand arithmetic rechecked before approval' );
check( sp_retail_validate_candidate( 'sugar', $props['sugar'] )['brands'] === array(), 'generic only is valid' );
$bad = $props['egg']; $bad['samples'][0]['total'] = 360000;
check( null === sp_retail_validate_candidate( 'egg', $bad ), 'discount substitution cannot pass approval validator' );
$bad = $props['egg']; $bad['brands']['kalleh']['price'] = 1;
check( null === sp_retail_validate_candidate( 'egg', $bad ), 'altered brand price rejected' );
$bad = $props['egg']; $bad['samples'][0]['location']['city'] = 'karaj';
check( null === sp_retail_validate_candidate( 'egg', $bad ), 'wrong sample city rejected' );

$old = get_option( 'sp_prices' );
$raw = get_option( 'sp_price_proposals' );
check( sp_retail_public_snapshot( 'egg', sp_price_info()['egg'] )['options'] === array(), 'pending proposals not public' );
ob_start(); sp_admin_page(); $html = ob_get_clean();
check( str_contains( $html, 'brand_approve[egg][kalleh]' ) && str_contains( $html, 'brand_approve[egg][telavang]' ), 'admin can explicitly tick real brand candidates' );
check( ! str_contains( $html, 'brand_approve[sugar]' ) && str_contains( $html, 'price_version' ), 'unbranded item has no invented checkbox, form versioned' );
$approve = form( $props, array( 'approve' => array( 'egg' => '1', 'sugar' => '1' ), 'brand_approve' => array( 'egg' => array( 'kalleh' => '1', 'telavang' => '1' ) ) ) );
$invalid = $approve; $invalid['brand_approve']['egg']['fake'] = '1';
check( ! sp_retail_save_admin_prices( $invalid, 7 )['ok'] && get_option( 'sp_prices' ) === $old, 'forged brand fails whole decision' );
$invalid = $approve; $invalid['reject'] = array( 'egg' => '1' );
check( ! sp_retail_save_admin_prices( $invalid, 7 )['ok'] && get_option( 'sp_prices' ) === $old, 'conflicting approve and reject refused' );
$invalid = form( $props, array( 'reject' => array( 'egg' => '1' ), 'brand_approve' => array( 'egg' => array( 'kalleh' => '1' ) ) ) );
check( ! sp_retail_save_admin_prices( $invalid, 7 )['ok'] && get_option( 'sp_prices' ) === $old, 'reject with brand selection refused' );
$invalid = $approve; $invalid['proposal_version'] = str_repeat( '0', 64 );
check( ! sp_retail_save_admin_prices( $invalid, 7 )['ok'], 'stale proposal version rejected' );
$invalid = form( $props, array( 'brand_approve' => array( 'egg' => array( 'kalleh' => '1' ) ) ) );
check( ! sp_retail_save_admin_prices( $invalid, 7 )['ok'], 'brand requires explicit reference approval' );
$invalid = $approve; $invalid['price'] = array( 'egg' => '9999' ); $invalid['price_version'] = 'bad';
check( ! sp_retail_save_admin_prices( $invalid, 7 )['ok'], 'stale price form rejected' );
$invalid['price_version'] = $approve['price_version'];
check( ! sp_retail_save_admin_prices( $invalid, 7 )['ok'], 'manual edit and approval conflict rejected' );
$GLOBALS['fail_write'] = 'sp_prices';
check( ! sp_retail_save_admin_prices( $approve, 7 )['ok'] && get_option( 'sp_prices' ) === $old && sp_price_proposals() === $props, 'single-option failure changes neither prices nor decisions' );
$GLOBALS['fail_write'] = 'sp_price_proposals';
check( sp_retail_save_admin_prices( $approve, 7 )['ok'], 'approval succeeds without a second destructive option write' );
$GLOBALS['fail_write'] = '';
$stored = get_option( 'sp_prices' );
check( $stored['egg']['p'] === 38583.0 && count( $stored['egg']['retail_approval']['brands'] ) === 2, 'general and two explicitly selected brands atomic' );
check( $stored['sugar']['p'] === 80000.0 && $stored['sugar']['retail_approval']['brands'] === array(), 'generic fallback atomically published' );
check( $stored['milk'] === $old['milk'] && $stored['old_catalog_key'] === 123, 'unrelated and unknown legacy prices preserved' );
check( get_option( 'sp_price_proposals' ) === $raw && sp_price_proposals() === array(), 'raw evidence retained, consumed suggestions hidden' );
check( $stored['egg']['retail_approval']['source'] === 'digikala_fresh' && $stored['egg']['retail_approval']['evidence'][0]['rrp_price_rial'] > 0, 'internal approval audit retains source and raw price' );
check( ! sp_retail_save_admin_prices( $approve, 7 )['ok'] && get_option( 'sp_prices' ) === $stored, 'replayed stale approval cannot mutate prices' );
$data = sp_calculator_data();
$public = $data['ingredients']['egg']['retail'];
check( $public['status'] === 'current' && $public['scope'] === 'تهران' && count( $public['options'] ) === 3, 'public general plus two brand options with scope' );
check( $data['ingredients']['egg']['src'] === '' && $data['ingredients']['egg']['p'] === 38583.0, 'public price is approved general, source label hidden' );
$encoded = json_encode( $data, JSON_UNESCAPED_UNICODE );
check( ! str_contains( $encoded, 'digikala' ) && ! str_contains( $encoded, 'دیجی‌کالا' ) && ! str_contains( $encoded, 'rrp_price_rial' ) && ! str_contains( $encoded, 'product_url' ), 'public JSON never exposes source or proof' );
check( count( $data['ingredients']['sugar']['retail']['options'] ) === 1 && $data['ingredients']['sugar']['retail']['options'][0]['id'] === 'general', 'generic fallback appears without invented brand' );
ob_start(); sp_admin_page(); $html = ob_get_clean();
check( ! str_contains( $html, 'approve[egg]' ) && str_contains( $html, 'شواهد قیمت تأییدشده' ), 'consumed rows not in approvals, provenance visible to admin' );

function user_receipt( $id, $p, $public ) {
	return array( 'p' => $p, 'u' => 'عدد', 'retail_choice' => array( 'id' => $id, 'version' => $public['version'], 'name' => 'forged label ignored' ) );
}
$r = array( 'items' => array( array( 'k' => 'egg', 'u' => 'عدد', 'q' => 2 ) ) );
$before = array(
	'recipes' => array( 'r1' => $r, 'r2' => $r ),
	'prices' => array( 'egg' => 12000 ),
	'recipe_reference' => array( 'r1' => array( 'egg' => array( 'p' => 13000, 'u' => 'عدد' ) ), 'r2' => array( 'egg' => array( 'p' => 14000, 'u' => 'عدد' ) ) ),
	'recipe_personal' => array( 'r1' => array( 'egg' => array( 'p' => 12500.0, 'u' => 'عدد' ) ), 'r2' => array( 'egg' => array( 'p' => 15000.0, 'u' => 'عدد' ) ) ),
	'manual_offers' => array( 'egg' => array( 'recipe' => 'r1', 'p' => 12500, 'u' => 'عدد' ) ),
);
$noedit = sp_review_store_personal( 1, $before, $before, array(), sp_current_prices(), sp_ingredients() );
check( $noedit['recipe_personal'] === $before['recipe_personal'], 'approval alone preserves personal rates' );
$edits = array( 'r1' => array( 'egg' => user_receipt( 'telavang', 35500, $public ) ) );
$next = sp_review_store_personal( 1, $before, $before, $edits, sp_current_prices(), sp_ingredients() );
check( ! is_wp_error( $next ) && $next['recipe_personal']['r1']['egg']['p'] === 35500.0, 'explicit brand choice takes exact approved per-unit price' );
check( $next['recipe_personal']['r1']['egg']['retail_choice']['name'] === 'تلاونگ', 'server owns choice label, not client' );
check( $next['recipe_personal']['r2'] === $before['recipe_personal']['r2'] && $next['recipe_reference'] === $before['recipe_reference'] && $next['prices'] === $before['prices'], 'other recipes and reference/account-wide rates unchanged' );
check( $next['manual_offers'] === array(), 'retail suggestion does not become a personal purchase offer in other recipes' );
foreach ( array( user_receipt( 'fake', 35500, $public ), user_receipt( 'telavang', 532500 / 20, $public ), user_receipt( 'telavang', 35500, array( 'version' => 'expired' ) ) ) as $e ) {
	$invalid_result = sp_review_store_personal( 1, $before, $before, array( 'r1' => array( 'egg' => $e ) ), sp_current_prices(), sp_ingredients() );
	check( is_wp_error( $invalid_result ) && 'retail_offer_changed' === $invalid_result->get_error_code(), 'unsupported brand, price or version refused server-side' );
}
$e = user_receipt( 'telavang', 35500, $public ); $e['u'] = 'کیلو';
check( is_wp_error( sp_review_store_personal( 1, $before, $before, array( 'r1' => array( 'egg' => $e ) ), sp_current_prices(), sp_ingredients() ) ), 'mismatched purchase unit rejected' );
$GLOBALS['plan'] = 'free';
$locked = sp_review_store_personal( 1, $before, $before, array( 'r2' => $edits['r1'] ), sp_current_prices(), sp_ingredients() );
check( $locked['recipe_personal']['r2'] === $before['recipe_personal']['r2'], 'free read-only recipe protected' );
$GLOBALS['plan'] = 'pro';
$generic_pick = sp_review_store_personal( 1, $next, $next, array( 'r1' => array( 'egg' => user_receipt( 'general', 38583, $public ) ) ), sp_current_prices(), sp_ingredients() );
check( $generic_pick['recipe_personal']['r1']['egg']['p'] === 38583.0, 'general price explicitly adoptable after brand selection' );
$manual = sp_review_store_personal( 1, $next, $next, array( 'r1' => array( 'egg' => array( 'p' => 20000, 'u' => 'عدد' ) ) ), sp_current_prices(), sp_ingredients() );
check( ! isset( $manual['recipe_personal']['r1']['egg']['retail_choice'] ) && $manual['manual_offers']['egg']['p'] === 20000.0, 'manual edit replaces only selected snapshot and remains personal' );
$clock = $GLOBALS['clock']; $GLOBALS['clock'] = $clock->modify( '+8 days' );
check( sp_calculator_data()['ingredients']['egg']['retail']['status'] === 'previous' && ! sp_calculator_data()['ingredients']['egg']['retail']['options'], 'expired offers no longer selectable' );
check( is_wp_error( sp_review_store_personal( 1, $before, $before, $edits, sp_current_prices(), sp_ingredients() ) ), 'stale browser choice rejected after expiration' );
$persisted = sp_review_store_personal( 1, $next, $next, array(), sp_current_prices(), sp_ingredients() );
check( $persisted['recipe_personal']['r1']['egg'] === $next['recipe_personal']['r1']['egg'], 'already adopted price snapshot survives expiry' );
$GLOBALS['clock'] = $clock->modify( '+1 day' );
$props = run_collection( array( $egg_a, $egg_b ) );
check( sp_calculator_data()['ingredients']['egg']['retail']['status'] === 'previous', 'new run awaits approval, no automatic brand refresh' );
$old_approval = get_option( 'sp_prices' )['egg']['retail_approval'];
check( sp_retail_save_admin_prices( form( $props, array( 'reject' => array( 'egg' => '1' ) ) ), 7 )['ok'], 'explicit reject accepted' );
check( get_option( 'sp_prices' )['egg']['retail_approval'] === $old_approval && sp_current_prices()['egg'] === 38583.0 && ! isset( sp_price_proposals()['egg'] ), 'reject preserves prior approved price and evidence but consumes new proposal' );
$props = sp_price_proposals();
check( sp_retail_save_admin_prices( form( $props, array( 'price' => array( 'egg' => '۲۰٬۰۰۰' ) ) ), 7 )['ok'], 'manual reference update accepts Persian digits' );
check( sp_current_prices()['egg'] === 20000.0 && ! isset( get_option( 'sp_prices' )['egg']['retail_approval'] ) && ! sp_calculator_data()['ingredients']['egg']['retail']['options'], 'manual override removes stale public brand portfolio' );
echo "PASS: $n B2 synthetic approval and choice checks\n";
