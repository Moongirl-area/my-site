<?php
// Pure fixture test: no connection to WordPress or real customer/payment data.
define('ABSPATH', __DIR__);
$options = array('sp_settings'=>array('price_month'=>199000,'price_year'=>1999000,'price_founder'=>390000,'card_number'=>'synthetic-card','wage'=>1234));
$users = array(7=>array('sp_founder'=>'2026-12-01'));
$posts = array();
$meta = array();
function add_action(...$args) {}
function get_option($k,$d=false){global $options;return $options[$k]??$d;}
function add_option($k,$v,...$args){global $options;if(isset($options[$k]))return false;$options[$k]=$v;return true;}
function update_option($k,$v,...$args){global $options;$options[$k]=$v;return true;}
function wp_parse_args($v,$d){return array_replace($d,(array)$v);}
function get_current_user_id(){return 0;}
function get_user_meta($id,$key,$single=true){global $users;return $users[$id][$key]??'';}
function add_user_meta($id,$key,$value,$unique=false){global $users;if($unique&&isset($users[$id][$key]))return false;$users[$id][$key]=$value;return true;}
function update_user_meta($id,$key,$value){global $users;$users[$id][$key]=$value;return true;}
function current_time($f){return '2026-12-25';}
function sp_fa($v){return number_format($v);}
function get_post_meta($id,$k,$single=true){global $meta;return $meta[$id][$k]??'';}
function get_post($id){global $posts;return $posts[$id]??null;}
function get_post_time($f,$gmt,$post){return $post->timestamp;}
function check($ok,$msg){if(!$ok)throw new RuntimeException($msg);echo "PASS $msg\n";}
require __DIR__.'/../theme/inc/prices.php';
require __DIR__.'/../theme/inc/payments.php';
sp_apply_subscription_price_revision();
$s=sp_settings();
check($s['price_month']===199000&&$s['price_year']===1990000&&$s['price_founder']===999000,'approved prices updated in persistent settings');
check($s['card_number']==='synthetic-card'&&$s['wage']===1234,'unrelated settings preserved');
check(sp_pay_year_savings()===398000&&sp_pay_founder_savings(0)===50,'accurate annual savings and founder discount');
check(sp_pay_plan('founder',7)['price']===390000&&sp_pay_plan('founder',0)['price']===999000,'legacy founder keeps old price; new buyer sees new price');
sp_mark_founder(8,999000);
check(sp_founder_price(8)===999000,'new founder locks purchase quote');
$at=$options['sp_subscription_prices_20261225']['at'];
$posts[1]=(object)array('post_author'=>9,'timestamp'=>$at-60);
$meta[1]=array('sp_plan'=>'founder','sp_status'=>'pending','sp_amount'=>390000);
check(sp_payment_expected_amount(1)===390000,'pre-change pending founder receipt preserves old quote');
sp_mark_founder(9,sp_payment_expected_amount(1));
check(sp_founder_price(9)===390000,'pending old founder receives legacy locked price on approval');
$posts[2]=(object)array('post_author'=>10,'timestamp'=>$at+60);
$meta[2]=array('sp_plan'=>'year','sp_expected_amount'=>1990000,'sp_amount'=>1990000);
$options['sp_settings']['price_founder']=1299000;$options['sp_settings']['price_year']=2400000;
sp_apply_subscription_price_revision();
check(sp_settings()['price_year']===2400000,'migration never overwrites later admin adjustments');
check(sp_founder_price(7)===390000&&sp_founder_price(8)===999000&&sp_founder_price(0)===1299000,'per-user lock survives future price increases');
check(sp_payment_expected_amount(2)===1990000,'new receipt retains quoted price after admin changes');
