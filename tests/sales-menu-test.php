<?php
// Run via WP-CLI on a disposable local WordPress database with the theme active.
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || 'local' !== wp_get_environment_type() ||
	! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( 'localhost','127.0.0.1' ), true ) ) {
	throw new RuntimeException( 'Local test database only' );
}
global $wpdb;
function menu_check( $ok, $name ) {
	if ( ! $ok ) throw new RuntimeException( $name );
	echo "PASS $name\n";
}
function menu_request( $op, $body, $with_nonce = true ) {
	$req = new WP_REST_Request( 'POST', '/soodpaz/v1/sales-menu/'.$op );
	$req->set_header( 'Content-Type','application/json' );
	if ( $with_nonce ) $req->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
	$req->set_body( wp_json_encode( $body ) );
	return rest_do_request( $req );
}

$tag = 'qa-'.bin2hex( random_bytes( 6 ) );
$visitor = bin2hex( random_bytes( 16 ) );
$previous = get_option( 'sp_sm_config' );
$accounts = array();
$activity = $wpdb->prefix.'sp_user_activity';
try {
	sp_sm_install();
	menu_check( 'sales_menu' === sp_growth_source( 'sales_menu' ), 'growth source accepted' );
	update_option( 'sp_sm_config', array( 'mode'=>'all','limit'=>2 ) );
	$_COOKIE['sp_growth_id'] = $visitor;
	$wpdb->insert( sp_growth_table(), array( 'source'=>'sales_menu','visitor'=>$visitor,'first_at'=>gmdate( 'Y-m-d H:i:s' ) ) );
	foreach ( array( 'a','b' ) as $prefix ) {
		$id = wp_create_user( $prefix.$tag, wp_generate_password( 48 ) );
		menu_check( ! is_wp_error( $id ), 'create disposable user '.$prefix );
		$accounts[] = $id;
	}
	list( $a, $b ) = $accounts;
	do_action( 'sp_payment_approved', $a );
	$events = $wpdb->get_col( $wpdb->prepare( "SELECT event_type FROM $activity WHERE user_id=%d", $a ) );
	menu_check( in_array( 'sales_menu_attributed_signup', $events, true ) && in_array( 'sales_menu_attributed_subscription', $events, true ) &&
		! get_user_meta( $b,'sp_growth_source',true ), 'first-touch signup and approval event, no visitor reuse' );
	unset( $_COOKIE['sp_growth_id'] );
	wp_set_current_user( $a );
	$recipe = array( 'name'=>'PrivateMarker', 'yu'=>'عدد','items'=>array( array( 'k'=>'egg','q'=>1,'u'=>'عدد' ) ),'margin'=>25, 'current'=>87000 );
	$store = array( 'prices'=>array( 'egg'=>75000 ), 'recipes'=>array( 'private-id'=>$recipe, 'locked'=>$recipe ) );
	update_user_meta( $a, 'sp_calc_store', $store );
	update_user_meta( $a, 'sp_admin_force_free', 1 );
	update_user_meta( $a, 'sp_free_recipe', 'private-id' );
	$recipes = sp_sm_recipes( $a );
	menu_check( count( $recipes ) === 1 && $recipes['private-id']['price'] == 100000 && $recipes['private-id']['current'] == 87000, 'free plan limits, recommendation and private user sale price' );
	$product = array( 'name'=>'Cake', 'price'=>100000,'unit'=>'عدد','recipe'=>'private-id','available'=>true,'stock'=>5,'cost'=>75000 );
	$hidden = array( 'name'=>'HiddenMarker','unit'=>'عدد','price'=>12000,'hidden'=>true );
	$d = array( 'slug'=>$tag, 'name'=>'<b>Shop</b>', 'bio'=>'<script>alert(1)</script>', 'phone'=>'09121234567',
		'showInstagram'=>true,'instagram'=>'@shop_name','theme'=>'sage','products'=>array( $product,$hidden ) );
	$multi_contacts = array( 'showPhone'=>true,'phone'=>'09121234567',
		'showTelegram'=>true,'telegram'=>'@shop_tg','showBale'=>true,'bale'=>'https://ble.ir/shop_bale',
		'showWhatsapp'=>true,'whatsapp'=>'09129876543','showOther'=>true,'other'=>'سفارش حضوری' ) + $d;
	$clean_multi = sp_sm_clean( $multi_contacts, null, $a, $recipes );
	menu_check( ! is_wp_error( $clean_multi ) && $clean_multi['instagram'] === 'shop_name' &&
		$clean_multi['phone'] === '09121234567' && $clean_multi['telegram'] === 'shop_tg' &&
		$clean_multi['bale'] === 'shop_bale' && $clean_multi['whatsapp'] === '09129876543' &&
		$clean_multi['other'] === 'سفارش حضوری', 'multiple independent order methods cleaned' );
	foreach ( array( 'instagram','telegram','bale' ) as $contact_key ) {
		menu_check( is_wp_error( sp_sm_clean( array( $contact_key=>'https://example.org/shop' ) + $multi_contacts, null, $a, $recipes ) ), 'reject unexpected external URL for '.$contact_key );
	}
	$other_only = array( 'showInstagram'=>false, 'showPhone'=>false, 'showOther'=>true, 'other'=>'سفارش حضوری' ) + $d;
	$clean_other = sp_sm_clean( $other_only, null, $a, $recipes );
	menu_check( ! is_wp_error( $clean_other ) && '' === $clean_other['instagram'] && '' === $clean_other['phone'] &&
		'سفارش حضوری' === $clean_other['other'], 'other method alone works with consent' );
	$legacy_wa = sp_sm_clean( array( 'showPhone'=>true, 'channel'=>'whatsapp' ) + $d, null, $a, $recipes );
	menu_check( ! is_wp_error( $legacy_wa ) && ! $legacy_wa['showPhone'] && $legacy_wa['showWhatsapp'] &&
		$legacy_wa['whatsapp'] === '09121234567', 'legacy WhatsApp draft migrated without enabling telephone' );
	$new_unit = array( 'unit'=>'پرس' ) + $product;
	menu_check( is_wp_error( sp_sm_clean( array( 'products'=>array( $new_unit ) ) + $d, null, $a, $recipes ) ), 'linked unit cannot disagree with recipe' );
	$new_unit['recipe']='';
	$unlinked = sp_sm_clean( array( 'products'=>array( $new_unit ) ) + $d, null, $a, $recipes );
	menu_check( ! is_wp_error( $unlinked ) && 'پرس' === $unlinked['products'][0]['unit'] &&
		'' === $unlinked['products'][0]['recipe'] && 100000 === $unlinked['products'][0]['price'], 'unit selection after explicit unlink preserves chosen price' );
	$multi_other = array( 'showOther'=>true, 'others'=>array( 'ایمیل: shop@example.org', 'سفارش حضوری' ), 'other'=>'stale' ) + $d;
	$clean_list = sp_sm_clean( $multi_other, null, $a, $recipes );
	menu_check( ! is_wp_error( $clean_list ) && $clean_list['others'] === $multi_other['others'] &&
		$clean_list['other'] === $multi_other['others'][0], 'multiple other methods and canonical first entry' );
	$no_other = sp_sm_clean( array( 'showOther'=>false ) + $multi_other, null, $a, $recipes );
	menu_check( ! is_wp_error( $no_other ) && array() === $no_other['others'] && '' === $no_other['other'], 'unchecked other list never retained' );
	foreach ( array( array(), array(''), array(3), array(str_repeat('x',181)), array_fill(0,6,'x'), 'not-array' ) as $bad_list ) {
		menu_check( is_wp_error( sp_sm_clean( array( 'others'=>$bad_list ) + $multi_other, null, $a, $recipes ) ), 'invalid other method list rejected' );
	}
	menu_check( ! in_array( 'قیمت توافقی', sp_sm_units(), true ), 'unpriced mode removed from available units' );
	$custom_product = array( 'recipe'=>'', 'unit'=>'بسته ۶ عددی' ) + $product;
	$custom = sp_sm_clean( array( 'products'=>array( $custom_product ) ) + $d, null, $a, $recipes );
	menu_check( ! is_wp_error( $custom ) && 'بسته ۶ عددی' === $custom['products'][0]['unit'] &&
		100000 === $custom['products'][0]['price'], 'valid custom unit keeps its positive price' );
	foreach ( array( '<script>واحد</script>', 'x"onclick=x', str_repeat('x',31), '' ) as $bad_unit ) {
		menu_check( is_wp_error( sp_sm_clean( array( 'products'=>array( array('unit'=>$bad_unit)+$custom_product ) ) + $d, null, $a, $recipes ) ), 'invalid custom unit rejected' );
	}
	menu_check( is_wp_error( sp_sm_clean( array( 'products'=>array( array('price'=>0)+$custom_product ) ) + $d, null, $a, $recipes ) ), 'custom unit requires positive price' );
	$legacy_unpriced = array( 'name'=>'Legacy unpriced','unit'=>'قیمت توافقی','price'=>0,'recipe'=>'','available'=>true );
	$legacy_data = array( 'products'=>array( $legacy_unpriced ) ) + $d;
	menu_check( is_wp_error( sp_sm_clean( $legacy_data, null, $a, $recipes ) ), 'new unpriced product blocked' );
	$legacy_row = array( 'slug'=>$tag, 'draft'=>wp_json_encode( $legacy_data ) );
	$legacy_retained = sp_sm_clean( $legacy_data, $legacy_row, $a, $recipes );
	menu_check( ! is_wp_error( $legacy_retained ) && 0 === $legacy_retained['products'][0]['price'] &&
		'قیمت توافقی' === $legacy_retained['products'][0]['unit'], 'existing unpriced product preserved intact on save' );
	menu_check( is_wp_error( sp_sm_clean( array( 'products'=>array( $legacy_unpriced,$legacy_unpriced ) ) + $legacy_data, $legacy_row, $a, $recipes ) ), 'legacy mode cannot be cloned' );
	$legacy_converted = sp_sm_clean( array( 'products'=>array( array('unit'=>'جعبه','price'=>90000)+$legacy_unpriced ) ) + $legacy_data, $legacy_row, $a, $recipes );
	menu_check( ! is_wp_error( $legacy_converted ) && 'جعبه' === $legacy_converted['products'][0]['unit'] &&
		90000 === $legacy_converted['products'][0]['price'], 'legacy unit can be explicitly converted to a priced unit' );
	$preview = function ( $draft, $rev = 0 ) {
		return menu_request( 'preview', array( 'revision'=>$rev,'draft'=>$draft ) );
	};
	menu_check( menu_request( 'preview', array(), false )->get_status() === 403, 'require REST nonce' );
	foreach ( array( 'admin','name?x','../path',"x' OR 1=1",'a--b' ) as $bad ) {
		menu_check( $preview( array( 'slug'=>$bad )+$d )->get_status() === 400, 'invalid or reserved slug' );
	}
	menu_check( $preview( array( 'instagram'=>'https://example.org/shop' )+$d )->get_status() === 400, 'disallow arbitrary external URLs' );
	menu_check( $preview( array( 'showInstagram'=>false )+$d )->get_status() === 400, 'explicit contact consent' );
	menu_check( $preview( array( 'products'=>array( $hidden ) )+$d )->get_status() === 400, 'empty menu blocked' );
	menu_check( $preview( array( 'products'=>array( $product,$hidden,$hidden ) )+$d )->get_status() === 400, 'configurable cap includes hidden products' );
	menu_check( $preview( array( 'products'=>array( array( 'recipe'=>'locked' )+$product ) )+$d )->get_status() === 403, 'no locked recipe import' );
	menu_check( $preview( array( 'products'=>array( array( 'stock'=>-1 )+$product ) )+$d )->get_status() === 400, 'negative stock rejected' );
	$res = $preview( $d );
	menu_check( 200 === $res->get_status() && ! sp_sm_live( $tag ), 'draft private' );
	menu_check( false === strpos( $res->get_data()['html'], '<script>' ), 'preview escaped' );
	menu_check( menu_request( 'publish', array( 'revision'=>0 ) )->get_status() === 409, 'stale revision rejected' );
	menu_check( menu_request( 'publish', array( 'revision'=>1 ) )->get_status() === 200, 'publish confirmed revision' );
	$live = sp_sm_live( $tag );
	menu_check( $live['theme'] === 'sage' && $live['products'][0]['stock'] === 5, 'theme and stock published with revision' );
	menu_check( $live && ! $live['indexable'] && ! preg_match( '/private-id|HiddenMarker|PrivateMarker|09121234567|cost|75000|87000|current|recipe|<script>/i', wp_json_encode( $live ) ), 'public allowlist and default noindex' );
	wp_set_current_user( $b );
	menu_check( $preview( $d )->get_status() === 403, 'cannot link a different owner’s recipe' );
	$manual = $d;
	unset( $manual['products'][0]['recipe'] );
	menu_check( $preview( $manual )->get_status() === 409, 'duplicate slug rejected' );
	menu_check( menu_request( 'disable', array( 'owner'=>$a,'revision'=>2 ) )->get_status() !== 200 && sp_sm_live( $tag ), 'cannot disable another menu' );
	wp_set_current_user( $a );
	$store['prices']['egg'] = 90000;
	update_user_meta( $a, 'sp_calc_store', $store );
	list( $state, $warnings ) = sp_sm_dashboard( $a );
	menu_check( count( $warnings ) === 1 && $state['recipes']->{'private-id'}['margin'] == 10 && sp_sm_live( $tag )['products'][0]['price'] === 100000, 'ingredient increase changes private margin only' );
	$d['products'][0]['price'] = 120000;
	$d['products'][0]['stock'] = 0;
	$d['theme'] = 'berry';
	menu_check( 200 === $preview( $d,2 )->get_status() && sp_sm_live( $tag )['products'][0]['price'] === 100000, 'preview price stays private' );
	menu_check( 200 === menu_request( 'publish', array( 'revision'=>3 ) )->get_status() && sp_sm_live( $tag )['products'][0]['price'] === 120000, 'explicit price confirmation' );
	menu_check( sp_sm_live( $tag )['theme'] === 'berry' && sp_sm_live( $tag )['products'][0]['stock'] === 0 && ! sp_sm_live( $tag )['products'][0]['available'], 'zero stock and theme update published' );
	update_option( 'sp_sm_config', array( 'mode'=>'pilot','owners'=>array( $b ) ) );
	menu_check( ! sp_sm_live( $tag ) && menu_request( 'disable', array( 'revision'=>4 ) )->get_status() === 403, 'pilot group gates both routes' );
	update_option( 'sp_sm_config', array( 'mode'=>'off' ) );
	menu_check( ! sp_sm_live( $tag ) && ! sp_sm_enabled( $b ), 'global off' );
	update_option( 'sp_sm_config', array( 'mode'=>'all' ) );
	menu_check( 200 === menu_request( 'disable', array( 'revision'=>4 ) )->get_status() && ! sp_sm_live( $tag ), 'seller deactivation' );
	$now = current_datetime();
	foreach ( array( 7,30 ) as $day ) {
		$when = $now->modify( '-'.( 32-$day ).' days' )->modify( '+1 hour' );
		$wpdb->insert( $activity, array( 'user_id'=>$a, 'event_type'=>'sales_menu_feature_viewed', 'page'=>'sales-menu', 'created_at'=>$when->format( 'Y-m-d H:i:s' ) ) );
	}
	$before = sp_sm_metrics();
	$wpdb->update( $wpdb->prefix.'sp_sales_menus', array( 'created'=>$now->modify( '-32 days' )->format( 'Y-m-d H:i:s' ) ), array( 'owner'=>$a ) );
	$after = sp_sm_metrics();
	foreach ( array( 7,30 ) as $day ) {
		$key = 'بازگشت روز '.sp_fa( $day );
		menu_check( (int) $after[ $key ] === 1 + (int) $before[ $key ], 'retention cohort day '.$day );
	}
	menu_check( sp_sm_allow( $tag,1 ) && ! sp_sm_allow( $tag,1 ), 'rate limit' );
} finally {
	wp_set_current_user( 0 );
	require_once ABSPATH.'wp-admin/includes/user.php';
	foreach ( $accounts as $id ) wp_delete_user( $id );
	$wpdb->delete( sp_growth_table(), array( 'visitor'=>$visitor ) );
	if ( false === $previous ) delete_option( 'sp_sm_config' );
	else update_option( 'sp_sm_config', $previous );
}
