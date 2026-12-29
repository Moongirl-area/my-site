<?php
/** Run setup, two parallel workers with the same future epoch, then verify.
 * See docs/retail-price-engine-c1.md. Disposable local WP only.
 */
if (!defined('WP_CLI') || !WP_CLI || '1'!==getenv('SP_C1_RUN') ||
	'local'!==wp_get_environment_type() || !in_array(wp_parse_url(home_url(),PHP_URL_HOST),array('localhost','127.0.0.1'),true) ||
	0!==strpos(DB_NAME,'c1_') || 'c1wp_'!==$GLOBALS['wpdb']->prefix ||
	!defined('WP_HTTP_BLOCK_EXTERNAL') || !WP_HTTP_BLOCK_EXTERNAL) {
	throw new RuntimeException('Dedicated C1 local fixture required');
}
$mode=getenv('SP_C1_CONCURRENT_MODE');
$name='c1-concurrent';
$u=get_user_by('login',$name);
if($mode==='setup'){
	if(!$u){$id=wp_create_user($name,wp_generate_password(32),$name.'@example.test');if(is_wp_error($id))throw new RuntimeException($id->get_error_message());$u=get_user_by('id',$id);}
	delete_user_meta($u->ID,'sp_calc_store');
	delete_option('sp_calc_init_lock_'.$u->ID);
	echo "setup\n";return;
}
if(!$u)throw new RuntimeException('Run setup first');
if($mode==='verify'){
	$s=sp_user_store($u->ID);$m=get_user_meta($u->ID,'sp_calc_store',false);
	if(count($m)!==1||!in_array($s['marker']??null,array('A','B'),true)||get_option('sp_calc_init_lock_'.$u->ID))throw new RuntimeException('Concurrent storage invariant failed');
	echo "PASS real concurrent initial save: one metadata row, one winner ".$s['marker'].", lock released\n";return;
}
if(!in_array($mode,array('A','B'),true))throw new RuntimeException('Worker A or B required');
$start=(float)getenv('SP_C1_CONCURRENT_EPOCH');
if($start<microtime(true)||$start-microtime(true)>30)throw new RuntimeException('Future barrier within 30 seconds required');
$old=sp_user_store($u->ID);
if($old!==array())throw new RuntimeException('Expected empty store before barrier');
while(microtime(true)<$start)usleep(10000);
$ok=sp_review_write_store($u->ID,$old,array('marker'=>$mode,'recipes'=>array()));
echo $mode.' '.($ok?'WIN':'CONFLICT')."\n";
