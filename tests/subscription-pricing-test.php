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
// Jan 1 revision: retain both historical snapshots, existing memberships and quotes.
$options['sp_subscription_prices_20261225']['at']=time()-86400;
$posts[1]->timestamp=$options['sp_subscription_prices_20261225']['at']-60;
$options['sp_settings']['price_month']=199000;
$options['sp_settings']['price_year']=1990000;
$options['sp_settings']['price_founder']=999000;
$users[11]=array('sp_founder'=>'2026-12-01','sp_founder_locked_price'=>400000);
$users[12]=array('sp_founder'=>'2026-12-02','sp_founder_locked_price'=>400000);
$posts[3]=(object)array('post_author'=>13,'timestamp'=>time()-60);
$meta[3]=array('sp_plan'=>'founder','sp_status'=>'pending','sp_amount'=>999000);
$posts[4]=(object)array('post_author'=>13,'timestamp'=>time()-60);
$meta[4]=array('sp_plan'=>'year','sp_status'=>'pending','sp_amount'=>1990000);
sp_apply_subscription_price_revision_20270101();
$s=sp_settings();
check($s['price_month']===599000&&$s['price_year']===4990000&&$s['price_founder']===2990000,'Jan 1 prices persisted');
check($s['card_number']==='synthetic-card'&&$s['wage']===1234,'unrelated settings remain intact');
check(sp_pay_year_savings()===2198000&&sp_pay_year_discount()===31,'annual saving 2,198,000 and 31 percent');
check(sp_pay_founder_year_savings(0)===2000000&&sp_pay_founder_savings(0)===40&&sp_pay_founder_month_discount(0)===58,'special annual saving and both discount baselines');
check(sp_founder_price(7)===390000&&sp_founder_price(8)===999000&&sp_founder_price(11)===400000&&sp_founder_price(12)===400000,'all locked and legacy prices preserved');
check(sp_payment_expected_amount(1)===390000&&sp_payment_expected_amount(2)===1990000&&sp_payment_expected_amount(3)===999000&&sp_payment_expected_amount(4)===1990000,'pre-revision receipt amounts preserved');
sp_mark_founder(13,sp_payment_expected_amount(3));
sp_mark_founder(14,sp_pay_plan('founder',0)['price']);
check(sp_founder_price(13)===999000&&sp_founder_price(14)===2990000,'existing receipt and new sale lock respective rates');
$posts[5]=(object)array('post_author'=>15,'timestamp'=>time()+60);
$meta[5]=array('sp_plan'=>'month','sp_expected_amount'=>599000,'sp_amount'=>599000);
check(sp_payment_expected_amount(5)===599000,'new payment uses new charge');
$options['sp_settings']['price_month']=699000;
sp_apply_subscription_price_revision();sp_apply_subscription_price_revision_20270101();
check(sp_settings()['price_month']===699000,'both migrations are idempotent and later edits preserved');
$options['sp_settings']['price_month']=599000;


// Exercise the actual public pricing template with synthetic settings.
function get_header(){}
function get_footer(){}
function sp_trial_days(){return 14;}
function sp_sm_enabled($uid){return true;}
function sp_url($slug){return 'https://example.test/'.$slug.'/';}
function sp_dash_url(){return sp_url('dashboard');}
function add_query_arg($k,$v,$url){return $url.(strpos($url,'?')===false?'?':'&').rawurlencode($k).'='.rawurlencode($v);}
function is_user_logged_in(){return false;}
function esc_html($v){return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function esc_attr($v){return esc_html($v);}
function esc_url($v){return esc_html($v);}
function sp_icon($name,$size=24){return '<svg aria-hidden="true"></svg>';}
function sp_img_url($name){check_file_for_pricing($name);return 'https://example.test/img/'.$name.'.webp';}
function check_file_for_pricing($name){if(!is_file(__DIR__.'/../theme/assets/img/'.$name.'.webp'))throw new RuntimeException('Missing image '.$name);}
$options['sp_settings']['price_founder']=2990000;
$options['sp_settings']['price_year']=4990000;
ob_start();require __DIR__.'/../theme/page-pricing.php';$render=ob_get_clean();
foreach(array('599,000','4,990,000','2,990,000','2,198,000','2,000,000','416,000','249,000','31٪','40٪','58٪') as $amount)check(strpos($render,$amount)!==false,'pricing template renders '.$amount);
foreach(array('founder','year','month') as $key)check(strpos($render,esc_url(sp_buy_url($key)))!==false,'pricing template preserves '.$key.' purchase route');
check(strpos($render,'پرو ویژه')!==false&&strpos($render,'بنیان‌گذار')===false,'pricing uses new special plan name');
check(sp_pay_plan('founder',0)['name']==='پرو ویژه (یک‌ساله)'&&sp_pay_plan('founder',7)['name']==='تمدید پرو ویژه (یک‌ساله)','checkout names change without changing plan identifiers or renewal prices');
check(strpos($render,'نه پرداخت ماهانه')!==false&&strpos($render,'پرداخت یکجا')!==false,'billing period transparent');

// Direct founder enrollment only; no unpaid reservations or fake scarcity.
$options['sp_settings']['founders_left']=9;
ob_start();require __DIR__.'/../theme/page-founders.php';$founders=ob_get_clean();
check(strpos($founders,'پرو ویژه')!==false&&strpos($founders,'بنیان‌گذار')===false,'special plan landing page uses new name');
check(substr_count($founders,'خرید پرو ویژه')===2,'both special plan purchase buttons use readable label');
check(strpos($founders,'9 جای خالی')!==false&&strpos($founders,'value="41"')!==false,'founder capacity reflects configured remaining places');
check(strpos($founders,'2,990,000')!==false&&strpos($founders,'2,000,000')!==false&&strpos($founders,'58٪')!==false,'founder checkout presents correct price and savings');
check(strpos($founders,esc_url(sp_buy_url('founder')))!==false,'founder purchase goes directly to selected payment plan');
check(strpos($founders,'<form')===false&&strpos($founders,'جات رو نگه دار')===false,'unpaid reservation form and copy removed');
$options['sp_settings']['founders_left']='';
ob_start();require __DIR__.'/../theme/page-founders.php';$founders=ob_get_clean();
check(strpos($founders,'<progress')===false&&strpos($founders,'جای خالی باقی مونده')===false,'unknown capacity never invents remaining places');
$options['sp_settings']['founders_left']=0;
ob_start();require __DIR__.'/../theme/page-founders.php';$founders=ob_get_clean();
check(strpos($founders,'ظرفیت تکمیل شده')!==false&&strpos($founders,esc_url(sp_buy_url('founder')))===false,'sold-out founder landing page does not invite new purchases');
$legacy=file_get_contents(__DIR__.'/../theme/inc/leads.php');
check(strpos($legacy,'register_post_type( \'sp_lead\'')!==false&&strpos($legacy,'wp_insert_post(')===false&&strpos($legacy,'wp_mail(')===false,'old lead archive remains readable and old endpoint cannot create leads');
