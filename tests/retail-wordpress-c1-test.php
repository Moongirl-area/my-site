<?php
/** C1: actual WordPress + MariaDB integration; retail responses are synthetic.
 * Invoke with SP_C1_RUN=1 wp eval-file tests/retail-wordpress-c1-test.php
 * ONLY in a dedicated disposable localhost DB with name c1_* and prefix c1wp_.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || '1' !== getenv( 'SP_C1_RUN' ) ) { echo "SKIP: requires opt-in local WordPress\n"; return; }
if ( 'local' !== wp_get_environment_type() ||
	! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( 'localhost', '127.0.0.1' ), true ) ||
	! defined( 'DB_NAME' ) || 0 !== strpos( DB_NAME, 'c1_' ) || 'c1wp_' !== $GLOBALS['wpdb']->prefix ||
	! defined( 'DISABLE_WP_CRON' ) || ! DISABLE_WP_CRON || ! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) || ! WP_HTTP_BLOCK_EXTERNAL ||
	! sp_retail_engine_enabled() ) {
	throw new RuntimeException( 'C1 requires dedicated isolated local WP/DB, external HTTP blocked, explicit test gate' );
}
$n = 0;
function c1check( $ok, $message ) {
	global $n;
	if ( ! $ok ) { throw new RuntimeException( 'FAIL: '.$message ); }
	$n++; echo "PASS $n $message\n"; flush();
}
function c1product( $id, $title, $rrp, $sale, $brand, $city = 'tehran' ) {
	return array( 'id'=>$id, 'title_fa'=>$title, 'status'=>'marketable', 'data_layer'=>array('category'=>'[FF,لبنیات]'),
		'brand'=>array('title_fa'=>$brand), 'location'=>array('city'=>$city,'verified'=>true),
		'default_variant'=>array( 'id'=>$id+100, 'status'=>'marketable', 'price'=>array('rrp_price'=>$rrp,'selling_price'=>$sale,'currency'=>'IRR') ) );
}
function c1rec( $id, $q, $name = '' ) {
	return array( 'id'=>$id, 'name'=>$name ?: 'C1 '.$id, 'kitchen'=>'sweet', 'items'=>array(array('k'=>'egg','u'=>'عدد','q'=>$q)), 'yq'=>2,'yu'=>'عدد','margin'=>25,'current'=>100000,'updated'=>time()*1000 );
}
function c1body( $uid, $override = array() ) {
	$old = sp_user_store($uid);
	return array_replace( array( 'recipes'=>$old['recipes']??array(), 'prices'=>$old['prices']??array(), 'ings'=>$old['ings']??array(),
		'prefs'=>$old['prefs']??array(), 'last'=>$old['last']??array(), 'price_edits'=>array(), 'recipe_copies'=>array(),
		'price_mode'=>'per_recipe','store_version'=>sp_review_store_version($old) ), $override );
}
function c1post( $uid, $body ) {
	wp_set_current_user($uid);
	$req = new WP_REST_Request('POST','/soodpaz/v1/store');
	$req->set_header('Content-Type','application/json');
	if ($uid) $req->set_header('X-WP-Nonce',wp_create_nonce('wp_rest'));
	$req->set_body(wp_json_encode($body));
	return rest_do_request($req);
}
function c1cost( $uid, $id ) {
	list(,$s,$r,$i,$u)=sp_v1_cost_context($uid);
	return sp_v1_radar_cost($s['recipes'][$id],$s,$r,$i,$u)['cost'];
}
function c1error( $response, $code ) { return 409===$response->get_status() && $code===($response->get_data()['code']??null); }
function c1user( $name ) {
	$u=get_user_by('login',$name);
	if ($u) { delete_user_meta($u->ID,'sp_calc_store'); delete_user_meta($u->ID,'sp_admin_force_free'); delete_user_meta($u->ID,'sp_free_recipe'); delete_user_meta($u->ID,'sp_price_snap'); return $u->ID; }
	$id=wp_create_user($name,wp_generate_password(32),$name.'@example.test');
	if (is_wp_error($id)) throw new RuntimeException($id->get_error_message());
	return $id;
}
foreach (array('sp_retail_job','sp_retail_active','sp_retail_lock','sp_price_fetch_log','sp_price_proposals') as $key) delete_option($key);
foreach (array('sp_retail_batch','sp_retail_first_run') as $hook) wp_clear_scheduled_hook($hook);
update_option('sp_prices',array('egg'=>10000),false);
update_option('sp_price_proposals',array('egg'=>array('p'=>9000,'src'=>'old_fixture')),false);
$before=get_option('sp_price_proposals');
$mode='403'; $calls=0;
$egg_query=sp_retail_map()['egg'][0];
add_filter('pre_http_request',function($pre,$args,$url)use(&$mode,&$calls,$egg_query){
	if (0!==strpos($url,'https://api.digikala.com/fresh/v1/')) return $pre;
	$calls++;
	if ('timeout'===$mode) return new WP_Error('http_request_failed','synthetic timeout');
	$status=is_numeric($mode)?(int)$mode:200;
	$products=array();
	if ($status===200 && (strpos($url,'q='.rawurlencode($egg_query))!==false || strpos($url,'categories/'.rawurlencode(substr($egg_query,1)).'/search/')!==false)) {
		$products=array(c1product(111,'تخم مرغ تازه کاله بسته ۱۲ عددی',5000000,3600000,'کاله'),
			c1product(112,'تخم مرغ تازه تلاونگ بسته ۲۰ عددی',7100000,5325000,'تلاونگ'),
			c1product(113,'تخم مرغ تازه کاله بسته ۱۲ عددی',900000,800000,'کاله','karaj'));
	}
	return array('headers'=>array(), 'body'=>'format'===$mode?'broken JSON':wp_json_encode(array('status'=>200,'data'=>array('products'=>$products))), 'response'=>array('code'=>$status,'message'=>'fixture'), 'cookies'=>array(),'filename'=>null);
},10,3);
c1check((bool)wp_next_scheduled('sp_weekly_prices'),'weekly WordPress cron scheduled');
foreach (array('403','429','307','timeout','format') as $failure) {
	$mode=$failure; $calls=0; sp_fetch_prices();
	$log=get_option('sp_price_fetch_log');
	c1check('incomplete'===($log['status']??null) && 1===$calls && !get_option('sp_retail_job') && get_option('sp_price_proposals')===$before && sp_current_prices()['egg']==10000,'actual WP HTTP failure '.$failure.' preserves prior price/proposal and stops immediately');
}
$token=sp_retail_engine_lock(); $calls=0; sp_fetch_prices();
c1check($token && !$calls && !get_option('sp_retail_job'),'SQL option mutex blocks second collector');
sp_retail_engine_unlock($token);
$mode='success'; $calls=0;
do_action('sp_weekly_prices');
c1check(get_option('sp_retail_job') && wp_next_scheduled('sp_retail_batch') && !sp_price_proposals(),'partial run schedules next batch and hides proposals');
while ($job=get_option('sp_retail_job')) {
	echo "COLLECT ".$job['processed']."/".$job['total']."\n"; flush();
	if ($calls>100) throw new RuntimeException('collector overrun');
	wp_clear_scheduled_hook('sp_retail_batch'); do_action('sp_retail_batch');
}
$log=get_option('sp_price_fetch_log'); $props=sp_price_proposals();
c1check('complete'===$log['status'] && $calls===80 && $log['total']===$calls,'complete actual bounded WP collection via cron hook');
c1check(isset($props['egg']) && $props['egg']['p']==38583 && $props['egg']['brands']['telavang']['price']==35500 && $props['egg']['brands']['kalleh']['price']==41667,'undiscounted 12/20-pack prices; wrong city excluded');
c1check(sp_current_prices()['egg']==10000,'pending proposals never auto-publish');
$a=c1user('c1-member-a');$b=c1user('c1-member-b');$fresh=c1user('c1-fresh');
update_user_meta($a,'sp_pro_until',time()+DAY_IN_SECONDS);
update_user_meta($b,'sp_pro_until',time()+DAY_IN_SECONDS);
$seed=array('recipes'=>array('r1'=>c1rec('r1',4),'r2'=>c1rec('r2',6,'C1 r2 \\ literal')), 'recipe_reference'=>array('r1'=>array('egg'=>array('p'=>10000,'u'=>'عدد')),'r2'=>array('egg'=>array('p'=>12000,'u'=>'عدد'))));
update_user_meta($a,'sp_calc_store',wp_slash($seed));
update_user_meta($b,'sp_calc_store',array('recipes'=>array('other'=>c1rec('other',2))));
$other=sp_user_store($b);
$wpadmin=get_user_by('login','c1admin');wp_set_current_user($wpadmin->ID);
$approve=array('approve'=>array('egg'=>'1'),'brand_approve'=>array('egg'=>array('kalleh'=>'1','telavang'=>'1')),
	'price_version'=>sp_retail_fingerprint(get_option('sp_prices',array())), 'proposal_version'=>sp_retail_fingerprint($props));
$bad=$approve; $bad['brand_approve']['egg']['forged']='1';
c1check(!sp_retail_save_admin_prices($bad,$wpadmin->ID)['ok'] && sp_current_prices()['egg']==10000,'forged brand blocked in real DB');
$decision=sp_retail_save_admin_prices($approve,$wpadmin->ID);
c1check($decision['ok'] && sp_current_prices()['egg']==38583,'explicit admin approval persists regular general rate');
c1check(sp_user_store($a)===$seed && sp_user_store($b)===$other && c1cost($a,'r1')==20000,'admin approval does not change existing recipe or other accounts');
$public=sp_retail_public_snapshot('egg',sp_price_info()['egg']);
c1check('current'===$public['status'] && count($public['options'])===3 && !preg_match('/digikala|rrp_price_rial|product_url/i',wp_json_encode($public)),'public data exposes just approved brands and scope');
$oldtab=c1body($a);
$choice=array('p'=>35500,'u'=>'عدد','retail_choice'=>array('id'=>'telavang','version'=>$public['version']));
$req=c1body($a,array('price_edits'=>array('r1'=>array('egg'=>$choice))));
$res=c1post($a,$req);
c1check(200===$res->get_status() && $res->get_data()['store_version']===sp_review_store_version(sp_user_store($a)),'REST actual save committed and version acknowledged');
c1check(c1cost($a,'r1')==71000 && c1cost($a,'r2')==36000 && sp_user_store($a)['recipes']['r1']['current']==100000,'explicit chosen brand affecting one recipe only');
c1check(c1error(c1post($a,$oldtab),'recipe_store_conflict') && c1cost($a,'r1')==71000,'stale tab rejected by real user meta');
$bad=$req=c1body($a);$bad['price_edits']['r2']['egg']=$choice;$bad['price_edits']['r2']['egg']['retail_choice']['version']='old';
$save=sp_user_store($a);$res=c1post($a,$bad);
c1check(c1error($res,'retail_offer_changed') && ($res->get_data()['data']['recipe_id']??null)==='r2' && sp_user_store($a)===$save,'stale receipt no partial write');
$rs=$save['recipes'];$rs['copy']=c1rec('copy',4);
$res=c1post($a,c1body($a,array('recipes'=>$rs,'recipe_copies'=>array('copy'=>'r1'))));
c1check(200===$res->get_status() && c1cost($a,'copy')==71000 && sp_user_store($a)['recipe_personal']['copy']['egg']===sp_user_store($a)['recipe_personal']['r1']['egg'],'server-owned historical copy and calculation');
$old=c1body($a);$review=sp_review_dashboard_data($a)['groups']['egg'];
c1check(1===sp_review_apply($a,sp_user_store($a),$review,array('r2'),false) && c1cost($a,'r2')==115749,'dashboard selectively applies approved generic reference');
c1check(sp_user_store($a)['recipes']['r2']['name']===$seed['recipes']['r2']['name'],'dashboard preserves literal backslashes in unrelated recipe data');
c1check(c1error(c1post($a,$old),'recipe_store_conflict'),'dashboard invalidates stale calculator lease');
$res=c1post($fresh,c1body($fresh,array('recipes'=>array('fresh'=>c1rec('fresh',2,'C1 literal \\ backslash "quote"')),'price_edits'=>array('fresh'=>array('egg'=>$choice)))));
c1check(200===$res->get_status() && c1cost($fresh,'fresh')==35500 && str_contains(sp_user_store($fresh)['recipes']['fresh']['name'],'\\'),'new account init, real WP escaping and chosen rate');
c1check(!get_option('sp_calc_init_lock_'.$fresh),'first-store option mutex released');
c1check(c1post(0,c1body($a))->get_status()>=400 && sp_user_store($b)===$other,'unauthenticated REST denied and other user unchanged');
echo "PASS: $n C1 real WordPress/MariaDB checks (synthetic retailer responses)\n";
