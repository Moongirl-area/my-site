<?php
/** After the C1 CLI integration test, seed only its local browser fixture. */
if ( ! defined('WP_CLI') || ! WP_CLI || '1' !== getenv('SP_C1_RUN') ||
	'local' !== wp_get_environment_type() || ! in_array(wp_parse_url(home_url(),PHP_URL_HOST),array('localhost','127.0.0.1'),true) ||
	0 !== strpos(DB_NAME,'c1_') || 'c1wp_' !== $GLOBALS['wpdb']->prefix ||
	! defined('WP_HTTP_BLOCK_EXTERNAL') || ! WP_HTTP_BLOCK_EXTERNAL || ! defined('DISABLE_WP_CRON') || ! DISABLE_WP_CRON ||
	! getenv('SP_C1_MEMBER_PASS') || ! getenv('SP_C1_ADMIN_PASS') ) {
	throw new RuntimeException('Dedicated C1 local fixture and test credentials required');
}
$member=get_user_by('login','c1-member-a');
$admin=get_user_by('login','c1admin');
if (!$member || !$admin || !user_can($admin,'manage_options') ||
	35500 !== (int)(sp_user_store($member->ID)['recipe_personal']['r1']['egg']['p']??0) ||
	38583 !== (int)(sp_current_prices()['egg']??0) ||
	38583 !== (int)(get_option('sp_price_proposals')['egg']['p']??0)) {
	throw new RuntimeException('Run the C1 integration test successfully first');
}
foreach(array('calculator','dashboard','login','register','pricing') as $slug) {
	if(!get_page_by_path($slug)) wp_insert_post(array('post_title'=>ucfirst($slug),'post_name'=>$slug,'post_type'=>'page','post_status'=>'publish'));
}
flush_rewrite_rules(false);
wp_set_password(getenv('SP_C1_MEMBER_PASS'),$member->ID);
wp_set_password(getenv('SP_C1_ADMIN_PASS'),$admin->ID);
// Re-open the same synthetic proposal so the real admin form and nonce can
// be tested. Only this disposable local price option is reset, not recipes.
update_option('sp_prices',array('egg'=>10000),false);
if (!isset(sp_price_proposals()['egg'])) throw new RuntimeException('Pending browser proposal missing');
echo "C1 browser fixture ready\n";
