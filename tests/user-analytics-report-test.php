<?php
// Pure admin-report fixture. No WordPress instance, network or real user data.
define('ABSPATH', __DIR__.'/');
define('ARRAY_A', 'ARRAY_A');
define('OBJECT_K', 'OBJECT_K');
define('DAY_IN_SECONDS', 86400);
define('HOUR_IN_SECONDS', 3600);
define('MINUTE_IN_SECONDS', 60);
function add_action(...$a){}
function sanitize_key($s){return preg_replace('/[^a-z0-9_-]/','',strtolower($s));}
function sanitize_text_field($s){return trim(strip_tags($s));}
function wp_unslash($s){return $s;}
function absint($s){return abs((int)$s);}
function wp_timezone(){return new DateTimeZone('Asia/Tehran');}
function current_datetime(){return new DateTimeImmutable('2026-12-25 12:00:00',wp_timezone());}
function wp_date($format,$ts){return (new DateTimeImmutable('@'.$ts))->setTimezone(wp_timezone())->format($format);}
function sp_trial_days(){return 14;}
function get_option($k,$d=null){return $d;}
function wp_list_pluck($rows,$k){return array_map(function($r)use($k){return $r->$k;},$rows);}
function update_meta_cache(...$a){}
function user_can($u,$cap){return !in_array((int)$u->ID,array(1,201,202),true);}
function get_users($args){
    $all=array();
    for($i=1;$i<=202;$i++)$all[]=(object)array('ID'=>$i,'display_name'=>'Fixture '.$i,'user_email'=>'fixture'.$i.'@example.invalid','user_registered'=>$i===1?'2026-12-22 07:00:00':'2026-12-01 07:00:00');
    return array_slice($all,$args['offset'],$args['number']);
}
function get_user_meta($id,$key,$single=true){
    $meta=array(
        1=>array('_sp_ua_daily_seconds'=>array('2026-12-18'=>30,'2026-12-22'=>60,'2026-12-24'=>120),'_sp_ua_total_seconds'=>210,'_sp_ua_page_views'=>10,'_sp_ua_last_active'=>1798200000,'sp_trial_start'=>strtotime('2026-12-22 UTC')),
        201=>array('_sp_ua_daily_seconds'=>array('2026-12-24'=>45),'_sp_ua_total_seconds'=>45,'_sp_ua_page_views'=>1,'_sp_ua_last_active'=>1798200000,'sp_admin_force_free'=>1),
        202=>array('sp_admin_force_free'=>1)
    );
    return $meta[$id][$key]??'';
}
function sp_user_store($id){return $id===1?array('recipes'=>array('a'=>array()),'ings'=>array('x'=>array())):array();}
function sp_v1_segment($id){return $id===1?'sweet':'food';}
function sp_fa($n,$t=true){return (string)$n;}
class FixtureDb {
    public $prefix='wp_'; public $last_error='';
    public function prepare($sql,...$a){return $sql;}
    public function get_var($sql){return 1;}
    public function get_results($sql,$mode=null){
        if(strpos($sql,'SELECT event_type, COUNT(*) total')!==false)return array('recipe_saved'=>(object)array('total'=>1));
        if(strpos($sql,'SELECT object_name, COUNT(*) total')!==false)return array((object)array('object_name'=>'Fixture ingredient','total'=>1));
        if(strpos($sql,'SELECT * FROM')!==false)return array((object)array('event_type'=>'recipe_saved','details'=>'{}','object_name'=>'Fixture recipe','page'=>'calculator','created_at'=>'2026-12-22 12:00:00'));
        return array(
            array('user_id'=>1,'day'=>'2026-12-22','hits'=>2,'views'=>1,'saves'=>1,'calculator'=>1),
            array('user_id'=>1,'day'=>'2026-12-24','hits'=>1,'views'=>1,'edits'=>1,'dashboard'=>1),
            array('user_id'=>1,'day'=>'2026-12-18','hits'=>1,'views'=>1),
            array('user_id'=>2,'day'=>'2026-12-24','hits'=>100,'views'=>100,'saves'=>50),
            array('user_id'=>201,'day'=>'2026-12-25','hits'=>1,'views'=>1)
        );
    }
}
$wpdb=new FixtureDb();
require __DIR__.'/../theme/inc/user-analytics.php';
function ua_check($ok,$label){if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";}
$f=soodpaz_ua_filters(array('period'=>'7'));
$w=soodpaz_ua_window(7,current_datetime());
ua_check($w['start']==='2026-12-19'&&$w['previous']==='2026-12-12'&&$w['end']==='2026-12-26','local date windows include today; previous equal duration');
$r=soodpaz_ua_report($f);
$t=$r['tot'];
ua_check($t['members']===3&&count($r['rows'])===3,'all pages; exclude administrator account');
ua_check($t['new']===1&&$t['new_saved']===1&&$t['active']===2&&$t['returning']===2,'new members, activation and unique-day return');
ua_check($t['seconds']===225&&$t['previous_seconds']===30&&$t['previous_active']===1,'daily seconds and previous period');
ua_check($t['views']===3&&$t['saves']===1&&$t['previous_views']===1,'events excluded outside window and admin event excluded');
ua_check($r['trend']['2026-12-22']['active']===1&&$r['trend']['2026-12-24']['active']===2&&$r['trend']['2026-12-25']['active']===1,'daily distinct users union of events and heartbeat');
ua_check($t['current_recipes']===1&&$t['lifetime_views']===11&&$t['lifetime_seconds']===255,'current stock and lifetime metadata are separate');
ua_check($r['features']['saves']===1&&$r['features']['calculator']===1,'unique feature users');
$f2=soodpaz_ua_filters(array('period'=>'7','segment'=>'food','plan'=>'free','status'=>'inactive'));
$r2=soodpaz_ua_report($f2);
ua_check($r2['tot']['members']===2&&$r2['tot']['active']===1&&count(soodpaz_ua_filtered_rows($r2['rows'],$f2))===1,'cohort filters vs table filters');
$f3=soodpaz_ua_filters(array('period'=>'99','sort'=>'invalid','plan'=>array('pro'),'status'=>'garbage','uapage'=>0));
ua_check($f3['period']==='30'&&$f3['sort']==='registered'&&$f3['plan']==='all'&&$f3['status']==='all'&&$f3['uapage']===1,'invalid filters safely normalized');
ua_check(soodpaz_ua_percent(0,0)==='—','no denominator does not invent a rate');
define('SP_URI','https://example.invalid/wp-content/themes/soodpaz');
function current_user_can($cap){return true;}
function esc_html($s){return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function esc_attr($s){return esc_html($s);}
function esc_url($s){return esc_html($s);}
function admin_url($s){return 'https://example.invalid/wp-admin/'.$s;}
function selected($a,$b,$echo=true){$s=(string)$a===(string)$b?' selected="selected"':'';if($echo)echo $s;return $s;}
function wp_nonce_field(...$a){echo '<input name="_wpnonce" value="fixture">';}
function add_query_arg($key,$value,$url=null){if(is_array($key))return $value.'&'.http_build_query($key);return $url.'&'.urlencode($key).'='.urlencode($value);}
function get_userdata($id){return get_users(array('offset'=>$id-1,'number'=>1))[0]??false;}
$_GET=array('period'=>'7');
$html=soodpaz_ua_render_admin_section();
ua_check(substr_count($html,'class="ua-kpi ua-kpi--')===8&&substr_count($html,'class="ua-day"')===7,'render eight KPI cards and all daily bars');
ua_check(strpos($html,'fixture201@example.invalid')!==false&&strpos($html,'fixture2@example.invalid')===false,'render later-page user, exclude admin');
ua_check(strpos($html,'name="action" value="sp_ua_export"')!==false&&strpos($html,'name="_wpnonce"')!==false,'CSV export form includes nonce and action');
$wpdb->last_error='fixture failure';
$html=soodpaz_ua_render_admin_section();
ua_check(strpos($html,'گزارش را پنهان کردیم')!==false&&strpos($html,'class="ua-kpi ua-kpi--')===false,'database-error rendering suppresses partial metrics');

$wpdb->last_error='';
$_GET=array('period'=>'7','event_type'=>'recipe_saved');
$html=soodpaz_ua_render_user_detail(1);
ua_check(strpos($html,'Fixture 1')!==false&&strpos($html,'fixture201@example.invalid')===false,'individual profile renders only selected account');
ua_check(substr_count($html,'class="up-day"')===7&&strpos($html,'Fixture ingredient')!==false,'profile daily chart and top ingredients');
ua_check(strpos($html,'Fixture recipe')!==false&&strpos($html,'مشاهده مواد و مقدارها')!==false,'profile event history and recipe details retained');
$_GET=array('period'=>array('bad'),'event_type'=>array('bad'));
$html=soodpaz_ua_render_user_detail(1);
ua_check(substr_count($html,'class="up-day"')===30,'invalid profile inputs fall back to default period');
